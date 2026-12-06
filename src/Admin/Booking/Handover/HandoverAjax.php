<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Actions\BookingActionGuard;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalDocRenderer;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Helpers\Sanitizer;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Issuing a handover or return record from the booking screen, and
 * confirming that a printed copy was handed to the renter.
 *
 * Issuing a handover record first gives the renter their copy of the rental
 * agreement (or goes on without it only with a written reason). Under the
 * booking's lock the status is read again, the record is sealed and, when
 * asked, the status changes; the e-mail is sent after the lock is released.
 * A repeated request (the same request key) seals nothing new and makes only
 * the deliveries that did not happen.
 *
 * A printed copy counts as given only when staff confirm they handed it
 * over; one confirmation covers the whole printed package (the agreement,
 * the changes after acceptance and the record).
 *
 * @since 6.6.0
 */
final class HandoverAjax {

	public const TEMPLATES = array(
		HandoverRecord::PICKUP => 'handover_pickup_customer',
		HandoverRecord::RETURN => 'handover_return_customer',
	);

	private const METHODS = array( 'email', 'printed' );

	public static function register(): void {
		add_action( 'wp_ajax_mhmrentiva_handover_issue', array( self::class, 'ajax_issue' ) );
		add_action( 'wp_ajax_mhmrentiva_handover_mark_printed', array( self::class, 'ajax_mark_printed' ) );
	}

