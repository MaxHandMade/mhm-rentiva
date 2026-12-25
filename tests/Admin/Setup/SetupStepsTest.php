<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Setup;

use MHMRentiva\Admin\Setup\SetupSteps;
use MHMRentiva\Admin\Setup\SetupWizard;
use WP_UnitTestCase;

/**
 * The wizard's steps are a registry: a theme that builds the whole site
 * replaces them through `mhmrentiva_setup_steps`.
 *
 * @covers \MHMRentiva\Admin\Setup\SetupSteps
 * @covers \MHMRentiva\Admin\Setup\SetupWizard
 */
final class SetupStepsTest extends WP_UnitTestCase
{
	private const DEFAULTS = array( 'system', 'pages', 'email', 'frontend', 'summary' );

	public function set_up(): void
	{
		parent::set_up();
		wp_set_current_user(self::factory()->user->create(array( 'role' => 'administrator' )));
		$this->clean();
		add_filter(
			'wp_redirect',
			static function ($location) {
				throw new \RuntimeException('redirected:' . $location);
			}
		);
	}

	public function tear_down(): void
	{
		remove_all_filters('wp_redirect');
		remove_all_filters('mhmrentiva_setup_steps');
		remove_all_actions('mhmrentiva_setup_skipped');
		remove_all_actions('mhmrentiva_setup_finished');
		$this->clean();
		set_current_screen('front');
		parent::tear_down();
	}

	private function clean(): void
	{
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset($GLOBALS['plugin_page']);
		foreach (array( 'settings', 'setup_completed', 'setup_redirect', 'setup_frontend_saved' ) as $option) {
			delete_option('mhmrentiva_' . $option);
		}
	}

	/** @return array<string, mixed> */
	private function step(string $id, array $with = array()): array
	{
		return $with + array(
			'id'          => $id,
			'label'       => ucfirst($id),
			'render'      => static function () use ($id): void {
				echo '<p>body of ' . esc_html($id) . '</p>';
			},
			'is_complete' => '__return_false',
			'save'        => null,
			'capability'  => 'manage_options',
			'enqueue'     => null,
		);
	}

	/** Keep the plugin's system check, then these steps. */
	private function replace_steps(array ...$own): void
	{
		add_filter(
			'mhmrentiva_setup_steps',
			static function (array $steps) use ($own): array {
				return array( 'system' => $steps['system'] ) + array_column($own, null, 'id');
			}
		);
	}

	private function page(string $step = ''): string
	{
		$_GET['step'] = $step;
		ob_start();
		( new SetupWizard() )->render_page();
		return (string) ob_get_clean();
	}

	private function system_actions(bool $locked): string
	{
		ob_start();
		( new \ReflectionMethod(SetupWizard::class, 'render_system_actions') )->invoke(null, $locked);
		return (string) ob_get_clean();
	}

	/** Calls a save handler; returns the exception it ended with. */
	private function call(string $handler, string $nonce_action): \Throwable
	{
		$_REQUEST['_wpnonce'] = wp_create_nonce($nonce_action);
		try {
			SetupWizard::$handler();
		} catch (\Throwable $e) {
			return $e;
		}
		$this->fail('The handler should have ended the request.');
	}

	public function test_default_steps_are_todays_five_in_order(): void
	{
		$steps = SetupSteps::all();

		$this->assertSame(self::DEFAULTS, array_keys($steps));
		foreach ($steps as $id => $step) {
			$this->assertSame($id, $step['id']);
			$this->assertSame('manage_options', $step['capability']);
			$this->assertIsCallable($step['render']);
			$this->assertIsCallable($step['is_complete']);
		}
		$this->assertSame('system', SetupSteps::first());
		$this->assertSame('pages', SetupSteps::next('system'));
		$this->assertSame('', SetupSteps::next('summary'));
		$this->assertSame('', SetupSteps::next('unknown'));
		$this->assertNull(SetupSteps::get('unknown'));
	}

