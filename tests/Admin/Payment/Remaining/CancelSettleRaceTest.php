<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Tests\Support\SecondConnection;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * A cancellation and the settlement of a remaining payment meet on one
 * booking: one decides after the other, on what the other left.
 *
 * The other request is a second database connection (SecondConnection): the
 * session that holds a lock never waits for it, so one connection cannot show
 * a wait or a refusal. That connection cannot see uncommitted rows, so these
 * tests leave the framework's transaction, commit what they create and remove
 * it by hand in tearDown().
 *
 * @covers \MHMRentiva\Admin\Booking\Helpers\CancellationHandler::cancel_booking
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::handle_order_status_change
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::retry_remaining_settlement
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::claim_before_pay
 * @covers \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking
 */
final class CancelSettleRaceTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private SecondConnection $other;

	private int $posts_before;

	private int $comments_before;

	private int $options_before;

	/** @var list<int> */
	private array $orders = array();

	/** @var list<int> */
	private array $users = array();

	/** @var list<array{0: string, 1: callable, 2: int}> */
	private array $hooks = array();

	/** @var list<string> */
	private array $queries = array();

	/** @var mixed */
	private $request_time;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();

		global $wpdb;

		// Out of the framework's transaction, and back to a request's own
		// mode: every statement commits unless the code under test opens a
		// transaction itself.
		self::commit_transaction();
		$wpdb->query('SET autocommit = 1');

		$this->posts_before    = (int) $wpdb->get_var("SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}");
		$this->comments_before = (int) $wpdb->get_var("SELECT COALESCE(MAX(comment_ID), 0) FROM {$wpdb->comments}");
		$this->options_before  = (int) $wpdb->get_var("SELECT COALESCE(MAX(option_id), 0) FROM {$wpdb->options}");
		$this->request_time    = $_SERVER['REQUEST_TIME'] ?? null;
		// Each test is a request that starts now, not when the suite did.
		$this->start_request(time());

		$this->other = new SecondConnection();

		wc_load_cart();
		wc_clear_notices();
	}

	public function tearDown(): void
	{
		global $wpdb;

		foreach ($this->hooks as $hook) {
			remove_filter($hook[0], $hook[1], $hook[2]);
		}
		$this->hooks = array();
		$this->other->close();

		if (null === $this->request_time) {
			unset($_SERVER['REQUEST_TIME']);
		} else {
			$_SERVER['REQUEST_TIME'] = $this->request_time;
		}
		$this->forget_request_start();

		wp_unschedule_hook('mhmrentiva_remaining_settle_retry');

		foreach ($this->orders as $order_id) {
			$order = wc_get_order($order_id);
			if ($order instanceof \WC_Order) {
				$order->delete(true);
			}
		}
		$this->orders = array();

		$post_ids = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID > %d ORDER BY ID DESC", $this->posts_before));
		foreach (array_map('intval', (array) $post_ids) as $post_id) {
			$product = 'product' === get_post_type($post_id) ? wc_get_product($post_id) : null;
			if ($product instanceof \WC_Product) {
				$product->delete(true);
				continue;
			}
			wp_delete_post($post_id, true);
		}
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID > %d", $this->posts_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id > %d", $this->posts_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->commentmeta} WHERE comment_id > %d", $this->comments_before));
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->comments} WHERE comment_ID > %d", $this->comments_before));
		foreach ($this->users as $user_id) {
			self::delete_user($user_id);
		}
		$this->users = array();
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_id > %d", $this->options_before));
		wp_cache_flush();

		wc_clear_notices();
		parent::tearDown();
	}

	// --- helpers ----------------------------------------------------------

	private function hook(string $name, callable $callback, int $priority = 10, int $args = 1): void
	{
		add_filter($name, $callback, $priority, $args);
		$this->hooks[] = array( $name, $callback, $priority );
	}

	/**
	 * The bridge remembers when the request started; a test that plays a later
	 * request makes it ask again.
	 */
	private function forget_request_start(): void
	{
		$memo = new \ReflectionProperty(WooCommerceBridge::class, 'request_started');
		$memo->setAccessible(true);
		$memo->setValue(null, null);
	}

	private function start_request(int $at): void
	{
		$_SERVER['REQUEST_TIME'] = $at;
		$this->forget_request_start();
	}

	/**
	 * The tests that pay an order behind this request's back write the orders
	 * tables directly. Asked before anything is created.
	 */
	private function require_orders_tables(): void
	{
		if (! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('This test pays an order with raw SQL on the HPOS orders tables, which this suite\'s bootstrap switches on; on posts storage it has nothing to write to.');
		}
	}

	/** One second is the shortest a row lock can be told to wait. */
	private function wait_one_second(): void
	{
		$this->hook('mhmrentiva_booking_lock_wait', static fn() => 1);
	}

	/**
	 * A wait well past a commitAfter(1): with a one-second wait the commit and
	 * the timeout land together and a slow runner reports the booking busy.
	 * Added last, so it wins over wait_one_second().
	 */
	private function wait_past_the_commit(): void
	{
		$this->hook('mhmrentiva_booking_lock_wait', static fn() => 5, 20);
	}

	/**
	 * A confirmed deposit booking owing 1,000: the deposit paid through
	 * WooCommerce, the remaining-payment link built and unpaid.
	 *
	 * @return array{0: int, 1: int} Booking id, link order id.
	 */
	private function booking_with_link(): array
	{
		$customer      = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		$this->users[] = $customer;
		$booking_id    = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		foreach (array(
			'_mhmrentiva_customer_user_id' => $customer,
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_payment_status'   => 'paid',
			'_mhmrentiva_status'           => 'confirmed',
			'_mhmrentiva_total_price'      => '1500',
			'_mhmrentiva_deposit_amount'   => '500',
			'_mhmrentiva_remaining_amount' => '1000',
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
		$this->orders[] = (int) $this->create_paid_order_for_booking($booking_id, '500')->get_id();

		$link = RemainingPaymentHandler::get_or_create_remaining_order($booking_id);
		$this->assertInstanceOf(\WC_Order::class, $link);
		$this->orders[] = (int) $link->get_id();

		return array( $booking_id, (int) $link->get_id() );
	}

	private function meta_sql(int $booking_id, string $key): string
	{
		global $wpdb;

		return $wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $booking_id, $key);
	}

	/** What is committed, as another request reads it. */
	private function committed(int $booking_id, string $key): string
	{
		return (string) $this->other->value($this->meta_sql($booking_id, $key));
	}

	private function set_meta_sql(int $booking_id, string $key, string $value): string
	{
		global $wpdb;

		return $wpdb->prepare("UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s", $value, $booking_id, $key);
	}

	private function lock_row_sql(int $booking_id): string
	{
		global $wpdb;

		return $wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $booking_id);
	}

	/**
	 * Mark an order paid the way another request would leave it: in the
	 * database only, behind the copy this request has loaded.
	 */
	private function pay_order_elsewhere(int $order_id): void
	{
		global $wpdb;

		$this->other->run($wpdb->prepare("UPDATE {$wpdb->prefix}wc_orders SET status = 'wc-processing' WHERE id = %d", $order_id));
		$this->other->run($wpdb->prepare("UPDATE {$wpdb->prefix}wc_order_operational_data SET date_paid_gmt = UTC_TIMESTAMP() WHERE order_id = %d", $order_id));
	}

	/**
	 * Run $then once, at the moment the code under test asks for the booking's
	 * lock: after its first look at the booking, before its decision.
	 */
	private function when_the_lock_is_asked_for(int $booking_id, callable $then): void
	{
		$done = false;
		$name = BookingMutex::name($booking_id);
		$this->hook(
			'query',
			static function ($query) use (&$done, $name, $then) {
				if (! $done && false !== strpos( (string) $query, 'GET_LOCK') && false !== strpos( (string) $query, $name)) {
					$done = true;
					$then();
				}

				return $query;
			}
		);
	}

	private function record_queries(): void
	{
		$this->queries = array();
		$this->hook(
			'query',
			function ($query) {
				$this->queries[] = (string) $query;

				return $query;
			}
		);
	}

	/** The statements recorded after the first one containing $needle. */
	private function queries_after(string $needle): array
	{
		foreach ($this->queries as $i => $query) {
			if (false !== strpos($query, $needle)) {
				return array_slice($this->queries, $i + 1);
			}
		}

		return array();
	}

	private function system_cancel(int $booking_id)
	{
		return CancellationHandler::cancel_booking($booking_id, 0, 'remainder unpaid', true, true, 'remaining_deadline');
	}

	private function session_row_wait(): string
	{
		global $wpdb;

		return (string) $wpdb->get_var('SELECT @@SESSION.innodb_lock_wait_timeout');
	}

	// --- cancellation waits for a settlement it cannot see yet -------------

	public function test_cancel_waits_for_a_settlement_inside_an_open_transaction(): void
	{
		list($booking_id) = $this->booking_with_link();
		$this->wait_one_second();
		$wait_before = $this->session_row_wait();

		// A settlement inside a transaction somebody opened around the status
		// change: the booking's row locked first, the balance cleared, nothing
		// committed.
		$this->other->begin();
		$this->other->run($this->lock_row_sql($booking_id));
		$this->other->run($this->set_meta_sql($booking_id, '_mhmrentiva_remaining_amount', '0'));

		// It never commits: the wait runs out, the cancellation's transaction
		// is rolled back whole and the booking is reported busy.
		$this->record_queries();
		$result = $this->system_cancel($booking_id);

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_busy', $result->get_error_code());
		$after_lock = $this->queries_after('START TRANSACTION');
		$this->assertStringContainsString('FOR UPDATE', $after_lock[0] ?? '', 'the row lock is the transaction\'s first statement');
		$this->assertStringContainsString($GLOBALS['wpdb']->posts, $after_lock[0] ?? '');
		$this->assertContains('ROLLBACK', $after_lock, 'the server rolls back only the statement that timed out');
		$this->assertSame($wait_before, $this->session_row_wait(), 'the session\'s row wait is put back');
		$this->assertFalse(BookingMutex::isHeld($booking_id));
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));

		// It commits while the cancellation waits: the cancellation reads the
		// cleared balance and leaves the booking alone.
		$this->wait_past_the_commit();
		$this->other->commitAfter(1);
		$started = microtime(true);
		$result  = $this->system_cancel($booking_id);
		$waited  = microtime(true) - $started;
		$this->other->drain();

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_changed', $result->get_error_code());
		$this->assertGreaterThan(0.5, $waited, 'the cancellation waited for the open transaction');
		$this->assertSame('0', $this->committed($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'), 'a booking paid meanwhile is not cancelled');
		$this->assertSame($wait_before, $this->session_row_wait());
	}

	public function test_cancel_waits_for_a_mismatched_settlement_inside_an_open_transaction(): void
	{
		global $wpdb;

		$this->require_orders_tables();
		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_past_the_commit();

		// The settlement found the payment did not fit: it leaves the balance
		// alone and writes only the flag. The order is paid all the same.
		$this->other->begin();
		$this->other->run($this->lock_row_sql($booking_id));
		$this->other->run($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, '_mhmrentiva_payment_mismatch', %s)", $booking_id, maybe_serialize(array( 'order_id' => $link_id, 'reason' => 'amount' ))));
		$this->pay_order_elsewhere($link_id);
		$this->other->commitAfter(1);

		$started = microtime(true);
		$result  = $this->system_cancel($booking_id);
		$waited  = microtime(true) - $started;
		$this->other->drain();

		$this->assertGreaterThan(0.5, $waited, 'the cancellation waited though the balance was never written');
		$this->assertWPError($result, 'a booking with a payment that arrived meanwhile is not cancelled silently');
		$this->assertSame('mhmrentiva_booking_changed', $result->get_error_code());
		$this->assertSame('1000', $this->committed($booking_id, '_mhmrentiva_remaining_amount'));
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));
	}

	// --- settlement locks the booking's row first ---------------------------

	public function test_settlement_locks_the_booking_row_first_on_every_branch(): void
	{
		global $wpdb;

		$branches = array(
			'applied'     => static function (int $booking_id, \WC_Order $order): void {
			},
			'amount'      => static function (int $booking_id, \WC_Order $order): void {
				update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '1340');
			},
			'not_link'    => static function (int $booking_id, \WC_Order $order): void {
				update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', (int) $order->get_id() + 100000);
			},
			'paid_before' => static function (int $booking_id, \WC_Order $order): void {
				$order->set_date_paid(time() - DAY_IN_SECONDS);
				$order->save();
			},
		);

		foreach ($branches as $branch => $arrange) {
			list($booking_id, $link_id) = $this->booking_with_link();
			$arrange($booking_id, wc_get_order($link_id));

			$this->record_queries();
			wc_get_order($link_id)->update_status('processing');
			$queries = $this->queries_after("GET_LOCK('" . BookingMutex::name($booking_id) . "'");
			foreach ($this->hooks as $hook) {
				remove_filter($hook[0], $hook[1], $hook[2]);
			}
			$this->hooks = array();

			$this->assertNotSame(array(), $queries, $branch . ': the settlement took the booking\'s lock');
			$this->assertSame(
				$wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $booking_id),
				$queries[0],
				$branch . ': the booking\'s row is locked before anything is read'
			);

			wp_cache_delete($booking_id, 'post_meta');
			$flag = get_post_meta($booking_id, '_mhmrentiva_payment_mismatch', true);
			if ('applied' === $branch) {
				$this->assertSame('0', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
			} else {
				$this->assertSame($branch, is_array($flag) ? ( $flag['reason'] ?? '' ) : '', 'the branch this case is about ran');
			}
		}
	}

	// --- cancellation decides on the rows, under the lock --------------------

	public function test_cancel_reads_orders_past_the_request_cache(): void
	{
		$this->require_orders_tables();
		list($booking_id, $link_id) = $this->booking_with_link();

		// This request has the link loaded, unpaid.
		$this->assertNull(wc_get_order($link_id)->get_date_paid());

		// It is paid elsewhere after the cancellation's first look.
		$this->when_the_lock_is_asked_for($booking_id, fn() => $this->pay_order_elsewhere($link_id));

		$result = $this->system_cancel($booking_id);

		$this->assertWPError($result, 'the order was read from the database, not from this request\'s copy');
		$this->assertSame('mhmrentiva_booking_changed', $result->get_error_code());
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));
	}

	public function test_cancel_rechecks_inside_the_lock(): void
	{
		list($booking_id) = $this->booking_with_link();

		// The remainder is paid after the cancellation's first look.
		$this->when_the_lock_is_asked_for(
			$booking_id,
			fn() => $this->other->run($this->set_meta_sql($booking_id, '_mhmrentiva_remaining_amount', '0'))
		);

		$result = $this->system_cancel($booking_id);

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_changed', $result->get_error_code());
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));
	}

	public function test_locked_check_ignores_stale_object_cache(): void
	{
		list($booking_id) = $this->booking_with_link();

		// The cache holds the old status for the whole cancellation; the row
		// moves on after the first look.
		$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->when_the_lock_is_asked_for(
			$booking_id,
			function () use ($booking_id): void {
				$this->other->run($this->set_meta_sql($booking_id, '_mhmrentiva_status', 'completed'));
				$this->assertSame('confirmed', get_post_meta($booking_id, '_mhmrentiva_status', true), 'PREMISE: the cache is stale.');
			}
		);

		$result = $this->system_cancel($booking_id);

		$this->assertWPError($result);
		$this->assertSame('booking_completed', $result->get_error_code(), 'the decision follows the row');
		$this->assertSame('completed', $this->committed($booking_id, '_mhmrentiva_status'));
	}

	public function test_an_unchanged_booking_is_cancelled(): void
	{
		list($booking_id) = $this->booking_with_link();

		$result = $this->system_cancel($booking_id);

		$this->assertIsArray($result);
		$this->assertTrue($result['cancelled']);
		$this->assertSame('cancelled', $this->committed($booking_id, '_mhmrentiva_status'));
		$this->assertFalse(BookingMutex::isHeld($booking_id), 'released before the refund, the e-mails and the cancelled action');
	}

	public function test_the_cancelled_action_runs_with_the_lock_released(): void
	{
		list($booking_id) = $this->booking_with_link();
		$name             = BookingMutex::name($booking_id);
		$free             = null;
		$this->hook(
			'mhmrentiva_booking_cancelled',
			function () use (&$free, $name): void {
				$free = $this->other->lock($name);
				$this->other->unlock($name);
			}
		);

		$this->system_cancel($booking_id);

		$this->assertTrue($free, 'another request can take the booking\'s lock while the cancelled action runs');
	}

	public function test_listener_calling_locker_inside_cancel_is_refused(): void
	{
		$this->setExpectedIncorrectUsage('MHMRentiva\Admin\Booking\Helpers\Locker::may_open');
		list($booking_id) = $this->booking_with_link();

		$answer = 'not called';
		$this->hook(
			'mhmrentiva_booking_status_changed',
			static function ($id) use (&$answer, $booking_id): void {
				if ( (int) $id !== $booking_id) {
					return;
				}
				$answer = Locker::withBookingLock(
					$booking_id,
					static function () use ($booking_id): string {
						update_post_meta($booking_id, '_mhmrentiva_test_listener_wrote', '1');

						return 'ran';
					}
				);
			},
			5
		);

		$this->record_queries();
		$result = $this->system_cancel($booking_id);

		$this->assertNull($answer, 'the lock is refused while the cancellation\'s transaction is open');
		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_test_listener_wrote'), 'what the listener would have written under its lock is absent');
		$this->assertSame(1, count(array_filter($this->queries, static fn($q) => 'START TRANSACTION' === $q)), 'no second transaction committed the first');
		$this->assertIsArray($result);
		$this->assertSame('cancelled', $this->committed($booking_id, '_mhmrentiva_status'), 'the cancellation still commits');
	}

	public function test_busy_lock_returns_wp_error(): void
	{
		list($booking_id) = $this->booking_with_link();
		$this->wait_one_second();
		$this->assertTrue($this->other->lock(BookingMutex::name($booking_id)));

		$result = $this->system_cancel($booking_id);

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_busy', $result->get_error_code());
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));
	}

	// --- settlement meets a busy lock ---------------------------------------

	public function test_busy_settlement_marks_retry_and_schedules(): void
	{
		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_one_second();
		$this->assertTrue($this->other->lock(BookingMutex::name($booking_id)));

		$later_listener_ran = false;
		$this->hook(
			'woocommerce_order_status_changed',
			static function () use (&$later_listener_ran): void {
				$later_listener_ran = true;
			},
			20
		);

		wc_get_order($link_id)->update_status('processing');

		$this->assertTrue($later_listener_ran, 'the order-status chain went on');
		$this->assertSame( (string) $link_id, $this->committed($booking_id, '_mhmrentiva_remaining_retry'));
		$scheduled = wp_next_scheduled('mhmrentiva_remaining_settle_retry', array( $booking_id, $link_id ));
		$this->assertIsInt($scheduled);
		$this->assertEqualsWithDelta(time() + 60, $scheduled, 5);
		$this->assertSame('1000', $this->committed($booking_id, '_mhmrentiva_remaining_amount'), 'nothing was judged');
		$this->assertSame('', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_applied', true));
	}

	public function test_retry_settles_and_clears_meta(): void
	{
		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_one_second();
		$name = BookingMutex::name($booking_id);
		$this->assertTrue($this->other->lock($name));
		// Other code replaced $_SERVER on this request (it happens; two test
		// classes of this suite do it). The request's start must not turn into
		// "now": the payment below is taken, then waits a second for the lock,
		// and would read as taken before the request began.
		$this->forget_request_start();
		unset($_SERVER['REQUEST_TIME']);
		wc_get_order($link_id)->update_status('processing');
		$this->assertSame( (string) $link_id, $this->committed($booking_id, '_mhmrentiva_remaining_retry'));
		$this->other->unlock($name);

		// A minute later, in another request: the payment is no longer "of
		// this request", and must still be applied, not flagged.
		$this->start_request(time() + 120);
		do_action('mhmrentiva_remaining_settle_retry', $booking_id, $link_id);

		$fresh = wc_get_order($link_id);
		$state = wp_json_encode(array(
			'status'   => $fresh->get_status(),
			'retry'    => $fresh->get_meta('_mhmrentiva_remaining_retry', true),
			'mismatch' => $this->committed($booking_id, '_mhmrentiva_payment_mismatch'),
			'handler'  => has_action('mhmrentiva_remaining_settle_retry'),
		));
		$this->assertSame('0', $this->committed($booking_id, '_mhmrentiva_remaining_amount'), (string) $state);
		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_remaining_retry'), 'the booking\'s mark is cleared');
		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_payment_mismatch'), 'applied, not flagged as paid before');
		$this->assertNotSame('', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_applied', true));
	}

	public function test_a_retry_that_is_busy_again_marks_and_schedules_again(): void
	{
		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_one_second();
		$this->assertTrue($this->other->lock(BookingMutex::name($booking_id)));
		wc_get_order($link_id)->update_status('processing');
		wp_unschedule_hook('mhmrentiva_remaining_settle_retry');

		do_action('mhmrentiva_remaining_settle_retry', $booking_id, $link_id);

		$this->assertSame( (string) $link_id, $this->committed($booking_id, '_mhmrentiva_remaining_retry'));
		$this->assertIsInt(wp_next_scheduled('mhmrentiva_remaining_settle_retry', array( $booking_id, $link_id )));
		$this->assertSame('1000', $this->committed($booking_id, '_mhmrentiva_remaining_amount'));
	}

	public function test_retry_keeps_the_mark_when_the_booking_cannot_be_read(): void
	{
		global $wpdb;

		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_one_second();
		$name = BookingMutex::name($booking_id);
		$this->assertTrue($this->other->lock($name));
		wc_get_order($link_id)->update_status('processing');
		$this->other->unlock($name);
		wp_unschedule_hook('mhmrentiva_remaining_settle_retry');

		// Two rows that disagree are not an amount: the retry cannot judge.
		$this->other->run($wpdb->prepare("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (%d, '_mhmrentiva_remaining_amount', '777')", $booking_id));

		$this->start_request(time() + 120);
		do_action('mhmrentiva_remaining_settle_retry', $booking_id, $link_id);

		$this->assertSame( (string) $link_id, $this->committed($booking_id, '_mhmrentiva_remaining_retry'), 'the order will not change status again: the mark is the only handle left');
		$this->assertSame('', (string) wc_get_order($link_id)->get_meta('_mhmrentiva_remaining_applied', true));
	}

	// --- a cancellation whose transaction the server took away ----------------

	public function test_deadlock_victim_cancel_sends_nothing(): void
	{
		global $wpdb, $EZSQL_ERROR;

		list($booking_id, $link_id) = $this->booking_with_link();
		$deposit_id                 = $this->orders[ count($this->orders) - 2 ];
		$admin                      = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[]              = $admin;

		// A vehicle whose blocked dates the cancellation will release: a write
		// late in the transaction, whose result nobody reads.
		$vehicle_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_booking_blocked_dates', array( '2031-03-10', '2031-03-11' ));
		foreach (array(
			'_mhmrentiva_vehicle_id'     => $vehicle_id,
			'_mhmrentiva_pickup_date'    => '2031-03-10',
			'_mhmrentiva_dropoff_date'   => '2031-03-12',
			'_mhmrentiva_customer_email' => 'customer@example.org',
			'_mhmrentiva_customer_name'  => 'A Customer',
		) as $key => $value) {
			update_post_meta($booking_id, $key, $value);
		}
		$blocked_row = (int) $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_mhmrentiva_booking_blocked_dates'", $vehicle_id));
		$this->assertGreaterThan(0, $blocked_row);

		// The other transaction: heavy (so the server rolls back the
		// cancellation, not it), holding the vehicle's row; a second from now
		// it asks for the booking's row, which the cancellation holds by then
		// while waiting for the vehicle's -- a deadlock.
		$weight = array();
		for ($i = 0; $i < 1500; $i++) {
			$weight[] = '(2000000000, \'_mhmrentiva_test_weight\', \'' . $i . '\')';
		}
		$this->other->begin();
		$this->other->run("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode(',', $weight));
		$this->other->run($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d FOR UPDATE", $blocked_row));
		$this->other->thenAfter(1, $this->lock_row_sql($booking_id));

		// Long enough that the wait does not simply run out first.
		$this->hook('mhmrentiva_booking_lock_wait', static fn() => 8);
		$cancelled_action = 0;
		$this->hook(
			'mhmrentiva_booking_cancelled',
			static function () use (&$cancelled_action): void {
				++$cancelled_action;
			}
		);
		reset_phpmailer_instance();
		$errors_before = is_array($EZSQL_ERROR) ? count($EZSQL_ERROR) : 0;
		$suppress      = $wpdb->suppress_errors(true);

		$result = CancellationHandler::cancel_booking($booking_id, $admin, 'changed plans', true, false, 'admin_deposit');

		$wpdb->suppress_errors($suppress);
		$this->other->drain();
		$this->other->rollback();

		$deadlocks = array_filter(
			array_slice(is_array($EZSQL_ERROR) ? $EZSQL_ERROR : array(), $errors_before),
			static fn($error) => false !== stripos( (string) ( $error['error_str'] ?? '' ), 'Deadlock')
		);
		$this->assertNotSame(array(), $deadlocks, 'PREMISE: the server rolled the cancellation\'s transaction back as a deadlock victim.');

		$this->assertWPError($result, 'a cancellation whose transaction was rolled back did not cancel anything');
		$this->assertSame('mhmrentiva_booking_busy', $result->get_error_code());
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'));
		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_cancellation_data'));

		$this->assertSame(0, $cancelled_action, 'the cancelled action did not run');
		// What follows a commit: the admin copy and the refund notices. NOT
		// covered, and not true today: the customer's own "Booking Cancelled"
		// notice is sent by a listener of the status change, inside the
		// transaction and before the deadlock, so it has already gone out when
		// the transaction is lost (as on every other rollback of a
		// cancellation). It is left out of this count on purpose.
		$after_commit_mails = array_filter(
			tests_retrieve_phpmailer_instance()->mock_sent,
			static fn($mail) => false !== strpos( (string) ( $mail['subject'] ?? '' ), '[ADMIN]')
				|| false !== stripos( (string) ( $mail['subject'] ?? '' ), 'refund')
		);
		$this->assertSame(array(), array_values($after_commit_mails), 'no e-mail of a committed cancellation followed');

		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_refund_requested_at'), 'no refund was started');
		$this->assertSame('', $this->committed($booking_id, '_mhmrentiva_refund_status'));
		\MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders(array( $deposit_id, $link_id ));
		$this->assertSame(0.0, (float) wc_get_order($deposit_id)->get_total_refunded(), 'the deposit was not refunded');
		$this->assertSame('processing', wc_get_order($deposit_id)->get_status(), 'the orders are as they were');
		$this->assertSame('pending', wc_get_order($link_id)->get_status());
		$this->assertSame('confirmed', (string) get_post_meta($booking_id, '_mhmrentiva_status', true), 'this request\'s cache does not keep the rolled-back status');
		$this->assertFalse(BookingMutex::isHeld($booking_id));
	}

	public function test_a_lock_wait_that_runs_out_inside_the_cancellation_cancels_nothing(): void
	{
		global $wpdb;

		list($booking_id) = $this->booking_with_link();
		$admin            = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[]    = $admin;
		$vehicle_id       = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_vehicle',
			'post_status' => 'publish',
		));
		update_post_meta($vehicle_id, '_mhmrentiva_booking_blocked_dates', array( '2031-03-10', '2031-03-11' ));
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $vehicle_id);
		update_post_meta($booking_id, '_mhmrentiva_pickup_date', '2031-03-10');
		update_post_meta($booking_id, '_mhmrentiva_dropoff_date', '2031-03-12');
		$blocked_row = (int) $wpdb->get_var($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_mhmrentiva_booking_blocked_dates'", $vehicle_id));

		// Somebody holds the vehicle's row and does not let go: the
		// cancellation's write to it times out. Only that statement is rolled
		// back; the transaction is still open, one write short.
		$this->other->begin();
		$this->other->run($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d FOR UPDATE", $blocked_row));
		$this->wait_one_second();
		$cancelled_action = 0;
		$this->hook(
			'mhmrentiva_booking_cancelled',
			static function () use (&$cancelled_action): void {
				++$cancelled_action;
			}
		);
		$suppress = $wpdb->suppress_errors(true);

		$result = CancellationHandler::cancel_booking($booking_id, $admin, '', true, false, 'admin_deposit');

		$wpdb->suppress_errors($suppress);
		$this->other->rollback();

		$this->assertWPError($result);
		$this->assertSame('mhmrentiva_booking_busy', $result->get_error_code());
		$this->assertSame('confirmed', $this->committed($booking_id, '_mhmrentiva_status'), 'not committed one write short');
		$this->assertSame(0, $cancelled_action);
	}

	public function test_a_cancellation_committed_early_by_a_listener_still_gets_what_follows(): void
	{
		global $wpdb;

		list($booking_id) = $this->booking_with_link();

		// A listener that opens a transaction of its own (not through Locker,
		// which is refused): the server commits the cancellation right there.
		$this->hook(
			'mhmrentiva_booking_status_changed',
			static function () use ($wpdb): void {
				$wpdb->query('START TRANSACTION');
				$wpdb->query('COMMIT');
			},
			99
		);
		$cancelled_action = 0;
		$this->hook(
			'mhmrentiva_booking_cancelled',
			static function () use (&$cancelled_action): void {
				++$cancelled_action;
			}
		);

		$result = $this->system_cancel($booking_id);

		$this->assertSame('cancelled', $this->committed($booking_id, '_mhmrentiva_status'), 'PREMISE: the listener committed the status.');
		$this->assertIsArray($result, 'a booking that is cancelled is reported cancelled');
		$this->assertSame(1, $cancelled_action, 'and what follows a cancellation followed');
	}

	// --- a link on a cancelled booking ---------------------------------------

	public function test_stale_link_refused_on_cancelled_booking(): void
	{
		list($booking_id, $link_id) = $this->booking_with_link();
		// Cancelled, and re-priced since the link was built.
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '1340');

		wc_clear_notices();
		WooCommerceBridge::claim_before_pay(wc_get_order($link_id));

		$this->assertSame(1, wc_notice_count('error'));
		$notice = wp_strip_all_tags( (string) ( wc_get_notices('error')[0]['notice'] ?? '' ));
		$this->assertStringContainsString('was cancelled', $notice, 'the customer is told the booking is gone');
		$this->assertStringNotContainsString('new payment link', $notice, 'not sent to ask for a link that cannot help');
	}
}
