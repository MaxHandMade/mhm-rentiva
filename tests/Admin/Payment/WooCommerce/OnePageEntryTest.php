<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Frontend\Shortcodes\BookingForm;
use MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\CanonicalHtml;
use MHMRentiva\Tests\Support\OnePageFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceOptionSandbox;
use WP_Ajax_UnitTestCase;

/**
 * One-page booking, the way in: a "Book now" link with a whole window goes
 * straight to the checkout, one without it gets the short form.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\OnePageBooking
 */
final class OnePageEntryTest extends WP_Ajax_UnitTestCase
{
	use OnePageFixtures;
	use WooCommerceFixtures;
	use WooCommerceOptionSandbox;

	/** @var string */
	protected $_last_response;

	private int $page_id;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		BookingForm::register();
		OnePageBooking::reset_request_state();
		$product = $this->ensure_booking_product();
		$product->set_sold_individually(true);
		$product->save();
		WC()->cart->empty_cart();
		wc_clear_notices();

		$this->sandbox_option('woocommerce_calc_taxes', 'no');
		$this->sandbox_option('woocommerce_checkout_page_id', self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Checkout' )));
		$this->page_id = (int) self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Booking', 'post_content' => '[rentiva_booking_form]' ));
		ShortcodeUrlManager::clear_cache(BookingForm::SHORTCODE);

		$this->open_one_page();
		wp_set_current_user(0);
	}

	public function tearDown(): void
	{
		$this->close_one_page();
		unset($_SERVER['HTTP_SEC_PURPOSE']);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->restore_sandboxed_options();
		WC()->cart->empty_cart();
		wc_clear_notices();
		OnePageBooking::reset_request_state();
		ShortcodeUrlManager::clear_cache(BookingForm::SHORTCODE);
		parent::tearDown();
	}

	// ------------------------------------------------------------- the link

	public function test_a_whole_window_goes_to_the_checkout(): void
	{
		$required = $this->addon('Insurance', true);

		$this->assertSame(wc_get_checkout_url(), $this->follow());

		$lines = $this->lines();
		$this->assertCount(1, $lines);
		$data = $lines[0]['mhmrentiva_booking_data'];
		$this->assertSame(array( $this->vehicle_id, $this->from, $this->to, '10:00' ), array( $data['vehicle_id'], $data['pickup_date'], $data['dropoff_date'], $data['pickup_time'] ));
		$this->assertSame(array( $required ), $data['selected_addons']);
		$this->assertTrue($lines[0][ WooCommerceBridge::TERMS_DUE ]);
		$this->assertArrayNotHasKey('terms_accepted_at', $data);
	}

	public function test_switched_off_the_link_draws_the_form_and_the_cart_is_not_touched(): void
	{
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';

		$this->assertSame('', $this->follow());
		$this->assertSame(array(), $this->lines());
		$form = do_shortcode('[rentiva_booking_form vehicle_id="' . $this->vehicle_id . '"]');
		$this->assertStringContainsString('data-rvs-agreement', $form);
		$this->assertStringNotContainsString('name="one_page"', $form);
	}

	/** @dataProvider missing_parts */
	public function test_a_link_without_a_whole_window_draws_the_form(string $part): void
	{
		$this->assertSame('', $this->follow(array( $part => null )));
		$this->assertSame(array(), $this->lines());
	}

	/** @return array<string, array{string}> */
	public static function missing_parts(): array
	{
		return array( 'car' => array( 'vehicle_id' ), 'pickup' => array( 'start_date' ), 'return' => array( 'end_date' ), 'time' => array( 'pickup_time' ) );
	}

	public function test_a_browser_fetching_ahead_does_not_fill_the_cart(): void
	{
		$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch;prerender';

		$this->assertSame('', $this->follow());
		$this->assertSame(array(), $this->lines());
	}

	public function test_a_post_does_not_enter(): void
	{
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->go_to(add_query_arg($this->link(), get_permalink($this->page_id)));
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertSame('', OnePageBooking::link_target());
	}

