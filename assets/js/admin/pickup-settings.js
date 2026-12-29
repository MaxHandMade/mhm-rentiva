/**
 * Payment tab and Transfer tab: show what belongs to the payment type chosen
 * there, and make the checkout page when it is missing.
 *
 * Only shows and hides. Hidden fields are sent with the form, so their values
 * stay, and without this script everything is on the screen.
 */
( function () {
	'use strict';

	var cfg  = window.mhmPickupSettings || {};
	var i18n = cfg.i18n || {};

	function field( key ) {
		return document.querySelector( '[name="mhmrentiva_settings[mhmrentiva_' + key + ']"]' );
	}

	var type = field( 'rental_deposit_type' ) || field( 'transfer_deposit_type' );
	if ( ! type ) {
		return;
	}

	function showRow( element, show ) {
		var row = element && element.closest( 'tr' );
		if ( ! row ) {
			return;
		}
		row.hidden = ! show;
		if ( ! show ) {
			// A value the browser refuses would stop the save without a word.
			row.querySelectorAll( 'input' ).forEach( function ( input ) {
				if ( ! input.checkValidity() ) {
					input.value = input.defaultValue;
				}
			} );
		}
	}

	function sync() {
		var pickup = 'pay_at_pickup' === type.value;
		document.querySelectorAll( '[data-mhm-pickup="on"], [data-mhm-pickup="off"]' ).forEach( function ( element ) {
			element.hidden = pickup !== ( 'on' === element.getAttribute( 'data-mhm-pickup' ) );
		} );
		showRow( field( 'rental_deposit_rate' ) || field( 'transfer_deposit_rate' ), 'percentage' === type.value );
		// Transfers that are requests wait as long as rentals do.
		showRow( field( 'booking_approval_hours' ), pickup || !! cfg.transfers );
		showRow( document.querySelector( '.mhm-pickup-scope' ), pickup );
	}

	type.addEventListener( 'change', sync );
	sync();

	var button = document.getElementById( 'mhm-create-checkout-page' );
	if ( ! button ) {
		return;
	}
	var alertBox = button.closest( '.mhm-pickup-page' );
	var label    = button.textContent;

	function failed() {
		var error = alertBox.querySelector( '.mhm-pickup-error' ) || document.createElement( 'p' );
		error.className   = 'mhm-pickup-error';
		error.textContent = i18n.failed || '';
		alertBox.appendChild( error );
		button.disabled    = false;
		button.textContent = label;
	}

	button.addEventListener( 'click', function () {
		if ( button.disabled ) {
			return;
		}
		button.disabled    = true;
		button.textContent = i18n.creating || label;

		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			body: new URLSearchParams( { action: 'mhmrentiva_create_checkout_page', nonce: cfg.nonce } )
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( answer ) {
			if ( ! answer || ! answer.success ) {
				failed();
			} else if ( 'ready' === answer.data.state ) {
				alertBox.remove();
				type.focus();
			} else {
				// WooCommerce found a page of the owner's that is not published.
				var link = document.createElement( 'a' );
				link.className   = 'button mhm-edit-checkout-page';
				link.href        = answer.data.edit;
				link.textContent = i18n.edit || '';
				alertBox.querySelector( '.mhm-pickup-page-text' ).textContent = i18n.hidden || '';
				button.replaceWith( link );
				link.focus();
			}
		} ).catch( failed );
	} );
}() );
