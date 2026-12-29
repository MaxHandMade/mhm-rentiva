<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Core\Hooks;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Customers\CustomersOptimizer;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestLimit;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * What a rental paid at pickup owes, and the mark that it was paid. The mark
 * is a record beside the status, never a step of it.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupPayment
 */
final class PickupPaymentTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	private const PAID_PRICE = 'This booking is marked as paid. Take the payment mark back before a change that alters the price. The vehicle, dates and add-ons were not changed.';
	private const REFUNDED   = 'This booking was refunded. Create a new booking instead.';

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		// The rental days are counted from today: on some dates they reach a weekend, 1.2 times the price by default.
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		RequestLimit::register();
		Hooks::register();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/**
	 * A marked booking of this total on an unpaid order of its own.
	 *
	 * @param array{0: string, 1?: string} $line Net and tax of its line.
	 * @param array<string, mixed>         $with pickup_order().
	 */
	private function sold(string $total, array $line, array $with = array(), string $status = 'confirmed'): int
	{
		$id = $this->hand_made($status, $total);
		$this->pickup_order(array( array_merge(array( $id ), $line) ), $with);

		return $id;
	}

	/** The booking is priced anew: two days of its vehicle. */
	private function reprice(int $id, int $total): void
	{
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));
		update_post_meta( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), '_mhmrentiva_price_per_day', (string) ( $total / 2 ));
		BookingMeta::recalculate_booking_costs($id, $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date'));
		$this->assertSame( (float) $total, (float) $this->meta($id, '_mhmrentiva_total_price'), 'Fixture: priced.');
	}

	/** Staff corrects the booking's line on the order screen. */
	private function correct_line(int $id, string $net): void
	{
		$order = $this->order_of($id);
		foreach ($order->get_items() as $item) {
			if ($id === (int) $item->get_meta('_mhmrentiva_booking_id')) {
				$item->set_total($net);
				$item->save();
			}
		}
		$order = $this->order_of($id);
		$order->calculate_totals(false);
		$order->save();
	}

	private function detach(int $id): void
	{
		$order_id = $this->order_of($id)->get_id();
		$this->assertTrue(Status::update_status($id, Status::CANCELLED));
		$this->put($id, array( SharedUnpaidOrder::PENDING_META => SharedUnpaidOrder::mark_value($order_id) ));
		SharedUnpaidOrder::finish($id, $order_id);
		$this->assertNotSame('', $this->meta($id, SharedUnpaidOrder::DETACHED_SHARE_META), 'Fixture: taken off its order.');
	}

	/** @return list<array{0: int, 1: bool, 2: string, 3: bool}> booking, collected, via, inside a lock. */
	private function marks_during(callable $do): array
	{
		$seen     = array();
		$listener = static function ($id, $collected, $via) use (&$seen): void {
			$seen[] = array( $id, $collected, $via, BookingMutex::isHeld($id) || Locker::isTransactionOpen() );
		};
		add_action('mhmrentiva_pickup_payment_changed', $listener, 10, 3);
		$do();
		remove_action('mhmrentiva_pickup_payment_changed', $listener, 10);

		return $seen;
	}

	/** @return array{success: bool, data: array<string, mixed>} */
	private function ajax(string $action, int $id, ?string $nonce = null): array
	{
		DepositManagementAjax::register();
		set_current_screen('dashboard');
		$this->_last_response = '';
		$_POST                = array(
			'nonce'      => $nonce ?? wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => (string) $id,
		);
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$_POST = array();

		return (array) json_decode($this->_last_response, true) + array( 'success' => false, 'data' => array() );
	}

	// -------------------------------------------------------------- marking

	public function test_marking_keeps_the_status_and_stores_what_was_owed(): void
	{
		foreach (array( 'confirmed', 'in_progress', 'completed' ) as $status) {
			// 100 before a coupon; 68 and 12 tax were charged.
			$id    = $this->sold('100', array( '68', '12' ), array(), $status);
			$marks = array();

			$changes = $this->changes_during(function () use ($id, &$marks): void {
				$marks = $this->marks_during(function () use ($id): void {
					$this->assertSame(array( 'ok' => true, 'message' => '' ), PickupPayment::mark_by_hand($id));
				});
			});

			$this->assertSame(array(), $changes);
			$this->assertSame(array( array( $id, true, 'hand', false ) ), $marks);
			$this->assertSame($status, $this->meta($id, '_mhmrentiva_status'));
			$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
			$this->assertSame('8000', $this->meta($id, PickupPayment::COLLECTED_META));
			$this->assertSame('hand', $this->meta($id, PickupPayment::VIA_META));
			$this->assertSame('100', $this->meta($id, '_mhmrentiva_total_price'));
			$this->assertSame('completed' === $status ? 'completed' : 'on-hold', $this->order_of($id)->get_status(), 'Only a rental that is over takes its order with it.');
			$this->assertTrue(PayAtPickup::is_collected($id));
			$rows = array_filter( (array) get_post_meta($id, '_mhmrentiva_booking_history', true), static fn ($row): bool => 'paid' === ( $row['payment_to'] ?? '' ));
			$this->assertCount(1, $rows, 'The payment history says it once.');

			$this->assertSame(array( 'ok' => false, 'message' => 'This booking is not awaiting payment.' ), PickupPayment::mark_by_hand($id), 'Twice.');
		}
	}

	public function test_marking_is_refused_before_approval_and_after_closing(): void
	{
		$expected = array(
			'pending'   => 'Approve the request first.',
			'cancelled' => 'This booking is cancelled, refunded or closed, so its balance cannot be settled. Reopen the booking first if the customer still rents the vehicle.',
			'no_show'   => 'This booking is cancelled, refunded or closed, so its balance cannot be settled. Reopen the booking first if the customer still rents the vehicle.',
		);
		foreach ($expected as $status => $message) {
			$id = $this->hand_made($status);
			$this->assertSame(array( 'ok' => false, 'message' => $message ), PickupPayment::mark_by_hand($id));
			$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
			$this->assertFalse(metadata_exists('post', $id, PickupPayment::COLLECTED_META));
		}

		$id = $this->hand_made('confirmed');
		wp_trash_post($id);
		$this->assertSame(array( 'ok' => false, 'message' => 'This booking is in the trash. Restore it before recording a payment.' ), PickupPayment::mark_by_hand($id));
	}

	public function test_nothing_is_marked_inside_somebody_elses_transaction_or_when_a_write_fails(): void
	{
		$id                   = $this->hand_made('confirmed');
		$this->somebody_elses = true;
		$this->assertSame(array( 'ok' => false, 'message' => RequestGate::busy_message() ), PickupPayment::mark_by_hand($id));
		$this->somebody_elses = false;

		add_filter('update_post_metadata', static fn ($check, $post, $key) => '_mhmrentiva_payment_status' === $key ? false : $check, 10, 3);
		$marks = $this->marks_during(function () use ($id): void {
			$this->assertSame(array( 'ok' => false, 'message' => 'The payment could not be saved. Please try again in a moment.' ), PickupPayment::mark_by_hand($id));
		});
		$this->assertSame(array(), $marks);
		$this->assertSame('', $this->meta($id, PickupPayment::COLLECTED_META), 'All or nothing.');
	}

	public function test_a_free_request_is_marked_with_zero(): void
	{
		$id = $this->sold('100', array( '0' ));

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$this->assertSame('0', $this->meta($id, PickupPayment::COLLECTED_META));
		$this->assertTrue(PayAtPickup::is_collected($id));
	}

	// ----------------------------------------------------- what is owed

	public function test_what_is_owed_follows_a_price_change_and_comes_back(): void
	{
		$id = $this->sold('4000', array( '3600' ));
		$this->assertSame(360000, PickupPayment::due_minor($id));

		$this->reprice($id, 5000);
		$this->assertSame(450000, PickupPayment::due_minor($id));
		$this->assertSame(360000, $this->total_minor($this->order_of($id)), 'The order is not rewritten.');
		$notes = wp_list_pluck(wc_get_order_notes(array( 'order_id' => $this->order_of($id)->get_id() )), 'content');
		$this->assertCount(1, preg_grep('/Due at pickup for it now: 4,500\.00/', $notes));

		$this->reprice($id, 4000);
		$this->assertSame(360000, PickupPayment::due_minor($id));
	}

	public function test_what_is_owed_follows_a_discount_given_on_the_order_line(): void
	{
		$id = $this->sold('4000', array( '4000' ));
		$this->correct_line($id, '3000');

		$this->assertSame(300000, PickupPayment::due_minor($id));
	}

	public function test_a_line_corrected_after_a_price_change_is_the_debt(): void
	{
		$id = $this->sold('4000', array( '4000' ));
		$this->reprice($id, 5000);
		$this->correct_line($id, '4500');
		$this->assertSame(450000, PickupPayment::due_minor($id));

		$this->reprice($id, 6000);
		$this->assertSame(540000, PickupPayment::due_minor($id));
	}

	public function test_a_one_cent_correction_of_the_line_is_the_debt(): void
	{
		$id = $this->sold('4000', array( '3600' ));
		$this->reprice($id, 3000);
		$this->assertSame(270000, PickupPayment::due_minor($id));
		$this->correct_line($id, '3600.01');

		$this->assertSame(360001, PickupPayment::due_minor($id));
	}

	public function test_a_cent_moved_by_detaching_is_not_a_corrected_line(): void
	{
		$ids = array( $this->hand_made('confirmed', '100'), $this->hand_made('confirmed', '100'), $this->hand_made('confirmed', '100') );
		$this->pickup_order(array( array( $ids[0], '100' ), array( $ids[1], '100' ), array( $ids[2], '100' ) ), array( 'fee' => '-100' ));
		$this->reprice($ids[0], 200);
		$owed = PickupPayment::due_minor($ids[0]);
		$this->assertEqualsWithDelta(16667, $owed, 1, 'Twice its line less its part of the discount.');

		$this->detach($ids[2]);
		$this->assertEqualsWithDelta($owed, PickupPayment::due_minor($ids[0]), 1);
		$this->reprice($ids[0], 300);

		$this->assertEqualsWithDelta($owed + 10000, PickupPayment::due_minor($ids[0]), 1, 'The proportion is that of the first price still.');
	}

	public function test_a_fee_or_a_product_on_the_order_does_not_grow_with_the_rent(): void
	{
		$with_fee = $this->sold('4000', array( '4000' ), array( 'fee' => '300' ));
		$this->reprice($with_fee, 5000);
		$this->assertSame(530000, PickupPayment::due_minor($with_fee));

		$with_product = $this->hand_made('confirmed', '4000');
		$this->pickup_order(array( array( $with_product, '4000' ), array( 0, '500' ) ));
		$this->reprice($with_product, 5000);
		$this->assertSame(500000, PickupPayment::due_minor($with_product), 'A product beside it is no part of the booking.');
	}

	public function test_a_repriced_booking_keeps_its_debt_when_it_leaves_its_order(): void
	{
		$ids = array( $this->hand_made('confirmed', '4000'), $this->hand_made('confirmed', '4000') );
		$this->pickup_order(array( array( $ids[0], '4000' ), array( $ids[1], '4000' ) ), array( 'fee' => '-800' ));
		$this->reprice($ids[0], 5000);
		$this->assertSame(460000, PickupPayment::due_minor($ids[0]));

		$this->detach($ids[0]);
		$this->assertSame(460000, PickupPayment::due_minor($ids[0]));
		$this->reprice($ids[0], 6000);
		$this->assertSame(560000, PickupPayment::due_minor($ids[0]));

		// Detached at the price of its line, repriced later: the discount stays what it was.
		$this->assertSame(360000, $this->total_minor($this->order_of($ids[1])));
	}

	public function test_an_unreadable_share_owes_the_booking_total_once(): void
	{
		$ids = array( $this->hand_made('confirmed', '4000'), $this->hand_made('confirmed', '4000') );
		$this->pickup_order(array( array( $ids[0], '4000' ), array( $ids[1], '4000' ) ), array( 'line_ids' => false ));

		$this->assertSame(400000, PickupPayment::due_minor($ids[0]));
		$this->reprice($ids[0], 5000);
		$this->reprice($ids[0], 5000);

		$this->assertSame(500000, PickupPayment::due_minor($ids[0]));
	}

	public function test_a_booking_taken_off_its_order_owes_its_stored_share(): void
	{
		$id = $this->hand_made('confirmed', '100');
		$this->put($id, array( SharedUnpaidOrder::DETACHED_SHARE_META => '8000' ));

		$this->assertSame(8000, PickupPayment::due_minor($id));
	}

	public function test_a_hand_made_booking_owes_its_total(): void
	{
		$id = $this->hand_made('confirmed', '200');
		$this->assertSame(20000, PickupPayment::due_minor($id));
		$this->reprice($id, 300);
		$this->assertSame(30000, PickupPayment::due_minor($id));
	}

	// ------------------------------------------- a request paid too early

	/** The order in this status, and nothing of the plugin has heard of it. */
	private function order_says(int $id, string $status): void
	{
		$listener = array( WooCommerceBridge::class, 'handle_order_status_change' );
		$this->assertTrue(remove_action('woocommerce_order_status_changed', $listener, 10), 'Fixture.');
		$this->order_of($id)->update_status($status);
		add_action('woocommerce_order_status_changed', $listener, 10, 4);
	}

	public function test_a_paid_request_waiting_for_approval_keeps_its_vehicle(): void
	{
		list( $id ) = $this->request();
		$this->order_says($id, 'processing');
		$this->assertSame(PickupPayment::RECORDED, PickupPayment::record_from_order($id));

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertSame('order', $this->meta($id, PickupPayment::VIA_META));
		$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_payment_deadline'), 'The vehicle is let go by this field.');
		$this->assertFalse(metadata_exists('post', $id, PaymentDeadline::WINDOW_META));
		$this->assertSame(PickupPayment::ALREADY, PickupPayment::record_from_order($id));

		$this->assertSame(array( 'ok' => false, 'message' => 'This booking is not marked as paid.' ), PickupPayment::withdraw($id, PickupPayment::VIA_HAND), 'Set the other way.');
		$this->order_says($id, 'on-hold');
		$this->assertTrue(PickupPayment::withdraw($id, PickupPayment::VIA_ORDER)['ok']);
		$this->assertGreaterThan(gmdate('Y-m-d H:i:s'), $this->meta($id, '_mhmrentiva_payment_deadline'), 'It waits for an answer again.');

		// Its time was up already: the dates may be somebody else's.
		$this->let_lapse($id);
		$passed = $this->meta($id, '_mhmrentiva_payment_deadline');
		$this->order_says($id, 'processing');
		$this->assertSame(PickupPayment::RECORDED, PickupPayment::record_from_order($id));
		$this->assertSame($passed, $this->meta($id, '_mhmrentiva_payment_deadline'));
		$this->assertTrue(PickupPayment::withdraw($id)['ok']);
		$this->assertSame($passed, $this->meta($id, '_mhmrentiva_payment_deadline'));
	}

	// -------------------------------------------------- taking it back

	public function test_withdrawing_opens_the_debt_and_keeps_the_status(): void
	{
		foreach (array( 'confirmed', 'in_progress', 'completed' ) as $status) {
			$id = $this->hand_made($status);
			PickupPayment::mark_by_hand($id);

			$marks = $this->marks_during(function () use ($id): void {
				$this->assertSame(array( 'ok' => true, 'message' => '' ), PickupPayment::withdraw($id));
			});

			$this->assertSame(array( array( $id, false, 'hand', false ) ), $marks);
			$this->assertSame($status, $this->meta($id, '_mhmrentiva_status'));
			$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
			$this->assertFalse(metadata_exists('post', $id, PickupPayment::COLLECTED_META));
			$this->assertFalse(metadata_exists('post', $id, PickupPayment::VIA_META));
			$this->assertFalse(metadata_exists('post', $id, '_mhmrentiva_payment_deadline'));
			$this->assertSame(array( 'ok' => false, 'message' => 'This booking is not marked as paid.' ), PickupPayment::withdraw($id));
		}
	}

	public function test_withdrawing_is_refused_once_money_was_given_back(): void
	{
		foreach (array( 5000, 20000 ) as $minor) {
			$id = $this->hand_made('confirmed');
			PickupPayment::mark_by_hand($id);
			$this->assertTrue(PickupPayment::add_refund($id, $minor, array( 'manual_x' )));

			$this->assertSame(array( 'ok' => false, 'message' => self::REFUNDED ), PickupPayment::withdraw($id));
			$this->assertSame('20000', $this->meta($id, PickupPayment::COLLECTED_META));
		}

		$id = $this->hand_made('confirmed');
		PickupPayment::mark_by_hand($id);
		$this->put($id, array( '_mhmrentiva_refund_status' => 'pending' ));
		$this->assertFalse(PickupPayment::withdraw($id)['ok'], 'A refund is on its way.');
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
	}

	public function test_marking_and_withdrawing_from_the_booking_screen(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('confirmed');

		$this->assertSame(array( 'success' => true, 'data' => array( 'message' => 'Payment confirmed successfully.' ) ), $this->ajax('mhmrentiva_approve_payment', $id));
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('20000', $this->meta($id, PickupPayment::COLLECTED_META));

		$answer = $this->ajax('mhmrentiva_withdraw_pickup_payment', $id);
		$this->assertTrue($answer['success']);
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));

		$answer = $this->ajax('mhmrentiva_withdraw_pickup_payment', $id);
		$this->assertSame(array( false, 'This booking is not marked as paid.' ), array( $answer['success'], $answer['data']['message'] ));

		$waiting = $this->hand_made('pending');
		$answer  = $this->ajax('mhmrentiva_approve_payment', $waiting);
		$this->assertSame(array( false, 'Approve the request first.' ), array( $answer['success'], $answer['data']['message'] ));

		$this->assertFalse(DepositManagementAjax::may_approve_payment('pending', 'pending', $waiting));
		foreach (array( 'confirmed', 'in_progress', 'completed' ) as $status) {
			$this->assertTrue(DepositManagementAjax::may_approve_payment($status, 'pending', $id));
			$this->assertFalse(DepositManagementAjax::may_approve_payment($status, 'paid', $id));
		}
		$this->assertTrue(DepositManagementAjax::may_approve_payment('pending', 'pending'), 'Without a mark as before.');
	}

	public function test_withdrawing_needs_the_nonce_and_the_right_to_edit_the_booking(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('confirmed');
		PickupPayment::mark_by_hand($id);
		$this->assertFalse($this->ajax('mhmrentiva_withdraw_pickup_payment', $id, 'wrong')['success']);

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'subscriber' )));
		$this->assertFalse($this->ajax('mhmrentiva_withdraw_pickup_payment', $id)['success']);
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));

		// An unmarked booking has nothing to take back.
		$this->as_administrator();
		$other = $this->unpaid_booking('200', array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_payment_status' => 'paid' ));
		$this->assertFalse($this->ajax('mhmrentiva_withdraw_pickup_payment', $other)['success']);
		$this->assertSame('paid', $this->meta($other, '_mhmrentiva_payment_status'));
	}

	// ----------------------------------------- the price of a paid booking

	public function test_a_paid_booking_keeps_its_price_until_the_mark_is_taken_back(): void
	{
		$this->as_administrator();
		list( $id ) = $this->request();
		Status::update_status($id, Status::CONFIRMED);
		PickupPayment::mark_by_hand($id);

		$this->admin_update($id, array( 'mhmrentiva_edit_dropoff_date' => '2031-05-15' ));
		$this->assertStringContainsString(self::PAID_PRICE, BookingEditNotice::peek($id));
		$this->assertSame('2031-05-14', $this->meta($id, '_mhmrentiva_dropoff_date'));
		$this->assertSame('20000', $this->meta($id, PickupPayment::COLLECTED_META));

		$this->admin_update($id, array( 'mhmrentiva_edit_pickup_date' => '2031-05-13', 'mhmrentiva_edit_dropoff_date' => '2031-05-15' ));
		$this->assertSame(array( '2031-05-13', '2031-05-15' ), array( $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date') ), 'The same price.');
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));

		PickupPayment::withdraw($id);
		$this->admin_update($id, array( 'mhmrentiva_edit_dropoff_date' => '2031-05-16' ));
		$this->assertSame('2031-05-16', $this->meta($id, '_mhmrentiva_dropoff_date'));
		$this->assertSame(30000, PickupPayment::due_minor($id));

		PickupPayment::mark_by_hand($id);
		PickupPayment::add_refund($id, 1000, array( 'manual_y' ));
		$this->admin_update($id, array( 'mhmrentiva_edit_dropoff_date' => '2031-05-17' ));
		$this->assertStringContainsString(self::REFUNDED, BookingEditNotice::peek($id), 'The mark cannot be taken back any more.');
		$this->assertSame('2031-05-16', $this->meta($id, '_mhmrentiva_dropoff_date'));
	}

	public function test_a_reprice_that_skips_the_edit_screen_writes_no_amount_on_a_paid_booking(): void
	{
		$id = $this->hand_made('confirmed');
		PickupPayment::mark_by_hand($id);
		$before = get_post_meta($id);
		update_post_meta( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), '_mhmrentiva_price_per_day', '900');
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));

		BookingMeta::recalculate_booking_costs($id, $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date'));

		$after = get_post_meta($id);
		unset($after['_mhmrentiva_start_time'], $after['_mhmrentiva_end_time']);
		$this->assertSame($before, $after);
	}

	// ------------------------------------------------------- who reads it

	public function test_the_payment_state_sees_the_new_amount_in_the_same_request(): void
	{
		$id = $this->sold('100', array( '68', '12' ));
		$this->assertSame(0, PaymentState::forBookingCached($id)->paid());

		PickupPayment::mark_by_hand($id);

		$state = PaymentState::forBookingCached($id);
		$this->assertSame(8000, $state->paid());
		$this->assertSame(8000, $state->refundable());
		$this->assertSame($this->order_of($id)->get_currency(), $state->currency());
		$this->put($id, array( PickupPayment::COLLECTED_META => '7000' ));
		$this->assertSame(7000, PaymentState::forBookingCached($id)->paid());

		PickupPayment::withdraw($id);
		$this->assertSame(0, PaymentState::forBookingCached($id)->paid());
	}

	public function test_the_customer_list_total_moves_with_the_mark(): void
	{
		$user = self::factory()->user->create(array( 'role' => 'customer' ));
		$id   = $this->hand_made('confirmed');
		$this->put($id, array( '_mhmrentiva_customer_user_id' => $user, '_mhmrentiva_customer_email' => get_userdata($user)->user_email ));
		$spent = static function () use ($user): string {
			foreach (CustomersOptimizer::get_customers_optimized(1, 100)['customers'] as $row) {
				if ($user === $row['id']) {
					return $row['total_spent'];
				}
			}
			return '';
		};
		$this->assertStringNotContainsString('200', $spent(), 'Owed, not spent; and cached now.');

		PickupPayment::mark_by_hand($id);
		$this->assertStringContainsString('200', $spent(), 'Paid, and read anew.');

		PickupPayment::withdraw($id);
		$this->assertStringNotContainsString('200', $spent(), 'Taken back.');

		// The rental goes on, so no status change speaks of the refund.
		$this->put($id, array( '_mhmrentiva_status' => 'in_progress' ));
		PickupPayment::mark_by_hand($id);
		$this->assertStringContainsString('200', $spent());
		$this->assertTrue(PickupPayment::add_refund($id, 20000, array( 'hand-1' )));
		$this->assertStringNotContainsString('200', $spent(), 'Given back.');
	}

	public function test_the_request_address_is_forgotten_when_paid_or_trashed(): void
	{
		$paid    = $this->hand_made('confirmed');
		$trashed = $this->hand_made('pending');
		$this->put($paid, array( PayAtPickup::IP_META => 'x' ));
		$this->put($trashed, array( PayAtPickup::IP_META => 'x' ));

		PickupPayment::mark_by_hand($paid);
		wp_trash_post($trashed);

		$this->assertFalse(metadata_exists('post', $paid, PayAtPickup::IP_META));
		$this->assertFalse(metadata_exists('post', $trashed, PayAtPickup::IP_META));
	}

	public function test_an_unmarked_bank_transfer_is_approved_as_before(): void
	{
		$this->as_administrator();
		list( $id ) = $this->transfer();

		$this->assertTrue($this->ajax('mhmrentiva_approve_payment', $id)['success']);

		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertFalse(metadata_exists('post', $id, PickupPayment::COLLECTED_META));
	}

	// ------------------------------------------------- two people at once

	/** Run $do once, right before anybody takes this booking's lock. */
	private function before_lock(int $id, callable $do): void
	{
		$name = BookingMutex::name($id, 'booking');
		$done = false;
		add_filter('query', static function ($query) use ($name, $do, &$done) {
			if (! $done && str_contains( (string) $query, "GET_LOCK('" . $name . "'")) {
				$done = true;
				$do();
			}

			return $query;
		});
	}

	/** Another request wrote this: what this one has cached is old. */
	private function written_elsewhere(int $id, string $key, string $value): void
	{
		global $wpdb;
		$at = array( 'post_id' => $id, 'meta_key' => $key );
		$wpdb->delete($wpdb->postmeta, $at);
		$wpdb->insert($wpdb->postmeta, $at + array( 'meta_value' => $value ));
	}

	public function test_the_amount_is_the_one_that_stands_when_the_lock_is_taken(): void
	{
		$id = $this->hand_made('confirmed', '1000');
		$this->before_lock($id, fn () => $this->written_elsewhere($id, '_mhmrentiva_total_price', '1200'));

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);

		$this->assertSame('120000', $this->meta($id, PickupPayment::COLLECTED_META));
	}

	public function test_a_price_is_changed_under_the_lock_of_the_payment(): void
	{
		$id   = $this->hand_made('confirmed', '200');
		$held = null;
		add_filter('update_post_metadata', static function ($check, $object_id, $key) use ($id, &$held) {
			if ($id === (int) $object_id && '_mhmrentiva_total_price' === $key) {
				$held = BookingMutex::isHeld($id);
			}

			return $check;
		}, 10, 3);
		$this->reprice($id, 900);

		$this->assertTrue($held);
		$this->assertFalse(BookingMutex::isHeld($id));
	}

	public function test_a_payment_marked_a_moment_earlier_keeps_the_price_and_staff_hears_of_it(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('confirmed', '200');
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));
		update_post_meta( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), '_mhmrentiva_price_per_day', '450');
		get_post_meta($id);
		$this->before_lock($id, fn () => $this->written_elsewhere($id, '_mhmrentiva_payment_status', 'paid'));
		BookingEditNotice::take($id);

		BookingMeta::recalculate_booking_costs($id, $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date'));

		$this->assertSame(200.0, (float) $this->meta($id, '_mhmrentiva_total_price'));
		$this->assertStringStartsWith('The payment of this booking was received. Take the payment mark back first.', BookingEditNotice::peek($id), 'Saving again changes nothing before that.');
		$this->assertStringContainsString('its total was not recalculated', BookingEditNotice::peek($id));
	}

	public function test_a_refund_a_moment_earlier_says_to_create_a_new_booking_and_nothing_else(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('confirmed', '200');
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));
		update_post_meta( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), '_mhmrentiva_price_per_day', '450');
		$this->before_lock($id, fn () => $this->written_elsewhere($id, '_mhmrentiva_payment_status', 'refunded'));
		BookingEditNotice::take($id);

		BookingMeta::recalculate_booking_costs($id, $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date'));

		$this->assertSame(200.0, (float) $this->meta($id, '_mhmrentiva_total_price'));
		$this->assertSame('This booking was refunded. Create a new booking instead.', BookingEditNotice::peek($id));
	}

	public function test_a_price_is_not_changed_while_somebody_else_holds_the_booking(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('confirmed', '200');
		$this->put($id, array( '_mhmrentiva_start_time' => '10:00', '_mhmrentiva_end_time' => '10:00' ));
		update_post_meta( (int) $this->meta($id, '_mhmrentiva_vehicle_id'), '_mhmrentiva_price_per_day', '450');
		$this->before_lock($id, static function (): void {
			throw new \MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy('mhmrentiva_booking_busy');
		});
		BookingEditNotice::take($id);

		BookingMeta::recalculate_booking_costs($id, $this->meta($id, '_mhmrentiva_pickup_date'), $this->meta($id, '_mhmrentiva_dropoff_date'));

		$this->assertSame(200.0, (float) $this->meta($id, '_mhmrentiva_total_price'));
		$this->assertStringContainsString('its total was not recalculated', BookingEditNotice::peek($id));
	}
}
