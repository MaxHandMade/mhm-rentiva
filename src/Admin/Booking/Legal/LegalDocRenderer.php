<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A sealed document as HTML, for the renter's e-mail or the printed copy.
 *
 * Every value from the payload is escaped where it is printed; a document
 * type that needs its own layout replaces the HTML through
 * `mhmrentiva_legal_doc_render`, and whatever comes back is passed through
 * wp_kses_post(). The printed copy carries the full hash and the two
 * signature lines; the e-mail carries the first twelve characters of the
 * hash.
 *
 * @since 6.6.0
 */
final class LegalDocRenderer {

	/**
	 * @param array  $doc     A sealed envelope.
	 * @param string $context 'email' or 'print'.
	 */
	public static function html( array $doc, string $context ): string {
		$print = 'print' === $context;

		$html  = '<div class="mhm-legal-doc">';
		$html .= '<h2>' . esc_html( self::type_label( (string) ( $doc['doc_type'] ?? '' ) ) ) . '</h2>';
		$html .= '<p class="mhm-legal-doc__meta">' . esc_html(
			sprintf(
				/* translators: 1: document version number, 2: date and time the document was sealed */
				__( 'Version %1$d · sealed %2$s', 'mhm-rentiva' ),
				(int) ( $doc['version'] ?? 0 ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $doc['created_at'] ?? 0 ) )
			)
		) . '</p>';
		$html .= self::fields( is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array() );

		$hash  = (string) ( $doc['hash'] ?? '' );
		$html .= '<p class="mhm-legal-doc__hash">' . esc_html(
			sprintf(
				/* translators: 1: hash algorithm name, 2: document hash (in full or its first characters) */
				__( 'Document fingerprint (%1$s): %2$s', 'mhm-rentiva' ),
				(string) ( $doc['hash_alg'] ?? LegalRecord::HASH_ALG ),
				$print ? $hash : LegalRecord::short_hash( $doc )
			)
		) . '</p>';

		if ( $print ) {
			$html .= '<table class="mhm-legal-doc__signatures"><tr>'
				. '<td>' . esc_html__( 'Received by (signature)', 'mhm-rentiva' ) . '</td>'
				. '<td>' . esc_html__( 'Handed over by (signature)', 'mhm-rentiva' ) . '</td>'
				. '</tr></table>';
		}
		$html .= '</div>';

		/**
		 * Filters a legal document's HTML. The result is passed through wp_kses_post().
		 *
		 * @since 6.6.0
		 *
		 * @param string $html     The document's HTML.
		 * @param string $doc_type Document type.
		 * @param array  $doc      The sealed envelope.
		 * @param string $context  'email' or 'print'.
		 */
		$html = (string) apply_filters( 'mhmrentiva_legal_doc_render', $html, (string) ( $doc['doc_type'] ?? '' ), $doc, $context );

		return wp_kses_post( $html );
	}

	/**
	 * The human name of a document type.
	 */
	public static function type_label( string $doc_type ): string {
		$labels = array(
			'rental_agreement'   => __( 'Rental agreement', 'mhm-rentiva' ),
			'agreement_addendum' => __( 'Changes after acceptance', 'mhm-rentiva' ),
			'handover_pickup'    => __( 'Vehicle handover record', 'mhm-rentiva' ),
			'handover_return'    => __( 'Vehicle return record', 'mhm-rentiva' ),
		);

		/**
		 * Filters the names of legal document types.
		 *
		 * @since 6.6.0
		 *
		 * @param array<string, string> $labels Document type => name.
		 */
		$labels = (array) apply_filters( 'mhmrentiva_legal_doc_type_labels', $labels );

		return isset( $labels[ $doc_type ] ) && is_string( $labels[ $doc_type ] ) ? $labels[ $doc_type ] : $doc_type;
	}

	/**
	 * The payload as a table, nested arrays as nested tables.
	 */
	private static function fields( array $data ): string {
		if ( array() === $data ) {
			return '';
		}

		$rows = '';
		foreach ( $data as $key => $value ) {
			$label = is_int( $key ) ? (string) ( $key + 1 ) : ucfirst( str_replace( '_', ' ', (string) $key ) );
			if ( is_array( $value ) ) {
				$cell = self::fields( $value );
			} elseif ( is_bool( $value ) ) {
				$cell = esc_html( $value ? __( 'Yes', 'mhm-rentiva' ) : __( 'No', 'mhm-rentiva' ) );
			} elseif ( null === $value ) {
				$cell = '';
			} else {
				$cell = nl2br( esc_html( (string) $value ) );
			}
			$rows .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $cell . '</td></tr>';
		}

		return '<table class="mhm-legal-doc__fields">' . $rows . '</table>';
	}
}
