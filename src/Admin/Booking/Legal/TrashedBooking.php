<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A booking in the trash takes no document and no delivery. Either would put
 * it under the retention lock (LegalLock::starts_for), and a trashed booking
 * under the lock could no longer be deleted. Staff restore it first.
 *
 * @since 6.6.1
 */
final class TrashedBooking {

	/**
	 * Whether the booking is in the trash.
	 *
	 * @param int  $booking_id Booking ID.
	 * @param bool $fresh      Read the status from the database, not the
	 *                         request's post cache: another request may have
	 *                         trashed it since. The gates read fresh under the
	 *                         booking's lock.
	 */
	public static function is_trashed( int $booking_id, bool $fresh = true ): bool {
		if ( $fresh ) {
			wp_cache_delete( $booking_id, 'posts' );
		}

		return 'trash' === get_post_status( $booking_id );
	}

	public static function error(): WP_Error {
		return new WP_Error( 'mhmrentiva_booking_trashed', __( 'This booking is in the trash. Restore it before issuing or recording its documents.', 'mhm-rentiva' ), array( 'status' => 409 ) );
	}
}
