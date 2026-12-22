<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Unit\Frontend\Shortcodes;

use MHMRentiva\Admin\Frontend\Shortcodes\VehiclesGrid;
use MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList;
use WP_UnitTestCase;

/**
 * Görev 14 (T8, SlowDBQuery sweep), rows 25-26: VehiclesGrid.php:239,243.
 *
 * get_vehicles()'s 'price'/'featured' orderby branches used a flat top-level
 * 'meta_key' + 'orderby' => 'meta_value_num'|'meta_value'. Rewritten to a
 * named meta_query clause ('compare' => 'EXISTS') + compound 'orderby' =>
 * array($name => $direction), same mechanism and same rationale as
 * SearchResultsMetaSortTest.php (rows 21-23) and
 * BookingQueryHelperDateRangeSortTest.php (row 4) -- see those files for the
 * full WP_Query/WP_Meta_Query trace.
 *
 * The 'featured' clause deliberately has NO 'type' set, matching the ORIGINAL
 * 'orderby' => 'meta_value' (not 'meta_value_num') string-comparison
 * semantics: WP_Meta_Query::get_cast_for_type('') returns 'CHAR', and
 * CAST(meta_value AS CHAR) against an already-text postmeta column sorts
 * identically to the raw column reference the unnamed/auto-synthesized
 * clause used before.
 *
 * get_vehicles() is private; invoked via ReflectionMethod (established
 * pattern in this codebase, see AdminFilterQueryVarsTest.php).
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesGrid::get_vehicles
 */
final class VehiclesGridMetaSortTest extends WP_UnitTestCase {

