<?php
declare(strict_types=1);

namespace MHMRentiva\Tests\Admin\Booking\Helpers;

use PHPUnit\Framework\TestCase;

/**
 * Every listener a cancellation runs, counted and classified.
 *
 * CancellationHandler::cancel_booking() fires
 * `mhmrentiva_booking_status_changed` inside its transaction and
 * `mhmrentiva_booking_cancelled` after the commit. While that transaction is
 * open the vehicle and booking locks (Locker) are refused: opening theirs
 * would commit the cancellation half-way. A listener that needs one of those
 * locks during a cancellation would therefore stop working, silently.
 *
 * The list below is every `add_action` on the two hooks in the free plugin
 * and, when its tree sits beside this one, in the add-on. For each: does it
 * ask for a Locker lock, and does it write booking meta. Both columns were
 * read by hand through each listener's calls; the Locker column is also
 * checked against the listener's own source here. A new listener fails this
 * test until it is read and added.
 *
 * Begins from the registrations (`add_action` with a literal hook name): a
 * listener registered under a computed hook name is not seen.
 */
final class CancelListenerCensusTest extends TestCase
{
	private const HOOKS = array( 'mhmrentiva_booking_status_changed', 'mhmrentiva_booking_cancelled' );

	/**
	 * hook > Class::method => [ asks for a Locker lock, writes booking meta ].
	 *
	 * @var array<string, array{0: bool, 1: bool}>
	 */
	private const LITE = array(
		// Vehicle cache generation only.
		'mhmrentiva_booking_status_changed > Hooks::invalidate_availability_cache'      => array( false, false ),
		// On cancel: the availability cache again; its other branches fire actions for other statuses.
		'mhmrentiva_booking_status_changed > Hooks::handle_status_automation'           => array( false, false ),
		'mhmrentiva_booking_status_changed > Hooks::invalidate_occupancy_map'           => array( false, false ),
		'mhmrentiva_booking_status_changed > Hooks::invalidate_customer_figures'        => array( false, false ),
		// Appends to _mhmrentiva_booking_history.
		'mhmrentiva_booking_status_changed > BookingMeta::auto_add_status_change_note'  => array( false, true ),
		// Writes the retention lock's start and date (booking meta, no lock).
		'mhmrentiva_booking_status_changed > LegalLock::refresh'                        => array( false, true ),
		// E-mails.
		'mhmrentiva_booking_status_changed > BookingNotifications::on_status_changed'   => array( false, false ),
		// On cancel: cancels the booking's unpaid checkout order; that order's
		// status handler may clear _mhmrentiva_remaining_order_id. Its
		// lock-taking branches run on paid and on-hold orders only.
		'mhmrentiva_booking_status_changed > WooCommerceBridge::sync_completed_to_wc'   => array( false, true ),
		// Pay at pickup: deletes the hashed address of an answered request (no lock).
		'mhmrentiva_booking_status_changed > RequestLimit::forget_address'              => array( false, true ),
		// Pay at pickup: completes the order whose last rental this was, waiting until no lock or transaction is open.
		'mhmrentiva_booking_status_changed > RequestOrder::on_status_changed'           => array( false, false ),
		'mhmrentiva_booking_status_changed > DashboardPage::clear_dashboard_cache'      => array( false, false ),
		'mhmrentiva_booking_status_changed > MetricCacheManager::on_booking_status_changed' => array( false, false ),
		'mhmrentiva_booking_status_changed > VerifiedReviewHelper::on_booking_status_changed' => array( false, false ),
	);

	/** @var array<string, array{0: bool, 1: bool}> */
	private const PRO = array(
		// E-mail to the vendor.
		'mhmrentiva_booking_status_changed > VendorNotifications::on_booking_status_changed' => array( false, false ),
		// A transient.
		'mhmrentiva_booking_status_changed > OverlapWatch::invalidate'                  => array( false, false ),
		// Clears the swap record key and adds a history note. SwapService asks
		// for a vehicle lock elsewhere (assigning a vehicle), not here.
		'mhmrentiva_booking_status_changed > SwapService::withdraw_on_cancel'           => array( false, true ),
		'mhmrentiva_booking_status_changed > VendorProfileCacheInvalidator::invalidate_for_booking' => array( false, false ),
		// After the commit, outside the transaction: blocks dates on the vehicle.
		'mhmrentiva_booking_cancelled > VendorCancellationDateBlocker::maybe_block_dates' => array( false, false ),
	);

	private static function lite_src(): string
	{
		return dirname(__DIR__, 4) . '/src';
	}

	private static function pro_src(): string
	{
		return dirname(__DIR__, 5) . '/mhm-rentiva-pro/src';
	}

