<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Emails\Notifications\ReminderScheduler;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Tests\Support\TransferRequestFixtures;
use WP_UnitTestCase;

/**
 * A passenger pays in the vehicle: no page and no e-mail of a transfer speaks
 * of a rental, its handover or its return.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupWords
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestPages
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney
 */
final class TransferRequestWordsTest extends WP_UnitTestCase
{
	use TransferRequestFixtures;

	/** Words of a rental. "Pickup" alone is where a transfer starts. */
	private const RENTAL_WORDS = '/\brent(al|als|ed|ing)?\b|at pickup|pick up the vehicle|picking up|hand(ed)? over|\breturn(s|ed)?\b|licen[cs]e|one day|per day|\bdays?\b(?! of your journey)(?<!on its own day)/i';

	/** @var list<array{to: string, subject: string, body: string}> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_transfer_requests();
		CheckoutJourney::register();
		RequestPages::register();
		BookingNotifications::register();
		RequestOrder::register();
		RequestMails::register();
		foreach (array( 'billing', 'shipping' ) as $form) {
			if (false === has_action('woocommerce_checkout_' . $form, array( WC()->checkout(), 'checkout_form_' . $form ))) {
				add_action('woocommerce_checkout_' . $form, array( WC()->checkout(), 'checkout_form_' . $form ));
			}
		}
		add_filter('pre_option_date_format', static fn (): string => 'd/m/Y');
		add_filter('pre_option_time_format', static fn (): string => 'H:i');
		add_filter(
			'pre_wp_mail',
			function ($sent, array $mail): bool {
				$this->mails[] = array( 'to' => implode(',', (array) $mail['to']), 'subject' => (string) $mail['subject'], 'body' => (string) $mail['message'] );

				return true;
			},
			10,
			2
		);
	}

	public function tearDown(): void
	{
		RentalMoneyLabels::close_all();
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function text(string $html): string
	{
		$html = (string) preg_replace('#<(script|style|noscript)\b.*?</\1>#s', ' ', $html);
		$text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES);

		return trim( (string) preg_replace(array( '/\s+/u', '/\$ (?=\d)/', '/ \./' ), array( ' ', '$', '.' ), $text));
	}

	private function assert_speaks_of_a_transfer(string $text, string $where): void
	{
		$this->assertNotSame('', $text, $where);
		// WooCommerce's own link, and its product: the add-on names a transfer's line.
		$text = str_replace(array( 'Return to Cart', 'Vehicle Rental Booking' ), '', $text);
		preg_match_all(self::RENTAL_WORDS, $text, $found, PREG_OFFSET_CAPTURE);
		$said = array_map(static fn (array $hit): string => substr($text, max(0, $hit[1] - 40), 90), $found[0]);
		$this->assertSame(array(), $said, $where);
	}

	private function checkout(): string
	{
		add_filter('woocommerce_is_checkout', '__return_true');
		ob_start();
		wc_get_template('checkout/form-checkout.php', array( 'checkout' => WC()->checkout() ));
		$html = (string) ob_get_clean();
		remove_filter('woocommerce_is_checkout', '__return_true');

		return $html;
	}

	/** @param int $order_id For bookings that no longer name their order. */
	private function received(int $booking_id, int $order_id = 0): string
	{
		add_filter('woocommerce_is_order_received_page', '__return_true');
		ob_start();
		wc_get_template('checkout/thankyou.php', array( 'order' => $order_id > 0 ? $this->stored_order($order_id) : $this->order_of($booking_id) ));
		$html = (string) ob_get_clean();
		remove_filter('woocommerce_is_order_received_page', '__return_true');

		return $html;
	}

	/** @return list<array{to: string, subject: string, body: string}> */
	private function told(callable $do): array
	{
		$this->mails = array();
		$do();

		return array_values(array_filter($this->mails, fn (array $mail): bool => $this->customer_email === $mail['to'] && ! str_starts_with($mail['subject'], 'Welcome')));
	}

	// ------------------------------------------------------------ pages

	public function test_the_request_step_is_about_the_journey(): void
	{
		$this->transfers_on();
		$this->choose($this->transfer_data($this->site_vehicle));
		$text = $this->text($this->checkout());

		foreach (array(
			'Step 1 · Done Transfer and extras',
			'Taksim Square → Kadikoy Pier',
			'12/05/2031 12:00 · Fiat Egea · 2 passengers',
			'Payment in the vehicle',
			'You pay the whole $50.00 in the vehicle on the day of your journey.',
			'the vehicle is held for you for 24 hours',
			'To pay in the vehicle',
			'Send transfer request',
		) as $said) {
			$this->assertStringContainsString($said, $text);
		}
		$this->assert_speaks_of_a_transfer($text, 'the request step');
	}

