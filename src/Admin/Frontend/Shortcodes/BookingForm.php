<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes;

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly
}


use MHMRentiva\Admin\Addons\AddonPricingType;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Core\LocationContext;
use MHMRentiva\Admin\Payment\WooCommerce\CartRefusal;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Vehicle\PostType\Vehicle as PT_Vehicle;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;
use MHMRentiva\Admin\Settings\Core\SettingsCore;

/**
 * Booking Form Shortcode
 *
 * Advanced booking form - vehicle selection, add-ons, deposit system
 *
 * Usage: [rentiva_booking_form vehicle_id="123" show_addons="1" enable_deposit="1"]
 */
use MHMRentiva\Admin\Core\Security\VerifiedRequest;

final class BookingForm extends AbstractShortcode {






	/**
	 * Safe sanitize text field that handles null values
	 *
	 * @param mixed $value Value to sanitize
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
	 * Public GET filter params for this shortcode's shareable/bookmarkable
	 * "Book Now" URL (e.g.
	 * `?mhmrentiva_vehicle_id=123&mhmrentiva_pickup_date=2026-08-01&mhmrentiva_pickup_time=10:00`).
	 *
	 * Registered on WordPress's `query_vars` whitelist (see register_query_vars())
	 * so they are read via get_query_var() instead of raw $_GET.
	 *
	 * `pickup_date`, `return_date` and `pickup_location` are intentionally NOT
	 * listed here: SearchResults::PUBLIC_QUERY_VARS already registers them
	 * (ShortcodeServiceProvider registers every shortcode's register_hooks()
	 * unconditionally on `init`, regardless of which shortcodes are placed on
	 * which pages, so that registration is always active). Re-registering the
	 * same name twice here would be harmless but redundant.
	 *
	 * Every name carries the `mhmrentiva_` prefix (see query_var()), for the same
	 * reason as SearchResults: `query_vars` is a global namespace and a bare
	 * `vehicle_id`/`start_date` there is a name this plugin should not own.
	 *
	 * This is the URL namespace ONLY. The `.rv-booking-form` POST fields keep
	 * their existing unprefixed names (`vehicle_id`, `pickup_date`,
	 * `pickup_time`, ...): a POST body is not the `query_vars` whitelist, the
	 * booking submit/price/availability AJAX handlers read those names out of
	 * $_POST, and renaming them would break booking submission for no
	 * namespacing gain.
	 *
	 * @var array<int, string>
	 */
	public const PUBLIC_QUERY_VARS = array(
		'mhmrentiva_vehicle_id',
		'mhmrentiva_start_date',
		'mhmrentiva_end_date',
		'mhmrentiva_pickup_time',
		'mhmrentiva_return_time',
	);

	/**
	 * Logical keys behind PUBLIC_QUERY_VARS, in the same order. See
	 * SearchResults::FILTER_PARAMS.
	 *
	 * @var array<int, string>
	 */
	public const FILTER_PARAMS = array(
		'vehicle_id',
		'start_date',
		'end_date',
		'pickup_time',
		'return_time',
	);

	/**
	 * Reads a public "Book Now" URL param by its LOGICAL key; query_var()
	 * applies the wire prefix.
	 */
	private static function get_text(string $key, string $fallback = ''): string
	{
		$value = get_query_var(self::query_var($key), null);
		return ( null !== $value ) ? sanitize_text_field(wp_unslash( (string) $value)) : $fallback;
	}

	public const SHORTCODE = 'rentiva_booking_form';

	public static function register(): void
	{
		parent::register();

		add_action('wp_ajax_mhmrentiva_booking_form', array( self::class, 'ajax_booking_form' ));
		add_action('wp_ajax_nopriv_mhmrentiva_booking_form', array( self::class, 'ajax_booking_form' ));
		add_action('wp_ajax_mhmrentiva_calculate_price', array( self::class, 'ajax_calculate_price' ));
		add_action('wp_ajax_nopriv_mhmrentiva_calculate_price', array( self::class, 'ajax_calculate_price' ));

		// Availability check AJAX handlers
		add_action('wp_ajax_mhmrentiva_check_availability', array( self::class, 'ajax_check_availability' ));
		add_action('wp_ajax_nopriv_mhmrentiva_check_availability', array( self::class, 'ajax_check_availability' ));

		// Payment processing AJAX handlers
	}

	/**
	 * Registers this shortcode's public "Book Now" URL params on WP's
	 * query_vars whitelist. Called by parent::register() (AbstractShortcode)
	 * on `init`.
	 */
	protected static function register_hooks(): void
	{
		add_filter('query_vars', array( self::class, 'register_query_vars' ));
	}

	/**
	 * `query_vars` filter callback -- adds PUBLIC_QUERY_VARS and returns the array.
	 *
	 * @param array<int, string> $vars
	 * @return array<int, string>
	 */
	public static function register_query_vars(array $vars): array
	{
		return array_merge($vars, self::PUBLIC_QUERY_VARS);
	}

	protected static function get_shortcode_tag(): string
	{
		return 'rentiva_booking_form';
	}

	protected static function get_template_path(): string
	{
		return 'shortcodes/booking-form';
	}

	protected static function get_default_attributes(): array
	{
		return array(
			'vehicle_id'            => '',        // Specific vehicle ID
			'start_date'            => '',        // Start date
			'end_date'              => '',        // End date
			'show_vehicle_selector' => '1',       // Show vehicle selector
			// Return date prefill, N days after the chosen pickup (booking-form.js).
			// Empty = no prefill, as before it was applied.
			// The rental day limits are the Settings > Booking values (get_js_config()
			// and the server validation), not per form.
			'default_days'          => '',
			'show_addons'           => '1',       // Show add-ons
			'class'                 => '',        // Custom CSS class
			'redirect_url'          => '',        // Redirect after success
			'enable_deposit'        => '1',       // Deposit system active
			'form_title'            => '',        // Heading above the form; none when empty
			'show_vehicle_info'     => '1',       // Show vehicle information
			'show_time_select'      => '1',       // Show time selection inputs
		);
	}

	/**
	 * The front-end standard: AbstractShortcode wraps the form in `.rvs-shell`
	 * and loads the rvs chain; the template's root is `.rvs-booking`.
	 */
	protected static bool $rvs_shell = true;

	/**
	 * Unused: enqueue_assets() loads the rvs chain itself. Kept because the base
	 * class declares it.
	 */
	protected static function get_css_filename(): string
	{
		return '';
	}

	/**
	 * No per-shortcode stylesheet: rvs-booking.css comes with the rvs chain
	 * (AssetManager::enqueue_rvs_booking()). datepicker-custom.css is not loaded
	 * either: rvs-datepicker.css keeps the popup closed until a field opens it,
	 * and styles it once it carries the shell (beforeShow adds `rvs-shell rvs-dp`).
	 */
	protected static function get_css_files(array $atts = array()): array
	{
		return array();
	}

	protected static function enqueue_assets(array $atts = array()): void
	{
		\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_booking();
		parent::enqueue_assets($atts);
	}

	protected static function get_js_filename(): string
	{
		return 'booking-form.js';
	}

	protected static function get_css_dependencies(): array
	{
		return array( 'mhm-rentiva-css-variables' ); // Ensure CSS variables are loaded
	}

	protected static function get_js_dependencies(): array
	{
		// booking-form.js calls MHMRentivaToast.* -- toast.js is only ever
		// auto-loaded where a consumer's own deps declares it. The add-on
		// quantity steppers are rvs-stepper.js's.
		// mhm-rentiva-day-rule: the calendars' day rule, shared with the vehicle card (6.6.2).
		return array( 'jquery', 'jquery-ui-datepicker', 'mhm-rentiva-toast', 'mhm-rentiva-rvs-stepper', 'mhm-rentiva-day-rule' );
	}

	/**
	 * Never cached: the form carries a nonce, the visitor's
	 * window and the add-ons on sale right now, and the price behind it moves.
	 * The `mhmrentiva_shortcode_html_cache_enabled` filter is not consulted.
	 */
	protected static function is_caching_enabled(): bool
	{
		return false;
	}

	/**
	 * No cache key either: building one writes the cache version transient.
	 */
	protected static function get_cache_key(array $atts): string
	{
		return '';
	}

	protected static function get_localized_data(): array
	{
		return array(
			'ajax_url'           => admin_url('admin-ajax.php'), // ⭐ Changed from ajaxUrl to ajax_url for consistency
			'ajaxUrl'            => admin_url('admin-ajax.php'), // Keep both for backward compatibility
			'restUrl'            => rest_url('mhm-rentiva/v1/'),
			// '' in an editor preview: the same action authorizes the price/availability
			// quotes AND the booking submit, so the quotes are refused there too.
			'nonce'              => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_booking_form_nonce'), // Correct nonce
			'strings'            => self::get_localized_strings(),
			// The site's current date (Y-m-d): client-side date limits start here, not at the browser's clock.
			'siteToday'          => \MHMRentiva\Admin\Booking\Helpers\SiteTime::today(),
			'config'             => self::get_js_config(),
			'datepicker_options' => self::get_datepicker_options(),
			// Alternative-vehicle cards fall back to this when a suggested
			// vehicle has no featured image (Util::check_availability_with_alternatives()
			// sets 'image' from get_the_post_thumbnail_url(), which returns
			// false in that case). booking-form.js used to build the URL itself
			// from window.location.origin + '/wp-content/plugins/mhm-rentiva/...'
			// -- wrong on any install with a moved wp-content, a renamed plugin
			// folder or WordPress in a subdirectory, and pointing at a file
			// this plugin has never shipped either way.
			'placeholder_image'  => \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_placeholder_image_url(),
			'icons'              => array(
				'success' => \MHMRentiva\Helpers\Icons::get('success'),
				'warning' => \MHMRentiva\Helpers\Icons::get('warning'),
				'info'    => \MHMRentiva\Helpers\Icons::get('info'),
				'error'   => \MHMRentiva\Helpers\Icons::get('error'),
			),
		);
	}



	protected static function get_script_object_name(): string
	{
		return 'mhmRentivaBookingForm';
	}