	public static function ajax_issue(): void {
		// The guard below verifies the nonce again and responds; this line keeps
		// the check where the request is read.
		if ( false === check_ajax_referer( DocumentsMetaBox::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
		}
		// Authorizes: nonce + post type + current_user_can( 'edit_post', $id ) on the requested booking.
		$booking_id = BookingActionGuard::authorize( DocumentsMetaBox::NONCE );
		if ( $booking_id <= 0 || ! current_user_can( 'edit_post', $booking_id ) ) {
			return;
		}
		$request = VerifiedRequest::from( $_POST );
		$fields  = json_decode( (string) $request->raw( 'fields' ), true );
		$reasons = array();
		foreach ( array( 'agreement', 'missing_fields', 'no_pickup_doc' ) as $key ) {
			$given           = $request->arr( 'reasons' )[ $key ] ?? '';
			$reasons[ $key ] = is_string( $given ) ? $given : '';
		}

		$result = self::issue(
			$booking_id,
			sanitize_key( $request->text( 'type' ) ),
			is_array( $fields ) ? $fields : array(),
			array_map( 'sanitize_key', array_filter( $request->arr( 'methods' ), 'is_string' ) ),
			$request->text( 'request_key' ),
			'1' === $request->text( 'set_status' ),
			$reasons
		);
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'missing' => is_array( $data['missing'] ?? null ) ? $data['missing'] : array(),
				)
			);
		}

		wp_send_json_success(
			array(
				'doc_id'        => (string) $result['doc']['doc_id'],
				'badge'         => $result['badge'],
				'print_url'     => $result['print_url'],
				'print_doc_ids' => $result['print_doc_ids'],
				'message'       => self::message( $result ),
				'html'          => HandoverMetaBox::render_html( $booking_id ),
				'documents'     => DocumentsMetaBox::render_html( $booking_id ),
				// The edit form on the same screen still holds the status it
				// was drawn with; saving it would send that status back.
				'status'        => Status::get( $booking_id ),
			)
		);
	}

	public static function ajax_mark_printed(): void {
		// The guard below verifies the nonce again and responds; this line keeps
		// the check where the request is read.
		if ( false === check_ajax_referer( DocumentsMetaBox::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
		}
		// Authorizes: nonce + post type + current_user_can( 'edit_post', $id ) on the requested booking.
		$booking_id = BookingActionGuard::authorize( DocumentsMetaBox::NONCE );
		if ( $booking_id <= 0 || ! current_user_can( 'edit_post', $booking_id ) ) {
			return;
		}
		$doc_ids = array_map( 'sanitize_key', array_filter( VerifiedRequest::from( $_POST )->arr( 'doc_ids' ), 'is_string' ) );

		$result = self::mark_printed( $booking_id, $doc_ids );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message'   => __( 'Recorded: the printed copies were handed to the renter.', 'mhm-rentiva' ),
				'html'      => HandoverMetaBox::render_html( $booking_id ),
				'documents' => DocumentsMetaBox::render_html( $booking_id ),
			)
		);
	}

	/**
	 * Issue a handover or return record.
	 *
	 * @param string               $type        HandoverRecord::PICKUP or HandoverRecord::RETURN.
	 * @param array<string, mixed> $fields      What the box sent; `supersedes` names the record a correction replaces.
	 * @param string[]             $methods     'email' and/or 'printed'.
	 * @param string               $request_key The box's key for this request (a retry sends the same one).
	 * @param bool                 $set_status  Move the booking to In progress (handover) or Completed (return).
	 * @param array<string, string> $reasons    Written reasons to go on without something: 'agreement',
	 *                                          'missing_fields', 'no_pickup_doc'.
	 * @return array{doc:array,deliveries:array<int, array>,print_doc_ids:string[],print_url:string,badge:string}|WP_Error
	 */
	public static function issue( int $booking_id, string $type, array $fields, array $methods, string $request_key, bool $set_status, array $reasons ): array|WP_Error {
		$methods     = array_values( array_intersect( self::METHODS, $methods ) );
		$request_key = trim( $request_key );
		if ( ! in_array( $type, HandoverRecord::TYPES, true ) || array() === $methods || '' === $request_key || strlen( $request_key ) > 150 ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'The document request is incomplete.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}
		if ( self::closed( Status::get( $booking_id ) ) ) {
			return self::closed_error();
		}
		if ( in_array( 'email', $methods, true ) && ! is_email( (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true ) ) ) {
			return new WP_Error( 'mhmrentiva_handover_no_email', __( 'This booking has no e-mail address. Give a printed copy.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}

		$doc     = self::sealed_for_request( $booking_id, $type, $request_key );
		$package = array();
		if ( null === $doc ) {
			$sealed = self::seal( $booking_id, $type, $fields, $methods, $request_key, $set_status, $reasons );
			if ( is_wp_error( $sealed ) ) {
				return $sealed;
			}
			$doc = $sealed;
		}

		if ( in_array( 'printed', $methods, true ) ) {
			$package = self::print_package( $booking_id, $doc );
			if ( is_wp_error( $package ) ) {
				return $package;
			}
		}

		if ( in_array( 'email', $methods, true ) && ! self::emailed( $booking_id, $doc ) ) {
			$row                = LegalDelivery::send_email( $booking_id, $doc, self::TEMPLATES[ $type ] );
			$row['request_key'] = $request_key;
			$recorded           = LegalDelivery::record( $booking_id, (string) $doc['doc_id'], $row );
			if ( is_wp_error( $recorded ) ) {
				return $recorded;
			}
			self::after_delivery( $booking_id, $doc, $row );
		}

		return array(
			'doc'           => $doc,
			'deliveries'    => self::latest_deliveries( $booking_id, $doc ),
			'print_doc_ids' => $package,
			'print_url'     => array() === $package ? '' : LegalPrintEndpoint::url( $booking_id, self::printable( $booking_id, $package ) ),
			'badge'         => HandoverMetaBox::badge( $booking_id, $doc ),
		);
	}

	/**
	 * Record that the printed copies of these documents were handed to the
	 * renter. Every document must be this booking's, or nothing is recorded.
	 *
	 * @param string[] $doc_ids
	 * @return true|WP_Error
	 */
	public static function mark_printed( int $booking_id, array $doc_ids ): bool|WP_Error {
		$doc_ids = array_values( array_unique( array_filter( array_map( 'strval', $doc_ids ) ) ) );
		if ( array() === $doc_ids ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'The document request is incomplete.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		$docs = array();
		foreach ( $doc_ids as $doc_id ) {
			$doc = LegalRecord::find( $booking_id, $doc_id );
			if ( null === $doc ) {
				return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
			}
			$docs[ $doc_id ] = $doc;
		}

		// A printed agreement carries the changes after acceptance as the
		// booking stands now; handing it over hands those over too.
		foreach ( $docs as $doc ) {
			if ( AgreementSeal::DOC_TYPE === $doc['doc_type'] ) {
				$addendum = AgreementCopy::addendum( $booking_id, $doc );
				if ( is_wp_error( $addendum ) ) {
					return $addendum;
				}
				if ( null !== $addendum ) {
					$docs[ (string) $addendum['doc_id'] ] = $addendum;
				}
			}
		}

		foreach ( $docs as $doc ) {
			if ( self::handed_over( $booking_id, $doc ) ) {
				continue;
			}
			$row      = array(
				'method'              => 'printed',
				'at'                  => time(),
				'to'                  => null,
				'delivered_to_renter' => true,
				'test_mode'           => false,
				'mail_ok'             => null,
				'handed_by'           => get_current_user_id(),
				'request_key'         => null,
			);
			$recorded = LegalDelivery::record( $booking_id, (string) $doc['doc_id'], $row );
			if ( is_wp_error( $recorded ) ) {
				return $recorded;
			}
			self::after_delivery( $booking_id, $doc, $row );
		}

		return true;
	}

	/**
	 * The documents a printed handover hands over together, in print order:
	 * the agreement and the changes after it while the renter does not hold
	 * them, then the record.
	 *
	 * Without `$seal_addendum` (a screen being drawn) the changes after
	 * acceptance are not sealed here; the print page and the confirmation
	 * seal them.
	 *
	 * @return string[]|WP_Error
	 */
	public static function print_package( int $booking_id, array $doc, bool $seal_addendum = true ): array|WP_Error {
		$ids = array();
		if ( HandoverRecord::PICKUP === $doc['doc_type'] ) {
			$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
			if ( null !== $agreement && ! AgreementCopy::copy_is_with_renter( $booking_id, $agreement ) ) {
				$ids[] = (string) $agreement['doc_id'];
				if ( $seal_addendum ) {
					$addendum = AgreementCopy::addendum( $booking_id, $agreement );
					if ( is_wp_error( $addendum ) ) {
						return $addendum;
					}
					if ( null !== $addendum ) {
						$ids[] = (string) $addendum['doc_id'];
					}
				}
			}
		}
		$ids[] = (string) $doc['doc_id'];

		return $ids;
	}

	/**
	 * Everything up to and including the seal: the checks, the agreement
	 * copy, the payload, then the lock.
	 *
	 * @param array<string, mixed>  $fields
	 * @param string[]              $methods
	 * @param array<string, string> $reasons
	 */
	private static function seal( int $booking_id, string $type, array $fields, array $methods, string $request_key, bool $set_status, array $reasons ): array|WP_Error {
		$reason     = static function ( string $key ) use ( $reasons ): ?string {
			$text = is_string( $reasons[ $key ] ?? null ) ? trim( Sanitizer::lines( $reasons[ $key ] ) ) : '';

			return '' === $text ? null : mb_substr( $text, 0, 2000 );
		};
		$supersedes = is_string( $fields['supersedes'] ?? null ) && '' !== $fields['supersedes'] ? sanitize_key( $fields['supersedes'] ) : null;
		$latest     = LegalRecord::latest( $booking_id, $type );
		if ( null === $supersedes && null !== $latest ) {
			return new WP_Error( 'mhmrentiva_handover_exists', __( 'This record was already issued. To change it, make a correction.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
		if ( null !== $supersedes && ( null === $latest || $latest['doc_id'] !== $supersedes ) ) {
			return new WP_Error( 'mhmrentiva_handover_stale', __( 'A newer version of this record exists. Reload the page.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}

		if ( HandoverRecord::RETURN === $type && null === HandoverRecord::delivered_pickup( $booking_id ) && null === $reason( 'no_pickup_doc' ) ) {
			return new WP_Error( 'mhmrentiva_handover_no_pickup', __( 'The renter has not received a handover record for this booking. Give a reason to issue the return record without one.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}

		if ( HandoverRecord::PICKUP === $type && null === $supersedes ) {
			$agreement = self::agreement_step( $booking_id, $methods, $request_key, $reason( 'agreement' ) );
			if ( is_wp_error( $agreement ) ) {
				return $agreement;
			}
		}

		$payload = HandoverRecord::build_payload( $booking_id, $type, $fields );
		if ( (int) $payload['at'] <= 0 || ( true === ( $payload['contactless'] ?? false ) && (int) $payload['dropped_at'] <= 0 ) ) {
			return new WP_Error( 'mhmrentiva_handover_bad_time', __( 'Enter the date and time.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}

		$missing = HandoverRecord::validate( $type, $payload, $booking_id );
		if ( $missing->has_errors() && null === $reason( 'missing_fields' ) ) {
			return new WP_Error(
				'mhmrentiva_handover_fields_missing',
				__( 'Some details are empty. Fill them in, or give a reason to issue the record without them.', 'mhm-rentiva' ),
				array(
					'status'  => 422,
					'missing' => array_values( array_map( 'wp_strip_all_tags', $missing->get_error_messages() ) ),
				)
			);
		}

		$payload['flags']['missing_fields_reason'] = $missing->has_errors() ? $reason( 'missing_fields' ) : null;
		if ( HandoverRecord::PICKUP === $type ) {
			$payload['flags']['missing_agreement_reason'] = null === LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE ) ? $reason( 'agreement' ) : null;
		} else {
			$payload['flags']['no_pickup_doc_reason']       = null === $payload['pickup_ref'] ? $reason( 'no_pickup_doc' ) : null;
			$payload['flags']['contactless_not_electronic'] = true === $payload['contactless'] && ! in_array( 'email', $methods, true );
		}

		try {
			$doc = BookingMutex::run(
				$booking_id,
				static function () use ( $booking_id, $type, $payload, $request_key, $supersedes, $set_status ) {
					// Read again under the lock: another request may have
					// cancelled the booking since the first read.
					wp_cache_delete( $booking_id, 'post_meta' );
					$status = Status::get( $booking_id );
					if ( self::closed( $status ) ) {
						return self::closed_error();
					}

					$doc = LegalRecord::seal( $booking_id, $type, $payload, $request_key, $supersedes );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}

					if ( $set_status ) {
						$to   = HandoverRecord::PICKUP === $type ? Status::IN_PROGRESS : Status::COMPLETED;
						$from = HandoverRecord::PICKUP === $type
							? array( Status::CONFIRMED, Status::COMPLETED )
							: array( Status::PENDING, Status::CONFIRMED, Status::IN_PROGRESS );
						if ( in_array( $status, $from, true ) ) {
							Status::update_status( $booking_id, $to, get_current_user_id() );
						}
					}

					return $doc;
				},
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return new WP_Error( 'mhmrentiva_booking_busy', __( 'This booking is being changed in another window. Try again in a moment.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}

		BookingMeta::add_history_note(
			$booking_id,
			sprintf(
				/* translators: 1: document name, 2: version number */
				__( '%1$s version %2$d issued.', 'mhm-rentiva' ),
				LegalDocRenderer::type_label( $type ),
				(int) $doc['version']
			),
			'system'
		);

		/**
		 * Fires after a handover or return record was sealed, before it is
		 * given to the renter.
		 *
		 * @since 6.6.0
		 *
		 * @param int    $booking_id Booking ID.
		 * @param string $type       'handover_pickup' or 'handover_return'.
		 * @param array  $doc        The sealed envelope.
		 */
		do_action( 'mhmrentiva_handover_sealed', $booking_id, $type, $doc );

		return $doc;
	}

	/**
	 * The renter's copy of the agreement, before the handover record.
	 *
	 * Already with the renter: nothing to do. Not sealed: only with a reason.
	 * By e-mail: given now; when the e-mail fails and a printed copy was also
	 * chosen, the printed package carries it. Printed only: the package
	 * carries it.
	 *
	 * @param string[] $methods
	 * @return true|WP_Error
	 */
	private static function agreement_step( int $booking_id, array $methods, string $request_key, ?string $reason ): bool|WP_Error {
		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		if ( null === $agreement ) {
			return AgreementCopy::ensure_delivered_or_reason( $booking_id, $reason, $methods, $request_key . ':agreement' );
		}
		if ( ! in_array( 'email', $methods, true ) || AgreementCopy::copy_is_with_renter( $booking_id, $agreement ) ) {
			return true;
		}

		$given = AgreementCopy::ensure_delivered_or_reason( $booking_id, $reason, array( 'email' ), $request_key . ':agreement' );
		if ( is_wp_error( $given ) && in_array( 'printed', $methods, true ) ) {
			return true;
		}

		return $given;
	}

	/**
	 * The record this request already sealed, if any.
	 */
	private static function sealed_for_request( int $booking_id, string $type, string $request_key ): ?array {
		foreach ( LegalRecord::all( $booking_id, $type ) as $doc ) {
			if ( $doc['request_key'] === $request_key ) {
				return $doc;
			}
		}

		return null;
	}

	/**
	 * Whether an e-mail of this record already went out (even in test mode).
	 */
	private static function emailed( int $booking_id, array $doc ): bool {
		foreach ( LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] ) as $row ) {
			if ( 'email' === $row['method'] && true === ( $row['mail_ok'] ?? false ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a printed copy of this document was already confirmed.
	 */
	private static function handed_over( int $booking_id, array $doc ): bool {
		foreach ( LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] ) as $row ) {
			if ( 'printed' === $row['method'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The newest delivery of the record by each method.
	 *
	 * @return array<int, array>
	 */
	private static function latest_deliveries( int $booking_id, array $doc ): array {
		$latest = array();
		foreach ( LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] ) as $row ) {
			$latest[ $row['method'] ] = $row;
		}

		return array_values( $latest );
	}

	/**
	 * The documents the print page lists: the addendum prints after the
	 * agreement by itself, so it is not named.
	 *
	 * @param string[] $doc_ids
	 * @return string[]
	 */
	private static function printable( int $booking_id, array $doc_ids ): array {
		return array_values(
			array_filter(
				$doc_ids,
				static fn ( string $id ): bool => AgreementCopy::ADDENDUM_TYPE !== ( LegalRecord::find( $booking_id, $id )['doc_type'] ?? '' )
			)
		);
	}

	/**
	 * What follows a recorded delivery: when the renter first holds a
	 * handover or return record, the booking says so; the history shows how
	 * it was given.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function after_delivery( int $booking_id, array $doc, array $row ): void {
		$type = (string) $doc['doc_type'];
		if ( ! in_array( $type, HandoverRecord::TYPES, true ) ) {
			return;
		}

		// Each key written by name, so the meta writer inventory sees it.
		if ( LegalDelivery::was_delivered( $booking_id, (string) $doc['doc_id'] ) && '' === (string) get_post_meta( $booking_id, HandoverRecord::DELIVERED_META[ $type ], true ) ) {
			if ( HandoverRecord::PICKUP === $type ) {
				update_post_meta( $booking_id, '_mhmrentiva_handover_pickup_delivered_at', (int) $row['at'] );
			} else {
				update_post_meta( $booking_id, '_mhmrentiva_handover_return_delivered_at', (int) $row['at'] );
			}
		}

		$label = LegalDocRenderer::type_label( $type );
		if ( 'printed' === $row['method'] ) {
			$user = wp_get_current_user();
			/* translators: 1: document name, 2: staff member's name */
			$note = sprintf( __( '%1$s: printed copy handed to the renter (confirmed by %2$s).', 'mhm-rentiva' ), $label, $user->display_name );
		} elseif ( true === $row['test_mode'] ) {
			/* translators: %s: document name */
			$note = sprintf( __( '%s: sent in test mode; it did not reach the renter.', 'mhm-rentiva' ), $label );
		} elseif ( true === $row['mail_ok'] ) {
			/* translators: %s: document name */
			$note = sprintf( __( '%s: sent to the renter by e-mail.', 'mhm-rentiva' ), $label );
		} else {
			/* translators: %s: document name */
			$note = sprintf( __( '%s: the e-mail could not be sent.', 'mhm-rentiva' ), $label );
		}
		BookingMeta::add_history_note( $booking_id, $note, 'system' );

		/**
		 * Fires after a delivery of a handover or return record was recorded.
		 *
		 * @since 6.6.0
		 *
		 * @param int    $booking_id Booking ID.
		 * @param string $type       'handover_pickup' or 'handover_return'.
		 * @param array  $row        The delivery: method, at, to, delivered_to_renter, test_mode, mail_ok, handed_by.
		 */
		do_action( 'mhmrentiva_handover_delivered', $booking_id, $type, $row );
	}

	/**
	 * The line the box shows after issuing.
	 *
	 * @param array{doc:array,deliveries:array<int, array>,print_doc_ids:string[]} $result
	 */
	private static function message( array $result ): string {
		if ( array() !== $result['print_doc_ids'] ) {
			return __( 'Print the copy, hand it to the renter, then confirm it below.', 'mhm-rentiva' );
		}
		foreach ( $result['deliveries'] as $row ) {
			if ( 'email' === $row['method'] && true !== $row['mail_ok'] ) {
				return __( 'The e-mail could not be sent. Hand over a printed copy or try again.', 'mhm-rentiva' );
			}
			if ( 'email' === $row['method'] && true === $row['test_mode'] ) {
				return __( 'Sent in test mode — it did not reach the renter.', 'mhm-rentiva' );
			}
		}

		return __( 'The record was sent to the renter by e-mail.', 'mhm-rentiva' );
	}

	private static function closed( string $status ): bool {
		return in_array( $status, array( Status::CANCELLED, Status::REFUNDED ), true );
	}

	private static function closed_error(): WP_Error {
		return new WP_Error( 'mhmrentiva_handover_booking_closed', __( 'This booking is cancelled or refunded; no record can be issued for it.', 'mhm-rentiva' ), array( 'status' => 409 ) );
	}
}
