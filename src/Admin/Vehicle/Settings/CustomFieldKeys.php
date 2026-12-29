<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Vehicle\Settings;

use MHMRentiva\Admin\Vehicle\Helpers\VehicleDataHelper;
use MHMRentiva\Admin\Vehicle\Helpers\VehicleFeatureHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The lasting key of a custom vehicle field, by which a theme finds it
 * (mhmrentiva_get_custom_field()).
 *
 * The field itself keeps its generated name (`custom_<time>_<rand>`): vehicle
 * values and selections hang on that one. The key is only another name for it,
 * so giving, changing or clearing it moves no data.
 */
final class CustomFieldKeys {

	/** Field name => key. */
	public const OPTION = 'mhmrentiva_custom_field_keys';

	private const MAX_LENGTH = 40;

	/** Group => the option its custom fields live in. */
	private const GROUPS = array(
		'details'   => 'mhmrentiva_custom_details',
		'features'  => 'mhmrentiva_custom_features',
		'equipment' => 'mhmrentiva_custom_equipment',
	);

	/**
	 * Keys of the custom fields that exist.
	 *
	 * @return array<string, string> Field name => key.
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		return array_map( 'strval', array_filter( array_intersect_key( $stored, self::fields() ), 'is_scalar' ) );
	}

	/**
	 * What a typed key or a field name becomes as a key; '' when nothing is left of it.
	 */
	public static function normalize( string $text ): string {
		$key = strtolower( remove_accents( $text ) );
		$key = (string) preg_replace( '/[^a-z0-9_-]+/', '_', $key );

		return trim( substr( trim( $key, '_-' ), 0, self::MAX_LENGTH ), '_-' );
	}

	/**
	 * Whether a new field may take this key.
	 */
	public static function is_free( string $key ): bool {
		return ! self::is_reserved( $key ) && ! in_array( $key, self::all(), true );
	}

	/**
	 * A free key made from the field's name, or '' when the name has no Latin letter or digit.
	 */
	public static function suggest( string $label ): string {
		$base = self::normalize( $label );
		if ( '' === $base ) {
			return '';
		}

		$key = $base;
		for ( $n = 2; ! self::is_free( $key ); $n++ ) {
			$suffix = '_' . $n;
			$key    = substr( $base, 0, self::MAX_LENGTH - strlen( $suffix ) ) . $suffix;
		}

		return $key;
	}

	/**
	 * Give keys to existing fields. All or nothing.
	 *
	 * @param array<string, string> $changes Field name => typed key; '' takes the key away.
	 * @return string The key that cannot be used, or '' when everything was stored.
	 */
	public static function assign( array $changes ): string {
		$keys   = self::all();
		$fields = self::fields();

		foreach ( $changes as $field => $typed ) {
			if ( ! isset( $fields[ $field ] ) ) {
				continue;
			}
			unset( $keys[ $field ] );

			$key = self::normalize( $typed );
			if ( '' !== $key ) {
				$keys[ $field ] = $key;
			} elseif ( '' !== trim( $typed ) ) {
				return trim( $typed );
			}
		}

		// Checked on the outcome, so that two fields can swap their keys.
		$seen = array();
		foreach ( $keys as $field => $key ) {
			if ( isset( $seen[ $key ] ) || ( isset( $changes[ $field ] ) && self::is_reserved( $key ) ) ) {
				return $key;
			}
			$seen[ $key ] = true;
		}

		update_option( self::OPTION, $keys );

		return '';
	}

	/**
	 * Free the key of a deleted field.
	 */
	public static function forget( string $field ): void {
		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && isset( $stored[ $field ] ) ) {
			unset( $stored[ $field ] );
			update_option( self::OPTION, $stored );
		}
	}

	/**
	 * One custom field of one vehicle; see mhmrentiva_get_custom_field().
	 *
	 * @return array{label: string, group: string, type: string, value: string|bool}|array{}
	 */
	public static function read( int $vehicle_id, string $key ): array {
		$field = array_search( $key, self::all(), true );
		if ( false === $field || 'mhmrentiva_vehicle' !== get_post_type( $vehicle_id ) ) {
			return array();
		}
		if ( ! VehicleDataHelper::is_readable_by_visitor( $vehicle_id ) && ! current_user_can( 'edit_post', $vehicle_id ) ) {
			return array();
		}

		$field = (string) $field;
		$group = self::fields()[ $field ];
		$types = array(
			'details'   => VehicleFeatureHelper::TYPE_DETAIL,
			'features'  => VehicleFeatureHelper::TYPE_FEATURE,
			'equipment' => VehicleFeatureHelper::TYPE_EQUIPMENT,
		);
		if ( ! VehicleFeatureHelper::is_field_active( $types[ $group ], $field ) ) {
			return array();
		}

		$labels = (array) get_option( self::GROUPS[ $group ], array() );
		$answer = array(
			'label' => (string) ( $labels[ $field ] ?? '' ),
			'group' => $group,
		);

		if ( 'details' !== $group ) {
			$ticked = get_post_meta( $vehicle_id, '_mhmrentiva_' . $group, true );

			return $answer + array(
				'type'  => 'flag',
				'value' => is_array( $ticked ) && in_array( $field, $ticked, true ),
			);
		}

		$meta  = get_option( 'mhmrentiva_custom_field_meta', array() );
		$type  = is_array( $meta ) ? ( $meta[ $field ]['type'] ?? '' ) : '';
		$value = get_post_meta( $vehicle_id, '_mhmrentiva_' . $field, true );

		return $answer + array(
			'type'  => in_array( $type, array( 'number', 'select' ), true ) ? $type : 'text',
			'value' => is_scalar( $value ) ? trim( (string) $value ) : '',
		);
	}

	/**
	 * Every custom field.
	 *
	 * @return array<string, string> Field name => group.
	 */
	private static function fields(): array {
		$fields = array();
		foreach ( self::GROUPS as $group => $option ) {
			$stored = get_option( $option, array() );
			if ( is_array( $stored ) ) {
				$fields += array_fill_keys( array_map( 'strval', array_keys( $stored ) ), $group );
			}
		}

		return $fields;
	}

	/**
	 * A built-in field's name, or the generated name of a custom one.
	 */
	private static function is_reserved( string $key ): bool {
		return isset( VehicleSettings::get_default_details()[ $key ] )
			|| isset( VehicleSettings::get_default_features()[ $key ] )
			|| isset( VehicleSettings::get_default_equipment()[ $key ] )
			|| in_array( $key, VehicleFeatureHelper::get_core_fields(), true )
			|| isset( self::fields()[ $key ] );
	}
}