	public function test_a_refused_window_is_said_on_the_form_and_the_old_rental_stays(): void
	{
		$this->follow();
		$this->booking($this->day(60), $this->day(65));

		$this->assertSame('', $this->follow(array( 'start_date' => $this->day(61), 'end_date' => $this->day(63) )));

		$this->assertSame($this->from, $this->lines()[0]['mhmrentiva_booking_data']['pickup_date']);
		$this->assertNotSame('', OnePageBooking::refusal());
		$form = do_shortcode('[rentiva_booking_form]');
		$this->assertStringContainsString(esc_html(OnePageBooking::refusal()), $form);
		$this->assertStringContainsString((string) wp_date((string) get_option('date_format'), (int) strtotime($this->day(61) . ' 00:00:00 UTC'), new \DateTimeZone('UTC')), $form, 'The dates asked for stay in the fields.');
	}

	public function test_the_same_window_again_leaves_the_line_as_it_is(): void
	{
		$this->follow();
		$key = (string) array_key_first(WC()->cart->get_cart());
		WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['terms_version'] = 'kept';

		$this->assertSame(wc_get_checkout_url(), $this->follow());

		$this->assertSame($key, (string) array_key_first(WC()->cart->get_cart()));
		$this->assertSame('kept', $this->lines()[0]['mhmrentiva_booking_data']['terms_version']);
	}

	public function test_another_window_of_the_same_car_keeps_its_extras_and_another_car_does_not(): void
	{
		$seat = $this->addon('Child seat', false, 3);
		$this->follow();
		$key = (string) array_key_first(WC()->cart->get_cart());
		WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['selected_addons']  = array( $seat );
		WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['addon_quantities'] = array( $seat => 2 );

		$this->follow(array( 'end_date' => $this->day(45) ));
		$data = $this->lines()[0]['mhmrentiva_booking_data'];
		$this->assertSame(array( array( $seat ), array( $seat => 2 ) ), array( $data['selected_addons'], $data['addon_quantities'] ));

		$this->follow(array( 'vehicle_id' => $this->vehicle('Other') ));
		$this->assertCount(1, $this->lines());
		$this->assertSame(array(), $this->lines()[0]['mhmrentiva_booking_data']['selected_addons']);
	}

	public function test_a_cart_with_something_else_keeps_the_two_steps(): void
	{
		$shop = new \WC_Product_Simple();
		$shop->set_name('Map');
		$shop->set_regular_price('5');
		$shop->save();
		WC()->cart->add_to_cart($shop->get_id());

		$this->assertSame('', $this->follow());
		$this->assertCount(1, $this->lines(), 'Nothing is removed for it.');
		$this->assertStringContainsString('data-rvs-agreement', do_shortcode('[rentiva_booking_form vehicle_id="' . $this->vehicle_id . '"]'));
	}

	public function test_a_rental_paid_at_pickup_keeps_the_two_steps(): void
	{
		$this->settings['mhmrentiva_rental_deposit_type'] = 'pay_at_pickup';
		$this->assertTrue(\MHMRentiva\Admin\Payment\Pickup\PayAtPickup::applies_to_vehicle($this->vehicle_id), 'Fixture');

		$this->assertSame('', $this->follow());
		$this->assertStringContainsString('data-rvs-agreement', do_shortcode('[rentiva_booking_form vehicle_id="' . $this->vehicle_id . '"]'));
	}

	public function test_a_member_without_the_data_consent_the_site_asks_for_does_not_enter(): void
	{
		$this->settings['mhmrentiva_customer_data_consent'] = '1';
		wp_set_current_user(self::factory()->user->create());

		$this->assertSame('', $this->follow());
		// Nor from a form left open while the consent was withdrawn, in one step or two.
		$this->assertStringContainsString('consent', $this->submit(array( 'one_page' => '1' ))['data']['message']);
		$this->assertStringContainsString('consent', $this->submit(array())['data']['message']);
		$this->assertSame(array(), $this->lines());
	}

	public function test_without_a_checkout_page_the_two_steps_stay(): void
	{
		wp_update_post(array( 'ID' => (int) get_option('woocommerce_checkout_page_id'), 'post_status' => 'draft' ));

		$this->assertSame('', $this->follow());
	}

