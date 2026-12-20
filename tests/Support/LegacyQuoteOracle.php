<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings;

/**
 * DO NOT EDIT — frozen oracle of 6.6.2 pricing.
 *
 * A verbatim copy of the rental-amount part of
 * `RentalPricing::quote_for_days()` (Lite `49b4d1a4`,
 * `src/Admin/Booking/Pricing/RentalPricing.php:57-110`) and of
 * `VehiclePricingSettings::get_seasonal_multiplier_for_date()` /
 * `get_seasonal_multiplier_for_month()` (same revision,
 * `src/Admin/Vehicle/Settings/VehiclePricingSettings.php:106-150`).
 *
 * The pricing calendar (K3) replaces that engine. The golden test compares
 * this oracle, run against the legacy settings, with the new engine after the
 * migration, cent for cent. For that comparison to mean anything the oracle
 * must stay exactly what 6.6.2 computed: if a golden case fails, the engine or
 * the migration is wrong, never this file.
 *
 * It reads the real settings layer, as the old code did: `SettingsCore::get()`
 * with its defaults for the three scalar keys, and
 * `VehiclePricingSettings::get_seasonal_multipliers()` for the season list
 * (stored list, or the built-in defaults when missing or not an array). The
 * legacy keys are never deleted by the migration, so they stay readable after
 * the engine changes. Add-ons are not part of the oracle: their pricing does
 * not change in K3.
 */
final class LegacyQuoteOracle
{
	/**
	 * @return array{rental: float, weekend_surcharge: float, weekend_days: int}
	 */
	public static function quote_for_days(int $vehicle_id, int $days, int $start_ts): array
	{
		$days = max(0, $days);

		$base_multiplier = (float) SettingsCore::get('mhmrentiva_vehicle_base_price', 1.0);
		if ($base_multiplier <= 0) {
			$base_multiplier = 1.0;
		}
		$weekend_multiplier = (float) SettingsCore::get('mhmrentiva_vehicle_weekend_multiplier', 1.2);
		$seasonal_enabled   = '1' === (string) SettingsCore::get('mhmrentiva_vehicle_seasonal_pricing', '0');

		$daily_price = VehicleDataHelper::get_price_per_day($vehicle_id);
		if ($daily_price > 0) {
			$daily_price *= $base_multiplier;
		} else {
			$daily_price = 0.0;
		}

		$rental       = 0.0;
		$surcharge    = 0.0;
		$weekend_days = 0;

		$dates         = $start_ts > 0 ? SiteTime::days_from($start_ts, $days) : array();
		$first_weekday = $start_ts > 0 ? SiteTime::weekday($start_ts) : 0;

		for ($i = 0; $i < $days; $i++) {
			$date     = $dates[ $i ] ?? '';
			$weekday  = '' !== $date ? ( ( $first_weekday - 1 + $i ) % 7 ) + 1 : 0;
			$standard = $daily_price;

			if ($seasonal_enabled && '' !== $date) {
				$standard *= self::seasonal_multiplier_for_date($date);
			}

			$extra = 0.0;
			if ($weekday >= 6 && $weekend_multiplier > 1.0) {
				$extra = ( $standard * $weekend_multiplier ) - $standard;
				++$weekend_days;
			}

			$rental    += $standard + $extra;
			$surcharge += $extra;
		}

		return array(
			'rental'            => $rental,
			'weekend_surcharge' => $surcharge,
			'weekend_days'      => $weekend_days,
		);
	}

	/**
	 * Frozen `VehiclePricingSettings::get_seasonal_multiplier_for_date()`.
	 */
	private static function seasonal_multiplier_for_date(string $date): float
	{
		$month = (int) gmdate('n', strtotime($date));
		return self::seasonal_multiplier_for_month($month);
	}

	/**
	 * Frozen `VehiclePricingSettings::get_seasonal_multiplier_for_month()`:
	 * malformed entries are skipped, the first matching season wins (loose
	 * `in_array`), a non-numeric multiplier on the match is 1.0, no match 1.0.
	 */
	private static function seasonal_multiplier_for_month(int $month): float
	{
		$seasonal_multipliers = VehiclePricingSettings::get_seasonal_multipliers();

		foreach ($seasonal_multipliers as $season) {
			if (! is_array($season) || ! isset($season['months']) || ! is_array($season['months'])) {
				continue;
			}

			if (in_array($month, $season['months'])) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- frozen copy, loose on purpose.
				return isset($season['multiplier']) && is_numeric($season['multiplier'])
					? (float) $season['multiplier']
					: 1.0;
			}
		}

		return 1.0;
	}
}
