<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

if (! defined('ABSPATH')) {
	exit;
}


use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Core\MetaBoxes\AbstractMetaBox;
use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Rules\RuleOverride;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;



/**
 * Manual Booking Meta Box
 *
 * Admin can add booking manually
 */
final class ManualBookingMetaBox extends AbstractMetaBox {




	/**
	 * Safe sanitize text field that handles null values
	 * Includes wp_unslash for WPCS compliance with superglobal sanitization
	 */
	public static function sanitize_text_field_safe($value)
	{
		if ($value === null || $value === '') {
			return '';
		}
		return sanitize_text_field(wp_unslash( (string) $value));
	}

	protected static function get_post_type(): string
	{
		return 'mhmrentiva_booking';
	}

	protected static function get_meta_box_id(): string
	{
		return 'mhmrentiva_manual_booking';
	}

	protected static function get_title(): string
	{
		return __('Create Manual Booking', 'mhm-rentiva');
	}

	protected static function get_context(): string
	{
		return 'normal';
	}

	protected static function get_priority(): string
	{
		return 'high';
	}

	protected static function get_fields(): array
	{
		return array(
			'mhmrentiva_manual_booking_fields' => array(
				'title'    => __('Create Manual Booking', 'mhm-rentiva'),
				'context'  => 'normal',
				'priority' => 'high',
				'template' => 'render',
			),
		);
	}

	public static function register(): void
	{
		// Show meta box only when creating new booking
		add_action('add_meta_boxes', array( self::class, 'add_meta_boxes' ));

		// Hide WordPress default post fields
		add_action('add_meta_boxes', array( self::class, 'remove_default_meta_boxes' ), 999);

		// Scripts and styles
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_scripts' ));
		add_action('edit_form_top', array( self::class, 'render_header_strip' ));
		add_filter('get_user_option_screen_layout_mhmrentiva_booking', array( self::class, 'single_column_layout' ));
		add_filter('screen_layout_columns', array( self::class, 'limit_screen_columns' ), 10, 2);

		// AJAX handlers
		add_action('wp_ajax_mhmrentiva_calculate_manual_booking', array( self::class, 'ajax_calculate_price' ));
		add_action('wp_ajax_mhmrentiva_create_manual_booking', array( self::class, 'ajax_create_booking' ));
	}

