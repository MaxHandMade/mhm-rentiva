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
use MHMRentiva\Admin\Frontend\Account\BookingPlaces;
use MHMRentiva\Admin\Frontend\Account\BookingTimeline;
use MHMRentiva\Admin\Frontend\Account\PickupSpan;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsBreakdown;
use MHMRentiva\Admin\Frontend\Shortcodes\Rvs\RvsSteps;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\CheckoutJourney;
use MHMRentiva\Admin\Payment\WooCommerce\RentalMoneyLabels;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;

/**
 * WooCommerce's cart, checkout and thank-you page, in the words of a request:
 * nothing is paid now, the whole amount at pickup or, for a transfer, in the
 * vehicle (PickupWords). Only while the cart is a
 * request (cart_rentals()) or the order holds one (order_requests()); every
 * other cart and order keeps what CheckoutJourney and RentalMoneyLabels draw.
 *
 * WooCommerce's templates carry their headings as plain texts, so those change
 * inside a window RentalMoneyLabels opens right before them and closes right
 * after; it also closes what a theme's own template left open.
 */
final class RequestPages {

	/** The body class of a cart or checkout page that holds a request. */
	public const BODY_CLASS = 'rvs-request';

	/** The order whose thank-you page is being drawn (ask_for_no_payment()). */
	private static int $thanked = 0;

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

		add_action('woocommerce_before_thankyou', array( self::class, 'ask_for_no_payment' ), 99, 1);
		add_action('woocommerce_thankyou', array( self::class, 'payment_may_be_asked' ), 0, 0);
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
		Templates::render('partials/rvs/steps', array( 'items' => RvsSteps::items(2, true, false, PickupWords::of_cart()) ));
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
					'total_label' => $several ? PickupWords::total_together(PickupWords::of_cart(), count($rentals)) : __('Total', 'mhm-rentiva'),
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

		$count    = count($rentals);
		$kind     = PickupWords::of_cart();
		$total    = (float) WC()->cart->get_total('edit');
		$amount   = wc_price($total);
		$sentence = 0 >= Money::toMinor($total) ? PickupView::free_text() : PickupWords::box_sentence($kind, $count);
		$steps    = array(
			self::hold_sentence($rentals),
			...( 1 === $count
				? array(
					__('We get in touch with you and approve the request.', 'mhm-rentiva'),
					__('When it is approved, you get an e-mail and your booking is confirmed.', 'mhm-rentiva'),
				)
				: PickupWords::answered_one_by_one($kind) ),
		);

		echo '<div class="rvs-request-box">';
		echo '<h3 class="rvs-request-box__title">' . esc_html(PickupWords::box_title($kind)) . '</h3>';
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
		$kind  = PickupWords::of_cart();
		$count = count($rentals);
		$hours = RequestExpiry::hours();
		$until = time() + $hours * HOUR_IN_SECONDS;
		foreach ($rentals as $data) {
			$pickup = CancellationWindow::pickup_ts( (string) ( $data['pickup_date'] ?? '' ), (string) ( $data['pickup_time'] ?? '' ));
			if (null === $pickup || $pickup < $until) {
				return PickupWords::held($kind, $count, 0);
			}
		}

		return PickupWords::held($kind, $count, $hours);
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

	/** Nothing, in the order table's own words; the total below it is paid later. */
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
		return PickupWords::send(PickupWords::of_cart());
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

	/**
	 * The requests of an order, by order line; none when a line is something
	 * else than a booking sent as a request.
	 *
	 * @return list<int> Booking ids.
	 */
	public static function order_requests(\WC_Order $order): array
	{
		$ids = array();
		foreach (CheckoutJourney::order_rentals($order) as $rental) {
			$booking_id = (int) $rental['item']->get_meta('_mhmrentiva_booking_id', true);
			if (! PayAtPickup::is_marked($booking_id)) {
				return array();
			}
			$ids[] = $booking_id;
		}

		return $ids;
	}

