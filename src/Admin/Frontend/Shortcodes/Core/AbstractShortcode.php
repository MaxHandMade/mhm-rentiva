<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes\Core;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded application queries are intentional in this module.




use MHMRentiva\Admin\Core\Utilities\Templates;
use Exception;



/**
 * Enhanced Abstract Shortcode Base Class
 *
 * Enhanced common structure and methods for all shortcode classes.
 * Prevents code repetition, improves performance and ensures consistency.
 */
abstract class AbstractShortcode {

	/**
	 * Prefix every public query var this plugin puts on WordPress's global
	 * `query_vars` whitelist must carry.
	 *
	 * `query_vars` is a site-wide namespace shared with core and every other
	 * plugin, so a bare `sort`/`brand`/`seats` registered there is a collision
	 * waiting to happen (and something a WP.org review flags). The prefix keeps the
	 * plugin's names in its own corner of that namespace.
	 */
	public const QUERY_VAR_PREFIX = 'mhmrentiva_';

	/**
	 * Template-data key carrying the preview badge text (see render_template()).
	 */
	public const PREVIEW_BADGE_KEY = '_preview_badge';

	/**
	 * Maps a logical filter key to the name it carries on the wire.
	 *
	 * This is the single mapping point between the readable keys used inside the
	 * code (`min_price`, `pickup_date`, ...) and the prefixed names that appear
	 * in URLs, in `name=` attributes and on the `query_vars` whitelist. Both the
	 * emission side (templates) and the read side (get_text()/get_int()/...) go
	 * through it, so the two cannot drift apart.
	 *
	 * WordPress core's own public query vars -- `page` above all -- are NOT
	 * passed through here: they belong to core, are already registered, and must
	 * stay unprefixed.
	 *
	 * @param string $logical Logical filter key, e.g. 'min_price'.
	 * @return string On-the-wire query-var name, e.g. 'mhmrentiva_min_price'.
	 */
	public static function query_var(string $logical): string
	{
		return self::QUERY_VAR_PREFIX . $logical;
	}

	// Shortcode cache
	private static array $shortcode_cache = array();

	// Asset enqueue tracking
	private static array $enqueued_assets = array();

	/**
	 * Opt-in to the front-end standard: a subclass that sets this to true renders
	 * inside `<div class="rvs-shell" data-rvs-shortcode="<tag>">` and loads the
	 * `rvs-` styles. Only the outermost flagged render is wrapped.
	 */
	protected static bool $rvs_shell = false;

	/**
	 * Flagged renders in progress. Separate from RenderContext's scope depth,
	 * which counts every shortcode: a flagged shortcode inside an unflagged one
	 * must still get its shell.
	 */
	private static int $rvs_shell_depth = 0;

	/** Opening tag of the shell; %s is the shortcode tag. */
	public const RVS_SHELL_OPEN = '<div class="rvs-shell" data-rvs-shortcode="%s">';

	/**
	 * Reset asset enqueue tracking.
	 *
	 * FOR TESTING ONLY — clears the per-tag enqueue cache so tests can isolate renders.
	 *
	 * @internal
	 */
	public static function reset_enqueued_assets_for_tests(): void
	{
		self::$enqueued_assets = array();
	}

	/**
	 * Clears the register()-once cache. Test seam.
	 *
	 * Registration is idempotent by design: the first register() call per tag sets
	 * $shortcode_cache and every later call returns early. That is correct at
	 * runtime (one boot, one registration) but it makes register() untestable
	 * more than once per PHP process -- and WP_UnitTestCase rolls $wp_filter back
	 * between tests, so the hooks the first call added are GONE while the cache
	 * still says "already registered". A test asserting register()'s side effects
	 * then sees nothing.
	 *
	 * That trap was hidden while unregistered seams leaked: the boot registered
	 * them for everyone, so the hooks sat in WP_UnitTestCase's baseline and
	 * survived every rollback. Closing the leak exposed it.
	 */
	public static function reset_shortcode_cache_for_tests(): void
	{
		self::$shortcode_cache = array();
	}

	/**
	 * Returns shortcode tag
	 *
	 * @return string Shortcode tag (e.g.: 'rentiva_booking_form')
	 */
	abstract protected static function get_shortcode_tag(): string;