	private function make_vehicle( ?string $price = null, ?string $featured = null ): int {
		$id = self::factory()->post->create( array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		) );
		// No status/service-type meta -> passes get_active_vehicle_meta_query()
		// and the (VehiclesGrid has none of its own transfer-exclude clause,
		// only SearchResults does) active-vehicle filter by legacy default.
		if ( null !== $price ) {
			update_post_meta( $id, \MHMRentiva\Admin\Core\MetaKeys::VEHICLE_PRICE_PER_DAY, $price );
		}
		if ( null !== $featured ) {
			update_post_meta( $id, '_mhmrentiva_featured', $featured );
		}
		return $id;
	}

	/**
	 * @return int[] Vehicle IDs in result order.
	 */
	private function get_vehicles( array $atts, string $shortcode = VehiclesGrid::class ): array {
		$method = new \ReflectionMethod( $shortcode, 'get_vehicles' );
		$method->setAccessible( true );
		$result = $method->invoke( null, $atts );

		return array_map( static fn( $v ) => (int) $v['id'], $result );
	}

	public function test_price_orderby_sorts_ascending(): void {
		$cheap = $this->make_vehicle( '50' );
		$mid   = $this->make_vehicle( '150' );
		$exp   = $this->make_vehicle( '500' );

		$result = $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'ASC', 'limit' => '12' ) );

		$this->assertSame( array( $cheap, $mid, $exp ), $result );
	}

	public function test_price_orderby_sorts_descending(): void {
		$cheap = $this->make_vehicle( '50' );
		$mid   = $this->make_vehicle( '150' );
		$exp   = $this->make_vehicle( '500' );

		$result = $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'DESC', 'limit' => '12' ) );

		$this->assertSame( array( $exp, $mid, $cheap ), $result );
	}

	/**
	 * Review fix round 1 (Important finding): every other fixture in this file
	 * creates vehicles in an order where ascending post ID already coincides
	 * with ascending price, so a regression that silently dropped 'orderby'
	 * and fell back to WP_Query's default order could still pass those tests
	 * by accident. This test deliberately inserts in an order that DIFFERS
	 * from the asserted price order -- mirrors
	 * BookingQueryHelperDateRangeSortTest::test_sort_order_is_by_pickup_date_not_by_post_id().
	 */
	public function test_sort_order_is_by_price_not_by_post_id(): void {
		$first_inserted_priciest  = $this->make_vehicle( '500' );
		$second_inserted_cheapest = $this->make_vehicle( '50' );
		$third_inserted_mid_price = $this->make_vehicle( '150' );

		$result = $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'ASC', 'limit' => '12' ) );

		$this->assertSame(
			array( $second_inserted_cheapest, $third_inserted_mid_price, $first_inserted_priciest ),
			$result
		);
	}

	/**
	 * Fractional prices keep decimal precision (DECIMAL(10,2) cast, not a
	 * truncating SIGNED/NUMERIC cast).
	 */
	public function test_fractional_prices_sort_correctly(): void {
		$a = $this->make_vehicle( '99.50' );
		$b = $this->make_vehicle( '99.99' );
		$c = $this->make_vehicle( '100.00' );

		$result = $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'ASC', 'limit' => '12' ) );

		$this->assertSame( array( $a, $b, $c ), $result );
	}

	public function test_vehicle_without_price_meta_is_excluded_from_price_sort(): void {
		$priced   = $this->make_vehicle( '100' );
		$no_price = $this->make_vehicle( null );

		$result = $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'ASC', 'limit' => '12' ) );

		$this->assertSame( array( $priced ), $result );
		$this->assertNotContains( $no_price, $result );
	}

	public function test_featured_orderby_sorts_by_string_value(): void {
		$not_featured = $this->make_vehicle( null, '0' );
		$featured     = $this->make_vehicle( null, '1' );

		$asc = $this->get_vehicles( array( 'orderby' => 'featured', 'order' => 'ASC', 'limit' => '12' ) );
		$this->assertSame( array( $not_featured, $featured ), $asc );

		$desc = $this->get_vehicles( array( 'orderby' => 'featured', 'order' => 'DESC', 'limit' => '12' ) );
		$this->assertSame( array( $featured, $not_featured ), $desc );
	}

	/**
	 * A vehicle whose screen was never saved has no featured row: sorting by it
	 * must not take it off the page.
	 *
	 * @dataProvider listings
	 */
	public function test_featured_orderby_keeps_vehicles_without_the_value( string $shortcode ): void {
		$never_saved  = $this->make_vehicle( '100' );
		$featured     = $this->make_vehicle( '100', '1' );
		$not_featured = $this->make_vehicle( '100', '0' );
		foreach ( array( $never_saved, $not_featured ) as $id ) {
			// Other meta of the vehicle must not stand in for the missing value.
			update_post_meta( $id, '_mhmrentiva_model', 'zzz' );
		}

		$desc = $this->get_vehicles( array( 'orderby' => 'featured', 'order' => 'DESC', 'limit' => '12' ), $shortcode );
		$this->assertSame( $featured, $desc[0] );
		$this->assertEqualsCanonicalizing( array( $never_saved, $featured, $not_featured ), $desc );

		$asc = $this->get_vehicles( array( 'orderby' => 'featured', 'order' => 'ASC', 'limit' => '12' ), $shortcode );
		$this->assertSame( $featured, end( $asc ) );
		$this->assertCount( 3, $asc );

		$only = $this->get_vehicles( array( 'orderby' => 'featured', 'featured' => '1', 'limit' => '12' ), $shortcode );
		$this->assertSame( array( $featured ), $only, 'The featured filter still filters.' );
	}

	/**
	 * The value must also survive the shortcode's own attribute list, which
	 * replaces one it does not know with the default. The unpriced vehicle tells
	 * the two apart: a price sort leaves it out.
	 *
	 * @dataProvider listings
	 */
	public function test_shortcode_text_sorts_by_featured( string $shortcode ): void {
		$never_saved = $this->make_vehicle();
		$featured    = $this->make_vehicle( '50', '1' );
		$dearer      = $this->make_vehicle( '900', '0' );
		$seen        = array();
		add_filter(
			'mhmrentiva_vehicle_query_args',
			static function ( $args ) use ( &$seen ) {
				$seen = get_posts( array( 'fields' => 'ids' ) + $args );
				return $args;
			}
		);

		$tag = VehiclesGrid::class === $shortcode ? 'rentiva_vehicles_grid' : 'rentiva_vehicles_list';
		call_user_func( array( $shortcode, 'render' ), array( 'orderby' => 'featured', 'order' => 'DESC' ), null, $tag );

		$this->assertSame( $featured, $seen[0] ?? null );
		$this->assertEqualsCanonicalizing( array( $never_saved, $featured, $dearer ), $seen );
	}

	/**
	 * @dataProvider listings
	 */
	public function test_both_listings_sort_by_price( string $shortcode ): void {
		$exp   = $this->make_vehicle( '500' );
		$cheap = $this->make_vehicle( '99.50' );
		$mid   = $this->make_vehicle( '99.99' );

		$this->assertSame( array( $cheap, $mid, $exp ), $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'ASC', 'limit' => '12' ), $shortcode ) );
		$this->assertSame( array( $exp, $mid, $cheap ), $this->get_vehicles( array( 'orderby' => 'price', 'order' => 'DESC', 'limit' => '12' ), $shortcode ) );
	}

	/**
	 * @return array<string, array{0: class-string}>
	 */
	public function listings(): array {
		return array(
			'grid' => array( VehiclesGrid::class ),
			'list' => array( VehiclesList::class ),
		);
	}

	/**
	 * Equal vehicles come newest first, then by ID, so the same ones fill a
	 * limited grid on every view.
	 *
	 * @dataProvider sorts
	 */
	public function test_equal_vehicles_keep_one_order( string $orderby ): void {
		$ids = array();
		foreach ( array( '2026-03-01', '2026-01-01', '2026-02-01', '2026-02-01', '2026-04-01' ) as $day ) {
			$id = $this->make_vehicle( '200', '1' );
			wp_update_post( array( 'ID' => $id, 'post_title' => 'Clio', 'post_date' => $day . ' 10:00:00', 'post_date_gmt' => $day . ' 10:00:00' ) );
			$ids[] = $id;
		}

		$result = $this->get_vehicles( array( 'orderby' => $orderby, 'order' => 'ASC', 'limit' => '4' ) );

		$this->assertSame( array( $ids[4], $ids[0], $ids[3], $ids[2] ), $result );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function sorts(): array {
		return array(
			'title'    => array( 'title' ),
			'price'    => array( 'price' ),
			'featured' => array( 'featured' ),
		);
	}

	/**
	 * The default orderby ('title') still sorts by title.
	 */
	public function test_title_orderby_sorts_by_title(): void {
		$b = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'B Vehicle' ) );
		$a = self::factory()->post->create( array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'A Vehicle' ) );

		$result = $this->get_vehicles( array( 'orderby' => 'title', 'order' => 'ASC', 'limit' => '12' ) );

		$this->assertSame( array( $a, $b ), $result );
	}
}
