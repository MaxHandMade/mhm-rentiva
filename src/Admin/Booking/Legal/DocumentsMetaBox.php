<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Legal;

use MHMRentiva\Admin\Booking\Actions\BookingActionGuard;
use MHMRentiva\Admin\Core\CurrencyHelper;
use MHMRentiva\Admin\Payment\Notice\PrepaymentNotice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The booking screen's "Documents" box: the prepayment notice records, the
 * rental agreement (and what changed after it), the handover and the return
 * records, each with its version, when it was made, how it reached the
 * renter, its fingerprint and how long it is kept.
 *
 * Giving the agreement copy and sealing an accepted text left unsealed work
 * from here without saving the booking.
 *
 * @since 6.6.0
 */
final class DocumentsMetaBox {

	public const NONCE = 'mhmrentiva_handover_action';

	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_ajax_mhmrentiva_legal_agreement_copy', array( self::class, 'ajax_copy' ) );
		add_action( 'wp_ajax_mhmrentiva_legal_agreement_seal', array( self::class, 'ajax_seal' ) );
	}

	public static function add(): void {
		add_meta_box(
			'mhmrentiva_legal_documents',
			__( 'Documents', 'mhm-rentiva' ),
			array( self::class, 'render' ),
			'mhmrentiva_booking',
			'side',
			'default'
		);
	}

	public static function enqueue( string $hook ): void {
		global $post_type;
		if ( 'post.php' !== $hook || 'mhmrentiva_booking' !== $post_type ) {
			return;
		}

		wp_register_style( 'mhm-rentiva-legal-documents', false, array(), MHMRENTIVA_VERSION );
		wp_enqueue_style( 'mhm-rentiva-legal-documents' );
		wp_add_inline_style(
			'mhm-rentiva-legal-documents',
			'.mhm-legal-docs__row{padding:10px 0;border-bottom:1px solid #f0f0f1}.mhm-legal-docs__row:last-child{border-bottom:0}'
			. '.mhm-legal-docs p{margin:2px 0}.mhm-legal-docs__title{display:flex;justify-content:space-between;gap:8px}'
			. '.mhm-legal-docs__line{color:#50575e}.mhm-legal-docs__small{color:#646970;font-size:12px}'
			. '.mhm-legal-docs__badge{display:inline-flex;padding:1px 8px;border-radius:999px;background:#f6f7f7;border:1px solid #dcdcde;color:#3c3f44;font-size:12px;font-weight:600}'
			. '.mhm-legal-docs__warn{color:#8a4b00;background:#fcf9e8;padding:4px 8px;font-size:12px}'
			. '.mhm-legal-docs__actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:8px!important}'
			. '.mhm-legal-docs__msg:empty{display:none}.mhm-legal-docs__msg{font-weight:600}'
		);
		wp_enqueue_script( 'mhm-rentiva-legal-documents', MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/legal-documents.js', array(), MHMRENTIVA_VERSION, true );
		wp_localize_script(
			'mhm-rentiva-legal-documents',
			'mhmLegalDocuments',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE ),
				'failed'  => __( 'The request failed. Please try again.', 'mhm-rentiva' ),
			)
		);
	}

	public static function render( \WP_Post $post ): void {
		echo '<div class="mhm-legal-docs" data-mhm-legal-docs data-booking="' . esc_attr( (string) $post->ID ) . '">';
		echo wp_kses( self::render_html( (int) $post->ID ), self::allowed_html() );
		echo '</div>';
	}

	/**
	 * Post markup, plus the lift form's fields: they name the form printed in
	 * the page footer (the editor's own form encloses the box).
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		foreach ( array( 'textarea', 'button' ) as $tag ) {
			$allowed[ $tag ] = array_merge(
				$allowed[ $tag ] ?? array(),
				array(
					'form'      => true,
					'required'  => true,
					'maxlength' => true,
					'type'      => true,
					'name'      => true,
					'rows'      => true,
					'class'     => true,
					'id'        => true,
					'disabled'  => true,
				)
			);
		}

		return $allowed;
	}

	/**
	 * The box's content (without its outer wrapper), every part escaped.
	 */
	/**
	 * A booking not saved yet (the "Add new" screen's auto-draft). A document
	 * sealed there would lock a draft WordPress could never clean up, so the
	 * boxes ask to save first and the endpoints refuse.
	 */
	public static function unsaved( int $booking_id ): bool {
		return 'auto-draft' === get_post_status( $booking_id );
	}

	public static function unsaved_notice(): string {
		return __( 'Save the booking first: documents are issued for a saved booking.', 'mhm-rentiva' );
	}

	public static function render_html( int $booking_id ): string {
		if ( self::unsaved( $booking_id ) ) {
			return '<p class="mhm-legal-docs__small">' . esc_html( self::unsaved_notice() ) . '</p>';
		}
		$html = '<p class="mhm-legal-docs__msg" role="status" aria-live="polite"></p>';
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			$html .= '<p class="mhm-legal-docs__warn">' . esc_html( ErasedBooking::notice() ) . '</p>';
		}
		$html .= self::vendor_notice( $booking_id );
		$html .= self::prepayment( $booking_id );
		$html .= self::agreement( $booking_id );
		$html .= self::record_row( $booking_id, 'handover_pickup' );
		$html .= self::record_row( $booking_id, 'handover_return' );

		$lock = LegalLockUnlock::box_html( $booking_id );
		if ( '' !== $lock ) {
			$html .= self::row( __( 'Retention', 'mhm-rentiva' ), '', $lock );
		}

		return $html;
	}

	public static function ajax_copy(): void {
		// The guard below verifies the nonce and responds; this line keeps the
		// check readable here. $die = false so the guard owns the failure.
		if ( false === check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
		}
		// Authorizes: nonce + post type + current_user_can( 'edit_post', $id ) on the requested booking.
		$booking_id = BookingActionGuard::authorize( self::NONCE );
		if ( $booking_id <= 0 || ! current_user_can( 'edit_post', $booking_id ) ) {
			return;
		}
		if ( self::unsaved( $booking_id ) ) {
			wp_send_json_error( array( 'message' => self::unsaved_notice() ) );
		}
		$request = \MHMRentiva\Admin\Core\Security\VerifiedRequest::from( $_POST );
		$method  = sanitize_key( $request->text( 'method' ) );
		$key     = $request->text( 'request_key' );

		$result = AgreementCopy::issue( $booking_id, array( $method ), 'box:' . $key );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		$row = is_array( $result['deliveries'][0] ?? null ) ? $result['deliveries'][0] : array();
		if ( false === ( $result['recorded'] ?? true ) ) {
			$message = __( "The copy was sent; the booking's personal data was erased meanwhile, so no delivery was recorded.", 'mhm-rentiva' );
		} elseif ( 'printed' === $method ) {
			$message = __( 'Recorded: the printed copy was handed to the renter.', 'mhm-rentiva' );
		} elseif ( true !== ( $row['mail_ok'] ?? false ) ) {
			$message = __( 'The e-mail could not be sent. Hand over a printed copy or try again.', 'mhm-rentiva' );
		} elseif ( true === ( $row['test_mode'] ?? false ) ) {
			$message = __( 'Sent in test mode — it did not reach the renter.', 'mhm-rentiva' );
		} else {
			$message = __( 'The copy was sent by e-mail.', 'mhm-rentiva' );
		}

		wp_send_json_success(
			array(
				'html'    => self::render_html( $booking_id ),
				'message' => $message,
			)
		);
	}

	public static function ajax_seal(): void {
		if ( false === check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'mhm-rentiva' ) ) );
		}
		// Authorizes: nonce + post type + current_user_can( 'edit_post', $id ) on the requested booking.
		$booking_id = BookingActionGuard::authorize( self::NONCE );
		if ( $booking_id <= 0 || ! current_user_can( 'edit_post', $booking_id ) ) {
			return;
		}
		if ( self::unsaved( $booking_id ) ) {
			wp_send_json_error( array( 'message' => self::unsaved_notice() ) );
		}

		// Before seal_online(): a refusal is not a sealing failure to report.
		if ( ErasedBooking::is_erased( $booking_id ) ) {
			wp_send_json_error( array( 'message' => ErasedBooking::notice() ) );
		}
		if ( LiveBooking::is_trashed( $booking_id ) ) {
			wp_send_json_error( array( 'message' => LiveBooking::trashed_error()->get_error_message() ) );
		}
		if ( null === AgreementSeal::seal_online( $booking_id ) ) {
			wp_send_json_error( array( 'message' => __( 'The agreement text could not be sealed. Please try again.', 'mhm-rentiva' ) ) );
		}

		wp_send_json_success(
			array(
				'html'    => self::render_html( $booking_id ),
				'message' => __( 'The accepted agreement text was sealed.', 'mhm-rentiva' ),
			)
		);
	}

	/**
	 * The prepayment notice records the order copied to the booking.
	 */
	private static function prepayment( int $booking_id ): string {
		$lines = '';
		foreach ( (array) get_post_meta( $booking_id, PrepaymentNotice::META, false ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['at'] ) ) {
				continue;
			}
			$shown    = true === ( $row['shown'] ?? null )
				? __( 'Shown on the payment page', 'mhm-rentiva' )
				: __( 'Confirmed; showing it on the page was not verified', 'mhm-rentiva' );
			$decimals = (int) ( $row['decimals'] ?? 2 );
			$amount   = isset( $row['amount_minor'] ) ? CurrencyHelper::format_price( (int) $row['amount_minor'] / ( 10 ** $decimals ), $decimals, is_string( $row['currency'] ?? null ) ? $row['currency'] : null ) : '';
			$lines   .= '<p class="mhm-legal-docs__line">' . esc_html( $shown . ' · ' . self::when( (int) $row['at'] ) ) . '</p>';
			$lines   .= '<p class="mhm-legal-docs__small">' . esc_html(
				sprintf(
					/* translators: 1: amount, 2: short version code of the notice text */
					__( '%1$s · version %2$s', 'mhm-rentiva' ),
					$amount,
					substr( (string) ( $row['notice_version'] ?? '' ), 0, 12 )
				)
			) . '</p>';
		}

		return self::row( __( 'Prepayment notice', 'mhm-rentiva' ), '', '' === $lines ? self::none() : $lines );
	}

	private static function agreement( int $booking_id ): string {
		$doc    = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		$erased = ErasedBooking::is_erased( $booking_id );
		if ( null === $doc && $erased ) {
			return self::row( __( 'Rental agreement', 'mhm-rentiva' ), '', self::none() );
		}
		if ( null === $doc ) {
			$body = '<p class="mhm-legal-docs__small">' . esc_html( AgreementCopy::unavailable_reason( $booking_id ) ) . '</p>';
			if ( AgreementSeal::COPY_KEPT === AgreementSeal::text_copy( $booking_id ) ) {
				if ( '' !== get_post_meta( $booking_id, AgreementSeal::FAILED_META, true ) ) {
					$body = '<p class="mhm-legal-docs__warn">' . esc_html__( 'The agreement text could not be sealed when the booking was made. The accepted text is on the booking; seal it now.', 'mhm-rentiva' ) . '</p>';
				}
				$body .= '<p class="mhm-legal-docs__actions"><button type="button" class="button" data-mhm-legal-seal>' . esc_html__( 'Seal', 'mhm-rentiva' ) . '</button></p>';
			}
			$body .= '<p class="mhm-legal-docs__actions"><button type="button" class="button" data-mhm-legal-copy data-method="email" disabled>' . esc_html__( 'Give copy', 'mhm-rentiva' ) . '</button></p>';

			return self::row( __( 'Rental agreement', 'mhm-rentiva' ), '', $body );
		}

		$payload    = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		$acceptance = is_array( $payload['acceptance'] ?? null ) ? $payload['acceptance'] : array();
		$how        = 'wet_signature' === ( $acceptance['method'] ?? '' ) ? __( 'Signed on paper', 'mhm-rentiva' ) : __( 'Accepted online', 'mhm-rentiva' );

		$body  = '<p class="mhm-legal-docs__line">' . esc_html( $how . ' · ' . self::when( (int) ( $acceptance['at'] ?? 0 ) ) ) . '</p>';
		$body .= self::delivery_badge( $booking_id, $doc );
		$body .= self::fingerprint( $doc, $booking_id );

		$changes  = AgreementCopy::diff_since_acceptance( $booking_id, $doc );
		$addenda  = AgreementCopy::addenda_of( $booking_id, $doc );
		$addendum = array() === $addenda ? null : end( $addenda );
		if ( array() !== $changes && ! AgreementCopy::copy_is_with_renter( $booking_id, $doc ) ) {
			$body .= '<p class="mhm-legal-docs__warn">' . esc_html__( 'The vehicle, dates or total changed after acceptance. The copy carries the changes as an addendum.', 'mhm-rentiva' ) . '</p>';
		}
		if ( null !== $addendum ) {
			$body .= '<p class="mhm-legal-docs__small">' . esc_html(
				sprintf(
					/* translators: 1: version number, 2: short fingerprint */
					__( 'Changes after acceptance: version %1$d · fingerprint %2$s', 'mhm-rentiva' ),
					(int) $addendum['version'],
					LegalRecord::short_hash( $addendum )
				)
			) . '</p>';
		}

		$email    = (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true );
		$emailed  = array() !== array_filter( LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] ), static fn ( array $row ): bool => 'email' === $row['method'] );
		$actions  = '<p class="mhm-legal-docs__actions">';
		$actions .= is_email( $email )
			? '<button type="button" class="button" data-mhm-legal-copy data-method="email">' . esc_html( $emailed ? __( 'Send again', 'mhm-rentiva' ) : __( 'Give copy', 'mhm-rentiva' ) ) . '</button>'
			: '<button type="button" class="button" data-mhm-legal-copy data-method="email" disabled>' . esc_html__( 'Give copy', 'mhm-rentiva' ) . '</button>';
		$actions .= ' <a class="button" href="' . esc_url( LegalPrintEndpoint::url( $booking_id, (string) $doc['doc_id'] ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Print', 'mhm-rentiva' ) . '</a>';
		$actions .= ' <button type="button" class="button-link" data-mhm-legal-copy data-method="printed">' . esc_html__( 'Mark as handed over', 'mhm-rentiva' ) . '</button>';
		$actions .= '</p>';
		if ( ! is_email( $email ) ) {
			$actions .= '<p class="mhm-legal-docs__small">' . esc_html__( 'This booking has no e-mail address. Give a printed copy.', 'mhm-rentiva' ) . '</p>';
		}
		if ( $erased ) {
			$actions = '';
		}

		return self::row(
			__( 'Rental agreement', 'mhm-rentiva' ),
			/* translators: %d: document version number */
			sprintf( __( 'version %d', 'mhm-rentiva' ), (int) $doc['version'] ),
			$body . $actions
		);
	}

	/**
	 * A handover or return record: its latest version, or that there is none yet.
	 */
	private static function record_row( int $booking_id, string $doc_type ): string {
		$doc   = LegalRecord::latest( $booking_id, $doc_type );
		$label = LegalDocRenderer::type_label( $doc_type );
		if ( null === $doc ) {
			return self::row( $label, '', '<p class="mhm-legal-docs__small">' . esc_html__( 'Not yet — issued from the Handover and return box.', 'mhm-rentiva' ) . '</p>' );
		}

		$body  = '<p class="mhm-legal-docs__line">' . esc_html( self::when( (int) $doc['created_at'] ) ) . '</p>';
		$body .= self::delivery_badge( $booking_id, $doc );
		$body .= self::fingerprint( $doc, $booking_id );
		$body .= '<p class="mhm-legal-docs__actions"><a class="button" href="' . esc_url( LegalPrintEndpoint::url( $booking_id, (string) $doc['doc_id'] ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Print', 'mhm-rentiva' ) . '</a></p>';

		/* translators: %d: document version number */
		return self::row( $label, sprintf( __( 'version %d', 'mhm-rentiva' ), (int) $doc['version'] ), $body );
	}

	/**
	 * How the document reached the renter, from its latest delivery.
	 */
	private static function delivery_badge( int $booking_id, array $doc ): string {
		$text = self::delivery_text( $booking_id, $doc ) ?? __( 'Copy not given', 'mhm-rentiva' );

		return '<p class="mhm-legal-docs__line"><span class="mhm-legal-docs__badge">' . esc_html( $text ) . '</span></p>';
	}

	/**
	 * How a document reached the renter, from its latest delivery, in plain
	 * text; null when it was not given at all.
	 */
	public static function delivery_text( int $booking_id, array $doc ): ?string {
		$rows = LegalDelivery::for_doc( $booking_id, (string) $doc['doc_id'] );
		$last = array() === $rows ? null : end( $rows );

		if ( null === $last ) {
			return null;
		} elseif ( 'printed' === $last['method'] ) {
			$user = get_userdata( (int) ( $last['handed_by'] ?? 0 ) );
			$text = $user
				/* translators: 1: date and time, 2: staff member's name */
				? sprintf( __( 'Handed over on paper %1$s (%2$s)', 'mhm-rentiva' ), self::when( (int) $last['at'] ), $user->display_name )
				/* translators: %s: date and time */
				: sprintf( __( 'Handed over on paper %s', 'mhm-rentiva' ), self::when( (int) $last['at'] ) );
		} elseif ( true === ( $last['test_mode'] ?? false ) ) {
			$text = __( 'Sent in test mode — it did not reach the renter', 'mhm-rentiva' );
		} elseif ( true !== ( $last['mail_ok'] ?? false ) ) {
			$text = __( 'The e-mail could not be sent — hand over a printed copy or try again', 'mhm-rentiva' );
		} else {
			/* translators: 1: date and time, 2: masked e-mail address */
			$text = sprintf( __( 'Sent by e-mail %1$s → %2$s', 'mhm-rentiva' ), self::when( (int) $last['at'] ), self::mask( (string) ( $last['to'] ?? '' ) ) );
		}

		return $text;
	}

	/**
	 * The document's fingerprint, and the date it is kept until only while the
	 * booking really is kept: an unlocked booking (unpaid, cancelled) can be
	 * deleted and its documents erased, whatever date the document carries.
	 */
	private static function fingerprint( array $doc, int $booking_id ): string {
		$text = sprintf(
			/* translators: %s: short document fingerprint */
			__( 'Fingerprint %s', 'mhm-rentiva' ),
			LegalRecord::short_hash( $doc )
		);
		if ( is_string( $doc['retain_until'] ?? null ) && '' !== $doc['retain_until'] && LegalLock::is_locked( $booking_id ) ) {
			$ts    = strtotime( $doc['retain_until'] . ' 00:00:00' );
			$text .= ' · ' . sprintf(
				/* translators: %s: date until which the document is kept */
				__( 'kept until %s', 'mhm-rentiva' ),
				false === $ts ? $doc['retain_until'] : wp_date( (string) get_option( 'date_format' ), $ts, new \DateTimeZone( 'UTC' ) )
			);
		}

		return '<p class="mhm-legal-docs__small">' . esc_html( $text ) . '</p>';
	}

	/**
	 * A notice for staff when an add-on says the documents carry the site's
	 * details in place of the vehicle owner's.
	 */
	private static function vendor_notice( int $booking_id ): string {
		if ( ! in_array( 'vendor_identity_missing', BusinessIdentity::for_booking( $booking_id )['warnings'], true ) ) {
			return '';
		}

		return '<p class="mhm-legal-docs__warn">' . esc_html__( 'This vehicle belongs to a vendor. The business details on its documents are the site\'s own.', 'mhm-rentiva' ) . '</p>';
	}

	private static function row( string $title, string $aside, string $body ): string {
		$head = '<p class="mhm-legal-docs__title"><strong>' . esc_html( $title ) . '</strong>';
		if ( '' !== $aside ) {
			$head .= ' <span class="mhm-legal-docs__small">' . esc_html( $aside ) . '</span>';
		}

		return '<div class="mhm-legal-docs__row">' . $head . '</p>' . $body . '</div>';
	}

	private static function none(): string {
		return '<p class="mhm-legal-docs__small">' . esc_html__( 'No record.', 'mhm-rentiva' ) . '</p>';
	}

	private static function when( int $ts ): string {
		return $ts > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}

	/**
	 * An address with its local part hidden after the first letter.
	 */
	public static function mask( string $email ): string {
		$at = strpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return $email;
		}

		return mb_substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}
}
