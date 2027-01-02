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
 * set (`Status::revenue_statuses()`, Pro's ReportRevenue), or a class
 * constant that holds one of these (`self::HANDED_OVER`,
 * `AutoCancel::SETTLED_PAYMENT_STATUSES`, found from the constants'
 * declarations, so a constant built on another one counts too) -- with
 * what it does with it, read by hand:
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
		'Admin/Booking/Actions/BookingApproveAjax::reject'                              => array( self::SETTLED, 1 ), // A refund_status, not a booking's: is the refund of a rejected request done.
		'Admin/Booking/Actions/DepositManagementAjax::(file scope)'                    => array( self::LIFECYCLE, 1 ), // REMAINING_FROM: the booking statuses whose balance may be settled by hand.
		'Admin/Booking/Actions/DepositManagementAjax::may_approve_payment'              => array( self::LIFECYCLE, 1 ), // PAYABLE: the statuses in which a booking paid at pickup may be marked paid.
		'Admin/Booking/Actions/DepositManagementAjax::may_settle_remaining'            => array( self::LIFECYCLE, 1 ), // REMAINING_FROM for the screen: may the balance be settled by hand.
		'Admin/Booking/Actions/DepositManagementAjax::settle_under_lock'               => array( self::META, 4 ), // Money by hand, refused on an online booking: a legacy 'completed' payment status reads as paid (as PaymentView); the booking status three times (REMAINING_FROM, a handed-over or returned booking keeps it, an ended rental completes).
		'Admin/Booking/Addons/AddonBooking::get_addon_revenue_report'                  => array( self::BOOKED, 1 ),
		'Admin/Booking/Core/Hooks::handle_status_automation'                           => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/PaymentView::(file scope)'                                 => array( self::META, 1 ), // Legacy 'completed' payment status reads as paid.
		'Admin/Booking/Core/PaymentView::status'                                       => array( self::META, 1 ), // LEGACY: a stored 'completed' payment status reads as paid.
		'Admin/Booking/Core/Status::(file scope)'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/Status::allowed'                                           => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Core/Status::can_transition'                                    => array( self::LIFECYCLE, 4 ),
		'Admin/Booking/Core/Status::get_color'                                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Core/Status::get_label'                                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Core/Status::revenue_statuses'                                  => array( self::BOOKED, 2 ),
		'Admin/Booking/Handover/HandoverAjax::seal'                                    => array( self::LIFECYCLE, 2 ), // A handover from Completed back to In progress; a return to Completed.
		'Admin/Booking/Handover/HandoverMetaBox::pickup_form'                          => array( self::LIFECYCLE, 1 ), // Offers the In progress option.
		'Admin/Booking/Handover/HandoverMetaBox::return_form'                          => array( self::DISPLAY, 1 ), // Names the status the option sets.
		'Admin/Booking/Helpers/BookingConflicts::(file scope)'                         => array( self::LIFECYCLE, 3 ), // Dates held.
		'Admin/Booking/Helpers/BookingConflicts::booked_vehicle_ids'                   => array( self::LIFECYCLE, 2 ), // STATUS_SQL: dates held.
		'Admin/Booking/Helpers/BookingConflicts::booking_intervals'                    => array( self::LIFECYCLE, 1 ), // STATUS_SQL: dates held.
		'Admin/Booking/Helpers/BookingConflicts::overlap_known'                        => array( self::LIFECYCLE, 1 ), // STATUS_SQL: dates held.
		'Admin/Booking/Helpers/BookingConflicts::count_booking_overlaps_locked'        => array( self::LIFECYCLE, 1 ), // STATUS_SQL: dates held.
		'Admin/Booking/Helpers/BookingConflicts::holding_ids'                          => array( self::LIFECYCLE, 1 ), // HOLDS_SQL: dates held.
		'Admin/Booking/Helpers/BookingConflicts::upcoming_booking_ids'                 => array( self::LIFECYCLE, 1 ), // STATUS_SQL: dates held.
		'Admin/Booking/Helpers/CancellationHandler::status_refusal'                    => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/Helpers/CancellationHandler::user_can_cancel'                   => array( self::LIFECYCLE, 1 ),
		// Eligibility for the retention lock; payment is read from PaymentView.
		'Admin/Booking/Legal/LegalLock::starts_for'                                    => array( self::LIFECYCLE, 1 ),
		'Admin/Booking/ListTable/BookingColumns::add_booking_stats_cards'              => array( self::DISPLAY, 2 ),
		'Admin/Booking/ListTable/BookingColumns::add_completed_row_class'              => array( self::DISPLAY, 1 ),
		'Admin/Booking/ListTable/BookingColumns::get_booking_stats'                    => array( self::LIFECYCLE, 4 ), // A count of completed bookings.
		'Admin/Booking/ListTable/BookingColumns::payment_status_by_booking'            => array( self::META, 1 ),
		'Admin/Booking/ListTable/BookingColumns::render_calendar_view'                 => array( self::DISPLAY, 1 ), // PAINTED_STATUSES: the calendar filter.
		'Admin/Booking/ListTable/BookingColumns::status_chips'                         => array( self::DISPLAY, 1 ),
		'Admin/Booking/Meta/BookingDepositMetaBox::is_open'                             => array( self::DISPLAY, 1 ), // Closed booking: no deadline lines.
		'Admin/Booking/Meta/BookingDepositMetaBox::render_deposit_actions'             => array( self::ORDER, 1 ), // Handed over or returned: online_due_minor() still shown as owed.
		'Admin/Booking/Meta/BookingEditMetaBox::render'                                => array( self::DISPLAY, 2 ),
		'Admin/Booking/Meta/BookingMeta::auto_add_status_change_note'                  => array( self::DISPLAY, 1 ),
		'Admin/Booking/Meta/BookingMeta::edit_availability_verdict'                    => array( self::LIFECYCLE, 3 ), // A "completed" the gate will refuse: the dates are checked for the status that stays. One completed early takes its vehicle until its end.
		'Admin/Booking/Resource/ResourceGate::covers'                                  => array( self::LIFECYCLE, 1 ), // Completed before its time is over still takes its places.
		'Admin/Core/AssetManager::enqueue_admin_global_scripts'                        => array( self::DISPLAY, 1 ),
		'Admin/Core/AssetManager::legacy_icon_cards'                                   => array( self::DISPLAY, 2 ), // IconConcepts::LEGACY_SUFFIX: icon names.
		'Admin/Core/IconConcepts::(file scope)'                                        => array( self::DISPLAY, 2 ),
		'Admin/Core/ListTable/FleetOccupancyMatrix::(file scope)'                      => array( self::DISPLAY, 1 ),
		'Admin/Core/ListTable/FleetOccupancyMatrix::render_booked_cell'                => array( self::DISPLAY, 1 ), // STATUS_CLASSES: a cell colour.
		'Admin/Core/ListTable/FleetOccupancyMatrix::render_markup'                     => array( self::DISPLAY, 1 ),
		'Admin/Core/Utilities/CacheManager::clear_booking_cache'                       => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/OccupancyMapService::(file scope)'                       => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/OccupancyMapService::painted_statuses_csv'               => array( self::LIFECYCLE, 2 ),
		'Admin/Core/Utilities/QueueManager::(file scope)'                              => array( self::LIFECYCLE, 1 ), // A job's status.
		'Admin/Core/Utilities/QueueManager::cleanup_old_jobs'                          => array( self::LIFECYCLE, 1 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::get_queue_stats'                           => array( self::LIFECYCLE, 1 ),
		'Admin/Core/Utilities/QueueManager::process_bulk_booking_update'               => array( self::LIFECYCLE, 2 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::process_bulk_email_send'                   => array( self::LIFECYCLE, 2 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::process_bulk_export'                       => array( self::LIFECYCLE, 1 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::process_bulk_vehicle_update'               => array( self::LIFECYCLE, 2 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::process_cache_warmup'                      => array( self::LIFECYCLE, 2 ), // STATUS_COMPLETED: a job's status.
		'Admin/Core/Utilities/QueueManager::update_job_status'                         => array( self::LIFECYCLE, 1 ), // STATUS_COMPLETED: a job's status.
		'Admin/Customers/CustomersOptimizer::get_recent_bookings'                      => array( self::BOOKED, 1 ),
		'Admin/Customers/CustomersOptimizer::sql_is_revenue'                           => array( self::BOOKED, 1 ),
		'Admin/Emails/Notifications/BookingNotifications::get_status_label'            => array( self::DISPLAY, 1 ),
		'Admin/Emails/Notifications/ReminderScheduler::should_send_reminder'           => array( self::LIFECYCLE, 1 ),
		'Admin/Emails/Templates/EmailPreview::build_context'                           => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Account/AccountBookingsQuery::(file scope)'                    => array( self::LIFECYCLE, 1 ), // The "past" tab's statuses.
		'Admin/Frontend/Account/AccountBookingsView::segment_of'                       => array( self::LIFECYCLE, 1 ), // PAST_STATUSES: the "past" tab.
		'Admin/Frontend/Account/AccountRenderer::get_user_payments'                    => array( self::ORDER, 4 ), // Money received through PaymentState; the stored status speaks only without money.
		'Admin/Frontend/Account/AccountRenderer::notice_allowed_html'                  => array( self::DISPLAY, 1 ), // PAYMENT_STATUSES: the payments list filter.
		'Admin/Frontend/Account/BookingTimeline::(file scope)'                         => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Account/BookingTimeline::for_booking'                          => array( self::DISPLAY, 6 ),
		'Admin/Frontend/Account/CancellationView::(file scope)'                        => array( self::LIFECYCLE, 1 ),
		'Admin/Frontend/Account/CancellationView::for_booking'                         => array( self::LIFECYCLE, 1 ), // NONE_STATUSES: no cancellation offered.
		// Customer's booking view: a completed booking prints no remainder row.
		'Admin/Frontend/Shortcodes/Rvs/RvsBreakdown::is_closed'                        => array( self::SETTLED, 1 ),
		'Admin/Frontend/Shortcodes/Rvs/RvsStatus::(file scope)'                        => array( self::DISPLAY, 2 ),
		'Admin/Frontend/Widgets/Base/ParityLabels::build'                              => array( self::DISPLAY, 1 ),
		'Admin/Frontend/Widgets/Elementor/MyBookingsWidget::register_content_controls' => array( self::DISPLAY, 1 ),
		'Admin/Payment/Core/RefundStatus::(file scope)'                                => array( self::LIFECYCLE, 1 ), // A refund's status.
		'Admin/Payment/Core/RefundStatus::labels'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Payment/Core/RefundStatus::matrix'                                      => array( self::LIFECYCLE, 1 ),
		'Admin/Payment/Pickup/PayAtPickup::(file scope)'                               => array( self::BOOKED, 1 ), // REVENUE_STATUSES: asked together with the payment.
		'Admin/Payment/Pickup/PayAtPickup::counts_as_revenue'                          => array( self::BOOKED, 1 ), // Same.
		'Admin/Payment/Pickup/PayAtPickup::revenue_sql'                                => array( self::BOOKED, 1 ), // Same.
		'Admin/Payment/Pickup/PickupPayment::(file scope)'                             => array( self::LIFECYCLE, 1 ), // PAYABLE: approved and not closed without a rental; the money is its own record.
		'Admin/Payment/Pickup/PickupPayment::add_refund'                               => array( self::LIFECYCLE, 1 ), // The refund that had closed the rental was deleted: completed again.
		'Admin/Payment/Pickup/PickupPayment::announce_reopened'                        => array( self::LIFECYCLE, 1 ), // Same, told to the listeners.
		'Admin/Payment/Pickup/PickupPayment::close_refunded_rental'                    => array( self::LIFECYCLE, 1 ), // Refunded in full: a completed rental becomes refunded.
		'Admin/Payment/Pickup/PickupPayment::drop_refund'                              => array( self::LIFECYCLE, 1 ), // Same.
		'Admin/Payment/Pickup/PickupPayment::mark_by_hand'                             => array( self::LIFECYCLE, 1 ), // Same.
		'Admin/Payment/Pickup/PickupPayment::record_from_order'                        => array( self::LIFECYCLE, 1 ), // Same.
		'Admin/Payment/Pickup/PickupView::state'                                       => array( self::LIFECYCLE, 1 ), // Approved and picked up: the money is still owed, read from its own record.
		'Admin/Payment/Pickup/RequestGate::covers'                                     => array( self::LIFECYCLE, 1 ), // A change to completed is decided there.
		'Admin/Payment/Pickup/RequestGate::decide_locked'                              => array( self::LIFECYCLE, 1 ), // Same: approval is not skipped.
		'Admin/Payment/Pickup/RequestOrder::(file scope)'                              => array( self::ORDER, 1 ), // PAID: staff moved the order there, which says the money was taken at pickup.
		'Admin/Payment/Pickup/RequestOrder::all_done'                                  => array( self::LIFECYCLE, 1 ), // The rental is over; whether it was paid is asked beside it.
		'Admin/Payment/Pickup/RequestOrder::catch_up_one'                              => array( self::ORDER, 1 ), // Same, for one that broke off.
		'Admin/Payment/Pickup/RequestOrder::complete_if_done'                          => array( self::ORDER, 4 ), // The order completes once every rental on it is over and paid.
		'Admin/Payment/Pickup/RequestOrder::follow'                                    => array( self::ORDER, 4 ), // Same; a cancelled order leaves a completed rental as it is.
		'Admin/Payment/Pickup/RequestOrder::following'                                 => array( self::ORDER, 1 ), // PAID: its requests get a trace before they are gone through.
		'Admin/Payment/Pickup/RequestOrder::is_paid_status'                            => array( self::ORDER, 1 ), // PAID: does the stored order still say the money was taken?
		'Admin/Payment/Pickup/RequestOrder::match_paid_date'                           => array( self::ORDER, 2 ), // A paid order goes back to on hold while a rental on it owes; its completed date goes too.
		'Admin/Payment/Pickup/RequestOrder::on_status_changed'                         => array( self::LIFECYCLE, 1 ), // A rental that ended may be the last on its order.
		'Admin/Payment/Refunds/Service::finish'                                        => array( self::LIFECYCLE, 1 ), // A refund's own status (RefundStatus::COMPLETED).
		'Admin/Payment/Remaining/RemainingAdminNotices::(file scope)'                  => array( self::ORDER, 1 ), // HANDED_OVER: completed and owing is a debt.
		'Admin/Payment/Remaining/RemainingAdminNotices::classify'                      => array( self::ORDER, 1 ), // HANDED_OVER: owed through online_due_minor().
		'Admin/Payment/Remaining/RemainingAdminNotices::findings'                      => array( self::ORDER, 1 ),
		'Admin/Payment/Remaining/RemainingAdminNotices::online_candidates'             => array( self::ORDER, 1 ),
		'Admin/Payment/Remaining/RemainingHold::clear_when_paid'                       => array( self::ORDER, 1 ), // A paid order (processing / completed).
		'Admin/Payment/Remaining/RemainingSchedule::on_order_paid'                     => array( self::ORDER, 1 ), // An order that has just been paid.
		'Admin/Payment/Remaining/RemainingSchedule::verdict'                           => array( self::ORDER, 1 ), // The link order paid.
		'Admin/Payment/WooCommerce/CancelledOrderRefundReview::(file scope)'          => array( self::LIFECYCLE, 1 ), // The refund decision's own "completed" states.
		'Admin/Payment/WooCommerce/CancelledOrderRefundReview::on_booking_order_cancelled' => array( self::LIFECYCLE, 1 ), // A refund decision, not money received.
		'Admin/Payment/WooCommerce/CancelledOrderRefundReview::settle_locked'         => array( self::LIFECYCLE, 1 ), // Same; money is read from PaymentState.
		'Admin/Payment/WooCommerce/SharedUnpaidOrder::(file scope)'                    => array( self::LIFECYCLE, 1 ), // OVER: an order that is over; money is its paid date.
		'Admin/Payment/WooCommerce/SharedUnpaidOrder::waits_for_money'                 => array( self::LIFECYCLE, 1 ), // Same.
		'Admin/Payment/WooCommerce/RentalMoneyLabels::is_received'                    => array( self::META, 1 ), // A payment marked as received on the booking's own screen; the bank details stop there too.
		'Admin/Payment/WooCommerce/WooCommerceBridge::apply_order_status_to_booking'   => array( self::ORDER, 5 ), // +1: a reopened order (to completed) gets the open-review note.
		'Admin/Payment/WooCommerce/WooCommerceBridge::remaining_paid_earlier'          => array( self::ORDER, 1 ),
		'Admin/Payment/WooCommerce/WooCommerceBridge::reopen_payment'                  => array( self::LIFECYCLE, 1 ), // The order failed: an ended rental keeps its status, its debt is open again.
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
		'Admin/PostTypes/Maintenance/AutoCancel::is_payment_settled'                   => array( self::META, 1 ), // SETTLED_PAYMENT_STATUSES: the sweep's own condition, and what a booking beside the one that ran out keeps.
		'Admin/PostTypes/Maintenance/AutoCancel::sweep_past_pickup_unpaid'             => array( self::META, 1 ), // SETTLED_PAYMENT_STATUSES: the stored payment status ('completed' = legacy paid).
		'Admin/PostTypes/Maintenance/AutoComplete::run'                                => array( self::LIFECYCLE, 1 ), // Writes the booking status only.
		'Admin/Privacy/BookingState::(file scope)'                                     => array( self::LIFECYCLE, 1 ), // Personal-data erasure.
		'Admin/Privacy/BookingState::sql_closed'                                       => array( self::LIFECYCLE, 2 ), // CLOSED: personal-data erasure.
		'Admin/Reports/Repository/ReportRepository::sql_is_revenue'                    => array( self::BOOKED, 1 ),
		'Admin/Setup/SetupWizard::render_step_navigation'                              => array( self::DISPLAY, 1 ), // A wizard step.
		'Admin/Utilities/Dashboard/DashboardService::booking_value_between'            => array( self::BOOKED, 1 ),
		// Pending payments widget: leaves completed bookings out.
		'Admin/Utilities/Dashboard/DashboardService::collect_pending_payments'         => array( self::SETTLED, 1 ),
		'Admin/Utilities/Dashboard/DashboardService::get_booking_stats'                => array( self::LIFECYCLE, 2 ),
		// Pending deposits leave completed bookings out; "completed deposits" count them.
		'Admin/Utilities/Dashboard/DashboardService::get_deposit_stats'                => array( self::SETTLED, 2 ),
		'Admin/Utilities/Dashboard/DashboardService::get_revenue_data'                 => array( self::BOOKED, 1 ),
		'Admin/Utilities/Dashboard/DashboardService::get_status_breakdown'             => array( self::DISPLAY, 1 ),
		'Admin/Utilities/Dashboard/DashboardService::outstanding_total'                => array( self::META, 1 ),
		'Admin/Vehicle/Helpers/VerifiedReviewHelper::(file scope)'                     => array( self::LIFECYCLE, 1 ), // Who may review.
		'Admin/Vehicle/Helpers/VerifiedReviewHelper::query_verified_comment_ids'       => array( self::LIFECYCLE, 4 ), // VALID_STATUSES: who may review.
		'Admin/Vehicle/ListTable/VehicleColumns::get_week_strip'                       => array( self::DISPLAY, 1 ),
		'Core/Attribute/AllowlistRegistry::(file scope)'                               => array( self::DISPLAY, 2 ), // Shortcode attribute values.
		'Core/Attribute/AllowlistRegistry::get_registry'                               => array( self::DISPLAY, 2 ), // ALLOWLIST / TAG_MAPPING: shortcode attribute values.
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
		'Admin/Transfer/Shuttle/SeatMove::to'                                 => array( self::LIFECYCLE, 1 ), // Who travelled is not moved.
		'Admin/Transfer/Shuttle/TripCancel::step'                             => array( self::LIFECYCLE, 1 ), // Who travelled is owed no refund for the trip.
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
		'Admin/Vendor/VendorBookingDetail::remainder_state'                    => array( self::LIFECYCLE, 1 ), // Picked up or returned with the remainder still owed: unpaid debt.
		'Admin/Vendor/VendorCityRevenue::last_twelve_months'                  => array( self::BOOKED, 1 ),
		'Core/Attribute/ProAttributeRegistry::build_schema'                   => array( self::DISPLAY, 1 ), // The free plugin's AllowlistRegistry::ALLOWLIST: attribute values.
		'Core/Financial/AnalyticsService::get_vehicle_performance'            => array( self::LIFECYCLE, 1 ), // Occupied days.
		'Core/Financial/AnalyticsService::get_vendor_operational_metrics'     => array( self::LIFECYCLE, 1 ), // Occupied days.
		'Core/Financial/CommissionHold::(file scope)'                         => array( self::ORDER, 1 ), // PAID_STATUSES: an order that reached a paid status.
		'Integrations/WooCommerce/CommissionBridge::boot'                     => array( self::ORDER, 1 ), // Commission on the completed order's own lines.
		'Integrations/WooCommerce/CommissionBridge::has_payment_evidence'      => array( self::ORDER, 2 ), // Cash on delivery counts as paid only once the order is completed.
		'Integrations/WooCommerce/CommissionBridge::on_order_status_changed'   => array( self::ORDER, 2 ), // A paid order leaving a paid status: its commission is held; completed back to processing reopens a cash-on-delivery order whose credit was booked at completed.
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
	 * Dir/File => the file's source (comments blanked), its named functions
	 * and its class name, for every PHP file under $dir.
	 *
	 * @return array<string, array{source: string, functions: list<array{0: int, 1: string}>, class: string}>
	 */
	private static function sources(string $dir): array
	{
		static $cache = array();
		$root         = (string) realpath($dir);
		if (isset($cache[ $root ])) {
			return $cache[ $root ];
		}

		$files    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$raw                                = (string) file_get_contents($file->getPathname());
			$files[ str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1, -4)) ] = array(
				'source'    => mhmrentiva_pvw_strip_comments($raw),
				'functions' => mhmrentiva_pvw_functions($raw),
				'class'     => $file->getBasename('.php'),
			);
		}
		ksort($files);
		$cache[ $root ] = $files;

		return $files;
	}

	/**
	 * Offsets of every completed-status name in one file: the literal names
	 * (PATTERN), and a read of a class constant that holds one -- the file's
	 * own through self::/static::/its class name, another file's through
	 * its class name.
	 *
	 * @param array{source: string, functions: list<array{0: int, 1: string}>, class: string} $file
	 * @param array<string, list<string>> $holders Class => names of its constants that hold a completed status.
	 * @return list<int>
	 */
	private static function hits(array $file, array $holders): array
	{
		$parts = array( substr(self::PATTERN, 1, -1) );
		foreach ($holders as $class => $names) {
			$owner   = $class === $file['class'] ? '(?:self|static|' . preg_quote($class, '/') . ')' : preg_quote($class, '/');
			$parts[] = '(?<![\w$])' . $owner . '::(?:' . implode('|', $names) . ')\b';
		}
		preg_match_all('/' . implode('|', $parts) . '/', $file['source'], $m, PREG_OFFSET_CAPTURE);

		return array_map(static fn(array $hit): int => (int) $hit[1], $m[0]);
	}

	/**
	 * The class constant declared around a file-scope offset, if any.
	 */
	private static function constant_at(string $source, int $offset): string
	{
		if (! preg_match_all('/\bconst\s+(\w+)\s*=/', substr($source, 0, $offset), $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
			return '';
		}
		$last = end($m);
		$end  = (int) $last[0][1] + strlen((string) $last[0][0]);

		return false === strpos(substr($source, $end, $offset - $end), ';') ? (string) $last[1][0] : '';
	}

	/**
	 * Class => its constants that hold a completed status: a constant whose
	 * declaration names one, or names another such constant. Read from the
	 * free plugin and $dir, so the add-on's readers of a free constant count.
	 *
	 * @return array<string, list<string>>
	 */
	private static function holders(string $dir): array
	{
		$files = self::sources(self::lite_src());
		if ((string) realpath($dir) !== (string) realpath(self::lite_src())) {
			$files = array_merge($files, self::sources($dir));
		}

		$holders = array();
		do {
			$before = $holders;
			foreach ($files as $file) {
				foreach (self::hits($file, $holders) as $offset) {
					if ('(file scope)' !== mhmrentiva_pvw_function_at($file['functions'], $offset)) {
						continue;
					}
					$name = self::constant_at($file['source'], $offset);
					if ('' !== $name && ! in_array($name, $holders[ $file['class'] ] ?? array(), true)) {
						$holders[ $file['class'] ][] = $name;
					}
				}
			}
		} while ($holders !== $before);

		return $holders;
	}

	/**
	 * Dir/File::function => how many times it names a completed status, for
	 * every reader under $dir.
	 *
	 * @return array<string, int>
	 */
	private static function readers(string $dir): array
	{
		$holders = self::holders($dir);
		$found   = array();

		foreach (self::sources($dir) as $relative => $file) {
			foreach (self::hits($file, $holders) as $offset) {
				$key           = $relative . '::' . mhmrentiva_pvw_function_at($file['functions'], $offset);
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
