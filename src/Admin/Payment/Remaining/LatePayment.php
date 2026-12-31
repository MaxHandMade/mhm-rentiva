<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Remaining;

use MHMRentiva\Admin\Booking\Actions\BookingActionGuard;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMetaReader;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\MoneyAuthorization;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Core\RefundLock;
use MHMRentiva\Admin\Payment\Core\RefundStatus;
use MHMRentiva\Admin\Payment\Refunds\Service;
use MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * A remaining payment that arrived after its booking was cancelled.
 *
 * A cancelled booking takes no payment: no link is made for it and a link sent
 * earlier is refused before the gateway. A payment can still land -- a gateway
 * reporting back late, an order marked paid by hand, a cancellation that
 * overtook the payment by a moment. Such a payment is neither applied nor
 * allowed to reopen the booking: the dates may be somebody else's by now. It
 * is parked: the booking remembers the order, its refund is flagged for
 * review where the booking's refund record still allows that, the customer is
 * told once that the site is looking into it, and the site decides -- refund
 * that order, the deposit untouched, or reopen the booking when its dates are
 * still free.
 */
final class LatePayment {

	/**
	 * On the booking: the order whose payment is waiting for the site. On the
	 * order: the booking it was parked on, kept after the site has decided so
	 * that the same order is never parked twice.
	 */
	public const META = '_mhmrentiva_remaining_late_payment';

	public const TEMPLATE = 'remaining_late_payment_customer';

	private const NONCE_ACTION = 'mhmrentiva_deposit_management_action';

	/** The settlement's "never judged" mark on an order (WooCommerceBridge). */
	private const ORDER_RETRY_MARK = '_mhmrentiva_remaining_retry';

	private const LOG_SURFACE = 'late_payment';

	public static function register(): void
	{
		add_action('wp_ajax_mhmrentiva_late_payment_refund', array( self::class, 'ajax_refund' ));
		add_action('wp_ajax_mhmrentiva_late_payment_reopen', array( self::class, 'ajax_reopen' ));
	}

