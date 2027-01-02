<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Plugin;
use MHMRentiva\Tests\Support\ShortcodeFixtures;
use WP_UnitTestCase;

/**
 * WordPress in a folder (example.org/blog/), which a site of a multisite in
 * folders is too: it reads an address without the folder, so a rule that names
 * the folder never matched and every vehicle page redirected to itself.
 *
 * @covers \MHMRentiva\Plugin::register_vehicle_rewrite_rules
 */
final class VehicleAddressInSubfolderTest extends WP_UnitTestCase
{
	public function tear_down(): void
	{
		ShortcodeUrlManager::clear_cache();
		parent::tear_down();
	}

	/** @return array<string, array{string, string}> Home address, slug of the details page. */
	public static function homes(): array
	{
		return array(
			'at the root'                   => array( 'http://example.org', 'arac-detay' ),
			'in a folder'                   => array( 'http://example.org/blog', 'arac-detay' ),
			'in a folder in a folder'       => array( 'http://example.org/sites/blog/', 'arac-detay' ),
			'page named like its folder'    => array( 'http://example.org/arac', 'arac' ),
			'page that starts like a folder' => array( 'http://example.org/arac', 'arac-detay' ),
		);
	}

	private function register_rules(): void
	{
		( new \ReflectionClass(Plugin::class) )->newInstanceWithoutConstructor()->register_vehicle_rewrite_rules();
	}

	/** A site that has the rule of an older version gets the right one by itself. */
	public function test_the_rule_of_an_older_version_is_replaced(): void
	{
		global $wp_rewrite;
		update_option('home', 'http://example.org/blog');
		$this->set_permalink_structure('/%postname%/');
		$page = self::factory()->post->create(array( 'post_type' => 'page', 'post_name' => 'arac-detay', 'post_content' => '[rentiva_vehicle_details]' ));
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
		$wp_rewrite->extra_rules_top = array();
		$query                       = 'index.php?page_id=' . $page . '&mhmrentiva_vehicle_slug=$matches[1]';
		update_option('rewrite_rules', array( '^blog/arac\-detay/([^/]+)/?$' => $query ));

		$this->register_rules();

		$rules = (array) get_option('rewrite_rules');
		$this->assertSame($query, $rules['^arac\-detay/([^/]+)/?$'] ?? null);
		$this->assertArrayNotHasKey('^blog/arac\-detay/([^/]+)/?$', $rules);
	}

	/** @dataProvider homes */
	public function test_a_vehicle_address_opens_the_vehicle(string $home, string $name): void
	{
		global $wp_rewrite;
		update_option('home', $home);
		$this->set_permalink_structure('/%postname%/');
		$page    = self::factory()->post->create(array( 'post_type' => 'page', 'post_name' => $name, 'post_content' => '[rentiva_vehicle_details]' ));
		$vehicle = ShortcodeFixtures::vehicle();
		$slug    = (string) get_post_field('post_name', $vehicle);
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
		$wp_rewrite->extra_rules_top = array();
		$this->register_rules();

		$address = ShortcodeUrlManager::vehicle_page_url($vehicle);
		$this->assertSame(trailingslashit($home) . "$name/$slug/", $address);
		$this->go_to($address);

		$this->assertSame($slug, get_query_var('mhmrentiva_vehicle_slug'));
		$this->assertSame($page, get_queried_object_id());
	}
}
