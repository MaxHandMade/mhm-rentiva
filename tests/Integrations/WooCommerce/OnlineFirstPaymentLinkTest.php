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

	/** A checkout order bound to the booking and still waiting for payment. */
	private function unpaid_checkout_order(int $booking_id): \WC_Order
	{
		$order = wc_create_order(array( 'status' => 'pending' ));
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		wp_cache_delete($booking_id, 'post_meta');

		return $order;
	}

	private function customer_detail(int $booking_id): string
	{
		wp_set_current_user((int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true));

		return AccountRenderer::render_booking_detail($booking_id, true);
	}

	public function test_no_second_order_while_checkout_order_unpaid(): void
	{
		$booking_id = $this->manual_online_booking();
		$this->unpaid_checkout_order($booking_id);

		$response = $this->send_link($booking_id);

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame(
			'This booking already has an order waiting for payment. Wait for it to be paid or cancel it before sending a new link.',
			$response['data']['message'] ?? ''
		);
		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame('', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true));
		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $this->box($booking_id));
		$this->assertStringNotContainsString('rv-pay-remaining-btn', $this->customer_detail($booking_id));
	}

	public function test_link_allowed_after_checkout_order_cancelled(): void
	{
		$booking_id = $this->manual_online_booking();
		$checkout   = $this->unpaid_checkout_order($booking_id);
		$checkout->update_status('cancelled');
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		wp_cache_delete($booking_id, 'post_meta');

		$order = $this->order_from_link($this->send_link($booking_id));

		$this->assertSame(Money::toMinor((string) get_post_meta($booking_id, '_mhmrentiva_total_price', true)), Money::toMinor($order->get_total()));
		$this->assertNotSame($checkout->get_id(), $order->get_id());
	}

	public function test_own_pending_remaining_link_is_reused(): void
	{
		$booking_id = $this->manual_online_booking();
		$first      = $this->order_from_link($this->send_link($booking_id));
		$second     = $this->order_from_link($this->send_link($booking_id));

		$this->assertSame($first->get_id(), $second->get_id());
		$this->assertStringContainsString('id="send-remaining-payment-link"', $this->box($booking_id));
	}

	public function test_no_button_when_builder_would_refuse(): void
	{
		// An online deposit booking whose deposit order is still unpaid.
		$booking_id = $this->manual_online_booking();
		foreach (array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_deposit_amount'   => '50',
			'_mhmrentiva_total_price'      => '200',
			'_mhmrentiva_remaining_amount' => '150',
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
		$this->unpaid_checkout_order($booking_id);
		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $this->box($booking_id));
		$this->assertStringNotContainsString('rv-pay-remaining-btn', $this->customer_detail($booking_id));
		$this->assertWPError(RemainingPaymentHandler::get_or_create_remaining_order($booking_id));

		// A full online booking that was paid and then refunded in full.
		$refunded = $this->manual_online_booking();
		$paid     = $this->create_paid_order_for_booking($refunded, '200');
		update_post_meta($refunded, '_mhmrentiva_payment_status', 'refunded');
		wc_create_refund(array( 'order_id' => $paid->get_id(), 'amount' => '200' ));
		wp_cache_delete($refunded, 'post_meta');
		$this->assertStringNotContainsString('id="send-remaining-payment-link"', $this->box($refunded));
		$this->assertWPError(RemainingPaymentHandler::get_or_create_remaining_order($refunded));
	}

	/** @return list<string> Booking statuses on which no payment order may be made. */
	private function closed_statuses(): array
	{
		return array( 'cancelled', 'refunded' );
	}

	/** How many remaining-payment orders carry this booking. */
	private function remaining_orders_of(int $booking_id): int
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true) > 0 ? 1 : 0;
	}

	public function test_no_link_from_the_admin_for_a_cancelled_or_refunded_booking(): void
	{
		foreach ($this->closed_statuses() as $status) {
			$booking_id = $this->manual_online_booking();
			update_post_meta($booking_id, '_mhmrentiva_status', $status);
			wp_cache_delete($booking_id, 'post_meta');

			$refusal = RemainingPaymentHandler::online_link_refusal($booking_id);
			$this->assertInstanceOf(\WP_Error::class, $refusal, $status);
			$this->assertSame('mhmrentiva_booking_closed', $refusal->get_error_code(), $status);

			$response = $this->send_link($booking_id);
			$this->assertFalse($response['success'] ?? true, $status . ': ' . (string) $this->_last_response);
			$this->assertStringContainsString('Reopen the booking', (string) ( $response['data']['message'] ?? '' ), $status);
			$this->assertStringContainsString('This booking is ' . $status . ',', (string) ( $response['data']['message'] ?? '' ), $status . ': the message names its status.');
			$this->assertSame(0, $this->remaining_orders_of($booking_id), $status . ': no order was made.');

			$box = $this->box($booking_id);
			$this->assertStringNotContainsString('id="send-remaining-payment-link"', $box, $status);
			$this->assertStringContainsString('Reopen the booking', $box, $status . ': the box says what to do.');
		}
	}

	public function test_a_stale_customer_nonce_makes_no_order_for_a_cancelled_booking(): void
	{
		$booking_id  = $this->manual_online_booking();
		$customer_id = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);

		// The customer's page was rendered while the booking was open.
		wp_set_current_user($customer_id);
		$nonce = wp_create_nonce('mhmrentiva_pay_remaining_' . $booking_id);

		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		wp_cache_delete($booking_id, 'post_meta');
		$this->assertStringNotContainsString('rv-pay-remaining-btn', $this->customer_detail($booking_id));

		RemainingPaymentHandler::register();
		wp_set_current_user($customer_id);
		$_POST                = array(
			'nonce'      => $nonce,
			'booking_id' => (string) $booking_id,
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_pay_remaining');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$response = (array) json_decode((string) $this->_last_response, true);

		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame(0, $this->remaining_orders_of($booking_id), 'No order was made.');
	}

	public function test_no_payment_address_in_a_mail_for_a_cancelled_booking(): void
	{
		$booking_id = $this->manual_online_booking();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		wp_cache_delete($booking_id, 'post_meta');

		$this->assertSame('', \MHMRentiva\Admin\Payment\Remaining\RemainingHold::payment_url($booking_id));
		$this->assertWPError(RemainingPaymentHandler::get_or_create_remaining_order($booking_id));
		$this->assertSame(0, $this->remaining_orders_of($booking_id), 'No order was made.');
	}

	public function test_links_stay_open_once_the_vehicle_is_handed_over(): void
	{
		foreach (array( 'in_progress', 'completed' ) as $status) {
			$booking_id = $this->manual_online_booking();
			update_post_meta($booking_id, '_mhmrentiva_status', $status);
			wp_cache_delete($booking_id, 'post_meta');

			$this->assertNull(RemainingPaymentHandler::online_link_refusal($booking_id), $status);
			$this->order_from_link($this->send_link($booking_id));
		}
	}

	/** Prices shown with no decimals, as a currency switcher answers for some visitors. */
	public function zero_decimals(): int
	{
		return 0;
	}

	public function test_link_offered_when_display_decimals_differ(): void
	{
		update_option('woocommerce_price_num_decimals', '2');
		// An online deposit booking whose deposit order is paid.
		$booking_id = $this->manual_online_booking();
		$this->create_paid_order_for_booking($booking_id, '50.25');
		foreach (array(
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_payment_status'   => 'paid',
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_deposit_amount'   => '50.25',
			'_mhmrentiva_total_price'      => '200.50',
			'_mhmrentiva_remaining_amount' => '150.25',
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
		wp_cache_delete($booking_id, 'post_meta');

		add_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		try {
			// A page that read the booking's payments at the visitor's precision
			// first (its order objects stay loaded for the request).
			\MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id);
			$this->assertNull(RemainingPaymentHandler::online_link_refusal($booking_id));
			$this->assertStringContainsString('rv-pay-remaining-btn', $this->customer_detail($booking_id));
			$response = $this->send_link($booking_id);
		} finally {
			remove_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		}
		$order = $this->order_from_link($response);

		$this->assertSame('15025', (string) $order->get_meta('_mhmrentiva_remaining_due_minor', true));
		$this->assertSame(15025, RemainingPaymentHandler::debt_minor( (string) $order->get_total()));
	}

	public function test_full_first_payment_link_offered_when_display_decimals_differ(): void
	{
		update_option('woocommerce_price_num_decimals', '2');
		$booking_id = $this->manual_online_booking();
		update_post_meta($booking_id, '_mhmrentiva_total_price', '200.50');
		wp_cache_delete($booking_id, 'post_meta');

		add_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		try {
			$this->assertNull(RemainingPaymentHandler::online_link_refusal($booking_id));
			$this->assertStringContainsString('rv-pay-remaining-btn', $this->customer_detail($booking_id));
			$response = $this->send_link($booking_id);
		} finally {
			remove_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		}
		$order = $this->order_from_link($response);

		$this->assertSame('20050', (string) $order->get_meta('_mhmrentiva_remaining_due_minor', true));
		$this->assertSame(20050, RemainingPaymentHandler::debt_minor( (string) $order->get_total()));
	}

	private function box(int $booking_id): string
	{
		wp_set_current_user($this->admin_id);
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}
}
