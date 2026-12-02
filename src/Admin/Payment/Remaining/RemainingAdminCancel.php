<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\BookingActionGuard;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * "Cancel without refund": the administrator's decision on an online booking
 * whose remainder went unpaid and that the system leaves to a person -- a hold
 * whose 24 hours for the customer ran out, or a bank transfer for the
 * remainder still waiting after the deadline.
 *
 * It is the cancellation the expiry makes at the deadline, asked for by a
 * person: the same cancellation, attributed to no actor that may move money,
 * so nothing is refunded and what was paid stays with the site; the customer
 * gets the expiry's e-mail. It is offered and accepted only while the
 * customer has no right left to a free cancellation
 * (RemainingHold::cancel_allowed_without_refund()), and the cancellation asks
 * that once more under the booking's lock.
 */
final class RemainingAdminCancel {

	/** The AJAX action. */
	public const ACTION = 'mhmrentiva_cancel_without_refund';

	/** Where the cancellation came from, as the booking records it. */
	public const SURFACE = 'remaining_admin_no_refund';

	private const NONCE_ACTION = 'mhmrentiva_deposit_management_action';

	public static function register(): void
	{
		add_action('wp_ajax_' . self::ACTION, array( self::class, 'ajax_cancel' ));
	}

	/**
	 * Why this booking may not be cancelled without refund now; null when it
	 * may. The one rule the button, the AJAX handler and the cancellation's
	 * own check under the lock ask.
	 *
	 * @param bool $lock Inside the cancellation's transaction: the booking's
	 *                   meta read with locking reads, its orders afresh.
	 * @throws \RuntimeException Under $lock, when a read failed or a row stayed locked elsewhere.
	 */
	public static function refusal(int $booking_id, bool $lock = false): ?\WP_Error
	{
		wp_cache_delete($booking_id, 'post_meta');

		if (RemainingPolicy::ONLINE !== self::read($booking_id, RemainingPolicy::BOOKING_META, $lock)
			|| ! in_array(self::read($booking_id, '_mhmrentiva_status', $lock), array( Status::PENDING, Status::CONFIRMED ), true)) {
			return self::refused(__('Only an open booking whose remaining payment is collected online can be cancelled without refund.', 'mhm-rentiva'));
		}

		if (RemainingHold::CAUSE_RECORDS === RemainingHold::cause($booking_id, $lock)) {
			return self::refused(__('This booking\'s payments cannot be checked against its orders. Settle it in WooCommerce first.', 'mhm-rentiva'));
		}

		if (! RemainingHold::cancel_allowed_without_refund($booking_id, $lock)) {
			return self::refused(__('The customer can still pay or cancel free of charge, or the amount due came from a change they did not ask for. It cannot be cancelled without refund now.', 'mhm-rentiva'));
		}

		// Read as the expiry reads it: no deadline, or one that cannot be
		// read, has not passed.
		$deadline = RemainingSchedule::to_ts(self::read($booking_id, RemainingFreeze::DEADLINE_META, $lock));
		if (null === $deadline || max($deadline, (int) RemainingHold::free_cancel_until($booking_id, $lock)) > time()) {
			return self::refused(__('The payment deadline of this booking has not passed yet.', 'mhm-rentiva'));
		}

		// Every order read again, past the copies this request has loaded.
		$state = PaymentState::forBooking($booking_id, true);
		if ($state->isUnattributable() || $state->isMixedCurrency()) {
			return self::refused(__('This booking\'s payments cannot be checked against its orders. Settle it in WooCommerce first.', 'mhm-rentiva'));
		}

		$total = RemainingPaymentHandler::debt_minor( (float) self::read($booking_id, '_mhmrentiva_total_price', $lock));
		$due   = RemainingPaymentHandler::online_due_minor($booking_id);
		if ($due <= 0 || $due >= $total) {
			// Paid, or nothing taken yet: there is no paid deposit to keep.
			return self::refused(__('Only a booking with a paid deposit and an unpaid remainder can be cancelled without refund.', 'mhm-rentiva'));
		}

		// What the expiry leaves to a person (RemainingSchedule::verdict()):
		// records that do not say what is owed.
		$link = RemainingPaymentHandler::online_link_refusal($booking_id);
		if (null !== $link && in_array($link->get_error_code(), array( 'mhmrentiva_remaining_unattributable', 'mhmrentiva_remaining_records_mismatch' ), true)) {
			return self::refused(__('This booking\'s payments cannot be checked against its orders. Settle it in WooCommerce first.', 'mhm-rentiva'));
		}

		return null;
	}

