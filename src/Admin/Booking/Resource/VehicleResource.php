<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Helpers\Util;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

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

	public function slot_key(): string
	{
		return $this->key();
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
	 * By its status and its payment deadline alone.
	 */
	public function state(int $booking_id): string
	{
		try {
			return WooCommerceBridge::booking_lost_its_dates($booking_id, true) ? self::LOST : self::HOLDS;
		} catch (\RuntimeException $e) {
			return self::UNKNOWN;
		}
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

	/**
	 * A rental's price. A transfer has none here: the add-on that sold it priced
	 * it once, and the cart does not ask again.
	 */
	public function quote(int $start, int $end, array $booking_data, string $payment_type): ?array
	{
		if ($this->transfer) {
			return null;
		}

		$addon_ids  = is_array($booking_data['selected_addons'] ?? null) ? array_values(array_map('intval', $booking_data['selected_addons'])) : array();
		$quantities = is_array($booking_data['addon_quantities'] ?? null) ? $booking_data['addon_quantities'] : array();
		$money      = BookingForm::payment_fields($this->vehicle_id, $start, $end, $addon_ids, $quantities, $payment_type);

		return is_wp_error($money) ? null : $money;
	}
}
