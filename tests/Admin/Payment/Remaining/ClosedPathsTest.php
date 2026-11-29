<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * A booking whose remainder is collected online has no order-less way to be
 * paid: no hand-settled remainder, no approval, no receipt slip, no switch to
 * "full" that writes the debt off.
 */
final class ClosedPathsTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	/** @var string */
	protected $_last_response;

	private int $admin_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		DepositManagementAjax::register();
		ManualBookingMetaBox::register();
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

	private function online_booking(string $payment_status = 'paid'): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'post_title'  => 'Online remainder',
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', $payment_status);
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 900);
		update_post_meta($booking_id, '_mhmrentiva_deposit_amount', 100);
		update_post_meta($booking_id, '_mhmrentiva_total_price', 1000);
		update_post_meta($booking_id, '_mhmrentiva_remaining_policy', 'online');
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle' )));
		$pickup = ( new \DateTimeImmutable('now', wp_timezone()) )->modify('+30 hours');
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', $pickup->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_pickup_time', $pickup->format('H:i'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', $pickup->modify('+2 days')->format('Y-m-d'));
		update_post_meta($booking_id, '_mhmrentiva_dropoff_time', '10:00');

		return $booking_id;
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<string, mixed>
	 */
	private function ajax(string $action, array $post): array
	{
		wp_set_current_user($this->admin_id);
		$this->_last_response = '';
		$_POST                = array_merge(array( 'nonce' => wp_create_nonce('mhmrentiva_deposit_management_action') ), $post);

		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		return (array) json_decode((string) $this->_last_response, true);
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function assert_refused(array $response): void
	{
		$this->assertFalse($response['success'] ?? true, (string) wp_json_encode($response));
		$this->assertSame('mhmrentiva_remaining_online_only', $response['data']['code'] ?? '');
		$this->assertSame(
			'On this booking the remainder can only be paid online. Send the customer a payment link.',
			$response['data']['message'] ?? ''
		);
	}

	private function box(int $booking_id): string
	{
		wp_set_current_user($this->admin_id);
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}

	public function test_process_remaining_payment_refused(): void
	{
		$booking_id = $this->online_booking();

		$response = $this->ajax('mhmrentiva_process_remaining_payment', array( 'booking_id' => $booking_id ));

		$this->assert_refused($response);
		$this->assertSame('900', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
		$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true));
	}

	public function test_approve_payment_refused(): void
	{
		$booking_id = $this->online_booking('pending');

		$response = $this->ajax('mhmrentiva_approve_payment', array( 'booking_id' => $booking_id ));

		$this->assert_refused($response);
		$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
	}

	public function test_buttons_absent_and_send_link_present(): void
	{
		$booking_id = $this->online_booking();
		$this->create_paid_order_for_booking($booking_id, '100');
		$html = $this->box($booking_id);

		$this->assertStringNotContainsString('id="process-remaining-payment"', $html);
		$this->assertStringContainsString('id="send-remaining-payment-link"', $html);

		$pending = $this->online_booking('pending');
		$this->assertStringNotContainsString('id="approve-payment"', $this->box($pending));
	}

	public function test_receipt_upload_not_offered(): void
	{
		$booking_id = $this->online_booking('pending');
		update_post_meta($booking_id, '_mhmrentiva_status', 'pending_payment');

		$this->assertFalse(AccountController::receipt_upload_allowed($booking_id));

		// The same booking without the policy keeps the slip.
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');
		$this->assertTrue(AccountController::receipt_upload_allowed($booking_id));
	}

	public function test_switch_to_full_without_paid_order_keeps_debt(): void
	{
		$booking_id = $this->online_booking('pending');

		$remaining = WooCommerceBridge::remaining_after_retype($booking_id, 'full', 1000.0, 100.0);

		$this->assertSame(
			Money::toMinor('1000'),
			Money::toMinor((string) $remaining) + PaymentState::forBooking($booking_id)->paidThroughOrders(),
			'The debt stays until paid orders cover the total.'
		);
		$this->assertGreaterThan(0.0, $remaining);

		// A booking collected at pickup still writes the remainder off on "full".
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');
		$this->assertSame(0.0, WooCommerceBridge::remaining_after_retype($booking_id, 'full', 1000.0, 100.0));
		$this->assertSame(900.0, WooCommerceBridge::remaining_after_retype($booking_id, 'deposit', 1000.0, 100.0));
	}

	public function test_manual_booking_on_online_vehicle_offers_link_only(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Linked Hatch' ));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		wp_set_current_user($this->admin_id);
		$_POST                = array(
			'nonce'          => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
			'vehicle_id'     => (string) $vehicle_id,
			'customer_id'    => (string) self::factory()->user->create(array( 'role' => 'customer' )),
			'pickup_date'    => '2031-06-10',
			'pickup_time'    => '10:00',
			'dropoff_date'   => '2031-06-12',
			'dropoff_time'   => '10:00',
			'payment_type'   => 'deposit',
			'payment_method' => 'offline',
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_create_manual_booking');
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}
		$response = (array) json_decode((string) $this->_last_response, true);

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('mhmrentiva_remaining_online_only', $response['data']['code'] ?? '');

		ob_start();
		ManualBookingMetaBox::render(get_post(self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ))));
		$this->assertMatchesRegularExpression(
			'/<option value="' . $vehicle_id . '"[^>]*data-remaining-policy="online"/',
			(string) ob_get_clean()
		);
	}

	public function test_closed_paths_stay_closed_when_filter_no_longer_says_online(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$booking_id = $this->online_booking();
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');

		$this->assert_refused($this->ajax('mhmrentiva_process_remaining_payment', array( 'booking_id' => $booking_id )));
		$this->assertStringNotContainsString('id="process-remaining-payment"', $this->box($booking_id));
	}
}
