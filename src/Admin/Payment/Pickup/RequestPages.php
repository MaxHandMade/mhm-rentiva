<?php
/**
 * Pay at pickup: the pages a rental request is sent from.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Helpers\CancellationWindow;
use MHMRentiva\Admin\Booking\Pricing\PriceDisplay;
use MHMRentiva\Admin\Core\Utilities\Templates;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsSteps;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * WooCommerce's cart and checkout, in the words of a request: nothing is paid
 * now, the whole amount at pickup. Only while the cart is a request
 * (cart_rentals()); every other cart keeps what CheckoutJourney and
 * RentalMoneyLabels draw.
 *
 * WooCommerce's templates carry their headings as plain texts, so those change
 * inside a window RentalMoneyLabels opens right before them and closes right
 * after; it also closes what a theme's own template left open.
 */
final class RequestPages {

	/** The body class of a cart or checkout page that holds a request. */
	public const BODY_CLASS = 'rvs-request';

	public static function register(): void
	{
		add_filter('body_class', array( self::class, 'body_class' ), 11, 1);

		add_action('woocommerce_checkout_before_customer_details', array( self::class, 'open_details_heading' ), 10, 0);
		add_action('woocommerce_before_checkout_billing_form', array( self::class, 'close_heading' ), 0, 0);
		add_action('woocommerce_checkout_before_order_review_heading', array( self::class, 'open_order_heading' ), 10, 0);
		add_action('woocommerce_checkout_before_order_review', array( self::class, 'close_heading' ), 0, 0);

		// After the tax row (WooCommerceBridge, 10), next to the total.
		add_action('woocommerce_review_order_before_order_total', array( self::class, 'render_due_now_row' ), 20, 0);

		add_filter('woocommerce_order_button_text', array( self::class, 'button_text' ), 20, 1);
		add_filter('woocommerce_checkout_fields', array( self::class, 'checkout_fields' ), 30, 1);
	}

	/**
	 * The rentals of a cart that is a request; none for any other cart.
	 *
	 * @return array<string, array<string, mixed>> The rental's snapshot by cart key.
	 */
	public static function cart_rentals(): array
	{
		if (! PayAtPickup::covers_cart()) {
			return array();
		}
		$rentals = array();
		foreach (WC()->cart->get_cart() as $key => $line) {
			$rentals[ (string) $key ] = (array) $line['mhmrentiva_booking_data'];
		}

		return $rentals;
	}

	/**
	 * @param mixed $classes The body classes.
	 * @return mixed
	 */
	public static function body_class($classes)
	{
		$on_page = CheckoutJourney::is_checkout_form() || ( function_exists('is_cart') && is_cart() );
		if (is_array($classes) && $on_page && array() !== self::cart_rentals()) {
			$classes[] = self::BODY_CLASS;
		}

		return $classes;
	}

	/** The step bar and the summary above the checkout form. False when the cart is no request. */
	public static function render_checkout(): bool
	{
		if (array() === self::cart_rentals()) {
			return false;
		}
		echo '<div class="rvs-shell rvs-journey">';
		Templates::render('partials/rvs/steps', array( 'items' => RvsSteps::items(2, true) ));
		self::render_cart_summary();
		echo '</div>';

		return true;
	}

	/**
	 * The vehicles of the request under each other, with one total. One element:
	 * WooCommerce replaces it when the checkout is refreshed.
	 *
	 * @param bool $return Give it back instead of printing it ('' when printed).
	 */
	public static function render_cart_summary(bool $return = false): string
	{
		$rentals = self::cart_rentals();
		if (array() === $rentals) {
			return '';
		}

		$several  = count($rentals) > 1;
		$vehicles = array();
		$amount   = 0.0;
		foreach ($rentals as $key => $data) {
			$vehicle    = CheckoutJourney::cart_summary_vars($data)['summary'];
			$amount    += (float) $vehicle['breakdown']['total']['amount'];
			$vehicles[] = $vehicle + array( 'remove_url' => $several ? wc_get_cart_remove_url($key) : '' );
		}
		$total = PriceDisplay::for_cart($amount);

		return trim(
			(string) Templates::render(
				'partials/rvs/request-summary',
				array(
					'vehicles'    => $vehicles,
					'total_label' => $several
						/* translators: %d: number of vehicles in the request. */
						? sprintf(__('Total, %d vehicles', 'mhm-rentiva'), count($rentals))
						: __('Total', 'mhm-rentiva'),
					'total'       => $total,
				),
				$return
			)
		);
	}

