<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Core\Utilities\SiteLanguages;
use MHMRentiva\Admin\Core\Utilities\SiteLocaleString;
use MHMRentiva\Admin\Frontend\Account\WooCommerceIntegration;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Plugin;
use MHMRentiva\Tests\Support\FakeLanguagePlugin;
use MHMRentiva\Tests\Support\ShortcodeFixtures;
use WP_UnitTestCase;

/**
 * A site with a page per language: every link leads to the page in the
 * visitor's language, and what the site is built on (rewrite rules, account
 * addresses) stays the same in every request.
 *
 * @covers \MHMRentiva\Admin\Core\ShortcodeUrlManager
 * @covers \MHMRentiva\Admin\Core\Utilities\SiteLanguages
 * @covers \MHMRentiva\Plugin::register_vehicle_rewrite_rules
 * @covers \MHMRentiva\Admin\Frontend\Account\EndpointHelperTrait::get_endpoint_slug
 */
final class MultilingualPagesTest extends WP_UnitTestCase
{
	private FakeLanguagePlugin $languages;

	public function set_up(): void
	{
		parent::set_up();
		$this->set_permalink_structure('/%postname%/');
		$this->languages = new FakeLanguagePlugin();
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
		WooCommerceIntegration::clear_slug_cache();
	}

	public function tear_down(): void
	{
		while (is_locale_switched()) {
			restore_previous_locale();
		}
		FakeLanguagePlugin::remove();
		remove_all_filters('locale');
		remove_all_filters('gettext_with_context');
		set_current_screen('front');
		ShortcodeUrlManager::clear_cache();
		WooCommerceIntegration::clear_slug_cache();
		parent::tear_down();
	}

	private function page(string $name, string $content, int $minutes_ago, string $status = 'publish'): int
	{
		return self::factory()->post->create(array(
			'post_type'    => 'page',
			'post_status'  => $status,
			'post_name'    => $name,
			'post_title'   => $name,
			'post_content' => $content,
			'post_date'    => gmdate('Y-m-d H:i:s', time() - $minutes_ago * MINUTE_IN_SECONDS),
		));
	}

	/**
	 * One translated page; the last language is the newest page, as it is when a
	 * site is translated after it was built.
	 *
	 * @return array<string, int>
	 */
	private function translated(string $shortcode, string $name): array
	{
		$pages = array();
		foreach (array( 'tr', 'de', 'pl' ) as $i => $language) {
			$pages[ $language ] = $this->page("$name-$language", "[$shortcode]", 30 - $i);
		}
		$this->languages->translations($pages);
		$this->forget();

		return $pages;
	}

	private function forget(): void
	{
		wp_cache_flush();
		ShortcodeUrlManager::clear_cache();
	}

	public function test_a_link_leads_to_the_page_in_the_visitor_s_language(): void
	{
		$pages = $this->translated('rentiva_booking_form', 'rezervasyon');

		foreach ($pages as $language => $id) {
			$this->languages->current = $language;
			$this->assertSame(get_permalink($id), ShortcodeUrlManager::get_page_url('rentiva_booking_form'), $language);
		}
	}

	public function test_a_vehicle_opens_on_the_details_page_in_the_visitor_s_language(): void
	{
		$pages   = $this->translated('rentiva_vehicle_details', 'arac');
		$vehicle = ShortcodeFixtures::vehicle();
		$slug    = (string) get_post_field('post_name', $vehicle);

		foreach ($pages as $language => $id) {
			$this->languages->current = $language;
			$this->assertSame(get_permalink($id) . $slug . '/', ShortcodeUrlManager::vehicle_page_url($vehicle), $language);
		}
	}

	/** The language menu and the alternate links search engines read: the same car, not the bare page. */
	public function test_switching_the_language_stays_on_the_vehicle(): void
	{
		$pages   = $this->translated('rentiva_vehicle_details', 'arac');
		$vehicle = ShortcodeFixtures::vehicle();
		$slug    = (string) get_post_field('post_name', $vehicle);
		$german  = (string) get_permalink($pages['de']);
		$this->go_to(get_permalink($pages['tr']));
		$this->assertSame($german, apply_filters('pll_translation_url', $german, 'de'), 'the page itself');

		set_query_var('mhmrentiva_vehicle_slug', $slug);
		$this->assertSame($german . $slug . '/', apply_filters('pll_translation_url', $german, 'de'));
		$this->assertSame('', (string) apply_filters('pll_translation_url', null, 'ru'), 'no page in that language');
		$other = (string) get_permalink($this->page('baska', 'x', 1));
		$this->assertSame($other, apply_filters('pll_translation_url', $other, 'ru'), 'its translation shows no vehicle');
	}

