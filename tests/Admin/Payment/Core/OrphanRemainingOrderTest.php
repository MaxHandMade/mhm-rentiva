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
 * remaining-payment mark is this booking's money when it was paid, and like
 * any paid order it closes the offline channel. Unpaid, it holds nothing
 * unless it is on hold for a bank transfer.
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
	private function remaining_order(string $total, int $booking_id = 0, string $mark = '1', bool $line = true): \WC_Order
	{
		$booking_id = $booking_id > 0 ? $booking_id : $this->booking;
		$order      = wc_create_order(array( 'status' => 'pending' ));
		$item       = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product());
		$item->set_quantity(1);
		$item->set_subtotal((float) $total);
		$item->set_total((float) $total);
		if ($line) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		}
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
	 * A paid superseded order closes the offline channel as a pointed-at
	 * order does: a booking is never read as order money and money taken by
	 * hand at once. That is not silent -- its payment is flagged for a human.
	 */
	public function test_a_paid_superseded_order_closes_the_offline_channel_and_is_flagged(): void
	{
		// Collected by hand: 140 total, 40 still owed -> 100 offline.
		$this->assertSame(Money::toMinor('100'), PaymentState::forBooking($this->booking, true)->paid(), 'PREMISE: money taken by hand');

		$r1 = $this->pay($this->remaining_order('10'));

		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(array( $r1->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('10'), $state->paid(), 'never order money and offline money at once');
		$this->assertSame(0, $state->refundableManual());

		wp_cache_delete($this->booking, 'post_meta');
		$flag = get_post_meta($this->booking, '_mhmrentiva_payment_mismatch', true);
		$this->assertIsArray($flag, 'the payment through an order that is not the link is flagged for a human');
		$this->assertSame('not_link', $flag['reason']);
		$this->assertSame($r1->get_id(), (int) $flag['order_id']);
	}

	/**
	 * The link was paid, then the booking was re-priced upwards: the paid
	 * order is no longer the link and a new one asks for the difference. The
	 * first payment counts once.
	 */
	public function test_a_paid_link_superseded_by_a_reprice_counts_once(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$r1 = $this->reprice('40');
		$r1 = $this->pay(wc_get_order($r1->get_id()));
		$this->assertSame(Money::toMinor('40'), PaymentState::forBooking($this->booking, true)->paid(), 'PREMISE: the link paid');

		$r2 = $this->reprice('15');
		$this->assertNotSame($r1->get_id(), $r2->get_id(), 'PREMISE: a paid link is not handed out again');

		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(array( $r1->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('40'), $state->paid(), 'counted once, not again inside total less remaining');
	}

	/**
	 * With no money taken by hand, a paid superseded order is the only money
	 * there is: it counts, and the offline channel is closed.
	 */
	public function test_without_money_taken_by_hand_a_superseded_order_counts_alone(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$r1 = $this->pay($this->remaining_order('10'));

		$state = PaymentState::forBooking($this->booking, true);
		$this->assertSame(array( $r1->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('10'), $state->paid(), 'order money only: total less remaining is not added');
		$this->assertSame(0, $state->refundableManual());
		$this->assertFalse(RemainingPaymentHandler::is_hybrid_booking($this->booking));
	}

	public function test_an_abandoned_unpaid_remaining_order_commits_nothing(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$abandoned = $this->remaining_order('10');
		$this->assertSame('pending', $abandoned->get_status(), 'PREMISE: never paid');

		$this->assertFalse(PaymentState::hasOrderMoneyCommitted($this->booking), 'an order no longer the link waits for nothing');

		$abandoned->update_status('failed');
		$this->assertFalse(PaymentState::hasOrderMoneyCommitted($this->booking), 'failed: it cannot be retried, the checkout refuses it');

		$abandoned = wc_get_order($abandoned->get_id());
		$abandoned->update_status('on-hold');
		$this->assertTrue(PaymentState::hasOrderMoneyCommitted($this->booking), 'on hold: a bank transfer the customer was told to make can still arrive');

		$abandoned = wc_get_order($abandoned->get_id());
		$abandoned->update_status('cancelled');
		$this->assertFalse(PaymentState::hasOrderMoneyCommitted($this->booking), 'cancelled by the operator: nothing waits');
	}

	public function test_a_paid_superseded_order_commits(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$this->pay($this->remaining_order('10'));

		$this->assertTrue(PaymentState::hasOrderMoneyCommitted($this->booking));
	}

	public function test_the_timeline_calls_a_superseded_order_a_balance(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$this->pay($this->remaining_order('10'));

		$keys = array_column(\MHMRentiva\Admin\Frontend\Account\BookingTimeline::for_booking($this->booking), 'key');
		$this->assertContains('balance_paid', $keys);
		$this->assertNotContains('deposit_paid', $keys, 'the first paid order is not a deposit when it paid a balance');
	}

	public function test_the_link_itself_still_commits_while_unpaid(): void
	{
		update_post_meta($this->booking, '_mhmrentiva_payment_status', 'pending');
		$link = $this->remaining_order('10');
		update_post_meta($this->booking, '_mhmrentiva_remaining_order_id', $link->get_id());

		$this->assertTrue(PaymentState::hasOrderMoneyCommitted($this->booking));
	}

	/**
	 * The order-status handler reaches a booking through its order lines: an
	 * order whose line does not carry the booking would be counted with no
	 * flag, so it stays out.
	 */
	public function test_a_remaining_order_without_the_booking_on_its_line_does_not_count(): void
	{
		$deposit = $this->deposit();
		$this->pay($this->remaining_order('10', 0, '1', false));

		$this->assertSame(array( $deposit->get_id() ), PaymentState::forBooking($this->booking, true)->orders());
	}

	/**
	 * Every WooCommerce path that pays an order changes its status, and every
	 * one of them flags a superseded order's payment.
	 *
	 * @dataProvider paying_transitions
	 */
	public function test_every_paying_transition_flags_a_superseded_order(string $first, string $then): void
	{
		$order = $this->remaining_order('10');
		$order->update_status($first);
		if ('' !== $then) {
			wc_get_order($order->get_id())->update_status($then);
		}

		$this->assertNotNull(wc_get_order($order->get_id())->get_date_paid(), 'PREMISE: paid');
		$this->assertContains($order->get_id(), PaymentState::forBooking($this->booking, true)->orders());

		wp_cache_delete($this->booking, 'post_meta');
		$flag = get_post_meta($this->booking, '_mhmrentiva_payment_mismatch', true);
		$this->assertIsArray($flag);
		$this->assertSame('not_link', $flag['reason']);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function paying_transitions(): array
	{
		return array(
			'processing'               => array( 'processing', '' ),
			'completed'                => array( 'completed', '' ),
			'on hold, then processing' => array( 'on-hold', 'processing' ),
		);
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