	/**
	 * Returns template file path
	 *
	 * @return string Template path (e.g.: 'shortcodes/booking-form')
	 */
	abstract protected static function get_template_path(): string;

	/**
	 * Returns default attributes for template
	 *
	 * @return array Default attributes
	 */
	abstract protected static function get_default_attributes(): array;

	abstract protected static function prepare_template_data(array $atts): array;

	/**
	 * Public access to template data (for Extension Widgets)
	 *
	 * @param array $atts Attributes
	 * @return array Template data
	 */
	public static function get_data(array $atts): array
	{
		return static::prepare_template_data($atts);
	}

	/**
	 * Registers shortcode to WordPress
	 */
	public static function register(): void
	{
		$tag = static::get_shortcode_tag();

		// Cache check (additional security)
		if (isset(self::$shortcode_cache[ $tag ])) {
			return;
		}

		// NOTE: add_shortcode is handled by ShortcodeServiceProvider centrally.
		// This method only handles class-internal hooks and AJAX handlers.
		self::$shortcode_cache[ $tag ] = true;
		static::register_ajax_handlers();
		static::register_hooks();
	}

	/**
	 * Renders shortcode
	 *
	 * @param array       $atts Shortcode attributes
	 * @param string|null $content Shortcode content
	 * @return string Rendered HTML
	 */
	public static function render(array $atts = array(), ?string $content = null): string
	{
		// In an editor preview the output gets the root marker (outermost scope
		// only; nested shortcodes share it). On the front end this is a pass-through.
		return \MHMRentiva\Frontend\RenderContext::render_preview_scope(
			static fn (): string => self::render_in_scope($atts, $content)
		);
	}

