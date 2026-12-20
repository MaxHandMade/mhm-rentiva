<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Migration;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings;
use MHMRentiva\Tests\Support\LegacyPricingScenarios;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * The in-memory half of the K3 pricing migration (spec §6.1–6.5, plan D13):
 * 6.6.2 settings become a spec §2 calendar, and the legacy season reader
 * agrees with the old float reader. Nothing here writes the calendar option
 * except the store hand-off test.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration
 * @covers \MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings::legacy_season_for_month
 */
final class PricingCalendarMigrationTest extends WP_UnitTestCase
{
	/**
	 * @var mixed The settings option as it was before the test.
	 */
	private $saved_settings;

	public function setUp(): void
	{
		parent::setUp();
		$this->saved_settings = get_option('mhmrentiva_settings', null);
	}

	public function tearDown(): void
	{
		if (null === $this->saved_settings) {
			delete_option('mhmrentiva_settings');
		} else {
			update_option('mhmrentiva_settings', $this->saved_settings);
		}
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		parent::tearDown();
	}

	/**
	 * Build from a site whose legacy keys are exactly $settings.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	private static function build(array $settings): array
	{
		PricingCalendarFixture::legacy($settings);
		return PricingCalendarMigration::build_from_legacy();
	}

	/**
	 * @param array<string, mixed> $seasons
	 * @return array<string, mixed>
	 */
	private static function seasons(array $seasons): array
	{
		return array( 'vehicle_pricing' => array( 'seasonal_multipliers' => $seasons ) );
	}

	private static function id(string $key, int $part): string
	{
		return 'p_' . substr(md5($key . '|' . $part), 0, 8);
	}

	/**
	 * The periods reduced to [name, start, end, multiplier, part], in order.
	 *
	 * @param array<string, mixed> $calendar
	 * @return list<array{0: string, 1: string, 2: string, 3: float, 4: int}>
	 */
	private static function spans(array $calendar): array
	{
		$out = array();
		foreach ($calendar['periods'] as $period) {
			$out[] = array( $period['name'], $period['start'], $period['end'], $period['multiplier'], $period['part'] );
		}
		return $out;
	}

	public function test_months_12_1_2_become_one_wrapping_range(): void
	{
		$calendar = self::build(self::seasons(array(
			'winter' => array( 'months' => array( 12, 1, 2 ), 'multiplier' => 0.8 ),
		)));

		$this->assertSame(
			array(
				array(
					'id'         => self::id('winter', 1),
					'kind'       => 'range',
					'name'       => 'Winter',
					'preset'     => 'winter',
					'part'       => 1,
					'start'      => '12-01',
					'end'        => '02-29',
					'multiplier' => 0.8,
				),
			),
			$calendar['periods']
		);
	}

	public function test_split_season_two_parts(): void
	{
		$calendar = self::build(self::seasons(array(
			'spring' => array( 'months' => array( 3, 4, 6 ), 'multiplier' => 1.1 ),
			'summer' => array( 'months' => array( 5 ), 'multiplier' => 1.3 ),
		)));

		$this->assertSame(
			array(
				array( 'Spring', '03-01', '04-30', 1.1, 1 ),
				array( 'Summer', '05-01', '05-31', 1.3, 1 ),
				array( 'Spring', '06-01', '06-30', 1.1, 2 ),
			),
			self::spans($calendar)
		);
		$this->assertSame(self::id('spring', 1), $calendar['periods'][0]['id']);
		$this->assertSame(self::id('spring', 2), $calendar['periods'][2]['id']);
		$this->assertSame('spring', $calendar['periods'][2]['preset']);
	}

	public function test_overlapping_months_first_season_wins(): void
	{
		$calendar = self::build(self::seasons(array(
			'spring' => array( 'months' => array( 3, 4, 5, 6 ), 'multiplier' => 1.1 ),
			'summer' => array( 'months' => array( 5, 6, 7, 8 ), 'multiplier' => 1.3 ),
			'peak'   => array( 'name' => 'Peak', 'months' => array( '7' ), 'multiplier' => '2.0' ),
		)));

		$this->assertSame(
			array(
				array( 'Spring', '03-01', '06-30', 1.1, 1 ),
				array( 'Summer', '07-01', '08-31', 1.3, 1 ),
			),
			self::spans($calendar)
		);
	}

