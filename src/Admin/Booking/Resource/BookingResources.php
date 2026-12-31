<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Finds the resource a booking, or a line about to become one, takes.
 *
 * Without a key the resource is the booking's vehicle, so every booking made
 * before 6.10.0 needs no migration. A key is answered by an add-on; one that
 * nobody answers is UnavailableResource, never "no vehicle, nothing to check".
 *
 * @since 6.10.0
 */
final class BookingResources {

	/**
	 * How much of the booking path asks the resource. 0: some paths still ask
	 * the vehicle, so an add-on must not sell anything else yet.
	 */
	public const CONTRACT = 0;

	/**
	 * The booking meta that holds the key. A vehicle's booking has none.
	 */
	public const META = '_mhmrentiva_resource';

	/**
	 * The entry of a cart line's or order line's booking data that holds the key.
	 */
	public const DATA_KEY = 'resource';

	/**
	 * The booking meta that holds the key of the cart line it was made for.
	 */
	public const LINE_META = '_mhmrentiva_line_key';

	/**
	 * The entry of a line's booking data that holds the same key, given when it
	 * enters the cart (WooCommerceBridge::add_booking_data_to_cart()). It is
	 * how a retried checkout finds the line's booking: an order line's id is
	 * new each time WooCommerce resumes an order, and two lines may take
	 * places on the same run. What takes no vehicle is not sold without it.
	 */
	public const LINE_KEY = 'line_key';

	/**
	 * Whether booking data names something else than a vehicle.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function is_named(array $booking_data): bool
	{
		return '' !== ( $booking_data[ self::DATA_KEY ] ?? '' );
	}

	/**
	 * The resource of booking data not booked yet.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function for_data(array $booking_data): BookingResource
	{
		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

		return self::is_named($booking_data)
			? self::answered($booking_data[ self::DATA_KEY ], $vehicle_id, $booking_data, 0)
			: self::vehicle($vehicle_id, WooCommerceBridge::is_transfer_booking($booking_data));
	}

	/**
	 * The resource of a booking.
	 */
	public static function for_booking(int $booking_id): BookingResource
	{
		$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		$key        = get_post_meta($booking_id, self::META, true);

		return '' !== $key
			? self::answered($key, $vehicle_id, array(), $booking_id)
			: self::vehicle($vehicle_id, BookingMeta::is_transfer_booking($booking_id));
	}

	private static function vehicle(int $vehicle_id, bool $transfer): BookingResource
	{
		return $vehicle_id > 0 ? new VehicleResource($vehicle_id, $transfer) : new UnavailableResource('');
	}

	/**
	 * @param mixed                $key
	 * @param array<string, mixed> $booking_data
	 */
	private static function answered($key, int $vehicle_id, array $booking_data, int $booking_id): BookingResource
	{
		if (! is_string($key)) {
			return new UnavailableResource('');
		}
		// Both: the vehicle would be taken without its lock.
		if ($vehicle_id > 0) {
			return new UnavailableResource($key);
		}

		/**
		 * Filters what a booking takes when it is not a vehicle of its own.
		 *
		 * Answer only for keys your add-on wrote, also while it may not sell:
		 * a booking already sold still has to be paid, confirmed and named.
		 * Sell nothing while BookingResources::CONTRACT is below 1: some paths
		 * do not ask the resource yet, and would confirm it unchecked.
		 *
		 * @since 6.10.0
		 *
		 * @param BookingResource|null $resource     The answer; null while nobody has one.
		 * @param string               $key          What the booking takes, "kind:id".
		 * @param array<string, mixed> $booking_data The line about to be booked; empty for a booking.
		 * @param int                  $booking_id   The booking; 0 for a line about to be booked.
		 */
		$resource = apply_filters('mhmrentiva_booking_resource', null, $key, $booking_data, $booking_id);

		return $resource instanceof BookingResource && $resource->key() === $key ? $resource : new UnavailableResource($key);
	}
}
