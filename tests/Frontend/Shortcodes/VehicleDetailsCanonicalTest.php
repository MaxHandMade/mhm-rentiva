<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails;
use MHMRentiva\Tests\Support\FakeLanguagePlugin;
use MHMRentiva\Tests\Support\ShortcodeFixtures;
use WP_UnitTestCase;

/**
 * Every vehicle page names itself as the address search engines should keep.
 * One page serves every car, so each of them named that one page and read as a
 * copy of it.
 */
final class VehicleDetailsCanonicalTest extends WP_UnitTestCase
{
	/** The filters that carry one address: the SEO plugin's canonical link and its og:url. */
	private const ADDRESS_FILTERS = array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical' );

	private int $page;

	private int $vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_permalink_structure('/%postname%/');
		$this->page    = $this->details_page('arac-detay');
		$this->vehicle = ShortcodeFixtures::vehicle();
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
		VehicleDetails::register();
	}

	public function tearDown(): void
	{
		FakeLanguagePlugin::remove();
		set_query_var('mhmrentiva_vehicle_slug', '');
		ShortcodeUrlManager::clear_cache();
		parent::tearDown();
	}

	private function details_page(string $name): int
	{
		return (int) self::factory()->post->create(array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => $name,
			'post_name'    => $name,
			'post_content' => '[rentiva_vehicle_details]',
		));
	}

	private function slug(): string
	{
		return (string) get_post_field('post_name', $this->vehicle);
	}

	private function visit(int $page, string $slug): void
	{
		$this->go_to((string) get_permalink($page));
		set_query_var('mhmrentiva_vehicle_slug', $slug);
	}

	private function link(): string
	{
		ob_start();
		rel_canonical();

		return (string) ob_get_clean();
	}

	public function test_a_vehicle_page_names_its_own_address(): void
	{
		$this->visit($this->page, $this->slug());

		$this->assertStringContainsString('href="' . home_url('/arac-detay/' . $this->slug() . '/') . '"', $this->link());
	}

	public function test_under_plain_permalinks_too(): void
	{
		$this->set_permalink_structure('');
		$this->visit($this->page, $this->slug());

		$this->assertStringContainsString('href="' . esc_url(ShortcodeUrlManager::vehicle_page_url($this->vehicle)) . '"', $this->link());
		$this->assertStringContainsString('mhmrentiva_vehicle_slug=' . $this->slug(), $this->link());
	}

	/** @return array<string, array{string}> */
	public static function no_vehicle(): array
	{
		return array( 'the page itself' => array( '' ), 'an unknown vehicle' => array( 'no-such-car' ) );
	}

	/** @dataProvider no_vehicle */
	public function test_without_a_vehicle_the_page_keeps_its_address(string $slug): void
	{
		$this->visit($this->page, $slug);
		$own = (string) get_permalink($this->page);

		$this->assertStringContainsString('href="' . $own . '"', $this->link());
		foreach (self::ADDRESS_FILTERS as $filter) {
			$this->assertSame($own, apply_filters($filter, $own), $filter);
		}
		$graph = array( array( '@id' => $own ) );
		$this->assertSame($graph, apply_filters('wpseo_schema_graph', $graph));
	}

	public function test_the_query_var_on_another_page_changes_nothing(): void
	{
		$other = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_name' => 'hakkimizda' ));
		$this->visit($other, $this->slug());

		$this->assertStringContainsString('href="' . get_permalink($other) . '"', $this->link());
	}

	/** A widget or a theme may ask for another post's address while the car is shown. */
	public function test_another_post_keeps_its_address_on_a_vehicle_page(): void
	{
		$other = self::factory()->post->create();
		$this->visit($this->page, $this->slug());

		$this->assertSame(get_permalink($other), wp_get_canonical_url($other));
	}

	public function test_yoast_and_rank_math_name_the_vehicle_page_too(): void
	{
		$this->visit($this->page, $this->slug());

		foreach (self::ADDRESS_FILTERS as $filter) {
			$this->assertSame(home_url('/arac-detay/' . $this->slug() . '/'), apply_filters($filter, get_permalink($this->page)), $filter);
		}
	}

	/** '' and false are how a site says "print no such tag here". */
	public function test_a_removed_address_is_not_brought_back(): void
	{
		$this->visit($this->page, $this->slug());

		foreach (self::ADDRESS_FILTERS as $filter) {
			$this->assertFalse(apply_filters($filter, false), $filter);
			$this->assertSame('', apply_filters($filter, ''), $filter);
		}
	}

	/** Yoast builds its structured data from the page's own address, not from the filtered canonical. */
	public function test_yoast_s_structured_data_describes_the_vehicle_page(): void
	{
		$this->visit($this->page, $this->slug());
		$own     = (string) get_permalink($this->page);
		$vehicle = home_url('/arac-detay/' . $this->slug() . '/');
		$rest    = array( 'isPartOf' => array( '@id' => home_url('/#website') ), 'inLanguage' => 'tr', 'position' => 2, 'sibling' => $own . 'baska/' );

		$this->assertSame(
			array( array( '@type' => 'WebPage', '@id' => $vehicle, 'url' => $vehicle, 'breadcrumb' => array( '@id' => $vehicle . '#breadcrumb' ) ) + $rest ),
			apply_filters('wpseo_schema_graph', array( array( '@type' => 'WebPage', '@id' => $own, 'url' => $own, 'breadcrumb' => array( '@id' => $own . '#breadcrumb' ) ) + $rest ))
		);
		$this->assertNull(apply_filters('wpseo_schema_graph', null), 'the filter can return any shape');
	}

	public function test_each_language_s_vehicle_page_names_its_own_address(): void
	{
		$languages = new FakeLanguagePlugin();
		$pages     = array( 'tr' => $this->page, 'de' => $this->details_page('fahrzeug') );
		$languages->translations($pages);
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();

		foreach ($pages as $language => $page) {
			$languages->current = $language;
			$this->visit($page, $this->slug());
			$this->assertStringContainsString('href="' . get_permalink($page) . $this->slug() . '/"', $this->link(), $language);
		}
	}
}