	public function test_malformed_season_skipped(): void
	{
		$calendar = self::build(LegacyPricingScenarios::all()['malformed season']);

		$this->assertSame(
			array(
				array( 'Summer', '06-01', '08-31', 1.0, 1 ),
				array( 'Autumn', '09-01', '11-30', 1.25, 1 ),
				array( 'Winter', '12-01', '02-29', 1.0, 1 ),
			),
			self::spans($calendar)
		);
	}

	public function test_non_numeric_multiplier_reads_one(): void
	{
		$calendar = self::build(self::seasons(array(
			'summer' => array( 'months' => array( 6, 7, 8 ), 'multiplier' => 'abc' ),
			'custom' => array( 'months' => array( 9 ), 'multiplier' => array( 2 ) ),
		)));

		$this->assertSame(1.0, $calendar['periods'][0]['multiplier']);
		$this->assertSame(1.0, $calendar['periods'][1]['multiplier']);
	}

	public function test_raw_values_kept_6_0_and_0_05(): void
	{
		$calendar = self::build(
			array(
				'mhmrentiva_vehicle_base_price'         => '-1',
				'mhmrentiva_vehicle_weekend_multiplier' => '150',
			) + self::seasons(array(
				'spring' => array( 'months' => array( 3 ), 'multiplier' => 6.0 ),
				'summer' => array( 'months' => array( 6 ), 'multiplier' => '0.05' ),
				'autumn' => array( 'months' => array( 9 ), 'multiplier' => '0' ),
				'winter' => array( 'months' => array( 12 ), 'multiplier' => -1 ),
			))
		);

		$this->assertSame(array( 6.0, 0.05, 0.0, -1.0 ), array_column($calendar['periods'], 'multiplier'));
		$this->assertSame(-1.0, $calendar['base_multiplier']);
		$this->assertSame(150.0, $calendar['weekdays']['6']);
	}

	public function test_weekend_above_one_goes_to_sat_sun_else_one(): void
	{
		$cases = array(
			'1.5'   => array( 1.0, 1.0, 1.0, 1.0, 1.0, 1.5, 1.5 ),
			'1.0'   => array( 1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0 ),
			'0.9'   => array( 1.0, 1.0, 1.0, 1.0, 1.0, 1.0, 1.0 ),
			'50'    => array( 1.0, 1.0, 1.0, 1.0, 1.0, 50.0, 50.0 ),
			'unset' => array( 1.0, 1.0, 1.0, 1.0, 1.0, 1.2, 1.2 ),
		);

		foreach ($cases as $weekend => $expected) {
			$settings = 'unset' === $weekend ? array() : array( 'mhmrentiva_vehicle_weekend_multiplier' => (string) $weekend );
			$calendar = self::build($settings);

			$days = array();
			for ($day = 1; $day <= 7; $day++) {
				$days[] = $calendar['weekdays'][ (string) $day ];
			}
			$this->assertSame($expected, $days, "Weekend {$weekend}");
		}
	}

	public function test_unsaved_site_gets_four_default_seasons_switch_off(): void
	{
		$calendar = self::build(array());

		$this->assertSame(1, $calendar['version']);
		$this->assertFalse($calendar['enabled']);
		$this->assertSame(1.0, $calendar['base_multiplier']);
		$this->assertSame(array(), $calendar['extensions']);
		$this->assertSame(
			array(
				array( 'Spring', '03-01', '05-31', 1.0, 1 ),
				array( 'Summer', '06-01', '08-31', 1.3, 1 ),
				array( 'Autumn', '09-01', '11-30', 1.1, 1 ),
				array( 'Winter', '12-01', '02-29', 0.8, 1 ),
			),
			self::spans($calendar)
		);
		$this->assertSame(array( 'spring', 'summer', 'autumn', 'winter' ), array_column($calendar['periods'], 'preset'));
	}

