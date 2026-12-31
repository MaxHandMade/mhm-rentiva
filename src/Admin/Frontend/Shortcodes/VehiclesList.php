<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Vehicle list shortcode uses bounded filter/sort and aggregate lookup queries.



use MHMRentiva\Admin\Core\MetaKeys;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\Helpers\RatingSortHelper;
use MHMRentiva\Admin\Services\FavoritesService;

use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use Exception;



/**
 * Vehicles List Shortcode
 *
 * Displays all vehicles in a list format
 *
 * Usage:
 * - [rentiva_vehicles_list]
 * - [rentiva_vehicles_list limit="6" layout="grid"]
 * - [rentiva_vehicles_list category="sedan" orderby="price"]
 * - [rentiva_vehicles_list featured="1" show_price="1"]
 *
 * @since 3.0.1
 */
final class VehiclesList extends AbstractShortcode {

	/** Renders inside the front-end standard's shell. */
	protected static bool $rvs_shell = true;

	/**
	 * Static cache for booking URL within the same request.
	 */
	private static ?string $booking_url_cache = null;




	/**
	 * Safe sanitize text field that handles null values
	 *
	 * @param mixed $value Input value
	 * @return string
	 */
	public static function sanitize_text_field_safe($value): string
	{
		if ($value === null || $value === '') {
			return '';
		}
		return sanitize_text_field( (string) $value);
	}

	/**
	 * Safe excerpt getter that handles null values
	 */
	public static function get_safe_excerpt(int $post_id): string
	{
		$post = get_post($post_id);
		if (! $post) {
			return '';
		}

		// 1. Prefer manual excerpt
		$text = $post->post_excerpt;

		// 2. Fallback to content
		if (empty($text)) {
			$text = $post->post_content;
		}

		// Clean up
		$text = strip_shortcodes($text);
		$text = wp_strip_all_tags($text);
		$text = str_replace(array( "\r", "\n" ), ' ', $text);

		// Limit to ~160 chars (approx 25 words or strict char limit)
		// User requested 120-160 chars.
		if (mb_strlen($text) > 160) {
			$text = mb_substr($text, 0, 157) . '...';
		}

		return $text;
	}

	/**
	 * Returns shortcode tag
	 */
	protected static function get_shortcode_tag(): string
	{
		return 'rentiva_vehicles_list';
	}

	/**
	 * Returns template file path
	 */
	protected static function get_template_path(): string
	{
		return 'shortcodes/vehicles-list';
	}

	/**
	 * Returns default attributes for template
	 */
	protected static function get_default_attributes(): array
	{
		return array(
			'limit'                => '12',
			'columns'              => '1', // 1, 2, 3, 4 - For list layout
			'orderby'              => 'title', // title, date, price, featured
			'order'                => 'ASC', // ASC, DESC
			'category'             => '', // Vehicle category
			'featured'             => '0', // 0: all, 1: featured only
			'show_image'           => '1',
			'show_title'           => '1',
			'show_price'           => '1',
			'show_features'        => '1',
			'show_rating'          => '1',
			'show_booking_button'  => '1',
			'show_favorite_button' => '1',
			'show_category'        => '1',
			'show_brand'           => '0',
			'show_description'     => '1',
			'show_compare_button'  => '1',
			'image_size'           => 'large',
			'ids'                  => '', // Comma separated vehicle IDs
			'max_features'         => '5',
			'layout'               => 'list', // Card layout: list, grid.
			'class'                => '',
			'custom_css_class'     => '',
			'min_rating'           => '',
			'min_reviews'          => '',
			'button_text'          => '', // Empty: the card's own Book Now / Unavailable.
			'show_rating_count'    => '0',
		);
	}

