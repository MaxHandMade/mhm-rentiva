<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Core\Utilities\DatabaseMigrator;
use MHMRentiva\Admin\Core\Utilities\PrefixMigrationMap;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Services\SettingsService;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * No settings write may change the four price settings that moved to the
 * pricing calendar: the migration, a site it has not reached yet and a
 * downgrade to 6.6 all still read them.
 *
 * The option goes through the same sanitize callback the Settings screen
 * registers, and what is compared is the stored row, not a getter's answer (a
 * getter would hide a missing key behind its default).
 *
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 * @covers \MHMRentiva\Admin\Settings\Services\SettingsService::reset_defaults
 */
final class LegacyPricingSettingsSurviveTest extends WP_UnitTestCase
{
	private const OPTION = 'mhmrentiva_settings';

	protected function setUp(): void
	{
		parent::setUp();
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
		// What register_setting() hooks on admin_init.
		add_filter('sanitize_option_' . self::OPTION, array( SettingsSanitizer::class, 'sanitize' ));
	}

	/**
	 * The stored row's price settings, serialized: absent keys stay visible.
	 */
	private static function stored_pricing(): string
	{
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The row itself is the subject.
		$row    = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION));
		$stored = (array) maybe_unserialize( (string) $row);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test comparison.
		return serialize(array_intersect_key($stored, array_flip(PricingCalendarFixture::LEGACY_KEYS)));
	}

	/**
	 * Values no default and no clamp would produce.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function stored_settings(): array
	{
		return array(
			'saved by 6.6'      => array(
				array(
					'mhmrentiva_vehicle_base_price'         => 1.15,
					'mhmrentiva_vehicle_weekend_multiplier' => 1.35,
					'mhmrentiva_vehicle_seasonal_pricing'   => '1',
					'vehicle_pricing'                       => array(
						'seasonal_multipliers' => array(
							'summer' => array(
								'name'       => 'Yaz',
								'months'     => array( '6', '7' ),
								'multiplier' => 6.5,
							),
						),
					),
				),
			),
			'never saved'       => array( array() ),
			'unusable seasons'  => array( array( 'vehicle_pricing' => 'not-an-array' ) ),
			// Text the sanitizers would trim, and nulls they would replace.
			'edited by hand'    => array(
				array(
					'mhmrentiva_vehicle_base_price'       => ' 1.15 ',
					'mhmrentiva_vehicle_seasonal_pricing' => null,
					'vehicle_pricing'                     => array(
						'seasonal_multipliers' => array(
							'spring' => null,
							'summer' => array(
								'months'     => array( 6 ),
								'multiplier' => null,
							),
						),
					),
				),
			),
			'no seasonal block' => array( array( 'vehicle_pricing' => array( 'currency_settings' => array( 'default_currency' => 'USD' ) ) ) ),
		);
	}

	/**
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_vehicle_tab_save_does_not_touch_base_or_switch(array $pricing): void
	{
		$this->store($pricing);
		$before = self::stored_pricing();

		update_option(
			self::OPTION,
			array(
				'current_active_tab'                 => 'vehicle',
				'mhmrentiva_vehicle_min_rental_days' => '3',
				'mhmrentiva_vehicle_allow_same_day'  => '0',
			)
		);

		$this->assertSame(3, get_option(self::OPTION)['mhmrentiva_vehicle_min_rental_days'], 'Control: the tab was saved.');
		$this->assertSame($before, self::stored_pricing());
	}

	/**
	 * A form opened before the update still posts the old fields.
	 */
	public function test_posted_base_weekend_and_switch_are_ignored(): void
	{
		$this->store(self::stored_settings()['saved by 6.6'][0]);
		$before = self::stored_pricing();

		update_option(
			self::OPTION,
			array(
				'current_active_tab'                    => 'vehicle',
				'mhmrentiva_vehicle_min_rental_days'    => '3',
				'mhmrentiva_vehicle_base_price'         => '9',
				'mhmrentiva_vehicle_weekend_multiplier' => '9',
				'mhmrentiva_vehicle_seasonal_pricing'   => '0',
			)
		);

		$this->assertSame(3, get_option(self::OPTION)['mhmrentiva_vehicle_min_rental_days'], 'Control: the tab was saved.');
		$this->assertSame($before, self::stored_pricing());
	}

	/**
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_saves_of_the_other_tabs_do_not_touch_them(array $pricing): void
	{
		foreach (array( 'general', 'booking', 'email', 'payment', 'system', 'frontend', 'comments', 'addons', 'no-such-tab' ) as $tab) {
			$this->store($pricing);
			$before = self::stored_pricing();

			update_option(self::OPTION, array( 'current_active_tab' => $tab ));

			$this->assertSame($before, self::stored_pricing(), $tab);
		}
	}

	/**
	 * "Reset This Tab" resets what the tab shows; prices are not on it.
	 *
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_resetting_the_vehicle_tab_keeps_them(array $pricing): void
	{
		$this->store($pricing + array( 'mhmrentiva_vehicle_min_rental_days' => 7 ));
		$before = self::stored_pricing();

		$this->assertTrue(SettingsService::reset_defaults('vehicle'));

		$this->assertSame(1, (int) get_option(self::OPTION)['mhmrentiva_vehicle_min_rental_days'], 'Control: the tab was reset.');
		$this->assertSame($before, self::stored_pricing());
	}

	/**
	 * A writer that sends the whole array back (setup wizard, dark mode
	 * switch) turns other numbers into text, but not these.
	 *
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_a_programmatic_write_keeps_them(array $pricing): void
	{
		$this->store($pricing);
		$before = self::stored_pricing();

		$settings                         = get_option(self::OPTION);
		$settings['mhmrentiva_dark_mode'] = 'dark';
		update_option(self::OPTION, $settings);

		$this->assertSame('dark', get_option(self::OPTION)['mhmrentiva_dark_mode'], 'Control: the write landed.');
		$this->assertSame($before, self::stored_pricing());
	}

	/**
	 * A new value from such a writer is still sanitized.
	 */
	public function test_a_programmatic_write_of_a_new_value_is_sanitized(): void
	{
		$this->store(self::stored_settings()['saved by 6.6'][0]);

		$settings                                        = get_option(self::OPTION);
		$settings['mhmrentiva_vehicle_base_price']       = ' 2 <b>';
		$settings['mhmrentiva_vehicle_seasonal_pricing'] = new \stdClass();
		update_option(self::OPTION, $settings);

		$after = get_option(self::OPTION);
		$this->assertSame('2', $after['mhmrentiva_vehicle_base_price']);
		$this->assertSame('', $after['mhmrentiva_vehicle_seasonal_pricing']);
	}

	/**
	 * Once the calendar is written, nothing reads the seasons a form opened
	 * before the update posts; storing them would only change what a
	 * downgrade finds.
	 *
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_posted_seasons_are_ignored_after_the_migration(array $pricing): void
	{
		$this->store($pricing);
		$this->assertTrue(PricingCalendarMigration::run());
		$before = self::stored_pricing();

		update_option(
			self::OPTION,
			array(
				'current_active_tab'                 => 'vehicle',
				'mhmrentiva_vehicle_min_rental_days' => '3',
				'vehicle_pricing'                    => array( 'seasonal_multipliers' => array( 'summer' => array( 'multiplier' => '2.75' ) ) ),
			)
		);

		$this->assertSame(3, get_option(self::OPTION)['mhmrentiva_vehicle_min_rental_days'], 'Control: the tab was saved.');
		$this->assertSame($before, self::stored_pricing());
	}

	/**
	 * The option rename of the 6.0.0 step can run on admin_init, after the
	 * sanitizer is registered and with no stored row to compare with. The
	 * pricing migration follows in the same step, so a key lost here would be
	 * a price changed for good.
	 */
	public function test_the_option_rename_keeps_them_with_the_sanitizer_attached(): void
	{
		global $wpdb;
		$this->store(self::stored_settings()['saved by 6.6'][0]);
		$before   = self::stored_pricing();
		$calendar = PricingCalendarMigration::build_from_legacy();
		$old_name = array_search(self::OPTION, PrefixMigrationMap::OPTIONS, true);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Put the row under its old name.
		$wpdb->update($wpdb->options, array( 'option_name' => $old_name ), array( 'option_name' => self::OPTION ));
		wp_cache_flush();
		$this->assertFalse(get_option(self::OPTION), 'Control: only the old name is left.');
		$this->assertIsArray(get_option($old_name));

		$rename = new \ReflectionMethod(DatabaseMigrator::class, 'rename_options');
		$rename->setAccessible(true);
		$rename->invoke(null);

		$this->assertSame($before, self::stored_pricing());
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertSame($calendar, PricingCalendarStore::read()['data']);
	}

	/**
	 * Write the option as an older version left it, past the sanitizer.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function store(array $settings): void
	{
		remove_filter('sanitize_option_' . self::OPTION, array( SettingsSanitizer::class, 'sanitize' ));
		delete_option(self::OPTION);
		add_option(self::OPTION, $settings + array( 'mhmrentiva_dark_mode' => 'light' ));
		add_filter('sanitize_option_' . self::OPTION, array( SettingsSanitizer::class, 'sanitize' ));
	}
}
