<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Resource\BookingResource;

/**
 * What an add-on would answer for a key of its own. Records what it is asked.
 */
final class FakeBookingResource implements BookingResource
{
	/** @var list<array{0: int, 1: int, 2: int, 3: array<int, int>, 4: bool}> start, end, units, excluded, asked under its lock */
	public array $counted = array();

	/** @var list<int> */
	public array $attached = array();

	public ?int $conflicts = 0;

	public bool $lockable = true;

	public bool $deposit = true;

	public bool $attach_fails = false;

	public int $units = 3;

	private bool $held = false;

	public function __construct(private string $key)
	{
	}

	public function key(): string
	{
		return $this->key;
	}

	public function label(): string
	{
		return 'Airport 10:00';
	}

	public function units(): int
	{
		return $this->units;
	}

	public function lock(callable $decide, bool &$locked = false)
	{
		return Locker::withLockTakenBy(
			fn(): bool => $this->lockable,
			function () use ($decide) {
				$this->held = true;
				try {
					return $decide();
				} finally {
					$this->held = false;
				}
			},
			$locked
		);
	}

	public function conflicts(int $start, int $end, int $units, array $exclude = array()): ?int
	{
		$this->counted[] = array( $start, $end, $units, $exclude, $this->held );

		return $this->conflicts;
	}

	public function attach(int $booking_id): void
	{
		if ($this->attach_fails) {
			throw new \RuntimeException('mhmrentiva_booking_write_failed');
		}
		$this->attached[] = $booking_id;
	}

	public function deposit_allowed(int $start): bool
	{
		return $this->deposit;
	}
}
