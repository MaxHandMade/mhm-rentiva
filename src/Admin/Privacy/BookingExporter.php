<?php
/**
 * A person's bookings in the core personal data export.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Privacy;

use MHMRentiva\Admin\Booking\Core\PaymentView;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalDocRenderer;
use MHMRentiva\Admin\Booking\Legal\LegalLock;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Payment\Core\Money;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\PickupPayment;
use MHMRentiva\Admin\Payment\Pickup\PickupWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exporter callback for `mhm-rentiva-bookings`.
 *
 * Every booking that matches, active or closed: the right of access covers
 * all of them. The History box's entries go out in full, staff notes included
 * (the box itself tells staff so). Left out: who
 * cancelled and with which roles (the operator's data), the internal action
 * log, internal IDs.
 *
 * The booking's sealed legal documents go out one entry each: type, version,
 * when sealed, until when kept, fingerprint and what the document says --
 * without the staff who sealed or handed it over and without additional
 * drivers, whose details are not the requester's.
 */
final class BookingExporter {

	public const GROUP_ID = 'mhm-rentiva-bookings';

	private const PER_PAGE = 50;

	/**
	 * Core exporter callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$page = max( 1, $page );
		$ids  = BookingMatcher::ids( $email, 'all', self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'Bookings', 'mhm-rentiva' ),
				'item_id'     => 'booking-' . $id,
				'data'        => self::fields( $id ),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $ids ) < self::PER_PAGE,
		);
	}

	/**
	 * Name/value pairs for one booking; empty values are left out.
	 *
	 * @param int $id Booking ID.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function fields( int $id ): array {
		$meta = static function ( string $key ) use ( $id ): string {
			$v = get_post_meta( $id, $key, true );
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		};

		$vehicle_id   = (int) $meta( '_mhmrentiva_vehicle_id' );
		$cancellation = get_post_meta( $id, '_mhmrentiva_cancellation_data', true );
		$cancellation = is_array( $cancellation ) ? $cancellation : array();
		$receipt_id   = (int) $meta( '_mhmrentiva_receipt_attachment_id' );
		$payment      = $meta( '_mhmrentiva_payment_status' );
		// Current key first, then the legacy spellings the matcher also finds.
		$first = static function ( array $keys ) use ( $meta ): string {
			foreach ( $keys as $key ) {
				if ( '' !== $meta( $key ) ) {
					return $meta( $key );
				}
			}
			return '';
		};
		// BookingState reads the legacy status key when the current one is absent.
		$status = $first( array( '_mhmrentiva_status', '_mhmrentiva_booking_status' ) );
		$name   = $meta( '_mhmrentiva_customer_name' );
		if ( '' === $name ) {
			$name = trim( $meta( '_mhmrentiva_customer_first_name' ) . ' ' . $meta( '_mhmrentiva_customer_last_name' ) );
		}
		if ( '' === $name ) {
			$name = $first( array( '_mhmrentiva_booking_customer_name', '_mhmrentiva_booking_customer_first_name', '_mhmrentiva_contact_name' ) );
		}

		$pairs = array(
			__( 'Booking number', 'mhm-rentiva' )       => (string) $id,
			__( 'Status', 'mhm-rentiva' )               => '' !== $status ? Status::get_label( $status ) : '',
			__( 'Vehicle', 'mhm-rentiva' )              => $vehicle_id > 0 ? get_the_title( $vehicle_id ) : '',
			__( 'Booked service', 'mhm-rentiva' )       => BookingResources::label_of( $id ),
			__( 'Pick-up date', 'mhm-rentiva' )         => trim( $meta( '_mhmrentiva_pickup_date' ) . ' ' . $meta( '_mhmrentiva_start_time' ) ),
			__( 'Return date', 'mhm-rentiva' )          => trim( ( '' !== $meta( '_mhmrentiva_return_date' ) ? $meta( '_mhmrentiva_return_date' ) : $meta( '_mhmrentiva_dropoff_date' ) ) . ' ' . $meta( '_mhmrentiva_end_time' ) ),
			__( 'Name', 'mhm-rentiva' )                 => $name,
			__( 'E-mail', 'mhm-rentiva' )               => $first( array( '_mhmrentiva_customer_email', '_mhmrentiva_booking_customer_email', '_mhmrentiva_contact_email' ) ),
			__( 'Phone', 'mhm-rentiva' )                => $first( array( '_mhmrentiva_customer_phone', '_mhmrentiva_booking_customer_phone', '_mhmrentiva_contact_phone' ) ),
			__( 'Guests', 'mhm-rentiva' )               => $meta( '_mhmrentiva_guests' ),
			__( 'Pick-up address', 'mhm-rentiva' )      => $meta( '_mhmrentiva_transfer_pickup_address' ),
			__( 'Pick-up position', 'mhm-rentiva' )     => $meta( '_mhmrentiva_transfer_pickup_point' ),
			__( 'Drop-off address', 'mhm-rentiva' )     => $meta( '_mhmrentiva_transfer_dropoff_address' ),
			__( 'Drop-off position', 'mhm-rentiva' )    => $meta( '_mhmrentiva_transfer_dropoff_point' ),
			__( 'Special notes', 'mhm-rentiva' )        => $meta( '_mhmrentiva_special_notes' ),
			__( 'Booking note', 'mhm-rentiva' )         => trim( (string) get_post_field( 'post_content', $id ) ),
			__( 'Total', 'mhm-rentiva' )                => $meta( '_mhmrentiva_total_price' ),
			// A closed booking's former order: no link names it any more.
			__( 'Order number', 'mhm-rentiva' )         => $meta( '_mhmrentiva_detached_order_id' ),
			__( 'Payment status', 'mhm-rentiva' )       => '' !== $payment ? PaymentView::label( $payment ) : '',
			__( 'Payment collection', 'mhm-rentiva' )   => PayAtPickup::is_marked( $id ) ? PickupWords::method( PickupWords::of_booking( (int) $id ) ) : '',
			__( 'Amount collected', 'mhm-rentiva' )     => '' !== $meta( PickupPayment::COLLECTED_META ) ? (string) Money::toMajor( (int) $meta( PickupPayment::COLLECTED_META ) ) : '',
			__( 'Cancellation reason', 'mhm-rentiva' )  => is_scalar( $cancellation['cancellation_reason'] ?? null ) ? (string) $cancellation['cancellation_reason'] : '',
			__( 'Cancelled via', 'mhm-rentiva' )        => is_scalar( $cancellation['cancelled_via'] ?? null ) ? (string) $cancellation['cancelled_via'] : '',
			__( 'Refund reason', 'mhm-rentiva' )        => $meta( '_mhmrentiva_refund_reason' ),
			__( 'Refund reference', 'mhm-rentiva' )     => $meta( '_mhmrentiva_refund_completed_reference' ),
			__( 'Refund review reason', 'mhm-rentiva' ) => $meta( '_mhmrentiva_refund_review_dismissed_reason' ),
			__( 'Payment receipt', 'mhm-rentiva' )      => $receipt_id > 0 ? (string) wp_get_attachment_url( $receipt_id ) : '',
			__( 'Payment receipt note', 'mhm-rentiva' ) => $meta( '_mhmrentiva_receipt_note' ),
			__( 'Rental agreement accepted', 'mhm-rentiva' ) => \MHMRentiva\Helpers\AgreementText::acceptance_line( $meta( '_mhmrentiva_terms_accepted_at' ), $meta( '_mhmrentiva_terms_version' ) ),
			__( 'History', 'mhm-rentiva' )              => self::history( $id ),
		);

		$out = array();
		foreach ( $pairs as $name_label => $value ) {
			if ( '' !== $value ) {
				$out[] = array(
					'name'  => $name_label,
					'value' => $value,
				);
			}
		}

		return array_merge( $out, self::legal_documents( $id ) );
	}

	/**
	 * Payload keys that name staff, at any depth.
	 */
	private const LEGAL_STAFF_KEYS = array( 'staff_name', 'created_by', 'handed_by', 'staff_user_id' );

