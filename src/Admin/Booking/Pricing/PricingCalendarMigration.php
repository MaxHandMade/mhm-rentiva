<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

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
 * both get the same deterministic period ids, so the cache fingerprint does
 * not change when the migration lands.
 *
 * Nothing here translates: the migration runs before `init`. Built-in season
 * names are stored in English with a `preset`, and the calendar translates
 * the preset when it displays it.
 */
final class PricingCalendarMigration {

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
	 * Values are carried raw (the engine keeps its own base ≤ 0 guard); only
	 * the casts the old engine applied on read are applied here.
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
			'base_multiplier' => (float) SettingsCore::get('mhmrentiva_vehicle_base_price', 1.0),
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
