<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarPage;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\VehicleManagementSettings;
use MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * The price fields of Settings > Vehicle Management moved to the Pricing
 * calendar. The engine no longer reads what they stored, so a field left here
 * would save a price nobody is charged; the section says where prices are set
 * instead.
 *
 * @covers \MHMRentiva\Admin\Settings\Groups\VehicleManagementSettings
 * @covers \MHMRentiva\Admin\Settings\Core\SettingsSanitizer
 */
final class VehicleTabSeasonalPricingFieldsTest extends WP_UnitTestCase
{
	private const CARRIED_OVER = 'Your values were carried over unchanged.';

	/** @var array<string, mixed> */
	private array $registry = array();

	protected function setUp(): void
	{
		parent::setUp();

		// Core's settings registries outlive a test: start empty, hand them back.
		foreach (array( 'wp_settings_sections', 'wp_settings_fields' ) as $name) {
			$this->registry[ $name ] = $GLOBALS[ $name ] ?? array();
			$GLOBALS[ $name ]        = array();
		}
		VehicleManagementSettings::register();
		$this->log_in_as('administrator');
	}

	protected function tearDown(): void
	{
		foreach ($this->registry as $name => $value) {
			$GLOBALS[ $name ] = $value;
		}
		parent::tearDown();
	}

	private function log_in_as(string $role): void
	{
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => $role )));
	}

	private function render_tab(): string
	{
		ob_start();
		VehicleManagementSettings::render_settings_section();
		return (string) ob_get_clean();
	}

	public function test_pricing_section_shows_notice_and_link(): void
	{
		$html = $this->render_tab();

		$this->assertStringContainsString('<h2>Vehicle Pricing Settings</h2>', $html);
		// `inline`: core moves any other notice below the page title.
		$this->assertStringContainsString('<div class="notice notice-info inline">', $html);
		$this->assertStringContainsString('<strong>Pricing settings have moved to the Pricing calendar.</strong>', $html);
		$this->assertStringContainsString('The base price multiplier, the weekday multipliers (the former weekend multiplier), seasons and special periods are now on one page.', $html);
		$this->assertStringContainsString(
			'<a href="' . esc_url(admin_url('admin.php?page=' . PricingCalendarPage::SLUG)) . '">Open the Pricing calendar →</a>',
			$html
		);
	}

	public function test_the_link_is_only_for_users_who_may_open_the_page(): void
	{
		$this->log_in_as('editor');
		$html = $this->render_tab();

		$this->assertStringContainsString('Pricing settings have moved to the Pricing calendar.', $html);
		$this->assertStringNotContainsString(PricingCalendarPage::SLUG, $html);
		$this->assertStringNotContainsString('Open the Pricing calendar', $html);
	}

	public function test_no_price_field_is_left_on_the_tab(): void
	{
		$html = $this->render_tab();

		foreach (PricingCalendarFixture::LEGACY_KEYS as $key) {
			$this->assertStringNotContainsString($key, $html);
		}
		$this->assertSame(array(), $GLOBALS['wp_settings_fields'][ SettingsCore::PAGE ][ VehicleManagementSettings::SECTION_PRICING ] ?? array());
		// Control: the tab's own fields are still drawn.
		$this->assertStringContainsString('mhmrentiva_settings[mhmrentiva_vehicle_min_rental_days]', $html);
	}

	/**
	 * Only true where the migration wrote the calendar from prices an earlier
	 * version had saved.
	 */
	public function test_carried_over_is_said_only_where_saved_prices_were_migrated(): void
	{
		$saved = array(
			'mhmrentiva_vehicle_base_price' => 1.15,
			'vehicle_pricing'               => VehiclePricingSettings::get_default_settings(),
		);

		PricingCalendarFixture::legacy($saved);
		$this->assertStringNotContainsString(self::CARRIED_OVER, $this->render_tab(), 'Not migrated yet.');

		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertStringContainsString(self::CARRIED_OVER, $this->render_tab(), 'Migrated from saved prices.');

		delete_option(PricingCalendarMigration::WELCOME_OPTION);
		$this->assertStringNotContainsString(self::CARRIED_OVER, $this->render_tab(), 'The manager has dismissed the message on the calendar.');
	}

	public function test_a_new_installation_is_not_told_that_values_were_carried_over(): void
	{
		PricingCalendarFixture::legacy(array());
		$this->assertTrue(PricingCalendarMigration::run());
		$this->assertNotFalse(get_option(PricingCalendarMigration::WELCOME_OPTION), 'Control: the migration ran here too.');

		$this->assertStringNotContainsString(self::CARRIED_OVER, $this->render_tab());
	}

	public function test_the_availability_section_says_it_does_not_change_the_price(): void
	{
		$this->assertStringContainsString('<p>Booking rules; they do not change the price.</p>', $this->render_tab());
	}

	/**
	 * The sanitizer still accepts the old season fields (a form opened before
	 * the update can post them): one season must not cost the others their
	 * months.
	 */
	public function test_saving_one_season_multiplier_does_not_corrupt_the_others_on_a_fresh_install(): void
	{
		update_option('mhmrentiva_settings', SettingsSanitizer::sanitize(array(
			'current_active_tab' => 'vehicle',
			'vehicle_pricing'    => array(
				'seasonal_multipliers' => array(
					'summer' => array( 'multiplier' => '2.75' ),
				),
			),
		)));

		$this->assertSame(1.0, VehiclePricingSettings::get_seasonal_multiplier_for_date('2026-04-10'));
		$this->assertSame(2.75, VehiclePricingSettings::get_seasonal_multiplier_for_date('2026-07-15'));
	}

	public function test_the_removed_field_renderers_stay_removed(): void
	{
		$this->assertFalse(method_exists(VehiclePricingSettings::class, 'render_settings_section'));
		$this->assertFalse(method_exists(VehicleManagementSettings::class, 'render_seasonal_multipliers_field'));
	}
}
