<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core;

if (! defined('ABSPATH')) {
	exit;
}








/**
 * Asset Manager - Manages CSS and JS files centrally
 */
final class AssetManager {

	/**
	 * Guard to prevent duplicate core script localization in same request.
	 */
	private static bool $core_scripts_localized = false;
	/**
	 * Guard to prevent duplicate admin global localization in same request.
	 */
	private static bool $admin_globals_localized = false;
	/**
	 * Guard to prevent duplicate REST nonce middleware injection in same request.
	 */
	private static bool $react_nonce_added = false;




	/**
	 * Core CSS files
	 */
	private static array $core_css = array(
		'mhm-rentiva-css-variables'         => array(
			'url'  => 'assets/css/core/css-variables.css',
			// Depends on the LOCALLY BUNDLED webfont (not a CDN) -- see
			// register_vendor_assets(). css-variables.css declares
			// --mhm-font-display as "Plus Jakarta Sans", so the face has to be
			// defined before this stylesheet's consumers render.
			'deps' => array( 'mhm-rentiva-fonts' ),
		),
		'mhm-rentiva-golden-ratio-contract' => array(
			'url'  => 'assets/css/core/golden-ratio-contract.css',
			'deps' => array( 'mhm-rentiva-css-variables' ),
		),
		'mhm-rentiva-core-css'              => array(
			'url'  => 'assets/css/core/core.css',
			'deps' => array( 'mhm-rentiva-css-variables', 'mhm-rentiva-golden-ratio-contract' ),
		),
		'mhm-rentiva-animations'            => array(
			'url'  => 'assets/css/core/animations.css',
			'deps' => array( 'mhm-rentiva-css-variables' ),
		),
		'mhm-rentiva-notifications'         => array(
			'url'  => 'assets/css/frontend/notifications.css',
			'deps' => array( 'mhm-rentiva-css-variables' ),
		),
		// Deliberately dependency-free: it must apply before anything renders,
		// and it targets wp-admin's own notice markup rather than ours, so
		// waiting on the design tokens would only delay it.
		'mhm-rentiva-notice-placement'      => array(
			'url'  => 'assets/css/admin/notice-placement.css',
			'deps' => array(),
		),
	);

	/**
	 * Core JS files
	 */
	private static array $core_js = array(
		'mhm-rentiva-core-js'       => array(
			'url'       => 'assets/js/core/core.js',
			'deps'      => array( 'jquery' ),
			'in_footer' => true,
		),
		'mhm-rentiva-utilities'     => array(
			'url'       => 'assets/js/core/utilities.js',
			'deps'      => array( 'jquery', 'mhm-rentiva-core-js' ),
			'in_footer' => true,
		),
		'mhm-rentiva-i18n'          => array(
			'url'       => 'assets/js/core/i18n.js',
			'deps'      => array( 'jquery', 'mhm-rentiva-core-js' ),
			'in_footer' => true,
		),
		'mhm-rentiva-performance'   => array(
			'url'       => 'assets/js/core/performance.js',
			'deps'      => array( 'jquery', 'mhm-rentiva-utilities' ),
			'in_footer' => true,
		),
		'mhm-rentiva-module-loader' => array(
			'url'       => 'assets/js/core/module-loader.js',
			'deps'      => array( 'jquery', 'mhm-rentiva-core-js' ),
			'in_footer' => true,
		),
	);

	/**
	 * Initialize Asset Manager
	 */
	public static function init(): void
	{
		add_action('wp_enqueue_scripts', array( self::class, 'enqueue_frontend_assets' ));
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_admin_assets' ));
		// Correct way to load assets specifically for the block editor (parent and iframe)
		add_action('enqueue_block_editor_assets', array( self::class, 'enqueue_editor_assets' ));

		// Register core styles FIRST, at an early `init` priority.
		//
		// This must beat every other `init`-time registration of the shared
		// handles (notably BlockRegistry::register_blocks()), because
		// WP_Dependencies::add() refuses to re-add an already-registered
		// handle: the FIRST registration wins and any later src/deps/version
		// are discarded SILENTLY. If something else registered
		// `mhm-css-variables` first with empty deps, the `mhm-rentiva-fonts`
		// dependency below would vanish without warning and the bundled
		// webfont would never load. See register_core_styles().
		add_action('init', array( self::class, 'register_core_styles' ), 1);

		// Between the last stylesheet to join the queue and core's own
		// wp_maybe_inline_styles(): both run at priority 1 of wp_head, in that order.
		add_action('wp_enqueue_scripts', array( self::class, 'offer_styles_for_inlining' ), PHP_INT_MAX);
		add_action('wp_footer', array( self::class, 'offer_styles_for_inlining' ), 0);

		// Register Vendor Assets
		add_action('init', array( self::class, 'register_vendor_assets' ));
		// Register Common Assets (Shared but not Global)
		add_action('init', array( self::class, 'register_common_assets' ));
	}

	/**
	 * Register the bundled webfont and the core stylesheets.
	 *
	 * This is the SINGLE canonical registration point for the shared core CSS
	 * handles. Nothing else in the plugin may call wp_register_style() for
	 * them -- other call sites must either call this method (it is idempotent
	 * and safe to call repeatedly) or simply enqueue the handle by name.
	 *
	 * Why this is centralised: several call sites enqueue `mhm-css-variables`
	 * by handle alone (BlockRegistry::enqueue_block_assets(),
	 * DatepickerAssets, shortcode deps). They all inherit whatever deps the
	 * first registration declared, so the `mhm-rentiva-fonts` dependency has
	 * to be attached exactly once, as early as possible.
	 *
	 * Runs on `init` priority 1 (see init()) and is additionally called
	 * directly by the other former registration sites, so the correct deps
	 * win regardless of hook ordering.
	 */
	public static function register_core_styles(): void
	{
		// Plus Jakarta Sans -- bundled locally, NOT loaded from Google Fonts.
		//
		// This stylesheet used to be loaded from a font CDN, which meant every
		// front-end page load sent the visitor's IP address to a third party --
		// the same privacy defect as the geolocation lookups that were removed
		// alongside it. Shipping the woff2 files inside the plugin restores the
		// designed typography with zero third-party requests, which is what
		// readme.txt promises ("Every asset it loads, including its webfont, is
		// served from your own site").
		//
		// Registered as a dependency of `mhm-css-variables` (see $core_css),
		// because that stylesheet declares --mhm-font-display as
		// "Plus Jakarta Sans". The @font-face rules reference the woff2 files
		// by relative URL, so they resolve against this stylesheet's own
		// directory.
		if (! wp_style_is('mhm-rentiva-fonts', 'registered')) {
			wp_register_style(
				'mhm-rentiva-fonts',
				MHMRENTIVA_PLUGIN_URL . 'assets/vendor/fonts/plus-jakarta-sans.css',
				array(),
				self::get_file_version('assets/vendor/fonts/plus-jakarta-sans.css')
			);
		}

		foreach (self::$core_css as $handle => $asset) {
			if (wp_style_is($handle, 'registered')) {
				continue;
			}

			wp_register_style(
				$handle,
				self::get_asset_url($asset['url']),
				$asset['deps'],
				self::get_file_version($asset['url'])
			);
		}

		self::register_rvs_styles();
	}

