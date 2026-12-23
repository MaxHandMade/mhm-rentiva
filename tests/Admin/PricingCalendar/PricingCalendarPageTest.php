<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\PricingCalendar;

use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\PricingCalendar\PricingCalendarPage;
use MHMRentiva\Admin\Utilities\Menu\Menu;
use WP_UnitTestCase;

/**
 * The PHP side of the Pricing calendar screen: menu entry, shell, assets,
 * the extension action and the data the script gets from the page.
 */
final class PricingCalendarPageTest extends WP_UnitTestCase {

	private const HOOK   = 'mhm-rentiva_page_mhm-rentiva-pricing-calendar';
	private const HANDLE = 'mhm-rentiva-react-pricing-calendar';

	/** @var array<string, mixed> */
	private array $saved = array();

	protected function setUp(): void
	{
		parent::setUp();

		// Core's registries outlive a test: start empty and hand them back.
		foreach (array( 'wp_scripts', 'wp_styles', 'menu', 'submenu', 'mhmuicore_react_nonce_added' ) as $name) {
			$this->saved[ $name ] = $GLOBALS[ $name ] ?? null;
		}
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;
		$GLOBALS['menu']       = array();
		$GLOBALS['submenu']    = array();

		$this->log_in_as('administrator');
	}

	protected function tearDown(): void
	{
		foreach ($this->saved as $name => $value) {
			$GLOBALS[ $name ] = $value;
		}
		parent::tearDown();
	}

