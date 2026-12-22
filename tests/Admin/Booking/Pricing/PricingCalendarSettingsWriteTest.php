<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * What production does today when the legacy pricing settings are saved on a
 * not-yet-migrated site and a quote follows in the same request.
 *
 * The engine resolves the pricing calendar once per request; on a site the
 * migration has not reached, that calendar is built from the legacy settings
 * (PricingCalendarMigration::build_from_legacy()). Nothing drops the resolved
 * copy when those settings are written, so a quote later in the SAME request
 * still prices with the settings as they were. The next request reads them
 * afresh.
 *
 * Until K3 Task 2.8 the test bootstrap dropped the copy on every settings
 * write, which hid this. The limitation is pinned here instead.
 *
 * Carried to K3 PR 3: the settings save must call PricingCalendarStore::forget()
 * -- when it does, this test's middle assertion flips to the new
 * price and is updated with it.
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendar
 */
final class PricingCalendarSettingsWriteTest extends WP_UnitTestCase
{
	private const MONDAY = '2027-03-01 10:00:00 UTC';

	public function test_settings_write_without_forget_keeps_the_resolved_adapter_calendar(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '1000');

		// Not migrated: the adapter prices from these settings.
		PricingCalendarFixture::legacy(array(
			'mhmrentiva_vehicle_base_price'         => '1.0',
			'mhmrentiva_vehicle_weekend_multiplier' => '1.0',
		));
		$start = (int) strtotime(self::MONDAY);
		$this->assertSame(100000, self::cents(RentalPricing::quote_for_days($vehicle_id, 1, $start)->rental_amount), 'Base 1.0: 1000.00.');

		// A settings save in the same request, as the Settings screen does it: no forget().
		$settings                                  = get_option('mhmrentiva_settings', array());
		$settings['mhmrentiva_vehicle_base_price'] = '2.0';
		update_option('mhmrentiva_settings', $settings);

		$this->assertSame(
			100000,
			self::cents(RentalPricing::quote_for_days($vehicle_id, 1, $start)->rental_amount),
			'Same request: the resolved adapter calendar is stale and still prices base 1.0 (PR 3 carry: the settings save must call forget()).'
		);

		// The next request (or a forget()) reads the saved settings.
		PricingCalendarStore::forget();
		$this->assertSame(200000, self::cents(RentalPricing::quote_for_days($vehicle_id, 1, $start)->rental_amount), 'After forget(): base 2.0.');
	}

	private static function cents(float $amount): int
	{
		return (int) round($amount * 100);
	}
}
