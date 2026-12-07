<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Settings;

use MHMRentiva\Admin\Booking\Legal\BusinessIdentity;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Admin\Settings\Groups\BookingSettings;
use MHMRentiva\Tests\Support\CanonicalHtml;
use MHMRentiva\Tests\Support\FakeCountryProfile;
use WP_UnitTestCase;

/**
 * The business details, the record retention years and the country profile
 * slot on the Booking tab: empty and off by default, so a site that updates
 * behaves as before.
 */
final class BusinessIdentitySettingsTest extends WP_UnitTestCase
{
    private const FIELDS = array(
        'mhmrentiva_business_legal_name',
        'mhmrentiva_business_address',
        'mhmrentiva_business_tax_id',
        'mhmrentiva_business_registry_id',
        'mhmrentiva_business_phone',
        'mhmrentiva_business_email',
        'mhmrentiva_business_incident_contact',
    );

    public function tearDown(): void
    {
        delete_option('mhmrentiva_settings');
        remove_all_filters('mhmrentiva_country_profiles');
        remove_all_filters('mhmrentiva_business_identity');
        // add_settings_field() writes to globals: one test's selector must not
        // show up in the next test's render.
        unset($GLOBALS['wp_settings_fields'], $GLOBALS['wp_settings_sections']);
        parent::tearDown();
    }

    public function test_defaults_keep_todays_behaviour(): void
    {
        delete_option('mhmrentiva_settings');
        $defaults = BookingSettings::get_default_settings();

        foreach (self::FIELDS as $key) {
            $this->assertSame('', $defaults[ $key ], $key);
            $this->assertSame('', SettingsCore::get($key, 'x'), $key);
        }
        $this->assertSame(0, $defaults['mhmrentiva_legal_retention_years']);
        $this->assertSame(0, (int) SettingsCore::get('mhmrentiva_legal_retention_years', 9));
        $this->assertSame('', $defaults['mhmrentiva_country_profile']);
        $this->assertSame('', SettingsCore::get('mhmrentiva_country_profile', 'x'));
    }

    public function test_sanitizer_keeps_new_keys(): void
    {
        $out = SettingsSanitizer::sanitize(array(
            'current_active_tab'                   => 'booking',
            'mhmrentiva_business_legal_name'       => 'Harbor Rentals <b>Ltd</b>',
            'mhmrentiva_business_address'          => "1 Quay Street\nPort Town",
            'mhmrentiva_business_tax_id'           => '1234567890',
            'mhmrentiva_business_registry_id'      => '0123-4567',
            'mhmrentiva_business_phone'            => '+90 212 555 01 01',
            'mhmrentiva_business_email'            => 'office@example.com',
            'mhmrentiva_business_incident_contact' => '+90 532 555 02 02 (24h)',
            'mhmrentiva_legal_retention_years'     => '5',
        ));

        $this->assertSame('Harbor Rentals Ltd', $out['mhmrentiva_business_legal_name']);
        $this->assertSame("1 Quay Street\nPort Town", $out['mhmrentiva_business_address']);
        $this->assertSame('1234567890', $out['mhmrentiva_business_tax_id']);
        $this->assertSame('0123-4567', $out['mhmrentiva_business_registry_id']);
        $this->assertSame('+90 212 555 01 01', $out['mhmrentiva_business_phone']);
        $this->assertSame('office@example.com', $out['mhmrentiva_business_email']);
        $this->assertSame('+90 532 555 02 02 (24h)', $out['mhmrentiva_business_incident_contact']);
        $this->assertSame(5, $out['mhmrentiva_legal_retention_years']);

        $high = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_legal_retention_years' => '99'));
        $this->assertSame(10, $high['mhmrentiva_legal_retention_years']);
        $low = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_legal_retention_years' => '-1'));
        $this->assertSame(0, $low['mhmrentiva_legal_retention_years']);

        $bad = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_business_email' => 'not an e-mail'));
        $this->assertSame('', $bad['mhmrentiva_business_email']);
    }

    public function test_the_address_keeps_its_line_breaks_on_a_programmatic_save(): void
    {
        update_option('mhmrentiva_settings', array('mhmrentiva_business_address' => "1 Quay Street\nPort Town"));

        $out = SettingsSanitizer::sanitize(get_option('mhmrentiva_settings'));

        $this->assertSame("1 Quay Street\nPort Town", $out['mhmrentiva_business_address']);
    }

    public function test_the_profile_is_kept_only_when_registered(): void
    {
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('tr' => new FakeCountryProfile('tr')));

