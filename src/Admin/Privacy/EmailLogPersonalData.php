<?php
/**
 * E-mail log entries in the core privacy tools.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalLock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `mhm-rentiva-email-log` exporter and eraser.
 *
 * A log entry is found when it was sent to the address or when its stored
 * context carries the address -- the copy sent to the site's administrator
 * holds the same customer details. The export gives date and subject only:
 * the recipient of an administrator copy is staff, not the requester.
 */
final class EmailLogPersonalData {

	public const GROUP_ID = 'mhm-rentiva-email-log';

	private const TYPE = 'mhmrentiva_email_log';

	/**
	 * The page being erased: log ID => booking ID, for document e-mails.
	 *
	 * @var array<int, int>
	 */
	private static array $page_bookings = array();

	/**
	 * In $page_bookings: the entry's document could not be looked up.
	 */
	private const UNKNOWN_BOOKING = -1;

	/**
	 * Core exporter callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$page = max( 1, $page );
		$ids  = LogQuery::ids( self::TYPE, $email, false, PostQueue::PER_PAGE, ( $page - 1 ) * PostQueue::PER_PAGE );

		$items = array();
		foreach ( $ids as $id ) {
			$subject = (string) get_post_meta( $id, '_mhmrentiva_email_subject', true );
			$items[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'E-mails sent', 'mhm-rentiva' ),
				'item_id'     => 'email-log-' . $id,
				'data'        => array(
					array(
						'name'  => __( 'Date', 'mhm-rentiva' ),
						'value' => (string) get_post_field( 'post_date', $id ),
					),
					array(
						'name'  => __( 'Subject', 'mhm-rentiva' ),
						'value' => '' !== $subject ? $subject : (string) get_post_field( 'post_title', $id ),
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $ids ) < PostQueue::PER_PAGE,
		);
	}

	/**
	 * Core eraser callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		// A run starts with no "kept" marks of its own: an earlier run's
		// marks must not hide an entry whose booking's lock has ended since.
		if ( 1 === $page && ! LogQuery::clear_kept( self::TYPE, $email ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'The erasure stopped: earlier marks could not be cleared.', 'mhm-rentiva' ) ),
				'done'           => true,
			);
		}

		return PostQueue::erase(
			static function ( int $limit ) use ( $email ): array {
				$ids                 = LogQuery::ids( self::TYPE, $email, true, $limit );
				self::$page_bookings = self::bookings_of( $ids );

				return $ids;
			},
			static fn(): int => LogQuery::count_marked( self::TYPE, $email ),
			// A document's e-mail is the proof it was delivered: kept while its
			// booking is kept for the retention period.
			static fn( int $id ): ?string => self::kept( $id ) ? PostQueue::KEPT : PostQueue::delete_post( $id ),
			__( 'E-mail log entry', 'mhm-rentiva' ),
			$page,
			static fn( int $count ): string => sprintf(
				/* translators: %d: number of e-mail log entries */
				_n(
					'%d e-mail log entry is kept until the retention period of its booking ends.',
					'%d e-mail log entries are kept until the retention period of their booking ends.',
					$count,
					'mhm-rentiva'
				),
				$count
			)
		);
	}

	/**
	 * Whether the entry belongs to a booking kept for its retention period
	 * (by the map of the page being erased).
	 */
	private static function kept( int $log_id ): bool {
		return self::booking_kept( self::$page_bookings[ $log_id ] ?? 0 );
	}

	/**
	 * The given log entries that must stay: those of a booking kept for its
	 * legal retention period, and those whose booking could not be told.
	 * Shared by the privacy eraser and the daily age purge
	 * (EmailLogRetention).
	 *
	 * @param int[] $ids Log post IDs.
	 * @return int[]
	 */
	public static function retained_ids( array $ids ): array {
		$ids      = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$bookings = self::bookings_of( $ids );

		return array_values( array_filter( $ids, static fn( int $id ): bool => self::booking_kept( $bookings[ $id ] ?? 0 ) ) );
	}

	/**
	 * Whether an entry mapped to this booking stays. An unknown mapping, or a
	 * lock check whose read failed, is not "not locked". Only the last query
	 * of LegalLock::is_locked() shows its error here.
	 *
	 * @param int $booking_id Booking ID, 0 for none, UNKNOWN_BOOKING when not told.
	 */
	private static function booking_kept( int $booking_id ): bool {
		global $wpdb;

		if ( self::UNKNOWN_BOOKING === $booking_id ) {
			return true;
		}
		if ( $booking_id <= 0 ) {
			return false;
		}
		// A meta cache left empty by an earlier failed load would answer
		// "not locked" without a query (same as BookingAnonymizer).
		wp_cache_delete( $booking_id, 'post_meta' );
		$wpdb->last_error = '';

		return LegalLock::is_locked( $booking_id ) || self::query_failed();
	}

	/**
	 * Whether the last query reported an error.
	 *
	 * @phpstan-impure
	 */
	private static function query_failed(): bool {
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * The booking each log entry belongs to, for entries of a document
	 * e-mail: by the booking ID the entry carries, or (entries written before
	 * it did) by the document ID, mapped in one query for the page.
	 *
	 * @param int[] $ids Log post IDs.
	 * @return array<int, int> Log ID => booking ID.
	 */
	private static function bookings_of( array $ids ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}
		// Read the contexts fresh: a failed load caches "no meta", and an
		// entry whose context is not read must not count as "no booking".
		foreach ( $ids as $id ) {
			wp_cache_delete( $id, 'post_meta' );
		}
		$wpdb->last_error = '';
		update_meta_cache( 'post', $ids );
		if ( self::query_failed() ) {
			return array_fill_keys( $ids, self::UNKNOWN_BOOKING );
		}

		$out    = array();
		$by_doc = array();
		foreach ( $ids as $id ) {
			$context = json_decode( (string) get_post_meta( $id, '_mhmrentiva_email_context', true ), true );
			if ( ! is_array( $context ) ) {
				continue;
			}
			if ( isset( $context['booking_id'] ) && (int) $context['booking_id'] > 0 ) {
				$out[ $id ] = (int) $context['booking_id'];
			} elseif ( isset( $context['booking']['id'] ) && (int) $context['booking']['id'] > 0 ) {
				// Ordinary booking e-mails (Mailer::getBookingContext()): decision A
				// keeps every e-mail log row of a locked booking, not only documents.
				$out[ $id ] = (int) $context['booking']['id'];
			} elseif ( isset( $context['doc_id'] ) && is_string( $context['doc_id'] ) && '' !== $context['doc_id'] ) {
				$by_doc[ $context['doc_id'] ][] = $id;
			}
		}
		if ( array() === $by_doc ) {
			return $out;
		}

		// One query for the page: the bookings holding any of the page's
		// documents (a document row is canonical JSON, so its own ID reads
		// `"doc_id":"<id>"`; a reference to it from another document of the
		// same booking finds the same booking). Every status, the trash too:
		// a locked booking can be in the trash.
		$meta_query = array( 'relation' => 'OR' );
		foreach ( array_keys( $by_doc ) as $doc_id ) {
			$meta_query[] = array(
				'key'     => \MHMRentiva\Admin\Booking\Legal\LegalRecord::META,
				'value'   => '"doc_id":"' . $doc_id . '"',
				'compare' => 'LIKE',
			);
		}
		$bookings = get_posts(
			array(
				'post_type'      => 'mhmrentiva_booking',
				'post_status'    => array_keys( get_post_stati() ),
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// get_posts() already suppresses query filters by default.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded: at most one page of document IDs, read once per eraser page.
				'meta_query'     => $meta_query,
			)
		);
		if ( self::query_failed() ) {
			// Not knowing whose document it is is not "no booking": keep the
			// row; page one of the next run clears the mark and asks again.
			foreach ( $by_doc as $log_ids ) {
				foreach ( $log_ids as $id ) {
					$out[ $id ] = self::UNKNOWN_BOOKING;
				}
			}

			return $out;
		}
		// The found bookings' document lists, read fresh and checked: a list
		// not read is not "this document is not theirs".
		$bookings = array_map( 'intval', $bookings );
		foreach ( $bookings as $booking_id ) {
			wp_cache_delete( $booking_id, 'post_meta' );
		}
		$wpdb->last_error = '';
		update_meta_cache( 'post', $bookings );
		if ( self::query_failed() ) {
			foreach ( $by_doc as $log_ids ) {
				foreach ( $log_ids as $id ) {
					$out[ $id ] = self::UNKNOWN_BOOKING;
				}
			}

			return $out;
		}
		foreach ( $bookings as $booking_id ) {
			foreach ( \MHMRentiva\Admin\Booking\Legal\LegalRecord::all( $booking_id ) as $doc ) {
				foreach ( $by_doc[ $doc['doc_id'] ] ?? array() as $id ) {
					$out[ $id ] = (int) $booking_id;
				}
			}
		}

		return $out;
	}
}
