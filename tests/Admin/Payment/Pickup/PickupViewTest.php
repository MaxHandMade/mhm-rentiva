<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Payment\Pickup\PickupView;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * What a screen or an e-mail says about the money of a rental request.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupView
 */
final class PickupViewTest extends WP_UnitTestCase
{
	use RequestFixtures;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** The planned pickup, this many seconds from now, in the site's own time. */
	private function pickup_in(int $booking_id, int $seconds): void
	{
		$this->put(
			$booking_id,
			array(
				'_mhmrentiva_pickup_date' => wp_date('Y-m-d', time() + $seconds),
				'_mhmrentiva_pickup_time' => wp_date('H:i', time() + $seconds),
			)
		);
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function states(): array
	{
		return array(
			'waiting'                      => array( 'pending', 'pending', PickupView::WAITING ),
			'approved'                     => array( 'confirmed', 'pending', PickupView::DUE ),
			'paid before it was approved'  => array( 'pending', 'paid', PickupView::STUCK ),
			'given back in part, waiting'  => array( 'pending', 'partially_refunded', PickupView::STUCK ),
			'cancelled with the money'     => array( 'cancelled', 'paid', PickupView::KEPT ),
			'did not come, had paid'       => array( 'no_show', 'partially_refunded', PickupView::KEPT ),
			'paid'                         => array( 'confirmed', 'paid', PickupView::COLLECTED ),
			'given back in part, over'     => array( 'completed', 'partially_refunded', PickupView::COLLECTED ),
			'cancelled'                    => array( 'cancelled', 'cancelled', PickupView::CLOSED ),
			'did not come'                 => array( 'no_show', 'pending', PickupView::CLOSED ),
			'refunded, never paid'         => array( 'refunded', 'pending', PickupView::CLOSED ),
			'given back, over'             => array( 'completed', 'refunded', PickupView::REFUNDED ),
			'given back, on the road'      => array( 'in_progress', 'refunded', PickupView::REFUNDED ),
			'given back, cancelled'        => array( 'cancelled', 'refunded', PickupView::REFUNDED ),
			'given back, status refunded'  => array( 'refunded', 'refunded', PickupView::REFUNDED ),
		);
	}

	/** @dataProvider states */
	public function test_the_state_of_a_request(string $status, string $payment, string $expected): void
	{
		$id = $this->hand_made($status);
		$this->put($id, array( '_mhmrentiva_payment_status' => $payment ));

		$this->assertSame($expected, PickupView::state($id));

		delete_post_meta($id, '_mhmrentiva_collection');
		$this->assertSame('', PickupView::state($id), 'An ordinary booking has none.');
	}

	public function test_an_unpaid_rental_reads_unmarked_from_its_pickup_on(): void
	{
		add_filter('pre_option_timezone_string', static fn (): string => 'Europe/Istanbul');
		foreach (array( 'confirmed', 'in_progress', 'completed' ) as $status) {
			$id = $this->hand_made($status);

			$this->pickup_in($id, 120);
			$this->assertSame(PickupView::DUE, PickupView::state($id), $status);

			$this->pickup_in($id, -60);
			$this->assertSame(PickupView::UNMARKED, PickupView::state($id), $status);
		}

		$waiting = $this->hand_made('pending');
		$this->pickup_in($waiting, -60);
		$this->assertSame(PickupView::WAITING, PickupView::state($waiting));
	}

	public function test_only_what_is_still_owed_changes_the_payment_label(): void
	{
		$this->assertSame('Due at pickup', PickupView::payment_label(PickupView::WAITING));
		$this->assertSame('Due at pickup', PickupView::payment_label(PickupView::DUE));
		$this->assertSame('Payment not marked', PickupView::payment_label(PickupView::UNMARKED));
		$this->assertSame('Cancelled', PickupView::payment_label(PickupView::CLOSED), 'One vehicle of several was rejected: the order goes on, and its payment status with it.');
		foreach (array( PickupView::STUCK, PickupView::KEPT, PickupView::COLLECTED, PickupView::REFUNDED, '' ) as $state) {
			$this->assertSame('', PickupView::payment_label($state), $state);
		}
	}

	public function test_the_amount_is_the_debt_in_the_currency_of_the_order(): void
	{
		list( $id ) = $this->request();
		$order      = $this->order_of($id);
		$order->set_currency('EUR');
		$order->save();

		$text = PickupView::due_text($id);

		$this->assertStringContainsString('200', $text);
		$this->assertStringContainsString('€', $text);
		$this->assertSame(wp_strip_all_tags($text), $text);
	}

	public function test_the_deadline_is_told_in_the_sites_time_and_format(): void
	{
		add_filter('pre_option_timezone_string', static fn (): string => 'Europe/Istanbul');
		add_filter('pre_option_date_format', static fn (): string => 'd/m/Y');
		add_filter('pre_option_time_format', static fn (): string => 'H:i');
		$id = $this->hand_made();
		$this->assertSame('', PickupView::deadline_text($id));

		$this->put($id, array( '_mhmrentiva_payment_deadline' => '2031-05-10 21:30:00' ));
		$this->assertSame('11/05/2031 00:30', PickupView::deadline_text($id));

		$this->put($id, array( '_mhmrentiva_payment_deadline' => 'soon' ));
		$this->assertSame('', PickupView::deadline_text($id));
	}

	public function test_an_ordinary_booking_adds_nothing_to_its_e_mails(): void
	{
		list( $id ) = $this->transfer();

		$this->assertSame(array(), PickupView::mail_context($id));
	}

	public function test_a_payment_given_back_is_neither_owed_nor_still_to_be_talked_about(): void
	{
		foreach (array( 'completed', 'in_progress', 'cancelled', 'refunded' ) as $status) {
			$id = $this->hand_made($status);
			$this->put($id, array( '_mhmrentiva_payment_status' => 'refunded' ));
			$context = PickupView::mail_context($id);

			foreach (array( 'note_received', 'note_approved', 'note_declined', 'due_label', 'due' ) as $key) {
				$this->assertSame('', $context[ $key ], $status . ' ' . $key);
			}
		}
	}

	public function test_a_free_request_promises_no_payment_at_pickup(): void
	{
		list( $id ) = $this->request();
		$order      = $this->order_of($id);
		foreach ($order->get_items() as $item) {
			$item->set_total('0');
			$item->save();
		}
		$order->calculate_totals(false);
		$order->save();

		$context = PickupView::mail_context($id);

		$this->assertStringContainsString('No payment is needed for this booking.', $context['note_received']);
		$this->assertSame('No payment is needed for this booking.', $context['note_approved']);
		$this->assertSame('No payment was taken from you.', $context['note_declined']);
	}
}
