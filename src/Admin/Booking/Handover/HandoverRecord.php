<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\BusinessIdentity;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Core\Helpers\Sanitizer;
use MHMRentiva\Admin\Vehicle\Settings\VehicleSettings;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a handover record and a return record say.
 *
 * The handover record (`handover_pickup`) describes the vehicle as it was
 * handed to the renter: when and where, the odometer, the fuel or charge
 * level, the damage and faults it already had, its equipment, and the
 * drivers whose licences were seen (by name only; no licence number is
 * kept). The return record (`handover_return`) describes it as it was taken
 * back; the damage listed at handover comes with it marked as pre-existing.
 *
 * Both carry the business's details, the vehicle and the renter as they were
 * at that moment, so the sealed record does not change when the settings or
 * the booking do.
 *
 * @since 6.6.0
 */
final class HandoverRecord {

	public const PICKUP = 'handover_pickup';

	public const RETURN = 'handover_return';

	public const TYPES = array( self::PICKUP, self::RETURN );

	/**
	 * Document type => booking meta holding when the renter first received one.
	 */
	public const DELIVERED_META = array(
		self::PICKUP => '_mhmrentiva_handover_pickup_delivered_at',
		self::RETURN => '_mhmrentiva_handover_return_delivered_at',
	);

	private const ENERGY_TYPES = array( 'petrol', 'diesel', 'lpg', 'hybrid', 'electric' );

	private const TEXT_MAX = 500;

	/**
	 * The most rows a list (damage, faults, drivers) keeps.
	 */
	private const ROWS_MAX = 50;

	/**
	 * The payload of a record, from what the box sent.
	 *
	 * The flags (the reasons staff gave to go on without something) are set
	 * by the caller; here they are empty.
	 *
	 * @param string $type  self::PICKUP or self::RETURN.
	 * @param array  $input What the box sent (see the box's form).
	 * @return array<string, mixed>
	 */
	public static function build_payload( int $booking_id, string $type, array $input ): array {
		$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		$vehicle    = AgreementSeal::vehicle( $vehicle_id );
		$business   = BusinessIdentity::for_booking( $booking_id );
		$fuel       = (string) ( $vehicle['fuel_type'] ?? '' );

		$payload = array(
			'odometer_km'      => self::int_or_null( $input['odometer_km'] ?? null ),
			'energy'           => array(
				'type'      => in_array( $fuel, self::ENERGY_TYPES, true ) ? $fuel : ( '' === $fuel ? null : sanitize_key( $fuel ) ),
				'level_pct' => self::percent( $input['energy_pct'] ?? null ),
			),
			'business'         => $business,
			'vehicle'          => array(
				'title'        => (string) ( $vehicle['title'] ?? '' ),
				'plate'        => (string) ( $vehicle['plate'] ?? '' ),
				'brand'        => (string) ( $vehicle['brand'] ?? '' ),
				'model'        => (string) ( $vehicle['model'] ?? '' ),
				'year'         => (string) ( $vehicle['year'] ?? '' ),
				'transmission' => (string) ( $vehicle['transmission'] ?? '' ),
				'fuel_type'    => $fuel,
			),
			'renter'           => array(
				'name'  => (string) get_post_meta( $booking_id, '_mhmrentiva_customer_name', true ),
				'email' => (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true ),
				'phone' => (string) get_post_meta( $booking_id, '_mhmrentiva_customer_phone', true ),
			),
			'incident_contact' => (string) $business['incident_contact'],
			'staff_name'       => self::text( $input['staff_name'] ?? '' ),
			'notes'            => self::text( $input['notes'] ?? '', 2000 ),
			'photos'           => array(),
		);

		if ( self::RETURN === $type ) {
			$received = self::timestamp( $input['received_at'] ?? '' );
			$pickup   = self::delivered_pickup( $booking_id );
			$damages  = array();
			$n        = 0;
			foreach ( is_array( $pickup['payload']['damages'] ?? null ) ? $pickup['payload']['damages'] : array() as $damage ) {
				if ( ! is_array( $damage ) ) {
					continue;
				}
				++$n;
				$damages[] = array(
					'ref'             => 'h' . $n,
					'area'            => (string) ( $damage['area'] ?? '' ),
					'note'            => (string) ( $damage['note'] ?? '' ),
					'preexisting'     => true,
					'preexisting_ref' => (string) ( $damage['ref'] ?? '' ),
				);
			}
			foreach ( self::rows( $input['damages'] ?? array(), array( 'area', 'note' ) ) as $damage ) {
				++$n;
				$damages[] = array(
					'ref'             => 'h' . $n,
					'area'            => $damage['area'],
					'note'            => $damage['note'],
					'preexisting'     => false,
					'preexisting_ref' => null,
				);
			}
			$contactless = self::truthy( $input['contactless'] ?? false );

			return array_merge(
				$payload,
				array(
					'at'          => $received,
					'received_at' => $received,
					'contactless' => $contactless,
					'dropped_at'  => $contactless ? self::timestamp( $input['dropped_at'] ?? '' ) : null,
					'damages'     => $damages,
					'found_items' => self::text( $input['found_items'] ?? '', 2000 ),
					'pickup_ref'  => null === $pickup ? null : self::ref( $pickup ),
					'flags'       => array(
						'missing_fields_reason'      => null,
						'no_pickup_doc_reason'       => null,
						'contactless_not_electronic' => false,
					),
				)
			);
		}

		$damages = array();
		foreach ( self::rows( $input['damages'] ?? array(), array( 'area', 'note' ) ) as $i => $damage ) {
			$damages[] = array( 'ref' => 'h' . ( $i + 1 ) ) + $damage;
		}
		$faults = array();
		foreach ( self::rows( $input['faults'] ?? array(), array( 'note' ) ) as $i => $fault ) {
			$faults[] = array( 'ref' => 'a' . ( $i + 1 ) ) + $fault;
		}
		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );

