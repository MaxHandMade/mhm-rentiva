<?php

declare(strict_types=1);

namespace MHMRentiva\Admin\Core\Utilities;

if (! defined('ABSPATH')) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- These are the language plugins' own hooks, asked here, not hooks of this plugin.

/**
 * What a multilingual plugin says about this site's languages.
 *
 * Asked through the public `wpml_*` hooks, which both WPML and Polylang answer.
 * Without such a plugin nobody answers: there is one language, '', and every
 * page is its own.
 */
final class SiteLanguages {

	/**
	 * The language the site is run in, '' without a multilingual plugin.
	 */
	public static function default_language(): string {
		$language = apply_filters('wpml_default_language', null);

		return is_string($language) ? $language : '';
	}

	/**
	 * The language a link should lead to: the one the visitor reads the page in.
	 *
	 * The default language in wp-admin (the language filter there chooses what a
	 * list shows, not who reads), where no language is set (cron, REST), and while
	 * an e-mail is written in the site's language inside a visitor's request.
	 */
	public static function visitor_language(): string {
		$default = self::default_language();
		if ('' === $default || ( is_admin() && ! wp_doing_ajax() ) || ( is_locale_switched() && determine_locale() === SiteLocaleString::site_locale() )) {
			return $default;
		}
		$language = apply_filters('wpml_current_language', null);

		return is_string($language) && '' !== $language && 'all' !== $language ? $language : $default;
	}

	/**
	 * The language a page is written in, '' when it has none.
	 */
	public static function language_of( int $page_id ): string {
		$language = apply_filters('wpml_element_language_code', null, array(
			'element_id'   => $page_id,
			'element_type' => 'page',
		));

		return is_string($language) ? $language : '';
	}

	/**
	 * The published translation of a page, 0 when it has none in that language.
	 */
	public static function translation( int $page_id, string $language ): int {
		if ($page_id < 1 || '' === $language || '' === self::default_language()) {
			return 0;
		}
		$translation = (int) apply_filters('wpml_object_id', $page_id, 'page', false, $language);

		return $translation > 0 && 'publish' === get_post_status($translation) ? $translation : 0;
	}

	/**
	 * A page as the visitor should get it: its translation, or the page itself.
	 */
	public static function page_for_visitor( int $page_id ): int {
		return self::translation($page_id, self::visitor_language()) ?: $page_id;
	}

	/**
	 * Every language of the site, none without a multilingual plugin.
	 *
	 * @return array<int, string>
	 */
	public static function all(): array {
		if ('' === self::default_language()) {
			return array();
		}
		// Polylang's own list: its answer to the hook also looks for the current
		// page's translations, which cannot be known yet when addresses are registered.
		$languages = function_exists('pll_languages_list') ? pll_languages_list() : array_keys( (array) apply_filters('wpml_active_languages', array(), 'skip_missing=0'));

		return array_values(array_map('strval', $languages));
	}

	/**
	 * An address on this site that is not a page (a vendor's), in the given
	 * language or the visitor's.
	 */
	public static function address( string $url, string $language = '' ): string {
		$language = '' !== $language ? $language : self::visitor_language();

		return '' === $language ? $url : (string) apply_filters('wpml_permalink', $url, $language);
	}

	/**
	 * Whether the multilingual plugin keeps a copy of this post type per language.
	 */
	public static function translates( string $post_type ): bool {
		return '' !== self::default_language() && (bool) apply_filters('wpml_is_translated_post_type', null, $post_type);
	}
}
