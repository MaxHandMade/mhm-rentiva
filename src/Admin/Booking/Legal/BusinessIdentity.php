<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The business details a booking's documents carry: the site's own details
 * from the Booking settings tab, which an add-on may replace or extend for a
 * booking (a vendor's vehicle, a country profile's extra fields).
 *
 * @since 6.6.0
 */
final class BusinessIdentity {

	/**
	 * Identity field => settings key.
	 */
	public const FIELDS = array(
		'legal_name'       => 'mhmrentiva_business_legal_name',
		'address'          => 'mhmrentiva_business_address',
		'tax_id'           => 'mhmrentiva_business_tax_id',
		'registry_id'      => 'mhmrentiva_business_registry_id',
		'phone'            => 'mhmrentiva_business_phone',
		'email'            => 'mhmrentiva_business_email',
		'incident_contact' => 'mhmrentiva_business_incident_contact',
	);

	/**
	 * The `extra` key an add-on fills with the vehicle owner's details, as
	 * plain text, when the details above are the site's own for a vehicle
	 * someone else owns.
	 */
	public const VENDOR_NOTE = 'vendor_note';

	/**
	 * The business details for one booking.
	 *
	 * `source` says whose details these are ('site' unless a filter says
	 * otherwise); `warnings` lists codes a document shows a notice for.
	 *
	 * @return array{legal_name:string,address:string,tax_id:string,registry_id:string,phone:string,email:string,incident_contact:string,extra:array,source:string,warnings:string[]}
	 */
	public static function for_booking( int $booking_id ): array {
		$site = self::site();

		/**
		 * Filters the business details a booking's documents carry.
		 *
		 * @since 6.6.0
		 *
		 * @param array $identity   legal_name, address, tax_id, registry_id, phone, email,
		 *                          incident_contact, extra (array), source, warnings (string[]).
		 *                          A source other than 'site' heads the block "Intermediary
		 *                          platform"; extra[ VENDOR_NOTE ] (plain text) is printed
		 *                          as the vehicle owner's details.
		 * @param int   $booking_id Booking ID.
		 */
		$filtered = apply_filters( 'mhmrentiva_business_identity', $site, $booking_id );

		return is_array( $filtered ) ? self::normalize( $filtered, $site ) : $site;
	}

	/**
	 * The heading a document gives the business block: the site's details
	 * stand for the business itself, or for the platform that brokered a
	 * vehicle someone else owns.
	 *
	 * @param array<string, mixed> $business A sealed payload's `business`.
	 */
	public static function heading( array $business ): string {
		return in_array( (string) ( $business['source'] ?? 'site' ), array( 'site', '' ), true )
			? __( 'Business', 'mhm-rentiva' )
			: __( 'Intermediary platform', 'mhm-rentiva' );
	}

	/**
	 * The vehicle owner's details an add-on put in a payload, or ''.
	 *
	 * @param array<string, mixed> $business A sealed payload's `business`.
	 */
	public static function owner_note( array $business ): string {
		$note = is_array( $business['extra'] ?? null ) ? ( $business['extra'][ self::VENDOR_NOTE ] ?? '' ) : '';

		return is_string( $note ) ? trim( $note ) : '';
	}

	/**
	 * The site's own details from the settings.
	 *
	 * @return array{legal_name:string,address:string,tax_id:string,registry_id:string,phone:string,email:string,incident_contact:string,extra:array,source:string,warnings:string[]}
	 */
	private static function site(): array {
		$identity = array();
		foreach ( self::FIELDS as $field => $key ) {
			$identity[ $field ] = trim( (string) SettingsCore::get( $key, '' ) );
		}
		$identity['extra']    = array();
		$identity['source']   = 'site';
		$identity['warnings'] = array();

		return $identity;
	}

	/**
	 * Keeps a filtered result in shape: every field a string, `extra` an
	 * array, `warnings` a list of strings; anything missing falls back to the
	 * site's value.
	 *
	 * @param array<string, mixed> $filtered
	 * @param array<string, mixed> $site
	 * @return array{legal_name:string,address:string,tax_id:string,registry_id:string,phone:string,email:string,incident_contact:string,extra:array,source:string,warnings:string[]}
	 */
	private static function normalize( array $filtered, array $site ): array {
		$out = array();
		foreach ( array_keys( self::FIELDS ) as $field ) {
			$value         = $filtered[ $field ] ?? $site[ $field ];
			$out[ $field ] = is_scalar( $value ) ? (string) $value : (string) $site[ $field ];
		}
		$out['extra']    = is_array( $filtered['extra'] ?? null ) ? $filtered['extra'] : array();
		$out['source']   = is_string( $filtered['source'] ?? null ) && '' !== $filtered['source'] ? $filtered['source'] : 'site';
		$out['warnings'] = array_values( array_filter( is_array( $filtered['warnings'] ?? null ) ? $filtered['warnings'] : array(), 'is_string' ) );

		return $out;
	}
}
