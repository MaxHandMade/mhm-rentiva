<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Frontend;

use WP_UnitTestCase;

/**
 * A form without a method submits by GET when its script does not run: what the
 * visitor typed then sits in the address bar, the browser history and the
 * server log. Forms are sent by script here, so only the attribute shows it.
 */
final class FormsPostTest extends WP_UnitTestCase
{
	/** Dates and filters only: nothing personal, and a GET address is useful there. */
	private const GET_FORMS = array( 'data-rvs-vd-window', 'data-rvs-window', 'data-rvs-filters', 'rvs-search__form' );

	public function test_every_public_form_that_takes_personal_data_posts(): void
	{
		$seen    = 0;
		$missing = array();
		$files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(MHMRENTIVA_PLUGIN_DIR . 'templates', \FilesystemIterator::SKIP_DOTS));

		foreach ($files as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			preg_match_all('/<form\b(?:<\?php.*?\?>|[^>])*>/s', (string) file_get_contents($file->getPathname()), $forms);
			foreach ($forms[0] as $form) {
				++$seen;
				$is_search = array() !== array_filter(self::GET_FORMS, static fn(string $mark): bool => str_contains($form, $mark));
				if (! $is_search && ! preg_match('/\smethod="post"/i', $form)) {
					$missing[] = $file->getFilename() . ': ' . substr($form, 0, 80);
				}
			}
		}

		$this->assertGreaterThan(5, $seen, 'The sweep found the forms.');
		$this->assertSame(array(), $missing);
	}
}
