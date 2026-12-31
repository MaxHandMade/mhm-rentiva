<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Account;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Emails\Notifications\RefundNotifications;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PickupView;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Where a booking's payment stands -- the one truth the booking detail's
 * payment line and the dashboard card both read.
 *
 * Money received means a paid amount or a paid order; the booking's status
 * does not decide it (a pending_payment booking with a paid order is paid).
 * "Refunded" is the whole payment returned, or a refund on a closed booking; a
 * partial refund on a live booking leaves the deposit or paid line standing,
 * and the payment box lists what was refunded.
 *
 * @since 6.4.0
 */
final class AccountPaymentSummary {

	public const REFUNDED = 'refunded';
	public const DEPOSIT  = 'deposit';
	public const PAID     = 'paid';
	public const AWAITING = 'awaiting';
	/** Nothing paid yet: the whole amount is due at pickup (PickupView::due_text()). */
	public const AT_PICKUP = 'at_pickup';
	public const NONE      = 'none';

	/**
	 * @return array{kind: string, money_received: bool, paid_minor: int, order_ids: list<int>, refunded_minor: int, remaining: float, currency: string}
	 */
	public static function for_booking(int $booking_id, string $status, ?PaymentState $state = null): array
	{
		$state          = $state ?? PaymentState::forBooking($booking_id);
		$money_received = $state->paid() > 0 || array() !== $state->orders();
		$remaining      = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
		$closed         = in_array($status, array( Status::CANCELLED, Status::REFUNDED ), true);

		if ($state->ownRefunded() > 0 && ( $closed || $state->ownRefunded() >= $state->ownPaid() )) {
			$kind = self::REFUNDED;
		} elseif ($money_received) {
			$kind = $remaining > 0 ? self::DEPOSIT : self::PAID;
		} elseif (PickupView::owes($booking_id)) {
			$kind = self::AT_PICKUP;
		} elseif (! $closed && '' === PickupView::state($booking_id)) {
			$kind = self::AWAITING;
		} else {
			$kind = self::NONE;
		}

		return array(
			'kind'           => $kind,
			'money_received' => $money_received,
			'paid_minor'     => $state->ownPaid(),
			'order_ids'      => array_map('intval', $state->orders()),
			'refunded_minor' => $state->ownRefunded(),
			'remaining'      => $remaining,
			'currency'       => $state->currency(),
		);
	}

	/**
	 * What of this booking's refund a person still has to transfer, in minor
	 * units. A refund the payment method cannot send is on record as soon as it
	 * is opened, but the customer has it only once the transfer is confirmed.
	 */
	public static function refund_to_transfer(int $booking_id, PaymentState $state): int
	{
		if (RefundStatus::MANUAL_PENDING !== RefundStatus::get($booking_id)) {
			return 0;
		}

		return min($state->ownRefunded(), RefundNotifications::hand_refunded_kurus($state, $booking_id));
	}

	/**
	 * The refund in one line, as plain text: what came back, and what is still
	 * to be transferred.
	 */
	public static function refund_line(int $booking_id, PaymentState $state): string
	{
		$text       = static fn(int $minor): string => wp_strip_all_tags(BookingTimeline::recorded_html($minor, $state->currency()));
		$transfer   = self::refund_to_transfer($booking_id, $state);
		$given_back = $state->ownRefunded() - $transfer;

		if ($transfer <= 0) {
			/* translators: %s: refunded amount. */
			return sprintf(__('%s refunded', 'mhm-rentiva'), $text($given_back));
		}
		if ($given_back <= 0) {
			/* translators: %s: refund amount. */
			return sprintf(__('Your refund of %s will be transferred to you', 'mhm-rentiva'), $text($transfer));
		}

		return sprintf(
			/* translators: 1: amount already refunded, 2: refund amount still to be transferred. */
			__('%1$s refunded, %2$s will be transferred to you', 'mhm-rentiva'),
			$text($given_back),
			$text($transfer)
		);
	}

	/**
	 * The payment-history date of a booking: the latest moment one of its orders
	 * was paid, else when the booking was created. 0 when neither is recorded.
	 *
	 * @param list<int> $order_ids
	 */
	public static function row_date_ts(int $booking_id, array $order_ids): int
	{
		$paid_at = 0;
		if (function_exists('wc_get_order')) {
			foreach ($order_ids as $order_id) {
				$order = wc_get_order($order_id);
				$date  = $order instanceof \WC_Order ? $order->get_date_paid() : null;
				if (null !== $date) {
					$paid_at = max($paid_at, $date->getTimestamp());
				}
			}
		}

		return $paid_at > 0 ? $paid_at : (int) get_post_timestamp($booking_id);
	}
}
