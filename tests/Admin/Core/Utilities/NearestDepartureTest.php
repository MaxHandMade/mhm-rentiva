<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core\Utilities;

use MHMRentiva\Admin\Core\Utilities\NearestDeparture;
use WP_UnitTestCase;

/**
 * The nearest-departure ordering the occupancy calendar rows use.
 *
 * @covers \MHMRentiva\Admin\Core\Utilities\NearestDeparture
 */
final class NearestDepartureTest extends WP_UnitTestCase
{
	private function vehicle(string $title): int
	{
		return self::factory()->post->create(
			array(
				'post_type'  => 'mhmrentiva_vehicle',
				'post_title' => $title,
			)
		);
	}

	/**
	 * @param array<string, string> $meta Extra meta (date/time keys).
	 */
	private function booking(int $vehicle_id, string $status, ?int $start_ts, array $meta = array()): int
	{
		$id = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($id, '_mhmrentiva_vehicle_id', $vehicle_id);
		update_post_meta($id, '_mhmrentiva_status', $status);
		if (null !== $start_ts) {
			update_post_meta($id, '_mhmrentiva_start_ts', $start_ts);
		}
		foreach ($meta as $key => $value) {
			update_post_meta($id, $key, $value);
		}
		return $id;
	}

	public function test_nearest_pickup_first_then_no_booking_group_by_title(): void
	{
		$now   = time();
		$far   = $this->vehicle('Alpha Far');
		$near  = $this->vehicle('Zulu Near');
		$mid   = $this->vehicle('Mike Mid');
		$idle2 = $this->vehicle('Bravo Idle');
		$idle1 = $this->vehicle('alpha idle');

		$this->booking($far, 'confirmed', $now + 30 * DAY_IN_SECONDS);
		$this->booking($near, 'pending', $now + 2 * DAY_IN_SECONDS);
		$this->booking($mid, 'confirmed', $now + 10 * DAY_IN_SECONDS);
		$this->booking($mid, 'confirmed', $now + 40 * DAY_IN_SECONDS);

		$this->assertSame(
			array( $near, $mid, $far, $idle1, $idle2 ),
			NearestDeparture::order(array( $far, $near, $mid, $idle2, $idle1 ), $now)
		);
	}

	public function test_cancelled_completed_and_past_bookings_are_ignored(): void
	{
		$now    = time();
		$cancel = $this->vehicle('Cancel Car');
		$done   = $this->vehicle('Done Car');
		$past   = $this->vehicle('Past Car');
		$open   = $this->vehicle('Open Car');

		$this->booking($cancel, 'cancelled', $now + DAY_IN_SECONDS);
		$this->booking($done, 'completed', $now + DAY_IN_SECONDS);
		$this->booking($past, 'confirmed', $now - DAY_IN_SECONDS);
		$this->booking($open, 'confirmed', $now + 20 * DAY_IN_SECONDS);

		$this->assertSame(
			array( $open, $cancel, $done, $past ),
			NearestDeparture::order(array( $cancel, $done, $past, $open ), $now)
		);
	}

	public function test_time_of_day_breaks_a_same_day_tie(): void
	{
		$later   = $this->vehicle('Aaa Later');
		$earlier = $this->vehicle('Zzz Earlier');
		$day     = gmdate('Y-m-d', time() + 20 * DAY_IN_SECONDS);

		// No stored instants: the local date and pickup time decide.
		$this->booking($later, 'confirmed', null, array( '_mhmrentiva_pickup_date' => $day, '_mhmrentiva_start_time' => '16:00' ));
		$this->booking($earlier, 'confirmed', null, array( '_mhmrentiva_pickup_date' => $day, '_mhmrentiva_start_time' => '08:00' ));

		$this->assertSame(array( $earlier, $later ), NearestDeparture::order(array( $later, $earlier ), time()));
	}

	public function test_the_reference_moment_drops_bookings_before_it(): void
	{
		$a   = $this->vehicle('Aaa');
		$b   = $this->vehicle('Bbb');
		$now = time();
		$this->booking($a, 'confirmed', $now + 5 * DAY_IN_SECONDS);
		$this->booking($b, 'confirmed', $now + 50 * DAY_IN_SECONDS);

		$this->assertSame(array( $a, $b ), NearestDeparture::order(array( $b, $a ), $now));
		// A reference after A's pickup leaves A without an upcoming departure.
		$this->assertSame(array( $b, $a ), NearestDeparture::order(array( $a, $b ), $now + 10 * DAY_IN_SECONDS));
	}

