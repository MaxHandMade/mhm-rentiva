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
 * completed status -- a `COMPLETED` constant of any class (`Status`, an
 * alias such as `BookingStatus`, `self`, WooCommerce's `OrderStatus`), a
 * quoted `'completed'` / `'wc-completed'`, a
 * `woocommerce_order_status_completed` registration, or the shared revenue
 * set (`Status::revenue_statuses()`, Pro's ReportRevenue) -- with what it
 * does with it, read by hand:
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
 * Each entry is `Dir/File::function` under the tree's `src/` (two classes
 * of the same name in different folders stay apart) and pins how many
 * times the function names a completed status. A new reader fails this
 * test until it is read and added -- a new function, and a new mention
 * inside a function already listed, since its count moves: re-read the
 * function, then update the count. Begins from the literal names above
 * (comments blanked): a status built at run time, or a reader that only
 * calls one of the listed functions, is not seen.
 */
final class CompletedAsPaidReaderCensusTest extends TestCase
{
	private const ORDER     = 'order paid';
	private const META      = 'status meta';
	private const DISPLAY   = 'display';
	private const LIFECYCLE = 'lifecycle';
	private const BOOKED    = 'booked';
	private const SETTLED   = 'settled';

	private const PATTERN = '/\b\w+::COMPLETED\b|[\'"](?:wc-)?completed[\'"]|order_status_completed|revenue_statuses\s*\(|ReportRevenue::\w+\s*\(/';

	/** @var array<string, array{0: string, 1: int}> */
	private const LITE = array(
		'Admin/Booking/Actions/DepositManagementAjax::process_remaining_payment'       => array( self::LIFECYCLE, 1 ), // Status after a manual payment; refused on an online booking.
		'Admin/Booking/Addons/AddonBooking::get_addon_revenue_report'                  => array( self::BOOKED, 1 ),
		'Admin/Booking/Core/Hooks::handle_status_automation'                           => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/PaymentView::(file scope)'                                 => array( self::META, 1 ), // Legacy 'completed' payment status reads as paid.
		'Admin/Booking/Core/Status::(file scope)'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/Status::allowed'                                           => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/Status::can_transition'                                    => array( self::LIFECYCLE, 4 ),
		'Admin/Booking/Core/Status::get_color'                                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Core/Status::get_label'                                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Core/Status::revenue_statuses'                                  => array( self::BOOKED, 2 ),
		'Admin/Booking/Helpers/BookingConflicts::(file scope)'                         => array( self::LIFECYCLE, 1 ), // Dates held.
		'Admin/Booking/Helpers/CancellationHandler::status_refusal'                    => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Helpers/CancellationHandler::user_can_cancel'                   => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/ListTable/BookingColumns::add_booking_stats_cards'              => array( self::DISPLAY, 2 ),
		'Admin/Booking/ListTable/BookingColumns::add_completed_row_class'              => array( self::DISPLAY, 1 ),
		'Admin/Booking/ListTable/BookingColumns::get_booking_stats'                    => array( self::LIFECYCLE, 4 ), // A count of completed bookings.
		'Admin/Booking/ListTable/BookingColumns::payment_status_by_booking'            => array( self::META, 1 ),
		'Admin/Booking/ListTable/BookingColumns::status_chips'                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Meta/BookingDepositMetaBox::render_deposit_actions'             => array( self::ORDER, 1 ), // Handed over or returned: online_due_minor() still shown as owed.
		'Admin/Booking/Meta/BookingDepositMetaBox::render_deposit_management'          => array( self::DISPLAY, 1 ), // Closed booking: no deadline lines.
		'Admin/Booking/Meta/BookingEditMetaBox::render'                                => array( self::DISPLAY, 2 ),
		'Admin/Booking/Meta/BookingMeta::auto_add_status_change_note'                  => array( self::DISPLAY, 1 ),
		'Admin/Core/AssetManager::enqueue_admin_global_scripts'                        => array( self::DISPLAY, 1 ),
		'Admin/Core/IconConcepts::(file scope)'                                        => array( self::DISPLAY, 2 ),
		'Admin/Core/ListTable/FleetOccupancyMatrix::(file scope)'                      => array( self::DISPLAY, 1 ),
		'Admin/Core/ListTable/FleetOccupancyMatrix::render_markup'                     => array( self::DISPLAY, 1 ),
		'Admin/Core/Utilities/CacheManager::clear_booking_cache'                       => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/OccupancyMapService::(file scope)'                       => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/OccupancyMapService::painted_statuses_csv'               => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/QueueManager::(file scope)'                              => array( self::LIFECYCLE, 1 ), // A job's status.
		'Admin/Core/Utilities/QueueManager::get_queue_stats'                           => array( self::LIFECYCLE, 1 ),
		'Admin/Customers/CustomersOptimizer::get_recent_bookings'                      => array( self::BOOKED, 1 ),
		'Admin/Customers/CustomersOptimizer::sql_is_revenue'                           => array( self::BOOKED, 1 ),
		'Admin/Emails/Notifications/BookingNotifications::get_status_label'            => array( self::DISPLAY, 1 ),
		'Admin/Emails/Notifications/ReminderScheduler::should_send_reminder'           => array( self::LIFECYCLE, 1 ),
		'Admin/Emails/Templates/EmailPreview::build_context'                           => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Account/AccountBookingsQuery::(file scope)'                    => array( self::LIFECYCLE, 1 ), // The "past" tab's statuses.
		'Admin/Frontend/Account/AccountRenderer::get_user_payments'                    => array( self::ORDER, 4 ), // Money received through PaymentState; the stored status speaks only without money.
		'Admin/Frontend/Account/AccountRenderer::notice_allowed_html'                  => array( self::DISPLAY, 1 ), // PAYMENT_STATUSES: the payments list filter.
		'Admin/Frontend/Account/BookingTimeline::(file scope)'                         => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Account/BookingTimeline::for_booking'                          => array( self::DISPLAY, 5 ),
		'Admin/Frontend/Account/CancellationView::(file scope)'                        => array( self::LIFECYCLE, 1 ),
		// Customer's booking view: a completed booking prints no remainder row.
		'Admin/Frontend/Shortcodes/Rvs/RvsBreakdown::is_closed'                        => array( self::SETTLED, 1 ),
		'Admin/Frontend/Shortcodes/Rvs/RvsStatus::(file scope)'                        => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Widgets/Base/ParityLabels::build'                              => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Widgets/Elementor/MyBookingsWidget::register_content_controls' => array( self::DISPLAY, 1 ),
		'Admin/Payment/Core/RefundStatus::(file scope)'                                => array( self::LIFECYCLE, 1 ), // A refund's status.
		'Admin/Payment/Core/RefundStatus::labels'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Payment/Core/RefundStatus::matrix'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Payment/Refunds/Service::finish'                                        => array( self::LIFECYCLE, 1 ), // A refund's own status (RefundStatus::COMPLETED).
		'Admin/Payment/Remaining/RemainingAdminNotices::(file scope)'                  => array( self::ORDER, 1 ), // HANDED_OVER: completed and owing is a debt.
		'Admin/Payment/Remaining/RemainingAdminNotices::findings'                      => array( self::ORDER, 1 ),
		'Admin/Payment/Remaining/RemainingAdminNotices::online_candidates'             => array( self::ORDER, 1 ),
		'Admin/Payment/Remaining/RemainingHold::clear_when_paid'                       => array( self::ORDER, 1 ), // A paid order (processing / completed).
		'Admin/Payment/Remaining/RemainingSchedule::verdict'                           => array( self::ORDER, 1 ), // The link order paid.
		'Admin/Payment/WooCommerce/WooCommerceBridge::apply_order_status_to_booking'   => array( self::ORDER, 4 ),
		'Admin/Payment/WooCommerce/WooCommerceBridge::remaining_paid_earlier'          => array( self::ORDER, 1 ),
		'Admin/Payment/WooCommerce/WooCommerceBridge::retry_remaining_settlement'      => array( self::ORDER, 1 ),
		'Admin/Payment/WooCommerce/WooCommerceBridge::settle_fully_refunded_rental'    => array( self::LIFECYCLE, 1 ),
		'Admin/Payment/WooCommerce/WooCommerceBridge::settle_remaining_under_lock'     => array( self::ORDER, 1 ),
		// A completed booking moves its processing or on-hold order to
		// completed; WooCommerce then stamps the order paid, and the order
		// handler writes the booking paid. On an online booking only an order
		// whose money arrived is moved (CompletingDoesNotCompleteUnpaidOrderTest);
		// on a booking paid at pickup an on-hold (unpaid bank transfer) order
		// is still moved, and the booking written paid.
		'Admin/Payment/WooCommerce/WooCommerceBridge::sync_completed_to_wc'            => array( self::SETTLED, 3 ),
		'Admin/PostTypes/Maintenance/AutoCancel::(file scope)'                         => array( self::META, 1 ), // SETTLED_PAYMENT_STATUSES.
		'Admin/PostTypes/Maintenance/AutoComplete::run'                                => array( self::LIFECYCLE, 1 ), // Writes the booking status only.
		'Admin/Privacy/BookingState::(file scope)'                                     => array( self::LIFECYCLE, 1 ), // Personal-data erasure.
		'Admin/Reports/Repository/ReportRepository::get_customer_spending_data'        => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_daily_revenue_data'            => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_monthly_revenue_amount'        => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_monthly_revenue_comparison'    => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_payment_method_distribution'   => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_revenue_by_period'             => array( self::BOOKED, 1 ),
		'Admin/Reports/Repository/ReportRepository::get_top_revenue_sources'           => array( self::BOOKED, 1 ),
		'Admin/Setup/SetupWizard::render_step_navigation'                              => array( self::DISPLAY, 1 ), // A wizard step.
		'Admin/Utilities/Dashboard/DashboardService::booking_value_between'            => array( self::BOOKED, 1 ),
		// Pending payments widget: leaves completed bookings out.
		'Admin/Utilities/Dashboard/DashboardService::collect_pending_payments'         => array( self::SETTLED, 1 ),
		'Admin/Utilities/Dashboard/DashboardService::get_booking_stats'                => array( self::LIFECYCLE, 2 ),
		// Pending deposits leave completed bookings out; "completed deposits" count them.
		'Admin/Utilities/Dashboard/DashboardService::get_deposit_stats'                => array( self::SETTLED, 2 ),
		'Admin/Utilities/Dashboard/DashboardService::get_revenue_data'                 => array( self::BOOKED, 3 ),
		'Admin/Utilities/Dashboard/DashboardService::get_status_breakdown'             => array( self::DISPLAY, 1 ),
		'Admin/Utilities/Dashboard/DashboardService::outstanding_total'                => array( self::META, 1 ),
		'Admin/Vehicle/Helpers/VerifiedReviewHelper::(file scope)'                     => array( self::LIFECYCLE, 1 ), // Who may review.
		'Admin/Vehicle/ListTable/VehicleColumns::get_week_strip'                       => array( self::DISPLAY, 1 ),
		'Core/Attribute/AllowlistRegistry::(file scope)'                               => array( self::DISPLAY, 2 ), // Shortcode attribute values.
		'Frontend/PreviewSamples::bookings_rows'                                       => array( self::DISPLAY, 1 ),
		'Frontend/PreviewSamples::payment_rows'                                        => array( self::DISPLAY, 1 ),
	);

	/** @var array<string, array{0: string, 1: int}> */
	private const PRO = array(
		'Admin/Core/ProIconConcepts::(file scope)'                            => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Shortcodes/Account/VendorBookings::render_template'   => array( self::DISPLAY, 2 ),
		'Admin/Messages/Core/ContactUnlock::statuses'                         => array( self::LIFECYCLE, 1 ),
		'Admin/Privacy/DataRetentionManager::cleanup_old_bookings'            => array( self::LIFECYCLE, 1 ),
		'Admin/Reports/BackgroundProcessor::process_report_job'               => array( self::LIFECYCLE, 1 ), // A job's status.
		'Admin/Reports/BusinessLogic/CustomerReport::get_customer_details'    => array( self::BOOKED, 1 ),
		'Admin/Reports/BusinessLogic/CustomerReport::get_data'                => array( self::BOOKED, 1 ),
		'Admin/Reports/BusinessLogic/ReportKpis::first_booking_date'          => array( self::BOOKED, 1 ),
		'Admin/Reports/BusinessLogic/ReportKpis::revenue_booking_count'       => array( self::BOOKED, 1 ),
		'Admin/Reports/BusinessLogic/ReportRevenue::statuses'                 => array( self::BOOKED, 2 ),
		'Admin/Transfer/Swap/SwapPage::view'                                  => array( self::LIFECYCLE, 1 ),
		'Admin/Utilities/Export/Export::deliver'                              => array( self::LIFECYCLE, 1 ), // An export's status.
		'Admin/Vehicle/ListingFeeManager::register'                           => array( self::ORDER, 1 ), // A listing-fee order, not a booking.
		'Admin/Vehicle/ReliabilityScoreCalculator::count_completed_bookings'  => array( self::LIFECYCLE, 1 ),
		'Admin/Vehicle/Reports/VehicleReport::get_data'                       => array( self::BOOKED, 2 ),
		'Admin/Vehicle/Reports/VehicleReport::get_vehicle_performance_trends' => array( self::BOOKED, 1 ),
		'Admin/Vehicle/Reports/VehicleReport::get_vehicle_utilization'        => array( self::BOOKED, 1 ),
		'Admin/Vendor/Panel/Sections/TrustSection::badge_card'                => array( self::DISPLAY, 1 ),
		'Admin/Vendor/Panel/StatusTone::booking'                              => array( self::DISPLAY, 1 ),
		'Admin/Vendor/Profile/VendorActivity::bookings'                       => array( self::BOOKED, 1 ),
		'Admin/Vendor/Profile/VendorBadgeEligibility::explain'                => array( self::LIFECYCLE, 3 ),
		'Admin/Vendor/REST/VendorManagementRestController::get_vendor_detail' => array( self::DISPLAY, 1 ), // A count of commission credits.
		'Admin/Vendor/VendorCityRevenue::last_twelve_months'                  => array( self::BOOKED, 1 ),
		'Core/Financial/AnalyticsService::get_vehicle_performance'            => array( self::LIFECYCLE, 1 ), // Occupied days.
		'Core/Financial/AnalyticsService::get_vendor_operational_metrics'     => array( self::LIFECYCLE, 1 ), // Occupied days.
		'Integrations/WooCommerce/CommissionBridge::boot'                     => array( self::ORDER, 1 ), // Commission on the completed order's own lines.
		'Pro/Extensions/DashboardExtensions::get_transfer_summary'            => array( self::BOOKED, 1 ),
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
	 * Dir/File::function => how many times it names a completed status, for
	 * every reader under $dir.
	 *
	 * @return array<string, int>
	 */
	private static function readers(string $dir): array
	{
		$found    = array();
		$root     = (string) realpath($dir);
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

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
			$relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1, -4));
			foreach ($m[0] as $hit) {
				$key           = $relative . '::' . mhmrentiva_pvw_function_at($functions, (int) $hit[1]);
				$found[ $key ] = ( $found[ $key ] ?? 0 ) + 1;
			}
		}
		ksort($found);

		return $found;
	}

	/**
	 * @param array<string, array{0: string, 1: int}> $expected
	 */
	private function assert_census(string $dir, array $expected): void
	{
		$counts = array_map(static fn(array $row): int => $row[1], $expected);
		ksort($counts);

		$this->assertSame(
			$counts,
			self::readers($dir),
			'A reader of a completed status was added or removed, or a listed function now names a completed status more or fewer times. Read whether it takes a completed booking or order for money received (order paid / status meta / display / lifecycle / booked / settled), then update the list and its count.'
		);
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
