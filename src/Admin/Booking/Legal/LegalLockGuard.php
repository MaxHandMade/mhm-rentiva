<?php
/**
 * Keeps a locked booking from being trashed or deleted.
 *
 * @package MHMRentiva
 */

declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every path through the post API passes `pre_trash_post` or
 * `pre_delete_post` (the trash link, "Empty Trash", REST, deleting a user
 * with their posts), so a false there keeps the booking and its meta. The
 * screens also stop offering the action: `delete_post` is refused for a
 * locked booking, which hides the trash links and bulk action rows.
 *
 * @since 6.6.0
 */
final class LegalLockGuard {

	private const BOOKING_TYPE = 'mhmrentiva_booking';

	public static function register(): void {
		add_filter( 'pre_trash_post', array( self::class, 'refuse' ), 10, 2 );
		add_filter( 'pre_delete_post', array( self::class, 'refuse' ), 10, 2 );
		add_filter( 'user_has_cap', array( self::class, 'user_has_cap' ), 10, 3 );
		LegalLockBulk::register();
	}

	/**
	 * `pre_trash_post` / `pre_delete_post`: false for a locked booking.
	 *
	 * @param mixed         $check Null to let core go on, or an earlier filter's answer.
	 * @param \WP_Post|null $post  The post.
	 * @return mixed
	 */
	public static function refuse( $check, $post ) {
		if ( null !== $check || ! $post instanceof \WP_Post || self::BOOKING_TYPE !== $post->post_type ) {
			return $check;
		}

		if ( ! LegalLock::is_locked( (int) $post->ID ) ) {
			return $check;
		}

		if ( self::on_admin_screen() ) {
			wp_die(
				esc_html( self::message( (int) $post->ID ) ),
				esc_html__( 'Booking kept', 'mhm-rentiva' ),
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		return false;
	}

	/**
	 * Refuse `delete_post` on a locked booking, for that one check only.
	 *
	 * Not `map_meta_cap`: the booking type does not map meta capabilities,
	 * so core hands that filter the same `manage_options` for edit_post,
	 * read_post and delete_post alike. Here `$args[0]` is still the
	 * capability that was asked for.
	 *
	 * @param array<string, bool> $allcaps The user's capabilities.
	 * @param string[]            $caps    Primitive capabilities required.
	 * @param array               $args    [ requested capability, user ID, object ID ].
	 * @return array<string, bool>
	 */
	public static function user_has_cap( $allcaps, $caps, $args ) {
		if ( 'delete_post' !== ( $args[0] ?? '' ) || empty( $args[2] ) || ! is_numeric( $args[2] ) ) {
			return $allcaps;
		}

		$post_id = (int) $args[2];
		if ( self::BOOKING_TYPE === get_post_type( $post_id ) && LegalLock::is_locked( $post_id ) ) {
			foreach ( (array) $caps as $cap ) {
				$allcaps[ $cap ] = false;
			}
		}

		return $allcaps;
	}

	/**
	 * The sentence an administrator reads where the booking cannot be removed.
	 */
	public static function message( int $booking_id ): string {
		return sprintf(
			/* translators: %s: date the retention period ends */
			__( 'This booking cannot be deleted until the retention period you set ends (%s).', 'mhm-rentiva' ),
			self::date( (string) LegalLock::retain_until( $booking_id ) )
		);
	}

	/**
	 * A stored `Y-m-d` in the site's date format.
	 */
	public static function date( string $ymd ): string {
		$ts = strtotime( $ymd . ' 00:00:00 UTC' );

		return false === $ts ? $ymd : (string) wp_date( (string) get_option( 'date_format' ), $ts, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A request from the post list or editor, where a page can explain the
	 * refusal; never an AJAX, REST, cron or command-line run.
	 */
	private static function on_admin_screen(): bool {
		global $pagenow;

		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) ) {
			return false;
		}

		return in_array( $pagenow, array( 'edit.php', 'post.php' ), true );
	}
}
