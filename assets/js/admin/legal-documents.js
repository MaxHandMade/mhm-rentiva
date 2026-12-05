/**
 * Booking screen, "Documents" box: give the agreement copy, seal an accepted
 * text left unsealed. The server answers with the box's new content.
 */
( function () {
	'use strict';

	var config = window.mhmLegalDocuments || {};

	function requestKey() {
		if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
			return window.crypto.randomUUID();
		}
		return String( Date.now() ) + '-' + String( Math.random() ).slice( 2 );
	}

	function say( box, text ) {
		var msg = box.querySelector( '.mhm-legal-docs__msg' );
		if ( msg ) {
			msg.textContent = text || '';
		}
	}

	function send( box, button, action, extra ) {
		var body = new window.FormData();
		body.append( 'action', action );
		body.append( 'nonce', config.nonce || '' );
		body.append( 'booking_id', box.getAttribute( 'data-booking' ) || '' );
		Object.keys( extra ).forEach( function ( key ) {
			body.append( key, extra[ key ] );
		} );

		button.disabled = true;
		window
			.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				var data = json && json.data ? json.data : {};
				if ( json && json.success && typeof data.html === 'string' ) {
					box.innerHTML = data.html;
				} else {
					button.disabled = false;
				}
				say( box, data.message || ( json && json.success ? '' : config.failed ) );
			} )
			.catch( function () {
				button.disabled = false;
				say( box, config.failed );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-mhm-legal-copy], [data-mhm-legal-seal]' );
		var box = button ? button.closest( '[data-mhm-legal-docs]' ) : null;
		if ( ! box || button.disabled ) {
			return;
		}
		event.preventDefault();

		if ( button.hasAttribute( 'data-mhm-legal-seal' ) ) {
			send( box, button, 'mhmrentiva_legal_agreement_seal', {} );
			return;
		}
		send( box, button, 'mhmrentiva_legal_agreement_copy', {
			method: button.getAttribute( 'data-method' ) || '',
			request_key: requestKey(),
		} );
	} );
} )();
