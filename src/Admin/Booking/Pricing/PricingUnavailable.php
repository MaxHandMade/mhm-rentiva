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
 * the entry point that catches calls report(): an `error_log` line once per
 * entry point and request, a plugin-log post at most once per entry point
 * per 15 minutes.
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

	/** Transient prefix of the plugin-log throttle, one per entry point. */
	public const LOG_THROTTLE_PREFIX = 'mhmrentiva_pricing_unavailable_logged_';

	/** How long one entry point writes no further plugin-log post. */
	public const LOG_THROTTLE_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Record that an entry point stopped on this error: counted every time;
	 * one `error_log` line per entry point and request; one plugin-log post
	 * per entry point per LOG_THROTTLE_TTL. The post is a database write, and
	 * a broken calendar stays broken (and the HTML cache bypassed) until
	 * someone fixes it, so an uncapped post would be written on every
	 * catalogue view. Never throws.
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

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A read error must leave a trace on every request (spec §2); the plugin-log post below is throttled.
		error_log('MHM Rentiva: pricing calendar could not be read: ' . wp_json_encode($context));

		try {
			if (! self::claim_log_slot($entry)) {
				return;
			}

			if (class_exists(\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::class)) {
				\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::error(
					'Pricing calendar could not be read; no price was given',
					$context,
					\MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger::CATEGORY_BOOKING
				);
			}
		} catch (\Throwable $e) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The plugin logger failed; the line above already holds the error.
			error_log('MHM Rentiva: pricing calendar log post failed: ' . get_class($e));
		}
	}

	/**
	 * The plugin-log throttle: true for the first caller with this key, then
	 * false for LOG_THROTTLE_TTL. PricingCalendarMigration shares it.
	 */
	public static function claim_log_slot(string $key): bool
	{
		$throttle = self::LOG_THROTTLE_PREFIX . sanitize_key($key);
		if (false !== get_transient($throttle)) {
			return false;
		}
		set_transient($throttle, '1', self::LOG_THROTTLE_TTL);

		return true;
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