	/**
	 * The render pipeline proper, run inside the preview scope.
	 *
	 * @param array       $atts    Shortcode attributes
	 * @param string|null $content Shortcode content
	 * @return string Rendered HTML
	 */
	private static function render_in_scope(array $atts, ?string $content): string
	{
		$start_time = microtime(true);

		// A preview neither reads nor writes the shortcode HTML cache: the front-end
		// entry must not reach the editor, and sample markup must not reach visitors.
		$is_preview = \MHMRentiva\Frontend\RenderContext::current()->is_preview();

		try {
			$tag = static::get_shortcode_tag();

			// 1. Attribute normalization
			// Canonical payloads come from BlockRegistry/CAM and widgets and must not be
			// truncated by shortcode_atts. They still need this shortcode's own defaults:
			// a payload that omits a key must behave like a shortcode that omits it.
			// The `_canonical` flag stays in $atts until prepare_template_data() has seen
			// it (TransferResults::prepare_template_data() branches on it).
			// The flag is trusted only as boolean true: the array callers (Templates::
			// render_shortcode_atts(), WidgetAttributeBridge, BlockRegistry) set it that
			// way, while shortcode text can only yield strings. A textual `_canonical="1"`
			// written by a post author must not skip shortcode_atts() and CAM.
			if (true !== ( $atts['_canonical'] ?? null )) {
				unset($atts['_canonical']);
				$atts = shortcode_atts(static::get_default_attributes(), $atts, $tag);
				$atts = \MHMRentiva\Core\Attribute\CanonicalAttributeMapper::map($tag, $atts);
			} else {
				$atts = wp_parse_args($atts, static::get_default_attributes());
			}

			// Load assets (only once). Before the cache lookup on purpose: a cache hit
			// returns the stored HTML without running any code below, and the page would
			// then ship markup whose stylesheet/script were never enqueued.
			static::enqueue_assets_once($atts);

			// The front-end standard's shell: only the outermost flagged render.
			$flagged = static::$rvs_shell;
			$wrap    = $flagged && 0 === self::$rvs_shell_depth;

			// Performance: Cache check
			// The key is not even computed in a preview: get_cache_key() creates the
			// version transient when it is missing, which would be a write.
			// A flagged shortcode's key says whether it was wrapped: the same
			// shortcode cached while nested (bare) must not be served bare on its own.
			$cache_key = '';
			if (! $is_preview) {
				$key_atts = $atts;
				if ($flagged) {
					$key_atts['__rvs_wrap'] = $wrap;
				}
				$cache_key   = static::get_cache_key($key_atts);
				$cached_html = static::get_cached_html($cache_key);
				if ($cached_html) {
					return $cached_html;
				}
			}

			// A render that could not price (calendar unreadable) is not cached:
			// the message must not outlive the error (spec §2).
			$unpriced_before = \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::reported_count();
			// Nor is one that turned on a vehicle's password: it is this visitor's.
			$password_before = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::password_checks();
			if ($flagged) {
				++self::$rvs_shell_depth;
			}
			try {
				// Prepare template data
				$template_data = static::prepare_template_data($atts);

				// Internal guard should not leak into template layer.
				unset($template_data['atts']['_canonical']);

				// Render template
				$html = static::render_template($template_data);
			} finally {
				if ($flagged) {
					--self::$rvs_shell_depth;
				}
			}

			// Empty HTML check. A template that is missing is told apart from one that
			// rendered nothing on purpose: only the missing one gets the generic state.
			$template_path = static::get_template_path();
			if (empty($html) && '' !== $template_path && null === Templates::locate($template_path)) {
				$html = static::get_fallback_html($atts);
			}

			// Core WordPress WPAutoP protection:
			// Strip newlines and tabs from the final shortcode output to prevent
			// wpautop() from injecting <br> or <p> tags into grid/flex layouts when
			// the block editor evaluates patterns.
			// CRITICAL: This MUST happen BEFORE caching, so that the cached HTML
			// is already clean. Otherwise, cache hits bypass this stripping.
			$html = str_replace(array( "\r\n", "\r", "\n", "\t" ), '', $html);

			// Wrapped before caching (a cache hit returns the shell too) and before
			// the html filter (which sees the shell as the root element).
			if ($wrap && '' !== $html) {
				$html = sprintf(self::RVS_SHELL_OPEN, esc_attr($tag)) . $html . '</div>';
			}

			$for_everyone = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::password_checks() === $password_before;
			if (! $for_everyone) {
				// The page around it is this visitor's too, for a page cache and for a proxy.
				self::keep_page_uncached();
			}

			// Performance: Cache HTML (now stores the already-minified output)
			if (! $is_preview && $for_everyone && \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::reported_count() === $unpriced_before) {
				static::cache_html($cache_key, $html);
			}

			// Filter hook
			// Both halves move together. The sweep could only reach the literal in
			// hook-call position; this trailing fragment is a separate string and
			// would have left the name half-converted --
			// 'mhmrentiva_shortcodes_rentiva_vehicles/html' -- which still carries
			// the slash the whole change exists to remove, and would have looked
			// renamed at a glance.
			// The internal `_canonical` guard is not part of the public filter contract.
			// For a shortcode flagged $rvs_shell the filtered $html's root element is
			// the `.rvs-shell` wrapper.
			$filter_atts = $atts;
			unset($filter_atts['_canonical']);
			$html = apply_filters('mhmrentiva_shortcodes_' . $tag . '_html', $html, $filter_atts, $content);

			// Performance logging - disabled to reduce debug log noise
			// $render_time = microtime(true) - $start_time;

			return $html;
		} catch (Exception $e) {
			return static::get_error_html($e->getMessage());
		}
	}

	/**
	 * Template rendering (can be overridden)
	 *
	 * A non-empty `PREVIEW_BADGE_KEY` entry in the template data (set by a
	 * subclass that drew sample data) is taken out before the template sees it
	 * and its text is prefixed as the preview badge. The badge is '' outside a
	 * preview, so the front-end output is the template's own.
	 */
	protected static function render_template(array $template_data): string
	{
		$badge = (string) ( $template_data[ self::PREVIEW_BADGE_KEY ] ?? '' );
		unset($template_data[ self::PREVIEW_BADGE_KEY ]);

		$html = Templates::render(static::get_template_path(), $template_data, true);
		if ('' === $badge || '' === $html) {
			return $html;
		}

		return \MHMRentiva\Frontend\RenderContext::badge($badge) . $html;
	}