	/**
	 * Prepares template data
	 */
	protected static function prepare_template_data(array $atts): array
	{
		$vehicles = self::get_vehicles($atts);

		// Attribute Mapping (Block camelCase -> Shortcode snake_case)
		// This ensures block toggles (showTitle) work with PHP logic (show_title)
		$map = array(
			'showTitle'          => 'show_title',
			'showDescription'    => 'show_description',
			'showPrice'          => 'show_price',
			'showFeatures'       => 'show_features',
			'showRating'         => 'show_rating',
			'showBookButton'     => 'show_booking_button',
			'showImage'          => 'show_image',
			'showFavoriteButton' => 'show_favorite_button',
			'showCompareButton'  => 'show_compare_button',
		);

		foreach ($map as $camel => $snake) {
			if (isset($atts[ $camel ])) {
				$atts[ $snake ] = $atts[ $camel ];
			}
		}

		// Inject custom texts from settings
		$text_settings                 = self::get_text();
		$atts['booking_btn_text']      = $atts['booking_btn_text'] ?? $text_settings['book_now'];
		$atts['view_details_btn_text'] = $atts['view_details_btn_text'] ?? $text_settings['view_details'];

		// 1-4 columns; anything else is today's single column. The class is styled in
		// vehicles-list.css (data-columns alone is read by nothing).
		$columns = absint($atts['columns'] ?? 1);
		if ($columns < 1 || $columns > 4) {
			$columns = 1;
		}

		return array(
			'atts'           => $atts,
			'vehicles'       => $vehicles,
			'total_vehicles' => count($vehicles),
			'has_vehicles'   => ! empty($vehicles),
			'columns'        => $columns,
			'columns_class'  => 'rv-vehicles-list--columns-' . $columns,
			'card_layout'    => 'grid' === ( $atts['layout'] ?? 'list' ) ? 'grid' : 'list',
			// Standard wrapper class
			'wrapper_class'  => self::get_wrapper_class($atts),
			'booking_url'    => self::get_booking_url(),
		);
	}