	public function test_filter_can_replace_steps(): void
	{
		$seen = null;
		add_filter(
			'mhmrentiva_setup_steps',
			function (array $steps, int $version) use (&$seen): array {
				$seen = $version;
				return array(
					'system' => $steps['system'],
					'look'   => $this->step('look'),
				);
			},
			10,
			2
		);

		$this->assertSame(array( 'system', 'look' ), array_keys(SetupSteps::all()));
		$this->assertSame(SetupSteps::API_VERSION, $seen);
		$this->assertSame(1, SetupSteps::API_VERSION);
		$this->assertSame('look', SetupSteps::next('system'));
	}

	public function test_optional_parts_of_a_step_may_be_left_out(): void
	{
		$short = $this->step('look');
		unset($short['id'], $short['save'], $short['enqueue']);
		add_filter('mhmrentiva_setup_steps', static fn (array $steps): array => array( 'look' => $short ));

		$step = SetupSteps::get('look');

		$this->assertSame('look', $step['id']);
		$this->assertNull($step['save']);
		$this->assertNull($step['enqueue']);
	}

	/** @dataProvider invalid_steps */
	public function test_invalid_step_is_dropped(string $id, $broken): void
	{
		$this->setExpectedIncorrectUsage('mhmrentiva_setup_steps');
		$with = is_array($broken) ? $this->step($id, $broken) : $broken;
		add_filter('mhmrentiva_setup_steps', static fn (array $steps): array => $steps + array( $id => $with ));

		$this->assertSame(self::DEFAULTS, array_keys(SetupSteps::all()));
	}

	public static function invalid_steps(): array
	{
		return array(
			'render cannot be called'      => array( 'look', array( 'render' => 'no_such_function' ) ),
			'is_complete cannot be called' => array( 'look', array( 'is_complete' => null ) ),
			'no capability'                => array( 'look', array( 'capability' => '' ) ),
			'no label'                     => array( 'look', array( 'label' => '' ) ),
			'save cannot be called'        => array( 'look', array( 'save' => 'no_such_function' ) ),
			'id is not the key'            => array( 'look', array( 'id' => 'other' ) ),
			'id never matches an address'  => array( 'My Look', array() ),
			'not an array'                 => array( 'look', 'text' ),
			// `$steps[] = ...`: PHP keeps such a key as an integer, which no link can carry.
			'added without a key'          => array( '0', array() ),
		);
	}

	public function test_empty_filter_result_falls_back_to_default_steps(): void
	{
		add_filter('mhmrentiva_setup_steps', '__return_empty_array');
		$this->assertSame(self::DEFAULTS, array_keys(SetupSteps::all()));

		remove_all_filters('mhmrentiva_setup_steps');
		add_filter('mhmrentiva_setup_steps', '__return_null');
		$this->assertSame(self::DEFAULTS, array_keys(SetupSteps::all()));
	}

	public function test_unknown_step_opens_first_step(): void
	{
		$this->assertStringContainsString('mhm-system-table', $this->page('nowhere'));
	}

	public function test_registered_step_renders_its_own_body(): void
	{
		$this->replace_steps($this->step('look', array( 'is_complete' => '__return_true' )), $this->step('site'));

		$html = $this->page('look');

		$this->assertStringContainsString('<p>body of look</p>', $html);
		$this->assertSame(3, substr_count($html, '<li'));
		$this->assertStringContainsString('Step 2 of 3: Look', $html);
		// Its own is_complete decides the tick, seen from another step.
		$this->assertMatchesRegularExpression('#class="completed">.*step=look#sU', $this->page('site'));
	}

	public function test_step_is_not_drawn_without_its_capability(): void
	{
		$this->replace_steps($this->step('look', array( 'capability' => 'do_not_allow' )));

		$this->assertStringNotContainsString('body of look', $this->page('look'));
	}

