<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The printable copy of a sealed document:
 * admin-post.php?action=mhmrentiva_legal_print&booking=…&doc=…&_wpnonce=…
 *
 * Needs the booking's own nonce and the right to edit the booking. A
 * document that is not one of this booking's is not found, whichever booking
 * it belongs to.
 *
 * The page only reads. When the booking changed after the renter accepted
 * the agreement and the list of those changes is not sealed yet, the page
 * says the copy is not to be handed over and offers "Save and print": a POST
 * with its own nonce (SEAL_ACTION) that seals the list and returns here.
 * Sealing is a staff action, never a side effect of opening a link: a sealed
 * document brings back a retention lock an administrator lifted.
 *
 * @since 6.6.0
 */
final class LegalPrintEndpoint {

	public const ACTION = 'mhmrentiva_legal_print';

	/**
	 * @since 6.6.1
	 */
	public const SEAL_ACTION = 'mhmrentiva_legal_seal_print';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_' . self::SEAL_ACTION, array( self::class, 'handle_seal' ) );
	}

	/**
	 * The link that prints one document of a booking, or several on one page
	 * in the order given (a handover package: the agreement, its addendum and
	 * the handover record).
	 *
	 * @param string|string[] $doc_ids
	 */
	public static function url( int $booking_id, string|array $doc_ids ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::ACTION,
					'booking' => $booking_id,
					'doc'     => implode( ',', (array) $doc_ids ),
				),
				admin_url( 'admin-post.php' )
			),
			self::nonce_action( $booking_id )
		);
	}

	public static function nonce_action( int $booking_id ): string {
		return self::ACTION . '_' . $booking_id;
	}

	/**
	 * @since 6.6.1
	 */
	public static function seal_nonce_action( int $booking_id ): string {
		return self::SEAL_ACTION . '_' . $booking_id;
	}

	/**
	 * The print link as a redirect target (url() is for HTML).
	 *
	 * @param string[] $doc_ids
	 */
	private static function redirect_url( int $booking_id, array $doc_ids ): string {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'booking'  => $booking_id,
				'doc'      => implode( ',', $doc_ids ),
				'_wpnonce' => wp_create_nonce( self::nonce_action( $booking_id ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The comma-separated document list of a request, as sanitized IDs.
	 *
	 * @return string[]
	 */
	private static function doc_ids( string $list ): array {
		$list = substr( sanitize_text_field( $list ), 0, 500 );

		return array_slice( array_values( array_filter( array_map( 'sanitize_key', explode( ',', $list ) ) ) ), 0, 10 );
	}

	/**
	 * The admin-post handler.
	 */
	public static function handle(): void {
		$booking_id = isset( $_GET['booking'] ) ? absint( wp_unslash( $_GET['booking'] ) ) : 0;
		check_admin_referer( self::nonce_action( $booking_id ) );
		$doc_ids = self::doc_ids( isset( $_GET['doc'] ) ? sanitize_text_field( wp_unslash( $_GET['doc'] ) ) : '' );
		if ( array() === $doc_ids ) {
			wp_die( esc_html__( 'The document was not found on this booking.', 'mhm-rentiva' ), '', array( 'response' => 404 ) );
		}

		// Every document must be this booking's; one that is not fails the page.
		$docs = array();
		foreach ( $doc_ids as $doc_id ) {
			$doc = self::resolve( $booking_id, $doc_id );
			if ( is_wp_error( $doc ) ) {
				$data = $doc->get_error_data();
				wp_die( esc_html( $doc->get_error_message() ), '', array( 'response' => (int) ( $data['status'] ?? 403 ) ) );
			}
			$docs[] = $doc;
		}

		nocache_headers();
		self::render_package( $booking_id, $docs );
		exit;
	}

	/**
	 * The "Save and print" handler (POST): seal the list of changes, then
	 * back to the print page.
	 *
	 * @since 6.6.1
	 */
	public static function handle_seal(): void {
		wp_safe_redirect( self::process_seal() );
		exit;
	}

	/**
	 * The request part of handle_seal(): the method, the nonce, then
	 * process_seal_for(). Stops the request on a refusal.
	 *
	 * @since 6.6.1
	 */
	public static function process_seal(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action needs the form.', 'mhm-rentiva' ), '', array( 'response' => 405 ) );
		}
		$booking_id = isset( $_POST['booking'] ) ? absint( wp_unslash( $_POST['booking'] ) ) : 0;
		check_admin_referer( self::seal_nonce_action( $booking_id ) );
		$doc_ids = self::doc_ids( isset( $_POST['doc'] ) ? sanitize_text_field( wp_unslash( $_POST['doc'] ) ) : '' );

		$result = self::process_seal_for( $booking_id, $doc_ids );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			wp_die(
				esc_html( $result->get_error_message() ),
				'',
				array(
					'response'  => (int) ( $data['status'] ?? 409 ),
					'back_link' => true,
				)
			);
		}

		return $result;
	}

	/**
	 * Seal the list of changes after acceptance for each agreement of the
	 * page, once its nonce was checked. Every document must be this
	 * booking's. The same changes are one addendum, however often this runs.
	 *
	 * @since 6.6.1
	 *
	 * @param string[] $doc_ids The documents of the print page.
	 * @return string|WP_Error The print page to go back to.
	 */
	public static function process_seal_for( int $booking_id, array $doc_ids ): string|WP_Error {
		$docs = array();
		foreach ( $doc_ids as $doc_id ) {
			$doc = self::resolve( $booking_id, (string) $doc_id );
			if ( is_wp_error( $doc ) ) {
				return $doc;
			}
			$docs[] = $doc;
		}
		if ( array() === $docs ) {
			return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}
		if ( DocumentsMetaBox::unsaved( $booking_id ) ) {
			return new WP_Error( 'mhmrentiva_booking_unsaved', DocumentsMetaBox::unsaved_notice(), array( 'status' => 409 ) );
		}
		if ( LiveBooking::is_trashed( $booking_id ) ) {
			return LiveBooking::trashed_error();
		}

		foreach ( $docs as $doc ) {
			if ( AgreementSeal::DOC_TYPE !== $doc['doc_type'] ) {
				continue;
			}
			$addendum = AgreementCopy::addendum( $booking_id, $doc );
			if ( is_wp_error( $addendum ) ) {
				return $addendum;
			}
		}

		return self::redirect_url( $booking_id, array_map( 'strval', array_column( $docs, 'doc_id' ) ) );
	}

	/**
	 * The document a request may print, once its nonce was checked: the
	 * booking must exist, the user must be able to edit it, and the document
	 * must be one of this booking's.
	 *
	 * @return array|WP_Error The envelope, or an error carrying the HTTP status.
	 */
	public static function resolve( int $booking_id, string $doc_id ): array|WP_Error {
		$post = $booking_id > 0 ? get_post( $booking_id ) : null;
		if ( ! $post || 'mhmrentiva_booking' !== $post->post_type ) {
			return new WP_Error( 'mhmrentiva_legal_no_booking', __( 'Booking not found.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			return new WP_Error( 'mhmrentiva_legal_forbidden', __( 'You do not have permission for this action.', 'mhm-rentiva' ), array( 'status' => 403 ) );
		}

		$doc = '' !== $doc_id ? LegalRecord::find( $booking_id, $doc_id ) : null;
		if ( null === $doc ) {
			return new WP_Error( 'mhmrentiva_legal_unknown_doc', __( 'The document was not found on this booking.', 'mhm-rentiva' ), array( 'status' => 404 ) );
		}

		return $doc;
	}

	/**
	 * Print a whole page around the document.
	 */
	public static function render_page( int $booking_id, array $doc ): void {
		self::render_package( $booking_id, array( $doc ) );
	}

	/**
	 * Print a whole page around one or more documents of the booking.
	 *
	 * @param array<int, array> $docs Sealed envelopes of this booking, in print order.
	 */
	public static function render_package( int $booking_id, array $docs ): void {
		$first = $docs[0];
		$title = sprintf(
			/* translators: 1: document name, 2: booking number */
			__( '%1$s — booking #%2$d', 'mhm-rentiva' ),
			LegalDocRenderer::type_label( (string) $first['doc_type'] ),
			$booking_id
		);

		$css = 'body{font:14px/1.5 system-ui,sans-serif;color:#1d2327;max-width:800px;margin:24px auto;padding:0 16px}'
			. 'table{border-collapse:collapse;width:100%;margin:8px 0}th,td{border:1px solid #c3c4c7;padding:6px 8px;text-align:left;vertical-align:top}'
			. 'th{width:35%;font-weight:600;background:#f6f7f7}.mhm-legal-doc__hash{word-break:break-all;font-family:monospace;font-size:12px}'
			. '.mhm-legal-doc__signatures td{height:80px;width:50%;border-width:0 0 1px;vertical-align:bottom}.mhm-legal-print__bar{margin-bottom:16px}'
			. '.mhm-legal-doc__refs th{width:3.5em;white-space:nowrap}'
			. '.mhm-legal-doc+.mhm-legal-doc{margin-top:32px;padding-top:16px;border-top:2px solid #1d2327}.mhm-legal-print__warn{background:#fcf9e8;padding:8px 12px}'
			. '@media print{.mhm-legal-print__bar{display:none}body{margin:0}.mhm-legal-doc+.mhm-legal-doc{break-before:page;border:0}}';

		echo '<!DOCTYPE html><html ';
		language_attributes();
		echo '><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<title>' . esc_html( $title ) . '</title>';
		echo '<style>' . esc_html( $css ) . '</style></head><body>';
		echo '<p class="mhm-legal-print__bar"><button type="button" onclick="window.print()">' . esc_html__( 'Print', 'mhm-rentiva' ) . '</button></p>';
		echo '<p>' . esc_html( get_bloginfo( 'name' ) ) . ' · ' . esc_html( $title ) . '</p>';

		$ids = array_map( 'strval', array_column( $docs, 'doc_id' ) );
		foreach ( $docs as $doc ) {
			echo wp_kses_post( LegalDocRenderer::html( $doc, 'print' ) );
			// The agreement's copy carries what changed since the renter
			// accepted it, as the booking stands now: the addendum already
			// sealed for the current changes. This page seals nothing; when
			// that addendum does not exist yet, the copy is not to be handed
			// over until staff save it. A package that lists the current
			// addendum itself prints it in its own place; an earlier addendum
			// listed there does not describe the booking now.
			if ( AgreementSeal::DOC_TYPE !== $doc['doc_type'] ) {
				continue;
			}
			$addendum = AgreementCopy::sealed_addendum_for_now( $booking_id, $doc );
			if ( null !== $addendum ) {
				if ( ! in_array( (string) $addendum['doc_id'], $ids, true ) ) {
					echo wp_kses_post( LegalDocRenderer::html( $addendum, 'print' ) );
				}
			} elseif ( array() !== AgreementCopy::diff_since_acceptance( $booking_id, $doc ) ) {
				self::print_unsaved_changes( $booking_id, $ids );
			}
		}
		echo '</body></html>';
	}

	/**
	 * The warning in place of an addendum not sealed yet, and the form that
	 * seals it. The warning prints; the form does not.
	 *
	 * @param string[] $doc_ids The documents of this page.
	 */
	private static function print_unsaved_changes( int $booking_id, array $doc_ids ): void {
		echo '<div class="mhm-legal-print__warn">';
		echo '<p><strong>' . esc_html__( 'The booking changed after the renter accepted the agreement, and the list of changes is not saved yet. Do not hand over this copy.', 'mhm-rentiva' ) . '</strong></p>';

		if ( LiveBooking::is_trashed( $booking_id, false ) ) {
			echo '<p class="mhm-legal-print__bar">' . esc_html( LiveBooking::trashed_error()->get_error_message() ) . '</p></div>';
			return;
		}

		echo '<form class="mhm-legal-print__bar" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SEAL_ACTION ) . '">';
		echo '<input type="hidden" name="booking" value="' . esc_attr( (string) $booking_id ) . '">';
		echo '<input type="hidden" name="doc" value="' . esc_attr( implode( ',', $doc_ids ) ) . '">';
		wp_nonce_field( self::seal_nonce_action( $booking_id ), '_wpnonce', false );
		echo '<p>' . esc_html__( 'Save the list of changes, then print the agreement with it.', 'mhm-rentiva' ) . '</p>';
		// Read without writing: the lock's own readers refresh its dates.
		if ( LegalLock::is_lifted( $booking_id ) ) {
			echo '<p>' . esc_html__( 'The retention lock of this booking was lifted. Saving a new document brings back the retention lock: the booking is kept again for the retention period.', 'mhm-rentiva' ) . '</p>';
		}
		echo '<p><button type="submit">' . esc_html__( 'Save and print', 'mhm-rentiva' ) . '</button></p>';
		echo '</form></div>';
	}
}
