<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Utilities\Menu;

if (! defined('ABSPATH')) {
	exit;
}

final class Menu {

	public static function register(): void
	{
		add_action('admin_menu', array( self::class, 'add_menu' ), 5);   // Priority 5: main menu items
		add_action('admin_menu', array( self::class, 'add_bayi_menus' ), 15); // Priority 15: vendor menus at the bottom

		// Parent menu fix - Keep menu open when editing Vehicle and Booking
		add_filter('parent_file', array( self::class, 'fix_parent_file' ));
		add_filter('submenu_file', array( self::class, 'fix_submenu_file' ));

		// Register page hooks (Internal registration logic, without add_submenu_page)
		\MHMRentiva\Admin\Customers\CustomersPage::register();
		\MHMRentiva\Admin\ContactMessages\ContactMessagesPage::register();
		\MHMRentiva\Admin\PricingCalendar\PricingCalendarPage::register();
		\MHMRentiva\Admin\Utilities\Dashboard\DashboardPage::register();
	}

	public static function add_menu(): void
	{
		add_menu_page(
			__('MHM Rentiva', 'mhm-rentiva'),
			__('MHM Rentiva', 'mhm-rentiva'),
			'manage_options',
			'mhm-rentiva',
			array( new \MHMRentiva\Admin\Utilities\Dashboard\DashboardPage(), 'render' ),
			'dashicons-car',
			// 55.4: directly ABOVE WooCommerce (55.5; WooCommerce keeps its own
			// separator in front of its menu) and below core's content block
			// (Comments, 25). History: 6 -> 58 after a WordPress.org review note
			// that a plugin menu should not compete with core's top-level items;
			// 58 -> 76 -> 58 in 6.1.4; 58 -> 55.4 in 6.1.5 at the product owner's
			// request (2026-09-17). At 58 the menu sat under WooCommerce, Products,
			// Payments and Analytics, and with Pro's submenus the list ran well
			// below the screen. 55.4 still does not compete with core: core has
			// nothing between Comments (25) and its separator (59), so relative to
			// core's own items the menu sits where 58 did. The "58 or higher" floor
			// this comment used to cite was our own reading of the review note, not
			// a published rule -- the note itself was about position 6. Core casts
			// a float position to the string key '55.4'.
			55.4
		);

		// 1. Dashboard
		add_submenu_page(
			'mhm-rentiva',
			__('Dashboard', 'mhm-rentiva'),
			__('Dashboard', 'mhm-rentiva'),
			'manage_options',
			'mhm-rentiva-dashboard',
			array( new \MHMRentiva\Admin\Utilities\Dashboard\DashboardPage(), 'render' )
		);

		// 2. Vehicles Group
		add_submenu_page(
			'mhm-rentiva',
			__('Vehicles', 'mhm-rentiva'),
			__('Vehicles', 'mhm-rentiva'),
			'manage_options',
			'edit.php?post_type=mhmrentiva_vehicle'
		);

		add_submenu_page(
			'mhm-rentiva',
			__('Vehicle Categories', 'mhm-rentiva'),
			__('Vehicle Categories', 'mhm-rentiva'),
			'manage_options',
			'edit-tags.php?taxonomy=mhmrentiva_vehicle_category&post_type=mhmrentiva_vehicle'
		);

		add_submenu_page(
			'mhm-rentiva',
			__('Vehicle Settings', 'mhm-rentiva'),
			__('Vehicle Settings', 'mhm-rentiva'),
			'manage_options',
			'vehicle-settings',
			array( new \MHMRentiva\Admin\Vehicle\Settings\VehicleSettings(), 'render_settings_page' )
		);

		add_submenu_page(
			'mhm-rentiva',
			\MHMRentiva\Admin\PricingCalendar\PricingCalendarPage::title(),
			\MHMRentiva\Admin\PricingCalendar\PricingCalendarPage::title(),
			'manage_options',
			\MHMRentiva\Admin\PricingCalendar\PricingCalendarPage::SLUG,
			array( new \MHMRentiva\Admin\PricingCalendar\PricingCalendarPage(), 'render' )
		);

		// 3. Bookings
		add_submenu_page(
			'mhm-rentiva',
			__('Bookings', 'mhm-rentiva'),
			__('Bookings', 'mhm-rentiva'),
			'manage_options',
			'edit.php?post_type=mhmrentiva_booking'
		);

		// 5. Additional Services (Addons)
		//
		// Points at this plugin's own screen rather than `edit.php`. The native
		// list is not removed -- it stays reachable by URL as the way back, and
		// `post-new.php` / `post.php` still serve the full editor. Only the
		// menu link moves, so there is one door rather than two.
		add_submenu_page(
			'mhm-rentiva',
			__('Additional Services', 'mhm-rentiva'),
			__('Additional Services', 'mhm-rentiva'),
			'manage_options',
			\MHMRentiva\Admin\Addons\AddonScreen::SLUG,
			array( \MHMRentiva\Admin\Addons\AddonScreen::class, 'render_page' )
		);

		// 5b. Contact Messages -- rows holding submitter PII (name, e-mail,
		// phone, IP, user-agent).
		//
		// `manage_options`, matching the parent menu and every other screen
		// here, and NOT the post type's inherited `edit_others_posts`. A
		// submenu whose capability is weaker than its parent's does not widen
		// access, it breaks: WordPress strips the manage_options siblings for
		// such a user, re-parents this entry into the empty top-level slot but
		// leaves the parent's own capability in place, so the menu renders and
		// then answers "you are not allowed" (measured on WP 7.0.3 with an
		// editor and a shop_manager). Raising it also keeps a promise the
		// plugin has always kept in practice: no role below administrator has
		// ever been able to read these messages, and this screen is not the
		// place to start.
		add_submenu_page(
			'mhm-rentiva',
			__('Contact Messages', 'mhm-rentiva'),
			\MHMRentiva\Admin\ContactMessages\ContactMessagesPage::menu_title(),
			'manage_options',
			\MHMRentiva\Admin\ContactMessages\ContactMessagesPage::SLUG,
			array( new \MHMRentiva\Admin\ContactMessages\ContactMessagesPage(), 'render' )
		);

		// 6. Customers — gated on `edit_users`, the capability that matches the data
		// this screen shows (customer PII plus booking/spend history), rather than the
		// generic manage_options. Same capability as the /customers REST routes that
		// feed it, so the menu, the page and the API agree.
		add_submenu_page(
			'mhm-rentiva',
			__('Customers', 'mhm-rentiva'),
			__('Customers', 'mhm-rentiva'),
			'edit_users',
			'mhm-rentiva-customers',
			array( new \MHMRentiva\Admin\Customers\CustomersPage(), 'render' )
		);

		// 10. Settings
		add_submenu_page(
			'mhm-rentiva',
			__('Settings', 'mhm-rentiva'),
			__('Settings', 'mhm-rentiva'),
			'manage_options',
			'mhm-rentiva-settings',
			array( self::class, 'render_settings_page' )
		);

		// 11. Shortcode Pages (Administrative/Frontend Utility)
		if (class_exists(\MHMRentiva\Admin\Settings\ShortcodePages::class)) {
			add_submenu_page(
				'mhm-rentiva',
				__('Shortcode Pages', 'mhm-rentiva'),
				__('Shortcode Pages', 'mhm-rentiva'),
				'manage_options',
				'mhm-rentiva-shortcode-pages',
				array( \MHMRentiva\Admin\Settings\ShortcodePages::register(), 'render_page' )
			);
		}

		// 12. Setup Wizard
		if (class_exists(\MHMRentiva\Admin\Setup\SetupWizard::class)) {
			add_submenu_page(
				'mhm-rentiva',
				__('Setup Wizard', 'mhm-rentiva'),
				__('Setup Wizard', 'mhm-rentiva'),
				'manage_options',
				'mhm-rentiva-setup',
				array( new \MHMRentiva\Admin\Setup\SetupWizard(), 'render_page' )
			);
		}

		// 13. About
		if (class_exists(\MHMRentiva\Admin\About\About::class)) {
			add_submenu_page(
				'mhm-rentiva',
				__('About', 'mhm-rentiva'),
				__('About', 'mhm-rentiva'),
				'manage_options',
				'mhm-rentiva-about',
				array( new \MHMRentiva\Admin\About\About(), 'render_page' )
			);
		}

		// Remove WordPress's automatically created "MHM Rentiva" submenu
		remove_submenu_page('mhm-rentiva', 'mhm-rentiva');
	}

