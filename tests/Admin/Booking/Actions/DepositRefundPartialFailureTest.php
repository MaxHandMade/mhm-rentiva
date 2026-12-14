<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Actions;

use MHMRentiva\Admin\Booking\Actions\DepositManagementAjax;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayRegistration;
use WP_Ajax_UnitTestCase;

/**
 * A refund from the deposit screen that moved part of the money must not read
 * as a refund that moved none.
 *
 * Refunds\Service stops at the first leg that fails and records
 * partial_failure when an earlier leg already went back -- but its reply said
 * only "0", so the screen showed a red "failed" and logged `refund_failed`
 * with the whole requested amount, while money had in fact left the account.
 * The operator retrying "the failed refund" was reading the wrong fact.
 *
 * @covers \MHMRentiva\Admin\Booking\Actions\DepositManagementAjax::process_refund
 */
final class DepositRefundPartialFailureTest extends WP_Ajax_UnitTestCase
{
	use WooCommerceFixtures;
	use WooCommerceRefundGatewayRegistration;

	private int $admin_id;

	private int $booking_id;

	public function setUp(): void
	{
		parent::setUp();

		$this->require_woocommerce();
		$this->admin_id   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($this->booking_id, '_mhmrentiva_status', 'cancelled');
		update_post_meta($this->booking_id, '_mhmrentiva_payment_status', 'paid');
		update_post_meta($this->booking_id, '_mhmrentiva_payment_type', 'deposit');

		$this->register_refund_gateway_double();
		DepositManagementAjax::register();
	}

	public function tearDown(): void
	{
		$_POST = array();
		$this->unregister_refund_gateway_double();
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private function refund(): array
	{
		wp_set_current_user($this->admin_id);
		$_POST                = array(
			'nonce'      => wp_create_nonce('mhmrentiva_deposit_management_action'),
			'booking_id' => $this->booking_id,
		);
		$this->_last_response = '';

		try {
			$this->_handleAjax('mhmrentiva_deposit_process_refund');
		} catch (\WPAjaxDieContinueException | \WPAjaxDieStopException $e) {
			unset($e);
		}

		$reply = json_decode((string) $this->_last_response, true);

		return is_array($reply) ? $reply : array();
	}

	/** @return array<int, array<string, mixed>> */
	private function logs(): array
	{
		wp_cache_delete($this->booking_id, 'post_meta');
		$logs = get_post_meta($this->booking_id, '_mhmrentiva_booking_logs', true);

		// The customer's refund mail logs its own `refund_notification` row.
		return array_values(array_filter(
			is_array($logs) ? $logs : array(),
			static fn (array $row): bool => 'refund_notification' !== ( $row['action'] ?? '' )
		));
	}

	private function refuse_refunds_on(int $order_id): void
	{
		add_action(
			'woocommerce_refund_created',
			static function (int $refund_id, array $args) use ($order_id): void {
				if ((int) $args['order_id'] === $order_id) {
					throw new \RuntimeException('refused on purpose');
				}
			},
			1,
			2
		);
	}

	public function test_a_refund_that_moved_part_of_the_money_says_so(): void
	{
		$this->create_paid_order_for_booking($this->booking_id, '30');
		$second = $this->create_paid_order_for_booking($this->booking_id, '70');
		update_post_meta($this->booking_id, '_mhmrentiva_remaining_order_id', $second->get_id());
		$this->refuse_refunds_on($second->get_id());

		$reply = $this->refund();

		$this->assertTrue($reply['success'] ?? null, 'Money moved: not a flat failure.');
		$this->assertSame('warning', $reply['data']['level'] ?? null, 'The operator still has to finish the refund by hand.');

		// The successful leg logs its own `wc_refund_created` row; the screen's
		// outcome row is the one that must name what happened.
		$actions = array_column($this->logs(), 'action');
		$this->assertNotContains('refund_failed', $actions, 'Money moved: not logged as a failed refund.');
		$partial = array_values(array_filter($this->logs(), static fn (array $row): bool => 'refund_partial' === ( $row['action'] ?? '' )));
		$this->assertCount(1, $partial);
		$logs = $partial;
		$this->assertSame(30.0, (float) ( $logs[0]['data']['refund_amount'] ?? 0 ), 'The log records what moved, not what was asked.');
		$this->assertSame(100.0, (float) ( $logs[0]['data']['requested_amount'] ?? 0 ));
	}

	public function test_a_refund_that_moved_nothing_still_fails(): void
	{
		$only = $this->create_paid_order_for_booking($this->booking_id, '120');
		$this->refuse_refunds_on($only->get_id());

		$reply = $this->refund();

		$this->assertFalse($reply['success'] ?? null);
		$logs = $this->logs();
		$this->assertCount(1, $logs);
		$this->assertSame('refund_failed', $logs[0]['action'] ?? null);
	}
}