	/**
	 * Park a paid order on its cancelled booking.
	 *
	 * Once per order: an order that was parked before -- still waiting, or
	 * dealt with since -- is left alone, as is one whose payment was applied
	 * to the booking while it stood. Decided under the booking's lock, on the
	 * status the database holds: a booking that is not cancelled is not parked.
	 * Only a booking whose remainder is collected online is parked; one
	 * collected at pickup keeps the order note it always got.
	 *
	 * False also means "could not be parked now" -- the lock was busy, the
	 * booking could not be read. The caller keeps the payment retryable
	 * unless is_recorded() says the order is on record already.
	 *
	 * @return bool Whether the payment was parked by this call.
	 */
	public static function park(int $booking_id, \WC_Order $order): bool
	{
		$order_id = (int) $order->get_id();
		if ($booking_id <= 0 || $order_id <= 0 || null === $order->get_date_paid()) {
			return false;
		}
		if (RemainingPolicy::ONLINE !== RemainingPolicy::of_booking($booking_id)) {
			return false;
		}
		if (self::is_recorded($order) || '' !== (string) $order->get_meta('_mhmrentiva_remaining_applied', true)) {
			return false;
		}

		try {
			return (bool) BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $order): bool {
					return self::park_under_lock($booking_id, $order);
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (BookingMutexBusy $e) {
			// Never out of here: this runs inside WooCommerce's order-status
			// hook. Nothing was decided; the caller tries again.
			return false;
		}
	}

	/**
	 * Is this order on record as a late payment -- parked now, or parked
	 * before and dealt with since?
	 */
	public static function is_recorded(\WC_Order $order): bool
	{
		return '' !== (string) $order->get_meta(self::META, true);
	}

	private static function park_under_lock(int $booking_id, \WC_Order $order): bool
	{
		$order_id = (int) $order->get_id();

		// Locking reads, the booking's row first: inside a transaction opened
		// around the status change a plain read would answer from that
		// transaction's older view, and miss a cancellation committed since.
		try {
			BookingMetaReader::lockBookingRow($booking_id);
			$status = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
			$parked = (int) BookingMetaReader::one($booking_id, self::META, true);
		} catch (BookingMutexBusy $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			AdvancedLogger::error_linked(
				/* translators: %d: the WooCommerce order id. */
				sprintf(__('A payment (order #%d) arrived on this cancelled booking, but the booking could not be read, so the payment was not recorded as waiting for review yet. It will be tried again.', 'mhm-rentiva'), $order_id),
				$booking_id,
				array(
					'order_id' => $order_id,
					'origin'   => self::LOG_SURFACE,
					'reason'   => 'late_payment_read_failed',
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return false;
		}
		if (Status::CANCELLED !== $status || $parked === $order_id) {
			return false;
		}

		// The order is marked whatever follows: it is never parked again, and
		// its payment was never judged against the booking's balance -- a
		// booking reopened later settles it then.
		$order->update_meta_data(self::META, (string) $booking_id);
		$order->update_meta_data(self::ORDER_RETRY_MARK, '1');
		$order->save_meta_data();

		$amount = wp_strip_all_tags(wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() )));

		if ($parked > 0) {
			// One payment waits per booking. A second one is the site's to
			// refund from the order itself.
			$message = sprintf(
				/* translators: 1: the WooCommerce order id, 2: the amount it collected, 3: the order already waiting for review. */
				__('A second payment (order #%1$d, %2$s) arrived on this cancelled booking while order #%3$d is still waiting for review. It was not applied: refund order #%1$d from its WooCommerce order screen.', 'mhm-rentiva'),
				$order_id,
				$amount,
				$parked
			);
			$order->add_order_note($message);
			AdvancedLogger::error_linked(
				$message,
				$booking_id,
				array(
					'order_id' => $order_id,
					'origin'   => self::LOG_SURFACE,
					'reason'   => 'late_payment_second_order',
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return false;
		}

		update_post_meta($booking_id, self::META, $order_id);

		$flagged = self::flag_for_review($booking_id);
		$mailed  = Mailer::sendBookingEmail(self::TEMPLATE, $booking_id, 'customer');

		$message = sprintf(
			/* translators: 1: the WooCommerce order id, 2: the amount it collected. */
			__('A payment (order #%1$d, %2$s) arrived after this booking was cancelled. It was not applied and the booking was not reopened. Refund that payment or reopen the booking from the booking\'s Refund box.', 'mhm-rentiva'),
			$order_id,
			$amount
		);
		if (! $mailed) {
			$message .= ' ' . __('The e-mail telling the customer that the payment is being reviewed could not be sent.', 'mhm-rentiva');
		}

		$order->add_order_note($message);
		BookingMeta::add_history_note($booking_id, $message, 'payment_update');
		AdvancedLogger::error_linked(
			$message,
			$booking_id,
			array(
				'order_id'      => $order_id,
				'origin'        => self::LOG_SURFACE,
				'reason'        => 'late_payment_parked',
				'review_flag'   => $flagged,
				'refund_status' => RefundStatus::get($booking_id),
				'customer_mail' => $mailed,
			),
			AdvancedLogger::CATEGORY_PAYMENT
		);

		return true;
	}

	/**
	 * Flag the booking's refund for review, so the park shows in the refund
	 * record and a refund of the late payment has a status to be recorded in.
	 * Reached from an empty record and from one a cancellation closed with
	 * nothing to return (not_required; RefundStatus::REASON_LATE_PAYMENT). A
	 * record of a refund that did run stays as it is: the park itself is what
	 * the site sees then, and the late payment is refunded from its order.
	 *
	 * @return bool Whether the booking's refund is flagged for review now.
	 */
	private static function flag_for_review(int $booking_id): bool
	{
		if (! RefundLock::acquire($booking_id)) {
			return false;
		}

		try {
			$moved = RefundStatus::transition($booking_id, RefundStatus::NEEDS_REVIEW, array( 'reason' => RefundStatus::REASON_LATE_PAYMENT ));

			return $moved || RefundStatus::NEEDS_REVIEW === RefundStatus::get($booking_id);
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/**
	 * The order whose late payment is waiting on this booking; 0 when none is.
	 */
	public static function parked_order_id(int $booking_id): int
	{
		return max(0, (int) get_post_meta($booking_id, self::META, true));
	}

	/**
	 * How many bookings have a late payment waiting for the site: the figure
	 * behind the admin's counter. Counted from the bookings themselves, so it
	 * cannot drift from what the booking screens show.
	 */
	public static function pending_count(): int
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A live count of bookings waiting for a decision.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = %s
				WHERE pm.meta_key = %s AND pm.meta_value <> '' AND pm.meta_value <> '0'",
				'mhmrentiva_booking',
				self::META
			)
		);

		return (int) $count;
	}

	/**
	 * Refund the parked order -- that order only, by what it can still give
	 * back -- and end the park.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function refund(int $booking_id, int $actor_id): array
	{
		try {
			return BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $actor_id): array {
					return self::refund_under_lock($booking_id, $actor_id);
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (BookingMutexBusy $e) {
			return self::answer(false, self::busy_message());
		}
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private static function refund_under_lock(int $booking_id, int $actor_id): array
	{
		$order_id = self::parked_from_database($booking_id);
		if ($order_id <= 0) {
			return self::answer(false, __('No late payment is waiting on this booking.', 'mhm-rentiva'));
		}

		PaymentState::forgetLoadedOrders(array( $order_id ));
		$order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
		if (! $order instanceof \WC_Order) {
			return self::answer(
				false,
				/* translators: %d: the WooCommerce order id. */
				sprintf(__('Order #%d could not be loaded, so nothing was refunded. Check it in WooCommerce.', 'mhm-rentiva'), $order_id)
			);
		}

