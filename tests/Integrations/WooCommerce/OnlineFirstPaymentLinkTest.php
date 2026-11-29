<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Integrations\WooCommerce;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * A booking on an online vehicle that is created in full by the manual screen
 * has nothing stored as remaining and no order yet: its first order is opened
 * over the total, by the admin's payment link or the customer's "Pay remaining",
 * and paying it settles the booking.
 */
final class OnlineFirstPaymentLinkTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	/** @var string */
	protected $_last_response;

	/** @var callable */
	private $no_transactions;

	private int $admin_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product();

		// The booking lock opens a transaction; a nested START TRANSACTION would
		// commit the test's own.
		$this->no_transactions = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->no_transactions);

		$this->admin_id = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		DepositManagementAjax::register();
		ManualBookingMetaBox::register();
		WooCommerceBridge::register();
		wc_load_cart();
	}

	public function tearDown(): void
	{
		remove_filter('query', $this->no_transactions);
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');
		$_POST = array();
		parent::tearDown();
	}

	public function online(): string
	{
		return 'online';
	}

	/** A booking made through the manual screen on an online vehicle: full, online. */
	private function manual_online_booking(): int
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));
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
			'payment_type'   => 'full',
			'payment_method' => 'online',
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_create_manual_booking');
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}
		$response = (array) json_decode((string) $this->_last_response, true);
		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);

		return (int) $response['data']['booking_id'];
	}

	/** @return array<string, mixed> */
	private function send_link(int $booking_id): array
	{
		wp_set_current_user($this->admin_id);
		$_POST                = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $booking_id,
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_send_remaining_payment_link');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		return (array) json_decode((string) $this->_last_response, true);
	}

	private function order_from_link(array $response): \WC_Order
	{
		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$booking_id = (int) $_POST['booking_id'];
		wp_cache_delete($booking_id, 'post_meta');
		$order = wc_get_order((int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true));
		$this->assertInstanceOf(\WC_Order::class, $order);

		return $order;
	}

	public function test_manual_full_online_booking_gets_a_link_for_the_total(): void
	{
		$booking_id = $this->manual_online_booking();
		$total      = (string) get_post_meta($booking_id, '_mhmrentiva_total_price', true);
		$this->assertSame('0', (string) (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));

		$order = $this->order_from_link($this->send_link($booking_id));

		$this->assertSame(Money::toMinor($total), Money::toMinor($order->get_total()));
		$this->assertStringContainsString('send-remaining-payment-link', $this->box($booking_id));
	}

	public function test_paying_that_order_marks_the_booking_paid(): void
	{
		$booking_id = $this->manual_online_booking();
		$order      = $this->order_from_link($this->send_link($booking_id));

		$order->update_status('processing');

		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
		$this->assertSame(0, Money::toMinor((string) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true)));
		$this->assertSame('', (string) get_post_meta($booking_id, '_mhmrentiva_payment_mismatch', true), 'The payment fits the booking; nothing is flagged.');
		$this->assertSame(0, RemainingPaymentHandler::online_due_minor($booking_id));
		$this->assertStringNotContainsString('send-remaining-payment-link', $this->box($booking_id));
	}

	public function test_customer_pay_remaining_offered_on_full_online_booking(): void
	{
		$booking_id  = $this->manual_online_booking();
		$customer_id = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		wp_set_current_user($customer_id);

		$this->assertStringContainsString('rv-pay-remaining-btn', AccountRenderer::render_booking_detail($booking_id, true));
	}

	public function test_pickup_full_booking_still_gets_no_remaining_link(): void
	{
		$customer   = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		foreach (array(
			'_mhmrentiva_customer_user_id' => (string) $customer,
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_payment_status'   => 'pending',
			'_mhmrentiva_payment_type'     => 'full',
			'_mhmrentiva_total_price'      => '300',
			'_mhmrentiva_remaining_amount' => '0',
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}

		$response = $this->send_link($booking_id);
		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);

		wp_set_current_user($customer);
		$this->assertStringNotContainsString('rv-pay-remaining-btn', AccountRenderer::render_booking_detail($booking_id, true));
		$this->assertWPError(RemainingPaymentHandler::get_or_create_remaining_order($booking_id));
	}

	private function box(int $booking_id): string
	{
		wp_set_current_user($this->admin_id);
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}
}
