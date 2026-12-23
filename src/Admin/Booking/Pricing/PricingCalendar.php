<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The one day-rule resolver of the pricing calendar (spec §3).
 *
 * Which calendar is in force (current()): the stored option, else (not
 * migrated yet) the legacy settings built in memory, else (migrated but the
 * option is gone) an explicit neutral default. rule_for_date() then gives the
 * rule of one day: special period, else yearly range, else neutral; the
 * `mhmrentiva_pricing_rule_for_date` filter always runs and a changed result
 * is validated.
 *
 * The calendar is resolved and its periods indexed once per request and blog;
 * the copy is keyed on PricingCalendarStore::generation(), so a store write or
 * forget() is followed here too. Read errors (PricingUnavailable) are never
 * caught: pricing stops instead of falling back (plan D14).
 */
final class PricingCalendar {

	public const RULE_HOOK = 'mhmrentiva_pricing_rule_for_date';

	/**
	 * '1' when the flag exists but the option does not; 'shown' once
	 * PricingCalendarNotices displayed it. Raised only while absent, so a
	 * later rebuild does not bring a shown notice back.
	 */
	public const MISSING_NOTICE = 'mhmrentiva_pricing_calendar_missing_notice';

	/** A leap year, so the MM-DD index has all 366 keys including 02-29. */
	private const INDEX_YEAR = 2000;

	/**
	 * Blog id => resolved calendar and its period index.
	 *
	 * @var array<int, array{generation: int, flag: bool, calendar: array<string, mixed>, enabled: bool, specials: list<array<string, mixed>>, ranges: array<string, array<string, mixed>>}>
	 */
	private static array $resolved = array();

	/**
	 * Blog id => the calendar with_calendar() put in force, resolved, and the
	 * daily price that stands in for vehicle 0.
	 *
	 * @var array<int, array{daily_price: float, generation: int, flag: bool, calendar: array<string, mixed>, enabled: bool, specials: list<array<string, mixed>>, ranges: array<string, array<string, mixed>>}>
	 */
	private static array $override = array();

	/** One error_log per request for a broken hook result. */
	private static bool $hook_error_logged = false;

	/** How many times index() ran in this request (test surface). */
	private static int $index_builds = 0;

	/**
	 * The calendar in force.
	 *
	 * @return array<string, mixed>
	 * @throws PricingUnavailable When the option cannot be read or is corrupt.
	 */
	public static function current(): array
	{
		return self::resolved()['calendar'];
	}

	/**
	 * Run $fn with $calendar in force for the current blog instead of the
	 * stored one, which comes back whatever $fn does. Nothing is written.
	 *
	 * @template T
	 * @param array<string, mixed> $calendar
	 * @param callable(): T        $fn
	 * @param float                $daily_price What rules for vehicle 0 (no vehicle in
	 *                                          particular) take as its daily price: a fixed
	 *                                          rule needs one above 0.
	 * @return T
	 */
	public static function with_calendar(array $calendar, callable $fn, float $daily_price = 0.0)
	{
		$before  = self::$override;
		$blog_id = get_current_blog_id();

		self::$override[ $blog_id ] = array_merge(
			array(
				'daily_price' => $daily_price,
				'generation'  => 0,
				'flag'        => true,
				'calendar'    => $calendar,
			),
			self::index($calendar)
		);
		try {
			return $fn();
		} finally {
			self::$override = $before;
		}
	}

	/**
	 * Whether with_calendar() is in force for the current blog: a price made
	 * now may be a draft's and must not be kept for customers.
	 */
	public static function is_overridden(): bool
	{
		return isset(self::$override[ get_current_blog_id() ]);
	}

	/**
	 * The calendar of a migrated site whose option is missing: switch off,
	 * every multiplier 1.0, no period.
	 *
	 * @return array{version: int, enabled: bool, base_multiplier: float, weekdays: array<int, float>, periods: list<array<string, mixed>>, extensions: array<string, mixed>}
	 */
	public static function explicit_default(): array
	{
		return array(
			'version'         => 1,
			'enabled'         => false,
			'base_multiplier' => 1.0,
			'weekdays'        => array(
				'1' => 1.0,
				'2' => 1.0,
				'3' => 1.0,
				'4' => 1.0,
				'5' => 1.0,
				'6' => 1.0,
				'7' => 1.0,
			),
			'periods'         => array(),
			'extensions'      => array(),
		);
	}

