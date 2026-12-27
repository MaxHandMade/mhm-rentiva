<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\PickupCheckouts;
use WP_UnitTestCase;

/**
 * An order left unpaid, and the setting changed before the customer tries
 * again: a card order never turns into a request, nor a request into a card
 * order. A new order is made and the first attempt gives way to it.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestCheckout
 */
final class RequestRetryTest extends WP_UnitTestCase
{
	use PickupCheckouts;

	private const OURS = PayAtPickup::GATEWAY_ID;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_checkouts();
	}

	public function tearDown(): void
	{
		$this->tear_down_checkouts();
		parent::tearDown();
	}

	/** @return array<string, array{0: string}> */
	public function routes(): array
	{
		return array( 'classic' => array( 'classic' ), 'Store API' => array( 'store' ) );
	}

	/**
	 * @dataProvider routes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_failed_card_attempt_becomes_a_clean_request(string $route): void
	{
		$this->choose($this->deposit_data($this->site_vehicle));
		$first = $this->classic('bacs', false);
		$first->update_status('failed');
		$this->assertSame(20.0, (float) $first->get_total(), 'Fixture: a deposit was asked for.');
		WC()->session->set('store_api_draft_order', $first->get_id());
		list( $old ) = $this->all_bookings();

		$this->turn_on();
		$second = $this->send($route, self::OURS);

		$this->assertNotSame($first->get_id(), $second->get_id());
		$this->assertSame('on-hold', $second->get_status());
		$this->assertSame(200.0, (float) $second->get_total());
		$this->assertSame('cancelled', wc_get_order($first->get_id())->get_status());
		$this->assertSame('cancelled', get_post_meta($old, '_mhmrentiva_status', true));
		$this->assertFalse(PayAtPickup::is_marked($old));
		$bookings = $this->all_bookings();
		$this->assertCount(2, $bookings);
		$this->assertTrue(PayAtPickup::is_marked($bookings[1]));
		$this->assertSame('pending', get_post_meta($bookings[1], '_mhmrentiva_status', true));
	}

	public function test_a_request_left_unsent_becomes_a_clean_card_order_after_the_mode_is_off(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$first       = $this->classic(self::OURS, false);
		list( $old ) = $this->all_bookings();
		$this->assertTrue(PayAtPickup::is_marked($old), 'Fixture.');

		$this->turn_off();
		$second = $this->classic('bacs');

		$this->assertNotSame($first->get_id(), $second->get_id());
		$this->assertSame('cancelled', get_post_meta($old, '_mhmrentiva_status', true));
		$bookings = $this->all_bookings();
		$this->assertCount(2, $bookings);
		$this->assertFalse(PayAtPickup::is_marked($bookings[1]));
		$this->assertSame('bacs', $second->get_payment_method());
	}

	/** The same request sent twice is the same order, with the same booking. */
	public function test_a_request_sent_again_resumes_its_order(): void
	{
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$first = $this->classic(self::OURS, false);

		$second = $this->classic(self::OURS);

		$this->assertSame($first->get_id(), $second->get_id());
		$this->assertSame('on-hold', $second->get_status());
		$this->assertCount(1, $this->all_bookings());
	}

	public function test_the_hash_changes_only_for_a_covered_cart(): void
	{
		$this->assertSame('', WC()->cart->get_cart_hash());
		$this->choose($this->rental_data($this->site_vehicle));
		$plain = WC()->cart->get_cart_hash();
		$this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $plain);

		$this->turn_on();
		$this->assertSame($plain . '-pickup', WC()->cart->get_cart_hash());

		WC()->cart->empty_cart();
		$this->assertSame('', WC()->cart->get_cart_hash(), 'An empty cart keeps its empty hash.');
		$this->choose_product();
		$this->assertStringEndsNotWith('-pickup', WC()->cart->get_cart_hash());

		$this->raw_setting();
		PayAtPickup::release_for_tests(null);
		WC()->cart->empty_cart();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->assertStringEndsNotWith('-pickup', WC()->cart->get_cart_hash());
	}

	/** Another plugin keeps the hash equal, so WooCommerce does resume the order, with fresh lines. */
	public function test_a_reused_order_with_the_wrong_mark_is_stopped(): void
	{
		add_filter('woocommerce_cart_hash', static fn ($hash) => '' === $hash ? $hash : 'always-the-same', 99);

		$this->choose($this->rental_data($this->site_vehicle));
		$first = $this->classic('bacs', false);
		$this->turn_on();
		$this->assertStringContainsString('Pay at pickup is not available for this order', $this->refusal(self::OURS));
		$this->assertSame($first->get_id(), (int) WC()->session->get('order_awaiting_payment'));
		$this->assertCount(1, $this->all_bookings());
		$this->assertFalse(PayAtPickup::is_marked($this->all_bookings()[0]));

		// The other way round.
		WC()->cart->empty_cart();
		WC()->session->set('order_awaiting_payment', null);
		$this->choose($this->rental_data($this->pickup_vehicle('Second Egea')));
		$this->classic(self::OURS, false);
		$this->turn_off();
		$this->assertStringContainsString('This site takes rental requests without payment', $this->refusal('bacs'));
		$this->assertCount(2, $this->all_bookings());
	}

	public function test_a_wrong_mark_on_the_second_line_books_nothing_for_the_first(): void
	{
		$second = $this->pickup_vehicle('Second Egea');
		$card   = $this->rental_order(array( $this->rental_data($second) ), 'bacs');
		$this->place($card);
		$before = $this->all_bookings();
		$this->turn_on();

		// A resumed order: fresh lines, the second one's booking was made for a card.
		$order = wc_get_order($card->get_id());
		$order->remove_order_items();
		foreach ($this->rental_order(array( $this->rental_data($this->site_vehicle), $this->rental_data($second) ))->get_items() as $item) {
			$copy = new \WC_Order_Item_Product();
			$copy->set_product($item->get_product());
			$copy->set_total(200.0);
			foreach ($item->get_meta_data() as $meta) {
				$copy->add_meta_data($meta->key, $meta->value);
			}
			$order->add_item($copy);
		}
		$order->set_payment_method(self::OURS);
		$order->save();

		$message = '';
		try {
			do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
		} catch (\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertStringContainsString('Pay at pickup is not available for this order', $message);
		$this->assertSame($before, $this->all_bookings());
	}

	/** The mode came on after a card booking was made; its own order is still paid by that card. */
	public function test_a_resumed_card_order_keeps_its_unmarked_booking(): void
	{
		add_filter('woocommerce_cart_hash', static fn ($hash) => '' === $hash ? $hash : 'always-the-same', 99);
		$this->choose($this->rental_data($this->vendor_vehicle));
		$first = $this->classic('bacs', false);
		$this->turn_on();

		$second = $this->classic('bacs');

		$this->assertSame($first->get_id(), $second->get_id());
		$this->assertCount(1, $this->all_bookings());
		$this->assertFalse(PayAtPickup::is_marked($this->all_bookings()[0]));
	}

	/** Money may be there already: the booking is linked as always, and the log says what does not fit. */
	public function test_the_thank_you_fallback_never_throws_on_a_wrong_mark(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle) ), 'bacs');
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->set_status('processing');
		$order->save();
		$logged = array();
		add_action('added_post_meta', static function ($meta_id, $post_id, $key, $value) use (&$logged): void {
			$logged[] = is_scalar($value) ? (string) $value : (string) wp_json_encode($value);
		}, 10, 4);

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$bookings = $this->all_bookings();
		$this->assertCount(1, $bookings);
		$this->assertFalse(PayAtPickup::is_marked($bookings[0]));
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 ));
		$this->assertStringContainsString('does not fit its payment method', (string) wp_json_encode(array( wp_list_pluck($logs, 'post_title'), wp_list_pluck($logs, 'post_content'), $logged )));
	}

	/** A clean request booked late, after the mode was turned off: nothing is mixed up. */
	public function test_the_fallback_logs_nothing_for_a_clean_request_after_the_mode_is_off(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle) ));
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->set_status('processing');
		$order->save();
		$this->turn_off();

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$bookings = $this->all_bookings();
		$this->assertCount(1, $bookings);
		$this->assertTrue(PayAtPickup::is_marked($bookings[0]));
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 ));
		$this->assertStringNotContainsString('#' . $order->get_id() . ' does not fit', (string) wp_json_encode(wp_list_pluck($logs, 'post_title')));
	}

	/** Booked late, a vendor's rental is not taken for a request because of the order's method. */
	public function test_the_fallback_marks_only_the_sites_own_rentals(): void
	{
		$this->turn_on();
		$order = $this->rental_order(array( $this->rental_data($this->site_vehicle), $this->rental_data($this->vendor_vehicle) ));
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->set_status('processing');
		$order->save();

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$bookings = $this->all_bookings();
		$this->assertSame(array( true, false ), array_map(array( PayAtPickup::class, 'is_marked' ), $bookings));
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 ));
		$this->assertStringContainsString('#' . $order->get_id() . ' does not fit', (string) wp_json_encode(wp_list_pluck($logs, 'post_title')));
	}

	/** Booked late, a line that charges a deposit stays a deposit booking: the order's method does not wipe what is owed. */
	public function test_the_fallback_keeps_a_deposit_line_a_deposit(): void
	{
		foreach (array( 'deposit', '' ) as $type) {
			$this->book_a_deposit_line_late($type);
		}
	}

	/** @param string $type '' for a snapshot from before the type was written: its amounts say it. */
	private function book_a_deposit_line_late(string $type): void
	{
		$this->turn_on();
		$before = $this->all_bookings();
		$order  = $this->rental_order(array( $this->deposit_data($this->site_vehicle, '' === $type ? array( 'pickup_date' => '2031-07-12', 'dropoff_date' => '2031-07-14' ) : array()) ));
		foreach ($order->get_items() as $item) {
			$item->update_meta_data('_mhmrentiva_booking_data', array( 'payment_type' => $type ) + (array) $item->get_meta('_mhmrentiva_booking_data'));
			$item->save();
		}
		remove_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10);
		$order->set_status('processing');
		$order->save();

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		list( $booking_id ) = array_values(array_diff($this->all_bookings(), $before));
		$this->assertFalse(PayAtPickup::is_marked($booking_id));
		$this->assertSame(array( 20.0, 180.0 ), array( (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true), (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true) ));
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => -1 ));
		$this->assertStringContainsString('#' . $order->get_id() . ' does not fit', (string) wp_json_encode(wp_list_pluck($logs, 'post_title')));
	}

	private function refusal(string $method): string
	{
		try {
			$this->classic($method);
		} catch (\Exception $e) {
			return $e->getMessage();
		}

		return '';
	}
}
