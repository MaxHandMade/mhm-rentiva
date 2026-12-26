<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Refunds;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingRefundMetaBox;
use MHMRentiva\Admin\Emails\Notifications\RefundNotifications;
use MHMRentiva\Admin\Frontend\Account\AccountPaymentSummary;
use MHMRentiva\Admin\Frontend\Account\BookingSummaryPage;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Frontend\Account\CancellationView;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * One paid order, more than one booking in it: cancelling one of them must
 * neither pay back the other's money nor cancel the other.
 *
 * Measured on a site before the fix: one order with two cars (1,700 + 2,500),
 * remainder collected at pickup. The customer cancelled the first; the whole
 * 4,200 was refunded and the second booking was cancelled with it.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service::refuseUnattributable
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::handle_order_refunded
 */
final class SharedOrderRefundTest extends WP_UnitTestCase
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
		// RefundLock rows are written with a raw $wpdb->query().
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");

		parent::tearDown();
	}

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

	public function test_cancelling_one_booking_leaves_the_other_and_its_money(): void
	{
		$customer = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		foreach (array( 'admin' => $this->admin_id, 'customer' => $customer ) as $who => $actor) {
			$first  = $this->booking('40', $customer);
			$second = $this->booking('60', $customer);
			$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

			wp_set_current_user($actor);
			$result = CancellationHandler::cancel_booking($first, $actor, '', 'admin' === $who);

			$this->assertTrue(is_array($result) && ! empty($result['cancelled']), $who . ': the cancellation commits.');
			$this->assertNotEmpty($result['problems'] ?? array(), $who . ': the caller says the refund is still to be made.');
			$this->assertSame(0, $this->refunded($order), $who . ': no money moved.');
			$this->assertSame('cancelled', $this->meta($first, '_mhmrentiva_status'), $who);
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first), $who . ': parked for a human.');
			$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'), $who . ': the other rental stands.');
			$this->assertSame('paid', $this->meta($second, '_mhmrentiva_payment_status'), $who);
		}
	}

	public function test_every_refund_entry_refuses_a_shared_order(): void
	{
		foreach (array( 'full', 'partial' ) as $entry) {
			foreach (array( 'booking', 'product' ) as $other) {
				$booking_id = $this->booking('60');
				$order      = $this->paid_order(array(
					array( 'booking' === $other ? $this->booking('40') : 0, '40' ),
					array( $booking_id, '60' ),
				));

				$result = 'full' === $entry
					? Service::processFullRefund($booking_id, '', $this->admin_id)
					: Service::process($booking_id, Money::toMinor('10'), '', $this->admin_id);

				$this->assertInstanceOf(\WP_Error::class, $result, "$entry/$other");
				$this->assertSame('mhmrentiva_refund_unattributable', $result->get_error_code());
				$this->assertSame(0, $this->refunded($order), "$entry/$other");
				$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), "$entry/$other");
			}
		}
	}

	public function test_a_second_try_does_not_claim_the_review_could_not_be_opened(): void
	{
		$booking_id = $this->booking('60');
		$this->paid_order(array( array( $this->booking('40'), '40' ), array( $booking_id, '60' ) ));

		$first  = Service::processFullRefund($booking_id, '', $this->admin_id);
		$second = Service::processFullRefund($booking_id, '', $this->admin_id);

		$this->assertInstanceOf(\WP_Error::class, $first);
		$this->assertInstanceOf(\WP_Error::class, $second);
		$this->assertSame($first->get_error_message(), $second->get_error_message());
	}

	public function test_a_booking_alone_in_its_order_is_still_refunded(): void
	{
		// With ids on the line; an older order with the id on the order only;
		// one with no id at all, known through the booking's pointer.
		foreach (array( array( true, true ), array( false, true ), array( false, false ) ) as $i => $ids) {
			$booking_id = $this->booking('60');
			$order      = $this->paid_order(array( array( $booking_id, '60' ) ), $ids[0], $ids[1]);

			$result = Service::processFullRefund($booking_id, '', $this->admin_id);

			$this->assertIsArray($result, "shape $i");
			$this->assertSame('1', $result['mhmrentiva_refund'], "shape $i: " . $result['mhmrentiva_refund_msg']);
			$this->assertSame(Money::toMinor('60'), $this->refunded($order), "shape $i");
		}
	}

	public function test_nothing_left_on_the_order_opens_no_review(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '100' ));

		$this->assertNull(Service::refuseUnattributable($first));
		$this->assertSame('', RefundStatus::get($first));
	}

	public function test_a_share_is_read_from_the_booking_lines(): void
	{
		$first  = $this->booking('48');
		$second = $this->booking('72');
		$order  = $this->paid_order(array( array( $first, '40', '8' ), array( $second, '60', '12' ) ));

		$state = PaymentState::forBooking($first);
		$this->assertTrue($state->sharesAnOrder());
		$this->assertFalse($state->isUnattributable(), 'A pickup booking keeps its remaining-payment link.');
		$this->assertSame(Money::toMinor('120'), $state->paid(), 'The order figure itself is unchanged.');
		$this->assertSame(Money::toMinor('48'), $state->ownPaid());
		$this->assertSame(Money::toMinor('48'), $state->ownRefundable());

		$this->refund_line($order, $first);

		$this->assertSame(Money::toMinor('48'), PaymentState::forBooking($first)->ownRefunded());
		$this->assertSame(0, PaymentState::forBooking($first)->ownRefundable());
		$this->assertSame(0, PaymentState::forBooking($second)->ownRefunded());

		// The rest in one amount: the order is empty, so every share is back.
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '72' ));
		$this->assertSame(Money::toMinor('48'), PaymentState::forBooking($first)->ownRefunded());
		$this->assertSame(Money::toMinor('72'), PaymentState::forBooking($second)->ownRefunded());
	}

	/** Two refunds in one request: the second reads the first, not a cached order. */
	public function test_two_partial_refunds_in_one_request_add_up(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$line   = $this->line_of($order, $first)->get_id();

		foreach (array( '15' => '15', '25' => '40' ) as $amount => $sum) {
			PaymentState::forBooking($first); // Fill the caches before the refund.
			$refund = wc_create_refund(array(
				'order_id'   => $order->get_id(),
				'amount'     => (string) $amount,
				'line_items' => array( $line => array( 'qty' => 0, 'refund_total' => (string) $amount, 'refund_tax' => array() ) ),
			));
			$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
			$this->assertSame((string) Money::toMinor($sum), $this->meta($first, '_mhmrentiva_refunded_amount'));
		}

		$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
		$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'));
	}

	/**
	 * WooCommerce's order screen fills in each part of a line rounded on its
	 * own: 22.00 with 10% and 8% inside goes back as 18.64 + 1.86 + 1.49.
	 */
	public function test_a_line_refunded_in_rounded_parts_is_refunded_in_full(): void
	{
		$first  = $this->booking('22');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '18.644068' ), array( $second, '60' ) ));
		$item   = $this->line_of($order, $first);
		$taxes  = array( 1 => '1.864407', 2 => '1.491525' );
		$item->set_taxes(array( 'total' => $taxes, 'subtotal' => $taxes ));
		$item->save();
		$order = wc_get_order($order->get_id());
		$order->set_total('82');
		$order->save();

		$this->assertSame(Money::toMinor('22'), PaymentState::forBooking($first)->ownPaid());

		update_post_meta($first, '_mhmrentiva_contact_email', 'elif@example.test');
		$told = $this->told(static function () use ($order, $item): void {
			wc_create_refund(array(
				'order_id'   => $order->get_id(),
				'amount'     => '21.99',
				'line_items' => array(
					$item->get_id() => array( 'qty' => 1, 'refund_total' => '18.64', 'refund_tax' => array( 1 => '1.86', 2 => '1.49' ) ),
				),
			));
		});

		$this->assertSame(array( $first => array( 'manual', $this->price(21.99, $order) ) ), $told, 'What was given back, to the cent.');

		$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
		$this->assertSame(0, PaymentState::forBooking($first)->ownRefundable(), 'Nobody is asked for the last cent.');
		$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'));
	}

	public function test_own_figures_of_a_booking_alone_are_the_order_figures(): void
	{
		$booking_id = $this->booking('60');
		$order      = $this->paid_order(array( array( $booking_id, '60' ) ));
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '25' ));

		$state = PaymentState::forBooking($booking_id);
		$this->assertFalse($state->sharesAnOrder());
		$this->assertSame($state->paid(), $state->ownPaid());
		$this->assertSame($state->refunded(), $state->ownRefunded());
		$this->assertSame($state->refundable(), $state->ownRefundable());
	}

	public function test_a_line_refunded_by_hand_is_recorded_on_its_own_booking(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		// The order's own id names $second: the refund must still reach $first.
		$order = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

		$this->refund_line($order, $first);

		$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
		$this->assertSame((string) Money::toMinor('40'), $this->meta($first, '_mhmrentiva_refunded_amount'));
		$this->assertSame('cancelled', $this->meta($first, '_mhmrentiva_status'), 'Its money is back in full, so its dates are free.');

		$this->assertSame('paid', $this->meta($second, '_mhmrentiva_payment_status'));
		$this->assertSame('', $this->meta($second, '_mhmrentiva_refunded_amount'));
		$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'));
	}

	public function test_a_refund_of_another_product_touches_no_booking(): void
	{
		$booking_id = $this->booking('60');
		$order      = $this->paid_order(array( array( 0, '40' ), array( $booking_id, '60' ) ));

		$this->refund_line($order, 0);

		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame('', $this->meta($booking_id, '_mhmrentiva_refunded_amount'));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
	}

	public function test_the_refund_box_names_the_line_not_the_order(): void
	{
		$first = $this->booking('40');
		$order = $this->paid_order(array( array( $first, '40' ), array( $this->booking('60'), '60' ) ));
		wp_set_current_user($this->admin_id);
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);
		wp_cache_delete($first, 'post_meta');

		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($first), 'No button that can only refuse.');
		$box = $this->refund_box($first);
		$this->assertStringContainsString('Order #' . $order->get_id() . ', only the line of this booking: 40', $box);
		$this->assertStringNotContainsString('Refund its paid order', $box);
		$this->assertStringContainsString('id="review-dismiss"', $box, 'The review can be closed.');
		$this->assertStringContainsString('no money moved', $box);
		$this->assertStringNotContainsString('was refunded', $box);
		$this->assertStringContainsString('data-confirm="Confirm no refund is due for this booking?"', $box);

		// Once the line is back, nothing asks for the other booking's money.
		$this->refund_line($order, $first);
		wp_cache_delete($first, 'post_meta');
		$box = $this->refund_box($first);
		$this->assertStringNotContainsString('only the line of this booking', $box);
		$this->assertStringNotContainsString('has a refundable WooCommerce payment', $box);
		$this->assertStringContainsString('id="review-dismiss"', $box);

		// And it no longer says the money stayed where it was.
		$this->assertStringNotContainsString('no money moved', $box);
		$this->assertStringNotContainsString('No refund is due', $box);
		$this->assertStringContainsString('Do not record the refund again', $box);
		$this->assertStringNotContainsString('no refund is due', $box);

		$this->assertTrue(RefundLock::acquire($first));
		$this->assertTrue(RefundStatus::transition($first, RefundStatus::NOT_REQUIRED, array( 'surface' => 'review_action' )));
		RefundLock::release($first);
		$box = $this->refund_box($first);
		$this->assertStringNotContainsString('No refund was due', $box);
		$this->assertStringContainsString('The payment of this booking was refunded', $box);
	}

	/**
	 * A refund WooCommerce only recorded is no proof that money moved: a bank
	 * transfer still has to be made. The box says "refunded" only when the
	 * payment method sent the money back.
	 */
	public function test_a_refund_that_was_only_recorded_is_not_called_sent(): void
	{
		$first = $this->booking('40');
		$order = $this->paid_order(array( array( $first, '40' ), array( $this->booking('60'), '60' ) ));
		wp_set_current_user($this->admin_id);
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);
		$this->refund_line($order, $first);
		wp_cache_delete($first, 'post_meta');

		$box = $this->refund_box($first);
		$this->assertStringContainsString('the refund is recorded; check that the money was sent', $box);
		$this->assertStringContainsString('Check that 40.00', $box, 'This booking\'s part, not the order.');
		$this->assertStringContainsString('data-confirm="Confirm this refund was handed over and is complete?"', $box);
		$this->assertStringNotContainsString('was refunded', $box);
		$this->assertStringNotContainsString('no money moved', $box);
		$this->assertStringNotContainsString('No refund is due', $box);

		$refunds = wc_get_order($order->get_id())->get_refunds();
		$refunds[0]->set_refunded_payment(true);
		$refunds[0]->save();

		$box = $this->refund_box($first);
		$this->assertStringContainsString('Needs review — the payment of this booking was refunded', $box);
		$this->assertStringContainsString('do not refund it again', $box);
		$this->assertStringContainsString('data-confirm="Close this review? The payment of this booking was refunded."', $box);
	}

	public function test_a_part_of_the_money_back_is_not_called_refunded(): void
	{
		$first = $this->booking('40');
		$order = $this->paid_order(array( array( $first, '40' ), array( $this->booking('60'), '60' ) ));
		wp_set_current_user($this->admin_id);
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);
		$item = $this->line_of($order, $first);
		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '15',
			'line_items' => array( $item->get_id() => array( 'qty' => 0, 'refund_total' => '15', 'refund_tax' => array() ) ),
		));
		wp_cache_delete($first, 'post_meta');

		$box = $this->refund_box($first);
		$this->assertStringContainsString('only the line of this booking: 25', $box);
		$this->assertStringNotContainsString('was refunded', $box);
	}

	/** The deposit in a shared order, the remainder in an order of its own. */
	private function deposit_and_remainder(int $booking_id, int $other): array
	{
		$deposit   = $this->paid_order(array( array( $booking_id, '30' ), array( $other, '60' ) ));
		$remainder = $this->paid_order(array( array( $booking_id, '70' ) ));
		$remainder->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remainder->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remainder->get_id());

		return array( $deposit, $remainder );
	}

	public function test_a_booking_is_closed_when_all_its_own_money_is_back_in_either_order(): void
	{
		foreach (array( 'deposit first', 'remainder first' ) as $sequence) {
			$booking_id = $this->booking('100');
			$other      = $this->booking('60');
			$orders     = $this->deposit_and_remainder($booking_id, $other);
			$this->assertSame(Money::toMinor('100'), PaymentState::forBooking($booking_id)->ownPaid(), $sequence);

			foreach ('deposit first' === $sequence ? $orders : array_reverse($orders) as $order) {
				$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'), $sequence);
				$this->refund_line($order, $booking_id);
			}

			$this->assertSame('refunded', $this->meta($booking_id, '_mhmrentiva_payment_status'), $sequence);
			$this->assertSame((string) Money::toMinor('100'), $this->meta($booking_id, '_mhmrentiva_refunded_amount'), $sequence);
			$this->assertSame('cancelled', $this->meta($booking_id, '_mhmrentiva_status'), $sequence);
			$this->assertSame('confirmed', $this->meta($other, '_mhmrentiva_status'), $sequence);
			$this->assertSame('paid', $this->meta($other, '_mhmrentiva_payment_status'), $sequence);
		}
	}

	public function test_the_other_bookings_refund_is_not_counted_on_this_one(): void
	{
		$booking_id = $this->booking('100');
		$other      = $this->booking('60');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $other);

		$this->refund_line($deposit, $other);
		$this->refund_line($remainder, $booking_id);

		$this->assertSame((string) Money::toMinor('70'), $this->meta($booking_id, '_mhmrentiva_refunded_amount'));
		$this->assertSame('partially_refunded', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'), 'Its deposit is still held.');
	}

	public function test_the_refund_box_gives_each_order_its_own_amount(): void
	{
		$booking_id = $this->booking('100');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $this->booking('60'));
		wp_set_current_user($this->admin_id);
		CancellationHandler::cancel_booking($booking_id, $this->admin_id, '', true);
		wp_cache_delete($booking_id, 'post_meta');

		$box = $this->refund_box($booking_id);
		$this->assertStringContainsString('Order #' . $deposit->get_id() . ', only the line of this booking: 30', $box);
		$this->assertStringContainsString('Order #' . $remainder->get_id() . ': 70', $box);
		$this->assertStringNotContainsString(': 100', $box, 'No order holds 100 of it: that would be taken from the other booking.');
	}

	/**
	 * A remainder that arrives after the cancellation goes back on its own
	 * order, past the refusal of shared orders. What the customer reads is
	 * about their booking, not about the order the other booking is in.
	 */
	public function test_the_refund_mails_speak_of_this_booking_alone(): void
	{
		$booking_id = $this->booking('100');
		$other      = $this->booking('60');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $other);
		update_post_meta($booking_id, '_mhmrentiva_contact_email', 'elif@example.test');
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		$this->refund_line($deposit, $booking_id);

		$sent = array();
		$read = static function ($key, $to, $ok, $subject, $context) use (&$sent): void {
			if ('refund_customer' === $key) {
				$sent[] = $context;
			}
		};
		add_action('mhmrentiva_email_sent', $read, 10, 5);

		wp_set_current_user($this->admin_id);
		$result = Service::processOrder($booking_id, $remainder->get_id(), Money::toMinor('70'), 'late', $this->admin_id, 'review_action');
		$this->assertSame('1', $result['mhmrentiva_refund'], $result['mhmrentiva_refund_msg']);
		$this->assertCount(1, $sent);
		$this->assertSame('refunded', $sent[0]['booking']['payment']['status'], 'Everything this customer paid is back.');

		// The other booking's line is given back by hand too: none of this one's money.
		$this->refund_line($deposit, $other);
		$sent = array();
		RefundNotifications::notify_transferred($booking_id, 'EFT-1');
		remove_action('mhmrentiva_email_sent', $read, 10);

		$this->assertCount(1, $sent);
		$this->assertSame('refunded', $sent[0]['booking']['payment']['status']);
		$this->assertSame(
			\MHMRentiva\Admin\Core\CurrencyHelper::format_price(100.0, \MHMRentiva\Admin\Core\CurrencyHelper::get_price_decimals(), $deposit->get_currency()),
			$sent[0]['amount']
		);
	}

	/**
	 * Refunds that cannot be read by line still tell the customer the transfer
	 * was made: the whole order given back by an earlier version, waiting to
	 * be handed over when the site updates, and an order from before any
	 * booking id was written on it.
	 */
	public function test_a_transfer_that_names_no_line_is_still_announced(): void
	{
		$whole = $this->booking('40');
		$order = $this->paid_order(array( array( $whole, '40' ), array( $this->booking('60'), '60' ) ));
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '100' ));

		$old       = $this->booking('70');
		$old_order = $this->paid_order(array( array( $old, '70' ) ), false, false);
		wc_create_refund(array(
			'order_id'   => $old_order->get_id(),
			'amount'     => '70',
			'line_items' => array( (int) array_key_first($old_order->get_items()) => array( 'qty' => 1, 'refund_total' => '70', 'refund_tax' => array() ) ),
		));

		$sent = array();
		$read = static function ($key, $to, $ok, $subject, $context) use (&$sent): void {
			$sent[ $context['booking']['id'] ] = $context['amount'];
		};
		add_action('mhmrentiva_email_sent', $read, 10, 5);
		foreach (array( $whole, $old ) as $booking_id) {
			update_post_meta($booking_id, '_mhmrentiva_contact_email', 'elif@example.test');
			RefundNotifications::notify_transferred($booking_id, 'EFT-2');
		}
		remove_action('mhmrentiva_email_sent', $read, 10);

		$price = static fn (float $amount): string => \MHMRentiva\Admin\Core\CurrencyHelper::format_price($amount, \MHMRentiva\Admin\Core\CurrencyHelper::get_price_decimals(), $order->get_currency());
		$this->assertSame(array( $whole => $price(40.0), $old => $price(70.0) ), $sent);
	}

	public function test_a_refund_naming_no_line_is_recorded_on_no_booking(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '40' ));

		foreach (array( $first, $second ) as $booking_id) {
			$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
			$this->assertSame('', $this->meta($booking_id, '_mhmrentiva_refunded_amount'));
			$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'));
		}
		$notes = implode(' | ', wp_list_pluck(wc_get_order_notes(array( 'order_id' => $order->get_id() )), 'content'));
		$this->assertStringContainsString('40.00 USD of this refund is not explained by an order line', $notes);
		foreach (array( $first, $second ) as $booking_id) {
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id), 'Not left to a note nobody reads.');
			wp_set_current_user($this->admin_id);
			$this->assertStringContainsString('40.00 USD was already refunded on order #' . $order->get_id(), $this->refund_box($booking_id));
		}

		// The rest empties the order: the money of both is back.
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '60' ));
		foreach (array( $first => '40', $second => '60' ) as $booking_id => $amount) {
			$this->assertSame('refunded', $this->meta($booking_id, '_mhmrentiva_payment_status'));
			$this->assertSame((string) Money::toMinor($amount), $this->meta($booking_id, '_mhmrentiva_refunded_amount'));
			$this->assertSame('cancelled', $this->meta($booking_id, '_mhmrentiva_status'));
		}
	}

	/** One refund of 50 naming a line of 40: ten of it is somebody else's money. */
	public function test_a_refund_above_its_line_puts_the_other_booking_up_for_review(): void
	{
		foreach (array( '40', '50', '0' ) as $on_line) {
			$first  = $this->booking('40');
			$second = $this->booking('60');
			$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

			wc_create_refund(array(
				'order_id'   => $order->get_id(),
				'amount'     => '50',
				'line_items' => array(
					$this->line_of($order, $first)->get_id() => array( 'qty' => 1, 'refund_total' => $on_line, 'refund_tax' => array() ),
				),
			));

			$this->assertSame('0' === $on_line ? 'paid' : 'refunded', $this->meta($first, '_mhmrentiva_payment_status'), $on_line);
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second), $on_line);
			$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'), $on_line);
			$this->assertSame(Money::toMinor('0' === $on_line ? '50' : '10'), PaymentState::unassignedRefund(wc_get_order($order->get_id())), $on_line);
		}
	}

	public function test_a_refund_its_lines_explain_opens_no_review(): void
	{
		$first  = $this->booking('48');
		$second = $this->booking('72');
		$order  = $this->paid_order(array( array( $first, '40', '8' ), array( $second, '60', '12' ) ));

		$this->refund_line($order, $first);

		$this->assertSame(0, PaymentState::unassignedRefund(wc_get_order($order->get_id())));
		$this->assertSame('', RefundStatus::get($second));
	}

	/** 40 + 60: 30 of an amount alone, the first line, then the rest on the second. */
	public function test_the_refund_that_empties_the_order_tells_each_booking_what_was_not_recorded(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '30' ));
		$this->refund_line($order, $first);

		$told  = array();
		$mails = array();
		add_filter('mhmrentiva_refund_notification_mode', static function ($mode, $booking_id) use (&$told) {
			$told[] = (int) $booking_id;
			return $mode;
		}, 10, 2);
		add_filter('pre_wp_mail', static function ($sent, $mail) use (&$mails) {
			$mails[] = wp_strip_all_tags(html_entity_decode( (string) $mail['message']));
			return true;
		}, 10, 2);
		update_post_meta($second, '_mhmrentiva_customer_email', 'elif@example.test');

		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '30',
			'line_items' => array( $this->line_of($order, $second)->get_id() => array( 'qty' => 1, 'refund_total' => '30', 'refund_tax' => array() ) ),
		));

		$this->assertSame(array( $second ), $told, 'The first booking heard of its money already.');
		$amount = html_entity_decode(\MHMRentiva\Admin\Core\CurrencyHelper::format_price(60.0, \MHMRentiva\Admin\Core\CurrencyHelper::get_price_decimals(), $order->get_currency()));
		$this->assertStringContainsString(wp_strip_all_tags($amount), implode("\n", $mails));
		$this->assertSame((string) Money::toMinor('60'), $this->meta($second, '_mhmrentiva_refunded_amount'));
		$this->assertSame('refunded', $this->meta($second, '_mhmrentiva_payment_status'));
	}

	/**
	 * What the refund notices say while $run happens: [booking id => [mode, amount]].
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private function told(callable $run): array
	{
		$told = array();
		$read = static function ($key, $to, $ok, $subject, $context) use (&$told): void {
			if ('refund_customer' === $key) {
				$told[ $context['booking']['id'] ] = array( $context['mode'], $context['amount'] );
			}
		};
		add_action('mhmrentiva_email_sent', $read, 10, 5);
		$run();
		remove_action('mhmrentiva_email_sent', $read, 10);
		ksort($told);

		return $told;
	}

	private function price(float $amount, \WC_Order $order): string
	{
		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price($amount, \MHMRentiva\Admin\Core\CurrencyHelper::get_price_decimals(), $order->get_currency());
	}

	/** A refund of an amount alone, sent by the payment method or only recorded. */
	private function refund_amount(\WC_Order $order, string $amount, bool $by_gateway): void
	{
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $amount ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		$refund->set_refunded_payment($by_gateway);
		$refund->save();
	}

	/** The refund that empties the order is not how the earlier money went. */
	public function test_money_an_earlier_refund_sent_is_not_asked_for_by_hand(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		foreach (array( $first, $second ) as $booking_id) {
			update_post_meta($booking_id, '_mhmrentiva_contact_email', 'elif@example.test');
		}

		$told = $this->told(function () use ($order, $second): void {
			$this->refund_amount($order, '40', true);
			$this->refund_line($order, $second);
		});

		$this->assertSame(
			array(
				$first  => array( 'auto', $this->price(40.0, $order) ),
				$second => array( 'manual', $this->price(60.0, $order) ),
			),
			$told
		);
	}

	/** Part sent by the payment method, part recorded, no line: nobody can say which was whose. */
	public function test_money_whose_way_is_unknown_is_reviewed_not_announced(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		foreach (array( $first, $second ) as $booking_id) {
			update_post_meta($booking_id, '_mhmrentiva_contact_email', 'elif@example.test');
		}

		$told = $this->told(function () use ($order, $second): void {
			$this->refund_amount($order, '30', true);
			$this->refund_amount($order, '10', false);
			$this->refund_line($order, $second);
		});

		$this->assertSame(array( $second => array( 'manual', $this->price(60.0, $order) ) ), $told);
		$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first));
	}

	/** The whole order given back by hand in one amount: each booking asks for its own part. */
	public function test_the_box_asks_for_this_bookings_part_of_a_refund_without_lines(): void
	{
		wp_set_current_user($this->admin_id);
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);
		CancellationHandler::cancel_booking($second, $this->admin_id, '', true);
		$this->refund_amount($order, '100', false);

		foreach (array( array( $first, '40.00' ), array( $second, '60.00' ) ) as $case) {
			wp_cache_delete($case[0], 'post_meta');
			$this->assertStringContainsString('Check that ' . $case[1], $this->refund_box($case[0]));
		}

		// The payment method sent this booking's line; the amount without a line was for the other.
		$first = $this->booking('40');
		$order = $this->paid_order(array( array( $first, '40' ), array( $this->booking('60'), '60' ) ));
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);
		$this->refund_line($order, $first);
		$refunds = wc_get_order($order->get_id())->get_refunds();
		$refunds[0]->set_refunded_payment(true);
		$refunds[0]->save();
		$this->refund_amount($order, '20', false);
		wp_cache_delete($first, 'post_meta');

		$this->assertStringContainsString('do not refund it again', $this->refund_box($first));
	}

	/** Up to 6.7.1 the order's booking was given the refunds of the whole order. */
	public function test_a_total_an_older_version_recorded_does_not_silence_a_refund(): void
	{
		$other = $this->booking('60');
		$named = $this->booking('40');
		$order = $this->paid_order(array( array( $other, '60' ), array( $named, '40' ) ));
		$this->refund_line($order, $other);
		update_post_meta($named, '_mhmrentiva_refunded_amount', Money::toMinor('60'));
		update_post_meta($named, '_mhmrentiva_payment_status', 'partially_refunded');
		update_post_meta($named, '_mhmrentiva_contact_email', 'elif@example.test');

		$told = $this->told(function () use ($order, $named): void {
			wc_create_refund(array(
				'order_id'   => $order->get_id(),
				'amount'     => '15',
				'line_items' => array( $this->line_of($order, $named)->get_id() => array( 'qty' => 0, 'refund_total' => '15', 'refund_tax' => array() ) ),
			));
		});

		$this->assertSame(array( $named => array( 'manual', $this->price(15.0, $order) ) ), $told);
		$this->assertSame((string) Money::toMinor('15'), $this->meta($named, '_mhmrentiva_refunded_amount'));
	}

	/** Part of a line, as WooCommerce's order screen gives it back. */
	private function refund_part(\WC_Order $order, int $item_id, string $amount): \WC_Order_Refund
	{
		$refund = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $amount, 'line_items' => array( $item_id => array( 'qty' => 0, 'refund_total' => $amount, 'refund_tax' => array() ) ) ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);

		return $refund;
	}

	/** The older total stays out of the way after another booking's refund too. */
	public function test_an_older_total_and_a_refund_in_between_do_not_silence_a_refund(): void
	{
		$other = $this->booking('60');
		$named = $this->booking('40');
		$order = $this->paid_order(array( array( $other, '60' ), array( $named, '40' ) ));
		$lines = array( $other => $this->line_of($order, $other)->get_id(), $named => $this->line_of($order, $named)->get_id() );
		$old   = $this->refund_part($order, $lines[ $other ], '30');
		update_post_meta($named, '_mhmrentiva_refunded_amount', Money::toMinor('30'));
		add_post_meta($named, '_mhmrentiva_refund_txn_id', (string) $old->get_id());
		update_post_meta($named, '_mhmrentiva_contact_email', 'elif@example.test');

		$told = $this->told(function () use ($order, $lines, $other, $named): void {
			$this->refund_part($order, $lines[ $other ], '10');
			$this->refund_part($order, $lines[ $named ], '15');
		});

		$this->assertSame(array( $named => array( 'manual', $this->price(15.0, $order) ) ), $told);
	}

	/** Both bookings got 15 back; the first one's refund is deleted and entered again. */
	public function test_a_refund_entered_again_is_silent_whatever_the_other_booking_got(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$line   = $this->line_of($order, $first)->get_id();
		update_post_meta($first, '_mhmrentiva_contact_email', 'elif@example.test');
		$refund = $this->refund_part($order, $line, '15');
		$this->refund_part($order, $this->line_of($order, $second)->get_id(), '15');
		$refund->delete(true);

		$told = $this->told(function () use ($order, $line): void {
			$this->refund_part($order, $line, '15');
		});

		$this->assertSame(array(), $told);
		$this->assertSame((string) Money::toMinor('15'), $this->meta($first, '_mhmrentiva_refunded_amount'));
	}

	/** A fee given back by hand is nobody's rental money. */
	public function test_a_refunded_fee_is_not_asked_for_on_a_booking(): void
	{
		wp_set_current_user($this->admin_id);
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$fee    = new \WC_Order_Item_Fee();
		$fee->set_name('Service');
		$fee->set_total('10');
		$order->add_item($fee);
		$order->set_total('110');
		$order->save();
		$order = wc_get_order($order->get_id());
		CancellationHandler::cancel_booking($first, $this->admin_id, '', true);

		$this->refund_amount($order, '100', true);
		$this->refund_part($order, (int) array_key_first($order->get_items('fee')), '10');
		wp_cache_delete($first, 'post_meta');

		$this->assertSame(0, RefundNotifications::hand_refunded_kurus(PaymentState::forBooking($first), $first));
		$this->assertStringContainsString('do not refund it again', $this->refund_box($first));
	}

	/** 100 by hand on a line of 40: the other booking's 60 went by hand too. */
	public function test_a_refund_above_its_line_is_asked_for_on_the_other_booking(): void
	{
		wp_set_current_user($this->admin_id);
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		CancellationHandler::cancel_booking($second, $this->admin_id, '', true);
		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '100',
			'line_items' => array( $this->line_of($order, $first)->get_id() => array( 'qty' => 1, 'refund_total' => '40', 'refund_tax' => array() ) ),
		));
		wp_cache_delete($second, 'post_meta');

		$this->assertStringContainsString('Check that 60.00', $this->refund_box($second));
		$this->assertSame(Money::toMinor('40'), RefundNotifications::hand_refunded_kurus(PaymentState::forBooking($first), $first));
	}

	/** 40 + 60 with 20 off, given back as 40 and 40: the mails name what went back, 80 in all. */
	public function test_the_mails_never_name_more_than_the_order_gave_back(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$fee    = new \WC_Order_Item_Fee();
		$fee->set_name('Discount');
		$fee->set_total('-20');
		$order->add_item($fee);
		$order->set_total('80');
		$order->save();
		$order = wc_get_order($order->get_id());
		$this->assertSame(Money::toMinor('48'), PaymentState::forBooking($second)->ownPaid());
		foreach (array( $first, $second ) as $booking_id) {
			update_post_meta($booking_id, '_mhmrentiva_contact_email', 'elif@example.test');
		}

		$told = $this->told(function () use ($order, $first, $second): void {
			$this->refund_part($order, $this->line_of($order, $first)->get_id(), '40');
			$this->refund_part($order, $this->line_of($order, $second)->get_id(), '40');
		});

		$this->assertSame(
			array(
				$first  => array( 'manual', $this->price(40.0, $order) ),
				$second => array( 'manual', $this->price(40.0, $order) ),
			),
			$told
		);
		$this->assertSame('refunded', $this->meta($second, '_mhmrentiva_payment_status'));
	}

	/** Deposit in a shared order, remainder paid in another currency: the two are never added up. */
	public function test_a_refund_of_a_booking_paid_in_two_currencies_is_still_announced(): void
	{
		$named = $this->booking('70');
		list( $shared, $own ) = $this->deposit_and_remainder($named, $this->booking('60'));
		$own->set_currency('EUR' === $shared->get_currency() ? 'USD' : 'EUR');
		$own->save();
		update_post_meta($named, '_mhmrentiva_contact_email', 'elif@example.test');
		$this->assertTrue(PaymentState::forBooking($named)->isMixedCurrency());

		$paid = (float) $this->line_of($shared, $named)->get_total();
		$told = $this->told(function () use ($shared, $named): void {
			$this->refund_line($shared, $named);
		});

		$this->assertSame(array( $named => array( 'manual', $this->price($paid, $shared) ) ), $told);
	}

	/** "No refund is due" on a live booking answers that one time only. */
	public function test_a_dismissed_review_opens_again_for_a_new_event(): void
	{
		foreach (array( 'cancelled later', 'another refund' ) as $event) {
			$first  = $this->booking('40');
			$second = $this->booking('60');
			$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
			wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '5' ));
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second), $event);

			$this->assertTrue(RefundLock::acquire($second));
			$this->assertTrue(RefundStatus::transition($second, RefundStatus::NOT_REQUIRED, array( 'surface' => 'review_action' )));
			$this->assertFalse(RefundStatus::transition($second, RefundStatus::NEEDS_REVIEW, array( 'surface' => 'review_action' )), 'Closed for every other caller.');
			RefundLock::release($second);

			if ('another refund' === $event) {
				wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '10' ));
			} else {
				wp_set_current_user($this->admin_id);
				CancellationHandler::cancel_booking($second, $this->admin_id, '', true);
				$this->assertSame('cancelled', $this->meta($second, '_mhmrentiva_status'));
			}

			wp_cache_delete($second, 'post_meta');
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second), $event);
		}
	}

	/** The order note's advice: delete the refund, enter it again on the line. */
	public function test_a_refund_entered_again_is_not_announced_twice(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$told   = array();
		add_filter('mhmrentiva_refund_notification_mode', static function ($mode, $booking_id) use (&$told) {
			$told[] = (int) $booking_id;
			return $mode;
		}, 10, 2);

		$refund = wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '50',
			'line_items' => array( $this->line_of($order, $first)->get_id() => array( 'qty' => 1, 'refund_total' => '40', 'refund_tax' => array() ) ),
		));
		$refund->delete(true);
		$this->refund_line($order, $first);

		$this->assertSame(array( $first ), $told);
		$this->assertSame((string) Money::toMinor('40'), $this->meta($first, '_mhmrentiva_refunded_amount'));
		$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
	}

	public function test_a_discount_line_cannot_explain_a_refund(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
		$fee    = new \WC_Order_Item_Fee();
		$fee->set_total('-20');
		$order->add_item($fee);
		$order->set_total('80');
		$order->save();

		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '50',
			'line_items' => array( $fee->get_id() => array( 'qty' => 0, 'refund_total' => '50', 'refund_tax' => array() ) ),
		));

		$this->assertSame(Money::toMinor('50'), PaymentState::unassignedRefund(wc_get_order($order->get_id())));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second));
	}

	/** WooCommerce does not hold a refund's amount against the lines it names. */
	public function test_lines_worth_more_than_the_refund_prove_nothing(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '10',
			'line_items' => array( $this->line_of($order, $first)->get_id() => array( 'qty' => 1, 'refund_total' => '40', 'refund_tax' => array() ) ),
		));

		$this->assertNotSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'));
		$this->assertSame('confirmed', $this->meta($first, '_mhmrentiva_status'), 'Only 10 of 40 came back.');
		$this->assertSame(Money::toMinor('10'), PaymentState::unassignedRefund(wc_get_order($order->get_id())));
		$this->assertSame(Money::toMinor('40'), PaymentState::forBooking($first)->ownRefundable());
		foreach (array( $first, $second ) as $id) {
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($id));
		}
	}

	/** A discount written as a fee is taken off the bookings' shares. */
	public function test_shares_never_add_up_to_more_than_was_paid(): void
	{
		foreach (array( 'fee', 'total only' ) as $discount) {
			$first  = $this->booking('40');
			$second = $this->booking('60');
			$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));
			if ('fee' === $discount) {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_total('-20');
				$order->add_item($fee);
			}
			$order->set_total('80');
			$order->save();

			$this->assertSame(Money::toMinor('32'), PaymentState::forBooking($first)->ownPaid(), $discount);
			$this->assertSame(Money::toMinor('48'), PaymentState::forBooking($second)->ownPaid(), $discount);

			// The share itself, entered on the line, settles the booking.
			wc_create_refund(array(
				'order_id'   => $order->get_id(),
				'amount'     => '32',
				'line_items' => array( $this->line_of($order, $first)->get_id() => array( 'qty' => 1, 'refund_total' => '32', 'refund_tax' => array() ) ),
			));
			$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'), $discount);
			$this->assertSame(Money::toMinor('48'), PaymentState::forBooking($second)->ownRefundable(), $discount);

			wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '48' ));
			$this->assertSame((string) Money::toMinor('32'), $this->meta($first, '_mhmrentiva_refunded_amount'), $discount);
			$this->assertSame((string) Money::toMinor('48'), $this->meta($second, '_mhmrentiva_refunded_amount'), $discount);
		}
	}

	/** An odd minor unit of the discount goes to one booking, not to none. */
	public function test_a_discount_is_shared_out_to_the_last_cent(): void
	{
		$ids   = array( $this->booking('10'), $this->booking('10'), $this->booking('10') );
		$order = $this->paid_order(array_map(static fn(int $id): array => array( $id, '10' ), $ids));
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_total('-10');
		$order->add_item($fee);
		$order->set_total('20');
		$order->save();

		$shares = array_map(static fn(int $id): int => PaymentState::forBooking($id)->ownPaid(), $ids);
		$this->assertSame(Money::toMinor('20'), array_sum($shares));
	}

	public function test_an_order_from_before_line_ids_still_records_its_refund(): void
	{
		$booking_id = $this->booking('60');
		$order      = $this->paid_order(array( array( 0, '40' ), array( $booking_id, '60' ) ), false);
		$items      = array_values($order->get_items());

		wc_create_refund(array(
			'order_id'   => $order->get_id(),
			'amount'     => '60',
			'line_items' => array( $items[1]->get_id() => array( 'qty' => 1, 'refund_total' => '60', 'refund_tax' => array() ) ),
		));

		$this->assertSame((string) Money::toMinor('60'), $this->meta($booking_id, '_mhmrentiva_refunded_amount'));
		$this->assertSame('partially_refunded', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	private function refund_box(int $booking_id): string
	{
		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));
		return (string) ob_get_clean();
	}

	public function test_the_customer_is_shown_the_share_not_the_order(): void
	{
		$customer = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$first    = $this->booking('40', $customer);
		$order    = $this->paid_order(array( array( $first, '40' ), array( $this->booking('60', $customer), '60' ) ));
		// WordPress 7.0 writes the currency sign as another entity than 7.1.
		$plain    = static fn(string $html): string => html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$share    = $plain(BookingTimeline::recorded_html(Money::toMinor('40'), $order->get_currency()));
		$whole    = $plain(BookingTimeline::recorded_html(Money::toMinor('100'), $order->get_currency()));

		$view = CancellationView::for_booking($first, $customer);
		$this->assertSame('open', $view['state']);
		$this->assertTrue($view['refund_manual'], 'The refund is made by hand.');

		$summary = AccountPaymentSummary::for_booking($first, 'confirmed');
		$this->assertSame(Money::toMinor('40'), $summary['paid_minor']);

		$shown = array(
			'cancel box'   => (string) $view['message_html'],
			'dialog'       => (string) $view['dialog_html'],
			'payment rows' => (string) wp_json_encode(BookingSummaryPage::paid_rows($first, array()), JSON_UNESCAPED_UNICODE),
			'progress'     => implode(' | ', array_column(BookingTimeline::for_booking($first), 'label')),
		);
		foreach ($shown as $where => $html) {
			$text = $plain(stripslashes($html));
			$this->assertStringContainsString($share, $text, $where);
			$this->assertStringNotContainsString($whole, $text, $where);
		}
	}
}
