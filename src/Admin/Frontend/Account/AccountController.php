<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Account;

if (! defined('ABSPATH')) {
	exit;
}






use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Settings\Core\SettingsCore;



/**
 * Account Controller
 *
 * Customer account management using WordPress standard login system
 * Similar structure to WooCommerce My Account system
 *
 * @since 4.0.0
 */
final class AccountController {


	use EndpointHelperTrait;



	/**
	 * Safe sanitize text field that handles null values
	 */
	public static function sanitize_text_field_safe($value)
	{
		if ($value === null || $value === '') {
			return '';
		}
		return sanitize_text_field( (string) $value);
	}



	private static ?self $instance = null;

	private function __construct()
	{
		// Singleton pattern
	}

	public static function instance(): self
	{
		if (self::$instance === null) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Filter params of the My Account bookings list, registered on WordPress's
	 * `query_vars` whitelist so the template can read them with get_query_var()
	 * instead of reaching into $_GET.
	 *
	 * Same mechanism SearchResults/BookingForm use for their public filter
	 * params -- the accepted fix -- and it works here because
	 * this is a front-end screen, where wp() does run WP::parse_request().
	 * These are display parameters of a bookmarkable URL: they change no state,
	 * so nonce-gating them would break shareable filtered links and strand
	 * anyone whose tab (or page cache) outlived the nonce.
	 *
	 * The names carry the plugin prefix because an unprefixed `status_filter`
	 * on a global whitelist would collide with any other plugin doing the same.
	 *
	 * Known side effect of registering ANY public query var, inherited from
	 * core and shared with the vars SearchResults already registers: appending
	 * one to the SITE ROOT makes WP::parse_request() serve the blog index
	 * rather than a static front page. Inner pages -- including every URL these
	 * two params actually appear on -- resolve unchanged.
	 *
	 * `mhmrentiva_page` is the account lists' page number (read
	 * by AccountRenderer::current_page()). Core `paged` can not do
	 * it: on a WooCommerce account endpoint redirect_canonical() rewrites
	 * `?paged=2` to `/page/2/`, which the endpoint rule then takes as the
	 * endpoint's value, so every "Next" landed on page 1. redirect_canonical()
	 * leaves plugin vars alone. Pager links always point at the list's own page,
	 * never the site root, so the side effect above does not reach them.
	 *
	 * `mhmrentiva_payments_page` is the payment history's own page number: it used to
	 * share `mhmrentiva_page` with the bookings list, so paging
	 * one paged the other. `mhmrentiva_page` stays the bookings list's variable,
	 * so existing links keep working.
	 *
	 * @var array<int, string>
	 */
	private const PUBLIC_QUERY_VARS = array(
		'mhmrentiva_status_filter',
		'mhmrentiva_search_booking',
		'mhmrentiva_page',
		'mhmrentiva_payments_page',
		// The bookings list's section: upcoming, past or cancelled.
		'mhmrentiva_view',
		// The printable booking summary: BookingSummaryPage::QUERY_VAR.
		'mhmrentiva_summary',
	);

	/**
	 * `query_vars` filter callback.
	 *
	 * @param array<int, string> $vars Registered public query vars.
	 * @return array<int, string>
	 */
	public static function register_query_vars(array $vars): array
	{
		return array_values(array_unique(array_merge($vars, self::PUBLIC_QUERY_VARS)));
	}

	public static function register(): void
	{
		$instance = self::instance();

		// Must be in place before WP::parse_request() runs for the account screen.
		add_filter('query_vars', array( self::class, 'register_query_vars' ));

		// AJAX handlers
		add_action('wp_ajax_mhmrentiva_update_account', array( self::class, 'ajax_update_account' ));
		add_action('wp_ajax_mhmrentiva_add_favorite', array( self::class, 'ajax_add_favorite' ));
		add_action('wp_ajax_mhmrentiva_remove_favorite', array( self::class, 'ajax_remove_favorite' ));
		add_action('wp_ajax_mhmrentiva_clear_favorites', array( self::class, 'ajax_clear_favorites' ));
		add_action('wp_ajax_mhmrentiva_cancel_booking', array( self::class, 'ajax_cancel_booking' ));

		// Receipt management
		add_action('wp_ajax_mhmrentiva_upload_receipt', array( self::class, 'ajax_upload_receipt' ));
		add_action('wp_ajax_mhmrentiva_remove_receipt', array( self::class, 'ajax_remove_receipt' ));
		// Guarded delivery. Deliberately no _nopriv twin: a logged-out request has
		// no booking to own, and registering one would be the whole vulnerability.
		add_action('wp_ajax_mhmrentiva_view_receipt', array( self::class, 'stream_receipt' ));

		// Assets
		add_action('wp_enqueue_scripts', array( self::class, 'enqueue_assets' ));

		// Rewrite endpoints
		add_action('init', array( self::class, 'add_endpoints' ));

		// Login/Logout redirects
		add_filter('login_redirect', array( self::class, 'login_redirect' ), 10, 3);
		add_filter('logout_redirect', array( self::class, 'logout_redirect' ), 10, 3);

		/**
		 * Route wp-login.php to the WooCommerce My Account page for non-admin
		 * visitors.
		 *
		 * This is deliberate: a rental site wants one login page, themed like the
		 * rest of the shop, and the takeover already steps aside for the cases
		 * that need the real form -- POST (WordPress does the authenticating),
		 * `logout`, `lostpassword`, `rp`, `resetpass` and `confirmaction`, any
		 * user who can `manage_options`, and any site without WooCommerce.
		 *
		 * What it did not have was a way out. Taking over a core URL with no
		 * opt-out leaves "deactivate the plugin" as the only escape, which is not
		 * an answer a site owner or a reviewer should have to reach for -- so the
		 * behaviour is now filterable while staying on by default.
		 *
		 * Return false to leave wp-login.php alone:
		 *
		 *     add_filter( 'mhmrentiva_takeover_login', '__return_false' );
		 *
		 * TIMING MATTERS, because this is read at registration rather than at
		 * request time: register() runs on `init` priority 2, so the filter has to
		 * be attached before that. A theme's functions.php or an ordinary plugin
		 * file is early enough; adding it from `init` at priority 2 or later is
		 * not, and would fail silently -- which is the one way a documented escape
		 * hatch can be worse than none.
		 *
		 * @since 6.0.0
		 *
		 * @param bool $takeover Whether to route wp-login.php to My Account.
		 */
		if ( (bool) apply_filters('mhmrentiva_takeover_login', true) ) {
			add_filter('login_url', array( self::class, 'override_login_url' ), 10, 3);
			add_action('login_init', array( self::class, 'redirect_wp_login' ));
		}

		// Communication preferences handler
		add_action('init', array( self::class, 'handle_communication_preferences' ));

		// Printable booking summary
		BookingSummaryPage::register();

		// Sign-in-free answer links nobody answers
		AnswerLinkFallback::register();

		// Remaining payment AJAX handler
		\MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::register();
	}

