<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A booking's meta and row, straight from the database: what a decision taken
 * under a lock reads.
 *
 * A deleted cache entry does not make the next get_post_meta() read the
 * database: on a shared object cache another request can put a value it read
 * before a payment committed back in between, and a decision taken on it
 * overwrites that payment.
 */
final class BookingMetaReader {

	/** InnoDB: the wait for a row lock ran out. */
	private const LOCK_WAIT_TIMEOUT = 1205;

	/** InnoDB: this statement was chosen to break a deadlock. */
	private const DEADLOCK = 1213;

	/**
	 * One booking meta value.
	 *
	 * Every row of the key is read: rows that disagree (a duplicate key with
	 * two values) are not a value, and they read as a failure, so the caller
	 * refuses. No row reads as ''.
	 *
	 * @param bool $lock A locking read; see rows().
	 * @throws BookingMutexBusy  When a row lock held elsewhere was not released in time.
	 * @throws \RuntimeException When the read failed or the rows disagree ('mhmrentiva_booking_read_failed').
	 */
	public static function one( int $booking_id, string $key, bool $lock = false ): string {
		$rows = self::rows( $booking_id, $key, $lock );
		if ( count( array_unique( $rows ) ) > 1 ) {
			throw new \RuntimeException( 'mhmrentiva_booking_read_failed' );
		}

		return $rows[0] ?? '';
	}

	/**
	 * Every row of one booking meta key, oldest first.
	 *
	 * @param bool $lock A locking read (`FOR UPDATE`): the latest committed rows
	 *                   (and this transaction's own writes), not the
	 *                   transaction's snapshot, and the rows stay locked until
	 *                   the transaction ends.
	 * @return list<string>
	 * @throws BookingMutexBusy  When a row lock held elsewhere was not released in time.
	 * @throws \RuntimeException When the read failed ('mhmrentiva_booking_read_failed').
	 */
	public static function rows( int $booking_id, string $key, bool $lock = false ): array {
		global $wpdb;

		$sql    = $wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
			$booking_id,
			$key
		);
		$values = self::column( $lock ? $sql . ' FOR UPDATE' : $sql, $lock );

		return array_values( array_map( 'strval', $values ) );
	}

	/**
	 * Lock the booking's own row until the open transaction ends.
	 *
	 * The row every decision on a booking can meet on, whatever meta it goes on
	 * to read or write: a transaction that has decided and not yet committed
	 * keeps it locked, so the next one waits here and then reads what was
	 * committed. As the first statement of a transaction it also keeps a plain
	 * read from fixing the transaction's view before the wait. Outside a
	 * transaction the lock ends with the statement.
	 *
	 * @return bool Whether the booking's row exists.
	 * @throws BookingMutexBusy  When the row was not released in time.
	 * @throws \RuntimeException When the read failed ('mhmrentiva_booking_read_failed').
	 */
	public static function lockBookingRow( int $booking_id ): bool {
		global $wpdb;

		$row = self::column( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $booking_id ), true );

		return array() !== $row;
	}

	/**
	 * The booking's post status, and its row locked as lockBookingRow() does.
	 * What is committed now: a plain read may see what was there when this
	 * transaction first looked.
	 *
	 * @return string|null Null when the booking's row does not exist.
	 * @throws BookingMutexBusy  When the row was not released in time.
	 * @throws \RuntimeException When the read failed ('mhmrentiva_booking_read_failed').
	 */
	public static function lockedPostStatus( int $booking_id ): ?string {
		global $wpdb;

		$row = self::column( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $booking_id ), true );

		return array() !== $row ? (string) $row[0] : null;
	}

	/**
	 * One column of a prepared statement's rows.
	 *
	 * @param string $sql     A prepared statement.
	 * @param bool   $locking A locking read: a wait that runs out is an answer
	 *                        here, not an error to print.
	 * @return list<mixed>
	 * @throws BookingMutexBusy  When a row lock held elsewhere was why it failed.
	 * @throws \RuntimeException When it failed for another reason.
	 */
	private static function column( string $sql, bool $locking ): array {
		global $wpdb;

		$errno    = 0;
		$suppress = $locking ? $wpdb->suppress_errors( true ) : null;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A locked decision must not trust the object cache; every caller prepares $sql.
			$ran = $wpdb->query( $sql );
			// A statement that never ran leaves the rows of the one before it.
			if ( is_int( $ran ) && '' === (string) $wpdb->last_error ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- no SQL is passed; this reads the result of the prepared query above.
				return 0 === $ran ? array() : array_values( $wpdb->get_col() );
			}
			$errno = $wpdb->dbh instanceof \mysqli ? (int) $wpdb->dbh->errno : 0;
		} catch ( \mysqli_sql_exception $e ) {
			// The driver was told to throw (a process-wide setting other code
			// may change); the failure is the same one.
			$errno = (int) $e->getCode();
		} finally {
			if ( null !== $suppress ) {
				$wpdb->suppress_errors( $suppress );
			}
		}

		if ( in_array( $errno, array( self::LOCK_WAIT_TIMEOUT, self::DEADLOCK ), true ) ) {
			throw new BookingMutexBusy( 'mhmrentiva_booking_busy' );
		}

		throw new \RuntimeException( 'mhmrentiva_booking_read_failed' );
	}
}