	public function test_an_address_of_ours_in_the_visitor_s_language(): void
	{
		$url = home_url('/bayiler/');
		$this->languages->current = 'de';
		$this->assertSame(home_url('/de/bayiler/'), SiteLanguages::address($url));
		$this->assertSame($url, SiteLanguages::address($url, 'tr'));
		$this->assertSame(array( 'tr', 'de', 'pl' ), SiteLanguages::all());

		FakeLanguagePlugin::remove();
		$this->assertSame($url, SiteLanguages::address($url));
		$this->assertSame(array(), SiteLanguages::all());
	}

	/** Account addresses, the page list in wp-admin and the setup wizard ask for this one. */
	public function test_the_site_s_own_page_is_the_one_in_the_default_language(): void
	{
		$pages = $this->translated('rentiva_booking_form', 'rezervasyon');

		foreach (array( 'tr', 'de', 'pl', 'all', false, null ) as $language) {
			$this->languages->current = $language;
			$this->assertSame($pages['tr'], ShortcodeUrlManager::get_page_id('rentiva_booking_form'));
		}
	}

	/** @return array<string, array{mixed}> */
	public static function no_language(): array
	{
		return array( 'none chosen (Polylang)' => array( false ), 'not asked yet' => array( null ), 'all languages (WPML)' => array( 'all' ), 'one without a page' => array( 'ru' ) );
	}