        $ok = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => 'tr'));
        $this->assertSame('tr', $ok['mhmrentiva_country_profile']);

        $unknown = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => 'xx'));
        $this->assertSame('', $unknown['mhmrentiva_country_profile']);

        $none = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => ''));
        $this->assertSame('', $none['mhmrentiva_country_profile']);
    }

    public function test_a_save_without_the_profile_field_keeps_the_stored_profile(): void
    {
        // The profile add-on is switched off: the field is not on the form, and
        // saving the tab must not forget the choice for when it comes back.
        update_option('mhmrentiva_settings', array('mhmrentiva_country_profile' => 'tr'));

        $out = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking'));

        $this->assertSame('tr', $out['mhmrentiva_country_profile']);
    }

    public function test_a_stored_profile_whose_add_on_is_off_stays_selected_beside_other_profiles(): void
    {
        // "tr" is stored, its add-on is off, another add-on registers "de": the
        // selector is on the form and must still carry "tr", selected, so a
        // save of the tab does not replace it with None.
        update_option('mhmrentiva_settings', array('mhmrentiva_country_profile' => 'tr'));
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('de' => new FakeCountryProfile('de')));
        set_current_screen('dashboard');
        BookingSettings::register();

        ob_start();
        BookingSettings::render_settings_section();
        $html = (string) ob_get_clean();

        $this->assertSame(1, CanonicalHtml::count_tags($html, '<option value="tr" selected>'));
        $this->assertStringContainsString('plugin not active', $html);

        $kept = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => 'tr'));
        $this->assertSame('tr', $kept['mhmrentiva_country_profile']);

        $switched = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => 'de'));
        $this->assertSame('de', $switched['mhmrentiva_country_profile']);

        $cleared = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => ''));
        $this->assertSame('', $cleared['mhmrentiva_country_profile']);
    }

    public function test_an_unregistered_id_other_than_the_stored_one_is_refused(): void
    {
        update_option('mhmrentiva_settings', array('mhmrentiva_country_profile' => 'tr'));
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('de' => new FakeCountryProfile('de')));

        $out = SettingsSanitizer::sanitize(array('current_active_tab' => 'booking', 'mhmrentiva_country_profile' => 'xx'));

        $this->assertSame('', $out['mhmrentiva_country_profile']);
    }

    public function test_the_booking_tab_renders_the_fields_and_hides_the_profile_selector_without_profiles(): void
    {
        set_current_screen('dashboard');
        BookingSettings::register();

        ob_start();
        BookingSettings::render_settings_section();
        $html = (string) ob_get_clean();

        foreach (self::FIELDS as $key) {
            $this->assertStringContainsString($key, $html, $key);
        }
        $this->assertStringContainsString('mhmrentiva_legal_retention_years', $html);
        $this->assertStringContainsString('0 = lock off.', $html);
        $this->assertStringNotContainsString('mhmrentiva_country_profile', $html);
    }

    public function test_the_profile_selector_appears_when_a_profile_is_registered(): void
    {
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('tr' => new FakeCountryProfile('tr')));
        set_current_screen('dashboard');
        BookingSettings::register();

        ob_start();
        BookingSettings::render_settings_section();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('name="mhmrentiva_settings[mhmrentiva_country_profile]"', $html);
        $this->assertStringContainsString('Fake tr', $html);
    }

    public function test_business_identity_for_a_booking_reads_the_settings_and_passes_the_filter(): void
    {
        update_option('mhmrentiva_settings', array(
            'mhmrentiva_business_legal_name' => 'Harbor Rentals Ltd',
            'mhmrentiva_business_address'    => "1 Quay Street\nPort Town",
            'mhmrentiva_business_email'      => 'office@example.com',
        ));
        $booking_id = self::factory()->post->create(array('post_type' => 'mhmrentiva_booking'));

        $identity = BusinessIdentity::for_booking($booking_id);

        $this->assertSame('Harbor Rentals Ltd', $identity['legal_name']);
        $this->assertSame("1 Quay Street\nPort Town", $identity['address']);
        $this->assertSame('office@example.com', $identity['email']);
        $this->assertSame('', $identity['tax_id']);
        $this->assertSame('site', $identity['source']);
        $this->assertSame(array(), $identity['extra']);
        $this->assertSame(array(), $identity['warnings']);

        $seen = null;
        add_filter('mhmrentiva_business_identity', static function (array $id, int $bid) use (&$seen): array {
            $seen      = $bid;
            $id['source']     = 'site_fallback_for_vendor';
            $id['warnings'][] = 'vendor_identity_missing';
            return $id;
        }, 10, 2);

        $filtered = BusinessIdentity::for_booking($booking_id);
        $this->assertSame($booking_id, $seen);
        $this->assertSame('site_fallback_for_vendor', $filtered['source']);
        $this->assertSame(array('vendor_identity_missing'), $filtered['warnings']);
        $this->assertSame('Harbor Rentals Ltd', $filtered['legal_name']);
    }

    public function test_a_filter_that_breaks_the_shape_does_not_break_the_document(): void
    {
        add_filter('mhmrentiva_business_identity', static fn (): string => 'oops');
        $booking_id = self::factory()->post->create(array('post_type' => 'mhmrentiva_booking'));

        $identity = BusinessIdentity::for_booking($booking_id);

        $this->assertSame('', $identity['legal_name']);
        $this->assertSame('site', $identity['source']);
        $this->assertSame(array(), $identity['warnings']);
    }
}
