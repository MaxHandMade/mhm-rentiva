<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Refunds;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\BookingRefundMetaBox;
use MHMRentiva\Admin\Frontend\Account\CancellationView;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\RefundValidator;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Tests\Support\SharedPaidOrderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayDouble;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayRegistration;
use WP_UnitTestCase;

/**
 * Two bookings paid in one order, one of them cancelled: its own share goes
 * back by itself, on its own order line, and nothing else moves. Whenever the
 * share cannot be told for certain, no money moves at all.
 *
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState
 * @covers \MHMRentiva\Admin\Payment\Refunds\Service
 * @covers \MHMRentiva\Admin\Payment\Refunds\RefundValidator
 */
final class OwnShareRefundTest extends WP_UnitTestCase
{
	use SharedPaidOrderFixtures;
	use WooCommerceFixtures;
	use WooCommerceRefundGatewayRegistration;

	private int $admin_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->register_refund_gateway_double();
	}

	public function tearDown(): void
	{
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		$this->unregister_refund_gateway_double();

		parent::tearDown();
	}

	/** The order was paid with a method that sends refunds itself. */
	private function by_card(\WC_Order $order): \WC_Order
	{
		$order->set_payment_method(WooCommerceRefundGatewayDouble::ID);
		$order->save();

		return $order;
	}

	/** @return array{0: int, 1: int, 2: \WC_Order} */
	private function pair(string $first = '40', string $second = '60', int $customer = 0): array
	{
		$a = $this->booking($first, $customer);
		$b = $this->booking($second, $customer);

		return array( $a, $b, $this->by_card($this->paid_order(array( array( $a, $first ), array( $b, $second ) ))) );
	}

	private function cancel(int $booking_id, string $surface = 'admin_deposit'): void
	{
		wp_set_current_user($this->admin_id);
		$result = CancellationHandler::cancel_booking($booking_id, $this->admin_id, '', true, false, $surface);
		$this->assertIsArray($result);
		$this->assertTrue($result['cancelled']);
	}

	private function assertUntouched(int $booking_id, string $paid, string $why = ''): void
	{
		$this->assertSame('confirmed', $this->meta($booking_id, '_mhmrentiva_status'), $why);
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'), $why);
		$this->assertSame('', RefundStatus::get($booking_id), $why);
		$this->assertSame(Money::toMinor($paid), PaymentState::forBooking($booking_id, true)->ownPaid(), $why);
		$this->assertSame(Money::toMinor($paid), PaymentState::forBooking($booking_id, true)->ownRefundable(), $why);
	}

	public function test_a_cancelled_booking_gets_its_own_share_back(): void
	{
		$customer = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		foreach (array( 'admin' => $this->admin_id, 'customer' => $customer ) as $who => $actor) {
			list( $first, $second, $order ) = $this->pair('40', '60', $customer);

			wp_set_current_user($actor);
			$result = CancellationHandler::cancel_booking($first, $actor, '', 'admin' === $who, false, 'admin' === $who ? 'admin_deposit' : 'customer_account');

			$this->assertIsArray($result, $who);
			$this->assertSame(array(), $result['problems'], $who);
			$this->assertSame(Money::toMinor('40'), $this->refunded($order), $who);
			$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($first), $who);
			$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'), $who);
			$this->assertSame('cancelled', $this->meta($first, '_mhmrentiva_status'), $who);
			$this->assertSame('processing', wc_get_order($order->get_id())->get_status(), $who);
			$this->assertUntouched($second, '60', $who);

			$refunds = wc_get_order($order->get_id())->get_refunds();
			$this->assertCount(1, $refunds, $who);
			$this->assertSame(array( $first => Money::toMinor('40') ), PaymentState::refundByBooking($order, $refunds[0]), $who . ': written on its own line.');
			$this->assertTrue($refunds[0]->get_refunded_payment(), $who);
			$this->assertSame(0, PaymentState::unassignedRefund(wc_get_order($order->get_id())), $who);
		}
	}

	public function test_a_share_paid_by_transfer_is_recorded_for_hand_transfer(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->paid_order(array( array( $first, '40' ), array( $second, '60' ) ));

		$this->cancel($first);

		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertSame(RefundStatus::MANUAL_PENDING, RefundStatus::get($first));
		$this->assertUntouched($second, '60');
	}

	/** The upper bound of a part is the share, never the order. */
	public function test_a_part_above_the_share_is_refused(): void
	{
		list( $first, $second, $order ) = $this->pair();

		$result = Service::process($first, Money::toMinor('41'), '', $this->admin_id, 'admin_deposit');

		$this->assertIsArray($result);
		$this->assertSame('0', $result['mhmrentiva_refund']);
		$this->assertSame(0, $this->refunded($order));
		$this->assertFalse(RefundValidator::validatePartialRefund($first, Money::toMinor('41'))['valid']);
		$this->assertSame(Money::toMinor('40'), RefundValidator::validateFullRefund($first)['amount']);

		$result = Service::process($first, Money::toMinor('15'), '', $this->admin_id, 'admin_deposit');
		$this->assertSame('1', $result['mhmrentiva_refund'], $result['mhmrentiva_refund_msg']);
		$this->assertSame(Money::toMinor('15'), $this->refunded($order));
		$this->assertSame(Money::toMinor('25'), PaymentState::forBooking($first, true)->ownRefundable());
		$this->assertUntouched($second, '60');
	}

	/** 22.00 with 10% and 8% inside, prices without tax, and a coupon already in the line. */
	public function test_each_tax_goes_back_with_its_line_to_the_last_cent(): void
	{
		foreach (array( 'whole' => null, 'part' => '7.77' ) as $case => $part) {
			$first  = $this->booking('22');
			$second = $this->booking('60');
			$order  = $this->paid_order(array( array( $first, '18.644068' ), array( $second, '60' ) ));
			$item   = $this->line_of($order, $first);
			$taxes  = array( 1 => '1.864407', 2 => '1.491525' );
			$item->set_subtotal('25');
			$item->set_taxes(array( 'total' => $taxes, 'subtotal' => $taxes ));
			$item->save();
			$order = $this->by_card(wc_get_order($order->get_id()));
			$order->set_total('82');
			$order->save();

			if (null !== $part) {
				$result = Service::process($first, Money::toMinor($part), '', $this->admin_id, 'admin_deposit');
				$this->assertSame('1', $result['mhmrentiva_refund'], $result['mhmrentiva_refund_msg']);
				$line = current(wc_get_order($order->get_id())->get_refunds()[0]->get_items());
				$this->assertSame(0, (int) $line->get_quantity(), 'A part gives no item back.');
				$this->assertSame(Money::toMinor($part), $this->refunded($order));
				$this->assertSame(Money::toMinor('22') - Money::toMinor($part), PaymentState::forBooking($first, true)->ownRefundable());
			}

			// The rest, as the deposit screen asks for it.
			$result = Service::process($first, PaymentState::forBooking($first, true)->ownRefundable(), '', $this->admin_id, 'admin_deposit');
			$this->assertSame('1', $result['mhmrentiva_refund'], $case . ': ' . $result['mhmrentiva_refund_msg']);

			$this->assertSame(Money::toMinor('22'), $this->refunded($order), $case);
			$this->assertSame('refunded', $this->meta($first, '_mhmrentiva_payment_status'), $case);
			$back = array( 'net' => 0, 1 => 0, 2 => 0 );
			foreach (wc_get_order($order->get_id())->get_refunds() as $refund) {
				$this->assertSame(0, PaymentState::unassignedRefund(wc_get_order($order->get_id())));
				foreach ($refund->get_items() as $line) {
					$back['net'] -= Money::toMinor($line->get_total());
					foreach ($line->get_taxes()['total'] as $rate => $tax) {
						$back[ $rate ] -= Money::toMinor($tax);
					}
				}
			}
			$this->assertSame(Money::toMinor('22'), array_sum($back), $case);
			$this->assertEqualsWithDelta(Money::toMinor('18.64'), $back['net'], 1, $case);
			$this->assertEqualsWithDelta(Money::toMinor('1.86'), $back[1], 1, $case);
			$this->assertEqualsWithDelta(Money::toMinor('1.49'), $back[2], 1, $case);
			$this->assertUntouched($second, '60', $case);
		}
	}

	public function test_a_booking_beside_another_product_gets_only_its_own_line(): void
	{
		$first = $this->booking('40');
		$order = $this->by_card($this->paid_order(array( array( $first, '40' ), array( 0, '25' ) )));

		$this->cancel($first);

		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertSame('processing', wc_get_order($order->get_id())->get_status());
	}

	/** A fee added on top and the shipping are nobody's share: they stay. */
	public function test_fees_and_shipping_stay_on_the_order(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$fee = new \WC_Order_Item_Fee();
		$fee->set_total('5');
		$order->add_item($fee);
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_total('7');
		$order->add_item($shipping);
		$order->set_total('112');
		$order->save();

		$this->cancel($first);
		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertUntouched($second, '60');

		$this->cancel($second);
		$this->assertSame(Money::toMinor('100'), $this->refunded($order));
	}

	public function test_the_other_booking_cancelled_later_empties_the_order(): void
	{
		list( $first, $second, $order ) = $this->pair();
		foreach (array( $first, $second ) as $id) {
			update_post_meta($id, '_mhmrentiva_contact_email', $id . '@example.test');
		}
		$told = array();
		add_action('mhmrentiva_email_sent', static function ($key, $to, $ok, $subject, $context) use (&$told): void {
			if ('refund_customer' === $key) {
				$told[] = array( $context['booking']['id'], $context['amount'] );
			}
		}, 10, 5);

		$this->cancel($first);
		$this->cancel($second);

		$this->assertSame(Money::toMinor('100'), $this->refunded($order));
		$this->assertSame('refunded', wc_get_order($order->get_id())->get_status());
		$this->assertSame(array( $first, $second ), array_column($told, 0), 'One mail for each booking, about its own money.');
		foreach (array( $first => '40', $second => '60' ) as $id => $amount) {
			$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($id));
			$this->assertSame((string) Money::toMinor($amount), $this->meta($id, '_mhmrentiva_refunded_amount'));
		}
	}

	/** The deposit in a shared order, the remainder in an order of its own. */
	private function deposit_and_remainder(int $booking_id, int $other): array
	{
		$deposit   = $this->by_card($this->paid_order(array( array( $booking_id, '30' ), array( $other, '60' ) )));
		$remainder = $this->by_card($this->paid_order(array( array( $booking_id, '70' ) )));
		$remainder->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remainder->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $remainder->get_id());

		return array( $deposit, $remainder );
	}

	public function test_a_deposit_and_a_remainder_go_back_from_their_own_orders(): void
	{
		$booking_id = $this->booking('100');
		$other      = $this->booking('60');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $other);

		$this->cancel($booking_id);

		$this->assertSame(Money::toMinor('30'), $this->refunded($deposit));
		$this->assertSame(Money::toMinor('70'), $this->refunded($remainder));
		$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($booking_id));
		$this->assertUntouched($other, '60');
	}

	/**
	 * Every shape whose share is not certain: the booking is put up for review
	 * as before, and no money moves.
	 */
	public function test_money_stays_when_the_share_is_not_certain(): void
	{
		$cases = array(
			'no line of its own'       => static function (\WC_Order $order, int $first): void {
				foreach ($order->get_items() as $item) {
					if ($first === (int) $item->get_meta('_mhmrentiva_booking_id', true)) {
						$item->delete_meta_data('_mhmrentiva_booking_id');
						$item->save();
					}
				}
			},
			'a refund without a line'  => static function (\WC_Order $order): void {
				wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '10' ));
			},
			'a cent without a line'    => static function (\WC_Order $order): void {
				wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '0.02' ));
			},
			'a discount fee'           => static function (\WC_Order $order): void {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_total('-20');
				$order->add_item($fee);
				$order->set_total('80');
				$order->save();
			},
			'a discount on the total'  => static function (\WC_Order $order): void {
				$order->set_total('80');
				$order->save();
			},
			'a discount a fee hides'   => static function (\WC_Order $order): void {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_total('20');
				$order->add_item($fee);
				$order->save();
			},
			'collected online'         => static function (\WC_Order $order, int $first): void {
				update_post_meta($first, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
			},
			'an extension says no'     => static function (): void {
				add_filter('mhmrentiva_own_share_refund_refusal', static fn(): string => 'several_vendors');
			},
		);

		foreach ($cases as $why => $spoil) {
			remove_all_filters('mhmrentiva_own_share_refund_refusal');
			list( $first, $second, $order ) = $this->pair();
			$spoil($order, $first);
			$before = $this->refunded($order);

			$this->assertNotSame('', PaymentState::forBooking($first, true)->ownShareRefusal(), $why);
			$this->cancel($first);

			$this->assertSame($before, $this->refunded($order), $why);
			$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first), $why);
			$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'), $why);
		}
		remove_all_filters('mhmrentiva_own_share_refund_refusal');
	}

	/** One order of two that cannot be told: the certain one stays too. */
	public function test_one_uncertain_order_holds_back_the_other(): void
	{
		$booking_id = $this->booking('100');
		$other      = $this->booking('60');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $other);
		wc_create_refund(array( 'order_id' => $deposit->get_id(), 'amount' => '10' ));

		$this->cancel($booking_id);

		$this->assertSame(Money::toMinor('10'), $this->refunded($deposit));
		$this->assertSame(0, $this->refunded($remainder));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
	}

	public function test_two_currencies_still_go_to_review(): void
	{
		$booking_id = $this->booking('100');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $this->booking('60'));
		$remainder->set_currency('GBP' === $deposit->get_currency() ? 'USD' : 'GBP');
		$remainder->save();

		$this->cancel($booking_id);

		$this->assertSame(0, $this->refunded($deposit) + $this->refunded($remainder));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
	}

	/**
	 * The money of a booking in review may have been given back by hand
	 * already. Only the buttons that ask for the refund itself may start it.
	 */
	public function test_a_booking_in_review_is_refunded_by_the_operator_alone(): void
	{
		foreach (array( 'customer_account' => false, 'admin_deposit' => false, 'review_action' => true ) as $surface => $refunds) {
			list( $first, $second, $order ) = $this->pair();
			$this->assertTrue(RefundLock::acquire($first));
			RefundStatus::transition($first, RefundStatus::NEEDS_REVIEW);
			RefundLock::release($first);

			$this->cancel($first, $surface);

			$this->assertSame($refunds ? Money::toMinor('40') : 0, $this->refunded($order), $surface);
			$this->assertSame($refunds ? RefundStatus::COMPLETED : RefundStatus::NEEDS_REVIEW, RefundStatus::get($first), $surface);
			$this->assertUntouched($second, '60', $surface);

			if (! $refunds) {
				$this->assertTrue(BookingDepositMetaBox::can_refund_from_deposit_screen($first), $surface);
				$result = Service::process($first, Money::toMinor('40'), '', $this->admin_id, 'admin_deposit');
				$this->assertSame('1', $result['mhmrentiva_refund'] ?? '', $surface);
				$this->assertSame(Money::toMinor('40'), $this->refunded($order), $surface);
			}
		}
	}

	public function test_a_refused_card_refund_leaves_the_other_booking_alone(): void
	{
		list( $first, $second, $order ) = $this->pair();
		WooCommerceRefundGatewayDouble::$results = array( false );

		$this->cancel($first);

		$this->assertSame(0, $this->refunded($order));
		$this->assertSame(RefundStatus::FAILED, RefundStatus::get($first));
		$this->assertUntouched($second, '60');

		// The operator tries again from the booking.
		$this->assertTrue(BookingDepositMetaBox::can_refund_from_deposit_screen($first));
		$result = Service::process($first, Money::toMinor('40'), '', $this->admin_id, 'admin_deposit');
		$this->assertSame('1', $result['mhmrentiva_refund']);
		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
	}

	/** The order changed after the decision and before the money: nothing moves on either order. */
	public function test_the_share_is_read_again_before_the_money_moves(): void
	{
		$booking_id = $this->booking('100');
		$other      = $this->booking('60');
		list( $deposit, $remainder ) = $this->deposit_and_remainder($booking_id, $other);
		add_action('mhmrentiva_refund_status_changed', static function ($id, $to) use ($booking_id, $deposit): void {
			if ($booking_id === (int) $id && RefundStatus::PENDING === $to) {
				wc_create_refund(array( 'order_id' => $deposit->get_id(), 'amount' => '15' ));
			}
		}, 10, 2);

		$result = Service::processFullRefund($booking_id, '', $this->admin_id, 'admin_deposit');

		$this->assertSame('0', $result['mhmrentiva_refund']);
		$this->assertSame(Money::toMinor('15'), $this->refunded($deposit));
		$this->assertSame(0, $this->refunded($remainder));
		$this->assertSame(RefundStatus::FAILED, RefundStatus::get($booking_id));
		$this->assertSame('confirmed', $this->meta($other, '_mhmrentiva_status'));
	}

	/** An extension asks for the same refund while WooCommerce is still writing it. */
	public function test_a_refund_asked_again_from_inside_moves_the_share_once(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$inner = null;
		$hook  = function () use (&$hook, &$inner, $first): void {
			remove_action('woocommerce_create_refund', $hook);
			$inner = Service::processFullRefund($first, '', $this->admin_id, 'admin_deposit');
		};
		add_action('woocommerce_create_refund', $hook);

		$this->cancel($first);

		$this->assertSame('0', $inner['mhmrentiva_refund'] ?? '', 'The inner call is refused.');
		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($first));
		$this->assertUntouched($second, '60');
	}

	/** WooCommerce hands back a refund it could not save: no money moved. */
	public function test_a_refund_woocommerce_could_not_save_is_no_refund(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$fail = static function (): void {
			throw new \Exception('disk full');
		};
		add_action('woocommerce_before_order_refund_object_save', $fail);

		$this->cancel($first);
		remove_action('woocommerce_before_order_refund_object_save', $fail);

		$this->assertSame(0, $this->refunded($order));
		$this->assertSame(RefundStatus::FAILED, RefundStatus::get($first));
		$this->assertUntouched($second, '60');
	}

	/** The card was refunded, then a listener threw and WooCommerce deleted the record. */
	public function test_money_sent_without_a_record_is_not_sent_again(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$fail = static function (): void {
			throw new \Exception('mail server down');
		};
		add_action('woocommerce_order_partially_refunded', $fail);
		$this->cancel($first);
		remove_action('woocommerce_order_partially_refunded', $fail);

		$this->assertSame(0, $this->refunded($order), 'PREMISE: WooCommerce kept no record.');
		$this->assertSame($first . ':' . Money::toMinor('40'), (string) wc_get_order($order->get_id())->get_meta(PaymentState::META_SENT_UNRECORDED, true));
		$this->assertNotEmpty(preg_grep('/Do not refund it again/', $this->notes($order)));
		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($first));
		$box = $this->refund_box($first);
		$this->assertStringContainsString('The refund was sent, but the order has no record of it', $box);
		$this->assertStringContainsString('Do not refund it again', $box);
		$this->assertStringNotContainsString('It can be refunded from the WooCommerce order screen', $box);

		$again = Service::processFullRefund($first, '', $this->admin_id, 'admin_deposit');
		$this->assertWPError($again);
		$this->assertStringContainsString('Do not refund it again', $again->get_error_message());
		$this->assertStringNotContainsString('by hand from the order', $again->get_error_message());
		$this->cancel($second);
		$this->assertSame(0, $this->refunded($order), 'The order holds less than it says: the other share waits too.');
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($second));
	}

	/**
	 * WooCommerce 11.5 keeps the record of a refund whose payment was sent and
	 * says so itself: nobody is asked to write it a second time.
	 */
	public function test_money_sent_with_a_record_kept_asks_for_no_second_one(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$fail = static function (): void {
			throw new \Exception('Do not refund again.');
		};
		add_action('woocommerce_order_partially_refunded', $fail);
		add_filter('woocommerce_pre_delete_order_refund', '__return_false');
		$this->cancel($first);
		remove_filter('woocommerce_pre_delete_order_refund', '__return_false');
		remove_action('woocommerce_order_partially_refunded', $fail);

		$this->assertSame(Money::toMinor('40'), $this->refunded($order), 'PREMISE: the record was kept.');
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(PaymentState::META_SENT_UNRECORDED, true));
		$this->assertEmpty(preg_grep('/record it by hand/', $this->notes($order)));
		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($first));

		$this->cancel($second);
		$this->assertSame(Money::toMinor('100'), $this->refunded($order), 'The other share is free to go back.');
	}

	/** The save after the payment threw too: the money had left all the same. */
	public function test_money_sent_is_known_before_its_record_is_saved(): void
	{
		list( $first, , $order ) = $this->pair();
		$unsaved = static function ($refund): void {
			if ($refund->get_refunded_payment()) {
				throw new \Exception('disk full');
			}
		};
		$fail    = static function (): void {
			throw new \Exception('mail server down');
		};
		add_action('woocommerce_before_order_refund_object_save', $unsaved);
		add_action('woocommerce_order_partially_refunded', $fail);
		$this->cancel($first);
		remove_action('woocommerce_before_order_refund_object_save', $unsaved);
		remove_action('woocommerce_order_partially_refunded', $fail);

		$this->assertSame(0, $this->refunded($order), 'PREMISE: WooCommerce kept no record.');
		$this->assertWPError(Service::processFullRefund($first, '', $this->admin_id, 'admin_deposit'));
	}

	/**
	 * The same loss on an order that holds this booking alone: nothing is sent
	 * a second time, whoever asks, until the refund is written on the order.
	 *
	 * @dataProvider orders_of_its_own
	 */
	public function test_money_sent_from_an_order_of_its_own_is_not_sent_again(bool $part_back_before, string $hook): void
	{
		$booking = $this->booking('40');
		$order   = $this->by_card($this->paid_order(array( array( $booking, '40' ) )));
		$due     = '40';
		if ($part_back_before) {
			wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '15' ));
			$due = '25';
		}
		$had  = $this->refunded($order);
		$fail = static function (): void {
			throw new \Exception('mail server down');
		};
		add_action($hook, $fail);
		$this->cancel($booking);
		remove_action($hook, $fail);

		$this->assertSame($had, $this->refunded($order), 'PREMISE: WooCommerce kept no record.');
		$this->assertSame($booking . ':' . Money::toMinor('40') . ':order', (string) wc_get_order($order->get_id())->get_meta(PaymentState::META_SENT_UNRECORDED, true));
		$this->assertNotEmpty(preg_grep('/Do not refund it again/', $this->notes($order)));
		$this->assertTrue(PaymentState::forBooking($booking, true)->refundSentUnrecorded());
		$this->assertFalse(BookingDepositMetaBox::refund_button_shows($booking));
		$this->assertStringContainsString('Do not refund it again', $this->refund_box($booking));

		WooCommerceRefundGatewayDouble::$asked = 0;
		foreach (array(
			'in full'   => Service::processFullRefund($booking, '', $this->admin_id, 'admin_deposit'),
			'in part'   => Service::process($booking, Money::toMinor('10'), '', $this->admin_id, 'admin_deposit'),
			'one order' => Service::processOrder($booking, $order->get_id(), Money::toMinor('10'), '', $this->admin_id, 'admin_deposit'),
		) as $how => $result) {
			$this->assertIsArray($result, $how);
			$this->assertSame('0', $result['mhmrentiva_refund'], $how);
			$this->assertMatchesRegularExpression('woocommerce_order_refunded' === $hook ? '/Already fully refunded|Do not refund it again/' : '/Do not refund it again/', $result['mhmrentiva_refund_msg'], $how);
		}
		$this->assertSame(0, WooCommerceRefundGatewayDouble::$asked, 'Nothing was sent a second time.');
		$this->assertSame($had, $this->refunded($order));

		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => $due ));
		$this->assertFalse(PaymentState::forBooking($booking, true)->refundSentUnrecorded());
		$this->assertStringNotContainsString('Do not refund it again', $this->refund_box($booking));
	}

	/** @return array<string, array{0: bool, 1: string}> */
	public function orders_of_its_own(): array
	{
		return array(
			'nothing back before'             => array( false, 'woocommerce_order_fully_refunded' ),
			'a part back before'              => array( true, 'woocommerce_order_fully_refunded' ),
			'the order already says refunded' => array( false, 'woocommerce_order_refunded' ),
		);
	}

	/**
	 * What the mark counts does not change with the order's lines: a line taken
	 * off, or added, must not let another booking's refund stand for this one's.
	 */
	public function test_a_mark_survives_a_change_of_the_lines(): void
	{
		$fail = static function (): void {
			throw new \Exception('mail server down');
		};

		list( $first, $second, $order ) = $this->pair();
		$this->refund_line($order, $second);
		add_action('woocommerce_order_fully_refunded', $fail);
		$this->cancel($first);
		remove_action('woocommerce_order_fully_refunded', $fail);
		$this->assertTrue(PaymentState::forBooking($first, true)->refundSentUnrecorded(), 'PREMISE: marked.');
		$order = wc_get_order($order->get_id());
		$order->remove_item($this->line_of($order, $second)->get_id());
		$order->save();
		$this->assertFalse(PaymentState::forBooking($first, true)->sharesAnOrder(), 'PREMISE: an order of its own now.');
		$this->assertTrue(PaymentState::forBooking($first, true)->refundSentUnrecorded());

		$alone = $this->booking('40');
		$order = $this->by_card($this->paid_order(array( array( $alone, '40' ) )));
		add_action('woocommerce_order_fully_refunded', $fail);
		$this->cancel($alone);
		remove_action('woocommerce_order_fully_refunded', $fail);
		$item = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product());
		$item->set_total('60');
		$item->add_meta_data('_mhmrentiva_booking_id', $this->booking('60'), true);
		$order = wc_get_order($order->get_id());
		$order->add_item($item);
		$order->set_total('100');
		$order->save();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '60' ));
		$this->assertTrue(PaymentState::forBooking($alone, true)->sharesAnOrder(), 'PREMISE: shared now.');
		$this->assertTrue(PaymentState::forBooking($alone, true)->refundSentUnrecorded());
	}

	/** The order cannot be read again right after the loss: the mark is written all the same. */
	public function test_the_mark_does_not_wait_for_a_second_read_of_the_order(): void
	{
		$booking = $this->booking('40');
		$order   = $this->by_card($this->paid_order(array( array( $booking, '40' ) )));
		$hide    = static fn(): bool => false;
		$fail    = static function () use ($hide): void {
			add_filter('woocommerce_order_class', $hide);
			throw new \Exception('database has gone away');
		};
		$back    = static function () use ($hide): void {
			remove_filter('woocommerce_order_class', $hide);
		};
		add_action('woocommerce_order_fully_refunded', $fail);
		add_action('mhmrentiva_refund_status_changed', $back);
		$this->cancel($booking);
		remove_action('woocommerce_order_fully_refunded', $fail);
		$back();

		$this->assertTrue(PaymentState::forBooking($booking, true)->refundSentUnrecorded());
	}

	/** The deposit's order lost its record: the remainder's order waits for it as well. */
	public function test_money_sent_from_the_deposit_holds_the_remainder_back(): void
	{
		$booking   = $this->booking('40');
		$deposit   = $this->by_card($this->paid_order(array( array( $booking, '10' ) )));
		$remainder = $this->by_card($this->paid_order(array( array( $booking, '30' ) )));
		$remainder->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remainder->save();
		update_post_meta($booking, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking, '_mhmrentiva_remaining_order_id', $remainder->get_id());
		$this->assertSame(Money::toMinor('40'), PaymentState::forBooking($booking, true)->ownRefundable(), 'PREMISE: both orders are its own.');

		$fail = static function (): void {
			throw new \Exception('mail server down');
		};
		add_action('woocommerce_order_fully_refunded', $fail);
		$this->cancel($booking);
		remove_action('woocommerce_order_fully_refunded', $fail);
		$this->assertSame(0, $this->refunded($deposit) + $this->refunded($remainder), 'PREMISE: WooCommerce kept no record.');

		WooCommerceRefundGatewayDouble::$asked = 0;
		$result = Service::processFullRefund($booking, '', $this->admin_id, 'admin_deposit');
		$this->assertStringContainsString('Do not refund it again', $result['mhmrentiva_refund_msg']);
		$this->assertSame(0, WooCommerceRefundGatewayDouble::$asked);
		$this->assertSame(0, $this->refunded($deposit) + $this->refunded($remainder));
	}

	/** The deposit went back, the remainder was sent without a record: the screen does not say the rest stayed. */
	public function test_a_remainder_sent_without_a_record_is_not_called_unsent(): void
	{
		$booking   = $this->booking('40');
		$deposit   = $this->by_card($this->paid_order(array( array( $booking, '10' ) )));
		$remainder = $this->by_card($this->paid_order(array( array( $booking, '30' ) )));
		$remainder->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$remainder->save();
		update_post_meta($booking, '_mhmrentiva_woocommerce_order_id', $deposit->get_id());
		update_post_meta($booking, '_mhmrentiva_remaining_order_id', $remainder->get_id());

		$fail = static function ($order_id) use ($remainder): void {
			if ((int) $order_id === $remainder->get_id()) {
				throw new \Exception('mail server down');
			}
		};
		add_action('woocommerce_order_fully_refunded', $fail);
		$this->cancel($booking);
		remove_action('woocommerce_order_fully_refunded', $fail);
		$this->assertSame(RefundStatus::PARTIAL_FAILURE, RefundStatus::get($booking), 'PREMISE: one of the two is recorded.');
		$this->assertTrue(PaymentState::forBooking($booking, true)->refundSentUnrecorded(), 'PREMISE: the other was sent.');

		$box = $this->refund_box($booking);
		$this->assertStringContainsString('The refund was sent, but the order has no record of it', $box);
		$this->assertStringNotContainsString('the rest did not go back', $box);
	}

	/** Staff wrote the missing refund on its line, as the note asks: the order is whole again. */
	public function test_a_refund_written_by_hand_frees_the_other_share(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$fail = static function (): void {
			throw new \Exception('mail server down');
		};
		add_action('woocommerce_order_partially_refunded', $fail);
		$this->cancel($first);
		remove_action('woocommerce_order_partially_refunded', $fail);

		$order = wc_get_order($order->get_id());
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '40',
				'line_items' => array( array_key_first($order->get_items()) => array( 'qty' => 1, 'refund_total' => '40' ) ),
			)
		);
		$box = $this->refund_box($first);
		$this->assertStringContainsString('The payment of this booking was refunded', $box);
		$this->assertStringNotContainsString('nothing went back', $box);
		$this->cancel($second);

		$this->assertSame(Money::toMinor('100'), $this->refunded($order));
		$this->assertSame(RefundStatus::COMPLETED, RefundStatus::get($second));
	}

	/** An extension repeats the request as soon as the refund is marked as started. */
	public function test_a_refund_repeated_at_its_start_moves_once(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$inner = null;
		$hook  = function () use (&$hook, &$inner, $first): void {
			remove_action('mhmrentiva_refund_status_changed', $hook);
			$inner = Service::process($first, Money::toMinor('15'), '', $this->admin_id, 'admin_deposit');
		};
		add_action('mhmrentiva_refund_status_changed', $hook);

		Service::process($first, Money::toMinor('15'), '', $this->admin_id, 'admin_deposit');

		$this->assertSame('0', $inner['mhmrentiva_refund'] ?? '', 'The inner call is refused.');
		$this->assertSame(Money::toMinor('15'), $this->refunded($order));
		$this->assertUntouched($second, '60');
	}

	/** Another booking of the order got its money while this one's refund failed. */
	public function test_another_refund_inside_is_not_taken_for_this_one(): void
	{
		list( $first, , $order ) = $this->pair();
		$lines = array_keys($order->get_items());
		$hook  = function ($refund, $args) use (&$hook, $order, $lines): void {
			remove_action('woocommerce_create_refund', $hook);
			wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => '60',
					'refund_payment' => true,
					'line_items'     => array( $lines[1] => array( 'qty' => 1, 'refund_total' => '60' ) ),
				)
			);
			throw new \Exception('refused');
		};
		add_action('woocommerce_create_refund', $hook, 10, 2);

		$this->cancel($first);

		// WooCommerce cached the sum while the refund it then deleted was still there.
		wp_cache_flush();
		$this->assertCount(1, wc_get_order($order->get_id())->get_refunds(), 'PREMISE: only the other booking was refunded.');
		$this->assertSame(Money::toMinor('60'), $this->refunded($order));
		$this->assertSame('', (string) wc_get_order($order->get_id())->get_meta(PaymentState::META_SENT_UNRECORDED, true));
	}

	/** Another request refunded the order after this one had read its refunds. */
	public function test_a_refund_of_another_request_is_seen(): void
	{
		list( $first, $second, $order ) = $this->pair();
		$prefix = \WC_Cache_Helper::get_cache_prefix('orders');
		$stale  = array();
		$loaded = wc_get_order($order->get_id());
		$loaded->get_refunds();
		$loaded->get_total_refunded();
		foreach (array( 'refund_ids', 'total_refunded' ) as $key) {
			$stale[ $prefix . $key . $order->get_id() ] = wp_cache_get($prefix . $key . $order->get_id(), 'orders');
		}
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '40' ));
		foreach ($stale as $key => $value) {
			$this->assertNotFalse($value, 'PREMISE: WooCommerce caches it.');
			wp_cache_set($key, $value, 'orders');
		}

		$this->cancel($first);

		wp_cache_flush();
		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($first));
		$this->assertSame('confirmed', $this->meta($second, '_mhmrentiva_status'));
	}

	/** Closed with "no refund is due": the share may have been given back by hand. */
	public function test_a_closed_review_offers_no_refund_button(): void
	{
		list( $first, , $order ) = $this->pair();
		$this->share_not_certain();
		$this->cancel($first);
		remove_all_filters('mhmrentiva_own_share_refund_refusal');
		$this->assertTrue(BookingDepositMetaBox::can_refund_from_deposit_screen($first), 'PREMISE: an open review offers it.');

		$this->assertTrue(RefundLock::acquire($first));
		$this->assertTrue(RefundStatus::transition($first, RefundStatus::NOT_REQUIRED, array( 'surface' => 'admin_deposit' )));
		RefundLock::release($first);

		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($first));
		$this->assertStringNotContainsString('id="process-refund"', $this->refund_box($first));

		// A request that read the open review before another one closed it.
		$result = Service::process($first, Money::toMinor('40'), '', $this->admin_id, 'admin_deposit');
		$this->assertSame('0', $result['mhmrentiva_refund'] ?? '');
		$this->assertStringContainsString(RefundStatus::NOT_REQUIRED, (string) ($result['mhmrentiva_refund_msg'] ?? ''));
		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($first));
		$this->assertSame(0, $this->refunded($order));
	}

	/** A booking on two lines gets both back; a fee stays, and the order says so. */
	public function test_every_line_of_the_booking_goes_back_and_the_fee_stays(): void
	{
		$first  = $this->booking('40');
		$second = $this->booking('60');
		$order  = $this->by_card($this->paid_order(array( array( $first, '30' ), array( $first, '10' ), array( $second, '60' ) )));
		$fee    = new \WC_Order_Item_Fee();
		$fee->set_name('Delivery');
		$fee->set_total('12');
		$order->add_item($fee);
		$order->set_total('112');
		$order->save();

		$this->cancel($first);

		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertCount(2, wc_get_order($order->get_id())->get_refunds()[0]->get_items());
		$this->assertNotEmpty(preg_grep('/fees and shipping of the order \\(.*12.*\\) were not refunded/', $this->notes($order)));
		$this->assertUntouched($second, '60');
	}

	/** @return string[] */
	private function notes(\WC_Order $order): array
	{
		return array_map(static fn(object $note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() )));
	}

	/** Its line was refunded by hand before the cancellation: nothing is owed any more. */
	public function test_a_share_already_back_opens_no_review(): void
	{
		list( $first, $second, $order ) = $this->pair();
		update_post_meta($first, '_mhmrentiva_status', 'in_progress');
		$this->refund_line($order, $first);
		update_post_meta($first, '_mhmrentiva_status', 'confirmed');

		$this->cancel($first);

		$this->assertSame(Money::toMinor('40'), $this->refunded($order));
		$this->assertSame(RefundStatus::COMPLETED_EXTERNALLY, RefundStatus::get($first));
		$this->assertUntouched($second, '60');
	}

	public function test_the_screens_say_what_will_happen(): void
	{
		$customer = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		list( $first, , $order ) = $this->pair('40', '60', $customer);

		$this->assertFalse(CancellationView::for_booking($first, $customer)['refund_manual'], 'Refunded by itself.');

		add_filter('mhmrentiva_own_share_refund_refusal', static fn(): string => 'several_vendors');
		$this->assertTrue(CancellationView::for_booking($first, $customer)['refund_manual'], 'By hand.');
		$this->cancel($first);
		$this->assertFalse(BookingDepositMetaBox::can_refund_from_deposit_screen($first));
		$this->assertStringContainsString('only the line of this booking: 40', $this->refund_box($first));

		// The obstacle is gone: the box offers the button and names the amount.
		remove_all_filters('mhmrentiva_own_share_refund_refusal');
		$box = $this->refund_box($first);
		$this->assertStringContainsString('id="process-refund"', $box);
		$this->assertStringContainsString('40', $box);
		$this->assertStringContainsString('already given this money back by hand', $box);
		$this->assertStringNotContainsString('only the line of this booking', $box);
		$this->assertSame(0, $this->refunded($order));
	}

	private function refund_box(int $booking_id): string
	{
		wp_cache_delete($booking_id, 'post_meta');
		ob_start();
		BookingRefundMetaBox::render(get_post($booking_id));

		return (string) ob_get_clean();
	}
}