	/**
	 * Load assets only once
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function enqueue_assets_once(array $atts = array()): void
	{
		$tag = static::get_shortcode_tag();

		if (isset(self::$enqueued_assets[ $tag ])) {
			return;
		}

		// Conditional Asset Loading check
		if (static::should_load_assets_conditionally()) {
			// Enqueue Global Notifications System (Must be here to ensure it loads even if child overrides enqueue_assets)
			wp_enqueue_style(
				'mhm-rentiva-notifications',
				MHMRENTIVA_PLUGIN_URL . 'assets/css/frontend/notifications.css',
				array(),
				MHMRENTIVA_VERSION . '.toast2'
			);

			static::enqueue_assets($atts);
		}

		// The shell's styles, whatever the conditional-loading filter says: a
		// flagged shortcode's markup is unstyled without them.
		if (static::$rvs_shell) {
			\MHMRentiva\Admin\Core\AssetManager::enqueue_rvs_styles();
		}

		self::$enqueued_assets[ $tag ] = true;
	}

	/**
	 * Conditional Asset Loading check
	 */
	protected static function should_load_assets_conditionally(): bool
	{
		// Default to true (optimize performance) but allow easy disabling via filter
		return apply_filters('mhmrentiva_shortcode_load_assets_conditionally', true, static::get_shortcode_tag());
	}

	/**
	 * Loads CSS and JS files
	 * Can be overridden
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function enqueue_assets(array $atts = array()): void
	{
		static::enqueue_styles($atts);
		static::enqueue_scripts($atts);
	}

	/**
	 * Loads CSS files
	 * Can be overridden
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function enqueue_styles(array $atts = array()): void
	{
		$base_handle = static::get_asset_handle();
		$css_files   = static::get_css_files($atts);

		$i = 0;
		foreach ($css_files as $handle => $css_file) {
			if (static::asset_exists($css_file)) {
				// Use key as handle if it's a string, otherwise generate one
				$final_handle = is_string($handle) ? $handle : ( ( count($css_files) === 1 ) ? $base_handle : $base_handle . '-' . $i );

				wp_enqueue_style(
					$final_handle,
					MHMRENTIVA_PLUGIN_URL . $css_file,
					static::get_css_dependencies(),
					static::get_asset_version($css_file)
				);
			}
			++$i;
		}
	}

	/**
	 * Loads JavaScript files
	 * Can be overridden
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function enqueue_scripts(array $atts = array()): void
	{
		// Any shortcode that names vehicle-interactions.js in its dependencies is
		// rendering the favourite/compare buttons, so it needs that script's
		// mhmrentiva_vars payload -- which AssetManager::enqueue_frontend_assets()
		// only emits when should_load_assets() finds '[rentiva_' in
		// $post->post_content, i.e. never on an Elementor-built page (Elementor
		// keeps the content in the _elementor_data postmeta). Asking here, from
		// the shared enqueue path, covers FeaturedVehicles and VehiclesList and
		// anything that declares the dependency later, without a fifth hand-copied
		// call site to keep in sync. The two classes that override enqueue_assets()
		// outright -- VehiclesGrid and SearchResults -- never reach this method and
		// call AssetManager::enqueue_vehicle_interactions() themselves.
		//
		// Deliberately BEFORE the loop below, not inside it: FeaturedVehicles in
		// its default 'grid' layout returns no JS files at all, so nothing would
		// pull the dependency in, yet its cards still carry the buttons.
		if (in_array('mhm-rentiva-vehicle-interactions', static::get_js_dependencies(), true)) {
			\MHMRentiva\Admin\Core\AssetManager::enqueue_vehicle_interactions();
		}

		$base_handle = static::get_asset_handle();
		$js_files    = static::get_js_files($atts);

		$i = 0;
		foreach ($js_files as $handle => $js_file) {
			if (static::asset_exists($js_file)) {
				// Use key as handle if it's a string, otherwise generate one
				$final_handle = is_string($handle) ? $handle : ( ( count($js_files) === 1 ) ? $base_handle : $base_handle . '-' . $i );

				wp_enqueue_script(
					$final_handle,
					MHMRENTIVA_PLUGIN_URL . $js_file,
					static::get_js_dependencies(),
					static::get_asset_version($js_file),
					true
				);

				// Localize script (usually for the main/base script)
				if ($i === 0 || count($js_files) === 1) {
					static::localize_script($final_handle);
				}
			}
			++$i;
		}
	}

	/**
	 * Get file version based on file modification time
	 * Falls back to plugin version if file doesn't exist
	 *
	 * @param string $file_path Relative path to file (e.g., 'assets/js/frontend/file.js')
	 * @return string Version string
	 */
	protected static function get_asset_version(string $file_path): string
	{
		$full_path = MHMRENTIVA_PLUGIN_PATH . $file_path;
		if (file_exists($full_path)) {
			return (string) filemtime($full_path);
		}
		return defined('MHMRENTIVA_VERSION') ? (string) MHMRENTIVA_VERSION : '1.0.0';
	}

