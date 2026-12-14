<?php
/**
 * Whether a booking is kept whole for its retention period.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The retention lock.
 *
 * A booking is kept whole -- not trashed, not deleted, not anonymised --
 * until the retention period set on the site has run out, but only when it
 * went ahead: the renter was given one of its documents, or it was paid and
 * confirmed, started or completed. An unpaid booking that was cancelled, or a
 * draft, carries no lock. Once it qualified (STARTED_META is written), it
 * stays bound when its status or payment is moved back later.
 *
 * The period runs from the latest of its sealed documents and the moment it
 * first qualified (for a booking read for the first time after its rental
 * ended, the rental's end). Its end is the latest of: each document's own
 * `retain_until` (a document sealed with no period set counts from its seal
 * with the period set now), the date kept in RETAIN_META, and the date the
 * current setting gives from the start. A date only moves forward:
 * shortening the setting does not shorten a date already reached.
 *
 * An administrator may lift the lock (LegalLockUnlock). The lift stays: the
 * lock comes back only when a new document is sealed after it.
 *
 * @since 6.6.0
 */
final class LegalLock {

	public const RETAIN_META = '_mhmrentiva_legal_retain_until';

	public const STARTED_META = '_mhmrentiva_legal_lock_started_at';

	public const UNLOCK_META = '_mhmrentiva_legal_unlock';

	/**
	 * When an erasure run last kept the booking for its retention period. A
	 * later page of the same run leaves the booking out, so a run over many
	 * locked bookings moves on; the next request (page one) reports it again.
	 */
	public const RETAINED_MARK = '_mhmrentiva_privacy_retained_at';

	/**
	 * What BookingAnonymizer::anonymize() returns for a locked booking.
	 */
	public const RETENTION = 'legal_retention';

	private const BOOKING_TYPE = 'mhmrentiva_booking';

	private const PAID = array( 'paid', 'partially_paid' );

	public static function register(): void {
		add_action( 'mhmrentiva_legal_doc_sealed', array( self::class, 'refresh' ), 10, 1 );
		add_action( 'mhmrentiva_booking_status_changed', array( self::class, 'refresh' ), 10, 1 );
		// A payment can be recorded without a status transition (an
		// already-confirmed booking marked paid); its qualification is
		// written then, before a later cancellation could hide it.
		add_action( 'added_post_meta', array( self::class, 'on_payment_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_payment_meta' ), 10, 3 );
	}

	/**
	 * `added_post_meta` / `updated_post_meta`: refresh when a booking's
	 * payment status is written.
	 *
	 * @param int    $meta_id   Meta row ID.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 */
	public static function on_payment_meta( $meta_id, $object_id, $meta_key ): void {
		if ( in_array( $meta_key, array( '_mhmrentiva_payment_status', '_mhmrentiva_booking_payment_status' ), true ) ) {
			self::refresh( (int) $object_id );
		}
	}

	/**
	 * Whether the booking qualifies for the lock: the renter has one of its
	 * documents, or it is paid and confirmed, running or completed.
	 */
	public static function starts_for( int $booking_id ): bool {
		foreach ( LegalRecord::all( $booking_id ) as $doc ) {
			if ( LegalDelivery::was_delivered( $booking_id, (string) $doc['doc_id'] ) ) {
				return true;
			}
		}

		$status = Status::get( $booking_id );
		$going  = in_array( $status, array( Status::CONFIRMED, Status::IN_PROGRESS, Status::COMPLETED ), true );

		return $going && in_array( PaymentView::status( $booking_id ), self::PAID, true );
	}

	/**
	 * Bring the stored start and date up to date. Writes only forward: the
	 * start once, the date only when it moves later. Nothing is written after
	 * an administrator lifted the lock, until a new document is sealed.
	 *
	 * @param int|mixed $booking_id Booking ID (hooked on actions that pass it first).
	 */
	public static function refresh( $booking_id ): void {
		$booking_id = (int) $booking_id;
		if ( $booking_id <= 0 || self::BOOKING_TYPE !== get_post_type( $booking_id ) || ! self::qualifies( $booking_id ) ) {
			return;
		}

		if ( '' === (string) get_post_meta( $booking_id, self::STARTED_META, true ) ) {
			update_post_meta( $booking_id, self::STARTED_META, self::start_estimate( $booking_id ) );
		}

		if ( self::is_lifted( $booking_id ) ) {
			return;
		}

		$until  = self::computed_until( $booking_id );
		$stored = self::stored_until( $booking_id );
		if ( null !== $until && ( null === $stored || $until > $stored ) ) {
			update_post_meta( $booking_id, self::RETAIN_META, $until );
		}
	}

	/**
	 * The first day the booking is no longer kept (`Y-m-d`, site time zone),
	 * or null when no retention period applies to it.
	 */
	public static function retain_until( int $booking_id ): ?string {
		self::refresh( $booking_id );

		$dates = array_filter( array( self::stored_until( $booking_id ), self::computed_until( $booking_id ) ) );

		return array() === $dates ? null : max( $dates );
	}

	/**
	 * Whether the booking may not be trashed, deleted or anonymised now.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param int|null $now        Unix time to judge at; now when null.
	 */
	public static function is_locked( int $booking_id, ?int $now = null ): bool {
		if ( $booking_id <= 0 || self::BOOKING_TYPE !== get_post_type( $booking_id ) || ! self::qualifies( $booking_id ) ) {
			return false;
		}

		$until = self::retain_until( $booking_id );
		if ( null === $until || self::is_lifted( $booking_id ) ) {
			return false;
		}

		$today  = wp_date( 'Y-m-d', $now ?? time() );
		$locked = is_string( $today ) && $today < $until;

		/**
		 * Lets a site release a locked booking (for example a developer's
		 * own clean-up tool). Return true to allow the booking to be trashed,
		 * deleted or anonymised before its retention date.
		 *
		 * @since 6.6.0
		 *
		 * @param bool   $allows     Default false.
		 * @param int    $booking_id Booking ID.
		 * @param string $until      First day the booking is no longer kept.
		 */
		if ( $locked && true === apply_filters( 'mhmrentiva_legal_lock_allows_delete', false, $booking_id, $until ) ) {
			return false;
		}

		return $locked;
	}

