<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

/**
 * A multilingual plugin as this plugin meets it: the public `wpml_*` hooks WPML
 * and Polylang answer. Languages and translation groups are plain arrays.
 */
final class FakeLanguagePlugin
{
	private const HOOKS = array( 'wpml_default_language', 'wpml_current_language', 'wpml_element_language_code', 'wpml_object_id', 'wpml_is_translated_post_type', 'wpml_active_languages', 'wpml_permalink' );

	/** @var string|false|null What the plugin calls the current language; 'all', false and null are real answers. */
	public $current = 'tr';

	/** @var array<int, string> Language of each page. */
	private array $language = array();

	/** @var array<int, array<string, int>> Translation group of each page. */
	private array $group = array();

	/** @param array<int, string> $translated_types */
	public function __construct( private string $default = 'tr', array $translated_types = array( 'page' ) )
	{
		add_filter('wpml_default_language', fn(): string => $this->default);
		add_filter('wpml_current_language', fn() => $this->current);
		add_filter('wpml_element_language_code', fn($code, array $args) => $this->language[ (int) $args['element_id'] ] ?? null, 10, 2);
		add_filter('wpml_object_id', function ($id, string $type, bool $original, $language) {
			return $this->group[ (int) $id ][ $language ] ?? ( $original ? $id : null );
		}, 10, 4);
		add_filter('wpml_is_translated_post_type', static fn($answer, string $type): bool => in_array($type, $translated_types, true), 10, 2);
		add_filter('wpml_active_languages', static fn(): array => array( 'tr' => array(), 'de' => array(), 'pl' => array() ));
		// The language in a directory, none for the default one.
		add_filter('wpml_permalink', fn(string $url, string $language): string => $language === $this->default ? $url : str_replace(home_url('/'), home_url("/$language/"), $url), 10, 2);
	}

	/** @param array<string, int> $pages Language => page, one translation group. */
	public function translations(array $pages): void
	{
		foreach ($pages as $language => $id) {
			$this->language[ $id ] = $language;
			$this->group[ $id ]    = $pages;
		}
	}

	public static function remove(): void
	{
		foreach (self::HOOKS as $hook) {
			remove_all_filters($hook);
		}
	}
}
