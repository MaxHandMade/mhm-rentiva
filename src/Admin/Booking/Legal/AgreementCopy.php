<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Core\CurrencyHelper;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives the renter their copy of the sealed rental agreement, by e-mail or
 * on paper.
 *
 * The agreement shows the booking as it was when the renter accepted. When
 * the vehicle, the dates or the total changed since, the copy also carries
 * an `agreement_addendum` document listing those changes; the same changes
 * are sealed once, however many times the copy is given.
 *
 * A request carries a key of the caller's; a repeated request with the same
 * key sends and records nothing new.
 *
 * Call it outside the booking's lock: sealing takes the lock itself, and the
 * e-mail is sent after it.
 *
 * @since 6.6.0
 */
final class AgreementCopy {

	public const TEMPLATE = 'rental_agreement_copy_customer';

	public const ADDENDUM_TYPE = 'agreement_addendum';

	private const METHODS = array( 'email', 'printed' );

	/**
	 * Why the copy cannot be given; '' when it can.
	 */
	public static function unavailable_reason( int $booking_id ): string {
		if ( null !== LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE ) ) {
			return '';
		}

		switch ( AgreementSeal::text_copy( $booking_id ) ) {
			case AgreementSeal::COPY_MISSING:
				return __( 'The accepted text was not kept on this booking (it was made before the text was stored), so there is no copy to give.', 'mhm-rentiva' );
			case AgreementSeal::COPY_KEPT:
				return __( 'The accepted agreement text is not sealed yet. Seal it first.', 'mhm-rentiva' );
			default:
				return __( 'This booking has no agreement acceptance record (the agreement was switched off, or the booking was entered by staff).', 'mhm-rentiva' );
		}
	}

	/**
	 * What changed on the booking since the sealed agreement: vehicle,
	 * pickup, dropoff and total. Each change holds `then` and `now` as the
	 * renter reads them, and `then_raw` and `now_raw`: the vehicle ID, the
	 * timestamp, or the amount with two decimals.
	 *
	 * @param array $agreement_doc A sealed `rental_agreement` envelope.
	 * @return array<string, array<string, int|string>>
	 */
	public static function diff_since_acceptance( int $booking_id, array $agreement_doc ): array {
		$payload = is_array( $agreement_doc['payload'] ?? null ) ? $agreement_doc['payload'] : array();
		$changes = array();

		$then_vehicle = (int) ( $payload['vehicle']['id'] ?? 0 );
		$now_vehicle  = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		if ( $then_vehicle !== $now_vehicle ) {
			$changes['vehicle'] = array(
				'then'     => self::vehicle_label( is_array( $payload['vehicle'] ?? null ) ? $payload['vehicle'] : array() ),
				'now'      => self::vehicle_label( AgreementSeal::vehicle( $now_vehicle ) ),
				'then_raw' => $then_vehicle,
				'now_raw'  => $now_vehicle,
			);
		}

		foreach ( array(
			'pickup'  => array( 'start_ts', '_mhmrentiva_start_ts' ),
			'dropoff' => array( 'end_ts', '_mhmrentiva_end_ts' ),
		) as $field => $keys ) {
			$then = (int) ( $payload['rental'][ $keys[0] ] ?? 0 );
			$now  = (int) get_post_meta( $booking_id, $keys[1], true );
			if ( $then !== $now ) {
				$changes[ $field ] = array(
					'then'     => self::when( $then ),
					'now'      => self::when( $now ),
					'then_raw' => $then,
					'now_raw'  => $now,
				);
			}
		}

		$then_total = (float) ( $payload['total'] ?? 0 );
		$now_total  = (float) get_post_meta( $booking_id, '_mhmrentiva_total_price', true );
		if ( abs( $then_total - $now_total ) >= 0.005 ) {
			$changes['total'] = array(
				'then'     => CurrencyHelper::format_price( $then_total, 2 ),
				'now'      => CurrencyHelper::format_price( $now_total, 2 ),
				'then_raw' => number_format( $then_total, 2, '.', '' ),
				'now_raw'  => number_format( $now_total, 2, '.', '' ),
			);
		}

		return $changes;
	}

	/**
	 * Give the renter the copy.
	 *
	 * @param int      $booking_id  Booking ID.
	 * @param string[] $methods     'email' and/or 'printed' (printed: staff confirm they handed it over).
	 * @param string   $request_key The caller's key for this request.
	 * @return array{agreement:array,addendum:?array,deliveries:array<int, array>,recorded:bool}|WP_Error
	 *         `recorded` is false when the copy went but the booking was
	 *         erased before its delivery could be recorded.
	 */
	public static function issue( int $booking_id, array $methods, string $request_key ): array|WP_Error {
		$methods     = array_values( array_intersect( self::METHODS, $methods ) );
		$request_key = trim( $request_key );
		if ( array() === $methods || '' === $request_key || strlen( $request_key ) > 150 ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'The document request is incomplete.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		// 1. Claim, under the booking's lock: what is decided here is read
		// fresh, and the claim keeps the erasure and a repeated request out
		// until the copy is sent and recorded.
		try {
			$claimed = BookingMutex::run(
				$booking_id,
				static fn () => self::claim( $booking_id, $methods, $request_key ),
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return new WP_Error( 'mhmrentiva_booking_busy', __( 'This booking is being changed in another window. Try again in a moment.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $claimed ) || isset( $claimed['deliveries'] ) ) {
			return $claimed;
		}

		$agreement  = $claimed['agreement'];
		$addendum   = $claimed['addendum'];
		$docs       = null === $addendum ? array( $agreement ) : array( $agreement, $addendum );
		$deliveries = array();
		$recorded   = true;
		$claim_key  = self::claim_key( $request_key );
		try {
			foreach ( $methods as $method ) {
				// 2. Send, outside the lock.
				if ( 'email' === $method ) {
					$row = LegalDelivery::send_email( $booking_id, $agreement, self::TEMPLATE, null === $addendum ? array() : array( $addendum ) );
				} else {
					$row = array(
						'method'              => 'printed',
						'at'                  => time(),
						'to'                  => null,
						'delivered_to_renter' => true,
						'test_mode'           => false,
						'mail_ok'             => null,
						'handed_by'           => get_current_user_id(),
					);
				}
				$row['request_key'] = $request_key;

				// 3. Record at the one gate. A booking erased meanwhile gets no
				// row: the copy went, the booking keeps no trace of where.
				foreach ( $docs as $doc ) {
					$result = LegalDelivery::record( $booking_id, (string) $doc['doc_id'], $row );
					if ( ! is_wp_error( $result ) ) {
						continue;
					}
					if ( 'mhmrentiva_booking_erased' === $result->get_error_code() ) {
						$recorded = false;
						continue;
					}
					if ( 'mhmrentiva_booking_busy' === $result->get_error_code() && 'email' === $method ) {
						return new WP_Error( 'mhmrentiva_booking_busy', __( "The e-mail was sent, but its delivery could not be recorded because the booking is busy. Check the booking's documents before sending again.", 'mhm-rentiva' ), array( 'status' => 409 ) );
					}
					return $result;
				}
				$deliveries[] = $row;
			}
		} finally {
			LegalClaim::release( $booking_id, $claim_key );
		}

		return array(
			'agreement'  => $agreement,
			'addendum'   => $addendum,
			'deliveries' => $deliveries,
			'recorded'   => $recorded,
		);
	}

	/**
	 * The claim phase of issue(), under the booking's lock: the agreement
	 * and the addendum to give, or what a repeated request already did, or
	 * the refusal.
	 *
	 * @param string[] $methods
	 * @return array|WP_Error
	 */
	private static function claim( int $booking_id, array $methods, string $request_key ): array|WP_Error {
		wp_cache_delete( $booking_id, 'post_meta' );
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			return ErasedBooking::error();
		}
		// Before the copy goes out: the renter of a trashed booking gets no
		// e-mail, and its delivery could not be recorded.
		if ( LiveBooking::is_trashed( $booking_id ) ) {
			return LiveBooking::trashed_error();
		}

		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		if ( null === $agreement ) {
			return new WP_Error( 'mhmrentiva_agreement_missing', self::unavailable_reason( $booking_id ), array( 'status' => 409 ) );
		}
		if ( in_array( 'email', $methods, true ) && ! is_email( (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true ) ) ) {
			return new WP_Error( 'mhmrentiva_agreement_no_email', __( 'This booking has no e-mail address. Give a printed copy.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}

		// A repeated request finds what the first one did, and seals nothing.
		$done = LegalDelivery::for_request( $booking_id, $request_key );
		if ( array() !== $done ) {
			$ids = array_column( $done, 'doc_id' );
			$was = null;
			foreach ( self::addenda_of( $booking_id, $agreement ) as $doc ) {
				if ( in_array( $doc['doc_id'], $ids, true ) ) {
					$was = $doc;
				}
			}
			return array(
				'agreement'  => $agreement,
				'addendum'   => $was,
				'deliveries' => array_values( array_filter( $done, static fn ( array $row ): bool => $row['doc_id'] === $agreement['doc_id'] ) ),
				'recorded'   => true,
			);
		}

		// A printed copy is confirmed only as it was printed: the print page
		// seals the current changes ("Save and print") before the paper that
		// carries them exists. An e-mail carries them, so it seals them here.
		if ( in_array( 'printed', $methods, true ) && self::has_unsaved_changes( $booking_id, $agreement ) ) {
			return self::unsaved_changes_error();
		}

		// Sealed here, so a repeated request finds the same addendum (its key
		// comes from the changes it describes).
		$addendum = self::addendum( $booking_id, $agreement );
		if ( is_wp_error( $addendum ) ) {
			return $addendum;
		}

		if ( ! LegalClaim::take( $booking_id, self::claim_key( $request_key ) ) ) {
			return new WP_Error( 'mhmrentiva_request_in_progress', __( 'This request is still being processed. Try again in a few seconds.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}

		return array(
			'agreement' => $agreement,
			'addendum'  => $addendum,
		);
	}

	private static function claim_key( string $request_key ): string {
		return 'copy:' . $request_key;
	}

	/**
	 * The first step of handing the vehicle over: the renter must have their
	 * copy of the agreement first. True when they already have it, or it was
	 * given now; true without a copy only with a reason, when the booking has
	 * no sealed agreement (the caller writes the reason into its record).
	 *
	 * @param string[] $methods How to give the copy if it is not given yet.
	 * @return true|WP_Error
	 */
	public static function ensure_delivered_or_reason( int $booking_id, ?string $reason, array $methods, string $request_key ): bool|WP_Error {
		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		if ( null === $agreement ) {
			if ( '' === trim( (string) $reason ) ) {
				return new WP_Error( 'mhmrentiva_agreement_reason_required', self::unavailable_reason( $booking_id ) . ' ' . __( 'Give a reason to continue without it.', 'mhm-rentiva' ), array( 'status' => 409 ) );
			}
			return true;
		}

		if ( self::copy_is_with_renter( $booking_id, $agreement ) ) {
			return true;
		}

		$result = self::issue( $booking_id, $methods, $request_key );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		foreach ( $result['deliveries'] as $row ) {
			if ( LegalDelivery::counts_as_given( $row ) ) {
				return true;
			}
		}

		return new WP_Error( 'mhmrentiva_agreement_not_delivered', __( 'The e-mail could not be sent. Hand over a printed copy or try again.', 'mhm-rentiva' ), array( 'status' => 502 ) );
	}

	/**
	 * The addendum the copy carries now: null when nothing changed since
	 * acceptance; the one already sealed for the same changes, or a new one.
	 */
	public static function addendum( int $booking_id, array $agreement ): array|WP_Error|null {
		$changes = self::diff_since_acceptance( $booking_id, $agreement );
		if ( array() === $changes ) {
			return null;
		}

		$existing = self::sealed_addendum( $booking_id, $agreement, $changes );
		if ( null !== $existing ) {
			return $existing;
		}

		$signature = self::signature( $changes );

		return LegalRecord::seal(
			$booking_id,
			self::ADDENDUM_TYPE,
			array(
				'base_doc_id'  => (string) $agreement['doc_id'],
				'base_version' => (int) $agreement['version'],
				'signature'    => $signature,
				'changes'      => $changes,
			),
			'addendum:' . substr( $signature, 0, 40 )
		);
	}

	/**
	 * Whether the renter holds the agreement and, if the booking changed
	 * since, the addendum for those changes.
	 */
	public static function copy_is_with_renter( int $booking_id, array $agreement ): bool {
		if ( ! LegalDelivery::was_delivered( $booking_id, (string) $agreement['doc_id'] ) ) {
			return false;
		}
		$changes = self::diff_since_acceptance( $booking_id, $agreement );
		if ( array() === $changes ) {
			return true;
		}
		$addendum = self::sealed_addendum( $booking_id, $agreement, $changes );

		return null !== $addendum && LegalDelivery::was_delivered( $booking_id, (string) $addendum['doc_id'] );
	}

	/**
	 * The addendum already sealed for the changes as the booking stands now;
	 * null when nothing changed or no addendum was sealed for these changes.
	 * Seals nothing.
	 */
	public static function sealed_addendum_for_now( int $booking_id, array $agreement ): ?array {
		$changes = self::diff_since_acceptance( $booking_id, $agreement );

		return array() === $changes ? null : self::sealed_addendum( $booking_id, $agreement, $changes );
	}

	/**
	 * Whether the booking changed since acceptance and the list of those
	 * changes is not sealed yet: a printed agreement does not carry them,
	 * and the print page says not to hand that copy over. Seals nothing.
	 *
	 * @since 6.6.1
	 */
	public static function has_unsaved_changes( int $booking_id, array $agreement ): bool {
		return array() !== self::diff_since_acceptance( $booking_id, $agreement )
			&& null === self::sealed_addendum_for_now( $booking_id, $agreement );
	}

	/**
	 * The refusal of a paper handover that would record the agreement as
	 * given without its current changes.
	 *
	 * @since 6.6.1
	 */
	public static function unsaved_changes_error(): WP_Error {
		return new WP_Error( 'mhmrentiva_addendum_unsaved', __( 'The booking changed after the renter accepted the agreement, and the list of changes is not saved yet. Open Print, choose "Save and print", hand over that copy, then confirm.', 'mhm-rentiva' ), array( 'status' => 409 ) );
	}

	/**
	 * The addenda sealed against one agreement, oldest first.
	 *
	 * @return array<int, array>
	 */
	public static function addenda_of( int $booking_id, array $agreement ): array {
		return array_values(
			array_filter(
				LegalRecord::all( $booking_id, self::ADDENDUM_TYPE ),
				static fn ( array $doc ): bool => ( $doc['payload']['base_doc_id'] ?? null ) === $agreement['doc_id']
			)
		);
	}

	/**
	 * The addendum already sealed for exactly these changes, if any.
	 *
	 * @param array<string, array> $changes
	 */
	private static function sealed_addendum( int $booking_id, array $agreement, array $changes ): ?array {
		$signature = self::signature( $changes );
		foreach ( array_reverse( self::addenda_of( $booking_id, $agreement ) ) as $doc ) {
			if ( ( $doc['payload']['signature'] ?? null ) === $signature ) {
				return $doc;
			}
		}

		return null;
	}

	/**
	 * A fingerprint of what changed, from the raw values, not their wording
	 * (the wording follows the language and the date and price formats).
	 *
	 * @param array<string, array> $changes
	 */
	private static function signature( array $changes ): string {
		$raw = array();
		foreach ( $changes as $field => $change ) {
			$raw[ $field ] = array( (string) ( $change['then_raw'] ?? '' ), (string) ( $change['now_raw'] ?? '' ) );
		}
		ksort( $raw );

		return hash( 'sha256', (string) wp_json_encode( $raw ) );
	}

	/**
	 * @param array<string, mixed> $vehicle
	 */
	private static function vehicle_label( array $vehicle ): string {
		$title = (string) ( $vehicle['title'] ?? '' );
		$plate = (string) ( $vehicle['plate'] ?? '' );

		return '' === $plate ? $title : trim( $title . ' (' . $plate . ')' );
	}

	private static function when( int $ts ): string {
		return $ts > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}
}
