<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Helpers;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Availability is a live read of booking rows; a cached answer is exactly what the conflict check must not use.

/**
 * The one rule for "is this vehicle taken for [start, end)?".
 *
 * A vehicle is booked for a window when any of these is true
 *
 * 1. a booking overlaps it: status pending_payment, pending, confirmed or
 *    in_progress -- or completed and not yet returned --, a pending payment
 *    whose deadline has passed not counting, and the booking's interval
 *    widened by the buffer on both sides meeting the window;
 * 2. an add-on reports the vehicle in use for something that is not a booking
 *    of that vehicle (`mhmrentiva_vehicle_holds`), widened by the same buffer; or
 * 3. one of the window's local days is a blocked day of the vehicle. The
 *    window's days are local_date(start) ... local_date(end - 1); a blocked
 *    day closes local 00:00-24:00 and takes no buffer.
 *
 * Search, the booking paths and the locked count all read the booking half
 * from the SQL below, so they cannot drift apart again: the WHERE clause is
 * written once, in the constants, and every query is built from it.
 *
 * The operator's own paths (manual booking, booking edit) count bookings and holds only
 * (bookings_overlap(), count_booking_overlaps_locked()): an operator may book
 * a closed day and is warned instead of refused.
 *
 * @since 6.4.0
 */
final class BookingConflicts {

	private const BLOCKED_META = '_mhmrentiva_blocked_dates';

	private const DAY_PATTERN = '/^\d{4}-\d{2}-\d{2}$/';

	/**
	 * The booking rows alone. Binds: posts.
	 */
	private const POSTS_SQL = 'FROM %i p';

	/**
	 * The vehicle a booking takes. Binds: postmeta.
	 */
	private const VEHICLE_SQL = " INNER JOIN %i pm_vid ON p.ID = pm_vid.post_id AND pm_vid.meta_key = '_mhmrentiva_vehicle_id'";

	/**
	 * The metas the rule reads. Tables are %i placeholders: postmeta eight times.
	 *
	 * Dates are LEFT joins: a row with stored instants needs no date strings,
	 * and a row with neither yields NULL bounds, which match nothing.
	 */
	private const METAS_SQL = "
		INNER JOIN %i pm_status ON p.ID = pm_status.post_id AND pm_status.meta_key = '_mhmrentiva_status'
		LEFT JOIN %i pm_date_s ON p.ID = pm_date_s.post_id AND pm_date_s.meta_key = '_mhmrentiva_pickup_date'
		LEFT JOIN %i pm_date_e ON p.ID = pm_date_e.post_id AND pm_date_e.meta_key = '_mhmrentiva_dropoff_date'
		LEFT JOIN %i pm_time_s ON p.ID = pm_time_s.post_id AND pm_time_s.meta_key IN ('_mhmrentiva_pickup_time', '_mhmrentiva_start_time')
		LEFT JOIN %i pm_time_e ON p.ID = pm_time_e.post_id AND pm_time_e.meta_key IN ('_mhmrentiva_dropoff_time', '_mhmrentiva_end_time')
		LEFT JOIN %i pm_ts_s ON p.ID = pm_ts_s.post_id AND pm_ts_s.meta_key = '_mhmrentiva_start_ts'
		LEFT JOIN %i pm_ts_e ON p.ID = pm_ts_e.post_id AND pm_ts_e.meta_key = '_mhmrentiva_end_ts'
		LEFT JOIN %i pm_deadline ON p.ID = pm_deadline.post_id AND pm_deadline.meta_key = '_mhmrentiva_payment_deadline'";

	/**
	 * Booking rows with their vehicle and the metas the rule reads.
	 */
	private const FROM_SQL = self::POSTS_SQL . self::VEHICLE_SQL . self::METAS_SQL;

	/**
	 * A booking's start instant: the stored timestamp, else its local date and
	 * time read in the site's zone. An empty time falls back to the default
	 * pickup time. Binds: default time, site offset.
	 *
	 * The offset goes into CONVERT_TZ() rather than the session: UNIX_TIMESTAMP
	 * of a datetime would read it in whatever zone the connection is in. A
	 * fixed offset ignores DST for those old rows, as it always did.
	 */
	private const START_EXPR = "COALESCE(CAST(NULLIF(pm_ts_s.meta_value, '') AS UNSIGNED), TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', CONVERT_TZ(CONCAT(pm_date_s.meta_value, ' ', COALESCE(NULLIF(pm_time_s.meta_value, ''), %s)), %s, '+00:00')))";

	/**
	 * A booking's end instant, as START_EXPR. Binds: default time, site offset.
	 */
	private const END_EXPR = "COALESCE(CAST(NULLIF(pm_ts_e.meta_value, '') AS UNSIGNED), TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', CONVERT_TZ(CONCAT(pm_date_e.meta_value, ' ', COALESCE(NULLIF(pm_time_e.meta_value, ''), %s)), %s, '+00:00')))";

