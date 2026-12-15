<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Frontend\Shortcodes\UnifiedSearch;
use WP_UnitTestCase;

/**
 * The search bar's pickup location select groups the locations under their city,
 * as the results page's filter already does (SearchResults::pickup_location_groups,
 * Lite #297). One city needs no heading: the list stays flat.
 */
final class UnifiedSearchLocationGroupsTest extends WP_UnitTestCase
{
	public function tear_down(): void
	{
		remove_all_filters('mhmrentiva_locations');
		LocationContext::flush();
		parent::tear_down();
	}

	/**
	 * @param list<array{id: int, name: string, city: string}> $rows
	 */
	private function locations(array $rows): void
	{
		remove_all_filters('mhmrentiva_locations');
		LocationContext::flush();
		add_filter(
			'mhmrentiva_locations',
			static fn ($locations, $type) => 'rental' === $type ? $rows : $locations,
			10,
			2
		);
	}

	private function select_html(): string
	{
		$html = UnifiedSearch::render(array());
		$this->assertMatchesRegularExpression('/<select[^>]*data-rvs-pickup-location/', $html, 'The location select is rendered.');
		preg_match('/<select[^>]*data-rvs-pickup-location[^>]*>(.*?)<\/select>/s', $html, $m);
		return $m[1] ?? '';
	}

	public function test_locations_are_grouped_under_their_city(): void
	{
		$this->locations(
			array(
				array( 'id' => 11, 'name' => 'Sabiha Gökçen Havalimanı', 'city' => 'İstanbul' ),
				array( 'id' => 12, 'name' => 'Antalya Havalimanı', 'city' => 'Antalya' ),
				array( 'id' => 13, 'name' => 'Kadıköy Ofis', 'city' => 'İstanbul' ),
			)
		);

		$select = $this->select_html();

		$this->assertStringContainsString('<optgroup label="Antalya">', $select);
		$this->assertStringContainsString('<optgroup label="İstanbul">', $select);
		$this->assertMatchesRegularExpression('/<optgroup label="İstanbul">.*value="13".*value="11".*<\/optgroup>/s', $select, 'Both Istanbul locations sit under Istanbul, sorted by name.');
		$this->assertStringContainsString('<option value="">', $select, 'The placeholder option stays first, outside the groups.');
	}

	public function test_one_city_keeps_the_list_flat(): void
	{
		$this->locations(
			array(
				array( 'id' => 21, 'name' => 'Merkez Ofis', 'city' => 'İzmir' ),
				array( 'id' => 22, 'name' => 'Adnan Menderes Havalimanı', 'city' => 'İzmir' ),
			)
		);

		$select = $this->select_html();

		$this->assertStringNotContainsString('<optgroup', $select);
		$this->assertStringContainsString('value="21"', $select);
		$this->assertStringContainsString('value="22"', $select);
	}
}
