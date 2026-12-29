<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * The page a customer lands on after sending a rental request, and what it says
 * when it is opened again after the answer. WooCommerce's own template.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestPages
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney::render_thankyou
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels
 */
final class RequestReceivedTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private const RECORDED = 'Total recorded on the order:';

	private int $second_vehicle;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->second_vehicle = $this->pickup_vehicle('Renault Clio');
		CheckoutJourney::register();
		RequestPages::register();
		add_filter('pre_option_timezone_string', static fn (): string => 'Europe/Istanbul');
		add_filter('pre_option_date_format', static fn (): string => 'd/m/Y');
		add_filter('pre_option_time_format', static fn (): string => 'H:i');
	}

	public function tearDown(): void
	{
		RentalMoneyLabels::close_all();
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @return array{0: int, 1: int} */
	private function pair(): array
	{
		list( $a, $b ) = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->second_vehicle, array( 'total_price' => 300.0 )));

		return array( $a, $b );
	}

	private function html(\WC_Order $order): string
	{
		add_filter('woocommerce_is_order_received_page', '__return_true');
		ob_start();
		wc_get_template('checkout/thankyou.php', array( 'order' => wc_get_order($order->get_id()) ));
		$html = (string) ob_get_clean();
		remove_filter('woocommerce_is_order_received_page', '__return_true');

		return $html;
	}

	private function text(string $html): string
	{
		$text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES);

		// Tags stand inside an amount and before a full stop, too.
		return trim( (string) preg_replace(array( '/\s+/u', '/\$ (?=\d)/', '/ \./' ), array( ' ', '$', '.' ), $text));
	}

	private function page(int $booking_id): string
	{
		return $this->text($this->html($this->order_of($booking_id)));
	}

	private function money(float $amount): string
	{
		return $this->text(wc_price($amount));
	}

	private function deadline(int $booking_id, string $utc): void
	{
		$this->put($booking_id, array( '_mhmrentiva_payment_deadline' => $utc ));
	}

	private function approve(int $booking_id): void
	{
		$this->assertTrue(Status::update_status($booking_id, Status::CONFIRMED), 'Fixture: approved.');
	}

	private function collect(int $booking_id): void
	{
		$this->assertTrue(PickupPayment::mark_by_hand($booking_id)['ok'], 'Fixture: paid at pickup.');
	}

	/** Staff priced the booking anew; the order keeps its old total. */
	private function reprice(int $booking_id, float $total): void
	{
		PickupPayment::keep_price_base($booking_id);
		$this->put($booking_id, array( '_mhmrentiva_total_price' => (string) $total ));
		$this->assertSame($this->money($total), $this->text(PickupView::due_text($booking_id)), 'Fixture: the new debt.');
	}

	/** The one element that follows this class name, as text. */
	private function part(string $html, string $class): string
	{
		$this->assertSame(1, preg_match('#<(\w+)[^>]*class="[^"]*' . preg_quote($class, '#') . '[^"]*"[^>]*>(.*?)</\1>#s', $html, $m), $class . ' is on the page.');

		return $this->text($m[2]);
	}

	private function order_table_total(string $html): string
	{
		$this->assertSame(1, preg_match_all('#<tr>\s*<th scope="row">([^<]*(?:Total|Due|Paid|recorded)[^<]*)</th>\s*<td[^>]*>(.*?)</td>#s', $html, $m, PREG_SET_ORDER) >= 1 ? 1 : 0, 'The order table names its total.');
		$last = end($m);

		return $this->text($last[1] . ' ' . $last[2]);
	}

	public function test_the_page_names_number_vehicle_dates_place_amount_and_deadline(): void
	{
		list( $id ) = $this->request();
		$this->deadline($id, '2031-05-10 21:30:00');

		$html = $this->html($this->order_of($id));
		$text = $this->text($html);

		$this->assertStringContainsString('We have received your request', $text);
		$this->assertStringContainsString('The vehicle is held for you until your request is answered. You will have our answer by 11/05/2031 00:30. When it is approved, we send you an e-mail and your booking is confirmed.', $text);
		$this->assertStringContainsString('<strong>11/05/2031 00:30</strong>', $html);
		$this->assertStringContainsString('Request no #' . mhmrentiva_get_display_id($id), $text);
		$this->assertStringContainsString('Vehicle Fiat Egea', $text);
		$this->assertMatchesRegularExpression('#Pickup 12/05/2031 10:00#', $text);
		$this->assertMatchesRegularExpression('#Return 14/05/2031 10:00#', $text);
		$this->assertStringContainsString('Due at pickup ' . $this->money(200), $text);
		$this->assertStringContainsString('There is nothing to pay now. If the request is not approved in this time, it is cancelled by itself and we let you know.', $text);
		$this->assertStringContainsString('Step 2 · Done Your details', $text);
		$this->assertStringContainsString('Step 3 · Done Request received', $text);
		$this->assertStringNotContainsString('Your booking is received', $text);
		$this->assertStringNotContainsString('Answer by', $text);
		$this->assertStringContainsString('woocommerce-order-details', $html, 'Other plugins write under the order table.');
	}

	public function test_the_place_of_the_vehicle_stands_beside_the_time(): void
	{
		list( $id ) = $this->request();
		$with       = RequestPages::received($this->order_of($id));
		$this->assertSame('12/05/2031 10:00', $with['vehicles'][0]['rows'][2]['value'], 'No place is known.');
		$this->assertSame('12/05/2031 10:00 · Antalya Airport', RequestPages::moment_and_place( (int) strtotime('2031-05-12 07:00:00 UTC'), 'Antalya Airport'));
	}

	public function test_two_vehicles_have_a_card_each_and_one_total(): void
	{
		list( $a, $b ) = $this->pair();
		$this->deadline($a, '2031-05-10 21:30:00');
		$this->deadline($b, '2031-05-10 21:30:00');

		$html = $this->html($this->order_of($a));
		$text = $this->text($html);

		$this->assertSame(2, substr_count($html, 'class="rvs-received__card"'));
		$this->assertStringContainsString('The 2 vehicles are held for you until your request is answered. You will have our answer by 11/05/2031 00:30. We send a separate e-mail for each vehicle we approve.', $text);
		$this->assertStringContainsString('Due at pickup, 2 vehicles ' . $this->money(500), $text);
		$this->assertStringContainsString('Due at pickup ' . $this->money(200), $text);
		$this->assertStringContainsString('Due at pickup ' . $this->money(300), $text);
		$this->assertStringContainsString('A vehicle that is not approved in this time is cancelled by itself and we let you know.', $text);
		$this->assertStringNotContainsString('Answer by', $text);
		$this->assertStringContainsString('Due at pickup: ' . $this->money(500), $this->order_table_total($html));
	}

	public function test_two_vehicles_of_one_name_are_told_apart(): void
	{
		$twin          = $this->pickup_vehicle();
		list( $a, $b ) = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($twin));

		$titles = array_column(RequestPages::received($this->order_of($a))['vehicles'], 'title');

		$this->assertSame(array( 'Fiat Egea #' . $a, 'Fiat Egea #' . $b ), $titles);
	}

	public function test_deadlines_that_differ_are_said_per_vehicle(): void
	{
		list( $a, $b ) = $this->pair();
		$this->deadline($a, '2031-05-10 21:30:00');
		$this->deadline($b, '2031-05-11 21:30:00');

		$text = $this->page($a);

		$this->assertStringContainsString('The 2 vehicles are held for you until your request is answered. We send a separate e-mail', $text);
		$this->assertStringNotContainsString('You will have our answer by', $text);
		$this->assertStringContainsString('Answer by 11/05/2031 00:30', $text);
		$this->assertStringContainsString('Answer by 12/05/2031 00:30', $text);
	}

	public function test_the_link_to_my_bookings_is_for_the_signed_in_customer(): void
	{
		$account = self::factory()->post->create(array( 'post_type' => 'page', 'post_status' => 'publish' ));
		update_option('woocommerce_myaccount_page_id', $account);
		list( $id ) = $this->request();
		$order      = $this->order_of($id);
		$this->assertStringNotContainsString('See my bookings', $this->page($id), 'A guest.');

		$owner = self::factory()->user->create(array( 'role' => 'customer' ));
		$order->set_customer_id($owner);
		$order->save();
		wp_set_current_user($owner);
		$this->assertStringContainsString('See my bookings', $this->page($id));

		wp_update_post(array( 'ID' => $account, 'post_status' => 'draft' ));
		$this->assertStringNotContainsString('See my bookings', $this->page($id), 'My Account is a draft.');
		wp_update_post(array( 'ID' => $account, 'post_status' => 'publish' ));

		wp_set_current_user(self::factory()->user->create(array( 'role' => 'customer' )));
		$this->assertStringNotContainsString('See my bookings', $this->page($id), 'Somebody else.');
	}

	public function test_after_the_answer_the_page_no_longer_says_it_waits(): void
	{
		list( $approved ) = $this->request();
		$this->approve($approved);
		$text = $this->page($approved);
		$this->assertStringNotContainsString('We have received your request', $text);
		$this->assertStringContainsString('Your booking is received', $text);
		$this->assertStringNotContainsString('Details and payment', $text, 'Nothing was paid on the way.');

		list( $rejected ) = $this->request($this->rental_data($this->pickup_vehicle('Rejected')));
		$order            = $this->order_of($rejected);
		$this->assertTrue(Status::update_status($rejected, Status::CANCELLED));
		$text = $this->text($this->html($order));
		$this->assertStringNotContainsString('We have received your request', $text);
		$this->assertStringNotContainsString('Your booking is received', $text);
		$this->assertStringContainsString('This booking has been cancelled.', $text);
		$this->assertStringNotContainsString('Due at pickup', $text);

		list( $lapsed ) = $this->request($this->rental_data($this->pickup_vehicle('Lapsed')));
		$order          = $this->order_of($lapsed);
		$this->let_lapse($lapsed);
		AutoCancel::run();
		$this->assertSame(Status::CANCELLED, $this->meta($lapsed, '_mhmrentiva_status'), 'Fixture: nobody answered.');
		$text = $this->text($this->html($order));
		$this->assertStringNotContainsString('We have received your request', $text);
		$this->assertStringNotContainsString('Due at pickup', $text);

		list( $a ) = $this->pair_again();
		$this->approve($a);
		$text = $this->page($a);
		$this->assertStringNotContainsString('We have received your request', $text, 'One of two was approved.');
		$this->assertStringContainsString('Your bookings are received', $text);
	}

	/** @return array{0: int, 1: int} */
	private function pair_again(): array
	{
		list( $a, $b ) = $this->request($this->rental_data($this->pickup_vehicle('Third')), $this->rental_data($this->pickup_vehicle('Fourth')));

		return array( $a, $b );
	}

	public function test_each_vehicle_shows_its_own_payment_after_the_answer(): void
	{
		list( $a, $b ) = $this->pair();
		$this->approve($a);
		$this->approve($b);
		$this->collect($a);

		$html  = $this->html($this->order_of($a));
		$cards = array_slice(explode('<div class="rvs-journey__summary">', $html), 1);
		$this->assertCount(2, $cards);
		$cards[1] = explode('woocommerce-order-overview', $cards[1])[0];
		$this->assertStringContainsString('Paid ' . $this->money(200), $this->text($cards[0]));
		$this->assertStringNotContainsString('Due at pickup', $this->text($cards[0]));
		$this->assertStringContainsString('Due at pickup ' . $this->money(300), $this->text($cards[1]));
		$this->assertStringNotContainsString('Paid', $this->text($cards[1]));
		$this->assertStringContainsString(self::RECORDED . ' ' . $this->money(500), $this->part($html, 'woocommerce-order-overview__total'));
		$this->assertStringContainsString(self::RECORDED . ' ' . $this->money(500), $this->order_table_total($html));

		$this->collect($b);
		$html = $this->html($this->order_of($a));
		$this->assertStringContainsString('Paid: ' . $this->money(500), $this->part($html, 'woocommerce-order-overview__total'));
		$this->assertStringContainsString('Paid: ' . $this->money(500), $this->order_table_total($html));
		$this->assertStringNotContainsString('Due at pickup', $this->text($html));
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function no_money_line(): array
	{
		return array(
			'cancelled with the money' => array( 'cancelled', 'paid' ),
			'cancelled'                => array( 'cancelled', 'cancelled' ),
			'given back'               => array( 'confirmed', 'refunded' ),
		);
	}

	/** @dataProvider no_money_line */
	public function test_a_closed_vehicle_shows_neither_a_debt_nor_paid(string $status, string $payment): void
	{
		list( $a, $b ) = $this->pair();
		$this->put($a, array( '_mhmrentiva_status' => $status, '_mhmrentiva_payment_status' => $payment ));

		$html = $this->html($this->order_of($a));
		$card = $this->text(explode('<div class="rvs-journey__summary">', $html)[1]);

		$this->assertStringContainsString('Fiat Egea', $card);
		$this->assertStringNotContainsString('Due at pickup', $card);
		$this->assertStringNotContainsString('Paid', $card);
		$this->assertStringContainsString('Due at pickup ' . $this->money(300), $this->text($html), 'The other one still owes.');
	}

	public function test_the_total_follows_a_request_that_was_priced_anew(): void
	{
		list( $id ) = $this->request();
		$this->reprice($id, 240);
		foreach (array( 'waiting', 'approved' ) as $when) {
			if ('approved' === $when) {
				$this->approve($id);
			}
			$html = $this->html($this->order_of($id));
			$text = $this->text($html);

			preg_match_all('/Due at pickup:?\s*(\S+)/u', $text, $m);
			$this->assertSame(array( $this->money(240) ), array_values(array_unique($m[1])), $when);
			$this->assertStringContainsString(self::RECORDED . ' ' . $this->money(200), $this->part($html, 'woocommerce-order-overview__total'), $when);
			$this->assertStringContainsString(self::RECORDED . ' ' . $this->money(200), $this->order_table_total($html), $when);
		}

		list( $a, $b ) = $this->pair_again();
		$this->reprice($b, 240);
		$this->assertTrue(Status::update_status($a, Status::CANCELLED), 'Fixture: rejected.');
		$text = $this->page($b);
		preg_match_all('/Due at pickup:?\s*(\S+)/u', $text, $m);
		$this->assertSame(array( $this->money(240) ), array_values(array_unique($m[1])));
		$this->assertStringContainsString(self::RECORDED . ' ' . $this->money(200), $text);
	}

	public function test_a_failed_order_of_a_request_offers_no_payment(): void
	{
		list( $id ) = $this->request();
		$this->order_of($id)->update_status('failed');
		$order = $this->order_of($id);
		$this->assertTrue($order->has_status('failed'), 'Fixture.');
		$this->assertSame(PickupView::WAITING, PickupView::state($id), 'Fixture: the request still waits.');

		// While that page is drawn, another failed order still is one.
		$other = wc_create_order();
		$other->update_status('failed');
		$seen = array();
		add_filter(
			'woocommerce_thankyou_order_received_text',
			static function ($text) use ($other, $order, &$seen) {
				$seen = array( $order->has_status('failed'), $other->has_status('failed') );

				return $text;
			}
		);

		$html = $this->html($order);
		$this->assertSame(array( false, true ), $seen);
		$this->assertStringContainsString('We have received your request', $html);
		$this->assertStringNotContainsString('woocommerce-thankyou-order-failed', $html);
		$this->assertStringNotContainsString($order->get_checkout_payment_url(), html_entity_decode($html));
		$this->assertTrue($order->has_status('failed'), 'Only the template was answered differently.');

		$this->approve($id);
		$html = $this->html($this->order_of($id));
		$this->assertStringNotContainsString('woocommerce-thankyou-order-failed', $html);
		$this->assertStringContainsString('Your booking is received', $html);
		$this->assertStringContainsString('Due at pickup: ' . $this->money(200), $this->text($html));
	}

	public function test_another_payment_method_keeps_todays_page(): void
	{
		list( $id ) = $this->transfer();
		$order      = $this->order_of($id);
		$this->assertNull(RequestPages::received($order));
		$html = $this->html($order);
		$this->assertStringContainsString('Your booking is received', $html);
		$this->assertStringContainsString('Details and payment', $html);
		$this->assertStringContainsString('To send:', $html);

		$order->update_status('failed');
		$this->assertStringContainsString('woocommerce-thankyou-order-failed', $this->html($order), 'A failed payment is tried again.');
	}
}
