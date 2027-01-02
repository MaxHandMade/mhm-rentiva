<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}






use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\Locker;
use MHMRentiva\Admin\Booking\Resource\BookingResource;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Booking\Resource\UnavailableResource;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentGatewayInterface;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;
use MHMRentiva\Admin\Payment\Pickup\RequestCartRule;
use MHMRentiva\Admin\Payment\Pickup\RequestCheckout;
use MHMRentiva\Admin\Payment\Pickup\RequestExpiry;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Pickup\RequestLimit;
use MHMRentiva\Admin\Payment\Pickup\RequestOrder;
use MHMRentiva\Admin\Payment\Remaining\RemainingCartRule;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;



/**
 * WooCommerce Bridge Class
 *
 * Handles all interactions between MHM Rentiva and WooCommerce.
 * Implements PaymentGatewayInterface for loose coupling.
 */
final class WooCommerceBridge implements PaymentGatewayInterface {




	public const PRODUCT_SKU = 'mhm-rentiva-booking';

	public static function register(): void
	{
		// Cart item data
		add_filter('woocommerce_get_cart_item_from_session', array( self::class, 'get_cart_item_from_session' ), 10, 2);
		add_filter('woocommerce_get_item_data', array( self::class, 'get_item_data' ), 10, 2);
		add_action('woocommerce_before_calculate_totals', array( self::class, 'calculate_totals' ), 10, 1);

		// ⭐ Fix tax calculation - tax should be calculated on total price, not deposit
		add_filter('woocommerce_cart_item_price', array( self::class, 'adjust_cart_item_price_display' ), 10, 3);
		add_filter('woocommerce_cart_item_subtotal', array( self::class, 'adjust_cart_item_subtotal_display' ), 10, 3);
		add_filter('woocommerce_cart_item_thumbnail', array( self::class, 'set_universal_vehicle_thumbnail' ), 999, 3);
		// Fallback for WooCommerce Blocks - modify product image directly
		add_filter('woocommerce_product_get_image', array( self::class, 'filter_product_image_for_cart' ), 10, 5);
		// ⭐ WooCommerce Cart Block (Store API) - inject vehicle images
		add_filter('woocommerce_store_api_cart_item_images', array( self::class, 'inject_vehicle_image_for_blocks' ), 10, 3);

		// Email order item image — replace placeholder with vehicle image
		add_filter('woocommerce_order_item_thumbnail', array( self::class, 'filter_email_order_item_thumbnail' ), 10, 2);

		// Order processing
		add_action('woocommerce_checkout_create_order_line_item', array( self::class, 'add_order_item_meta' ), 10, 4);
		// The snapshot array would lose every backslash on its way into the row.
		add_action('added_order_item_meta', array( self::class, 'keep_booking_snapshot_backslashes' ), 10, 4);
		// ⭐ Create booking when order is processed - use primary hook with fallback
		add_action('woocommerce_checkout_order_processed', array( self::class, 'create_booking_from_order' ), 10, 3);
		// Safety net: a rental order that still reaches the Store API gets its booking.
		add_action('woocommerce_store_api_checkout_order_processed', array( self::class, 'store_api_order_processed' ), 10, 1);
		add_action('woocommerce_store_api_cart_errors', array( self::class, 'store_api_cart_errors' ), 10, 2);
		// That hook runs for every Store API cart response; these tell it the
		// request that places the order.
		add_filter('rest_request_before_callbacks', array( self::class, 'enter_store_checkout' ), 10, 3);
		add_filter('rest_request_after_callbacks', array( self::class, 'leave_store_checkout' ), 10, 3);
		// Above WooCommerce's own draft-status filter (999).
		add_filter('woocommerce_valid_order_statuses_for_payment', array( self::class, 'refuse_payment_without_booking' ), 1000, 2);
		// Classic order-pay form: before the gateway, a booking the order pays
		// for must still hold its dates.
		add_action('woocommerce_before_pay_action', array( self::class, 'claim_before_pay' ), 10, 1);
		// The order-pay page of a booking cancelled meanwhile says so instead
		// of drawing a form whose submission would be refused.
		add_action('before_woocommerce_pay', array( self::class, 'refuse_cancelled_booking_pay_page' ), 10, 0);
		// No cash on delivery for a rental: the classic checkout, its validation,
		// the order-pay form and the Store API all read this list.
		add_filter('woocommerce_available_payment_gateways', array( self::class, 'without_cash_on_delivery' ), 10, 1);
		// The list is only what is shown; these refuse on every classic entry.
		add_action('woocommerce_after_checkout_validation', array( self::class, 'refuse_cash_on_delivery_at_checkout' ), 20, 2);
		// A line moved to the current price, or from its deposit to the full
		// amount, in any request since the customer last saw it.
		add_action('woocommerce_after_checkout_validation', array( self::class, 'refuse_repriced_rental_at_checkout' ), 10, 2);
		add_action('woocommerce_before_checkout_form', array( self::class, 'name_unpriceable_lines_on_checkout_page' ), 10, 0);
		add_action('woocommerce_before_pay_action', array( self::class, 'refuse_cash_on_delivery_on_pay' ), 5, 1);
		// A refused classic order-pay keeps no COD method (WooCommerce saves it
		// before it counts the notices).
		add_action('woocommerce_after_pay_action', array( self::class, 'forget_refused_cash_on_delivery' ), 10, 1);
		add_filter('woocommerce_no_available_payment_methods_message', array( self::class, 'no_payment_methods_message' ), 10, 1);
		// Classic checkout: billing field labels in the error notices.
		add_action('woocommerce_checkout_process', array( self::class, 'open_field_label_window' ), 5, 0);
		add_action('woocommerce_after_checkout_validation', array( self::class, 'close_field_label_window' ), 10, 0);
		// Fallback hook if primary fails (thankyou page load)
		add_action('woocommerce_thankyou', array( self::class, 'create_booking_from_order_fallback' ), 5, 1);
		add_action('woocommerce_order_status_changed', array( self::class, 'handle_order_status_change' ), 10, 4);
		add_action('mhmrentiva_booking_status_changed', array( self::class, 'sync_completed_to_wc' ), 10, 3);
		// A remaining payment that arrived while the booking was being decided
		// on elsewhere is settled a minute later.
		add_action('mhmrentiva_remaining_settle_retry', array( self::class, 'retry_remaining_settlement' ), 10, 2);

		// ⭐ WooCommerce refund hook - handles actual refund amounts
		add_action('woocommerce_refund_created', array( self::class, 'handle_order_refunded' ), 10, 2);

		// Hide quantity input for booking items
		add_filter('woocommerce_cart_item_quantity', array( self::class, 'disable_cart_quantity' ), 10, 3);

		// Checkout custom fields
		add_filter('woocommerce_checkout_fields', array( self::class, 'reorder_checkout_fields' ), 20, 1);
		add_filter('woocommerce_get_country_locale', array( self::class, 'booking_address_locale' ), 20, 1);
		add_filter('woocommerce_get_country_locale_default', array( self::class, 'booking_address_locale' ), 20, 1);
		add_filter('woocommerce_checkout_fields', array( self::class, 'add_checkout_payment_type_field' ), 10, 1);
		add_action('woocommerce_checkout_update_order_meta', array( self::class, 'save_checkout_payment_type' ), 10, 2);
		add_action('woocommerce_review_order_before_payment', array( self::class, 'display_payment_type_field' ), 10);

		// Enqueue checkout CSS
		add_action('wp_enqueue_scripts', array( self::class, 'enqueue_checkout_styles' ), 20);

		// ⭐ Validate availability before checkout (PREVENT PAYMENT)
		add_action('woocommerce_check_cart_items', array( self::class, 'validate_cart_availability' ), 10);
		add_action('woocommerce_checkout_process', array( self::class, 'validate_checkout_availability' ), 10);
		// The classic checkout page answers a refused cart line with "there are
		// some issues" and drops the notice that names it; the line is gone by
		// the time the cart page opens. WooCommerce's own printer says why.
		add_action('woocommerce_cart_has_errors', 'woocommerce_output_all_notices', 5);

		// A guest paying for a rental is offered an account (product decision 2026-11-11).
		add_filter('woocommerce_checkout_registration_enabled', array( self::class, 'offer_account_for_rentals' ));

		// "Your order has been refunded" only when the money went back through the gateway.
		add_filter('woocommerce_email_enabled_customer_refunded_order', array( self::class, 'refunded_mail_only_when_money_moved' ), 10, 3);
		add_filter('woocommerce_email_enabled_customer_partially_refunded_order', array( self::class, 'refunded_mail_only_when_money_moved' ), 10, 3);

		// AJAX handlers for payment type change
		add_action('wp_ajax_mhmrentiva_update_booking_payment_type', array( self::class, 'ajax_update_payment_type' ));
		add_action('wp_ajax_nopriv_mhmrentiva_update_booking_payment_type', array( self::class, 'ajax_update_payment_type' ));

		// ⭐ Add "Return to Cart" link at checkout
		add_action('woocommerce_checkout_before_order_review', array( self::class, 'add_return_to_cart_link' ), 10);
		add_action('woocommerce_checkout_order_review', array( self::class, 'add_return_to_cart_link_in_review' ), 5);

		// ⭐ Inject Custom VAT Row
		add_action('woocommerce_review_order_before_order_total', array( self::class, 'add_custom_tax_row_checkout' ));

		// ⭐ Clean Total HTML (Remove tax suffix)
		add_filter('woocommerce_cart_totals_order_total_html', array( self::class, 'clean_checkout_total_html' ), 999);

		// Journey step bar and Rentiva summary on the checkout and thank-you pages.
		CheckoutJourney::register();
		OnePageBooking::register();

		// The optional prepayment notice before a booking is placed (off by default).
		\MHMRentiva\Admin\Payment\Notice\PrepaymentNotice::register();
	}

	/**
	 * Enqueue checkout styles
	 */
	public static function enqueue_checkout_styles(): void
	{
		// The journey's styles and rvs-checkout.css go in the head, before the
		// hooks that draw. The Cart and Mini-Cart blocks' image script is
		// enqueued as they render (RentalCheckoutLook::with_block_image_injector()).
		CheckoutJourney::enqueue_assets();
	}

	/**
	 * Get vehicle images for cart items
	 *
	 * @return array Vehicle images keyed by cart item key
	 */
	public static function cart_vehicle_images(): array
	{
		$images = array();

		if (! function_exists('WC') || ! WC()->cart) {
			return $images;
		}

		foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
			$normalized = self::get_normalized_booking_data($cart_item);
			$vehicle_id = $normalized['vehicle_id'];

			// Fallback: If no vehicle_id but we have booking_id, fetch from booking meta
			if (! $vehicle_id && $normalized['booking_id']) {
				$vehicle_id = (int) get_post_meta($normalized['booking_id'], '_mhmrentiva_vehicle_id', true);
			}

			if ($vehicle_id) {
				$thumbnail_id = get_post_thumbnail_id($vehicle_id);
				if ($thumbnail_id) {
					$thumbnail_src = wp_get_attachment_image_src($thumbnail_id, 'woocommerce_thumbnail');
					if ($thumbnail_src) {
						$images[ $cart_item_key ] = array(
							'url'    => $thumbnail_src[0],
							'srcset' => wp_get_attachment_image_srcset($thumbnail_id, 'woocommerce_thumbnail') ?: '',
							'alt'    => get_the_title($vehicle_id),
						);
					}
				}
			}
		}

		return $images;
	}

	/**
	 * Ensure WooCommerce session and cart are initialized
	 *
	 * @return bool True if cart is available, false otherwise
	 */
	private static function ensure_wc_session(): bool
	{
		if (! class_exists('WooCommerce')) {
			return false;
		}

		// Initialize WooCommerce session and cart if missing (common in admin-post.php)
		if (! isset(\WC()->cart) || null === \WC()->cart) {
			if (function_exists('wc_load_cart')) {
				call_user_func('wc_load_cart');
			} elseif (function_exists('WC') && isset(\WC()->session)) {
				// Fallback manual load
				/** @var mixed $session */
				$session = \WC()->session;
				if (method_exists($session, 'has_session') && ! $session->has_session()) {
					$session->set_customer_session_cookie(true);
				}

				$cart_class = '\WC_Cart';
				if (class_exists($cart_class)) {
					\WC()->cart = new $cart_class();
					// Load cart from session
					if (method_exists(\WC()->cart, 'get_cart')) {
						\WC()->cart->get_cart();
					}
				}
			}
		}

		return isset(\WC()->cart);
	}

	/**
	 * Get normalized booking data from cart item
	 * Returns booking ID, booking data, vehicle ID in a consistent format
	 *
	 * @param array $cart_item Cart item array
	 * @return array{booking_id: int|null, booking_data: array|null, vehicle_id: int|null}
	 */
	private static function get_normalized_booking_data(array $cart_item): array
	{
		$booking_id   = null;
		$booking_data = null;
		$vehicle_id   = null;

		// Check for existing booking (legacy)
		if (isset($cart_item['mhmrentiva_booking_id'])) {
			$booking_id = (int) $cart_item['mhmrentiva_booking_id'];
			$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		}
		// Check for pending booking (from cart data)
		elseif (isset($cart_item['mhmrentiva_booking_data']) && is_array($cart_item['mhmrentiva_booking_data'])) {
			$booking_data = $cart_item['mhmrentiva_booking_data'];
			$vehicle_id   = (int) ( $booking_data['vehicle_id'] ?? 0 );
		}

		return array(
			'booking_id'   => $booking_id,
			'booking_data' => $booking_data,
			'vehicle_id'   => $vehicle_id,
		);
	}

	/**
	 * Local date and time (site timezone) as the real instant.
	 *
	 * @param string $date Date string (Y-m-d format)
	 * @param string $time Time string (H:i format, optional; empty = 00:00)
	 * @return int|null Timestamp or null on failure
	 */
	private static function parse_datetime_to_timestamp(string $date, string $time = ''): ?int
	{
		$time = trim($time);

		return \MHMRentiva\Admin\Booking\Helpers\SiteTime::instant(trim($date), '' === $time ? '00:00' : $time);
	}

	/**
	 * WooCommerce's "Create an account?" box on the checkout, while a rental
	 * is in the cart.
	 *
	 * A guest could book, then had no way back to the booking: My Account
	 * asks for a login, and the store's "allow customers to create an account
	 * during checkout" is off by default. The store setting is not changed --
	 * other carts follow it -- and a store that already offers accounts keeps
	 * offering them. The booking reaches the new account through the order's
	 * customer id (with_order_contact()).
	 *
	 * @param mixed $enabled What the store setting (or an earlier filter) decided.
	 */
	public static function offer_account_for_rentals($enabled): bool
	{
		if ($enabled) {
			return true;
		}

		// The filter also runs where no cart is loaded (admin, some REST).
		$cart = function_exists('WC') ? \WC()->cart : null;
		if (! $cart instanceof \WC_Cart) {
			return false;
		}

		foreach ($cart->get_cart() as $item) {
			if (! empty($item['mhmrentiva_booking_pending'])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * WooCommerce's "your order has been refunded" customer e-mail, on a
	 * rental order, only for a refund whose money went back through the
	 * gateway.
	 *
	 * A refund paid back by hand (bank transfer, cash; the order screen's
	 * "Refund manually", or a Rentiva refund on an order whose gateway cannot
	 * refund) still has to be transferred, so "has been refunded" is not true
	 * yet. Rentiva's own refund e-mail goes out on both paths and says the
	 * amount will be transferred; when the transfer is confirmed it says so
	 * again. When Rentiva's e-mail cannot reach the customer (its refund
	 * template or outgoing mail switched off, no address on the booking),
	 * WooCommerce's stays, so the customer still hears about the refund.
	 * Orders without a rental follow WooCommerce.
	 *
	 * Reads the refund object (WC_Order_Refund::get_refunded_payment(), set
	 * only after the gateway accepted the refund), not the running request,
	 * so a shop that defers its transactional e-mails gets the same answer.
	 *
	 * @param mixed $enabled What the e-mail's setting (or an earlier filter) decided.
	 * @param mixed $order   The order the e-mail is about.
	 * @param mixed $email   The e-mail.
	 */
	public static function refunded_mail_only_when_money_moved($enabled, $order = null, $email = null): bool
	{
		if (! $enabled) {
			return false;
		}

		if (! $email instanceof \WC_Email_Customer_Refunded_Order || ! $order instanceof \WC_Order) {
			return true;
		}

		$refund = $email->refund;
		if (! $refund instanceof \WC_Order_Refund || $refund->get_refunded_payment()) {
			return true;
		}

		$booking_id = self::get_booking_id_from_order($order);
		if (null === $booking_id) {
			return true;
		}

		return ! \MHMRentiva\Admin\Emails\Notifications\RefundNotifications::reaches_customer($booking_id);
	}

	/**
	 * A rental line's span as instants, or null when its dates do not parse.
	 *
	 * @param array<string, mixed> $booking_data
	 * @return array{0: int, 1: int}|null
	 */
	private static function rental_span(array $booking_data): ?array
	{
		$start = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), (string) ( $booking_data['pickup_time'] ?? '00:00' ));
		$end   = self::parse_datetime_to_timestamp( (string) ( $booking_data['dropoff_date'] ?? '' ), (string) ( $booking_data['dropoff_time'] ?? '23:59' ));

		return ( $start && $end ) ? array( $start, $end ) : null;
	}

	/**
	 * The cart keys of rental lines of the same vehicle whose dates overlap
	 * this rental. Back-to-back rentals (one returned when the next is picked
	 * up) do not overlap.
	 *
	 * @param array<string, mixed> $booking_data
	 * @return string[]
	 */
	private static function overlapping_rental_keys(array $booking_data): array
	{
		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );
		$span       = self::rental_span($booking_data);
		// The cart is there: the only caller ran ensure_wc_session() first.
		if (! $vehicle_id || null === $span) {
			return array();
		}

		$keys = array();
		foreach (\WC()->cart->get_cart() as $key => $item) {
			if (empty($item['mhmrentiva_booking_pending']) || ! isset($item['mhmrentiva_booking_data'])) {
				continue;
			}
			$other = $item['mhmrentiva_booking_data'];
			if ( (int) ( $other['vehicle_id'] ?? 0 ) !== $vehicle_id) {
				continue;
			}
			$other_span = self::rental_span($other);
			if (null !== $other_span && $span[0] < $other_span[1] && $other_span[0] < $span[1]) {
				$keys[] = (string) $key;
			}
		}

		return $keys;
	}

	/**
	 * The new line is in: the lines it replaces go, and the customer is told
	 * once.
	 *
	 * @param string[]             $old_keys     From overlapping_rental_keys(), read before the add.
	 * @param array<string, mixed> $booking_data
	 * @param bool                 $tell         Whether the customer is told the cart held another line.
	 */
	private static function replace_rental_lines(array $old_keys, array $booking_data, bool $tell = true): void
	{
		if (array() === $old_keys) {
			return;
		}

		foreach ($old_keys as $key) {
			\WC()->cart->remove_cart_item($key);
		}
		\WC()->cart->calculate_totals();

		$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );
		$span       = self::rental_span($booking_data);
		if ($tell && null !== $span && function_exists('wc_add_notice')) {
			\wc_add_notice(
				sprintf(
					/* translators: 1: Vehicle title, 2: Pickup date, 3: Dropoff date */
					__('Your cart already held "%1$s" for overlapping dates. It now holds your latest choice (%2$s - %3$s).', 'mhm-rentiva'),
					get_the_title($vehicle_id),
					wp_date(get_option('date_format'), $span[0]),
					wp_date(get_option('date_format'), $span[1])
				),
				'notice'
			);
		}
	}

	/**
	 * The key a line got when it entered the cart (BookingResources::LINE_KEY);
	 * '' for a line from before it.
	 *
	 * @param array<string, mixed> $booking_data
	 */
	private static function line_key(array $booking_data): string
	{
		$key = $booking_data[ BookingResources::LINE_KEY ] ?? '';

		return is_string($key) ? $key : '';
	}

	/**
	 * Whether this rental line overlaps an EARLIER rental line of the same
	 * vehicle in the same cart. $seen holds the spans of the lines walked so
	 * far that STAY in the cart (the caller records them), so a pair is
	 * reported once, on its second line, and a line already removed for
	 * another reason never takes a later line with it.
	 *
	 * @param array<int, array<int, array{0: int, 1: int}>> $seen
	 */
	private static function overlaps_own_cart_line(array $seen, int $vehicle_id, int $start_ts, int $end_ts): bool
	{
		foreach ($seen[ $vehicle_id ] ?? array() as $span) {
			if ($start_ts < $span[1] && $span[0] < $end_ts) {
				return true;
			}
		}

		return false;
	}

	/** The cart clashes with itself, not with another customer. */
	private static function own_cart_clash_notice(int $vehicle_id): string
	{
		return sprintf(
			/* translators: %s: Vehicle title */
			__('Your cart holds "%s" more than once for overlapping dates. Remove the extra line to continue.', 'mhm-rentiva'),
			get_the_title($vehicle_id)
		);
	}

	/**
	 * Add booking data to WooCommerce cart (without creating booking yet)
	 * Booking will be created when order is processed
	 *
	 * @param array $booking_data Booking data array
	 * @param float $amount Amount to charge (deposit or full)
	 * @return bool Success
	 */
	public static function add_booking_data_to_cart(array $booking_data, float $amount): bool
	{
		return self::put_rental_in_cart($booking_data, $amount, false);
	}

	/**
	 * One-page booking (OnePageBooking): the chosen rental takes the place of
	 * every rental line that can still be changed, whatever its vehicle and
	 * dates, and nothing is said about it. They go only once the new one is in.
	 * Its agreement is accepted on the checkout page (TERMS_DUE).
	 *
	 * @param array<string, mixed> $booking_data The snapshot of BookingForm::rental_line().
	 * @param float                $amount       What it charges now.
	 */
	public static function enter_single_rental(array $booking_data, float $amount): bool
	{
		return self::put_rental_in_cart($booking_data, $amount, true);
	}

	/**
	 * Another window or other add-ons for a rental line, in place: the key stays,
	 * so a page that shows the line keeps pointing at it.
	 *
	 * The snapshot is always priced for a deposit and the customer's choice is
	 * applied to it as the payment cards do (apply_payment_type()): one priced
	 * for "full" has deposit = total, and the deposit card would be gone.
	 *
	 * @param string               $key          The cart key.
	 * @param array<string, mixed> $booking_data The new snapshot, of BookingForm::rental_line().
	 * @param string               $choice       'deposit' or 'full'.
	 * @return bool False when the line is not there or cannot be changed.
	 */
	public static function change_rental_line(string $key, array $booking_data, string $choice): bool
	{
		$cart = function_exists('WC') ? \WC()->cart : null;
		$line = $cart instanceof \WC_Cart ? $cart->get_cart_item($key) : array();
		if (! $cart instanceof \WC_Cart || array() === $line || ! self::is_changeable_rental_line($line)) {
			return false;
		}

		// An agreement accepted for this line stays accepted: its text is the site's, not the window's.
		// Unless the site has another text by now.
		$accepted = array_intersect_key(
			$line['mhmrentiva_booking_data'],
			array_flip(array( 'terms_accepted_at', 'terms_version', 'terms_text' ))
		);
		$in_force = \MHMRentiva\Admin\Frontend\Shortcodes\BookingForm::agreement_acceptance();
		if (array() !== $in_force && $in_force['terms_version'] !== ( $accepted['terms_version'] ?? '' )) {
			$accepted = array();
		}
		$booking_data                = $accepted + $booking_data;
		$booking_data['addon_lines'] = self::price_rental_addon_lines($booking_data);

		$line_key = self::line_key($line['mhmrentiva_booking_data']);
		if ('' !== $line_key) {
			$booking_data[ BookingResources::LINE_KEY ] = $line_key;
		}

		$cart->cart_contents[ $key ]['mhmrentiva_booking_data'] = $booking_data;
		if (array() === $accepted) {
			// Also for a line of the two-step form, from before the site had an agreement.
			$cart->cart_contents[ $key ][ self::TERMS_DUE ] = true;
		}
		// The customer reads the new total in the answer to this very request.
		unset(
			$cart->cart_contents[ $key ][ self::PRICE_UNCONFIRMED ],
			$cart->cart_contents[ $key ][ self::PRICE_UNCONFIRMED_CLASSIC ],
			$cart->cart_contents[ $key ][ self::PRICE_REFUSED ]
		);
		self::apply_payment_type($cart, 'full' === $choice ? 'full' : 'deposit');

		return true;
	}

	/**
	 * A rental line whose window, add-ons or vehicle may still change: not yet
	 * booked by an order, not a transfer, not a request (pay at pickup).
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function is_changeable_rental_line(array $cart_item): bool
	{
		return self::is_repriceable_rental_line($cart_item) && ! PayAtPickup::is_request_line($cart_item);
	}

	/**
	 * @param array<string, mixed> $booking_data
	 * @param bool                 $only One-page booking: the cart's other changeable rentals go.
	 */
	private static function put_rental_in_cart(array $booking_data, float $amount, bool $only): bool
	{
		if (! self::ensure_wc_session()) {
			return false;
		}

		$product_id = self::get_booking_product_id();
		if (! $product_id) {
			return false;
		}

		// A sample is refused for a transfer too, whoever built the line.
		if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses( (int) ( $booking_data['vehicle_id'] ?? 0 ))) {
			\wc_add_notice(\MHMRentiva\Admin\Vehicle\Samples\SampleGate::message(), 'error');
			return false;
		}

		// The rental rules (pickup date, min and max days), before the line exists.
		$rule_refusal = self::rental_rule_refusal($booking_data);
		if (null !== $rule_refusal) {
			\wc_add_notice($rule_refusal, 'error');
			return false;
		}

		// The same vehicle for overlapping dates is the same rental chosen again
		// (browser Back, then "Book now"): the newer choice replaces the line.
		// Left in, it became a second line the checkout then refused as "booked
		// by another customer" (PR-B). The old lines go only once the new one is
		// in: a failed add keeps them. What takes no vehicle replaces nothing:
		// two more places on the same run are two more places.
		$old_keys = self::overlapping_rental_keys($booking_data);
		if ($only) {
			$changeable = array_filter(\WC()->cart->get_cart(), array( self::class, 'is_changeable_rental_line' ));
			$old_keys   = array_values(array_unique(array_merge($old_keys, array_map('strval', array_keys($changeable)))));
		}

		// A rental request (pay at pickup) shares a cart with requests only.
		if (! RequestCartRule::admits_booking($booking_data, $old_keys)) {
			return false;
		}

		// A booking whose remainder is paid online is paid on its own: it does
		// not join other lines, and nothing joins it. The cart is never emptied
		// for it -- other lines may belong to another plugin.
		if (! RemainingCartRule::admits_booking($booking_data, $old_keys)) {
			return false;
		}

		// The add-on rows as priced now, beside the charge fixed now: an add-on
		// re-priced, renamed or deleted before checkout keeps its row.
		if (! isset($booking_data['addon_lines'])) {
			$booking_data['addon_lines'] = self::price_rental_addon_lines($booking_data);
		}

		// Its own, whatever the caller copied it from. It also keeps WooCommerce
		// from merging an identical line into quantity 2.
		$booking_data[ BookingResources::LINE_KEY ] = wp_generate_uuid4();

		// Store booking data in cart item (will be used to create booking after payment)
		$cart_item_data = array(
			'mhmrentiva_booking_data'    => $booking_data, // ⭐ Store full booking data instead of booking_id
			'mhmrentiva_booking_price'   => $amount,
			'mhmrentiva_booking_pending' => true, // Flag to indicate booking is not created yet
		);
		if ($only) {
			$cart_item_data[ self::TERMS_DUE ] = true;
		}

		try {
			$new_key = \WC()->cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data);
		} catch (\Exception $e) {
			AdvancedLogger::error('Failed to add to cart', array( 'exception' => $e->getMessage() ), AdvancedLogger::CATEGORY_PAYMENT);
			return false;
		}

		// add_to_cart() answers false (with its own notice) when WooCommerce
		// refuses the line; reporting success then sent the customer to an
		// empty checkout.
		if (! is_string($new_key) || '' === $new_key) {
			return false;
		}

		self::replace_rental_lines($old_keys, $booking_data, ! $only);

		return true;
	}

	/**
	 * Add booking to WooCommerce cart (legacy method - for existing bookings)
	 *
	 * @param int   $booking_id Booking ID
	 * @param float $amount Amount to charge (deposit or full)
	 * @return bool Success
	 */
	public static function add_booking_to_cart(int $booking_id, float $amount): bool
	{
		if (! self::ensure_wc_session()) {
			return false;
		}

		$product_id = self::get_booking_product_id();
		if (! $product_id) {
			return false;
		}

		// Empty cart first (optional, depending on business logic)
		// WC()->cart->empty_cart();

		$cart_item_data = array(
			'mhmrentiva_booking_id'    => $booking_id,
			'mhmrentiva_booking_price' => $amount,
		);

		// The cart's own admission rule: a booking paid online by a deadline
		// is paid on its own. WC_Cart::add_to_cart() runs no validation
		// filter, so it is asked here; the cart is left as it is.
		if (! \MHMRentiva\Admin\Payment\Remaining\RemainingCartRule::admits_line($cart_item_data)) {
			return false;
		}

		try {
			\WC()->cart->add_to_cart($product_id, 1, 0, array(), $cart_item_data);
			return true;
		} catch (\Exception $e) {
			AdvancedLogger::error(
				'Failed to add booking to cart',
				array(
					'booking_id' => $booking_id,
					'exception'  => $e->getMessage(),
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);
			return false;
		}
	}

	/**
	 * Get or create the placeholder product for bookings
	 */
	public static function get_booking_product_id(): int
	{
		$product_id = 0;
		if (function_exists('wc_get_product_id_by_sku')) {
			$product_id = call_user_func('wc_get_product_id_by_sku', self::PRODUCT_SKU);
		}

		if ($product_id) {
			return $product_id;
		}

		// Create product if not exists
		$product_class = '\WC_Product_Simple';
		if (class_exists($product_class)) {
			/** @var mixed $product */
			$product = new $product_class();
			$product->set_name(__('Vehicle Rental Booking', 'mhm-rentiva'));
			$product->set_sku(self::PRODUCT_SKU);
			$product->set_price(0);
			$product->set_regular_price(0);
			$product->set_virtual(true);
			$product->set_sold_individually(true);
			$product->set_status('publish');
			$product->set_catalog_visibility('hidden');
			$product->save();

			return $product->get_id();
		}

		return 0;
	}

	/**
	 * Restore custom data from session
	 */
	public static function get_cart_item_from_session($cart_item, $values)
	{
		if (isset($values['mhmrentiva_booking_id'])) {
			$cart_item['mhmrentiva_booking_id']    = $values['mhmrentiva_booking_id'];
			$cart_item['mhmrentiva_booking_price'] = $values['mhmrentiva_booking_price'];
		}
		// ⭐ Also restore pending booking data
		if (isset($values['mhmrentiva_booking_data'])) {
			$cart_item['mhmrentiva_booking_data']    = $values['mhmrentiva_booking_data'];
			$cart_item['mhmrentiva_booking_price']   = $values['mhmrentiva_booking_price'];
			$cart_item['mhmrentiva_booking_pending'] = $values['mhmrentiva_booking_pending'] ?? true;
		}

		self::name_booking_line($cart_item);

		return $cart_item;
	}

	/**
	 * Put the booking's own name on its cart line's product object.
	 *
	 * Every booking rides on one hidden product (PRODUCT_SKU), whose stored title
	 * says nothing about what was booked. WooCommerce loads a separate product
	 * object for each cart line (WC_Cart_Session::get_cart_from_session(),
	 * WC_Cart::add_to_cart()), so naming that object changes only this line and
	 * never the stored product. Every surface reads it from there: the block and
	 * mini cart (Store API CartItemSchema, `get_title()`), the classic cart and
	 * checkout (`get_name()`), and the order line saved at checkout
	 * (WC_Checkout::create_order_line_items(), `'name' => $product->get_name()`),
	 * which order-received, My Account, emails and the admin order screen show.
	 *
	 * @param array<string, mixed> $cart_item Cart line with its `data` product.
	 */
	private static function name_booking_line(array $cart_item): void
	{
		if (! isset($cart_item['data']) || ! ( $cart_item['data'] instanceof \WC_Product )) {
			return;
		}
		if (! isset($cart_item['mhmrentiva_booking_data']) && ! isset($cart_item['mhmrentiva_booking_id'])) {
			return;
		}

		$cart_item['data']->set_name(self::booking_line_name($cart_item));
	}

	/**
	 * The name a booking's cart and order line carries.
	 *
	 * A rental is named after its vehicle, a line without one after what is
	 * booked instead. Lite cannot name a transfer (its
	 * locations belong to the Pro add-on), so a transfer -- like a line whose
	 * vehicle is gone -- keeps the generic booking name until a filter answers.
	 *
	 * @param array<string, mixed> $cart_item Cart line.
	 */
	public static function booking_line_name(array $cart_item): string
	{
		$normalized   = self::get_normalized_booking_data($cart_item);
		$booking_data = is_array($normalized['booking_data']) ? $normalized['booking_data'] : array();
		$vehicle_id   = (int) $normalized['vehicle_id'];
		$vehicle_name = $vehicle_id > 0 ? (string) get_post_field('post_title', $vehicle_id, 'raw') : '';
		$is_transfer  = 'transfer' === (string) ( $booking_data['booking_type'] ?? '' );

		$name = __('Vehicle Rental Booking', 'mhm-rentiva');
		$name = array() !== $booking_data ? BookingResources::label_of_data($booking_data, $name) : BookingResources::label_of( (int) $normalized['booking_id'], $name);
		if (! $is_transfer && '' !== $vehicle_name) {
			/* translators: %s: vehicle name */
			$name = sprintf(__('%s rental', 'mhm-rentiva'), $vehicle_name);
		}

		/**
		 * Filters the name of a booking's cart line, which becomes its order line name at checkout.
		 *
		 * @param string               $name         Default name.
		 * @param array<string, mixed> $booking_data Pending booking data (empty for a line that carries only a booking ID).
		 * @param array<string, mixed> $cart_item    The WooCommerce cart line.
		 */
		$filtered = apply_filters('mhmrentiva_cart_item_name', $name, $booking_data, $cart_item);

		return is_string($filtered) && '' !== $filtered ? $filtered : $name;
	}

	/**
	 * Display booking details in cart
	 */
	public static function get_item_data($item_data, $cart_item)
	{
		$normalized   = self::get_normalized_booking_data($cart_item);
		$booking_id   = $normalized['booking_id'];
		$booking_data = $normalized['booking_data'];
		$vehicle_id   = $normalized['vehicle_id'];

		// Check if we're on checkout or cart page - hide vehicle image on both
		$is_checkout = function_exists('is_checkout') && \is_checkout();
		$is_cart     = function_exists('is_cart') && \is_cart();
		$hide_image  = $is_checkout || $is_cart;

		if ($booking_id) {
			$pickup_date  = get_post_meta($booking_id, '_mhmrentiva_pickup_date', true);
			$dropoff_date = get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true);
			$pickup_time  = get_post_meta($booking_id, '_mhmrentiva_pickup_time', true);
			$dropoff_time = get_post_meta($booking_id, '_mhmrentiva_dropoff_time', true);

			// ⭐ Format Date according to WP Settings
			$wp_date_format    = get_option('date_format');
			$formatted_pickup  = $pickup_date ? date_i18n($wp_date_format, strtotime($pickup_date)) : $pickup_date;
			$formatted_dropoff = $dropoff_date ? date_i18n($wp_date_format, strtotime($dropoff_date)) : $dropoff_date;

			// Product name
			$named       = ! $vehicle_id && BookingResources::is_named_booking($booking_id);
			$item_data[] = array(
				'key'   => $named ? __('Booking', 'mhm-rentiva') : __('Vehicle', 'mhm-rentiva'),
				'value' => $named ? BookingResources::label_of( (int) $booking_id) : get_the_title($vehicle_id),
			);

			// Pickup date and time
			$pickup_display = $formatted_pickup;
			if ($pickup_time) {
				$pickup_display .= ' ' . $pickup_time;
			}

			// Dropoff date and time
			$dropoff_display = $formatted_dropoff;
			if ($dropoff_time) {
				$dropoff_display .= ' ' . $dropoff_time;
			}

			$item_data[] = array(
				'key'   => esc_html(PickupWords::pickup_time(PickupWords::of_booking( (int) $booking_id))),
				'value' => $pickup_display,
			);

			// A transfer has no return: its drop-off is the estimated arrival.
			if (! \MHMRentiva\Admin\Booking\Meta\BookingMeta::is_transfer_booking( (int) $booking_id)) {
				$item_data[] = array(
					'key'   => esc_html__('Return Date & Time', 'mhm-rentiva'),
					'value' => $dropoff_display,
				);
			}

			$item_data[] = array(
				'key'   => esc_html__('Booking ID', 'mhm-rentiva'),
				'value' => '#' . $booking_id,
			);

			// Add Payment Type info
			$payment_type = get_post_meta($booking_id, '_mhmrentiva_payment_type', true);
			$type_label   = $payment_type === 'deposit' ? esc_html__('Deposit Payment', 'mhm-rentiva') : esc_html__('Full Payment', 'mhm-rentiva');

			$item_data[] = array(
				'key'   => esc_html__('Payment Type', 'mhm-rentiva'),
				'value' => $type_label,
			);

			// Add remaining amount for deposit payments
			if ($payment_type === 'deposit') {
				$remaining_amount = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
				if ($remaining_amount > 0) {
					$item_data[] = array(
						'key'   => esc_html__('Remaining Amount', 'mhm-rentiva'),
						'value' => self::cart_money($remaining_amount),
					);
				}
			}
		}
		// ⭐ Handle pending booking (from cart data)
		elseif ($booking_data && ( $vehicle_id || BookingResources::is_named($booking_data) )) {
			$name = $vehicle_id ? get_the_title($vehicle_id) : BookingResources::label_of_data($booking_data);
			if ('' !== $name || $vehicle_id) {
				$item_data[] = array(
					'key'   => $vehicle_id ? esc_html__('Vehicle', 'mhm-rentiva') : esc_html__('Booking', 'mhm-rentiva'),
					'value' => $name,
				);
			}

			// ⭐ Format Date according to WP Settings
			$wp_date_format   = get_option('date_format');
			$pickup_raw       = $booking_data['pickup_date'] ?? '';
			$formatted_pickup = $pickup_raw ? date_i18n($wp_date_format, strtotime($pickup_raw)) : $pickup_raw;

			// Pickup date and time
			$pickup_time    = $booking_data['pickup_time'] ?? '';
			$pickup_display = $formatted_pickup;
			if ($pickup_time) {
				$pickup_display .= ' ' . $pickup_time;
			}

			// Dropoff date and time
			$dropoff_raw       = $booking_data['dropoff_date'] ?? '';
			$formatted_dropoff = $dropoff_raw ? date_i18n($wp_date_format, strtotime($dropoff_raw)) : $dropoff_raw;

			$dropoff_time    = $booking_data['dropoff_time'] ?? '';
			$dropoff_display = $formatted_dropoff;
			if ($dropoff_time) {
				$dropoff_display .= ' ' . $dropoff_time;
			}

			$item_data[] = array(
				'key'   => esc_html(PickupWords::pickup_time(PickupWords::of_data($booking_data))),
				'value' => $pickup_display,
			);

			// A transfer has no return: its drop-off is the estimated arrival.
			if (! self::is_transfer_booking($booking_data)) {
				$item_data[] = array(
					'key'   => esc_html__('Return Date & Time', 'mhm-rentiva'),
					'value' => $dropoff_display,
				);
			}

			// One row per add-on with its price -- a rental's; the add-on that
			// prices transfer add-ons lists a transfer's.
			foreach (self::rental_addon_lines($booking_data) as $line) {
				$item_data[] = array(
					'key'   => esc_html($line['title']),
					'value' => self::cart_money( (float) $line['line_total']),
				);
			}

			// Add Payment Type info
			$payment_type = $booking_data['payment_type'] ?? 'deposit';
			$type_label   = $payment_type === 'deposit' ? esc_html__('Deposit Payment', 'mhm-rentiva') : esc_html__('Full Payment', 'mhm-rentiva');
			if (PayAtPickup::is_request_line($cart_item)) {
				$type_label = esc_html(PickupWords::method(PickupWords::of_data($booking_data)));
			}

			$item_data[] = array(
				'key'   => esc_html__('Payment Type', 'mhm-rentiva'),
				'value' => $type_label,
			);

			// Add remaining amount for deposit payments
			if ($payment_type === 'deposit') {
				$remaining_amount = (float) ( $booking_data['remaining_amount'] ?? 0 );
				if ($remaining_amount > 0) {
					$item_data[] = array(
						'key'   => __('Remaining Amount', 'mhm-rentiva'),
						'value' => self::cart_money($remaining_amount),
					);
				}
			}
		}
		return $item_data;
	}

	/**
	 * Override price in cart
	 * ⭐ IMPORTANT: Set price to deposit amount for payment, but tax should be calculated on total price
	 */
	public static function calculate_totals($cart)
	{
		if (is_admin() && ! defined('DOING_AJAX')) {
			return;
		}

		self::request_lines_have_no_deposit($cart);
		self::reprice_rental_lines_to_current_price($cart);
		self::reprice_late_deposit_lines($cart);

		foreach ($cart->get_cart() as $cart_item) {
			if (isset($cart_item['mhmrentiva_booking_price'])) {
				// Set cart item price to deposit amount (for payment)
				$cart_item['data']->set_price($cart_item['mhmrentiva_booking_price']);
				self::name_booking_line($cart_item);
			}
		}
	}

	/**
	 * Cart-line mark: what the line charges was changed and the Store API has
	 * not yet answered with the refusal for it. True for a new price,
	 * UNCONFIRMED_DEPOSIT for a deposit turned into the full amount. Kept in
	 * the session with the line, so a repricing in one request still refuses
	 * the checkout of the next. Every Store API cart response reports it; only
	 * the request that places the order (enter_store_checkout()) and the
	 * classic refusal clear it. A 409 of that request for a locked order or a
	 * changed session clears it too: it brings the cart, with this error in it.
	 * A cart read may never reach the customer: the Mini-Cart block drops the
	 * errors of the reads it makes on page load.
	 */
	public const PRICE_UNCONFIRMED = 'mhmrentiva_price_unconfirmed';

	/**
	 * The classic checkout's own copy of PRICE_UNCONFIRMED, set with it. Only
	 * the classic refusal clears it: a Store API cart read (a mini-cart block
	 * in another tab) tells the open classic checkout nothing.
	 */
	public const PRICE_UNCONFIRMED_CLASSIC = 'mhmrentiva_price_unconfirmed_classic';

	/** The marks' value for a deposit that is no longer available (mark_unconfirmed()). */
	private const UNCONFIRMED_DEPOSIT = 'deposit';

	/**
	 * Cart-line mark (true): the line cannot be priced now (its new quote is
	 * an error). Kept in the session with the line, set and
	 * cleared only by the repricing, and never cleared by a refusal: every
	 * checkout is refused while it stands.
	 */
	public const PRICE_REFUSED = 'mhmrentiva_price_refused';

	/**
	 * Cart line mark: the rental agreement of this line is accepted on the
	 * checkout page, not on the booking form (one-page booking).
	 */
	public const TERMS_DUE = 'mhmrentiva_terms_due';

	/** This request already said, on the classic cart, that a price changed. */
	private static bool $rental_price_notice_added = false;

	/** This request already named, on the classic cart or checkout, the lines without a price. */
	private static bool $unpriceable_notice_added = false;

	/**
	 * The carts whose own last repricing in this request could not read the
	 * calendar for a rental line. Only that cart's repricing changes its entry:
	 * every validation of it refuses. Weak keys: one request may total several
	 * carts, and a cart that is gone must not pass its state to a later object.
	 *
	 * @var \WeakMap<\WC_Cart, true>|null
	 */
	private static ?\WeakMap $unreadable_price_carts = null;

	/** The Store API request placing an order, while it runs (enter_store_checkout()). */
	private static ?\WP_REST_Request $store_checkout = null;

	/**
	 * Whether a Store API request is placing an order (POST /checkout), not
	 * paying one that exists (POST /checkout/{id}).
	 *
	 * @internal Read by RequestCheckout.
	 */
	public static function is_placing_store_order(): bool
	{
		return null !== self::$store_checkout;
	}

	/** Whether this request places the order, on either checkout. */
	private static function is_placing_order(): bool
	{
		return doing_action('woocommerce_checkout_order_processed') || self::is_placing_store_order();
	}

	/**
	 * Forget everything this class remembers for one request: the cart and
	 * checkout flags, the unlocked-write outcome, the pay-page and cash on
	 * delivery refusals and the request start.
	 *
	 * @internal For tests, which run many "requests" in one PHP process.
	 */
	public static function reset_request_state(): void
	{
		self::$rental_price_notice_added = false;
		self::$unpriceable_notice_added  = false;
		self::$unreadable_price_carts    = null;
		self::$store_checkout            = null;
		self::$unlocked_outcome          = array();
		self::$pay_page_refused          = 0;
		self::$cod_was_the_only_gateway  = false;
		self::$cod_refused_pay_order     = 0;
		self::$request_started           = null;
	}

	/**
	 * A line that became a request (pay at pickup) after it was filled says the
	 * whole amount: its deposit, and the one kept for switching back, go.
	 *
	 * Nothing is announced. The marks that make a checkout refuse once ask the
	 * customer to look at what they are about to be charged, and a request
	 * charges nothing; one left from a deposit lost earlier goes too. A price
	 * that itself changed is still found, and said, by the repricing after this.
	 *
	 * @param mixed $cart The cart being totalled.
	 */
	private static function request_lines_have_no_deposit($cart): void
	{
		if (! $cart instanceof \WC_Cart || ! PayAtPickup::any_active() || self::is_order_pay_request()) {
			return;
		}

		foreach ($cart->get_cart() as $key => $cart_item) {
			if (! is_array($cart_item) || ! PayAtPickup::is_request_line($cart_item)) {
				continue;
			}

			$booking_data = $cart_item['mhmrentiva_booking_data'];
			$total        = (float) ( $booking_data['total_price'] ?? 0 );
			if ('full' !== self::snapshot_payment_type($booking_data) || self::full_was_chosen_over_deposit($booking_data)) {
				$cart->cart_contents[ $key ]['mhmrentiva_booking_data'] = self::as_full_payment($booking_data);
			}
			$cart->cart_contents[ $key ]['mhmrentiva_booking_price'] = $total;

			foreach (array( self::PRICE_UNCONFIRMED, self::PRICE_UNCONFIRMED_CLASSIC ) as $mark) {
				if (self::UNCONFIRMED_DEPOSIT === ( $cart_item[ $mark ] ?? null )) {
					unset($cart->cart_contents[ $key ][ $mark ]);
				}
			}
		}
	}

	/**
	 * A rental line still to be booked is charged the current price, like any
	 * WooCommerce product (spec §7).
	 *
	 * The line was priced when it entered the cart; the pricing calendar, the
	 * daily price or the deposit terms may have changed since. One new quote
	 * (BookingForm::payment_fields(), what the form submits) gives every
	 * money field; when the total differs in cents, or the payment type
	 * differs (rental_money_differs()), all of them, the add-on rows and the
	 * charged amount are written
	 * together, and the line is marked PRICE_UNCONFIRMED (and _CLASSIC): the
	 * next checkout is refused once, so the order is not placed on a total the customer
	 * has not seen. A snapshot from an older release (no `addon_lines`, fewer
	 * keys) is rewritten in the same way, its other keys kept.
	 *
	 * Never repriced: a line paying for a booking that exists (an existing
	 * booking's line, a retried order whose first attempt booked it), a
	 * transfer of a vehicle (the add-on priced it), the order-pay page
	 * (remaining payments and admin payment links are orders, paid there), and
	 * anything already an order. What an add-on sells without a vehicle is
	 * priced by its own resource (BookingResource::quote()), a transfer too.
	 * When the calendar cannot be read the line is left as it is
	 * and the checkout is refused (spec §2: no default price).
	 *
	 * @param mixed $cart The cart being totalled.
	 */
	private static function reprice_rental_lines_to_current_price($cart): void
	{
		if (! $cart instanceof \WC_Cart || self::is_order_pay_request()) {
			return;
		}

		self::$unreadable_price_carts ??= new \WeakMap();
		unset(self::$unreadable_price_carts[ $cart ]);

		$changed = false;
		foreach ($cart->get_cart() as $key => $cart_item) {
			if (! is_array($cart_item) || ! ( self::is_repriceable_rental_line($cart_item) || self::is_repriceable_named_line($cart_item) )) {
				continue;
			}

			$booking_data = $cart_item['mhmrentiva_booking_data'];
			$named        = BookingResources::is_named($booking_data);
			$vehicle_id   = (int) ( $booking_data['vehicle_id'] ?? 0 );
			$pickup_time  = (string) ( $booking_data['pickup_time'] ?? '' );
			$start_ts     = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), $pickup_time);
			// The form returns the vehicle at the pickup hour.
			$end_ts = self::parse_datetime_to_timestamp( (string) ( $booking_data['dropoff_date'] ?? '' ), (string) ( $booking_data['dropoff_time'] ?? $pickup_time ));
			if ( ( $vehicle_id <= 0 && ! $named ) || ! $start_ts || ! $end_ts || $end_ts <= $start_ts) {
				continue;
			}

			$resource  = BookingResources::for_data($booking_data);
			$requested = self::snapshot_payment_type($booking_data);

			try {
				$money = self::line_money($resource, $start_ts, $end_ts, $booking_data, $requested);

				$deposit_choice = null !== $money && self::full_was_chosen_over_deposit($booking_data) && self::rental_money_differs($booking_data, $money)
					? self::deposit_choice(self::line_money($resource, $start_ts, $end_ts, $booking_data, 'deposit'))
					: array();
			} catch (\MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e) {
				$e->report('cart_reprice', array( 'vehicle_id' => $vehicle_id ));
				self::$unreadable_price_carts[ $cart ] = true;
				continue;
			}
			// No price at all now (the daily price is gone, the snapshot's
			// payment type is unknown): the stale price is not charged. The line
			// is kept and refused at every checkout until it can be priced again.
			if (null === $money) {
				$cart->cart_contents[ $key ][ self::PRICE_REFUSED ] = true;
				continue;
			}
			unset($cart->cart_contents[ $key ][ self::PRICE_REFUSED ]);

			if (! self::rental_money_differs($booking_data, $money)) {
				continue;
			}

			// A deposit no longer allowed for this pickup. With the same total that
			// is all that changed: the late-deposit repricing's work
			// (reprice_late_deposit_lines()).
			$deposit_ended = 'deposit' === $requested && 'full' === $money['payment_type']
				&& ! $resource->deposit_allowed($start_ts);
			if ($deposit_ended && self::cents($money['total_price']) === self::cents( (float) ( $booking_data['total_price'] ?? 0 ))) {
				continue;
			}

			$money = array_replace($money, $deposit_choice);
			foreach ($money as $field => $value) {
				if ('amount_to_pay' !== $field) {
					$booking_data[ $field ] = $value;
				}
			}
			if (isset($booking_data['pay_now_price'])) {
				$booking_data['pay_now_price'] = $money['amount_to_pay'];
			}
			if (! $named) {
				$booking_data['addon_lines'] = self::price_rental_addon_lines($booking_data);
			}

			$cart->cart_contents[ $key ]['mhmrentiva_booking_data']  = $booking_data;
			$cart->cart_contents[ $key ]['mhmrentiva_booking_price'] = $money['amount_to_pay'];
			self::mark_unconfirmed($cart, (string) $key, $deposit_ended ? self::UNCONFIRMED_DEPOSIT : true);

			$changed = true;
		}

		// The classic cart says so on the page; the block cart hears it as the
		// checkout refusal (store_api_cart_errors()).
		if ($changed && ! self::$rental_price_notice_added && function_exists('wc_add_notice')
			&& ! ( function_exists('WC') && \WC()->is_store_api_request() )) {
			wc_add_notice(self::rental_repriced_notice(), 'notice');
			self::$rental_price_notice_added = true;
		}

		self::name_unpriceable_lines_on_cart_page($cart);
	}

	/**
	 * What the line's resource says it costs now: every money field and nothing
	 * else, or null. Half an answer would leave the line at another price.
	 *
	 * @param array<string, mixed> $booking_data
	 * @return array<string, mixed>|null
	 * @throws \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable When it could not be read.
	 */
	private static function line_money(BookingResource $resource, int $start_ts, int $end_ts, array $booking_data, string $payment_type): ?array
	{
		$fields = array( 'payment_type', 'total_price', 'deposit_amount', 'remaining_amount', 'deposit_type', 'deposit_percentage', 'payment_display', 'amount_to_pay' );
		$money  = array_intersect_key($resource->quote($start_ts, $end_ts, $booking_data, $payment_type) ?? array(), array_flip($fields));

		return count($money) === count($fields) && is_numeric($money['total_price']) && is_numeric($money['amount_to_pay']) ? $money : null;
	}

	/**
	 * Mark a line whose charge changed, for both checkouts; each refuses once.
	 *
	 * One reason per mark. When both apply, the lost deposit wins, whichever
	 * came first: only its notice says that the full amount is now due, and it
	 * too asks the customer to check the new total. The price notice alone
	 * would leave the step from a deposit to the whole total unexplained.
	 *
	 * @param true|string $reason True for a new price, or UNCONFIRMED_DEPOSIT.
	 */
	private static function mark_unconfirmed(\WC_Cart $cart, string $key, $reason): void
	{
		foreach (array( self::PRICE_UNCONFIRMED, self::PRICE_UNCONFIRMED_CLASSIC ) as $mark) {
			if (self::UNCONFIRMED_DEPOSIT !== ( $cart->cart_contents[ $key ][ $mark ] ?? null )) {
				$cart->cart_contents[ $key ][ $mark ] = $reason;
			}
		}
	}

	/**
	 * Say on the classic cart page which lines have no price, before the
	 * checkout refuses them. Where the Cart block is drawn, it shows the Store
	 * API's error.
	 */
	private static function name_unpriceable_lines_on_cart_page(\WC_Cart $cart): void
	{
		if (self::$unpriceable_notice_added || ! function_exists('wc_add_notice') || wp_doing_ajax() || \WC()->is_store_api_request()
			|| ! \is_cart() || \is_checkout()) {
			return;
		}

		$messages = self::unpriceable_line_messages($cart);
		if (array() === $messages || CheckoutJourney::draws_cart_block()) {
			return;
		}

		foreach ($messages as $message) {
			// One left unprinted by an earlier request is still in the session.
			if (! wc_has_notice($message, 'notice')) {
				wc_add_notice($message, 'notice');
			}
		}
		self::$unpriceable_notice_added = true;
	}

	/**
	 * Say it when the classic checkout opens too, not only when it refuses.
	 *
	 * Printed here as an error rather than queued: WooCommerce draws no
	 * checkout form while an error is queued, and checkout.js removes printed
	 * errors, not plain notices, when it shows the refusal of a submission.
	 * The order-review request does not run this hook.
	 */
	public static function name_unpriceable_lines_on_checkout_page(): void
	{
		$cart = function_exists('WC') ? \WC()->cart : null;
		if (self::$unpriceable_notice_added || ! $cart instanceof \WC_Cart) {
			return;
		}

		foreach (self::unpriceable_line_messages($cart) as $message) {
			wc_print_notice($message, 'error');
			self::$unpriceable_notice_added = true;
		}
	}

	/**
	 * What to tell the customer of each line that has no price, once per
	 * vehicle. Escaped: a WooCommerce notice and a Store API error are HTML.
	 * One nobody answers for has no name either; the cart checks refuse it
	 * (named_line_refusal()).
	 *
	 * @return list<string>
	 */
	private static function unpriceable_line_messages(\WC_Cart $cart): array
	{
		$messages = array();
		foreach ($cart->get_cart() as $cart_item) {
			if (! is_array($cart_item) || empty($cart_item[ self::PRICE_REFUSED ])) {
				continue;
			}
			$resource = BookingResources::for_data( (array) ( $cart_item['mhmrentiva_booking_data'] ?? array() ));
			if ($resource instanceof UnavailableResource) {
				continue;
			}

			$messages[ $resource->key() ] = sprintf(
				/* translators: %s: Vehicle title */
				__('The price of "%s" cannot be calculated right now. Remove it from your cart to continue, or contact us.', 'mhm-rentiva'),
				esc_html(BookingResources::name_of($resource, __('Booked service', 'mhm-rentiva')))
			);
		}

		return array_values($messages);
	}

	/**
	 * A rental still to be booked: pending, with its snapshot, not a transfer,
	 * not something an add-on sells without a vehicle, not a line for a booking
	 * that exists.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	private static function is_repriceable_rental_line(array $cart_item): bool
	{
		$booking_data = $cart_item['mhmrentiva_booking_data'] ?? null;

		return is_array($booking_data) && ! self::is_transfer_booking($booking_data) && ! BookingResources::is_named($booking_data)
			&& self::is_line_to_book($cart_item);
	}

	/**
	 * What an add-on sells without a vehicle, still to be booked: its resource
	 * prices it.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	private static function is_repriceable_named_line(array $cart_item): bool
	{
		$booking_data = $cart_item['mhmrentiva_booking_data'] ?? null;

		return is_array($booking_data) && BookingResources::is_named($booking_data) && self::is_line_to_book($cart_item);
	}

	/**
	 * A line whose booking is not made yet.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	private static function is_line_to_book(array $cart_item): bool
	{
		if (empty($cart_item['mhmrentiva_booking_pending']) || ! isset($cart_item['mhmrentiva_booking_data']) || ! is_array($cart_item['mhmrentiva_booking_data'])) {
			return false;
		}
		// A line that pays for an existing booking (RemainingCartRule's own test).
		if (RemainingCartRule::is_existing_booking_line($cart_item)) {
			return false;
		}

		$booking_data = $cart_item['mhmrentiva_booking_data'];
		// process_payment(): a snapshot of a booking that already exists.
		if (! empty($booking_data['booking_id'])) {
			return false;
		}

		// A retried order whose first attempt already booked this line.
		return 0 === self::own_booking_of_cart_line($booking_data);
	}

	/**
	 * Whether a new quote prices the line differently: its total in cents, or
	 * its payment type (a deposit no longer offered).
	 *
	 * The deposit terms alone do not move a line: a rate changed in the
	 * settings leaves the rate the customer was shown on the snapshot
	 * (RentalMoneyParityTest). When the price does move, every field comes
	 * from the one new quote, the deposit included.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 * @param array<string, mixed> $money        BookingForm::payment_fields().
	 */
	private static function rental_money_differs(array $booking_data, array $money): bool
	{
		return self::snapshot_payment_type($booking_data) !== $money['payment_type']
			|| self::cents( (float) ( $booking_data['total_price'] ?? 0 )) !== self::cents( (float) $money['total_price']);
	}

	/**
	 * A line switched to "Full" at checkout (ajax_update_payment_type()): it
	 * pays the total but keeps its deposit, so the customer can switch back.
	 * "Full" chosen on the booking form has deposit = total and no way back.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 */
	private static function full_was_chosen_over_deposit(array $booking_data): bool
	{
		$deposit = self::cents( (float) ( $booking_data['deposit_amount'] ?? 0 ));

		return 'full' === self::snapshot_payment_type($booking_data)
			&& $deposit > 0 && $deposit < self::cents( (float) ( $booking_data['total_price'] ?? 0 ));
	}

	/**
	 * A snapshot as a full payment, with no deposit left in it: deposit = total.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 * @return array<string, mixed>
	 */
	private static function as_full_payment(array $booking_data): array
	{
		$total = (float) ( $booking_data['total_price'] ?? 0 );

		$booking_data['payment_type']     = 'full';
		$booking_data['deposit_amount']   = $total;
		$booking_data['remaining_amount'] = 0;
		$booking_data['deposit_type']     = \MHMRentiva\Admin\Vehicle\Deposit\DepositCalculator::TYPE_FULL_PAYMENT;
		$booking_data['payment_display']  = __('Full Payment', 'mhm-rentiva');
		if (isset($booking_data['pay_now_price'])) {
			$booking_data['pay_now_price'] = $total;
		}

		return $booking_data;
	}

	/**
	 * The deposit fields such a line keeps beside its full charge, at the new
	 * price; none when a deposit is no longer allowed.
	 *
	 * @param array<string, mixed>|null $deposit_money line_money() for a deposit.
	 * @return array<string, mixed>
	 */
	private static function deposit_choice(?array $deposit_money): array
	{
		if (null === $deposit_money || 'deposit' !== $deposit_money['payment_type']) {
			return array();
		}

		return array_intersect_key($deposit_money, array_flip(array( 'deposit_amount', 'deposit_type', 'deposit_percentage', 'payment_display' )));
	}

	/**
	 * An amount in the store currency's minor unit, for comparing two prices.
	 */
	private static function cents(float $amount): int
	{
		return Money::toMinor($amount);
	}

	/**
	 * The order-pay page: it pays an existing order (a remaining payment, an
	 * admin payment link), never the cart. A page only: any address may carry
	 * `order-pay`, a cart checkout's too (wc-ajax, Store API).
	 */
	private static function is_order_pay_request(): bool
	{
		return function_exists('is_checkout_pay_page') && is_checkout_pay_page() && ! wp_doing_ajax() && ! wp_is_rest_endpoint();
	}

	private static function rental_repriced_notice(): string
	{
		return __('The price of your rental changed. Please check the new total.', 'mhm-rentiva');
	}

	/**
	 * Refuse a checkout once when lines were repriced since the customer was
	 * last told, each reason said once (mark_unconfirmed()), and for a rental
	 * that could not be priced in this request (every time, until a repricing
	 * can read the calendar). Clearing the mark is part of the
	 * refusal: the next checkout charges the total now shown. A line that has no price (PRICE_REFUSED)
	 * is refused every time; its mark stays until a repricing finds a price.
	 *
	 * The Store API reads its own mark only, and clears it only while an order
	 * is being placed: a cart response with an error in it does not stop the
	 * Checkout block from sending the order. Any answer to that request that
	 * brings the cart clears it (a 409 for a locked order or a changed session
	 * too), but not one that has another error before it: the block shows the
	 * first. The classic checkout reads PRICE_UNCONFIRMED_CLASSIC and clears
	 * both.
	 *
	 * @param \WP_Error $errors  The checkout's errors.
	 * @param mixed     $cart    The cart.
	 * @param bool      $classic The classic checkout asks, not the Store API.
	 * @return bool Whether a repriced line was refused.
	 */
	private static function refuse_unconfirmed_rental_price(\WP_Error $errors, $cart, bool $classic): bool
	{
		if (! $cart instanceof \WC_Cart) {
			return false;
		}

		if (isset(self::$unreadable_price_carts[ $cart ])) {
			$errors->add('mhmrentiva_price_unavailable', \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable::customer_message());
		}

		foreach (self::unpriceable_line_messages($cart) as $message) {
			$errors->add('mhmrentiva_price_not_calculated', $message);
		}

		$mark            = $classic ? self::PRICE_UNCONFIRMED_CLASSIC : self::PRICE_UNCONFIRMED;
		$told            = $classic || ( null !== self::$store_checkout && ! $errors->has_errors() );
		$deposit_changed = false;
		$price_changed   = false;
		foreach ($cart->get_cart() as $key => $cart_item) {
			if (is_array($cart_item) && ! empty($cart_item[ $mark ])) {
				if (self::UNCONFIRMED_DEPOSIT === $cart_item[ $mark ]) {
					$deposit_changed = true;
				} else {
					$price_changed = true;
				}
				if ($told) {
					unset($cart->cart_contents[ $key ][ self::PRICE_UNCONFIRMED ]);
				}
				if ($classic) {
					unset($cart->cart_contents[ $key ][ self::PRICE_UNCONFIRMED_CLASSIC ]);
				}
			}
		}
		if (! $deposit_changed && ! $price_changed) {
			return false;
		}

		if ($deposit_changed) {
			$errors->add('mhmrentiva_deposit_unavailable', self::deposit_repriced_notice());
		}
		if ($price_changed) {
			$errors->add('mhmrentiva_price_changed', self::rental_repriced_notice());
		}
		if ($told) {
			// The totals were saved to the session before the checkout validated.
			$cart->set_session();
		}

		return true;
	}

	/**
	 * Classic checkout: the order is not placed on a total the customer has
	 * not seen. A line moved to the current price
	 * (reprice_rental_lines_to_current_price()) or from its deposit to the
	 * full amount (reprice_late_deposit_lines(), transfers too) is refused
	 * once; the next submission charges the total now shown. So is one whose
	 * payment choice the cart does not carry yet (refuse_unsaved_payment_choice()).
	 *
	 * @param mixed $data   The posted checkout data.
	 * @param mixed $errors The validation errors.
	 */
	public static function refuse_repriced_rental_at_checkout($data, $errors): void
	{
		unset($data);
		if (! $errors instanceof \WP_Error || ! function_exists('WC')) {
			return;
		}

		$repriced = self::refuse_unconfirmed_rental_price($errors, \WC()->cart, true);
		$unsaved  = self::refuse_unsaved_payment_choice($errors, \WC()->cart);
		if ($repriced || $unsaved) {
			self::refresh_order_review();
		}
		if (array() !== $errors->get_error_messages('mhmrentiva_price_changed')) {
			self::drop_rental_repriced_notice();
		}
		if (array() !== $errors->get_error_messages('mhmrentiva_price_not_calculated')) {
			// Without JavaScript this request goes on to draw the checkout.
			self::$unpriceable_notice_added = true;
		}
	}

	/**
	 * Take the queued price notice back: the refusal says the same sentence,
	 * and WooCommerce prints the queued notices beside it.
	 */
	private static function drop_rental_repriced_notice(): void
	{
		$all = wc_get_notices();
		if (empty($all['notice'])) {
			return;
		}

		$all['notice'] = array_values(
			array_filter(
				$all['notice'],
				static fn($notice): bool => self::rental_repriced_notice() !== ( is_array($notice) ? ( $notice['notice'] ?? '' ) : $notice )
			)
		);
		if (array() === $all['notice']) {
			unset($all['notice']);
		}
		wc_set_notices($all);
	}

	/**
	 * The order was sent with "Deposit" or "Full" selected while the cart still
	 * charges the other one: the selector's own request
	 * (ajax_update_payment_type()) had not arrived, or was lost. The choice is
	 * applied and the order refused once, so nobody pays a total they have not
	 * seen.
	 *
	 * @param \WP_Error $errors The checkout's errors.
	 * @param mixed     $cart   The cart.
	 * @return bool Whether the checkout was refused for it.
	 */
	private static function refuse_unsaved_payment_choice(\WP_Error $errors, $cart): bool
	{
		$choice = self::posted_payment_choice();
		if ('' === $choice || ! $cart instanceof \WC_Cart) {
			return false;
		}

		$unsaved = false;
		foreach ($cart->get_cart() as $cart_item) {
			$line    = is_array($cart_item) ? self::payment_choice_of_line($cart_item) : null;
			$unsaved = $unsaved || ( null !== $line && ! $line['settled'] && $line['splits'] && $line['type'] !== $choice );
		}
		if (! $unsaved) {
			return false;
		}

		self::apply_payment_type($cart, $choice);
		$cart->calculate_totals();
		// The totals were saved to the session before the checkout validated.
		$cart->set_session();
		$errors->add('mhmrentiva_payment_choice', self::payment_mismatch_notice());

		return true;
	}

	/**
	 * The payment type a classic checkout submission carries; '' for none.
	 */
	private static function posted_payment_choice(): string
	{
		$request = self::verified_checkout_request();
		$choice  = null !== $request ? $request->text('mhmrentiva_booking_payment_type') : '';

		return in_array($choice, array( 'deposit', 'full' ), true) ? $choice : '';
	}

	private static function payment_mismatch_notice(): string
	{
		return __('The amount for this booking no longer matches its payment option. Please check your cart and place the order again.', 'mhm-rentiva');
	}

	/**
	 * Have the classic checkout reload its order review after a refusal for a
	 * new total. WooCommerce answers `refresh` from this session key, and
	 * checkout.js updates the totals only then: without it the page keeps the
	 * old total while the next submission charges the new one.
	 */
	public static function refresh_order_review(): void
	{
		if (function_exists('WC') && \WC()->session instanceof \WC_Session) {
			\WC()->session->set('refresh_totals', true);
		}
	}

	/**
	 * On an order whose unpaid bookings another took over: that order's id
	 * (replaceable_booking()).
	 */
	public const REPLACED_BY_ORDER = '_mhmrentiva_replaced_by_order';

	/**
	 * An order whose payment the customer may still be trying again.
	 */
	private const RETRIED_ORDER_STATUSES = array( 'pending', 'failed', 'checkout-draft' );

	/**
	 * How long before the remainder deadline a retried deposit is still taken,
	 * in seconds: the time a gateway may need to answer.
	 */
	private const DEPOSIT_RETRY_MARGIN = HOUR_IN_SECONDS;

	/**
	 * A deposit line whose pickup no longer leaves a day to pay a remainder
	 * collected online becomes a full payment.
	 *
	 * The line was priced as a deposit when it reached the cart; time passed
	 * before checkout. Classic and block checkout both total the cart through
	 * woocommerce_before_calculate_totals, so this is the one place a deposit
	 * line changes. The snapshot is rewritten as a full payment (deposit =
	 * total), the shape every later step already reads as "no deposit": the
	 * checkout's payment choice offers only full payment, and the booking is
	 * written as one. The line is marked, so the next checkout is refused once.
	 *
	 * Never changed: the order-pay page. A line whose booking was made with a
	 * deposit and still holds its dates follows that booking's own terms
	 * (line_booking_takes_deposit()).
	 *
	 * @param mixed $cart The cart being totalled.
	 */
	private static function reprice_late_deposit_lines($cart): void
	{
		if (! $cart instanceof \WC_Cart || self::is_order_pay_request()) {
			return;
		}

		foreach ($cart->get_cart() as $key => $cart_item) {
			if (empty($cart_item['mhmrentiva_booking_pending']) || ! isset($cart_item['mhmrentiva_booking_data']) || ! is_array($cart_item['mhmrentiva_booking_data'])) {
				continue;
			}

			$booking_data = $cart_item['mhmrentiva_booking_data'];
			if ('deposit' !== self::snapshot_payment_type($booking_data)) {
				continue;
			}

			$resource = BookingResources::for_data($booking_data);
			$total    = (float) ( $booking_data['total_price'] ?? 0 );
			$start_ts = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), (string) ( $booking_data['pickup_time'] ?? '' ));
			// Nobody answers for it: the line is refused, not repriced.
			if ($resource instanceof UnavailableResource || $total <= 0 || ! $start_ts) {
				continue;
			}
			// The booking's own terms first: the vehicle's may have changed since
			// it was made. Only a line without such a booking asks today's rule.
			if (self::line_booking_takes_deposit($cart_item, $booking_data) ?? $resource->deposit_allowed($start_ts)) {
				continue;
			}

			$cart->cart_contents[ $key ]['mhmrentiva_booking_data']  = self::as_full_payment($booking_data);
			$cart->cart_contents[ $key ]['mhmrentiva_booking_price'] = $total;

			self::mark_unconfirmed($cart, (string) $key, self::UNCONFIRMED_DEPOSIT);
		}
	}

	/**
	 * Whether the booking a cart line pays for takes its deposit: the booking
	 * the line names, or the one the first attempt of a retried order made.
	 * Null when there is no such booking.
	 *
	 * @param array<string, mixed> $cart_item    The cart line.
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 */
	private static function line_booking_takes_deposit(array $cart_item, array $booking_data): ?bool
	{
		$booking_id = (int) ( $cart_item['mhmrentiva_booking_id'] ?? $booking_data['booking_id'] ?? 0 );
		if ($booking_id <= 0) {
			$booking_id = self::own_booking_of_cart_line($booking_data);
		}

		return $booking_id > 0 ? self::booking_takes_deposit($booking_id) : null;
	}

	/**
	 * The booking whose terms a cart line's deposit follows: the one the first
	 * attempt of a retried order made, while its deposit can still be taken.
	 * 0 for a line that will be booked on the vehicle's terms of today.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 */
	public static function booking_behind_cart_line(array $booking_data): int
	{
		$booking_id = self::own_booking_of_cart_line($booking_data);

		return $booking_id > 0 && true === self::booking_takes_deposit($booking_id) ? $booking_id : 0;
	}

	/**
	 * What a booking's own terms say of its deposit, whatever the vehicle's
	 * settings say today. True while it can still be taken, false once it is
	 * too late for it (deposit_comes_too_late()), null when they say nothing:
	 * it was not made with a deposit, it let go of its dates, or its remainder
	 * is due online with no date recorded. Nor does an unpaid one that takes no
	 * vehicle: its resource says whether a deposit may be taken today.
	 */
	private static function booking_takes_deposit(int $booking_id): ?bool
	{
		if (BookingResources::is_named_booking($booking_id) && '' !== self::unpaid_status($booking_id)) {
			return null;
		}
		if ('deposit' !== get_post_meta($booking_id, '_mhmrentiva_payment_type', true) || self::booking_lost_its_dates($booking_id)) {
			return null;
		}
		if (null === \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::deadline_ts($booking_id)) {
			return \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id) ? null : true;
		}

		return ! self::deposit_comes_too_late($booking_id);
	}

	/**
	 * Whether a deposit paid now could land after the booking's own remainder
	 * date: it would be lost with the booking (RemainingSchedule).
	 */
	private static function deposit_comes_too_late(int $booking_id): bool
	{
		$deadline = \MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::deadline_ts($booking_id);

		return null !== $deadline
			&& 'deposit' === get_post_meta($booking_id, '_mhmrentiva_payment_type', true)
			&& time() + self::DEPOSIT_RETRY_MARGIN >= $deadline;
	}

	private static function deposit_repriced_notice(): string
	{
		return __('The deposit is no longer available for this pickup time, so the full amount is now due. Please check the new total and place the order again.', 'mhm-rentiva');
	}

	/**
	 * ⭐ Set universal vehicle thumbnail or placeholder
	 *
	 * @param string $thumbnail The original thumbnail HTML
	 * @param array $cart_item The cart item data
	 * @param string $cart_item_key The cart item key
	 * @return string The modified thumbnail HTML
	 */
	public static function set_universal_vehicle_thumbnail($thumbnail, $cart_item, $cart_item_key): string
	{
		// Only apply to MHM Rentiva products
		$normalized = self::get_normalized_booking_data($cart_item);
		$vehicle_id = $normalized['vehicle_id'];
		$booking_id = $normalized['booking_id'];

		// Fallback: If no vehicle_id but we have booking_id, fetch from booking meta
		if (! $vehicle_id && $booking_id) {
			$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		}

		// If this is not an MHM booking item, return unchanged
		if (! $vehicle_id && ! $booking_id && ! $normalized['booking_data']) {
			return $thumbnail;
		}

		// Priority 1: Try to fetch vehicle image directly
		if ($vehicle_id) {
			$thumbnail_id = get_post_thumbnail_id($vehicle_id);
			if ($thumbnail_id) {
				// Sized by rvs-checkout.css (`.rvs-cart-thumb`), the theme elsewhere.
				return wp_get_attachment_image($thumbnail_id, 'woocommerce_thumbnail', false, array(
					'class' => 'mhm-vehicle-thumbnail rvs-cart-thumb attachment-woocommerce_thumbnail size-woocommerce_thumbnail',
					'alt'   => esc_attr(get_the_title($vehicle_id)),
				));
			}
		}

		// Priority 2: Universal fallback with professional SVG icon
		return '<div class="mhm-vehicle-placeholder rvs-cart-thumb rvs-cart-thumb--empty">
					<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
						<path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2"/>
						<circle cx="7" cy="17" r="2"/>
						<path d="M9 17h6"/>
						<circle cx="17" cy="17" r="2"/>
					</svg>
				</div>';
	}

	/**
	 * The size part of an image's class, as wp_get_attachment_image() builds it.
	 *
	 * WooCommerce's order emails request the product image with an array size
	 * (width, height). Running esc_attr() on that array logged "Array to string
	 * conversion" on every order email and produced the class "attachment-Array".
	 *
	 * @param string|int[] $size Registered size name or [width, height].
	 */
	private static function image_size_class($size): string
	{
		if (is_array($size)) {
			return implode('x', array_map('intval', $size));
		}

		return sanitize_html_class( (string) $size);
	}

	/**
	 * ⭐ Filter product image for cart context (WooCommerce Blocks compatibility)
	 *
	 * @param string $image The product image HTML
	 * @param \WC_Product $product The product object
	 * @param string|int[] $size The image size (WooCommerce emails pass [width, height])
	 * @param array $attr Image attributes
	 * @param bool $placeholder Whether to show placeholder
	 * @return string The filtered image HTML
	 */
	public static function filter_product_image_for_cart($image, $product, $size, $attr, $placeholder)
	{
		// Only apply on cart/checkout pages
		if (! function_exists('is_cart') || ( ! is_cart() && ! is_checkout() )) {
			return $image;
		}

		// Check if this is our booking product
		if (! ( $product instanceof \WC_Product )) {
			return $image;
		}

		// Safely get SKU (using call_user_func to bypass IDE lint)
		$current_sku = '';
		if (\method_exists($product, 'get_sku')) {
			$current_sku = (string) \call_user_func([ $product, 'get_sku' ]);
		}

		if ($current_sku === self::PRODUCT_SKU) {
			// Get vehicle_id from cart session
			$cart = WC()->cart;
			if ($cart) {
				foreach ($cart->get_cart() as $cart_item) {
					if (isset($cart_item['product_id']) && $cart_item['product_id'] === $product->get_id()) {
						$normalized = self::get_normalized_booking_data($cart_item);
						$vehicle_id = $normalized['vehicle_id'];

						if (! $vehicle_id && $normalized['booking_id']) {
							$vehicle_id = (int) get_post_meta($normalized['booking_id'], '_mhmrentiva_vehicle_id', true);
						}

						if ($vehicle_id) {
							$thumbnail_id = get_post_thumbnail_id($vehicle_id);
							if ($thumbnail_id) {
								return wp_get_attachment_image($thumbnail_id, $size, false, array(
									'class' => 'mhm-vehicle-thumbnail rvs-cart-thumb attachment-' . self::image_size_class($size) . ' size-' . self::image_size_class($size),
									'alt'   => esc_attr(get_the_title($vehicle_id)),
								));
							}
						}
						break; // Found our cart item, exit loop
					}
				}
			}
		}

		return $image;
	}

	/**
	 * Replace placeholder product image with vehicle image in WooCommerce emails.
	 *
	 * @param string                $image The order item thumbnail HTML.
	 * @param \WC_Order_Item_Product $item  The order item.
	 * @return string
	 */
	public static function filter_email_order_item_thumbnail( $image, $item ): string {
		if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
			return $image;
		}

		// Get vehicle ID from booking meta stored on the order item.
		$booking_id = (int) $item->get_meta( '_mhmrentiva_booking_id' );
		$vehicle_id = 0;

		if ( $booking_id ) {
			$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		}

		// Fallback: check pending booking data.
		if ( ! $vehicle_id ) {
			$booking_data = $item->get_meta( '_mhmrentiva_booking_data' );
			if ( is_array( $booking_data ) && ! empty( $booking_data['vehicle_id'] ) ) {
				$vehicle_id = (int) $booking_data['vehicle_id'];
			}
		}

		if ( $vehicle_id ) {
			$thumbnail_id = get_post_thumbnail_id( $vehicle_id );
			if ( $thumbnail_id ) {
				return wp_get_attachment_image( $thumbnail_id, 'woocommerce_thumbnail', false, array(
					'style' => 'width: 80px; height: 80px; object-fit: cover; border-radius: 4px;',
					'alt'   => esc_attr( get_the_title( $vehicle_id ) ),
				) );
			}
		}

		return $image;
	}

	/**
	 * ⭐ Inject vehicle image for WooCommerce Cart Block (Store API)
	 *
	 * This filter modifies the image data sent to the Cart Block via Store API.
	 *
	 * WooCommerce reads each entry as an object (CartItemSchema::get_cart_images()
	 * skips any entry without `->id` and falls back to the product's own images),
	 * so the vehicle image is built in ImageAttachmentSchema::get_item_response()'s
	 * shape. A vehicle without an image leaves WooCommerce's images as they are.
	 *
	 * @param array $images The current images array
	 * @param array $cart_item The cart item data
	 * @param string $cart_item_key The cart item key
	 * @return array The modified images array
	 */
	public static function inject_vehicle_image_for_blocks($images, $cart_item, $cart_item_key): array
	{
		$normalized = self::get_normalized_booking_data($cart_item);
		$vehicle_id = $normalized['vehicle_id'];
		$booking_id = $normalized['booking_id'];

		// Fallback: If no vehicle_id but we have booking_id, fetch from booking meta
		if (! $vehicle_id && $booking_id) {
			$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		}

		// If this is not an MHM booking item, return unchanged
		if (! $vehicle_id) {
			return $images;
		}

		// Get vehicle thumbnail
		$thumbnail_id = get_post_thumbnail_id($vehicle_id);
		if (! $thumbnail_id) {
			return $images;
		}

		$full_src      = wp_get_attachment_image_src($thumbnail_id, 'full');
		$thumbnail_src = wp_get_attachment_image_src($thumbnail_id, 'woocommerce_thumbnail');
		if (! $full_src || ! $thumbnail_src) {
			return $images;
		}

		$vehicle_name = (string) get_post_field('post_title', $vehicle_id, 'raw');

		return array(
			(object) array(
				'id'               => (int) $thumbnail_id,
				'src'              => $full_src[0],
				'thumbnail'        => $thumbnail_src[0],
				'srcset'           => (string) wp_get_attachment_image_srcset($thumbnail_id, 'full'),
				'sizes'            => (string) wp_get_attachment_image_sizes($thumbnail_id, 'full'),
				'thumbnail_srcset' => (string) wp_get_attachment_image_srcset($thumbnail_id, 'woocommerce_thumbnail'),
				'thumbnail_sizes'  => (string) wp_get_attachment_image_sizes($thumbnail_id, 'woocommerce_thumbnail'),
				'name'             => $vehicle_name,
				'alt'              => $vehicle_name,
			),
		);
	}

	/**
	 * ⭐ Adjust cart item price display (show deposit but calculate tax on total)
	 */
	public static function adjust_cart_item_price_display($price, $cart_item, $cart_item_key)
	{
		// Price display is already correct (shows deposit)
		return $price;
	}

	/**
	 * ⭐ Adjust cart item subtotal display
	 */
	public static function adjust_cart_item_subtotal_display($subtotal, $cart_item, $cart_item_key)
	{
		// Subtotal display is already correct (shows deposit)
		return $subtotal;
	}

	/**
	 * A stored booking date (Y-m-d) in the site's date format, as the cart shows it.
	 */
	private static function format_booking_date(string $date): string
	{
		$timestamp = '' !== $date ? strtotime($date) : false;

		// date_i18n() returns an int for the 'U' format.
		return false !== $timestamp ? (string) date_i18n( (string) get_option('date_format'), $timestamp) : $date;
	}

	/**
	 * Rewrites the saved booking snapshot with the value the line holds in memory.
	 *
	 * WC_Data_Store_WP::add_meta() slashes a string value for add_metadata(),
	 * which unslashes every value, but passes an array as it is: each "\" in the
	 * snapshot (a signed-in customer's name or phone, an add-on title) was lost
	 * in the row. The classic checkout reloads the order before booking from it,
	 * so the booking lost them too. WC_Data::save_meta_data() fires this hook
	 * right after the insert with the in-memory value, and
	 * update_metadata_by_mid() does not unslash, so the row ends up exact while
	 * the in-memory value -- which the Store API books from -- is left alone.
	 * Slashing the value before add_meta_data() would fix the row and leave the
	 * in-memory copy double-slashed instead.
	 *
	 * add_metadata() fires the same hook first, with the lossy value; WooCommerce
	 * fires it after with the exact one, so the last write is exact.
	 *
	 * @param int|false $meta_id    The new row's id (false when the insert failed).
	 * @param int       $item_id    Order item id.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value The value as it was written.
	 */
	public static function keep_booking_snapshot_backslashes($meta_id, $item_id, $meta_key, $meta_value): void
	{
		if ( (int) $meta_id <= 0 || '_mhmrentiva_booking_data' !== $meta_key || ! is_array($meta_value)) {
			return;
		}

		// Nothing add_metadata() could have stripped: no second write.
		if (! self::holds_a_backslash($meta_value)) {
			return;
		}

		// The stub types $meta_value as string; core serializes it itself
		// ("Must be serializable if non-scalar"), and a pre-serialized string
		// would be serialized twice (phpstan.neon ignoreErrors says so too).
		update_metadata_by_mid('order_item', (int) $meta_id, $meta_value);
	}

	/**
	 * Whether a value holds a backslash anywhere. Read-only: wp_unslash() would
	 * change an object inside the value in place (map_deep()).
	 *
	 * @param mixed $value
	 */
	private static function holds_a_backslash($value): bool
	{
		if (is_string($value)) {
			return str_contains($value, '\\');
		}
		if (is_array($value)) {
			// Values only: map_deep() leaves array keys as they are.
			foreach ($value as $inner) {
				if (self::holds_a_backslash($inner)) {
					return true;
				}
			}
			return false;
		}

		// An object is rewritten as it is. That cannot bring a backslash back:
		// add_metadata()'s wp_unslash() already stripped the object in place.
		// No snapshot carries one today.
		return is_object($value);
	}

	/**
	 * Save booking ID or booking data to order item meta
	 */
	public static function add_order_item_meta($item, $cart_item_key, $values, $order)
	{
		// Handle existing booking (legacy)
		if (isset($values['mhmrentiva_booking_id'])) {
			$item->add_meta_data('_mhmrentiva_booking_id', $values['mhmrentiva_booking_id']);

			// Also link order to booking
			update_post_meta($values['mhmrentiva_booking_id'], '_mhmrentiva_wc_order_id', $order->get_id());
		}
		// ⭐ Handle pending booking (from cart data)
		elseif (isset($values['mhmrentiva_booking_data'])) {
			$item->add_meta_data('_mhmrentiva_booking_data', $values['mhmrentiva_booking_data']);
			$item->add_meta_data('_mhmrentiva_booking_pending', $values['mhmrentiva_booking_pending'] ?? true);
			$item->add_meta_data('_mhmrentiva_booking_price', $values['mhmrentiva_booking_price'] ?? 0);

			// ⭐ ADD VISIBLE META DATA for Order Details Table
			$booking_data = $values['mhmrentiva_booking_data'];

			// The minimum the cart validated, for the paid path to compare
			// against (it never refuses; a rule that rose is noted). A transfer
			// has no day rule.
			if (is_array($booking_data) && ! self::is_transfer_booking($booking_data)) {
				$span = self::rental_span($booking_data);
				if (null !== $span) {
					try {
						$min_days = \MHMRentiva\Admin\Booking\Helpers\Util::min_rental_days( (int) ( $booking_data['vehicle_id'] ?? 0 ), $span[0], $span[1], array( 'path' => 'cart' ));
						$item->add_meta_data('_mhmrentiva_rules_validated', wp_json_encode(array( 'min_days' => $min_days )));
					} catch (\Throwable $e) {
						// Nothing recorded: the paid path then compares nothing.
						self::log_rule_read_failure('Rental duration rule could not be recorded on the order line', array( 'exception' => $e->getMessage() ));
					}
				}
			}

			// 1. Vehicle Name
			if (! empty($booking_data['vehicle_id'])) {
				$item->add_meta_data(__('Vehicle', 'mhm-rentiva'), get_the_title($booking_data['vehicle_id']));
			} elseif (is_array($booking_data)) {
				$booked = BookingResources::label_of_data($booking_data);
				if ('' !== $booked) {
					$item->add_meta_data(__('Booking', 'mhm-rentiva'), $booked);
				}
			}

			// 2. Dates
			if (! empty($booking_data['pickup_date'])) {
				$pickup  = self::format_booking_date( (string) $booking_data['pickup_date']) . ' ' . ( $booking_data['pickup_time'] ?? '' );
				$dropoff = self::format_booking_date( (string) ( $booking_data['dropoff_date'] ?? '' )) . ' ' . ( $booking_data['dropoff_time'] ?? '' );

				// The cart's labels, so one row keeps one name from cart to order.
				$item->add_meta_data(PickupWords::pickup_time(PickupWords::of_data($booking_data)), trim($pickup));
				// A transfer has no return: its drop-off is the estimated arrival.
				if (! self::is_transfer_booking($booking_data)) {
					$item->add_meta_data(__('Return Date & Time', 'mhm-rentiva'), trim($dropoff));
				}
			}

			// 3. Payment Type
			$payment_type       = $booking_data['payment_type'] ?? 'full';
			$payment_type_label = $payment_type === 'deposit'
				? __('Deposit Payment', 'mhm-rentiva')
				: __('Full Payment', 'mhm-rentiva');
			if (PayAtPickup::is_request_line($values)) {
				$payment_type_label = PickupWords::method(PickupWords::of_data($booking_data));
			}
			$item->add_meta_data(__('Payment Type', 'mhm-rentiva'), $payment_type_label);

			// 4. Remaining Amount (only for deposit payments)
			if ($payment_type === 'deposit') {
				$remaining_amount = floatval($booking_data['remaining_amount'] ?? 0);
				if ($remaining_amount > 0) {
					$item->add_meta_data(__('Remaining Amount', 'mhm-rentiva'), self::order_meta_price($remaining_amount));
				}
			}

			// 5. Add-on services: one row per add-on with its price, as the cart
			// shows them. A transfer's are written by the add-on that prices them.
			foreach (self::rental_addon_lines($booking_data) as $line) {
				$item->add_meta_data($line['title'], self::order_meta_price($line['line_total']));
			}
		} else {
			// Left at warning() deliberately. This hook
			// (woocommerce_add_order_item_meta) runs for EVERY order item on
			// EVERY checkout, including ordinary non-rental WooCommerce
			// products a site may sell alongside bookings -- the "no booking
			// data" branch is the expected, frequent case for those, not a
			// failure. Promoting it would make an unrelated product
			// purchase generate an operator-visible error on every order.
			AdvancedLogger::warning('No booking data found in cart item values', array(), AdvancedLogger::CATEGORY_PAYMENT);
		}
	}

	/**
	 * Create booking from order when checkout is processed
	 * This ensures booking is only created after order is placed (not before payment)
	 */
	public static function create_booking_from_order($order_id, $data = null, $order = null)
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		// Get order object if not provided
		if (! $order) {
			$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
		}

		if (! $order) {
			AdvancedLogger::error('Could not get order object', array( 'order_id' => $order_id ), AdvancedLogger::CATEGORY_PAYMENT);
			return;
		}

		// A booking id on the order is not enough to skip it: on a retry WC_Checkout
		// resumes the order with fresh lines (remove_order_items()), and a booking
		// cancelled by a failed payment may have lost its dates to someone else.
		// Each line is linked, relinked to the order's own booking, or booked.

		// From the two order-placed hooks a refused booking stops the request, so
		// no gateway ever sees the order. The thank-you fallback runs after payment
		// and cannot stop anything: it cancels instead.
		$halt = doing_action('woocommerce_checkout_order_processed') || doing_action('woocommerce_store_api_checkout_order_processed');

		// Asked for all lines at once, before the first of them is booked.
		if ($halt) {
			RequestCheckout::guard_order($order, self::is_placing_order());
		} elseif (RequestCheckout::is_mixed_up($order)) {
			// Money may have moved: the lines are booked and linked as always,
			// and the business reads what does not fit.
			AdvancedLogger::error_linked(
				PickupWords::mixed_up(PickupWords::of_order($order), (int) $order_id),
				0,
				array( 'order_id' => (int) $order_id ),
				AdvancedLogger::CATEGORY_PAYMENT
			);
		}

		$items = $order->get_items();

		if (empty($items)) {
			// Promoted from warning() to error(). This
			// runs on order-placed for every WooCommerce checkout that
			// carries a pending booking; if it fires, create_booking_from_order()
			// returns having created nothing, and the paid order is left
			// with no linked booking at all -- silent under the default log
			// level, on money that already moved.
			AdvancedLogger::error_linked(
				sprintf(
					/* translators: %d: the WooCommerce order id with no items. */
					__( 'No items found in order #%d', 'mhm-rentiva' ),
					(int) $order_id
				),
				0,
				array( 'order_id' => $order_id ),
				AdvancedLogger::CATEGORY_PAYMENT
			);
			return;
		}

		// Announced after the loop: on a refused later line the earlier bookings
		// are taken back, and nobody may have heard of them.
		$created = array();
		// Bookings that existed before this request: they must still hold their
		// dates before the gateway runs.
		$existing = array();
		// Unpaid bookings of the order this one is placed instead of, with the
		// status each had (replaceable_booking()).
		$replaced = array();
		// What the lines already name; 0 for one that names none.
		$linked_ids = array_values(array_map(static fn($item): int => (int) $item->get_meta('_mhmrentiva_booking_id', true), $items));

		foreach ($items as $item) {
			$linked = (int) $item->get_meta('_mhmrentiva_booking_id', true);
			if ($linked > 0) {
				$existing[] = $linked;
				continue;
			}

			// Check if this is a pending booking (not yet created)
			// ⭐ WooCommerce stores meta as serialized, so we need to get it properly
			$booking_data = $item->get_meta('_mhmrentiva_booking_data', true);
			$is_pending   = $item->get_meta('_mhmrentiva_booking_pending', true);

			// If booking_data is a string (serialized), unserialize it
			if (is_string($booking_data) && ! empty($booking_data)) {
				$unserialized = maybe_unserialize($booking_data);
				if (is_array($unserialized)) {
					$booking_data = $unserialized;
				}
			}

			if ($booking_data && is_array($booking_data) && $is_pending) {
				// What an add-on sells need not name a vehicle.
				$booking_data['vehicle_id'] ??= 0;

				// A resumed order's line: its booking was made on the first attempt.
				// Never one another line has, before or after it, or just got:
				// each line that takes places takes its own.
				$taken = BookingResources::is_named($booking_data) ? array_merge($linked_ids, $existing, array_column($created, 'booking_id')) : $existing;
				$own   = self::order_booking_for( (int) $order_id, $booking_data, $taken);
				if ($own > 0) {
					$item->update_meta_data('_mhmrentiva_booking_id', $own);
					$item->update_meta_data('_mhmrentiva_booking_pending', false);
					$item->save();
					$order->update_meta_data('_mhmrentiva_booking_id', $own);
					$order->save();
					$existing[] = $own;
					continue;
				}

				// The rule the cart validated travels with the snapshot (the
				// thank-you fallback reads lines here too).
				unset($booking_data['rules_validated']);
				$rules_validated = self::rules_validated_of_line($item);
				if (null !== $rules_validated) {
					$booking_data['rules_validated'] = $rules_validated;
				}

				// Create booking from cart data
				$replaces = 0;
				$was      = '';
				$made     = 0;
				try {
					$line_price = $item->get_meta('_mhmrentiva_booking_price', true);
					$replaces   = $halt ? self::replaceable_booking($booking_data) : 0;
					$booking_id = self::create_booking_from_data($booking_data, (int) $order_id, $halt, is_numeric($line_price) ? (float) $line_price : null, $replaces, $was, $made);
					if ($halt && ! $booking_id) {
						self::halt_checkout(__('Your booking could not be created and no payment was taken. Please try again.', 'mhm-rentiva'), (int) $order_id);
					}
					if ($booking_id) {
						// Link the order's line, and the order, to the booking.
						$item->update_meta_data('_mhmrentiva_booking_id', $booking_id);
						$item->update_meta_data('_mhmrentiva_booking_pending', false);
						$item->save();

						$order->update_meta_data('_mhmrentiva_booking_id', $booking_id);
						$order->save();
					}
				} catch (\Throwable $e) {
					// Booked, and then something after the lock threw, a
					// listener of the line's save included.
					if (! $halt) {
						// The order is paid and nothing can stop it: its bookings
						// stay. The next visit books the line that has none, or
						// links the one made here (order_booking_for()).
						AdvancedLogger::error(
							'A line of a paid order was not booked, or not linked to its booking',
							array(
								'order_id'   => (int) $order_id,
								'booking_id' => $made,
								'error'      => $e->getMessage(),
							),
							AdvancedLogger::CATEGORY_BOOKING
						);
						if ($made > 0) {
							if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
								\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($booking_data['vehicle_id']);
							}
							$created[] = array(
								'booking_id' => $made,
								'data'       => $booking_data,
								'item'       => $item,
							);
						}
						continue;
					}
					if ($made > 0) {
						$created[] = array(
							'booking_id' => $made,
							'data'       => $booking_data,
							'item'       => $item,
						);
					}
					if ('' !== $was) {
						$replaced[] = array( $replaces, $was );
					}
					self::take_back_bookings($order, $created);
					self::announce_replaced(self::put_back_replaced($replaced), (int) $order_id);
					throw $e;
				}
				if ('' !== $was) {
					$replaced[] = array( $replaces, $was );
				}

				if ($booking_id) {
					// Clear availability cache
					if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
						\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($booking_data['vehicle_id']);
					}

					$created[] = array(
						'booking_id' => $booking_id,
						'data'       => $booking_data,
						'item'       => $item,
					);
				}
			}
		}

		// Only where the request can still stop: the thank-you fallback is a page
		// view and must not revive a booking the operator cancelled. After money
		// moves, handle_order_status_change() asks the same question.
		if ($halt && array() !== $existing) {
			$refusal = self::claim_order_bookings($order, $existing);
			if ('' !== $refusal) {
				self::take_back_bookings($order, $created);
				self::announce_replaced(self::put_back_replaced($replaced), (int) $order_id);
				self::halt_checkout($refusal, (int) $order_id);
			}
		}

		self::announce_replaced($replaced, (int) $order_id);

		// The prepayment notice the customer confirmed on this order, onto each
		// booking it holds (a retried order's bookings get no second row).
		foreach (array_merge(array_column($created, 'booking_id'), $existing) as $booking_id) {
			\MHMRentiva\Admin\Payment\Notice\PrepaymentNotice::copy_order_rows_to_booking( (int) $order_id, (int) $booking_id);
		}

		foreach ($created as $booking) {
			// Trigger booking created action (with booking_data for addons)
			// Note: AddonManager::save_booking_addons expects 2 parameters: booking_id and booking_data
			do_action('mhmrentiva_booking_created', $booking['booking_id'], $booking['data']);
		}

		// The agreement the customer accepted, sealed on each new booking once
		// its add-on lines are stored (the hook above writes them). Never
		// stops the checkout: a seal that fails is marked on the booking for
		// staff to redo.
		foreach ($created as $booking) {
			\MHMRentiva\Admin\Booking\Legal\AgreementSeal::seal_online( (int) $booking['booking_id']);
		}
	}

	/**
	 * The unpaid booking a new order's line takes the place of; 0 when none.
	 *
	 * WooCommerce resumes an order only while the cart is the same. When a
	 * payment failed and the customer then changed the cart (the full amount
	 * instead of the deposit, one more product), it makes a new order, and the
	 * first attempt's booking still holds the dates. The line gets a booking
	 * of its own, at its own terms, and the first one is cancelled in the same
	 * transaction (create_booking_from_data()), its order with it: each order
	 * keeps the one booking it was made for, and only the new one can be paid.
	 *
	 * @param array<string, mixed> $booking_data The line's snapshot.
	 */
	private static function replaceable_booking(array $booking_data): int
	{
		$booking_id = self::own_booking_of_cart_line($booking_data);

		return $booking_id > 0 && '' !== self::unpaid_status($booking_id) ? $booking_id : 0;
	}

	/**
	 * The status of a booking still waiting for its first payment; '' for any
	 * other booking.
	 *
	 * @param bool $from_database Inside the vehicle's lock: past the cache, a locking read.
	 */
	private static function unpaid_status(int $booking_id, bool $from_database = false): string
	{
		$read   = static function (string $key) use ($booking_id, $from_database): string {
			return $from_database ? self::read_booking_meta($booking_id, $key, true) : (string) get_post_meta($booking_id, $key, true);
		};
		$status = $read('_mhmrentiva_status');

		return in_array($status, array( Status::PENDING, Status::PENDING_PAYMENT ), true) && 'pending' === $read('_mhmrentiva_payment_status') ? $status : '';
	}

	/**
	 * A later line stopped the checkout and the new bookings were taken back:
	 * give the replaced ones back what they had, so that the customer still
	 * holds the dates they held before. Silent -- nobody was told. Under the
	 * vehicle's lock, only while the booking is still the cancelled one this
	 * attempt left, its order still waits for payment (it was not paid or
	 * cancelled meanwhile), and the dates are free.
	 *
	 * @param list<array{0: int, 1: string}> $replaced Booking, the status it had.
	 * @return list<array{0: int, 1: string}> Those that stay cancelled.
	 */
	private static function put_back_replaced(array $replaced): array
	{
		$gone = array();
		foreach ($replaced as list($booking_id, $was)) {
			list($vehicle_id, $start_ts, $end_ts) = self::booking_window($booking_id);
			$order_id                             = (int) get_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', true);
			$put_back                             = static function (BookingResource $resource) use ($booking_id, $order_id, $was, $start_ts, $end_ts): array {
				if (Status::CANCELLED !== self::read_booking_meta($booking_id, '_mhmrentiva_status')) {
					return array( 'kept' );
				}
				PaymentState::forgetLoadedOrders(array( $order_id ));
				$order = wc_get_order($order_id);
				if (! $order instanceof \WC_Order || ! $order->has_status(self::RETRIED_ORDER_STATUSES)) {
					return array( 'settled' );
				}
				// No window: nothing to count over, so nothing says the dates are free.
				$room = BookingResources::room_for($resource, $booking_id, array( $start_ts, $end_ts ));
				if (BookingResources::FREE !== $room) {
					return array( $room );
				}
				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_status', $was, Status::CANCELLED);

				return array( 'back' );
			};
			try {
				$outcome = self::decide_under_lock($booking_id, $put_back);
			} catch (\Throwable $e) {
				// The others still get theirs back; this one is announced.
				$outcome = array( 'unknown' );
				AdvancedLogger::error_linked($e->getMessage(), $booking_id, array( 'reason' => 'replaced_not_put_back' ), AdvancedLogger::CATEGORY_BOOKING);
			}
			if ('back' !== $outcome[0] && 'kept' !== $outcome[0]) {
				$gone[] = array( $booking_id, $was );
			}
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
			}
		}

		return $gone;
	}

	/**
	 * Tell everyone but the customer of the bookings this order replaced. The
	 * customer is at the checkout for the same rental: a cancellation e-mail
	 * would be about the booking they are paying for. The status hook cancels
	 * the replaced booking's order (sync_completed_to_wc()), or takes the line
	 * off it when another booking still needs it. Then the old order must not
	 * read as replaced: the next attempt would look for that other booking on
	 * the new order.
	 *
	 * @param list<array{0: int, 1: string}> $replaced Booking, the status it had.
	 * @param int                            $order_id The order placed instead.
	 */
	private static function announce_replaced(array $replaced, int $order_id): void
	{
		foreach ($replaced as list($booking_id, $was)) {
			$old_order = wc_get_order( (int) get_post_meta($booking_id, '_mhmrentiva_woocommerce_order_id', true));
			if ($old_order instanceof \WC_Order) {
				if (self::another_booking_stays($old_order, $booking_id)) {
					$old_order->add_meta_data(SharedUnpaidOrder::LINES_REPLACED_BY, (string) $order_id);
				} else {
					$old_order->update_meta_data(self::REPLACED_BY_ORDER, (string) $order_id);
				}
				$old_order->save();
			}
			\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
				$booking_id,
				sprintf(
					/* translators: %d: the WooCommerce order number. */
					__('Replaced by order #%d: the customer changed the cart after a failed payment and placed the order again.', 'mhm-rentiva'),
					$order_id
				),
				'system'
			);
			\MHMRentiva\Admin\Emails\Notifications\BookingNotifications::with_customer_cancel_notice_owned(
				$booking_id,
				static function () use ($booking_id, $was): void {
					do_action('mhmrentiva_booking_status_changed', $booking_id, $was, Status::CANCELLED);
				}
			);
		}
	}

	/** Unknown counts as yes: a live booking is not cancelled for a failed read. */
	private static function another_booking_stays(\WC_Order $order, int $booking_id): bool
	{
		try {
			return SharedUnpaidOrder::holds_another_booking($order, $booking_id);
		} catch (\RuntimeException $e) {
			return true;
		}
	}

	/**
	 * Undo the bookings an order made before a later line was refused, so that a
	 * retry of the same order -- which skips an order carrying a booking id --
	 * books every line again. A line that cannot be saved does not keep its
	 * booking, nor the next ones'.
	 *
	 * @param \WC_Order                                                                 $order
	 * @param array<int, array{booking_id: int, data: array<string, mixed>, item: mixed}> $created
	 */
	private static function take_back_bookings($order, array $created): void
	{
		foreach ($created as $booking) {
			$booking['item']->delete_meta_data('_mhmrentiva_booking_id');
			$booking['item']->update_meta_data('_mhmrentiva_booking_pending', true);
			try {
				$booking['item']->save();
			} catch (\Throwable $e) {
				// The row itself, past the listener that threw: a line still
				// naming the deleted booking would never be booked again.
				wc_delete_order_item_meta($booking['item']->get_id(), '_mhmrentiva_booking_id');
				wc_update_order_item_meta($booking['item']->get_id(), '_mhmrentiva_booking_pending', true);
				AdvancedLogger::error(
					'An order line could not be saved while its booking was taken back',
					array(
						'order_id'   => (int) $order->get_id(),
						'booking_id' => $booking['booking_id'],
						'error'      => $e->getMessage(),
					),
					AdvancedLogger::CATEGORY_BOOKING
				);
			}

			wp_delete_post($booking['booking_id'], true);
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($booking['data']['vehicle_id']);
			}
		}

		if (array() !== $created) {
			$order->delete_meta_data('_mhmrentiva_booking_id');
			try {
				$order->save();
			} catch (\Throwable $e) {
				// The caller still has the replaced bookings to put back.
				AdvancedLogger::error(
					'An order could not be saved after its bookings were taken back',
					array(
						'order_id' => (int) $order->get_id(),
						'error'    => $e->getMessage(),
					),
					AdvancedLogger::CATEGORY_BOOKING
				);
			}
		}
	}

	/**
	 * Stop an order-placed request: the Store API answers 400 with this message,
	 * WC_Checkout::process_checkout() catches it and shows it as a notice. Either
	 * way the gateway is never called. The order stays `pending`, so it says
	 * why on the order screen.
	 *
	 * @param string $note The order note when the reason is not the booking
	 *                     (the payment method, for one); '' for the booking refusal note.
	 * @internal Also called by RequestCheckout::guard_order().
	 * @throws \Exception Always.
	 */
	public static function halt_checkout(string $message, int $order_id = 0, string $note = ''): void
	{
		// Plain text, not HTML: JSON on the Store API, and wc_add_notice() runs
		// wp_kses_post() when it prints on the classic checkout. get_the_title()
		// and esc_html() would leave entities the customer reads literally.
		$plain = self::plain_text($message);

		$order = $order_id > 0 && function_exists('wc_get_order') ? wc_get_order($order_id) : false;
		if ($order instanceof \WC_Order) {
			/* translators: %s: why the booking was refused, as the customer read it. */
			$order->add_order_note('' !== $note ? $note : sprintf(__('Booking refused, no payment taken: %s', 'mhm-rentiva'), $plain));
		}

		$route_exception = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		$exception       = class_exists($route_exception)
			? new $route_exception('mhmrentiva_booking_refused', $plain, 400)
			: new \Exception($plain);

		throw $exception;
	}

	private static function plain_text(string $message): string
	{
		return wp_strip_all_tags(html_entity_decode($message, ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * A halted checkout leaves its order `pending` with no booking, and
	 * WC_Order::needs_payment() would offer it for payment: the Pay action in My
	 * Account, the order-pay form and WC_Form_Handler::pay_action() all ask it.
	 * Money there would have no booking, so such an order is not payable.
	 *
	 * The Store API stays open: DraftOrderTrait::is_valid_draft_order() asks the
	 * same question to reuse the order on a retry, and both its routes
	 * (Checkout, CheckoutOrder) fire the order-processed hook before payment, so
	 * store_api_order_processed() books or halts first.
	 *
	 * So does the classic checkout, from its first action on: it books or halts
	 * on woocommerce_checkout_order_processed, before it asks needs_payment().
	 * WooCommerce 11.4 asks this list earlier, whether the order of a repeated
	 * submit is already past payment (PaymentRecovery::order_moved_past_payment());
	 * with nothing payable, an unpaid `pending` order would count as placed and
	 * the customer would land on "order received" without a booking.
	 * classic_checkout_is_running() says when that opening ends.
	 *
	 * An order with a booking stays payable here: whether that booking still
	 * holds its dates is asked where the payment starts (claim_before_pay(),
	 * create_booking_from_order() on the Store API) and where it lands
	 * (handle_order_status_change()), under the vehicle's lock. One that is paid
	 * at pickup is not paid online at all; the two exceptions stand for it too,
	 * since a request that broke off is sent again through them.
	 *
	 * WC_Order::status_transition() applies the same filter to ask "was this
	 * a payment?" once the order already sits in a paid status (an operator
	 * moving a halted order to processing). Such an order is not payable
	 * either way, so it is left alone: the transition keeps its payment hook.
	 *
	 * @param mixed $statuses The statuses an order may be paid in.
	 * @param mixed $order    The order asking.
	 * @return mixed
	 */
	public static function refuse_payment_without_booking($statuses, $order)
	{
		if (! $order instanceof \WC_Order || ! is_array($statuses) || $order->has_status(wc_get_is_paid_statuses())) {
			return $statuses;
		}
		$refused = RequestOrder::names_a_request($order)
			|| ( ! $order->get_meta('_mhmrentiva_booking_id', true) && array() !== self::pending_booking_snapshots($order) );
		if (! $refused || \WC()->is_store_api_request() || self::classic_checkout_is_running()) {
			return $statuses;
		}

		return array();
	}

	/**
	 * Whether the request is still inside the classic checkout.
	 *
	 * WC_Form_Handler::checkout_action() runs on wp_loaded, on any URL that posts
	 * the checkout button, and the page renders after a refusal: from `wp` on,
	 * that request may show the order-pay form or a gateway's receipt page. The
	 * AJAX checkout runs on template_redirect, after `wp`, and ends there. Inside
	 * `wp` neither runs, only WC_Form_Handler::pay_action(), and anyone can add
	 * `wc-ajax` to its URL.
	 */
	private static function classic_checkout_is_running(): bool
	{
		return did_action('woocommerce_checkout_process') > 0
			&& ! doing_action('wp')
			&& ( ! did_action('wp') || wp_doing_ajax() );
	}

	/**
	 * The snapshots of the order's lines still waiting for a booking, by item.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function pending_booking_snapshots(\WC_Order $order): array
	{
		$snapshots = array();
		foreach ($order->get_items() as $item_id => $item) {
			$snapshot = $item->get_meta('_mhmrentiva_booking_data', true);
			if (is_array($snapshot) && $item->get_meta('_mhmrentiva_booking_pending', true)) {
				$snapshots[ (int) $item_id ] = $snapshot;
			}
		}

		return $snapshots;
	}

	/**
	 * The snapshot's payment type; without one, what its amounts charge: a
	 * deposit leaves something to pay, a full payment does not.
	 *
	 * @internal Read by RequestCheckout.
	 *
	 * @param array<string, mixed> $snapshot
	 */
	public static function snapshot_payment_type(array $snapshot): string
	{
		$type = (string) ( $snapshot['payment_type'] ?? '' );
		if ('' !== $type) {
			return $type;
		}

		return (float) ( $snapshot['deposit_amount'] ?? 0 ) > 0 && (float) ( $snapshot['remaining_amount'] ?? 0 ) > 0 ? 'deposit' : 'full';
	}

	/**
	 * A guest's snapshot has no contact: the booking form asks nothing, checkout
	 * does. Each empty field comes from the order's billing details; what the
	 * snapshot holds stands. The name is one answer: unless the snapshot has
	 * both halves, it is the order's. Only when nobody gave a name does the
	 * member's display name stand in.
	 *
	 * @param array<string, mixed> $booking_data
	 * @return array<string, mixed>
	 */
	private static function with_order_contact(array $booking_data, int $order_id): array
	{
		$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;

		$billing = $order instanceof \WC_Order
			? array(
				'customer_first_name' => $order->get_billing_first_name(),
				'customer_last_name'  => $order->get_billing_last_name(),
				'customer_name'       => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
				'customer_email'      => $order->get_billing_email(),
				'customer_phone'      => $order->get_billing_phone(),
			)
			: array_fill_keys(array( 'customer_first_name', 'customer_last_name', 'customer_name', 'customer_email', 'customer_phone' ), '');

		if ('' !== $billing['customer_name'] && ( empty($booking_data['customer_first_name']) || empty($booking_data['customer_last_name']) )) {
			unset($booking_data['customer_first_name'], $booking_data['customer_last_name'], $booking_data['customer_name']);
		}
		foreach ($billing as $key => $value) {
			if (empty($booking_data[ $key ])) {
				$booking_data[ $key ] = $value;
			}
		}

		// A guest who creates an account at checkout: WC_Checkout::process_customer()
		// makes the user and puts it on the order before the order-placed hook.
		// My Account finds a booking by this id only.
		if (empty($booking_data['customer_user_id']) && $order instanceof \WC_Order && $order->get_customer_id() > 0) {
			$booking_data['customer_user_id'] = $order->get_customer_id();
		}
		$member = empty($booking_data['customer_name']) ? get_userdata( (int) ( $booking_data['customer_user_id'] ?? 0 )) : false;
		if ($member instanceof \WP_User) {
			$booking_data['customer_name'] = (string) $member->display_name;
		}

		return $booking_data;
	}

	/**
	 * The bookings an order pays for: its lines' ids, else the order's own.
	 *
	 * @return list<int>
	 */
	private static function linked_booking_ids(\WC_Order $order): array
	{
		$ids = array();
		foreach ($order->get_items() as $item) {
			$id = (int) $item->get_meta('_mhmrentiva_booking_id', true);
			if ($id > 0) {
				$ids[] = $id;
			}
		}
		if (array() === $ids) {
			$id = (int) $order->get_meta('_mhmrentiva_booking_id', true);
			if ($id > 0) {
				$ids[] = $id;
			}
		}

		return array_values(array_unique($ids));
	}

	/**
	 * Which booking each rental line of an order belongs to, before anything is
	 * written: the one the line names, or -- on a resumed order, whose lines are
	 * new -- the one this order made for it on an earlier attempt. 0 when the
	 * line has no booking yet. A line that is no rental is left out. An order
	 * without rental lines that pays for a booking (a remaining payment) names
	 * it under key 0.
	 *
	 * @internal
	 * @return array<int, int> Order item id => booking id.
	 */
	public static function bookings_of_order(\WC_Order $order): array
	{
		$snapshots = self::pending_booking_snapshots($order);
		$bookings  = array();
		foreach ($order->get_items() as $item_id => $item) {
			$linked = (int) $item->get_meta('_mhmrentiva_booking_id', true);
			if ($linked > 0 || isset($snapshots[ (int) $item_id ])) {
				$bookings[ (int) $item_id ] = $linked;
			}
		}
		foreach ($bookings as $item_id => $booking_id) {
			if (0 === $booking_id) {
				$bookings[ $item_id ] = self::order_booking_for($order->get_id(), $snapshots[ $item_id ], array_values(array_filter($bookings)));
			}
		}
		if (array() === $bookings) {
			$own = (int) $order->get_meta('_mhmrentiva_booking_id', true);

			return $own > 0 ? array( $own ) : array();
		}

		return $bookings;
	}

	private static function is_remaining_order(\WC_Order $order): bool
	{
		return '1' === (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true);
	}

	/**
	 * Is this remaining-payment order still for what the booking owes? '' when
	 * it is; otherwise the customer-facing reason, and no payment is taken.
	 *
	 * The booking's remaining amount moves when an admin re-prices it (the
	 * difference becomes owed) -- and an order built before that, or
	 * between the admin's check and the write, still asks for the old amount.
	 * Checked here, before the gateway, on both the order-pay form and the
	 * Store API path, so a stale order can never take money, whenever it was
	 * built. The order carries the gross amount it was built for
	 * (`_mhmrentiva_remaining_due_minor`, RemainingPaymentHandler): its own total
	 * can differ through tax for the billing address. An order built before the
	 * stamp existed is compared by its total.
	 *
	 * The booking's amount is read from the database, not the object cache. It
	 * is not read under a row lock. Such a lock would only wait out a single
	 * meta UPDATE still in flight; released after this check, it could not stop
	 * an admin save landing between the check and the charge. Closing that
	 * window takes the admin save and the payment holding the same lock, which
	 * is a separate, later change.
	 *
	 * @param array<int, int|string> $booking_ids
	 */
	private static function stale_remaining_order_notice(\WC_Order $order, array $booking_ids): string
	{
		$stale = __('The amount on this payment link is no longer current. Please ask us for a new payment link.', 'mhm-rentiva');

		// A cancelled order takes no money. WooCommerce's own pay form
		// refuses it as well, but its needs_payment() set is filterable, and the
		// claim must not depend on that.
		if ($order->has_status('cancelled')) {
			return $stale;
		}

		foreach ($booking_ids as $booking_id) {
			$booking_id = (int) $booking_id;
			if ($booking_id <= 0) {
				continue;
			}
			// From the database, not the object cache another request may have
			// refilled: an admin may have re-priced it, or sent a new link, a
			// moment ago.
			try {
				// A cancelled booking takes no payment, and a new link would
				// not help: say that, not that the amount moved.
				if (Status::CANCELLED === self::read_booking_meta($booking_id, '_mhmrentiva_status')) {
					return self::booking_gone_notice();
				}
				$owed = RemainingPaymentHandler::owed_minor($booking_id, self::read_booking_meta($booking_id, '_mhmrentiva_remaining_amount'));
				$link = (int) self::read_booking_meta($booking_id, '_mhmrentiva_remaining_order_id');
			} catch (\RuntimeException $e) {
				return $stale;
			}
			// Only the link the business sent last can take money. An
			// order that is no longer it -- a new link was sent, or a cancelled
			// one cleared it -- could otherwise be paid from an old e-mail and
			// collect the balance twice. An order whose pointer was never
			// written is refused the same way; sending a new link is the safe
			// recovery, and accepting a missing pointer would let every
			// superseded order through. A superseded order that took money
			// before this check could stop it -- a payment already started --
			// is still the booking's money: PaymentState counts it.
			if ($link !== (int) $order->get_id()) {
				return $stale;
			}
			if (RemainingPaymentHandler::VERDICT_MATCH !== RemainingPaymentHandler::amount_verdict($order, $owed)) {
				return $stale;
			}
		}

		return '';
	}

	/**
	 * The booking this order made for a line on an earlier attempt: the one that
	 * carries the line's key, whatever was changed on it since. Else, for a
	 * vehicle, the one of the same vehicle and instants, which only one line can
	 * have: an order from before the key, or the same rental chosen once more.
	 * 0 when none, or when it is already another line's.
	 *
	 * @param array<string, mixed> $snapshot The line's booking data.
	 * @param list<int>            $taken    Bookings other lines already have.
	 */
	private static function order_booking_for(int $order_id, array $snapshot, array $taken = array()): int
	{
		$line_key = self::line_key($snapshot);
		if ($order_id > 0 && '' !== $line_key) {
			foreach (self::order_bookings_with($order_id, BookingResources::LINE_META, $line_key) as $id) {
				if (! in_array($id, $taken, true)) {
					return $id;
				}
			}
		}

		$vehicle_id = (int) ( $snapshot['vehicle_id'] ?? 0 );
		$start_ts   = self::parse_datetime_to_timestamp( (string) ( $snapshot['pickup_date'] ?? '' ), (string) ( $snapshot['pickup_time'] ?? '' ));
		$end_ts     = self::parse_datetime_to_timestamp( (string) ( $snapshot['dropoff_date'] ?? '' ), (string) ( $snapshot['dropoff_time'] ?? '' ));
		if ($order_id <= 0 || $vehicle_id <= 0 || ! $start_ts || ! $end_ts) {
			return 0;
		}

		foreach (self::order_bookings_with($order_id, '_mhmrentiva_vehicle_id', $vehicle_id) as $id) {
			if (in_array($id, $taken, true)) {
				continue;
			}
			if ( (int) get_post_meta($id, '_mhmrentiva_start_ts', true) === $start_ts && (int) get_post_meta($id, '_mhmrentiva_end_ts', true) === $end_ts) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * An order's bookings with this value in this meta.
	 *
	 * @param int|string $value
	 * @return list<int>
	 */
	private static function order_bookings_with(int $order_id, string $meta_key, $value): array
	{
		$ids = get_posts(
			array(
				'post_type'     => 'mhmrentiva_booking',
				'post_status'   => 'any',
				'fields'        => 'ids',
				'numberposts'   => 20,
				'no_found_rows' => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Two exact keys, one order's bookings: a handful of rows, only on a checkout retry.
				'meta_query'    => array(
					array(
						'key'   => '_mhmrentiva_woocommerce_order_id',
						'value' => $order_id,
					),
					array(
						'key'   => $meta_key,
						'value' => $value,
					),
				),
			)
		);

		return array_map('intval', $ids);
	}

	/**
	 * The customer's own booking for a cart line, when the checkout is a retry of
	 * an order whose first attempt already booked it (the gateway failed and
	 * left the order pending or failed). The cart checks leave out exactly this
	 * booking; every other booking still refuses the dates.
	 *
	 * @param array<string, mixed> $booking_data The cart line's booking data.
	 */
	public static function own_booking_of_cart_line(array $booking_data): int
	{
		if (! function_exists('WC') || null === \WC()->session || ! function_exists('wc_get_order')) {
			return 0;
		}

		// WC_Checkout::create_order() resumes order_awaiting_payment; the Store
		// API reuses store_api_draft_order (DraftOrderTrait).
		$order_ids = array_unique(
			array_filter(
				array(
					(int) \WC()->session->get('order_awaiting_payment', 0),
					(int) \WC()->session->get('store_api_draft_order', 0),
				)
			)
		);

		foreach (self::attempts($order_ids) as $order) {
			if (! $order->has_status(self::RETRIED_ORDER_STATUSES)) {
				continue;
			}
			$booking_id = self::order_booking_for($order->get_id(), $booking_data);
			if ($booking_id > 0) {
				return $booking_id;
			}
		}

		return 0;
	}

	/**
	 * The bookings an earlier attempt of this same checkout made for the lines
	 * in the cart. A customer sending the same request again is not told to
	 * wait for its own first attempt.
	 *
	 * @internal Read by RequestCheckout.
	 * @return list<int>
	 */
	public static function bookings_of_this_checkout(): array
	{
		$cart = function_exists('WC') && WC()->cart instanceof \WC_Cart ? WC()->cart : null;
		$own  = array();
		foreach (null !== $cart ? $cart->get_cart() : array() as $line) {
			if (is_array($line['mhmrentiva_booking_data'] ?? null)) {
				$own[] = self::own_booking_of_cart_line($line['mhmrentiva_booking_data']);
			}
		}

		return array_values(array_filter($own));
	}

	/**
	 * The orders of this checkout, the last one placed first, starting from
	 * those the session names.
	 *
	 * WooCommerce saves the whole session at the end of each request: a cart
	 * refresh still running while the next order is placed writes the previous
	 * order back into it. Each replaced order names the one placed instead; one
	 * replaced in part names each order that took a line of it.
	 *
	 * @param array<int, int> $order_ids
	 * @return list<\WC_Order>
	 */
	private static function attempts(array $order_ids): array
	{
		$orders = array();
		$seen   = array();
		while (array() !== $order_ids) {
			$order_id = (int) array_shift($order_ids);
			if ($order_id <= 0 || isset($seen[ $order_id ])) {
				continue;
			}
			$seen[ $order_id ] = true;
			$order             = wc_get_order($order_id);
			if (! $order instanceof \WC_Order) {
				continue;
			}
			$orders[ $order_id ] = $order;
			$order_ids[]         = (int) $order->get_meta(self::REPLACED_BY_ORDER, true);
			foreach ( (array) $order->get_meta(SharedUnpaidOrder::LINES_REPLACED_BY, false) as $row) {
				$order_ids[] = $row instanceof \WC_Meta_Data ? (int) $row->get_data()['value'] : 0;
			}
		}
		krsort($orders);

		return array_values($orders);
	}

	/**
	 * '' when every booking the order pays for holds its dates, or holds them
	 * again; else what to tell the customer. Asked before money is taken.
	 *
	 * All or nothing: when a later booking is refused -- or the check throws --
	 * the earlier ones this call revived are put back (undo_revivals(), which
	 * keeps whatever happened to them meanwhile), and nobody hears of a revival
	 * that did not stand: the hooks run only once every booking holds.
	 *
	 * @param list<int>|null $booking_ids The bookings to ask about; null for the order's.
	 */
	private static function claim_order_bookings(\WC_Order $order, ?array $booking_ids = null): string
	{
		$remaining = self::is_remaining_order($order);
		if ($remaining) {
			$stale = self::stale_remaining_order_notice($order, $booking_ids ?? self::linked_booking_ids($order));
			if ('' !== $stale) {
				return $stale;
			}
		}
		$revived = array();
		try {
			foreach ($booking_ids ?? self::linked_booking_ids($order) as $booking_id) {
				if (! $remaining) {
					wp_cache_delete( (int) $booking_id, 'post_meta');
					if (self::deposit_comes_too_late( (int) $booking_id)) {
						self::undo_revivals($revived);
						return __('The deposit for this booking can no longer be paid: there is not enough time left to pay the rest. Please make a new booking or contact us.', 'mhm-rentiva');
					}
				}
				$refusal = self::claim_booking( (int) $booking_id, $remaining, $revived, $order);
				if ('' !== $refusal) {
					self::undo_revivals($revived);
					return $refusal;
				}
			}
		} catch (\Throwable $e) {
			self::undo_revivals($revived);
			throw $e;
		}
		self::announce_revivals($revived);

		return '';
	}

	/**
	 * The statuses a payment may bring back to life: a booking that was never
	 * paid (pending), or that a failed payment cancelled. Refunded and no-show
	 * are closed for good, and a payment does not reopen them.
	 *
	 * @var list<string>
	 */
	private const REVIVABLE = array( Status::CANCELLED, Status::PENDING, Status::PENDING_PAYMENT );

	/**
	 * Has the booking let go of its dates? Cancelled, refunded or no-show: it
	 * holds nothing. Pending past its payment deadline: BookingConflicts no
	 * longer counts it (PAYMENT_SQL), so someone else may have booked over it.
	 *
	 * @internal Public for BookingResource::state().
	 *
	 * @param bool $lock With $from_database: a locking read, inside a transaction.
	 */
	public static function booking_lost_its_dates(int $booking_id, bool $from_database = false, bool $lock = false): bool
	{
		$read   = static function (string $key) use ($booking_id, $from_database, $lock): string {
			return $from_database ? self::read_booking_meta($booking_id, $key, $lock) : (string) get_post_meta($booking_id, $key, true);
		};
		$status = $read('_mhmrentiva_status');
		if (in_array($status, array( Status::CANCELLED, Status::REFUNDED, Status::NO_SHOW ), true)) {
			return true;
		}
		if (! in_array($status, array( Status::PENDING, Status::PENDING_PAYMENT ), true)) {
			return false;
		}
		$deadline = $read('_mhmrentiva_payment_deadline');

		return '' !== $deadline && $deadline <= current_time('mysql', true);
	}

	/**
	 * The booking's vehicle and instants; zeros when it has none. One that
	 * takes something else than a vehicle has its instants and no vehicle.
	 *
	 * @return array{0: int, 1: int, 2: int}
	 */
	public static function booking_window(int $booking_id): array
	{
		$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);
		$start_ts   = (int) get_post_meta($booking_id, '_mhmrentiva_start_ts', true);
		$end_ts     = (int) get_post_meta($booking_id, '_mhmrentiva_end_ts', true);
		if ($start_ts <= 0 || $end_ts <= 0) {
			$start_ts = (int) self::parse_datetime_to_timestamp( (string) get_post_meta($booking_id, '_mhmrentiva_pickup_date', true), (string) get_post_meta($booking_id, '_mhmrentiva_pickup_time', true));
			$end_ts   = (int) self::parse_datetime_to_timestamp( (string) get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true), (string) get_post_meta($booking_id, '_mhmrentiva_dropoff_time', true));
		}

		$takes = $vehicle_id > 0 || BookingResources::is_named_booking($booking_id);

		return $takes && $start_ts > 0 && $end_ts > $start_ts ? array( max(0, $vehicle_id), $start_ts, $end_ts ) : array( 0, 0, 0 );
	}

	private static function booking_gone_notice(): string
	{
		return __('This booking was cancelled and can no longer be paid. Please make a new booking.', 'mhm-rentiva');
	}

	/**
	 * A count, a lock or a transaction that could not be read decides nothing:
	 * the booking is refused, never taken as free.
	 */
	private static function availability_unknown_notice(): string
	{
		return __('The availability of this booking could not be checked, so no payment was taken. Please try again in a moment.', 'mhm-rentiva');
	}

	/**
	 * A booking write that did not hold: nothing was changed.
	 */
	private static function write_failed_notice(): string
	{
		return __('The booking could not be updated, so nothing was changed. Please try again in a moment.', 'mhm-rentiva');
	}

	/**
	 * One booking meta straight from the database, past the object cache. A
	 * deleted cache entry does not make the next get_post_meta() read the
	 * database: on a shared object cache (Redis) another request can put a
	 * value it read before a payment committed back in between, and a decision
	 * taken on it overwrites that payment. Inside a
	 * Locker transaction this is the locked connection, so it sees the
	 * transaction's own writes.
	 *
	 * Every row of the key is read: rows that disagree (a duplicate key with
	 * two values) are not a value, and a decision on the first of them would
	 * leave the other for BookingConflicts' JOIN to see.
	 * They read as a failure, so the caller refuses. No row reads as ''.
	 *
	 * The reader itself is shared (BookingMetaReader).
	 *
	 * @param bool $lock A locking read; see read_booking_meta_rows().
	 * @throws \RuntimeException When the read failed or the rows disagree ('mhmrentiva_booking_read_failed').
	 */
	private static function read_booking_meta(int $booking_id, string $key, bool $lock = false): string
	{
		return \MHMRentiva\Admin\Booking\Helpers\BookingMetaReader::one($booking_id, $key, $lock);
	}

	/** A write_booking_meta() answer: the value was written and every row holds it. */
	private const META_WRITTEN = 'written';

	/** A write_booking_meta() answer: every row already held the value; nothing was written. */
	private const META_ALREADY = 'already';

	/** A write_booking_meta() answer: not written -- the expected value was no longer there; nothing was changed by this write. */
	private const META_NOT_WRITTEN = 'not_written';

	/** A write_booking_meta() answer: a value other than the one asked for is there now (a sanitize filter, another writer). */
	private const META_OTHER_VALUE = 'other_value';

	/** A write_booking_meta() answer: the write failed in the database, or the value could not be read back; the final state is unknown. */
	private const META_UNREADABLE = 'unreadable';

	/**
	 * Does a write_booking_meta() answer mean the value holds?
	 */
	private static function meta_holds(string $result): bool
	{
		return self::META_WRITTEN === $result || self::META_ALREADY === $result;
	}

	/**
	 * Every row of one booking meta key, oldest first, from the database.
	 *
	 * @param bool $lock A locking read (`FOR UPDATE`): the latest committed rows
	 *                   (and this transaction's own writes), not the
	 *                   transaction's snapshot, and the rows stay locked until
	 *                   the transaction ends.
	 * @return list<string>
	 * @throws \RuntimeException When the read failed ('mhmrentiva_booking_read_failed').
	 */
	private static function read_booking_meta_rows(int $booking_id, string $key, bool $lock = false): array
	{
		return \MHMRentiva\Admin\Booking\Helpers\BookingMetaReader::rows($booking_id, $key, $lock);
	}

	/**
	 * Write one booking meta, only over the value it is expected to replace,
	 * with the key's rows locked from the check to the write.
	 *
	 * `SELECT … FOR UPDATE` reads the latest committed rows and locks them.
	 * Inside a transaction -- Locker::withLock()'s, or a caller's own -- they
	 * stay locked until it ends, so no other writer can change an existing
	 * row between the check and the write; that makes the write conditional
	 * for every expected value, '' and '0' included.
	 * Outside a transaction (autocommit) the lock lasts one statement: the
	 * check and the write are not covered against an unlocked writer that
	 * lands in between -- the same pre-existing class as every other unlocked
	 * booking writer; the locking read-back still reports what holds.
	 *
	 * A missing row has no row to lock: the read takes a gap (next-key) lock,
	 * and gap locks do not exclude each other. Two writers that both find the
	 * row missing can both pass the check; their inserts then wait on each
	 * other and InnoDB rolls one back as a deadlock.
	 * The locked booking paths do not meet there -- they serialize on the
	 * vehicle's lock first -- and a write that fails in the database answers
	 * "not held" at once (a deadlock victim's transaction is gone, so nothing
	 * after it may be read as confirmation). It fails closed.
	 *
	 * The write itself is WordPress's own (update_post_meta() for an existing
	 * row, add_post_meta(..., true) for a missing one): every core hook,
	 * wp_unslash(), sanitize_meta() and the meta cache are core's. Every row is then read back with a locking read, not a
	 * snapshot read: inside a transaction a plain SELECT may answer from an
	 * older snapshot than the locked check, and would report a write core
	 * skipped as held. A value a sanitize filter changed is
	 * not held either.
	 *
	 * Order of the answers: rows that disagree, or a failed read, throw
	 * (read failure); a value every row already holds is "already" -- whatever
	 * was expected, it is what the caller wants and no hook should run twice;
	 * a current value other than the expected one is "not held";
	 * else the write.
	 *
	 * @param string|null $expected The value the write replaces; null takes what
	 *                              the database holds now.
	 * @return string One of META_WRITTEN, META_ALREADY, META_NOT_WRITTEN, META_OTHER_VALUE, META_UNREADABLE.
	 * @throws \RuntimeException When a read failed or the rows disagree ('mhmrentiva_booking_read_failed').
	 */
	private static function write_booking_meta(int $booking_id, string $key, string $value, ?string $expected = null): string
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A row lock from the check to the write.
		$locked = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC FOR UPDATE",
				$booking_id,
				$key
			),
			ARRAY_A
		);
		if ('' !== (string) $wpdb->last_error || ! is_array($locked)) {
			throw new \RuntimeException('mhmrentiva_booking_read_failed');
		}
		$rows = array_map(static fn($row): string => (string) ( is_array($row) ? ( $row['meta_value'] ?? '' ) : '' ), $locked);
		if (count(array_unique($rows)) > 1) {
			throw new \RuntimeException('mhmrentiva_booking_read_failed');
		}
		$current = $rows[0] ?? '';

		if ($current === $value) {
			wp_cache_delete($booking_id, 'post_meta');
			return self::META_ALREADY;
		}
		if (null !== $expected && $current !== $expected) {
			wp_cache_delete($booking_id, 'post_meta');
			return self::META_NOT_WRITTEN;
		}

		// update_metadata() compares with the cached value first; a stale entry
		// equal to $value would skip the write.
		wp_cache_delete($booking_id, 'post_meta');
		$written = array() === $rows
			? add_post_meta($booking_id, $key, $value, true)
			: update_post_meta($booking_id, $key, $value);
		$failed  = false === $written && self::last_query_failed();
		wp_cache_delete($booking_id, 'post_meta');
		if ($failed) {
			// A database error (a deadlock victim among them): nothing that
			// follows on this connection confirms anything.
			return self::META_UNREADABLE;
		}

		try {
			$after = self::read_booking_meta_rows($booking_id, $key, true);
		} catch (\RuntimeException $e) {
			return self::META_UNREADABLE;
		}

		return array() !== $after && array( $value ) === array_values(array_unique($after)) ? self::META_WRITTEN : self::META_OTHER_VALUE;
	}

	/**
	 * Did the statement just run fail? wpdb clears last_error before each query.
	 *
	 * @phpstan-impure It reads the state the latest query left.
	 */
	private static function last_query_failed(): bool
	{
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * The same as write_booking_meta(), outside a Locker transaction. It opens
	 * no transaction of its own: on a connection where WooCommerce or another
	 * plugin already has one open (wc_transaction_query()), a START TRANSACTION
	 * would commit that one implicitly. The locking reads
	 * (write_booking_meta()) still read the latest committed rows; inside the
	 * caller's transaction they hold their locks until it ends, under
	 * autocommit for one statement -- see write_booking_meta().
	 *
	 * @return string One of META_WRITTEN, META_ALREADY, META_NOT_WRITTEN, META_OTHER_VALUE, META_UNREADABLE.
	 * @throws \RuntimeException When a read failed or the rows disagree ('mhmrentiva_booking_read_failed').
	 */
	private static function write_booking_meta_alone(int $booking_id, string $key, string $value, ?string $expected = null): string
	{
		try {
			return self::write_booking_meta($booking_id, $key, $value, $expected);
		} finally {
			wp_cache_delete($booking_id, 'post_meta');
		}
	}

	/**
	 * The same, inside a Locker callback: a write that did not hold throws, so
	 * Locker::withLock() rolls the whole transaction back and nothing of it is
	 * kept or announced.
	 *
	 * @return string META_WRITTEN or META_ALREADY.
	 * @throws \RuntimeException When the value did not hold.
	 */
	private static function write_booking_meta_or_roll_back(int $booking_id, string $key, string $value, ?string $expected = null): string
	{
		$result = self::write_booking_meta($booking_id, $key, $value, $expected);
		if (! self::meta_holds($result)) {
			throw new \RuntimeException('mhmrentiva_booking_write_failed');
		}

		return $result;
	}

	/**
	 * Run a booking decision under the lock of what the booking takes
	 * (BookingResources::for_booking()), which the decision is handed. It reads and
	 * verifies the booking from the database (read_booking_meta()), never from
	 * the object cache. Locker rolls back on any Throwable; whatever the
	 * request cache took in meanwhile is dropped then too, and once after a
	 * COMMIT. A write that did not hold answers
	 * 'write_failed', a read that failed 'unknown'; any other Throwable reaches
	 * the caller.
	 *
	 * @param callable(BookingResource): mixed $decide
	 * @return array{0: string, 1?: mixed, 2?: mixed}
	 */
	private static function decide_under_lock(int $booking_id, callable $decide): array
	{
		$resource = BookingResources::for_booking($booking_id);
		$locked   = false;
		try {
			$outcome = $resource->lock(static fn() => $decide($resource), $locked);
		} catch (\Throwable $e) {
			wp_cache_delete($booking_id, 'post_meta');
			if ($e instanceof \RuntimeException && 'mhmrentiva_booking_write_failed' === $e->getMessage()) {
				return array( 'write_failed' );
			}
			if ($e instanceof \RuntimeException && 'mhmrentiva_booking_read_failed' === $e->getMessage()) {
				return array( 'unknown' );
			}
			throw $e;
		}
		wp_cache_delete($booking_id, 'post_meta');

		if (true !== $locked || ! is_array($outcome) || ! isset($outcome[0])) {
			return array( 'unknown' );
		}

		return $outcome;
	}

	/**
	 * Make sure a booking still holds its dates before money is taken for it
	 * (a failed payment cancels the booking, another customer
	 * books the dates, the first order is paid again).
	 *
	 * A booking that holds its dates passes untouched -- unless its order has
	 * just moved to a bank transfer whose window is longer than the deadline
	 * it holds (a card payment failed, the customer paid by transfer on the
	 * same order): then its deadline is extended under the vehicle's lock,
	 * shortened only to end at the pickup, and only while it still holds its
	 * dates. That
	 * extension is best effort: whatever stops it, the answer is still ''.
	 * One that let go of its dates takes them back under the vehicle's lock
	 * -- the same lock and the same rule a new booking goes through, leaving
	 * only itself out -- or is refused. Taking back means: a cancelled
	 * booking is pending again, and a fresh payment deadline for its order's
	 * payment method. A refunded or no-show booking, and any booking of a
	 * remaining-payment order, is not revived: the deposit side of that money
	 * is not known here. An unreadable count, a failed lock or a write that
	 * did not hold refuses.
	 *
	 * A booking that takes no vehicle is always decided under its resource's
	 * lock, also when it holds: only the resource knows whether what it was
	 * made for still takes place (BookingResource::state()).
	 *
	 * What it revived or extended is added to $revived (status, deadline and
	 * window before and after, which of them this attempt wrote, and whether
	 * it was only an extension); the caller announces it
	 * (announce_revivals()) or puts it back (undo_revivals()). A value that
	 * already held is not this attempt's: its status change is not announced
	 * a second time, and it is not undone -- undoing it would put back a
	 * revival somebody else made and announced. Nothing written at all is no
	 * revival and no extension.
	 *
	 * @param list<array{id: int, status: string, deadline: string, window: string, wrote_status: string, wrote_deadline: string, wrote_window: string, status_written: bool, deadline_written: bool, extension: bool, vehicle: int, closed?: array<string, string>}> $revived
	 * @return string '' when it holds its dates; else the customer's message.
	 */
	private static function claim_booking(int $booking_id, bool $remaining, array &$revived, ?\WC_Order $order = null): string
	{
		wp_cache_delete($booking_id, 'post_meta');
		$method = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
		$named  = BookingResources::is_named_booking($booking_id);
		if (! $named) {
			// From the database: a stale cached status must not pass a booking that
			// let go of its dates.
			try {
				$holds  = ! self::booking_lost_its_dates($booking_id, true);
				$status = $holds ? '' : self::read_booking_meta($booking_id, '_mhmrentiva_status');
			} catch (\RuntimeException $e) {
				return self::availability_unknown_notice();
			}
			if ($holds) {
				self::extend_held_booking($booking_id, $remaining, $method, $revived);
				return '';
			}
			if ($remaining || ! in_array($status, self::REVIVABLE, true)) {
				return self::booking_gone_notice();
			}
		}

		list($vehicle_id, $start_ts, $end_ts) = self::booking_window($booking_id);
		if (! $named && $vehicle_id <= 0) {
			return self::booking_gone_notice();
		}

		$claimed = self::decide_under_lock(
			$booking_id,
			static function (BookingResource $resource) use ($booking_id, $named, $remaining, $start_ts, $end_ts, $method) {
				// What the lock protects, read from the database.
				$room = BookingResources::room_for($resource, $booking_id, array( $start_ts, $end_ts ));
				$from = self::read_booking_meta($booking_id, '_mhmrentiva_status');
				if (BookingResource::HOLDS === $room) {
					return array( 'held' );
				}
				if ($named && ( $remaining || ! in_array($from, self::REVIVABLE, true) )) {
					return array( BookingResource::UNKNOWN === $room ? $room : BookingResource::GONE );
				}
				if (BookingResources::FREE !== $room) {
					return array( $room );
				}
				// Its start as it is now too: the payment is due before it.
				$window_now = BookingResources::window_now($resource, $booking_id, array( $start_ts, $end_ts ));
				if (null === $window_now) {
					return array( BookingResource::UNKNOWN );
				}
				$start_ts = $window_now[0];

				$deadline = self::read_booking_meta($booking_id, '_mhmrentiva_payment_deadline');
				$window   = self::read_booking_meta($booking_id, '_mhmrentiva_payment_window_minutes');
				$to       = Status::CANCELLED === $from ? Status::PENDING : $from;
				$closed   = array();
				list($fresh, $minutes) = array_values(\MHMRentiva\Admin\Payment\Core\PaymentDeadline::values(time(), $method, $start_ts));
				if (PayAtPickup::is_marked($booking_id)) {
					// A request waits for an answer, not for its payment method.
					list($fresh, $minutes) = array_values(RequestExpiry::values(time(), $start_ts));
					if (Status::CANCELLED === $from) {
						$reopened = RequestGate::reopened_values($booking_id);
						foreach (array_keys($reopened) as $key) {
							$closed[ $key ] = self::read_booking_meta($booking_id, $key);
						}
						RequestGate::store($booking_id, $reopened);
					}
				}
				$wrote_status   = self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_status', $to, $from);
				$wrote_deadline = self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_deadline', $fresh, $deadline);
				if (self::META_WRITTEN !== $wrote_status && self::META_WRITTEN !== $wrote_deadline) {
					// Both already held: someone else took the dates back for
					// it. Nothing of this attempt to announce or to undo.
					return array( 'held' );
				}
				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_window_minutes', $minutes, $window);

				return array( 'revived', array( $from, $deadline, $window ), array( $to, $fresh, $minutes ), array( self::META_WRITTEN === $wrote_status, self::META_WRITTEN === $wrote_deadline ), $closed );
			}
		);

		switch ($claimed[0]) {
			case 'held':
				if ($named) {
					self::extend_held_booking($booking_id, $remaining, $method, $revived);
				}
				return '';
			case 'taken':
				return self::taken_notice($booking_id, $vehicle_id, $start_ts, $end_ts);
			case 'gone':
				return self::booking_gone_notice();
			case 'write_failed':
				return self::write_failed_notice();
			case 'revived':
				$before    = (array) ( $claimed[1] ?? array() );
				$after     = (array) ( $claimed[2] ?? array() );
				$ours      = (array) ( $claimed[3] ?? array() );
				$revived[] = array(
					'id'               => $booking_id,
					'status'           => (string) ( $before[0] ?? '' ),
					'deadline'         => (string) ( $before[1] ?? '' ),
					'window'           => (string) ( $before[2] ?? '' ),
					'wrote_status'     => (string) ( $after[0] ?? '' ),
					'wrote_deadline'   => (string) ( $after[1] ?? '' ),
					'wrote_window'     => (string) ( $after[2] ?? '' ),
					'status_written'   => true === ( $ours[0] ?? false ),
					'deadline_written' => true === ( $ours[1] ?? false ),
					'extension'        => false,
					'vehicle'          => $vehicle_id,
					'closed'           => (array) ( $claimed[4] ?? array() ),
				);
				return '';
		}

		return self::availability_unknown_notice();
	}

	/** What a booking could not take back is somebody else's now: the customer's message. */
	private static function taken_notice(int $booking_id, int $vehicle_id, int $start_ts, int $end_ts): string
	{
		return $vehicle_id > 0
			? self::booked_meanwhile_notice(get_the_title($vehicle_id), $start_ts, $end_ts)
			: self::no_room_notice(BookingResources::label_of( (int) $booking_id), $start_ts);
	}

	/**
	 * Runs extend_transfer_deadline() for a booking that holds its dates and is about
	 * to be paid by bank transfer. Best effort, never a refusal.
	 *
	 * @param list<array{id: int, status: string, deadline: string, window: string, wrote_status: string, wrote_deadline: string, wrote_window: string, status_written: bool, deadline_written: bool, extension: bool, vehicle: int, closed?: array<string, string>}> $revived
	 */
	private static function extend_held_booking(int $booking_id, bool $remaining, string $method, array &$revived): void
	{
		if ($remaining || ! \MHMRentiva\Admin\Payment\Core\PaymentDeadline::is_transfer($method)) {
			return;
		}
		try {
			self::extend_transfer_deadline($booking_id, $method, $revived);
		} catch (\RuntimeException $e) {
			self::log_extension_skipped($booking_id, 'unknown');
		}
	}

	/**
	 * A booking that still holds its dates, whose order now pays by bank
	 * transfer: its deadline becomes creation + the transfer window, or its
	 * start when that comes first, if that is later than the one it holds.
	 * One that a card was given past the start comes back to the start.
	 * Under the vehicle's lock, read again there, and only while the deadline
	 * it holds is still ahead -- a booking whose deadline passed has let go of
	 * its dates and is a revival instead.
	 * Never a refusal: when the lock, the read or the write does not work
	 * out, the deadline stays and a line is logged.
	 *
	 * @param list<array{id: int, status: string, deadline: string, window: string, wrote_status: string, wrote_deadline: string, wrote_window: string, status_written: bool, deadline_written: bool, extension: bool, vehicle: int, closed?: array<string, string>}> $revived
	 */
	private static function extend_transfer_deadline(int $booking_id, string $method, array &$revived): void
	{
		$post = get_post($booking_id);
		$made = $post instanceof \WP_Post ? strtotime($post->post_date_gmt . ' UTC') : false;
		if (false === $made || $made <= 0) {
			return;
		}
		list($vehicle_id, $start_ts) = self::booking_window($booking_id);
		$wanted                      = \MHMRentiva\Admin\Payment\Core\PaymentDeadline::values( (int) $made, $method, $start_ts)['_mhmrentiva_payment_deadline'];
		// Never shorter, except for the start: GMT text compares as time.
		$switched = static function (string $deadline) use ($wanted, $start_ts): string {
			$until = max($wanted, $deadline);

			return $start_ts > time() ? min($until, gmdate('Y-m-d H:i:s', $start_ts)) : $until;
		};
		$current  = (string) get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
		if ('' === $current || $switched($current) === $current) {
			return; // Nothing to change: no deadline (the creation rule holds it) or already the right one.
		}

		if ($vehicle_id <= 0 && ! BookingResources::is_named_booking($booking_id)) {
			self::log_extension_skipped($booking_id, 'no_vehicle');
			return;
		}

		$outcome = self::decide_under_lock(
			$booking_id,
			static function (BookingResource $resource) use ($booking_id, $switched, $made) {
				$state = BookingResources::state($resource, $booking_id);
				if (BookingResource::HOLDS !== $state) {
					// Not ours to extend any more, or not to be told.
					return array( BookingResource::UNKNOWN === $state ? 'unknown' : 'held' );
				}
				$deadline = self::read_booking_meta($booking_id, '_mhmrentiva_payment_deadline');
				$window   = self::read_booking_meta($booking_id, '_mhmrentiva_payment_window_minutes');
				$until    = $switched($deadline);
				if ('' === $deadline || $deadline <= gmdate('Y-m-d H:i:s') || $until === $deadline) {
					return array( 'held' ); // Only while it still holds.
				}
				$minutes = (string) (int) ceil( ( (int) strtotime($until . ' UTC') - (int) $made ) / MINUTE_IN_SECONDS );
				$status  = self::read_booking_meta($booking_id, '_mhmrentiva_status');
				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_deadline', $until, $deadline);
				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_window_minutes', $minutes, $window);

				return array( 'extended', array( $status, $deadline, $window ), array( $until, $minutes ) );
			}
		);

		if ('extended' === $outcome[0]) {
			$before    = (array) ( $outcome[1] ?? array() );
			$after     = (array) ( $outcome[2] ?? array() );
			$status    = (string) ( $before[0] ?? '' );
			$revived[] = array(
				'id'               => $booking_id,
				'status'           => $status,
				'deadline'         => (string) ( $before[1] ?? '' ),
				'window'           => (string) ( $before[2] ?? '' ),
				'wrote_status'     => $status,
				'wrote_deadline'   => (string) ( $after[0] ?? '' ),
				'wrote_window'     => (string) ( $after[1] ?? '' ),
				'status_written'   => false,
				'deadline_written' => true,
				'extension'        => true,
				'vehicle'          => $vehicle_id,
			);
		} elseif ('held' !== $outcome[0]) {
			self::log_extension_skipped($booking_id, (string) $outcome[0]);
		}
	}

	private static function log_extension_skipped(int $booking_id, string $why): void
	{
		AdvancedLogger::info(
			sprintf(
				/* translators: %d: booking id. */
				__('The payment deadline of booking #%d was not extended for its bank transfer; it keeps the deadline it had.', 'mhm-rentiva'),
				$booking_id
			),
			array(
				'booking_id' => $booking_id,
				'reason'     => 'deadline_extension_skipped',
				'why'        => $why,
			),
			AdvancedLogger::CATEGORY_SYSTEM
		);
	}

	/**
	 * Tell everyone about the revivals that stand. Outside the transaction, like
	 * every hook of the booking path.
	 *
	 * @param list<array{id: int, status: string, deadline: string, window: string, wrote_status: string, wrote_deadline: string, wrote_window: string, status_written: bool, deadline_written: bool, extension: bool, vehicle: int, closed?: array<string, string>}> $revived
	 */
	private static function announce_revivals(array $revived): void
	{
		foreach ($revived as $revival) {
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($revival['vehicle']);
			}
			if (! empty($revival['extension'])) {
				continue; // A longer deadline only: the booking never let go of its dates.
			}
			if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
				\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
					$revival['id'],
					__('The dates were still free when the order was paid again; the booking holds them again.', 'mhm-rentiva'),
					'system'
				);
			}
			if (Status::CANCELLED === $revival['status'] && $revival['status_written']) {
				do_action('mhmrentiva_booking_status_changed', $revival['id'], Status::CANCELLED, Status::PENDING);
			}
		}
	}

	/**
	 * Put revived bookings back as they were: a later booking of the same order
	 * was refused, so no payment is taken and these dates are not held for it.
	 * Silent -- nobody was told of the revival.
	 *
	 * Under the vehicle's lock, and only while the booking still carries what
	 * this attempt wrote (status, deadline and its window; an extension is put
	 * back the same way): a payment that landed meanwhile
	 * (confirmed, paid) is kept, never overwritten. A
	 * write that does not hold rolls that one booking's undo back; it stays
	 * pending until its fresh deadline, which holds nothing longer than any
	 * unpaid booking does.
	 *
	 * @param list<array{id: int, status: string, deadline: string, window: string, wrote_status: string, wrote_deadline: string, wrote_window: string, status_written: bool, deadline_written: bool, extension: bool, vehicle: int, closed?: array<string, string>}> $revived
	 */
	private static function undo_revivals(array $revived): void
	{
		foreach ($revived as $revival) {
			$booking_id = $revival['id'];
			$undone     = self::decide_under_lock(
				$booking_id,
				static function () use ($revival, $booking_id) {
					// From the database, and only over what this attempt wrote: a
					// payment that landed meanwhile -- confirmed, or only marked
					// paid -- is kept.
					$still_ours = self::read_booking_meta($booking_id, '_mhmrentiva_status') === $revival['wrote_status']
						&& self::read_booking_meta($booking_id, '_mhmrentiva_payment_deadline') === $revival['wrote_deadline']
						&& self::read_booking_meta($booking_id, '_mhmrentiva_payment_window_minutes') === ( $revival['wrote_window'] ?? '' )
						&& 'paid' !== self::read_booking_meta($booking_id, '_mhmrentiva_payment_status');
					if (! $still_ours) {
						return array( 'kept' );
					}
					// Only what this attempt wrote.
					if ($revival['status_written']) {
						self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_status', $revival['status'], $revival['wrote_status']);
					}
					if ($revival['deadline_written']) {
						self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_deadline', $revival['deadline'], $revival['wrote_deadline']);
					}
					// Apart from the deadline: one that ends at the start is the same
					// again after a revival, the minutes left to it are not.
					self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_window_minutes', $revival['window'] ?? '', $revival['wrote_window'] ?? '');
					// Read as stored: the data of a cancellation is a serialized array.
					RequestGate::store($booking_id, array_map(static fn(string $value) => '' === $value ? null : maybe_unserialize($value), $revival['closed'] ?? array()));

					return array( 'undone' );
				}
			);

			if ('undone' !== $undone[0] && 'kept' !== $undone[0]) {
				AdvancedLogger::error_linked(
					sprintf(
						/* translators: %d: booking id. */
						__('Booking #%d was revived for a payment that was then refused, and could not be put back; it stays pending until its payment deadline.', 'mhm-rentiva'),
						$booking_id
					),
					$booking_id,
					array( 'reason' => $undone[0] ),
					AdvancedLogger::CATEGORY_BOOKING
				);
			}
			if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($revival['vehicle']);
			}
		}
	}

	/**
	 * Mark a booking paid and move it as the status table allows, outside a
	 * lock (a booking that already holds its dates, or one closed for good).
	 *
	 * The transition is decided on the status the database holds -- never the
	 * request cache, which a write that was not needed leaves stale (a no-show
	 * booking read as confirmed from the cache was completed) -- and written
	 * only over that status. The paid mark and the status write are both
	 * verified: an allowed transition that does not hold
	 * is a failure, not a success. A transition the table does not
	 * allow keeps the status, as before.
	 *
	 * Each write takes the key's row lock (write_booking_meta_alone(), no
	 * transaction of its own). The status hook runs only for a status that was
	 * written, never for one that already held. A write that does
	 * not hold answers UNLOCKED_NOT_HELD with what the booking holds now
	 * (unlocked_write_did_not_hold()), not a refusal: the payment is recorded on
	 * the order.
	 *
	 * @param string|null $from The status the caller read from the database; null reads it now.
	 * @return string|null null when the payment stands; UNLOCKED_NOT_HELD; else why it was not recorded.
	 */
	private static function mark_paid_unlocked(int $booking_id, string $to, ?string $from = null): ?string
	{
		self::$unlocked_outcome = array();
		try {
			if (! self::meta_holds(self::write_booking_meta_alone($booking_id, '_mhmrentiva_payment_status', 'paid'))) {
				return self::unlocked_write_did_not_hold($booking_id, $to, (string) $from);
			}
			$from      = $from ?? self::read_booking_meta($booking_id, '_mhmrentiva_status');
			$effective = in_array($from, Status::allowed(), true) ? $from : Status::PENDING;
			if (! in_array($to, Status::allowed(), true) || ! Status::can_transition($effective, $to)) {
				return null;
			}
			$wrote = self::write_booking_meta_alone($booking_id, '_mhmrentiva_status', $to, $from);
		} catch (\RuntimeException $e) {
			if ('mhmrentiva_booking_read_failed' !== $e->getMessage()) {
				throw $e;
			}
			wp_cache_delete($booking_id, 'post_meta');
			return self::availability_unknown_notice();
		}
		if (! self::meta_holds($wrote)) {
			return self::unlocked_write_did_not_hold($booking_id, $to, $from);
		}
		if (self::META_WRITTEN === $wrote) {
			do_action('mhmrentiva_booking_status_changed', $booking_id, $effective, $to);
		}

		return null;
	}

	/**
	 * An unlocked write did not hold. Without a transaction that is not
	 * "nothing changed": under autocommit a sanitize filter's value, or a
	 * concurrent writer's, may be what persisted. So
	 * what the booking holds now is read back -- payment status and status --
	 * and the operator note is built from those values
	 * (unlocked_write_note()). No status hook runs.
	 *
	 * @param string $from The status the transition was decided on ('' when not read yet).
	 */
	private static function unlocked_write_did_not_hold(int $booking_id, string $to, string $from): string
	{
		wp_cache_delete($booking_id, 'post_meta');
		try {
			$payment = self::read_booking_meta($booking_id, '_mhmrentiva_payment_status');
			$status  = self::read_booking_meta($booking_id, '_mhmrentiva_status');
		} catch (\RuntimeException $e) {
			$payment = null;
			$status  = null;
		}
		self::$unlocked_outcome = array(
			'payment' => $payment,
			'status'  => $status,
			'from'    => $from,
			'target'  => $to,
		);

		return self::UNLOCKED_NOT_HELD;
	}

	/**
	 * The mark_paid_unlocked() answer when a write did not hold: the order
	 * note is built from what the booking holds now
	 * (self::$unlocked_outcome, report_unclaimed_payment() reason
	 * unlocked_write). Not a customer message.
	 */
	private const UNLOCKED_NOT_HELD = 'mhmrentiva_unlocked_not_held';

	/**
	 * What the booking held after an unlocked write that did not hold: its
	 * payment status and status as read back (null when unreadable), the
	 * status the move was decided on, and the status it should have reached.
	 *
	 * @var array{payment?: string|null, status?: string|null, from?: string, target?: string}
	 */
	private static array $unlocked_outcome = array();

	/**
	 * Statuses that hold no dates: a booking left in one is paid for nothing.
	 *
	 * @var list<string>
	 */
	private const RELEASED = array( Status::CANCELLED, Status::REFUNDED, Status::NO_SHOW, Status::DRAFT );

	/**
	 * The order note for an unlocked write that did not hold, from the values
	 * read back -- never "nothing was changed" or "holds its dates" unless
	 * those values say so.
	 *
	 * @param array{payment?: string|null, status?: string|null, from?: string, target?: string} $outcome
	 */
	private static function unlocked_write_note(int $booking_id, array $outcome): string
	{
		$payment = $outcome['payment'] ?? null;
		$status  = $outcome['status'] ?? null;
		$from    = (string) ( $outcome['from'] ?? '' );
		$target  = (string) ( $outcome['target'] ?? '' );

		if (null === $payment || null === $status) {
			return sprintf(
				/* translators: %d: booking id. */
				__('Payment recorded on the order, but booking #%d could not be read back afterwards: its payment status and status are not known. Check the booking before anything else.', 'mhm-rentiva'),
				$booking_id
			);
		}
		if ('paid' !== $payment) {
			return sprintf(
				/* translators: 1: booking id, 2: the booking's payment status as stored, 3: the booking status. */
				__('Payment recorded on the order, but booking #%1$d is not marked paid: its payment status is "%2$s" and its status %3$s. Check the booking.', 'mhm-rentiva'),
				$booking_id,
				'' !== $payment ? $payment : '-',
				'' === $status ? '-' : Status::get_label($status)
			);
		}
		if (in_array($status, self::RELEASED, true)) {
			return sprintf(
				/* translators: 1: booking id, 2: the booking status. */
				__('Payment recorded and booking #%1$d is marked paid, but its status is %2$s, so it no longer holds its dates. Reconcile it: give the booking its dates back, or refund the payment.', 'mhm-rentiva'),
				$booking_id,
				Status::get_label($status)
			);
		}
		if ('' === $from || $status === $from) {
			return sprintf(
				/* translators: 1: booking id, 2: the booking status it should have moved to. */
				__('Payment recorded and booking #%1$d marked paid, but it could not be moved to %2$s. Check the booking.', 'mhm-rentiva'),
				$booking_id,
				Status::get_label($target)
			);
		}

		return sprintf(
			/* translators: 1: booking id, 2: the booking status now, 3: the booking status it should have moved to. */
			__('Payment recorded and booking #%1$d marked paid, but it is %2$s instead of %3$s. Check the booking.', 'mhm-rentiva'),
			$booking_id,
			'' === $status ? '-' : Status::get_label($status),
			Status::get_label($target)
		);
	}

	/**
	 * Confirm (or complete) a booking because its order was paid, deciding and
	 * writing under the vehicle's lock in one transaction. A pending booking whose deadline runs out between the payment and
	 * this write cannot be confirmed over someone who took the dates
	 * meanwhile: whoever holds the lock first decides, and the other sees it.
	 * Each write is read back; one that does not hold rolls the transaction
	 * back and nothing is announced.
	 *
	 * Only a revivable booking (cancelled, pending, pending payment) is asked
	 * about its dates; any other keeps the status table's
	 * old answer, unlocked -- a confirmed booking already holds its dates, and
	 * a refunded or no-show booking is closed without a word to the operator.
	 * The notification hooks run after COMMIT.
	 *
	 * One that takes no vehicle is asked whatever its status: what it was made
	 * for may be called off, or it may be closed, and then the payment confirms
	 * nothing and the operator is told.
	 *
	 * A remaining payment that finds its booking cancelled is refused, and
	 * parked for the site when it is this status change that brought the
	 * money (park_late_payment()).
	 *
	 * @param string         $to         Status::CONFIRMED or Status::COMPLETED.
	 * @param \WC_Order|null $order      The order whose status changed.
	 * @param string         $old_status The order's status before the change.
	 * @return string|null null when the payment stands (confirmed, completed or
	 *                     left as the status table allows); else why the booking
	 *                     was not confirmed.
	 */
	private static function confirm_paid_booking(int $booking_id, bool $remaining, string $to, ?\WC_Order $order = null, string $old_status = ''): ?string
	{
		wp_cache_delete($booking_id, 'post_meta');
		// Which path decides is read from the database too: a stale cached
		// status must not send a revivable booking down the unlocked path.
		try {
			$status = self::read_booking_meta($booking_id, '_mhmrentiva_status');
		} catch (\RuntimeException $e) {
			return self::availability_unknown_notice();
		}
		$named = BookingResources::is_named_booking($booking_id);
		if (! $named && ! in_array($status, self::REVIVABLE, true)) {
			return self::mark_paid_unlocked($booking_id, $to, $status);
		}

		list($vehicle_id, $start_ts, $end_ts) = self::booking_window($booking_id);
		if ($remaining && Status::CANCELLED === $status) {
			// Paid all the same: the payment waits for the site
			// (LatePayment), the booking stays cancelled. One that could
			// not be parked now is tried again (settle_later()).
			if ($order instanceof \WC_Order && ! self::park_late_payment($booking_id, $order, $old_status)) {
				self::settle_later($booking_id, $order, $old_status);
			}

			return self::booking_gone_notice();
		}
		if ($vehicle_id <= 0 && ! $named) {
			// No vehicle or window: nothing to lock and nobody to compete with.
			// One that still holds its dates is confirmed as before; one that
			// let go of them cannot be checked, so it is refused.
			try {
				$lost = self::booking_lost_its_dates($booking_id, true);
			} catch (\RuntimeException $e) {
				return self::availability_unknown_notice();
			}
			if ($lost) {
				return self::booking_gone_notice();
			}
			return self::mark_paid_unlocked($booking_id, $to, $status);
		}

		$outcome = self::decide_under_lock(
			$booking_id,
			static function (BookingResource $resource) use ($booking_id, $named, $start_ts, $end_ts, $remaining, $to) {
				$from = self::read_booking_meta($booking_id, '_mhmrentiva_status');
				if (! in_array($from, self::REVIVABLE, true)) {
					// One closed for good is not paid for either: nothing else would tell the site of the money.
					$state = $named ? BookingResources::state($resource, $booking_id) : BookingResource::HOLDS;
					if (BookingResource::HOLDS !== $state) {
						return array( BookingResource::UNKNOWN === $state ? $state : 'called_off', $from );
					}

					return array( 'moved', $from );
				}
				if ($remaining && Status::CANCELLED === $from) {
					return array( 'gone', $from );
				}
				$room = BookingResources::room_for($resource, $booking_id, array( $start_ts, $end_ts ));
				if (BookingResource::HOLDS !== $room && BookingResources::FREE !== $room) {
					return array( BookingResource::GONE === $room ? 'called_off' : $room, $from );
				}

				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_status', 'paid');
				// cancelled -> pending -> confirmed|completed are both in the
				// table, so a revivable booking always reaches $to, except
				// pending_payment -> completed, which keeps its status.
				$effective = Status::CANCELLED === $from ? Status::PENDING : $from;
				if (! Status::can_transition($effective, $to)) {
					return array( 'kept', $from );
				}
				$wrote = self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_status', $to, $from);

				// Announced only for a write that happened.
				return array( self::META_WRITTEN === $wrote ? 'written' : 'kept', $from );
			}
		);

		switch ($outcome[0]) {
			case 'taken':
				return self::taken_notice($booking_id, $vehicle_id, $start_ts, $end_ts);
			case 'called_off':
				return self::booking_gone_notice();
			case 'gone':
				// Cancelled between the first look and the lock.
				if ($order instanceof \WC_Order && ! self::park_late_payment($booking_id, $order, $old_status)) {
					self::settle_later($booking_id, $order, $old_status);
				}

				return self::booking_gone_notice();
			case 'write_failed':
				return self::write_failed_notice();
			case 'moved':
				// Someone else moved it out of the revivable set meanwhile; the
				// status table answers, as for any booking that holds its dates.
				return self::mark_paid_unlocked($booking_id, $to, (string) ( $outcome[1] ?? '' ));
			case 'written':
			case 'kept':
				break;
			default:
				return self::availability_unknown_notice();
		}

		if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
		}
		if ('written' === $outcome[0]) {
			do_action('mhmrentiva_booking_status_changed', $booking_id, (string) ( $outcome[1] ?? '' ), $to);
		}

		return null;
	}

	/** The order whose pay page is being drawn for a cancelled booking; 0 for none. */
	private static int $pay_page_refused = 0;

	/**
	 * The order-pay page, before WooCommerce draws it: when every booking the
	 * unpaid order is for has been cancelled, the page shows that the booking
	 * can no longer be paid instead of the pay form. The submission is refused
	 * anyway (claim_before_pay()); this says it before the customer tries.
	 *
	 * Only this page's render is affected: WooCommerce's "cannot be paid for"
	 * branch is taken for this one order, and its message is replaced with
	 * the booking's. The order keeps its status and is still payable for
	 * WooCommerce everywhere else -- a gateway callback for money already taken
	 * must land, so a late payment can be parked as before.
	 */
	public static function refuse_cancelled_booking_pay_page(): void
	{
		self::$pay_page_refused = 0;

		$order = CheckoutJourney::pay_page_order();
		if (null === $order || null !== $order->get_date_paid()) {
			return;
		}

		$booking_ids = self::linked_booking_ids($order);
		if (array() === $booking_ids) {
			return;
		}
		foreach ($booking_ids as $booking_id) {
			if (Status::CANCELLED !== Status::get( (int) $booking_id)) {
				return;
			}
		}

		self::$pay_page_refused = (int) $order->get_id();
		add_filter('woocommerce_order_needs_payment', array( self::class, 'pay_page_needs_payment' ), PHP_INT_MAX, 2);
		add_filter('gettext_woocommerce', array( self::class, 'pay_page_refusal_text' ), 10, 2);
	}

	/**
	 * @param mixed $needs Whether WooCommerce would take a payment.
	 * @param mixed $order The order asked about.
	 * @return mixed
	 */
	public static function pay_page_needs_payment($needs, $order = null)
	{
		if ($order instanceof \WC_Order && self::$pay_page_refused > 0 && (int) $order->get_id() === self::$pay_page_refused) {
			return false;
		}

		return $needs;
	}

	/**
	 * WooCommerce's "this order cannot be paid for" on that page, said as the
	 * booking's reason.
	 *
	 * @param mixed $translation The translated text.
	 * @param mixed $text        The source text.
	 * @return mixed
	 */
	public static function pay_page_refusal_text($translation, $text)
	{
		if (self::$pay_page_refused > 0 && 'This order&rsquo;s status is &ldquo;%s&rdquo;&mdash;it cannot be paid for. Please contact us if you need assistance.' === $text) {
			return self::booking_gone_notice();
		}

		return $translation;
	}

	/**
	 * The classic order-pay form, before the gateway: an error notice here stops
	 * WC_Form_Handler::pay_action() (it pays only while wc_notice_count('error')
	 * is 0).
	 *
	 * @param mixed $order The order being paid.
	 */
	public static function claim_before_pay($order): void
	{
		if (! $order instanceof \WC_Order) {
			return;
		}

		$refusal = self::claim_order_bookings($order);
		if ('' === $refusal) {
			return;
		}

		$plain = self::plain_text($refusal);
		/* translators: %s: why the booking was refused, as the customer read it. */
		$order->add_order_note(sprintf(__('Booking refused, no payment taken: %s', 'mhm-rentiva'), $plain));
		wc_add_notice($plain, 'error');
	}

	/**
	 * A payment landed, or an order went on hold, for a booking that could not
	 * take its dates back. Nothing is confirmed; the operator reads why on the
	 * order and in the log. A refund through WooCommerce reverses what the
	 * payment started elsewhere (the add-on's commission reverses on the
	 * order refund).
	 *
	 * Reason unlocked_write is the other case: the
	 * payment is recorded on the order, and an unlocked booking write did not
	 * hold. The note says what the booking holds now (unlocked_write_note()).
	 *
	 * @param string $reason 'dates_lost' (the default) or 'unlocked_write'.
	 * @param array{payment?: string|null, status?: string|null, from?: string, target?: string} $outcome What the booking holds now (unlocked_write).
	 */
	private static function report_unclaimed_payment(\WC_Order $order, int $booking_id, string $refusal, string $new_status, string $reason = 'dates_lost', array $outcome = array()): void
	{
		$why = self::plain_text($refusal);
		if ('unlocked_write' === $reason) {
			$note = self::unlocked_write_note($booking_id, $outcome);
		} else {
			$reason = 'dates_lost';
			$note   = 'on-hold' === $new_status
			? sprintf(
				/* translators: 1: booking id, 2: why, as the customer would have read it. */
				__('Order on hold, but booking #%1$d was not confirmed: it no longer holds its dates (%2$s). Do not accept the payment for it, or move the booking first.', 'mhm-rentiva'),
				$booking_id,
				$why
			)
			: sprintf(
				/* translators: 1: booking id, 2: why, as the customer would have read it. */
				__('Payment recorded, but booking #%1$d was not confirmed: it no longer holds its dates (%2$s). Refund the payment in WooCommerce, or move the booking.', 'mhm-rentiva'),
				$booking_id,
				$why
			);
		}
		$order->add_order_note($note);
		AdvancedLogger::error_linked(
			$note,
			$booking_id,
			array(
				'order_id' => $order->get_id(),
				'surface'  => 'wc_status_change',
				'reason'   => $reason,
			),
			AdvancedLogger::CATEGORY_PAYMENT
		);
	}

	/**
	 * A rental order placed through the Store API (a Checkout block the classic
	 * swap did not reach): the booking WC_Checkout would have made, on the
	 * payment type the snapshot was priced with. That type is what the line
	 * charges, so nothing here may change it.
	 *
	 * @param \WC_Order $order The order, about to go to the gateway.
	 * @throws \Exception When the booking is refused (halt_checkout()).
	 */
	public static function store_api_order_processed($order): void
	{
		if (! $order instanceof \WC_Order) {
			return;
		}

		// The Store API's one cash-on-delivery rule, on both routes (POST
		// /checkout and /checkout/{id}): the gateway list is left alone in REST
		// (without_cash_on_delivery()), and the order actually paid decides
		// here. A rental order paid with COD is stopped before any booking or
		// payment.
		if ('cod' === $order->get_payment_method() && self::order_has_booking($order)) {
			// Not left on the order: RentalMoneyLabels would read a refused
			// order as "pay at pickup".
			$order->set_payment_method('');
			$order->set_payment_method_title('');
			$order->save();
			self::halt_checkout(
				__('Cash on delivery is not available for a booking. Please choose another payment method.', 'mhm-rentiva'),
				$order->get_id(),
				__('Payment method refused: cash on delivery is not available for a booking. No booking was made and no payment was taken.', 'mhm-rentiva')
			);
		}

		$snapshots = self::pending_booking_snapshots($order);
		if (array() === $snapshots) {
			// A retry (POST /checkout/{id}, or a reused draft) of an order that
			// already has its bookings: a failed payment may have cancelled
			// them and someone else may hold the dates now.
			if (array() !== self::linked_booking_ids($order)) {
				self::create_booking_from_order($order->get_id(), null, $order);
			} else {
				// No booking in it, so nothing else asks: the request method
				// pays for nothing but a request.
				RequestCheckout::guard_order($order, self::is_placing_order());
			}
			return;
		}

		self::create_booking_from_order($order->get_id(), null, $order);

		// One order-level type only when it is true of every line; each booking
		// carries its own either way.
		$types = array_unique(array_map(array( self::class, 'snapshot_payment_type' ), array_values($snapshots)));
		if (1 === count($types)) {
			$order->update_meta_data('_mhmrentiva_wc_payment_type', reset($types));
			$order->update_meta_data('_mhmrentiva_booking_payment_type', reset($types));
		}
		$order->add_order_note(__('MHM Rentiva booking created from the block checkout. The customer could not change the payment type there.', 'mhm-rentiva'));
		$order->save();
	}

	/**
	 * Cash on delivery is never offered for a rental (owner, 2026-11-02): a full
	 * payment at the door makes no sense, and a deposit paid at the door is no
	 * deposit; what is left is paid at pickup anyway. The store's own COD setting
	 * is not touched, so the shop's own orders keep it.
	 *
	 * Like the other checkout rules it follows any Rentiva line, so a mixed cart
	 * loses it too: one order, one gateway. The order-pay page answers from the
	 * order its URL names (CheckoutJourney::pay_page_order()), never from the
	 * cart; with a wrong key the list is WooCommerce's, which refuses the page.
	 * Existing COD orders keep their labels (RentalMoneyLabels::order_state()).
	 *
	 * The list only shapes what is shown; refusals on every entry decide
	 * (refuse_cash_on_delivery_at_checkout(), refuse_cash_on_delivery_on_pay(),
	 * store_api_order_processed()). In any REST request (wp_is_rest_endpoint())
	 * the list is left alone: the Store API builds it from the session's cart
	 * even when it pays another order, and telling its routes apart from REST
	 * state proved fragile (a caught inner exception, an
	 * upper-case route). There the order hook decides for the order actually
	 * paid, on both routes, and a shop order is never touched.
	 *
	 * Accepted cost: with the classic cart and checkout swap
	 * turned off, the Checkout block's REST refreshes list COD for a rental,
	 * and choosing it is refused with the COD message. The product's own path
	 * is the classic checkout, so this is a fallback only.
	 *
	 * @param mixed $gateways The available gateways, by id.
	 * @return mixed
	 */
	public static function without_cash_on_delivery($gateways)
	{
		// A list without COD, or one left alone, must not keep an earlier
		// rental's message.
		self::$cod_was_the_only_gateway = false;
		if (! is_array($gateways) || ! isset($gateways['cod'])) {
			return $gateways;
		}
		if (function_exists('wp_is_rest_endpoint') && wp_is_rest_endpoint()) {
			return $gateways;
		}

		if (function_exists('is_checkout_pay_page') && is_checkout_pay_page()) {
			$order  = CheckoutJourney::pay_page_order();
			$rental = null !== $order && self::order_has_booking($order);
		} else {
			$rental = self::cart_has_booking();
		}

		if ($rental) {
			unset($gateways['cod']);
			self::$cod_was_the_only_gateway = array() === $gateways;
		}

		return $gateways;
	}

	/**
	 * The last without_cash_on_delivery() call removed cash on delivery from a
	 * rental's list, and nothing was left.
	 */
	private static bool $cod_was_the_only_gateway = false;

	/**
	 * Classic checkout, whatever the gateway list says: a rental cart paid
	 * with cash on delivery is refused in validation, before WooCommerce calls
	 * any gateway (the list is only what is shown; an
	 * integration's caught REST exception can leave it with COD).
	 *
	 * @param mixed $data   The posted checkout data.
	 * @param mixed $errors The validation errors.
	 */
	public static function refuse_cash_on_delivery_at_checkout($data, $errors): void
	{
		if (! $errors instanceof \WP_Error || ! is_array($data) || 'cod' !== (string) ( $data['payment_method'] ?? '' )) {
			return;
		}
		if (self::cart_has_booking()) {
			// WooCommerce's own "Invalid payment method." (COD not in the list)
			// would stand next to ours: one error, the one that says why.
			$errors->remove('payment');
			$errors->add('payment', __('Cash on delivery is not available for a booking. Please choose another payment method.', 'mhm-rentiva'));
		}
	}

	/**
	 * Classic order-pay form, whatever the gateway list says: a rental order
	 * paid with cash on delivery gets an error notice, and
	 * WC_Form_Handler::pay_action() calls the gateway only while there is none.
	 * woocommerce_before_pay_action runs after WooCommerce checked the nonce
	 * and the order key.
	 *
	 * @param mixed $order The order being paid.
	 */
	public static function refuse_cash_on_delivery_on_pay($order): void
	{
		self::$cod_refused_pay_order = 0;
		if ('cod' !== self::posted_pay_method() || ! $order instanceof \WC_Order || ! self::order_has_booking($order)) {
			return;
		}
		wc_add_notice(__('Cash on delivery is not available for a booking. Please choose another payment method.', 'mhm-rentiva'), 'error');
		self::$cod_refused_pay_order = (int) $order->get_id();
	}

	/**
	 * The payment method the classic order-pay form posted; '' when it posted
	 * none, null when the form's nonce does not hold.
	 *
	 * @internal Also read by RequestCheckout::refuse_on_pay().
	 */
	public static function posted_pay_method(): ?string
	{
		// The same nonce WC_Form_Handler::pay_action() checked before its action.
		$nonce = isset($_REQUEST['woocommerce-pay-nonce']) ? sanitize_text_field(wp_unslash( (string) $_REQUEST['woocommerce-pay-nonce'])) : '';
		if ('' === $nonce && isset($_REQUEST['_wpnonce'])) {
			$nonce = sanitize_text_field(wp_unslash( (string) $_REQUEST['_wpnonce']));
		}
		if (! wp_verify_nonce($nonce, 'woocommerce-pay')) {
			return null;
		}

		return isset($_POST['payment_method']) ? sanitize_text_field(wp_unslash( (string) $_POST['payment_method'])) : '';
	}

	/**
	 * The order refuse_cash_on_delivery_on_pay() refused on this request; 0 for none.
	 */
	private static int $cod_refused_pay_order = 0;

	/**
	 * After a refused classic order-pay (woocommerce_after_pay_action, which
	 * WC_Form_Handler::pay_action() reaches when no payment went through):
	 * WooCommerce set the order's method to COD and saved it before it counted
	 * the notices, and RentalMoneyLabels would read it as "pay at pickup". That
	 * order only gets its method and title cleared, and
	 * only while COD is what WooCommerce wrote: a tampered post it refused
	 * before set_payment_method() keeps the order's own method.
	 *
	 * @param mixed $order The order the form was for.
	 */
	public static function forget_refused_cash_on_delivery($order): void
	{
		$refused                     = self::$cod_refused_pay_order;
		self::$cod_refused_pay_order = 0;
		if (0 === $refused || ! $order instanceof \WC_Order || $refused !== (int) $order->get_id() || 'cod' !== $order->get_payment_method()) {
			return;
		}
		$order->set_payment_method('');
		$order->set_payment_method_title('');
		$order->save();
	}

	/**
	 * A rental whose only gateway was cash on delivery would read WooCommerce's
	 * generic "no available payment methods". The classic
	 * checkout and order-pay templates print this filter's answer through
	 * wc_print_notice(); the Checkout block has its own message. On the classic
	 * checkout, a customer with no billing country yet reads WooCommerce's
	 * "fill in your details" (templates/checkout/payment.php), which stays.
	 *
	 * @param mixed $message WooCommerce's message, escaped.
	 * @return mixed
	 */
	public static function no_payment_methods_message($message)
	{
		if (! self::$cod_was_the_only_gateway) {
			return $message;
		}
		$pay_page = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
		if (! $pay_page && function_exists('WC') && WC()->customer instanceof \WC_Customer && '' === (string) WC()->customer->get_billing_country()) {
			return $message;
		}

		return esc_html__('Cash on delivery is not offered for rentals, and no other payment method is set up yet. Please contact us to complete your booking.', 'mhm-rentiva');
	}

	/**
	 * Does the order carry a Rentiva line -- one waiting for its booking, or one
	 * (or the order itself, a remaining payment) linked to a booking?
	 */
	private static function order_has_booking(\WC_Order $order): bool
	{
		return array() !== self::pending_booking_snapshots($order) || array() !== self::linked_booking_ids($order);
	}

	/**
	 * `rest_request_before_callbacks`: remember the Store API request that
	 * places an order (POST /wc/store/v1/checkout, on its own or in a batch).
	 * The request object is asked, not the server's variables: the Checkout
	 * block sends its form changes as a POST with a PUT override.
	 *
	 * @param mixed $response Passed through.
	 * @param mixed $handler  Unused.
	 * @param mixed $request  The REST request.
	 * @return mixed
	 */
	public static function enter_store_checkout($response, $handler = null, $request = null)
	{
		unset($handler);
		if ($request instanceof \WP_REST_Request && 'POST' === $request->get_method()
			&& 1 === preg_match('#^/wc/store(?:/v\d+)?/checkout/?$#i', $request->get_route())) {
			self::$store_checkout = $request;
		}

		return $response;
	}

	/**
	 * `rest_request_after_callbacks`: that request is over.
	 *
	 * @param mixed $response Passed through.
	 * @param mixed $handler  Unused.
	 * @param mixed $request  The REST request.
	 * @return mixed
	 */
	public static function leave_store_checkout($response, $handler = null, $request = null)
	{
		unset($handler);
		if ($request === self::$store_checkout) {
			self::$store_checkout = null;
		}

		return $response;
	}

	/**
	 * The Store API's cart check: the same refusals as
	 * validate_checkout_availability(), reported on the WP_Error it passes. The
	 * line stays, on a cart GET too: WooCommerce stops at these errors before
	 * woocommerce_check_cart_items, where validate_cart_availability() removes
	 * a refused line. A retry of the same order does not collide with the
	 * booking its first attempt made (own_booking_of_cart_line()).
	 * A changed price or a lost deposit is reported on every response until the
	 * checkout request itself was refused for it, once, or was answered with a
	 * 409 for a locked order or a changed session, which brings the cart
	 * (PRICE_UNCONFIRMED). The classic checkout keeps its own refusal
	 * (PRICE_UNCONFIRMED_CLASSIC).
	 *
	 * @param \WP_Error $errors Collected by WooCommerce.
	 * @param mixed     $cart   The cart.
	 */
	public static function store_api_cart_errors($errors, $cart): void
	{
		if (! $errors instanceof \WP_Error || ! $cart instanceof \WC_Cart) {
			return;
		}

		// The same once-only refusal the classic checkout makes
		// (refuse_repriced_rental_at_checkout()), on a mark of its own.
		self::refuse_unconfirmed_rental_price($errors, $cart, false);

		$seen   = array();
		$places = array();
		foreach ($cart->get_cart() as $cart_item) {
			if (empty($cart_item['mhmrentiva_booking_pending']) || ! isset($cart_item['mhmrentiva_booking_data'])) {
				$refusal = self::named_booking_refusal( (int) ( $cart_item['mhmrentiva_booking_id'] ?? 0 ));
				if (null !== $refusal) {
					$errors->add('mhmrentiva_booking_refused', $refusal['message']);
				}
				continue;
			}

			$booking_data = $cart_item['mhmrentiva_booking_data'];
			if (BookingResources::is_named($booking_data)) {
				$refusal = self::named_line_refusal($booking_data, $places);
				if (null !== $refusal) {
					$errors->add('mhmrentiva_booking_refused', $refusal['message']);
				}
				continue;
			}

			$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );
			if (! $vehicle_id) {
				continue;
			}

			$vehicle_refusal = self::vehicle_refusal($booking_data, $vehicle_id);
			if (null !== $vehicle_refusal) {
				$errors->add('mhmrentiva_booking_refused', $vehicle_refusal);
				continue;
			}

			$rule_refusal = self::rental_rule_refusal($booking_data);
			if (null !== $rule_refusal) {
				$errors->add('mhmrentiva_booking_refused', $rule_refusal);
				continue;
			}

			$start_ts = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), (string) ( $booking_data['pickup_time'] ?? '00:00' ));
			$end_ts   = self::parse_datetime_to_timestamp( (string) ( $booking_data['dropoff_date'] ?? '' ), (string) ( $booking_data['dropoff_time'] ?? '23:59' ));
			if (! $start_ts || ! $end_ts) {
				$errors->add('mhmrentiva_booking_refused', __('Invalid booking dates. Please try again.', 'mhm-rentiva'));
				continue;
			}

			if (self::overlaps_own_cart_line($seen, $vehicle_id, $start_ts, $end_ts)) {
				$errors->add('mhmrentiva_booking_refused', self::own_cart_clash_notice($vehicle_id));
				continue;
			}
			$seen[ $vehicle_id ][] = array( $start_ts, $end_ts );

			$overlaps = \MHMRentiva\Admin\Booking\Helpers\Util::count_overlaps_locked($vehicle_id, $start_ts, $end_ts, self::own_booking_of_cart_line($booking_data));
			if (null === $overlaps) {
				$errors->add('mhmrentiva_booking_refused', self::availability_unknown_notice());
			} elseif ($overlaps > 0) {
				$errors->add('mhmrentiva_booking_refused', self::booked_meanwhile_notice(get_the_title($vehicle_id), $start_ts, $end_ts));
			}
		}
	}

	/**
	 * Why a line of what an add-on sells without a vehicle cannot be sold now;
	 * null when it can. Its resource is asked, under its own lock, for the
	 * places of this line and of the earlier lines that take the same ones:
	 * each may fit alone and not both. The bookings this checkout already made
	 * for the cart are left out, all of them, as the lines are.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 * @param array<string, int>   $places       Slot => places of the lines so far that can be sold; this one's are added.
	 * @return array{message: string, full: bool}|null `full`: no room, the line cannot stay. Otherwise it could not be told.
	 */
	private static function named_line_refusal(array $booking_data, array &$places): ?array
	{
		$resource = BookingResources::for_data($booking_data);
		if ($resource instanceof UnavailableResource || '' === self::line_key($booking_data)) {
			return self::unanswered_line();
		}

		$start_ts = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), (string) ( $booking_data['pickup_time'] ?? '' ));
		$end_ts   = self::parse_datetime_to_timestamp( (string) ( $booking_data['dropoff_date'] ?? '' ), (string) ( $booking_data['dropoff_time'] ?? '' ));
		if (! $start_ts || ! $end_ts || $end_ts <= $start_ts) {
			return array(
				'message' => __('Invalid booking dates. Please try again.', 'mhm-rentiva'),
				'full'    => false,
			);
		}

		$slot      = $resource->slot_key();
		$units     = ( $places[ $slot ] ?? 0 ) + $resource->units();
		$own       = self::bookings_of_this_checkout();
		$conflicts = null;
		// The lock opens a transaction, and would commit one somebody else left
		// open on a page that only shows the cart.
		if (! Locker::isTransactionOpen()) {
			try {
				$conflicts = $resource->lock(static fn(): ?int => $resource->conflicts($start_ts, $end_ts, $units, $own));
			} catch (\RuntimeException $e) {
				if ('mhmrentiva_booking_read_failed' !== $e->getMessage()) {
					throw $e;
				}
			}
		}
		if (0 === $conflicts) {
			$places[ $slot ] = $units;
			return null;
		}

		return is_int($conflicts) && $conflicts > 0
			? array(
				'message' => self::no_room_notice(BookingResources::name_of($resource), $start_ts),
				'full'    => true,
			)
			: array(
				'message' => self::availability_unknown_notice(),
				'full'    => false,
			);
	}

	/**
	 * Why a cart line that pays for a booking without a vehicle cannot stay as
	 * it is; null when it can, and for any other line. Whether what it was made
	 * for still takes place is asked under the lock, before the money is taken
	 * (claim_booking()).
	 *
	 * @return array{message: string, full: bool}|null As named_line_refusal(); `full`: the booking is over, the line cannot stay.
	 */
	private static function named_booking_refusal(int $booking_id): ?array
	{
		if ($booking_id <= 0 || ! BookingResources::is_named_booking($booking_id)) {
			return null;
		}
		if (Status::CANCELLED === get_post_meta($booking_id, '_mhmrentiva_status', true)) {
			return array(
				'message' => self::booking_gone_notice(),
				'full'    => true,
			);
		}

		return BookingResources::for_booking($booking_id) instanceof UnavailableResource ? self::unanswered_line() : null;
	}

	/** @return array{message: string, full: bool} Nobody answers for what the line takes. */
	private static function unanswered_line(): array
	{
		return array(
			'message' => __('Part of your cart can no longer be booked. Remove it to continue, or contact us.', 'mhm-rentiva'),
			'full'    => false,
		);
	}

	/** Not enough places are left on what an add-on sells. A WooCommerce notice is HTML. */
	private static function no_room_notice(string $name, int $start_ts): string
	{
		return sprintf(
			/* translators: 1: what was chosen, e.g. "Airport - City centre", 2: its date and time */
			__('There is not enough room left on "%1$s" (%2$s). Please choose another time, or fewer places.', 'mhm-rentiva'),
			esc_html('' !== $name ? $name : __('Booked service', 'mhm-rentiva')),
			esc_html( (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $start_ts))
		);
	}

	/**
	 * The dates were free when the customer chose them and are not any more.
	 *
	 * @param string $name What was chosen: the vehicle's title (BookingResource::label()).
	 */
	private static function booked_meanwhile_notice(string $name, int $start_ts, int $end_ts): string
	{
		return sprintf(
			/* translators: 1: Vehicle title, 2: Pickup date, 3: Dropoff date */
			__('Sorry, the vehicle "%1$s" is no longer available for the selected dates (%2$s - %3$s). The vehicle may have been booked by another customer. Please select different dates or another vehicle.', 'mhm-rentiva'),
			$name,
			wp_date(get_option('date_format'), $start_ts),
			wp_date(get_option('date_format'), $end_ts)
		);
	}

	/**
	 * Fallback hook handler for woocommerce_thankyou (after payment)
	 * Only creates booking if it wasn't created by the primary hook
	 */
	public static function create_booking_from_order_fallback($order_id): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
		if (! $order) {
			return;
		}

		// Nothing left to book: every rental line already carries its booking. An
		// order-level id alone does not say that (a resumed order's fresh lines).
		// A linked booking is not re-checked here: this is a page view, and
		// handle_order_status_change() asked when the payment landed.
		if (array() === self::pending_booking_snapshots($order)) {
			return;
		}

		// Only attempt to create if order is paid/processing (fallback safety check)
		if (! $order->is_paid() && $order->get_status() !== 'processing') {
			return;
		}

		self::create_booking_from_order($order_id);
	}

	/**
	 * Create booking from booking data array
	 *
	 * @param float|null $line_price What the order line charged for this booking
	 *                               (its `_mhmrentiva_booking_price`); null when unknown.
	 * @param int        $replaces   The unpaid booking this one takes the place of (replaceable_booking()); 0 for none.
	 * @param string     $was        Set to the status that booking had once it is cancelled; '' when it was not touched.
	 * @param int        $made       Set to the new booking's id once it is kept, for a caller that sees a later throw.
	 */
	private static function create_booking_from_data(array $booking_data, int $order_id, bool $halt = false, ?float $line_price = null, int $replaces = 0, string &$was = '', int &$made = 0): ?int
	{
		$was  = '';
		$made = 0;

		$booking_data['payment_type'] = self::snapshot_payment_type($booking_data);
		$booking_data                 = self::with_order_contact($booking_data, $order_id);

		// The cart kept the deposit beside the full charge so the customer could
		// switch back; the booking is paid in full.
		if (self::full_was_chosen_over_deposit($booking_data)) {
			$booking_data = self::as_full_payment($booking_data);
		}

		// A deposit booking must have been charged its deposit. The cart is
		// where a deposit turns into a full payment (reprice_late_deposit_lines());
		// a line that disagrees with its snapshot is refused, never rewritten here.
		if ('deposit' === $booking_data['payment_type'] && null !== $line_price
			&& Money::toMinor($line_price) !== Money::toMinor( (float) ( $booking_data['deposit_amount'] ?? 0 ))) {
			AdvancedLogger::error(
				'Cannot create booking - the order line does not charge the deposit its payment type says',
				array(
					'order_id'       => $order_id,
					'vehicle_id'     => $booking_data['vehicle_id'] ?? 0,
					'line_price'     => $line_price,
					'deposit_amount' => $booking_data['deposit_amount'] ?? null,
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			if ($halt) {
				self::halt_checkout(self::payment_mismatch_notice(), $order_id);
			}
			// After payment nothing can stop: cancel, as for any refused rental.
			$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
			if ($order) {
				$order->update_status('cancelled', __('Booking cancelled: the amount paid does not match the deposit of the booking.', 'mhm-rentiva'));
			}
			return null;
		}

		// Parse dates to timestamps
		$start_ts = self::parse_datetime_to_timestamp($booking_data['pickup_date'], $booking_data['pickup_time']);
		$end_ts   = self::parse_datetime_to_timestamp($booking_data['dropoff_date'], $booking_data['dropoff_time']);

		if (! $start_ts || ! $end_ts || ( BookingResources::is_named($booking_data) && $end_ts <= $start_ts )) {
			AdvancedLogger::error(
				'Invalid dates in booking data',
				array(
					'order_id'     => $order_id,
					'booking_data' => array_intersect_key($booking_data, array_flip(array( 'pickup_date', 'dropoff_date' ))),
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			return null;
		}

		// What the booking takes: its vehicle, or what an add-on sells instead.
		// Nobody answers for it: no lock, no count, no name. Nothing is booked.
		// Nor without the line's key: a retried checkout would take the places again.
		$resource = BookingResources::for_data($booking_data);
		$keyed    = BookingResources::is_named($booking_data);
		$line_key = self::line_key($booking_data);
		if ($resource instanceof UnavailableResource || ( $keyed && '' === $line_key )) {
			AdvancedLogger::error(
				'Cannot create booking - nothing answers for what it takes, or its line has no key',
				array(
					'order_id'   => $order_id,
					'vehicle_id' => $booking_data['vehicle_id'],
					'resource'   => $resource->key(),
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			return null;
		}

		// The last word on a deposit, before payment: the cart was totalled a
		// moment ago, or on a request that does not reprice it. The booking this
		// one replaces answers first, as in the cart
		// (reprice_late_deposit_lines()): its deposit carries its terms over, or
		// is too late whatever the vehicle says now. Any other deposit follows
		// today's rule. Never asked after payment.
		$is_deposit    = 'deposit' === $booking_data['payment_type'];
		$own_answer    = $is_deposit && $replaces > 0 ? self::booking_takes_deposit($replaces) : null;
		$carries_terms = true === $own_answer;
		$may_deposit   = ! $is_deposit || $resource->deposit_allowed($start_ts);
		if ($halt && ! ( $own_answer ?? $may_deposit )) {
			self::refresh_order_review();
			self::halt_checkout(self::deposit_repriced_notice(), $order_id);
		}

		// Last line of defence for a rental of a transfer-only vehicle (the
		// checkout validation normally stops it before payment). Refused before
		// the before-creation hook and the lock: nothing is written, and the
		// order is cancelled the same way a date conflict cancels it below.
		if (self::is_refused_rental($booking_data, (int) $booking_data['vehicle_id'])) {
			AdvancedLogger::error(
				'Cannot create booking - vehicle is not offered for rental',
				array(
					'order_id'   => $order_id,
					'vehicle_id' => $booking_data['vehicle_id'],
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			if ($halt) {
				self::halt_checkout(self::rental_refusal_notice( (int) $booking_data['vehicle_id']), $order_id);
			}
			$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
			if ($order) {
				$order->update_status('cancelled', __('Booking cancelled: Vehicle is not available for rental.', 'mhm-rentiva'));
			}
			return null;
		}

		// A sample, for a visitor: only while the checkout can still stop. A paid
		// order often comes back without a session, where even the administrator
		// who placed it looks like a visitor; refusing there would cancel it.
		if ($halt && \MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses( (int) $booking_data['vehicle_id'])) {
			self::halt_checkout(\MHMRentiva\Admin\Vehicle\Samples\SampleGate::message(), $order_id);
		}

		// Clear cache first so the conflict check below reads fresh data.
		if (class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
			\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($booking_data['vehicle_id']);
		}

		// The payment deadline is counted from the booking's creation, by the
		// payment method of its order.
		$created_at      = time();
		$deadline_order  = ( $order_id > 0 && function_exists('wc_get_order') ) ? wc_get_order($order_id) : false;
		$deadline_method = $deadline_order instanceof \WC_Order ? (string) $deadline_order->get_payment_method() : '';

		// A rental request (pay at pickup). The order says so, not the setting:
		// a paid order can be booked after the setting changed. It is paid whole
		// at pickup, so it has no deposit and leaves no remainder to collect.
		// Only the site's own rentals, and none that charges a deposit: the
		// thank-you fallback books an order that nobody stopped, whatever its
		// lines are.
		$is_request = PayAtPickup::is_request_method($deadline_method)
			&& 'deposit' !== $booking_data['payment_type']
			&& PayAtPickup::can_be_request($booking_data);
		if ($is_request) {
			$booking_data                     = self::as_full_payment($booking_data);
			$booking_data['deposit_amount']   = 0;
			$booking_data['remaining_amount'] = 0;
		}
		// Only the customer's own request knows the customer's address: without
		// $halt somebody else may be the one opening the page.
		$ip_hash = $is_request && $halt ? RequestLimit::visitor_hash() : '';
		// A request waits for the business to answer, not for a payment.
		$deadline_values = $is_request
			? RequestExpiry::values($created_at, $start_ts)
			: \MHMRentiva\Admin\Payment\Core\PaymentDeadline::values($created_at, $deadline_method, $start_ts);

		// Create booking post
		$post_data = array(
			'post_type'   => 'mhmrentiva_booking',
			'post_status' => 'publish',
			'post_title'  => sprintf(
				/* translators: %s: vehicle title */
				__('Booking - %s', 'mhm-rentiva'),
				BookingResources::name_of($resource, __('Booked service', 'mhm-rentiva'))
			),
			'meta_input'  => array(
				'_mhmrentiva_vehicle_id'           => $booking_data['vehicle_id'],
				// ⭐ Standard meta keys (for queries and compatibility)
				'_mhmrentiva_start_date'           => $booking_data['pickup_date'],
				'_mhmrentiva_end_date'             => $booking_data['dropoff_date'],
				'_mhmrentiva_start_ts'             => $start_ts,
				'_mhmrentiva_end_ts'               => $end_ts,
				'_mhmrentiva_start_time'           => $booking_data['pickup_time'],
				'_mhmrentiva_end_time'             => $booking_data['dropoff_time'],
				// ⭐ User-friendly meta keys (pickup/dropoff for clarity)
				'_mhmrentiva_pickup_date'          => $booking_data['pickup_date'],
				'_mhmrentiva_dropoff_date'         => $booking_data['dropoff_date'],
				'_mhmrentiva_pickup_time'          => $booking_data['pickup_time'],
				'_mhmrentiva_dropoff_time'         => $booking_data['dropoff_time'],
				'_mhmrentiva_guests'               => $booking_data['guests'],
				'_mhmrentiva_customer_user_id'     => $booking_data['customer_user_id'],
				'_mhmrentiva_customer_name'        => $booking_data['customer_name'],
				'_mhmrentiva_customer_first_name'  => $booking_data['customer_first_name'],
				'_mhmrentiva_customer_last_name'   => $booking_data['customer_last_name'],
				'_mhmrentiva_customer_email'       => $booking_data['customer_email'],
				'_mhmrentiva_customer_phone'       => $booking_data['customer_phone'],
				'_mhmrentiva_status'               => 'pending',
				'_mhmrentiva_booking_type'         => 'booking_form',
				'_mhmrentiva_created_via'          => 'woocommerce_checkout',
				'_mhmrentiva_woocommerce_order_id' => $order_id,
				'_mhmrentiva_payment_type'         => $booking_data['payment_type'],
				'_mhmrentiva_payment_method'       => $booking_data['payment_method']  ?? '',
				'_mhmrentiva_payment_gateway'      => $booking_data['payment_gateway'] ?? '',
				'_mhmrentiva_payment_status'       => 'pending',
				'_mhmrentiva_deposit_amount'       => $booking_data['deposit_amount'],
				'_mhmrentiva_remaining_amount'     => $booking_data['remaining_amount'],
				'_mhmrentiva_deposit_type'         => $booking_data['deposit_type']    ?? '',
				'_mhmrentiva_payment_display'      => $booking_data['payment_display'],
				'_mhmrentiva_total_price'          => $booking_data['total_price'],
				'_mhmrentiva_rental_days'          => $booking_data['rental_days'],
				'_mhmrentiva_selected_addons'      => $booking_data['selected_addons'],
				'_mhmrentiva_cancellation_policy'  => $booking_data['cancellation_policy'] ?? self::get_default_cancellation_policy(),
				// ⭐ Ensure payment_deadline is always set for auto-cancellation
				// Counted from now, the moment the booking is made, by the
				// order's payment method -- not from the form's cart value,
				// which is older by however long the checkout took.
			) + $deadline_values
				+ ( $is_request ? array( PayAtPickup::META => PayAtPickup::VALUE ) : array() )
				+ ( '' !== $ip_hash ? array( PayAtPickup::IP_META => $ip_hash ) : array() )
				+ ( $keyed ? array( BookingResources::META => $resource->key() ) : array() )
				+ ( '' !== $line_key ? array( BookingResources::LINE_META => $line_key ) : array() )
				+ self::agreement_meta($booking_data),
		);

		// Neutral extension point: fires immediately before the booking record
		// is created, on the REAL live booking-creation path (WooCommerce
		// checkout → woocommerce_checkout_order_processed → this method). The
		// admin-post entry point in Handler::handle() fires the same hook for
		// compatibility, but that path has no live UI trigger — this is the
		// one that actually runs for real customer bookings. The WC order
		// already exists at this point (checkout has completed), but a
		// subscriber that halts the request (e.g. wp_die() for missing GDPR
		// consent) still does so before the booking post itself is written.
		// No-op by default; the add-on's GDPRManager only enforces when GDPR +
		// consent-required are both explicitly enabled by the admin.
		// ⭐ CRITICAL: the conflict check and the INSERT are one atomic critical
		// section. Before 6.0.3 they were two bare statements under autocommit:
		// has_overlap_locked() issued SELECT ... FOR UPDATE without an open
		// transaction, so MySQL released the row lock the instant that statement
		// finished -- well before the INSERT. Two concurrent checkouts could both
		// read "free" and both insert, double-booking one vehicle.
		//
		// Locker::withLock() opens the transaction, takes FOR UPDATE on the
		// vehicle's postmeta rows, runs this callback and COMMITs (ROLLBACK +
		// rethrow on exception). The callback returns false for a date conflict
		// and null for a failed insert, so the caller can tell the two apart
		// after the transaction has closed.
		// Fired OUTSIDE the transaction below. Its contract is only "before the
		// booking record is created", and it must not run inside the critical
		// section: a subscriber that halts the request (Pro's GDPRManager calls
		// wp_die() when consent is missing) would otherwise leave the transaction
		// open while WordPress runs its shutdown actions, so those writes join a
		// transaction that is rolled back on disconnect -- and the vehicle's row
		// lock would be held for the whole of it. Halting here still prevents the
		// booking, because nothing has been written yet.
		do_action('mhmrentiva_before_booking_creation', array(
			'vehicle_id'      => $booking_data['vehicle_id'],
			'pickup_date'     => $booking_data['pickup_date'],
			'pickup_time'     => $booking_data['pickup_time'],
			'dropoff_date'    => $booking_data['dropoff_date'],
			'dropoff_time'    => $booking_data['dropoff_time'],
			'contact_name'    => $booking_data['customer_name']  ?? '',
			'contact_email'   => $booking_data['customer_email'] ?? '',
			'contact_phone'   => $booking_data['customer_phone'] ?? '',
			'selected_addons' => $booking_data['selected_addons'] ?? array(),
			'order_id'        => $order_id,
		));

		$why_not = 'not_locked_or_not_committed';
		$written = 0;
		$create  = static function () use ($resource, $keyed, $line_key, $post_data, $booking_data, $order_id, $start_ts, $end_ts, $created_at, $deadline_method, $deadline_values, $replaces, $carries_terms, $may_deposit, $is_request, &$was, &$why_not, &$written) {
			// Asked again under the lock: a payment that landed meanwhile
			// made that booking one like any other, and its dates refuse.
			$unpaid = $replaces > 0 ? self::unpaid_status($replaces, true) : '';
			if ('' === $unpaid && $carries_terms && ! $may_deposit) {
				$why_not = 'deposit_no_longer_allowed';
				return null;
			}

			// Authoritative conflict check, now genuinely holding the lock. A
			// count that could not be read books nothing (null: the caller's
			// "could not be created" path, not "taken by someone").
			$overlaps = $resource->conflicts($start_ts, $end_ts, $resource->units(), '' !== $unpaid ? array( $replaces ) : array());
			if (null === $overlaps || $overlaps < 0) {
				$why_not = 'availability_unreadable';
				return null;
			}
			if ($overlaps > 0) {
				return false;
			}

			// $wp_error = true. Without it WordPress returns 0 on failure
			// (documented as "the value 0 or WP_Error"), which the
			// is_wp_error() guard below could never catch: the callback
			// returned 0, is_int(0) was true, and the caller -- which only
			// tests truthiness -- silently left the paid WooCommerce order
			// with no booking attached and nothing in the log.
			// The order's values are unslashed; wp_insert_post() unslashes the
			// post fields and update_post_meta() each meta_input value
			// (backslash class).
			$booking_id = wp_insert_post(wp_slash($post_data), true);

			if (is_wp_error($booking_id) || (int) $booking_id <= 0) {
				AdvancedLogger::error(
					'Failed to create booking from order',
					array(
						'order_id' => $order_id,
						'error'    => is_wp_error($booking_id)
							? $booking_id->get_error_message()
							: 'wp_insert_post() returned ' . (int) $booking_id,
					),
					AdvancedLogger::CATEGORY_BOOKING
				);
				$why_not = 'logged';
				return null;
			}

			$booking_id = (int) $booking_id;
			$written    = $booking_id;

			// The booking row now exists, but only inside this transaction, and
			// wp_insert_post() has already populated the object cache with it.
			// If anything below throws, withLock() rolls the row back while the
			// cache keeps serving a post that no longer exists in the database --
			// so drop it on the way out.
			try {
				// Its deposit and remainder are 0: without the mark the booking
				// would read as paid in full. wp_insert_post() does not say
				// whether a meta was written.
				if ($is_request && PayAtPickup::VALUE !== self::read_booking_meta($booking_id, PayAtPickup::META)) {
					throw new \RuntimeException('mhmrentiva_booking_write_failed');
				}
				// Without its key the booking would take nothing, and every
				// later question about it would be refused.
				if ($keyed && self::read_booking_meta($booking_id, BookingResources::META) !== $resource->key()) {
					throw new \RuntimeException('mhmrentiva_booking_write_failed');
				}
				// Without the line's, a retried checkout would not know it and
				// would take the places again.
				if ($keyed && self::read_booking_meta($booking_id, BookingResources::LINE_META) !== $line_key) {
					throw new \RuntimeException('mhmrentiva_booking_write_failed');
				}

				// ⭐ Ensure payment_deadline is set (meta_input may not always work)
				// Double-check and set payment_deadline if missing
				$payment_deadline = get_post_meta($booking_id, '_mhmrentiva_payment_deadline', true);
				if (empty($payment_deadline)) {
					if ($is_request) {
						RequestExpiry::write($booking_id, $created_at);
						$deadline = $deadline_values['_mhmrentiva_payment_deadline'];
					} else {
						$deadline = \MHMRentiva\Admin\Payment\Core\PaymentDeadline::write($booking_id, $created_at, $deadline_method, $start_ts);
					}
					AdvancedLogger::info(
						'Payment deadline was missing for booking, set automatically',
						array(
							'booking_id' => $booking_id,
							'deadline'   => $deadline,
						),
						AdvancedLogger::CATEGORY_BOOKING
					);
				}

				// The remainder terms the booking is made under, in the same
				// transaction as the booking itself.
				if ('' !== $unpaid && $carries_terms) {
					\MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::carry_over($replaces, $booking_id);
				} elseif (! $is_request && (int) $booking_data['vehicle_id'] > 0) {
					\MHMRentiva\Admin\Payment\Remaining\RemainingFreeze::apply($booking_id, (int) $booking_data['vehicle_id'], self::is_transfer_booking($booking_data));
				}

				// Add booking history note
				if (class_exists('MHMRentiva\Admin\Booking\Meta\BookingMeta')) {
					\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
						$booking_id,
						__('Booking created from WooCommerce order', 'mhm-rentiva'),
						'system'
					);
				}

				$resource->attach($booking_id);

				// Last, so that both hold or neither: a write that does not
				// hold throws, and the new booking rolls back with it.
				if ('' !== $unpaid) {
					self::write_booking_meta_or_roll_back($replaces, '_mhmrentiva_status', Status::CANCELLED, $unpaid);
					$was = $unpaid;
				}
			} catch (\Throwable $e) {
				clean_post_cache($booking_id);
				throw $e;
			}

			return $booking_id;
		};

		try {
			$creation_result = $resource->lock($create);
		} catch (\RuntimeException $e) {
			// The booking this one replaces could not be read or written:
			// nothing was kept, and the caller says it could not be created.
			if (! in_array($e->getMessage(), array( 'mhmrentiva_booking_read_failed', 'mhmrentiva_booking_write_failed' ), true)) {
				throw $e;
			}
			$creation_result = null;
			$why_not         = $e->getMessage();
		} finally {
			if ($replaces > 0) {
				wp_cache_delete($replaces, 'post_meta');
			}
		}
		if (is_int($creation_result)) {
			$made = $creation_result;
		} else {
			$was = '';
			if ($written > 0) {
				// A COMMIT that failed kept nothing, but the cache has it.
				clean_post_cache($written);
			}
		}

		// The transaction has ended: the booking's remainder events, if it was
		// kept (RemainingFreeze::apply()).
		\MHMRentiva\Admin\Payment\Remaining\RemainingSchedule::flush_after_commit();

		// Date conflict: log and cancel the order OUTSIDE the transaction, so a
		// WooCommerce write cannot be rolled back with the booking guard and does
		// not hold the vehicle's row lock while it runs.
		if (false === $creation_result) {
			AdvancedLogger::error(
				'Cannot create booking - vehicle already booked for selected dates',
				array(
					'order_id'   => $order_id,
					'vehicle_id' => $booking_data['vehicle_id'],
				),
				AdvancedLogger::CATEGORY_BOOKING
			);
			if ($halt) {
				self::halt_checkout($keyed ? self::no_room_notice(BookingResources::name_of($resource), $start_ts) : self::booked_meanwhile_notice(BookingResources::name_of($resource), $start_ts, $end_ts), $order_id);
			}
			// ⚠️ Cancel the WooCommerce order if booking cannot be created
			$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
			if ($order) {
				$order->update_status('cancelled', __('Booking cancelled: Vehicle already booked for selected dates.', 'mhm-rentiva'));
			}
			return null;
		}

		if (! is_int($creation_result)) {
			// Neither taken nor made: the customer is asked to try again, and
			// only this says why.
			if ('logged' !== $why_not) {
				AdvancedLogger::error(
					'Cannot create booking - nothing was kept',
					array(
						'order_id'   => $order_id,
						'vehicle_id' => $booking_data['vehicle_id'],
						'resource'   => $resource->key(),
						'reason'     => $why_not,
					),
					AdvancedLogger::CATEGORY_BOOKING
				);
			}
			return null;
		}

		// Paid: never refused for the duration rule. A rule that rose after the
		// checkout validated it, or could not be read, is a note for staff.
		self::note_rule_change($creation_result, $booking_data, $start_ts, $end_ts);

		return $creation_result;
	}

	/**
	 * Handle order status changes
	 */
	public static function handle_order_status_change($order_id, $old_status, $new_status, $order)
	{
		$items = $order->get_items();

		// One payment-history scope per booking on the order,
		// all opened BEFORE the loop and closed after it: handling one booking
		// can run another order's hook (Status::update_status ->
		// sync_completed_to_wc) that changes a booking this loop has not
		// reached yet; with its scope already open, that change and this
		// loop's later one make one row, not two.
		$scopes = array();
		try {
			foreach ($items as $item) {
				$booking_id = (int) $item->get_meta('_mhmrentiva_booking_id');
				if ($booking_id && ! isset($scopes[ $booking_id ])) {
					$scopes[ $booking_id ] = PaymentView::begin($booking_id);
				}
			}

			// An order entering or leaving the cancelled status is read
			// afresh: a later cancellation is a new candidate and a new note.
			$entering = 'cancelled' === $new_status && 'cancelled' !== $old_status;
			$leaving  = 'cancelled' === $old_status && 'cancelled' !== $new_status;
			if (( $entering || $leaving ) && array() !== $scopes && $order instanceof \WC_Order) {
				CancelledOrderRefundReview::forget_marks($order);
			}

			$apply = static function () use ($items, $order_id, $old_status, $new_status, $order): void {
				foreach ($items as $item) {
					$booking_id = (int) $item->get_meta('_mhmrentiva_booking_id');

					if ($booking_id) {
						self::apply_order_status_to_booking($booking_id, $order_id, $old_status, $new_status, $order);
					}
				}
			};
			if ($order instanceof \WC_Order) {
				RequestOrder::following($order, (string) $new_status, $apply);
			} else {
				$apply();
			}

			if ('cancelled' === $new_status && array() !== $scopes && $order instanceof \WC_Order) {
				CancelledOrderRefundReview::mark_if_settled($order);
			}
		} finally {
			foreach ($scopes as $scope) {
				PaymentView::end($scope);
			}
		}
	}

	/** What reopen_payment() found: the booking waits for its payment, in the pair the auto-cancel sweep selects. */
	private const PAYMENT_AWAITED = 'awaited';

	/** The payment is open again on a rental that keeps its status. */
	private const PAYMENT_REOPENED = 'reopened';

	/** As reopened, for a booking whose resource was called off. */
	private const PAYMENT_CALLED_OFF = 'called_off';

	/** The payment on the booking is not this order's: nothing was written. */
	private const PAYMENT_NOT_OURS = 'not_ours';

	/** Cancelled, refunded or no-show: nothing was written. */
	private const PAYMENT_CLOSED = 'closed';

	/** Could not be read or written: nothing was written. */
	private const PAYMENT_UNKNOWN = 'unknown';

	/**
	 * The booking's own order failed or went on hold: its payment is open
	 * again, and a confirmed booking waits for it. A rental under way or ended
	 * keeps its status.
	 *
	 * A payment recorded on the booking while this order never held money was
	 * taken another way (by hand, on the booking screen): the order says
	 * nothing about it. An order that was paid keeps its paid date, so its
	 * failure does reopen the debt.
	 *
	 * Read and written under the vehicle's lock: a cancellation that lands in
	 * between stands. The notification hooks run after COMMIT.
	 *
	 * A booking made for something that was called off does not wait for a
	 * payment: the debt is open again, its status stays.
	 *
	 * @param mixed $order The order whose status changed.
	 * @return string One of the PAYMENT_* answers.
	 */
	private static function reopen_payment(int $booking_id, $order): string
	{
		wp_cache_delete($booking_id, 'post_meta');
		$was_paid = $order instanceof \WC_Order && null !== $order->get_date_paid();
		$named    = BookingResources::is_named_booking($booking_id);
		$decide   = static function (?BookingResource $resource = null) use ($booking_id, $named, $was_paid): array {
			$state = $named && null !== $resource ? BookingResources::state($resource, $booking_id) : BookingResource::HOLDS;
			if (BookingResource::UNKNOWN === $state) {
				return array( self::PAYMENT_UNKNOWN );
			}
			$from = self::read_booking_meta($booking_id, '_mhmrentiva_status');
			if (in_array($from, array( Status::CANCELLED, Status::REFUNDED, Status::NO_SHOW ), true)) {
				return array( self::PAYMENT_CLOSED, $from );
			}
			if (! $was_paid && in_array(self::read_booking_meta($booking_id, '_mhmrentiva_payment_status'), array( 'paid', 'partially_refunded', 'refunded' ), true)) {
				return array( self::PAYMENT_NOT_OURS, $from );
			}

			self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_payment_status', 'pending');
			if (BookingResource::GONE === $state) {
				return array( self::PAYMENT_CALLED_OFF, $from );
			}
			if (Status::CONFIRMED === $from) {
				self::write_booking_meta_or_roll_back($booking_id, '_mhmrentiva_status', Status::PENDING, $from);
			}

			return array( in_array($from, array( Status::IN_PROGRESS, Status::COMPLETED ), true) ? self::PAYMENT_REOPENED : self::PAYMENT_AWAITED, $from );
		};

		list($vehicle_id) = self::booking_window($booking_id);
		try {
			// Without a vehicle or window there is nothing to lock.
			$outcome = $vehicle_id > 0 || $named ? self::decide_under_lock($booking_id, $decide) : $decide();
		} catch (\RuntimeException $e) {
			$outcome = array( self::PAYMENT_UNKNOWN );
		}

		$from = (string) ( $outcome[1] ?? '' );
		if ('' === $from && ! in_array($outcome[0], array( self::PAYMENT_AWAITED, self::PAYMENT_NOT_OURS ), true)) {
			AdvancedLogger::error(
				'The payment of a booking could not be reopened after its order failed or went on hold',
				array(
					'booking_id' => $booking_id,
					'order_id'   => $order instanceof \WC_Order ? (int) $order->get_id() : 0,
					'reason'     => $outcome[0],
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);
			return self::PAYMENT_UNKNOWN;
		}

		if (self::PAYMENT_AWAITED === $outcome[0] && Status::CONFIRMED === $from) {
			if ($vehicle_id > 0 && class_exists('MHMRentiva\Admin\Booking\Helpers\Cache')) {
				\MHMRentiva\Admin\Booking\Helpers\Cache::invalidateVehicle($vehicle_id);
			}
			do_action('mhmrentiva_booking_status_changed', $booking_id, $from, Status::PENDING);
		}

		return (string) $outcome[0];
	}

	/**
	 * One booking of handle_order_status_change(): its order-status work,
	 * unchanged, moved here so that the caller's payment scope closes on
	 * every exit (each former `continue` is a `return`).
	 *
	 * @param int|string $order_id
	 * @param string     $old_status
	 * @param string     $new_status
	 * @param \WC_Order  $order
	 */
	private static function apply_order_status_to_booking(int $booking_id, $order_id, $old_status, $new_status, $order): void
	{
		// Paid at pickup: the order says little about the rental.
		if ($order instanceof \WC_Order && PayAtPickup::is_marked($booking_id)
			&& RequestOrder::follow($booking_id, $order, (string) $old_status, (string) $new_status)) {
			return;
		}

		// Money landed (a gateway's late callback, an operator marking the
		// order paid): a booking that lost its dates is not revived over
		// someone else's. Paid: confirm_paid_booking() decides and writes
		// under the vehicle's lock. On hold: only a revivable booking is
		// asked (a refunded or no-show one keeps the old, silent answer).
		// The operator is told; the money is theirs to return.
		$is_remaining = self::is_remaining_order($order);
		if (in_array($new_status, array( 'processing', 'completed' ), true)) {
			// Same rule as the deposit screen, and for the same reason:
			// a date-only comparison completes a booking at midnight on
			// the drop-off day, hours before the car is back.
			$target  = 'completed' === $new_status && \MHMRentiva\Admin\Booking\Helpers\Util::rental_has_ended($booking_id) ? Status::COMPLETED : Status::CONFIRMED;
			$refusal = self::confirm_paid_booking($booking_id, $is_remaining, $target, $order instanceof \WC_Order ? $order : null, (string) $old_status);
			if (self::UNLOCKED_NOT_HELD === $refusal) {
				// An unlocked write did not hold: the note says what the
				// booking holds now. Only a paid mark that held reaches the
				// mapping below, which may clear the remaining balance.
				$outcome                = self::$unlocked_outcome;
				self::$unlocked_outcome = array();
				self::report_unclaimed_payment($order, $booking_id, '', (string) $new_status, 'unlocked_write', $outcome);
				if ('paid' !== ( $outcome['payment'] ?? null )) {
					return;
				}
			} elseif (null !== $refusal) {
				self::report_unclaimed_payment($order, $booking_id, $refusal, (string) $new_status);
				return;
			}
		} elseif ('on-hold' === $new_status && in_array( (string) get_post_meta($booking_id, '_mhmrentiva_status', true), self::REVIVABLE, true)) {
			$revived = array();
			$refusal = self::claim_booking($booking_id, $is_remaining, $revived, $order instanceof \WC_Order ? $order : null);
			if ('' !== $refusal) {
				self::report_unclaimed_payment($order, $booking_id, $refusal, 'on-hold');
				return;
			}
			self::announce_revivals($revived);
		}

		// A cancelled order reopened: if the booking lives again while its
		// refund review is still open, say so (the review is left alone).
		if ('cancelled' === $old_status
			&& in_array($new_status, array( 'processing', 'completed', 'on-hold' ), true)
			&& $order instanceof \WC_Order
		) {
			wp_cache_delete($booking_id, 'post_meta');
			if (Status::CANCELLED !== Status::get($booking_id)
				&& \MHMRentiva\Admin\Payment\Core\RefundStatus::NEEDS_REVIEW === \MHMRentiva\Admin\Payment\Core\RefundStatus::get($booking_id)
			) {
				CancelledOrderRefundReview::note_reopened($booking_id, $order);
			}
		}

		// Status Mapping Logic
		switch ($new_status) {
			case 'completed':
				// WC order completed - the booking is paid and confirmed, or
				// completed once the rental has ended: written above, under
				// the lock (confirm_paid_booking()).
				// Clear the remaining balance only when THIS order is the one
				// that settles it. Until 6.1.0 the branch looked only at the
				// booking's payment_type, so completing the FIRST (deposit)
				// order wiped a debt the customer had never paid -- and
				// sync_completed_to_wc() drives the original order to completed
				// itself, so the plugin could trigger it with nobody touching
				// the order. The processing branch below has always carried
				// this ownership check; this is the same rule, same key.
				if ($is_remaining) {
					self::settle_remaining_from_order($booking_id, $order, (string) $old_status);
				}
				break;

			case 'processing':
				// Payment confirmed - paid and confirmed above, under the lock
				// (confirm_paid_booking()). Full payment: nothing is left to
				// pay. The remaining payment's own order settles the balance
				// only when it was paid against it.
				if ($is_remaining) {
					self::settle_remaining_from_order($booking_id, $order, (string) $old_status);
				} elseif (get_post_meta($booking_id, '_mhmrentiva_payment_type', true) === 'full') {
					update_post_meta($booking_id, '_mhmrentiva_remaining_amount', 0);
				}
				break;

			case 'on-hold':
				// Payment pending (Bank transfer etc.)
				// Same ownership rule the completed and processing branches
				// carry, and for the same reason: a REMAINING order going
				// on-hold says nothing about a deposit the customer already
				// paid. Without this, choosing bank transfer for the
				// remainder demoted the booking to pending/pending --
				// precisely the pair AutoCancel sweep #1 selects, so the
				// plugin cancelled a healthy booking and its paid deposit
				// order along with it.
				if ($order->get_meta('_mhmrentiva_is_remaining_payment') === '1'
					&& get_post_meta($booking_id, '_mhmrentiva_payment_status', true) === 'paid') {
					break;
				}

				if (self::PAYMENT_CALLED_OFF === self::reopen_payment($booking_id, $order)) {
					self::report_unclaimed_payment($order, $booking_id, self::booking_gone_notice(), 'on-hold');
				}
				break;

			case 'cancelled':
			case 'failed':
				// A remaining-payment order is the collection instrument for
				// the balance, never the booking itself. Its failure
				// or cancellation used to cancel the whole booking when no
				// other WooCommerce payment existed -- a manual booking whose
				// link was sent before anything was collected lost its dates to
				// one declined card. It takes the sibling branch below instead:
				// the booking stays, a human is told.
				$has_paid_sibling = self::has_paid_sibling_order( $booking_id, (int) $order_id );
				if ( $is_remaining || $has_paid_sibling ) {
					// A sibling order still holds paid money. Cancelling
					// the collection instrument is not cancelling the
					// debt: the balance stays, the dead order id is
					// cleared so the operator can issue a new payment
					// link, and a human is told.
					//
					// Only the remaining-order pointer is ever cleared
					// here, never _mhmrentiva_woocommerce_order_id: if
					// the DEPOSIT order is the one dying, deleting the
					// primary key would discard the only reference to
					// the (still paid) deposit order -- data loss, and
					// worse than the stale pointer this leaves instead.
					//
					// And the pointer goes only when the order is CANCELLED and
					// NEVER PAID. A failed order is
					// retried on the same order, so it stays the link (the
					// booking's own failed order, below, keeps its booking too). A paid
					// order that is later cancelled still holds the money --
					// cancelled is not a refund, and WooCommerce keeps its
					// date_paid -- and the pointer is how PaymentState::orders()
					// and the refund service find it; clearing it would move
					// that money to the offline channel and its refund off the
					// gateway.
					$dead_link = 'cancelled' === $new_status
						&& null === $order->get_date_paid()
						&& (int) get_post_meta( $booking_id, '_mhmrentiva_remaining_order_id', true ) === (int) $order_id;
					if ( $dead_link ) {
						delete_post_meta( $booking_id, '_mhmrentiva_remaining_order_id' );
					}

					if ( $is_remaining && 'cancelled' === $new_status && null !== $order->get_date_paid() ) {
						self::log_paid_remaining_order_cancelled( (int) $order_id, $booking_id );
						// Recorded per booking so the hourly check does not
						// write the same line again for this cancellation.
						CancelledOrderRefundReview::add_noted( $order, $booking_id );
					}

					// The e-mail and its failure log say "a sibling order still
					// holds paid money". A remaining order with no such sibling
					// (nothing collected yet) says what did happen, on the order
					// itself, instead.
					if ( ! $has_paid_sibling ) {
						$order->add_order_note( __( 'The booking was kept: a remaining-payment order that fails or is cancelled does not cancel its booking. Send the customer a new payment link if one is needed.', 'mhm-rentiva' ) );
						break;
					}

					// The bool is load-bearing, same reasons as
					// AutoCancel.php's cancel_booking_with_orders():
					// send_*_email() returns false without throwing
					// when admin_email does not validate
					// (NotificationHelper.php:64-66) and when
					// wp_mail() fails, and src/ registers no
					// wp_mail_failed listener. Discarding it here is
					// worse than that site: there the booking lands in
					// a visible needs_review state, but here the
					// remaining-order pointer is already deleted and
					// the booking looks perfectly healthy -- silently
					// dropping the e-mail leaves nothing else for
					// anyone to find.
					$helper_exists = class_exists( '\MHMRentiva\Helpers\NotificationHelper' );
					$notified      = $helper_exists
						&& \MHMRentiva\Helpers\NotificationHelper::send_order_cancelled_on_live_booking_email( $booking_id, (int) $order_id );

					if ( ! $notified ) {
						// Was error() + add(), the
						// same pair and same reasons as AutoCancel.php's
						// lock-refusal/notify-failure branches; one call
						// now covers both.
						//
						// The reason used to read
						// 'notification_failed' even when
						// $helper_exists was false -- practically
						// unreachable (NotificationHelper ships in the
						// Lite manifest), but the exact class item 2
						// exists for: a reason this branch cannot
						// actually know is wrong to state as fact.
						AdvancedLogger::error_linked(
							sprintf(
								/* translators: 1: the WooCommerce order id that was cancelled/failed, 2: the booking id it belongs to. */
								__( 'Order #%1$d was cancelled/failed on booking #%2$d while a sibling order still holds paid money, but the notification e-mail could not be sent -- no one has been told a new payment link may be needed.', 'mhm-rentiva' ),
								(int) $order_id,
								$booking_id
							),
							$booking_id,
							array(
								'order_id' => (int) $order_id,
								'surface'  => 'wc_status_change',
								'reason'   => $helper_exists ? 'notification_failed' : 'helper_missing',
							),
							AdvancedLogger::CATEGORY_SYSTEM
						);
					}

					break;
				}

				// The booking's own order: a declined card is not a cancellation.
				// The customer pays again on the same order (WooCommerce's "Pay"
				// link on a failed order); the booking waits for that payment as
				// it does for a bank transfer, in the pending/pending pair the
				// auto-cancel sweep selects, so the dates are released if no
				// payment comes by the payment deadline. Cancelling here used to
				// cancel the order with the booking: the Pay link led to a dead
				// order and the failed-order e-mail went out twice.
				if ('failed' === $new_status) {
					// A booking that let go of its dates does not take them
					// again because a payment failed: they may be someone
					// else's, or those of the order placed instead
					// (replaceable_booking()). Paying asks for them
					// (claim_before_pay()).
					$answer = self::reopen_payment($booking_id, $order);
					if (self::PAYMENT_AWAITED === $answer) {
						$order->add_order_note(__('The payment failed. The booking waits for payment: the customer can pay again on this order. If no payment comes in time, the booking is cancelled automatically.', 'mhm-rentiva'));
					} elseif (self::PAYMENT_CLOSED !== $answer) {
						$order->add_order_note(
							sprintf(
								/* translators: 1: booking id, 2: the booking status it keeps. */
								__('The payment failed. Booking #%1$d keeps its status (%2$s). Check whether a payment is still due.', 'mhm-rentiva'),
								$booking_id,
								Status::get_label(Status::get($booking_id))
							)
						);
					}
					break;
				}

				if (! $order instanceof \WC_Order || ! SharedUnpaidOrder::outlives_its_order($booking_id, $order)) {
					Status::update_status($booking_id, 'cancelled', get_current_user_id());
				}
				// Not tied to whether the status change above held (a
				// completed booking refuses it): money the booking still
				// holds must be visible either way.
				if ($order instanceof \WC_Order) {
					CancelledOrderRefundReview::on_booking_order_cancelled($booking_id, $order);
				}
				break;

			case 'refunded':
				// This switch operates per ORDER, but WooCommerce flips an
				// order's own status to 'refunded' the moment THAT order is
				// fully drained -- not when the booking is. A deposit
				// booking's smaller leg routinely hits zero long before the
				// larger one does, and this handler runs BEFORE
				// handle_order_refunded(): wc_create_refund() changes the
				// order's own status (WC 11.0.1 wc-order-functions.php :731)
				// before it fires woocommerce_refund_created (:742).
				// Blindly mirroring the per-order flip here is the exact
				// terminal mid-walk defect already removed from that hook,
				// one hop earlier -- so this asks PaymentState the same
				// booking-level question before touching the booking.
				//
				// _mhmrentiva_payment_status is left untouched here on
				// purpose. handle_order_refunded() runs immediately after
				// this (same wc_create_refund() call) and is that meta's
				// single writer for a refund event; writing a value here
				// that gets overwritten a moment later is a second writer
				// under a new name -- and a wrong one, during the not-fully-
				// refunded case, is live for however long that gap is.
				if (PaymentState::forBooking($booking_id)->isOwnFullyRefunded()) {
					self::settle_fully_refunded_rental($booking_id);
				}
				break;
		}

		// Add log
		$logs   = get_post_meta($booking_id, '_mhmrentiva_booking_logs', true) ?: array();
		$logs[] = array(
			'action'    => 'wc_status_change',
			'timestamp' => current_time('mysql'),
			'user_id'   => 0, // System
			'data'      => array(
				'order_id'   => $order_id,
				'old_status' => $old_status,
				'new_status' => $new_status,
			),
		);
		// Rewritten whole; slashed so older rows keep their backslashes.
		update_post_meta($booking_id, '_mhmrentiva_booking_logs', wp_slash($logs));
	}

	/**
	 * The remaining amount a payment-type switch leaves on a booking.
	 *
	 * "Full" clears it, except on a booking whose remainder is collected
	 * online: its debt is cleared by paid orders alone, so the switch leaves
	 * the total less what the orders already hold. Subtracting the paid orders is
	 * defensive: may_retype_booking() already refuses a booking that has an order.
	 */
	private static function remaining_after_retype(int $booking_id, string $payment_type, float $total_price, float $deposit_amount): float
	{
		if ('full' !== $payment_type) {
			return max(0.0, round($total_price - $deposit_amount, 2));
		}

		if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE !== \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id)) {
			return 0.0;
		}

		// At the debt's own precision, not the visitor's: a shopper shown prices
		// without decimals would otherwise store 201 for 200.50.
		return RemainingPaymentHandler::online_due_minor($booking_id) / ( 10 ** RemainingPaymentHandler::debt_decimals() );
	}

	/**
	 * May the checkout's payment-type switch rewrite this booking's payment
	 * type and remaining amount? Only while nothing has been collected on it:
	 * no paid WooCommerce order, and a payment status that is still
	 * waiting for one.
	 */
	public static function may_retype_booking(int $booking_id): bool
	{
		if (\MHMRentiva\Admin\Payment\Core\PaymentState::forBooking($booking_id)->orders() !== array()) {
			return false;
		}

		return in_array( (string) get_post_meta($booking_id, '_mhmrentiva_payment_status', true), array( 'pending', 'unpaid', '' ), true);
	}

	/** The answer of request_started(), once asked. */
	private static ?int $request_started = null;

	/**
	 * When this request started (Unix seconds): a date_paid older than this
	 * was written by an earlier request.
	 *
	 * Asked once and remembered: code that replaces $_SERVER later in the
	 * request must not move the start, and "now" is not a start -- a payment
	 * taken a second ago in this very request would read as an earlier one.
	 * Without REQUEST_TIME, WordPress's own load timer; the current time last.
	 */
	private static function request_started(): int
	{
		if (null === self::$request_started) {
			if (isset($_SERVER['REQUEST_TIME'])) {
				self::$request_started = (int) $_SERVER['REQUEST_TIME'];
			} elseif (isset($GLOBALS['timestart']) && is_numeric($GLOBALS['timestart'])) {
				self::$request_started = (int) $GLOBALS['timestart'];
			} else {
				self::$request_started = time();
			}
		}

		return self::$request_started;
	}

	/**
	 * A paid remaining-payment order settles the balance only when it was paid
	 * against it.
	 *
	 * Previously both paid branches zeroed the remaining amount whatever it had
	 * been paid against: an amount that moved after the customer started paying,
	 * or a balance the operator had already settled by hand, was silently
	 * written off or silently collected twice. Now:
	 *
	 *  - Applied already (the order carries `_mhmrentiva_remaining_applied`):
	 *    nothing to do. This is the only proof that the order's payment reached
	 *    the booking: a paid previous status is not, because the handler can
	 *    leave early on a failed read and the next transition must retry.
	 *  - An order from before the amount stamp (built by 6.3 or earlier) goes
	 *    through the same rule, judged by its total (amount_verdict()). It used
	 *    to clear the balance on every paid transition, whatever it was paid
	 *    against and whether or not it was still the link, so a debt added
	 *    after its payment was written off when it moved on. A tax difference
	 *    now flags it for a human instead: a false alarm is the safe failure.
	 *  - Found not to fit already (`_mhmrentiva_remaining_mismatch`): decided
	 *    once, by a human; a later transition neither clears a balance they
	 *    corrected nor flags it again.
	 *  - Paid earlier without any mark -- a previous paid status, or a
	 *    date_paid (WooCommerce's) written by an earlier request: an order the
	 *    old code already applied, or one this method never reached. Nothing
	 *    left to pay → nothing to do. Something owed now → flagged for a human
	 *    (`paid_before`), never cleared, even when the new debt equals what the
	 *    order asked: the order brings no new money. Unless the retry mark
	 *    (`_mhmrentiva_remaining_retry`) says its own first settle could not
	 *    read the balance, or read back a clear that did not hold: then it was
	 *    never judged, and is judged now.
	 *  - Otherwise the shared rule, for the booking's link only: the order asks
	 *    for exactly what is owed now → cleared and marked applied. Any other
	 *    order, or any other amount → the balance is left as it is, the order is
	 *    marked, and the booking is flagged for a human, with an order note and
	 *    a linked log entry.
	 *
	 * The booking's amount is read from the database, not the object cache,
	 * under the booking's lock (BookingMutex): a cancellation and this
	 * settlement decide one after the other, never across each other. When the
	 * lock cannot be had the payment is not judged now: the booking is marked
	 * and the settlement runs again a minute later (settle_later()).
	 *
	 * @return bool Whether the payment was judged: applied, flagged for a human,
	 *              or found to need nothing. False when it has to be tried
	 *              again -- the lock was busy, the booking could not be read,
	 *              or the cleared balance did not hold.
	 */
	private static function settle_remaining_from_order(int $booking_id, \WC_Order $order, string $old_status): bool
	{
		if ('' !== (string) $order->get_meta('_mhmrentiva_remaining_applied', true)) {
			return true;
		}
		// A payment already found not to fit is decided once, by a human: a
		// later transition (processing -> completed) must not clear a balance
		// the operator has corrected since, nor flag it again.
		if ('' !== (string) $order->get_meta('_mhmrentiva_remaining_mismatch', true)) {
			return true;
		}

		try {
			return (bool) \MHMRentiva\Admin\Booking\Helpers\BookingMutex::run(
				$booking_id,
				static function () use ($booking_id, $order, $old_status): bool {
					return self::settle_remaining_under_lock($booking_id, $order, $old_status);
				},
				\MHMRentiva\Admin\Booking\Helpers\BookingMutex::waitSeconds($booking_id)
			);
		} catch (\MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy $e) {
			// Never out of here: this runs inside WooCommerce's order-status
			// hook, and an exception would stop every listener after it.
			self::settle_later($booking_id, $order, $old_status);

			return false;
		}
	}

	/**
	 * Did this status change bring the order's money -- as opposed to an order
	 * paid and judged earlier that merely moves on (processing to completed)
	 * after its booking was cancelled? An order already applied, found not to
	 * fit, or paid before this change is not a late payment; one whose own
	 * first settlement never judged it is.
	 */
	private static function is_late_payment(\WC_Order $order, string $old_status): bool
	{
		if (null === $order->get_date_paid()
			|| '' !== (string) $order->get_meta('_mhmrentiva_remaining_applied', true)
			|| '' !== (string) $order->get_meta('_mhmrentiva_remaining_mismatch', true)
		) {
			return false;
		}

		return '' !== (string) $order->get_meta('_mhmrentiva_remaining_retry', true)
			|| ! self::remaining_paid_earlier($order, $old_status);
	}

	/**
	 * Late payments are parked for bookings whose remainder is collected
	 * online. One collected at pickup keeps what it always got: the refusal
	 * and the note on the order.
	 */
	private static function parks_late_payments(int $booking_id): bool
	{
		return \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking($booking_id);
	}

	/**
	 * A remaining payment arrived on a cancelled booking: park it for the site
	 * (LatePayment::park()) -- the booking remembers the order, the customer
	 * is told once, nothing is applied and nothing is reopened.
	 *
	 * @return bool False only when a late payment should have been parked and
	 *              is not on record: the caller keeps it retryable
	 *              (settle_later()). True when it was parked, was on record
	 *              already, or is not a late payment to park at all.
	 */
	private static function park_late_payment(int $booking_id, \WC_Order $order, string $old_status): bool
	{
		if (! self::parks_late_payments($booking_id) || ! self::is_late_payment($order, $old_status)) {
			return true;
		}

		return \MHMRentiva\Admin\Payment\Remaining\LatePayment::park($booking_id, $order)
			|| \MHMRentiva\Admin\Payment\Remaining\LatePayment::is_recorded($order);
	}

	/** Seconds until a remaining payment the booking's lock kept waiting is settled again. */
	private const SETTLE_RETRY_DELAY = 60;

	/**
	 * How many times in a row a remaining payment is tried again by itself.
	 * After that nothing more is scheduled: the booking keeps its mark, and a
	 * note on the booking and on the order says a person has to look.
	 */
	public const SETTLE_RETRY_CAP = 10;

	/**
	 * Was this order paid before the status change being handled? See
	 * settle_remaining_under_lock().
	 */
	private static function remaining_paid_earlier(\WC_Order $order, string $old_status): bool
	{
		$paid_at = $order->get_date_paid();

		return in_array($old_status, array( 'processing', 'completed' ), true)
			|| ( null !== $paid_at && $paid_at->getTimestamp() < self::request_started() )
			// A clear this order wrote that could not be read back: it may
			// have held, so the order is treated as applied until a human
			// looks, in this request too.
			|| '' !== (string) $order->get_meta('_mhmrentiva_remaining_unverified', true);
	}

	/**
	 * The booking's lock was busy when a remaining payment arrived: nothing was
	 * judged. The booking is marked with the order (`_mhmrentiva_remaining_retry`)
	 * and one event (`mhmrentiva_remaining_settle_retry`: booking id, order id)
	 * settles it a minute from now.
	 *
	 * The order is marked as never judged, as after a failed read, and on the
	 * same condition (its first payment only): the retry runs in a later
	 * request, where the payment would otherwise read as one taken earlier and
	 * be flagged instead of applied.
	 *
	 * The order's mark counts the attempts made in a row. Past
	 * SETTLE_RETRY_CAP no further event is scheduled: the booking keeps its
	 * mark (the daily sweep and a person can still find the payment), and the
	 * booking and the order each get one note saying so.
	 */
	private static function settle_later(int $booking_id, \WC_Order $order, string $old_status): void
	{
		$order_id = (int) $order->get_id();

		$attempts = (int) $order->get_meta('_mhmrentiva_remaining_retry', true);
		if ($attempts > 0 || ! self::remaining_paid_earlier($order, $old_status)) {
			++$attempts;
			$order->update_meta_data('_mhmrentiva_remaining_retry', (string) $attempts);
			$order->save_meta_data();
		}
		update_post_meta($booking_id, '_mhmrentiva_remaining_retry', $order_id);

		if ($attempts > self::SETTLE_RETRY_CAP) {
			// Said once, when the cap is passed; a later attempt adds nothing.
			if (self::SETTLE_RETRY_CAP + 1 === $attempts) {
				$message = sprintf(
					/* translators: 1: the WooCommerce order id, 2: number of attempts. */
					__('The payment of order #%1$d could not be dealt with in %2$d attempts; from now on it is retried only once a day. Check the order in WooCommerce: refund it, or correct the booking by hand.', 'mhm-rentiva'),
					$order_id,
					self::SETTLE_RETRY_CAP
				);
				$order->add_order_note($message);
				\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note($booking_id, $message, 'payment_update');
				AdvancedLogger::error_linked(
					$message,
					$booking_id,
					array(
						'order_id' => $order_id,
						'surface'  => 'wc_status_change',
						'reason'   => 'remaining_settle_gave_up',
					),
					AdvancedLogger::CATEGORY_SYSTEM
				);
			}

			return;
		}

		$args = array( $booking_id, $order_id );
		if (false === wp_next_scheduled('mhmrentiva_remaining_settle_retry', $args)) {
			wp_schedule_single_event(time() + self::SETTLE_RETRY_DELAY, 'mhmrentiva_remaining_settle_retry', $args);
		}

		AdvancedLogger::error_linked(
			/* translators: %d: the WooCommerce order id. */
			sprintf(__('The remaining payment of a booking (order #%d) could not be dealt with now: the booking was being changed elsewhere or could not be read. The balance was left unchanged and the payment will be retried in a minute.', 'mhm-rentiva'), $order_id),
			$booking_id,
			array(
				'order_id' => $order_id,
				'surface'  => 'wc_status_change',
				'reason'   => 'remaining_settle_busy',
			),
			AdvancedLogger::CATEGORY_SYSTEM
		);
	}

	/**
	 * Settle a remaining payment the booking's lock kept waiting
	 * (settle_later()). The booking's mark is cleared only once the payment
	 * was judged, or no longer stands: a lock that is busy again schedules the
	 * next attempt, and a booking that could not be read keeps its mark, which
	 * is the only handle left on an order that will not change status again.
	 *
	 * @param int|string $booking_id
	 * @param int|string $order_id
	 */
	public static function retry_remaining_settlement($booking_id, $order_id = 0): void
	{
		$booking_id = (int) $booking_id;
		$order_id   = (int) $order_id;
		if ($booking_id <= 0 || $order_id <= 0 || ! function_exists('wc_get_order')) {
			return;
		}

		PaymentState::forgetLoadedOrders(array( $order_id ));
		$order = wc_get_order($order_id);
		// Only a payment that still stands: the order is the booking's
		// remaining-payment order and sits in a paid status now.
		$stands = $order instanceof \WC_Order
			&& self::is_remaining_order($order)
			&& $order->has_status(array( 'processing', 'completed' ))
			&& in_array($booking_id, array_map('intval', self::linked_booking_ids($order)), true);

		$judged = true;
		if ($stands) {
			$scope = PaymentView::begin($booking_id);
			try {
				$judged = self::settle_remaining_from_order($booking_id, $order, '');
			} finally {
				PaymentView::end($scope);
			}
		}

		if ($judged) {
			wp_cache_delete($booking_id, 'post_meta');
			if ( (int) get_post_meta($booking_id, '_mhmrentiva_remaining_retry', true) === $order_id) {
				delete_post_meta($booking_id, '_mhmrentiva_remaining_retry');
			}
		}
	}

	/**
	 * The body of settle_remaining_from_order(), with the booking's lock held.
	 *
	 * The booking's own row is locked before anything is read, on every path:
	 * under autocommit that lock ends with the statement and the booking's lock
	 * alone keeps a cancellation out; inside a transaction somebody else opened
	 * around the status change the row stays locked until that transaction
	 * ends, so a cancellation waits for whatever this run decided -- also when
	 * all it writes is the mismatch flag.
	 *
	 * @return bool Whether the payment was judged; see settle_remaining_from_order().
	 * @throws \MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy When the booking's row is held elsewhere.
	 */
	private static function settle_remaining_under_lock(int $booking_id, \WC_Order $order, string $old_status): bool
	{
		$row_failed = false;
		try {
			\MHMRentiva\Admin\Booking\Helpers\BookingMetaReader::lockBookingRow($booking_id);
		} catch (\MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			// Handled with the reads below: nothing is decided on a booking
			// that could not be locked.
			$row_failed = true;
		}

		// Paid in an earlier request: the money it carries reached the booking
		// before the applied mark existed. WooCommerce sets date_paid once, on
		// the first paid status (WC_Order::set_status() ->
		// maybe_set_date_paid()), in the request that handles it, so on a
		// first payment it is never older than this request. An
		// order moving on from a paid status was paid earlier too, however
		// recently: every run of this method leaves a mark on the order it
		// judges (applied, mismatch, retry or unverified), so one coming from a paid
		// status with none was applied by the old code, or never reached
		// here, and is flagged rather than cleared.
		// Only the two statuses this method runs on: a filter that counts
		// on-hold as paid must not turn a bank transfer's first payment
		// (on-hold -> processing) into one paid earlier.
		$was_paid     = in_array($old_status, array( 'processing', 'completed' ), true);
		$paid_earlier = self::remaining_paid_earlier($order, $old_status);

		try {
			if ($row_failed) {
				throw new \RuntimeException('mhmrentiva_booking_read_failed');
			}
			// Locking reads: the latest committed rows, also inside a
			// transaction whose view is older.
			$owed_major = self::read_booking_meta($booking_id, '_mhmrentiva_remaining_amount', true);
			$link       = (int) self::read_booking_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
			$cancelled  = Status::CANCELLED === self::read_booking_meta($booking_id, '_mhmrentiva_status', true);
		} catch (\MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			// Remember that this payment was never judged, so the
			// pre-upgrade exception below cannot take it for one the old
			// code applied. Only on its first payment: from a paid status,
			// or paid in an earlier request, it was judged already, by the old
			// code or by an earlier run of this one, and a read failing now
			// must not take that exception away.
			if (! $paid_earlier) {
				$order->update_meta_data('_mhmrentiva_remaining_retry', '1');
				$order->save_meta_data();
			}
			AdvancedLogger::error_linked(
				/* translators: %d: the WooCommerce order id. */
				sprintf(__('The remaining amount of a booking could not be read when its payment (order #%d) arrived; the balance was left unchanged and will be settled on the next status change.', 'mhm-rentiva'), (int) $order->get_id()),
				$booking_id,
				array(
					'order_id' => (int) $order->get_id(),
					'surface'  => 'wc_status_change',
					'reason'   => 'remaining_read_failed',
				),
				AdvancedLogger::CATEGORY_SYSTEM
			);
			return false;
		}
		// The booking was cancelled between the payment's first look at it and
		// this lock: the money is not applied to a booking that let go of its
		// dates. It waits for the site instead. Judged only once it is on
		// record; a park that did not land is tried again. A booking collected
		// at pickup does not come here.
		if ($cancelled && self::parks_late_payments($booking_id) && self::is_late_payment($order, $old_status)) {
			if (self::park_late_payment($booking_id, $order, $old_status)) {
				return true;
			}
			self::settle_later($booking_id, $order, $old_status);

			return false;
		}

		// The first payment of a full booking on an online vehicle owes the total though 0 is stored.
		$owed = RemainingPaymentHandler::owed_minor($booking_id, $owed_major, $order);

		// An order whose own first settle failed to read (or whose write did
		// not hold) was never judged, whatever it shows; it is judged now.
		$never_judged = '' !== (string) $order->get_meta('_mhmrentiva_remaining_retry', true);

		// Paid earlier, with neither mark: coming back to a paid status -- on
		// to completed, back from on-hold or cancelled -- it brings no new
		// money, even when what is owed now happens to equal what it asked.
		$paid_before = ! $never_judged && $paid_earlier;

		// The pre-upgrade exception: an order the old code already applied
		// (no applied mark then, stamped or not) comes back with nothing owed.
		if ($owed <= 0
			&& ! $never_judged
			&& ( $paid_before || $was_paid )
		) {
			return true;
		}

		// Only the booking's link settles it: PaymentState reads the link, so a
		// balance cleared by any other order would hide where the money is. A
		// late gateway return or a status set by hand does not pass
		// claim_before_pay().
		$is_link = $link === (int) $order->get_id();
		if (! $paid_before && $is_link && RemainingPaymentHandler::VERDICT_MATCH === RemainingPaymentHandler::amount_verdict($order, $owed)) {
			// The applied mark ends every later attempt, so it follows only a
			// write that held. One that did not stays retryable: the next
			// transition settles it (PR #195 review).
			try {
				// Nothing to clear when 0 is already stored.
				$held = 0 === RemainingPaymentHandler::debt_minor($owed_major)
					|| self::meta_holds(self::write_booking_meta_alone($booking_id, '_mhmrentiva_remaining_amount', '0', $owed_major));
			} catch (\RuntimeException $e) {
				$held = false;
			}
			// The helper compares strings; a balance is a number. A zero a
			// sanitize filter stored as '0.00', or a write whose read-back
			// failed, is still a cleared balance.
			$not_held = false;
			if (! $held) {
				try {
					$held     = 0 === RemainingPaymentHandler::debt_minor(self::read_booking_meta($booking_id, '_mhmrentiva_remaining_amount'));
					$not_held = ! $held;
				} catch (\RuntimeException $e) {
					$held = false;
				}
			}
			// Judged now, on the link: the retry mark has done its job. A
			// write read back as not held leaves a positive balance and keeps
			// the mark, so the next transition settles it even on a later day.
			// One that could not be read back may have held, and a retry
			// could then clear a debt added since: it is marked unverified,
			// and a later transition flags a balance still owed for a human.
			$order->delete_meta_data('_mhmrentiva_remaining_retry');
			if (! $held) {
				$order->update_meta_data($not_held ? '_mhmrentiva_remaining_retry' : '_mhmrentiva_remaining_unverified', '1');
				$order->save_meta_data();
				AdvancedLogger::error_linked(
					$not_held
						/* translators: %d: the WooCommerce order id. */
						? sprintf(__('The remaining amount of a booking could not be cleared when its payment (order #%d) arrived; it will be retried on the next status change.', 'mhm-rentiva'), (int) $order->get_id())
						/* translators: %d: the WooCommerce order id. */
						: sprintf(__('The remaining amount of a booking was cleared when its payment (order #%d) arrived, but the cleared balance could not be read back. Check the booking\'s remaining amount and correct it by hand if needed; the order will not clear it again.', 'mhm-rentiva'), (int) $order->get_id()),
					$booking_id,
					array(
						'order_id' => (int) $order->get_id(),
						'surface'  => 'wc_status_change',
						'reason'   => $not_held ? 'remaining_write_failed' : 'remaining_write_unverified',
					),
					AdvancedLogger::CATEGORY_SYSTEM
				);
				// Not held: tried again. Unverified: a human's, never retried.
				return ! $not_held;
			}
			$order->update_meta_data('_mhmrentiva_remaining_applied', (string) $owed);
			$order->save_meta_data();
			return true;
		}

		$flag = array(
			'order_id'      => (int) $order->get_id(),
			'due_minor'     => $owed,
			'stamped_minor' => (int) $order->get_meta('_mhmrentiva_remaining_due_minor', true),
			'reason'        => $paid_before ? 'paid_before' : ( $is_link ? 'amount' : 'not_link' ),
			'at'            => time(),
		);
		update_post_meta($booking_id, '_mhmrentiva_payment_mismatch', $flag);
		$order->update_meta_data('_mhmrentiva_remaining_mismatch', (string) $owed);
		$order->save_meta_data();

		$decimals = RemainingPaymentHandler::debt_decimals();
		$message  = self::payment_mismatch_message(
			$flag,
			// What the order collected is its own total; the stamp is what it was
			// built for and can differ by tax (RemainingPaymentHandler).
			wp_strip_all_tags(wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ))),
			wp_strip_all_tags(wc_price($owed / ( 10 ** $decimals ), array( 'currency' => RemainingPaymentHandler::debt_currency() )))
		);
		$order->add_order_note(wp_strip_all_tags($message));
		AdvancedLogger::error_linked(
			wp_strip_all_tags($message),
			$booking_id,
			array(
				'order_id' => (int) $order->get_id(),
				'surface'  => 'wc_status_change',
				'reason'   => 'remaining_payment_mismatch',
			),
			AdvancedLogger::CATEGORY_SYSTEM
		);

		return true;
	}

	/**
	 * The words for a booking's `_mhmrentiva_payment_mismatch` flag: one place
	 * for the order note, the log entry and the edit-screen notice.
	 *
	 * @param array<string, mixed> $flag      The flag settle_remaining_from_order() wrote.
	 * @param string               $collected What the order collected, as plain text.
	 * @param string               $due       The booking's remaining amount then, as plain text.
	 */
	public static function payment_mismatch_message(array $flag, string $collected, string $due): string
	{
		if ('not_link' === ( $flag['reason'] ?? '' )) {
			return sprintf(
				/* translators: 1: the WooCommerce order id, 2: the amount the order collected, 3: the booking's current remaining amount. */
				__('A payment arrived on this booking through order #%1$d, which is no longer its payment link (it collected %2$s; the remaining amount is %3$s). The remaining amount was left unchanged: check it and correct it by hand. While this order stays paid, money recorded on the booking by hand is no longer counted, and a refund made on the order replaces any refund recorded by hand.', 'mhm-rentiva'),
				(int) ( $flag['order_id'] ?? 0 ),
				$collected,
				$due
			);
		}

		if ('paid_before' === ( $flag['reason'] ?? '' )) {
			return sprintf(
				/* translators: 1: the WooCommerce order id, 2: the amount the order collected, 3: the booking's current remaining amount. */
				__('Order #%1$d was marked paid again, but its payment (%2$s) was taken before this status change and has most likely been counted on this booking already. The remaining amount of %3$s was left unchanged: check the booking\'s payments, then collect it with a new payment link or correct it by hand.', 'mhm-rentiva'),
				(int) ( $flag['order_id'] ?? 0 ),
				$collected,
				$due
			);
		}

		return sprintf(
			/* translators: 1: the WooCommerce order id, 2: the amount the order collected, 3: the booking's current remaining amount. */
			__('A payment arrived on this booking for an amount that is no longer current (order #%1$d collected %2$s; the remaining amount is %3$s). The remaining amount was left unchanged: check it and correct it by hand.', 'mhm-rentiva'),
			(int) ( $flag['order_id'] ?? 0 ),
			$collected,
			$due
		);
	}

	/**
	 * Does the booking have another order, besides this one, that has ever
	 * been paid?
	 *
	 * Delegates to PaymentState::orders() rather than re-deriving the
	 * candidate list: that list is the same two-candidate lookup
	 * (resolve_wc_order_id() + _mhmrentiva_remaining_order_id) this method
	 * used to duplicate, and the duplicate had already dropped
	 * resolvePaidOrders()'s function_exists('wc_get_order') guard
	 * (PaymentState.php:135-137) -- load-bearing for callers that can run
	 * with WooCommerce inactive.
	 *
	 * "Ever paid", not "still holds money": PaymentState::orders() keeps a
	 * fully refunded order in its set on purpose (PaymentState.php:153-155),
	 * because get_date_paid() proves money arrived even after it was later
	 * returned. The name and the branch below rely on that meaning.
	 *
	 * Public for CancelledOrderRefundReview, which applies the same rule to
	 * a cancelled order; one definition, not two.
	 *
	 * @internal
	 */
	public static function has_paid_sibling_order( int $booking_id, int $order_id ): bool {
		return (bool) array_diff(
			PaymentState::forBooking( $booking_id )->orders(),
			array( $order_id )
		);
	}

	/**
	 * A paid remaining-payment order was cancelled: its booking stays, and
	 * the money is still on that order. Written by the order status change
	 * and, when that request did not get this far, by the hourly check.
	 *
	 * @internal
	 */
	public static function log_paid_remaining_order_cancelled( int $order_id, int $booking_id ): void {
		AdvancedLogger::error_linked(
			sprintf(
				/* translators: 1: the WooCommerce order id that was cancelled, 2: the booking id it belongs to. */
				__( 'Remaining-payment order #%1$d was cancelled on booking #%2$d after it had been paid. The money is still on that order: refund it, or restore the order.', 'mhm-rentiva' ),
				$order_id,
				$booking_id
			),
			$booking_id,
			array(
				'order_id' => $order_id,
				'surface'  => 'wc_status_change',
				'reason'   => 'paid_remaining_order_cancelled',
			),
			AdvancedLogger::CATEGORY_SYSTEM
		);
	}

	/**
	 * Sync booking "completed"/"cancelled" status back to WooCommerce order.
	 * Triggered by mhmrentiva_booking_status_changed hook.
	 * Loop-safe both ways: Status::can_transition('completed','completed') and
	 * Status::can_transition('cancelled','cancelled') both return false, so any
	 * re-entry from woocommerce_order_status_changed self-terminates whichever
	 * arm ran.
	 */
	public static function sync_completed_to_wc(int $booking_id, string $old_status, string $new_status): void
	{
		$closes = in_array($new_status, SharedUnpaidOrder::CLOSED, true);
		if (! $closes && in_array($old_status, SharedUnpaidOrder::CLOSED, true)) {
			SharedUnpaidOrder::on_booking_reopened($booking_id);
		}
		if (! $closes && 'completed' !== $new_status) {
			return;
		}

		$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id( (int) $booking_id);
		// Requests nobody answered in time: their order is settled after all of them.
		if (! function_exists('wc_get_order') || RequestExpiry::is_closing($order_id)) {
			return;
		}
		if ($order_id <= 0) {
			// No WC order (manual booking) — nothing to sync. One that was taken
			// off an unpaid order earlier can still say it holds money.
			if ('cancelled' === $new_status) {
				SharedUnpaidOrder::on_detached_cancelled($booking_id);
			}
			return;
		}

		$order = wc_get_order($order_id);
		if (! $order instanceof \WC_Order) {
			return;
		}

		// An unpaid order others still need goes on without this booking.
		if ($closes && SharedUnpaidOrder::on_booking_closed($booking_id, $order_id)) {
			return;
		}

		if ($new_status === 'completed') {
			// Only advance from processing/on-hold — do not touch already completed or cancelled orders
			if (! $order->has_status(array( 'processing', 'on-hold' ))) {
				return;
			}

			// Paid at pickup: the order completes with the last rental on it that
			// is over and paid (RequestOrder::complete_if_done()).
			if (PayAtPickup::is_marked($booking_id)) {
				if (! PayAtPickup::is_collected($booking_id)) {
					self::note_order_still_waits($booking_id);
				}
				return;
			}

			// WooCommerce stamps an order moved to completed as paid, and the
			// order handler then writes the booking paid. Where the remainder
			// is collected online only money that arrived through an order is
			// paid: an order still waiting for it (a bank transfer on hold, a
			// cash-on-delivery order) stays as it is, and the booking stays a
			// debt for the administrator. A cash-on-delivery order waits in
			// processing with no paid date, so it too stays in processing and
			// the booking gets the note below; once the cash is taken, the
			// administrator completes the order by hand, and that order's
			// payment writes the booking paid.
			if (\MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::ONLINE === \MHMRentiva\Admin\Payment\Remaining\RemainingPolicy::of_booking( (int) $booking_id)
				&& null === $order->get_date_paid()) {
				self::note_order_still_waits($booking_id);
				return;
			}

			$order->update_status(
				'completed',
				__('Booking completed — rental period ended.', 'mhm-rentiva')
			);
		} elseif ($new_status === 'cancelled') {
			// The fourth order-cancelling caller in this class, and the one a
			// single-line grep for update_status('cancelled' cannot see
			// because the call spans lines. It fires on ANY surface's
			// cancellation, so without this it undid the sibling-order guard one hop later.
			//
			// The membership question has one home: PaymentState::orders() is
			// the set of this booking's orders whose money actually arrived
			// (get_date_paid() !== null -- PaymentState.php:153-155 says why
			// that and not is_paid()). has_paid_sibling_order() asks
			// the booking-level question against the same list; this asks the
			// order-level one.
			if ( in_array( $order_id, PaymentState::forBooking( $booking_id )->orders(), true ) ) {
				return;
			}
			// A booking paid at pickup never counts its order's money, so the
			// order is asked directly.
			if ( PayAtPickup::is_marked( $booking_id ) && null !== $order->get_date_paid() ) {
				return;
			}

			// Cancel WC order if not already cancelled/refunded
			if ($order->has_status(array( 'cancelled', 'refunded' ))) {
				return;
			}

			// Any surface's cancellation lands here (the operator, the auto-cancel
			// sweep, the customer), so the note names no one.
			$order->update_status(
				'cancelled',
				__('The booking was cancelled, so its order is cancelled too.', 'mhm-rentiva')
			);
		}
	}

	private static function note_order_still_waits(int $booking_id): void
	{
		\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
			$booking_id,
			__('The booking was completed, but its order is still waiting for payment, so the order was not marked completed.', 'mhm-rentiva'),
			'payment_update'
		);
	}

	/**
	 * Disable quantity input for booking items
	 */
	public static function disable_cart_quantity($product_quantity, $cart_item_key, $cart_item)
	{
		if (isset($cart_item['mhmrentiva_booking_id']) || isset($cart_item['mhmrentiva_booking_data'])) {
			return sprintf('%s <input type="hidden" name="cart[%s][qty]" value="1" />', $cart_item['quantity'], $cart_item_key);
		}
		return $product_quantity;
	}

	/**
	 * Check if cart contains booking items
	 */
	public static function cart_has_booking(): bool
	{
		if (! function_exists('WC') || ! \WC()->cart) {
			return false;
		}

		foreach (\WC()->cart->get_cart() as $cart_item) {
			if (isset($cart_item['mhmrentiva_booking_id']) || isset($cart_item['mhmrentiva_booking_data'])) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The pending rental's booking data when the cart holds exactly that one
	 * rental line and nothing else; null for an empty, mixed, multi-rental or
	 * transfer cart. The checkout journey (CheckoutJourney) draws only then.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function rental_cart_data(): ?array
	{
		if (! function_exists('WC') || ! \WC()->cart) {
			return null;
		}

		$items = \WC()->cart->get_cart();
		if (1 !== count($items)) {
			return null;
		}

		$item = reset($items);
		if (empty($item['mhmrentiva_booking_pending']) || ! isset($item['mhmrentiva_booking_data']) || ! is_array($item['mhmrentiva_booking_data'])) {
			return null;
		}

		return self::is_transfer_booking($item['mhmrentiva_booking_data']) ? null : $item['mhmrentiva_booking_data'];
	}

	/**
	 * Add payment type field to checkout (using custom display method)
	 */
	public static function add_checkout_payment_type_field($fields)
	{
		// We'll use custom display method instead of adding to standard fields
		return $fields;
	}

	/**
	 * Display payment type field in checkout
	 */
	public static function display_payment_type_field()
	{
		// A request (pay at pickup) has nothing to choose: all of it is paid then.
		if (! self::cart_has_booking() || PayAtPickup::covers_cart()) {
			return;
		}

		// Enqueue the selector behavior here — this hook fires exactly where the radios
		// render on the checkout, so the script loads even when the generic is_checkout()
		// asset guard does not (e.g. page-builder checkouts). in_footer, so a late enqueue
		// during the order-review render still prints. Replaces a former inline script block.
		wp_enqueue_script(
			'mhm-rentiva-checkout-payment-type',
			MHMRENTIVA_PLUGIN_URL . 'assets/js/frontend/checkout-payment-type.js',
			array( 'jquery' ),
			MHMRENTIVA_VERSION,
			true
		);
		wp_localize_script(
			'mhm-rentiva-checkout-payment-type',
			'mhmCheckoutPaymentType',
			array(
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'nonce'   => wp_create_nonce('mhmrentiva_booking_payment_type'),
			)
		);

		// Initialize sums
		$total_full_price       = 0.0;
		$total_deposit_amount   = 0.0;
		$total_remaining_amount = 0.0;

		$has_booking_items = false;
		// One choice for the whole cart, and the page sends it as it loads: a
		// line with a deposit of its own that still charges it keeps "Deposit"
		// selected. A line that can only be paid in full does not decide, nor does
		// a booking that already holds money while another line can still choose.
		$charges_deposit = false;
		$settled_deposit = false;
		$open_choice     = false;
		// A booking whose remainder is paid online is alone in its cart.
		$remainder_online = false;

		// Loop through ALL cart items to calculate totals
		foreach (\WC()->cart->get_cart() as $cart_item) {
			$booking_id   = isset($cart_item['mhmrentiva_booking_id']) ? (int) $cart_item['mhmrentiva_booking_id'] : 0;
			$booking_data = $cart_item['mhmrentiva_booking_data'] ?? null;

			// Skip non-booking items
			if (! $booking_id && ! $booking_data) {
				continue;
			}

			$has_booking_items = true;
			if (\MHMRentiva\Admin\Payment\Remaining\RemainingCartRule::is_online_line($cart_item)) {
				$remainder_online = true;
			}

			$item_total_price    = 0.0;
			$item_deposit_amount = 0.0;
			$item_remaining      = 0.0;
			$choice              = self::payment_choice_of_line($cart_item);
			if (null !== $choice && $choice['splits']) {
				$takes_deposit = 'deposit' === $choice['type'];
				if ($choice['settled']) {
					$settled_deposit = $settled_deposit || $takes_deposit;
				} else {
					$open_choice     = true;
					$charges_deposit = $charges_deposit || $takes_deposit;
				}
			}

			if ($booking_id) {
				// Existing booking
				$item_total_price    = (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true);
				$item_deposit_amount = (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true);
				$item_remaining      = (float) get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true);
			} elseif ($booking_data) {
				// Pending booking
				$item_total_price    = (float) ( $booking_data['total_price'] ?? 0 );
				$item_deposit_amount = (float) ( $booking_data['deposit_amount'] ?? 0 );
				$item_remaining      = (float) ( $booking_data['remaining_amount'] ?? 0 );
			}

			// Accumulate Full Payment Total
			$total_full_price += $item_total_price;

			// Accumulate Deposit Payment Total
			// Logic: If user selects "Deposit", they pay deposit amount for this item.
			// If item has no deposit option (deposit = full), they pay full amount.
			// Ensure we handle items where deposit_amount might be 0 or same as total correctly
			if ($item_deposit_amount > 0) {
				$total_deposit_amount += $item_deposit_amount;
			} else {
				// Determine if this item supports deposit at all.
				// If deposit_amount is 0 or not set, maybe it's full payment only.
				// Safest to assume if deposit is 0/empty, "deposit payment" means full price for this item.
				// However, for Rentiva logic, usually deposit_amount is set even if equal to total.
				$total_deposit_amount += $item_total_price;
			}

			// Accumulate Remaining Amount (Future Payment)
			// If we are in "Deposit" mode, remaining is total - deposit.
			// If item forces full payment (deposit=total), remaining is 0.
			$calculated_remaining    = $item_total_price - ( $item_deposit_amount > 0 ? $item_deposit_amount : $item_total_price );
			$total_remaining_amount += max(0, $calculated_remaining);
		}

		if (! $has_booking_items || $total_full_price <= 0) {
			return;
		}

		// Nothing left for pickup: no deposit applies, the only choice is to pay in full.
		$takes_deposit        = $open_choice ? $charges_deposit : $settled_deposit;
		$current_payment_type = $takes_deposit && $total_remaining_amount > 0 ? 'deposit' : 'full';

		?>
		<div id="mhm-booking-payment-type" class="mhm-checkout-payment-type rvs-shell">
			<h3>
				<?php echo esc_html__('Payment Options', 'mhm-rentiva'); ?>
			</h3>

			<div class="rvs-payment-type__options">
				<?php if ($total_remaining_amount > 0) : ?>
					<label class="rvs-option <?php echo 'deposit' === $current_payment_type ? 'rvs-option--selected' : ''; ?>" data-rvs-payment-option>
						<input type="radio"
							name="mhmrentiva_booking_payment_type"
							value="deposit"
							<?php checked($current_payment_type, 'deposit'); ?>
							data-amount="<?php echo esc_attr($total_deposit_amount); ?>">
						<span class="rvs-option__body">
							<strong class="rvs-option__title"><?php echo esc_html__('Deposit Payment', 'mhm-rentiva'); ?></strong>
							<span class="rvs-option__desc">
								<?php
								echo $remainder_online
									? esc_html__('Pay the deposit now and the remaining amount online before the free cancellation period ends', 'mhm-rentiva')
									: esc_html__('Pay deposit for booking, pay remaining amount at vehicle delivery', 'mhm-rentiva');
								?>
								<span class="rvs-payment-type__remaining">
									<?php echo esc_html__('Remaining:', 'mhm-rentiva'); ?>
									<?php echo wp_kses(self::cart_money($total_remaining_amount), PriceDisplay::allowed_html()); ?>
								</span>
							</span>
						</span>
						<span class="rvs-option__price"><?php echo wp_kses(self::cart_money($total_deposit_amount), PriceDisplay::allowed_html()); ?></span>
					</label>
				<?php endif; ?>

				<label class="rvs-option <?php echo 'full' === $current_payment_type ? 'rvs-option--selected' : ''; ?>" data-rvs-payment-option>
					<input type="radio"
						name="mhmrentiva_booking_payment_type"
						value="full"
						<?php checked($current_payment_type, 'full'); ?>
						data-amount="<?php echo esc_attr($total_full_price); ?>">
					<span class="rvs-option__body">
						<strong class="rvs-option__title"><?php echo esc_html__('Full Payment', 'mhm-rentiva'); ?></strong>
						<span class="rvs-option__desc"><?php echo esc_html__('Pay full amount now', 'mhm-rentiva'); ?></span>
					</span>
					<span class="rvs-option__price"><?php echo wp_kses(self::cart_money($total_full_price), PriceDisplay::allowed_html()); ?></span>
				</label>
			</div>
		</div>

		<?php
		// Selector behavior is enqueued as assets/js/frontend/checkout-payment-type.js.
	}

	/**
	 * The checkout submission, or null when this request carries no valid
	 * WooCommerce checkout nonce.
	 *
	 * The woocommerce_checkout_update_order_meta hook fires from inside
	 * WC_Checkout::process_checkout(), which has already verified this nonce.
	 * Verifying it again here is what lets the field read stand on its own: an
	 * annotation asserting "the caller checked" is not something a reviewer --
	 * or a scanner -- can confirm from this file. WooCommerce accepts the nonce
	 * under either field name (class-wc-checkout.php:1286), so both are tried,
	 * each as its own early return.
	 */
	public static function verified_checkout_request(): ?VerifiedRequest
	{
		$checkout_nonce = sanitize_text_field(wp_unslash($_POST['woocommerce-process-checkout-nonce'] ?? ''));
		if (wp_verify_nonce($checkout_nonce, 'woocommerce-process_checkout')) {
			return VerifiedRequest::from($_POST);
		}

		$fallback_nonce = sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? ''));
		if (wp_verify_nonce($fallback_nonce, 'woocommerce-process_checkout')) {
			return VerifiedRequest::from($_POST);
		}

		return null;
	}

	/**
	 * Keep the customer's payment choice on the order.
	 *
	 * On the order only: the cart's lines and the bookings they name carry the
	 * choice already, each by its own terms (apply_payment_type());
	 * refuse_unsaved_payment_choice() stops the checkout otherwise.
	 */
	public static function save_checkout_payment_type($order_id, $data)
	{
		unset($data);
		$payment_type = self::posted_payment_choice();
		if ('' === $payment_type) {
			return;
		}

		// Through the ORDER, not through post meta.
		//
		// Under High-Performance Order Storage (WooCommerce's custom order tables,
		// the default for new installs since 8.2) an order is not a post, so
		// update_post_meta( $order_id, ... ) writes a row keyed to a post that is not
		// the order; $order->get_meta() would never read it back. update_meta_data()
		// writes to whichever store is active, and on a non-HPOS site that store IS
		// postmeta -- so existing installs keep finding this value in exactly the
		// place it has always been, with no migration and no discontinuity.
		$order = wc_get_order($order_id);
		if ($order) {
			$order->update_meta_data('_mhmrentiva_wc_payment_type', $payment_type);
			$order->update_meta_data('_mhmrentiva_booking_payment_type', $payment_type);
			$order->save();
		}
	}

	/**
	 * AJAX handler to update payment type and cart price
	 * ⭐ Supports both existing bookings and pending bookings (cart data)
	 */
	public static function ajax_update_payment_type()
	{
		if (! check_ajax_referer('mhmrentiva_booking_payment_type', 'nonce', false)) {
			wp_send_json_error(array( 'message' => __('Invalid security nonce.', 'mhm-rentiva') ));
		}

		$payment_type = isset($_POST['payment_type']) ? sanitize_text_field(wp_unslash($_POST['payment_type'])) : 'deposit';

		/** @var mixed $cart */
		$cart = ( function_exists('WC') && isset(\WC()->cart) ) ? \WC()->cart : null;

		if (! $cart) {
			wp_send_json_error(__('Cart not available', 'mhm-rentiva'));
			return;
		}

		$changed = self::apply_payment_type($cart, 'deposit' === $payment_type ? 'deposit' : 'full');
		if (null === $changed) {
			wp_send_json_error(__('Booking not found in cart', 'mhm-rentiva'));
			return;
		}

		// Recalculate cart totals
		$cart->calculate_totals();

		// Report what the customer now owes, read back from the cart after
		// recalculation. Before 6.0.3 this reported a $amount_to_pay that was
		// initialised to 0 and never assigned again -- every successful switch
		// answered with 0.00 -- while the per-item figure was written to a
		// $updated_item_amount that nothing ever read.
		$amount_to_pay = (float) $cart->get_total('edit');

		wp_send_json_success(
			array(
				'message'          => __('Payment type updated', 'mhm-rentiva'),
				// Whether a line charges another amount than before: the page
				// then has a new total to show.
				'changed'          => $changed,
				'amount'           => $amount_to_pay,
				'formatted_amount' => wc_price($amount_to_pay),
			)
		);
	}

	/**
	 * How a rental line of the cart may be paid: its booking (0 while it is
	 * still to be booked), what it is charged as now, its amounts, whether it
	 * has a deposit to choose at all (deposit < total, and not a request, which
	 * is paid whole at pickup), and whether it is
	 * settled: a booking that already holds money keeps its payment type, its
	 * remaining amount and its price. Null for any other line.
	 *
	 * @param array<string, mixed> $cart_item The cart line.
	 * @return array{booking_id: int, type: string, total: float, deposit: float, splits: bool, settled: bool}|null
	 */
	private static function payment_choice_of_line(array $cart_item): ?array
	{
		$booking_id = 0;
		if (! empty($cart_item['mhmrentiva_booking_pending']) && isset($cart_item['mhmrentiva_booking_data']) && is_array($cart_item['mhmrentiva_booking_data'])) {
			$booking_data = $cart_item['mhmrentiva_booking_data'];
			$type         = self::snapshot_payment_type($booking_data);
			$total        = (float) ( $booking_data['total_price'] ?? 0 );
			$deposit      = (float) ( $booking_data['deposit_amount'] ?? 0 );
		} elseif (isset($cart_item['mhmrentiva_booking_id'])) {
			$booking_id = (int) $cart_item['mhmrentiva_booking_id'];
			$stored     = (string) get_post_meta($booking_id, '_mhmrentiva_payment_type', true);
			$type       = '' !== $stored ? $stored : 'deposit';
			$total      = (float) get_post_meta($booking_id, '_mhmrentiva_total_price', true);
			$deposit    = (float) get_post_meta($booking_id, '_mhmrentiva_deposit_amount', true);
		} else {
			return null;
		}

		return array(
			'booking_id' => $booking_id,
			'type'       => $type,
			'total'      => $total,
			'deposit'    => $deposit,
			'splits'     => $deposit > 0 && $deposit < $total && ! PayAtPickup::is_request_line($cart_item),
			'settled'    => $booking_id > 0 && ! self::may_retype_booking($booking_id),
		);
	}

	/**
	 * Charge every rental in the cart by the customer's one payment choice.
	 *
	 * "Deposit" is honored only for a line with a deposit of its own; one whose
	 * deposit equals its total (a transfer with "Full Payment Required", "Full"
	 * chosen on the booking form) stays a full payment. A line switched to
	 * "Full" keeps its deposit amount, so the customer can switch back; its
	 * remaining amount follows the choice both ways.
	 *
	 * @param \WC_Cart $cart   The cart; the caller totals it.
	 * @param string   $choice 'deposit' or 'full'.
	 * @return bool|null Whether a line is charged as another type than before;
	 *                   null when the choice reaches no line.
	 */
	private static function apply_payment_type(\WC_Cart $cart, string $choice): ?bool
	{
		$changed = null;

		foreach ($cart->get_cart() as $key => $cart_item) {
			$line = is_array($cart_item) ? self::payment_choice_of_line($cart_item) : null;
			if (null === $line || $line['settled']) {
				continue;
			}

			$type    = 'deposit' === $choice && $line['splits'] ? 'deposit' : 'full';
			$charge  = 'deposit' === $type ? $line['deposit'] : $line['total'];
			$changed = (bool) $changed || $type !== $line['type'];

			if (0 === $line['booking_id']) {
				$cart->cart_contents[ $key ]['mhmrentiva_booking_data']['payment_type']     = $type;
				$cart->cart_contents[ $key ]['mhmrentiva_booking_data']['remaining_amount'] = 'full' === $type
					? 0
					: max(0, round($line['total'] - $line['deposit'], 2));
			} else {
				// One payment-history scope per booking in the cart.
				$scope = PaymentView::begin($line['booking_id']);
				try {
					update_post_meta($line['booking_id'], '_mhmrentiva_payment_type', $type);
					update_post_meta(
						$line['booking_id'],
						'_mhmrentiva_remaining_amount',
						self::remaining_after_retype($line['booking_id'], $type, $line['total'], $line['deposit'])
					);
				} finally {
					PaymentView::end($scope);
				}
			}

			$cart->cart_contents[ $key ]['mhmrentiva_booking_price'] = $charge;
			$cart->cart_contents[ $key ]['data']->set_price($charge);
		}

		return $changed;
	}

	/**
	 * The rental agreement acceptance the booking form handed over, as booking
	 * meta: when the customer accepted (UTC), which text (sha256) and the text
	 * itself, kept only when it is the text that version names. Nothing when
	 * the booking carries no acceptance -- the agreement was off, or the cart
	 * was filled before it was switched on.
	 *
	 * @param array<string, mixed> $booking_data
	 * @return array<string, string>
	 */
	private static function agreement_meta(array $booking_data): array
	{
		$at      = (string) ( $booking_data['terms_accepted_at'] ?? '' );
		$version = (string) ( $booking_data['terms_version'] ?? '' );
		if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) || ! preg_match('/^[0-9a-f]{64}$/', $version)) {
			return array();
		}

		$meta = array(
			'_mhmrentiva_terms_accepted_at' => $at,
			'_mhmrentiva_terms_version'     => $version,
		);

		$text = (string) ( $booking_data['terms_text'] ?? '' );
		if ('' !== $text && hash_equals($version, hash('sha256', $text))) {
			// The insert below slashes the whole post array (meta_input too).
			$meta['_mhmrentiva_terms_text'] = $text;
		}

		return $meta;
	}

	/**
	 * Get default cancellation policy from settings
	 *
	 * @return string Cancellation policy string
	 */
	private static function get_default_cancellation_policy(): string
	{
		if (class_exists('MHMRentiva\Admin\Booking\Core\Handler')) {
			return \MHMRentiva\Admin\Booking\Core\Handler::get_cancellation_policy();
		}

		// Fallback to default
		return '24_hours';
	}

	/**
	 * Is this cart/order item a RENTAL of a vehicle not offered for rental?
	 *
	 * The add-on's transfer checkout puts its items through this same cart and
	 * create_booking_from_data(), marked `booking_type => 'transfer'`; those are
	 * not rentals and are left to the add-on. Every other item is a rental --
	 * the booking form sets no booking_type at all.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 */
	private static function is_refused_rental(array $booking_data, int $vehicle_id): bool
	{
		if (self::is_transfer_booking($booking_data)) {
			return false;
		}

		return ! \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::allows_service($vehicle_id, 'rental');
	}

	/**
	 * Why this cart line's vehicle may not be booked, or null.
	 *
	 * Asked only before payment. A sample is refused before the question of
	 * what the line is: it is for show, for a transfer as for a rental.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 */
	private static function vehicle_refusal(array $booking_data, int $vehicle_id): ?string
	{
		if (\MHMRentiva\Admin\Vehicle\Samples\SampleGate::refuses($vehicle_id)) {
			return \MHMRentiva\Admin\Vehicle\Samples\SampleGate::message();
		}

		return self::is_refused_rental($booking_data, $vehicle_id) ? self::rental_refusal_notice($vehicle_id) : null;
	}

	/**
	 * Why the rental rules (pickup date, duration) refuse this cart line, or null.
	 *
	 * Asked only before payment (add to cart, cart check, classic checkout,
	 * Store API cart errors) -- never on the paid path, which must not refuse
	 * (create_booking_from_data() notes a changed rule instead). A transfer is
	 * exempt (it is priced by route and hour, not by day) but for its pickup
	 * time, when it is sent as a request. Dates that do not
	 * parse are left to each caller's own date check.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 */
	private static function rental_rule_refusal(array $booking_data): ?string
	{
		$check = self::rental_rule_check($booking_data);

		return null === $check ? null : $check['message'];
	}

	/**
	 * The rental rules of a cart line: null when it passes, else the message
	 * and whether the duration rule could not be read at all (`unreadable`).
	 *
	 * The pickup is asked as the booking form asked it (Util::pickup_refusal()):
	 * a line can wait in the cart until its pickup is today, or gone. A line
	 * whose booking was already made, and still holds its dates, was in time;
	 * a declined card does not take that away.
	 *
	 * A rule that cannot be read is not a rule broken: the cart check keeps
	 * that line (its notice still stops checkout) instead of removing a rental
	 * the customer may well be entitled to.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 * @return array{message: string, unreadable: bool}|null
	 */
	private static function rental_rule_check(array $booking_data): ?array
	{
		if (self::is_transfer_booking($booking_data)) {
			return self::transfer_request_check($booking_data);
		}
		// What an add-on sells without a vehicle is no rental: its resource has
		// rules of its own.
		if (BookingResources::is_named($booking_data)) {
			return null;
		}

		$span = self::rental_span($booking_data);
		if (null === $span) {
			return null;
		}

		$pickup_refusal = \MHMRentiva\Admin\Booking\Helpers\Util::pickup_refusal($span[0]);
		if (null !== $pickup_refusal) {
			$booking_id = self::own_booking_of_cart_line($booking_data);
			if ($booking_id <= 0 || self::booking_lost_its_dates($booking_id)) {
				return array(
					'message'    => $pickup_refusal['message'],
					'unreadable' => false,
				);
			}
		}

		try {
			$result = \MHMRentiva\Admin\Booking\Helpers\Util::validate_rental_duration(
				$span[0],
				$span[1],
				(int) ( $booking_data['vehicle_id'] ?? 0 ),
				array( 'path' => 'cart' )
			);
		} catch (\Throwable $e) {
			// A rule that cannot be read does not let an unchecked rental reach
			// payment; the customer is asked to try again.
			self::log_rule_read_failure('Rental duration rule could not be read at the cart', array( 'exception' => $e->getMessage() ));
			return array(
				'message'    => __('The rental period could not be checked. Please try again.', 'mhm-rentiva'),
				'unreadable' => true,
			);
		}

		if (! is_wp_error($result)) {
			return null;
		}

		return array(
			'message'    => $result->get_error_message(),
			'unreadable' => false,
		);
	}

	/**
	 * A transfer sent as a request: its pickup must still be ahead. Payment kept
	 * a transfer from waiting in the cart for long; a request has none.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 * @return array{message: string, unreadable: bool}|null
	 */
	private static function transfer_request_check(array $booking_data): ?array
	{
		$start = self::parse_datetime_to_timestamp( (string) ( $booking_data['pickup_date'] ?? '' ), (string) ( $booking_data['pickup_time'] ?? '' ));
		if (! $start || $start > time() || ! PayAtPickup::is_request($booking_data)) {
			return null;
		}
		$booking_id = self::own_booking_of_cart_line($booking_data);
		if ($booking_id > 0 && ! self::booking_lost_its_dates($booking_id)) {
			return null;
		}

		return array(
			'message'    => __('The pickup time of this transfer has passed. Please search again for a later time.', 'mhm-rentiva'),
			'unreadable' => false,
		);
	}

	/**
	 * One log line for a rental-duration rule that failed, which never
	 * throws itself: its callers sit on paths that must go on.
	 *
	 * @param array<string, mixed> $context
	 */
	private static function log_rule_read_failure(string $message, array $context): void
	{
		try {
			AdvancedLogger::error($message, $context, AdvancedLogger::CATEGORY_BOOKING);
		} catch (\Throwable $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- last resort when the plugin logger itself fails.
			error_log('MHM Rentiva: ' . $message . ' (logger failed: ' . $e->getMessage() . ')');
		}
	}

	/**
	 * The rule a cart line passed, as its order line records it.
	 *
	 * `_mhmrentiva_rules_validated` is JSON; only known keys are kept, so a
	 * later key (PR 2's revision) or a broken value never reaches the booking.
	 * Null when the line records nothing (orders placed before the record).
	 *
	 * @param mixed $item The order line.
	 * @return array{min_days: int}|null
	 */
	private static function rules_validated_of_line($item): ?array
	{
		if (! $item instanceof \WC_Order_Item) {
			return null;
		}

		$raw     = $item->get_meta('_mhmrentiva_rules_validated', true);
		$decoded = is_string($raw) && '' !== $raw ? json_decode($raw, true) : null;
		if (! is_array($decoded) || ! isset($decoded['min_days']) || ! is_numeric($decoded['min_days'])) {
			return null;
		}

		return array( 'min_days' => (int) $decoded['min_days'] );
	}

	/**
	 * A paid booking whose minimum rose after its checkout passed, or whose
	 * minimum could not be read: the booking stands, staff are told.
	 *
	 * @param array<string, mixed> $booking_data The snapshot, with `rules_validated` from its order line.
	 */
	private static function note_rule_change(int $booking_id, array $booking_data, int $start_ts, int $end_ts): void
	{
		// The booking is paid and made: nothing here may undo it (the caller
		// takes bookings back on any throw), so the whole note is guarded.
		try {
			$recorded = $booking_data['rules_validated']['min_days'] ?? null;
			if (! is_int($recorded) || self::is_transfer_booking($booking_data)) {
				return;
			}

			try {
				$current = \MHMRentiva\Admin\Booking\Helpers\Util::min_rental_days(
					(int) $booking_data['vehicle_id'],
					$start_ts,
					$end_ts,
					array(
						'path'       => 'order',
						'booking_id' => $booking_id,
					)
				);
			} catch (\Throwable $e) {
				self::log_rule_read_failure(
					'Rental duration rule could not be read for a paid booking',
					array(
						'booking_id' => $booking_id,
						'exception'  => $e->getMessage(),
					)
				);
				\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
					$booking_id,
					sprintf(
						/* translators: %d: minimum rental days the checkout validated */
						__('Minimum rental days could not be read after checkout validation (validated: %d); the paid booking was created without this check', 'mhm-rentiva'),
						$recorded
					),
					'rule_changed'
				);
				return;
			}

			if ($current > $recorded) {
				\MHMRentiva\Admin\Booking\Meta\BookingMeta::add_history_note(
					$booking_id,
					sprintf(
						/* translators: 1: minimum rental days the checkout validated, 2: minimum rental days now */
						__('Minimum rental days rose from %1$d to %2$d after checkout validation', 'mhm-rentiva'),
						$recorded,
						$current
					),
					'rule_changed'
				);
			}
		} catch (\Throwable $e) {
			self::log_rule_read_failure(
				'Rental duration rule note could not be written for a paid booking',
				array(
					'booking_id' => $booking_id,
					'exception'  => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Is this pending booking a transfer (put in the cart by the add-on)?
	 *
	 * Same two markers Mailer uses to recognise a transfer booking. The cart
	 * data is built server-side by the add-on, never taken from the browser.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 */
	public static function is_transfer_booking(array $booking_data): bool
	{
		return 'transfer' === (string) ( $booking_data['booking_type'] ?? '' )
			|| (int) ( $booking_data['transfer_origin_id'] ?? 0 ) > 0;
	}

	/**
	 * A rental's add-ons, each with its price, for its cart and order rows.
	 *
	 * Empty for a transfer: the add-on prices transfer add-ons (per passenger,
	 * per transfer) and lists them itself; a Lite row beside its row was the
	 * duplicate the order used to show.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 * @return array<int, array{title: string, line_total: float}>
	 */
	private static function rental_addon_lines(array $booking_data): array
	{
		if (self::is_transfer_booking($booking_data)) {
			return array();
		}

		// Priced when the booking entered the cart (add_booking_data_to_cart).
		if (isset($booking_data['addon_lines']) && is_array($booking_data['addon_lines'])) {
			$lines = array();
			foreach ($booking_data['addon_lines'] as $line) {
				if (is_array($line)) {
					$lines[] = array(
						'title'      => (string) ( $line['title'] ?? '' ),
						'line_total' => (float) ( $line['line_total'] ?? 0 ),
					);
				}
			}

			return $lines;
		}

		// A cart from before the snapshot: price it now.
		return self::price_rental_addon_lines($booking_data);
	}

	/**
	 * A rental's add-ons priced from their current settings.
	 *
	 * @param array<string, mixed> $booking_data Pending booking data.
	 * @return array<int, array{title: string, line_total: float}>
	 */
	private static function price_rental_addon_lines(array $booking_data): array
	{
		$selected = $booking_data['selected_addons'] ?? array();
		if (self::is_transfer_booking($booking_data) || ! is_array($selected) || array() === $selected) {
			return array();
		}

		$lines = array();
		foreach (\MHMRentiva\Admin\Addons\AddonManager::build_addon_details($selected, $booking_data) as $detail) {
			// A charged add-on keeps its row even without a usable name; one
			// taken more than once says so ("Child seat × 2").
			$detail['title'] = self::order_meta_label($detail['title']);
			$lines[]         = array(
				'title'      => \MHMRentiva\Admin\Addons\AddonManager::line_label($detail),
				'line_total' => $detail['line_total'],
			);
		}

		return $lines;
	}

	/**
	 * A booking amount on the cart and checkout, as the rental's breakdown shows it.
	 */
	private static function cart_money(float $amount): string
	{
		return wp_kses(PriceDisplay::for_cart($amount)['html'], PriceDisplay::allowed_html());
	}

	/**
	 * A price for an order line's meta: text, with the symbol as a character.
	 *
	 * Order meta is shown as stored; a plain-text email strips tags and a stored
	 * "&#8378;" entity came out as nothing ("30,00 ").
	 */
	private static function order_meta_price(float $amount): string
	{
		return html_entity_decode(wp_strip_all_tags(PriceDisplay::for_cart($amount)['html']), ENT_QUOTES, 'UTF-8');
	}

	/**
	 * A name used as an order meta key, kept visible: WooCommerce hides keys
	 * that start with "_".
	 */
	private static function order_meta_label(string $label): string
	{
		$visible = ltrim($label, '_ ');

		// Nothing but "_" left nothing to show: name the row as the add-ons it is.
		return '' !== $visible ? $visible : __('Add-ons', 'mhm-rentiva');
	}

	private static function rental_refusal_notice(int $vehicle_id): string
	{
		return sprintf(
			/* translators: %s: Vehicle title */
			__('Sorry, the vehicle "%s" is not available for rental. Please select another vehicle.', 'mhm-rentiva'),
			get_the_title($vehicle_id)
		);
	}

	/**
	 * ⭐ Validate cart items availability (runs on cart page)
	 * Prevents adding unavailable vehicles to cart
	 */
	public static function validate_cart_availability()
	{
		// On the checkout request WooCommerce runs woocommerce_checkout_process
		// (validate_checkout_availability(), which already refused the line and
		// stops the order) and then check_cart_items(). Checking again here
		// printed a second sentence for the same refusal and emptied the cart
		// behind the page without a word. The cart page,
		// a later request, removes the line and says why.
		if (did_action('woocommerce_checkout_process') > 0) {
			return;
		}

		/** @var mixed $cart */
		$cart = ( function_exists('WC') && isset(\WC()->cart) ) ? \WC()->cart : null;

		if (! $cart) {
			return;
		}

		$seen   = array();
		$places = array();

		foreach ($cart->get_cart() as $cart_item) {
			// Check pending booking (from cart data)
			if (isset($cart_item['mhmrentiva_booking_data']) && isset($cart_item['mhmrentiva_booking_pending']) && $cart_item['mhmrentiva_booking_pending']) {
				$booking_data = $cart_item['mhmrentiva_booking_data'];
				if (BookingResources::is_named($booking_data)) {
					$refusal = self::named_line_refusal($booking_data, $places);
					if (null !== $refusal) {
						\wc_add_notice($refusal['message'], 'error');
						if ($refusal['full']) {
							$cart->remove_cart_item($cart_item['key']);
						}
					}
					continue;
				}

				$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

				if (! $vehicle_id) {
					continue;
				}

				$vehicle_refusal = self::vehicle_refusal($booking_data, $vehicle_id);
				if (null !== $vehicle_refusal) {
					\wc_add_notice($vehicle_refusal, 'error');
					$cart->remove_cart_item($cart_item['key']);
					continue;
				}

				// The rule may have changed since the line was added. A broken
				// rule removes the line; one that could not be read keeps it (the
				// notice still stops checkout).
				$rule_check = self::rental_rule_check($booking_data);
				if (null !== $rule_check) {
					\wc_add_notice($rule_check['message'], 'error');
					if (! $rule_check['unreadable']) {
						$cart->remove_cart_item($cart_item['key']);
					}
					continue;
				}

				// Parse dates to timestamps
				$start_ts = self::parse_datetime_to_timestamp($booking_data['pickup_date'], $booking_data['pickup_time'] ?? '00:00');
				$end_ts   = self::parse_datetime_to_timestamp($booking_data['dropoff_date'], $booking_data['dropoff_time'] ?? '23:59');

				if (! $start_ts || ! $end_ts) {
					continue;
				}

				// A second line of the same vehicle for overlapping dates (a cart
				// saved before PR-B): the later line goes, and the customer is told.
				if (self::overlaps_own_cart_line($seen, $vehicle_id, $start_ts, $end_ts)) {
					\wc_add_notice(self::own_cart_clash_notice($vehicle_id), 'error');
					$cart->remove_cart_item($cart_item['key']);
					continue;
				}

				// Note: Cache should NOT be invalidated on read operations - only when booking is created/updated

				// Check for overlap (locked check for real-time availability); a
				// retried order's own booking is not a conflict.
				$overlaps = \MHMRentiva\Admin\Booking\Helpers\Util::count_overlaps_locked($vehicle_id, $start_ts, $end_ts, self::own_booking_of_cart_line($booking_data));
				if (null === $overlaps) {
					// Not known to be taken: the line stays, the notice stops the checkout.
					\wc_add_notice(self::availability_unknown_notice(), 'error');
					continue;
				}
				if ($overlaps > 0) {
					$vehicle_title = get_the_title($vehicle_id);
					$pickup_date   = wp_date(get_option('date_format'), $start_ts);
					$dropoff_date  = wp_date(get_option('date_format'), $end_ts);

					\wc_add_notice(
						sprintf(
							/* translators: 1: Vehicle title, 2: Pickup date, 3: Dropoff date */
							__('Sorry, the vehicle "%1$s" is no longer available for the selected dates (%2$s - %3$s). Please select different dates or another vehicle.', 'mhm-rentiva'),
							$vehicle_title,
							$pickup_date,
							$dropoff_date
						),
						'error'
					);

					// Remove invalid cart item
					$cart->remove_cart_item($cart_item['key']);
					continue;
				}

				// The line stays: later lines of the vehicle are measured against it.
				$seen[ $vehicle_id ][] = array( $start_ts, $end_ts );
			}
			// Check existing booking
			elseif (isset($cart_item['mhmrentiva_booking_id'])) {
				$booking_id = (int) $cart_item['mhmrentiva_booking_id'];
				$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);

				$refusal = self::named_booking_refusal($booking_id);
				if (null !== $refusal) {
					\wc_add_notice($refusal['message'], 'error');
					if ($refusal['full']) {
						$cart->remove_cart_item($cart_item['key']);
					}
					continue;
				}
				if (! $vehicle_id) {
					continue;
				}

				// ⭐ Use consistent meta keys - prefer pickup/dropoff for clarity
				$pickup_date  = get_post_meta($booking_id, '_mhmrentiva_pickup_date', true) ?: get_post_meta($booking_id, '_mhmrentiva_start_date', true);
				$pickup_time  = get_post_meta($booking_id, '_mhmrentiva_pickup_time', true) ?: get_post_meta($booking_id, '_mhmrentiva_start_time', true) ?: '00:00';
				$dropoff_date = get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true) ?: get_post_meta($booking_id, '_mhmrentiva_end_date', true);
				$dropoff_time = get_post_meta($booking_id, '_mhmrentiva_dropoff_time', true) ?: get_post_meta($booking_id, '_mhmrentiva_end_time', true) ?: '23:59';

				if (! $pickup_date || ! $dropoff_date) {
					continue;
				}

				$start_ts = self::parse_datetime_to_timestamp($pickup_date, $pickup_time);
				$end_ts   = self::parse_datetime_to_timestamp($dropoff_date, $dropoff_time);

				if (! $start_ts || ! $end_ts) {
					continue;
				}

				// Note: Cache should NOT be invalidated on read operations - only when booking is created/updated

				// Check for overlap (exclude current booking from check)
				// Note: For existing bookings, we should check if dates have changed
				// For now, we'll do a basic check - if booking status is cancelled, remove from cart
				$booking_status = get_post_meta($booking_id, '_mhmrentiva_status', true);
				if ($booking_status === 'cancelled') {
					$vehicle_title = get_the_title($vehicle_id);
					\wc_add_notice(
						sprintf(
							/* translators: %s: Vehicle title */
							__('Sorry, booking for vehicle "%s" has been cancelled. Please select another vehicle.', 'mhm-rentiva'),
							$vehicle_title
						),
						'error'
					);
					$cart->remove_cart_item($cart_item['key']);
				}
			}
		}
	}

	/**
	 * ⭐ Validate checkout availability (runs BEFORE payment processing)
	 * CRITICAL: This prevents payment from being processed if vehicle is no longer available
	 */
	public static function validate_checkout_availability()
	{
		/** @var mixed $cart */
		$cart = ( function_exists('WC') && isset(\WC()->cart) ) ? \WC()->cart : null;

		if (! $cart) {
			return;
		}

		$seen   = array();
		$places = array();
		foreach ($cart->get_cart() as $cart_item) {
			// Check pending booking (from cart data) - MOST IMPORTANT CHECK
			if (isset($cart_item['mhmrentiva_booking_data']) && isset($cart_item['mhmrentiva_booking_pending']) && $cart_item['mhmrentiva_booking_pending']) {
				$booking_data = $cart_item['mhmrentiva_booking_data'];
				if (BookingResources::is_named($booking_data)) {
					$refusal = self::named_line_refusal($booking_data, $places);
					if (null !== $refusal) {
						\wc_add_notice($refusal['message'], 'error');
					}
					continue;
				}

				$vehicle_id = (int) ( $booking_data['vehicle_id'] ?? 0 );

				if (! $vehicle_id) {
					continue;
				}

				// ⭐ This error STOPS checkout -- no payment is taken for a rental
				// of a transfer-only vehicle, nor for a sample.
				$vehicle_refusal = self::vehicle_refusal($booking_data, $vehicle_id);
				if (null !== $vehicle_refusal) {
					\wc_add_notice($vehicle_refusal, 'error');
					continue;
				}

				// The rental rules: refused here, before payment, never after.
				$rule_refusal = self::rental_rule_refusal($booking_data);
				if (null !== $rule_refusal) {
					\wc_add_notice($rule_refusal, 'error');
					continue;
				}

				// Parse dates to timestamps
				$start_ts = self::parse_datetime_to_timestamp($booking_data['pickup_date'], $booking_data['pickup_time'] ?? '00:00');
				$end_ts   = self::parse_datetime_to_timestamp($booking_data['dropoff_date'], $booking_data['dropoff_time'] ?? '23:59');

				if (! $start_ts || ! $end_ts) {
					\wc_add_notice(
						__('Invalid booking dates. Please try again.', 'mhm-rentiva'),
						'error'
					);
					continue;
				}

				// The cart clashing with itself (a cart saved before PR-B): say
				// so, instead of blaming another customer.
				if (self::overlaps_own_cart_line($seen, $vehicle_id, $start_ts, $end_ts)) {
					\wc_add_notice(self::own_cart_clash_notice($vehicle_id), 'error');
					continue;
				}
				$seen[ $vehicle_id ][] = array( $start_ts, $end_ts );

				// Advisory checkout-time validation: an uncached, real-time read so
				// the customer is told at checkout rather than after paying. It is
				// NOT atomic and takes no lock (no transaction is open here). The
				// authoritative locked check runs in create_booking_from_data().
				// A retried order's own booking is not a conflict.
				$overlaps = \MHMRentiva\Admin\Booking\Helpers\Util::count_overlaps_locked($vehicle_id, $start_ts, $end_ts, self::own_booking_of_cart_line($booking_data));
				if (null === $overlaps) {
					\wc_add_notice(self::availability_unknown_notice(), 'error');
				} elseif ($overlaps > 0) {
					$pickup_date  = wp_date(get_option('date_format'), $start_ts);
					$dropoff_date = wp_date(get_option('date_format'), $end_ts);

					// ⭐ This error will STOP checkout process - NO PAYMENT WILL BE PROCESSED
					\wc_add_notice(self::booked_meanwhile_notice(get_the_title($vehicle_id), $start_ts, $end_ts), 'error');

					// Left at warning() deliberately -- the
					// customer already sees the wc_add_notice() error above,
					// on the checkout page, before checkout can even
					// complete. This entry is a supplementary debug trace
					// for the same event, not the only record of it.
					// Log for debugging
					AdvancedLogger::warning(
						'Checkout validation failed - vehicle no longer available',
						array(
							'vehicle_id' => $vehicle_id,
							'dates'      => $pickup_date . ' - ' . $dropoff_date,
						),
						AdvancedLogger::CATEGORY_BOOKING
					);
				}
			}
			// Check existing booking
			elseif (isset($cart_item['mhmrentiva_booking_id'])) {
				$booking_id = (int) $cart_item['mhmrentiva_booking_id'];
				$vehicle_id = (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true);

				$refusal = self::named_booking_refusal($booking_id);
				if (null !== $refusal) {
					\wc_add_notice($refusal['message'], 'error');
					continue;
				}
				if (! $vehicle_id) {
					continue;
				}

				// Check if booking was cancelled
				$booking_status = get_post_meta($booking_id, '_mhmrentiva_status', true);
				if ($booking_status === 'cancelled') {
					$vehicle_title = get_the_title($vehicle_id);
					\wc_add_notice(
						sprintf(
							/* translators: %s: Vehicle title */
							__('Sorry, booking for vehicle "%s" has been cancelled. Please select another vehicle.', 'mhm-rentiva'),
							$vehicle_title
						),
						'error'
					);
				}
			}
		}
	}

	/**
	 * The rental state of a booking whose money came back in full.
	 *
	 * The booking status describes the rental, `_mhmrentiva_payment_status` the
	 * money (see CancellationInitiatesRefundTest). A completed rental refunded in
	 * full is 'refunded', as before. A rental that has not started -- confirmed,
	 * pending, awaiting payment -- will not happen: it is cancelled, which
	 * releases its dates. Asking for 'refunded' there failed silently
	 * (Status::can_transition() allows it only from 'completed') and the
	 * paid-back booking went on holding the car.
	 *
	 * A rental in progress is left as it is: the car is with the customer, so
	 * its dates must stay held -- releasing them would let the same car be sold
	 * again for days it is out. The operator closes it. Anything already closed
	 * is left alone too.
	 */
	private static function settle_fully_refunded_rental(int $booking_id): void
	{
		if (PayAtPickup::is_marked($booking_id)) {
			PickupPayment::close_refunded_rental($booking_id);
			return;
		}

		$current = Status::get($booking_id);

		if (Status::COMPLETED === $current) {
			Status::update_status($booking_id, Status::REFUNDED, get_current_user_id());
			return;
		}

		$not_started = array( Status::PENDING_PAYMENT, Status::PENDING, Status::CONFIRMED );
		if (in_array($current, $not_started, true) && Status::can_transition($current, Status::CANCELLED)) {
			// The refund mail (RefundNotifications, sent for this same refund) is
			// the customer's notice: no second "booking cancelled" on top of it.
			// Admin notices are untouched.
			\MHMRentiva\Admin\Emails\Notifications\BookingNotifications::with_customer_cancel_notice_owned(
				$booking_id,
				static fn() => Status::update_status($booking_id, Status::CANCELLED, get_current_user_id())
			);
		}
	}

	/**
	 * ⭐ Handle WooCommerce order refund (when refund is actually created)
	 * This hook is triggered when a refund is created in WooCommerce
	 *
	 * @param int   $refund_id Refund ID
	 * @param array $args Refund arguments
	 */
	public static function handle_order_refunded(int $refund_id, array $args): void
	{
		if (! class_exists('WooCommerce')) {
			return;
		}

		// WooCommerce fires this with 0 for a refund it could not save.
		if ($refund_id <= 0) {
			return;
		}

		$order_id = (int) ( $args['order_id'] ?? 0 );
		if (! $order_id) {
			return;
		}

		$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
		if (! $order) {
			return;
		}

		// Get booking ID from order
		$booking_id = self::get_booking_id_from_order($order);
		if (! $booking_id) {
			return;
		}

		$targets = array( $booking_id => null );
		if ($order instanceof \WC_Order && PaymentState::orderCarriesOtherItems($order, $booking_id)) {
			$targets = self::shared_refund_targets($order, $refund_id, $booking_id, ! empty($args['refund_payment']));
		}

		foreach ($targets as $target_id => $share) {
			// It was opened again without this order.
			if (self::has_left_order($target_id, (int) $order_id)) {
				continue;
			}
			// Payment-history scope (PaymentView): the refund's meta writes below
			// run inside it; the body is its own method so every early return
			// still closes the scope.
			$scope = PaymentView::begin($target_id);
			try {
				if (PayAtPickup::is_marked($target_id)) {
					self::apply_order_refund_to_request($refund_id, $args, $order, $order_id, $target_id, $share);
				} else {
					self::apply_order_refund_to_booking($refund_id, $args, $order, $order_id, $target_id, $share);
				}
			} finally {
				PaymentView::end($scope);
			}
		}
	}

	/**
	 * Not known counts as "still on it": WooCommerce deletes a refund whose hook
	 * throws, also one the payment method has sent already.
	 */
	private static function has_left_order(int $booking_id, int $order_id): bool
	{
		try {
			return SharedUnpaidOrder::has_left($booking_id, $order_id);
		} catch (\RuntimeException $e) {
			return false;
		}
	}

	/**
	 * The bookings a refund on a shared order belongs to, with what it gave
	 * each of them back, in minor units.
	 *
	 * A refund made line by line belongs to the bookings whose lines it names,
	 * not to the one booking the order happens to name; a line of another
	 * product belongs to none. Money the lines do not explain -- a refund of
	 * an amount alone, or of more than its lines -- is recorded on no booking
	 * and the bookings are put up for review; unless the refund empties the
	 * order: every booking's money is then back.
	 *
	 * The amount is what was not recorded on the booking yet, so a refund
	 * deleted and entered again is not announced twice. An amount of 0 is a
	 * record to bring up to date, with no new money to announce. `auto` is the
	 * part of it the payment method sent back itself.
	 *
	 * An order from before line ids says nothing about its lines: the refund
	 * is then the order's own booking's, as before (null).
	 *
	 * @return array<int, array{amount: int, auto: int}|null>
	 */
	private static function shared_refund_targets(\WC_Order $order, int $refund_id, int $booking_id, bool $by_gateway): array
	{
		$bookings = CancelledOrderRefundReview::booking_ids($order);
		$refund   = wc_get_order($refund_id);
		if (array() === $bookings || ! $refund instanceof \WC_Order_Refund) {
			return array( $booking_id => null );
		}

		$shares = PaymentState::refundByBooking($order, $refund);
		unset($shares[0]);
		$shares = array_filter($shares);

		// One that was opened again without this order has nothing to do with it.
		$stays    = static fn(int $id): bool => ! self::has_left_order($id, $order->get_id());
		$bookings = array_values(array_filter($bookings, $stays));
		$shares   = array_filter($shares, $stays, ARRAY_FILTER_USE_KEY);

		$emptied = Money::toMinor($order->get_remaining_refund_amount()) <= 0;
		foreach ($emptied ? $bookings : array_keys($shares) as $id) {
			$state    = PaymentState::forBooking($id);
			$recorded = (int) get_post_meta($id, '_mhmrentiva_refunded_amount', true);
			$on_lines = $shares[ $id ] ?? 0;
			$new      = $emptied ? $on_lines + min(PaymentState::unassignedRefund($order), max(0, self::given_back_now($order, $refund, $id) - $on_lines)) : $on_lines;
			// Only a refund deleted since can have been announced already. The
			// recorded total is not asked otherwise: up to 6.7.1 it was that of
			// the whole order. A booking paid in two currencies has no total.
			// One paid at pickup leaves a deleted refund out itself (PickupPayment).
			if (! $state->isMixedCurrency() && ! PayAtPickup::is_marked($id) && self::has_deleted_refund($id)) {
				$new = min($new, max(0, $state->ownRefunded() - $recorded));
			}
			if ($emptied && 0 === $new && ( 'refunded' === (string) get_post_meta($id, '_mhmrentiva_payment_status', true) || ( ! $state->isMixedCurrency() && $state->ownPaid() <= 0 ) )) {
				unset($shares[ $id ]);
				continue;
			}

			$auto          = self::sent_by_gateway($order, $refund, $new, $on_lines, $by_gateway);
			$shares[ $id ] = array(
				'amount' => null === $auto ? 0 : $new,
				'auto'   => (int) $auto,
			);
			if (null === $auto) {
				self::flag_for_unassigned_refund($id);
			}
		}

		if (! $emptied) {
			$unassigned = PaymentState::unassignedRefund($order) - PaymentState::unassignedRefund($order, $refund_id);
			if ($unassigned > 0) {
				self::flag_unassigned_refund($order, $bookings, $unassigned);
			}
		}

		return array_filter(
			$shares,
			static fn(int $id): bool => 'mhmrentiva_booking' === get_post_type($id),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Was a refund recorded on this booking deleted afterwards?
	 */
	private static function has_deleted_refund(int $booking_id): bool
	{
		foreach ( get_post_meta($booking_id, '_mhmrentiva_refund_txn_id', false) as $id) {
			// Money given back outside an order has an id of another form.
			if (is_string($id) && ctype_digit($id) && ! wc_get_order( (int) $id) instanceof \WC_Order_Refund) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the refund that empties a shared order gave back to one of its
	 * bookings, in minor units: the booking's lines, and the money earlier
	 * refunds left on no booking.
	 */
	private static function given_back_now(\WC_Order $order, \WC_Order_Refund $refund, int $booking_id): int
	{
		$part   = PaymentState::shareOf($order, $booking_id);
		$before = 0;
		foreach ($order->get_refunds() as $other) {
			if ( (int) $other->get_id() !== (int) $refund->get_id()) {
				$before += PaymentState::refundByBooking($order, $other)[ $booking_id ] ?? 0;
			}
		}

		return max(0, $part['refunded'] - max(0, $before));
	}

	/**
	 * How much of what a booking got back the payment method sent itself, in
	 * minor units; null when nobody can tell.
	 *
	 * The booking's own lines went the way of this refund. The rest is money
	 * refunds without a line gave back, this one or earlier ones, and went
	 * their way: saying "transfer it by hand" about money the bank has sent
	 * already would send it twice. Null when those went both ways.
	 *
	 * @param int $on_lines What this refund names on the booking's lines.
	 */
	private static function sent_by_gateway(\WC_Order $order, \WC_Order_Refund $refund, int $amount, int $on_lines, bool $by_gateway): ?int
	{
		$on_lines = max(0, min($amount, $on_lines));
		$rest     = $amount - $on_lines;
		$ways     = array();
		if ($rest > 0) {
			$unassigned = PaymentState::unassignedRefund($order);
			foreach ($order->get_refunds() as $any) {
				$id = (int) $any->get_id();
				if ($unassigned > PaymentState::unassignedRefund($order, $id)) {
					$ways[] = $id === (int) $refund->get_id() ? $by_gateway : (bool) $any->get_refunded_payment();
				}
			}
			$ways = array_values(array_unique($ways));
			if (count($ways) > 1) {
				return null;
			}
		}

		return ( $by_gateway ? $on_lines : 0 ) + ( ( $ways[0] ?? $by_gateway ) ? $rest : 0 );
	}

	/**
	 * Put a booking up for refund review because money left its shared order
	 * without saying whose it was, or which way it went.
	 */
	private static function flag_for_unassigned_refund(int $booking_id): void
	{
		if (! CancelledOrderRefundReview::is_live_booking($booking_id)) {
			return;
		}

		$scope = PaymentView::begin($booking_id);
		try {
			\MHMRentiva\Admin\Payment\Core\RefundReview::flag($booking_id, \MHMRentiva\Admin\Payment\Core\RefundStatus::REASON_REFUND_UNASSIGNED);
		} finally {
			PaymentView::end($scope);
		}
	}

	/**
	 * Money left a shared order and no line says whose it was: say so on the
	 * order, and put its bookings that still hold money up for refund review,
	 * so that a refund mirrored from a gateway is not left to a note nobody
	 * reads.
	 *
	 * The way out is written with care: the money may really have been sent,
	 * so the record is entered again with the button that sends none.
	 *
	 * @param int[] $bookings
	 */
	private static function flag_unassigned_refund(\WC_Order $order, array $bookings, int $unassigned): void
	{
		$order->add_order_note(
			sprintf(
				/* translators: %s: amount with currency. */
				__('%s of this refund is not explained by an order line, and the order holds more than one item, so it was recorded on no booking. The bookings of this order were put up for refund review. If the money was for one of them, delete this refund and enter it again on the line of that booking, with the manual refund button: it sends no money a second time.', 'mhm-rentiva'),
				number_format_i18n( (float) Money::toMajor($unassigned), Money::decimals()) . ' ' . strtoupper($order->get_currency())
			)
		);

		foreach ($bookings as $id) {
			if (PaymentState::shareOf($order, $id)['left'] <= 0) {
				continue;
			}
			self::flag_for_unassigned_refund($id);
		}
	}

	/**
	 * The booking half of handle_order_refunded(), inside the caller's payment
	 * scope.
	 *
	 * @param array<string, mixed> $args
	 * @param \WC_Order            $order
	 * @param int|string           $order_id
	 * @param array{amount: int, auto: int}|null $share What this refund gave
	 *                                       back to this booking (minor units) when
	 *                                       the order is shared, and how much of it
	 *                                       the payment method sent itself; null: the
	 *                                       order is read as a whole.
	 */
	private static function apply_order_refund_to_booking(int $refund_id, array $args, $order, $order_id, int $booking_id, ?array $share = null): void
	{
		$currency = $order->get_currency();

		// The refund figures come from PaymentState, not from this one order.
		// A deposit booking has two paid orders; writing $order's own
		// get_total_refunded() here overwrote the booking's record with half of
		// it, and the second refund erased the first. PaymentState::refunded()
		// is the sum across the set, so this write is absolute and idempotent
		// no matter which order fired the hook or how many times.
		$state = PaymentState::forBooking($booking_id);

		if (in_array($order_id, $state->orders(), true)) {
			// The booking's own money: in a shared order, its own lines only.
			$recorded_refunded = $state->ownRefunded();
			$fully_refunded    = $state->isOwnFullyRefunded();
		} else {
			// This order reached the booking through get_booking_id_from_order()
			// (order meta, or an item's), but PaymentState::resolvePaidOrders()
			// -- which for a booking collected at pickup follows
			// _mhmrentiva_woocommerce_order_id, _mhmrentiva_remaining_order_id
			// and the booking's remaining-payment orders only -- does not know
			// this order exists, so it is never in $state->orders() and never
			// contributes to $state->refunded(). Substituting this order's
			// own figure for $state->refunded() (as an earlier version of
			// this fallback did) discarded every OTHER order's refund --
			// the very defect this branch is meant to guard against, recreated inside it.
			// Adding this order's own total on top instead keeps the
			// resolvable legs' contribution alongside this one -- for a
			// SINGLE invisible leg. With two or more invisible orders this
			// fallback still can't see any invisible order other than the
			// one that fired it, so a second invisible leg's own event
			// would still discard the first invisible leg's contribution;
			// that is left unfixed here, not claimed fixed.
			AdvancedLogger::error(
				'Refunded order is not resolvable through PaymentState; booking-level refund figures may be incomplete',
				array(
					'booking_id' => $booking_id,
					'order_id'   => $order_id,
				),
				AdvancedLogger::CATEGORY_PAYMENT
			);

			// $state->refunded() is NOT a peer running total when
			// $state->orders() is empty: PaymentState::resolveOfflineChannel()
			// opens in that case (PaymentState.php :195-201) and refunded()
			// reads back _mhmrentiva_refunded_amount itself -- the very meta
			// this line is about to overwrite. Adding this order's own total
			// on top of THAT is read-modify-write accumulation on every
			// refund of this order: previous + running_total, growing
			// without bound (three successive partial refunds of one
			// invisible 40 order would record 1500, then 4500, then 8500,
			// against a true 4000) -- the exact double-write shape this
			// logic exists to remove. So the pure case uses this order's own
			// total alone, same as the earlier fallback.
			//
			// Trade-off, stated rather than left implicit: if this same
			// booking ALSO carries an offline refund in that same meta key
			// (Service::finish()'s channel), the pure-case branch drops it,
			// because it no longer adds $state->refunded() (which is what
			// would have read that offline figure back). The alternative --
			// adding $state->refunded() in the pure case too -- doubles
			// every WooCommerce refund on this order after the first, which
			// is strictly worse: an offline refund can only be lost once,
			// while an unboundedly growing WooCommerce figure is precisely
			// the bug this task exists to remove.
			$this_order        = PaymentState::shareOf($order, $booking_id);
			$recorded_refunded = array() === $state->orders()
				? $this_order['refunded']
				: $state->ownRefunded() + $this_order['refunded'];

			// Terminal-status authority is granted here ONLY when this
			// invisible order is the booking's ENTIRE known WooCommerce
			// presence ($state->orders() === []) -- the shape
			// RefundUnresolvableOrderFallbackTest covers. A mixed booking,
			// with one resolvable leg and one invisible, must not let this
			// order's own totals decide 'refunded' for the whole booking:
			// that is the same terminal mid-walk shape already removed from
			// handle_order_status_change() and this hook's main branch,
			// re-created one level down inside this fallback.
			//
			// Deferring to $state->isFullyRefunded() in the mixed case is
			// the best available answer, not a proven-safe one: it is blind
			// to this order's paid AND refunded contribution, so if the
			// resolvable legs alone are already fully refunded it reports
			// true regardless of what this invisible leg still owes -- a
			// resolvable 70/70 next to an invisible 30-paid/10-refunded
			// reports fully refunded with 20 still outstanding. That
			// specific flip is not newly reachable here: PaymentState is
			// blind to this order everywhere, including the main branch
			// above, so the resolvable leg alone already marks the booking
			// refunded before this fallback ever runs. What deferring
			// avoids is THIS fallback adding a second, independent way to
			// reach the same terminal write from one order's own totals.
			$fully_refunded = array() === $state->orders()
				? $this_order['refunded'] >= $this_order['paid']
				: $state->isOwnFullyRefunded();
		}

		update_post_meta($booking_id, '_mhmrentiva_refunded_amount', $recorded_refunded);
		update_post_meta($booking_id, '_mhmrentiva_payment_currency', $currency);

		if ($fully_refunded) {
			update_post_meta($booking_id, '_mhmrentiva_payment_status', 'refunded');
			self::settle_fully_refunded_rental($booking_id);
		} else {
			update_post_meta($booking_id, '_mhmrentiva_payment_status', 'partially_refunded');
		}

		// Save refund transaction ID
		$refund = function_exists('wc_get_order') ? call_user_func('wc_get_order', $refund_id) : false;
		if ($refund) {
			$refund_reason = $refund->get_reason() ?: '';
			add_post_meta($booking_id, '_mhmrentiva_refund_txn_id', (string) $refund_id);
			update_post_meta($booking_id, '_mhmrentiva_refund_reason', wp_slash($refund_reason));
		}

		self::announce_order_refund($refund_id, $args, $order, $order_id, $booking_id, $share, $fully_refunded, $refund);
		\MHMRentiva\Admin\Payment\Refunds\Service::settleOutside($booking_id);
	}

	/**
	 * A refund on the order of a rental that is paid at pickup. The order is not
	 * the record of its money, so what this refund gave back is added to the
	 * booking's own record (PickupPayment).
	 *
	 * @param array<string, mixed>                $args
	 * @param array{amount: int, auto: int}|null $share
	 */
	private static function apply_order_refund_to_request(int $refund_id, array $args, \WC_Order $order, int $order_id, int $booking_id, ?array $share): void
	{
		$refund = wc_get_order($refund_id);
		if (! $refund instanceof \WC_Order_Refund) {
			return;
		}

		$fully_refunded = PickupPayment::refund_from_order($booking_id, $order, $refund_id, $share['amount'] ?? Money::toMinor( (float) $refund->get_amount()));
		if (null === $fully_refunded) {
			return;
		}

		update_post_meta($booking_id, '_mhmrentiva_payment_currency', $order->get_currency());
		update_post_meta($booking_id, '_mhmrentiva_refund_reason', wp_slash( (string) $refund->get_reason()));
		if ($fully_refunded) {
			self::settle_fully_refunded_rental($booking_id);
		}

		self::announce_order_refund($refund_id, $args, $order, $order_id, $booking_id, $share, $fully_refunded, $refund);
	}

	/**
	 * Tell the customer about a refund entered on the order, and log it.
	 *
	 * @param array<string, mixed>                $args
	 * @param array{amount: int, auto: int}|null $share
	 * @param \WC_Order_Refund|mixed             $refund
	 */
	private static function announce_order_refund(int $refund_id, array $args, $order, $order_id, int $booking_id, ?array $share, bool $fully_refunded, $refund): void
	{
		$currency = $order->get_currency();

		// Kept only for the activity-log entry below, which records what THIS
		// WooCommerce order's own refund total is -- not the booking-wide figure
		// PaymentState now owns.
		$refund_amount = $order->get_total_refunded();

		// One e-mail per refund OPERATION, not per WooCommerce refund object.
		// While Service is walking a booking's orders it owns the message and
		// sends it once at the end; a refund created from WooCommerce's own
		// order screen has no operation behind it, so this hook owns it.
		if (( null === $share || $share['amount'] > 0 )
			&& ! \MHMRentiva\Admin\Payment\Refunds\Service::isRefundInFlight($booking_id)
			&& class_exists('\MHMRentiva\Admin\Emails\Notifications\RefundNotifications')) {
			try {
				// Mirrors the write above -- not a second, independently-derived
				// comparison -- for both branches above (PaymentState-resolvable
				// or the per-order fallback).
				$payment_status = $fully_refunded ? 'refunded' : 'partially_refunded';
				$refund_reason  = $refund ? $refund->get_reason() : '';

				// WooCommerce passes the operator's own gateway-vs-manual choice
				// straight through as 'refund_payment' -- its admin AJAX handler
				// sets this from the "Refund via gateway" vs "Refund manually"
				// toggle the operator picked on the order screen. A missing key
				// means no gateway refund was requested, so MODE_MANUAL is the
				// fail-safe reading -- the same direction
				// RefundValidator::modeForOrder() already defaults to when it
				// cannot ask the gateway at all.
				$mode = ( $args['refund_payment'] ?? false )
					? \MHMRentiva\Admin\Payment\Refunds\RefundValidator::MODE_AUTO
					: \MHMRentiva\Admin\Payment\Refunds\RefundValidator::MODE_MANUAL;

				// The template speaks of ONE event ("a refund of {amount} has
				// been processed"), so the mail needs THIS refund's own amount,
				// not $recorded_refunded -- the booking's CUMULATIVE refunded
				// total, which is correct for the meta write above but wrong
				// here: a second refund of 30 after an earlier 40 would report
				// 70, an amount that never moved in this event. get_amount() on
				// the WC_Order_Refund is this refund object's own figure alone
				// (WC 11.0.1 wc-order-functions.php :583-588 -- the positive
				// value wc_create_refund() stored as 'amount', validated against
				// the order's remaining balance, never against another refund's),
				// so a second 30 reports 30 here, not 70. The Service path
				// (Service.php :338) already passes the operation's own amount;
				// this brings the WooCommerce-screen path to the same meaning.
				if ( ! $refund ) {
					// wc_get_order($refund_id) returning false here means
					// WooCommerce cannot reload the very refund object that fired
					// this hook a moment ago -- practically unreachable. There is
					// no other source for 'this refund's own amount': falling back
					// to $recorded_refunded would silently reintroduce the
					// cumulative-vs-single bug this fix removes, so the mail is
					// skipped -- caught below and logged -- instead of showing the
					// customer a number for a refund this code could not confirm.
					throw new \RuntimeException( 'Refund order object unavailable for amount calculation' );
				}

				$this_refund_amount_kurus = $share['amount'] ?? Money::toMinor( (float) $refund->get_amount() );

				// In a shared order the money may have left with an earlier
				// refund, by another way than this one (sent_by_gateway()).
				$auto_kurus = 0;
				if (null !== $share) {
					$auto_kurus = $share['auto'];
					$mode       = $auto_kurus >= $share['amount']
						? \MHMRentiva\Admin\Payment\Refunds\RefundValidator::MODE_AUTO
						: \MHMRentiva\Admin\Payment\Refunds\RefundValidator::MODE_MANUAL;
				}

				\MHMRentiva\Admin\Emails\Notifications\RefundNotifications::notify(
					$booking_id,
					$this_refund_amount_kurus,
					$currency,
					$payment_status,
					$refund_reason,
					$mode,
					$auto_kurus,
					null === $share ? 0 : $this_refund_amount_kurus - $auto_kurus
				);
			} catch (\Throwable $e) {
				AdvancedLogger::error(
					'Refund notification error',
					array(
						'booking_id' => $booking_id,
						'exception'  => $e->getMessage(),
					),
					AdvancedLogger::CATEGORY_PAYMENT
				);
			}
		}

		// Add log
		$logs   = get_post_meta($booking_id, '_mhmrentiva_booking_logs', true) ?: array();
		$logs[] = array(
			'action'    => 'wc_refund_created',
			'timestamp' => current_time('mysql'),
			'user_id'   => get_current_user_id() ?: 0,
			'data'      => array(
				'order_id'      => $order_id,
				'refund_id'     => $refund_id,
				'refund_amount' => $refund_amount,
				'currency'      => $currency,
			),
		);
		// Rewritten whole; slashed so older rows keep their backslashes.
		update_post_meta($booking_id, '_mhmrentiva_booking_logs', wp_slash($logs));
	}

	/**
	 * ⭐ Get booking ID from WooCommerce order
	 *
	 * @param mixed $order WooCommerce order object
	 * @return int|null Booking ID or null if not found
	 */
	private static function get_booking_id_from_order($order): ?int
	{
		// First check order meta
		$booking_id = (int) $order->get_meta('_mhmrentiva_booking_id');
		if ($booking_id > 0) {
			return $booking_id;
		}

		// Check order items
		$items = $order->get_items();
		foreach ($items as $item) {
			$booking_id = (int) $item->get_meta('_mhmrentiva_booking_id');
			if ($booking_id > 0) {
				return $booking_id;
			}
		}

		return null;
	}

	// ⭐ PaymentGatewayInterface implementation methods

	/**
	 * Check if this payment gateway is available/active
	 *
	 * @return bool True if gateway is available
	 */
	public function is_available(): bool
	{
		return class_exists('WooCommerce');
	}

	/**
	 * Get gateway name/identifier
	 *
	 * @return string Gateway identifier
	 */
	public function get_gateway_name(): string
	{
		return 'woocommerce';
	}

	/**
	 * Get gateway display name
	 *
	 * @return string Human-readable gateway name
	 */
	public function get_display_name(): string
	{
		return __('WooCommerce', 'mhm-rentiva');
	}

	/**
	 * Add booking data to payment system (cart, session, etc.)
	 *
	 * @param array<string, mixed> $booking_data Booking data array
	 * @param float                $amount Amount to charge
	 * @return bool True on success, false on failure
	 */
	public function add_booking_to_payment(array $booking_data, float $amount): bool
	{
		return self::add_booking_data_to_cart($booking_data, $amount);
	}

	/**
	 * Get payment/checkout URL
	 *
	 * Implements PaymentGatewayInterface::get_checkout_url()
	 *
	 * @return string URL to redirect user for payment
	 */
	public function get_checkout_url(): string
	{
		if (! function_exists('wc_get_checkout_url')) {
			return '';
		}
		return wc_get_checkout_url();
	}

	/**
	 * Process payment for a booking
	 *
	 * @param int                  $booking_id Booking ID
	 * @param float                $amount Payment amount
	 * @param array<string, mixed> $payment_data Additional payment data
	 * @return array<string, mixed> Payment result with 'success', 'message', 'transaction_id', etc.
	 */
	public function process_payment(int $booking_id, float $amount, array $payment_data = array()): array
	{
		// With WooCommerce, payment is processed by WC itself.
		// We just ensure the order exists and is linked to the booking.
		if ($booking_id <= 0) {
			return array(
				'success' => false,
				'message' => __('Invalid booking ID.', 'mhm-rentiva'),
			);
		}

		// Check if order already exists for this booking
		$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::resolve_wc_order_id( (int) $booking_id);
		if ($order_id > 0) {
			$order = function_exists('wc_get_order') ? call_user_func('wc_get_order', $order_id) : false;
			if ($order && $order->is_paid()) {
				return array(
					'success'        => true,
					'message'        => __('Payment already processed by WooCommerce.', 'mhm-rentiva'),
					'transaction_id' => (string) $order_id,
				);
			}
		}

		// If no order exists, add booking to cart and redirect to checkout
		$booking_data = array(
			'booking_id'   => $booking_id,
			'vehicle_id'   => (int) get_post_meta($booking_id, '_mhmrentiva_vehicle_id', true),
			'pickup_date'  => get_post_meta($booking_id, '_mhmrentiva_pickup_date', true),
			'dropoff_date' => get_post_meta($booking_id, '_mhmrentiva_dropoff_date', true),
			'payment_type' => get_post_meta($booking_id, '_mhmrentiva_payment_type', true) ?: 'deposit',
		);

		if (self::add_booking_data_to_cart($booking_data, $amount)) {
			return array(
				'success'      => true,
				'message'      => __('Redirecting to checkout...', 'mhm-rentiva'),
				'redirect_url' => $this->get_checkout_url(),
			);
		}

		return array(
			'success' => false,
			'message' => __('Failed to add booking to cart.', 'mhm-rentiva'),
		);
	}

	/**
	 * Validate payment data before processing
	 *
	 * @param array<string, mixed> $payment_data Payment data to validate
	 * @return array<string, mixed> Validation result with 'valid' (bool) and 'errors' (array)
	 */
	public function validate_payment_data(array $payment_data): array
	{
		$errors = array();

		// Check if WooCommerce is available
		if (! class_exists('WooCommerce')) {
			$errors[] = __('WooCommerce is not installed or activated.', 'mhm-rentiva');
		}

		// Validate booking data if present
		if (isset($payment_data['booking_id'])) {
			$booking_id = (int) $payment_data['booking_id'];
			if ($booking_id <= 0 || ! get_post($booking_id)) {
				$errors[] = __('Invalid booking ID.', 'mhm-rentiva');
			}
		}

		// Validate amount
		if (isset($payment_data['amount'])) {
			$amount = (float) $payment_data['amount'];
			if ($amount <= 0) {
				$errors[] = __('Invalid payment amount.', 'mhm-rentiva');
			}
		}

		return array(
			'valid'  => empty($errors),
			'errors' => $errors,
		);
	}

	/**
	 * The billing grid of a booking's checkout (`Odeme`): name, country
	 * and city, district and postcode, street, phone and email. Priority and
	 * column of each field; reorder_checkout_fields() writes the same values.
	 */
	private const BOOKING_ADDRESS_LAYOUT = array(
		'first_name' => array( 10, 'form-row-first' ),
		'last_name'  => array( 11, 'form-row-last' ),
		'country'    => array( 20, 'form-row-first' ),
		'state'      => array( 21, 'form-row-last' ),
		'city'       => array( 30, 'form-row-first' ),
		'postcode'   => array( 31, 'form-row-last' ),
		'address_1'  => array( 40, 'form-row-wide' ),
		'phone'      => array( 50, 'form-row-first' ),
		'email'      => array( 51, 'form-row-last' ),
	);

	/**
	 * WooCommerce's address-i18n.js re-sorts and re-columns the address fields
	 * from the country locale as soon as the country is known, which undid the
	 * order reorder_checkout_fields() prints (the email landed between street
	 * and postcode). The locale of a booking's checkout carries the same order.
	 *
	 * @param mixed $locale One locale (default) or all of them, keyed by country.
	 * @return mixed
	 */
	public static function booking_address_locale($locale)
	{
		if (! is_array($locale) || ! function_exists('is_checkout') || ! is_checkout() || ! self::cart_has_booking()) {
			return $locale;
		}

		$is_one = isset($locale['first_name']) || isset($locale['address_1']) || isset($locale['country']);
		if ($is_one) {
			return self::with_booking_layout($locale, true);
		}

		foreach ($locale as $country => $fields) {
			if (is_array($fields)) {
				$locale[ $country ] = self::with_booking_layout($fields, false);
			}
		}

		return $locale;
	}

	/**
	 * @param array<string, mixed> $fields A locale's fields.
	 * @param bool                 $all    Add the fields a locale leaves out (the default locale).
	 * @return array<string, mixed>
	 */
	private static function with_booking_layout(array $fields, bool $all): array
	{
		foreach (self::BOOKING_ADDRESS_LAYOUT as $key => $layout) {
			if (! isset($fields[ $key ]) && ! $all) {
				continue;
			}
			$layout[0]         = self::contact_priority($key) ?? $layout[0];
			$field             = isset($fields[ $key ]) && is_array($fields[ $key ]) ? $fields[ $key ] : array();
			$field['priority'] = $layout[0];
			$field['class']    = array( $layout[1] );
			// The booking's phone is required (reorder_checkout_fields()); the
			// locale must not mark it optional when the country changes.
			if ('phone' === $key) {
				$field['required'] = true;
			}
			// The default locale's labels are what address-i18n.js puts back
			// for a country that sets none: the same words the form printed
			// (reorder_checkout_fields()), not WooCommerce's "Town / City".
			if ($all && isset(self::booking_address_labels()[ $key ])) {
				$field['label'] = self::booking_address_labels()[ $key ];
			}
			$fields[ $key ] = $field;
		}

		return $fields;
	}

	/**
	 * One-page booking asks for the phone and the email with the name, before
	 * the billing address.
	 */
	private static function contact_priority(string $key): ?int
	{
		$first = array(
			'phone' => 12,
			'email' => 13,
		);

		return isset($first[ $key ]) && null !== OnePageBooking::checkout_line() ? $first[ $key ] : null;
	}

	/**
	 * The labels a booking's checkout gives the address fields.
	 *
	 * @return array<string, string>
	 */
	private static function booking_address_labels(): array
	{
		return array(
			'state' => __('City', 'mhm-rentiva'),
			'city'  => __('District / Neighborhood', 'mhm-rentiva'),
		);
	}

	/**
	 * Reorder and modify checkout fields for a better UX
	 *
	 * @param array $fields
	 * @return array
	 */
	public static function reorder_checkout_fields(array $fields): array
	{
		// A rule of the booking (its phone comes from here), so any Rentiva line
		// keeps it; the shop's own orders keep their fields.
		if (! self::cart_has_booking()) {
			return $fields;
		}

		// --- ROW 1: Identity ---
		if (isset($fields['billing']['billing_first_name'])) {
			$fields['billing']['billing_first_name']['priority'] = 10;
			$fields['billing']['billing_first_name']['class']    = array( 'form-row-first' );
		}

		if (isset($fields['billing']['billing_last_name'])) {
			$fields['billing']['billing_last_name']['priority'] = 11;
			$fields['billing']['billing_last_name']['class']    = array( 'form-row-last' );
		}

		// --- ROW 2: Location Broad (Country + State/City) ---
		if (isset($fields['billing']['billing_country'])) {
			$fields['billing']['billing_country']['priority'] = 20;
			$fields['billing']['billing_country']['class']    = array( 'form-row-first' );
		}

		// State (City/Province in TR context often) - Right
		if (isset($fields['billing']['billing_state'])) {
			$fields['billing']['billing_state']['priority'] = 21;
			$fields['billing']['billing_state']['class']    = array( 'form-row-last' );
			$fields['billing']['billing_state']['label']    = self::booking_address_labels()['state'];
		}

		// --- ROW 3: Location Specific (City/District + Postcode) ---
		// City (District in TR context often) - Left
		if (isset($fields['billing']['billing_city'])) {
			$fields['billing']['billing_city']['priority'] = 30;
			$fields['billing']['billing_city']['class']    = array( 'form-row-first' );
			$fields['billing']['billing_city']['label']    = self::booking_address_labels()['city'];
		}

		if (isset($fields['billing']['billing_postcode'])) {
			$fields['billing']['billing_postcode']['priority'] = 31;
			$fields['billing']['billing_postcode']['class']    = array( 'form-row-last' );
		}

		// --- ROW 4: Street Details (Single Line) ---
		if (isset($fields['billing']['billing_address_1'])) {
			$fields['billing']['billing_address_1']['priority'] = 40;
			$fields['billing']['billing_address_1']['class']    = array( 'form-row-wide' );
		}

		// Remove Address 2 (Apartment) entirely
		if (isset($fields['billing']['billing_address_2'])) {
			unset($fields['billing']['billing_address_2']);
		}

		// --- ROW 5: Contact ---
		if (isset($fields['billing']['billing_phone'])) {
			$fields['billing']['billing_phone']['priority'] = self::contact_priority('phone') ?? 50;
			$fields['billing']['billing_phone']['class']    = array( 'form-row-first' );
			$fields['billing']['billing_phone']['required'] = true; // ⭐ FORCE REQUIRED
		}

		if (isset($fields['billing']['billing_email'])) {
			$fields['billing']['billing_email']['priority'] = self::contact_priority('email') ?? 51;
			$fields['billing']['billing_email']['class']    = array( 'form-row-last' );
		}

		return $fields;
	}
	/**
	 * WC_Checkout::validate_posted_data() names a billing field "Billing %s" in
	 * its error notices ("Fatura Ad gerekli bir alandır."). A booking's checkout
	 * asks for the renter's details, not an invoice address, so on a cart with a
	 * booking the field's own label stands alone. Open from
	 * woocommerce_checkout_process (before validate_checkout()) to
	 * woocommerce_after_checkout_validation; the shop's own orders keep
	 * WooCommerce's wording.
	 */
	public static function open_field_label_window(): void
	{
		if (self::cart_has_booking()) {
			add_filter('gettext_with_context_woocommerce', array( self::class, 'bare_field_label' ), 10, 3);
		}
	}

	public static function close_field_label_window(): void
	{
		remove_filter('gettext_with_context_woocommerce', array( self::class, 'bare_field_label' ), 10);
	}

	/**
	 * @param mixed $translation The translated text.
	 * @param mixed $text        The source text.
	 * @param mixed $context     The context.
	 * @return mixed
	 */
	public static function bare_field_label($translation, $text, $context = '')
	{
		return 'Billing %s' === $text && 'checkout-validation' === $context ? '%s' : $translation;
	}

	/**
	 * Add "Return to Cart" link at checkout
	 */
	public static function add_return_to_cart_link(): void
	{
		// One rental or a request: beside the "Your order" heading, placed by rvs-checkout.css.
		// The one page changes the rental in place: nothing there leads back to the cart.
		if (CheckoutJourney::cart_is_rentals() && null === OnePageBooking::checkout_line()) {
			self::print_return_to_cart_link();
		}
	}

	/**
	 * A mixed or transfer cart keeps the theme's checkout, which frames the
	 * heading and the order review as one box: the link goes inside the review,
	 * above its table, where no fragment refresh replaces it.
	 */
	public static function add_return_to_cart_link_in_review(): void
	{
		if (self::cart_has_booking() && ! CheckoutJourney::cart_is_rentals()) {
			self::print_return_to_cart_link();
		}
	}

	private static function print_return_to_cart_link(): void
	{
		echo '<div class="mhm-return-cart-wrapper"><a href="' . esc_url(wc_get_cart_url()) . '" class="mhm-return-cart-link"><span aria-hidden="true">&lsaquo;</span> ' . esc_html__('Return to Cart', 'mhm-rentiva') . '</a></div>';
	}
	/**
	 * 1. Inject a Custom VAT Row before the Order Total
	 */
	public static function add_custom_tax_row_checkout(): void
	{
		if (!isset(\WC()->cart) || ! CheckoutJourney::cart_is_rentals()) {
			return;
		}

		/** @var \WC_Cart $cart */
		$cart = \WC()->cart;

		// Prices shown without tax: WooCommerce's review-order.php draws the tax
		// rows itself, and a second set would count the tax twice on screen.
		if (! $cart->display_prices_including_tax()) {
			return;
		}

		// Get all tax totals dynamically to silence static analyzer
		$tax_totals = [];
		if (is_callable([ $cart, 'get_tax_totals' ])) {
			$tax_totals = call_user_func([ $cart, 'get_tax_totals' ]);
		}

		if (empty($tax_totals)) {
			return;
		}

		foreach ($tax_totals as $code => $tax) {
			// Use WooCommerce's native translation for consistency
			// Matches source text: (incl. tax)
			$label = $tax->label . ' ' . __('(incl. tax)', 'mhm-rentiva');
			?>
			<tr class="tax-rate tax-rate-<?php echo esc_attr(sanitize_title($code)); ?> mhm-custom-tax-row">
				<th><?php echo esc_html($label); ?></th>
				<td><?php echo wp_kses_post($tax->formatted_amount); ?></td>
			</tr>
			<?php
		}
	}

	/**
	 * 2. Strip the "(includes tax)" suffix from the main Total HTML
	 *
	 * @param string $value The total html
	 * @return string Cleaned html
	 */
	public static function clean_checkout_total_html(string $value): string
	{
		// Only where add_custom_tax_row_checkout() says the same thing in a row:
		// on the cart page the suffix is the customer's only mention of tax.
		if (! function_exists('is_checkout') || ! \is_checkout() || ! CheckoutJourney::cart_is_rentals()) {
			return $value;
		}

		// The $value comes as "Price <small class='includes_tax'>...</small>"
		// We simply explode at the <small> tag and take the first part (the Price).
		$parts = explode('<small', $value);
		return $parts[0] ?? $value;
	}
}