	/**
	 * Remove WordPress default meta boxes
	 */
	public static function remove_default_meta_boxes(): void
	{
		global $post, $pagenow;

		// Only on new vehicle_booking page
		if ($pagenow !== 'post-new.php' || ! $post || $post->post_type !== 'mhmrentiva_booking' || $post->post_status !== 'auto-draft') {
			return;
		}

		// Remove default meta boxes
		remove_meta_box('submitdiv', 'mhmrentiva_booking', 'side');
		remove_meta_box('slugdiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('authordiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('postcustom', 'mhmrentiva_booking', 'normal');
		remove_meta_box('postexcerpt', 'mhmrentiva_booking', 'normal');
		remove_meta_box('trackbacksdiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('commentstatusdiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('commentsdiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('revisionsdiv', 'mhmrentiva_booking', 'normal');
		remove_meta_box('pageparentdiv', 'mhmrentiva_booking', 'side');
		remove_meta_box('postimagediv', 'mhmrentiva_booking', 'side');
		// Refund and customer account need an existing booking; on this
		// single-column screen they would also stack above the form.
		remove_meta_box('mhmrentiva_booking_refund', 'mhmrentiva_booking', 'side');
		remove_meta_box('mhmrentiva_booking_customer_account', 'mhmrentiva_booking', 'side');

		// Hide title field
		add_filter(
			'enter_title_here',
			function ($title) {
				return '';
			}
		);
	}

	/**
	 * Add meta box - only when creating new booking
	 */
	public static function add_meta_boxes(): void
	{
		global $post, $pagenow;

		// Only on new booking creation page
		if ($pagenow !== 'post-new.php') {
			return;
		}

		// Post type check
		if (! $post || $post->post_type !== 'mhmrentiva_booking') {
			return;
		}

		// Show only when creating new booking (in auto-draft status)
		if ($post->post_status !== 'auto-draft') {
			return;
		}

		add_meta_box(
			self::get_meta_box_id(),
			self::get_title(),
			array( self::class, 'render' ),
			self::get_post_type(),
			self::get_context(),
			self::get_priority()
		);
	}

	public static function enqueue_scripts(string $hook): void
	{
		global $post_type;

		// Load only on new booking creation page
		if ($hook === 'post-new.php' && $post_type === 'mhmrentiva_booking') {
			// The stylesheet reads ui-core tokens, declared on .mhmui-admin by the kit.
			AssetManager::enqueue_kit('admin');
			add_filter('admin_body_class', array( self::class, 'add_body_class' ));

			// Literal dependency: the style-token gate reads registrations literally.
			wp_enqueue_style(
				'mhm-rentiva-manual-booking-meta',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/manual-booking-meta.css',
				array( 'mhmuicore-admin' ),
				MHMRENTIVA_VERSION
			);

			wp_enqueue_script(
				'mhm-rentiva-manual-booking-meta',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/manual-booking-meta.js',
				array( 'jquery' ),
				MHMRENTIVA_VERSION,
				true
			);

			// Localize for AJAX
			$currency_parts = \MHMRentiva\Admin\Core\CurrencyHelper::get_js_currency_payload();

			wp_localize_script(
				'mhm-rentiva-manual-booking-meta',
				'mhmManualBooking',
				array(
					'ajaxUrl'        => admin_url('admin-ajax.php'),
					'nonce'          => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
					// Canonical currency parts: this script formats prices itself, so
					// it needs the placement and separators, not just the symbol. It
					// used to receive the symbol alone and pin it to the right.
					'currency'       => $currency_parts['symbol'],
					'currencyFormat' => array(
						'position'          => $currency_parts['position'],
						'decimals'          => $currency_parts['decimals'],
						'decimalSeparator'  => $currency_parts['decimalSeparator'],
						'thousandSeparator' => $currency_parts['thousandSeparator'],
					),
					'locale'         => str_replace( '_', '-', get_locale() ),
					// Site-local current date (Y-m-d): the form's default pickup/return start here.
					'siteToday'      => \MHMRentiva\Admin\Booking\Helpers\SiteTime::today(),
					'text'           => array(
						'calculating'        => __('Calculating...', 'mhm-rentiva'),
						'error'              => __('An error occurred', 'mhm-rentiva'),
						'success'            => __('Booking created', 'mhm-rentiva'),
						'calculatePrice'     => __('Calculate Price', 'mhm-rentiva'),
						'creating'           => __('Creating...', 'mhm-rentiva'),
						'createBooking'      => __('Create Booking', 'mhm-rentiva'),
						'dailyPrice'         => __('Daily Price', 'mhm-rentiva'),
						// The signed difference the weekday multipliers make
						// (K3: any weekday, not only the weekend). Same msgid as
						// the customer breakdown row (RvsBreakdown).
						'dayDifference'      => __('Day difference', 'mhm-rentiva'),
						'dropoffAfterPickup' => __('Drop-off date must be after pick-up date.', 'mhm-rentiva'),
						'fillAllFields'      => __('Please fill in all required fields.', 'mhm-rentiva'),
						'notSpecified'       => __('Not specified', 'mhm-rentiva'),
						'priceCalculated'    => __('Price calculated successfully.', 'mhm-rentiva'),
						'selectedVehicle'    => __('Selected Vehicle', 'mhm-rentiva'),
						'vehicle'            => __('Vehicle', 'mhm-rentiva'),
						'rentalDays'         => __('Rental Days', 'mhm-rentiva'),
						'days'               => __('days', 'mhm-rentiva'),
						'vehicleTotal'       => __('Vehicle Total', 'mhm-rentiva'),
						'addons'             => __('Add-ons', 'mhm-rentiva'),
						'grandTotal'         => __('Grand Total', 'mhm-rentiva'),
						'deposit'            => __('Deposit', 'mhm-rentiva'),
						'remaining'          => __('Remaining', 'mhm-rentiva'),
						'addonTotal'         => __('Add-on Services Total', 'mhm-rentiva'),
					),
				)
			);

			// WooCommerce's state table for the new-customer card. Data, not
			// strings, so it travels as an inline script rather than through
			// wp_localize_script.
			wp_add_inline_script(
				'mhm-rentiva-manual-booking-meta',
				'window.mhmManualBookingLocations = ' . wp_json_encode(self::location_data()) . ';',
				'before'
			);
		}
	}

	/**
	 * How checkout asks for a country's state: 'list' (a select), 'none' (no
	 * field) or 'text' (free text). A hidden state wins over the list, as in
	 * WooCommerce's address-i18n.js, which reads the country's state settings
	 * merged over the default ones -- Bosnia, Botswana and Cyprus have no list
	 * and a hidden state, a store filter can hide a listed one, and a hidden
	 * default hides every country that does not set `hidden` itself.
	 *
	 * @return 'list'|'none'|'text'
	 */
	private static function state_mode(\WC_Countries $wc_countries, string $code): string
	{
		$locale = $wc_countries->get_country_locale();
		$state  = array_merge(
			(array) ( $locale['default']['state'] ?? array() ),
			(array) ( $locale[ $code ]['state'] ?? array() )
		);
		if (! empty($state['hidden'])) {
			return 'none';
		}

		$states = $wc_countries->get_states($code);
		if (is_array($states)) {
			return array() === $states ? 'none' : 'list';
		}

		return 'text';
	}

	/**
	 * Country and state data for the new-customer card, all from WooCommerce:
	 * the countries the store sells to, the base country, and per country
	 * either a state list (select), no state field, or free text -- the same
	 * three cases as checkout (state_mode()).
	 *
	 * @return array{base: string, countries: array<string, string>, states: array<string, array<string, string>>, noState: list<string>, labels: array{state: string, region: string, regionPlaceholder: string, selectState: string}}
	 */
	public static function location_data(): array
	{
		$data = array(
			'base'      => '',
			'countries' => array(),
			'states'    => array(),
			'noState'   => array(),
			'labels'    => array(
				'state'             => __('State', 'mhm-rentiva'),
				'region'            => __('State / region', 'mhm-rentiva'),
				'regionPlaceholder' => __('State or region', 'mhm-rentiva'),
				'selectState'       => __('Select a state...', 'mhm-rentiva'),
			),
		);

		if (! function_exists('WC') || ! WC()->countries instanceof \WC_Countries) {
			return $data;
		}

		$wc_countries      = WC()->countries;
		$data['countries'] = $wc_countries->get_allowed_countries();
		$data['base']      = (string) $wc_countries->get_base_country();

		foreach (array_keys($data['countries']) as $code) {
			$code = (string) $code;
			$mode = self::state_mode($wc_countries, $code);
			if ('list' === $mode) {
				$data['states'][ $code ] = (array) $wc_countries->get_states($code);
			} elseif ('none' === $mode) {
				$data['noState'][] = $code;
			}
		}

		return $data;
	}

	/**
	 * Keep a posted country only if the store sells to it, and a state only
	 * if it belongs to that country: a code from the country's list, or free
	 * text where WooCommerce has no list. An unknown or empty country also
	 * reads as "no list", so the state is looked at only once the country was
	 * kept -- otherwise a state code would be saved with no country.
	 *
	 * @return array{country: string, state: string}
	 */
	private static function sanitize_location(string $country, string $state): array
	{
		$clean = array(
			'country' => '',
			'state'   => '',
		);

		if (! function_exists('WC') || ! WC()->countries instanceof \WC_Countries || '' === $country) {
			return $clean;
		}

		$wc_countries = WC()->countries;
		if (! array_key_exists($country, $wc_countries->get_allowed_countries())) {
			return $clean;
		}
		$clean['country'] = $country;

		$mode = self::state_mode($wc_countries, $country);
		if ('list' === $mode) {
			$clean['state'] = array_key_exists($state, (array) $wc_countries->get_states($country)) ? $state : '';
		} elseif ('text' === $mode) {
			$clean['state'] = mb_substr(trim($state), 0, 100);
		}

		return $clean;
	}

	/**
	 * The optional country and state fields of the new-customer card.
	 * The base country is preselected; the state starts empty so
	 * nothing the admin never chose is saved.
	 */
	private static function render_location_fields(): void
	{
		$data = self::location_data();
		if (array() === $data['countries']) {
			return;
		}

		$base = isset($data['countries'][ $data['base'] ]) ? $data['base'] : '';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_new_customer_country" class="mhm-field-label">' . esc_html__('Country', 'mhm-rentiva') . ' <span class="mhm-field-optional">' . esc_html__('(optional)', 'mhm-rentiva') . '</span></label>';
		echo '<select id="mhmrentiva_new_customer_country" name="mhmrentiva_new_customer_country" class="mhm-field-select">';
		echo '<option value="">' . esc_html__('Select a country...', 'mhm-rentiva') . '</option>';
		foreach ($data['countries'] as $code => $name) {
			// WooCommerce's names carry HTML entities (Cura&ccedil;ao); esc_html()
			// leaves an existing entity alone, so the browser shows the letter.
			echo '<option value="' . esc_attr( (string) $code) . '"' . selected($base, (string) $code, false) . '>' . esc_html( (string) $name) . '</option>';
		}
		echo '</select>';
		echo '</div>';

		$has_list = '' !== $base && isset($data['states'][ $base ]);
		$no_state = '' === $base || in_array($base, $data['noState'], true);

		echo '<div id="mhmrentiva_new_customer_state_field" class="mhm-field-group' . ( $no_state ? ' mhm-hidden' : '' ) . '">';
		echo '<label for="mhmrentiva_new_customer_state" class="mhm-field-label"><span id="mhmrentiva_new_customer_state_label">' . esc_html($has_list ? $data['labels']['state'] : $data['labels']['region']) . '</span> <span class="mhm-field-optional">' . esc_html__('(optional)', 'mhm-rentiva') . '</span></label>';
		if ($has_list) {
			echo '<select id="mhmrentiva_new_customer_state" name="mhmrentiva_new_customer_state" class="mhm-field-select">';
			echo '<option value="">' . esc_html($data['labels']['selectState']) . '</option>';
			foreach ($data['states'][ $base ] as $code => $name) {
				echo '<option value="' . esc_attr( (string) $code) . '">' . esc_html( (string) $name) . '</option>';
			}
			echo '</select>';
		} else {
			echo '<input type="text" id="mhmrentiva_new_customer_state" name="mhmrentiva_new_customer_state" class="mhm-field-input" placeholder="' . esc_attr($data['labels']['regionPlaceholder']) . '">';
		}
		echo '</div>';
	}

	/**
	 * Scope class for the kit's tokens on the new-booking screen.
	 */
	public static function add_body_class(string $classes): string
	{
		return $classes . ' mhmui-admin ';
	}

	/**
	 * The new-booking form draws its own two columns inside one meta box; the
	 * core sidebar column is empty here (Publish is removed), so the screen
	 * runs single-column. Other booking screens keep the user's choice.
	 *
	 * @param mixed $columns Saved screen layout (user option).
	 * @return mixed
	 */
	public static function single_column_layout($columns)
	{
		global $pagenow;

		return 'post-new.php' === $pagenow ? 1 : $columns;
	}

	/**
	 * Screen Options offers one column on the new-booking screen, so the empty
	 * core sidebar cannot be switched back on (WP_Screen reads this as `max`).
	 *
	 * @param array<string, int> $columns
	 * @return array<string, int>
	 */
	public static function limit_screen_columns(array $columns, string $screen_id = ''): array
	{
		global $pagenow;

		if ('post-new.php' === $pagenow && 'mhmrentiva_booking' === $screen_id) {
			$columns[ $screen_id ] = 1;
		}

		return $columns;
	}

	/**
	 * Line under the core H1: back to the list, and what this record is.
	 * Runs on edit_form_top, inside form#post: links and text only, no fields.
	 */
	public static function render_header_strip(\WP_Post $post): void
	{
		if ('mhmrentiva_booking' !== $post->post_type || 'auto-draft' !== $post->post_status) {
			return;
		}

		echo '<p class="mhm-screen-subline">';
		echo '<a href="' . esc_url(admin_url('edit.php?post_type=mhmrentiva_booking')) . '">&larr; ' . esc_html__('Bookings', 'mhm-rentiva') . '</a> ';
		echo '<span>' . esc_html__('New record · added by an administrator', 'mhm-rentiva') . '</span>';
		echo '</p>';
	}

	public static function render(\WP_Post $post, array $args = array()): void
	{
		wp_nonce_field('mhmrentiva_manual_booking_action', 'mhmrentiva_manual_booking_meta_nonce');

		// Get available vehicles - first without meta query
		$vehicles = get_posts(
			array(
				'post_type'      => 'mhmrentiva_vehicle',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		// Manually filter available ones
		$available_vehicles = array();
		foreach ($vehicles as $vehicle) {
			// This screen creates RENTAL bookings, so a transfer-only vehicle is
			// not offered (Util::check_availability_for_operator() refuses it on submit too).
			if (\MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_status($vehicle->ID) === 'active'
				&& \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service( (int) $vehicle->ID, 'rental')) {
				$available_vehicles[] = $vehicle;
			}
		}
		$vehicles = $available_vehicles;

		// Get users
		$users = get_users(
			array(
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);

		echo '<div class="mhm-manual-booking-form">';
		echo '<div class="mhm-mb-layout">';
		echo '<div class="mhm-mb-main">';

		// ── Card 1: Vehicle & Customer ──
		echo '<div class="mhm-form-card">';
		echo '<h3 class="mhm-form-card-header">';
		echo esc_html__( 'Vehicle & Customer', 'mhm-rentiva' );
		echo '</h3>';
		echo '<div class="mhm-form-card-body">';

		// Vehicle Selection
		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_vehicle_id" class="mhm-field-label">' . esc_html__( 'Select Vehicle', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<select id="mhmrentiva_manual_vehicle_id" name="mhmrentiva_manual_vehicle_id" class="mhm-field-select" required>';
		echo '<option value="">' . esc_html__( 'Select a vehicle...', 'mhm-rentiva' ) . '</option>';
		foreach ( $vehicles as $vehicle ) {
			$price_float = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_price_per_day( $vehicle->ID );
			$price_text  = $price_float > 0 ? ' (' . self::format_addon_price( $price_float ) . '/' . __( 'day', 'mhm-rentiva' ) . ')' : '';
			$remaining_policy = \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::for_vehicle( (int) $vehicle->ID );
			echo '<option value="' . esc_attr( $vehicle->ID ) . '" data-price="' . esc_attr( $price_float ) . '" data-remaining-policy="' . esc_attr( $remaining_policy ) . '"' . ( PayAtPickup::applies_to_vehicle( (int) $vehicle->ID ) ? ' data-at-pickup="1"' : '' ) . '>';
			echo esc_html( $vehicle->post_title . $price_text );
			echo '</option>';
		}
		echo '</select>';
		echo '</div>';

		// Customer Selection
		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_customer_id" class="mhm-field-label">' . esc_html__( 'Customer', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<select id="mhmrentiva_manual_customer_id" name="mhmrentiva_manual_customer_id" class="mhm-field-select" required>';
		echo '<option value="">' . esc_html__( 'Select a customer...', 'mhm-rentiva' ) . '</option>';
		echo '<option value="new_customer">' . esc_html__( '+ Create New Customer', 'mhm-rentiva' ) . '</option>';
		foreach ( $users as $user ) {
			echo '<option value="' . esc_attr( $user->ID ) . '">';
			echo esc_html( $user->display_name . ' (' . $user->user_email . ')' );
			echo '</option>';
		}
		echo '</select>';
		echo '</div>';

		// One fixed slot for the selected vehicle: the script fills it, never appends.
		echo '<div id="mhm-vehicle-info" class="mhm-vehicle-info mhm-hidden" aria-live="polite"></div>';

		// New Customer Fields — mhm-hidden instead of style="display:none"
		echo '<div id="mhmrentiva_new_customer_fields" class="mhm-form-card mhm-form-card--nested mhm-hidden">';
		echo '<h3 class="mhm-form-card-header mhm-form-card-header--sm">';
		echo esc_html__( 'New Customer Information', 'mhm-rentiva' );
		echo '</h3>';
		echo '<div class="mhm-form-card-body">';

		echo '<div class="mhm-field-row">';
		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_new_customer_first_name" class="mhm-field-label">' . esc_html__( 'First Name', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="text" id="mhmrentiva_new_customer_first_name" name="mhmrentiva_new_customer_first_name" class="mhm-field-input">';
		echo '</div>';
		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_new_customer_last_name" class="mhm-field-label">' . esc_html__( 'Last Name', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="text" id="mhmrentiva_new_customer_last_name" name="mhmrentiva_new_customer_last_name" class="mhm-field-input">';
		echo '</div>';
		echo '</div>';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_new_customer_email" class="mhm-field-label">' . esc_html__( 'Email', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="email" id="mhmrentiva_new_customer_email" name="mhmrentiva_new_customer_email" class="mhm-field-input">';
		echo '</div>';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_new_customer_phone" class="mhm-field-label">' . esc_html__( 'Phone', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="tel" id="mhmrentiva_new_customer_phone" name="mhmrentiva_new_customer_phone" class="mhm-field-input">';
		echo '</div>';

		self::render_location_fields();

		echo '</div>'; // .mhm-form-card-body (nested)
		echo '</div>'; // #mhmrentiva_new_customer_fields

		echo '</div>'; // .mhm-form-card-body
		echo '</div>'; // Card 1

		// ── Card 2: Dates & Duration ──
		echo '<div class="mhm-form-card">';
		echo '<h3 class="mhm-form-card-header">';
		echo esc_html__( 'Dates & Duration', 'mhm-rentiva' );
		echo '</h3>';
		echo '<div class="mhm-form-card-body">';

		echo '<div class="mhm-datetime-fields">';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_manual_pickup_date" class="mhm-field-label">' . esc_html__( 'Pickup Date', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="date" id="mhmrentiva_manual_pickup_date" name="mhmrentiva_manual_pickup_date" class="mhm-field-input" required>';
		echo '</div>';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_manual_pickup_time" class="mhm-field-label">' . esc_html__( 'Pickup Time', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		$default_pickup_time = apply_filters( 'mhmrentiva_default_pickup_time', '10:00' );
		echo '<input type="time" id="mhmrentiva_manual_pickup_time" name="mhmrentiva_manual_pickup_time" class="mhm-field-input" value="' . esc_attr( $default_pickup_time ) . '" required>';
		echo '</div>';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_manual_dropoff_date" class="mhm-field-label">' . esc_html__( 'Return Date', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		echo '<input type="date" id="mhmrentiva_manual_dropoff_date" name="mhmrentiva_manual_dropoff_date" class="mhm-field-input" required>';
		echo '</div>';

		echo '<div class="mhm-field-group mhm-field-half">';
		echo '<label for="mhmrentiva_manual_dropoff_time" class="mhm-field-label">' . esc_html__( 'Return Time', 'mhm-rentiva' ) . ' <span class="required">*</span></label>';
		$default_dropoff_time = apply_filters( 'mhmrentiva_default_dropoff_time', '10:00' );
		echo '<input type="time" id="mhmrentiva_manual_dropoff_time" name="mhmrentiva_manual_dropoff_time" class="mhm-field-input" value="' . esc_attr( $default_dropoff_time ) . '" required>';
		echo '</div>';

		echo '</div>'; // .mhm-datetime-fields

		RuleOverride::render_checkbox();

		echo '</div>'; // .mhm-form-card-body
		echo '</div>'; // Card 2

		// Get existing additional services (same as frontend form)
		$addons = get_posts(
			array(
				'post_type'      => 'mhmrentiva_addon',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
			)
		);

		// Pasif means not sold, and that has to hold for the operator too: a
		// service offered here would be attached to a real booking and priced,
		// which is the same sale by another door. Nothing is attached to this
		// screen yet -- it creates bookings -- so there is no already-selected
		// set to preserve, unlike the edit screen.
		$available_addons = array();
		foreach ( $addons as $addon ) {
			if ( ! \MHMRentiva\Admin\Addons\AddonManager::is_sellable( (int) $addon->ID ) ) {
				continue;
			}

			$available_addons[] = array(
				'id'          => $addon->ID,
				'title'       => $addon->post_title,
				'price'       => get_post_meta( $addon->ID, 'mhmrentiva_addon_price', true ) ?: '0',
				'description' => $addon->post_excerpt,
				'required'    => (bool) get_post_meta( $addon->ID, 'mhmrentiva_addon_required', true ),
				'max'         => \MHMRentiva\Admin\Addons\AddonSelection::max_quantity( (int) $addon->ID ),
				// The screen's live total prices each service the way the server does.
				'pricing'     => \MHMRentiva\Admin\Addons\AddonPricingType::sanitize( (string) get_post_meta( $addon->ID, '_mhmrentiva_addon_pricing_type', true ) ),
			);
		}

		// ── Card 3: Additional Services (only if addons exist) ──
		if ( ! empty( $available_addons ) ) {
			echo '<div class="mhm-form-card">';
			echo '<h3 class="mhm-form-card-header">';
			echo esc_html__( 'Additional Services', 'mhm-rentiva' );
			echo '</h3>';
			echo '<div class="mhm-form-card-body">';

			echo '<div class="mhm-addon-selection">';
			echo '<p class="description">' . esc_html__( 'Select the additional services needed for this booking.', 'mhm-rentiva' ) . '</p>';

			foreach ( $available_addons as $addon ) {
				$required_text = $addon['required'] ? ' <span class="required">*</span>' : '';

				echo '<label class="mhm-addon-item">';
				echo '<input type="checkbox" name="selected_addons[]" value="' . esc_attr( $addon['id'] ) . '" class="mhm-addon-checkbox" data-price="' . esc_attr( $addon['price'] ) . '" data-pricing-type="' . esc_attr( $addon['pricing'] ) . '"' . checked( $addon['required'], true, false ) . ( $addon['required'] ? ' disabled="disabled"' : '' ) . '>';
				echo '<span class="mhm-addon-info">';
				echo '<span class="mhm-addon-title">' . esc_html( $addon['title'] ) . wp_kses_post( $required_text ) . '</span>';
				echo '<span class="mhm-addon-price-badge">+ ' . esc_html( self::format_addon_price( (float) $addon['price'] ) ) . '</span>';
				echo '</span>';
				// Sold more than once: a quantity beside the box (after it, so the
				// box stays the label's control).
				if ( $addon['max'] > 1 ) {
					echo '<input type="number" name="addon_qty[' . esc_attr( (string) $addon['id'] ) . ']" class="mhm-addon-qty small-text" data-addon-id="' . esc_attr( (string) $addon['id'] ) . '" min="1" max="' . esc_attr( (string) $addon['max'] ) . '" step="1" value="1" aria-label="' . esc_attr( sprintf( /* translators: %s: additional service name. */ __( 'Quantity: %s', 'mhm-rentiva' ), $addon['title'] ) ) . '">';
				}
				if ( ! empty( $addon['description'] ) ) {
					echo '<span class="mhm-addon-description">' . esc_html( $addon['description'] ) . '</span>';
				}
				echo '</label>';
			}

			// mhm-hidden instead of style="display:none"
			echo '<div class="mhm-addon-total mhm-hidden">';
			echo '<strong>' . esc_html__( 'Additional Services Total:', 'mhm-rentiva' ) . ' <span class="mhm-addon-total-amount">' . esc_html( self::format_addon_price( 0 ) ) . '</span></strong>';
			echo '</div>';

			echo '</div>'; // .mhm-addon-selection
			echo '</div>'; // .mhm-form-card-body
			echo '</div>'; // Card 3
		}

		echo '</div>'; // .mhm-mb-main
		echo '<div class="mhm-mb-aside">';

		// ── Card 4: Payment & Notes ──
		echo '<div class="mhm-form-card">';
		echo '<h3 class="mhm-form-card-header">';
		echo esc_html__( 'Payment & Notes', 'mhm-rentiva' );
		echo '</h3>';
		echo '<div class="mhm-form-card-body">';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_payment_type" class="mhm-field-label">' . esc_html__( 'Payment Type', 'mhm-rentiva' ) . '</label>';
		echo '<select id="mhmrentiva_manual_payment_type" name="mhmrentiva_manual_payment_type" class="mhm-field-select">';
		echo '<option value="full">' . esc_html__( 'Full Payment', 'mhm-rentiva' ) . '</option>';
		// data-online-disabled: the script turns these off for a vehicle paid online in full.
		echo '<option value="deposit" data-online-disabled="1"' . selected( 'deposit', 'deposit', false ) . '>' . esc_html__( 'Deposit', 'mhm-rentiva' ) . '</option>';
		echo '</select>';
		echo '</div>';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_payment_method" class="mhm-field-label">' . esc_html__( 'Payment Method', 'mhm-rentiva' ) . '</label>';
		echo '<select id="mhmrentiva_manual_payment_method" name="mhmrentiva_manual_payment_method" class="mhm-field-select" aria-describedby="mhmrentiva_manual_payment_method_note">';
		echo '<option value="offline" data-online-disabled="1"' . selected( 'offline', 'offline', false ) . '>' . esc_html__( 'Offline', 'mhm-rentiva' ) . '</option>';
		echo '<option value="online">' . esc_html__( 'Online', 'mhm-rentiva' ) . '</option>';
		echo '</select>';
		echo '<span id="mhmrentiva_manual_payment_method_note" class="description">' . esc_html__( 'Online: the payment link is sent separately.', 'mhm-rentiva' ) . '</span>';
		echo '</div>';

		// Shown by the script in place of the two fields above for a vehicle that
		// is paid at pickup; the amount follows the calculated price.
		if ( PayAtPickup::active() ) {
			echo '<div class="mhm-field-group mhm-at-pickup mhm-hidden" aria-live="polite">';
			echo '<span class="mhm-field-label">' . esc_html__( 'Due at pickup', 'mhm-rentiva' ) . '</span>';
			echo '<strong class="mhm-at-pickup-amount"></strong>';
			echo '</div>';
		}

		$initial_statuses = self::initial_statuses();
		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_booking_status" class="mhm-field-label">' . esc_html__( 'Status', 'mhm-rentiva' ) . '</label>';
		echo '<select id="mhmrentiva_manual_booking_status" name="mhmrentiva_manual_status" class="mhm-field-select">';
		foreach ( $initial_statuses as $status_key ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $status_key ),
				selected( $status_key, Status::CONFIRMED, false ),
				esc_html( Status::get_label( $status_key ) )
			);
		}
		echo '</select>';
		echo '</div>';

		echo '<div class="mhm-field-group">';
		echo '<label for="mhmrentiva_manual_notes" class="mhm-field-label">' . esc_html__( 'Notes', 'mhm-rentiva' ) . '</label>';
		echo '<textarea id="mhmrentiva_manual_notes" name="mhmrentiva_manual_notes" class="mhm-field-textarea" rows="3" placeholder="' . esc_attr__( 'Special notes about the booking...', 'mhm-rentiva' ) . '"></textarea>';
		echo '</div>';

		echo '</div>'; // .mhm-form-card-body
		echo '</div>'; // Card 4

		// Messages: the script writes here (sidebar, above the price).
		echo '<div class="mhm-booking-messages" aria-live="polite"></div>';

		// Price Calculation — mhm-hidden instead of style="display:none"
		echo '<div class="mhm-price-calculation mhm-hidden">';
		echo '<h4 class="mhm-price-calculation-title">' . esc_html__( 'Price Calculation', 'mhm-rentiva' ) . '</h4>';
		echo '<div class="mhm-price-details"></div>';
		echo '</div>';

		// Actions — mhm-hidden on Create button instead of style="display:none"
		echo '<div class="mhm-booking-actions">';
		echo '<button type="button" id="mhm-calculate-price" class="button button-secondary">' . esc_html__( 'Calculate Price', 'mhm-rentiva' ) . '</button>';
		echo '<button type="button" id="mhm-create-booking" class="button button-primary mhm-hidden">' . esc_html__( 'Create Booking', 'mhm-rentiva' ) . '</button>';
		echo '</div>';

		echo '</div>'; // .mhm-mb-aside
		echo '</div>'; // .mhm-mb-layout
		echo '</div>'; // .mhm-manual-booking-form
	}

	/**
	 * Answer an AJAX request the pricing calendar could not price: the admin
	 * message, code `pricing_unavailable`, nothing written. Logged once.
	 */
	private static function refuse_unpriced(PricingUnavailable $e, string $entry, int $vehicle_id): void
	{
		$e->report($entry, array( 'vehicle_id' => $vehicle_id ));
		wp_send_json_error(
			array(
				'code'    => 'pricing_unavailable',
				'message' => esc_html(PricingUnavailable::admin_message()),
			)
		);
	}

	/**
	 * AJAX: Price calculation
	 */
	public static function ajax_calculate_price(): void
	{
		// Nonce check
		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'mhmrentiva_manual_booking_nonce')) {
			wp_send_json_error(array( 'message' => esc_html__('Security check failed.', 'mhm-rentiva') ));
		}

		// Match the booking creation screen, menu, and CPT create_posts capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'mhm-rentiva' ) ) );
			wp_die();
		}

		$vehicle_id   = isset($_POST['vehicle_id']) ? absint(wp_unslash($_POST['vehicle_id'])) : 0;
		$pickup_date  = isset($_POST['pickup_date']) ? sanitize_text_field(wp_unslash( (string) $_POST['pickup_date'])) : '';
		$pickup_time  = isset($_POST['pickup_time']) ? sanitize_text_field(wp_unslash( (string) $_POST['pickup_time'])) : '';
		$dropoff_date = isset($_POST['dropoff_date']) ? sanitize_text_field(wp_unslash( (string) $_POST['dropoff_date'])) : '';
		$dropoff_time = isset($_POST['dropoff_time']) ? sanitize_text_field(wp_unslash( (string) $_POST['dropoff_time'])) : '';
		$payment_type = isset($_POST['payment_type']) ? sanitize_text_field(wp_unslash( (string) $_POST['payment_type'])) : 'deposit';

		if (! $vehicle_id || ! $pickup_date || ! $dropoff_date) {
			wp_send_json_error(array( 'message' => esc_html__('Required fields are missing.', 'mhm-rentiva') ));
		}

		// Paid whole at pickup: nothing is asked before it.
		$at_pickup = PayAtPickup::applies_to_vehicle($vehicle_id);
		if ($at_pickup) {
			$payment_type = 'full';
		}

		// Date/time parse
		$datetime_result = Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);

		if (is_wp_error($datetime_result)) {
			wp_send_json_error(array( 'message' => $datetime_result->get_error_message() ));
		}

		$start_ts = $datetime_result['start_ts'];
		$end_ts   = $datetime_result['end_ts'];
		$days     = Util::rental_days($start_ts, $end_ts);

		// The rental duration rule does not refuse a quote: the operator sees
		// it and may still create the booking with the override box. The rule
		// and the price read the pricing calendar; one that cannot be read
		// stops the quote (spec §2).
		try {
			$rule = Util::validate_rental_duration(
				$start_ts,
				$end_ts,
				$vehicle_id,
				array(
					'path'       => 'admin',
					'booking_id' => null,
				)
			);
		} catch (PricingUnavailable $e) {
			self::refuse_unpriced($e, 'manual_booking_quote', $vehicle_id);
			return;
		}
		$rule_warning = is_wp_error($rule) ? $rule->get_error_message() : null;

		// Availability check: the operator's -- bookings only, from the database.
		// A blocked day does not refuse the operator, and neither does a
		// customer's cached "booked" for the same window.
		$availability = Util::check_availability_for_operator($vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time);

		if (! $availability['ok']) {
			wp_send_json_error(array( 'message' => $availability['message'] ));
		}

		// Additional services calculation (daily)
		// Quoting a price for a service that is switched off would put a figure
		// on screen the operator cannot then sell. Same refusal as the create
		// path below, and the same reason the customer form has one.
		$posted_addons = isset($_POST['selected_addons']) ? array_map('intval', (array) wp_unslash($_POST['selected_addons'])) : array();
		$posted_qty    = isset($_POST['addon_qty']) && is_array($_POST['addon_qty']) ? map_deep(wp_unslash($_POST['addon_qty']), 'sanitize_text_field') : array();
		$selection     = \MHMRentiva\Admin\Addons\AddonSelection::from_input($posted_addons, $posted_qty);

		// Calculate deposit (including addons and their quantities)
		try {
			$deposit_result = DepositCalculator::calculate_booking_deposit($vehicle_id, $days, $payment_type, $selection->ids(), $start_ts, $selection->quantities());
			// Itemised vehicle total. Without this the screen printed "Daily
			// Price: 2800" beside "Vehicle Total: 6720" for a two-day booking and
			// left the operator to guess where the other 1120 came from -- it is
			// the weekend surcharge, which nothing on the screen mentioned.
			$breakdown = Util::price_breakdown($vehicle_id, $days, $start_ts);
		} catch (PricingUnavailable $e) {
			self::refuse_unpriced($e, 'manual_booking_quote', $vehicle_id);
			return;
		}
		$addon_total = (float) ( $deposit_result['addon_total'] ?? 0 );

		if (! $deposit_result['success']) {
			wp_send_json_error(array( 'message' => esc_html__('Price could not be calculated.', 'mhm-rentiva') ));
		}

		wp_send_json_success(
			array(
				'days'               => $days,
				'price_per_day'      => $availability['price_per_day'],
				'vehicle_total'      => $deposit_result['vehicle_total'], // Only vehicle total
				'addon_total'        => $addon_total,
				'total_amount'       => $deposit_result['total_amount'], // Vehicle + additional services
				'final_total'        => $deposit_result['total_amount'],
				'deposit_amount'     => $at_pickup ? 0 : $deposit_result['deposit_amount'],
				'remaining_amount'   => $at_pickup ? 0 : $deposit_result['remaining_amount'],
				'collection'         => $at_pickup ? PayAtPickup::VALUE : '',
				'deposit_type'       => $deposit_result['deposit_type'],
				// What the calculator settled on: a vehicle with no deposit is 'full' even when 'deposit' was asked.
				'payment_type'       => $deposit_result['payment_type'] ?? 'full',
				'payment_display'    => $deposit_result['payment_display'],
				'weekend_days'       => $breakdown['weekend_days'],
				'weekend_surcharge'  => round($breakdown['weekend_surcharge'], 2),
				'weekend_multiplier' => $breakdown['weekend_multiplier'],
				'base_price_per_day' => round($breakdown['base_price_per_day'], 2),
				// Plain text; the screen shows it with .text().
				'rule_warning'       => $rule_warning,
			)
		);
	}