		return array_merge(
			$payload,
			array(
				'at'              => self::timestamp( $input['at'] ?? '' ),
				'place'           => self::text( $input['place'] ?? '' ),
				'damages'         => $damages,
				'faults'          => $faults,
				'equipment_check' => self::equipment_check( $vehicle_id, is_array( $input['equipment'] ?? null ) ? $input['equipment'] : array() ),
				'driver_checks'   => self::driver_checks( is_array( $input['drivers'] ?? null ) ? $input['drivers'] : array() ),
				'agreement_ref'   => null === $agreement ? null : self::ref( $agreement ),
				'flags'           => array(
					'missing_fields_reason'    => null,
					'missing_agreement_reason' => null,
				),
			)
		);
	}

	/**
	 * What the record is missing, as one error per missing item.
	 *
	 * The plugin asks for nothing here itself; a country profile adds its
	 * rules through the filter. Staff may still issue the record with a
	 * written reason, which the record keeps.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function validate( string $type, array $payload, int $booking_id ): WP_Error {
		/**
		 * Filters what a handover or return record is missing.
		 *
		 * Add one error per missing item; its message names the item.
		 *
		 * @since 6.6.0
		 *
		 * @param WP_Error $errors     Empty to start with.
		 * @param string   $type       'handover_pickup' or 'handover_return'.
		 * @param array    $payload    The record about to be sealed.
		 * @param int      $booking_id Booking ID.
		 */
		$errors = apply_filters( 'mhmrentiva_handover_validate', new WP_Error(), $type, $payload, $booking_id );

		return $errors instanceof WP_Error ? $errors : new WP_Error();
	}

	/**
	 * The latest handover record the renter received, or null.
	 */
	public static function delivered_pickup( int $booking_id ): ?array {
		$found = null;
		foreach ( LegalRecord::all( $booking_id, self::PICKUP ) as $doc ) {
			if ( LegalDelivery::was_delivered( $booking_id, (string) $doc['doc_id'] ) && ( null === $found || (int) $doc['version'] > (int) $found['version'] ) ) {
				$found = $doc;
			}
		}

		return $found;
	}

	/**
	 * How another record points to this one.
	 *
	 * @return array{doc_id:string,hash12:string,version:int}
	 */
	public static function ref( array $doc ): array {
		return array(
			'doc_id'  => (string) $doc['doc_id'],
			'hash12'  => LegalRecord::short_hash( $doc ),
			'version' => (int) $doc['version'],
		);
	}

	/**
	 * A date and time the box sent ('2026-12-04T10:05', in the site's time
	 * zone) as a timestamp; 0 when it is not one.
	 *
	 * @param mixed $value
	 */
	public static function timestamp( $value ): int {
		$value = is_string( $value ) ? trim( $value ) : '';
		foreach ( array( 'Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, wp_timezone() );
			if ( false !== $date && $date->format( $format ) === $value ) {
				return $date->getTimestamp();
			}
		}

		return 0;
	}

	/**
	 * The vehicle's own equipment, each item ticked or not; items the vehicle
	 * does not have are left out whatever the box sent.
	 *
	 * @param array<string, mixed> $ticked Equipment key => '1' or '0'.
	 * @return array<int, array{key:string,label:string,ok:bool}>
	 */
	private static function equipment_check( int $vehicle_id, array $ticked ): array {
		$own    = $vehicle_id > 0 ? get_post_meta( $vehicle_id, '_mhmrentiva_equipment', true ) : array();
		$labels = VehicleSettings::get_all_available_equipment();
		$out    = array();
		foreach ( is_array( $own ) ? $own : array() as $key ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$out[] = array(
				'key'   => $key,
				'label' => isset( $labels[ $key ] ) ? (string) $labels[ $key ] : $key,
				'ok'    => self::truthy( $ticked[ $key ] ?? false ),
			);
		}

		return $out;
	}

	/**
	 * The drivers whose licences staff checked: name, role and the two
	 * checks. Nothing else the box sends is kept.
	 *
	 * @param array<int, mixed> $drivers
	 * @return array<int, array{name:string,role:string,licence_seen:bool,licence_class_ok:bool}>
	 */
	private static function driver_checks( array $drivers ): array {
		$out = array();
		foreach ( array_slice( $drivers, 0, self::ROWS_MAX ) as $driver ) {
			if ( ! is_array( $driver ) ) {
				continue;
			}
			$name = self::text( $driver['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'name'             => $name,
				'role'             => 'renter' === ( $driver['role'] ?? '' ) ? 'renter' : 'additional',
				'licence_seen'     => self::truthy( $driver['licence_seen'] ?? false ),
				'licence_class_ok' => self::truthy( $driver['licence_class_ok'] ?? false ),
			);
		}

		return $out;
	}

	/**
	 * Rows of text fields; a row with every field empty is left out.
	 *
	 * @param mixed    $rows
	 * @param string[] $fields
	 * @return array<int, array<string, string>>
	 */
	private static function rows( $rows, array $fields ): array {
		$out = array();
		foreach ( array_slice( is_array( $rows ) ? $rows : array(), 0, self::ROWS_MAX ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = array();
			foreach ( $fields as $field ) {
				$clean[ $field ] = self::text( $row[ $field ] ?? '' );
			}
			if ( '' !== implode( '', $clean ) ) {
				$out[] = $clean;
			}
		}

		return $out;
	}

	/**
	 * @param mixed $value
	 */
	private static function text( $value, int $max = self::TEXT_MAX ): string {
		// Multi-line text staff wrote: newlines and percent signs are kept.
		$text = is_scalar( $value ) ? Sanitizer::lines( (string) $value ) : '';

		return mb_substr( trim( $text ), 0, $max );
	}

	/**
	 * @param mixed $value
	 */
	private static function int_or_null( $value ): ?int {
		$value = is_scalar( $value ) ? preg_replace( '/[\s.,]/u', '', (string) $value ) : '';

		return is_string( $value ) && '' !== $value && ctype_digit( $value ) ? (int) $value : null;
	}

	/**
	 * @param mixed $value
	 */
	private static function percent( $value ): ?int {
		$pct = self::int_or_null( $value );

		return null === $pct ? null : max( 0, min( 100, $pct ) );
	}

	/**
	 * @param mixed $value
	 */
	private static function truthy( $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value || 'on' === $value;
	}
}