	/**
	 * Vendor (Bayi) menus — registered at priority 15 so they always appear at the
	 * bottom. Lite itself has no vendor submenus to add here — all three moved to
	 * the add-on's own menu-registration code — but the hook stays registered so
	 * the priority slot is reserved and the add-on's own later-priority
	 * admin_menu callback appends after whatever Lite would have rendered here.
	 */
	public static function add_bayi_menus(): void
	{
	}

	public static function slug(): string
	{
		return 'mhm-rentiva';
	}

	/**
	 * Fix parent menu - For Vehicle and Booking post types
	 */
	public static function fix_parent_file($parent_file)
	{
		global $current_screen;

		if (! $current_screen || ! $parent_file) {
			return $parent_file;
		}

		// When in Vehicle post type editor
		if ($current_screen->post_type === 'mhmrentiva_vehicle') {
			return 'mhm-rentiva';
		}

		// When in Vehicle addon post type editor
		if ($current_screen->post_type === 'mhmrentiva_addon') {
			return 'mhm-rentiva';
		}

		// When in Booking post type editor
		if ($current_screen->post_type === 'mhmrentiva_booking') {
			return 'mhm-rentiva';
		}

		return $parent_file;
	}

	/**
	 * Fix submenu - Mark active page
	 */
	public static function fix_submenu_file($submenu_file)
	{
		global $current_screen, $pagenow;

		if (! $current_screen || $submenu_file === null) {
			return $submenu_file;
		}

		// When in Vehicle post type editor, make "Vehicles" active
		if ($current_screen->post_type === 'mhmrentiva_vehicle' && ( $pagenow === 'post.php' || $pagenow === 'post-new.php' )) {
			return 'edit.php?post_type=mhmrentiva_vehicle';
		}

		// When in Vehicle addon editor, make "Additional Services" active
		if ($current_screen->post_type === 'mhmrentiva_addon' && ( $pagenow === 'post.php' || $pagenow === 'post-new.php' )) {
			return 'edit.php?post_type=mhmrentiva_addon';
		}

		// When in Booking editor, make "Bookings" active
		if ($current_screen->post_type === 'mhmrentiva_booking' && ( $pagenow === 'post.php' || $pagenow === 'post-new.php' )) {
			return 'edit.php?post_type=mhmrentiva_booking';
		}

		return $submenu_file;
	}

	/**
	 * Render main settings page
	 *
	 * This function has been moved to SettingsPage class - safe refactoring
	 *
	 * @return void
	 */
	public static function render_settings_page(): void
	{
		// Use new Settings system
		\MHMRentiva\Admin\Settings\Settings::render_settings_page();
	}
}