	/**
	 * Every registration on the two hooks under $dir.
	 *
	 * @return array<string, array{file: string, class: string, method: string}>
	 */
	private static function registrations(string $dir): array
	{
		$found    = array();
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		$hooks    = implode('|', array_map('preg_quote', self::HOOKS));

		foreach ($iterator as $file) {
			if ('php' !== $file->getExtension()) {
				continue;
			}
			$source = (string) file_get_contents($file->getPathname());
			if (! preg_match_all('/add_action\(\s*[\'"](' . $hooks . ')[\'"]\s*,\s*(?:array\(|\[)\s*([\\\\\w]+)::class\s*,\s*[\'"](\w+)[\'"]/s', $source, $matches, PREG_SET_ORDER)) {
				// A registration this pattern cannot read must not pass as none.
				self::assertSame(
					0,
					preg_match('/add_action\(\s*[\'"](' . $hooks . ')[\'"]/', $source),
					$file->getPathname() . ' registers on a cancellation hook in a form this census cannot read.'
				);
				continue;
			}
			self::assertSame(
				count($matches),
				preg_match_all('/add_action\(\s*[\'"](' . $hooks . ')[\'"]/', $source),
				$file->getPathname() . ' registers on a cancellation hook in a form this census cannot read.'
			);

			foreach ($matches as $match) {
				$class = $match[2];
				$path  = $file->getPathname();
				if ('self' === $class || 'static' === $class) {
					$class = $file->getBasename('.php');
				} else {
					$class = (string) substr('\\' . $class, (int) strrpos('\\' . $class, '\\') + 1);
					$other = self::file_of($dir, $class);
					$path  = '' !== $other ? $other : $path;
				}
				$found[ $match[1] . ' > ' . $class . '::' . $match[3] ] = array(
					'file'   => $path,
					'class'  => $class,
					'method' => $match[3],
				);
			}
		}
		ksort($found);

		return $found;
	}

	private static function file_of(string $dir, string $class): string
	{
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file) {
			if ($file->getBasename() === $class . '.php') {
				return $file->getPathname();
			}
		}

		return '';
	}

	/** The source of one method, signature to closing brace. */
	private static function method_source(string $file, string $method): string
	{
		$source = (string) file_get_contents($file);
		if (! preg_match('/function\s+' . preg_quote($method, '/') . '\s*\(/', $source, $m, PREG_OFFSET_CAPTURE)) {
			return '';
		}
		$start = (int) $m[0][1];
		$open  = strpos($source, '{', $start);
		if (false === $open) {
			return '';
		}
		$depth  = 0;
		$length = strlen($source);
		for ($i = $open; $i < $length; $i++) {
			if ('{' === $source[ $i ]) {
				++$depth;
			} elseif ('}' === $source[ $i ]) {
				--$depth;
				if (0 === $depth) {
					return substr($source, $start, $i - $start + 1);
				}
			}
		}

		return '';
	}

	/**
	 * @param array<string, array{0: bool, 1: bool}> $expected
	 */
	private function assert_census(string $dir, array $expected): void
	{
		$found = self::registrations($dir);
		$names = array_keys($expected);
		sort($names);

		$this->assertSame(
			$names,
			array_keys($found),
			'A listener on a cancellation hook was added or removed. Read what it does during a cancellation (does it ask for a Locker lock? does it write booking meta?) and update the list.'
		);

		foreach ($found as $key => $listener) {
			$body = self::method_source($listener['file'], $listener['method']);
			$this->assertNotSame('', $body, $key . ': the listener\'s source was not found.');
			$this->assertSame(
				$expected[ $key ][0],
				1 === preg_match('/Locker::with(Booking)?Lock\s*\(/', $body),
				$key . ': a listener that asks for a vehicle or booking lock is refused while a cancellation\'s transaction is open.'
			);
		}
	}

	public function test_every_lite_listener_on_the_cancellation_hooks_is_classified(): void
	{
		$this->assert_census(self::lite_src(), self::LITE);
	}

	public function test_every_pro_listener_on_the_cancellation_hooks_is_classified(): void
	{
		if (! is_dir(self::pro_src())) {
			$this->markTestSkipped('The add-on\'s tree is not beside this one (it never is on the free plugin\'s CI); its half of the census runs where both are checked out.');
		}

		$this->assert_census(self::pro_src(), self::PRO);
	}

	public function test_no_listener_inside_the_transaction_asks_for_a_locker_lock(): void
	{
		foreach (array_merge(self::LITE, self::PRO) as $key => $flags) {
			if (0 === strpos($key, 'mhmrentiva_booking_status_changed')) {
				$this->assertFalse($flags[0], $key . ' needs a lock it cannot have during a cancellation.');
			}
		}
	}
}
