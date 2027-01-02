<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingRefundMetaBox;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\Remaining\LatePayment;
use MHMRentiva\Admin\Payment\Remaining\RemainingHold;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\Remaining\RemainingSchedule;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayDouble;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayRegistration;
use WP_Ajax_UnitTestCase;

/**
 * A remainder paid after its booking was cancelled is not applied and does not
 * reopen the booking: it is parked for the site, the customer is told once,
 * and the site either refunds that order or reopens the booking.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\LatePayment
 */
final class LatePaymentParkTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;
	use WooCommerceRefundGatewayRegistration;
	use OnlineRemainderFixtures;

	private const MAIL = 'remaining_late_payment_customer';

	private int $admin_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();

		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[]  = $this->admin_id;
	}

	public function tearDown(): void
	{
		global $wpdb;

		$_POST = array();
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		$this->restore_sandboxed_options();
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	/**
	 * A booking of 1,500 with 500 paid, cancelled, whose payment link for the
	 * remaining 1,000 is then paid.
	 *
	 * @return array{0: int, 1: int} Booking id, the paid link's order id.
	 */
	private function parked_booking(): array
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');

		$link->update_status('processing');

		return array( $booking_id, (int) $link->get_id() );
	}

	private function late_mails(): int
	{
		return count(array_keys($this->mailed(), self::MAIL, true));
	}

	private function refunded_minor(int $order_id): int
	{
		\MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders(array( $order_id ));

		return Money::toMinor(wc_get_order($order_id)->get_total_refunded());
	}

	/** Give the booking a window the availability check can count. */
	private function set_window(int $booking_id, int $start, int $end): void
	{
		update_post_meta($booking_id, '_mhmrentiva_start_ts', $start);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', $end);
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function ajax(string $action, array $post): array
	{
		$_POST                = $post;
		$this->_last_response = '';

		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		$decoded = json_decode($this->_last_response, true);

		return is_array($decoded) ? $decoded : array();
	}

	// --- the park ----------------------------------------------------------

	public function test_paid_remainder_on_cancelled_booking_parks_at_confirmation(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();

		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META), 'The booking carries the order that was paid late.');
		$this->assertSame($link_id, LatePayment::parked_order_id($booking_id));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->late_mails(), 'The customer is told once.');
		$this->assertSame('cancelled', $this->status_of($booking_id), 'A late payment does not reopen the booking.');
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'Nothing is settled.');
		$this->assertSame(1, LatePayment::pending_count());
	}

	public function test_park_is_idempotent(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();

		// The same order moves on, and is handed in again.
		wc_get_order($link_id)->update_status('completed');
		$this->assertFalse(LatePayment::park($booking_id, wc_get_order($link_id)));

		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(1, $this->late_mails());
		$this->assertSame(1, LatePayment::pending_count());

		// Once the site has dealt with it, the order is not parked a second time.
		delete_post_meta($booking_id, LatePayment::META);
		$this->assertFalse(LatePayment::park($booking_id, wc_get_order($link_id)));
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(1, $this->late_mails());
	}

	public function test_an_unpaid_order_is_not_parked(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');

		$this->assertFalse(LatePayment::park($booking_id, $link));
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(0, $this->late_mails());
	}

	public function test_an_order_applied_before_the_cancellation_is_not_parked(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link->update_status('processing');
		$this->assertSame(0.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'PREMISE: paid and applied while the booking stood.');

		// Cancelled later; the order then merely moves on.
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		wc_get_order( (int) $link->get_id())->update_status('completed');

		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META), 'Money that arrived in time is not a late payment.');
		$this->assertSame(0, $this->late_mails());
		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	public function test_a_park_that_cannot_be_flagged_for_review_still_stands(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		// The deposit went back with the cancellation: that record is final.
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::COMPLETED);

		$link->update_status('processing');

		$this->assertSame( (string) $link->get_id(), $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->late_mails());

		// No refund can be recorded on that booking, so none is made: the
		// site is sent to the order, and the payment keeps waiting.
		wp_set_current_user($this->admin_id);
		$result = LatePayment::refund($booking_id, $this->admin_id);

		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('WooCommerce', $result['message']);
		$this->assertSame(0, $this->refunded_minor( (int) $link->get_id()), 'No money moves without a record of it.');
		$this->assertSame( (string) $link->get_id(), $this->meta_of($booking_id, LatePayment::META));

		// Refunded from the order screen, the park ends on the next click.
		wc_create_refund(
			array(
				'order_id' => (int) $link->get_id(),
				'amount'   => 1000,
			)
		);
		$result = LatePayment::refund($booking_id, $this->admin_id);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
	}

	public function test_only_a_late_payment_reopens_a_closed_refund_question(): void
	{
		$booking_id = $this->online_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);

		$this->assertTrue(RefundLock::acquire($booking_id));
		try {
			$this->assertFalse(RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'surface' => 'auto_cancel' )));
			$this->assertFalse(RefundStatus::transition($booking_id, RefundStatus::PENDING, array( 'reason' => 'late_payment' )));
			$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
			$this->assertTrue(RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'reason' => 'late_payment' )));
		} finally {
			RefundLock::release($booking_id);
		}
		$this->assertContains(RefundStatus::NOT_REQUIRED, RefundStatus::terminalStates(), 'Still final for everything else.');
	}

	public function test_late_payment_refund_from_not_required(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		// The cancellation that kept the deposit closed the refund question.
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);

		$link->update_status('processing');

		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'The park shows in the refund record.');

		wp_set_current_user($this->admin_id);
		$result = LatePayment::refund($booking_id, $this->admin_id);

		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(Money::toMinor('1000'), $this->refunded_minor($link_id));
		$this->assertSame(0, $this->refunded_minor($this->orders[0]), 'The deposit is kept.');
		// The test store has no gateway that refunds by itself.
		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame(RefundStatus::MANUAL_PENDING, RefundStatus::get($booking_id), 'The hand transfer still to make is on record.');
		$this->assertStringContainsString('by hand', $result['message']);
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
	}

	public function test_pickup_remaining_order_on_cancelled_booking_keeps_todays_behaviour(): void
	{
		$booking_id = $this->online_booking(-2 * HOUR_IN_SECONDS, array( RemainingPolicy::BOOKING_META => RemainingPolicy::PICKUP ));
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($booking_id), 'PREMISE: collected at pickup.');
		$link    = $this->link_for($booking_id);
		$link_id = (int) $link->get_id();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');

		$link->update_status('processing');
		wc_get_order($link_id)->update_status('completed');

		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(0, $this->late_mails());
		$this->assertSame('', RefundStatus::get($booking_id));
		$order = wc_get_order($link_id);
		$this->assertSame('', (string) $order->get_meta(LatePayment::META, true));
		$this->assertSame('', (string) $order->get_meta('_mhmrentiva_remaining_retry', true));
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
		$notes = implode(' | ', wp_list_pluck(wc_get_order_notes(array( 'order_id' => $link_id )), 'content'));
		$this->assertStringContainsString('was not confirmed', $notes, 'The order still carries the note it always got.');
		$this->assertStringNotContainsString('Refund box', $notes);

		// Nor when handed in directly.
		$this->assertFalse(LatePayment::park($booking_id, $order));
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
	}

	public function test_failed_park_on_settlement_stays_retryable(): void
	{
		global $wpdb;

		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();
		// Records that disagree: the park cannot tell what is waiting.
		add_post_meta($booking_id, LatePayment::META, '111');
		add_post_meta($booking_id, LatePayment::META, '222');

		$done  = false;
		$name  = BookingMutex::name($booking_id);
		$other = $this->other;
		$sql   = $wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = 'cancelled' WHERE post_id = %d AND meta_key = '_mhmrentiva_status'", $booking_id);
		$this->hook(
			'query',
			static function ($query) use (&$done, $name, $other, $sql) {
				if (! $done && false !== strpos( (string) $query, 'GET_LOCK') && false !== strpos( (string) $query, $name)) {
					$done = true;
					$other->run($sql);
				}

				return $query;
			}
		);

		$link->update_status('processing');

		$this->assertTrue($done, 'PREMISE: the settlement asked for the lock.');
		$this->assertSame(0, $this->late_mails(), 'PREMISE: not parked.');
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'), 'The payment is still to be dealt with.');
		$this->assertNotFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', array( $booking_id, $link_id )));
		$this->assertSame('1', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_retry', true));

		// The records are put right; the next attempt parks it.
		delete_post_meta($booking_id, LatePayment::META);
		WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);

		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(1, $this->late_mails());
		$this->assertSame('', $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));
	}

	public function test_busy_park_on_confirmation_is_retried(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');

		// Somebody else is deciding on the booking when the payment lands.
		$this->wait_one_second();
		$this->assertTrue($this->other->lock(BookingMutex::name($booking_id)));

		$link->update_status('processing');

		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META), 'PREMISE: not parked while busy.');
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));
		$this->assertNotFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', array( $booking_id, $link_id )));

		// A later status change of the order does not lose it either.
		wc_get_order($link_id)->update_status('completed');
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));

		$this->other->unlock(BookingMutex::name($booking_id));
		WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);

		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(1, $this->late_mails());
		$this->assertSame('', $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));
		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	public function test_settlement_after_cancel_parks_the_payment(): void
	{
		global $wpdb;

		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();

		// The booking is still confirmed when the payment is looked at; the
		// cancellation lands before the settlement has the booking's lock.
		$done  = false;
		$name  = BookingMutex::name($booking_id);
		$other = $this->other;
		$sql   = $wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = 'cancelled' WHERE post_id = %d AND meta_key = '_mhmrentiva_status'", $booking_id);
		$this->hook(
			'query',
			static function ($query) use (&$done, $name, $other, $sql) {
				if (! $done && false !== strpos( (string) $query, 'GET_LOCK') && false !== strpos( (string) $query, $name)) {
					$done = true;
					$other->run($sql);
				}

				return $query;
			}
		);

		$link->update_status('processing');

		$this->assertTrue($done, 'PREMISE: the settlement asked for the lock.');
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'The balance of a cancelled booking is not cleared.');
		$this->assertSame('', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_applied', true));
		$this->assertSame(1, $this->late_mails());
	}

	// --- refund ------------------------------------------------------------

	public function test_late_payment_refund_refunds_the_parked_order_not_the_deposit(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		$deposit_id                 = $this->orders[0];
		wp_set_current_user($this->admin_id);

		$result = LatePayment::refund($booking_id, $this->admin_id);

		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(Money::toMinor('1000'), $this->refunded_minor($link_id), 'The late payment went back.');
		$this->assertSame(0, $this->refunded_minor($deposit_id), 'The deposit is kept.');
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META), 'Dealt with.');
		$this->assertSame(0, LatePayment::pending_count());
		$this->assertSame('cancelled', $this->status_of($booking_id));
	}

	/** A late card payment went back by itself: what an earlier refund left to hand over is not it. */
	public function test_a_late_card_payment_is_not_asked_for_by_hand(): void
	{
		$this->register_refund_gateway_double();
		list($booking_id, $link_id) = $this->parked_booking();
		$link                       = wc_get_order($link_id);
		$link->set_payment_method(WooCommerceRefundGatewayDouble::ID);
		$link->save();
		$earlier = wc_create_refund(array( 'order_id' => $this->orders[0], 'amount' => '500' ));
		$earlier->update_meta_data(PaymentState::META_BY_HAND, (string) $booking_id);
		$earlier->save();

		$result = LatePayment::refund($booking_id, $this->admin_id);
		$this->unregister_refund_gateway_double();

		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame(RefundStatus::MANUAL_PENDING, RefundStatus::get($booking_id), 'The earlier one is still to be handed over.');
		$this->assertStringContainsString('was refunded. Earlier payments of this booking were not touched', $result['message']);
	}

	/** One whose payment method cannot send it back is. */
	public function test_a_late_payment_without_a_way_back_is_asked_for_by_hand(): void
	{
		list($booking_id) = $this->parked_booking();
		$this->assertStringContainsString('transfer the amount to the customer by hand', LatePayment::refund($booking_id, $this->admin_id)['message']);
	}

	public function test_refund_without_a_parked_payment_is_refused(): void
	{
		$booking_id = $this->online_booking();
		wp_set_current_user($this->admin_id);

		$result = LatePayment::refund($booking_id, $this->admin_id);

		$this->assertFalse($result['ok']);
		$this->assertSame(0, $this->refunded_minor($this->orders[0]));
	}

	public function test_general_refund_refused_while_a_late_payment_is_parked(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		$deposit_id                 = $this->orders[0];
		wp_set_current_user($this->admin_id);
		if (false === has_action('wp_ajax_mhmrentiva_deposit_process_refund')) {
			DepositManagementAjax::register();
		}

		// PREMISE: without the park this cancelled, paid booking offers the general refund.
		delete_post_meta($booking_id, LatePayment::META);
		$this->assertTrue(BookingDepositMetaBox::refund_button_shows($booking_id), 'PREMISE');
		update_post_meta($booking_id, LatePayment::META, $link_id);

		$this->assertFalse(BookingDepositMetaBox::refund_button_shows($booking_id));
		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($booking_id));
		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString('id="process-refund"', $html);
		$this->assertStringContainsString('id="late-payment-refund"', $html);

		// A request sent all the same is refused, and says where to go.
		$response = $this->ajax(
			'mhmrentiva_deposit_process_refund',
			array(
				'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
				'booking_id' => $booking_id,
			)
		);
		$this->assertFalse($response['success'] ?? null);
		$this->assertStringContainsString('late payment', (string) ( $response['data']['message'] ?? '' ));

		// And so is every caller of the general refund.
		foreach (array(
			Service::process($booking_id, Money::toMinor('100'), 'general', $this->admin_id),
			Service::processFullRefund($booking_id, 'general', $this->admin_id),
		) as $result) {
			$this->assertInstanceOf(\WP_Error::class, $result);
			$this->assertSame('mhmrentiva_refund_parked_payment', $result->get_error_code());
		}

		$this->assertSame(0, $this->refunded_minor($deposit_id), 'The deposit is untouched.');
		$this->assertSame(0, $this->refunded_minor($link_id));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'The refusal leaves the refund record alone.');
	}

	public function test_needs_review_controls_hidden_while_parked(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		wp_set_current_user($this->admin_id);
		if (false === has_action('wp_ajax_mhmrentiva_review_dismiss')) {
			DepositManagementAjax::register();
		}
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'PREMISE: the park is in review.');

		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString('id="review-dismiss"', $html);
		$this->assertStringNotContainsString('id="review-cancel-and-refund"', $html);
		$this->assertStringNotContainsString('refund-review-dismiss-reason', $html);
		$this->assertStringContainsString('id="late-payment-refund"', $html, 'One place to act.');
		$this->assertStringContainsString('id="late-payment-reopen"', $html);

		// "No refund is due" sent all the same does not close the review.
		$response = $this->ajax(
			'mhmrentiva_review_dismiss',
			array(
				'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
				'booking_id' => $booking_id,
				'reason'     => 'nothing to return',
			)
		);
		$this->assertFalse($response['success'] ?? null);
		$this->assertStringContainsString('late payment', (string) ( $response['data']['message'] ?? '' ));
		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));

		// A review that is not a late payment keeps its controls.
		delete_post_meta($booking_id, LatePayment::META);
		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));
		$this->assertStringContainsString('id="review-dismiss"', (string) ob_get_clean());
	}

	public function test_retry_stops_after_the_cap_and_leaves_a_note(): void
	{
		$booking_id = $this->online_booking();
		$link       = $this->link_for($booking_id);
		$link_id    = (int) $link->get_id();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		// Records that disagree: no attempt can park this payment.
		add_post_meta($booking_id, LatePayment::META, '111');
		add_post_meta($booking_id, LatePayment::META, '222');
		$args = array( $booking_id, $link_id );
		$cap  = WooCommerceBridge::SETTLE_RETRY_CAP;
		$this->assertSame(10, $cap);

		$link->update_status('processing');
		$this->assertNotFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', $args), 'PREMISE: the first failure is retried.');

		// Each retry runs as cron runs it: its own event is gone when it starts.
		for ($attempt = 2; $attempt <= $cap; $attempt++) {
			wp_clear_scheduled_hook('mhmrentiva_remaining_settle_retry', $args);
			WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);
			$this->assertNotFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', $args), 'Attempt ' . $attempt . ' is followed by another.');
		}
		$this->assertSame( (string) $cap, (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_retry', true), 'The order counts the attempts.');
		$this->assertStringNotContainsString('retried only once a day', (string) wp_json_encode(get_post_meta($booking_id, '_mhmrentiva_booking_history', true)));

		wp_clear_scheduled_hook('mhmrentiva_remaining_settle_retry', $args);
		WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);

		$this->assertFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', $args), 'After the cap nothing more is scheduled.');
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'), 'The booking still points at the payment.');
		wp_cache_delete($booking_id, 'post_meta');
		$history = (string) wp_json_encode(get_post_meta($booking_id, '_mhmrentiva_booking_history', true));
		$this->assertStringContainsString('retried only once a day', $history);
		$notes = implode(' | ', wp_list_pluck(wc_get_order_notes(array( 'order_id' => $link_id )), 'content'));
		$this->assertStringContainsString('retried only once a day', $notes);

		// A later attempt (the daily sweep, a person) adds no second note and no event.
		WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);
		$this->assertFalse(wp_next_scheduled('mhmrentiva_remaining_settle_retry', $args));
		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame(1, substr_count( (string) wp_json_encode(get_post_meta($booking_id, '_mhmrentiva_booking_history', true)), 'retried only once a day'));

		// Once the records are put right, that attempt parks it.
		delete_post_meta($booking_id, LatePayment::META);
		WooCommerceBridge::retry_remaining_settlement($booking_id, $link_id);
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame('', $this->meta_of($booking_id, '_mhmrentiva_remaining_retry'));
	}

	// --- reopen ------------------------------------------------------------

	public function test_late_payment_reopen_refused_when_dates_taken(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		$start                      = time() + 10 * DAY_IN_SECONDS;
		$this->set_window($booking_id, $start, $start + 2 * DAY_IN_SECONDS);

		// Somebody else booked the vehicle for those days meanwhile.
		$taker = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($taker, '_mhmrentiva_vehicle_id', (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true));
		update_post_meta($taker, '_mhmrentiva_status', 'confirmed');
		$this->set_window($taker, $start + DAY_IN_SECONDS, $start + 3 * DAY_IN_SECONDS);
		wp_set_current_user($this->admin_id);

		$result = LatePayment::reopen($booking_id, $this->admin_id);

		$this->assertFalse($result['ok']);
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META), 'Still parked: the payment can be refunded instead.');
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META));
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_reopen_refused_after_refund(): void
	{
		// The deposit went back after the cancellation.
		list($booking_id, $link_id) = $this->parked_booking();
		$start                      = time() + 10 * DAY_IN_SECONDS;
		$this->set_window($booking_id, $start, $start + 2 * DAY_IN_SECONDS);
		wc_create_refund(
			array(
				'order_id' => $this->orders[0],
				'amount'   => 500,
			)
		);
		wp_set_current_user($this->admin_id);

		$result = LatePayment::reopen($booking_id, $this->admin_id);

		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('already been refunded', $result['message']);
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META), 'The late payment can still be refunded.');
		$this->assertSame(1000.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'));

		// Nor when the refund record says a refund ran, whatever the orders show.
		$second = $this->online_booking();
		$link   = $this->link_for($second);
		update_post_meta($second, '_mhmrentiva_status', 'cancelled');
		$link->update_status('processing');
		$this->set_window($second, $start + 20 * DAY_IN_SECONDS, $start + 22 * DAY_IN_SECONDS);
		update_post_meta($second, RefundStatus::META_KEY, RefundStatus::MANUAL_PENDING);

		$result = LatePayment::reopen($second, $this->admin_id);

		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('already been refunded', $result['message']);
		$this->assertSame('cancelled', $this->status_of($second));
	}

	public function test_late_payment_reopen_places_hold(): void
	{
		// The booking was re-priced after the link went out: the late payment
		// of 1,000 leaves 200 owed.
		list($booking_id, $link_id) = $this->parked_booking();
		update_post_meta($booking_id, '_mhmrentiva_total_price', '1700');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '1200');
		$start = time() + 10 * DAY_IN_SECONDS;
		$this->set_window($booking_id, $start, $start + 2 * DAY_IN_SECONDS);
		wp_set_current_user($this->admin_id);

		$result = LatePayment::reopen($booking_id, $this->admin_id);

		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
		$this->assertSame('1', $this->meta_of($booking_id, RemainingHold::HOLD_META), 'The customer did not ask for this: no automatic cancellation.');
		$this->assertSame(RemainingHold::CAUSE_REOPEN, $this->meta_of($booking_id, RemainingHold::CAUSE_META));
		$this->assertContains('remaining_hold_customer', $this->mailed(), 'Outside a booking save the hold is announced at once.');
		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id), 'The review the park opened is closed: nothing was refunded.');
		$this->assertSame(0, $this->refunded_minor($link_id), 'The late payment is kept.');
	}

	public function test_late_payment_reopen_applies_a_payment_that_covers_the_rest(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		$start                      = time() + 10 * DAY_IN_SECONDS;
		$this->set_window($booking_id, $start, $start + 2 * DAY_IN_SECONDS);
		wp_set_current_user($this->admin_id);

		$result = LatePayment::reopen($booking_id, $this->admin_id);

		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame(0.0, (float) $this->meta_of($booking_id, '_mhmrentiva_remaining_amount'), 'The late payment settles the balance.');
		$this->assertNotSame('', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_applied', true));
		$this->assertSame('', $this->meta_of($booking_id, RemainingHold::HOLD_META), 'Nothing is owed, so there is nothing to hold for.');
		$this->assertNotContains('remaining_hold_customer', $this->mailed());
		$this->assertFalse(wp_next_scheduled(RemainingSchedule::EXPIRE_HOOK, array( $booking_id )), 'A deadline that has passed sets no expiry.');
	}

	// --- the two actions ---------------------------------------------------

	public function test_actions_require_capability_and_nonce(): void
	{
		list($booking_id, $link_id) = $this->parked_booking();
		$start                      = time() + 10 * DAY_IN_SECONDS;
		$this->set_window($booking_id, $start, $start + 2 * DAY_IN_SECONDS);
		$subscriber    = (int) self::factory()->user->create(array( 'role' => 'subscriber' ));
		$this->users[] = $subscriber;

		foreach (array( 'mhmrentiva_late_payment_refund', 'mhmrentiva_late_payment_reopen' ) as $action) {
			$this->assertNotFalse(has_action('wp_ajax_' . $action), $action . ' is registered.');

			// A valid nonce, a user who may not edit the booking.
			wp_set_current_user($subscriber);
			$response = $this->ajax(
				$action,
				array(
					'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
					'booking_id' => $booking_id,
				)
			);
			$this->assertFalse($response['success'] ?? null, $action . ': no capability.');

			// An administrator, no valid nonce.
			wp_set_current_user($this->admin_id);
			$response = $this->ajax(
				$action,
				array(
					'nonce'      => 'not-a-nonce',
					'booking_id' => $booking_id,
				)
			);
			$this->assertFalse($response['success'] ?? null, $action . ': no nonce.');

			$this->assertSame( (string) $link_id, $this->meta_of($booking_id, LatePayment::META), $action . ': still parked.');
			$this->assertSame('cancelled', $this->status_of($booking_id), $action);
			$this->assertSame(0, $this->refunded_minor($link_id), $action);
		}

		// With both, the action runs.
		wp_set_current_user($this->admin_id);
		$response = $this->ajax(
			'mhmrentiva_late_payment_refund',
			array(
				'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
				'booking_id' => $booking_id,
			)
		);
		$this->assertTrue($response['success'] ?? null, (string) wp_json_encode($response));
		$this->assertSame(Money::toMinor('1000'), $this->refunded_minor($link_id));
		$this->assertSame('', $this->meta_of($booking_id, LatePayment::META));
	}

	public function test_the_booking_screen_offers_both_actions_for_a_parked_payment(): void
	{
		list($booking_id) = $this->parked_booking();
		wp_set_current_user($this->admin_id);

		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('id="late-payment-refund"', $html);
		$this->assertStringContainsString('id="late-payment-reopen"', $html);

		// And the script that carries them posts the two actions.
		$js = (string) file_get_contents(dirname(__DIR__, 4) . '/assets/js/admin/deposit-management.js');
		foreach (array( '#late-payment-refund', '#late-payment-reopen', 'mhmrentiva_late_payment_refund', 'mhmrentiva_late_payment_reopen' ) as $needle) {
			$this->assertStringContainsString($needle, $js);
		}

		// Nothing parked, nothing offered.
		$plain = $this->online_booking();
		ob_start();
		BookingRefundMetaBox::render(get_post($plain));
		$this->assertStringNotContainsString('late-payment-', (string) ob_get_clean());
	}
}
