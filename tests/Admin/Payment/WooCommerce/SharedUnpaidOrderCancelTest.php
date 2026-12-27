<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\SharedUnpaidOrderFixtures;
use WP_UnitTestCase;

/**
 * One vehicle of an unpaid order is cancelled, through the doors people use:
 * the cancellation handler, a status change, a change of the order itself.
 *
 * Measured on 6.8.0: the order and every other vehicle on it were cancelled
 * with it.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class SharedUnpaidOrderCancelTest extends WP_UnitTestCase
{
	use SharedUnpaidOrderFixtures;

	/** @var array<int, array{0: string, 1: callable, 2: int}> */
	private array $filters = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		add_action('mhmrentiva_booking_status_changed', array( WooCommerceBridge::class, 'sync_completed_to_wc' ), 10, 3);
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		SharedUnpaidOrder::register();
		$this->nest_transactions();
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter($filter[0], $filter[1], $filter[2]);
		}
		$this->filters = array();
		SharedUnpaidOrder::run_deferred();
		$this->unnest_transactions();
		parent::tearDown();
	}

	private function hook(string $name, callable $callback, int $priority = 10): void
	{
		add_filter($name, $callback, $priority, 3);
		$this->filters[] = array( $name, $callback, $priority );
	}

	/** Break the order's next save, once. */
	private function break_one_save(): void
	{
		$broken = false;
		$this->hook(
			'woocommerce_before_order_object_save',
			static function ($order) use (&$broken) {
				if (! $broken) {
					$broken = true;
					throw new \Exception('a listener failed');
				}

				return $order;
			}
		);
	}

	/** @return array{0: int, 1: int, 2: \WC_Order} */
	private function two(array $with = array(), array $first = array()): array
	{
		$a = $this->unpaid_booking('1000', $first);
		$b = $this->unpaid_booking('1500');

		return array( $a, $b, $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ), $with) );
	}

	/** @return array<string, mixed>|\WP_Error */
	private function cancel(int $booking_id)
	{
		return CancellationHandler::cancel_booking($booking_id, 0, 'Plans changed', true, true);
	}

	private function marked(int $booking_id): bool
	{
		wp_cache_delete($booking_id, 'post_meta');

		return metadata_exists('post', $booking_id, SharedUnpaidOrder::PENDING_META);
	}

	private function assert_order(\WC_Order $order, string $status, int $items, ?int $total = null): void
	{
		$after = $this->stored_order($order->get_id());
		$this->assertSame($status, $after->get_status());
		$this->assertCount($items, $after->get_items());
		if (null !== $total) {
			$this->assertSame($total, $this->total_minor($after));
		}
	}

	public function test_cancelling_one_of_two_keeps_the_order_and_the_other(): void
	{
		list($a, $b, $order) = $this->two();

		$this->assertIsArray($this->cancel($a));

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assert_order($order, 'on-hold', 1, 150000);
		$this->assertFalse($this->marked($a));
	}

	private function as_cash(\WC_Order $order): \WC_Order
	{
		$order->set_payment_method('cod');
		$order->save();
		$this->hook('woocommerce_payment_complete_order_status', static fn(): string => 'completed');
		$order->update_status('processing');
		$order = $this->stored_order($order->get_id());
		$this->assertNull($order->get_date_paid());

		return $order;
	}

	/** Cash on delivery: WooCommerce puts it in processing with no paid date. */
	public function test_a_cash_order_in_processing_is_unpaid_too(): void
	{
		list($a, $b, $order) = $this->two();
		$order = $this->as_cash($order);
		$before = $this->status_of($b);

		$this->assertIsArray($this->cancel($a));

		$this->assertSame($before, $this->status_of($b));
		$this->assert_order($order, 'processing', 1, 150000);
	}

	/**
	 * Cash on delivery and a payment staff approved by hand write the booking
	 * paid while its order has no paid date. Measured on 6.8.0 with one vehicle:
	 * the cancelled booking is put up for refund review. Sharing the order must
	 * not lose that.
	 *
	 * @dataProvider doors
	 */
	public function test_money_the_closed_booking_says_it_holds_goes_to_review(string $door, string $order_status): void
	{
		list($a, $b, $order) = $this->two();
		if ('processing' === $order_status) {
			$order = $this->as_cash($order);
		}
		update_post_meta($a, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($b, '_mhmrentiva_payment_status', 'paid');

		if ('status' === $door) {
			$this->assertTrue(Status::update_status($a, 'cancelled', 1));
		} else {
			$this->assertIsArray($this->cancel($a));
		}

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($a));
		$this->assertSame('', RefundStatus::get($b));
		$this->assert_order($order, $order_status, 1, 150000);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function doors(): array
	{
		return array(
			'status change, approved by hand' => array( 'status', 'on-hold' ),
			'status change, cash'             => array( 'status', 'processing' ),
			'cancellation, approved by hand'  => array( 'handler', 'on-hold' ),
			'cancellation, cash'              => array( 'handler', 'processing' ),
		);
	}

	public function test_a_booking_that_was_never_paid_needs_no_review(): void
	{
		list($a) = $this->two();

		$this->assertTrue(Status::update_status($a, 'cancelled', 1));

		$this->assertSame('', RefundStatus::get($a));
	}

	/** The review could not be opened: nothing is taken off, the task tries again. */
	public function test_a_refund_lock_held_elsewhere_keeps_the_mark(): void
	{
		list($a, , $order) = $this->two();
		update_post_meta($a, '_mhmrentiva_payment_status', 'paid');
		global $wpdb;
		$row = array( 'option_name' => 'mhmrentiva_refund_lock_' . $a, 'option_value' => 'another-request:' . time(), 'autoload' => 'no' );
		$wpdb->insert($wpdb->options, $row);

		$this->assertTrue(Status::update_status($a, 'cancelled', 1));
		$this->assertTrue($this->marked($a));
		$this->assert_order($order, 'on-hold', 2, 250000);

		$wpdb->delete($wpdb->options, array( 'option_name' => $row['option_name'] ));
		SharedUnpaidOrder::finish_interrupted();
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($a));
		$this->assertFalse($this->marked($a));
		$this->assert_order($order, 'on-hold', 1, 150000);
	}

	/** @return array{0: int, 1: \WC_Order} A paid booking taken off its order as a no-show. */
	private function paid_no_show(): array
	{
		list($a, , $order) = $this->two();
		update_post_meta($a, '_mhmrentiva_status', 'confirmed');
		update_post_meta($a, '_mhmrentiva_payment_status', 'paid');
		$this->assertTrue(Status::update_status($a, 'no_show', 1));
		$this->assert_order($order, 'on-hold', 1, 150000);
		$this->assertSame('', RefundStatus::get($a));

		return array( $a, $order );
	}

	/** Taken off as a no-show, cancelled later: the money is asked about then. */
	public function test_a_no_show_cancelled_later_goes_to_review(): void
	{
		list($a, $order) = $this->paid_no_show();

		$this->assertTrue(Status::update_status($a, 'cancelled', 1));

		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($a));
		$this->assertFalse($this->marked($a));
		$this->assert_order($order, 'on-hold', 1, 150000);
	}

	/** Even when the others have paid the order meanwhile. */
	public function test_a_review_that_could_not_be_opened_after_a_no_show_is_tried_again(): void
	{
		list($a, $order) = $this->paid_no_show();
		global $wpdb;
		$row = array( 'option_name' => 'mhmrentiva_refund_lock_' . $a, 'option_value' => 'another-request:' . time(), 'autoload' => 'no' );
		$wpdb->insert($wpdb->options, $row);

		$this->assertTrue(Status::update_status($a, 'cancelled', 1));
		$this->assertSame('', RefundStatus::get($a));
		$this->assertTrue($this->marked($a));

		$this->stored_order($order->get_id())->payment_complete();
		SharedUnpaidOrder::finish_interrupted();
		$this->assertTrue($this->marked($a), 'The lock is still held.');

		$wpdb->delete($wpdb->options, array( 'option_name' => $row['option_name'] ));
		SharedUnpaidOrder::finish_interrupted();
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($a));
		$this->assertFalse($this->marked($a));
	}

	/** The closing was rolled back with its mark: there is no line to tell staff about. */
	public function test_staff_is_not_told_about_a_booking_that_is_still_on(): void
	{
		list($a, , $order) = $this->two();
		$this->somebody_elses = true;
		update_post_meta($a, '_mhmrentiva_status', 'cancelled');
		$this->assertTrue(SharedUnpaidOrder::on_booking_closed($a, $order->get_id()));
		update_post_meta($a, '_mhmrentiva_status', 'confirmed');
		delete_post_meta($a, SharedUnpaidOrder::PENDING_META);
		$this->somebody_elses = false;
		$this->hook('query', static fn($query) => str_starts_with( (string) $query, 'SELECT GET_LOCK') ? 'SELECT 0' : $query);

		SharedUnpaidOrder::run_deferred();

		$notes = array_filter(wc_get_order_notes(array( 'order_id' => $order->get_id() )), static fn($note): bool => str_contains($note->content, 'could not be taken off'));
		$this->assertCount(0, $notes);
	}

	/** No mark and no detaching: nothing would ever come back to it, so staff hears now. */
	public function test_staff_is_told_when_not_even_the_mark_was_written(): void
	{
		list($a, , $order) = $this->two();
		$this->hook('update_post_metadata', static fn($check, $id, $key) => SharedUnpaidOrder::PENDING_META === $key ? false : $check);
		$this->break_one_save();

		$this->assertTrue(Status::update_status($a, 'cancelled', 1));

		$this->assertFalse($this->marked($a));
		$this->assert_order($order, 'on-hold', 2, 250000);
		$notes = array_filter(wc_get_order_notes(array( 'order_id' => $order->get_id() )), static fn($note): bool => str_contains($note->content, 'could not be taken off'));
		$this->assertCount(1, $notes);
	}

	public function test_cancelling_both_in_turn_cancels_the_order(): void
	{
		list($a, $b, $order) = $this->two();
		$this->cancel($a);
		$this->cancel($b);

		$this->assertSame(Status::CANCELLED, $this->status_of($b));
		$this->assert_order($order, 'cancelled', 1);
		$this->assertFalse($this->marked($b));
	}

	public function test_two_queued_cancellations_do_not_leave_an_open_empty_order(): void
	{
		list($a, $b, $order) = $this->two();
		$flag = Locker::enterForeignTransaction();
		try {
			Status::update_status($a, Status::CANCELLED);
			Status::update_status($b, Status::CANCELLED);
			$this->assert_order($order, 'on-hold', 2);
			SharedUnpaidOrder::run_deferred();
			$this->assert_order($order, 'on-hold', 2);
		} finally {
			Locker::leaveForeignTransaction($flag);
		}
		SharedUnpaidOrder::run_deferred();

		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
	}

	public function test_a_failed_order_cancellation_is_tried_again(): void
	{
		list($a, $b, $order) = $this->two();
		// Closed before the fix: its line is still there.
		update_post_meta($a, '_mhmrentiva_status', Status::CANCELLED);
		$broken = 0;
		$works  = false;
		$this->hook(
			'woocommerce_before_order_object_save',
			static function ($saved) use (&$broken, &$works) {
				if (! $works && $saved instanceof \WC_Order && 'cancelled' === $saved->get_status()) {
					++$broken;
					throw new \Exception('a listener failed');
				}

				return $saved;
			}
		);
		$this->cancel($b);
		$this->assertGreaterThan(0, $broken);
		$this->assertSame('on-hold', $this->stored_order($order->get_id())->get_status());
		$this->assertTrue($this->marked($b));
		$works = true;

		do_action(AutoCancel::EVENT);

		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
		$this->assertFalse($this->marked($b));
	}

	public function test_a_failed_commit_runs_nothing(): void
	{
		list($a, , $order) = $this->two();
		$failed = false;
		$this->hook(
			'query',
			static function ($query) use (&$failed) {
				if (! $failed && 'COMMIT' === $query) {
					$failed = true;
					return 'RELEASE SAVEPOINT rv_no_such_savepoint';
				}

				return $query;
			}
		);
		global $wpdb;
		$wpdb->suppress_errors(true);
		$answer = $this->cancel($a);
		$wpdb->suppress_errors(false);

		$this->assertTrue($failed);
		$this->assertWPError($answer);
		$this->assertSame(Status::PENDING, $this->status_of($a));
		SharedUnpaidOrder::run_deferred();
		$this->assert_order($order, 'on-hold', 2, 250000);
		$this->assertFalse($this->marked($a));
	}

	/** Neither leaves the order to nobody: a no-show is the staff's to decide, in either order of events. */
	public function test_a_no_show_leaves_the_debt_of_the_others(): void
	{
		list($a, $b, $order) = $this->two();
		// Confirmed by hand: an order on hold had put it back to pending.
		update_post_meta($a, '_mhmrentiva_status', 'confirmed');

		$this->assertTrue(Status::update_status($a, Status::NO_SHOW));
		$this->assert_order($order, 'on-hold', 1, 150000);

		$this->cancel($b);
		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
		$this->assertSame(Status::NO_SHOW, $this->status_of($a));
	}

	public function test_the_last_booking_not_showing_up_leaves_the_order_to_staff(): void
	{
		list($a, $b, $order) = $this->two();
		update_post_meta($b, '_mhmrentiva_status', 'confirmed');
		$this->cancel($a);

		Status::update_status($b, Status::NO_SHOW);

		$this->assert_order($order, 'on-hold', 1);
		$this->assertFalse($this->marked($b));
	}

	/** @return array<string, array{0: bool}> */
	public static function either_first(): array
	{
		return array(
			'the no-show first'     => array( true ),
			'the cancellation first' => array( false ),
		);
	}

	/** @dataProvider either_first */
	public function test_a_no_show_still_on_the_order_keeps_it_open(bool $no_show_first): void
	{
		list($a, $b, $order) = $this->two();
		// Confirmed by hand: an order on hold had put it back to pending.
		update_post_meta($a, '_mhmrentiva_status', 'confirmed');
		$close = array(
			fn() => Status::update_status($a, Status::NO_SHOW),
			fn() => Status::update_status($b, Status::CANCELLED),
		);
		// The first of the two cannot be taken off, so both lines are there at the end.
		$this->break_one_save();
		foreach ($no_show_first ? $close : array_reverse($close) as $step) {
			$step();
		}
		do_action(AutoCancel::EVENT);

		$this->assertSame('on-hold', $this->stored_order($order->get_id())->get_status());
		$this->assertSame(Status::NO_SHOW, $this->status_of($a));
		$this->assertFalse($this->marked($a));
		$this->assertFalse($this->marked($b));
	}

	public function test_a_lone_no_show_does_not_touch_the_order(): void
	{
		$a     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000' ) ));
		update_post_meta($a, '_mhmrentiva_status', 'confirmed');

		Status::update_status($a, Status::NO_SHOW);

		$this->assert_order($order, 'on-hold', 1, 100000);
		$this->assertFalse($this->marked($a));
	}

	public function test_a_deposit_line_and_a_product_line(): void
	{
		$a     = $this->unpaid_booking('1000', array( '_mhmrentiva_payment_type' => 'deposit' ));
		$order = $this->unpaid_order(array( array( $a, '200' ), array( 0, '50' ) ));

		$this->cancel($a);

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assert_order($order, 'on-hold', 1, 5000);
	}

	/** @return array<string, array{0: bool}> */
	public static function lines_that_stay(): array
	{
		return array(
			'a refund record'        => array( true ),
			'lines without a number' => array( false ),
		);
	}

	/** @dataProvider lines_that_stay */
	public function test_a_line_that_cannot_come_off_still_keeps_the_other_booking(bool $refund): void
	{
		list($a, $b, $order) = $this->two($refund ? array() : array( 'line_ids' => false ));
		if ($refund) {
			wc_create_refund(array(
				'order_id' => $order->get_id(),
				'amount'   => '100',
			));
		}

		$this->cancel($a);

		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assert_order($order, 'on-hold', 2);
		$this->assertFalse($this->marked($a));
	}

	public function test_a_failed_shared_order_paid_later_revives_only_its_own(): void
	{
		list($a, $b, $order) = $this->two(array( 'status' => 'failed' ));
		$this->cancel($a);

		$this->stored_order($order->get_id())->payment_complete();

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::CONFIRMED, $this->status_of($b));
		$this->assertSame(150000, $this->total_minor($this->stored_order($order->get_id())));
	}

	public function test_a_rolled_back_cancellation_leaves_the_order_whole(): void
	{
		list($a, $b, $order) = $this->two();
		$this->hook(
			'mhmrentiva_booking_status_changed',
			static function (): void {
				throw new \RuntimeException('a listener failed');
			},
			99
		);

		$this->assertWPError($this->cancel($a));
		SharedUnpaidOrder::run_deferred();

		$this->assertSame(Status::PENDING, $this->status_of($a));
		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assert_order($order, 'on-hold', 2, 250000);
		$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($a));
		$this->assertFalse($this->marked($a));
	}

	public function test_a_failing_detach_does_not_fail_the_cancellation(): void
	{
		list($a, $b, $order) = $this->two();
		$this->break_one_save();

		$this->assertIsArray($this->cancel($a));

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertTrue($this->marked($a));
		$this->assert_order($order, 'on-hold', 2, 250000);

		update_option('mhmrentiva_settings', array( 'mhmrentiva_booking_auto_cancel_enabled' => '0' ));
		do_action(AutoCancel::EVENT);

		$this->assertFalse($this->marked($a));
		$this->assert_order($order, 'on-hold', 1, 150000);
		$this->assertSame(Status::PENDING, $this->status_of($b));
	}

	public function test_after_five_failures_the_staff_is_told_once(): void
	{
		list($a, , $order) = $this->two();
		$this->hook(
			'woocommerce_before_order_object_save',
			static function (): void {
				throw new \Exception('a listener always fails');
			}
		);
		$this->cancel($a);
		for ($i = 0; $i < 7; $i++) {
			do_action(AutoCancel::EVENT);
		}

		$told = array_filter(
			wc_get_order_notes(array( 'order_id' => $order->get_id() )),
			static fn($note): bool => str_contains((string) $note->content, 'could not be taken off this order')
		);
		$this->assertCount(1, $told);
		$mark = json_decode((string) get_post_meta($a, SharedUnpaidOrder::PENDING_META, true), true);
		$this->assertSame(5, $mark['tries'], 'From then on once an hour.');
	}

	public function test_reopening_before_the_retry_keeps_the_line(): void
	{
		list($a, , $order) = $this->two();
		$this->break_one_save();
		$this->cancel($a);
		$this->assertTrue($this->marked($a));

		$this->assertTrue(Status::update_status($a, Status::PENDING));
		$this->assertFalse($this->marked($a));
		do_action(AutoCancel::EVENT);

		$this->assert_order($order, 'on-hold', 2, 250000);
	}

	public function test_the_status_list_path_detaches_at_once(): void
	{
		list($a, $b, $order) = $this->two();

		$this->assertTrue(Status::update_status($a, Status::CANCELLED));

		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assert_order($order, 'on-hold', 1, 150000);
	}

	public function test_a_lone_booking_cancels_its_order_as_before(): void
	{
		$a     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000' ) ));

		$this->cancel($a);

		$this->assert_order($order, 'cancelled', 1, 100000);
		$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($a));
		$this->assertFalse($this->marked($a));
	}

	public function test_a_paid_shared_order_behaves_as_before(): void
	{
		list($a, $b, $order) = $this->two();
		$order->payment_complete();
		$paid = $this->stored_order($order->get_id())->get_status();

		$this->cancel($a);

		$this->assertSame(Status::CONFIRMED, $this->status_of($b));
		$this->assert_order($order, $paid, 2, 250000);
		$this->assertFalse($this->marked($a));
	}

	public function test_staff_cancelling_the_order_still_cancels_every_booking(): void
	{
		list($a, $b, $order) = $this->two();

		$order->update_status('cancelled');

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::CANCELLED, $this->status_of($b));
		$this->assert_order($order, 'cancelled', 2, 250000);
	}

	public function test_staff_cancelling_the_order_leaves_a_no_show_a_no_show(): void
	{
		list($a, $b, $order) = $this->two(array( 'line_ids' => true ));
		update_post_meta($a, '_mhmrentiva_status', Status::NO_SHOW);

		$order->update_status('cancelled');

		$this->assertSame(Status::NO_SHOW, $this->status_of($a));
		$this->assertSame(Status::CANCELLED, $this->status_of($b));
	}

	public function test_a_sibling_that_moved_survives_the_old_order(): void
	{
		list($a, $b, $order) = $this->two();
		$new = $this->unpaid_order(array( array( $b, '1500' ) ));

		$this->cancel($a);

		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assert_order($new, 'on-hold', 1, 150000);
	}

	public function test_a_sibling_reopened_before_the_order_is_cancelled(): void
	{
		list($a, $b, $order) = $this->two();
		update_post_meta($b, '_mhmrentiva_status', Status::CANCELLED);
		$this->hook(
			'woocommerce_before_order_object_save',
			static function ($saved) use ($b) {
				if ($saved instanceof \WC_Order && 'cancelled' === $saved->get_status()) {
					update_post_meta($b, '_mhmrentiva_status', Status::PENDING);
				}

				return $saved;
			}
		);

		$this->cancel($a);

		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
		$this->assertSame(Status::PENDING, $this->status_of($b));
	}

	public function test_the_separate_balance_order_of_the_other_booking_is_untouched(): void
	{
		list($a, $b, $order) = $this->two();
		$balance = $this->unpaid_order(array( array( 0, '800' ) ));
		update_post_meta($b, '_mhmrentiva_remaining_policy', 'online');
		update_post_meta($b, '_mhmrentiva_remaining_amount', '800');
		update_post_meta($b, '_mhmrentiva_remaining_order_id', $balance->get_id());

		$this->cancel($a);

		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assertSame('800', get_post_meta($b, '_mhmrentiva_remaining_amount', true));
		$this->assertSame($balance->get_id(), (int) get_post_meta($b, '_mhmrentiva_remaining_order_id', true));
		$this->assert_order($order, 'on-hold', 1, 150000);
		$this->assert_order($balance, 'on-hold', 1, 80000);
	}

	public function test_a_second_run_finds_nothing_left_to_do(): void
	{
		list($a, , $order) = $this->two();
		$this->cancel($a);
		$notes = count(wc_get_order_notes(array( 'order_id' => $order->get_id() )));

		$this->assertSame(SharedUnpaidOrder::NOT_OURS, SharedUnpaidOrder::finish($a, $order->get_id()));

		$this->assertCount($notes, wc_get_order_notes(array( 'order_id' => $order->get_id() )));
		$this->assert_order($order, 'on-hold', 1, 150000);
	}
}
