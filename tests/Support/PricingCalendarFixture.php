<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * Put the site into a known pricing state for the K3 pricing calendar tests.
 *
 * - `set()`     — a migrated site with the given calendar.
 * - `neutral()` — a calendar that prices every day at the daily rate.
 * - `legacy()`  — a not-yet-migrated site carrying the given 6.6.2 settings.
 *
 * Option names are literal here: the constants arrive with
 * `PricingCalendarStore` (Task 2.2). The store's request cache is dropped
 * only once that class exists.
 */
final class PricingCalendarFixture
{
	private const CALENDAR_OPTION = 'mhmrentiva_pricing_periods';
	private const MIGRATED_FLAG   = 'mhmrentiva_pricing_calendar_migrated';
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
		delete_option(self::CALENDAR_OPTION);
		add_option(self::CALENDAR_OPTION, $calendar, '', 'no');
		update_option(self::MIGRATED_FLAG, '1');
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

		delete_option(self::CALENDAR_OPTION);
		delete_option(self::MIGRATED_FLAG);
		self::forget_store();
	}

	private static function forget_store(): void
	{
		$store = '\\MHMRentiva\\Admin\\Booking\\Pricing\\PricingCalendarStore';
		if (class_exists($store)) {
			$store::forget();
		}
	}
}
