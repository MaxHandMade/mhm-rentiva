<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

use MHMRentiva\Admin\Core\AssetManager;
use MHMRentiva\Admin\Core\ShortcodeUrlManager;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Account\AccountController;
use MHMRentiva\Admin\Frontend\Account\WooCommerceIntegration;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The look of WooCommerce's cart, checkout, thank-you and order-pay pages: which requests
 * load rvs-checkout.css, the hooks the
 * stylesheet relies on, and the few words those pages need to match the
 * rest of the booking flow.
 *
 * Two reaches. The whole page wears the Rentiva look only on a request of
 * exactly one rental, and on the thank-you page of an order of rentals only
 * (`body.rvs-rental`, CheckoutJourney::is_rental_request()).
 * A mixed or transfer cart keeps the theme's cart and checkout; only Rentiva's
 * own parts are styled there -- its cart and review lines (`rvs-cart-line`) and
 * the payment-type card (`#mhm-booking-payment-type`, already an `.rvs-shell`).
 * The shop's own orders get neither.
 */
final class RentalCheckoutLook {

	/**
	 * The cart and review row class of a Rentiva line.
	 */
	public const LINE_CLASS = 'rvs-cart-line';

	/**
	 * The cart table's column heads for one rental, as the design names them.
	 *
	 * @var array<string, string>
	 */
	private static array $heads = array();

	public static function register(): void
	{
		add_filter('woocommerce_cart_item_class', array( self::class, 'line_class' ), 10, 2);
		add_filter('woocommerce_mini_cart_item_class', array( self::class, 'line_class' ), 10, 2);
		add_filter('woocommerce_order_item_class', array( self::class, 'order_line_class' ), 10, 2);

		add_action('woocommerce_before_cart_table', array( self::class, 'open_cart_heads' ), 10, 0);
		add_action('woocommerce_after_cart_table', array( self::class, 'close_cart_heads' ), 10, 0);
		add_action('wp_footer', array( self::class, 'close_cart_heads' ), 0, 0);

		add_action('woocommerce_cart_is_empty', array( self::class, 'render_empty_cart' ), 5, 0);
		add_filter('woocommerce_return_to_shop_redirect', array( self::class, 'return_to_shop_url' ), 10, 1);
		add_filter('woocommerce_return_to_shop_text', array( self::class, 'return_to_shop_text' ), 10, 1);

		// The page title stays WooCommerce's ("Order received"): the journey draws
		// the one "Your booking is received" heading (CheckoutJourney::render_journey()),
		// so a theme that prints its page title shows two different lines, never
		// the same heading twice.
		add_filter('woocommerce_thankyou_order_received_text', array( self::class, 'order_received_text' ), 10, 2);
		// Before WooCommerce's own bank details (WC_Gateway_BACS::thankyou_page, 10):
		// a rental that ended without a booking, or is paid, asks for no transfer.
		add_action('woocommerce_thankyou_bacs', array( self::class, 'drop_bank_details_with_nothing_to_send' ), 1, 1);
		// After WooCommerce's own bank details (WC_Gateway_BACS::thankyou_page, 10).
		add_action('woocommerce_thankyou_bacs', array( self::class, 'render_bank_transfer' ), 20, 1);
		// After the bank details in WooCommerce's own e-mail (WC_Gateway_BACS::email_instructions, 10).
		add_action('woocommerce_email_before_order_table', array( self::class, 'email_transfer_deadline' ), 20, 3);

		// The Cart block and the Mini-Cart block draw their images from the Store
		// API, which knows no vehicle: the injector runs only where they render.
		add_filter('render_block_woocommerce/cart', array( self::class, 'with_block_image_injector' ), 10, 1);
		add_filter('render_block_woocommerce/mini-cart', array( self::class, 'with_block_image_injector' ), 10, 1);
	}

	/**
	 * Load rvs-checkout.css: on a rental's own pages, on a cart or checkout that
	 * holds any Rentiva line (its parts only), and on the empty cart that
	 * points to the vehicles. Called on wp_enqueue_scripts, so it prints in the head.
	 */
	public static function enqueue_assets(): void
	{
		if (self::needs_styles()) {
			AssetManager::enqueue_rvs_checkout();
		}
	}

