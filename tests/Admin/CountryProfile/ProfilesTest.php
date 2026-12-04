<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\CountryProfile;

use MHMRentiva\Admin\CountryProfile\Profiles;
use MHMRentiva\Tests\Support\FakeCountryProfile;
use WP_UnitTestCase;

/**
 * The country profile slot: a profile is active only while the option names
 * it and an add-on registers it through the filter.
 */
final class ProfilesTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Profiles::reset_for_tests();
    }

    public function tearDown(): void
    {
        delete_option('mhmrentiva_settings');
        remove_all_filters('mhmrentiva_country_profiles');
        Profiles::reset_for_tests();
        parent::tearDown();
    }

    public function test_no_profile_by_default(): void
    {
        $this->assertNull(Profiles::active());
        $this->assertSame(array(), Profiles::registered());
    }

    public function test_unknown_profile_id_is_inactive(): void
    {
        update_option('mhmrentiva_settings', array('mhmrentiva_country_profile' => 'tr'));

        $this->assertNull(Profiles::active());
    }

    public function test_registered_profile_is_returned_and_registered_once(): void
    {
        $profile = new FakeCountryProfile('tr');
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('tr' => $profile));
        update_option('mhmrentiva_settings', array('mhmrentiva_country_profile' => 'tr'));

        $this->assertSame('tr', Profiles::active()?->id());

        Profiles::boot();
        Profiles::boot();
        $this->assertSame(1, $profile->registered);
    }

    public function test_a_registered_profile_not_chosen_is_not_active_and_not_registered(): void
    {
        $profile = new FakeCountryProfile('tr');
        add_filter('mhmrentiva_country_profiles', static fn (array $p): array => $p + array('tr' => $profile));

        $this->assertNull(Profiles::active());
        $this->assertSame(array('tr' => 'Fake tr'), Profiles::labels());

        Profiles::boot();
        $this->assertSame(0, $profile->registered);
    }

    public function test_entries_that_are_not_profiles_or_sit_under_another_id_are_ignored(): void
    {
        add_filter('mhmrentiva_country_profiles', static fn (): array => array(
            'tr' => 'not a profile',
            'de' => new FakeCountryProfile('at'),
            'gr' => new FakeCountryProfile('gr'),
        ));

        $this->assertSame(array('gr'), array_keys(Profiles::registered()));
    }
}
