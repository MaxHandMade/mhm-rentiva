<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Helpers;

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rating sort helper intentionally uses bounded aggregate/meta queries for score computation.



use MHMRentiva\Admin\Core\MetaKeys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rating Sort & Filter Helper
 *
 * Central helper for sorting and filtering vehicles by rating metrics.
 * Used by VehiclesList, VehiclesGrid shortcodes and their Gutenberg block counterparts.
 *
 * Sorting Strategy: Uses persisted post meta values for SQL-level sorting via WP_Query.
 * No N+1 queries — all sorting happens at the database level.
 *
 * @since 4.7.0
 * @package MHMRentiva\Admin\Vehicle\Helpers
 */
final class RatingSortHelper {

	/**
	 * Known rating-based orderby keys
	 *
	 * @var array<string, string>
	 */
	public const ORDERBY_META_MAP = array(
		'rating'         => '_mhmrentiva_rating_average',
		'rating_average' => '_mhmrentiva_rating_average',
		'rating_count'   => '_mhmrentiva_rating_count',
		'confidence'     => '_mhmrentiva_confidence_score',
	);

	/**
	 * Compute confidence score from rating average and count.
	 *
	 * Formula: (avg * 1000) + min(cnt, 999)
	 * - Average dominates: a 4.5-star vehicle always outranks a 3.0-star vehicle
	 * - Count is tie-breaker: among equal averages, more reviews rank higher
	 * - Capped at 999 to prevent count from overflowing into the next average tier
	 *
	 * Examples:
	 *   avg=4.5, cnt=12  → 4512
	 *   avg=4.5, cnt=3   → 4503
	 *   avg=3.0, cnt=50  → 3050
	 *   avg=0.0, cnt=0   → 0
	 *
	 * @since 4.7.0
	 *
	 * @param float $average Rating average (0.0–5.0).
	 * @param int   $count   Review count (>= 0).
	 * @return int Computed confidence score.
	 */
	public static function compute_score( float $average, int $count ): int {
		$average = max( 0.0, min( 5.0, $average ) );
		$count   = max( 0, $count );

		return (int) ( ( $average * 1000 ) + min( $count, 999 ) );
	}

	/**
	 * Apply rating-based sort arguments to a WP_Query args array.
	 *
	 * Only acts on known rating orderby keys. Non-rating keys pass through untouched
	 * (title, date, price, featured...: apply_field_sort_args()).
	 *
	 * A vehicle nobody has reviewed stays in the listing, after the rated ones
	 * when the order is descending.
	 *
	 * Tie-breaking order:
	 * 1. Primary sort field (meta_value_num)
	 * 2. post_date DESC (newer first)
	 * 3. ID DESC (deterministic)
	 *
	 * @since 4.7.0
	 *
	 * @param array  $args    WP_Query args array (modified by reference).
	 * @param string $orderby The orderby value from shortcode attributes.
	 * @param string $order   Sort direction: 'ASC' or 'DESC'.
	 * @return void
	 */
	public static function apply_sort_args( array &$args, string $orderby, string $order = 'DESC' ): void {
		$orderby = strtolower( trim( $orderby ) );
		$order   = strtoupper( trim( $order ) );

		if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			$order = 'DESC';
		}

		if ( ! isset( self::ORDERBY_META_MAP[ $orderby ] ) ) {
			return; // Not a rating key — let WP_Query handle natively
		}

		$meta_key = self::ORDERBY_META_MAP[ $orderby ];

		// DECIMAL: a NUMERIC (SIGNED) cast reads 4.8 and 4.1 as the same 4.
		$args['meta_query'][] = self::optional_sort_clause( 'mhmrentiva_rating_sort', $meta_key, 'DECIMAL(10,2)' );

		// Compound orderby with tie-breakers
		$args['orderby'] = array(
			'mhmrentiva_rating_sort' => $order,
			'date'                   => 'DESC',
			'ID'                     => 'DESC',
		);

