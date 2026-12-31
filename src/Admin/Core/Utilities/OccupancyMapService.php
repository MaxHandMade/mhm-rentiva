<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core\Utilities;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Screen-wide occupancy scan; the transient below IS the caching layer.

/**
 * Raw-data fleet occupancy map: one screen-wide query over an arbitrary
 * [start, end] window, no per-row SQL.
 *
 * Generalizes the closed VehicleColumns::get_week_bookings_map() (window
 * was hard-coded to "today .. today+6", single-window memo) so the 7-day
 * strip and a full month matrix can share one service and one cache without
 * poisoning each other's result in the same request.
 *
 * "Counts as occupied" is defined HERE, once, for every consumer:
 *  - painted statuses: pending, confirmed, in_progress, completed
 *    (meta `_mhmrentiva_status`, legacy OR `_mhmrentiva_booking_status`);
 *  - a booking with NEITHER meta key set to a non-empty value resolves to
 *    `pending` — the same fold `BookingColumns::apply_status_filter()` and
 *    the canonical KPI enumeration already apply, so a status-less booking
 *    is never silently invisible to the `pending` chip on one screen while
 *    painting/counting on another;
 *  - a `pending` booking (status-less included, since it resolves to
 *    `pending` above) whose `_mhmrentiva_payment_deadline` has passed is
 *    NOT occupied — the exemption is part of the definition, not a filter
 *    layered on top afterwards. This deliberately CHANGES the old
 *    week-map's behavior, which carried no exemption at all;
 *  - a use an add-on reports through `mhmrentiva_vehicle_holds` paints as
 *    `confirmed`, with booking id 0 and the use's own label.
 *
 * @since 6.1.0
 */
final class OccupancyMapService {


	/**
	 * Per-request memo, keyed by "$start|$end". The old week-map's single
	 * `?array` memo assumed one window per request; it would poison mixed
	 * windows (the 7-day strip and a month matrix) in the same request.
	 *
	 * @var array<string, array<int, array<string, list<array{booking_id: int, status: string, label?: string}>>>>
	 */
	private static array $memo = array();

	/**
	 * Generation scope of the vehicle-stats keys (see Cache::generation()).
	 */
	private const GENERATION_SCOPE = 'vehicle_stats';

	/**
	 * The occupied-status set, defined ONCE for every consumer: this
	 * service's own scan, BookingColumns::get_calendar_row_source()'s
	 * mirror of it, and the "can this status ever paint?" test the Bookings
	 * Calendar face runs before explaining an empty result. It used to exist
	 * as three textual copies (two SQL `IN (...)` lists and one PHP array),
	 * which is exactly the drift the docblock above promises does not exist.
	 *
	 * @var array<int, string>
	 */
	public const PAINTED_STATUSES = array( 'pending', 'confirmed', 'in_progress', 'completed' );

	/**
	 * PAINTED_STATUSES in the comma-separated form MySQL's FIND_IN_SET()
	 * takes, so both queries can express "status is one of the occupied
	 * statuses" with a SINGLE, fixed `%s` placeholder — the set can grow or
	 * shrink without either SQL string being rebuilt by concatenation.
	 * (Status slugs never contain a comma; they are `[a-z_]` keys minted by
	 * Status::allowed().)
	 */
	public static function painted_statuses_csv(): string {
		return implode( ',', self::PAINTED_STATUSES );
	}

	/**
	 * Precedence for reduce(): strongest status wins when a cell carries
	 * more than one raw entry. Same map the old week-map used inline.
	 */
	private const PRECEDENCE = array(
		'completed'   => 1,
		'pending'     => 2,
		'confirmed'   => 3,
		'in_progress' => 4,
	);

