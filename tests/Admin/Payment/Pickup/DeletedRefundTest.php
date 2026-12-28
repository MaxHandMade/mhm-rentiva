<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Emails\Notifications\BookingNotifications;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * A refund entered on the order by mistake is deleted there: the booking of a
 * rental paid at pickup follows at once.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PickupPayment
 */
final class DeletedRefundTest extends \WP_UnitTestCase
{
	use RequestFixtures;

	private const GONE = 'was deleted from the order';

	/** @var list<string> Subjects of the e-mails to the customer. */
	private array $mails = array();

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		$this->as_administrator();
		RequestOrder::register();
		PickupPayment::register();
		BookingNotifications::register();
		add_filter(
			'pre_wp_mail',
			function ($sent, array $mail): bool {
				if (in_array($this->customer_email, (array) $mail['to'], true)) {
					$this->mails[] = (string) $mail['subject'];
				}
				return true;
			},
			10,
			2
		);
	}

	public function tearDown(): void
	{
		$this->somebody_elses = false;
		PickupPayment::run_deferred();
		RequestOrder::run_deferred();
		wp_unschedule_hook(PickupPayment::RETRY_HOOK);
		$GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE 'mhmrentiva_refund_lock_%'");
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** Rentals that are over and paid at pickup, 100 each, on one order. */
	private function over(int $vehicles = 1): array
	{
		$ids = $this->paid(...array_fill(0, $vehicles, '100'));
		foreach ($ids as $id) {
			$this->end($id);
		}

		return $ids;
	}

	private function end(int $id): void
	{
		$this->put($id, array( '_mhmrentiva_customer_email' => $this->customer_email ));
		$this->assertTrue(Status::update_status($id, Status::IN_PROGRESS) && Status::update_status($id, Status::COMPLETED), 'Fixture: the rental is over.');
	}

	private function by_hand(int $id, int $minor): void
	{
		$this->assertSame('1', Service::process($id, $minor, 'Returned early', get_current_user_id())['mhmrentiva_refund'], 'Fixture: given back by hand.');
	}

	/** @return array{0: string, 1: string, 2: int} Booking status, payment status, refunded so far. */
	private function record(int $id): array
	{
		return array( $this->meta($id, '_mhmrentiva_status'), $this->meta($id, '_mhmrentiva_payment_status'), (int) $this->meta($id, '_mhmrentiva_refunded_amount') );
	}

	private function earns(int $id): bool
	{
		wp_cache_delete($id, 'post_meta');

		return PayAtPickup::counts_as_revenue($id, $this->meta($id, '_mhmrentiva_status'), Status::revenue_statuses());
	}

	/** @return list<string> */
	private function rows(int $id): array
	{
		wp_cache_delete($id, 'post_meta');

		return array_values( (array) get_post_meta($id, PickupPayment::ORDER_REFUND_META));
	}

	public function test_a_deleted_full_refund_leaves_the_booking_paid_and_completed(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'Fixture.');
		$this->assertFalse($this->earns($id));

		$changes = $this->changes_during(static fn () => $refund->delete(true));

		$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($id));
		$this->assertSame(array( array( $id, 'refunded', 'completed' ) ), $changes);
		$this->assertTrue($this->earns($id));
		$this->assertSame(array(), $this->rows($id));
		$this->assertSame('', $this->meta($id, '_mhmrentiva_refund_txn_id'));
		$this->assertCount(1, $this->notes_about($id, self::GONE));
		$this->assertStringContainsString(self::GONE, (string) wp_json_encode(get_post_meta($id, '_mhmrentiva_booking_history', true)));

		$this->on_the_order($id, '40');
		$this->assertSame(array( 'completed', 'partially_refunded', 4000 ), $this->record($id), 'The right one can be entered.');
	}

	public function test_a_deleted_partial_refund_is_taken_off_at_once(): void
	{
		list( $id ) = $this->over();
		$this->on_the_order($id, '30');
		$second = $this->on_the_order($id, '20');

		$second->delete(true);

		$this->assertSame(array( 'completed', 'partially_refunded', 3000 ), $this->record($id));
		$this->assertCount(1, $this->rows($id));
	}

	public function test_a_refund_by_hand_stays_when_the_orders_is_deleted(): void
	{
		list( $id ) = $this->over();
		$this->by_hand($id, 2000);

		$this->on_the_order($id, '30')->delete(true);

		$this->assertSame(array( 'completed', 'partially_refunded', 2000 ), $this->record($id));
		$this->assertSame(array( '0|2000' ), $this->rows($id));
	}

	public function test_a_booking_still_refunded_in_full_stays_refunded(): void
	{
		list( $id ) = $this->over();
		$this->by_hand($id, 10000);
		$refund = $this->on_the_order($id, '50');
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'Fixture: 150 were given back of 100.');

		$changes = $this->changes_during(static fn () => $refund->delete(true));

		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id));
		$this->assertSame(array(), $changes);
		$this->assertFalse($this->earns($id));
	}

	public function test_two_refunds_of_a_whole_payment_reopen_with_the_first(): void
	{
		list( $id ) = $this->over();
		$this->on_the_order($id, '30');
		$rest = $this->on_the_order($id, '70');
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'Fixture.');

		$rest->delete(true);

		$this->assertSame(array( 'completed', 'partially_refunded', 3000 ), $this->record($id));
	}

	/** @return array<string, array{0: string}> */
	public static function storages(): array
	{
		return array(
			'order tables' => array( 'yes' ),
			'posts'        => array( 'no' ),
		);
	}

	/** @dataProvider storages */
	public function test_deleting_the_whole_order_keeps_its_refunds_on_the_booking(string $tables): void
	{
		add_filter('pre_option_woocommerce_custom_orders_table_enabled', static fn (): string => $tables);
		$this->assertSame('yes' === $tables, \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'PREMISE');
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '60')->get_id();

		$this->assertTrue($this->order_of($id)->delete(true));

		$this->assertFalse(wc_get_order($refund), 'PREMISE: WooCommerce deletes the refunds with the order.');
		$this->assertSame(array( 'completed', 'partially_refunded', 6000 ), $this->record($id), 'The customer has that money.');

		$this->by_hand($id, 3000);
		$this->assertSame(array( 'completed', 'partially_refunded', 9000 ), $this->record($id), 'And it counts with the next one.');
	}

	public function test_a_booking_the_full_refund_cancelled_stays_cancelled_and_can_be_confirmed(): void
	{
		foreach (array( true, false ) as $free) {
			list( $id ) = $this->paid('100');
			$refund     = $this->on_the_order($id, '100');
			$this->assertSame(array( 'cancelled', 'refunded', 10000 ), $this->record($id), 'Fixture: it had not started.');

			$changes = $this->changes_during(static fn () => $refund->delete(true));

			$this->assertSame(array( 'cancelled', 'paid', 0 ), $this->record($id));
			$this->assertSame(array(), $changes);
			$this->assertCount(1, $this->notes_about($id, 'To open it again, set its status to "Confirmed"'));

			if (! $free) {
				$this->take_dates_of($id);
			}
			$this->assertSame($free, Status::update_status($id, Status::CONFIRMED), RequestGate::refusal($id));
			$this->assertSame($free ? 'confirmed' : 'cancelled', $this->meta($id, '_mhmrentiva_status'));
		}
	}

	public function test_a_cancelled_booking_with_a_refund_left_is_told_to_book_anew(): void
	{
		list( $id ) = $this->paid('100');
		$this->on_the_order($id, '30');
		$rest = $this->on_the_order($id, '70');

		$rest->delete(true);

		$this->assertSame(array( 'cancelled', 'partially_refunded', 3000 ), $this->record($id));
		$this->assertCount(1, $this->notes_about($id, 'Create a new booking'));
		$this->assertCount(0, $this->notes_about($id, 'To open it again'));
		$this->assertFalse(Status::update_status($id, Status::CONFIRMED));
	}

	public function test_a_refund_deleted_before_it_settled_the_rental_cancels_nothing(): void
	{
		foreach (array( 'confirmed', 'completed' ) as $status) {
			list( $id ) = $this->paid('100');
			if ('completed' === $status) {
				$this->end($id);
			}
			// Between the payment and the rental's own status, another person deletes it.
			$delete = static function ($check, $post, $key) use ($id, &$delete) {
				if ($id === (int) $post && '_mhmrentiva_refund_reason' === $key) {
					remove_filter('update_post_metadata', $delete, 10);
					foreach (wc_get_orders(array( 'type' => 'shop_order_refund', 'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC' )) as $refund) {
						$refund->delete(true);
					}
				}
				return $check;
			};
			add_filter('update_post_metadata', $delete, 10, 3);

			$this->on_the_order($id, '100');

			$this->assertFalse(has_filter('update_post_metadata', $delete), 'PREMISE');
			$this->assertSame(array( $status, 'paid', 0 ), $this->record($id));
		}
	}

	public function test_a_rental_that_cannot_be_locked_keeps_its_status_and_staff_hears_of_it(): void
	{
		list( $id ) = $this->paid('100');
		$busy       = static fn ($query) => str_contains( (string) $query, "GET_LOCK('" . \MHMRentiva\Admin\Booking\Helpers\BookingMutex::name($id) . "'") ? 'SELECT 0' : $query;
		add_filter('query', $busy, 5);
		$this->on_the_order($id, '100');
		remove_filter('query', $busy, 5);

		$this->assertSame(array( 'confirmed', 'refunded', 10000 ), $this->record($id));
		$this->assertCount(1, $this->notes_about($id, 'refunded in full, but its status could not be changed'));
	}

	public function test_the_order_follows_its_usual_rule_after_the_deletion(): void
	{
		foreach (array( true, false ) as $other_is_over) {
			list( $id, $other ) = $this->paid('100', '100');
			$this->end($id);
			$refund = $this->on_the_order($id, '100');
			if ($other_is_over) {
				$this->end($other);
			}
			$this->order_of($id)->update_status('on-hold');
			$this->assertSame('on-hold', $this->order_of($id)->get_status(), 'Fixture.');

			$refund->delete(true);

			$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($id));
			$this->assertSame($other_is_over ? 'completed' : 'on-hold', $this->order_of($id)->get_status());
		}
	}

	public function test_deleting_twice_or_a_foreign_refund_changes_nothing(): void
	{
		list( $id ) = $this->over();
		$this->on_the_order($id, '30');
		$second = $this->on_the_order($id, '20');
		$number = $second->get_id();
		$second->delete(true);
		$before = array( $this->record($id), $this->rows($id) );

		PickupPayment::on_refund_deleted($number);
		$this->assertTrue(PickupPayment::drop_refund($id, $number), 'It no longer holds it.');
		$this->assertTrue(PickupPayment::drop_refund($id, 987654));
		$this->assertCount(1, $this->notes_about($id, self::GONE));

		// A number that only starts like the one that is still there.
		$first = (int) explode('|', $this->rows($id)[0])[0];
		PickupPayment::on_refund_deleted( (int) substr( (string) $first, 0, -1));
		PickupPayment::on_refund_deleted('nonsense');
		// The first one was not deleted, whoever says so.
		PickupPayment::on_refund_deleted($first);
		$this->assertFalse(PickupPayment::drop_refund($id, $first), 'It still holds it.');

		$shop = $this->unpaid_order(array( array( 0, '50' ) ), array( 'status' => 'completed' ));
		wc_create_refund(array( 'order_id' => $shop->get_id(), 'amount' => '50' ))->delete(true);

		$this->assertSame($before, array( $this->record($id), $this->rows($id) ));
	}

	public function test_the_customer_gets_no_mail_when_a_refund_is_deleted(): void
	{
		list( $id ) = $this->over();
		$this->assertNotSame(array(), $this->mails, 'PREMISE: a change of the status is told.');
		$refund      = $this->on_the_order($id, '100');
		$this->mails = array();

		$refund->delete(true);

		$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($id));
		$this->assertSame(array(), $this->mails);

		Status::update_status($id, Status::IN_PROGRESS);
		$this->assertCount(1, $this->mails, 'Only that change was silent.');
	}

	public function test_a_deletion_inside_an_open_transaction_is_settled_later(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$kept       = $this->on_the_order($id = $this->over()[0], '30');
		$number     = $refund->get_id();
		$first      = (int) $refund->get_parent_id();
		$booking    = (int) current(wc_get_order($first)->get_items())->get_meta('_mhmrentiva_booking_id');

		$this->somebody_elses = true;
		$refund->delete(true);
		// The other deletion is rolled back with that transaction.
		PickupPayment::on_refund_deleted($kept->get_id());
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($booking));
		PickupPayment::run_deferred();
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($booking), 'Still open.');
		$this->assertNotFalse(wp_next_scheduled(PickupPayment::RETRY_HOOK, array( $number, 1 )), 'Nor is it forgotten with the request.');
		$this->somebody_elses = false;

		$this->assertNotFalse(has_action('shutdown', array( PickupPayment::class, 'run_deferred' )));
		PickupPayment::run_deferred();

		$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($booking));
		$this->assertSame(array( 'completed', 'partially_refunded', 3000 ), $this->record($id));
	}

	public function test_a_deletion_that_could_not_be_recorded_is_told(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$refund_id  = $refund->get_id();
		$fail       = static fn ($check, $post, $key) => '_mhmrentiva_status' === $key ? false : $check;
		add_filter('update_post_metadata', $fail, 10, 3);
		$refund->delete(true);
		remove_filter('update_post_metadata', $fail, 10);

		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'All of it or nothing.');
		$this->assertCount(1, $this->rows($id));
		$this->assertCount(1, $this->notes_about($id, 'still counts it'));

		$again = array( $refund_id, 1 );
		$this->assertNotFalse(wp_next_scheduled(PickupPayment::RETRY_HOOK, $again), 'It is tried again.');
		wp_clear_scheduled_hook(PickupPayment::RETRY_HOOK, $again);
		do_action(PickupPayment::RETRY_HOOK, ...$again);

		$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($id));
		$this->assertSame(array(), $this->rows($id));
		$this->assertCount(1, $this->notes_about($id, self::GONE . ', so'));
		$this->assertFalse(wp_next_scheduled(PickupPayment::RETRY_HOOK, array( $refund_id, 2 )), 'Done.');
	}

	public function test_a_deletion_that_never_holds_is_given_up_after_a_while(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$number     = $refund->get_id();
		$fail       = static fn ($check, $post, $key) => '_mhmrentiva_status' === $key ? false : $check;
		add_filter('update_post_metadata', $fail, 10, 3);
		$refund->delete(true);
		$tries = 0;
		while ($tries < 20 && false !== wp_next_scheduled(PickupPayment::RETRY_HOOK, array( $number, $tries + 1 ))) {
			++$tries;
			wp_unschedule_hook(PickupPayment::RETRY_HOOK);
			do_action(PickupPayment::RETRY_HOOK, $number, $tries);
		}
		remove_filter('update_post_metadata', $fail, 10);

		$this->assertSame(5, $tries);
		$this->assertCount(2, $this->notes_about($id, 'still counts it'), 'Staff is told at first and at last.');
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id));
	}

	public function test_a_retry_that_meets_an_open_transaction_keeps_its_count(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$number     = $refund->get_id();
		$next       = static fn (int $attempt): bool => false !== wp_next_scheduled(PickupPayment::RETRY_HOOK, array( $number, $attempt ));

		$this->somebody_elses = true;
		$refund->delete(true);
		PickupPayment::on_refund_deleted($number, 3);
		PickupPayment::run_deferred();
		$this->assertTrue($next(4) && ! $next(1) && ! $next(0));

		wp_unschedule_hook(PickupPayment::RETRY_HOOK);
		PickupPayment::on_refund_deleted($number, 5);
		PickupPayment::run_deferred();
		$this->assertFalse($next(6) || $next(1) || $next(0), 'It ends here too.');
	}

	public function test_bookings_that_could_not_be_read_are_asked_for_again(): void
	{
		global $wpdb;
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$number     = $refund->get_id();
		$break      = static fn ($query) => str_contains( (string) $query, 'SELECT DISTINCT post_id' ) ? 'SELECT nonsense FROM nowhere_at_all' : $query;
		$shown      = $wpdb->suppress_errors(true);
		add_filter('query', $break, 5);
		$refund->delete(true);
		remove_filter('query', $break, 5);
		$wpdb->suppress_errors($shown);
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'PREMISE');

		$this->assertNotFalse(wp_next_scheduled(PickupPayment::RETRY_HOOK, array( $number, 1 )));
		do_action(PickupPayment::RETRY_HOOK, $number, 1);

		$this->assertSame(array( 'completed', 'paid', 0 ), $this->record($id));
	}

	public function test_the_next_refund_opens_a_rental_the_deleted_one_had_closed(): void
	{
		list( $id ) = $this->over();
		$refund     = $this->on_the_order($id, '100');
		$fail       = static fn ($check, $post, $key) => '_mhmrentiva_status' === $key ? false : $check;
		add_filter('update_post_metadata', $fail, 10, 3);
		$refund->delete(true);
		remove_filter('update_post_metadata', $fail, 10);
		$this->assertSame(array( 'refunded', 'refunded', 10000 ), $this->record($id), 'Fixture.');

		$changes = $this->changes_during(fn () => $this->on_the_order($id, '40'));

		$this->assertSame(array( 'completed', 'partially_refunded', 4000 ), $this->record($id));
		$this->assertSame(array( array( $id, 'refunded', 'completed' ) ), $changes);
		$this->assertTrue($this->earns($id));
	}

	public function test_a_rental_staff_closed_as_refunded_is_not_opened_by_a_deleted_part(): void
	{
		foreach (array( 'deleted', 'next refund' ) as $by) {
			list( $id ) = $this->over();
			$refund     = $this->on_the_order($id, '30');
			$this->assertTrue(Status::update_status($id, Status::REFUNDED), 'Fixture: by hand.');
			if ('deleted' === $by) {
				$refund->delete(true);
			} else {
				remove_action('woocommerce_delete_order_refund', array( PickupPayment::class, 'on_refund_deleted' ), 10);
				$refund->delete(true);
				PickupPayment::register();
				$this->on_the_order($id, '20');
			}

			$this->assertSame('refunded', $this->record($id)[0], $by);
		}
	}

	public function test_an_unmarked_booking_is_not_touched(): void
	{
		$id = $this->hand_made('confirmed', '100');
		delete_post_meta($id, PayAtPickup::META);
		$this->pickup_order(array( array( $id, '100' ) ))->payment_complete('card');
		$this->end($id);
		$refund = $this->on_the_order($id, '100');
		$before = $this->record($id);
		$this->assertSame('refunded', $before[0], 'Fixture.');

		$refund->delete(true);

		$this->assertSame($before, $this->record($id));
		$this->assertFalse(Status::can_transition(Status::REFUNDED, Status::COMPLETED));
	}
}
