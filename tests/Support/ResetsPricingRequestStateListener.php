<?php

declare(strict_types=1);

namespace MHMRentiva\Tests\Support;

use MHMRentiva\Admin\Booking\Pricing\PricingCalendar;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarMigration;
use MHMRentiva\Admin\Booking\Pricing\PricingCalendarStore;
use MHMRentiva\Admin\Payment\Core\PaymentState;
use MHMRentiva\Admin\Payment\WooCommerce\WooCommerceBridge;
use PHPUnit\Framework\Test;
use PHPUnit\Framework\TestListener;
use PHPUnit\Framework\TestListenerDefaultImplementation;

/**
 * Every test starts as a new request on a not-migrated site (registered in
 * phpunit.xml and tests/phpunit/multisite.xml).
 *
 * - The pricing rows are deleted: calendar, migration flag, and the one-shot
 *   notices. A test that writes the calendar (PricingCalendarFixture::set())
 *   and then takes a plugin lock has its write committed by the lock's
 *   START TRANSACTION (MySQL has no nested transactions; see the WooCommerce
 *   table reset in tests/bootstrap.php). The test's rollback cannot undo it,
 *   and the next test would price a stranger's calendar. startTest() runs
 *   before set_up(), outside the test case's transaction; the deletion is
 *   committed at once.
 * - The request copies are dropped: the resolved calendar, the migration's
 *   once-per-request attempt, and WooCommerceBridge's cart and checkout
 *   flags. Production keeps those for one request; the suite is one process.
 * - PaymentState::forBookingCached() hooks its flush once per request. The test
 *   case takes the hooks away after the test that asked first, so the next one
 *   to ask has to hook them again.
 */
final class ResetsPricingRequestStateListener implements TestListener
{
	use TestListenerDefaultImplementation;

	public function startTest(Test $test): void
	{
		if (class_exists(PricingCalendarStore::class)) {
			self::restore_not_migrated_baseline();
			PricingCalendarStore::forget();
			PricingCalendar::reset_request_state();
			PricingCalendarMigration::reset_request_state();
		}
		if (class_exists(WooCommerceBridge::class)) {
			WooCommerceBridge::reset_request_state();
		}
		if (class_exists(PaymentState::class)) {
			PaymentState::flushCache();
			( new \ReflectionProperty(PaymentState::class, 'cache_hooks') )->setValue(null, false);
		}
	}

	private static function restore_not_migrated_baseline(): void
	{
		global $wpdb;

		$names = array(
			PricingCalendarStore::OPTION,
			PricingCalendarStore::FLAG,
			PricingCalendarMigration::WELCOME_OPTION,
			PricingCalendarMigration::TZ_NOTICE,
			PricingCalendar::MISSING_NOTICE,
		);

		$placeholders = implode(', ', array_fill(0, count($names), '%s'));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test harness: one statement, caches dropped below.
		$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $names));
		// Commit it now. The session runs with autocommit off between tests,
		// and a test that runs in a separate process sends no START
		// TRANSACTION here: the open DELETE then held its locks while the
		// child's WordPress installer waited on that table -- the suite hung.
		$wpdb->query('COMMIT');

		foreach ($names as $name) {
			wp_cache_delete($name, 'options');
		}
		wp_cache_delete('alloptions', 'options');
		wp_cache_delete('notoptions', 'options');
	}
}
