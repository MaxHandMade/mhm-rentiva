<?php

declare(strict_types=1);
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Template-scope variables are local render context.

/**
 * Booking Detail Template.
 *
 * Reads the booking, builds the view values and hands them to
 * templates/partials/rvs/account-booking-detail.php. On a WooCommerce endpoint
 * this template writes the `rvs-` shell; inside an account shortcode that
 * already wrote it ($rvs_shell) there is no second one. A vendor's view of the
 * booking is Pro's template (AccountRenderer picks it), not this one.
 *
 * @var array $data AccountRenderer::get_booking_detail_data()['data'].
 */

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Frontend\Account\BookingPlaces;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Frontend\Account\AccountPaymentSummary;
use MHMRentiva\Admin\Frontend\Account\BookingSummaryPage;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Frontend\Account\CancellationView;
use MHMRentiva\Admin\Frontend\Account\PickupSpan;
use MHMRentiva\Admin\Payment\Remaining\RemainingCopy;
use MHMRentiva\Admin\Frontend\Shortcodes\Core\AbstractShortcode;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsStatus;
use MHMRentiva\Admin\Payment\Core\PaymentState;

$booking       = $data['booking'] ?? null;
$booking_id    = $booking ? (int) $booking->ID : 0;
$navigation    = $data['navigation'] ?? array();
$is_integrated = $data['is_integrated'] ?? false;

if (! $booking) {
	return;
}

$booking_status = Status::get($booking_id);
$number         = (string) mhmrentiva_get_display_id($booking_id);

// Vehicle.
$vehicle_id    = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
$vehicle       = $vehicle_id ? get_post($vehicle_id) : null;
$vehicle_image = $vehicle_id ? get_the_post_thumbnail_url($vehicle_id, 'medium_large') : false;
if (! $vehicle_image) {
	$vehicle_image = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::get_placeholder_image_url();
}
// Where the trip starts and ends: the vehicle's point for a rental, origin and destination for a transfer.
$places  = BookingPlaces::for_booking($booking_id);
$planned = BookingTimeline::planned($booking_id);
$span    = PickupSpan::of($booking_id);

// Money.
$payment_state    = PaymentState::forBooking($booking_id);
$money_received   = $payment_state->paid() > 0 || array() !== $payment_state->orders();
$payment_type     = (string) get_post_meta($booking_id, '_mhmrentiva_payment_type', true);
$deposit_amount   = (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true);
$remaining_amount = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
$wc_order_id      = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($booking_id);
$money_text       = static fn(float $amount): string => wp_strip_all_tags(PriceDisplay::for_cart($amount)['html']);
$breakdown        = RvsBreakdown::from_booking($booking_id);

// The payment line under the title (Metin tablosu).
// The card on the dashboard reads the same AccountPaymentSummary.
$payment_line = null;
switch (AccountPaymentSummary::for_booking($booking_id, $booking_status)['kind']) {
	case AccountPaymentSummary::REFUNDED:
		$payment_line = AccountPaymentSummary::refund_line($booking_id, $payment_state);
		break;
	case AccountPaymentSummary::DEPOSIT:
		$remainder_due = RemainingCopy::due_label($booking_id);
		if (RvsBreakdown::is_closed($booking_id)) {
			$payment_line = __('Deposit paid', 'mhm-rentiva');
		} elseif (null !== $remainder_due) {
			/* translators: 1: remaining amount, 2: "Online by {date}". */
			$payment_line = sprintf(__('Deposit paid, %1$s remaining. %2$s', 'mhm-rentiva'), $money_text($remaining_amount), $remainder_due);
		} else {
			/* translators: %s: amount due at pickup. */
			$payment_line = sprintf(__('Deposit paid, %s due at pickup', 'mhm-rentiva'), $money_text($remaining_amount));
		}
		break;
	case AccountPaymentSummary::PAID:
		$payment_line = __('Paid in full', 'mhm-rentiva');
		break;
	case AccountPaymentSummary::AT_PICKUP:
		$payment_line = \MHMRentiva\Admin\Payment\Pickup\PickupWords::due_line(\MHMRentiva\Admin\Payment\Pickup\PickupWords::of_booking($booking_id), \MHMRentiva\Admin\Payment\Pickup\PickupView::due_text($booking_id));
		break;
	case AccountPaymentSummary::AWAITING:
		// The status tag of a pending_payment booking already says so; the line
		// would repeat it beside the tag. (The dashboard card keeps it: a label there.)
		if ('pending_payment' !== $booking_status) {
			$payment_line = __('Awaiting payment', 'mhm-rentiva');
		}
		break;
}

// "Paid" and "Refunded" rows under the breakdown; the deposit row already
// names a paid deposit.
$paid_rows = BookingSummaryPage::paid_rows($booking_id, $breakdown);

