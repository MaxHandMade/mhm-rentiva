<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Settings\Core;

if (!defined('ABSPATH')) {
    exit;
}

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Frontend\Shortcodes\Contact\RenderStamp;
use MHMRentiva\Admin\Frontend\Shortcodes\Contact\SpamCheck;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;
use MHMRentiva\Admin\Vehicle\Settings\VehiclePricingSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SettingsSanitizer
 *
 * Handles sanitization and validation of all plugin settings.
 * Refactored for PHP 8.2+ and WordPress Coding Standards.
 *
 * @package MHMRentiva\Admin\Settings\Core
 */
final class SettingsSanitizer {

	/**
	 * The price settings of 6.6 and older. The Pricing calendar replaced them;
	 * its migration and a downgrade still read what is stored.
	 */
	private const LEGACY_PRICE_KEYS = array(
		'mhmrentiva_vehicle_base_price',
		'mhmrentiva_vehicle_weekend_multiplier',
		'mhmrentiva_vehicle_seasonal_pricing',
		'vehicle_pricing',
	);

	/**
	 * Entry point for sanitizing settings based on tab context.
	 *
	 * @param mixed $input
	 * @return array
	 */
	public static function sanitize( mixed $input ): array {
		// 1. Initialize with current DB values to preserve untargeted settings.
		$current_values = (array) \get_option( 'mhmrentiva_settings', array() );
		$defaults       = SettingsCore::get_defaults();

		if ( ! \is_array( $input ) ) {
			return $current_values;
		}

		// 2. Recursive null cleanup to prevent PHP 8.x strlen null errors
		self::clean_recursive( $input );

		$out         = $current_values;
		$current_tab = $input['current_active_tab'] ?? '';

		// 2b. Extension-owned tabs must not PERSIST when no extension registered
		// them. The render layer already shows a placeholder instead of the form
		// (Transfer / Vendor Marketplace), but a forged or replayed POST could
		// still reach this sanitizer. Fail closed: for a tab that belongs to an
		// extension whose registration is absent, return the untouched current
		// values (a no-op save) so no extension-owned setting is written.
		// Transfer is a whole-add-on extension point; vendor-marketplace has its
		// own registration key. Messages saves through its own gated handler, not
		// here.
		// Registration state comes from SettingsCore::settings_tabs() (extension
		// point): Lite's own default is an empty array, so a missing key
		// -- exactly the "no extension registered this tab" state -- is treated
		// as absent via empty(), not skipped.
		$extension_only_tabs = array( 'transfer', 'vendor-marketplace' );
		if ( in_array( $current_tab, $extension_only_tabs, true ) && empty( SettingsCore::settings_tabs()[ $current_tab ] ) ) {
			return $current_values;
		}

		// 3. Contextual Sanitization via Match (PHP 8.0+)
		$sanitized_batch = match ( $current_tab ) {
			'general'     => self::process_general_tab( $input, $defaults ),
			'vehicle'     => array_merge(
				self::sanitize_vehicle_management_settings( $input, $defaults ),
				self::sanitize_vehicle_pricing_settings( $input, $defaults ),
				self::sanitize_comparison_settings( $input, $current_values )
			),
			'booking'     => self::sanitize_booking_settings( $input, $defaults ),
			'email'       => array_merge(
				self::sanitize_email_brand_settings( $input, $defaults ),
				self::sanitize_email_sending_settings( $input, $defaults )
			),
			// The tab has no offline-payment fields any more; sanitizing the two
			// old offline keys here wrote '' over whatever a site still had.
			'payment'     => self::sanitize_rental_deposit_settings( $input, $current_values ),
			'system'      => self::sanitize_system_settings( $input, $defaults ),
			'frontend'    => self::sanitize_frontend_settings( $input, $defaults ),
			'transfer'    => self::sanitize_transfer_settings( $input, $defaults, $current_values ),
			'comments'           => self::sanitize_comments_settings( $input, $current_values ),
			'addons'             => self::sanitize_addon_settings( $input, $defaults ),
			// Two different callers land here and they need opposite treatment.
			//
			// A programmatic update -- SettingsCore's dark-mode toggle, a WP-CLI
			// write -- arrives through `update_option()` with no
			// `current_active_tab` at all, carrying the whole settings array it
			// just modified. Dropping it would discard the change.
			//
			// A form POST always carries the tab, so a tab name this match does
			// not recognise is a typo, a renamed tab or a forged field. Returning
			// `$input` for that case wrote the raw request into the option: every
			// declared bound, enum and text sanitizer in this plugin lives inside
			// the arms above, so an unrecognised tab bypassed all of them at once.
			//
			// The add-on's own tabs are unaffected either way: they are dispatched
			// by the filter below, and an extension-owned tab whose extension is
			// absent was already refused earlier in this method.
			default              => '' === $current_tab
				? self::sanitize_programmatic_update( $input, $current_values )
				: array(),
		};

		// 3b. Extensible per-tab dispatch. Lite's match
		// above only knows its own tabs; 'vendor-marketplace' now falls to the
		// fallback ($input, unsanitized) until an extension's SettingsExtensions
		// subscribes and supplies its own sanitizer for that tab. Harmless when
		// nothing subscribes: the write itself is already blocked above (step 2b)
		// for an extension-owned tab with no registered extension, so this filter
		// only ever reaches a real subscriber once that gate has already passed.
		$sanitized_batch = apply_filters( 'mhmrentiva_sanitize_settings_tab', $sanitized_batch, $current_tab, $input, $defaults );

		$out = array_merge( $out, $sanitized_batch );

		// 4. Global Special Handling (Numeric constraints)
		$out = self::apply_global_constraints( $input, $out, $current_tab );

		// 5. Cache Management
		if ( class_exists( '\MHMRentiva\Admin\Core\Utilities\CacheManager' ) ) {
			\MHMRentiva\Admin\Core\Utilities\CacheManager::clear_settings_cache();
		}

		return $out;
	}

	/**
	 * Helper to process General Tab with specific logic
	 */
	private static function process_general_tab( array $input, array $defaults ): array {
		$out = array();

		if ( isset( $input['mhmrentiva_currency'] ) ) {
			$out['mhmrentiva_currency'] = strtoupper( substr( self::safe_text( $input['mhmrentiva_currency'] ), 0, 4 ) );
		}

		$fields = array( 'mhmrentiva_currency_position', 'mhmrentiva_date_format', 'mhmrentiva_time_format' );
		foreach ( $fields as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$out[ $field ] = self::safe_text( $input[ $field ] );
			}
		}

		if ( isset( $input['mhmrentiva_dark_mode'] ) ) {
			$out['mhmrentiva_dark_mode'] = self::sanitize_dark_mode_option( $input['mhmrentiva_dark_mode'] );
		}

