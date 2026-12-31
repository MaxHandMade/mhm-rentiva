<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Resource;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType as LogPostType;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * What could not be read is said to be unread: not "taken", and not a lock.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge
 * @covers \MHMRentiva\Admin\Booking\Helpers\Locker
 */
final class UnreadableAnswersTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private int $vehicle_id;

	/** @var list<string> */
	private array $transactions = array();

	/** Statements that begin like this do not run. */
	private string $blocked = '';

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->ensure_booking_product('100');
		$this->vehicle_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish', 'post_title' => 'Fiat Egea' ));
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');
		wc_load_cart();
		WC()->cart->empty_cart();
		wc_clear_notices();

		add_filter('query', function ($query) {
			if ('' !== $this->blocked && 1 === preg_match($this->blocked, trim( (string) $query))) {
				return '';
			}
			if (preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query, $m)) {
				$this->transactions[] = strtoupper($m[1]);
				return 'SELECT 1';
			}
			return $query;
		});
	}

	public function tearDown(): void
	{
		$this->blocked = '';
		Locker::leaveForeignTransaction(false);
		WC()->cart->empty_cart();
		wc_clear_notices();
		remove_all_filters('query');
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private function data(): array
	{
		return array(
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
			'payment_type'        => 'full',
			'deposit_amount'      => 0.0,
			'remaining_amount'    => 0.0,
			'payment_display'     => 'Full',
			'total_price'         => 200.0,
			'rental_days'         => 3,
			'selected_addons'     => array(),
			'booking_type'        => 'transfer',
		);
	}

	/** @return array<string, array{0: string}> */
	public static function checks(): array
	{
		return ResourceMoneyTest::cart_checks();
	}

	/** @dataProvider checks */
	public function test_a_count_that_did_not_run_keeps_the_line_and_says_so(string $check): void
	{
		$product = wc_get_product(WooCommerceBridge::get_booking_product_id());
		WC()->cart->cart_contents['line'] = array(
			'key'                        => 'line',
			'product_id'                 => $product->get_id(),
			'quantity'                   => 1,
			'data'                       => $product,
			'mhmrentiva_booking_pending' => true,
			'mhmrentiva_booking_data'    => $this->data(),
		);
		$said = static function () use ($check): string {
			wc_clear_notices();
			$errors = new \WP_Error();
			'store_api_cart_errors' === $check ? WooCommerceBridge::store_api_cart_errors($errors, WC()->cart) : WooCommerceBridge::$check();

			return implode(' ', array_merge($errors->get_error_messages(), array_column(wc_get_notices('error'), 'notice')));
		};
		$this->assertSame('', $said(), 'Free.');

		$this->blocked = '/COUNT\(\*\)/';
		$this->assertStringContainsString('could not be checked', $said());
		$this->assertStringNotContainsString('no longer available', $said());
		$this->assertTrue(isset(WC()->cart->cart_contents['line']));
	}

	/** @return array<string, array{0: string}> */
	public static function lock_statements(): array
	{
		return array(
			'its metas' => array( '/^SELECT meta_id FROM/' ),
			'its row'   => array( '/^SELECT ID FROM .* FOR UPDATE$/s' ),
		);
	}

	/** @dataProvider lock_statements */
	public function test_a_lock_statement_that_did_not_run_is_no_lock(string $statement): void
	{
		$ran        = false;
		$callback   = static function () use (&$ran): string {
			$ran = true;
			return 'ran';
		};
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking' ));
		// Rows of an earlier read must not pass for the lock's.
		$GLOBALS['wpdb']->get_results("SELECT ID FROM {$GLOBALS['wpdb']->posts} LIMIT 1");

		$this->blocked = $statement;
		$this->assertNull(Locker::withLock($this->vehicle_id, $callback));
		$this->assertNull(Locker::withBookingLock($booking_id, $callback));
		$this->assertFalse($ran);
	}

	public function test_a_read_that_did_not_run_does_not_answer_with_the_one_before(): void
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'meta_input' => array( '_mhmrentiva_status' => 'pending' ) ));
		$reads      = array(
			static fn() => BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline'),
			static fn() => BookingMetaReader::one($booking_id, '_mhmrentiva_payment_deadline', true),
			static fn() => BookingMetaReader::lockBookingRow($booking_id),
			static fn() => BookingMetaReader::lockedPostStatus($booking_id),
		);
		foreach ($reads as $n => $read) {
			$this->blocked = '';
			$this->assertSame('pending', BookingMetaReader::one($booking_id, '_mhmrentiva_status'));
			$this->blocked = 2 > $n ? '/payment_deadline/' : '/FOR UPDATE$/';
			try {
				$read();
				$this->fail('Read ' . $n . ' answered.');
			} catch (\RuntimeException $e) {
				$this->assertSame('mhmrentiva_booking_read_failed', $e->getMessage());
			}
		}
	}

	public function test_nothing_is_locked_after_a_rollback_that_failed(): void
	{
		$this->setExpectedIncorrectUsage('MHMRentiva\Admin\Booking\Helpers\Locker::may_open');

		$this->blocked = '/^ROLLBACK$/i';
		$this->assertNull(Locker::withLockTakenBy(static fn(): bool => false, static fn(): int => 1));

		$this->blocked = '';
		$this->assertTrue(Locker::inForeignTransaction(), 'What was to be undone may still be there.');
		$this->assertNull(Locker::withLock($this->vehicle_id, static fn(): int => 1), 'Its START TRANSACTION would commit it.');
	}

	public function test_a_booking_whose_commit_failed_is_not_served_from_the_cache(): void
	{
		$made = 0;
		add_action('save_post_mhmrentiva_booking', static function ($id) use (&$made): void {
			$made = (int) $id;
		});
		$this->blocked = '/^COMMIT$/i';

		$this->assertNull(( new ReflectionMethod(WooCommerceBridge::class, 'create_booking_from_data') )->invoke(null, $this->data(), 0));

		$this->assertGreaterThan(0, $made);
		$this->assertFalse(wp_cache_get($made, 'posts'));
		$logged = implode(' ', array_column(get_posts(array( 'post_type' => LogPostType::TYPE, 'numberposts' => 5, 'post_status' => 'any' )), 'post_content'));
		$this->assertStringContainsString('nothing was kept', $logged);
		$this->assertStringContainsString('not_locked_or_not_committed', $logged);
	}

	public function test_a_deadline_with_a_base_of_its_own_is_said_as_a_moment(): void
	{
		$base       = time() + 10 * DAY_IN_SECONDS;
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'  => 'mhmrentiva_booking',
			'meta_input' => array(
				'_mhmrentiva_status'          => 'confirmed',
				'_mhmrentiva_start_ts'        => $base + 3600,
				CancellationWindow::BASE_META => $base,
			),
		));
		$deadline = wp_date('Y-m-d H:i', CancellationWindow::for_booking($booking_id)['deadline']);

		$this->assertSame('You can cancel until ' . $deadline . '.', CancellationHandler::get_cancellation_info($booking_id)['message']);

		update_post_meta($booking_id, CancellationWindow::BASE_META, time() + 60);
		update_post_meta($booking_id, '_mhmrentiva_start_ts', time() + 60);
		$deadline = wp_date('Y-m-d H:i', CancellationWindow::for_booking($booking_id)['deadline']);
		$missed   = 'The time to cancel has passed. This booking could be cancelled until ' . $deadline . '.';

		$this->assertSame($missed, CancellationHandler::get_cancellation_info($booking_id)['message']);
		$this->assertSame($missed, CancellationHandler::check_cancellation_deadline($booking_id)->get_error_message());
	}
}
