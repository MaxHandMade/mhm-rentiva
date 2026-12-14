<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A booking's sealed documents: each one a row of its own in the booking's
 * meta, never edited once written.
 *
 * A row is canonical JSON (keys sorted at every level, Unicode and slashes
 * unescaped) of an envelope: doc_id, doc_type, version, supersedes,
 * request_key, created_at, created_by, retain_until, payload, hash_alg and
 * hash. The hash is taken over the canonical JSON of the envelope without
 * its `hash` key, so anybody holding the row can check it. Who received a
 * document and how is not part of it: those are separate rows
 * (LegalDelivery), so recording a delivery never touches what was sealed.
 *
 * A correction is a new version of the same document type (`supersedes`
 * names the row it corrects); the corrected row stays.
 *
 * @since 6.6.0
 */
final class LegalRecord {

	public const META = '_mhmrentiva_legal_doc';

	public const HASH_ALG = 'sha256';

	private const BOOKING_TYPE = 'mhmrentiva_booking';

	/**
	 * Seal a document on a booking.
	 *
	 * Runs under the booking's lock (the lock is re-entrant: a caller that
	 * already holds it may call this). A second call with the same request
	 * key, type and payload returns the row the first one wrote; the same key
	 * with another type or payload is refused with status 409.
	 *
	 * @param int         $booking_id  Booking ID.
	 * @param string      $doc_type    Document type, a key (for example 'handover_pickup').
	 * @param array       $payload     What the document says.
	 * @param string      $request_key The caller's key for this request (a retry sends the same one).
	 * @param string|null $supersedes  doc_id of the row this one corrects, of the same type.
	 * @return array|WP_Error The sealed envelope.
	 */
	public static function seal( int $booking_id, string $doc_type, array $payload, string $request_key, ?string $supersedes = null ): array|WP_Error {
		$post = get_post( $booking_id );
		if ( ! $post || self::BOOKING_TYPE !== $post->post_type ) {
			return new WP_Error( 'mhmrentiva_legal_no_booking', __( 'Booking not found.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}

		$doc_type    = sanitize_key( $doc_type );
		$request_key = trim( $request_key );
		if ( '' === $doc_type || '' === $request_key || strlen( $request_key ) > 191 ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'The document request is incomplete.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		try {
			return BookingMutex::run(
				$booking_id,
				static fn () => self::seal_locked( $booking_id, $doc_type, $payload, $request_key, $supersedes ),
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return new WP_Error( 'mhmrentiva_booking_busy', __( 'This booking is being changed in another window. Try again in a moment.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
	}

	/**
	 * Every sealed document of a booking, oldest first; optionally of one type.
	 *
	 * @return array<int, array>
	 */
	public static function all( int $booking_id, ?string $doc_type = null ): array {
		$docs = self::decode_rows( get_post_meta( $booking_id, self::META, false ) );
		if ( null === $doc_type ) {
			return $docs;
		}

		return array_values(
			array_filter(
				$docs,
				static fn ( array $doc ): bool => $doc['doc_type'] === $doc_type
			)
		);
	}

	/**
	 * The highest version of one document type, or null when there is none.
	 */
	public static function latest( int $booking_id, string $doc_type ): ?array {
		$latest = null;
		foreach ( self::all( $booking_id, $doc_type ) as $doc ) {
			if ( null === $latest || (int) $doc['version'] > (int) $latest['version'] ) {
				$latest = $doc;
			}
		}

		return $latest;
	}

	/**
	 * One document of this booking by its ID; null when the booking has no
	 * such document (another booking's document is not this booking's).
	 */
	public static function find( int $booking_id, string $doc_id ): ?array {
		foreach ( self::all( $booking_id ) as $doc ) {
			if ( $doc['doc_id'] === $doc_id ) {
				return $doc;
			}
		}

		return null;
	}

	/**
	 * Whether an envelope still matches its hash.
	 */
	public static function verify( array $doc ): bool {
		if ( ! isset( $doc['hash'], $doc['hash_alg'] ) || self::HASH_ALG !== $doc['hash_alg'] || ! is_string( $doc['hash'] ) ) {
			return false;
		}

		$expected = self::hash_of( $doc );

		return null !== $expected && hash_equals( $expected, $doc['hash'] );
	}

	/**
	 * Canonical JSON: associative arrays sorted by key at every level, lists
	 * kept in order, Unicode and slashes unescaped. False when the data cannot
	 * be encoded (invalid UTF-8).
	 */
	public static function canonical_json( array $data ): string|false {
		return wp_json_encode( self::sort_keys( $data ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * The first characters of a document's hash, the form an e-mail prints.
	 */
	public static function short_hash( array $doc ): string {
		return substr( (string) ( $doc['hash'] ?? '' ), 0, 12 );
	}

	/**
	 * The part of seal() that runs under the lock.
	 */
	private static function seal_locked( int $booking_id, string $doc_type, array $payload, string $request_key, ?string $supersedes ): array|WP_Error {
		$payload_json = self::canonical_json( $payload );
		if ( false === $payload_json ) {
			return new WP_Error( 'mhmrentiva_legal_payload_invalid', __( 'The document could not be stored.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		// Read from the database, not the meta cache: the cache may have been
		// filled before this request took the lock, and another request may
		// have sealed a document since.
		$docs = self::decode_rows( self::fresh_rows( $booking_id ) );

		// Before the replay below: a booking erased since the first request
		// does not get that document back either.
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			return ErasedBooking::error();
		}
		// Only a live booking takes a document: in the trash it would lock
		// the booking there, and an auto-draft is deleted by WordPress. Before
		// the replay too: a repeated request does not seal there either.
		$not_live = LiveBooking::refusal( $booking_id );
		if ( null !== $not_live ) {
			return $not_live;
		}

		$version = 0;
		$found   = false;
		foreach ( $docs as $doc ) {
			if ( $doc['request_key'] === $request_key ) {
				$same = $doc['doc_type'] === $doc_type && self::canonical_json( $doc['payload'] ) === $payload_json;
				if ( $same ) {
					return $doc;
				}
				return new WP_Error( 'mhmrentiva_request_key_conflict', __( 'This request was already used for another document.', 'mhm-rentiva' ), array( 'status' => 409 ) );
			}
			if ( $doc['doc_type'] === $doc_type ) {
				$version = max( $version, (int) $doc['version'] );
				if ( null !== $supersedes && $doc['doc_id'] === $supersedes ) {
					$found = true;
				}
			}
		}

		if ( null !== $supersedes && ! $found ) {
			return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document to correct was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}

		$created_at = time();
		$envelope   = array(
			'doc_id'       => wp_generate_uuid4(),
			'doc_type'     => $doc_type,
			'version'      => $version + 1,
			'supersedes'   => $supersedes,
			'request_key'  => $request_key,
			'created_at'   => $created_at,
			'created_by'   => get_current_user_id(),
			'retain_until' => self::retain_until( $created_at ),
			'payload'      => $payload,
			'hash_alg'     => self::HASH_ALG,
		);

		// Decoded back from its own JSON, so the caller holds exactly what a
		// later read returns.
		$envelope = json_decode( (string) self::canonical_json( $envelope ), true );
		$hash     = self::hash_of( $envelope );
		if ( null === $hash ) {
			return new WP_Error( 'mhmrentiva_legal_payload_invalid', __( 'The document could not be stored.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}
		$envelope['hash'] = $hash;
		$row              = (string) self::canonical_json( $envelope );

		// The meta API unslashes what it is given; the row is JSON and may
		// carry backslashes.
		if ( false === add_post_meta( $booking_id, self::META, wp_slash( $row ), false ) ) {
			return new WP_Error( 'mhmrentiva_legal_write_failed', __( 'The document could not be stored.', 'mhm-rentiva' ), array( 'status' => 500 ) );
		}

		$doc = json_decode( $row, true );

		/**
		 * Fires after a legal document was sealed on a booking.
		 *
		 * @since 6.6.0
		 *
		 * @param int   $booking_id Booking ID.
		 * @param array $doc        The sealed envelope.
		 */
		do_action( 'mhmrentiva_legal_doc_sealed', $booking_id, $doc );

		return $doc;
	}

	/**
	 * The date until which a document sealed now is kept: the retention
	 * setting's years after the seal, from the start of the following day in
	 * the site's time zone. Null when no retention period is set.
	 */
	public static function retain_until( int $created_at ): ?string {
		$years = (int) SettingsCore::get( 'mhmrentiva_legal_retention_years', 0 );
		if ( $years <= 0 ) {
			return null;
		}

		return ( new \DateTimeImmutable( '@' . $created_at ) )
			->setTimezone( wp_timezone() )
			->modify( '+' . $years . ' years' )
			->modify( '+1 day' )
			->format( 'Y-m-d' );
	}

	/**
	 * Hash of an envelope without its `hash` key; null if it cannot be encoded.
	 */
	private static function hash_of( array $doc ): ?string {
		unset( $doc['hash'] );
		$json = self::canonical_json( $doc );

		return false === $json ? null : hash( self::HASH_ALG, $json );
	}

	/**
	 * The booking's document rows straight from the database.
	 *
	 * @return array<int, string>
	 */
	private static function fresh_rows( int $booking_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read under the booking's lock; the meta cache may predate the lock.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $booking_id, self::META ) );

		return array_map( 'maybe_unserialize', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Decode stored rows into envelopes; rows that are not envelopes are left out.
	 *
	 * @param array $rows Stored meta values.
	 * @return array<int, array>
	 */
	private static function decode_rows( array $rows ): array {
		$docs = array();
		foreach ( $rows as $row ) {
			$doc = is_string( $row ) ? json_decode( $row, true ) : null;
			if ( is_array( $doc ) && isset( $doc['doc_id'], $doc['doc_type'], $doc['version'], $doc['request_key'], $doc['payload'] ) && is_array( $doc['payload'] ) ) {
				$docs[] = $doc;
			}
		}

		return $docs;
	}

	/**
	 * Sort associative arrays by key, recursively; lists keep their order.
	 */
	private static function sort_keys( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) ) {
				$data[ $key ] = self::sort_keys( $value );
			}
		}
		if ( ! array_is_list( $data ) ) {
			ksort( $data, SORT_STRING );
		}

		return $data;
	}
}
