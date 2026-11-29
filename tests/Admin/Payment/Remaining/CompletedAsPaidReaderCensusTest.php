<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Payment\Remaining;

use PHPUnit\Framework\TestCase;

/**
 * Every reader of a "completed" status, counted and classified.
 *
 * On a booking whose remainder is collected online, a booking that is
 * completed (the car is back) can still owe money: status transitions are
 * not blocked, and "paid" means its orders hold the total. A reader that
 * takes a completed booking, or a completed order, for money received would
 * report a debt as settled. The list below is every function in the free
 * plugin and, when its tree sits beside this one, in the add-on that names a
 * completed status -- `Status::COMPLETED`, a quoted `'completed'` /
 * `'wc-completed'`, a `woocommerce_order_status_completed` registration, or
 * the shared revenue set (`Status::revenue_statuses()`, Pro's ReportRevenue)
 * -- with what it does with it, read by hand:
 *
 *  - order paid:  counts money through the booking's orders (PaymentState,
 *                 online_due_minor(), a paid order's own status);
 *  - status meta: reads `_mhmrentiva_payment_status`, where 'completed' is a
 *                 legacy spelling of "paid", not the booking's status;
 *  - display:     a label, a colour, an option, a chip, a count shown as is;
 *  - lifecycle:   the status machine, occupancy, eligibility, a job's or a
 *                 refund's own "completed" -- no money is inferred;
 *  - booked:      sums the booked value (total price) of confirmed and
 *                 completed bookings; a revenue figure, not a paid claim;
 *  - settled:     treats a completed booking as settled. Each one is an
 *                 open question for an online booking that still owes,
 *                 listed so it is not lost.
 *
 * A new reader fails this test until it is read and added. Begins from the
 * literal names above (comments blanked): a status built at run time, or a
 * reader that only calls one of the listed functions, is not seen.
 */
final class CompletedAsPaidReaderCensusTest extends TestCase
{
	private const ORDER     = 'order paid';
	private const META      = 'status meta';
	private const DISPLAY   = 'display';
	private const LIFECYCLE = 'lifecycle';
	private const BOOKED    = 'booked';
	private const SETTLED   = 'settled';

	private const PATTERN = '/\bStatus::COMPLETED\b|\b(?:self|static)::COMPLETED\b|[\'"](?:wc-)?completed[\'"]|order_status_completed|revenue_statuses\s*\(|ReportRevenue::\w+\s*\(/';

