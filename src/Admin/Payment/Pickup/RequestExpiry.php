<?php
/**
 * Pay at pickup: until when a rental request waits for an answer.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

/**
 * The deadline of a request is kept where every booking keeps its payment
 * deadline: availability lets go of the vehicle by that same field.
 */
final class RequestExpiry {

	/** Hours the business has to answer: 24 unless the site says otherwise, 1 to 720. */
	private static function hours(): int
	{
		return max(1, min(720, (int) SettingsCore::get(PayAtPickup::HOURS_OPTION_KEY, 24)));
	}

	/** The approval time from now, or the pickup when that comes first. Unix time. */
	public static function deadline(int $now, int $start_ts): int
	{
		$deadline = $now + self::hours() * HOUR_IN_SECONDS;

		return $start_ts > $now ? min($deadline, $start_ts) : $deadline;
	}

	/**
	 * The deadline and the minutes it leaves, as a booking stores them.
	 *
	 * @return array<string, string>
	 */
	public static function values(int $now, int $start_ts): array
	{
		$deadline = self::deadline($now, $start_ts);

		return array(
			'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', $deadline),
			PaymentDeadline::WINDOW_META   => (string) (int) ceil( ( $deadline - $now ) / MINUTE_IN_SECONDS ),
		);
	}

	/**
	 * Give a waiting booking its deadline, inside the caller's transaction. One
	 * entered by staff has none: nobody promised its customer an answer.
	 *
	 * @throws \RuntimeException When it could not be stored.
	 */
	public static function write(int $booking_id, int $now): void
	{
		if ('admin_manual' === (string) get_post_meta($booking_id, '_mhmrentiva_created_via', true)) {
			return;
		}
		RequestGate::store($booking_id, self::values($now, WooCommerceBridge::booking_window($booking_id)[1]));
	}
}
