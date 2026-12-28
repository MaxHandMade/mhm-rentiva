<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickupGateway;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The method takes no money: the order waits, whatever it totals, and is
 * never recorded as paid.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PayAtPickupGateway
 */
final class PayAtPickupGatewayTest extends WP_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product('1');
		$this->use_pickup_settings();
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
		$this->vehicle_id = $this->pickup_vehicle();
		$this->mode_on();
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		WC()->cart->empty_cart();
		wc_clear_notices();
		parent::tearDown();
	}

	public function test_it_puts_the_order_on_hold_and_empties_the_cart(): void
	{
		$order = $this->order_of_the_cart();

		$result = ( new PayAtPickupGateway() )->process_payment($order->get_id());

		$order = wc_get_order($order->get_id());
		$this->assertSame('success', $result['result']);
		$this->assertStringContainsString('order-received', $result['redirect']);
		$this->assertSame('on-hold', $order->get_status());
		$this->assertNull($order->get_date_paid());
		$this->assertSame('', $order->get_transaction_id());
		$this->assertTrue(WC()->cart->is_empty());
	}

	public function test_a_zero_total_is_on_hold_too(): void
	{
		$order = $this->order_of_the_cart();
		foreach ($order->get_items() as $item) {
			$item->set_total(0);
			$item->save();
		}
		$order->calculate_totals();
		$this->assertSame(0.0, (float) $order->get_total(), 'Fixture: nothing to pay.');

		( new PayAtPickupGateway() )->process_payment($order->get_id());

		$order = wc_get_order($order->get_id());
		$this->assertSame('on-hold', $order->get_status());
		$this->assertNull($order->get_date_paid());
	}

	public function test_another_cart_is_left_alone(): void
	{
		$order = $this->order_of_the_cart();
		$order->set_cart_hash('another-cart');
		$order->save();

		( new PayAtPickupGateway() )->process_payment($order->get_id());

		$this->assertCount(1, WC()->cart->get_cart());
	}

	public function test_a_failed_status_write_is_a_failure_and_keeps_the_cart(): void
	{
		$order = $this->order_of_the_cart();
		$fail  = static function (): void {
			throw new \Exception('The order cannot be saved.');
		};
		add_action('woocommerce_before_order_object_save', $fail);

		$result = ( new PayAtPickupGateway() )->process_payment($order->get_id());
		remove_action('woocommerce_before_order_object_save', $fail);

		$this->assertSame('failure', $result['result']);
		$this->assertArrayNotHasKey('redirect', $result);
		$this->assertSame(array( 'Your request could not be sent. Please try again, or contact us.' ), array_column(wc_get_notices('error'), 'notice'));
		$this->assertCount(1, WC()->cart->get_cart());
		$this->assertNotSame('on-hold', wc_get_order($order->get_id())->get_status());
	}

	/** Before 11.2.2 WooCommerce says yes although the order could not be saved. */
	public function test_a_status_that_was_not_stored_is_a_failure_whatever_the_store_says(): void
	{
		$order = $this->order_of_the_cart();
		$says  = get_class(
			new class() extends \WC_Order {
				public function update_status($new_status, $note = '', $manual = false)
				{
					$this->set_status($new_status, $note, $manual);

					return true;
				}
			}
		);
		$class = static fn (): string => $says;
		add_filter('woocommerce_order_class', $class);

		$result = ( new PayAtPickupGateway() )->process_payment($order->get_id());
		remove_filter('woocommerce_order_class', $class);

		$this->assertSame('failure', $result['result']);
		$this->assertCount(1, WC()->cart->get_cart());
		$this->assertNotSame('on-hold', wc_get_order($order->get_id())->get_status());
	}

	/** A site may move a new request on at once, in the hook of the status. */
	public function test_a_request_moved_on_by_the_site_is_still_sent(): void
	{
		$order = $this->order_of_the_cart();
		$move  = static function ($order_id, $moved): void {
			$moved->update_status('processing');
		};
		add_action('woocommerce_order_status_on-hold', $move, 10, 2);

		$result = ( new PayAtPickupGateway() )->process_payment($order->get_id());
		remove_action('woocommerce_order_status_on-hold', $move);

		$this->assertSame('processing', wc_get_order($order->get_id())->get_status());
		$this->assertSame('success', $result['result']);
		$this->assertCount(0, WC()->cart->get_cart());
	}

	/** A hook that ends the order at once leaves no request behind: the customer must not be told it was sent. */
	public function test_a_request_the_site_ended_at_once_is_a_failure(): void
	{
		foreach (array( 'cancelled', 'failed', 'trash' ) as $end) {
			$order = $this->order_of_the_cart();
			$move  = static function ($order_id, $moved) use ($end): void {
				'trash' === $end ? $moved->delete(false) : $moved->update_status($end);
			};
			add_action('woocommerce_order_status_on-hold', $move, 10, 2);

			$result = ( new PayAtPickupGateway() )->process_payment($order->get_id());
			remove_action('woocommerce_order_status_on-hold', $move);

			$this->assertSame($end, wc_get_order($order->get_id())->get_status(), 'Fixture: the site ended it.');
			$this->assertSame('failure', $result['result'], $end);
			$this->assertCount(1, WC()->cart->get_cart(), $end);
			WC()->cart->empty_cart();
			wc_clear_notices();
		}
	}

	/** Sent twice, the second one finds the order already waiting. */
	public function test_a_request_that_already_waits_is_sent(): void
	{
		$order = $this->order_of_the_cart();
		$order->update_status('on-hold');

		$this->assertSame('success', ( new PayAtPickupGateway() )->process_payment($order->get_id())['result']);
	}

	public function test_an_order_that_is_gone_is_a_failure(): void
	{
		$this->assertSame('failure', ( new PayAtPickupGateway() )->process_payment(999999)['result']);
	}

	/** Two switches for one thing would leave a site with no method at all. */
	public function test_the_store_switch_does_not_turn_it_off(): void
	{
		update_option('woocommerce_' . PayAtPickup::GATEWAY_ID . '_settings', array( 'enabled' => 'no' ));

		$this->assertTrue(( new PayAtPickupGateway() )->is_available());

		$this->mode_off();
		$this->assertFalse(( new PayAtPickupGateway() )->is_available());

		$this->store_pickup_mode();
		PayAtPickup::release_for_tests(null);
		$this->assertFalse(( new PayAtPickupGateway() )->is_available(), 'The code switch is off.');
	}

	public function test_it_says_what_it_is(): void
	{
		$gateway = new PayAtPickupGateway();

		$this->assertSame('mhmrentiva_pay_at_pickup', $gateway->id);
		$this->assertSame('Pay at pickup', $gateway->get_title());
		$this->assertTrue($gateway->has_fields(), 'WooCommerce draws its box, where the terms of the request stand.');
		$this->assertFalse($gateway->supports('refunds'));
		$this->assertTrue($gateway->supports('products'));
	}

	private function order_of_the_cart(): \WC_Order
	{
		$data = $this->rental_data($this->vehicle_id);
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($data, 200.0));
		WC()->cart->calculate_totals();
		$order = $this->rental_order(array( $data ));
		$order->set_cart_hash(WC()->cart->get_cart_hash());
		$order->save();

		return $order;
	}
}
