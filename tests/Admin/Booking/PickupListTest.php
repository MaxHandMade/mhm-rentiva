<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking;

use MHMRentiva\Admin\Booking\ListTable\BookingColumns;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * A rental request among the other bookings of the admin list.
 *
 * @covers \MHMRentiva\Admin\Booking\ListTable\BookingColumns
 */
final class PickupListTest extends WP_UnitTestCase
{
	use RequestFixtures;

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

	private function cell(string $column, int $id): string
	{
		ob_start();
		BookingColumns::render('mhmrentiva_booking_' . $column, $id);

		return (string) ob_get_clean();
	}

	private function text(string $html): string
	{
		return trim( (string) preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
	}

	/** @return list<string> The keys of the row's own actions. */
	private function actions(int $id): array
	{
		return array_keys(BookingColumns::add_approve_row_action(array( 'edit' => 'Edit' ), get_post($id)));
	}

	private function collected(string $status): int
	{
		list( $id ) = $this->paid('200');
		$this->put($id, array( '_mhmrentiva_status' => $status ));

		return $id;
	}

	public function test_the_row_of_a_request_can_be_approved_or_rejected(): void
	{
		list( $request ) = $this->request();
		list( $transfer ) = $this->transfer($this->rental_data($this->pickup_vehicle('By transfer')));
		$this->put($transfer, array( '_mhmrentiva_status' => 'pending' ));

		$this->assertSame(array( 'mhmrentiva_approve', 'mhmrentiva_reject', 'edit' ), $this->actions($request));
		$this->assertSame(array( 'mhmrentiva_approve', 'edit' ), $this->actions($transfer));

		$this->put($request, array( '_mhmrentiva_status' => 'confirmed' ));
		$this->assertSame(array( 'edit' ), $this->actions($request));

		$this->put($request, array( '_mhmrentiva_status' => 'pending' ));
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'editor' )));
		$this->assertNotContains('mhmrentiva_reject', $this->actions($request), 'Whoever may not cancel it is not offered to.');
	}

	public function test_the_remaining_amount_is_the_debt_until_it_is_collected(): void
	{
		list( $id ) = $this->request();
		foreach (array( 'pending', 'confirmed', 'in_progress' ) as $status) {
			$this->put($id, array( '_mhmrentiva_status' => $status ));
			$this->assertSame(PickupView::due_text($id), $this->text($this->cell('remaining', $id)), $status);
			$this->assertStringNotContainsString('is-void', $this->cell('remaining', $id));
		}
		$this->put($id, array( '_mhmrentiva_status' => 'cancelled', '_mhmrentiva_payment_status' => 'cancelled' ));
		$this->assertSame(PickupView::due_text($id), $this->text($this->cell('remaining', $id)));
		$this->assertStringContainsString('is-void', $this->cell('remaining', $id));

		foreach (array( 'pending', 'confirmed', 'completed', 'cancelled', 'no_show' ) as $status) {
			$this->assertSame('Paid', $this->text($this->cell('remaining', $this->collected($status))), $status);
		}
		$returned = $this->collected('completed');
		$this->put($returned, array( '_mhmrentiva_payment_status' => 'refunded', '_mhmrentiva_refunded_amount' => 20000 ));
		$this->assertSame('Refunded', $this->text($this->cell('remaining', $returned)));
	}

	public function test_the_payment_cell_of_a_rejected_vehicle_does_not_wait(): void
	{
		// The rest of the order goes on, so the payment status stays pending.
		list( $id ) = $this->request();
		$this->put($id, array( '_mhmrentiva_status' => 'cancelled', '_mhmrentiva_payment_status' => 'pending' ));

		$this->assertSame('Cancelled Pay at pickup', $this->text($this->cell('payment', $id)));
		$this->assertStringContainsString('payment-status-cancelled', $this->cell('payment', $id));
	}

	public function test_the_payment_cell_says_due_unmarked_or_paid(): void
	{
		list( $id ) = $this->request();
		$currency   = strtoupper( (string) get_woocommerce_currency());
		$this->assertSame('Due at pickup 200.00 ' . $currency . ' Pay at pickup', $this->text($this->cell('payment', $id)));

		$this->put($id, array( '_mhmrentiva_status' => 'confirmed', '_mhmrentiva_pickup_date' => wp_date('Y-m-d', time() - DAY_IN_SECONDS) ));
		$this->assertSame('Payment not marked 200.00 ' . $currency . ' Pay at pickup', $this->text($this->cell('payment', $id)));

		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);
		$this->assertSame('Paid 200.00 ' . $currency . ' Pay at pickup', $this->text($this->cell('payment', $id)));

		$this->put($id, array( '_mhmrentiva_status' => 'cancelled' ));
		$this->assertStringStartsWith('Paid', $this->text($this->cell('payment', $id)), 'Closed with the money still here.');

		$this->put($id, array( '_mhmrentiva_payment_status' => 'refunded', '_mhmrentiva_refunded_amount' => 20000 ));
		$this->assertStringStartsWith('Refunded', $this->text($this->cell('payment', $id)));

		$this->assertStringEndsWith('Pay at pickup', $this->text($this->cell('payment', $this->hand_made())), 'Entered by staff, without an order.');
	}

	public function test_the_deadline_stands_under_the_status(): void
	{
		list( $id ) = $this->request();
		$this->assertSame('Pending until ' . PickupView::deadline_text($id), $this->text($this->cell('status', $id)));

		$this->let_lapse($id);
		$this->assertStringNotContainsString('order reads as paid', $this->cell('status', $id));
		remove_all_actions('woocommerce_order_status_changed');
		$order = $this->order_of($id);
		$order->set_status('processing');
		$order->save();
		$this->assertSame('Pending The answer time is over, but the order reads as paid. Approve or reject the request.', $this->text($this->cell('status', $id)));

		$this->put($id, array( '_mhmrentiva_status' => 'confirmed' ));
		$this->assertSame('Confirmed', $this->text($this->cell('status', $id)));
		$this->assertSame('Pending', $this->text($this->cell('status', $this->hand_made())), 'No deadline, no line.');
	}

	public function test_the_cells_of_an_ordinary_booking_do_not_change(): void
	{
		list( $id ) = $this->transfer();
		$this->put($id, array( '_mhmrentiva_status' => 'pending', '_mhmrentiva_payment_deadline' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS) ));

		$this->assertSame('<span class="badge status-pending">Pending</span>', $this->cell('status', $id));
		$this->assertSame('<span class="remaining-amount">$200.00</span>', $this->cell('remaining', $id), 'Unpaid, so the whole amount is still due.');
		$this->assertStringNotContainsString('pickup', $this->cell('payment', $id));
	}
}
