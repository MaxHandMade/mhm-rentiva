<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\PostTypes\Maintenance;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\WooCommerce\SharedUnpaidOrder;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\SharedUnpaidOrderFixtures;
use WP_UnitTestCase;

/**
 * The sweep and an unpaid order with several bookings: it falls as a whole
 * when every booking's time is up, and only the late one leaves it otherwise.
 *
 * @covers \MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel
 */
final class AutoCancelSharedOrderTest extends WP_UnitTestCase
{
	use SharedUnpaidOrderFixtures;

	/** @var array<int, array{0: string, 1: callable}> */
	private array $filters = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		update_option('mhmrentiva_settings', array( 'mhmrentiva_booking_auto_cancel_enabled' => '1' ));
		add_action('mhmrentiva_booking_status_changed', array( WooCommerceBridge::class, 'sync_completed_to_wc' ), 10, 3);
		add_action('woocommerce_order_status_changed', array( WooCommerceBridge::class, 'handle_order_status_change' ), 10, 4);
		$this->nest_transactions();
	}

	public function tearDown(): void
	{
		foreach ($this->filters as $filter) {
			remove_filter($filter[0], $filter[1]);
		}
		$this->filters = array();
		$this->unnest_transactions();
		parent::tearDown();
	}

	private function booking(string $total, bool $expired, array $meta = array()): int
	{
		return $this->unpaid_booking($total, $meta + array(
			'_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + ( $expired ? -600 : 7200 )),
		));
	}

	/** @return array{0: int, 1: int, 2: \WC_Order} */
	private function expired_pair(bool $with_product = false, string $status = 'pending'): array
	{
		$a     = $this->booking('1000', true);
		$b     = $this->booking('1500', true);
		$lines = array( array( $a, '1000' ), array( $b, '1500' ) );
		if ($with_product) {
			$lines[] = array( 0, '50' );
		}

		return array( $a, $b, $this->unpaid_order($lines, array( 'status' => $status )) );
	}

	/** @return array<string, array{0: bool, 1: int}> */
	public static function whole_orders(): array
	{
		return array(
			'two bookings'               => array( false, 2 ),
			'two bookings and a product' => array( true, 3 ),
		);
	}

	/** @dataProvider whole_orders */
	public function test_two_expired_bookings_cancel_the_order_whole(bool $with_product, int $items): void
	{
		list($a, $b, $order) = $this->expired_pair($with_product);
		$heard               = array();
		$listen              = static function ($id) use (&$heard): void {
			$heard[] = (int) $id;
		};
		add_action('mhmrentiva_booking_auto_cancelled', $listen);

		AutoCancel::run();
		remove_action('mhmrentiva_booking_auto_cancelled', $listen);
		sort($heard);

		$after = $this->stored_order($order->get_id());
		$this->assertSame('cancelled', $after->get_status());
		$this->assertCount($items, $after->get_items());
		foreach (array( $a, $b ) as $id) {
			$this->assertSame(Status::CANCELLED, $this->status_of($id));
			$this->assertSame($order->get_id(), BookingQueryHelper::resolve_wc_order_id($id));
			$this->assertFalse(metadata_exists('post', $id, SharedUnpaidOrder::PENDING_META));
			// Both ran out unpaid, so both read the same, whichever the sweep met first.
			$this->assertSame('cancelled', get_post_meta($id, '_mhmrentiva_payment_status', true));
			$this->assertNotSame('', (string) get_post_meta($id, '_mhmrentiva_auto_cancelled', true));
			$this->assertNotSame('', (string) get_post_meta($id, '_mhmrentiva_auto_cancelled_reason', true));
			$paid = array_filter(
				(array) get_post_meta($id, '_mhmrentiva_booking_history', true),
				static fn ($entry): bool => is_array($entry) && 'payment_update' === ( $entry['type'] ?? '' )
			);
			$this->assertSame(array( 'cancelled' ), array_values(array_column($paid, 'payment_to')), 'Each history tells what became of its payment.');
		}
		$this->assertSame(array( $a, $b ), $heard);
	}

	/** The second one is on the list the sweep read before it closed the order. */
	public function test_the_booking_that_fell_with_the_order_is_no_refusal(): void
	{
		list($a, $b) = $this->expired_pair();
		$errors      = array();
		$listen      = static function ($check, $id, $key, $value) use (&$errors) {
			if (is_string($value) && str_contains($value, 'Auto-cancel refused')) {
				$errors[] = $value;
			}

			return $check;
		};
		$titles      = static function (array $data) use (&$errors): array {
			if (str_contains($data['post_title'] . $data['post_content'], 'Auto-cancel refused')) {
				$errors[] = $data['post_title'];
			}

			return $data;
		};
		add_filter('add_post_metadata', $listen, 10, 4);
		add_filter('wp_insert_post_data', $titles);
		AutoCancel::run();
		remove_filter('add_post_metadata', $listen, 10);
		remove_filter('wp_insert_post_data', $titles);

		$this->assertSame(array( Status::CANCELLED, Status::CANCELLED ), array( $this->status_of($a), $this->status_of($b) ));
		$this->assertSame(array(), $errors);
	}

	/** Money that arrived for the other one while this one was being closed is not written over. */
	public function test_a_payment_settled_meanwhile_keeps_its_word(): void
	{
		list($a, $b) = $this->expired_pair();
		$settle      = static function ($id) use ($a, $b): void {
			if ( (int) $id === $a) {
				update_post_meta($b, '_mhmrentiva_payment_status', 'refunded');
			}
		};
		add_action('mhmrentiva_booking_auto_cancelled', $settle);
		AutoCancel::run();
		remove_action('mhmrentiva_booking_auto_cancelled', $settle);

		$this->assertSame('refunded', get_post_meta($b, '_mhmrentiva_payment_status', true));
		$this->assertSame('', (string) get_post_meta($b, '_mhmrentiva_auto_cancelled', true));
	}

	public function test_a_late_payment_after_that_revives_both(): void
	{
		list($a, $b, $order) = $this->expired_pair();
		AutoCancel::run();

		$late = $this->stored_order($order->get_id());
		$late->update_status('processing');

		$this->assertSame(Status::CONFIRMED, $this->status_of($a));
		$this->assertSame(Status::CONFIRMED, $this->status_of($b));
	}

	public function test_one_expired_booking_leaves_the_confirmed_one(): void
	{
		$a     = $this->booking('1000', true);
		$b     = $this->booking('1500', false);
		$order = $this->unpaid_order(array( array( $a, '1000' ), array( $b, '1500' ) ));
		// A bank transfer gets a longer deadline when it goes on hold.
		update_post_meta($a, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', time() - 600));
		update_post_meta($b, '_mhmrentiva_status', Status::CONFIRMED);

		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::CONFIRMED, $this->status_of($b));
		$after = $this->stored_order($order->get_id());
		$this->assertSame('on-hold', $after->get_status());
		$this->assertCount(1, $after->get_items());
		$this->assertSame(150000, $this->total_minor($after));
	}

	/** @return array<string, array{0: string}> */
	public static function skipped_siblings(): array
	{
		return array(
			'a refund a person is looking at'  => array( 'review' ),
			'a payment on another order'       => array( 'paid_elsewhere' ),
			'entered by hand, paid at the desk' => array( 'by_hand' ),
		);
	}

	/** @dataProvider skipped_siblings */
	public function test_a_sibling_the_sweep_skips_is_not_cancelled_with_the_order(string $why): void
	{
		list($a, $b, $order) = $this->expired_pair();
		if ('review' === $why) {
			update_post_meta($b, RefundStatus::META_KEY, RefundStatus::NEEDS_REVIEW);
		} elseif ('by_hand' === $why) {
			update_post_meta($b, '_mhmrentiva_created_via', 'admin_manual');
			update_post_meta($b, '_mhmrentiva_payment_method', 'offline');
		} else {
			$paid = $this->unpaid_order(array( array( 0, '800' ) ));
			$paid->set_date_paid(time());
			$paid->save();
			update_post_meta($b, '_mhmrentiva_remaining_order_id', $paid->get_id());
		}

		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::PENDING, $this->status_of($b));
		$after = $this->stored_order($order->get_id());
		$this->assertSame('pending', $after->get_status());
		$this->assertCount(1, $after->get_items());
	}

	public function test_a_no_show_on_the_order_leaves_it_to_the_staff(): void
	{
		list($a, $b, $order) = $this->expired_pair();
		update_post_meta($b, '_mhmrentiva_status', Status::NO_SHOW);

		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame(Status::NO_SHOW, $this->status_of($b));
		$this->assertSame('pending', $this->stored_order($order->get_id())->get_status());
	}

	public function test_a_lone_expired_booking_cancels_its_order_as_before(): void
	{
		$a     = $this->booking('1000', true);
		$order = $this->unpaid_order(array( array( $a, '1000' ) ), array( 'status' => 'pending' ));

		AutoCancel::run();

		$this->assertSame(Status::CANCELLED, $this->status_of($a));
		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
	}

	public function test_the_backfill_never_cancels_an_order_with_a_live_booking(): void
	{
		list($a, $b, $order) = $this->expired_pair();
		update_post_meta($a, '_mhmrentiva_status', Status::CANCELLED);

		$answer = AutoCancel::sync_orphan_wc_orders();

		$this->assertSame(0, $answer['cancelled']);
		$this->assertSame(Status::PENDING, $this->status_of($b));
		$this->assertSame('pending', $this->stored_order($order->get_id())->get_status());

		update_post_meta($b, '_mhmrentiva_status', Status::CANCELLED);
		$answer = AutoCancel::sync_orphan_wc_orders();
		$this->assertSame(1, $answer['cancelled']);
		$this->assertSame('cancelled', $this->stored_order($order->get_id())->get_status());
	}

	public function test_the_backfill_leaves_an_order_with_a_no_show(): void
	{
		list($a, $b, $order) = $this->expired_pair();
		update_post_meta($a, '_mhmrentiva_status', Status::CANCELLED);
		update_post_meta($b, '_mhmrentiva_status', Status::NO_SHOW);

		$this->assertSame(0, AutoCancel::sync_orphan_wc_orders()['cancelled']);
		$this->assertSame('pending', $this->stored_order($order->get_id())->get_status());
	}

	public function test_the_backfill_does_not_cancel_a_booking_opened_again_meanwhile(): void
	{
		list($a, $b, $order) = $this->expired_pair();
		update_post_meta($a, '_mhmrentiva_status', Status::CANCELLED);
		update_post_meta($b, '_mhmrentiva_status', Status::CANCELLED);
		$reopen = static function ($saved) use ($b) {
			if ($saved instanceof \WC_Order && 'cancelled' === $saved->get_status()) {
				update_post_meta($b, '_mhmrentiva_status', Status::PENDING);
			}

			return $saved;
		};
		add_filter('woocommerce_before_order_object_save', $reopen);
		$this->filters[] = array( 'woocommerce_before_order_object_save', $reopen );

		AutoCancel::sync_orphan_wc_orders();

		$this->assertSame(Status::PENDING, $this->status_of($b));
	}
}
