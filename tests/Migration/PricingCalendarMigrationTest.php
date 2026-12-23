<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Migration;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Core\Utilities\DatabaseMigrator;
use MHMRentiva\Admin\PostTypes\Logs\PostType as LogPostType;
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
		// The test bootstrap runs DatabaseMigrator, so the 4.11.0 step has
		// already migrated the test site: start every test unmigrated.
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		delete_option(PricingCalendar::MISSING_NOTICE);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendarMigration::reset_request_state();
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
		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		delete_option(PricingCalendar::MISSING_NOTICE);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendarMigration::reset_request_state();
		set_current_screen('front');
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
				'mhmrentiva_vehicle_weekend_multiplier' => '150',
			) + self::seasons(array(
				'spring' => array( 'months' => array( 3 ), 'multiplier' => 6.0 ),
				'summer' => array( 'months' => array( 6 ), 'multiplier' => '0.05' ),
				'autumn' => array( 'months' => array( 9 ), 'multiplier' => '0' ),
				'winter' => array( 'months' => array( 12 ), 'multiplier' => -1 ),
			))
		);

		$this->assertSame(array( 6.0, 0.05, 0.0, -1.0 ), array_column($calendar['periods'], 'multiplier'));
		$this->assertSame(150.0, $calendar['weekdays']['6']);
	}

	/**
	 * The settings screen always held the base between 0.1 and 100; only code
	 * could store another value. The engine priced zero and less as 1.
	 *
	 * @dataProvider base_prices
	 *
	 * @param mixed $stored
	 */
	public function test_base_multiplier_is_one_the_calendar_page_accepts($stored, float $expected): void
	{
		$this->assertSame($expected, self::build(array( 'mhmrentiva_vehicle_base_price' => $stored ))['base_multiplier']);
	}

	/**
	 * @return array<string, array{mixed, float}>
	 */
	public static function base_prices(): array
	{
		return array(
			'usual'          => array( '1.15', 1.15 ),
			'lower limit'    => array( '0.1', 0.1 ),
			'upper limit'    => array( '100', 100.0 ),
			'zero'           => array( '0', 1.0 ),
			'negative'       => array( '-1', 1.0 ),
			'not a number'   => array( 'abc', 1.0 ),
			'below the range' => array( '0.05', 0.1 ),
			'above the range' => array( '1000', 100.0 ),
		);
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

	// --- the run (Task 2.4b: spec §6.4, §6.6–6.8, plan D12) ------------------

	/**
	 * The raw calendar row as the database holds it, or null.
	 */
	private static function db_raw(): ?string
	{
		global $wpdb;
		$raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::OPTION));
		return null === $raw ? null : (string) $raw;
	}

	/**
	 * A new "request": every per-request copy is dropped.
	 */
	private static function new_request(): void
	{
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendarMigration::reset_request_state();
		wp_cache_delete(PricingCalendarStore::FLAG, 'options');
		wp_cache_delete('alloptions', 'options');
		wp_cache_delete('notoptions', 'options');
	}

	/**
	 * Make every INSERT of the calendar option fail (not a duplicate key).
	 * Returns the filter and counts attempts in $attempts.
	 */
	private static function break_calendar_insert(int &$attempts): callable
	{
		$break = static function (string $query) use (&$attempts): string {
			if (0 === strpos($query, 'INSERT INTO ') && false !== strpos($query, "'" . PricingCalendarStore::OPTION . "'")) {
				++$attempts;
				return 'INSERT INTO mhmrentiva_no_such_table (x) VALUES (1)';
			}
			return $query;
		};
		add_filter('query', $break);
		return $break;
	}

	/**
	 * Replace the store's read of the calendar row with $sql_value (a SQL
	 * expression) from the moment the option exists in the database.
	 */
	private static function corrupt_read_back(string $sql_value): callable
	{
		$swap = static function (string $query) use ($sql_value): string {
			if (0 === strpos($query, 'SELECT option_value FROM ') && false !== strpos($query, "'" . PricingCalendarStore::OPTION . "'") && null !== self::db_raw_unfiltered()) {
				return "SELECT {$sql_value} AS option_value";
			}
			return $query;
		};
		add_filter('query', $swap);
		return $swap;
	}

	private static function db_raw_unfiltered(): ?string
	{
		global $wpdb;
		// Direct mysqli read: the filtered $wpdb would recurse into the swap.
		$result = mysqli_query($wpdb->dbh, "SELECT option_value FROM {$wpdb->options} WHERE option_name = '" . PricingCalendarStore::OPTION . "'"); // phpcs:ignore WordPress.DB.RestrictedFunctions -- test probe.
		$row    = $result instanceof \mysqli_result ? mysqli_fetch_row($result) : null;
		return is_array($row) ? (string) $row[0] : null;
	}

	public function test_run_writes_target_then_flag_on_a_fresh_site(): void
	{
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values'] + array( 'mhmrentiva_vehicle_seasonal_pricing' => '1' ));
		$built = PricingCalendarMigration::build_from_legacy();

		$this->assertTrue(PricingCalendarMigration::run());

		$this->assertSame(serialize($built), self::db_raw());
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertSame('enabled', get_option(PricingCalendarMigration::WELCOME_OPTION));
		global $wpdb;
		$this->assertContains(
			$wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", PricingCalendarStore::FLAG)),
			array( 'no', 'off' ),
			'The flag is not autoloaded.'
		);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string|false}>
	 */
	public static function welcome_states(): array
	{
		$old_defaults = array(
			'mhmrentiva_vehicle_base_price'         => 1.0,
			'mhmrentiva_vehicle_weekend_multiplier' => 1.2,
			'mhmrentiva_vehicle_seasonal_pricing'   => '0',
		);

		return array(
			'nothing stored'                => array( array(), false ),
			'old defaults from activation'  => array( $old_defaults, false ),
			'old defaults as text'          => array( array_map('strval', $old_defaults), false ),
			'emptied values read as unset'  => array( array_fill_keys(array_keys($old_defaults), ''), false ),
			'the tab was saved once'        => array( $old_defaults + array( 'vehicle_pricing' => array() ), 'disabled' ),
			'only the base price changed'   => array( array( 'mhmrentiva_vehicle_base_price' => '1.15' ) + $old_defaults, 'disabled' ),
			'only the weekend changed'      => array( array( 'mhmrentiva_vehicle_weekend_multiplier' => 1.0 ) + $old_defaults, 'disabled' ),
			'only the switch is on'         => array( array( 'mhmrentiva_vehicle_seasonal_pricing' => '1' ) + $old_defaults, 'enabled' ),
		);
	}

	/**
	 * The welcome says the site's prices were moved: only true where an older
	 * version had stored some. A new installation is migrated too.
	 *
	 * @dataProvider welcome_states
	 * @param array<string, mixed> $settings
	 * @param string|false         $welcome
	 */
	public function test_welcome_only_where_earlier_prices_were_stored(array $settings, $welcome): void
	{
		PricingCalendarFixture::legacy($settings);

		$this->assertTrue(PricingCalendarMigration::run());

		$this->assertSame($welcome, get_option(PricingCalendarMigration::WELCOME_OPTION));
	}

	public function test_run_is_idempotent(): void
	{
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values']);
		$this->assertTrue(PricingCalendarMigration::run());
		$raw = self::db_raw();
		$this->assertSame('disabled', get_option(PricingCalendarMigration::WELCOME_OPTION));

		// The legacy settings change after the migration: a second run must
		// not rebuild, rewrite or touch the calendar.
		$settings                                  = (array) get_option('mhmrentiva_settings', array());
		$settings['mhmrentiva_vehicle_base_price'] = '3';
		update_option('mhmrentiva_settings', $settings);
		self::new_request();

		global $wpdb;
		$this->assertTrue(PricingCalendarMigration::run());
		$queries = $wpdb->num_queries;
		$this->assertTrue(PricingCalendarMigration::run());
		PricingCalendarMigration::maybe_run();
		$this->assertSame($queries, $wpdb->num_queries, 'A migrated site only reads the (cached) flag.');
		$this->assertSame($raw, self::db_raw());
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
	}

	public function test_run_does_not_overwrite_existing_calendar(): void
	{
		// Destination state: the option exists, the flag does not.
		$saved            = PricingCalendarFixture::neutral();
		$saved['enabled'] = true;
		PricingCalendarFixture::set($saved);
		delete_option(PricingCalendarStore::FLAG);
		$raw = self::db_raw();
		self::new_request();

		$this->assertTrue(PricingCalendarMigration::run());

		$this->assertSame($raw, self::db_raw(), 'The stored calendar is kept byte for byte.');
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertFalse(get_option(PricingCalendarMigration::WELCOME_OPTION), 'Nothing was migrated, so no welcome.');
	}

	public function test_run_leaves_a_corrupt_existing_row_unflagged(): void
	{
		// Destination state: a row exists without the flag and is not a calendar.
		delete_option(PricingCalendarStore::FLAG);
		add_option(PricingCalendarStore::OPTION, 'not a calendar', '', 'no');
		self::new_request();

		$this->assertFalse(PricingCalendarMigration::run());
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$this->assertSame('not a calendar', self::db_raw(), 'Never overwritten.');
	}

	public function test_flag_written_only_after_verified_target(): void
	{
		global $wpdb;
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values']);

		// (a) The read-back is corrupt: PricingUnavailable is an error, not a throw.
		$swap     = self::corrupt_read_back("'garbage'");
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $swap);
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'corrupt read-back: no flag');
		$this->assertFalse(get_option(PricingCalendarMigration::WELCOME_OPTION));

		// (b) The read-back is a calendar, but not the one built.
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values']);
		self::new_request();
		$other                    = PricingCalendarMigration::build_from_legacy();
		$other['base_multiplier'] = 9.0;
		$swap                     = self::corrupt_read_back("'" . esc_sql(serialize($other)) . "'");
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			remove_filter('query', $swap);
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'different read-back: no flag');

		// (c) The insert fails: no flag, nothing stored.
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values']);
		self::new_request();
		$attempts = 0;
		$break    = self::break_calendar_insert($attempts);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
		$this->assertSame(1, $attempts);
		$this->assertNull(self::db_raw());
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'insert error: no flag');
	}

	public function test_duplicate_key_without_a_row_writes_no_flag(): void
	{
		global $wpdb;
		PricingCalendarFixture::legacy(array());
		// The insert reports 1062 but no calendar row exists afterwards.
		$dup = static function (string $query) use ($wpdb): string {
			if (0 === strpos($query, 'INSERT INTO ') && false !== strpos($query, "'" . PricingCalendarStore::OPTION . "'")) {
				return "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('siteurl', 'x', 'yes')";
			}
			return $query;
		};
		add_filter('query', $dup);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $dup);
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'Never a flag without a calendar.');
	}

	public function test_flag_without_option_is_left_alone(): void
	{
		// Destination state: migrated, then the option was lost. The run must
		// not rebuild from legacy settings (spec §6.7: explicit default).
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values']);
		update_option(PricingCalendarStore::FLAG, '1', false);
		self::new_request();

		$this->assertTrue(PricingCalendarMigration::run());
		PricingCalendarMigration::maybe_run();
		$this->assertNull(self::db_raw());
		$this->assertSame(PricingCalendar::explicit_default(), PricingCalendar::current());
	}

	public function test_adapter_equals_migrated_output(): void
	{
		foreach (array( 'unsaved site' => array() ) + LegacyPricingScenarios::all() as $name => $settings) {
			foreach (array( '1', '0' ) as $switch) {
				PricingCalendarFixture::legacy($settings + array( 'mhmrentiva_vehicle_seasonal_pricing' => $switch ));
				self::new_request();
				$adapter = PricingCalendar::current();

				$this->assertTrue(PricingCalendarMigration::run(), "Run {$name}");
				self::new_request();

				$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
				$this->assertSame($adapter, PricingCalendar::current(), "Adapter = migrated, {$name}, switch {$switch}");
			}
		}
	}

	public function test_run_drops_the_resolved_calendar(): void
	{
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => '1.5' ));
		self::new_request();
		PricingCalendar::current();
		$generation = PricingCalendarStore::generation();

		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertGreaterThan($generation, PricingCalendarStore::generation());
	}

	public function test_timezone_notice_only_when_php_default_is_not_utc(): void
	{
		$before = date_default_timezone_get();

		PricingCalendarFixture::legacy(array());
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertFalse(get_option(PricingCalendarMigration::TZ_NOTICE), 'UTC: no notice');

		PricingCalendarFixture::legacy(array());
		self::new_request();
		date_default_timezone_set('Europe/Madrid'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- the state spec §6.8 is about.
		try {
			$this->assertTrue(PricingCalendarMigration::run());
		} finally {
			date_default_timezone_set($before); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- restore.
		}
		$this->assertSame('1', get_option(PricingCalendarMigration::TZ_NOTICE));

		// Already shown: a later run does not raise it again.
		update_option(PricingCalendarMigration::TZ_NOTICE, 'shown', false);
		PricingCalendarFixture::legacy(array());
		self::new_request();
		date_default_timezone_set('Europe/Madrid'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- as above.
		try {
			$this->assertTrue(PricingCalendarMigration::run());
		} finally {
			date_default_timezone_set($before); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- restore.
		}
		$this->assertSame('shown', get_option(PricingCalendarMigration::TZ_NOTICE));
	}

	public function test_db_version_bumped_to_4_11_0(): void
	{
		$this->assertSame('4.11.0', ( new \ReflectionClassConstant(DatabaseMigrator::class, 'CURRENT_VERSION') )->getValue());

		PricingCalendarFixture::legacy(array());
		update_option('mhmrentiva_db_version', '4.10.0');
		DatabaseMigrator::run_migrations();

		$this->assertSame('4.11.0', get_option('mhmrentiva_db_version'));
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG), 'The 4.11.0 body runs the pricing migration.');
		$this->assertNotNull(self::db_raw());
	}

	public function test_pricing_migration_runs_when_booking_ts_not_done(): void
	{
		// The 4.8.0 rebuild never finishes in this run (its done flag cannot be written).
		$hold = static fn($value, $old) => $old;
		add_filter('pre_update_option_' . DatabaseMigrator::BOOKING_TS_DONE_OPTION, $hold, 10, 2);
		delete_option(DatabaseMigrator::BOOKING_TS_DONE_OPTION);
		PricingCalendarFixture::legacy(array());
		update_option('mhmrentiva_db_version', '4.10.0');

		try {
			DatabaseMigrator::run_migrations();
		} finally {
			remove_filter('pre_update_option_' . DatabaseMigrator::BOOKING_TS_DONE_OPTION, $hold, 10);
		}

		$this->assertFalse(get_option(DatabaseMigrator::BOOKING_TS_DONE_OPTION), 'Premise: booking_ts_done() is false.');
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertSame('4.11.0', get_option('mhmrentiva_db_version'));
	}

	public function test_failed_run_stamps_db_and_retries_on_admin_init(): void
	{
		global $wpdb;
		PricingCalendarFixture::legacy(LegacyPricingScenarios::all()['stored custom values'] + array( 'mhmrentiva_vehicle_seasonal_pricing' => '1' ));
		update_option('mhmrentiva_db_version', '4.10.0');
		self::new_request();

		$attempts = 0;
		$break    = self::break_calendar_insert($attempts);
		$suppress = $wpdb->suppress_errors(true);
		try {
			DatabaseMigrator::run_migrations();
			$this->assertSame(1, $attempts, 'The body tried once.');

			// Same request: the retry lane does not try again.
			set_current_screen('dashboard');
			PricingCalendarMigration::maybe_run_from_hook();
			PricingCalendarMigration::maybe_run();
			$this->assertSame(1, $attempts, 'At most one attempt per request.');

			// Next request, still failing: one more attempt, still no flag.
			self::new_request();
			PricingCalendarMigration::maybe_run_from_hook();
			PricingCalendarMigration::maybe_run_from_hook();
			$this->assertSame(2, $attempts);
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}

		$this->assertSame('4.11.0', get_option('mhmrentiva_db_version'), 'A failed pricing run does not hold the stamp (D12).');
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$this->assertNull(self::db_raw());
		// Ruling R-a: until the flag lands, prices come from the adapter.
		self::new_request();
		$this->assertSame(PricingCalendarMigration::build_from_legacy(), PricingCalendar::current());

		// The failure is gone: the next admin page load completes the migration.
		self::new_request();
		set_current_screen('dashboard');
		PricingCalendarMigration::maybe_run_from_hook();
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertSame(serialize(PricingCalendarMigration::build_from_legacy()), self::db_raw());
	}

	public function test_retry_lane_waits_for_the_4_11_0_body_and_ignores_anonymous_requests(): void
	{
		PricingCalendarFixture::legacy(array());

		// Before the body ran (stamp behind): the legacy settings may still sit
		// under their pre-6.0.0 names, so the lane must not build from them.
		update_option('mhmrentiva_db_version', '4.10.0');
		self::new_request();
		set_current_screen('dashboard');
		PricingCalendarMigration::maybe_run_from_hook();
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'Stamp behind: no run.');

		// Stamped, but an admin-ajax request (reachable anonymously).
		update_option('mhmrentiva_db_version', '4.11.0');
		self::new_request();
		add_filter('wp_doing_ajax', '__return_true');
		try {
			PricingCalendarMigration::maybe_run_from_hook();
		} finally {
			remove_filter('wp_doing_ajax', '__return_true');
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG), 'AJAX: no run.');

		self::new_request();
		PricingCalendarMigration::maybe_run_from_hook();
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
	}

	public function test_plugin_registers_the_retry_lane_and_the_notices(): void
	{
		$path = defined('MHMRENTIVA_PLUGIN_DIR') ? constant('MHMRENTIVA_PLUGIN_DIR') . 'src/Plugin.php' : dirname(__DIR__, 2) . '/src/Plugin.php';
		$src  = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- source probe.

		$this->assertMatchesRegularExpression(
			"/add_action\(\s*'admin_init',\s*array\(\s*Admin\\\\Booking\\\\Pricing\\\\PricingCalendarMigration::class,\s*'maybe_run_from_hook'\s*\)/",
			$src
		);
		$this->assertStringContainsString('PricingCalendarNotices::register()', $src);
	}

	private const FAILURE_LOG = 'Pricing calendar migration did not finish';

	/**
	 * Failure log entries whose context names $reason.
	 *
	 * @return list<\WP_Post>
	 */
	private static function failure_logs(string $reason): array
	{
		$logs = get_posts(array(
			'post_type'      => LogPostType::TYPE,
			'post_status'    => 'any',
			'posts_per_page' => 100,
		));
		return array_values(array_filter(
			$logs,
			static fn (\WP_Post $p): bool => str_contains($p->post_title, self::FAILURE_LOG) && str_contains($p->post_content, '"reason": "' . $reason . '"')
		));
	}

	private static function all_failure_logs(): int
	{
		$logs = get_posts(array(
			'post_type'      => LogPostType::TYPE,
			'post_status'    => 'any',
			'posts_per_page' => 100,
		));
		return count(array_filter($logs, static fn (\WP_Post $p): bool => str_contains($p->post_title, self::FAILURE_LOG)));
	}

	public function test_each_failed_branch_logs_once_with_its_reason(): void
	{
		global $wpdb;
		$suppress = $wpdb->suppress_errors(true);
		try {
			// insert_error
			PricingCalendarFixture::legacy(array());
			self::new_request();
			$attempts = 0;
			$break    = self::break_calendar_insert($attempts);
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('query', $break);
			$this->assertCount(1, self::failure_logs('insert_error'));

			// read_back_mismatch
			PricingCalendarFixture::legacy(array());
			self::new_request();
			$other                    = PricingCalendarMigration::build_from_legacy();
			$other['base_multiplier'] = 9.0;
			$swap                     = self::corrupt_read_back("'" . esc_sql(serialize($other)) . "'");
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('query', $swap);
			$this->assertCount(1, self::failure_logs('read_back_mismatch'));

			// read_corrupt on the read-back
			PricingCalendarFixture::legacy(array());
			self::new_request();
			$swap = self::corrupt_read_back("'garbage'");
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('query', $swap);
			$this->assertCount(1, self::failure_logs('read_corrupt'));

			// read_corrupt on an existing row (destination read first)
			PricingCalendarFixture::legacy(array());
			add_option(PricingCalendarStore::OPTION, 'not a calendar', '', 'no');
			self::new_request();
			self::end_log_throttle();
			$this->assertFalse(PricingCalendarMigration::run());
			$this->assertCount(2, self::failure_logs('read_corrupt'));

			// read_back_missing (1062 reported, no row behind it)
			PricingCalendarFixture::legacy(array());
			self::new_request();
			$dup = static function (string $query) use ($wpdb): string {
				if (0 === strpos($query, 'INSERT INTO ') && false !== strpos($query, "'" . PricingCalendarStore::OPTION . "'")) {
					return "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('siteurl', 'x', 'yes')";
				}
				return $query;
			};
			add_filter('query', $dup);
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('query', $dup);
			$this->assertCount(1, self::failure_logs('read_back_missing'));

			// flag_write_failed
			PricingCalendarFixture::legacy(array());
			self::new_request();
			$hold = static fn($value, $old) => $old;
			add_filter('pre_update_option_' . PricingCalendarStore::FLAG, $hold, 10, 2);
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('pre_update_option_' . PricingCalendarStore::FLAG, $hold, 10);
			$this->assertCount(1, self::failure_logs('flag_write_failed'));
		} finally {
			$wpdb->suppress_errors($suppress);
		}

		$this->assertSame(6, self::all_failure_logs(), 'One entry per failed attempt, nothing else.');

		// A successful run logs nothing.
		PricingCalendarFixture::legacy(array());
		self::new_request();
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertSame(6, self::all_failure_logs());
	}

	public function test_a_throwable_never_escapes_the_run_the_body_or_admin_init(): void
	{
		// \Error from inside the insert.
		$throw_on_insert = static function (string $query): string {
			if (0 === strpos($query, 'INSERT INTO ') && false !== strpos($query, "'" . PricingCalendarStore::OPTION . "'")) {
				throw new \Error('boom on insert');
			}
			return $query;
		};
		PricingCalendarFixture::legacy(array());
		self::new_request();
		add_filter('query', $throw_on_insert);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			remove_filter('query', $throw_on_insert);
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$logs = self::failure_logs('exception');
		$this->assertCount(1, $logs);
		$this->assertStringContainsString('boom on insert', $logs[0]->post_content);

		// \RuntimeException from a settings/option read before anything is written.
		$throw_on_flag = static function () {
			throw new \RuntimeException('boom on flag read');
		};
		self::new_request();
		add_filter('pre_option_' . PricingCalendarStore::FLAG, $throw_on_flag);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			remove_filter('pre_option_' . PricingCalendarStore::FLAG, $throw_on_flag);
		}
		$this->assertCount(2, self::failure_logs('exception'));

		// The migrator body: the throwable does not cost the stamp.
		update_option('mhmrentiva_db_version', '4.10.0');
		self::new_request();
		add_filter('query', $throw_on_insert);
		try {
			DatabaseMigrator::run_migrations();
			$this->assertSame('4.11.0', get_option('mhmrentiva_db_version'), 'The body still stamps 4.11.0.');

			// The admin_init lane, next request: no throw, still no flag.
			self::new_request();
			set_current_screen('dashboard');
			PricingCalendarMigration::maybe_run_from_hook();
		} finally {
			remove_filter('query', $throw_on_insert);
		}
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$this->assertCount(2, self::failure_logs('exception'), 'Both attempts repeat a failure already logged minutes ago.');

		// Cleared: the lane completes.
		self::new_request();
		PricingCalendarMigration::maybe_run_from_hook();
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
	}

	/**
	 * A corrupt row fails on every admin page load: one entry per reason in
	 * 15 minutes, and another reason is logged at once.
	 */
	public function test_repeated_failure_is_logged_once_per_throttle_window(): void
	{
		PricingCalendarFixture::legacy(array());
		add_option(PricingCalendarStore::OPTION, 'not a calendar', '', 'no');
		foreach (array( 1, 2, 3 ) as $page_load) {
			self::new_request();
			$this->assertFalse(PricingCalendarMigration::run(), 'Load ' . $page_load);
		}
		$this->assertCount(1, self::failure_logs('read_corrupt'));

		// Another reason inside the same window.
		delete_option(PricingCalendarStore::OPTION);
		self::new_request();
		$suppress = $GLOBALS['wpdb']->suppress_errors(true);
		$attempts = 0;
		$break    = self::break_calendar_insert($attempts);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			remove_filter('query', $break);
			$GLOBALS['wpdb']->suppress_errors($suppress);
		}
		$this->assertCount(1, self::failure_logs('insert_error'));

		// Two different exceptions are two reasons.
		foreach (array( 'first cause', 'second cause' ) as $cause) {
			$throw = static function () use ($cause): void {
				throw new \RuntimeException($cause);
			};
			self::new_request();
			add_filter('pre_option_' . PricingCalendarStore::FLAG, $throw);
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('pre_option_' . PricingCalendarStore::FLAG, $throw);
		}
		$this->assertCount(2, self::failure_logs('exception'));

		// The window ends: logged again.
		add_option(PricingCalendarStore::OPTION, 'not a calendar', '', 'no');
		self::new_request();
		self::end_log_throttle();
		$this->assertFalse(PricingCalendarMigration::run());
		$this->assertCount(2, self::failure_logs('read_corrupt'));
	}

	/**
	 * The plugin logger answers 0 when it stored nothing; the failure then
	 * goes to error_log.
	 */
	public function test_failure_reaches_error_log_when_the_logger_stores_nothing(): void
	{
		PricingCalendarFixture::legacy(array());
		add_option(PricingCalendarStore::OPTION, 'not a calendar', '', 'no');
		self::new_request();

		$file = (string) tempnam(sys_get_temp_dir(), 'mhmrentiva-log');
		$old  = (string) ini_get('error_log');
		ini_set('error_log', $file); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test captures the fallback line.
		// wp_insert_post() then refuses the log entry.
		add_filter('wp_insert_post_empty_content', '__return_true');
		try {
			$this->assertFalse(PricingCalendarMigration::run());
			$logged = (string) file_get_contents($file);
		} finally {
			remove_filter('wp_insert_post_empty_content', '__return_true');
			ini_set('error_log', $old); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restore.
			unlink($file);
		}

		$this->assertSame(0, self::all_failure_logs());
		$this->assertSame(1, substr_count($logged, 'pricing calendar migration did not finish'));
		$this->assertStringContainsString('read_corrupt', $logged);
	}

	// --- the legacy source must really have been read -------------------------

	/**
	 * A 6.6.2 site with a 1.5 weekend whose settings are not autoloaded, so
	 * every uncached read is a query of its own. Starts a new "request".
	 */
	private static function legacy_source_uncached(): void
	{
		global $wpdb;
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_weekend_multiplier' => 1.5 ));
		$wpdb->update($wpdb->options, array( 'autoload' => 'no' ), array( 'option_name' => SettingsCore::OPTION_NAME ));
		self::forget_source();
		self::new_request();
	}

	private static function forget_source(): void
	{
		foreach (array( SettingsCore::OPTION_NAME, 'alloptions', 'notoptions' ) as $key) {
			wp_cache_delete($key, 'options');
		}
	}

	/**
	 * Make the reads of the settings row fail, letting the first $healthy pass.
	 */
	private static function break_source_read(int $healthy = 0): callable
	{
		$break = static function (string $query) use (&$healthy): string {
			if (0 === strpos($query, 'SELECT option_value FROM ') && false !== strpos($query, "'" . SettingsCore::OPTION_NAME . "'") && --$healthy < 0) {
				return 'SELECT option_value FROM mhmrentiva_no_such_table';
			}
			return $query;
		};
		add_filter('query', $break);
		return $break;
	}

	/**
	 * One run() that must fail for $reason and store nothing; the next one,
	 * with a healthy database, must migrate the stored values.
	 */
	private function assert_source_failure_then_real_values(int $healthy, string $reason): void
	{
		global $wpdb;
		$break    = self::break_source_read($healthy);
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
		}
		$this->assertNull(self::db_raw(), 'No calendar from settings that were not read.');
		$this->assertFalse(get_option(PricingCalendarStore::FLAG));
		$this->assertCount(1, self::failure_logs($reason));

		self::new_request();
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertSame(1.5, PricingCalendarStore::read()['data']['weekdays']['6']);
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
	}

	public function test_failed_source_read_stores_nothing_and_retries(): void
	{
		self::legacy_source_uncached();
		$this->assert_source_failure_then_real_values(0, 'source_read_error');
	}

	public function test_failed_second_source_read_is_a_mismatch(): void
	{
		self::legacy_source_uncached();
		$this->assert_source_failure_then_real_values(1, 'source_mismatch');
	}

	/** An earlier failed read leaves "no such option" in the cache. */
	public function test_cached_absence_of_the_source_is_not_trusted(): void
	{
		self::legacy_source_uncached();
		wp_cache_set('notoptions', array( SettingsCore::OPTION_NAME => true ), 'options');

		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertSame(1.5, PricingCalendarStore::read()['data']['weekdays']['6']);
	}

	/**
	 * No row, or a row that is not an array: the defaults, as 6.6.2 priced.
	 *
	 * @dataProvider sources_without_settings
	 */
	public function test_source_without_settings_migrates_the_defaults(?string $raw): void
	{
		global $wpdb;
		PricingCalendarFixture::legacy(array());
		if (null === $raw) {
			delete_option(SettingsCore::OPTION_NAME);
		} else {
			$wpdb->update($wpdb->options, array( 'option_value' => $raw ), array( 'option_name' => SettingsCore::OPTION_NAME ));
		}
		self::forget_source();
		self::new_request();

		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertSame(PricingCalendarFixture::default_seasons(false), PricingCalendarStore::read()['data']);
		$this->assertSame(0, self::all_failure_logs());
	}

	/**
	 * @return array<string, array{0: ?string}>
	 */
	public function sources_without_settings(): array
	{
		return array(
			'absent row'       => array( null ),
			'truncated row'    => array( 'a:1:{s:3:"abc' ),
			'a plain string'   => array( 'not settings' ),
			'serialized false' => array( 'b:0;' ),
		);
	}

	/**
	 * A filter changes what get_option() returns on purpose: it does not hold
	 * the migration back, but a failed read still does.
	 *
	 * @dataProvider source_filters
	 */
	public function test_filtered_source_migrates_the_filtered_values(string $hook): void
	{
		global $wpdb;
		self::legacy_source_uncached();
		$filter = static fn($value, $option) => SettingsCore::OPTION_NAME === $option ? array( 'mhmrentiva_vehicle_weekend_multiplier' => 1.7 ) : $value;
		add_filter($hook, $filter, 10, 2);
		$break    = self::break_source_read();
		$suppress = $wpdb->suppress_errors(true);
		try {
			$this->assertFalse(PricingCalendarMigration::run());
			remove_filter('query', $break);
			$this->assertNull(self::db_raw());
			$this->assertCount(1, self::failure_logs('source_read_error'));

			self::new_request();
			$this->assertTrue(PricingCalendarMigration::run());
		} finally {
			$wpdb->suppress_errors($suppress);
			remove_filter('query', $break);
			remove_filter($hook, $filter);
		}
		$this->assertSame(1.7, PricingCalendarStore::read()['data']['weekdays']['6']);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function source_filters(): array
	{
		return array(
			'pre_option' => array( 'pre_option_' . SettingsCore::OPTION_NAME ),
			'option'     => array( 'option_' . SettingsCore::OPTION_NAME ),
			'generic'    => array( 'pre_option' ),
		);
	}

	/** With a filter the values are not compared, but the second read must still succeed. */
	public function test_failed_second_source_read_with_a_filter_is_a_mismatch(): void
	{
		self::legacy_source_uncached();
		$filter = static fn($value) => $value;
		add_filter('option_' . SettingsCore::OPTION_NAME, $filter);
		try {
			$this->assert_source_failure_then_real_values(1, 'source_mismatch');
		} finally {
			remove_filter('option_' . SettingsCore::OPTION_NAME, $filter);
		}
	}

	private static function end_log_throttle(): void
	{
		global $wpdb;
		$names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_' . PricingUnavailable::LOG_THROTTLE_PREFIX) . '%'));
		foreach ($names as $name) {
			delete_transient(substr($name, strlen('_transient_')));
		}
	}

	private static function reset_settings_defaults_cache(): void
	{
		$property = new \ReflectionProperty(SettingsCore::class, 'defaults_cache');
		$property->setAccessible(true);
		$property->setValue(null, null);
	}

	/**
	 * An object cache that cannot delete: when it fails on the settings row the
	 * run stops before anything is written; when it fails only after the
	 * calendar is stored, the run finishes as if nothing had happened.
	 */
	public function test_run_with_an_object_cache_that_throws(): void
	{
		global $wp_object_cache;
		$before = $wp_object_cache;
		$cache  = static fn(?string $only) => new class( $only ) extends \WP_Object_Cache {
			private ?string $only;
			public function __construct(?string $only)
			{
				parent::__construct();
				$this->only = $only;
			}
			public function delete($key, $group = 'default', $deprecated = false) {
				if (null === $this->only || $key === $this->only) {
					throw new \RuntimeException('object cache is down');
				}
				return parent::delete($key, $group);
			}
		};
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_base_price' => 1.15 ));

		try {
			$wp_object_cache = $cache(null);
			$this->assertFalse(PricingCalendarMigration::run());
			$this->assertNull(PricingCalendarStore::read_raw(PricingCalendarStore::OPTION));

			$wp_object_cache = $cache(PricingCalendarStore::OPTION);
			$this->assertTrue(PricingCalendarMigration::run());
		} finally {
			$wp_object_cache = $before;
		}
		wp_cache_flush();

		$this->assertSame(serialize(PricingCalendarMigration::build_from_legacy()), PricingCalendarStore::read_raw(PricingCalendarStore::OPTION));
		$this->assertSame('1', get_option(PricingCalendarStore::FLAG));
		$this->assertSame('disabled', get_option(PricingCalendarMigration::WELCOME_OPTION));
	}
}
