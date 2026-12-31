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
		$payload = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		switch ( (string) ( $doc['doc_type'] ?? '' ) ) {
			case 'rental_agreement':
				$html .= self::agreement( $payload );
				break;
			case 'agreement_addendum':
				$html .= self::addendum( $payload );
				break;
			default:
				$html .= self::fields( $payload );
		}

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
	 * A sealed agreement: the accepted text as the renter read it, then what
	 * the agreement was about when they accepted.
	 *
	 * @param array<string, mixed> $p Payload.
	 */
	private static function agreement( array $p ): string {
		$acceptance = is_array( $p['acceptance'] ?? null ) ? $p['acceptance'] : array();
		$at         = (int) ( $acceptance['at'] ?? 0 );
		$method     = 'wet_signature' === ( $acceptance['method'] ?? '' )
			? __( 'Signed on paper', 'mhm-rentiva' )
			: __( 'Accepted online', 'mhm-rentiva' );

		$html = '<p class="mhm-legal-doc__acceptance">' . esc_html(
			sprintf(
				/* translators: 1: how the agreement was accepted ("Accepted online"), 2: date and time, 3: short version code of the text */
				__( '%1$s · %2$s · text version %3$s', 'mhm-rentiva' ),
				$method,
				$at > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) : '',
				substr( (string) ( $acceptance['terms_version'] ?? '' ), 0, 8 )
			)
		) . '</p>';
		$html .= '<div class="mhm-legal-doc__text">' . \MHMRentiva\Helpers\AgreementText::to_html( (string) ( $p['text_source'] ?? '' ) ) . '</div>';

		$business = is_array( $p['business'] ?? null ) ? $p['business'] : array();
		$renter   = is_array( $p['renter'] ?? null ) ? $p['renter'] : array();
		$vehicle  = is_array( $p['vehicle'] ?? null ) ? $p['vehicle'] : array();
		$rental   = is_array( $p['rental'] ?? null ) ? $p['rental'] : array();

		// A document sealed for no vehicle, yet with a name, is of something else.
		$no_vehicle = 0 === (int) ( $vehicle['id'] ?? 0 ) && '' !== (string) ( $vehicle['title'] ?? '' );

		$rows = array(
			BusinessIdentity::heading( $business )  => self::join( array( $business['legal_name'] ?? '', $business['address'] ?? '', $business['tax_id'] ?? '', $business['registry_id'] ?? '', $business['phone'] ?? '', $business['email'] ?? '' ) ),
			__( 'Vehicle owner', 'mhm-rentiva' )    => BusinessIdentity::owner_note( $business ),
			__( 'Renter', 'mhm-rentiva' )           => self::join( array( $renter['name'] ?? '', $renter['email'] ?? '', $renter['phone'] ?? '' ) ),
			( $no_vehicle ? __( 'Booked service', 'mhm-rentiva' ) : __( 'Vehicle', 'mhm-rentiva' ) ) => self::join( array( $vehicle['title'] ?? '', $vehicle['plate'] ?? '', $vehicle['year'] ?? '', self::label( 'get_transmission_label', $vehicle['transmission'] ?? '' ), self::label( 'get_fuel_type_label', $vehicle['fuel_type'] ?? '' ) ) ),
			__( 'Pickup', 'mhm-rentiva' )           => self::join( array( self::when( (int) ( $rental['start_ts'] ?? 0 ) ), $rental['pickup_place'] ?? '' ) ),
			__( 'Return', 'mhm-rentiva' )           => self::join( array( self::when( (int) ( $rental['end_ts'] ?? 0 ) ), $rental['dropoff_place'] ?? '' ) ),
			__( 'Services', 'mhm-rentiva' )         => self::services( is_array( $p['services'] ?? null ) ? $p['services'] : array() ),
			__( 'Total', 'mhm-rentiva' )            => self::money( $p['total'] ?? '', $p['currency'] ?? '' ),
			__( 'Prepayment', 'mhm-rentiva' )       => self::money( $p['prepayment'] ?? '', $p['currency'] ?? '' ),
			__( 'Remaining', 'mhm-rentiva' )        => self::money( $p['remaining'] ?? '', $p['currency'] ?? '' ),
			__( 'Security deposit', 'mhm-rentiva' ) => (string) ( $p['security_deposit_note'] ?? '' ),
			__( 'Cancellation', 'mhm-rentiva' )     => (string) ( $p['cancellation'] ?? '' ),
		);

		return $html . self::label_rows( $rows );
	}

	/**
	 * What changed after acceptance: one row per field, then and now.
	 *
	 * @param array<string, mixed> $p Payload.
	 */
	private static function addendum( array $p ): string {
		$labels = array(
			'vehicle' => __( 'Vehicle', 'mhm-rentiva' ),
			'pickup'  => __( 'Pickup', 'mhm-rentiva' ),
			'dropoff' => __( 'Return', 'mhm-rentiva' ),
			'total'   => __( 'Total', 'mhm-rentiva' ),
		);

		$html = '<p>' . esc_html(
			sprintf(
				/* translators: %d: version number of the rental agreement the changes refer to */
				__( 'These details of rental agreement version %d changed after the renter accepted it:', 'mhm-rentiva' ),
				(int) ( $p['base_version'] ?? 0 )
			)
		) . '</p>';
		$html .= '<table class="mhm-legal-doc__fields"><tr><th scope="col"></th><th scope="col">' . esc_html__( 'At acceptance', 'mhm-rentiva' ) . '</th><th scope="col">' . esc_html__( 'Now', 'mhm-rentiva' ) . '</th></tr>';
		foreach ( is_array( $p['changes'] ?? null ) ? $p['changes'] : array() as $field => $change ) {
			if ( ! is_array( $change ) ) {
				continue;
			}
			$html .= '<tr><th scope="row">' . esc_html( $labels[ $field ] ?? (string) $field ) . '</th><td>' . esc_html( (string) ( $change['then'] ?? '' ) ) . '</td><td>' . esc_html( (string) ( $change['now'] ?? '' ) ) . '</td></tr>';
		}

		return $html . '</table>';
	}

	/**
	 * @param array<string, string> $rows Label => value; empty values are left out.
	 */
	private static function label_rows( array $rows ): string {
		$out = '';
		foreach ( $rows as $label => $value ) {
			if ( '' !== trim( $value ) ) {
				$out .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( $value ) ) . '</td></tr>';
			}
		}

		return '' === $out ? '' : '<table class="mhm-legal-doc__fields">' . $out . '</table>';
	}

	/**
	 * A vehicle attribute key (for example 'auto') in the reader's words.
	 *
	 * @param string $method VehicleDataHelper label method.
	 * @param mixed  $key    Stored key.
	 */
	private static function label( string $method, $key ): string {
		$key    = is_scalar( $key ) ? (string) $key : '';
		$helper = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::class;
		if ( '' === $key || ! is_callable( array( $helper, $method ) ) ) {
			return $key;
		}

		return (string) call_user_func( array( $helper, $method ), $key );
	}

	/**
	 * @param array<int, mixed> $parts
	 */
	private static function join( array $parts ): string {
		return implode( ' · ', array_filter( array_map( static fn ( $part ): string => is_scalar( $part ) ? trim( (string) $part ) : '', $parts ), static fn ( string $part ): bool => '' !== $part ) );
	}

	/**
	 * @param array<int, mixed> $services
	 */
	private static function services( array $services ): string {
		$lines = array();
		foreach ( $services as $line ) {
			if ( is_array( $line ) && '' !== (string) ( $line['title'] ?? '' ) ) {
				$lines[] = (string) $line['title'] . ' × ' . (string) ( $line['quantity'] ?? '1' ) . ( '' !== (string) ( $line['line_total'] ?? '' ) ? ' — ' . self::money( $line['line_total'], '' ) : '' );
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * @param mixed $amount
	 * @param mixed $currency
	 */
	private static function money( $amount, $currency ): string {
		if ( ! is_numeric( $amount ) ) {
			return '';
		}

		return \MHMRentiva\Admin\Core\CurrencyHelper::format_price( (float) $amount, 2, is_string( $currency ) && '' !== $currency ? $currency : null );
	}

	private static function when( int $ts ): string {
		return $ts > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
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
