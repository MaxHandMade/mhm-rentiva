<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Refunds;

use MHMRentiva\Admin\Booking\Helpers\CancellationHandler;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Emails\Notifications\RefundNotifications;
use MHMRentiva\Admin\Frontend\Account\AccountPaymentSummary;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\PostType as LogPostType;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayDouble;
use MHMRentiva\Tests\Support\WooCommerceRefundGatewayRegistration;
use WP_UnitTestCase;

/**
 * Spec §5.2 item 4: when one order in the operation fails, the flow stops and
 * the refunds already made are NOT rolled back -- WooCommerce has no such
 * operation. The booking must therefore carry a record saying so, or the
 * operator sees "refund failed" over money that already left.
 *
 * _mhmrentiva_refund_status had zero readers when this was written (spec
 * §5.7 / N-05). The display and the retry affordance are step 7; this task
 * guarantees the value is there to display. Named here so a later reader does
 * not mistake the silence for a defect.
 */
final class RefundPartialFailureTest extends WP_UnitTestCase
{
    use WooCommerceFixtures;
    use WooCommerceRefundGatewayRegistration;

    /** @var int */
    private $booking_id;

    /** @var int */
    private $admin_id;

    public function setUp(): void
    {
        parent::setUp();

        $this->require_woocommerce();

        $this->admin_id   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
        $this->booking_id = (int) self::factory()->post->create(array(
            'post_type'   => 'mhmrentiva_booking',
            'post_status' => 'publish',
        ));

        update_post_meta($this->booking_id, '_mhmrentiva_payment_status', 'paid');

        $this->register_refund_gateway_double();
    }

    public function tearDown(): void
    {
        $this->unregister_refund_gateway_double();

        parent::tearDown();
    }

    /**
     * create_paid_order_for_booking() never sets a payment method, so
     * wc_get_payment_gateway_by_order() returns false and modeForOrder()
     * answers MODE_MANUAL. This test was asserting 'completed' for an
     * operation in which no gateway moved a lira -- true of the write, false
     * of the world. wc-refunds.md fact 2: a manual refund is a bookkeeping
     * record, not a payment, and the operator still has to send the money.
     */
    public function test_a_manual_operation_records_manual_pending(): void
    {
        $this->create_paid_order_for_booking($this->booking_id, '120');

        Service::processFullRefund($this->booking_id, 'manual', $this->admin_id);

        $this->assertSame(
            'manual_pending',
            (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true)
        );
    }

    public function test_an_automatic_operation_records_completed(): void
    {
        $order = $this->create_paid_order_for_booking($this->booking_id, '120');

        // Opt this order into the auto path deliberately; see
        // WooCommerceRefundGatewayDouble's docblock. The gateway itself is
        // registered by the trait in setUp().
        $order->set_payment_method(WooCommerceRefundGatewayDouble::ID);
        $order->save();

        Service::processFullRefund($this->booking_id, 'auto', $this->admin_id);

        $this->assertSame(
            'completed',
            (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true),
            'Only the gateway path may claim the money has already gone back.'
        );
    }

    /**
     * Task 13 turned this test's fixture: before Task 13, the hook fired for
     * every completed/manual_pending/partial_failure/failed operation alike,
     * so a manual-mode order (no payment method, modeForOrder() -> MANUAL)
     * was enough to prove "fires on success, exactly once". Task 13 rebound
     * the event to money actually moving through the gateway
     * (auto_refunded > 0) -- a pure-manual success moves nothing through a
     * gateway and must not announce at all (see
     * RefundEventContractTest::test_a_manual_pending_operation_that_moved_gateway_money_announces_completion
     * for the mixed case, and this file's own
     * test_a_manual_operation_records_manual_pending() for the status this
     * fixture would otherwise reach). Proving "exactly once, not twice" now
     * needs a fixture that genuinely fires -- an auto-capable order -- so the
     * gateway double from WooCommerceRefundGatewayRegistration is opted into
     * here, same as test_an_automatic_operation_records_completed() above.
     */
    public function test_the_operation_announces_its_end_once(): void
    {
        $order = $this->create_paid_order_for_booking($this->booking_id, '120');
        $order->set_payment_method(WooCommerceRefundGatewayDouble::ID);
        $order->save();

        $fired = 0;
        add_action(
            'mhmrentiva_refund_completed',
            static function () use (&$fired): void {
                ++$fired;
            },
            10,
            2
        );

        Service::processFullRefund($this->booking_id, 'announce', $this->admin_id);

        $this->assertSame(1, $fired, 'Spec §5.3 step 9: one operation, one completion signal.');
    }

