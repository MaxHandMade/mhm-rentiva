<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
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

	/** A vehicle of the site's own fleet. */
	public const SIDE_SITE = 'site';

	/** A vehicle a vendor lists on the site. */
	public const SIDE_VENDOR = 'vendor';

	/**
	 * Who rents the vehicle out: the site itself, or a vendor. A booking that
	 * has been paid stays on its side, since the payment was taken (and, for a
	 * vendor, shared) on that side's terms.
	 */
	public static function owner_side(int $vehicle_id): string
	{
		/**
		 * Filters who rents a vehicle out.
		 *
		 * @param string $side       'site' (the default) or 'vendor'.
		 * @param int    $vehicle_id Vehicle post ID.
		 */
		$side = apply_filters('mhmrentiva_vehicle_owner_side', self::SIDE_SITE, $vehicle_id);

		return self::SIDE_VENDOR === $side ? self::SIDE_VENDOR : self::SIDE_SITE;
	}

	/**
	 * Policy that applies to new bookings of a vehicle.
	 *
	 * @param bool $transfer A transfer; its requests have a setting of their own.
	 */
	public static function for_vehicle(int $vehicle_id, bool $transfer = false): string
	{
		$is_request = $transfer ? PayAtPickup::applies_to_transfer($vehicle_id) : PayAtPickup::applies_to_vehicle($vehicle_id);

		// Nothing of a pay at pickup request is collected through the site.
		return $is_request ? self::PICKUP : self::for_vehicle_outside_the_mode($vehicle_id);
	}

	/**
	 * The same for a booking that is no pay at pickup request: one made before
	 * the site turned that mode on is not reinterpreted by it.
	 */
	public static function for_vehicle_outside_the_mode(int $vehicle_id): string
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
