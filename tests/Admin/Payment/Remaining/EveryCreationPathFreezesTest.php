<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use ReflectionMethod;
use WP_Ajax_UnitTestCase;

/**
 * Every writer that creates a booking records the remainder terms of an
 * `online` vehicle, and there is no other writer that could forget to.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::apply
 */
final class EveryCreationPathFreezesTest extends WP_Ajax_UnitTestCase
{
	/**
	 * The files that create a booking with its payment type. A new one must
	 * call RemainingFreeze::apply() and be listed here.
	 */
	private const CREATION_WRITERS = array(
		'src/Admin/Booking/Meta/ManualBookingMetaBox.php',
		'src/Admin/Payment/WooCommerce/WooCommerceBridge.php',
	);

	/** @var string */
	protected $_last_response;

	private int $vehicle_id;

	public function setUp(): void
	{
		parent::setUp();

		$this->vehicle_id = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mhmrentiva_vehicle',
				'post_status' => 'publish',
				'post_title'  => 'Frozen Hatch',
			)
		);
		update_post_meta($this->vehicle_id, '_mhmrentiva_price_per_day', '100');
		update_post_meta($this->vehicle_id, '_mhmrentiva_vehicle_status', 'active');

		add_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		ManualBookingMetaBox::register();
	}

	public function tearDown(): void
	{
		remove_filter('mhmrentiva_vehicle_remaining_policy', array( $this, 'online' ));
		remove_filter('query', array( $this, 'log_query' ));
		// Creating a booking commits (its own transaction ends the framework's),
		// so its events are in the cron row for good: taken out again, and
		// that committed too, before the framework rolls back.
		global $wpdb;
		wp_unschedule_hook('mhmrentiva_remaining_reminder');
		wp_unschedule_hook('mhmrentiva_remaining_expire');
		$wpdb->query('COMMIT');
		parent::tearDown();
	}

	public function online(): string
	{
		return 'online';
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function writers(): array
	{
		return array(
			'checkout' => array( 'checkout' ),
			'manual'   => array( 'manual' ),
		);
	}

	/**
	 * @dataProvider writers
	 */
	public function test_online_vehicle_booking_is_frozen(string $writer): void
	{
		$booking_id = 'checkout' === $writer ? $this->via_checkout() : $this->via_manual_screen();

		$this->assertGreaterThan(0, $booking_id);
		$this->assertSame('online', get_post_meta($booking_id, '_mhmrentiva_remaining_policy', true));
		$this->assertNotSame('', get_post_meta($booking_id, '_mhmrentiva_remaining_window_hours', true));
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) get_post_meta($booking_id, '_mhmrentiva_remaining_deadline', true));
	}

	/** @var list<string> */
	private array $queries = array();

	public function log_query($query)
	{
		$this->queries[] = (string) $query;

		return $query;
	}

	/**
	 * The booking's reminder and expiry are written to the cron row only once
	 * the transaction that creates the booking has ended.
	 *
	 * @dataProvider writers
	 */
	public function test_creation_schedules_events_only_after_commit(string $writer): void
	{
		$this->queries = array();
		add_filter('query', array( $this, 'log_query' ));

		$booking_id = 'checkout' === $writer ? $this->via_checkout() : $this->via_manual_screen();
		remove_filter('query', array( $this, 'log_query' ));

		$this->assertGreaterThan(0, $booking_id);
		$this->assertIsInt(wp_next_scheduled('mhmrentiva_remaining_expire', array( $booking_id )), 'The booking has its expiry.');
		$this->assertIsInt(wp_next_scheduled('mhmrentiva_remaining_reminder', array( $booking_id )));

		$open    = 0;
		$started = 0;
		$written = null;
		foreach ($this->queries as $query) {
			if (0 === stripos(ltrim($query), 'START TRANSACTION')) {
				++$open;
				++$started;
			} elseif (0 === stripos(ltrim($query), 'COMMIT') || 0 === stripos(ltrim($query), 'ROLLBACK')) {
				$open = max(0, $open - 1);
			} elseif (null === $written && false !== strpos($query, "'cron'") && 1 === preg_match('/mhmrentiva_remaining_expire.{0,200}?i:0;i:' . $booking_id . ';/s', $query)) {
				$written = $open;
			}
		}

		$this->assertGreaterThan(0, $started, 'PREMISE: the booking is created inside a transaction.');
		$this->assertSame(0, $written, 'The event was written with no transaction open.');
	}

	public function test_no_third_writer_of_the_payment_type(): void
	{
		$root  = dirname(__DIR__, 4);
		$found = array();

		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$source = (string) file_get_contents($file->getPathname());
			if (1 === preg_match('/([\'"])_mhmrentiva_payment_type\1\s*=>|MetaKeys::BOOKING_PAYMENT_TYPE\s*=>/', $source)) {
				$found[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
			}
		}
		sort($found);

		$this->assertSame(self::CREATION_WRITERS, $found, 'A booking writer outside this list would skip the remainder freeze.');

		foreach (self::CREATION_WRITERS as $writer) {
			$this->assertStringContainsString('RemainingFreeze::apply(', (string) file_get_contents($root . '/' . $writer), $writer);
		}
	}

	private function via_checkout(): int
	{
		$method = new ReflectionMethod(WooCommerceBridge::class, 'create_booking_from_data');
		$method->setAccessible(true);

		$result = $method->invoke(
			null,
			array(
				'vehicle_id'          => $this->vehicle_id,
				'pickup_date'         => '2031-05-10',
				'pickup_time'         => '10:00',
				'dropoff_date'        => '2031-05-12',
				'dropoff_time'        => '10:00',
				'guests'              => 1,
				'customer_user_id'    => 0,
				'customer_name'       => 'Jane Doe',
				'customer_first_name' => 'Jane',
				'customer_last_name'  => 'Doe',
				'customer_email'      => 'jane@example.com',
				'customer_phone'      => '5551112233',
				'payment_type'        => 'deposit',
				'deposit_amount'      => 20.0,
				'remaining_amount'    => 180.0,
				'payment_display'     => 'Deposit',
				'total_price'         => 200.0,
				'rental_days'         => 2,
				'selected_addons'     => array(),
			),
			999
		);

		return (int) $result;
	}

	private function via_manual_screen(): int
	{
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$customer_id = self::factory()->user->create(array( 'role' => 'customer' ));

		$_POST['nonce']          = wp_create_nonce('mhmrentiva_manual_booking_nonce');
		$_POST['vehicle_id']     = (string) $this->vehicle_id;
		$_POST['customer_id']    = (string) $customer_id;
		$_POST['pickup_date']    = '2031-06-10';
		$_POST['pickup_time']    = '10:00';
		$_POST['dropoff_date']   = '2031-06-12';
		$_POST['dropoff_time']   = '10:00';
		$_POST['payment_type']   = 'full';
		$_POST['payment_method'] = 'online';

		try {
			$this->_handleAjax('mhmrentiva_create_manual_booking');
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}

		$response = json_decode( (string) $this->_last_response, true);
		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);

		return (int) ( $response['data']['booking_id'] ?? 0 );
	}
}
