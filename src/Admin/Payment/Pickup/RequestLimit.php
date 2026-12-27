<?php
/**
 * Pay at pickup: a brake on requests nobody has answered yet.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Payment\Pickup;

if (! defined('ABSPATH')) {
	exit;
}

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Core\SecurityHelper;
use MHMRentiva\Admin\PostTypes\Logs\AdvancedLogger;

/**
 * A request costs nothing to send and holds its vehicle's dates until it is
 * answered, so one visitor could hold the whole fleet. This slows that down; it
 * is no wall. The count takes no lock: requests sent at the same instant may
 * pass a limit by a few.
 */
final class RequestLimit {

	/** Day => refusals of that day, for the settings screen. */
	private const REFUSALS_OPTION = 'mhmrentiva_pickup_request_refusals';

	private const REFUSALS_DAYS = 7;

	/** Waiting requests of one contact, of one address, and vehicles in one request. */
	private const LIMITS = array(
		'contact'  => 5,
		'ip'       => 10,
		'vehicles' => 10,
	);

	/** Headers a proxy names the visitor in. */
	private const PROXY_HEADERS = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED' );

	public static function register(): void
	{
		add_action('mhmrentiva_booking_status_changed', array( self::class, 'forget_address' ), 10, 3);
		add_action('wp_trash_post', array( self::class, 'forget_address' ), 10, 1);
	}

	/**
	 * Why this request has to wait; '' when it may be sent. A refusal is logged
	 * and counted.
	 *
	 * @param array<int, string> $emails   Every address the request names.
	 * @param int                $user_id  The customer's account; 0 for a guest.
	 * @param string             $ip_hash  ip_hash() of the visitor's address.
	 * @param int                $vehicles Vehicles in this request.
	 * @param array<int, int>    $ignore   Bookings of this same checkout's earlier attempt.
	 */
	public static function refusal(array $emails, int $user_id, string $ip_hash, int $vehicles, array $ignore): string
	{
		$limits = self::limits();

		if ($limits['vehicles'] > 0 && $vehicles > $limits['vehicles']) {
			self::record('vehicles', $limits['vehicles'], $vehicles);

			return sprintf(
				/* translators: %d: the largest number of vehicles in one rental request. */
				__('You can request up to %d vehicles at once.', 'mhm-rentiva'),
				$limits['vehicles']
			);
		}

		$waiting = array(
			'contact' => $limits['contact'] > 0 ? self::waiting_of_contact($emails, $user_id, $ignore) : 0,
			'ip'      => $limits['ip'] > 0 && '' !== $ip_hash ? self::count_waiting('EXISTS ( SELECT 1 FROM %i a WHERE a.post_id = p.ID AND a.meta_key = %s AND a.meta_value = %s )', array( $GLOBALS['wpdb']->postmeta, PayAtPickup::IP_META, $ip_hash ), $ignore) : 0,
		);
		foreach ($waiting as $limit => $count) {
			if ($limits[ $limit ] > 0 && $count >= $limits[ $limit ]) {
				self::record($limit, $limits[ $limit ], $count);

				return __('Please wait until your pending requests are answered before sending another one.', 'mhm-rentiva');
			}
		}

		return '';
	}

	/**
	 * A keyed hash of a visitor's address; '' for one that names no visitor: a
	 * private, local or unreadable address is the site's own proxy, and every
	 * customer would count as one. One subscriber can change address within an
	 * IPv6 /64 on every request, so only that half is taken.
	 */
	public static function ip_hash(string $ip): string
	{
		$packed = false !== filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;
		// An IPv4 address written as IPv6 (::ffff:a.b.c.d) is asked as what it is:
		// PHP calls the whole range reserved.
		if (is_string($packed) && 16 === strlen($packed) && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
			$packed = substr($packed, 12);
			$ip     = (string) inet_ntop($packed);
		}
		if (! is_string($packed) || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return '';
		}

		return wp_hash('mhmrentiva_request|' . bin2hex(16 === strlen($packed) ? substr($packed, 0, 8) : $packed));
	}

	/**
	 * The hashed address of whoever sends this request; '' when a proxy the
	 * site was not told about stands in front of it. The proxy's address is then
	 * all there is, and every customer would count as one. A script can send
	 * such a header to be counted by contact only; turning real customers away
	 * costs more.
	 *
	 * A header that names the address the server sees is no such sign: the
	 * server already put the visitor's own address in its place.
	 */
	public static function visitor_hash(): string
	{
		$hash = self::ip_hash(SecurityHelper::get_client_ip());
		if (array() === array_filter( (array) apply_filters('mhmrentiva_trusted_proxy_ip_headers', array()))) {
			foreach (self::PROXY_HEADERS as $header) {
				$value = isset($_SERVER[ $header ]) ? sanitize_text_field(wp_unslash( (string) $_SERVER[ $header ])) : '';
				if ('' !== $value && ! self::names($header, $value, $hash)) {
					return '';
				}
			}
		}

		return $hash;
	}

	/**
	 * Whether the visitor a forwarding header names counts as this one: its
	 * first public address, the ones after it are proxies. In "Forwarded" only
	 * "for" is asked, "by" and "host" name the proxy.
	 */
	private static function names(string $header, string $value, string $hash): bool
	{
		if ('HTTP_FORWARDED' === $header) {
			preg_match_all('/(?:^|[;,\s])for=("[^"]*"|[^;,\s]+)/i', $value, $found);
			$parts = $found[1];
		} else {
			$parts = explode(',', $value);
		}
		foreach ($parts as $part) {
			// 192.0.2.1:4711 and [2001:db8::1]:4711 carry a port, 192.0.2.1:_abc a hidden one.
			$part = self::ip_hash( (string) preg_replace('/^(?:\[([^\]]+)\]|([0-9.]+))(?::[\w.-]+)?$/', '$1$2', trim($part, " \t\"")));
			if ('' !== $part) {
				return $part === $hash;
			}
		}

		return false;
	}

