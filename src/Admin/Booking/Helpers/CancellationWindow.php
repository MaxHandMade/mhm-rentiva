<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The one answer to "until when is cancellation free".
 *
 * A booking whose remainder is collected online freezes the number of hours at
 * creation (`_mhmrentiva_remaining_window_hours`), so a later change of the
 * site setting never moves a deadline the customer was already given. Every
 * other booking follows the live setting.
 */
final class CancellationWindow {

	public const FROZEN_HOURS_META = '_mhmrentiva_remaining_window_hours';

	/** The pickup time a booking or a quote without a readable one is taken at. */
	public const FALLBACK_PICKUP_TIME = '10:00';

	/**
	 * A pickup time as 'HH:MM', from 'H:MM', 'HH:MM' or 'HH:MM:SS'; null when
	 * it cannot be read.
	 */
	public static function pickup_time( string $value ): ?string {
		$value = trim( $value );
		if ( 1 === preg_match( '/^(\d{1,2}):(\d{2})/', $value, $m ) && (int) $m[1] < 24 && (int) $m[2] < 60 ) {
			return sprintf( '%02d:%s', (int) $m[1], $m[2] );
		}

		return null;
	}

	/**
	 * The pickup instant of a date and time not yet stored on a booking (a
	 * cart, an order snapshot), read as moment() reads a booking's: the
	 * site's timezone, and the fallback time when none can be read. Null for
	 * a date that cannot be read.
	 */
	public static function pickup_ts( string $date, string $time ): ?int {
		$pickup = \DateTime::createFromFormat( 'Y-m-d H:i', $date . ' ' . ( self::pickup_time( $time ) ?? self::FALLBACK_PICKUP_TIME ), wp_timezone() );

		return $pickup ? $pickup->getTimestamp() : null;
	}

	/**
	 * Pickup instant and deadline of a booking, as Unix timestamps.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param int|null $hours      Hours before pickup; null reads the live setting.
	 * @return array{pickup: int, deadline: int, hours: int}|\WP_Error
	 */
	public static function moment( int $booking_id, ?int $hours = null ) {
		$deadline_hours = null === $hours
			? (int) SettingsCore::get( 'mhmrentiva_booking_cancellation_deadline_hours', 24 )
			: $hours;
		$pickup_date    = (string) get_post_meta( $booking_id, '_mhmrentiva_pickup_date', true );

		if ( '' === $pickup_date ) {
			return new \WP_Error(
				'invalid_booking_data',
				__( 'Booking pickup date is missing.', 'mhm-rentiva' )
			);
		}

		$pickup = \DateTime::createFromFormat( 'Y-m-d H:i', $pickup_date . ' ' . CancellationHandler::pickup_time_for( $booking_id ), wp_timezone() );
		if ( ! $pickup ) {
			return new \WP_Error(
				'invalid_datetime',
				__( 'Invalid pickup date/time format.', 'mhm-rentiva' )
			);
		}

		$deadline = clone $pickup;
		$deadline->modify( '-' . $deadline_hours . ' hours' );

		return array(
			'pickup'   => $pickup->getTimestamp(),
			'deadline' => $deadline->getTimestamp(),
			'hours'    => $deadline_hours,
		);
	}

	/**
	 * Moment for an existing booking: an `online` booking keeps the hours it
	 * was created with; every other booking follows the live setting.
	 *
	 * @return array{pickup: int, deadline: int, hours: int}|\WP_Error
	 */
	public static function for_booking( int $booking_id ) {
		if ( RemainingPolicy::ONLINE === RemainingPolicy::of_booking( $booking_id ) ) {
			$frozen = get_post_meta( $booking_id, self::FROZEN_HOURS_META, true );
			if ( '' !== (string) $frozen && is_numeric( $frozen ) ) {
				return self::moment( $booking_id, max( 0, (int) $frozen ) );
			}
		}

		return self::moment( $booking_id );
	}

	/**
	 * Deadline for a start instant that is not a booking yet (the booking form,
	 * a transfer cart).
	 */
	public static function from_start( int $start_ts, int $hours ): int {
		$deadline = new \DateTime( '@' . $start_ts );
		$deadline->setTimezone( wp_timezone() );
		$deadline->modify( '-' . $hours . ' hours' );

		return $deadline->getTimestamp();
	}
}
