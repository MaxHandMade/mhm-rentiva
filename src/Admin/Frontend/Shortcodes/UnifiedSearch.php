<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unified search intentionally composes bounded vehicle filters and lookup queries.



use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Core\Assets\DatepickerAssets;
use MHMRentiva\Admin\Core\LocationContext;



/**
 * Unified Search Shortcode
 *
 * Rental vehicle search widget.
 *
 * @since 4.0.0
 */
final class UnifiedSearch extends AbstractShortcode {

	/** Renders inside the front-end standard's shell. */
	protected static bool $rvs_shell = true;

	/**
	 * @return string Shortcode tag.
	 */
	protected static function get_shortcode_tag(): string
	{
		return 'rentiva_unified_search';
	}

	/**
	 * @return string Path to template.
	 */
	protected static function get_template_path(): string
	{
		return 'shortcodes/unified-search';
	}

	/**
	 * Define default attributes.
	 */
	protected static function get_default_attributes(): array
	{
		return array(
			// Visibility controls (boolean as string for shortcode compatibility)
			'show_location_select'  => 'default',
			'show_time_select'      => 'default',
			'show_date_picker'      => 'default',
			'show_dropoff_location' => 'default',
			'location_required'     => 'default', // Whether pickup_location select is required
			'fields_required'       => 'default', // Whether date fields are required (false = browse all vehicles)

			// Where the form submits: a page id or a same-site URL; 'default' is the
			// search results page (see form_action()).
			'redirect_page'         => 'default',

			// Layout & Styling
			// 'horizontal' is the base layout; 'vertical' stacks the fields. A third
			// value, 'compact', was documented for years but never had a stylesheet
			// behind it, so it rendered as plain horizontal -- it is no longer offered.
			// A `layout` twin was removed: search_layout always won it on the
			// block and Elementor surfaces.
			'search_layout'         => 'horizontal', // 'horizontal', 'vertical'
			'class'                 => '',
		);
	}

	/**
	 * Prepare data for the template.
	 */
	protected static function prepare_template_data(array $atts): array
	{
		// One source for every customer surface: 0 rental locations = no
		// location UI, 1 = an info line instead of a select, 2+ = the select.
		$locations = LocationContext::rental_locations();
		$single    = LocationContext::single();

		$layout = ! empty($atts['search_layout']) ? (string) $atts['search_layout'] : 'horizontal';

		$fields_required = self::resolve_bool($atts['fields_required'], 'mhmrentiva_fields_required', true);

		return array(
			'locations'             => $locations,
			'wrapper_id'            => uniqid('rv_unified_'),
			'nonce'                 => wp_create_nonce('mhmrentiva_unified_search'),

			// Visibility controls
			// Never show a location select with nothing to choose: with no rental
			// location (Lite alone) or a single one the select is off whatever the
			// attribute says; the single one is named in an info line instead.
			'show_location_select'  => count($locations) > 1
				&& self::resolve_bool($atts['show_location_select'], 'mhmrentiva_enable_location_select', true),
			'pickup_where'          => null !== $single ? $single->name : '',
			'show_time_select'      => self::resolve_bool($atts['show_time_select'], 'mhmrentiva_enable_time_select', true),
			'show_date_picker'      => self::resolve_bool($atts['show_date_picker'], 'mhmrentiva_enable_date_picker', true),
			// Off unless a page asks for it: no booking, price or record reads a
			// drop-off location yet, so the field would promise what nothing does.
			'show_dropoff_location' => self::resolve_bool($atts['show_dropoff_location'], 'mhmrentiva_enable_dropoff', false),
			'location_required'     => self::resolve_bool($atts['location_required'], 'mhmrentiva_location_required', true),
			'fields_required'       => $fields_required,
			'values'                => self::values($fields_required),

			'form_action'           => self::form_action(self::resolve_default(self::page_id_or_empty($atts['redirect_page']), 'mhmrentiva_search_results_page')),
			'layout'                => $layout,
		);
	}

