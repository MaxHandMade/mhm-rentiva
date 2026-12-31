<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\NextFreeWindow;
use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Core\QueryHelper;
use MHMRentiva\Admin\Core\Utilities\OccupancyMapService;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\SiteClock;
use WP_UnitTestCase;

/**
 * A vehicle can be in use without a booking of its own: an add-on reports
 * that through `mhmrentiva_vehicle_holds`, and every reader that knows a
 * booking takes the vehicle must know the hold takes it too.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\BookingConflicts
 * @covers \MHMRentiva\Admin\Core\Utilities\OccupancyMapService::get_map
 */
final class VehicleHoldsTest extends WP_UnitTestCase
{
	use SiteClock;

	/** @var list<array{0: mixed, 1: int, 2: int, 3: bool}> */
	private array $asked = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->pin_site_timezone('Europe/Istanbul');
		add_filter(
			'option_' . SettingsCore::OPTION_NAME,
			static function ($settings): array {
				$settings = is_array($settings) ? $settings : array();
				$settings['mhmrentiva_booking_buffer_time'] = '60';

				return $settings;
			}
		);
		OccupancyMapService::invalidate();
	}

	public function tearDown(): void
	{
		OccupancyMapService::invalidate();
		parent::tearDown();
	}

	private function vehicle(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');
		update_post_meta($id, '_mhmrentiva_price_per_day', '1000');

		return $id;
	}

	/**
	 * @param array<string, string|int> $meta
	 */
	private function booking(string $status, array $meta = array(), string $post_status = 'publish'): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => $post_status ));
		foreach (array_merge(array( '_mhmrentiva_status' => $status ), $meta) as $key => $value) {
			update_post_meta($id, $key, $value);
		}

		return $id;
	}

	private static function local(string $date, string $time): int
	{
		return (int) SiteTime::instant($date, $time);
	}

	/**
	 * @param mixed $answer
	 */
	private function answer($answer): void
	{
		add_filter(
			'mhmrentiva_vehicle_holds',
			function ($holds, $vehicle_ids, $from, $to, $locked) use ($answer) {
				$this->asked[] = array( $vehicle_ids, $from, $to, $locked );

				return $answer;
			},
			10,
			5
		);
	}

	private function hold(int $vehicle_id, int $start, int $end, string $label = 'Airport line'): void
	{
		$this->answer(array( $vehicle_id => array( array( 'start' => $start, 'end' => $end, 'label' => $label ) ) ));
	}

	/**
	 * @return array<string, bool>
	 */
	private function readers(int $vehicle_id, string $pickup_date, string $time, string $return_date): array
	{
		global $wpdb;

		$start    = self::local($pickup_date, $time);
		$end      = self::local($return_date, $time);
		$fragment = QueryHelper::get_availability_subquery($pickup_date, $return_date, $time);

		$locked = Util::count_overlaps_locked($vehicle_id, $start, $end);
		$this->assertNotNull($locked, 'A failed count is no "free".');

		return array(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the fragment is built by QueryHelper.
			'search'          => (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $vehicle_id) . $fragment) !== $vehicle_id,
			'booked ids'      => in_array($vehicle_id, BookingConflicts::booked_vehicle_ids($start, $end, array( $vehicle_id )), true),
			'has_overlap'     => Util::has_overlap($vehicle_id, $start, $end),
			'locked count'    => $locked > 0,
			'operator, plain' => BookingConflicts::bookings_overlap($vehicle_id, $start, $end),
		);
	}

	public function test_every_reader_sees_the_hold_with_the_buffer_around_it(): void
	{
		$vehicle = $this->vehicle();
		$other   = $this->vehicle();
		$this->hold($vehicle, self::local('2027-05-10', '10:00'), self::local('2027-05-10', '12:00'));

		$yes = array_fill_keys(array( 'search', 'booked ids', 'has_overlap', 'locked count', 'operator, plain' ), true);
		$no  = array_map('__return_false', $yes);

		$this->assertSame($yes, $this->readers($vehicle, '2027-05-09', '10:30', '2027-05-11'), 'The hold lies inside the window.');
		$this->assertSame($yes, $this->readers($vehicle, '2027-05-10', '12:59', '2027-05-11'), 'end + 59 min is inside the buffer.');
		$this->assertSame($no, $this->readers($vehicle, '2027-05-10', '13:00', '2027-05-11'), 'end + 60 min is free.');
		$this->assertSame($yes, $this->readers($vehicle, '2027-05-09', '09:01', '2027-05-10'), 'Ending 59 min before the start collides.');
		$this->assertSame($no, $this->readers($vehicle, '2027-05-09', '09:00', '2027-05-10'), 'Ending 60 min before the start is free.');
		$this->assertSame($no, $this->readers($other, '2027-05-09', '10:30', '2027-05-11'), 'Another vehicle\'s hold is not this one\'s.');
	}

	public function test_the_filter_is_told_the_vehicles_the_widened_window_and_whether_it_runs_under_the_lock(): void
	{
		$vehicle = $this->vehicle();
		$start   = self::local('2027-05-10', '10:00');
		$end     = self::local('2027-05-12', '10:00');
		$this->answer(array());

		BookingConflicts::bookings_overlap($vehicle, $start, $end);
		BookingConflicts::count_booking_overlaps_locked($vehicle, $start, $end);
		BookingConflicts::booked_vehicle_ids($start, $end);

		$this->assertSame(
			array(
				array( array( $vehicle ), $start - 3600, $end + 3600, false ),
				array( array( $vehicle ), $start - 3600, $end + 3600, true ),
				array( null, $start - 3600, $end + 3600, false ),
			),
			$this->asked
		);
	}

	public function test_the_operators_check_asks_once_and_tells_taken_from_unknown(): void
	{
		$vehicle = $this->vehicle();
		$check   = static fn(): array => Util::check_availability_for_operator($vehicle, '2027-05-10', '10:00', '2027-05-12', '10:00');

		$this->answer(array());
		$this->assertSame('ok', $check()['code']);
		$this->assertCount(1, $this->asked, 'Two questions could get two answers.');

		$this->hold($vehicle, self::local('2027-05-10', '10:00'), self::local('2027-05-12', '10:00'));
		$this->assertSame('unavailable', $check()['code']);

		$this->answer(null);
		$this->assertSame('unknown', $check()['code']);

		$this->booking('confirmed', array( '_mhmrentiva_vehicle_id' => $vehicle, '_mhmrentiva_start_ts' => self::local('2027-05-10', '10:00'), '_mhmrentiva_end_ts' => self::local('2027-05-12', '10:00') ));
		$this->assertSame('unavailable', $check()['code'], 'A booking is reason enough.');
	}

	public function test_the_locked_count_adds_holds_to_bookings(): void
	{
		$vehicle = $this->vehicle();
		$start   = self::local('2027-05-10', '10:00');
		$end     = self::local('2027-05-12', '10:00');
		$this->booking('confirmed', array( '_mhmrentiva_vehicle_id' => $vehicle, '_mhmrentiva_start_ts' => $start, '_mhmrentiva_end_ts' => $end ));
		$this->hold($vehicle, $start, $end);

		$this->assertSame(2, BookingConflicts::count_booking_overlaps_locked($vehicle, $start, $end));
	}

	public function test_moving_a_hold_leaves_out_itself_and_nothing_else(): void
	{
		$vehicle = $this->vehicle();
		$start   = self::local('2027-05-10', '10:00');
		$end     = self::local('2027-05-10', '12:00');
		$row     = static fn(string $key): array => array( 'start' => $start, 'end' => $end, 'key' => $key );
		$this->answer(array( $vehicle => array( $row('trip:1'), $row('trip:2'), array( 'start' => $start, 'end' => $end ) ) ));

		$this->assertSame(3, BookingConflicts::count_booking_overlaps_locked($vehicle, $start, $end));
		$this->assertSame(2, BookingConflicts::count_booking_overlaps_locked($vehicle, $start, $end, 0, 'trip:1'));
	}

	public function test_a_lock_that_failed_gives_no_count(): void
	{
		global $wpdb;

		$vehicle = $this->vehicle();
		$kill    = static fn($sql) => str_contains( (string) $sql, 'FOR UPDATE') ? '' : $sql;
		add_filter('query', $kill);
		$count = BookingConflicts::count_booking_overlaps_locked($vehicle, self::local('2027-05-10', '10:00'), self::local('2027-05-12', '10:00'));
		remove_filter('query', $kill);

		$this->assertNull($count);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function unreadable_answers(): array
	{
		return array(
			'null'               => array( null ),
			'false'              => array( false ),
			'an error'           => array( new \WP_Error('db', 'down') ),
			'no list'            => array( static fn(int $v) => array( $v => 'busy' ) ),
			'row is no array'    => array( static fn(int $v) => array( $v => array( 'busy' ) ) ),
			'end missing'        => array( static fn(int $v) => array( $v => array( array( 'start' => 1 ) ) ) ),
			'instant is a date'  => array( static fn(int $v) => array( $v => array( array( 'start' => '2027-05-10', 'end' => '2027-05-12' ) ) ) ),
			'starts at zero'     => array( static fn(int $v) => array( $v => array( array( 'start' => 0, 'end' => PHP_INT_MAX ) ) ) ),
			'starts below zero'  => array( static fn(int $v) => array( $v => array( array( 'start' => -1, 'end' => PHP_INT_MAX ) ) ) ),
			'ends before start'  => array( static fn(int $v) => array( $v => array( array( 'start' => 200, 'end' => 100 ) ) ) ),
		);
	}

	/**
	 * A sale must not go through on an answer nobody could read; a list or a
	 * calendar shows what it knows, as it does when its own query fails.
	 *
	 * @dataProvider unreadable_answers
	 * @param mixed $answer
	 */
	public function test_an_unreadable_answer_refuses_the_sale_and_leaves_the_lists_alone($answer): void
	{
		$vehicle = $this->vehicle();
		$start   = self::local('2027-05-10', '10:00');
		$end     = self::local('2027-05-12', '10:00');
		$this->answer($answer instanceof \Closure ? $answer($vehicle) : $answer);

		$this->assertNull(BookingConflicts::count_booking_overlaps_locked($vehicle, $start, $end));
		$this->assertTrue(Util::has_overlap_locked($vehicle, $start, $end), 'Unknown is a refusal under the lock.');
		$this->assertFalse(BookingConflicts::is_booked($vehicle, $start, $end));
		$this->assertSame(array(), BookingConflicts::booked_vehicle_ids($start, $end, array( $vehicle )));
		$this->assertSame(array(), BookingConflicts::booking_intervals(array( $vehicle ), $start, $end));
		$this->assertSame(array(), BookingConflicts::calendar_days($vehicle, '2027-05-10', '2027-05-12'));
		$this->assertSame(array(), OccupancyMapService::get_map('2027-05-01', '2027-05-31')[ $vehicle ] ?? array());
	}

	public function test_holds_join_the_intervals_in_order_and_paint_the_calendars(): void
	{
		$vehicle = $this->vehicle();
		$late    = array( self::local('2027-05-14', '10:00'), self::local('2027-05-15', '10:00') );
		$early   = array( self::local('2027-05-10', '10:00'), self::local('2027-05-11', '12:00') );
		$this->booking('confirmed', array( '_mhmrentiva_vehicle_id' => $vehicle, '_mhmrentiva_start_ts' => $late[0], '_mhmrentiva_end_ts' => $late[1] ));
		$this->hold($vehicle, $early[0], $early[1]);

		$this->assertSame(
			array( $vehicle => array( $early, $late ) ),
			BookingConflicts::booking_intervals(array( $vehicle ), self::local('2027-05-01', '00:00'), self::local('2027-06-01', '00:00'))
		);
		$this->assertSame(
			array( '2027-05-10', '2027-05-11', '2027-05-14', '2027-05-15' ),
			BookingConflicts::calendar_days($vehicle, '2027-05-01', '2027-05-31')
		);
		$states = BookingConflicts::calendar_day_states($vehicle, '2027-05-01', '2027-05-31');
		$this->assertSame(array( 'state' => 'partial', 'until' => '09:00' ), $states['2027-05-10']);
		$this->assertSame(array( 'state' => 'partial', 'from' => '13:00' ), $states['2027-05-11']);
	}

	public function test_a_vehicle_the_caller_did_not_ask_about_stays_out(): void
	{
		$asked = $this->vehicle();
		$other = $this->vehicle();
		$start = self::local('2027-05-10', '10:00');
		$end   = self::local('2027-05-12', '10:00');
		$this->hold($other, $start, $end);

		$this->assertSame(array(), BookingConflicts::booked_vehicle_ids($start, $end, array( $asked )));
		$this->assertSame(array(), BookingConflicts::booking_intervals(array( $asked ), $start, $end));
		$this->assertSame(array( $other ), BookingConflicts::booked_vehicle_ids($start, $end), 'null asks about every vehicle.');
	}

	public function test_the_fleet_map_carries_the_hold_on_its_local_days_only(): void
	{
		$vehicle = $this->vehicle();
		// 23:00 -> 01:30 local crosses midnight; in UTC it stays on one day.
		$this->hold($vehicle, self::local('2027-05-10', '23:00'), self::local('2027-05-11', '01:30'));
		$entry = array( 'booking_id' => 0, 'status' => 'confirmed', 'label' => 'Airport line' );

		$this->assertSame(
			array( '2027-05-10' => array( $entry ), '2027-05-11' => array( $entry ) ),
			OccupancyMapService::get_map('2027-05-01', '2027-05-31')[ $vehicle ]
		);
		$this->assertSame(array( '2027-05-11' => array( $entry ) ), OccupancyMapService::get_map('2027-05-11', '2027-05-31')[ $vehicle ]);
	}

	public function test_the_buffer_picks_a_hold_and_paints_no_day(): void
	{
		$vehicle = $this->vehicle();
		$this->hold($vehicle, self::local('2027-05-11', '20:00'), self::local('2027-05-11', '23:30'));

		$this->assertArrayHasKey($vehicle, (array) BookingConflicts::vehicle_holds(array( $vehicle ), self::local('2027-05-12', '00:00'), self::local('2027-05-13', '00:00')), 'Premise: 23:30 plus an hour reaches the 12th.');
		$this->assertSame(array(), OccupancyMapService::get_map('2027-05-12', '2027-05-31')[ $vehicle ] ?? array());
	}

	public function test_a_map_drawn_without_a_readable_answer_is_not_kept(): void
	{
		$vehicle = $this->vehicle();
		$this->answer(null);
		OccupancyMapService::get_map('2027-05-01', '2027-05-31');

		remove_all_filters('mhmrentiva_vehicle_holds');
		OccupancyMapService::reset_memo();
		$this->hold($vehicle, self::local('2027-05-10', '10:00'), self::local('2027-05-10', '12:00'));

		$this->assertArrayHasKey($vehicle, OccupancyMapService::get_map('2027-05-01', '2027-05-31'));
	}

	public function test_upcoming_holds_start_now_and_keep_their_label(): void
	{
		$vehicle = $this->vehicle();
		$now     = time();
		$this->answer(
			array(
				$vehicle => array(
					array( 'start' => $now + 9000, 'end' => $now + 12000, 'label' => 'Later' ),
					array( 'start' => $now - 600, 'end' => $now + 600 ),
					array( 'start' => $now - 1200, 'end' => $now - 300, 'label' => 'Over' ),
				),
			)
		);

		$this->assertSame(
			array(
				array( 'start' => $now - 600, 'end' => $now + 600, 'label' => '', 'key' => '' ),
				array( 'start' => $now + 9000, 'end' => $now + 12000, 'label' => 'Later', 'key' => '' ),
			),
			BookingConflicts::upcoming_holds($vehicle)
		);
	}

	public function test_holding_ids_applies_the_booking_rule_without_a_vehicle_or_a_window(): void
	{
		$past   = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
		$future = gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS);
		$holds  = array(
			$this->booking('confirmed'),
			$this->booking('in_progress'),
			$this->booking('pending'),
			$this->booking('pending', array( '_mhmrentiva_payment_deadline' => $future )),
			$this->booking('pending_payment', array( '_mhmrentiva_payment_deadline' => $future )),
			$this->booking('confirmed', array( '_mhmrentiva_payment_deadline' => $past )),
			$this->booking('completed', array( '_mhmrentiva_end_ts' => time() + HOUR_IN_SECONDS )),
			$this->booking('confirmed', array( '_mhmrentiva_vehicle_id' => $this->vehicle() )),
		);
		$free   = array(
			$this->booking('cancelled'),
			$this->booking('refunded'),
			$this->booking('no_show'),
			$this->booking('pending', array( '_mhmrentiva_payment_deadline' => $past )),
			$this->booking('pending_payment', array( '_mhmrentiva_payment_deadline' => $past )),
			$this->booking('completed', array( '_mhmrentiva_end_ts' => time() - HOUR_IN_SECONDS )),
			$this->booking('confirmed', array(), 'trash'),
			$this->booking('confirmed', array(), 'draft'),
			(int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' )),
			$this->vehicle(),
			0,
		);
		// Two time metas give one booking two rows; it is still one booking.
		update_post_meta($holds[0], '_mhmrentiva_pickup_time', '10:00');
		update_post_meta($holds[0], '_mhmrentiva_start_time', '10:00');

		$this->assertSame($holds, BookingConflicts::holding_ids(array_merge($free, array_reverse($holds), $holds)));
		$this->assertSame(array(), BookingConflicts::holding_ids(array()));
		$this->assertSame(array(), BookingConflicts::holding_ids($free));
	}

	public function test_holding_ids_says_unknown_when_its_query_does_not_run(): void
	{
		global $wpdb;

		$id     = $this->booking('confirmed');
		$kill   = static fn($sql) => str_contains( (string) $sql, 'pm_status') ? '' : $sql;
		$show   = $wpdb->suppress_errors(true);
		add_filter('query', $kill);
		$answer = BookingConflicts::holding_ids(array( $id ));
		remove_filter('query', $kill);
		$wpdb->suppress_errors($show);

		$this->assertNull($answer);
	}

	public function test_the_next_free_window_steps_over_the_hold(): void
	{
		$vehicle = $this->vehicle();
		$start   = self::local(SiteTime::days_ahead(1), '10:00');
		$end     = self::local(SiteTime::days_ahead(2), '10:00');
		$this->hold($vehicle, $start, $end);

		$free = NextFreeWindow::earliest(array( $vehicle ), $start, $end)[ $vehicle ];

		$this->assertSame($end + HOUR_IN_SECONDS, $free, 'The first free start is the hold\'s end plus the buffer.');
	}
}
