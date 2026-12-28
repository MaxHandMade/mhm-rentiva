/**
 * "Approve" row action on the Bookings list, and "Reject" on a rental request.
 *
 * Fires the mhmrentiva_approve_booking AJAX endpoint from the row action
 * BookingColumns::add_approve_row_action() renders (post_row_actions, class
 * rv-bkl-approve). On success it swaps the row's own status pill text/class
 * and removes both links and the "until ..." line under the status; a rejected
 * request also stops reading as due. Nothing outside that one row is touched. "Reject" (rv-bkl-reject) asks first and
 * fires mhmrentiva_reject_request.
 * Deliberately NO optimistic KPI/chip count update: those come from a full
 * page load and stay that way until the next one -- a
 * single-row AJAX response is not the shape those aggregates are computed
 * from.
 */
jQuery( document ).ready( function ( $ ) {
	'use strict';

	if ( typeof pagenow === 'undefined' || pagenow !== 'edit-mhmrentiva_booking' ) {
		return;
	}

	var cfg  = window.mhmBookingApprove || {};
	var i18n = cfg.i18n || {};

	/**
	 * One aria-live region per table, created lazily and cached on the
	 * table element itself so a second click never adds a second region.
	 */
	function getLiveRegion( $table ) {
		var $region = $table.data( 'rvApproveLiveRegion' );
		if ( $region && $region.length ) {
			return $region;
		}

		$region = $( '<div class="screen-reader-text" aria-live="polite"></div>' );
		$table.before( $region );
		$table.data( 'rvApproveLiveRegion', $region );
		return $region;
	}

	function announce( $table, message ) {
		// Clear first so a repeated identical message still triggers a DOM
		// mutation assistive tech can pick up.
		var $region = getLiveRegion( $table );
		$region.text( '' );
		window.setTimeout(
			function () {
				$region.text( message );
			},
			50
		);
	}

	function clearRowError( $row ) {
		$row.find( '.rv-bkl-approve-error' ).remove();
		// Undo the forced-visible below once there's nothing left to show --
		// core owns hover/focus visibility of .row-actions the rest of the
		// time.
		$row.find( '.row-actions' ).removeClass( 'visible' );
	}

	function showRowError( $actionSpan, $row, message ) {
		clearRowError( $row );
		if ( ! message ) {
			return;
		}

		// .row-actions is off-screen (core's CSS) unless the row is
		// hovered/focused. The pointer may well have left the row before
		// this response arrives, so force it visible for as long as the
		// error is shown -- otherwise the message renders but nobody sees
		// it.
		var $rowActions = $actionSpan.closest( '.row-actions' ).addClass( 'visible' );

		var $error = $( '<span class="rv-bkl-approve-error" role="alert"></span>' ).text( message );
		$actionSpan.after( $error );
		window.setTimeout(
			function () {
				$error.remove();
				$rowActions.removeClass( 'visible' );
			},
			6000
		);
	}

	/**
	 * Send one answer for a pending booking and bring its row up to date.
	 *
	 * @param {Object} $link The row action that was clicked.
	 * @param {Object} act   Its endpoint, nonce and words.
	 */
	function answer( $link, act ) {
		var $actionSpan = $link.closest( 'span' );
		var $row        = $link.closest( 'tr' );
		var $table      = $row.closest( 'table' );
		var bookingId   = parseInt( $link.data( 'booking-id' ), 10 ) || 0;

		// One answer at a time: the other link of the row waits, too.
		if ( ! bookingId || $row.find( '.rv-bkl-approve.is-busy, .rv-bkl-reject.is-busy' ).length ) {
			return;
		}
		if ( act.question && ! window.confirm( act.question ) ) {
			return;
		}

		clearRowError( $row );
		$link.addClass( 'is-busy' ).text( act.busy || '' );

		// The endpoint's own reason ("the dates are taken") before the general one.
		function refused( response ) {
			$link.removeClass( 'is-busy' ).text( act.idle || '' );
			showRowError( $actionSpan, $row, ( response && response.data && response.data.message ) || act.failed || '' );
		}

		$.post(
			cfg.ajaxUrl,
			{
				action:     act.action,
				booking_id: bookingId,
				nonce:      act.nonce
			}
		).done( function ( response ) {
			if ( ! response || ! response.success ) {
				refused( response );
				return;
			}

			var data = response.data || {};
			// Targeted swap, not attr('class', ...): these row actions only
			// ever appear on a `pending` booking (BookingColumns::
			// add_approve_row_action()), so the pill's status class is
			// always exactly `status-pending` going in -- but wiping the
			// whole class list would silently drop any class a later
			// styling pass adds to the badge later.
			var $status = $row.find( '.column-mhmrentiva_booking_status' );
			$status.find( '.badge' )
				.removeClass( 'status-pending' )
				.addClass( 'status-' + ( data.status || act.status ) )
				.text( data.label || act.idle || '' );
			$status.find( '.mhm-answer-by' ).remove();
			if ( 'cancelled' === ( data.status || act.status ) ) {
				// Nothing is owed any more; the next page load says the same.
				$row.find( '.remaining-amount.at-pickup' ).removeClass( 'at-pickup' ).addClass( 'is-void' );
				$row.find( '.payment-status-at_pickup' ).nextAll( '.amount' ).addBack().remove();
			}

			if ( data.message ) {
				showRowError( $actionSpan, $row, data.message );
			}
			$row.find( '.mhmrentiva_approve, .mhmrentiva_reject' ).remove();
			announce( $table, act.done || '' );
		} ).fail( function ( xhr ) {
			refused( xhr && xhr.responseJSON );
		} );
	}

	$( document ).on( 'click', '.rv-bkl-approve', function ( e ) {
		e.preventDefault();
		answer( $( this ), {
			action: 'mhmrentiva_approve_booking',
			nonce:  cfg.nonce,
			status: 'confirmed',
			idle:   i18n.approve,
			busy:   i18n.approving,
			done:   i18n.approved,
			failed: i18n.failed
		} );
	} );

	$( document ).on( 'click', '.rv-bkl-reject', function ( e ) {
		e.preventDefault();
		answer( $( this ), {
			action:   'mhmrentiva_reject_request',
			nonce:    cfg.rejectNonce,
			question: i18n.confirmReject,
			status:   'cancelled',
			idle:     i18n.reject,
			busy:     i18n.rejecting,
			done:     i18n.rejected,
			failed:   i18n.rejectFailed
		} );
	} );
} );
