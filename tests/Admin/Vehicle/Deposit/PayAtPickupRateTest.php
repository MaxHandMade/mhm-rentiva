<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\Deposit;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Tests\Support\PickupFixtures;
use WP_UnitTestCase;

/**
 * @covers \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::resolve_rate
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::for_vehicle
 */
final class PayAtPickupRateTest extends WP_UnitTestCase
{
	use PickupFixtures;

	private int $site;
	private int $site_own;
	private int $vendor;
	private int $vendor_own;

	public function setUp(): void
	{
		parent::setUp();
		$this->use_pickup_settings();
		$this->pickup_settings['mhmrentiva_rental_deposit_rate'] = 35;
		$this->site       = $this->pickup_vehicle();
		$this->site_own   = $this->pickup_vehicle('Own rate');
		$this->vendor     = $this->pickup_vehicle('Vendor');
		$this->vendor_own = $this->pickup_vehicle('Vendor, own rate');
		update_post_meta($this->site_own, '_mhmrentiva_deposit', '40');
		update_post_meta($this->vendor_own, '_mhmrentiva_deposit', '40');
		$this->vendor_vehicles($this->vendor, $this->vendor_own);
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		parent::tearDown();
	}

	/** @return list<float> */
	private function rates(string $context = DepositCalculator::CONTEXT_RENTAL): array
	{
		return array_map(static fn (int $id): float => DepositCalculator::resolve_rate($id, $context), array( $this->site, $this->site_own, $this->vendor, $this->vendor_own ));
	}

	public function test_a_site_vehicle_owes_no_deposit_in_the_mode_even_with_its_own_rate(): void
	{
		$this->mode_on();
		$this->assertSame(array( 0.0, 0.0 ), array_slice($this->rates(), 0, 2));
	}

	public function test_a_vendor_vehicle_keeps_the_rate_it_had(): void
	{
		foreach (array( 'percentage', 'full_payment' ) as $type) {
			$this->pickup_settings['mhmrentiva_rental_deposit_type'] = $type;
			$before = array_slice($this->rates(), 2);
			$this->mode_on($type);
			$this->assertSame($before, array_slice($this->rates(), 2), $type);
		}
		$this->assertSame(array( 0.0, 40.0 ), $before, 'Sanity: the last round was full payment.');
	}

	public function test_transfer_rate_is_untouched(): void
	{
		$before = $this->rates('transfer');
		$this->mode_on();
		$this->assertSame($before, $this->rates('transfer'));
	}

	public function test_a_site_vehicle_collects_nothing_online_in_the_mode(): void
	{
		$this->pickup_settings[ RemainingPolicy::OPTION ] = RemainingPolicy::ONLINE;
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle($this->site), 'Sanity.');

		$this->mode_on();
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle($this->site));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle($this->vendor));
	}

	public function test_switch_off_leaves_every_rate_as_before(): void
	{
		$this->store_pickup_mode();
		$this->pickup_settings[ RemainingPolicy::OPTION ] = RemainingPolicy::ONLINE;

		$this->assertSame(array( 0.0, 40.0, 0.0, 40.0 ), $this->rates(), '6.8.0 reads an unknown type as full payment.');
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle($this->site));
	}
}
