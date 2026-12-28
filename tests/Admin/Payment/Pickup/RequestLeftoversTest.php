<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Meta\BookingEditNotice;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * Doors a rental paid at pickup must not leave open, and refusals that have to
 * say why.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestOrder::still_says_paid
 * @covers \MHMRentiva\Admin\Payment\Pickup\RequestGate::refuse_by_table
 * @covers \MHMRentiva\Admin\Booking\Actions\DepositManagementAjax::withdraw_pickup_payment
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountController::receipt_upload_allowed
 */
final class RequestLeftoversTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	/** @var string */
	protected $_last_response;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		RequestOrder::register();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	// ------------------------------------------ taking the payment mark back

	public function test_taking_the_mark_back_says_so_when_the_order_still_reads_paid(): void
	{
		$this->as_administrator();
		$id       = $this->request()[0];
		$order_id = $this->order_of($id)->get_id();
		$this->stored_order($order_id)->update_status('processing');
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'), 'Fixture.');
		$this->assertFalse(RequestOrder::still_says_paid($id), 'Paid, and says so.');

		$broken = static function (): void {
			throw new \RuntimeException('The order could not be written.');
		};
		add_action('woocommerce_before_order_object_save', $broken);
		$answer = $this->withdraw($id);
		remove_action('woocommerce_before_order_object_save', $broken);

		$this->assertSame('pending', $this->meta($id, '_mhmrentiva_payment_status'));
		$this->assertSame('processing', $this->stored_order($order_id)->get_status(), 'Fixture: the order did not follow.');
		$this->assertTrue(RequestOrder::still_says_paid($id));
		$this->assertSame(
			array(
				'success' => true,
				'data'    => array(
					'message' => 'The payment mark was taken back, but the order still reads as paid. Set the order to "On hold" by hand.',
					'level'   => 'warning',
				),
			),
			$answer
		);
	}

	public function test_taking_the_mark_back_is_plain_when_the_order_follows(): void
	{
		$this->as_administrator();
		$id = $this->request()[0];
		$this->order_of($id)->update_status('processing');

		$answer = $this->withdraw($id);

		$this->assertSame('on-hold', $this->order_of($id)->get_status());
		$this->assertSame(array( 'success' => true, 'data' => array( 'message' => 'The payment mark was taken back. The booking is waiting for payment again.' ) ), $answer);
	}

	public function test_only_an_order_that_reads_paid_while_a_request_on_it_owes_is_meant(): void
	{
		$this->assertFalse(RequestOrder::still_says_paid($this->hand_made('confirmed')), 'No order.');

		$id = $this->request()[0];
		$this->assertFalse(RequestOrder::still_says_paid($id), 'On hold.');
		$order = $this->order_of($id);
		$order->set_date_paid(time());
		$order->save();
		$this->assertTrue(RequestOrder::still_says_paid($id), 'A payment date is enough.');
	}

	// ----------------------------------------------------------- the receipt

	public function test_no_bank_receipt_can_be_added_to_a_request(): void
	{
		$this->assertFalse(AccountController::receipt_upload_allowed($this->request()[0]));
		$this->assertFalse(AccountController::receipt_upload_allowed($this->hand_made('pending')));

		$transfer = $this->transfer($this->rental_data($this->pickup_vehicle('Second')))[0];
		$this->assertTrue(AccountController::receipt_upload_allowed($transfer), 'A transfer still sends its slip.');
	}

	// ------------------------------------------------------ the status table

	public function test_a_change_the_table_refuses_gives_its_reason(): void
	{
		$this->as_administrator();
		$message = 'A booking that is "Completed" cannot be set to "Pending".';
		$id      = $this->hand_made('completed');

		$this->assertFalse(Status::update_status($id, Status::PENDING));
		$this->assertSame($message, RequestGate::refusal($id));
		$this->assertFalse(RequestGate::refused_for_now($id), 'Asking again changes nothing.');

		$this->admin_update($id, array( 'mhmrentiva_edit_status' => 'pending' ));
		$this->assertSame($message, BookingEditNotice::peek($id), 'Said once, by two savers.');
		$this->assertSame('completed', $this->meta($id, '_mhmrentiva_status'));
	}

	public function test_an_update_that_changes_no_status_says_nothing(): void
	{
		$this->as_administrator();
		$id = $this->hand_made('completed');
		Status::update_status($id, Status::PENDING);

		$this->admin_update($id, array());

		$this->assertSame('', BookingEditNotice::peek($id));
		$this->assertSame('', RequestGate::refusal($id));
	}

	public function test_a_booking_without_a_mark_is_refused_in_silence_as_before(): void
	{
		$id = $this->unpaid_booking('200', array( '_mhmrentiva_status' => 'completed' ));
		$this->put($id, array( '_mhmrentiva_status' => 'completed' ));
		$this->assertFalse(PayAtPickup::is_marked($id));

		$this->assertFalse(Status::update_status($id, Status::PENDING));
		$this->assertSame('', RequestGate::refusal($id));
	}

	// -------------------------------------------------------------- fixtures

	/** @return array<string, mixed> */
	private function withdraw(int $id): array
	{
		DepositManagementAjax::register();
		set_current_screen('dashboard');
		$this->_last_response = '';
		$_POST                = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => (string) $id,
		);
		try {
			$this->_handleAjax('mhmrentiva_withdraw_pickup_payment');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$_POST = array();

		return (array) json_decode($this->_last_response, true);
	}
}
