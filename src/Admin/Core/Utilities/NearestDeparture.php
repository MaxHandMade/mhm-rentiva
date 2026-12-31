<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core\Utilities;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Orders vehicles by their nearest upcoming departure.
 *
 * The occupancy calendar lists the vehicles that matter first: the one whose
 * next pickup is soonest sits on top, the ones with nothing coming up sink to
 * the bottom. "Next pickup" is the earliest start instant at or after a
 * reference moment among the vehicle's open bookings (pending and confirmed;
 * a transfer is a booking too) and the uses add-ons report through
 * `mhmrentiva_vehicle_holds`. Bookings saved under the older meta keys
 * (`_mhmrentiva_booking_vehicle_id`, `_mhmrentiva_booking_status`,
 * `_mhmrentiva_booking_pickup_date`) are read the same way the occupancy map
 * reads them, a missing status counting as pending. The start instant is the stored
 * `_mhmrentiva_start_ts`, else the local pickup date and time read in the
 * site's zone -- the same reading the availability rule uses -- so a booking
 * saved before the instant was stored still sorts correctly.
 *
 * The whole set is ordered in one query so a caller can order BEFORE it
 * paginates or caps: the vehicle with the nearest departure leads page one
 * even when its title would put it on page three.
 *
 * @since 6.5.1
 */
final class NearestDeparture {

	/**
	 * Booking statuses that count as an upcoming departure.
	 */
	private const OPEN_STATUSES = array( 'pending', 'confirmed' );

