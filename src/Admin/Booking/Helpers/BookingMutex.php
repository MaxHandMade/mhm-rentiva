<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One lock per booking, for the decisions that must not cross: a cancellation
 * and the settlement of a remaining payment.
 *
 * A named database lock (GET_LOCK). It belongs to the connection, not to a
 * transaction: taking it opens none and commits none, so it can be held around
 * code that runs its own transaction or inside somebody else's, and the server
 * drops it when the connection goes away. The same connection may take a name
 * it already holds, and must then release it as many times as it took it;
 * run() does exactly that, so a caller holding the lock can call another one
 * that asks for it.
 *
 * The lock serialises only the code that asks for it. It says nothing about
 * what a transaction that is still open elsewhere has written: a decision
 * taken under it locks the booking's row first (BookingMetaReader::lockBookingRow())
 * and reads what it decides on from the database.
 */
final class BookingMutex {

	/** Seconds a waiter gives the holder before it reports the booking busy. */
	public const WAIT_SECONDS = 10;

	/**
	 * How many times this request holds each lock name.
	 *
	 * @var array<string, int>
	 */
	private static array $depth = array();

	/**
	 * Run the callback while holding the booking's lock.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param callable $callback   What to run under the lock.
	 * @param int      $timeout    Seconds to wait for a lock somebody else holds; 0 does not wait.
	 * @return mixed The callback's result.
	 * @throws BookingMutexBusy When the lock could not be had.
	 */
	public static function run( int $booking_id, callable $callback, int $timeout = self::WAIT_SECONDS ): mixed {
		return self::run_named( 'booking', $booking_id, $callback, $timeout );
	}

	/**
	 * The same lock for something other than a booking: 'order' and its number.
	 *
	 * @param string   $scope    What the number counts.
	 * @param int      $id       The number.
	 * @param callable $callback What to run under the lock.
	 * @param int      $timeout  Seconds to wait for a lock somebody else holds; 0 does not wait.
	 * @return mixed The callback's result.
	 * @throws BookingMutexBusy When the lock could not be had.
	 */
	public static function run_named( string $scope, int $id, callable $callback, int $timeout = self::WAIT_SECONDS ): mixed {
		global $wpdb;

		$name = self::name( $id, $scope );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, $timeout ) ) );
		if ( '1' !== (string) $taken ) {
			throw new BookingMutexBusy( 'mhmrentiva_booking_busy' );
		}
		self::$depth[ $name ] = ( self::$depth[ $name ] ?? 0 ) + 1;

		try {
			return $callback();
		} finally {
			--self::$depth[ $name ];
			if ( self::$depth[ $name ] <= 0 ) {
				unset( self::$depth[ $name ] );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Seconds a decision on this booking waits for the lock, or for the
	 * booking's row: WAIT_SECONDS unless the site says otherwise, between 1 and
	 * 50 (a row lock cannot wait less than a second).
	 */
	public static function waitSeconds( int $booking_id ): int {
		/**
		 * Filters how long a decision on a booking waits for the booking's lock.
		 *
		 * @param int $seconds    Seconds to wait.
		 * @param int $booking_id Booking ID.
		 */
		$seconds = (int) apply_filters( 'mhmrentiva_booking_lock_wait', self::WAIT_SECONDS, $booking_id );

		return max( 1, min( 50, $seconds ) );
	}

	/**
	 * Does this request hold the booking's lock right now?
	 */
	public static function isHeld( int $booking_id ): bool {
		return ( self::$depth[ self::name( $booking_id ) ] ?? 0 ) > 0;
	}

	/**
	 * The lock's name on the database server: one per site and booking.
	 *
	 * Named locks are shared by the whole server, not kept per database: two
	 * sites on one server have a booking of the same number. The hash of the
	 * database and the table prefix (which names the network's site too) keeps
	 * the name under MySQL's 64 characters.
	 */
	public static function name( int $booking_id, string $scope = 'booking' ): string {
		global $wpdb;

		// constant(), guarded: DB_NAME is defined by wp-config.php, which static analysis never loads.
		$db_name = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';

		return 'mhmrentiva_' . $scope . '_' . substr( md5( $db_name . '|' . $wpdb->get_blog_prefix() ), 0, 12 ) . '_' . $booking_id;
	}
}
