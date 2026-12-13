<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\PostTypes\Maintenance;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EmailLogRetention {

	public const EVENT = 'mhmrentiva_email_log_purge_event';

	/** At most this many batches per purge, however many entries are kept. */
	private const MAX_BATCHES = 20;

	/** On a kept entry: when the purge looks at it again (Unix time). */
	public const RECHECK_META = '_mhmrentiva_purge_recheck_at';

	/** Days before a kept entry is looked at again. */
	private const RECHECK_DAYS = 30;

	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_schedule' ) );
		add_action( self::EVENT, array( self::class, 'run' ) );
	}

	public static function maybe_schedule(): void {
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::EVENT );
		}
	}

	public static function run(): void {
		$days = (int) \MHMRentiva\Admin\Settings\Groups\EmailSettings::get_log_retention_days();
		if ( $days <= 0 ) {
			return;
		}
		$limit = (int) apply_filters( 'mhmrentiva_email_log_purge_limit', 200 );
		self::purge( $days, $limit );
	}

	public static function purge( int $days, int $limit = 500 ): int {
		if ( $days <= 0 ) {
			return 0;
		}
		if ( $limit < 1 ) {
			$limit = 1;
		}
		if ( $limit > 1000 ) {
			$limit = 1000;
		}

		$thresholdTs = time() - ( $days * 86400 );
		$threshold   = gmdate( 'Y-m-d H:i:s', $thresholdTs );

		// The entries of a booking kept for its legal retention period stay
		// (user decision 2026-12-13: an automatic deletion respects the lock,
		// as the privacy eraser does). A kept entry is marked to be looked at
		// again in RECHECK_DAYS. Two passes, each with its own budget, so
		// neither can hold the other back: entries never judged (deleted up
		// to $limit, kept ones marked), then entries whose mark is due
		// (at most $limit looked at again).
		$now    = time();
		$count  = self::pass( $threshold, $limit, $now, false );
		$count += self::pass( $threshold, $limit, $now, true );
		wp_reset_postdata();

		return $count;
	}

	/**
	 * One purge pass. Fresh entries: until $limit are deleted. Due entries:
	 * until $limit have been looked at, the longest-due first, so a recheck
	 * sends an entry to the back of the queue and every due entry gets its
	 * turn. An entry not deleted -- kept, or its deletion refused -- is
	 * marked again and leaves the pass; one whose mark cannot be written is
	 * stepped over by offset within the pass.
	 *
	 * @param string $threshold GMT date; entries written before it are old.
	 * @param int    $limit     Budget.
	 * @param int    $now       Time of the run.
	 * @param bool   $due       False: entries never judged; true: marks due.
	 * @return int Entries deleted.
	 */
	private static function pass( string $threshold, int $limit, int $now, bool $due ): int {
		$meta = $due
			? array(
				'due' => array(
					'key'     => self::RECHECK_META,
					'value'   => $now,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
			)
			: array(
				array(
					'key'     => self::RECHECK_META,
					'compare' => 'NOT EXISTS',
				),
			);

		$count   = 0;
		$seen    = 0;
		$skipped = 0;
		$until   = $now + self::RECHECK_DAYS * DAY_IN_SECONDS;
		for ( $batch = 0; $batch < self::MAX_BATCHES && $count < $limit && $seen < $limit * ( $due ? 1 : self::MAX_BATCHES ); $batch++ ) {
			$q = new WP_Query(
				array(
					'post_type'      => 'mhmrentiva_email_log',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'offset'         => $skipped,
					'orderby'        => $due ? array(
						'due' => 'ASC',
						'ID'  => 'ASC',
					) : array( 'ID' => 'ASC' ),
					'no_found_rows'  => true,
					'date_query'     => array(
						array(
							'column'    => 'post_date_gmt',
							'before'    => $threshold,
							'inclusive' => true,
						),
					),
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded daily batch; the mark is what keeps kept entries out of it.
					'meta_query'     => $meta,
				)
			);

			$ids = array_map( 'intval', $q->posts );
			if ( array() === $ids ) {
				break;
			}
			$seen += count( $ids );

			$kept = \MHMRentiva\Admin\Privacy\EmailLogPersonalData::retained_ids( $ids );
			foreach ( $kept as $pid ) {
				$skipped += self::mark( $pid, $until ) ? 0 : 1;
			}
			foreach ( array_diff( $ids, $kept ) as $pid ) {
				if ( $count >= $limit ) {
					break;
				}
				if ( wp_delete_post( $pid, true ) ) {
					++$count;
				} else {
					// Refused (a filter, a database error): to the back of the queue.
					$skipped += self::mark( $pid, $until ) ? 0 : 1;
				}
			}

			if ( count( $ids ) < $limit ) {
				break;
			}
		}

		return $count;
	}

	/**
	 * Mark an entry to be looked at again at $until; true when the mark reads back.
	 *
	 * @param int $post_id Log entry ID.
	 * @param int $until   Unix time.
	 */
	private static function mark( int $post_id, int $until ): bool {
		update_post_meta( $post_id, self::RECHECK_META, $until );
		wp_cache_delete( $post_id, 'post_meta' );

		return (int) get_post_meta( $post_id, self::RECHECK_META, true ) === $until;
	}
}
