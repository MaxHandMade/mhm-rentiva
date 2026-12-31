<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Helpers\SiteTime;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\SiteClock;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The pickup-date rules at the cart (6.8.0): a line that waited there until
 * its pickup may no longer be booked -- it passed, it is today and same-day
 * pickup is off, or it is past the advance booking limit -- is refused at each
 * of the four points before payment. A booking that was already made for it
 * (the retry of a failed payment) can still be paid.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class PickupDateCartTest extends WP_UnitTestCase
{
	use SiteClock;
	use WooCommerceFixtures;

	private const SAME_DAY = 'Same-day pickup is not available. Please choose a later date.';
	private const TOO_FAR  = 'Bookings can be made up to 30 days ahead.';
	private const PAST     = 'The pickup time has already passed. Please choose a later date or time.';

	private \WC_Product $product;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();

		// "Today, 23:59" is still to come: the refusals of a pickup later today
		// failed in the minute the suite ran at 23:59.
		$this->pin_site_hour(12);

		$this->require_woocommerce();
		$this->product    = $this->ensure_booking_product('100');
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');
		$this->rules('0', '30');
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());

		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
			WC()->session->__unset('order_awaiting_payment');
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		delete_option('mhmrentiva_settings');
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		parent::tearDown();
	}

	private function rules(string $same_day, string $advance): void
	{
		update_option(
			'mhmrentiva_settings',
			array(
				'mhmrentiva_vehicle_allow_same_day'       => $same_day,
				'mhmrentiva_vehicle_advance_booking_days' => $advance,
			)
		);
	}

	/** @return array<string, array{0: int, 1: string, 2: string}> Days ahead, pickup time, the refusal. */
	public static function refused_pickups(): array
	{
		return array(
			'today, same-day pickup off' => array( 0, '23:59', self::SAME_DAY ),
			'past the advance limit'     => array( 31, '10:00', self::TOO_FAR ),
			'passed'                     => array( -1, '10:00', self::PAST ),
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function booking_data(int $ahead, string $time, array $extra = array()): array
	{
		$day = static fn(int $n): string => $n < 0 ? SiteTime::days_ago(-$n) : SiteTime::days_ahead($n);

		return array_merge(
			array(
				'vehicle_id'       => $this->vehicle_id,
				'pickup_date'      => $day($ahead),
				'pickup_time'      => $time,
				'dropoff_date'     => $day($ahead + 3),
				'dropoff_time'     => $time,
				'guests'           => 1,
				'customer_user_id' => 0,
				'customer_name'    => 'Jane Customer',
				'customer_email'   => 'jane@example.com',
				'payment_type'     => 'full',
				'deposit_amount'   => 300.0,
				'remaining_amount' => 0,
				'payment_display'  => 'Full Payment',
				'total_price'      => 300.0,
				'rental_days'      => 3,
				'selected_addons'  => array(),
			),
			$extra
		);
	}

	/**
	 * A line put straight into the cart, past add_booking_data_to_cart().
	 *
	 * @param array<string, mixed> $booking_data
	 */
	private function put_in_cart(array $booking_data): void
	{
		$key = WC()->cart->add_to_cart(
			$this->product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $booking_data,
				'mhmrentiva_booking_price'   => 300.0,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key);
	}

	/** @return list<string> */
	private function error_notices(): array
	{
		return array_map(
			static fn($notice): string => is_array($notice) ? (string) $notice['notice'] : (string) $notice,
			wc_get_notices('error')
		);
	}

	/**
	 * What each of the three checks of a line already in the cart says.
	 *
	 * @param array<string, mixed> $booking_data
	 * @param int                  $order_id     The unpaid order the session names; 0 for none.
	 * @return array<string, list<string>>
	 */
	private function answers(array $booking_data, int $order_id = 0): array
	{
		$answers = array();
		foreach (array( 'validate_checkout_availability', 'store_api_cart_errors', 'validate_cart_availability' ) as $check) {
			WC()->cart->empty_cart();
			wc_clear_notices();
			$this->put_in_cart($booking_data);
			// After empty_cart(), which forgets it.
			if ($order_id > 0) {
				WC()->session->set('order_awaiting_payment', $order_id);
			}
			if ('store_api_cart_errors' === $check) {
				$errors = new \WP_Error();
				WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);
				$answers[ $check ] = $errors->get_error_messages();
				continue;
			}
			WooCommerceBridge::$check();
			$answers[ $check ] = $this->error_notices();
		}

		return $answers;
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_a_refused_pickup_does_not_enter_the_cart(int $ahead, string $time, string $message): void
	{
		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->booking_data($ahead, $time), 300.0));
		$this->assertCount(0, WC()->cart->get_cart());
		$this->assertSame(array( $message ), $this->error_notices());
	}

	/**
	 * @dataProvider refused_pickups
	 */
	public function test_a_line_that_waited_too_long_is_refused_before_payment(int $ahead, string $time, string $message): void
	{
		foreach ($this->answers($this->booking_data($ahead, $time)) as $check => $said) {
			$this->assertSame(array( $message ), $said, $check);
		}
		$this->assertCount(0, WC()->cart->get_cart(), 'The cart page takes the line out.');
	}

	/** Opened straight from a bookmark, the page used to say only "some issues". */
	public function test_the_classic_checkout_page_says_why_the_line_is_refused(): void
	{
		$this->put_in_cart($this->booking_data(0, '23:59'));

		$this->assertStringContainsString(self::SAME_DAY, wp_strip_all_tags(do_shortcode('[woocommerce_checkout]')));
	}

	public function test_a_line_the_rules_allow_goes_on(): void
	{
		foreach (array( 1, 30 ) as $ahead) {
			foreach ($this->answers($this->booking_data($ahead, '10:00')) as $check => $said) {
				$this->assertSame(array(), $said, $ahead . ' ' . $check);
			}
			$this->assertCount(1, WC()->cart->get_cart());
		}
	}

	/** A transfer has its own rules; the settings are the rental's. */
	public function test_a_transfer_line_is_not_asked(): void
	{
		foreach ($this->answers($this->booking_data(31, '10:00', array( 'booking_type' => 'transfer' ))) as $check => $said) {
			$this->assertSame(array(), $said, $check);
		}
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function first_attempts(): array
	{
		return array(
			'its booking still stands' => array( 'pending', true ),
			'its booking is cancelled' => array( 'cancelled', false ),
		);
	}

	/**
	 * The card was declined and midnight passed: the booking was made in time.
	 *
	 * @dataProvider first_attempts
	 */
	public function test_the_retry_of_a_failed_payment_is_asked_only_once_its_booking_is_gone(string $status, bool $payable): void
	{
		$data  = $this->booking_data(0, '23:59');
		$order = wc_create_order();
		$order->set_status('failed');
		$order->save();
		$booking = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$meta    = array(
			'_mhmrentiva_vehicle_id'           => $this->vehicle_id,
			'_mhmrentiva_woocommerce_order_id' => $order->get_id(),
			'_mhmrentiva_start_ts'             => SiteTime::instant($data['pickup_date'], $data['pickup_time']),
			'_mhmrentiva_end_ts'               => SiteTime::instant($data['dropoff_date'], $data['dropoff_time']),
			'_mhmrentiva_status'               => $status,
			'_mhmrentiva_payment_deadline'     => gmdate('Y-m-d H:i:s', time() + 30 * MINUTE_IN_SECONDS),
		);
		foreach ($meta as $key => $value) {
			update_post_meta($booking, $key, $value);
		}

		foreach ($this->answers($data, $order->get_id()) as $check => $said) {
			$this->assertSame($payable ? array() : array( self::SAME_DAY ), $said, $check);
		}
	}
}