	/**
	 * The address is kept only while the request waits: an answered one is not
	 * counted any more.
	 *
	 * @param mixed $booking_id
	 * @param mixed $old_status
	 * @param mixed $new_status
	 */
	public static function forget_address($booking_id, $old_status = '', $new_status = ''): void
	{
		if (Status::PENDING !== $new_status && PayAtPickup::is_marked( (int) $booking_id)) {
			delete_post_meta( (int) $booking_id, PayAtPickup::IP_META);
		}
	}

	/** How many requests the brake refused lately, today included. */
	public static function refused_in_last_days(int $days = self::REFUSALS_DAYS): int
	{
		return array_sum(self::refusals_since($days));
	}

	/** @return array{contact: int, ip: int, vehicles: int} */
	private static function limits(): array
	{
		/**
		 * The limits on rental requests waiting for an answer. 0 turns one off.
		 *
		 * @param array{contact: int, ip: int, vehicles: int} $limits Waiting requests of one e-mail address
		 *                                                            or account, waiting requests of one IP
		 *                                                            address, vehicles in one request.
		 */
		$limits = apply_filters('mhmrentiva_pickup_request_limits', self::LIMITS);
		$limits = is_array($limits) ? $limits : array();
		$known  = array();
		foreach (self::LIMITS as $limit => $shipped) {
			$known[ $limit ] = is_numeric($limits[ $limit ] ?? null) ? max(0, (int) $limits[ $limit ]) : $shipped;
		}

		return $known;
	}

	/**
	 * @param array<int, string> $emails
	 * @param array<int, int>    $ignore
	 */
	private static function waiting_of_contact(array $emails, int $user_id, array $ignore): int
	{
		global $wpdb;

		$emails = array_values(array_unique(array_filter(array_map(static fn ($email): string => strtolower(trim( (string) $email)), $emails))));
		$any    = array();
		$values = array();
		if (array() !== $emails) {
			$any[]  = 'EXISTS ( SELECT 1 FROM %i e WHERE e.post_id = p.ID AND e.meta_key = %s AND e.meta_value IN ( ' . implode(', ', array_fill(0, count($emails), '%s')) . ' ) )';
			$values = array_merge(array( $wpdb->postmeta, '_mhmrentiva_customer_email' ), $emails);
		}
		if ($user_id > 0) {
			$any[]  = 'EXISTS ( SELECT 1 FROM %i u WHERE u.post_id = p.ID AND u.meta_key = %s AND u.meta_value = %s )';
			$values = array_merge($values, array( $wpdb->postmeta, '_mhmrentiva_customer_user_id', (string) $user_id ));
		}

		return array() === $any ? 0 : self::count_waiting('( ' . implode(' OR ', $any) . ' )', $values, $ignore);
	}

	/**
	 * Requests waiting for an answer that meet a condition, each counted once.
	 *
	 * @param string            $condition SQL on `p`, with placeholders for $values.
	 * @param array<int, mixed> $values
	 * @param array<int, int>   $ignore
	 */
	private static function count_waiting(string $condition, array $values, array $ignore): int
	{
		global $wpdb;

		$ignore = array_values(array_unique(array_filter(array_map('intval', $ignore))));
		$except = array() === $ignore ? '' : ' AND p.ID NOT IN ( ' . implode(', ', array_fill(0, count($ignore), '%d')) . ' )';
		$marked = PayAtPickup::marked_sql('p.ID');

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $condition and $except hold only SQL written in this class with one placeholder per value; $marked was prepared by marked_sql().
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One count per request sent; a cached one would let the next request through.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p
				WHERE p.post_type = 'mhmrentiva_booking' AND p.post_status NOT IN ( 'trash', 'auto-draft' )
				AND {$marked}
				AND EXISTS ( SELECT 1 FROM %i s WHERE s.post_id = p.ID AND s.meta_key = '_mhmrentiva_status' AND s.meta_value = 'pending' )
				AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = '_mhmrentiva_payment_status' AND m.meta_value = 'pending' )
				AND {$condition}{$except}",
				array_merge(array( $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta ), $values, $ignore)
			)
		);
		// phpcs:enable
	}

	/** The log names the limit and the count, never the customer or the address. */
	private static function record(string $limit, int $allowed, int $count): void
	{
		$refusals = self::refusals_since(self::REFUSALS_DAYS);
		$today    = gmdate('Y-m-d');

		$refusals[ $today ] = ( $refusals[ $today ] ?? 0 ) + 1;
		update_option(self::REFUSALS_OPTION, $refusals, false);

		AdvancedLogger::error(
			'A rental request was refused: too many are waiting for an answer, or it holds too many vehicles',
			array(
				'limit'   => $limit,
				'allowed' => $allowed,
				'count'   => $count,
			),
			AdvancedLogger::CATEGORY_BOOKING
		);
	}

	/** @return array<string, int> Day => refusals, for the last days, today included. */
	private static function refusals_since(int $days): array
	{
		$first = gmdate('Y-m-d', time() - ( max(1, $days) - 1 ) * DAY_IN_SECONDS);
		$since = array();
		foreach ( (array) get_option(self::REFUSALS_OPTION, array()) as $day => $count) {
			if ( (string) $day >= $first && is_numeric($count)) {
				$since[ (string) $day ] = (int) $count;
			}
		}

		return $since;
	}
}
