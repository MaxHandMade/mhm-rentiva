<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\CountryProfile;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A country profile: the settings a country's rental rules suggest and the
 * extra fields its documents need, supplied by an add-on.
 *
 * An add-on hands its profile to the `mhmrentiva_country_profiles` filter,
 * keyed by id(). The site chooses one on the Booking settings tab; only the
 * chosen profile's register() runs.
 *
 * @since 6.6.0
 */
interface CountryProfile {

	/**
	 * Short identifier, the key it is registered under (e.g. "tr").
	 */
	public function id(): string;

	/**
	 * Name shown in the profile selector.
	 */
	public function label(): string;

	/**
	 * Suggested setting values, option key => value. Shown for the site
	 * owner to apply; never written on their own.
	 *
	 * @return array<string, mixed>
	 */
	public function recommended(): array;

	/**
	 * The profile's own document fields, key => array{label: string, description: string, type: string}.
	 * The profile stores them in its own option.
	 *
	 * @return array<string, array{label: string, description: string, type: string}>
	 */
	public function fields(): array;

	/**
	 * Hooks the profile's own filters. Runs once a request, on `init`, for the
	 * chosen profile only.
	 */
	public function register(): void;
}
