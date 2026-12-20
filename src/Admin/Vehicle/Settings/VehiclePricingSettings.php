<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Settings;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ✅ VEHICLE PRICING SETTINGS - Configurable Pricing Settings
 *
 * Moves fixed pricing values to central settings
 */
final class VehiclePricingSettings {

	/**
	 * The months and multipliers of get_default_settings()'s seasons, without
	 * their translated names (legacy_season_for_month() must not translate).
	 * Drift guard: PricingCalendarMigrationTest::
	 * test_legacy_default_seasons_match_get_default_settings compares every
	 * preset's months and multiplier with get_default_settings().
	 */
	private const LEGACY_DEFAULT_SEASONS = array(
		'spring' => array(
			'months'     => array( 3, 4, 5 ),
			'multiplier' => 1.0,
		),
		'summer' => array(
			'months'     => array( 6, 7, 8 ),
			'multiplier' => 1.3,
		),
		'autumn' => array(
			'months'     => array( 9, 10, 11 ),
			'multiplier' => 1.1,
		),
		'winter' => array(
			'months'     => array( 12, 1, 2 ),
			'multiplier' => 0.8,
		),
	);

	/**
	 * Default settings
	 */
	public static function get_default_settings(): array {
		return array(
			'seasonal_multipliers' => array(
				'spring' => array(
					'name'        => __( 'Spring', 'mhm-rentiva' ),
					'months'      => array( 3, 4, 5 ),
					'multiplier'  => 1.0,
					'description' => __( 'Standard pricing', 'mhm-rentiva' ),
				),
				'summer' => array(
					'name'        => __( 'Summer', 'mhm-rentiva' ),
					'months'      => array( 6, 7, 8 ),
					'multiplier'  => 1.3,
					'description' => __( 'High season pricing', 'mhm-rentiva' ),
				),
				'autumn' => array(
					'name'        => __( 'Autumn', 'mhm-rentiva' ),
					'months'      => array( 9, 10, 11 ),
					'multiplier'  => 1.1,
					'description' => __( 'Mid season pricing', 'mhm-rentiva' ),
				),
				'winter' => array(
					'name'        => __( 'Winter', 'mhm-rentiva' ),
					'months'      => array( 12, 1, 2 ),
					'multiplier'  => 0.8,
					'description' => __( 'Low season pricing', 'mhm-rentiva' ),
				),
			),

			'currency_settings'    => array(
				'default_currency' => 'USD',
			),

			'deposit_settings'     => array(
				'enable_deposit'          => true,
				'deposit_type'            => 'both', // 'fixed', 'percentage', 'both'
				'allow_no_deposit'        => true,
				'deposit_refund_policy'   => __( 'Deposit is non-refundable, deducted from total rental amount.', 'mhm-rentiva' ),
				'deposit_payment_methods' => array( 'credit_card', 'cash', 'bank_transfer' ),
				'show_deposit_in_listing' => true,
				'show_deposit_in_detail'  => true,
				'required_for_booking'    => false,
			),
		);
	}

	/**
	 * Get settings
	 *
	 * The stored value is whatever is in `mhmrentiva_settings['vehicle_pricing']`,
	 * and that is not guaranteed to be an array: SettingsSanitizer's
	 * programmatic-update path deliberately passes array values through
	 * untouched, and nothing stops an older install or a third-party
	 * `update_option()` from leaving a scalar there. Without the shape check
	 * this method's own `: array` return type is the fatal.
	 *
	 * The defaults are NOT passed to SettingsCore::get() as its `$default`
	 * argument: PHP evaluates arguments eagerly, so that built the nine
	 * translated season/deposit strings on every call even when a stored value
	 * existed. This is the public booking form's read path -- BookingForm calls
	 * get_seasonal_multiplier_for_date() once per rental day -- and it is the
	 * second site of the same defect class as
	 * SettingsCore::defaults_map()'s. `get()` returns null for a key that is
	 * neither stored nor in the merged defaults map (`vehicle_pricing` is in
	 * neither), and null is not an array, so the fallback below produces the
	 * identical result the eager argument used to.
	 *
	 * Deferral here is by call order rather than by Closure, because unlike
	 * the email defaults this array IS written back to the option by
	 * SettingsSanitizer's pricing branch, and a Closure cannot be serialized.
	 */
	public static function get_settings(): array {
		$settings = SettingsCore::get( 'vehicle_pricing' );
		return is_array( $settings ) ? $settings : self::get_default_settings();
	}