		return array_merge(
			$out,
			self::sanitize_site_info_settings( $input, $defaults ),
			self::sanitize_datetime_settings( $input, $defaults )
		);
	}

	/**
	 * Keys the plugin's own screens write that have no entry in SettingsCore::get_defaults().
	 *
	 * "Known" used to mean "in the defaults or already stored", so the first save of one of these
	 * on a site that never had it was silently dropped (e.g. the comparison selection: the admin
	 * saved, the screen said "saved", nothing was stored). comparison_fields must stay out of the
	 * defaults -- "never saved" falls back to VehicleComparison::DEFAULT_FIELDS -- so it is listed
	 * here instead. Extensions add their own keys through the filter.
	 *
	 * @return string[]
	 */
	private static function programmatic_keys(): array {
		$keys = array(
			'comparison_fields',
			'mhmrentiva_vehicle_matrix_order',
			'mhmrentiva_vehicle_show_features',
			'mhmrentiva_vehicle_show_availability',
			// No default: empty follows the general deadline. A first installation
			// and the notice about it write one.
			\MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING,
			// Not in the defaults either (a reset would write them), but the
			// option rename of the 6.0.0 migration step sends them while no row
			// is stored under the new name yet.
			...self::LEGACY_PRICE_KEYS,
		);

		/**
		 * Filters the settings keys a programmatic write may create.
		 *
		 * @param string[] $keys Keys accepted on first write.
		 */
		$filtered = apply_filters( 'mhmrentiva_settings_programmatic_keys', $keys );

		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $keys;
	}

	/**
	 * Keys a tab stores as multi-line text (Sanitizer::lines()).
	 *
	 * The programmatic branch below sees the whole settings array on every
	 * write (the setup wizard saves it in full), so without this list those
	 * texts lost their line breaks the next time any such writer ran.
	 *
	 * @return string[]
	 */
	private static function textarea_keys(): array {
		$keys = array(
			'mhmrentiva_booking_security_deposit_note',
			'mhmrentiva_booking_fuel_policy_note',
			'mhmrentiva_rental_agreement_text',
			'mhmrentiva_business_address',
			'mhmrentiva_email_footer_text',
			'mhmrentiva_text_login_required',
			'mhmrentiva_transfer_custom_types',
		);

		/**
		 * Filters the settings keys a programmatic write treats as multi-line text.
		 *
		 * @param string[] $keys Keys stored with their line breaks.
		 */
		$filtered = apply_filters( 'mhmrentiva_settings_textarea_keys', $keys );

		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $keys;
	}

	/**
	 * A write that did not come from a settings form.
	 *
	 * Only keys the plugin already knows are accepted -- anything the caller
	 * invented is dropped -- and scalars go through WordPress's text sanitizer.
	 * That is deliberately weaker than a tab's own branch, which knows each
	 * field's type and bounds; it is the strongest thing available when the
	 * caller has not said which screen the values came from, and it is strictly
	 * stronger than the previous behaviour of writing the array untouched.
	 *
	 * The legacy price settings are the exception: a whole-array writer hands
	 * them back unchanged, so they keep their stored form, numbers included.
	 *
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $current
	 * @return array<string, mixed>
	 */
	private static function sanitize_programmatic_update( array $input, array $current ): array {
		$known    = array_merge(
			array_keys( array_merge( SettingsCore::get_defaults(), $current ) ),
			self::programmatic_keys()
		);
		$textarea = self::textarea_keys();
		$out      = array();

		foreach ( $input as $key => $value ) {
			if ( ! in_array( $key, $known, true ) ) {
				continue;
			}

			if ( in_array( $key, self::LEGACY_PRICE_KEYS, true ) ) {
				if ( array_key_exists( $key, $current ) ) {
					// $value has been through clean_recursive(): compare like with like.
					$stored = array( $current[ $key ] );
					self::clean_recursive( $stored );
					if ( $stored[0] === $value ) {
						continue; // sanitize() starts from the stored settings.
					}
				}
				if ( is_int( $value ) || is_float( $value ) ) {
					$out[ $key ] = $value;
					continue;
				}
			}

			if ( is_array( $value ) ) {
				$out[ $key ] = $value;
				continue;
			}

			if ( ! is_scalar( $value ) ) {
				$out[ $key ] = '';
				continue;
			}

			$out[ $key ] = in_array( $key, $textarea, true )
				? \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $value )
				: \MHMRentiva\Admin\Core\Helpers\Sanitizer::line( $value );
		}

		// The same rules as on the Payment tab.
		unset( $out[ PayAtPickup::TYPE_OPTION_KEY ], $out[ PayAtPickup::BASE_OPTION_KEY ], $out['mhmrentiva_rental_deposit_rate'], $out[ PayAtPickup::HOURS_OPTION_KEY ] );
		// And as on the Transfer tab.
		unset( $out[ PayAtPickup::TRANSFER_TYPE_OPTION_KEY ], $out[ PayAtPickup::TRANSFER_BASE_OPTION_KEY ], $out['mhmrentiva_transfer_deposit_rate'] );

		return array_merge( $out, self::pay_at_pickup_values( $input, $current, false ), self::transfer_deposit_values( $input, $current, false ) );
	}

	/**
	 * Apply constraints to specific keys globally.
	 *
	 * @param array  $input Input data.
	 * @param array  $out   Sanitized output.
	 * @param string $tab   Current tab.
	 * @return array Modified output.
	 */
	private static function apply_global_constraints( array $input, array $out, string $tab ): array {
		if ( isset( $input['mhmrentiva_booking_payment_deadline_minutes'] ) && 'booking' === $tab ) {
			$out['mhmrentiva_booking_payment_deadline_minutes'] = self::clamp_value( (int) $input['mhmrentiva_booking_payment_deadline_minutes'], 5, 1440 );
		}

		// Also for a write without a tab (the activation and the notice store this
		// one), there only where sanitize_programmatic_update() let the key through.
		$written = 'booking' === $tab ? $input : ( '' === $tab ? $out : array() );
		if ( array_key_exists( \MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING, $written ) ) {
			$out[ \MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING ] = self::transfer_window( $written[ \MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING ] );
		}

		if ( isset( $input['mhmrentiva_booking_payment_gateway_timeout_minutes'] ) ) {
			$out['mhmrentiva_booking_payment_gateway_timeout_minutes'] = self::clamp_value( (int) $input['mhmrentiva_booking_payment_gateway_timeout_minutes'], 0, 60 );
		}

		return $out;
	}

	/**
	 * Safe sanitization for text fields (Handles NULL and non-string types)
	 */
	public static function safe_text( mixed $value ): string {
		if ( null === $value || '' === $value || \is_array( $value ) ) {
			return '';
		}
		return \MHMRentiva\Admin\Core\Helpers\Sanitizer::line( $value );
	}

	/**
	 * Sanitize dark mode option to canonical values.
	 *
	 * @param mixed  $value   Raw value.
	 * @param string $default Default canonical mode.
	 * @return string
	 */
	public static function sanitize_dark_mode_option( mixed $value, string $default = 'auto' ): string {
		$normalized = strtolower( self::safe_text( $value ) );

		if ( '' === $normalized ) {
			return $default;
		}

		if ( in_array( $normalized, array( 'dark', '1', 'on', 'yes', 'true' ), true ) ) {
			return 'dark';
		}

		if ( in_array( $normalized, array( 'light', '0', 'off', 'no', 'false' ), true ) ) {
			return 'light';
		}

		if ( 'auto' === $normalized ) {
			return 'auto';
		}

		return $default;
	}

	/**
	 * Recursive cleanup for arrays
	 */
	private static function clean_recursive( array &$array ): void {
		foreach ( $array as &$value ) {
			if ( null === $value ) {
				$value = '';
			} elseif ( \is_array( $value ) ) {
				self::clean_recursive( $value );
			}
		}
	}

	/**
	 * Standard Boolean Helper
	 */
	private static function get_bool( array $input, string $key, bool $default = false ): string {
		$val = isset( $input[ $key ] ) ? $input[ $key ] : null;
		if ( $val === '1' || $val === 1 || $val === true || $val === 'on' ) {
			return '1';
		}
		return '0';
	}

	/**
	 * Sanitize standalone addon option array (`mhmrentiva_addon_settings`).
	 *
	 * @param mixed $input Raw option payload.
	 * @return array<string,string>
	 */
	public static function sanitize_addon_settings_option( mixed $input ): array {
		$defaults = \MHMRentiva\Admin\Addons\AddonSettings::defaults();

		if ( ! \is_array( $input ) ) {
			$input = array();
		}

		$to_bool_string = static function ( mixed $value ): string {
			if ( $value === '1' || $value === 1 || $value === true || $value === 'on' || $value === 'yes' ) {
				return '1';
			}
			return '0';
		};

		$display_order  = isset( $input['display_order'] ) ? self::safe_text( $input['display_order'] ) : '';
		$allowed_orders = array( 'price_asc', 'price_desc', 'name_asc', 'name_desc', 'menu_order' );

		return array(
			'system_enabled' => $to_bool_string( $input['system_enabled'] ?? null ),
			'show_prices'    => $to_bool_string( $input['show_prices'] ?? null ),
			'allow_multiple' => $to_bool_string( $input['allow_multiple'] ?? null ),
			'display_order'  => self::validate_enum( $display_order, $allowed_orders, (string) $defaults['display_order'] ),
		);
	}

	/**
	 * Standard Integer Helper with clamping.
	 *
	 * @param array  $input   Input data.
	 * @param string $key     Setting key.
	 * @param int    $default Default value.
	 * @param int    $min     Minimum value.
	 * @param int    $max     Maximum value.
	 * @return int Clamped integer value.
	 */
	/**
	 * The bank transfer payment window: empty stays empty (it follows the
	 * general payment deadline); a number is held to 5-10080 minutes.
	 *
	 * @param mixed $value
	 */
	private static function transfer_window( $value ): string {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( trim( (string) $value ) ) ) {
			return '';
		}

		return (string) self::clamp_value(
			(int) trim( (string) $value ),
			\MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_MIN,
			\MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_MAX
		);
	}

	private static function get_int( array $input, string $key, int $default, int $min, int $max ): int {
		return isset( $input[ $key ] ) ? self::clamp_value( (int) $input[ $key ], $min, $max ) : $default;
	}

	/**
	 * As get_int(), except that text is the default and not 0: for these two a stray
	 * word must not switch a protection off.
	 */
	private static function numeric_or_default( array $input, string $key, int $default, int $min, int $max ): int {
		return isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? self::clamp_value( (int) $input[ $key ], $min, $max ) : $default;
	}

	/**
	 * Validate value against allowed list
	 */
	private static function validate_enum( string $value, array $allowed, string $default ): string {
		return \in_array( $value, $allowed, true ) ? $value : $default;
	}

	/**
	 * Sanitize System & Security Settings.
	 *
	 * @param array $input    Input data.
	 * @param array $defaults Default values.
	 * @return array Sanitized settings.
	 */
	private static function sanitize_system_settings( array $input, array $defaults ): array {
		return array(
			// Cache Settings.
			'mhmrentiva_cache_enabled'           => self::get_bool( $input, 'mhmrentiva_cache_enabled' ),
			// Bounds mirror the number_field() declaration in CoreSettings; the
			// browser enforces them, a crafted POST does not.
			'mhmrentiva_cache_default_ttl'       => self::clamp_value( floatval( $input['mhmrentiva_cache_default_ttl'] ?? 1.0 ), 0.5, 24.0 ),
			'mhmrentiva_cache_lists_ttl'         => self::get_int( $input, 'mhmrentiva_cache_lists_ttl', 5, 1, 60 ),
			'mhmrentiva_cache_reports_ttl'       => self::get_int( $input, 'mhmrentiva_cache_reports_ttl', 15, 1, 1440 ),

			// Logs & Debugging. Rendered by LogsSettings::register() under
			// self::SECTION_LOGS, reached via the 'system' tab's $sections
			// list (same path MaintenanceSettings::SECTION_ID uses -- see
			// that class's own docblock). 'critical' is deliberately not a
			// selectable value here: it is the highest AdvancedLogger
			// severity, used internally, not one of the four levels this
			// screen has ever offered an admin.
			'mhmrentiva_log_level'               => self::validate_enum( $input['mhmrentiva_log_level'] ?? '', array( 'error', 'warning', 'info', 'debug' ), 'error' ),
			'mhmrentiva_log_cleanup_enabled'     => self::get_bool( $input, 'mhmrentiva_log_cleanup_enabled' ),
			'mhmrentiva_log_retention_days'      => self::get_int( $input, 'mhmrentiva_log_retention_days', 30, 1, 365 ),
			'mhmrentiva_debug_mode'              => self::get_bool( $input, 'mhmrentiva_debug_mode' ),

			// Maintenance. mhmrentiva_clean_data_on_uninstall stays: its checkbox
			// (MaintenanceSettings::render_group_db_cleanup()) is live -- rendered
			// via the 'system' tab's $sections list including
			// MaintenanceSettings::SECTION_ID, independently of the dead
			// MaintenanceSettings::render_settings_section() wrapper method.
			'mhmrentiva_clean_data_on_uninstall' => self::get_bool( $input, 'mhmrentiva_clean_data_on_uninstall' ),
		);
	}

	private static function sanitize_vehicle_management_settings( array $input, array $defaults ): array {
		$url_base = \sanitize_title( $input['mhmrentiva_vehicle_url_base'] ?? ( $defaults['mhmrentiva_vehicle_url_base'] ?? 'vehicle' ) );
		$out      = array(
			'mhmrentiva_vehicle_url_base'             => $url_base ?: 'vehicle',
			// The base price, weekend and season switch settings are not listed: the
			// Pricing calendar replaced their fields, and a key named here is
			// written on every save. Their stored values must stay as they are for
			// the calendar migration and for a downgrade.
			//
			// `..._cards_per_page` and `..._default_sort` are NOT listed here even
			// though their names begin `vehicle_`: they render on the Frontend tab,
			// not this one. Naming a key in a tab's branch writes it with its
			// default whenever the form does not contain it, so listing them made
			// every Vehicle-tab save silently reset two fields the administrator
			// had set on another screen. Same trap the card/detail field guard
			// below already documents.
			'mhmrentiva_vehicle_min_rental_days'      => self::get_int( $input, 'mhmrentiva_vehicle_min_rental_days', 1, 1, 365 ),
			'mhmrentiva_vehicle_max_rental_days'      => self::get_int( $input, 'mhmrentiva_vehicle_max_rental_days', 365, 1, 365 ),
			'mhmrentiva_vehicle_advance_booking_days' => self::get_int( $input, 'mhmrentiva_vehicle_advance_booking_days', 365, 1, 365 ),
			'mhmrentiva_vehicle_allow_same_day'       => self::get_bool( $input, 'mhmrentiva_vehicle_allow_same_day' ),
		);

		// Only overwrite card/detail field selections when the key is explicitly present in the POST.
		// If absent (e.g. all checkboxes unchecked or form submitted from a different section),
		// omit it so array_merge() preserves the existing DB value instead of clearing it.
		if ( isset( $input['mhmrentiva_vehicle_card_fields'] ) ) {
			$out['mhmrentiva_vehicle_card_fields'] = VehicleFeatureHelper::sanitize_card_field_selection( $input['mhmrentiva_vehicle_card_fields'] );
		}
		if ( isset( $input['mhmrentiva_vehicle_detail_fields'] ) ) {
			$out['mhmrentiva_vehicle_detail_fields'] = VehicleFeatureHelper::sanitize_card_field_selection( $input['mhmrentiva_vehicle_detail_fields'] );
		}

		// The Default Rental Location select is drawn only while a location
		// provider (the add-on) answers `mhmrentiva_locations`. Same presence rule
		// as the field selections above: a save from a form without the select
		// keeps the stored value instead of wiping it.
		if ( array_key_exists( 'mhmrentiva_default_rental_location', $input ) ) {
			$out['mhmrentiva_default_rental_location'] = self::sanitize_rental_location( $input['mhmrentiva_default_rental_location'] );
		}

		return $out;
	}

	/**
	 * A location id the provider knows, or '' ("Default (None)").
	 *
	 * Asked through the same `mhmrentiva_location_by_id` filter every other
	 * location lookup uses, so a forged or since-deleted id is not stored as the
	 * fallback QueryHelper and BookingUrl send every location-less vehicle to.
	 *
	 * @param mixed $value Posted select value.
	 * @return int|string
	 */
	private static function sanitize_rental_location( mixed $value ): int|string {
		$id = \is_scalar( $value ) ? \absint( $value ) : 0;
		if ( $id > 0 && null !== \apply_filters( 'mhmrentiva_location_by_id', null, $id ) ) {
			return $id;
		}
		return '';
	}

	/**
	 * The season multipliers of 6.6 and older.
	 *
	 * The tab no longer draws these fields, so a save normally posts none and
	 * must leave the stored block alone, whatever its shape: the pricing
	 * calendar migration and a downgrade read it. Only a form that was opened
	 * before the update still posts them, and they count only until that
	 * migration has run: nothing reads them for a price after it.
	 */
	private static function sanitize_vehicle_pricing_settings( array $input, array $defaults ): array {
		if ( ! isset( $input['vehicle_pricing']['seasonal_multipliers'] ) || ! \is_array( $input['vehicle_pricing']['seasonal_multipliers'] ) ) {
			return array();
		}
		if ( PricingCalendarMigration::is_done() ) {
			return array();
		}

		$current_settings = (array) \get_option( 'mhmrentiva_settings', array() );
		// `$defaults` (SettingsCore::get_defaults()) never carries a 'vehicle_pricing' key --
		// VehiclePricingSettings, unlike the other Settings\Groups classes, is not one of the
		// modules SettingsCore::get_defaults() merges in. Falling back to a plain array() left
		// a from-scratch save (no 'vehicle_pricing' in the option yet) storing ONLY the
		// submitted sub-key (e.g. seasonal_multipliers.summer.multiplier),
		// silently discarding that season's months/name/description -- get_seasonal_multiplier_for_month()
		// then TypeErrors on the missing 'months' -- and every other untouched season entry.
		// Seed from VehiclePricingSettings::get_default_settings(), the exact shape
		// SettingsCore::get('vehicle_pricing', ...) itself falls back to, so a targeted
		// overwrite below only ever touches the key it names.
		//
		// The `is_array()` is not decoration: the stored value is only ever an
		// array by convention, and reading an offset off a scalar is itself a
		// TypeError in PHP 8 -- same shape-trust defect this arm is closing one
		// level down.
		$current_pricing = $current_settings['vehicle_pricing']
			?? ( $defaults['vehicle_pricing'] ?? VehiclePricingSettings::get_default_settings() );
		if ( ! \is_array( $current_pricing ) ) {
			$current_pricing = VehiclePricingSettings::get_default_settings();
		}

		// The seasonal block is its OWN level and needs its own check. The two
		// guards this one sits between -- `vehicle_pricing` above, the read
		// path below -- both miss it: `vehicle_pricing` can be a perfectly good
		// array whose 'seasonal_multipliers' is a scalar or simply absent.
		//
		// Absent, and the write below invents `['spring']['multiplier']` inside
		// a block with no spring entry -- manufacturing the months-less season
		// this whole arm exists to prevent.
		// A scalar, and the same write is a hard fatal: `Cannot access offset
		// of type string on string` for a string, `Cannot use a scalar value as
		// an array` for an int or bool.
		//
		// Heal to the same defaults VehiclePricingSettings::get_seasonal_multipliers()
		// falls back to, so the save path and the read path agree on what an
		// unusable block means instead of holding two definitions of it.
		if ( ! isset( $current_pricing['seasonal_multipliers'] ) || ! \is_array( $current_pricing['seasonal_multipliers'] ) ) {
			$current_pricing['seasonal_multipliers'] = VehiclePricingSettings::get_default_settings()['seasonal_multipliers'];
		}

		// Keys are internal season slugs (spring/summer/autumn/winter, see
		// VehiclePricingSettings::get_default_settings()); sanitize_key() keeps
		// markup out of the option. A clean but unknown slug is refused too: only
		// ['multiplier'] is written here, so it would create a season without
		// 'months'. The known set is the stored one, not a hardcoded list, so an
		// install that carries a fifth season can still save it, and an empty
		// stored block accepts nothing.
		$known_seasons = \array_map( 'strval', \array_keys( $current_pricing['seasonal_multipliers'] ) );

		foreach ( $input['vehicle_pricing']['seasonal_multipliers'] as $key => $season ) {
			$safe_key = \sanitize_key( (string) $key );
			if ( '' === $safe_key || ! \in_array( $safe_key, $known_seasons, true ) ) {
				continue;
			}
			if ( isset( $season['multiplier'] ) ) {
				// The bounds the field declared (min="0.1" max="5.0"): a negative
				// value would multiply straight into the rental price.
				$current_pricing['seasonal_multipliers'][ $safe_key ]['multiplier'] = self::clamp_value( floatval( $season['multiplier'] ), 0.1, 5.0 );
			}
		}

		return array( 'vehicle_pricing' => $current_pricing );
	}

	private static function sanitize_booking_settings( array $input, array $defaults ): array {
		$remaining_policy = self::validate_enum( (string) ( $input['mhmrentiva_booking_remaining_payment_policy'] ?? '' ), array( 'pickup', 'online' ), 'pickup' );
		if ( 'online' === $remaining_policy ) {
			self::warn_remaining_online();
		}

		return array(
			'mhmrentiva_booking_cancellation_deadline_hours' => self::get_int( $input, 'mhmrentiva_booking_cancellation_deadline_hours', 24, 1, 168 ),
			'mhmrentiva_booking_payment_deadline_minutes' => self::get_int( $input, 'mhmrentiva_booking_payment_deadline_minutes', 30, 5, 1440 ),
			\MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING => self::transfer_window( $input[ \MHMRentiva\Admin\Payment\Core\PaymentDeadline::TRANSFER_SETTING ] ?? '' ),
			'mhmrentiva_booking_auto_cancel_enabled'      => self::get_bool( $input, 'mhmrentiva_booking_auto_cancel_enabled' ),
			'mhmrentiva_booking_remaining_payment_policy' => $remaining_policy,
			'mhmrentiva_booking_buffer_time'              => self::get_int( $input, 'mhmrentiva_booking_buffer_time', 60, 0, 1440 ),
			'mhmrentiva_booking_send_confirmation_emails' => self::get_bool( $input, 'mhmrentiva_booking_send_confirmation_emails' ),
			'mhmrentiva_booking_send_reminder_emails'     => self::get_bool( $input, 'mhmrentiva_booking_send_reminder_emails' ),
			'mhmrentiva_booking_admin_notifications'      => self::get_bool( $input, 'mhmrentiva_booking_admin_notifications' ),
			'mhmrentiva_send_auto_cancel_email'           => self::get_bool( $input, 'mhmrentiva_send_auto_cancel_email' ),
			'mhmrentiva_default_rental_days'              => self::get_int( $input, 'mhmrentiva_default_rental_days', 1, 1, 365 ),
			// Shown on the vehicle page's rental conditions.
			'mhmrentiva_booking_security_deposit_note'    => \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_booking_security_deposit_note'] ?? '' ),
			'mhmrentiva_booking_fuel_policy_note'         => \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_booking_fuel_policy_note'] ?? '' ),
			// Rental agreement on the booking form; an empty text uses the template.
			'mhmrentiva_rental_agreement_enabled'         => self::get_bool( $input, 'mhmrentiva_rental_agreement_enabled' ),
			'mhmrentiva_rental_agreement_text'            => \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_rental_agreement_text'] ?? '' ),
			// Business details for booking documents.
			'mhmrentiva_business_legal_name'              => self::safe_text( $input['mhmrentiva_business_legal_name'] ?? '' ),
			'mhmrentiva_business_address'                 => \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_business_address'] ?? '' ),
			'mhmrentiva_business_tax_id'                  => self::safe_text( $input['mhmrentiva_business_tax_id'] ?? '' ),
			'mhmrentiva_business_registry_id'             => self::safe_text( $input['mhmrentiva_business_registry_id'] ?? '' ),
			'mhmrentiva_business_phone'                   => self::safe_text( $input['mhmrentiva_business_phone'] ?? '' ),
			'mhmrentiva_business_email'                   => \sanitize_email( (string) ( \is_scalar( $input['mhmrentiva_business_email'] ?? null ) ? $input['mhmrentiva_business_email'] : '' ) ),
			'mhmrentiva_business_incident_contact'        => self::safe_text( $input['mhmrentiva_business_incident_contact'] ?? '' ),
			'mhmrentiva_legal_retention_years'            => self::get_int( $input, 'mhmrentiva_legal_retention_years', 0, 0, 10 ),
			'mhmrentiva_country_profile'                  => self::country_profile( $input ),
			// Prepayment notice at the checkout.
			'mhmrentiva_prepayment_notice_enabled'        => self::get_bool( $input, 'mhmrentiva_prepayment_notice_enabled' ),
			'mhmrentiva_prepayment_notice_mode'           => self::validate_enum( (string) ( \is_scalar( $input['mhmrentiva_prepayment_notice_mode'] ?? null ) ? $input['mhmrentiva_prepayment_notice_mode'] : '' ), array( 'text', 'checkbox' ), 'text' ),
			'mhmrentiva_prepayment_notice_text'           => self::safe_text( $input['mhmrentiva_prepayment_notice_text'] ?? '' ),
		);
	}

	/**
	 * The chosen country profile: a profile an add-on registers, or the stored
	 * choice whose add-on is off (the selector lists it), so it is there again
	 * when the add-on comes back. Without the selector on the form (no profile
	 * add-on active) the stored choice is kept as well.
	 */
	private static function country_profile( array $input ): string {
		$key = \MHMRentiva\Admin\CountryProfile\Profiles::OPTION;
		if ( ! \array_key_exists( $key, $input ) ) {
			return (string) SettingsCore::get( $key, '' );
		}

		$id = \is_scalar( $input[ $key ] ) ? \sanitize_key( (string) $input[ $key ] ) : '';
		if ( '' === $id ) {
			return '';
		}

		// A registered profile, or the stored one kept while its add-on is off.
		$stored = (string) SettingsCore::get( $key, '' );
		return \array_key_exists( $id, \MHMRentiva\Admin\CountryProfile\Profiles::registered() ) || $id === $stored ? $id : '';
	}

	/**
	 * Saved with the remainder collected online: what that changes, one line
	 * each, shown once however many times the save runs the sanitizer.
	 */
	private static function warn_remaining_online(): void {
		foreach ( \get_settings_errors( 'mhmrentiva_settings' ) as $error ) {
			if ( 'mhmrentiva_remaining_online_saved' === ( $error['code'] ?? '' ) ) {
				return;
			}
		}

		$lines = array(
			\__( 'Remaining payments are now collected online: you can no longer mark a remainder as paid in cash for your own vehicles; it is paid through a payment link.', 'mhm-rentiva' ),
			\__( 'Manual bookings on these vehicles are created in full, with a payment link instead of an offline payment.', 'mhm-rentiva' ),
			\__( 'When pickup is less than the cancellation period plus 24 hours away, the deposit option is not offered.', 'mhm-rentiva' ),
		);

		\add_settings_error(
			'mhmrentiva_settings',
			'mhmrentiva_remaining_online_saved',
			implode( '<br />', array_map( 'esc_html', $lines ) ),
			'warning'
		);
	}

	private static function sanitize_email_brand_settings( array $input, array $defaults ): array {
		$from_name = self::safe_text( $input['mhmrentiva_email_from_name'] ?? \get_bloginfo( 'name' ) );
		// Fix: Prevent boolean 'true' casted to '1' from being saved as sender name
		if ( '1' === $from_name || '0' === $from_name ) {
			$from_name = \get_bloginfo( 'name' );
		}

		$from_address = SettingsHelper::sanitize_field( $input['mhmrentiva_email_from_address'] ?? \get_option( 'admin_email' ), 'email' );
		// Fix: Prevent invalid emails or boolean casts
		if ( '1' === $from_address || ! \is_email( $from_address ) ) {
			$from_address = \get_option( 'admin_email' );
		}

		return array(
			'mhmrentiva_email_from_name'     => $from_name,
			'mhmrentiva_email_from_address'  => $from_address,
			'mhmrentiva_brand_name'          => self::safe_text( $input['mhmrentiva_brand_name'] ?? \get_bloginfo( 'name' ) ),
			'mhmrentiva_brand_logo_url'      => \esc_url_raw( $input['mhmrentiva_brand_logo_url'] ?? '' ),
			'mhmrentiva_email_header_image'  => \esc_url_raw( $input['mhmrentiva_email_header_image'] ?? '' ),
			'mhmrentiva_email_primary_color' => \sanitize_hex_color( $input['mhmrentiva_email_primary_color'] ?? '#1e88e5' ),
			'mhmrentiva_email_base_color'    => \sanitize_hex_color( $input['mhmrentiva_email_base_color'] ?? '#667eea' ),
			'mhmrentiva_email_footer_text'   => SettingsHelper::sanitize_field( $input['mhmrentiva_email_footer_text'] ?? '', 'textarea' ),
		);
	}

	private static function sanitize_email_sending_settings( array $input, array $defaults ): array {
		return array(
			'mhmrentiva_email_reply_to'                 => SettingsHelper::sanitize_field( $input['mhmrentiva_email_reply_to'] ?? \get_option( 'admin_email' ), 'email' ),
			'mhmrentiva_email_send_enabled'             => self::get_bool( $input, 'mhmrentiva_email_send_enabled' ),
			'mhmrentiva_email_test_mode'                => self::get_bool( $input, 'mhmrentiva_email_test_mode' ),
			'mhmrentiva_email_test_address'             => SettingsHelper::sanitize_field( $input['mhmrentiva_email_test_address'] ?? \get_option( 'admin_email' ), 'email' ),
			'mhmrentiva_email_template_path'            => self::safe_text( $input['mhmrentiva_email_template_path'] ?? 'mhm-rentiva/emails/' ),
			'mhmrentiva_email_auto_send'                => self::get_bool( $input, 'mhmrentiva_email_auto_send' ),
			'mhmrentiva_email_log_enabled'              => self::get_bool( $input, 'mhmrentiva_email_log_enabled' ),
			'mhmrentiva_email_log_retention_days'       => self::get_int( $input, 'mhmrentiva_email_log_retention_days', 30, 1, 365 ),
			'mhmrentiva_customer_welcome_email'         => self::get_bool( $input, 'mhmrentiva_customer_welcome_email' ),
			'mhmrentiva_customer_booking_notifications' => self::get_bool( $input, 'mhmrentiva_customer_booking_notifications' ),
		);
	}

	/**
	 * The site-wide rental deposit (Payment tab). Same shape as the transfer
	 * deposit: an enum and a 1-100 integer rate.
	 *
	 * @param array<string, mixed> $input   Input data.
	 * @param array<string, mixed> $current Stored settings.
	 * @return array<string, mixed>
	 */
	private static function sanitize_rental_deposit_settings( array $input, array $current ): array {
		return self::pay_at_pickup_values( $input, $current, true ) + array(
			'mhmrentiva_classic_cart'  => '1' === (string) ( $input['mhmrentiva_classic_cart'] ?? '' ) ? '1' : '0',
			OnePageBooking::OPTION_KEY => '1' === (string) ( $input[ OnePageBooking::OPTION_KEY ] ?? '' ) ? '1' : '0',
		);
	}

	/**
	 * The rental deposit with "pay at pickup": the type, the type
	 * the site had before it, the rate and the hours to answer a request.
	 *
	 * The four stand together. A save that does not send the type changes none of
	 * them, and one that sends the type keeps whichever of the others it leaves
	 * out. On the way in the earlier type is the one that was stored, and it stays
	 * for as long as the mode does: vendor vehicles go on with it. Running
	 * twice over its own answer changes nothing (WordPress does that on the first
	 * save of an option).
	 *
	 * @param array<string, mixed> $input   Input data.
	 * @param array<string, mixed> $current Stored settings.
	 * @param bool                 $form    The Payment tab was posted; false for a
	 *                                      write from code, which may carry the
	 *                                      earlier type of the site it comes from.
	 * @return array<string, mixed> Empty when the type was not sent.
	 */
	private static function pay_at_pickup_values( array $input, array $current, bool $form ): array {
		if ( ! isset( $input[ PayAtPickup::TYPE_OPTION_KEY ] ) ) {
			return array();
		}

		$old_rate  = self::get_int( $current, 'mhmrentiva_rental_deposit_rate', 10, 1, 100 );
		$old_hours = self::numeric_or_default( $current, PayAtPickup::HOURS_OPTION_KEY, 24, 1, 720 );

		return self::type_and_base( $input, $current, $form, PayAtPickup::TYPE_OPTION_KEY, PayAtPickup::BASE_OPTION_KEY, 'percentage' ) + array(
			'mhmrentiva_rental_deposit_rate' => self::get_int( $input, 'mhmrentiva_rental_deposit_rate', $old_rate, 1, 100 ),
			PayAtPickup::HOURS_OPTION_KEY    => self::numeric_or_default( $input, PayAtPickup::HOURS_OPTION_KEY, $old_hours, 1, 720 ),
		);
	}

	/**
	 * A deposit type and the type the site had before "pay at pickup": see
	 * pay_at_pickup_values().
	 *
	 * Outside the mode the earlier type is the type itself. Code that reads the
	 * settings, changes the type and writes them back sends the stored one
	 * along; only another one than that was brought by the write.
	 *
	 * @param array<string, mixed> $input   Input data.
	 * @param array<string, mixed> $current Stored settings.
	 * @return array<string, string>
	 */
	private static function type_and_base( array $input, array $current, bool $form, string $type_key, string $base_key, string $fallback ): array {
		$normal   = array( 'full_payment', 'percentage' );
		$scalar   = static fn ( array $from, string $key ): string => is_scalar( $from[ $key ] ?? null ) ? (string) $from[ $key ] : '';
		$type     = self::validate_enum( $scalar( $input, $type_key ), array( ...$normal, PayAtPickup::VALUE ), $fallback );
		$old_type = $scalar( $current, $type_key );
		$old_base = $scalar( $current, $base_key );
		$sent     = $scalar( $input, $base_key );

		if ( PayAtPickup::VALUE !== $type ) {
			$base = $type;
		} elseif ( ! $form && $sent !== $old_base && in_array( $sent, $normal, true ) ) {
			$base = $sent;
		} else {
			$base = self::validate_enum( PayAtPickup::VALUE === $old_type ? $old_base : $old_type, $normal, $fallback );
		}

		return array(
			$type_key => $type,
			$base_key => $base,
		);
	}

	/**
	 * The transfer deposit, its two types kept together in the same way.
	 *
	 * @param array<string, mixed> $input   Input data.
	 * @param array<string, mixed> $current Stored settings.
	 * @param bool                 $form    See pay_at_pickup_values().
	 * @return array<string, mixed> Only what was sent.
	 */
	private static function transfer_deposit_values( array $input, array $current, bool $form ): array {
		$out = array();
		if ( isset( $input[ PayAtPickup::TRANSFER_TYPE_OPTION_KEY ] ) ) {
			$out = self::type_and_base( $input, $current, $form, PayAtPickup::TRANSFER_TYPE_OPTION_KEY, PayAtPickup::TRANSFER_BASE_OPTION_KEY, 'full_payment' );
		}
		if ( isset( $input['mhmrentiva_transfer_deposit_rate'] ) ) {
			$old_rate                                = self::get_int( $current, 'mhmrentiva_transfer_deposit_rate', 20, 1, 100 );
			$out['mhmrentiva_transfer_deposit_rate'] = self::get_int( $input, 'mhmrentiva_transfer_deposit_rate', $old_rate, 1, 100 );
		}

		return $out;
	}

	private static function sanitize_frontend_settings( array $input, array $defaults ): array {
		$out   = array(
			'mhmrentiva_vehicle_cards_per_page' => self::get_int( $input, 'mhmrentiva_vehicle_cards_per_page', 12, 1, 50 ),
			'mhmrentiva_vehicle_default_sort'   => self::validate_enum( $input['mhmrentiva_vehicle_default_sort'] ?? '', array( 'price_asc', 'price_desc', 'name_asc', 'name_desc', 'year_desc', 'year_asc' ), 'price_asc' ),
		);
		$slugs = array( 'mhmrentiva_endpoint_bookings', 'mhmrentiva_endpoint_favorites', 'mhmrentiva_endpoint_payment_history', 'mhmrentiva_endpoint_messages', 'mhmrentiva_endpoint_edit_account' );
		foreach ( $slugs as $s ) {
			$out[ $s ] = \sanitize_title( $input[ $s ] ?? ( $defaults[ $s ] ?? '' ) );
		}

		$urls = array( 'mhmrentiva_booking_url', 'mhmrentiva_login_url', 'mhmrentiva_register_url', 'mhmrentiva_vehicles_list_url', 'mhmrentiva_search_url', 'mhmrentiva_contact_url' );
		foreach ( $urls as $u ) {
			$out[ $u ] = self::safe_text( $input[ $u ] ?? '' );
		}

		$texts = array(
			'mhmrentiva_text_book_now',
			'mhmrentiva_text_view_details',
			'mhmrentiva_text_make_booking',
			'mhmrentiva_text_cancel_booking',
			'mhmrentiva_text_added_to_favorites',
			'mhmrentiva_text_removed_from_favorites',
			'mhmrentiva_text_login_here',
			'mhmrentiva_text_processing',
			'mhmrentiva_text_loading',
			'mhmrentiva_text_error',
			'mhmrentiva_text_booking_success',
			'mhmrentiva_text_first_name',
			'mhmrentiva_text_last_name',
			'mhmrentiva_text_email',
			'mhmrentiva_text_phone',
			'mhmrentiva_text_select_vehicle',
			'mhmrentiva_text_select_dates',
			'mhmrentiva_text_invalid_dates',
			'mhmrentiva_text_select_payment_type',
			'mhmrentiva_text_select_payment_method',
			'mhmrentiva_text_calculating',
			'mhmrentiva_text_payment_redirect',
			'mhmrentiva_text_payment_success',
			'mhmrentiva_text_payment_cancelled',
			'mhmrentiva_text_popup_blocked',
			'mhmrentiva_text_view_dashboard',
			'mhmrentiva_text_back_to_bookings',
			'mhmrentiva_text_already_have_account',
		);
		foreach ( $texts as $t ) {
			if ( isset( $input[ $t ] ) ) {
				$out[ $t ] = self::safe_text( $input[ $t ] );
			}
		}

		$out['mhmrentiva_text_login_required'] = \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_text_login_required'] ?? '' );

		return array_merge( $out, self::sanitize_accent_settings( $input ) );
	}

	/**
	 * Accent colour (Frontend tab): mode auto|custom; colour '' or a
	 * lower-case 6-digit '#rrggbb' (never null). Custom with no colour falls
	 * back to Automatic and says so.
	 *
	 * @param array<string, mixed> $input Input data.
	 * @return array{mhmrentiva_accent_mode: string, mhmrentiva_accent_color: string}
	 */
	public static function sanitize_accent_settings( array $input ): array {
		$raw_mode = $input['mhmrentiva_accent_mode'] ?? '';
		$mode     = self::validate_enum( \is_string( $raw_mode ) ? $raw_mode : '', array( 'auto', 'custom' ), 'auto' );

		$raw_color = $input['mhmrentiva_accent_color'] ?? '';
		$color     = \is_string( $raw_color ) ? \sanitize_hex_color( trim( $raw_color ) ) : null;
		$color     = \MHMRentiva\Core\Color\ColorMath::normalize( $color ) ?? '';

		if ( 'custom' === $mode && '' === $color ) {
			$mode = 'auto';
			\add_settings_error(
				'mhmrentiva_settings',
				'mhmrentiva_accent_color_empty',
				\__( 'No custom color was chosen, so the accent color stays Automatic.', 'mhm-rentiva' ),
				'warning'
			);
		}

		return array(
			'mhmrentiva_accent_mode'  => $mode,
			'mhmrentiva_accent_color' => $color,
		);
	}

	private static function sanitize_comments_settings( array $input, array $current ): array {
		if ( ! isset( $input['mhmrentiva_comments_settings'] ) || ! \is_array( $input['mhmrentiva_comments_settings'] ) ) {
			return array();
		}

		$in = $input['mhmrentiva_comments_settings'];

		// Process spam_words - can be textarea (comma-separated) or array
		$spam_words_raw = $in['spam_protection']['spam_words'] ?? '';
		if ( \is_string( $spam_words_raw ) ) {
			$spam_words = array_filter( array_map( 'trim', explode( ',', $spam_words_raw ) ) );
		} elseif ( \is_array( $spam_words_raw ) ) {
			$spam_words = array_map( array( self::class, 'safe_text' ), $spam_words_raw );
		} else {
			$spam_words = array();
		}

		return array(
			'comments_approval'        => array(
				'auto_approve'         => (bool) ( $in['approval']['auto_approve'] ?? false ),
				'require_login'        => (bool) ( $in['approval']['require_login'] ?? true ),
				'allow_guest_comments' => (bool) ( $in['approval']['allow_guest_comments'] ?? false ),
				'moderation_required'  => (bool) ( $in['approval']['moderation_required'] ?? true ),
				'admin_notification'   => (bool) ( $in['approval']['admin_notification'] ?? true ),
			),
			'comments_limits'          => array(
				'comments_per_page'        => self::clamp_value( (int) ( $in['limits']['comments_per_page'] ?? 10 ), 1, 100 ),
				'max_comments_per_user'    => self::clamp_value( (int) ( $in['limits']['max_comments_per_user'] ?? 0 ), 0, 100 ),
				'max_comments_per_vehicle' => self::clamp_value( (int) ( $in['limits']['max_comments_per_vehicle'] ?? 0 ), 0, 1000 ),
				'comment_length_min'       => self::clamp_value( (int) ( $in['limits']['comment_length_min'] ?? 5 ), 1, 1000 ),
				'comment_length_max'       => self::clamp_value( (int) ( $in['limits']['comment_length_max'] ?? 1000 ), 10, 5000 ),
				'rating_required'          => (bool) ( $in['limits']['rating_required'] ?? true ),
			),
			'comments_display'         => array(
				'show_ratings'        => (bool) ( $in['display']['show_ratings'] ?? true ),
				'show_avatars'        => (bool) ( $in['display']['show_avatars'] ?? true ),
				'show_dates'          => (bool) ( $in['display']['show_dates'] ?? true ),
				'show_edit_buttons'   => (bool) ( $in['display']['show_edit_buttons'] ?? true ),
				'show_delete_buttons' => (bool) ( $in['display']['show_delete_buttons'] ?? true ),
				'allow_editing'       => (bool) ( $in['display']['allow_editing'] ?? true ),
				'allow_deletion'      => (bool) ( $in['display']['allow_deletion'] ?? true ),
				'edit_time_limit'     => self::clamp_value( (int) ( $in['display']['edit_time_limit'] ?? 24 ), 0, 168 ),
				'sort_order'          => self::validate_enum( $in['display']['sort_order'] ?? 'newest', array( 'newest', 'oldest', 'highest_rated', 'lowest_rated' ), 'newest' ),
				'pagination'          => (bool) ( $in['display']['pagination'] ?? true ),
			),
			'comments_spam_protection' => array(
				'enabled'             => (bool) ( $in['spam_protection']['enabled'] ?? true ),
				'rate_limiting'       => array(
					'enabled'         => (bool) ( $in['spam_protection']['rate_limiting']['enabled'] ?? true ),
					'time_window'     => self::clamp_value( (int) ( $in['spam_protection']['rate_limiting']['time_window'] ?? 1 ), 1, 60 ),
					'max_attempts'    => self::clamp_value( (int) ( $in['spam_protection']['rate_limiting']['max_attempts'] ?? 1 ), 1, 10 ),
					'cooldown_period' => self::clamp_value( (int) ( $in['spam_protection']['rate_limiting']['cooldown_period'] ?? 10 ), 1, 60 ),
				),
				'duplicate_detection' => array(
					'enabled'        => (bool) ( $in['spam_protection']['duplicate_detection']['enabled'] ?? true ),
					'time_window'    => self::clamp_value( (int) ( $in['spam_protection']['duplicate_detection']['time_window'] ?? 1 ), 1, 60 ),
					'max_duplicates' => self::clamp_value( (int) ( $in['spam_protection']['duplicate_detection']['max_duplicates'] ?? 1 ), 0, 10 ),
					'check_content'  => (bool) ( $in['spam_protection']['duplicate_detection']['check_content'] ?? true ),
				),
				'spam_words'          => $spam_words,
			),
			'comments_notifications'   => array(
				'admin_new_comment'     => (bool) ( $in['notifications']['admin_new_comment'] ?? true ),
				'admin_comment_edited'  => (bool) ( $in['notifications']['admin_comment_edited'] ?? true ),
				'admin_comment_deleted' => (bool) ( $in['notifications']['admin_comment_deleted'] ?? true ),
				'user_comment_approved' => (bool) ( $in['notifications']['user_comment_approved'] ?? true ),
				'user_comment_rejected' => (bool) ( $in['notifications']['user_comment_rejected'] ?? true ),
			),
			'comments_cache'           => array(
				'enabled'          => (bool) ( $in['cache']['enabled'] ?? true ),
				'duration'         => self::clamp_value( (int) ( $in['cache']['duration'] ?? 15 ), 1, 1440 ),
				'clear_on_comment' => (bool) ( $in['cache']['clear_on_comment'] ?? true ),
				'clear_on_edit'    => (bool) ( $in['cache']['clear_on_edit'] ?? true ),
				'clear_on_delete'  => (bool) ( $in['cache']['clear_on_delete'] ?? true ),
			),
		);
	}

	private static function sanitize_comparison_settings( array $input, array $current ): array {
		if ( ! isset( $input['comparison_fields'] ) || ! \is_array( $input['comparison_fields'] ) ) {
			return array();
		}

		$sanitized = array();
		foreach ( $input['comparison_fields'] as $cat => $fields ) {
			$cat_key = \sanitize_key( (string) $cat );
			if ( $cat_key && \is_array( $fields ) ) {
				$sanitized[ $cat_key ] = array_map( '\sanitize_key', $fields );
			}
		}
		return array( 'comparison_fields' => $sanitized );
	}

	/**
	 * Sanitize Addon Settings
	 */
	private static function sanitize_addon_settings( array $input, array $defaults ): array {
		// "Require Confirmation" was removed (2026-12-15): saved and never read. A value
		// an older site stored stays in the option, inert; nothing reads it.
		return array(
			'mhmrentiva_addon_show_prices_in_calendar' => self::get_bool( $input, 'mhmrentiva_addon_show_prices_in_calendar' ),
			'mhmrentiva_addon_display_order'           => self::validate_enum( $input['mhmrentiva_addon_display_order'] ?? '', array( 'menu_order', 'title', 'price_asc', 'price_desc', 'date_created' ), 'menu_order' ),
		);
	}

	/**
	 * Sanitize Transfer Settings
	 */
	private static function sanitize_transfer_settings( array $input, array $defaults, array $current = array() ): array {
		return self::transfer_deposit_values( $input, $current, true ) + array(
			'mhmrentiva_transfer_custom_types' => \MHMRentiva\Admin\Core\Helpers\Sanitizer::lines( $input['mhmrentiva_transfer_custom_types'] ?? '' ),
		);
	}

	private static function sanitize_site_info_settings( array $input, array $defaults ): array {
		return array(
			'mhmrentiva_brand_name'              => self::safe_text( $input['mhmrentiva_brand_name'] ?? \get_bloginfo( 'name' ) ),
			'mhmrentiva_site_url'                => \esc_url_raw( $input['mhmrentiva_site_url'] ?? \get_option( 'siteurl' ) ),
			'mhmrentiva_home_url'                => \esc_url_raw( $input['mhmrentiva_home_url'] ?? \get_option( 'home' ) ),
			'mhmrentiva_admin_email'             => SettingsHelper::sanitize_field( $input['mhmrentiva_admin_email'] ?? \get_option( 'admin_email' ), 'email' ),
			'mhmrentiva_site_language'           => self::safe_text( $input['mhmrentiva_site_language'] ?? \get_locale() ),
			'mhmrentiva_timezone'                => self::safe_text( $input['mhmrentiva_timezone'] ?? \wp_timezone_string() ),
			'mhmrentiva_support_email'           => SettingsHelper::sanitize_field( $input['mhmrentiva_support_email'] ?? '', 'email' ),
			'mhmrentiva_contact_phone'           => self::safe_text( $input['mhmrentiva_contact_phone'] ?? '' ),
			'mhmrentiva_contact_hours'           => self::safe_text( $input['mhmrentiva_contact_hours'] ?? '' ),
			'mhmrentiva_contact_address'         => self::safe_text( $input['mhmrentiva_contact_address'] ?? '' ),
			'mhmrentiva_contact_phone_note'      => self::safe_text( $input['mhmrentiva_contact_phone_note'] ?? '' ),
			'mhmrentiva_contact_response_note'   => self::safe_text( $input['mhmrentiva_contact_response_note'] ?? '' ),
			'mhmrentiva_contact_consent_enabled' => self::validate_enum( (string) ( $input['mhmrentiva_contact_consent_enabled'] ?? '0' ), array( '0', '1' ), '0' ),
			'mhmrentiva_contact_min_seconds'     => self::numeric_or_default( $input, 'mhmrentiva_contact_min_seconds', RenderStamp::DEFAULT_MIN_SECONDS, 0, 300 ),
			'mhmrentiva_contact_max_links'       => self::numeric_or_default( $input, 'mhmrentiva_contact_max_links', SpamCheck::DEFAULT_MAX_LINKS, 0, 100 ),
		);
	}

	private static function sanitize_datetime_settings( array $input, array $defaults ): array {
		return array(
			'mhmrentiva_time_format'   => self::safe_text( $input['mhmrentiva_time_format'] ?? 'H:i' ),
			'mhmrentiva_start_of_week' => self::get_int( $input, 'mhmrentiva_start_of_week', 1, 0, 6 ),
		);
	}

	/**
	 * Clamps a value between a minimum and maximum.
	 *
	 * @param int|float $value Input value.
	 * @param int|float $min   Minimum value.
	 * @param int|float $max   Maximum value.
	 * @return int|float Clamped value.
	 */
	private static function clamp_value( $value, $min, $max ) {
		return max( $min, min( $max, $value ) );
	}
}
