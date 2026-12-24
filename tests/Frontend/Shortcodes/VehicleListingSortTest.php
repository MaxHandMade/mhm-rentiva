<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Frontend\Shortcodes\FeaturedVehicles;
use MHMRentiva\Admin\Frontend\Shortcodes\VehiclesGrid;
use MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList;
use WP_UnitTestCase;

/**
 * The three vehicle listings sort by the same rules: newest, popularity, price
 * and rating, whichever of them offers the value.
 *
 * @covers \MHMRentiva\Admin\Vehicle\Helpers\RatingSortHelper
 */
final class VehicleListingSortTest extends WP_UnitTestCase {

	/**
	 * A featured vehicle.
	 *
	 * @param string            $day   Publication day.
	 * @param array<string,mixed> $meta  Meta on top of the featured flag.
	 */
	private function vehicle( string $day, array $meta = array() ): int {
		return self::factory()->post->create(
			array(
				'post_type'     => 'mhmrentiva_vehicle',
				'post_status'   => 'publish',
				'post_date'     => $day . ' 10:00:00',
				'post_date_gmt' => $day . ' 10:00:00',
				'meta_input'    => array( MetaKeys::VEHICLE_FEATURED => '1' ) + $meta,
			)
		);
	}

	/**
	 * Vehicle IDs in the order the listing shows them.
	 *
	 * @param class-string $shortcode Listing class.
	 * @param array<string,string> $atts Attributes.
	 * @return int[]
	 */
	private function ids( string $shortcode, array $atts ): array {
		$defaults = new \ReflectionMethod( $shortcode, 'get_default_attributes' );
		$data = new \ReflectionMethod( $shortcode, 'prepare_template_data' );
		$result = $data->invoke( null, $atts + $defaults->invoke( null ) );

		return array_map( static fn( $v ) => (int) $v['id'], $result['vehicles'] );
	}

	/**
	 * @return array<string, array{0: class-string}>
	 */
	public function listings(): array {
		return array(
			'list'     => array( VehiclesList::class ),
			'grid'     => array( VehiclesGrid::class ),
			'featured' => array( FeaturedVehicles::class ),
		);
	}

	/**
	 * The list block's default order is ascending: "Newest" showed the oldest
	 * vehicle first.
	 *
	 * @dataProvider listings
	 */
	public function test_newest_is_newest_first_in_either_order( string $shortcode ): void {
		$mid = $this->vehicle( '2026-02-01' );
		$new = $this->vehicle( '2026-03-01' );
		$old = $this->vehicle( '2026-01-01' );

		foreach ( array( 'ASC', 'desc' ) as $order ) {
			$this->assertSame( array( $new, $mid, $old ), $this->ids( $shortcode, array( 'orderby' => 'newest', 'order' => $order ) ), $order );
		}
	}

	/**
	 * @dataProvider listings
	 */
	public function test_popularity_is_most_reviewed_first( string $shortcode ): void {
		$one  = $this->vehicle( '2026-03-01' );
		$none = $this->vehicle( '2026-02-01' );
		$two  = $this->vehicle( '2026-01-01' );
		self::factory()->comment->create_post_comments( $one, 1 );
		self::factory()->comment->create_post_comments( $two, 2 );

		$this->assertSame( array( $two, $one, $none ), $this->ids( $shortcode, array( 'orderby' => 'popularity', 'order' => 'ASC' ) ) );
	}

