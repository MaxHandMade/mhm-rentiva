<?php
/**
 * Bulk trash, bulk delete and "Empty Trash" leave locked bookings alone.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core's bulk loop (wp-admin/edit.php) stops the page at the first booking
 * it may not delete, after it has already acted on the ones before it. On
 * `load-edit.php`, which runs before that loop, the locked bookings are
 * taken out of the request core will read: `post[]` and `ids` both (core
 * prefers `ids`), and "Empty Trash" becomes a delete of the unlocked IDs
 * (core would otherwise collect every ID of the status from the database).
 * Everything else stays core's: its nonce check, its per-post capability
 * check, edit locks, counts, Undo and redirect. The list then says how
 * many bookings were kept.
 *
 * @since 6.6.0
 */
final class LegalLockBulk {

	public const NOTICE_PREFIX = 'mhmrentiva_lock_kept_';

	private const BOOKING_TYPE = 'mhmrentiva_booking';

	private const ACTIONS = array( 'trash', 'delete' );

	public static function register(): void {
		add_action( 'load-edit.php', array( self::class, 'on_load_edit' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * `load-edit.php`: take the locked bookings out of a bulk request.
	 */
	public static function on_load_edit(): void {
		global $typenow, $wpdb;

		if ( self::BOOKING_TYPE !== $typenow ) {
			return;
		}

		// First: nothing of the request is read before its nonce holds. A
		// request without one (the list itself, a filter) is left to core.
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'bulk-posts' ) ) {
			return;
		}

		$empty_trash = isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] );
		$action      = '';
		foreach ( array( 'action', 'action2' ) as $key ) {
			// The top selector, or the bottom one.
			$value = isset( $_REQUEST[ $key ] ) ? sanitize_key( wp_unslash( (string) $_REQUEST[ $key ] ) ) : '';
			if ( '' !== $value && '-1' !== $value ) {
				$action = $value;
				break;
			}
		}
		if ( ! $empty_trash && ! in_array( $action, self::ACTIONS, true ) ) {
			return;
		}

		if ( $empty_trash ) {
			// As core does for "Empty Trash" (edit.php): every ID of this type
			// with the requested status.
			$status = (string) preg_replace( '/[^a-z0-9_-]+/i', '', isset( $_REQUEST['post_status'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['post_status'] ) ) : '' );
			if ( ! get_post_status_object( $status ) ) {
				return;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The same query core runs for Empty Trash, run first so its result can be filtered.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s", self::BOOKING_TYPE, $status ) ) );
			foreach ( array( 'delete_all', 'delete_all2' ) as $key ) {
				unset( $_REQUEST[ $key ], $_GET[ $key ], $_POST[ $key ] );
			}
			$_REQUEST['action'] = 'delete';
			unset( $_REQUEST['action2'] );
		} elseif ( isset( $_REQUEST['ids'] ) ) {
			$ids = array_map( 'intval', explode( ',', sanitize_text_field( wp_unslash( (string) $_REQUEST['ids'] ) ) ) );
		} else {
			$ids = isset( $_REQUEST['post'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['post'] ) ) : array();
		}

		$kept     = array();
		$unlocked = array();
		foreach ( array_filter( $ids ) as $id ) {
			if ( LegalLock::is_locked( $id ) ) {
				$kept[] = $id;
			} else {
				$unlocked[] = $id;
			}
		}

		if ( array() === $kept && ! $empty_trash ) {
			return;
		}

		// The list core acts on: `post[]`, and `ids` where the request
		// carried it. An empty `ids` is removed, not left empty: core would
		// read it as one empty ID.
		$list             = array() === $unlocked ? null : implode( ',', $unlocked );
		$_REQUEST['post'] = $unlocked;
		$_REQUEST         = self::with_ids( $_REQUEST, $list );
		if ( isset( $_GET['post'] ) ) {
			$_GET['post'] = $unlocked;
		}
		$_GET = self::with_ids( $_GET, $list );
		if ( isset( $_POST['post'] ) ) {
			$_POST['post'] = $unlocked;
		}
		$_POST = self::with_ids( $_POST, $list );

		if ( array() !== $kept ) {
			$earliest = null;
			foreach ( $kept as $id ) {
				$until = LegalLock::retain_until( $id );
				if ( null !== $until && ( null === $earliest || $until < $earliest ) ) {
					$earliest = $until;
				}
			}
			set_transient(
				self::NOTICE_PREFIX . get_current_user_id(),
				array(
					'count'    => count( $kept ),
					'earliest' => (string) $earliest,
				),
				5 * MINUTE_IN_SECONDS
			);
		}
	}

	/**
	 * `admin_notices`: on the bookings list, once, how many were kept.
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || 'edit-' . self::BOOKING_TYPE !== $screen->id ) {
			return;
		}

		$key  = self::NOTICE_PREFIX . get_current_user_id();
		$kept = get_transient( $key );
		if ( ! is_array( $kept ) || (int) ( $kept['count'] ?? 0 ) <= 0 ) {
			return;
		}
		delete_transient( $key );

		$count = (int) $kept['count'];
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of bookings, 2: date the earliest retention period ends */
					_n(
						'%1$d booking kept until the legal retention period ends (earliest: %2$s).',
						'%1$d bookings kept until the legal retention period ends (earliest: %2$s).',
						$count,
						'mhm-rentiva'
					),
					$count,
					LegalLockGuard::date( (string) ( $kept['earliest'] ?? '' ) )
				)
			)
		);
	}

	/**
	 * The request array with `ids` set to the list, or without it when the
	 * list is empty; unchanged when it carries no `ids`.
	 *
	 * @param array       $source A request array.
	 * @param string|null $list   Comma-separated IDs, or null for none.
	 * @return array
	 */
	private static function with_ids( array $source, ?string $list ): array {
		if ( ! isset( $source['ids'] ) ) {
			return $source;
		}
		if ( null === $list ) {
			unset( $source['ids'] );
		} else {
			$source['ids'] = $list;
		}

		return $source;
	}
}
