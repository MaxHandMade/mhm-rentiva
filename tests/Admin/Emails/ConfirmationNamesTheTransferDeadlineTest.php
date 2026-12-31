<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Emails;

use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use WP_UnitTestCase;

/**
 * The booking confirmation of a bank-transfer rental says when the transfer
 * must be approved by, the same time the thank-you page shows. Other payment
 * methods, other e-mails and a site that does not cancel unpaid bookings get
 * nothing.
 */
final class ConfirmationNamesTheTransferDeadlineTest extends WP_UnitTestCase
{
	public function setUp(): void
	{
		parent::setUp();
		if (! function_exists('wc_create_order')) {
			$this->markTestSkipped('WooCommerce is not loaded.');
		}
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '1');
		SettingsCore::set('mhmrentiva_booking_payment_deadline_minutes', 30);
	}

	public function tearDown(): void
	{
		delete_option('mhmrentiva_settings');
		parent::tearDown();
	}

	private function booking_paid_by(string $method): int
	{
		$id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($id, '_mhmrentiva_status', 'pending');
		update_post_meta($id, '_mhmrentiva_payment_status', 'pending');

		$order = wc_create_order();
		$order->set_payment_method($method);
		$order->set_total('292');
		$order->update_meta_data('_mhmrentiva_booking_id', $id);
		$order->save();
		update_post_meta($id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		return $id;
	}

	private function body(string $key, int $booking_id): string
	{
		return Templates::render_body($key, array( 'booking' => array( 'id' => $booking_id ) ));
	}

	public function test_a_bank_transfer_confirmation_names_the_date_and_time(): void
	{
		$id    = $this->booking_paid_by('bacs');
		$until = strtotime(get_post($id)->post_date_gmt . ' UTC') + 30 * MINUTE_IN_SECONDS;

		$html = $this->body('booking_created_customer', $id);

		$this->assertStringContainsString('Send your transfer by: ' . wp_date(get_option('date_format') . ' ' . get_option('time_format'), $until), $html);
		$this->assertStringContainsString('If the payment is not approved by then, the booking is cancelled automatically.', $html);
	}

	public function test_an_edited_body_keeps_the_notice(): void
	{
		update_option('mhmrentiva_booking_created_body', '<p>Our own words.</p>');
		$id = $this->booking_paid_by('bacs');

		$html = $this->body('booking_created_customer', $id);

		$this->assertStringContainsString('Our own words.', $html);
		$this->assertStringContainsString('Send your transfer by: ', $html);
		delete_option('mhmrentiva_booking_created_body');
	}

	public function test_a_full_document_body_gets_the_notice_inside_its_body(): void
	{
		update_option('mhmrentiva_booking_created_body', '<html><body><p>Full page.</p></body></html>');
		$id = $this->booking_paid_by('bacs');

		$html = $this->body('booking_created_customer', $id);

		$this->assertMatchesRegularExpression('#<p>Full page\.</p>.*Send your transfer by: .*</body>#s', $html);
		delete_option('mhmrentiva_booking_created_body');
	}

	/**
	 * The booking screen's "send e-mail" panel starts from editable_body():
	 * the operator sees the notice there and the fragment they send keeps it.
	 */
	public function test_the_manual_send_panel_starts_with_the_notice(): void
	{
		$id      = $this->booking_paid_by('bacs');
		$context = array( 'booking' => array( 'id' => $id ) );

		$fragment = Templates::editable_body('booking_created_customer', $context);

		$this->assertStringContainsString('Send your transfer by: ', $fragment);
		$this->assertSame(1, substr_count(Templates::send_body('booking_created_customer', $context, $fragment), 'Send your transfer by: '), 'Sent once, not added again.');
	}

	public function test_nothing_for_another_payment_method_or_email(): void
	{
		$card = $this->booking_paid_by('stripe');
		$bank = $this->booking_paid_by('bacs');

		$this->assertStringNotContainsString('Send your transfer by', $this->body('booking_created_customer', $card));
		$this->assertStringNotContainsString('Send your transfer by', $this->body('booking_created_admin', $bank));
	}

	public function test_nothing_when_the_site_does_not_cancel_unpaid_bookings(): void
	{
		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '0');

		$this->assertStringNotContainsString('Send your transfer by', $this->body('booking_created_customer', $this->booking_paid_by('bacs')));
	}
}
