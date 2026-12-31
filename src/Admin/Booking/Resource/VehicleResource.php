<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A booking that takes a vehicle: every answer is the one the booking paths
 * asked for before BookingResource, word for word.
 *
 * @since 6.10.0
 */
final class VehicleResource implements BookingResource {

	/**
	 * @param int  $vehicle_id Vehicle post ID.
	 * @param bool $transfer   The booking is a transfer; its deposit rule differs.
	 */
	public function __construct(private int $vehicle_id, private bool $transfer = false)
	{
	}

	public function key(): string
	{
		return 'vehicle:' . $this->vehicle_id;
	}

	public function label(): string
	{
		return get_the_title($this->vehicle_id);
	}

	public function units(): int
	{
		return 1;
	}

	/**
	 * The vehicle's rows, locked by Locker::withLock().
	 *
	 * @return mixed
	 */
	public function lock(callable $decide, bool &$locked = false)
	{
		return Locker::withLock($this->vehicle_id, $decide, $locked);
	}

	/**
	 * A vehicle is taken or free: one overlap is one too many, however many
	 * places are asked for.
	 */
	public function conflicts(int $start, int $end, int $units, array $exclude = array()): ?int
	{
		// No window is no answer: a count over it would find nothing.
		return $end > $start ? Util::count_overlaps_locked($this->vehicle_id, $start, $end, $exclude) : null;
	}

	/**
	 * Nothing: the booking's own metas say which vehicle it takes.
	 */
	public function attach(int $booking_id): void
	{
	}

	public function deposit_allowed(int $start): bool
	{
		return RemainingFreeze::deposit_allowed($this->vehicle_id, $start, null, $this->transfer);
	}
}