	private static function needs_styles(): bool
	{
		if (CheckoutJourney::is_rental_request()) {
			return true;
		}

		$on_cart     = function_exists('is_cart') && is_cart();
		$on_checkout = function_exists('is_checkout') && is_checkout()
			&& ! ( function_exists('is_order_received_page') && is_order_received_page() )
			&& ! ( function_exists('is_checkout_pay_page') && is_checkout_pay_page() );
		if (! $on_cart && ! $on_checkout) {
			return false;
		}
		if (WooCommerceBridge::cart_has_booking()) {
			return true;
		}

		return $on_cart && self::cart_is_empty() && self::empty_cart_to_vehicles();
	}

	private static function cart_is_empty(): bool
	{
		return function_exists('WC') && null !== \WC()->cart && \WC()->cart->is_empty();
	}

	/**
	 * @param mixed $class     The row's class.
	 * @param mixed $cart_item The cart line.
	 * @return mixed
	 */
	public static function line_class($class, $cart_item = null)
	{
		if (! is_string($class) || ! is_array($cart_item)) {
			return $class;
		}
		if (! isset($cart_item['mhmrentiva_booking_id']) && ! isset($cart_item['mhmrentiva_booking_data'])) {
			return $class;
		}

		return trim($class . ' ' . self::LINE_CLASS);
	}

	/**
	 * The same class on an order table's Rentiva line (thank-you, order-pay,
	 * My Account's order view): the line carries the booking or its id.
	 *
	 * @param mixed $class The row's class.
	 * @param mixed $item  The order line.
	 * @return mixed
	 */
	public static function order_line_class($class, $item = null)
	{
		if (! is_string($class) || ! ( $item instanceof \WC_Order_Item )) {
			return $class;
		}
		if ('' === (string) $item->get_meta('_mhmrentiva_booking_id', true) && ! is_array($item->get_meta('_mhmrentiva_booking_data', true))) {
			return $class;
		}

		return trim($class . ' ' . self::LINE_CLASS);
	}

	/**
	 * Column heads of one rental's cart table: the line is a rental and what it
	 * shows is what is charged now. WooCommerce prints them, and the same words
	 * as each cell's mobile label, between these two hooks.
	 */
	public static function open_cart_heads(): void
	{
		if (! CheckoutJourney::is_rental_request()) {
			return;
		}

		self::$heads = array(
			'Product'  => __('Rental', 'mhm-rentiva'),
			'Subtotal' => __('Due now', 'mhm-rentiva'),
		);
		// Nothing is charged now for a request: the line's figure stays its subtotal.
		if (array() !== RequestPages::cart_rentals()) {
			unset(self::$heads['Subtotal']);
		}
		add_filter('gettext_woocommerce', array( self::class, 'relabel_head' ), 10, 2);
	}

	public static function close_cart_heads(): void
	{
		remove_filter('gettext_woocommerce', array( self::class, 'relabel_head' ), 10);
		self::$heads = array();
	}

	/**
	 * @param mixed $translation The translated text.
	 * @param mixed $text        The source text.
	 * @return mixed
	 */
	public static function relabel_head($translation, $text)
	{
		return is_string($text) && isset(self::$heads[ $text ]) ? self::$heads[ $text ] : $translation;
	}

	/**
	 * Does an empty cart point to the vehicles instead of the shop? Yes, unless
	 * a site that also sells its own products turns it off.
	 */
	public static function empty_cart_to_vehicles(): bool
	{
		return (bool) apply_filters('mhmrentiva_empty_cart_to_vehicles', true);
	}

	/**
	 * The vehicle list, as My Account's empty states find it.
	 */
	public static function vehicles_url(): string
	{
		$url = ShortcodeUrlManager::get_page_url('rentiva_vehicles_list');
		if (! $url) {
			$url = get_post_type_archive_link('mhmrentiva_vehicle');
		}
		if (! $url) {
			$url = home_url('/');
		}

		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Public filter name kept for backward compatibility.
		return (string) apply_filters('mhmrentiva_vehicles_page_url', (string) $url);
	}

