<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core;

if (! defined('ABSPATH')) {
	exit;
}


use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Helpers\Html;



/**
 * Shortcode Service Provider
 *
 * Manages all shortcode registrations, dependency checks, and access control.
 *
 * @package MHMRentiva\Admin\Core
 * @since 3.0.1
 */
final class ShortcodeServiceProvider {



	/**
	 * Singleton instance
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Tracks successfully registered shortcodes
	 *
	 * @var array<string, array>
	 */
	private array $registered_shortcodes = array();

	/**
	 * Tracks initialized classes to prevent double registration
	 *
	 * @var array<string, bool>
	 */
	private array $initialized_classes = array();

	/**
	 * Cache for class instances
	 *
	 * @var array<string, object>
	 */
	private array $class_instances = array();

	/**
	 * Get singleton instance
	 *
	 * @return self
	 */
	public static function instance(): self
	{
		return self::$instance ??= new self();
	}

	/**
	 * Private constructor to enforce singleton pattern
	 */
	private function __construct()
	{
		// Protected for singleton
	}

	/**
	 * Boots the service provider and registers all shortcodes
	 *
	 * @return void
	 */
	public static function register(): void
	{
		self::instance()->register_all_shortcodes();

		// After Elementor puts its own output in (9), before WordPress runs the shortcodes (11).
		add_filter('the_content', array( self::class, 'hide_unknown_tags' ), 10);
		add_filter('widget_text', array( self::class, 'hide_unknown_tags' ), 5);
		add_filter('widget_block_content', array( self::class, 'hide_unknown_tags' ), 5);
	}

	/**
	 * A page can still carry a shortcode of an add-on that is no longer active;
	 * WordPress prints a tag nothing registered as it was typed. A visitor sees
	 * nothing in its place. Whoever can edit the page keeps seeing the tag, so a
	 * mistyped one is found.
	 *
	 * @param mixed $content HTML another callback of the filter may have changed.
	 * @return mixed
	 */
	public static function hide_unknown_tags($content)
	{
		if (! is_string($content) || ! str_contains($content, '[rentiva_') || current_user_can('edit_posts')) {
			return $content;
		}

		preg_match_all('/\[(rentiva_[a-z0-9_]+)/', $content, $found);
		$unknown = array_filter(array_unique($found[1]), static fn (string $tag): bool => ! shortcode_exists($tag));
		if (array() === $unknown) {
			return $content;
		}

		// Only the tags go, never what is written between two of them.
		return (string) preg_replace_callback(
			'/(\[?)\[\/?(?:' . implode('|', array_map('preg_quote', $unknown)) . ')(?![\w-])[^\]]*\](\]?)/',
			// [[tag]] is WordPress's way to show a tag as text.
			static fn (array $tag): string => '[' === $tag[1] && ']' === $tag[2] ? $tag[0] : $tag[1] . $tag[2],
			$content
		);
	}

	/**
	 * Returns Lite's own shortcode registry, open for extension.
	 *
	 * Lite ships its own shortcodes only. The add-on (or any other consumer)
	 * contributes its shortcodes by hooking `mhmrentiva_shortcodes` -- Lite
	 * carries no knowledge of the add-on's shortcode tags, classes, or feature
	 * names. A contributor is responsible for its own presence/registration
	 * gating inside its filter callback: the filter simply returns whatever
	 * the callback decides to admit.
	 *
	 * @return array<string, array<string, array>>
	 */
	private function get_registry(): array
	{
		$registry = $this->get_raw_shortcode_registry();

		return (array) apply_filters('mhmrentiva_shortcodes', $registry);
	}

