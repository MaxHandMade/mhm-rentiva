<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Pickup;

use MHMRentiva\Admin\Booking\Core\Hooks;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Customers\CustomersOptimizer;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Reports\Repository\ReportRepository;
use MHMRentiva\Admin\Utilities\Dashboard\DashboardService;
use MHMRentiva\Tests\Support\RequestFixtures;

/**
 * A rental request is revenue once its money was received. Bookings made any
 * other way count as they always did.
 *
 * Every booking of this test was made on one day long ago, so the figures of
 * that day belong to this test alone.
 *
 * @covers \MHMRentiva\Admin\Payment\Pickup\PayAtPickup
 */
final class PickupRevenueTest extends \WP_UnitTestCase
{
	use RequestFixtures;

	private const DAY      = '2019-03-06';
	private const STATUSES = array( 'pending', 'confirmed', 'in_progress', 'completed', 'cancelled', 'no_show', 'refunded' );
	private const PAYMENTS = array( 'pending', 'paid', 'partially_refunded', 'refunded' );

	/** @var int The customer all bookings belong to. */
	private int $user = 0;

	public function setUp(): void
	{
		parent::setUp();
		$this->set_up_requests();
		Hooks::register();
		$this->user = (int) self::factory()->user->create(array( 'role' => 'customer' ));
	}

	public function tearDown(): void
	{
		$this->tear_down_requests();
		parent::tearDown();
	}

	/** @param array<string, mixed> $meta */
	private function booking(string $status, string $payment, string $total, bool $marked, array $meta = array()): int
	{
		$id = (int) self::factory()->post->create(
			array( 'post_type' => 'mhmrentiva_booking', 'post_status' => 'publish', 'post_date' => self::DAY . ' 12:00:00' )
		);
		$this->put(
			$id,
			$meta + array(
				'_mhmrentiva_status'         => $status,
				'_mhmrentiva_payment_status' => $payment,
				'_mhmrentiva_total_price'    => $total,
			) + $this->owner() + ( $marked ? array( PayAtPickup::META => PayAtPickup::VALUE ) : array() )
		);

		return $id;
	}

	/** @return array<string, mixed> */
	private function owner(): array
	{
		return array(
			'_mhmrentiva_customer_user_id'    => $this->user,
			'_mhmrentiva_customer_email'      => get_userdata($this->user)->user_email,
			'_mhmrentiva_customer_first_name' => 'Jane',
			'_mhmrentiva_payment_gateway'     => 'offline',
			'_mhmrentiva_vehicle_id'          => $this->site_vehicle,
		);
	}

	/** Every screen that adds up what bookings are worth. @return array<string, float> */
	private function figures(): array
	{
		CustomersOptimizer::clear_cache();
		$first = static fn (array $rows, string $column): float => array() === $rows ? 0.0 : (float) $rows[0]->$column;
		$chart = DashboardService::get_revenue_data( (int) strtotime(self::DAY . ' 15:00:00'));
		$list  = array_column(CustomersOptimizer::get_customers_optimized(1, 100, get_userdata($this->user)->user_email)['customers'], 'total_spent', 'id');

		return array(
			'month'          => ReportRepository::get_monthly_revenue_amount('2019-03-01', '2019-04-01'),
			'daily'          => $first(ReportRepository::get_daily_revenue_data(self::DAY, self::DAY), 'revenue'),
			'method'         => $first(ReportRepository::get_payment_method_distribution(self::DAY, self::DAY), 'revenue'),
			'months'         => $first(ReportRepository::get_monthly_revenue_comparison(self::DAY, self::DAY), 'revenue'),
			'period'         => $first(ReportRepository::get_revenue_by_period(self::DAY, self::DAY), 'revenue'),
			'vehicles'       => $first(ReportRepository::get_top_revenue_sources(self::DAY, self::DAY), 'revenue'),
			'customers'      => $first(ReportRepository::get_customer_spending_data(self::DAY, self::DAY), 'total_spent'),
			'dashboard'      => DashboardService::booking_value_between(self::DAY . ' 00:00:00', self::DAY . ' 23:59:59'),
			'chart day'      => (float) array_column($chart['daily_data'], 'revenue', 'date')[ self::DAY ],
			'chart week'     => (float) $chart['weekly_total'],
			'last week'      => (float) DashboardService::get_revenue_data( (int) strtotime(self::DAY . ' 15:00:00 +7 days'))['last_weekly_total'],
			'customer list'  => $this->amount( (string) ( $list[ $this->user ] ?? '' )),
			'customer panel' => $this->amount( (string) ( CustomersOptimizer::get_customer_details_optimized($this->user)['total_spent'] ?? '' )),
		);
	}

	private function amount(string $price): float
	{
		return (float) preg_replace('/[^0-9.]/', '', html_entity_decode($price));
	}

	private function assert_every_figure(float $expected, string $when): void
	{
		$figures = $this->figures();
		$this->assertSame(array_fill_keys(array_keys($figures), $expected), $figures, $when);
	}

