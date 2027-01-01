<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Account;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The booking detail's "Progress" list.
 *
 * Drawn only from recorded facts: the post date, paid orders and their
 * WooCommerce paid date, the structured status-change entries of the
 * booking history (`status_to` + `at`), the cancellation record and the
 * planned pickup and return. A step that happened but has no recorded time
 * is drawn without one -- a time is never invented. The history's sentences
 * and staff notes (`note`, `customer_contact` ...) are never read.
 *
 * For a payment confirmed by hand (a bank transfer) WooCommerce's paid date
 * is when staff confirmed it, so the step says "Payment received", not when
 * the money reached the bank.
 *
 * Money that moved (payments, refunds) is shown as recorded: the gross
 * amount in the recorded currency (recorded_html()), never through the
 * cart's tax display -- a tax-exclusive store would otherwise show the net
 * of an amount that already includes tax.
 *
 * @since 6.4.0
 */
final class BookingTimeline {

	private const CONFIRMED_OR_LATER = array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED );

	/**
	 * `when` is there only for a pickup promised between two moments: its
	 * text, printed instead of `at` (its first moment).
	 *
	 * @return list<array{key: string, label: string, detail: ?string, at: ?int, done: bool, when?: string}>
	 */
	public static function for_booking(int $booking_id): array
	{
		$status  = Status::get($booking_id);
		$changes = self::status_changes($booking_id);
		$steps   = array();

		$created = get_post_time('U', true, $booking_id);
		$steps[] = self::step('received', __('Booking received', 'mhm-rentiva'), null, false !== $created ? (int) $created : null, true);

		foreach (self::payment_steps($booking_id) as $payment) {
			$steps[] = $payment;
		}

		$cancelled = in_array($status, array( Status::CANCELLED, Status::REFUNDED ), true);
		$no_show   = Status::NO_SHOW === $status;

		// Confirmation: drawn when the booking is (or was) confirmed, or while
		// it is still on its way there. A closed booking (cancelled, no-show)
		// shows it only when it is recorded -- never as a step still ahead.
		$confirmed_at = $changes[ Status::CONFIRMED ] ?? null;
		if (( ! $cancelled && ! $no_show ) || null !== $confirmed_at) {
			// A confirmation taken back (confirmed, then pending again) is a step still ahead.
			$confirmed_done = in_array($status, self::CONFIRMED_OR_LATER, true) || $cancelled || $no_show;
			$steps[]        = self::step(
				'confirmed',
				__('Confirmed', 'mhm-rentiva'),
				null,
				$confirmed_done ? $confirmed_at : null,
				$confirmed_done
			);
		}

		if ($cancelled) {
			$steps[] = self::step('cancelled', __('Cancelled', 'mhm-rentiva'), null, $changes[ Status::CANCELLED ] ?? self::cancelled_at($booking_id), true);

			$state      = PaymentState::forBooking($booking_id);
			$transfer   = AccountPaymentSummary::refund_to_transfer($booking_id, $state);
			$given_back = $state->ownRefunded() - $transfer;
			if ($given_back > 0) {
				$steps[] = self::step(
					'refunded',
					/* translators: %s: refunded amount. */
					sprintf(__('Refunded · %s', 'mhm-rentiva'), wp_strip_all_tags(self::recorded_html($given_back, $state->currency()))),
					null,
					self::local_mysql_ts( (string) get_post_meta($booking_id, '_mhmrentiva_refund_completed_at', true)),
					true
				);
			}
			if ($transfer > 0) {
				$steps[] = self::step(
					'refund_to_transfer',
					/* translators: %s: refund amount. */
					sprintf(__('Refund to be transferred · %s', 'mhm-rentiva'), wp_strip_all_tags(self::recorded_html($transfer, $state->currency()))),
					null,
					null,
					false
				);
			}

			return $steps;
		}

		// A no-show is closed: the pickup did not happen, so neither pickup
		// nor return is drawn as a step still ahead -- the outcome is.
		if ($no_show) {
			$steps[] = self::step('no_show', Status::get_label(Status::NO_SHOW), null, $changes[ Status::NO_SHOW ] ?? null, true);
			return $steps;
		}

		$planned = self::planned($booking_id);
		$span    = PickupSpan::of($booking_id);
		$pickup  = self::step('pickup', PickupWords::pickup(PickupWords::of_booking($booking_id)), null, $span['from'] ?? $planned['pickup'], in_array($status, array( Status::IN_PROGRESS, Status::COMPLETED ), true));
		$steps[] = null === $span ? $pickup : $pickup + array( 'when' => PickupSpan::text($span) );
		// A transfer ends where the customer gets out: no vehicle comes back.
		$end_label = BookingMeta::is_transfer_booking($booking_id) ? __('Arrival', 'mhm-rentiva') : __('Return', 'mhm-rentiva');
		$steps[]   = self::step('return', $end_label, null, $planned['return'], Status::COMPLETED === $status);

		if (Status::COMPLETED === $status) {
			$steps[] = self::step('completed', __('Completed', 'mhm-rentiva'), null, $changes[ Status::COMPLETED ] ?? null, true);
		}

		return $steps;
	}

	/**
	 * Planned pickup and return instants (Unix timestamps), null when the
	 * date is missing. Pickup time: CancellationHandler::pickup_time_for().
	 * Return time: `_mhmrentiva_end_time` -> `_mhmrentiva_dropoff_time`
	 * -> `_mhmrentiva_booking_dropoff_time`, else the pickup time (a rental
	 * returns at the hour it started, as the booking card shows it).
	 *
	 * @return array{pickup: ?int, return: ?int}
	 */
	public static function planned(int $booking_id): array
	{
		$pickup_time = CancellationHandler::pickup_time_for($booking_id);

		$return_time = $pickup_time;
		foreach (array( '_mhmrentiva_end_time', '_mhmrentiva_dropoff_time', '_mhmrentiva_booking_dropoff_time' ) as $key) {
			$value = trim( (string) get_post_meta($booking_id, $key, true));
			if (1 === preg_match('/^(\d{1,2}):(\d{2})/', $value, $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
				$return_time = sprintf('%02d:%s', (int) $m[1], $m[2]);
				break;
			}
		}

		$return_day = '';
		foreach (array( '_mhmrentiva_dropoff_date', '_mhmrentiva_booking_dropoff_date', '_mhmrentiva_end_date' ) as $key) {
			$value = trim( (string) get_post_meta($booking_id, $key, true));
			if (AccountBookingsView::is_day($value)) {
				$return_day = substr($value, 0, 10);
				break;
			}
		}

		$pickup_day = substr(trim( (string) get_post_meta($booking_id, '_mhmrentiva_pickup_date', true)), 0, 10);

		return array(
			'pickup' => AccountBookingsView::is_day($pickup_day) ? SiteTime::instant($pickup_day, $pickup_time) : null,
			'return' => self::shown_end('' !== $return_day ? SiteTime::instant($return_day, $return_time) : null, $booking_id),
		);
	}

	/**
	 * The end instant a customer is shown for a booking. Usually the end the
	 * booking keeps; an add-on may hold the vehicle past the moment the trip
	 * itself ends and print that moment instead.
	 *
	 * @param ?int $end_ts     The booking's own end instant, null when unknown.
	 * @param int  $booking_id Booking post ID.
	 * @return ?int The instant to print; the booking's own end (null when
	 *              unknown) unless a subscriber returned another instant.
	 */
	public static function shown_end(?int $end_ts, int $booking_id): ?int
	{
		/**
		 * Filters the end instant printed to the customer for a booking (My
		 * Account, the printable summary, the booking e-mails). The calendar
		 * and availability keep the booking's own end. A subscriber may
		 * replace the end, not hide it: anything but a positive integer keeps
		 * the booking's own end.
		 *
		 * The booking detail and the e-mails pass `_mhmrentiva_end_ts`; the
		 * timeline passes the return date and time it reads from the dropoff
		 * meta. A subscriber that moves the end returns its own instant
		 * rather than an offset of `$end_ts`, so every screen prints the same
		 * moment.
		 *
		 * @param ?int $end_ts     The booking's own end instant, null when unknown.
		 * @param int  $booking_id Booking post ID.
		 */
		$shown = apply_filters('mhmrentiva_booking_shown_end', $end_ts, $booking_id);

		return is_int($shown) && $shown > 0 ? $shown : $end_ts;
	}

	/**
	 * The latest recorded instant of each status reached, from the
	 * structured entries only (an entry without `status_to` is a sentence:
	 * not read).
	 *
	 * @return array<string, ?int>
	 */
	private static function status_changes(int $booking_id): array
	{
		$changes = array();
		foreach (BookingMeta::history_sorted($booking_id) as $entry) {
			if ('status_change' !== ( $entry['type'] ?? '' ) || empty($entry['status_to'])) {
				continue;
			}
			$changes[ (string) $entry['status_to'] ] = isset($entry['at']) ? (int) $entry['at'] : null;
		}

		return $changes;
	}

	/**
	 * One step per paid WooCommerce order (deposit / full payment / balance),
	 * or one undated step for money proven paid offline.
	 *
	 * @return list<array{key: string, label: string, detail: ?string, at: ?int, done: bool}>
	 */
	private static function payment_steps(int $booking_id): array
	{
		$state        = PaymentState::forBooking($booking_id);
		$remaining_id = (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
		$deposit_type = 'deposit' === (string) get_post_meta($booking_id, '_mhmrentiva_payment_type', true);
		$steps        = array();
		$first        = true;

		foreach ($state->orders() as $order_id) {
			$order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
			if (! $order instanceof \WC_Order) {
				continue;
			}

			// Each order in its own currency (a deposit and a balance can
			// differ), and of a shared order this booking's own lines.
			$amount = wp_strip_all_tags(self::recorded_html(PaymentState::ownTotalOf($order, $booking_id), (string) $order->get_currency()));
			// A remaining-payment order that is no longer the link paid a
			// balance too, even when it is the first paid order.
			if (( $remaining_id > 0 && $order_id === $remaining_id )
				|| '1' === (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)) {
				/* translators: %s: amount paid. */
				$label = sprintf(__('Balance paid · %s', 'mhm-rentiva'), $amount);
				$key   = 'balance_paid';
			} elseif ($first && $deposit_type) {
				/* translators: %s: amount paid. */
				$label = sprintf(__('Deposit paid · %s', 'mhm-rentiva'), $amount);
				$key   = 'deposit_paid';
			} else {
				/* translators: %s: amount paid. */
				$label = sprintf(__('Payment received · %s', 'mhm-rentiva'), $amount);
				$key   = 'payment_received';
			}

			$paid_at = $order->get_date_paid();
			$method  = trim( (string) $order->get_payment_method_title());
			$steps[] = self::step($key, $label, '' !== $method ? $method : null, null !== $paid_at ? $paid_at->getTimestamp() : null, true);
			$first   = false;
		}

		// Offline money (no paid order): its arrival time is not recorded.
		if (array() === $state->orders() && $state->paid() > 0) {
			$remaining = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
			$amount    = wp_strip_all_tags(self::recorded_html($state->paid(), $state->currency()));
			$steps[]   = $deposit_type && $remaining > 0
				/* translators: %s: amount paid. */
				? self::step('deposit_paid', sprintf(__('Deposit paid · %s', 'mhm-rentiva'), $amount), null, null, true)
				/* translators: %s: amount paid. */
				: self::step('payment_received', sprintf(__('Payment received · %s', 'mhm-rentiva'), $amount), null, null, true);
		}

		return $steps;
	}

	/**
	 * Money that moved, as recorded: the gross amount (minor units) in its
	 * recorded currency, with WooCommerce's price format and no tax display
	 * conversion. HTML (wc_price); callers strip it for plain labels.
	 */
	public static function recorded_html(int $minor, string $currency): string
	{
		$major = (float) Money::toMajor($minor);

		if (function_exists('wc_price')) {
			return (string) wc_price($major, '' !== $currency ? array( 'currency' => $currency ) : array());
		}

		return esc_html(\MHMRentiva\Admin\Core\CurrencyHelper::format_price($major, 2));
	}

	/**
	 * Every paid order of a booking, each in its own recorded currency, joined
	 * with " + " (HTML). The honest figure when the orders do not share a
	 * currency and no single sum exists.
	 *
	 * @param list<int> $order_ids Paid WooCommerce order ids.
	 */
	public static function recorded_orders_html(array $order_ids): string
	{
		$parts = array();
		foreach ($order_ids as $order_id) {
			$order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
			if ($order instanceof \WC_Order) {
				$parts[] = self::recorded_html(Money::toMinor($order->get_total()), (string) $order->get_currency());
			}
		}

		return implode(' + ', $parts);
	}

	/**
	 * A moment as the detail page writes it everywhere: "<date> · <time>",
	 * site formats and timezone; '' for none.
	 */
	public static function moment_text(?int $ts): string
	{
		if (null === $ts) {
			return '';
		}

		return wp_date( (string) get_option('date_format'), $ts) . ' · ' . wp_date( (string) get_option('time_format'), $ts);
	}

	/**
	 * `cancelled_at` of the cancellation record (site-local `Y-m-d H:i:s`).
	 */
	private static function cancelled_at(int $booking_id): ?int
	{
		$data = get_post_meta($booking_id, '_mhmrentiva_cancellation_data', true);

		return is_array($data) ? self::local_mysql_ts( (string) ( $data['cancelled_at'] ?? '' )) : null;
	}

	/**
	 * A site-local `Y-m-d H:i:s` (current_time('mysql')) as a timestamp.
	 */
	private static function local_mysql_ts(string $value): ?int
	{
		$value = trim($value);
		if (1 !== preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}(?::\d{2})?)/', $value, $m)) {
			return null;
		}

		return SiteTime::instant($m[1], $m[2]);
	}

	/**
	 * @return array{key: string, label: string, detail: ?string, at: ?int, done: bool}
	 */
	private static function step(string $key, string $label, ?string $detail, ?int $at, bool $done): array
	{
		return array(
			'key'    => $key,
			'label'  => $label,
			'detail' => $detail,
			'at'     => $at,
			'done'   => $done,
		);
	}
}
