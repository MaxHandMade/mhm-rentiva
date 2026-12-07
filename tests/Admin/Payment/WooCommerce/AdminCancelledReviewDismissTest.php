<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel;
use MHMRentiva\Admin\Settings\Core\SettingsCore;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_Ajax_UnitTestCase;

/**
 * A review closed through the real "No refund is due" handler is never
 * opened again by a later cancellation of the same order: the money is
 * shown on the order and in the log instead.
 *
 * @covers \MHMRentiva\Admin\Payment\WooCommerce\CancelledOrderRefundReview
 */
final class AdminCancelledReviewDismissTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;

	private int $admin_id = 0;

	private int $review_mails = 0;

	/** @var callable|null */
	private $query_hook = null;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->admin_id     = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->review_mails = 0;
		add_filter('pre_wp_mail', array( $this, 'count_mail' ), 10, 2);
		$this->query_hook = static function ($query) {
			return preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK)\b/i', (string) $query) ? 'SELECT 1' : $query;
		};
		add_filter('query', $this->query_hook);

		DepositManagementAjax::register();
	}

	public function tearDown(): void
	{
		$_POST = array();
		remove_filter('pre_wp_mail', array( $this, 'count_mail' ), 10);
		remove_filter('query', $this->query_hook);

		global $wpdb;
		$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		delete_option('mhmrentiva_settings');

		parent::tearDown();
	}

	/**
	 * @param null|bool $short
	 * @param array<string, mixed> $atts
	 */
	public function count_mail($short, $atts): bool
	{
		if (str_contains((string) ( $atts['subject'] ?? '' ), 'still holds paid money')) {
			++$this->review_mails;
		}

		return true;
	}

	public function test_reopen_dismiss_recancel_does_not_park(): void
	{
		$booking_id = $this->booking();
		update_post_meta($booking_id, '_mhmrentiva_vehicle_id', (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_vehicle', 'post_status' => 'publish' )));
		update_post_meta($booking_id, '_mhmrentiva_start_ts', time() + 3 * DAY_IN_SECONDS);
		update_post_meta($booking_id, '_mhmrentiva_end_ts', time() + 5 * DAY_IN_SECONDS);
		$order = $this->paid_order($booking_id);

		$order->update_status('cancelled');
		$this->assertSame(RefundStatus::NEEDS_REVIEW, RefundStatus::get($booking_id));
		wc_get_order($order->get_id())->update_status('processing');
		$this->assertNotSame(Status::CANCELLED, Status::get($booking_id));

		$response = $this->dismiss($booking_id);
		$this->assertTrue((bool) ( $response['success'] ?? false ), 'The real handler must close the review: ' . $this->_last_response);
		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id));

		wc_get_order($order->get_id())->update_status('cancelled');

		$this->assertSame(RefundStatus::NOT_REQUIRED, RefundStatus::get($booking_id), 'A closed review is not reopened.');
		$this->assertSame(1, $this->review_mails, 'Only the first cancellation mailed.');
		$notes = array_filter(
			wc_get_order_notes(array( 'order_id' => $order->get_id() )),
			static fn($note) => str_contains((string) $note->content, 'already has a "no refund is due" decision')
		);
		$this->assertCount(1, $notes, 'The money is shown on the order instead.');
	}

	public function test_sweep_cancelling_an_unpaid_order_does_not_park(): void
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type' => 'mhmrentiva_booking',
			'post_date' => gmdate('Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS),
		));
		update_post_meta($booking_id, '_mhmrentiva_status', 'pending');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'pending');

		$order = wc_create_order(array( 'status' => 'pending' ));
		$item  = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('300'));
		$item->set_quantity(1);
		$item->set_total(300);
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
		$order->add_item($item);
		$order->calculate_totals();
		$order->save();
		update_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', $order->get_id());

		SettingsCore::set('mhmrentiva_booking_auto_cancel_enabled', '1');
		AutoCancel::run();

		$this->assertSame('cancelled', wc_get_order($order->get_id())->get_status(), 'Premise: the sweep cancelled the unpaid order.');
		$this->assertSame('', RefundStatus::get($booking_id));
		$this->assertSame(0, $this->review_mails);
	}

	private function booking(): int
	{
		$booking_id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($booking_id, '_mhmrentiva_status', Status::CONFIRMED);
		update_post_meta($booking_id, '_mhmrentiva_payment_type', 'full');
		update_post_meta($booking_id, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($booking_id, '_mhmrentiva_customer_email', 'renter@example.com');

		return $booking_id;
	}

	private function paid_order(int $booking_id): \WC_Order
	{
		$order = $this->create_paid_order_for_booking($booking_id, '300');
		foreach ($order->get_items() as $item) {
			$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);
			$item->save();
		}

		return wc_get_order($order->get_id());
	}

	/**
	 * @return array<string, mixed>
	 */
	private function dismiss(int $booking_id): array
	{
		wp_set_current_user($this->admin_id);
		$_POST = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $booking_id,
			'reason'     => 'Kept as the cancellation fee.',
		);
		$this->_last_response = '';
		try {
			$this->_handleAjax('mhmrentiva_review_dismiss');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}
		$decoded = json_decode($this->_last_response, true);

		return is_array($decoded) ? $decoded : array();
	}
}
