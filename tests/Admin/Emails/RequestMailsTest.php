<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Emails\Core\EmailTemplates;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * What the customer of a rental request, and the business, are told by e-mail.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestMails
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupView
 */
final class RequestMailsTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private const RECEIVED = 'We received your rental request (#';
	private const APPROVED = 'Your booking is confirmed (#';
	private const DECLINED = 'We could not approve your rental request (#';

	/** @var list<array{to: string, subject: string, body: string}> */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		BookingNotifications::register();
		RequestOrder::register();
		RequestMails::register();
		add_filter(
			'pre_wp_mail',
			function ($sent, array $mail): bool {
				$this->mails[] = array(
					'to'      => implode(',', (array) $mail['to']),
					'subject' => (string) $mail['subject'],
					'body'    => (string) $mail['message'],
				);

				return true;
			},
			10,
			2
		);
	}

	public function tearDown(): void
	{
		foreach (array( 'received', 'approved', 'declined' ) as $event) {
			foreach (array( 'enabled', 'subject', 'body' ) as $part) {
				delete_option('mhmrentiva_request_' . $event . '_' . $part);
			}
		}
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @return list<array{to: string, subject: string, body: string}> The e-mails to the customer while $do runs, the welcome left out. */
	private function told(callable $do): array
	{
		$this->mails = array();
		$do();

		return $this->to_customer();
	}

	/** @return list<array{to: string, subject: string, body: string}> */
	private function to_customer(): array
	{
		return array_values(
			array_filter(
				$this->mails,
				fn (array $mail): bool => $this->customer_email === $mail['to'] && ! str_starts_with($mail['subject'], 'Welcome')
			)
		);
	}

	/** @return list<array{to: string, subject: string, body: string}> */
	private function to_business(): array
	{
		return array_values(array_filter($this->mails, fn (array $mail): bool => $this->customer_email !== $mail['to']));
	}

	/** @param list<array{to: string, subject: string, body: string}> $mails */
	private function assert_only(string $subject, array $mails): string
	{
		$this->assertCount(1, $mails, implode(' | ', array_column($mails, 'subject')));
		$this->assertStringStartsWith($subject, $mails[0]['subject']);

		return $mails[0]['body'];
	}

	private function set(int $id, string $status): void
	{
		$this->assertTrue(Status::update_status($id, $status, 0));
	}

	private function cancel(int $id, string $surface = 'admin_deposit'): void
	{
		$done = CancellationHandler::cancel_booking($id, 0, 'Changed plans', true, false, $surface);
		$this->assertIsArray($done, is_wp_error($done) ? $done->get_error_message() : '');
	}

	public function test_each_event_of_a_request_sends_one_customer_mail(): void
	{
		$ids  = array();
		$body = $this->assert_only(
			self::RECEIVED,
			$this->told(function () use (&$ids): void {
				$ids = $this->request();
			})
		);
		$this->assertStringContainsString('Fiat Egea', $body);
		$this->assertStringContainsString('You will have our answer by ' . PickupView::deadline_text($ids[0]) . '.', $body);
		$this->assertStringContainsString('There is nothing to pay now.', $body);
		$this->assertStringContainsString('Due at pickup', $body);
		$this->assertStringContainsString('200', $body);
		$this->assertStringNotContainsString('{', wp_strip_all_tags(substr($body, (int) strpos($body, '<body'))));

		$body = $this->assert_only(self::APPROVED, $this->told(fn () => $this->set($ids[0], Status::CONFIRMED)));
		$this->assertStringContainsString('You pay the whole amount when you pick up the vehicle.', $body);
		$this->assertStringContainsString('Due at pickup', $body);

		list( $rejected ) = $this->request($this->rental_data($this->pickup_vehicle('Rejected')));
		$body             = $this->assert_only(self::DECLINED, $this->told(fn () => $this->cancel($rejected)));
		$this->assertStringContainsString('No payment was taken from you.', $body);
		$this->assertStringNotContainsString('Due at pickup', $body);

		foreach (array( '0', '1' ) as $own_email) {
			$this->pickup_settings['mhmrentiva_send_auto_cancel_email'] = $own_email;
			list( $lapsed ) = $this->request($this->rental_data($this->pickup_vehicle('Lapsed')));
			$this->let_lapse($lapsed);
			$this->assert_only(self::DECLINED, $this->told(static fn () => AutoCancel::run()));
			$this->assertSame(Status::CANCELLED, $this->status_of($lapsed));
		}
	}

	public function test_a_template_that_is_switched_off_sends_nothing(): void
	{
		update_option('mhmrentiva_request_received_enabled', '0');
		update_option('mhmrentiva_request_approved_enabled', '0');
		update_option('mhmrentiva_request_declined_enabled', '0');
		$ids = array();

		$this->assertSame(array(), $this->told(function () use (&$ids): void {
			$ids = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Second')));
		}));
		$this->assertSame(array(), $this->told(fn () => $this->set($ids[0], Status::CONFIRMED)));
		$this->assertSame(array(), $this->told(fn () => $this->cancel($ids[1])));
	}

	public function test_a_customers_own_cancellation_keeps_todays_mail(): void
	{
		list( $id ) = $this->request();

		$this->assert_only('Booking Cancelled: #', $this->told(fn () => $this->cancel($id, 'customer_account')));
	}

	public function test_a_confirmed_booking_that_is_cancelled_keeps_todays_mail(): void
	{
		list( $id ) = $this->request();
		$this->set($id, Status::CONFIRMED);

		$this->assert_only('Booking Cancelled: #', $this->told(fn () => $this->cancel($id)));
	}

	public function test_a_reopened_request_that_is_declined_says_so(): void
	{
		list( $id ) = $this->request();
		$this->cancel($id, 'customer_account');
		$this->set($id, Status::PENDING);
		$this->let_lapse($id);

		$this->assert_only(self::DECLINED, $this->told(static fn () => AutoCancel::run()));
	}

	public function test_a_request_approved_after_it_was_cancelled_is_confirmed(): void
	{
		list( $id ) = $this->request();
		$this->cancel($id);

		$this->assert_only(self::APPROVED, $this->told(fn () => $this->set($id, Status::CONFIRMED)));
	}

	public function test_the_text_follows_the_payment(): void
	{
		list( $id ) = $this->request();
		$body       = $this->assert_only(self::APPROVED, $this->told(fn () => $this->order_of($id)->update_status('processing')));
		$this->assertStringContainsString('We have received your payment.', $body);
		$this->assertStringNotContainsString('Due at pickup', $body);
		$this->assertStringContainsString('Paid', $body);

		list( $stuck ) = $this->request($this->rental_data($this->pickup_vehicle('Stuck')));
		$this->let_lapse($stuck);
		$this->take_dates_of($stuck);
		$this->order_of($stuck)->update_status('processing');
		$this->assertSame(PickupView::STUCK, PickupView::state($stuck));

		$body = $this->assert_only(self::DECLINED, $this->told(fn () => $this->cancel($stuck)));
		$this->assertStringContainsString('We will contact you about the refund of your payment.', $body);
		$this->assertStringNotContainsString('No payment was taken', $body);
	}

	public function test_an_edited_body_still_follows_the_payment(): void
	{
		update_option('mhmrentiva_request_approved_subject', 'See you soon, {vehicle_title}');
		update_option('mhmrentiva_request_approved_body', '<p>Ours. {request_note_approved} {request_due_label}: {request_due} / {request_reference} / {request_deadline}</p>');
		list( $owes )  = $this->request();
		list( $paid )  = $this->request($this->rental_data($this->pickup_vehicle('Second')));

		$owing = $this->told(fn () => $this->set($owes, Status::CONFIRMED));
		$this->assertSame('See you soon, Fiat Egea', $owing[0]['subject']);
		$this->assertStringContainsString(
			'Ours. You pay the whole amount when you pick up the vehicle. Due at pickup: ' . esc_html(PickupView::due_text($owes)) . ' / ' . $this->order_of($owes)->get_id() . ' / </p>',
			$owing[0]['body']
		);

		$settled = $this->told(fn () => $this->order_of($paid)->update_status('processing'));
		$this->assertStringContainsString('Ours. We have received your payment. Paid: ', $settled[0]['body']);
	}

	public function test_two_vehicles_of_one_order_are_told_apart_in_the_subject(): void
	{
		$ids      = array();
		$received = $this->told(function () use (&$ids): void {
			$ids = $this->request($this->rental_data($this->site_vehicle), $this->rental_data($this->pickup_vehicle('Renault Clio')));
		});
		$number   = $this->order_of($ids[0])->get_id();
		$this->assertSame(
			array( self::RECEIVED . $number . ', Fiat Egea)', self::RECEIVED . $number . ', Renault Clio)' ),
			array_column($received, 'subject')
		);

		$this->assertSame(self::DECLINED . $number . ', Fiat Egea)', $this->told(fn () => $this->cancel($ids[0]))[0]['subject']);
		$this->assertSame('', $this->meta($ids[0], '_mhmrentiva_woocommerce_order_id'), 'It left the order.');
		$this->assertSame(self::APPROVED . $number . ', Renault Clio)', $this->told(fn () => $this->set($ids[1], Status::CONFIRMED))[0]['subject']);

		$same     = array();
		$received = $this->told(function () use (&$same): void {
			$same = $this->request($this->rental_data($this->pickup_vehicle('Dacia')), $this->rental_data($this->pickup_vehicle('Dacia')));
		});
		$number   = $this->order_of($same[0])->get_id();
		$this->assertSame(
			array( self::RECEIVED . $number . ', Dacia #' . $same[0] . ')', self::RECEIVED . $number . ', Dacia #' . $same[1] . ')' ),
			array_column($received, 'subject')
		);
	}

	public function test_the_business_reads_that_a_request_waits_and_until_when(): void
	{
		$this->mails = array();
		list( $id )  = $this->request();
		$mails       = $this->to_business();

		$this->assertCount(1, $mails);
		$notice = 'This request is waiting for your approval. Answer it by ' . PickupView::deadline_text($id) . ', or it is cancelled. ' . PickupView::due_text($id) . ' is due at pickup.';
		$this->assertStringContainsString(esc_html($notice), $mails[0]['body']);

		// In a body the business wrote itself, too.
		update_option('mhmrentiva_booking_admin_body', '<html><body><p>Ours</p></body></html>');
		$html = Templates::render_body('booking_created_admin', \MHMRentiva\Admin\Emails\Core\Mailer::getBookingContext($id));
		delete_option('mhmrentiva_booking_admin_body');
		$this->assertMatchesRegularExpression('#Ours.*waiting for your approval.*</body>#s', $html);
	}

	public function test_a_booking_made_by_hand_keeps_todays_mails_with_the_amount_due(): void
	{
		$id = $this->hand_made('pending');
		$this->put($id, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$notice = esc_html(PickupView::due_text($id) . ' is due at pickup.');

		$body = $this->assert_only('Booking Received: #', $this->told(static fn () => do_action('mhmrentiva_booking_created', $id, array())));
		$this->assertStringContainsString($notice, $body);

		$body = $this->assert_only('Booking #', $this->told(fn () => $this->set($id, Status::CONFIRMED)));
		$this->assertStringContainsString($notice, $body);

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$body = $this->assert_only('Booking #', $this->told(fn () => $this->set($id, Status::COMPLETED)));
		$this->assertStringNotContainsString('due at pickup', $body);

		$closed = $this->hand_made('confirmed');
		$this->put($closed, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$body = $this->assert_only('Booking #', $this->told(fn () => $this->set($closed, Status::NO_SHOW)));
		$this->assertStringNotContainsString('due at pickup', $body);
	}

	/** @return list<string> Ids of the customer e-mails WooCommerce would send for this order. */
	private function woocommerce_tells(\WC_Order $order): array
	{
		$told = array();
		foreach (WC()->mailer()->get_emails() as $email) {
			if (! in_array($email->id, array( 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order', 'customer_cancelled_order', 'customer_failed_order', 'new_order' ), true)) {
				continue;
			}
			$email          = clone $email;
			$email->enabled = 'yes';
			$email->object  = $order;
			if ($email->is_enabled()) {
				$told[] = $email->id;
			}
		}
		sort($told);

		return $told;
	}

	public function test_woocommerce_sends_the_customer_nothing_for_a_request(): void
	{
		list( $id ) = $this->request();
		$this->assertSame(array( 'new_order' ), $this->woocommerce_tells($this->order_of($id)));

		// The rental is over and paid: the plugin completes the order itself.
		$this->set($id, Status::CONFIRMED);
		$this->set($id, Status::IN_PROGRESS);
		$this->set($id, Status::COMPLETED);
		WC()->mailer();
		$mails = $this->told(static fn () => PickupPayment::mark_by_hand($id));
		$this->assertSame('completed', $this->order_of($id)->get_status());
		$this->assertSame(array(), $mails);

		// By its method alone: its rentals have left it.
		$order = wc_create_order();
		$order->set_payment_method(PayAtPickup::GATEWAY_ID);
		$this->assertSame(array( 'new_order' ), $this->woocommerce_tells($order));

		list( $other ) = $this->transfer($this->rental_data($this->pickup_vehicle('Transfer')));
		$this->assertCount(6, $this->woocommerce_tells($this->order_of($other)));
	}

	public function test_woocommerces_mail_settings_screen_opens(): void
	{
		foreach (WC()->mailer()->get_emails() as $email) {
			$email->object = null;
			$this->assertSame('yes' === $email->enabled, $email->is_enabled(), $email->id);
		}
	}

	private function save_screen(array $fields): void
	{
		$save = new \ReflectionMethod(EmailTemplates::class, 'save_booking_notifications');
		$save->invoke(null, VerifiedRequest::from($fields));
	}

	private function screen(): string
	{
		ob_start();
		\MHMRentiva\Admin\Emails\Templates\BookingNotifications::render();

		return (string) ob_get_clean();
	}

	public function test_saving_a_form_without_the_three_sections_does_not_switch_them_off(): void
	{
		$this->assertStringNotContainsString('mhmrentiva_request_', $this->screen(), 'The mode is off.');
		$this->save_screen(array( 'mhmrentiva_booking_created_enabled' => '1' ));
		$this->mode_on();
		$this->save_screen(array( 'mhmrentiva_booking_created_enabled' => '1' ));
		foreach (array( 'received', 'approved', 'declined' ) as $event) {
			$this->assertFalse(get_option('mhmrentiva_request_' . $event . '_enabled'), $event);
		}

		$screen = $this->screen();
		$this->assertSame(1, preg_match('/<input type="hidden" name="(mhmrentiva_request_[a-z_]+)" value="1"/', $screen, $marker));
		$this->save_screen(
			array(
				$marker[1]                             => '1',
				'mhmrentiva_request_received_enabled'  => '1',
				'mhmrentiva_request_received_subject'  => 'Got it',
				'mhmrentiva_request_received_body'     => '<p>Hi</p><script>x</script>',
			)
		);
		$this->assertSame('1', get_option('mhmrentiva_request_received_enabled'));
		$this->assertSame('Got it', get_option('mhmrentiva_request_received_subject'));
		$this->assertStringNotContainsString('<script>', (string) get_option('mhmrentiva_request_received_body'));
		$this->assertSame('0', get_option('mhmrentiva_request_approved_enabled'));
	}

	public function test_staff_can_send_the_three_by_hand_only_for_a_request(): void
	{
		$offered       = new \ReflectionMethod(\MHMRentiva\Admin\Booking\Meta\BookingMeta::class, 'customer_email_type_labels');
		$accepted      = new \ReflectionMethod(\MHMRentiva\Admin\Booking\Meta\BookingMeta::class, 'is_customer_email_type');
		list( $id )    = $this->request();
		list( $other ) = $this->transfer($this->rental_data($this->pickup_vehicle('Transfer')));

		$this->assertSame(RequestMails::KEYS, array_values(array_intersect(array_keys($offered->invoke(null, $id)), RequestMails::KEYS)));
		$this->assertSame(array(), array_intersect(array_keys($offered->invoke(null, $other)), RequestMails::KEYS));
		foreach (RequestMails::KEYS as $key) {
			$this->assertTrue($accepted->invoke(null, $key, $id));
			$this->assertFalse($accepted->invoke(null, $key, $other));
		}
	}

	public function test_the_sample_booking_of_the_preview_fills_every_text(): void
	{
		foreach (array( RequestMails::RECEIVED, RequestMails::APPROVED, RequestMails::DECLINED ) as $key) {
			$context = EmailTemplates::build_context($key, 0);
			$body    = Templates::editable_body($key, $context);
			$this->assertStringContainsString('9999', Templates::compile_subject($key, $context));
			foreach (array( '{', '(#)', '. .' ) as $hole) {
				$this->assertStringNotContainsString($hole, wp_strip_all_tags($body), $key);
			}
			$this->assertNotSame($key, Templates::label($key));
		}
	}

	public function test_an_ordinary_booking_sends_exactly_todays_mails(): void
	{
		$ids   = array();
		$mails = $this->told(function () use (&$ids): void {
			$ids = $this->transfer();
		});
		$this->assertStringStartsWith('Booking Received: #', $mails[0]['subject']);
		foreach ($this->mails as $mail) {
			$this->assertStringNotContainsString('due at pickup', strtolower($mail['body']));
			$this->assertStringNotContainsString('waiting for your approval', $mail['body']);
		}

		$body = $this->assert_only('Booking #', $this->told(fn () => $this->set($ids[0], Status::CONFIRMED)));
		$this->assertStringNotContainsString('due at pickup', strtolower($body));
		$this->assert_only('Booking Cancelled: #', $this->told(fn () => $this->cancel($ids[0])));
	}
}
