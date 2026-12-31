<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;

/**
 * A booking whose bank transfer has not arrived yet: what to send, where to,
 * and until when. For what the customer reads after the thank-you page, which
 * WooCommerce draws once: the confirmation e-mail and the booking in My Account.
 */
final class BankTransfer {

	/**
	 * Null when there is nothing to send: another payment method, a booking or
	 * an order that has ended, or a transfer the shop has confirmed.
	 *
	 * @return array{reference: string, to_send: array{label: string, html: string}|null, send_by: string, accounts: list<array{name: string, rows: list<array{label: string, value: string}>}>}|null
	 */
	public static function awaited(int $booking_id): ?array
	{
		if ($booking_id <= 0 || ! function_exists('wc_get_order') || RvsBreakdown::is_closed($booking_id)) {
			return null;
		}
		$order = wc_get_order(BookingQueryHelper::resolve_wc_order_id($booking_id));
		if (! $order instanceof \WC_Order || ! PaymentDeadline::is_transfer( (string) $order->get_payment_method())) {
			return null;
		}
		if (CheckoutJourney::ended_without_booking($order) || RentalMoneyLabels::STATE_PAID === RentalMoneyLabels::order_state($order)) {
			return null;
		}

		$total = (float) $order->get_total();
		// The order's total is what the bank must receive. It is the deposit only
		// when the order pays for this booking alone.
		$is_deposit = count($order->get_items()) <= 1 && null !== RvsBreakdown::from_booking($booking_id)['deposit'];

		return array(
			'reference' => (string) $order->get_order_number(),
			'to_send'   => $total > 0 ? array(
				'label' => $is_deposit ? RentalMoneyLabels::deposit_label(RentalMoneyLabels::STATE_TO_SEND, 0.0) : __('To send', 'mhm-rentiva'),
				'html'  => (string) wc_price($total, array( 'currency' => $order->get_currency() )),
			) : null,
			'send_by'   => RentalCheckoutLook::transfer_send_by($order),
			'accounts'  => 'bacs' === $order->get_payment_method() ? self::accounts($order) : array(),
		);
	}

	/**
	 * The shop's bank accounts as WooCommerce's bank transfer method keeps
	 * them, through the filter it prints them with.
	 *
	 * @return list<array{name: string, rows: list<array{label: string, value: string}>}>
	 */
	private static function accounts(\WC_Order $order): array
	{
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter (WC_Gateway_BACS::bank_details()): a site that changes the accounts of an order there changes them here.
		$stored = apply_filters('woocommerce_bacs_accounts', get_option('woocommerce_bacs_accounts', array()), $order->get_id());
		$shown  = array();
		foreach (is_iterable($stored) ? $stored : array() as $account) {
			$account = (array) $account;
			$text    = static fn (string $key): string => is_scalar($account[ $key ] ?? null) ? trim(wp_strip_all_tags(wp_unslash( (string) $account[ $key ]))) : '';
			$rows    = array();
			foreach (
				array(
					'bank_name'      => __('Bank', 'mhm-rentiva'),
					'account_number' => __('Account number', 'mhm-rentiva'),
					'sort_code'      => __('Sort code', 'mhm-rentiva'),
					'iban'           => __('IBAN', 'mhm-rentiva'),
					'bic'            => __('BIC', 'mhm-rentiva'),
				) as $key => $label
			) {
				if ('' !== $text($key)) {
					$rows[] = array(
						'label' => $label,
						'value' => $text($key),
					);
				}
			}
			if (array() !== $rows) {
				$shown[] = array(
					'name' => $text('account_name'),
					'rows' => $rows,
				);
			}
		}

		return $shown;
	}
}
