<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

use MHMRentiva\Admin\Core\Utilities\DatabaseMigrator;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * Turns the 6.6.2 pricing settings into a pricing calendar (spec §6).
 *
 * The builder, build_from_legacy(), is pure: it reads the legacy settings and returns the
 * spec §2 calendar that prices every day as 6.6.2 did. The migration writes
 * it, and until then the resolver uses it in memory (the adapter, spec §6.7);
 * both get the same deterministic period ids. The price cache fingerprint
 * changes once when the migration lands (it covers the stored calendar and
 * the flag), which only costs a cache miss: the prices are the same.
 *
 * Nothing here translates: the migration runs before `init`. Built-in season
 * names are stored in English with a `preset`, and the calendar translates
 * the preset when it displays it.
 *
 * run() is the write (spec §6.4): DatabaseMigrator's 4.11.0 body calls it
 * unconditionally, and admin_init retries it (maybe_run_from_hook()) until
 * the done flag exists (plan D12). A failure never blocks the DB stamp and
 * never changes a price: until the flag lands the resolver keeps building
 * the same calendar in memory.
 */
final class PricingCalendarMigration {

	/**
	 * The switch the migration carried over, 'enabled' or 'disabled'. Written
	 * only when this migration created the calendar from prices an earlier
	 * version had stored; the pricing calendar page and the vehicle settings
	 * read it for the message that those prices were moved.
	 */
	public const WELCOME_OPTION = 'mhmrentiva_pricing_welcome';

	/**
	 * '1' when the migration ran with a PHP default timezone other than UTC
	 * (spec §6.8): the old engine read month boundaries shifted, the calendar
	 * does not. 'shown' once PricingCalendarNotices displayed it.
	 */
	public const TZ_NOTICE = 'mhmrentiva_pricing_tz_notice';

	/** The DB stamp whose body has run this migration once (D12). */
	private const BODY_VERSION = '4.11.0';

	/**
	 * Blog ids run() already attempted in this request.
	 *
	 * @var array<int, true>
	 */
	private static array $attempted = array();

	/**
	 * Migrate once: write the calendar, verify it, then write the flag.
	 *
	 * The destination is read first. A calendar already stored (saved before
	 * the flag, or written by an earlier run whose flag write was lost) is
	 * never overwritten: the flag is written if it is a readable calendar. A
	 * flag without an option is left alone (the resolver's explicit default,
	 * spec §6.7).
	 *
	 * Never throws (\Throwable included: it runs inside the migrator body and
	 * on admin_init, plan D12/D14): every failed attempt returns false and
	 * writes one error log entry with its reason (a repeat within 15 minutes
	 * writes none), and the retry lane tries again on a later admin page load.
	 *
	 * @return bool True when the flag is set (now or before).
	 */
	public static function run(): bool
	{
		$detail = array();
		try {
			$outcome = self::attempt();
		} catch (\Throwable $e) {
			$outcome = $e instanceof PricingUnavailable ? 'read_' . $e->getMessage() : 'exception';
			$detail  = array(
				'exception' => get_class($e),
				'message'   => $e->getMessage(),
			);
		}

		if (true === $outcome) {
			return true;
		}

		self::log_failure($outcome, $detail);
		return false;
	}