	/** @var array<string, string> */
	private const LITE = array(
		'AccountBookingsQuery::(file scope)'               => self::LIFECYCLE, // The "past" tab's statuses.
		'AccountRenderer::get_user_payments'               => self::ORDER,     // Money received through PaymentState; the stored status speaks only without money.
		'AccountRenderer::notice_allowed_html'             => self::DISPLAY,   // PAYMENT_STATUSES: the payments list filter.
		'AddonBooking::get_addon_revenue_report'           => self::BOOKED,
		'AllowlistRegistry::(file scope)'                  => self::DISPLAY,   // Shortcode attribute values.
		'AssetManager::enqueue_admin_global_scripts'       => self::DISPLAY,
		'AutoCancel::(file scope)'                         => self::META,      // SETTLED_PAYMENT_STATUSES.
		'AutoComplete::run'                                => self::LIFECYCLE, // Writes the booking status only.
		'BookingColumns::add_booking_stats_cards'          => self::DISPLAY,
		'BookingColumns::add_completed_row_class'          => self::DISPLAY,
		'BookingColumns::get_booking_stats'                => self::LIFECYCLE, // A count of completed bookings.
		'BookingColumns::payment_status_by_booking'        => self::META,
		'BookingColumns::status_chips'                     => self::DISPLAY,
		'BookingConflicts::(file scope)'                   => self::LIFECYCLE, // Dates held.
		'BookingDepositMetaBox::render_deposit_actions'    => self::ORDER,     // Handed over or returned: online_due_minor() still shown as owed.
		'BookingDepositMetaBox::render_deposit_management' => self::DISPLAY,   // Closed booking: no deadline lines.
		'BookingEditMetaBox::render'                       => self::DISPLAY,
		'BookingMeta::auto_add_status_change_note'         => self::DISPLAY,
		'BookingNotifications::get_status_label'           => self::DISPLAY,
		'BookingState::(file scope)'                       => self::LIFECYCLE, // Personal-data erasure.
		'BookingTimeline::(file scope)'                    => self::DISPLAY,
		'BookingTimeline::for_booking'                     => self::DISPLAY,
		'CacheManager::clear_booking_cache'                => self::LIFECYCLE,
		'CancellationHandler::status_refusal'              => self::LIFECYCLE,
		'CancellationHandler::user_can_cancel'             => self::LIFECYCLE,
		'CancellationView::(file scope)'                   => self::LIFECYCLE,
		'CustomersOptimizer::get_recent_bookings'          => self::BOOKED,
		'CustomersOptimizer::sql_is_revenue'               => self::BOOKED,
		'DashboardService::booking_value_between'          => self::BOOKED,
		// Pending payments widget: leaves completed bookings out.
		'DashboardService::collect_pending_payments'       => self::SETTLED,
		'DashboardService::get_booking_stats'              => self::LIFECYCLE,
		// Pending deposits leave completed bookings out; "completed deposits" count them.
		'DashboardService::get_deposit_stats'              => self::SETTLED,
		'DashboardService::get_revenue_data'               => self::BOOKED,
		'DashboardService::get_status_breakdown'           => self::DISPLAY,
		'DashboardService::outstanding_total'              => self::META,
		'DepositManagementAjax::process_remaining_payment' => self::LIFECYCLE, // Status after a manual payment; refused on an online booking.
		'EmailPreview::build_context'                      => self::DISPLAY,
		'FleetOccupancyMatrix::(file scope)'               => self::DISPLAY,
		'FleetOccupancyMatrix::render_markup'              => self::DISPLAY,
		'Hooks::handle_status_automation'                  => self::LIFECYCLE,
		'IconConcepts::(file scope)'                       => self::DISPLAY,
		'MyBookingsWidget::register_content_controls'      => self::DISPLAY,
		'OccupancyMapService::(file scope)'                => self::LIFECYCLE,
		'OccupancyMapService::painted_statuses_csv'        => self::LIFECYCLE,
		'ParityLabels::build'                              => self::DISPLAY,
		'PaymentView::(file scope)'                        => self::META,      // Legacy 'completed' payment status reads as paid.
		'PreviewSamples::bookings_rows'                    => self::DISPLAY,
		'PreviewSamples::payment_rows'                     => self::DISPLAY,
		'QueueManager::(file scope)'                       => self::LIFECYCLE, // A job's status.
		'QueueManager::get_queue_stats'                    => self::LIFECYCLE,
		'RefundStatus::(file scope)'                       => self::LIFECYCLE, // A refund's status.
		'RefundStatus::labels'                             => self::LIFECYCLE,
		'RefundStatus::matrix'                             => self::LIFECYCLE,
		'RemainingAdminNotices::(file scope)'              => self::ORDER,     // HANDED_OVER: completed and owing is a debt.
		'RemainingAdminNotices::findings'                  => self::ORDER,
		'RemainingAdminNotices::online_candidates'         => self::ORDER,
		'RemainingHold::clear_when_paid'                   => self::ORDER,     // A paid order (processing / completed).
		'RemainingSchedule::verdict'                       => self::ORDER,     // The link order paid.
		'ReminderScheduler::should_send_reminder'          => self::LIFECYCLE,
		'ReportRepository::get_customer_spending_data'     => self::BOOKED,
		'ReportRepository::get_daily_revenue_data'         => self::BOOKED,
		'ReportRepository::get_monthly_revenue_amount'     => self::BOOKED,
		'ReportRepository::get_monthly_revenue_comparison' => self::BOOKED,
		'ReportRepository::get_payment_method_distribution' => self::BOOKED,
		'ReportRepository::get_revenue_by_period'          => self::BOOKED,
		'ReportRepository::get_top_revenue_sources'        => self::BOOKED,
		// Customer's booking view: a completed booking prints no remainder row.
		'RvsBreakdown::is_closed'                          => self::SETTLED,
		'RvsStatus::(file scope)'                          => self::DISPLAY,
		'SetupWizard::render_step_navigation'              => self::DISPLAY,   // A wizard step.
		'Status::(file scope)'                             => self::LIFECYCLE,
		'Status::allowed'                                  => self::LIFECYCLE,
		'Status::can_transition'                           => self::LIFECYCLE,
		'Status::get_color'                                => self::DISPLAY,
		'Status::get_label'                                => self::DISPLAY,
		'Status::revenue_statuses'                         => self::BOOKED,
		'VehicleColumns::get_week_strip'                   => self::DISPLAY,
		'VerifiedReviewHelper::(file scope)'               => self::LIFECYCLE, // Who may review.
		'WooCommerceBridge::apply_order_status_to_booking' => self::ORDER,
		'WooCommerceBridge::remaining_paid_earlier'        => self::ORDER,
		'WooCommerceBridge::retry_remaining_settlement'    => self::ORDER,
		'WooCommerceBridge::settle_fully_refunded_rental'  => self::LIFECYCLE,
		'WooCommerceBridge::settle_remaining_under_lock'   => self::ORDER,
		// A completed booking moves its processing or on-hold order to
		// completed; WooCommerce then stamps the order paid, and the order
		// handler writes the booking paid. On an online booking only an order
		// whose money arrived is moved (CompletingDoesNotCompleteUnpaidOrderTest);
		// on a booking paid at pickup an on-hold (unpaid bank transfer) order
		// is still moved, and the booking written paid.
		'WooCommerceBridge::sync_completed_to_wc'          => self::SETTLED,
	);