	// Logic moved to EndpointHelperTrait

	/**
	 * Add rewrite endpoints
	 */
	public static function add_endpoints(): void
	{
		// If WooCommerce is active, do not register standalone endpoints to avoid conflicts
		// WooCommerceIntegration class handles endpoints for WooCommerce My Account
		if (class_exists('WooCommerce')) {
			return;
		}

		add_rewrite_endpoint(self::get_endpoint_slug('bookings', 'rentiva-bookings'), EP_ROOT | EP_PAGES);
		add_rewrite_endpoint(self::get_endpoint_slug('favorites', 'rentiva-favorites'), EP_ROOT | EP_PAGES);
		add_rewrite_endpoint(self::get_endpoint_slug('payment_history', 'rentiva-payment-history'), EP_ROOT | EP_PAGES);

		// The 'messages' endpoint used to register here unconditionally. Messaging
		// is a feature of the add-on (the `message` CPT only exists when the add-on
		// is active), so the add-on now registers its own endpoint via
		// `mhmrentiva_account_endpoints` -- Lite carries no knowledge of the
		// messages endpoint slug any more.
		foreach ( (array) apply_filters('mhmrentiva_account_endpoints', array()) as $extra_endpoint) {
			if (is_string($extra_endpoint) && '' !== $extra_endpoint) {
				add_rewrite_endpoint($extra_endpoint, EP_ROOT | EP_PAGES);
			}
		}
	}





	/**
	 * Load assets
	 */
	public static function enqueue_assets(): void
	{
		// Enqueue Notifications (v1.3.3)
		wp_enqueue_style('mhm-rentiva-notifications');

		$endpoint = get_query_var('endpoint');
		if (! is_string($endpoint) || '' === $endpoint) {
			$endpoint = isset($_GET['endpoint']) ? sanitize_text_field(wp_unslash($_GET['endpoint'])) : '';
		}

		// The messages-endpoint asset enqueue (dequeue guard + the account-messages
		// script + localize) used to live here unconditionally. Messaging is a
		// feature of the add-on -- Lite carries no knowledge of its assets or
		// handles any more. The add-on hooks `wp_enqueue_scripts` itself and
		// repeats the same endpoint detection independently.

		// Enqueue Vehicle Interactions on Favorites endpoint (v1.3.3)
		$favorites_slug = self::get_endpoint_slug('favorites', 'rentiva-favorites');
		if ($endpoint === 'favorites' || get_query_var($favorites_slug) !== '') {
			// Through AssetManager, not a bare wp_enqueue_script(): the script is
			// useless without its mhmrentiva_vars payload, and that payload has
			// exactly one definition now.
			\MHMRentiva\Admin\Core\AssetManager::enqueue_vehicle_interactions();
		}

		// Enqueue Account Privacy JS on Dashboard.
		// The three GDPR controls (export / withdraw / delete) are backed by AJAX
		// handlers that ship with the separate add-on; when it is not installed the
		// free plugin registers none of them, so we neither render the controls
		// (see templates/account/dashboard.php) nor load their script — no dead UI.
		if (( $endpoint === 'dashboard' || empty($endpoint) ) && has_action('wp_ajax_mhmrentiva_data_export')) {
			wp_enqueue_script(
				'mhm-rentiva-account-privacy',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/account-privacy.js',
				// account-privacy.js calls MHMRentivaToast.* -- toast.js is
				// only ever auto-loaded where a consumer's own deps declares it.
				array( 'jquery', 'mhm-rentiva-toast' ),
				MHMRENTIVA_VERSION,
				true
			);

			wp_localize_script(
				'mhm-rentiva-account-privacy',
				'mhmRentivaPrivacy',
				array(
					'ajaxUrl' => admin_url('admin-ajax.php'),
					'nonce'   => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_gdpr_nonce'),
					'i18n'    => array(
						'confirmExport'       => __('A request to export your personal data will be created. We will send you a confirmation e-mail.', 'mhm-rentiva'),
						'exportDownloaded'    => __('Your data has been downloaded.', 'mhm-rentiva'),
						'confirmWithdraw'     => __('Are you sure you want to withdraw your consent? This will disable data processing for your account.', 'mhm-rentiva'),
						'processing'          => __('Processing...', 'mhm-rentiva'),
						'withdrawSuccess'     => __('Consent withdrawn successfully!', 'mhm-rentiva'),
						'withdrawError'       => __('An error occurred while withdrawing consent', 'mhm-rentiva'),
						'confirmErasure'      => __('A request to erase your personal data will be created. We will send you a confirmation e-mail.', 'mhm-rentiva'),
						'error'               => __('Error', 'mhm-rentiva'),
						'unknownError'        => __('Unknown error', 'mhm-rentiva'),
					),
				)
			);
		}

		// Enqueue Booking Cancellation JS on Booking Detail
		$view_booking_slug = self::get_endpoint_slug('view_booking', 'view-rentiva-booking');
		if ($endpoint === 'booking-detail' || get_query_var($view_booking_slug) !== '') {
			// The cancel dialog is the shared rvs dialog (rvs-dialog.js); its
			// handle is registered and enqueued here so the dependency resolves.
			\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_dialog();
			wp_enqueue_script(
				'mhm-rentiva-booking-cancellation',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/booking-cancellation.js',
				array( 'mhm-rentiva-rvs-dialog' ),
				MHMRENTIVA_VERSION,
				true
			);

			wp_localize_script(
				'mhm-rentiva-booking-cancellation',
				'mhmRentivaCancellation',
				array(
					'ajaxUrl' => admin_url('admin-ajax.php'),
					'nonce'   => wp_create_nonce('mhmrentiva_cancel_booking_nonce'),
					'i18n'    => array(
						'cancelling' => __('Cancelling...', 'mhm-rentiva'),
						'error'      => __('An error occurred. Please try again.', 'mhm-rentiva'),
						'cancelled'  => __('Your booking has been cancelled successfully.', 'mhm-rentiva'),
					),
				)
			);

			// "Pay Remaining Amount" button (was an inline script in booking-detail.php).
			// The booking id + nonce ride on the button's data attributes.
			wp_enqueue_script(
				'mhm-rentiva-pay-remaining',
				MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/account-pay-remaining.js',
				array(),
				MHMRENTIVA_VERSION,
				true
			);

			wp_localize_script(
				'mhm-rentiva-pay-remaining',
				'mhmRentivaPayRemaining',
				array(
					'ajaxUrl' => admin_url('admin-ajax.php'),
					'i18n'    => array(
						'processing'   => __('Processing...', 'mhm-rentiva'),
						'error'        => __('An error occurred.', 'mhm-rentiva'),
						'payRemaining' => __('Pay Remaining Amount', 'mhm-rentiva'),
					),
				)
			);
		}

		// Account styles and my-account.js load on account pages and endpoints
		// only: nothing leaks onto other pages, and the script's
		// `wp_rest` nonce is no longer printed site-wide.
		$is_account             = self::is_account_page();
		$has_endpoint           = ! empty($endpoint);
		$is_woocommerce_account = function_exists('is_account_page') && is_account_page();

		if (! ( $is_account || $has_endpoint || $is_woocommerce_account )) {
			return;
		}

		self::enqueue_surface_styles(AccountSurface::classify(AccountSurface::current_endpoint_key()));
		self::enqueue_account_script();
	}