	/**
	 * @dataProvider no_language
	 * @param mixed $language
	 */
	public function test_without_a_language_or_a_page_in_it_the_site_s_own_page_is_linked($language): void
	{
		$pages                    = $this->translated('rentiva_booking_form', 'rezervasyon');
		$this->languages->current = $language;

		$this->assertSame(get_permalink($pages['tr']), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
	}

	public function test_a_draft_translation_is_not_linked(): void
	{
		$tr = $this->page('form', '[rentiva_booking_form]', 9);
		$de = $this->page('formular', '[rentiva_booking_form]', 8, 'draft');
		$this->languages->translations(array( 'tr' => $tr, 'de' => $de ));
		$this->forget();
		$this->languages->current = 'de';

		$this->assertSame(get_permalink($tr), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
		$this->assertSame(0, SiteLanguages::translation($tr, 'de'));
	}

	/** A landing page with the same form does not take the place of the translation. */
	public function test_the_translation_goes_before_a_newer_page_of_that_language(): void
	{
		$pages = $this->translated('rentiva_booking_form', 'rezervasyon');
		$this->languages->translations(array( 'de' => $this->page('angebot', '[rentiva_booking_form]', 1) ));
		$this->forget();
		$this->languages->current = 'de';

		$this->assertSame(get_permalink($pages['de']), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
	}

	/** Pages made per language but never linked to each other still serve their language. */
	public function test_pages_not_linked_as_translations_serve_their_own_language(): void
	{
		$tr = $this->page('form', '[rentiva_booking_form]', 9);
		$de = $this->page('formular', '[rentiva_booking_form]', 8);
		$this->languages->translations(array( 'tr' => $tr ));
		$this->languages->translations(array( 'de' => $de ));
		$this->forget();

		$this->assertSame($tr, ShortcodeUrlManager::get_page_id('rentiva_booking_form'));
		$this->languages->current = 'de';
		$this->assertSame(get_permalink($de), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
	}

	/** One language built with Elementor, the other with the classic editor. */
	public function test_an_elementor_translation_is_found_next_to_a_classic_page(): void
	{
		$tr = $this->page('form', '[rentiva_booking_form]', 9);
		$de = $this->page('formular', '', 8);
		update_post_meta($de, '_elementor_edit_mode', 'builder');
		update_post_meta($de, '_elementor_data', '[{"widgetType":"rv-booking-form"}]');
		$this->languages->translations(array( 'tr' => $tr, 'de' => $de ));
		$this->forget();
		$this->languages->current = 'de';

		$this->assertSame(get_permalink($de), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
	}

	public function test_an_address_typed_in_the_settings_leads_to_its_translation(): void
	{
		$tr = $this->page('ozel-form', 'x', 9);
		$de = $this->page('eigenes-formular', 'x', 8);
		$this->languages->translations(array( 'tr' => $tr, 'de' => $de ));
		$this->languages->current = 'de';
		$typed                    = array(
			(string) get_permalink($tr)                  => (string) get_permalink($de),
			untrailingslashit((string) get_permalink($tr)) => (string) get_permalink($de),
			get_permalink($tr) . '?utm=x'                => get_permalink($tr) . '?utm=x',
			'https://elsewhere.example/form/'            => 'https://elsewhere.example/form/',
		);
		foreach ($typed as $address => $expected) {
			update_option('mhmrentiva_settings', array( 'mhmrentiva_booking_url' => $address ));
			$this->forget();
			$this->assertSame($expected, ShortcodeUrlManager::get_page_url('rentiva_booking_form'), $address);
		}
	}

	public function test_every_language_s_page_is_recognised_as_the_booking_page(): void
	{
		$this->assertFalse(BookingForm::is_booking_page(), 'no page at all');
		$pages = $this->translated('rentiva_booking_form', 'rezervasyon');
		$other = $this->page('baska', 'x', 1);

		foreach ($pages as $language => $id) {
			$this->go_to((string) get_permalink($id));
			$this->assertTrue(BookingForm::is_booking_page(), $language);
		}
		$this->go_to((string) get_permalink($other));
		$this->assertFalse(BookingForm::is_booking_page());
	}

	private function register_rules(): void
	{
		( new \ReflectionClass(Plugin::class) )->newInstanceWithoutConstructor()->register_vehicle_rewrite_rules();
	}

	public function test_each_details_page_has_its_address_rule(): void
	{
		global $wp_rewrite;
		$pages                       = $this->translated('rentiva_vehicle_details', 'arac');
		$wp_rewrite->extra_rules_top = array();

		$this->register_rules();

		foreach ($pages as $language => $id) {
			$this->assertSame(
				'index.php?page_id=' . $id . '&mhmrentiva_vehicle_slug=$matches[1]',
				$wp_rewrite->extra_rules_top[ '^arac\-' . $language . '/([^/]+)/?$' ] ?? null,
				$language
			);
		}
	}

	/** The rules are written once and then left alone, whichever language asks. */
	public function test_switching_languages_does_not_rebuild_the_address_table(): void
	{
		$this->translated('rentiva_vehicle_details', 'arac');
		$this->register_rules();
		flush_rewrite_rules(false);
		$written = 0;
		$count   = static function ($value) use (&$written) {
			++$written;
			return $value;
		};
		add_filter('pre_update_option_rewrite_rules', $count);

		foreach (array( 'de', 'tr', 'pl', false ) as $language) {
			$this->languages->current = $language;
			ShortcodeUrlManager::clear_cache();
			$this->register_rules();
		}
		remove_filter('pre_update_option_rewrite_rules', $count);

		$this->assertSame(0, $written);
	}

	/** The language filter of a wp-admin list chooses what is shown, not who reads. */
	public function test_wp_admin_links_the_site_s_own_page(): void
	{
		$pages                    = $this->translated('rentiva_booking_form', 'rezervasyon');
		$this->languages->current = 'de';
		set_current_screen('edit-page');

		$this->assertSame(get_permalink($pages['tr']), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
	}

	/** An e-mail goes out in the site's language, also when a German visitor set it off. */
	public function test_a_text_in_the_site_s_language_links_the_site_s_own_page(): void
	{
		$pages                    = $this->translated('rentiva_booking_form', 'rezervasyon');
		$this->languages->current = 'de';
		switch_to_locale('de_DE');

		$this->assertSame(get_permalink($pages['de']), ShortcodeUrlManager::get_page_url('rentiva_booking_form'), 'the page around it');
		$this->assertSame(
			get_permalink($pages['tr']),
			SiteLocaleString::in_site_locale(static fn(): string => ShortcodeUrlManager::get_page_url('rentiva_booking_form'))
		);
	}

	public function test_a_site_with_one_language_keeps_the_newest_page(): void
	{
		FakeLanguagePlugin::remove();
		$this->page('eski', '[rentiva_booking_form]', 9);
		$new = $this->page('yeni', '[rentiva_booking_form]', 1);
		$this->forget();

		$this->assertSame('', SiteLanguages::visitor_language());
		$this->assertSame($new, ShortcodeUrlManager::get_page_id('rentiva_booking_form'));
		$this->assertSame(array( $new ), ShortcodeUrlManager::get_page_ids('rentiva_booking_form'));
		$this->assertSame(get_permalink($new), ShortcodeUrlManager::get_page_url('rentiva_booking_form'));
		$this->assertFalse(SiteLanguages::translates('page'));
	}

	/**
	 * German writes "ö" as "oe" where every other language writes "o", so the
	 * slug of a Turkish site changed with the visitor and the whole address table
	 * was rebuilt on every switch to or from German.
	 */
	public function test_an_account_address_is_spelled_alike_for_every_visitor(): void
	{
		add_filter('gettext_with_context', static fn(string $translation, string $text): string => 'rentiva-payment-history' === $text ? 'rentiva-ödeme-geçmişi' : $translation, 10, 2);
		$this->assertSame('rentiva-odeme-gecmisi', WooCommerceIntegration::get_endpoint_slug('payment_history'), 'the site\'s own');

		WooCommerceIntegration::clear_slug_cache();
		switch_to_locale('de_DE');
		$this->assertSame('rentiva-oedeme-gecmisi', sanitize_title('rentiva-ödeme-geçmişi'), 'the ground: German spells it its own way');

		$this->assertSame('rentiva-odeme-gecmisi', WooCommerceIntegration::get_endpoint_slug('payment_history'));
	}
}