	/**
	 * Returns CSS files (can be overridden)
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function get_css_files(array $atts = array()): array
	{
		return array(
			static::get_assets_path() . '/css/frontend/' . static::get_css_filename(),
		);
	}

	/**
	 * Returns JS files (can be overridden)
	 *
	 * @param array $atts Shortcode attributes
	 */
	protected static function get_js_files(array $atts = array()): array
	{
		return array(
			static::get_assets_path() . '/js/frontend/' . static::get_js_filename(),
		);
	}

	/**
	 * Returns CSS dependencies (can be overridden)
	 */
	protected static function get_css_dependencies(): array
	{
		return array();
	}

	/**
	 * Returns JS dependencies (can be overridden)
	 */
	protected static function get_js_dependencies(): array
	{
		return array( 'jquery', 'mhm-rentiva-toast' );
	}

	/**
	 * Provides localized data for JavaScript
	 * Can be overridden
	 */
	protected static function localize_script(string $handle): void
	{
		$script_object  = static::get_script_object_name();
		$localized_data = static::get_localized_data();

		if (! empty($localized_data)) {
			wp_localize_script($handle, $script_object, $localized_data);
		}
	}

	/**
	 * Registers WordPress hooks (can be overridden)
	 */
	protected static function register_hooks(): void
	{
		// By default, does not register any hooks
		// Child classes can override this method
	}

	/**
	 * Registers AJAX handlers
	 * Can be overridden
	 */
	protected static function register_ajax_handlers(): void
	{
		// By default, does not register any AJAX handlers
		// Child classes can override this method
	}

	/**
	 * Returns asset handle name
	 */
	protected static function get_asset_handle(): string
	{
		// The tag already begins `rentiva_`, so only `mhm-` is added -- prefixing
		// with the full `mhm-rentiva-` would yield `mhm-rentiva-rentiva-…`.
		return 'mhm-' . str_replace('_', '-', static::get_shortcode_tag());
	}

	/**
	 * Returns CSS filename
	 * Can be overridden
	 */
	protected static function get_css_filename(): string
	{
		return static::get_shortcode_tag() . '.css';
	}

	/**
	 * Returns JavaScript filename
	 * Can be overridden
	 */
	protected static function get_js_filename(): string
	{
		return static::get_shortcode_tag() . '.js';
	}

	/**
	 * Returns assets folder path
	 */
	protected static function get_assets_path(): string
	{
		return 'assets';
	}

	/**
	 * Returns script object name
	 * Can be overridden
	 */
	protected static function get_script_object_name(): string
	{
		$tag       = static::get_shortcode_tag();
		$clean_tag = str_replace(array( 'rentiva_', '_' ), array( '', '' ), $tag);
		return 'mhmRentiva' . ucfirst($clean_tag);
	}

	/**
	 * Returns localized data
	 * Can be overridden
	 */
	protected static function get_localized_data(): array
	{
		return array(
			'ajaxUrl'  => admin_url('admin-ajax.php'),
			'ajax_url' => admin_url('admin-ajax.php'),
			'restUrl'  => rest_url('mhm-rentiva/v1/'),
			'nonce'    => wp_create_nonce('mhmrentiva_' . static::get_shortcode_tag() . '_nonce'),
			'strings'  => static::get_localized_strings(),
			'config'   => static::get_js_config(),
		);
	}

	/**
	 * Returns JavaScript config (can be overridden)
	 */
	protected static function get_js_config(): array
	{
		return array();
	}

