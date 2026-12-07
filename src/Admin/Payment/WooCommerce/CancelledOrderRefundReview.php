<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundReview;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Paid money on a booking whose own WooCommerce order was cancelled.
 *
 * The booking is cancelled with its order (the order status change does
 * that, unchanged); what this class adds is that the money it still holds
 * is never left without a trace: it is put up for refund review, or -- when
 * a refund decision was already made for the booking -- the order gets a
 * note and the log a line.
 *
 * Correctness rests on the state, not on an event: "own order cancelled,
 * no paid sibling, money still refundable, refund status empty" is read
 * again wherever it is checked, under the booking's refund lock. A
 * cancelled order whose bookings are all settled is marked so it is not
 * read again; the mark is removed whenever the order enters or leaves the
 * cancelled status.
 *
 * A review someone closed ("no refund is due") is never reopened here.
 * No path of this class changes a booking's status.
 */
final class CancelledOrderRefundReview {

	public const SURFACE = 'wc_order_cancelled';

	/** Order meta: every booking of this cancelled order is settled. */
	public const MARK_META = '_mhmrentiva_refund_reconciled';

	/** Order meta: booking ids whose retained money was already noted. */
	public const NOTED_META = '_mhmrentiva_refund_retained_noted';

	/** Refund states that mean the booking is in review or in a refund flow. */
	private const FLOW_STATES = array(
		RefundStatus::NEEDS_REVIEW,
		RefundStatus::PENDING,
		RefundStatus::FAILED,
		RefundStatus::PARTIAL_FAILURE,
		RefundStatus::MANUAL_PENDING,
	);

	/** Refund states that record a refund decision with its amount. */
	private const DECIDED_STATES = array(
		RefundStatus::COMPLETED,
		RefundStatus::COMPLETED_MANUALLY,
		RefundStatus::COMPLETED_EXTERNALLY,
	);

