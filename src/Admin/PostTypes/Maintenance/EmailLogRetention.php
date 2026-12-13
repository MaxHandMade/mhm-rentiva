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
		// again in RECHECK_DAYS and left out until then, so kept entries never
		// hold the purge back, today or on later days; the marks spread over
		// time, so a run rechecks only a share of them. An entry that could not
		// be marked or deleted is stepped over by offset within the run.
		$now     = time();
		$count   = 0;
		$skipped = 0;
		for ( $batch = 0; $batch < self::MAX_BATCHES && $count < $limit; $batch++ ) {
			$q = new WP_Query(
				array(
					'post_type'      => 'mhmrentiva_email_log',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => $limit,
					'offset'         => $skipped,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'no_found_rows'  => true,
					'date_query'     => array(
						array(
							'column'    => 'post_date_gmt',
							'before'    => $threshold,
							'inclusive' => true,
						),
					),
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded daily batch; the mark is what keeps kept entries out of it.
					'meta_query'     => array(
						'relation' => 'OR',
						array(
							'key'     => self::RECHECK_META,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => self::RECHECK_META,
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
					),
				)
			);

			$ids = array_map( 'intval', $q->posts );
			if ( array() === $ids ) {
				break;
			}

			$kept  = \MHMRentiva\Admin\Privacy\EmailLogPersonalData::retained_ids( $ids );
			$until = $now + self::RECHECK_DAYS * DAY_IN_SECONDS;
			foreach ( $kept as $pid ) {
				update_post_meta( $pid, self::RECHECK_META, $until );
				wp_cache_delete( $pid, 'post_meta' );
				if ( (int) get_post_meta( $pid, self::RECHECK_META, true ) !== $until ) {
					++$skipped;
				}
			}
			foreach ( array_diff( $ids, $kept ) as $pid ) {
				if ( $count >= $limit ) {
					break;
				}
				if ( wp_delete_post( $pid, true ) ) {
					++$count;
				} else {
					++$skipped;
				}
			}

			if ( count( $ids ) < $limit ) {
				break;
			}
		}
		wp_reset_postdata();

		return $count;
	}
}
