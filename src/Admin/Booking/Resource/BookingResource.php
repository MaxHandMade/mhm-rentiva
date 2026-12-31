<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What a booking takes when it is made: a vehicle, or something an add-on
 * sells that is not a vehicle of its own, such as a place on a scheduled run.
 *
 * Every path that sells, revives or confirms a booking asks its resource "is
 * there room?" under the resource's own lock, so that no path can decide that
 * a booking without a vehicle needs no check. BookingResources finds the
 * resource; for a vehicle it is VehicleResource, which asks what was asked
 * before this interface existed.
 *
 * Not to be implemented by add-ons before BookingResources::CONTRACT is 1:
 * until then methods are still added.
 *
 * @since 6.10.0
 */
interface BookingResource {

	/** For state(): the booking holds its places. */
	public const HOLDS = 'holds';

	/** For state(): it let go of them, and may take them back if there is room. */
	public const LOST = 'lost';

	/** For state(): it can hold nothing any more. */
	public const GONE = 'gone';

	/** For state(): it could not be read. */
	public const UNKNOWN = 'unknown';

	/**
	 * What identifies the thing that is locked, "kind:id".
	 */
	public function key(): string;

	/**
	 * Which of its places a line takes: two lines of one cart share them when
	 * this is the same. The key for a vehicle; for a run, the run of the day
	 * too, so that the way there and the way back are counted apart. Compared,
	 * never stored.
	 */
	public function slot_key(): string;

	/**
	 * Its name, as the customer and the site's managers read it.
	 */
	public function label(): string;

	/**
	 * How many of its places this booking takes; 1 for a vehicle.
	 */
	public function units(): int;

	/**
	 * Run the callback in a transaction that holds the resource's lock, as
	 * Locker::withLock() does for a vehicle: null without running it when the
	 * lock could not be taken, a rollback on any Throwable, a COMMIT whatever
	 * the callback returns. Open the transaction through
	 * Locker::withLockTakenBy(); a second one would end the first.
	 *
	 * @param bool $locked Set to whether the lock was held for the callback and its writes were kept.
	 * @return mixed The callback's result; null when the lock failed.
	 */
	public function lock(callable $decide, bool &$locked = false);

	/**
	 * What stands in the way of this many places for [start, end): 0 when
	 * they fit, null when it could not be read. Asked under lock(). Only 0
	 * is free: null refuses, and so does a number below 0.
	 *
	 * Count the bookings by what they are now, their status and payment
	 * deadline, not by what attach() wrote: a booking that is cancelled lets
	 * go, and one that is revived holds again, without a word to the resource.
	 *
	 * Lite does not refuse a start that has passed: when it may no longer be
	 * sold, answer that nothing fits.
	 *
	 * @param int   $units   Places wanted, this booking's and any other of the same sale.
	 * @param int[] $exclude Bookings to leave out: the sale's own, on a retry.
	 */
	public function conflicts(int $start, int $end, int $units, array $exclude = array()): ?int;

	/**
	 * What a booking of this resource holds now: HOLDS, LOST, GONE or UNKNOWN.
	 * Asked under lock(), before money or an approval lets it hold again;
	 * anything but HOLDS or LOST refuses. Answers, never throws.
	 *
	 * BookingResources::state_of_booking() says what the booking itself says.
	 * Answer GONE instead when what it was made for is called off: a booking is
	 * not brought back to a run that does not leave, whoever paid for it.
	 */
	public function state(int $booking_id): string;

	/**
	 * Keep what the resource itself records of a booking just made. Runs under
	 * lock(), in the transaction that makes the booking, and may still be
	 * rolled back after this returns: write through $wpdb, to a table that
	 * takes part in transactions, and neither COMMIT nor tell anybody.
	 *
	 * @throws \RuntimeException 'mhmrentiva_booking_write_failed' when it was
	 *                           not kept: a return value would be committed.
	 */
	public function attach(int $booking_id): void;

	/**
	 * May a deposit still be taken for this start? Asked before payment, also
	 * of a booking made again in place of the customer's own unpaid one; a
	 * vehicle's booking keeps the terms of the one it replaces.
	 */
	public function deposit_allowed(int $start): bool;

	/**
	 * What a line still in the cart costs now: its money, in the fields
	 * BookingForm::payment_fields() gives, all of them and only them. Asked on
	 * every total of the cart, so a price that changed after the line went in
	 * is charged, and the customer is asked to look at it first. Not asked for
	 * a vehicle's transfer, which its add-on priced once.
	 *
	 * @param array<string, mixed> $booking_data The line.
	 * @param string               $payment_type `deposit` or `full`.
	 * @return array<string, mixed>|null Null when it has no price now: the line is refused until it has, as when a field is missing.
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When the price could not be read.
	 */
	public function quote(int $start, int $end, array $booking_data, string $payment_type): ?array;
}
