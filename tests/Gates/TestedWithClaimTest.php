<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Gates;

use WP_UnitTestCase;

/**
 * The About screen says which WordPress the plugin was tested with, in a fixed text. It still said 7.0 when
 * readme.txt had moved on to 7.2: this test makes a release that raises "Tested up to" raise the text too.
 */
final class TestedWithClaimTest extends WP_UnitTestCase
{
    public function test_the_about_screen_names_the_wordpress_of_the_readme(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertSame(1, preg_match('/^Tested up to:\s*([\d.]+)/m', (string) file_get_contents($root . '/readme.txt'), $m));

        foreach (array( '/src/Admin/About/Tabs/GeneralTab.php' => 2, '/src-react/admin/about/components/SupportTab.jsx' => 1 ) as $file => $count) {
            preg_match_all('/WP ([\d.]+), PHP [\d.]+/', (string) file_get_contents($root . $file), $found);
            $this->assertSame(array_fill(0, $count, $m[1]), $found[1], $file);
        }
    }
}