// Pay the balance -- today's condition, unchanged (m21): never while the
// deposit order itself is unpaid (that would open a second order).
$pay_remaining = null;
// An online booking owes what its orders have not paid, of any payment type.
$online_debt = \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id);
$has_debt    = $online_debt
	? null === \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::online_link_refusal($booking_id)
	: ( 'deposit' === $payment_type && $deposit_amount > 0 && $remaining_amount > 0 );
if ($has_debt && ! ( $wc_order_id && ! $money_received ) && in_array($booking_status, array( 'pending', 'confirmed' ), true)
) {
	if (\MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::is_hybrid_booking($booking_id)) {
		$pay_remaining = array( 'hybrid' => true );
	} elseif (null !== \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::customer_refusal($booking_id)) {
		// The deposit is not in yet: nothing to pay here, the site gets in touch.
		$pay_remaining = array( 'unpaid' => true );
	} else {
		$pay_remaining = array(
			'hybrid' => false,
			'nonce'  => wp_create_nonce('mhmrentiva_pay_remaining_' . $booking_id),
		);
	}
}

// Bank receipt: upload only while no money arrived; a stored receipt's
// status and link always show.
$receipt_id = (int) get_post_meta($booking_id, '_mhmrentiva_receipt_attachment_id', true);
$receipt    = array(
	'can_upload' => AccountController::receipt_upload_allowed($booking_id),
	'has'        => $receipt_id > 0,
	'status'     => BookingMeta::receipt_status_label( (string) get_post_meta($booking_id, '_mhmrentiva_receipt_status', true)),
	'url'        => $receipt_id > 0 ? AccountController::get_receipt_url($booking_id) : '',
);

// Progress.
$steps = array();
$index = 0;
foreach (BookingTimeline::for_booking($booking_id) as $step) {
	++$index;
	$meta = array_filter(array( $step['when'] ?? BookingTimeline::moment_text($step['at']), (string) $step['detail'] ));

	$steps[] = array(
		'label' => $step['label'],
		'meta'  => implode(' · ', $meta),
		'done'  => $step['done'],
		'n'     => $index,
	);
}

$view = array(
	'booking_id'   => $booking_id,
	'number'       => $number,
	'back_url'     => (string) ( $navigation['bookings']['url'] ?? '' ),
	'summary_url'  => BookingSummaryPage::url($booking_id),
	'status'       => RvsStatus::for($booking_status),
	'payment_line' => $payment_line,
	'vehicle'      => array(
		'name'         => $vehicle ? $vehicle->post_title : BookingResources::label_of($booking_id, __('Unknown Vehicle', 'mhm-rentiva')),
		'image'        => (string) $vehicle_image,
		'pickup'       => null !== $span ? PickupSpan::text($span) : BookingTimeline::moment_text($planned['pickup']),
		'pickup_note'  => $span['note'] ?? '',
		'return'       => BookingTimeline::moment_text($planned['return']),
		'transfer'     => $places['transfer'],
		'pickup_place' => (string) ( $places['pickup'] ?? '' ),
		'return_place' => (string) ( $places['return'] ?? '' ),
		// Older template copies print this one place under both rows.
		'location'     => $places['transfer'] ? '' : (string) ( $places['pickup'] ?? '' ),
	),
	'steps'        => $steps,
	'cancel'       => CancellationView::for_booking($booking_id, get_current_user_id()),
	'breakdown'    => $breakdown,
	'deposit_paid' => $money_received,
	'paid_rows'    => $paid_rows,
	'pay'          => $pay_remaining,
	'transfer'     => \MHMRentiva\Admin\Payment\WooCommerce\BankTransfer::awaited($booking_id) ?? \MHMRentiva\Admin\Payment\WooCommerce\BankTransfer::awaited_remaining($booking_id),
	'receipt'      => $receipt,
	'uid'          => wp_unique_id('rvs-acc-'),
);

$own_shell  = ! AbstractShortcode::in_rvs_shell();
$root_class = 'rvs-account mhm-rentiva-account-page' . ( $is_integrated ? ' mhm-integrated' : '' );
?>
<?php if ($own_shell) : ?>
<div class="rvs-shell <?php echo esc_attr($root_class); ?>">
<?php else : ?>
<div class="<?php echo esc_attr($root_class); ?>">
<?php endif; ?>
	<?php if (! $is_integrated && ! empty($navigation) && isset($navigation['dashboard']['title'])) : ?>
		<?php echo wp_kses_post(Templates::render('account/navigation', array( 'navigation' => $navigation ), true)); ?>
	<?php endif; ?>
	<?php Templates::render('partials/rvs/account-booking-detail', $view); ?>
</div>