	protected static function get_localized_strings(): array
	{
		return array(
			// Availability check messages
			'checking_availability'                 => __('Checking availability...', 'mhm-rentiva'),
			'vehicle_available'                     => __('Vehicle is available', 'mhm-rentiva'),
			'vehicle_not_available'                 => __('Vehicle is not available for the selected dates. Please choose different dates.', 'mhm-rentiva'),
			'vehicle_unavailable_with_alternatives' => __('Selected vehicle is not available, but we can suggest similar vehicles:', 'mhm-rentiva'),
			'availability_check_failed'             => __('Availability check failed', 'mhm-rentiva'),
			'select_this_vehicle'                   => __('Select This Vehicle', 'mhm-rentiva'),
			'total'                                 => __('Total', 'mhm-rentiva'),
			// The phone's summary band toggle (booking-form.js swaps the label).
			'show_summary'                          => __('Show summary', 'mhm-rentiva'),
			'hide_summary'                          => __('Hide summary', 'mhm-rentiva'),

			// Payment messages
			'redirecting_to_payment'                => __('Redirecting to payment page...', 'mhm-rentiva'),
			'payment_completed'                     => __('Payment completed successfully!', 'mhm-rentiva'),
			'payment_cancelled'                     => __('Payment cancelled. Your booking is in pending status.', 'mhm-rentiva'),
			'payment_status_unknown'                => __('Payment status is unknown. Please check.', 'mhm-rentiva'),
			'popup_blocked_redirecting'             => __('Popup blocked. Redirecting to payment page...', 'mhm-rentiva'),
			'select_payment_gateway'                => __('Please select a payment gateway.', 'mhm-rentiva'),
			'selectPaymentType'                     => __('Please select a payment type.', 'mhm-rentiva'),
			'selectPaymentMethod'                   => __('Please select a payment method.', 'mhm-rentiva'),
			'login_required'                        => __('Please log in to manage favorites.', 'mhm-rentiva'),
			'added_to_favorites'                    => __('Added to favorites', 'mhm-rentiva'),
			'removed_from_favorites'                => __('Removed from favorites', 'mhm-rentiva'),
			'add_to_favorites'                      => __('Add to favorites', 'mhm-rentiva'),
			'remove_from_favorites'                 => __('Remove from favorites', 'mhm-rentiva'),
			'terms_error'                           => __('You must accept the terms and conditions to complete your booking.', 'mhm-rentiva'),
			'agreement_required'                    => __('To complete your booking, accept the rental agreement.', 'mhm-rentiva'),

			// Booking messages
			'booking_created'                       => __('Your booking has been successfully created!', 'mhm-rentiva'),
			'booking_created_with_id'               => __('Your booking has been successfully created! Booking No:', 'mhm-rentiva'),
			'invalid_dates'                         => __('Return date must be after pickup date.', 'mhm-rentiva'),

			// Form validation
			'please_select_vehicle'                 => __('Please select a vehicle', 'mhm-rentiva'),
			'please_enter_dates'                    => __('Please enter pickup and dropoff dates', 'mhm-rentiva'),
			'dropoff_after_pickup'                  => __('Dropoff date must be after pickup date', 'mhm-rentiva'),
			'please_enter_name'                     => __('Please enter your full name', 'mhm-rentiva'),
			'please_enter_email'                    => __('Please enter a valid email address', 'mhm-rentiva'),
			'please_enter_phone'                    => __('Please enter your phone number', 'mhm-rentiva'),
			'selectPickupTime'                      => __('Please select pickup time.', 'mhm-rentiva'),
			'alternative_vehicles'                  => __('Alternative Vehicles', 'mhm-rentiva'),

			// Price display
			'per_day'                               => __('/day', 'mhm-rentiva'),
			'daily_price'                           => __('Daily Price', 'mhm-rentiva'),
			'days_count'                            => __('Days', 'mhm-rentiva'),
			'vehicle_total'                         => __('Vehicle Total', 'mhm-rentiva'),
			'addons_total'                          => __('Add-ons Total', 'mhm-rentiva'),
			'total_amount'                          => __('Total Amount', 'mhm-rentiva'),
			'deposit_amount'                        => __('Deposit Amount', 'mhm-rentiva'),
			'remaining_amount'                      => __('Remaining Amount', 'mhm-rentiva'),

			// Loading and errors
			'loading'                               => __('Loading...', 'mhm-rentiva'),
			'calculating'                           => __('Calculating...', 'mhm-rentiva'),
			'submitting'                            => __('Submitting...', 'mhm-rentiva'),
			// The submit button's label while a booking is being sent.
			'processing'                            => __('Processing...', 'mhm-rentiva'),
			'error_occurred'                        => __('An error occurred', 'mhm-rentiva'),
			'try_again'                             => __('Please try again', 'mhm-rentiva'),
			'connection_error'                      => __('Connection error', 'mhm-rentiva'),
			// booking-form.js substitutes config.min_days into this string with a
			// plain .replace('%d', …). The count is therefore known HERE, at
			// localize time, so the plural form can be -- and must be -- chosen
			// on this side: a one-day minimum used to read "Minimum rental
			// period is 1 days." Both halves come from min_rental_days() so the
			// form and the number cannot drift apart.
			/* translators: %d: minimum days */
			'min_days_error'                        => _n(
				'Minimum rental period is %d day.',
				'Minimum rental period is %d days.',
				self::min_rental_days(),
				'mhm-rentiva'
			),
			/* translators: %d: maximum days */
			'max_days_error'                        => _n(
				'Maximum rental period is %d day.',
				'Maximum rental period is %d days.',
				self::max_rental_days(),
				'mhm-rentiva'
			),
		);
	}

