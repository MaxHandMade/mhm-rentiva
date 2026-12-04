<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Unit\Core\Utilities;

use MHMRentiva\Admin\Core\Utilities\WordPressOptimizer;
use WP_UnitTestCase;

/**
 * WordPress' own admin notices stay on the plugin's screens.
 *
 * The optimizer used to remove core's update, maintenance and PHP-version
 * notices on every one of the plugin's admin screens. Those notices belong to WordPress:
 * a site owner on one of those screens must still learn that core needs an
 * update or that the PHP version is outdated.
 */
final class WordPressOptimizerNoticesTest extends WP_UnitTestCase
{
    private const CORE_NOTICES = array(
        'update_nag'            => 3,
        'maintenance_nag'       => 10,
        'wp_php_version_notice' => 10,
    );

    protected function tearDown(): void
    {
        remove_all_actions('admin_notices');
        remove_all_actions('admin_enqueue_scripts');
        set_current_screen('front');
        parent::tearDown();
    }

    public function test_core_notices_survive_on_a_rentiva_screen(): void
    {
        wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
        set_current_screen('edit-mhmrentiva_booking');

        remove_all_actions('admin_notices');
        foreach (self::CORE_NOTICES as $callback => $priority) {
            add_action('admin_notices', $callback, $priority);
        }

        WordPressOptimizer::register();

        // Run only what the plugin hooked before core's notices (priority < 3),
        // which is where the optimizer used to strip them; core's own
        // callbacks are never called here.
        global $wp_filter;
        foreach (array( 0, 1, 2 ) as $priority) {
            foreach ($wp_filter['admin_notices']->callbacks[ $priority ] ?? array() as $entry) {
                call_user_func($entry['function']);
            }
        }

        foreach (self::CORE_NOTICES as $callback => $priority) {
            $this->assertSame(
                $priority,
                has_action('admin_notices', $callback),
                "Core notice {$callback} must stay hooked on the plugin's screens."
            );
        }
    }
}