	/**
	 * Raw occupancy map for the closed window [$start, $end] (both
	 * 'Y-m-d'), one query for every vehicle on the screen.
	 *
	 * NO precedence reduction here — a day can hold several bookings with
	 * different statuses, and every one of them must survive; reduce()
	 * collapses a single cell down to one winning status.
	 *
	 * @return array<int, array<string, list<array{booking_id: int, status: string, label?: string}>>>
	 */
	public static function get_map( string $start, string $end ): array {
		$memo_key = $start . '|' . $end;
		if ( isset( self::$memo[ $memo_key ] ) ) {
			return self::$memo[ $memo_key ];
		}

		global $wpdb;

		// Short-lived transient: the scan below walks the FULL booking
		// history (postmeta values are unindexed), so it must not run on
		// every list/matrix load. The key sits under the same
		// `mhmrentiva_vehicle_stats_` pattern invalidate() deletes, and carries
		// the stats generation invalidate() moves, so booking/vehicle saves
		// invalidate it immediately on every transient backend.
		$cache_key = 'mhmrentiva_vehicle_stats_occmap_' . $start . '_' . $end . '_' . self::generation();
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			self::$memo[ $memo_key ] = $cached;
			return $cached;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.ID AS booking_id,
                        COALESCE(NULLIF(pm_v1.meta_value, ''), pm_v2.meta_value) AS vehicle_id,
                        COALESCE(NULLIF(pm_p1.meta_value, ''), pm_p2.meta_value) AS pickup_date,
                        COALESCE(NULLIF(pm_d1.meta_value, ''), pm_d2.meta_value, pm_d3.meta_value) AS dropoff_date,
                        COALESCE(NULLIF(pm_s1.meta_value, ''), NULLIF(pm_s2.meta_value, ''), 'pending') AS status,
                        pm_deadline.meta_value AS deadline
                FROM {$wpdb->posts} b
                LEFT JOIN {$wpdb->postmeta} pm_s1 ON b.ID = pm_s1.post_id AND pm_s1.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_s2 ON b.ID = pm_s2.post_id AND pm_s2.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_v1 ON b.ID = pm_v1.post_id AND pm_v1.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_v2 ON b.ID = pm_v2.post_id AND pm_v2.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_p1 ON b.ID = pm_p1.post_id AND pm_p1.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_p2 ON b.ID = pm_p2.post_id AND pm_p2.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_d1 ON b.ID = pm_d1.post_id AND pm_d1.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_d2 ON b.ID = pm_d2.post_id AND pm_d2.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_d3 ON b.ID = pm_d3.post_id AND pm_d3.meta_key = %s
                LEFT JOIN {$wpdb->postmeta} pm_deadline ON b.ID = pm_deadline.post_id AND pm_deadline.meta_key = %s
                WHERE b.post_type = %s
                AND b.post_status IN ('publish', 'private', 'pending')
                HAVING vehicle_id IS NOT NULL AND pickup_date IS NOT NULL AND dropoff_date IS NOT NULL
                AND pickup_date <= %s AND dropoff_date >= %s
                AND FIND_IN_SET(status, %s) > 0
                AND (
                    status != 'pending' OR
                    deadline IS NULL OR
                    deadline = '' OR
                    deadline > %s
                )",
				'_mhmrentiva_status',
				'_mhmrentiva_booking_status',
				'_mhmrentiva_vehicle_id',
				'_mhmrentiva_booking_vehicle_id',
				'_mhmrentiva_pickup_date',
				'_mhmrentiva_booking_pickup_date',
				'_mhmrentiva_dropoff_date',
				'_mhmrentiva_return_date',
				'_mhmrentiva_end_date',
				'_mhmrentiva_payment_deadline',
				'mhmrentiva_booking',
				$end,
				$start,
				self::painted_statuses_csv(),
				current_time( 'mysql', true )
			)
		);

		$map      = array();
		$start_ts = strtotime( $start );
		$end_ts   = strtotime( $end );

		foreach ( (array) $rows as $row ) {
			$vehicle_id = (int) $row->vehicle_id;
			$pickup_ts  = strtotime( (string) $row->pickup_date );
			$dropoff_ts = strtotime( (string) $row->dropoff_date );
			if ( $vehicle_id <= 0 || false === $pickup_ts || false === $dropoff_ts ) {
				continue;
			}

			$from = max( $pickup_ts, $start_ts );
			$to   = min( $dropoff_ts, $end_ts );
			for ( $ts = $from; $ts <= $to; $ts += DAY_IN_SECONDS ) {
				$day                          = gmdate( 'Y-m-d', $ts );
				$map[ $vehicle_id ][ $day ][] = array(
					'booking_id' => (int) $row->booking_id,
					'status'     => (string) $row->status,
				);
			}
		}

		$holds = self::holds( $start, $end );
		foreach ( $holds ?? array() as $vehicle_id => $vehicle_holds ) {
			foreach ( $vehicle_holds as $hold ) {
				$from = max( (int) strtotime( SiteTime::local_date( $hold['start'] ) ), $start_ts );
				$to   = min( (int) strtotime( SiteTime::local_date( $hold['end'] ) ), $end_ts );
				for ( $ts = $from; $ts <= $to; $ts += DAY_IN_SECONDS ) {
					$map[ $vehicle_id ][ gmdate( 'Y-m-d', $ts ) ][] = array(
						'booking_id' => 0,
						'status'     => 'confirmed',
						'label'      => $hold['label'],
					);
				}
			}
		}

		// A map drawn without a readable answer is not kept for the next request.
		// This request does keep it: a list asks once per row, and its rows must agree.
		if ( null !== $holds ) {
			set_transient( $cache_key, $map, 5 * MINUTE_IN_SECONDS );
		}

		self::$memo[ $memo_key ] = $map;
		return $map;
	}

	/**
	 * The vehicles' uses that are not bookings, over the local days
	 * [$start, $end]; null when they could not be read.
	 *
	 * @return array<int, list<array{start: int, end: int, label: string, key: string}>>|null
	 */
	private static function holds( string $start, string $end ): ?array {
		$from = SiteTime::instant( $start );
		$to   = SiteTime::instant( gmdate( 'Y-m-d', (int) strtotime( $end ) + DAY_IN_SECONDS ) );

		// One second early, as BookingConflicts::calendar_days(): a use that ends at the first midnight paints that day.
		return null === $from || null === $to ? array() : BookingConflicts::vehicle_holds( null, $from - 1, $to );
	}

	/**
	 * Vehicles that are in use on a day of [$start, $end] for something that
	 * is not a booking of theirs.
	 *
	 * @return list<int>
	 */
	public static function held_vehicle_ids( string $start, string $end ): array {
		$ids = array();
		foreach ( self::get_map( $start, $end ) as $vehicle_id => $days ) {
			foreach ( $days as $entries ) {
				if ( in_array( 0, array_column( $entries, 'booking_id' ), true ) ) {
					$ids[] = $vehicle_id;
					break;
				}
			}
		}

		return $ids;
	}

	/**
	 * What takes a day, in words: the strongest booking status, then the names
	 * of the uses that are not bookings. A use without a name reads as the
	 * status it is painted with.
	 *
	 * @param list<array{booking_id: int, status: string, label?: string}> $cell_entries
	 */
	public static function describe( array $cell_entries ): string {
		$booked = self::reduce( self::bookings_in( $cell_entries ) );
		$words  = '' === $booked ? array() : array( Status::get_label( $booked ) );
		foreach ( $cell_entries as $entry ) {
			if ( $entry['booking_id'] <= 0 ) {
				$label   = $entry['label'] ?? '';
				$words[] = '' !== $label ? $label : Status::get_label( $entry['status'] );
			}
		}

		return implode( ', ', array_unique( $words ) );
	}

	/**
	 * The cell's bookings, without the uses that are not bookings.
	 *
	 * @param list<array{booking_id: int, status: string, label?: string}> $cell_entries
	 * @return list<array{booking_id: int, status: string, label?: string}>
	 */
	public static function bookings_in( array $cell_entries ): array {
		return array_values( array_filter( $cell_entries, static fn( array $entry ): bool => $entry['booking_id'] > 0 ) );
	}

	/**
	 * Collapse one cell's raw entry list to the single strongest status,
	 * applying the completed < pending < confirmed < in_progress
	 * precedence. Returns '' for an empty list.
	 *
	 * @param list<array{booking_id: int, status: string, label?: string}> $cell_entries
	 */
	public static function reduce( array $cell_entries ): string {
		$winner        = '';
		$winner_weight = 0;
		foreach ( $cell_entries as $entry ) {
			$status = (string) ( $entry['status'] ?? '' );
			$weight = self::PRECEDENCE[ $status ] ?? 0;
			if ( '' === $winner || $weight > $winner_weight ) {
				$winner        = $status;
				$winner_weight = $weight;
			}
		}

		return $winner;
	}

	/**
	 * Prefix-DELETE every vehicle-stats transient (occupancy maps included)
	 * from wp_options. Moved here from
	 * VehicleColumns::clear_vehicle_stats_cache(), which now delegates —
	 * other code still calls that method directly.
	 *
	 * Raw option-table DELETEs do not reach an external object cache backing
	 * transients, nor this request's in-memory copy, so the keys also carry a
	 * generation that this method moves first: the old entries are never
	 * asked for again, and the DELETE is cleanup.
	 *
	 * Drops the per-request memo too: without that, a change-then-render
	 * path inside ONE request (a booking save, AutoCancel's sweep, a
	 * blocked-date toggle — each of which calls this) would invalidate the
	 * transient and then serve the pre-change map straight back out of
	 * static memory.
	 */
	public static function invalidate(): void {
		global $wpdb;

		self::$memo = array();

		\MHMRentiva\Admin\Booking\Helpers\Cache::bump_generation( self::GENERATION_SCOPE );

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				'_transient_mhmrentiva_vehicle_stats_%'
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				'_transient_timeout_mhmrentiva_vehicle_stats_%'
			)
		);
	}

	/**
	 * The current generation of every `mhmrentiva_vehicle_stats_*` key (the
	 * occupancy maps and the vehicle list's stat cards).
	 */
	public static function generation(): string {
		return \MHMRentiva\Admin\Booking\Helpers\Cache::generation( self::GENERATION_SCOPE );
	}

	/**
	 * Test API — clears the static per-request memo so a test observes
	 * fresh state regardless of run order.
	 */
	public static function reset_memo(): void {
		self::$memo = array();
	}
}