	/**
	 * The rental-day bounds, read in ONE place.
	 *
	 * Both halves of the sentence come from here: get_localized_strings() picks a
	 * plural form with these numbers and get_js_config() ships the very same
	 * numbers to the browser, which substitutes them into that string. Two
	 * independent reads of one setting would be correct today and a silent
	 * mismatch the first time either moved -- the sentence saying "day" while
	 * the browser prints 7.
	 *
	 * Public because the search surfaces (SearchResults, UnifiedSearch) enforce
	 * the same minimum and must read it from the same key the Vehicle tab writes.
	 */
	public static function min_rental_days(): int
	{
		return (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_min_rental_days', 1);
	}

	private static function max_rental_days(): int
	{
		return (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_max_rental_days', 30);
	}

	/**
	 * The attributes with the link's own car and window over them.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 * @return array<string, mixed>
	 */
	private static function with_link_params(array $atts): array
	{
		// Check URL parameters and override shortcode parameters
		$vehicle_id_param = self::get_text('vehicle_id');
		if ($vehicle_id_param !== '') {
			$atts['vehicle_id'] = $vehicle_id_param;
		}

		$start_date_param = self::get_text('start_date');
		if ($start_date_param !== '') {
			$atts['start_date'] = $start_date_param;
		}

		$end_date_param = self::get_text('end_date');
		if ($end_date_param !== '') {
			$atts['end_date'] = $end_date_param;
		}

		// Also accept pickup_date / return_date (sent by unified search form).
		if (empty($atts['start_date'])) {
			$pickup_date_param = self::get_text('pickup_date');
			if ($pickup_date_param !== '') {
				$atts['start_date'] = $pickup_date_param;
			}
		}
		if (empty($atts['end_date'])) {
			$return_date_param = self::get_text('return_date');
			if ($return_date_param !== '') {
				$atts['end_date'] = $return_date_param;
			}
		}

		// Read time params from URL.
		$atts['pickup_time'] = self::get_text('pickup_time');
		// A time the select does not list leaves the field empty: the summary and
		// the "Change" link must not name it either.
		if (! in_array($atts['pickup_time'], \MHMRentiva\Admin\Booking\Helpers\SiteTime::half_hours(), true)) {
			$atts['pickup_time'] = '';
		}
		$atts['return_time'] = self::get_text('return_time');

		return $atts;
	}

	/**
	 * The car and window a "Book now" link carries, dates as Y-m-d; a part the
	 * link does not name, or names wrongly, is 0 or ''.
	 *
	 * @return array{vehicle_id: int, pickup_date: string, return_date: string, pickup_time: string}
	 */
	public static function linked_window(): array
	{
		$atts = self::with_link_params(array());

		return array(
			'vehicle_id'  => absint($atts['vehicle_id'] ?? 0),
			'pickup_date' => self::iso_date( (string) ( $atts['start_date'] ?? '' )),
			'return_date' => self::iso_date( (string) ( $atts['end_date'] ?? '' )),
			'pickup_time' => (string) $atts['pickup_time'],
		);
	}

	/**
	 * The "Default Rental Days" setting as a length the site accepts: never
	 * below the minimum rental, never above the maximum. When the two limits
	 * disagree (minimum above maximum) the minimum wins, as the booking
	 * validation does.
	 */
	public static function default_rental_days(): int
	{
		$min     = max(1, self::min_rental_days());
		$max     = self::max_rental_days();
		$default = (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_default_rental_days', 1);
		if ($max > 0) {
			$default = min($default, $max);
		}
		return max($min, $default);
	}

	protected static function get_js_config(): array
	{
		return array(
			'currency_symbol'      => CurrencyHelper::get_currency_symbol(),
			'currency_position'    => CurrencyHelper::get_currency_position(),
			'locale'               => \MHMRentiva\Admin\Core\LanguageHelper::get_current_js_locale(),
			// booking-form.js formatMoney() groups with these, so its prices match
			// the CurrencyHelper::format_price( $x, 0 ) amounts the template prints.
			'thousand_separator'   => CurrencyHelper::get_thousand_separator(),
			'decimal_separator'    => CurrencyHelper::get_decimal_separator(),
			// The deposit summary is driven per vehicle by each price response
			// ('payment_type' => 'full' when no deposit applies); this flag only
			// says the summary exists. The option it used to read had no writer.
			'enable_deposit'       => true,
			'default_payment'      => get_option('mhmrentiva_default_payment', 'deposit'),
			'min_days'             => self::min_rental_days(),
			'max_days'             => self::max_rental_days(),
			'advance_booking_days' => (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_advance_booking_days', 365),
		);
	}

	protected static function prepare_template_data(array $atts): array
	{
		$atts = self::with_link_params($atts);

		// No pickup location from the URL: the car is picked up and returned at
		// its own point, derived from the vehicle below.

		// The window as ISO dates (Y-m-d), before the fields get the site format:
		// the summary and the "Change" link speak ISO.
		$iso_start = self::iso_date( (string) ( $atts['start_date'] ?? '' ));
		$iso_end   = self::iso_date( (string) ( $atts['end_date'] ?? '' ));

		// A pickup nobody can book (passed, no same-day pickup, too far ahead):
		// the date picker would move both fields to its own limits without a word
		// while the summary went on naming the dates asked for. Both fields and
		// the summary open empty instead, and the line under them says why.
		$dates_refusal = '' !== $iso_start ? \MHMRentiva\Admin\Booking\Helpers\Util::pickup_date_refusal($iso_start) : '';
		if ('' !== $dates_refusal) {
			$iso_start          = '';
			$iso_end            = '';
			$atts['start_date'] = '';
			$atts['end_date']   = '';
		}

		// Formatted dates for the fields, in the site's format and language: the
		// datepicker reads the field back with the site's month and day names
		// (DatepickerAssets), so an English month name would not parse on a
		// translated site. The timestamp is a UTC midnight, formatted in UTC.
		foreach (array(
			'start_date' => $iso_start,
			'end_date'   => $iso_end,
		) as $key => $iso) {
			if ('' !== $iso) {
				$atts[ $key ] = self::site_date($iso);
			}
		}

		// The rental of the link was refused on its way to the one page: the dates
		// stay, and the line under them says why.
		$dates_refusal = '' !== $dates_refusal ? $dates_refusal : OnePageBooking::refusal();

		$user_data         = self::prepare_user_data();
		$validation_result = self::validate_user_access();
		$show_addons       = filter_var($atts['show_addons'] ?? '1', FILTER_VALIDATE_BOOLEAN);
		$form_title        = trim( (string) ( $atts['form_title'] ?? '' ));

		$data = array(
			'atts'                  => $atts,
			// Per-instance id prefix: two forms on one page share no id. The form is
			// never cached (is_caching_enabled()), so the counter cannot freeze.
			'uid'                   => wp_unique_id('rvs-bf-'),
			'vehicles'              => array(),
			'selected_vehicle'      => null,
			'time_options'          => self::get_time_options(),
			'dates_refusal'         => $dates_refusal,
			'addons'                => self::get_available_addons(),
			'enable_deposit'        => filter_var($atts['enable_deposit'] ?? '1', FILTER_VALIDATE_BOOLEAN),
			'show_vehicle_selector' => filter_var($atts['show_vehicle_selector'] ?? '1', FILTER_VALIDATE_BOOLEAN),
			'show_addons'           => $show_addons,
			'show_vehicle_info'     => filter_var($atts['show_vehicle_info'] ?? '1', FILTER_VALIDATE_BOOLEAN),
			'show_time_select'      => filter_var($atts['show_time_select'] ?? '1', FILTER_VALIDATE_BOOLEAN),
			'default_days'          => max(0, min(365, (int) ( $atts['default_days'] ?? 0 ))),
			'form_title'            => $form_title,
			// The heading: the form's own title, else the journey's.
			'heading'               => '' !== $form_title ? $form_title : __('Complete your booking', 'mhm-rentiva'),
			// The site's booking page is this form: its heading is the page's h1, as
			// the vehicle's name is on the vehicle page. Elsewhere it is a section.
			'is_booking_page'       => self::is_booking_page(),
			'user_data'             => $user_data,
			'validation_error'      => $validation_result['error'] ?? null,
			'customer_settings'     => self::get_customer_settings(),
			'agreement'             => self::agreement_view(),
			'pickup_location_id'    => 0,
			'pickup_location_name'  => '',
			'prefill_pickup_time'   => (string) ( $atts['pickup_time'] ?? '' ),
		);

		// Vehicle list
		if ($data['show_vehicle_selector']) {
			$data['vehicles'] = self::get_available_vehicles();
		}

		// If specific vehicle is selected
		if (! empty($atts['vehicle_id'])) {
			$vehicle_id = intval($atts['vehicle_id']);
			// A vehicle this visitor may not read is not named: the form falls back to its list.
			$vehicle = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::is_readable_by_visitor($vehicle_id)
				? self::prepare_selected_vehicle($vehicle_id, $atts) // standard provider
				: null;
			if ($vehicle) {
				$data['selected_vehicle'] = $vehicle;
				// Hide vehicle selector when vehicle is selected
				$data['show_vehicle_selector'] = false;

				// The car's own pickup point (Case A). Case B learns it from the
				// quote answer once a car is chosen.
				$location = LocationContext::for_vehicle($vehicle_id);
				if (null !== $location) {
					$data['pickup_location_id']   = (int) $location->id;
					$data['pickup_location_name'] = (string) $location->name;
				}
			} else {
				// Gone, not for rent or not this visitor's to read: one message for all.
				$data['vehicle_refused'] = true;
			}
		}

		// One-page booking: this form asks for the car and the dates; the extras
		// and the agreement are on the checkout page.
		$data['one_page'] = OnePageBooking::shortens_form(self::offered_vehicles($data));
		if ($data['one_page']) {
			$data['required_addons'] = OnePageBooking::required_addons();
			$data['addons']          = array();
			$data['agreement']       = array(
				'enabled' => false,
				'html'    => '',
				'version' => '',
			);
		}

		$data['steps'] = \MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsSteps::items(1, self::sends_a_request($data), $data['one_page']);

		// Without a time select the form posts 12:00 both ways (hidden fields), so
		// the summary names that window, not the time the URL carried.
		$window_time = $data['show_time_select'] ? $data['prefill_pickup_time'] : '12:00';

		$data['addon_options'] = self::addon_options($data['addons'], $show_addons);
		$data['summary']       = self::summary_view(
			$data['selected_vehicle'],
			$data['show_vehicle_info'],
			array(
				'pickup_location' => $data['pickup_location_id'] > 0 ? (string) $data['pickup_location_id'] : '',
				'pickup_date'     => $iso_start,
				'pickup_time'     => $window_time,
				'return_date'     => $iso_end,
				'return_time'     => $data['show_time_select'] ? (string) $atts['return_time'] : '12:00',
			),
			$data['pickup_location_name'],
			// Case B on a site with rental locations: an empty, hidden line the
			// quote answer fills for the chosen car.
			null === $data['selected_vehicle'] && array() !== LocationContext::rental_locations()
		);

		return $data;
	}

	/**
	 * Does this form end in a rental request (pay at pickup)? With the vehicle
	 * still to be chosen, when every vehicle on the list is one.
	 *
	 * @param array<string, mixed> $data The form's data, its vehicle or its list filled in.
	 */
	private static function sends_a_request(array $data): bool
	{
		$ids = self::offered_vehicles($data);
		foreach ($ids as $id) {
			if (! \MHMRentiva\Admin\Payment\Pickup\PayAtPickup::applies_to_vehicle( (int) $id)) {
				return false;
			}
		}

		return array() !== $ids;
	}

	/**
	 * The form's car, or every car on its list.
	 *
	 * @param array<string, mixed> $data The form's data.
	 * @return array<int, mixed>
	 */
	private static function offered_vehicles(array $data): array
	{
		return null !== $data['selected_vehicle'] ? array( (int) $data['atts']['vehicle_id'] ) : array_column($data['vehicles'], 'id');
	}

	/**
	 * A date from the URL or the attribute as Y-m-d, or '' when it is not one.
	 */
	private static function iso_date(string $value): string
	{
		$value = trim($value);
		if ('' === $value) {
			return '';
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
			$date = \DateTime::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
			return $date && $date->format('Y-m-d') === $value ? $value : '';
		}
		$time = strtotime($value . ' UTC');
		return false !== $time ? gmdate('Y-m-d', $time) : '';
	}

	/**
	 * The add-ons as the form lists them.
	 *
	 * A service the operator marked required is charged on every rental and the
	 * server refuses a booking without it, so it is listed -- selected and
	 * locked -- even on a form told to hide the optional ones (show_addons="0").
	 * Kinds: `locked` (required, sold once: a ticked, disabled box), `locked_qty`
	 * (required, sold more than once: a stepper from 1), `check` (optional, sold
	 * once), `qty` (optional, sold more than once: a stepper from 0).
	 *
	 * @param array<int, array<string, mixed>> $addons get_available_addons().
	 * `unit` follows the price of a service charged for each rental day. The other
	 * two types are charged once on a rental, which has no passenger count.
	 *
	 * @return list<array{id: int, title: string, desc: string, price_html: string, unit: string, kind: string, min: int, max: int}>
	 */
	private static function addon_options(array $addons, bool $show_optional): array
	{
		$options = array();
		foreach ($addons as $addon) {
			$required = ! empty($addon['required']);
			if (! $required && ! $show_optional) {
				continue;
			}
			$max   = max(1, (int) ( $addon['max_quantity'] ?? 1 ));
			$parts = array();
			if ($required) {
				$parts[] = __('Required · included in the rental', 'mhm-rentiva');
			}
			$excerpt = trim( (string) ( $addon['description'] ?? '' ));
			if ('' !== $excerpt) {
				$parts[] = $excerpt;
			}
			if ($max > 1) {
				/* translators: %d: the most of this add-on one booking can take. */
				$parts[] = sprintf(__('up to %d', 'mhm-rentiva'), $max);
				$kind    = $required ? 'locked_qty' : 'qty';
			} else {
				$kind = $required ? 'locked' : 'check';
			}

			$options[] = array(
				'id'         => (int) $addon['id'],
				'title'      => (string) $addon['title'],
				'desc'       => implode(' · ', $parts),
				'price_html' => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( (float) $addon['price'])['html'],
				'unit'       => AddonPricingType::PER_DAY === ( $addon['pricing_type'] ?? '' ) ? __('/day', 'mhm-rentiva') : '',
				'kind'       => $kind,
				'min'        => $required ? 1 : 0,
				'max'        => $max,
			);
		}

		return $options;
	}

	/**
	 * The summary card's data (templates/partials/selected-vehicle-summary.php).
	 *
	 * Case A (a vehicle is known): the vehicle -- unless show_vehicle_info is
	 * off --, the window, the "Change" link back to the vehicle page and the
	 * daily price. Case B: an empty vehicle frame (`pick`) the script fills from
	 * the chosen option; no link until then.
	 *
	 * The location line ("Pickup and return: X") names the car's own pickup
	 * point; `location_slot` asks for it empty and hidden (Case B), for the
	 * quote answer's location_name to fill.
	 *
	 * @param array<string, mixed>|null $vehicle       prepare_selected_vehicle().
	 * @param array<string, string>     $window        Logical keys, ISO dates.
	 * @param string                    $location_name The car's pickup point, '' without one.
	 * @param bool                      $location_slot Render the line empty and hidden when there is no name.
	 * @return array<string, mixed>
	 */
	private static function summary_view(?array $vehicle, bool $show_vehicle_info, array $window, string $location_name, bool $location_slot = false): array
	{
		$vehicle_id = (int) ( $vehicle['id'] ?? 0 );
		$card       = null;
		if (null !== $vehicle && $vehicle_id > 0 && $show_vehicle_info) {
			$view = \MHMRentiva\Admin\Frontend\Shortcodes\Card\RvsCardView::from_vehicle($vehicle, array( 'image_size' => 'medium_large' ), $window);
			$card = array(
				'title' => (string) $view['title'],
				'image' => (array) $view['image'],
				'specs' => (string) $view['specs'],
			);
		}

		// The raw meta the booking calculation reads: the card's price helper turns
		// a missing price into a placeholder the calculation never uses.
		$daily = $vehicle_id > 0 ? (float) get_post_meta($vehicle_id, '_mhmrentiva_price_per_day', true) : 0.0;

		return array(
			'vehicle'       => $card,
			'pick'          => 0 === $vehicle_id && $show_vehicle_info,
			'location'      => $location_name,
			'location_slot' => $location_slot,
			'dates'         => self::window_text($window),
			'change_url'    => $vehicle_id > 0 ? \MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks::details_url($vehicle_id, $window) : '',
			'daily_html'    => $daily > 0 ? \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart($daily)['html'] : '',
		);
	}

	/**
	 * "6 November 2026 10:00 → 9 November 2026 10:00 · 3 days", or '' without
	 * both dates. Days are counted the way the booking counts them.
	 *
	 * @param array<string, string> $window Logical keys, ISO dates.
	 */
	private static function window_text(array $window): string
	{
		$start = (string) ( $window['pickup_date'] ?? '' );
		$end   = (string) ( $window['return_date'] ?? '' );
		if ('' === $start || '' === $end) {
			return '';
		}

		$format = (string) get_option('date_format', 'Y-m-d');
		$time   = (string) ( $window['pickup_time'] ?? '' );
		$time   = 1 === preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '';
		$from   = date_i18n($format, (int) strtotime($start . ' 00:00:00 UTC')) . ( '' !== $time ? ' ' . $time : '' );
		$to     = date_i18n($format, (int) strtotime($end . ' 00:00:00 UTC')) . ( '' !== $time ? ' ' . $time : '' );
		$text   = $from . ' → ' . $to;

		$at     = '' !== $time ? $time : '10:00';
		$parsed = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($start, $at, $end, $at);
		if (! is_wp_error($parsed)) {
			$days = \MHMRentiva\Admin\Booking\Helpers\Util::rental_days( (int) $parsed['start_ts'], (int) $parsed['end_ts']);
			if ($days > 0) {
				/* translators: %d: number of rental days. */
				$text .= ' · ' . sprintf(_n('%d day', '%d days', $days, 'mhm-rentiva'), $days);
			}
		}

		return $text;
	}

	/**
	 * Prepare user data for template (moved from template)
	 *
	 * @return array<string, mixed> User data array
	 */
	private static function prepare_user_data(): array
	{
		$current_user = wp_get_current_user();
		$is_logged_in = is_user_logged_in();
		$name         = self::profile_name($current_user);

		return array(
			'is_logged_in' => $is_logged_in,
			'user_id'      => $is_logged_in ? $current_user->ID : 0,
			'user_name'    => $is_logged_in ? $current_user->display_name : '',
			'user_email'   => $is_logged_in ? $current_user->user_email : '',
			'user_phone'   => $is_logged_in ? \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $current_user->ID) : '',
			'first_name'   => $name[0],
			'last_name'    => $name[1],
		);
	}

	/**
	 * Validate user access and data consent (moved from template)
	 *
	 * @return array<string, mixed> Validation result with 'error' key if validation fails
	 */
	private static function validate_user_access(): array
	{
		$data_consent_required = SettingsCore::get('mhmrentiva_customer_data_consent', '0');

		// Check data consent requirement for logged-in users
		if (is_user_logged_in() && $data_consent_required === '1') {
			if (! \MHMRentiva\Admin\Privacy\ConsentState::is_given(get_current_user_id())) {
				return array(
					'error' => __('You must provide consent for data processing before making a booking. Please update your account settings.', 'mhm-rentiva'),
				);
			}
		}

		return array();
	}

	/** Why this visitor may not book at all; '' when they may. */
	public static function access_refusal(): string
	{
		return (string) ( self::validate_user_access()['error'] ?? '' );
	}

	/**
	 * Get customer management settings (moved from template)
	 *
	 * @return array<string, mixed> Customer settings
	 */
	private static function get_customer_settings(): array
	{
		// The terms keys that used to sit here were read by nothing: the rental
		// agreement (agreement_view()) is the booking form's consent now.
		return array(
			'registration_required' => SettingsCore::get('mhmrentiva_customer_registration_required', '0'),
			'phone_required'        => SettingsCore::get('mhmrentiva_customer_phone_required', '0'),
			'data_consent_required' => SettingsCore::get('mhmrentiva_customer_data_consent', '0'),
		);
	}

	/** Is this request the site's booking page, not a page the form is placed on? */
	public static function is_booking_page(): bool
	{
		$page = \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_id(self::SHORTCODE);

		return null !== $page && is_page($page);
	}

	/**
	 * The rental agreement as the form shows it: off, or its text as HTML and
	 * the version (sha256) of that text, which the form posts back.
	 *
	 * @return array{enabled: bool, html: string, version: string}
	 */
	public static function agreement_view(): array
	{
		$agreement = self::site_language_agreement();

		return array(
			'enabled' => $agreement['enabled'],
			'html'    => $agreement['enabled'] ? \MHMRentiva\Helpers\AgreementText::to_html($agreement['text']) : '',
			'version' => $agreement['enabled'] ? hash('sha256', $agreement['text']) : '',
		);
	}

	/**
	 * The acceptance a submission carries into the booking: when, which text
	 * (sha256) and the text itself, so the booking keeps what the customer
	 * accepted after the setting changes. Empty while the agreement is off.
	 *
	 * @return array{terms_accepted_at?: string, terms_version?: string, terms_text?: string}
	 */
	public static function agreement_acceptance(): array
	{
		$agreement = self::site_language_agreement();
		if (! $agreement['enabled']) {
			return array();
		}

		return array(
			'terms_accepted_at' => gmdate('Y-m-d H:i:s'),
			'terms_version'     => hash('sha256', $agreement['text']),
			'terms_text'        => $agreement['text'],
		);
	}

	public static function cart_changed_message(): string
	{
		return __('Your cart has changed since you opened this page. Reload the page and try again.', 'mhm-rentiva');
	}

	public static function agreement_missing_message(): string
	{
		return __('To complete your booking, accept the rental agreement.', 'mhm-rentiva');
	}

	public static function agreement_changed_message(): string
	{
		return __('The rental agreement has changed. Reload the page and review it before booking.', 'mhm-rentiva');
	}

	/**
	 * The rental agreement in the site's language, on the page and in the
	 * submission alike. The submission runs in admin-ajax, where WordPress
	 * uses a logged-in customer's profile language; the built-in template
	 * would then be another text than the one the page showed.
	 *
	 * @return array{enabled: bool, text: string}
	 */
	private static function site_language_agreement(): array
	{
		$switched  = switch_to_locale(get_locale());
		$agreement = \MHMRentiva\Admin\Settings\Groups\BookingSettings::rental_agreement();
		if ($switched) {
			restore_previous_locale();
		}

		return $agreement;
	}

	/**
	 * Prepares rich vehicle data for Selected Vehicle Summary.
	 *
	 * @param int   $vehicle_id Vehicle ID.
	 * @param array $atts       Context attributes.
	 * @return array|null
	 */
	private static function prepare_selected_vehicle(int $vehicle_id, array $atts = array()): ?array
	{
		$vehicle_post = get_post($vehicle_id);
		if (! $vehicle_post || $vehicle_post->post_type !== 'mhmrentiva_vehicle') {
			return null;
		}

		// A transfer-only vehicle named in the URL is not preselected; the form
		// falls back to its (rental-only) vehicle selector.
		if (! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service($vehicle_id, 'rental')) {
			return null;
		}

		// Nor is a sample, for a visitor.
		if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses($vehicle_id)) {
			return null;
		}

		// Use standardized VehiclesList data (matches vehicle-card expectation)
		$atts_placeholder = array_merge($atts, array(
			'image_size'   => 'large',
			'max_features' => 6,
		));

		$vehicle_data = \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList::get_vehicle_data_for_shortcode($vehicle_id, $atts_placeholder);

		// Add booking-specific meta (Deposit etc.)
		$deposit = 0;
		if (class_exists('\MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator')) {
			$calc_result = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_vehicle_deposit($vehicle_id, 1);
			$deposit     = $calc_result['deposit_amount'] ?? 0;
		}

		$vehicle_data['deposit_amount'] = $deposit;

		// Map for vehicle-card-base expectations if nested differently
		// VehiclesList already returns a robust structure, but we ensure parity.

		return $vehicle_data;
	}

	/**
	 * @deprecated Use prepare_selected_vehicle() instead.
	 */
	private static function get_vehicle_data(int $vehicle_id): ?array
	{
		return self::prepare_selected_vehicle($vehicle_id);
	}

	private static function get_available_vehicles(): array
	{
		$vehicles = get_posts(
			array(
				'post_type'      => PT_Vehicle::POST_TYPE,
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$result = array();
		foreach ($vehicles as $vehicle) {
			// Check vehicle status - only show active vehicles
			$status = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_status($vehicle->ID);

			if ($status !== 'active') {
				continue;
			}

			// Rental form: transfer-only vehicles are not offered.
			if (! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service( (int) $vehicle->ID, 'rental')) {
				continue;
			}

			if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses( (int) $vehicle->ID)) {
				continue;
			}

			$feature_labels = self::feature_labels( (int) $vehicle->ID);

			$result[] = array(
				'id'             => $vehicle->ID,
				'title'          => $vehicle->post_title,
				// The summary's "Change" link for this choice (booking-form.js adds the window).
				'permalink'      => \MHMRentiva\Admin\Core\ShortcodeUrlManager::vehicle_page_url( (int) $vehicle->ID),
				'price_per_day'  => (string) get_post_meta($vehicle->ID, '_mhmrentiva_price_per_day', true),
				'category_name'  => \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList::get_vehicle_category($vehicle->ID),
				'featured_image' => get_the_post_thumbnail_url($vehicle->ID, 'large'),
				'features'       => $feature_labels,
				// The real score for the dropdown preview (same source as the card).
				'rating'         => \MHMRentiva\Admin\Vehicle\Helpers\RatingHelper::get_rating( (int) $vehicle->ID),
			);
		}

		return $result;
	}

	/**
	 * @return list<array{value: string, label: string}>
	 */
	private static function get_time_options(): array
	{
		return array_map(
			static fn(string $time): array => array(
				'value' => $time,
				'label' => $time,
			),
			\MHMRentiva\Admin\Booking\Helpers\SiteTime::half_hours()
		);
	}

	/**
	 * The return time of a rental booked through this form: the pickup time.
	 *
	 * The form shows the return time locked to the pickup time and posts a copy
	 * of it. The copy is not read back, because nothing obliges a request to
	 * have come from the form. Every endpoint of the form (submission, price
	 * quote, availability check) takes its return time from here, so the
	 * interval that is priced, length-checked and blocked is the same one.
	 *
	 * Util::rental_days() counts calendar dates and ignores the time of day, so
	 * this rule is what makes the priced days and the held hours the same here.
	 * Rentals booked elsewhere (the admin manual booking, an admin edit) may
	 * keep different times; how those are priced is a separate policy question.
	 */
	private static function return_time(string $pickup_time): string
	{
		return $pickup_time;
	}

	/**
	 * Get available add-ons
	 *
	 * @return array
	 */
	/**
	 * Get available add-ons
	 *
	 * @return array
	 */
	/**
	 * The add-on ids a submission is allowed to buy.
	 *
	 * A thin boundary on purpose: the decision lives here, where a test can run
	 * the same method the handler runs rather than a copy of its logic. It was
	 * extracted when the handler around it could not be exercised at all -- it
	 * answered with wp_send_json_* inside a try/catch that swallowed the
	 * terminator. That is no longer true of the handler, but the boundary earns
	 * its keep either way.
	 *
	 * Two parameter names because two clients post: the script sends `addons`,
	 * the plain form sends `selected_addons`. intList() flattens either shape, so
	 * one add-on posted as a scalar and several posted as `addons[]` both arrive
	 * as a list of ids.
	 *
	 * validate_numeric_array() asks only whether those ids are numbers. That was
	 * the whole of the check, which meant a replayed form could buy a service
	 * that had since been switched off, and a hand-made request could attach any
	 * post on the site as a "service" -- the offered list is markup, and nothing
	 * obliges a request to have come from it. AddonManager::filter_sellable()
	 * (inside AddonSelection::from_input()) is the refusal.
	 *
	 * Each accepted id carries its quantity (`addon_qty[<id>]`),
	 * clamped to its add-on's maximum; a missing one counts as 1.
	 *
	 * @param VerifiedRequest $req Verified request.
	 */
	private static function accept_submitted_selection(VerifiedRequest $req): \MHMRentiva\Admin\Addons\AddonSelection
	{
		$submitted = array();

		if ($req->has('addons')) {
			$submitted = \MHMRentiva\Admin\Core\SecurityHelper::validate_numeric_array($req->intList('addons'));
		} elseif ($req->has('selected_addons')) {
			$submitted = \MHMRentiva\Admin\Core\SecurityHelper::validate_numeric_array($req->intList('selected_addons'));
		}

		return \MHMRentiva\Admin\Addons\AddonSelection::from_input($submitted, $req->arr('addon_qty'));
	}

	/**
	 * The services this form may offer a customer.
	 *
	 * The query used to ask for published add-ons and nothing else, so a service
	 * switched to Pasif on the add-ons screen went grey in the admin and carried
	 * on being sold here -- while that screen's own meta box promised "Only
	 * active additional services are visible in booking form."
	 *
	 * The switch is now read through AddonManager::is_sellable(), the single
	 * answer the whole plugin uses, rather than re-spelled here. This list is
	 * defence in depth: what actually stops a disabled service being bought is
	 * AddonManager::filter_sellable() on the submitted ids, because nothing
	 * obliges a request to have come from this form.
	 */
	private static function get_available_addons(): array
	{
		$addons = get_posts(
			array(
				'post_type'      => 'mhmrentiva_addon',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
			)
		);

		$result = array();
		if (is_array($addons)) {
			foreach ($addons as $addon) {
				if ($addon instanceof \WP_Post && \MHMRentiva\Admin\Addons\AddonManager::is_sellable( (int) $addon->ID )) {
					$result[] = array(
						'id'           => $addon->ID,
						'title'        => $addon->post_title,
						'price'        => (string) get_post_meta($addon->ID, 'mhmrentiva_addon_price', true),
						'pricing_type' => AddonPricingType::sanitize(get_post_meta($addon->ID, '_mhmrentiva_addon_pricing_type', true)),
						'description'  => $addon->post_excerpt,
						'required'     => (bool) get_post_meta($addon->ID, 'mhmrentiva_addon_required', true),
						'max_quantity' => \MHMRentiva\Admin\Addons\AddonSelection::max_quantity( (int) $addon->ID ),
					);
				}
			}
		}

		return $result;
	}

	/**
	 * Write the endpoint's single JSON document.
	 *
	 * `wp_send_json_*` ends the request through `wp_die()`. Called from inside
	 * a `try` whose `catch` takes `Exception`, that terminator is swallowed and
	 * the catch appends a second, contradictory document after the first. In
	 * production `wp_die()` really dies so visitors never see it; the cost is
	 * that the endpoint cannot be measured at all, because a test asking what it
	 * answered gets a body that does not parse. So the three endpoints in this
	 * class collect an answer first and write it here, outside every try.
	 *
	 * Two refusals do NOT come through here and are written directly instead: the
	 * nonce guard at the top of each endpoint, and check_rate_limit_or_die().
	 * Both already sit outside the try, which is what the defect was about.
	 *
	 * @param array{ok: bool, data: array<string, mixed>} $answer Answer to write.
	 */
	private static function answer(array $answer): void
	{
		if ($answer['ok']) {
			wp_send_json_success($answer['data']);
			return;
		}

		wp_send_json_error($answer['data']);
	}

	/**
	 * @param array<string, mixed> $data Payload the endpoint succeeded with.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private static function succeeded(array $data): array
	{
		return array(
			'ok'   => true,
			'data' => $data,
		);
	}

	/**
	 * The WooCommerce notices waiting in the session, or null without them.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function cart_notices(): ?array
	{
		if (! function_exists('wc_get_notices') || ! did_action('woocommerce_init') || ! function_exists('WC') || ! WC()->session) {
			return null;
		}

		$notices = wc_get_notices();

		return is_array($notices) ? $notices : array();
	}

	/**
	 * The first error notice added since $before, as plain text, and whether
	 * what the cart already holds is the reason (CartRefusal). That one
	 * notice leaves the session, so the refusal is not shown again on another
	 * page; every other notice, earlier or added beside it, stays.
	 *
	 * @param array<string, mixed>|null $before cart_notices() before the cart was asked.
	 * @return array{message: string, cart: bool}
	 */
	private static function take_cart_refusal(?array $before): array
	{
		$none = array(
			'message' => '',
			'cart'    => false,
		);
		if (null === $before) {
			return $none;
		}

		$known  = array_column( (array) ( $before['error'] ?? array() ), 'notice');
		$all    = wc_get_notices();
		$all    = is_array($all) ? $all : array();
		$errors = array_values( (array) ( $all['error'] ?? array() ));
		foreach ($errors as $index => $notice) {
			$text = is_array($notice) ? (string) ( $notice['notice'] ?? '' ) : (string) $notice;
			if ('' === $text || in_array($text, $known, true)) {
				continue;
			}

			unset($errors[ $index ]);
			if (array() === $errors) {
				unset($all['error']);
			} else {
				$all['error'] = array_values($errors);
			}
			wc_set_notices($all);

			return array(
				'message' => trim(wp_strip_all_tags($text)),
				'cart'    => CartRefusal::is_one($notice),
			);
		}

		return $none;
	}

	/**
	 * The way out of a refusal the cart's own lines cause: the cart, where they
	 * can be paid for or removed. Null on a site whose cart page is gone.
	 *
	 * @return array{url: string, label: string}|null
	 */
	private static function cart_link(): ?array
	{
		// Not get_post_status(0): that reads the page being shown.
		$page = (int) wc_get_page_id('cart');
		if ($page <= 0 || 'publish' !== get_post_status($page)) {
			return null;
		}

		return array(
			'url'   => esc_url_raw(wc_get_cart_url()),
			'label' => __('View cart', 'mhm-rentiva'),
		);
	}

	/**
	 * The first and last name of a customer's profile, or neither: half a name
	 * (and a user name in its place) is not a person's name, and checkout asks
	 * for the whole one (WooCommerceBridge::with_order_contact()).
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function profile_name(\WP_User $user): array
	{
		$first = trim( (string) $user->first_name);
		$last  = trim( (string) $user->last_name);

		return '' !== $first && '' !== $last ? array( $first, $last ) : array( '', '' );
	}

	/**
	 * A refusal carrying just a message.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private static function failed(string $message): array
	{
		return array(
			'ok'   => false,
			'data' => array( 'message' => $message ),
		);
	}

	/**
	 * A refusal carrying a whole payload -- the availability check answers with
	 * alternative suggestions alongside the refusal, not with a message alone.
	 *
	 * @param array<string, mixed> $data Payload the endpoint refused with.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private static function refused(array $data): array
	{
		return array(
			'ok'   => false,
			'data' => $data,
		);
	}

	/**
	 * Exception text a visitor may see: the raw message only under WP_DEBUG.
	 */
	private static function safe_message(\Exception $e): string
	{
		$debug_mode = defined('WP_DEBUG') && WP_DEBUG;

		return \MHMRentiva\Admin\Core\SecurityHelper::get_safe_error_message(
			$e->getMessage(),
			$debug_mode
		);
	}

	/**
	 * AJAX booking form
	 *
	 * @return void
	 */
	public static function ajax_booking_form(): void
	{
		// Security checks
		if (! check_ajax_referer('mhmrentiva_booking_form_nonce', 'nonce', false)) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ));
			return;
		}

		$req = VerifiedRequest::from($_POST);

		// Rate limiting check
		\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit_or_die(
			'booking_form_submission',
			5, // 5 requests
			300, // 5 minutes
			__('Too many booking requests. Please wait 5 minutes.', 'mhm-rentiva')
		);

		if ('1' !== $req->text('one_page')) {
			self::answer(self::submit_rental($req));
			return;
		}

		// The short form shows no agreement, so it is taken only where the
		// checkout page will ask for it.
		if (! OnePageBooking::can_enter($req->int('vehicle_id'))) {
			self::answer(self::failed(self::cart_changed_message()));
			return;
		}
		self::answer(
			OnePageBooking::enter(
				$req->int('vehicle_id'),
				$req->text('pickup_date'),
				$req->text('dropoff_date'),
				$req->text('pickup_time')
			)
		);
	}

