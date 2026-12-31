<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;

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

	/** Its places: when set, conflicts() counts the bookings that carry the key, as a scheduled run would. */
	public ?int $places = null;

	/** The run of the day the line is for; the whole key when it has none. */
	public string $slot = '';

	/** @var array<string, mixed>|null What the line costs now; null: no price. */
	public ?array $price = null;

	public ?\Throwable $price_fails = null;

	public ?\Throwable $count_fails = null;

	/** False: what it was for is called off. */
	public bool $runs = true;

	/** What state() answers instead of the booking's own. */
	public ?string $state = null;

	/** @var (callable(): void)|null Runs once the lock is held, before the decision. */
	public $on_lock = null;

	/** @var list<int> Bookings asked about under its lock. */
	public array $asked = array();

	public string $label = 'Airport 10:00';

	public ?\Throwable $label_fails = null;

	private bool $held = false;

	public function __construct(private string $key)
	{
	}

	public function key(): string
	{
		return $this->key;
	}

	public function slot_key(): string
	{
		return $this->key . $this->slot;
	}

	public function label(): string
	{
		if (null !== $this->label_fails) {
			throw $this->label_fails;
		}

		return $this->label;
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
				if (null !== $this->on_lock) {
					( $this->on_lock )();
				}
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
		if (null !== $this->count_fails) {
			throw $this->count_fails;
		}
		$this->counted[] = array( $start, $end, $units, $exclude, $this->held );

		return null === $this->places ? $this->conflicts : max(0, $units + $this->taken($start, $exclude) - $this->places);
	}

	/** @param int[] $exclude */
	private function taken(int $start, array $exclude): int
	{
		$ids = get_posts(array(
			'post_type'   => 'mhmrentiva_booking',
			'numberposts' => -1,
			'fields'      => 'ids',
			'exclude'     => $exclude,
			'meta_query'  => array(
				array( 'key' => BookingResources::META, 'value' => $this->key ),
				array( 'key' => '_mhmrentiva_start_ts', 'value' => $start ),
				array( 'key' => '_mhmrentiva_status', 'value' => 'pending' ),
			),
		));

		return array_sum(array_map(static fn($id): int => (int) get_post_meta($id, '_mhmrentiva_guests', true), $ids));
	}

	public function state(int $booking_id): string
	{
		if ($this->held) {
			$this->asked[] = $booking_id;
		}

		return $this->state ?? ( $this->runs ? BookingResources::state_of_booking($booking_id) : self::GONE );
	}

	public function quote(int $start, int $end, array $booking_data, string $payment_type): ?array
	{
		if (null !== $this->price_fails) {
			throw $this->price_fails;
		}

		return $this->price;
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
