<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap file.
 *
 * @package Mhm_Rentiva
 */

$_tests_dir = getenv('WP_TESTS_DIR');

if (! $_tests_dir) {
	$_tests_dir = rtrim(sys_get_temp_dir(), '/\\') . '/wordpress-tests-lib';
}

// Forward custom PHPUnit Polyfills configuration to PHPUnit bootstrap file.
$_phpunit_polyfills_path = getenv('WP_TESTS_PHPUNIT_POLYFILLS_PATH');
if (false !== $_phpunit_polyfills_path) {
	define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_phpunit_polyfills_path);
}

if (! file_exists("{$_tests_dir}/includes/functions.php")) {
	echo "Could not find {$_tests_dir}/includes/functions.php, have you run bin/install-wp-tests.sh ?" . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit(1);
}

/**
 * Detect whether PHPUnit is running in test discovery mode.
 *
 * @return bool
 */
function mhmrentiva_is_test_discovery_mode(): bool
{
	$argv = $_SERVER['argv'] ?? array();
	if (! is_array($argv)) {
		return false;
	}

	foreach ($argv as $arg) {
		if (! is_string($arg)) {
			continue;
		}

		if (str_starts_with($arg, '--list-tests')) {
			return true;
		}
	}

	return false;
}

/**
 * Resolve and override wp-tests-config with an isolated table prefix.
 *
 * This avoids noisy "table already exists / duplicate entry" messages when
 * multiple test runs share the same DB.
 */
$is_discovery_mode = mhmrentiva_is_test_discovery_mode();
$is_ci = 'true' === strtolower((string) getenv('CI'));
$isolation_flag = strtolower((string) getenv('WP_TESTS_ISOLATE_DB'));
$isolation_explicitly_enabled = in_array($isolation_flag, array('1', 'true', 'yes'), true);
$should_isolate_db = ! $is_discovery_mode && ($is_ci || $isolation_explicitly_enabled);