	/** Does one of these bookings still stand, whatever its order says? */
	public static function one_stands(\WC_Order $order): bool
	{
		foreach (self::order_requests($order) as $booking_id) {
			if (! in_array(PickupView::state($booking_id), array( PickupView::CLOSED, PickupView::KEPT, PickupView::REFUNDED ), true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the total of an order that waits for its money is. A request priced
	 * anew leaves the order as it was, and one of several may be paid or closed
	 * already: the order's figure is then neither what is due nor what was paid.
	 */
	public static function order_total_label(\WC_Order $order): string
	{
		$due  = 0;
		$paid = 0;
		foreach (self::order_requests($order) as $booking_id) {
			$due  += PickupView::owes($booking_id) ? PickupPayment::due_minor($booking_id) : 0;
			$paid += self::is_paid($booking_id) ? PaymentState::forBooking($booking_id)->ownPaid() : 0;
		}
		$total = Money::toMinor($order->get_total());
		if ($total === $due) {
			return PickupWords::due_colon(PickupWords::of_bookings(self::order_requests($order)));
		}

		return 0 === $due && $total === $paid ? __('Paid:', 'mhm-rentiva') : __('Total recorded on the order:', 'mhm-rentiva');
	}

	private static function is_paid(int $booking_id): bool
	{
		return in_array(PickupView::state($booking_id), array( PickupView::COLLECTED, PickupView::STUCK ), true);
	}

	/**
	 * What the page says right after a request was sent. Null when the order
	 * is no request, or when one of its vehicles was answered: the page then
	 * reads as for any booking.
	 *
	 * @return array{sentences: list<string>, deadline: string, note: string, vehicles: list<array{title: string, rows: list<array{label: string, value: string}>}>, total_label: string, total: string, link: string, kind: string}|null
	 */
	public static function received(\WC_Order $order): ?array
	{
		$ids = self::order_requests($order);
		foreach ($ids as $booking_id) {
			if (PickupView::WAITING !== PickupView::state($booking_id)) {
				return null;
			}
		}
		if (array() === $ids) {
			return null;
		}

		$kind      = PickupWords::of_bookings($ids);
		$several   = count($ids) > 1;
		$deadlines = array_map(PickupView::deadline_text(...), $ids);
		$same      = 1 === count(array_unique($deadlines));
		$sum       = 0;
		$vehicles  = array();
		foreach ($ids as $i => $booking_id) {
			$sum  += PickupPayment::due_minor($booking_id);
			$name  = PickupView::vehicle_among($booking_id, $ids);
			$rows  = array( 'number' => self::fact(__('Request no', 'mhm-rentiva'), '#' . mhmrentiva_get_display_id($booking_id)) );
			$when  = BookingTimeline::planned($booking_id);
			$where = BookingPlaces::for_booking($booking_id);
			$title = $name;
			if ($where['transfer']) {
				$route = BookingPlaces::route_text($where);
				$title = '' !== $route ? $route : $name;
				$rows += self::journey_rows($booking_id, $name);
			} else {
				if (! $several) {
					$rows['vehicle'] = self::fact(__('Vehicle', 'mhm-rentiva'), $name);
				}
				$rows['pickup'] = self::fact(__('Pickup', 'mhm-rentiva'), self::pickup_and_place($booking_id, $when['pickup'], $where['pickup']));
				$rows['return'] = self::fact(__('Return', 'mhm-rentiva'), self::moment_and_place($when['return'], $where['return']));
			}
			$rows['due'] = self::fact(PickupWords::due(PickupWords::of_booking($booking_id)), PickupView::due_text($booking_id));
			if (! $same) {
				$rows['deadline'] = self::fact(__('Answer by', 'mhm-rentiva'), $deadlines[ $i ]);
			}
			$vehicles[] = array(
				'title' => $several ? $title : '',
				'rows'  => self::shown_rows($rows, $booking_id),
			);
		}

		$note = __('There is nothing to pay now.', 'mhm-rentiva');
		if (array() !== array_filter($deadlines)) {
			$note .= ' ' . ( $several
				? PickupWords::lapses_one_by_one($kind)
				: __('If the request is not approved in this time, it is cancelled by itself and we let you know.', 'mhm-rentiva') );
		}

		return array(
			'sentences'   => $several
				? PickupWords::received_together($kind, count($ids))
				: array(
					__('The vehicle is held for you until your request is answered.', 'mhm-rentiva'),
					__('When it is approved, we send you an e-mail and your booking is confirmed.', 'mhm-rentiva'),
				),
			'deadline'    => $same ? $deadlines[0] : '',
			'note'        => $note,
			'vehicles'    => $vehicles,
			'total_label' => $several ? PickupWords::due_together($kind, count($ids)) : '',
			'total'       => $several ? PickupView::amount($sum, $order->get_currency()) : '',
			'link'        => CheckoutJourney::bookings_link($order),
			'kind'        => $kind,
		);
	}

	/**
	 * @param string $vehicle The vehicle's name.
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function journey_rows(int $booking_id, string $vehicle): array
	{
		$when   = BookingTimeline::planned($booking_id);
		$where  = BookingPlaces::for_booking($booking_id);
		$guests = (int) get_post_meta($booking_id, '_mhmrentiva_guests', true);

		return array(
			'pickup'     => self::fact(PickupWords::pickup(PickupWords::TRANSFER), self::pickup_and_place($booking_id, $when['pickup'], $where['pickup'])),
			'arrival'    => self::fact(__('Arrival', 'mhm-rentiva'), self::moment_and_place($when['return'], $where['return'], true)),
			'vehicle'    => self::fact(__('Vehicle', 'mhm-rentiva'), $vehicle),
			'passengers' => self::fact(
				__('Passengers', 'mhm-rentiva'),
				/* translators: %s: number of people travelling. */
				$guests > 0 ? sprintf(_n('%s person', '%s people', $guests, 'mhm-rentiva'), number_format_i18n($guests)) : ''
			),
		);
	}

	/**
	 * What the customer told us about a transfer beyond when, where and which
	 * vehicle: how many travel, and what the add-on that sells transfers asked
	 * for (addresses, a flight). Nothing for a rental.
	 *
	 * @return list<array{label: string, value: string}>
	 */
	public static function journey_details(int $booking_id): array
	{
		return PickupWords::TRANSFER === PickupWords::of_booking($booking_id)
			? array_values(array_diff_key(self::told_rows(self::journey_rows($booking_id, ''), $booking_id), array_flip(array( 'pickup', 'arrival', 'vehicle' ))))
			: array();
	}

	/** @return array{label: string, value: string} */
	private static function fact(string $label, string $value): array
	{
		return array(
			'label' => $label,
			'value' => $value,
		);
	}

	/**
	 * The rows as printed: an add-on may tell more about the booking.
	 *
	 * @param array<string, array{label: string, value: string}> $rows
	 * @return list<array{label: string, value: string}>
	 */
	private static function shown_rows(array $rows, int $booking_id): array
	{
		return array_values(self::told_rows($rows, $booking_id));
	}

	/**
	 * @param array<string, array{label: string, value: string}> $rows
	 * @return array<array{label: string, value: string}> By the filter's keys.
	 */
	private static function told_rows(array $rows, int $booking_id): array
	{
		/**
		 * Filters what the page says about one booking of a request that was
		 * just sent; the confirmation e-mail of a transfer takes the rows it
		 * does not have from here too. Rows are printed in their order; one without a value is
		 * left out. The keys are number, vehicle, pickup, return, due and
		 * deadline for a rental; a transfer has arrival and passengers instead
		 * of return.
		 *
		 * @param array<string, array{label: string, value: string}> $rows       Plain text; it is escaped when printed.
		 * @param int                                                $booking_id Booking post ID.
		 */
		$shown = apply_filters('mhmrentiva_request_received_rows', $rows, $booking_id);
		$clean = array();
		foreach (is_array($shown) ? $shown : $rows as $key => $row) {
			if (! is_array($row) || ! is_string($row['label'] ?? null) || ! is_string($row['value'] ?? null)) {
				// Something else came back: the page keeps its own rows.
				return self::with_a_value($rows);
			}
			$clean[ $key ] = self::fact($row['label'], $row['value']);
		}

		return self::with_a_value($clean);
	}

	/**
	 * @param array<array{label: string, value: string}> $rows
	 * @return array<array{label: string, value: string}>
	 */
	private static function with_a_value(array $rows): array
	{
		return array_filter($rows, static fn (array $row): bool => '' !== trim($row['value']));
	}

	/** @param bool $estimated The moment is worked out from the length of the journey. */
	public static function moment_and_place(?int $time, ?string $place, bool $estimated = false): string
	{
		$moment = null === $time ? '' : PickupView::moment($time);
		if ($estimated && '' !== $moment) {
			/* translators: %s: date and time. */
			$moment = sprintf(__('%s (estimated)', 'mhm-rentiva'), $moment);
		}

		return implode(' · ', array_filter(array( $moment, (string) $place )));
	}

	/** The promised span instead of the booking's start, when an add-on names one. */
	private static function pickup_and_place(int $booking_id, ?int $start, ?string $place): string
	{
		$span = PickupSpan::of($booking_id);

		return null === $span
			? self::moment_and_place($start, $place)
			: implode(' · ', array_filter(array( PickupSpan::text($span, ' '), (string) $place )));
	}

	/** @param array<string, mixed> $view received(). */
	public static function render_received(array $view): void
	{
		$steps                         = RvsSteps::items(RvsSteps::TOTAL, true, false, (string) $view['kind']);
		$steps[ RvsSteps::TOTAL - 1 ] += array( 'finished' => true );
		echo '<div class="rvs-shell rvs-journey rvs-journey--received">';
		Templates::render('partials/rvs/steps', array( 'items' => $steps ));
		Templates::render('partials/rvs/request-received', array( 'received' => $view ));
		echo '</div>';
	}

	/**
	 * The line's booking data as the booking is now: staff may have moved it to
	 * other dates or another vehicle since the order was written.
	 *
	 * @param array<string, mixed> $data The order line's snapshot.
	 * @return array<string, mixed>
	 */
	public static function as_booked(array $data, int $booking_id): array
	{
		foreach (array( 'vehicle_id', 'pickup_date', 'pickup_time', 'dropoff_date', 'dropoff_time', 'rental_days' ) as $key) {
			$now = (string) get_post_meta($booking_id, '_mhmrentiva_' . $key, true);
			if ('' !== $now) {
				$data[ $key ] = $now;
			}
		}

		return $data;
	}

	/**
	 * The money of one request on the thank-you page: what it owes, or what was
	 * paid, or neither once it is closed. In the shape of
	 * RvsBreakdown::from_booking(); a payment stands in its deposit row.
	 *
	 * @return array<string, mixed>
	 */
	public static function breakdown_of(int $booking_id): array
	{
		$breakdown            = RvsBreakdown::from_booking($booking_id);
		$breakdown['deposit'] = null;
		if (self::is_paid($booking_id)) {
			$money                = PaymentState::forBooking($booking_id);
			$breakdown['deposit'] = array(
				'label' => _x('Paid', 'payment box label', 'mhm-rentiva'),
				'html'  => BookingTimeline::recorded_html($money->ownPaid(), $money->currency()),
			);
		}

		return $breakdown;
	}

	/**
	 * For a failed order WooCommerce's template prints "Pay" without asking
	 * whether the order can be paid. Nothing about a request is paid online, so
	 * the template is told that the order is none of the failed ones.
	 *
	 * @param mixed $order_id The order WooCommerce is thanking for.
	 */
	public static function ask_for_no_payment($order_id): void
	{
		$order = wc_get_order( (int) $order_id);
		if ($order instanceof \WC_Order && $order->has_status('failed') && array() !== self::order_requests($order)) {
			self::$thanked = $order->get_id();
			add_filter('woocommerce_order_has_status', array( self::class, 'not_failed' ), 10, 3);
		}
	}

	public static function payment_may_be_asked(): void
	{
		remove_filter('woocommerce_order_has_status', array( self::class, 'not_failed' ), 10);
	}

	/**
	 * @param mixed $has    Whether the order has the status.
	 * @param mixed $order  The order.
	 * @param mixed $status What was asked.
	 * @return mixed
	 */
	public static function not_failed($has, $order = null, $status = '')
	{
		return 'failed' === $status && $order instanceof \WC_Order && self::$thanked === $order->get_id() ? false : $has;
	}
}
