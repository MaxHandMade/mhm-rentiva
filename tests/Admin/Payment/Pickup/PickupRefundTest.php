<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * Money given back for a rental paid at pickup: by hand on the booking, or on
 * its order. Both add to one record, never above what was collected.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupPayment
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service::finish
 */
final class PickupRefundTest extends \WP_UnitTestCase
{
	use RequestFixtures;

	/** @var list<string> Refund announcements: 'mail' and 'done'. */
	private array $said = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
		add_action('mhmrentiva_refund_completed', function (): void {
			$this->said[] = 'done';
		});
	}

	public function tearDown(): void
	{
		$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		$this->tear_down_requests();
		parent::tearDown();
	}

	/**
	 * Marked bookings on one unpaid order, each paid at pickup.
	 *
	 * @param string ...$charged What each line charged; every booking says 100 before its coupon.
	 * @return list<int>
	 */
	private function paid(string ...$charged): array
	{
		$ids = array();
		foreach ($charged as $amount) {
			$ids[] = $this->hand_made('confirmed', '100');
		}
		$this->pickup_order(array_map(static fn (int $id, string $amount): array => array( $id, $amount ), $ids, $charged));
		foreach ($ids as $id) {
			$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		}

		return $ids;
	}

	private function by_hand(int $id, int $minor): array
	{
		return (array) Service::process($id, $minor, 'Returned early', get_current_user_id());
	}

	private function on_the_order(int $id, string $amount): \WC_Order_Refund
	{
		$order = $this->order_of($id);
		$lines = array();
		foreach ($order->get_items() as $item) {
			if ($id === (int) $item->get_meta('_mhmrentiva_booking_id')) {
				$lines[ $item->get_id() ] = array( 'qty' => 0, 'refund_total' => $amount, 'refund_tax' => array() );
			}
		}
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $amount, 'line_items' => $lines ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund, is_wp_error($refund) ? $refund->get_error_message() : '');

		return $refund;
	}

	/** @return array{0: string, 1: string} refunded so far, payment status. */
	private function record(int $id): array
	{
		return array( $this->meta($id, '_mhmrentiva_refunded_amount'), $this->meta($id, '_mhmrentiva_payment_status') );
	}

	public function test_the_refundable_amount_is_what_was_collected(): void
	{
		list( $id ) = $this->paid('80');
		$this->assertSame(8000, PaymentState::forBooking($id)->refundable());

		$this->assertSame('0', $this->by_hand($id, 8100)['mhmrentiva_refund'], 'Never the 100 before the coupon.');
		$this->assertSame('1', $this->by_hand($id, 8000)['mhmrentiva_refund']);

		$this->assertSame(array( '8000', 'refunded' ), $this->record($id));
		$this->assertSame(0, PaymentState::forBooking($id)->refundable());
	}

	public function test_a_hand_refund_is_not_forgotten_when_the_order_completes(): void
	{
		list( $id ) = $this->paid('80');
		$this->by_hand($id, 2000);

		$order = $this->order_of($id);
		$order->set_date_paid(time());
		$order->save();
		$this->order_of($id);

		$state = PaymentState::forBooking($id);
		$this->assertSame(array(), $state->orders(), 'Its money is not counted twice.');
		$this->assertSame(array( 8000, 2000, 6000 ), array( $state->paid(), $state->refunded(), $state->refundable() ));
	}

	public function test_refunds_from_both_sides_add_up(): void
	{
		list( $id ) = $this->paid('80');
		$this->by_hand($id, 2000);
		$refund = $this->on_the_order($id, '30');

		$this->assertSame(array( '5000', 'partially_refunded' ), $this->record($id));
		$this->assertSame(3000, PaymentState::forBooking($id)->refundable());
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));

		do_action('woocommerce_refund_created', $refund->get_id(), array( 'order_id' => $this->order_of($id)->get_id() ));
		$this->assertSame(array( '5000', 'partially_refunded' ), $this->record($id), 'Told twice, given back once.');
		$this->assertCount(2, get_post_meta($id, '_mhmrentiva_refund_txn_id'));

		$this->assertTrue(PickupPayment::add_refund($id, 99999, array( 'more' )));
		$this->assertSame(array( '8000', 'refunded' ), $this->record($id), 'Never above what was collected.');
	}

	public function test_a_refund_adds_to_what_is_stored_now_not_to_what_was_read(): void
	{
		list( $id ) = $this->paid('80');
		$this->assertSame(0, (int) get_post_meta($id, '_mhmrentiva_refunded_amount', true));
		$other = function ($query) use ($id, &$other) {
			if (str_contains( (string) $query, 'FOR UPDATE') && str_contains( (string) $query, (string) $id)) {
				remove_filter('query', $other, 5);
				// Past this request's cache, as another request writes.
				$GLOBALS['wpdb']->insert($GLOBALS['wpdb']->postmeta, array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_refunded_amount', 'meta_value' => '3000' ));
			}
			return $query;
		};
		add_filter('query', $other, 5);

		$this->assertTrue(PickupPayment::add_refund($id, 2000, array( 'manual_z' )));

		$this->assertSame(array( '5000', 'partially_refunded' ), $this->record($id));
	}

	public function test_a_full_refund_from_the_order_closes_the_booking(): void
	{
		list( $id ) = $this->paid('80');
		$this->on_the_order($id, '80');

		$this->assertSame(array( '8000', 'refunded' ), $this->record($id));
		$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_status'), 'Not started: the vehicle is free again.');

		list( $done ) = $this->paid('80');
		Status::update_status($done, Status::IN_PROGRESS);
		Status::update_status($done, Status::COMPLETED);
		$this->on_the_order($done, '80');
		$this->assertSame('refunded', $this->meta($done, '_mhmrentiva_status'));
	}

	public function test_a_refund_that_could_not_be_stored_leaves_nothing_behind(): void
	{
		$fail = static fn ($check, $post, $key) => '_mhmrentiva_refund_txn_id' === $key ? false : $check;
		foreach (array( false, true ) as $open) {
			list( $id )           = $this->paid('80');
			$this->somebody_elses = $open;
			add_filter('add_post_metadata', $fail, 10, 3);
			$this->assertFalse(PickupPayment::add_refund($id, 2000, array( 'manual_q' )));
			remove_filter('add_post_metadata', $fail, 10);

			$this->assertSame(array( '', 'paid' ), $this->record($id));
			$this->assertSame(array(), get_post_meta($id, '_mhmrentiva_refund_txn_id'));

			$this->assertTrue(PickupPayment::add_refund($id, 2000, array( 'manual_q' )));
			$this->assertTrue(PickupPayment::add_refund($id, 2000, array( 'manual_q' )));
			$this->assertSame(array( '2000', 'partially_refunded' ), $this->record($id));
			$this->somebody_elses = false;
		}

		// By hand: no announcement, and staff can try again.
		list( $id )  = $this->paid('80');
		$this->said  = array();
		$mails       = 0;
		add_filter('pre_wp_mail', static function () use (&$mails): bool {
			++$mails;
			return true;
		});
		add_filter('add_post_metadata', $fail, 10, 3);
		$answer = $this->by_hand($id, 2000);
		remove_filter('add_post_metadata', $fail, 10);
		$this->assertSame('0', $answer['mhmrentiva_refund']);
		$this->assertSame(0, $answer['mhmrentiva_refunded_minor']);
		$this->assertSame(array( 0, array() ), array( $mails, array_diff($this->said, array( 'done' )) ));
		$this->assertSame(array( '', 'paid' ), $this->record($id));
		$this->assertSame(RefundStatus::FAILED, RefundStatus::get($id));
		$this->assertSame('1', $this->by_hand($id, 2000)['mhmrentiva_refund']);
		$this->assertSame(array( '2000', 'partially_refunded' ), $this->record($id));

		// On the order: the money was given, so staff reads what to do.
		list( $id ) = $this->paid('80');
		$mails      = 0;
		add_filter('add_post_metadata', $fail, 10, 3);
		$this->on_the_order($id, '80');
		remove_filter('add_post_metadata', $fail, 10);
		$this->assertSame(array( '', 'paid' ), $this->record($id));
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertCount(1, $this->notes_about($id, 'could not be recorded on booking'));
	}

	public function test_a_refund_on_an_unpaid_booking_changes_no_payment_field(): void
	{
		$id = $this->hand_made('confirmed', '100');
		$this->pickup_order(array( array( $id, '80' ) ));

		$this->on_the_order($id, '30');

		$this->assertSame(array( '', 'pending' ), $this->record($id));
		$this->assertSame(array(), get_post_meta($id, '_mhmrentiva_refund_txn_id'));
		$this->assertCount(1, $this->notes_about($id, 'is not marked as paid'));
		$this->assertStringContainsString('is not marked as paid', (string) wp_json_encode(get_post_meta($id, '_mhmrentiva_booking_history', true)));
	}

	public function test_each_vehicle_of_a_paid_request_is_refunded_on_its_own(): void
	{
		list( $first, $second ) = $this->paid('80', '60');

		$this->assertSame('1', $this->by_hand($first, 8000)['mhmrentiva_refund'], 'One order, but each booking has its own record.');
		$this->on_the_order($second, '20');

		$this->assertSame(array( '8000', 'refunded' ), $this->record($first));
		$this->assertSame(array( '2000', 'partially_refunded' ), $this->record($second));
		$this->assertSame(4000, PaymentState::forBooking($second)->refundable());
	}

	public function test_cancelling_an_unpaid_request_opens_no_refund_review(): void
	{
		$id = $this->hand_made('confirmed', '100');
		$this->pickup_order(array( array( $id, '80' ) ));

		$this->assertSame(array( 'cancelled' => true, 'problems' => array() ), CancellationHandler::cancel_booking($id, get_current_user_id(), '', true));

		$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('', RefundStatus::get($id));
		$this->assertSame('', $this->meta($id, '_mhmrentiva_refunded_amount'));
	}

	public function test_cancelling_a_paid_request_ends_like_any_booking_paid_by_hand(): void
	{
		$ends = array();
		foreach (array( true, false ) as $marked) {
			$id = $this->hand_made('confirmed', '100');
			if ($marked) {
				PickupPayment::mark_by_hand($id);
			} else {
				delete_post_meta($id, '_mhmrentiva_collection');
				$this->put($id, array( '_mhmrentiva_payment_status' => 'paid', '_mhmrentiva_remaining_amount' => '0' ));
			}
			$result = CancellationHandler::cancel_booking($id, get_current_user_id(), '', true);
			$ends[] = array( $result, $this->meta($id, '_mhmrentiva_status'), RefundStatus::get($id), $this->record($id) );
		}

		$this->assertSame($ends[1], $ends[0]);
		$this->assertSame('cancelled', $ends[0][1]);
	}

	/** @return array<int, string> Notes of its order holding this text. */
	private function notes_about(int $id, string $text): array
	{
		return array_filter(
			wp_list_pluck(wc_get_order_notes(array( 'order_id' => $this->order_of($id)->get_id() )), 'content'),
			static fn (string $note): bool => str_contains($note, $text)
		);
	}

	public function test_no_refund_is_recorded_on_a_booking_that_is_not_paid(): void
	{
		$id = $this->hand_made('confirmed', '100');

		$this->assertFalse(PickupPayment::add_refund($id, 1000, array( 'hand-1' )));

		$this->assertSame(array( '', 'pending' ), $this->record($id));
		$this->assertSame('', $this->meta($id, '_mhmrentiva_refund_txn_id'));
	}

	public function test_a_refund_deleted_and_entered_again_counts_once(): void
	{
		list( $id ) = $this->paid('80');
		$this->by_hand($id, 2000);
		$this->on_the_order($id, '30')->delete(true);

		$this->on_the_order($id, '30');

		$this->assertSame(array( '5000', 'partially_refunded' ), $this->record($id));
	}

	public function test_a_smaller_refund_after_a_deleted_one_counts_on_its_own(): void
	{
		foreach (array( array( '80' ), array( '80', '60' ) ) as $order) {
			list( $id ) = $this->paid(...$order);
			$this->on_the_order($id, '40')->delete(true);

			$this->on_the_order($id, '20');

			$this->assertSame(array( '2000', 'partially_refunded' ), $this->record($id), count($order) . ' on the order');
		}
	}

	public function test_a_refund_keeps_its_own_amount_when_all_of_them_came_to_more_than_was_collected(): void
	{
		list( $id ) = $this->paid('100');
		$this->by_hand($id, 3000);
		$first = $this->on_the_order($id, '40');
		$this->on_the_order($id, '50');
		$this->assertSame(array( '10000', 'refunded' ), $this->record($id), 'Fixture: 120 were given back of 100.');
		$first->delete(true);

		$this->on_the_order($id, '10');

		$this->assertSame(array( '9000', 'partially_refunded' ), $this->record($id));
	}

	/** An exception here would make WooCommerce delete a refund the payment method already sent. */
	public function test_a_refund_survives_when_it_cannot_be_read_whether_a_booking_left_the_order(): void
	{
		global $wpdb;
		$mine = array();
		foreach (array( 1, 2 ) as $lines) {
			$ids = array();
			foreach (range(1, $lines) as $n) {
				$ids[] = $this->unpaid_booking('100', array( '_mhmrentiva_vehicle_id' => $this->pickup_vehicle('Card ' . $lines . $n) ));
			}
			$order = $this->unpaid_order(array_map(static fn (int $id): array => array( $id, '100' ), $ids));
			$order->payment_complete('card-' . $lines);
			$mine[] = $ids[0];
		}
		$break = static fn ($query) => str_contains( (string) $query, "'" . SharedUnpaidOrder::DETACHED_ORDER_META . "'") ? 'SELECT broken' : $query;
		$quiet = $wpdb->suppress_errors(true);
		add_filter('query', $break);
		try {
			$refunds = array_map(fn (int $id): \WC_Order_Refund => $this->on_the_order($id, '100'), $mine);
		} finally {
			remove_filter('query', $break);
			$wpdb->suppress_errors($quiet);
		}

		foreach ($mine as $i => $id) {
			$this->assertInstanceOf(\WC_Order_Refund::class, wc_get_order($refunds[ $i ]->get_id()));
			$this->assertSame('refunded', $this->meta($id, '_mhmrentiva_payment_status'));
		}
	}
}