	public function test_switch_on_is_carried(): void
	{
		$this->assertTrue(self::build(array( 'mhmrentiva_vehicle_seasonal_pricing' => '1' ))['enabled']);
		$this->assertFalse(self::build(array( 'mhmrentiva_vehicle_seasonal_pricing' => '0' ))['enabled']);
	}

	public function test_stored_name_kept_with_preset_and_unknown_key_has_no_preset(): void
	{
		$calendar = self::build(self::seasons(array(
			'winter' => array( 'name' => 'Kış', 'months' => array( 1 ), 'multiplier' => 0.7 ),
			'peak'   => array( 'name' => 'Peak', 'months' => array( 7 ), 'multiplier' => 2 ),
			'promo'  => array( 'months' => array( 9 ), 'multiplier' => 1.1 ),
		)));

		$this->assertSame('Kış', $calendar['periods'][0]['name']);
		$this->assertSame('winter', $calendar['periods'][0]['preset']);
		$this->assertSame('Peak', $calendar['periods'][1]['name']);
		$this->assertArrayNotHasKey('preset', $calendar['periods'][1]);
		$this->assertSame('promo', $calendar['periods'][2]['name']);
		$this->assertArrayNotHasKey('preset', $calendar['periods'][2]);
		$this->assertSame(2.0, $calendar['periods'][1]['multiplier']);
	}

	public function test_empty_season_array_has_no_rows(): void
	{
		$this->assertSame(array(), self::build(self::seasons(array()))['periods']);
	}

	public function test_whole_year_one_season_01_01_to_12_31(): void
	{
		$calendar = self::build(LegacyPricingScenarios::all()['whole year one season']);

		$this->assertSame(array( array( 'All year', '01-01', '12-31', 1.2, 1 ) ), self::spans($calendar));
		$this->assertSame(self::id('all', 1), $calendar['periods'][0]['id']);
	}

	public function test_two_seasons_same_multiplier_stay_separate(): void
	{
		$calendar = self::build(self::seasons(array(
			'spring' => array( 'months' => array( 3, 4, 5 ), 'multiplier' => 1.2 ),
			'summer' => array( 'months' => array( 6, 7, 8 ), 'multiplier' => '1.2' ),
		)));

		$this->assertSame(
			array(
				array( 'Spring', '03-01', '05-31', 1.2, 1 ),
				array( 'Summer', '06-01', '08-31', 1.2, 1 ),
			),
			self::spans($calendar)
		);
	}

	public function test_deterministic_id_is_md5_of_key_and_part_and_stable(): void
	{
		$settings = self::seasons(array(
			'spring' => array( 'months' => array( 3, 5 ), 'multiplier' => 1.1 ),
			7        => array( 'months' => array( 7 ), 'multiplier' => 1.3 ),
		));

		$first  = self::build($settings);
		$second = PricingCalendarMigration::build_from_legacy();

		$this->assertSame(
			array( self::id('spring', 1), self::id('spring', 2), self::id('7', 1) ),
			array_column($first['periods'], 'id')
		);
		foreach ($first['periods'] as $period) {
			$this->assertMatchesRegularExpression('/^p_[0-9a-f]{8}$/', $period['id']);
		}
		$this->assertSame($first, $second);
	}

	public function test_no_translation_calls_during_migration(): void
	{
		$calls   = 0;
		$counter = static function ($translation) use (&$calls) {
			++$calls;
			return $translation;
		};
		$filters = array( 'gettext', 'gettext_with_context', 'ngettext', 'ngettext_with_context' );

		foreach (array( 'unsaved site' => array() ) + LegacyPricingScenarios::all() as $name => $settings) {
			PricingCalendarFixture::legacy($settings);
			// Migration runs before init, possibly on a cold settings defaults map.
			self::reset_settings_defaults_cache();

			foreach ($filters as $filter) {
				add_filter($filter, $counter);
			}
			$calls = 0;
			PricingCalendarMigration::build_from_legacy();
			for ($month = 1; $month <= 12; $month++) {
				VehiclePricingSettings::legacy_season_for_month($month);
			}
			foreach ($filters as $filter) {
				remove_filter($filter, $counter);
			}

			$this->assertSame(0, $calls, "Translation calls in scenario {$name}");
		}

		// The counter itself works.
		add_filter('gettext', $counter);
		$calls = 0;
		__('Spring', 'mhm-rentiva'); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- probe.
		remove_filter('gettext', $counter);
		$this->assertSame(1, $calls);
	}

