<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking;

use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * "Payment Management" of a booking that is paid at pickup: what is asked of
 * the business now, and only what it can do now.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupBox
 */
final class PickupBoxTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private const APPROVE  = 'approve-request';
	private const REJECT   = 'reject-request';
	private const RECEIVED = 'approve-payment';
	private const WITHDRAW = 'withdraw-pickup-payment';

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function box(int $id): string
	{
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($id));

		return (string) ob_get_clean();
	}

	private function text(string $html): string
	{
		$text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES);

		return trim( (string) preg_replace(array( '/\s+/u', '/ (?=[.,])/' ), array( ' ', '' ), $text));
	}

	/** @param list<string> $buttons The buttons of the box, in order. */
	private function assert_box(int $id, string $state, string $payment, string $says, array $buttons): string
	{
		$this->assertSame($state, PickupView::state($id), 'Fixture: the state.');
		$html = $this->box($id);
		$text = $this->text($html);

		$this->assertStringContainsString('Payment Type Pay at pickup', $text);
		$this->assertStringContainsString('Payment Status ' . $payment, $text);
		$this->assertStringContainsString($says, $text);
		preg_match_all('/<button[^>]* id="([^"]+)"/', substr($html, 0, (int) strpos($html, 'mhm-payment-history-section')), $found);
		$this->assertSame($buttons, $found[1]);
		$this->assertStringContainsString('Booking History', $text);
		foreach (array( 'Deposit', 'Payment Deadline', 'Payment History', 'All Payments Completed', 'Remaining' ) as $gone) {
			$this->assertStringNotContainsString($gone, $text, $gone);
		}

		return $html;
	}

	public function test_a_waiting_request_says_until_when_and_what_happens_then(): void
	{
		list( $id ) = $this->request();

		$html = $this->assert_box($id, PickupView::WAITING, 'Due at pickup', 'Answer by: ' . PickupView::deadline_text($id) . '. If it is not approved by then, the request is cancelled', array( self::APPROVE, self::REJECT ));
		$this->assertStringContainsString('To collect at pickup ' . PickupView::due_text($id), $this->text($html));
		$this->assertStringContainsString('data-confirm="Reject this request? It is cancelled and the customer gets an e-mail."', $html);

		$by_hand = $this->hand_made();
		$html    = $this->assert_box($by_hand, PickupView::WAITING, 'Due at pickup', 'This request is waiting for your approval', array( self::APPROVE, self::REJECT ));
		$this->assertStringNotContainsString('Answer by', $html);
	}

	public function test_a_lapsed_request_that_reads_as_paid_says_why_it_still_stands(): void
	{
		list( $id ) = $this->request();
		$this->let_lapse($id);
		remove_all_actions('woocommerce_order_status_changed');
		$order = $this->order_of($id);
		$order->set_status('processing');
		$order->save();

		$html = $this->assert_box($id, PickupView::WAITING, 'Due at pickup', 'The answer time is over, but the order reads as paid. Approve or reject the request.', array( self::APPROVE, self::REJECT ));
		$this->assertStringNotContainsString('If it is not approved by then', $html);
	}

	public function test_an_approved_request_asks_for_the_money_at_pickup(): void
	{
		list( $id ) = $this->request();
		$this->put($id, array( '_mhmrentiva_status' => 'confirmed' ));

		$html = $this->assert_box($id, PickupView::DUE, 'Due at pickup', 'Take ' . PickupView::due_text($id) . ' from the customer when you hand over the vehicle', array( self::RECEIVED ));
		$this->assertStringContainsString('data-confirm="Did you receive ' . PickupView::due_text($id) . ' from the customer?"', $html);
	}

	public function test_a_passed_pickup_without_a_mark_stands_out(): void
	{
		list( $id ) = $this->request();
		$this->put($id, array( '_mhmrentiva_status' => 'in_progress', '_mhmrentiva_pickup_date' => wp_date('Y-m-d', time() - DAY_IN_SECONDS), '_mhmrentiva_pickup_time' => '10:00' ));

		$html = $this->assert_box($id, PickupView::UNMARKED, 'Payment not marked', PickupView::due_text($id) . ' is not marked as received yet', array( self::RECEIVED ));
		$this->assertStringContainsString('mhm-pickup-next is-alert', $html);
	}

	public function test_a_paid_request_that_could_not_be_approved(): void
	{
		list( $id ) = $this->paid('200');
		$this->put($id, array( '_mhmrentiva_status' => 'pending' ));

		$this->assert_box($id, PickupView::STUCK, 'Paid', 'its dates may be taken', array( self::APPROVE, self::REJECT, self::WITHDRAW ));
	}

	public function test_a_collected_payment_can_be_taken_back_until_it_is_refunded(): void
	{
		list( $id ) = $this->paid('200');

		$html = $this->assert_box($id, PickupView::COLLECTED, 'Paid', 'Received ' . PickupView::amount(20000), array( self::WITHDRAW ));
		$this->assertStringContainsString('data-confirm="Take the payment mark back? The booking waits for its payment again and leaves the revenue."', $html);

		$this->put($id, array( RefundStatus::META_KEY => RefundStatus::NEEDS_REVIEW ));
		$this->assert_box($id, PickupView::COLLECTED, 'Paid', 'Received', array());
		delete_post_meta($id, RefundStatus::META_KEY);

		$this->assertTrue(PickupPayment::add_refund($id, 5000, array( 'by-hand-1' )));
		$this->assert_box($id, PickupView::COLLECTED, 'Partially refunded', 'Refunded ' . PickupView::amount(5000), array());
	}

	public function test_a_closed_booking_whose_money_is_still_here(): void
	{
		list( $id ) = $this->paid('200');
		$this->put($id, array( '_mhmrentiva_status' => 'cancelled' ));

		$html = $this->assert_box($id, PickupView::KEPT, 'Paid', 'This booking is closed, but its payment is still with you.', array( self::WITHDRAW ));
		$this->assertStringContainsString('data-confirm="Take the payment mark back? The booking stays closed and no longer reads as paid."', $html);
	}

	public function test_nothing_is_asked_when_it_is_over(): void
	{
		list( $returned ) = $this->paid('200');
		$this->assertTrue(PickupPayment::add_refund($returned, 20000, array( 'by-hand-2' )));
		$this->assert_box($returned, PickupView::REFUNDED, 'Refunded', 'Refunded ' . PickupView::amount(20000), array());

		list( $closed ) = $this->request();
		$this->put($closed, array( '_mhmrentiva_status' => 'cancelled', '_mhmrentiva_payment_status' => 'cancelled' ));
		$html = $this->assert_box($closed, PickupView::CLOSED, 'Cancelled', 'Total Amount', array());
		$this->assertStringNotContainsString('To collect at pickup', $html);

		$this->put($closed, array( '_mhmrentiva_payment_status' => 'pending' ));
		$html = $this->assert_box($closed, PickupView::CLOSED, 'Cancelled', 'Total Amount', array());
		$this->assertStringContainsString('payment-status-indicator cancelled', $html);
	}

	public function test_whoever_may_not_cancel_is_not_offered_to_reject(): void
	{
		list( $id ) = $this->request();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'editor' )));

		$this->assertStringNotContainsString('id="reject-request"', $this->box($id));
	}

	public function test_the_box_of_an_ordinary_booking_stays(): void
	{
		list( $id ) = $this->transfer();
		$html       = $this->box($id);

		$this->assertStringContainsString('Payment History', $html);
		$this->assertStringNotContainsString('mhm-pickup-box', $html);
		$this->assertStringNotContainsString('data-confirm', substr($html, 0, (int) strpos($html, 'mhm-payment-history-section')));
	}
}