    /**
     * The sibling of the test above, and also turned by Task 13. Before Task
     * 13 this proved finish()'s failure branch fires the hook too (not just
     * the success branch); its fixture is a single manual-mode order refused
     * on its only leg, so refunded === 0 and auto_refunded === 0 -- nothing
     * moved anywhere, gateway or otherwise. That is now exactly the negative
     * case the money-following contract exists for: a plain 'failed'
     * operation must NOT announce (RefundEventContractTest::
     * test_a_failed_operation_that_moved_no_money_does_not_announce_completion
     * pins the same shape as part of the event contract itself). The
     * "failure branch can still announce" half of this test's original claim
     * survives in RefundEventContractTest::
     * test_a_partial_failure_that_moved_gateway_money_announces_completion,
     * where a first leg genuinely succeeds before the second one fails.
     */
    public function test_a_failure_that_moved_nothing_does_not_announce_completion(): void
    {
        $this->create_paid_order_for_booking($this->booking_id, '120');

        $fired = 0;
        add_action(
            'mhmrentiva_refund_completed',
            static function () use (&$fired): void {
                ++$fired;
            },
            10,
            2
        );

        add_action(
            'woocommerce_refund_created',
            static function (): void {
                throw new \RuntimeException('refused on purpose');
            },
            1,
            2
        );

        Service::processFullRefund($this->booking_id, 'failure still announces', $this->admin_id);

        $this->assertSame(
            0,
            $fired,
            "Nothing moved -- not through the gateway, not by hand -- so a plain 'failed' operation must not "
                . 'announce completion.'
        );
    }

    /**
     * Finding A: before this slice, mhmrentiva_refund_completed had zero
     * listeners, so a broken one could never be reached. Now that it can fire
     * real integrator code, a throw from it must not unwind the terminal
     * status finish() already wrote, nor the record of what actually
     * happened -- only the completion signal itself is allowed to fail.
     */
    public function test_a_throwing_refund_completed_listener_does_not_undo_the_terminal_status(): void
    {
        $order = $this->create_paid_order_for_booking($this->booking_id, '120');
        $order->set_payment_method(WooCommerceRefundGatewayDouble::ID);
        $order->save();

        add_action(
            'mhmrentiva_refund_completed',
            static function (): void {
                throw new \RuntimeException('listener exploded');
            },
            10,
            2
        );

        $result = Service::processFullRefund($this->booking_id, 'completed listener throws', $this->admin_id);

        $this->assertSame(
            '1',
            $result['mhmrentiva_refund'],
            'A broken mhmrentiva_refund_completed listener must not turn a completed refund into a failure return.'
        );

        $this->assertSame(
            'completed',
            (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true),
            'finish() already wrote the terminal status before the hook fired; a listener throw must not erase it.'
        );

        $this->assertSame(
            Money::toMinor('120'),
            Money::toMinor((string) wc_get_order($order->get_id())->get_total_refunded()),
            'The refund itself already happened before the hook fired.'
        );
    }

