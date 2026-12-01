<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Vehicle\ListTable;

use MHMRentiva\Admin\Vehicle\ListTable\VehicleColumns;
use WP_Query;
use WP_UnitTestCase;

/**
 * Vehicles screen, calendar face: the main query is ordered by nearest
 * departure across the whole set, before the page is cut.
 *
 * @covers \MHMRentiva\Admin\Vehicle\ListTable\VehicleColumns
 */
final class VehicleCalendarOrderTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		VehicleColumns::register();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	public function tearDown(): void
	{
		global $pagenow, $post_type;
		$pagenow   = 'index.php';
		$post_type = null;
		set_current_screen('front');
		parent::tearDown();
	}

	private function vehicle(string $title, string $status = 'publish'): int
	{
		return self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_title'  => $title,
				'post_status' => $status,
			)
		);
	}

	private function booking(int $vehicle_id, string $status, int $start_ts): void
	{
		$id = self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		update_post_meta($id, '_mhmrentiva_vehicle_id', $vehicle_id);
		update_post_meta($id, '_mhmrentiva_status', $status);
		update_post_meta($id, '_mhmrentiva_start_ts', $start_ts);
	}

	/**
	 * Runs the screen's main query the way edit.php does, for page $paged.
	 *
	 * @param array<string, mixed> $extra Extra query vars (search, status).
	 * @return list<string> Titles on that page.
	 */
	private function page(string $view, int $paged, string $url_extra = '', array $extra = array()): array
	{
		$this->go_to(admin_url('edit.php?post_type=mhmrentiva_vehicle&mhmrentiva_view=' . $view . $url_extra));
		global $pagenow, $post_type;
		$pagenow   = 'edit.php';
		$post_type = 'mhmrentiva_vehicle';
		set_current_screen('edit-mhmrentiva_vehicle');

		$q                       = new WP_Query();
		$GLOBALS['wp_the_query'] = $q;
		$GLOBALS['wp_query']     = $q;
		// edit.php hands the main query its request vars; mirror that.
		parse_str($url_extra, $request_vars);
		$q->query(
			array_merge(
				$request_vars,
				array(
					'mhmrentiva_view' => $view,
					'post_type'      => 'mhmrentiva_vehicle',
					'post_status'    => 'all',
					'posts_per_page' => 2,
					'paged'          => $paged,
					'orderby'        => 'title',
					'order'          => 'ASC',
				),
				$extra
			)
		);

		return array_map(static fn( $p ): string => $p->post_title, $q->posts);
	}

	public function test_nearest_departure_leads_page_one_even_when_its_title_sorts_last(): void
	{
		$now = time();
		$this->vehicle('A Car');
		$this->vehicle('B Car');
		$c = $this->vehicle('C Car');
		$z = $this->vehicle('Z Car');
		$this->booking($z, 'confirmed', $now + DAY_IN_SECONDS);
		$this->booking($c, 'pending', $now + 5 * DAY_IN_SECONDS);

		// Default title order puts Z on page 2; the calendar puts it first.
		$this->assertSame(array( 'A Car', 'B Car' ), $this->page('list', 1));
		$this->assertSame(array( 'Z Car', 'C Car' ), $this->page('calendar', 1));
		$this->assertSame(array( 'A Car', 'B Car' ), $this->page('calendar', 2), 'The no-booking group follows, by title.');
	}

	public function test_cancelled_bookings_do_not_lead(): void
	{
		$this->vehicle('A Car');
		$z = $this->vehicle('Z Car');
		$this->booking($z, 'cancelled', time() + DAY_IN_SECONDS);

		$this->assertSame(array( 'A Car', 'Z Car' ), $this->page('calendar', 1));
	}

	public function test_a_future_month_measures_from_its_first_moment(): void
	{
		$year = (int) wp_date('Y') + 1;
		$a    = $this->vehicle('A Car');
		$z    = $this->vehicle('Z Car');
		$this->booking($a, 'confirmed', (int) strtotime($year . '-03-10 10:00:00 UTC'));
		$this->booking($z, 'confirmed', (int) strtotime($year . '-02-10 10:00:00 UTC'));

		$this->assertSame(array( 'Z Car', 'A Car' ), $this->page('calendar', 1, '&mhmrentiva_month=1&mhmrentiva_year=' . $year));
		// From the first of March the February departure is behind us.
		$this->assertSame(array( 'A Car', 'Z Car' ), $this->page('calendar', 1, '&mhmrentiva_month=3&mhmrentiva_year=' . $year));
	}

	public function test_the_screen_filters_still_decide_which_vehicles_are_in(): void
	{
		$this->vehicle('Alpha');
		$z = $this->vehicle('Zulu');
		$d = $this->vehicle('Draft Zulu', 'draft');
		$this->booking($z, 'confirmed', time() + DAY_IN_SECONDS);
		$this->booking($d, 'confirmed', time() + 2 * DAY_IN_SECONDS);

		$this->assertSame(
			array( 'Zulu' ),
			$this->page('calendar', 1, '', array( 's' => 'Zulu', 'post_status' => 'publish' ))
		);
	}

	public function test_other_faces_keep_their_ordering(): void
	{
		$this->vehicle('A Car');
		$z = $this->vehicle('Z Car');
		$this->booking($z, 'confirmed', time() + DAY_IN_SECONDS);

		$this->assertSame(array( 'A Car', 'Z Car' ), $this->page('cards', 1));
	}
}
