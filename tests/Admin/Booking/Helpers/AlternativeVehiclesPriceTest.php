<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Booking\Pricing\RentalPricing;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * K3 spec §9: an alternative vehicle's total is the rental price the
 * booking would charge (RentalPricing::quote), not daily price x days.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\Util::get_alternative_vehicles
 */
final class AlternativeVehiclesPriceTest extends WP_UnitTestCase
{
	public function tearDown(): void
	{
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		parent::tearDown();
	}

	private function vehicle(string $daily): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_price_per_day', $daily);
		return $id;
	}

	public function test_alternative_vehicles_total_uses_quote(): void
	{
		$calendar                    = PricingCalendarFixture::neutral();
		$calendar['enabled']         = true;
		$calendar['base_multiplier'] = 1.15;
		$calendar['periods']         = array(
			array( 'id' => 'p_0000aaaa', 'kind' => 'range', 'name' => 'Summer', 'start' => '06-01', 'end' => '08-31', 'multiplier' => 1.3 ),
		);
		PricingCalendarFixture::set($calendar);

		$original    = $this->vehicle('1000');
		$alternative = $this->vehicle('1000');

		// Tuesday 2027-07-13 10:00 to Thursday 10:00: two summer weekdays.
		$offered = Util::get_alternative_vehicles($original, '2027-07-13', '10:00', '2027-07-15', '10:00', 5);
		$row     = null;
		foreach ($offered as $candidate) {
			if ((int) $candidate['id'] === $alternative) {
				$row = $candidate;
			}
		}

		$this->assertNotNull($row, 'The free vehicle is offered.');
		$expected = RentalPricing::quote($alternative, SiteTime::instant('2027-07-13', '10:00'), SiteTime::instant('2027-07-15', '10:00'))->rental_amount;
		$this->assertEqualsWithDelta(2990.0, $expected, 0.001, '1000 x 1.15 x 1.3 x 2.');
		$this->assertSame((int) round($expected * 100), (int) round((float) $row['total_price'] * 100));
	}
}