	/**
	 * Returns localized strings
	 * Can be overridden
	 */
	protected static function get_localized_strings(): array
	{
		return array(
			'loading'  => __('Loading...', 'mhm-rentiva'),
			'error'    => __('An error occurred', 'mhm-rentiva'),
			'success'  => __('Success', 'mhm-rentiva'),
			'required' => __('This field is required', 'mhm-rentiva'),
			'invalid'  => __('Invalid value', 'mhm-rentiva'),
		);
	}

	/**
	 * Creates cache key with versioning support
	 */
	protected static function get_cache_key(array $atts): string
	{
		$tag = static::get_shortcode_tag();

		// Use versioning for mass invalidation (The WordPress Way)
		$version = get_transient('mhmrentiva_rv_cache_v_' . $tag);
		// The stamp names the release that wrote it. After an update the
		// markup and the scripts change together, so HTML an older release
		// cached must not be served: its stamp (or a bare one from before
		// stamps named the release) starts a new one, and the old entries
		// expire unread.
		$release = defined('MHMRENTIVA_VERSION') ? (string) MHMRENTIVA_VERSION : '';
		if (! is_string($version) || ! str_starts_with($version, $release . '|')) {
			// Unique, not time(): a version deleted and rebuilt within the same
			// second must not hand back the entries it was deleted to retire.
			$version = $release . '|' . wp_generate_uuid4();
			set_transient('mhmrentiva_rv_cache_v_' . $tag, $version, DAY_IN_SECONDS * 30);
		}

		// Include page ID, user status and other factors
		$cache_factors = array(
			'atts'     => $atts,
			'page_id'  => get_the_ID(),
			'user_id'  => get_current_user_id(),
			'is_admin' => is_admin(),
			'language' => get_locale(),
			'theme'    => get_template(),
			// What the request carries that changes the render (see
			// cache_request_factors()): a guest without it must not get that render.
			'request'  => static::cache_request_factors(),
			'v'        => $version,
		);

		return 'mhmrentiva_shc_' . substr(md5($tag), 0, 8) . '_' . md5(serialize($cache_factors));
	}

	/**
	 * Whether a flagged shortcode's render is in progress, so its shell is
	 * already around whatever renders now. A template that is also rendered
	 * outside any shortcode (a WooCommerce account endpoint) writes its own
	 * shell only when this is false.
	 */
	public static function in_rvs_shell(): bool
	{
		return self::$rvs_shell_depth > 0;
	}

	/**
	 * While a flagged shortcode renders: whether it sits inside another flagged one.
	 * Its own render already counts as one level.
	 */
	protected static function is_nested_in_rvs_shell(): bool
	{
		return self::$rvs_shell_depth > 1;
	}

	/**
	 * Request state beyond the attributes that changes this shortcode's render,
	 * for the HTML cache key: the search window (cards price the period and link
	 * the booking with it) and a guest's comparison list (a cookie the cards'
	 * compare boxes show). A logged-in user's list rides on user_id.
	 *
	 * @return array<string, mixed>
	 */
	protected static function cache_request_factors(): array
	{
		$factors = array( 'window' => self::request_window() );

		// The account bookings list's section, page and old filter vars: two
		// requests for the same list that narrow it differently must
		// not share an entry.
		foreach (array( 'mhmrentiva_view', 'mhmrentiva_page', 'mhmrentiva_status_filter', 'mhmrentiva_search_booking' ) as $var) {
			$value = get_query_var($var, '');
			if (is_scalar($value) && '' !== (string) $value) {
				$factors[ $var ] = (string) $value;
			}
		}
		if (! is_user_logged_in() && class_exists(\MHMRentiva\Admin\Services\CompareService::class)) {
			$factors['compare'] = \MHMRentiva\Admin\Services\CompareService::get_list();
		}

		return $factors;
	}

	/**
	 * The search-context query vars the vehicle card reads from the request.
	 *
	 * @return array<string, string>
	 */
	private static function request_window(): array
	{
		$window = array();
		foreach (\MHMRentiva\Admin\Frontend\Shortcodes\Card\VehicleCardLinks::FORWARD_KEYS as $key) {
			$value = get_query_var(\MHMRentiva\Admin\Frontend\Shortcodes\SearchResults::query_var($key), '');
			if (is_scalar($value) && '' !== (string) $value) {
				$window[ $key ] = (string) $value;
			}
		}

		return $window;
	}