	/**
	 * The empty cart ("sepet boş"): a card that sends the
	 * customer to the vehicles, in place of WooCommerce's notice. It keeps the
	 * `wc-empty-cart-message` wrapper: cart.js looks for it after the last line
	 * is removed.
	 */
	public static function render_empty_cart(): void
	{
		if (! self::empty_cart_to_vehicles()) {
			return;
		}

		remove_action('woocommerce_cart_is_empty', 'wc_empty_cart_message', 10);
		Templates::render('partials/rvs/cart-empty', array( 'vehicles_url' => self::vehicles_url() ));
	}

	/**
	 * @param mixed $url The shop page.
	 * @return mixed
	 */
	public static function return_to_shop_url($url)
	{
		return self::empty_cart_to_vehicles() ? self::vehicles_url() : $url;
	}

	/**
	 * @param mixed $text "Return to shop".
	 * @return mixed
	 */
	public static function return_to_shop_text($text)
	{
		return self::empty_cart_to_vehicles() ? __('Browse vehicles', 'mhm-rentiva') : $text;
	}

	/**
	 * The rental's thank-you sentence, by the order's status. A failed order
	 * keeps WooCommerce's message (both templates print their own failure
	 * text). A cancelled or refunded one says so: the classic template's
	 * sentence for it is "Your order has been received", which is not true --
	 * nor is it for several rentals, or for transfers sent as a request.
	 *
	 * @param mixed $message WooCommerce's thank-you sentence (escaped HTML).
	 * @param mixed $order   The order, or false.
	 * @return mixed
	 */
	public static function order_received_text($message, $order = null)
	{
		if (! ( $order instanceof \WC_Order )) {
			return $message;
		}
		$is_rental = CheckoutJourney::is_rental_order($order);
		$count     = $is_rental ? 1 : count(CheckoutJourney::order_rentals($order));
		if ($count > 0 && $order->has_status('cancelled')) {
			return 1 === $count ? esc_html__('This booking has been cancelled.', 'mhm-rentiva') : esc_html__('These bookings have been cancelled.', 'mhm-rentiva');
		}
		if ($count > 0 && $order->has_status('refunded')) {
			return 1 === $count ? esc_html__('This booking has been refunded.', 'mhm-rentiva') : esc_html__('These bookings have been refunded.', 'mhm-rentiva');
		}
		if (! $is_rental || CheckoutJourney::ended_without_booking($order)) {
			return $message;
		}

		return esc_html__('Thank you. We have your booking; its details are below.', 'mhm-rentiva');
	}

	/**
	 * WooCommerce's bank transfer gateway prints the shop's bank details and its
	 * "make your payment" instructions on every bacs thank-you page, whatever the
	 * order's status. On a rental that ended without a booking (failed, cancelled,
	 * refunded), or whose transfer the shop has already confirmed, that asks the
	 * customer to send money for nothing, so its callback is taken off for this
	 * request. An order that also holds the shop's own goods, and the shop's own
	 * orders, are WooCommerce's and keep it.
	 *
	 * @param mixed $order_id The order WooCommerce is thanking for.
	 */
	public static function drop_bank_details_with_nothing_to_send($order_id): void
	{
		$order = wc_get_order( (int) $order_id);
		if (! ( $order instanceof \WC_Order ) || ! self::holds_only_bookings($order)) {
			return;
		}
		if (! CheckoutJourney::ended_without_booking($order) && RentalMoneyLabels::STATE_PAID !== RentalMoneyLabels::order_state($order)) {
			return;
		}
		$gateway = function_exists('WC') ? ( WC()->payment_gateways()->payment_gateways()['bacs'] ?? null ) : null;
		if (is_object($gateway)) {
			remove_action('woocommerce_thankyou_bacs', array( $gateway, 'thankyou_page' ), 10);
		}
	}