	/**
	 * Every vehicle in the id list with its nearest open pickup at or after
	 * the reference, in one statement. The statement is three parts around the
	 * two `%d` id lists that prepare() receives (see order()).
	 */
	private const SQL_HEAD = "SELECT v.ID AS vehicle_id, v.post_title AS title, nd.next_ts
	FROM %i v
	LEFT JOIN (
		SELECT vehicle_id, MIN(start_ts) AS next_ts
		FROM (
			SELECT CAST(COALESCE(NULLIF(pm_vid.meta_value, ''), pm_vid_old.meta_value) AS UNSIGNED) AS vehicle_id,
				COALESCE(
					CAST(NULLIF(pm_ts.meta_value, '') AS UNSIGNED),
					TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', CONVERT_TZ(CONCAT(COALESCE(NULLIF(pm_date.meta_value, ''), pm_date_old.meta_value), ' ', COALESCE(NULLIF(pm_time.meta_value, ''), %s)), %s, '+00:00'))
				) AS start_ts
			FROM %i p
			LEFT JOIN %i pm_vid ON p.ID = pm_vid.post_id AND pm_vid.meta_key = %s
			LEFT JOIN %i pm_vid_old ON p.ID = pm_vid_old.post_id AND pm_vid_old.meta_key = %s
			LEFT JOIN %i pm_status ON p.ID = pm_status.post_id AND pm_status.meta_key = %s
			LEFT JOIN %i pm_status_old ON p.ID = pm_status_old.post_id AND pm_status_old.meta_key = %s
			LEFT JOIN %i pm_date ON p.ID = pm_date.post_id AND pm_date.meta_key = %s
			LEFT JOIN %i pm_date_old ON p.ID = pm_date_old.post_id AND pm_date_old.meta_key = %s
			LEFT JOIN %i pm_time ON p.ID = pm_time.post_id AND pm_time.meta_key IN (%s, %s)
			LEFT JOIN %i pm_ts ON p.ID = pm_ts.post_id AND pm_ts.meta_key = %s
			LEFT JOIN %i pm_deadline ON p.ID = pm_deadline.post_id AND pm_deadline.meta_key = %s
			WHERE p.post_type = %s
			AND p.post_status IN ('publish', 'private')
			AND COALESCE(NULLIF(pm_status.meta_value, ''), NULLIF(pm_status_old.meta_value, ''), 'pending') IN (%s, %s)
			AND (COALESCE(NULLIF(pm_status.meta_value, ''), NULLIF(pm_status_old.meta_value, ''), 'pending') != 'pending' OR pm_deadline.meta_value IS NULL OR pm_deadline.meta_value = '' OR pm_deadline.meta_value > %s)
			AND CAST(COALESCE(NULLIF(pm_vid.meta_value, ''), pm_vid_old.meta_value) AS UNSIGNED) IN (";

	private const SQL_MID = ')
		) bookings
		WHERE start_ts >= %d
		GROUP BY vehicle_id
	) nd ON nd.vehicle_id = v.ID
	WHERE v.ID IN (';

	private const SQL_TAIL = ')';

	/**
	 * The moment "upcoming" is measured from.
	 *
	 * Now, when the displayed month is the current or a past one (what is
	 * still ahead of us); the first moment of the month when it is a future
	 * one (what leaves first once that month starts).
	 */
	public static function reference_for_month( int $month, int $year, ?int $now = null ): int
	{
		$now         = $now ?? time();
		$month_start = SiteTime::instant( sprintf('%04d-%02d-01', $year, $month), '00:00' );
		$this_month  = SiteTime::month_start($now);

		if (null !== $month_start && sprintf('%04d-%02d-01', $year, $month) > $this_month) {
			return $month_start;
		}

		return $now;
	}

	/**
	 * Vehicle ids ordered by nearest departure from $reference.
	 *
	 * Vehicles with nothing starting at or after the reference follow the rest.
	 * Ties, and that trailing group, are ordered by title (natural,
	 * case-insensitive), then id.
	 *
	 * @param array<int, int|string> $vehicle_ids Candidate vehicles.
	 * @return list<int>
	 */
	public static function order( array $vehicle_ids, int $reference ): array
	{
		global $wpdb;

		$ids = array_values(array_unique(array_filter(array_map('intval', $vehicle_ids))));
		if (array() === $ids) {
			return array();
		}

		$offset  = SiteTime::offset_string();
		$pickup  = (string) apply_filters('mhmrentiva_default_pickup_time', '10:00');
		$pickup  = 1 === preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $pickup) ? $pickup : '10:00';
		$holders = implode(',', array_fill(0, count($ids), '%d'));

		$args = array_merge(
			array(
				$wpdb->posts,
				$pickup,
				$offset,
				$wpdb->posts,
				$wpdb->postmeta,
				'_mhmrentiva_vehicle_id',
				$wpdb->postmeta,
				'_mhmrentiva_booking_vehicle_id',
				$wpdb->postmeta,
				'_mhmrentiva_status',
				$wpdb->postmeta,
				'_mhmrentiva_booking_status',
				$wpdb->postmeta,
				'_mhmrentiva_pickup_date',
				$wpdb->postmeta,
				'_mhmrentiva_booking_pickup_date',
				$wpdb->postmeta,
				'_mhmrentiva_pickup_time',
				'_mhmrentiva_start_time',
				$wpdb->postmeta,
				'_mhmrentiva_start_ts',
				$wpdb->postmeta,
				'_mhmrentiva_payment_deadline',
				'mhmrentiva_booking',
			),
			self::OPEN_STATUSES,
			array( current_time('mysql', true) ),
			$ids,
			array( $reference ),
			$ids
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL is a private constant whose placeholders are bound in order above (the sniff cannot read a constant); the id list is one %d per id; every value goes through prepare(). Read once per calendar render and not cached: a booking change must show at once.
		$rows = $wpdb->get_results($wpdb->prepare(self::SQL_HEAD . $holders . self::SQL_MID . $holders . self::SQL_TAIL, $args));

		// An unreadable answer leaves the order the bookings give.
		$holds   = BookingConflicts::vehicle_holds($ids, $reference, $reference + 100 * YEAR_IN_SECONDS) ?? array();
		$entries = array();
		foreach ( (array) $rows as $row) {
			$starts = array_filter(array_column($holds[ (int) $row->vehicle_id ] ?? array(), 'start'), static fn(int $start): bool => $start >= $reference);
			if (null !== $row->next_ts) {
				$starts[] = (int) $row->next_ts;
			}
			$entries[] = array(
				'id'    => (int) $row->vehicle_id,
				'title' => (string) $row->title,
				'next'  => array() === $starts ? null : min($starts),
			);
		}

		usort(
			$entries,
			static function ( array $a, array $b ): int {
				if ($a['next'] !== $b['next']) {
					if (null === $a['next']) {
						return 1;
					}
					if (null === $b['next']) {
						return -1;
					}
					return $a['next'] <=> $b['next'];
				}

				$by_title = strnatcasecmp($a['title'], $b['title']);

				return 0 !== $by_title ? $by_title : $a['id'] <=> $b['id'];
			}
		);

		return array_column($entries, 'id');
	}
}