	public function test_a_request_earns_nothing_until_it_is_paid(): void
	{
		global $wpdb;
		foreach (array( Status::revenue_statuses(), array( 'confirmed', 'in_progress', 'completed' ) ) as $statuses) {
			foreach (self::STATUSES as $status) {
				foreach (self::PAYMENTS as $payment) {
					foreach (array( true, false ) as $marked) {
						$id       = $this->booking($status, $payment, '100', $marked);
						$expected = $marked
							? in_array($status, array( 'confirmed', 'in_progress', 'completed' ), true) && in_array($payment, array( 'paid', 'partially_refunded' ), true)
							: in_array($status, $statuses, true);
						$rule     = PayAtPickup::revenue_sql('p.ID', 'st.meta_value', $statuses);
						$found    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = '_mhmrentiva_status' WHERE p.ID = {$id} AND {$rule}"); // phpcs:ignore WordPress.DB
						$what     = ( $marked ? 'request' : 'other booking' ) . " {$status}/{$payment}";
						$this->assertSame($expected, 1 === $found, "SQL: {$what}");
						$this->assertSame($expected, PayAtPickup::counts_as_revenue($id, $status, $statuses), "PHP: {$what}");
					}
				}
			}
		}
	}

	public function test_the_rule_takes_column_names_only(): void
	{
		foreach (array( array( 'p.ID', "s.meta_value) OR (1=1" ), array( 'p.ID OR 1', 's.meta_value' ) ) as $columns) {
			try {
				PayAtPickup::revenue_sql($columns[0], $columns[1], Status::revenue_statuses());
				$this->fail('Refused: ' . implode(', ', $columns));
			} catch (\InvalidArgumentException $e) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function test_no_status_at_all_counts_no_other_booking(): void
	{
		$id = $this->booking('confirmed', 'paid', '100', false);

		$this->assertFalse(PayAtPickup::counts_as_revenue($id, 'confirmed', array()));
		$this->assertStringNotContainsString('IN ()', PayAtPickup::revenue_sql('p.ID', 's.meta_value', array()));
	}

	public function test_every_money_screen_moves_when_the_payment_is_marked(): void
	{
		global $wpdb;
		$id = $this->hand_made('pending', '200');
		$this->put($id, $this->owner());
		$wpdb->update($wpdb->posts, array( 'post_date' => self::DAY . ' 12:00:00' ), array( 'ID' => $id ));
		clean_post_cache($id);
		$this->assert_every_figure(0.0, 'Sent.');

		$this->assertTrue(Status::update_status($id, 'confirmed', 0));
		$this->assert_every_figure(0.0, 'Approved.');

		$this->assertTrue(Status::update_status($id, 'in_progress', 0));
		$this->assert_every_figure(0.0, 'Handed over.');

		PickupPayment::mark_by_hand($id);
		$this->assertSame('paid', $this->meta($id, '_mhmrentiva_payment_status'), 'Fixture: paid.');
		$this->assert_every_figure(200.0, 'Paid.');

		$this->put($id, array( '_mhmrentiva_status' => 'cancelled' ));
		$this->assert_every_figure(0.0, 'Cancelled.');
	}

	/** The expected figures were measured before requests had a rule of their own. */
	public function test_figures_of_unmarked_bookings_do_not_move(): void
	{
		foreach (self::STATUSES as $i => $status) {
			foreach (self::PAYMENTS as $j => $payment) {
				$this->booking($status, $payment, (string) ( ( $i + 1 ) * 100 + $j ), false);
			}
		}

		$figures = $this->figures();
		$this->assertSame(
			array(
				'month'          => 2412.0,
				'daily'          => 2412.0,
				'method'         => 2412.0,
				'months'         => 2412.0,
				'period'         => 2412.0,
				'vehicles'       => 2412.0,
				'customers'      => 2412.0,
				'dashboard'      => 3618.0,
				'chart day'      => 2412.0,
				'chart week'     => 2412.0,
				'last week'      => 2412.0,
				'customer list'  => 2412.0,
				'customer panel' => 2412.0,
			),
			$figures
		);
		$this->assertSame(2006.0, (float) ReportRepository::get_daily_cancelled_data(self::DAY, self::DAY)[0]->revenue);

		foreach (self::STATUSES as $status) {
			$this->booking($status, 'pending', '5000', true);
		}
		$this->assertSame($figures, $this->figures(), 'Unpaid requests change none of them.');
	}

	public function test_revenue_is_the_booking_total_not_the_amount_collected(): void
	{
		$this->booking('completed', 'paid', '100', true, array( '_mhmrentiva_collected_amount' => '80' ));

		$this->assert_every_figure(100.0, 'A coupon is not taken off here, as for every other booking.');
	}

	public function test_the_customers_recent_list_says_which_booking_counts(): void
	{
		$expected = array(
			$this->booking('confirmed', 'pending', '100', true)   => false,
			$this->booking('in_progress', 'paid', '100', true)    => true,
			$this->booking('completed', 'refunded', '100', true)  => false,
			$this->booking('confirmed', 'pending', '100', false)  => true,
			$this->booking('in_progress', 'paid', '100', false)   => false,
		);

		$seen = array_column(CustomersOptimizer::get_recent_bookings(get_userdata($this->user)->user_email, 10, 0, $this->user), 'counted', 'id');
		ksort($seen);
		$this->assertSame($expected, $seen);
	}

	public function test_a_leftover_second_status_row_does_not_double_an_unmarked_booking(): void
	{
		add_post_meta($this->booking('confirmed', 'paid', '100', false), '_mhmrentiva_status', 'cancelled');

		$this->assert_every_figure(100.0, 'Counted once.');
	}
}
