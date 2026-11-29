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
		$_SERVER['REQUEST_TIME'] = time();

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

	/** One second is the shortest a row lock can be told to wait. */
	private function wait_one_second(): void
	{
		$this->hook('mhmrentiva_booking_lock_wait', static fn() => 1);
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

		if (! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
			$this->markTestSkipped('Written for the orders tables this suite runs on.');
		}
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

		list($booking_id, $link_id) = $this->booking_with_link();
		$this->wait_one_second();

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
		wc_get_order($link_id)->update_status('processing');
		$this->assertSame( (string) $link_id, $this->committed($booking_id, '_mhmrentiva_remaining_retry'));
		$this->other->unlock($name);

		// A minute later, in another request: the payment is no longer "of
		// this request", and must still be applied, not flagged.
		$_SERVER['REQUEST_TIME'] = time() + 120;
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