	/**
	 * Booking ids on the order's line items, each once.
	 *
	 * @return list<int>
	 */
	public static function booking_ids(\WC_Order $order): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			$id = (int) $item->get_meta('_mhmrentiva_booking_id');
			if ($id > 0) {
				$ids[ $id ] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * A booking record that exists and is not in the trash. A trashed
	 * booking can be restored, so it is neither parked nor a reason to
	 * stop looking at its order.
	 */
	public static function is_live_booking(int $booking_id): bool
	{
		$post = get_post($booking_id);

		return $post instanceof \WP_Post
			&& 'mhmrentiva_booking' === $post->post_type
			&& 'trash' !== $post->post_status;
	}

	/**
	 * The order is the booking's own: not a remaining-payment order, and no
	 * other order of the booking was ever paid. Both are permanent once true
	 * -- a payment date stays even when the money is later refunded.
	 */
	public static function preconditions_hold(int $booking_id, \WC_Order $order): bool
	{
		$order_id = (int) $order->get_id();

		return BookingQueryHelper::resolve_wc_order_id($booking_id) === $order_id
			&& '1' !== (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)
			&& ! WooCommerceBridge::has_paid_sibling_order($booking_id, $order_id);
	}

	/**
	 * The immediate attempt, right after the order status change cancelled
	 * the booking. Whatever it cannot do now -- a lock held elsewhere, a
	 * request that dies -- the hourly check finds from the state.
	 */
	public static function on_booking_order_cancelled(int $booking_id, \WC_Order $order): void
	{
		if (! self::is_live_booking($booking_id) || ! self::preconditions_hold($booking_id, $order)) {
			return;
		}

		$money = PaymentState::forBooking($booking_id, true)->refundable();
		if ($money <= 0) {
			return;
		}

		$status = RefundStatus::get($booking_id);
		$closed = RefundStatus::NOT_REQUIRED === $status || in_array($status, self::DECIDED_STATES, true);
		if ('' !== $status && ! $closed) {
			return;
		}

		if (! RefundLock::acquire($booking_id)) {
			if ('' === $status) {
				AdvancedLogger::error_linked(
					sprintf(
						/* translators: 1: order id, 2: amount still refundable, 3: booking id. */
						__('Cancelled order #%1$d holds paid money (%2$s); booking #%3$d could not be put up for refund review now. The hourly check will pick it up.', 'mhm-rentiva'),
						(int) $order->get_id(),
						self::amount($money, $order),
						$booking_id
					),
					$booking_id,
					array(
						'order_id' => (int) $order->get_id(),
						'surface'  => self::SURFACE,
						'reason'   => 'lock_refused',
					),
					AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			return;
		}

		try {
			self::settle_locked($booking_id, $order);
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/**
	 * Under the booking's refund lock: read everything again and park, note,
	 * or do nothing. Returns 'parked', 'noted' or 'none'.
	 */
	public static function settle_locked(int $booking_id, \WC_Order $order): string
	{
		if (! RefundLock::isHeld($booking_id)) {
			return 'none';
		}

		wp_cache_delete($booking_id, 'post_meta');
		$fresh = wc_get_order($order->get_id());
		if (! $fresh instanceof \WC_Order || 'cancelled' !== $fresh->get_status()) {
			return 'none';
		}

		if (! self::is_live_booking($booking_id) || ! self::preconditions_hold($booking_id, $fresh)) {
			return 'none';
		}

		$money = PaymentState::forBooking($booking_id, true)->refundable();
		if ($money <= 0) {
			return 'none';
		}

		$status = RefundStatus::get($booking_id);

		if ('' === $status) {
			if (! RefundReview::park_locked($booking_id, self::SURFACE, true)) {
				return 'none';
			}

			$note = __('The booking was cancelled; the amount paid was put up for refund review.', 'mhm-rentiva');
			$fresh->add_order_note($note);
			if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
				\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note($booking_id, $note, 'system');
			}

			return 'parked';
		}

		if (RefundStatus::NOT_REQUIRED === $status || in_array($status, self::DECIDED_STATES, true)) {
			self::note_retained_money($booking_id, $fresh, $status, $money);

			return 'noted';
		}

		return 'none';
	}

	/**
	 * The booking already has a refund decision and its cancelled order
	 * still holds money: make that visible once per booking and order. If
	 * the request dies between the note and the list update, the note can
	 * be written once more -- harmless.
	 */
	public static function note_retained_money(int $booking_id, \WC_Order $order, string $status, int $money): void
	{
		if (self::is_noted($order, $booking_id)) {
			return;
		}

		$order_id = (int) $order->get_id();
		$amount   = self::amount($money, $order);

		if (RefundStatus::NOT_REQUIRED === $status) {
			$message = sprintf(
				/* translators: 1: order id, 2: amount still refundable, 3: booking id. */
				__('Cancelled order #%1$d holds paid money (%2$s); booking #%3$d already has a "no refund is due" decision, so no review was opened. Review it by hand if a refund is due.', 'mhm-rentiva'),
				$order_id,
				$amount,
				$booking_id
			);
			$order->add_order_note($message);
			AdvancedLogger::error_linked(
				$message,
				$booking_id,
				array(
					'order_id' => $order_id,
					'amount'   => Money::toMajor($money),
					'surface'  => self::SURFACE,
					'reason'   => 'retained_after_no_refund_decision',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		} else {
			AdvancedLogger::info(
				sprintf(
					/* translators: 1: booking id, 2: amount kept. */
					__('Booking #%1$d was cancelled; the remaining %2$s is kept under the earlier refund decision.', 'mhm-rentiva'),
					$booking_id,
					$amount
				),
				array(
					'booking_id' => $booking_id,
					'order_id'   => $order_id,
					'surface'    => self::SURFACE,
					'reason'     => 'retained_under_refund_decision',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		}

		self::add_noted($order, $booking_id);
	}

	/**
	 * Mark the cancelled order as settled when every booking on it is: an
	 * existing booking with nothing refundable never settles it (a deleted
	 * WooCommerce refund brings the money back), and a trashed one never
	 * does either (it can be restored).
	 */
	public static function mark_if_settled(\WC_Order $order): bool
	{
		$ids = self::booking_ids($order);
		if (array() === $ids) {
			return false;
		}

		foreach ($ids as $booking_id) {
			wp_cache_delete($booking_id, 'post_meta');
			$post = get_post($booking_id);
			if (! $post instanceof \WP_Post) {
				continue; // No record at all: nothing can ever be parked for it.
			}
			if (! self::is_live_booking($booking_id)) {
				return false;
			}
			if (PaymentState::forBooking($booking_id, true)->refundable() <= 0) {
				return false;
			}
			if (! self::preconditions_hold($booking_id, $order)) {
				continue;
			}

			$status  = RefundStatus::get($booking_id);
			$settled = in_array($status, self::FLOW_STATES, true)
				|| ( '' !== $status && self::is_noted($order, $booking_id) );
			if (! $settled) {
				return false;
			}
		}

		$order->update_meta_data(self::MARK_META, '1');
		$order->save_meta_data();

		return true;
	}

	/** The order entered or left the cancelled status: read it afresh. */
	public static function forget_marks(\WC_Order $order): void
	{
		$order->delete_meta_data(self::MARK_META);
		$order->delete_meta_data(self::NOTED_META);
		$order->save_meta_data();
	}

	/**
	 * A cancelled order was reopened and its booking lives again while its
	 * review is still open: say so, and leave the review alone -- which
	 * flow opened it cannot be told, so closing it would be a guess.
	 */
	public static function note_reopened(int $booking_id, \WC_Order $order): void
	{
		$note = __('The order was reopened; the refund review is still open. If no refund is due, close it with "No refund is due".', 'mhm-rentiva');
		$order->add_order_note($note);
		if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
			\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note($booking_id, $note, 'system');
		}
	}

	public static function is_noted(\WC_Order $order, int $booking_id): bool
	{
		return in_array($booking_id, self::noted_ids($order), true);
	}

	public static function add_noted(\WC_Order $order, int $booking_id): void
	{
		$ids = self::noted_ids($order);
		if (in_array($booking_id, $ids, true)) {
			return;
		}
		$ids[] = $booking_id;
		$order->update_meta_data(self::NOTED_META, $ids);
		$order->save_meta_data();
	}

	/**
	 * @return list<int>
	 */
	private static function noted_ids(\WC_Order $order): array
	{
		$raw = $order->get_meta(self::NOTED_META, true);

		return array_values(array_map('intval', is_array($raw) ? $raw : array()));
	}

	private static function amount(int $minor, \WC_Order $order): string
	{
		return wp_strip_all_tags(wc_price( (float) Money::toMajor($minor), array( 'currency' => $order->get_currency() )));
	}
}
