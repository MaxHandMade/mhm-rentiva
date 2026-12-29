<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What a customer reads about a remainder that is paid online by a deadline.
 *
 * Every customer-facing surface takes its wording from here, so the sentence
 * is the same on the form, the checkout, the account and the e-mail. A booking
 * that is not collected online has no such copy: the helpers return null and
 * the surface keeps its pickup wording.
 */
final class RemainingCopy {

	/**
	 * The stored deadline of an online booking, as a Unix timestamp.
	 */
	public static function deadline_of(int $booking_id): ?int
	{
		if ($booking_id <= 0 || RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
			return null;
		}

		$stored = (string) get_post_meta($booking_id, RemainingFreeze::DEADLINE_META, true);
		if ('' === $stored) {
			return null;
		}

		$ts = strtotime($stored . ' UTC');

		return false === $ts ? null : $ts;
	}

	/**
	 * The deadline a booking made now for this vehicle and start would get, or
	 * null when the vehicle's remainder is collected at pickup.
	 */
	public static function deadline_before_booking(int $vehicle_id, int $start_ts, bool $transfer = false): ?int
	{
		if ($start_ts <= 0 || RemainingPolicy::ONLINE !== RemainingPolicy::for_vehicle($vehicle_id, $transfer)) {
			return null;
		}

		$hours = max(0, (int) SettingsCore::get('mhmrentiva_booking_cancellation_deadline_hours', 24));

		return CancellationWindow::from_start($start_ts, $hours);
	}

	/**
	 * "Online by {date}" for a booking, or null for a pickup booking.
	 */
	public static function due_label(int $booking_id): ?string
	{
		$ts = self::deadline_of($booking_id);

		return null === $ts ? null : self::due_label_at($ts);
	}

	/**
	 * "Online by {date}" for a deadline.
	 */
	public static function due_label_at(int $deadline_ts): string
	{
		/* translators: %s: date and time the remainder is due by. */
		return sprintf(__('Online by %s', 'mhm-rentiva'), self::date_text($deadline_ts));
	}

	/**
	 * What happens when the remainder is not paid by the deadline.
	 */
	public static function loss_sentence(int $deadline_ts): string
	{
		/* translators: %s: date and time the remainder is due by. */
		return sprintf(__('If the remainder is not paid by %s, the booking is cancelled and the deposit is not refunded.', 'mhm-rentiva'), self::date_text($deadline_ts));
	}

	/**
	 * Loss sentence of a booking, or null for a pickup booking.
	 */
	public static function loss_sentence_for(int $booking_id): ?string
	{
		$ts = self::deadline_of($booking_id);

		return null === $ts ? null : self::loss_sentence($ts);
	}

	private static function date_text(int $ts): string
	{
		return wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts);
	}
}
