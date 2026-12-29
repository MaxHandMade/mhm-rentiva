<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;

/**
 * One-page booking switched on, with a deposit and an agreement: a car at 100 a
 * day and a free three-day window 40 days ahead.
 */
trait OnePageFixtures
{
	private int $vehicle_id;

	private string $from;

	private string $to;

	/** @var array<string, mixed> */
	private array $settings = array();

	private function open_one_page(): void
	{
		$this->settings = array(
			OnePageBooking::OPTION_KEY            => '1',
			'mhmrentiva_rental_deposit_type'      => 'percentage',
			'mhmrentiva_rental_deposit_rate'      => 20,
			'mhmrentiva_vehicle_min_rental_days'  => 1,
			'mhmrentiva_vehicle_max_rental_days'  => 30,
			'mhmrentiva_rental_agreement_enabled' => '1',
			'mhmrentiva_rental_agreement_text'    => 'Terms',
		);
		add_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		add_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false', 999);
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());

		$this->vehicle_id = $this->vehicle('Link Sedan');
		$this->from       = $this->day(40);
		$this->to         = $this->day(43);
	}

	private function close_one_page(): void
	{
		remove_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		remove_filter('mhmrentiva_shortcode_html_cache_enabled', '__return_false', 999);
	}

	/** @return array<string, mixed> */
	public function settings_filter(): array
	{
		return $this->settings;
	}

	/** @return array<int, array<string, mixed>> */
	private function lines(): array
	{
		return array_values(WC()->cart->get_cart());
	}

	private function day(int $ahead): string
	{
		return gmdate('Y-m-d', (int) strtotime(SiteTime::today() . ' 00:00:00 UTC') + $ahead * DAY_IN_SECONDS);
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	private function addon(string $title, bool $required, int $max = 1): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($id, 'mhmrentiva_addon_price', '10');
		update_post_meta($id, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($id, 'mhmrentiva_addon_required', $required ? '1' : '0');
		update_post_meta($id, 'mhmrentiva_addon_max_quantity', (string) $max);

		return $id;
	}

	private function booking(string $pickup, string $dropoff): void
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		foreach (array(
			'status'       => 'confirmed',
			'vehicle_id'   => $this->vehicle_id,
			'pickup_date'  => $pickup,
			'pickup_time'  => '10:00',
			'dropoff_date' => $dropoff,
			'dropoff_time' => '10:00',
			'start_ts'     => (int) SiteTime::instant($pickup, '10:00'),
			'end_ts'       => (int) SiteTime::instant($dropoff, '10:00'),
		) as $key => $value) {
			update_post_meta($id, '_mhmrentiva_' . $key, $value);
		}
	}
}