	/**
	 * Payload keys by which one document points at another: internal IDs,
	 * not the person's data.
	 */
	private const LEGAL_REF_KEYS = array( 'agreement_ref', 'pickup_ref', 'base_doc_id' );

	/**
	 * One name/value pair per sealed legal document of the booking.
	 *
	 * @param int $id Booking ID.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function legal_documents( int $id ): array {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$out    = array();
		// A document carries the date its retention period would end, but only
		// a locked booking is really kept that long: an unlocked one (unpaid,
		// cancelled) can be deleted with its documents at any time.
		$kept = LegalLock::is_locked( $id );
		foreach ( LegalRecord::all( $id ) as $doc ) {
			$payload = self::legal_payload( $doc['payload'] );

			/**
			 * Filters what a legal document puts in the personal data export.
			 *
			 * @since 6.6.0
			 *
			 * @param array $payload The document's payload without staff and additional drivers.
			 * @param array $doc     The sealed envelope.
			 */
			$payload = (array) apply_filters( 'mhmrentiva_legal_doc_export_payload', $payload, $doc );

			$lines = array(
				/* translators: %s: date and time */
				sprintf( __( 'Sealed: %s', 'mhm-rentiva' ), (string) wp_date( $format, (int) ( $doc['created_at'] ?? 0 ) ) ),
			);
			if ( $kept && ! empty( $doc['retain_until'] ) ) {
				/* translators: %s: date */
				$lines[] = sprintf( __( 'Kept until: %s', 'mhm-rentiva' ), (string) $doc['retain_until'] );
			}
			/* translators: 1: hash algorithm name, 2: document hash */
			$lines[] = sprintf( __( 'Document fingerprint (%1$s): %2$s', 'mhm-rentiva' ), (string) ( $doc['hash_alg'] ?? '' ), (string) ( $doc['hash'] ?? '' ) );
			$lines   = array_merge( $lines, self::flatten( $payload, '' ), self::deliveries( $id, (string) $doc['doc_id'], $format ) );

