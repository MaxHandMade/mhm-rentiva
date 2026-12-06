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
 * draft, carries no lock.
 *
 * The period runs from the booking's latest sealed document; a booking with
 * none runs from the moment it first qualified, kept in STARTED_META. Its end
 * is the latest of: each document's own `retain_until`, the date kept in
 * RETAIN_META, and the date the current setting gives a booking without
 * documents. A date only moves forward: shortening the setting does not
 * shorten a date already reached.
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
		if ( $booking_id <= 0 || self::BOOKING_TYPE !== get_post_type( $booking_id ) || ! self::starts_for( $booking_id ) ) {
			return;
		}

		if ( '' === (string) get_post_meta( $booking_id, self::STARTED_META, true ) ) {
			update_post_meta( $booking_id, self::STARTED_META, time() );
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
		if ( $booking_id <= 0 || self::BOOKING_TYPE !== get_post_type( $booking_id ) || ! self::starts_for( $booking_id ) ) {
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
	 * @return array{at:int,by:int,reason:string}|null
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
	 * Whether the latest lift came at or after the lock's base (the latest
	 * document, or the start for a booking without documents). A lift in the
	 * same second as the latest seal still counts: the seal was on screen.
	 */
	private static function is_lifted( int $booking_id ): bool {
		$unlock = self::last_unlock( $booking_id );
		if ( null === $unlock ) {
			return false;
		}
		$base = self::base( $booking_id );

		return null === $base || $unlock['at'] >= $base;
	}

	/**
	 * When the lock's period starts: the latest document's seal, otherwise the
	 * moment the booking first qualified.
	 */
	private static function base( int $booking_id ): ?int {
		$latest = null;
		foreach ( LegalRecord::all( $booking_id ) as $doc ) {
			$latest = max( (int) ( $latest ?? 0 ), (int) ( $doc['created_at'] ?? 0 ) );
		}
		if ( null !== $latest ) {
			return $latest;
		}

		$started = (string) get_post_meta( $booking_id, self::STARTED_META, true );

		return '' === $started ? null : (int) $started;
	}

	/**
	 * The date the documents and the current setting give, before the stored one.
	 */
	private static function computed_until( int $booking_id ): ?string {
		$dates = array();
		$docs  = LegalRecord::all( $booking_id );
		foreach ( $docs as $doc ) {
			if ( is_string( $doc['retain_until'] ?? null ) && self::is_date( $doc['retain_until'] ) ) {
				$dates[] = $doc['retain_until'];
			}
		}

		$started = (string) get_post_meta( $booking_id, self::STARTED_META, true );
		if ( array() === $docs && '' !== $started ) {
			$from = LegalRecord::retain_until( (int) $started );
			if ( null !== $from ) {
				$dates[] = $from;
			}
		}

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
