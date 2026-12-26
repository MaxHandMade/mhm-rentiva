<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Puts a booking that holds paid money up for refund review.
 *
 * One function for every surface that does it (the automatic-cancel sweep,
 * its orphan backfill, a WooCommerce order the admin cancels): the status
 * write, the single operator e-mail and the error lines used to live in two
 * copies that had drifted apart -- one silent on a refused transition, the
 * other loud.
 *
 * Three outcomes, kept apart on purpose:
 * - recorded: refund_status went from empty to needs_review and the operator
 *   was mailed once (a mail that fails is logged; the review stands);
 * - refused by the matrix: the booking is already in the refund flow or a
 *   refund decision was made, nothing is written, and the caller decides
 *   whether that is worth a log line (a sweep that runs every five minutes
 *   would write the same line forever);
 * - refused by the database: RefundStatus::transition() logs that itself,
 *   so this class does not log it a second time.
 *
 * It opens no payment-history scope of its own; the caller holds one.
 */
final class RefundReview {

	/**
	 * Take the booking's refund lock and park it. False when the lock could
	 * not be taken (logged) or when nothing was parked.
	 */
	public static function park(int $booking_id, string $surface, bool $log_matrix_refusal = true): bool
	{
		if (! RefundLock::acquire($booking_id)) {
			self::log_lock_refused($booking_id, $surface);

			return false;
		}

		try {
			return self::park_locked($booking_id, $surface, $log_matrix_refusal);
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/**
	 * Put a booking up for review without the e-mail: that one says a
	 * cancelled booking still holds money, which is not true of every booking
	 * that has to be looked at. The review notice counts it. RefundStatus
	 * decides, by the reason (one of its REASON_* values), whether the
	 * booking's status allows it.
	 */
	public static function flag(int $booking_id, string $reason): bool
	{
		if (! RefundLock::acquire($booking_id)) {
			self::log_lock_refused($booking_id, $reason);

			return false;
		}

		try {
			return RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'reason' => $reason ));
		} finally {
			RefundLock::release($booking_id);
		}
	}

	private static function log_lock_refused(int $booking_id, string $surface): void
	{
		AdvancedLogger::error_linked(
			sprintf(
				/* translators: 1: booking id, 2: the surface that could not park this booking for review. */
				__('Refund lock refused for booking #%1$d (surface: %2$s): the booking holds paid money and could not park the booking for review -- its refund lock could not be taken. Another refund operation may still be running, or a lock left behind by one that did not finish is waiting to expire.', 'mhm-rentiva'),
				$booking_id,
				$surface
			),
			$booking_id,
			array(
				'surface' => $surface,
				'reason'  => 'lock_refused',
			),
			AdvancedLogger::CATEGORY_SYSTEM
		);
	}

	/**
	 * Park a booking whose refund lock the caller already holds.
	 *
	 * @return bool True only when this call recorded needs_review.
	 */
	public static function park_locked(int $booking_id, string $surface, bool $log_matrix_refusal): bool
	{
		if (! RefundLock::isHeld($booking_id)) {
			return false;
		}

		// The matrix has exactly one way into needs_review from a booking
		// nobody has decided on yet: from empty. Reading it first, under the
		// lock, tells a booking that is already in the refund flow apart
		// from a write the database refused -- transition() answers false
		// to both and logs only the second.
		wp_cache_delete($booking_id, 'post_meta');
		$from = RefundStatus::get($booking_id);

		if ('' !== $from) {
			if ($log_matrix_refusal) {
				AdvancedLogger::error_linked(
					sprintf(
						/* translators: 1: the surface, 2: the booking's current refund_status, which has no outgoing edge to NEEDS_REVIEW. */
						__("Refund NEEDS_REVIEW could not be recorded (surface: %1\$s): current refund_status is '%2\$s'.", 'mhm-rentiva'),
						$surface,
						$from
					),
					$booking_id,
					array(
						'surface' => $surface,
						'reason'  => 'needs_review_not_recorded',
					),
					AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			return false;
		}

		if (! RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'surface' => $surface ))) {
			return false;
		}

		// The bool is load-bearing: the notification returns false without
		// throwing when admin_email does not validate and when wp_mail()
		// fails, and nothing else would record that the operator was never
		// told the booking is holding paid money.
		$helper_exists = class_exists('\MHMRentiva\Helpers\NotificationHelper');
		$notified      = $helper_exists
			&& \MHMRentiva\Helpers\NotificationHelper::send_refund_needs_review_email($booking_id);

		if (! $notified) {
			AdvancedLogger::error_linked(
				sprintf(
					/* translators: 1: booking id, 2: the surface that parked this booking for review. */
					__('Refund review notification failed for booking #%1$d (surface: %2$s): the booking is parked in needs_review, but the notification e-mail could not be sent -- no one has been told that it is holding paid money.', 'mhm-rentiva'),
					$booking_id,
					$surface
				),
				$booking_id,
				array(
					'surface' => $surface,
					'reason'  => $helper_exists ? 'notification_failed' : 'helper_missing',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
		}

		return true;
	}
}