	/**
	 * AJAX: Create booking
	 */
	/**
	 * The statuses a booking may be created with on this screen.
	 *
	 * Read by the <select> this screen renders AND by the AJAX boundary that
	 * accepts its submission, so the offering and the guard cannot drift into
	 * two different lists. Creation is deliberately narrower than
	 * Status::allowed(): the later statuses are transitions, and reaching them
	 * has to go through Status::update_status(), which enforces the transition
	 * matrix this boundary has no business bypassing.
	 *
	 * @return list<string>
	 */
	public static function initial_statuses(): array
	{
		return array( Status::PENDING, Status::CONFIRMED );
	}

	public static function ajax_create_booking(): void
	{
		// Nonce check
		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'mhmrentiva_manual_booking_nonce')) {
			wp_send_json_error(array( 'message' => esc_html__('Security check failed.', 'mhm-rentiva') ));
		}

		// Match the booking creation screen, menu, and CPT create_posts capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'mhm-rentiva' ) ) );
			wp_die();
		}

		// Input validation
		$vehicle_id     = isset($_POST['vehicle_id']) ? absint(wp_unslash($_POST['vehicle_id'])) : 0;
		$customer_id    = isset($_POST['customer_id']) ? sanitize_text_field(wp_unslash( (string) $_POST['customer_id'])) : '';
		$pickup_date    = isset($_POST['pickup_date']) ? sanitize_text_field(wp_unslash( (string) $_POST['pickup_date'])) : '';
		$pickup_time    = isset($_POST['pickup_time']) ? sanitize_text_field(wp_unslash( (string) $_POST['pickup_time'])) : '';
		$dropoff_date   = isset($_POST['dropoff_date']) ? sanitize_text_field(wp_unslash( (string) $_POST['dropoff_date'])) : '';
		$dropoff_time   = isset($_POST['dropoff_time']) ? sanitize_text_field(wp_unslash( (string) $_POST['dropoff_time'])) : '';
		$guests         = max(1, isset($_POST['guests']) ? absint(wp_unslash($_POST['guests'])) : 1);
		$payment_type   = isset($_POST['payment_type']) ? sanitize_text_field(wp_unslash( (string) $_POST['payment_type'])) : 'deposit';
		$payment_method = isset($_POST['payment_method']) ? sanitize_text_field(wp_unslash( (string) $_POST['payment_method'])) : 'woocommerce';
		$status         = isset($_POST['status']) ? sanitize_text_field(wp_unslash( (string) $_POST['status'])) : Status::CONFIRMED;
		$notes          = \MHMRentiva\Admin\Core\Security\VerifiedRequest::from($_POST)->textarea('notes');
		$rules_override = RuleOverride::posted($_POST);

		if (! $vehicle_id || ! $customer_id || ! $pickup_date || ! $dropoff_date) {
			wp_send_json_error(array( 'message' => esc_html__('Required fields are missing.', 'mhm-rentiva') ));
		}

		// The status is written straight into _mhmrentiva_status below, and the
		// booking rule (BookingConflicts) counts only the four live statuses
		// (plus a completed booking not yet returned) -- so a
		// value outside this screen's offering produces a booking the conflict
		// check cannot see, leaving the vehicle bookable over the same dates.
		// Refuse rather than fall back to the default: a client that sends a
		// status this screen never offered is broken, and silently correcting
		// it is how an empty status shipped unnoticed.
		if (! in_array($status, self::initial_statuses(), true)) {
			wp_send_json_error(array( 'message' => esc_html__('Invalid booking status.', 'mhm-rentiva') ));
		}

		// The site's own vehicle, while the site takes its money at pickup: the
		// booking is a request like the customer's, owed whole at the desk.
		// Said before a customer account is created below.
		$at_pickup = PayAtPickup::applies_to_vehicle($vehicle_id);
		if ($at_pickup) {
			if ('offline' !== $payment_method) {
				wp_send_json_error(array( 'message' => esc_html__('Payments are collected at pickup on this site. Choose offline payment.', 'mhm-rentiva') ));
			}
			$payment_type = 'full';
		}

		// Customer processing
		$customer            = null;
		$customer_first_name = '';
		$customer_last_name  = '';
		$customer_name       = '';
		$customer_email      = '';
		$customer_phone      = '';
		$create_customer     = false;

		if ($customer_id === 'new_customer') {
			// Creating a new WP user (wp_create_user() below) is mandatory to
			// this branch — there is no fallback path; $customer stays null and
			// the later wp_insert_post() meta_input reads $customer->ID. Deny
			// the whole operation up front if the caller lacks the specific WP
			// user-management capability (least-privilege for user
			// creation). The general manage_options check above protects booking
			// creation; this branch additionally requires user-creation permission.
			if (! current_user_can('create_users')) {
				wp_send_json_error(array( 'message' => esc_html__('You do not have permission to create new customer accounts. Please select an existing customer instead.', 'mhm-rentiva') ));
			}

			// Create new customer
			$customer_first_name = isset($_POST['new_customer_first_name']) ? sanitize_text_field(wp_unslash( (string) $_POST['new_customer_first_name'])) : '';
			$customer_last_name  = isset($_POST['new_customer_last_name']) ? sanitize_text_field(wp_unslash( (string) $_POST['new_customer_last_name'])) : '';
			$customer_name       = trim($customer_first_name . ' ' . $customer_last_name);
			$customer_email      = isset($_POST['new_customer_email']) ? sanitize_email(wp_unslash( (string) $_POST['new_customer_email'])) : '';
			$customer_phone      = isset($_POST['new_customer_phone']) ? sanitize_text_field(wp_unslash( (string) $_POST['new_customer_phone'])) : '';
			// Optional; checked against WooCommerce, never trusted.
			$customer_location = self::sanitize_location(
				isset($_POST['new_customer_country']) ? sanitize_text_field(wp_unslash( (string) $_POST['new_customer_country'])) : '',
				isset($_POST['new_customer_state']) ? sanitize_text_field(wp_unslash( (string) $_POST['new_customer_state'])) : ''
			);

			if (! $customer_first_name || ! $customer_last_name || ! $customer_email || ! $customer_phone) {
				wp_send_json_error(array( 'message' => esc_html__('New customer information is missing.', 'mhm-rentiva') ));
			}

			// Email check
			if (email_exists($customer_email)) {
				wp_send_json_error(array( 'message' => esc_html__('This email address is already registered.', 'mhm-rentiva') ));
			}

			// Validated here, CREATED further down -- only once the vehicle is
			// known to be free. Creating the account up here meant a booking
			// refused for a full vehicle still left a real WP account behind,
			// and the email_exists() check just above then rejected the
			// operator's corrected retry for the same customer: the account
			// they had never knowingly created blocked the booking they were
			// trying to make.
			$create_customer = true;
		} else {
			// Existing customer
			$customer = get_userdata( (int) $customer_id);
			if (! $customer) {
				wp_send_json_error(array( 'message' => esc_html__('Customer not found.', 'mhm-rentiva') ));
			}

			// Get existing customer information
			$customer_first_name = $customer->first_name;
			$customer_last_name  = $customer->last_name;
			$customer_name       = $customer->display_name;
			$customer_email      = $customer->user_email;
			$customer_phone      = \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $customer->ID);
		}

		// Date/time parse
		$datetime_result = Util::parse_datetimes($pickup_date, $pickup_time, $dropoff_date, $dropoff_time);

		if (is_wp_error($datetime_result)) {
			wp_send_json_error(array( 'message' => $datetime_result->get_error_message() ));
		}

		$start_ts = $datetime_result['start_ts'];
		$end_ts   = $datetime_result['end_ts'];
		$days     = Util::rental_days($start_ts, $end_ts);

		// The rental duration rule, before any account is created: refused
		// unless the operator ticked the override box (noted once saved).
		// The pricing calendar is read here first, before anything is
		// written: one that cannot be read refuses the booking now rather
		// than after the customer account below (spec §2). The read is kept
		// for the request, so the price further down uses the same one.
		try {
			PricingCalendar::current();
			$rule = Util::validate_rental_duration(
				$start_ts,
				$end_ts,
				$vehicle_id,
				array(
					'path'       => 'admin',
					'booking_id' => null,
				)
			);
		} catch (PricingUnavailable $e) {
			self::refuse_unpriced($e, 'manual_booking_create', $vehicle_id);
			return;
		}
		if (is_wp_error($rule) && ! $rules_override) {
			wp_send_json_error(
				array(
					'code'    => $rule->get_error_code(),
					'message' => RuleOverride::refusal_message($rule),
				)
			);
		}

		// Availability check. Early feedback only -- the authoritative check is
		// the locked booking count inside the transaction further down. Bookings
		// only and uncached: an operator may book a blocked day (and is warned),
		// and a customer's cached "booked" must not refuse them.
		$availability = Util::check_availability_for_operator($vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time);

		if (! $availability['ok']) {
			wp_send_json_error(array( 'message' => $availability['message'] ));
		}

		// Create the new customer account now: the vehicle looked free a moment
		// ago, so this is no longer speculative work that leaves an orphan
		// account behind on every refused attempt.
		//
		// Deliberately OUTSIDE the lock below. wp_create_user() fires
		// user_register, which a site can hook to arbitrary third-party work
		// (CRM sync, welcome mail); running that inside the vehicle's critical
		// section would hold a row lock for as long as that work takes. The
		// residual window is narrow and real: if a concurrent booking takes the
		// vehicle between here and the locked re-check, the account survives a
		// refused booking. That is the genuine race -- not the every-refusal
		// case this reordering closes.
		if ($create_customer) {
			// Generate username from first name + last name
			$base_username = trim(strtolower($customer_first_name . '.' . $customer_last_name));
			$base_username = sanitize_user($base_username, true);

			// If username is empty or invalid, use email prefix as fallback
			if (empty($base_username) || ! validate_username($base_username)) {
				$email_parts   = explode('@', $customer_email);
				$base_username = sanitize_user($email_parts[0], true);
			}

			// Ensure username is unique
			$username = $base_username;
			$counter  = 1;
			while (username_exists($username)) {
				$username = $base_username . $counter;
				++$counter;
			}

			// Create new user
			$user_id = wp_create_user($username, wp_generate_password(12, true, true), $customer_email);
			if (is_wp_error($user_id)) {
				wp_send_json_error(array( 'message' => $user_id->get_error_message() ));
			}

			// Determine safe default role (same as normal booking form).
			// CustomerIdentity owns this: existence is not safety -- get_role()
			// answers yes for 'administrator' too.
			$default_role = \MHMRentiva\Admin\Customers\CustomerIdentity::default_customer_role();

			// WooCommerce's own customer fields, so checkout and the account
			// pages show the same country and state. Written BEFORE
			// wp_update_user(): its profile_update is what refreshes the
			// WooCommerce Analytics customer row, which then reads the
			// location too (a meta write after it triggers nothing). The meta
			// API unslashes, so the value is slashed first -- a free-text
			// "North\West" keeps its backslash.
			if ('' !== $customer_location['country']) {
				update_user_meta($user_id, 'billing_country', wp_slash($customer_location['country']));
			}
			if ('' !== $customer_location['state']) {
				update_user_meta($user_id, 'billing_state', wp_slash($customer_location['state']));
			}

			// Update user information (same as normal booking form). The
			// profile values were unslashed once on input; wp_update_user()
			// unslashes again, so they are slashed back (a name "Ali\Veli"
			// keeps its backslash). The role is added after: wp_insert_user()
			// hands it to set_role() as is.
			$update_result = wp_update_user(
				wp_slash(
					array(
						'ID'           => $user_id,
						'display_name' => $customer_name,
						'first_name'   => $customer_first_name,
						'last_name'    => $customer_last_name,
					)
				) + array( 'role' => $default_role )
			);
			// Non-fatal: log but don't abort booking creation. Routed to the plugin's
			// own logger instead of the site's PHP error log.
			//
			// Promoted from warning() to error(). This runs
			// before the booking post itself exists (the customer account is
			// created first), so no booking_id is available to link -- but
			// the failure is real: the operator's manual booking form is
			// silently leaving the customer's name/role fields unset, and
			// warning() is exactly the level a stock install drops.
			if ( is_wp_error( $update_result ) && class_exists( \MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class ) ) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error_linked(
					sprintf(
						/* translators: %s: the error message wp_update_user() returned. */
						__( 'wp_update_user failed while creating a manual booking: %s', 'mhm-rentiva' ),
						$update_result->get_error_message()
					),
					0,
					array( 'user_id' => $user_id ),
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			// Ensure role is set even if wp_update_user ignores role
			$wp_user_obj = new \WP_User($user_id);
			if (! in_array($default_role, (array) $wp_user_obj->roles, true)) {
				$wp_user_obj->set_role($default_role);
			}

			// Save meta information (same as normal booking form)
			update_user_meta($user_id, 'mhmrentiva_phone', wp_slash($customer_phone));
			update_user_meta($user_id, 'mhmrentiva_customer', true);

			$customer = get_userdata($user_id);
		}

		// Add-ons calculation (same as BookingForm.php)
		// This screen only ever CREATES a booking, so there is no already-attached
		// set to preserve and the plain refusal is right. The edit screen's save
		// path is deliberately NOT filtered this way: a booking may already carry
		// a service switched off since, and filtering there would delete it.
		$posted_addons   = isset( $_POST['selected_addons'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['selected_addons'] ) ) : array();
		$posted_qty      = isset( $_POST['addon_qty'] ) && is_array( $_POST['addon_qty'] ) ? map_deep( wp_unslash( $_POST['addon_qty'] ), 'sanitize_text_field' ) : array();
		$selection       = \MHMRentiva\Admin\Addons\AddonSelection::from_input( $posted_addons, $posted_qty );
		$selected_addons = $selection->ids();

		// Deposit calculation (same as BookingForm.php)
		try {
			$deposit_result = DepositCalculator::calculate_booking_deposit($vehicle_id, $days, $payment_type, $selected_addons, $start_ts, $selection->quantities());
		} catch (PricingUnavailable $e) {
			self::refuse_unpriced($e, 'manual_booking_create', $vehicle_id);
			return;
		}

		if (! $deposit_result['success']) {
			wp_send_json_error(array( 'message' => esc_html__('Price could not be calculated.', 'mhm-rentiva') ));
		}

		// Store the payment that was priced: a "deposit" request for a vehicle
		// that takes no deposit (rate 0) was priced as a full payment.
		$requested_type = $payment_type;
		$payment_type   = (string) $deposit_result['payment_type'];

		// A vehicle whose remainder is collected online is booked here in full,
		// with a payment link, or not at all: a deposit or an offline payment
		// would leave a booking with no order to collect on. Refused, never
		// quietly turned into something else. Other vehicles keep the flow as it was.
		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::for_vehicle($vehicle_id)
			&& ! ( 'full' === $requested_type && 'full' === $payment_type && 'online' === $payment_method )) {
			wp_send_json_error(
				array(
					'code'    => 'mhmrentiva_remaining_online_only',
					'message' => esc_html__('On this vehicle the booking is paid online in full. Choose full payment with a payment link.', 'mhm-rentiva'),
				)
			);
		}

		// Create booking
		$booking_data = array(
			'post_type'    => 'mhmrentiva_booking',
			'post_status'  => 'publish',
			/* translators: %s: vehicle title */
			'post_title'   => sprintf(__('Manual Booking - %s', 'mhm-rentiva'), get_the_title( (int) $vehicle_id)),
			'post_content' => $notes,
			'meta_input'   => array(
				'_mhmrentiva_vehicle_id'          => $vehicle_id,
				'_mhmrentiva_customer_user_id'    => $customer->ID,
				'_mhmrentiva_customer_name'       => $customer_name,
				'_mhmrentiva_customer_first_name' => $customer_first_name,
				'_mhmrentiva_customer_last_name'  => $customer_last_name,
				'_mhmrentiva_customer_email'      => $customer_email,
				'_mhmrentiva_customer_phone'      => $customer_phone,
				'_mhmrentiva_start_date'          => $pickup_date,
				'_mhmrentiva_end_date'            => $dropoff_date,
				'_mhmrentiva_pickup_date'         => $pickup_date,
				'_mhmrentiva_dropoff_date'        => $dropoff_date,
				'_mhmrentiva_start_time'          => $pickup_time,
				'_mhmrentiva_end_time'            => $dropoff_time,
				'_mhmrentiva_start_ts'            => $start_ts,
				'_mhmrentiva_end_ts'              => $end_ts,
				'_mhmrentiva_guests'              => $guests,
				'_mhmrentiva_status'              => $status,
				'_mhmrentiva_booking_type'        => 'manual',
				'_mhmrentiva_created_via'         => 'admin_manual',
				'_mhmrentiva_created_by'          => get_current_user_id(),
				'_mhmrentiva_payment_type'        => $payment_type,
				'_mhmrentiva_payment_method'      => $payment_method,
				'_mhmrentiva_payment_gateway'     => 'offline',
				'_mhmrentiva_deposit_amount'      => $deposit_result['deposit_amount'],
				'_mhmrentiva_remaining_amount'    => $deposit_result['remaining_amount'],
				'_mhmrentiva_deposit_type'        => $deposit_result['deposit_type'],
				'_mhmrentiva_payment_display'     => $deposit_result['payment_display'],
				'_mhmrentiva_total_price'         => $deposit_result['total_amount'],
				'_mhmrentiva_rental_days'         => $days,
				'_mhmrentiva_selected_addons'     => $selected_addons,
				'_mhmrentiva_cancellation_policy' => '24_hours',
				'_mhmrentiva_payment_status'      => 'pending', // ⭐ WooCommerce handles payment status
			),
		);
		if ($at_pickup) {
			$booking_data['meta_input'] = array(
				PayAtPickup::META              => PayAtPickup::VALUE,
				'_mhmrentiva_deposit_amount'   => 0,
				'_mhmrentiva_remaining_amount' => 0,
			) + $booking_data['meta_input'];
		}
		// A booking paid outside the site has no payment window: no deadline,
		// and the sweeps leave it alone (AutoCancel).
		if ('offline' !== $payment_method) {
			$booking_data['meta_input']['_mhmrentiva_payment_deadline'] = gmdate('Y-m-d H:i:s', strtotime('+' . apply_filters('mhmrentiva_payment_deadline_minutes', '30') . ' minutes'));
		}

		// ⭐ The conflict check and the INSERT are one atomic critical section,
		// exactly as on the WooCommerce checkout path (WooCommerceBridge::
		// create_booking_from_data()). Until 6.0.5 this path had neither: it
		// trusted the unlocked check_availability() above and then inserted, so
		// two admins submitting at the same moment could both read "free" and
		// both insert. The plugin shipped the correct primitive from 6.0.3 --
		// only one of its two booking-creation paths ever called it.
		//
		// Clear the vehicle's cache first so the locked check reads the
		// database, not a request cache that filled before the lock was taken.
		if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}

		$create = static function () use ($booking_data, $vehicle_id, $start_ts, $end_ts, $at_pickup) {
			// Authoritative conflict check, now genuinely holding the lock.
			// Bookings only (blocked days warn, they do not refuse). A count
			// that could not be read is not "free": nothing is inserted.
			$overlaps = BookingConflicts::count_booking_overlaps_locked($vehicle_id, $start_ts, $end_ts);
			if (null === $overlaps) {
				return null;
			}
			if ($overlaps > 0) {
				return false;
			}

			// $wp_error = true. WordPress documents the failure return as
			// "the value 0 or WP_Error" -- 0 unless the error object is
			// asked for. The previous is_wp_error()-only guard therefore
			// caught nothing: a failed insert fell through to
			// wp_send_json_success() and told the operator the booking was
			// created, handing them an edit link for post 0.
			// The values are unslashed (request input and WP_User
			// fields); wp_insert_post() unslashes the post fields and
			// update_post_meta() each meta_input value, so the array is
			// slashed once (backslash class).
			$booking_id = wp_insert_post(wp_slash($booking_data), true);

			if (is_wp_error($booking_id) || (int) $booking_id <= 0) {
				return null;
			}

			if ($at_pickup) {
				// Without the mark the booking would read as paid in full, and
				// wp_insert_post() does not say whether a meta was written.
				if (PayAtPickup::VALUE !== BookingMetaReader::one( (int) $booking_id, PayAtPickup::META)) {
					clean_post_cache( (int) $booking_id);
					throw new \RuntimeException('mhmrentiva_booking_write_failed');
				}
			} else {
				// The remainder terms the booking is made under, in the same
				// transaction as the booking itself.
				\MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::apply( (int) $booking_id, $vehicle_id);
			}

			return (int) $booking_id;
		};
		try {
			$creation_result = \MHMRentiva\Admin\Booking\Helpers\Locker::withLock($vehicle_id, $create);
		} catch (\RuntimeException $e) {
			// The mark was not stored: the booking was rolled back.
			if (! in_array($e->getMessage(), array( 'mhmrentiva_booking_read_failed', 'mhmrentiva_booking_write_failed' ), true)) {
				throw $e;
			}
			$creation_result = null;
		}

		// The transaction has ended: the booking's remainder events, if it was
		// kept (RemainingFreeze::apply()).
		\MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::flush_after_commit();

		if (false === $creation_result) {
			wp_send_json_error(array( 'message' => esc_html__('This vehicle has just been booked for the selected dates.', 'mhm-rentiva') ));
		}

		if (! is_int($creation_result) || $creation_result <= 0) {
			wp_send_json_error(array( 'message' => esc_html__('Booking could not be created.', 'mhm-rentiva') ));
		}

		$booking_id = $creation_result;

		// Saved, so name any closed day it reaches on the edit screen the
		// operator is sent to next.
		wp_cache_delete($vehicle_id, 'post_meta');
		BookingMeta::queue_blocked_day_notice($booking_id, BookingConflicts::blocked_days_in($vehicle_id, $start_ts, $end_ts));

		// Save manual booking type
		update_post_meta($booking_id, '_mhmrentiva_booking_type', 'manual');

		// Save deposit amount (if deposit payment)
		if ($payment_type === 'deposit') {
			// Use already calculated deposit amount
			if (isset($deposit_result['deposit_amount'])) {
				update_post_meta($booking_id, '_mhmrentiva_deposit_amount', $deposit_result['deposit_amount']);
			}
		}

		// Booking History - "Booking created" note
		\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
			$booking_id,
			__('Booking created', 'mhm-rentiva'),
			'system'
		);
		update_post_meta($booking_id, '_mhmrentiva_booking_created', '1');
		if (is_wp_error($rule)) {
			RuleOverride::record($booking_id, $rule);
		}

		// The add-on rows, total and quantities, written by the same method the
		// checkout path reaches through the hook below. That hook receives the
		// post array here, which has no `selected_addons`, so this screen used
		// to store no rows at all.
		\MHMRentiva\Admin\Addons\AddonManager::save_booking_addons(
			$booking_id,
			array(
				'selected_addons'  => $selected_addons,
				'addon_quantities' => $selection->quantities(),
				'rental_days'      => $days,
			)
		);

		// Trigger email notifications
		do_action('mhmrentiva_booking_created', $booking_id, $booking_data);

		$message = esc_html__('Booking created successfully.', 'mhm-rentiva');
		if ($create_customer) {
			// The new account has a random password nobody knows:
			// core's own set-password e-mail goes to the customer -- 'user'
			// sends that one only, no admin copy. Sent once the booking exists,
			// so the customer is not invited to an account for a booking that
			// failed.
			wp_new_user_notification( (int) $customer->ID, null, 'user' );
			$message = esc_html__('Booking created successfully. The customer was sent an e-mail to set their password.', 'mhm-rentiva');
		}

		wp_send_json_success(
			array(
				'booking_id'   => $booking_id,
				'message'      => $message,
				'redirect_url' => get_edit_post_link($booking_id, 'raw'),
			)
		);
	}

	/**
	 * Format addon price with currency symbol and position
	 */
	private static function format_addon_price(float $price): string
	{
		// Canonical currency formatting (WC-aware symbol/position/separators).
		// Reading mhmrentiva_currency_position here pinned this to `right_space`
		// whenever that option was unset, which is its normal state.
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price($price, 2);
	}
}
