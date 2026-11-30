<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use WP_UnitTestCase;

/**
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy
 */
final class RemainingPolicyTest extends WP_UnitTestCase
{
	private const OPTION = 'mhmrentiva_booking_remaining_payment_policy';

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');
		$settings = (array) get_option('mhmrentiva_settings', array());
		unset($settings[ self::OPTION ]);
		update_option('mhmrentiva_settings', $settings);
		parent::tearDown();
	}

	private function set_setting(string $value): void
	{
		$settings                = (array) get_option('mhmrentiva_settings', array());
		$settings[ self::OPTION ] = $value;
		update_option('mhmrentiva_settings', $settings);
	}

	public function test_default_is_pickup(): void
	{
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle(123));
	}

	public function test_setting_online_applies_to_every_vehicle(): void
	{
		$this->set_setting('online');

		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle(1));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle(2));
	}

	public function test_filter_can_raise_a_vehicle_to_online(): void
	{
		add_filter(
			'mhmrentiva_vehicle_remaining_policy',
			static fn( $policy, $vehicle_id ) => 7 === (int) $vehicle_id ? 'online' : $policy,
			10,
			2
		);

		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::for_vehicle(7));
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle(8));
	}

	public function test_unknown_filter_value_falls_back_to_pickup(): void
	{
		$this->set_setting('online');
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn() => 'whenever');

		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle(5));
	}

	public function test_of_booking_reads_meta_only(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn() => 'online');

		$plain = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::of_booking($plain));

		$stamped = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($stamped, '_mhmrentiva_remaining_policy', 'online');
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::of_booking($stamped));
	}
}
