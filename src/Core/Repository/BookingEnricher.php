<?php
declare(strict_types=1);

namespace MHMRentiva\Core\Repository;

use MHMRentiva\Admin\Booking\Resource\BookingResources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared customer-info enrichment for booking / operation row sets.
 *
 * Extracted (behaviour-preserving) from the customer-name fallback that was
 * duplicated in DashboardService::get_recent_bookings_paginated() and
 * ReportRepository::get_upcoming_operations_paginated().
 *
 * Invariant: phone enrichment runs ONLY for rows that already carry a
 * 'customer_phone' key. Dashboard rows have no such key (left untouched);
 * Report rows do (phone fallback preserved). This keeps both call sites
 * byte-for-byte identical in behaviour to their pre-refactor state.
 */
final class BookingEnricher {

	/**
	 * Fill a missing customer_name (and customer_phone, when that key already
	 * exists on the row) from the linked WooCommerce order first, then the
	 * linked WordPress user.
	 *
	 * @param array<int,array<string,mixed>> $rows Mutated in place by reference.
	 */
	public static function enrich_customer_info( array &$rows ): void {
		foreach ( $rows as &$row ) {
			if ( ! empty( $row['customer_name'] ) || empty( $row['id'] ) ) {
				continue;
			}

			$booking_id  = (int) $row['id'];
			$wants_phone = array_key_exists( 'customer_phone', $row );

			// Try WooCommerce order.
			if ( function_exists( 'wc_get_order' ) ) {
				$order_id = \MHMRentiva\Admin\Core\Utilities\BookingQueryHelper::reference_order_id( $booking_id );

				if ( $order_id ) {
					$order = wc_get_order( $order_id );
					if ( $order ) {
						$first = $order->get_billing_first_name();
						$last  = $order->get_billing_last_name();
						if ( $first || $last ) {
							$row['customer_name'] = trim( $first . ' ' . $last );
						}
						if ( $wants_phone && empty( $row['customer_phone'] ) ) {
							$row['customer_phone'] = $order->get_billing_phone();
						}
						continue;
					}
				}
			}

			// Try WordPress user.
			$user_id = get_post_meta( $booking_id, '_mhmrentiva_customer_user_id', true );
			if ( $user_id ) {
				$user = get_userdata( (int) $user_id );
				if ( $user ) {
					$first = $user->first_name;
					$last  = $user->last_name;
					if ( $first || $last ) {
						$row['customer_name'] = trim( $first . ' ' . $last );
					}
					if ( $wants_phone && empty( $row['customer_phone'] ) ) {
						$row['customer_phone'] = \MHMRentiva\Admin\Customers\CustomerContact::phone( (int) $user_id );
					}
				}
			}
		}
		unset( $row );
	}

	/**
	 * Fill an empty vehicle_title with what was booked, for a booking that
	 * takes no vehicle. Give it bookings only: a row of another table may
	 * carry a booking's number.
	 *
	 * @param array<int,array<string,mixed>> $rows Mutated in place by reference.
	 */
	public static function name_what_was_booked( array &$rows ): void {
		foreach ( $rows as &$row ) {
			if ( empty( $row['vehicle_title'] ) && ! empty( $row['id'] ) ) {
				$booked = BookingResources::label_of( (int) $row['id'] );
				if ( '' !== $booked ) {
					$row['vehicle_title'] = $booked;
				}
			}
		}
		unset( $row );
	}
}
