<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Samples;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Vehicle\PostType\Vehicle;

/**
 * A sample vehicle is on show, not for rent. Only who runs the site can book
 * one, to try the site out.
 *
 * Asked wherever a visitor could rent, up to the moment of payment and never
 * after it: a paid order is often finished without a session (a gateway's
 * callback, the thank-you page), where everyone looks like a visitor. Paying
 * for a booking that exists is not asked either: only an administrator could
 * have made it.
 */
final class SampleGate {

	/**
	 * Whether the current user may not rent this vehicle because it is a sample.
	 */
	public static function refuses(int $vehicle_id): bool
	{
		return SampleVehicles::is_sample($vehicle_id) && ! self::may_rent_samples();
	}

	/**
	 * The one sentence every refusal and the vehicle page say.
	 */
	public static function message(): string
	{
		return __('This is a sample vehicle and cannot be rented.', 'mhm-rentiva');
	}

	/**
	 * The samples to leave out of a query that takes only so many vehicles:
	 * dropped after it, they would use up the places of the owner's own.
	 *
	 * @return list<int> Empty for who may rent them.
	 */
	public static function withheld_ids(): array
	{
		if (self::may_rent_samples()) {
			return array();
		}

		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => Vehicle::POST_TYPE,
					'post_status' => 'publish',
					'meta_key'    => SampleVehicles::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the samples of one site, a handful.
					'numberposts' => -1,
					'orderby'     => 'none',
					'fields'      => 'ids',
				)
			)
		);
	}

	private static function may_rent_samples(): bool
	{
		return current_user_can('manage_options');
	}
}
