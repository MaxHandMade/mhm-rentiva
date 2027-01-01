<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\WooCommerce;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Core\Utilities\BookingQueryHelper;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentDeadline;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;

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
	 * @return array{reference: string, to_send: array{label: string, html: string}, send_by: string, accounts: list<array{name: string, rows: list<array{label: string, value: string}>}>}|null
	 */
	public static function awaited(int $booking_id): ?array
	{
		if ($booking_id <= 0 || ! function_exists('wc_get_order') || in_array(get_post_status($booking_id), array( false, 'trash' ), true) || RvsBreakdown::is_closed($booking_id)) {
			return null;
		}
		$order = wc_get_order(BookingQueryHelper::resolve_wc_order_id($booking_id));
		if (! $order instanceof \WC_Order || ! PaymentDeadline::is_transfer( (string) $order->get_payment_method())) {
			return null;
		}
		$total = self::still_to_send($order);
		if ($total <= 0 || RentalMoneyLabels::is_received($booking_id) || $order->has_status('trash') || CheckoutJourney::ended_without_booking($order) || RentalMoneyLabels::STATE_PAID === RentalMoneyLabels::order_state($order)) {
			return null;
		}

		// It is the deposit only when the order carries nothing else: no second
		// booking, no fee of the shop's own.
		$deposit    = RvsBreakdown::from_booking($booking_id)['deposit'];
		$is_deposit = null !== $deposit && $total === Money::toMinor($deposit['amount']);

		return array(
			'reference' => (string) $order->get_order_number(),
			'to_send'   => array(
				'label' => $is_deposit ? RentalMoneyLabels::deposit_label(RentalMoneyLabels::STATE_TO_SEND, 0.0) : __('To send', 'mhm-rentiva'),
				'html'  => (string) wc_price( (float) Money::toMajor($total), array( 'currency' => $order->get_currency() )),
			),
			'send_by'   => RentalCheckoutLook::transfer_send_by($order),
			'accounts'  => self::accounts($order),
		);
	}

	/**
	 * The same for the remaining payment, once the customer chose the transfer
	 * for it: the order is on hold and still asks for what the booking owes.
	 * Until when is the remainder's own matter, said beside the amount.
	 *
	 * @return array{reference: string, to_send: array{label: string, html: string}, send_by: string, accounts: list<array{name: string, rows: list<array{label: string, value: string}>}>}|null
	 */
	public static function awaited_remaining(int $booking_id): ?array
	{
		if ($booking_id <= 0 || ! function_exists('wc_get_order') || in_array(get_post_status($booking_id), array( false, 'trash' ), true)) {
			return null;
		}
		// A remainder paid online stays owed after the return and has its own
		// answer to whether it can be paid (money for a no-show is given back); one
		// due at pickup ends with the booking.
		$online = RemainingPolicy::ONLINE === RemainingPolicy::of_booking($booking_id);
		if ($online ? Status::NO_SHOW === Status::get($booking_id) || null !== RemainingPaymentHandler::online_link_refusal($booking_id) : RvsBreakdown::is_closed($booking_id)) {
			return null;
		}
		// Money came in that is not this order's, by an older link say. What is
		// still owed waits for a person: nobody is asked to send the full amount.
		if (! empty(get_post_meta($booking_id, '_mhmrentiva_payment_mismatch', true))) {
			return null;
		}

		// In the store's own decimals: a visitor's currency may have none, and
		// an order loaded under it has already lost them.
		return RemainingPaymentHandler::at_debt_precision(
			static function () use ($booking_id): ?array {
				$order_id = (int) get_post_meta($booking_id, '_mhmrentiva_remaining_order_id', true);
				PaymentState::forgetLoadedOrders(array( $order_id ));
				$order = wc_get_order($order_id);
				if (! $order instanceof \WC_Order || ! $order->has_status('on-hold') || ! PaymentDeadline::is_transfer( (string) $order->get_payment_method())) {
					return null;
				}
				$owed = RemainingPaymentHandler::owed_minor($booking_id, get_post_meta($booking_id, '_mhmrentiva_remaining_amount', true));
				if ($booking_id !== (int) $order->get_meta('_mhmrentiva_booking_id', true) || RemainingPaymentHandler::VERDICT_MATCH !== RemainingPaymentHandler::amount_verdict($order, $owed)) {
					return null;
				}

				return array(
					'reference' => (string) $order->get_order_number(),
					'to_send'   => array(
						'label' => __('To send', 'mhm-rentiva'),
						'html'  => (string) wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() )),
					),
					'send_by'   => '',
					'accounts'  => self::accounts($order),
				);
			}
		);
	}

	/**
	 * The order's total in minor units, without the bookings whose money the
	 * shop has marked as received one by one.
	 */
	private static function still_to_send(\WC_Order $order): int
	{
		$bookings = array();
		foreach ($order->get_items() as $item) {
			$bookings[] = (int) $item->get_meta('_mhmrentiva_booking_id', true);
		}
		$total = Money::toMinor($order->get_total());
		foreach (array_unique($bookings) as $booking_id) {
			if (RentalMoneyLabels::is_received($booking_id)) {
				$total -= PaymentState::shareOf($order, $booking_id)['paid'];
			}
		}

		return $total;
	}

	/**
	 * The shop's bank accounts as WooCommerce's bank transfer method keeps
	 * them, through the filters it prints them with. Another method confirmed
	 * by hand has none.
	 *
	 * @return list<array{name: string, rows: list<array{label: string, value: string}>}>
	 */
	private static function accounts(\WC_Order $order): array
	{
		if ('bacs' !== $order->get_payment_method()) {
			return array();
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter (WC_Gateway_BACS::bank_details()): a site that changes the accounts of an order there changes them here.
		$stored = apply_filters('woocommerce_bacs_accounts', get_option('woocommerce_bacs_accounts', array()), $order->get_id());
		$shown  = array();
		foreach (is_iterable($stored) ? $stored : array() as $account) {
			$account = (array) $account;
			$fields  = array();
			foreach (
				array(
					'bank_name'      => __('Bank', 'mhm-rentiva'),
					'account_number' => __('Account number', 'mhm-rentiva'),
					'sort_code'      => self::sort_code_label( (string) $order->get_billing_country()),
					'iban'           => __('IBAN', 'mhm-rentiva'),
					'bic'            => __('BIC', 'mhm-rentiva'),
				) as $key => $label
			) {
				$fields[ $key ] = array(
					'label' => $label,
					'value' => $account[ $key ] ?? '',
				);
			}
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, as above.
			$fields = apply_filters('woocommerce_bacs_account_fields', $fields, $order->get_id());
			$rows   = array();
			foreach (is_iterable($fields) ? $fields : array() as $field) {
				$field = (array) $field;
				$row   = array(
					'label' => self::text($field['label'] ?? ''),
					'value' => self::text($field['value'] ?? ''),
				);
				if ('' !== $row['value']) {
					$rows[] = $row;
				}
			}
			if (array() !== $rows) {
				$shown[] = array(
					'name' => self::text($account['account_name'] ?? ''),
					'rows' => $rows,
				);
			}
		}

		return $shown;
	}

	/** What the sort code is called in the customer's country, as WooCommerce names it on its own pages. */
	private static function sort_code_label(string $country): string
	{
		$gateway = function_exists('WC') ? ( WC()->payment_gateways()->payment_gateways()['bacs'] ?? null ) : null;
		$locale  = $gateway instanceof \WC_Gateway_BACS ? $gateway->get_country_locale() : array();
		$label   = self::text($locale[ $country ]['sortcode']['label'] ?? '');

		return '' !== $label ? $label : __('Sort code', 'mhm-rentiva');
	}

	/** @param mixed $value What the settings or a filter gave. */
	private static function text($value): string
	{
		return is_scalar($value) ? trim(wp_strip_all_tags(wp_unslash( (string) $value))) : '';
	}
}
