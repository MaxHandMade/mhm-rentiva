<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking;

use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * The new-booking screen on a site whose customers pay at pickup.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox
 */
final class ManualPickupScreenTest extends WP_UnitTestCase
{
	use RequestFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function html(): string
	{
		ob_start();
		ManualBookingMetaBox::render(self::factory()->post->create_and_get(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'auto-draft' )));

		return (string) ob_get_clean();
	}

	private function option(string $html, int $vehicle_id): string
	{
		$this->assertSame(1, preg_match('/<option value="' . $vehicle_id . '"[^>]*>/', $html, $found));

		return $found[0];
	}

	public function test_the_sites_own_vehicles_are_named_and_the_debt_has_its_place(): void
	{
		$this->mode_on();
		$html = $this->html();

		$this->assertStringContainsString('data-at-pickup="1"', $this->option($html, $this->site_vehicle));
		$this->assertStringNotContainsString('data-at-pickup', $this->option($html, $this->vendor_vehicle));
		$this->assertMatchesRegularExpression('/<div class="[^"]*mhm-at-pickup mhm-hidden"[^>]*>.*Due at pickup.*mhm-at-pickup-amount/s', $html);
	}

	public function test_nothing_of_it_is_printed_while_the_mode_is_off(): void
	{
		$this->mode_off();

		$this->assertStringNotContainsString('at-pickup', $this->html());
	}
}