		$amount = Money::toMinor($order->get_remaining_refund_amount());
		if ($amount <= 0) {
			// Refunded from the order screen already: nothing is waiting.
			self::end_park($booking_id, $order);
			$message = sprintf(
				/* translators: %d: the WooCommerce order id. */
				__('Order #%d has nothing left to refund: it was refunded in WooCommerce already. The late payment is no longer waiting.', 'mhm-rentiva'),
				$order_id
			);
			BookingMeta::add_history_note($booking_id, $message, 'payment_update', $actor_id);

			return self::answer(true, $message);
		}

		// A park whose flag did not land (the refund lock was busy then) gets
		// it now: the refund needs a record to be written in.
		self::flag_for_review($booking_id);

		$result = Service::processOrder(
			$booking_id,
			$order_id,
			$amount,
			__('Payment received after the booking was cancelled', 'mhm-rentiva'),
			$actor_id,
			'review_action'
		);
		if ('1' !== (string) ( $result['mhmrentiva_refund'] ?? '0' )) {
			return self::answer(false, (string) ( $result['mhmrentiva_refund_msg'] ?? '' ));
		}

		PaymentState::forgetLoadedOrders(array( $order_id ));
		$order = wc_get_order($order_id);
		if ($order instanceof \WC_Order) {
			self::end_park($booking_id, $order);
		} else {
			delete_post_meta($booking_id, self::META);
		}

		wp_cache_delete($booking_id, 'post_meta');
		$message = RefundStatus::MANUAL_PENDING === RefundStatus::get($booking_id)
			? sprintf(
				/* translators: %d: the WooCommerce order id. */
				__('The refund of the late payment was recorded on order #%d. Its payment method cannot send money back by itself: transfer the amount to the customer by hand, then confirm the transfer in the Refund box.', 'mhm-rentiva'),
				$order_id
			)
			: sprintf(
				/* translators: %d: the WooCommerce order id. */
				__('The late payment (order #%d) was refunded. Earlier payments of this booking were not touched.', 'mhm-rentiva'),
				$order_id
			);
		BookingMeta::add_history_note($booking_id, $message, 'payment_update', $actor_id);

