<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A booking that names a resource nobody answers for -- the add-on that sold
 * it is off, or the key is damaged -- or that names nothing at all. It refuses
 * every question: nothing is sold, revived or confirmed on it.
 *
 * @since 6.10.0
 */
final class UnavailableResource implements BookingResource {

	public function __construct(private string $key)
	{
	}

	public function key(): string
	{
		return $this->key;
	}

	public function slot_key(): string
	{
		return $this->key;
	}

	public function label(): string
	{
		return '';
	}

	public function units(): int
	{
		return 1;
	}

	/**
	 * No lock: the callback does not run.
	 *
	 * @return null
	 */
	public function lock(callable $decide, bool &$locked = false)
	{
		$locked = false;

		return null;
	}

	public function conflicts(int $start, int $end, int $units, array $exclude = array()): ?int
	{
		return null;
	}

	public function state(int $booking_id): string
	{
		return self::UNKNOWN;
	}

	/**
	 * @throws \RuntimeException Always.
	 */
	public function attach(int $booking_id): void
	{
		throw new \RuntimeException('mhmrentiva_booking_write_failed');
	}

	public function deposit_allowed(int $start): bool
	{
		return false;
	}

	/**
	 * @return null
	 */
	public function quote(int $start, int $end, array $booking_data, string $payment_type): ?array
	{
		return null;
	}
}
