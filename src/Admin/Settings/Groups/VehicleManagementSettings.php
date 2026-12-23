<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Settings\Groups;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarPage;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Vehicle Management Settings
 *
 * Vehicle URL, display, and availability settings. Prices are set on the Pricing
 * calendar; the tab only says so.
 * Refactored for SOLID principles and high performance.
 *
 * @since 4.0.0
 */
final class VehicleManagementSettings {


	public const SECTION_PRICING      = 'mhmrentiva_vehicle_pricing_section';
	public const SECTION_AVAILABILITY = 'mhmrentiva_vehicle_availability_section';
	public const SECTION_URLS         = 'mhmrentiva_vehicle_urls_section';

	/**
	 * Get default settings.
	 *
	 * The base price, weekend and season settings of 6.6 and older are not
	 * listed: "Reset This Tab" writes everything in here, and the pricing
	 * calendar migration and a downgrade still read their stored values.
	 *
	 * @return array
	 */
	public static function get_default_settings(): array {
		return array(
			// URLs
			'mhmrentiva_vehicle_url_base'             => 'vehicle',

			// Availability
			'mhmrentiva_vehicle_min_rental_days'      => 1,
			'mhmrentiva_vehicle_max_rental_days'      => 30,
			'mhmrentiva_vehicle_advance_booking_days' => 365,
			'mhmrentiva_vehicle_allow_same_day'       => '1',
			'mhmrentiva_default_rental_location'      => '',
		);
	}

	/**
	 * Render the vehicle settings section.
	 */
	public static function render_settings_section(): void {
		if ( class_exists( '\MHMRentiva\Admin\Settings\View\SettingsViewHelper' ) ) {
			\MHMRentiva\Admin\Settings\View\SettingsViewHelper::render_section_cleanly( self::SECTION_URLS );
			\MHMRentiva\Admin\Settings\View\SettingsViewHelper::render_section_cleanly( self::SECTION_PRICING );
			\MHMRentiva\Admin\Settings\View\SettingsViewHelper::render_section_cleanly( self::SECTION_AVAILABILITY );
		}
	}

	/**
	 * Register settings.
	 */
	public static function register(): void {
		$page_slug = SettingsCore::PAGE;

		// 0. Vehicle URL Settings Section
		add_settings_section(
			self::SECTION_URLS,
			__( 'Vehicle URL Settings', 'mhm-rentiva' ),
			fn() => print( '<p>' . esc_html__( 'Configure the URL base for vehicle detail pages. After changing this, visit Settings → Permalinks and click Save to refresh rewrite rules.', 'mhm-rentiva' ) . '</p>' ),
			$page_slug
		);

		SettingsHelper::text_field(
			$page_slug,
			'mhmrentiva_vehicle_url_base',
			__( 'Vehicle URL Base', 'mhm-rentiva' ),
			self::SECTION_URLS,
			__( 'URL segment used for vehicle detail pages. Default: vehicle → example.com/vehicle/car-name/', 'mhm-rentiva' ),
			__( 'vehicle', 'mhm-rentiva' )
		);

		// 1. Vehicle Pricing Section
		add_settings_section(
			self::SECTION_PRICING,
			__( 'Vehicle Pricing Settings', 'mhm-rentiva' ),
			array( self::class, 'render_pricing_notice' ),
			$page_slug
		);

		// 2. Vehicle Availability Section
		add_settings_section(
			self::SECTION_AVAILABILITY,
			__( 'Vehicle Availability Settings', 'mhm-rentiva' ),
			fn() => print( '<p>' . esc_html__( 'Booking rules; they do not change the price.', 'mhm-rentiva' ) . '</p>' ),
			$page_slug
		);

		SettingsHelper::number_field(
			$page_slug,
			'mhmrentiva_vehicle_min_rental_days',
			__( 'Minimum Rental Days', 'mhm-rentiva' ),
			1,
			365,
			__( 'Checked on the booking form, cart and checkout, manual bookings and booking edits.', 'mhm-rentiva' ),
			self::SECTION_AVAILABILITY
		);

		SettingsHelper::number_field(
			$page_slug,
			'mhmrentiva_vehicle_max_rental_days',
			__( 'Maximum Rental Days', 'mhm-rentiva' ),
			1,
			365,
			__( 'Maximum number of rental days', 'mhm-rentiva' ),
			self::SECTION_AVAILABILITY
		);

		SettingsHelper::number_field(
			$page_slug,
			'mhmrentiva_vehicle_advance_booking_days',
			__( 'Advance Booking Days', 'mhm-rentiva' ),
			1,
			365,
			__( 'How many days in advance can customers book', 'mhm-rentiva' ),
			self::SECTION_AVAILABILITY
		);

		SettingsHelper::checkbox_field(
			$page_slug,
			'mhmrentiva_vehicle_allow_same_day',
			__( 'Allow Same Day Booking', 'mhm-rentiva' ),
			__( 'Enable to allow customers to book for the same day.', 'mhm-rentiva' ),
			self::SECTION_AVAILABILITY
		);

		// Global Default Location. Locations come from an add-on via the filter:
		// without one the setting has no selectable value and nothing to fall back
		// to, so the field is withheld instead of offering only "Default (None)".
		$locations = apply_filters( 'mhmrentiva_locations', array(), 'rental' );
		if ( ! empty( $locations ) ) {
			$options = array( '' => __( 'Default (None)', 'mhm-rentiva' ) );
			foreach ( $locations as $loc ) {
				$options[ $loc->id ] = $loc->name;
			}

			SettingsHelper::select_field(
				$page_slug,
				'mhmrentiva_default_rental_location',
				__( 'Default Rental Location', 'mhm-rentiva' ),
				$options,
				__( 'This location will be used as a fallback if a vehicle has no specific location and its owner (vendor) has no default location set.', 'mhm-rentiva' ),
				self::SECTION_AVAILABILITY
			);
		}
	}

	/**
	 * Says where the prices went, in place of the fields that set them.
	 */
	public static function render_pricing_notice(): void {
		// `inline` keeps core's script from moving the notice below the page title.
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Pricing settings have moved to the Pricing calendar.', 'mhm-rentiva' ) . '</strong> ';
		echo esc_html__( 'The base price multiplier, the weekday multipliers (the former weekend multiplier), seasons and special periods are now on one page.', 'mhm-rentiva' );

		if ( self::saved_prices_were_migrated() ) {
			echo ' ' . esc_html__( 'Your values were carried over unchanged.', 'mhm-rentiva' );
		}

		// The capability the page is registered with.
		if ( current_user_can( 'manage_options' ) ) {
			printf(
				' <a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'admin.php?page=' . PricingCalendarPage::SLUG ) ),
				esc_html__( 'Open the Pricing calendar →', 'mhm-rentiva' )
			);
		}

		echo '</p></div>';
	}

	/**
	 * Whether the calendar holds prices an earlier version had saved.
	 *
	 * The migration leaves its welcome option on a new installation too, where
	 * it carried nothing but defaults. The stored seasons tell the two apart:
	 * every save of this tab up to 6.6 wrote them, and nothing does since. Once
	 * the welcome message is dismissed the answer is no.
	 */
	private static function saved_prices_were_migrated(): bool {
		return false !== get_option( PricingCalendarMigration::WELCOME_OPTION ) && SettingsCore::has( 'vehicle_pricing' );
	}
}