	public function test_step_assets_load_only_on_the_active_step(): void
	{
		$calls = 0;
		$this->replace_steps(
			$this->step(
				'look',
				array(
					'enqueue' => static function () use (&$calls): void {
						++$calls;
					},
				)
			)
		);

		$_GET['step'] = 'system';
		SetupWizard::enqueue_assets('mhm-rentiva_page_mhm-rentiva-setup');
		$this->assertSame(0, $calls);

		$_GET['step'] = 'look';
		SetupWizard::enqueue_assets('index.php');
		$this->assertSame(0, $calls);
		SetupWizard::enqueue_assets('mhm-rentiva_page_mhm-rentiva-setup');
		$this->assertSame(1, $calls);
	}

	public function test_system_step_links_to_next_registered_step(): void
	{
		$this->assertMatchesRegularExpression('#button-primary[^>]*step=pages">Continue to Required Pages<#', $this->system_actions(false));

		$this->replace_steps($this->step('look'));
		$this->assertMatchesRegularExpression('#button-primary[^>]*step=look">Continue<#', $this->system_actions(false));

		remove_all_filters('mhmrentiva_setup_steps');
		$this->replace_steps();
		$this->assertStringNotContainsString('button-primary', $this->system_actions(false));
	}

	public function test_system_step_is_locked_while_a_required_check_fails(): void
	{
		$html = $this->system_actions(true);

		$this->assertMatchesRegularExpression('#<button[^>]*button-primary[^>]*disabled[^>]*aria-describedby="mhm-setup-locked"#', $html);
		$this->assertStringContainsString('id="mhm-setup-locked"', $html);
		$this->assertStringNotContainsString('step=pages', $html);
		// Skipping stays possible, as today.
		$this->assertStringContainsString('mhmrentiva_setup_skip', $html);
	}

	/** The plugin's own steps lead to whichever step is registered beside them. */
	public function test_links_follow_a_step_that_is_taken_out_or_put_in(): void
	{
		$html = $this->page('pages');
		$this->assertMatchesRegularExpression('#button-secondary[^>]*step=system"#', $html);
		$this->assertMatchesRegularExpression('#button-primary[^>]*step=email">Continue to Email<#', $html);

		add_filter(
			'mhmrentiva_setup_steps',
			function (array $steps): array {
				unset($steps['email']);
				return array_slice($steps, 0, 2, true) + array( 'look' => $this->step('look') ) + $steps;
			}
		);

		$this->assertSame(array( 'system', 'pages', 'look', 'frontend', 'summary' ), array_keys(SetupSteps::all()));
		$this->assertMatchesRegularExpression('#button-primary[^>]*step=look">Continue<#', $this->page('pages'));
		$this->assertMatchesRegularExpression('#button-secondary[^>]*step=look"#', $this->page('frontend'));
		$this->assertMatchesRegularExpression('#button-secondary[^>]*step=frontend"#', $this->page('summary'));
	}

	public function test_a_save_goes_on_to_the_next_registered_step(): void
	{
		$this->assertStringContainsString('step=frontend&saved=1', $this->call('handle_save_email', 'mhmrentiva_setup_email')->getMessage());
		$this->assertStringContainsString('step=summary&saved=1', $this->call('handle_save_frontend', 'mhmrentiva_setup_frontend')->getMessage());

		add_filter(
			'mhmrentiva_setup_steps',
			static fn (array $steps): array => array_diff_key($steps, array( 'frontend' => 1, 'summary' => 1 ))
		);
		// Nothing follows: stay, so that "Settings saved." is seen.
		$this->assertStringContainsString('step=email&saved=1', $this->call('handle_save_email', 'mhmrentiva_setup_email')->getMessage());
	}

	public function test_the_lock_follows_the_checks_on_the_screen(): void
	{
		$checks = ( new \ReflectionMethod(SetupWizard::class, 'get_system_checks') )->invoke(null);
		$failed = in_array('fail', array_column($checks, 'status'), true);

		$this->assertSame($failed, SetupWizard::has_blocking_check());
		$this->assertSame($failed, str_contains($this->page('system'), 'id="mhm-setup-locked"'));
	}

