<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use WP_UnitTestCase;

/**
 * The minimum-days rule has one reader (Util::min_rental_days) and one
 * extension point (the mhm_rentiva_min_rental_days filter).
 */
final class RentalDurationRuleTest extends WP_UnitTestCase
{
	/** @var list<array{0: string, 1: callable}> */
	private array $added = array();

	public function set_up(): void
	{
		parent::set_up();
		$settings                                       = get_option('mhmrentiva_settings', array());
		$settings                                       = is_array($settings) ? $settings : array();
		$settings['mhmrentiva_vehicle_min_rental_days'] = 2;
		$settings['mhmrentiva_vehicle_max_rental_days'] = 30;
		update_option('mhmrentiva_settings', $settings);
	}

	public function tear_down(): void
	{
		foreach ($this->added as $pair) {
			remove_filter($pair[0], $pair[1], 10);
		}
		$this->added = array();
		parent::tear_down();
	}

	private function filter(callable $cb, int $args = 5): void
	{
		add_filter('mhm_rentiva_min_rental_days', $cb, 10, $args);
		$this->added[] = array('mhm_rentiva_min_rental_days', $cb);
	}

	private function ts(string $date, string $time): int
	{
		return (int) SiteTime::instant($date, $time);
	}

	public function test_filter_raises_min_for_vehicle(): void
	{
		$this->filter(static fn () => 5);

		$result = Util::validate_rental_duration(
			$this->ts('2027-06-01', '10:00'),
			$this->ts('2027-06-04', '10:00'),
			123
		);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('min_days', $result->get_error_code());
		$this->assertSame('Minimum rental period is 5 days.', $result->get_error_message());
	}

	public function test_filter_below_one_clamps_to_one(): void
	{
		$this->filter(static fn () => 0);

		$start = $this->ts('2027-06-01', '10:00');
		$end   = $this->ts('2027-06-02', '10:00');

		$this->assertSame(1, Util::min_rental_days(7, $start, $end));
		$this->assertTrue(Util::validate_rental_duration($start, $end, 7));
	}

	public function test_filter_receives_vehicle_dates_and_context(): void
	{
		$seen = array();
		$this->filter(
			static function ($min, $vehicle_id, $start_ts, $end_ts, $context) use (&$seen) {
				$seen[] = array($min, $vehicle_id, $start_ts, $end_ts, $context);
				return $min;
			}
		);

		$start   = $this->ts('2027-06-01', '10:00');
		$end     = $this->ts('2027-06-05', '10:00');
		$context = array('path' => 'admin', 'booking_id' => 42);

		Util::validate_rental_duration($start, $end, 77, $context);

		$this->assertCount(1, $seen);
		$this->assertSame(array(2, 77, $start, $end, $context), $seen[0]);
	}

	public function test_charged_days_boundary(): void
	{
		$start = $this->ts('2027-06-01', '10:00');

		// 1 Jun 10:00 -> 3 Jun 09:30: one charged day, below the minimum of 2.
		$short = $this->ts('2027-06-03', '09:30');
		$this->assertSame(1, SiteTime::rental_days($start, $short));
		$result = Util::validate_rental_duration($start, $short);
		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('min_days', $result->get_error_code());

		// Exactly two days.
		$exact = $this->ts('2027-06-03', '10:00');
		$this->assertSame(2, SiteTime::rental_days($start, $exact));
		$this->assertTrue(Util::validate_rental_duration($start, $exact));

		// One minute over: whatever rental_days says decides.
		$over     = $this->ts('2027-06-03', '10:01');
		$expected = SiteTime::rental_days($start, $over) >= 2;
		$result   = Util::validate_rental_duration($start, $over);
		if ($expected) {
			$this->assertTrue($result);
		} else {
			$this->assertInstanceOf(\WP_Error::class, $result);
		}
	}

	public function test_max_days_behaviour_is_unchanged(): void
	{
		$result = Util::validate_rental_duration(
			$this->ts('2027-06-01', '10:00'),
			$this->ts('2027-08-01', '10:00')
		);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('max_days', $result->get_error_code());
		$this->assertSame('Maximum rental period is 30 days.', $result->get_error_message());
	}
}