	private function log_in_as(string $role): void
	{
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => $role )));
	}

	/** @return list<array<int, string>> */
	private function plugin_submenu(): array
	{
		return array_values($GLOBALS['submenu']['mhm-rentiva'] ?? array());
	}

	/** @return array<string, mixed> */
	private function localized_data(): array
	{
		$inline = (string) wp_scripts()->get_data(self::HANDLE, 'data');
		$this->assertSame(1, preg_match('/var mhmRentivaPricingCalendar = (\{.*\});/', $inline, $match), $inline);

		return (array) json_decode($match[1], true);
	}

	private function render(): string
	{
		ob_start();
		( new PricingCalendarPage() )->render();

		return (string) ob_get_clean();
	}

	public function test_menu_registered_for_admin_only(): void
	{
		Menu::add_menu();

		$items = $this->plugin_submenu();
		$slugs = array_column($items, 2);
		$index = array_search(PricingCalendarPage::SLUG, $slugs, true);

		$this->assertNotFalse($index, 'The page has no menu entry.');
		$this->assertSame('vehicle-settings', $slugs[ $index - 1 ], 'It closes the vehicles group.');
		$this->assertSame('Pricing calendar', $items[ $index ][0]);
		$this->assertSame('manage_options', $items[ $index ][1]);

		$GLOBALS['submenu'] = array();
		$this->log_in_as('editor');
		Menu::add_menu();

		$this->assertNotContains(PricingCalendarPage::SLUG, array_column($this->plugin_submenu(), 2));
	}

	public function test_render_prints_the_header_and_the_root(): void
	{
		$html = $this->render();

		$this->assertStringContainsString('<h1>Pricing calendar</h1>', $html);
		// The script adds its Save button to this container.
		$this->assertStringContainsString('<div class="mhm-admin-header-actions">', $html);
		$this->assertStringContainsString('Documentation', $html);
		// kses closes a void tag as "<hr ... />" on older WordPress versions.
		$this->assertMatchesRegularExpression('#<hr class="wp-header-end"\s*/?>#', $html);
		$this->assertStringContainsString('<div id="mhm-pricing-calendar-root"></div>', $html);
	}

	public function test_render_prints_nothing_without_the_capability(): void
	{
		$this->log_in_as('editor');

		$this->assertSame('', $this->render());
	}

	public function test_menu_registration_hooks_the_page_assets(): void
	{
		Menu::register();

		$this->assertNotFalse(has_action('admin_enqueue_scripts', array( PricingCalendarPage::class, 'enqueue_assets' )));
	}

	public function test_enqueue_action_fires_with_handle(): void
	{
		$calls = array();
		add_action(
			'mhmrentiva_pricing_calendar_enqueue',
			static function (string $handle) use (&$calls): void {
				$calls[] = array( $handle, wp_script_is($handle, 'enqueued') );
			}
		);

		PricingCalendarPage::enqueue_assets(self::HOOK);

		$this->assertSame(array( array( self::HANDLE, true ) ), $calls);
		$this->assertContains('wp-hooks', wp_scripts()->registered[ self::HANDLE ]->deps);
		$this->assertTrue(wp_style_is('mhm-rentiva-pricing-calendar', 'enqueued'));
	}

	public function test_other_admin_pages_get_nothing(): void
	{
		$before = did_action('mhmrentiva_pricing_calendar_enqueue');

		PricingCalendarPage::enqueue_assets('toplevel_page_mhm-rentiva');

		$this->assertSame($before, did_action('mhmrentiva_pricing_calendar_enqueue'));
		$this->assertFalse(wp_script_is(self::HANDLE, 'enqueued'));
		$this->assertFalse(wp_style_is('mhm-rentiva-pricing-calendar', 'enqueued'));
	}

	public function test_the_script_gets_what_rest_does_not_carry(): void
	{
		global $wp_locale;
		update_option('date_format', 'd.m.Y');
		update_option('start_of_week', 0);
		// A site whose date differs from UTC's at any time of the day, and by a
		// margin of hours: UTC+14 from 10:00 UTC on, UTC-11 before.
		$now    = time();
		$offset = (int) gmdate('G', $now) >= 10 ? 14 : -11;
		update_option('timezone_string', 14 === $offset ? 'Pacific/Kiritimati' : 'Pacific/Pago_Pago');

		PricingCalendarPage::enqueue_assets(self::HOOK);
		$data = $this->localized_data();

		$this->assertSame(CurrencyHelper::get_js_currency_payload(), $data['currency']);
		$this->assertSame('d.m.Y', $data['dateFormat']);
		$this->assertSame('en-US', $data['locale']);
		$this->assertSame(gmdate('Y-m-d', $now + $offset * HOUR_IN_SECONDS), $data['today']);
		$this->assertSame(0, $data['week']['startsOn']);
		$this->assertSame(range(1, 7), array_column($data['week']['days'], 'iso'));
		$this->assertSame(
			array(
				'iso'   => 1,
				'name'  => $wp_locale->get_weekday(1),
				'short' => $wp_locale->get_weekday_abbrev($wp_locale->get_weekday(1)),
			),
			$data['week']['days'][0]
		);
		$this->assertSame($wp_locale->get_weekday(0), $data['week']['days'][6]['name'], 'ISO 7 is Sunday.');
		$this->assertSame(admin_url('admin.php?page=mhm-rentiva-settings&tab=vehicle'), $data['vehicleSettingsUrl']);
	}

	/**
	 * Intl throws a RangeError on a tag it cannot parse, so WordPress's extra
	 * locale segments must not reach it.
	 *
	 * @dataProvider locales
	 */
	public function test_locale_tag_keeps_language_and_region_only(string $locale, string $tag): void
	{
		add_filter('determine_locale', static fn (): string => $locale);

		PricingCalendarPage::enqueue_assets(self::HOOK);

		$this->assertSame($tag, $this->localized_data()['locale']);
	}

	/** @return array<string, array{string, string}> */
	public static function locales(): array
	{
		return array(
			'region'        => array( 'tr_TR', 'tr-TR' ),
			'formal'        => array( 'de_DE_formal', 'de-DE' ),
			'old agreement' => array( 'pt_PT_ao90', 'pt-PT' ),
			'language only' => array( 'ja', 'ja' ),
		);
	}
}