	/** @dataProvider save_handlers */
	public function test_save_is_refused_when_step_is_not_registered(string $handler, string $nonce, string $step): void
	{
		$this->replace_steps($this->step('look'));

		$end = $this->call($handler, $nonce);

		$this->assertInstanceOf(\WPDieException::class, $end);
		$this->assertSame(403, $end->getCode());
		$this->assert_nothing_saved();
	}

	/** @dataProvider save_handlers */
	public function test_save_is_refused_without_step_capability(string $handler, string $nonce, string $step): void
	{
		add_filter(
			'mhmrentiva_setup_steps',
			static function (array $steps) use ($step): array {
				$steps[ $step ]['capability'] = 'do_not_allow';
				return $steps;
			}
		);

		$end = $this->call($handler, $nonce);

		$this->assertInstanceOf(\WPDieException::class, $end);
		$this->assertSame(403, $end->getCode());
		$this->assert_nothing_saved();
	}

	/** @dataProvider save_handlers */
	public function test_save_is_refused_with_another_steps_nonce(string $handler, string $nonce, string $step): void
	{
		$end = $this->call($handler, 'mhmrentiva_setup_email' === $nonce ? 'mhmrentiva_setup_frontend' : 'mhmrentiva_setup_email');

		$this->assertInstanceOf(\WPDieException::class, $end);
		$this->assertSame(403, $end->getCode());
		$this->assert_nothing_saved();
	}

	public static function save_handlers(): array
	{
		return array(
			'pages'    => array( 'handle_create_pages', 'mhmrentiva_setup_pages', 'pages' ),
			'email'    => array( 'handle_save_email', 'mhmrentiva_setup_email', 'email' ),
			'frontend' => array( 'handle_save_frontend', 'mhmrentiva_setup_frontend', 'frontend' ),
			'summary'  => array( 'handle_finish', 'mhmrentiva_setup_finish', 'summary' ),
		);
	}

	private function assert_nothing_saved(): void
	{
		$this->assertFalse(get_option('mhmrentiva_settings'));
		$this->assertFalse(get_option('mhmrentiva_setup_completed'));
		$this->assertFalse(get_option('mhmrentiva_setup_frontend_saved'));
		$this->assertSame(array(), get_posts(array( 'post_type' => 'page', 'post_status' => 'any' )));
	}

	public function test_finish_and_skip_tell_others(): void
	{
		$seen = array();
		foreach (array( 'finished', 'skipped' ) as $event) {
			add_action(
				'mhmrentiva_setup_' . $event,
				static function () use (&$seen, $event): void {
					$seen[ $event ] = get_option('mhmrentiva_setup_completed');
				}
			);
		}

		$this->assertStringStartsWith('redirected:', $this->call('handle_finish', 'mhmrentiva_setup_finish')->getMessage());
		$this->assertSame(array( 'finished' => '1' ), $seen);

		delete_option('mhmrentiva_setup_completed');
		// Skipping belongs to no step: it works whatever is registered.
		$this->replace_steps($this->step('look'));
		$this->assertStringStartsWith('redirected:', $this->call('handle_skip', 'mhmrentiva_setup_skip')->getMessage());
		$this->assertSame('1', $seen['skipped']);
	}

	public function test_activation_redirect_runs_only_on_get(): void
	{
		set_current_screen('dashboard');
		update_option('mhmrentiva_setup_redirect', '1');

		$_SERVER['REQUEST_METHOD'] = 'POST';
		SetupWizard::maybe_redirect();
		$this->assertSame('1', get_option('mhmrentiva_setup_redirect'));

		$_SERVER['REQUEST_METHOD'] = 'GET';
		try {
			SetupWizard::maybe_redirect();
			$this->fail('A GET request should be sent to the wizard.');
		} catch (\RuntimeException $e) {
			$this->assertStringContainsString('page=mhm-rentiva-setup&step=system', $e->getMessage());
		}
		$this->assertFalse(get_option('mhmrentiva_setup_redirect'));
	}
}
