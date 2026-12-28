<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking;

use MHMRentiva\Admin\Booking\Actions\BookingApproveAjax;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * "Reject" on a rental request.
 *
 * @covers \MHMRentiva\Admin\Booking\Actions\BookingApproveAjax::reject
 */
final class RejectRequestAjaxTest extends \WP_Ajax_UnitTestCase
{
	use RequestFixtures;

	private const ACTION = 'mhmrentiva_reject_request';

	/** @var string */
	protected $_last_response;

	/** @var list<string> Subjects sent to the customer. */
	private array $told = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		BookingApproveAjax::register();
		BookingNotifications::register();
		RequestMails::register();
		add_filter(
			'pre_wp_mail',
			function ($sent, array $mail): bool {
				if ($this->customer_email === implode(',', (array) $mail['to'])) {
					$this->told[] = (string) $mail['subject'];
				}

				return true;
			},
			10,
			2
		);
		$this->as_administrator();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @return array{success: bool, data: array<string, mixed>} */
	private function reject(int $id, ?string $nonce = null): array
	{
		set_current_screen('ajax');
		$this->told           = array();
		$this->_last_response = '';
		$_POST                = array(
			'action'     => self::ACTION,
			'booking_id' => (string) $id,
			'nonce'      => $nonce ?? wp_create_nonce(self::ACTION),
		);
		try {
			$this->_handleAjax(self::ACTION);
		} catch (\WPAjaxDieContinueException $e) {
			unset($e);
		}
		$_POST = array();

		return json_decode($this->_last_response, true);
	}

	public function test_a_rejected_request_is_cancelled_and_told_once(): void
	{
		list( $id ) = $this->request();

		$answer = $this->reject($id);

		$this->assertTrue($answer['success'], $this->_last_response);
		$this->assertSame(Status::CANCELLED, $answer['data']['status']);
		$this->assertSame(Status::get_label(Status::CANCELLED), $answer['data']['label']);
		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertCount(1, $this->told, implode(' | ', $this->told));
		$this->assertStringStartsWith('We could not approve your rental request', $this->told[0]);
		$this->assertSame('', $this->meta($id, RefundStatus::META_KEY));
		$this->assertArrayNotHasKey('message', $answer['data'], 'Nothing is left to do.');
	}

	public function test_a_paid_request_is_rejected_and_its_money_left_to_a_person(): void
	{
		list( $id ) = $this->paid('200');
		$this->put($id, array( '_mhmrentiva_status' => 'pending' ));

		$answer = $this->reject($id);

		$this->assertTrue($answer['success'], $this->_last_response);
		$this->assertSame(Status::CANCELLED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertSame(RefundStatus::MANUAL_PENDING, $this->meta($id, RefundStatus::META_KEY));
		$this->assertSame('warning', $answer['data']['level'], 'Somebody has to hand the money back.');
		$this->assertStringContainsString('follow its Refund box', $answer['data']['message']);
	}

	public function test_it_refuses_other_bookings_and_other_people(): void
	{
		list( $approved ) = $this->request();
		$this->put($approved, array( '_mhmrentiva_status' => 'confirmed' ));
		list( $trashed ) = $this->request($this->rental_data($this->pickup_vehicle('Trashed')));
		wp_trash_post($trashed);
		list( $transfer ) = $this->transfer($this->rental_data($this->pickup_vehicle('By transfer')));
		$this->put($transfer, array( '_mhmrentiva_status' => 'pending' ));
		list( $living ) = $this->request($this->rental_data($this->pickup_vehicle('Living')));

		foreach (array( 'approved' => $approved, 'trashed' => $trashed, 'no request' => $transfer ) as $name => $id) {
			$before = $this->meta($id, '_mhmrentiva_status');
			$this->assertFalse($this->reject($id)['success'], $name);
			$this->assertSame($before, $this->meta($id, '_mhmrentiva_status'), $name);
			$this->assertSame(array(), $this->told, $name);
		}
		$this->assertFalse($this->reject($living, '')['success'], 'No nonce.');
		$this->assertFalse($this->reject($living, wp_create_nonce('mhmrentiva_approve_booking'))['success'], 'The nonce of another action.');
		foreach (array( 'subscriber', 'editor' ) as $role) {
			wp_set_current_user(self::factory()->user->create(array( 'role' => $role )));
			$this->assertFalse($this->reject($living)['success'], $role);
		}
		$this->assertSame(Status::PENDING, $this->meta($living, '_mhmrentiva_status'));
	}

	public function test_a_request_approved_a_moment_ago_stays_approved(): void
	{
		list( $id ) = $this->request();
		// The endpoint looked, then somebody approved it, then the cancellation reads it.
		$this->put($id, array( '_mhmrentiva_status' => 'confirmed' ));

		$refused = CancellationHandler::cancel_booking($id, get_current_user_id(), '', true, false, 'admin_deposit', Status::PENDING);

		$this->assertWPError($refused);
		$this->assertSame('mhmrentiva_booking_changed', $refused->get_error_code());
		$this->assertSame(Status::CONFIRMED, $this->meta($id, '_mhmrentiva_status'));
		$this->assertIsArray(CancellationHandler::cancel_booking($id, get_current_user_id(), '', true, false, 'admin_deposit'));
	}
}