		return self::answer(true, $message);
	}

	/**
	 * Reopen the booking, when its dates are still free, and keep the late
	 * payment.
	 *
	 * The dates are checked and the booking confirmed in one step under the
	 * vehicle's lock, the rule a new booking goes through. The parked order is
	 * then settled against the booking's balance like any remaining payment.
	 * What is still owed after that is a debt the customer did not choose the
	 * timing of: the booking is held (RemainingHold), so it is not cancelled
	 * again automatically and the customer is told how long they have.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function reopen(int $booking_id, int $actor_id): array
	{
		try {
			$result = BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $actor_id): array {
					return self::reopen_under_lock($booking_id, $actor_id);
				},
				BookingMutex::waitSeconds($booking_id)
			);
		} catch (BookingMutexBusy $e) {
			return self::answer(false, self::busy_message());
		}

		// The events follow the deadline once nothing is locked any more.
		RemainingSchedule::flush_after_commit();

		return $result;
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private static function reopen_under_lock(int $booking_id, int $actor_id): array
	{
		$order_id = self::parked_from_database($booking_id);
		if ($order_id <= 0) {
			return self::answer(false, __('No late payment is waiting on this booking.', 'mhm-rentiva'));
		}

		// A booking whose money went back is not brought back: reopened, the
		// kept payment would settle its balance and it would read as paid in
		// full with the deposit gone.
		wp_cache_delete($booking_id, 'post_meta');
		$refund_record = RefundStatus::get($booking_id);
		if (! in_array($refund_record, array( '', RefundStatus::NOT_REQUIRED, RefundStatus::NEEDS_REVIEW ), true)
			|| PaymentState::forBooking($booking_id, true)->refunded() > 0
		) {
			return self::answer(false, __('This booking\'s payment has already been refunded, so it cannot be reopened. Create a new booking instead.', 'mhm-rentiva'));
		}

		list($vehicle_id, $start_ts, $end_ts) = WooCommerceBridge::booking_window($booking_id);
		$named    = BookingResources::is_named_booking($booking_id);
		$resource = BookingResources::for_booking($booking_id);
		if ($vehicle_id <= 0 && ! $named) {
			return self::answer(false, __('This booking has no vehicle or dates that can be checked, so it was not reopened. Refund the late payment instead.', 'mhm-rentiva'));
		}

		$locked = false;
		try {
			$outcome = $resource->lock(
				static function () use ($booking_id, $resource, $start_ts, $end_ts): string {
					// The booking's row, then its meta: the one order every
					// booking lock is taken in. Locking reads see what is
					// committed now, not this transaction's first view.
					BookingMetaReader::lockBookingRow($booking_id);
					$from = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
					if (Status::CANCELLED !== $from) {
						return 'moved';
					}

					$room = BookingResources::room_for($resource, $booking_id, array( $start_ts, $end_ts ));
					if (BookingResources::FREE !== $room) {
						return $room;
					}

					update_post_meta($booking_id, '_mhmrentiva_status', Status::CONFIRMED);
					$held = BookingMetaReader::one($booking_id, '_mhmrentiva_status', true);
					if (Status::CONFIRMED !== $held) {
						// Rolls the transaction back.
						throw new \RuntimeException('mhmrentiva_booking_write_failed');
					}

					return 'written';
				},
				$locked
			);
		} catch (BookingMutexBusy $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			$outcome = 'unknown';
		}
		wp_cache_delete($booking_id, 'post_meta');

		if (true !== $locked || ! is_string($outcome)) {
			$outcome = 'unknown';
		}

		if ($named && in_array($outcome, array( BookingResources::TAKEN, BookingResource::GONE ), true)) {
			return self::answer(false, BookingResources::refusal($outcome, $resource));
		}
		if ('taken' === $outcome) {
			return self::answer(false, __('The vehicle is booked or closed for these dates now, so the booking was not reopened. Refund the late payment, or move the booking to other dates first.', 'mhm-rentiva'));
		}
		if ('moved' === $outcome) {
			return self::answer(false, __('This booking is no longer cancelled, so there is nothing to reopen. Reload the page.', 'mhm-rentiva'));
		}
		if ('written' !== $outcome) {
			return self::answer(false, __('The availability of this booking could not be checked, so nothing was changed. Please try again in a moment.', 'mhm-rentiva'));
		}

		if (class_exists('\MHMRentiva\Admin\Booking\Helpers\Cache')) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}

		PaymentState::forgetLoadedOrders(array( $order_id ));
		$order = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
		delete_post_meta($booking_id, self::META);
		self::close_review($booking_id);

		do_action('mhmrentiva_booking_status_changed', $booking_id, Status::CANCELLED, Status::CONFIRMED);

		// The payment that waited is the booking's remaining payment now. A
		// cancelled order loses its place as the booking's link; an order
		// that is kept takes it back when nothing else holds it.
		if ($order instanceof \WC_Order && null !== $order->get_date_paid()) {
			wp_cache_delete($booking_id, 'post_meta');
			if ( (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true) <= 0) {
				update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $order_id);
			}
			WooCommerceBridge::retry_remaining_settlement($booking_id, $order_id);
		}

		// The deadline follows the pickup as it stands; its events are set
		// when the lock is released (reopen()).
		$moment = \MHMRentiva\Admin\Booking\Helpers\CancellationWindow::for_booking($booking_id);
		if (RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id) && ! is_wp_error($moment)) {
			update_post_meta($booking_id, RemainingFreeze::DEADLINE_META, gmdate('Y-m-d H:i:s', (int) $moment['deadline']));
		}
		RemainingSchedule::reschedule_after_commit($booking_id);

		wp_cache_delete($booking_id, 'post_meta');
		$owes = RemainingPaymentHandler::online_due_minor($booking_id) > 0
			|| PaymentState::forBooking($booking_id, true)->isUnattributable();
		if ($owes) {
			RemainingHold::place($booking_id, RemainingHold::CAUSE_REOPEN);
		}

		$message = $owes && RemainingHold::is_held($booking_id)
			? __('The booking was reopened and the late payment was kept. It still owes a remainder: it will not be cancelled automatically, and the customer was told how long they have to pay or to cancel free of charge.', 'mhm-rentiva')
			: __('The booking was reopened and the late payment was kept.', 'mhm-rentiva');
		BookingMeta::add_history_note($booking_id, $message, 'payment_update', $actor_id);

		return self::answer(true, $message);
	}

	/**
	 * The review a park opened is over when the booking is reopened: the
	 * payment stays, nothing is refunded.
	 */
	private static function close_review(int $booking_id): void
	{
		// The refund lock is held for moments; one more try before giving up.
		$locked = false;
		for ($attempt = 0; $attempt < 2 && ! $locked; ++$attempt) {
			$locked = RefundLock::acquire($booking_id);
		}
		if (! $locked) {
			AdvancedLogger::error_linked(
				__('The booking was reopened, but its refund record could not be updated because it was in use: it still says a refund is waiting for review. Close that review in the Refund box.', 'mhm-rentiva'),
				$booking_id,
				array(
					'origin' => self::LOG_SURFACE,
					'reason' => 'late_payment_review_not_closed',
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			return;
		}

		try {
			if (RefundStatus::NEEDS_REVIEW === RefundStatus::get($booking_id)) {
				RefundStatus::transition($booking_id, RefundStatus::NOT_REQUIRED, array( 'surface' => 'review_action' ));
			}
		} finally {
			RefundLock::release($booking_id);
		}
	}

	/**
	 * The park is over: the booking forgets the order, and the order is no
	 * longer waiting to be settled. Its own mark stays, so it is not parked
	 * again.
	 */
	private static function end_park(int $booking_id, \WC_Order $order): void
	{
		delete_post_meta($booking_id, self::META);
		$order->delete_meta_data(self::ORDER_RETRY_MARK);
		$order->save_meta_data();
	}

	private static function parked_from_database(int $booking_id): int
	{
		try {
			return max(0, (int) BookingMetaReader::one($booking_id, self::META));
		} catch (\RuntimeException $e) {
			return 0;
		}
	}

	/**
	 * @return array{ok: bool, message: string}
	 */
	private static function answer(bool $ok, string $message): array
	{
		return array(
			'ok'      => $ok,
			'message' => $message,
		);
	}

	private static function busy_message(): string
	{
		return __('This booking is being changed elsewhere right now. Nothing was changed; please try again in a moment.', 'mhm-rentiva');
	}

	/**
	 * AJAX: refund the parked payment.
	 */
	public static function ajax_refund(): void
	{
		// Line-local, as on every booking money endpoint; the guard below is
		// authoritative (nonce, booking, edit_post on that booking).
		check_ajax_referer(self::NONCE_ACTION, 'nonce', false);

		$booking_id = BookingActionGuard::authorize(self::NONCE_ACTION);
		if (! $booking_id) {
			return;
		}
		if (! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(array( 'message' => __('You do not have permission for this action.', 'mhm-rentiva') ));
		}

		$actor = get_current_user_id();
		if (! MoneyAuthorization::mayMoveMoney($booking_id, $actor, 'review_action')) {
			wp_send_json_error(array( 'message' => __('You do not have permission for this action.', 'mhm-rentiva') ));
		}

		self::respond(self::refund($booking_id, $actor));
	}

	/**
	 * AJAX: reopen the booking and keep the parked payment.
	 */
	public static function ajax_reopen(): void
	{
		check_ajax_referer(self::NONCE_ACTION, 'nonce', false);

		$booking_id = BookingActionGuard::authorize(self::NONCE_ACTION);
		if (! $booking_id) {
			return;
		}
		if (! current_user_can('edit_post', $booking_id)) {
			wp_send_json_error(array( 'message' => __('You do not have permission for this action.', 'mhm-rentiva') ));
		}

		self::respond(self::reopen($booking_id, get_current_user_id()));
	}

	/**
	 * @param array{ok: bool, message: string} $result
	 */
	private static function respond(array $result): void
	{
		if ($result['ok']) {
			wp_send_json_success(array( 'message' => $result['message'] ));
		}

		wp_send_json_error(array( 'message' => $result['message'] ));
	}

	/**
	 * The booking screen's two controls for a parked payment, in the Refund
	 * box. They use the nonce the deposit-management script already carries.
	 */
	public static function render_controls(int $booking_id): void
	{
		if ('mhmrentiva_booking' !== get_post_type($booking_id)) {
			return;
		}

		$order_id = self::parked_order_id($booking_id);
		if ($order_id <= 0 || ! current_user_can('edit_post', $booking_id)) {
			return;
		}

		$order  = function_exists('wc_get_order') ? wc_get_order($order_id) : false;
		$amount = $order instanceof \WC_Order
			? wp_strip_all_tags(wc_price( (float) $order->get_remaining_refund_amount(), array( 'currency' => $order->get_currency() )))
			: '';

		echo '<div class="mhm-late-payment">';
		echo '<p><strong>' . esc_html__( 'Payment received after cancellation', 'mhm-rentiva' ) . '</strong><br />';
		echo esc_html(
			sprintf(
				/* translators: 1: the WooCommerce order id, 2: the amount that can still be refunded on it. */
				__('Order #%1$d (%2$s) was paid after this booking was cancelled. It has not been applied. Refund it, or reopen the booking if its dates are still free.', 'mhm-rentiva'),
				$order_id,
				$amount
			)
		);
		echo '</p>';

		if (MoneyAuthorization::mayMoveMoney($booking_id, get_current_user_id(), 'review_action')) {
			echo '<p><button type="button" class="button button-primary" id="late-payment-refund" data-booking-id="' . esc_attr( (string) $booking_id) . '">'
				. esc_html__('Refund this payment', 'mhm-rentiva') . '</button></p>';
		}
		echo '<p><button type="button" class="button" id="late-payment-reopen" data-booking-id="' . esc_attr( (string) $booking_id) . '">'
			. esc_html__('Reopen the booking', 'mhm-rentiva') . '</button></p>';
		echo '</div>';
	}
}
