<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core;

use MHMRentiva\Admin\Core\Utilities\SiteLanguages;

if (!defined('ABSPATH')) {
    exit;
}



// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded application queries are intentional in this module.



if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Global Shortcode URL Manager
 *
 * Dynamic URL management for all shortcodes.
 * Provides a robust way to locate pages containing specific shortcodes.
 *
 * @since 4.0.0
 */
final class ShortcodeUrlManager {



	/**
	 * Cache group for shortcode mappings.
	 */
	private const CACHE_GROUP = 'mhmrentiva_shortcodes';

	/** On a multilingual site, how many pages with one shortcode are looked at. */
	private const PAGES_LOOKED_AT = 200;

	/**
	 * Rentiva Elementor widget names (get_name()) per shortcode. A page built with
	 * Elementor keeps these in `_elementor_data`, not in post_content.
	 */
	private const ELEMENTOR_WIDGETS = array(
		'rentiva_availability_calendar' => array( 'rv-availability-calendar' ),
		'rentiva_booking_form'          => array( 'rv-booking-form' ),
		'rentiva_contact'               => array( 'rv-contact-form' ),
		'rentiva_featured_vehicles'     => array( 'mhmrentiva_featured_vehicles' ),
		'rentiva_my_bookings'           => array( 'rv-my-bookings' ),
		'rentiva_my_favorites'          => array( 'rv-my-favorites' ),
		'rentiva_payment_history'       => array( 'rv-payment-history' ),
		'rentiva_search_results'        => array( 'rv-search-results' ),
		'rentiva_testimonials'          => array( 'rv-testimonials' ),
		'rentiva_unified_search'        => array( 'rv-vehicle-search' ),
		'rentiva_user_dashboard'        => array( 'rv-user-dashboard' ),
		'rentiva_vehicle_comparison'    => array( 'rv-vehicle-comparison' ),
		'rentiva_vehicle_details'       => array( 'rv-vehicle-details' ),
		'rentiva_vehicle_rating_form'   => array( 'rv-vehicle-rating' ),
		'rentiva_vehicles_grid'         => array( 'mhmrentiva_vehicles_grid' ),
		'rentiva_vehicles_list'         => array( 'mhmrentiva_vehicles_list' ),
	);

	/**
	 * Static cache for the current request, by shortcode and visitor language.
	 *
	 * @var array<string, string>
	 */
	private static array $runtime_cache = array();

	/**
	 * Missing shortcodes to be notified in admin.
	 *
	 * @var array<string>
	 */
	private static array $missing_notices = array();

	/**
	 * Get page URL for a specific shortcode, in the visitor's language on a
	 * multilingual site.
	 *
	 * @param string $shortcode Shortcode name (e.g. 'rentiva_my_account')
	 * @return string Validated Page URL
	 */
	public static function get_page_url( string $shortcode ): string {
		// 1. Check runtime cache
		$cache_key = $shortcode . '|' . SiteLanguages::visitor_language();
		if ( isset( self::$runtime_cache[ $cache_key ] ) ) {
			return self::$runtime_cache[ $cache_key ];
		}

		// 2. PRIORITY: Check Plugin Settings for manual URL override
		$settings    = get_option( 'mhmrentiva_settings', array() );
		$setting_key = self::get_setting_key_for_shortcode( $shortcode );

		if ( $setting_key && ! empty( $settings[ $setting_key ] ) ) {
			$url                               = esc_url( self::url_for_visitor( (string) $settings[ $setting_key ] ) );
			self::$runtime_cache[ $cache_key ] = $url;
			return $url;
		}

		// 3. PHYSICAL PAGE (High Priority): Find page containing the shortcode/block in DB
		// This ensures translated pages (e.g. /favorilerim/) take precedence over dynamic endpoints.
		$page_id = self::get_visitor_page_id( $shortcode );

		if ( $page_id ) {
			$url                               = (string) get_permalink( $page_id );
			self::$runtime_cache[ $cache_key ] = $url;
			return $url;
		}

		// 4. DYNAMIC ENDPOINT: Allow external modules (e.g., WooCommerceIntegration)
		/**
		 * Filter the URL for a specific shortcode.
		 *
		 * @since 4.0.0
		 * @param string|null $dynamic_url The URL provided by external modules. Default null.
		 * @param string      $shortcode   The shortcode tag being requested.
		 */
		$dynamic_url = apply_filters( 'mhmrentiva_shortcode_url', null, $shortcode );

		if ( ! empty( $dynamic_url ) ) {
			// Ensure it's a valid URL
			$url                               = esc_url( (string) $dynamic_url );
			self::$runtime_cache[ $cache_key ] = $url;
			return $url;
		}

		// 5. FINAL FALLBACK: Register missing notice and return home
		self::register_missing_notice( $shortcode );

		$fallback                          = home_url( '/' );
		self::$runtime_cache[ $cache_key ] = $fallback;
		return $fallback;
	}

