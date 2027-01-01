<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * A card payment fails and the customer pays by bank transfer on the same
 * order: the booking, still holding its dates, gets the transfer window --
 * extended under the vehicle's lock, never shortened, never refused.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 */
final class TransferSwitchExtendsDeadlineTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $vehicle_id = 0;

	/** @var list<callable> */
	private array $query_hooks = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Switch Test Vehicle' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', 100);
		$this->hook_query(static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		});
		SettingsCore::set(PaymentDeadline::TRANSFER_SETTING, '1440');
		SettingsCore::set('mhmrentiva_log_level', 'info');
	}

	public function tearDown(): void
	{
		foreach ($this->query_hooks as $hook) {
			remove_filter('query', $hook);
		}
		global $wpdb;
		$wpdb->suppress_errors(false);
		delete_option('mhmrentiva_settings');

		parent::tearDown();
	}

	public function test_card_failed_then_transfer_on_same_order_extends_deadline(): void
	{
		list($booking_id, $order, $made) = $this->card_booking();
		$order->update_status('failed');
		$this->assertSame('pending', get_post_meta($booking_id, '_mhmrentiva_status', true), 'Premise: a failed payment waits for payment.');
		$announced = $this->count_status_events();

		$this->switch_to_transfer($order);

		$this->assert_deadline($booking_id, $made + 1440 * 60);
		$this->assertSame('1440', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
		$this->assertSame($announced, $this->count_status_events(), 'Not a revival: no status event.');
		$this->assertFalse($this->has_history($booking_id, 'holds them again'), 'Not a revival: no revival note.');
	}

	public function test_neither_an_extension_nor_a_revival_goes_past_the_pickup(): void
	{
		foreach (array( 'extension', 'revival' ) as $case) {
			list($booking_id, $order) = $this->card_booking();
			$start = time() + 5 * HOUR_IN_SECONDS;
			update_post_meta($booking_id, '_mhmrentiva_start_ts', $start);
			update_post_meta($booking_id, '_mhmrentiva_end_ts', $start + DAY_IN_SECONDS);
			if ('revival' === $case) {
				update_post_meta($booking_id, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', time() - 60));
			}

			$this->switch_to_transfer($order);

			$this->assertSame(gmdate('Y-m-d H:i:s', $start), get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true), $case);
			$this->assertEqualsWithDelta(300, (int) get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true), 5, $case);
			update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled'); // The next case has the vehicle to itself.
		}
	}

	public function test_extension_never_shortens(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$longer = gmdate('Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', $longer);

		$this->switch_to_transfer($order);

		$this->assertSame($longer, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
	}

	public function test_expired_deadline_is_not_extended_and_overlap_is_counted(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$passed = gmdate('Y-m-d H:i:s', time() - 60);
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', $passed);
		$rival = $this->rival_on_the_same_dates($booking_id);

		$this->switch_to_transfer($order);

		$this->assertSame($passed, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true), 'A passed deadline is a revival question, and the dates are taken.');
		unset($rival);
	}

	public function test_expired_deadline_with_free_dates_revives_with_the_transfer_window(): void
	{
		list($booking_id, $order) = $this->card_booking();
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', time() - 60));
		$before = time();

		$this->switch_to_transfer($order);

		$this->assert_deadline($booking_id, $before + 1440 * 60);
		$this->assertSame('1440', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
		$this->assertTrue($this->has_history($booking_id, 'holds them again'), 'A revival is announced.');
	}

	public function test_lock_unavailable_keeps_claim_and_meta(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$order->update_status('failed');
		$kept = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		global $wpdb;
		$wpdb->suppress_errors(true);
		$vehicle = $this->vehicle_id;
		$this->hook_query(static function ($query) use ($wpdb, $vehicle) {
			$sql = (string) $query;
			return preg_match('/FOR UPDATE/i', $sql) && str_contains($sql, $wpdb->posts) && str_contains($sql, 'ID = ' . $vehicle)
				? 'SELECT * FROM mhmrentiva_no_such_table'
				: $query;
		});

		$revived = array();
		$answer  = $this->claim($booking_id, $revived, $order, 'bacs');

		$this->assertSame('', $answer, 'Never a refusal.');
		$this->assertSame($kept, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertSame(array(), $revived);
		$this->assertSame(1, $this->info_count('deadline_extension_skipped'));
	}

	public function test_vehicle_missing_is_not_a_refusal(): void
	{
		list($booking_id, $order) = $this->card_booking();
		delete_post_meta($booking_id, '_mhmrentiva_vehicle_id');
		$revived = array();

		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'bacs'));
		$this->assertSame(array(), $revived);
	}

	public function test_remaining_order_never_extends(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$kept    = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$revived = array();

		$method = new ReflectionMethod(WooCommerceBridge::class, 'claim_booking');
		$order->set_payment_method('bacs');
		$args = array( $booking_id, true, &$revived, $order );
		$this->assertSame('', $method->invokeArgs(null, $args));

		$this->assertSame($kept, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
	}

	public function test_card_order_never_extends(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$kept    = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$revived = array();

		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'stripe'));
		$this->assertSame($kept, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
	}

	public function test_undo_restores_deadline_and_window_without_revival_notice(): void
	{
		list($booking_id, $order, $made) = $this->card_booking();
		$kept_deadline = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$kept_window   = (string) get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true);
		$revived       = array();

		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'bacs'));
		$this->assert_deadline($booking_id, $made + 1440 * 60);
		$this->assertTrue($revived[0]['extension']);

		$undo = new ReflectionMethod(WooCommerceBridge::class, 'undo_revivals');
		$undo->invoke(null, $revived);

		$this->assertSame($kept_deadline, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertSame($kept_window, get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
		$this->assertFalse($this->has_history($booking_id, 'holds them again'));
	}

	public function test_revival_writes_window_and_undo_restores_it(): void
	{
		list($booking_id, $order) = $this->card_booking();
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($booking_id, PaymentDeadline::WINDOW_META, '30');
		$revived = array();

		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'bacs'));
		$this->assertSame('1440', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
		$this->assertFalse($revived[0]['extension']);

		$undo = new ReflectionMethod(WooCommerceBridge::class, 'undo_revivals');
		$undo->invoke(null, $revived);

		$this->assertSame('cancelled', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame('30', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
	}

	public function test_a_card_deadline_past_the_pickup_comes_back_to_it_and_undo_restores_it(): void
	{
		list($booking_id, $order, $made) = $this->card_booking();
		$kept  = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$start = $this->starts_in($booking_id, 10 * MINUTE_IN_SECONDS);
		$this->assertGreaterThan($start, strtotime($kept . ' UTC'), 'Premise: the card was given longer.');

		$card = array();
		$this->assertSame('', $this->claim($booking_id, $card, $order, 'stripe'));
		$this->assertSame($kept, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true), 'A card keeps its time.');

		$revived = array();
		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'bacs'));
		$this->assertSame(gmdate('Y-m-d H:i:s', $start), get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertSame((string) (int) ceil(( $start - $made ) / 60), get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));

		( new ReflectionMethod(WooCommerceBridge::class, 'undo_revivals') )->invoke(null, $revived);
		$this->assertSame($kept, get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
		$this->assertSame('30', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
	}

	public function test_the_order_email_names_the_pickup_before_the_deadline_has_followed(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$kept  = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$start = $this->starts_in($booking_id, 10 * MINUTE_IN_SECONDS);

		// WooCommerce sends its on-hold e-mail on this hook.
		$seen = array();
		$mail = static function ($order_id) use (&$seen, $booking_id): void {
			$seen = array(
				(string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true),
				RentalCheckoutLook::transfer_send_by(wc_get_order($order_id)),
			);
		};
		add_action('woocommerce_order_status_pending_to_on-hold', $mail);
		$this->switch_to_transfer($order);
		remove_action('woocommerce_order_status_pending_to_on-hold', $mail);

		$this->assertSame(array( $kept, wp_date(get_option('date_format') . ' ' . get_option('time_format'), $start) ), $seen);
		$this->assertSame(gmdate('Y-m-d H:i:s', $start), get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true));
	}

	public function test_undo_restores_the_window_when_the_deadline_was_the_pickup_both_times(): void
	{
		list($booking_id, $order) = $this->card_booking();
		$start = $this->starts_in($booking_id, 3 * HOUR_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', $start));
		update_post_meta($booking_id, PaymentDeadline::WINDOW_META, '300');

		$revived = array();
		$this->assertSame('', $this->claim($booking_id, $revived, $order, 'bacs'));
		$this->assertEqualsWithDelta(180, (int) get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true), 5);

		( new ReflectionMethod(WooCommerceBridge::class, 'undo_revivals') )->invoke(null, $revived);
		$this->assertSame('cancelled', get_post_meta($booking_id, '_mhmrentiva_status', true));
		$this->assertSame('300', get_post_meta($booking_id, PaymentDeadline::WINDOW_META, true));
	}

	// ---------------------------------------------------------------------

	private function starts_in(int $booking_id, int $seconds): int
	{
		$start = time() + $seconds;
		update_post_meta($booking_id, '_mhmrentiva_start_ts', $start);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', $start + DAY_IN_SECONDS);

		return $start;
	}

	/**
	 * A pending booking made a minute ago from a card order, deadline
	 * creation + 30 minutes, on its own dates.
	 *
	 * @return array{0: int, 1: \WC_Order, 2: int}
	 */
	private function card_booking(): array
	{
		static $slot = 0;
		++$slot;
		$made       = time() - 60;
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'     => 'mhmrentiva_booking',
			'post_status'   => 'publish',
			'post_date'     => wp_date('Y-m-d H:i:s', $made),
			'post_date_gmt' => gmdate('Y-m-d H:i:s', $made),
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'pending');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'pending');
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', $this->vehicle_id);
		update_post_meta($booking_id, '_mhmrentiva_start_ts', time() + ( 10 + $slot * 5 ) * DAY_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', time() + ( 12 + $slot * 5 ) * DAY_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_payment_deadline', gmdate('Y-m-d H:i:s', $made + 30 * 60));
		update_post_meta($booking_id, PaymentDeadline::WINDOW_META, '30');

		$order = wc_create_order(array( 'status' => 'pending' ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('300'));
		$item->set_quantity(1);
		$item->set_total(300);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		$order->add_item($item);
		$order->set_payment_method('stripe');
		$order->calculate_totals();
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return array( $booking_id, wc_get_order($order->get_id()), $made );
	}

	private function switch_to_transfer(\WC_Order $order): void
	{
		$order = wc_get_order($order->get_id());
		$order->set_payment_method('bacs');
		$order->save();
		$order->update_status('on-hold');
	}

	private function rival_on_the_same_dates(int $booking_id): int
	{
		$rival = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		foreach (array( '_mhmrentiva_vehicle_id', '_mhmrentiva_start_ts', '_mhmrentiva_end_ts' ) as $key) {
			update_post_meta($rival, $key, get_post_meta($booking_id, $key, true));
		}
		update_post_meta($rival, '_mhmrentiva_status', 'confirmed');
		update_post_meta($rival, '_mhmrentiva_payment_status', 'paid');

		return $rival;
	}

	/**
	 * @param array<int, mixed> $revived
	 */
	private function claim(int $booking_id, array &$revived, \WC_Order $order, string $method): string
	{
		$order->set_payment_method($method);
		$claim = new ReflectionMethod(WooCommerceBridge::class, 'claim_booking');
		$args = array( $booking_id, false, &$revived, $order );

		return (string) $claim->invokeArgs(null, $args);
	}

	private function hook_query(callable $hook): void
	{
		$this->query_hooks[] = $hook;
		add_filter('query', $hook);
	}

	private function assert_deadline(int $booking_id, int $expected): void
	{
		$stored = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		$this->assertLessThanOrEqual(3, abs( (int) strtotime($stored . ' UTC') - $expected), "Stored {$stored}");
	}

	private function count_status_events(): int
	{
		return did_action('mhmrentiva_booking_status_changed');
	}

	private function has_history(int $booking_id, string $needle): bool
	{
		return str_contains(wp_json_encode(get_post_meta($booking_id)), $needle);
	}

	private function info_count(string $reason): int
	{
		$count = 0;
		foreach (get_posts(array( 'post_type' => PostType::TYPE, 'posts_per_page' => -1, 'post_status' => 'publish' )) as $log) {
			if ('info' === get_post_meta($log->ID, '_mhmrentiva_log_level', true) && str_contains($log->post_content, '"reason": "' . $reason . '"')) {
				++$count;
			}
		}

		return $count;
	}
}
