<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * A booking made before the setting existed keeps its cash remainder even when
 * the vehicle now answers `online`; a booking made afterwards is online.
 */
final class LegacyBookingKeepsOldFlowTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		DepositManagementAjax::register();
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
	}

	public function tearDown(): void
	{
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');
		$_POST = array();
		parent::tearDown();
	}

	public function online(): string
	{
		return 'online';
	}

	private function booking(int $vehicle_id): int
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 500);
		update_post_meta($booking_id, '_mhmrentiva_total_price', 1000);
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $vehicle_id);
		$pickup = ( new \DateTimeImmutable('now', wp_timezone()) )->modify('+30 hours');
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', $pickup->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_pickup_time', $pickup->format('H:i'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', $pickup->modify('+2 days')->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_time', '10:00');

		return $booking_id;
	}

	public function test_meta_less_vendor_booking_keeps_remaining_paid_button(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$booking_id = $this->booking($vehicle_id);

		$admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($admin_id);

		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));
		$this->assertStringContainsString('id="process-remaining-payment"', (string) ob_get_clean());

		$_POST = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $booking_id,
		);
		try {
			$this->_handleAjax('mhmrentiva_process_remaining_payment');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		$this->assertTrue((bool) ( json_decode((string) $this->_last_response, true)['success'] ?? false ), (string) $this->_last_response);
		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
	}

	public function test_new_booking_on_same_vehicle_is_online(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' ));
		$booking_id = $this->booking($vehicle_id);

		RemainingFreeze::apply($booking_id, $vehicle_id);

		$this->assertSame('online', get_post_meta($booking_id, '_mhmrentiva_remaining_policy', true));
	}
}
