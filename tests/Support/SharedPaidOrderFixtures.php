<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Core\Money;

/**
 * Bookings paid together in one WooCommerce order. Used with WooCommerceFixtures.
 */
trait SharedPaidOrderFixtures
{
	private function booking(string $total, int $customer = 0): int
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		foreach (array(
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_vehicle_id'       => $vehicle_id,
			'_mhmrentiva_pickup_date'      => gmdate('Y-m-d', strtotime('+10 days')),
			'_mhmrentiva_pickup_time'      => '10:00',
			'_mhmrentiva_dropoff_date'     => gmdate('Y-m-d', strtotime('+12 days')),
			'_mhmrentiva_payment_type'     => 'full',
			'_mhmrentiva_payment_status'   => 'paid',
			'_mhmrentiva_total_price'      => $total,
			'_mhmrentiva_customer_user_id' => $customer,
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}

		return $booking_id;
	}

	/**
	 * A paid order with one line per pair [booking id, total, tax]; a booking
	 * id of 0 is a line of another product. The bookings point at it. As at
	 * checkout, the order's own booking id is that of the LAST booking.
	 *
	 * @param array<int, array{0: int, 1: string, 2?: string}> $lines
	 */
	private function paid_order(array $lines, bool $line_ids = true, bool $order_id_meta = true): \WC_Order
	{
		$product = $this->ensure_booking_product();
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$items   = array();
		$total   = 0.0;

		foreach ($lines as $line) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($product);
			$item->set_quantity(1);
			$item->set_subtotal((float) $line[1]);
			$item->set_total((float) $line[1]);
			if (isset($line[2])) {
				$item->set_taxes(array(
					'total'    => array( 1 => $line[2] ),
					'subtotal' => array( 1 => $line[2] ),
				));
			}
			$order->add_item($item);
			$items[] = array( $item, $line[0] );
			$total  += (float) $line[1] + (float) ( $line[2] ?? 0 );
		}

		$order->set_total((string) $total);
		$order->save();
		$order->update_status('processing');

		$last = 0;
		foreach ($items as $pair) {
			if ($pair[1] <= 0) {
				continue;
			}
			$last = $pair[1];
			if ($line_ids) {
				$pair[0]->add_meta_data('_mhmrentiva_booking_id', $pair[1], true);
				$pair[0]->save();
			}
			update_post_meta($pair[1], '_mhmrentiva_woocommerce_order_id', $order->get_id());
		}
		if ($order_id_meta) {
			$order->update_meta_data('_mhmrentiva_booking_id', $last);
		}
		$order->save();

		return wc_get_order($order->get_id());
	}

	/** The order line of a booking (0: the other product's line). */
	private function line_of(\WC_Order $order, int $booking_id): \WC_Order_Item_Product
	{
		foreach ($order->get_items() as $item) {
			if ($item instanceof \WC_Order_Item_Product && (int) $item->get_meta('_mhmrentiva_booking_id', true) === $booking_id) {
				return $item;
			}
		}
		$this->fail('No line for booking ' . $booking_id);
	}

	/** A refund made line by line, as WooCommerce's order screen makes it. */
	private function refund_line(\WC_Order $order, int $booking_id): void
	{
		$item   = $this->line_of($order, $booking_id);
		$tax    = (float) $item->get_total_tax();
		$refund = wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => (string) ( (float) $item->get_total() + $tax ),
			'line_items' => array(
				$item->get_id() => array(
					'qty'          => 1,
					'refund_total' => $item->get_total(),
					'refund_tax'   => $tax > 0 ? array( 1 => (string) $tax ) : array(),
				),
			),
		));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
	}

	private function meta(int $booking_id, string $key): string
	{
		wp_cache_delete($booking_id, 'post_meta');
		return (string) get_post_meta($booking_id, $key, true);
	}

	private function refunded(\WC_Order $order): int
	{
		return Money::toMinor(wc_get_order($order->get_id())->get_total_refunded());
	}

	/** The share cannot be told: the refund stays with a human. */
	private function share_not_certain(): void
	{
		add_filter('mhmrentiva_own_share_refund_refusal', static fn(): string => 'test');
	}
}
