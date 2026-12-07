<?php
/**
 * Eraser callback for a person's bookings.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalLockGuard;
use MHMRentiva\Admin\Utilities\Dashboard\DashboardPage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `mhm-rentiva-bookings` eraser.
 *
 * Closed bookings are anonymised, active ones are kept and named once. The
 * queue never shifts by $page: an anonymised booking stops matching, so each
 * call takes the first fifty closed bookings that still match and were not
 * marked as failed in the last ErasureMarker::WINDOW seconds. The anonymiser
 * takes each booking's lock; it is idempotent, so overlapping runs reach the
 * same state. A booking busy with a document being sent is left out for two
 * minutes only (ErasureMarker::mark_for()).
 */
final class BookingEraser {

	private const PER_PAGE = 50;

	private const ACTIVE_LIST = 20;

	/** How long a busy booking stays out of the queue. */
	private const BUSY_SECONDS = 120;

	/**
	 * Core eraser callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);

		if ( '' === EmailMatch::normalise( $email ) ) {
			return $result;
		}

		$account         = get_user_by( 'email', EmailMatch::normalise( $email ) );
		$subject_user_id = $account instanceof \WP_User ? (int) $account->ID : 0;

		if ( 1 === $page ) {
			$result = self::page_one_notes( $email, $subject_user_id, $result );
			// A run starts with no "kept" marks of its own: an earlier run's
			// marks must not hide a booking (its lock may since have been
			// lifted, or it is to be reported again).
			if ( ! self::clear_retained_marks( $email ) ) {
				// Nothing was anonymised: the person's bookings still hold their data.
				$result['messages'][]     = __( 'The erasure stopped: earlier marks could not be cleared.', 'mhm-rentiva' );
				$result['items_retained'] = true;
				$result['done']           = true;

				return $result;
			}
		}

		// Later pages leave out the bookings this run already kept for their
		// retention period, so the queue moves on.
		$queue = BookingMatcher::ids( $email, 1 === $page ? 'queue' : 'queue_next', self::PER_PAGE );
		foreach ( $queue as $booking_id ) {
			$left = BookingAnonymizer::anonymize( $booking_id, $subject_user_id, $email );
			if ( array() === $left ) {
				ErasureMarker::clear( $booking_id );
				delete_post_meta( $booking_id, LegalLock::RETAINED_MARK );
				$result['items_removed'] = true;
				continue;
			}

			if ( array( LegalLock::RETENTION ) === $left ) {
				$result['items_retained'] = true;
				$now                      = time();
				update_post_meta( $booking_id, LegalLock::RETAINED_MARK, $now );
				wp_cache_delete( $booking_id, 'post_meta' );
				if ( (int) get_post_meta( $booking_id, LegalLock::RETAINED_MARK, true ) !== $now ) {
					// The booking would come back on the next page: stop rather than loop.
					$result['messages'][] = __( 'The erasure stopped: a booking could not be marked as kept.', 'mhm-rentiva' );
					$result['done']       = true;
					self::finish();

					return $result;
				}
				$result['messages'][] = sprintf(
					/* translators: 1: booking ID, 2: date the retention period ends */
					__( 'Booking #%1$d is kept whole until the retention period you set ends (%2$s). Ask again after that date to have it anonymised.', 'mhm-rentiva' ),
					$booking_id,
					LegalLockGuard::date( (string) LegalLock::retain_until( $booking_id ) )
				);
				continue;
			}

			if ( array( 'busy' ) === $left ) {
				// A document is being sent, or another request holds the
				// booking: left out for two minutes only, then a new run finds it.
				$result['items_retained'] = true;
				if ( ! ErasureMarker::mark_for( $booking_id, self::BUSY_SECONDS ) ) {
					// The booking would come back on the next page: stop rather than loop.
					$result['messages'][] = __( 'The erasure stopped: a booking could not be marked as busy.', 'mhm-rentiva' );
					$result['done']       = true;
					self::finish();

					return $result;
				}
				$result['messages'][] = sprintf(
					/* translators: %d: booking ID */
					__( 'Booking #%d is being worked on (a document is being sent, or the booking is busy); run the erasure again in two minutes.', 'mhm-rentiva' ),
					$booking_id
				);
				continue;
			}

			$result['items_retained'] = true;
			if ( ! ErasureMarker::mark( $booking_id ) ) {
				// The booking would come back on the next page: stop rather than loop.
				$result['messages'][] = __( 'The erasure stopped: a booking could not be marked as failed.', 'mhm-rentiva' );
				$result['done']       = true;
				self::finish();

				return $result;
			}
			$result['messages'][] = sprintf(
				/* translators: 1: booking ID, 2: comma-separated internal field group names. */
				__( 'Booking #%1$d could not be fully anonymised (%2$s); run the erasure again in 15 minutes.', 'mhm-rentiva' ),
				$booking_id,
				implode( ', ', $left )
			);
		}

		$result['done'] = count( $queue ) < self::PER_PAGE;
		if ( $result['done'] ) {
			self::finish();
		}

		return $result;
	}

	/**
	 * Messages the administrator needs once per run.
	 *
	 * @param string                                                                        $email           Requested address.
	 * @param int                                                                           $subject_user_id Account of the address.
	 * @param array{items_removed: bool, items_retained: bool, messages: string[], done: bool} $result          Result so far.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	private static function page_one_notes( string $email, int $subject_user_id, array $result ): array {
		$active = BookingMatcher::count( $email, 'active' );
		if ( $active > 0 ) {
			$ids  = BookingMatcher::ids( $email, 'active', self::ACTIVE_LIST );
			$list = implode( ', ', array_map( static fn( int $id ): string => '#' . $id, $ids ) );
			if ( $active > count( $ids ) ) {
				/* translators: %d: number of further bookings not listed. */
				$list .= sprintf( __( ' (+%d more)', 'mhm-rentiva' ), $active - count( $ids ) );
			}
			$result['messages'][] = sprintf(
				/* translators: 1: number of bookings, 2: list of booking numbers. */
				_n( '%1$d active booking kept: %2$s', '%1$d active bookings kept: %2$s', $active, 'mhm-rentiva' ),
				$active,
				$list
			);
			$result['items_retained'] = true;
		}

		$marked = BookingMatcher::count( $email, 'recently_marked' );
		if ( $marked > 0 ) {
			$result['messages'][] = sprintf(
				/* translators: %d: number of bookings. */
				_n( '%d booking could not be fully anonymised in the last 15 minutes; run the erasure again in 15 minutes.', '%d bookings could not be fully anonymised in the last 15 minutes; run the erasure again in 15 minutes.', $marked, 'mhm-rentiva' ),
				$marked
			);
			$result['items_retained'] = true;
		}

		$busy = BookingMatcher::count( $email, 'recently_busy' );
		if ( $busy > 0 ) {
			$result['messages'][] = sprintf(
				/* translators: %d: number of bookings. */
				_n( '%d booking is being worked on; run the erasure again in two minutes.', '%d bookings are being worked on; run the erasure again in two minutes.', $busy, 'mhm-rentiva' ),
				$busy
			);
			$result['items_retained'] = true;
		}

		if ( BookingMatcher::any_linked_order( $email ) ) {
			$result['messages'][] = __( 'Linked WooCommerce orders keep their billing details according to the WooCommerce privacy setting.', 'mhm-rentiva' );
		}

		if ( $subject_user_id > 0 ) {
			$result['messages'][] = __( 'The user account was not deleted; delete it from the Users screen if needed.', 'mhm-rentiva' );
		}

		return $result;
	}

	/**
	 * Remove the "kept" marks on every booking of the address. True when none
	 * is left.
	 *
	 * @param string $email Requested address.
	 * @return bool
	 */
	private static function clear_retained_marks( string $email ): bool {
		global $wpdb;

		// Every query is checked: a read that failed is not "no marks", and
		// a delete that failed is not "cleared".
		$offset = 0;
		do {
			$wpdb->last_error = '';
			$ids              = BookingMatcher::ids( $email, 'all', 500, $offset );
			if ( self::query_failed() ) {
				return false;
			}
			$read = count( $ids );
			if ( $read > 0 ) {
				$in = implode( ', ', array_map( 'intval', $ids ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a list of integers; the meta cache is cleared below.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ( {$in} )", LegalLock::RETAINED_MARK ) );
				foreach ( $ids as $id ) {
					wp_cache_delete( $id, 'post_meta' );
				}
				if ( false === $deleted ) {
					return false;
				}
			}
			$offset += 500;
		} while ( 500 === $read );

		// The check that decides: a mark left (one a failed read never
		// reached, or a failed delete kept) or a count that could not be
		// read stops the run.
		$wpdb->last_error = '';

		return 0 === BookingMatcher::count_or_null( $email, 'retained' );
	}

	/**
	 * Whether the last database query reported an error (the caller clears
	 * the error before the query it means). Reads state each query changes.
	 *
	 * @phpstan-impure
	 *
	 * @return bool
	 */
	private static function query_failed(): bool {
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * The dashboard caches customer names and phones for twelve hours.
	 *
	 * @return void
	 */
	private static function finish(): void {
		if ( class_exists( DashboardPage::class ) ) {
			DashboardPage::clear_dashboard_cache();
		}
	}
}