	public function test_reference_is_now_for_the_current_and_past_months_and_the_month_start_for_a_future_one(): void
	{
		$now = time();
		$cur = (int) wp_date('n', $now);
		$yr  = (int) wp_date('Y', $now);

		$this->assertSame($now, NearestDeparture::reference_for_month($cur, $yr, $now));
		$this->assertSame($now, NearestDeparture::reference_for_month(1 === $cur ? 12 : $cur - 1, 1 === $cur ? $yr - 1 : $yr, $now));

		$future = NearestDeparture::reference_for_month($cur, $yr + 1, $now);
		$this->assertGreaterThan($now, $future);
		$this->assertSame(sprintf('%04d-%02d-01 00:00', $yr + 1, $cur), wp_date('Y-m-d H:i', $future));
	}

	public function test_a_booking_saved_under_the_older_meta_keys_counts(): void
	{
		$tz      = new \DateTimeZone(wp_timezone_string());
		$soon    = new \DateTimeImmutable('+2 days', $tz);
		$later   = time() + 9 * DAY_IN_SECONDS;
		$legacy  = $this->vehicle('Zulu Legacy');
		$current = $this->vehicle('Alpha Current');

		// Only the older keys, no start instant, no status: read as pending.
		$old = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($old, '_mhmrentiva_booking_vehicle_id', $legacy);
		update_post_meta($old, '_mhmrentiva_booking_pickup_date', $soon->format('Y-m-d'));
		update_post_meta($old, '_mhmrentiva_pickup_time', '10:00');
		$this->booking($current, 'confirmed', $later);

		$this->assertSame(array( $legacy, $current ), NearestDeparture::order(array( $current, $legacy ), time()));
	}

	public function test_empty_input_is_empty(): void
	{
		$this->assertSame(array(), NearestDeparture::order(array(), time()));
	}

	public function test_a_use_that_is_not_a_booking_is_a_departure_too(): void
	{
		$now     = time();
		$booked  = $this->vehicle('Alpha Booked');
		$held    = $this->vehicle('Zulu Held');
		$both    = $this->vehicle('Mike Both');
		$running = $this->vehicle('Romeo Running');
		$first   = $this->vehicle('Victor Booked First');
		$this->booking($booked, 'confirmed', $now + 10 * DAY_IN_SECONDS);
		$this->booking($both, 'confirmed', $now + 20 * DAY_IN_SECONDS);
		$this->booking($first, 'confirmed', $now + 3 * DAY_IN_SECONDS);
		$use = static fn(int $start): array => array( 'start' => $start, 'end' => $start + 2 * HOUR_IN_SECONDS );
		add_filter(
			'mhmrentiva_vehicle_holds',
			static fn() => array(
				$held    => array( $use($now + DAY_IN_SECONDS) ),
				$both    => array( $use($now + 30 * DAY_IN_SECONDS), $use($now + 5 * DAY_IN_SECONDS) ),
				$first   => array( $use($now + 15 * DAY_IN_SECONDS) ),
				// Already left at the reference: like a running booking, no departure ahead.
				$running => array( $use($now - HOUR_IN_SECONDS) ),
			)
		);

		$this->assertSame(array( $held, $first, $both, $booked, $running ), NearestDeparture::order(array( $running, $booked, $both, $first, $held ), $now));
	}

	public function test_an_unreadable_answer_keeps_the_order_the_bookings_give(): void
	{
		$now  = time();
		$far  = $this->vehicle('Alpha Far');
		$near = $this->vehicle('Zulu Near');
		$this->booking($far, 'confirmed', $now + 30 * DAY_IN_SECONDS);
		$this->booking($near, 'confirmed', $now + 2 * DAY_IN_SECONDS);
		add_filter('mhmrentiva_vehicle_holds', '__return_null');

		$this->assertSame(array( $near, $far ), NearestDeparture::order(array( $far, $near ), $now));
	}
}