	/**
	 * Styles of one account asset class (AccountSurface).
	 *
	 * Class `rvs` loads the `rvs-` account layer only. Class `wc` loads the
	 * page frame and navigation layer only; WooCommerce styles its own content.
	 * Class `legacy` loads the navigation layer plus the old account
	 * stylesheets the extension screens still use.
	 */
	public static function enqueue_surface_styles(string $surface_class): void
	{
		if (AccountSurface::RVS === $surface_class) {
			\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_account();
			return;
		}

		\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_account_nav();

		if (AccountSurface::LEGACY !== $surface_class) {
			return;
		}

		self::enqueue_legacy_account_styles();

		// Kit stat cards (iconless on the front end).
		\MHMRentiva\Admin\Core\AssetManager::enqueue_kit( 'front' );

		wp_enqueue_style(
			'mhm-rentiva-booking-detail',
			MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/booking-detail.css',
			array( 'mhm-rentiva-css-variables' ),
			MHMRENTIVA_VERSION
		);

		wp_enqueue_style(
			'mhm-rentiva-bookings-page',
			MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/bookings-page.css',
			array( 'mhm-rentiva-css-variables' ),
			MHMRENTIVA_VERSION
		);
	}

	/**
	 * The old account stylesheet and the old vehicle card: what an extension's
	 * account shortcode (AbstractAccountShortcode) has always loaded. The one
	 * place my-account.css is enqueued, under one handle.
	 */
	public static function enqueue_legacy_account_styles(): void
	{
		wp_enqueue_style(
			'mhm-rentiva-my-account',
			MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/my-account.css',
			array( 'mhm-rentiva-css-variables' ),
			MHMRENTIVA_VERSION
		);

		// The canonical registration (idempotent), so the handle resolves even
		// where its `init` run has not happened.
		\MHMRentiva\Admin\Core\AssetManager::register_common_assets();
		wp_enqueue_style('mhm-rentiva-vehicle-card-css');
	}

	/**
	 * The my-account.js script and its `mhmRentivaAccount` payload. The single definition:
	 * AbstractAccountShortcode::enqueue_assets() calls this too.
	 */
	public static function enqueue_account_script(): void
	{
		wp_enqueue_script(
			'mhm-rentiva-my-account',
			MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/my-account.js',
			// my-account.js calls MHMRentivaToast.* -- toast.js is only
			// ever auto-loaded where a consumer's own deps declares it.
			array( 'jquery', 'mhm-rentiva-toast' ),
			MHMRENTIVA_VERSION,
			true
		);

		wp_localize_script(
			'mhm-rentiva-my-account',
			'mhmRentivaAccount',
			array(
				'ajaxUrl'     => admin_url('admin-ajax.php'),
				'restUrl'     => rest_url('mhm-rentiva/v1/'),
				'nonce'       => \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_account'),
				// wp_ajax_-only handler: no point minting/printing it for a logged-out visitor.
				'uploadNonce' => is_user_logged_in() ? \MHMRentiva\Frontend\RenderContext::script_nonce('mhmrentiva_upload_receipt') : '',
				'restNonce'   => \MHMRentiva\Frontend\RenderContext::script_nonce('wp_rest'),
				'i18n'        => array(
					'loading'                => __('Loading...', 'mhm-rentiva'),
					'error'                  => __('An error occurred.', 'mhm-rentiva'),
					'success'                => __('Success!', 'mhm-rentiva'),
					'confirm'                => __('Are you sure?', 'mhm-rentiva'),
					'uploading'              => __('Uploading...', 'mhm-rentiva'),
					'upload_success'         => __('Receipt uploaded successfully.', 'mhm-rentiva'),
					'upload_error'           => __('Receipt upload failed.', 'mhm-rentiva'),
					'confirm_remove_receipt' => __('Are you sure you want to remove this receipt?', 'mhm-rentiva'),
					'savedSuccessfully'      => __('Account details saved successfully.', 'mhm-rentiva'),
					'removedFromFavorites'   => __('Vehicle removed from favorites.', 'mhm-rentiva'),
					'addedToFavorites'       => __('Vehicle added to favorites.', 'mhm-rentiva'),
					'favoritesCleared'       => __('All favorites cleared.', 'mhm-rentiva'),
					'passwords_do_not_match' => __('Passwords do not match.', 'mhm-rentiva'),
					'cancel_changes_confirm' => __('Are you sure you want to cancel changes?', 'mhm-rentiva'),
					'no_favorites'           => __('No favorite vehicles yet.', 'mhm-rentiva'),
					'login_required'         => __('You can add vehicles to favorites using the heart icon.', 'mhm-rentiva'),
					'save_changes'           => __('Save Changes', 'mhm-rentiva'),
					'favorites_count_single' => __('vehicle in your favorites', 'mhm-rentiva'),
					'favorites_count_plural' => __('vehicles in your favorites', 'mhm-rentiva'),
				),
			)
		);
	}

	/**
	 * Are we on My Account page?
	 */
	private static function is_account_page(): bool
	{
		// WooCommerce My Account page (plugin renders via endpoint hooks here)
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}

		global $post;

		if (! $post) {
			return false;
		}

