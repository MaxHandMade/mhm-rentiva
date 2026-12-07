<?php
/**
 * E-mail log entries in the core privacy tools.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Privacy;

use MHMRentiva\Admin\Booking\Legal\LegalLock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `mhm-rentiva-email-log` exporter and eraser.
 *
 * A log entry is found when it was sent to the address or when its stored
 * context carries the address -- the copy sent to the site's administrator
 * holds the same customer details. The export gives date and subject only:
 * the recipient of an administrator copy is staff, not the requester.
 */
final class EmailLogPersonalData {

	public const GROUP_ID = 'mhm-rentiva-email-log';

	private const TYPE = 'mhmrentiva_email_log';

	/**
	 * The page being erased: log ID => booking ID, for document e-mails.
	 *
	 * @var array<int, int>
	 */
	private static array $page_bookings = array();

	/**
	 * Core exporter callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$page = max( 1, $page );
		$ids  = LogQuery::ids( self::TYPE, $email, false, PostQueue::PER_PAGE, ( $page - 1 ) * PostQueue::PER_PAGE );

		$items = array();
		foreach ( $ids as $id ) {
			$subject = (string) get_post_meta( $id, '_mhmrentiva_email_subject', true );
			$items[] = array(
				'group_id'    => self::GROUP_ID,
				'group_label' => __( 'E-mails sent', 'mhm-rentiva' ),
				'item_id'     => 'email-log-' . $id,
				'data'        => array(
					array(
						'name'  => __( 'Date', 'mhm-rentiva' ),
						'value' => (string) get_post_field( 'post_date', $id ),
					),
					array(
						'name'  => __( 'Subject', 'mhm-rentiva' ),
						'value' => '' !== $subject ? $subject : (string) get_post_field( 'post_title', $id ),
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $ids ) < PostQueue::PER_PAGE,
		);
	}

	/**
	 * Core eraser callback.
	 *
	 * @param string $email Requested address.
	 * @param int    $page  1-based page.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		// A run starts with no "kept" marks of its own: an earlier run's
		// marks must not hide an entry whose booking's lock has ended since.
		if ( 1 === $page && ! LogQuery::clear_kept( self::TYPE, $email ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'The erasure stopped: earlier marks could not be cleared.', 'mhm-rentiva' ) ),
				'done'           => true,
			);
		}

		return PostQueue::erase(
			static function ( int $limit ) use ( $email ): array {
				$ids                 = LogQuery::ids( self::TYPE, $email, true, $limit );
				self::$page_bookings = self::bookings_of( $ids );

				return $ids;
			},
			static fn(): int => LogQuery::count_marked( self::TYPE, $email ),
			// A document's e-mail is the proof it was delivered: kept while its
			// booking is kept for the retention period.
			static fn( int $id ): ?string => self::kept( $id ) ? PostQueue::KEPT : PostQueue::delete_post( $id ),
			__( 'E-mail log entry', 'mhm-rentiva' ),
			$page,
			static fn( int $count ): string => sprintf(
				/* translators: %d: number of e-mail log entries */
				_n(
					'%d e-mail log entry is kept until the retention period of its booking ends.',
					'%d e-mail log entries are kept until the retention period of their booking ends.',
					$count,
					'mhm-rentiva'
				),
				$count
			)
		);
	}

	/**
	 * Whether the entry belongs to a booking kept for its retention period
	 * (by the map of the page being erased).
	 */
	private static function kept( int $log_id ): bool {
		$booking_id = self::$page_bookings[ $log_id ] ?? 0;

		return $booking_id > 0 && LegalLock::is_locked( $booking_id );
	}

	/**
	 * The booking each log entry belongs to, for entries of a document
	 * e-mail: by the booking ID the entry carries, or (entries written before
	 * it did) by the document ID, mapped in one query for the page.
	 *
	 * @param int[] $ids Log post IDs.
	 * @return array<int, int> Log ID => booking ID.
	 */
	private static function bookings_of( array $ids ): array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}
		update_meta_cache( 'post', $ids );

		$out    = array();
		$by_doc = array();
		foreach ( $ids as $id ) {
			$context = json_decode( (string) get_post_meta( $id, '_mhmrentiva_email_context', true ), true );
			if ( ! is_array( $context ) ) {
				continue;
			}
			if ( isset( $context['booking_id'] ) && (int) $context['booking_id'] > 0 ) {
				$out[ $id ] = (int) $context['booking_id'];
			} elseif ( isset( $context['doc_id'] ) && is_string( $context['doc_id'] ) && '' !== $context['doc_id'] ) {
				$by_doc[ $context['doc_id'] ][] = $id;
			}
		}
		if ( array() === $by_doc ) {
			return $out;
		}

		// Only the rows of the page's documents: a document row is canonical
		// JSON, so its own ID reads `"doc_id":"<id>"`.
		$like = array();
		$args = array( \MHMRentiva\Admin\Booking\Legal\LegalRecord::META );
		foreach ( array_keys( $by_doc ) as $doc_id ) {
			$like[] = 'meta_value LIKE %s';
			$args[] = '%' . $wpdb->esc_like( '"doc_id":"' . $doc_id . '"' ) . '%';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Placeholders are in $like; read once per page.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( " . implode( ' OR ', $like ) . ' )', $args ) );
		foreach ( (array) $rows as $row ) {
			$doc    = json_decode( (string) $row->meta_value, true );
			$doc_id = is_array( $doc ) && is_string( $doc['doc_id'] ?? null ) ? $doc['doc_id'] : '';
			foreach ( $by_doc[ $doc_id ] ?? array() as $id ) {
				$out[ $id ] = (int) $row->post_id;
			}
		}

		return $out;
	}
}
