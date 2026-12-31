<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Frontend\Shortcodes\SearchResults;
use WP_UnitTestCase;

/**
 * The search results filter lists pickup locations under their city: one
 * collapsed heading per city ("Ankara (2)"), the locations inside it; the
 * city of a selected location opens; a site with a single city keeps the
 * flat list; a location without a city goes under "Other", last.
 */
final class PickupLocationCityGroupsTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		SearchResults::register();
	}

	public function tearDown(): void
	{
		set_query_var(SearchResults::query_var('pickup_location'), '');
		remove_all_filters('mhmrentiva_locations');
		\MHMRentiva\Admin\Core\LocationContext::flush();
		parent::tearDown();
	}

	/**
	 * @param list<array{0:int,1:string,2:string}> $rows id, name, city.
	 * @return list<object>
	 */
	private function rows(array $rows): array
	{
		return array_map(
			static fn(array $r): object => (object) array(
				'id'   => (string) $r[0],
				'name' => $r[1],
				'city' => $r[2],
			),
			$rows
		);
	}

	/**
	 * @param list<array{0:int,1:string,2:string}> $rows id, name, city.
	 */
	private function locations(array $rows): void
	{
		$out = $this->rows($rows);
		remove_all_filters('mhmrentiva_locations');
		\MHMRentiva\Admin\Core\LocationContext::flush();
		add_filter(
			'mhmrentiva_locations',
			static function ($locations, $type) use ($out) {
				return 'rental' === $type ? $out : $locations;
			},
			10,
			2
		);
	}

	private function demo_rows(): array
	{
		return array(
			array( 1, 'Esenboğa Havalimanı', 'Ankara' ),
			array( 2, 'Kızılay Ofis', 'Ankara' ),
			array( 3, 'Sabiha Gökçen', 'İstanbul' ),
			array( 4, 'Antalya Havalimanı', 'Antalya' ),
			array( 5, 'Konyaaltı', 'Antalya' ),
			array( 6, 'Merkez', '' ),
			array( 7, 'Çeşme Marina', 'İzmir' ),
		);
	}

	public function test_locations_are_grouped_by_city_in_alphabetical_order_other_last(): void
	{
		$groups = SearchResults::pickup_location_groups($this->rows($this->demo_rows()));

		$this->assertSame(array( 'Ankara', 'Antalya', 'İstanbul', 'İzmir', 'Other' ), array_column($groups, 'city'));
		$this->assertSame(array( '1' => 'Esenboğa Havalimanı', '2' => 'Kızılay Ofis' ), $groups[0]['options']);
		$this->assertSame(array( '6' => 'Merkez' ), $groups[4]['options']);
	}

	/**
	 * Inside a city the locations read in natural order, as the single-city
	 * flat list does: "Şube 2" before "Şube 10", whatever order the provider
	 * returned them in. "Other" too.
	 */
	public function test_the_locations_of_a_city_are_in_natural_order(): void
	{
		$groups = SearchResults::pickup_location_groups($this->rows(array(
			array( 1, 'Şube 1', 'İzmir' ),
			array( 2, 'Şube 10', 'İzmir' ),
			array( 3, 'Şube 2', 'İzmir' ),
			array( 4, 'Alsancak Garı', 'İzmir' ),
			array( 5, 'Ofis 10', '' ),
			array( 6, 'Ofis 9', '' ),
		)));

		$this->assertSame(array( 'Alsancak Garı', 'Şube 1', 'Şube 2', 'Şube 10' ), array_values($groups[0]['options']));
		$this->assertSame(array( '4', '1', '3', '2' ), array_map('strval', array_keys($groups[0]['options'])), 'the ids follow their names');
		$this->assertSame(array( 'Ofis 9', 'Ofis 10' ), array_values($groups[1]['options']));
	}

	public function test_city_names_that_differ_only_in_spacing_or_case_are_one_city(): void
	{
		$groups = SearchResults::pickup_location_groups($this->rows(array(
			array( 1, 'Havalimanı', 'Ankara' ),
			array( 2, 'Ofis', ' ankara ' ),
		)));

		$this->assertCount(1, $groups);
		$this->assertSame('Ankara', $groups[0]['city']);
	}

	/**
	 * The filter's city is the search's city: LocationContext::normalize_city()
	 * folds the dotted capital I and inner spacing, so "İstanbul" and
	 * "istanbul" and "Afyon  Karahisar" and "Afyon Karahisar" are one each.
	 */
	public function test_cities_fold_the_way_the_search_folds_them(): void
	{
		$groups = SearchResults::pickup_location_groups($this->rows(array(
			array( 1, 'Havalimanı', 'İstanbul' ),
			array( 2, 'Ofis', 'istanbul' ),
			array( 3, 'Merkez', 'Afyon  Karahisar' ),
			array( 4, 'Otogar', 'Afyon Karahisar' ),
		)));

		$this->assertCount(2, $groups);
		$this->assertSame(array( 'Afyon Karahisar', 'İstanbul' ), array_column($groups, 'city'));
		$this->assertCount(2, $groups[1]['options']);
	}

	public function test_several_cities_render_one_collapsed_heading_each(): void
	{
		$this->locations($this->demo_rows());

		$html = (string) do_shortcode('[rentiva_search_results]');

		$this->assertSame(5, substr_count($html, '<details class="rvs-results__city"'), $html);
		$this->assertStringNotContainsString('<details class="rvs-results__city" open', $html, 'Nothing selected: every city is closed.');
		$this->assertMatchesRegularExpression('#<summary[^>]*>\s*<span[^>]*>Ankara</span>\s*<span[^>]*>\s*2 points\s*</span>#', $html);
		$this->assertStringContainsString('value="1"', $html);
		$this->assertStringNotContainsString('Esenboğa Havalimanı · Ankara', $html, 'Inside its city a location is named alone.');
	}

	public function test_the_city_of_a_selected_location_opens(): void
	{
		$this->locations($this->demo_rows());
		set_query_var(SearchResults::query_var('pickup_location'), array( '5' ));

		$html = (string) do_shortcode('[rentiva_search_results]');

		$this->assertSame(1, substr_count($html, '<details class="rvs-results__city" open'), $html);
		$this->assertMatchesRegularExpression('#<details class="rvs-results__city" open>\s*<summary[^>]*>\s*<span[^>]*>Antalya</span>#', $html);
	}

	public function test_a_single_city_keeps_the_flat_list(): void
	{
		$this->locations(array(
			array( 1, 'Esenboğa Havalimanı', 'Ankara' ),
			array( 2, 'Kızılay Ofis', 'Ankara' ),
		));

		$html = (string) do_shortcode('[rentiva_search_results]');

		$this->assertStringNotContainsString('rvs-results__city', $html);
		$this->assertStringContainsString('Esenboğa Havalimanı · Ankara', $html, 'The flat list is today\'s.');
	}
}
