<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

use MHMRentiva\Admin\Addons\AddonPricingCalculator;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The one place a rental is priced.
 *
 * Before this class the booking form quoted from its own loop (season and a
 * tax line included) while the charge went through Util::total_price()
 * (no season, no tax), so a visitor could be shown one total and charged
 * another. Every path -- form quote, submit, deposit, cart, manual booking,
 * recalculation, availability -- now reaches this computation.
 *
 * Per day (spec §3): the pricing calendar's rule of that day
 * (PricingCalendar::rule_for_date()) -- daily price x base multiplier x the
 * period multiplier, or a fixed day price a filter gave -- then the weekday
 * multiplier of that ISO day, kept as the line's signed day difference.
 * Days -- weekday and period alike -- are the local calendar days in the
 * site timezone (`wp_timezone()`), counted from the pickup's local date.
 *
 * A calendar read error (PricingUnavailable) is not caught here: pricing
 * stops and the entry point answers the customer (plan D14).
 */
final class RentalPricing {

	/**
	 * Price the window between two timestamps (form normalisation applies:
	 * the day count comes from Util::rental_days()).
	 *
	 * @param array<int|string, int|string> $addon_ids
	 * @param array<int|string, int>        $quantities Add-on id => quantity (missing = 1).
	 * @param array<string, mixed>          $context    Day-rule context (see quote_for_days()).
	 * @throws PricingUnavailable When the pricing calendar cannot be read.
	 */
	public static function quote(int $vehicle_id, int $start_ts, int $end_ts, array $addon_ids = array(), array $quantities = array(), array $context = array()): RentalQuote
	{
		return self::quote_for_days($vehicle_id, Util::rental_days($start_ts, $end_ts), $start_ts, $addon_ids, $quantities, $context);
	}

	/**
	 * Price a known number of days starting at $start_ts.
	 *
	 * Without a start date ($start_ts <= 0) there is no way to know which days
	 * are which weekday or in which period they fall: the day resolver and its
	 * filter are not called, every day is charged daily x base -- the same
	 * answer Util::total_price() has always given.
	 *
	 * @param array<int|string, int|string> $addon_ids
	 * @param array<int|string, int>        $quantities Add-on id => quantity (missing = 1).
	 * @param array<string, mixed>          $context    Passed to the day-rule filter. Defaults:
	 *                                                  start_ts, days, vehicle_id, booking_id (null),
	 *                                                  booked_ts (time()), purpose ('quote'); the
	 *                                                  caller's keys win.
	 * @throws PricingUnavailable When the pricing calendar cannot be read.
	 */
	public static function quote_for_days(int $vehicle_id, int $days, int $start_ts, array $addon_ids = array(), array $quantities = array(), array $context = array()): RentalQuote
	{
		$days     = max(0, $days);
		$calendar = PricingCalendar::current();

		$base_multiplier = is_numeric($calendar['base_multiplier'] ?? null) ? (float) $calendar['base_multiplier'] : 1.0;
		if ($base_multiplier <= 0) {
			$base_multiplier = 1.0;
		}

		$weekday_multipliers = array();
		for ($iso = 1; $iso <= 7; $iso++) {
			$weekday_multipliers[ $iso ] = PricingCalendar::weekday_multiplier($calendar, $iso);
		}

		$daily_price = VehicleDataHelper::get_price_per_day($vehicle_id);
		if ($daily_price > 0) {
			$daily_price *= $base_multiplier;
		} else {
			$daily_price = 0.0;
		}

		$context = array_merge(
			array(
				'start_ts'   => $start_ts,
				'days'       => $days,
				'vehicle_id' => $vehicle_id,
				'booking_id' => null,
				'booked_ts'  => time(),
				'purpose'    => 'quote',
			),
			$context
		);

		$day_lines    = array();
		$rental       = 0.0;
		$surcharge    = 0.0;
		$weekend_days = 0;

		$dates         = $start_ts > 0 ? SiteTime::days_from($start_ts, $days) : array();
		$first_weekday = $start_ts > 0 ? SiteTime::weekday($start_ts) : 0;

		for ($i = 0; $i < $days; $i++) {
			$date      = $dates[ $i ] ?? '';
			$standard  = $daily_price;
			$wd        = 1.0;
			$source    = 'none';
			$period_id = null;

			if ('' !== $date) {
				$rule      = PricingCalendar::rule_for_date($vehicle_id, $date, $context);
				$standard  = 'fixed' === $rule['kind'] ? $rule['value'] : $daily_price * $rule['value'];
				$wd        = $rule['weekday'] ? $weekday_multipliers[ ( ( $first_weekday - 1 + $i ) % 7 ) + 1 ] : 1.0;
				$source    = $rule['source'];
				$period_id = $rule['period_id'];
			}

			// The signed day difference: negative under a multiplier below 1.
			$extra = 1.0 !== $wd ? ( $standard * $wd ) - $standard : 0.0;
			if ($wd > 1.0) {
				++$weekend_days;
			}

			$day_lines[] = array(
				'date'               => $date,
				'standard'           => $standard,
				'weekend_extra'      => $extra,
				'weekday_multiplier' => $wd,
				'rule_source'        => $source,
				'period_id'          => $period_id,
			);
			$rental     += $standard + $extra;
			$surcharge  += $extra;
		}

		$addon_total = 0.0;
		foreach ($addon_ids as $addon_id) {
			$addon_total += AddonPricingCalculator::calculate(
				(int) $addon_id,
				array(
					'rental_days' => $days,
					'quantity'    => (int) ( $quantities[ (int) $addon_id ] ?? 1 ),
				)
			);
		}

		return new RentalQuote(
			$days,
			$day_lines,
			$daily_price,
			$base_multiplier,
			$weekday_multipliers[6],
			$weekend_days,
			$surcharge,
			$rental,
			$addon_total,
			$rental + $addon_total
		);
	}
}
