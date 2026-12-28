<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Meta\BookingEditMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Booking\Meta\BookingEditPriceFloor;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickupGateway;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;

/**
 * Rental requests that were sent, on a site that has since turned the mode off:
 * what happens to them next must read the booking's own mark. Transactions roll
 * back for real (SharedUnpaidOrderFixtures).
 */
trait RequestFixtures
{
	use PickupCheckouts;
	use SharedUnpaidOrderFixtures;

	protected function set_up_requests(): void
	{
		$this->set_up_checkouts();
		$this->nest_transactions();
	}

	protected function tear_down_requests(): void
	{
		$_POST = array();
		$this->unnest_transactions();
		$this->tear_down_checkouts();
	}

	/**
	 * Send one request for these rentals; the mode is off afterwards.
	 *
	 * @param array<string, mixed> ...$rentals rental_data(); none is one rental of the site's vehicle.
	 * @return list<int> The bookings.
	 */
	protected function request(array ...$rentals): array
	{
		$this->mode_on();
		$order    = $this->rental_order(array() === $rentals ? array( $this->rental_data($this->site_vehicle) ) : $rentals);
		$bookings = $this->place($order);
		( new PayAtPickupGateway() )->process_payment($order->get_id());
		$this->mode_off();
		foreach ($bookings as $booking_id) {
			$this->assertTrue(PayAtPickup::is_marked($booking_id), 'Fixture: the booking is a request.');
		}

		return $bookings;
	}

	/** The same rental without a mark: a bank transfer on its way. */
	protected function transfer(array ...$rentals): array
	{
		$order    = $this->rental_order(array() === $rentals ? array( $this->rental_data($this->site_vehicle) ) : $rentals, 'bacs');
		$bookings = $this->place($order);
		wc_get_order($order->get_id())->update_status('on-hold');
		foreach ($bookings as $booking_id) {
			$this->assertFalse(PayAtPickup::is_marked($booking_id), 'Fixture: no request.');
		}

		return $bookings;
	}

	/** A marked booking entered by staff: no order, no deadline. */
	protected function hand_made(string $status = 'pending', string $total = '200'): int
	{
		$booking_id = $this->unpaid_booking(
			$total,
			array(
				'_mhmrentiva_status'         => $status,
				'_mhmrentiva_vehicle_id'     => $this->pickup_vehicle('Hand made'),
				'_mhmrentiva_created_via'    => 'admin_manual',
				'_mhmrentiva_payment_method' => 'offline',
				PayAtPickup::META            => PayAtPickup::VALUE,
			)
		);

		return $booking_id;
	}

	/**
	 * unpaid_order() for bookings that are already past "pending": the order
	 * going on hold may move them, which is not what these tests are about.
	 *
	 * @param array<int, array{0: int, 1: string, 2?: string}> $lines
	 * @param array<string, mixed>                              $with
	 */
	protected function pickup_order(array $lines, array $with = array()): \WC_Order
	{
		$statuses = array();
		foreach (array_filter(array_column($lines, 0)) as $id) {
			$statuses[ $id ] = $this->meta($id, '_mhmrentiva_status');
		}
		$order = $this->unpaid_order($lines, $with);
		foreach ($statuses as $id => $status) {
			$this->put($id, array( '_mhmrentiva_status' => $status ));
			delete_post_meta($id, '_mhmrentiva_payment_deadline');
		}

		return $order;
	}

	protected function order_of(int $booking_id): \WC_Order
	{
		return $this->stored_order( (int) $this->meta($booking_id, '_mhmrentiva_woocommerce_order_id'));
	}

	/** What the database holds. */
	protected function meta(int $booking_id, string $key): string
	{
		return BookingMetaReader::one($booking_id, $key);
	}

