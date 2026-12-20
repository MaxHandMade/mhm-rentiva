<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Pricing;

use MHMRentiva\Admin\Booking\Helpers\Cache;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Core\ShortcodeServiceProvider;
use MHMRentiva\Admin\Frontend\Shortcodes\Account\UserDashboard;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Settings\Core\SettingsSanitizer;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * PR 0: the availability answer is cached with its total price. Turning the
 * season multiplier on must not keep serving the old total.
 *
 * K3 Task 2.7: the fingerprint carries the pricing calendar (spec §7,
 * §11.12) and a calendar save can retire every shortcode's cached HTML.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\Cache
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode::flush_all_html_caches
 */
final class AvailabilityPriceCacheTest extends WP_UnitTestCase
{
	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		remove_all_filters('mhmrentiva_pricing_fingerprint_parts');
		remove_all_filters('mhmrentiva_shortcode_html_cache_enabled');
		PricingCalendarStore::forget();
		PricingCalendar::reset_request_state();
		parent::tearDown();
	}

	private function save(bool $season): void
	{
		$input = array(
			'current_active_tab'                    => 'vehicle',
			'mhmrentiva_vehicle_base_price'         => '1.0',
			'mhmrentiva_vehicle_weekend_multiplier' => '1.2',
			'vehicle_pricing'                       => array(
				'seasonal_multipliers' => array(
					'summer' => array( 'multiplier' => '1.3' ),
				),
			),
		);
		if ($season) {
			$input['mhmrentiva_vehicle_seasonal_pricing'] = '1';
		}
		update_option('mhmrentiva_settings', SettingsSanitizer::sanitize($input));
	}

	public function test_saving_pricing_settings_refreshes_cached_total(): void
	{
		$vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '1000');

		$this->save(false);
		$first = Util::check_availability($vehicle_id, '2026-07-13', '10:00', '2026-07-16', '10:00');
		$this->assertTrue($first['ok'], wp_json_encode($first));
		$this->assertEqualsWithDelta(3000.0, (float) $first['total_price'], 0.001);

		$this->save(true);
		$second = Util::check_availability($vehicle_id, '2026-07-13', '10:00', '2026-07-16', '10:00');

		$this->assertEqualsWithDelta(3900.0, (float) $second['total_price'], 0.001);
	}

	public function test_changing_the_daily_price_refreshes_cached_total(): void
	{
		$vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '1000');
		$this->save(false);

		$first = Util::check_availability($vehicle_id, '2026-07-13', '10:00', '2026-07-16', '10:00');
		$this->assertEqualsWithDelta(3000.0, (float) $first['total_price'], 0.001);

		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '1200');
		$second = Util::check_availability($vehicle_id, '2026-07-13', '10:00', '2026-07-16', '10:00');

		$this->assertEqualsWithDelta(3600.0, (float) $second['total_price'], 0.001, 'The cached total must not outlive a price edit.');
	}

	public function test_fingerprint_changes_on_calendar_write_and_hook_parts(): void
	{
		$vehicle_id = self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '1000');

		// Not migrated: the legacy settings are what prices, so they count.
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_weekend_multiplier' => '1.2' ));
		$legacy = $this->fingerprint($vehicle_id);
		PricingCalendarFixture::legacy(array( 'mhmrentiva_vehicle_weekend_multiplier' => '1.5' ));
		$this->assertNotSame($legacy, $this->fingerprint($vehicle_id), 'Before the migration a legacy setting changes the key.');

		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$neutral = $this->fingerprint($vehicle_id);
		$this->assertSame($neutral, $this->fingerprint($vehicle_id), 'Stable while nothing changes.');

		$calendar                    = PricingCalendarFixture::neutral();
		$calendar['extensions']      = array( 'pro' => array( 'min_days' => array( 'p_0000abcd' => 3 ) ) );
		PricingCalendarFixture::set($calendar);
		$written = $this->fingerprint($vehicle_id);
		$this->assertNotSame($neutral, $written, 'A calendar write (extensions included) changes the key.');

		// After the migration the legacy settings no longer price.
		update_option('mhmrentiva_settings', array( 'mhmrentiva_vehicle_weekend_multiplier' => '1.9' ));
		$this->assertSame($written, $this->fingerprint($vehicle_id));

		add_filter(
			'mhmrentiva_pricing_fingerprint_parts',
			static function (array $parts, int $id): array {
				$parts['vehicle_periods'] = 'override-' . $id;
				return $parts;
			},
			10,
			2
		);
		$hooked = $this->fingerprint($vehicle_id);
		$this->assertNotSame($written, $hooked, 'A hooked part changes the key.');

		// An unreadable calendar is a part of its own, never an exception.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: a raw row update_option() would serialize.
		$wpdb->update($wpdb->options, array( 'option_value' => 'not a calendar' ), array( 'option_name' => PricingCalendarStore::OPTION ));
		PricingCalendarStore::forget();
		$unreadable = $this->fingerprint($vehicle_id);
		$this->assertNotSame($hooked, $unreadable);
		$this->assertSame(8, strlen($unreadable));
	}

	public function test_flush_all_html_caches_changes_every_price_shortcode_key(): void
	{
		add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_true');

		$before = array();
		foreach ($this->caching_shortcodes() as $class) {
			$before[ $class ] = $this->cache_key($class);
			$this->assertSame($before[ $class ], $this->cache_key($class), $class . ': stable before the flush.');
		}
		foreach (array( 'VehicleDetails', 'SearchResults', 'VehiclesGrid', 'FeaturedVehicles' ) as $short) {
			$this->assertArrayHasKey('MHMRentiva\\Admin\\Frontend\\Shortcodes\\' . $short, $before, $short . ' shows prices and caches its HTML.');
		}

		AbstractShortcode::flush_all_html_caches();

		foreach ($before as $class => $key) {
			$this->assertNotSame($key, $this->cache_key($class), $class . ': its cached HTML is retired.');
		}
	}

	public function test_flush_all_html_caches_skips_non_abstract_shortcode_classes(): void
	{
		$classes = ShortcodeServiceProvider::registered_classes();
		$this->assertContains(UserDashboard::class, $classes, 'The real registry, UserDashboard included.');
		$this->assertFalse(is_subclass_of(UserDashboard::class, AbstractShortcode::class));
		$this->assertFalse(method_exists(UserDashboard::class, 'cleanup'));

		AbstractShortcode::flush_all_html_caches();

		$this->addToAssertionCount(1); // No fatal error on the non-AbstractShortcode class.
	}

	private function fingerprint(int $vehicle_id): string
	{
		PricingCalendar::reset_request_state();
		$method = new ReflectionMethod(Cache::class, 'pricing_fingerprint');
		$method->setAccessible(true);

		return (string) $method->invoke(null, $vehicle_id);
	}

	/**
	 * Registered AbstractShortcode subclasses whose HTML is cached.
	 *
	 * @return list<class-string<AbstractShortcode>>
	 */
	private function caching_shortcodes(): array
	{
		$out = array();
		foreach (ShortcodeServiceProvider::registered_classes() as $class) {
			if (! is_subclass_of($class, AbstractShortcode::class)) {
				continue;
			}
			$enabled = new ReflectionMethod($class, 'is_caching_enabled');
			$enabled->setAccessible(true);
			if ($enabled->invoke(null)) {
				$out[] = $class;
			}
		}

		return $out;
	}

	private function cache_key(string $class): string
	{
		$method = new ReflectionMethod($class, 'get_cache_key');
		$method->setAccessible(true);

		return (string) $method->invoke(null, array());
	}
}
