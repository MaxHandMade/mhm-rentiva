<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Samples\REST;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Vehicle\PostType\Vehicle;
use MHMRentiva\Admin\Vehicle\Samples\SampleVehicles;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST surface of the "Delete the sample vehicles" screen: the list, and the
 * delete, which the screen calls until nothing is left to delete.
 */
final class SampleVehiclesController {

	private const NS = 'mhm-rentiva/v1';

	public static function register(): void
	{
		add_action('rest_api_init', array( self::class, 'register_routes' ));
	}

	public static function register_routes(): void
	{
		register_rest_route(
			self::NS,
			'/sample-vehicles',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_list' ),
					'permission_callback' => array( self::class, 'can' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete' ),
					'permission_callback' => array( self::class, 'can' ),
					'args'                => array(
						// Changed samples the owner ticked. An id that is no
						// changed sample is ignored by SampleVehicles::delete().
						'also' => array(
							'type'    => 'array',
							'items'   => array( 'type' => 'integer' ),
							'default' => array(),
						),
					),
				),
			)
		);
	}

	public static function can(): bool
	{
		return current_user_can('manage_options');
	}

	public static function get_list(): WP_REST_Response
	{
		return new WP_REST_Response(self::state());
	}

	public static function delete(WP_REST_Request $request): WP_REST_Response
	{
		$result = SampleVehicles::delete( (array) $request['also']);

		return new WP_REST_Response(array_merge($result, self::state()));
	}

	/**
	 * @return array{groups:array<string, list<array<string, mixed>>>,count:int,own:int}
	 */
	private static function state(): array
	{
		return array(
			'groups' => SampleVehicles::groups(),
			'count'  => SampleVehicles::count(),
			'own'    => self::own_vehicles(),
		);
	}

	/**
	 * Vehicles the owner added, the ones the screen promises not to touch.
	 */
	private static function own_vehicles(): int
	{
		$query = new \WP_Query(
			array(
				'post_type'      => Vehicle::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one count for one screen.
					array(
						'key'     => SampleVehicles::META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}
}
