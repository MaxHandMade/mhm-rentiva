<?php
/**
 * Price-input changes an admin Update may not write yet.
 *
 * @package MHM_Rentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Meta;

use MHMRentiva\Admin\Addons\AddonSelection;
use MHMRentiva\Admin\Booking\Core\BookingPricingInputs;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
use MHMRentiva\Admin\Payment\Remaining\RemainingPolicy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Should this Update's vehicle, dates, times and add-ons be kept as stored?
 *
 * Re-pricing keeps the money already collected and makes the difference owed
 * (BookingMeta::recalculate_booking_costs()). Four cases cannot be written that
 * way yet, and the price inputs then stay as stored while the rest of the
 * Update (notes, status, guests) is saved, the way a reversed date range is
 * handled (BookingEditDates):
 *
 * (i)   the new total is below what was collected -- the offline channel derives
 *       the paid amount from the total, so the excess would vanish from the
 *       record (user decision 2026-11-09: refuse and point to cancel + refund);
 * (ii)  a remaining-payment order exists for the booking, whatever its status,
 *       and the total changes -- that order was built for the old amount
 *       (WooCommerce remaining-order races). On a booking whose remainder is
 *       collected online only an order still waiting for its money counts:
 *       a paid one is part of what was collected, and the difference is
 *       owed through a new order;
 * (iii) the payments are in more than one currency and the total changes --
 *       the collected amount cannot be known (PaymentState::paid() is 0);
 * (iv)  the booking is in a refund status and the total rises -- "Process
 *       remaining" is not offered there, so the difference could not be taken.
 *
 * A pricing calendar that cannot be read (PricingUnavailable) gives no new
 * price at all, and is refused the same way.
 *
 * Asked once per booking per request: both savers (BookingEditMetaBox at 5,
 * BookingMeta::save_meta at 10) and a nested save_post (the title update) see
 * the same answer, read before anything was written.
 */
final class BookingEditPriceFloor {

	/** @var array<int, string> Booking id => refusal message ('' = allowed). */
	private static array $verdicts = array();

	/** Forget the answers (tests; a new request starts empty). */
	public static function reset(): void {
		self::$verdicts = array();
	}

	/**
	 * Decide for this booking, once. Returns true when the price inputs must stay
	 * as stored; the notice is queued the first time.
	 */
	public static function refuse( int $post_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, AddonSelection $selection ): bool {
		if ( ! array_key_exists( $post_id, self::$verdicts ) ) {
			self::$verdicts[ $post_id ] = self::decide( $post_id, $vehicle_id, $pickup_date, $pickup_time, $dropoff_date, $dropoff_time, $selection );
			if ( '' !== self::$verdicts[ $post_id ] ) {
				self::notify( $post_id, self::$verdicts[ $post_id ] );
			}
		}

		return '' !== self::$verdicts[ $post_id ];
	}

	/** Has this request refused this booking's price inputs? */
	public static function refused( int $post_id ): bool {
		return '' !== ( self::$verdicts[ $post_id ] ?? '' );
	}

	/**
	 * The stored range, the way the savers name it.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string} pickup date, pickup time, return date, return time.
	 */
	public static function stored_range( int $post_id ): array {
		return array(
			(string) get_post_meta( $post_id, '_mhmrentiva_pickup_date', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_start_time', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_dropoff_date', true ),
			(string) get_post_meta( $post_id, '_mhmrentiva_end_time', true ),
		);
	}

	/**
	 * Does any remaining-payment order point at this booking? Any status: the
	 * booking's own pointer is deleted when such an order fails or is cancelled
	 * (WooCommerceBridge), so the order meta is what is asked.
	 */
	public static function has_remaining_order( int $post_id ): bool {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}

		// The posts store drops a caller's meta_query (WC_Data_Store_WP::
		// get_wp_query_args() skips the key), which would answer with any order
		// at all. There the orders are posts and are asked directly.
		if ( ! self::orders_in_custom_tables() ) {
			return self::remaining_order_in_posts( $post_id );
		}

