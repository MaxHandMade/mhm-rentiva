<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Frontend\Shortcodes\Rvs;

use MHMRentiva\Admin\Payment\Pickup\PickupWords;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The booking journey's steps, as plain data.
 *
 * One-page booking has two: booking and payment, confirmation.
 *
 * Three steps: dates and extras (the booking form), details and payment
 * (WooCommerce checkout), confirmation (the order-received page). The driver
 * and payment sections stay in WooCommerce. The booking form,
 * the checkout and the thank-you page all print templates/partials/rvs/steps.php
 * with these items, so a step reads the same on every page.
 */
final class RvsSteps {

	public const TOTAL = 3;

	/**
	 * @param int  $current The step the customer is on, 1..3; out-of-range values are clamped.
	 * @param bool $request A rental request (pay at pickup): nothing is paid on the way.
	 * @param bool $one_page One-page booking: 1 booking and payment, 2 confirmation.
	 * @param string $kind What a request is for (PickupWords).
	 * @param bool   $unpaid The order is placed but its money has not arrived: the
	 *                       payment step, the one before $current, is not called done.
	 * @return list<array{num: int, label: string, state: 'done'|'current'|'todo', unpaid?: true}>
	 */
	public static function items(int $current, bool $request = false, bool $one_page = false, string $kind = PickupWords::RENTAL, bool $unpaid = false): array
	{
		$labels  = $one_page ? array(
			1 => __('Booking and payment', 'mhm-rentiva'),
			2 => __('Confirmation', 'mhm-rentiva'),
		) : array(
			1 => PickupWords::first_step($request ? $kind : PickupWords::RENTAL),
			2 => $request ? __('Your details', 'mhm-rentiva') : __('Details and payment', 'mhm-rentiva'),
			3 => $request ? __('Request received', 'mhm-rentiva') : __('Confirmation', 'mhm-rentiva'),
		);
		$current = max(1, min(count($labels), $current));

		$items = array();
		foreach ($labels as $num => $label) {
			if ($num < $current) {
				$state = 'done';
			} elseif ($num === $current) {
				$state = 'current';
			} else {
				$state = 'todo';
			}
			$item = array(
				'num'   => $num,
				'label' => $label,
				'state' => $state,
			);
			if ($unpaid && $num === $current - 1) {
				$item['unpaid'] = true;
			}
			$items[] = $item;
		}
		return $items;
	}
}
