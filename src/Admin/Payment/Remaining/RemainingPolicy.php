<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Settings\Core\SettingsCore;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Where the remainder of a deposit booking is collected.
 *
 * `pickup` is the long-standing flow: the balance is settled at hand-over.
 * `online` makes the customer pay it through the site by the end of the free
 * cancellation period.
 *
 * The policy for a vehicle comes from the site setting and may be raised by
 * integrations through a filter. A booking records the policy it was created
 * under, so later changes to the setting never reinterpret an existing booking.
 */
final class RemainingPolicy {

	public const PICKUP = 'pickup';
	public const ONLINE = 'online';

	public const OPTION       = 'mhmrentiva_booking_remaining_payment_policy';
	public const BOOKING_META = '_mhmrentiva_remaining_policy';

	/**
	 * Policy that applies to new bookings of a vehicle.
	 */
	public static function for_vehicle(int $vehicle_id): string
	{
		$policy = self::normalize( (string) SettingsCore::get(self::OPTION, self::PICKUP));

		/**
		 * Filters the remaining-payment policy of a vehicle.
		 *
		 * @param string $policy     'pickup' or 'online'.
		 * @param int    $vehicle_id Vehicle post ID.
		 */
		$policy = apply_filters('mhmrentiva_vehicle_remaining_policy', $policy, $vehicle_id);

		return self::normalize(is_string($policy) ? $policy : '');
	}

	/**
	 * Policy a booking was created under. Reads the stored meta only; a booking
	 * without it predates the setting and is a pickup booking.
	 */
	public static function of_booking(int $booking_id): string
	{
		return self::normalize( (string) get_post_meta($booking_id, self::BOOKING_META, true));
	}

	private static function normalize(string $value): string
	{
		return self::ONLINE === $value ? self::ONLINE : self::PICKUP;
	}
}
