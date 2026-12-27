<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend\Shortcodes;

use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Tests\Support\PickupFixtures;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * A request is finished on the checkout page. A site without one would send
 * the customer to its front page with a rental left in the cart, so the form
 * says so instead.
 *
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::ajax_booking_form
 * @covers \MHMRentiva\Admin\Payment\Pickup\PayAtPickup::checkout_page_ready
 */
final class BookingFormCheckoutPageTest extends WP_Ajax_UnitTestCase
{
	use PickupFixtures;
	use WooCommerceFixtures;

	private const NOT_READY = 'Requests cannot be sent right now because the checkout page is not ready. Please contact us.';

	/** @var string */
	protected $_last_response;

	private int $vehicle_id;

	private int $page_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		BookingForm::register();
		$this->ensure_booking_product('1');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$this->use_pickup_settings();
		$this->page_id = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Checkout' ));
		add_filter('woocommerce_get_checkout_page_id', fn () => $this->page_id);
		$this->vehicle_id = $this->pickup_vehicle();
		wp_set_current_user(0);
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		PayAtPickup::release_for_tests(null);
		WC()->cart->empty_cart();
		wc_clear_notices();
		parent::tearDown();
	}

	/** @return array<string, array{0: string}> */
	public function states(): array
	{
		return array(
			'no page'         => array( 'none' ),
			'page is gone'    => array( 'deleted' ),
			'page in trash'   => array( 'trash' ),
			'page is a draft' => array( 'draft' ),
		);
	}

	/** @dataProvider states */
	public function test_the_form_says_so_and_adds_nothing(string $state): void
	{
		$this->mode_on();
		$this->page($state);

		$response = $this->submit($this->vehicle_id);

		$this->assertFalse($response['success'] ?? true, (string) wp_json_encode($response));
		$this->assertSame(self::NOT_READY, $response['data']['message'] ?? null);
		$this->assertArrayNotHasKey('redirect_url', $response['data']);
		$this->assertSame(array(), WC()->cart->get_cart());
	}

	public function test_a_ready_page_takes_the_request(): void
	{
		$this->mode_on();

		$response = $this->submit($this->vehicle_id);

		$this->assertTrue($response['success'] ?? false, (string) wp_json_encode($response));
		$this->assertCount(1, WC()->cart->get_cart());
	}

	public function test_a_vendor_vehicle_submits_as_before_without_a_page(): void
	{
		$this->mode_on();
		$this->vendor_vehicles($this->vehicle_id);
		$this->page('trash');

		$this->assertTrue($this->submit($this->vehicle_id)['success'] ?? false);
	}

	public function test_switch_off_submits_as_before_without_a_page(): void
	{
		$this->store_pickup_mode();
		$this->page('trash');

		$this->assertTrue($this->submit($this->vehicle_id)['success'] ?? false);
		$this->assertCount(1, WC()->cart->get_cart());
	}

	// ----------------------------------------------------------- fixtures

	private function page(string $state): void
	{
		if ('none' === $state) {
			$this->page_id = -1;
		} elseif ('deleted' === $state) {
			wp_delete_post($this->page_id, true);
		} else {
			wp_update_post(array( 'ID' => $this->page_id, 'post_status' => $state ));
		}
	}

	/** @return array<string, mixed> */
	private function submit(int $vehicle_id): array
	{
		$_POST    = array(
			'action'              => 'mhmrentiva_booking_form',
			'nonce'               => wp_create_nonce('mhmrentiva_booking_form_nonce'),
			'vehicle_id'          => (string) $vehicle_id,
			'pickup_date'         => gmdate('Y-m-d', strtotime('+10 days')),
			'pickup_time'         => '10:00',
			'dropoff_date'        => gmdate('Y-m-d', strtotime('+12 days')),
			'dropoff_time'        => '10:00',
			'payment_type'        => 'full',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Doe',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551112233',
		);
		$_REQUEST = $_POST;

		$ob_level = ob_get_level();
		try {
			$this->_handleAjax('mhmrentiva_booking_form');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The payload is what is under test.
			unset($e);
		} finally {
			while (ob_get_level() > $ob_level) {
				ob_end_clean();
			}
			while (ob_get_level() < $ob_level) {
				ob_start();
			}
		}

		$raw                  = (string) $this->_last_response;
		$this->_last_response = '';
		$second               = strpos($raw, '{"success"', 1);
		$response             = json_decode(false !== $second ? substr($raw, 0, $second) : $raw, true);
		$this->assertIsArray($response, 'AJAX response must decode: ' . $raw);

		return $response;
	}
}
