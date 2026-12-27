<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * The payment failed, the customer changed the cart (deposit to full, one more
 * product) and placed the order again. WooCommerce resumes an order only for
 * the same cart, so this is a new order; the first attempt's unpaid booking
 * gives its dates to the new order's booking instead of refusing them.
 *
 * And a deposit is taken only while the booking's own remainder date leaves
 * time for it, whichever way it is paid.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class RetryReplacesBookingTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private \WC_Product $product;

	private int $vehicle_id;

	/** @var list<array{0: int, 1: string, 2: string}> */
	private array $changes = array();

	/** @var callable */
	private $record;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->product    = $this->ensure_booking_product('100');
		$this->vehicle_id = $this->vehicle('Fiat Egea');

		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();

		// A nested START TRANSACTION would commit the test's own transaction.
		add_filter('query', static function ($query) {
			if ('RELEASE SAVEPOINT mhmrentiva_probe' === $query) {
				return 'RELEASE SAVEPOINT rv_test_none'; // Nor is it to be taken for somebody else's.
			}
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		});

		$this->changes = array();
		$this->record  = function ($id, $from, $to): void {
			$this->changes[] = array( (int) $id, (string) $from, (string) $to );
		};
		add_action('mhmrentiva_booking_status_changed', $this->record, 1, 3);
		add_action('mhmrentiva_booking_status_changed', array( WooCommerceBridge::class, 'sync_completed_to_wc' ), 10, 3);
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		add_action('woocommerce_store_api_checkout_order_processed', array( WooCommerceBridge::class, 'store_api_order_processed' ), 10, 1);
		add_action('woocommerce_checkout_order_processed', array( WooCommerceBridge::class, 'create_booking_from_order' ), 10, 3);
	}

	public function tearDown(): void
	{
		remove_action('mhmrentiva_booking_status_changed', $this->record, 1);
		if (function_exists('WC') && WC()->cart) {
			WC()->cart->empty_cart();
		}
		if (function_exists('WC') && WC()->session) {
			WC()->session->set('order_awaiting_payment', null);
			WC()->session->set('store_api_draft_order', null);
		}
		wc_clear_notices();
		parent::tearDown();
	}

	private function vehicle(string $title): int
	{
		$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => $title ));
		update_post_meta($id, '_mhmrentiva_price_per_day', 100);

		return $id;
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function snapshot(array $extra = array()): array
	{
		return array_merge(
			array(
				'vehicle_id'          => $this->vehicle_id,
				'pickup_date'         => '2031-03-10',
				'pickup_time'         => '10:00',
				'dropoff_date'        => '2031-03-13',
				'dropoff_time'        => '10:00',
				'guests'              => 2,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Customer',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Customer',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551234567',
				'payment_type'        => 'deposit',
				'deposit_amount'      => 200.0,
				'remaining_amount'    => 800.0,
				'payment_display'     => 'Deposit',
				'total_price'         => 1000.0,
				'rental_days'         => 3,
				'selected_addons'     => array(),
			),
			$extra
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function full(array $extra = array()): array
	{
		return $this->snapshot(array( 'payment_type' => 'full', 'remaining_amount' => 0 ) + $extra);
	}

	/**
	 * @param array<int, array<string, mixed>> $snapshots
	 */
	private function order(array $snapshots): \WC_Order
	{
		$order = wc_create_order();
		foreach ($snapshots as $snapshot) {
			$charge = 'deposit' === $snapshot['payment_type'] ? $snapshot['deposit_amount'] : $snapshot['total_price'];
			$item   = new \WC_Order_Item_Product();
			$item->set_product($this->product);
			$item->set_quantity(1);
			$item->set_subtotal( (string) $charge);
			$item->set_total( (string) $charge);
			$item->add_meta_data('_mhmrentiva_booking_data', $snapshot);
			$item->add_meta_data('_mhmrentiva_booking_pending', true);
			$item->add_meta_data('_mhmrentiva_booking_price', $charge);
			$order->add_item($item);
		}
		$order->calculate_totals();
		$order->save();

		return wc_get_order($order->get_id());
	}

	private function place(\WC_Order $order, bool $classic = true): \WC_Order
	{
		if ($classic) {
			do_action('woocommerce_checkout_order_processed', $order->get_id(), array(), $order);
		} else {
			// Checkout::create_or_update_draft_order() names the order before the hook.
			WC()->session->set('store_api_draft_order', $order->get_id());
			do_action('woocommerce_store_api_checkout_order_processed', $order);
		}

		return wc_get_order($order->get_id());
	}

	/**
	 * What the customer reads when the checkout stops; '' when it does not.
	 */
	private function refusal(\WC_Order $order, bool $classic = true): string
	{
		try {
			$this->place($order, $classic);
		} catch (\Exception $e) {
			return $e->getMessage();
		}

		return '';
	}

	/**
	 * A first attempt whose payment failed, as the session remembers it.
	 *
	 * @param array<int, array<string, mixed>> $snapshots
	 * @return array{0: \WC_Order, 1: list<int>}
	 */
	private function failed_attempt(array $snapshots, bool $classic = true): array
	{
		$order = $this->place($this->order($snapshots), $classic);
		$order->update_status('failed');
		WC()->session->set('order_awaiting_payment', $order->get_id());
		$this->changes = array();

		return array( wc_get_order($order->get_id()), $this->booking_ids($order) );
	}

	/**
	 * @return list<int>
	 */
	private function booking_ids(\WC_Order $order): array
	{
		$ids = array();
		foreach (wc_get_order($order->get_id())->get_items() as $item) {
			$ids[] = (int) $item->get_meta('_mhmrentiva_booking_id');
		}

		return $ids;
	}

	private function meta(int $booking_id, string $key): string
	{
		return (string) get_post_meta($booking_id, '_mhmrentiva_' . $key, true);
	}

	private function set_deadline(int $booking_id, int $seconds_from_now): string
	{
		$deadline = gmdate('Y-m-d H:i:s', time() + $seconds_from_now);
		update_post_meta($booking_id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, $deadline);

		return $deadline;
	}

	/**
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public static function checkouts(): array
	{
		return array(
			'classic, deposit to full'   => array( true, true ),
			'classic, full to deposit'   => array( true, false ),
			'Store API, deposit to full' => array( false, true ),
			'Store API, full to deposit' => array( false, false ),
		);
	}

	/**
	 * @dataProvider checkouts
	 */
	public function test_a_changed_payment_type_books_the_new_order_and_releases_the_first(bool $classic, bool $to_full): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $to_full ? $this->snapshot() : $this->full() ), $classic);

		$second    = $this->place($this->order(array( $to_full ? $this->full() : $this->snapshot() )), $classic);
		list($new) = $this->booking_ids($second);

		$this->assertGreaterThan(0, $new);
		$this->assertNotSame($old, $new);
		$this->assertSame(Status::PENDING, $this->meta($new, 'status'));
		$this->assertSame($to_full ? 'full' : 'deposit', $this->meta($new, 'payment_type'));
		$this->assertSame( (string) $second->get_id(), $this->meta($new, 'woocommerce_order_id'));

		$this->assertSame(Status::CANCELLED, $this->meta($old, 'status'));
		$this->assertSame('cancelled', wc_get_order($first->get_id())->get_status(), 'Nobody can pay the replaced order.');
		$this->assertSame(array( array( $old, Status::PENDING, Status::CANCELLED ) ), $this->changes, 'Told once, and only of the replaced booking.');
		$this->assertStringContainsString('#' . $second->get_id(), implode("\n", wp_list_pluck(get_post_meta($old, '_mhmrentiva_booking_history', true), 'note')), 'The staff read which order took its place.');
	}

	public function test_the_customer_is_not_mailed_a_cancellation(): void
	{
		$subjects = array();
		add_filter('pre_wp_mail', static function ($sent, $atts) use (&$subjects) {
			if (in_array('jane@example.com', (array) $atts['to'], true)) {
				$subjects[] = (string) $atts['subject'];
			}
			return true;
		}, 10, 2);
		add_action('mhmrentiva_booking_status_changed', array( BookingNotifications::class, 'on_status_changed' ), 10, 3);
		$cancellations = static function () use (&$subjects): array {
			return array_values(array_filter($subjects, static fn(string $subject): bool => false !== stripos($subject, 'cancel')));
		};

		$this->failed_attempt(array( $this->snapshot() ));
		list($new) = $this->booking_ids($this->place($this->order(array( $this->full() ))));
		$this->assertSame(array(), $cancellations(), 'The customer is at the checkout for the same rental.');

		Status::update_status($new, Status::CANCELLED);
		$this->assertCount(1, $cancellations(), 'Any other cancellation is still told.');
	}

	public function test_every_line_of_the_first_order_is_replaced(): void
	{
		$other = $this->vehicle('Renault Clio');
		list(, $old) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));

		$new = $this->booking_ids($this->place($this->order(array( $this->full(), $this->full(array( 'vehicle_id' => $other )) ))));

		$this->assertCount(2, array_filter($new));
		foreach ($new as $id) {
			$this->assertSame(Status::PENDING, $this->meta($id, 'status'));
		}
		$this->assertSame(array( array( $old[0], Status::PENDING, Status::CANCELLED ), array( $old[1], Status::PENDING, Status::CANCELLED ) ), $this->changes);
	}

	/** Two vehicles, the retry has only the first: the other one keeps its booking, and the next attempt finds both. */
	public function test_a_replaced_booking_leaves_its_sibling_findable(): void
	{
		$other = $this->vehicle('Renault Clio');
		list($first, $old) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));

		$second    = $this->place($this->order(array( $this->full() )));
		list($new) = $this->booking_ids($second);

		$this->assertSame(Status::CANCELLED, $this->meta($old[0], 'status'));
		$this->assertSame(Status::PENDING, $this->meta($old[1], 'status'));
		$this->assertSame('failed', wc_get_order($first->get_id())->get_status());
		$this->assertSame(array( $old[1] ), $this->booking_ids($first));

		// The session still names the first order; the second failed too.
		$second->update_status('failed');
		$third = $this->booking_ids($this->place($this->order(array( $this->snapshot(), $this->full(array( 'vehicle_id' => $other )) ))));
		$this->assertCount(2, array_filter($third));
		$this->assertSame(Status::CANCELLED, $this->meta($new, 'status'), 'The first vehicle was found on the second order.');
		$this->assertSame(Status::CANCELLED, $this->meta($old[1], 'status'), 'The other one on the first.');
		$this->assertSame('cancelled', wc_get_order($first->get_id())->get_status());
		$this->assertSame('cancelled', wc_get_order($second->get_id())->get_status());
	}

	public function test_two_replacements_in_a_row_are_both_found(): void
	{
		$other = $this->vehicle('Renault Clio');
		$clio  = array( 'vehicle_id' => $other );
		$this->failed_attempt(array( $this->snapshot(), $this->snapshot($clio) ));

		$second = $this->place($this->order(array( $this->full() )));
		$second->update_status('failed');
		$third = $this->place($this->order(array( $this->full($clio) )));
		$third->update_status('failed');

		$last = $this->booking_ids($this->place($this->order(array( $this->snapshot(), $this->snapshot($clio) ))));

		$this->assertCount(2, array_filter($last));
		$this->assertSame('cancelled', wc_get_order($second->get_id())->get_status());
		$this->assertSame('cancelled', wc_get_order($third->get_id())->get_status());
	}

	public function test_replacing_every_booking_cancels_the_old_order_whole(): void
	{
		$other = $this->vehicle('Renault Clio');
		$clio  = array( 'vehicle_id' => $other );
		list($first) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot($clio) ));
		$seat = new \WC_Product_Simple();
		$seat->set_name('Child seat to keep');
		$seat->set_regular_price('50');
		$seat->save();
		$first->add_product($seat);
		$first->save();

		$this->place($this->order(array( $this->full(), $this->full($clio) )));

		$this->assertSame('cancelled', wc_get_order($first->get_id())->get_status());
		$this->assertCount(3, wc_get_order($first->get_id())->get_items());
	}

	/**
	 * All or nothing: the customer reads "not available" and must still hold
	 * what they held before.
	 *
	 * @dataProvider checkout_kinds
	 */
	public function test_a_refused_later_line_gives_the_first_booking_back(bool $classic): void
	{
		$other = $this->vehicle('Renault Clio');
		list($first, $old) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ), $classic);
		$this->hold_dates_of($old[1]);

		$order = $this->order(array( $this->full(), $this->full(array( 'vehicle_id' => $other )) ));
		$this->assertStringContainsString('no longer available', $this->refusal($order, $classic));

		$this->assertSame(array( 0, 0 ), $this->booking_ids($order));
		$this->assertSame(Status::PENDING, $this->meta($old[0], 'status'));
		$this->assertSame(Status::PENDING, $this->meta($old[1], 'status'));
		$this->assertSame('failed', wc_get_order($first->get_id())->get_status());
		$this->assertSame(array(), $this->changes, 'Nobody hears of a change that did not stand.');

		// The second vehicle leaves the cart: the first is still theirs to take.
		$last = $this->place($this->order(array( $this->full() )), $classic);
		$this->assertSame(Status::PENDING, $this->meta($this->booking_ids($last)[0], 'status'));
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function checkout_kinds(): array
	{
		return array(
			'classic'   => array( true ),
			'Store API' => array( false ),
		);
	}

	public function test_a_first_booking_that_cannot_be_given_back_is_told_cancelled(): void
	{
		$other = $this->vehicle('Renault Clio');
		list($first, $old) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));
		$this->hold_dates_of($old[1]);
		$block = static function ($check, $id, $key, $value) use ($old) {
			return (int) $id === $old[0] && '_mhmrentiva_status' === $key && Status::PENDING === $value ? false : $check;
		};
		add_filter('update_post_metadata', $block, 10, 4);

		$this->refusal($this->order(array( $this->full(), $this->full(array( 'vehicle_id' => $other )) )));
		remove_filter('update_post_metadata', $block, 10);

		$this->assertSame(Status::CANCELLED, $this->meta($old[0], 'status'));
		$this->assertContains(array( $old[0], Status::PENDING, Status::CANCELLED ), $this->changes);
		$this->assertSame(array( $old[1] ), $this->booking_ids($first), 'Nobody can pay for it; the other vehicle still can be paid.');
		$this->assertSame('failed', wc_get_order($first->get_id())->get_status());
	}

	/**
	 * What another request does to the first order while a later line of the
	 * second one is still being booked.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function meanwhile(): array
	{
		return array(
			'paid'      => array( 'processing', 'processing' ),
			'cancelled' => array( 'cancelled', 'cancelled' ),
		);
	}

	/**
	 * @dataProvider meanwhile
	 */
	public function test_a_first_order_that_is_settled_meanwhile_does_not_get_its_booking_back(string $becomes, string $stays): void
	{
		$other = $this->vehicle('Renault Clio');
		list($first, $old) = $this->failed_attempt(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));
		$this->hold_dates_of($old[1]);
		$settle = static function ($data) use ($first, $other, $becomes): void {
			if ( (int) ( $data['vehicle_id'] ?? 0 ) === $other) {
				wc_get_order($first->get_id())->update_status($becomes);
			}
		};
		add_action('mhmrentiva_before_booking_creation', $settle);

		$this->refusal($this->order(array( $this->full(), $this->full(array( 'vehicle_id' => $other )) )));
		remove_action('mhmrentiva_before_booking_creation', $settle);

		$this->assertSame(Status::CANCELLED, $this->meta($old[0], 'status'));
		$this->assertSame($stays, wc_get_order($first->get_id())->get_status());
	}

	public function test_a_throw_after_the_booking_was_made_takes_it_back(): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		// The remainder events are written once the transaction has ended.
		$boom = static function (string $query): string {
			if (in_array('flush_after_commit', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
				throw new \LogicException('after the commit');
			}
			return $query;
		};
		$order = $this->order(array( $this->snapshot(array( 'guests' => 3 )) ));
		add_filter('query', $boom);
		$said = $this->refusal($order);
		remove_filter('query', $boom);

		$this->assertSame('after the commit', $said, 'The premise.');
		$this->assertSame(Status::PENDING, $this->meta($old, 'status'), 'The first attempt stands.');
		$this->assertSame('failed', wc_get_order($first->get_id())->get_status());
		$this->assertSame(array( $old ), get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => '_mhmrentiva_vehicle_id', 'meta_value' => $this->vehicle_id )));
	}

	/**
	 * WooCommerce saves the line after its booking was made; a listener of that
	 * save may throw, once or every time.
	 *
	 * @dataProvider line_save_failures
	 */
	public function test_a_line_that_cannot_be_saved_leaves_no_booking_behind(bool $every_time): void
	{
		$other  = $this->vehicle('Renault Clio');
		$order  = $this->order(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));
		$thrown = false;
		$boom   = static function ($item) use ($other, $every_time, &$thrown): void {
			$data = $item->get_meta('_mhmrentiva_booking_data');
			if ( (int) ( $data['vehicle_id'] ?? 0 ) !== $other) {
				return;
			}
			if ($thrown ? $every_time : (bool) $item->get_meta('_mhmrentiva_booking_id')) {
				$thrown = true;
				throw new \RuntimeException('the line was not saved');
			}
		};
		add_action('woocommerce_before_order_item_object_save', $boom);
		$said = $this->refusal($order);
		remove_action('woocommerce_before_order_item_object_save', $boom);

		$this->assertSame('the line was not saved', $said, 'The premise.');
		$this->assertTrue($thrown);
		$this->assertSame(array(), get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'meta_key' => '_mhmrentiva_vehicle_id', 'meta_value' => array( $this->vehicle_id, $other ), 'meta_compare' => 'IN' )));
	}

	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function line_save_failures(): array
	{
		return array(
			'once'       => array( false ),
			'every time' => array( true ),
		);
	}

	/**
	 * After payment nothing can stop the order: its bookings stay, and the next
	 * visit links the one whose line was not saved instead of booking it twice.
	 */
	public function test_a_paid_order_keeps_its_bookings_when_a_line_cannot_be_saved(): void
	{
		$other = $this->vehicle('Renault Clio');
		$order = $this->order(array( $this->snapshot(), $this->snapshot(array( 'vehicle_id' => $other )) ));
		$order->set_status('processing');
		$order->save();
		$boom = static function ($item) use ($other): void {
			$data = $item->get_meta('_mhmrentiva_booking_data');
			if ( (int) ( $data['vehicle_id'] ?? 0 ) === $other && $item->get_meta('_mhmrentiva_booking_id')) {
				throw new \RuntimeException('the line was not saved');
			}
		};
		$count = fn(): array => get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'meta_key' => '_mhmrentiva_vehicle_id', 'meta_value' => array( $this->vehicle_id, $other ), 'meta_compare' => 'IN' ));

		add_action('woocommerce_before_order_item_object_save', $boom);
		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());
		remove_action('woocommerce_before_order_item_object_save', $boom);

		$made = $count();
		$this->assertCount(2, $made);
		$this->assertCount(1, array_filter($this->booking_ids($order)), 'The premise: one line is not linked.');

		WooCommerceBridge::create_booking_from_order_fallback($order->get_id());

		$this->assertSame($made, $count());
		$this->assertEqualsCanonicalizing($made, $this->booking_ids($order));
	}

	/**
	 * The order that cannot be saved either does not leave the replaced
	 * booking cancelled, nor hide why the checkout stopped. An Error, because
	 * WC_Order::save() swallows an Exception itself.
	 */
	public function test_an_order_that_cannot_be_saved_still_gives_the_replaced_booking_back(): void
	{
		$first      = $this->place($this->order(array( $this->snapshot() )));
		list($kept) = $this->booking_ids($first);
		WC()->session->set('order_awaiting_payment', $first->get_id());
		$order = $this->order(array( $this->full() ));
		$boom  = static function ($saved) use ($order): void {
			if ($saved->get_id() === $order->get_id()) {
				throw new \Error('the order was not saved');
			}
		};

		$said = '';
		add_action('woocommerce_before_order_object_save', $boom);
		try {
			$this->place($order);
		} catch (\Error $e) {
			$said = $e->getMessage();
		}
		remove_action('woocommerce_before_order_object_save', $boom);

		$this->assertSame('the order was not saved', $said);
		$this->assertSame(Status::PENDING, $this->meta($kept, 'status'));
	}

	/**
	 * "Full" chosen at the checkout keeps the line's deposit so the customer
	 * can switch back; the booking is a full payment, with nothing left of it.
	 */
	public function test_a_line_switched_to_full_is_booked_as_a_full_payment(): void
	{
		list($id) = $this->booking_ids($this->place($this->order(array( $this->full(array( 'deposit_type' => 'percentage' )) ))));

		$this->assertSame('full', $this->meta($id, 'payment_type'));
		$this->assertEqualsWithDelta(1000.0, (float) $this->meta($id, 'deposit_amount'), 0.001);
		$this->assertEqualsWithDelta(0.0, (float) $this->meta($id, 'remaining_amount'), 0.001);
		$this->assertSame('full_payment', $this->meta($id, 'deposit_type'));
		$this->assertSame('Full Payment', $this->meta($id, 'payment_display'));
	}

	/**
	 * The office took the money by hand and marked it: the order never held
	 * any, so what happens to it says nothing about that money.
	 *
	 * @dataProvider unpaid_order_ends
	 */
	public function test_an_unpaid_order_does_not_undo_a_payment_recorded_by_hand(string $becomes, string $recorded): void
	{
		$order    = $this->place($this->order(array( $this->snapshot() )));
		list($id) = $this->booking_ids($order);
		update_post_meta($id, '_mhmrentiva_payment_status', $recorded);
		update_post_meta($id, '_mhmrentiva_status', Status::CONFIRMED);

		wc_get_order($order->get_id())->update_status($becomes);

		$this->assertSame($recorded, $this->meta($id, 'payment_status'));
		$this->assertSame(Status::CONFIRMED, $this->meta($id, 'status'));
		$this->assertStringNotContainsString('cancelled automatically', $this->notes($order));
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function unpaid_order_ends(): array
	{
		return array(
			'failed'                  => array( 'failed', 'paid' ),
			'on hold'                 => array( 'on-hold', 'paid' ),
			'failed, partly refunded' => array( 'failed', 'partially_refunded' ),
		);
	}

	/**
	 * An order that was paid and is not any more: the debt is open again.
	 *
	 * @dataProvider paid_order_failures
	 */
	public function test_a_paid_order_that_fails_reopens_the_debt(string $status, string $stays): void
	{
		$order    = $this->place($this->order(array( $this->snapshot() )));
		list($id) = $this->booking_ids($order);
		wc_get_order($order->get_id())->update_status('processing');
		$this->assertSame(Status::CONFIRMED, $this->meta($id, 'status'), 'The premise.');
		update_post_meta($id, '_mhmrentiva_status', $status);
		$this->changes = array();

		wc_get_order($order->get_id())->update_status('failed');

		$this->assertSame('pending', $this->meta($id, 'payment_status'));
		$this->assertSame($stays, $this->meta($id, 'status'));
		$this->assertSame($stays === $status ? array() : array( array( $id, $status, $stays ) ), $this->changes);
		if ($stays === $status) {
			$this->assertStringNotContainsString('cancelled automatically', $this->notes($order), 'A rental under way is not cancelled for it.');
			$this->assertStringContainsString('Booking #' . $id . ' keeps its status', $this->notes($order));
		} else {
			$this->assertStringContainsString('cancelled automatically', $this->notes($order));
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function paid_order_failures(): array
	{
		return array(
			'confirmed'   => array( Status::CONFIRMED, Status::PENDING ),
			'in progress' => array( Status::IN_PROGRESS, Status::IN_PROGRESS ),
			'completed'   => array( Status::COMPLETED, Status::COMPLETED ),
		);
	}

	/**
	 * Closed for good: a failed payment has nothing to say.
	 */
	public function test_a_failed_order_leaves_a_closed_booking_alone(): void
	{
		$order    = $this->place($this->order(array( $this->snapshot() )));
		list($id) = $this->booking_ids($order);
		update_post_meta($id, '_mhmrentiva_payment_status', 'refunded');
		update_post_meta($id, '_mhmrentiva_status', Status::REFUNDED);

		wc_get_order($order->get_id())->update_status('failed');

		$this->assertSame('refunded', $this->meta($id, 'payment_status'));
		$this->assertStringNotContainsString('cancelled automatically', $this->notes($order));
	}

	/**
	 * Another request cancels the booking between the failure's read and its
	 * write: the dates are not taken again.
	 *
	 * @dataProvider unpaid_order_ends
	 */
	public function test_a_cancellation_that_crosses_the_failure_stands(string $becomes): void
	{
		$order    = $this->place($this->order(array( $this->snapshot() )));
		list($id) = $this->booking_ids($order);
		wc_get_order($order->get_id())->update_status('processing');
		$this->changes = array();
		$cancel        = static function ($meta_id, $object_id, $key) use ($id): void {
			global $wpdb;
			if ( (int) $object_id === $id && '_mhmrentiva_payment_status' === $key) {
				$wpdb->update($wpdb->postmeta, array( 'meta_value' => Status::CANCELLED ), array( 'post_id' => $id, 'meta_key' => '_mhmrentiva_status' ));
				wp_cache_delete($id, 'post_meta');
			}
		};
		add_action('updated_post_meta', $cancel, 10, 3);
		wc_get_order($order->get_id())->update_status($becomes);
		remove_action('updated_post_meta', $cancel, 10);

		$this->assertSame(Status::CANCELLED, $this->meta($id, 'status'));
		$this->assertSame(array(), $this->changes);
	}

	private function notes(\WC_Order $order): string
	{
		return implode("\n", array_map(static fn($note): string => (string) $note->content, wc_get_order_notes(array( 'order_id' => $order->get_id() ))));
	}

	/**
	 * A bank page left open: its answer comes after the customer chose the
	 * other amount.
	 */
	public function test_a_late_failure_of_the_replaced_order_does_not_take_the_dates_again(): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		list($new)               = $this->booking_ids($this->place($this->order(array( $this->full() ))));

		wc_get_order($first->get_id())->update_status('failed');

		$this->assertSame(Status::CANCELLED, $this->meta($old, 'status'));
		$this->assertSame(Status::PENDING, $this->meta($new, 'status'));
	}

	/**
	 * The booking is replaced between the failure's read and its write.
	 */
	public function test_a_failure_that_crosses_the_replacement_does_not_take_the_dates_again(): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$first->update_status('pending');
		$cancel = static function ($meta_id, $id, $key) use ($old): void {
			if ( (int) $id === $old && '_mhmrentiva_payment_status' === $key) {
				update_post_meta($old, '_mhmrentiva_status', Status::CANCELLED);
			}
		};
		update_post_meta($old, '_mhmrentiva_payment_status', '');
		add_action('updated_post_meta', $cancel, 10, 3);

		wc_get_order($first->get_id())->update_status('failed');
		remove_action('updated_post_meta', $cancel, 10);

		$this->assertSame(Status::CANCELLED, $this->meta($old, 'status'));
	}

	/**
	 * Someone else's confirmed booking over a booking's vehicle and dates.
	 */
	private function hold_dates_of(int $booking_id): void
	{
		$stranger = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		foreach (array( 'vehicle_id', 'start_ts', 'end_ts' ) as $key) {
			update_post_meta($stranger, '_mhmrentiva_' . $key, get_post_meta($booking_id, '_mhmrentiva_' . $key, true));
		}
		update_post_meta($stranger, '_mhmrentiva_status', Status::CONFIRMED);
	}

	/**
	 * Seen in the browser: a cart refresh still running while the second order
	 * was placed wrote the first order back into the session.
	 */
	public function test_a_session_that_still_names_the_first_order_finds_the_last_one(): void
	{
		list($first) = $this->failed_attempt(array( $this->snapshot() ));
		$second      = $this->place($this->order(array( $this->full() )));
		$second->update_status('failed');
		$this->assertSame($first->get_id(), WC()->session->get('order_awaiting_payment'), 'The premise.');

		WC()->cart->add_to_cart($this->product->get_id(), 1, 0, array(), array(
			'mhmrentiva_booking_data'    => $this->snapshot(),
			'mhmrentiva_booking_price'   => 200.0,
			'mhmrentiva_booking_pending' => true,
		));
		WooCommerceBridge::validate_checkout_availability();
		$this->assertSame(0, wc_notice_count('error'));

		$third = $this->place($this->order(array( $this->snapshot() )));

		$this->assertSame(Status::PENDING, $this->meta($this->booking_ids($third)[0], 'status'));
		$this->assertSame(Status::CANCELLED, $this->meta($this->booking_ids($second)[0], 'status'));
	}

	public function test_a_first_booking_that_was_paid_is_never_replaced(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		update_post_meta($old, '_mhmrentiva_status', Status::CONFIRMED);
		update_post_meta($old, '_mhmrentiva_payment_status', 'paid');

		$this->assertStringContainsString('no longer available', $this->refusal($this->order(array( $this->full() ))));

		$this->assertSame(Status::CONFIRMED, $this->meta($old, 'status'));
		$this->assertSame(array(), $this->changes);
	}

	public function test_dates_someone_else_holds_are_refused_and_the_first_booking_stays(): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$this->hold_dates_of($old);

		$this->assertStringContainsString('no longer available', $this->refusal($this->order(array( $this->full() ))));

		$this->assertSame(Status::PENDING, $this->meta($old, 'status'));
		$this->assertSame('failed', wc_get_order($first->get_id())->get_status());
	}

	public function test_only_the_session_s_own_order_is_replaced(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		WC()->session->set('order_awaiting_payment', null);

		$this->assertStringContainsString('no longer available', $this->refusal($this->order(array( $this->full() ))), 'Another visitor.');
		$this->assertSame(Status::PENDING, $this->meta($old, 'status'));
	}

	public function test_a_payment_that_lands_on_the_replaced_order_is_reported(): void
	{
		list($first, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		list($new)               = $this->booking_ids($this->place($this->order(array( $this->full() ))));

		wc_get_order($first->get_id())->payment_complete('late-callback');

		$this->assertSame(Status::CANCELLED, $this->meta($old, 'status'));
		$this->assertSame(Status::PENDING, $this->meta($new, 'status'));
		$notes = implode("\n", wp_list_pluck(wc_get_order_notes(array( 'order_id' => $first->get_id() )), 'content'));
		$this->assertStringContainsString('was not confirmed', $notes);
	}

	public function test_a_booking_write_that_does_not_hold_books_nothing(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$block = static function ($check, $id, $key, $value) use ($old) {
			return (int) $id === $old && '_mhmrentiva_status' === $key && Status::CANCELLED === $value ? false : $check;
		};
		add_filter('update_post_metadata', $block, 10, 4);

		$order = $this->order(array( $this->full() ));
		$said  = $this->refusal($order);
		remove_filter('update_post_metadata', $block, 10);

		$this->assertStringContainsString('could not be created', $said, 'Both or none.');

		$this->assertSame(array( 0 ), $this->booking_ids($order));
		$this->assertSame(array(), $this->changes);
	}

	public function test_a_kept_deposit_keeps_the_remainder_date_the_customer_was_given(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$deadline          = $this->set_deadline($old, 5 * HOUR_IN_SECONDS);
		update_post_meta($old, \MHMRentiva\Admin\Booking\Helpers\CancellationWindow::FROZEN_HOURS_META, '48');

		// Something else in the cart changed; the deposit did not.
		list($new) = $this->booking_ids($this->place($this->order(array( $this->snapshot(array( 'guests' => 3 )) ))));

		$this->assertSame($deadline, (string) get_post_meta($new, RemainingFreeze::DEADLINE_META, true));
		$this->assertSame(RemainingPolicy::ONLINE, RemainingPolicy::of_booking($new));
		$this->assertSame('48', (string) get_post_meta($new, \MHMRentiva\Admin\Booking\Helpers\CancellationWindow::FROZEN_HOURS_META, true));
	}

	/**
	 * The cart line asks the first booking; so does the order.
	 */
	public function test_a_deposit_the_first_booking_can_no_longer_take_is_refused_whatever_the_vehicle_says_now(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$this->set_deadline($old, 30 * MINUTE_IN_SECONDS);
		$this->assertSame(RemainingPolicy::PICKUP, RemainingPolicy::for_vehicle($this->vehicle_id), 'The premise.');

		$this->assertStringContainsString('deposit is no longer available', $this->refusal($this->order(array( $this->snapshot(array( 'guests' => 3 )) ))));

		$this->assertSame(Status::PENDING, $this->meta($old, 'status'));
	}

	public function test_remainder_terms_that_are_not_kept_book_nothing(): void
	{
		list(, list($old)) = $this->failed_attempt(array( $this->snapshot() ));
		$this->set_deadline($old, 5 * HOUR_IN_SECONDS);
		$block = static function ($check, $id, $key) use ($old) {
			return (int) $id !== $old && RemainingPolicy::BOOKING_META === $key ? false : $check;
		};
		add_filter('update_post_metadata', $block, 10, 3);
		add_filter('add_post_metadata', $block, 10, 3);

		$order = $this->order(array( $this->snapshot(array( 'guests' => 3 )) ));
		$said  = $this->refusal($order);
		remove_filter('update_post_metadata', $block, 10);
		remove_filter('add_post_metadata', $block, 10);

		$this->assertStringContainsString('could not be created', $said);
		$this->assertSame(array( 0 ), $this->booking_ids($order));
	}

	public function test_a_new_deposit_is_refused_once_its_time_has_passed(): void
	{
		$soon   = time() + 30 * HOUR_IN_SECONDS;
		$online = static fn() => RemainingPolicy::ONLINE;
		add_filter('mhmrentiva_vehicle_remaining_policy', $online);
		$dates = array(
			'pickup_date'  => wp_date('Y-m-d', $soon),
			'pickup_time'  => wp_date('H:i', $soon),
			'dropoff_date' => wp_date('Y-m-d', $soon + 3 * DAY_IN_SECONDS),
			'dropoff_time' => wp_date('H:i', $soon),
		);
		$this->assertFalse(RemainingFreeze::deposit_allowed($this->vehicle_id, $soon), 'The premise.');

		$order = $this->order(array( $this->snapshot($dates) ));
		$this->assertStringContainsString('deposit is no longer available', $this->refusal($order), 'The cart was priced before the deposit ended.');
		$this->assertSame(array( 0 ), $this->booking_ids($order));

		$full = $this->place($this->order(array( $this->full($dates) )));
		$this->assertGreaterThan(0, $this->booking_ids($full)[0]);
	}

	/**
	 * @return array<string, array{0: string, 1: int|null, 2: bool}>
	 */
	public static function pay_pages(): array
	{
		return array(
			'deposit, date passed'      => array( 'deposit', -HOUR_IN_SECONDS, false ),
			'deposit, within the hour'  => array( 'deposit', 30 * MINUTE_IN_SECONDS, false ),
			'deposit, time left'        => array( 'deposit', 2 * HOUR_IN_SECONDS, true ),
			'deposit, rest at pickup'   => array( 'deposit', null, true ),
			'full payment, date passed' => array( 'full', -HOUR_IN_SECONDS, true ),
		);
	}

	/**
	 * @dataProvider pay_pages
	 */
	public function test_a_deposit_is_taken_only_while_the_rest_can_still_be_paid(string $type, ?int $left, bool $taken): void
	{
		list($order, list($booking)) = $this->failed_attempt(array( 'deposit' === $type ? $this->snapshot() : $this->full() ));
		if (null !== $left) {
			$this->set_deadline($booking, $left);
		}

		// The order-pay form.
		WooCommerceBridge::claim_before_pay($order);
		$this->assertSame($taken ? 0 : 1, wc_notice_count('error'));

		// The same order resumed by the Store API.
		$said = $this->refusal($order, false);
		if ($taken) {
			$this->assertSame('', $said);
		} else {
			$this->assertStringContainsString('deposit for this booking can no longer be paid', $said);
		}
	}

	public function test_a_lapsed_booking_is_not_revived_for_a_deposit_that_would_be_lost(): void
	{
		list($order, list($booking)) = $this->failed_attempt(array( $this->snapshot() ));
		$this->set_deadline($booking, -HOUR_IN_SECONDS);
		update_post_meta($booking, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', time() - 60));

		WooCommerceBridge::claim_before_pay($order);

		$this->assertSame(1, wc_notice_count('error'));
		$this->assertLessThan(gmdate('Y-m-d H:i:s'), $this->meta($booking, 'payment_deadline'), 'Not taken back.');
	}
}
