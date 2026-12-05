<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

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
	 * The link that prints one document of a booking.
	 */
	public static function url( int $booking_id, string $doc_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::ACTION,
					'booking' => $booking_id,
					'doc'     => $doc_id,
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
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is checked in response().
		$booking_id = isset( $_GET['booking'] ) ? absint( wp_unslash( $_GET['booking'] ) ) : 0;
		$doc_id     = isset( $_GET['doc'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['doc'] ) ) : '';
		$nonce      = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$response = self::response( $booking_id, $doc_id, $nonce );
		if ( 200 !== $response['status'] ) {
			wp_die( esc_html( $response['body'] ), '', array( 'response' => (int) $response['status'] ) );
		}

		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by page(): the document is escaped field by field and passed through wp_kses_post().
		exit;
	}

	/**
	 * What the request gets: a status and, for 200, the page; otherwise the message.
	 *
	 * @return array{status:int, body:string}
	 */
	public static function response( int $booking_id, string $doc_id, string $nonce ): array {
		if ( $booking_id <= 0 || ! wp_verify_nonce( $nonce, self::nonce_action( $booking_id ) ) ) {
			return array(
				'status' => 403,
				'body'   => __( 'The link has expired. Reload the booking and try again.', 'mhm-rentiva' ),
			);
		}

		$post = get_post( $booking_id );
		if ( ! $post || 'mhmrentiva_booking' !== $post->post_type ) {
			return array(
				'status' => 404,
				'body'   => __( 'Booking not found.', 'mhm-rentiva' ),
			);
		}

		if ( ! current_user_can( 'edit_post', $booking_id ) ) {
			return array(
				'status' => 403,
				'body'   => __( 'You do not have permission for this action.', 'mhm-rentiva' ),
			);
		}

		$doc = '' !== $doc_id ? LegalRecord::find( $booking_id, $doc_id ) : null;
		if ( null === $doc ) {
			return array(
				'status' => 404,
				'body'   => __( 'The document was not found on this booking.', 'mhm-rentiva' ),
			);
		}

		return array(
			'status' => 200,
			'body'   => self::page( $booking_id, $doc ),
		);
	}

	/**
	 * A whole page around the printed document.
	 */
	private static function page( int $booking_id, array $doc ): string {
		$title = sprintf(
			/* translators: 1: document name, 2: booking number */
			__( '%1$s — booking #%2$d', 'mhm-rentiva' ),
			LegalDocRenderer::type_label( (string) $doc['doc_type'] ),
			$booking_id
		);

		$css = 'body{font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327;max-width:800px;margin:24px auto;padding:0 16px}'
			. 'table{border-collapse:collapse;width:100%;margin:8px 0}th,td{border:1px solid #c3c4c7;padding:6px 8px;text-align:left;vertical-align:top}'
			. 'th{width:35%;font-weight:600;background:#f6f7f7}.mhm-legal-doc__hash{word-break:break-all;font-family:monospace;font-size:12px}'
			. '.mhm-legal-doc__signatures td{height:80px;width:50%;border-width:0 0 1px;vertical-align:bottom}.mhm-legal-print__bar{margin-bottom:16px}'
			. '@media print{.mhm-legal-print__bar{display:none}body{margin:0}}';

		return '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . esc_html( $title ) . '</title><style>' . $css . '</style></head><body>'
			. '<p class="mhm-legal-print__bar"><button type="button" onclick="window.print()">' . esc_html__( 'Print', 'mhm-rentiva' ) . '</button></p>'
			. '<p>' . esc_html( get_bloginfo( 'name' ) ) . ' · ' . esc_html( $title ) . '</p>'
			. LegalDocRenderer::html( $doc, 'print' )
			. '</body></html>';
	}
}
