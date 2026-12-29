<?php
/**
 * Pay at pickup: the sentences, by what the request is for.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * A rental is paid when the vehicle is handed over, a transfer in the vehicle
 * on the day of the journey. The mode, the mark and the payment method are the
 * same; only the words differ, and they are chosen here.
 *
 * MIXED is a cart or an order that asks for both. A single booking is never
 * mixed.
 */
final class PickupWords {

	public const RENTAL   = 'rental';
	public const TRANSFER = 'transfer';
	public const MIXED    = 'mixed';

	public static function of_booking(int $booking_id): string
	{
		return BookingMeta::is_transfer_booking($booking_id) ? self::TRANSFER : self::RENTAL;
	}

	/** @param int[] $booking_ids */
	public static function of_bookings(array $booking_ids): string
	{
		return self::together(array_map(self::of_booking(...), $booking_ids));
	}

	/** @param array<string, mixed> $booking_data A cart or order line's snapshot. */
	public static function of_data(array $booking_data): string
	{
		return WooCommerceBridge::is_transfer_booking($booking_data) ? self::TRANSFER : self::RENTAL;
	}

	/** The cart when it is a request; else what the site takes requests for. */
	public static function of_cart(): string
	{
		$lines = RequestPages::cart_rentals();

		return array() === $lines ? self::of_site() : self::together(array_map(self::of_data(...), $lines));
	}

	/** By the order's lines: its bookings may not exist yet. */
	public static function of_order(\WC_Order $order): string
	{
		$kinds = array();
		foreach ($order->get_items() as $item) {
			$booking_data = $item->get_meta('_mhmrentiva_booking_data', true);
			if (is_array($booking_data)) {
				$kinds[] = self::of_data($booking_data);
			}
		}

		return self::together($kinds);
	}

	/** What the site takes requests for now. */
	public static function of_site(): string
	{
		if (! PayAtPickup::transfers_active()) {
			return self::RENTAL;
		}

		return PayAtPickup::active() ? self::MIXED : self::TRANSFER;
	}

	/** @param array<int|string, string> $kinds */
	private static function together(array $kinds): string
	{
		$kinds = array_values(array_unique($kinds));

		return match (count($kinds)) {
			0 => self::RENTAL,
			1 => $kinds[0],
			default => self::MIXED,
		};
	}

	/**
	 * Where it starts, as a label. The customer of a rental takes the vehicle
	 * over; a passenger is picked up. Many languages have a word for each.
	 */
	public static function pickup(string $kind): string
	{
		return self::TRANSFER === $kind ? _x('Pickup', 'transfer: the passenger is picked up', 'mhm-rentiva') : __('Pickup', 'mhm-rentiva');
	}

	/** The same on a cart and an order line. */
	public static function pickup_time(string $kind): string
	{
		return self::TRANSFER === $kind ? _x('Pickup Date & Time', 'transfer: the passenger is picked up', 'mhm-rentiva') : __('Pickup Date & Time', 'mhm-rentiva');
	}