	public function test_legacy_reader_matches_old_float_reader(): void
	{
		// The golden states plus the two non-array fallbacks of
		// get_seasonal_multipliers() (both fall back to the default seasons).
		$scenarios = LegacyPricingScenarios::all() + array(
			'vehicle_pricing scalar'           => array( 'vehicle_pricing' => 'legacy' ),
			'seasonal_multipliers not an array' => array( 'vehicle_pricing' => array( 'seasonal_multipliers' => 7 ) ),
		);

		$compared = 0;
		foreach ($scenarios as $name => $settings) {
			PricingCalendarFixture::legacy($settings);

			for ($month = 1; $month <= 12; $month++) {
				$season = VehiclePricingSettings::legacy_season_for_month($month);
				$value  = null === $season || ! is_numeric($season['multiplier']) ? 1.0 : (float) $season['multiplier'];

				$this->assertSame(
					VehiclePricingSettings::get_seasonal_multiplier_for_month($month),
					$value,
					"Scenario {$name}, month {$month}"
				);
				++$compared;
			}
		}
		$this->assertSame(13 * 12, $compared);
	}

	public function test_legacy_default_seasons_match_get_default_settings(): void
	{
		$constant = ( new \ReflectionClassConstant(VehiclePricingSettings::class, 'LEGACY_DEFAULT_SEASONS') )->getValue();
		$defaults = VehiclePricingSettings::get_default_settings()['seasonal_multipliers'];

		$this->assertSame(array_keys($defaults), array_keys($constant));
		foreach ($defaults as $preset => $season) {
			$this->assertSame($season['months'], $constant[ $preset ]['months'], "Months of {$preset}");
			$this->assertSame((float) $season['multiplier'], (float) $constant[ $preset ]['multiplier'], "Multiplier of {$preset}");
		}
	}

	public function test_legacy_reader_returns_key_and_name_without_translation(): void
	{
		PricingCalendarFixture::legacy(array());
		$this->assertSame(
			array( 'key' => 'summer', 'name' => null, 'multiplier' => 1.3 ),
			VehiclePricingSettings::legacy_season_for_month(7)
		);

		PricingCalendarFixture::legacy(self::seasons(array( 'spring' => array( 'months' => array( 3 ) ) )));
		$this->assertNull(VehiclePricingSettings::legacy_season_for_month(4));
		$this->assertSame(
			array( 'key' => 'spring', 'name' => null, 'multiplier' => null ),
			VehiclePricingSettings::legacy_season_for_month(3)
		);
	}

	public function test_built_calendar_round_trips_through_the_store(): void
	{
		foreach (LegacyPricingScenarios::all() as $name => $settings) {
			foreach (array( '1', '0' ) as $switch) {
				foreach (array( '1', '0', '-1', '1.15', 'abc' ) as $base) {
					$built = self::build(
						$settings + array(
							'mhmrentiva_vehicle_seasonal_pricing' => $switch,
							'mhmrentiva_vehicle_base_price'       => $base,
						)
					);

					$this->assertSame('ok', PricingCalendarStore::insert(serialize($built)), "Insert {$name}");
					PricingCalendarStore::forget();
					$read = PricingCalendarStore::read();

					$this->assertTrue($read['exists']);
					$this->assertSame($built, $read['data'], "Round trip {$name}, switch {$switch}, base {$base}");
				}
			}
		}
	}

	private static function reset_settings_defaults_cache(): void
	{
		$property = new \ReflectionProperty(SettingsCore::class, 'defaults_cache');
		$property->setAccessible(true);
		$property->setValue(null, null);
	}
}
