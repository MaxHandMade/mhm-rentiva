<?php
/**
 * Bounded ID queries over Rentiva's two log post types.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every match is exact and in SQL -- no candidate is fetched and then rejected
 * in PHP: a rejected candidate would neither be deleted nor
 * marked, and the next page would fetch it again. A log that carries the
 * person's address as a whole JSON string, or their account ID as a JSON
 * field, holds their data, so deleting it is right.
 */
final class LogQuery {

	/**
	 * Matching log IDs.
	 *
	 * @param string      $post_type  'mhmrentiva_email_log' or 'mhmrentiva_app_log'.
	 * @param string      $email      Requested address.
	 * @param bool|string $queue      false: all; true: not recently marked and not kept by this run
	 *                                (LegalLock::RETAINED_MARK); 'marked': recently marked.
	 * @param int         $limit      Max rows.
	 * @param int         $offset     Offset.
	 * @return int[]
	 */
	public static function ids( string $post_type, string $email, $queue, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$where = self::where( $post_type, $email );
		if ( null === $where ) {
			return array();
		}
		if ( true === $queue ) {
			$where .= ' AND ' . ErasureMarker::sql_not_recently_marked( 'p' ) . ' AND NOT ' . self::sql_kept( 'p' );
		} elseif ( 'marked' === $queue ) {
			$where .= ' AND ' . ErasureMarker::sql_recently_marked( 'p' );
		} elseif ( 'kept' === $queue ) {
			$where .= ' AND ' . self::sql_kept( 'p' );
		}

		$sql = $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.ID ASC LIMIT %d OFFSET %d", $limit, $offset ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared in where().

		return array_map( 'intval', (array) $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- prepared above.
	}

	/**
	 * Number of matching logs marked failed inside the window.
	 *
	 * @param string $post_type Log post type.
	 * @param string $email     Requested address.
	 * @return int
	 */
	public static function count_marked( string $post_type, string $email ): int {
		global $wpdb;

		$where = self::where( $post_type, $email );
		if ( null === $where ) {
			return 0;
		}

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where} AND " . ErasureMarker::sql_recently_marked( 'p' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- $where is prepared in where().
	}

	/**
	 * Remove the "kept" marks an earlier run left on the address's logs of
	 * this type, so a new run judges each of them again (the lock may have
	 * ended). True when none is left.
	 *
	 * @param string $post_type Log post type.
	 * @param string $email     Requested address.
	 * @return bool
	 */
	public static function clear_kept( string $post_type, string $email ): bool {
		global $wpdb;

		$mark = \MHMRentiva\Admin\Booking\Legal\LegalLock::RETAINED_MARK;
		// Each pass removes the marks it read, so the next pass reads the rest
		// from the start; a mark that stays ends the loop as a failure.
		do {
			$wpdb->last_error = '';
			$ids              = self::ids( $post_type, $email, 'kept', 500 );
			if ( self::query_failed() ) {
				// A read that failed is not "no marks".
				return false;
			}
			foreach ( $ids as $id ) {
				delete_post_meta( $id, $mark );
				wp_cache_delete( $id, 'post_meta' );
				if ( metadata_exists( 'post', $id, $mark ) ) {
					return false;
				}
			}
		} while ( array() !== $ids );

		return true;
	}

	/**
	 * Whether the last query reported an error.
	 */
	private static function query_failed(): bool {
		global $wpdb;

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * SQL predicate: the post aliased $alias carries a "kept" mark.
	 */
	private static function sql_kept( string $alias ): string {
		global $wpdb;

		$a = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $alias );

		return "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} {$a}_kp WHERE {$a}_kp.post_id = {$a}.ID AND {$a}_kp.meta_key = '" . \MHMRentiva\Admin\Booking\Legal\LegalLock::RETAINED_MARK . "' )";
	}

	/**
	 * Prepared WHERE on alias p, or null when no query may run.
	 *
	 * @param string $post_type Log post type.
	 * @param string $email     Requested address.
	 * @return string|null
	 */
	private static function where( string $post_type, string $email ): ?string {
		global $wpdb;

		$email  = EmailMatch::normalise( $email );
		$needle = EmailMatch::json_like_needle( $email );
		if ( '' === $email || '' === $needle ) {
			return null;
		}

		$or   = array();
		$args = array();

		if ( 'mhmrentiva_email_log' === $post_type ) {
			$or[]   = "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} lt WHERE lt.post_id = p.ID AND lt.meta_key = '_mhmrentiva_email_to' AND LOWER( TRIM( lt.meta_value ) ) = %s )";
			$args[] = $email;
			$or[]   = "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} lc WHERE lc.post_id = p.ID AND lc.meta_key = '_mhmrentiva_email_context' AND LOWER( lc.meta_value ) LIKE %s )";
			$args[] = $needle;
		} else {
			$or[]   = 'LOWER( p.post_content ) LIKE %s';
			$args[] = $needle;

			$account = get_user_by( 'email', $email );
			if ( $account instanceof \WP_User && $account->ID > 0 ) {
				$uid    = (int) $account->ID;
				$or[]   = "EXISTS ( SELECT 1 FROM {$wpdb->postmeta} lu WHERE lu.post_id = p.ID AND lu.meta_key IN ( '_mhmrentiva_log_user_id', '_mhmrentiva_log_customer_id' ) AND CAST( lu.meta_value AS SIGNED ) = %d )";
				$args[] = $uid;
				// The context is JSON_PRETTY_PRINT: `"user_id": 17,` mid-object
				// or `"user_id": 17` + newline as the last member. Both
				// terminators keep 170 from matching 17.
				foreach ( array( 'user_id', 'customer_id' ) as $field ) {
					foreach ( array( ',', "\n" ) as $end ) {
						$or[]   = 'p.post_content LIKE %s';
						$args[] = '%' . $wpdb->esc_like( '"' . $field . '": ' . $uid . $end ) . '%';
					}
				}
			}
		}

		return $wpdb->prepare( 'p.post_type = %s AND ( ' . implode( ' OR ', $or ) . ' )', array_merge( array( $post_type ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders are in $or.
	}
}