	public function test_the_page_after_it_names_route_times_vehicle_and_passengers(): void
	{
		list( $id ) = $this->transfer_request();
		$text       = $this->text($this->received($id));

		foreach (array(
			'We have received your request',
			'Request no #' . mhmrentiva_get_display_id($id),
			'Pickup 12/05/2031 12:00 · Taksim Square',
			'Arrival 12/05/2031 12:40 (estimated) · Kadikoy Pier',
			'Vehicle Fiat Egea',
			'Passengers 2 people',
			'To pay in the vehicle $50.00',
			'You will have our answer by ' . PickupView::deadline_text($id),
		) as $said) {
			$this->assertStringContainsString($said, $text);
		}
		$this->assert_speaks_of_a_transfer($text, 'the page after it');
	}

	public function test_two_transfers_are_counted_as_transfers(): void
	{
		$this->transfers_on();
		$this->choose($this->transfer_data($this->site_vehicle));
		$this->choose($this->transfer_data($this->pickup_vehicle('Vito')));
		$text = $this->text($this->checkout());
		$this->assertStringContainsString('Total, 2 transfers', $text);
		$this->assertStringContainsString('approve each transfer separately', $text);
		$this->assert_speaks_of_a_transfer($text, 'the request step');
		WC()->cart->empty_cart();

		$ids  = $this->transfer_request($this->transfer_data($this->pickup_vehicle('Clio')), $this->transfer_data($this->pickup_vehicle('Megane')));
		$text = $this->text($this->received($ids[0]));
		$this->assertStringContainsString('The vehicles for your 2 transfers are held for you', $text);
		$this->assertStringContainsString('To pay in the vehicle, 2 transfers $100.00', $text);
		$this->assert_speaks_of_a_transfer($text, 'the page after it');
	}

	/** WooCommerce's own sentence for it is "Your order has been received". */
	public function test_the_page_of_a_cancelled_request_says_so(): void
	{
		$one = $this->transfer_request();
		$two = $this->transfer_request($this->transfer_data($this->pickup_vehicle('Clio')), $this->transfer_data($this->pickup_vehicle('Megane')));
		foreach (array( 'This booking has been cancelled.' => $one, 'These bookings have been cancelled.' => $two ) as $said => $ids) {
			$order_id = $this->order_of($ids[0])->get_id();
			$this->stored_order($order_id)->update_status('cancelled');
			$this->assertSame(Status::CANCELLED, $this->meta($ids[0], '_mhmrentiva_status'), 'Fixture.');
			$this->assertSame('cancelled', $this->stored_order($order_id)->get_status(), 'Fixture.');
			$text = $this->text($this->received($ids[0], $order_id));
			$this->assertStringContainsString($said, $text);
			$this->assertStringNotContainsString('has been received', $text);
		}
	}

	public function test_a_request_of_both_kinds_names_neither_as_the_whole(): void
	{
		$this->mode_on();
		$this->transfers_on();
		$this->choose($this->rental_data($this->site_vehicle));
		$this->choose($this->transfer_data($this->pickup_vehicle('Vito')));
		$text = $this->text($this->checkout());
		foreach (array( 'Total, 2 bookings', 'in the vehicle or when you pick up the vehicle', 'approve each booking separately', 'Payment later' ) as $said) {
			$this->assertStringContainsString($said, $text);
		}
		WC()->cart->empty_cart();

		$ids  = $this->transfer_request($this->rental_data($this->pickup_vehicle('Clio')), $this->transfer_data($this->pickup_vehicle('Megane')));
		$text = $this->text($this->received($ids[0]));
		$this->assertStringContainsString('To pay later, 2 bookings $250.00', $text);
		$this->assertStringContainsString('Due at pickup $200.00', $text);
		$this->assertStringContainsString('To pay in the vehicle $50.00', $text);
		$this->assertStringContainsString('Return', $text, 'The rental keeps its own rows.');
		$this->assertSame(PickupWords::MIXED, PickupWords::of_bookings($ids));
	}

