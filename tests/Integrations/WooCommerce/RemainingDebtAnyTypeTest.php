<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Integrations\WooCommerce;

use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A booking whose remainder is collected online gets a remaining-payment order
 * for whatever its orders have not yet paid, whatever its payment type; a
 * booking collected at pickup keeps the deposit-only rule.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::get_or_create_remaining_order
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState::isUnattributable
 */
final class RemainingDebtAnyTypeTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	/** @var callable */
	private $no_transactions;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();

		// The booking lock opens a transaction; a nested START TRANSACTION would
		// commit the test's own. Removed in tearDown() before its ROLLBACK.
		$this->no_transactions = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->no_transactions);

		wc_load_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		remove_filter('query', $this->no_transactions);
		wc_clear_notices();
		parent::tearDown();
	}

	/** @param array<string, string> $meta */
	private function booking(string $policy, array $meta): int
	{
		$customer   = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));

		$meta += array(
			'_mhmrentiva_customer_user_id' => (string) $customer,
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_payment_status'   => 'paid',
		);
		foreach ($meta as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
		if (RemainingPolicy::ONLINE === $policy) {
			update_post_meta($booking_id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		}

		return $booking_id;
	}

	/**
	 * A paid order with one line per [booking id, total]. Line meta is written
	 * after payment so the order-status handler does not act on the fixture.
	 *
	 * @param array<int, array{0: int, 1: string}> $lines
	 */
	private function paid_order(array $lines, int $order_level_booking): \WC_Order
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
		$order->update_status('processing');
		foreach ($items as $pair) {
			$pair[0]->add_meta_data('_mhmrentiva_booking_id', $pair[1], true);
			$pair[0]->save();
		}
		$order->update_meta_data('_mhmrentiva_booking_id', $order_level_booking);
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function link_of(int $booking_id): int
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
	}

	/** Re-priced from 100 to 120 after a full payment of 100. */
	private function full_payment_with_debt(string $policy): int
	{
		$booking_id = $this->booking($policy, array(
			'_mhmrentiva_payment_type'     => 'full',
			'_mhmrentiva_total_price'      => '120',
			'_mhmrentiva_remaining_amount' => '20',
		));
		$order = $this->create_paid_order_for_booking($booking_id, '100');
		$this->assertGreaterThan(0, $order->get_id());

		return $booking_id;
	}

	public function test_full_payment_booking_with_debt_gets_a_remaining_order(): void
	{
		$booking_id = $this->full_payment_with_debt(RemainingPolicy::ONLINE);

		$order = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WC_Order::class, $order, is_wp_error($order) ? $order->get_error_message() : '');
		$this->assertSame(Money::toMinor('20'), Money::toMinor($order->get_total()));
		$this->assertSame($order->get_id(), $this->link_of($booking_id));
	}

	public function test_pickup_booking_keeps_deposit_only_rule(): void
	{
		$booking_id = $this->full_payment_with_debt(RemainingPolicy::PICKUP);

		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('mhmrentiva_no_remaining_amount', $result->get_error_code());
		$this->assertSame(0, $this->link_of($booking_id));
	}

	public function test_online_booking_paid_in_full_gets_no_remaining_order(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '20',
		));
		$this->create_paid_order_for_booking($booking_id, '100');

		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result, 'The orders already paid the total.');
		$this->assertSame('mhmrentiva_no_remaining_amount', $result->get_error_code());
	}

	public function test_unattributable_booking_gets_no_remaining_link(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, array( '_mhmrentiva_total_price' => '40' ));
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '40',
		));
		$shared = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());

		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('mhmrentiva_remaining_unattributable', $result->get_error_code());
		$this->assertSame('This booking was paid in an order that also contains other items, so its payments cannot be told apart. Refund or adjust that order in WooCommerce; a payment link cannot be sent for this booking.', $result->get_error_message());
		$this->assertSame(0, $this->link_of($booking_id));
	}

	public function test_shared_order_refund_of_other_booking_does_not_create_debt(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, array( '_mhmrentiva_total_price' => '40' ));
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '60',
			'_mhmrentiva_remaining_amount' => '0',
		));
		$shared = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());

		// The other booking's share comes back on the shared order.
		wc_create_refund(array(
			'order_id'       => $shared->get_id(),
			'amount'         => 40,
			'refund_payment' => false,
		));

		$state = PaymentState::forBooking($booking_id);
		$this->assertTrue($state->isUnattributable(), 'Its share of the order cannot be told apart.');

		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '40');
		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result, 'No debt figure drives an order for an unattributable booking.');
		$this->assertSame(0, $this->link_of($booking_id));
	}

	/**
	 * An online deposit booking: 500 paid, a link for 1000; then re-priced from
	 * 1500 to 1840 (1340 owed, a new link for 1340); then a late gateway return
	 * pays the old 1000 link.
	 *
	 * @return array{0: int, 1: \WC_Order, 2: \WC_Order}
	 */
	private function repriced_with_a_late_old_link_payment(): array
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '1500',
			'_mhmrentiva_deposit_amount'   => '500',
			'_mhmrentiva_remaining_amount' => '1000',
		));
		$this->create_paid_order_for_booking($booking_id, '500');

		$old = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);
		$this->assertInstanceOf(\WC_Order::class, $old);

		// The re-price, as BookingMeta writes it: the total and what is owed.
		update_post_meta($booking_id, '_mhmrentiva_total_price', '1840');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '1340');
		$new = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);
		$this->assertInstanceOf(\WC_Order::class, $new, is_wp_error($new) ? $new->get_error_message() : '');
		$this->assertNotSame($old->get_id(), $new->get_id());

		// A late gateway return on the order that is no longer the link.
		wc_get_order($old->get_id())->update_status('processing');

		return array( $booking_id, $old, $new );
	}

	public function test_online_off_link_order_counted_and_reported(): void
	{
		list( $booking_id, $old ) = $this->repriced_with_a_late_old_link_payment();

		wp_cache_delete($booking_id, 'post_meta');
		$flag = get_post_meta($booking_id, '_mhmrentiva_payment_mismatch', true);
		$this->assertIsArray($flag, 'Reported for a human, as before.');
		$this->assertSame('not_link', (string) ( $flag['reason'] ?? '' ));

		$this->assertContains($old->get_id(), PaymentState::forBooking($booking_id)->orders(), 'And counted: the money is the booking\'s.');
	}

	public function test_repriced_total_with_late_old_link_payment_gets_no_link(): void
	{
		list( $booking_id, , $new ) = $this->repriced_with_a_late_old_link_payment();

		// 1500 paid against 1840: 340 owed, while the stored remaining (and the
		// pending link) still ask 1340.
		$this->assertSame(Money::toMinor('1500'), PaymentState::forBooking($booking_id)->paidThroughOrders());

		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result, 'The 1340 link must not be handed out again.');
		$this->assertSame('mhmrentiva_remaining_records_mismatch', $result->get_error_code());
		$this->assertSame('The amount still due on this booking does not match its payment records. Check its orders in WooCommerce: cancel an unpaid order that is no longer needed, or refund a payment that should not count, then send a new link.', $result->get_error_message());
		$this->assertSame($new->get_id(), $this->link_of($booking_id), 'No new link either.');
	}

	public function test_mixed_currency_online_booking_gets_no_link(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '50',
		));
		$deposit = $this->create_paid_order_for_booking($booking_id, '30');
		$second  = $this->create_paid_order_for_booking($booking_id, '20');
		$deposit->set_currency('TRY');
		$deposit->save();
		$second->set_currency('EUR');
		$second->save();

		$this->assertTrue(PaymentState::forBooking($booking_id)->isMixedCurrency());

		$result = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame('mhmrentiva_remaining_records_mismatch', $result->get_error_code());
		$this->assertSame(0, $this->link_of($booking_id));
	}

	/** The deposit box an administrator sees on the booking's edit screen. */
	private function box(int $booking_id): string
	{
		wp_set_current_user((int) self::factory()->user->create(array( 'role' => 'administrator' )));
		wp_cache_delete($booking_id, 'post_meta');
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}

	public function test_metabox_shows_mismatch_reason_with_next_step(): void
	{
		list( $booking_id ) = $this->repriced_with_a_late_old_link_payment();

		$html = $this->box($booking_id);

		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $html);
		$this->assertStringContainsString(
			'The amount still due on this booking does not match its payment records. Check its orders in WooCommerce: cancel an unpaid order that is no longer needed, or refund a payment that should not count, then send a new link.',
			$html
		);
	}

	public function test_metabox_shows_unattributable_reason(): void
	{
		$other      = $this->booking(RemainingPolicy::PICKUP, array( '_mhmrentiva_total_price' => '40' ));
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '40',
		));
		$shared = $this->paid_order(array( array( $other, '40' ), array( $booking_id, '60' ) ), $booking_id);
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $shared->get_id());

		$html = $this->box($booking_id);

		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $html);
		$this->assertStringContainsString(
			'This booking was paid in an order that also contains other items, so its payments cannot be told apart. Refund or adjust that order in WooCommerce; a payment link cannot be sent for this booking.',
			$html
		);
	}

	public function test_metabox_shows_mixed_currency_reason(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '50',
		));
		$deposit = $this->create_paid_order_for_booking($booking_id, '30');
		$second  = $this->create_paid_order_for_booking($booking_id, '20');
		$deposit->set_currency('TRY');
		$deposit->save();
		$second->set_currency('EUR');
		$second->save();

		$html = $this->box($booking_id);

		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $html);
		$this->assertStringContainsString(
			'This booking was paid in more than one currency, so the amount still due cannot be worked out. Settle it in WooCommerce; a payment link cannot be sent for this booking.',
			$html
		);
	}

	public function test_metabox_says_nothing_when_nothing_is_due(): void
	{
		$booking_id = $this->booking(RemainingPolicy::ONLINE, array(
			'_mhmrentiva_payment_type'     => 'full',
			'_mhmrentiva_total_price'      => '100',
			'_mhmrentiva_remaining_amount' => '0',
		));
		$this->create_paid_order_for_booking($booking_id, '100');

		$html = $this->box($booking_id);

		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $html);
		$this->assertStringNotContainsString('No remaining amount due', $html);
	}
}