	/**
	 * Statuses that hold the vehicle. A completed booking whose end is still
	 * ahead (cron misfire, early manual completion) keeps holding it until the
	 * real return. Binds: END_EXPR's two, then "now".
	 */
	private const STATUS_SQL = "(pm_status.meta_value IN ('pending_payment', 'pending', 'confirmed', 'in_progress') OR (pm_status.meta_value = 'completed' AND " . self::END_EXPR . ' > %d))';

	/**
	 * A pending payment past its deadline holds nothing. Binds: GMT now.
	 */
	private const PAYMENT_SQL = "(pm_status.meta_value NOT IN ('pending_payment', 'pending') OR pm_deadline.meta_value IS NULL OR pm_deadline.meta_value = '' OR pm_deadline.meta_value > %s)";

	/**
	 * The booking widened by the buffer meets the window:
	 * start - buffer < window end AND window start < end + buffer.
	 * Binds: START_EXPR's two, window end + buffer, END_EXPR's two, window start - buffer.
	 */
	private const OVERLAP_SQL = '(' . self::START_EXPR . ' < %d AND ' . self::END_EXPR . ' > %d)';

	/**
	 * The booking holds what it booked, whatever the window. Binds: STATUS_SQL's, then PAYMENT_SQL's.
	 */
	private const HOLDS_SQL = "p.post_type = 'mhmrentiva_booking' AND p.post_status = 'publish' AND " . self::STATUS_SQL . ' AND ' . self::PAYMENT_SQL;

	/**
	 * The whole booking rule. Placeholders in rule_args() order.
	 */
	private const RULE_SQL = self::HOLDS_SQL . ' AND ' . self::OVERLAP_SQL;

	/**
	 * The vehicle's blocked days, as the site's local `Y-m-d` dates.
	 *
	 * Read defensively: the meta is a JSON string, but an array (a direct
	 * update_post_meta() with one) is taken as it is, broken JSON reads as
	 * nothing blocked, and every item must look like a date.
	 *
	 * @return list<string>
	 */
	public static function blocked_days(int $vehicle_id): array
	{
		return self::filtered_days(get_post_meta($vehicle_id, self::BLOCKED_META, true), $vehicle_id);
	}

	/**
	 * The vehicle's blocked days as stored: the same defensive read as
	 * blocked_days(), without the filter.
	 *
	 * This is the list the blocked-day writers read, change and write back.
	 * The filter's answer is what availability reads; storing it would make
	 * a filter-added day permanent and lose a filter-dropped one on the next
	 * unrelated write.
	 *
	 * @return list<string>
	 */
	public static function stored_days(int $vehicle_id): array
	{
		return self::clean_days(get_post_meta($vehicle_id, self::BLOCKED_META, true));
	}

	/**
	 * The local days a window touches: local_date(start) ... local_date(end - 1).
	 *
	 * @return list<string>
	 */
	public static function window_days(int $start, int $end): array
	{
		if ($end <= $start) {
			return array();
		}

		// Noon, so a 23- or 25-hour DST day still steps one calendar day.
		$last = SiteTime::local_date($end - 1);
		$day  = ( new \DateTimeImmutable('@' . $start) )->setTimezone(wp_timezone())->setTime(12, 0);
		$days = array();

		for ($date = $day->format('Y-m-d'); $date <= $last; $date = $day->format('Y-m-d')) {
			$days[] = $date;
			$day    = $day->modify('+1 day');
		}

		return $days;
	}

	/**
	 * The vehicle's blocked days inside the window.
	 *
	 * @return list<string>
	 */
	public static function blocked_days_in(int $vehicle_id, int $start, int $end): array
	{
		return self::days_in_window(self::blocked_days($vehicle_id), $start, $end);
	}

	public static function hits_blocked_day(int $vehicle_id, int $start, int $end): bool
	{
		return array() !== self::blocked_days_in($vehicle_id, $start, $end);
	}

	/**
	 * Vehicles with a blocked day in the window.
	 *
	 * The candidates' meta is primed in one query and the days are filtered
	 * in PHP, so the answer is the same function the booking paths use.
	 * Every candidate goes through the filter, meta or not: a filter may add
	 * days.
	 *
	 * @param list<int>|null $among Candidate vehicles; null is every vehicle, an empty list none.
	 * @return list<int>
	 */
	public static function blocked_vehicle_ids(int $start, int $end, ?array $among = null): array
	{
		if ($end <= $start) {
			return array();
		}

		$ids = null === $among ? self::all_vehicle_ids() : array_values(array_unique(array_filter(array_map('intval', $among))));
		if (array() === $ids) {
			return array();
		}

		// One query primes every candidate's meta: the blocked-day list below
		// and any meta a filter reads (the add-on's penalty records) come
		// from the cache instead of one query per candidate.
		update_meta_cache('post', $ids);

		$hits = array();
		foreach ($ids as $vehicle_id) {
			if (array() !== self::days_in_window(self::blocked_days($vehicle_id), $start, $end)) {
				$hits[] = $vehicle_id;
			}
		}

		return $hits;
	}

