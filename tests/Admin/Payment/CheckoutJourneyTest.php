<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment;

use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use WP_UnitTestCase;

/**
 * The booking journey on WooCommerce's classic checkout and thank-you pages:
 * the step bar and a Rentiva summary, drawn from the cart or order line
 * snapshot -- never re-priced -- and the admin warning for a block checkout.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::rental_cart_data
 */
final class CheckoutJourneyTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();

		$this->vehicle_id = self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_title'  => 'Fiat Egea',
				'post_status' => 'publish',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '300');
		// A migrated site: every day at the daily rate, Saturday and Sunday at 1.2.
		PricingCalendarFixture::set(PricingCalendarFixture::weekend(1.2));

		$this->product = $this->ensure_booking_product('100');

		wc_load_cart();
		WC()->cart->empty_cart();
		$GLOBALS['wp_styles'] = null;
	}

	public function tearDown(): void
	{
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		$GLOBALS['wp_styles'] = null;
		remove_all_filters('woocommerce_is_checkout');
		remove_all_filters('woocommerce_is_order_received_page');
		unset($GLOBALS['wp']->query_vars['order-received'], $_GET['key']);
		parent::tearDown();
	}

	/**
	 * An order page's URL: its id and its key (CheckoutJourney reads both).
	 */
	private function visit(string $endpoint, \WC_Order $order): void
	{
		$GLOBALS['wp']->query_vars[ $endpoint ] = (string) $order->get_id();
		$_GET['key']                            = $order->get_order_key();
	}

	/**
	 * What the booking form puts in the cart (BookingForm, add_booking_data_to_cart).
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function rental_data(array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'       => $this->vehicle_id,
				'pickup_date'      => '2026-11-06',
				'pickup_time'      => '10:00',
				'dropoff_date'     => '2026-11-09',
				'dropoff_time'     => '10:00',
				'payment_type'     => 'deposit',
				'total_price'      => 1000.0,
				'deposit_amount'   => 200.0,
				'remaining_amount' => 800.0,
				'rental_days'      => 3,
				'addon_lines'      => array(
					array(
						'title'      => 'Child seat × 2',
						'line_total' => 120.0,
					),
				),
			),
			$extra
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function transfer_data(array $extra = array()): array
	{
		return $this->rental_data(
			array_merge(
				array(
					'booking_type'       => 'transfer',
					'transfer_origin_id' => 7,
				),
				$extra
			)
		);
	}

	/**
	 * @param array<string, mixed> $booking_data
	 */
	private function add_rental(array $booking_data, float $charge = 200.0): void
	{
		$key = WC()->cart->add_to_cart(
			$this->product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => $booking_data,
				'mhmrentiva_booking_price'   => $charge,
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key, 'The rental could not be added to the cart.');
	}

	private function add_plain_product(): void
	{
		$product = new \WC_Product_Simple();
		$product->set_name('Sunglasses');
		$product->set_regular_price('25');
		$product->set_price('25');
		$product->save();

		$this->assertIsString(WC()->cart->add_to_cart($product->get_id(), 1), 'The product could not be added to the cart.');
	}

	private function checkout_html(): string
	{
		ob_start();
		CheckoutJourney::render_checkout();
		return (string) ob_get_clean();
	}

	private function thankyou_html(int $order_id): string
	{
		ob_start();
		CheckoutJourney::render_thankyou($order_id);
		return (string) ob_get_clean();
	}

	/**
	 * An order whose line items carry these `_mhmrentiva_booking_data` values
	 * (null: a plain product line), as checkout leaves it before the booking
	 * exists -- no `_mhmrentiva_booking_id` anywhere.
	 *
	 * @param array<int, mixed> $lines
	 */
	private function order_with_lines(array $lines, int $customer_id = 0): \WC_Order
	{
		$order = wc_create_order(array( 'customer_id' => $customer_id ));
		foreach ($lines as $meta) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_total(200.0);
			if (null !== $meta) {
				$item->add_meta_data('_mhmrentiva_booking_data', $meta);
			}
			$order->add_item($item);
		}
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * The 1-based position of the step item carrying aria-current="step", or 0.
	 */
	private static function current_step(string $html): int
	{
		preg_match_all('/<li class="rvs-steps__item[^"]*"([^>]*)>/', $html, $m);
		foreach ($m[1] as $i => $attrs) {
			if (str_contains($attrs, 'aria-current="step"')) {
				return $i + 1;
			}
		}

		return 0;
	}

	private static function plain(string $html): string
	{
		return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8')));
	}

	private static function money(float $amount): string
	{
		return self::plain(\MHMRentiva\Admin\Booking\Pricing\PriceDisplay::for_cart($amount)['html']);
	}

	// ------------------------------------------------------------- checkout

	public function test_journey_skips_non_rental_carts(): void
	{
		// Empty cart.
		$this->assertNull(WooCommerceBridge::rental_cart_data());
		$this->assertSame('', $this->checkout_html());

		// A plain product only.
		$this->add_plain_product();
		$this->assertSame('', $this->checkout_html(), 'A product cart has no journey.');

		// A rental beside a product.
		$this->add_rental($this->rental_data());
		$this->assertNull(WooCommerceBridge::rental_cart_data());
		$this->assertSame('', $this->checkout_html(), 'A mixed cart has no journey.');

		// Two rentals.
		WC()->cart->empty_cart();
		$this->add_rental($this->rental_data());
		$this->add_rental($this->rental_data(array( 'pickup_date' => '2026-12-01' )));
		$this->assertNull(WooCommerceBridge::rental_cart_data());
		$this->assertSame('', $this->checkout_html(), 'Two rentals have no single journey.');

		// A transfer.
		WC()->cart->empty_cart();
		$this->add_rental($this->transfer_data());
		$this->assertNull(WooCommerceBridge::rental_cart_data());
		$this->assertSame('', $this->checkout_html(), 'A transfer is the add-on\'s surface.');

		// Control: one rental, nothing else.
		WC()->cart->empty_cart();
		$this->add_rental($this->rental_data());
		$this->assertIsArray(WooCommerceBridge::rental_cart_data());
		$this->assertNotSame('', $this->checkout_html());
	}

	public function test_checkout_summary_uses_cart_snapshot(): void
	{
		// A snapshot at today's price: 300 a day, Saturday and Sunday at the
		// 1.2 weekend rate (1020), a child seat at 60 taken twice (120) = 1140;
		// 10% deposit. The cart re-quotes it, finds the same money and leaves
		// it as it is.
		$seat = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_addon', 'post_status' => 'publish', 'post_title' => 'Child seat' ));
		update_post_meta($seat, 'mhmrentiva_addon_price', '60');
		update_post_meta($seat, '_mhmrentiva_addon_pricing_type', 'per_booking');
		update_post_meta($seat, 'mhmrentiva_addon_enabled', '1');
		update_post_meta($seat, 'mhmrentiva_addon_required', '0');
		update_post_meta($seat, \MHMRentiva\Admin\Core\MetaKeys::ADDON_MAX_QUANTITY, '2');
		$this->add_rental(
			$this->rental_data(
				array(
					'total_price'      => 1140.0,
					'deposit_amount'   => 114.0,
					'remaining_amount' => 1026.0,
					'selected_addons'  => array( $seat ),
					'addon_quantities' => array( $seat => 2 ),
				)
			),
			114.0
		);
		$this->assertArrayNotHasKey(WooCommerceBridge::PRICE_UNCONFIRMED, current(WC()->cart->get_cart()), 'Sanity: the snapshot is the current price.');

		$html = $this->checkout_html();
		$text = self::plain($html);

		$this->assertStringContainsString('rvs-shell', $html);
		$this->assertSame(2, self::current_step($html), 'The checkout is step 2.');
		$this->assertStringNotContainsString('rvs-steps--compact', $html, 'The journey shows the full step bar on desktop, like the form.');
		$this->assertStringContainsString('Fiat Egea', $text);
		$this->assertStringContainsString('3 days', $text);
		$this->assertStringContainsString('Child seat × 2', $text);
		$this->assertStringContainsString(self::money(120.0), $text);
		// The rental row is the total less the add-ons, as the snapshot carries it.
		$this->assertStringContainsString('Rental, 3 days', $text);
		$this->assertStringContainsString(self::money(1020.0), $text);
		$this->assertStringContainsString(self::money(1140.0), $text);
		$this->assertStringContainsString(self::money(114.0), $text, 'Deposit row.');
		$this->assertStringContainsString(self::money(1026.0), $text, 'Due at pickup row.');

		// The summary reads the snapshot, so it shows what the cart charges: a
		// new daily price moves the open line (K3 Task 2.7, spec §7) and the
		// summary with it.
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '999');
		WC()->cart->calculate_totals();
		$moved = self::plain($this->checkout_html());
		$this->assertStringContainsString(self::money(3516.6), $moved, '999 + 1198.80 + 1198.80 + the seat 120.');
		$this->assertStringNotContainsString(self::money(1140.0), $moved);
	}

	public function test_quote_from_snapshot_maps_the_snapshot(): void
	{
		$quote = CheckoutJourney::quote_from_snapshot($this->rental_data());

		$this->assertSame(3, $quote->days);
		$this->assertSame(array(), $quote->day_lines);
		$this->assertSame(0.0, $quote->daily_price);
		$this->assertSame(1.0, $quote->base_multiplier);
		$this->assertSame(1.0, $quote->weekend_multiplier);
		$this->assertSame(0, $quote->weekend_days);
		$this->assertSame(0.0, $quote->weekend_surcharge);
		$this->assertSame(120.0, $quote->addon_total);
		$this->assertSame(880.0, $quote->rental_amount);
		$this->assertSame(1000.0, $quote->full_amount);
	}

	public function test_checkout_summary_follows_payment_type(): void
	{
		$this->add_rental($this->rental_data(array( 'payment_type' => 'full' )));

		$html = $this->checkout_html();
		$this->assertStringNotContainsString('rvs-breakdown__deposit', $html);
		$this->assertStringNotContainsString('rvs-breakdown__pickup', $html);

		$fragments = CheckoutJourney::order_review_fragments(
			array( '.woocommerce-checkout-review-order-table' => '<table class="woocommerce-checkout-review-order-table"></table>' )
		);

		$this->assertArrayHasKey('.woocommerce-checkout-review-order-table', $fragments, 'WooCommerce\'s own fragments stay.');
		$this->assertArrayHasKey('.rvs-journey__summary', $fragments);
		$this->assertStringStartsWith('<div class="rvs-journey__summary"', $fragments['.rvs-journey__summary']);
		$this->assertStringNotContainsString('rvs-breakdown__deposit', $fragments['.rvs-journey__summary']);

		// Back to deposit: the fragment names the deposit again.
		WC()->cart->empty_cart();
		$this->add_rental($this->rental_data());
		$fragments = CheckoutJourney::order_review_fragments(array());
		$this->assertStringContainsString('rvs-breakdown__deposit', $fragments['.rvs-journey__summary']);

		// No rental: the fragments come back untouched.
		WC()->cart->empty_cart();
		$this->assertSame(array( 'a' => 'b' ), CheckoutJourney::order_review_fragments(array( 'a' => 'b' )));
	}

	public function test_checkout_assets_are_enqueued_before_head(): void
	{
		$this->add_rental($this->rental_data());
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '[woocommerce_checkout]',
			)
		);
		$this->go_to(get_permalink($page));
		add_filter('woocommerce_is_checkout', '__return_true');
		add_action('wp_enqueue_scripts', array( WooCommerceBridge::class, 'enqueue_checkout_styles' ), 20);

		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		remove_action('wp_enqueue_scripts', array( WooCommerceBridge::class, 'enqueue_checkout_styles' ), 20);

		$this->assertTrue(wp_style_is('mhm-rentiva-rvs-forms', 'enqueued') || wp_style_is('mhm-rentiva-rvs-forms', 'done'));
		$this->assertTrue(wp_style_is('mhm-rentiva-rvs-booking', 'done'), 'The journey styles print in the head.');
		$this->assertMatchesRegularExpression('/<link[^>]+id=[\'"]mhm-rentiva-rvs-forms-css[\'"]/', $head);
	}

	public function test_checkout_assets_skip_a_non_rental_checkout(): void
	{
		$this->add_plain_product();
		add_filter('woocommerce_is_checkout', '__return_true');

		WooCommerceBridge::enqueue_checkout_styles();

		$this->assertFalse(wp_style_is('mhm-rentiva-rvs-forms', 'enqueued'));
	}

	// ------------------------------------------------------------- thank-you

	public function test_thankyou_reads_item_meta_before_booking_exists(): void
	{
		$order = $this->order_with_lines(array( $this->rental_data() ));
		$order->update_status('processing');
		$this->assertEmpty($order->get_meta('_mhmrentiva_booking_id'));

		$html = $this->thankyou_html($order->get_id());
		$text = self::plain($html);

		$this->assertSame(3, self::current_step($html), 'The thank-you page is step 3.');
		$this->assertSame(1, substr_count($html, 'rvs-journey__headline'), 'The page draws its own heading, once.');
		$this->assertLessThan(strpos($html, 'rvs-steps'), strpos($html, 'rvs-journey__headline'), 'The heading is above the steps.');
		$this->assertStringContainsString('Your booking', $text);
		$this->assertStringContainsString('Fiat Egea', $text);
		$this->assertStringContainsString(self::money(1000.0), $text);

		// No rental meta, non-array meta, no order at all: nothing, and no notice.
		$this->assertSame('', $this->thankyou_html($this->order_with_lines(array( null ))->get_id()));
		$this->assertSame('', $this->thankyou_html($this->order_with_lines(array( 'not-an-array' ))->get_id()));
		$this->assertSame('', $this->thankyou_html(999999));
		$this->assertSame('', $this->thankyou_html(0));
	}

	/**
	 * @dataProvider payment_steps
	 */
	public function test_the_payment_step_is_done_only_once_the_money_is_in(string $method, string $status, bool $paid, string $expected): void
	{
		$order = $this->order_with_lines(array( $this->rental_data() ));
		$order->set_payment_method($method);
		if ($paid) {
			$order->set_date_paid(time());
		}
		$order->set_status($status);
		$order->save();

		$this->assertStringContainsString($expected, $this->thankyou_html($order->get_id()));
	}

	/** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
	public static function payment_steps(): array
	{
		return array(
			'bank transfer on its way' => array( 'bacs', 'on-hold', false, 'Step 2 · Awaiting payment' ),
			'bank transfer confirmed'  => array( 'bacs', 'processing', true, 'Step 2 · Done' ),
			'card, not answered yet'   => array( 'stripe', 'pending', false, 'Step 2 · Awaiting payment' ),
			'card paid'                => array( 'stripe', 'processing', true, 'Step 2 · Done' ),
			'cash at the desk'         => array( 'cod', 'processing', true, 'Step 2 · Done' ),
		);
	}

	/** An online remainder: the page says where it will be paid, to the owner and to a guest. */
	public function test_an_online_remainder_says_where_it_is_paid(): void
	{
		$online = static fn (): string => 'online';
		add_filter('mhmrentiva_vehicle_remaining_policy', $online);
		$account = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));
		update_option('woocommerce_myaccount_page_id', $account);
		$customer = self::factory()->user->create();
		$year     = (string) ( (int) gmdate('Y') + 2 );
		$order    = $this->order_with_lines(array( $this->rental_data(array( 'pickup_date' => $year . '-11-06', 'dropoff_date' => $year . '-11-09' )) ), $customer);

		$this->assertStringNotContainsString('rvs-breakdown__how', $this->thankyou_html($order->get_id()), 'The deposit has not arrived: its reminder may never be sent.');

		$order->set_date_paid(time());
		$order->save();
		$guest = $this->thankyou_html($order->get_id());
		$this->assertStringContainsString('We will e-mail you a link to pay it one day before the deadline.', $guest);

		update_option('mhmrentiva_remaining_reminder_enabled', '0');
		$this->assertStringNotContainsString('rvs-breakdown__how', $this->thankyou_html($order->get_id()), 'The reminder is off: no e-mail is promised.');

		update_option('mhmrentiva_remaining_reminder_enabled', '1');
		\MHMRentiva\Admin\Settings\Core\SettingsCore::set('mhmrentiva_email_send_enabled', '0');
		$this->assertStringNotContainsString('rvs-breakdown__how', $this->thankyou_html($order->get_id()), 'The site sends no e-mail.');
		\MHMRentiva\Admin\Settings\Core\SettingsCore::set('mhmrentiva_email_send_enabled', '1');

		wp_set_current_user($customer);
		$owner = $this->thankyou_html($order->get_id());
		$this->assertStringContainsString('you can pay it on the booking page in My Account.', $owner);
		$this->assertStringNotContainsString('e-mail you a link', $owner);

		remove_filter('mhmrentiva_vehicle_remaining_policy', $online);
		$this->assertStringNotContainsString('rvs-breakdown__how', $this->thankyou_html($order->get_id()), 'Due at pickup says where by itself.');
		add_filter('mhmrentiva_vehicle_remaining_policy', $online);

		$order->set_status('cancelled');
		$order->save();
		$this->assertStringNotContainsString('rvs-breakdown__how', $this->thankyou_html($order->get_id()), 'A cancelled order has nothing left to pay.');
		remove_filter('mhmrentiva_vehicle_remaining_policy', $online);
	}

	public function test_thankyou_needs_rentals_only(): void
	{
		// Several rentals: one card each under one heading (browser K7, PR K final fixes).
		$two = $this->thankyou_html($this->order_with_lines(array( $this->rental_data(), $this->rental_data() ))->get_id());
		$this->assertSame(2, substr_count($two, 'rvs-journey__summary'), 'Two rentals, two cards.');
		$this->assertSame(1, substr_count($two, 'rvs-journey__headline'));

		$this->assertSame('', $this->thankyou_html($this->order_with_lines(array( $this->rental_data(), null ))->get_id()), 'Rental and product.');
		$this->assertSame('', $this->thankyou_html($this->order_with_lines(array( $this->transfer_data() ))->get_id()), 'Transfer.');
	}

	public function test_failed_order_does_not_mark_confirmation(): void
	{
		$order = $this->order_with_lines(array( $this->rental_data() ));
		$order->update_status('failed');

		$html = $this->thankyou_html($order->get_id());

		$this->assertSame(2, self::current_step($html), 'A failed payment is still on step 2.');
		$this->assertStringNotContainsString('rvs-journey__headline', $html, 'A failed payment does not say the booking is received.');
		$this->assertStringContainsString('rvs-journey__summary', $html);
	}

	public function test_my_bookings_link_only_for_the_logged_in_owner(): void
	{
		$account = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));
		update_option('woocommerce_myaccount_page_id', $account);
		$url = wc_get_account_endpoint_url(AccountController::get_endpoint_slug('bookings', 'rentiva-bookings'));

		// Guest order, nobody logged in.
		wp_set_current_user(0);
		$guest = $this->order_with_lines(array( $this->rental_data() ));
		$html  = $this->thankyou_html($guest->get_id());
		$this->assertNotSame('', $html);
		$this->assertStringNotContainsString('My bookings', $html);

		// The owner.
		$owner = self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($owner);
		$own  = $this->order_with_lines(array( $this->rental_data() ), $owner);
		$html = $this->thankyou_html($own->get_id());
		$this->assertStringContainsString('My bookings', $html);
		$this->assertStringContainsString('href="' . esc_url($url) . '"', $html);

		// The account page is no page a customer can open.
		wp_update_post(array( 'ID' => $account, 'post_status' => 'draft' ));
		$this->assertStringNotContainsString('My bookings', $this->thankyou_html($own->get_id()), 'My Account is a draft.');
		update_option('woocommerce_myaccount_page_id', 0);
		$this->assertStringNotContainsString('My bookings', $this->thankyou_html($own->get_id()), 'No My Account page.');
		wp_update_post(array( 'ID' => $account, 'post_status' => 'publish' ));
		update_option('woocommerce_myaccount_page_id', $account);

		// Someone else, logged in.
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'customer' )));
		$this->assertStringNotContainsString('My bookings', $this->thankyou_html($own->get_id()));
		$this->assertStringNotContainsString('My bookings', $this->thankyou_html($guest->get_id()));
	}

	public function test_thankyou_assets_are_enqueued_for_a_rental_order(): void
	{
		$order = $this->order_with_lines(array( $this->rental_data() ));
		add_filter('woocommerce_is_order_received_page', '__return_true');
		$this->visit('order-received', $order);

		WooCommerceBridge::enqueue_checkout_styles();

		$this->assertTrue(wp_style_is('mhm-rentiva-rvs-booking', 'enqueued'));

		$GLOBALS['wp_styles']                       = null;
		$this->visit('order-received', $this->order_with_lines(array( null )));
		WooCommerceBridge::enqueue_checkout_styles();
		$this->assertFalse(wp_style_is('mhm-rentiva-rvs-booking', 'enqueued'));
	}

	// ------------------------------------------------------------- admin notice

	private function notice_html(): string
	{
		ob_start();
		CheckoutJourney::block_checkout_notice();
		return (string) ob_get_clean();
	}

	private function use_checkout_page(string $content): void
	{
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		update_option('woocommerce_checkout_page_id', $page);
	}

	public function test_block_checkout_warns_admin_only(): void
	{
		// R19: the block no longer breaks the journey (R4), so the notice says what
		// the customer gets instead of asking for the shortcode.
		$warning = 'MHM Rentiva shows the classic cart';

		$cart_page = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '[woocommerce_cart]' ));
		update_option('woocommerce_cart_page_id', $cart_page);
		$this->use_checkout_page('<!-- wp:woocommerce/checkout /-->');

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		set_current_screen('edit-mhmrentiva_vehicle');
		$this->assertStringContainsString($warning, $this->notice_html(), 'Rentiva screen.');

		set_current_screen('plugins');
		$this->assertStringContainsString($warning, $this->notice_html(), 'Plugins screen.');

		set_current_screen('dashboard');
		$this->assertSame('', $this->notice_html(), 'Not on unrelated screens.');

		set_current_screen('edit-mhmrentiva_vehicle');
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'subscriber' )));
		$this->assertSame('', $this->notice_html(), 'Not for a subscriber.');

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->use_checkout_page('<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->');
		$this->assertSame('', $this->notice_html(), 'Classic pages need no notice.');

		wp_update_post(array( 'ID' => $cart_page, 'post_content' => '<!-- wp:woocommerce/cart /-->' ));
		$this->assertStringContainsString($warning, $this->notice_html(), 'A Cart block alone.');

		set_current_screen('front');
	}

	/**
	 * The notice only informs, so an administrator who has read it can put it
	 * away: a nonce'd link records the choice for that user alone, and the
	 * notice stays away on every screen for them; another administrator still
	 * sees it.
	 */
	public function test_block_checkout_notice_can_be_dismissed_per_user(): void
	{
		$warning = 'MHM Rentiva shows the classic cart';
		$this->use_checkout_page('<!-- wp:woocommerce/checkout /-->');
		$first  = self::factory()->user->create(array( 'role' => 'administrator' ));
		$second = self::factory()->user->create(array( 'role' => 'administrator' ));
		set_current_screen('edit-mhmrentiva_vehicle');

		wp_set_current_user($first);
		$html = $this->notice_html();
		$this->assertStringContainsString($warning, $html);
		$this->assertMatchesRegularExpression('/admin-post\.php\?action=' . CheckoutJourney::DISMISS_NOTICE_ACTION . '[^"]*_wpnonce=/', html_entity_decode($html), 'The notice carries a nonce\'d dismiss link.');

		$_REQUEST['_wpnonce'] = wp_create_nonce(CheckoutJourney::DISMISS_NOTICE_ACTION);
		add_filter('wp_redirect', '__return_false');
		CheckoutJourney::handle_dismiss_notice();
		remove_filter('wp_redirect', '__return_false');
		unset($_REQUEST['_wpnonce']);

		$this->assertSame('', $this->notice_html(), 'Dismissed: gone for this administrator.');
		global $wpdb;
		$this->assertSame('1', get_user_meta($first, $wpdb->get_blog_prefix() . CheckoutJourney::DISMISS_NOTICE_META, true), 'Stored for this site only.');
		set_current_screen('plugins');
		$this->assertSame('', $this->notice_html(), 'Gone on the Plugins screen too.');

		wp_set_current_user($second);
		$this->assertStringContainsString($warning, $this->notice_html(), 'Another administrator still sees it.');

		set_current_screen('front');
	}

	public function test_block_checkout_notice_dismiss_needs_a_nonce(): void
	{
		$admin = self::factory()->user->create(array( 'role' => 'administrator' ));
		wp_set_current_user($admin);
		$_REQUEST['_wpnonce'] = 'not-a-nonce';
		add_filter('wp_die_handler', static fn () => static function (): void {
			throw new \RuntimeException('died');
		});
		try {
			CheckoutJourney::handle_dismiss_notice();
			$this->fail('A request without a valid nonce must stop.');
		} catch (\RuntimeException $e) {
			$this->assertSame('died', $e->getMessage());
		} finally {
			unset($_REQUEST['_wpnonce']);
		}
		$this->assertFalse(get_user_option(CheckoutJourney::DISMISS_NOTICE_META, $admin));
	}

	/** A valid nonce is not enough: the user must also manage options. */
	public function test_block_checkout_notice_dismiss_refuses_a_user_without_manage_options(): void
	{
		$editor = self::factory()->user->create(array( 'role' => 'editor' ));
		wp_set_current_user($editor);
		$_REQUEST['_wpnonce'] = wp_create_nonce(CheckoutJourney::DISMISS_NOTICE_ACTION);
		add_filter('wp_die_handler', static fn () => static function (): void {
			throw new \RuntimeException('died');
		});
		try {
			CheckoutJourney::handle_dismiss_notice();
			$this->fail('A user without manage_options must be refused.');
		} catch (\RuntimeException $e) {
			$this->assertSame('died', $e->getMessage());
		} finally {
			unset($_REQUEST['_wpnonce']);
		}
		$this->assertFalse(get_user_option(CheckoutJourney::DISMISS_NOTICE_META, $editor));
	}
}
