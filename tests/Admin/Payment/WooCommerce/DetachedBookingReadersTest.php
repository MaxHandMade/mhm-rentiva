<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\PaymentMethodLabel;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\Privacy\BookingAnonymizer;
use MHMRentiva\Admin\Privacy\BookingMatcher;
use MHMRentiva\Core\Repository\BookingEnricher;
use MHMRentiva\Tests\Support\SharedUnpaidOrderFixtures;
use WP_UnitTestCase;

/**
 * A booking taken off an unpaid order: who still finds that order (the number
 * and the name people know) and who must not (money and status).
 *
 * @covers \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id
 */
final class DetachedBookingReadersTest extends WP_UnitTestCase
{
	use SharedUnpaidOrderFixtures;

	private int $booking_id;

	private \WC_Order $order;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		add_action('mhmrentiva_booking_status_changed', array( WooCommerceBridge::class, 'sync_completed_to_wc' ), 10, 3);
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		$this->nest_transactions();

		$this->booking_id = $this->unpaid_booking('1000', array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_deposit_amount'   => '200',
			'_mhmrentiva_remaining_amount' => '800',
		));
		$this->order      = $this->unpaid_order(array( array( $this->booking_id, '200' ), array( $this->unpaid_booking('1500'), '1500' ) ));
		$this->order->set_billing_first_name('Ayşe');
		$this->order->set_billing_last_name('Demir');
		$this->order->set_billing_email('ayse@example.test');
		$this->order->set_payment_method('bacs');
		$this->order->set_payment_method_title('Direct bank transfer');
		$this->order->save();
	}

	public function tearDown(): void
	{
		$this->unnest_transactions();
		parent::tearDown();
	}

	private function detach(): void
	{
		$this->assertTrue(Status::update_status($this->booking_id, Status::CANCELLED));
		$this->assertSame(0, BookingQueryHelper::resolve_wc_order_id($this->booking_id));
	}

	public function test_the_number_people_know_stays_the_same(): void
	{
		$before = mhmrentiva_get_display_id($this->booking_id);
		$this->assertSame($this->order->get_id(), $before);

		$this->detach();

		$this->assertSame($before, mhmrentiva_get_display_id($this->booking_id));
		$this->assertSame($before, BookingQueryHelper::reference_order_id($this->booking_id));
	}

	public function test_an_order_it_is_on_now_comes_first(): void
	{
		$this->detach();
		update_post_meta($this->booking_id, '_mhmrentiva_woocommerce_order_id', 987654);

		$this->assertSame(987654, BookingQueryHelper::reference_order_id($this->booking_id));
	}

	public function test_money_does_not_follow_the_old_number(): void
	{
		$this->detach();
		$order = $this->stored_order($this->order->get_id());
		$order->payment_complete();

		$this->assertSame(array(), PaymentState::forBooking($this->booking_id, true)->orders());
		$this->assertSame(0, PaymentState::forBooking($this->booking_id, true)->paid());
	}

	public function test_a_guest_known_only_from_the_order_keeps_name_and_email(): void
	{
		$this->detach();

		$info = BookingQueryHelper::getBookingCustomerInfo($this->booking_id);
		$this->assertSame('Ayşe', $info['first_name']);
		$this->assertSame('ayse@example.test', $info['email']);

		$rows = array( array( 'id' => $this->booking_id, 'customer_name' => '' ) );
		BookingEnricher::enrich_customer_info($rows);
		$this->assertSame('Ayşe Demir', $rows[0]['customer_name']);

		$this->assertSame('Direct bank transfer', PaymentMethodLabel::for_booking($this->booking_id)['label']);
	}

	public function test_a_reopened_booking_keeps_its_amounts_and_stays_off_the_order(): void
	{
		$this->detach();
		$this->assertTrue(Status::update_status($this->booking_id, Status::PENDING));

		$this->assertSame('1000', get_post_meta($this->booking_id, '_mhmrentiva_total_price', true));
		$this->assertSame('200', get_post_meta($this->booking_id, '_mhmrentiva_deposit_amount', true));
		$this->assertSame('800', get_post_meta($this->booking_id, '_mhmrentiva_remaining_amount', true));

		$this->assertTrue(Status::update_status($this->booking_id, Status::COMPLETED));
		$this->assertSame('on-hold', $this->stored_order($this->order->get_id())->get_status());
	}

	public function test_the_erasure_note_still_mentions_the_order(): void
	{
		update_post_meta($this->booking_id, '_mhmrentiva_customer_email', 'ayse@example.test');
		$this->detach();

		$this->assertTrue(BookingAnonymizer::has_linked_order($this->booking_id));
		$this->assertTrue(BookingMatcher::any_linked_order('ayse@example.test'));
	}
}
