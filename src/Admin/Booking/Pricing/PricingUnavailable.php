<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Pricing;

if (! defined('ABSPATH')) {
	exit;
}

/**
 * The pricing calendar cannot be read: a database error ('read') or a stored
 * value that does not decode to the calendar shape ('corrupt').
 *
 * Pricing never falls back to defaults on this: a quote stops, the entry
 * point shows customer_message() (admin_message() on an admin screen) and
 * creates no cart line, booking or order (spec §2). The store does not log;
 * the entry point that catches calls report(), which logs once per entry
 * point and request.
 */
final class PricingUnavailable extends \RuntimeException {

	/**
	 * Entry points already logged in this request.
	 *
	 * @var array<string, true>
	 */
	private static array $logged = array();

	/** How many times an entry point caught a read error in this request. */
	private static int $reported = 0;

	/**
	 * What a customer is told when a price cannot be calculated.
	 */
	public static function customer_message(): string
	{
		return __('Prices cannot be calculated right now. Please try again.', 'mhm-rentiva');
	}

	/**
	 * What an operator is told when an admin screen cannot price a rental.
	 */
	public static function admin_message(): string
	{
		return __('The pricing calendar cannot be read, so no price could be calculated and nothing was saved. Please try again.', 'mhm-rentiva');
	}

	/**
	 * Record that an entry point stopped on this error: counted every time,
	 * logged once per entry point and request. Never throws.
	 *
	 * @param string               $entry   Entry point name (e.g. 'booking_form_quote').
	 * @param array<string, mixed> $context Vehicle, booking, path ...
	 */
	public function report(string $entry, array $context = array()): void
	{
		++self::$reported;
		if (isset(self::$logged[ $entry ])) {
			return;
		}
		self::$logged[ $entry ] = true;

		$context = array(
			'entry'  => $entry,
			'reason' => $this->getMessage(),
		) + $context;

		try {
			if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)
				&& \MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
					'Pricing calendar could not be read; no price was given',
					$context,
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_BOOKING
				) > 0
			) {
				return;
			}
		} catch (\Throwable $e) {
			$context['logger'] = get_class($e);
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin logger skipped or failed: the read error must still leave a trace (spec §2).
		error_log('MHM Rentiva: pricing calendar could not be read: ' . wp_json_encode($context));
	}

	/**
	 * How many times an entry point stopped on a read error in this request.
	 * A render compares it before and after to keep an unpriced page out of
	 * the HTML cache.
	 */
	public static function reported_count(): int
	{
		return self::$reported;
	}

	/**
	 * The entry points logged in this request, in order.
	 *
	 * @internal For tests.
	 * @return list<string>
	 */
	public static function logged_entries(): array
	{
		return array_keys(self::$logged);
	}

	/**
	 * @internal For tests, which run many "requests" in one PHP process.
	 */
	public static function reset_request_state(): void
	{
		self::$logged   = array();
		self::$reported = 0;
	}
}
