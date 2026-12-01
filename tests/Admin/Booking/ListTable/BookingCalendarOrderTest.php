<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\ListTable;

use MHMRentiva\Admin\Booking\ListTable\BookingColumns;
use MHMRentiva\Admin\Core\Utilities\OccupancyMapService;
use WP_UnitTestCase;

/**
 * Bookings screen, calendar face: rows follow the nearest departure, decided
 * over the whole set before the row cap trims it.
 *
 * @covers \MHMRentiva\Admin\Booking\ListTable\BookingColumns
 */
final class BookingCalendarOrderTest extends WP_UnitTestCase
{
	private string $month_start;

	public function setUp(): void
	{
		parent::setUp();
		BookingColumns::register();
		OccupancyMapService::reset_memo();
		// A future month, so the reference is its first moment and the
		// fixture days are always "upcoming".
		$this->month_start = gmdate('Y-m-01', (int) strtotime('first day of +3 month'));
	}

	public function tearDown(): void
	{
		global $pagenow, $post_type;
		$pagenow   = 'index.php';
		$post_type = null;
		OccupancyMapService::reset_memo();
		OccupancyMapService::invalidate();
		remove_all_filters('mhmrentiva_occupancy_matrix_row_cap');
		parent::tearDown();
	}

	private function vehicle(string $title): int
	{
		return self::factory()->post->create(
			array(
				'post_type'  => 'mhmrentiva_vehicle',
				'post_title' => $title,
			)
		);
	}

	private function booking(int $vehicle_id, string $status, string $day, string $time = '10:00'): void
	{
		$id = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($id, '_mhmrentiva_status', $status);
		update_post_meta($id, '_mhmrentiva_vehicle_id', $vehicle_id);
		update_post_meta($id, '_mhmrentiva_pickup_date', $day);
		update_post_meta($id, '_mhmrentiva_start_time', $time);
		update_post_meta($id, '_mhmrentiva_dropoff_date', $day);
		update_post_meta($id, '_mhmrentiva_customer_first_name', 'Ada');
		update_post_meta($id, '_mhmrentiva_customer_last_name', 'Lovelace');
		update_post_meta($id, '_mhmrentiva_customer_email', 'ada@example.test');
		update_post_meta($id, '_mhmrentiva_customer_phone', '+90 555 000 0000');
	}

	private function render(): string
	{
		$month = (int) substr($this->month_start, 5, 2);
		$year  = (int) substr($this->month_start, 0, 4);
		$this->go_to(admin_url('edit.php?mhmrentiva_view=calendar&mhmrentiva_month=' . $month . '&mhmrentiva_year=' . $year));
		global $pagenow, $post_type;
		$pagenow   = 'edit.php';
		$post_type = 'mhmrentiva_booking';

		ob_start();
		BookingColumns::render_calendar_view();
		return (string) ob_get_clean();
	}

	private function day(int $n): string
	{
		return substr($this->month_start, 0, 8) . sprintf('%02d', $n);
	}

	public function test_rows_follow_the_earliest_pickup_not_the_title(): void
	{
		$alpha = $this->vehicle('Alpha Row');
		$zulu  = $this->vehicle('Zulu Row');
		$mike  = $this->vehicle('Mike Row');
		$this->booking($alpha, 'confirmed', $this->day(20));
		$this->booking($zulu, 'pending', $this->day(3));
		$this->booking($mike, 'confirmed', $this->day(3), '16:00');

		$html = $this->render();
		$z    = strpos($html, 'Zulu Row');
		$m    = strpos($html, 'Mike Row');
		$a    = strpos($html, 'Alpha Row');

		$this->assertNotFalse($z);
		$this->assertNotFalse($m);
		$this->assertNotFalse($a);
		$this->assertLessThan($m, $z, 'Same day: the earlier time leads.');
		$this->assertLessThan($a, $m);
	}

	public function test_the_cap_keeps_the_nearest_departures_not_the_first_titles(): void
	{
		add_filter('mhmrentiva_occupancy_matrix_row_cap', static fn(): int => 2);
		$this->booking($this->vehicle('Aaa Late'), 'confirmed', $this->day(25));
		$this->booking($this->vehicle('Bbb Late'), 'confirmed', $this->day(26));
		$this->booking($this->vehicle('Zzz Soon'), 'confirmed', $this->day(2));
		$this->booking($this->vehicle('Yyy Soon'), 'confirmed', $this->day(4));

		$html = $this->render();

		$this->assertStringContainsString('Zzz Soon', $html);
		$this->assertStringContainsString('Yyy Soon', $html);
		$this->assertStringNotContainsString('Aaa Late', $html);
		$this->assertStringNotContainsString('Bbb Late', $html);
	}
}