	/** "Pickup" is one word here and two in Turkish: a passenger is not handed a vehicle. */
	public function test_the_turkish_pages_and_mails_speak_of_a_transfer(): void
	{
		// The suite has no Turkish pack of WordPress; the plugin brings its own words.
		$switcher  = $GLOBALS['wp_locale_switcher'];
		$languages = new \ReflectionProperty($switcher, 'available_languages');
		$installed = (array) $languages->getValue($switcher);
		$languages->setValue($switcher, array_merge($installed, array( 'tr_TR' )));
		$this->assertTrue(switch_to_locale('tr_TR'), 'Fixture: Turkish.');
		try {
			$customer = self::factory()->user->create(array( 'role' => 'customer', 'user_email' => $this->customer_email ));
			wp_set_current_user($customer);
			$this->transfers_on();
			$this->choose($this->transfer_data($this->site_vehicle));
			$said = array( 'the request step' => $this->checkout() );
			WC()->cart->empty_cart();
			$ids   = array();
			$mails = $this->told(function () use (&$ids): void {
				$ids = $this->transfer_request();
			});
			$this->put($ids[0], array( '_mhmrentiva_customer_user_id' => $customer ));
			$order = $this->order_of($ids[0]);
			$order->set_customer_id($customer);
			$order->save();

			$said['the page after it'] = $this->received($ids[0]);
			$said['the account list']  = AccountRenderer::render_bookings();
			$said['the account page']  = AccountRenderer::render_booking_detail($ids[0]);
			$mails                     = array_merge($mails, $this->told(static fn () => Status::update_status($ids[0], Status::CONFIRMED, 0)));
			$mails                     = array_merge($mails, $this->told(static fn () => ReminderScheduler::send_reminder($ids[0])));
			foreach ($mails as $mail) {
				$said[ $mail['subject'] ] = $mail['subject'] . ' ' . preg_replace('#<head\b.*?</head>#s', '', $mail['body']);
			}
		} finally {
			while (is_locale_switched()) {
				restore_previous_locale();
			}
			$languages->setValue($switcher, $installed);
		}

		$this->assertCount(7, $said);
		foreach ($said as $where => $html) {
			// The booking product's own name; Pro calls the line of a transfer by its route.
			$text = str_replace('Araç kiralama rezervasyonu', '', $this->text($html));
			preg_match_all('/teslim|\biade|kirala|ehliyet|dönüş/iu', $text, $found, PREG_OFFSET_CAPTURE);
			$this->assertSame(array(), array_map(static fn (array $hit): string => substr($text, max(0, $hit[1] - 40), 90), $found[0]), $where);
		}
		foreach (array( 'the request step', 'the page after it', 'the account page' ) as $where) {
			$this->assertStringContainsString('Alınış', $this->text($said[ $where ]), $where);
			$this->assertStringContainsString('Araçta öde', $this->text($said[ $where ]), $where);
		}
	}

	// ---------------------------------------------------- what an add-on adds

	public function test_an_add_on_adds_facts_and_a_broken_one_changes_nothing(): void
	{
		$rows = static function (array $rows, int $booking_id): array {
			$rows['passengers']['value'] .= ', 1 bag <b>of ' . $booking_id . '</b>';
			$rows['empty']                = array( 'label' => 'Flight', 'value' => ' ' );

			return $rows;
		};
		add_filter('mhmrentiva_request_received_rows', $rows, 10, 2);
		add_filter('mhmrentiva_request_summary_facts', static fn (array $facts): array => $facts + array( 'luggage' => '1 bag', 'none' => '' ));
		list( $id ) = $this->transfer_request();
		$html       = $this->received($id);
		$this->assertStringContainsString('2 people, 1 bag &lt;b&gt;of ' . $id, $html);
		$this->assertStringNotContainsString('Flight', $html);

		$this->transfers_on();
		$this->choose($this->transfer_data($this->pickup_vehicle('Vito')));
		$this->assertStringContainsString('· 2 passengers · 1 bag', $this->text($this->checkout()));

		foreach (array( null, 'text', array( 'number' => array() ), array( array( 'label' => 'A', 'value' => array() ) ) ) as $answer) {
			$broken = static fn () => $answer;
			add_filter('mhmrentiva_request_received_rows', $broken, 20);
			add_filter('mhmrentiva_request_summary_facts', $broken, 20);
			$this->assertStringContainsString('Passengers 2 people', $this->text($this->received($id)));
			$this->assertStringContainsString('2 passengers', $this->text($this->checkout()));
			remove_filter('mhmrentiva_request_received_rows', $broken, 20);
			remove_filter('mhmrentiva_request_summary_facts', $broken, 20);
		}
	}