	/** The payment method's name. */
	public static function method(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('Pay in the vehicle', 'mhm-rentiva'),
			self::MIXED => __('Pay at pickup or in the vehicle', 'mhm-rentiva'),
			default => __('Pay at pickup', 'mhm-rentiva'),
		};
	}

	/** The name of the amount that is still to be paid. */
	public static function due(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('To pay in the vehicle', 'mhm-rentiva'),
			self::MIXED => __('To pay later', 'mhm-rentiva'),
			default => __('Due at pickup', 'mhm-rentiva'),
		};
	}

	/** The same as WooCommerce's order overview prints it. */
	public static function due_colon(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('To pay in the vehicle:', 'mhm-rentiva'),
			self::MIXED => __('To pay later:', 'mhm-rentiva'),
			default => __('Due at pickup:', 'mhm-rentiva'),
		};
	}

	/** The total of several bookings that were sent together. */
	public static function due_together(string $kind, int $count): string
	{
		return match ($kind) {
			/* translators: %d: number of transfers in the request. */
			self::TRANSFER => sprintf(__('To pay in the vehicle, %d transfers', 'mhm-rentiva'), $count),
			/* translators: %d: number of bookings in the request. */
			self::MIXED => sprintf(__('To pay later, %d bookings', 'mhm-rentiva'), $count),
			/* translators: %d: number of vehicles in the request. */
			default => sprintf(__('Due at pickup, %d vehicles', 'mhm-rentiva'), $count),
		};
	}

	public static function total_together(string $kind, int $count): string
	{
		return match ($kind) {
			/* translators: %d: number of transfers in the request. */
			self::TRANSFER => sprintf(__('Total, %d transfers', 'mhm-rentiva'), $count),
			/* translators: %d: number of bookings in the request. */
			self::MIXED => sprintf(__('Total, %d bookings', 'mhm-rentiva'), $count),
			/* translators: %d: number of vehicles in the request. */
			default => sprintf(__('Total, %d vehicles', 'mhm-rentiva'), $count),
		};
	}

	/** "4,025 TL is due at pickup." */
	public static function due_sentence(string $kind, string $amount): string
	{
		return self::TRANSFER === $kind
			/* translators: %s: an amount of money. */
			? sprintf(__('%s is paid in the vehicle.', 'mhm-rentiva'), $amount)
			/* translators: %s: an amount of money. */
			: sprintf(__('%s is due at pickup.', 'mhm-rentiva'), $amount);
	}

	/** The button a request is sent with. */
	public static function send(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('Send transfer request', 'mhm-rentiva'),
			self::MIXED => __('Send request', 'mhm-rentiva'),
			default => __('Send rental request', 'mhm-rentiva'),
		};
	}

	/** The first of the steps a request goes through. */
	public static function first_step(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('Transfer and extras', 'mhm-rentiva'),
			self::MIXED => __('Your selections', 'mhm-rentiva'),
			default => __('Dates and extras', 'mhm-rentiva'),
		};
	}

	public static function box_title(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('Payment in the vehicle', 'mhm-rentiva'),
			self::MIXED => __('Payment later', 'mhm-rentiva'),
			default => __('Payment at pickup', 'mhm-rentiva'),
		};
	}

	/** Nothing is paid on this page. "%s" stands for the amount. */
	public static function box_sentence(string $kind, int $count): string
	{
		if (self::MIXED === $kind) {
			/* translators: %s: the whole amount, with its currency. */
			return __('No payment is taken on this page. You pay the whole %s in the vehicle or when you pick up the vehicle.', 'mhm-rentiva');
		}
		if (self::TRANSFER === $kind) {
			return 1 === $count
				/* translators: %s: the whole amount, with its currency. */
				? __('No payment is taken on this page. You pay the whole %s in the vehicle on the day of your journey.', 'mhm-rentiva')
				/* translators: %s: the whole amount of several transfers, with its currency. */
				: __('No payment is taken on this page. You pay the whole %s in the vehicle, each transfer on its own day.', 'mhm-rentiva');
		}

		return 1 === $count
			/* translators: %s: the whole amount, with its currency. */
			? __('No payment is taken on this page. You pay the whole %s when you pick up the vehicle.', 'mhm-rentiva')
			/* translators: %s: the whole amount, with its currency. */
			: __('No payment is taken on this page. You pay the whole %s when you pick up the vehicles.', 'mhm-rentiva');
	}

	/**
	 * What happens to a request of several bookings after it was sent.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function answered_one_by_one(string $kind): array
	{
		return match ($kind) {
			self::TRANSFER => array(
				__('We get in touch with you and approve each transfer separately.', 'mhm-rentiva'),
				__('You get an e-mail for each transfer that is approved. If you cancel one of them, the others are not affected.', 'mhm-rentiva'),
			),
			self::MIXED => array(
				__('We get in touch with you and approve each booking separately.', 'mhm-rentiva'),
				__('You get an e-mail for each booking that is approved. If you cancel one of them, the others are not affected.', 'mhm-rentiva'),
			),
			default => array(
				__('We get in touch with you and approve each vehicle separately.', 'mhm-rentiva'),
				__('You get an e-mail for each vehicle that is approved. If you cancel one of them, the others are not affected.', 'mhm-rentiva'),
			),
		};
	}

	/**
	 * How long the vehicles are held.
	 *
	 * @param int $hours 0 when one of them starts before the time to answer is
	 *                   over: the request waits only until then.
	 */
	public static function held(string $kind, int $count, int $hours): string
	{
		if (1 === $count) {
			return 0 === $hours
				? __('Your request reaches us; the vehicle is held for you until it is answered.', 'mhm-rentiva')
				/* translators: %d: number of hours. */
				: sprintf(_n('Your request reaches us and the vehicle is held for you for %d hour.', 'Your request reaches us and the vehicle is held for you for %d hours.', $hours, 'mhm-rentiva'), $hours);
		}
		if (self::RENTAL !== $kind) {
			// Both ways of a transfer may be one vehicle: bookings are counted elsewhere.
			return 0 === $hours
				? __('Your request reaches us; the vehicles are held for you until it is answered.', 'mhm-rentiva')
				/* translators: %d: number of hours. */
				: sprintf(_n('Your request reaches us and the vehicles are held for you for %d hour.', 'Your request reaches us and the vehicles are held for you for %d hours.', $hours, 'mhm-rentiva'), $hours);
		}

		return 0 === $hours
			/* translators: %d: number of vehicles in the request. */
			? sprintf(__('Your request reaches us; the %d vehicles are held for you until it is answered.', 'mhm-rentiva'), $count)
			/* translators: 1: number of vehicles in the request, 2: number of hours. */
			: sprintf(_n('Your request reaches us and the %1$d vehicles are held for you for %2$d hour.', 'Your request reaches us and the %1$d vehicles are held for you for %2$d hours.', $hours, 'mhm-rentiva'), $count, $hours);
	}

	/**
	 * The page after several bookings were sent: they are held, and each is
	 * answered on its own.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function received_together(string $kind, int $count): array
	{
		return match ($kind) {
			self::TRANSFER => array(
				/* translators: %d: number of transfers in the request. */
				sprintf(__('The vehicles for your %d transfers are held for you until your request is answered.', 'mhm-rentiva'), $count),
				__('We send a separate e-mail for each transfer we approve.', 'mhm-rentiva'),
			),
			self::MIXED => array(
				/* translators: %d: number of bookings in the request. */
				sprintf(__('The vehicles for your %d bookings are held for you until your request is answered.', 'mhm-rentiva'), $count),
				__('We send a separate e-mail for each booking we approve.', 'mhm-rentiva'),
			),
			default => array(
				/* translators: %d: number of vehicles in the request. */
				sprintf(__('The %d vehicles are held for you until your request is answered.', 'mhm-rentiva'), $count),
				__('We send a separate e-mail for each vehicle we approve.', 'mhm-rentiva'),
			),
		};
	}

	/** What a missed answer does to one of several bookings. */
	public static function lapses_one_by_one(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('A transfer that is not approved in this time is cancelled by itself and we let you know.', 'mhm-rentiva'),
			self::MIXED => __('A booking that is not approved in this time is cancelled by itself and we let you know.', 'mhm-rentiva'),
			default => __('A vehicle that is not approved in this time is cancelled by itself and we let you know.', 'mhm-rentiva'),
		};
	}

	/** In the approval e-mail: nothing was paid, and when it will be. */
	public static function pay_whole(string $kind): string
	{
		return self::TRANSFER === $kind
			? __('You pay the whole amount in the vehicle on the day of your journey.', 'mhm-rentiva')
			: __('You pay the whole amount when you pick up the vehicle.', 'mhm-rentiva');
	}

	/** The note on an order that was sent as a request. */
	public static function order_note(string $kind): string
	{
		return match ($kind) {
			self::TRANSFER => __('Transfer request received. The whole amount is paid in the vehicle.', 'mhm-rentiva'),
			self::MIXED => __('Request received. The whole amount is paid at pickup or in the vehicle.', 'mhm-rentiva'),
			default => __('Rental request received. The whole amount is paid at pickup.', 'mhm-rentiva'),
		};
	}

	/** The cart holds a request, and something else is there or on its way. */
	public static function not_alone(string $kind): string
	{
		return self::RENTAL === $kind
			? __('Rental requests are sent on their own. Send the request in your cart or remove it, then continue.', 'mhm-rentiva')
			: __('Requests are sent on their own. Send the request in your cart or remove it, then continue.', 'mhm-rentiva');
	}

	/** The cart holds something else, and a request is on its way. */
	public static function arrives_alone(string $kind): string
	{
		return self::RENTAL === $kind
			? __('A rental request is sent on its own. Complete or remove the other items in your cart first, then send your request.', 'mhm-rentiva')
			: __('A request is sent on its own. Complete or remove the other items in your cart first, then send your request.', 'mhm-rentiva');
	}

	/** An order that is a request was about to be paid for. */
	public static function only_as_request(string $kind): string
	{
		return self::RENTAL === $kind
			? __('This site takes rental requests without payment. Please refresh the page and send your request again.', 'mhm-rentiva')
			: __('This booking is sent as a request, without payment. Please refresh the page and send your request again.', 'mhm-rentiva');
	}

	/** An order that has to be paid for came with this method. */
	public static function not_for_this_order(string $kind): string
	{
		return self::RENTAL === $kind
			? __('Pay at pickup is not available for this order. Please refresh the page and choose another payment method.', 'mhm-rentiva')
			: __('This order cannot be sent without payment. Please refresh the page and choose another payment method.', 'mhm-rentiva');
	}

	/** The name of the amount in the booking's payment box. */
	public static function to_collect(string $kind): string
	{
		return self::TRANSFER === $kind ? __('To collect in the vehicle', 'mhm-rentiva') : __('To collect at pickup', 'mhm-rentiva');
	}

	/** What staff do with an approved request; "%s" stands for the amount. Not escaped. */
	public static function collect(string $kind): string
	{
		return self::TRANSFER === $kind
			/* translators: %s: amount with currency. */
			? __('Take %s from the passenger in the vehicle, then mark it here. The booking is not cancelled because it is unpaid.', 'mhm-rentiva')
			/* translators: %s: amount with currency. */
			: __('Take %s from the customer when you hand over the vehicle, then mark it here. The booking is not cancelled because it is unpaid.', 'mhm-rentiva');
	}

	/** Its time is behind us and nobody marked the money. Not escaped. */
	public static function unmarked(string $kind): string
	{
		return self::TRANSFER === $kind
			/* translators: 1: date and time of the transfer, 2: amount with currency. */
			? __('The transfer was planned for %1$s and %2$s is not marked as received yet. If you received the money, mark it; it does not count as revenue until you do.', 'mhm-rentiva')
			/* translators: 1: date and time of the pickup, 2: amount with currency. */
			: __('The pickup was planned for %1$s and %2$s is not marked as received yet. If you received the money, mark it; it does not count as revenue until you do.', 'mhm-rentiva');
	}

	public static function only_own_vehicles(string $kind): string
	{
		return self::TRANSFER === $kind
			? __('A transfer that is paid in the vehicle can only move to one of the site\'s own vehicles.', 'mhm-rentiva')
			: __('A booking that is paid at pickup can only move to one of the site\'s own vehicles.', 'mhm-rentiva');
	}

	public static function no_online_payment(string $kind): string
	{
		return self::TRANSFER === $kind
			? __('This transfer is paid in the vehicle, so it does not wait for an online payment.', 'mhm-rentiva')
			: __('This booking is paid at pickup, so it does not wait for an online payment.', 'mhm-rentiva');
	}

	/** The booking was priced anew. */
	public static function new_debt(string $kind, int $booking_id, string $amount): string
	{
		return sprintf(
			self::TRANSFER === $kind
				/* translators: 1: the booking number, 2: amount with currency. */
				? __('The price of booking #%1$d changed. To pay in the vehicle for it now: %2$s.', 'mhm-rentiva')
				/* translators: 1: the booking number, 2: amount with currency. */
				: __('The price of booking #%1$d changed. Due at pickup for it now: %2$s.', 'mhm-rentiva'),
			$booking_id,
			$amount
		);
	}

	/** The same amount in one line of the customer's booking page. */
	public static function due_line(string $kind, string $amount): string
	{
		return self::TRANSFER === $kind
			/* translators: %s: amount to pay in the vehicle. */
			? sprintf(__('%s to pay in the vehicle', 'mhm-rentiva'), $amount)
			/* translators: %s: amount due at pickup. */
			: sprintf(__('%s due at pickup', 'mhm-rentiva'), $amount);
	}

	/** To the business, under the e-mail about a new booking. */
	public static function waiting_notice(string $kind, string $deadline, string $amount): string
	{
		return sprintf(
			self::TRANSFER === $kind
				/* translators: 1: date and time, 2: an amount of money. */
				? __('This request is waiting for your approval. Answer it by %1$s, or it is cancelled. %2$s is paid in the vehicle.', 'mhm-rentiva')
				/* translators: 1: date and time, 2: an amount of money. */
				: __('This request is waiting for your approval. Answer it by %1$s, or it is cancelled. %2$s is due at pickup.', 'mhm-rentiva'),
			$deadline,
			$amount
		);
	}

	/** Order notes: nobody answered in time, and the order could not simply be cancelled. */
	public static function ran_out_with_a_payment(string $kind): string
	{
		return self::RENTAL === $kind
			? __('The time to answer its rental requests ran out, but this order has a payment date, so it was not cancelled. Refund the payment, or create new bookings for the customer.', 'mhm-rentiva')
			: __('The time to answer its requests ran out, but this order has a payment date, so it was not cancelled. Refund the payment, or create new bookings for the customer.', 'mhm-rentiva');
	}

	public static function ran_out_beside_a_no_show(string $kind): string
	{
		return self::RENTAL === $kind
			? __('The time to answer its rental requests ran out, but the customer of another booking on this order did not show up, so the order was not cancelled. Decide what happens to it.', 'mhm-rentiva')
			: __('The time to answer its requests ran out, but the customer of another booking on this order did not show up, so the order was not cancelled. Decide what happens to it.', 'mhm-rentiva');
	}

	public static function ran_out_while_paid(string $kind): string
	{
		return self::RENTAL === $kind
			? __('This order was paid at the moment it was cancelled, because the time to answer its rental requests ran out. Check the payment.', 'mhm-rentiva')
			: __('This order was paid at the moment it was cancelled, because the time to answer its requests ran out. Check the payment.', 'mhm-rentiva');
	}

	/** The order was cancelled after the booking had taken place. */
	public static function stays_completed(string $kind, int $booking_id): string
	{
		return sprintf(
			self::TRANSFER === $kind
				/* translators: %d: the booking number. */
				? __('The order was cancelled, but booking #%d stays completed: the transfer took place.', 'mhm-rentiva')
				/* translators: %d: the booking number. */
				: __('The order was cancelled, but booking #%d stays completed: the rental took place.', 'mhm-rentiva'),
			$booking_id
		);
	}

	public static function all_done(string $kind): string
	{
		return self::RENTAL === $kind
			? __('Every rental on this order was completed and paid.', 'mhm-rentiva')
			: __('Every booking on this order was completed and paid.', 'mhm-rentiva');
	}

	/** In the log: the order's lines and its payment method do not belong together. */
	public static function mixed_up(string $kind, int $order_id): string
	{
		return sprintf(
			self::RENTAL === $kind
				/* translators: %d: the WooCommerce order id. */
				? __('Order #%d does not fit its payment method: a rental request and a paid booking are mixed up. Please check the order and its bookings.', 'mhm-rentiva')
				/* translators: %d: the WooCommerce order id. */
				: __('Order #%d does not fit its payment method: a request and a paid booking are mixed up. Please check the order and its bookings.', 'mhm-rentiva'),
			$order_id
		);
	}

	/** One request holds too many bookings. */
	public static function up_to(string $kind, int $limit): string
	{
		return self::RENTAL === $kind
			/* translators: %d: the largest number of vehicles in one rental request. */
			? sprintf(__('You can request up to %d vehicles at once.', 'mhm-rentiva'), $limit)
			/* translators: %d: the largest number of bookings in one request. */
			: sprintf(__('You can request up to %d bookings at once.', 'mhm-rentiva'), $limit);
	}

	/**
	 * What the business calls the three e-mails to the customer.
	 *
	 * @return array<string, string> By RequestMails::KEYS.
	 */
	public static function mail_names(string $kind): array
	{
		return match ($kind) {
			self::TRANSFER => array(
				RequestMails::RECEIVED => __('Transfer request received', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Transfer request approved', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Transfer request declined', 'mhm-rentiva'),
			),
			default => array(
				RequestMails::RECEIVED => __('Rental request received', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Rental request approved', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Rental request declined', 'mhm-rentiva'),
			),
		};
	}

	/**
	 * The same in the list of the site's e-mail templates, which one text or
	 * the other goes out by: the kind is the site's, not a booking's.
	 *
	 * @return array<string, string> By RequestMails::KEYS.
	 */
	public static function template_names(string $kind): array
	{
		return self::RENTAL === $kind
			? array(
				RequestMails::RECEIVED => __('Rental Request Received (Customer)', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Rental Request Approved (Customer)', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Rental Request Declined (Customer)', 'mhm-rentiva'),
			)
			: array(
				RequestMails::RECEIVED => __('Request Received (Customer)', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Request Approved (Customer)', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Request Declined (Customer)', 'mhm-rentiva'),
			);
	}

	/**
	 * When each of them is sent.
	 *
	 * @return array<string, string> By RequestMails::KEYS.
	 */
	public static function template_hints(string $kind): array
	{
		return self::RENTAL === $kind
			? array(
				RequestMails::RECEIVED => __('Sent instead of the new booking e-mail when a customer sends a rental request.', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Sent when you approve a rental request.', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Sent when you decline a rental request or do not answer it in time.', 'mhm-rentiva'),
			)
			: array(
				RequestMails::RECEIVED => __('Sent instead of the new booking e-mail when a customer sends a request.', 'mhm-rentiva'),
				RequestMails::APPROVED => __('Sent when you approve a request.', 'mhm-rentiva'),
				RequestMails::DECLINED => __('Sent when you decline a request or do not answer it in time.', 'mhm-rentiva'),
			);
	}
}
