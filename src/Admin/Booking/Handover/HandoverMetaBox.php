<?php
declare(strict_types=1);

namespace MHMRentiva\Admin\Booking\Handover;

use MHMRentiva\Admin\Booking\Core\Status;
use MHMRentiva\Admin\Booking\Legal\AgreementCopy;
use MHMRentiva\Admin\Booking\Legal\AgreementSeal;
use MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox;
use MHMRentiva\Admin\Booking\Legal\ErasedBooking;
use MHMRentiva\Admin\Booking\Legal\LegalDelivery;
use MHMRentiva\Admin\Booking\Legal\LegalPrintEndpoint;
use MHMRentiva\Admin\Booking\Legal\LegalRecord;
use MHMRentiva\Admin\Booking\Resource\BookingResources;
use MHMRentiva\Admin\Core\LocationContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The booking screen's "Handover and return" box: one tab to issue the
 * handover record, one for the return record. It works without saving the
 * booking; everything goes through its own requests.
 *
 * An issued record is shown read-only with how it reached the renter; a
 * correction opens the same form filled in, and issues the next version.
 *
 * @since 6.6.0
 */
final class HandoverMetaBox {

	/**
	 * The form the box's fields belong to. The box is drawn inside WordPress'
	 * own edit form but saves through its own request; a field left to the edit
	 * form is checked by the browser on "Update" and, when empty in a hidden
	 * tab, stops the save without a message.
	 */
	public const FORM_ID = 'mhm-handover-form';

	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_footer-post.php', array( self::class, 'print_form' ) );
	}

	/**
	 * Only a vehicle is handed over: a booking without one gets no box.
	 *
	 * @param mixed $post The post being edited.
	 */
	public static function add( string $post_type = '', $post = null ): void {
		if ( $post instanceof \WP_Post && BookingResources::is_without_vehicle( $post->ID ) ) {
			return;
		}

		add_meta_box(
			'mhmrentiva_handover',
			__( 'Handover and return', 'mhm-rentiva' ),
			array( self::class, 'render' ),
			'mhmrentiva_booking',
			'normal',
			'high'
		);
	}

	public static function enqueue( string $hook ): void {
		global $post_type;
		if ( 'post.php' !== $hook || 'mhmrentiva_booking' !== $post_type ) {
			return;
		}

		wp_enqueue_style( 'mhm-rentiva-handover', MHMRENTIVA_PLUGIN_URL . 'assets/css/admin/handover.css', array(), MHMRENTIVA_VERSION );
		wp_enqueue_script( 'mhm-rentiva-handover', MHMRENTIVA_PLUGIN_URL . 'assets/js/admin/handover.js', array(), MHMRENTIVA_VERSION, true );
		wp_localize_script(
			'mhm-rentiva-handover',
			'mhmHandover',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'formId'  => self::FORM_ID,
				'nonce'   => wp_create_nonce( DocumentsMetaBox::NONCE ),
				'failed'  => __( 'The request failed. Please try again.', 'mhm-rentiva' ),
				'remove'  => __( 'Remove', 'mhm-rentiva' ),
				'area'    => __( 'Where on the vehicle', 'mhm-rentiva' ),
				'note'    => __( 'What it looks like', 'mhm-rentiva' ),
				'fault'   => __( 'Fault', 'mhm-rentiva' ),
				'driver'  => __( 'Additional driver\'s name', 'mhm-rentiva' ),
				'seen'    => __( 'Licence seen', 'mhm-rentiva' ),
				'classOk' => __( 'Licence class fits the vehicle', 'mhm-rentiva' ),
				'noWay'   => __( 'Choose at least one way to give the record.', 'mhm-rentiva' ),
			)
		);
	}

	/**
	 * The empty form the fields name; the script sends them, it never submits.
	 */
	public static function print_form(): void {
		if ( 'mhmrentiva_booking' !== get_post_type() ) {
			return;
		}

		echo '<form id="' . esc_attr( self::FORM_ID ) . '" method="dialog" hidden></form>';
	}

	public static function render( \WP_Post $post ): void {
		echo '<div class="mhm-handover" data-mhm-handover data-booking="' . esc_attr( (string) $post->ID ) . '">';
		echo wp_kses( self::render_html( (int) $post->ID ), self::allowed_html() );
		echo '</div>';
	}

	/**
	 * What the box's HTML may hold: the post tags and the form controls it
	 * draws. data-* and aria-label come with every tag.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$common  = array(
			'type'          => true,
			'id'            => true,
			'class'         => true,
			'value'         => true,
			'checked'       => true,
			'disabled'      => true,
			'required'      => true,
			'form'          => true,
			'hidden'        => true,
			'min'           => true,
			'max'           => true,
			'inputmode'     => true,
			'rows'          => true,
			'role'          => true,
			'aria-label'    => true,
			'aria-selected' => true,
			'aria-controls' => true,
			'data-*'        => true,
		);
		foreach ( array( 'input', 'textarea', 'button', 'details', 'summary', 'section', 'label', 'ol', 'ul', 'li', 'div', 'p', 'span' ) as $tag ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? array(), $common );
		}
		$allowed['label']['for'] = true;

		return $allowed;
	}

	/**
	 * The box's content (without its outer wrapper), every part escaped.
	 */
	public static function render_html( int $booking_id ): string {
		if ( \MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox::unsaved( $booking_id ) ) {
			return '<p class="description">' . esc_html( \MHMRentiva\Admin\Booking\Legal\DocumentsMetaBox::unsaved_notice() ) . '</p>';
		}
		$pickup = LegalRecord::latest( $booking_id, HandoverRecord::PICKUP );
		$return = LegalRecord::latest( $booking_id, HandoverRecord::RETURN );
		$status = Status::get( $booking_id );

		$html  = '<p class="mhm-handover__msg" role="status" aria-live="polite"></p>';
		$html .= '<div class="mhm-handover__tabs" role="tablist">';
		$html .= self::tab( 'pickup', __( 'Handover', 'mhm-rentiva' ), null === $pickup ? __( 'Not given', 'mhm-rentiva' ) : self::badge( $booking_id, $pickup ), true );
		$html .= self::tab( 'return', _x( 'Return', 'handover box tab: the vehicle coming back', 'mhm-rentiva' ), null === $return ? ( null === HandoverRecord::delivered_pickup( $booking_id ) ? __( 'Waiting for the handover record', 'mhm-rentiva' ) : __( 'Not given', 'mhm-rentiva' ) ) : self::badge( $booking_id, $return ), false );
		$html .= '</div>';

		if ( ErasedBooking::is_erased( $booking_id ) ) {
			$closed = '<p class="mhm-handover__note">' . esc_html( ErasedBooking::notice() ) . '</p>';
		} elseif ( in_array( $status, array( Status::CANCELLED, Status::REFUNDED ), true ) ) {
			$closed = '<p class="mhm-handover__note">' . esc_html__( 'This booking is cancelled or refunded; no record can be issued for it.', 'mhm-rentiva' ) . '</p>';
		}

		$html .= '<div class="mhm-handover__panel" role="tabpanel" id="mhm-handover-panel-pickup" aria-labelledby="mhm-handover-tab-pickup">';
		$html .= self::context_line( $booking_id, $status );
		$html .= null === $pickup ? ( $closed ?? self::pickup_form( $booking_id, $status, null ) ) : self::issued( $booking_id, $pickup ) . ( isset( $closed ) ? '' : self::correction( self::pickup_form( $booking_id, $status, $pickup ), (int) $pickup['version'] ) );
		$html .= '</div>';

		$html .= '<div class="mhm-handover__panel" role="tabpanel" id="mhm-handover-panel-return" aria-labelledby="mhm-handover-tab-return" hidden>';
		$html .= self::context_line( $booking_id, $status );
		$html .= null === $return ? ( $closed ?? self::return_form( $booking_id, $status, null ) ) : self::issued( $booking_id, $return ) . ( isset( $closed ) ? '' : self::correction( self::return_form( $booking_id, $status, $return ), (int) $return['version'] ) );
		$html .= '</div>';

		return self::own_fields( $html );
	}

	/**
	 * Every field of the box names the box's own form, whichever part drew it.
	 */
	private static function own_fields( string $html ): string {
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			if ( in_array( $tags->get_tag(), array( 'INPUT', 'TEXTAREA' ), true ) ) {
				$tags->set_attribute( 'form', self::FORM_ID );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * How a record reached the renter, as the tab and the box say it.
	 */
	public static function badge( int $booking_id, array $doc ): string {
		return DocumentsMetaBox::delivery_text( $booking_id, $doc ) ?? __( 'Sealed, not given to the renter yet', 'mhm-rentiva' );
	}

	/**
	 * A note the box shows at a decision point. A country profile may replace
	 * it with what its rules say.
	 *
	 * @param string $key 'no_agreement', 'no_pickup_doc', 'contactless_not_electronic' or 'found_items'.
	 */
	public static function notice( string $key, int $booking_id ): string {
		$defaults = array(
			'no_agreement'               => __( 'This booking has no agreement acceptance record (the agreement was switched off, or the booking was entered by staff), so there is no copy to give.', 'mhm-rentiva' ),
			'no_pickup_doc'              => __( 'The renter has not received a handover record for this booking. Without one, the condition the vehicle was handed over in is not on record.', 'mhm-rentiva' ),
			'contactless_not_electronic' => __( 'The renter was not there when the vehicle was returned, and the record is not being e-mailed to them.', 'mhm-rentiva' ),
			'found_items'                => __( 'Items found in the vehicle are listed on the record.', 'mhm-rentiva' ),
		);

		/**
		 * Filters a note of the handover box.
		 *
		 * @since 6.6.0
		 *
		 * @param string $text       The note, plain text.
		 * @param string $key        'no_agreement', 'no_pickup_doc', 'contactless_not_electronic' or 'found_items'.
		 * @param int    $booking_id Booking ID.
		 */
		$text = apply_filters( 'mhmrentiva_handover_notice', $defaults[ $key ] ?? '', $key, $booking_id );

		return is_string( $text ) ? $text : '';
	}

	private static function tab( string $id, string $label, string $badge, bool $selected ): string {
		return '<button type="button" role="tab" class="mhm-handover__tab" id="mhm-handover-tab-' . esc_attr( $id ) . '" aria-controls="mhm-handover-panel-' . esc_attr( $id ) . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" data-mhm-handover-tab="' . esc_attr( $id ) . '">'
			. '<span class="mhm-handover__tab-label">' . esc_html( $label ) . '</span> <span class="mhm-handover__badge">' . esc_html( $badge ) . '</span></button>';
	}

	private static function context_line( int $booking_id, string $status ): string {
		$start = (int) get_post_meta( $booking_id, '_mhmrentiva_start_ts', true );
		$parts = array( sprintf( /* translators: %s: booking status */ __( 'Status: %s', 'mhm-rentiva' ), Status::get_label( $status ) ) );
		if ( $start > 0 ) {
			/* translators: %s: date and time */
			$parts[] = sprintf( __( 'Pickup %s', 'mhm-rentiva' ), self::when( $start ) );
		}
		$place = self::default_place( $booking_id );
		if ( '' !== $place ) {
			$parts[] = $place;
		}

		return '<p class="mhm-handover__context">' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	}

	/**
	 * An issued record, read-only, with what can still be done.
	 */
	private static function issued( int $booking_id, array $doc ): string {
		$p     = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		$given = LegalDelivery::was_delivered( $booking_id, (string) $doc['doc_id'] );

		$html  = '<div class="mhm-handover__issued">';
		$html .= '<p><span class="mhm-handover__badge">' . esc_html( self::badge( $booking_id, $doc ) ) . '</span> ';
		$html .= '<span class="mhm-handover__small">' . esc_html(
			sprintf(
				/* translators: 1: version number, 2: short fingerprint */
				__( 'version %1$d · fingerprint %2$s', 'mhm-rentiva' ),
				(int) $doc['version'],
				LegalRecord::short_hash( $doc )
			)
		) . '</span></p>';
		$html .= '<p class="mhm-handover__summary">' . esc_html( self::summary( $p ) ) . '</p>';

		$package   = HandoverAjax::print_package( $booking_id, $doc, false );
		$print     = is_array( $package ) ? $package : array( (string) $doc['doc_id'] );
		$package   = $print;
		$closed    = in_array( Status::get( $booking_id ), array( Status::CANCELLED, Status::REFUNDED ), true );
		$can_email = ! $given && ! $closed && is_email( (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true ) ) && ! HandoverAjax::emailed( $booking_id, $doc );

		$html .= '<p class="mhm-handover__actions">';
		$html .= '<a class="button" href="' . esc_url( LegalPrintEndpoint::url( $booking_id, $print ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Print', 'mhm-rentiva' ) . '</a>';
		if ( ! $given && ! $closed ) {
			$label = count( $package ) > 1
				? __( 'Mark the printed agreement and record as handed over', 'mhm-rentiva' )
				: __( 'Mark as handed over on paper', 'mhm-rentiva' );
			$html .= ' <button type="button" class="button" data-mhm-handover-printed="' . esc_attr( implode( ',', $package ) ) . '">' . esc_html( $label ) . '</button>';
			if ( $can_email ) {
				$html .= ' <button type="button" class="button button-primary" data-mhm-handover-complete data-type="' . esc_attr( (string) $doc['doc_type'] ) . '" data-request-key="' . esc_attr( (string) $doc['request_key'] ) . '">' . esc_html__( 'Send by e-mail', 'mhm-rentiva' ) . '</button>';
			}
		}
		$html .= '</p>';
		if ( ! $given && ! $closed ) {
			$html .= '<p class="mhm-handover__warn">' . esc_html(
				$can_email
					? __( 'The renter does not have this record yet. Send it by e-mail, or print it, hand it over and confirm it here.', 'mhm-rentiva' )
					: __( 'The renter does not have this record yet. Print it, hand it over and confirm it here.', 'mhm-rentiva' )
			) . '</p>';
		}
		$html .= '</div>';

		return $html;
	}

	private static function correction( string $form, int $version ): string {
		return '<details class="mhm-handover__correction"><summary>' . esc_html(
			sprintf(
				/* translators: %d: the version number a correction opens */
				__( 'Make a correction (opens version %d)', 'mhm-rentiva' ),
				$version + 1
			)
		) . '</summary><p class="mhm-handover__small">' . esc_html(
			sprintf(
				/* translators: 1: the new version number, 2: the current version number */
				__( 'Version %2$d stays valid until version %1$d is issued.', 'mhm-rentiva' ),
				$version + 1,
				$version
			)
		) . '</p>' . $form . '</details>';
	}

	/**
	 * The handover form; filled from a record when it corrects one.
	 */
	private static function pickup_form( int $booking_id, string $status, ?array $doc ): string {
		$p    = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		$id   = 'mhm-ho-p' . ( null === $doc ? '' : '-' . (int) $doc['version'] );
		$at   = (int) ( $p['at'] ?? 0 );
		$at   = $at > 0 ? $at : time();
		$fuel = (string) ( $p['energy']['type'] ?? get_post_meta( (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true ), '_mhmrentiva_fuel_type', true ) );
		$html = '<div class="mhm-handover__form" data-mhm-handover-form data-type="' . esc_attr( HandoverRecord::PICKUP ) . '"' . ( null === $doc ? '' : ' data-supersedes="' . esc_attr( (string) $doc['doc_id'] ) . '"' ) . '>';

		if ( null === $doc ) {
			$html .= self::section( '1', __( 'Rental agreement copy', 'mhm-rentiva' ), self::agreement_step( $booking_id, $id ) );
		}

		$html .= self::section(
			null === $doc ? '2' : '1',
			__( 'Vehicle and time', 'mhm-rentiva' ),
			'<div class="mhm-handover__grid">'
				. self::input( $id . '-at', 'at', __( 'Handed over at', 'mhm-rentiva' ), 'datetime-local', wp_date( 'Y-m-d\TH:i', $at ), true )
				. self::input( $id . '-place', 'place', __( 'Place', 'mhm-rentiva' ), 'text', (string) ( $p['place'] ?? self::default_place( $booking_id ) ) )
				. self::input( $id . '-km', 'odometer_km', __( 'Odometer (km)', 'mhm-rentiva' ), 'number', isset( $p['odometer_km'] ) ? (string) $p['odometer_km'] : '' )
				. self::energy( $id, $fuel, $p['energy']['level_pct'] ?? null )
			. '</div>'
		);

		$html .= self::section(
			null === $doc ? '3' : '2',
			__( 'Damage and faults already on the vehicle', 'mhm-rentiva' ),
			self::rows( 'damages', is_array( $p['damages'] ?? null ) ? $p['damages'] : array(), array( 'area', 'note' ), __( 'Add damage', 'mhm-rentiva' ), __( 'No damage recorded.', 'mhm-rentiva' ) )
			. '<p class="mhm-handover__label">' . esc_html__( 'Faults', 'mhm-rentiva' ) . '</p>'
			. self::rows( 'faults', is_array( $p['faults'] ?? null ) ? $p['faults'] : array(), array( 'note' ), __( 'Add fault', 'mhm-rentiva' ), __( 'No fault recorded.', 'mhm-rentiva' ) )
		);

		$html .= self::section( null === $doc ? '4' : '3', __( 'Equipment check', 'mhm-rentiva' ), self::equipment( $booking_id, $id, is_array( $p['equipment_check'] ?? null ) ? $p['equipment_check'] : null ) );
		$html .= self::section( null === $doc ? '5' : '4', __( 'Drivers', 'mhm-rentiva' ), self::drivers( $booking_id, $id, is_array( $p['driver_checks'] ?? null ) ? $p['driver_checks'] : null ) . self::staff( $id, $p ) );

		$set_status = in_array( $status, array( Status::CONFIRMED, Status::COMPLETED ), true ) && null === $doc
			? sprintf( /* translators: %s: booking status name */ __( 'Set the booking status to "%s"', 'mhm-rentiva' ), Status::get_label( Status::IN_PROGRESS ) )
			: '';
		$agreement  = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		$button     = null === $doc && null !== $agreement && ! AgreementCopy::copy_is_with_renter( $booking_id, $agreement )
			? __( 'Give the agreement and the handover record', 'mhm-rentiva' )
			: ( null === $doc ? __( 'Issue the handover record', 'mhm-rentiva' ) : __( 'Issue the correction', 'mhm-rentiva' ) );
		$html      .= self::section( null === $doc ? '6' : '5', __( 'Give it to the renter', 'mhm-rentiva' ), self::delivery( $booking_id, $id, $set_status, $button ) );

		return $html . '</div>';
	}

	/**
	 * The return form; filled from a record when it corrects one.
	 */
	private static function return_form( int $booking_id, string $status, ?array $doc ): string {
		$p      = is_array( $doc['payload'] ?? null ) ? $doc['payload'] : array();
		$id     = 'mhm-ho-r' . ( null === $doc ? '' : '-' . (int) $doc['version'] );
		$pickup = HandoverRecord::delivered_pickup( $booking_id );
		$pp     = is_array( $pickup['payload'] ?? null ) ? $pickup['payload'] : array();
		$at     = (int) ( $p['received_at'] ?? 0 );
		$html   = '<div class="mhm-handover__form" data-mhm-handover-form data-type="' . esc_attr( HandoverRecord::RETURN ) . '"' . ( null === $doc ? '' : ' data-supersedes="' . esc_attr( (string) $doc['doc_id'] ) . '"' ) . '>';

		$newest = LegalRecord::latest( $booking_id, HandoverRecord::PICKUP );
		if ( null !== $pickup && null !== $newest && $newest['doc_id'] !== $pickup['doc_id'] ) {
			$html .= '<p class="mhm-handover__warn">' . esc_html(
				sprintf(
					/* translators: 1: version number the renter has, 2: newer version number not given yet */
					__( 'The values at handover are from version %1$d, the one the renter received. Version %2$d has not been given to the renter.', 'mhm-rentiva' ),
					(int) $pickup['version'],
					(int) $newest['version']
				)
			) . '</p>';
		}

		if ( null === $pickup && null === $doc ) {
			$html .= '<div class="mhm-handover__warn">' . esc_html( self::notice( 'no_pickup_doc', $booking_id ) ) . '</div>'
				. self::textarea( $id . '-no-pickup', 'reason-no_pickup_doc', __( 'Reason to issue the return record without it', 'mhm-rentiva' ), '', true );
		}

		$fuel  = (string) ( $pp['energy']['type'] ?? get_post_meta( (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true ), '_mhmrentiva_fuel_type', true ) );
		$rows  = '<table class="mhm-handover__compare"><thead><tr><th scope="col"></th><th scope="col">' . esc_html__( 'At handover', 'mhm-rentiva' ) . '</th><th scope="col">' . esc_html__( 'At return', 'mhm-rentiva' ) . '</th></tr></thead><tbody>';
		$rows .= '<tr><th scope="row"><label for="' . esc_attr( $id . '-at' ) . '">' . esc_html__( 'Taken back at', 'mhm-rentiva' ) . '</label></th><td>' . esc_html( self::when( (int) ( $pp['at'] ?? 0 ) ) ) . '</td><td><input type="datetime-local" id="' . esc_attr( $id . '-at' ) . '" data-field="received_at" required value="' . esc_attr( wp_date( 'Y-m-d\TH:i', $at > 0 ? $at : time() ) ) . '"></td></tr>';
		$rows .= '<tr><th scope="row"><label for="' . esc_attr( $id . '-km' ) . '">' . esc_html__( 'Odometer (km)', 'mhm-rentiva' ) . '</label></th><td>' . esc_html( isset( $pp['odometer_km'] ) ? number_format_i18n( (int) $pp['odometer_km'] ) : '—' ) . '</td><td><input type="number" min="0" id="' . esc_attr( $id . '-km' ) . '" data-field="odometer_km" value="' . esc_attr( isset( $p['odometer_km'] ) ? (string) $p['odometer_km'] : '' ) . '"></td></tr>';
		$rows .= '<tr><th scope="row"><label for="' . esc_attr( $id . '-energy' ) . '">' . esc_html( self::energy_label( $fuel ) ) . '</label></th><td>' . esc_html( isset( $pp['energy']['level_pct'] ) ? self::percent( (int) $pp['energy']['level_pct'] ) : '—' ) . '</td><td><input type="number" min="0" max="100" id="' . esc_attr( $id . '-energy' ) . '" data-field="energy_pct" value="' . esc_attr( isset( $p['energy']['level_pct'] ) ? (string) $p['energy']['level_pct'] : '' ) . '"> %</td></tr>';
		$rows .= '</tbody></table>';
		$html .= self::section( '1', __( 'At handover and at return', 'mhm-rentiva' ), $rows );

		$before = '';
		foreach ( is_array( $pp['damages'] ?? null ) ? $pp['damages'] : array() as $damage ) {
			if ( is_array( $damage ) ) {
				$before .= '<li>' . esc_html( trim( strtoupper( (string) ( $damage['ref'] ?? '' ) ) . ' ' . (string) ( $damage['area'] ?? '' ) . ' — ' . (string) ( $damage['note'] ?? '' ) ) ) . ' <span class="mhm-handover__small">' . esc_html__( 'at handover', 'mhm-rentiva' ) . '</span></li>';
			}
		}
		$new   = array_values( array_filter( is_array( $p['damages'] ?? null ) ? $p['damages'] : array(), static fn ( $d ): bool => is_array( $d ) && false === ( $d['preexisting'] ?? false ) ) );
		$html .= self::section(
			'2',
			__( 'Damage', 'mhm-rentiva' ),
			( '' === $before ? '' : '<ul class="mhm-handover__list">' . $before . '</ul>' )
			. self::rows( 'damages', $new, array( 'area', 'note' ), __( 'Add new damage', 'mhm-rentiva' ), __( 'No new damage recorded.', 'mhm-rentiva' ) )
		);

		$contactless = true === ( $p['contactless'] ?? false );
		$dropped     = (int) ( $p['dropped_at'] ?? 0 );
		$html       .= self::section(
			'3',
			__( 'Return details', 'mhm-rentiva' ),
			'<p><label><input type="checkbox" data-field="contactless" data-mhm-handover-contactless' . self::on( $contactless ) . '> ' . esc_html__( 'Contactless return (the renter left the vehicle)', 'mhm-rentiva' ) . '</label></p>'
			. '<div data-mhm-handover-dropped' . ( $contactless ? '' : ' hidden' ) . '>' . self::input( $id . '-dropped', 'dropped_at', __( 'When the renter left it', 'mhm-rentiva' ), 'datetime-local', $dropped > 0 ? wp_date( 'Y-m-d\TH:i', $dropped ) : '' ) . '</div>'
			. '<p class="mhm-handover__warn" data-mhm-handover-contactless-warn hidden>' . esc_html( self::notice( 'contactless_not_electronic', $booking_id ) ) . '</p>'
			. self::textarea( $id . '-found', 'found_items', __( 'Items found in the vehicle', 'mhm-rentiva' ), (string) ( $p['found_items'] ?? '' ), false, self::notice( 'found_items', $booking_id ) )
			. self::staff( $id, $p )
		);

		$set_status = in_array( $status, array( Status::PENDING, Status::CONFIRMED, Status::IN_PROGRESS ), true ) && null === $doc
			? sprintf( /* translators: %s: booking status name */ __( 'Set the booking status to "%s"', 'mhm-rentiva' ), Status::get_label( Status::COMPLETED ) )
			: '';
		$html      .= self::section( '4', __( 'Give it to the renter', 'mhm-rentiva' ), self::delivery( $booking_id, $id, $set_status, null === $doc ? __( 'Issue the return record', 'mhm-rentiva' ) : __( 'Issue the correction', 'mhm-rentiva' ) ) );

		return $html . '</div>';
	}

	/**
	 * Where the renter's agreement copy stands, and what the box does about it.
	 */
	private static function agreement_step( int $booking_id, string $id ): string {
		$agreement = LegalRecord::latest( $booking_id, AgreementSeal::DOC_TYPE );
		if ( null === $agreement ) {
			return '<p class="mhm-handover__warn">' . esc_html( self::notice( 'no_agreement', $booking_id ) ) . '</p>'
				. '<p><label class="mhm-handover__disabled"><input type="radio" disabled> ' . esc_html__( 'A copy signed on paper was received (not available in this version)', 'mhm-rentiva' ) . '</label></p>'
				. '<p><label><input type="radio" checked> ' . esc_html__( 'Continue without the agreement copy', 'mhm-rentiva' ) . '</label></p>'
				. self::textarea( $id . '-no-agreement', 'reason-agreement', _x( 'Reason', 'written justification for going on without something', 'mhm-rentiva' ), '', true, __( 'The reason is written on the record.', 'mhm-rentiva' ) );
		}

		$acceptance = is_array( $agreement['payload']['acceptance'] ?? null ) ? $agreement['payload']['acceptance'] : array();
		if ( AgreementCopy::copy_is_with_renter( $booking_id, $agreement ) ) {
			return '<p>' . esc_html(
				sprintf(
					/* translators: %s: how the copy reached the renter */
					__( 'The renter has the agreement copy: %s.', 'mhm-rentiva' ),
					DocumentsMetaBox::delivery_text( $booking_id, $agreement ) ?? ''
				)
			) . '</p>';
		}

		return '<p>' . esc_html(
			sprintf(
				/* translators: 1: date and time the renter accepted, 2: agreement version number */
				__( 'The renter accepted the agreement online on %1$s (version %2$d). The copy has not been given yet; the action below gives the copy first, then the handover record.', 'mhm-rentiva' ),
				self::when( (int) ( $acceptance['at'] ?? 0 ) ),
				(int) $agreement['version']
			)
		) . '</p>';
	}

	private static function energy( string $id, string $fuel, $level ): string {
		$html  = '<div class="mhm-handover__field"><label for="' . esc_attr( $id . '-energy' ) . '">' . esc_html( self::energy_label( $fuel ) ) . '</label>';
		$html .= '<span class="mhm-handover__energy"><input type="number" min="0" max="100" id="' . esc_attr( $id . '-energy' ) . '" data-field="energy_pct" value="' . esc_attr( null === $level ? '' : (string) $level ) . '"> %';
		// The shortcuts wrap as one group: in a narrow column "Full" alone fell
		// to the next line (K2, K2 PR 5).
		$html .= ' <span class="mhm-handover__energy-quick">';
		foreach ( array(
			25  => '¼',
			50  => '½',
			75  => '¾',
			100 => __( 'Full', 'mhm-rentiva' ),
		) as $pct => $label ) {
			$html .= '<button type="button" class="button button-small" data-mhm-handover-energy="' . esc_attr( (string) $pct ) . '">' . esc_html( $label ) . '</button>';
		}

		return $html . '</span></span></div>';
	}

	/**
	 * A level as the reader's language writes a percentage.
	 */
	public static function percent( int $value ): string {
		/* translators: %d: a percentage, 0 to 100 */
		return sprintf( __( '%d %%', 'mhm-rentiva' ), $value );
	}

	private static function energy_label( string $fuel ): string {
		return 'electric' === $fuel ? __( 'Charge level', 'mhm-rentiva' ) : __( 'Fuel level', 'mhm-rentiva' );
	}

	/**
	 * Repeatable rows (damage, faults): the rows given, and a button to add one.
	 *
	 * @param array<int, mixed> $values
	 * @param string[]          $keys
	 */
	private static function rows( string $list, array $values, array $keys, string $add, string $empty ): string {
		$html = '<ol class="mhm-handover__rows" data-list="' . esc_attr( $list ) . '" data-keys="' . esc_attr( implode( ',', $keys ) ) . '" data-empty="' . esc_attr( $empty ) . '">';
		foreach ( $values as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$html .= '<li class="mhm-handover__row">';
			foreach ( $keys as $key ) {
				$label = 'area' === $key ? __( 'Where on the vehicle', 'mhm-rentiva' ) : ( 'faults' === $list ? __( 'Fault', 'mhm-rentiva' ) : __( 'What it looks like', 'mhm-rentiva' ) );
				// The note is multi-line: the record keeps its line breaks
				// (HandoverRecord::text) and the printed copy shows them (nl2br).
				$html .= 'note' === $key
					? '<textarea rows="2" data-key="note" aria-label="' . esc_attr( $label ) . '">' . esc_textarea( (string) ( $row[ $key ] ?? '' ) ) . '</textarea>'
					: '<input type="text" data-key="' . esc_attr( $key ) . '" aria-label="' . esc_attr( $label ) . '" value="' . esc_attr( (string) ( $row[ $key ] ?? '' ) ) . '">';
			}
			$html .= ' <button type="button" class="button-link" data-mhm-handover-remove>' . esc_html__( 'Remove', 'mhm-rentiva' ) . '</button></li>';
		}
		$html .= '</ol>';
		if ( array() === $values ) {
			$html .= '<p class="mhm-handover__small" data-empty-note>' . esc_html( $empty ) . '</p>';
		}

		return $html . '<p><button type="button" class="button" data-mhm-handover-add="' . esc_attr( $list ) . '">+ ' . esc_html( $add ) . '</button></p>';
	}

	/**
	 * The vehicle's own equipment, ticked unless a record says otherwise.
	 *
	 * @param array<int, mixed>|null $checked
	 */
	private static function equipment( int $booking_id, string $id, ?array $checked ): string {
		$items = HandoverRecord::build_payload( $booking_id, HandoverRecord::PICKUP, array() )['equipment_check'];
		if ( array() === $items ) {
			return '<p class="mhm-handover__small">' . esc_html__( 'No equipment is listed for this vehicle.', 'mhm-rentiva' ) . '</p>';
		}

		$was = array();
		foreach ( (array) $checked as $item ) {
			if ( is_array( $item ) && isset( $item['key'] ) ) {
				$was[ (string) $item['key'] ] = (bool) ( $item['ok'] ?? false );
			}
		}

		$html = '<ul class="mhm-handover__checks">';
		foreach ( $items as $item ) {
			$on    = null === $checked ? true : ( $was[ $item['key'] ] ?? false );
			$html .= '<li><label><input type="checkbox" data-equipment="' . esc_attr( $item['key'] ) . '"' . self::on( $on ) . '> ' . esc_html( $item['label'] ) . '</label></li>';
		}

		return $html . '</ul><p class="mhm-handover__small">' . esc_html__( 'The list comes from the vehicle\'s equipment. An unticked item is recorded as missing at handover.', 'mhm-rentiva' ) . '</p>';
	}

	/**
	 * The renter, then any additional drivers; names and the two checks only.
	 *
	 * @param array<int, mixed>|null $drivers
	 */
	private static function drivers( int $booking_id, string $id, ?array $drivers ): string {
		if ( null === $drivers ) {
			$drivers = array(
				array(
					'name'             => (string) get_post_meta( $booking_id, '_mhmrentiva_customer_name', true ),
					'role'             => 'renter',
					'licence_seen'     => false,
					'licence_class_ok' => false,
				),
			);
		}

		$html = '<ol class="mhm-handover__rows" data-list="drivers">';
		foreach ( $drivers as $driver ) {
			if ( ! is_array( $driver ) ) {
				continue;
			}
			$renter = 'renter' === ( $driver['role'] ?? '' );
			$html  .= '<li class="mhm-handover__row mhm-handover__driver" data-role="' . ( $renter ? 'renter' : 'additional' ) . '">'
				. ( $renter
					? '<strong>' . esc_html( (string) ( $driver['name'] ?? '' ) ) . '</strong> <span class="mhm-handover__small">' . esc_html__( 'renter', 'mhm-rentiva' ) . '</span><input type="hidden" data-key="name" value="' . esc_attr( (string) ( $driver['name'] ?? '' ) ) . '">'
					: '<input type="text" data-key="name" aria-label="' . esc_attr__( 'Additional driver\'s name', 'mhm-rentiva' ) . '" value="' . esc_attr( (string) ( $driver['name'] ?? '' ) ) . '">' )
				. ' <label><input type="checkbox" data-key="licence_seen"' . self::on( true === ( $driver['licence_seen'] ?? false ) ) . '> ' . esc_html__( 'Licence seen', 'mhm-rentiva' ) . '</label>'
				. ' <label><input type="checkbox" data-key="licence_class_ok"' . self::on( true === ( $driver['licence_class_ok'] ?? false ) ) . '> ' . esc_html__( 'Licence class fits the vehicle', 'mhm-rentiva' ) . '</label>'
				. ( $renter ? '' : ' <button type="button" class="button-link" data-mhm-handover-remove>' . esc_html__( 'Remove', 'mhm-rentiva' ) . '</button>' )
				. '</li>';
		}
		$html .= '</ol><p><button type="button" class="button" data-mhm-handover-add="drivers">+ ' . esc_html__( 'Add an additional driver', 'mhm-rentiva' ) . '</button></p>';

		return $html . '<p class="mhm-handover__small">' . esc_html__( 'The licence number is not recorded in this version; only that the licence was seen.', 'mhm-rentiva' ) . '</p>';
	}

	/**
	 * @param array<string, mixed> $p
	 */
	private static function staff( string $id, array $p ): string {
		$name = (string) ( $p['staff_name'] ?? wp_get_current_user()->display_name );

		return '<div class="mhm-handover__grid">'
			. self::input( $id . '-staff', 'staff_name', __( 'Staff member', 'mhm-rentiva' ), 'text', $name )
			. self::input( $id . '-notes', 'notes', __( 'Note (optional)', 'mhm-rentiva' ), 'text', (string) ( $p['notes'] ?? '' ) )
			. '</div>';
	}

	/**
	 * The ways to give the record, the status option and the button.
	 */
	private static function delivery( int $booking_id, string $id, string $set_status, string $button ): string {
		$email = (string) get_post_meta( $booking_id, '_mhmrentiva_customer_email', true );
		$html  = '<ul class="mhm-handover__ways">';
		$html .= is_email( $email )
			? '<li><label><input type="checkbox" data-method="email" checked> ' . esc_html(
				sprintf(
					/* translators: %s: masked e-mail address */
					__( 'Send by e-mail → %s', 'mhm-rentiva' ),
					DocumentsMetaBox::mask( $email )
				)
			) . '</label></li>'
			: '<li><label class="mhm-handover__disabled"><input type="checkbox" data-method="email" disabled> ' . esc_html__( 'Send by e-mail — the booking has no e-mail address', 'mhm-rentiva' ) . '</label></li>';
		$html .= '<li><label><input type="checkbox" data-method="printed"' . self::on( ! is_email( $email ) ) . '> ' . esc_html__( 'Printed copy (print it and hand it over)', 'mhm-rentiva' ) . '</label></li>';
		if ( '' !== $set_status ) {
			$html .= '<li><label><input type="checkbox" data-field="set_status" checked> ' . esc_html( $set_status ) . '</label></li>';
		}
		$html .= '</ul>';

		$html .= '<div class="mhm-handover__missing" data-mhm-handover-missing hidden>'
			. '<p class="mhm-handover__warn" data-mhm-handover-missing-list></p>'
			. self::textarea( $id . '-missing', 'reason-missing_fields', __( 'Reason for leaving them empty', 'mhm-rentiva' ), '', false )
			. '<p class="mhm-handover__small">' . esc_html__( 'The record is not blocked; the reason stays on it.', 'mhm-rentiva' ) . '</p></div>';

		return $html . '<p class="mhm-handover__actions"><button type="button" class="button button-primary" data-mhm-handover-issue>' . esc_html( $button ) . '</button></p>'
			. '<p class="mhm-handover__small">' . esc_html__( 'An issued record cannot be changed; a correction opens a new version.', 'mhm-rentiva' ) . '</p>';
	}

	private static function section( string $number, string $title, string $body ): string {
		return '<section class="mhm-handover__section"><h3 class="mhm-handover__heading">' . esc_html( $number . ' · ' . $title ) . '</h3>' . $body . '</section>';
	}

	private static function input( string $id, string $field, string $label, string $type, string $value, bool $required = false ): string {
		$extra = 'number' === $type ? ' min="0" inputmode="numeric"' : '';

		return '<div class="mhm-handover__field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" data-field="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '"' . $extra . ( $required ? ' required' : '' ) . '></div>';
	}

	private static function textarea( string $id, string $field, string $label, string $value, bool $required, string $help = '' ): string {
		return '<div class="mhm-handover__field mhm-handover__field--wide"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' *' : '' ) . '</label>'
			. '<textarea id="' . esc_attr( $id ) . '" rows="2" data-field="' . esc_attr( $field ) . '"' . ( $required ? ' required' : '' ) . '>' . esc_textarea( $value ) . '</textarea>'
			. ( '' === $help ? '' : '<span class="mhm-handover__small">' . esc_html( $help ) . '</span>' ) . '</div>';
	}

	/**
	 * One line about the record: when, where, odometer, level, damage, drivers.
	 *
	 * @param array<string, mixed> $p
	 */
	private static function summary( array $p ): string {
		$parts = array( self::when( (int) ( $p['at'] ?? 0 ) ) );
		if ( '' !== (string) ( $p['place'] ?? '' ) ) {
			$parts[] = (string) $p['place'];
		}
		if ( isset( $p['odometer_km'] ) ) {
			$parts[] = number_format_i18n( (int) $p['odometer_km'] ) . ' km';
		}
		if ( isset( $p['energy']['level_pct'] ) ) {
			$parts[] = self::energy_label( (string) ( $p['energy']['type'] ?? '' ) ) . ' ' . self::percent( (int) $p['energy']['level_pct'] );
		}
		$damages = is_array( $p['damages'] ?? null ) ? count( $p['damages'] ) : 0;
		/* translators: %d: number of damage items */
		$parts[] = sprintf( _n( '%d damage item', '%d damage items', $damages, 'mhm-rentiva' ), $damages );
		if ( true === ( $p['contactless'] ?? false ) ) {
			$parts[] = __( 'contactless return', 'mhm-rentiva' );
		}
		if ( '' !== (string) ( $p['staff_name'] ?? '' ) ) {
			/* translators: %s: staff member's name */
			$parts[] = sprintf( __( 'by %s', 'mhm-rentiva' ), (string) $p['staff_name'] );
		}

		return implode( ' · ', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) );
	}

	private static function default_place( int $booking_id ): string {
		$vehicle_id = (int) get_post_meta( $booking_id, '_mhmrentiva_vehicle_id', true );
		$location   = $vehicle_id > 0 ? LocationContext::for_vehicle( $vehicle_id ) : null;

		return is_object( $location ) && isset( $location->name ) ? (string) $location->name : '';
	}


	/**
	 * The `checked` attribute, written the way the box's kses keeps it.
	 */
	private static function on( bool $checked ): string {
		return $checked ? ' checked' : '';
	}

	private static function when( int $ts ): string {
		return $ts > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : '';
	}
}
