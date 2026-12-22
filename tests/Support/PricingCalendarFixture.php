<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;

/**
 * Put the site into a known pricing state for the K3 pricing calendar tests.
 *
 * - `set()`     — a migrated site with the given calendar.
 * - `neutral()` — a calendar that prices every day at the daily rate.
 * - `legacy()`  — a not-yet-migrated site carrying the given 6.6.2 settings.
 *
 * Every write drops the store's request copy, so the next read sees it.
 */
final class PricingCalendarFixture
{
	private const SETTINGS_OPTION = 'mhmrentiva_settings';

	/**
	 * The four 6.6.2 pricing keys of `mhmrentiva_settings`.
	 */
	public const LEGACY_KEYS = array(
		'mhmrentiva_vehicle_base_price',
		'mhmrentiva_vehicle_seasonal_pricing',
		'mhmrentiva_vehicle_weekend_multiplier',
		'vehicle_pricing',
	);

	/**
	 * A migrated site: the calendar option (autoload off) plus the done flag.
	 *
	 * @param array<string, mixed> $calendar
	 */
	public static function set(array $calendar): void
	{
		delete_option(PricingCalendarStore::OPTION);
		add_option(PricingCalendarStore::OPTION, $calendar, '', 'no');
		update_option(PricingCalendarStore::FLAG, '1');
		self::forget_store();
	}

	/**
	 * Switch off, base 1, every weekday 1, no period.
	 *
	 * @return array<string, mixed>
	 */
	public static function neutral(): array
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
	 * neutral() with Saturday and Sunday at $multiplier (the 6.6.2 weekend
	 * surcharge as the migration writes it; 6.6.2's default was 1.2).
	 *
	 * @return array<string, mixed>
	 */
	public static function weekend(float $multiplier): array
	{
		$calendar                  = self::neutral();
		$calendar['weekdays']['6'] = $multiplier;
		$calendar['weekdays']['7'] = $multiplier;

		return $calendar;
	}

	/**
	 * The calendar the migration writes for a 6.6.2 site that kept the four
	 * default seasons (spring 1.0, summer 1.3, autumn 1.1, winter 0.8), base
	 * 1.0 and the given weekend multiplier, with the season switch as given.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_seasons(bool $enabled, float $weekend = 1.2): array
	{
		$calendar            = self::weekend($weekend);
		$calendar['enabled'] = $enabled;
		$calendar['periods'] = array(
			array( 'id' => 'p_0539cd1c', 'kind' => 'range', 'name' => 'Spring', 'preset' => 'spring', 'part' => 1, 'start' => '03-01', 'end' => '05-31', 'multiplier' => 1.0 ),
			array( 'id' => 'p_eb392658', 'kind' => 'range', 'name' => 'Summer', 'preset' => 'summer', 'part' => 1, 'start' => '06-01', 'end' => '08-31', 'multiplier' => 1.3 ),
			array( 'id' => 'p_8d2442e9', 'kind' => 'range', 'name' => 'Autumn', 'preset' => 'autumn', 'part' => 1, 'start' => '09-01', 'end' => '11-30', 'multiplier' => 1.1 ),
			array( 'id' => 'p_1517d8e6', 'kind' => 'range', 'name' => 'Winter', 'preset' => 'winter', 'part' => 1, 'start' => '12-01', 'end' => '02-29', 'multiplier' => 0.8 ),
		);

		return $calendar;
	}

	/**
	 * A not-yet-migrated site: the legacy keys of `mhmrentiva_settings` become
	 * exactly $settings (a legacy key missing from $settings is unsaved), every
	 * other settings key is kept, and the calendar option and flag are gone.
	 *
	 * Values are written raw, bypassing the settings sanitizer, so malformed
	 * shapes an older install may hold can be reproduced.
	 *
	 * @param array<string, mixed> $settings
	 */
	public static function legacy(array $settings): void
	{
		$stored = get_option(self::SETTINGS_OPTION, array());
		if (! is_array($stored)) {
			$stored = array();
		}
		foreach (self::LEGACY_KEYS as $key) {
			unset($stored[ $key ]);
		}
		update_option(self::SETTINGS_OPTION, array_merge($stored, $settings));

		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		self::forget_store();
	}

	private static function forget_store(): void
	{
		PricingCalendarStore::forget();
	}
}
