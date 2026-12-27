<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Actions\BookingActionGuard;
use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Helpers\BookingMutex;
use MHMRentiva\Admin\Booking\Helpers\BookingMutexBusy;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\LegalClaim;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\ErasedBooking;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalDocRenderer;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Booking\Legal\LiveBooking;
use MHMRentiva\Admin\Booking\Meta\BookingMeta;
use MHMRentiva\Admin\Core\Helpers\Sanitizer;
use MHMRentiva\Admin\Core\Security\VerifiedRequest;
use MHMRentiva\Admin\Payment\Pickup\PayAtPickup;
use MHMRentiva\Admin\Payment\Pickup\RequestGate;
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

	/**
	 * The most a box sends: room for its fifty rows of each list.
	 */
	private const FIELDS_MAX_BYTES = 65536;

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
		if ( DocumentsMetaBox::unsaved( $booking_id ) ) {
			wp_send_json_error( array( 'message' => DocumentsMetaBox::unsaved_notice() ) );
		}
		$request = VerifiedRequest::from( $_POST );
		$raw     = (string) $request->raw( 'fields' );
		if ( strlen( $raw ) > self::FIELDS_MAX_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The record is too long.', 'mhm-rentiva' ) ) );
		}
		$fields  = json_decode( $raw, true );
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
		if ( DocumentsMetaBox::unsaved( $booking_id ) ) {
			wp_send_json_error( array( 'message' => DocumentsMetaBox::unsaved_notice() ) );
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
	 * @return array{doc:array,deliveries:array<int, array>,print_doc_ids:string[],print_url:string,badge:string,email_waiting:bool}|WP_Error
	 */
	public static function issue( int $booking_id, string $type, array $fields, array $methods, string $request_key, bool $set_status, array $reasons ): array|WP_Error {
		$methods     = array_values( array_intersect( self::METHODS, $methods ) );
		$request_key = trim( $request_key );
		if ( ! in_array( $type, HandoverRecord::TYPES, true ) || array() === $methods || '' === $request_key || strlen( $request_key ) > 120 ) {
			return new WP_Error( 'mhmrentiva_legal_bad_request', __( 'The document request is incomplete.', 'mhm-rentiva' ), array( 'status' => 400 ) );
		}
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			return ErasedBooking::error();
		}
		// Before the agreement copy goes out: a trashed booking gets no
		// e-mail and no record. The seal checks again under the lock.
		if ( LiveBooking::is_trashed( $booking_id ) ) {
			return LiveBooking::trashed_error();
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
		} elseif ( HandoverRecord::PICKUP === $type && in_array( 'email', $methods, true ) ) {
			// Sending a record sealed earlier (printed and not confirmed, or a
			// failed e-mail): the renter gets the agreement copy first here too.
			$flags     = is_array( $doc['payload']['flags'] ?? null ) ? $doc['payload']['flags'] : array();
			$agreement = self::agreement_step( $booking_id, $methods, $request_key, is_string( $flags['missing_agreement_reason'] ?? null ) ? $flags['missing_agreement_reason'] : null );
			if ( is_wp_error( $agreement ) ) {
				return $agreement;
			}
		}

		if ( in_array( 'printed', $methods, true ) ) {
			$package = self::print_package( $booking_id, $doc );
			if ( is_wp_error( $package ) ) {
				return $package;
			}
		}

		$email_waiting = false;
		$claimed       = in_array( 'email', $methods, true ) && ! self::emailed( $booking_id, $doc ) ? self::claim_email( $booking_id, $doc ) : null;
		if ( is_wp_error( $claimed ) ) {
			// Erased since this request's first check: nothing was sent.
			return $claimed;
		}
		if ( false === $claimed ) {
			// Another request is sending it, or the right to send could not be
			// taken; nothing is sent here.
			$email_waiting = true;
		} elseif ( true === $claimed ) {
			try {
				$row                = LegalDelivery::send_email( $booking_id, $doc, self::TEMPLATES[ $type ] );
				$row['request_key'] = $request_key;
				$recorded           = LegalDelivery::record( $booking_id, (string) $doc['doc_id'], $row );
			} finally {
				LegalClaim::release( $booking_id, self::email_claim_key( $doc ) );
			}
			if ( is_wp_error( $recorded ) && 'mhmrentiva_booking_erased' === $recorded->get_error_code() ) {
				// The mail went before the erasure; the booking keeps no trace of where.
				return new WP_Error( 'mhmrentiva_booking_erased', __( "The e-mail was sent; the booking's personal data was erased meanwhile, so no delivery was recorded.", 'mhm-rentiva' ), array( 'status' => 409 ) );
			}
			if ( is_wp_error( $recorded ) ) {
				return 'mhmrentiva_booking_busy' === $recorded->get_error_code() ? self::sent_not_recorded() : $recorded;
			}
			self::after_delivery( $booking_id, $doc, $row );
		}

		return array(
			'doc'           => $doc,
			'deliveries'    => self::latest_deliveries( $booking_id, $doc ),
			'print_doc_ids' => $package,
			'print_url'     => array() === $package ? '' : LegalPrintEndpoint::url( $booking_id, self::printable( $booking_id, $package ) ),
			'badge'         => HandoverMetaBox::badge( $booking_id, $doc ),
			'email_waiting' => $email_waiting,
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
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			return ErasedBooking::error();
		}
		if ( LiveBooking::is_trashed( $booking_id ) ) {
			return LiveBooking::trashed_error();
		}

		$docs = array();
		foreach ( $doc_ids as $doc_id ) {
			$doc = LegalRecord::find( $booking_id, $doc_id );
			if ( null === $doc ) {
				return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
			}
			$docs[ $doc_id ] = $doc;
		}

		// A record corrected since the page was drawn is not the one to hand
		// over; the screen is out of date.
		foreach ( $docs as $doc ) {
			$latest = LegalRecord::latest( $booking_id, (string) $doc['doc_type'] );
			if ( in_array( $doc['doc_type'], HandoverRecord::TYPES, true ) && null !== $latest && $latest['doc_id'] !== $doc['doc_id'] ) {
				return new WP_Error( 'mhmrentiva_handover_stale', __( 'A newer version of this record exists. Reload the page.', 'mhm-rentiva' ), array( 'status' => 409 ) );
			}
		}

		// The renter must not be recorded as holding an agreement that lacks
		// the booking's current changes: when those changes are not sealed
		// yet, the print page told staff not to hand the copy over. Nothing
		// is recorded until they save and print the copy with the changes.
		foreach ( $docs as $doc ) {
			if ( AgreementSeal::DOC_TYPE === $doc['doc_type'] && AgreementCopy::has_unsaved_changes( $booking_id, $doc ) ) {
				return AgreementCopy::unsaved_changes_error();
			}
		}

		// A printed agreement carries the changes after acceptance sealed
		// before it was printed (by this box's issue, or the print page's
		// "Save and print"). Only an addendum already sealed for the booking as
		// it stands now goes with it: when the booking changed after printing,
		// the paper does not hold the new changes and none is marked.
		foreach ( $docs as $doc ) {
			if ( AgreementSeal::DOC_TYPE === $doc['doc_type'] ) {
				$addendum = AgreementCopy::sealed_addendum_for_now( $booking_id, $doc );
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
	 * acceptance are not sealed here; the print page then warns the copy is
	 * not to be handed over and seals them only through its "Save and print"
	 * form. The confirmation marks only an addendum already sealed for the
	 * booking as it stands.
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
		$refused    = self::check_versions( $booking_id, $type, $supersedes, null );
		if ( null !== $refused ) {
			return $refused;
		}

		// A correction keeps the reasons the version it corrects was given,
		// unless staff give a new one.
		$earlier = is_array( $latest['payload']['flags'] ?? null ) && null !== $supersedes ? $latest['payload']['flags'] : array();
		$given   = static fn ( string $key, string $flag ): ?string => $reason( $key ) ?? ( is_string( $earlier[ $flag ] ?? null ) && '' !== $earlier[ $flag ] ? $earlier[ $flag ] : null );

		if ( HandoverRecord::RETURN === $type && null === HandoverRecord::delivered_pickup( $booking_id ) && null === $given( 'no_pickup_doc', 'no_pickup_doc_reason' ) ) {
			return new WP_Error( 'mhmrentiva_handover_no_pickup', __( 'The renter has not received a handover record for this booking. Give a reason to issue the return record without one.', 'mhm-rentiva' ), array( 'status' => 409 ) );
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

		// Before the agreement copy goes out; asked again under the lock.
		if ( self::awaits_approval( $booking_id ) ) {
			return self::awaits_approval_error();
		}

		// The renter's agreement copy goes before the record, once the
		// record's own details are known to be complete. A correction runs it
		// too: when the renter has the copy it does nothing.
		if ( HandoverRecord::PICKUP === $type ) {
			$agreement = self::agreement_step( $booking_id, $methods, $request_key, $given( 'agreement', 'missing_agreement_reason' ) );
			if ( is_wp_error( $agreement ) ) {
				return $agreement;
			}
		}

		$payload['flags']['missing_fields_reason'] = $missing->has_errors() ? $reason( 'missing_fields' ) : null;
		if ( HandoverRecord::PICKUP === $type ) {
			$payload['flags']['missing_agreement_reason'] = null === LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE ) ? $given( 'agreement', 'missing_agreement_reason' ) : null;
		} else {
			$payload['flags']['no_pickup_doc_reason']       = null === $payload['pickup_ref'] ? $given( 'no_pickup_doc', 'no_pickup_doc_reason' ) : null;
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
					if ( self::awaits_approval( $booking_id ) ) {
						return self::awaits_approval_error();
					}

					// The checks made before the lock, again on what is there
					// now: another request may have sealed since.
					$again = self::sealed_for_request( $booking_id, $type, $request_key );
					if ( null !== $again ) {
						// The same request (a double click): its record.
						return array( 'replay' => $again );
					}
					$refused = self::check_versions( $booking_id, $type, $supersedes, $payload );
					if ( null !== $refused ) {
						return $refused;
					}

					$doc = LegalRecord::seal( $booking_id, $type, $payload, $request_key, $supersedes );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}

					// The status change and its listeners (the status e-mail
					// among them) run under the lock, as every other status
					// change of a booking does; the lock is re-entrant for them.
					// A return may complete a pending booking, as the status
					// rules allow.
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
		if ( isset( $doc['replay'] ) ) {
			// Sealed by the same request a moment ago: its note and action
			// were written then.
			return $doc['replay'];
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

		if ( HandoverRecord::PICKUP === $type && self::agreement_given_only_in_test_mode( $booking_id ) ) {
			BookingMeta::add_history_note(
				$booking_id,
				__( 'The handover was made in test mode; the agreement copy did not reach the renter.', 'mhm-rentiva' ),
				'system'
			);
		}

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

		$given = AgreementCopy::ensure_delivered_or_reason( $booking_id, $reason, array( 'email' ), self::agreement_attempt_key( $booking_id, $request_key ) );
		if ( is_wp_error( $given ) && in_array( 'printed', $methods, true ) ) {
			return true;
		}

		return $given;
	}

	/**
	 * Whether the agreement copy counts as given only because of an e-mail
	 * to the test address: the renter does not have it.
	 */
	private static function agreement_given_only_in_test_mode( int $booking_id ): bool {
		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		if ( null === $agreement || AgreementCopy::copy_is_with_renter( $booking_id, $agreement ) ) {
			return false;
		}

		return array() !== array_filter( LegalDelivery::for_doc( $booking_id, (string) $agreement['doc_id'] ), array( LegalDelivery::class, 'counts_as_given' ) );
	}

	/**
	 * The key the agreement copy is sent under for this request. A repeated
	 * request reuses it, so a copy that went out is not sent again; after an
	 * attempt whose e-mail failed the next attempt gets a key of its own, so
	 * the copy is tried again.
	 */
	private static function agreement_attempt_key( int $booking_id, string $request_key ): string {
		$key = $request_key . ':agreement';
		for ( $attempt = 1; $attempt <= 20; $attempt++ ) {
			$rows = LegalDelivery::for_request( $booking_id, $key );
			if ( array() === $rows || array() !== array_filter( $rows, array( LegalDelivery::class, 'counts_as_given' ) ) ) {
				return $key;
			}
			$key = $request_key . ':agreement:' . $attempt;
		}

		return $key;
	}

	/**
	 * The refusal when the record cannot be sealed as asked: a first version
	 * that already exists, a correction of a version that is no longer the
	 * latest, or (with the payload, under the lock) a return record built on
	 * a handover record that changed since. Null when it can be sealed.
	 */
	private static function check_versions( int $booking_id, string $type, ?string $supersedes, ?array $payload ): ?WP_Error {
		$latest = LegalRecord::latest( $booking_id, $type );
		if ( null === $supersedes && null !== $latest ) {
			return new WP_Error( 'mhmrentiva_handover_exists', __( 'This record was already issued. To change it, make a correction.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
		if ( null !== $supersedes && ( null === $latest || $latest['doc_id'] !== $supersedes ) ) {
			return new WP_Error( 'mhmrentiva_handover_stale', __( 'A newer version of this record exists. Reload the page.', 'mhm-rentiva' ), array( 'status' => 409 ) );
		}
		if ( null !== $payload && HandoverRecord::RETURN === $type ) {
			$built_on = is_array( $payload['pickup_ref'] ?? null ) ? (string) ( $payload['pickup_ref']['doc_id'] ?? '' ) : '';
			$pickup   = HandoverRecord::delivered_pickup( $booking_id );
			if ( $built_on !== ( null === $pickup ? '' : (string) $pickup['doc_id'] ) ) {
				return new WP_Error( 'mhmrentiva_handover_pickup_changed', __( 'The handover record changed. Reload the page.', 'mhm-rentiva' ), array( 'status' => 409 ) );
			}
		}

		return null;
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
	 * Whether this request may send the record's e-mail: none went out yet
	 * and no other request is sending it. Decided under the booking's lock,
	 * so two requests that found the same sealed record send one e-mail; the
	 * e-mail itself goes after the lock. The claim is a LegalClaim row: it
	 * lapses after ten minutes, longer than a mail server may take, so a
	 * request that died while sending does not block a retry for good, and
	 * the personal-data erasure waits while it is live. A claim that could
	 * not be stored gives no right to send.
	 */
	private static function claim_email( int $booking_id, array $doc ): bool|WP_Error {
		try {
			return BookingMutex::run(
				$booking_id,
				static function () use ( $booking_id, $doc ): bool|WP_Error {
					wp_cache_delete( $booking_id, 'post_meta' );
					// An erasure that landed since the request's first check:
					// no mail to an address that is being erased.
					if ( ErasedBooking::is_erased( $booking_id ) ) {
						return ErasedBooking::error();
					}
					if ( self::emailed( $booking_id, $doc ) ) {
						return false;
					}
					return LegalClaim::take( $booking_id, self::email_claim_key( $doc ) );
				},
				BookingMutex::waitSeconds( $booking_id )
			);
		} catch ( BookingMutexBusy $e ) {
			return false;
		}
	}

	private static function email_claim_key( array $doc ): string {
		return 'mail:' . (string) $doc['doc_id'];
	}

	/**
	 * The e-mail went, but the booking was busy when its delivery was to be
	 * recorded: staff check before sending again.
	 */
	private static function sent_not_recorded(): WP_Error {
		return new WP_Error( 'mhmrentiva_booking_busy', __( "The e-mail was sent, but its delivery could not be recorded because the booking is busy. Check the booking's documents before sending again.", 'mhm-rentiva' ), array( 'status' => 409 ) );
	}

	/**
	 * Whether an e-mail of this record need not go again: one reached the
	 * renter, or one went out in test mode while test mode is still on. Once
	 * test mode is off, a record sent only to the test address can be sent
	 * to the renter.
	 */
	public static function emailed( int $booking_id, array $doc ): bool {
		foreach ( LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] ) as $row ) {
			if ( 'email' === $row['method'] && true === ( $row['mail_ok'] ?? false ) && LegalDelivery::counts_as_given( $row ) ) {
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
	 * @param array{doc:array,deliveries:array<int, array>,print_doc_ids:string[],email_waiting?:bool} $result
	 */
	private static function message( array $result ): string {
		if ( array() !== $result['print_doc_ids'] ) {
			return __( 'Print the copy, hand it to the renter, then confirm it below.', 'mhm-rentiva' );
		}
		if ( true === ( $result['email_waiting'] ?? false ) ) {
			return __( 'The e-mail is being sent by another request, or could not be started. Check again in a moment.', 'mhm-rentiva' );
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

	/** A request paid at pickup that nobody approved yet hands no vehicle over and takes none back. */
	private static function awaits_approval( int $booking_id ): bool {
		return Status::PENDING === Status::get( $booking_id ) && PayAtPickup::is_marked( $booking_id );
	}

	private static function awaits_approval_error(): WP_Error {
		return new WP_Error( 'mhmrentiva_request_not_approved', RequestGate::approve_first_message(), array( 'status' => 409 ) );
	}

	private static function closed_error(): WP_Error {
		return new WP_Error( 'mhmrentiva_handover_booking_closed', __( 'This booking is cancelled or refunded; no record can be issued for it.', 'mhm-rentiva' ), array( 'status' => 409 ) );
	}
}