	/**
	 * Gets vehicles
	 */
	private static function get_vehicles(array $atts): array
	{
		$args = array(
			'post_type'      => 'mhmrentiva_vehicle',
			'post_status'    => 'publish',
			'has_password'   => false, // Its own page asks for the password; a list does not name it.
			'posts_per_page' => intval($atts['limit'] ?? 12),
			'orderby'        => $atts['orderby'] ?? 'title',
			'order'          => $atts['order'] ?? 'ASC',
			'meta_query'     => array(
				\MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::get_active_vehicle_meta_query(),
			),
		);

		// Category filter
		if (! empty($atts['category'])) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'mhmrentiva_vehicle_category',
					'field'    => 'slug',
					'terms'    => $atts['category'],
				),
			);
		}

		// Featured filter
		if (( $atts['featured'] ?? '0' ) === '1') {
			$args['meta_query'][] = \MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::get_featured_meta_query();
		}

		// Specific IDs
		if (! empty($atts['ids'])) {
			$args['post__in']       = array_map('intval', explode(',', $atts['ids']));
			$args['posts_per_page'] = -1; // Ignore limit if IDs provided? Or keep limit? Usually verify IDs.
		}

		RatingSortHelper::apply_field_sort_args($args, (string) ( $atts['orderby'] ?? 'title' ), (string) ( $atts['order'] ?? 'ASC' ));

		// Rating-based sorting & filtering (opt-in via shortcode attributes)
		RatingSortHelper::apply_sort_args($args, $atts['orderby'] ?? 'title', $atts['order'] ?? 'ASC');
		RatingSortHelper::apply_filter_args($args, $atts);

		// A rental listing: same service restriction and same extension point as
		// the grid, featured and search-results queries.
		$args     = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::restrict_query_to_service($args, 'rental');
		$args     = apply_filters('mhmrentiva_vehicle_query_args', $args, 'vehicles_list', array(), $atts);
		$args     = RatingSortHelper::apply_exclusions($args);
		$posts    = get_posts(\MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::prefilter_service_clause($args));
		$post_ids = wp_list_pluck($posts, 'ID');

		// Performance: Prime the covers (attachments, their meta and uploaders) for all
		// retrieved vehicles; get_posts() already primes meta/terms for the vehicles.
		// Reading get_post_thumbnail_id() here first would judge each cover uncached.
		\MHMRentiva\Admin\Vehicle\Meta\VehicleGallery::prime_covers(array_map('intval', $post_ids));
		// The cards' pickup points (vendor fallback) in one batch, not one per card.
		\MHMRentiva\Admin\Core\LocationContext::prime_vehicles(array_map('intval', $post_ids));

		$vehicles = array();

		foreach ($posts as $post) {
			$vehicles[] = self::get_vehicle_data_for_shortcode($post->ID, $atts);
		}

		return $vehicles;
	}

	/**
	 * Shortcode register
	 */
	public static function register(): void
	{
		parent::register();

		// AJAX handlers
		// `mhmrentiva_toggle_favorite` is registered by FavoritesService, which
		// owns the behaviour. This class registered it twice more, pointing at a
		// method that only proxies back to that service -- three registrations for
		// one action, resolved by whichever hook happened to run first. Removed;
		// the proxy method stays for any direct caller.
		// Rating functions moved to VehicleRatingForm
		// add_action('wp_ajax_mhmrentiva_submit_rating', [self::class, 'ajax_submit_rating']);
		// add_action('wp_ajax_nopriv_mhmrentiva_submit_rating', [self::class, 'ajax_submit_rating']);
	}

	/**
	 * Override asset handle
	 */
	protected static function get_asset_handle(): string
	{
		return 'mhm-rentiva-vehicles-list';
	}

	/**
	 * Override CSS filename
	 */
	protected static function get_css_filename(): string
	{
		return 'vehicles-list.css';
	}

	/**
	 * Returns CSS dependencies
	 */
	protected static function get_css_dependencies(): array
	{
		return array( 'mhm-rentiva-css-variables', 'mhm-rentiva-vehicle-card-css' );
	}

	/**
	 * The front-end standard card (rvs chain + rvs-card.css) instead of the old
	 * vehicles-list.css / vehicle-card.css, which this surface no longer loads.
	 */
	protected static function enqueue_styles(array $atts = array()): void
	{
		\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_card_styles();
	}

	/**
	 * Returns JS dependencies
	 */
	public static function get_js_dependencies(): array
	{
		return array( 'jquery', 'mhm-rentiva-vehicle-interactions' );
	}

	// ... (skipping to next method)

	/**
	 * Gets single vehicle data (for shortcode)
	 */
	public static function get_vehicle_data_for_shortcode(int $vehicle_id, array $atts): array
	{
		$vehicle = get_post($vehicle_id);
		if (! $vehicle || $vehicle->post_type !== 'mhmrentiva_vehicle') {
			return array();
		}

		$features = self::get_limited_features($vehicle_id, intval($atts['max_features'] ?? 5));
		foreach ($features as &$feature) {
			$feature['svg'] = self::get_feature_icon_svg($feature['icon'] ?? '');
		}

		// Prepare Image Data
		$image_url      = self::get_vehicle_image($vehicle_id, $atts['image_size'] ?? 'large');
		$image_thumb_id = (int) get_post_thumbnail_id($vehicle_id);
		$image_data     = array(
			'url' => $image_url,
			'alt' => get_the_title($vehicle_id),
			'id'  => $image_thumb_id,
		);

		// Prepare Category Data - Standardized (Taxonomy Only)
		$category_name = self::get_vehicle_category($vehicle_id);

		$category_data = array(
			'name' => $category_name,
			'url'  => '#',
		);

		$brand = get_post_meta($vehicle_id, '_mhmrentiva_brand', true) ?: '';

		// Resolve location name for display on vehicle card. Locations come from an
		// add-on via the filter: without one the map stays empty and the card falls
		// back to the city meta below, so no location UI renders.
		static $location_map = null;
		if ($location_map === null) {
			$location_map = array();
			foreach (\MHMRentiva\Admin\Core\LocationContext::rental_locations() as $loc) {
				$location_map[ (int) $loc->id ] = (string) $loc->name;
			}
		}
		$vehicle_location_id   = (int) get_post_meta($vehicle_id, '_mhmrentiva_location_id', true);
		$vehicle_location_name = $location_map[ $vehicle_location_id ] ?? '';
		// Fallback to city meta for vendor-submitted vehicles that have no location_id.
		if ('' === $vehicle_location_name) {
			$vehicle_location_name = (string) get_post_meta($vehicle_id, '_mhmrentiva_vehicle_city', true);
		}

		return array(
			'id'            => $vehicle_id,
			'title'         => get_the_title($vehicle_id) ?: '',
			'excerpt'       => self::get_safe_excerpt($vehicle_id),
			'permalink'     => \MHMRentiva\Admin\Core\ShortcodeUrlManager::vehicle_page_url( (int) $vehicle_id),
			'image'         => $image_data, // Standardized key
			'image_url'     => $image_url, // Keep for backward compatibility if needed locally
			'price'         => self::get_vehicle_price($vehicle_id),
			'features'      => $features,
			'category'      => $category_data, // Standardized key
			'brand'         => $brand,
			'booking_url'   => self::get_booking_url(),
			'rating'        => self::get_vehicle_rating($vehicle_id),
			'availability'  => self::check_vehicle_availability($vehicle_id),
			'badge'         => self::get_vehicle_badge($vehicle_id),
			'is_featured'   => get_post_meta($vehicle_id, MetaKeys::VEHICLE_FEATURED, true) === '1',
			'is_favorite'   => self::is_favorite($vehicle_id),
			'location_name' => $vehicle_location_name,
			'location_id'   => $vehicle_location_id,
		);
	}

	/**
	 * Gets vehicle image
	 */
	public static function get_vehicle_image(int $vehicle_id, ?string $size = null): string
	{
		$image_id = get_post_thumbnail_id($vehicle_id);
		if (! $image_id) {
			return self::get_placeholder_image_url();
		}

		$size      = $size ?: 'large';
		$image_url = wp_get_attachment_image_url($image_id, $size);
		return $image_url ?: self::get_placeholder_image_url();
	}

	/**
	 * Get placeholder image URL with fallback
	 *
	 * Delegates to VehicleDataHelper, which now owns the one copy of this
	 * mechanism (see VehiclesGrid::get_placeholder_image_url() for the same
	 * note). This class's DEFAULT_PLACEHOLDER_IMAGE constant went with the
	 * body -- both of its call sites went through this method, so nothing read
	 * it any more.
	 */
	private static function get_placeholder_image_url(): string
	{
		return \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_placeholder_image_url();
	}

	/**
	 * Gets vehicle price. A vehicle without a daily price has none here
	 * either: 0 and "Price on request", as the card shows (RvsCardView::price()),
	 * never an invented figure.
	 */
	public static function get_vehicle_price(int $vehicle_id): array
	{
		$daily_price = max(0.0, (float) VehicleDataHelper::get_price_per_day($vehicle_id));

		return array(
			'raw'       => $daily_price,
			'daily'     => $daily_price,
			'has_price' => $daily_price > 0,
			'currency'  => \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_currency', 'USD'),
			'symbol'    => CurrencyHelper::get_currency_symbol(),
			'formatted' => $daily_price > 0
				? self::format_price_with_position($daily_price)
				: __('Price on request', 'mhm-rentiva'),
		);
	}

	/**
	 * Format price with currency position
	 */
	private static function format_price_with_position(float $price): string
	{
		return CurrencyHelper::format_price($price, 0);
	}

	/**
	 * Gets vehicle features
	 */
	public static function get_vehicle_features(int $vehicle_id): array
	{
		return VehicleFeatureHelper::collect_items($vehicle_id);
	}

	/**
	 * Gets limited vehicle features
	 */
	public static function get_limited_features(int $vehicle_id, int $limit = 5): array
	{
		$features = self::get_vehicle_features($vehicle_id);
		if ($limit > 0 && count($features) > $limit) {
			return array_slice($features, 0, $limit);
		}
		return $features;
	}

	/**
	 * Gets vehicle category
	 */
	public static function get_vehicle_category(int $vehicle_id): string
	{
		$category = (string) get_post_meta($vehicle_id, MetaKeys::VEHICLE_CATEGORY, true);
		if ($category !== '') {
			return $category;
		}

		$terms = get_the_terms($vehicle_id, 'mhmrentiva_vehicle_category');
		if (is_array($terms) && ! empty($terms)) {
			$first = reset($terms);
			if ($first instanceof \WP_Term && $first->name !== '') {
				return (string) $first->name;
			}
		}

		return '';
	}

	/**
	 * Gets all data for vehicle (for favorites page)
	 */
	public static function get_vehicle_data(int $vehicle_id): ?array
	{
		$vehicle_post = get_post($vehicle_id);
		if (! $vehicle_post || $vehicle_post->post_type !== 'mhmrentiva_vehicle') {
			return null;
		}

		return array(
			'id'           => $vehicle_id,
			'title'        => $vehicle_post->post_title,
			'image'        => self::get_vehicle_image($vehicle_id),
			'price'        => self::get_vehicle_price($vehicle_id),
			'features'     => self::get_vehicle_features($vehicle_id),
			'rating'       => self::get_vehicle_rating($vehicle_id),
			'availability' => self::check_vehicle_availability($vehicle_id),
			'badge'        => self::get_vehicle_badge($vehicle_id),
			'category'     => self::get_vehicle_category($vehicle_id),
			'booking_url'  => self::get_booking_url(),
		);
	}

	/**
	 * Get vehicle rating
	 */
	/**
	 * Get vehicle rating
	 */
	public static function get_vehicle_rating(int $vehicle_id): array
	{
		return \MHMRentiva\Admin\Vehicle\Helpers\RatingHelper::get_rating($vehicle_id);
	}

	/**
	 * Returns SVG for feature icons
	 */
	public static function get_feature_icon_svg(string $icon): string
	{
		switch ($icon) {
			case 'heart-filled':
				return \MHMRentiva\Helpers\Icons::get('heart', array( 'fill' => 'currentColor' ));
			default:
				return \MHMRentiva\Helpers\Icons::get($icon);
		}
	}



	/**
	 * Checks vehicle availability
	 */
	/**
	 * Checks vehicle availability
	 */
	private static function check_vehicle_availability(int $vehicle_id): array
	{
		$status = get_post_meta($vehicle_id, MetaKeys::VEHICLE_STATUS, true);

		// Fallback for older data or if status is not set (DEV MODE ONLY)
		if (empty($status) && \MHMRentiva\Admin\Core\Utilities\MetaQueryHelper::is_migration_fallback_active()) {
			$old_availability = get_post_meta($vehicle_id, '_mhmrentiva_vehicle_availability', true);
			// Handle legacy values
			if ($old_availability === '0' || $old_availability === 'passive' || $old_availability === 'inactive') {
				$status = 'inactive';
			} elseif ($old_availability === '1' || $old_availability === 'active') {
				$status = 'active';
			} elseif ($old_availability === 'maintenance') {
				$status = 'maintenance';
			} else {
				$status = 'active'; // Default
			}
		}

		if (empty($status)) {
			$status = 'active'; // Final Production Fallback
		}

		$is_available = ( $status === 'active' );

		return array(
			'is_available' => $is_available,
			'status'       => $status,
			'text'         => $is_available ? __('Available', 'mhm-rentiva') : __('Out of Order', 'mhm-rentiva'),
		);
	}

	/**
	 * Gets vehicle badge
	 */
	private static function get_vehicle_badge(int $vehicle_id): ?array
	{
		$is_featured = get_post_meta($vehicle_id, MetaKeys::VEHICLE_FEATURED, true) === '1';
		if ($is_featured) {
			return array(
				'text'  => __('Featured', 'mhm-rentiva'),
				'class' => 'featured',
			);
		}

		return null;
	}

	/**
	 * Creates wrapper class
	 */
	private static function get_wrapper_class(array $atts): string
	{
		$classes = array( 'rv-vehicles-list' );

		if (! empty($atts['class'])) {
			$classes[] = sanitize_html_class($atts['class']);
		}

		// custom_css_class may hold several classes. The vehicle card widget maps the
		// same control to `class` as well, so duplicates are printed once.
		foreach (preg_split('/\s+/', (string) ( $atts['custom_css_class'] ?? '' )) ?: array() as $custom) {
			$custom = sanitize_html_class($custom);
			if ('' !== $custom) {
				$classes[] = $custom;
			}
		}

		return implode(' ', array_unique($classes));
	}

	/**
	 * Gets booking URL
	 */
	public static function get_booking_url(): string
	{
		if (null !== self::$booking_url_cache) {
			return self::$booking_url_cache;
		}

		// First check from settings
		$url = SettingsCore::get('mhmrentiva_booking_url', '');
		if (empty($url)) {
			// Check from ShortcodeUrlManager
			if (class_exists('\MHMRentiva\Admin\Core\ShortcodeUrlManager')) {
				$url = \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_url('rentiva_booking_form');
			}
		}

		self::$booking_url_cache = $url ?: home_url('/');
		return self::$booking_url_cache;
	}

	/**
	 * Gets login URL
	 */
	private static function get_login_url(): string
	{
		// First check from settings
		$login_url = SettingsCore::get('mhmrentiva_login_url', '');
		if (! empty($login_url)) {
			return $login_url;
		}

		// No login shortcode exists: get_page_url('rentiva_login') fell back to the home page,
		// so the link never reached a login form.
		return \MHMRentiva\Admin\Frontend\Account\AccountController::get_login_url();
	}

	/**
	 * Gets texts with fallback to i18n defaults
	 */
	private static function get_text(): array
	{
		return array(
			'book_now'               => SettingsCore::get('mhmrentiva_text_book_now', '') ?: __('Book Now', 'mhm-rentiva'),
			'view_details'           => SettingsCore::get('mhmrentiva_text_view_details', '') ?: __('View Details', 'mhm-rentiva'),
			'added_to_favorites'     => SettingsCore::get('mhmrentiva_text_added_to_favorites', '') ?: __('Added to favorites', 'mhm-rentiva'),
			'removed_from_favorites' => SettingsCore::get('mhmrentiva_text_removed_from_favorites', '') ?: __('Removed from favorites', 'mhm-rentiva'),
			'login_required'         => SettingsCore::get('mhmrentiva_text_login_required', '') ?: __('You must be logged in to add to favorites', 'mhm-rentiva'),
		);
	}

	protected static function get_localized_data(): array
	{
		$data          = parent::get_localized_data();
		$data['icons'] = array(
			'heart' => \MHMRentiva\Helpers\Icons::get('heart'),
		);
		return $data;
	}

	/**
	 * AJAX favorite add/remove
	 *
	 * @return void
	 */
	public static function ajax_toggle_favorite(): void
	{
		// Proxy to Service
		if (class_exists(FavoritesService::class)) {
			FavoritesService::ajax_toggle_favorite();
		} else {
			wp_send_json_error(array( 'message' => 'Service not available' ));
		}
	}



	/**
	 * AJAX: Get vehicle ratings
	 */


	/**
	 * Registers AJAX handlers
	 */
	protected static function register_ajax_handlers(): void
	{
	}

	/**
	 * Checks user favorites
	 */
	public static function is_favorite(int $vehicle_id, ?int $user_id = null): bool
	{
		if (! $user_id) {
			$user_id = get_current_user_id();
		}

		if (class_exists(FavoritesService::class)) {
			return FavoritesService::is_favorite($user_id, $vehicle_id);
		}

		// Fallback (should not happen if Service is loaded)
		if (! $user_id) {
			return false;
		}

		$favorites = get_user_meta($user_id, 'mhmrentiva_favorites', true) ?: array();
		return in_array($vehicle_id, $favorites);
	}

	/**
	 * Registers hooks
	 */
	protected static function register_hooks(): void
	{
		parent::register_hooks();
		// Unnecessary page-load cache clearing removed for performance
	}

	/**
	 * Clears shortcode cache (called via hooks or manually)
	 */
	public static function clear_page_cache(): void
	{
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				'_transient_shortcode_rentiva_vehicles_list_%'
			)
		);
	}

	/**
	 * Cache status check
	 */
	protected static function is_caching_enabled(): bool
	{
		// Disable if caching is explicitly turned off via constant
		if (defined('MHMRENTIVA_DISABLE_CACHE') && \MHMRENTIVA_DISABLE_CACHE) {
			return false;
		}

		// Turn off cache in development environment (WP_DEBUG)
		if (defined('WP_DEBUG') && WP_DEBUG) {
			return false;
		}

		// Check if caching is enabled in settings
		if (! SettingsCore::get('mhmrentiva_enable_shortcode_cache', '1')) {
			return false;
		}

		return parent::is_caching_enabled();
	}
}
