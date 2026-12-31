<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * A line that takes something else than a vehicle: created, and later decided
 * about, through its resource; refused when the resource refuses or is not
 * there.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class ResourceSaleTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const KEY = 'run:7';

	private \WC_Product $product;

	private FakeBookingResource $resource;

	/** @var list<string> */
	private array $transactions = array();

	/** @var list<int> What other tests committed. */
	private array $before = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product  = $this->ensure_booking_product('100');
		$this->resource = new FakeBookingResource(self::KEY);
		add_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10, 2);

		$this->before = array();
		$this->before = $this->bookings();

		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();

		// A nested START TRANSACTION would commit the test's own transaction.
		$this->transactions = array();
		add_filter('query', function ($query) {
			if (preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query, $m)) {
				$this->transactions[] = strtoupper($m[1]);
				return 'SELECT 1';
			}
			return $query;
		});

		add_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10, 1);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10);
		wc_clear_notices();
		// Or the test's own ROLLBACK would be neutralised with the others.
		remove_all_filters('query');
		parent::tearDown();
	}

	/**
	 * @param mixed $resource
	 * @return mixed
	 */
	public function answer($resource, string $key)
	{
		return self::KEY === $key ? $this->resource : $resource;
	}

	/**
	 * A line of an add-on's own: no vehicle at all.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function line(array $extra = array()): array
	{
		return array_merge(
			array(
				'resource'            => self::KEY,
				'line_key'            => wp_generate_uuid4(),
				'pickup_date'         => '2031-03-10',
				'pickup_time'         => '10:00',
				'dropoff_date'        => '2031-03-10',
				'dropoff_time'        => '11:00',
				'guests'              => 3,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551234567',
				'payment_type'        => 'full',
				'deposit_amount'      => 0.0,
				'remaining_amount'    => 0.0,
				'payment_display'     => 'Full',
				'total_price'         => 200.0,
				'rental_days'         => 1,
				'selected_addons'     => array(),
				'booking_type'        => 'transfer',
			),
			$extra
		);
	}

	/** @param array<string, mixed> ...$lines */
	private function order(array ...$lines): \WC_Order
	{
		$order = wc_create_order();
		foreach ($lines as $line) {
			$item  = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_subtotal(200.0);
			$item->set_total(200.0);
			$item->add_meta_data('_mhmrentiva_booking_data', $line);
			$item->add_meta_data('_mhmrentiva_booking_pending', true);
			$order->add_item($item);
		}
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();

		return $order;
	}

	/** @param array<string, mixed> $line */
	private function create(array $line, bool $halt = false): ?int
	{
		return ( new ReflectionMethod(WooCommerceBridge::class, 'create_booking_from_data') )->invoke(null, $line + array( 'vehicle_id' => 0 ), 0, $halt);
	}

	/** @return list<int> */
	private function bookings(): array
	{
		return array_values(array_diff(array_map('intval', get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ))), $this->before));
	}

	/** The order is stopped before the gateway; returns what the customer reads. */
	private function stopped(\WC_Order $order): string
	{
		try {
			do_action('woocommerce_store_api_checkout_order_processed', $order);
		} catch (RouteException $e) {
			return $e->getMessage();
		}
		$this->fail('The checkout must stop before the gateway.');
	}

	// ------------------------------------------------- creation

	public function test_a_line_is_booked_through_its_resource(): void
	{
		$order = $this->order($this->line());

		do_action('woocommerce_store_api_checkout_order_processed', $order);

		$booking_id = (int) wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id');
		$this->assertGreaterThan(0, $booking_id);
		$this->assertSame(self::KEY, get_post_meta($booking_id, BookingResources::META, true));
		$this->assertSame('Booking - Airport 10:00', get_post($booking_id)->post_title);
		$this->assertSame(array( $booking_id ), $this->resource->attached);

		$start = (int) get_post_meta($booking_id, '_mhmrentiva_start_ts', true);
		$end   = (int) get_post_meta($booking_id, '_mhmrentiva_end_ts', true);
		$this->assertSame(array( array( $start, $end, 3, array(), true ) ), $this->resource->counted, 'Its own places, under its own lock.');
	}

	public function test_a_name_that_cannot_be_read_does_not_stop_a_sale(): void
	{
		$this->resource->label_fails = new \RuntimeException('no name');

		$booking_id = $this->create($this->line());

		$this->assertIsInt($booking_id);
		$this->assertSame('Booking - Booked service', get_post($booking_id)->post_title);
	}

	public function test_a_vehicles_booking_carries_no_key(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		$line       = $this->line(array( 'vehicle_id' => $vehicle_id, 'booking_type' => '' ));
		unset($line['resource']);

		$booking_id = $this->create($line);

		$this->assertIsInt($booking_id);
		$this->assertFalse(metadata_exists('post', $booking_id, BookingResources::META));
		$this->assertSame('Booking - Fiat Egea', get_post($booking_id)->post_title);
		$this->assertSame(array(), $this->resource->counted);
	}

	/** @return array<string, array{0: callable, 1: string}> */
	public static function refusals(): array
	{
		return array(
			'full'                => array( static fn(FakeBookingResource $r) => $r->conflicts = 1, 'Airport 10:00' ),
			'unreadable'          => array( static fn(FakeBookingResource $r) => $r->conflicts = null, 'could not be created' ),
			'below zero'          => array( static fn(FakeBookingResource $r) => $r->conflicts = -1, 'could not be created' ),
			'not lockable'        => array( static fn(FakeBookingResource $r) => $r->lockable = false, 'could not be created' ),
			'its record not kept' => array( static fn(FakeBookingResource $r) => $r->attach_fails = true, 'could not be created' ),
		);
	}

	/** @dataProvider refusals */
	public function test_what_the_resource_refuses_is_not_sold(callable $refuse, string $says): void
	{
		$refuse($this->resource);

		$this->assertStringContainsString($says, $this->stopped($this->order($this->line())));

		$this->assertSame(array(), $this->resource->attached);
		if ($this->resource->attach_fails) {
			// The insert is the test's to undo: ROLLBACK is only recorded here.
			$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
		} else {
			$this->assertSame(array(), $this->bookings());
		}
	}

	public function test_a_refused_second_line_takes_the_first_one_back(): void
	{
		$order = $this->order($this->line(), $this->line(array( 'resource' => 'other:1' )));

		$this->assertStringContainsString('could not be created', $this->stopped($order));

		$this->assertCount(1, $this->resource->attached, 'The first line was booked.');
		$this->assertSame(array(), $this->bookings(), 'And is gone again.');
		$this->assertSame('', wc_get_order($order->get_id())->get_meta('_mhmrentiva_booking_id'));
	}

	public function test_a_key_nobody_answers_for_is_not_sold(): void
	{
		remove_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10);
		$announced = did_action('mhmrentiva_before_booking_creation');

		$this->assertStringContainsString('could not be created', $this->stopped($this->order($this->line())));

		$this->assertSame(array(), $this->bookings());
		$this->assertSame(array(), $this->transactions);
		$this->assertSame($announced, did_action('mhmrentiva_before_booking_creation'));
	}

	public function test_a_line_that_names_a_vehicle_too_is_not_sold(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));

		$this->assertNull($this->create($this->line(array( 'vehicle_id' => $vehicle_id ))));
		$this->assertSame(array(), $this->bookings());
	}

	public function test_a_line_that_names_nothing_is_not_sold(): void
	{
		$line = $this->line();
		unset($line['resource']);

		$this->assertNull($this->create($line));
		$this->assertSame(array(), $this->bookings());
	}

	public function test_a_booking_whose_key_was_not_kept_is_rolled_back(): void
	{
		add_filter('add_post_metadata', static fn($check, $id, $key) => BookingResources::META === $key ? false : $check, 10, 3);

		$this->assertNull($this->create($this->line()));
		$this->assertSame(array( 'START TRANSACTION', 'ROLLBACK' ), $this->transactions);
		$this->assertSame(array(), $this->resource->attached);
	}

	/** With the database's own transaction, not a recorded one. */
	public function test_a_record_that_was_not_kept_leaves_no_booking_behind(): void
	{
		global $wpdb;
		remove_all_filters('query');
		$rows = static fn(): array => array(
			(int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'mhmrentiva_booking'"),
			(int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", BookingResources::META)),
		);
		$before = $rows();
		$made   = 0;
		add_action('save_post_mhmrentiva_booking', static function ($id) use (&$made): void {
			$made = (int) $id;
		});
		$this->resource->attach_fails = true;

		$this->assertNull($this->create($this->line()));

		$this->assertGreaterThan(0, $made, 'It was written first.');
		$this->assertSame($before, $rows());
		$this->assertNull(get_post($made), 'The cache does not serve it either.');
		// START TRANSACTION committed what setUp() wrote.
		wp_delete_post($this->product->get_id(), true);
		self::commit_transaction();
	}

	public function test_the_deposit_rule_is_the_resources(): void
	{
		$deposit = $this->line(array( 'payment_type' => 'deposit', 'deposit_amount' => 50.0, 'remaining_amount' => 150.0 ));

		$this->assertIsInt($this->create($deposit));

		$this->resource->deposit = false;
		$this->expectException(\Exception::class);
		$this->create($deposit, true);
	}

	public function test_no_vehicles_remainder_terms_are_frozen_for_it(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn(): string => RemainingPolicy::ONLINE);

		$booking_id = $this->create($this->line(array( 'payment_type' => 'deposit', 'deposit_amount' => 50.0, 'remaining_amount' => 150.0 )));

		$this->assertIsInt($booking_id);
		$this->assertFalse(metadata_exists('post', $booking_id, RemainingPolicy::BOOKING_META));
	}

	// ------------------------------------------------- a booking decided about later

	/** @param array<string, mixed> $meta */
	private function booking(array $meta = array()): int
	{
		return (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'meta_input'  => $meta + array( BookingResources::META => self::KEY, '_mhmrentiva_status' => 'cancelled' ),
		));
	}

	/** @return array{0: string} */
	private function decide(int $booking_id, callable $decide): array
	{
		return ( new ReflectionMethod(WooCommerceBridge::class, 'decide_under_lock') )->invoke(null, $booking_id, $decide);
	}

	public function test_a_decision_is_handed_the_bookings_resource_under_its_lock(): void
	{
		$handed  = null;
		$outcome = $this->decide($this->booking(), static function (BookingResource $resource) use (&$handed): array {
			$handed = $resource;
			return array( 0 === $resource->conflicts(10, 20, $resource->units()) ? 'free' : 'taken' );
		});

		$this->assertSame(array( 'free' ), $outcome);
		$this->assertSame($this->resource, $handed);
		$this->assertSame(array( array( 10, 20, 3, array(), true ) ), $this->resource->counted);
		$this->assertSame(array( 'START TRANSACTION', 'COMMIT' ), $this->transactions);
	}

	public function test_a_decision_without_a_lock_or_an_answer_is_unknown(): void
	{
		$ran    = false;
		$decide = static function () use (&$ran): array {
			$ran = true;
			return array( 'free' );
		};

		$this->resource->lockable = false;
		$this->assertSame(array( 'unknown' ), $this->decide($this->booking(), $decide));

		$this->assertSame(array( 'unknown' ), $this->decide($this->booking(array( BookingResources::META => 'other:1' )), $decide), 'Nobody answers.');
		$this->assertSame(array( 'unknown' ), $this->decide($this->booking(array( BookingResources::META => '' )), $decide), 'Nothing named.');
		$this->assertFalse($ran);
	}

	public function test_a_replaced_booking_without_a_window_stays_cancelled(): void
	{
		$order      = $this->order($this->line());
		$booking_id = $this->booking(array( '_mhmrentiva_woocommerce_order_id' => $order->get_id() ));

		$gone = ( new ReflectionMethod(WooCommerceBridge::class, 'put_back_replaced') )->invoke(null, array( array( $booking_id, 'pending' ) ));

		$this->assertSame(array( array( $booking_id, 'pending' ) ), $gone);
		$this->assertSame('cancelled', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame(array(), $this->resource->counted, 'No window, no count.');
	}
}
