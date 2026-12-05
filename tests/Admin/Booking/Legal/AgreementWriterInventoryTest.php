<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Legal;

use PHPUnit\Framework\TestCase;

/**
 * The online acceptance has one writer. The agreement is sealed where that
 * writer's booking is made; a second writer of the acceptance would make
 * bookings whose acceptance is never sealed.
 */
final class AgreementWriterInventoryTest extends TestCase
{
	public function test_single_writer_of_terms_accepted_at(): void
	{
		$writers = array();
		$src     = dirname(__DIR__, 4) . '/src';
		$files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$code = (string) file_get_contents($file->getPathname());
			$hits = preg_match_all("/'_mhmrentiva_terms_accepted_at'\s*=>|(?:update|add)_(?:post_)?meta(?:data)?\s*\([^;]*'_mhmrentiva_terms_accepted_at'/", $code);
			if ($hits > 0) {
				$writers[ substr($file->getPathname(), strlen($src) + 1) ] = $hits;
			}
		}

		$this->assertSame(array( 'Admin' . DIRECTORY_SEPARATOR . 'Payment' . DIRECTORY_SEPARATOR . 'WooCommerce' . DIRECTORY_SEPARATOR . 'WooCommerceBridge.php' => 1 ), $writers);
	}
}
