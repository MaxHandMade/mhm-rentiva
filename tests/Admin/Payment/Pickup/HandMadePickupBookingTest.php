<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Helpers\BookingConflicts;
use MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Remaining\RemainingFreeze;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * A booking staff enters by hand while the site takes rental requests.
 *
 * @covers \MHMRentiva\Admin\Booking\Meta\ManualBookingMetaBox
 */
final class HandMadePickupBookingTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	private const NO_LINK = 'Payments are collected at pickup on this site. Choose offline payment.';

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->pickup_settings['mhmrentiva_rental_deposit_rate']         = 30;
		$this->pickup_settings['mhmrentiva_booking_auto_cancel_enabled'] = '1';
		ManualBookingMetaBox::register();
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $fields
	 * @return array{success: bool, data: array<string, mixed>}
	 */
	private function send(string $action, array $fields): array
	{
		set_current_screen('ajax');
		$this->_last_response = '';
		$_POST                = $fields + array(
			'nonce'          => wp_create_nonce('mhmrentiva_manual_booking_nonce'),
			'vehicle_id'     => (string) $this->site_vehicle,
			'customer_id'    => (string) self::factory()->user->create(array( 'role' => 'customer' )),
			'pickup_date'    => '2031-05-12',
			'pickup_time'    => '10:00',
			'dropoff_date'   => '2031-05-14',
			'dropoff_time'   => '10:00',
			'payment_type'   => 'deposit',
			'payment_method' => 'offline',
			'status'         => 'confirmed',
		);
		try {
			$this->_handleAjax($action);
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}
		$_POST = array();

		return json_decode($this->_last_response, true);
	}

	/** @param array<string, string> $fields */
	private function create(array $fields = array()): int
	{
		$answer = $this->send('mhmrentiva_create_manual_booking', $fields);
		$this->assertTrue($answer['success'], $this->_last_response);

		return (int) $answer['data']['booking_id'];
	}

	/** @return array<string, string> */
	private function terms(int $id): array
	{
		$terms = array();
		foreach (array( PayAtPickup::META, '_mhmrentiva_payment_type', '_mhmrentiva_deposit_amount', '_mhmrentiva_remaining_amount', '_mhmrentiva_payment_method', '_mhmrentiva_payment_deadline' ) as $key) {
			$terms[] = $this->meta($id, $key);
		}

		return $terms;
	}

	public function test_a_hand_made_booking_is_marked_and_paid_whole_at_pickup(): void
	{
		$this->mode_on();
		add_filter('mhmrentiva_vehicle_remaining_policy', static fn (): string => RemainingPolicy::ONLINE);

		$id = $this->create();

		$this->assertSame(array( PayAtPickup::VALUE, 'full', '0', '0', 'offline', '' ), $this->terms($id));
		$this->assertSame('confirmed', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertSame('', $this->meta($id, RemainingPolicy::BOOKING_META) . $this->meta($id, RemainingFreeze::DEADLINE_META), 'No remainder to collect.');
		$this->assertSame('', $this->meta($id, '_mhmrentiva_woocommerce_order_id'));
		$this->assertSame(20000, PickupPayment::due_minor($id), 'The whole total is owed.');

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'));
	}

	public function test_the_price_shown_asks_for_nothing_before_pickup(): void
	{
		$price = array_flip(array( 'total_amount', 'deposit_amount', 'remaining_amount', 'payment_type', 'collection' ));

		$this->mode_on();
		$this->assertEquals(
			array( 'total_amount' => 200, 'deposit_amount' => 0, 'remaining_amount' => 0, 'payment_type' => 'full', 'collection' => PayAtPickup::VALUE ),
			array_intersect_key($this->send('mhmrentiva_calculate_manual_booking', array())['data'], $price)
		);

		$this->mode_off();
		$this->assertEquals(
			array( 'total_amount' => 200, 'deposit_amount' => 60, 'remaining_amount' => 140, 'payment_type' => 'deposit', 'collection' => '' ),
			array_intersect_key($this->send('mhmrentiva_calculate_manual_booking', array())['data'], $price)
		);
	}

	public function test_a_pending_one_holds_the_vehicle_and_never_lapses(): void
	{
		$this->mode_on();
		$id = $this->create(array( 'status' => 'pending' ));
		$this->mode_off();
		$long_ago = gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS);
		wp_update_post(array( 'ID' => $id, 'edit_date' => true, 'post_date' => $long_ago, 'post_date_gmt' => $long_ago ));

		$this->assertSame(0, RequestExpiry::sweep());
		AutoCancel::run();

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(1, BookingConflicts::count_booking_overlaps_locked($this->site_vehicle, (int) $this->meta($id, '_mhmrentiva_start_ts'), (int) $this->meta($id, '_mhmrentiva_end_ts')));
	}

	public function test_a_payment_link_is_refused_in_the_mode(): void
	{
		$this->mode_on();

		$answer = $this->send(
			'mhmrentiva_create_manual_booking',
			array(
				'payment_method'          => 'online',
				'customer_id'             => 'new_customer',
				'new_customer_first_name' => 'New',
				'new_customer_last_name'  => 'Customer',
				'new_customer_email'      => $this->customer_email,
				'new_customer_phone'      => '5551234567',
			)
		);

		$this->assertFalse($answer['success']);
		$this->assertSame(self::NO_LINK, $answer['data']['message']);
		$this->assertSame(array(), get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'meta_key' => '_mhmrentiva_vehicle_id', 'meta_value' => (string) $this->site_vehicle )));
		$this->assertFalse(email_exists($this->customer_email), 'No account is left behind.');
	}

	public function test_a_mark_that_was_not_written_books_nothing(): void
	{
		$this->mode_on();
		add_filter('add_post_metadata', static fn ($check, $id, $key) => PayAtPickup::META === $key ? false : $check, 10, 3);

		$answer = $this->send('mhmrentiva_create_manual_booking', array());

		$this->assertSame('Booking could not be created.', $answer['data']['message'] ?? '', $this->_last_response);
		$this->assertSame(array(), get_posts(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'any', 'meta_key' => '_mhmrentiva_vehicle_id', 'meta_value' => (string) $this->site_vehicle )));
	}

	public function test_a_vendor_vehicle_is_booked_as_before(): void
	{
		$this->mode_on();
		$this->vendor_vehicles($this->site_vehicle);

		$id = $this->create(array( 'payment_method' => 'online' ));

		$terms = $this->terms($id);
		$this->assertSame(array( '', 'deposit', '60', '140', 'online' ), array_slice($terms, 0, 5));
		$this->assertNotSame('', $terms[5], 'A payment deadline.');
	}

	public function test_with_the_mode_off_the_screen_books_as_before(): void
	{
		$deposit = $this->create();
		$this->assertSame(array( '', 'deposit', '60', '140', 'offline', '' ), $this->terms($deposit));

		$link  = $this->create(array( 'vehicle_id' => (string) $this->pickup_vehicle(), 'payment_method' => 'online', 'payment_type' => 'full' ));
		$terms = $this->terms($link);
		$this->assertSame(array( '', 'full', '200', '0', 'online' ), array_slice($terms, 0, 5));
		$this->assertNotSame('', $terms[5]);
	}
}
