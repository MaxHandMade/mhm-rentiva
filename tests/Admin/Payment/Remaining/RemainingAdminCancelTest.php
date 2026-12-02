<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Remaining\RemainingAdminCancel;
use MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices;
use MHMRentiva\Admin\Payment\Remaining\RemainingHold;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * The administrator's "Cancel without refund" on an online booking whose
 * remainder went unpaid and that the system leaves to a person: a hold whose
 * 24 hours ran out, or a bank transfer still waiting after the deadline.
 *
 * It is the system expiry's cancellation, asked for by a person: the same
 * cancellation, nothing refunded, the same e-mail to the customer. It is
 * offered and accepted only while the customer has no right left to a free
 * cancellation, and the server asks that again under the booking's lock.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingAdminCancel
 */
final class RemainingAdminCancelTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;
	use OnlineRemainderFixtures;

	/** @var string */
	protected $_last_response;

	private int $admin_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->ensure_booking_product();
		$this->open_committed_fixtures();

		$this->admin_id = (int) self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Ada Admin',
			)
		);
		$this->users[]  = $this->admin_id;
		RemainingAdminCancel::register();
	}

	public function tearDown(): void
	{
		$_POST = array();
		RemainingAdminNotices::reset();
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	/** A booking on hold whose 24 hours for the customer ran out unpaid. */
	private function overdue_hold(string $cause = RemainingHold::CAUSE_ADMIN_DATE): int
	{
		$booking_id = $this->online_booking();
		update_post_meta($booking_id, RemainingHold::HOLD_META, '1');
		update_post_meta($booking_id, RemainingHold::CAUSE_META, $cause);
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - 25 * HOUR_IN_SECONDS));

		return $booking_id;
	}

	/** @return array<string, mixed> */
	private function ask(int $booking_id, ?string $nonce = null, ?int $user_id = null, string $reason = 'Customer stopped answering.'): array
	{
		wp_set_current_user($user_id ?? $this->admin_id);
		$_POST                = array(
			'nonce'      => $nonce ?? wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => (string) $booking_id,
			'reason'     => $reason,
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax(RemainingAdminCancel::ACTION);
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		return (array) json_decode((string) $this->_last_response, true);
	}

	private function box(int $booking_id): string
	{
		wp_set_current_user($this->admin_id);
		ob_start();
		BookingDepositMetaBox::render_deposit_management(get_post($booking_id));

		return (string) ob_get_clean();
	}

	private function refunded_minor(): float
	{
		return (float) wc_get_order($this->orders[0])->get_total_refunded();
	}

	public function test_an_overdue_hold_is_cancelled_without_refund(): void
	{
		$booking_id = $this->overdue_hold();
		$this->assertNull(RemainingAdminCancel::refusal($booking_id), 'PREMISE: allowed.');
		$box = $this->box($booking_id);
		$this->assertStringContainsString('id="cancel-without-refund"', $box);
		// The reason is typed beside the button, not asked in a browser prompt.
		$this->assertStringContainsString('<textarea id="cancel-without-refund-reason"', $box);
		$this->assertStringNotContainsString(' required', $box, 'The field sits inside the post form; a required attribute would block Update.');

		$response = $this->ask($booking_id);

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame(0.0, $this->refunded_minor(), 'The deposit is kept.');
		$this->assertNotSame(RefundStatus::PENDING, RefundStatus::get($booking_id), 'No refund was started.');

		$data = get_post_meta($booking_id, '_mhmrentiva_cancellation_data', true);
		$this->assertSame(RemainingAdminCancel::SURFACE, $data['cancelled_via'] ?? '');

		// Who and why, in the booking's history.
		$notes = array_column( (array) get_post_meta($booking_id, '_mhmrentiva_booking_history', true), 'note');
		$found = array_values(array_filter($notes, static fn($note) => false !== strpos( (string) $note, 'Ada Admin') && false !== strpos( (string) $note, 'Customer stopped answering.')));
		$this->assertCount(1, $found, implode(' | ', $notes));

		// The e-mail the system expiry sends, and no other cancellation e-mail.
		$customer_mails = array_values(array_intersect($this->mailed(), array( 'remaining_expired_customer', 'booking_cancelled' )));
		$this->assertSame(array( 'remaining_expired_customer' ), $customer_mails);
	}

	/**
	 * The reason is the booking history's record of a cancellation that keeps
	 * the customer's money: the screen asks for it, and so does the server --
	 * a request without one is refused, not filled in with a stock sentence.
	 */
	public function test_refused_without_a_reason(): void
	{
		$booking_id = $this->overdue_hold();
		$this->assertNull(RemainingAdminCancel::refusal($booking_id), 'PREMISE: allowed.');

		foreach (array( '', "  
	 " ) as $reason) {
			$response = $this->ask($booking_id, null, null, $reason);

			$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
			$this->assertSame('Enter the reason for the booking history first.', $response['data']['message'] ?? '');
			$this->assertNotSame('cancelled', $this->status_of($booking_id), 'The booking stays open.');
		}
	}

	public function test_a_transfer_still_waiting_after_the_deadline_can_be_cancelled_without_refund(): void
	{
		$booking_id = $this->online_booking();
		$this->link_for($booking_id)->update_status('on-hold');

		$this->assertNull(RemainingAdminCancel::refusal($booking_id));
		$response = $this->ask($booking_id);

		$this->assertTrue($response['success'] ?? false, (string) $this->_last_response);
		$this->assertSame('cancelled', $this->status_of($booking_id));
		$this->assertSame(0.0, $this->refunded_minor());
	}

	public function test_refused_while_the_customer_still_has_a_free_cancellation(): void
	{
		// 24 hours not over yet.
		$early = $this->overdue_hold();
		update_post_meta($early, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));
		// The debt came from a change the customer did not ask for.
		$owed_by_change = $this->overdue_hold(RemainingHold::CAUSE_ADMIN_PRICE);

		foreach (array( $early, $owed_by_change ) as $booking_id) {
			$this->assertFalse(RemainingHold::cancel_allowed_without_refund($booking_id), 'PREMISE');
			$this->assertInstanceOf(\WP_Error::class, RemainingAdminCancel::refusal($booking_id));
			$this->assertStringNotContainsString('id="cancel-without-refund"', $this->box($booking_id));

			$response = $this->ask($booking_id);

			$this->assertFalse($response['success'] ?? true, (string) $this->_last_response);
			$this->assertSame('confirmed', $this->status_of($booking_id));
		}
	}

	public function test_refused_before_the_deadline_and_on_a_booking_with_nothing_owed(): void
	{
		$ahead = $this->online_booking(2 * HOUR_IN_SECONDS);
		$paid  = $this->online_booking(-2 * HOUR_IN_SECONDS, array( '_mhmrentiva_remaining_amount' => '0' ), '1500');

		foreach (array( $ahead, $paid ) as $booking_id) {
			$this->assertInstanceOf(\WP_Error::class, RemainingAdminCancel::refusal($booking_id));
			$this->assertStringNotContainsString('id="cancel-without-refund"', $this->box($booking_id));
			$this->assertFalse($this->ask($booking_id)['success'] ?? true);
			$this->assertSame('confirmed', $this->status_of($booking_id));
		}
	}

	public function test_refused_without_a_valid_nonce_or_the_capability(): void
	{
		$booking_id = $this->overdue_hold();

		$this->assertFalse($this->ask($booking_id, 'not-a-nonce')['success'] ?? true, 'bad nonce');
		$this->assertSame('confirmed', $this->status_of($booking_id));

		$customer = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		wp_set_current_user($customer);
		$nonce = wp_create_nonce('mhmrentiva_deposit_management_action');
		$this->assertFalse($this->ask($booking_id, $nonce, $customer)['success'] ?? true, 'no edit_post');
		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame(0.0, $this->refunded_minor());
	}

	public function test_refused_without_a_deadline(): void
	{
		// A paid deposit and an open remainder, but no deadline on record.
		$booking_id = $this->online_booking();
		delete_post_meta($booking_id, \MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::DEADLINE_META);

		$this->assertInstanceOf(\WP_Error::class, RemainingAdminCancel::refusal($booking_id));
		$this->assertFalse($this->ask($booking_id)['success'] ?? true);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_refused_when_the_records_do_not_say_what_is_owed(): void
	{
		// The expiry treats this booking as one a person settles (RECORDS).
		$booking_id = $this->overdue_hold();
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '900');
		$link = \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::online_link_refusal($booking_id);
		$this->assertSame('mhmrentiva_remaining_records_mismatch', $link instanceof \WP_Error ? $link->get_error_code() : '', 'PREMISE');

		$this->assertInstanceOf(\WP_Error::class, RemainingAdminCancel::refusal($booking_id));
		$this->assertFalse($this->ask($booking_id)['success'] ?? true);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_refused_for_a_user_who_may_not_move_money(): void
	{
		$booking_id = $this->overdue_hold();
		$this->hook('mhmrentiva_may_move_money', '__return_false');
		$this->assertTrue(current_user_can('edit_post', $booking_id) || user_can($this->admin_id, 'edit_post', $booking_id), 'PREMISE: may edit the booking.');

		$this->assertStringNotContainsString('id="cancel-without-refund"', $this->box($booking_id));
		$this->assertFalse($this->ask($booking_id)['success'] ?? true);
		$this->assertSame('confirmed', $this->status_of($booking_id));
		$this->assertSame(0.0, $this->refunded_minor());
	}

	public function test_the_lock_asks_again(): void
	{
		// What the button was drawn on no longer holds when the cancellation
		// runs: the customer's free cancellation is still open.
		$booking_id = $this->overdue_hold();
		update_post_meta($booking_id, RemainingHold::SINCE_META, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));

		$result = CancellationHandler::cancel_booking($booking_id, 0, 'no refund', true, true, RemainingAdminCancel::SURFACE);

		$this->assertWPError($result);
		$this->assertSame('confirmed', $this->status_of($booking_id));
	}

	public function test_the_notices_point_to_the_action(): void
	{
		foreach (array( RemainingAdminNotices::OVERDUE_HOLD, RemainingAdminNotices::TRANSFER_PENDING ) as $key) {
			$this->assertStringContainsString('Cancel without refund', RemainingAdminNotices::message($key, 1), $key);
			$this->assertStringContainsString('Cancel without refund', RemainingAdminNotices::message($key, 2), $key);
		}
	}
}