	/**
	 * Page caches read DONOTCACHEPAGE. The header reaches a proxy only while it can
	 * still be sent: before the output starts, as in a block theme.
	 */
	private static function keep_page_uncached(): void
	{
		if (! defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The name page caches read.
		}
		nocache_headers();
	}

	/**
	 * Gets HTML from cache
	 */
	protected static function get_cached_html(string $cache_key): ?string
	{
		if (! static::is_caching_enabled()) {
			return null;
		}

		$result = get_transient($cache_key);
		return $result === false ? null : $result;
	}

	/**
	 * HTML'i cache'e kaydeder
	 */
	protected static function cache_html(string $cache_key, string $html): void
	{
		if (! static::is_caching_enabled()) {
			return;
		}

		set_transient($cache_key, $html, static::get_cache_ttl());
	}

	/**
	 * Cache aktif mi kontrol eder
	 *
	 * `mhmrentiva_shortcode_html_cache_enabled` is a site/test seam: the default hangs
	 * on the WP_CACHE constant, which a test cannot toggle, so the filter is the only
	 * way to exercise the cache-hit path (and lets a site force the cache on or off
	 * for one shortcode tag).
	 */
	protected static function is_caching_enabled(): bool
	{
		return (bool) apply_filters(
			'mhmrentiva_shortcode_html_cache_enabled',
			defined('WP_CACHE') && WP_CACHE && ! is_user_logged_in(),
			static::get_shortcode_tag()
		);
	}

	/**
	 * Returns cache TTL (in seconds)
	 */
	protected static function get_cache_ttl(): int
	{
		return 5 * MINUTE_IN_SECONDS; // 5 minutes (shorter duration)
	}

	/**
	 * Checks if file exists
	 */
	protected static function asset_exists(string $file_path): bool
	{
		$full_path = MHMRENTIVA_PLUGIN_PATH . $file_path;
		return file_exists($full_path);
	}

	/**
	 * Returns fallback HTML when the template file cannot be located.
	 * A template that rendered nothing on purpose does not come here, and neither does a shortcode that
	 * has no template file at all (empty template path).
	 * Can be overridden
	 */
	protected static function get_fallback_html(array $atts): string
	{
		// No path, template name or file wording here, for administrators either:
		// the detail line comes from get_error_html(), behind manage_options.
		return static::get_error_html(__('No template is available for this shortcode.', 'mhm-rentiva'));
	}

	/**
	 * Returns error HTML
	 * Can be overridden
	 */
	protected static function get_error_html(string $error_message): string
	{
		// Visitors learn that this part did not load and where to go on; the
		// detail line (message and shortcode tag) is for administrators only.
		$args = array(
			'tone'         => 'alert',
			'kicker'       => __('Something went wrong', 'mhm-rentiva'),
			'title'        => __('This section could not be loaded', 'mhm-rentiva'),
			'text'         => __('Please reload the page. If it keeps happening, contact the site owner.', 'mhm-rentiva'),
			'action_label' => __('Browse cars', 'mhm-rentiva'),
			'action_url'   => \MHMRentiva\Frontend\StateBox::browse_url(),
			'state'        => 'shortcode_error',
		);
		if (current_user_can('manage_options')) {
			$args['detail'] = sprintf(
				/* translators: 1: error message, 2: shortcode tag */
				__('Error: %1$s | Shortcode: %2$s', 'mhm-rentiva'),
				$error_message,
				static::get_shortcode_tag()
			);
		}

		return \MHMRentiva\Frontend\StateBox::html($args);
	}

	/**
	 * Nonce verification helper
	 */
	protected static function verify_nonce(string $nonce, string $action = ''): bool
	{
		if (empty($action)) {
			$action = 'mhmrentiva_' . static::get_shortcode_tag() . '_nonce';
		}

		return wp_verify_nonce($nonce, $action);
	}

	/**
	 * AJAX response helper - Success
	 */
	protected static function ajax_success(array $data = array(), string $message = ''): void
	{
		$response = $data;

		if (! empty($message)) {
			$response['message'] = $message;
		}

		wp_send_json_success($response);
	}

