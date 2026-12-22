<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * K3 PR 1 (spec §4): the rental-duration rule refuses a rental at each of the
 * four points before payment (add to cart, cart check, classic checkout, Store
 * API cart errors); the rule a line passed is recorded on its order line; a
 * paid order is never refused -- a rule that rose after checkout, or could
 * not be read, leaves a booking note instead.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class MinDaysCartTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const ROSE_NOTE = 'Minimum rental days rose from 2 to 5 after checkout validation';

	private \WC_Product $product;

	private int $vehicle_id;

	/** @var list<callable> */
	private array $filters = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product    = $this->ensure_booking_product('100');
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		$this->set_min_days(2);
		// Every day at the daily rate: the unmigrated weekend surcharge would
		// reprice the line whenever the pickup lands on a weekend.
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());

		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter('mhmrentiva_min_rental_days', $filter, 10);
		}
		$this->filters = array();
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		if (function_exists('wc_clear_notices')) {
			wc_clear_notices();
		}
		delete_option(PricingCalendarStore::OPTION);
		delete_option(PricingCalendarStore::FLAG);
		PricingCalendarStore::forget();
		parent::tearDown();
	}

	private function set_min_days(int $min): void
	{
		$settings                                       = get_option('mhmrentiva_settings', array());
		$settings                                       = is_array($settings) ? $settings : array();
		$settings['mhmrentiva_vehicle_min_rental_days'] = $min;
		$settings['mhmrentiva_vehicle_max_rental_days'] = 30;
		update_option('mhmrentiva_settings', $settings);
	}

	private function date(int $days_ahead): string
	{
		return gmdate('Y-m-d', strtotime('+' . $days_ahead . ' days'));
	}

	/**
	 * A rental snapshot of $days charged days, paid in full.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function booking_data(int $days, array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'          => $this->vehicle_id,
				'pickup_date'         => $this->date(10),
				'pickup_time'         => '10:00',
				'dropoff_date'        => $this->date(10 + $days),
				'dropoff_time'        => '10:00',
				'guests'              => 1,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551234567',
				'payment_type'        => 'full',
				'deposit_amount'      => 100.0 * $days,
				'remaining_amount'    => 0,
				'payment_display'     => 'Full Payment',
				'total_price'         => 100.0 * $days,
				'rental_days'         => $days,
				'selected_addons'     => array(),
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
				'mhmrentiva_booking_price'   => (float) $booking_data['total_price'],
				'mhmrentiva_booking_pending' => true,
			)
		);
		$this->assertIsString($key);
	}

	/**
	 * @return list<string>
	 */
	private function error_notices(): array
	{
		return array_map(
			static fn($notice): string => is_array($notice) ? (string) $notice['notice'] : (string) $notice,
			wc_get_notices('error')
		);
	}

	private function store_api_errors(): \WP_Error
	{
		$errors = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);

		return $errors;
	}

	private function throw_on_min_days_read(): void
	{
		$filter = static function (): int {
			throw new \RuntimeException('Rule store unreadable');
		};
		add_filter('mhmrentiva_min_rental_days', $filter, 10, 0);
		$this->filters[] = $filter;
	}

	/**
	 * A placed order whose one line carries the snapshot, as checkout leaves it.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	private function order_with_line(array $booking_data, ?string $rules_validated, string $status = 'pending'): \WC_Order
	{
		$total = (float) $booking_data['total_price'];
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->product);
		$item->set_quantity(1);
		$item->set_subtotal($total);
		$item->set_total($total);
		$item->add_meta_data('_mhmrentiva_booking_data', $booking_data);
		$item->add_meta_data('_mhmrentiva_booking_pending', true);
		$item->add_meta_data('_mhmrentiva_booking_price', $total);
		if (null !== $rules_validated) {
			$item->add_meta_data('_mhmrentiva_rules_validated', $rules_validated);
		}
		$order->add_item($item);
		$order->calculate_totals();
		$order->set_status($status);
		$order->save();

		return $order;
	}

	private function booking_of(\WC_Order $order): int
	{
		return (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');
	}

	/**
	 * @return list<string>
	 */
	private function rule_notes(int $booking_id): array
	{
		$history = get_post_meta($booking_id, '_mhmrentiva_booking_history', true);
		$notes   = array();
		foreach (is_array($history) ? $history : array() as $entry) {
			if (is_array($entry) && 'rule_changed' === ( $entry['type'] ?? '' )) {
				$notes[] = (string) $entry['note'];
			}
		}

		return $notes;
	}

	// ------------------------------------------------------ before payment

	public function test_add_to_cart_refuses_short_rental(): void
	{
		$this->set_min_days(3);

		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->booking_data(1), 100.0));

		$this->assertCount(0, WC()->cart->get_cart());
		$this->assertContains('Minimum rental period is 3 days.', $this->error_notices());
	}

	public function test_transfer_line_is_exempt(): void
	{
		$this->set_min_days(3);
		$transfer = $this->booking_data(1, array( 'booking_type' => 'transfer' ));

		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($transfer, 100.0));
		$this->assertCount(1, WC()->cart->get_cart());

		WooCommerceBridge::validate_cart_availability();
		WooCommerceBridge::validate_checkout_availability();
		$this->assertCount(1, WC()->cart->get_cart());
		$this->assertSame(array(), $this->error_notices());
		$this->assertFalse($this->store_api_errors()->has_errors());

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$line  = array_values(WC()->cart->get_cart())[0];
		WooCommerceBridge::add_order_item_meta($item, $line['key'], $line, $order);
		$this->assertSame('', $item->get_meta('_mhmrentiva_rules_validated'), 'A transfer line records no rental rule.');
	}

	public function test_cart_check_removes_line_when_rule_rose(): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->booking_data(2), 200.0));
		$this->assertCount(1, WC()->cart->get_cart());

		$this->set_min_days(5);
		WooCommerceBridge::validate_cart_availability();

		$this->assertCount(0, WC()->cart->get_cart());
		$this->assertContains('Minimum rental period is 5 days.', $this->error_notices());
	}

	public function test_store_api_cart_errors_reports_min_days(): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($this->booking_data(2), 200.0));

		$this->set_min_days(5);
		$errors = $this->store_api_errors();

		$this->assertSame(array( 'mhmrentiva_booking_refused' ), $errors->get_error_codes());
		$this->assertSame('Minimum rental period is 5 days.', $errors->get_error_message('mhmrentiva_booking_refused'));
	}

	public function test_each_pre_payment_point_refuses_separately(): void
	{
		// 1. Add to cart, alone.
		$this->set_min_days(3);
		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->booking_data(2), 200.0), 'Add to cart.');
		$this->assertContains('Minimum rental period is 3 days.', $this->error_notices());

		// The other three each meet a line that went past the first point.
		$points = array(
			'woocommerce_check_cart_items'  => static function (): void {
				WooCommerceBridge::validate_cart_availability();
			},
			'woocommerce_checkout_process'  => static function (): void {
				WooCommerceBridge::validate_checkout_availability();
			},
			'woocommerce_store_api_cart_errors' => function (): void {
				$errors = $this->store_api_errors();
				foreach ($errors->get_error_messages('mhmrentiva_booking_refused') as $message) {
					wc_add_notice($message, 'error');
				}
			},
		);

		foreach ($points as $name => $run) {
			WC()->cart->empty_cart();
			wc_clear_notices();
			$this->put_in_cart($this->booking_data(2));

			$run();

			$this->assertContains('Minimum rental period is 3 days.', $this->error_notices(), $name);
			$this->assertCount(1, $this->error_notices(), $name . ': one refusal, from this point alone.');
		}

		// The rule met: no point refuses.
		$this->set_min_days(2);
		foreach ($points as $name => $run) {
			WC()->cart->empty_cart();
			wc_clear_notices();
			$this->put_in_cart($this->booking_data(2));

			$run();

			$this->assertSame(array(), $this->error_notices(), $name);
		}
	}

	// ------------------------------------------------------------ order line

	public function test_order_line_records_validated_min_days(): void
	{
		$this->set_min_days(3);
		$this->put_in_cart($this->booking_data(3));
		$line = array_values(WC()->cart->get_cart())[0];

		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		WooCommerceBridge::add_order_item_meta($item, $line['key'], $line, $order);

		$this->assertSame('{"min_days":3}', $item->get_meta('_mhmrentiva_rules_validated'));
	}

	// ------------------------------------------------------------ after payment

	public function test_paid_order_never_refused_rule_rose_after_cart(): void
	{
		$order = $this->order_with_line($this->booking_data(2), '{"min_days":2}');
		$this->set_min_days(5);

		WooCommerceBridge::create_booking_from_order($order->get_id());

		$booking_id = $this->booking_of($order);
		$this->assertGreaterThan(0, $booking_id, 'The paid rental is booked.');
		$this->assertSame(array( self::ROSE_NOTE ), $this->rule_notes($booking_id));
		$this->assertNotSame('cancelled', wc_get_order($order->get_id())->get_status());
	}

	public function test_fallback_path_creates_booking_with_note(): void
	{
		$order = $this->order_with_line($this->booking_data(2), '{"min_days":2,"revision":"r-later"}', 'processing');
		$this->set_min_days(5);

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$booking_id = $this->booking_of($order);
		$this->assertGreaterThan(0, $booking_id, 'The fallback books the paid rental.');
		$this->assertSame(array( self::ROSE_NOTE ), $this->rule_notes($booking_id));
		$this->assertSame('processing', wc_get_order($order->get_id())->get_status());
	}

	public function test_paid_order_creates_booking_when_rule_read_throws(): void
	{
		$order = $this->order_with_line($this->booking_data(2), '{"min_days":2}');
		$this->throw_on_min_days_read();

		WooCommerceBridge::create_booking_from_order($order->get_id());

		$booking_id = $this->booking_of($order);
		$this->assertGreaterThan(0, $booking_id, 'An unreadable rule never stops a paid booking.');
		$notes = $this->rule_notes($booking_id);
		$this->assertCount(1, $notes);
		$this->assertStringContainsString('could not be read', $notes[0]);
		$this->assertStringContainsString('(validated: 2)', $notes[0]);
	}

	public function test_paid_booking_stands_when_rule_note_cannot_be_written(): void
	{
		$order = $this->order_with_line($this->booking_data(2), '{"min_days":2}');
		$this->set_min_days(5);

		// Only the rule note's write fails; the booking's own history note
		// (written inside the creation transaction) goes through.
		$filter = static function ($check, $object_id, $meta_key, $meta_value) {
			unset($object_id);
			if ('_mhmrentiva_booking_history' === $meta_key && is_array($meta_value)) {
				foreach ($meta_value as $entry) {
					if (is_array($entry) && 'rule_changed' === ( $entry['type'] ?? '' )) {
						throw new \RuntimeException('History write failed');
					}
				}
			}
			return $check;
		};
		add_filter('update_post_metadata', $filter, 10, 4);
		try {
			WooCommerceBridge::create_booking_from_order($order->get_id());
		} finally {
			remove_filter('update_post_metadata', $filter, 10);
		}

		$booking_id = $this->booking_of($order);
		$this->assertGreaterThan(0, $booking_id, 'A failed note never takes a paid booking back.');
		$this->assertSame('publish', get_post_status($booking_id));
		$this->assertSame(array(), $this->rule_notes($booking_id));
	}

	public function test_cart_check_keeps_line_when_rule_read_throws(): void
	{
		$this->put_in_cart($this->booking_data(2));
		$this->throw_on_min_days_read();

		WooCommerceBridge::validate_cart_availability();

		$this->assertCount(1, WC()->cart->get_cart(), 'An unreadable rule is not a broken one: the line stays.');
		$this->assertSame(array( 'The rental period could not be checked. Please try again.' ), $this->error_notices());

		// The other three points still refuse it.
		wc_clear_notices();
		WooCommerceBridge::validate_checkout_availability();
		$this->assertSame(array( 'The rental period could not be checked. Please try again.' ), $this->error_notices(), 'Classic checkout.');
		$this->assertSame(array( 'mhmrentiva_booking_refused' ), $this->store_api_errors()->get_error_codes(), 'Store API.');
		wc_clear_notices();
		$this->assertFalse(WooCommerceBridge::add_booking_data_to_cart($this->booking_data(3), 300.0), 'Add to cart.');
	}

	public function test_order_without_record_or_with_unchanged_rule_gets_no_note(): void
	{
		// Placed before this change: nothing recorded, nothing to compare.
		$old = $this->order_with_line($this->booking_data(2), null);
		$this->set_min_days(5);
		WooCommerceBridge::create_booking_from_order($old->get_id());
		$this->assertGreaterThan(0, $this->booking_of($old));
		$this->assertSame(array(), $this->rule_notes($this->booking_of($old)));

		// Recorded and unchanged; a broken record is ignored.
		$this->set_min_days(2);
		foreach (array( '{"min_days":2}', 'not json' ) as $record) {
			$data                 = $this->booking_data(2);
			$data['pickup_date']  = $this->date(40 + ( 'not json' === $record ? 10 : 0 ));
			$data['dropoff_date'] = $this->date(42 + ( 'not json' === $record ? 10 : 0 ));
			$order                = $this->order_with_line($data, $record);
			WooCommerceBridge::create_booking_from_order($order->get_id());
			$this->assertGreaterThan(0, $this->booking_of($order), $record);
			$this->assertSame(array(), $this->rule_notes($this->booking_of($order)), $record);
		}
	}
}