	/**
	 * An address typed into the settings, in the visitor's language: when it is
	 * the address of a page here, that page's translation. Any other address, or
	 * one with something added to it, stays as it was typed.
	 */
	private static function url_for_visitor( string $url ): string {
		$default = SiteLanguages::default_language();
		if ( '' === $default ) {
			return $url;
		}
		$page_id = url_to_postid( $url );
		if ( $page_id < 1 || untrailingslashit( (string) get_permalink( $page_id ) ) !== untrailingslashit( $url ) ) {
			return $url;
		}
		$translation = SiteLanguages::page_for_visitor( $page_id );

		return $translation === $page_id ? $url : (string) get_permalink( $translation );
	}

	/**
	 * The page a customer sees a vehicle on, in the visitor's language.
	 *
	 * With a vehicle-details page this is its sub-path (/{details-page}/{slug}/,
	 * served by Plugin::register_vehicle_rewrite_rules()), or, under plain
	 * permalinks, the page with the `mhmrentiva_vehicle_slug` query var. The CPT
	 * permalink (/{url_base}/{slug}/) only 301-redirects there, so a link built
	 * on it costs a hop. Without a details page, or for a vehicle that is not
	 * published (the details page shows published vehicles only), the CPT
	 * permalink is the vehicle page. '' when the id is not a vehicle.
	 *
	 * Every customer-facing vehicle link is built here.
	 */
	public static function vehicle_page_url( int $vehicle_id ): string {
		$vehicle = $vehicle_id > 0 ? get_post( $vehicle_id ) : null;
		if ( ! $vehicle instanceof \WP_Post || 'mhmrentiva_vehicle' !== $vehicle->post_type ) {
			return '';
		}

		$page_id  = 'publish' === $vehicle->post_status && '' !== $vehicle->post_name
			? self::get_visitor_page_id( 'rentiva_vehicle_details' )
			: null;
		$page_url = $page_id ? (string) get_permalink( $page_id ) : '';
		if ( '' === $page_url ) {
			return (string) get_permalink( $vehicle );
		}

		return self::with_vehicle( $page_url, $vehicle->post_name );
	}

	/**
	 * The address of a details page with a vehicle on it.
	 */
	public static function with_vehicle( string $page_url, string $slug ): string {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return add_query_arg( 'mhmrentiva_vehicle_slug', rawurlencode( $slug ), $page_url );
		}

		// A language plugin may keep the language in the query ("?lang=de"): it stays, behind the path.
		$path = substr( $page_url, 0, strcspn( $page_url, '?#' ) );