    public function test_a_leg_that_fails_after_a_successful_one_records_partial_failure(): void
    {
        $first = $this->create_paid_order_for_booking($this->booking_id, '30');

        $second = $this->create_paid_order_for_booking($this->booking_id, '70');
        update_post_meta($this->booking_id, '_mhmrentiva_remaining_order_id', $second->get_id());

        // Refuse only the second order's refund.
        //
        // There is no filter that can make wc_create_refund() return a
        // WP_Error directly. What it does have (wc-order-functions.php
        // :559-753, WC 11.0.1) is one big try/catch: any exception thrown from
        // inside it -- including from the woocommerce_refund_created action at
        // :745 -- is caught at :747, the refund object is force-deleted, and
        // the function returns new WP_Error('error', $message). Throwing at
        // priority 1 also lands ahead of WooCommerceBridge's own priority-10
        // handler, so the failed leg leaves no meta behind either.
        $fired = 0;

        add_action(
            'woocommerce_refund_created',
            static function (int $refund_id, array $args) use ($second, &$fired): void {
                if ((int) $args['order_id'] === $second->get_id()) {
                    ++$fired;
                    throw new \RuntimeException('refused on purpose');
                }
            },
            1,
            2
        );

        $result = Service::processFullRefund($this->booking_id, 'partial failure', $this->admin_id);

        $this->assertSame(1, $fired, 'Negative control: the refusal hook must actually have run.');
        $this->assertSame('0', $result['mhmrentiva_refund']);
        $this->assertSame(
            'partial_failure',
            (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true),
            'Money left the first order; reporting a flat failure would hide that.'
        );
        $this->assertSame(
            '30',
            wc_format_decimal(wc_get_order($first->get_id())->get_total_refunded(), 0),
            'The successful leg is not rolled back -- WooCommerce cannot undo a refund.'
        );
        $this->assertSame(
            Money::toMinor('30'),
            $result['mhmrentiva_refunded_minor'] ?? null,
            'The failure reply carries what this operation moved, so a caller can tell a partial refund from none.'
        );
        $this->assertSame(
            Money::toMinor('30'),
            ( $result['mhmrentiva_auto_refunded_minor'] ?? 0 ) + ( $result['mhmrentiva_manual_refunded_minor'] ?? 0 ),
            'Gateway and hand-record shares add up to the amount moved.'
        );
    }

    public function test_a_first_leg_failure_records_failed(): void
    {
        $this->create_paid_order_for_booking($this->booking_id, '120');

        $fired = 0;

        add_action(
            'woocommerce_refund_created',
            static function () use (&$fired): void {
                ++$fired;
                throw new \RuntimeException('refused on purpose');
            },
            1,
            2
        );

        Service::processFullRefund($this->booking_id, 'total failure', $this->admin_id);

        $this->assertSame(1, $fired, 'Negative control: the refusal hook must actually have run.');
        $this->assertSame(
            'failed',
            (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true),
            'Nothing moved, so this is a plain failure, not a partial one.'
        );
    }

    /**
     * A deposit paid by transfer and a remainder paid by card: the deposit is
     * recorded, to be handed over, and the card is refused once. The retry
     * moves the card's money alone, and the deposit must still be asked for.
     */
    public function test_a_retry_keeps_asking_for_the_money_to_be_handed_over(): void
    {
        list($deposit, $remainder) = $this->deposit_by_hand_remainder_by_card();

        // The card is refused twice; the second time nothing moves at all.
        WooCommerceRefundGatewayDouble::$results = array( false, false );
        Service::processFullRefund($this->booking_id, 'first try', $this->admin_id);
        $this->assertSame('partial_failure', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
        Service::processFullRefund($this->booking_id, 'second try', $this->admin_id);

        $result = Service::processFullRefund($this->booking_id, 'third try', $this->admin_id);

        $this->assertSame('1', $result['mhmrentiva_refund']);
        $this->assertSame('100', wc_format_decimal((string) ( wc_get_order($deposit)->get_total_refunded() + wc_get_order($remainder)->get_total_refunded() ), 0));
        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
    }

    /** What staff gave back from the order's own screen before is not owed once more. */
    public function test_a_retry_does_not_ask_for_what_staff_gave_back_before(): void
    {
        list($deposit, $remainder) = $this->deposit_by_hand_remainder_by_card();
        wc_create_refund(array( 'order_id' => $deposit, 'amount' => '30', 'refund_payment' => false ));

        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'first try', $this->admin_id);
        Service::processFullRefund($this->booking_id, 'second try', $this->admin_id);

        $this->assertSame('completed', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
    }

    /** Of a deposit staff gave back in part, only what the plugin recorded is asked for. */
    public function test_only_what_was_recorded_here_is_to_be_handed_over(): void
    {
        list($deposit) = $this->deposit_by_hand_remainder_by_card();
        wc_create_refund(array( 'order_id' => $deposit, 'amount' => '10', 'refund_payment' => false ));
        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'first try', $this->admin_id);
        Service::processFullRefund($this->booking_id, 'second try', $this->admin_id);

        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
        $this->assertSame(Money::toMinor('20'), PaymentState::byHand($this->booking_id));
        $this->assertSame(Money::toMinor('20'), AccountPaymentSummary::refund_to_transfer($this->booking_id, PaymentState::forBooking($this->booking_id, true)), 'So the customer reads it.');
    }

