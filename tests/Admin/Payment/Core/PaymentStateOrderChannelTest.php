<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Core;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Every paid order of a booking whose remainder is collected online counts,
 * on the price basis; a booking collected at pickup keeps its two pointers.
 *
 * An online booking is paid only through WooCommerce orders, and each of its
 * remainder orders is built for that booking, so the order set is every order
 * carrying the booking's id -- on a line item or on the order itself -- plus
 * the two pointers the booking keeps. A booking found in an order with other
 * items cannot have its share told apart from the order total, so it is
 * unattributable and no automatic refund touches it.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service::process
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service::processFullRefund
 */
final class PaymentStateOrderChannelTest extends WP_UnitTestCase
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
		// RefundLock rows are written with a raw $wpdb->query(); see
		// CancellationInitiatesRefundTest::tearDown().
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");

		parent::tearDown();
	}

	private function booking(string $policy, string $total = '100'): int
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		foreach (array(
			'_mhmrentiva_status'         => 'confirmed',
			'_mhmrentiva_vehicle_id'     => $vehicle_id,
			'_mhmrentiva_pickup_date'    => gmdate('Y-m-d', strtotime('+10 days')),
			'_mhmrentiva_dropoff_date'   => gmdate('Y-m-d', strtotime('+12 days')),
			'_mhmrentiva_payment_type'   => 'deposit',
			'_mhmrentiva_payment_status' => 'paid',
			'_mhmrentiva_total_price'    => $total,
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}

		if (RemainingPolicy::ONLINE === $policy) {
			update_post_meta($booking_id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		}

		return $booking_id;
	}

	/**
	 * A paid order with one line per pair [booking id, total]; a booking id of
	 * 0 is a line of another product. The line meta is written after payment
	 * so the order-status handler does not act on these fixtures.
	 *
	 * @param array<int, array{0: int, 1: string}> $lines
	 */
	private function paid_order(array $lines, int $order_level_booking = 0, bool $paid = true): \WC_Order
	{
		$product = $this->ensure_booking_product();
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$items   = array();

		foreach ($lines as $line) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($product);
			$item->set_quantity(1);
			$item->set_subtotal((float) $line[1]);
			$item->set_total((float) $line[1]);
			$order->add_item($item);
			$items[] = array( $item, $line[0] );
		}

		$order->calculate_totals();
		$order->save();

		if ($paid) {
			$order->update_status('processing');
		}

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

	/** Deposit, remainder and a re-pricing debt order: three paid orders of one booking. */
	private function three_orders(int $booking_id): array
	{
		$deposit   = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		$remaining = $this->paid_order(array( array( $booking_id, '50' ) ), $booking_id);
		$debt      = $this->paid_order(array( array( $booking_id, '20' ) ), $booking_id);

		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remaining->get_id());

		return array( $deposit, $remaining, $debt );
	}

	public function test_paid_through_orders_excludes_offline(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE);
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '0');

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(Money::toMinor('100'), $state->paid(), 'The offline channel reads total less remaining.');
		$this->assertSame(0, $state->paidThroughOrders(), 'Money taken outside WooCommerce is not order-channel money.');
	}

	public function test_third_order_is_counted(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE);
		list( $deposit, $remaining, $debt ) = $this->three_orders($booking_id);

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(array( $deposit->get_id(), $remaining->get_id(), $debt->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('100'), $state->paidThroughOrders());
		$this->assertSame(Money::toMinor('100'), $state->paid());
	}

	public function test_refund_splits_across_three_orders(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE);
		list( $deposit, $remaining, $debt ) = $this->three_orders($booking_id);

		$result = Service::processFullRefund($booking_id, 'three orders', $this->admin_id);

		$this->assertIsArray($result);
		$this->assertSame('1', $result['mhmrentiva_refund'], (string) $result['mhmrentiva_refund_msg']);
		$this->assertSame(Money::toMinor('30'), Money::toMinor(wc_get_order($deposit->get_id())->get_total_refunded()));
		$this->assertSame(Money::toMinor('50'), Money::toMinor(wc_get_order($remaining->get_id())->get_total_refunded()));
		$this->assertSame(Money::toMinor('20'), Money::toMinor(wc_get_order($debt->get_id())->get_total_refunded()));
		$this->assertSame(0, PaymentState::forBooking($booking_id)->refundable());
		$this->assertSame(0, PaymentState::forBooking($booking_id)->paidThroughOrders(), 'Refunded money is no longer paid.');
	}

	public function test_pickup_booking_order_set_unchanged(): void
	{
		$booking_id = $this->booking(RemainingPolicy::PICKUP);
		$deposit    = $this->paid_order(array( array( $booking_id, '30' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());

		// Paid, carrying the booking's id on the line and on the order, but
		// not the booking's link.
		$this->paid_order(array( array( $booking_id, '70' ) ), $booking_id);

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(array( $deposit->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('30'), $state->paid());
		$this->assertFalse($state->isUnattributable());
	}

	public function test_pointers_preserved_and_deduplicated(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE);
		$checkout   = $this->paid_order(array( array( $booking_id, '100' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $checkout->get_id());

		// The order-level id overwritten by something else: the pointer and
		// the line still find it, once.
		$checkout->update_meta_data('_mhmrentiva_booking_id', 999999);
		$checkout->save();

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(array( $checkout->get_id() ), $state->orders());
		$this->assertSame(Money::toMinor('100'), $state->paidThroughOrders());
	}

	public function test_an_unpaid_order_of_an_online_booking_is_not_counted(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE);
		$this->paid_order(array( array( $booking_id, '100' ) ), $booking_id, false);

		$this->assertSame(array(), PaymentState::forBooking($booking_id)->orders());
	}

	public function test_online_booking_in_a_shared_order_is_unattributable(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, '40');
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '60');
		$shared     = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(array( $shared->get_id() ), $state->orders());
		$this->assertTrue($state->isUnattributable());

		// A line of another product makes it unattributable too.
		$product_booking = $this->booking(RemainingPolicy::ONLINE, '60');
		$this->paid_order(array( array( 0, '40' ), array( $product_booking, '60' ) ), $product_booking);
		$this->assertTrue(PaymentState::forBooking($product_booking)->isUnattributable());

		// The control: an online booking alone in its order.
		$alone = $this->booking(RemainingPolicy::ONLINE, '60');
		$this->paid_order(array( array( $alone, '60' ) ), $alone);
		$this->assertFalse(PaymentState::forBooking($alone)->isUnattributable());

		// A pickup booking is never reported unattributable here.
		$this->assertFalse(PaymentState::forBooking($other)->isUnattributable());
	}

	public function test_full_refund_refuses_an_unattributable_online_booking(): void
	{
		foreach (array( 'full', 'partial', 'cancel' ) as $entry) {
			$other      = $this->booking(RemainingPolicy::PICKUP, '40');
			$booking_id = $this->booking(RemainingPolicy::ONLINE, '60');
			$shared     = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
			update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());

			if ('cancel' === $entry) {
				wp_set_current_user($this->admin_id);
				$result = CancellationHandler::cancel_booking($booking_id, $this->admin_id, 'unattributable', true);

				$this->assertTrue(is_array($result) && ! empty($result['cancelled']), 'The cancellation itself commits.');
				$this->assertNotEmpty($result['problems'] ?? array());
				wp_cache_delete($booking_id, 'post_meta');
				$this->assertSame('cancelled', get_post_meta($booking_id, '_mhmrentiva_status', true));
			} else {
				$result = 'full' === $entry
					? Service::processFullRefund($booking_id, 'unattributable', $this->admin_id)
					: Service::process($booking_id, Money::toMinor('10'), 'unattributable', $this->admin_id);

				$this->assertInstanceOf(\WP_Error::class, $result, $entry);
				$this->assertSame('mhmrentiva_refund_unattributable', $result->get_error_code());
			}

			wp_cache_delete($booking_id, 'post_meta');
			$this->assertSame(0, Money::toMinor(wc_get_order($shared->get_id())->get_total_refunded()), $entry . ': no refund was created.');
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), $entry . ': parked for a human.');
		}
	}

	public function test_unattributable_refusal_says_when_it_could_not_park(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, '40');
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '60');
		$shared     = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());
		// A terminal status: the matrix has no edge from it to needs_review.
		update_post_meta($booking_id, RefundStatus::META_KEY, RefundStatus::COMPLETED_MANUALLY);

		$result = Service::processFullRefund($booking_id, 'unattributable', $this->admin_id);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('mhmrentiva_refund_unattributable', $result->get_error_code());
		$this->assertStringContainsString('could not be flagged for review', $result->get_error_message());
		$this->assertStringContainsString(RefundStatus::COMPLETED_MANUALLY, $result->get_error_message());
		$this->assertSame(RefundStatus::COMPLETED_MANUALLY, RefundStatus::get($booking_id));
		$this->assertSame(0, Money::toMinor(wc_get_order($shared->get_id())->get_total_refunded()));
	}

	public function test_pickup_booking_in_shared_order_gets_its_own_share_only(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, '40');
		$booking_id = $this->booking(RemainingPolicy::PICKUP, '60');
		$shared     = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());

		$result = Service::processFullRefund($booking_id, 'pickup shared', $this->admin_id);

		// Once the whole 100 went back, the other booking's 40 included.
		$this->assertIsArray($result);
		$this->assertSame('1', $result['mhmrentiva_refund'], $result['mhmrentiva_refund_msg']);
		$this->assertSame(Money::toMinor('60'), Money::toMinor(wc_get_order($shared->get_id())->get_total_refunded()));
	}

	public function test_tax_exclusive_deposit_does_not_cover_the_total(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');

		$product = $this->ensure_booking_product();
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$item    = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(90);
		$item->set_total(90);
		$order->add_item($item);
		$order->set_prices_include_tax(false);
		$order->set_cart_tax(18);
		$order->set_total(108);
		$order->save();
		$order->update_status('processing');
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		$state = PaymentState::forBooking($booking_id);

		$this->assertSame(Money::toMinor('108'), $state->paid());
		$this->assertSame(Money::toMinor('90'), $state->paidThroughOrders());
		$this->assertSame(Money::toMinor('10'), Money::toMinor('100') - $state->paidThroughOrders(), 'The debt is 10, not 0.');
	}

	/** A paid order of 90 + 18 tax, priced without tax, carrying the booking. */
	private function tax_exclusive_order(int $booking_id): \WC_Order
	{
		$product = $this->ensure_booking_product();
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$item    = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal(90);
		$item->set_total(90);
		$order->add_item($item);
		$order->set_prices_include_tax(false);
		$order->set_cart_tax(18);
		$order->set_total(108);
		$order->save();
		$order->update_status('processing');
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return $order;
	}

	public function test_tax_exclusive_partial_refund_counts_net_of_its_tax(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);

		// Half the order back, as an amount: 54 of 108, of which 9 is tax.
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '54', 'refund_payment' => false ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);

		$state = PaymentState::forBooking($booking_id, true);

		$this->assertSame(Money::toMinor('54'), $state->refunded(), 'What the customer got back, with tax.');
		$this->assertSame(Money::toMinor('45'), $state->paidThroughOrders(), 'Half the net 90 stays.');
	}

	public function test_tax_exclusive_full_refund_leaves_nothing_paid_not_less(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);

		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '108', 'refund_payment' => false ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);

		$state = PaymentState::forBooking($booking_id, true);

		$this->assertSame(0, $state->paidThroughOrders(), 'A fully refunded order counts 0, not minus its tax.');
		$this->assertSame(Money::toMinor('100'), RemainingPaymentHandler::online_due_minor($booking_id), 'The whole total is owed again.');
	}

	public function test_tax_exclusive_line_refund_reads_the_recorded_tax(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);

		// A line refund that gives back the whole 18 tax and 30 of the 90.
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '48',
				'refund_payment' => false,
				'line_items'     => array(),
			)
		);
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		// The tax line WooCommerce writes on a refund made line by line.
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id(1);
		$tax->set_tax_total(-18);
		$refund->add_item($tax);
		$refund->save();

		$state = PaymentState::forBooking($booking_id, true);

		$this->assertSame(Money::toMinor('60'), $state->paidThroughOrders(), 'The recorded refund tax is used: 90 - 30.');
	}

	/** A line refund of 30 + 6 tax, as WooCommerce's order screen records it. */
	private function line_refund_with_tax(\WC_Order $order): void
	{
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '36', 'refund_payment' => false ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id(1);
		$tax->set_tax_total(-6);
		$refund->add_item($tax);
		$refund->save();
	}

	public function test_line_refund_then_amount_only_refund_counts_both_taxes(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);
		$this->line_refund_with_tax($order);

		// Then this plugin's refund of an amount: 36 of 108, of which 6 is tax.
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '36', 'refund_payment' => false ));

		$this->assertSame(Money::toMinor('30'), PaymentState::forBooking($booking_id, true)->paidThroughOrders(), '90 - 30 - 30.');
	}

	public function test_line_refund_then_amount_only_refund_of_the_rest_leaves_zero(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);
		$this->line_refund_with_tax($order);

		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '72', 'refund_payment' => false ));

		$this->assertSame(0, PaymentState::forBooking($booking_id, true)->paidThroughOrders(), 'The whole order back: 0, not -12.');
	}

	/** A refund made line by line: one product line of -$net and the tax lines given. */
	private function line_refund(\WC_Order $order, string $amount, float $net, float $tax): void
	{
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $amount, 'refund_payment' => false ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		$line = new \WC_Order_Item_Product();
		$line->set_product($this->ensure_booking_product());
		$line->set_quantity(-1);
		$line->set_subtotal(-$net);
		$line->set_total(-$net);
		$refund->add_item($line);
		if ($tax > 0) {
			$item = new \WC_Order_Item_Tax();
			$item->set_rate_id(1);
			$item->set_tax_total(-$tax);
			$refund->add_item($item);
		}
		$refund->save();
	}

	public function test_a_line_refund_that_gave_back_no_tax_is_not_given_a_share(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '100');
		$order      = $this->tax_exclusive_order($booking_id);

		// 30 of the net back, explicitly without tax.
		$this->line_refund($order, '30', 30, 0);

		$this->assertSame(Money::toMinor('60'), PaymentState::forBooking($booking_id, true)->paidThroughOrders(), '90 - 30, no tax share.');
	}

	public function test_an_over_refunded_order_counts_zero_not_less(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, '200');
		$order      = $this->tax_exclusive_order($booking_id);
		$other      = $this->paid_order(array( array( $booking_id, '50' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $other->get_id());

		// A line refund of 100 that recorded no tax: 90 net - 100 would be -10.
		$this->line_refund($order, '100', 100, 0);

		$this->assertSame(Money::toMinor('50'), PaymentState::forBooking($booking_id, true)->paidThroughOrders(), 'The other order is not eaten into.');
	}

	public function test_cached_variant_cleared_on_status_change(): void
	{
		$booking_id = $this->booking(RemainingPolicy::PICKUP);
		$order      = $this->paid_order(array( array( 0, '100' ) ), 0, false);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		$first = PaymentState::forBookingCached($booking_id);
		$this->assertSame($first, PaymentState::forBookingCached($booking_id), 'One request, one snapshot.');
		$this->assertSame(array(), $first->orders());

		wc_get_order($order->get_id())->update_status('processing');

		$this->assertSame(array( $order->get_id() ), PaymentState::forBookingCached($booking_id)->orders());

		// A payment meta write clears it too.
		$before = PaymentState::forBookingCached($booking_id);
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'partially_refunded');
		$this->assertNotSame($before, PaymentState::forBookingCached($booking_id));

		// The uncached variant is never served from the cache.
		$this->assertNotSame(PaymentState::forBooking($booking_id), PaymentState::forBooking($booking_id));
	}
}
