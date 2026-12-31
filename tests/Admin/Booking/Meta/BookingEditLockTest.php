<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Meta;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Tests\Support\SecondConnection;
use WP_UnitTestCase;

/**
 * An admin edit counts the vehicle's bookings and writes the new vehicle,
 * dates and status under one lock: a checkout cannot sell the same dates in
 * between. What another request may do meanwhile is asked from a second
 * connection; the fixtures are committed and removed by hand.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\BookingMeta::guard_edit_availability
 */
final class BookingEditLockTest extends WP_UnitTestCase
{
	private SecondConnection $other;

	private int $vehicle;

	private int $second_vehicle;

	/** @var list<int> */
	private array $created = array();

	/** @var list<array{0: string, 1: string, 2: bool}> from, to, was a lock held? */
	private array $changes = array();

	private int $user;

	public function setUp(): void
	{
		parent::setUp();
		$this->other = new SecondConnection();
		$this->other->run('SET SESSION innodb_lock_wait_timeout = 1');
		$this->vehicle        = $this->vehicle('First');
		$this->second_vehicle = $this->vehicle('Second');
		$this->user           = self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($this->user);
		$this->forget();
		add_action('mhmrentiva_booking_status_changed', function (int $id, string $from, string $to): void {
			$this->changes[] = array( $from, $to, BookingMutex::isHeld($id) || Locker::inForeignTransaction() );
		}, 10, 3);
	}

	public function tearDown(): void
	{
		$this->other->close();
		remove_all_filters('query');
		remove_all_filters('update_post_metadata');
		remove_all_actions('updated_post_meta');
		$this->forget();
		foreach ($this->created as $id) {
			wp_delete_post($id, true);
		}
		delete_transient('mhmrentiva_booking_notice_' . $this->user);
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user($this->user);
		// See BookingEditAvailabilityTest: the framework's ROLLBACK would undo the deletes.
		$GLOBALS['wpdb']->query('COMMIT');
		parent::tearDown();
	}

	private function forget(): void
	{
		$_POST = array();
		BookingMeta::reset_edit_availability_verdicts();
		BookingEditPriceFloor::reset();
	}

	private function vehicle(string $title): int
	{
		$id              = (int) self::factory()->post->create(array(
			'post_type'  => 'mhmrentiva_vehicle',
			'post_title' => $title,
			'meta_input' => array( '_mhmrentiva_price_per_day' => '1000', '_mhmrentiva_vehicle_status' => 'active' ),
		));
		$this->created[] = $id;

		return $id;
	}

	/** @param array<string, mixed> $meta */
	private function booking(string $status, string $from, string $to, array $meta = array()): int
	{
		$range           = Util::parse_datetimes($from, '10:00', $to, '10:00');
		$id              = (int) self::factory()->post->create(array(
			'post_type'  => 'mhmrentiva_booking',
			'meta_input' => $meta + array(
				'_mhmrentiva_vehicle_id'   => $this->vehicle,
				'_mhmrentiva_status'       => $status,
				'_mhmrentiva_payment_type' => 'full',
				'_mhmrentiva_pickup_date'  => $from,
				'_mhmrentiva_dropoff_date' => $to,
				'_mhmrentiva_start_time'   => '10:00',
				'_mhmrentiva_end_time'     => '10:00',
				'_mhmrentiva_pickup_time'  => '10:00',
				'_mhmrentiva_dropoff_time' => '10:00',
				'_mhmrentiva_start_ts'     => $range['start_ts'],
				'_mhmrentiva_end_ts'       => $range['end_ts'],
			),
		));
		$this->created[] = $id;

		return $id;
	}