if ($should_isolate_db) {
	$table_prefix = getenv('WP_TESTS_TABLE_PREFIX');
	if (! is_string($table_prefix) || '' === trim($table_prefix)) {
		$run_id = getenv('MHM_TEST_RUN_ID');
		if (! is_string($run_id) || '' === trim($run_id)) {
			$run_id = substr(hash('sha256', (string) microtime(true) . '-' . (string) getmypid()), 0, 8);
		}
		$table_prefix = 'wptests_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $run_id) . '_';
	}

	$config_path = getenv('WP_TESTS_CONFIG_FILE_PATH');
	if (! is_string($config_path) || '' === trim($config_path)) {
		$config_candidates = array(
			dirname($_tests_dir) . '/wp-tests-config.php',
			dirname($_tests_dir, 2) . '/wp-tests-config.php',
			dirname($_tests_dir, 3) . '/wp-tests-config.php',
		);
		foreach ($config_candidates as $candidate) {
			if (is_readable($candidate)) {
				$config_path = $candidate;
				break;
			}
		}
	}

	if (is_string($config_path) && '' !== trim($config_path) && is_readable($config_path)) {
		$config_body = file_get_contents($config_path);
		if (is_string($config_body) && '' !== $config_body) {
			$wp_core_dir = getenv('WP_CORE_DIR');
			if (! is_string($wp_core_dir) || '' === trim($wp_core_dir)) {
				$wp_core_dir = dirname($_tests_dir, 2) . '/src';
			}
			$wp_core_dir = rtrim(str_replace('\\', '/', (string) $wp_core_dir), '/');

			$updated_body = preg_replace(
				"/define\\(\\s*'ABSPATH'\\s*,\\s*.+?\\);/m",
				"define('ABSPATH', '" . addslashes($wp_core_dir) . "/');",
				$config_body,
				1
			);

			if (! is_string($updated_body) || '' === $updated_body) {
				$updated_body = $config_body;
			}

			$updated_body = preg_replace(
				"/^\\$table_prefix\\s*=\\s*'[^']*';/m",
				"\$table_prefix = '" . addslashes($table_prefix) . "';",
				$updated_body
			);

			if (is_string($updated_body) && '' !== $updated_body) {
				$tmp_config = rtrim((string) sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'mhm-rentiva-wp-tests-config-' . md5($table_prefix) . '.php';
				file_put_contents($tmp_config, $updated_body);
				putenv('WP_TESTS_CONFIG_FILE_PATH=' . $tmp_config);
				if (! defined('WP_TESTS_CONFIG_FILE_PATH')) {
					define('WP_TESTS_CONFIG_FILE_PATH', $tmp_config);
				}
			}
		}
	}
}

// Give access to tests_add_filter() function.
require_once "{$_tests_dir}/includes/functions.php";

/**
 * A @runInSeparateProcess child turns anything on its stderr into a test error,
 * and PHPUnit's child template sends display_errors there. On PHP 8.4 a third
 * party (Elementor) prints compile-time "Implicitly marking parameter as
 * nullable is deprecated" while it loads, which failed RentalMoneyParityTest's
 * Store API route test in CI. In that child only -- the template defines
 * __phpunit_run_isolated_test() before it requires this bootstrap; the main
 * process never does -- E_DEPRECATED is left out of error_reporting, here and
 * again once wp_debug_mode() has reset it to E_ALL. The main process keeps
 * reporting deprecations, ours included.
 */
if (function_exists('__phpunit_run_isolated_test')) {
	$mhmrentiva_no_deprecations = static function (): void {
		error_reporting(error_reporting() & ~E_DEPRECATED);
	};
	$mhmrentiva_no_deprecations();
	tests_add_filter('muplugins_loaded', $mhmrentiva_no_deprecations, -10000);
	unset($mhmrentiva_no_deprecations);
}

/**
 * Test-only cryptographic seed constants for audit key generation paths.
 *
 * Defined only once WordPress has read its test config: the config written by
 * bin/install-wp-tests.sh (CI) defines AUTH_KEY and SECURE_AUTH_SALT itself, and
 * a define here first made it warn "Constant AUTH_KEY already defined". The
 * main process lived with the warning; a @runInSeparateProcess child turns any
 * output into a test error (RentalMoneyParityTest's Store API route test, PR K
 * CI). A local config without the keys still gets them, before any plugin loads.
 */
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		if (! defined('AUTH_KEY')) {
			define('AUTH_KEY', hash('sha256', 'mhm-rentiva-test-suite')); // Test-only seed, computed so it is never mistaken for a real key.
		}
		if (! defined('SECURE_AUTH_SALT')) {
			define('SECURE_AUTH_SALT', 'unit-test-secure-auth-salt');
		}
	},
	-1000
);

/**
 * R-3 (Dilim 2): the suite runs against the dev site's ABSPATH, so its uploads
 * directory is real. Pin the contact attachment root to a temp directory for
 * every test; a test that needs the default path removes this filter itself
 * (WP_UnitTestCase restores hooks after each test).
 */
tests_add_filter('mhmrentiva_contact_attachment_root', static function (): string {
	return rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/mhm-rentiva-tests-contact-root';
});

/**
 * The uploads directory, for the whole run. Core's remove_added_uploads()
 * deletes every file under the uploads basedir that was not there when the run
 * started; against the dev site's real uploads that removed photos uploaded to
 * the site while a run was going (2026-11-15). Only basedir/path move: URLs
 * stay as core computes them, so URL <-> attachment mapping and the goldens
 * are unchanged. Priority 1, so a test's own SandboxesUploads filter still wins.
 */
$mhmrentiva_uploads_sandbox = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/mhm-rentiva-tests-uploads';
tests_add_filter(
	'upload_dir',
	static function (array $dir) use ($mhmrentiva_uploads_sandbox): array {
		$real_root = rtrim(str_replace('\\', '/', WP_CONTENT_DIR), '/') . '/uploads';
		$basedir   = str_replace('\\', '/', (string) $dir['basedir']);
		// Keep a multisite site's "/sites/N" under the sandbox. A custom root
		// (UPLOADS, ms-files' blogs.dir/N/files) gets a directory of its own,
		// named from that root (48-bit hash), so two sites do not share one.
		$tail           = str_starts_with($basedir, $real_root)
			? substr($basedir, strlen($real_root))
			: '/root-' . substr(md5($basedir), 0, 12);
		$dir['basedir'] = $mhmrentiva_uploads_sandbox . $tail;
		$dir['path']    = $dir['basedir'] . $dir['subdir'];
		return $dir;
	},
	1
);

