<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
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
		$keys     = array_keys(array_intersect_key(get_option(self::OPTION), array_flip(PricingCalendarFixture::LEGACY_KEYS)));
		$calendar = PricingCalendarMigration::build_from_legacy();

		$this->assertTrue(SettingsService::reset_defaults('vehicle'));

		$after = get_option(self::OPTION);
		$this->assertSame(1, (int) $after['mhmrentiva_vehicle_min_rental_days'], 'Control: the tab was reset.');
		$this->assertSame($keys, array_keys(array_intersect_key($after, array_flip(PricingCalendarFixture::LEGACY_KEYS))));
		$this->assertSame($calendar, PricingCalendarMigration::build_from_legacy());
	}

	/**
	 * A writer that sends the whole array back (setup wizard, dark mode
	 * switch). Its text sanitizer may turn a number into the same number as
	 * text, as it does for every setting; the prices they describe stay.
	 *
	 * @dataProvider stored_settings
	 * @param array<string, mixed> $pricing
	 */
	public function test_a_programmatic_write_keeps_them(array $pricing): void
	{
		$this->store($pricing);
		$keys     = array_keys(array_intersect_key(get_option(self::OPTION), array_flip(PricingCalendarFixture::LEGACY_KEYS)));
		$calendar = PricingCalendarMigration::build_from_legacy();

		$settings                         = get_option(self::OPTION);
		$settings['mhmrentiva_dark_mode'] = 'dark';
		update_option(self::OPTION, $settings);

		$after = get_option(self::OPTION);
		$this->assertSame('dark', $after['mhmrentiva_dark_mode'], 'Control: the write landed.');
		$this->assertSame($keys, array_keys(array_intersect_key($after, array_flip(PricingCalendarFixture::LEGACY_KEYS))));
		$this->assertSame($calendar, PricingCalendarMigration::build_from_legacy());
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