	public function test_the_entries_of_one_visitor_are_limited(): void
	{
		for ($i = 0; $i < 20; $i++) {
			\MHMRentiva\Admin\Core\SecurityHelper::check_rate_limit('one_page_enter', 20, 300);
		}

		$this->assertSame('', $this->follow());
		$this->assertSame(array(), $this->lines());
		$this->assertSame('', OnePageBooking::refusal(), 'The form is drawn and works; there is nothing to explain.');
	}

	// -------------------------------------------------------- the short form

	public function test_the_short_form_asks_for_the_car_and_the_dates_only(): void
	{
		$required = $this->addon('Insurance', true);
		$this->addon('Child seat', false);

		$form = do_shortcode('[rentiva_booking_form vehicle_id="' . $this->vehicle_id . '"]');

		$this->assertSame(1, CanonicalHtml::count_tags($form, '<input type="hidden" name="one_page" value="1">'));
		$this->assertSame(1, CanonicalHtml::count_tags($form, '<input type="hidden" name="addons[]" value="' . $required . '">'));
		$this->assertStringNotContainsString('data-rvs-agreement', $form);
		$this->assertStringNotContainsString('Child seat', $form);
		$this->assertStringContainsString('Booking and payment', $form);
		$this->assertStringContainsString('>Continue</button>', $form);
	}

	public function test_a_list_with_one_car_that_cannot_go_there_keeps_the_whole_form(): void
	{
		$this->assertTrue(OnePageBooking::shortens_form(array( $this->vehicle_id )));
		$this->assertFalse(OnePageBooking::shortens_form(array()));
		$this->assertFalse(OnePageBooking::shortens_form(array( $this->vehicle_id, 0 )));
	}

	public function test_continue_puts_the_rental_in_the_cart_without_the_agreement(): void
	{
		$answer = $this->submit(array( 'one_page' => '1' ));

		$this->assertTrue($answer['success'], (string) wp_json_encode($answer));
		$this->assertSame(wc_get_checkout_url(), $answer['data']['redirect_url']);
		$this->assertTrue($this->lines()[0][ WooCommerceBridge::TERMS_DUE ]);
	}

	public function test_a_browser_cannot_leave_the_agreement_out_of_the_two_steps(): void
	{
		$this->settings[ OnePageBooking::OPTION_KEY ] = '0';
		$this->assertFalse($this->submit(array( 'one_page' => '1' ))['success']);
		$this->assertFalse($this->submit(array())['success']);
		$this->assertSame(array(), $this->lines());
	}

	// ------------------------------------------------------------- helpers

	/** @param array<string, mixed> $changes Logical link keys; null leaves one out. */
	private function follow(array $changes = array()): string
	{
		OnePageBooking::reset_request_state();
		$this->go_to(add_query_arg($this->link($changes), get_permalink($this->page_id)));

		return OnePageBooking::link_target();
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return array<string, mixed>
	 */
	private function link(array $changes = array()): array
	{
		$args = array();
		foreach (array_merge(array( 'vehicle_id' => $this->vehicle_id, 'start_date' => $this->from, 'end_date' => $this->to, 'pickup_time' => '10:00' ), $changes) as $key => $value) {
			if (null !== $value) {
				$args[ BookingForm::query_var($key) ] = rawurlencode( (string) $value);
			}
		}

		return $args;
	}

	/**
	 * @param array<string, string> $fields
	 * @return array<string, mixed>
	 */
	private function submit(array $fields): array
	{
		set_current_screen('ajax'); // go_to() took it away.
		$_POST = array(
			'nonce'        => wp_create_nonce('mhmrentiva_booking_form_nonce'),
			'vehicle_id'   => (string) $this->vehicle_id,
			'pickup_date'  => $this->from,
			'dropoff_date' => $this->to,
			'pickup_time'  => '10:00',
			'payment_type' => 'deposit',
		) + $fields;
		$_REQUEST             = $_POST;
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_booking_form');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		return (array) json_decode($this->_last_response, true);
	}
}
