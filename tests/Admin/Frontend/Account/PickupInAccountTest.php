<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Frontend\Account;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountPaymentSummary;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Frontend\Account\BookingSummaryPage;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Tests\Support\RequestFixtures;
use WP_UnitTestCase;

/**
 * My Account about a rental that is paid at pickup: due at pickup until the
 * business says it was paid, and never a way to pay online.
 *
 * @covers \MHMRentiva\Admin\Frontend\Account\AccountPaymentSummary
 * @covers \MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown::from_booking
 */
final class PickupInAccountTest extends WP_UnitTestCase
{
	use RequestFixtures;

	private int $customer;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->customer = self::factory()->user->create(array( 'role' => 'customer', 'user_email' => $this->customer_email ));
		wp_set_current_user($this->customer);
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	private function mine(int $id): int
	{
		$this->put($id, array( '_mhmrentiva_customer_user_id' => $this->customer ));
		$order = $this->order_of($id);
		$order->set_customer_id($this->customer);
		$order->save();

		return $id;
	}

	private function text(string $html): string
	{
		$text = html_entity_decode(wp_strip_all_tags(str_replace('<', ' <', $html)), ENT_QUOTES);

		// Tags stand inside an amount and before a full stop, too.
		return trim( (string) preg_replace(array( '/\s+/u', '/\$ (?=\d)/', '/ \./' ), array( ' ', '$', '.' ), $text));
	}

	private function money(float $amount): string
	{
		return $this->text(wc_price($amount));
	}

	private function printable(int $id): string
	{
		$GLOBALS['wp_query']->init();
		$GLOBALS['wp_query']->set(BookingSummaryPage::QUERY_VAR, '1');
		$GLOBALS['wp_query']->set(\MHMRentiva\Admin\Frontend\Account\AccountController::get_endpoint_slug('view_booking', 'view-vehicle-booking'), (string) $id);
		BookingSummaryPage::maybe_render();
		ob_start();
		include BookingSummaryPage::template_include('/theme/index.php');
		$html = (string) ob_get_clean();
		$GLOBALS['wp_query']->init();

		return $html;
	}

	/** @return array<string, string> Every screen of My Account that speaks of this booking's money. */
	private function screens(int $id): array
	{
		return array(
			'list'      => AccountRenderer::render_bookings(),
			'detail'    => AccountRenderer::render_booking_detail($id),
			'history'   => AccountRenderer::render_payment_history(),
			'printable' => $this->printable($id),
		);
	}

	/** @return array<string, array{0: string}> */
	public static function living(): array
	{
		return array( 'waiting' => array( 'pending' ), 'approved' => array( 'confirmed' ), 'on the road' => array( 'in_progress' ) );
	}

	/** @dataProvider living */
	public function test_an_unpaid_request_reads_due_at_pickup_everywhere(string $status): void
	{
		list( $id ) = $this->request();
		$this->mine($id);
		$this->put($id, array( '_mhmrentiva_status' => $status ));

		$screens = array_map($this->text(...), $this->screens($id));

		$this->assertStringContainsString($this->money(200) . ' Due at pickup', $screens['list']);
		$this->assertStringContainsString($this->money(200) . ' due at pickup', $screens['detail']);
		$this->assertStringContainsString('Due at pickup ' . $this->money(200), $screens['detail'], 'The breakdown.');
		$this->assertStringContainsString('Due at pickup', $screens['history']);
		$this->assertStringContainsString('Due at pickup ' . $this->money(200), $screens['printable']);
		foreach ($screens as $name => $text) {
			$this->assertStringNotContainsString('Awaiting payment', $text, $name);
		}
		$card = AccountDashboardView::next_card($id);
		$this->assertSame('Due at pickup', $card['payment']['label']);
		$this->assertSame($this->money(200), $this->text( (string) $card['payment']['amount_html']));
		$this->assertNull($card['payment']['note']);
	}

	public function test_the_debt_is_told_as_it_is_now(): void
	{
		list( $id ) = $this->request();
		$this->mine($id);
		$order = $this->order_of($id);
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name('Discount');
		$fee->set_total('-50');
		$order->add_item($fee);
		$order->calculate_totals();
		$order->save();

		$screens = array_map($this->text(...), $this->screens($id));

		$this->assertStringContainsString($this->money(150) . ' Due at pickup', $screens['list']);
		$this->assertStringContainsString($this->money(150) . ' due at pickup', $screens['detail']);
		$this->assertStringContainsString('Due at pickup ' . $this->money(150), $screens['printable']);
		$this->assertStringContainsString($this->money(150), $screens['history']);
	}

	public function test_a_collected_one_reads_paid(): void
	{
		list( $id ) = $this->request();
		$this->mine($id);
		$this->assertTrue(Status::update_status($id, Status::CONFIRMED));
		$this->assertTrue(PickupPayment::mark_by_hand($id)['ok']);

		$this->assertSame(AccountPaymentSummary::PAID, AccountPaymentSummary::for_booking($id, 'confirmed')['kind']);
		$screens = array_map($this->text(...), $this->screens($id));
		$this->assertStringContainsString('Paid in full', $screens['detail']);
		$this->assertStringContainsString('Paid ' . $this->money(200), $screens['printable']);
		foreach ($screens as $name => $text) {
			$this->assertStringNotContainsStringIgnoringCase('due at pickup', $text, $name);
		}
	}

	public function test_a_closed_one_owes_nothing(): void
	{
		foreach (array( 'cancelled', 'no_show' ) as $status) {
			$id = $this->hand_made($status);
			$this->assertSame(AccountPaymentSummary::NONE, AccountPaymentSummary::for_booking($id, $status)['kind'], $status);
			$this->assertNull(RvsBreakdown::from_booking($id)['on_pickup'], $status);
		}
	}

	public function test_no_pay_button_and_no_receipt_field(): void
	{
		foreach (array( 'pending', 'confirmed', 'completed' ) as $status) {
			list( $id ) = $this->request($this->rental_data($this->pickup_vehicle()));
			$this->mine($id);
			$this->put($id, array( '_mhmrentiva_status' => $status ));

			foreach ($this->screens($id) as $name => $html) {
				$this->assertStringNotContainsString('rv-pay-remaining', $html, $name . ', ' . $status);
				$this->assertStringNotContainsString('mhm-upload-receipt', $html, $name . ', ' . $status);
				$this->assertStringNotContainsString('order-pay', $html, $name . ', ' . $status);
			}
		}
	}

	public function test_an_ordinary_booking_keeps_its_lines(): void
	{
		list( $id ) = $this->transfer();
		$this->mine($id);

		$this->assertSame(AccountPaymentSummary::AWAITING, AccountPaymentSummary::for_booking($id, 'pending')['kind']);
		$this->assertNull(RvsBreakdown::from_booking($id)['on_pickup']);
		foreach (array_map($this->text(...), $this->screens($id)) as $name => $text) {
			$this->assertStringNotContainsStringIgnoringCase('due at pickup', $text, $name);
		}
	}
}
