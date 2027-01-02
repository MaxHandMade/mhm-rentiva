<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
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
	 * How much of the booking path asks the resource. 1: every path that
	 * sells, revives, confirms or restores a booking does, so an add-on may
	 * sell something else than a vehicle. Below 1 it must not.
	 */
	public const CONTRACT = 1;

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

	/** For room() and room_for(): it fits. */
	public const FREE = 'free';

	/** For room() and room_for(): it does not fit. */
	public const TAKEN = 'taken';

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

	/**
	 * Whether a booking names something else than a vehicle.
	 */
	public static function is_named_booking(int $booking_id): bool
	{
		return '' !== get_post_meta($booking_id, self::META, true);
	}

	/**
	 * Whether a booking takes no vehicle but names what it takes. One that
	 * carries both is left to its vehicle: no resource answers for it.
	 */
	public static function is_without_vehicle(int $booking_id): bool
	{
		return self::is_named_booking($booking_id) && (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true) <= 0;
	}

	/**
	 * What a booking without a vehicle is called, wherever a vehicle's booking
	 * shows the vehicle's name. Plain text. $unnamed for a vehicle's booking and
	 * while nobody can tell the name (its add-on is switched off): what the
	 * caller prints for a vehicle that is gone. Never throws: a list, an e-mail
	 * or an order does not fail over a name.
	 */
	public static function label_of(int $booking_id, string $unnamed = ''): string
	{
		try {
			return self::is_without_vehicle($booking_id) ? self::name_of(self::for_booking($booking_id), $unnamed) : $unnamed;
		} catch (\Throwable $e) {
			return $unnamed;
		}
	}

	/**
	 * The same for booking data not booked yet.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	public static function label_of_data(array $booking_data, string $unnamed = ''): string
	{
		try {
			return self::is_named($booking_data) ? self::name_of(self::for_data($booking_data), $unnamed) : $unnamed;
		} catch (\Throwable $e) {
			return $unnamed;
		}
	}

	/**
	 * A resource's label, or $unnamed when it has none or cannot tell it. A
	 * vehicle keeps its title, an empty one too.
	 */
	public static function name_of(BookingResource $resource, string $unnamed = ''): string
	{
		try {
			$label = $resource->label();
		} catch (\Throwable $e) {
			$label = '';
		}

		return '' !== $label || $resource instanceof VehicleResource ? $label : $unnamed;
	}

	/**
	 * Whether somebody answers for what a booking takes; no while the add-on
	 * that sold it is switched off.
	 */
	public static function is_answered(int $booking_id): bool
	{
		try {
			return ! self::for_booking($booking_id) instanceof UnavailableResource;
		} catch (\Throwable $e) {
			return false;
		}
	}

	/**
	 * What the booking itself says of its hold, for a resource that is no
	 * vehicle: GONE when it is not published, else HOLDS or LOST by its status
	 * and payment deadline. From the database, under the resource's lock; the
	 * booking's row is locked too.
	 */
	public static function state_of_booking(int $booking_id): string
	{
		try {
			if ('publish' !== BookingMetaReader::lockedPostStatus($booking_id)) {
				return BookingResource::GONE;
			}

			$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);

			// A status nobody knows is counted by no calendar either.
			return Status::DRAFT === $status || ! in_array($status, Status::allowed(), true) || WooCommerceBridge::booking_lost_its_dates($booking_id, true, true)
				? BookingResource::LOST
				: BookingResource::HOLDS;
		} catch (\RuntimeException $e) {
			return BookingResource::UNKNOWN;
		}
	}

	/**
	 * What a booking holds, asked of its resource under that one's lock: HOLDS,
	 * LOST or GONE, and UNKNOWN for any other answer. Also when the booking was
	 * given to another resource, or to a vehicle, before the lock was held:
	 * this one no longer answers for it.
	 */
	public static function state(BookingResource $resource, int $booking_id): string
	{
		if (! $resource instanceof VehicleResource) {
			try {
				if (BookingMetaReader::one($booking_id, self::META, true) !== $resource->key() || (int) BookingMetaReader::one($booking_id, '_mhmrentiva_vehicle_id', true) > 0) {
					return BookingResource::UNKNOWN;
				}
			} catch (\RuntimeException $e) {
				return BookingResource::UNKNOWN;
			}
		}
		$state = $resource->state($booking_id);

		return in_array($state, array( BookingResource::HOLDS, BookingResource::LOST, BookingResource::GONE ), true) ? $state : BookingResource::UNKNOWN;
	}

	/**
	 * May a booking hold its places, asked under the resource's lock? HOLDS: it
	 * does already. FREE: it let go and they still fit, its own left out.
	 * TAKEN, GONE and UNKNOWN refuse.
	 *
	 * @param array{0: int, 1: int} $window Start and end as read before the lock; see window_now().
	 */
	public static function room_for(BookingResource $resource, int $booking_id, array $window): string
	{
		$state = self::state($resource, $booking_id);
		if (BookingResource::LOST !== $state) {
			return $state;
		}

		$window = self::window_now($resource, $booking_id, $window);
		if (null === $window) {
			return BookingResource::UNKNOWN;
		}

		return self::room($resource, $window[0], $window[1], $booking_id);
	}

	/**
	 * Start and end of a booking, read again under the lock of what it takes:
	 * staff may have moved it while this request waited, and the dates it had
	 * before say nothing about the ones it would take now.
	 *
	 * @param array{0: int, 1: int} $window As read before the lock. Kept for a vehicle's booking that stores
	 *                                      dates and no instants.
	 * @return array{0: int, 1: int}|null Null when they cannot be read, or the booking is on another vehicle now.
	 */
	public static function window_now(BookingResource $resource, int $booking_id, array $window): ?array
	{
		$vehicle = $resource instanceof VehicleResource;
		try {
			if ($vehicle && 'vehicle:' . (int) BookingMetaReader::one($booking_id, '_mhmrentiva_vehicle_id', true) !== $resource->key()) {
				return null;
			}
			$now = array(
				(int) BookingMetaReader::one($booking_id, '_mhmrentiva_start_ts', true),
				(int) BookingMetaReader::one($booking_id, '_mhmrentiva_end_ts', true),
			);
		} catch (\RuntimeException $e) {
			return null;
		}

		return $vehicle && ( $now[0] <= 0 || $now[1] <= 0 ) ? $window : $now;
	}

	/**
	 * Is there room for a booking, whatever it holds now? FREE, TAKEN or
	 * UNKNOWN; without a window nothing can be counted.
	 */
	public static function room(BookingResource $resource, int $start, int $end, int $booking_id): string
	{
		$conflicts = $start > 0 && $end > $start ? $resource->conflicts($start, $end, $resource->units(), array( $booking_id )) : null;
		if (null === $conflicts || $conflicts < 0) {
			return BookingResource::UNKNOWN;
		}

		return 0 === $conflicts ? self::FREE : self::TAKEN;
	}

	/**
	 * Why staff could not let a booking without a vehicle hold its places: what
	 * room_for() answered, TAKEN or GONE.
	 */
	public static function refusal(string $room, BookingResource $resource): string
	{
		return self::TAKEN === $room
			? sprintf(
				/* translators: %s: what was booked, e.g. "Airport - City centre". */
				__('There is not enough room left on "%s" for this booking, so nothing was changed. Move the booking to another time, or cancel and refund it.', 'mhm-rentiva'),
				self::name_of($resource, __('Booked service', 'mhm-rentiva'))
			)
			: __('What this booking was made for has been called off, or the booking itself was removed, so nothing was changed. Move the booking to another time, or cancel and refund it.', 'mhm-rentiva');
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
		 * Sell nothing when BookingResources::CONTRACT is missing or below 1:
		 * that version does not ask the resource everywhere.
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