/**
 * Allow activation hook dependency guard bypass in test runtime only.
 *
 * This keeps production dependency checks intact while permitting
 * deterministic plugin lifecycle activation tests in CI.
 */
tests_add_filter('muplugins_loaded', static function () {
	add_filter('mhmrentiva_skip_dependency_check', '__return_true', 1);
}, 1);

/**
 * Suppress WP auto-update checks during tests.
 *
 * wp_version_check() and wp_maybe_auto_update() fire via admin_init during
 * WP_Ajax_UnitTestCase::_handleAjax(). In a Docker environment without
 * internet access, the HTTP request fails and WP calls trigger_error(); the
 * warning text lands in the output, inside the JSON an AJAX test decodes,
 * causing non-deterministic failures in AJAX tests.
 *
 * Returning a "recently checked" transient object triggers wp_version_check()'s
 * built-in early-return guard (timeout not yet expired) so no HTTP request
 * or trigger_error() is ever issued.
 */
tests_add_filter('muplugins_loaded', static function () {
	$fresh = static function () {
		$obj               = new \stdClass();
		$obj->last_checked = time();
		$obj->updates      = array();
		// wp_version_check() discards a transient whose version_checked is not
		// the running version, so without this the guard above never held.
		$obj->version_checked = wp_get_wp_version();
		return $obj;
	};
	add_filter('pre_site_transient_update_core',    $fresh, 1);
	add_filter('pre_site_transient_update_plugins', $fresh, 1);
	add_filter('pre_site_transient_update_themes',  $fresh, 1);

	// Backstop for the paths the transient does not cover (cron, load-* hooks,
	// a forced check): answer every api.wordpress.org request locally with an
	// empty 200 whose body carries every key the core, plugin, theme and
	// translation parsers read, so no check reaches the network or warns.
	add_filter(
		'pre_http_request',
		static function ($preempt, $args, $url) {
			if (false !== $preempt || 'api.wordpress.org' !== wp_parse_url((string) $url, PHP_URL_HOST)) {
				return $preempt;
			}

			return array(
				'headers'  => array( 'x-mhmrentiva-test' => 'mhmrentiva-test-offline' ),
				'body'     => '{"offers":[],"translations":[],"plugins":{},"themes":{},"no_update":{}}',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		},
		1,
		3
	);
}, 5);

/**
 * Locate WooCommerce, or return null when it is genuinely absent.
 *
 * Two environments, one shape. Locally WP_TESTS_DIR's config points ABSPATH at
 * the dev site's core tree, so WooCommerce is already on disk beside this
 * plugin. In CI, install-wp-tests.sh builds a clean tree at /tmp/wordpress and
 * the workflow downloads WooCommerce into its plugins directory. Both end up at
 * ABSPATH/wp-content/plugins/woocommerce, so one lookup covers both; WC_PLUGIN_DIR
 * stays available as an override for a layout neither anticipates.
 *
 * @return string|null Absolute path to woocommerce.php, or null.
 */
function mhmrentiva_locate_woocommerce(): ?string
{
	$candidates = array();

	$override = getenv('WC_PLUGIN_DIR');
	if (is_string($override) && '' !== trim($override)) {
		$candidates[] = rtrim($override, '/') . '/woocommerce.php';
	}

	// Sibling of the plugin under test.
	$candidates[] = dirname(__DIR__, 2) . '/woocommerce/woocommerce.php';

	if (defined('ABSPATH')) {
		$candidates[] = rtrim((string) ABSPATH, '/') . '/wp-content/plugins/woocommerce/woocommerce.php';
	}

	foreach ($candidates as $candidate) {
		if (is_readable($candidate)) {
			return $candidate;
		}
	}

	return null;
}

/**
 * Load WooCommerce ahead of the plugin under test.
 *
 * Priority 5, so mhm-rentiva (priority 10) sees the same world it sees in
 * production: 26 of its source files branch on WooCommerce being present, and a
 * suite that loads them without it measures the absent branch every time.
 *
 * Deliberately silent when WooCommerce is missing rather than fatal: the suite
 * still has to run for someone checking out this repo without a WooCommerce
 * checkout beside it. WooCommerceTestEnvironmentTest is what turns that silence
 * into a visible failure, so the absence is reported once, by name, instead of
 * as five skipped files nobody reads.
 */
tests_add_filter('muplugins_loaded', static function () {
	$woocommerce = mhmrentiva_locate_woocommerce();

	if (null === $woocommerce) {
		return;
	}

	require_once $woocommerce;
}, 5);

/**
 * Locate Elementor, or return null when it is genuinely absent.
 *
 * Same two environments and same lookup as mhmrentiva_locate_woocommerce():
 * locally ABSPATH is the dev site's tree with Elementor beside this plugin; in
 * CI the workflow downloads the pinned zip into /tmp/wordpress. ELEMENTOR_PLUGIN_DIR
 * stays available as an override for a layout neither anticipates.
 *
 * @return string|null Absolute path to elementor.php, or null.
 */
function mhmrentiva_locate_elementor(): ?string
{
	$candidates = array();

	$override = getenv('ELEMENTOR_PLUGIN_DIR');
	if (is_string($override) && '' !== trim($override)) {
		$candidates[] = rtrim($override, '/') . '/elementor.php';
	}

	// Sibling of the plugin under test.
	$candidates[] = dirname(__DIR__, 2) . '/elementor/elementor.php';

	if (defined('ABSPATH')) {
		$candidates[] = rtrim((string) ABSPATH, '/') . '/wp-content/plugins/elementor/elementor.php';
	}

	foreach ($candidates as $candidate) {
		if (is_readable($candidate)) {
			return $candidate;
		}
	}

	return null;
}

/**
 * Load Elementor ahead of the plugin under test.
 *
 * Priority 5, like WooCommerce: mhm-rentiva (priority 10) then registers its
 * widgets against a real Elementor, as in production. Silent when Elementor is
 * missing; ElementorTestEnvironmentTest turns that silence into one named
 * failure instead of tests that skip unnoticed.
 */
tests_add_filter('muplugins_loaded', static function () {
	$elementor = mhmrentiva_locate_elementor();

	if (null === $elementor) {
		return;
	}

	require_once $elementor;
}, 5);

/**
 * Install WooCommerce's schema into the test database.
 *
 * Loading the plugin is not installing it. Without this, the first test to
 * touch an order fails on a missing table rather than on its own assertion --
 * and HPOS in particular keeps orders in tables that only WC_Install creates.
 *
 * setup_theme runs after plugins are loaded and before the first test case, and
 * it is where WooCommerce's own suite installs itself.
 */
tests_add_filter('setup_theme', static function () {
	if (! class_exists('WC_Install')) {
		return;
	}

	// The dev site runs HPOS (measured 2026-08-18), and a suite in the other
	// storage mode would prove nothing about the code paths WooCommerceBridge
	// takes in production.
	//
	// This one update_option is both the switch and the installer. It is the
	// option the feature declares as its own `option_key`
	// (CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION),
	// so it is what OrderUtil::custom_orders_table_usage_is_enabled() reads;
	// and changing its value fires the controller's `pre_update_option`
	// handler, which creates the order tables. WC_Install::install() below does
	// NOT create them at this point -- at setup_theme its HPOS branch evaluates
	// false, because `woocommerce_init` has not fired yet. Verified against
	// WooCommerce 11.0.1 source, 2026-08-18.
	//
	// A sibling `woocommerce_feature_custom_order_tables_enabled` was set here
	// at first. Nothing in WooCommerce 11.0.1 reads it -- the generic
	// `woocommerce_feature_{slug}_enabled` name only applies to features that
	// declare no option_key -- so it was removed rather than left in the test
	// database looking native.
	update_option('woocommerce_custom_orders_table_enabled', 'yes');

	// The attribute lookup regenerator answers `woocommerce_installed` by
	// scheduling an Action Scheduler job when products exist and its table is
	// empty. Action Scheduler starts on `init`, after this hook, so that
	// schedule raises a _doing_it_wrong notice. Products do exist in a
	// @runInSeparateProcess child on the WordPress trunk test library: it no
	// longer reinstalls WordPress there, so rows earlier tests committed stay.
	// No test reads the attribute lookup table.
	$mhmrentiva_lookup = '\Automattic\WooCommerce\Internal\ProductAttributesLookup\DataRegenerator';
	if (class_exists($mhmrentiva_lookup) && function_exists('wc_get_container')) {
		remove_action('woocommerce_installed', array( wc_get_container()->get($mhmrentiva_lookup), 'run_woocommerce_installed_callback' ));
	}

	\WC_Install::install();

	// Capabilities are registered during install; WP caches roles before that.
	$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	wp_roles();

	// Reset WooCommerce's mutable tables.
	//
	// WP_UnitTestCase wraps each test in a transaction and rolls it back, but
	// this plugin's own lock helper issues START TRANSACTION mid-test
	// (Locker.php:25 and :87, CancellationHandler.php:101). MySQL has no nested
	// transactions, so that implicitly COMMITs the framework's transaction and
	// everything written before the lock becomes permanent. The teardown then
	// deletes inside a NEW transaction, which does get rolled back -- so the
	// inserts survive and the cleanup does not.
	//
	// Core tables hide this because the WP installer recreates them each run.
	// WooCommerce's do not, and they accumulated: measured 18 orders, 34 order
	// items and 7 tax rates before this reset existed, while wptests_posts sat
	// at 0. Recycled post ids then met surviving rows -- a fresh order id 12
	// inherited a previous run's line items, and RemainingPaymentTaxTest read a
	// subtotal that grew every run (7953.75 expected; 15907.5, then 16707.5,
	// then 24661.25 observed).
	$mutable = array(
		'wc_orders',
		'wc_orders_meta',
		'wc_order_addresses',
		'wc_order_operational_data',
		'wc_order_stats',
		'wc_order_product_lookup',
		'wc_order_tax_lookup',
		'wc_order_coupon_lookup',
		'wc_product_meta_lookup',
		'wc_reserved_stock',
		'woocommerce_order_items',
		'woocommerce_order_itemmeta',
		'woocommerce_tax_rates',
		'woocommerce_tax_rate_locations',
		'woocommerce_sessions',
	);

	global $wpdb;

	foreach ($mutable as $suffix) {
		$table = $wpdb->prefix . $suffix;

		// Only truncate what this install actually created; the set differs
		// between WooCommerce versions and a missing table is not an error here.
		$exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

		if ($exists === $table) {
			$wpdb->query("TRUNCATE TABLE `{$table}`"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}
});

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin()
{
	require dirname(dirname(__FILE__)) . '/mhm-rentiva.php';
}

tests_add_filter('muplugins_loaded', '_manually_load_plugin');

/**
 * Pin LicenseServerPublicKey::resource() to the test fixture public PEM.
 *
 * The embedded LicenseServerPublicKey::PEM constant ships the production
 * public key (swapped in at release time). The fixture-bound suite signs
 * test tokens with the paired fixture PRIVATE key — those signatures only
 * verify against the fixture PUBLIC key. Without this override, the Mode
 * → FeatureTokenVerifier → openssl_verify chain would reject every
 * fixture-signed token after the production swap.
 *
 * Priority 12 runs after _manually_load_plugin (priority 10) so the
 * autoloader has the LicenseServerPublicKey class registered.
 */
tests_add_filter('muplugins_loaded', static function () {
	if (! class_exists(\MHMRentiva\Admin\Licensing\LicenseServerPublicKey::class)) {
		return;
	}

	$fixturePath = __DIR__ . '/fixtures/test-rsa-public.pem';
	if (! is_readable($fixturePath)) {
		return;
	}

	\MHMRentiva\Admin\Licensing\LicenseServerPublicKey::injectForTesting(
		(string) file_get_contents($fixturePath)
	);
}, 12);

/**
 * Force valid Tenant ID for all tests to satisfy v1.9 Orchestration requirements.
 */
tests_add_filter('muplugins_loaded', function () {
	add_filter('mhmrentiva_filter_tenant_id', function () {
		return 1;
	}, 1);
}, 11);

/**
 * Run plugin installation (DB table creation) after plugin is loaded.
 *
 * Priority 20 ensures this runs after _manually_load_plugin (priority 10),
 * so DatabaseMigrator class is available. This replicates the activation hook
 * behaviour so the test DB matches the production activation surface exactly.
 */
tests_add_filter('muplugins_loaded', function () {
	if (! class_exists(\MHMRentiva\Admin\Core\Utilities\DatabaseMigrator::class)) {
		return;
	}

	\MHMRentiva\Admin\Core\Utilities\DatabaseMigrator::run_migrations();

	// The 4.11.0 pricing step reads settings (SettingsCore::get), which memoizes
	// the defaults map. Here that happens on muplugins_loaded, before
	// WooCommerce has loaded -- earlier than production's plugins_loaded run --
	// so a frozen map would carry WooCommerce-less defaults (currency) into
	// every test. Drop it; the first real read rebuilds it.
	if (class_exists(\MHMRentiva\Admin\Settings\Core\SettingsCore::class)) {
		$defaults_cache = new \ReflectionProperty(\MHMRentiva\Admin\Settings\Core\SettingsCore::class, 'defaults_cache');
		$defaults_cache->setAccessible(true);
		$defaults_cache->setValue(null, null);
	}

	// The 4.11.0 step also migrated the pricing calendar. Tests start from the
	// 6.6.2 baseline instead -- not migrated, the engine reading the legacy
	// settings through the adapter -- so a test that writes legacy pricing
	// settings is priced by them. A test that needs a migrated site says so
	// (PricingCalendarFixture::set(), or PricingCalendarMigration::run()).
	if (class_exists(\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::class)) {
		delete_option(\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::OPTION);
		delete_option(\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::FLAG);
		delete_option(\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::WELCOME_OPTION);
		delete_option(\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::TZ_NOTICE);
		\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::forget();
		\MHMRentiva\Admin\Booking\Pricing\PricingCalendar::reset_request_state();
		\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::reset_request_state();

		// The whole suite is one PHP process, while the pricing calendar is
		// resolved once per request. Drop that copy when a transaction starts
		// or is rolled back: the test case's own (WP_UnitTestCase_Base::
		// start_transaction() sends 'START TRANSACTION;' -- with the semicolon
		// -- and tear_down() 'ROLLBACK'), and the plugin's lock helpers'.
		//
		// Nothing drops it when the legacy settings change: production does
		// not either (PricingCalendarSettingsWriteTest pins that), so a test
		// states the calendar it prices against (PricingCalendarFixture) and a
		// test that changes the legacy settings mid-test forgets the store
		// itself, as the settings save must (K3 PR 3).
		//
		// A test is also a new request for the cart and checkout flags
		// WooCommerceBridge keeps per request: those are reset only when a
		// test begins (the test case's start_transaction()), never on a
		// plugin lock mid-test -- production keeps them across its locks.
		//
		// And every test starts from the not-migrated baseline above. A test
		// that writes the calendar (PricingCalendarFixture::set()) and then
		// takes a plugin lock has its write committed by the lock's START
		// TRANSACTION (see the WooCommerce table reset above); the rollback
		// cannot undo it, and the next test would price a stranger's
		// calendar. These rows are deleted before the test's transaction
		// begins, so the deletion is committed with it.
		$mhmrentiva_pricing_options = array(
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::OPTION,
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::FLAG,
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::WELCOME_OPTION,
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::TZ_NOTICE,
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendar::MISSING_NOTICE,
		);
		$mhmrentiva_pricing_baseline = static function () use ($mhmrentiva_pricing_options): void {
			global $wpdb;
			$placeholders = implode(', ', array_fill(0, count($mhmrentiva_pricing_options), '%s'));
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test harness: one statement, caches dropped below.
			$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $mhmrentiva_pricing_options));
			foreach ($mhmrentiva_pricing_options as $name) {
				wp_cache_delete($name, 'options');
			}
			wp_cache_delete('alloptions', 'options');
			wp_cache_delete('notoptions', 'options');
		};
		$mhmrentiva_forget_pricing = static function (): void {
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore::forget();
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendar::reset_request_state();
			\MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration::reset_request_state();
		};
		add_filter(
			'query',
			static function ($query) use ($mhmrentiva_forget_pricing, $mhmrentiva_pricing_baseline) {
				if (! is_string($query)) {
					return $query;
				}
				$statement = rtrim(strtoupper(trim($query)), "; \t\n\r");
				if (! in_array($statement, array( 'START TRANSACTION', 'ROLLBACK' ), true)) {
					return $query;
				}
				$mhmrentiva_forget_pricing();

				if ('START TRANSACTION' === $statement) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Test harness: tells the test case's own transaction from a plugin lock.
					foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
						if ('start_transaction' === ( $frame['function'] ?? '' ) && is_a($frame['class'] ?? '', 'WP_UnitTestCase_Base', true)) {
							$mhmrentiva_pricing_baseline();
							$mhmrentiva_forget_pricing();
							\MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge::reset_request_state();
							break;
						}
					}
				}
				return $query;
			}
		);
	}

	$critical_tables = array(
		'payment_log',
		'sessions',
		'ratings',
		'queue',
		'message_logs',
	);

	foreach ($critical_tables as $table) {
		\MHMRentiva\Admin\Core\Utilities\DatabaseMigrator::create_table($table);
	}

}, 20);

