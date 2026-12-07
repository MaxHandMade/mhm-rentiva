<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundReview;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\WooCommerce\CancelledOrderRefundReview;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Utilities\Uninstall\Uninstaller;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The hourly check: whatever the order status change could not finish --
 * a request that died, a lock held elsewhere, a delayed event -- it finds
 * again from the state of the cancelled order, and it never changes a
 * booking's status or reopens a closed review.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CancelledOrderRefundReview
 */
final class CancelledOrderReconcilerTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $review_mails = 0;

	/** @var callable|null */
	private $query_hook = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->review_mails = 0;
		add_filter('pre_wp_mail', array( $this, 'count_mail' ), 10, 2);
		$this->query_hook = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->query_hook);
		delete_option(CancelledOrderRefundReview::CURSOR_OPTION);
	}

	public function tearDown(): void
	{
		remove_filter('pre_wp_mail', array( $this, 'count_mail' ), 10);
		remove_filter('query', $this->query_hook);
		if (false === has_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ))) {
			add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		}
		CancelledOrderRefundReview::reset_for_tests();

		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		delete_option('mhmrentiva_settings');
		delete_option(CancelledOrderRefundReview::CURSOR_OPTION);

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

	public function test_reconciler_parks_when_the_cancel_request_died(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		Status::update_status($booking_id, Status::CANCELLED, 0);

		$totals = CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $totals['parked']);
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(Status::CANCELLED, Status::get($booking_id));
		$this->assertSame(1, $this->review_mails);
		$this->assertTrue($this->marked($order));
	}

	public function test_reconciler_parks_when_the_request_died_before_the_booking_cancel(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(Status::CONFIRMED, Status::get($booking_id), 'The check never changes a booking status.');
	}

	public function test_lock_refused_then_reconciler_parks_once(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->plant_foreign_lock($booking_id);
		$order->update_status('cancelled');
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'lock_refused'));
		$this->clear_locks();

		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_unpaid_cancel_is_never_a_candidate(): void
	{
		$booking_id = $this->booking();
		$order      = wc_create_order(array( 'status' => 'pending' ));
		$this->add_line($order, $booking_id, 300);
		$order->update_status('cancelled');

		$this->assertNotContains($order->get_id(), CancelledOrderRefundReview::candidate_ids(null, null, 0, 100));
	}

	public function test_second_run_sees_no_candidate(): void
	{
		list(, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);

		CancelledOrderRefundReview::reconcile();
		$second = CancelledOrderRefundReview::reconcile();

		$this->assertSame(0, $second['recent'] + $second['old']);
		$this->assertSame(1, $this->review_mails);
	}

	public function test_closed_review_after_park_is_not_reopened_or_noted(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$order->update_status('cancelled');
		$this->assertTrue($this->marked($order), 'Marked in the pass that parked it.');
		$this->close_review($booking_id);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(0, $this->note_count($order, 'holds paid money'));
		$this->assertSame(0, $this->log_count($booking_id, 'error'));
	}

	public function test_closed_review_reopen_recancel_notes_once(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		$order->update_status('cancelled');
		wc_get_order($order->get_id())->update_status('pending');
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(2, $this->note_count($order, 'already has a "no refund is due" decision'), 'One per cancellation.');
		$this->assertSame(0, $this->review_mails);
	}

	public function test_delayed_event_after_reconciler_park_and_dismiss(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		CancelledOrderRefundReview::reconcile();
		$this->close_review($booking_id);

		CancelledOrderRefundReview::on_booking_order_cancelled($booking_id, wc_get_order($order->get_id()));

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'retained_after_no_refund_decision'));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_reopened_order_is_not_a_candidate(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->plant_foreign_lock($booking_id);
		$order->update_status('cancelled');
		$this->clear_locks();
		$this->reopen_without_listener($order);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
	}

	public function test_decided_refund_info_written_by_reconciler_when_event_died(): void
	{
		SettingsCore::set('mhmrentiva_log_level', 'info');
		list($booking_id, $order) = $this->paid_booking();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '100' ));
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::COMPLETED);
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $this->log_count($booking_id, 'info', 'retained_under_refund_decision'));
		$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($booking_id));
	}

	public function test_sweep_park_then_admin_cancel_does_not_mail_twice(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->assertTrue(RefundReview::park($booking_id, 'auto_cancel', false));
		$order->update_status('cancelled');
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_paid_remaining_order_cancel_is_marked_with_its_error(): void
	{
		list($booking_id, $deposit) = $this->paid_booking();
		$remaining = $this->create_paid_order_for_booking($booking_id, '700');
		$this->wire($remaining, $booking_id);
		$remaining->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remaining->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remaining->get_id());
		$this->cancel_without_listener(wc_get_order($remaining->get_id()));

		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(Status::CONFIRMED, Status::get($booking_id));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'paid_remaining_order_cancelled'));
		$this->assertTrue($this->marked($remaining));
	}

	public function test_deposit_cancel_with_paid_remaining_sibling_is_marked_untouched(): void
	{
		list($booking_id, $deposit) = $this->paid_booking();
		$remaining = $this->create_paid_order_for_booking($booking_id, '700');
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remaining->get_id());
		$deposit->update_status('cancelled');

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(Status::CONFIRMED, Status::get($booking_id), 'A paid sibling keeps the booking alive.');
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertTrue($this->marked($deposit));
	}

	public function test_two_bookings_one_order_both_parked_from_item_meta(): void
	{
		$first  = $this->booking();
		$second = $this->booking();
		$order  = $this->create_paid_order_for_booking($first, '300');
		$this->add_line($order, $second, 200);
		$items = array_values($order->get_items());
		$items[0]->add_meta_data('_mhmrentiva_booking_id', $first, true);
		$items[0]->save();
		update_post_meta($second, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second));
		$this->assertSame(2, $this->review_mails);
	}

	public function test_old_candidates_are_walked_by_the_cursor(): void
	{
		CancelledOrderRefundReview::set_batch_for_tests(5);
		$orders = $this->died_candidates(12);
		$this->backdate($orders, 49 * HOUR_IN_SECONDS);

		$runs = array();
		for ($i = 0; $i < 4; $i++) {
			$runs[] = CancelledOrderRefundReview::reconcile()['old'];
		}

		$this->assertSame(array( 5, 5, 2, 0 ), $runs);
		$this->assertSame(12, $this->review_mails);
		$this->assertSame(0, (int) get_option(CancelledOrderRefundReview::CURSOR_OPTION), 'An empty page turns the walk back to the start.');
	}

	public function test_recent_candidates_come_first_up_to_the_page_limit(): void
	{
		CancelledOrderRefundReview::set_batch_for_tests(5);
		$this->died_candidates(26);

		$first  = CancelledOrderRefundReview::reconcile();
		$second = CancelledOrderRefundReview::reconcile();

		$this->assertSame(20, $first['recent']);
		$this->assertSame(5, $first['old'], 'Settled orders leave the query: the walk takes the next five.');
		$this->assertSame(1, $second['recent']);
		$this->assertSame(26, $this->review_mails);
	}

	public function test_candidate_is_read_within_one_cursor_tour_even_when_recent_is_full(): void
	{
		CancelledOrderRefundReview::set_batch_for_tests(5);
		// Twenty candidates nothing can settle (fully refunded): they fill
		// the recent pages on every run and are never marked.
		$this->died_candidates(20, true);
		$late = $this->died_candidates(1);

		$parked = 0;
		for ($i = 0; $i < 6 && 0 === $parked; $i++) {
			$parked += CancelledOrderRefundReview::reconcile()['parked'];
		}

		$this->assertSame(1, $parked, 'The twenty-first candidate is reached by the walk.');
		$this->assertTrue($this->marked($late[0]));
	}

	public function test_cursor_advances_past_a_page_the_recent_branch_already_read(): void
	{
		CancelledOrderRefundReview::set_batch_for_tests(5);
		$orders = $this->died_candidates(5, true);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame((int) end($orders)->get_id(), (int) get_option(CancelledOrderRefundReview::CURSOR_OPTION));
	}

	public function test_lock_skipped_candidate_is_retried_not_marked(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		$this->plant_foreign_lock($booking_id);

		CancelledOrderRefundReview::reconcile();
		$this->assertFalse($this->marked($order));
		$this->assertSame(0, $this->log_count($booking_id, 'error'), 'A skipped candidate is retried, not logged.');

		$this->clear_locks();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertTrue($this->marked($order));
	}

	public function test_fully_refunded_order_is_not_marked_and_is_reread(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '300' ));
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertFalse($this->marked($order));

		$this->delete_refund($refund, $order);
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'The money came back; it is parked now.');
	}

	public function test_store_order_is_skipped_without_meta(): void
	{
		$order = $this->create_paid_order_for_booking($this->booking(), '300');
		$this->cancel_without_listener($order);

		CancelledOrderRefundReview::reconcile();

		$fresh = wc_get_order($order->get_id());
		$this->assertSame('', (string) $fresh->get_meta(CancelledOrderRefundReview::MARK_META));
		$this->assertSame('', $fresh->get_meta(CancelledOrderRefundReview::NOTED_META));
	}

	public function test_closed_review_note_written_by_reconciler_when_event_died(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		$this->cancel_without_listener($order);

		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'retained_after_no_refund_decision'));
		$this->assertTrue($this->marked($order));
	}

	public function test_event_note_is_not_repeated_by_reconciler(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		$order->update_status('cancelled');
		delete_post_meta($order->get_id(), CancelledOrderRefundReview::MARK_META);
		$fresh = wc_get_order($order->get_id());
		$fresh->delete_meta_data(CancelledOrderRefundReview::MARK_META);
		$fresh->save_meta_data();

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
	}

	public function test_park_without_mail_is_not_parked_again(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		$this->assertTrue(RefundLock::acquire($booking_id));
		RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'surface' => 'wc_order_cancelled' ));
		RefundLock::release($booking_id);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(0, $this->review_mails, 'The request died before its mail; the check does not park again.');
		$this->assertTrue($this->marked($order));
	}

	public function test_missing_booking_record_marks_trashed_does_not(): void
	{
		$order = $this->create_paid_order_for_booking($this->booking(), '300');
		$this->wire($order, 987654321);
		$this->cancel_without_listener(wc_get_order($order->get_id()));
		CancelledOrderRefundReview::reconcile();
		$this->assertTrue($this->marked($order), 'No record at all: nothing can ever be parked for it.');

		list($booking_id, $trashed) = $this->paid_booking();
		wp_trash_post($booking_id);
		$this->cancel_without_listener($trashed);
		CancelledOrderRefundReview::reconcile();
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertFalse($this->marked($trashed));

		wp_untrash_post($booking_id);
		CancelledOrderRefundReview::reconcile();
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
	}

	public function test_paid_sibling_is_rechecked_under_the_lock(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		$sibling = $this->create_unpaid_sibling($booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		$fired = false;
		$pay   = function ($query) use (&$fired, $booking_id, $sibling) {
			if (! $fired && str_contains((string) $query, 'INSERT IGNORE') && str_contains((string) $query, 'mhmrentiva_refund_lock_' . $booking_id)) {
				$fired = true; // One shot: paying below runs queries of its own.
				$sibling->set_date_paid(time());
				$sibling->save();
			}
			return $query;
		};
		add_filter('query', $pay);
		CancelledOrderRefundReview::reconcile();
		remove_filter('query', $pay);

		$this->assertTrue($fired, 'Premise: the payment landed between the check and the locked read.');
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
		$this->assertTrue($this->marked($order), 'A paid sibling is permanent: the order is settled.');
	}

	public function test_two_closed_reviews_on_one_order_get_two_notes(): void
	{
		$first  = $this->booking();
		$second = $this->booking();
		$order  = $this->create_paid_order_for_booking($first, '300');
		$this->add_line($order, $second, 200);
		$items = array_values($order->get_items());
		$items[0]->add_meta_data('_mhmrentiva_booking_id', $first, true);
		$items[0]->save();
		update_post_meta($second, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		update_post_meta($first, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		update_post_meta($second, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $this->note_count($order, 'booking #' . $first . ' already has'));
		$this->assertSame(1, $this->note_count($order, 'booking #' . $second . ' already has'));
	}

	public function test_closed_review_full_refund_then_refund_deleted(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::NOT_REQUIRED);
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '300' ));
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();
		$this->assertFalse($this->marked($order));
		$this->assertSame(0, $this->note_count($order, 'holds paid money'));

		$this->delete_refund($refund, $order);
		CancelledOrderRefundReview::reconcile();

		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'retained_after_no_refund_decision'));
	}

	public function test_park_mark_dismiss_reopen_recancel_died_notes_once(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$order->update_status('cancelled');
		$this->close_review($booking_id);
		wc_get_order($order->get_id())->update_status('pending');
		$this->cancel_without_listener(wc_get_order($order->get_id()));

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->note_count($order, 'already has a "no refund is due" decision'));
		$this->assertSame(1, $this->log_count($booking_id, 'error', 'retained_after_no_refund_decision'));
	}

	public function test_sweep_immediate_and_reconciler_together_park_once(): void
	{
		list($booking_id, $order) = $this->paid_booking();
		$this->plant_foreign_lock($booking_id);
		$this->assertFalse(RefundReview::park($booking_id, 'auto_cancel', false), 'The sweep meets the lock.');
		$order->update_status('cancelled');
		CancelledOrderRefundReview::reconcile();
		$this->clear_locks();
		$this->assertTrue(RefundReview::park($booking_id, 'auto_cancel', false));
		CancelledOrderRefundReview::reconcile();
		CancelledOrderRefundReview::on_booking_order_cancelled($booking_id, wc_get_order($order->get_id()));

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame(1, $this->review_mails);
	}

	public function test_upgrade_data_cancelled_paid_empty_status_is_parked(): void
	{
		// The shape an earlier version left: the order cancelled, the booking
		// cancelled with it, the money still there, no refund status.
		list($booking_id, $order) = $this->paid_booking();
		$this->cancel_without_listener($order);
		update_post_meta($booking_id, '_mhmrentiva_status', Status::CANCELLED);

		list($alive, $deposit) = $this->paid_booking();
		$remaining = $this->create_paid_order_for_booking($alive, '700');
		update_post_meta($alive, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($alive, '_mhmrentiva_remaining_order_id', $remaining->get_id());
		$this->cancel_without_listener($deposit);

		CancelledOrderRefundReview::reconcile();

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		$this->assertSame('', RefundStatus::get($alive));
		$this->assertSame(Status::CONFIRMED, Status::get($alive));
	}

	public function test_zero_refundable_with_paid_sibling_keeps_the_order_a_candidate(): void
	{
		list($booking_id, $deposit) = $this->paid_booking();
		$remaining = $this->create_paid_order_for_booking($booking_id, '700');
		$this->wire($remaining, $booking_id);
		$remaining->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remaining->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remaining->get_id());
		wc_create_refund(array( 'order_id' => $deposit->get_id(), 'amount' => '300' ));
		wc_create_refund(array( 'order_id' => $remaining->get_id(), 'amount' => '700' ));
		$this->cancel_without_listener(wc_get_order($remaining->get_id()));

		CancelledOrderRefundReview::reconcile();

		$this->assertFalse($this->marked($remaining), 'Nothing refundable never settles the order.');
		$this->assertSame(0, $this->log_count($booking_id, 'error', 'paid_remaining_order_cancelled'), 'No money, nothing to report.');
		$this->assertContains($remaining->get_id(), CancelledOrderRefundReview::candidate_ids(null, null, 0, 100));
	}

	public function test_event_is_scheduled_without_activation_and_cleared_on_deactivation(): void
	{
		wp_clear_scheduled_hook(CancelledOrderRefundReview::HOOK);

		CancelledOrderRefundReview::maybe_schedule();

		$this->assertNotFalse(wp_next_scheduled(CancelledOrderRefundReview::HOOK));
		$this->assertContains(CancelledOrderRefundReview::HOOK, Uninstaller::plugin_cron_hooks());
		wp_clear_scheduled_hook(CancelledOrderRefundReview::HOOK);
	}

	public function test_posts_store_query_finds_the_same_candidates(): void
	{
		global $wpdb;
		$now   = time();
		$make  = function (string $status, bool $paid, bool $marked, int $modified) use ($wpdb): int {
			$id = (int) self::factory()->post->create(array( 'post_type' => 'shop_order', 'post_status' => $status ));
			$wpdb->update($wpdb->posts, array( 'post_modified_gmt' => gmdate('Y-m-d H:i:s', $modified) ), array( 'ID' => $id ));
			if ($paid) {
				update_post_meta($id, '_date_paid', (string) $modified);
			}
			if ($marked) {
				update_post_meta($id, CancelledOrderRefundReview::MARK_META, '1');
			}
			return $id;
		};
		$hit      = $make('wc-cancelled', true, false, $now - 100);
		$marked   = $make('wc-cancelled', true, true, $now - 100);
		$unpaid   = $make('wc-cancelled', false, false, $now - 100);
		$old      = $make('wc-cancelled', true, false, $now - 3 * DAY_IN_SECONDS);
		$open     = $make('wc-processing', true, false, $now - 100);

		$recent = CancelledOrderRefundReview::candidate_ids_posts($now - DAY_IN_SECONDS, null, 0, 100);
		$this->assertContains($hit, $recent);
		$this->assertNotContains($marked, $recent);
		$this->assertNotContains($unpaid, $recent);
		$this->assertNotContains($old, $recent, 'Outside the window.');
		$this->assertNotContains($open, $recent);

		$all = CancelledOrderRefundReview::candidate_ids_posts(null, null, 0, 100);
		$this->assertContains($old, $all);
		$this->assertNotContains($hit, CancelledOrderRefundReview::candidate_ids_posts(null, null, $hit, 100), 'The id floor is exclusive.');
		$this->assertNotContains($hit, CancelledOrderRefundReview::candidate_ids_posts(null, $now - DAY_IN_SECONDS, 0, 100), 'Before the cutoff only.');
	}

	public function test_hpos_query_respects_both_time_bounds_and_the_id_floor(): void
	{
		list(, $recent) = $this->paid_booking();
		$this->cancel_without_listener($recent);
		list(, $old) = $this->paid_booking();
		$this->cancel_without_listener($old);
		$this->backdate(array( $old ), 3 * DAY_IN_SECONDS);
		$now = time();

		$window = CancelledOrderRefundReview::candidate_ids_hpos($now - DAY_IN_SECONDS, null, 0, 100);
		$this->assertContains($recent->get_id(), $window);
		$this->assertNotContains($old->get_id(), $window);

		$before = CancelledOrderRefundReview::candidate_ids_hpos(null, $now - DAY_IN_SECONDS, 0, 100);
		$this->assertContains($old->get_id(), $before);
		$this->assertNotContains($recent->get_id(), $before);

		$this->assertNotContains($recent->get_id(), CancelledOrderRefundReview::candidate_ids_hpos(null, null, $recent->get_id(), 100));
	}

	// ---------------------------------------------------------------------

	/**
	 * @return array{0: int, 1: \WC_Order}
	 */
	private function paid_booking(): array
	{
		$booking_id = $this->booking();
		$order      = $this->create_paid_order_for_booking($booking_id, '300');
		$this->wire($order, $booking_id);

		return array( $booking_id, wc_get_order($order->get_id()) );
	}

	private function booking(): int
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_status', Status::CONFIRMED);
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($booking_id, '_mhmrentiva_customer_email', 'renter@example.com');

		return $booking_id;
	}

	/**
	 * Paid bookings whose orders were cancelled by a request that died
	 * before the listener ran.
	 *
	 * @return list<\WC_Order>
	 */
	private function died_candidates(int $count, bool $fully_refunded = false): array
	{
		$orders = array();
		for ($i = 0; $i < $count; $i++) {
			list(, $order) = $this->paid_booking();
			if ($fully_refunded) {
				// Refunded first (WooCommerce moves it to refunded), then
				// cancelled: a candidate nothing can settle.
				wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '300' ));
				$order = wc_get_order($order->get_id());
			}
			$this->cancel_without_listener($order);
			$orders[] = wc_get_order($order->get_id());
		}

		return $orders;
	}

	private function cancel_without_listener(\WC_Order $order): void
	{
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->update_status('cancelled');
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
	}

	private function reopen_without_listener(\WC_Order $order): void
	{
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		wc_get_order($order->get_id())->update_status('processing');
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
	}

	/**
	 * After every write: a save refreshes the change time.
	 *
	 * @param list<\WC_Order> $orders
	 */
	private function backdate(array $orders, int $seconds): void
	{
		global $wpdb;
		$when = gmdate('Y-m-d H:i:s', time() - $seconds);
		foreach ($orders as $order) {
			$wpdb->update($wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => $when ), array( 'id' => $order->get_id() ));
			$wpdb->update($wpdb->posts, array( 'post_modified_gmt' => $when ), array( 'ID' => $order->get_id() ));
		}
		wp_cache_flush();
	}

	/** As the order screen does it: the refund goes, the order's cached totals with it. */
	private function delete_refund(\WC_Order_Refund $refund, \WC_Order $order): void
	{
		$refund->delete(true);
		wc_delete_shop_order_transients($order->get_id());
		wp_cache_flush();
	}

	private function close_review(int $booking_id): void
	{
		$this->assertTrue(RefundLock::acquire($booking_id));
		$this->assertTrue(RefundStatus::transition($booking_id, RefundStatus::NOT_REQUIRED, array( 'surface' => 'review_action' )));
		RefundLock::release($booking_id);
	}

	private function create_unpaid_sibling(int $booking_id): \WC_Order
	{
		$sibling = wc_create_order(array( 'status' => 'pending' ));
		$this->add_line($sibling, 0, 50);
		$sibling->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$sibling->save();
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $sibling->get_id());

		return wc_get_order($sibling->get_id());
	}

	private function add_line(\WC_Order $order, int $booking_id, int $total): void
	{
		$item = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product((string) $total));
		$item->set_quantity(1);
		$item->set_total($total);
		if ($booking_id > 0) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		}
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();
	}

	private function wire(\WC_Order $order, int $booking_id): void
	{
		foreach ($order->get_items() as $item) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
			$item->save();
		}
	}

	private function marked(\WC_Order $order): bool
	{
		return '1' === (string) wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::MARK_META);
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

	private function clear_locks(): void
	{
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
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

	/**
	 * Two requests each hold their own booking's lock and note the same
	 * order from objects loaded before either wrote: neither note may be
	 * lost, or that booking's note is written again later.
	 */
	public function test_notes_from_two_stale_order_objects_both_survive(): void
	{
		$order = wc_create_order(array( 'status' => 'cancelled' ));
		$first = wc_get_order($order->get_id());
		$other = wc_get_order($order->get_id());

		CancelledOrderRefundReview::add_noted($first, 101);
		CancelledOrderRefundReview::add_noted($other, 202);

		$fresh = wc_get_order($order->get_id());
		$this->assertTrue(CancelledOrderRefundReview::is_noted($fresh, 101), 'The first note was lost.');
		$this->assertTrue(CancelledOrderRefundReview::is_noted($fresh, 202));

		CancelledOrderRefundReview::add_noted($fresh, 101);
		$this->assertCount(2, wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::NOTED_META, false), 'One row per booking.');

		CancelledOrderRefundReview::forget_marks($fresh);
		$this->assertSame('', wc_get_order($order->get_id())->get_meta(CancelledOrderRefundReview::NOTED_META));
	}
}