	/**
	 * The latest lift of the lock, or null.
	 *
	 * @return array{at:int,by:int,reason:string,docs:int|null}|null
	 */
	public static function last_unlock( int $booking_id ): ?array {
		$last = null;
		foreach ( (array) get_post_meta( $booking_id, self::UNLOCK_META, false ) as $row ) {
			$data = is_string( $row ) ? json_decode( $row, true ) : null;
			if ( is_array( $data ) && isset( $data['at'] ) && ( null === $last || (int) $data['at'] >= $last['at'] ) ) {
				$last = array(
					'at'     => (int) $data['at'],
					'by'     => (int) ( $data['by'] ?? 0 ),
					'reason' => (string) ( $data['reason'] ?? '' ),
					'docs'   => isset( $data['docs'] ) ? (int) $data['docs'] : null,
				);
			}
		}

		return $last;
	}

	/**
	 * Record that an administrator lifted the lock.
	 */
	public static function lift( int $booking_id, int $user_id, string $reason ): bool {
		$row = wp_json_encode(
			array(
				'at'     => time(),
				'by'     => $user_id,
				'reason' => $reason,
				// How many documents the lift was made against: one sealed
				// later brings the lock back, even within the same second.
				'docs'   => count( LegalRecord::all( $booking_id ) ),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $row ) || false === add_post_meta( $booking_id, self::UNLOCK_META, wp_slash( $row ), false ) ) {
			return false;
		}
		delete_post_meta( $booking_id, self::RETAIN_META );

		return true;
	}

	/**
	 * Whether the booking is under the lock's rule: it qualifies now, or it
	 * qualified once (its start is stored). A booking that went ahead stays
	 * bound when its status or payment is later moved back; only a lift by
	 * an administrator releases it early.
	 */
	private static function qualifies( int $booking_id ): bool {
		// An erased booking no longer names its renter: nothing to keep.
		// Cached read: this runs per row in list screens, and the erasure
		// itself reads fresh under the booking's lock.
		if ( ErasedBooking::is_erased( $booking_id, false ) ) {
			return false;
		}

		return '' !== (string) get_post_meta( $booking_id, self::STARTED_META, true ) || self::starts_for( $booking_id );
	}

	/**
	 * When a booking first qualified, as far as can be told now: the end of a
	 * rental already over (a booking from before this check existed, read
	 * for the first time), otherwise now.
	 */
	private static function start_estimate( int $booking_id ): int {
		$end = (int) get_post_meta( $booking_id, '_mhmrentiva_end_ts', true );

		return $end > 0 ? min( time(), $end ) : time();
	}

	/**
	 * Whether an administrator lifted the lock and no document was sealed
	 * since. Documents are only ever added to a kept booking, so the count
	 * the lift was made against tells, even within the same second. (A lift
	 * stored without that count is compared by time with the lock's base.)
	 *
	 * Reads only, so a page that must not write (the print page) may ask.
	 */
	public static function is_lifted( int $booking_id ): bool {
		$unlock = self::last_unlock( $booking_id );
		if ( null === $unlock ) {
			return false;
		}
		if ( null !== $unlock['docs'] ) {
			return count( LegalRecord::all( $booking_id ) ) <= $unlock['docs'];
		}
		$base = self::base( $booking_id );

		return null === $base || $unlock['at'] >= $base;
	}

	/**
	 * When the lock's period starts: the latest of the documents' seals and
	 * the moment the booking first qualified.
	 */
	private static function base( int $booking_id ): ?int {
		$times = array();
		foreach ( LegalRecord::all( $booking_id ) as $doc ) {
			$times[] = (int) ( $doc['created_at'] ?? 0 );
		}
		$started = (string) get_post_meta( $booking_id, self::STARTED_META, true );
		if ( '' !== $started ) {
			$times[] = (int) $started;
		}

		return array() === $times ? null : max( $times );
	}

	/**
	 * The date the documents and the current setting give, before the stored
	 * one. A document sealed while no period was set carries no date of its
	 * own; it counts from its seal with the period set now.
	 */
	private static function computed_until( int $booking_id ): ?string {
		$dates = array();
		foreach ( LegalRecord::all( $booking_id ) as $doc ) {
			$dates[] = is_string( $doc['retain_until'] ?? null ) && self::is_date( $doc['retain_until'] )
				? $doc['retain_until']
				: LegalRecord::retain_until( (int) ( $doc['created_at'] ?? 0 ) );
		}

		// The period set now, from the lock's base (the latest seal or the
		// start): a longer setting counts from the latest document, not
		// only from the first qualification.
		$base = self::base( $booking_id );
		if ( null !== $base ) {
			$dates[] = LegalRecord::retain_until( $base );
		}

		$dates = array_filter( $dates );

		return array() === $dates ? null : max( $dates );
	}

	private static function stored_until( int $booking_id ): ?string {
		$stored = (string) get_post_meta( $booking_id, self::RETAIN_META, true );

		return self::is_date( $stored ) ? $stored : null;
	}

	private static function is_date( string $value ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value );
	}

	/**
	 * The retention period in years currently set on the site.
	 */
	public static function years(): int {
		return max( 0, (int) SettingsCore::get( 'mhmrentiva_legal_retention_years', 0 ) );
	}
}
