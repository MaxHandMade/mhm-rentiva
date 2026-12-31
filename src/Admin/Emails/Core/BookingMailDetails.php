<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Emails\Core;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestMails;
use MHMRentiva\Admin\Payment\Pickup\RequestPages;
use MHMRentiva\Admin\Payment\WooCommerce\BankTransfer;

/**
 * What the customer's first e-mail of a booking says under its body: the
 * rest of a transfer's details, and the money. Added after the body, so a body
 * the operator edited keeps it.
 */
final class BookingMailDetails {

	/** @param array<string, mixed> $context The e-mail's context. */
	public static function boxes(string $key, array $context): string
	{
		$booking_id = (int) ( $context['booking']['id'] ?? 0 );
		if ($booking_id <= 0) {
			return '';
		}

		return match ($key) {
			'booking_created_customer' => self::journey($booking_id) . self::money($booking_id),
			RequestMails::RECEIVED     => self::journey($booking_id),
			default                    => '',
		};
	}

	/** Who travels, the addresses and the flight: the body has the route and the times. */
	private static function journey(int $booking_id): string
	{
		return self::table(__('Transfer Details', 'mhm-rentiva'), RequestPages::journey_details($booking_id));
	}

	/**
	 * What a deposit leaves for later and, while a bank transfer is awaited,
	 * where to send it and until when (the time the thank-you page shows). A
	 * booking paid at pickup has its own notice (RequestMails::notice()).
	 */
	private static function money(int $booking_id): string
	{
		if (PayAtPickup::is_marked($booking_id)) {
			return '';
		}

		$breakdown = RvsBreakdown::from_booking($booking_id);
		$transfer  = BankTransfer::awaited($booking_id);
		$rows      = array();
		if (null !== $transfer) {
			$rows[] = self::row(__('Reference', 'mhm-rentiva'), $transfer['reference']);
			if (null !== $transfer['to_send']) {
				$rows[] = self::row($transfer['to_send']['label'], self::text($transfer['to_send']['html']));
			}
		} elseif (null !== $breakdown['deposit']) {
			$rows[] = self::row($breakdown['deposit']['label'], self::text($breakdown['deposit']['html']));
		}
		$later = null !== $breakdown['deposit'] ? $breakdown['on_pickup'] : null;
		if (null !== $later) {
			$rows[] = self::row( (string) ( $later['due_label'] ?? __('Due at pickup', 'mhm-rentiva') ), self::text($later['html']));
		}

		$html = self::table(null !== $transfer ? __('Bank Transfer', 'mhm-rentiva') : __('Payment', 'mhm-rentiva'), $rows);
		if (isset($later['loss'])) {
			$html .= '<p style="font-size: 13px;">' . esc_html( (string) $later['loss']) . '</p>';
		}
		foreach ($transfer['accounts'] ?? array() as $account) {
			$html .= self::table($account['name'], $account['rows']);
		}

		return $html . self::send_by($transfer['send_by'] ?? '');
	}

	/** The time the transfer must be approved by, or the booking is cancelled. */
	private static function send_by(string $by): string
	{
		if ('' === $by) {
			return '';
		}

		return '
<div style="background: #fff8e1; padding: 15px; border-radius: 6px; border-left: 4px solid #f9a825; margin: 20px 0;">
    <p style="margin: 0; font-weight: bold;">' . esc_html(
			sprintf(
				/* translators: %s: date and time the bank transfer must be approved by. */
				__('Send your transfer by: %s', 'mhm-rentiva'),
				$by
			)
		) . '</p>
    <p style="margin: 5px 0 0 0; font-size: 13px;">' . esc_html__('If the payment is not approved by then, the booking is cancelled automatically.', 'mhm-rentiva') . '</p>
</div>';
	}

	/** @param list<array{label: string, value: string}> $rows */
	private static function table(string $title, array $rows): string
	{
		if (array() === $rows) {
			return '';
		}

		$cell = 'padding: 10px 15px; border-bottom: 1px solid #eee;';
		$html = '
<table style="width: 100%; border-collapse: collapse; margin: 20px 0; background: #f9f9f9; border: 1px solid #eee;">';
		if ('' !== $title) {
			$html .= '<tr style="background: #f1f1f1;"><th colspan="2" style="padding: 12px 15px; text-align: left; border-bottom: 2px solid #ddd;">' . esc_html($title) . '</th></tr>';
		}
		foreach ($rows as $row) {
			$html .= '<tr><td style="' . $cell . ' color: #666;">' . esc_html($row['label']) . '</td><td style="' . $cell . ' text-align: right; overflow-wrap: anywhere;">' . esc_html($row['value']) . '</td></tr>';
		}

		return $html . '</table>';
	}

	/** @return array{label: string, value: string} */
	private static function row(string $label, string $value): array
	{
		return array(
			'label' => $label,
			'value' => $value,
		);
	}

	/** An amount as WooCommerce prints it, without its markup. */
	private static function text(string $html): string
	{
		return trim(html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8'));
	}
}
