<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Legal\LegalRecord;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A handover or return record as the renter reads it, in the e-mail and on
 * the printed copy: the business, the vehicle, the moment and place, the
 * odometer and level, the damage, the equipment and the drivers.
 *
 * Every value from the payload is escaped where it is printed; the result
 * goes through the document renderer's wp_kses_post().
 *
 * @since 6.6.0
 */
final class HandoverRenderer {

	public static function register(): void {
		add_filter( 'mhmrentiva_legal_doc_render', array( self::class, 'filter' ), 10, 4 );
	}

	/**
	 * Replace the generic layout of a handover or return record.
	 *
	 * @param string $html     The document's HTML so far.
	 * @param string $doc_type Document type.
	 * @param array  $doc      The sealed envelope.
	 * @param string $context  'email' or 'print'.
	 */
	public static function filter( $html, $doc_type, $doc, $context ): string {
		if ( ! in_array( $doc_type, HandoverRecord::TYPES, true ) || ! is_array( $doc ) ) {
			return (string) $html;
		}

		return self::html( $doc, 'print' === $context );
	}

	public static function html( array $doc, bool $print ): string {
		$p      = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		$return = HandoverRecord::RETURN === ( $doc['doc_type'] ?? '' );
		$b      = is_array( $p['business'] ?? null ) ? $p['business'] : array();
		$v      = is_array( $p['vehicle'] ?? null ) ? $p['vehicle'] : array();
		$r      = is_array( $p['renter'] ?? null ) ? $p['renter'] : array();
		$label  = 'electric' === ( $p['energy']['type'] ?? '' ) ? __( 'Charge level', 'mhm-rentiva' ) : __( 'Fuel level', 'mhm-rentiva' );

		$business_title = \MHMRentiva\Admin\Booking\Legal\BusinessIdentity::heading( $b );

		$html  = '<div class="mhm-legal-doc">';
		$html .= '<h2>' . esc_html( \MHMRentiva\Admin\Booking\Legal\LegalDocRenderer::type_label( (string) $doc['doc_type'] ) ) . '</h2>';
		$html .= '<p class="mhm-legal-doc__meta">' . esc_html(
			sprintf(
				/* translators: 1: document version number, 2: date and time the document was sealed */
				__( 'Version %1$d · sealed %2$s', 'mhm-rentiva' ),
				(int) ( $doc['version'] ?? 0 ),
				self::when( (int) ( $doc['created_at'] ?? 0 ) )
			)
		) . '</p>';

		$rows = array(
			$business_title                      => self::join( array( $b['legal_name'] ?? '', $b['address'] ?? '', $b['tax_id'] ?? '', $b['registry_id'] ?? '', $b['phone'] ?? '', $b['email'] ?? '' ) ),
			__( 'Vehicle owner', 'mhm-rentiva' ) => \MHMRentiva\Admin\Booking\Legal\BusinessIdentity::owner_note( $b ),
			__( 'Renter', 'mhm-rentiva' )        => self::join( array( $r['name'] ?? '', $r['email'] ?? '', $r['phone'] ?? '' ) ),
			__( 'Vehicle', 'mhm-rentiva' )       => self::join( array( $v['plate'] ?? '', self::join( array( $v['brand'] ?? '', $v['model'] ?? '' ), ' ' ), $v['year'] ?? '', self::label( 'get_transmission_label', $v['transmission'] ?? '' ), self::label( 'get_fuel_type_label', $v['fuel_type'] ?? '' ) ) ),
		);
		if ( $return ) {
			$rows[ __( 'Taken back at', 'mhm-rentiva' ) ] = self::when( (int) ( $p['received_at'] ?? 0 ) );
			if ( true === ( $p['contactless'] ?? false ) ) {
				$rows[ __( 'Contactless return: left by the renter at', 'mhm-rentiva' ) ] = self::when( (int) ( $p['dropped_at'] ?? 0 ) );
			}
		} else {
			$rows[ __( 'Handed over at', 'mhm-rentiva' ) ] = self::join( array( self::when( (int) ( $p['at'] ?? 0 ) ), $p['place'] ?? '' ) );
		}
		$rows[ __( 'Odometer', 'mhm-rentiva' ) ] = isset( $p['odometer_km'] ) ? number_format_i18n( (int) $p['odometer_km'] ) . ' km' : '';
		$rows[ $label ]                          = isset( $p['energy']['level_pct'] ) ? HandoverMetaBox::percent( (int) $p['energy']['level_pct'] ) : '';
		$html                                   .= self::table( $rows );

		$html .= '<h3>' . esc_html__( 'Damage', 'mhm-rentiva' ) . '</h3>' . self::damages( is_array( $p['damages'] ?? null ) ? $p['damages'] : array(), $return );
		if ( ! $return ) {
			$html .= '<h3>' . esc_html__( 'Faults', 'mhm-rentiva' ) . '</h3>' . self::list_of( is_array( $p['faults'] ?? null ) ? $p['faults'] : array(), __( 'No fault recorded.', 'mhm-rentiva' ) );
			$html .= self::equipment( is_array( $p['equipment_check'] ?? null ) ? $p['equipment_check'] : array() );
			$html .= self::drivers( is_array( $p['driver_checks'] ?? null ) ? $p['driver_checks'] : array() );
		} elseif ( '' !== (string) ( $p['found_items'] ?? '' ) ) {
			$html .= '<h3>' . esc_html__( 'Items found in the vehicle', 'mhm-rentiva' ) . '</h3><p>' . nl2br( esc_html( (string) $p['found_items'] ) ) . '</p>';
		}

		$more  = array(
			__( 'Staff member', 'mhm-rentiva' )     => (string) ( $p['staff_name'] ?? '' ),
			__( 'Note', 'mhm-rentiva' )             => (string) ( $p['notes'] ?? '' ),
			__( 'Report damage or a fault to', 'mhm-rentiva' ) => (string) ( $p['incident_contact'] ?? '' ),
			__( 'Rental agreement', 'mhm-rentiva' ) => self::ref( $p['agreement_ref'] ?? null ),
			__( 'Handover record', 'mhm-rentiva' )  => self::ref( $p['pickup_ref'] ?? null ),
		);
		$flags = is_array( $p['flags'] ?? null ) ? $p['flags'] : array();
		foreach ( array(
			'missing_agreement_reason' => __( 'Issued without the agreement copy, because', 'mhm-rentiva' ),
			'no_pickup_doc_reason'     => __( 'Issued without a handover record, because', 'mhm-rentiva' ),
			'missing_fields_reason'    => __( 'Some details left empty, because', 'mhm-rentiva' ),
		) as $flag => $flag_label ) {
			if ( is_string( $flags[ $flag ] ?? null ) && '' !== $flags[ $flag ] ) {
				$more[ $flag_label ] = $flags[ $flag ];
			}
		}
		$html .= self::table( $more );

		if ( '' !== (string) ( $p['incident_contact'] ?? '' ) ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: the business's contact for damage and faults */
					__( 'If you disagree with anything on this record, tell us through %s.', 'mhm-rentiva' ),
					(string) $p['incident_contact']
				)
			) . '</p>';
		}

		$html .= '<p class="mhm-legal-doc__hash">' . esc_html(
			sprintf(
				/* translators: 1: hash algorithm name, 2: document hash (in full or its first characters) */
				__( 'Document fingerprint (%1$s): %2$s', 'mhm-rentiva' ),
				(string) ( $doc['hash_alg'] ?? LegalRecord::HASH_ALG ),
				$print ? (string) ( $doc['hash'] ?? '' ) : LegalRecord::short_hash( $doc )
			)
		) . '</p>';
		if ( $print ) {
			$html .= '<table class="mhm-legal-doc__signatures"><tr>'
				. '<td>' . esc_html__( 'Received by (signature)', 'mhm-rentiva' ) . '</td>'
				. '<td>' . esc_html__( 'Handed over by (signature)', 'mhm-rentiva' ) . '</td>'
				. '</tr></table>';
		}

		return $html . '</div>';
	}

	/**
	 * @param array<int, mixed> $damages
	 */
	private static function damages( array $damages, bool $return ): string {
		$rows = '';
		foreach ( $damages as $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			$when  = $return ? ( true === ( $d['preexisting'] ?? false ) ? __( 'at handover', 'mhm-rentiva' ) : __( 'new', 'mhm-rentiva' ) ) : '';
			$rows .= '<tr><th scope="row">' . esc_html( strtoupper( (string) ( $d['ref'] ?? '' ) ) ) . '</th><td>' . nl2br( esc_html( self::join( array( $d['area'] ?? '', $d['note'] ?? '' ), ' — ' ) ) ) . '</td>'
				. ( $return ? '<td>' . esc_html( $when ) . '</td>' : '' ) . '</tr>';
		}
		if ( '' === $rows ) {
			return '<p>' . esc_html__( 'No damage recorded.', 'mhm-rentiva' ) . '</p>';
		}
		$new = array_filter( $damages, static fn ( $d ): bool => is_array( $d ) && false === ( $d['preexisting'] ?? true ) );
		$out = '<table class="mhm-legal-doc__fields mhm-legal-doc__refs">' . $rows . '</table>';
		if ( $return && array() === $new ) {
			$out .= '<p>' . esc_html__( 'No damage was recorded other than what was listed at handover.', 'mhm-rentiva' ) . '</p>';
		}

		return $out;
	}

	/**
	 * @param array<int, mixed> $items
	 */
	private static function list_of( array $items, string $empty ): string {
		$li = '';
		foreach ( $items as $item ) {
			if ( is_array( $item ) && '' !== (string) ( $item['note'] ?? '' ) ) {
				$li .= '<li>' . nl2br( esc_html( trim( strtoupper( (string) ( $item['ref'] ?? '' ) ) . ' ' . (string) $item['note'] ) ) ) . '</li>';
			}
		}

		return '' === $li ? '<p>' . esc_html( $empty ) . '</p>' : '<ul>' . $li . '</ul>';
	}

	/**
	 * @param array<int, mixed> $items
	 */
	private static function equipment( array $items ): string {
		$rows = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				$rows[ (string) ( $item['label'] ?? $item['key'] ?? '' ) ] = true === ( $item['ok'] ?? false ) ? __( 'present', 'mhm-rentiva' ) : __( 'missing', 'mhm-rentiva' );
			}
		}

		return array() === $rows ? '' : '<h3>' . esc_html__( 'Equipment', 'mhm-rentiva' ) . '</h3>' . self::table( $rows );
	}

	/**
	 * @param array<int, mixed> $drivers
	 */
	private static function drivers( array $drivers ): string {
		$rows = array();
		foreach ( $drivers as $d ) {
			if ( ! is_array( $d ) ) {
				continue;
			}
			$name          = (string) ( $d['name'] ?? '' ) . ( 'renter' === ( $d['role'] ?? '' ) ? ' (' . __( 'renter', 'mhm-rentiva' ) . ')' : '' );
			$rows[ $name ] = self::join(
				array(
					true === ( $d['licence_seen'] ?? false ) ? __( 'licence seen', 'mhm-rentiva' ) : __( 'licence not seen', 'mhm-rentiva' ),
					true === ( $d['licence_class_ok'] ?? false ) ? __( 'class fits the vehicle', 'mhm-rentiva' ) : __( 'class not checked', 'mhm-rentiva' ),
				)
			);
		}

		return array() === $rows ? '' : '<h3>' . esc_html__( 'Drivers', 'mhm-rentiva' ) . '</h3>' . self::table( $rows );
	}

	/**
	 * @param mixed $ref
	 */
	private static function ref( $ref ): string {
		if ( ! is_array( $ref ) ) {
			return '';
		}

		return sprintf(
			/* translators: 1: version number, 2: short fingerprint */
			__( 'version %1$d · fingerprint %2$s', 'mhm-rentiva' ),
			(int) ( $ref['version'] ?? 0 ),
			(string) ( $ref['hash12'] ?? '' )
		);
	}

	/**
	 * @param array<string, string> $rows Label => value; empty values are left out.
	 */
	private static function table( array $rows ): string {
		$out = '';
		foreach ( $rows as $label => $value ) {
			if ( '' !== trim( (string) $value ) ) {
				$out .= '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td>' . nl2br( esc_html( (string) $value ) ) . '</td></tr>';
			}
		}

		return '' === $out ? '' : '<table class="mhm-legal-doc__fields">' . $out . '</table>';
	}

	/**
	 * @param array<int, mixed> $parts
	 */
	private static function join( array $parts, string $glue = ' · ' ): string {
		return implode( $glue, array_filter( array_map( static fn ( $part ): string => is_scalar( $part ) ? trim( (string) $part ) : '', $parts ), static fn ( string $part ): bool => '' !== $part ) );
	}

	/**
	 * @param mixed $key
	 */
	private static function label( string $method, $key ): string {
		$key    = is_scalar( $key ) ? (string) $key : '';
		$helper = \MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper::class;

		return '' === $key || ! is_callable( array( $helper, $method ) ) ? $key : (string) call_user_func( array( $helper, $method ), $key );
	}

	private static function when( int $ts ): string {
		return $ts > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}
}
