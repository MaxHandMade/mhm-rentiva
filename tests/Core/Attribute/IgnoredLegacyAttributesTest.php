<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Core\Attribute;

use MHMRentiva\Core\Attribute\AllowlistRegistry;
use MHMRentiva\Core\Attribute\CanonicalAttributeMapper;
use WP_UnitTestCase;

/**
 * hide_nav (account lists) and my-bookings show_image are no longer offered
 * in any editor, but pages saved with them still render: the mapper accepts
 * and ignores them.
 */
final class IgnoredLegacyAttributesTest extends WP_UnitTestCase
{
	public function test_retired_settings_are_not_in_the_schema(): void
	{
		$this->assertArrayNotHasKey('hide_nav', AllowlistRegistry::get_schema('rentiva_my_bookings'));
		$this->assertArrayNotHasKey('show_image', AllowlistRegistry::get_schema('rentiva_my_bookings'));
		$this->assertArrayNotHasKey('hide_nav', AllowlistRegistry::get_schema('rentiva_payment_history'));
	}

	public function test_old_content_is_accepted_and_ignored(): void
	{
		$mapped = CanonicalAttributeMapper::map(
			'rentiva_my_bookings',
			array(
				'hideNav'          => true,
				'showVehicleImage' => false,
				'limit'            => 5,
			)
		);
		$this->assertArrayNotHasKey('hide_nav', $mapped);
		$this->assertArrayNotHasKey('show_image', $mapped);
		$this->assertSame(5, $mapped['limit']);

		$this->assertSame(array(), array_intersect_key(
			CanonicalAttributeMapper::map('rentiva_payment_history', array( 'hide_nav' => '1' )),
			array( 'hide_nav' => 1 )
		));
	}

	public function test_only_listed_tags_ignore_them(): void
	{
		$this->assertTrue(AllowlistRegistry::is_ignored_legacy('rentiva_my_bookings', 'showImage'));
		$this->assertFalse(AllowlistRegistry::is_ignored_legacy('rentiva_vehicles_grid', 'show_image'));
	}
}
