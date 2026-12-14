<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * K2 P6: a remaining-payment order that is no longer the booking's link.
 *
 * Re-pricing a booking collected at pickup builds a new remaining-payment
 * order and moves the booking's pointer to it; the old order is not cancelled
 * (RemainingPaymentHandler::resolve_remaining_order()) and a payment already
 * started on it can still complete. PaymentState used to read only the two
 * pointers for such a booking, so money that arrived through the old order was
 * outside paid() and refunded(), and refunding two such orders wrote
 * _mhmrentiva_refunded_amount from whichever order fired last.
 *
 * The rule now: an order carrying both this booking's id and the
 * remaining-payment mark is this booking's money when it was paid. It does
 * not close the offline channel, and while unpaid it holds nothing.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState
 */
final class OrphanRemainingOrderTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $booking = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product();

		$this->booking = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		foreach (array(
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_payment_status'   => 'paid',
			'_mhmrentiva_total_price'      => '140',
			'_mhmrentiva_remaining_amount' => '40',
		) as $key => $value) {
			update_post_meta($this->booking, $key, $value);
		}
	}

	/** A paid order for the deposit, the booking's first pointer. */
	private function deposit(string $total = '100'): \WC_Order
	{
		$order = $this->create_paid_order_for_booking($this->booking, $total);
		update_post_meta($this->booking, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return wc_get_order($order->get_id());
	}

	/**
	 * A remaining-payment order built the way RemainingPaymentHandler builds
	 * one, never made the booking's link.
	 */
	private function remaining_order(string $total, int $booking_id = 0, string $mark = '1'): \WC_Order
	{
		$booking_id = $booking_id > 0 ? $booking_id : $this->booking;
		$order      = wc_create_order(array( 'status' => 'pending' ));
		$item       = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product());
		$item->set_quantity(1);
		$item->set_subtotal((float) $total);
		$item->set_total((float) $total);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		$order->add_item($item);
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		if ('' !== $mark) {
			$order->update_meta_data('_mhmrentiva_is_remaining_payment', $mark);
		}
		$order->calculate_totals();
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function pay(\WC_Order $order): \WC_Order
	{
		$order->update_status('processing');

		return wc_get_order($order->get_id());
	}

	/** Re-price: the booking now owes $remaining, and a new link is made. */
	private function reprice(string $remaining): \WC_Order
	{
		update_post_meta($this->booking, '_mhmrentiva_remaining_amount', $remaining);
		$order = RemainingPaymentHandler::get_or_create_remaining_order($this->booking);
		$this->assertInstanceOf(\WC_Order::class, $order, 'PREMISE: a link is made for ' . $remaining);

		return $order;
	}

	private function refunded_meta(): int
	{
		wp_cache_delete($this->booking, 'post_meta');

		return (int) get_post_meta($this->booking, '_mhmrentiva_refunded_amount', true);
	}

	public function test_a_paid_order_that_is_no_longer_the_link_counts(): void
	{
		$deposit = $this->deposit();
		$r1      = $this->reprice('10');
		$r2      = $this->reprice('20');

		$this->assertNotSame($r1->get_id(), $r2->get_id(), 'PREMISE: re-pricing built a new order');
		$this->assertSame((string) $r2->get_id(), (string) get_post_meta($this->booking, '_mhmrentiva_remaining_order_id', true), 'PREMISE: the link moved');

		$r1 = $this->pay(wc_get_order($r1->get_id()));
		$r2 = $this->pay(wc_get_order($r2->get_id()));

		$state = PaymentState::forBooking($this->booking, true);

		$this->assertSame(array( $deposit->get_id(), $r2->get_id(), $r1->get_id() ), $state->orders(), 'pointers first, then the order that is no longer the link');
		// 100 + 10 + 20 against a total of 140 owing 20: paid in excess, and
		// the excess shows instead of disappearing.
		$this->assertSame(Money::toMinor('130'), $state->paid());
		$this->assertSame(Money::toMinor('130'), $state->refundableAuto());
	}

	public function test_refunding_two_remaining_orders_records_both(): void
	{
		$this->deposit();
		$r0 = $this->reprice('40');
		$r1 = $this->reprice('10');
		$r2 = $this->reprice('20');

		$r1 = $this->pay(wc_get_order($r1->get_id()));
		$r2 = $this->pay(wc_get_order($r2->get_id()));

		wc_create_refund(array(
			'order_id' => $r1->get_id(),
			'amount'   => '10',
		));
		wc_create_refund(array(
			'order_id' => $r2->get_id(),
			'amount'   => '20',
		));

		$this->assertSame(Money::toMinor('30'), $this->refunded_meta(), 'R1 10 + R2 20: the second refund must not erase the first');

		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(Money::toMinor('30'), $state->refunded());
		$this->assertNotContains($r0->get_id(), $state->orders(), 'the order abandoned unpaid holds nothing');
	}

	public function test_a_remaining_order_of_another_booking_does_not_count(): void
	{
		$this->deposit();
		$other = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		$this->pay($this->remaining_order('10', $other));

		$this->assertSame(Money::toMinor('100'), PaymentState::forBooking($this->booking, true)->paid());
	}

	public function test_an_order_without_the_remaining_mark_does_not_count(): void
	{
		$deposit = $this->deposit();
		$this->pay($this->remaining_order('10', 0, ''));

		$this->assertSame(array( $deposit->get_id() ), PaymentState::forBooking($this->booking, true)->orders());
	}

	/**
	 * The offline channel is closed by a paid order the booking points at, not
	 * by one it no longer does: money taken by hand and its refund record stay.
	 */
	public function test_a_remaining_order_does_not_close_the_offline_channel(): void
	{
		// Collected by hand: 140 total, 40 still owed -> 100 offline, 5 of it
		// given back by hand.
		update_post_meta($this->booking, '_mhmrentiva_refunded_amount', Money::toMinor('5'));
		$r1 = $this->pay($this->remaining_order('10'));

		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(array( $r1->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('110'), $state->paid());
		$this->assertSame(Money::toMinor('95'), $state->refundableManual(), 'the hand refund obligation stays open');
		$this->assertSame(Money::toMinor('10'), $state->refundableAuto());
		$this->assertTrue(RemainingPaymentHandler::is_hybrid_booking($this->booking), 'money taken by hand still refuses a link');

		wc_create_refund(array(
			'order_id' => $r1->get_id(),
			'amount'   => '10',
		));

		$this->assertSame(Money::toMinor('5'), $this->refunded_meta(), 'the hand refund record is not overwritten by the order refund');
		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(Money::toMinor('15'), $state->refunded());
		$this->assertSame(Money::toMinor('95'), $state->refundableManual());

		// A second order refund event must not grow the record from itself.
		do_action('woocommerce_order_refunded', $r1->get_id(), 0);
		$this->assertSame(Money::toMinor('5'), $this->refunded_meta());
	}

	public function test_an_abandoned_unpaid_remaining_order_commits_nothing(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$abandoned = $this->remaining_order('10');
		$this->assertSame('pending', $abandoned->get_status(), 'PREMISE: never paid');

		$this->assertFalse(PaymentState::hasOrderMoneyCommitted($this->booking), 'an order no longer the link waits for nothing');

		$abandoned->update_status('on-hold');
		$this->assertFalse(PaymentState::hasOrderMoneyCommitted($this->booking), 'not on hold either: it can no longer take money');

		$this->pay(wc_get_order($abandoned->get_id()));
		$this->assertTrue(PaymentState::hasOrderMoneyCommitted($this->booking), 'once paid it holds money');
	}

	public function test_the_link_itself_still_commits_while_unpaid(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$link = $this->remaining_order('10');
		update_post_meta($this->booking, '_mhmrentiva_remaining_order_id', $link->get_id());

		$this->assertTrue(PaymentState::hasOrderMoneyCommitted($this->booking));
	}

	public function test_the_posts_store_finds_remaining_orders_by_both_marks(): void
	{
		$orders = array();
		foreach (array(
			array( $this->booking, '1' ),
			array( $this->booking, '' ),
			array( $this->booking + 1000, '1' ),
		) as $case) {
			$id = (int) self::factory()->post->create(array(
				'post_type'   => 'shop_order',
				'post_status' => 'wc-processing',
			));
			update_post_meta($id, '_mhmrentiva_booking_id', (string) $case[0]);
			if ('' !== $case[1]) {
				update_post_meta($id, '_mhmrentiva_is_remaining_payment', $case[1]);
			}
			$orders[] = $id;
		}

		$this->assertSame(array( $orders[0] ), PaymentState::remainingOrdersInPosts($this->booking));
	}
}
