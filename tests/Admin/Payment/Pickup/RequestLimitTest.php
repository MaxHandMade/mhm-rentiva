<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestLimit;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * A request costs nothing to send, so one visitor could hold the whole fleet:
 * the brake on requests that wait for an answer.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestLimit
 */
final class RequestLimitTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private const WAIT = 'Please wait until your pending requests are answered before sending another one.';

	private const LAPSED = 'An earlier request of yours could not be confirmed in time. Please contact us to book.';

	private const TOO_MANY = 'You can request up to 10 vehicles at once.';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_checkouts();
		$this->nest_transactions();
		RequestLimit::register();
		delete_option('mhmrentiva_pickup_request_refusals');
	}

	public function tearDown(): void
	{
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		remove_all_filters('mhmrentiva_pickup_request_limits');
		$this->unnest_transactions();
		$this->tear_down_checkouts();
		parent::tearDown();
	}

	// ------------------------------------------------------------ contact

	public function test_the_sixth_request_of_one_email_is_refused(): void
	{
		$this->waiting(4, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertSame('', $this->ask(array( $this->customer_email )));

		$this->waiting(1, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email )));
		$this->assertSame(self::WAIT, $this->ask(array( strtoupper($this->customer_email) )), 'Written in capitals.');
		$this->assertSame('', $this->ask(array( 'somebody-else@example.com' )));
	}

	public function test_a_customer_with_another_email_is_counted_by_account(): void
	{
		$user = self::factory()->user->create();
		$this->waiting(3, array( '_mhmrentiva_customer_email' => $this->customer_email, '_mhmrentiva_customer_user_id' => $user ));
		$this->waiting(2, array( '_mhmrentiva_customer_email' => 'second-' . $this->customer_email, '_mhmrentiva_customer_user_id' => $user ));

		$this->assertSame(self::WAIT, $this->ask(array( 'third-' . $this->customer_email ), $user));
		$this->assertSame('', $this->ask(array( $this->customer_email )), 'Three by e-mail.');
		$this->assertSame('', $this->ask(array( 'third-' . $this->customer_email ), 0), 'A guest has no account to count.');
	}

	/** Three with both, one more with each: five bookings, not eight. */
	public function test_a_booking_is_counted_once(): void
	{
		$user = self::factory()->user->create();
		$this->waiting(4, array( '_mhmrentiva_customer_email' => $this->customer_email, '_mhmrentiva_customer_user_id' => $user ));

		$this->assertSame('', $this->ask(array( $this->customer_email, 'second-' . $this->customer_email ), $user));
	}

	public function test_empty_contact_matches_nothing(): void
	{
		$this->waiting(6, array( '_mhmrentiva_customer_email' => '', '_mhmrentiva_customer_user_id' => 0 ));

		$this->assertSame('', $this->ask(array( '', ' ' )));
	}

	public function test_the_email_on_the_booking_is_counted_when_billing_differs(): void
	{
		$this->turn_on();
		$this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		// The form knew the customer; the checkout form names somebody else.
		$this->choose($this->rental_data($this->site_vehicle));

		$errors = new \WP_Error();

		do_action('woocommerce_after_checkout_validation', array( 'payment_method' => PayAtPickup::GATEWAY_ID, 'billing_email' => 'other-' . $this->customer_email ), $errors);

		$this->assertSame(array( self::WAIT ), $errors->get_error_messages());
	}

	// ------------------------------------------------------------ address

	public function test_ten_pending_requests_from_one_address_stop_the_next(): void
	{
		$hash = RequestLimit::ip_hash($this->network() . '1');
		$this->waiting(9, array( PayAtPickup::IP_META => $hash ));
		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, $hash));

		$this->waiting(1, array( PayAtPickup::IP_META => $hash ));
		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email ), 0, $hash));
		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, RequestLimit::ip_hash('198.51.100.20')));
	}

	public function test_an_unknown_or_private_address_stops_nobody(): void
	{
		foreach (array( '', 'not an address', '0.0.0.0', '127.0.0.1', '10.0.0.5', '172.18.0.1', '192.168.1.4', '::1', 'fd00::1', 'fe80::1', '::ffff:10.0.0.5' ) as $address) {
			$this->assertSame('', RequestLimit::ip_hash($address), $address);
		}
		$this->waiting(10, array( PayAtPickup::IP_META => '' ));

		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, ''));
	}

	public function test_addresses_of_one_ipv6_network_count_together(): void
	{
		$one = RequestLimit::ip_hash('2a02:ff0:1:2::1');

		$this->assertNotSame('', $one);
		$this->assertSame($one, RequestLimit::ip_hash('2a02:ff0:1:2:aaaa:bbbb:cccc:dddd'));
		$this->assertNotSame($one, RequestLimit::ip_hash('2a02:ff0:1:3::1'));
		$this->assertNotSame(RequestLimit::ip_hash('8.8.8.8'), RequestLimit::ip_hash('8.8.4.4'));
		$this->assertStringNotContainsString('8.8.8.8', RequestLimit::ip_hash('8.8.8.8'));
	}

	/** Behind a proxy the site was not told about, every customer has the proxy's address. */
	public function test_an_undeclared_proxy_stops_nobody(): void
	{
		$_SERVER['REMOTE_ADDR'] = '162.158.1.10';
		foreach (array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_TRUE_CLIENT_IP' ) as $header) {
			$_SERVER[ $header ] = 'HTTP_FORWARDED' === $header ? 'for=8.8.8.8;proto=https' : '8.8.8.8';
			$this->assertSame('', RequestLimit::visitor_hash(), $header);
			unset($_SERVER[ $header ]);
		}
		$this->assertSame(RequestLimit::ip_hash('162.158.1.10'), RequestLimit::visitor_hash(), 'No proxy in sight.');

		// The server put the visitor's own address back, and left the header. The first public address is the visitor.
		foreach (array( '162.158.1.10', '162.158.1.10, 9.9.9.9', '10.0.0.5, 162.158.1.10' ) as $value) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $value;
			$this->assertSame(RequestLimit::ip_hash('162.158.1.10'), RequestLimit::visitor_hash(), $value);
		}
		// Another one before it: the server took the address of an outer proxy.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 162.158.1.10';
		$this->assertSame('', RequestLimit::visitor_hash());

		// An address that only starts like the server's own is another visitor's.
		foreach (array( '162.158.1.100', '162.158.1.101, 9.9.9.9', '162.158.1.10a', '162.158.1.10z' ) as $value) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $value;
			$this->assertSame('', RequestLimit::visitor_hash(), $value);
		}
		// The same address, written the other ways a proxy may write it.
		foreach (array( '162.158.1.10:4711', '::ffff:162.158.1.10' ) as $value) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $value;
			$this->assertSame(RequestLimit::ip_hash('162.158.1.10'), RequestLimit::visitor_hash(), $value);
		}
		$_SERVER['REMOTE_ADDR']          = '2606:4700::1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '[2606:4700:0:0::0001]:4711';
		$this->assertSame(RequestLimit::ip_hash('2606:4700::1'), RequestLimit::visitor_hash());
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2606:4700:0:1::1';
		$this->assertSame('', RequestLimit::visitor_hash());
		$_SERVER['REMOTE_ADDR'] = '162.158.1.10';

		// "by" and "host" name the proxy, not the visitor.
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);
		foreach (array( 'for=8.8.8.8;by=162.158.1.10', 'for=8.8.8.8;host="162.158.1.10"', 'by=162.158.1.10;for="[2606:4700::9]"', 'for=6.6.6.6, for=162.158.1.10' ) as $value) {
			$_SERVER['HTTP_FORWARDED'] = $value;
			$this->assertSame('', RequestLimit::visitor_hash(), $value);
		}
		foreach (array( 'by=203.0.113.7;for=162.158.1.10', 'proto=https;For="162.158.1.10:4711"', 'for="162.158.1.10:_abc"', 'for=unknown, for=162.158.1.10', 'for="[::ffff:162.158.1.10]"' ) as $value) {
			$_SERVER['HTTP_FORWARDED'] = $value;
			$this->assertSame(RequestLimit::ip_hash('162.158.1.10'), RequestLimit::visitor_hash(), $value);
		}
		unset($_SERVER['HTTP_FORWARDED']);

		// The owner named the header to trust.
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '8.8.8.8';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = '8.8.8.8';
		add_filter('mhmrentiva_trusted_proxy_ip_headers', static fn (): array => array( 'HTTP_CF_CONNECTING_IP' ));
		$this->assertSame(RequestLimit::ip_hash('8.8.8.8'), RequestLimit::visitor_hash());
		unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR']);
	}

	public function test_a_request_keeps_the_hash_of_its_address_until_it_is_answered(): void
	{
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->turn_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->classic(PayAtPickup::GATEWAY_ID);
		list( $booking_id ) = $this->all_bookings();
		$this->assertSame(RequestLimit::ip_hash('8.8.8.8'), get_post_meta($booking_id, PayAtPickup::IP_META, true));

		$this->assertTrue(Status::update_status($booking_id, 'confirmed'));

		$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::IP_META));
		$this->assertTrue(PayAtPickup::is_marked($booking_id));
	}

	public function test_a_card_booking_and_a_local_address_keep_no_hash(): void
	{
		$this->turn_on();
		$_SERVER['REMOTE_ADDR'] = '8.8.8.8';
		$this->choose($this->rental_data($this->vendor_vehicle));
		$this->classic('bacs');
		$_SERVER['REMOTE_ADDR'] = '172.18.0.1';
		$this->choose($this->rental_data($this->site_vehicle));
		$this->classic(PayAtPickup::GATEWAY_ID);

		$bookings = $this->all_bookings();
		$this->assertCount(2, $bookings);
		foreach ($bookings as $booking_id) {
			$this->assertFalse(metadata_exists('post', $booking_id, PayAtPickup::IP_META));
		}
	}

	// ---------------------------------------------------- what is counted

	public function test_approved_paid_cancelled_and_card_bookings_are_not_counted(): void
	{
		$mine = array( '_mhmrentiva_customer_email' => $this->customer_email );
		$this->waiting(4, $mine);
		$this->waiting(1, $mine + array( '_mhmrentiva_status' => 'confirmed' ));
		$this->waiting(1, $mine + array( '_mhmrentiva_status' => 'cancelled' ));
		$this->waiting(1, $mine + array( '_mhmrentiva_payment_status' => 'paid' ));
		$this->waiting(1, $mine + array( PayAtPickup::META => '' ));
		wp_trash_post($this->waiting(1, $mine)[0]);

		$this->assertSame('', $this->ask(array( $this->customer_email )));
	}

	public function test_its_own_first_attempt_is_not_counted(): void
	{
		$own = $this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));

		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, '', 1, array( $own[2] )));
	}

	/** The gateway was not reached, and the customer sends the same request again, one vehicle more. */
	public function test_sending_again_is_not_stopped_by_the_first_attempt(): void
	{
		$this->turn_on();
		add_filter('mhmrentiva_pickup_request_limits', static fn (): array => array( 'contact' => 1, 'ip' => 1, 'vehicles' => 10 ));
		$_SERVER['REMOTE_ADDR'] = $this->network() . '4';
		$this->choose($this->rental_data($this->site_vehicle));
		$this->classic(PayAtPickup::GATEWAY_ID, false);

		$this->assertFalse($this->classic_errors(PayAtPickup::GATEWAY_ID)->has_errors());
		$this->choose($this->rental_data($this->pickup_vehicle('Second Egea')));
		$this->assertFalse($this->classic_errors(PayAtPickup::GATEWAY_ID)->has_errors());
		$order = $this->classic(PayAtPickup::GATEWAY_ID);
		$this->assertSame('on-hold', $order->get_status());

		$this->choose($this->rental_data($this->pickup_vehicle('Third Egea')));
		$this->assertSame(array( self::WAIT ), $this->classic_errors(PayAtPickup::GATEWAY_ID)->get_error_messages());
	}

	public function test_eleven_vehicles_are_refused_with_their_own_message(): void
	{
		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, '', 10));
		$this->assertSame(self::TOO_MANY, $this->ask(array( $this->customer_email ), 0, '', 11));
	}

	public function test_zero_turns_a_limit_off(): void
	{
		$hash = RequestLimit::ip_hash($this->network() . '2');
		$this->waiting(12, array( '_mhmrentiva_customer_email' => $this->customer_email, PayAtPickup::IP_META => $hash ));
		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email ), 0, $hash));

		add_filter('mhmrentiva_pickup_request_limits', static fn (): array => array( 'contact' => 0, 'ip' => 0, 'vehicles' => 0 ));
		$this->assertSame('', $this->ask(array( $this->customer_email ), 0, $hash, 40));
	}

	public function test_a_broken_filter_leaves_the_shipped_limits(): void
	{
		$this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		add_filter('mhmrentiva_pickup_request_limits', '__return_false');

		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email )));
	}

	// --------------------------------------------- not answered in time

	public function test_requests_that_lapsed_this_week_count_with_the_waiting_ones(): void
	{
		$hash = RequestLimit::ip_hash($this->network() . '5');
		$mine = array( '_mhmrentiva_customer_email' => $this->customer_email );
		$this->waiting(3, $mine);
		$this->lapsed(1, $mine);
		$this->lapsed(3, $mine, 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS);
		$this->assertSame('', $this->ask(array( $this->customer_email )), 'Four; the three older than a week do not count.');

		$this->lapsed(1, $mine, 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS);
		$this->assertSame(self::LAPSED, $this->ask(array( $this->customer_email )));

		$this->waiting(6, array( PayAtPickup::IP_META => $hash ));
		$this->lapsed(3, array( PayAtPickup::IP_META => $hash ));
		$this->assertSame('', $this->ask(array( 'somebody-else@example.com' ), 0, $hash));
		$this->lapsed(1, array( PayAtPickup::IP_META => $hash ));
		$this->assertSame(self::LAPSED, $this->ask(array( 'somebody-else@example.com' ), 0, $hash));
	}

	/** The time of a lapse is stored in the site's own time. */
	public function test_the_week_is_the_same_in_every_time_zone(): void
	{
		foreach (array( -11, 14 ) as $offset) {
			$zone = static fn (): int => $offset;
			add_filter('pre_option_gmt_offset', $zone);
			$mail = $offset . '-' . $this->customer_email;
			$this->lapsed(5, array( '_mhmrentiva_customer_email' => $mail ), 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS);
			$this->assertSame('', $this->ask(array( $mail )), "UTC{$offset}");
			$this->lapsed(5, array( '_mhmrentiva_customer_email' => $mail ), 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS);
			$this->assertSame(self::LAPSED, $this->ask(array( $mail )), "UTC{$offset}");
			remove_filter('pre_option_gmt_offset', $zone);
		}
	}

	public function test_the_refusal_names_the_right_reason(): void
	{
		$this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->lapsed(2, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email )));

		$other = 'second-' . $this->customer_email;
		$this->waiting(1, array( '_mhmrentiva_customer_email' => $other ));
		$this->lapsed(4, array( '_mhmrentiva_customer_email' => $other ));
		$this->assertSame(self::LAPSED, $this->ask(array( $other )));

		$log = $this->latest_log();
		$this->assertStringContainsString('"limit": "contact"', $log);
		$this->assertStringContainsString('"count": 5', $log);
		$this->assertStringContainsString('"lapsed": 4', $log);
		$this->assertStringNotContainsString($other, $log);
	}

	public function test_a_request_refused_or_cancelled_by_someone_does_not_count(): void
	{
		$mine = array( '_mhmrentiva_customer_email' => $this->customer_email );
		$this->lapsed(4, $mine);
		$this->waiting(3, $mine + array( '_mhmrentiva_status' => 'cancelled' ));
		// Cancelled automatically for another reason, and one that is no request.
		$this->lapsed(2, $mine + array( '_mhmrentiva_auto_cancelled_reason' => 'Payment deadline expired' ));
		$this->lapsed(2, $mine + array( PayAtPickup::META => '' ));
		wp_trash_post($this->lapsed(1, $mine)[0]);

		$this->assertSame('', $this->ask(array( $this->customer_email )));
	}

	public function test_the_address_outlives_a_lapse_by_seven_days_only(): void
	{
		$hash = RequestLimit::ip_hash('8.8.8.8');
		list( $id ) = $this->request();
		$this->put($id, array( PayAtPickup::IP_META => $hash ));
		$this->let_lapse($id);
		$this->assertSame(1, RequestExpiry::sweep());
		$this->assertSame('cancelled', $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame($hash, $this->meta($id, PayAtPickup::IP_META));

		$stored = (int) $this->meta($id, '_mhmrentiva_auto_cancelled');
		$this->put($id, array( '_mhmrentiva_auto_cancelled' => (string) ( $stored - 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS ) ));
		RequestExpiry::sweep();
		$this->assertSame($hash, $this->meta($id, PayAtPickup::IP_META));

		$waiting = $this->waiting(1, array( PayAtPickup::IP_META => $hash ))[0];
		$this->put($id, array( '_mhmrentiva_auto_cancelled' => (string) ( $stored - 7 * DAY_IN_SECONDS - HOUR_IN_SECONDS ) ));
		RequestExpiry::sweep();
		$this->assertFalse(metadata_exists('post', $id, PayAtPickup::IP_META));
		$this->assertSame($hash, $this->meta($waiting, PayAtPickup::IP_META), 'It still waits.');
	}

	public function test_the_address_goes_at_once_when_answered_or_trashed(): void
	{
		$hash = array( PayAtPickup::IP_META => RequestLimit::ip_hash('8.8.8.8') );
		foreach (array( 'confirmed', 'cancelled' ) as $answer) {
			list( $id ) = $this->request($this->rental_data($this->pickup_vehicle('For ' . $answer)));
			$this->put($id, $hash);
			$this->assertTrue(Status::update_status($id, $answer));
			$this->assertFalse(metadata_exists('post', $id, PayAtPickup::IP_META), $answer);
		}

		$lapsed = $this->lapsed(1, $hash)[0];
		wp_trash_post($lapsed);
		$this->assertFalse(metadata_exists('post', $lapsed, PayAtPickup::IP_META));
	}

	public function test_a_reopened_request_counts_as_waiting_once(): void
	{
		$hash = RequestLimit::ip_hash('8.8.8.8');
		list( $id ) = $this->request();
		$this->put($id, array( PayAtPickup::IP_META => $hash, '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->let_lapse($id);
		RequestExpiry::sweep();
		$this->assertTrue(Status::update_status($id, Status::PENDING));
		$this->assertSame($hash, $this->meta($id, PayAtPickup::IP_META));

		$this->waiting(3, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertSame('', $this->ask(array( $this->customer_email )), 'Four, not five.');
		$this->waiting(1, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertSame(self::WAIT, $this->ask(array( $this->customer_email )));
	}

	// ------------------------------------------------------ where it stops

	public function test_the_classic_refusal_leaves_no_order(): void
	{
		$this->turn_on();
		$this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->choose($this->rental_data($this->site_vehicle, array( 'customer_email' => '' )));
		$errors = new \WP_Error();

		do_action('woocommerce_after_checkout_validation', array( 'payment_method' => PayAtPickup::GATEWAY_ID, 'billing_email' => $this->customer_email ), $errors);

		$this->assertSame(array( self::WAIT ), $errors->get_error_messages(), 'WC_Checkout creates no order while there is an error.');
	}

	public function test_a_card_checkout_is_not_asked(): void
	{
		$this->turn_on();
		$this->waiting(5, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->choose($this->rental_data($this->vendor_vehicle));

		$this->assertFalse($this->classic_errors('bacs')->has_errors());
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_store_api_refusal_leaves_no_booking(): void
	{
		$this->turn_on();
		add_filter('mhmrentiva_pickup_request_limits', static fn (): array => array( 'contact' => 1 ));
		$this->waiting(1, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$before = $this->all_bookings();
		$this->choose($this->rental_data($this->site_vehicle, array( 'customer_email' => '' )));

		$response = $this->store_api(PayAtPickup::GATEWAY_ID);

		$data = (array) $response->get_data();
		$this->assertSame(400, $response->get_status(), (string) wp_json_encode($data));
		$this->assertSame('mhmrentiva_booking_refused', $data['code'] ?? '');
		$this->assertSame(self::WAIT, $data['message'] ?? '');
		$this->assertSame($before, $this->all_bookings());
	}

	// ------------------------------------------------------------ record

	public function test_a_refusal_is_logged_without_contact_details_and_counted_for_seven_days(): void
	{
		$day = static fn (int $ago): string => gmdate('Y-m-d', time() - $ago * DAY_IN_SECONDS);
		update_option('mhmrentiva_pickup_request_refusals', array( $day(8) => 50, $day(6) => 2, $day(1) => 3 ), false);
		$hash = RequestLimit::ip_hash($this->network() . '3');
		$this->waiting(10, array( '_mhmrentiva_customer_email' => $this->customer_email, PayAtPickup::IP_META => $hash ));
		$this->assertSame(5, RequestLimit::refused_in_last_days());

		$this->ask(array( $this->customer_email ), 0, $hash);

		$this->assertSame(6, RequestLimit::refused_in_last_days());
		$this->assertSame(4, RequestLimit::refused_in_last_days(2));
		$this->assertArrayNotHasKey($day(8), get_option('mhmrentiva_pickup_request_refusals'));
		$autoload = $GLOBALS['wpdb']->get_var("SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'mhmrentiva_pickup_request_refusals'");
		$this->assertContains($autoload, array( 'off', 'no' ));

		$log = $this->latest_log();
		$this->assertStringContainsString('A rental request was refused', $log);
		$this->assertStringContainsString('"limit": "contact"', $log);
		$this->assertStringNotContainsString($this->customer_email, $log);
		$this->assertStringNotContainsString($hash, $log);
	}

	/** The site promises the visitor's address is stored only scrambled. */
	public function test_the_log_of_a_refusal_does_not_say_who_was_refused(): void
	{
		$user = self::factory()->user->create();
		wp_set_current_user($user);
		$kept   = $_SERVER;
		$ip     = $this->network() . '7';
		$agent  = 'RefusedBrowser/1.0';
		$_SERVER['REMOTE_ADDR']     = $ip;
		$_SERVER['HTTP_USER_AGENT'] = $agent;
		try {
			$this->waiting(10, array( '_mhmrentiva_customer_email' => $this->customer_email ));
			$this->ask(array( $this->customer_email ), $user);
			$refusal = $this->latest_log_id();
			AdvancedLogger::error('Some other entry');
			$other = $this->latest_log_id();
		} finally {
			$_SERVER = $kept;
		}

		$this->assertStringContainsString('A rental request was refused', get_post($refusal)->post_content);
		$this->assertStringNotContainsString($ip, get_post($refusal)->post_content);
		$this->assertStringNotContainsString('User ID', get_post($refusal)->post_content);
		$this->assertSame('0', (string) get_post($refusal)->post_author);
		foreach (array( 'user_id', 'ip_address', 'user_agent' ) as $key) {
			$this->assertSame('', get_post_meta($refusal, '_mhmrentiva_log_' . $key, true), $key);
		}

		// Every other entry still says who.
		$this->assertStringContainsString('IP Address: ' . $ip, get_post($other)->post_content);
		$this->assertSame((string) $user, (string) get_post($other)->post_author);
		$this->assertSame($ip, get_post_meta($other, '_mhmrentiva_log_ip_address', true));
		$this->assertSame($agent, get_post_meta($other, '_mhmrentiva_log_user_agent', true));
		$this->assertSame((string) $user, get_post_meta($other, '_mhmrentiva_log_user_id', true));
	}

	public function test_nothing_is_asked_with_the_mode_off(): void
	{
		$this->turn_off();
		add_filter('mhmrentiva_pickup_request_limits', function (): array {
			$this->fail('The brake was asked.');
		});
		$this->choose($this->rental_data($this->site_vehicle));
		$this->classic_errors('bacs');
		$this->classic('bacs');

		$this->assertCount(1, $this->all_bookings());
	}

	public function test_the_plugin_registers_it(): void
	{
		$this->assertStringContainsString('Pickup\RequestLimit::register()', (string) file_get_contents(dirname(__DIR__, 4) . '/src/Plugin.php'));
	}

	// ----------------------------------------------------------- fixtures

	/** @param list<string> $emails @param list<int> $ignore */
	private function ask(array $emails, int $user_id = 0, string $ip_hash = '', int $vehicles = 1, array $ignore = array()): string
	{
		return RequestLimit::refusal($emails, $user_id, $ip_hash, $vehicles, $ignore);
	}

	private function latest_log(): string
	{
		return (string) get_post($this->latest_log_id())->post_content;
	}

	private function latest_log_id(): int
	{
		$logs = get_posts(array( 'post_type' => 'mhmrentiva_app_log', 'post_status' => 'any', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC' ));

		return (int) $logs[0]->ID;
	}

	/** A public network no other test run used. */
	private function network(): string
	{
		return sprintf('%d.%d.%d.', wp_rand(20, 90), wp_rand(1, 250), wp_rand(1, 250));
	}

	/**
	 * Requests waiting for an answer.
	 *
	 * @param array<string, mixed> $meta
	 * @return list<int>
	 */
	private function waiting(int $count, array $meta): array
	{
		$ids = array();
		for ($i = 0; $i < $count; $i++) {
			$ids[] = (int) self::factory()->post->create(
				array(
					'post_type'   => 'mhmrentiva_booking',
					'post_status' => 'publish',
					'meta_input'  => $meta + array(
						PayAtPickup::META            => PayAtPickup::VALUE,
						'_mhmrentiva_status'         => 'pending',
						'_mhmrentiva_payment_status' => 'pending',
					),
				)
			);
		}

		return $ids;
	}

	/**
	 * Requests nobody answered in time, as RequestGate::lapse() leaves them.
	 *
	 * @param array<string, mixed> $meta
	 * @return list<int>
	 */
	private function lapsed(int $count, array $meta, int $ago = HOUR_IN_SECONDS): array
	{
		return $this->waiting(
			$count,
			$meta + array(
				'_mhmrentiva_status'                => 'cancelled',
				'_mhmrentiva_payment_status'        => 'cancelled',
				'_mhmrentiva_auto_cancelled'        => (string) ( current_time('timestamp') - $ago ),
				'_mhmrentiva_auto_cancelled_reason' => 'The request was not answered in time',
			)
		);
	}
}
