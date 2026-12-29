<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * Transfers sent as requests, on a site whose add-on sells them: the add-on
 * names the locations and writes a transfer's own fields on the booking.
 */
trait TransferRequestFixtures
{
	use RequestFixtures;

	private bool $transfer_mode = false;

	protected function set_up_transfer_requests(): void
	{
		$this->set_up_requests();
		add_filter('mhmrentiva_transfer_pay_at_pickup', fn (): bool => $this->transfer_mode);
		add_filter(
			'mhmrentiva_location_by_id',
			static fn ($location, $id) => array( 7 => (object) array( 'name' => 'Taksim Square' ), 8 => (object) array( 'name' => 'Kadikoy Pier' ) )[ (int) $id ] ?? $location,
			10,
			2
		);
		add_action(
			'mhmrentiva_booking_created',
			static function ($booking_id, $data): void {
				foreach (array( 'transfer_origin_id', 'transfer_destination_id' ) as $key) {
					if (isset($data[ $key ])) {
						update_post_meta( (int) $booking_id, '_mhmrentiva_' . $key, (int) $data[ $key ]);
					}
				}
				if ('transfer' === ( $data['booking_type'] ?? '' )) {
					update_post_meta( (int) $booking_id, '_mhmrentiva_service_type', 'transfer');
				}
			},
			5,
			2
		);
	}

	protected function transfers_on(): void
	{
		$this->transfer_mode = true;
		WC()->payment_gateways()->init();
	}

	protected function transfers_off(): void
	{
		$this->transfer_mode = false;
		WC()->payment_gateways()->init();
	}

	/**
	 * An hour from Taksim to Kadikoy for two, as the add-on puts it in the cart.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	protected function transfer_data(int $vehicle_id, array $extra = array()): array
	{
		return $this->rental_data(
			$vehicle_id,
			$extra + array(
				'booking_type'            => 'transfer',
				'transfer_origin_id'      => 7,
				'transfer_destination_id' => 8,
				'pickup_date'             => '2031-05-12',
				'pickup_time'             => '12:00',
				'dropoff_date'            => '2031-05-12',
				'dropoff_time'            => '12:40',
				'guests'                  => 2,
				'rental_days'             => 1,
				'total_price'             => 50.0,
			)
		);
	}

	/**
	 * Send one request for these transfers; the mode is off afterwards.
	 *
	 * @param array<string, mixed> ...$lines transfer_data() or rental_data(); none is one transfer of the site's vehicle.
	 * @return list<int> The bookings.
	 */
	protected function transfer_request(array ...$lines): array
	{
		$this->transfers_on();
		$bookings = $this->request(...( array() === $lines ? array( $this->transfer_data($this->site_vehicle) ) : $lines ));
		$this->transfers_off();

		return $bookings;
	}
}