		$found = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				// 'all', not 'any': 'any' still leaves trashed orders out
				// (OrdersTableQuery), and the posts half counts them.
				'status'     => 'all',
				'type'       => 'shop_order',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one booking's orders, limit 1.
					array(
						'key'   => '_mhmrentiva_booking_id',
						'value' => (string) $post_id,
					),
					array(
						'key'   => '_mhmrentiva_is_remaining_payment',
						'value' => '1',
					),
				),
			)
		);

		return is_array( $found ) && array() !== $found;
	}

	/**
	 * Order statuses in which a remaining-payment order still waits for its
	 * money: a failed order keeps its payment link.
	 */
	private const OPEN_STATUSES = array( 'pending', 'on-hold', 'failed', 'checkout-draft' );

	/**
	 * Does a remaining-payment order of this booking still wait for its money?
	 * The question asked for a booking whose remainder is collected online: a
	 * paid, cancelled or refunded remaining order does not count, and an order
	 * with a payment date counts as paid whatever its status says.
	 */
	public static function has_open_remaining_order( int $post_id ): bool {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}

		if ( self::orders_in_custom_tables() ) {
			/** @var array<int|string>|\stdClass $found 'return' => 'ids': order IDs. */
			$found = wc_get_orders(
				array(
					'limit'      => -1,
					'return'     => 'ids',
					'status'     => array_map( static fn( string $status ): string => 'wc-' . $status, self::OPEN_STATUSES ),
					'type'       => 'shop_order',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one booking's orders.
						array(
							'key'   => '_mhmrentiva_booking_id',
							'value' => (string) $post_id,
						),
						array(
							'key'   => '_mhmrentiva_is_remaining_payment',
							'value' => '1',
						),
					),
				)
			);
			$ids   = is_array( $found ) ? array_map( 'intval', $found ) : array();
		} else {
			$ids = self::open_remaining_orders_in_posts( $post_id );
		}

		foreach ( $ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order
				&& in_array( $order->get_status(), self::OPEN_STATUSES, true )
				&& null === $order->get_date_paid()
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The posts-store half of has_open_remaining_order(): this booking's
	 * remaining-payment order posts in an open status.
	 *
	 * @return list<int>
	 */
	public static function open_remaining_orders_in_posts( int $post_id ): array {
		global $wpdb;

		$statuses     = array_map( static fn( string $status ): string => 'wc-' . $status, self::OPEN_STATUSES );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the placeholders are built above, one per status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a decision about money, read from the database; one booking.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_mhmrentiva_booking_id' AND b.meta_value = %s
				INNER JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_mhmrentiva_is_remaining_payment' AND r.meta_value = '1'
				WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$placeholders} )
				ORDER BY p.ID",
				array_merge( array( (string) $post_id ), $statuses )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/** Are orders kept in WooCommerce's own tables (HPOS) rather than as posts? */
	private static function orders_in_custom_tables(): bool {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * The posts-store half of has_remaining_order(): a shop_order post carrying
	 * both meta, any status.
	 */
	public static function remaining_order_in_posts( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a decision about money, read from the database; one booking, LIMIT 1.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} b ON b.post_id = p.ID AND b.meta_key = '_mhmrentiva_booking_id' AND b.meta_value = %s
				INNER JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_mhmrentiva_is_remaining_payment' AND r.meta_value = '1'
				WHERE p.post_type = 'shop_order' LIMIT 1",
				(string) $post_id
			)
		);

		return null !== $found && (int) $found > 0;
	}

	/**
	 * Does a paid order of this booking carry anything besides this booking?
	 *
	 * WooCommerceBridge books one order line per booking, so a cart with two
	 * vehicles is one order with two bookings, and PaymentState::paid() reads
	 * the whole order total for each of them -- as it does for any other product
	 * in the same cart. No per-booking share is recorded, so the amount this
	 * booking collected is unknown: re-pricing keeps the payment fields as they
	 * are and a total change is refused.
	 *
	 * An order whose lines carry no booking id (the order-level id only, older
	 * orders) counts as this booking's alone only when it has a single line.
	 */
	public static function shares_an_order( int $booking_id, PaymentState $state ): bool {
		foreach ( $state->orders() as $order_id ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$lines  = 0;
			$linked = 0;
			foreach ( $order->get_items() as $item ) {
				++$lines;
				$id = (int) $item->get_meta( '_mhmrentiva_booking_id', true );
				if ( $id > 0 ) {
					++$linked;
					if ( $id !== $booking_id ) {
						return true;
					}
				}
			}
			if ( 0 === $linked ) {
				if ( $lines > 1 || (int) $order->get_meta( '_mhmrentiva_booking_id', true ) !== $booking_id ) {
					return true;
				}
			} elseif ( $linked < $lines ) {
				// Another product shares the order.
				return true;
			}
		}

		return false;
	}

	/**
	 * Was the money taken in a currency other than the one the booking is
	 * priced in? isMixedCurrency() compares the paid orders with one another
	 * only, so a single EUR order on a TRY store reads as TRY money (PR #183,
	 * 030d58a9). No conversion is recorded: the amount collected
	 * is unknown in the booking's own currency.
	 */
	public static function paid_in_a_foreign_currency( PaymentState $state ): bool {
		return array() !== $state->orders()
			&& $state->currency() !== \MHMRentiva\Admin\Payment\WooCommerce\RemainingPaymentHandler::debt_currency();
	}

	/**
	 * Is the amount this booking collected unknown in its own currency? Mixed or
	 * foreign currencies, or an order shared with other bookings or products.
	 */
	public static function collected_is_unknown( int $booking_id, PaymentState $state ): bool {
		return $state->isMixedCurrency()
			|| self::paid_in_a_foreign_currency( $state )
			|| self::shares_an_order( $booking_id, $state );
	}

	private static function decide( int $post_id, int $vehicle_id, string $pickup_date, string $pickup_time, string $dropoff_date, string $dropoff_time, AddonSelection $selection ): string {
		// Neither a transfer nor what is no vehicle is re-priced
		// (BookingMeta::recalculate_booking_costs()).
		if ( BookingMeta::is_transfer_booking( $post_id ) || BookingResources::is_named_booking( $post_id ) ) {
			return '';
		}

		// Nothing that sets the price was changed (a note, the status, ...): there
		// is no new price to refuse, even when today's rates quote another total.
		$posted = array(
			'vehicle'   => $vehicle_id,
			'pickup'    => $pickup_date,
			'start'     => $pickup_time,
			'dropoff'   => $dropoff_date,
			'end'       => $dropoff_time,
			'selection' => $selection,
		);
		if ( BookingPricingInputs::form_view( $post_id ) === BookingPricingInputs::form_view( $post_id, $posted ) ) {
			return '';
		}

		// Collected on the total's own side of tax (paidOnPriceBasis()), so the
		// floor compares like with like.
		$state     = PaymentState::forBooking( $post_id );
		$mixed     = $state->isMixedCurrency();
		$foreign   = self::paid_in_a_foreign_currency( $state );
		$shared    = self::shares_an_order( $post_id, $state );
		$collected = $mixed || $foreign || $shared ? 0 : $state->paidOnPriceBasis();
		$type      = (string) get_post_meta( $post_id, '_mhmrentiva_payment_type', true );

		// The same mode recalculate_booking_costs() prices with, so an unchanged
		// booking compares equal to its stored total.
		// A pricing calendar that cannot be read gives no new price: the price
		// inputs stay as stored, like every refusal here (spec §2). Asked
		// before anything is written, so the guard and the re-pricing after
		// it see the stored window and never read the calendar again.
		try {
			$quote = BookingMeta::quote_total(
				$post_id,
				$vehicle_id > 0 ? $vehicle_id : (int) get_post_meta( $post_id, '_mhmrentiva_vehicle_id', true ),
				$pickup_date,
				$pickup_time,
				$dropoff_date,
				$dropoff_time,
				$selection,
				$collected > 0 || 'full' === $type ? 'full' : 'deposit'
			);
		} catch ( \MHMRentiva\Admin\Booking\Pricing\PricingUnavailable $e ) {
			$e->report( 'booking_edit', array( 'booking_id' => $post_id ) );
			return __( 'The pricing calendar cannot be read, so the vehicle, dates and add-ons were not changed. Please try again.', 'mhm-rentiva' );
		}
		if ( null === $quote ) {
			return '';
		}

		$new    = Money::toMinor( $quote['total'] );
		$stored = Money::toMinor( (float) get_post_meta( $post_id, '_mhmrentiva_total_price', true ) );
		if ( $new === $stored ) {
			return '';
		}

		// Paid at pickup: the amount collected is written down, not worked out
		// from the price. A mark cannot be taken back after a refund.
		if ( PayAtPickup::is_marked( $post_id ) && PayAtPickup::is_collected( $post_id ) ) {
			return 'paid' === (string) get_post_meta( $post_id, '_mhmrentiva_payment_status', true )
				? __( 'This booking is marked as paid. Take the payment mark back before a change that alters the price. The vehicle, dates and add-ons were not changed.', 'mhm-rentiva' )
				: RequestGate::refunded_message();
		}

		if ( $mixed ) {
			return __( 'This booking was paid in more than one currency, so the amount collected cannot be compared with a new price. The vehicle, dates and add-ons were not changed.', 'mhm-rentiva' );
		}

		if ( $foreign ) {
			return __( 'This booking was paid in a currency other than the store currency, so the amount collected cannot be compared with a new price. The vehicle, dates and add-ons were not changed.', 'mhm-rentiva' );
		}

		if ( $shared ) {
			return __( 'This booking was paid in an order that also contains other bookings or products, so the amount collected for it alone cannot be known. The vehicle, dates and add-ons were not changed. To change the price, cancel the booking and create a new one.', 'mhm-rentiva' );
		}

		// Every payment of a booking whose remainder is collected online is an
		// order, and a new price owes the difference through a new one: only an
		// order still waiting for its money was built for the old amount.
		$online = RemainingPolicy::ONLINE === RemainingPolicy::of_booking( $post_id );
		if ( $online ? self::has_open_remaining_order( $post_id ) : self::has_remaining_order( $post_id ) ) {
			return __( 'A remaining-payment link has been created for this booking, so a change that alters the total is not saved for now. The vehicle, dates and add-ons were not changed. To change the price, cancel the booking and create a new one.', 'mhm-rentiva' );
		}

		if ( $collected > 0 && $new < $collected ) {
			return sprintf(
				/* translators: 1: the new total, 2: the amount collected. */
				__( 'The new amount (%1$s) is less than what was collected (%2$s), so the vehicle, dates and add-ons were not changed. To shorten the booking, cancel it, refund the payment and create a new booking.', 'mhm-rentiva' ),
				self::money( $new ),
				self::money( $collected )
			);
		}

		$payment_status = (string) get_post_meta( $post_id, '_mhmrentiva_payment_status', true );
		if ( $new > $stored && in_array( $payment_status, array( 'partially_refunded', 'refunded' ), true ) ) {
			return __( 'This booking has been refunded, so a change that raises the total is not saved. The vehicle, dates and add-ons were not changed.', 'mhm-rentiva' );
		}

		return '';
	}

	/** One notice slot per booking: a date refusal in the same Update is kept. */
	private static function notify( int $post_id, string $message ): void {
		$earlier = BookingEditNotice::peek( $post_id );
		BookingEditNotice::queue( $post_id, '' !== $earlier && $earlier !== $message ? $earlier . ' ' . $message : $message, 'warning' );
	}

	private static function money( int $minor ): string {
		$major = Money::toMajor( $minor );
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( (float) $major ) ), ENT_QUOTES, 'UTF-8' );
		}
		return $major;
	}
}
