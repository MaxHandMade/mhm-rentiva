<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The claim a request holds on a booking while it sends a document, so a
 * repeated request does not send it twice and the personal-data erasure
 * waits until the document is sent and recorded.
 *
 * One post meta row per claim: JSON {key, at}. A claim is live for
 * LIVE_SECONDS; a request that died between sending and recording leaves a
 * stale row, which no one honours and the next claim removes. A post meta
 * row, not a transient: a transient may be dropped by an object cache at
 * any time, and the erasure must see the claim.
 *
 * take() decides, so its caller holds the booking's lock (BookingMutex).
 *
 * @since 6.6.0
 */
final class LegalClaim {

	public const META = '_mhmrentiva_legal_claim';

	public const LIVE_SECONDS = 600;

	/**
	 * Claim the key for this request. False when a live claim with the same
	 * key exists, or the claim could not be stored. Call under the booking's
	 * lock.
	 */
	public static function take( int $booking_id, string $key ): bool {
		$live = false;
		foreach ( self::rows( $booking_id ) as $raw => $row ) {
			if ( ! self::is_live( $row ) ) {
				delete_post_meta( $booking_id, self::META, wp_slash( (string) $raw ) );
				continue;
			}
			if ( $row['key'] === $key ) {
				$live = true;
			}
		}
		if ( $live ) {
			return false;
		}

		$now  = time();
		$json = wp_json_encode(
			array(
				'key' => $key,
				'at'  => $now,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $json ) || false === add_post_meta( $booking_id, self::META, wp_slash( $json ), false ) ) {
			return false;
		}

		// A filter can short-circuit any meta write: read it back.
		foreach ( self::rows( $booking_id ) as $row ) {
			if ( $row['key'] === $key && $row['at'] === $now ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove this request's claim.
	 */
	public static function release( int $booking_id, string $key ): void {
		foreach ( self::rows( $booking_id ) as $raw => $row ) {
			if ( $row['key'] === $key ) {
				delete_post_meta( $booking_id, self::META, wp_slash( (string) $raw ) );
			}
		}
	}

	/**
	 * Whether any request is sending a document of this booking now.
	 */
	public static function has_live( int $booking_id ): bool {
		foreach ( self::rows( $booking_id ) as $row ) {
			if ( self::is_live( $row ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove every claim of the booking (the erasure, under the lock).
	 */
	public static function clear( int $booking_id ): void {
		delete_post_meta( $booking_id, self::META );
	}

	/**
	 * The booking's claim rows, read past the meta cache, keyed by the
	 * stored value.
	 *
	 * @return array<string, array{key:string,at:int}>
	 */
	private static function rows( int $booking_id ): array {
		wp_cache_delete( $booking_id, 'post_meta' );
		$out = array();
		foreach ( (array) get_post_meta( $booking_id, self::META, false ) as $raw ) {
			$row = is_string( $raw ) ? json_decode( $raw, true ) : null;
			if ( is_array( $row ) && isset( $row['key'], $row['at'] ) && is_string( $row['key'] ) ) {
				$out[ $raw ] = array(
					'key' => $row['key'],
					'at'  => (int) $row['at'],
				);
			}
		}

		return $out;
	}

	private static function is_live( array $row ): bool {
		return $row['at'] >= time() - self::LIVE_SECONDS;
	}
}