	/**
	 * The rule of one day (spec §3).
	 *
	 * @param string               $date    Local `Y-m-d` (SiteTime::days_from()).
	 * @param array<string, mixed> $context Open array: start_ts, days, vehicle_id, booking_id, booked_ts, purpose.
	 * @return array{kind: string, value: float, period_id: ?string, source: string, weekday: bool}
	 * @throws PricingUnavailable When the calendar cannot be read (not caught here, D14).
	 */
	public static function rule_for_date(int $vehicle_id, string $date, array $context): array
	{
		$state = self::resolved();
		$rule  = self::calendar_rule($state, $date);

		/**
		 * Filters the pricing rule of one rental day.
		 *
		 * A changed result must keep the five keys and the period_id, use kind
		 * `multiplier` (0.01–100) or `fixed` (≥ 0.01, weekday false, vehicle
		 * daily price > 0); otherwise the calendar's own rule is used.
		 *
		 * @param array  $rule       {kind, value, period_id, source, weekday}.
		 * @param int    $vehicle_id Vehicle post id.
		 * @param string $date       Local `Y-m-d`.
		 * @param array  $context    start_ts, days, vehicle_id, booking_id, booked_ts, purpose.
		 */
		$filtered = apply_filters('mhmrentiva_pricing_rule_for_date', $rule, $vehicle_id, $date, $context);

		if ($filtered === $rule) {
			return $rule;
		}

		$valid = self::validated_hook_rule($filtered, $rule, $vehicle_id);
		if (null === $valid) {
			self::log_broken_hook_result($vehicle_id, $date, $filtered);
			return $rule;
		}

		return $valid;
	}

	/**
	 * The raw multiplier of an ISO weekday (1 = Monday); 1.0 when unset.
	 *
	 * @param array<string, mixed> $calendar
	 */
	public static function weekday_multiplier(array $calendar, int $iso): float
	{
		$weekdays = isset($calendar['weekdays']) && is_array($calendar['weekdays']) ? $calendar['weekdays'] : array();
		$value    = $weekdays[ $iso ] ?? null;
		return is_numeric($value) ? (float) $value : 1.0;
	}

	/**
	 * Forget the resolved calendar and the per-request log flag.
	 *
	 * @internal For tests, which run many "requests" in one PHP process.
	 */
	public static function reset_request_state(): void
	{
		self::$resolved          = array();
		self::$override          = array();
		self::$hook_error_logged = false;
		self::$index_builds      = 0;
	}

	/**
	 * How many times the period index was built since the last reset.
	 *
	 * @internal For tests: proves the index is built once per resolution.
	 */
	public static function index_builds(): int
	{
		return self::$index_builds;
	}

	/**
	 * The current blog's resolved calendar and index, rebuilt when the store
	 * forgot its copy or the migration flag changed.
	 *
	 * @return array{generation: int, flag: bool, calendar: array<string, mixed>, enabled: bool, specials: list<array<string, mixed>>, ranges: array<string, array<string, mixed>>}
	 * @throws PricingUnavailable
	 */
	private static function resolved(): array
	{
		$blog_id = get_current_blog_id();
		if (isset(self::$override[ $blog_id ])) {
			return self::$override[ $blog_id ];
		}

		$generation = PricingCalendarStore::generation();
		$flag       = PricingCalendarMigration::is_done();

		$cached = self::$resolved[ $blog_id ] ?? null;
		if (null !== $cached && $cached['generation'] === $generation && $cached['flag'] === $flag) {
			return $cached;
		}

		$stored = PricingCalendarStore::read();
		if ($stored['exists'] && is_array($stored['data'])) {
			$calendar = $stored['data'];
		} elseif (! $flag) {
			$calendar = PricingCalendarMigration::build_from_legacy();
		} else {
			$calendar = self::explicit_default();
			if (false === get_option(self::MISSING_NOTICE)) {
				update_option(self::MISSING_NOTICE, '1', false);
			}
		}

		$state = array_merge(
			array(
				// The generation seen before the read: a forget() during the build
				// makes the next call rebuild rather than trust this copy.
				'generation' => $generation,
				'flag'       => $flag,
				'calendar'   => $calendar,
			),
			self::index($calendar)
		);

		self::$resolved[ $blog_id ] = $state;
		return $state;
	}

	/**
	 * Specials sorted by start; ranges as an MM-DD => period map (366 keys).
	 * The first listed period wins a day another one also covers.
	 *
	 * @param array<string, mixed> $calendar
	 * @return array{enabled: bool, specials: list<array<string, mixed>>, ranges: array<string, array<string, mixed>>}
	 */
	private static function index(array $calendar): array
	{
		++self::$index_builds;
		$enabled = true === ( $calendar['enabled'] ?? false );
		$periods = isset($calendar['periods']) && is_array($calendar['periods']) ? $calendar['periods'] : array();

		$specials     = array();
		$range_bounds = array();
		foreach ($periods as $period) {
			if (! is_array($period) || ! isset($period['kind'], $period['start'], $period['end'], $period['id'])) {
				continue;
			}
			if ('special' === $period['kind']) {
				$specials[] = $period;
			} elseif ('range' === $period['kind']) {
				$range_bounds[] = $period;
			}
		}

		// Stable: equal starts keep their stored order.
		usort($specials, static fn(array $a, array $b): int => strcmp( (string) $a['start'], (string) $b['start']));

		$ranges = array();
		if (array() !== $range_bounds) {
			$day = new \DateTimeImmutable(self::INDEX_YEAR . '-01-01', new \DateTimeZone('UTC'));
			for ($i = 0; $i < 366; $i++) {
				$key = $day->modify("+{$i} day")->format('m-d');
				foreach ($range_bounds as $period) {
					if (self::range_covers( (string) $period['start'], (string) $period['end'], $key)) {
						$ranges[ $key ] = $period;
						break;
					}
				}
			}
		}

		return array(
			'enabled'  => $enabled,
			'specials' => $specials,
			'ranges'   => $ranges,
		);
	}

