<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarNotices;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * The two one-shot admin notices of the pricing migration (spec §6.7, §6.8;
 * ruling R-b: shown once, never raised again by a later rebuild).
 *
 * @covers \MHMRentiva\Admin\Booking\Pricing\PricingCalendarNotices
 */
final class PricingCalendarNoticesTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		PricingCalendar::reset_request_state();
		delete_option(PricingCalendar::MISSING_NOTICE);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		// The test bootstrap's DatabaseMigrator run migrated the test site.
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
	}

	public function tearDown(): void
	{
		remove_all_actions('admin_notices');
		delete_option(PricingCalendar::MISSING_NOTICE);
		delete_option(PricingCalendarMigration::TZ_NOTICE);
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		parent::tearDown();
	}

	private function as_role(string $role): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => $role )));
	}

	private static function render(): string
	{
		ob_start();
		PricingCalendarNotices::render();
		return (string) ob_get_clean();
	}

	public function test_register_hooks_admin_notices(): void
	{
		PricingCalendarNotices::register();
		$this->assertSame(10, has_action('admin_notices', array( PricingCalendarNotices::class, 'render' )));
	}

	public function test_missing_notice_shown_once_across_two_requests(): void
	{
		$this->as_role('administrator');
		PricingCalendarFixture::legacy(array());
		update_option(PricingCalendarStore::FLAG, '1');
		PricingCalendarStore::forget();

		// Request 1: the resolver finds the flag without the option.
		PricingCalendar::current();
		$html = self::render();
		$this->assertStringContainsString('The pricing calendar could not be found, so standard prices apply. Open Pricing calendar and save it again.', $html);
		$this->assertStringContainsString('notice-warning', $html);
		$this->assertSame('shown', get_option(PricingCalendar::MISSING_NOTICE));

		// Request 2: rebuilt, still missing; nothing shown.
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		PricingCalendar::current();
		$this->assertSame('', self::render());
		$this->assertSame('shown', get_option(PricingCalendar::MISSING_NOTICE));
	}

	public function test_timezone_notice_shown_once(): void
	{
		$this->as_role('administrator');
		update_option(PricingCalendarMigration::TZ_NOTICE, '1', false);

		$html = self::render();
		$this->assertStringContainsString('Prices at month boundaries were corrected', $html);
		$this->assertSame('shown', get_option(PricingCalendarMigration::TZ_NOTICE));
		$this->assertSame('', self::render());
	}

	private static function put_raw(string $raw): void
	{
		global $wpdb;
		$wpdb->replace($wpdb->options, array( 'option_name' => PricingCalendarStore::OPTION, 'option_value' => $raw, 'autoload' => 'no' ));
		PricingCalendarStore::forget();
	}

	private function assert_unreadable_notice(string $html): void
	{
		$this->assertSame(1, substr_count($html, 'notice-error'));
		$this->assertStringContainsString('The pricing calendar cannot be read, so prices cannot be calculated and bookings are stopped.', $html);
		$this->assertStringContainsString('admin.php?page=mhm-rentiva-pricing-calendar', $html);
	}

	public function test_corrupt_calendar_notice_stays_until_repaired(): void
	{
		$this->as_role('administrator');
		update_option(PricingCalendarStore::FLAG, '1');
		self::put_raw('not a calendar');

		$this->assert_unreadable_notice(self::render());
		$this->assert_unreadable_notice(self::render());

		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$this->assertSame('', self::render());

		self::put_raw('not a calendar');
		$this->as_role('editor');
		$this->assertSame('', self::render());
	}

	public function test_database_error_notice(): void
	{
		global $wpdb;
		$this->as_role('administrator');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$break = static fn(string $query): string => 0 === strpos($query, 'SELECT option_value') && false !== strpos($query, PricingCalendarStore::OPTION) ? 'SELECT x FROM mhmrentiva_no_such_table' : $query;
		add_filter('query', $break);
		$suppress = $wpdb->suppress_errors(true);
		$html     = self::render();
		$wpdb->suppress_errors($suppress);
		remove_filter('query', $break);

		$this->assert_unreadable_notice($html);
	}

	public function test_a_healthy_calendar_costs_one_read_per_request(): void
	{
		global $wpdb;
		$this->as_role('administrator');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$this->assertSame('', self::render()); // Warms the option caches.
		PricingCalendarStore::forget();

		$before = $wpdb->num_queries;
		self::render();
		$this->assertSame(1, $wpdb->num_queries - $before);
		self::render();
		$this->assertSame(1, $wpdb->num_queries - $before, 'The request copy is used.');
	}

	public function test_only_site_managers_see_or_consume_the_notices(): void
	{
		$this->as_role('editor');
		update_option(PricingCalendar::MISSING_NOTICE, '1', false);
		update_option(PricingCalendarMigration::TZ_NOTICE, '1', false);

		$this->assertSame('', self::render());
		$this->assertSame('1', get_option(PricingCalendar::MISSING_NOTICE), 'Not consumed by someone who cannot see it.');
		$this->assertSame('1', get_option(PricingCalendarMigration::TZ_NOTICE));

		$this->as_role('administrator');
		$html = self::render();
		$this->assertStringContainsString('could not be found', $html);
		$this->assertStringContainsString('month boundaries', $html);
	}
}