	/**
	 * AJAX response helper - Error
	 */
	protected static function ajax_error(string $message = '', array $data = array()): void
	{
		$response = $data;

		if (! empty($message)) {
			$response['message'] = $message;
		}

		wp_send_json_error($response);
	}

	/**
	 * Form data sanitization helper
	 */
	protected static function sanitize_form_data(array $data): array
	{
		$sanitized = array();

		foreach ($data as $key => $value) {
			// Move null check to the beginning
			if ($value === null) {
				$sanitized[ $key ] = '';
				continue;
			}

			if (is_array($value)) {
				$sanitized[ $key ] = static::sanitize_form_data($value);
			} elseif (is_email($value ?: '')) {
				$sanitized[ $key ] = sanitize_email( (string) ( $value ?: '' ));
			} elseif (is_numeric($value)) {
				$sanitized[ $key ] = is_float($value) ? floatval($value) : intval($value);
			} elseif (is_string($value)) {
				$sanitized[ $key ] = sanitize_text_field( (string) $value);
			} else {
				$sanitized[ $key ] = $value;
			}
		}

		return $sanitized;
	}

	/**
	 * Debug helper
	 */
	protected static function debug_log(string $message, array $data = array()): void
	{
		if (! static::is_debug_enabled()) {
			return;
		}

		$log_message = '[' . static::get_shortcode_tag() . '] ' . $message;

		if (! empty($data)) {
			$log_message .= ' | Data: ' . wp_json_encode($data);
		}
	}

	/**
	 * Checks if debug is enabled
	 */
	protected static function is_debug_enabled(): bool
	{
		return defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG;
	}

	/**
	 * Shortcode usage statistics
	 */
	public static function get_usage_stats(): array
	{
		global $wpdb;

		$shortcode_tag = static::get_shortcode_tag();

		// Count shortcode usage in post content
		$usage_count = $wpdb->get_var(
			$wpdb->prepare(
				"
            SELECT COUNT(*)
            FROM {$wpdb->posts}
            WHERE post_status = 'publish'
            AND (post_content LIKE %s OR post_excerpt LIKE %s)
        ",
				'%[' . $shortcode_tag . '%',
				'%[' . $shortcode_tag . '%'
			)
		);

		return array(
			'shortcode_tag' => $shortcode_tag,
			'usage_count'   => (int) $usage_count,
			'template_path' => static::get_template_path(),
			'css_files'     => array_filter(static::get_css_files(), array( static::class, 'asset_exists' )),
			'js_files'      => array_filter(static::get_js_files(), array( static::class, 'asset_exists' )),
			'cache_enabled' => static::is_caching_enabled(),
			'cache_ttl'     => static::get_cache_ttl(),
		);
	}

	/**
	 * Retire the cached HTML of every registered shortcode built on this class.
	 *
	 * A price change (the pricing calendar, a vehicle's own period prices)
	 * is not part of the HTML cache key (get_cache_key()), so the saver calls
	 * this: each shortcode's version stamp is deleted and its old entries
	 * expire unread. The stamp goes whatever this request's own cache
	 * conditions are: cleanup() asks those, and for the logged-in manager who
	 * saves a price they say "no cache" while visitors are served one.
	 *
	 * A registered class that is not an AbstractShortcode
	 * (Account\UserDashboard) has no cleanup() and caches nothing here; it is
	 * skipped.
	 */
	public static function flush_all_html_caches(): void
	{
		foreach (\MHMRentiva\Admin\Core\ShortcodeServiceProvider::registered_classes() as $class) {
			if (is_subclass_of($class, self::class)) {
				$class::cleanup();
				delete_transient('mhmrentiva_rv_cache_v_' . $class::get_shortcode_tag());
			}
		}
	}

	/**
	 * Shortcode cleanup (cache invalidation)
	 */
	public static function cleanup(): void
	{
		$tag = static::get_shortcode_tag();

		// Invalidate all caches for this shortcode by deleting the version key
		// This is the standard WP way to mass-invalidate transients without direct SQL
		if (static::is_caching_enabled()) {
			delete_transient('mhmrentiva_rv_cache_v_' . $tag);
		}

		// Cache tracking cleanup
		unset(self::$shortcode_cache[ $tag ]);
		unset(self::$enqueued_assets[ $tag ]);
	}
}