		// Remove the simple 'order' key — compound orderby defines direction per-field
		unset( $args['order'] );
	}

	/**
	 * Sort a vehicle listing by price, featured, title, date, newest or
	 * popularity: the `orderby` values the listings offer besides the rating
	 * ones. Any other value passes through untouched.
	 *
	 * Newest and popularity name their own direction, so `order` does not apply:
	 * the list block's default order is ascending, and "Newest" came out oldest
	 * first.
	 *
	 * A named meta_query clause and a compound orderby, not a top-level
	 * 'meta_key'. 'date' and 'ID' order the equal vehicles, as above: without
	 * them the limit keeps different ones from view to view.
	 *
	 * Price: 'DECIMAL(10,2)' keeps the cents a NUMERIC (SIGNED) cast drops. A
	 * vehicle without a price is left out.
	 *
	 * Featured: a vehicle whose screen was never saved has no row for it, and is
	 * as little featured as one that says '0'.
	 *
	 * @param array  $args    WP_Query args array (modified by reference).
	 * @param string $orderby The orderby value from shortcode attributes.
	 * @param string $order   Sort direction: 'ASC' or 'DESC'.
	 */
	public static function apply_field_sort_args( array &$args, string $orderby, string $order = 'ASC' ): void {
		$orderby = strtolower( trim( $orderby ) );
		$order   = 'DESC' === strtoupper( trim( $order ) ) ? 'DESC' : 'ASC';
		$ties    = array(
			'date' => 'DESC',
			'ID'   => 'DESC',
		);

		if ( 'price' === $orderby ) {
			$args['meta_query']['price_sort'] = array(
				'key'     => MetaKeys::VEHICLE_PRICE_PER_DAY,
				'type'    => 'DECIMAL(10,2)',
				'compare' => 'EXISTS',
			);
			$args['orderby']                  = array( 'price_sort' => $order ) + $ties;
		} elseif ( 'featured' === $orderby ) {
			$args['meta_query'][] = self::optional_sort_clause( 'featured_sort', MetaKeys::VEHICLE_FEATURED );
			$args['orderby']      = array( 'featured_sort' => $order ) + $ties;
		} elseif ( 'title' === $orderby || 'date' === $orderby ) {
			$args['orderby'] = array( $orderby => $order ) + $ties;
		} elseif ( 'newest' === $orderby ) {
			$args['orderby'] = $ties;
		} elseif ( 'popularity' === $orderby ) {
			$args['orderby'] = array( 'comment_count' => 'DESC' ) + $ties;
		}
	}

	/**
	 * A meta_query clause to sort by a value some vehicles do not have.
	 *
	 * An EXISTS clause would drop those from the listing, so the NOT EXISTS
	 * clause is the one sorted by: it is a LEFT JOIN on the key, which holds the
	 * value where there is one and NULL where there is none.
	 *
	 * @param string $name     Clause name to use in 'orderby'.
	 * @param string $meta_key Meta key to sort by.
	 * @param string $type     Meta type to cast to.
	 * @return array<int|string, mixed>
	 */
	private static function optional_sort_clause( string $name, string $meta_key, string $type = 'CHAR' ): array {
		return array(
			'relation' => 'OR',
			array(
				'key'     => $meta_key,
				'compare' => 'EXISTS',
			),
			$name      => array(
				'key'     => $meta_key,
				'type'    => $type,
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Apply rating-based filter arguments to a WP_Query args array.
	 *
	 * Supports:
	 * - min_rating: Minimum rating average (float 1.0–5.0)
	 * - min_reviews: Minimum review count (int >= 1)
	 *
	 * Empty/zero values are ignored (opt-in filtering).
	 *
	 * @since 4.7.0
	 *
	 * @param array $args WP_Query args array (modified by reference).
	 * @param array $atts Shortcode attributes containing filter values.
	 * @return void
	 */
	public static function apply_filter_args( array &$args, array $atts ): void {
		$min_rating  = isset( $atts['min_rating'] ) ? (float) $atts['min_rating'] : 0.0;
		$min_reviews = isset( $atts['min_reviews'] ) ? (int) $atts['min_reviews'] : 0;

		if ( $min_rating <= 0.0 && $min_reviews <= 0 ) {
			return; // No filters active
		}

		if ( ! isset( $args['meta_query'] ) ) {
			$args['meta_query'] = array();
		}

		// Ensure 'AND' relation for combining with existing meta queries
		if ( ! isset( $args['meta_query']['relation'] ) ) {
			$args['meta_query']['relation'] = 'AND';
		}

		if ( $min_rating > 0.0 ) {
			$min_rating           = min( 5.0, $min_rating );
			$args['meta_query'][] = array(
				'key'     => MetaKeys::VEHICLE_RATING_AVERAGE,
				'value'   => $min_rating,
				'type'    => 'DECIMAL(2,1)',
				'compare' => '>=',
			);
		}

		if ( $min_reviews > 0 ) {
			$args['meta_query'][] = array(
				'key'     => MetaKeys::VEHICLE_RATING_COUNT,
				'value'   => $min_reviews,
				'type'    => 'NUMERIC',
				'compare' => '>=',
			);
		}
	}

	/**
	 * Check if a given orderby value is a rating-based sort key.
	 *
	 * @since 4.7.0
	 *
	 * @param string $orderby The orderby value to check.
	 * @return bool True if this is a rating sort key.
	 */
	public static function is_rating_sort( string $orderby ): bool {
		return isset( self::ORDERBY_META_MAP[ strtolower( trim( $orderby ) ) ] );
	}

	/**
	 * Prevent instantiation.
	 */
	private function __construct() {}
}