		// Standalone shortcode pages
		return has_shortcode($post->post_content, 'rentiva_my_bookings') ||
			has_shortcode($post->post_content, 'rentiva_my_favorites') ||
			has_shortcode($post->post_content, 'rentiva_payment_history');
	}

	/**
	 * Login redirect — route users by role after authentication.
	 *
	 * Admin    → default (wp-admin)
	 * Customer → WC My Account (/hesabim/)
	 */
	public static function login_redirect(string $redirect_to, string $request, $user): string
	{
		if (! is_a($user, 'WP_User')) {
			return $redirect_to;
		}

		// Admins go to wp-admin (default behaviour)
		if ($user->has_cap('manage_options')) {
			return $redirect_to;
		}

		// Customers go to My Account
		if (get_user_meta($user->ID, 'mhmrentiva_customer', true)) {
			return self::get_account_url();
		}

		return $redirect_to;
	}

	/**
	 * Override wp_login_url() to point to WC My Account login form.
	 *
	 * Affects every wp_login_url() call site-wide (VendorApply, VehiclesList,
	 * SessionManager, etc.) so they all use the WC form instead of wp-login.php.
	 * Admin-initiated requests (AJAX, REST, wp-admin) are excluded.
	 *
	 * @param string $login_url  The default wp-login.php URL.
	 * @param string $redirect   Where to redirect after login.
	 * @param bool   $force_reauth Whether to force re-authentication.
	 */
	public static function override_login_url(string $login_url, string $redirect, bool $force_reauth): string
	{
		unset($force_reauth);

		// Don't override for admin/AJAX/REST contexts
		if (is_admin() || wp_doing_ajax() || ( defined('REST_REQUEST') && REST_REQUEST )) {
			return $login_url;
		}

		$wc_login = self::get_wc_login_url();
		if ($wc_login === '') {
			return $login_url;
		}

		if ($redirect !== '') {
			$wc_login = add_query_arg('redirect_to', rawurlencode($redirect), $wc_login);
		}

		return $wc_login;
	}

	/**
	 * Redirect wp-login.php to WC My Account for non-admin visitors.
	 *
	 * Admins and POST requests (actual login form submissions) are not redirected.
	 */
	public static function redirect_wp_login(): void
	{
		// Allow POST (form submission) — WP handles auth, then login_redirect takes over
		$request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
		if ($request_method === 'POST') {
			return;
		}

		// Allow specific actions that need wp-login.php (password reset, registration, logout confirmation)
		$action          = isset($_GET['action']) ? sanitize_text_field(wp_unslash($_GET['action'])) : '';
		$allowed_actions = array( 'logout', 'lostpassword', 'rp', 'resetpass', 'confirmaction' );
		if (in_array($action, $allowed_actions, true)) {
			return;
		}

		// Already logged-in admin — let WP handle normally
		if (is_user_logged_in() && current_user_can('manage_options')) {
			return;
		}

		$wc_login = self::get_wc_login_url();
		if ($wc_login === '') {
			return;
		}

		// Preserve redirect_to parameter
		$redirect_to = isset($_GET['redirect_to']) ? sanitize_url(wp_unslash($_GET['redirect_to'])) : '';
		if ($redirect_to !== '') {
			$wc_login = add_query_arg('redirect_to', rawurlencode($redirect_to), $wc_login);
		}

		wp_safe_redirect($wc_login);
		exit;
	}

	/**
	 * Get WooCommerce My Account URL (login form).
	 */
	private static function get_wc_login_url(): string
	{
		// wc_get_page_permalink() returns the home URL when the account page is missing, which
		// sent wp-login.php (and every login link) to a page with no login form. Only a real
		// account page counts; otherwise WordPress keeps its own login.
		return self::get_woocommerce_account_permalink();
	}

	/**
	 * Logout redirect
	 */
	public static function logout_redirect(string $redirect_to, string $requested_redirect_to, $user): string
	{
		unset($user);

		// If logging out from My Account, redirect to homepage
		$account_url  = self::get_account_url();
		$account_path = wp_parse_url($account_url, PHP_URL_PATH);

		if (is_string($account_path) && $account_path !== '' && strpos($requested_redirect_to, $account_path) !== false) {
			return home_url('/');
		}

		return $redirect_to;
	}

	/**
	 * Where a customer signs in: the WooCommerce account page (its login form), else the
	 * WordPress login. No Rentiva shortcode renders a login form.
	 */
	public static function get_login_url(): string
	{
		$account_url = self::get_woocommerce_account_permalink();

		return '' !== $account_url ? $account_url : wp_login_url();
	}

	/**
	 * Where a visitor registers, or '' when the site offers no way to.
	 *
	 * With a WooCommerce account page, wp-login.php (registration included) is sent to that
	 * page, so registration exists only when WooCommerce's own account registration is on.
	 * Without one, the WordPress registration screen, when the site allows it.
	 */
	public static function get_register_url(): string
	{
		$account_url = self::get_woocommerce_account_permalink();
		/** This filter is documented in AccountController::register(). */
		if ('' !== $account_url && (bool) apply_filters('mhmrentiva_takeover_login', true)) {
			return 'yes' === get_option('woocommerce_enable_myaccount_registration') ? $account_url : '';
		}

		return get_option('users_can_register') ? wp_registration_url() : '';
	}

	/**
	 * Permalink of the WooCommerce account page, or '' when there is none.
	 */
	private static function get_woocommerce_account_permalink(): string
	{
		if (! function_exists('wc_get_page_id')) {
			return '';
		}

		$account_page_id = (int) \wc_get_page_id('myaccount');
		$permalink       = $account_page_id > 0 ? get_permalink($account_page_id) : false;

		return is_string($permalink) ? $permalink : '';
	}

	/**
	 * Get My Account URL
	 */
	public static function get_account_url(): string
	{
		// If WooCommerce exists, use WooCommerce My Account URL
		if (class_exists('WooCommerce') && function_exists('wc_get_page_id')) {
			$account_page_id = \wc_get_page_id('myaccount');
			if ($account_page_id && $account_page_id > 0) {
				$permalink = get_permalink($account_page_id);
				if (is_string($permalink) && $permalink !== '') {
					return $permalink;
				}
			}
		}

		// No Rentiva shortcode renders the account (rentiva_my_account was never registered;
		// looking it up only returned the home page and raised a "no page found" admin notice).
		return home_url('/');
	}

	/**
	 * AJAX: Clear all favorites
	 */
	public static function ajax_clear_favorites(): void
	{
		$nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
		if (! wp_verify_nonce($nonce, 'mhmrentiva_account')) {
			wp_send_json_error(array( 'message' => __('Security error.', 'mhm-rentiva') ), 400);
		}

		if (! is_user_logged_in()) {
			wp_send_json_error(array( 'message' => __('You must be logged in', 'mhm-rentiva') ), 403);
		}

		$user_id = get_current_user_id();
		delete_user_meta($user_id, 'mhmrentiva_favorites');

		wp_send_json_success(
			array(
				'message'         => __('All favorites cleared', 'mhm-rentiva'),
				'favorites_count' => 0,
			)
		);
	}

	/**
	 * May a bank receipt be uploaded for this booking?
	 *
	 * Only while no money has arrived through any channel and the booking is
	 * still waiting (`pending_payment` or `pending`). A paid order, an offline
	 * payment, or a mixed-currency pair (paid() reads 0 there, the orders do
	 * not) all close it: the balance is paid online ("Pay remaining") or at
	 * pickup, never by a second transfer slip. The single rule for the detail
	 * page, the payment history and the upload handler.
	 */
	public static function receipt_upload_allowed(int $booking_id, ?\MHMRentiva\Admin\Payment\Core\PaymentState $state = null): bool
	{
		if ($booking_id <= 0) {
			return false;
		}

		// Paid when the vehicle is handed over: there is no transfer to prove.
		if (\MHMRentiva\Admin\Payment\Pickup\PayAtPickup::is_marked($booking_id)) {
			return false;
		}

		// A remainder collected online is paid through the site, never by a slip.
		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			return false;
		}

		$status = \MHMRentiva\Admin\Booking\Core\Status::get($booking_id);
		if (! in_array($status, array( \MHMRentiva\Admin\Booking\Core\Status::PENDING_PAYMENT, \MHMRentiva\Admin\Booking\Core\Status::PENDING ), true)) {
			return false;
		}

		$state = $state ?? \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id);

		return ! ( $state->paid() > 0 || array() !== $state->orders() || $state->isMixedCurrency() );
	}

	/** A bank receipt is a photo or a PDF: 5 MB, as a contact form attachment. */
	public const MAX_RECEIPT_BYTES = 5242880;

	/**
	 * The largest receipt accepted: MAX_RECEIPT_BYTES (filter
	 * `mhmrentiva_receipt_max_bytes`), never above what WordPress itself
	 * accepts -- the same rule as ContactForm::max_attachment_bytes().
	 */
	public static function max_receipt_bytes(): int
	{
		$cap = min(
			(int) apply_filters('mhmrentiva_receipt_max_bytes', self::MAX_RECEIPT_BYTES),
			(int) wp_max_upload_size()
		);
		if (is_multisite() && ! get_site_option('upload_space_check_disabled')) {
			$cap = min($cap, KB_IN_BYTES * (int) get_site_option('fileupload_maxk', 1500));
		}

		return max(1, $cap);
	}

	/**
	 * AJAX: Upload payment receipt (deposit slip)
	 */
	public static function ajax_upload_receipt(): void
	{
		if (! is_user_logged_in()) {
			wp_send_json_error(array( 'message' => __('You must be logged in.', 'mhm-rentiva') ), 403);
		}

		$nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
		if (! wp_verify_nonce($nonce, 'mhmrentiva_upload_receipt')) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ), 400);
		}

		$user_id    = get_current_user_id();
		$booking_id = isset($_POST['booking_id']) ? (int) $_POST['booking_id'] : 0;
		if ($booking_id <= 0) {
			wp_send_json_error(array( 'message' => __('Invalid booking ID.', 'mhm-rentiva') ), 400);
		}

		// Ownership check, routed through the one place that also verifies the id
		// really names a booking. The previous inline check omitted that, so
		// `edit_post` resolved normally on any other post type -- a contributor
		// passed the gate on their own draft, reached media_handle_upload() (an
		// effective upload_files they do not hold) and wrote receipt meta onto it.
		if (! self::can_access_receipt($booking_id, $user_id)) {
			wp_send_json_error(array( 'message' => __('You are not allowed to upload for this booking.', 'mhm-rentiva') ), 403);
		}

		// The one dekont rule, enforced here and not only by hiding
		// the button: once money has arrived, or the booking is no longer
		// waiting, no slip is accepted.
		if (! self::receipt_upload_allowed($booking_id)) {
			wp_send_json_error(array( 'message' => __('A receipt cannot be uploaded for this booking.', 'mhm-rentiva') ), 400);
		}

		if (empty($_FILES['receipt'])) {
			wp_send_json_error(array( 'message' => __('No file uploaded.', 'mhm-rentiva') ), 400);
		}

		// Allow only images/pdf. Keyed extension => mime type, the orientation
		// wp_check_filetype_and_ext() expects, because this array is handed to
		// _wp_handle_upload() as $overrides['mimes'] (the previous
		// mime => extension shape was only ever an isset() lookup table here and
		// silently rejects every upload if passed to core as-is).
		$allowed_mimes = array(
			'jpg|jpeg' => 'image/jpeg',
			'png'      => 'image/png',
			'pdf'      => 'application/pdf',
		);

		// The upload is handed to core by FIELD NAME, so this plugin never reads
		// $_FILES itself. That is deliberate and it is the only shape here that is
		// both correct and clean:
		//
		//   - wp_magic_quotes() slashes $_GET/$_POST/$_COOKIE/$_SERVER but leaves
		//     $_FILES alone, so wp_unslash() on a member would eat real
		//     backslashes out of a filename;
		//   - `tmp_name` is a path PHP generated, not user text, so running it
		//     through sanitize_text_field() would corrupt a legitimate path (that
		//     function strips %XX sequences and trims) -- yet leaving it raw is a
		//     ValidatedSanitizedInput error, since a sanitizer is exactly what the
		//     sniff looks for.
		//
		// media_handle_upload() reads the superglobal inside core, applies the
		// same allow-list through $overrides['mimes'] (wp_check_filetype_and_ext()
		// runs inside _wp_handle_upload()), and creates the attachment plus its
		// metadata -- which is precisely what this handler used to do by hand.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// The size limit, on core's own prefilter (it runs before the file is
		// moved), for this one upload only.
		$limit   = self::max_receipt_bytes();
		$too_big = static function (array $file) use ($limit): array {
			if (empty($file['error']) && (int) ( $file['size'] ?? 0 ) > $limit) {
				$file['error'] = sprintf(
					/* translators: %s: largest receipt size, e.g. "5 MB". */
					__('The receipt is too large. The maximum size is %s.', 'mhm-rentiva'),
					size_format($limit)
				);
			}
			return $file;
		};
		add_filter('wp_handle_upload_prefilter', $too_big);
		try {
			$attach_id = media_handle_upload(
				'receipt',
				0,
				array(),
				array(
					'test_form'                => false,
					'mimes'                    => $allowed_mimes,
					// Financial data in a publicly served directory: the stored name
					// must not be derivable from what the customer uploaded.
					'unique_filename_callback' => array( self::class, 'randomize_receipt_filename' ),
				)
			);
		} finally {
			remove_filter('wp_handle_upload_prefilter', $too_big);
		}
		if (is_wp_error($attach_id)) {
			wp_send_json_error(array( 'message' => $attach_id->get_error_message() ), 400);
		}

		// media_handle_upload() leaves the attachment parentless and 'inherit',
		// which core treats as public -- a receipt would then be enumerable
		// through the unauthenticated /wp/v2/media collection. Restrict it before
		// it is recorded on the booking.
		self::harden_receipt_attachment($attach_id, $booking_id);

		// Replacing a receipt must not orphan the previous file: overwriting the
		// meta alone would leave it in the uploads tree indefinitely -- unreachable
		// through the UI but still served, and under its old predictable name if it
		// was uploaded before 6.0.3.
		$previous_attachment = (int) get_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id', true);
		if ($previous_attachment > 0 && $previous_attachment !== (int) $attach_id) {
			wp_delete_attachment($previous_attachment, true);
		}

		// Save to booking meta
		update_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id', $attach_id);
		update_post_meta($booking_id, '_mhmrentiva_receipt_status', 'submitted');
		update_post_meta($booking_id, '_mhmrentiva_receipt_uploaded_by', $user_id);
		update_post_meta($booking_id, '_mhmrentiva_receipt_uploaded_at', current_time('mysql'));

		wp_send_json_success(
			array(
				'message'       => __('Receipt uploaded successfully.', 'mhm-rentiva'),
				'attachment_id' => $attach_id,
				// Guarded endpoint, not the raw uploads path.
				'url'           => self::get_receipt_url($booking_id),
			)
		);
	}

	/**
	 * Nonce-carrying URL for viewing a booking's receipt through the guarded
	 * endpoint, rather than the raw uploads path.
	 */
	public static function get_receipt_url(int $booking_id): string
	{
		if ($booking_id <= 0) {
			return '';
		}

		return add_query_arg(
			array(
				'action'     => 'mhmrentiva_view_receipt',
				'booking_id' => $booking_id,
				'_wpnonce'   => wp_create_nonce('mhmrentiva_receipt_' . $booking_id),
			),
			admin_url('admin-ajax.php')
		);
	}

	/**
	 * What the customer is told when the receipt file is gone: the file is, the
	 * booking is not.
	 */
	public static function missing_receipt_message(): string
	{
		return __('The receipt file for this booking is not available. Your booking is not affected. Contact us if you need a copy.', 'mhm-rentiva');
	}

	/**
	 * The receipt link opens in a new tab and its handler is AJAX, outside the
	 * theme. A themed answer is the booking's own page with a notice, so the
	 * notice is queued and the page to go to is returned. Without WooCommerce's
	 * notices there is nowhere to put it: '' sends the caller to a plain page.
	 */
	public static function report_missing_receipt(int $booking_id): string
	{
		if (! function_exists('wc_add_notice') || ! function_exists('WC') || ! \WC()->session) {
			return '';
		}

		\wc_add_notice(self::missing_receipt_message(), 'error');

		return self::get_booking_view_url($booking_id);
	}

	/**
	 * Deliver a receipt to someone entitled to see it.
	 *
	 * Thin by design: every decision it makes is delegated to
	 * can_access_receipt(), which is unit-tested, because this method ends in
	 * exit and PHPUnit cannot execute past that (feedback_admin_handler_test_seam).
	 * The only untrusted input is booking_id; the attachment is resolved from the
	 * booking's own meta, so no caller-supplied path ever reaches the filesystem.
	 */
	public static function stream_receipt(): void
	{
		$booking_id = isset($_GET['booking_id']) ? (int) $_GET['booking_id'] : 0;
		$nonce      = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

		if ($booking_id <= 0 || ! wp_verify_nonce($nonce, 'mhmrentiva_receipt_' . $booking_id)) {
			wp_die(esc_html__('Security check failed.', 'mhm-rentiva'), '', array( 'response' => 403 ));
		}

		if (! self::can_access_receipt($booking_id, get_current_user_id())) {
			wp_die(esc_html__('You are not allowed to view this receipt.', 'mhm-rentiva'), '', array( 'response' => 403 ));
		}

		$attachment_id = (int) get_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id', true);
		$path          = $attachment_id > 0 ? get_attached_file($attachment_id) : '';

		if (! $path || ! file_exists($path)) {
			$back = self::report_missing_receipt($booking_id);
			if ('' !== $back) {
				wp_safe_redirect($back);
				exit;
			}
			wp_die(esc_html(self::missing_receipt_message()), esc_html__('Receipt not found', 'mhm-rentiva'), array( 'response' => 404 ));
		}

		$mime = get_post_mime_type($attachment_id);

		header('Content-Type: ' . ( $mime ?: 'application/octet-stream' ));
		header('Content-Length: ' . (string) filesize($path));
		header('Content-Disposition: inline; filename="' . basename($path) . '"');
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: private, no-store');

		// SUPPRESSION, DELIBERATE AND MEASURED -- treat this as a review-queue item,
		// not as a solved problem.
		//
		// Serving a binary file needs either readfile()/fpassthru() (which trip
		// WordPress.WP.AlternativeFunctions) or reading it into memory and echoing
		// it (which trips WordPress.Security.EscapeOutput -- escaping would corrupt
		// the bytes). Both were measured against the stricter ruleset: each produces exactly one
		// ERROR, so there is no shape of this operation that the ruleset accepts and no
		// suppression-free version to write. The narrower cost is chosen here:
		// streaming, so a large receipt is never held in memory.
		//
		// Scope note: WordPress.org's own Plugin Check, run with the plugin_repo
		// category it actually reviews against, reports nothing here -- measured,
		// not assumed. The warning exists only in a wider ruleset.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- See the note above: both alternatives produce one error each under that wider ruleset; this one does not buffer the file.
		readfile($path);
		exit;
	}

	/**
	 * Whether $user_id may see the receipt attached to $booking_id.
	 *
	 * Split out as a pure method because the delivery handler around it ends in
	 * exit, which PHPUnit cannot catch; keeping the decision separate keeps it
	 * testable. Ownership is read from _mhmrentiva_customer_user_id, NOT
	 * post_author -- Handler::create_booking() writes 'post_author' => 1 for every
	 * online booking, so post_author is never the customer.
	 */
	public static function can_access_receipt(int $booking_id, int $user_id): bool
	{
		if ($booking_id <= 0 || $user_id <= 0) {
			return false;
		}

		if (get_post_type($booking_id) !== 'mhmrentiva_booking') {
			return false;
		}

		$booking_customer = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		if ($booking_customer > 0 && $booking_customer === $user_id) {
			return true;
		}

		// Staff reviewing a submitted receipt.
		return user_can($user_id, 'edit_post', $booking_id);
	}

	/**
	 * Stored filename for an uploaded receipt.
	 *
	 * Handed to WordPress as $overrides['unique_filename_callback'], so core calls
	 * it as ($dir, $name, $ext) from wp_unique_filename() and uses the return
	 * value verbatim.
	 *
	 * A receipt marked `private` is hidden from the REST media collection but the
	 * file itself is still served straight off disk by the web server -- post
	 * status is not access control for /wp-content/uploads. Discarding the
	 * customer-supplied name and substituting crypto-random entropy is what makes
	 * the direct URL unguessable.
	 */
	public static function randomize_receipt_filename(string $dir, string $name, string $ext): string
	{
		$extension = '' !== $ext
			? $ext
			: ( '' !== pathinfo($name, PATHINFO_EXTENSION) ? '.' . pathinfo($name, PATHINFO_EXTENSION) : '' );

		// random_bytes() rather than wp_generate_password(): the latter passes its
		// output through the `random_password` filter, so a password-policy plugin
		// could observe -- or shorten -- the name that is protecting this file.
		// 16 bytes is 128 bits, well past guessing.
		do {
			$candidate = 'receipt-' . bin2hex(random_bytes(16)) . $extension;
		} while (file_exists(trailingslashit($dir) . $candidate));

		return $candidate;
	}

	/**
	 * Restrict a freshly uploaded receipt so it cannot be enumerated anonymously.
	 *
	 * WordPress' media_handle_upload() creates the attachment with post_parent 0
	 * and the default 'inherit' status, and core treats a parentless attachment
	 * as public: it is returned by the unauthenticated /wp/v2/media collection.
	 * A payment receipt is customer financial data, so it is marked private and
	 * re-parented to its booking. Anonymous callers no longer see it in the REST
	 * media listing.
	 *
	 * This is one layer of three, and on its own it protects very little: post
	 * status is not access control for a file the web server hands out directly.
	 * The other two are randomize_receipt_filename() (the direct URL cannot be
	 * guessed) and get_receipt_url()/stream_receipt() (every link the UI produces
	 * goes through an authenticated, ownership-checked endpoint).
	 */
	public static function harden_receipt_attachment(int $attachment_id, int $booking_id): void
	{
		wp_update_post(
			array(
				'ID'          => $attachment_id,
				'post_status' => 'private',
				'post_parent' => $booking_id,
			)
		);
	}

	/**
	 * AJAX: Remove payment receipt
	 */
	public static function ajax_remove_receipt(): void
	{
		if (! is_user_logged_in()) {
			wp_send_json_error(array( 'message' => __('You must be logged in.', 'mhm-rentiva') ), 403);
		}

		$nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
		if (! wp_verify_nonce($nonce, 'mhmrentiva_upload_receipt')) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ), 400);
		}

		$user_id    = get_current_user_id();
		$booking_id = isset($_POST['booking_id']) ? (int) $_POST['booking_id'] : 0;

		if ($booking_id <= 0) {
			wp_send_json_error(array( 'message' => __('Invalid booking ID.', 'mhm-rentiva') ), 400);
		}

		// Same gate as the upload handler, including the entity check: without it
		// `edit_post` resolves on any post type and the caller detaches and
		// permanently deletes an attachment on content that is not a booking.
		if (! self::can_access_receipt($booking_id, $user_id)) {
			wp_send_json_error(array( 'message' => __('You are not allowed to remove receipt for this booking.', 'mhm-rentiva') ), 403);
		}

		// Same rule as the upload: once money arrived or the booking
		// stopped waiting, the customer cannot delete the slip -- the button being
		// hidden is not the gate. Staff keep their access.
		if (! self::receipt_upload_allowed($booking_id) && ! ( 'mhmrentiva_booking' === get_post_type($booking_id) && current_user_can('edit_post', $booking_id) )) {
			wp_send_json_error(array( 'message' => __('A receipt cannot be uploaded for this booking.', 'mhm-rentiva') ), 400);
		}

		$attachment_id = (int) get_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id', true);
		if (! $attachment_id) {
			wp_send_json_error(array( 'message' => __('No receipt found to remove.', 'mhm-rentiva') ), 404);
		}

		// Remove attachment
		$deleted = wp_delete_attachment($attachment_id, true);

		if ($deleted) {
			// Clean up meta
			delete_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id');
			delete_post_meta($booking_id, '_mhmrentiva_receipt_status');
			delete_post_meta($booking_id, '_mhmrentiva_receipt_uploaded_by');
			delete_post_meta($booking_id, '_mhmrentiva_receipt_uploaded_at');

			wp_send_json_success(array( 'message' => __('Receipt removed successfully.', 'mhm-rentiva') ));
		} else {
			wp_send_json_error(array( 'message' => __('Failed to remove receipt file.', 'mhm-rentiva') ), 500);
		}
	}


	/**
	 * AJAX: Update account
	 */
	public static function ajax_update_account(): void
	{
		/*
		 * Guards and every wp_send_json_* stay OUTSIDE the try. wp_send_json_*
		 * ends the request through wp_die(), and a catch(Exception) around it
		 * swallows that terminator and appends a second, contradictory JSON
		 * document -- which is why this endpoint could not be measured at all.
		 * The try below wraps only the work that can genuinely throw.
		 */

		// Nonce verification
		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), 'mhmrentiva_account')) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ));
		}

		// Login check
		if (! is_user_logged_in()) {
			wp_send_json_error(array( 'message' => __('Please login.', 'mhm-rentiva') ));
		}

		// Profile editing check
		$profile_editable = \MHMRentiva\Admin\Settings\Core\SettingsCore::get('mhmrentiva_customer_profile_editable', '1');
		if ($profile_editable !== '1') {
			wp_send_json_error(array( 'message' => __('Profile editing is currently disabled.', 'mhm-rentiva') ));
		}

		// null, not '': a WP_Error whose message happens to be empty must still
		// be an error, not a silent success.
		$error = null;

		try {
			$user_id = get_current_user_id();

			// Get and sanitize data - apply wp_unslash() before sanitization
			$display_name = isset($_POST['display_name']) ? sanitize_text_field(wp_unslash( (string) $_POST['display_name'])) : '';
			$first_name   = isset($_POST['first_name']) ? sanitize_text_field(wp_unslash( (string) $_POST['first_name'])) : '';
			$last_name    = isset($_POST['last_name']) ? sanitize_text_field(wp_unslash( (string) $_POST['last_name'])) : '';
			$phone        = isset($_POST['phone']) ? sanitize_text_field(wp_unslash( (string) $_POST['phone'])) : '';
			$address      = \MHMRentiva\Admin\Core\Security\VerifiedRequest::from($_POST)->textarea('address');

			// Update user information
			$user_data = array(
				'ID' => $user_id,
			);

			if (! empty($display_name)) {
				$user_data['display_name'] = $display_name;
			}
			if (! empty($first_name)) {
				$user_data['first_name'] = $first_name;
			}
			if (! empty($last_name)) {
				$user_data['last_name'] = $last_name;
			}

			// Unslashed once on input; wp_update_user() unslashes again.
			$result = wp_update_user(wp_slash($user_data));

			if (is_wp_error($result)) {
				$error = (string) $result->get_error_message();
			} else {
				// Update meta information
				if (! empty($phone)) {
					update_user_meta($user_id, 'mhmrentiva_phone', wp_slash($phone));
				}
				if (! empty($address)) {
					update_user_meta($user_id, 'mhmrentiva_address', wp_slash($address));
				}
			}
		} catch (\Exception $e) {
			$error = __('An error occurred while updating your account.', 'mhm-rentiva');
		}

		if (null !== $error) {
			wp_send_json_error(array( 'message' => $error ));
		}

		wp_send_json_success(
			array(
				'message' => __('Account updated successfully.', 'mhm-rentiva'),
			)
		);
	}

	/**
	 * AJAX: Add favorite
	 */
	/**
	 * AJAX: Add favorite
	 *
	 * @deprecated 1.3.3 Use mhmrentiva_toggle_favorite via FavoritesService
	 */
	public static function ajax_add_favorite(): void
	{
		// Forward to shared service logic or just die if dead?
		// Since JS is cleaned up, this shouldn't be called.
		// We'll return error to signal deprecation if hit.
		wp_send_json_error(array( 'message' => __('This endpoint is deprecated. Please refresh your page.', 'mhm-rentiva') ), 410);
	}

	/**
	 * AJAX: Remove favorite
	 */
	/**
	 * AJAX: Remove favorite
	 *
	 * @deprecated 1.3.3 Use mhmrentiva_toggle_favorite via FavoritesService
	 */
	public static function ajax_remove_favorite(): void
	{
		wp_send_json_error(array( 'message' => __('This endpoint is deprecated. Please refresh your page.', 'mhm-rentiva') ), 410);
	}



	/**
	 * Handle communication preferences update
	 */
	public static function handle_communication_preferences(): void
	{
		if (! is_user_logged_in()) {
			return;
		}

		if (! isset($_POST['update_comm_preferences'])) {
			return;
		}

		// Nonce check
		if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['comm_prefs_nonce'] ?? '')), 'update_comm_preferences')) {
			wp_die(esc_html__('Security check failed.', 'mhm-rentiva'));
			// PHPStan calls this unreachable and it is right today: wp_die()
			// does not return. It stays as the guard for the day this handler
			// moves behind a wrapper, or a test/CLI wp_die handler is installed
			// that DOES return -- the wp_send_json_* fall-through class the
			// tree already carries 160 members of. The cost is one dead line;
			// the cost of removing it is a nonce failure that keeps going.
			// Carried in phpstan-baseline.neon as deadCode.unreachable, count 2.
			return;
		}

		$user_id = get_current_user_id();

		// Update communication preferences
		$welcome_email         = isset($_POST['welcome_email']) ? '1' : '0';
		$booking_notifications = isset($_POST['booking_notifications']) ? '1' : '0';
		$marketing_emails      = isset($_POST['marketing_emails']) ? '1' : '0';

		update_user_meta($user_id, 'mhmrentiva_welcome_email', $welcome_email);
		update_user_meta($user_id, 'mhmrentiva_booking_notifications', $booking_notifications);
		update_user_meta($user_id, 'mhmrentiva_marketing_emails', $marketing_emails);

		// Redirect back to dashboard with success message
		wp_safe_redirect(add_query_arg('comm_prefs_updated', '1', self::get_account_url()));
		exit;
	}

	/**
	 * AJAX: Cancel Booking
	 * Handles booking cancellation requests from frontend
	 */
	public static function ajax_cancel_booking(): void
	{
		// Check if user is logged in
		if (! is_user_logged_in()) {
			wp_send_json_error(
				array(
					'message' => __('You must be logged in to cancel a booking.', 'mhm-rentiva'),
				),
				403
			);
		}

		// Verify nonce
		$nonce = sanitize_text_field(wp_unslash($_POST['nonce'] ?? ''));
		if (! wp_verify_nonce($nonce, 'mhmrentiva_cancel_booking_nonce')) {
			wp_send_json_error(
				array(
					'message' => __('Security verification failed. Please refresh and try again.', 'mhm-rentiva'),
				),
				400
			);
		}

		// Get booking ID
		$booking_id = isset($_POST['booking_id']) ? absint($_POST['booking_id']) : 0;
		if ($booking_id === 0) {
			wp_send_json_error(
				array(
					'message' => __('Invalid booking ID.', 'mhm-rentiva'),
				),
				400
			);
		}

		// Get cancellation reason (optional)
		$reason = \MHMRentiva\Admin\Core\Security\VerifiedRequest::from($_POST)->textarea('reason');

		// Get current user ID
		$user_id = get_current_user_id();

		// Use CancellationHandler to process cancellation
		$result = CancellationHandler::cancel_booking($booking_id, $user_id, $reason, false, false, 'customer_account');

		if (is_wp_error($result)) {
			wp_send_json_error(
				array(
					'message' => $result->get_error_message(),
				),
				400
			);
		}

		// Past this point CancellationHandler::cancel_booking() has already
		// committed the cancellation -- a post-commit problem (a mail/refund/
		// integrator throwable, or a refund that itself ended in 'failed')
		// is "cancelled, with problems", never a reason to tell the customer
		// the cancellation failed.
		wp_cache_delete($booking_id, 'post_meta');

		if (! empty($result['problems']) || RefundStatus::FAILED === RefundStatus::get($booking_id)) {
			// "See the refund status on this screen" is an
			// admin-facing sentence -- DepositManagementAjax::cancel_booking()
			// uses the identical string correctly, because that screen has a
			// refund-status meta box to look at. My Account has no such
			// panel; the customer here needs to be told what actually
			// happens next, not sent looking for something that is not on
			// their screen.
			wp_send_json_success(
				array(
					'message'    => __('Booking cancelled, but the refund could not be completed automatically. We will contact you separately about your refund.', 'mhm-rentiva'),
					'booking_id' => $booking_id,
				)
			);
			// Slice 5 added this line, and with it the baseline's silent 1 -> 2.
			// Same reasoning as the wp_die() guard in
			// handle_communication_preferences(): wp_send_json_success() ends
			// the request today, so PHPStan is correct that nothing follows --
			// but this return is what stops the success payload below from ALSO
			// being sent the day this code sits behind a wrapper that returns.
			return;
		}

		// Success
		wp_send_json_success(
			array(
				'message'    => __('Booking cancelled successfully. A confirmation email has been sent.', 'mhm-rentiva'),
				'booking_id' => $booking_id,
			)
		);
	}
	/**
	 * Get booking view URL
	 * Handles both standalone and WooCommerce environments
	 *
	 * @param int $booking_id Booking ID
	 * @return string URL
	 */
	public static function get_booking_view_url(int $booking_id): string
	{
		// WooCommerce Integration
		if (class_exists('WooCommerce') && function_exists('wc_get_endpoint_url')) {
			// Get base bookings URL
			// Get view booking URL
			$view_slug = self::get_endpoint_slug('view_booking', 'view-vehicle-booking');
			return \wc_get_endpoint_url($view_slug, (string) $booking_id, \wc_get_page_permalink('myaccount'));
		}

		// Standalone
		return add_query_arg(
			array(
				'action' => 'view_booking',
				'id'     => $booking_id,
			),
			self::get_account_url()
		);
	}
}
