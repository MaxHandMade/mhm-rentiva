<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\UnavailableResource;
use MHMRentiva\Admin\Booking\Resource\VehicleResource;
use MHMRentiva\Tests\Support\FakeBookingResource;
use WP_UnitTestCase;

/**
 * Which resource a booking takes, and that the vehicle's answers are the ones
 * the booking paths asked for before there was a resource.
 *
 * @covers \MHMRentiva\Admin\Booking\Resource\BookingResources
 * @covers \MHMRentiva\Admin\Booking\Resource\VehicleResource
 * @covers \MHMRentiva\Admin\Booking\Resource\UnavailableResource
 * @covers \MHMRentiva\Admin\Booking\Helpers\Locker::withLockTakenBy
 */
final class BookingResourcesTest extends WP_UnitTestCase
{
	private const START = 1930000000;
	private const END   = 1930172800;

	private int $vehicle_id;

	/** @var list<string> */
	private array $transactions = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));

		// A nested START TRANSACTION would commit the test's own transaction.
		add_filter('query', function ($query) {
			if (preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query, $m)) {
				$this->transactions[] = strtoupper($m[1]);
				return 'SELECT 1';
			}
			return $query;
		});
	}

	public function tearDown(): void
	{
		// Or the test's own ROLLBACK would be neutralised with the others.
		remove_all_filters('query');
		parent::tearDown();
	}

	/** @param array<string, mixed> $meta */
	private function booking(array $meta): int
	{
		return (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish', 'meta_input' => $meta ));
	}

	private function booked(): int
	{
		return $this->booking(array(
			'_mhmrentiva_vehicle_id'     => $this->vehicle_id,
			'_mhmrentiva_status'         => 'confirmed',
			'_mhmrentiva_payment_status' => 'paid',
			'_mhmrentiva_start_ts'       => self::START,
			'_mhmrentiva_end_ts'         => self::END,
		));
	}

	/** @param mixed $answer */
	private function answer($answer): void
	{
		add_filter('mhmrentiva_booking_resource', static fn() => $answer);
	}

	// ------------------------------------------------- which resource

	public function test_a_line_and_a_booking_without_a_key_take_their_vehicle(): void
	{
		$this->answer(new FakeBookingResource('run:7'));

		$line    = BookingResources::for_data(array( 'vehicle_id' => (string) $this->vehicle_id ));
		$booking = BookingResources::for_booking($this->booking(array( '_mhmrentiva_vehicle_id' => $this->vehicle_id )));

		foreach (array( $line, $booking ) as $resource) {
			$this->assertInstanceOf(VehicleResource::class, $resource);
			$this->assertSame('vehicle:' . $this->vehicle_id, $resource->key());
			$this->assertSame('Fiat Egea', $resource->label());
			$this->assertSame(1, $resource->units());
		}
	}

	public function test_nothing_named_is_unavailable(): void
	{
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_data(array()));
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_data(array( 'vehicle_id' => 0, 'resource' => '' )));
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_booking($this->booking(array())));
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_booking(0));
	}

	public function test_a_key_is_answered_with_what_was_asked(): void
	{
		$fake  = new FakeBookingResource('run:7');
		$asked = array();
		add_filter('mhmrentiva_booking_resource', static function ($resource, $key, $data, $booking_id) use ($fake, &$asked) {
			$asked[] = array( $resource, $key, $data, $booking_id );
			return $fake;
		}, 10, 4);
		$data       = array( 'resource' => 'run:7', 'guests' => 2 );
		$booking_id = $this->booking(array( BookingResources::META => 'run:7' ));

		$this->assertSame($fake, BookingResources::for_data($data));
		$this->assertSame($fake, BookingResources::for_booking($booking_id));
		$this->assertSame(array( array( null, 'run:7', $data, 0 ), array( null, 'run:7', array(), $booking_id ) ), $asked);
	}

	/** @return array<string, array{0: mixed}> */
	public static function wrong_answers(): array
	{
		return array(
			'nobody'            => array( null ),
			'true'              => array( true ),
			'another resource'  => array( new FakeBookingResource('run:8') ),
			'not a resource'    => array( new \stdClass() ),
		);
	}

	/**
	 * @dataProvider wrong_answers
	 * @param mixed $answer
	 */
	public function test_a_key_without_a_right_answer_refuses($answer): void
	{
		$this->answer($answer);

		foreach (array(
			BookingResources::for_data(array( 'resource' => 'run:7' )),
			BookingResources::for_booking($this->booking(array( BookingResources::META => 'run:7' ))),
		) as $resource) {
			$this->assertInstanceOf(UnavailableResource::class, $resource);
			$this->assertSame('run:7', $resource->key());
		}
	}

	public function test_a_key_beside_a_vehicle_refuses(): void
	{
		$this->answer(new FakeBookingResource('run:7'));

		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_booking($this->booking(array( BookingResources::META => 'run:7', '_mhmrentiva_vehicle_id' => $this->vehicle_id ))));
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_data(array( 'resource' => 'run:7', 'vehicle_id' => $this->vehicle_id )));
	}

	public function test_a_key_that_is_no_text_refuses(): void
	{
		$this->answer(new FakeBookingResource(''));

		foreach (array( array( 'run:7' ), 7, true, false ) as $key) {
			$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_data(array( 'resource' => $key )));
		}
		$this->assertInstanceOf(UnavailableResource::class, BookingResources::for_booking($this->booking(array( BookingResources::META => array( 'run:7' ) ))));
	}

	public function test_an_unavailable_resource_refuses_every_question(): void
	{
		$resource = new UnavailableResource('run:7');
		$ran      = false;
		$locked   = true;

		$this->assertNull($resource->lock(static function () use (&$ran) {
			$ran = true;
			return 1;
		}, $locked));
		$this->assertFalse($ran);
		$this->assertFalse($locked);
		$this->assertNull($resource->conflicts(self::START, self::END, 1));
		$this->assertFalse($resource->deposit_allowed(self::START));
		$this->assertSame('', $resource->label());

		$this->expectExceptionMessage('mhmrentiva_booking_write_failed');
		$resource->attach(1);
	}

	// ------------------------------------------------- the vehicle

	public function test_the_vehicles_count_is_the_locked_count(): void
	{
		$resource = new VehicleResource($this->vehicle_id);
		$this->assertSame(0, $resource->conflicts(self::START, self::END, 1));

		$mine = $this->booked();
		$this->assertSame(1, $resource->conflicts(self::START, self::END, 1));
		$this->assertSame(Util::count_overlaps_locked($this->vehicle_id, self::START, self::END), $resource->conflicts(self::START, self::END, 1));
		$this->assertSame(0, $resource->conflicts(self::START, self::END, 1, array( $mine )));
		$this->assertSame(0, $resource->conflicts(self::END + WEEK_IN_SECONDS, self::END + WEEK_IN_SECONDS + DAY_IN_SECONDS, 1), 'Another window.');
		$this->assertNull($resource->conflicts(0, 0, 1), 'No window is not free.');
	}

	public function test_several_bookings_are_left_out_of_the_count(): void
	{
		$ids  = array( $this->booked(), $this->booked(), $this->booked() );
		$count = fn($exclude): ?int => BookingConflicts::count_booking_overlaps_locked($this->vehicle_id, self::START, self::END, $exclude);

		$this->assertSame(3, $count(0));
		$this->assertSame(3, $count(array()));
		$this->assertSame(2, $count($ids[1]));
		$this->assertSame(1, $count(array( $ids[0], $ids[2] )));
		$this->assertSame(0, $count(array( 5 => $ids[0], 9 => $ids[1], 'x' => $ids[2] )), 'Whatever the array is keyed by.');
		$this->assertSame(1, Util::count_overlaps_locked($this->vehicle_id, self::START, self::END, array( $ids[0], $ids[2] )));
	}

	public function test_an_unreadable_vehicle_count_is_null(): void
	{
		add_filter('query', static fn($query) => str_contains((string) $query, 'SELECT COUNT(*)') ? '' : $query);

		$this->assertNull(( new VehicleResource($this->vehicle_id) )->conflicts(self::START, self::END, 1));
	}

	public function test_the_vehicle_is_locked_as_before(): void
	{
		$locked = false;

		$this->assertSame('kept', ( new VehicleResource($this->vehicle_id) )->lock(static fn(): string => 'kept', $locked));
		$this->assertTrue($locked);
		$this->assertSame(array( 'START TRANSACTION', 'COMMIT' ), $this->transactions);

		$this->assertNull(( new VehicleResource(987654321) )->lock(static fn(): string => 'kept', $locked), 'A vehicle that is not there is not locked.');
		$this->assertFalse($locked);
	}

	// ------------------------------------------------- the lock on other rows

	/** @return array<string, array{0: callable}> */
	public static function untaken(): array
	{
		return array(
			'false'   => array( static fn() => false ),
			'null'    => array( static fn() => null ),
			'a count' => array( static fn() => 1 ),
		);
	}

	/** @dataProvider untaken */
	public function test_rows_that_were_not_locked_decide_nothing(callable $take): void
	{
		$ran    = false;
		$locked = true;

		$this->assertNull(Locker::withLockTakenBy($take, static function () use (&$ran) {
			$ran = true;
		}, $locked));
		$this->assertFalse($ran);
		$this->assertFalse($locked);
		$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
		$this->assertFalse(Locker::inForeignTransaction());
	}

	public function test_a_throw_rolls_back_wherever_it_happens(): void
	{
		$boom   = static function (): bool {
			throw new \TypeError('boom');
		};
		$locked = true;

		foreach (array( array( $boom, static fn() => 1 ), array( static fn(): bool => true, $boom ) ) as list($take, $callback)) {
			$this->transactions = array();
			try {
				Locker::withLockTakenBy($take, $callback, $locked);
				$this->fail('The throw reaches the caller.');
			} catch (\TypeError $e) {
				$this->assertSame('boom', $e->getMessage());
			}
			$this->assertFalse($locked);
			$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
			$this->assertFalse(Locker::inForeignTransaction());
		}
	}

	public function test_a_commit_that_fails_kept_nothing(): void
	{
		remove_all_filters('query');
		add_filter('query', static function ($query) {
			if (0 === stripos((string) $query, 'COMMIT')) {
				return '';
			}
			return preg_match('/^\s*(START TRANSACTION|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		});
		$locked = true;

		$this->assertNull(Locker::withLockTakenBy(static fn(): bool => true, static fn(): int => 5, $locked));
		$this->assertFalse($locked);
	}

	public function test_a_second_lock_inside_one_is_refused(): void
	{
		$this->setExpectedIncorrectUsage('MHMRentiva\Admin\Booking\Helpers\Locker::may_open');
		$inner = 'not asked';

		Locker::withLockTakenBy(static fn(): bool => true, static function () use (&$inner): void {
			$inner = Locker::withLockTakenBy(static fn(): bool => true, static fn(): string => 'ran');
		});

		$this->assertNull($inner);
		$this->assertSame(array( 'START TRANSACTION', 'COMMIT' ), $this->transactions);
	}

	// ------------------------------------------------- dates read before the lock

	/** A booking that let go of its dates, moved by staff to dates another customer has. */
	private function moved(array $meta = array()): int
	{
		$this->booked();

		return $this->booking($meta + array(
			'_mhmrentiva_vehicle_id' => $this->vehicle_id,
			'_mhmrentiva_status'     => 'cancelled',
			'_mhmrentiva_start_ts'   => self::START,
			'_mhmrentiva_end_ts'     => self::END,
		));
	}

	/** @return array{0: int, 1: int} Free dates, as the request read them before it waited. */
	private function read_before(): array
	{
		return array( self::START - 30 * DAY_IN_SECONDS, self::END - 30 * DAY_IN_SECONDS );
	}

	public function test_a_booking_is_counted_on_the_dates_it_has_now(): void
	{
		$resource = new VehicleResource($this->vehicle_id);

		$this->assertSame(BookingResources::TAKEN, BookingResources::room_for($resource, $this->moved(), $this->read_before()));
	}

	public function test_a_booking_moved_to_another_vehicle_is_not_answered_for(): void
	{
		$other    = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
		$resource = new VehicleResource($this->vehicle_id);

		$this->assertSame(BookingResource::UNKNOWN, BookingResources::room_for($resource, $this->moved(array( '_mhmrentiva_vehicle_id' => $other )), $this->read_before()));
	}

	public function test_a_booking_without_instants_keeps_the_dates_it_was_read_with(): void
	{
		$booking_id = $this->booking(array( '_mhmrentiva_vehicle_id' => $this->vehicle_id, '_mhmrentiva_status' => 'cancelled' ));
		$this->booked();
		$resource = new VehicleResource($this->vehicle_id);

		$this->assertSame(BookingResources::FREE, BookingResources::room_for($resource, $booking_id, $this->read_before()));
		$this->assertSame(BookingResources::TAKEN, BookingResources::room_for($resource, $booking_id, array( self::START, self::END )));
	}
}
