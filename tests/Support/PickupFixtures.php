<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * A site that takes rental requests without payment (pay at pickup), its
 * vehicles and the lines a customer puts in the cart.
 *
 * The settings row is held in memory (pre_option), past the sanitizer: with the
 * code switch off it refuses the value, and these tests must be able to ask what
 * a row written by hand does.
 */
trait PickupFixtures
{
	/** @var array<string, mixed> */
	protected array $pickup_settings = array();

	/** The customer of this test: requests outlive a test (the booking lock commits) and are counted by contact. */
	protected string $customer_email = 'jane@example.com';

	protected function use_pickup_settings(): void
	{
		$this->pickup_settings = array();
		$this->customer_email  = 'jane-' . strtolower(wp_generate_password(10, false)) . '@example.com';
		// The fixture rentals are years ahead (rental_data()): no advance limit.
		add_filter('pre_option_mhmrentiva_settings', fn () => $this->pickup_settings + array( 'mhmrentiva_vehicle_advance_booking_days' => 0 ));
	}

	/** The raw setting only; the code switch stays where it is. */
	protected function store_pickup_mode(string $base = 'percentage'): void
	{
		$this->pickup_settings['mhmrentiva_rental_deposit_type']      = PayAtPickup::VALUE;
		$this->pickup_settings['mhmrentiva_rental_deposit_type_base'] = $base;
	}

	protected function mode_on(string $base = 'percentage'): void
	{
		PayAtPickup::release_for_tests(true);
		$this->store_pickup_mode($base);
	}

	protected function mode_off(): void
	{
		$this->pickup_settings['mhmrentiva_rental_deposit_type'] = 'percentage';
	}

	protected function pickup_vehicle(string $title = 'Fiat Egea'): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
			'post_title'  => $title,
		));
		update_post_meta($id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	/** These vehicles belong to a vendor. */
	protected function vendor_vehicles(int ...$ids): void
	{
		add_filter(
			'mhmrentiva_vehicle_owner_side',
			static fn ($side, $id) => in_array( (int) $id, $ids, true) ? 'vendor' : $side,
			10,
			2
		);
	}

	/**
	 * Monday to Wednesday at 100 a day, as the booking form would send it.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	protected function rental_data(int $vehicle_id, array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'          => $vehicle_id,
				'pickup_date'         => '2031-05-12',
				'pickup_time'         => '10:00',
				'dropoff_date'        => '2031-05-14',
				'dropoff_time'        => '10:00',
				'guests'              => 1,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => $this->customer_email,
				'customer_phone'      => '5551234567',
				'payment_type'        => 'full',
				'deposit_amount'      => 0.0,
				'remaining_amount'    => 0.0,
				'payment_display'     => 'Full Payment',
				'total_price'         => 200.0,
				'rental_days'         => 2,
				'selected_addons'     => array(),
			),
			$extra
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	protected function deposit_data(int $vehicle_id, array $extra = array()): array
	{
		return $this->rental_data(
			$vehicle_id,
			$extra + array(
				'payment_type'       => 'deposit',
				'deposit_amount'     => 20.0,
				'remaining_amount'   => 180.0,
				'deposit_type'       => 'percentage',
				'deposit_percentage' => 10,
				'payment_display'    => '10%',
			)
		);
	}

	/**
	 * A cart line as the cart holds it.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	protected function line(array $data): array
	{
		return array(
			'mhmrentiva_booking_data'    => $data,
			'mhmrentiva_booking_pending' => true,
			'mhmrentiva_booking_price'   => $data['total_price'],
		);
	}

	/**
	 * The order the checkout writes for these rentals, not booked yet.
	 *
	 * @param list<array<string, mixed>> $rentals rental_data() or deposit_data().
	 */
	protected function rental_order(array $rentals, string $method = PayAtPickup::GATEWAY_ID): \WC_Order
	{
		$order = wc_create_order();
		foreach ($rentals as $data) {
			$price = 'deposit' === $data['payment_type'] ? $data['deposit_amount'] : $data['total_price'];
			$item  = new \WC_Order_Item_Product();
			$item->set_product(wc_get_product(WooCommerceBridge::get_booking_product_id()));
			$item->set_quantity(1);
			$item->set_subtotal( (float) $price);
			$item->set_total( (float) $price);
			$item->add_meta_data('_mhmrentiva_booking_data', $data);
			$item->add_meta_data('_mhmrentiva_booking_pending', true);
			$item->add_meta_data('_mhmrentiva_booking_price', $price);
			$order->add_item($item);
		}
		$order->set_payment_method($method);
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * What the classic checkout does with an order it just wrote.
	 *
	 * @return list<int> The bookings on its lines.
	 */
	protected function place(\WC_Order $order): array
	{
		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);

		return array_values(
			array_map(
				static fn (\WC_Order_Item $item): int => (int) $item->get_meta('_mhmrentiva_booking_id'),
				wc_get_order($order->get_id())->get_items()
			)
		);
	}

	protected function shop_product(): int
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->set_price('25');
		$product->save();

		return $product->get_id();
	}
}