	/** @param array<string, mixed> $values */
	protected function put(int $booking_id, array $values): void
	{
		foreach ($values as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
	}

	protected function let_lapse(int ...$booking_ids): void
	{
		foreach ($booking_ids as $booking_id) {
			$this->put($booking_id, array( '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() - 60) ));
		}
	}

	/** Somebody else books the same vehicle for the same time. */
	protected function take_dates_of(int $booking_id): int
	{
		$other = $this->unpaid_booking('200');
		$this->put($other, array( '_mhmrentiva_status' => 'confirmed' ));
		foreach (array( 'vehicle_id', 'start_ts', 'end_ts', 'pickup_date', 'pickup_time', 'dropoff_date', 'dropoff_time' ) as $key) {
			update_post_meta($other, '_mhmrentiva_' . $key, get_post_meta($booking_id, '_mhmrentiva_' . $key, true));
		}

		return $other;
	}

	/**
	 * Every status change announced while $do runs.
	 *
	 * @return list<array{0: int, 1: string, 2: string}>
	 */
	protected function changes_during(callable $do): array
	{
		$seen     = array();
		$listener = static function ($booking_id, $from, $to) use (&$seen): void {
			$seen[] = array( (int) $booking_id, (string) $from, (string) $to );
		};
		add_action('mhmrentiva_booking_status_changed', $listener, 10, 3);
		try {
			$do();
		} finally {
			remove_action('mhmrentiva_booking_status_changed', $listener, 10);
		}

		return $seen;
	}

	/**
	 * Marked bookings on one unpaid order, each paid at pickup.
	 *
	 * @param string ...$charged What each line charged; every booking says 100 before its coupon.
	 * @return list<int>
	 */
	protected function paid(string ...$charged): array
	{
		$ids = array();
		foreach ($charged as $amount) {
			$ids[] = $this->hand_made('confirmed', '100');
		}
		$this->pickup_order(array_map(static fn (int $id, string $amount): array => array( $id, $amount ), $ids, $charged));
		foreach ($ids as $id) {
			$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		}

		return $ids;
	}

	protected function on_the_order(int $id, string $amount): \WC_Order_Refund
	{
		$order = $this->order_of($id);
		$lines = array();
		foreach ($order->get_items() as $item) {
			if ($id === (int) $item->get_meta('_mhmrentiva_booking_id')) {
				$lines[ $item->get_id() ] = array( 'qty' => 0, 'refund_total' => $amount, 'refund_tax' => array() );
			}
		}
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $amount, 'line_items' => $lines ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund, is_wp_error($refund) ? $refund->get_error_message() : '');

		return $refund;
	}

	/** @return array<int, string> Notes of its order holding this text. */
	protected function notes_about(int $id, string $text): array
	{
		return array_filter(
			wp_list_pluck(wc_get_order_notes(array( 'order_id' => $this->order_of($id)->get_id() )), 'content'),
			static fn (string $note): bool => str_contains($note, $text)
		);
	}

	protected function as_administrator(): void
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
	}

	/**
	 * One click on "Update": both save handlers, in hook order.
	 *
	 * @param array<string, string> $fields
	 */
	protected function admin_update(int $booking_id, array $fields): void
	{
		BookingMeta::reset_edit_availability_verdicts();
		BookingEditPriceFloor::reset();
		BookingEditNotice::reset();
		BookingEditNotice::take($booking_id);
		$_POST = $fields + array(
			'_wpnonce'                      => wp_create_nonce('update-post_' . $booking_id),
			'mhmrentiva_edit_vehicle_id'    => (string) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true),
			'mhmrentiva_edit_pickup_date'   => (string) get_post_meta($booking_id, '_mhmrentiva_pickup_date', true),
			'mhmrentiva_edit_pickup_time'   => '10:00',
			'mhmrentiva_edit_dropoff_date'  => (string) get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true),
			'mhmrentiva_edit_dropoff_time'  => '10:00',
			'mhmrentiva_edit_status'        => (string) get_post_meta($booking_id, '_mhmrentiva_status', true),
			'mhmrentiva_edit_special_notes' => '',
		);
		BookingEditMetaBox::save_booking_details($booking_id);
		BookingMeta::save_meta($booking_id, get_post($booking_id));
		$_POST = array();
	}
}
