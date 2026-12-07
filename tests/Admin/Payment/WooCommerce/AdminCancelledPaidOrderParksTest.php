<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\WooCommerce\CancelledOrderRefundReview;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A paid order the admin cancels in WooCommerce: the booking is cancelled
 * with it, as before, and the money it still holds goes to refund review --
 * or, when a refund decision was already made, onto the order as a note.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CancelledOrderRefundReview
 */
final class AdminCancelledPaidOrderParksTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $review_mails = 0;

	/** @var callable|null */
	private $query_hook = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->assertNotFalse(
			has_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' )),
			'The order status listener must be registered, or nothing below reaches the code under test.'
		);

		$this->review_mails = 0;
		add_filter('pre_wp_mail', array( $this, 'count_mail' ), 10, 2);

		// The vehicle lock opens its own transaction, which would commit
		// this test's data for good; the reopen tests go through it.
		$this->query_hook = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->query_hook);
	}

	public function tearDown(): void
	{
		remove_filter('pre_wp_mail', array( $this, 'count_mail' ), 10);
		remove_filter('query', $this->query_hook);

		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		delete_option('mhmrentiva_settings');

		parent::tearDown();
	}

	/**
	 * @param null|bool $short
	 * @param array<string, mixed> $atts
	 */
	public function count_mail($short, $atts): bool
	{
		if (str_contains((string) ( $atts['subject'] ?? '' ), 'still holds paid money')) {
			++$this->review_mails;
		}

		return true;
	}

	public function test_admin_cancel_of_paid_own_order_parks_for_review(): void
	{
		list($booking_id, $order) = $this->paid_booking();

		$surfaces = array();
		$listener = static function (int $id, string $to, string $from, array $context) use (&$surfaces): void {
			$surfaces[] = $context['surface'] ?? '';
		};
		add_action('mhmrentiva_refund_status_changed', $listener, 10, 4);
		$order->update_status('cancelled');
		remove_action('mhmrentiva_refund_status_changed', $listener, 10);

		$this->assertSame(Status::CANCELLED, Status::get($booking_id));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(array( 'wc_order_cancelled' ), $surfaces);
		$this->assertSame(1, $this->review_mails);
		$this->assertTrue($this->has_note($order, 'put up for refund review'));
		$this->assertSame('1', (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META));
	}

	public function test_same_cancel_event_twice_parks_once(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$order->update_status('cancelled');

		do_action('woocommerce_order_status_changed', $order->get_id(), 'processing', 'cancelled', wc_get_order($order->get_id()));

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_unpaid_on_hold_cancel_does_nothing(): void
	{
		$booking_id = $this->booking();
		$order      = $this->unpaid_order($booking_id);
		$order->update_status('on-hold');

		$lock_inserts = 0;
		$spy          = static function ($query) use (&$lock_inserts, $booking_id) {
			if (str_contains((string) $query, 'INSERT') && str_contains((string) $query, 'mhmrentiva_refund_lock_' . $booking_id)) {
				++$lock_inserts;
			}
			return $query;
		};
		add_filter('query', $spy);
		$order->update_status('cancelled');
		remove_filter('query', $spy);

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $lock_inserts, 'No money, no lock.');
		$this->assertSame(0, $this->log_count($booking_id, 'error'));
	}

	public function test_fully_refunded_order_cancel_does_not_park(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '300' ));

		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META), 'Nothing refundable never marks: a deleted refund brings the money back.');
	}

	public function test_partially_refunded_order_cancelled_parks(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '100' ));

		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
	}

	/**
	 * @dataProvider flow_states
	 */
	public function test_refund_flow_states_are_left_alone(string $state): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, $state);

		$order->update_status('cancelled');

		$this->assertSame($state, RefundStatus::get($booking_id));
		$this->assertSame(0, $this->log_count($booking_id, 'error'));
		$this->assertSame(0, $this->review_mails);
		$this->assertFalse($this->has_note($order, 'holds paid money'));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function flow_states(): array
	{
		return array(
			'pending'         => array( RefundStatus::PENDING ),
			'failed'          => array( RefundStatus::FAILED ),
			'partial failure' => array( RefundStatus::PARTIAL_FAILURE ),
			'needs review'    => array( RefundStatus::NEEDS_REVIEW ),
			'manual pending'  => array( RefundStatus::MANUAL_PENDING ),
		);
	}

	public function test_closed_review_gets_a_note_and_an_error_not_a_park(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);

		$order->update_status('cancelled');

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'retained_after_no_refund_decision'));
	}

	/**
	 * @dataProvider decided_states
	 */
	public function test_decided_refund_logs_info_only(string $state): void
	{
		SettingsCore::set('mhmrentiva_log_level', 'info');
		list($booking_id, $order) = $this->paid_booking();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '100' ));
		update_post_meta($booking_id, RefundStatus::META_KEY, $state);

		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame($state, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->log_count($booking_id, 'info', 'retained_under_refund_decision'));
		$this->assertSame(0, $this->log_count($booking_id, 'error'), implode("
---
", $this->log_texts($booking_id, 'error')));
		$this->assertFalse($this->has_note($order, 'holds paid money'));
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function decided_states(): array
	{
		return array(
			'completed'            => array( RefundStatus::COMPLETED ),
			'completed manually'   => array( RefundStatus::COMPLETED_MANUALLY ),
			'completed externally' => array( RefundStatus::COMPLETED_EXTERNALLY ),
		);
	}

	public function test_lock_refused_logs_hourly_check_error(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->plant_foreign_lock($booking_id);

		$order->update_status('cancelled');

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'lock_refused'));
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META));
	}

	public function test_write_refusal_logs_one_error(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$refuse = static function ($check, $object_id, $meta_key) {
			return RefundStatus::META_KEY === $meta_key ? false : $check;
		};
		add_filter('update_post_metadata', $refuse, 10, 3);
		add_filter('add_post_metadata', $refuse, 10, 3);

		$order->update_status('cancelled');

		remove_filter('update_post_metadata', $refuse, 10);
		remove_filter('add_post_metadata', $refuse, 10);

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(1, $this->log_count($booking_id, 'error'));
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META));
	}

	public function test_reopen_keeps_review_and_notes(): void
	{
		list($booking_id, $order) = $this->paid_booking(true);
		$order->update_status('cancelled');
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));

		wc_get_order($order->get_id())->update_status('processing');

		$this->assertNotSame(Status::CANCELLED, Status::get($booking_id), 'The dates were free: the booking lives again.');
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'The review is left alone.');
		$this->assertTrue($this->has_note($order, 'The order was reopened; the refund review is still open.'));
		$fresh = wc_get_order($order->get_id());
		$this->assertSame('', (string) $fresh->get_meta(CancelledOrderRefundReview::MARK_META));
		$this->assertSame('', $fresh->get_meta(CancelledOrderRefundReview::NOTED_META));
	}

	public function test_reopen_when_vehicle_taken_keeps_cancelled_and_review(): void
	{
		list($booking_id, $order) = $this->paid_booking(true);
		$order->update_status('cancelled');

		$rival = $this->booking(Status::CONFIRMED);
		$this->copy_window($booking_id, $rival);

		wc_get_order($order->get_id())->update_status('processing');

		$this->assertSame(Status::CANCELLED, Status::get($booking_id));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertFalse($this->has_note($order, 'The order was reopened; the refund review is still open.'));
	}

	public function test_cancel_pending_cancel_cycle_clears_marks_and_notes_again(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);

		$order->update_status('cancelled');
		wc_get_order($order->get_id())->update_status('pending');
		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame(2, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(0, $this->review_mails);
	}

	public function test_completed_booking_cancel_parks_even_if_status_refuses(): void
	{
		list($booking_id, $order) = $this->paid_booking(false, Status::COMPLETED);

		$order->update_status('cancelled');

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_policy_decision_then_booking_cancel_keeps_the_paid_order(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);

		Status::update_status($booking_id, Status::CANCELLED, 0);

		$this->assertSame('processing', wc_get_order($order->get_id())->get_status(), 'The booking sync does not cancel a paid order.');
		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertFalse($this->has_note($order, 'holds paid money'));
	}

	public function test_order_without_rental_items_gets_no_meta(): void
	{
		$booking_id = $this->booking();
		$order      = $this->create_paid_order_for_booking($booking_id, '300');
		// No booking id on the line item: the shape of a store order and of
		// the checkout refusals that cancel before a booking is linked.

		$order->update_status('cancelled');

		$fresh = wc_get_order($order->get_id());
		$this->assertSame('', (string) $fresh->get_meta(CancelledOrderRefundReview::MARK_META));
		$this->assertSame('', $fresh->get_meta(CancelledOrderRefundReview::NOTED_META));
		$this->assertSame('', RefundStatus::get($booking_id));
	}

	public function test_one_order_two_bookings_parks_each(): void
	{
		$first  = $this->booking();
		$second = $this->booking();
		$order  = $this->create_paid_order_for_booking($first, '300');
		$extra  = new \WC_Order_Item_Product();
		$extra->set_product($this->ensure_booking_product('300'));
		$extra->set_quantity(1);
		$extra->set_total(200);
		$order->add_item($extra);
		$order->calculate_totals();
		$order->save();
		$items = array_values($order->get_items());
		$items[0]->add_meta_data('_mhmrentiva_booking_id', $first, true);
		$items[0]->save();
		$items[1]->add_meta_data('_mhmrentiva_booking_id', $second, true);
		$items[1]->save();
		update_post_meta($second, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second));
		$this->assertSame(2, $this->review_mails, 'One mail per booking.');
	}

	public function test_remaining_order_branch_keeps_the_booking_and_lists_its_error(): void
	{
		$booking_id = $this->booking();
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
		$deposit = $this->create_paid_order_for_booking($booking_id, '300');
		$this->wire($deposit, $booking_id);
		$remaining = $this->create_paid_order_for_booking($booking_id, '700');
		$this->wire($remaining, $booking_id);
		$remaining->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remaining->save();
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remaining->get_id());

		$remaining->update_status('cancelled');

		$this->assertSame(Status::CONFIRMED, Status::get($booking_id));
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'paid_remaining_order_cancelled'));
		$this->assertTrue(CancelledOrderRefundReview::is_noted(wc_get_order($remaining->get_id()), $booking_id));
		$this->assertSame('1', (string) wc_get_order($remaining->get_id())->get_meta(CancelledOrderRefundReview::MARK_META), 'A remaining-payment order is settled by its nature.');
	}

	public function test_reopened_booking_box_shows_no_refund_due_button(): void
	{
		list($booking_id, $order) = $this->paid_booking(true);
		$order->update_status('cancelled');
		wc_get_order($order->get_id())->update_status('processing');
		$this->assertNotSame(Status::CANCELLED, Status::get($booking_id));

		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
		ob_start();
		\MHMRentiva\Admin\Booking\Meta\BookingRefundMetaBox::render(get_post($booking_id));
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('No refund is due', $html);
	}

	public function test_double_refund_is_refused_after_review(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$order->update_status('cancelled');
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '300' ));

		$this->assertSame(0, PaymentState::forBooking($booking_id, true)->refundable());
		$admin = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($admin);
		$result = \MHMRentiva\Admin\Payment\Refunds\Service::processFullRefund($booking_id, 'test', $admin);

		$refused = $result instanceof \WP_Error || '1' !== (string) ( $result['mhmrentiva_refund'] ?? '' );
		$this->assertTrue($refused, 'Nothing is left to give back: ' . wp_json_encode($result instanceof \WP_Error ? $result->get_error_message() : $result));
		$this->assertSame('300.00', number_format((float) wc_get_order($order->get_id())->get_total_refunded(), 2, '.', ''), 'No second refund reached WooCommerce.');
	}

	public function test_sibling_paid_between_check_and_lock_does_not_park(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->update_status('cancelled');
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);

		$this->assertTrue(RefundLock::acquire($booking_id));
		try {
			// Paid after any check made outside the lock.
			$sibling = $this->create_paid_order_for_booking($booking_id, '50');
			update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());
			update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $sibling->get_id());

			$outcome = CancelledOrderRefundReview::settle_locked($booking_id, wc_get_order($order->get_id()));
		} finally {
			RefundLock::release($booking_id);
		}

		$this->assertSame('none', $outcome);
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
	}

	public function test_trashed_booking_is_neither_parked_nor_marked(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		wp_trash_post($booking_id);

		$order->update_status('cancelled');

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META));
	}

	// ---------------------------------------------------------------------

	/**
	 * A confirmed, paid booking whose own order is wired the way checkout
	 * wires it (booking id on the line item).
	 *
	 * @return array{0: int, 1: \WC_Order}
	 */
	private function paid_booking(bool $with_window = false, string $status = Status::CONFIRMED): array
	{
		$booking_id = $this->booking($status);
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		if ($with_window) {
			$vehicle = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
			update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $vehicle);
			update_post_meta($booking_id, '_mhmrentiva_start_ts', time() + 3 * DAY_IN_SECONDS);
			update_post_meta($booking_id, '_mhmrentiva_end_ts', time() + 5 * DAY_IN_SECONDS);
		}

		$order = $this->create_paid_order_for_booking($booking_id, '300');
		$this->wire($order, $booking_id);

		return array( $booking_id, wc_get_order($order->get_id()) );
	}

	private function booking(string $status = Status::CONFIRMED): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking_id, '_mhmrentiva_status', $status);
		update_post_meta($booking_id, '_mhmrentiva_customer_email', 'renter@example.com');

		return $booking_id;
	}

	private function copy_window(int $from, int $to): void
	{
		foreach (array( '_mhmrentiva_vehicle_id', '_mhmrentiva_start_ts', '_mhmrentiva_end_ts' ) as $key) {
			update_post_meta($to, $key, get_post_meta($from, $key, true));
		}
		update_post_meta($to, '_mhmrentiva_payment_status', 'paid');
	}

	private function unpaid_order(int $booking_id): \WC_Order
	{
		$order = wc_create_order(array( 'status' => 'pending' ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('300'));
		$item->set_quantity(1);
		$item->set_total(300);
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();
		$this->wire($order, $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return wc_get_order($order->get_id());
	}

	private function wire(\WC_Order $order, int $booking_id): void
	{
		foreach ($order->get_items() as $item) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
			$item->save();
		}
	}

	private function plant_foreign_lock(int $booking_id): void
	{
		global $wpdb;
		$wpdb->query($wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			'mhmrentiva_refund_lock_' . $booking_id,
			'someone-else:' . time()
		));
	}

	private function note_count(\WC_Order $order, string $needle): int
	{
		$count = 0;
		foreach (wc_get_order_notes(array( 'order_id' => $order->get_id() )) as $note) {
			if (str_contains((string) $note->content, $needle)) {
				++$count;
			}
		}

		return $count;
	}

	private function has_note(\WC_Order $order, string $needle): bool
	{
		return $this->note_count($order, $needle) > 0;
	}

	/** @return list<string> */
	private function log_texts(int $booking_id, string $level): array
	{
		$out = array();
		foreach (get_posts(array( 'post_type' => PostType::TYPE, 'posts_per_page' => -1, 'post_status' => 'publish' )) as $log) {
			if ($level === get_post_meta($log->ID, '_mhmrentiva_log_level', true) && $booking_id === (int) get_post_meta($log->ID, '_mhmrentiva_log_booking_id', true)) {
				$out[] = $log->post_title . ' | ' . $log->post_content;
			}
		}

		return $out;
	}

	private function log_count(int $booking_id, string $level, string $reason = ''): int
	{
		$count = 0;
		foreach (get_posts(array( 'post_type' => PostType::TYPE, 'posts_per_page' => -1, 'post_status' => 'publish' )) as $log) {
			if ($level !== get_post_meta($log->ID, '_mhmrentiva_log_level', true)) {
				continue;
			}
			$linked = (int) get_post_meta($log->ID, '_mhmrentiva_log_booking_id', true);
			$named  = str_contains($log->post_content, '"booking_id": ' . $booking_id);
			if ($booking_id !== $linked && ! $named) {
				continue;
			}
			if ('' !== $reason && ! str_contains($log->post_content, '"reason": "' . $reason . '"')) {
				continue;
			}
			++$count;
		}

		return $count;
	}
}
