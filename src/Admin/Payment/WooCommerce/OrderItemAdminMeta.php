<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The rental line on WooCommerce's admin order screen.
 *
 * The line item carries internal keys that link it to its booking. Shown
 * raw, they read as `_mhmrentiva_booking_id: 12358` -- and on an editable order
 * (pending, on hold: a bank transfer waiting) the edit form makes the link an
 * input an operator can clear by accident, which breaks everything that finds
 * the booking from its order. They are hidden from the screen (WooCommerce
 * skips hidden keys in both the view and the edit loop, and saving the items
 * keeps meta that was not posted); a plain "Booking: #N" link to the booking
 * is printed instead. Customer pages, e-mails and the REST API are unchanged.
 */
final class OrderItemAdminMeta {

	/** Item meta keys this plugin writes on an order line. */
	public const HIDDEN = array(
		'_mhmrentiva_booking_id',
		'_mhmrentiva_booking_data',
		'_mhmrentiva_booking_pending',
		'_mhmrentiva_booking_price',
		'_mhmrentiva_rules_validated',
	);

	public static function register(): void
	{
		add_filter('woocommerce_hidden_order_itemmeta', array( self::class, 'hide' ));
		add_action('woocommerce_after_order_itemmeta', array( self::class, 'render_booking_link' ), 10, 3);
	}

	/**
	 * @param mixed $keys
	 * @return array<int, string>
	 */
	public static function hide($keys): array
	{
		return array_values(array_unique(array_merge(is_array($keys) ? $keys : array(), self::HIDDEN)));
	}

	/**
	 * Under the rental line of the admin order screen: which booking it is.
	 *
	 * @param int|string $item_id
	 * @param mixed      $item
	 * @param mixed      $product
	 */
	public static function render_booking_link($item_id, $item, $product = null): void
	{
		unset($item_id, $product);
		if (! is_admin() || ! $item instanceof \WC_Order_Item) {
			return;
		}
		$booking_id = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		// Only a booking: an id that names any other post gets no line and no link.
		if ($booking_id <= 0 || 'mhmrentiva_booking' !== get_post_type($booking_id)) {
			return;
		}

		/* translators: %d: booking id. */
		$text = sprintf(__('Booking: #%d', 'mhm-rentiva'), $booking_id);
		$url  = current_user_can('edit_post', $booking_id) ? (string) get_edit_post_link($booking_id, 'raw') : '';

		if ('' !== $url) {
			printf('<p class="mhm-order-item-booking"><a href="%1$s">%2$s</a></p>', esc_url($url), esc_html($text));
			return;
		}
		printf('<p class="mhm-order-item-booking">%s</p>', esc_html($text));
	}
}
