<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * One payment deadline: written when the booking is made, by its order's
 * payment method, and read by the sweep, availability and the screens.
 *
 * @covers \MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class DeadlineSingleSourceTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $vehicle_id = 0;

	/** @var callable|null */
	private $query_hook = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Deadline Test Vehicle' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', 100);
		$this->query_hook = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->query_hook);
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '1');
	}

	public function tearDown(): void
	{
		remove_filter('query', $this->query_hook);
		remove_all_filters('mhmrentiva_transfer_payment_methods');
		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		delete_option('mhmrentiva_settings');

		parent::tearDown();
	}

	public function test_defaults_end_to_end_transfer_and_card_get_creation_plus_thirty(): void
	{
		foreach (array( 'bacs', 'stripe' ) as $i => $method) {
			$before     = time();
			$booking_id = $this->make_booking($method, 1 + $i * 10);

			$this->assert_deadline_near($booking_id, $before + 30 * 60, $method);
			$this->assertSame('30', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
		}
	}

	public function test_transfer_booking_gets_transfer_window_card_gets_general(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');

		$before = time();
		$this->assert_deadline_near($this->make_booking('bacs', 3), $before + 1440 * 60, 'bacs');
		$this->assert_deadline_near($this->make_booking('stripe', 20), $before + 30 * 60, 'stripe');
	}

	/**
	 * @testWith [false]
	 *           [true]
	 */
	public function test_a_transfer_booking_waits_no_longer_than_its_pickup(bool $lost_at_insert): void
	{
		// Longer than the days to the pickup, so that the hour of the run does not matter.
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '10080');
		$lost = static function ($check, $object_id, $meta_key) use (&$lost_at_insert) {
			if ($lost_at_insert && '_mhmrentiva_payment_deadline' === $meta_key) {
				$lost_at_insert = false;
				return false;
			}
			return $check;
		};
		add_filter('add_post_metadata', $lost, 10, 3);
		$before     = time();
		$booking_id = $this->make_booking('bacs', 3);
		remove_filter('add_post_metadata', $lost, 10);

		$start = (int) get_post_meta($booking_id, '_mhmrentiva_start_ts', true);
		$this->assertFalse($lost_at_insert);
		$this->assertGreaterThan($before + DAY_IN_SECONDS, $start);
		$this->assertSame(gmdate('Y-m-d H:i:s', $start), get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertLessThanOrEqual(1, abs( (int) ceil( ( $start - $before ) / 60 ) - (int) get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true)));
	}

	public function test_a_deadline_lost_at_insert_is_written_by_the_fallback(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');
		$swallowed = false;
		$swallow   = static function ($check, $object_id, $meta_key) use (&$swallowed) {
			if (! $swallowed && '_mhmrentiva_payment_deadline' === $meta_key) {
				$swallowed = true; // Once: the insert's meta_input loses it, the fallback writes it.
				return false;
			}
			return $check;
		};
		add_filter('add_post_metadata', $swallow, 10, 3);

		$before     = time();
		$booking_id = $this->make_booking('bacs', 30);
		remove_filter('add_post_metadata', $swallow, 10);

		$this->assertTrue($swallowed, 'Premise: the insert lost its deadline.');
		$this->assert_deadline_near($booking_id, $before + 1440 * 60, 'fallback');
		$this->assertSame('1440', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
	}

	public function test_deadline_counts_from_creation_not_form_time(): void
	{
		$before     = time();
		$booking_id = $this->make_booking('bacs', 1, gmdate('Y-m-d H:i:s', $before - 3600));

		$this->assert_deadline_near($booking_id, $before + 30 * 60, 'form value in the past');
	}

	public function test_sweep_leaves_transfer_at_31_minutes_cancels_after_window(): void
	{
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');

		$waiting = $this->pending_booking(31 * 60, time() + ( 1440 - 31 ) * 60, '1440');
		$due     = $this->pending_booking(1441 * 60, time() - 60, '1440');

		AutoCancel::run();

		$this->assertSame('pending', get_post_meta($waiting, '_mhmrentiva_status', true), 'Its stored deadline is still ahead.');
		$this->assertSame('cancelled', get_post_meta($due, '_mhmrentiva_status', true));
		$this->assertStringContainsString('(1440 minutes)', (string) get_post_meta($due, '_mhmrentiva_auto_cancelled_reason', true));
	}

	public function test_availability_still_holds_transfer_after_31_minutes(): void
	{
		$waiting = $this->pending_booking(31 * 60, time() + ( 1440 - 31 ) * 60, '1440');
		$start   = (int) get_post_meta($waiting, '_mhmrentiva_start_ts', true);
		$end     = (int) get_post_meta($waiting, '_mhmrentiva_end_ts', true);

		$this->assertTrue(BookingConflicts::bookings_overlap($this->vehicle_id, $start, $end), 'A pending booking before its stored deadline holds the vehicle.');
	}

	public function test_missing_meta_uses_post_date_rule(): void
	{
		$due   = $this->pending_booking(31 * 60, null);
		$fresh = $this->pending_booking(10 * 60, null);

		AutoCancel::run();

		$this->assertSame('cancelled', get_post_meta($due, '_mhmrentiva_status', true));
		$this->assertSame('pending', get_post_meta($fresh, '_mhmrentiva_status', true));
	}

	public function test_empty_meta_is_not_cancelled_by_the_meta_query(): void
	{
		$fresh = $this->pending_booking(10 * 60, '');

		AutoCancel::run();

		$this->assertSame('pending', get_post_meta($fresh, '_mhmrentiva_status', true), 'As text an empty deadline sorts before every date; it must not count as passed.');
	}

	public function test_empty_meta_uses_post_date_rule(): void
	{
		$due = $this->pending_booking(31 * 60, '');

		AutoCancel::run();

		$this->assertSame('cancelled', get_post_meta($due, '_mhmrentiva_status', true));
	}

	public function test_hand_entered_offline_and_parked_are_excluded_from_both_queries(): void
	{
		$offline_meta = $this->pending_booking(31 * 60, gmdate('Y-m-d H:i:s', time() - 60));
		$offline_date = $this->pending_booking(31 * 60, null);
		foreach (array( $offline_meta, $offline_date ) as $id) {
			update_post_meta($id, '_mhmrentiva_created_via', 'admin_manual');
			update_post_meta($id, '_mhmrentiva_payment_method', 'offline');
		}
		$parked_meta = $this->pending_booking(31 * 60, gmdate('Y-m-d H:i:s', time() - 60));
		$parked_date = $this->pending_booking(31 * 60, null);
		foreach (array( $parked_meta, $parked_date ) as $id) {
			update_post_meta($id, '_mhmrentiva_refund_status', 'needs_review');
		}

		AutoCancel::run();

		foreach (array( $offline_meta, $offline_date, $parked_meta, $parked_date ) as $id) {
			$this->assertSame('pending', get_post_meta($id, '_mhmrentiva_status', true), "Booking {$id} must not be swept.");
		}
	}

	public function test_late_approval_after_vehicle_taken_is_refused(): void
	{
		$late = $this->pending_booking(2 * HOUR_IN_SECONDS, gmdate('Y-m-d H:i:s', time() - 60));
		update_post_meta($late, '_mhmrentiva_status', 'cancelled');
		update_post_meta($late, '_mhmrentiva_payment_status', 'cancelled');
		$rival = $this->pending_booking(60, gmdate('Y-m-d H:i:s', time() + 3600));
		foreach (array( '_mhmrentiva_start_ts', '_mhmrentiva_end_ts' ) as $key) {
			update_post_meta($rival, $key, get_post_meta($late, $key, true));
		}
		update_post_meta($rival, '_mhmrentiva_status', 'confirmed');
		update_post_meta($rival, '_mhmrentiva_payment_status', 'paid');

		$order = wc_create_order(array( 'status' => 'pending' ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('300'));
		$item->set_quantity(1);
		$item->set_total(300);
		$item->add_meta_data('_mhmrentiva_booking_id', $late, true);
		$order->add_item($item);
		$order->set_payment_method('bacs');
		$order->calculate_totals();
		$order->save();
		update_post_meta($late, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		$order->payment_complete();

		$this->assertSame('cancelled', get_post_meta($late, '_mhmrentiva_status', true), 'The vehicle went to someone else: the late payment does not revive it.');
	}

	public function test_thank_you_send_by_uses_stored_deadline(): void
	{
		$booking_id = $this->pending_booking(60, gmdate('Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS));
		$order      = wc_create_order(array( 'status' => 'on-hold' ));
		$item       = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('300'));
		$item->set_quantity(1);
		$item->set_total(300);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		$order->add_item($item);
		$order->set_payment_method('bacs');
		$order->save();

		$expected = strtotime((string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true) . ' UTC');
		$this->assertSame($expected, AutoCancel::payment_deadline($booking_id));
		$this->assertStringContainsString(
			(string) wp_date((string) get_option('time_format'), $expected),
			RentalCheckoutLook::transfer_send_by($order)
		);
	}

	public function test_cheque_via_filter_behaves_as_transfer(): void
	{
		add_filter('mhmrentiva_transfer_payment_methods', static fn(array $m): array => array_merge($m, array( 'cheque' )));
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '600');

		$before = time();
		$this->assert_deadline_near($this->make_booking('cheque', 3), $before + 600 * 60, 'cheque');
	}

	public function test_sweep_does_not_relog_the_same_refusal_every_run(): void
	{
		$booking_id = $this->pending_booking(31 * 60, gmdate('Y-m-d H:i:s', time() - 60));
		$order      = $this->create_paid_order_for_booking($booking_id, '300');
		update_post_meta($booking_id, '_mhmrentiva_refund_status', '');

		AutoCancel::run();
		AutoCancel::run();

		$errors = 0;
		foreach (get_posts(array( 'post_type' => \MHMRentiva\Admin\PostTypes\Logs\PostType::TYPE, 'posts_per_page' => -1, 'post_status' => 'publish' )) as $log) {
			if ('error' === get_post_meta($log->ID, '_mhmrentiva_log_level', true) && str_contains($log->post_content, 'needs_review_not_recorded')) {
				++$errors;
			}
		}
		$this->assertSame('needs_review', get_post_meta($booking_id, '_mhmrentiva_refund_status', true));
		$this->assertSame(0, $errors, 'The second sweep meets an already parked booking and stays silent.');
		unset($order);
	}

	// ---------------------------------------------------------------------

	/**
	 * A booking made from an order paid by $method, on days apart from
	 * every other booking of the test.
	 */
	private function make_booking(string $method, int $day_offset, ?string $form_deadline = null): int
	{
		$order = wc_create_order(array( 'status' => 'pending' ));
		$order->set_payment_method($method);
		$order->save();

		$data = array(
			'vehicle_id'          => $this->vehicle_id,
			'pickup_date'         => gmdate('Y-m-d', strtotime("+{$day_offset} days")),
			'pickup_time'         => '10:00',
			'dropoff_date'        => gmdate('Y-m-d', strtotime('+' . ( $day_offset + 2 ) . ' days')),
			'dropoff_time'        => '10:00',
			'guests'              => 1,
			'customer_user_id'    => 0,
			'customer_name'       => 'Jane Customer',
			'customer_first_name' => 'Jane',
			'customer_last_name'  => 'Customer',
			'customer_email'      => 'jane@example.com',
			'customer_phone'      => '5551234567',
			'payment_type'        => 'full',
			'deposit_amount'      => 200,
			'remaining_amount'    => 0,
			'payment_display'     => 'Full',
			'payment_method'      => 'woocommerce',
			'payment_gateway'     => '',
			'total_price'         => 200,
			'rental_days'         => 2,
			'selected_addons'     => array(),
			'payment_deadline'    => $form_deadline ?? gmdate('Y-m-d H:i:s', time() + 30 * 60),
		);

		$create = new ReflectionMethod(WooCommerceBridge::class, 'create_booking_from_data');
		$booking_id = (int) $create->invoke(null, $data, (int) $order->get_id());
		$this->assertGreaterThan(0, $booking_id, 'Premise: the booking was made.');

		return $booking_id;
	}

	/**
	 * A pending booking made $age seconds ago, holding the vehicle in the
	 * coming days. $deadline null: no deadline row at all.
	 */
	private function pending_booking(int $age, $deadline, string $window = ''): int
	{
		static $slot = 0;
		++$slot;
		$made       = time() - $age;
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_booking',
			'post_status'   => 'publish',
			'post_date'     => wp_date('Y-m-d H:i:s', $made),
			'post_date_gmt' => gmdate('Y-m-d H:i:s', $made),
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'pending');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'pending');
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $this->vehicle_id);
		update_post_meta($booking_id, '_mhmrentiva_start_ts', time() + ( 40 + $slot * 4 ) * DAY_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', time() + ( 42 + $slot * 4 ) * DAY_IN_SECONDS);
		if (null !== $deadline) {
			update_post_meta($booking_id, '_mhmrentiva_payment_deadline', is_int($deadline) ? gmdate('Y-m-d H:i:s', $deadline) : (string) $deadline);
		}
		if ('' !== $window) {
			update_post_meta($booking_id, PaymentDeadline::WINDOW_META, $window);
		}

		return $booking_id;
	}

	private function assert_deadline_near(int $booking_id, int $expected, string $label): void
	{
		$stored = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$this->assertLessThanOrEqual(3, abs( (int) strtotime($stored . ' UTC') - $expected), "{$label}: stored {$stored}");
	}
}
