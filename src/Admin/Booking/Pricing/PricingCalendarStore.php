<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The only reader and writer of the pricing calendar option (spec §2, §8.2).
 *
 * Reads go straight to the database (no object cache, no alloptions): a
 * reader stalled on a persistent object cache must not republish an old
 * value. The decoded result is kept for the rest of the request, per blog,
 * so a quote, its validation and the cache fingerprint share one read.
 *
 * Writes are a single statement each: a byte-exact compare-and-swap UPDATE
 * on the old raw value, or a plain INSERT when the option does not exist.
 * There is no lock and nothing to roll back.
 */
final class PricingCalendarStore {

	public const OPTION = 'mhmrentiva_pricing_periods';
	public const FLAG   = 'mhmrentiva_pricing_calendar_migrated';

	/** MySQL ER_DUP_ENTRY. */
	private const DUPLICATE_KEY = 1062;

	/**
	 * Blog id => the last successful read.
	 *
	 * @var array<int, array{exists: bool, raw: ?string, data: ?array<string, mixed>}>
	 */
	private static array $cache = array();

	/**
	 * Bumped by every forget() (and so by every write): a copy derived from a
	 * read stays valid only while this number is unchanged.
	 */
	private static int $generation = 0;

	/**
	 * The calendar as stored: absent, or a raw value with its decoded shape.
	 *
	 * Value ranges are not checked here (the stored value is applied raw).
	 *
	 * @return array{exists: bool, raw: ?string, data: ?array<string, mixed>}
	 * @throws PricingUnavailable 'read' on a database error, 'corrupt' when the
	 *                            row exists but is not the calendar shape.
	 */
	public static function read(): array
	{
		$blog_id = get_current_blog_id();
		if (isset(self::$cache[ $blog_id ])) {
			return self::$cache[ $blog_id ];
		}

		$row = self::read_for_edit();
		if ($row['corrupt']) {
			throw new PricingUnavailable('corrupt');
		}

		self::$cache[ $blog_id ] = array(
			'exists' => $row['exists'],
			'raw'    => $row['raw'],
			'data'   => $row['data'],
		);
		return self::$cache[ $blog_id ];
	}

	/**
	 * The calendar for the screen that edits it, read from the database every
	 * time. Unlike read() it hands out a corrupt row, with its raw value and
	 * no data, so a save can replace it; never price from this.
	 *
	 * @return array{exists: bool, raw: ?string, data: ?array<string, mixed>, corrupt: bool}
	 * @throws PricingUnavailable 'read' on a database error.
	 */
	public static function read_for_edit(): array
	{
		$raw  = self::read_raw(self::OPTION);
		$data = null === $raw ? null : maybe_unserialize($raw);
		$data = self::is_calendar($data) ? $data : null;

		return array(
			'exists'  => null !== $raw,
			'raw'     => $raw,
			'data'    => $data,
			'corrupt' => null !== $raw && null === $data,
		);
	}

