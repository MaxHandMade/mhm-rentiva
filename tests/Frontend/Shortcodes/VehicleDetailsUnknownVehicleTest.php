<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails;
use WP_UnitTestCase;

/**
 * /vehicle-details/{slug}/ answers 404 when the slug names no vehicle the page
 * would show. It answered 200 with the page around an empty state, so search
 * engines kept removed vehicles and every mistyped address.
 */
final class VehicleDetailsUnknownVehicleTest extends WP_UnitTestCase
{
	private int $page;

	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->page    = (int) self::factory()->post->create(array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Vehicle details',
			'post_content' => '[rentiva_vehicle_details]',
		));
		$this->vehicle = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => 'Hyundai Tucson',
			'post_name'   => 'hyundai-tucson',
		));
		wp_cache_flush();
	}

	public function tearDown(): void
	{
		set_query_var('mhmrentiva_vehicle_slug', '');
		remove_filter('do_redirect_guess_404_permalink', '__return_false');
		add_action('template_redirect', 'redirect_canonical');
		parent::tearDown();
	}

	private function refused(int $page, string $slug): bool
	{
		$this->go_to((string) get_permalink($page));
		set_query_var('mhmrentiva_vehicle_slug', $slug);
		VehicleDetails::refuse_unknown_vehicle();

		return is_404();
	}

	public function test_an_unknown_vehicle_is_not_found_and_is_not_redirected(): void
	{
		$this->assertTrue($this->refused($this->page, 'no-such-car'));
		$this->assertFalse(has_action('template_redirect', 'redirect_canonical'), 'Core would send the 404 to the page without the slug.');
	}

	public function test_a_slug_of_signs_only_is_not_found(): void
	{
		$this->assertTrue($this->refused($this->page, '%%%'));
	}

	public function test_an_unpublished_vehicle_is_not_found(): void
	{
		wp_update_post(array( 'ID' => $this->vehicle, 'post_status' => 'draft' ));

		$this->assertTrue($this->refused($this->page, 'hyundai-tucson'));
	}

	public function test_a_known_vehicle_and_the_page_itself_open(): void
	{
		$this->assertFalse($this->refused($this->page, 'hyundai-tucson'));
		$this->assertFalse($this->refused($this->page, ''));
	}

	public function test_the_query_var_on_another_page_changes_nothing(): void
	{
		$other = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));

		$this->assertFalse($this->refused($other, 'no-such-car'));
	}

	public function test_the_check_runs_before_the_canonical_redirect(): void
	{
		VehicleDetails::register();

		$priority = has_action('template_redirect', array( VehicleDetails::class, 'refuse_unknown_vehicle' ));
		$this->assertIsInt($priority);
		$this->assertLessThan(10, $priority);
	}
}