			$out[] = array(
				'name'  => sprintf(
					/* translators: 1: document name, 2: version number */
					__( 'Booking document: %1$s (version %2$d)', 'mhm-rentiva' ),
					LegalDocRenderer::type_label( (string) $doc['doc_type'] ),
					(int) $doc['version']
				),
				'value' => implode( "\n", $lines ),
			);
		}

		$lifts = self::lock_lifts( $id, $format );
		if ( array() !== $lifts ) {
			$out[] = array(
				'name'  => __( 'Retention lock lifted', 'mhm-rentiva' ),
				'value' => implode( "\n", $lifts ),
			);
		}

		return $out;
	}

	/**
	 * How a document reached the renter, one line per delivery. A test-mode
	 * e-mail went to the site's test address, not the renter's: its address
	 * is left out. Who handed a printed copy over is staff, also left out.
	 *
	 * @return string[]
	 */
	private static function deliveries( int $id, string $doc_id, string $format ): array {
		$lines = array();
		foreach ( LegalDelivery::for_doc( $id, $doc_id ) as $row ) {
			$when = (string) wp_date( $format, (int) ( $row['at'] ?? 0 ) );
			if ( 'printed' === ( $row['method'] ?? '' ) ) {
				/* translators: %s: date and time */
				$lines[] = sprintf( __( 'Printed copy handed over, %s', 'mhm-rentiva' ), $when );
			} elseif ( true !== ( $row['mail_ok'] ?? false ) ) {
				/* translators: %s: date and time */
				$lines[] = sprintf( __( 'E-mail could not be sent, %s', 'mhm-rentiva' ), $when );
			} elseif ( true === ( $row['test_mode'] ?? false ) ) {
				/* translators: %s: date and time */
				$lines[] = sprintf( __( 'Test mode — did not reach the renter, %s', 'mhm-rentiva' ), $when );
			} elseif ( true === ( $row['delivered_to_renter'] ?? false ) ) {
				/* translators: 1: date and time, 2: e-mail address */
				$lines[] = sprintf( __( 'E-mail, %1$s, %2$s', 'mhm-rentiva' ), $when, (string) ( $row['to'] ?? '' ) );
			}
		}

		return $lines;
	}

	/**
	 * When the retention lock was lifted and why, without who lifted it.
	 * The reason is free text staff wrote; it goes out as the booking screen
	 * shows it.
	 *
	 * @return string[]
	 */
	private static function lock_lifts( int $id, string $format ): array {
		$lines = array();
		foreach ( (array) get_post_meta( $id, LegalLock::UNLOCK_META, false ) as $row ) {
			$data = is_string( $row ) ? json_decode( $row, true ) : null;
			if ( ! is_array( $data ) || ! isset( $data['at'] ) ) {
				continue;
			}
			$lines[] = (string) wp_date( $format, (int) $data['at'] ) . ' — ' . (string) ( $data['reason'] ?? '' );
		}

		return $lines;
	}

	/**
	 * A payload without staff keys and without the additional drivers'
	 * entries of `driver_checks` (the renter's own entry stays).
	 *
	 * @param array $payload Document payload.
	 */
	private static function legal_payload( array $payload ): array {
		foreach ( $payload as $key => $value ) {
			if ( is_string( $key ) && ( in_array( $key, self::LEGAL_STAFF_KEYS, true ) || in_array( $key, self::LEGAL_REF_KEYS, true ) ) ) {
				unset( $payload[ $key ] );
				continue;
			}
			if ( 'driver_checks' === $key && is_array( $value ) ) {
				$renter          = array_filter(
					$value,
					static fn ( $driver ): bool => is_array( $driver ) && 'renter' === ( $driver['role'] ?? '' )
				);
				$payload[ $key ] = self::legal_payload( array_values( $renter ) );
				continue;
			}
			if ( is_array( $value ) ) {
				$payload[ $key ] = self::legal_payload( $value );
			}
		}

		return $payload;
	}

	/**
	 * "path: value" lines of a nested array.
	 *
	 * @param array  $data   Data.
	 * @param string $prefix Path so far.
	 * @return string[]
	 */
	private static function flatten( array $data, string $prefix ): array {
		$lines = array();
		foreach ( $data as $key => $value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) ) {
				$lines = array_merge( $lines, self::flatten( $value, $path ) );
			} elseif ( is_bool( $value ) ) {
				$lines[] = $path . ': ' . ( $value ? __( 'Yes', 'mhm-rentiva' ) : __( 'No', 'mhm-rentiva' ) );
			} elseif ( null !== $value && '' !== (string) $value ) {
				$lines[] = $path . ': ' . (string) $value;
			}
		}

		return $lines;
	}

	/**
	 * When a History entry was written, as a site date and time.
	 *
	 * `at` is the UTC instant (current writer); older entries only carry
	 * `timestamp`, a site-local clock reading, shown the way the box does.
	 *
	 * @param array<string, mixed> $entry History entry.
	 * @return string
	 */
	private static function when( array $entry ): string {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		if ( isset( $entry['at'] ) && is_numeric( $entry['at'] ) && (int) $entry['at'] > 0 ) {
			return (string) wp_date( $format, (int) $entry['at'] );
		}
		if ( isset( $entry['timestamp'] ) && is_numeric( $entry['timestamp'] ) && (int) $entry['timestamp'] > 0 ) {
			return (string) date_i18n( $format, (int) $entry['timestamp'] );
		}

		return '';
	}

	/**
	 * The History box's entries, one per line: "date — type — note".
	 *
	 * @param int $id Booking ID.
	 * @return string
	 */
	private static function history( int $id ): string {
		$history = BookingMeta::history_sorted( $id );

		$lines = array();
		foreach ( $history as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$note = trim( (string) ( $entry['note'] ?? '' ) );
			if ( '' === $note && isset( $entry['payment_from'], $entry['payment_to'] ) ) {
				$note = PaymentView::label( (string) $entry['payment_from'] ) . ' → ' . PaymentView::label( (string) $entry['payment_to'] );
			}
			$lines[] = implode(
				' — ',
				array_filter(
					array(
						self::when( $entry ),
						BookingMeta::get_history_type_label( (string) ( $entry['type'] ?? 'note' ) ),
						$note,
					),
					static fn( string $part ): bool => '' !== $part
				)
			);
		}

		return implode( "\n", $lines );
	}
}