	/** Is every line of the order a booking (rental or transfer), or is it a booking's remaining payment? */
	private static function holds_only_bookings(\WC_Order $order): bool
	{
		if ('1' === (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)) {
			return true;
		}
		$items = $order->get_items();
		foreach ($items as $item) {
			if (! is_array($item->get_meta('_mhmrentiva_booking_data', true))) {
				return false;
			}
		}

		return array() !== $items;
	}

	/**
	 * What to send and how to send the receipt, under WooCommerce's bank
	 * details. The figure to send is the order's total in the order's
	 * currency -- what the bank must receive, tax, coupons and fees included;
	 * the snapshot's deposit is a net price and can differ. Only
	 * the label says "deposit" when the order charges one. What is left for
	 * pickup is the snapshot's. A logged-in customer uploads the receipt on the
	 * booking in My Account; a guest has no account page, so the receipt goes
	 * to the shop's email address.
	 *
	 * @param mixed $order_id The order WooCommerce is thanking for.
	 */
	public static function render_bank_transfer($order_id): void
	{
		$order = wc_get_order( (int) $order_id);
		if (! ( $order instanceof \WC_Order ) || CheckoutJourney::ended_without_booking($order)) {
			return;
		}
		// Once the shop has confirmed the transfer, nothing is left to send and
		// no receipt to upload: the same state rule as the deposit label, which
		// then reads "Deposit paid" (PR bot P2).
		if (RentalMoneyLabels::STATE_PAID === RentalMoneyLabels::order_state($order)) {
			return;
		}
		// One rental, its remaining payment, or several rentals (each summary
		// card above names its own pickup figure; the card here sends the total).
		if (! CheckoutJourney::is_rental_order($order) && count(CheckoutJourney::order_rentals($order)) < 2) {
			return;
		}

		$snap      = CheckoutJourney::order_rental_data($order);
		$breakdown = null !== $snap ? CheckoutJourney::breakdown_of($snap, RentalMoneyLabels::STATE_TO_SEND, CheckoutJourney::booking_id_of($order)) : null;

		$to_send = array(
			'label' => null !== $breakdown && null !== $breakdown['deposit'] ? (string) $breakdown['deposit']['label'] : __('To send', 'mhm-rentiva'),
			// wc_price() with the order's currency is what WC_Order::get_formatted_order_total()
			// prints, without its tax suffix.
			'html'  => (string) wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() )),
		);

		$upload_url = '';
		$user       = get_current_user_id();
		if (is_user_logged_in() && $user > 0 && (int) $order->get_customer_id() === $user && CheckoutJourney::account_page_ready()) {
			$booking_id = CheckoutJourney::booking_id_of($order);
			if ($booking_id <= 0) {
				$upload_url = wc_get_account_endpoint_url(AccountController::get_endpoint_slug('bookings', 'rentiva-bookings'));
			} elseif (AccountController::receipt_upload_allowed($booking_id)) {
				// Promised only where My Account offers it (not on a booking
				// whose remainder is paid online): otherwise the receipt is emailed.
				$upload_url = WooCommerceIntegration::can_view_booking($booking_id)
					? AccountController::get_booking_view_url($booking_id)
					: wc_get_account_endpoint_url(AccountController::get_endpoint_slug('bookings', 'rentiva-bookings'));
			}
		}

		Templates::render(
			'partials/rvs/checkout-bank-transfer',
			array(
				'transfer' => array(
					'reference'   => (string) $order->get_order_number(),
					'to_send'     => $to_send,
					'on_pickup'   => null !== $breakdown ? $breakdown['on_pickup'] : null,
					'upload_url'  => $upload_url,
					'store_email' => self::store_email(),
					'send_by'     => self::transfer_send_by($order),
				),
			)
		);
	}

	/**
	 * WooCommerce's order e-mail prints the bank details, but not until when the
	 * rental waits for the money. The thank-you page's words, in the e-mail.
	 *
	 * @param mixed $order         The order the e-mail is about.
	 * @param mixed $sent_to_admin Whether the shop reads it.
	 * @param mixed $plain_text    Whether the e-mail is plain text.
	 */
	public static function email_transfer_deadline($order, $sent_to_admin = false, $plain_text = false): void
	{
		if ($sent_to_admin || ! $order instanceof \WC_Order || ! $order->has_status('on-hold') || ! PaymentDeadline::is_transfer( (string) $order->get_payment_method())) {
			return;
		}
		$by = self::transfer_send_by($order);
		if ('' === $by) {
			return;
		}
		/* translators: %s: date and time the bank transfer must be approved by. */
		$line = sprintf(__('Send your transfer by: %s', 'mhm-rentiva'), $by);
		$note = __('If the payment is not approved by then, the booking is cancelled automatically.', 'mhm-rentiva');
		if ($plain_text) {
			echo "\n" . esc_html(wp_strip_all_tags($line)) . "\n" . esc_html(wp_strip_all_tags($note)) . "\n\n";
			return;
		}
		echo '<p><strong>' . esc_html($line) . '</strong><br>' . esc_html($note) . '</p>';
	}

	/**
	 * The date and time an unpaid rental's transfer must be approved by, in site time:
	 * the earliest payment deadline among the order's bookings
	 * (AutoCancel::payment_deadline()), the time the sweep cancels on.
	 * Empty when nothing will be cancelled -- the sweep is off, the booking is
	 * not one it selects, the order pays a remainder (never swept), or the
	 * time has already passed. The date is always there: the page and the
	 * e-mail are both read again later, often on another day.
	 * Never past the pickup: WooCommerce writes its e-mail about an order that
	 * moved to a transfer before the booking's deadline follows
	 * (WooCommerceBridge::extend_transfer_deadline()).
	 */
	public static function transfer_send_by(\WC_Order $order): string
	{
		if ('1' === (string) $order->get_meta('_mhmrentiva_is_remaining_payment', true)) {
			return '';
		}
		// Every booking of the order: its own meta names only the last one
		// written, and an order of several rentals keeps each on its line.
		$ids = array( CheckoutJourney::booking_id_of($order) );
		foreach ($order->get_items() as $item) {
			$ids[] = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		}
		$until = null;
		foreach (array_unique(array_filter($ids)) as $booking_id) {
			$deadline = \MHMRentiva\Admin\PostTypes\Maintenance\AutoCancel::payment_deadline( (int) $booking_id);
			$start    = (int) get_post_meta( (int) $booking_id, '_mhmrentiva_start_ts', true);
			if (null !== $deadline && $start > time()) {
				$deadline = min($deadline, $start);
			}
			if (null !== $deadline && $deadline > time() && ( null === $until || $deadline < $until )) {
				$until = $deadline;
			}
		}
		if (null === $until) {
			return '';
		}

		return (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $until);
	}

	/**
	 * The address the shop's emails come from, else the site's admin address.
	 */
	private static function store_email(): string
	{
		$email = sanitize_email( (string) get_option('woocommerce_email_from_address', ''));
		if ('' === $email) {
			$email = sanitize_email( (string) get_option('admin_email', ''));
		}

		return $email;
	}

	/**
	 * The vehicle images of the cart, for the Cart and Mini-Cart blocks' script.
	 * Enqueued while the block renders, so it prints in the footer of exactly
	 * the pages that draw one.
	 *
	 * @param mixed $html The block's markup.
	 * @return mixed
	 */
	public static function with_block_image_injector($html)
	{
		if (is_admin() || ! WooCommerceBridge::cart_has_booking() || wp_script_is('mhm-rentiva-woocommerce-cart-block', 'enqueued')) {
			return $html;
		}

		wp_enqueue_script(
			'mhm-rentiva-woocommerce-cart-block',
			MHMRENTIVA_PLUGIN_URL . 'assets/js/payment/woocommerce-cart-block.js',
			array(),
			MHMRENTIVA_VERSION,
			true
		);
		wp_localize_script('mhm-rentiva-woocommerce-cart-block', 'mhmRentivaCartImages', WooCommerceBridge::cart_vehicle_images());

		return $html;
	}
}
