<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\PostType;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Core\PostTypes\AbstractPostType;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Vehicle\Taxonomies\VehicleCategory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Vehicle extends AbstractPostType {

	public const POST_TYPE = 'mhmrentiva_vehicle';

	public static function register(): void {
		parent::register();
		add_action( 'pre_get_posts', array( self::class, 'leave_protected_out_of_lists' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'leave_protected_out_of_sitemap' ), 10, 2 );
		add_filter( 'is_post_embeddable', array( self::class, 'do_not_embed_protected' ), 10, 2 );
	}

	/**
	 * `pre_get_posts`: a list page of vehicles only (category archive, feed,
	 * search within vehicles) does not name one with a password, as this plugin's
	 * own lists do not. The vehicle's own address asks for the password.
	 *
	 * @param mixed $query The query.
	 */
	public static function leave_protected_out_of_lists( $query ): void {
		if ( ! $query instanceof \WP_Query || is_admin() || ! $query->is_main_query() || $query->is_singular() ) {
			return;
		}
		$types = array_values( array_filter( (array) $query->get( 'post_type' ) ) );
		if ( array( self::POST_TYPE ) === $types || $query->is_tax( VehicleCategory::TAXONOMY ) ) {
			$query->set( 'has_password', false );
		}
	}

	/**
	 * `wp_sitemaps_posts_query_args`: nor does the sitemap.
	 *
	 * @param mixed $args      Query arguments.
	 * @param mixed $post_type The sitemap's post type.
	 * @return mixed
	 */
	public static function leave_protected_out_of_sitemap( $args, $post_type ) {
		if ( is_array( $args ) && self::POST_TYPE === $post_type ) {
			$args['has_password'] = false;
		}
		return $args;
	}

	/**
	 * `is_post_embeddable`: WordPress answers other sites' embed requests with the
	 * title and the featured image, and asks for no password. The entered password
	 * changes nothing: the asking site keeps the answer.
	 *
	 * @param mixed $embeddable Whether the post may be embedded.
	 * @param mixed $post       The post.
	 * @return mixed
	 */
	public static function do_not_embed_protected( $embeddable, $post ) {
		return $post instanceof \WP_Post && self::POST_TYPE === $post->post_type && '' !== (string) $post->post_password
			? false
			: $embeddable;
	}

	protected static function get_post_type(): string {
		return self::POST_TYPE;
	}

	protected static function get_singular_name(): string {
		return __( 'Vehicle', 'mhm-rentiva' );
	}

	protected static function get_plural_name(): string {
		return __( 'Vehicles', 'mhm-rentiva' );
	}

	protected static function get_menu_icon(): string {
		return 'dashicons-car';
	}

	protected static function get_custom_args(): array {
		$url_base = sanitize_title( SettingsCore::get( 'mhmrentiva_vehicle_url_base', 'vehicle' ) ) ?: 'vehicle';
		return array(
			'public'              => true,
			'publicly_queryable'  => true,
			'show_in_menu'        => false,
			'exclude_from_search' => false,
			// Prefixed, not the bare `vehicle`: query_var lands on WordPress's
			// site-wide public whitelist, where a generic name collides with core
			// and other plugins. `rewrite.slug` below is untouched, so pretty
			// permalinks (/{url_base}/{slug}/) are unaffected.
			'query_var'           => 'mhmrentiva_vehicle',
			'has_archive'         => false,
			'supports'            => self::get_supports_array( array( 'editor', 'thumbnail', 'excerpt', 'comments' ) ),
			'rewrite'             => array(
				'slug'       => $url_base,
				'with_front' => false,
			),
			'map_meta_cap'        => true,
		);
	}
}
