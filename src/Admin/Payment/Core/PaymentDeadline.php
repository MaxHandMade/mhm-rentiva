<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

use MHMRentiva\Admin\Settings\Core\SettingsCore;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The one place a booking's payment deadline is worked out.
 *
 * The deadline is stored on the booking (`_mhmrentiva_payment_deadline`, GMT)
 * and everyone reads that: availability, the calendar, the dashboard, the
 * e-mails, the payment confirmation and the automatic cancel. This class
 * only answers "how long does this payment method get" and "when is that".
 *
 * A bank transfer gets its own window, because a transfer is confirmed by a
 * person during working hours while a card payment is confirmed at once.
 * Left empty, the transfer window follows the general payment deadline --
 * so a site that never touches it behaves as before.
 */
final class PaymentDeadline {

	/** Setting: the bank transfer payment window in minutes; empty follows the general deadline. */
	public const TRANSFER_SETTING = 'mhmrentiva_booking_transfer_deadline_minutes';

	/** Booking meta: the minutes of the window its stored deadline was given. */
	public const WINDOW_META = '_mhmrentiva_payment_window_minutes';

	public const TRANSFER_MIN = 5;

	public const TRANSFER_MAX = 10080;

	/** The window a new site starts with: 24 hours. */
	public const TRANSFER_SUGGESTED = 1440;

	/**
	 * Payment methods confirmed by hand, like a bank transfer.
	 *
	 * @return list<string>
	 */
	public static function transfer_methods(): array
	{
		/**
		 * Payment methods that get the bank transfer payment window.
		 *
		 * @param array<int, string> $methods WooCommerce gateway ids. Default array( 'bacs' ).
		 */
		$methods = apply_filters('mhmrentiva_transfer_payment_methods', array( 'bacs' ));

		return array_values(array_filter(array_map('strval', (array) $methods), static fn(string $m): bool => '' !== $m));
	}

	public static function is_transfer(string $method): bool
	{
		return '' !== $method && in_array($method, self::transfer_methods(), true);
	}

	/** The general payment deadline in minutes, never below the floor. */
	public static function general_minutes(): int
	{
		$floor = (int) apply_filters('mhmrentiva_min_payment_deadline', 5);

		return max($floor, (int) SettingsCore::get('mhmrentiva_booking_payment_deadline_minutes', 30));
	}

	/** The bank transfer window in minutes; empty follows the general deadline. */
	public static function transfer_minutes(): int
	{
		$stored = SettingsCore::get(self::TRANSFER_SETTING, '');
		if (null === $stored || '' === $stored || ! is_numeric($stored)) {
			return self::general_minutes();
		}

		return max(self::TRANSFER_MIN, min(self::TRANSFER_MAX, (int) $stored));
	}

	public static function minutes_for(string $method): int
	{
		return self::is_transfer($method) ? self::transfer_minutes() : self::general_minutes();
	}

	/** The deadline for a payment by $method counted from $base_ts, GMT 'Y-m-d H:i:s'. */
	public static function for_method(int $base_ts, string $method): string
	{
		return gmdate('Y-m-d H:i:s', $base_ts + self::minutes_for($method) * MINUTE_IN_SECONDS);
	}

	/**
	 * Store the deadline and the window it was given, together.
	 *
	 * @return string The deadline written.
	 */
	public static function write(int $booking_id, int $base_ts, string $method): string
	{
		$deadline = self::for_method($base_ts, $method);
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', $deadline);
		update_post_meta($booking_id, self::WINDOW_META, (string) self::minutes_for($method));

		return $deadline;
	}
}
