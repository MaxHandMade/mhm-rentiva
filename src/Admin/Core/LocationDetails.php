<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Core;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * What a visitor may want to know about a pickup point: its street address,
 * phone, opening hours and place on the map. Themes read it with
 * mhmrentiva_get_location_details().
 *
 * The points live in an add-on, which answers the filter; this class fixes the
 * shape, so a theme never has to check a key or a type.
 */
final class LocationDetails {

	/**
	 * @return array{address: string, phone: string, hours: string, lat: float|null, lng: float|null}|array{}
	 */
	public static function get(int $location_id): array
	{
		if ($location_id <= 0) {
			return array();
		}

		/**
		 * The visitor information of one pickup point.
		 *
		 * @since 6.10.0
		 *
		 * @param array<string, mixed> $details     address, phone, hours, lat, lng; empty when the point is unknown.
		 * @param int                  $location_id Pickup point.
		 */
		$raw = apply_filters('mhmrentiva_location_details', array(), $location_id);
		if (! is_array($raw) || array() === $raw) {
			return array();
		}

		$lat      = self::degrees($raw['lat'] ?? null, 90.0);
		$lng      = self::degrees($raw['lng'] ?? null, 180.0);
		$complete = null !== $lat && null !== $lng;

		return array(
			'address' => self::text($raw['address'] ?? ''),
			'phone'   => self::text($raw['phone'] ?? ''),
			'hours'   => self::text($raw['hours'] ?? ''),
			// Half a position would put the point somewhere else.
			'lat'     => $complete ? $lat : null,
			'lng'     => $complete ? $lng : null,
		);
	}

	/** @param mixed $value */
	private static function text($value): string
	{
		return is_scalar($value) ? trim( (string) $value) : '';
	}

	/** @param mixed $value */
	private static function degrees($value, float $limit): ?float
	{
		if (! is_numeric($value)) {
			return null;
		}
		$degrees = (float) $value;

		// Written so that NAN fails it.
		return abs($degrees) <= $limit ? $degrees : null;
	}
}