	/**
	 * Uses of the vehicles that are not bookings of theirs and meet [from, to)
	 * once widened by the buffer: what add-ons answer through the
	 * `mhmrentiva_vehicle_holds` filter, checked and put in order.
	 *
	 * Null means the answer could not be read: no list, or a row that is not a
	 * hold. Under the lock that refuses the sale; a list or a calendar shows
	 * what it knows, as it does when its own query fails.
	 *
	 * @since 6.10.0
	 *
	 * @param list<int>|null $vehicle_ids Vehicles asked about; null is every vehicle.
	 * @param bool           $locked      Asked by the locked count.
	 * @return array<int, list<array{start: int, end: int, label: string, key: string}>>|null Vehicle id => holds, by start.
	 */
	public static function vehicle_holds(?array $vehicle_ids, int $from, int $to, bool $locked = false): ?array
	{
		if (null !== $vehicle_ids) {
			$vehicle_ids = array_values(array_unique(array_filter(array_map('intval', $vehicle_ids))));
		}
		if ($to <= $from || array() === $vehicle_ids) {
			return array();
		}

		$buffer = self::buffer_seconds();
		$from  -= $buffer;
		$to    += $buffer;

		/**
		 * Filters the times vehicles are in use for something that is not a
		 * booking of theirs, such as a scheduled service an add-on runs.
		 *
		 * Search, the calendars, the booking paths and the count before a sale
		 * all ask here, so a vehicle reported once is taken everywhere. Add
		 * your own rows to the list and return it. Report a use with its own
		 * start and end; the free time kept around bookings is added here.
		 *
		 * If the uses cannot be read, return null: a sale is then refused
		 * instead of risking the same vehicle twice. When a use changes, call
		 * OccupancyMapService::invalidate() and Cache::invalidateVehicle().
		 *
		 * @since 6.10.0
		 *
		 * @param array<int, list<array{start: int, end: int, label?: string, key?: string}>>|null $holds Vehicle ID => uses.
		 *                                    `start` and `end` are Unix timestamps, `label` names the use for the
		 *                                    site's managers, `key` identifies it ("my-addon:12"), so that
		 *                                    moving a use does not make it collide with itself.
		 * @param int[]|null $vehicle_ids     Vehicles asked about; null is every vehicle.
		 * @param int        $from            Report uses that end after this Unix timestamp...
		 * @param int        $to              ...and start before this one.
		 * @param bool       $locked          True for the count that decides a sale: read your own rows FOR UPDATE.
		 *                                    The cart asks the same way ahead of the sale, outside a
		 *                                    transaction, so do not rely on a lock already being held.
		 */
		return self::read_holds(apply_filters('mhmrentiva_vehicle_holds', array(), $vehicle_ids, $from, $to, $locked), $vehicle_ids, $from, $to);
	}

