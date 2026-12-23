<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PricingCalendar;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Core\LanguageHelper;

/**
 * Pricing calendar admin screen (React). PHP prints the header and the root
 * element, and hands the script what the REST routes do not carry.
 */
final class PricingCalendarPage {

	use \MHMRentiva\Admin\Core\Traits\AdminHelperTrait;

	public const SLUG = 'mhm-rentiva-pricing-calendar';

	private const SCRIPT_HANDLE = 'mhm-rentiva-react-pricing-calendar';

	public static function register(): void
	{
		add_action('admin_enqueue_scripts', array( self::class, 'enqueue_assets' ));
	}

	public static function title(): string
	{
		return __('Pricing calendar', 'mhm-rentiva');
	}

	public function render(): void
	{
		if (! current_user_can('manage_options')) {
			return;
		}

		// The script adds its Save button to the header's actions container.
		echo '<div class="wrap mhm-rentiva-wrap pricing-calendar-page">';
		$this->render_admin_header(
			self::title(),
			array(
				array(
					'type' => 'documentation',
					'url'  => \MHMRentiva\Admin\Core\Utilities\UXHelper::get_docs_url(),
				),
			)
		);
		echo '<div id="mhm-pricing-calendar-root"></div></div>';
	}

	public static function enqueue_assets(string $hook): void
	{
		if (false === strpos($hook, self::SLUG)) {
			return;
		}

		// wp-hooks is named here because extensions rely on it whether or not
		// this bundle happens to import it.
		AssetManager::enqueue_react_page('pricing-calendar', array( 'wp-hooks' ));
		AssetManager::enqueue_kit('admin');

		wp_enqueue_style(
			'mhm-rentiva-pricing-calendar',
			AssetManager::get_asset_url('build/admin/pricing-calendar.css'),
			array(),
			AssetManager::get_file_version('build/admin/pricing-calendar.css')
		);

		wp_localize_script(self::SCRIPT_HANDLE, 'mhmRentivaPricingCalendar', self::script_data());

		/**
		 * Fires on the Pricing calendar screen once its script is enqueued, so
		 * that an extension can enqueue a script that depends on it.
		 *
		 * @param string $handle Script handle of the screen.
		 */
		do_action('mhmrentiva_pricing_calendar_enqueue', self::SCRIPT_HANDLE);
	}

	/**
	 * Numbers stay numbers only below the top level: wp_localize_script()
	 * turns top-level scalars into strings.
	 *
	 * @return array<string, mixed>
	 */
	private static function script_data(): array
	{
		global $wp_locale;

		$days = array();
		for ($iso = 1; $iso <= 7; $iso++) {
			// WP_Locale counts from Sunday = 0.
			$name   = (string) $wp_locale->get_weekday($iso % 7);
			$days[] = array(
				'iso'   => $iso,
				'name'  => $name,
				'short' => (string) $wp_locale->get_weekday_abbrev($name),
			);
		}

		// The viewer's locale, like the translated strings beside it. Only
		// language and region: Intl rejects segments such as "ao90".
		$locale = implode('_', array_slice(explode('_', determine_locale()), 0, 2));

		return array(
			'currency'           => CurrencyHelper::get_js_currency_payload(),
			'dateFormat'         => (string) get_option('date_format', 'Y-m-d'),
			'locale'             => LanguageHelper::wp_locale_to_js_locale($locale),
			'today'              => wp_date('Y-m-d'),
			'week'               => array(
				'startsOn' => (int) get_option('start_of_week', 1),
				'days'     => $days,
			),
			'vehicleSettingsUrl' => admin_url('admin.php?page=mhm-rentiva-settings&tab=vehicle'),
		);
	}
}
