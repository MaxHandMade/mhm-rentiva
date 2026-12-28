<?php
/**
 * Pay at pickup: the payment method a rental request is sent with.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * It takes no money. The order waits on hold until the business answers the
 * request, a free one (a 100% coupon) included: payment_complete() would
 * confirm the booking with nobody having looked at it.
 *
 * Loaded only from the gateway list (RequestCheckout), as WooCommerce's own
 * class has to exist first.
 */
final class PayAtPickupGateway extends \WC_Payment_Gateway {

	public function __construct()
	{
		$this->id                 = PayAtPickup::GATEWAY_ID;
		$this->title              = __('Pay at pickup', 'mhm-rentiva');
		$this->method_title       = $this->title;
		$this->method_description = __('Takes rental requests without payment. It is turned on and off in the payment settings of the plugin.', 'mhm-rentiva');
		// WooCommerce's script writes it on the button once the method is chosen.
		$this->order_button_text = RequestPages::send_label();
		$this->has_fields        = true;
		$this->supports          = array( 'products' );
	}

	/** The plugin's setting decides, not the switch in WooCommerce's list. */
	public function is_available(): bool
	{
		return PayAtPickup::active();
	}

	/** There is nothing to fill in: the box says what happens to the request. */
	public function payment_fields(): void
	{
		RequestPages::render_method_box();
	}

	/**
	 * @param int $order_id
	 * @return array{result: string, redirect?: string}
	 */
	public function process_payment($order_id): array
	{
		$order = wc_get_order($order_id);
		if (! $order instanceof \WC_Order || ! self::put_on_hold($order)) {
			wc_add_notice(__('Your request could not be sent. Please try again, or contact us.', 'mhm-rentiva'), 'error');

			return array( 'result' => 'failure' );
		}

		// Only the cart this order was made from.
		$cart = WC()->cart;
		if ($cart instanceof \WC_Cart && $order->has_cart_hash($cart->get_cart_hash())) {
			$cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url($order),
		);
	}

	/**
	 * Whether the order now waits. WooCommerce catches the error of a failed
	 * save, and before 11.2.2 update_status() says yes all the same: the stored
	 * order is asked. A hook may already have moved it on; one that stayed where
	 * it was has failed, and one that was ended at once is no request.
	 */
	private static function put_on_hold(\WC_Order $order): bool
	{
		$before = $order->get_status();
		if (! $order->update_status('on-hold', __('Rental request received. The whole amount is paid at pickup.', 'mhm-rentiva'))) {
			return false;
		}
		$stored = wc_get_order($order->get_id());

		return $stored instanceof \WC_Order
			&& ! in_array($stored->get_status(), array( 'cancelled', 'failed', 'trash' ), true)
			&& ( 'on-hold' === $before || $before !== $stored->get_status() );
	}
}
