<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Privacy\BookingMatcher;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a booking's personal data was erased, or is being erased.
 *
 * Such a booking gets no new document: what would be sealed is copied from
 * a booking that no longer names its renter. The erasure writes
 * ERASING_KEY first and removes it last, so an erasure left half-way keeps
 * the document paths closed until the next run finishes it.
 *
 * @since 6.6.0
 */
final class ErasedBooking {

	public const ERASING_KEY = '_mhmrentiva_personal_data_erasing';

	/**
	 * Whether the booking is erased or being erased.
	 *
	 * @param int  $booking_id Booking ID.
	 * @param bool $fresh      Read past the meta cache (for decisions under
	 *                         the booking's lock); a cached read is enough
	 *                         where nothing is written on the answer.
	 */
	public static function is_erased( int $booking_id, bool $fresh = true ): bool {
		if ( $booking_id <= 0 ) {
			return false;
		}
		if ( $fresh ) {
			wp_cache_delete( $booking_id, 'post_meta' );
		}

		return metadata_exists( 'post', $booking_id, BookingMatcher::ERASED_KEY )
			|| metadata_exists( 'post', $booking_id, self::ERASING_KEY );
	}

	/**
	 * The refusal every document path returns for such a booking.
	 */
	public static function error(): WP_Error {
		return new WP_Error( 'mhmrentiva_booking_erased', self::notice(), array( 'status' => 409 ) );
	}

	/**
	 * The line the document boxes show instead of their actions.
	 */
	public static function notice(): string {
		return __( "This booking's personal data was erased; no new document can be issued.", 'mhm-rentiva' );
	}
}
