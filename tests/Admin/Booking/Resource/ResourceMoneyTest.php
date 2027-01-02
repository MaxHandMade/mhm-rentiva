<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestCartRule;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Remaining\LatePayment;
use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\FakeBookingResource;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * Money and approvals for a booking that takes no vehicle: every path that
 * lets it hold its places asks its resource, under the resource's lock, what
 * the booking holds now and whether there is room.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestGate
 * @covers \MHMRentiva\Admin\Payment\Remaining\LatePayment
 * @covers \MHMRentiva\Admin\Booking\Actions\DepositManagementAjax
 */
final class ResourceMoneyTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const KEY   = 'run:7';
	private const START = 1930989600; // 2031-03-11 10:00 UTC
	private const END   = 1930993200;
	private const PAST  = '2020-01-01 00:00:00';

	private \WC_Product $product;

	private FakeBookingResource $resource;

	/** @var list<string> */
	private array $transactions = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product  = $this->ensure_booking_product('100');
		$this->resource = new FakeBookingResource(self::KEY);
		add_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10, 2);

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
			// The test's own transaction would answer "one is open".
			return 0 === strpos((string) $query, 'SAVEPOINT mhmrentiva_probe') ? 'SELECT 1' : $query;
		});

		add_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10, 1);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10);
		WC()->cart->empty_cart();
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

	private function add_on_off(): void
	{
		remove_filter('mhmrentiva_booking_resource', array( $this, 'answer' ), 10);
	}

	/** @param array<string, mixed> $meta */
	private function booking(array $meta = array(), string $post_status = 'publish'): int
	{
		return (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => $post_status,
			'meta_input'  => $meta + array(
				BookingResources::META         => self::KEY,
				'_mhmrentiva_status'           => 'pending',
				'_mhmrentiva_payment_status'   => 'pending',
				'_mhmrentiva_payment_type'     => 'full',
				'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS),
				'_mhmrentiva_start_ts'         => self::START,
				'_mhmrentiva_end_ts'           => self::END,
				'_mhmrentiva_booking_type'     => 'transfer',
			),
		));
	}

	/** An unpaid order whose lines pay for these bookings. */
	private function order(int ...$booking_ids): \WC_Order
	{
		$order = wc_create_order();
		foreach ($booking_ids as $booking_id) {
			$item = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_subtotal(200.0);
			$item->set_total(200.0);
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id);
			$order->add_item($item);
		}
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_ids[0]);
		$order->calculate_totals();
		$order->set_status('pending');
		$order->save();
		foreach ($booking_ids as $booking_id) {
			update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		}

		return $order;
	}

	private function status(int $booking_id): string
	{
		return $this->meta($booking_id, '_mhmrentiva_status');
	}

	private function meta(int $booking_id, string $key): string
	{
		wp_cache_delete($booking_id, 'post_meta');

		return (string) get_post_meta($booking_id, $key, true);
	}

	/** What the customer reads when the order is about to be paid; '' when it may be. */
	private function pay(\WC_Order $order): string
	{
		wc_clear_notices();
		WooCommerceBridge::claim_before_pay($order);
		$notices = array_column(wc_get_notices('error'), 'notice');
		wc_clear_notices();

		return implode(' ', $notices);
	}

	private function money_lands(\WC_Order $order, string $new_status = 'processing'): void
	{
		$order->set_date_paid(time());
		$order->save();
		WooCommerceBridge::handle_order_status_change($order->get_id(), 'pending', $new_status, $order);
	}

	/** @return list<string> */
	private function order_notes(\WC_Order $order): array
	{
		return array_map(static fn($note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() )));
	}

	/** @param mixed ...$args */
	private function bridge(string $method, ...$args)
	{
		return ( new ReflectionMethod(WooCommerceBridge::class, $method) )->invoke(null, ...$args);
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function let_go(): array
	{
		return array(
			'its time ran out' => array( array( '_mhmrentiva_payment_deadline' => self::PAST ) ),
			'cancelled'        => array( array( '_mhmrentiva_status' => 'cancelled', '_mhmrentiva_payment_deadline' => self::PAST ) ),
		);
	}

	/**
	 * What refuses a booking that let go, and what the customer reads.
	 *
	 * @return array<string, array{0: callable, 1: string}>
	 */
	public static function refusals(): array
	{
		return array(
			'full'         => array( static fn(self $t) => $t->resource->conflicts = 2, 'not enough room left on "Airport 10:00"' ),
			'full, no name' => array(
				static function (self $t): void {
					$t->resource->conflicts   = 2;
					$t->resource->label_fails = new \RuntimeException('no name');
				},
				'not enough room left on "Booked service"',
			),
			'unreadable'   => array( static fn(self $t) => $t->resource->conflicts = null, 'could not be checked' ),
			'below zero'   => array( static fn(self $t) => $t->resource->conflicts = -1, 'could not be checked' ),
			'not lockable' => array( static fn(self $t) => $t->resource->lockable = false, 'could not be checked' ),
			'called off'   => array( static fn(self $t) => $t->resource->runs = false, 'can no longer be paid' ),
			'no answer'    => array( static fn(self $t) => $t->resource->state = 'unknown', 'could not be checked' ),
			'nonsense'     => array( static fn(self $t) => $t->resource->state = 'perhaps', 'could not be checked' ),
			'add-on off'   => array( static fn(self $t) => $t->add_on_off(), 'could not be checked' ),
		);
	}

	// ------------------------------------------------- before the money is taken

	public function test_a_booking_that_holds_is_paid_for_after_its_resource_was_asked(): void
	{
		$booking_id = $this->booking();

		$this->assertSame('', $this->pay($this->order($booking_id)));

		$this->assertSame(array( $booking_id ), $this->resource->asked);
		$this->assertSame(array(), $this->resource->counted, 'Its places are its own.');
		$this->assertSame(array( 'START TRANSACTION', 'COMMIT' ), $this->transactions);
	}

	/** @dataProvider let_go */
	public function test_a_booking_that_let_go_takes_its_places_back_when_there_is_room(array $meta): void
	{
		$booking_id = $this->booking($meta);

		$this->assertSame('', $this->pay($this->order($booking_id)));

		$this->assertSame('pending', $this->status($booking_id));
		$this->assertGreaterThan(gmdate('Y-m-d H:i:s'), $this->meta($booking_id, '_mhmrentiva_payment_deadline'));
		$this->assertSame(array( array( self::START, self::END, 3, array( $booking_id ), true ) ), $this->resource->counted, 'Its own places, itself left out, under the lock.');
	}

	/** Staff bring the start forward while the payment waits for the lock. */
	public function test_the_time_to_pay_ends_at_the_start_it_has_under_the_lock(): void
	{
		$booking_id = $this->booking(array( '_mhmrentiva_payment_deadline' => self::PAST ));
		$start      = time() + 10 * MINUTE_IN_SECONDS;
		$filter     = static function (string $query) use (&$filter, $booking_id, $start): string {
			if (preg_match('/FOR UPDATE/i', $query)) {
				remove_filter('query', $filter);
				global $wpdb;
				$wpdb->query($wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %d WHERE post_id = %d AND meta_key = '_mhmrentiva_start_ts'", $start, $booking_id));
			}

			return $query;
		};
		$order = $this->order($booking_id);
		$order->set_payment_method('bacs'); // Only a transfer is given time up to the start.
		$order->save();
		add_filter('query', $filter);

		$this->assertSame('', $this->pay($order));
		remove_filter('query', $filter);

		$this->assertSame(gmdate('Y-m-d H:i:s', $start), $this->meta($booking_id, '_mhmrentiva_payment_deadline'));
	}

	/** @dataProvider refusals */
	public function test_what_the_resource_refuses_is_not_paid_for(callable $refuse, string $says): void
	{
		$refuse($this);
		foreach (self::let_go() as list($meta)) {
			$booking_id = $this->booking($meta);

			$this->assertStringContainsString($says, $this->pay($this->order($booking_id)));

			$this->assertSame($meta['_mhmrentiva_status'] ?? 'pending', $this->status($booking_id));
			$this->assertSame(self::PAST, $this->meta($booking_id, '_mhmrentiva_payment_deadline'));
		}
	}

	/** @return array<string, array{0: callable, 1: string}> */
	public static function refused_while_it_holds(): array
	{
		$all = self::refusals();
		unset($all['full'], $all['full, no name'], $all['unreadable'], $all['below zero']); // Not counted.

		return $all;
	}

	/** @dataProvider refused_while_it_holds */
	public function test_a_booking_that_seems_to_hold_is_no_way_past_the_resource(callable $refuse, string $says): void
	{
		$refuse($this);
		foreach (array( 'pending', 'confirmed' ) as $status) {
			$this->assertStringContainsString($says, $this->pay($this->order($this->booking(array( '_mhmrentiva_status' => $status )))));
		}
	}

	public function test_a_booking_in_the_trash_is_not_paid_for(): void
	{
		$this->assertStringContainsString('can no longer be paid', $this->pay($this->order($this->booking(array(), 'trash'))));
	}

	public function test_a_refunded_booking_is_not_brought_back(): void
	{
		$booking_id = $this->booking(array( '_mhmrentiva_status' => 'refunded' ));

		$this->assertStringContainsString('can no longer be paid', $this->pay($this->order($booking_id)));
		$this->assertSame('refunded', $this->status($booking_id));
	}

	/** A key beside a vehicle: neither may answer for the other. */
	public function test_a_booking_that_names_both_is_not_paid_for(): void
	{
		$vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' ));

		$this->assertStringContainsString('could not be checked', $this->pay($this->order($this->booking(array( '_mhmrentiva_vehicle_id' => $vehicle_id )))));
	}

	public function test_a_booking_moved_while_it_waited_for_the_lock_is_counted_where_it_is_now(): void
	{
		$booking_id              = $this->booking(array( '_mhmrentiva_payment_deadline' => self::PAST ));
		$this->resource->on_lock = static function () use ($booking_id): void {
			// Another connection's write: this one's cache does not know.
			global $wpdb;
			$wpdb->update($wpdb->postmeta, array( 'meta_value' => self::START + 7200 ), array( 'post_id' => $booking_id, 'meta_key' => '_mhmrentiva_start_ts' ));
			$wpdb->update($wpdb->postmeta, array( 'meta_value' => self::END + 7200 ), array( 'post_id' => $booking_id, 'meta_key' => '_mhmrentiva_end_ts' ));
		};

		$this->assertSame('', $this->pay($this->order($booking_id)));

		$this->assertSame(array( self::START + 7200, self::END + 7200 ), array_slice($this->resource->counted[0], 0, 2));
	}

	/** @return array<string, array{0: array<string, mixed>, 1: string, 2: string}> */
	public static function moved_resources(): array
	{
		$cases = array();
		foreach (self::let_go() as $name => list($meta)) {
			$cases[ $name . ', another' ]       = array( $meta, BookingResources::META, self::KEY . '1' );
			$cases[ $name . ', none' ]          = array( $meta, BookingResources::META, '' );
			$cases[ $name . ', and a vehicle' ] = array( $meta, '_mhmrentiva_vehicle_id', '77' );
		}

		return $cases;
	}

	/** @dataProvider moved_resources */
	public function test_a_booking_given_to_another_resource_while_it_waited_is_not_decided_by_the_old_one(array $meta, string $key, string $value): void
	{
		$booking_id              = $this->booking($meta);
		$order                   = $this->order($booking_id);
		$status                  = $this->status($booking_id);
		$this->resource->on_lock = static function () use ($booking_id, $key, $value): void {
			update_post_meta($booking_id, $key, $value);
		};

		$this->assertStringContainsString('could not be checked', $this->pay($order));
		$this->assertSame($status, $this->status($booking_id));
	}

	public function test_a_draft_holds_nothing(): void
	{
		$booking_id = $this->booking(array( '_mhmrentiva_status' => 'draft' ));
		$this->assertSame('lost', BookingResources::state_of_booking($booking_id));
		$this->assertStringContainsString('can no longer be paid', $this->pay($this->order($booking_id)));
	}

	public function test_a_refused_second_booking_puts_the_first_one_back(): void
	{
		$first  = $this->booking(array( '_mhmrentiva_payment_deadline' => self::PAST ));
		$second = $this->booking(array( '_mhmrentiva_payment_deadline' => self::PAST, BookingResources::META => 'other:1' ));

		$this->assertStringContainsString('could not be checked', $this->pay($this->order($first, $second)));

		$this->assertCount(1, $this->resource->counted, 'The first one was taken back.');
		$this->assertSame(self::PAST, $this->meta($first, '_mhmrentiva_payment_deadline'));
	}

	public function test_a_bank_transfer_gets_its_longer_deadline(): void
	{
		$soon       = gmdate('Y-m-d H:i:s', time() + 600);
		$booking_id = $this->booking(array( '_mhmrentiva_payment_deadline' => $soon ));
		$order      = $this->order($booking_id);
		$order->set_payment_method('bacs');
		$order->save();

		$this->assertSame('', $this->pay($order));

		$this->assertGreaterThan($soon, $this->meta($booking_id, '_mhmrentiva_payment_deadline'));
	}

	/** A retried checkout: the same order is placed again with the booking it already has. */
	public function test_a_retried_checkout_keeps_its_booking_or_is_stopped(): void
	{
		$booking_id = $this->booking();
		$order      = $this->order($booking_id);
		$count      = static fn(): int => count(get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' )));
		$before     = $count();

		do_action('woocommerce_store_api_checkout_order_processed', $order);
		$this->assertSame($before, $count(), 'No second booking.');

		$this->resource->runs = false;
		$this->expectException(RouteException::class);
		do_action('woocommerce_store_api_checkout_order_processed', $order);
	}

	// ------------------------------------------------- the money landed

	/** @dataProvider let_go */
	public function test_late_money_confirms_when_there_is_room(array $meta): void
	{
		$booking_id = $this->booking($meta);

		$this->money_lands($this->order($booking_id));

		$this->assertSame('confirmed', $this->status($booking_id));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertSame(array( array( self::START, self::END, 3, array( $booking_id ), true ) ), $this->resource->counted);
	}

	public function test_money_in_time_confirms_without_a_count(): void
	{
		$booking_id = $this->booking();

		$this->money_lands($this->order($booking_id));

		$this->assertSame('confirmed', $this->status($booking_id));
		$this->assertSame(array(), $this->resource->counted);
	}

	/** @dataProvider refusals */
	public function test_late_money_revives_nothing_the_resource_refuses(callable $refuse, string $says): void
	{
		$refuse($this);
		foreach (self::let_go() as list($meta)) {
			$booking_id = $this->booking($meta);
			$order      = $this->order($booking_id);

			$this->money_lands($order);

			$this->assertSame($meta['_mhmrentiva_status'] ?? 'pending', $this->status($booking_id));
			$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
			$this->assertStringContainsString($says, implode(' ', $this->order_notes($order)), 'Staff read why, and that the money is there.');
		}
	}

	public function test_money_for_a_confirmed_booking_is_recorded_only_while_it_takes_place(): void
	{
		$confirmed = array( '_mhmrentiva_status' => 'confirmed' );

		$booking_id = $this->booking($confirmed);
		$this->money_lands($this->order($booking_id));
		$this->assertSame('paid', $this->meta($booking_id, '_mhmrentiva_payment_status'));

		$this->resource->runs = false;
		$booking_id           = $this->booking($confirmed);
		$order                = $this->order($booking_id);
		$this->money_lands($order);
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
		$this->assertStringContainsString('Refund the payment', implode(' ', $this->order_notes($order)));

		$this->add_on_off();
		$booking_id = $this->booking($confirmed);
		$this->money_lands($this->order($booking_id));
		$this->assertSame('pending', $this->meta($booking_id, '_mhmrentiva_payment_status'));
	}

	/** @testWith ["refunded"]
	 *            ["no_show"]
	 *            ["draft"]
	 */
	public function test_money_for_a_booking_that_is_closed_is_told_to_the_site(string $status): void
	{
		$booking_id = $this->booking(array( '_mhmrentiva_status' => $status ));
		$order      = $this->order($booking_id);
		$this->money_lands($order);

		$this->assertSame(array( $status, 'pending' ), array( $this->status($booking_id), $this->meta($booking_id, '_mhmrentiva_payment_status') ));
		$this->assertStringContainsString('Refund the payment', implode(' ', $this->order_notes($order)));
	}

	// ------------------------------------------------- the payment failed

	public function test_a_failed_payment_is_owed_again_under_the_lock(): void
	{
		$paid = array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_payment_status' => 'paid' );
		$fail = function (int $booking_id): string {
			$order = $this->order($booking_id);
			$order->set_date_paid(time() - 60);
			$order->save();

			return $this->bridge('reopen_payment', $booking_id, $order);
		};
		$read = fn(int $id): array => array( $this->status($id), $this->meta($id, '_mhmrentiva_payment_status') );

		$booking_id = $this->booking($paid);
		$this->assertSame('awaited', $fail($booking_id));
		$this->assertSame(array( 'pending', 'pending' ), $read($booking_id));
		$this->assertSame(array( $booking_id ), $this->resource->asked);

		$this->resource->runs = false;
		$booking_id           = $this->booking($paid);
		$this->assertSame('called_off', $fail($booking_id), 'Nothing waits for a payment any more.');
		$this->assertSame(array( 'confirmed', 'pending' ), $read($booking_id));

		foreach (array( fn() => $this->resource->state = 'unknown', fn() => $this->add_on_off() ) as $break) {
			$break();
			$booking_id = $this->booking($paid);
			$this->assertSame('unknown', $fail($booking_id));
			$this->assertSame(array( 'confirmed', 'paid' ), $read($booking_id));
		}
	}

	public function test_a_paid_order_put_on_hold_says_that_its_booking_was_called_off(): void
	{
		$hold = function (): string {
			$booking_id = $this->booking(array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_payment_status' => 'paid' ));
			$order      = $this->order($booking_id);
			$order->set_date_paid(time() - 60);
			$order->save();
			WooCommerceBridge::handle_order_status_change($order->get_id(), 'processing', 'on-hold', $order);

			return implode(' ', $this->order_notes($order));
		};
		$this->assertStringNotContainsString('Do not accept the payment', $hold());

		$this->resource->runs = false;
		$this->assertStringContainsString('Do not accept the payment', $hold());
	}

	// ------------------------------------------------- a replaced booking put back

	public function test_a_replaced_booking_is_put_back_when_there_is_room(): void
	{
		$cancelled  = array( '_mhmrentiva_status' => 'cancelled' );
		$booking_id = $this->booking($cancelled);
		$this->order($booking_id);
		$this->assertSame(array(), $this->bridge('put_back_replaced', array( array( $booking_id, 'pending' ) )));
		$this->assertSame('pending', $this->status($booking_id));

		foreach (array( fn() => $this->resource->conflicts = 1, fn() => $this->resource->runs = false, fn() => $this->add_on_off() ) as $refuse) {
			$refuse();
			$booking_id = $this->booking($cancelled);
			$this->order($booking_id);
			$this->assertSame(array( array( $booking_id, 'pending' ) ), $this->bridge('put_back_replaced', array( array( $booking_id, 'pending' ) )));
			$this->assertSame('cancelled', $this->status($booking_id));
		}
	}

	// ------------------------------------------------- staff

	/** @return array<string, array{0: callable, 1: string}> */
	public static function staff_refusals(): array
	{
		return array( 'called off' => array( static fn(self $t) => $t->resource->runs = false, 'has been called off' ) ) + self::refusals();
	}

	/** @dataProvider staff_refusals */
	public function test_staff_cannot_reopen_a_request_past_the_resource(callable $refuse, string $says): void
	{
		$request = array( PayAtPickup::META => PayAtPickup::VALUE );
		foreach (self::let_go() as list($meta)) {
			$booking_id = $this->booking($meta + $request);
			$this->assertTrue(RequestGate::change($booking_id, 'confirmed'), RequestGate::refusal($booking_id));
			$this->assertSame('confirmed', $this->status($booking_id));
		}

		$refuse($this);
		foreach (self::let_go() as list($meta)) {
			$booking_id = $this->booking($meta + $request);
			$this->assertFalse(RequestGate::change($booking_id, 'confirmed'));
			$this->assertStringContainsString($says, RequestGate::refusal($booking_id));
			$this->assertSame($meta['_mhmrentiva_status'] ?? 'pending', $this->status($booking_id));
		}
	}

	public function test_a_request_that_still_waits_is_approved_only_while_it_takes_place(): void
	{
		$request                   = array( PayAtPickup::META => PayAtPickup::VALUE );
		$this->resource->conflicts = 2;
		$booking_id                = $this->booking($request);
		$this->assertTrue(RequestGate::change($booking_id, 'confirmed'), 'More places sold by staff than there are: its own are still its own.');

		$this->resource->runs = false;
		$booking_id           = $this->booking($request);
		$this->assertFalse(RequestGate::change($booking_id, 'confirmed'));
		$this->assertSame('pending', $this->status($booking_id));
	}

	public function test_a_request_waits_no_longer_than_its_start(): void
	{
		$start      = time() + 2 * HOUR_IN_SECONDS;
		$booking_id = $this->booking(array( PayAtPickup::META => PayAtPickup::VALUE, '_mhmrentiva_start_ts' => $start, '_mhmrentiva_end_ts' => $start + 600 ));

		RequestExpiry::write($booking_id, time());

		$this->assertSame(gmdate('Y-m-d H:i:s', $start), $this->meta($booking_id, '_mhmrentiva_payment_deadline'));
	}

	/** @dataProvider staff_refusals */
	public function test_a_late_remainder_reopens_only_what_the_resource_allows(callable $refuse, string $says): void
	{
		$parked = function (): int {
			$booking_id = $this->booking(array( '_mhmrentiva_status' => 'cancelled' ));
			update_post_meta($booking_id, LatePayment::META, $this->order($booking_id)->get_id());

			return $booking_id;
		};

		$booking_id = $parked();
		$result     = LatePayment::reopen($booking_id, 1);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame('confirmed', $this->status($booking_id));

		$refuse($this);
		$booking_id = $parked();
		$result     = LatePayment::reopen($booking_id, 1);
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString($says, $result['message']);
		$this->assertSame('cancelled', $this->status($booking_id));
	}

	/** @return array{ok: bool, message: string} */
	private function by_hand(int $booking_id, string $kind): array
	{
		return ( new ReflectionMethod(DepositManagementAjax::class, 'settle_by_hand') )->invoke(null, $booking_id, $kind, 1);
	}

	/** @dataProvider staff_refusals */
	public function test_a_payment_recorded_by_hand_confirms_only_what_the_resource_allows(callable $refuse, string $says): void
	{
		$approval   = ( new \ReflectionClassConstant(DepositManagementAjax::class, 'SETTLE_APPROVAL') )->getValue();
		$lapsed     = array( '_mhmrentiva_payment_deadline' => self::PAST );
		$booking_id = $this->booking($lapsed);
		$result     = $this->by_hand($booking_id, $approval);
		$this->assertTrue($result['ok'], $result['message']);
		$this->assertSame('confirmed', $this->status($booking_id));

		$refuse($this);
		$booking_id = $this->booking($lapsed);
		$result     = $this->by_hand($booking_id, $approval);
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString($says, $result['message']);
		$this->assertSame(array( 'pending', 'pending' ), array( $this->status($booking_id), $this->meta($booking_id, '_mhmrentiva_payment_status') ));
	}

	public function test_a_remainder_paid_in_the_vehicle_is_recorded_under_the_lock(): void
	{
		$remaining = ( new \ReflectionClassConstant(DepositManagementAjax::class, 'SETTLE_REMAINING') )->getValue();
		$deposit   = array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_payment_status' => 'paid', '_mhmrentiva_payment_type' => 'deposit', '_mhmrentiva_remaining_amount' => 150 );

		$booking_id                = $this->booking($deposit);
		$this->resource->conflicts = 2;
		$this->assertTrue($this->by_hand($booking_id, $remaining)['ok']);
		$this->assertSame('0', $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame(array( 'START TRANSACTION', 'COMMIT' ), $this->transactions);

		foreach (array(
			'called off'           => fn() => $this->resource->runs = false,
			'could not be checked' => fn() => $this->resource->state = 'unknown',
			'be checked'           => fn() => $this->add_on_off(),
		) as $says => $break) {
			$break();
			$booking_id = $this->booking($deposit);
			$result     = $this->by_hand($booking_id, $remaining);
			$this->assertFalse($result['ok']);
			$this->assertStringContainsString($says, $result['message']);
			$this->assertSame('150', $this->meta($booking_id, '_mhmrentiva_remaining_amount'));
		}
	}

	// ------------------------------------------------- the cart

	/** @param array<string, mixed> $line */
	private function in_cart(array $line): void
	{
		WC()->cart->cart_contents['line'] = $line + array(
			'key'          => 'line',
			'product_id'   => $this->product->get_id(),
			'variation_id' => 0,
			'variation'    => array(),
			'quantity'     => 1,
			'data'         => $this->product,
			'data_hash'    => '',
			'line_total'   => 200.0,
			'line_tax'     => 0.0,
		);
	}

	/** @return array<string, array{0: string}> */
	public static function cart_checks(): array
	{
		return array(
			'cart'     => array( 'validate_cart_availability' ),
			'checkout' => array( 'validate_checkout_availability' ),
			'blocks'   => array( 'store_api_cart_errors' ),
		);
	}

	private function cart_says(string $check): string
	{
		wc_clear_notices();
		$errors = new \WP_Error();
		'store_api_cart_errors' === $check ? WooCommerceBridge::store_api_cart_errors($errors, WC()->cart) : WooCommerceBridge::$check();
		$said = array_merge($errors->get_error_messages(), array_column(wc_get_notices('error'), 'notice'));
		wc_clear_notices();

		return implode(' ', $said);
	}

	/** @dataProvider cart_checks */
	public function test_a_cart_line_cannot_pay_for_a_booking_that_is_over_or_unanswered(string $check): void
	{
		$this->in_cart(array( 'mhmrentiva_booking_id' => $this->booking() ));
		$this->assertSame('', $this->cart_says($check));

		$this->in_cart(array( 'mhmrentiva_booking_id' => $this->booking(array( '_mhmrentiva_status' => 'cancelled' )) ));
		$this->assertStringContainsString('was cancelled', $this->cart_says($check));
		$this->assertSame('validate_cart_availability' !== $check, isset(WC()->cart->cart_contents['line']));

		$this->add_on_off();
		$this->in_cart(array( 'mhmrentiva_booking_id' => $this->booking() ));
		$this->assertStringContainsString('can no longer be booked', $this->cart_says($check));
		$this->assertTrue(isset(WC()->cart->cart_contents['line']));
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed> A line still to be booked.
	 */
	private function pending_line(array $extra = array()): array
	{
		return array(
			'mhmrentiva_booking_pending' => true,
			'mhmrentiva_booking_price'   => 50.0,
			'mhmrentiva_booking_data'    => $extra + array(
				'resource'         => self::KEY,
				'line_key'         => 'aaaa',
				'pickup_date'      => '2031-03-11',
				'pickup_time'      => '10:00',
				'dropoff_date'     => '2031-03-11',
				'dropoff_time'     => '11:00',
				'payment_type'     => 'deposit',
				'deposit_amount'   => 50.0,
				'remaining_amount' => 150.0,
				'total_price'      => 200.0,
				'booking_type'     => 'transfer',
			),
		);
	}

	public function test_a_deposit_the_resource_no_longer_takes_becomes_a_full_payment(): void
	{
		$type = static fn(): string => WC()->cart->cart_contents['line']['mhmrentiva_booking_data']['payment_type'];

		$this->in_cart($this->pending_line());
		$this->bridge('reprice_late_deposit_lines', WC()->cart);
		$this->assertSame('deposit', $type());

		// The customer's own unpaid booking of an earlier try changes nothing.
		$booking_id              = $this->booking(array( '_mhmrentiva_payment_type' => 'deposit', BookingResources::LINE_META => 'aaaa' ));
		$this->resource->deposit = false;
		$this->in_cart($this->pending_line(array( 'booking_id' => $booking_id )));
		$this->bridge('reprice_late_deposit_lines', WC()->cart);
		$this->assertSame('full', $type());
		$this->assertSame(200.0, (float) WC()->cart->cart_contents['line']['mhmrentiva_booking_price']);

		// Its deposit was paid: its terms stand.
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		$this->in_cart($this->pending_line(array( 'booking_id' => $booking_id )));
		$this->bridge('reprice_late_deposit_lines', WC()->cart);
		$this->assertSame('deposit', $type());

		$this->add_on_off();
		$this->in_cart($this->pending_line());
		$this->bridge('reprice_late_deposit_lines', WC()->cart);
		$this->assertSame('deposit', $type(), 'Refused elsewhere, not repriced.');
	}

	public function test_places_are_sold_as_a_request_like_the_sites_own_transfers(): void
	{
		$line = $this->pending_line(array( 'payment_type' => 'full' ));
		$this->assertFalse(PayAtPickup::is_request_line($line), 'The site does not take requests.');

		add_filter('mhmrentiva_transfer_pay_at_pickup', '__return_true');
		$this->assertTrue(PayAtPickup::is_request_line($line));

		$this->in_cart($line);
		$this->assertFalse(RequestCartRule::is_mixed());
		WC()->cart->cart_contents['other'] = array( 'key' => 'other', 'data' => $this->product, 'quantity' => 1 );
		$this->assertTrue(RequestCartRule::is_mixed());

		$this->add_on_off();
		$this->assertFalse(PayAtPickup::is_request_line($line));
	}

	/** The rest is always paid at the start: nothing keeps the line alone in the cart. */
	public function test_the_online_remainder_rule_is_not_about_places(): void
	{
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn(): string => RemainingPolicy::ONLINE);

		$this->assertFalse(RemainingCartRule::is_online_line($this->pending_line()));
	}

	public function test_the_cart_names_what_was_chosen(): void
	{
		$named = array( 'key' => 'Booking', 'value' => 'Airport 10:00' );

		$this->assertContains($named, WooCommerceBridge::get_item_data(array(), $this->pending_line()));
		$this->assertContains($named, WooCommerceBridge::get_item_data(array(), array( 'mhmrentiva_booking_id' => $this->booking() )));
	}
}