	/**
	 * What the strip opens on: the request's search (on the results page, or a
	 * link back to the strip), else -- when dates are required -- tomorrow 10:00
	 * to three days later (longer if the minimum rental is longer).
	 *
	 * @return array{pickup_date: string, return_date: string, pickup_time: string, pickup_location: string}
	 */
	public static function values(bool $default_dates = true): array
	{
		$read = static function (string $key, string $pattern): string {
			$value = get_query_var(SearchResults::query_var($key), '');
			$value = is_scalar($value) ? sanitize_text_field(wp_unslash( (string) $value)) : '';
			return 1 === preg_match($pattern, $value) ? $value : '';
		};

		// A date submitted without JavaScript is in the site's date format
		// (the visible field carries the name until the script runs).
		$date = static function (string $key): string {
			$value = get_query_var(SearchResults::query_var($key), '');
			return is_scalar($value) ? DatepickerAssets::parse_date(sanitize_text_field(wp_unslash( (string) $value))) : '';
		};

		$values = array(
			'pickup_date'     => $date('pickup_date'),
			'return_date'     => $date('return_date'),
			'pickup_time'     => $read('pickup_time', '/^([01]\d|2[0-3]):(00|30)$/'),
			'pickup_location' => $read('pickup_location', '/^\d+$/'),
		);
		if ('' === $values['pickup_time']) {
			$values['pickup_time'] = '10:00';
		}
		// A requested location counts only when there is a choice and it is a
		// rental location (0 or 1 location: ignored).
		if ('' !== $values['pickup_location']) {
			$values['pickup_location'] = array() !== LocationContext::effective_selected(array( $values['pickup_location'] ))
				? $values['pickup_location']
				: '';
		}

		if ($default_dates && '' === $values['pickup_date'] && '' === $values['return_date']) {
			$tomorrow              = ( new \DateTimeImmutable('now', wp_timezone()) )->modify('+1 day');
			// The site's "Default Rental Days" (Settings > Booking), the same
			// length the booking form and this strip's script use, never below
			// the minimum rental. It used to be a fixed 3 days here, so the strip
			// opened on 3 days whatever the site had set.
			$days                  = max(
				1,
				BookingForm::min_rental_days(),
				(int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_default_rental_days', 1)
			);
			$values['pickup_date'] = $tomorrow->format('Y-m-d');
			$values['return_date'] = $tomorrow->modify('+' . $days . ' days')->format('Y-m-d');
		}

		return $values;
	}

	/**
	 * The rental form's action URL for a resolved redirect_page value.
	 *
	 * A page id becomes that page's permalink when the page is published and
	 * public; a URL is kept only when it is on this site (wp_validate_redirect()).
	 * Anything else -- not set, another site, a missing or draft page -- keeps the
	 * search results page the form has always submitted to.
	 *
	 * @param mixed $redirect Resolved redirect_page (attribute, else global setting).
	 */
	private static function form_action(mixed $redirect): string
	{
		$fallback = \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_url('rentiva_search_results');
		$redirect = is_scalar($redirect) ? trim( (string) $redirect) : '';
		if ('' === $redirect) {
			return $fallback;
		}

		if (ctype_digit($redirect)) {
			// get_post(0) returns the global post: 0 is not a page id.
			$page = (int) $redirect > 0 ? get_post( (int) $redirect) : null;
			if ($page instanceof \WP_Post && 'publish' === $page->post_status && is_post_type_viewable($page->post_type)) {
				return (string) get_permalink($page);
			}
			return $fallback;
		}

		$url = wp_validate_redirect(esc_url_raw($redirect), '');
		return '' !== $url ? $url : $fallback;
	}

	/**
	 * A redirect_page attribute of 0 means "not set": it falls through to the
	 * global setting exactly like an empty value does.
	 *
	 * @param mixed $value Raw redirect_page attribute.
	 */
	private static function page_id_or_empty(mixed $value): mixed
	{
		if (is_scalar($value) && ctype_digit(trim( (string) $value)) && 0 === (int) $value) {
			return '';
		}
		return $value;
	}

	/**
	 * Enqueue specific assets.
	 */
	protected static function enqueue_assets(array $atts = array()): void
	{
		// The strip is the front-end standard's (rvs-search.css); the old
		// unified-search.css is not loaded any more.
		\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_search_styles();

		$search_deps = array( 'jquery', 'jquery-ui-datepicker' );

		wp_enqueue_script(
			'mhm-rentiva-unified-search',
			MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/unified-search.js',
			$search_deps,
			MHMRENTIVA_VERSION,
			true
		);

		// Ensure datepicker assets are loaded via centralized helper
		DatepickerAssets::enqueue();

		// Consolidate Localize script with combined data.
		wp_localize_script(
			'mhm-rentiva-unified-search',
			'mhmUnifiedSearch',
			array(
				'restUrl'   => get_rest_url(null, 'mhm-rentiva/v1/locations'),
				'restNonce' => \MHMRentiva\Frontend\RenderContext::script_nonce('wp_rest'),
				'settings'  => array(
					'minRentalDays'     => BookingForm::min_rental_days(),
					'defaultRentalDays' => (int) \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_default_rental_days', 1),
				),
			)
		);
	}

	/**
	 * Resolve attribute value: If 'default', fetch from Global Settings.
	 * Priority: Attribute > SettingsCore (if exists) > Fallback
	 */
	private static function resolve_default(mixed $value, string $global_key, mixed $fallback = null): mixed
	{
		// 1. Attribute Priority (if not 'default' and not empty)
		if ('default' !== $value && '' !== $value && null !== $value) {
			return $value;
		}

		// 2. SettingsCore Priority (if exists)
		if (\MHMRentiva\Admin\Settings\Core\SettingsCore::has($global_key)) {
			$global_val = \MHMRentiva\Admin\Settings\Core\SettingsCore::get($global_key);
			if (null !== $global_val && '' !== $global_val) {
				return $global_val;
			}
		}

		// 3. Fallback priority
		return $fallback;
	}

	/**
	 * Resolve boolean attribute with default fallback.
	 * Priority: Attribute > SettingsCore (if exists) > Fallback
	 */
	private static function resolve_bool(mixed $value, string $global_key, bool $default_val = false): bool
	{
		// 1. Attribute Priority (if not 'default' and not empty)
		if ('default' !== $value && '' !== $value && null !== $value) {
			return filter_var($value, FILTER_VALIDATE_BOOLEAN);
		}

		// 2. SettingsCore Priority (if exists)
		if (\MHMRentiva\Admin\Settings\Core\SettingsCore::has($global_key)) {
			$global_val = \MHMRentiva\Admin\Settings\Core\SettingsCore::get($global_key);
			if (null !== $global_val && '' !== $global_val) {
				return filter_var($global_val, FILTER_VALIDATE_BOOLEAN);
			}
		}

		// 3. Fallback priority
		return $default_val;
	}
}