	/** @var array<string, string> */
	private const PRO = array(
		'AnalyticsService::get_vehicle_performance'          => self::LIFECYCLE, // Occupied days.
		'AnalyticsService::get_vendor_operational_metrics'   => self::LIFECYCLE, // Occupied days.
		'BackgroundProcessor::process_report_job'            => self::LIFECYCLE, // A job's status.
		'CommissionBridge::boot'                             => self::ORDER,     // Commission on the completed order's own lines.
		'ContactUnlock::statuses'                            => self::LIFECYCLE,
		'CustomerReport::get_customer_details'               => self::BOOKED,
		'CustomerReport::get_data'                           => self::BOOKED,
		'DashboardExtensions::get_transfer_summary'          => self::BOOKED,
		'DataRetentionManager::cleanup_old_bookings'         => self::LIFECYCLE,
		'Export::deliver'                                    => self::LIFECYCLE, // An export's status.
		'ListingFeeManager::register'                        => self::ORDER,     // A listing-fee order, not a booking.
		'ProIconConcepts::(file scope)'                      => self::DISPLAY,
		'ReliabilityScoreCalculator::count_completed_bookings' => self::LIFECYCLE,
		'ReportKpis::first_booking_date'                     => self::BOOKED,
		'ReportKpis::revenue_booking_count'                  => self::BOOKED,
		'ReportRevenue::statuses'                            => self::BOOKED,
		'StatusTone::booking'                                => self::DISPLAY,
		'SwapPage::view'                                     => self::LIFECYCLE,
		'TrustSection::badge_card'                           => self::DISPLAY,
		'VehicleReport::get_data'                            => self::BOOKED,
		'VehicleReport::get_vehicle_performance_trends'      => self::BOOKED,
		'VehicleReport::get_vehicle_utilization'             => self::BOOKED,
		'VendorActivity::bookings'                           => self::BOOKED,
		'VendorBadgeEligibility::explain'                    => self::LIFECYCLE,
		'VendorBookings::render_template'                    => self::DISPLAY,
		'VendorCityRevenue::last_twelve_months'              => self::BOOKED,
		'VendorManagementRestController::get_vendor_detail'  => self::DISPLAY,  // A count of commission credits.
	);

	private static function lite_src(): string
	{
		return dirname(__DIR__, 4) . '/src';
	}

	private static function pro_src(): string
	{
		return dirname(__DIR__, 5) . '/mhm-rentiva-pro/src';
	}

	public static function setUpBeforeClass(): void
	{
		require_once dirname(__DIR__, 4) . '/bin/check-payment-view-writers.php';
	}

	/**
	 * Class::function of every reader under $dir.
	 *
	 * @return list<string>
	 */
	private static function readers(string $dir): array
	{
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw    = (string) file_get_contents($file->getPathname());
			$source = mhmrentiva_pvw_strip_comments($raw);
			if (! preg_match_all(self::PATTERN, $source, $m, PREG_OFFSET_CAPTURE)) {
				continue;
			}
			$functions = mhmrentiva_pvw_functions($raw);
			foreach ($m[0] as $hit) {
				$found[ $file->getBasename('.php') . '::' . mhmrentiva_pvw_function_at($functions, (int) $hit[1]) ] = true;
			}
		}
		ksort($found);

		return array_keys($found);
	}

	/**
	 * @param array<string, string> $expected
	 */
	private function assert_census(string $dir, array $expected): void
	{
		$names = array_keys($expected);
		sort($names);

		$this->assertSame(
			$names,
			self::readers($dir),
			'A reader of a completed status was added or removed. Read whether it takes a completed booking or order for money received (order paid / status meta / display / lifecycle / booked / settled) and update the list.'
		);

		$verdicts = array( self::ORDER, self::META, self::DISPLAY, self::LIFECYCLE, self::BOOKED, self::SETTLED );
		foreach ($expected as $key => $verdict) {
			$this->assertContains($verdict, $verdicts, $key . ': unknown verdict.');
		}
	}

	public function test_every_lite_reader_of_a_completed_status_is_classified(): void
	{
		$this->assert_census(self::lite_src(), self::LITE);
	}

	public function test_every_pro_reader_of_a_completed_status_is_classified(): void
	{
		if (! is_dir(self::pro_src())) {
			$this->markTestSkipped('The add-on\'s tree is not beside this one (it never is on the free plugin\'s CI); its half of the census runs where both are checked out.');
		}

		$this->assert_census(self::pro_src(), self::PRO);
	}
}
