<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * RemainingPaymentHandler
 *
 * Handles frontend AJAX flow for "Pay Remaining Amount" on deposit bookings.
 * Creates a minimal WooCommerce order for the remaining amount and redirects
 * the customer to the native WC order-pay page.
 *
 * HPOS-compatible: all order reads/writes use WC order object methods.
 */
final class RemainingPaymentHandler {

	/**
	 * Register AJAX hooks.
	 */
	public static function register(): void
	{
		add_action('wp_ajax_mhmrentiva_pay_remaining', array( self::class, 'ajax_create_remaining_order' ));
		add_action('wp_ajax_nopriv_mhmrentiva_pay_remaining', array( self::class, 'ajax_create_remaining_order' ));
	}

	/**
	 * AJAX handler: create (or retrieve) a remaining-payment WC order and
	 * return the checkout payment URL.
	 */
	public static function ajax_create_remaining_order(): void
	{
		$booking_id = isset($_POST['booking_id']) ? (int) $_POST['booking_id'] : 0;

		if (! $booking_id) {
			wp_send_json_error(array( 'message' => __('Invalid booking.', 'mhm-rentiva') ));
		}

		// Nonce verification
		$nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
		if (! wp_verify_nonce($nonce, 'mhmrentiva_pay_remaining_' . $booking_id)) {
			wp_send_json_error(array( 'message' => __('Security check failed.', 'mhm-rentiva') ));
		}

		// Must be logged in
		if (! is_user_logged_in()) {
			wp_send_json_error(array( 'message' => __('You must be logged in.', 'mhm-rentiva') ));
		}

		$current_user_id  = get_current_user_id();
		$customer_user_id = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);
		$is_admin         = current_user_can('manage_options');

		// Ownership check
		if (! $is_admin && $customer_user_id !== $current_user_id) {
			wp_send_json_error(array( 'message' => __('Access denied.', 'mhm-rentiva') ));
		}

		if (! $is_admin) {
			$refusal = self::customer_refusal($booking_id);
			if (null !== $refusal) {
				wp_send_json_error(array( 'message' => $refusal->get_error_message() ));
			}
		}

		$order = self::get_or_create_remaining_order($booking_id);

		if (is_wp_error($order)) {
			wp_send_json_error(array( 'message' => $order->get_error_message() ));
			return;
		}

