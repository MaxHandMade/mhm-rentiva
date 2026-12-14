<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Core\Utilities\SiteLocaleString;
use MHMRentiva\Admin\Emails\Core\Mailer;
use MHMRentiva\Admin\Emails\Core\Templates;
use MHMRentiva\Admin\Settings\Groups\EmailSettings;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How a sealed document reached the renter: one meta row per delivery,
 * separate from the document itself, so recording a delivery never changes
 * what was sealed or its hash.
 *
 * A row is canonical JSON of {doc_id, method ('email'|'printed'), at, to,
 * delivered_to_renter, test_mode, mail_ok, handed_by, request_key}; the
 * request key (null when the caller sent none) lets a repeated request find
 * the deliveries it already made. A printed row is
 * written when staff confirm the printed copy was handed to the renter, so
 * it counts as delivered; an e-mail counts only when it went to the renter's
 * own address (not in test mode, where it goes to the test address).
 *
 * @since 6.6.0
 */
final class LegalDelivery {

	public const META = '_mhmrentiva_legal_delivery';

	private const METHODS = array( 'email', 'printed' );

	/**
	 * Record one delivery of a document of this booking.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $doc_id     A document of this booking.
	 * @param array  $row        method, at, to, delivered_to_renter, test_mode, mail_ok, handed_by, request_key.
	 * @return true|WP_Error
	 */
	public static function record( int $booking_id, string $doc_id, array $row ): bool|WP_Error {
		try {
			return BookingMutex::run(
				$booking_id,
				static fn () => self::record_locked( $booking_id, $doc_id, $row ),
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return new WP_Error( 'mhmrentiva_booking_busy', __( 'This booking is being changed in another window. Try again in a moment.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
	}

	/**
	 * The part of record() that runs under the booking's lock: the document
	 * is read fresh, and an erased booking gets no row.
	 */
	private static function record_locked( int $booking_id, string $doc_id, array $row ): bool|WP_Error {
		wp_cache_delete( $booking_id, 'post_meta' );
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			return ErasedBooking::error();
		}
		// A delivery qualifies the booking for the retention lock: in the
		// trash that would keep it from being deleted; an auto-draft has no
		// copy to give.
		$not_live = LiveBooking::refusal( $booking_id );
		if ( null !== $not_live ) {
			return $not_live;
		}
		if ( null === LegalRecord::find( $booking_id, $doc_id ) ) {
			return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}

		$method = (string) ( $row['method'] ?? '' );
		if ( ! in_array( $method, self::METHODS, true ) ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'Unknown delivery method.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		$to       = isset( $row['to'] ) && is_string( $row['to'] ) && '' !== $row['to'] ? sanitize_email( $row['to'] ) : null;
		$mail_ok  = isset( $row['mail_ok'] ) ? (bool) $row['mail_ok'] : null;
		$handed   = isset( $row['handed_by'] ) ? absint( $row['handed_by'] ) : null;
		$key      = isset( $row['request_key'] ) && is_string( $row['request_key'] ) ? substr( trim( $row['request_key'] ), 0, 191 ) : '';
		$delivery = array(
			'doc_id'              => $doc_id,
			'method'              => $method,
			'at'                  => isset( $row['at'] ) ? (int) $row['at'] : time(),
			'to'                  => '' === $to ? null : $to,
			'delivered_to_renter' => (bool) ( $row['delivered_to_renter'] ?? false ),
			'test_mode'           => (bool) ( $row['test_mode'] ?? false ),
			'mail_ok'             => $mail_ok,
			'handed_by'           => $handed > 0 ? $handed : null,
			'request_key'         => '' === $key ? null : $key,
		);

		$json = LegalRecord::canonical_json( $delivery );
		if ( false === $json || false === add_post_meta( $booking_id, self::META, wp_slash( $json ), false ) ) {
			return new WP_Error( 'mhmrentiva_legal_write_failed', __( 'The delivery could not be recorded.', 'mhm-rentiva' ), array( 'status' => 500 ) );
		}

		return true;
	}

	/**
	 * The deliveries of one document, oldest first.
	 *
	 * @return array<int, array>
	 */
	public static function for_doc( int $booking_id, string $doc_id ): array {
		return array_values(
			array_filter(
				self::all( $booking_id ),
				static fn ( array $delivery ): bool => $delivery['doc_id'] === $doc_id
			)
		);
	}

	/**
	 * The deliveries one request made, oldest first.
	 *
	 * @return array<int, array>
	 */
	public static function for_request( int $booking_id, string $request_key ): array {
		$out = array();
		foreach ( self::all( $booking_id ) as $delivery ) {
			if ( '' !== $request_key && ( $delivery['request_key'] ?? null ) === $request_key ) {
				$out[] = $delivery;
			}
		}

		return $out;
	}

	/**
	 * Every delivery row of a booking, oldest first.
	 *
	 * @return array<int, array>
	 */
	public static function all( int $booking_id ): array {
		$out = array();
		foreach ( get_post_meta( $booking_id, self::META, false ) as $row ) {
			$delivery = is_string( $row ) ? json_decode( $row, true ) : null;
			if ( is_array( $delivery ) && isset( $delivery['doc_id'] ) ) {
				$out[] = $delivery;
			}
		}

		return $out;
	}

	/**
	 * Whether the renter has the document: an e-mail that reached their own
	 * address, or a printed copy handed to them.
	 */
	public static function was_delivered( int $booking_id, string $doc_id ): bool {
		foreach ( self::for_doc( $booking_id, $doc_id ) as $delivery ) {
			if ( 'printed' === ( $delivery['method'] ?? '' ) || true === ( $delivery['delivered_to_renter'] ?? false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a delivery row means the copy need not be given again: a
	 * printed copy, an e-mail that reached the renter, or an e-mail sent to
	 * the test address while test mode is still on. Once test mode is off a
	 * test-mode row no longer counts, so the renter gets the real copy.
	 * (Whether the renter actually has it is was_delivered(); this is only
	 * whether to try again.)
	 */
	public static function counts_as_given( array $row ): bool {
		if ( 'printed' === ( $row['method'] ?? '' ) || true === ( $row['delivered_to_renter'] ?? false ) ) {
			return true;
		}

		return 'email' === ( $row['method'] ?? '' )
			&& true === ( $row['mail_ok'] ?? false )
			&& true === ( $row['test_mode'] ?? false )
			&& EmailSettings::is_test_mode();
	}

	/**
	 * E-mail a document to the renter and return the delivery row to record.
	 *
	 * Call it outside the booking's lock: mail can be slow, and listeners on
	 * the sent mail may take the lock themselves. It does not record the row;
	 * the caller passes the result to record().
	 *
	 * The e-mail log keeps only the document's type, ID and short hash and
	 * the booking ID as the mail's context, not the renter's details the
	 * template prints.
	 *
	 * @param int    $booking_id   Booking ID.
	 * @param array  $doc          A sealed envelope of this booking.
	 * @param string $template_key A key of the e-mail template registry.
	 * @param array  $attached     Further sealed envelopes the same e-mail carries
	 *                             (an agreement's addendum); the caller records
	 *                             the returned row for each of them too.
	 * @return array{method:string,at:int,to:?string,delivered_to_renter:bool,test_mode:bool,mail_ok:bool,handed_by:null}
	 */
	public static function send_email( int $booking_id, array $doc, string $template_key, array $attached = array() ): array {
		$test_mode = EmailSettings::is_test_mode();
		$row       = array(
			'method'              => 'email',
			'at'                  => time(),
			'to'                  => null,
			'delivered_to_renter' => false,
			'test_mode'           => $test_mode,
			'mail_ok'             => false,
			'handed_by'           => null,
		);

		$context = Mailer::getBookingContext( $booking_id );
		$to      = is_array( $context ) ? (string) ( $context['customer']['email'] ?? '' ) : '';
		if ( '' === $to || ! isset( Templates::registry()[ $template_key ] ) ) {
			return $row;
		}

		$context['legal_document'] = array(
			'doc_id'   => (string) $doc['doc_id'],
			'doc_type' => (string) $doc['doc_type'],
			'version'  => (int) $doc['version'],
			'hash12'   => LegalRecord::short_hash( $doc ),
		);

		list( $subject, $body ) = SiteLocaleString::in_site_locale(
			static function () use ( $template_key, $context, $doc, $attached ): array {
				$context['legal_document']['html']             = LegalDocRenderer::html( $doc, 'email' );
				$context['legal_document']['attachments_html'] = implode(
					'',
					array_map( static fn ( array $more ): string => LegalDocRenderer::html( $more, 'email' ), $attached )
				);
				return Mailer::render_in_site_locale( $template_key, $context );
			}
		);

		$result = Mailer::send_operator_message(
			$template_key,
			$to,
			(string) $subject,
			(string) $body,
			array(
				'legal_doc'  => (string) $doc['doc_type'],
				'doc_id'     => (string) $doc['doc_id'],
				'hash12'     => LegalRecord::short_hash( $doc ),
				// Lets the e-mail log eraser keep this entry while the
				// booking is kept for its retention period.
				'booking_id' => $booking_id,
			)
		);

		$row['to']                  = $result['to'];
		$row['mail_ok']             = (bool) $result['sent'];
		$row['delivered_to_renter'] = $result['sent'] && ! $test_mode && $result['to'] === $to;

		return $row;
	}
}