	/**
	 * Lite's own declared registry, before the `mhmrentiva_shortcodes` filter runs.
	 *
	 * Split out from get_registry() so Lite's own table can be inspected as data,
	 * independent of whatever a contributor's filter callback adds.
	 *
	 * @return array<string, array<string, array>>
	 */
	private function get_raw_shortcode_registry(): array
	{
		return array(
			'reservation' => array(
				'rentiva_booking_form'          => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::class,
					'dependencies'  => array( 'deposit' ),
					'requires_auth' => false,
				),
				'rentiva_availability_calendar' => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\AvailabilityCalendar::class,
					'dependencies'  => array( 'booking_form' ),
					'requires_auth' => false,
				),
			),
			'vehicle'     => array(
				'rentiva_vehicle_details'    => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\VehicleDetails::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_vehicles_list'      => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesList::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_featured_vehicles'  => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\FeaturedVehicles::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_vehicles_grid'      => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\VehiclesGrid::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_search_results'     => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\SearchResults::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_vehicle_comparison' => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\VehicleComparison::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
				'rentiva_unified_search'     => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\UnifiedSearch::class,
					'dependencies'  => array(),
					'requires_auth' => false,
				),
			),
			'account'     => array(
				'rentiva_user_dashboard'  => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\Account\UserDashboard::class,
					'method'        => 'render',
					'requires_auth' => false,
				),
				'rentiva_my_bookings'     => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\Account\MyBookings::class,
					'method'        => 'render',
					'requires_auth' => true,
				),
				'rentiva_my_favorites'    => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\Account\MyFavorites::class,
					'method'        => 'render',
					'requires_auth' => true,
				),
				'rentiva_payment_history' => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\Account\PaymentHistory::class,
					'method'        => 'render',
					'requires_auth' => true,
				),
			),
			'support'     => array(
				'rentiva_contact'             => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\ContactForm::class,
					'dependencies'  => array( 'email' ),
					'requires_auth' => false,
				),
				'rentiva_testimonials'        => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\Testimonials::class,
					'dependencies'  => array( 'booking' ),
					'requires_auth' => false,
				),
				'rentiva_vehicle_rating_form' => array(
					'class'         => \MHMRentiva\Admin\Frontend\Shortcodes\VehicleRatingForm::class,
					'dependencies'  => array( 'booking' ),
					'requires_auth' => false,
				),
			),
		);
	}

	/**
	 * Iterates over the registry and registers each shortcode
	 *
	 * @return void
	 */
	private function register_all_shortcodes(): void
	{
		$registry = $this->get_registry();
		foreach ($registry as $group => $shortcodes) {
			foreach ($shortcodes as $tag => $config) {
				$this->process_registration($tag, $config);
			}
		}
	}

	/**
	 * Performs validation and calls WordPress add_shortcode
	 *
	 * @param string $tag    The shortcode tag.
	 * @param array  $config Configuration for the shortcode.
	 * @return void
	 */
	private function process_registration(string $tag, array $config): void
	{
		$class = $config['class'] ?? '';

		// Skip if class is not provided or doesn't exist
		if (empty($class) || ! class_exists($class)) {
			$this->log_error(sprintf('Shortcode class not found: %s', (string) $class));
			return;
		}

		// Check defined dependencies
		if (! empty($config['dependencies']) && ! $this->check_dependencies($config['dependencies'])) {
			$this->log_error(sprintf('Shortcode dependencies not met for tag: %s', $tag));
			return;
		}

		// Register class-internal hooks and AJAX handlers
		if (method_exists($class, 'register') && ! isset($this->initialized_classes[ $class ])) {
			$this->initialized_classes[ $class ] = true;
			$class::register();
		}

		// Register the shortcode
		$callback = $this->resolve_callback($class, $config);

		if ($callback && is_callable($callback)) {
			$this->register_tag($tag, $callback, $config);
			$this->registered_shortcodes[ $tag ] = $config;
		} else {
			$this->log_error(sprintf('No valid callback found for shortcode: %s', $tag));
		}
	}

	/**
	 * Internal helper to actually call add_shortcode with safety wrapper
	 */
	private function register_tag(string $tag, callable $callback, array $config): void
	{
		add_shortcode(
			$tag,
			function ($atts, $content = null) use ($tag, $callback, $config) {
				return $this->handle_shortcode_execution($tag, $callback, $config, $atts, $content);
			}
		);
	}

	/**
	 * Resolves the proper callback for the shortcode
	 *
	 * @param string $class
	 * @param array  $config
	 * @return callable|null
	 */
	private function resolve_callback(string $class, array $config): ?callable
	{
		$method = $config['method'] ?? 'render'; // Default to 'render' if not specified

		if (! method_exists($class, $method)) {
			return null;
		}

		try {
			$reflection = new \ReflectionMethod($class, $method);
			if ($reflection->isStatic()) {
				return array( $class, $method );
			}

			// Singleton or Instance injection
			if (! isset($this->class_instances[ $class ])) {
				$this->class_instances[ $class ] = method_exists($class, 'instance') ? $class::instance() : new $class();
			}

			return array( $this->class_instances[ $class ], $method );
		} catch (\ReflectionException $e) {
			$this->log_error(sprintf('Reflection error for %s::%s: %s', $class, $method, $e->getMessage()));
			return null;
		}
	}

	/**
	 * Wraps the shortcode execution for global logic (e.g., auth check)
	 *
	 * @param string      $tag
	 * @param callable    $callback
	 * @param array       $config
	 * @param mixed       $atts
	 * @param string|null $content
	 * @return string
	 */
	private function handle_shortcode_execution(string $tag, callable $callback, array $config, $atts, ?string $content): string
	{
		// Check authentication if required. The message is NOT necessarily
		// Lite's own static string: `mhmrentiva_shortcode_auth_error` lets a
		// contributor (e.g. an add-on) replace it entirely, and a contributor
		// may legitimately want to return markup here (a login link, a styled
		// notice) -- so this is escaped through the same allowlist as every
		// other callback return, not esc_html()'d, which would flatten any
		// such markup to plain text.
		if (! empty($config['requires_auth']) && ! is_user_logged_in()) {
			$auth_error_message = (string) apply_filters('mhmrentiva_shortcode_auth_error', __('Please login to view this content.', 'mhm-rentiva'), $tag);

			add_filter('safe_style_css', array( Html::class, 'allow_inline_style_props' ));
			try {
				return wp_kses($auth_error_message, Html::allowed_markup());
			} finally {
				remove_filter('safe_style_css', array( Html::class, 'allow_inline_style_props' ));
			}
		}

		ob_start();
		$output   = call_user_func($callback, $atts, $content, $tag);
		$buffered = ob_get_clean();

		// Escape late, at the single point every shortcode (Lite's own and any
		// `mhmrentiva_shortcodes` contributor's) returns through. The allowlist
		// covers the full render surface (forms, SVG, data-*, style) — see
		// Html::allowed_markup() and its unit test. The add_filter/remove_filter
		// pair around this wp_kses() call widens wp_kses()'s CSS-property filter
		// for the few inline `style` values the allowlist alone can't cover —
		// see Html::allow_inline_style_props()'s docblock for why, and for why
		// this is inlined here rather than called through Html::kses().
		add_filter('safe_style_css', array( Html::class, 'allow_inline_style_props' ));
		try {
			return wp_kses( (string) ( $output ?? $buffered ), Html::allowed_markup());
		} finally {
			remove_filter('safe_style_css', array( Html::class, 'allow_inline_style_props' ));
		}
	}

	/**
	 * Validates if required classes for dependencies are available
	 *
	 * @param string[] $dependencies List of dependency keys.
	 * @return bool
	 */
	private function check_dependencies(array $dependencies): bool
	{
		$map = array(
			'deposit'      => \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::class,
			'booking'      => \MHMRentiva\Admin\Booking\Core\Handler::class,
			'email'        => \MHMRentiva\Admin\Emails\Core\EmailTemplates::class,
			'booking_form' => \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::class,
		);

		foreach ($dependencies as $dependency) {
			if (isset($map[ $dependency ])) {
				if (! class_exists($map[ $dependency ])) {
					return false;
				}
			} else {
				$this->log_error(sprintf('Unknown dependency check requested: %s', $dependency));
			}
		}

		return true;
	}

	/**
	 * Get all registered shortcodes
	 *
	 * @return array
	 */
	public function get_registered_shortcodes(): array
	{
		return $this->registered_shortcodes;
	}

	/**
	 * The class of every shortcode in the registry (Lite's own plus whatever
	 * `mhmrentiva_shortcodes` adds), once each.
	 *
	 * @return list<string>
	 */
	public static function registered_classes(): array
	{
		$classes = array();
		foreach (self::instance()->get_registry() as $shortcodes) {
			if (! is_array($shortcodes)) {
				continue;
			}
			foreach ($shortcodes as $config) {
				$class = is_array($config) ? ( $config['class'] ?? '' ) : '';
				if (is_string($class) && '' !== $class) {
					$classes[] = $class;
				}
			}
		}

		return array_values(array_unique($classes));
	}

	/**
	 * Returns grouped shortcode data for UI/Admin use
	 *
	 * @return array
	 */
	public static function get_shortcode_groups(): array
	{
		$groups   = array();
		$instance = self::instance();
		$registry = $instance->get_registry();

		foreach ($registry as $group => $shortcodes) {
			$groups[ $group ] = array(
				'name'       => $instance->get_group_name($group),
				'shortcodes' => array_keys($shortcodes),
				'count'      => count($shortcodes),
			);
		}

		return $groups;
	}

	/**
	 * Returns translated group names
	 *
	 * @param string $group
	 * @return string
	 */
	private function get_group_name(string $group): string
	{
		$names = array(
			'reservation' => __('Booking', 'mhm-rentiva'),
			'vehicle'     => __('Vehicle Display', 'mhm-rentiva'),
			'account'     => __('Account Management', 'mhm-rentiva'),
			'support'     => __('Support and Contact', 'mhm-rentiva'),
		);

		return $names[ $group ] ?? ucfirst($group);
	}

	/**
	 * Logs errors if WP_DEBUG is enabled
	 *
	 * @param string $message
	 * @return void
	 */
	private function log_error(string $message): void
	{
		if (class_exists('\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger')) {
			\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error('Shortcode Error', array( 'message' => $message ));
		}
	}

	/**
	 * Returns the count of all available shortcodes in registry
	 *
	 * @return int
	 */
	public static function get_total_count(): int
	{
		$count    = 0;
		$registry = self::instance()->get_registry();
		foreach ($registry as $shortcodes) {
			$count += count($shortcodes);
		}
		return $count;
	}
}