	/**
	 * What add-ons answered, as vehicle_holds() returns it.
	 *
	 * @param mixed          $answer
	 * @param list<int>|null $vehicle_ids
	 * @return array<int, list<array{start: int, end: int, label: string, key: string}>>|null
	 */
	private static function read_holds($answer, ?array $vehicle_ids, int $from, int $to): ?array
	{
		if (! is_array($answer)) {
			return null;
		}

		$holds = array();
		foreach ($answer as $vehicle_id => $rows) {
			if (! is_int($vehicle_id) || $vehicle_id <= 0 || ! is_array($rows)) {
				return null;
			}
			foreach ($rows as $row) {
				$start = is_array($row) ? self::instant_of($row['start'] ?? null) : null;
				$end   = is_array($row) ? self::instant_of($row['end'] ?? null) : null;
				if (null === $start || null === $end || $end <= $start) {
					return null;
				}
				if ($start < $to && $end > $from && ( null === $vehicle_ids || in_array($vehicle_id, $vehicle_ids, true) )) {
					$holds[ $vehicle_id ][] = array(
						'start' => $start,
						'end'   => $end,
						'label' => is_scalar($row['label'] ?? null) ? (string) $row['label'] : '',
						'key'   => is_scalar($row['key'] ?? null) ? (string) $row['key'] : '',
					);
				}
			}
		}

		foreach ($holds as $vehicle_id => $rows) {
			usort($rows, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
			$holds[ $vehicle_id ] = $rows;
		}

		return $holds;
	}

	/**
	 * A Unix timestamp from a filter's answer, or null when it is not one.
	 *
	 * @param mixed $value
	 */
	private static function instant_of($value): ?int
	{
		return ( is_int($value) || ( is_string($value) && ctype_digit($value) ) ) && (int) $value > 0 ? (int) $value : null;
	}

	/**
	 * The vehicle's uses that are not bookings and have not ended yet.
	 *
	 * @since 6.10.0
	 *
	 * @return list<array{start: int, end: int, label: string, key: string}> By start.
	 */
	public static function upcoming_holds(int $vehicle_id): array
	{
		if ($vehicle_id <= 0) {
			return array();
		}
		$now   = time();
		$holds = self::vehicle_holds(array( $vehicle_id ), $now, $now + 100 * YEAR_IN_SECONDS);

		// vehicle_holds() reaches back by the buffer; "not ended" does not.
		return array_values(array_filter($holds[ $vehicle_id ] ?? array(), static fn(array $hold): bool => $hold['end'] > $now));
	}

	/**
	 * Which of these bookings still hold what they booked: the status and the
	 * lapsed-payment half of the rule, asked without a vehicle and without a
	 * window. For a booking whose place is not a vehicle of its own.
	 *
	 * @since 6.10.0
	 *
	 * @param int[] $ids Booking IDs.
	 * @return list<int>|null Those that hold, ascending; null when the query did not run.
	 */
	public static function holding_ids(array $ids): ?array
	{
		global $wpdb;

		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
		if (array() === $ids) {
			return array();
		}

		$args = array_merge(array( $wpdb->posts ), array_fill(0, 8, $wpdb->postmeta), self::holds_args(), $ids);

		// Run with query() for the reason count_booking_overlaps_locked() gives: a query that never ran must not read as "none".
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- POSTS_SQL, METAS_SQL and HOLDS_SQL are private class constants of this file whose placeholders are bound in order above (the sniff cannot read a constant); every value goes through prepare(); the IN list is one %d per id.
		$ran = $wpdb->query($wpdb->prepare('SELECT DISTINCT p.ID ' . self::POSTS_SQL . self::METAS_SQL . ' WHERE ' . self::HOLDS_SQL . ' AND p.ID IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') ORDER BY p.ID ASC', $args));
		if (! is_int($ran)) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no SQL is passed; this reads the result of the prepared query above.
		$found = array_values(array_map('intval', $wpdb->get_col()));

		return count($found) === $ran ? $found : null;
	}

	/**
	 * Does a booking or a hold overlap the window? No blocked days, no lock, no cache.
	 *
	 * @param int $exclude A booking to leave out (the one being edited); 0 none.
	 */
	public static function bookings_overlap(int $vehicle_id, int $start, int $end, int $exclude = 0): bool
	{
		return true === self::overlap_known($vehicle_id, $start, $end, $exclude);
	}

	/**
	 * As bookings_overlap(), but null when no booking overlaps and the holds could not be read.
	 *
	 * @since 6.10.0
	 */
	public static function overlap_known(int $vehicle_id, int $start, int $end, int $exclude = 0): ?bool
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FROM_SQL and RULE_SQL are private class constants of this file whose placeholders rule_args() binds in order (the sniff cannot read a constant); every value goes through prepare().
		$found = $wpdb->get_var($wpdb->prepare('SELECT p.ID ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL . ' AND p.ID <> %d AND pm_vid.meta_value = %d LIMIT 1', array_merge(self::rule_args($start, $end), array( $exclude, $vehicle_id ))));

		if (null !== $found) {
			return true;
		}
		$holds = self::vehicle_holds(array( $vehicle_id ), $start, $end);

		return null === $holds ? null : array() !== $holds;
	}

	/**
	 * Bookings that hold the vehicle from now on: the booking rule asked of
	 * every window from this moment forward. A booking already returned, a
	 * cancelled one, or a pending payment past its deadline is not among them.
	 *
	 * @return list<int> Booking IDs, oldest first.
	 */
	public static function upcoming_booking_ids(int $vehicle_id): array
	{
		global $wpdb;

		if ($vehicle_id <= 0) {
			return array();
		}

		// OVERLAP_SQL widens the window start by the buffer; adding it back
		// keeps "from now on" meaning bookings whose return is still ahead.
		$from = time() + self::buffer_seconds();
		$to   = $from + 100 * YEAR_IN_SECONDS;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FROM_SQL and RULE_SQL are private class constants of this file whose placeholders rule_args() binds in order (the sniff cannot read a constant); every value goes through prepare().
		$ids = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT p.ID ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL . ' AND pm_vid.meta_value = %d ORDER BY p.ID ASC', array_merge(self::rule_args($from, $to), array( $vehicle_id ))));

		return array_values(array_map('intval', (array) $ids));
	}

	/**
	 * The locked count of bookings and holds overlapping the window, or null
	 * when either could not be read. No blocked days.
	 *
	 * Holds a lock only inside a transaction the caller opened
	 * (Locker::withLock()); under autocommit the row lock ends with the
	 * statement.
	 *
	 * A query that never ran is not visible in $wpdb->last_error: a `query`
	 * filter returning an empty string makes wpdb::query() return false before
	 * it flushes or records anything, and get_var() would then read the
	 * previous query's leftover result. So the COUNT is run with query(), its
	 * row count is checked, and the value is read only after a success.
	 *
	 * @param int|int[] $exclude      A booking to leave out (the one being edited), or several; 0 or none leaves out nothing.
	 * @param string    $exclude_hold The key of a hold to leave out (the one being moved); '' none.
	 */
	public static function count_booking_overlaps_locked(int $vehicle_id, int $start, int $end, int|array $exclude = 0, string $exclude_hold = ''): ?int
	{
		global $wpdb;

		// prefix-rename:ignore-start
		// Both the pre- and post-6.0.0 spellings, for the reason Locker::withLock()
		// spells out: a '_mhmrentiva_%' pattern locks nothing on an un-migrated site.
		$locked = $wpdb->query(
			$wpdb->prepare(
				"SELECT meta_id FROM {$wpdb->postmeta}
             WHERE post_id = %d AND meta_key LIKE %s
             FOR UPDATE",
				$vehicle_id,
				$wpdb->esc_like('_mhm') . '%'
			)
		);
		// prefix-rename:ignore-end

		// No lock (a deadlock, a timeout): a count taken now would decide a sale nobody serialised.
		if (false === $locked) {
			return null;
		}

		$exclude = array_values(array_map('intval', (array) $exclude));
		$others  = str_repeat(' AND p.ID <> %d', count($exclude));
		$args    = array_merge(self::rule_args($start, $end), $exclude, array( $vehicle_id ));

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FROM_SQL and RULE_SQL are private class constants of this file whose placeholders rule_args() binds in order (the sniff cannot read a constant), $others repeats one condition; every value goes through prepare().
		$ran = $wpdb->query($wpdb->prepare('SELECT COUNT(*) ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL . $others . ' AND pm_vid.meta_value = %d', $args));
		// An ungrouped COUNT(*) yields exactly one row, zero matches included. Any
		// other row count (false, or 0 after something reran a query on this
		// connection mid-flight) means the result in hand is not this COUNT's.
		if (1 !== $ran) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no SQL is passed; this reads the result of the prepared COUNT above.
		$count = $wpdb->get_var();
		if (null === $count) {
			return null;
		}

		$holds = self::vehicle_holds(array( $vehicle_id ), $start, $end, true);

		if (null === $holds) {
			return null;
		}
		$holds = array_filter($holds[ $vehicle_id ] ?? array(), static fn(array $hold): bool => '' === $exclude_hold || $hold['key'] !== $exclude_hold);

		return (int) $count + count($holds);
	}

	/**
	 * Booking, hold or blocked day. Writes no cache.
	 */
	public static function is_booked(int $vehicle_id, int $start, int $end, int $exclude = 0): bool
	{
		return self::bookings_overlap($vehicle_id, $start, $end, $exclude) || self::hits_blocked_day($vehicle_id, $start, $end);
	}

	/**
	 * Vehicles booked for the window: a booking or a hold overlaps it, or it
	 * reaches a blocked day. For the search, computed once before its query so totals
	 * and pages count only what is listed.
	 *
	 * @param list<int>|null $among Candidate vehicles; null is every vehicle, an empty list none.
	 * @return list<int>
	 */
	public static function booked_vehicle_ids(int $start, int $end, ?array $among = null): array
	{
		global $wpdb;

		if ($end <= $start) {
			return array();
		}

		if (null === $among) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FROM_SQL and RULE_SQL are private class constants of this file whose placeholders rule_args() binds in order (the sniff cannot read a constant); every value goes through prepare().
			$booked = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT pm_vid.meta_value ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL, self::rule_args($start, $end)));
		} else {
			$ids = array_values(array_unique(array_filter(array_map('intval', $among))));
			if (array() === $ids) {
				return array();
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FROM_SQL and RULE_SQL are private class constants of this file whose placeholders rule_args() binds in order (the sniff cannot read a constant); every value goes through prepare(); the IN list is one %d per id.
			$booked = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT pm_vid.meta_value ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL . ' AND pm_vid.meta_value IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge(self::rule_args($start, $end), $ids)));
		}

		$held = array_keys(self::vehicle_holds($among, $start, $end) ?? array());
		$all  = array_merge(array_map('intval', (array) $booked), $held, self::blocked_vehicle_ids($start, $end, $among));
		$all  = array_values(array_unique(array_filter($all)));
		sort($all);

		return $all;
	}

	/**
	 * Holding bookings and holds of the vehicles that meet [from, to), as instants.
	 *
	 * The same rule as every other reader -- status, lapsed payment, buffer --
	 * in one query, so a caller scanning many windows (NextFreeWindow) asks
	 * the database once instead of once per window. The intervals are the
	 * bookings' and holds' own; the caller widens them by buffer_seconds().
	 *
	 * @param list<int> $vehicle_ids
	 * @return array<int, list<array{0: int, 1: int}>> Vehicle id => [start, end] pairs, by start.
	 */
	public static function booking_intervals(array $vehicle_ids, int $from, int $to): array
	{
		global $wpdb;

		$ids = array_values(array_unique(array_filter(array_map('intval', $vehicle_ids))));
		if (array() === $ids || $to <= $from) {
			return array();
		}

		$offset  = SiteTime::offset_string();
		$pickup  = self::time_or_default( (string) apply_filters('mhmrentiva_default_pickup_time', '10:00'));
		$dropoff = self::time_or_default( (string) apply_filters('mhmrentiva_default_dropoff_time', '10:00'));
		$args    = array_merge(array( $pickup, $offset, $dropoff, $offset ), self::rule_args($from, $to), $ids);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- START_EXPR, END_EXPR, FROM_SQL and RULE_SQL are private class constants of this file whose placeholders are bound in order above (the sniff cannot read a constant); every value goes through prepare(); the IN list is one %d per id.
		$rows = $wpdb->get_results($wpdb->prepare('SELECT DISTINCT p.ID AS booking_id, pm_vid.meta_value AS vehicle_id, ' . self::START_EXPR . ' AS start_ts, ' . self::END_EXPR . ' AS end_ts ' . self::FROM_SQL . ' WHERE ' . self::RULE_SQL . ' AND pm_vid.meta_value IN (' . implode(',', array_fill(0, count($ids), '%d')) . ') ORDER BY start_ts', $args), ARRAY_A);

		$intervals = array();
		foreach ( (array) $rows as $row) {
			$start = (int) $row['start_ts'];
			$end   = (int) $row['end_ts'];
			if ($end > $start) {
				$intervals[ (int) $row['vehicle_id'] ][] = array( $start, $end );
			}
		}

		foreach (self::vehicle_holds($ids, $from, $to) ?? array() as $vehicle_id => $holds) {
			foreach ($holds as $hold) {
				$intervals[ $vehicle_id ][] = array( $hold['start'], $hold['end'] );
			}
			usort($intervals[ $vehicle_id ], static fn(array $a, array $b): int => $a[0] <=> $b[0]);
		}

		return $intervals;
	}

	/**
	 * The days a calendar paints as taken, `Y-m-d`, sorted, unique, inside
	 * [$from, $to] (both inclusive, site-local dates).
	 *
	 * The one calendar rule: the holding bookings of booking_intervals() --
	 * which select with the buffer, so a booking the search would drop is
	 * never missing here -- plus the vehicle's blocked days
	 * (blocked_days_in(), the `mhmrentiva_vehicle_blocked_days` filter
	 * included). A booking paints local_date(start) ... local_date(end), the
	 * return day too, a midnight return included. The buffer picks the
	 * bookings; it does not add days, a day grid has no hour to put it on.
	 *
	 * @return list<string>
	 */
	public static function calendar_days(int $vehicle_id, string $from, string $to): array
	{
		$start = SiteTime::instant($from);
		$last  = SiteTime::instant($to);
		if (null === $start || null === $last || $to < $from) {
			return array();
		}

		// The window ends at the next local midnight; noon, so a DST day steps once.
		$after = ( new \DateTimeImmutable('@' . $last) )->setTimezone(wp_timezone())->setTime(12, 0)->modify('+1 day')->format('Y-m-d');
		$end   = SiteTime::instant($after);
		if (null === $end || $vehicle_id <= 0) {
			return array();
		}

		$days = array_fill_keys(self::blocked_days_in($vehicle_id, $start, $end), true);

		// The window opens one second early: booking_intervals() wants an end strictly
		// after the window start, and a booking returning at exactly the first
		// midnight (no buffer) must still paint its return day.
		foreach (self::booking_intervals(array( $vehicle_id ), $start - 1, $end)[ $vehicle_id ] ?? array() as $interval) {
			// Only the requested window is walked: a long booking that began
			// months before $from does not cost a loop per day it has held.
			$begin = SiteTime::local_date($interval[0]);
			$stop  = min(SiteTime::local_date($interval[1]), $to);
			$day   = ( new \DateTimeImmutable('@' . $interval[0]) )->setTimezone(wp_timezone())->setTime(12, 0);
			if ($begin < $from) {
				$day = ( new \DateTimeImmutable('@' . $start) )->setTimezone(wp_timezone())->setTime(12, 0);
			}
			for ($date = $day->format('Y-m-d'); $date <= $stop; $date = $day->format('Y-m-d')) {
				$days[ $date ] = true;
				$day           = $day->modify('+1 day');
			}
		}

		$days = array_keys($days);
		sort($days);

		return $days;
	}

	/**
	 * Per day, WHEN the vehicle is taken, inside [$from, $to] (inclusive,
	 * site-local dates): `booked` (the whole day, or two pieces of it),
	 * `closed` (blocked by hand; outranks a booking), or `partial` with
	 * `until` (free until then, the next hold starts) or `from` (free from
	 * then, a hold has ended). Free days are absent.
	 *
	 * Same inputs as calendar_days() -- booking_intervals() and the blocked
	 * days -- and the conflict rule's hold: the booking widened by the
	 * buffer on both sides (start - buffer < window end, end + buffer >
	 * window start). Times are local `H:i` on the half-hour grid the quote
	 * accepts (VehicleDetailsView::window()): `from` rounds up, `until`
	 * rounds down, so the calendar never offers a slot the server refuses.
	 * A hold that leaves free time on both sides of one day marks it
	 * booked: a day grid has no room for two times (2026-11-11). Such a day
	 * also carries `free_until` / `free_from` (same rounding) for the booking
	 * form, which may return before the hold or pick up after it (6.6.2);
	 * a second hold on that day drops them.
	 *
	 * @return array<string, array{state: string, from?: string, until?: string, free_until?: string, free_from?: string}>
	 */
	public static function calendar_day_states(int $vehicle_id, string $from, string $to): array
	{
		$start = SiteTime::instant($from);
		$last  = SiteTime::instant($to);
		if (null === $start || null === $last || $to < $from || $vehicle_id <= 0) {
			return array();
		}
		$after = ( new \DateTimeImmutable('@' . $last) )->setTimezone(wp_timezone())->setTime(12, 0)->modify('+1 day')->format('Y-m-d');
		$end   = SiteTime::instant($after);
		if (null === $end) {
			return array();
		}

		$buffer = self::buffer_seconds();
		$states = array();
		foreach (self::booking_intervals(array( $vehicle_id ), $start - 1, $end)[ $vehicle_id ] ?? array() as $interval) {
			self::paint_hold($states, $interval[0] - $buffer, $interval[1] + $buffer, $from, $to);
		}
		foreach (self::blocked_days_in($vehicle_id, $start, $end) as $day) {
			if ($day >= $from && $day <= $to) {
				$states[ $day ] = array( 'state' => 'closed' );
			}
		}
		ksort($states);

		return $states;
	}

	/**
	 * Paint one hold [$hold_start, $hold_end) onto the day states.
	 *
	 * @param array<string, array{state: string, from?: string, until?: string, free_until?: string, free_from?: string}> $states
	 */
	private static function paint_hold(array &$states, int $hold_start, int $hold_end, string $from, string $to): void
	{
		if ($hold_end <= $hold_start) {
			return;
		}
		$tz  = wp_timezone();
		$day = ( new \DateTimeImmutable('@' . $hold_start) )->setTimezone($tz)->setTime(12, 0);
		if (SiteTime::local_date($hold_start) < $from) {
			$day = ( new \DateTimeImmutable($from . ' 12:00:00', $tz) );
		}
		$stop = min(SiteTime::local_date($hold_end), $to);

		for ($date = $day->format('Y-m-d'); $date <= $stop; $date = $day->format('Y-m-d')) {
			$day       = $day->modify('+1 day');
			$day_start = (int) SiteTime::instant($date);
			$day_end   = (int) SiteTime::instant($day->format('Y-m-d'));
			$busy_from = max($hold_start, $day_start);
			$busy_to   = min($hold_end, $day_end);
			if ($busy_to <= $busy_from) {
				continue;
			}

			$state      = array( 'state' => 'booked' );
			$free_early = $busy_from > $day_start;
			$free_late  = $busy_to < $day_end;
			if ($free_early && ! $free_late) {
				$until = self::grid_minutes($busy_from, false);
				if ($until > 0) {
					$state = array(
						'state' => 'partial',
						'until' => self::hhmm($until),
					);
				}
			} elseif ($free_late && ! $free_early) {
				$from_min = self::grid_minutes($busy_to, true);
				if ($from_min < 1440) {
					$state = array(
						'state' => 'partial',
						'from'  => self::hhmm($from_min),
					);
				}
			} elseif ($free_early && $free_late) {
				// One short hold inside the day stays `booked` for the calendars
				// (they read state/from/until only), with its free edges under
				// their own keys for the booking form: a return up to
				// free_until and a pickup from free_from that day do not collide.
				$until    = self::grid_minutes($busy_from, false);
				$from_min = self::grid_minutes($busy_to, true);
				if ($until > 0) {
					$state['free_until'] = self::hhmm($until);
				}
				if ($from_min < 1440) {
					$state['free_from'] = self::hhmm($from_min);
				}
			}

			$states[ $date ] = isset($states[ $date ]) ? array( 'state' => 'booked' ) : $state;
		}
	}

	/**
	 * Local minutes since midnight of $ts on the half-hour grid.
	 */
	private static function grid_minutes(int $ts, bool $round_up): int
	{
		$local   = ( new \DateTimeImmutable('@' . $ts) )->setTimezone(wp_timezone());
		$minutes = (int) $local->format('G') * 60 + (int) $local->format('i');
		if ($round_up) {
			$minutes += (int) $local->format('s') > 0 ? 1 : 0;

			return (int) ( ceil($minutes / 30) * 30 );
		}

		return (int) ( floor($minutes / 30) * 30 );
	}

	private static function hhmm(int $minutes): string
	{
		return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
	}

	/**
	 * The gap kept free on both sides of a booking, in seconds.
	 */
	public static function buffer_seconds(): int
	{
		return max(0, (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_booking_buffer_time', '60')) * MINUTE_IN_SECONDS;
	}

	/**
	 * Values for FROM_SQL + RULE_SQL, in placeholder order.
	 *
	 * @return list<int|string>
	 */
	private static function rule_args(int $start, int $end): array
	{
		global $wpdb;

		$buffer  = self::buffer_seconds();
		$offset  = SiteTime::offset_string();
		$pickup  = self::time_or_default( (string) apply_filters('mhmrentiva_default_pickup_time', '10:00'));
		$dropoff = self::time_or_default( (string) apply_filters('mhmrentiva_default_dropoff_time', '10:00'));

		return array_merge(
			// FROM_SQL.
			array( $wpdb->posts ),
			array_fill(0, 9, $wpdb->postmeta),
			// HOLDS_SQL.
			self::holds_args(),
			// OVERLAP_SQL.
			array(
				$pickup,
				$offset,
				$end + $buffer,
				$dropoff,
				$offset,
				$start - $buffer,
			)
		);
	}

	/**
	 * Values for HOLDS_SQL, in placeholder order.
	 *
	 * @return list<int|string>
	 */
	private static function holds_args(): array
	{
		return array(
			// STATUS_SQL.
			self::time_or_default( (string) apply_filters('mhmrentiva_default_dropoff_time', '10:00')),
			SiteTime::offset_string(),
			time(),
			// PAYMENT_SQL.
			current_time('mysql', true),
		);
	}

	private static function time_or_default(string $time): string
	{
		return 1 === preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time) ? $time : '10:00';
	}

	/**
	 * Clean a stored value into dates, pass it through the filter, clean the answer.
	 *
	 * @param mixed $raw The stored meta value.
	 * @return list<string>
	 */
	private static function filtered_days($raw, int $vehicle_id): array
	{
		$days = self::clean_days($raw);

		/**
		 * Filters a vehicle's blocked days before any availability check reads them.
		 *
		 * Search, the booking form, the checkout, REST and the operator's
		 * screens all read the list through this filter. A filter may remove
		 * days (the add-on drops expired penalty days) or add them.
		 *
		 * @since 6.4.0
		 *
		 * @param string[] $days       Blocked days, `Y-m-d` in the site's timezone.
		 * @param int      $vehicle_id Vehicle post ID.
		 */
		return self::clean_days(apply_filters('mhmrentiva_vehicle_blocked_days', $days, $vehicle_id));
	}

	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private static function clean_days($raw): array
	{
		if (is_string($raw)) {
			$raw = '' === $raw ? array() : json_decode($raw, true);
		}
		if (! is_array($raw)) {
			return array();
		}

		$days = array();
		foreach ($raw as $day) {
			if (is_string($day) && 1 === preg_match(self::DAY_PATTERN, $day)) {
				$days[] = $day;
			}
		}

		$days = array_values(array_unique($days));
		sort($days);

		return $days;
	}

	/**
	 * @param list<string> $days
	 * @return list<string>
	 */
	private static function days_in_window(array $days, int $start, int $end): array
	{
		if (array() === $days || $end <= $start) {
			return array();
		}

		// `Y-m-d` strings order as the dates do.
		$first = SiteTime::local_date($start);
		$last  = SiteTime::local_date($end - 1);

		return array_values(array_filter($days, static fn(string $day): bool => $day >= $first && $day <= $last));
	}

	/**
	 * @return list<int>
	 */
	private static function all_vehicle_ids(): array
	{
		$ids = get_posts(
			array(
				'post_type'      => 'mhmrentiva_vehicle',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return array_values(array_map('intval', $ids));
	}
}
