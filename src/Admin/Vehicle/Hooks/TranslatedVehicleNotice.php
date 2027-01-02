<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Hooks;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\Utilities\SiteLanguages;

/**
 * Warns when a multilingual plugin keeps one copy of each vehicle per language.
 *
 * Bookings belong to a vehicle record, so the copies have separate calendars:
 * the same car is rented out twice for the same days and nobody is told. The
 * setting is the language plugin's; the notice stays until it is changed there.
 */
final class TranslatedVehicleNotice {

	/** Screens the notice prints on. */
	private const SCREENS = array( 'edit-mhmrentiva_vehicle', 'edit-mhmrentiva_booking', 'toplevel_page_mhm-rentiva', 'mhm-rentiva_page_mhm-rentiva-dashboard' );

	public static function register(): void
	{
		add_action('admin_notices', array( self::class, 'render' ));
	}

	public static function render(): void
	{
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (! $screen instanceof \WP_Screen || ! in_array($screen->id, self::SCREENS, true) || ! current_user_can('manage_options') || ! SiteLanguages::translates('mhmrentiva_vehicle')) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p>%2$s</p></div>',
			esc_html__('Your language plugin keeps a separate copy of each vehicle for every language. Each copy has its own calendar, so the same vehicle can be rented twice for the same days.', 'mhm-rentiva'),
			esc_html__('Turn off translation for vehicles in the settings of your language plugin and keep one copy of each vehicle. Translate the pages only: every vehicle is then shown in every language.', 'mhm-rentiva')
		);
	}
}
