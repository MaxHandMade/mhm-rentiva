<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Frontend\Account\AccountDashboardView;
use MHMRentiva\Admin\Frontend\Account\AccountRenderer;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Admin\Payment\WooCommerce\BankTransfer;
use MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\RequestSimulator;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * Until a bank transfer arrives, every page and e-mail the customer goes back
 * to says how much, where to and until when -- not the thank-you page alone.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\BankTransfer
 * @covers \MHMRentiva\Admin\Emails\Core\BookingMailDetails
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\RentalCheckoutLook::email_transfer_deadline
 */
final class AwaitedBankTransferTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;

	private const IBAN = 'DE89370400440532013000';

	private int $customer_id = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '1');
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 30);
		update_option('woocommerce_bacs_accounts', array(
			array(
				'account_name'   => 'Example <b>Rentals</b>',
				'account_number' => '',
				'sort_code'      => '',
				'bank_name'      => 'Example Bank',
				'iban'           => self::IBAN,
				'bic'            => 'COBADEFFXXX',
			),
		));
		$this->customer_id = (int) self::factory()->user->create(array( 'role' => 'customer' ));
		wp_set_current_user($this->customer_id);
		RequestSimulator::new_request();
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		delete_option('woocommerce_bacs_accounts');
		wp_set_current_user(0);
		RequestSimulator::new_request();
		parent::tearDown();
	}

	/** @return array{0: int, 1: \WC_Order} */
	private function deposit_booking(string $method = 'bacs', string $order_status = 'on-hold'): array
	{
		$id     = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		$pickup = ( new \DateTimeImmutable('@' . ( time() + 9 * DAY_IN_SECONDS )) )->setTimezone(wp_timezone());
		foreach (array(
			'_mhmrentiva_customer_user_id' => $this->customer_id,
			'_mhmrentiva_status'           => 'pending',
			'_mhmrentiva_payment_status'   => 'pending',
			'_mhmrentiva_payment_type'     => 'deposit',
			'_mhmrentiva_total_price'      => '2915.00',
			'_mhmrentiva_deposit_amount'   => '292.00',
			'_mhmrentiva_remaining_amount' => '2623.00',
			'_mhmrentiva_rental_days'      => '3',
			'_mhmrentiva_pickup_date'      => $pickup->format('Y-m-d'),
			'_mhmrentiva_start_time'       => '10:00',
			'_mhmrentiva_dropoff_date'     => $pickup->modify('+3 days')->format('Y-m-d'),
			'_mhmrentiva_end_time'         => '10:00',
		) as $key => $value) {
			update_post_meta($id, $key, $value);
		}

		$order = wc_create_order(array( 'customer_id' => $this->customer_id ));
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name('Deposit');
		$fee->set_total('292');
		$order->add_item($fee);
		$order->set_payment_method($method);
		$order->update_meta_data('_mhmrentiva_booking_id', $id);
		$order->calculate_totals(false);
		$order->set_status($order_status);
		$order->save();
		update_post_meta($id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return array( $id, $order );
	}

	private function confirmation(int $booking_id): string
	{
		return Templates::render_body('booking_created_customer', array( 'booking' => array( 'id' => $booking_id ) ));
	}

	private function detail(int $booking_id): string
	{
		RequestSimulator::new_request();
		return (string) AccountRenderer::render_booking_detail($booking_id, true);
	}

	public function test_what_to_send_where_and_until_when(): void
	{
		list( $id, $order ) = $this->deposit_booking();

		$awaited = BankTransfer::awaited($id);

		$this->assertIsArray($awaited);
		$this->assertSame( (string) $order->get_order_number(), $awaited['reference']);
		$this->assertStringContainsString('292', wp_strip_all_tags($awaited['to_send']['html']));
		$this->assertSame(RentalCheckoutLook::transfer_send_by($order), $awaited['send_by']);
		$this->assertNotSame('', $awaited['send_by']);
		$this->assertSame(
			array(
				array(
					'name' => 'Example Rentals',
					'rows' => array(
						array( 'label' => 'Bank', 'value' => 'Example Bank' ),
						array( 'label' => 'IBAN', 'value' => self::IBAN ),
						array( 'label' => 'BIC', 'value' => 'COBADEFFXXX' ),
					),
				),
			),
			$awaited['accounts'],
			'A field the shop left empty is not printed.'
		);
	}

	public function test_the_account_page_has_the_bank_details_until_the_money_arrives(): void
	{
		list( $id, $order ) = $this->deposit_booking();

		$html = $this->detail($id);
		$this->assertStringContainsString('rvs-account-transfer', $html);
		$this->assertStringContainsString(self::IBAN, $html);
		$this->assertStringContainsString(esc_html(RentalCheckoutLook::transfer_send_by($order)), $html);

		$order->payment_complete();
		$this->assertNull(BankTransfer::awaited($id));
		$this->assertStringNotContainsString(self::IBAN, $this->detail($id));
	}

	public function test_the_confirmation_has_the_deposit_the_rest_and_the_bank_details(): void
	{
		list( $id ) = $this->deposit_booking();

		$html = $this->confirmation($id);

		$this->assertStringContainsString(self::IBAN, $html);
		$this->assertStringContainsString('292', $html);
		$this->assertStringContainsString('2,623', $html);
		$this->assertStringContainsString('Send your transfer by: ', $html);
	}

	public function test_a_card_deposit_shows_the_money_but_no_bank(): void
	{
		list( $id ) = $this->deposit_booking('stripe', 'processing');

		$html = $this->confirmation($id);

		$this->assertNull(BankTransfer::awaited($id));
		$this->assertStringContainsString('2,623', $html);
		$this->assertStringNotContainsString(self::IBAN, $html);
		$this->assertStringNotContainsString('Send your transfer by', $html);
	}

	public function test_a_cancelled_booking_asks_for_nothing(): void
	{
		list( $id ) = $this->deposit_booking();
		update_post_meta($id, '_mhmrentiva_status', 'cancelled');

		$this->assertNull(BankTransfer::awaited($id));
		$this->assertStringNotContainsString(self::IBAN, $this->detail($id));
	}

	public function test_a_cheque_is_awaited_without_a_bank_account(): void
	{
		list( $id ) = $this->deposit_booking('cheque');
		$this->assertNull(BankTransfer::awaited($id), 'Only a bank transfer, unless the site says otherwise.');

		$methods = static fn (array $ids): array => array_merge($ids, array( 'cheque' ));
		add_filter('mhmrentiva_transfer_payment_methods', $methods);
		$awaited = BankTransfer::awaited($id);
		remove_filter('mhmrentiva_transfer_payment_methods', $methods);
		$this->assertSame(array(), $awaited['accounts']);
	}

	public function test_what_is_in_the_bin_asks_for_nothing(): void
	{
		list( $id ) = $this->deposit_booking();
		wp_trash_post($id);
		$this->assertNull(BankTransfer::awaited($id));

		list( $id, $order ) = $this->deposit_booking();
		$order->delete(false);
		$this->assertNull(BankTransfer::awaited($id));
	}

	public function test_an_amount_is_the_deposit_only_when_it_is_nothing_else(): void
	{
		list( $id, $order ) = $this->deposit_booking();
		$this->assertSame('Deposit to send', BankTransfer::awaited($id)['to_send']['label']);

		$fee = new \WC_Order_Item_Fee();
		$fee->set_name('Handling');
		$fee->set_total('50');
		$order->add_item($fee);
		$order->calculate_totals(false);
		$order->save();

		$awaited = BankTransfer::awaited($id);
		$this->assertSame('To send', $awaited['to_send']['label']);
		$this->assertStringContainsString('342', wp_strip_all_tags($awaited['to_send']['html']));
	}

	/** The shop marks the money of each booking of an order on its own. */
	public function test_an_order_of_two_bookings_asks_for_what_has_not_arrived(): void
	{
		list( $first, $order ) = $this->deposit_booking();
		list( $second )        = $this->deposit_booking();
		$order->remove_order_items();
		foreach (array( $first => '292', $second => '400' ) as $booking_id => $amount) {
			$item = new \WC_Order_Item_Product();
			$item->set_total($amount);
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id);
			$order->add_item($item);
			update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());
		}
		$order->calculate_totals(false);
		$order->save();

		$awaited = BankTransfer::awaited($first);
		$this->assertStringContainsString('692', wp_strip_all_tags($awaited['to_send']['html']));
		$this->assertSame('To send', $awaited['to_send']['label']);

		update_post_meta($first, '_mhmrentiva_payment_status', 'paid');
		$this->assertNull(BankTransfer::awaited($first));
		$this->assertStringContainsString('400', wp_strip_all_tags(BankTransfer::awaited($second)['to_send']['html']));

		// A discount beside the lines is everyone's in proportion: 292 of 692 came with 73 off, 400 with 100.
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name('Discount');
		$fee->set_total('-173');
		$order->add_item($fee);
		$order->calculate_totals(false);
		$order->save();
		$this->assertStringContainsString('300', wp_strip_all_tags(BankTransfer::awaited($second)['to_send']['html']));
	}

	private function remaining_order(int $booking_id, string $status, string $method = 'bacs', int $due_minor = 262300, string $total = '2623'): \WC_Order
	{
		$order = wc_create_order(array( 'customer_id' => $this->customer_id ));
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name('Remaining');
		$fee->set_total($total);
		$order->add_item($fee);
		$order->set_payment_method($method);
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		$order->update_meta_data('_mhmrentiva_remaining_due_minor', (string) $due_minor);
		$order->calculate_totals(false);
		$order->set_status($status);
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $order->get_id());

		return $order;
	}

	public function test_the_remaining_payment_by_transfer_has_the_bank_details_too(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		$this->assertStringNotContainsString(self::IBAN, $this->detail($id), 'The deposit is in, the remainder not asked for yet.');

		$order = $this->remaining_order($id, 'on-hold');
		$shown = BankTransfer::awaited_remaining($id);

		$this->assertIsArray($shown);
		$this->assertSame( (string) $order->get_order_number(), $shown['reference']);
		$this->assertStringContainsString('2,623', wp_strip_all_tags($shown['to_send']['html']));
		$this->assertSame('', $shown['send_by']);
		$this->assertStringContainsString(self::IBAN, $this->detail($id));
	}

	public function test_the_remainder_keeps_its_decimals_in_a_currency_that_has_none(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		update_post_meta($id, '_mhmrentiva_remaining_amount', '2623.40');
		$order = $this->remaining_order($id, 'on-hold', 'bacs', 262340, '2623.40');
		add_filter('wc_get_price_decimals', static fn (): int => 0, 20);
		\MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders(array( $order->get_id() ));
		wc_get_order($order->get_id())->get_total();

		$this->assertStringContainsString('2,623.40', wp_strip_all_tags(BankTransfer::awaited_remaining($id)['to_send']['html'] ?? ''));

		// An order made before the amount was stamped on it is compared by its total.
		$order->delete_meta_data('_mhmrentiva_remaining_due_minor');
		$order->save_meta_data();
		\MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders(array( $order->get_id() ));
		wc_get_order($order->get_id())->get_total();
		$this->assertStringContainsString('2,623.40', wp_strip_all_tags(BankTransfer::awaited_remaining($id)['to_send']['html'] ?? ''));
	}

	public function test_money_that_came_in_by_an_older_link_is_not_asked_for_again(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		$older = $this->remaining_order($id, 'pending');
		$this->remaining_order($id, 'on-hold');
		$this->assertIsArray(BankTransfer::awaited_remaining($id));

		$older->set_date_paid(time());
		$older->set_status('completed');
		$older->save();
		\MHMRentiva\Admin\Payment\Core\PaymentState::flushCache();

		$this->assertNull(BankTransfer::awaited_remaining($id));
	}

	public function test_an_unexplained_payment_stops_the_request_for_the_rest(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		$this->remaining_order($id, 'on-hold');
		$this->assertIsArray(BankTransfer::awaited_remaining($id), 'Due at pickup, paid by link.');

		update_post_meta($id, '_mhmrentiva_payment_mismatch', array( 'order_id' => 1, 'reason' => 'not_link' ));

		$this->assertNull(BankTransfer::awaited_remaining($id));
	}

	public function test_an_online_remainder_is_still_sent_after_the_return(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		$this->remaining_order($id, 'on-hold');
		update_post_meta($id, '_mhmrentiva_status', 'completed');
		$this->assertNull(BankTransfer::awaited_remaining($id), 'Due at pickup: over with the booking.');

		update_post_meta($id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		$this->assertIsArray(BankTransfer::awaited_remaining($id));

		foreach (array( 'no_show', 'cancelled', 'refunded' ) as $over) {
			update_post_meta($id, '_mhmrentiva_status', $over);
			$this->assertNull(BankTransfer::awaited_remaining($id), $over);
		}
	}

	public function test_an_order_of_another_booking_is_not_shown(): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		$order = $this->remaining_order($id, 'on-hold');
		$order->update_meta_data('_mhmrentiva_booking_id', $id + 1);
		$order->save();

		$this->assertNull(BankTransfer::awaited_remaining($id));
	}

	/** @return array<string, array{0: string, 1: string, 2: int}> */
	public static function remaining_orders_nobody_transfers(): array
	{
		return array(
			'not chosen yet'         => array( 'pending', 'bacs', 262300 ),
			'arrived'                => array( 'processing', 'bacs', 262300 ),
			'given up'               => array( 'cancelled', 'bacs', 262300 ),
			'another method'         => array( 'on-hold', 'stripe', 262300 ),
			'made for an old amount' => array( 'on-hold', 'bacs', 200000 ),
		);
	}

	/** @dataProvider remaining_orders_nobody_transfers */
	public function test_other_remaining_orders_ask_for_no_transfer(string $status, string $method, int $due_minor): void
	{
		list( $id, $deposit ) = $this->deposit_booking();
		$deposit->payment_complete();
		update_post_meta($id, '_mhmrentiva_status', 'confirmed');
		$this->remaining_order($id, $status, $method, $due_minor);

		$this->assertNull(BankTransfer::awaited_remaining($id));
	}

	public function test_the_sort_code_has_the_name_of_the_customers_country(): void
	{
		$accounts                 = get_option('woocommerce_bacs_accounts');
		$accounts[0]['sort_code'] = '062-000';
		update_option('woocommerce_bacs_accounts', $accounts);
		list( $id, $order ) = $this->deposit_booking();
		$labels             = static fn (): array => array_column(BankTransfer::awaited($id)['accounts'][0]['rows'] ?? array(), 'label', 'value');
		$this->assertSame('Sort code', $labels()['062-000']);

		$order->set_billing_country('AU');
		$order->save();

		$this->assertSame('BSB', $labels()['062-000']);
	}

	public function test_the_shops_changes_to_the_bank_fields_are_kept(): void
	{
		list( $id, $order ) = $this->deposit_booking();
		$fields             = static function (array $fields, int $order_id) use ($order): array {
			self::assertSame($order->get_id(), $order_id);
			unset($fields['bic']);
			$fields['iban']['value'] = 'GB00 TEST';
			return $fields;
		};
		add_filter('woocommerce_bacs_account_fields', $fields, 10, 2);
		$rows = BankTransfer::awaited($id)['accounts'][0]['rows'];
		remove_filter('woocommerce_bacs_account_fields', $fields, 10);

		$this->assertSame(array( 'Example Bank', 'GB00 TEST' ), array_column($rows, 'value'));
	}

	private function order_email(\WC_Order $order, bool $to_admin = false, bool $plain = false): string
	{
		ob_start();
		RentalCheckoutLook::email_transfer_deadline($order, $to_admin, $plain);
		return (string) ob_get_clean();
	}

	public function test_the_shops_own_order_email_says_until_when(): void
	{
		list( , $order ) = $this->deposit_booking();
		$line            = 'Send your transfer by: ' . RentalCheckoutLook::transfer_send_by($order);

		$this->assertNotFalse(has_action('woocommerce_email_before_order_table', array( RentalCheckoutLook::class, 'email_transfer_deadline' )));
		$this->assertStringContainsString(esc_html($line), $this->order_email($order));
		$this->assertStringNotContainsString('<', $this->order_email($order, false, true));
		$this->assertSame('', $this->order_email($order, true), 'The shop does not send itself money.');
	}

	public function test_the_order_email_is_left_alone_otherwise(): void
	{
		list( , $card ) = $this->deposit_booking('stripe');
		list( , $paid ) = $this->deposit_booking('bacs', 'processing');
		$plain_order    = wc_create_order();
		$plain_order->set_payment_method('bacs');
		$plain_order->set_status('on-hold');

		$this->assertSame('', $this->order_email($card));
		$this->assertSame('', $this->order_email($paid));
		$this->assertSame('', $this->order_email($plain_order), 'An order with no rental keeps WooCommerce\'s own e-mail.');
	}

	public function test_a_refund_nobody_has_transferred_yet_is_not_told_as_given_back(): void
	{
		list( $id, $order ) = $this->deposit_booking();
		$order->payment_complete();
		$this->assertNotWPError(wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '292' )));
		update_post_meta($id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($id, RefundStatus::META_KEY, RefundStatus::MANUAL_PENDING);

		$html = wp_strip_all_tags($this->detail($id));
		$this->assertMatchesRegularExpression('/Your refund of .*292.* will be transferred to you/', $html);
		$this->assertStringContainsString('Refund to be transferred', $html);
		$this->assertStringNotContainsString(' refunded', $html);
		$this->assertStringNotContainsString('Refunded', $html);
		$this->assertSame('Refund to be transferred', $this->history_label($id));
		$this->assertStringContainsString('will be transferred to you', AccountDashboardView::next_card($id)['payment']['label']);

		update_post_meta($id, RefundStatus::META_KEY, RefundStatus::COMPLETED_MANUALLY);
		$html = wp_strip_all_tags($this->detail($id));
		$this->assertStringContainsString('refunded', $html);
		$this->assertStringNotContainsString('to be transferred', $html);
		$this->assertSame('Refunded', $this->history_label($id));
	}

	public function test_what_the_card_already_got_back_is_told_apart(): void
	{
		list( $id, $order ) = $this->deposit_booking();
		$order->payment_complete();
		$card = wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '200' ));
		$card->set_refunded_payment(true);
		$card->save();
		wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '92' ));
		update_post_meta($id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($id, RefundStatus::META_KEY, RefundStatus::MANUAL_PENDING);

		$this->assertMatchesRegularExpression('/200.* refunded, .*92.* will be transferred to you/', wp_strip_all_tags($this->detail($id)));
	}

	private function history_label(int $booking_id): string
	{
		RequestSimulator::new_request();
		foreach (AccountRenderer::get_payment_history_data(array( 'limit' => '50' ))['data']['payments'] as $payment) {
			if ($payment['booking_id'] === $booking_id) {
				return (string) $payment['status_label'];
			}
		}
		$this->fail('The booking is not in the payment history.');
	}
}
