<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\CountryProfile;

use MHMRentiva\Admin\Settings\Core\SettingsCore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the country profiles add-ons register and the one the site chose.
 *
 * No profile is the default: then nothing here changes how the plugin
 * behaves. A chosen id whose add-on is no longer active resolves to no
 * profile as well; the choice stays stored for when it comes back.
 *
 * @since 6.6.0
 */
final class Profiles {

	public const OPTION = 'mhmrentiva_country_profile';

	/**
	 * Whether the chosen profile's register() ran this request.
	 */
	private static bool $booted = false;

	/**
	 * Profiles handed to `mhmrentiva_country_profiles`, by id. An entry that
	 * is not a CountryProfile, or sits under a key other than its own id(),
	 * is left out.
	 *
	 * @return array<string, CountryProfile>
	 */
	public static function registered(): array {
		/**
		 * Filters the available country profiles.
		 *
		 * @since 6.6.0
		 *
		 * @param array<string, CountryProfile> $profiles Profiles keyed by their id().
		 */
		$raw = apply_filters( 'mhmrentiva_country_profiles', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$profiles = array();
		foreach ( $raw as $key => $profile ) {
			if ( $profile instanceof CountryProfile && (string) $key === $profile->id() && '' !== $profile->id() ) {
				$profiles[ $profile->id() ] = $profile;
			}
		}
		return $profiles;
	}

	/**
	 * Registered profiles for the selector, id => label.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		$labels = array();
		foreach ( self::registered() as $id => $profile ) {
			$labels[ $id ] = $profile->label();
		}
		return $labels;
	}

	/**
	 * The chosen profile, or null when none is chosen or its add-on is not
	 * registered.
	 */
	public static function active(): ?CountryProfile {
		$id = (string) SettingsCore::get( self::OPTION, '' );
		if ( '' === $id ) {
			return null;
		}
		return self::registered()[ $id ] ?? null;
	}

	/**
	 * Lets the chosen profile hook its filters, once a request.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		$profile = self::active();
		if ( null === $profile ) {
			return;
		}
		self::$booted = true;
		$profile->register();
	}

	/**
	 * Forgets that boot() ran. Tests only.
	 */
	public static function reset_for_tests(): void {
		self::$booted = false;
	}
}