	/**
	 * The raw value of an option row, or null when there is no such row.
	 *
	 * @throws PricingUnavailable 'read' on a database error.
	 */
	public static function read_raw(string $option): ?string
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The price path must read the stored row, never a cached copy (spec §2); read() keeps its result per request.
		$found = $wpdb->query(
			$wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option)
		);
		// query(), not get_row(): get_row() answers null both for no row and for
		// a failed query, and a lost connection leaves last_error empty.
		if (false === $found || '' !== (string) $wpdb->last_error) {
			throw new PricingUnavailable('read');
		}

		$row = $wpdb->last_result[0] ?? null;
		return null === $row ? null : (string) $row->option_value;
	}

	/**
	 * Drop the current blog's request copy.
	 */
	public static function forget(): void
	{
		unset(self::$cache[ get_current_blog_id() ]);
		++self::$generation;
	}

	/**
	 * The forget() count of this request. PricingCalendar keys its resolved
	 * copy on it, so a write or forget never leaves a stale calendar behind.
	 */
	public static function generation(): int
	{
		return self::$generation;
	}

	/**
	 * The revision a client sends back: 'none' for an absent option, else
	 * the md5 of the raw stored value.
	 */
	public static function revision(?string $raw): string
	{
		return null === $raw ? 'none' : md5($raw);
	}

	/**
	 * Replace the stored value only if it is still byte for byte $old_raw.
	 *
	 * The caller handles $new_raw === $old_raw itself (MySQL reports 0 rows
	 * for an unchanged value, which would read as a conflict).
	 *
	 * @return string 'ok' | 'conflict' | 'error'
	 */
	public static function compare_and_swap(string $old_raw, string $new_raw): string
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A compare-and-swap must be one statement; update_option() reads first and compares under the column collation. Caches are cleared below.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = BINARY %s",
				$new_raw,
				self::OPTION,
				$old_raw
			)
		);

		if (false === $result) {
			return 'error';
		}
		if (0 === (int) $result) {
			return 'conflict';
		}

		self::after_write();
		return 'ok';
	}

	/**
	 * Create the option; never overwrite one that exists.
	 *
	 * Only a duplicate-key error (1062, read from the mysqli link) means
	 * another request created it. When the number cannot be read the failure
	 * is an error: error text is never matched.
	 *
	 * @return string 'ok' | 'exists' | 'error'
	 */
	public static function insert(string $new_raw): string
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() uses ON DUPLICATE KEY UPDATE (overwrites) and INSERT IGNORE swallows conversion errors; a plain INSERT is the only create-if-absent. Caches are cleared below.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::OPTION,
				$new_raw
			)
		);

		if (false === $result) {
			// Same as mysqli_errno( $wpdb->dbh ); the property form is the one
			// BookingMetaReader already uses.
			$errno = $wpdb->dbh instanceof \mysqli ? (int) $wpdb->dbh->errno : 0;
			return self::DUPLICATE_KEY === $errno ? 'exists' : 'error';
		}

		self::after_write();
		return 'ok';
	}

	/**
	 * Clear every copy a later read could otherwise trust.
	 *
	 * The row is written by now, so a failing object cache must not turn the
	 * answer into an error: this class never reads through that cache.
	 */
	private static function after_write(): void
	{
		self::forget();
		try {
			self::drop_cached_option(self::OPTION);
		} catch (\Throwable $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The exception stops here; without this line its cause would be lost.
			error_log('MHM Rentiva: pricing calendar written, but its cached option could not be cleared: ' . get_class($e) . ': ' . $e->getMessage());
		}
	}

	/**
	 * Make the next get_option() of $option read the database.
	 *
	 * The shared lists are read with $force, as core does: a copy loaded
	 * earlier would undo what another request wrote since.
	 */
	public static function drop_cached_option(string $option): void
	{
		wp_cache_delete($option, 'options');

		$alloptions = wp_cache_get('alloptions', 'options', true);
		if (is_array($alloptions) && array_key_exists($option, $alloptions)) {
			unset($alloptions[ $option ]);
			wp_cache_set('alloptions', $alloptions, 'options');
		}

		$notoptions = wp_cache_get('notoptions', 'options', true);
		if (is_array($notoptions) && isset($notoptions[ $option ])) {
			unset($notoptions[ $option ]);
			wp_cache_set('notoptions', $notoptions, 'options');
		}
	}

	/**
	 * The spec §2 shape, without value ranges.
	 *
	 * @param mixed $data
	 * @phpstan-assert-if-true array<string, mixed> $data
	 */
	private static function is_calendar($data): bool
	{
		if (! is_array($data)) {
			return false;
		}
		if (! isset($data['version']) || ! is_int($data['version'])) {
			return false;
		}
		if (! isset($data['enabled']) || ! is_bool($data['enabled'])) {
			return false;
		}
		if (! isset($data['base_multiplier']) || ! is_numeric($data['base_multiplier'])) {
			return false;
		}
		if (! isset($data['weekdays']) || ! is_array($data['weekdays'])) {
			return false;
		}
		for ($day = 1; $day <= 7; $day++) {
			if (! isset($data['weekdays'][ (string) $day ]) || ! is_numeric($data['weekdays'][ (string) $day ])) {
				return false;
			}
		}
		if (! isset($data['periods']) || ! is_array($data['periods']) || ! array_is_list($data['periods'])) {
			return false;
		}
		foreach ($data['periods'] as $period) {
			if (! self::is_period($period)) {
				return false;
			}
		}
		return isset($data['extensions']) && is_array($data['extensions']);
	}

	/**
	 * @param mixed $period
	 */
	private static function is_period($period): bool
	{
		if (! is_array($period)) {
			return false;
		}
		foreach (array( 'id', 'kind', 'start', 'end' ) as $key) {
			if (! isset($period[ $key ]) || ! is_string($period[ $key ])) {
				return false;
			}
		}
		if (! in_array($period['kind'], array( 'range', 'special' ), true)) {
			return false;
		}
		return isset($period['multiplier']) && is_numeric($period['multiplier']);
	}
}
