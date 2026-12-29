<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;

/**
 * The words a customer reads for a stored payment method or gateway key.
 *
 * Customer-facing screens and e-mails take their label from here, so a
 * booking without a WooCommerce order never shows its raw key ("Offline").
 */
final class PaymentMethodLabel {

	public static function for_key(string $key): string
	{
		$key = trim($key);
		if ('' === $key) {
			return '';
		}

		$labels = array(
			'offline'       => __('Offline Payment', 'mhm-rentiva'),
			'online'        => __('Online Payment', 'mhm-rentiva'),
			'woocommerce'   => __('Online Payment', 'mhm-rentiva'),
			'bank_transfer' => __('Bank Transfer', 'mhm-rentiva'),
			'cash'          => __('Cash', 'mhm-rentiva'),
			'credit_card'   => __('Credit Card', 'mhm-rentiva'),
		);

		return $labels[ $key ] ?? ucwords(str_replace(array( '_', '-' ), ' ', $key));
	}

	/**
	 * How a booking was paid, as the admin screens show it: the order's own
	 * payment method title when it has a WooCommerce order ("Direct bank
	 * transfer"), the stored key's label otherwise. Offline means paid by
	 * hand -- a bank transfer method, or an offline key. A booking whose money
	 * is taken when the vehicle is picked up says so, with an order or without.
	 *
	 * @return array{label: string, offline: bool}
	 */
	public static function for_booking(int $booking_id): array
	{
		if (PayAtPickup::is_marked($booking_id)) {
			return array(
				'label'   => PickupWords::method(PickupWords::of_booking($booking_id)),
				'offline' => true,
			);
		}

		$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id($booking_id);
		$order    = ( $order_id > 0 && function_exists('wc_get_order') ) ? wc_get_order($order_id) : false;
		if ($order instanceof \WC_Order) {
			$method = (string) $order->get_payment_method();
			$title  = trim( (string) $order->get_payment_method_title());

			return array(
				'label'   => '' !== $title ? $title : self::for_key($method),
				'offline' => PaymentDeadline::is_transfer($method),
			);
		}

		$key = (string) get_post_meta($booking_id, '_mhmrentiva_payment_method', true);

		return array(
			'label'   => self::for_key($key),
			'offline' => in_array($key, array( 'offline', 'bank_transfer', 'cash' ), true),
		);
	}
}
