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
 * @since 6.6.0
 */
final class LegalPrintEndpoint {

	public const ACTION = 'mhmrentiva_legal_print';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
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
	 * The admin-post handler.
	 */
	public static function handle(): void {
		$booking_id = isset( $_GET['booking'] ) ? absint( wp_unslash( $_GET['booking'] ) ) : 0;
		check_admin_referer( self::nonce_action( $booking_id ) );
		$doc_list = isset( $_GET['doc'] ) ? substr( sanitize_text_field( wp_unslash( $_GET['doc'] ) ), 0, 500 ) : '';
		$doc_ids  = array_slice( array_map( 'sanitize_key', explode( ',', $doc_list ) ), 0, 10 );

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

		$types = array_column( $docs, 'doc_type' );
		foreach ( $docs as $doc ) {
			echo wp_kses_post( LegalDocRenderer::html( $doc, 'print' ) );
			// The agreement's copy carries what changed since the renter
			// accepted it, as the booking stands now: the addendum for the
			// current changes is sealed here if it is not yet (no delivery is
			// recorded; staff confirm the handover separately). A package that
			// lists the addendum itself prints it in its own place.
			if ( AgreementSeal::DOC_TYPE === $doc['doc_type'] && ! in_array( AgreementCopy::ADDENDUM_TYPE, $types, true ) ) {
				$addendum = AgreementCopy::addendum( $booking_id, $doc );
				if ( is_array( $addendum ) ) {
					echo wp_kses_post( LegalDocRenderer::html( $addendum, 'print' ) );
				} elseif ( is_wp_error( $addendum ) ) {
					echo '<p class="mhm-legal-print__warn">' . esc_html__( 'The booking changed after the renter accepted the agreement, and the list of changes could not be stored. Do not hand over this copy; try again.', 'mhm-rentiva' ) . '</p>';
				}
			}
		}
		echo '</body></html>';
	}
}
