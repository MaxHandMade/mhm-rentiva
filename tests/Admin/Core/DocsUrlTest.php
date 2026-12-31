<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Core;

use MHMRentiva\Admin\Core\Utilities\UXHelper;
use WP_UnitTestCase;

/**
 * @covers \MHMRentiva\Admin\Core\Utilities\UXHelper::get_docs_url
 */
final class DocsUrlTest extends WP_UnitTestCase
{
	/**
	 * @dataProvider locales
	 */
	public function test_the_documentation_opens_in_the_readers_language(string $locale, string $prefix): void
	{
		$user = self::factory()->user->create(array( 'role' => 'administrator' ));
		update_user_meta($user, 'locale', $locale);
		wp_set_current_user($user);

		$this->assertSame('https://maxhandmade.github.io/mhm-rentiva-docs/' . $prefix, UXHelper::get_docs_url());
		$this->assertSame('https://maxhandmade.github.io/mhm-rentiva-docs/' . $prefix . 'docs/api/overview', UXHelper::get_docs_url('docs/api/overview'));
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function locales(): array
	{
		return array(
			'Turkish'                => array( 'tr_TR', 'tr/' ),
			'German'                 => array( 'de_DE', 'de/' ),
			'Swiss German, informal' => array( 'de_CH_informal', 'de/' ),
			'Mexican Spanish'        => array( 'es_MX', 'es/' ),
			'English'                => array( 'en_US', '' ),
			'not translated'         => array( 'fr_FR', '' ),
			'short code'             => array( 'el', '' ),
		);
	}
}