	/**
	 * The front-end standard (`rvs-` layer): tokens -> shell -> primitives.
	 *
	 * Registered, not enqueued: a shortcode that renders inside `.rvs-shell`
	 * enqueues the chain through enqueue_rvs_styles(); nothing else on the page
	 * is touched. Tokens are scoped to `.rvs-shell`, so the admin and the
	 * older `.rv-*` surfaces never see them.
	 */
	private static function register_rvs_styles(): void
	{
		// Literal handles, one call each: the style-token gate reads registrations
		// by their literal handle and dependency list.
		if (! wp_style_is('mhm-rentiva-rvs-tokens', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-tokens', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-tokens.css', array( 'mhm-rentiva-fonts' ), self::get_file_version('assets/css/rvs/rvs-tokens.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-shell', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-shell', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-shell.css', array( 'mhm-rentiva-rvs-tokens' ), self::get_file_version('assets/css/rvs/rvs-shell.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-primitives', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-primitives', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-primitives.css', array( 'mhm-rentiva-rvs-shell' ), self::get_file_version('assets/css/rvs/rvs-primitives.css'));
		}
		// The datepicker popup's rvs skin: every customer date field wears it
		// (search strip, vehicle page, booking form), so their sheets depend on it.
		if (! wp_style_is('mhm-rentiva-rvs-datepicker', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-datepicker', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-datepicker.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-datepicker.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-card', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-card', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-card.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-card.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-results', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-results', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-results.css', array( 'mhm-rentiva-rvs-card' ), self::get_file_version('assets/css/rvs/rvs-results.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-search', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-search', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-search.css', array( 'mhm-rentiva-rvs-primitives', 'mhm-rentiva-rvs-datepicker' ), self::get_file_version('assets/css/rvs/rvs-search.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-calendar', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-calendar', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-calendar.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-calendar.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-breakdown', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-breakdown', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-breakdown.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-breakdown.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-forms', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-forms', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-forms.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-forms.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-data', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-data', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-data.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-data.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-booking', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-booking', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-booking.css', array( 'mhm-rentiva-rvs-forms', 'mhm-rentiva-rvs-breakdown', 'mhm-rentiva-rvs-card', 'mhm-rentiva-rvs-datepicker' ), self::get_file_version('assets/css/frontend/rvs-booking.css'));
		}
		// WooCommerce's cart, checkout, thank-you and order-pay pages: on
		// the journey's styles, which bring the form primitives and the breakdown.
		if (! wp_style_is('mhm-rentiva-rvs-checkout', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-checkout', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-checkout.css', array( 'mhm-rentiva-rvs-booking' ), self::get_file_version('assets/css/frontend/rvs-checkout.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-overlay', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-overlay', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-overlay.css', array( 'mhm-rentiva-rvs-primitives' ), self::get_file_version('assets/css/rvs/rvs-overlay.css'));
		}
		// My Account. The navigation and page layout layer stands alone:
		// WooCommerce's own endpoints load only it (AccountSurface::WC).
		if (! wp_style_is('mhm-rentiva-rvs-account-nav', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-account-nav', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-account-nav.css', array( 'mhm-rentiva-rvs-shell' ), self::get_file_version('assets/css/frontend/rvs-account-nav.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-account', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-account', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-account.css', array( 'mhm-rentiva-rvs-account-nav', 'mhm-rentiva-rvs-data', 'mhm-rentiva-rvs-forms', 'mhm-rentiva-rvs-overlay', 'mhm-rentiva-rvs-breakdown' ), self::get_file_version('assets/css/frontend/rvs-account.css'));
		}
		// The printable booking summary (BookingSummaryPage): its own document, so
		// its handles are printed directly (print_rvs_summary_styles()).
		if (! wp_style_is('mhm-rentiva-rvs-summary', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-summary', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-summary.css', array( 'mhm-rentiva-rvs-data', 'mhm-rentiva-rvs-breakdown' ), self::get_file_version('assets/css/frontend/rvs-summary.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-vehicle', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-vehicle', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-vehicle.css', array( 'mhm-rentiva-rvs-card', 'mhm-rentiva-rvs-calendar', 'mhm-rentiva-rvs-breakdown', 'mhm-rentiva-rvs-overlay', 'mhm-rentiva-rvs-datepicker', 'mhm-rentiva-rvs-reviews' ), self::get_file_version('assets/css/rvs/rvs-vehicle.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-availability', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-availability', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-availability.css', array( 'mhm-rentiva-rvs-card', 'mhm-rentiva-rvs-calendar', 'mhm-rentiva-rvs-overlay' ), self::get_file_version('assets/css/frontend/rvs-availability.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-comparison', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-comparison', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-comparison.css', array( 'mhm-rentiva-rvs-card' ), self::get_file_version('assets/css/frontend/rvs-comparison.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-contact', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-contact', MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/rvs-contact.css', array( 'mhm-rentiva-rvs-forms' ), self::get_file_version('assets/css/frontend/rvs-contact.css'));
		}
		if (! wp_style_is('mhm-rentiva-rvs-reviews', 'registered')) {
			wp_register_style('mhm-rentiva-rvs-reviews', MHMRENTIVA_PLUGIN_URL . 'assets/css/rvs/rvs-reviews.css', array( 'mhm-rentiva-rvs-forms', 'mhm-rentiva-rvs-data', 'mhm-rentiva-rvs-overlay' ), self::get_file_version('assets/css/rvs/rvs-reviews.css'));
		}
		if (! wp_script_is('mhm-rentiva-rvs-dialog', 'registered')) {
			wp_register_script('mhm-rentiva-rvs-dialog', MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/rvs-dialog.js', array(), self::get_file_version('assets/js/frontend/rvs-dialog.js'), true);
		}
		if (! wp_script_is('mhm-rentiva-rvs-tabs', 'registered')) {
			wp_register_script('mhm-rentiva-rvs-tabs', MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/rvs-tabs.js', array(), self::get_file_version('assets/js/frontend/rvs-tabs.js'), true);
			wp_localize_script('mhm-rentiva-rvs-tabs', 'mhmRentivaRvsTabs', array( 'more' => _x('More', 'button that opens the rest of a row of tabs', 'mhm-rentiva') ));
		}
		if (! wp_script_is('mhm-rentiva-rvs-stepper', 'registered')) {
			wp_register_script('mhm-rentiva-rvs-stepper', MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/rvs-stepper.js', array(), self::get_file_version('assets/js/frontend/rvs-stepper.js'), true);
		}
		if (! wp_script_is('mhm-rentiva-vehicle-rating-form', 'registered')) {
			wp_register_script('mhm-rentiva-vehicle-rating-form', MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/vehicle-rating-form.js', array( 'mhm-rentiva-rvs-dialog' ), self::get_file_version('assets/js/frontend/vehicle-rating-form.js'), true);
		}
		// Which calendar days a customer may pick: one rule for the booking form
		// and the vehicle page's booking card (6.6.2).
		if (! wp_script_is('mhm-rentiva-day-rule', 'registered')) {
			wp_register_script('mhm-rentiva-day-rule', MHMRENTIVA_PLUGIN_URL . 'assets/js/core/day-rule.js', array(), self::get_file_version('assets/js/core/day-rule.js'), true);
		}
		if (! wp_script_is('mhm-rentiva-rvs-vehicle-js', 'registered')) {
			wp_register_script('mhm-rentiva-rvs-vehicle-js', MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/rvs-vehicle.js', array( 'jquery', 'mhm-rentiva-rvs-dialog', 'mhm-rentiva-vehicle-interactions', 'mhm-rentiva-day-rule' ), self::get_file_version('assets/js/frontend/rvs-vehicle.js'), true);
		}
	}

	/**
	 * Enqueue the whole `rvs-` chain (the last link pulls in the others).
	 */
	public static function enqueue_rvs_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-primitives');
	}

	/**
	 * The vehicle card on top of the `rvs-` chain.
	 */
	public static function enqueue_rvs_card_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-card');
	}

	/**
	 * The search results page (filters, header, drawer, band) on top of the card.
	 */
	public static function enqueue_rvs_results_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-results');
	}

	/**
	 * The search strip on top of the `rvs-` chain.
	 */
	public static function enqueue_rvs_search_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-search');
	}

	/**
	 * The data primitives (table, status tag, rows, timeline) on top of the `rvs-` chain.
	 */
	public static function enqueue_rvs_data_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-data');
	}

	/**
	 * The month calendar (RvsCalendar) on top of the `rvs-` chain.
	 */
	public static function enqueue_rvs_calendar_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-calendar');
	}

	/**
	 * The availability calendar page: the calendar, the empty state and the vehicle dialog.
	 */
	public static function enqueue_rvs_availability_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-availability');
	}

	/**
	 * The vehicle comparison: its table, and the card it can be laid out in.
	 */
	public static function enqueue_rvs_comparison_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-comparison');
	}

	/**
	 * The contact form: its layout on top of the form primitives.
	 */
	public static function enqueue_rvs_contact_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-contact');
	}

	/**
	 * The review component: summary, card, rating form, on the form primitives.
	 */
	public static function enqueue_rvs_reviews_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-reviews');
	}

	/**
	 * The price breakdown (RvsBreakdown) on top of the `rvs-` chain.
	 */
	public static function enqueue_rvs_breakdown_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-breakdown');
	}

	/**
	 * The form primitives (option card, quantity stepper, journey steps) and the
	 * stepper's script (rvs-stepper.js).
	 */
	public static function enqueue_rvs_forms(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-forms');
		wp_enqueue_script('mhm-rentiva-rvs-stepper');
	}

	/**
	 * The booking form (rvs-booking.css) on top of the form primitives and the
	 * breakdown, plus the stepper's script.
	 */
	public static function enqueue_rvs_booking(): void
	{
		self::enqueue_rvs_forms();
		wp_enqueue_style('mhm-rentiva-rvs-booking');
	}

	/**
	 * The checkout and thank-you journey (step bar and summary, the journey
	 * section of rvs-booking.css): styles only, no stepper script.
	 */
	public static function enqueue_rvs_journey(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-booking');
	}

	/**
	 * WooCommerce's pages around a booking (rvs-checkout.css): the whole page
	 * under `body.rvs-rental`, Rentiva's own parts on a mixed or transfer cart.
	 */
	public static function enqueue_rvs_checkout(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-checkout');
	}

	/**
	 * The vehicle page on top of the card, calendar, breakdown and dialog styles.
	 */
	public static function enqueue_rvs_vehicle_styles(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-vehicle');
	}

	/**
	 * The shared modal dialog: its script (rvs-dialog.js) and the dialog shell styles.
	 */
	public static function enqueue_rvs_dialog(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-overlay');
		wp_enqueue_script('mhm-rentiva-rvs-dialog');
	}

	/**
	 * The My Account page shell and navigation layer (rvs-account-nav.css) on
	 * top of the tokens and the shell, and the script that moves the tabs that
	 * do not fit into "More". Alone on WooCommerce's own endpoints.
	 */
	public static function enqueue_rvs_account_nav(): void
	{
		self::register_core_styles();
		wp_enqueue_style('mhm-rentiva-rvs-account-nav');
		wp_enqueue_script('mhm-rentiva-rvs-tabs');
	}

	/**
	 * Lite's redesigned My Account screens: data and form primitives, the
	 * price breakdown (booking detail), the dialog (styles and rvs-dialog.js)
	 * and rvs-account.css, which pulls in the navigation layer.
	 */
	public static function enqueue_rvs_account(): void
	{
		self::enqueue_rvs_dialog();
		wp_enqueue_style('mhm-rentiva-rvs-account');
		wp_enqueue_script('mhm-rentiva-rvs-tabs');
	}

	/**
	 * Print the printable booking summary's own styles (and what they depend
	 * on) into the document's <head>: no wp_head, so nothing else of the theme
	 * or of other plugins is printed.
	 */
	public static function print_rvs_summary_styles(): void
	{
		self::register_core_styles();
		wp_print_styles(array( 'mhm-rentiva-rvs-summary' ));
	}

	/**
	 * Register Third-Party Vendor Assets
	 */
	public static function register_vendor_assets(): void
	{
		// Swiper JS
		if (! wp_script_is('mhm-rentiva-swiper', 'registered')) {
			wp_register_script(
				'mhm-rentiva-swiper',
				MHMRENTIVA_PLUGIN_URL . 'assets/vendor/swiper-bundle.min.js',
				array(),
				'14.1.0',
				true
			);
		}

		// Swiper CSS
		if (! wp_style_is('mhm-rentiva-swiper-css', 'registered')) {
			wp_register_style(
				'mhm-rentiva-swiper-css',
				MHMRENTIVA_PLUGIN_URL . 'assets/vendor/swiper-bundle.min.css',
				array(),
				'14.1.0'
			);
		}
		// The bundled Plus Jakarta Sans webfont is registered by
		// register_core_styles(), which owns every shared core handle.
	}

	/**
	 * Register Common Assets (Shared but not Global)
	 * These are registered so they can be added as dependencies, but not enqueued globally.
	 */
	public static function register_common_assets(): void
	{
		// Vehicle Card CSS
		if (! wp_style_is('mhm-rentiva-vehicle-card-css', 'registered')) {
			wp_register_style(
				'mhm-rentiva-vehicle-card-css',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/core/vehicle-card.css',
				array( 'mhm-rentiva-css-variables', 'mhm-rentiva-core-css' ),
				self::get_file_version('assets/css/core/vehicle-card.css')
			);
		}

		// Datepicker Custom CSS
		if (! wp_style_is('mhm-rentiva-datepicker-custom', 'registered')) {
			wp_register_style(
				'mhm-rentiva-datepicker-custom',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/datepicker-custom.css',
				array( 'mhm-rentiva-css-variables' ),
				self::get_file_version('assets/css/frontend/datepicker-custom.css')
			);
		}

		// mhm-core-js must be registered before mhm-vehicle-interactions (WP 6.9.1 strict dep check).
		if (! wp_script_is('mhm-rentiva-core-js', 'registered')) {
			wp_register_script(
				'mhm-rentiva-core-js',
				self::get_asset_url('assets/js/core/core.js'),
				array( 'jquery' ),
				self::get_file_version('assets/js/core/core.js'),
				true
			);
		}

		// Vehicle Interactions JS (Favorites & Compare)
		if (! wp_script_is('mhm-rentiva-vehicle-interactions', 'registered')) {
			wp_register_script(
				'mhm-rentiva-vehicle-interactions',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/vehicle-interactions.js',
				array( 'jquery', 'mhm-rentiva-core-js', 'mhm-rentiva-toast' ),
				self::get_file_version('assets/js/frontend/vehicle-interactions.js'),
				true
			);
		}

		// Centralized Toast System
		if (! wp_script_is('mhm-rentiva-toast', 'registered')) {
			wp_register_script(
				'mhm-rentiva-toast',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/toast.js',
				array(),
				self::get_file_version('assets/js/frontend/toast.js'),
				true
			);
		}
	}

	/**
	 * Load frontend assets
	 * Note: Frontend shortcode assets are now handled by AbstractShortcode
	 */
	public static function enqueue_frontend_assets(): void
	{
		// Conditional Loading: Only load if necessary
		if (! self::should_load_assets()) {
			return;
		}

		// Load core CSS files
		self::enqueue_core_css();

		// Load core JS files
		self::enqueue_core_js();

		// Only load non-shortcode frontend assets
		self::enqueue_frontend_specific_assets();

		// Enqueue Vehicle Interactions (Favorites & Compare)
		self::enqueue_vehicle_interactions();
	}

	/**
	 * Enqueue vehicle-interactions.js and localize its ONE mhmrentiva_vars payload.
	 *
	 * This is the single definition of that payload. It used to live inline in
	 * enqueue_frontend_assets() alone, which runs only when should_load_assets()
	 * says yes -- and that check reads $post->post_content for '[rentiva_' or a
	 * registered block comment. An Elementor-built page stores its content in the
	 * _elementor_data postmeta, so the check returned false and the whole payload
	 * was skipped. vehicle-interactions.js still loaded on such pages, because
	 * four shortcodes name it in their JS dependencies; its init() then found
	 * mhmrentiva_vars undefined and bound no handlers at all, and every favourite
	 * and compare button on the page was silently dead.
	 *
	 * SearchResults used to paper over its own case with a SECOND, shorter
	 * wp_localize_script() of the same variable that carried no 'i18n' key, which
	 * turned the silent failure into `Cannot read properties of undefined
	 * (reading 'adding_compare')`. That copy is gone: every caller now routes
	 * through here, so the strings cannot drift out of one of them again.
	 *
	 * Idempotent -- safe to call from every site that pulls the script in, in any
	 * order, however many shortcodes render on one page. The guard reads the
	 * handle's own attached data rather than a private static flag, so it cannot
	 * fall out of step with reality: deregistering the handle (which drops that
	 * data) genuinely re-arms it, which is what both a fresh request and a fresh
	 * test case want.
	 */
	public static function enqueue_vehicle_interactions(): void
	{
		if (! wp_script_is('mhm-rentiva-vehicle-interactions', 'registered')) {
			return;
		}

		$attached = wp_scripts()->get_data('mhm-rentiva-vehicle-interactions', 'data');
		if (is_string($attached) && strpos($attached, 'mhmrentiva_vars') !== false) {
			// Already localized this request. wp_localize_script() CONCATENATES
			// rather than replaces, so calling it twice would emit two `var
			// mhmrentiva_vars = ...` statements and leave the winner up to
			// source order -- exactly the failure mode this method exists to end.
			wp_enqueue_script('mhm-rentiva-vehicle-interactions');
			return;
		}

		wp_enqueue_script('mhm-rentiva-vehicle-interactions');
		wp_localize_script(
			'mhm-rentiva-vehicle-interactions',
			'mhmrentiva_vars',
			array(
				'ajax_url'           => admin_url('admin-ajax.php'),
				'nonce'              => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_toggle_favorite'), // Fallback generic
				'fav_nonce'          => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_toggle_favorite'),
				'compare_nonce'      => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_toggle_compare'),
				'compare_page_url'   => \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_url('rentiva_vehicle_comparison'),
				'favorites_page_url' => \MHMRentiva\Admin\Core\ShortcodeUrlManager::get_page_url('rentiva_my_favorites'),
				// The rental window's query vars: the script adds them to the comparison links.
				'forward_keys'       => array_map(
					array( \MHMRentiva\Admin\Frontend\Shortcodes\SearchResults::class, 'query_var' ),
					\MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks::FORWARD_KEYS
				),
				'i18n'               => array(
					'add_favorite'         => __('Add to Favorites', 'mhm-rentiva'),
					'remove_favorite'      => __('Remove from Favorites', 'mhm-rentiva'),
					'adding_favorite'      => __('Adding to favorites...', 'mhm-rentiva'),
					'removing_favorite'    => __('Removing from favorites...', 'mhm-rentiva'),
					'added_favorite'       => __('Added to favorites.', 'mhm-rentiva'),
					'removed_favorite'     => __('Removed from favorites.', 'mhm-rentiva'),
					'add_compare'          => __('Compare', 'mhm-rentiva'),
					'remove_compare'       => __('Remove Compare', 'mhm-rentiva'),
					'adding_compare'       => __('Adding to comparison...', 'mhm-rentiva'),
					'removing_compare'     => __('Removing from comparison...', 'mhm-rentiva'),
					'added_to_compare'     => __('Added to comparison.', 'mhm-rentiva'),
					'removed_from_compare' => __('Removed from comparison.', 'mhm-rentiva'),
					/* translators: %d: maximum number of vehicles allowed in compare list. */
					'max_compare'          => __('You can compare up to %d vehicles', 'mhm-rentiva'),
					'view_comparison'      => __('View comparison', 'mhm-rentiva'),
					'go_to_favorites'      => __('Go to My Favorites', 'mhm-rentiva'),
					'add_one_more'         => __('Add one more vehicle to compare', 'mhm-rentiva'),
					'need_at_least_two'    => __('Comparison needs at least 2 vehicles', 'mhm-rentiva'),
					'compare_page_missing' => __('Comparison page not configured', 'mhm-rentiva'),
					'error'                => __('Something went wrong. Please try again.', 'mhm-rentiva'),
					'network_error'        => __('Could not reach the site. Please try again.', 'mhm-rentiva'),
				),
			)
		);
	}

	/**
	 * Load block editor assets
	 */
	public static function enqueue_editor_assets(): void
	{
		self::enqueue_core_css();
	}

	/**
	 * Load admin assets
	 */
	public static function enqueue_admin_assets(): void
	{
		// Only load on Rentiva admin pages — no need to pollute other admin screens.
		if ( ! self::is_rentiva_admin_page() ) {
			return;
		}

		// Load core CSS files
		self::enqueue_core_css();

		// Load core JS files
		self::enqueue_core_js();

		// Admin-specific assets
		self::enqueue_admin_specific_assets();
	}

	/**
	 * Detect whether the current admin page belongs to this plugin.
	 *
	 * Public for admin notices that show only on Rentiva screens (CheckoutJourney).
	 */
	public static function is_rentiva_admin_page(): bool
	{
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		// Plugin's custom post types that don't carry the 'mhm' prefix in their slug.
		$plugin_post_types = array( 'mhmrentiva_vehicle', 'mhmrentiva_booking', 'mhmrentiva_addon' );

		// The migration map asks for the bare 'mhm' probe to become 'mhmrentiva'
		// by hand. Done, but NOT as a straight substitution -- that would have
		// broken this check.
		//
		// Screen ids mix both conventions: menu pages carry the HYPHENATED plugin
		// slug ('toplevel_page_mhm-rentiva', 'mhm-rentiva_page_mhm-rentiva-settings')
		// while post-type screens carry the UNDERSCORED post type
		// ('edit-mhmrentiva_vehicle'). 'mhm' matched both only by being short
		// enough to be meaningless; 'mhmrentiva' alone matches the second family
		// and none of the first, so every settings screen would silently stop
		// loading its assets. Both spellings are tested explicitly instead, which
		// removes the three-letter token without narrowing what the probe sees.
		return (
			str_contains( $screen->id, 'mhmrentiva' ) ||
			str_contains( $screen->id, 'mhm-rentiva' ) ||
			str_contains( $screen->post_type ?? '', 'mhmrentiva' ) ||
			in_array( $screen->post_type ?? '', $plugin_post_types, true )
		);
	}

	/**
	 * Tell WordPress where our queued stylesheets are on disk.
	 *
	 * A vehicle page used to wait for about twenty of our stylesheets, one request
	 * each. Core prints the smallest queued styles inside the page, up to its own
	 * size limit (`styles_inline_size_limit`), but only those that name their file.
	 * Everything else stays core's decision: which ones, how many, and the filter
	 * that turns it off.
	 */
	public static function offer_styles_for_inlining(): void
	{
		$styles = wp_styles();
		$todo   = $styles->queue;
		$seen   = array();

		while (array() !== $todo) {
			$handle = array_shift($todo);
			if (isset($seen[ $handle ]) || ! isset($styles->registered[ $handle ])) {
				continue;
			}
			$seen[ $handle ] = true;
			$todo            = array_merge($todo, $styles->registered[ $handle ]->deps);

			$src = $styles->registered[ $handle ]->src;
			if (! is_string($src) || 0 !== strpos($src, MHMRENTIVA_PLUGIN_URL) || $styles->get_data($handle, 'path')) {
				continue;
			}

			$path = MHMRENTIVA_PLUGIN_DIR . strtok(substr($src, strlen(MHMRENTIVA_PLUGIN_URL)), '?');
			if (is_readable($path)) {
				wp_style_add_data($handle, 'path', $path);
				// Core looks at the queue only. These are printed anyway, as something's
				// dependency and in that place; the queue just makes them visible to it.
				wp_enqueue_style($handle);
			}
		}
	}

	/**
	 * Load core CSS files
	 */
	public static function enqueue_core_css(): void
	{
		// Make sure the handles exist even if `init` never ran (direct calls,
		// unit tests). Idempotent.
		self::register_core_styles();

		// Enqueue BY HANDLE ONLY. Passing $src/$deps here would be a lie: the
		// handles are already registered by this point, and
		// WP_Dependencies::add() silently ignores the arguments for an
		// existing handle -- which is exactly how the `mhm-rentiva-fonts`
		// dependency was previously lost.
		foreach (array_keys(self::$core_css) as $handle) {
			// It styles wp-admin's own notices; a visitor's page has none.
			if ('mhm-rentiva-notice-placement' === $handle && ! is_admin()) {
				continue;
			}
			wp_enqueue_style($handle);
		}
	}

	/**
	 * Load core JS files
	 */
	public static function enqueue_core_js(): void
	{
		foreach (self::$core_js as $handle => $asset) {
			wp_enqueue_script(
				$handle,
				self::get_asset_url($asset['url']),
				$asset['deps'],
				self::get_file_version($asset['url']),
				$asset['in_footer'] ?? true
			);
		}

		// Localize JavaScript configuration
		self::localize_scripts();
	}

	/**
	 * Enqueue one ui-core kit stylesheet for a surface.
	 *
	 * Guarded because the function was born in ui-core 0.11.0: on a site where an
	 * older sibling plugin ships the winning copy, the loader serves 0.10.x and the
	 * function does not exist. An unstyled card is readable; a fatal is not.
	 *
	 * @param string $surface 'admin' or 'front'.
	 * @return string The enqueued handle, or '' when no stylesheet could be loaded.
	 */
	public static function enqueue_kit( string $surface ): string {
		if ( ! function_exists( 'mhmuicore_enqueue_kit' ) ) {
			return '';
		}

		$handle = mhmuicore_enqueue_kit( $surface, MHMRENTIVA_PLUGIN_PATH . 'vendor/mhm/ui-core' );

		if ( '' !== $handle && 'admin' === $surface ) {
			wp_add_inline_style( $handle, self::STRIP_RHYTHM_CSS );
		}

		return $handle;
	}

	/**
	 * The KPI strip's vertical rhythm, owned here rather than by the package.
	 *
	 * Version 0.14.0 of the package moved the strip's rhythm from the component
	 * to the page shell
	 * (`.mhmui-admin-page > * + :is( .mhmui-stats-grid, ... )`). That rule
	 * needs the grid to be a DIRECT child of the shell AND to have a preceding
	 * element sibling. Measured 2026-09-21: of Rentiva's 15 affected strips,
	 * exactly two satisfy both -- three sit on core's `edit.php`, one in a
	 * dashboard postbox, and the rest are a level too deep or are the shell's
	 * first child. Owning the rule here also survives the field window where a
	 * site runs one plugin upgraded and the other not: the winning ui-core copy
	 * decides which package CSS loads, but this rule is ours either way.
	 *
	 * It targets the GRID, not the wrapper, at (0,2,0). While 0.13.1 is still
	 * installed the package's own `.mhmui-stats-grid { margin-top: 16px }` is
	 * live at (0,1,0); same element, higher specificity, so the two never add up
	 * and the measured value does not change across the upgrade.
	 */
	public const STRIP_RHYTHM_CSS = '.mhm-kpi-strip > .mhmui-stats-grid{margin-block-start:16px}';

	/**
	 * The kit's package-constant style handle for a surface, or '' when the
	 * winning ui-core copy predates the kit (0.10.x has no mhmuicore_kit_handle()).
	 *
	 * @param string $surface 'admin' or 'front'.
	 */
	public static function kit_handle( string $surface ): string {
		return function_exists( 'mhmuicore_kit_handle' ) ? mhmuicore_kit_handle( $surface ) : '';
	}

	/**
	 * Register -- but do not enqueue -- one kit stylesheet.
	 *
	 * For consumers that name the handle as a dependency and let someone else
	 * enqueue it (Elementor's get_style_depends(): Elementor enqueues a widget's
	 * dependencies BY HANDLE on wp_enqueue_scripts, so the handle must already be
	 * registered by then or WordPress drops it without a word).
	 *
	 * ui-core has no register-only entry point: mhmuicore_enqueue_kit() owns the
	 * source resolution (winning copy first, this plugin's own copy as the
	 * fallback root). Re-deriving that URL here would be a second copy of the
	 * rule, free to drift from the first. So this asks the package to enqueue --
	 * which registers -- and takes the handle back out of the queue. Registration
	 * survives wp_dequeue_style(). If the handle was already enqueued by someone
	 * else this request, it is left enqueued.
	 *
	 * Use for 'admin' / 'front' only: 'pro' also enqueues 'admin' as its own
	 * dependency, which this would leave behind.
	 *
	 * @param string $surface 'admin' or 'front'.
	 * @return string The registered handle, or '' when no stylesheet could be found.
	 */
	public static function register_kit( string $surface ): string {
		$handle = self::kit_handle( $surface );
		if ( '' === $handle ) {
			return '';
		}

		$was_enqueued = wp_style_is( $handle, 'enqueued' );
		$registered   = self::enqueue_kit( $surface );

		if ( '' !== $registered && ! $was_enqueued ) {
			wp_dequeue_style( $registered );
		}

		return $registered;
	}

	/**
	 * Directions the kit renders a delta line for, with their text marks.
	 * Mirrors MHMUiCore\Kit\StatCard::DIRECTION_MARKS, which the fallback below
	 * cannot read: it runs exactly when that class is not there.
	 */
	private const KIT_DIRECTION_MARKS = array(
		'up'   => "\u{2191}",
		'down' => "\u{2193}",
		'flat' => "\u{2192}",
	);

	/** Tones the kit accepts (MHMUiCore\Kit\StatCard::TONES). */
	private const KIT_TONES = array( 'success', 'warning', 'danger', 'info', 'neutral' );

	/**
	 * A row of KPI cards as HTML: the ui-core kit's when it is loaded, otherwise
	 * a plain readable rendering of the same card arrays.
	 *
	 * The kit renderer is born in ui-core 0.11.0. When an older copy wins the
	 * loader (a sibling plugin that requires bootstrap.php directly defines
	 * MHMUICORE_VERSION first and wins, see the package README), the function
	 * does not exist. The strip used to print NOTHING then -- while
	 * enqueue_kit()'s own docblock promised the cards stay "readable, merely
	 * unstyled". The fallback keeps that promise: the kit's class names and
	 * element shape (so kit CSS that loads later still applies, and the
	 * Add-ons screen's live counters still find `[data-stat] .mhmui-stat-card__value`),
	 * every string esc_html()'d, no icon and no inline style.
	 *
	 * The return value is NOT an escaping function as far as WPCS and WP.org's
	 * Plugin Check are concerned (a static method cannot be declared one), so
	 * every caller echoes it through wp_kses_post(). Both renderings survive
	 * wp_kses_post() byte for byte -- pinned by KitStatsGridHtmlTest.
	 *
	 * @param array<int|string, mixed> $cards     StatCard prop arrays (label, value,
	 *                                            icon?, tone?, sub?, delta?, emphasis?, data?).
	 * @param int                      $columns   Column ceiling for the kit grid.
	 * @param bool                     $allow_kit False forces the fallback. Exists so
	 *                                            the fallback branch is testable: a
	 *                                            defined function cannot be undefined
	 *                                            inside one PHP process.
	 * @param bool|null                $kit_resolves_concepts Override for whether the
	 *                                            WINNING kit copy understands concept
	 *                                            names; null measures it. Exists for
	 *                                            the same reason $allow_kit does: a
	 *                                            loaded class cannot be unloaded
	 *                                            inside one PHP process.
	 * @return string HTML, every dynamic value escaped.
	 */
	public static function stats_grid_html( array $cards, int $columns, bool $allow_kit = true, ?bool $kit_resolves_concepts = null ): string {
		if ( $allow_kit && function_exists( 'mhmuicore_stats_grid_html' ) ) {
			$resolves = $kit_resolves_concepts ?? class_exists( '\MHMUiCore\Kit\Icons' );

			return mhmuicore_stats_grid_html( $resolves ? $cards : self::legacy_icon_cards( $cards ), $columns );
		}

		$html = '<div class="mhmui-stats-grid">';
		foreach ( $cards as $card ) {
			if ( is_array( $card ) ) {
				$html .= self::fallback_stat_card_html( $card );
			}
		}

		return $html . '</div>';
	}

	/**
	 * Resolve concept names to Dashicon suffixes ourselves, for a winning kit
	 * copy that cannot.
	 *
	 * 🔴 WHEN THIS RUNS AND WHY IT IS NOT DEAD CODE. ui-core boots the HIGHEST
	 * registered copy across every plugin on the site, so a sibling MHM plugin
	 * bundling 0.11-0.13 can win over Rentiva's own 0.14. Those copies have no
	 * `Kit\Icons`: their StatCard concatenates `'dashicons dashicons-' . $icon`
	 * verbatim. Since the call sites now write `revenue` where they used to
	 * write `money-alt`, such a copy would print `dashicons-revenue` -- a class
	 * no stylesheet defines -- and every PHP KPI card would lose its icon, with
	 * no error, no console warning, and every CI gate green.
	 *
	 * A value that is not a concept (`yes`, a plain Dashicon suffix the CI gate
	 * reports as unknown and allows) passes through untouched: the legacy kit
	 * handles those exactly as it always did.
	 *
	 * @param array<int|string, mixed> $cards StatCard prop arrays.
	 * @return array<int|string, mixed> The same cards, concepts resolved.
	 */
	private static function legacy_icon_cards( array $cards ): array {
		foreach ( $cards as $index => $card ) {
			if ( ! is_array( $card ) || ! isset( $card['icon'] ) || ! is_string( $card['icon'] ) ) {
				continue;
			}

			if ( isset( IconConcepts::LEGACY_SUFFIX[ $card['icon'] ] ) ) {
				$cards[ $index ]['icon'] = IconConcepts::LEGACY_SUFFIX[ $card['icon'] ];
			}
		}

		return $cards;
	}

	/**
	 * One card of the fallback rendering. Same element shape and class set as
	 * MHMUiCore\Kit\StatCard::render_html(), minus the dashicon.
	 *
	 * @param array<string, mixed> $card Card props.
	 */
	private static function fallback_stat_card_html( array $card ): string {
		$classes = array( 'mhmui-stat-card' );

		$tone = self::fallback_text( $card['tone'] ?? '' );
		if ( in_array( $tone, self::KIT_TONES, true ) ) {
			$classes[] = 'mhmui-stat-card--' . $tone;
		}
		if ( true === ( $card['emphasis'] ?? false ) ) {
			$classes[] = 'mhmui-stat-card--emphasis';
		}

		$data = '';
		if ( isset( $card['data'] ) && is_array( $card['data'] ) ) {
			foreach ( $card['data'] as $key => $value ) {
				if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9-]{1,32}$/', $key )
					&& ( is_string( $value ) || is_int( $value ) || is_float( $value ) )
				) {
					$data .= ' data-' . $key . '="' . esc_attr( (string) $value ) . '"';
				}
			}
		}

		$line  = '';
		$delta = $card['delta'] ?? null;
		if ( is_array( $delta ) && isset( self::KIT_DIRECTION_MARKS[ self::fallback_text( $delta['direction'] ?? '' ) ] ) ) {
			$direction = self::fallback_text( $delta['direction'] );
			$label     = self::fallback_text( $delta['label'] ?? '' );
			$line      = '<p class="' . esc_attr( 'mhmui-stat-card__delta mhmui-stat-card__delta--' . $direction ) . '" data-direction="' . esc_attr( $direction ) . '">'
				. '<span class="mhmui-stat-card__delta-mark" aria-hidden="true">' . esc_html( self::KIT_DIRECTION_MARKS[ $direction ] ) . '</span>'
				. ( '' === $label ? '' : '<span class="mhmui-stat-card__delta-sr">' . esc_html( $label . ' ' ) . '</span>' )
				. esc_html( self::fallback_text( $delta['text'] ?? '' ) ) . '</p>';
		} else {
			$sub = self::fallback_text( $card['sub'] ?? '' );
			if ( '' !== $sub ) {
				$line = '<p class="mhmui-stat-card__sub">' . esc_html( $sub ) . '</p>';
			}
		}

		return '<div class="' . esc_attr( implode( ' ', $classes ) ) . '"' . $data . '>'
			. '<div class="mhmui-stat-card__body">'
			. '<p class="mhmui-stat-card__label">' . esc_html( self::fallback_text( $card['label'] ?? '' ) ) . '</p>'
			. '<p class="mhmui-stat-card__value">' . esc_html( self::fallback_text( $card['value'] ?? '' ) ) . '</p>'
			. $line
			. '</div></div>';
	}

	/**
	 * A string/int/float prop as a string; anything else (bool, array, null) as ''.
	 *
	 * @param mixed $value Anything.
	 */
	private static function fallback_text( $value ): string {
		return ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) ? (string) $value : '';
	}

	/**
	 * Load component JS file
	 *
	 * @param string $component - Component name
	 */
	public static function enqueue_component_js(string $component): void
	{
		$components = array(
			'vehicle-meta'       => array(
				'url'  => 'assets/js/components/vehicle-meta.js',
				'deps' => array( 'jquery', 'jquery-ui-sortable' ),
			),
			'vehicle-quick-edit' => array(
				'url'  => 'assets/js/components/vehicle-quick-edit.js',
				'deps' => array( 'jquery', 'inline-edit-post' ),
			),
		);

		if (isset($components[ $component ])) {
			$asset = $components[ $component ];
			wp_enqueue_script(
				'mhm-rentiva-' . $component,
				self::get_asset_url($asset['url']),
				$asset['deps'],
				self::get_file_version($asset['url']),
				true
			);

			// Component-specific localization
			self::localize_component_script($component);
		}
	}

	/**
	 * Localize component script
	 */
	private static function localize_component_script(string $component): void
	{
		switch ($component) {
			case 'vehicle-meta':
				wp_localize_script(
					'mhm-rentiva-vehicle-meta',
					'mhmVehicleMeta',
					array(
						// No ajaxUrl / nonce: the item order is saved with the
						// Update (hidden <grid>_order fields), not over AJAX.
						'strings' => array(
							'enterNewFeature'        => __('Enter new feature name:', 'mhm-rentiva'),
							'enterNewEquipment'      => __('Enter new equipment name:', 'mhm-rentiva'),
							'enterNewDetail'         => __('Enter new detail name:', 'mhm-rentiva'),
							'confirmRemoveFeature'   => __('Are you sure you want to remove this feature?', 'mhm-rentiva'),
							'confirmRemoveEquipment' => __('Are you sure you want to remove this equipment?', 'mhm-rentiva'),
							'enterValue'             => __('Enter value', 'mhm-rentiva'),
							'remove'                 => __('Remove', 'mhm-rentiva'),
							'available'              => __('Available', 'mhm-rentiva'),
							'notAvailable'           => __('Not Available', 'mhm-rentiva'),
							'validFormat'            => __('Valid format', 'mhm-rentiva'),
							'invalidFormat'          => __('Invalid format', 'mhm-rentiva'),
							'depositFormatHelp'      => __('Only percentage values are allowed (e.g. 10)', 'mhm-rentiva'),
							'depositPlaceholder'     => __('10', 'mhm-rentiva'),
							'comingSoonCustomAdd'    => __('Coming soon! Use the Custom Add button for now.', 'mhm-rentiva'),
							// Carried over from the removed 'mhm-rentiva-vehicle-meta-js'
							// handle's own localize call (VehicleMeta::enqueue_scripts()) --
							// vehicle-meta.js does not currently read this key, kept anyway
							// so the surviving handle loses nothing either side carried
							// before.
							'comingSoonCustomRemove' => __('Coming soon! For now, use the Custom Add button.', 'mhm-rentiva'),
							'redirectingToSettings'  => __('Redirecting to Vehicle Settings...', 'mhm-rentiva'),
						),
					)
				);
				break;

			case 'vehicle-quick-edit':
				wp_localize_script(
					'mhm-rentiva-vehicle-quick-edit',
					'mhmVehicleQuickEdit',
					array(
						'labels' => array(
							'auto'        => __('Automatic', 'mhm-rentiva'),
							'manual'      => __('Manual', 'mhm-rentiva'),
							'petrol'      => __('Petrol', 'mhm-rentiva'),
							'diesel'      => __('Diesel', 'mhm-rentiva'),
							'hybrid'      => __('Hybrid', 'mhm-rentiva'),
							'electric'    => __('Electric', 'mhm-rentiva'),
							'passive'     => __('Passive', 'mhm-rentiva'),
							'maintenance' => __('Maintenance', 'mhm-rentiva'),
							'yes'         => __('Yes', 'mhm-rentiva'),
						),
					)
				);
				break;
		}
	}

	/**
	 * Load frontend-specific assets
	 */
	private static function enqueue_frontend_specific_assets(): void
	{
		// Frontend shortcode assets are now handled by AbstractShortcode
		// Only non-shortcode frontend assets should be loaded here
	}

	/**
	 * Load admin-specific assets
	 */
	private static function enqueue_admin_specific_assets(): void
	{
		$screen = get_current_screen();

		if (! $screen) {
			return;
		}

		// Global admin scripts
		self::enqueue_admin_global_scripts();

		// Screen-specific scripts
		self::enqueue_screen_specific_scripts($screen);
	}

	/**
	 * Load global admin scripts
	 */
	private static function enqueue_admin_global_scripts(): void
	{
		if (self::$admin_globals_localized) {
			return;
		}

		// General settings for admin
		wp_localize_script(
			'mhm-rentiva-dark-mode',
			'mhmDarkMode',
			array(
				'ajaxUrl'     => admin_url('admin-ajax.php'),
				'nonce'       => wp_create_nonce('mhmrentiva_dark_mode_nonce'),
				'currentMode' => \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_dark_mode', 'auto'),
			)
		);
		$currency_parts = CurrencyHelper::get_js_currency_payload();

		wp_localize_script(
			'mhm-rentiva-core-js',
			'mhmRentivaAdmin',
			array(
				'ajaxUrl'          => admin_url('admin-ajax.php'),
				'nonce'            => wp_create_nonce('mhmrentiva_admin_nonce'),
				'locale'           => get_locale(),
				// One canonical source for every currency part. `currency` used to be
				// read straight off the plugin option, so it could name a different
				// currency than the symbol beside it once WooCommerce was active.
				'currency'         => $currency_parts['currency'],
				'currencySymbol'   => $currency_parts['symbol'],
				'currencyPosition' => $currency_parts['position'],
				'decimalSep'       => $currency_parts['decimalSeparator'],
				'thousandSep'      => $currency_parts['thousandSeparator'],
				'numDecimals'      => $currency_parts['decimals'],
				'dateFormat'       => get_option('date_format', 'Y-m-d'),
				'timeFormat'       => get_option('time_format', 'H:i'),
				'strings'          => array(
					'loading'              => __('Loading...', 'mhm-rentiva'),
					'error'                => __('An error occurred', 'mhm-rentiva'),
					'success'              => __('Operation successful', 'mhm-rentiva'),
					'confirm'              => __('Are you sure?', 'mhm-rentiva'),
					'cancel'               => __('Cancel', 'mhm-rentiva'),
					'save'                 => __('Save', 'mhm-rentiva'),
					'delete'               => __('Delete', 'mhm-rentiva'),
					'processing'           => __('Processing...', 'mhm-rentiva'),
					'confirmRefund'        => __('Are you sure you want to refund this payment?', 'mhm-rentiva'),
					'processingRefund'     => __('Processing refund...', 'mhm-rentiva'),
					'refundError'          => __('Refund error', 'mhm-rentiva'),
					'refundCompleted'      => __('Refund completed (or queued). Please refresh the page.', 'mhm-rentiva'),
					'required_field'       => __('This field is required', 'mhm-rentiva'),
					'invalid_email'        => __('Please enter a valid email address', 'mhm-rentiva'),
					'invalid_phone'        => __('Please enter a valid phone number', 'mhm-rentiva'),
					'value_range'          => __('Value must be between %min and %max', 'mhm-rentiva'),
					'dropoff_after_pickup' => __('Dropoff date must be after pickup date', 'mhm-rentiva'),
					'dismiss'              => __('Dismiss this notice', 'mhm-rentiva'),
					/* translators: %s: status label. */
					'confirmStatusChange'  => sprintf(__('Are you sure you want to change the booking status to "%s"?', 'mhm-rentiva'), '%s'),
					'changing'             => __('Changing status...', 'mhm-rentiva'),
				),
				'statusLabels'     => array(
					'pending'     => __('Pending', 'mhm-rentiva'),
					'confirmed'   => __('Confirmed', 'mhm-rentiva'),
					'in_progress' => __('In Progress', 'mhm-rentiva'),
					'completed'   => __('Completed', 'mhm-rentiva'),
					'cancelled'   => __('Cancelled', 'mhm-rentiva'),
				),
			)
		);
		self::$admin_globals_localized = true;
	}

	/**
	 * Load screen-specific scripts
	 */
	private static function enqueue_screen_specific_scripts($screen): void
	{
		// Booking Edit Meta
		// Deposit Management
		// Vehicle Gallery & Meta
		if ($screen->id === 'mhmrentiva_vehicle' || $screen->post_type === 'mhmrentiva_vehicle') {
			// The gallery script and its mhmVehicleGallery data are VehicleGallery's
			// (VehicleGallery::enqueue_scripts()). A second enqueue + localize here
			// carried another nonce action than the gallery handlers verify; the
			// later localize won, so it only ever risked the wrong one.

			// Vehicle Meta Component
			self::enqueue_component_js('vehicle-meta');
		}

		// Vehicle Quick Edit
		if ($screen->id === 'edit-mhmrentiva_vehicle' || $screen->post_type === 'mhmrentiva_vehicle') {
			self::enqueue_component_js('vehicle-quick-edit');
		}

		// Messages Settings enqueue used to live here, guarded on a screen id
		// ('mhm-rentiva_page_mhm-rentiva-messages-settings') that no page has
		// registered since the tabbed settings refactor -- the real Messages
		// Settings screen is `page=mhm-rentiva-settings&tab=messages`, which
		// \MHMRentiva\Admin\Settings\View\Tabs\MessagesSettingsRenderer (the add-on)
		// owns and enqueues its own assets for. This block never fired; removed as
		// part of the add-on asset carve-out.

		// Booking Calendar
		// Bookings List (CPT list) - ensure bulk actions work reliably
		if ($screen->id === 'edit-mhmrentiva_booking') {
			wp_enqueue_script(
				'mhm-rentiva-booking-bulk-actions',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/booking-bulk-actions.js',
				array( 'jquery' ),
				self::get_file_version('assets/js/admin/booking-bulk-actions.js'),
				true
			);
			wp_localize_script(
				'mhm-rentiva-booking-bulk-actions',
				'mhmBookingBulkActions',
				array(
					'strings' => array(
						'no_items_selected'     => __('Please select at least one item to perform this action on.', 'mhm-rentiva'),
						/* translators: %d: number of selected bookings. */
						'confirm_bulk_trash'    => sprintf(__('Move %d selected bookings to Trash?', 'mhm-rentiva'), '%d'),
						/* translators: %d: number of selected bookings. */
						'confirm_bulk_delete'   => sprintf(__('Permanently delete %d selected bookings?', 'mhm-rentiva'), '%d'),
						'confirm_single_trash'  => __('Move this booking to Trash?', 'mhm-rentiva'),
						'confirm_single_delete' => __('Permanently delete this booking?', 'mhm-rentiva'),
						'confirm_empty_trash'   => __('Empty Trash for all bookings?', 'mhm-rentiva'),
					),
				)
			);
		}

		// Settings
		if ($screen->id === 'mhm-rentiva_page_mhm-rentiva-settings') {
			wp_enqueue_script(
				'mhm-rentiva-settings',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/settings.js',
				array( 'jquery' ),
				time(), // Force fresh load with current timestamp
				true
			);

			wp_enqueue_style(
				'mhm-rentiva-notifications',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/notifications.css',
				array(),
				MHMRENTIVA_VERSION . '.toast2'
			);

			wp_localize_script(
				'mhm-rentiva-settings',
				'mhmRentivaSettings',
				array(
					'ajaxUrl'    => admin_url('admin-ajax.php'),
					'nonce'      => wp_create_nonce('mhmrentiva_settings'),
					'resetNonce' => wp_create_nonce('mhmrentiva_reset_defaults'),
					'strings'    => array(
						'categoryEmpty'         => __('Category name cannot be empty', 'mhm-rentiva'),
						'categoryExists'        => __('This category already exists', 'mhm-rentiva'),
						'confirmDeleteCategory' => __('Are you sure you want to delete this category?', 'mhm-rentiva'),
						'statusEmpty'           => __('Status name cannot be empty', 'mhm-rentiva'),
						'statusExists'          => __('This status already exists', 'mhm-rentiva'),
						'confirmDeleteStatus'   => __('Are you sure you want to delete this status?', 'mhm-rentiva'),
						'validAdminEmail'       => __('Enter a valid admin email address', 'mhm-rentiva'),
						'validFromEmail'        => __('Enter a valid sender email address', 'mhm-rentiva'),
						'validEmail'            => __('Enter a valid email address', 'mhm-rentiva'),
						'duplicateCategory'     => __('Duplicate category names are not allowed', 'mhm-rentiva'),
						'duplicateStatus'       => __('Duplicate status names are not allowed', 'mhm-rentiva'),
						'formErrors'            => __('Form errors', 'mhm-rentiva'),
						'saving'                => __('Saving...', 'mhm-rentiva'),
						'delete'                => __('Delete', 'mhm-rentiva'),
						'templatePreview'       => __('Template Preview', 'mhm-rentiva'),
						'templateEmpty'         => __('Template content is empty', 'mhm-rentiva'),
						'templateResetSuccess'  => __('Template reset to default', 'mhm-rentiva'),
						'confirmResetTab'       => __('Are you sure you want to reset this tab\'s settings to default values? This action cannot be undone.', 'mhm-rentiva'),
						'resetting'             => __('Resetting...', 'mhm-rentiva'),
						'resetSuccess'          => __('Settings reset to defaults successfully. Page will reload...', 'mhm-rentiva'),
						'resetFailed'           => __('Failed to reset settings to defaults.', 'mhm-rentiva'),
						'errorOccurred'         => __('An error occurred. Please try again.', 'mhm-rentiva'),
						'adminEmailRequired'    => __('Admin email address is required', 'mhm-rentiva'),
						'fromNameRequired'      => __('Sender name is required', 'mhm-rentiva'),
						'fromEmailRequired'     => __('Sender email address is required', 'mhm-rentiva'),
						'minOneCategory'        => __('At least one category must be defined', 'mhm-rentiva'),
						'minOneStatus'          => __('At least one status must be defined', 'mhm-rentiva'),
						'confirmResetTemplate'  => __('Are you sure you want to reset this template to default?', 'mhm-rentiva'),
					),
				)
			);

			// NOTE: the Email Templates script is NOT enqueued here. A block that
			// gated it on `?tab=email_preview` used to sit at this spot; no settings
			// tab has ever had that slug (the real one is `email-templates`), so it
			// never fired. The live enqueue is EmailTemplates::enqueue_scripts(),
			// which gates on the $hook admin_enqueue_scripts passes and localizes a
			// superset of the same handle's data.

			// The Integration tab's script: the endpoint reference list and the
			// settings reset. It used to drive an API-key manager too; that
			// surface was removed because no endpoint ever validated the keys it
			// issued.
			//
			// Only REGISTERED here, not enqueued: which tab is active is not
			// knowable from the $screen this callback receives, and re-deriving
			// it from $_GET['tab'] duplicates a routing decision Settings.php has
			// already made. IntegrationRenderer::render() -- which by definition
			// only runs when its own tab is the active one -- enqueues the handle
			// by name. Registration happens on admin_enqueue_scripts, the render
			// happens later in the same request, and the script is in_footer, so
			// the enqueue is still in time for wp_print_footer_scripts().
			wp_register_script(
				'mhm-rentiva-rest-integration',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/rest-integration.js',
				array( 'jquery' ),
				self::get_file_version('assets/js/admin/rest-integration.js'),
				true
			);

			wp_localize_script(
				'mhm-rentiva-rest-integration',
				'mhmRestIntegration',
				array(
					'ajax_url' => admin_url('admin-ajax.php'),
					'nonce'    => wp_create_nonce('mhmrentiva_rest_api_keys_nonce'),
					'strings'  => array(
						'error_occurred' => __('An error occurred. Please try again.', 'mhm-rentiva'),
						'confirm_reset'  => __('Are you sure you want to reset all REST API settings to default values? This action cannot be undone.', 'mhm-rentiva'),
						'resetting'      => __('Resetting...', 'mhm-rentiva'),
						'reset_success'  => __('Settings reset to defaults successfully. Page will reload...', 'mhm-rentiva'),
						'reset_failed'   => __('Failed to reset settings to defaults.', 'mhm-rentiva'),
					),
				)
			);
		}

		// Vehicle Settings
		if ($screen->id === 'mhm-rentiva_page_vehicle-settings') {
			// Dedicated CSS for Vehicle Settings
			wp_enqueue_style(
				'mhm-rentiva-vehicle-settings-css',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/vehicle-settings.css',
				array( 'mhm-rentiva-core-css' ),
				self::get_file_version('assets/css/admin/vehicle-settings.css')
			);

			$vs_is_v2 = \MHMRentiva\Admin\Vehicle\Settings\VehicleSettings::is_v2_ui();

			if ( $vs_is_v2 ) {
				// Redesigned UI is self-contained: it does NOT load the legacy scripts, so it can
				// own the whole page (including the Reset button) without double-bound handlers.
				wp_enqueue_style(
					'mhm-rentiva-vehicle-settings-v2',
					MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/vehicle-settings-v2.css',
					array( 'mhm-rentiva-vehicle-settings-css' ),
					self::get_file_version('assets/css/admin/vehicle-settings-v2.css')
				);

				wp_enqueue_script(
					'mhm-rentiva-vehicle-settings-v2',
					MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/vehicle-settings-v2.js',
					array( 'jquery', 'jquery-ui-sortable' ),
					self::get_file_version('assets/js/admin/vehicle-settings-v2.js'),
					true
				);
			} else {
				wp_enqueue_script(
					'mhm-rentiva-vehicle-card-fields',
					MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/vehicle-card-fields.js',
					array( 'jquery', 'jquery-ui-sortable' ),
					self::get_file_version('assets/js/admin/vehicle-card-fields.js'),
					true
				);

				// Settings-page behavior (reset, display tab, definitions tab + rename modal).
				// Replaces the three inline <script> blocks in VehicleSettings render methods.
				wp_enqueue_script(
					'mhm-rentiva-vehicle-settings',
					MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/vehicle-settings.js',
					array( 'jquery', 'jquery-ui-sortable' ),
					self::get_file_version('assets/js/admin/vehicle-settings.js'),
					true
				);
			}

			// `activeTab` is deliberately NOT passed through here. It only ever
			// travelled PHP -> localize -> JS -> back to the server as the POST
			// body of mhmrentiva_reset_vehicle_settings, so the value was always
			// client-supplied; round-tripping the URL through PHP bought nothing
			// and cost a superglobal read. vehicle-settings.js now reads the tab
			// off its own location.search, and ajax_reset_settings() keeps
			// sanitising it behind check_ajax_referer() + a capability check.
			wp_localize_script(
				$vs_is_v2 ? 'mhm-rentiva-vehicle-settings-v2' : 'mhm-rentiva-vehicle-settings',
				'mhmVehicleSettings',
				array(
					'nonce'   => wp_create_nonce('vehicle_settings_nonce'),
					'state'   => \MHMRentiva\Admin\Vehicle\Settings\VehicleSettings::build_settings_state(),
					// Only the v2 UI reads it; the live preview card's real vehicle.
					'preview' => $vs_is_v2 ? \MHMRentiva\Admin\Vehicle\Settings\VehicleSettings::build_preview_vehicle() : array(),
					'i18n'    => array(
						'confirmResetAll'        => __('Are you sure you want to reset all vehicle settings to defaults? Custom field definitions will NOT be deleted.', 'mhm-rentiva'),
						'saved'                  => __('Settings saved successfully!', 'mhm-rentiva'),
						'errorSaving'            => __('Error saving settings.', 'mhm-rentiva'),
						'select'                 => __('Select', 'mhm-rentiva'),
						'number'                 => __('Number', 'mhm-rentiva'),
						'errPrefix'              => __('Error:', 'mhm-rentiva'),
						'genericError'           => __('An error occurred!', 'mhm-rentiva'),
						'remove'                 => __('Remove', 'mhm-rentiva'),
						'detailAdded'            => __('Custom detail added successfully!', 'mhm-rentiva'),
						'featureAdded'           => __('Custom feature added successfully!', 'mhm-rentiva'),
						'equipmentAdded'         => __('Custom equipment added successfully!', 'mhm-rentiva'),
						'confirmRemoveDetail'    => __('Are you sure you want to remove this custom detail?', 'mhm-rentiva'),
						'detailRemoved'          => __('Custom detail removed successfully!', 'mhm-rentiva'),
						'confirmRemoveFeature'   => __('Are you sure you want to remove this custom feature?', 'mhm-rentiva'),
						'featureRemoved'         => __('Custom feature removed successfully!', 'mhm-rentiva'),
						'confirmRemoveEquipment' => __('Are you sure you want to remove this custom equipment?', 'mhm-rentiva'),
						'equipmentRemoved'       => __('Custom equipment removed successfully!', 'mhm-rentiva'),
						'editFieldNames'         => __('Edit Field Names', 'mhm-rentiva'),
						'cancel'                 => __('Cancel', 'mhm-rentiva'),
						'save'                   => __('Save', 'mhm-rentiva'),
						'fieldNamesSaved'        => __('Field names updated and saved!', 'mhm-rentiva'),
						'fieldNamesError'        => __('Error: Field names could not be saved!', 'mhm-rentiva'),

						// --- Redesigned (v2) UI strings (assets/js/admin/vehicle-settings-v2.js) ---
						'title'                  => __('Vehicle Settings', 'mhm-rentiva'),
						'subtitle'               => __('Define fields and manage where they appear', 'mhm-rentiva'),
						'tabFields'              => __('1 · Field Definitions', 'mhm-rentiva'),
						'tabDisplay'             => __('2 · Display & Preview', 'mhm-rentiva'),
						'fieldsHint'             => __('Choose which fields are collected. Passive fields do not appear on vehicle forms or in the preview. You can also add your own custom field.', 'mhm-rentiva'),
						'titleDetail'            => __('Vehicle Details', 'mhm-rentiva'),
						'titleFeature'           => __('Vehicle Features', 'mhm-rentiva'),
						'titleEquipment'         => __('Vehicle Equipment', 'mhm-rentiva'),
						'active'                 => __('Active', 'mhm-rentiva'),
						'passive'                => __('Passive', 'mhm-rentiva'),
						'activeLower'            => __('active', 'mhm-rentiva'),
						'coreLocked'             => __('Core fields cannot be disabled', 'mhm-rentiva'),
						'badgeRequired'          => __('REQUIRED', 'mhm-rentiva'),
						'badgeCustom'            => __('CUSTOM', 'mhm-rentiva'),
						/* translators: %s: field name */
						'removeConfirm'          => __('The field "%s" will be permanently deleted. Are you sure?', 'mhm-rentiva'),
						'removed'                => __('Field deleted.', 'mhm-rentiva'),
						'removeFailed'           => __('Could not delete the field.', 'mhm-rentiva'),
						'selectAll'              => __('Select All', 'mhm-rentiva'),
						'selectNone'             => __('Deselect All', 'mhm-rentiva'),
						'editNames'              => __('Edit Names', 'mhm-rentiva'),
						'addCustom'              => __('Add custom field:', 'mhm-rentiva'),
						'fieldNamePlaceholder'   => __('Field name (e.g. Boot Size)', 'mhm-rentiva'),
						'themeKey'               => __('Lasting key:', 'mhm-rentiva'),
						'themeKeyPlaceholder'    => __('e.g. length', 'mhm-rentiva'),
						'themeKeyHint'           => __('Your theme finds the field by this key; it stays the same when you rename the field. Leave empty to make one from the name.', 'mhm-rentiva'),
						/* translators: %s: field name */
						'themeKeyOf'             => __('Lasting key of %s', 'mhm-rentiva'),
						'renameKeyHint'          => __('Change the key on the left only if your theme asks for it. The values entered on vehicles stay.', 'mhm-rentiva'),
						'groupDetail'            => __('Detail', 'mhm-rentiva'),
						'groupFeature'           => __('Feature', 'mhm-rentiva'),
						'groupEquipment'         => __('Equipment', 'mhm-rentiva'),
						'typeText'               => __('Text', 'mhm-rentiva'),
						'typeNumber'             => __('Number', 'mhm-rentiva'),
						'typeSelect'             => __('Select', 'mhm-rentiva'),
						'optionsPlaceholder'     => __('Options (comma separated: S, M, L)', 'mhm-rentiva'),
						'add'                    => __('Add', 'mhm-rentiva'),
						'nameRequired'           => __('Please enter a field name.', 'mhm-rentiva'),
						'addFailed'              => __('Could not add the field.', 'mhm-rentiva'),
						'addedOk'                => __('Field added. Press Save to persist the selection state.', 'mhm-rentiva'),
						'genericFail'            => __('Operation failed. Your session may have expired — reload the page.', 'mhm-rentiva'),
						'saving'                 => __('Saving…', 'mhm-rentiva'),
						'dirtyTitle'             => __('You have unsaved changes', 'mhm-rentiva'),
						'savedOk'                => __('Settings saved.', 'mhm-rentiva'),
						'saveErr'                => __('Could not save. Your session may have expired — reload the page and try again.', 'mhm-rentiva'),
						'netErr'                 => __('Could not save. Check your connection and try again.', 'mhm-rentiva'),
						'template'               => __('Template:', 'mhm-rentiva'),
						'presetMinimal'          => __('Minimal', 'mhm-rentiva'),
						'presetStandard'         => __('Standard', 'mhm-rentiva'),
						'presetDetailed'         => __('Detailed', 'mhm-rentiva'),
						'filterAll'              => __('All', 'mhm-rentiva'),
						'filterDetail'           => __('Details', 'mhm-rentiva'),
						'filterFeature'          => __('Features', 'mhm-rentiva'),
						'filterEquipment'        => __('Equipment', 'mhm-rentiva'),
						'colField'               => __('Field', 'mhm-rentiva'),
						'colCard'                => __('Card', 'mhm-rentiva'),
						'colDetail'              => __('Detail', 'mhm-rentiva'),
						'colCompare'             => __('Comp.', 'mhm-rentiva'),
						'toggleOn'               => __('On', 'mhm-rentiva'),
						'toggleOff'              => __('Off', 'mhm-rentiva'),
						'emptyCategory'          => __('No active fields in this category.', 'mhm-rentiva'),
						'dragHint'               => __('Switch to "All" to reorder', 'mhm-rentiva'),
						'gripTitle'              => __('Drag to reorder', 'mhm-rentiva'),
						'livePreview'            => __('Live preview', 'mhm-rentiva'),
						'previewImage'           => __('vehicle image', 'mhm-rentiva'),
						'previewName'            => __('Toyota Corolla Hybrid', 'mhm-rentiva'),
						'previewPrice'           => __('$1,850 / day', 'mhm-rentiva'),
						'previewLink'            => __('View →', 'mhm-rentiva'),
						'detailHighlights'       => __('Detail — Highlights', 'mhm-rentiva'),
						'noCard'                 => __('No fields selected for the card', 'mhm-rentiva'),
						'noDetail'               => __('No fields highlighted in the detail view', 'mhm-rentiva'),
						'countCard'              => __('Card', 'mhm-rentiva'),
						'countDetail'            => __('Detail', 'mhm-rentiva'),
						'countCompare'           => __('Comparison', 'mhm-rentiva'),
						'renameSuffix'           => __(' — Edit Names', 'mhm-rentiva'),
						'renameSaved'            => __('Names updated.', 'mhm-rentiva'),
						'renameFailed'           => __('Could not update names.', 'mhm-rentiva'),
						'resetConfirm'           => __('Reset this tab to defaults?', 'mhm-rentiva'),
						'resetFailed'            => __('Could not reset.', 'mhm-rentiva'),
					),
				)
			);
		}

		// Email Templates: the block that used to sit here, gated on
		// `$screen->id === 'mhm-rentiva_page_mhm-rentiva-email-templates'`, was
		// deleted: no add_submenu_page()/add_menu_page() call anywhere
		// registers a slug that produces this screen id, so the block never
		// fired in production. The live enqueue is
		// EmailTemplates::enqueue_scripts(), gated on the real $hook
		// admin_enqueue_scripts passes; its payload is now a true superset of
		// what this block localized -- see EmailTemplates.php:505-520's own
		// docblock for the full field inventory.

		// Message List enqueue used to live here, guarded on
		// `$screen->post_type === 'message'` -- but the `message` CPT the add-on
		// actually registers is `mhmrentiva_message` (see \MHMRentiva\Admin\PostTypes\Message\Message
		// ::POST_TYPE in the add-on), so this guard never matched and the block
		// never fired. Removed as part of the add-on asset carve-out, along with
		// the file it enqueued.

		// Export Page enqueue (legacy 'mhm-export' handle/CSS/JS) used to live
		// here. The Export admin screen belongs to the add-on; the add-on's own
		// \MHMRentiva\Admin\Utilities\Export\Export::enqueue_scripts() now enqueues
		// this handle itself from its own plugin directory, alongside the React
		// bundle it already served.
	}





	/**
	 * Localize scripts
	 */
	private static function localize_scripts(): void
	{
		if (self::$core_scripts_localized) {
			return;
		}

		// Configuration for Core JS
		wp_localize_script(
			'mhm-rentiva-core-js',
			'mhmrentiva_config',
			array(
				'ajax_url'    => admin_url('admin-ajax.php'),
				'nonce'       => wp_create_nonce('mhmrentiva_ajax_nonce'),
				'baseUrl'     => MHMRENTIVA_PLUGIN_URL, // Fixed as camelCase
				'base_url'    => MHMRENTIVA_PLUGIN_URL, // backward compatibility
				'locale'      => get_locale(),
				'currency'    => get_option('mhmrentiva_currency', 'USD'),
				'date_format' => get_option('date_format', 'd/m/Y'),
				'time_format' => get_option('time_format', 'H:i'),
				'debug'       => defined('WP_DEBUG') && WP_DEBUG,
			)
		);

		// Localize translations for i18n
		wp_localize_script(
			'mhm-rentiva-i18n',
			'mhmrentiva_i18n_translations',
			array(
				'mhm-rentiva' => self::get_translations(),
			)
		);
		self::$core_scripts_localized = true;
	}

	/**
	 * Get translations
	 *
	 * @return array
	 */
	private static function get_translations(): array
	{
		return array(
			'Loading...'                       => __('Loading...', 'mhm-rentiva'),
			'Error'                            => __('Error', 'mhm-rentiva'),
			'Success'                          => __('Success', 'mhm-rentiva'),
			'Warning'                          => __('Warning', 'mhm-rentiva'),
			'Info'                             => __('Info', 'mhm-rentiva'),
			'Yes'                              => __('Yes', 'mhm-rentiva'),
			'No'                               => __('No', 'mhm-rentiva'),
			'Cancel'                           => __('Cancel', 'mhm-rentiva'),
			'Confirm'                          => __('Confirm', 'mhm-rentiva'),
			'Save'                             => __('Save', 'mhm-rentiva'),
			'Delete'                           => __('Delete', 'mhm-rentiva'),
			'Edit'                             => __('Edit', 'mhm-rentiva'),
			'Add'                              => __('Add', 'mhm-rentiva'),
			'Update'                           => __('Update', 'mhm-rentiva'),
			'Search'                           => __('Search', 'mhm-rentiva'),
			'Filter'                           => _x('Filter', 'verb: apply filter', 'mhm-rentiva'),
			'Reset'                            => __('Reset', 'mhm-rentiva'),
			'Close'                            => __('Close', 'mhm-rentiva'),
			'Back'                             => __('Back', 'mhm-rentiva'),
			'Next'                             => __('Next', 'mhm-rentiva'),
			'Previous'                         => __('Previous', 'mhm-rentiva'),
			'Submit'                           => __('Submit', 'mhm-rentiva'),
			'Clear'                            => __('Clear', 'mhm-rentiva'),
			'Select All'                       => __('Select All', 'mhm-rentiva'),
			'Select None'                      => __('Select None', 'mhm-rentiva'),
			'No data found'                    => __('No data found', 'mhm-rentiva'),
			'No results found'                 => __('No results found', 'mhm-rentiva'),
			'Please wait...'                   => __('Please wait...', 'mhm-rentiva'),
			'Processing...'                    => __('Processing...', 'mhm-rentiva'),
			'An error occurred'                => __('An error occurred', 'mhm-rentiva'),
			'Please try again'                 => __('Please try again', 'mhm-rentiva'),
			'Operation completed successfully' => __('Operation completed successfully', 'mhm-rentiva'),
			'Operation failed'                 => __('Operation failed', 'mhm-rentiva'),
			'Are you sure?'                    => __('Are you sure?', 'mhm-rentiva'),
			'This action cannot be undone'     => __('This action cannot be undone', 'mhm-rentiva'),
			'Invalid input'                    => __('Invalid input', 'mhm-rentiva'),
			'Required field'                   => __('Required field', 'mhm-rentiva'),
			'Please fill all required fields'  => __('Please fill all required fields', 'mhm-rentiva'),
		);
	}

	/*
	 * The dynamic colour block stood here: add_inline_styles(),
	 * get_css_variables() and sanitize_css_declaration_value(), plus the two
	 * wp_enqueue_scripts / admin_enqueue_scripts hooks above.
	 *
	 * It printed `:root { --mhm-primary: <option>; --mhm-secondary: <option>; }`
	 * from mhmrentiva_primary_color / mhmrentiva_secondary_color -- two options
	 * with no writer anywhere in either plugin: no settings field, no REST route,
	 * no React screen. The only other reference is a rename entry in
	 * PrefixMigrationMap.
	 *
	 * It had to go because a literal hex at :root defeats the canonical
	 * `var(--wp--preset--color--primary, ...)` bridge: a theme that does define
	 * the preset would have been overridden by a value nobody can set.
	 *
	 * The sanitizer went with it, and that is the stronger fix rather than a
	 * weaker one. It existed to make an option value safe to interpolate into a
	 * stylesheet -- WordPress has no CSS-context escaper, and the HTML escapers
	 * leave `;` and `}` alone, so `#fff; } body { background: url(//evil) `
	 * walks through esc_attr() and closes the rule it was meant to sit in. With
	 * no interpolation site left, the shape that needed guarding is gone. Its
	 * six tests went too, for the same reason; the contract they described is
	 * restated in EmailLayoutCssContextTest, which still validates a colour it
	 * really does interpolate.
	 */


	/**
	 * Check if asset is loaded
	 *
	 * @param string $handle - Asset handle
	 * @return bool
	 */
	public static function is_asset_loaded(string $handle): bool
	{
		return wp_style_is($handle, 'enqueued') || wp_script_is($handle, 'enqueued');
	}

	/**
	 * Remove asset
	 *
	 * @param string $handle - Asset handle
	 */
	public static function dequeue_asset(string $handle): void
	{
		wp_dequeue_style($handle);
		wp_dequeue_script($handle);
	}

	/**
	 * Remove all core assets
	 */
	public static function dequeue_all_core_assets(): void
	{
		foreach (array_keys(self::$core_css) as $handle) {
			wp_dequeue_style($handle);
		}

		foreach (array_keys(self::$core_js) as $handle) {
			wp_dequeue_script($handle);
		}
	}

	/**
	 * Get file version based on file modification time
	 * This ensures browser cache is invalidated only when files actually change
	 *
	 * @param string $file_path Relative path from plugin root (e.g., 'assets/css/core/core.css')
	 * @return string|int File modification timestamp or plugin version as fallback
	 */
	public static function get_file_version(string $file_path): string
	{
		$full_path = MHMRENTIVA_PLUGIN_DIR . $file_path;

		// If file exists, use file modification time for cache busting
		if (file_exists($full_path)) {
			$filemtime = filemtime($full_path);
			if ($filemtime !== false) {
				return (string) $filemtime;
			}
		}

		// Fallback to plugin version if file doesn't exist or filemtime fails
		return MHMRENTIVA_VERSION;
	}

	/**
	 * Check if assets should be loaded on current page
	 * Returns true if any MHM Rentiva shortcode or content is present
	 */
	private static function should_load_assets(): bool
	{

		// Always load if filtering enabled via hook
		if (apply_filters('mhmrentiva_force_load_assets', false)) {
			return true;
		}

		// Load assets on WooCommerce account pages (v1.3.3)
		if (function_exists('is_account_page') && is_account_page()) {
			return true;
		}

		global $post;
		if (! is_a($post, 'WP_Post')) {
			return false;
		}

		$content = (string) $post->post_content;

		if (strpos($content, '[rentiva_') !== false) {
			return true;
		}

		// A page built with the plugin's own Gutenberg block(s) and NO
		// shortcode never matches the strpos() check above -- block markup is
		// an HTML comment (`<!-- wp:mhm-rentiva/vehicles-grid /-->`), not
		// '[rentiva_' text -- so this is not redundant with it. Recognises any
		// block this plugin has registered (Lite's own plus anything the
		// `mhmrentiva_blocks` filter contributes, e.g. Pro), sourced from
		// BlockRegistry so this never becomes a second, driftable copy of the
		// block-slug list. See BlockRegistry::content_has_registered_block()
		// for exactly what it covers (nested/inner blocks, one level of
		// reusable-block/synced-pattern resolution) and what it does not
		// (template parts).
		return \MHMRentiva\Blocks\BlockRegistry::content_has_registered_block($content);
	}

	/**
	 * Enqueue a React admin page bundle with its wp-api-fetch nonce middleware.
	 *
	 * @param string      $page_handle Basename of the bundle under build/admin/ (e.g. 'dashboard').
	 * @param array       $extra_deps  Optional array of additional script dependencies.
	 * @param string|null $base_dir    Absolute plugin dir the bundle lives under (trailing slash).
	 *                                 Defaults to Lite's own MHMRENTIVA_PLUGIN_DIR. The add-on's admin
	 *                                 pages pass MHMRENTIVA_PRO_PATH here for the 5 bundles that
	 *                                 moved to the add-on's build/admin/ when the asset seam was
	 *                                 inverted -- this Lite class stays the single call site for
	 *                                 the shared wp-api-fetch nonce middleware + wp_enqueue_script
	 *                                 boilerplate, it just no longer assumes the bundle is Lite's own.
	 * @param string|null $base_url    Absolute plugin URL counterpart to $base_dir. Defaults to
	 *                                 MHMRENTIVA_PLUGIN_URL.
	 * @param string|null $text_domain Text domain the bundle's __() calls use, for
	 *                                 wp_set_script_translations(). Defaults to Lite's 'mhm-rentiva'.
	 *                                 This was once hardcoded, which meant the add-on's 5
	 *                                 relocated bundles asked WordPress for 'mhm-rentiva' JSON inside
	 *                                 the add-on's own languages/ directory -- a lookup that can never
	 *                                 succeed, because the add-on compiles its catalogues under
	 *                                 'mhm-rentiva-pro'. $base_dir was already a parameter; the domain
	 *                                 has to travel with it or the pair is inconsistent.
	 */
	public static function enqueue_react_page( string $page_handle, array $extra_deps = [], ?string $base_dir = null, ?string $base_url = null, ?string $text_domain = null ): void
	{
		$base_dir = $base_dir ?? MHMRENTIVA_PLUGIN_DIR;
		$base_url = $base_url ?? MHMRENTIVA_PLUGIN_URL;

		/*
		 * The implementation moved to mhm/ui-core 0.4.0. This method stays, with
		 * its signature untouched, because it is NOT only ours: the add-on calls
		 * it for its own five React screens, and an add-on already installed in
		 * the field goes on calling this exact entry point until it is updated
		 * too. Deleting it here would take those screens down.
		 *
		 * function_exists() rather than a version check: the site's winning
		 * ui-core copy may be an older one registered by another plugin, in
		 * which case the shared loader does not exist and the original body
		 * below runs unchanged.
		 *
		 * The handle prefix and the fallback version stay 'mhm-rentiva-react-'
		 * and MHMRENTIVA_VERSION for the add-on's bundles too. That looks odd
		 * read cold, but those are the handles already registered in the field;
		 * changing them inside a move would be a silent behaviour change wearing
		 * a refactor's clothes.
		 */
		if ( function_exists( 'mhmuicore_enqueue_react_page' ) ) {
			mhmuicore_enqueue_react_page(
				array(
					'page'          => $page_handle,
					'base_dir'      => $base_dir,
					'base_url'      => $base_url,
					'handle_prefix' => 'mhm-rentiva-react-',
					'version'       => MHMRENTIVA_VERSION,
					'text_domain'   => $text_domain ?? 'mhm-rentiva',
					'deps'          => $extra_deps,
				)
			);

			return;
		}

		if ( ! self::$react_nonce_added ) {
			wp_add_inline_script(
				'wp-api-fetch',
				sprintf(
					'wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( "%s" ) );',
					esc_js( wp_create_nonce( 'wp_rest' ) )
				),
				'after'
			);
			self::$react_nonce_added = true;
		}

		wp_enqueue_style( 'wp-components' );

		$asset_file = $base_dir . "build/admin/{$page_handle}.asset.php";
		$asset      = file_exists( $asset_file )
			? include $asset_file
			: array(
				'dependencies' => array(),
				'version'      => MHMRENTIVA_VERSION,
			);

		wp_enqueue_script(
			"mhm-rentiva-react-{$page_handle}",
			$base_url . "build/admin/{$page_handle}.js",
			array_merge( $asset['dependencies'], $extra_deps ),
			$asset['version'],
			true
		);

		wp_set_script_translations(
			"mhm-rentiva-react-{$page_handle}",
			$text_domain ?? 'mhm-rentiva',
			$base_dir . 'languages/'
		);
	}

	/**
	 * Get minified asset URL if enabled and exists
	 */
	public static function get_asset_url(string $path): string
	{
		$use_min = ! ( defined('SCRIPT_DEBUG') && SCRIPT_DEBUG );

		if ($use_min) {
			$path_parts = pathinfo($path);
			$extension  = $path_parts['extension'] ?? '';
			$dirname    = $path_parts['dirname'] ?? '';
			$filename   = $path_parts['filename'] ?? '';

			if ($extension && $dirname && $filename) {
				$min_path = $dirname . '/' . $filename . '.min.' . $extension;
				if (file_exists(MHMRENTIVA_PLUGIN_DIR . $min_path)) {
					return MHMRENTIVA_PLUGIN_URL . $min_path;
				}
			}
		}

		return MHMRENTIVA_PLUGIN_URL . $path;
	}

	/**
	 * Hooks kept for an older Rentiva Pro. Before the footer scripts print
	 * (core prints them at priority 10).
	 */
	public static function register_compat(): void
	{
		add_action('wp_print_footer_scripts', array( self::class, 'legacy_addons_object' ), 1);
	}

	/**
	 * Pro 6.4.x's transfer add-on modal reads its currency symbol from
	 * `window.mhmRentivaAddons`, the object Lite 6.3.x printed on every front-end
	 * page and Lite 6.4.0 no longer does; without it the modal's amounts show
	 * no currency. Only that field, only when the modal's script is on the page,
	 * and never over an object something else has set. Drop when Pro no longer
	 * needs it (Pro 6.5.0 reads its own).
	 */
	public static function legacy_addons_object(): void
	{
		$handle = 'rentiva-transfer-addon-modal';
		if (! wp_script_is($handle, 'enqueued')) {
			return;
		}

		$currency = CurrencyHelper::get_js_currency_payload();
		wp_add_inline_script(
			$handle,
			'window.mhmRentivaAddons = window.mhmRentivaAddons || ' . wp_json_encode(array( 'currencySymbol' => (string) ( $currency['symbol'] ?? '' ) ), JSON_HEX_TAG) . ';',
			'before'
		);
	}
}