	// ----------------------------------------------------------- e-mails

	public function test_every_mail_of_a_request_is_about_the_transfer(): void
	{
		$ids   = array();
		$mails = array(
			'received' => $this->told(function () use (&$ids): void {
				$ids = $this->transfer_request();
			}),
		);
		$waiting = array_values(array_filter($this->mails, fn (array $mail): bool => $this->customer_email !== $mail['to']));
		$this->assertStringContainsString(PickupView::due_text($ids[0]) . ' is paid in the vehicle.', $this->text($waiting[0]['body']));

		$mails['approved'] = $this->told(static fn () => Status::update_status($ids[0], Status::CONFIRMED, 0));
		$mails['reminder'] = $this->told(static fn () => ReminderScheduler::send_reminder($ids[0]));
		list( $declined )  = $this->transfer_request($this->transfer_data($this->pickup_vehicle('Vito')));
		$mails['declined'] = $this->told(static fn () => CancellationHandler::cancel_booking($declined, 0, 'Full', true, false, 'admin_deposit'));

		foreach ($mails as $name => $sent) {
			$this->assertCount(1, $sent, $name);
			$body = $this->text( (string) preg_replace('#<head\b.*?</head>#s', '', $sent[0]['body']));
			$this->assertStringNotContainsString('{', $body, $name);
			$this->assert_speaks_of_a_transfer($sent[0]['subject'] . ' ' . $body, $name);
		}
		$this->assertStringStartsWith('We received your transfer request (#', $mails['received'][0]['subject']);
		$this->assertStringStartsWith('We could not approve your transfer request (#', $mails['declined'][0]['subject']);
		$this->assertStringContainsString('You pay the whole amount in the vehicle on the day of your journey.', $this->text($mails['approved'][0]['body']));
		foreach (array( 'received', 'approved', 'declined' ) as $name) {
			$this->assertStringContainsString('Taksim Square → Kadikoy Pier', $this->text($mails[ $name ][0]['body']), $name);
		}
	}

	// -------------------------------------------- My Account and the office

	public function test_my_account_says_where_it_is_paid(): void
	{
		$customer = self::factory()->user->create(array( 'role' => 'customer', 'user_email' => $this->customer_email ));
		wp_set_current_user($customer);
		list( $id ) = $this->transfer_request();
		$this->put($id, array( '_mhmrentiva_customer_user_id' => $customer ));
		$order = $this->order_of($id);
		$order->set_customer_id($customer);
		$order->save();

		$this->assertSame('To pay in the vehicle', AccountDashboardView::next_card($id)['payment']['label']);
		foreach (array( 'list' => AccountRenderer::render_bookings(), 'detail' => AccountRenderer::render_booking_detail($id), 'history' => AccountRenderer::render_payment_history() ) as $name => $html) {
			$text = $this->text($html);
			$this->assertStringContainsStringIgnoringCase('to pay in the vehicle', $text, $name);
			$this->assertDoesNotMatchRegularExpression('/at pickup|\brental\b/i', $text, $name);
		}
	}

	public function test_the_payment_box_speaks_of_the_passenger(): void
	{
		list( $id ) = $this->transfer_request();
		$this->as_administrator();
		$box = function () use ($id): string {
			ob_start();
			BookingDepositMetaBox::render_deposit_management(get_post($id));

			return $this->text( (string) ob_get_clean());
		};

		$text = $box();
		$this->assertStringContainsString('Payment Type Pay in the vehicle', $text);
		$this->assertStringContainsString('To collect in the vehicle $50.00', $text);
		$this->assertStringNotContainsStringIgnoringCase('at pickup', $text);

		Status::update_status($id, Status::CONFIRMED);
		$this->assertStringContainsString('Take $50.00 from the passenger in the vehicle', $box());
		PickupPayment::mark_by_hand($id);
		$this->assertStringNotContainsStringIgnoringCase('hand over', $box());
	}

	public function test_a_rental_keeps_every_word_it_had(): void
	{
		$this->transfers_on();
		list( $id ) = $this->request($this->rental_data($this->site_vehicle));
		$text       = $this->text($this->received($id));

		$this->assertStringContainsString('Due at pickup $200.00', $text);
		$this->assertStringContainsString('Return ', $text);
		$this->assertStringNotContainsStringIgnoringCase('transfer', $text);
		$this->assertStringNotContainsString('in the vehicle', $text);
	}
}
