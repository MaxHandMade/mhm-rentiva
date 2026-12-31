<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Pricing\PricingUnavailable;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\PricingCalendarFixture;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Two lines may take places on the same run, so the vehicle and the hours no
 * longer tell which booking is whose: the line's own key does, from the cart
 * through WooCommerce's rebuilt order lines to the booking.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class LineKeyTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const KEY  = 'run:7';
	private const META = '_mhmrentiva_line_key';

	/** What add_filter() answers with; a line's own places come from its guests. */
	private FakeBookingResource $resource;

	/** @var list<int> What other tests committed. */
	private array $before = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		// As the plugin creates it; WooCommerce refuses a second identical line of such a product.
		$product = $this->ensure_booking_product('100');
		$product->set_sold_individually(true);
		$product->save();
		$this->resource         = new FakeBookingResource(self::KEY);
		$this->resource->places = 5;
		$this->resource->price  = $this->price(200.0);
		add_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10, 4);

		$this->before = array();
		$this->before = $this->bookings();

		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();

		// A nested START TRANSACTION would commit the test's own transaction.
		// Nor is that one to be taken for somebody else's (Locker::isTransactionOpen()).
		add_filter('query', static fn($query) => preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK|SAVEPOINT mhmrentiva_probe)\b/i', (string) $query) ? 'SELECT 1' : $query);

		add_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10, 1);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10);
		WC()->cart->empty_cart();
		WC()->session->set('order_awaiting_payment', null);
		WC()->session->set('store_api_draft_order', null);
		wc_clear_notices();
		// Or the test's own ROLLBACK would be neutralised with the others.
		remove_all_filters('query');
		parent::tearDown();
	}

	/**
	 * @param mixed                $resource
	 * @param array<string, mixed> $data
	 * @return mixed
	 */
	public function answer($resource, string $key, array $data, int $booking_id)
	{
		if (self::KEY !== $key) {
			return $resource;
		}
		$answer        = clone $this->resource;
		$answer->units = (int) ( $data['guests'] ?? get_post_meta($booking_id, '_mhmrentiva_guests', true) );
		$answer->slot  = ':' . ( $data['pickup_time'] ?? '' );

		return $answer;
	}

	/** @return array<string, mixed> BookingForm::payment_fields(). */
	private function price(float $total): array
	{
		return array(
			'payment_type'       => 'full',
			'total_price'        => $total,
			'deposit_amount'     => 0.0,
			'remaining_amount'   => 0.0,
			'deposit_type'       => 'none',
			'deposit_percentage' => 0.0,
			'payment_display'    => 'Full',
			'amount_to_pay'      => $total,
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function seats(int $guests, array $extra = array()): array
	{
		return array_merge(
			array(
				'resource'            => self::KEY,
				'pickup_date'         => '2031-03-10',
				'pickup_time'         => '10:00',
				'dropoff_date'        => '2031-03-10',
				'dropoff_time'        => '11:00',
				'guests'              => $guests,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551234567',
				'rental_days'         => 1,
				'selected_addons'     => array(),
				'booking_type'        => 'transfer',
			),
			$this->price(200.0),
			$extra
		);
	}

	private function vehicle(): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($id, '_mhmrentiva_vehicle_status', 'active');

		return $id;
	}

	/**
	 * A transfer of a vehicle: priced by its add-on, so the cart leaves it alone.
	 *
	 * @return array<string, mixed>
	 */
	private function transfer(int $vehicle_id): array
	{
		$line = $this->seats(2, array( 'vehicle_id' => $vehicle_id ));
		unset($line['resource']);

		return $line;
	}

	/** @param array<string, mixed> $data */
	private function put(array $data): void
	{
		$this->assertTrue(WooCommerceBridge::add_booking_data_to_cart($data, 200.0), wp_json_encode(wc_get_notices()));
	}

	/** @return list<array<string, mixed>> The booking data of the cart's lines. */
	private function lines(): array
	{
		return array_values(array_column(WC()->cart->get_cart(), 'mhmrentiva_booking_data'));
	}

	/** WooCommerce's own order lines of the cart; again on a resumed order. */
	private function place(?\WC_Order $order = null): \WC_Order
	{
		$order ??= wc_create_order();
		$order->remove_order_items();
		WC()->checkout()->create_order_line_items($order, WC()->cart);
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();
		do_action('woocommerce_store_api_checkout_order_processed', $order);

		return wc_get_order($order->get_id());
	}

	/** @return list<int> */
	private function bookings(): array
	{
		return array_values(array_diff(array_map('intval', get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'order' => 'ASC', 'orderby' => 'ID' ))), $this->before));
	}

	/** @return array<int, int> Guests of the line => guests of the booking it is linked to. */
	private function linked(\WC_Order $order): array
	{
		$linked = array();
		foreach ($order->get_items() as $item) {
			$linked[ (int) $item->get_meta('_mhmrentiva_booking_data')['guests'] ] = (int) get_post_meta( (int) $item->get_meta('_mhmrentiva_booking_id'), '_mhmrentiva_guests', true);
		}

		return $linked;
	}

	/** @return list<string> */
	private function store_errors(): array
	{
		$errors = new \WP_Error();
		WooCommerceBridge::store_api_cart_errors($errors, WC()->cart);

		return array_values($errors->get_error_messages());
	}

	/** @return list<string> */
	private function notices(callable $check): array
	{
		wc_clear_notices();
		$check();
		$notices = array_column(wc_get_notices('error'), 'notice');
		wc_clear_notices();

		return $notices;
	}

	// ------------------------------------------------- the key

	public function test_each_line_gets_a_key_of_its_own_that_reaches_its_booking(): void
	{
		$this->put($this->seats(2));
		$this->put($this->seats(2, array( 'line_key' => 'copied from another line' )));

		$keys = array_column($this->lines(), 'line_key');
		$this->assertCount(2, array_unique($keys), 'The same places twice are two sales, not one line of two.');
		$this->assertNotContains('copied from another line', $keys);

		$this->place();

		$this->assertSame($keys, array_map(static fn(int $id): string => (string) get_post_meta($id, self::META, true), $this->bookings()));
	}

	public function test_a_resumed_order_finds_each_lines_booking_again(): void
	{
		$this->put($this->seats(2));
		$this->put($this->seats(3));
		$order = $this->place();
		$made  = $this->bookings();
		$this->assertCount(2, $made);

		// The gateway failed: WooCommerce deletes the lines and makes them anew.
		$order = $this->place($order);

		$this->assertSame($made, $this->bookings(), 'A retry books nothing twice.');
		$this->assertSame(array( 2 => 2, 3 => 3 ), $this->linked($order));
		$this->assertSame(array( 'pending', 'pending' ), array_map(static fn(int $id): string => (string) get_post_meta($id, '_mhmrentiva_status', true), $made));
	}

	public function test_a_new_order_for_a_changed_cart_replaces_each_lines_booking(): void
	{
		$this->put($this->seats(2));
		$this->put($this->seats(3));
		$first = $this->place();
		$old   = $this->bookings();
		WC()->session->set('order_awaiting_payment', $first->get_id());

		$second = $this->place();

		$new = array_values(array_diff($this->bookings(), $old));
		$this->assertCount(2, $new, 'The run has five places: the first attempt must not stand in the way.');
		$this->assertSame(array( 2 => 2, 3 => 3 ), $this->linked($second));
		$this->assertSame(array( 'cancelled', 'cancelled' ), array_map(static fn(int $id): string => (string) get_post_meta($id, '_mhmrentiva_status', true), $old));
	}

	public function test_a_booking_moved_to_another_vehicle_is_still_the_lines(): void
	{
		$this->put($this->transfer($this->vehicle()));
		$order = $this->place();
		$made  = $this->bookings();
		update_post_meta($made[0], '_mhmrentiva_vehicle_id', $this->vehicle());

		$order = $this->place($order);

		$this->assertSame($made, $this->bookings());
		$this->assertSame($made[0], (int) current($order->get_items())->get_meta('_mhmrentiva_booking_id'));
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public static function keyless(): array
	{
		return array(
			'an order from before the key'     => array( true, true ),
			'the same rental chosen once more' => array( false, false ),
		);
	}

	/** @dataProvider keyless */
	public function test_a_vehicles_booking_is_still_found_by_vehicle_and_hours(bool $strip_booking, bool $strip_line): void
	{
		$rental = $this->transfer($this->vehicle());
		$this->put($rental);
		$order = $this->place();
		$made  = $this->bookings();
		WC()->session->set('order_awaiting_payment', $order->get_id());
		if ($strip_booking) {
			delete_post_meta($made[0], self::META);
		}
		if ($strip_line) {
			$key = array_key_first(WC()->cart->cart_contents);
			unset(WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['line_key']);
		} else {
			$this->put($rental);
			$this->assertCount(1, $this->lines());
			$this->assertNotSame(get_post_meta($made[0], self::META, true), $this->lines()[0]['line_key']);
		}

		$this->assertSame($made[0], WooCommerceBridge::own_booking_of_cart_line($this->lines()[0]));
		$this->assertSame(array(), $this->store_errors());
	}

	public function test_places_without_a_matching_key_are_not_guessed(): void
	{
		$this->put($this->seats(2));
		$order = $this->place();
		WC()->session->set('order_awaiting_payment', $order->get_id());

		$this->assertSame(0, WooCommerceBridge::own_booking_of_cart_line($this->seats(2)));
		$this->assertSame(0, WooCommerceBridge::own_booking_of_cart_line($this->seats(2, array( 'line_key' => 'other' ))));
	}

	public function test_two_lines_never_share_a_booking(): void
	{
		$this->put($this->seats(2));
		$order = $this->order_with_a_copied_line();

		do_action('woocommerce_store_api_checkout_order_processed', $order);

		$bookings = $this->bookings();
		$this->assertCount(2, $bookings, 'Two lines paid for four places.');
		$this->assertSame($bookings, array_values(WooCommerceBridge::bookings_of_order(wc_get_order($order->get_id()))));

		// WooCommerce makes the lines anew; each finds one of the two.
		foreach (wc_get_order($order->get_id())->get_items() as $item) {
			$item->delete_meta_data('_mhmrentiva_booking_id');
			$item->update_meta_data('_mhmrentiva_booking_pending', true);
			$item->save();
		}
		$again = array_values(WooCommerceBridge::bookings_of_order(wc_get_order($order->get_id())));
		sort($again);
		$this->assertSame($bookings, $again);
	}

	public function test_a_line_does_not_take_the_booking_a_later_line_has(): void
	{
		$this->put($this->seats(2));
		$order = $this->order_with_a_copied_line();
		$items = array_values($order->get_items());
		$items[0]->delete_meta_data('_mhmrentiva_booking_data');
		$items[0]->save();
		do_action('woocommerce_store_api_checkout_order_processed', $order);
		$later = $this->bookings();
		$this->assertCount(1, $later, 'Only the second line was booked.');
		$order = wc_get_order($order->get_id());
		$items = array_values($order->get_items());
		$items[0]->add_meta_data('_mhmrentiva_booking_data', $items[1]->get_meta('_mhmrentiva_booking_data'));
		$items[0]->save();

		do_action('woocommerce_store_api_checkout_order_processed', wc_get_order($order->get_id()));

		$linked = array_values(WooCommerceBridge::bookings_of_order(wc_get_order($order->get_id())));
		$this->assertCount(2, array_unique($linked));
		$this->assertSame($later[0], $linked[1]);
	}

	public function test_places_whose_hours_end_before_they_start_are_not_booked(): void
	{
		$this->put($this->seats(2, array( 'dropoff_time' => '09:00' )));

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('could not be created');
		$this->place();
	}

	private function order_with_a_copied_line(): \WC_Order
	{
		$order = wc_create_order();
		WC()->checkout()->create_order_line_items($order, WC()->cart);
		$item  = current($order->get_items());
		$copy  = new \WC_Order_Item_Product();
		$copy->set_product($item->get_product());
		$copy->add_meta_data('_mhmrentiva_booking_data', $item->get_meta('_mhmrentiva_booking_data'));
		$copy->add_meta_data('_mhmrentiva_booking_pending', true);
		$order->add_item($copy);
		$order->set_status('pending');
		$order->save();

		return $order;
	}

	public function test_places_without_a_line_key_are_not_sold(): void
	{
		// Past add_booking_data_to_cart(), as an add-on should not.
		WC()->cart->add_to_cart(WooCommerceBridge::get_booking_product_id(), 1, 0, array(), array( 'mhmrentiva_booking_data' => $this->seats(2), 'mhmrentiva_booking_price' => 200.0, 'mhmrentiva_booking_pending' => true ));
		$this->assertStringContainsString('can no longer be booked', implode(' ', $this->store_errors()));

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('could not be created');
		$this->place();
	}

	public function test_a_line_changed_in_place_keeps_its_key(): void
	{
		PricingCalendarFixture::set(PricingCalendarFixture::neutral());
		$vehicle_id = $this->vehicle();
		update_post_meta($vehicle_id, '_mhmrentiva_price_per_day', '100');
		$rental = static fn(int $from): array => array(
			'booking_type' => '',
			'pickup_date'  => gmdate('Y-m-d', time() + $from * DAY_IN_SECONDS),
			'dropoff_date' => gmdate('Y-m-d', time() + ( $from + 2 ) * DAY_IN_SECONDS),
			'dropoff_time' => '10:00',
		);
		$this->put($rental(30) + $this->transfer($vehicle_id));
		$key = $this->lines()[0]['line_key'];

		$this->assertTrue(WooCommerceBridge::change_rental_line( (string) array_key_first(WC()->cart->get_cart()), $rental(40) + $this->transfer($vehicle_id), 'full'));

		$this->assertSame($rental(40)['pickup_date'], $this->lines()[0]['pickup_date']);
		$this->assertSame($key, $this->lines()[0]['line_key']);
	}

	public function test_places_whose_key_was_not_kept_are_not_booked(): void
	{
		$this->put($this->seats(2));
		add_filter('add_post_metadata', static fn($check, $id, $key) => self::META === $key ? false : $check, 10, 3);

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('could not be created');
		$this->place();
	}

	// ------------------------------------------------- the cart's own places

	public function test_a_cart_that_fits_with_its_own_earlier_bookings_is_not_refused(): void
	{
		$this->put($this->seats(2));
		$this->put($this->seats(3));
		$this->assertSame(array(), $this->store_errors());
		WC()->session->set('order_awaiting_payment', $this->place()->get_id());

		$this->assertSame(array(), $this->store_errors());
		$this->assertSame(array(), $this->notices(array( WooCommerceBridge::class, 'validate_checkout_availability' )));
		$this->assertSame(array(), $this->notices(array( WooCommerceBridge::class, 'validate_cart_availability' )));
		$this->assertCount(2, $this->lines());
	}

	public function test_lines_of_one_run_are_counted_together(): void
	{
		$this->resource->places = 4;
		$this->put($this->seats(2));
		$this->put($this->seats(3));

		$store = $this->store_errors();
		$this->assertCount(1, $store, 'Each fits alone; the second does not fit beside the first.');
		$this->assertStringContainsString('Airport 10:00', $store[0]);
		$this->assertSame($store, $this->notices(array( WooCommerceBridge::class, 'validate_checkout_availability' )));
		$this->assertCount(2, $this->lines(), 'The checkout removes nothing.');

		$this->assertSame($store, $this->notices(array( WooCommerceBridge::class, 'validate_cart_availability' )));
		$this->assertSame(array( 2 ), array_column($this->lines(), 'guests'), 'The cart page keeps what fits.');
	}

	public function test_there_and_back_are_not_counted_together(): void
	{
		$this->resource->places = 3;
		$this->put($this->seats(3));
		$this->put($this->seats(3, array( 'pickup_time' => '16:00', 'dropoff_time' => '17:00' )));

		$this->assertCount(2, $this->lines(), 'The way back does not replace the way there.');
		$this->assertSame(array(), $this->store_errors());
	}

	/** @return array<string, array{0: callable, 1: string}> */
	public static function unanswered(): array
	{
		return array(
			'the count cannot be read' => array(
				static function (self $test): void {
					$test->resource->places    = null;
					$test->resource->conflicts = null;
				},
				'could not be checked',
			),
			'a count below zero'       => array(
				static function (self $test): void {
					$test->resource->places    = null;
					$test->resource->conflicts = -1;
				},
				'could not be checked',
			),
			'the count throws'         => array(
				static function (self $test): void {
					$test->resource->count_fails = new \RuntimeException('mhmrentiva_booking_read_failed');
				},
				'could not be checked',
			),
			"somebody's transaction"   => array(
				static function (): void {
					remove_all_filters('query');
				},
				'could not be checked',
			),
			'its hours are damaged'    => array(
				static function (): void {
					foreach (array_keys(WC()->cart->cart_contents) as $key) {
						WC()->cart->cart_contents[ $key ]['mhmrentiva_booking_data']['dropoff_time'] = '09:00';
					}
				},
				'Invalid booking dates',
			),
			'no lock'                  => array( static fn(self $test) => $test->resource->lockable = false, 'could not be checked' ),
			'its add-on is off'        => array( static fn(self $test) => remove_filter('mhmrentiva_booking_resource', array( $test, 'answer' ), 10), 'can no longer be booked' ),
		);
	}

	/** @dataProvider unanswered */
	public function test_places_nobody_can_vouch_for_stop_the_checkout_and_stay_in_the_cart(callable $break, string $says): void
	{
		$this->put($this->seats(2));
		$break($this);

		$this->assertStringContainsString($says, implode(' ', $this->store_errors()));
		$this->assertStringContainsString($says, implode(' ', $this->notices(array( WooCommerceBridge::class, 'validate_checkout_availability' ))));
		$this->assertStringContainsString($says, implode(' ', $this->notices(array( WooCommerceBridge::class, 'validate_cart_availability' ))));
		$this->assertCount(1, $this->lines());
	}

	// ------------------------------------------------- the price

	public function test_a_price_that_changed_in_the_cart_stops_the_checkout_once(): void
	{
		$this->put($this->seats(2));
		$key                   = $this->lines()[0]['line_key'];
		$this->resource->price = $this->price(260.0) + array( 'line_key' => 'the resource names money only' );

		WC()->cart->calculate_totals();

		$this->assertSame($key, $this->lines()[0]['line_key']);
		$this->assertSame(260.0, $this->lines()[0]['total_price']);
		$this->assertSame(260.0, current(WC()->cart->get_cart())['mhmrentiva_booking_price']);
		$this->assertSame(array( 'mhmrentiva_price_changed' ), $this->store_api_checkout_errors()->get_error_codes());
		$this->assertSame(array(), $this->store_api_checkout_errors()->get_error_codes());
	}

	/** @return array<string, array{0: array<string, mixed>|null}> */
	public static function no_price(): array
	{
		return array(
			'none'                 => array( null ),
			'without its charge'   => array( array( 'payment_type' => 'full', 'total_price' => 260.0 ) ),
			'a charge not a price' => array( array( 'payment_type' => 'full', 'total_price' => 260.0, 'deposit_amount' => 0.0, 'remaining_amount' => 0.0, 'deposit_type' => 'none', 'deposit_percentage' => 0.0, 'payment_display' => 'Full', 'amount_to_pay' => '' ) ),
		);
	}

	/**
	 * @dataProvider no_price
	 * @param array<string, mixed>|null $answer
	 */
	public function test_places_without_a_price_are_refused_by_name_until_they_have_one(?array $answer): void
	{
		$this->put($this->seats(2));
		$this->resource->price = $answer;
		WC()->cart->calculate_totals();

		$errors = $this->store_errors();
		$this->assertCount(1, $errors);
		$this->assertStringContainsString('The price of "Airport 10:00" cannot be calculated', $errors[0]);
		$this->assertSame(200.0, $this->lines()[0]['total_price']);

		$this->resource->label_fails = new \RuntimeException('no name');
		$this->assertStringContainsString('The price of "Booked service" cannot be calculated', $this->store_errors()[0]);
		$this->resource->label_fails = null;

		$this->resource->price = $this->price(200.0);
		WC()->cart->calculate_totals();
		$this->assertSame(array(), $this->store_errors());
	}

	public function test_a_price_that_cannot_be_read_stops_the_checkout(): void
	{
		$this->put($this->seats(2));
		$this->resource->price_fails = new PricingUnavailable('fares');

		WC()->cart->calculate_totals();

		$this->assertSame(array( 'mhmrentiva_price_unavailable' ), $this->store_api_checkout_errors()->get_error_codes());
	}

	public function test_places_already_booked_are_not_priced_again(): void
	{
		$this->put($this->seats(2));
		WC()->session->set('order_awaiting_payment', $this->place()->get_id());
		$this->resource->price = $this->price(260.0);

		WC()->cart->calculate_totals();

		$this->assertSame(200.0, $this->lines()[0]['total_price']);
	}

	public function test_an_add_ons_line_is_no_rental_the_one_page_form_may_replace(): void
	{
		$this->put($this->seats(2, array( 'booking_type' => '' )));

		$this->assertFalse(WooCommerceBridge::is_changeable_rental_line(current(WC()->cart->get_cart())));
	}

	public function test_the_key_of_a_vehicle_names_its_slot(): void
	{
		$this->assertSame('vehicle:12', BookingResources::for_data(array( 'vehicle_id' => 12 ))->slot_key());
	}
}
