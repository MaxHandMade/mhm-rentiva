<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Tests\Support\SecondConnection;
use WP_UnitTestCase;

/**
 * One lock per booking, held by one database session at a time.
 *
 * Every refusal here is asked from a second connection: the session that holds
 * a named lock can take it again, so a one-connection test would pass with no
 * lock at all.
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\BookingMutex
 */
final class BookingMutexTest extends WP_UnitTestCase
{
	private SecondConnection $other;

	private int $booking_id = 987001;

	public function setUp(): void
	{
		parent::setUp();
		$this->other = new SecondConnection();
	}

	public function tearDown(): void
	{
		$this->other->close();
		parent::tearDown();
	}

	public function test_second_connection_cannot_take_a_held_lock(): void
	{
		$name = BookingMutex::name($this->booking_id);

		// Held here: the other session is refused.
		$seen = BookingMutex::run($this->booking_id, fn() => $this->other->lock($name), 0);
		$this->assertFalse($seen, 'the lock is held for the callback');

		// Held there: this session is refused, and the callback does not run.
		$this->assertTrue($this->other->lock($name), 'released after the callback');
		$ran = false;
		try {
			BookingMutex::run(
				$this->booking_id,
				static function () use (&$ran): void {
					$ran = true;
				},
				0
			);
			$this->fail('a lock held by another session was taken');
		} catch (BookingMutexBusy $e) {
			$this->assertFalse($ran);
		} finally {
			$this->other->unlock($name);
		}

		$this->assertFalse(BookingMutex::isHeld($this->booking_id));
	}

	public function test_same_session_reentry_releases_once_per_acquire(): void
	{
		$name  = BookingMutex::name($this->booking_id);
		$other = $this->other;

		$result = BookingMutex::run(
			$this->booking_id,
			function () use ($name, $other) {
				$inner = BookingMutex::run($this->booking_id, static fn() => 'inner', 0);

				// The inner release gave back only what the inner call took.
				return array( $inner, BookingMutex::isHeld($this->booking_id), $other->lock($name) );
			},
			0
		);

		$this->assertSame(array( 'inner', true, false ), $result, 'still held after the inner call returned');
		$this->assertFalse(BookingMutex::isHeld($this->booking_id));
		$this->assertTrue($other->lock($name), 'fully released after the outer call');
		$other->unlock($name);
	}

	public function test_a_callback_that_throws_still_releases(): void
	{
		$name = BookingMutex::name($this->booking_id);

		try {
			BookingMutex::run(
				$this->booking_id,
				static function (): void {
					throw new \LogicException('boom');
				},
				0
			);
			$this->fail('the callback\'s exception was swallowed');
		} catch (\LogicException $e) {
			$this->assertSame('boom', $e->getMessage());
		}

		$this->assertTrue($this->other->lock($name));
		$this->other->unlock($name);
	}

	/**
	 * Named locks are the server's, not the database's: another site there has
	 * a booking of the same number.
	 */
	public function test_another_sites_booking_is_another_lock(): void
	{
		global $wpdb;
		$name   = BookingMutex::name($this->booking_id);
		$prefix = $wpdb->base_prefix;

		$wpdb->base_prefix = 'other_';
		$elsewhere         = BookingMutex::name($this->booking_id);
		$longest           = BookingMutex::name(PHP_INT_MAX);
		$wpdb->base_prefix = $prefix;

		$this->assertNotSame($name, $elsewhere);
		$this->assertSame($name, BookingMutex::name($this->booking_id));
		$this->assertLessThanOrEqual(64, strlen($longest), 'MySQL refuses a longer name.');
	}

	public function test_another_bookings_lock_is_another_lock(): void
	{
		$this->assertTrue($this->other->lock(BookingMutex::name($this->booking_id + 1)));

		$this->assertSame('ran', BookingMutex::run($this->booking_id, static fn() => 'ran', 0));

		$this->other->unlock(BookingMutex::name($this->booking_id + 1));
	}
}