		wp_send_json_success(array( 'payment_url' => $order->get_checkout_payment_url() ));
	}

	/**
	 * Why the customer may not pay the remainder of this booking themselves;
	 * null when they may (or when another rule answers, as the online
	 * policy's link refusal and the hybrid guard do).
	 *
	 * A booking whose remainder is due at pickup and whose deposit has not
	 * been received -- no proven payment, no paid WooCommerce order -- has no
	 * remainder to pay yet: an order for the remainder alone would leave the
	 * deposit never asked for. The administrator's payment link
	 * (DepositManagementAjax) stays the way to collect it.
	 */
	public static function customer_refusal(int $booking_id): ?\WP_Error
	{
		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			return null;
		}

		$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id);
		if ($state->paid() > 0 || array() !== $state->orders()) {
			return null;
		}

		return new \WP_Error(
			'mhmrentiva_deposit_not_received',
			__('Your deposit has not been received yet. We will contact you about the payment.', 'mhm-rentiva')
		);
	}

	/**
	 * The currency a booking's remaining amount is in: the store's own setting,
	 * read unfiltered. A currency switcher filters get_woocommerce_currency()
	 * per visitor; the booking's prices are never converted.
	 */
	public static function debt_currency(): string
	{
		return (string) get_option('woocommerce_currency', '');
	}

	/**
	 * The precision of that amount: the store's own decimals setting, read
	 * without the wc_get_price_decimals filter a currency switcher answers per
	 * visitor. Money::toMinor() follows the filter, so an order built and a
	 * payment checked under two different visitors would measure the same
	 * debt in two scales.
	 */
	public static function debt_decimals(): int
	{
		return absint(get_option('woocommerce_price_num_decimals', 2));
	}

	/** A remaining amount (major units) at the debt's own precision. */
	public static function debt_minor(float|string $major): int
	{
		return (int) round( (float) $major * ( 10 ** self::debt_decimals() ));
	}

	/**
	 * Run $read with every Money figure at the debt's own precision.
	 *
	 * PaymentState and Money::toMinor() scale by the filtered
	 * wc_get_price_decimals(), which a currency switcher answers per visitor;
	 * the remaining amount, the order stamp and the order are in the store's
	 * own precision. An online booking's debt is read here so that every
	 * figure compared against them is in that one scale.
	 *
	 * @template T
	 * @param callable(): T $read
	 * @return T
	 */
	private static function at_debt_precision(callable $read): mixed
	{
		$pin = static function () {
			return self::debt_decimals();
		};
		add_filter('wc_get_price_decimals', $pin, PHP_INT_MAX);
		try {
			return $read();
		} finally {
			remove_filter('wc_get_price_decimals', $pin, PHP_INT_MAX);
		}
	}

	/** An amount_verdict() answer: the order asks for exactly what the booking owes. */
	public const VERDICT_MATCH = 'match';

	/** An amount_verdict() answer: the order asks for anything else, or the booking owes nothing. */
	public const VERDICT_MISMATCH = 'mismatch';

	/**
	 * Does this remaining-payment order ask for what the booking owes?
	 *
	 * The one rule, used where an order is reused, where it is about to take
	 * money and where its payment lands: it had two copies that had
	 * already drifted apart, and a third would have drifted too. The order
	 * carries the gross amount it was built for (`_mhmrentiva_remaining_due_minor`,
	 * stamped at build time); its own total can differ through tax for the
	 * billing address, so the total is the fallback only for an order built
	 * before the stamp existed. The amount is a number in the store's own
	 * currency: an order in any other currency asks for a different sum. A
	 * booking that owes nothing is never matched.
	 *
	 * @param int $owed_minor What the booking owes, at the debt's precision (debt_minor()).
	 */
	public static function amount_verdict(\WC_Order $order, int $owed_minor): string
	{
		if ( (string) $order->get_currency() !== self::debt_currency() || $owed_minor <= 0) {
			return self::VERDICT_MISMATCH;
		}

		$stamp = $order->get_meta('_mhmrentiva_remaining_due_minor', true);
		$asks  = is_numeric($stamp) ? (int) $stamp : self::debt_minor( (string) $order->get_total());

		return $asks === $owed_minor ? self::VERDICT_MATCH : self::VERDICT_MISMATCH;
	}

	/**
	 * Why an online booking cannot be given a payment link right now; null when
	 * a link may be made. The one rule the order builder, the admin action and
	 * button, and the customer's "Pay remaining" button all ask, so no control
	 * is drawn where the builder would then refuse.
	 *
	 * Refused when the booking is cancelled or refunded, is in a shared order or
	 * across currencies, owes nothing, has another order still waiting for payment (its checkout order,
	 * say: a second order beside it could collect the total twice), or its
	 * records do not say what is owed. The booking's own pending
	 * remaining-payment order is not a refusal: it is reused.
	 *
	 * An online booking has no way to be settled by hand, so each message is
	 * shown to the administrator as it is and names a step that exists.
	 */
	public static function online_link_refusal(int $booking_id): ?\WP_Error
	{
		wp_cache_delete($booking_id, 'post_meta');

		// A cancelled or refunded booking takes no new payment: money arriving
		// on it would have to be parked and handed back. Reopening it first puts
		// it back under its deadline rules. A booking whose vehicle was handed
		// over or returned may still owe, and stays payable.
		$booking_status = (string) get_post_meta($booking_id, '_mhmrentiva_status', true);
		if (\MHMRentiva\Admin\Booking\Core\Status::CANCELLED === $booking_status) {
			return new \WP_Error('mhmrentiva_booking_closed', __('This booking is cancelled, so no payment can be made for it. Reopen the booking first if it should still be paid.', 'mhm-rentiva'));
		}
		if (\MHMRentiva\Admin\Booking\Core\Status::REFUNDED === $booking_status) {
			return new \WP_Error('mhmrentiva_booking_closed', __('This booking is refunded, so no payment can be made for it. Reopen the booking first if it should still be paid.', 'mhm-rentiva'));
		}

		$state = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id);

		if ($state->isUnattributable()) {
			return new \WP_Error('mhmrentiva_remaining_unattributable', __('This booking was paid in an order that also contains other items, so its payments cannot be told apart. Refund or adjust that order in WooCommerce; a payment link cannot be sent for this booking.', 'mhm-rentiva'));
		}

		if ($state->isMixedCurrency()) {
			return new \WP_Error('mhmrentiva_remaining_records_mismatch', __('This booking was paid in more than one currency, so the amount still due cannot be worked out. Settle it in WooCommerce; a payment link cannot be sent for this booking.', 'mhm-rentiva'));
		}

		if (self::online_due_minor($booking_id) <= 0) {
			return new \WP_Error('mhmrentiva_no_remaining_amount', __('No remaining amount due for this booking.', 'mhm-rentiva'));
		}

		$own_link = (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
		foreach (\MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::wc_order_id_keys() as $key) {
			$order_id = (int) get_post_meta($booking_id, $key, true);
			if ($order_id <= 0 || $order_id === $own_link) {
				continue;
			}
			$order = wc_get_order($order_id);
			if ($order instanceof \WC_Order
				&& ! in_array($order->get_status(), array( 'cancelled', 'refunded', 'trash' ), true)
				&& null === $order->get_date_paid()) {
				return new \WP_Error('mhmrentiva_order_awaiting_payment', __('This booking already has an order waiting for payment. Wait for it to be paid or cancel it before sending a new link.', 'mhm-rentiva'));
			}
		}

		$stored = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
		if (self::online_due_minor($booking_id) !== self::owed_minor($booking_id, $stored)) {
			// Everything its orders took came back: the records still describe
			// the old split, and no link can be made over them.
			if ($state->paidThroughOrders() <= 0 && $state->refunded() > 0) {
				return new \WP_Error('mhmrentiva_remaining_records_mismatch', __('The payment for this booking was refunded in full. Cancel this booking and create a new one to take payment again.', 'mhm-rentiva'));
			}

			return self::records_mismatch_refusal();
		}

		return null;
	}

	/**
	 * What an online booking still owes, in the debt's minor units (debt_minor()):
	 * its total less what its orders have paid, whatever its payment type. 0 for
	 * a booking collected at pickup. The one figure the admin link control, the
	 * customer's "Pay remaining" button and the order builder all ask.
	 */
	public static function online_due_minor(int $booking_id): int
	{
		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE !== \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			return 0;
		}

		$total = self::debt_minor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true));

		return max(0, $total - self::paid_through_orders_minor($booking_id));
	}

	/**
	 * What a booking's orders have paid (PaymentState::paidThroughOrders()), in
	 * the debt's minor units.
	 *
	 * An order rounds its totals to wc_get_price_decimals() when it is loaded,
	 * and WooCommerce keeps loaded orders for the rest of the request: an order
	 * a page loaded at a visitor's 0 decimals reads 50 for 50.25 however the
	 * precision is set afterwards. The booking's paid orders are therefore
	 * dropped from that cache and read again at the debt's precision.
	 */
	private static function paid_through_orders_minor(int $booking_id): int
	{
		$order_ids = \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id)->orders();

		return self::at_debt_precision(
			static function () use ($booking_id, $order_ids): int {
				\MHMRentiva\Admin\Payment\Core\PaymentState::forgetLoadedOrders($order_ids);

				return \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id)->paidThroughOrders();
			}
		);
	}

	/**
	 * The amount a remaining-payment order for this booking is expected to ask,
	 * in the debt's minor units: the stored remaining amount, except for the
	 * first payment of a full-payment booking on an online vehicle, which stores
	 * 0 until paid and is owed in full. That first payment is recognised while
	 * no other order has been paid and the booking is not marked paid -- or, once
	 * the order being settled is paid, while it is the only paid one.
	 *
	 * @param float|string $stored_remaining The booking's stored remaining amount.
	 * @param \WC_Order|null $paying         The order whose payment is being settled, if any.
	 */
	public static function owed_minor(int $booking_id, float|string $stored_remaining, ?\WC_Order $paying = null): int
	{
		$stored = self::debt_minor($stored_remaining);
		if ($stored > 0 || \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE !== \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			return $stored;
		}

		wp_cache_delete($booking_id, 'post_meta');
		if ('full' !== get_post_meta($booking_id, '_mhmrentiva_payment_type', true)) {
			return $stored;
		}

		if (null === $paying) {
			$first = 0 === self::paid_through_orders_minor($booking_id)
				&& in_array( (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true), array( 'pending', 'unpaid', 'pending_verification', '' ), true);
		} else {
			$first = array() === array_diff(\MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id)->orders(), array( (int) $paying->get_id() ));
		}

		return $first ? self::debt_minor( (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true)) : $stored;
	}

	/**
	 * Create (or reuse an existing pending/on-hold) WC order for a booking's
	 * remaining amount. Pure order logic — no AJAX/nonce/ownership concerns,
	 * safe to call from both the customer-facing AJAX handler above and
	 * admin-initiated flows (see DepositManagementAjax::send_remaining_payment_link()).
	 *
	 * @param int $booking_id Booking post ID.
	 * @return \WC_Order|\WP_Error
	 */
	public static function get_or_create_remaining_order(int $booking_id): \WC_Order|\WP_Error
	{
		// A hybrid booking -- deposit taken offline, remainder through WooCommerce
		// -- cannot be represented honestly: PaymentState reads the offline channel
		// only when there is no paid WC order, so building this order would make an
		// already-received offline payment disappear from paid(). Refuse only when
		// there is such a payment to lose: a booking with no proven payment yet is
		// the ordinary "manual booking, send the customer a payment link" flow, and
		// it stays supported.
		if (self::is_hybrid_booking($booking_id)) {
			return new \WP_Error(
				'mhmrentiva_hybrid_booking_refused',
				__('This booking was already paid outside WooCommerce; collect the remaining balance the same way.', 'mhm-rentiva')
			);
		}

		// The existing-order lookup and the wc_create_order() that follows it must
		// be one critical section. Before 6.0.3 they were not: two concurrent
		// callers (a double click, two tabs, a re-sent payment link) could both
		// read "no remaining order", both create one, and both write the meta. The
		// booking keeps the last ID written; the other order survives as a live
		// pending order for money that is already accounted for.
		$result = \MHMRentiva\Admin\Booking\Helpers\Locker::withBookingLock(
			$booking_id,
			static fn() => self::resolve_remaining_order($booking_id)
		);

		if ($result instanceof \WC_Order || $result instanceof \WP_Error) {
			return $result;
		}

		return new \WP_Error('mhmrentiva_order_create_failed', __('Failed to create payment order. Please try again.', 'mhm-rentiva'));
	}

	/**
	 * Whether a booking has money that arrived outside WooCommerce and no paid
	 * WooCommerce order to represent it -- the shape a hybrid booking (deposit
	 * taken offline, remainder through WooCommerce) would leave behind.
	 *
	 * This is deliberately PaymentState's question, not
	 * BookingQueryHelper::resolve_wc_order_id()'s. resolve_wc_order_id() asks
	 * whether an order ID is present on the booking, not whether money
	 * arrived -- and checkout binds a `pending` order at creation time, before
	 * any payment happens. A booking whose deposit was taken in cash still
	 * carries that pending order's ID in meta, so this guard asked
	 * resolve_wc_order_id() <= 0 until 6.1.0, found an ID, stayed silent, and
	 * let the hybrid this method exists to catch get created anyway.
	 * PaymentState::orders() only counts orders whose get_date_paid() is set,
	 * so a pending order does not count as "there is a WooCommerce order"
	 * here -- closing exactly that gap.
	 *
	 * The single authority for this question: callers (this class and
	 * DepositManagementAjax) must call it rather than re-deriving the
	 * predicate, or the two copies drift.
	 *
	 * The move to `orders() === [] && paid() > 0` also narrows the guard,
	 * not only widens it: paid()'s offline leg is max(0, total - remaining),
	 * so a deposit booking where the vehicle carries no deposit value
	 * (DepositCalculator::calculate_deposit() then sets remaining === total)
	 * now leaves the guard silent where the old status-only check would have
	 * refused it. That is chosen, not overlooked -- there is no offline
	 * money for such a booking to lose, so building the order for the whole
	 * balance is honest. See HybridBookingGuardTest::
	 * test_a_no_deposit_booking_with_total_equal_to_remaining_leaves_the_guard_silent().
	 *
	 * Asked as paidOffline() > 0 since 6.6.1: a paid remaining-payment order
	 * that is no longer the link now counts in orders(), but does not close the
	 * offline channel, so "no order and money paid" would let a link through
	 * beside money taken by hand. Without such an order the two read the same.
	 */
	public static function is_hybrid_booking(int $booking_id): bool
	{
		return \MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id)->paidOffline() > 0;
	}

	/**
	 * Resolve (reuse or create) the remaining-payment order for a booking.
	 *
	 * Always called inside Locker::withBookingLock() by
	 * get_or_create_remaining_order(); it must not be called directly, or the
	 * check-then-create sequence loses its critical section.
	 *
	 * @param int $booking_id Booking post ID.
	 * @return \WC_Order|\WP_Error
	 */
	private static function resolve_remaining_order(int $booking_id): \WC_Order|\WP_Error
	{
		// Waiting for the lock is only half of it: the caller's ownership check
		// (ajax_create_remaining_order(), and DepositManagementAjax) reads booking
		// meta BEFORE the lock, and update_meta_cache() pulls the booking's whole
		// meta set into the request cache at that moment. Without this the lookup
		// below is served from a snapshot taken before the other request committed,
		// so both requests decide "no remaining order exists" and both create one.
		// Serialisation without freshness is not mutual exclusion.
		wp_cache_delete($booking_id, 'post_meta');

		// Must be a deposit booking with remaining amount > 0
		$payment_type     = get_post_meta($booking_id, '_mhmrentiva_payment_type', true);
		$remaining_amount = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);

		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			// Every payment of this booking goes through an order, so what its
			// orders have paid says whether anything is owed, whatever its
			// payment type: a full payment re-priced upwards owes the rest too.
			$refusal = self::online_link_refusal($booking_id);
			if (null !== $refusal) {
				return $refusal;
			}

			// A full payment not yet taken stores 0 and owes the total.
			if (self::debt_minor($remaining_amount) <= 0) {
				$remaining_amount = (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true);
			}
		} elseif ($payment_type !== 'deposit' || $remaining_amount <= 0) {
			return new \WP_Error('mhmrentiva_no_remaining_amount', __('No remaining amount due for this booking.', 'mhm-rentiva'));
		}

		// Reuse an existing pending remaining-payment order to avoid duplicates --
		// only while it asks for what the booking owes now. An admin re-price
		// moves the remaining amount; an order built for the old
		// amount is not handed out again. It is not cancelled either: cancelling
		// an order runs the booking's cancellation hooks, and a payment started
		// on it could still complete. It simply cannot take money any more:
		// WooCommerceBridge::stale_remaining_order_notice() refuses it before the
		// gateway.
		//
		// A failed order is reused too: the customer retries a declined
		// card on the same order, and building a new one beside it would turn
		// the order they are retrying into one that is no longer the link.
		$due_minor                   = self::debt_minor($remaining_amount);
		$existing_remaining_order_id = (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
		if ($existing_remaining_order_id) {
			$existing_order = wc_get_order($existing_remaining_order_id);
			if (
				$existing_order
				&& in_array($existing_order->get_status(), array( 'pending', 'on-hold', 'failed' ), true)
				&& self::VERDICT_MATCH === self::amount_verdict($existing_order, $due_minor)
			) {
				return $existing_order;
			}
		}

		// Resolve the booking product by SKU
		$product_id = wc_get_product_id_by_sku(WooCommerceBridge::PRODUCT_SKU);
		if (! $product_id) {
			return new \WP_Error('mhmrentiva_no_booking_product', __('Booking product not found. Please contact support.', 'mhm-rentiva'));
		}

		$product = wc_get_product($product_id);
		if (! $product) {
			return new \WP_Error('mhmrentiva_booking_product_load_failed', __('Booking product could not be loaded.', 'mhm-rentiva'));
		}

		$customer_user_id = (int) get_post_meta($booking_id, '_mhmrentiva_customer_user_id', true);

		// Vehicle name for line item label
		$vehicle_id   = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		$vehicle      = $vehicle_id ? get_post($vehicle_id) : null;
		$vehicle_name = $vehicle ? $vehicle->post_title : __('Vehicle', 'mhm-rentiva');

		// Original WC order ID
		$original_order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id($booking_id);

		// -----------------------------------------------------------------------
		// Create the WC order
		// -----------------------------------------------------------------------
		// Priced and totalled at the store's own precision: a currency switcher
		// answers wc_get_price_decimals() with the visitor's, and a 0-decimal
		// visitor would round 2,050.40 owed to an order of 2,050.
		// Every step of the build runs under the pin, which is removed whatever
		// throws.
		$order = self::at_debt_precision(
			static fn() => self::build_remaining_order($booking_id, $customer_user_id, $product, $vehicle_name, $remaining_amount, $due_minor, (int) $original_order_id)
		);

		if (is_wp_error($order)) {
			return $order;
		}

		// Persist remaining order ID on the booking so we can reuse it
		update_post_meta($booking_id, '_mhmrentiva_remaining_order_id', $order->get_id());

		return $order;
	}

	/**
	 * The refusal for a booking whose remainder is collected online when the
	 * amount still due cannot be read from its payment records.
	 */
	private static function records_mismatch_refusal(): \WP_Error
	{
		return new \WP_Error('mhmrentiva_remaining_records_mismatch', __('The amount still due on this booking does not match its payment records. Check its orders in WooCommerce: cancel an unpaid order that is no longer needed, or refund a payment that should not count, then send a new link.', 'mhm-rentiva'));
	}

	/**
	 * The remaining-payment order itself, built, totalled and saved. Called with
	 * the price precision pinned to the debt's own.
	 */
	private static function build_remaining_order(int $booking_id, int $customer_user_id, \WC_Product $product, string $vehicle_name, float|string $remaining_amount, int $due_minor, int $original_order_id): \WC_Order|\WP_Error
	{
		$order = wc_create_order(array(
			'customer_id' => $customer_user_id,
			'status'      => 'pending',
		));

		if (is_wp_error($order)) {
			return new \WP_Error('mhmrentiva_order_create_failed', __('Failed to create payment order. Please try again.', 'mhm-rentiva'));
		}

		// The remaining amount is a number in the store's own currency.
		// wc_create_order() takes the filterable get_woocommerce_currency(), which
		// a per-visitor currency switcher answers with the visitor's currency, and
		// nothing converts the number.
		$order->set_currency(self::debt_currency());

		// Add line item: use the booking product but override name & price
		$item_name = sprintf(
			/* translators: 1: vehicle name, 2: booking ID */
			__('Remaining Payment - %1$s #%2$d', 'mhm-rentiva'),
			$vehicle_name,
			$booking_id
		);

		$item = new \WC_Order_Item_Product();
		$item->set_product($product);
		$item->set_name($item_name);
		$item->set_quantity(1);

		// $remaining_amount is tax-INCLUSIVE (gross). WC_Order_Item::set_subtotal()
		// expects net (pre-tax) when prices_include_tax is on, then
		// calculate_totals() re-adds tax. Without this conversion we double-tax
		// the customer (gross + tax_on_gross), inflating the order total.
		// wc_get_price_excluding_tax() handles tax class + zone automatically.
		$net_amount = function_exists( 'wc_get_price_excluding_tax' )
			? (float) wc_get_price_excluding_tax(
				$product,
				array(
					'price' => $remaining_amount,
					'qty'   => 1,
				)
			)
			: (float) $remaining_amount;

		$item->set_subtotal($net_amount);
		$item->set_total($net_amount);

		// Item meta so handle_order_status_change can pick up the booking
		$item->add_meta_data('_mhmrentiva_booking_id', $booking_id, true);

		$order->add_item($item);

		// Billing address from customer user meta
		$user_info = get_userdata($customer_user_id);
		if ($user_info) {
			$order->set_billing_first_name( (string) get_user_meta($customer_user_id, 'billing_first_name', true) ?: $user_info->first_name);
			$order->set_billing_last_name( (string) get_user_meta($customer_user_id, 'billing_last_name', true) ?: $user_info->last_name);
			$order->set_billing_email( (string) $user_info->user_email);
			// The order's billing block stays WooCommerce's own: its billing phone
			// first, like the address fields beside it; CustomerContact only fills
			// a phone WooCommerce does not have.
			$order->set_billing_phone( (string) get_user_meta($customer_user_id, 'billing_phone', true) ?: \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $customer_user_id));
			$order->set_billing_address_1( (string) get_user_meta($customer_user_id, 'billing_address_1', true));
			$order->set_billing_city( (string) get_user_meta($customer_user_id, 'billing_city', true));
			$order->set_billing_postcode( (string) get_user_meta($customer_user_id, 'billing_postcode', true));
			$order->set_billing_country( (string) get_user_meta($customer_user_id, 'billing_country', true));
		}

		// HPOS-compatible order meta
		$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
		$order->update_meta_data('_mhmrentiva_is_remaining_payment', '1');
		// The gross amount this order was built for, in minor units: its own
		// total is recalculated with tax for the billing address and can differ.
		// The pay-time check compares the booking's current remaining with this.
		$order->update_meta_data('_mhmrentiva_remaining_due_minor', (string) $due_minor);
		if ($original_order_id) {
			$order->update_meta_data('_mhmrentiva_original_order_id', $original_order_id);
		}

		$order->calculate_totals();
		$order->save();

		return $order;
	}
}
