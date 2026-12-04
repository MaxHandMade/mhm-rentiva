<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle;

use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Meta\VehicleGallery;
use WP_UnitTestCase;

/**
 * The gallery box states the limit the gallery enforces.
 *
 * The box printed a fixed "up to 10 images" while the script and the save
 * path allowed the configured limit (50 by default), so a site owner was told
 * to stop at a tenth of what the plugin accepts.
 */
final class GalleryLimitTextTest extends WP_UnitTestCase
{
	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->vehicle = self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
			)
		);
	}

	public function tearDown(): void
	{
		delete_option( SettingsCore::OPTION_NAME );
		parent::tearDown();
	}

	private function box(): string
	{
		ob_start();
		VehicleGallery::render_gallery_meta_box( get_post( $this->vehicle ) );
		return (string) ob_get_clean();
	}

	public function test_default_limit_is_stated(): void
	{
		$html = $this->box();

		$this->assertStringContainsString( 'You can add up to 50 images.', $html );
		$this->assertStringNotContainsString( 'up to 10 images', $html );
	}

	public function test_configured_limit_is_stated(): void
	{
		update_option( SettingsCore::OPTION_NAME, array( 'mhmrentiva_vehicle_max_gallery_images' => 12 ) );

		$this->assertStringContainsString( 'You can add up to 12 images.', $this->box() );
		$this->assertSame( 12, VehicleGallery::max_images() );
	}
}