	/**
	 * @dataProvider listings
	 */
	public function test_price( string $shortcode ): void {
		$mid   = $this->vehicle( '2026-03-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '900' ) );
		$cheap = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '85.50' ) );
		$dear  = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '1200' ) );

		$this->assertSame( array( $cheap, $mid, $dear ), $this->ids( $shortcode, array( 'orderby' => 'price', 'order' => 'asc' ) ) );
		$this->assertSame( array( $dear, $mid, $cheap ), $this->ids( $shortcode, array( 'orderby' => 'price', 'order' => 'desc' ) ) );
	}

	/**
	 * 4.8 comes before 4.1, and a vehicle nobody reviewed yet stays on the page.
	 *
	 * @dataProvider listings
	 */
	public function test_rating_keeps_decimals_and_unrated_vehicles( string $shortcode ): void {
		$unrated = $this->vehicle( '2026-04-01' );
		$good    = $this->vehicle( '2026-03-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '4.1' ) );
		$best    = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '4.8' ) );
		$poor    = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '2' ) );

		$this->assertSame( array( $best, $good, $poor, $unrated ), $this->ids( $shortcode, array( 'orderby' => 'rating', 'order' => 'desc' ) ) );
	}

	/**
	 * Keeping the unrated vehicles must not cost a join on every meta row: on 14
	 * vehicles that took seconds. No meta row counts as 0.
	 *
	 * @dataProvider listings
	 */
	public function test_optional_values_add_no_unbounded_join( string $shortcode ): void {
		$rated  = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '3' ) );
		$zero   = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '0' ) );
		$no_row = $this->vehicle( '2026-03-01' );
		$seen   = array();
		$spy    = static function ( array $args ) use ( &$seen ): array {
			$seen = $args;
			return $args;
		};
		add_filter( 'mhmrentiva_vehicle_query_args', $spy );
		$ids = $this->ids( $shortcode, array( 'orderby' => 'rating', 'order' => 'desc' ) );

		$this->assertSame( array( $rated, $no_row, $zero ), $ids );
		$this->assertStringNotContainsString( MetaKeys::VEHICLE_RATING_AVERAGE, (string) wp_json_encode( $seen ) );
	}

	/**
	 * The sort hands its order over as post__in, beside which WP_Query ignores
	 * post__not_in: an exclusion an extension adds must still exclude.
	 *
	 * @dataProvider listings
	 */
	public function test_an_exclusion_added_by_an_extension_survives_the_sort( string $shortcode ): void {
		$kept    = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '3' ) );
		$dropped = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_RATING_AVERAGE => '5' ) );
		add_filter(
			'mhmrentiva_vehicle_query_args',
			static function ( array $args ) use ( $dropped ): array {
				$args['post__not_in'] = array( $dropped );
				return $args;
			}
		);

		foreach ( array( 'rating', 'featured', 'title' ) as $orderby ) {
			$this->assertSame( array( $kept ), $this->ids( $shortcode, array( 'orderby' => $orderby, 'order' => 'desc' ) ), $orderby );
		}
	}

	/**
	 * The featured list caches its IDs; a new price or rating moves a vehicle.
	 */
	public function test_cached_featured_list_follows_price_and_rating(): void {
		$first  = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '100', MetaKeys::VEHICLE_RATING_AVERAGE => '3' ) );
		$second = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '200', MetaKeys::VEHICLE_RATING_AVERAGE => '4' ) );
		$price  = array( 'orderby' => 'price', 'order' => 'ASC' );
		$rating = array( 'orderby' => 'rating', 'order' => 'DESC' );
		$this->assertSame( array( $first, $second ), $this->ids( FeaturedVehicles::class, $price ) );
		$this->assertSame( array( $second, $first ), $this->ids( FeaturedVehicles::class, $rating ) );

		update_post_meta( $second, MetaKeys::VEHICLE_PRICE_PER_DAY, '50' );
		$this->assertSame( array( $second, $first ), $this->ids( FeaturedVehicles::class, $price ) );

		update_post_meta( $first, MetaKeys::VEHICLE_RATING_AVERAGE, '5' );
		$this->assertSame( array( $first, $second ), $this->ids( FeaturedVehicles::class, $rating ) );
	}

	/**
	 * Hand-picked vehicles keep the order they were picked in.
	 */
	public function test_featured_ids_keep_their_own_order(): void {
		$a = $this->vehicle( '2026-01-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '10' ) );
		$b = $this->vehicle( '2026-02-01', array( MetaKeys::VEHICLE_PRICE_PER_DAY => '20' ) );

		$this->assertSame( array( $b, $a ), $this->ids( FeaturedVehicles::class, array( 'ids' => "$b,$a", 'orderby' => 'price', 'order' => 'ASC' ) ) );
	}
}
