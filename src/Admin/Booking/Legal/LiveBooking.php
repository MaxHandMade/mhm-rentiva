<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Legal documents and their deliveries are written only on a live booking.
 *
 * A booking in the trash takes no document and no delivery: either would
 * put it under the retention lock (LegalLock::starts_for), and a trashed
 * booking under the lock could no longer be deleted. Staff restore it first.
 * A booking not saved yet (the "Add new" screen's auto-draft) takes none
 * either: WordPress deletes old auto-drafts, and a lock would keep one.
 *
 * @since 6.6.1
 */
final class LiveBooking {

	/**
	 * The refusal when the booking is not live, or null when it is.
	 *
	 * @param int  $booking_id Booking ID.
	 * @param bool $fresh      Read the status from the database, not the
	 *                         request's post cache: another request may have
	 *                         changed it since. The gates read fresh under
	 *                         the booking's lock.
	 */
	public static function refusal( int $booking_id, bool $fresh = true ): ?WP_Error {
		if ( $fresh ) {
			wp_cache_delete( $booking_id, 'posts' );
		}
		$status = get_post_status( $booking_id );
		if ( 'trash' === $status ) {
			return self::trashed_error();
		}
		if ( 'auto-draft' === $status ) {
			return new WP_Error( 'mhmrentiva_booking_unsaved', DocumentsMetaBox::unsaved_notice(), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Whether the booking is in the trash.
	 *
	 * @param int  $booking_id Booking ID.
	 * @param bool $fresh      Read the status from the database (see refusal()).
	 */
	public static function is_trashed( int $booking_id, bool $fresh = true ): bool {
		if ( $fresh ) {
			wp_cache_delete( $booking_id, 'posts' );
		}

		return 'trash' === get_post_status( $booking_id );
	}

	public static function trashed_error(): WP_Error {
		return new WP_Error( 'mhmrentiva_booking_trashed', __( 'This booking is in the trash. Restore it before issuing or recording its documents.', 'mhm-rentiva' ), array( 'status' => 409 ) );
	}
}
