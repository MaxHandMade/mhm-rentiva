<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;
use MHMRentiva\Tests\Support\ForgetsMigrationLock;
use WP_UnitTestCase;

/**
 * "One-page booking" on the Payment tab: on for a site that installs the
 * plugin for the first time, off for a site that already runs it.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking::enabled
 */
final class OnePageBookingSettingTest extends WP_UnitTestCase
{
	use ForgetsMigrationLock;

	private const KEY = 'mhmrentiva_one_page_booking';

	public function setUp(): void
	{
		parent::setUp();
		// prefix-rename:ignore-start (old names on purpose: a site from before 6.0)
		foreach (array( 'mhmrentiva_plugin_version', 'mhmrentiva_db_version', 'mhmrentiva_settings', 'mhm_rentiva_settings', 'mhm_rentiva_plugin_version', 'mhm_rentiva_db_version' ) as $option) {
			// prefix-rename:ignore-end
			delete_option($option);
		}
		self::forget_migration_lock();
	}

	public function tearDown(): void
	{
		parent::tearDown();
		// activate() took them away; the test library does not bring them back.
		Vehicle::register_post_type();
		VehicleCategory::register_now();
		self::forget_migration_lock();
	}

	public function test_a_site_that_never_saved_it_is_off(): void
	{
		$this->assertSame('0', SettingsCore::get_defaults()[ self::KEY ] ?? null);
		$this->assertFalse(OnePageBooking::enabled());
	}

	public function test_a_first_installation_turns_it_on(): void
	{
		$this->activate();

		$this->assertTrue(OnePageBooking::enabled());
	}

	public function test_a_first_installation_turns_it_on_through_the_sanitizer(): void
	{
		// A new site of a network: the settings are registered by then.
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		$this->activate();

		$this->assertTrue(OnePageBooking::enabled());
	}

	/**
	 * @dataProvider traces
	 * @param callable():void $trace
	 */
	public function test_a_site_with_any_trace_of_the_plugin_stays_as_it_is(callable $trace): void
	{
		$trace();
		$this->activate();

		$this->assertFalse(OnePageBooking::enabled());
	}

	/** @return array<string, array{callable():void}> */
	public static function traces(): array
	{
		return array(
			'activated again'       => array( static fn() => update_option('mhmrentiva_plugin_version', '6.9.0') ),
			'schema version'        => array( static fn() => update_option('mhmrentiva_db_version', '4.11.0') ),
			'settings'              => array( static fn() => update_option('mhmrentiva_settings', array( 'mhmrentiva_currency' => 'EUR' )) ),
			// prefix-rename:ignore-start (old names on purpose: a site from before 6.0)
			'settings, before 6.0'  => array( static fn() => update_option('mhm_rentiva_settings', array( 'x' => 1 )) ),
			'version, before 6.0'   => array( static fn() => update_option('mhm_rentiva_plugin_version', '5.9.0') ),
			'a vehicle in the trash' => array( static fn() => wp_insert_post(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'trash', 'post_title' => 'Car' )) ),
			'only its bookings'     => array( static fn() => wp_insert_post(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish', 'post_title' => 'Booking' )) ),
			'a vehicle, before 6.0' => array( static fn() => wp_insert_post(array( 'post_type' => 'vehicle', 'post_status' => 'publish', 'post_title' => 'Car' )) ),
			// prefix-rename:ignore-end
		);
	}

	public function test_activating_again_keeps_the_owners_choice(): void
	{
		$this->activate();
		SettingsCore::set(self::KEY, '0');
		$this->activate();

		$this->assertFalse(OnePageBooking::enabled());
	}

	public function test_the_payment_tab_saves_it(): void
	{
		add_filter('sanitize_option_mhmrentiva_settings', array( SettingsSanitizer::class, 'sanitize' ));
		update_option('mhmrentiva_settings', array( 'current_active_tab' => 'payment', self::KEY => '1' ));
		$this->assertTrue(OnePageBooking::enabled());

		update_option('mhmrentiva_settings', array( 'current_active_tab' => 'payment', self::KEY => '0' ));
		$this->assertFalse(OnePageBooking::enabled());

		// Another tab does not touch it.
		update_option('mhmrentiva_settings', array( 'current_active_tab' => 'payment', self::KEY => '1' ));
		update_option('mhmrentiva_settings', array( 'current_active_tab' => 'frontend' ));
		$this->assertTrue(OnePageBooking::enabled());
	}

	private function activate(): void
	{
		// WordPress includes a plugin after init: its post types are not registered yet.
		unregister_post_type('mhmrentiva_vehicle');
		\mhmrentiva_single_site_activation(static fn(): bool => true, static fn(string $table): bool => true);
	}
}