	/** The box under the order: what happens to the request, and when it is paid. */
	public static function render_method_box(): void
	{
		$rentals = self::cart_rentals();
		if (array() === $rentals) {
			return;
		}

		$count  = count($rentals);
		$amount = wc_price( (float) WC()->cart->get_total('edit'));
		if (1 === $count) {
			/* translators: %s: the whole amount, with its currency. */
			$sentence = __('No payment is taken on this page. You pay the whole %s when you pick up the vehicle.', 'mhm-rentiva');
			$steps    = array(
				self::hold_sentence($rentals),
				__('We get in touch with you and approve the request.', 'mhm-rentiva'),
				__('When it is approved, you get an e-mail and your booking is confirmed.', 'mhm-rentiva'),
			);
		} else {
			/* translators: %s: the whole amount, with its currency. */
			$sentence = __('No payment is taken on this page. You pay the whole %s when you pick up the vehicles.', 'mhm-rentiva');
			$steps    = array(
				self::hold_sentence($rentals),
				__('We get in touch with you and approve each vehicle separately.', 'mhm-rentiva'),
				__('You get an e-mail for each vehicle that is approved. If you cancel one of them, the others are not affected.', 'mhm-rentiva'),
			);
		}

		echo '<div class="rvs-request-box">';
		echo '<h3 class="rvs-request-box__title">' . esc_html__('Payment at pickup', 'mhm-rentiva') . '</h3>';
		echo '<p class="rvs-request-box__text">' . wp_kses(sprintf(esc_html($sentence), $amount), PriceDisplay::allowed_html()) . '</p>';
		echo '<ol class="rvs-request-box__steps">';
		foreach ($steps as $step) {
			echo '<li>' . esc_html($step) . '</li>';
		}
		echo '</ol></div>';
	}

	/**
	 * How long the vehicles are held. No hours when one of them is picked up
	 * before the time to answer is over: the request waits only until then.
	 *
	 * @param array<string, array<string, mixed>> $rentals cart_rentals().
	 */
	private static function hold_sentence(array $rentals): string
	{
		$count = count($rentals);
		$hours = RequestExpiry::hours();
		$until = time() + $hours * HOUR_IN_SECONDS;
		foreach ($rentals as $data) {
			$pickup = CancellationWindow::pickup_ts( (string) ( $data['pickup_date'] ?? '' ), (string) ( $data['pickup_time'] ?? '' ));
			if (null === $pickup || $pickup < $until) {
				return 1 === $count
					? __('Your request reaches us; the vehicle is held for you until it is answered.', 'mhm-rentiva')
					/* translators: %d: number of vehicles in the request. */
					: sprintf(__('Your request reaches us; the %d vehicles are held for you until it is answered.', 'mhm-rentiva'), $count);
			}
		}

		if (1 === $count) {
			/* translators: %d: number of hours. */
			return sprintf(_n('Your request reaches us and the vehicle is held for you for %d hour.', 'Your request reaches us and the vehicle is held for you for %d hours.', $hours, 'mhm-rentiva'), $hours);
		}

		/* translators: 1: number of vehicles in the request, 2: number of hours. */
		return sprintf(_n('Your request reaches us and the %1$d vehicles are held for you for %2$d hour.', 'Your request reaches us and the %1$d vehicles are held for you for %2$d hours.', $hours, 'mhm-rentiva'), $count, $hours);
	}

	/** "Billing details": nothing is billed here. */
	public static function open_details_heading(): void
	{
		if (array() !== self::cart_rentals()) {
			RentalMoneyLabels::open('Billing details', __('Your details', 'mhm-rentiva'));
		}
	}

	public static function open_order_heading(): void
	{
		if (array() !== self::cart_rentals()) {
			RentalMoneyLabels::open('Your order', __('Your request', 'mhm-rentiva'));
		}
	}

	public static function close_heading(): void
	{
		if (array() !== self::cart_rentals()) {
			RentalMoneyLabels::close_window();
		}
	}

	/** Nothing, in the order table's own words; the total below it is due at pickup. */
	public static function render_due_now_row(): void
	{
		if (array() === self::cart_rentals()) {
			return;
		}
		echo '<tr class="rvs-due-now"><th>' . esc_html__('Due now', 'mhm-rentiva') . '</th><td>' . wp_kses(wc_price(0), PriceDisplay::allowed_html()) . '</td></tr>';
	}

	/**
	 * @param mixed $text "Place order".
	 * @return mixed
	 */
	public static function button_text($text)
	{
		return array() === self::cart_rentals() ? $text : self::send_label();
	}

	public static function send_label(): string
	{
		return __('Send rental request', 'mhm-rentiva');
	}

	/**
	 * @param mixed $fields WooCommerce's checkout fields, by section.
	 * @return mixed
	 */
	public static function checkout_fields($fields)
	{
		if (is_array($fields) && isset($fields['order']['order_comments']) && is_array($fields['order']['order_comments']) && array() !== self::cart_rentals()) {
			$fields['order']['order_comments']['label']       = __('Your note', 'mhm-rentiva');
			$fields['order']['order_comments']['placeholder'] = __('Flight time, hotel name and the like', 'mhm-rentiva');
		}

		return $fields;
	}
}