    /**
     * The card did not take it back here, so staff gave it back from the
     * order's own screen: nothing is left to refund, and the deposit is still
     * to be handed over.
     *
     * @dataProvider times_refused
     */
    public function test_a_rest_given_back_elsewhere_leaves_the_hand_transfer_open(int $times): void
    {
        list(, $remainder) = $this->deposit_by_hand_remainder_by_card();
        WooCommerceRefundGatewayDouble::$results = array_fill(0, $times, false);
        for ($i = 0; $i < $times; $i++) {
            Service::processFullRefund($this->booking_id, 'try', $this->admin_id);
        }
        wc_create_refund(array( 'order_id' => $remainder, 'amount' => '50', 'refund_payment' => false ));
        $this->assertSame(1 === $times ? 'partial_failure' : 'failed', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true), 'A part of it is still there to refund.');

        wc_create_refund(array( 'order_id' => $remainder, 'amount' => '20', 'refund_payment' => false ));
        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
        $this->assertSame(Money::toMinor('30'), PaymentState::byHand($this->booking_id));

        // Once it is handed over, the customer reads of that transfer alone.
        update_post_meta($this->booking_id, '_mhmrentiva_contact_email', 'ece@example.test');
        $sent = array();
        add_action('mhmrentiva_email_sent', static function ($key, $to, $ok, $subject, $context) use (&$sent): void {
            $sent[] = $context['amount'];
        }, 10, 5);
        RefundNotifications::notify_transferred($this->booking_id, 'EFT-1');
        $this->assertSame(array( CurrencyHelper::format_price(30.0, CurrencyHelper::get_price_decimals(), wc_get_order($remainder)->get_currency()) ), $sent);
    }

    /** @return array<string, array{0: int}> */
    public function times_refused(): array
    {
        return array( 'once' => array( 1 ), 'twice' => array( 2 ) );
    }

    /** The refund of a payment in another currency leaves money on the card: nothing is settled yet. */
    public function test_a_rest_that_cannot_be_added_up_is_not_taken_as_given_back(): void
    {
        list(, $remainder) = $this->deposit_by_hand_remainder_by_card();
        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'try', $this->admin_id);
        $order = wc_get_order($remainder);
        $order->set_currency('EUR' === $order->get_currency() ? 'GBP' : 'EUR');
        $order->save();
        wc_create_refund(array( 'order_id' => $remainder, 'amount' => '10', 'refund_payment' => false ));

        $this->assertTrue(PaymentState::forBooking($this->booking_id, true)->isMixedCurrency(), 'PREMISE');
        $this->assertSame('partial_failure', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
    }

    /**
     * WooCommerce deletes a refund whose listeners throw. The money is gone by
     * then, so its record stays whatever somebody else's listener does.
     */
    public function test_a_listener_that_fails_does_not_cost_the_refund_its_record(): void
    {
        list(, $remainder) = $this->deposit_by_hand_remainder_by_card();
        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'try', $this->admin_id);
        $log = static function (int $id, \WP_Post $post): void {
            if (LogPostType::TYPE === $post->post_type) {
                throw new \RuntimeException('A listener of the log failed, too.');
            }
        };
        $fail = static function () use ($log): void {
            add_action('save_post', $log, 10, 2);
            throw new \RuntimeException('A listener failed.');
        };
        add_action('mhmrentiva_refund_status_changed', $fail);
        $refund = wc_create_refund(array( 'order_id' => $remainder, 'amount' => '70', 'refund_payment' => false ));
        remove_action('mhmrentiva_refund_status_changed', $fail);
        remove_action('save_post', $log);

        $this->assertNotWPError($refund);
        $this->assertCount(1, wc_get_order($remainder)->get_refunds());
        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
    }

    /** The rest is given back elsewhere while another request holds the lock: that one writes the record. */
    public function test_a_rest_given_back_while_the_record_is_locked_is_settled_by_who_holds_it(): void
    {
        global $wpdb;
        list(, $remainder) = $this->deposit_by_hand_remainder_by_card();
        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'try', $this->admin_id);
        $row = array( 'option_name' => 'mhmrentiva_refund_lock_' . $this->booking_id );
        $wpdb->insert($wpdb->options, $row + array( 'option_value' => 'another:' . time(), 'autoload' => 'no' ));
        wc_create_refund(array( 'order_id' => $remainder, 'amount' => '70', 'refund_payment' => false ));
        $this->assertSame('partial_failure', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true), 'PREMISE');
        $this->assertSame(1, $wpdb->delete($wpdb->options, $row), 'The other request\'s lock is left alone.');

        Service::processFullRefund($this->booking_id, 'the one that held it', $this->admin_id);
        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
        $this->assertFalse(RefundLock::isHeld($this->booking_id));
    }

    /**
     * The same while a cancellation holds the record: it reports its own
     * refund as it went, and writes the record once it has let go.
     *
     * @dataProvider where_given_back
     */
    public function test_a_rest_given_back_while_a_cancellation_runs_is_settled_at_its_end(bool $another_request): void
    {
        list(, $remainder) = $this->deposit_by_hand_remainder_by_card();
        update_post_meta($this->booking_id, '_mhmrentiva_status', 'confirmed');
        WooCommerceRefundGatewayDouble::$results = array( false );
        $elsewhere = static function (int $id, string $to) use ($remainder, $another_request): void {
            if ('partial_failure' === $to) {
                // Another request finds the record locked, and cannot write there.
                $another_request && remove_action('woocommerce_refund_created', array( WooCommerceBridge::class, 'handle_order_refunded' ));
                wc_create_refund(array( 'order_id' => $remainder, 'amount' => '70', 'refund_payment' => false ));
            }
        };
        add_action('mhmrentiva_refund_status_changed', $elsewhere, 10, 2);
        $done = CancellationHandler::cancel_booking($this->booking_id, $this->admin_id, 'Off.', true);

        $this->assertIsArray($done);
        $this->assertCount(1, $done['problems']);
        $this->assertStringContainsString('before this failed', $done['problems'][0], 'What its own refund came to, not that the record moved.');
        $this->assertSame('manual_pending', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
        $this->assertFalse(RefundLock::isHeld($this->booking_id));
    }

    /** @return array<string, array{0: bool}> */
    public function where_given_back(): array
    {
        return array( 'by another request' => array( true ), 'by a listener in this one' => array( false ) );
    }

    /** With nothing to hand over, a rest given back elsewhere changes no record. */
    public function test_a_rest_given_back_elsewhere_asks_for_nothing_that_is_not_owed(): void
    {
        $order = $this->create_paid_order_for_booking($this->booking_id, '70');
        $order->set_payment_method(WooCommerceRefundGatewayDouble::ID);
        $order->save();
        WooCommerceRefundGatewayDouble::$results = array( false );
        Service::processFullRefund($this->booking_id, 'first try', $this->admin_id);
        wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '70', 'refund_payment' => false ));

        $this->assertSame('failed', (string) get_post_meta($this->booking_id, '_mhmrentiva_refund_status', true));
    }

    /** A record opened before refunds carried the mark still tells the customer what is to come. */
    public function test_an_older_record_still_says_what_is_to_be_transferred(): void
    {
        $order = $this->create_paid_order_for_booking($this->booking_id, '40');
        wc_create_refund(array( 'order_id' => $order->get_id(), 'amount' => '40' ));
        update_post_meta($this->booking_id, '_mhmrentiva_refund_status', 'manual_pending');

        $this->assertSame(0, PaymentState::byHand($this->booking_id), 'PREMISE');
        $this->assertSame(Money::toMinor('40'), AccountPaymentSummary::refund_to_transfer($this->booking_id, PaymentState::forBooking($this->booking_id, true)));
    }

    /** @return array{0: int, 1: int} The two orders. */
    private function deposit_by_hand_remainder_by_card(): array
    {
        $deposit   = $this->create_paid_order_for_booking($this->booking_id, '30');
        $remainder = $this->create_paid_order_for_booking($this->booking_id, '70');
        $remainder->set_payment_method(WooCommerceRefundGatewayDouble::ID);
        $remainder->save();
        update_post_meta($this->booking_id, '_mhmrentiva_remaining_order_id', $remainder->get_id());

        return array( $deposit->get_id(), $remainder->get_id() );
    }
}