	/**
	 * Take the submitted booking as far as the payment handover, as an answer
	 * the caller writes.
	 *
	 * Five of the refusals below used to fall through: they wrote their error
	 * document and carried on, and only wp_die() inside wp_send_json_error()
	 * kept the request from continuing past them -- including the locked
	 * overlap check, which stands between a visitor and double-booking a
	 * vehicle. They return now, so the guarantee is the code's rather than
	 * wp_die()'s.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	public static function submit_rental(VerifiedRequest $req, bool $one_page = false): array
	{
		$line = self::rental_line($req, $one_page);
		if (! $line['ok']) {
			return $line;
		}

		$booking_data    = $line['data']['booking_data'];
		$payment_gateway = self::get_active_payment_gateway();

		try {
			// The cart's refusal (e.g. a booking paid online is paid on its
			// own) arrives as a WooCommerce error notice; it is said here,
			// on the form, and not left behind for the next page.
			$notices_before = self::cart_notices();
			// Add booking data to payment system (without creating booking yet)
			// Booking will be created when payment is processed
			$taken = $one_page
				? \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::enter_single_rental($booking_data, (float) $line['data']['amount_to_pay'])
				: null !== $payment_gateway && $payment_gateway->add_booking_to_payment($booking_data, $line['data']['amount_to_pay']);
			if ($taken) {
				return self::handed_over($booking_data);
			}
			$refusal = self::take_cart_refusal($notices_before);
			if ('' !== $refusal['message']) {
				return self::refused(array_filter(array(
					'message' => $refusal['message'],
					'link'    => $refusal['cart'] ? self::cart_link() : null,
				)));
			}
		} catch (\Exception $e) {
			// Log error but continue to fallback (or show error)
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::payment('Payment Gateway Error', array( 'error' => $e->getMessage() ));
			/* translators: %s: error message */
			return self::failed(sprintf(__('Payment gateway error: %s', 'mhm-rentiva'), self::safe_message($e)));
		}

		return self::failed(self::no_gateway_message());
	}

	private static function no_gateway_message(): string
	{
		return __('No payment gateway is available. Please contact the site administrator.', 'mhm-rentiva');
	}

	/** Is WooCommerce the gateway in use, not one a filter put in its place? */
	public static function pays_through_woocommerce(): bool
	{
		return self::get_active_payment_gateway() instanceof \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
	}

	/**
	 * What the form is told once the rental is in the cart.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	public static function handed_over(array $booking_data): array
	{
		$payment_gateway = self::get_active_payment_gateway();
		if (null === $payment_gateway) {
			return self::failed(self::no_gateway_message());
		}

		$answer = array(
			'message'          => __('Redirecting to payment page...', 'mhm-rentiva'),
			'payment_required' => true,
			'payment_url'      => $payment_gateway->get_checkout_url(),
			'redirect_url'     => $payment_gateway->get_checkout_url(),
			'payment_method'   => $payment_gateway->get_gateway_name(),
			'booking_data'     => array(
				'vehicle_id'       => $booking_data['vehicle_id'],
				'pickup_date'      => $booking_data['pickup_date'],
				'dropoff_date'     => $booking_data['dropoff_date'],
				'days'             => $booking_data['rental_days'],
				'total_price'      => $booking_data['total_price'],
				'deposit_amount'   => $booking_data['deposit_amount'],
				'remaining_amount' => $booking_data['remaining_amount'],
				'payment_type'     => $booking_data['payment_type'],
				'payment_method'   => $payment_gateway->get_gateway_name(),
				'addons'           => $booking_data['selected_addons'],
			),
		);

		return self::succeeded($answer);
	}

	/**
	 * A refusal of rental_line() as one sentence, for a page that lists no
	 * other cars: the usual one announces suggestions and ends in a colon.
	 *
	 * @param array<string, mixed> $data The refusal.
	 */
	public static function refusal_text(array $data): string
	{
		if ('unavailable_with_alternatives' === ( $data['code'] ?? '' )) {
			return __('Vehicle is not available for the selected dates. Please choose different dates.', 'mhm-rentiva');
		}

		return trim(wp_strip_all_tags( (string) ( $data['message'] ?? '' )));
	}

	/**
	 * A requested rental, checked and priced: the snapshot its cart line
	 * carries and what it charges now, or the refusal to tell the customer.
	 *
	 * The booking form and the one-page checkout (OnePageBooking) both come
	 * through here, so a rental is held to one set of rules. Nothing is
	 * written.
	 *
	 * @param VerifiedRequest $req             vehicle_id, pickup_date, dropoff_date, pickup_time, addons, payment_type.
	 * @param bool            $agreement_later The rental agreement is accepted at the checkout, not in this request.
	 * @return array{ok: bool, data: array<string, mixed>} data: `booking_data` and `amount_to_pay`, or the refusal.
	 */
	public static function rental_line(VerifiedRequest $req, bool $agreement_later = false): array
	{
		// The form asked this when it was drawn; the member may have withdrawn the consent since.
		$refusal = self::access_refusal();
		if ('' !== $refusal) {
			return self::failed($refusal);
		}

		try {
			// Input validation. Public validator: this is a nopriv handler, so
			// the id must be one an anonymous visitor could already read.
			$vehicle_id = \MHMRentiva\Admin\Core\SecurityHelper::validate_public_vehicle_id($req->int('vehicle_id'));

			// Check vehicle status
			$vehicle_status = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_status($vehicle_id);

			if ($vehicle_status !== 'active') {
				/* translators: %s: vehicle status */
				$error_msg = sprintf(esc_html__('Selected vehicle is not available (Status: %s).', 'mhm-rentiva'), $vehicle_status);
				return self::failed($error_msg);
			}

			// A transfer-only vehicle is not offered for rental, whatever id the
			// browser sends.
			if (! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service($vehicle_id, 'rental')) {
				return self::failed(\MHMRentiva\Admin\Booking\Helpers\Util::rental_service_refusal());
			}

			if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses($vehicle_id)) {
				return self::failed(\MHMRentiva\Admin\Vehicle\Samples\SampleGate::message());
			}

			$pickup_date  = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('pickup_date'));
			$dropoff_date = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('dropoff_date'));
			$pickup_time  = $req->text('pickup_time');

			// Validate pickup time (required)
			if (empty($pickup_time)) {
				return self::failed(__('Pickup time is required.', 'mhm-rentiva'));
			}

			// The form returns the vehicle at the pickup hour, and says so
			// ("Return time is automatically set to match pickup time."). That
			// rule used to live in the browser only, so a hand-made request could
			// return at 09:59 two days after a 10:00 pickup and hold the vehicle
			// for a day it did not pay for. The posted value is not read.
			$dropoff_time = self::return_time($pickup_time);

			$guests = max(1, $req->int('guests', 1));
			// The car's own pickup point; a posted pickup_location_id is not read:
			// the customer picks up where the car is.
			$pickup_location_id = self::vehicle_location_id($vehicle_id);

			// ⭐ WooCommerce Integration: Customer information is optional
			// WooCommerce checkout will collect customer information
			// We only use customer info if user is logged in (for cart data)
			$customer_first_name = '';
			$customer_last_name  = '';
			$customer_name       = '';
			$customer_email      = '';
			$customer_phone      = '';
			$user_id             = 0;

			// If user is logged in, get their information (optional, for cart data)
			if (is_user_logged_in()) {
				$current_user = wp_get_current_user();
				$user_id      = $current_user->ID;
				list( $customer_first_name, $customer_last_name ) = self::profile_name($current_user);
				$customer_email                                   = $current_user->user_email;
				$customer_phone                                   = \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $current_user->ID);
			}

			// If form fields are provided (for logged-in users or manual entry), use them
			$customer_first_name_post = $req->text('customer_first_name');
			if ($customer_first_name_post !== '') {
				$customer_first_name = $customer_first_name_post;
			}
			$customer_last_name_post = $req->text('customer_last_name');
			if ($customer_last_name_post !== '') {
				$customer_last_name = $customer_last_name_post;
			}
			$customer_email_post = $req->text('customer_email');
			if ($customer_email_post !== '') {
				$customer_email_raw = $customer_email_post;
				// Only validate if email is provided and not empty
				if (! empty($customer_email_raw) && is_email($customer_email_raw)) {
					$customer_email = sanitize_email($customer_email_raw);
				}
			}
			$customer_phone_post = $req->text('customer_phone');
			if ($customer_phone_post !== '') {
				$customer_phone = $customer_phone_post;
			}

			// Update customer name if we have first/last name
			if (! empty($customer_first_name) || ! empty($customer_last_name)) {
				$customer_name = trim($customer_first_name . ' ' . $customer_last_name);
			}
			// Same refusal the price quote makes (requested_payment_type()).
			$payment_type = self::requested_payment_type($vehicle_id, $req->text('payment_type', 'deposit'));
			if (null === $payment_type) {
				return self::failed(self::invalid_payment_type_message());
			}

			// ⭐ WooCommerce only - payment_method and payment_gateway removed
			$payment_method  = 'woocommerce';
			$payment_gateway = 'woocommerce';

			// The rental agreement, when the site requires it, is accepted here,
			// on the server: the browser's check is only a convenience.
			$acceptance = $agreement_later ? array() : self::agreement_acceptance();
			if (array() !== $acceptance) {
				if ('1' !== $req->text('terms_accepted')) {
					return self::failed(self::agreement_missing_message());
				}
				// The version the page showed must be the one recorded: a page
				// cached, or left open, while the text changed shows another.
				if (! hash_equals($acceptance['terms_version'], $req->text('terms_version'))) {
					return self::failed(self::agreement_changed_message());
				}
			}

			$selection       = self::accept_submitted_selection($req);
			$selected_addons = $selection->ids();

			$required_refusal = \MHMRentiva\Admin\Addons\AddonManager::required_addon_refusal($selected_addons);
			if (null !== $required_refusal) {
				return self::failed($required_refusal);
			}

			// Validation
			if ($vehicle_id <= 0) {
				return self::failed(__('Invalid vehicle ID.', 'mhm-rentiva'));
			}

			if (empty($pickup_date) || empty($dropoff_date)) {
				return self::failed(__('Please select dates.', 'mhm-rentiva'));
			}

			// ⭐ WooCommerce Integration: Customer information validation removed
			// WooCommerce checkout will handle customer information collection and validation
			// We only validate if WooCommerce is NOT active (fallback for non-WooCommerce installations)
			$is_admin = current_user_can('manage_options');

			// Only validate customer info if WooCommerce is NOT active (legacy support)
			if (! class_exists('WooCommerce') && ! $is_admin) {
				if (empty($customer_first_name) || empty($customer_last_name) || empty($customer_email) || empty($customer_phone)) {
					return self::failed(__('Please fill in contact information.', 'mhm-rentiva'));
				}
			}

			// If admin, use current user information
			if ($is_admin && ( empty($customer_first_name) || empty($customer_last_name) || empty($customer_email) )) {
				$current_user = wp_get_current_user();
				if ($customer_email === '') {
					$customer_email = $current_user->user_email;
				}
				if ($customer_phone === '') {
					$customer_phone = \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $current_user->ID);
				}
			}

			// Date validation
			$start_date = new \DateTime($pickup_date);
			$end_date   = new \DateTime($dropoff_date);

			// 1. Consistent Timestamp Parsing (Uses WordPress Timezone)
			$datetime_result = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
			if (is_wp_error($datetime_result)) {
				return self::failed($datetime_result->get_error_message());
			}

			$start_ts = $datetime_result['start_ts'];
			$end_ts   = $datetime_result['end_ts'];

			// 2. Initial availability check (includes alternatives suggestion logic)
			$availability_result = \MHMRentiva\Admin\Booking\Helpers\Util::check_availability_with_alternatives(
				$vehicle_id,
				$pickup_date,
				$pickup_time,
				$dropoff_date,
				$dropoff_time
			);

			if (! $availability_result['ok']) {
				return self::refused($availability_result);
			}

			// 3. Validate Duration Constraints (Min/Max Days)
			$duration_valid = \MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration($start_ts, $end_ts, $vehicle_id, array( 'path' => 'form' ));
			if (is_wp_error($duration_valid)) {
				return self::failed($duration_valid->get_error_message());
			}

			// 4. Calculate Final Day Count
			$days = \MHMRentiva\Admin\Booking\Helpers\Util::rental_days($start_ts, $end_ts);

			// Advisory availability check: a real-time, uncached database read that
			// gives the customer early feedback before the cart step. It is NOT
			// atomic and holds no lock -- there is no transaction here, so the
			// FOR UPDATE inside count_overlaps_locked() lives only for that statement.
			// The authoritative, locked check is in
			// WooCommerceBridge::create_booking_from_data(), which runs inside
			// Locker::withLock() at the moment the booking is actually written.

			// Clear cache before atomic check to ensure fresh data
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
			}

			// Use locked overlap check to prevent concurrent bookings
			$overlaps = \MHMRentiva\Admin\Booking\Helpers\Util::count_overlaps_locked($vehicle_id, $start_ts, $end_ts);
			if (null === $overlaps) {
				return self::refused(
					array(
						'message' => __('The availability of this vehicle could not be checked. Please try again in a moment.', 'mhm-rentiva'),
						'code'    => 'unknown',
					)
				);
			}
			if ($overlaps > 0) {
				return self::refused(
					array(
						'message' => __('This vehicle is already booked for the selected dates. Please choose different dates or select another vehicle.', 'mhm-rentiva'),
						'code'    => 'unavailable',
					)
				);
			}

			// ⭐ WooCommerce Integration: User account creation removed
			// WooCommerce checkout will handle user account creation
			// We only get user ID if user is already logged in
			if (is_user_logged_in()) {
				$user_id = get_current_user_id();
			} else {
				$user_id = 0; // Will be set when order is created in WooCommerce checkout
			}

			// The money of this rental, as the cart and the order will carry it
			// (payment_fields(); the cart reprices an open line through it too).
			$money = self::payment_fields($vehicle_id, $start_ts, $end_ts, $selected_addons, $selection->quantities(), $payment_type);
			if (is_wp_error($money)) {
				return self::failed($money->get_error_message());
			}

			// The payment that was priced: a deposit the pickup date no longer
			// allows was priced as a full payment.
			$payment_type  = $money['payment_type'];
			$amount_to_pay = $money['amount_to_pay'];

			// ⭐ PAYMENT GATEWAY INTEGRATION: Use interface-based payment gateway
			// This allows different payment systems (WooCommerce, custom gateways, etc.)

			// Get active payment gateway
			$payment_gateway = self::get_active_payment_gateway();

			if (! $payment_gateway || ! $payment_gateway->is_available()) {
				return self::failed(self::no_gateway_message());
			}

			// A request (pay at pickup) is sent from the checkout page. Said here,
			// before the cart holds a rental the customer has nowhere to send.
			if ($payment_gateway instanceof \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
				&& \MHMRentiva\Admin\Payment\Pickup\PayAtPickup::applies_to_vehicle($vehicle_id)
				&& ! \MHMRentiva\Admin\Payment\Pickup\PayAtPickup::checkout_page_ready()) {
				return self::failed(__('Requests cannot be sent right now because the checkout page is not ready. Please contact us.', 'mhm-rentiva'));
			}

			// Prepare booking data to store in payment system
			// ⭐ Customer information is optional - Payment gateway checkout will collect it
			$booking_data_for_payment = array(
				'vehicle_id'          => $vehicle_id,
				'pickup_date'         => $pickup_date,
				'dropoff_date'        => $dropoff_date,
				'pickup_time'         => $pickup_time,
				'dropoff_time'        => $dropoff_time,
				'guests'              => $guests,
				'customer_user_id'    => $user_id, // 0 for a guest; an account made at checkout fills it (WooCommerceBridge::with_order_contact())
				'customer_name'       => $customer_name ? $customer_name : '', // Optional - Payment gateway will collect
				'customer_first_name' => $customer_first_name ? $customer_first_name : '', // Optional - Payment gateway will collect
				'customer_last_name'  => $customer_last_name ? $customer_last_name : '', // Optional - Payment gateway will collect
				'customer_email'      => $customer_email ? $customer_email : '', // Optional - Payment gateway will collect
				'customer_phone'      => $customer_phone ? $customer_phone : '', // Optional - Payment gateway will collect
				'payment_type'        => $payment_type,
				'payment_method'      => $payment_gateway->get_gateway_name(),
				'payment_gateway'     => $payment_gateway->get_gateway_name(),
				'deposit_amount'      => $money['deposit_amount'],
				'remaining_amount'    => $money['remaining_amount'],
				'deposit_type'        => $money['deposit_type'],
				'deposit_percentage'  => $money['deposit_percentage'],
				'payment_display'     => $money['payment_display'],
				'total_price'         => $money['total_price'],
				'rental_days'         => $days,
				'selected_addons'     => $selected_addons,
				'addon_quantities'    => $selection->quantities(),
				'pickup_location_id'  => $pickup_location_id,
				'cancellation_policy' => '24_hours',
				'payment_deadline'    => self::get_payment_deadline($payment_gateway->get_gateway_name()),
			) + $acceptance;

			return self::succeeded(
				array(
					'booking_data'  => $booking_data_for_payment,
					'amount_to_pay' => $amount_to_pay,
				)
			);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			// The pricing calendar cannot be read: no price, so nothing is sold (spec §2).
			$e->report('booking_form_submit', array( 'vehicle_id' => $req->int('vehicle_id') ));
			return self::failed(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message());
		} catch (\InvalidArgumentException $e) {
			return self::failed($e->getMessage());
		} catch (\Exception $e) {
			return self::failed(self::safe_message($e));
		}
	}

	/**
	 * The payment type a rental is priced with before the deposit rules run:
	 * `full` when no deposit applies to the vehicle (its own rate, else the
	 * global rental setting, is 0 / "Full payment"), else what was asked for.
	 * Null for anything but `deposit` / `full`.
	 *
	 * Anything else used to be accepted and stored: DepositCalculator read it
	 * as a deposit while the amount charged the full total, so the booking
	 * carried a remaining balance the customer had already paid.
	 */
	private static function requested_payment_type(int $vehicle_id, string $requested): ?string
	{
		if (\MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::resolve_rate($vehicle_id) <= 0) {
			$requested = 'full';
		}

		return in_array($requested, array( 'deposit', 'full' ), true) ? $requested : null;
	}

	/**
	 * Why a rental got no price: its price is on request, else the plain refusal.
	 */
	private static function price_refusal(int $vehicle_id): string
	{
		return \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::is_price_on_request($vehicle_id)
			? \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::price_on_request_message()
			: __('Price could not be calculated.', 'mhm-rentiva');
	}

	private static function invalid_payment_type_message(): string
	{
		return __('Invalid payment type.', 'mhm-rentiva');
	}

	/**
	 * The money of a rental as the booking form submits it to the cart: the
	 * eight fields the cart line and the order carry, always together.
	 *
	 * The effective payment type is part of the answer: when the deposit is
	 * no longer allowed (no deposit rate, no day left to pay an online
	 * remainder) the rental is priced as a full payment, and an old type
	 * never meets a new amount. The submission and the cart's repricing of an
	 * open line (WooCommerceBridge) both read it, so there is one copy.
	 *
	 * @param int                    $vehicle_id             Vehicle.
	 * @param int                    $start_ts               Pickup instant.
	 * @param int                    $end_ts                 Return instant.
	 * @param array<int, int>        $addon_ids              Selected add-ons.
	 * @param array<int|string, int> $quantities             Add-on id => quantity.
	 * @param string                 $requested_payment_type `deposit` or `full`.
	 * @return array{payment_type: string, total_price: float, deposit_amount: float, remaining_amount: float, deposit_type: string, deposit_percentage: float, payment_display: string, amount_to_pay: float}|\WP_Error
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the pricing calendar cannot be read.
	 */
	public static function payment_fields(int $vehicle_id, int $start_ts, int $end_ts, array $addon_ids, array $quantities, string $requested_payment_type)
	{
		$payment_type = self::requested_payment_type($vehicle_id, $requested_payment_type);
		if (null === $payment_type) {
			return new \WP_Error('mhmrentiva_invalid_payment_type', self::invalid_payment_type_message());
		}

		$days           = \MHMRentiva\Admin\Booking\Helpers\Util::rental_days($start_ts, $end_ts);
		$deposit_result = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_booking_deposit(
			$vehicle_id,
			$days,
			$payment_type,
			$addon_ids,
			$start_ts, // ⭐ Pass start timestamp for weekend multiplier
			$quantities
		);

		if (empty($deposit_result['success'])) {
			return new \WP_Error('mhmrentiva_price_not_calculated', self::price_refusal($vehicle_id));
		}

		$payment_type = (string) $deposit_result['payment_type'];
		$total        = (float) $deposit_result['total_amount'];
		$deposit      = (float) $deposit_result['deposit_amount'];

		return array(
			'payment_type'       => $payment_type,
			'total_price'        => $total,
			'deposit_amount'     => $deposit,
			'remaining_amount'   => (float) $deposit_result['remaining_amount'],
			'deposit_type'       => (string) $deposit_result['deposit_type'],
			'deposit_percentage' => (float) ( $deposit_result['deposit_percentage'] ?? 0 ),
			'payment_display'    => (string) $deposit_result['payment_display'],
			'amount_to_pay'      => 'deposit' === $payment_type ? $deposit : $total,
		);
	}

	/**
	 * AJAX price calculation handler
	 *
	 * @return void
	 */
	public static function ajax_calculate_price(): void
	{
		// Security checks
		if (! check_ajax_referer('mhmrentiva_booking_form_nonce', 'nonce', false)) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ));
			return;
		}

		$req = VerifiedRequest::from($_POST);

		// Rate limiting check. Unauthenticated, high-frequency endpoint --
		// the frontend debounces every date/time/addon change into a
		// call (150ms for a date/time/vehicle change, autoCheckAvailability();
		// 100ms for an add-on, autoCalculatePrice(); see booking-form.js),
		// so a single honest visitor comparing a few date ranges and
		// toggling several add-ons can legitimately fire ~15-20 requests
		// within a minute. 30/60s covers that with headroom while
		// cutting the previous 100/60s scripted-abuse allowance by 70%.
		\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit_or_die(
			'price_calculation',
			30, // 30 requests
			60, // 1 minute
			__('Too many price calculation requests. Please wait.', 'mhm-rentiva')
		);

		self::answer(self::resolve_price_breakdown($req));
	}

	/**
	 * Price breakdown for the requested window, as an answer the caller writes.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private static function resolve_price_breakdown(VerifiedRequest $req): array
	{
		try {
			// Input validation. Public validator: this is a nopriv handler, so
			// the id must be one an anonymous visitor could already read --
			// otherwise the price breakdown below prices unpublished stock.
			$vehicle_id   = \MHMRentiva\Admin\Core\SecurityHelper::validate_public_vehicle_id($req->int('vehicle_id'));
			$pickup_date  = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('pickup_date'));
			$dropoff_date = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('dropoff_date'));

			// Quoting a rental price for a transfer-only vehicle would promise a
			// booking the submit path refuses.
			if (! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service($vehicle_id, 'rental')) {
				return self::failed(\MHMRentiva\Admin\Booking\Helpers\Util::rental_service_refusal());
			}

			if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses($vehicle_id)) {
				return self::failed(\MHMRentiva\Admin\Vehicle\Samples\SampleGate::message());
			}

			// Same acceptance the submit path uses, and for the same reason: this
			// endpoint is nopriv, so the ids arrive from whoever chose to send
			// them. It was the busiest member of the class and the one the sweep
			// missed -- the submit path refused a disabled service while this one
			// still priced it, so the customer was quoted a total the booking
			// would never carry.
			// The script's empty placeholder ([0]) is not sellable, so it never
			// reaches the selection.
			$selection = self::accept_submitted_selection($req);
			$addons    = $selection->ids();

			// A quote without a required service would show a total the submit
			// path then refuses.
			$required_refusal = \MHMRentiva\Admin\Addons\AddonManager::required_addon_refusal($addons);
			if (null !== $required_refusal) {
				return self::failed($required_refusal);
			}

			// ❌ Removed redundant manual data validation (already handled by SecurityHelper above)

			// 1. Refine times
			$pickup_time  = $req->text('pickup_time', '10:00');
			$dropoff_time = self::return_time($pickup_time);

			// 2. Consistent Timestamp Parsing (Uses WordPress Timezone)
			$datetime_result = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
			if (is_wp_error($datetime_result)) {
				return self::failed($datetime_result->get_error_message());
			}

			$start_ts = $datetime_result['start_ts'];
			$end_ts   = $datetime_result['end_ts'];

			// A price for a pickup nobody can book is a price for a booking the
			// submit refuses (check_availability_with_alternatives()).
			$pickup_refusal = \MHMRentiva\Admin\Booking\Helpers\Util::pickup_refusal( (int) $start_ts);
			if (null !== $pickup_refusal) {
				return self::refused($pickup_refusal);
			}

			// 3. Validate Duration (Min/Max Days)
			$duration_valid = \MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration($start_ts, $end_ts, $vehicle_id, array( 'path' => 'form' ));
			if (is_wp_error($duration_valid)) {
				return self::failed($duration_valid->get_error_message());
			}

			// 4. Calculate Final Day Count
			$days = \MHMRentiva\Admin\Booking\Helpers\Util::rental_days($start_ts, $end_ts);

			// Payment type (deposit or full)
			$payment_type = $req->text('payment_type', 'deposit');

			// Same order as the submit path: no deposit applies -> full, then refuse
			// anything else.
			if (\MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::resolve_rate($vehicle_id) <= 0) {
				$payment_type = 'full';
			}
			if (! in_array($payment_type, array( 'deposit', 'full' ), true)) {
				throw new \InvalidArgumentException(__('Invalid payment type.', 'mhm-rentiva'));
			}

			// The same calculation the submit path charges: RentalPricing via
			// DepositCalculator. Tax is not computed here -- WooCommerce adds it
			// at checkout and the amounts below are shown through its display.
			$deposit_result = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::calculate_booking_deposit($vehicle_id, $days, $payment_type, $addons, $start_ts, $selection->quantities());
			if (empty($deposit_result['success'])) {
				return self::failed(self::price_refusal($vehicle_id));
			}

			$quote = \MHMRentiva\Admin\Booking\Pricing\RentalPricing::quote_for_days($vehicle_id, $days, $start_ts);

			$vehicle_price = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_price_per_day($vehicle_id);
			$vehicle_total = (float) $deposit_result['vehicle_total'];
			$addon_total   = (float) $deposit_result['addon_total'];
			$total_price   = (float) $deposit_result['total_amount'];

			$display_total = \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart($total_price);

			// Currency
			$currency          = \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_currency', 'USD');
			$currency_symbol   = CurrencyHelper::get_currency_symbol();
			$currency_position = CurrencyHelper::get_currency_position();

			// Check whether pickup falls on an ISO-8601 weekend day (site timezone).
			$day_of_week = \MHMRentiva\Admin\Booking\Helpers\SiteTime::weekday($start_ts);

			$response_data = array(
				'vehicle_price'         => $vehicle_price,
				'vehicle_total'         => $vehicle_total,
				'addon_total'           => $addon_total,
				'total_price'           => $total_price,
				'days'                  => $days,
				'currency'              => $currency,
				'currency_symbol'       => $currency_symbol,
				'currency_position'     => $currency_position,
				'deposit_amount'        => $deposit_result['deposit_amount'],
				'remaining_amount'      => $deposit_result['remaining_amount'],
				// The payment this quote is for: 'full' when the vehicle takes no
				// deposit, so the form does not label the whole total a deposit.
				'payment_type'          => $deposit_result['payment_type'],
				'base_price_multiplier' => $quote->base_multiplier,
				'weekend_multiplier'    => $quote->weekend_multiplier,
				'weekend_extra'         => $quote->weekend_surcharge,
				// What the visitor sees, through WooCommerce's own tax display
				// (the cart setting the checkout uses).
				'display_total'         => $display_total,
				'display_deposit'       => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( (float) $deposit_result['deposit_amount'] ),
				'display_remaining'     => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( (float) $deposit_result['remaining_amount'] ),
				'price_suffix'          => $display_total['suffix'],
				// The breakdown rows in the same convention as the total, so they
				// add up to it on a store that enters prices without tax.
				'display_lines'         => array(
					'vehicle_price' => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( $vehicle_price ),
					'vehicle_total' => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( $vehicle_total ),
					'addon_total'   => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( $addon_total ),
					'weekend_extra' => \MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart( $quote->weekend_surcharge ),
				),
				'is_weekend'            => $day_of_week >= 6,
				// The summary's breakdown, rendered by the shared partial from the
				// same quote. The fields above stay for older scripts.
				'breakdown_html'        => self::breakdown_html($req, $vehicle_id, $days, $start_ts, $selection, $deposit_result),
			);

			// Display only: the summary's window line and its "Change" link for
			// the window this quote is for, built as the template builds them.
			$location                       = LocationContext::for_vehicle($vehicle_id);
			$window                         = self::quote_window($req, null !== $location ? (int) $location->id : 0, $pickup_date, $dropoff_date);
			$response_data['window_text']   = self::window_text($window);
			$response_data['change_url']    = \MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks::details_url($vehicle_id, $window);
			$response_data['location_name'] = null !== $location ? (string) $location->name : '';

			return self::succeeded($response_data);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			// The pricing calendar cannot be read: no price, so nothing is sold (spec §2).
			$e->report('booking_form_quote', array( 'vehicle_id' => $req->int('vehicle_id') ));
			return self::failed(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message());
		} catch (\InvalidArgumentException $e) {
			return self::failed($e->getMessage());
		} catch (\Exception $e) {
			return self::failed(self::safe_message($e));
		}
	}

	/**
	 * A quote request's window in the logical keys summary_view() uses: ISO
	 * dates, the posted pickup time ('' when none was chosen) with the return
	 * time the server applies, and the car's own pickup point.
	 *
	 * @param int $location The car's own pickup point id (LocationContext::for_vehicle()), 0 without one.
	 * @return array<string, string>
	 */
	private static function quote_window(VerifiedRequest $req, int $location, string $pickup_date, string $dropoff_date): array
	{
		$time = $req->text('pickup_time', '');
		$time = 1 === preg_match('/^\d{2}:\d{2}$/', $time) ? $time : '';

		return array(
			'pickup_location' => $location > 0 ? (string) $location : '',
			'pickup_date'     => $pickup_date,
			'pickup_time'     => $time,
			'return_date'     => $dropoff_date,
			'return_time'     => '' !== $time ? self::return_time($time) : '',
		);
	}

	/**
	 * The car's own pickup point id (LocationContext::for_vehicle: vehicle ->
	 * vendor -> site default, a rental location only; the one location on a
	 * single-location site), else 0 -- also on a site without rental
	 * locations (Lite alone). The request never names it.
	 */
	private static function vehicle_location_id(int $vehicle_id): int
	{
		$location = LocationContext::for_vehicle($vehicle_id);

		return null !== $location ? (int) $location->id : 0;
	}

	/**
	 * A vehicle's feature labels (VehicleFeatureHelper via VehiclesList), as the
	 * vehicle select's data-features carries them.
	 *
	 * @return list<string>
	 */
	private static function feature_labels(int $vehicle_id): array
	{
		$raw = \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList::get_limited_features($vehicle_id, 0);
		return array_values(array_map(fn($f) => (string) ( $f['text'] ?? '' ), $raw));
	}

	/**
	 * The quote's breakdown as the summary shows it (partials/rvs/breakdown.php).
	 *
	 * The deposit and due-at-pickup rows never appear on a form with
	 * enable_deposit="0". That flag is display only: the charge and the
	 * answer's deposit fields do not read it.
	 *
	 * @param array<string, mixed> $deposit_result DepositCalculator::calculate_booking_deposit().
	 */
	private static function breakdown_html(VerifiedRequest $req, int $vehicle_id, int $days, int $start_ts, \MHMRentiva\Admin\Addons\AddonSelection $selection, array $deposit_result): string
	{
		$deposit = '0' !== $req->text('enable_deposit', '1') && 'deposit' === ( $deposit_result['payment_type'] ?? '' )
			? (float) $deposit_result['deposit_amount']
			: 0.0;

		return (string) Templates::render(
			'partials/rvs/breakdown',
			array(
				'breakdown'   => self::quote_breakdown($vehicle_id, $days, $start_ts, $selection, $deposit),
				'collapsible' => false,
			),
			true
		);
	}

	/**
	 * Rows from RentalPricing with one line per add-on ("Child seat × 2",
	 * AddonManager::line_label()). The deposit and due-at-pickup rows appear only
	 * when the deposit splits the total: a rate strictly between 0 and 100 on a
	 * deposit quote.
	 *
	 * @param float $deposit The deposit charged now, 0 for a full payment.
	 * @return array<string, mixed> RvsBreakdown::from_quote().
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the pricing calendar cannot be read.
	 */
	private static function quote_breakdown(int $vehicle_id, int $days, int $start_ts, \MHMRentiva\Admin\Addons\AddonSelection $selection, float $deposit): array
	{
		$ids   = $selection->ids();
		$quote = \MHMRentiva\Admin\Booking\Pricing\RentalPricing::quote_for_days($vehicle_id, $days, $start_ts, $ids, $selection->quantities());

		$addon_lines = array();
		$details     = \MHMRentiva\Admin\Addons\AddonManager::build_addon_details(
			$ids,
			array(
				'rental_days'      => $days,
				'addon_quantities' => $selection->quantities(),
			)
		);
		foreach ($details as $row) {
			$addon_lines[] = array(
				'label'  => \MHMRentiva\Admin\Addons\AddonManager::line_label($row),
				'amount' => (float) $row['line_total'],
			);
		}

		$rate         = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::resolve_rate($vehicle_id);
		$show_deposit = $deposit > 0 && $rate > 0 && $rate < 100;

		return \MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown::from_quote(
			$quote,
			$show_deposit ? $deposit : 0.0,
			$addon_lines,
			$show_deposit ? $rate : 0.0,
			\MHMRentiva\Admin\Payment\Remaining\RemainingCopy::deadline_before_booking($vehicle_id, $start_ts)
		);
	}

	/**
	 * The dates and extras of a rental in the cart, for the one-page checkout's
	 * fields: what this form shows, filled in from the line.
	 *
	 * @param array<string, mixed>                   $data      The line's snapshot.
	 * @param \MHMRentiva\Admin\Addons\AddonSelection $selection Its services.
	 * @return array{pickup_date: string, return_date: string, time_options: list<array{value: string, label: string}>, options: list<array<string, mixed>>}
	 */
	public static function line_fields(array $data, \MHMRentiva\Admin\Addons\AddonSelection $selection): array
	{
		$time  = (string) ( $data['pickup_time'] ?? '' );
		$times = self::get_time_options();
		if ('' !== $time && ! in_array($time, array_column($times, 'value'), true)) {
			array_unshift(
				$times,
				array(
					'value' => $time,
					'label' => $time,
				)
			);
		}

		$options = array();
		foreach (self::addon_options(self::get_available_addons(), true) as $option) {
			$options[] = $option + array( 'quantity' => max($option['min'], min($option['max'], $selection->quantity($option['id']))) );
		}

		return array(
			'pickup_date'  => self::site_date( (string) ( $data['pickup_date'] ?? '' )),
			'return_date'  => self::site_date( (string) ( $data['dropoff_date'] ?? '' )),
			'time_options' => $times,
			'options'      => $options,
		);
	}

	/**
	 * The same rental as this form's summary card shows it, with its breakdown.
	 *
	 * The rows come from a live quote. When that quote is not the line's own
	 * total, to the cent, they come from the snapshot instead: the card never
	 * names a total the cart does not hold.
	 *
	 * @param array<string, mixed>                   $data      The line's snapshot.
	 * @param \MHMRentiva\Admin\Addons\AddonSelection $selection Its services.
	 * @return array{card: array<string, mixed>, breakdown: array<string, mixed>}
	 */
	public static function line_summary(array $data, \MHMRentiva\Admin\Addons\AddonSelection $selection): array
	{
		$vehicle_id = (int) ( $data['vehicle_id'] ?? 0 );
		$location   = LocationContext::for_vehicle($vehicle_id);
		$card       = self::summary_view(
			self::prepare_selected_vehicle($vehicle_id),
			true,
			array(
				'pickup_location' => null !== $location ? (string) $location->id : '',
				'pickup_date'     => (string) ( $data['pickup_date'] ?? '' ),
				'pickup_time'     => (string) ( $data['pickup_time'] ?? '' ),
				'return_date'     => (string) ( $data['dropoff_date'] ?? '' ),
				'return_time'     => (string) ( $data['dropoff_time'] ?? '' ),
			),
			null !== $location ? (string) $location->name : ''
		);
		// The dates are beside the card, on the same page.
		$card['change_url'] = '';

		$breakdown = null;
		$window    = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes( (string) ( $data['pickup_date'] ?? '' ), (string) ( $data['pickup_time'] ?? '' ), (string) ( $data['dropoff_date'] ?? '' ), (string) ( $data['dropoff_time'] ?? '' ));
		if (! is_wp_error($window)) {
			try {
				$breakdown = self::quote_breakdown(
					$vehicle_id,
					\MHMRentiva\Admin\Booking\Helpers\Util::rental_days( (int) $window['start_ts'], (int) $window['end_ts']),
					(int) $window['start_ts'],
					$selection,
					'full' === ( $data['payment_type'] ?? '' ) ? 0.0 : (float) ( $data['deposit_amount'] ?? 0 )
				);
			} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
				$e->report('one_page_summary', array( 'vehicle_id' => $vehicle_id ));
			}
		}
		$total = (float) ( $data['total_price'] ?? 0 );
		if (null === $breakdown || \MHMRentiva\Admin\Payment\Core\Money::toMinor( (float) $breakdown['total']['amount']) !== \MHMRentiva\Admin\Payment\Core\Money::toMinor($total)) {
			$breakdown = \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::cart_summary_vars($data)['summary']['breakdown'];
		}

		return array(
			'card'      => $card,
			'breakdown' => $breakdown,
		);
	}

	/** The script and styles of this form, on a page that draws its fields itself (OnePageCheckout). Its script handle. */
	public static function enqueue_for_checkout(): string
	{
		self::enqueue_assets();

		return self::get_asset_handle();
	}

	/** An ISO date as this form's fields show it: the site's format and language; '' for none. */
	private static function site_date(string $iso): string
	{
		return '' === $iso ? '' : (string) wp_date( (string) get_option('date_format', 'd/m/Y'), (int) strtotime($iso . ' 00:00:00 UTC'), new \DateTimeZone('UTC'));
	}


	/**
	 * Get active payment gateway
	 *
	 * Uses filter hook to allow external plugins to register custom payment gateways
	 *
	 * @return PaymentGatewayInterface|null Active payment gateway instance
	 */
	private static function get_active_payment_gateway(): ?\MHMRentiva\Admin\Payment\Core\PaymentGatewayInterface
	{
		/**
		 * Filter: Allow external plugins to register custom payment gateways
		 *
		 * @param PaymentGatewayInterface|null $gateway Payment gateway instance
		 * @return PaymentGatewayInterface|null Modified payment gateway instance
		 *
		 * @example
		 * add_filter('mhmrentiva_payment_gateway', function($gateway) {
		 *     if (class_exists('MyCustomPaymentGateway')) {
		 *         return new MyCustomPaymentGateway();
		 *     }
		 *     return $gateway;
		 * });
		 */
		$gateway = apply_filters('mhmrentiva_payment_gateway', null);

		if ($gateway instanceof \MHMRentiva\Admin\Payment\Core\PaymentGatewayInterface) {
			return $gateway;
		}

		// Default: Try WooCommerce if available
		if (class_exists('\MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge')) {
			return new \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge();
		}

		return null;
	}





	/**
	 * Get payment deadline based on payment method and settings
	 *
	 * @param string $payment_method Payment method (woocommerce only)
	 * @return string Payment deadline in 'Y-m-d H:i:s' format
	 */
	private static function get_payment_deadline(string $payment_method): string
	{
		// GMT, the one shape every reader of the meta assumes.
		return \MHMRentiva\Admin\Payment\Core\PaymentDeadline::for_method(time(), $payment_method);
	}

	/**
	 * Availability Check AJAX Handler
	 *
	 * @return void
	 */
	public static function ajax_check_availability(): void
	{
		// Security checks
		if (! check_ajax_referer('mhmrentiva_booking_form_nonce', 'nonce', false)) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ));
			return;
		}

		$req = VerifiedRequest::from($_POST);

		// Rate limiting check. Unauthenticated endpoint; fires less often
		// than price_calculation -- only once a vehicle, both dates AND
		// both times are set (150ms debounce, see booking-form.js
		// autoCheckAvailability()). A visitor comparing a handful of
		// date/vehicle combinations legitimately needs single digits of
		// calls per session. 20/300s keeps generous headroom over that
		// while cutting the previous 100/300s scripted-abuse allowance
		// by 80%.
		\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit_or_die(
			'availability_check',
			20, // 20 requests
			300, // 5 minutes
			__('Too many availability checks. Please wait.', 'mhm-rentiva')
		);

		self::answer(self::resolve_availability($req));
	}

	/**
	 * Availability for the requested window, as an answer the caller writes.
	 *
	 * @return array{ok: bool, data: array<string, mixed>}
	 */
	private static function resolve_availability(VerifiedRequest $req): array
	{
		try {
			// Input validation. Public validator: this is a nopriv handler, so
			// the id must be one an anonymous visitor could already read.
			$vehicle_id  = \MHMRentiva\Admin\Core\SecurityHelper::validate_public_vehicle_id($req->int('vehicle_id'));
			$pickup_date = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('pickup_date'));
			$pickup_time = $req->text('pickup_time');
			// Check field names from JavaScript (dropoff_date or return_date)
			$dropoff_date = \MHMRentiva\Admin\Core\SecurityHelper::validate_date($req->text('dropoff_date', $req->text('return_date')));
			$dropoff_time = self::return_time($pickup_time);

			// Defence in depth rather than a live branch: both validators above
			// throw on anything falsy, so this cannot currently fire. It stays
			// because the guarantee belongs to them, not to this endpoint -- but
			// it now RETURNS. It used to fall through, and only wp_die() inside
			// wp_send_json_error() stopped the request continuing past a refusal.
			if (! $vehicle_id || ! $pickup_date || ! $dropoff_date) {
				return self::failed(__('Invalid data.', 'mhm-rentiva'));
			}

			// ⭐ 1. Parse timestamps for duration validation
			$datetime_result = \MHMRentiva\Admin\Booking\Helpers\Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);
			if (is_wp_error($datetime_result)) {
				// With its code: the form locks "Book" on it (booking-form.js) --
				// the dates themselves are wrong, no checkout can fix them.
				return self::refused(
					array(
						'code'    => 'invalid_dates',
						'message' => $datetime_result->get_error_message(),
					)
				);
			}

			// ⭐ 2. Validate Duration Constraints (Min/Max Days)
			$duration_valid = \MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration($datetime_result['start_ts'], $datetime_result['end_ts'], $vehicle_id, array( 'path' => 'form' ));
			if (is_wp_error($duration_valid)) {
				return self::failed($duration_valid->get_error_message());
			}

			// ⭐ Clear cache before checking to ensure fresh data
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
			}

			// ⭐ ADVANCED AVAILABILITY CHECK - With alternative suggestions
			$result = \MHMRentiva\Admin\Booking\Helpers\Util::check_availability_with_alternatives(
				$vehicle_id,
				$pickup_date,
				$pickup_time,
				$dropoff_date,
				$dropoff_time
			);

			// Each suggestion carries its vehicle page with this window: picking one
			// moves the summary's "Change" link there (booking-form.js).
			if (! empty($result['alternatives']) && is_array($result['alternatives'])) {
				$window = array(
					'pickup_date' => $pickup_date,
					'pickup_time' => $pickup_time,
					'return_date' => $dropoff_date,
					'return_time' => $dropoff_time,
				);
				// The page link and the rvs card's own specs line, as the vehicle page's
				// suggestions carry them too.
				$result['alternatives'] = \MHMRentiva\Admin\Frontend\Shortcodes\Card\AlternativeVehicles::enrich($result['alternatives'], $window);
			}

			return $result['ok'] ? self::succeeded($result) : self::refused($result);
		} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
			// The pricing calendar cannot be read: no price, so nothing is sold (spec §2).
			$e->report('booking_form_availability', array( 'vehicle_id' => $req->int('vehicle_id') ));
			return self::failed(\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message());
		} catch (\InvalidArgumentException $e) {
			return self::failed($e->getMessage());
		} catch (\Exception $e) {
			return self::failed(self::safe_message($e));
		}
	}

	/**
	 * Gets locale for JavaScript
	 *
	 * @deprecated Use LanguageHelper::get_current_js_locale() instead
	 */
	private static function get_js_locale(): string
	{
		return \MHMRentiva\Admin\Core\LanguageHelper::get_current_js_locale();
	}

	/**
	 * JQuery UI DatePicker options for global localization
	 */
	private static function get_datepicker_options(): array
	{
		// Get WordPress date format and map it to jQuery UI Datepicker format
		$js_format = \MHMRentiva\Admin\Core\Assets\DatepickerAssets::js_date_format( (string) get_option('date_format', 'Y-m-d'));

		// Apply booking constraints from Vehicle Management Settings
		$allow_same_day = '1' === \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_allow_same_day', '1');
		$advance_days   = (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_vehicle_advance_booking_days', 365);

		// `minDate` uses jQuery UI Datepicker offsets: `0` for today, `1` for tomorrow.
		$min_date = $allow_same_day ? 0 : 1;
		$max_date = max(1, $advance_days);

		return array(
			'dateFormat'         => $js_format,
			'minDate'            => $min_date, // Today or Tomorrow
			'maxDate'            => $max_date, // Advance booking window
			'showButtonPanel'    => true,
			'closeText'          => __('Close', 'mhm-rentiva'),
			'currentText'        => __('Today', 'mhm-rentiva'),
			'clearText'          => __('Clear', 'mhm-rentiva'),
			'monthNames'         => array(
				__('January', 'mhm-rentiva'),
				__('February', 'mhm-rentiva'),
				__('March', 'mhm-rentiva'),
				__('April', 'mhm-rentiva'),
				__('May', 'mhm-rentiva'),
				__('June', 'mhm-rentiva'),
				__('July', 'mhm-rentiva'),
				__('August', 'mhm-rentiva'),
				__('September', 'mhm-rentiva'),
				__('October', 'mhm-rentiva'),
				__('November', 'mhm-rentiva'),
				__('December', 'mhm-rentiva'),
			),
			'monthNamesShort'    => array(
				__('Jan', 'mhm-rentiva'),
				__('Feb', 'mhm-rentiva'),
				__('Mar', 'mhm-rentiva'),
				__('Apr', 'mhm-rentiva'),
				__('May', 'mhm-rentiva'),
				__('Jun', 'mhm-rentiva'),
				__('Jul', 'mhm-rentiva'),
				__('Aug', 'mhm-rentiva'),
				__('Sep', 'mhm-rentiva'),
				__('Oct', 'mhm-rentiva'),
				__('Nov', 'mhm-rentiva'),
				__('Dec', 'mhm-rentiva'),
			),
			'dayNames'           => array(
				__('Sunday', 'mhm-rentiva'),
				__('Monday', 'mhm-rentiva'),
				__('Tuesday', 'mhm-rentiva'),
				__('Wednesday', 'mhm-rentiva'),
				__('Thursday', 'mhm-rentiva'),
				__('Friday', 'mhm-rentiva'),
				__('Saturday', 'mhm-rentiva'),
			),
			'dayNamesShort'      => array(
				__('Sun', 'mhm-rentiva'),
				__('Mon', 'mhm-rentiva'),
				__('Tue', 'mhm-rentiva'),
				__('Wed', 'mhm-rentiva'),
				__('Thu', 'mhm-rentiva'),
				__('Fri', 'mhm-rentiva'),
				__('Sat', 'mhm-rentiva'),
			),
			'dayNamesMin'        => array(
				__('Su', 'mhm-rentiva'),
				__('Mo', 'mhm-rentiva'),
				__('Tu', 'mhm-rentiva'),
				__('We', 'mhm-rentiva'),
				__('Th', 'mhm-rentiva'),
				__('Fr', 'mhm-rentiva'),
				__('Sa', 'mhm-rentiva'),
			),
			'weekHeader'         => __('Wk', 'mhm-rentiva'),
			'firstDay'           => 1, // Monday
			'isRTL'              => is_rtl(),
			'showMonthAfterYear' => false,
			'yearSuffix'         => '',
			'showOtherMonths'    => true,
			'selectOtherMonths'  => true,
		);
	}

	/**
	 * Format currency price with symbol and position
	 */
	public static function format_currency_price(float $price): string
	{
		return CurrencyHelper::format_price($price, 0);
	}
}