	/**
	 * One attempt: true, or the reason it stopped.
	 *
	 * @return true|string
	 * @throws PricingUnavailable From the store reads ('read' | 'corrupt').
	 */
	private static function attempt()
	{
		if (self::is_done()) {
			return true;
		}
		self::$attempted[ get_current_blog_id() ] = true;

		$stored = PricingCalendarStore::read();
		if ($stored['exists']) {
			return self::finish(false);
		}

		$source = self::check_source();
		if (true !== $source) {
			return $source;
		}

		$built  = self::build_from_legacy();
		$result = PricingCalendarStore::insert(serialize($built)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The store compares raw bytes; this is the exact form get_option() would decode.

		if ('error' === $result) {
			return 'insert_error';
		}

		// 'exists': another request created it between the read and the insert.
		PricingCalendarStore::forget();
		$stored = PricingCalendarStore::read();
		if (! $stored['exists']) {
			// Never a flag without a calendar behind it (that would be the
			// explicit default, not the prices of 6.6.2).
			return 'read_back_missing';
		}
		if ('ok' === $result && $stored['data'] !== $built) {
			return 'read_back_mismatch';
		}

		return self::finish('ok' === $result ? $built : false);
	}

	/**
	 * Make sure build_from_legacy() will see the stored settings.
	 *
	 * When its query fails, get_option() answers "absent", and the defaults
	 * would then be stored for good. So the row is read directly first, and
	 * get_option() must return the same data. No row, or one that is not an
	 * array, means the defaults, as in 6.6.2.
	 *
	 * @return true|string True, or 'source_read_error' | 'source_mismatch'.
	 */
	private static function check_source()
	{
		$option = SettingsCore::OPTION_NAME;
		PricingCalendarStore::drop_cached_option($option);
		try {
			$raw = PricingCalendarStore::read_raw($option);
		} catch (PricingUnavailable $e) {
			return 'source_read_error';
		}

		$stored = null === $raw ? null : maybe_unserialize($raw);
		if (! is_array($stored)) {
			return true;
		}

		$current    = get_option($option, array());
		$notoptions = wp_cache_get('notoptions', 'options');
		// A failed read is cached as "no such option".
		$failed = is_array($notoptions) && isset($notoptions[ $option ]);
		// A filter changes the value on purpose, so it is not compared.
		$filtered = has_filter('pre_option') || has_filter('pre_option_' . $option) || has_filter('option_' . $option);

		// Compared serialized: equal objects are not identical.
		if ($failed || ( ! $filtered && maybe_serialize($stored) !== maybe_serialize($current) )) {
			PricingCalendarStore::drop_cached_option($option);
			return 'source_mismatch';
		}

		return true;
	}

	/**
	 * One error entry per failure and throttle window: a broken row fails on
	 * every admin page load. The throttle key covers the reason and, for an
	 * exception, its class and message, so another cause is logged at once.
	 *
	 * The logger answers 0 when it stored nothing; the entry then goes to
	 * error_log. Neither it nor the throttle may turn a failure into a throw
	 * (they read options, which may be what failed).
	 *
	 * @param array<string, string> $detail
	 */
	private static function log_failure(string $reason, array $detail): void
	{
		$context = array( 'reason' => $reason ) + $detail;
		try {
			if (! PricingUnavailable::claim_log_slot('migration_' . md5(implode('|', $context)))) {
				return;
			}
			if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
				$log_id = \MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
					'Pricing calendar migration did not finish; it will retry on the next admin page load',
					$context,
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
				if ($log_id > 0) {
					return;
				}
			}
		} catch (\Throwable $e) {
			$context['logger'] = get_class($e);
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last resort when the plugin logger is unavailable or failed.
		error_log('MHM Rentiva: pricing calendar migration did not finish: ' . wp_json_encode($context));
	}

	/**
	 * Whether the 4.11.0 body has run here. Before that the legacy settings
	 * may still sit under their pre-6.0.0 names, where run() would not see
	 * them and store the defaults for good; the body runs it in order.
	 */
	public static function body_has_run(): bool
	{
		return version_compare( (string) get_option('mhmrentiva_db_version', ''), self::BODY_VERSION, '>=');
	}

	/**
	 * The retry: at most one run() per request and blog, and only once the
	 * 4.11.0 body has run (body_has_run()).
	 */
	public static function maybe_run(): void
	{
		if (isset(self::$attempted[ get_current_blog_id() ]) || self::is_done()) {
			return;
		}
		if (! self::body_has_run()) {
			return;
		}
		self::run();
	}

	/**
	 * The admin_init adapter (Plugin.php): an admin page load, cron or WP-CLI;
	 * never admin-ajax.php or admin-post.php, which an anonymous visitor can
	 * reach (same gate as DatabaseMigrator::run_migrations_from_hook()).
	 */
	public static function maybe_run_from_hook(): void
	{
		if (! DatabaseMigrator::context_allows(is_admin(), wp_doing_ajax(), wp_doing_cron(), defined('WP_CLI') && WP_CLI, 'admin-post.php' === ( $GLOBALS['pagenow'] ?? '' ))) {
			return;
		}
		self::maybe_run();
	}

	/**
	 * Forget which blogs were attempted.
	 *
	 * @internal For tests, which run many "requests" in one PHP process.
	 */
	public static function reset_request_state(): void
	{
		self::$attempted = array();
	}

	/**
	 * The verified-target tail: flag, then the one-shot messages.
	 *
	 * @param array<string, mixed>|false $migrated The calendar this run wrote, false when it adopted an existing one.
	 * @return true|string True, or 'flag_write_failed'.
	 */
	private static function finish($migrated)
	{
		update_option(PricingCalendarStore::FLAG, '1', false);
		// The resolver keys its copy on the store generation: rebuild from the option.
		PricingCalendarStore::forget();
		if (! self::is_done()) {
			return 'flag_write_failed';
		}

		if ('UTC' !== date_default_timezone_get() && false === get_option(self::TZ_NOTICE)) {
			update_option(self::TZ_NOTICE, '1', false);
		}
		if (is_array($migrated) && self::had_stored_prices()) {
			update_option(self::WELCOME_OPTION, true === $migrated['enabled'] ? 'enabled' : 'disabled', false);
		}

		return true;
	}

	/**
	 * Whether an earlier version had stored prices, as opposed to a new
	 * installation, which is migrated too.
	 *
	 * Every save of the vehicle settings stored `vehicle_pricing`. The other
	 * three count only when they differ from the default they were seeded with
	 * on activation; they are read as build_from_legacy() reads them.
	 */
	private static function had_stored_prices(): bool
	{
		return SettingsCore::has('vehicle_pricing')
			|| 1.0 !== (float) SettingsCore::get('mhmrentiva_vehicle_base_price', 1.0)
			|| 1.2 !== (float) SettingsCore::get('mhmrentiva_vehicle_weekend_multiplier', 1.2)
			|| '1' === (string) SettingsCore::get('mhmrentiva_vehicle_seasonal_pricing', '0');
	}

	/**
	 * Whether this blog's migration has finished.
	 */
	public static function is_done(): bool
	{
		return '1' === (string) get_option(PricingCalendarStore::FLAG, '');
	}

	/** Built-in season keys => their untranslated English names. */
	private const PRESETS = array(
		'spring' => 'Spring',
		'summer' => 'Summer',
		'autumn' => 'Autumn',
		'winter' => 'Winter',
	);

	/**
	 * Last `MM-DD` of each month. February ends on 02-29: as a range end it
	 * means "end of February" in every year (spec §2).
	 */
	private const MONTH_END = array(
		1  => '01-31',
		2  => '02-29',
		3  => '03-31',
		4  => '04-30',
		5  => '05-31',
		6  => '06-30',
		7  => '07-31',
		8  => '08-31',
		9  => '09-30',
		10 => '10-31',
		11 => '11-30',
		12 => '12-31',
	);

	/**
	 * The calendar the legacy settings describe (spec §6.1–6.3, §6.5).
	 *
	 * Season and weekday values are carried raw; only the casts the old engine
	 * applied on read are applied here. The base is brought into the calendar's
	 * range, see base_multiplier().
	 *
	 * @return array{version: int, enabled: bool, base_multiplier: float, weekdays: array<int, float>, periods: list<array<string, mixed>>, extensions: array<string, mixed>}
	 */
	public static function build_from_legacy(): array
	{
		$weekend = (float) SettingsCore::get('mhmrentiva_vehicle_weekend_multiplier', 1.2);
		$weekend = $weekend > 1.0 ? $weekend : 1.0;

		return array(
			'version'         => 1,
			'enabled'         => '1' === (string) SettingsCore::get('mhmrentiva_vehicle_seasonal_pricing', '0'),
			'base_multiplier' => self::base_multiplier(),
			'weekdays'        => array(
				'1' => 1.0,
				'2' => 1.0,
				'3' => 1.0,
				'4' => 1.0,
				'5' => 1.0,
				'6' => $weekend,
				'7' => $weekend,
			),
			'periods'         => self::periods(),
			'extensions'      => array(),
		);
	}

	/**
	 * The base multiplier within the 0.1–100 the calendar page accepts.
	 *
	 * The settings screen never stored another value, but code could. It is
	 * written once, so a value the page can neither show rightly nor accept
	 * back must not enter the calendar. Zero, less and no number become 1, the
	 * factor the engine used for them.
	 */
	private static function base_multiplier(): float
	{
		$base = (float) SettingsCore::get('mhmrentiva_vehicle_base_price', 1.0);
		return $base > 0 ? min(100.0, max(0.1, $base)) : 1.0;
	}

	/**
	 * One `range` row per run of circularly consecutive months won by the same
	 * season key (grouped by key, never by multiplier), ordered by start month.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function periods(): array
	{
		$winners = array();
		for ($month = 1; $month <= 12; $month++) {
			$winners[ $month ] = VehiclePricingSettings::legacy_season_for_month($month);
		}
		$keys = array_map(static fn($season) => null === $season ? null : $season['key'], $winners);

		// A month where a run begins: its key differs from the month before (12 precedes 1).
		$first = null;
		for ($month = 1; $month <= 12; $month++) {
			if ($keys[ $month ] !== $keys[ 1 === $month ? 12 : $month - 1 ]) {
				$first = $month;
				break;
			}
		}

		if (null === $first) {
			// Every month has the same winner: no season at all, or one season all year.
			return null === $winners[1] ? array() : array( self::row($winners[1], 1, '01-01', '12-31') );
		}

		$runs = array();
		for ($i = 0; $i < 12; $i++) {
			$month = ( ( $first - 1 + $i ) % 12 ) + 1;
			$last  = count($runs) - 1;
			if ($last >= 0 && $runs[ $last ]['key'] === $keys[ $month ]) {
				$runs[ $last ]['end'] = $month;
			} else {
				$runs[] = array(
					'key'   => $keys[ $month ],
					'start' => $month,
					'end'   => $month,
				);
			}
		}

		usort($runs, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);

		$rows  = array();
		$parts = array();
		foreach ($runs as $run) {
			$season = $winners[ $run['start'] ];
			if (null === $season) {
				continue;
			}
			$part                    = ( $parts[ $season['key'] ] ?? 0 ) + 1;
			$parts[ $season['key'] ] = $part;

			$rows[] = self::row($season, $part, sprintf('%02d-01', $run['start']), self::MONTH_END[ $run['end'] ]);
		}

		return $rows;
	}

	/**
	 * @param array{key: string, name: ?string, multiplier: mixed} $season
	 * @return array<string, mixed>
	 */
	private static function row(array $season, int $part, string $start, string $end): array
	{
		$key    = $season['key'];
		$preset = isset(self::PRESETS[ $key ]) ? $key : null;

		$row = array(
			'id'   => 'p_' . substr(md5($key . '|' . $part), 0, 8),
			'kind' => 'range',
			'name' => $season['name'] ?? ( null !== $preset ? self::PRESETS[ $preset ] : $key ),
		);
		if (null !== $preset) {
			$row['preset'] = $preset;
		}
		$row['part']       = $part;
		$row['start']      = $start;
		$row['end']        = $end;
		$row['multiplier'] = is_numeric($season['multiplier']) ? (float) $season['multiplier'] : 1.0;

		return $row;
	}
}
