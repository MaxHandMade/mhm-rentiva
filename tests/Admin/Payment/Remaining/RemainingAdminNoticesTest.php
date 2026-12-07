<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Remaining\LatePayment;
use MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices;
use MHMRentiva\Admin\Payment\Remaining\RemainingHold;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;
use MHMRentiva\Tests\Support\OnlineRemainderFixtures;
use MHMRentiva\Tests\Support\WooCommerceFixtures;
use WP_UnitTestCase;

/**
 * What the administrator is told about online remainders that need a person:
 * a debt nobody will collect automatically, a hold whose 24 hours ran out, a
 * payment parked after a cancellation, a bank transfer waiting past the
 * deadline, an unpaid hand-made booking, old bookings that kept the old flow
 * and bookings whose payments cannot be told apart. Plus the booking list's
 * "Completed, not paid" filter and its counter.
 *
 * @covers \MHMRentiva\Admin\Payment\Remaining\RemainingAdminNotices
 */
final class RemainingAdminNoticesTest extends WP_UnitTestCase
{
	use WooCommerceFixtures;
	use OnlineRemainderFixtures;

	private int $admin = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->require_woocommerce();
		$this->open_committed_fixtures();

		$this->admin   = (int) self::factory()->user->create(array( 'role' => 'administrator' ));
		$this->users[] = $this->admin;
		wp_set_current_user($this->admin);
		set_current_screen('edit-mhmrentiva_booking');
		RemainingAdminNotices::reset();
	}

	public function tearDown(): void
	{
		RemainingAdminNotices::reset();
		unset($GLOBALS['current_screen']);
		$this->remove_committed_fixtures();
		parent::tearDown();
	}

	private function notices(): string
	{
		RemainingAdminNotices::reset();
		ob_start();
		RemainingAdminNotices::render();

		return (string) ob_get_clean();
	}

	/** @return array<string, list<int>> */
	private function findings(): array
	{
		RemainingAdminNotices::reset();

		return RemainingAdminNotices::findings();
	}

	public function test_a_completed_booking_that_still_owes_is_an_unpaid_debt(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);
		$html = $this->notices();
		$this->assertStringContainsString('still owes', $html);
		$this->assertStringContainsString(RemainingAdminNotices::FILTER_VAR . '=' . RemainingAdminNotices::UNPAID_DEBT, html_entity_decode($html));
	}

	public function test_the_deposit_box_names_the_unpaid_debt_of_a_handed_over_booking(): void
	{
		$owing = $this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		$open  = $this->online_booking(3 * DAY_IN_SECONDS);

		ob_start();
		\MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox::render_deposit_management(get_post($owing));
		$box = (string) ob_get_clean();
		$this->assertStringContainsString('Unpaid debt', $box);
		$this->assertStringContainsString('1,000', $box);

		ob_start();
		\MHMRentiva\Admin\Booking\Meta\BookingDepositMetaBox::render_deposit_management(get_post($open));
		$this->assertStringNotContainsString('Unpaid debt', (string) ob_get_clean(), 'Before the hand-over the deadline says it.');
	}

	public function test_an_in_progress_booking_that_still_owes_is_an_unpaid_debt(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'in_progress' ));

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);
	}

	public function test_an_open_booking_past_its_deadline_the_expiry_missed_is_an_unpaid_debt(): void
	{
		$booking_id = $this->online_booking(-3 * HOUR_IN_SECONDS);

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);
	}

	public function test_an_open_booking_whose_deposit_was_refunded_in_full_is_an_unpaid_debt(): void
	{
		// The deposit came back in full (which cancels the booking) and the
		// booking was opened again without a hold -- a status change from the
		// list or the REST API. It owes its whole total again, the expiry
		// leaves it alone (nothing paid to keep), and only a person can act.
		$booking_id = $this->online_booking(-3 * HOUR_IN_SECONDS);
		$refund     = wc_create_refund(array( 'order_id' => $this->orders[0], 'amount' => '500', 'refund_payment' => false ));
		$this->assertInstanceOf(\WC_Order_Refund::class, $refund);
		$this->assertSame('cancelled', $this->status_of($booking_id), 'PREMISE: a full refund cancels it.');
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		$this->assertSame(\MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::SKIP, \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::verdict($booking_id), 'PREMISE: the expiry skips it.');

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);

		// The box says what to do: no link can be made for it, under the same code.
		$link = \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::online_link_refusal($booking_id);
		$this->assertInstanceOf(\WP_Error::class, $link);
		$this->assertSame('mhmrentiva_remaining_records_mismatch', $link->get_error_code());
		$this->assertSame('The payment for this booking was refunded in full. Cancel this booking and create a new one to take payment again.', $link->get_error_message());
		$this->assertSame(\MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::SKIP, \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::verdict($booking_id), 'The expiry verdict is unchanged.');

		// Before its deadline, it is still the deadline's to settle.
		$ahead = $this->online_booking(3 * HOUR_IN_SECONDS);
		wc_create_refund(array( 'order_id' => $this->orders[1], 'amount' => '500', 'refund_payment' => false ));
		update_post_meta($ahead, '_mhmrentiva_status', 'confirmed');
		$this->assertNotContains($ahead, $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);
	}

	public function test_a_paid_or_pickup_booking_raises_nothing(): void
	{
		$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed', '_mhmrentiva_remaining_amount' => '0' ), '1500');
		$this->online_booking(3 * DAY_IN_SECONDS);
		$this->online_booking(-3 * DAY_IN_SECONDS, array(
			'_mhmrentiva_status'      => 'completed',
			RemainingPolicy::BOOKING_META => RemainingPolicy::PICKUP,
		));

		$this->assertSame(array(), array_filter($this->findings()));
		$this->assertSame('', $this->notices());
	}

	public function test_a_hold_whose_24_hours_ran_out_unpaid_is_reported(): void
	{
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS, array(
			RemainingHold::HOLD_META  => '1',
			RemainingHold::CAUSE_META => RemainingHold::CAUSE_ADMIN_DATE,
			RemainingHold::SINCE_META => gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS),
		));
		$this->online_booking(3 * DAY_IN_SECONDS, array(
			RemainingHold::HOLD_META  => '1',
			RemainingHold::CAUSE_META => RemainingHold::CAUSE_ADMIN_DATE,
			RemainingHold::SINCE_META => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
		));

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::OVERDUE_HOLD ]);
		$this->assertStringContainsString('24 hours', $this->notices());
	}

	public function test_a_parked_payment_is_counted(): void
	{
		$booking_id = $this->online_booking(-3 * HOUR_IN_SECONDS, array( '_mhmrentiva_status' => 'cancelled' ));
		update_post_meta($booking_id, LatePayment::META, (string) $this->orders[0]);

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::PARKED ]);
		$this->assertStringContainsString('after its booking was cancelled', $this->notices());
	}

	public function test_a_bank_transfer_waiting_past_the_deadline_is_for_the_admin(): void
	{
		$booking_id = $this->online_booking();
		$this->link_for($booking_id)->update_status('on-hold');

		$findings = $this->findings();
		$this->assertSame(array( $booking_id ), $findings[ RemainingAdminNotices::TRANSFER_PENDING ]);
		$this->assertSame(array(), $findings[ RemainingAdminNotices::UNPAID_DEBT ], 'One booking, one notice.');
		$this->assertStringContainsString('bank transfer', $this->notices());
	}

	public function test_an_unpaid_manual_booking_on_an_online_vehicle_is_reported(): void
	{
		$booking_id = $this->online_booking(
			3 * DAY_IN_SECONDS,
			array(
				'_mhmrentiva_booking_type'   => 'manual',
				'_mhmrentiva_payment_type'   => 'full',
				'_mhmrentiva_payment_status' => 'pending',
				'_mhmrentiva_deposit_amount' => '0',
			),
			null
		);
		$this->online_booking(3 * DAY_IN_SECONDS, array( '_mhmrentiva_booking_type' => 'manual' ));

		$this->assertSame(array( $booking_id ), $this->findings()[ RemainingAdminNotices::MANUAL_UNPAID ]);
		$this->assertStringContainsString('entered by hand', $this->notices());
	}

	public function test_open_bookings_made_before_the_remainder_went_online_are_counted_with_a_link(): void
	{
		$old = $this->online_booking(3 * DAY_IN_SECONDS);
		delete_post_meta($old, RemainingPolicy::BOOKING_META);
		$paid_off = $this->online_booking(3 * DAY_IN_SECONDS, array( '_mhmrentiva_remaining_amount' => '0' ));
		delete_post_meta($paid_off, RemainingPolicy::BOOKING_META);
		$vehicle = (int) get_post_meta($old, '_mhmrentiva_vehicle_id', true);
		$this->hook('mhmrentiva_vehicle_remaining_policy', static fn($policy, $vehicle_id) => (int) $vehicle_id === $vehicle ? RemainingPolicy::ONLINE : $policy, 10, 2);

		$this->assertSame(array( $old ), $this->findings()[ RemainingAdminNotices::BEFORE_ONLINE ]);
		$html = html_entity_decode($this->notices());
		$this->assertStringContainsString('before the remainder became payable online', $html);
		$this->assertStringContainsString(RemainingAdminNotices::FILTER_VAR . '=' . RemainingAdminNotices::BEFORE_ONLINE, $html);
	}

	public function test_a_booking_in_a_shared_order_is_reported_and_not_as_a_debt(): void
	{
		$booking_id = $this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		$order      = wc_get_order($this->orders[0]);
		$item       = new \WC_Order_Item_Product();
		$item->set_product($this->ensure_booking_product('500'));
		$item->set_quantity(1);
		$item->set_total(25.0);
		$order->add_item($item);
		$order->save();
		$this->assertTrue(PaymentState::forBooking($booking_id, true)->isUnattributable(), 'PREMISE');

		$findings = $this->findings();
		$this->assertSame(array( $booking_id ), $findings[ RemainingAdminNotices::RECORDS ]);
		$this->assertSame(array(), $findings[ RemainingAdminNotices::UNPAID_DEBT ]);
		$html = $this->notices();
		$this->assertStringContainsString('never cancelled automatically', $html);
		$this->assertStringContainsString('refund', $html);
	}

	public function test_a_records_hold_is_reported_as_records(): void
	{
		$booking_id = $this->online_booking(3 * DAY_IN_SECONDS, array(
			RemainingHold::HOLD_META  => '1',
			RemainingHold::CAUSE_META => RemainingHold::CAUSE_RECORDS,
			RemainingHold::SINCE_META => gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS),
		));

		$findings = $this->findings();
		$this->assertSame(array( $booking_id ), $findings[ RemainingAdminNotices::RECORDS ]);
		$this->assertSame(array(), $findings[ RemainingAdminNotices::OVERDUE_HOLD ]);
	}

	public function test_only_booking_managers_on_the_booking_screens_see_the_notices(): void
	{
		$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		$this->assertNotSame('', $this->notices(), 'PREMISE');

		$editor        = (int) self::factory()->user->create(array( 'role' => 'editor' ));
		$this->users[] = $editor;
		wp_set_current_user($editor);
		$this->assertSame('', $this->notices());

		wp_set_current_user($this->admin);
		set_current_screen('edit-post');
		$this->assertSame('', $this->notices());
	}

	public function test_completed_not_paid_filter_lists_only_those_bookings_and_counts_them(): void
	{
		$owing = $this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed', '_mhmrentiva_remaining_amount' => '0' ), '1500');
		$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'in_progress' ));

		RemainingAdminNotices::reset();
		$this->assertSame(1, RemainingAdminNotices::count(RemainingAdminNotices::COMPLETED_UNPAID));

		$query = new \WP_Query();
		$query->set('post_type', 'mhmrentiva_booking');
		$query->set(RemainingAdminNotices::FILTER_VAR, RemainingAdminNotices::COMPLETED_UNPAID);
		$GLOBALS['wp_the_query'] = $query;
		RemainingAdminNotices::apply_filter($query);
		$this->assertSame(array( $owing ), $query->get('post__in'));

		ob_start();
		RemainingAdminNotices::render_chip('http://example.org/wp-admin/edit.php?post_type=mhmrentiva_booking');
		$chip = (string) ob_get_clean();
		$this->assertStringContainsString('Completed, not paid', $chip);
		$this->assertStringContainsString('<span class="rv-bkl-chip__count">1</span>', $chip);
	}

	/**
	 * The review and parked counters count every waiting booking, so their
	 * filters must list every one of them too, not the scan's newest few.
	 */
	public function test_review_and_parked_filters_reach_every_booking_past_the_scan_limit(): void
	{
		$review = array();
		$parked = array();
		for ($i = 0; $i < 3; $i++) {
			$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
			update_post_meta($id, \MHMRentiva\Admin\Payment\Core\RefundStatus::META_KEY, \MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW);
			$review[] = $id;

			$id = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
			update_post_meta($id, LatePayment::META, '123');
			$parked[] = $id;
		}
		$ended = (int) self::factory()->post->create(array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish' ));
		update_post_meta($ended, LatePayment::META, '0');

		foreach (array( RemainingAdminNotices::REFUND_REVIEW => $review, RemainingAdminNotices::PARKED => $parked ) as $key => $expected) {
			RemainingAdminNotices::reset();
			RemainingAdminNotices::set_scan_limit(2);
			$this->assertSame(3, RemainingAdminNotices::count($key), 'PREMISE: the counter sees all three.');

			$query = new \WP_Query();
			$query->set('post_type', 'mhmrentiva_booking');
			$query->set('post_status', 'any');
			$query->set('fields', 'ids');
			$query->set('posts_per_page', -1);
			$query->set('meta_query', array( array( 'key' => 'unrelated', 'compare' => 'NOT EXISTS' ) ));
			$query->set(RemainingAdminNotices::FILTER_VAR, $key);
			$GLOBALS['wp_the_query'] = $query;
			RemainingAdminNotices::apply_filter($query);

			$found = array_map('intval', $query->get_posts());
			sort($found);
			sort($expected);
			$this->assertSame($expected, $found, $key);
		}
	}

	public function test_an_unknown_filter_value_restricts_nothing(): void
	{
		$query = new \WP_Query();
		$query->set('post_type', 'mhmrentiva_booking');
		$query->set(RemainingAdminNotices::FILTER_VAR, 'everything');
		$GLOBALS['wp_the_query'] = $query;
		RemainingAdminNotices::apply_filter($query);
		$this->assertSame('', $query->get('post__in'));
	}

	/**
	 * An open online booking whose deadline is still ahead: policy, status and
	 * deadline only, no customer, vehicle or order -- the scan must not even
	 * read it.
	 */
	private function future_open_booking(): int
	{
		$booking_id = (int) self::factory()->post->create(array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
		));
		update_post_meta($booking_id, RemainingPolicy::BOOKING_META, RemainingPolicy::ONLINE);
		update_post_meta($booking_id, '_mhmrentiva_status', 'confirmed');
		update_post_meta($booking_id, '_mhmrentiva_remaining_amount', '1000');
		update_post_meta($booking_id, \MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS));

		return $booking_id;
	}

	public function test_old_overdue_booking_found_beyond_200_newer_open_bookings(): void
	{
		$old = $this->online_booking(-3 * HOUR_IN_SECONDS);
		for ($i = 0; $i < RemainingAdminNotices::SCAN_LIMIT + 5; $i++) {
			$this->future_open_booking();
		}

		$this->assertSame(array( $old ), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ]);
		$this->assertStringNotContainsString('+ booking', $this->notices(), 'The scan did not reach its limit.');
	}

	public function test_cap_shows_plus(): void
	{
		foreach (array( 1, 2, 3 ) as $unused) {
			$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		}

		RemainingAdminNotices::reset();
		RemainingAdminNotices::set_scan_limit(2);
		ob_start();
		RemainingAdminNotices::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString('2+ bookings with an online remainder still owe', $html);

		RemainingAdminNotices::set_scan_limit(2);
		ob_start();
		RemainingAdminNotices::render_chip('http://example.org/wp-admin/edit.php?post_type=mhmrentiva_booking');
		$this->assertStringContainsString('<span class="rv-bkl-chip__count">2+</span>', (string) ob_get_clean());
	}

	public function test_just_past_deadline_within_grace_not_reported(): void
	{
		$this->online_booking(-10 * MINUTE_IN_SECONDS);

		$this->assertSame(array(), $this->findings()[ RemainingAdminNotices::UNPAID_DEBT ], 'The expiry has the first hour.');
		$this->assertSame('', $this->notices());
	}

	/**
	 * The scan's cost follows the findings, not the bookings that exist.
	 * Bound: with 3 findings on the list screen the whole scan stays under
	 * 150 queries (measured about a third of that), and 47 more open online
	 * bookings whose deadline is ahead add at most 3 (the candidate query
	 * itself does not grow; they are never read one by one).
	 */
	public function test_queries_grow_with_findings_not_candidates(): void
	{
		global $wpdb;

		$this->online_booking(-3 * DAY_IN_SECONDS, array( '_mhmrentiva_status' => 'completed' ));
		$this->online_booking(-3 * HOUR_IN_SECONDS);
		$this->online_booking(3 * DAY_IN_SECONDS, array(
			RemainingHold::HOLD_META  => '1',
			RemainingHold::CAUSE_META => RemainingHold::CAUSE_ADMIN_DATE,
			RemainingHold::SINCE_META => gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS),
		));

		$measure = function () use ($wpdb): array {
			RemainingAdminNotices::reset();
			wp_cache_flush();
			$before = (int) $wpdb->num_queries;
			$found  = RemainingAdminNotices::findings();

			return array( (int) $wpdb->num_queries - $before, count(array_merge(...array_values($found))) );
		};

		list( $with_three, $found ) = $measure();
		$this->assertSame(4, $found, 'PREMISE: three findings, the completed one also under "Completed, not paid".');
		$this->assertLessThan(150, $with_three);

		for ($i = 0; $i < 47; $i++) {
			$this->future_open_booking();
		}
		list( $with_fifty, ) = $measure();

		$this->assertLessThanOrEqual($with_three + 3, $with_fifty, sprintf('3 findings: %d queries; 50 bookings: %d.', $with_three, $with_fifty));
	}

	/** The refusals of an online booking in a mixed cart read in Turkish on a Turkish site. */
	public function test_cart_rule_refusals_are_translated(): void
	{
		// The suite has no core tr_TR pack: the switcher is told it exists.
		$switcher = $GLOBALS['wp_locale_switcher'];
		$prop     = new \ReflectionProperty($switcher, 'available_languages');
		$prop->setAccessible(true);
		$previous = (array) $prop->getValue($switcher);
		$prop->setValue($switcher, array_values(array_unique(array_merge($previous, array( 'tr_TR' )))));

		$this->assertTrue(switch_to_locale('tr_TR'), 'PREMISE: the Turkish catalogue is bundled.');
		try {
			$this->assertSame('Rezervasyon ayrıntıları', __('Booking Details', 'mhm-rentiva'), 'PREMISE: the Turkish catalogue is loaded.');
			foreach (array(
				\MHMRentiva\Admin\Payment\Remaining\RemainingCartRule::refusal_notice(),
				\MHMRentiva\Admin\Payment\Remaining\RemainingCartRule::mixed_cart_notice(),
			) as $message) {
				$this->assertNotSame('', $message);
				$this->assertStringNotContainsString('booking', $message, 'Still English: ' . $message);
			}
			// The notices' own copy too.
			$this->assertStringNotContainsString('Completed, not paid', RemainingAdminNotices::chip_label());
		} finally {
			while (is_locale_switched()) {
				restore_previous_locale();
			}
			$prop->setValue($switcher, $previous);
		}
	}
}