	/**
	 * `MM-DD` string comparison; `end < start` wraps the year.
	 */
	private static function range_covers(string $start, string $end, string $mmdd): bool
	{
		if (strcmp($start, $end) <= 0) {
			return strcmp($start, $mmdd) <= 0 && strcmp($mmdd, $end) <= 0;
		}
		return strcmp($mmdd, $start) >= 0 || strcmp($mmdd, $end) <= 0;
	}

	/**
	 * The calendar's own rule: raw multiplier, never validated (spec §2).
	 *
	 * @param array{enabled: bool, specials: list<array<string, mixed>>, ranges: array<string, array<string, mixed>>} $state
	 * @return array{kind: string, value: float, period_id: ?string, source: string, weekday: bool}
	 */
	private static function calendar_rule(array $state, string $date): array
	{
		if ($state['enabled']) {
			foreach ($state['specials'] as $period) {
				if (strcmp( (string) $period['start'], $date) > 0) {
					break;
				}
				if (strcmp($date, (string) $period['end']) <= 0) {
					return self::period_rule($period, 'special');
				}
			}

			$period = $state['ranges'][ substr($date, 5, 5) ] ?? null;
			if (null !== $period) {
				return self::period_rule($period, 'range');
			}
		}

		return array(
			'kind'      => 'multiplier',
			'value'     => 1.0,
			'period_id' => null,
			'source'    => 'none',
			'weekday'   => true,
		);
	}

	/**
	 * @param array<string, mixed> $period
	 * @return array{kind: string, value: float, period_id: ?string, source: string, weekday: bool}
	 */
	private static function period_rule(array $period, string $source): array
	{
		return array(
			'kind'      => 'multiplier',
			'value'     => is_numeric($period['multiplier'] ?? null) ? (float) $period['multiplier'] : 1.0,
			'period_id' => (string) $period['id'],
			'source'    => $source,
			'weekday'   => true,
		);
	}

	/**
	 * Spec §3 return validation of a changed rule; null when it is broken.
	 *
	 * @param mixed                                                                         $filtered
	 * @param array{kind: string, value: float, period_id: ?string, source: string, weekday: bool} $rule
	 * @return array{kind: string, value: float, period_id: ?string, source: string, weekday: bool}|null
	 */
	private static function validated_hook_rule($filtered, array $rule, int $vehicle_id): ?array
	{
		if (! is_array($filtered)) {
			return null;
		}
		foreach (array_keys($rule) as $key) {
			if (! array_key_exists($key, $filtered)) {
				return null;
			}
		}

		$kind  = $filtered['kind'];
		$value = $filtered['value'];

		if (! in_array($kind, array( 'multiplier', 'fixed' ), true)) {
			return null;
		}
		if (! ( is_int($value) || is_float($value) ) || ! is_finite( (float) $value) || (float) $value < 0.01) {
			return null;
		}
		if ('multiplier' === $kind && (float) $value > 100.0) {
			return null;
		}
		if ($filtered['period_id'] !== $rule['period_id']) {
			return null;
		}
		if (! is_bool($filtered['weekday'])) {
			return null;
		}
		if (! is_string($filtered['source']) || '' === $filtered['source']) {
			return null;
		}
		if ('fixed' === $kind && ( false !== $filtered['weekday'] || self::daily_price($vehicle_id) <= 0 )) {
			return null;
		}

		return array(
			'kind'      => $kind,
			'value'     => (float) $value,
			'period_id' => $rule['period_id'],
			'source'    => $filtered['source'],
			'weekday'   => $filtered['weekday'],
		);
	}

	private static function daily_price(int $vehicle_id): float
	{
		$override = self::$override[ get_current_blog_id() ] ?? null;
		return 0 === $vehicle_id && null !== $override ? $override['daily_price'] : VehicleDataHelper::get_price_per_day($vehicle_id);
	}

	/**
	 * @param mixed $filtered The hook's result.
	 */
	private static function log_broken_hook_result(int $vehicle_id, string $date, $filtered): void
	{
		if (self::$hook_error_logged) {
			return;
		}
		self::$hook_error_logged = true;

		$source = is_array($filtered) && isset($filtered['source']) && is_scalar($filtered['source']) && '' !== (string) $filtered['source']
			? substr(preg_replace('/[^A-Za-z0-9_.:-]/', '?', (string) $filtered['source']) ?? '', 0, 64)
			: 'none';

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- spec §3: a broken filter result falls back silently to the customer, once-per-request log for the site owner.
		error_log(sprintf('MHM Rentiva: the %s filter returned an invalid rule for vehicle %d on %s (source: %s); the pricing calendar rule was used.', self::RULE_HOOK, $vehicle_id, $date, $source));
	}
}
