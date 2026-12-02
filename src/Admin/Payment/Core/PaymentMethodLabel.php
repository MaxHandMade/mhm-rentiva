<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Core;

if (! defined('ABSPATH')) {
	exit;
}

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
}