	/**
	 * Can the current user be offered the button on this booking?
	 */
	public static function offered(int $booking_id): bool
	{
		return 'mhmrentiva_booking' === get_post_type($booking_id)
			&& RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id)
			&& current_user_can('edit_post', $booking_id)
			&& MoneyAuthorization::mayMoveMoney($booking_id, get_current_user_id(), 'admin_deposit')
			&& null === self::refusal($booking_id);
	}

	/**
	 * `wp_ajax_mhmrentiva_cancel_without_refund`.
	 */
	public static function ajax_cancel(): void
	{
		// Line-local nonce check, redundant by design (as in
		// DepositManagementAjax): BookingActionGuard is authoritative.
		check_ajax_referer(self::NONCE_ACTION, 'nonce', false);

		$booking_id = BookingActionGuard::authorize(self::NONCE_ACTION);
		if (! $booking_id) {
			return;
		}
		if (! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(array( 'message' => __('You do not have permission for this action.', 'mhm-rentiva') ));
		}

		$user_id = get_current_user_id();
		if (! MoneyAuthorization::mayMoveMoney($booking_id, $user_id, 'admin_deposit')) {
			wp_send_json_error(array( 'message' => __('You do not have permission for this action.', 'mhm-rentiva') ));
		}

		$refusal = self::refusal($booking_id);
		if (null !== $refusal) {
			wp_send_json_error(array( 'message' => $refusal->get_error_message() ));
		}

		// The reason is the history's record of a cancellation that keeps the
		// customer's money; the screen requires it and so does this handler,
		// rather than filling in a stock sentence for a request without one.
		$reason = trim(VerifiedRequest::from($_POST)->textarea('reason')); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by BookingActionGuard::authorize() above.
		if ('' === $reason) {
			wp_send_json_error(array( 'message' => __('Enter the reason for the booking history first.', 'mhm-rentiva') ));
		}

		$result = self::cancel($booking_id, $reason);
		if (is_wp_error($result)) {
			wp_send_json_error(array( 'message' => $result->get_error_message() ));
		}

		$user = wp_get_current_user();
		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: 1: name of the administrator, 2: the reason they gave. */
				__('Cancelled without refund by %1$s: %2$s', 'mhm-rentiva'),
				'' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login,
				$reason
			),
			'status_change',
			$user_id
		);

		wp_send_json_success(array( 'message' => __('Booking cancelled. Nothing was refunded.', 'mhm-rentiva') ));
	}

	/**
	 * The expiry's cancellation: no actor that may move money, so no refund
	 * starts, and the customer gets the expiry's e-mail instead of the plain
	 * cancellation notice.
	 *
	 * @return array{cancelled: bool, problems: array<int, string>}|\WP_Error
	 */
	private static function cancel(int $booking_id, string $reason)
	{
		$result = BookingNotifications::with_customer_cancel_notice_owned(
			$booking_id,
			static function () use ($booking_id, $reason) {
				return CancellationHandler::cancel_booking($booking_id, 0, $reason, true, true, self::SURFACE);
			}
		);

		if (! is_wp_error($result)) {
			RemainingSchedule::mail_expired($booking_id);
		}

		return $result;
	}

	private static function read(int $booking_id, string $key, bool $lock): string
	{
		return $lock ? BookingMetaReader::one($booking_id, $key, true) : (string) get_post_meta($booking_id, $key, true);
	}

	private static function refused(string $message): \WP_Error
	{
		return new \WP_Error('mhmrentiva_cancel_without_refund_refused', $message);
	}
}
