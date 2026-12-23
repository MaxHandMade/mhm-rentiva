<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Plugin;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * Saving the legacy pricing settings on a not-yet-migrated site, followed by a
 * quote in the same request.
 *
 * The engine resolves the pricing calendar once per request, and on a site the
 * migration has not reached that calendar is built from the legacy settings
 * (PricingCalendarMigration::build_from_legacy()). So a settings write must
 * drop the resolved copy, or the quote still uses the settings as they were.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendar
 * @covers \MHMRentiva\Plugin
 */
final class PricingCalendarSettingsWriteTest extends WP_UnitTestCase
{
	private const MONDAY = '2027-03-01 10:00:00 UTC';

	private int $vehicle_id;

	protected function setUp(): void
	{
		parent::setUp();
		$this->vehicle_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1000');

		// The plugin's own hooks are not registered in the suite. This is the
		// part of the boot that runs in every context, not only in wp-admin.
		$this->assertFalse(is_admin());
		$plugin = ( new \ReflectionClass(Plugin::class) )->newInstanceWithoutConstructor();
		$boot   = new \ReflectionMethod(Plugin::class, 'initialize_system_services');
		$boot->setAccessible(true);
		$boot->invoke($plugin);
	}

	public function test_a_settings_update_reprices_the_same_request(): void
	{
		PricingCalendarFixture::legacy(array(
			'mhmrentiva_vehicle_base_price'         => '1.0',
			'mhmrentiva_vehicle_weekend_multiplier' => '1.0',
		));
		$this->assertSame(100000, $this->price(), 'Base 1.0: 1000.00.');

		$settings                                  = get_option('mhmrentiva_settings', array());
		$settings['mhmrentiva_vehicle_base_price'] = '2.0';
		update_option('mhmrentiva_settings', $settings);

		$this->assertSame(200000, $this->price(), 'Base 2.0: 2000.00.');
	}

	/**
	 * The first save on a site without the option takes add_option()'s path.
	 */
	public function test_the_first_settings_save_reprices_the_same_request(): void
	{
		PricingCalendarFixture::legacy(array());
		delete_option('mhmrentiva_settings');
		$this->assertSame(100000, $this->price());

		update_option('mhmrentiva_settings', array( 'mhmrentiva_vehicle_base_price' => '2.0' ));

		$this->assertSame(200000, $this->price());
	}

	private function price(): int
	{
		return self::cents(RentalPricing::quote_for_days($this->vehicle_id, 1, (int) strtotime(self::MONDAY))->rental_amount);
	}

	private static function cents(float $amount): int
	{
		return (int) round($amount * 100);
	}
}