/**
 * Autoload shared test support classes.
 *
 * PHPUnit only loads files matching the suite's `*Test.php` suffix, so traits
 * and helpers under tests/Support/ are invisible to it. This plugin has no
 * composer autoload map, so rather than adding one (and a composer dump
 * requirement for anyone running the suite) the support namespace gets its own
 * small loader, scoped so it can never resolve a production class.
 */
spl_autoload_register(static function (string $class): void {
	$separator = chr(92);
	$prefix    = 'MHMRentiva' . $separator . 'Tests' . $separator . 'Support' . $separator;

	if (! str_starts_with($class, $prefix)) {
		return;
	}

	$relative = str_replace($separator, '/', substr($class, strlen($prefix)));
	$path     = __DIR__ . '/Support/' . $relative . '.php';

	if (is_readable($path)) {
		require_once $path;
	}
});

// Start up the WP testing environment.
require "{$_tests_dir}/includes/bootstrap.php";

/**
 * R-3 hard stop: a canary test cannot abort the suite, so measure here.
 */
$mhmrentiva_contact_root = wp_normalize_path((string) apply_filters('mhmrentiva_contact_attachment_root', ''));
if (! str_starts_with($mhmrentiva_contact_root, wp_normalize_path(sys_get_temp_dir()) . '/')) {
	fwrite(STDERR, "mhm-rentiva tests: the contact attachment root is not sandboxed; refusing to run against real uploads.\n");
	exit(1);
}
unset($mhmrentiva_contact_root);

/**
 * Same hard stop for the uploads basedir: never run against real uploads.
 */
$mhmrentiva_uploads_basedir = wp_normalize_path((string) wp_upload_dir(null, false)['basedir']);
if (! str_starts_with($mhmrentiva_uploads_basedir, wp_normalize_path(sys_get_temp_dir()) . '/')) {
	fwrite(STDERR, "mhm-rentiva tests: the uploads directory is not sandboxed; refusing to run against real uploads.\n");
	exit(1);
}
unset($mhmrentiva_uploads_basedir, $mhmrentiva_uploads_sandbox);
