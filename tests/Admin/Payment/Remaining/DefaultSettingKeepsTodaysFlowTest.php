<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * With the setting left at its default, a site-vehicle deposit booking behaves
 * exactly as before: the remainder can be settled at pickup and a cancellation
 * outside the free-cancellation period refunds in full.
 */
final class DefaultSettingKeepsTodaysFlowTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	private int $admin_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		DepositManagementAjax::register();
	}

	public function tearDown(): void
	{
		$_POST = array();
		parent::tearDown();
	}

	private function make_booking(): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
		// Stored as 'paid'; 'partially_paid' is only PaymentView's derived reading.
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 500);
		update_post_meta($booking_id, '_mhmrentiva_total_price', 1000);
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' )));
		$pickup = ( new \DateTimeImmutable('now', wp_timezone()) )->modify('+30 hours');
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', $pickup->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_pickup_time', $pickup->format('H:i'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', $pickup->modify('+2 days')->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_time', '10:00');

		return $booking_id;
	}

	public function test_remaining_payment_is_settled_by_hand_at_pickup(): void
	{
		$booking_id = $this->make_booking();
		wp_set_current_user($this->admin_id);
		$_POST = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $booking_id,
		);

		try {
			$this->_handleAjax('mhmrentiva_process_remaining_payment');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			// wp_send_json_* terminates.
		}

		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
	}

	public function test_cancelling_thirty_hours_before_pickup_refunds_in_full(): void
	{
		$booking_id = $this->make_booking();
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		$order = $this->create_paid_order_for_booking($booking_id, '120');

		wp_set_current_user($this->admin_id);
		CancellationHandler::cancel_booking($booking_id, $this->admin_id, 'customer cancelled', true);

		$this->assertSame(
			Money::toMinor('120'),
			Money::toMinor(wc_get_order($order->get_id())->get_total_refunded())
		);
	}
}