		return trailingslashit( $path ) . $slug . '/' . substr( $page_url, strlen( $path ) );
	}

	/**
	 * The published pages built with Elementor that hold the shortcode's Rentiva
	 * widget, or the shortcode itself inside an Elementor shortcode/text widget.
	 * A classic page still wins: these come after what post_content found.
	 * Only pages Elementor still renders (_elementor_edit_mode = builder) count: a
	 * page switched back to the classic editor keeps its stale _elementor_data.
	 * A page the plugin created wins, then the oldest: Elementor users drop the
	 * same widget onto later landing pages (often with a fixed vehicle), and the
	 * newest of those must not take over the site-wide page.
	 *
	 * @param string $shortcode Shortcode name.
	 * @param int    $limit     How many at most.
	 * @return array<int, int> Page IDs, the best first.
	 */
	private static function find_elementor_pages( string $shortcode, int $limit ): array {
		global $wpdb;

		/**
		 * Elementor widget names (get_name()) that render this shortcode, so an
		 * add-on can name its own widgets.
		 *
		 * @param string[] $names     Widget names.
		 * @param string   $shortcode Shortcode tag.
		 */
		$names = (array) apply_filters( 'mhmrentiva_elementor_widgets_for_shortcode', self::ELEMENTOR_WIDGETS[ $shortcode ] ?? array(), $shortcode );
		$names = array_values( array_filter( array_map( 'strval', $names ), static fn ( string $n ): bool => 1 === preg_match( '/^[a-z0-9_-]+$/', $n ) ) );

		$regex = '\[' . $shortcode . '(\]| |=)';
		if ( array() !== $names ) {
			$regex .= '|"widgetType":"(' . implode( '|', $names ) . ')"';
		}

		$pages = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
                  INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data'
                  INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = '_elementor_edit_mode' AND e.meta_value = 'builder'
                  LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_mhmrentiva_auto_created'
                  WHERE p.post_type = 'page'
                  AND p.post_status = 'publish'
                  AND m.meta_value REGEXP %s
                  ORDER BY a.meta_id IS NULL ASC, p.post_date ASC
                  LIMIT %d",
				$regex,
				$limit
			)
		);

		return array_map( 'intval', $pages );
	}

	/**
	 * The published pages that show the shortcode through a pattern: the
	 * page holds only a reference (a block theme's page is one `wp:pattern`, a
	 * synced pattern one `wp:block`), so its own content does not name it.
	 *
	 * @param string $regex What to look for, as get_pages() searches it.
	 * @param int    $limit How many at most.
	 * @return array<int, int> Page IDs, the newest first.
	 */
	private static function find_pattern_pages( string $regex, int $limit ): array {
		global $wpdb;

		$pages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
                  WHERE post_type = 'page'
                  AND post_status = 'publish'
                  AND post_content REGEXP %s
                  ORDER BY post_date DESC",
				'<!--[[:space:]]+wp:(pattern|block)[[:space:]]'
			)
		);
		$known = array();
		$found = array();
		foreach ( $pages as $page ) {
			if ( count( $found ) >= $limit ) {
				break;
			}
			if ( self::shows_through_patterns( (string) $page->post_content, '~' . $regex . '~', $known ) ) {
				$found[] = (int) $page->ID;
			}
		}

		return $found;
	}

	/**
	 * Whether a pattern this content refers to, or one inside it, matches.
	 *
	 * @param string              $content Block markup.
	 * @param string              $regex   PCRE.
	 * @param array<string, bool> $known   Answers so far by reference; false while a
	 *                                     pattern is being read, so a circle ends.
	 */
	private static function shows_through_patterns( string $content, string $regex, array &$known ): bool {
		preg_match_all( '~<!--\s+wp:(pattern|block)\s+(\{(?:(?!-->).)*?\})\s+/?-->~s', $content, $references, PREG_SET_ORDER );
		foreach ( $references as $reference ) {
			$attributes = json_decode( $reference[2], true );
			$name       = $attributes[ 'pattern' === $reference[1] ? 'slug' : 'ref' ] ?? '';
			$name       = is_scalar( $name ) ? (string) $name : '';
			$key        = $reference[1] . ':' . $name;
			if ( ! isset( $known[ $key ] ) ) {
				$known[ $key ] = false;
				$inner         = '';
				if ( 'pattern' === $reference[1] ) {
					$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( $name );
					$inner   = (string) ( $pattern['content'] ?? '' );
				} else {
					$block = (int) $name > 0 ? get_post( (int) $name ) : null;
					$inner = $block && 'wp_block' === $block->post_type && 'publish' === $block->post_status && '' === $block->post_password ? $block->post_content : '';
				}
				$known[ $key ] = 1 === preg_match( $regex, $inner ) || self::shows_through_patterns( $inner, $regex, $known );
			}
			if ( $known[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find page ID containing the shortcode OR Gutenberg block: the site's own
	 * page, the same in every request. On a multilingual site that is the one in
	 * the default language; a link for a visitor takes get_visitor_page_id().
	 *
	 * @param string $shortcode Shortcode name.
	 * @return int|null Page ID or null if not found.
	 */
	public static function get_page_id( string $shortcode ): ?int {
		return self::get_pages( $shortcode )[''] ?? null;
	}

	/**
	 * The page of a shortcode in the visitor's language, the site's own page when
	 * that language has none.
	 */
	public static function get_visitor_page_id( string $shortcode ): ?int {
		$pages = self::get_pages( $shortcode );

		return $pages[ SiteLanguages::visitor_language() ] ?? $pages[''] ?? null;
	}

	/**
	 * The page of a shortcode in every language, the site's own page first.
	 *
	 * @return array<int, int>
	 */
	public static function get_page_ids( string $shortcode ): array {
		return array_values( array_unique( self::get_pages( $shortcode ) ) );
	}

	/**
	 * Whether this request is the page of the shortcode, in any language.
	 */
	public static function is_shortcode_page( string $shortcode ): bool {
		$pages = self::get_page_ids( $shortcode );

		// is_page( array() ) would be true on every page.
		return array() !== $pages && is_page( $pages );
	}

	/**
	 * The published page of a shortcode by language; '' is the site's own page.
	 *
	 * @return array<string, int>
	 */
	private static function get_pages( string $shortcode ): array {
		global $wpdb;

		// A theme's patterns are registered at init 10. An earlier caller (the
		// account endpoints) gets the answer without them, remembered apart, so it
		// is the same on every request.
		$init      = $GLOBALS['wp_filter']['init'] ?? null;
		$patterns  = did_action( 'init' ) && ( ! doing_action( 'init' ) || ( $init instanceof \WP_Hook && (int) $init->current_priority() > 10 ) );
		$default   = SiteLanguages::default_language();
		$cache_key = self::cache_key( $shortcode, ! $patterns, $default );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			// A remembered miss (empty): on an Elementor site the fallback scans every
			// page's _elementor_data, too costly to repeat on each request.
			if ( array() === $cached ) {
				return array();
			}
			// Validate that the cached pages still exist and are published
			$published = array_filter( $cached, static fn ( $id ): bool => 'publish' === get_post_status( (int) $id ) );
			if ( isset( $published[''] ) ) {
				return $published;
			}
			// Cache is stale or invalid, clear it and force re-query
			wp_cache_delete( $cache_key, self::CACHE_GROUP );
		}

		// Calculate Block Slug (e.g. rentiva_vehicles_grid -> vehicles-grid)
		$block_slug = str_replace( '_', '-', str_replace( 'rentiva_', '', $shortcode ) );

		// Search for shortcode ([rentiva_...]) OR Gutenberg Block (<!-- wp:mhm-rentiva/... -->)
		// Regex explanation:
		// 1. \[shortcode(\]| |=)  -> Matches [shortcode] or [shortcode attr=...]
		// 2. <!-- wp:mhm-rentiva/slug + whitespace or / -> the whole block name, never a prefix
		//    (mhm-rentiva/search must not match mhm-rentiva/search-results)
		$regex = '\[' . $shortcode . '(\]| |=)|<!-- wp:mhm-rentiva/' . $block_slug . '[[:space:]/]';

		// One page answers for a site in one language. With more, every page that
		// shows the shortcode is looked at, each language picks from them.
		$limit = '' === $default ? 1 : self::PAGES_LOOKED_AT;
		$found = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
                  WHERE post_type = 'page'
                  AND post_status = 'publish'
                  AND post_content REGEXP %s
                  ORDER BY post_date DESC
                  LIMIT %d",
					$regex,
					$limit
				)
			)
		);
		if ( $patterns && count( $found ) < $limit ) {
			$found = array_merge( $found, self::find_pattern_pages( $regex, $limit ) );
		}
		if ( count( $found ) < $limit ) {
			$found = array_merge( $found, self::find_elementor_pages( $shortcode, $limit ) );
		}

		$pages = self::by_language( array_values( array_unique( $found ) ), $default );
		wp_cache_set( $cache_key, $pages, self::CACHE_GROUP, array() === $pages ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS );

		return $pages;
	}

	/**
	 * One page per language out of the pages that show a shortcode.
	 *
	 * The site's own page is the first one in the default language (the first of
	 * all when there is none), and a language takes that page's translation
	 * before another page of its own.
	 *
	 * @param array<int, int> $found    Page IDs, the best first.
	 * @param string          $default  The default language, '' on a site with one.
	 * @return array<string, int>
	 */
	private static function by_language( array $found, string $default ): array {
		if ( array() === $found ) {
			return array();
		}
		$first = array();
		if ( '' !== $default ) {
			foreach ( $found as $page_id ) {
				$first += array( SiteLanguages::language_of( $page_id ) => $page_id );
			}
			unset( $first[''] );
		}
		$pages = array( '' => $first[ $default ] ?? $found[0] );
		foreach ( $first as $language => $page_id ) {
			$translation        = SiteLanguages::translation( $pages[''], (string) $language );
			$pages[ $language ] = in_array( $translation, $found, true ) ? $translation : $page_id;
		}

		return $pages;
	}

	/**
	 * Get all supported shortcodes.
	 *
	 * @return array<string>
	 */
	public static function get_all_shortcodes(): array {
		$shortcodes = array(
			'rentiva_my_bookings',
			'rentiva_my_favorites',
			'rentiva_payment_history',
			'rentiva_booking_form',
			'rentiva_availability_calendar',
			'rentiva_vehicle_details',
			'rentiva_vehicles_grid',
			'rentiva_vehicles_list',
			'rentiva_vehicle_comparison',
			'rentiva_unified_search',
			'rentiva_search_results',
			'rentiva_contact',
			'rentiva_testimonials',
			'rentiva_vehicle_rating_form',
			'rentiva_featured_vehicles',
		);

		return array_values( apply_filters( 'mhmrentiva_shortcode_url_tags', $shortcodes ) );
	}

	/**
	 * Check if a page exists for a specific shortcode.
	 *
	 * @param string $shortcode
	 * @return bool
	 */
	public static function page_exists( string $shortcode ): bool {
		return self::get_page_id( $shortcode ) !== null;
	}

	/**
	 * Get all pages containing supported shortcodes.
	 *
	 * @return array<string, array{id: int|null, url: string}>
	 */
	public function get_all_pages(): array {
		$pages = array();
		foreach ( self::get_all_shortcodes() as $shortcode ) {
			$page_id = self::get_page_id( $shortcode );
			$url     = self::get_page_url( $shortcode );

			// Check if URL is custom (not just the fallback home URL)
			$is_fallback = ( $url === home_url( '/' ) );
			$has_url     = ! empty( $url ) && ! $is_fallback;

			$pages[ $shortcode ] = array(
				'id'      => $page_id,
				'url'     => $url,
				'has_url' => $has_url, // Flag to indicate valid URL exists even if ID is null
			);
		}
		return $pages;
	}

	/**
	 * Map shortcodes to setting keys.
	 *
	 * @param string $shortcode
	 * @return string|null
	 */
	private static function get_setting_key_for_shortcode( string $shortcode ): ?string {
		$mapping = array(
			'rentiva_booking_form'          => 'mhmrentiva_booking_url',
			'rentiva_my_bookings'           => 'mhmrentiva_my_bookings_url',
			'rentiva_my_favorites'          => 'mhmrentiva_my_favorites_url',
			'rentiva_payment_history'       => 'mhmrentiva_payment_history_url',
			'rentiva_vehicles_list'         => 'mhmrentiva_vehicles_list_url',
			'rentiva_vehicles_grid'         => 'mhmrentiva_vehicles_grid_url',
			'rentiva_unified_search'        => 'mhmrentiva_unified_search_url',
			'rentiva_search_results'        => 'mhmrentiva_search_results_url',
			'rentiva_contact'               => 'mhmrentiva_contact_url',
			'rentiva_availability_calendar' => 'mhmrentiva_availability_calendar_url',
		);

		return $mapping[ $shortcode ] ?? null;
	}

	/**
	 * Queue a missing shortcode notice for admin display.
	 *
	 * @param string $shortcode
	 */
	private static function register_missing_notice( string $shortcode ): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$transient_key = 'mhmrentiva_miss_sc_' . md5( $shortcode );
		if ( get_transient( $transient_key ) ) {
			return;
		}

		self::$missing_notices[] = $shortcode;

		// Ensure the hook is added only once.
		if ( ! has_action( 'admin_notices', array( self::class, 'display_admin_notices' ) ) ) {
			add_action( 'admin_notices', array( self::class, 'display_admin_notices' ) );
		}

		set_transient( $transient_key, true, HOUR_IN_SECONDS );
	}

	/**
	 * Display collected admin notices.
	 *
	 * @internal Hooked to admin_notices
	 */
	public static function display_admin_notices(): void {
		foreach ( array_unique( self::$missing_notices ) as $shortcode ) {
			echo '<div class="notice notice-warning is-dismissible">';
			echo '<p><strong>' . esc_html__( 'MHM Rentiva:', 'mhm-rentiva' ) . '</strong> ';
			printf(
				/* translators: %s: shortcode name */
				esc_html__( 'No page found containing the [%s] shortcode. ', 'mhm-rentiva' ),
				'<code>' . esc_html( $shortcode ) . '</code>'
			);
			echo '<a href="' . esc_url( admin_url( 'post-new.php?post_type=page' ) ) . '">';
			echo esc_html__( 'Create a new page and add the shortcode.', 'mhm-rentiva' );
			echo '</a>';
			echo '</p>';
			echo '</div>';
		}
	}

	/**
	 * Clear all or specific shortcode cache.
	 *
	 * @param string|null $shortcode Specific shortcode or null for all.
	 */
	public static function clear_cache( ?string $shortcode = null ): void {
		$shortcodes = $shortcode ? array( $shortcode ) : self::get_all_shortcodes();

		foreach ( $shortcodes as $sc ) {
			foreach ( array_unique( array( '', SiteLanguages::default_language() ) ) as $default ) {
				wp_cache_delete( self::cache_key( $sc, false, $default ), self::CACHE_GROUP );
				wp_cache_delete( self::cache_key( $sc, true, $default ), self::CACHE_GROUP );
			}
			delete_transient( 'mhmrentiva_miss_sc_' . md5( $sc ) );
		}

		// An add-on's shortcodes are not in the list: every answer goes.
		if ( null === $shortcode ) {
			wp_cache_set_last_changed( self::CACHE_GROUP );
		}

		self::$runtime_cache = array();
	}

	/**
	 * Where the pages of a shortcode are remembered.
	 *
	 * @param bool   $early            Whether they were asked before patterns were registered.
	 * @param string $default_language '' on a site with one language.
	 */
	private static function cache_key( string $shortcode, bool $early, string $default_language ): string {
		return ( $early ? 'pages_early_' : 'pages_' ) . $shortcode . ':' . $default_language . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Forget the page lookups when a page or a synced pattern is saved: the new
	 * content may show a shortcode, and the old one may have.
	 *
	 * @param int $post_id
	 */
	public static function clear_cache_on_page_update( int $post_id ): void {
		if ( in_array( get_post_type( $post_id ), array( 'page', 'wp_block' ), true ) ) {
			self::clear_cache();
		}
	}
}
