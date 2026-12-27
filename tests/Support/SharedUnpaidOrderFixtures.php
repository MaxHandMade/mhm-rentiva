<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;

/**
 * One unpaid order holding several bookings, and transactions that really roll
 * back.
 *
 * Every test already runs inside the test case's own transaction, which a real
 * START TRANSACTION would commit. So the statements are turned into savepoints
 * of that outer transaction: a rollback undoes exactly what the code under test
 * wrote, and nothing leaks into the next test.
 */
trait SharedUnpaidOrderFixtures
{
	use WooCommerceFixtures;

	/** @var callable|null */
	private $nested_transactions = null;

	/** Somebody else's transaction is open on the connection. */
	private bool $somebody_elses = false;

	private function nest_transactions(): void
	{
		$this->somebody_elses      = false;
		$this->nested_transactions = function ($query) {
			switch (strtoupper(trim((string) $query))) {
				case 'RELEASE SAVEPOINT MHMRENTIVA_PROBE':
					// The test case's own transaction is not to be seen.
					return $this->somebody_elses ? $query : 'RELEASE SAVEPOINT rv_test_none';
				case 'START TRANSACTION':
					return 'SAVEPOINT rv_test_tx';
				case 'COMMIT':
					return 'RELEASE SAVEPOINT rv_test_tx';
				case 'ROLLBACK':
					return 'ROLLBACK TO SAVEPOINT rv_test_tx';
			}

			return $query;
		};
		// Last, so that a test's own filter still sees the real statement.
		add_filter('query', $this->nested_transactions, PHP_INT_MAX);

		// The way back is asked for even when nothing is open: a savepoint to land on.
		global $wpdb;
		$wpdb->query('START TRANSACTION');
	}

	private function unnest_transactions(): void
	{
		if (null !== $this->nested_transactions) {
			remove_filter('query', $this->nested_transactions, PHP_INT_MAX);
			$this->nested_transactions = null;
		}
	}

	/** @param array<string, mixed> $meta */
	private function unpaid_booking(string $total, array $meta = array()): int
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		$meta += array(
			'_mhmrentiva_status'         => 'pending',
			'_mhmrentiva_vehicle_id'     => $vehicle_id,
			'_mhmrentiva_pickup_date'    => gmdate('Y-m-d', strtotime('+10 days')),
			'_mhmrentiva_pickup_time'    => '10:00',
			'_mhmrentiva_dropoff_date'   => gmdate('Y-m-d', strtotime('+12 days')),
			'_mhmrentiva_dropoff_time'   => '10:00',
			'_mhmrentiva_start_ts'       => strtotime('+10 days'),
			'_mhmrentiva_end_ts'         => strtotime('+12 days'),
			'_mhmrentiva_payment_type'   => 'full',
			'_mhmrentiva_payment_status' => 'pending',
			'_mhmrentiva_total_price'    => $total,
		);
		foreach ($meta as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}

		return $booking_id;
	}

	/**
	 * An unpaid order with one line per [booking id, net, tax]; a booking id of
	 * 0 is a line of another product. As at checkout, the order's own booking id
	 * is that of the LAST booking.
	 *
	 * @param array<int, array{0: int, 1: string, 2?: string}> $lines
	 * @param array{fee?: string, fee_tax?: string, total?: string, status?: string, line_ids?: bool} $with
	 */
	private function unpaid_order(array $lines, array $with = array()): \WC_Order
	{
		$rental = $this->ensure_booking_product();
		$order  = wc_create_order(array( 'status' => 'pending' ));
		$last   = 0;

		foreach ($lines as $line) {
			$item = new \WC_Order_Item_Product();
			if ($line[0] > 0) {
				$item->set_product($rental);
			} else {
				$other = new \WC_Product_Simple();
				$other->set_name('Child seat to keep');
				$other->set_regular_price($line[1]);
				$other->save();
				$item->set_product($other);
			}
			$item->set_quantity(1);
			$item->set_subtotal($line[1]);
			$item->set_total($line[1]);
			if (isset($line[2])) {
				$item->set_taxes(array(
					'total'    => array( 1 => $line[2] ),
					'subtotal' => array( 1 => $line[2] ),
				));
			}
			if ($line[0] > 0) {
				$last = $line[0];
				if ($with['line_ids'] ?? true) {
					$item->add_meta_data('_mhmrentiva_booking_id', (string) $line[0], true);
				}
			}
			$order->add_item($item);
		}

		if (isset($with['fee'])) {
			$fee = new \WC_Order_Item_Fee();
			$fee->set_name('Discount');
			$fee->set_total($with['fee']);
			if (isset($with['fee_tax'])) {
				$fee->set_taxes(array( 'total' => array( 1 => $with['fee_tax'] ) ));
			}
			$order->add_item($fee);
		}

		$order->save();
		$order->update_taxes();
		$order->calculate_totals(false);
		if (isset($with['total'])) {
			$order->set_total($with['total']);
		}
		if ($last > 0) {
			$order->update_meta_data('_mhmrentiva_booking_id', (string) $last);
		}
		$order->save();
		$order->update_status($with['status'] ?? 'on-hold');

		foreach ($lines as $line) {
			if ($line[0] > 0) {
				update_post_meta($line[0], '_mhmrentiva_woocommerce_order_id', $order->get_id());
			}
		}

		return $this->stored_order($order->get_id());
	}

	/** The order as the database has it. */
	private function stored_order(int $order_id): \WC_Order
	{
		wp_cache_flush();
		PaymentState::forgetLoadedOrders(array( $order_id ));
		$order = wc_get_order($order_id);
		$this->assertInstanceOf(\WC_Order::class, $order);

		return $order;
	}

	private function total_minor(\WC_Order $order): int
	{
		return Money::toMinor($order->get_total());
	}

	private function share_minor(\WC_Order $order, int $booking_id): int
	{
		return PaymentState::shareOf($order, $booking_id)['paid'];
	}

	private function status_of(int $booking_id): string
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
	}
}
