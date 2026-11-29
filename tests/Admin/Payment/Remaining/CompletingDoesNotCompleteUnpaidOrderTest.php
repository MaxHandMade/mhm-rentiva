<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Completing a booking moves its checkout order to completed
 * (WooCommerceBridge::sync_completed_to_wc()). WooCommerce stamps an order
 * moved to completed as paid, and the order handler then writes the booking
 * paid -- on an order still waiting for a bank transfer too. On a booking
 * whose remainder is collected online only money that arrived through an
 * order is "paid": there an unpaid order is left as it is and the booking
 * stays a debt.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::sync_completed_to_wc
 */
final class CompletingDoesNotCompleteUnpaidOrderTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use OnlineRemainderFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();

		$admin         = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[] = $admin;
		wp_set_current_user($admin);
		RemainingAdminNotices::reset();
	}

	public function tearDown(): void
	{
		RemainingAdminNotices::reset();
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	/**
	 * The booking's checkout order, its line carrying the booking (so the
	 * order handler acts on it), in the given status.
	 */
	private function checkout_order(int $booking_id, string $status, string $total = '1500'): \WC_Order
	{
		$product = $this->ensure_booking_product($total);
		$order   = wc_create_order(array( 'status' => 'pending' ));
		$item    = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_quantity(1);
		$item->set_subtotal((float) $total);
		$item->set_total((float) $total);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->add_item($item);
		$order->set_payment_method('bacs');
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->calculate_totals();
		$order->save();
		if ('pending' !== $status) {
			$order->update_status($status);
		}
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		$this->orders[] = (int) $order->get_id();

		return $order;
	}

	/** @return list<string> */
	private function notes(int $booking_id): array
	{
		wp_cache_delete($booking_id, 'post_meta');

		return array_map(
			static fn($row): string => is_array($row) ? (string) ( $row['note'] ?? '' ) : '',
			(array) get_post_meta($booking_id, '_mhmrentiva_booking_history', true)
		);
	}

	public function test_completing_an_online_booking_does_not_complete_an_unpaid_order(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array(
			'_mhmrentiva_status'         => Status::IN_PROGRESS,
			'_mhmrentiva_payment_status' => 'pending',
		), null);
		$order      = $this->checkout_order($booking_id, 'on-hold');
		$this->assertNull(wc_get_order($order->get_id())->get_date_paid());

		Status::update_status($booking_id, Status::COMPLETED, get_current_user_id());

		$this->assertSame(Status::COMPLETED, $this->status_of($booking_id));
		$this->assertSame('on-hold', wc_get_order($order->get_id())->get_status(), 'An order still waiting for its bank transfer is not completed by the booking.');
		$this->assertNotSame('paid', $this->meta_of($booking_id, '_mhmrentiva_payment_status'));
		$this->assertContains(
			'The booking was completed, but its order is still waiting for payment, so the order was not marked completed.',
			$this->notes($booking_id)
		);

		RemainingAdminNotices::reset();
		$this->assertSame(array( $booking_id ), RemainingAdminNotices::findings()[ RemainingAdminNotices::COMPLETED_UNPAID ]);
	}

	public function test_completing_an_online_booking_completes_a_paid_order(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array(
			'_mhmrentiva_status'           => Status::IN_PROGRESS,
			'_mhmrentiva_payment_type'     => 'full',
			'_mhmrentiva_remaining_amount' => '0',
		), null);
		$order      = $this->checkout_order($booking_id, 'processing');
		$this->assertNotNull(wc_get_order($order->get_id())->get_date_paid());

		Status::update_status($booking_id, Status::COMPLETED, get_current_user_id());

		$this->assertSame('completed', wc_get_order($order->get_id())->get_status());
		$this->assertSame('paid', $this->meta_of($booking_id, '_mhmrentiva_payment_status'));
	}

	public function test_pickup_booking_completion_sync_unchanged(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array(
			'_mhmrentiva_status'         => Status::IN_PROGRESS,
			'_mhmrentiva_payment_status' => 'pending',
			RemainingPolicy::BOOKING_META => RemainingPolicy::PICKUP,
		), null);
		$order      = $this->checkout_order($booking_id, 'on-hold');

		Status::update_status($booking_id, Status::COMPLETED, get_current_user_id());

		$this->assertSame('completed', wc_get_order($order->get_id())->get_status(), 'A booking paid at pickup keeps today\'s sync.');
	}
}