	/**
	 * Get seasonal multiplier for specific date
	 */
	public static function get_seasonal_multiplier_for_date( string $date ): float {
		$month = (int) gmdate( 'n', strtotime( $date ) );
		return self::get_seasonal_multiplier_for_month( $month );
	}

	/**
	 * Get seasonal multiplier for specific month
	 *
	 * READ PATH OF THE PUBLIC BOOKING FORM. BookingForm.php calls
	 * get_seasonal_multiplier_for_date() once per rental day whenever the
	 * `mhmrentiva_vehicle_seasonal_pricing` master switch is on, so anything
	 * this method throws is a fatal on a page a visitor loads.
	 *
	 * It therefore trusts nothing about the stored shape. A season entry that
	 * is not an array, or that carries no usable `months` list, is skipped
	 * rather than evaluated -- previously `in_array( $month, $season['months'] )`
	 * received null/int/string as its haystack and raised
	 * `TypeError: in_array(): Argument #2 ($haystack) must be of type array`.
	 * A matching season with a missing or non-numeric `multiplier` falls back
	 * to the same neutral 1.0 this method already returns when nothing matches,
	 * because returning it raw would break the `: float` return type under
	 * this file's declare(strict_types=1).
	 *
	 * The comparison stays loose on purpose: months arrive from a form as
	 * numeric strings, and `in_array( 7, array( '6', '7', '8' ) )` must keep
	 * matching exactly as it did before.
	 */
	public static function get_seasonal_multiplier_for_month( int $month ): float {
		$seasonal_multipliers = self::get_seasonal_multipliers();

		foreach ( $seasonal_multipliers as $season ) {
			if ( ! is_array( $season ) || ! isset( $season['months'] ) || ! is_array( $season['months'] ) ) {
				continue;
			}

			if ( in_array( $month, $season['months'] ) ) {
				return isset( $season['multiplier'] ) && is_numeric( $season['multiplier'] )
					? (float) $season['multiplier']
					: 1.0;
			}
		}

		return 1.0;
	}

	/**
	 * The season that wins $month for the pricing calendar migration (K3, plan D13).
	 *
	 * Same walk as get_seasonal_multiplier_for_month() -- same stored/default
	 * choice as get_seasonal_multipliers(), malformed entries skipped, first
	 * match wins, loose `in_array` -- but it returns which season won rather
	 * than only its value, so two seasons with equal multipliers stay apart and
	 * an unmatched month (null) differs from a matched 1.0 season.
	 *
	 * It never calls `__()`: the migration runs before `init`. The built-in
	 * seasons come back with `name` null and the preset as their key; the
	 * calendar translates preset names when it displays them.
	 *
	 * @return array{key: string, name: ?string, multiplier: mixed}|null
	 *         `multiplier` is the stored value, raw (may be missing => null,
	 *         or non-numeric; the old reader reads both as 1.0).
	 */
	public static function legacy_season_for_month( int $month ): ?array {
		$settings = SettingsCore::get( 'vehicle_pricing' );
		$stored   = is_array( $settings ) ? ( $settings['seasonal_multipliers'] ?? null ) : null;
		$seasons  = is_array( $stored ) ? $stored : self::LEGACY_DEFAULT_SEASONS;

		foreach ( $seasons as $key => $season ) {
			if ( ! is_array( $season ) || ! isset( $season['months'] ) || ! is_array( $season['months'] ) ) {
				continue;
			}

			// Loose on purpose, exactly as get_seasonal_multiplier_for_month().
			if ( in_array( $month, $season['months'] ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict -- must match the legacy reader.
				$name = isset( $season['name'] ) && is_string( $season['name'] ) && '' !== $season['name'] ? $season['name'] : null;

				return array(
					'key'        => (string) $key,
					'name'       => $name,
					'multiplier' => $season['multiplier'] ?? null,
				);
			}
		}

		return null;
	}

	/**
	 * Get seasonal multipliers
	 *
	 * Falls back to the defaults when the stored block is missing OR is not an
	 * array -- the `?? ` alone only covered the missing case, and this method's
	 * `: array` return type made the other one a fatal.
	 */
	public static function get_seasonal_multipliers(): array {
		$settings = self::get_settings();
		$seasonal = $settings['seasonal_multipliers'] ?? null;

		return is_array( $seasonal ) ? $seasonal : self::get_default_settings()['seasonal_multipliers'];
	}
}
