<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * The spec §6 golden scenarios: 6.6.2 pricing settings a site may hold.
 *
 * Each scenario is the legacy keys of `mhmrentiva_settings` other than the
 * seasonal switch and the base multiplier (the golden test varies those as
 * matrix dimensions). A key left out is unsaved. Feed one to
 * `PricingCalendarFixture::legacy()`.
 *
 * Shared by the golden test and the migration test, so both prove their
 * claim on the same states.
 */
final class LegacyPricingScenarios
{
	/**
	 * The default 6.6.2 season list with stored, form-shaped values.
	 *
	 * @return array<string, mixed>
	 */
	public static function custom_seasons(): array
	{
		return array(
			'spring' => array( 'name' => 'Bahar', 'months' => array( '3', '4', '5' ), 'multiplier' => '1.05' ),
			'summer' => array( 'name' => 'Yaz', 'months' => array( '6', '7', '8' ), 'multiplier' => '1.45' ),
			'autumn' => array( 'name' => 'Güz', 'months' => array( '9', '10', '11' ), 'multiplier' => '0.95' ),
			'winter' => array( 'name' => 'Kış', 'months' => array( '12', '1', '2' ), 'multiplier' => '0.7' ),
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array
	{
		$weekend = array( 'mhmrentiva_vehicle_weekend_multiplier' => '1.5' );

		return array(
			'default seasons'           => $weekend,
			'stored custom values'      => $weekend + array(
				'vehicle_pricing' => array( 'seasonal_multipliers' => self::custom_seasons() ),
			),
			'overlapping months'        => $weekend + array(
				'vehicle_pricing' => array(
					'seasonal_multipliers' => array(
						'spring' => array( 'months' => array( 3, 4, 5, 6 ), 'multiplier' => 1.1 ),
						'summer' => array( 'months' => array( 5, 6, 7, 8 ), 'multiplier' => 1.3 ),
						'peak'   => array( 'name' => 'Peak', 'months' => array( '7' ), 'multiplier' => '2.0' ),
						'winter' => array( 'months' => array( 12, 1, 2, 3 ), 'multiplier' => 0.8 ),
					),
				),
			),
			'malformed season'          => $weekend + array(
				'vehicle_pricing' => array(
					'seasonal_multipliers' => array(
						'not_array'  => 'summer',
						'int_months' => array( 'months' => 7, 'multiplier' => 2.0 ),
						'no_months'  => array( 'multiplier' => 3.0 ),
						'summer'     => array( 'months' => array( 6, 7, 8 ), 'multiplier' => 'abc' ),
						'winter'     => array( 'months' => array( 12, 1, 2 ) ),
						'autumn'     => array( 'months' => array( '9', '10', '11' ), 'multiplier' => '1.25' ),
						'null_entry' => null,
					),
				),
			),
			'empty season list'         => $weekend + array(
				'vehicle_pricing' => array( 'seasonal_multipliers' => array() ),
			),
			'season 6.0 / 0 / -1'       => $weekend + array(
				'vehicle_pricing' => array(
					'seasonal_multipliers' => array(
						'spring' => array( 'months' => array( 3, 4, 5 ), 'multiplier' => 6.0 ),
						'summer' => array( 'months' => array( 6, 7, 8 ), 'multiplier' => '0' ),
						'autumn' => array( 'months' => array( 9, 10, 11 ), 'multiplier' => -1 ),
					),
				),
			),
			'whole year one season'     => $weekend + array(
				'vehicle_pricing' => array(
					'seasonal_multipliers' => array(
						'all' => array( 'name' => 'All year', 'months' => range(1, 12), 'multiplier' => '1.2' ),
					),
				),
			),
			'weekend unsaved (1.2)'     => array(
				'vehicle_pricing' => array( 'seasonal_multipliers' => self::custom_seasons() ),
			),
			'weekend 1.0'               => array(
				'mhmrentiva_vehicle_weekend_multiplier' => '1.0',
				'vehicle_pricing'                       => array( 'seasonal_multipliers' => self::custom_seasons() ),
			),
			'weekend 0.9'               => array(
				'mhmrentiva_vehicle_weekend_multiplier' => '0.9',
				'vehicle_pricing'                       => array( 'seasonal_multipliers' => self::custom_seasons() ),
			),
			'weekend 50'                => array(
				'mhmrentiva_vehicle_weekend_multiplier' => '50',
				'vehicle_pricing'                       => array( 'seasonal_multipliers' => self::custom_seasons() ),
			),
		);
	}
}
