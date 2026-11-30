<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Refunds;

use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A refund aimed at one order of a booking: only that order gives money back,
 * and only when its money is this booking's alone.
 *
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service::processOrder
 */
final class ServiceOrderTargetTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $admin_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();

		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
	}

	public function tearDown(): void
	{
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");

		parent::tearDown();
	}

	private function booking(): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');

		return $booking_id;
	}

	/**
	 * A paid order with one line per pair [booking id, total]; a booking id of
	 * 0 is a line of another product.
	 *
	 * @param array<int, array{0: int, 1: string}> $lines
	 */
	private function paid_order(array $lines, int $order_level_booking = 0): \WC_Order
	{
		$product = $this->ensure_booking_product();
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$items   = array();

		foreach ($lines as $line) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($product);
			$item->set_quantity(1);
			$item->set_subtotal( (float) $line[1]);
			$item->set_total( (float) $line[1]);
			$order->add_item($item);
			$items[] = array( $item, $line[0] );
		}

		$order->calculate_totals();
		$order->save();
		$order->update_status('processing');

		foreach ($items as $pair) {
			if ($pair[1] > 0) {
				$pair[0]->add_meta_data('_mhmrentiva_booking_id', $pair[1], true);
				$pair[0]->save();
			}
		}
		if ($order_level_booking > 0) {
			$order->update_meta_data('_mhmrentiva_booking_id', $order_level_booking);
		}
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function refunded(int $order_id): int
	{
		PaymentState::forgetLoadedOrders(array( $order_id ));

		return Money::toMinor(wc_get_order($order_id)->get_total_refunded());
	}

	public function test_process_order_refunds_only_the_order_it_was_given(): void
	{
		$booking_id = $this->booking();
		$deposit    = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		$remainder  = $this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remainder->get_id());

		$result = Service::processOrder($booking_id, (int) $remainder->get_id(), Money::toMinor('70'), 'late payment', $this->admin_id);

		$this->assertSame('1', $result['mhmrentiva_refund'], (string) $result['mhmrentiva_refund_msg']);
		$this->assertSame(Money::toMinor('70'), $this->refunded( (int) $remainder->get_id()));
		$this->assertSame(0, $this->refunded( (int) $deposit->get_id()), 'process() would have drained the deposit order first.');
	}

	public function test_process_order_reaches_an_order_that_is_not_one_of_the_bookings_pointers(): void
	{
		$booking_id = $this->booking();
		$deposit    = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		$stray      = $this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());

		$result = Service::processOrder($booking_id, (int) $stray->get_id(), Money::toMinor('20'), 'late payment', $this->admin_id);

		$this->assertSame('1', $result['mhmrentiva_refund'], (string) $result['mhmrentiva_refund_msg']);
		$this->assertSame(Money::toMinor('20'), $this->refunded( (int) $stray->get_id()));
		$this->assertSame(0, $this->refunded( (int) $deposit->get_id()));
	}

	public function test_process_order_refuses_a_foreign_order(): void
	{
		$booking_id = $this->booking();
		$other      = $this->booking();
		$own        = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		$foreign    = $this->paid_order(array( array( $other, '70' ) ), $other);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $own->get_id());

		$result = Service::processOrder($booking_id, (int) $foreign->get_id(), Money::toMinor('70'), 'late payment', $this->admin_id);

		$this->assertSame('0', $result['mhmrentiva_refund']);
		$this->assertNotSame('', $result['mhmrentiva_refund_msg']);
		$this->assertSame(0, $this->refunded( (int) $foreign->get_id()));
		$this->assertSame(0, $this->refunded( (int) $own->get_id()));

		// Nor an order that does not exist.
		$result = Service::processOrder($booking_id, 999999999, Money::toMinor('70'), 'late payment', $this->admin_id);
		$this->assertSame('0', $result['mhmrentiva_refund']);
	}

	public function test_process_order_refuses_a_shared_order(): void
	{
		$booking_id = $this->booking();
		$other      = $this->booking();

		$with_booking = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		$with_product = $this->paid_order(array( array( $booking_id, '60' ), array( 0, '15' ) ), $booking_id);

		foreach (array( $with_booking, $with_product ) as $shared) {
			$result = Service::processOrder($booking_id, (int) $shared->get_id(), Money::toMinor('60'), 'late payment', $this->admin_id);

			$this->assertSame('0', $result['mhmrentiva_refund']);
			$this->assertStringContainsString('other items', $result['mhmrentiva_refund_msg']);
			$this->assertSame(0, $this->refunded( (int) $shared->get_id()), 'Refund it by hand: no automatic refund touches a shared order.');
		}
	}

	public function test_process_order_capped_at_the_orders_refundable_balance(): void
	{
		$booking_id = $this->booking();
		$deposit    = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		$remainder  = $this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remainder->get_id());

		// 80 is within what the booking's two orders hold, and more than this one does.
		$result = Service::processOrder($booking_id, (int) $remainder->get_id(), Money::toMinor('80'), 'late payment', $this->admin_id);

		$this->assertSame('0', $result['mhmrentiva_refund']);
		$this->assertSame(0, $this->refunded( (int) $remainder->get_id()));
		$this->assertSame(0, $this->refunded( (int) $deposit->get_id()), 'The rest is not taken from another order.');

		// What is left after a refund made on the order screen is the cap.
		wc_create_refund(
			array(
				'order_id' => (int) $remainder->get_id(),
				'amount'   => 50,
			)
		);
		$this->assertSame('0', Service::processOrder($booking_id, (int) $remainder->get_id(), Money::toMinor('30'), 'late payment', $this->admin_id)['mhmrentiva_refund']);
		$this->assertSame(Money::toMinor('50'), $this->refunded( (int) $remainder->get_id()));
		$this->assertSame('1', Service::processOrder($booking_id, (int) $remainder->get_id(), Money::toMinor('20'), 'late payment', $this->admin_id)['mhmrentiva_refund']);
		$this->assertSame(Money::toMinor('70'), $this->refunded( (int) $remainder->get_id()));
		$this->assertSame(0, $this->refunded( (int) $deposit->get_id()));
	}

	public function test_process_order_moves_no_money_when_the_refund_cannot_be_recorded(): void
	{
		foreach (array( RefundStatus::NOT_REQUIRED, RefundStatus::COMPLETED, RefundStatus::MANUAL_PENDING ) as $closed) {
			$booking_id = $this->booking();
			$order      = $this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);
			// No edge leads from here to a refund in progress.
			update_post_meta($booking_id, RefundStatus::META_KEY, $closed);

			$result = Service::processOrder($booking_id, (int) $order->get_id(), Money::toMinor('70'), 'late payment', $this->admin_id);

			$this->assertSame('0', $result['mhmrentiva_refund'], $closed);
			$this->assertStringContainsString('WooCommerce', $result['mhmrentiva_refund_msg'], $closed);
			$this->assertSame(0, $this->refunded( (int) $order->get_id()), $closed . ': a refund with no record of it is not made.');
			$this->assertSame($closed, RefundStatus::get($booking_id));
		}
	}

	public function test_process_order_refuses_an_actor_who_may_not_move_money(): void
	{
		$booking_id = $this->booking();
		$order      = $this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);

		$result = Service::processOrder($booking_id, (int) $order->get_id(), Money::toMinor('70'), 'late payment', 0);

		$this->assertSame('0', $result['mhmrentiva_refund']);
		$this->assertSame(0, $this->refunded( (int) $order->get_id()));
	}

	public function test_process_order_refuses_an_order_that_was_never_paid(): void
	{
		$booking_id = $this->booking();
		$order      = wc_create_order(array( 'status' => 'pending' ));
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->save();

		$result = Service::processOrder($booking_id, (int) $order->get_id(), Money::toMinor('10'), 'late payment', $this->admin_id);

		$this->assertSame('0', $result['mhmrentiva_refund']);
	}
}
