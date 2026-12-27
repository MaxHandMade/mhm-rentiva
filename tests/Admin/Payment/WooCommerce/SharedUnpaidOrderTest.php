<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Core\Utilities\DatabaseCleaner;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Tests\Support\SharedUnpaidOrderFixtures;
use WP_UnitTestCase;

/**
 * Taking a closed booking's line off an unpaid order that holds others.
 *
 * Measured on a site before the fix: a bank transfer order with two vehicles,
 * one cancelled by the customer; the order and the other vehicle were cancelled
 * with it.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder
 */
final class SharedUnpaidOrderTest extends WP_UnitTestCase
{
	use SharedUnpaidOrderFixtures;

	/** @var array<int, array{0: string, 1: callable, 2: int}> */
	private array $filters = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->nest_transactions();
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter($filter[0], $filter[1], $filter[2]);
		}
		$this->filters = array();
		$this->unnest_transactions();
		parent::tearDown();
	}

	private function hook(string $name, callable $callback, int $priority = 10): void
	{
		add_filter($name, $callback, $priority, 2);
		$this->filters[] = array( $name, $callback, $priority );
	}

	/** Closed the way a listener finds it: the status is written, the to-do mark is on it. */
	private function close(int $booking_id, \WC_Order $order, string $status = 'cancelled'): void
	{
		update_post_meta($booking_id, '_mhmrentiva_status', $status);
		SharedUnpaidOrder::mark($booking_id, $order->get_id());
	}

	private function marked(int $booking_id): bool
	{
		wp_cache_delete($booking_id, 'post_meta');

		return metadata_exists('post', $booking_id, SharedUnpaidOrder::PENDING_META);
	}

	/** @return string[] */
	private function notes(\WC_Order $order): array
	{
		return array_map(static fn($note): string => wp_strip_all_tags((string) $note->content), wc_get_order_notes(array( 'order_id' => $order->get_id() )));
	}

	public function test_detaching_leaves_the_other_booking_and_its_exact_amount(): void
	{
		$a     = $this->unpaid_booking('1700');
		$b     = $this->unpaid_booking('2500');
		$order = $this->unpaid_order(array( array( $a, '1700', '283.33' ), array( $b, '2500', '416.67' ) ));
		$this->assertSame(490000, $this->total_minor($order));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$this->assertCount(1, $after->get_items());
		$this->assertSame(291667, $this->total_minor($after));
		$this->assertSame('416.67', wc_format_decimal($after->get_total_tax(), 2));
		$this->assertSame(291667, $this->share_minor($after, $b));
		$this->assertSame('on-hold', $after->get_status());
		$this->assertSame($b, (int) $after->get_meta('_mhmrentiva_booking_id', true));

		foreach (BookingQueryHelper::wc_order_id_keys() as $key) {
			$this->assertFalse(metadata_exists('post', $a, $key), $key);
		}
		$this->assertSame($order->get_id(), (int) get_post_meta($a, '_mhmrentiva_detached_order_id', true));
		$this->assertSame(198333, (int) get_post_meta($a, '_mhmrentiva_detached_share', true));
		$this->assertFalse($this->marked($a));
		$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($b));
	}

	/** @return array<string, array{0: string, 1: int}> */
	public static function discount_fees(): array
	{
		return array(
			'one cent, first closes'   => array( '-0.01', 0 ),
			'one cent, second closes'  => array( '-0.01', 1 ),
			'one cent, third closes'   => array( '-0.01', 2 ),
			'a hundred, first closes'  => array( '-100', 0 ),
			'a hundred, second closes' => array( '-100', 1 ),
			'a hundred, third closes'  => array( '-100', 2 ),
		);
	}

	/** @dataProvider discount_fees */
	public function test_a_discount_fee_shrinks_by_the_share_of_the_closed_booking(string $fee, int $closing): void
	{
		$ids   = array( $this->unpaid_booking('1000'), $this->unpaid_booking('1000'), $this->unpaid_booking('1000') );
		$order = $this->unpaid_order(array_map(static fn(int $id): array => array( $id, '1000' ), $ids), array( 'fee' => $fee ));
		$was   = $this->total_minor($order);
		$share = $this->share_minor($order, $ids[ $closing ]);
		$this->close($ids[ $closing ], $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($ids[ $closing ], $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$left  = 0;
		foreach ($ids as $index => $id) {
			$left += $index === $closing ? 0 : $this->share_minor($after, $id);
		}
		$this->assertSame($was - $share, $this->total_minor($after));
		$this->assertSame($this->total_minor($after), $left, 'What the others owe adds up to the order.');
	}

	public function test_a_discount_written_on_the_order_total_alone_survives(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1000' ) ), array( 'total' => '1800' ));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assertSame(90000, $this->total_minor($this->stored_order($order->get_id())));
	}

	/** @return array<string, array{0: string[], 1: int, 2: string, 3: string}> */
	public static function mixed_discounts(): array
	{
		return array(
			'without tax' => array( array( '', '', '1600' ), 80000, '-50.00', '0.00' ),
			'with tax'    => array( array( '200', '-20', '1920' ), 96000, '-50.00', '-10.00' ),
		);
	}

	/**
	 * @dataProvider mixed_discounts
	 * @param string[] $given Line tax, fee tax, the total set by hand.
	 */
	public function test_a_fee_and_a_hand_written_discount_together(array $given, int $total, string $fee_net, string $fee_tax): void
	{
		$a    = $this->unpaid_booking('1000');
		$b    = $this->unpaid_booking('1000');
		$line = static fn(int $id): array => '' === $given[0] ? array( $id, '1000' ) : array( $id, '1000', $given[0] );
		$with = array(
			'fee'   => '-100',
			'total' => $given[2],
		);
		if ('' !== $given[1]) {
			$with['fee_tax'] = $given[1];
		}
		$order = $this->unpaid_order(array( $line($a), $line($b) ), $with);
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$fees  = array_values($after->get_fees());
		$this->assertCount(1, $fees);
		$this->assertSame($fee_net, wc_format_decimal($fees[0]->get_total(), 2));
		$this->assertSame($fee_tax, wc_format_decimal($fees[0]->get_total_tax(), 2));
		$this->assertSame($total, $this->total_minor($after));
		$this->assertSame($total, $this->share_minor($after, $b));
	}

	public function test_a_coupon_stays_true_for_the_other_booking(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('2000');
		$order = $this->unpaid_order(array( array( $a, '900' ), array( $b, '1800' ) ));
		$items = array_values($order->get_items());
		$items[0]->set_subtotal('1000');
		$items[0]->save();
		$items[1]->set_subtotal('2000');
		$items[1]->save();
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code('spring10');
		$coupon->set_discount('300');
		$order->add_item($coupon);
		$order->save();
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$this->assertSame(180000, $this->total_minor($after));
		$this->assertCount(1, $after->get_items('coupon'));
	}

	public function test_a_booking_opened_again_is_left_alone(): void
	{
		list($a, , $order) = $this->two();
		$this->close($a, $order);
		update_post_meta($a, '_mhmrentiva_status', 'pending');

		$this->assertSame(SharedUnpaidOrder::REOPENED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assert_untouched($order, $a, false);
	}

	/** @return array{0: int, 1: int, 2: \WC_Order} */
	private function two(array $with = array()): array
	{
		$a = $this->unpaid_booking('1000');
		$b = $this->unpaid_booking('1000');

		return array( $a, $b, $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1000' ) ), $with) );
	}

	private function assert_untouched(\WC_Order $order, int $booking_id, bool $marked): void
	{
		$after = $this->stored_order($order->get_id());
		$this->assertCount(count($order->get_items()), $after->get_items());
		$this->assertSame($this->total_minor($order), $this->total_minor($after));
		$this->assertSame($order->get_status(), $after->get_status());
		$this->assertSame($order->get_meta('_mhmrentiva_booking_id', true), $after->get_meta('_mhmrentiva_booking_id', true));
		$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($booking_id));
		$this->assertFalse(metadata_exists('post', $booking_id, '_mhmrentiva_detached_order_id'));
		$this->assertSame($marked, $this->marked($booking_id));
	}

	/** @return array<string, array{0: string, 1: int}> */
	public static function failing_writes(): array
	{
		return array(
			'before the first save'   => array( 'woocommerce_before_order_object_save', 1 ),
			'before the second save'  => array( 'woocommerce_before_order_object_save', 2 ),
			'before the third save'   => array( 'woocommerce_before_order_object_save', 3 ),
			'after the totals'        => array( 'woocommerce_order_after_calculate_totals', 1 ),
			'while the link is taken' => array( 'delete_post_metadata', 1 ),
		);
	}

	/** @dataProvider failing_writes */
	public function test_a_failure_at_any_write_rolls_everything_back(string $hook, int $nth): void
	{
		list($a, $b, $order) = $this->two(array( 'total' => '1800' ));
		$this->close($a, $order);
		$calls = 0;
		$this->hook(
			$hook,
			static function ($value) use (&$calls, $nth) {
				if (++$calls === $nth) {
					throw new \RuntimeException('a listener failed');
				}

				return $value;
			}
		);

		$first = SharedUnpaidOrder::settle_closed($a, $order->get_id());

		$this->assertGreaterThanOrEqual($nth, $calls, 'The failure was never reached.');
		$this->assertSame(SharedUnpaidOrder::FAILED, $first);
		$this->assert_untouched($order, $a, true);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()), 'The next attempt starts over.');
		$after = $this->stored_order($order->get_id());
		$this->assertSame(90000, $this->total_minor($after));
		$this->assertSame(90000, $this->share_minor($after, $b));
	}

	/** @return array<string, array{0: string}> */
	public static function lost_writes(): array
	{
		return array(
			'the order total' => array( '/^\s*(UPDATE|INSERT).*(total_amount|_order_total)/is' ),
			'the fee'         => array( '/^\s*UPDATE.*order_itemmeta.*meta_value.*-50/is' ),
		);
	}

	/**
	 * WC_Order::save() swallows what goes wrong inside it.
	 *
	 * @dataProvider lost_writes
	 */
	public function test_a_write_that_never_arrived_is_noticed(string $pattern): void
	{
		list($a, , $order) = $this->two(array(
			'fee'   => '-100',
			'total' => '1600',
		));
		$this->close($a, $order);
		$lost = 0;
		$this->hook(
			'query',
			static function ($query) use (&$lost, $pattern) {
				if (1 === preg_match($pattern, (string) $query)) {
					++$lost;
					return 'SELECT 1';
				}

				return $query;
			}
		);

		$answer = SharedUnpaidOrder::settle_closed($a, $order->get_id());

		$this->assertGreaterThan(0, $lost);
		$this->assertSame(SharedUnpaidOrder::FAILED, $answer);
		$this->assert_untouched($order, $a, true);
	}

	public function test_after_a_rollback_this_request_does_not_go_on_with_the_lost_order(): void
	{
		list($a, $b, $order) = $this->two(array( 'fee' => '-100' ));
		$this->close($a, $order);
		$this->hook(
			'delete_post_metadata',
			static function (): void {
				throw new \RuntimeException('a listener failed');
			}
		);

		$this->assertSame(SharedUnpaidOrder::FAILED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		// Read as the next line of the same request would, caches and all.
		$after = wc_get_order($order->get_id());
		$this->assertInstanceOf(\WC_Order::class, $after);
		$this->assertCount(2, $after->get_items());
		$this->assertSame(190000, $this->total_minor($after));
		$this->assertSame(95000, $this->share_minor($after, $b));
		$this->assertSame($b, (int) $after->get_meta('_mhmrentiva_booking_id', true));
		$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($a));
	}

	public function test_it_does_not_start_inside_somebody_elses_transaction(): void
	{
		list($a, , $order) = $this->two();
		$this->close($a, $order);
		$flag = Locker::enterForeignTransaction();
		try {
			$this->assertSame(SharedUnpaidOrder::FAILED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		} finally {
			Locker::leaveForeignTransaction($flag);
		}
		$this->assert_untouched($order, $a, true);
	}

	public function test_two_discount_fees_shrink_together(): void
	{
		list($a, $b, $order) = $this->two(array( 'fee' => '-100' ));
		$second = new \WC_Order_Item_Fee();
		$second->set_name('Loyalty');
		$second->set_total('-0.01');
		$order->add_item($second);
		$order->calculate_totals(false);
		$share = $this->share_minor($order, $a);
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$this->assertSame(189999 - $share, $this->total_minor($after));
		$this->assertSame($this->total_minor($after), $this->share_minor($after, $b));
	}

	public function test_the_new_keys_are_known_meta(): void
	{
		$known = DatabaseCleaner::valid_meta_keys();

		foreach (array( SharedUnpaidOrder::PENDING_META, SharedUnpaidOrder::DETACHED_ORDER_META, SharedUnpaidOrder::DETACHED_SHARE_META, '_mhmrentiva_lines_replaced_by' ) as $key) {
			$this->assertContains($key, $known);
		}
	}

	public function test_a_booking_in_the_bin_does_not_keep_the_order(): void
	{
		list($a, $b, $order) = $this->two();
		wp_trash_post($b);
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::ALONE, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	public function test_a_transaction_the_server_took_away_keeps_the_mark(): void
	{
		list($a, , $order) = $this->two();
		$this->close($a, $order);
		$taken = false;
		$this->hook(
			'woocommerce_order_after_calculate_totals',
			static function ($value) use (&$taken) {
				global $wpdb;
				if (! $taken) {
					$taken = true;
					$wpdb->query('ROLLBACK');
				}

				return $value;
			}
		);

		$this->assertSame(SharedUnpaidOrder::FAILED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assertTrue($taken);
		$this->assert_untouched($order, $a, true);
		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	public function test_a_failed_commit_keeps_the_mark(): void
	{
		list($a, , $order) = $this->two();
		$this->close($a, $order);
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
		$answer = SharedUnpaidOrder::settle_closed($a, $order->get_id());
		$wpdb->suppress_errors(false);

		$this->assertTrue($failed);
		$this->assertSame(SharedUnpaidOrder::FAILED, $answer);
		$this->assert_untouched($order, $a, true);
	}

	public function test_the_transaction_neither_reconnects_nor_commits_on_its_own(): void
	{
		global $wpdb;
		list($a, , $order) = $this->two();
		$this->close($a, $order);
		$retries = $wpdb->reconnect_retries;
		$seen    = array();
		$this->hook(
			'woocommerce_order_after_calculate_totals',
			static function ($value) use (&$seen) {
				global $wpdb;
				$seen[] = array( $wpdb->reconnect_retries, (string) $wpdb->get_var('SELECT @@SESSION.autocommit') );
				throw new \RuntimeException('a listener failed');
			}
		);

		SharedUnpaidOrder::settle_closed($a, $order->get_id());

		$this->assertSame(array( array( 0, '0' ) ), $seen);
		$this->assertSame($retries, $wpdb->reconnect_retries);
	}

	/** A mark left from an earlier order must not cost the booking its present one. */
	public function test_a_booking_that_moved_keeps_its_new_order(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1500');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ));
		$new   = $this->unpaid_order(array( array( $a, '1000' ) ));
		$this->close($a, $order);
		$this->assertSame( (string) $new->get_id(), (string) get_post_meta($a, '_mhmrentiva_woocommerce_order_id', true));

		$this->assertSame(SharedUnpaidOrder::NOT_OURS, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		wp_cache_delete($a, 'post_meta');
		$this->assertSame( (string) $new->get_id(), (string) get_post_meta($a, '_mhmrentiva_woocommerce_order_id', true));
		$this->assertSame(250000, $this->total_minor($this->stored_order($order->get_id())));
	}

	public function test_only_the_links_to_this_order_are_cut(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1500');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ));
		$other = BookingQueryHelper::wc_order_id_keys()[1];
		update_post_meta($a, $other, 987654);
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		wp_cache_delete($a, 'post_meta');
		$this->assertSame('987654', (string) get_post_meta($a, $other, true));
		$this->assertFalse(metadata_exists('post', $a, '_mhmrentiva_woocommerce_order_id'));
	}

	/** The other booking points at the order but has no line on it: whose money is it? */
	public function test_a_sibling_without_a_line_leaves_the_order_to_staff(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1500');
		$order = $this->unpaid_order(array( array( $a, '1000' ) ));
		update_post_meta($b, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::LEFT, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assertSame(100000, $this->total_minor($this->stored_order($order->get_id())));
	}

	/** The discount keeps no tax at a rate only the closed line was charged at. */
	public function test_a_discount_fee_keeps_the_tax_rates_of_what_is_left(): void
	{
		$a     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000', '200' ), array( 0, '1000' ) ), array( 'fee' => '-200' ));
		foreach ($order->get_items() as $item) {
			if ( (int) $item->get_meta('_mhmrentiva_booking_id', true) !== $a) {
				$item->set_taxes(array(
					'total'    => array( 2 => '100' ),
					'subtotal' => array( 2 => '100' ),
				));
				$item->save();
			}
		}
		foreach ($order->get_fees() as $fee) {
			$fee->set_taxes(array( 'total' => array( 1 => '-20', 2 => '-10' ) ));
			$fee->save();
		}
		$order = $this->stored_order($order->get_id());
		$order->update_taxes();
		$order->calculate_totals(false);
		$order->save();
		$this->assertSame(207000, $this->total_minor($order));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$fees  = array_values($after->get_fees());
		$this->assertSame(99000, $this->total_minor($after));
		$this->assertSame('-100.00', wc_format_decimal($fees[0]->get_total(), 2));
		$this->assertSame(array( 2 => '-10.00' ), array_map(static fn($tax): string => wc_format_decimal($tax, 2), array_filter(array_map('floatval', $fees[0]->get_taxes()['total']))));
	}

	/** WooCommerce opens transactions of its own; a START TRANSACTION would commit them. */
	public function test_it_does_not_start_inside_a_transaction_nobody_told_us_about(): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1500');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ));
		$this->close($a, $order);
		$this->somebody_elses = true;

		$this->assertSame(SharedUnpaidOrder::FAILED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assertSame(250000, $this->total_minor($this->stored_order($order->get_id())));

		$this->somebody_elses = false;
		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	/** Not known whether one is open: as if it were. */
	public function test_a_question_that_could_not_be_asked_counts_as_an_open_transaction(): void
	{
		$this->assertFalse(Locker::isTransactionOpen());
		foreach (array( 'SAVEPOINT mhmrentiva_probe', 'RELEASE SAVEPOINT mhmrentiva_probe' ) as $statement) {
			$deaf = static fn($query) => $statement === $query ? 'NOT A STATEMENT' : $query;
			add_filter('query', $deaf);
			$open = Locker::isTransactionOpen();
			remove_filter('query', $deaf);
			$this->assertTrue($open, $statement);
		}
	}

	/** @return array<string, array{0: string}> */
	public static function session_settings(): array
	{
		return array(
			'autocommit' => array( 'autocommit' ),
			'lock wait'  => array( 'innodb_lock_wait_timeout' ),
		);
	}

	/** @dataProvider session_settings */
	public function test_a_session_setting_that_cannot_be_read_is_not_changed(string $setting): void
	{
		$a     = $this->unpaid_booking('1000');
		$b     = $this->unpaid_booking('1500');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ));
		$this->close($a, $order);
		$set  = 0;
		$deaf = static function ($query) use ($setting, &$set) {
			$set += str_starts_with( (string) $query, 'SET SESSION') ? 1 : 0;

			return 'SELECT @@SESSION.' . $setting === $query ? 'SELECT 1 FROM rv_no_such_table' : $query;
		};
		add_filter('query', $deaf);
		$GLOBALS['wpdb']->suppress_errors(true);
		$answer = SharedUnpaidOrder::settle_closed($a, $order->get_id());
		$GLOBALS['wpdb']->suppress_errors(false);
		remove_filter('query', $deaf);

		$this->assertSame(SharedUnpaidOrder::FAILED, $answer);
		$this->assertSame(0, $set);
		$this->assertSame(250000, $this->total_minor($this->stored_order($order->get_id())));
	}

	public function test_the_order_pointer_moves_only_from_the_closed_one(): void
	{
		$ids   = array( $this->unpaid_booking('1000'), $this->unpaid_booking('1000'), $this->unpaid_booking('1000') );
		$order = $this->unpaid_order(array_map(static fn(int $id): array => array( $id, '1000' ), $ids));
		$this->close($ids[0], $order);
		SharedUnpaidOrder::settle_closed($ids[0], $order->get_id());
		$this->assertSame($ids[2], (int) $this->stored_order($order->get_id())->get_meta('_mhmrentiva_booking_id', true));

		$this->close($ids[2], $order);
		SharedUnpaidOrder::settle_closed($ids[2], $order->get_id());
		$this->assertSame($ids[1], (int) $this->stored_order($order->get_id())->get_meta('_mhmrentiva_booking_id', true));
	}

	public function test_a_lone_booking_is_alone(): void
	{
		$a     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000' ) ));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::ALONE, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assert_untouched($order, $a, true);
	}

	public function test_a_line_of_another_product_is_somebody_else(): void
	{
		$a     = $this->unpaid_booking('1000');
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( 0, '50' ) ));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));

		$after = $this->stored_order($order->get_id());
		$this->assertSame(5000, $this->total_minor($after));
		$this->assertSame('', (string) $after->get_meta('_mhmrentiva_booking_id', true));
	}

	public function test_the_last_live_booking_is_alone_beside_a_closed_one(): void
	{
		list($a, $b, $order) = $this->two();
		update_post_meta($b, '_mhmrentiva_status', 'cancelled');
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::ALONE, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	public function test_a_booking_that_moved_to_another_order_does_not_count(): void
	{
		list($a, $b, $order) = $this->two();
		$this->unpaid_order(array( array( $b, '1000' ) ));
		$this->close($a, $order);

		$this->assertTrue(SharedUnpaidOrder::has_moved($b, $order->get_id()));
		$this->assertSame(SharedUnpaidOrder::ALONE, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	public function test_a_separate_balance_order_is_not_a_move(): void
	{
		list($a, $b, $order) = $this->two();
		$balance = $this->unpaid_order(array( array( 0, '800' ) ));
		update_post_meta($b, '_mhmrentiva_remaining_order_id', $balance->get_id());
		$this->close($a, $order);

		$this->assertFalse(SharedUnpaidOrder::has_moved($b, $order->get_id()));
		$this->assertSame(SharedUnpaidOrder::DETACHED, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
	}

	public function test_a_paid_order_is_not_touched(): void
	{
		list($a, , $order) = $this->two();
		$order->set_date_paid(time());
		$order->save();
		$order = $this->stored_order($order->get_id());
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::NOT_OURS, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assert_untouched($order, $a, false);
	}

	public function test_a_refund_record_leaves_the_line(): void
	{
		list($a, , $order) = $this->two();
		$refund = wc_create_refund(array(
			'order_id' => $order->get_id(),
			'amount'   => '100',
		));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		$order = $this->stored_order($order->get_id());
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::LEFT, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assert_untouched($order, $a, false);
		$this->assertStringContainsString('the order carries a refund', implode(' ', $this->notes($order)));
	}

	public function test_lines_that_do_not_name_their_booking_are_left(): void
	{
		list($a, $b, $order) = $this->two(array( 'line_ids' => false ));
		$this->close($a, $order);

		$this->assertSame(SharedUnpaidOrder::LEFT, SharedUnpaidOrder::settle_closed($a, $order->get_id()));
		$this->assert_untouched($order, $a, false);

		$this->close($b, $order);
		$this->assertSame(SharedUnpaidOrder::ALONE, SharedUnpaidOrder::settle_closed($b, $order->get_id()), 'Nobody is left on it.');
	}

	public function test_the_order_note_names_the_amount_and_warns_about_a_started_payment(): void
	{
		list($a, , $order) = $this->two();
		$this->close($a, $order);
		SharedUnpaidOrder::settle_closed($a, $order->get_id());

		$notes = html_entity_decode(implode(' ', $this->notes($order)));
		$this->assertStringContainsString(html_entity_decode(wp_strip_all_tags(wc_price(1000, array( 'currency' => $order->get_currency() )))), $notes);
		$this->assertStringContainsString('may still be for the previous amount', $notes);
	}
}
