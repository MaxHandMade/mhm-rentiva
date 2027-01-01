<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Pricing\RentalQuote;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\VehicleDetailsView;
use MHMRentiva\Admin\Payment\Remaining\RemainingCopy;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * The surfaces that print an online remainder's deadline, each on an online
 * booking and on a pickup booking, and the cases around them: a booking keeps
 * its frozen deadline when the site's terms change, a vehicle without a deposit
 * promises nothing, a pickup time with seconds still gets its deadline, and
 * the date is shown in the site's time zone on a day the clocks change.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingCopy
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountDashboardView
 */
final class RemainingCopySurfacesTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const DEADLINE_GMT = '2031-03-09 10:00:00';

	private int $customer_id;

	private int $vehicle_id;

	/** @var list<int> */
	private array $online_vehicles = array();

	/** @var array<string, mixed>|null */
	private ?array $settings = null;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();

		$this->customer_id = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($this->customer_id);
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));

		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10, 2);
		add_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
	}

	public function tearDown(): void
	{
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'policy_filter' ), 10);
		remove_filter('pre_option_mhmrentiva_settings', array( $this, 'settings_filter' ));
		update_option('timezone_string', '');
		wp_set_current_user(0);
		parent::tearDown();
	}

	/**
	 * @param mixed $policy
	 * @return mixed
	 */
	public function policy_filter($policy, $vehicle_id)
	{
		return in_array( (int) $vehicle_id, $this->online_vehicles, true) ? 'online' : $policy;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public function settings_filter($value)
	{
		return null === $this->settings ? $value : $this->settings;
	}

	private function booking(bool $online, string $payment_status = 'paid'): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($id, '_mhmrentiva_customer_user_id', $this->customer_id);
		update_post_meta($id, '_mhmrentiva_vehicle_id', (string) $this->vehicle_id);
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($id, '_mhmrentiva_payment_type', 'deposit');
		update_post_meta($id, '_mhmrentiva_payment_status', $payment_status);
		update_post_meta($id, '_mhmrentiva_total_price', '1000');
		update_post_meta($id, '_mhmrentiva_deposit_amount', '100');
		update_post_meta($id, '_mhmrentiva_remaining_amount', '900');
		update_post_meta($id, '_mhmrentiva_rental_days', '3');
		if ($online) {
			update_post_meta($id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
			update_post_meta($id, RemainingFreeze::DEADLINE_META, self::DEADLINE_GMT);
		}

		return $id;
	}

	private function date_text(): string
	{
		return wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) strtotime(self::DEADLINE_GMT . ' UTC'));
	}

	/**
	 * A rental order of the booking, as the checkout leaves it.
	 *
	 * @param array<string, mixed> $extra
	 */
	private function order_for(int $booking_id, string $method, string $status, array $extra = array()): \WC_Order
	{
		$snapshot = array_merge(
			array(
				'vehicle_id'         => $this->vehicle_id,
				'pickup_date'        => '2031-03-10',
				'pickup_time'        => '10:00',
				'dropoff_date'       => '2031-03-13',
				'dropoff_time'       => '10:00',
				'payment_type'       => 'deposit',
				'deposit_amount'     => 100.0,
				'remaining_amount'   => 900.0,
				'deposit_percentage' => 10.0,
				'total_price'        => 1000.0,
				'rental_days'        => 3,
				'selected_addons'    => array(),
			),
			$extra
		);

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('100'));
		$item->set_quantity(1);
		$item->set_total(100.0);
		$item->add_meta_data('_mhmrentiva_booking_data', $snapshot);
		$order->add_item($item);
		$order->set_payment_method($method);
		$order->calculate_totals();
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->set_status($status);
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function order_total_label(\WC_Order $order): string
	{
		$method = new ReflectionMethod(RentalMoneyLabels::class, 'thankyou_total_label');

		return (string) $method->invoke(null, $order->get_id());
	}

	private function bank_transfer(\WC_Order $order): string
	{
		ob_start();
		RentalCheckoutLook::render_bank_transfer($order->get_id());

		return (string) ob_get_clean();
	}

	// ------------------------------------------------------ order label

	public function test_order_total_label_names_the_deadline_of_an_online_booking(): void
	{
		$order = $this->order_for($this->booking(true), 'cod', 'processing');

		$this->assertSame('Online by ' . $this->date_text() . ':', $this->order_total_label($order));
	}

	public function test_order_total_label_of_a_pickup_booking_is_todays_copy(): void
	{
		$order = $this->order_for($this->booking(false), 'cod', 'processing');

		$this->assertSame('Deposit due at pickup:', $this->order_total_label($order));
	}

	// -------------------------------------------------- dashboard card

	public function test_dashboard_card_names_the_deadline_of_an_online_booking(): void
	{
		$id = $this->booking(true);
		$this->create_paid_order_for_booking($id, '100');

		$card = AccountDashboardView::next_card($id);

		$this->assertSame('Online by ' . $this->date_text(), $card['payment']['label']);
		$this->assertSame('Deposit paid', $card['payment']['note']);
	}

	public function test_dashboard_card_of_a_pickup_booking_is_todays_copy(): void
	{
		$id = $this->booking(false);
		$this->create_paid_order_for_booking($id, '100');

		$this->assertSame('Due at pickup', AccountDashboardView::next_card($id)['payment']['label']);
	}

	// ------------------------------------------------ booking detail

	public function test_booking_detail_payment_line_names_the_deadline_of_an_online_booking(): void
	{
		$id = $this->booking(true);
		$this->create_paid_order_for_booking($id, '100');

		$html = AccountRenderer::render_booking_detail($id, true);

		$this->assertMatchesRegularExpression('/rvs-account-detail__payline">Deposit paid, [^<]*remaining\. Online by ' . preg_quote(esc_html($this->date_text()), '/') . '</', $html);
		$this->assertStringNotContainsString('due at pickup', $html);
	}

	public function test_booking_detail_payment_line_of_a_pickup_booking_is_todays_copy(): void
	{
		$id = $this->booking(false);
		$this->create_paid_order_for_booking($id, '100');

		$html = AccountRenderer::render_booking_detail($id, true);

		$this->assertMatchesRegularExpression('/rvs-account-detail__payline">Deposit paid, [^<]*due at pickup</', $html);
		$this->assertStringNotContainsString('Online by', $html);
	}

	// ------------------------------------------------- bank transfer

	public function test_bank_transfer_page_names_the_deadline_and_the_loss_of_an_online_booking(): void
	{
		$order = $this->order_for($this->booking(true, 'pending'), 'bacs', 'on-hold');

		$html = $this->bank_transfer($order);

		$this->assertStringContainsString('Online by ' . $this->date_text(), $html);
		$this->assertStringContainsString('the booking is cancelled and the deposit is not refunded.', $html);
		$this->assertStringNotContainsString('Due at pickup', $html);
	}

	public function test_bank_transfer_page_of_a_pickup_booking_is_todays_copy(): void
	{
		$html = $this->bank_transfer($this->order_for($this->booking(false, 'pending'), 'bacs', 'on-hold'));

		$this->assertStringContainsString('Due at pickup', $html);
		$this->assertStringNotContainsString('Online by', $html);
		$this->assertStringNotContainsString('not refunded', $html);
	}

	private function own_bank_transfer(int $booking_id): string
	{
		// My Account opens: the upload is offered or not for the booking's own reason.
		update_option('woocommerce_myaccount_page_id', self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' )));
		update_post_meta($booking_id, '_mhmrentiva_status', 'pending_payment');
		$order = $this->order_for($booking_id, 'bacs', 'on-hold');
		$order->set_customer_id($this->customer_id);
		$order->save();

		return $this->bank_transfer($order);
	}

	public function test_bank_transfer_page_offers_no_receipt_upload_on_an_online_booking(): void
	{
		$html = $this->own_bank_transfer($this->booking(true, 'pending'));

		$this->assertStringNotContainsString('Upload receipt', $html);
		$this->assertStringNotContainsString('Upload the receipt in My Account', $html);
		$this->assertStringContainsString('Email us the receipt', $html);
	}

	public function test_bank_transfer_page_of_a_pickup_booking_still_offers_the_receipt_upload(): void
	{
		$html = $this->own_bank_transfer($this->booking(false, 'pending'));

		$this->assertStringContainsString('Upload receipt', $html);
	}

	public function test_bank_transfer_page_uses_the_frozen_deadline_after_settings_change(): void
	{
		$id    = $this->booking(true, 'pending');
		$order = $this->order_for($id, 'bacs', 'on-hold');

		// The vehicle is back on pickup and the free-cancellation window is longer.
		$this->settings = array( 'mhmrentiva_booking_cancellation_deadline_hours' => 72 );
		$html           = $this->bank_transfer($order);

		$this->assertStringContainsString('Online by ' . $this->date_text(), $html);
		$this->assertStringNotContainsString('Due at pickup', $html);

		// And a pickup booking is not turned into an online one by a vehicle that went online later.
		$this->online_vehicles[] = $this->vehicle_id;
		$pickup                  = $this->bank_transfer($this->order_for($this->booking(false, 'pending'), 'bacs', 'on-hold'));
		$this->assertStringContainsString('Due at pickup', $pickup);
		$this->assertStringNotContainsString('Online by', $pickup);
	}

	// ------------------------------------------------- no deposit, time

	public function test_online_vehicle_without_deposit_shows_no_loss_sentence(): void
	{
		$this->online_vehicles[] = $this->vehicle_id;
		$snap                    = array(
			'vehicle_id'   => $this->vehicle_id,
			'pickup_date'  => '2031-03-10',
			'pickup_time'  => '10:00',
			'rental_days'  => 2,
			'total_price'  => 1000,
			'payment_type' => 'full',
		);

		$html = (string) \MHMRentiva\Admin\Core\Utilities\Templates::render('partials/rvs/breakdown', array( 'breakdown' => CheckoutJourney::breakdown_of($snap) ), true);
		$this->assertStringNotContainsString('not refunded', $html);
		$this->assertStringNotContainsString('Online by', $html);

		$quote = new RentalQuote(2, array(), 500.0, 1.0, 1.0, 0, 0.0, 1000.0, 0.0, 1000.0);
		$form  = (string) \MHMRentiva\Admin\Core\Utilities\Templates::render('partials/rvs/breakdown', array( 'breakdown' => RvsBreakdown::from_quote($quote, 0.0, array(), 0.0, RemainingCopy::deadline_before_booking($this->vehicle_id, 1930000000)) ), true);
		$this->assertStringNotContainsString('not refunded', $form);
	}

	public function test_pickup_time_with_seconds_still_gets_the_deadline(): void
	{
		$this->online_vehicles[] = $this->vehicle_id;
		$snap                    = array(
			'vehicle_id'     => $this->vehicle_id,
			'pickup_date'    => '2031-03-10',
			'pickup_time'    => '10:00:00',
			'rental_days'    => 2,
			'total_price'    => 1000,
			'deposit_amount' => 100,
			'payment_type'   => 'deposit',
		);

		$on_pickup = CheckoutJourney::breakdown_of($snap)['on_pickup'];

		$this->assertIsArray($on_pickup);
		$this->assertArrayHasKey('due_label', $on_pickup);
	}

	public function test_a_snapshot_without_a_pickup_time_shows_the_deadline_the_booking_will_freeze(): void
	{
		update_option('date_format', 'Y-m-d');
		update_option('time_format', 'H:i');
		$this->online_vehicles[] = $this->vehicle_id;
		$snap                    = array(
			'vehicle_id'     => $this->vehicle_id,
			'pickup_date'    => '2031-03-10',
			'rental_days'    => 2,
			'total_price'    => 1000,
			'deposit_amount' => 100,
			'payment_type'   => 'deposit',
		);

		// No time on the snapshot: the cancellation window's own fallback
		// pickup time, 10:00, as the booking's frozen deadline will use.
		$this->assertSame('Online by 2031-03-09 10:00', CheckoutJourney::breakdown_of($snap)['on_pickup']['due_label']);
	}

	public function test_deadline_shown_in_site_time_on_a_dst_day(): void
	{
		update_option('timezone_string', 'America/New_York');
		update_option('date_format', 'Y-m-d');
		update_option('time_format', 'H:i');

		// 08:00 UTC on the day the clocks go forward is 04:00 local (UTC-4),
		// not 03:00 (UTC-5).
		$id = $this->booking(true);
		update_post_meta($id, RemainingFreeze::DEADLINE_META, '2031-03-09 08:00:00');
		$this->assertSame('Online by 2031-03-09 04:00', RemainingCopy::due_label($id));
		$this->assertSame(
			'If the remainder is not paid by 2031-03-09 04:00, the booking is cancelled and the deposit is not refunded.',
			RemainingCopy::loss_sentence_for($id)
		);

		// Before a booking exists: pickup 10:00 local on the 10th, 24 hours earlier.
		$this->online_vehicles[] = $this->vehicle_id;
		$snap                    = array(
			'vehicle_id'     => $this->vehicle_id,
			'pickup_date'    => '2031-03-10',
			'pickup_time'    => '10:00',
			'rental_days'    => 2,
			'total_price'    => 1000,
			'deposit_amount' => 100,
			'payment_type'   => 'deposit',
		);
		$this->assertSame('Online by 2031-03-09 10:00', CheckoutJourney::breakdown_of($snap)['on_pickup']['due_label']);
	}

	// ------------------------------------------- vehicle page conditions

	public function test_vehicle_conditions_say_the_rest_is_paid_online_on_an_online_vehicle(): void
	{
		$this->settings          = array(
			'mhmrentiva_rental_deposit_type'                 => 'percentage',
			'mhmrentiva_rental_deposit_rate'                 => 30,
			'mhmrentiva_booking_cancellation_deadline_hours' => 24,
		);
		$this->online_vehicles[] = $this->vehicle_id;

		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1500');
		$deposit = VehicleDetailsView::build($this->vehicle_id, array(), array())['conditions'][0];

		$this->assertSame('Paid when booking; the rest online before the free cancellation period ends.', $deposit['text']);
	}

	public function test_vehicle_conditions_of_a_pickup_vehicle_are_todays_copy(): void
	{
		$this->settings = array(
			'mhmrentiva_rental_deposit_type'                 => 'percentage',
			'mhmrentiva_rental_deposit_rate'                 => 30,
			'mhmrentiva_booking_cancellation_deadline_hours' => 24,
		);

		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '1500');
		$deposit = VehicleDetailsView::build($this->vehicle_id, array(), array())['conditions'][0];

		$this->assertSame('Paid when booking; the rest at pickup.', $deposit['text']);
	}

	// ----------------------------------------- checkout payment options

	private function checkout_payment_options(bool $online): string
	{
		if ($online) {
			$this->online_vehicles[] = $this->vehicle_id;
		}
		$product = $this->ensure_booking_product('100');
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart(
			$product->get_id(),
			1,
			0,
			array(),
			array(
				'mhmrentiva_booking_data'    => array(
					'vehicle_id'         => $this->vehicle_id,
					'pickup_date'        => '2031-03-10',
					'pickup_time'        => '10:00',
					'dropoff_date'       => '2031-03-13',
					'dropoff_time'       => '10:00',
					'payment_type'       => 'deposit',
					'deposit_amount'     => 100.0,
					'remaining_amount'   => 900.0,
					'deposit_percentage' => 10.0,
					'total_price'        => 1000.0,
					'rental_days'        => 3,
					'selected_addons'    => array(),
				),
				'mhmrentiva_booking_price'   => 100.0,
				'mhmrentiva_booking_pending' => true,
			)
		);

		ob_start();
		WooCommerceBridge::display_payment_type_field();
		$html = (string) ob_get_clean();
		WC()->cart->empty_cart();

		return $html;
	}

	public function test_checkout_deposit_option_says_the_rest_is_paid_online_on_an_online_booking(): void
	{
		$html = $this->checkout_payment_options(true);

		$this->assertStringContainsString('Pay the deposit now and the remaining amount online before the free cancellation period ends', $html);
		$this->assertStringNotContainsString('at vehicle delivery', $html);
	}

	public function test_checkout_deposit_option_of_a_pickup_booking_is_todays_copy(): void
	{
		$this->assertStringContainsString('Pay deposit for booking, pay remaining amount at vehicle delivery', $this->checkout_payment_options(false));
	}
}