	/** @param array<string, string> $fields */
	private function save(int $id, array $fields): void
	{
		$GLOBALS['wpdb']->query('COMMIT');
		$_POST = $fields + array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $id),
			'mhmrentiva_edit_vehicle_id'    => (string) $this->vehicle,
			'mhmrentiva_edit_pickup_date'   => $this->stored($id, '_mhmrentiva_pickup_date'),
			'mhmrentiva_edit_pickup_time'   => '10:00',
			'mhmrentiva_edit_dropoff_date'  => $this->stored($id, '_mhmrentiva_dropoff_date'),
			'mhmrentiva_edit_dropoff_time'  => '10:00',
			'mhmrentiva_edit_status'        => $this->stored($id, '_mhmrentiva_status'),
			'mhmrentiva_edit_special_notes' => 'Edited',
		);
		BookingEditMetaBox::save_booking_details($id);
		BookingMeta::save_meta($id, get_post($id));
		wp_cache_delete($id, 'post_meta');
	}

	private function stored(int $id, string $key): string
	{
		wp_cache_delete($id, 'post_meta');

		return (string) get_post_meta($id, $key, true);
	}

	/** Could another request take this vehicle's lock right now? */
	private function vehicle_is_free_to_lock(int $vehicle_id): bool
	{
		try {
			$this->other->value('SELECT ID FROM ' . $GLOBALS['wpdb']->posts . ' WHERE ID = ' . $vehicle_id . ' FOR UPDATE');

			return true;
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('Lock wait timeout', $e->getMessage());

			return false;
		}
	}

	/** What the vehicle's lock said the first time each of these was written. */
	private function watch(int $id, int $vehicle_id, array &$seen): void
	{
		$look = function ($meta, $object, $key) use ($id, $vehicle_id, &$seen): void {
			if ( (int) $object === $id && in_array($key, array( '_mhmrentiva_vehicle_id', '_mhmrentiva_start_ts', '_mhmrentiva_status' ), true) && ! isset($seen[ $key ])) {
				$seen[ $key ] = $this->vehicle_is_free_to_lock($vehicle_id);
			}
		};
		add_action('updated_post_meta', $look, 10, 3);
	}

	public function test_new_dates_are_written_before_the_lock_is_let_go(): void
	{
		$id   = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$seen = array();
		$this->watch($id, $this->vehicle, $seen);

		$this->save($id, array( 'mhmrentiva_edit_pickup_date' => '2031-03-20', 'mhmrentiva_edit_dropoff_date' => '2031-03-22' ));

		$this->assertSame(array( '_mhmrentiva_start_ts' => false ), $seen);
		$this->assertTrue($this->vehicle_is_free_to_lock($this->vehicle), 'The lock is let go afterwards.');
		$this->assertSame('2031-03-20', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('Edited', $this->stored($id, '_mhmrentiva_special_notes'));
	}

	public function test_a_new_vehicle_is_written_before_its_lock_is_let_go(): void
	{
		$id   = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$seen = array();
		$this->watch($id, $this->second_vehicle, $seen);

		$this->save($id, array( 'mhmrentiva_edit_vehicle_id' => (string) $this->second_vehicle ));

		$this->assertFalse($seen['_mhmrentiva_vehicle_id']);
		$this->assertSame( (string) $this->second_vehicle, $this->stored($id, '_mhmrentiva_vehicle_id'));
		$this->assertSame('Booking - Second', get_post($id)->post_title, 'What follows a new vehicle still follows.');
	}

	/** @return array<string, array{0: string, 1: array<string, string>}> */
	public static function let_go(): array
	{
		return array(
			'cancelled' => array( 'cancelled', array() ),
			'lapsed'    => array( 'pending', array( '_mhmrentiva_payment_deadline' => '2020-01-01 00:00:00' ) ),
		);
	}

	/**
	 * @dataProvider let_go
	 * @param array<string, string> $meta
	 */
	public function test_a_booking_that_takes_its_dates_back_is_moved_under_the_lock(string $status, array $meta): void
	{
		$id   = $this->booking($status, '2031-03-10', '2031-03-12', $meta);
		$seen = array();
		$this->watch($id, $this->vehicle, $seen);

		$this->save($id, array( 'mhmrentiva_edit_status' => 'confirmed' ));

		$this->assertFalse($seen['_mhmrentiva_status']);
		$this->assertSame('confirmed', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame(array( array( $status, 'confirmed', false ) ), $this->changes, 'Told once, after the commit.');
	}

	public function test_a_booking_closed_by_someone_else_meanwhile_is_not_brought_back(): void
	{
		$id = $this->booking('pending', '2031-03-10', '2031-03-12', array( '_mhmrentiva_payment_deadline' => '2020-01-01 00:00:00' ));
		add_filter('query', function ($query) use ($id) {
			static $done = false;
			if (! $done && false !== strpos( (string) $query, 'GET_LOCK')) {
				$done = true;
				$this->other->run('UPDATE ' . $GLOBALS['wpdb']->postmeta . " SET meta_value = 'refunded' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_status'");
			}
			return $query;
		});

		$this->save($id, array( 'mhmrentiva_edit_status' => 'confirmed', 'mhmrentiva_edit_pickup_date' => '2031-03-11' ));

		$this->assertSame('refunded', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame(array(), $this->changes);
		$this->assertFalse(BookingMeta::edit_availability_allowed($id));
	}

	public function test_a_booking_given_another_vehicle_meanwhile_is_not_moved(): void
	{
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		add_filter('query', function ($query) use ($id) {
			static $done = false;
			if (! $done && false !== strpos( (string) $query, 'GET_LOCK')) {
				$done = true;
				$this->other->run('UPDATE ' . $GLOBALS['wpdb']->postmeta . " SET meta_value = '" . $this->second_vehicle . "' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_vehicle_id'");
			}
			return $query;
		});

		$this->save($id, array( 'mhmrentiva_edit_pickup_date' => '2031-03-09' ));

		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'), 'The other vehicle was not asked about.');
		$this->assertSame('availability_unverified', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	public function test_the_dates_of_a_rental_that_is_over_are_not_asked_about(): void
	{
		$this->booking('completed', '2020-03-10', '2020-03-12');
		$this->booking('confirmed', '2020-03-14', '2020-03-16');
		$id = $this->booking('confirmed', '2020-03-10', '2020-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => 'completed', 'mhmrentiva_edit_dropoff_date' => '2020-03-15' ));

		$this->assertSame('completed', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('2020-03-15', $this->stored($id, '_mhmrentiva_dropoff_date'));
	}

	public function test_an_edit_that_cannot_be_written_changes_nothing(): void
	{
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		add_filter('update_post_metadata', static fn ($check, $object, $key) => '_mhmrentiva_end_ts' === $key ? false : $check, 10, 3);

		$this->save($id, array( 'mhmrentiva_edit_pickup_date' => '2031-03-20', 'mhmrentiva_edit_dropoff_date' => '2031-03-22' ));

		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'), 'Written together or not at all.');
		$this->assertSame('', $this->stored($id, '_mhmrentiva_special_notes'));
		$this->assertSame('availability_unverified', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	public function test_a_booking_being_changed_elsewhere_is_not_edited(): void
	{
		add_filter('mhmrentiva_booking_lock_wait', static fn (): int => 1);
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$this->assertTrue($this->other->lock(BookingMutex::name($id)));

		$this->save($id, array( 'mhmrentiva_edit_pickup_date' => '2031-03-09' ));

		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('availability_unverified', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	/** Each request's own writes are committed at once, as on a site. */
	private function on_first_write_after_the_lock(int $id, callable $do): void
	{
		add_filter('update_post_metadata', function ($check, $object, $key) use ($id, $do) {
			static $done = false;
			if (! $done && (int) $object === $id && '_mhmrentiva_special_notes' === $key) {
				$done = true;
				$do();
			}
			return $check;
		}, 10, 3);
	}

	public function test_what_was_written_under_the_lock_is_not_written_again_after_it(): void
	{
		global $wpdb;
		$id    = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$later = array(
			'_mhmrentiva_pickup_date'  => '2031-04-01',
			'_mhmrentiva_dropoff_date' => '2031-04-03',
			'_mhmrentiva_start_ts'     => '1932804000',
			'_mhmrentiva_end_ts'       => '1932976800',
			'_mhmrentiva_vehicle_id'   => (string) $this->vehicle,
		);
		$this->on_first_write_after_the_lock($id, function () use ($id, $later, $wpdb): void {
			foreach ($later as $key => $value) {
				$this->other->run('UPDATE ' . $wpdb->postmeta . " SET meta_value = '" . $value . "' WHERE post_id = " . $id . " AND meta_key = '" . $key . "'");
			}
		});

		$wpdb->query('SET autocommit = 1');
		try {
			$this->save($id, array( 'mhmrentiva_edit_vehicle_id' => (string) $this->second_vehicle, 'mhmrentiva_edit_pickup_date' => '2031-03-20', 'mhmrentiva_edit_dropoff_date' => '2031-03-22' ));
		} finally {
			$wpdb->query('SET autocommit = 0');
		}

		foreach ($later as $key => $value) {
			$this->assertSame($value, $this->stored($id, $key), $key . ' is what the later edit made it.');
		}
		$this->assertSame('Edited', $this->stored($id, '_mhmrentiva_special_notes'));
	}

	/** Only a note was edited: the dates the form carried are the ones it was opened with. */
	public function test_an_edit_that_moves_nothing_does_not_write_the_old_dates_back(): void
	{
		global $wpdb;
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$this->on_first_write_after_the_lock($id, function () use ($id, $wpdb): void {
			$this->other->run('UPDATE ' . $wpdb->postmeta . " SET meta_value = '2031-04-01' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_pickup_date'");
			$this->other->run('UPDATE ' . $wpdb->postmeta . " SET meta_value = '1932804000' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_start_ts'");
		});

		$wpdb->query('SET autocommit = 1');
		try {
			$this->save($id, array());
		} finally {
			$wpdb->query('SET autocommit = 0');
		}

		$this->assertSame('2031-04-01', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('1932804000', $this->stored($id, '_mhmrentiva_start_ts'));
		$this->assertSame('Edited', $this->stored($id, '_mhmrentiva_special_notes'));
	}

	public function test_new_dates_leave_the_vehicle_fields_alone(): void
	{
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12', array( '_mhmrentiva_booking_vehicle_id' => '7' ));

		$this->save($id, array( 'mhmrentiva_edit_pickup_date' => '2031-03-09' ));

		$this->assertSame('2031-03-09', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('7', $this->stored($id, '_mhmrentiva_booking_vehicle_id'));
	}

	public function test_a_booking_that_is_completed_early_is_not_moved_onto_sold_dates(): void
	{
		$this->booking('confirmed', '2031-03-20', '2031-03-22');
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => 'completed', 'mhmrentiva_edit_pickup_date' => '2031-03-20', 'mhmrentiva_edit_dropoff_date' => '2031-03-22' ));

		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame('confirmed', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('availability_conflict', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	public function test_a_booking_is_completed_early_where_it_is(): void
	{
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$this->booking('confirmed', '2031-03-11', '2031-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => 'completed' ));

		$this->assertSame('completed', $this->stored($id, '_mhmrentiva_status'));
	}

	/** Its places were free to sell from the moment its time to pay ran out. */
	public function test_a_lapsed_booking_is_not_completed_early_on_sold_dates(): void
	{
		$this->booking('confirmed', '2031-03-10', '2031-03-12');
		$id = $this->booking('pending', '2031-03-10', '2031-03-12', array( '_mhmrentiva_payment_deadline' => '2020-01-01 00:00:00' ));

		$this->save($id, array( 'mhmrentiva_edit_status' => 'completed' ));

		$this->assertSame('pending', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('availability_conflict', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	/** @return array<string, array{0: string}> */
	public static function kept(): array
	{
		return array( 'approved' => array( 'confirmed' ), 'completed early' => array( 'completed' ) );
	}

	/**
	 * Its time to pay runs out while the edit waits for the lock, and somebody
	 * else has bought the dates.
	 *
	 * @dataProvider kept
	 */
	public function test_a_booking_that_lapses_before_the_lock_is_asked_about(string $to): void
	{
		$id = $this->booking('pending', '2031-03-10', '2031-03-12', array( '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS) ));
		$this->booking('confirmed', '2031-03-10', '2031-03-12');
		add_filter('query', function ($query) use ($id) {
			static $done = false;
			if (! $done && false !== strpos( (string) $query, 'GET_LOCK')) {
				$done = true;
				$this->other->run('UPDATE ' . $GLOBALS['wpdb']->postmeta . " SET meta_value = '2020-01-01 00:00:00' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_payment_deadline'");
			}
			return $query;
		});

		$this->save($id, array( 'mhmrentiva_edit_status' => $to ));

		$this->assertSame('pending', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('availability_conflict', get_transient('mhmrentiva_booking_notice_' . $this->user));
	}

	/**
	 * Another editor moves it while this edit, which only changes its status,
	 * waits for the lock; its old dates have been sold.
	 *
	 * @dataProvider kept
	 */
	public function test_a_booking_moved_before_the_lock_is_not_put_back_on_its_old_dates(string $to): void
	{
		$id    = $this->booking('pending', '2031-03-10', '2031-03-12', array( '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS) ));
		$range = Util::parse_datetimes('2031-03-20', '10:00', '2031-03-22', '10:00');
		$moved = array(
			'_mhmrentiva_pickup_date'  => '2031-03-20',
			'_mhmrentiva_dropoff_date' => '2031-03-22',
			'_mhmrentiva_start_ts'     => (string) $range['start_ts'],
			'_mhmrentiva_end_ts'       => (string) $range['end_ts'],
		);
		$this->booking('confirmed', '2031-03-10', '2031-03-12');
		add_filter('query', function ($query) use ($id, $moved) {
			static $done = false;
			if (! $done && false !== strpos( (string) $query, 'GET_LOCK')) {
				$done = true;
				foreach ($moved as $key => $value) {
					$this->other->run('UPDATE ' . $GLOBALS['wpdb']->postmeta . " SET meta_value = '" . $value . "' WHERE post_id = " . $id . " AND meta_key = '" . $key . "'");
				}
			}
			return $query;
		});

		$this->save($id, array( 'mhmrentiva_edit_status' => $to ));

		foreach ($moved as $key => $value) {
			$this->assertSame($value, $this->stored($id, $key), $key . ' is what the other editor made it.');
		}
		$this->assertSame('pending', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame('availability_unverified', get_transient('mhmrentiva_booking_notice_' . $this->user));
		$this->assertSame(array(), $this->changes);
	}

	/** @dataProvider kept */
	public function test_a_booking_that_still_holds_its_dates_is_kept_beside_another(string $to): void
	{
		$id = $this->booking('pending', '2031-03-10', '2031-03-12', array( '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS) ));
		$this->booking('confirmed', '2031-03-10', '2031-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => $to ));

		$this->assertSame($to, $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame(array( array( 'pending', $to, false ) ), $this->changes);
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> from, to, another booking on them?, status it ends with */
	public static function going_on(): array
	{
		return array(
			'over, sold'           => array( '2020-03-10', '2020-03-12', true, 'completed' ),
			'over, nobody else'    => array( '2020-03-10', '2020-03-12', false, 'in_progress' ),
			'not over yet, beside' => array( '2020-03-10', '2031-03-12', true, 'in_progress' ),
		);
	}

	/**
	 * A completed booking that is over has let its vehicle go.
	 *
	 * @dataProvider going_on
	 */
	public function test_a_completed_booking_that_goes_on_is_asked_about_when_it_was_over(string $from, string $to, bool $sold, string $ends): void
	{
		$id = $this->booking('completed', $from, $to);
		if ($sold) {
			$this->booking('confirmed', $from, $to);
		}

		$this->save($id, array( 'mhmrentiva_edit_status' => 'in_progress' ));

		$this->assertSame($ends, $this->stored($id, '_mhmrentiva_status'));
	}

	public function test_the_note_of_a_completed_booking_is_saved_whatever_else_is_on_its_dates(): void
	{
		$this->booking('confirmed', '2031-03-10', '2031-03-12');
		$id = $this->booking('completed', '2031-03-10', '2031-03-12');

		$this->save($id, array());

		$this->assertSame('Edited', $this->stored($id, '_mhmrentiva_special_notes'));
	}

	/** Two savers run per Update; the second must not undo what happened in between. */
	public function test_a_booking_cancelled_between_the_two_savers_stays_cancelled(): void
	{
		global $wpdb;
		$id = $this->booking('cancelled', '2031-03-10', '2031-03-12');
		add_action('mhmrentiva_booking_status_changed', function () use ($id, $wpdb): void {
			$this->other->run('UPDATE ' . $wpdb->postmeta . " SET meta_value = 'cancelled' WHERE post_id = " . $id . " AND meta_key = '_mhmrentiva_status'");
			wp_cache_delete($id, 'post_meta');
		}, 20);

		$wpdb->query('SET autocommit = 1');
		try {
			$this->save($id, array( 'mhmrentiva_edit_status' => 'confirmed' ));
		} finally {
			$wpdb->query('SET autocommit = 0');
		}

		$this->assertSame('cancelled', $this->stored($id, '_mhmrentiva_status'));
		$this->assertSame(array( array( 'cancelled', 'confirmed', false ) ), $this->changes);
	}

	/** The second saver knows the status field by an older name too. */
	public function test_the_older_status_field_is_checked_as_well(): void
	{
		$this->booking('confirmed', '2031-03-10', '2031-03-12');
		$id = $this->booking('cancelled', '2031-03-10', '2031-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => '', 'mhmrentiva_booking_status' => 'confirmed' ));

		$this->assertSame('cancelled', $this->stored($id, '_mhmrentiva_status'));
	}

	public function test_the_older_status_field_works_as_before(): void
	{
		$id = $this->booking('cancelled', '2031-03-10', '2031-03-12');

		$this->save($id, array( 'mhmrentiva_edit_status' => '', 'mhmrentiva_booking_status' => 'confirmed' ));

		$this->assertSame('confirmed', $this->stored($id, '_mhmrentiva_status'));
	}

	/** Two rows of one field: the count sees both, a single read only the first. */
	public function test_an_edit_that_moves_nothing_still_mends_a_doubled_field(): void
	{
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		add_post_meta($id, '_mhmrentiva_end_ts', '1');

		$this->save($id, array());

		$this->assertCount(1, array_unique(get_post_meta($id, '_mhmrentiva_end_ts')));
	}

	/** The second saver writes no vehicle: alone, it asks about the one the booking keeps. */
	public function test_the_second_saver_asks_about_the_vehicle_that_stays(): void
	{
		$this->booking('confirmed', '2031-03-20', '2031-03-22');
		$id = $this->booking('confirmed', '2031-03-10', '2031-03-12');
		$GLOBALS['wpdb']->query('COMMIT');
		$_POST = array(
			'mhmrentiva_booking_meta_main_nonce' => wp_create_nonce('mhmrentiva_booking_meta_action'),
			'mhmrentiva_edit_vehicle_id'         => (string) $this->second_vehicle,
			'mhmrentiva_edit_pickup_date'        => '2031-03-20',
			'mhmrentiva_edit_pickup_time'        => '10:00',
			'mhmrentiva_edit_dropoff_date'       => '2031-03-22',
			'mhmrentiva_edit_dropoff_time'       => '10:00',
			'mhmrentiva_edit_status'             => 'confirmed',
		);

		BookingEditMetaBox::save_booking_details($id);
		BookingMeta::save_meta($id, get_post($id));

		$this->assertSame('2031-03-10', $this->stored($id, '_mhmrentiva_pickup_date'));
		$this->assertSame( (string) $this->vehicle, $this->stored($id, '_mhmrentiva_vehicle_id'));
	}
}
