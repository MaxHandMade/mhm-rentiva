<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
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

	public function test_deposit_box_shows_the_remainder_deadline_in_site_time_and_drops_the_paid_first_deadline(): void
	{
		update_option('timezone_string', 'Europe/Istanbul');
		$booking_id = $this->online_booking();
		update_post_meta($booking_id, '_mhmrentiva_remaining_deadline', '2031-03-09 07:00:00');
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', '2031-03-01 08:30:00');
		$this->create_paid_order_for_booking($booking_id, '100');

		$html = $this->box($booking_id);
		update_option('timezone_string', '');

		$this->assertStringContainsString('Remainder due by 09.03.2031 10:00', wp_strip_all_tags($html));
		$this->assertStringNotContainsString('payment-deadline-section"', $html);
	}

	public function test_deposit_box_keeps_the_first_deadline_while_the_first_payment_is_open(): void
	{
		$booking_id = $this->online_booking('pending');
		update_post_meta($booking_id, '_mhmrentiva_remaining_deadline', '2031-03-09 07:00:00');
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', '2031-03-01 08:30:00');

		$html = $this->box($booking_id);

		$this->assertStringContainsString('payment-deadline-section"', $html);
		$this->assertStringContainsString('Remainder due by', $html);
	}

	public function test_process_remaining_payment_refused(): void
	{
		$booking_id = $this->online_booking();
		$this->create_paid_order_for_booking($booking_id, '100');

		$response = $this->ajax('mhmrentiva_process_remaining_payment', array( 'booking_id' => $booking_id ));

		$this->assert_refused($response);
		$this->assertSame('900', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
		$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true));
	}

	public function test_approve_payment_refused(): void
	{
		// A full online booking nothing has been paid on yet: a link can be sent.
		$booking_id = $this->online_booking('pending');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 0);

		$response = $this->ajax('mhmrentiva_approve_payment', array( 'booking_id' => $booking_id ));

		$this->assert_refused($response);
		$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
	}

	public function test_closed_path_refusal_returns_link_refusal_when_link_impossible(): void
	{
		// Marked paid with no order behind the deposit: no link can be made either.
		$booking_id = $this->online_booking();
		$this->assertWPError(RemainingPaymentHandler::online_link_refusal($booking_id));

		foreach (array( 'mhmrentiva_process_remaining_payment', 'mhmrentiva_approve_payment' ) as $action) {
			$response = $this->ajax($action, array( 'booking_id' => $booking_id ));

			$this->assertFalse($response['success'] ?? true, (string) wp_json_encode($response));
			$this->assertSame('mhmrentiva_remaining_online_only', $response['data']['code'] ?? '');
			$this->assertSame(
				'The amount still due on this booking does not match its payment records. Check its orders in WooCommerce: cancel an unpaid order that is no longer needed, or refund a payment that should not count, then send a new link.',
				$response['data']['message'] ?? ''
			);
		}
		$this->assertSame('900', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$this->assertSame('paid', get_post_meta($booking_id, '_mhmrentiva_payment_status', true));
	}

	/** Prices shown with no decimals, as a currency switcher answers for some visitors. */
	public function zero_decimals(): int
	{
		return 0;
	}

	public function test_retype_stores_remaining_at_store_precision_for_online_booking(): void
	{
		update_option('woocommerce_price_num_decimals', '2');
		$this->ensure_booking_product();
		$booking_id = $this->online_booking('pending');
		update_post_meta($booking_id, '_mhmrentiva_total_price', '200.50');
		update_post_meta($booking_id, '_mhmrentiva_deposit_amount', '50.25');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '150.25');
		\WC()->cart->empty_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($booking_id, 50.25));

		add_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		try {
			$this->switch_cart_to('full');
		} finally {
			remove_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		}

		wp_cache_delete($booking_id, 'post_meta');
		$this->assertSame('full', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame('200.5', (string) (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
		$this->assertNull(RemainingPaymentHandler::online_link_refusal($booking_id), 'The checkout abandoned, a link can still be sent.');

		\WC()->cart->empty_cart();
	}

	public function test_retype_pickup_unchanged(): void
	{
		update_option('woocommerce_price_num_decimals', '2');
		$this->ensure_booking_product();
		$booking_id = $this->online_booking('pending');
		delete_post_meta($booking_id, '_mhmrentiva_remaining_policy');
		update_post_meta($booking_id, '_mhmrentiva_total_price', '200.50');
		update_post_meta($booking_id, '_mhmrentiva_deposit_amount', '50.25');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '150.25');
		\WC()->cart->empty_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($booking_id, 50.25));

		add_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		try {
			$this->switch_cart_to('full');
			$this->assertSame(0.0, (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
			$this->switch_cart_to('deposit');
		} finally {
			remove_filter('wc_get_price_decimals', array( $this, 'zero_decimals' ));
		}

		$this->assertSame('deposit', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame('150.25', (string) (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));

		\WC()->cart->empty_cart();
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
		$this->ensure_booking_product();
		$booking_id = $this->online_booking('pending');
		$pickup     = $this->online_booking('pending');
		\WC()->cart->empty_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($booking_id, 100));

		$this->switch_cart_to('full');

		$remaining = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
		$this->assertSame('full', get_post_meta($booking_id, '_mhmrentiva_payment_type', true));
		$this->assertSame(
			Money::toMinor('1000'),
			Money::toMinor((string) $remaining) + PaymentState::forBooking($booking_id)->paidThroughOrders(),
			'The debt stays until paid orders cover the total.'
		);
		$this->assertGreaterThan(0.0, $remaining);

		// A booking collected at pickup still writes the remainder off on "full".
		delete_post_meta($pickup, '_mhmrentiva_remaining_policy');
		\WC()->cart->empty_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($pickup, 100));
		$this->switch_cart_to('full');
		$this->assertSame(0.0, (float) get_post_meta($pickup, '_mhmrentiva_remaining_amount', true));

		\WC()->cart->empty_cart();
	}

	public function test_legacy_add_to_cart_keeps_an_online_booking_on_its_own(): void
	{
		$this->ensure_booking_product();
		$online = $this->online_booking('pending');
		$other  = $this->online_booking('pending');
		delete_post_meta($other, '_mhmrentiva_remaining_policy');
		\WC()->cart->empty_cart();
		wc_clear_notices();

		// Something else is in the cart: the online booking is refused, the cart untouched.
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($other, 100));
		$before = array_keys(\WC()->cart->get_cart());
		$this->assertFalse(WooCommerceBridge::add_booking_to_cart($online, 100));
		$this->assertSame($before, array_keys(\WC()->cart->get_cart()));

		// The online booking alone: admitted, and nothing else joins it.
		\WC()->cart->empty_cart();
		$this->assertTrue(WooCommerceBridge::add_booking_to_cart($online, 100));
		$this->assertFalse(WooCommerceBridge::add_booking_to_cart($other, 100));
		$this->assertCount(1, \WC()->cart->get_cart());

		\WC()->cart->empty_cart();
		wc_clear_notices();
	}

	private function switch_cart_to(string $payment_type): void
	{
		WooCommerceBridge::register();
		$_POST = array(
			'action'       => 'mhmrentiva_update_booking_payment_type',
			'payment_type' => $payment_type,
			'nonce'        => wp_create_nonce('mhmrentiva_booking_payment_type'),
		);
		try {
			$this->_handleAjax('mhmrentiva_update_booking_payment_type');
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}
	}

	private function vehicle(): int
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Linked Hatch' ));
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		return $vehicle_id;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function manual(int $vehicle_id, string $type, ?string $method): array
	{
		wp_set_current_user($this->admin_id);
		$_POST = array(
			'nonce'        => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
			'vehicle_id'   => (string) $vehicle_id,
			'customer_id'  => (string) self::factory()->user->create(array( 'role' => 'customer' )),
			'pickup_date'  => '2031-06-10',
			'pickup_time'  => '10:00',
			'dropoff_date' => '2031-06-12',
			'dropoff_time' => '10:00',
			'payment_type' => $type,
		);
		if (null !== $method) {
			$_POST['payment_method'] = $method;
		}
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_create_manual_booking');
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}

		return (array) json_decode((string) $this->_last_response, true);
	}

	/**
	 * @param array<string, mixed> $response
	 */
	private function assert_manual_refused(array $response): void
	{
		$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
		$this->assertSame('mhmrentiva_remaining_online_only', $response['data']['code'] ?? '');
		$this->assertSame(
			'On this vehicle the booking is paid online in full. Choose full payment with a payment link.',
			$response['data']['message'] ?? ''
		);
	}

	public function test_manual_full_offline_on_online_vehicle_refused(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$this->assert_manual_refused($this->manual($this->vehicle(), 'full', 'offline'));
	}

	public function test_manual_deposit_on_online_vehicle_refused(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$vehicle_id = $this->vehicle();
		$this->assert_manual_refused($this->manual($vehicle_id, 'deposit', 'online'));
		$this->assert_manual_refused($this->manual($vehicle_id, 'deposit', 'offline'));
	}

	public function test_manual_unknown_payment_method_refused_on_online_vehicle(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$vehicle_id = $this->vehicle();
		$this->assert_manual_refused($this->manual($vehicle_id, 'full', 'cheque'));
		$this->assert_manual_refused($this->manual($vehicle_id, 'full', null));
	}

	public function test_manual_full_online_on_online_vehicle_is_frozen_with_deadlines(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$response = $this->manual($this->vehicle(), 'full', 'online');

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$booking_id = (int) $response['data']['booking_id'];
		$this->assertSame('online', get_post_meta($booking_id, '_mhmrentiva_remaining_policy', true));
		$this->assertSame('online', get_post_meta($booking_id, '_mhmrentiva_payment_method', true));
		$this->assertNotSame('', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_deadline', true));
		// The usual online manual booking: a payment window; the link goes out separately.
		$this->assertNotSame('', (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
	}

	public function test_manual_pickup_vehicle_unchanged(): void
	{
		$response = $this->manual($this->vehicle(), 'deposit', 'offline');

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$this->assertSame('', (string) get_post_meta((int) $response['data']['booking_id'], '_mhmrentiva_remaining_policy', true));
	}

	public function test_manual_booking_on_online_vehicle_offers_link_only(): void
	{
		$online_id = $this->vehicle();
		$pickup_id = $this->vehicle();
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn( $policy, $vehicle_id ) => (int) $vehicle_id === $online_id ? 'online' : 'pickup', 10, 2);

		wp_set_current_user($this->admin_id);
		ob_start();
		ManualBookingMetaBox::render(get_post(self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ))));
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression('/<option value="' . $online_id . '"[^>]*data-remaining-policy="online"/', $html);
		$this->assertMatchesRegularExpression('/<option value="' . $pickup_id . '"[^>]*data-remaining-policy="pickup"/', $html);
		// The deposit and offline options carry the marker the script turns off for an online vehicle;
		// full payment and the online method do not.
		$this->assertMatchesRegularExpression('/<option value="deposit" data-online-disabled="1"/', $html);
		$this->assertMatchesRegularExpression('/<option value="offline" data-online-disabled="1"/', $html);
		$this->assertDoesNotMatchRegularExpression('/<option value="(full|online)"[^>]*data-online-disabled/', $html);
	}

	public function test_closed_paths_stay_closed_when_filter_no_longer_says_online(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		$booking_id = $this->online_booking();
		$this->create_paid_order_for_booking($booking_id, '100');
		remove_all_filters('mhmrentiva_vehicle_remaining_policy');

		$this->assert_refused($this->ajax('mhmrentiva_process_remaining_payment', array( 'booking_id' => $booking_id )));
		$this->assertStringNotContainsString('id="process-remaining-payment"', $this->box($booking_id));
	}
}
