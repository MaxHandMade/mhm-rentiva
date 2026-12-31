/**
 * Rentiva front-end standard -- vehicle page (`rentiva_vehicle_details`).
 *
 * Each [data-rvs-vehicle] root keeps its own state. Month navigation and the
 * booking card's window ask the server and drop in its partials (the same
 * ones the page rendered), so the page and a later change cannot disagree.
 * The gallery viewer and the phone's breakdown sheet are shared rvs dialogs
 * (rvs-dialog.js).
 *
 * Config: window.mhmRentivaVehicle = { ajax_url, nonce, min_days, rest_url, i18n: { error, days_one, days_many } }.
 */
( function ( $ ) {
	'use strict';

	const DEBOUNCE = 300;

	function config() {
		return window.mhmRentivaVehicle || {};
	}

	function t( key, fallback ) {
		const i18n = config().i18n || {};
		return i18n[ key ] || fallback;
	}

	function dialog() {
		return window.mhmRentivaRvsDialog;
	}

	function stateOf( $root ) {
		let state = $root.data( 'rvsVehicleState' );
		if ( ! state ) {
			const first = $root.find( '[data-rvs-vd-months] [data-rvs-calendar]' ).first();
			state = {
				year: parseInt( first.attr( 'data-year' ), 10 ) || new Date().getFullYear(),
				month: parseInt( first.attr( 'data-month' ), 10 ) || new Date().getMonth() + 1,
				loading: false,
				queued: false,
				timer: null,
				gallery: null,
			};
			$root.data( 'rvsVehicleState', state );
		}
		return state;
	}

	// The dates and the time only: the car is picked up and returned at its
	// own point, which the server takes from the car -- a location
	// field, should one turn up in the form, is not posted.
	const WINDOW_KEYS = [ 'pickup_date', 'pickup_time', 'return_date' ];

	function windowFields( $root ) {
		const out = {};
		$root.find( '[data-rvs-vd-window]' ).serializeArray().forEach( function ( item ) {
			if ( WINDOW_KEYS.indexOf( item.name ) !== -1 ) {
				out[ item.name ] = item.value;
			}
		} );
		return out;
	}

	function post( data, done, fail, always ) {
		$.ajax( {
			url: config().ajax_url,
			type: 'POST',
			dataType: 'json',
			data: Object.assign( { nonce: config().nonce }, data ),
			success: function ( response ) {
				if ( response && response.success ) {
					done( response.data || {} );
				} else {
					fail( response && response.data && response.data.message );
				}
			},
			error: function () {
				fail();
			},
			complete: always,
		} );
	}

	function showMessage( $root, text ) {
		const $message = $root.find( '[data-rvs-vd-message]' );
		$message.text( text || '' ).prop( 'hidden', ! text );
	}

	function setMonthsFrom( $root, state ) {
		const first = $root.find( '[data-rvs-vd-months] [data-rvs-calendar]' ).first();
		state.year = parseInt( first.attr( 'data-year' ), 10 ) || state.year;
		state.month = parseInt( first.attr( 'data-month' ), 10 ) || state.month;
	}

	/* Months ------------------------------------------------------------------ */

	function shiftMonth( $root, step ) {
		const state = stateOf( $root );
		let month = state.month + step;
		let year = state.year;
		if ( month < 1 ) {
			month = 12;
			year -= 1;
		} else if ( month > 12 ) {
			month = 1;
			year += 1;
		}
		post(
			Object.assign( windowFields( $root ), {
				action: 'mhmrentiva_vd_months',
				vehicle_id: String( $root.data( 'rvsVehicle' ) ),
				year: year,
				month: month,
			} ),
			function ( data ) {
				state.year = year;
				state.month = month;
				$root.find( '[data-rvs-vd-months]' ).html( data.html || '' );
			},
			function ( message ) {
				showMessage( $root, message || t( 'error', 'An error occurred' ) );
			}
		);
	}

	/* Booking card ------------------------------------------------------------- */

	function daysLabel( days ) {
		const format = days === 1 ? t( 'days_one', '%s day total' ) : t( 'days_many', '%s days total' );
		return format.replace( '%s', String( days ) );
	}

	// A Y-m-d date into a date field: the shared datepicker init shows it in the
	// site's format and keeps Y-m-d in the field it submits (posted by
	// windowFields() through the form's serialization).
	function setDate( $field, iso ) {
		const api = window.mhmRentivaDatepicker;
		if ( api ) {
			api.setValue( $field, iso );
		} else {
			$field.val( iso );
		}
	}

	/**
	 * The card's calendars show the days another booking holds (6.6.2), with
	 * the booking form's rule (assets/js/core/day-rule.js) and the same data:
	 * REST vehicles/{id}/blocked-dates. Until the answer arrives -- or when it
	 * fails -- every day stays open and the quote refuses a taken window, as
	 * before.
	 */
	function occupiedDays( $root ) {
		const rule = window.mhmRentivaDayRule;
		const api = window.mhmRentivaDatepicker;
		if ( ! rule || ! $.fn.datepicker ) {
			return;
		}
		const state = stateOf( $root );
		state.dayStates = {};
		state.blocked = [];
		const $form = $root.find( '[data-rvs-vd-window]' );
		const $pickup = $form.find( '[data-rvs-pickup-date]' );
		const $return = $form.find( '[data-rvs-return-date]' );

		const draw = function ( date ) {
			const pad = ( n ) => String( n ).padStart( 2, '0' );
			const isReturn = $return.is( this );
			return rule.dayRule( {
				key: date.getFullYear() + '-' + pad( date.getMonth() + 1 ) + '-' + pad( date.getDate() ),
				isReturn,
				states: state.dayStates,
				blocked: state.blocked,
				// The card has one time: the return follows the pickup time.
				returnTime: isReturn ? String( $form.find( '[data-rvs-pickup-time]' ).val() || '' ) : '',
				pickupKey: isReturn && api ? api.value( $pickup ) : '',
			} );
		};
		$pickup.add( $return ).each( function () {
			const $field = $( this );
			if ( api && api.init ) {
				api.init( $field );
			}
			if ( $field.hasClass( 'hasDatepicker' ) ) {
				$field.datepicker( 'option', 'beforeShowDay', draw );
			}
		} );

		const base = String( config().rest_url || '' );
		const id = parseInt( $root.attr( 'data-rvs-vehicle' ), 10 ) || 0;
		if ( ! base || id <= 0 || typeof window.fetch !== 'function' ) {
			return;
		}
		window.fetch( base + 'vehicles/' + id + '/blocked-dates' )
			.then( ( response ) => ( response && response.ok ? response.json() : null ) )
			.then( ( body ) => {
				state.dayStates = rule.statesOf( body );
				state.blocked = rule.blockedOf( body );
				// Redraw only a calendar open on one of these fields: jQuery UI
				// draws every field into one shared popup, and refreshing a field
				// never opened paints "January 0" (see booking-form.js).
				const dp = $.datepicker;
				const showing = dp && dp._datepickerShowing && dp._curInst && dp._curInst.input ? dp._curInst.input[ 0 ] : null;
				if ( showing && ( showing === $pickup[ 0 ] || showing === $return[ 0 ] ) ) {
					$( showing ).datepicker( 'refresh' );
				}
			} )
			.catch( () => {} );
	}

	/**
	 * The return is at least pickup + the minimum rental (Settings > Booking):
	 * the search strip's rule, shared (window.mhmRentivaDatepicker.constrainReturn),
	 * so a pickup past the return never leaves the card quoting dates in the
	 * wrong order.
	 */
	function constrainReturn( $root ) {
		const api = window.mhmRentivaDatepicker;
		if ( ! api || ! api.constrainReturn ) {
			return;
		}
		const $form = $root.find( '[data-rvs-vd-window]' );
		api.constrainReturn( $form.find( '[data-rvs-pickup-date]' ), $form.find( '[data-rvs-return-date]' ), config().min_days );
	}

	// Until a quote for the visible window arrives (or after one fails), the
	// links must not carry the previous window to the booking form.
	function holdContinue( $root ) {
		$root.find( '[data-rvs-vd-continue]' ).attr( { 'aria-disabled': 'true', tabindex: '-1' } );
		// The suggestions are for the window just left: dimmed, their links held,
		// until the answer replaces them (as PR #155 marks the booking form).
		$root.find( '[data-rvs-vd-alternatives]' ).attr( 'aria-busy', 'true' )
			.find( 'a' ).attr( { 'aria-disabled': 'true', tabindex: '-1' } );
	}

	function applyQuote( $root, data ) {
		const state = stateOf( $root );
		// The server's window is the one quoted: show it in the fields -- unless
		// a newer change is queued, which must keep the visitor's latest choice.
		if ( data.window && ! state.queued ) {
			const $form = $root.find( '[data-rvs-vd-window]' );
			setDate( $form.find( '[data-rvs-pickup-date]' ), data.window.pickup_date );
			setDate( $form.find( '[data-rvs-return-date]' ), data.window.return_date );
			$form.find( '[data-rvs-pickup-time]' ).val( data.window.pickup_time );
			$root.find( '[data-rvs-return-time-display]' ).text( data.window.pickup_time );
		}
		// Dates the server could not price (wrong order) show no total: the
		// message beside them says why. A car taken for the window (the
		// server's `taken`) shows no total block at
		// all -- the header and the phone bar show its daily price instead.
		const taken = data.taken === true;
		const totaled = data.priced !== false && ! taken;
		$root.find( '[data-rvs-vd-priced]' ).prop( 'hidden', ! totaled );
		$root.find( '[data-rvs-vd-total]' ).html( totaled ? data.total_html || '' : '' );
		$root.find( '[data-rvs-vd-days]' ).text( totaled ? daysLabel( parseInt( data.days, 10 ) || 0 ) : '' );
		$root.find( '[data-rvs-vd-daily]' ).prop( 'hidden', ! taken );
		$root.find( '[data-rvs-vd-daily-amount]' ).html( taken ? data.daily_html || '' : '' );
		$root.find( '[data-rvs-vd-breakdown]' ).prop( 'hidden', ! totaled ).html( totaled ? data.breakdown_html || '' : '' );
		$root.find( '[data-rvs-vd-breakdown-dialog] details' ).prop( 'open', true );
		// The deposit bullet follows the same quote as the breakdown above it.
		if ( typeof data.deposit_text === 'string' && data.deposit_text !== '' ) {
			$root.find( '[data-rvs-vd-deposit-text]' ).text( data.deposit_text );
		}
		if ( data.months_html ) {
			$root.find( '[data-rvs-vd-months]' ).html( data.months_html );
			setMonthsFrom( $root, state );
		}
		$root.find( '[data-rvs-vd-continue]' ).each( function () {
			this.setAttribute( 'href', data.continue_url || '#' );
			if ( data.available ) {
				this.removeAttribute( 'aria-disabled' );
				this.removeAttribute( 'tabindex' );
			} else {
				this.setAttribute( 'aria-disabled', 'true' );
				this.setAttribute( 'tabindex', '-1' );
			}
		} );
		showMessage( $root, data.available ? '' : data.message || '' );
		showAlternatives( $root, data.available ? '' : data.alternatives_html );
	}

	/**
	 * No price for the dates in the fields: no total, no breakdown, no daily
	 * price. The next answered quote brings them back (applyQuote()).
	 *
	 * @param {jQuery} $root The vehicle page root.
	 */
	function clearPrice( $root ) {
		$root.find( '[data-rvs-vd-priced], [data-rvs-vd-daily]' ).prop( 'hidden', true );
		$root.find( '[data-rvs-vd-total], [data-rvs-vd-daily-amount]' ).empty();
		$root.find( '[data-rvs-vd-days]' ).text( '' );
		$root.find( '[data-rvs-vd-breakdown]' ).prop( 'hidden', true ).empty();
	}

	/**
	 * Free vehicles for a taken window under the message: the quote's
	 * alternatives_html, the same partial the page printed on first load
	 * (partials/vehicle-details/alternatives.php), so the two cannot differ.
	 * The box is a status region the page renders empty, so a screen reader
	 * hears what arrives in it; a cached page without one gets it right after
	 * the message. '' empties it.
	 *
	 * @param {jQuery} $root The vehicle page root.
	 * @param {string} html  The box's markup from the server.
	 */
	function showAlternatives( $root, html ) {
		let $box = $root.find( '[data-rvs-vd-alternatives]' ).first();
		if ( ! $box.length ) {
			$box = $( '<div class="rvs-vd__alternatives" data-rvs-vd-alternatives role="status"></div>' )
				.insertAfter( $root.find( '[data-rvs-vd-message]' ).first() );
		}
		$box.removeAttr( 'aria-busy' ).html( typeof html === 'string' ? html : '' );
	}

	function requestQuote( $root ) {
		const state = stateOf( $root );
		if ( state.loading ) {
			state.queued = true;
			return;
		}
		state.loading = true;
		$root.attr( 'aria-busy', 'true' );
		post(
			Object.assign( windowFields( $root ), {
				action: 'mhmrentiva_vd_quote',
				vehicle_id: String( $root.data( 'rvsVehicle' ) ),
			} ),
			function ( data ) {
				// A newer change is waiting: this answer is for a window the visitor
				// already left, so none of it is shown (the queued request follows).
				if ( ! state.queued ) {
					applyQuote( $root, data );
				}
			},
			function ( message ) {
				// As above: a failure for a window already left is not shown;
				// the queued request answers for the new one.
				if ( ! state.queued ) {
					// The total on the page belongs to the dates before this change.
					clearPrice( $root );
					showMessage( $root, message || t( 'error', 'An error occurred' ) );
					// Suggestions for an earlier window must not stay beside the error.
					showAlternatives( $root, '' );
				}
			},
			function () {
				state.loading = false;
				$root.removeAttr( 'aria-busy' );
				if ( state.queued ) {
					state.queued = false;
					requestQuote( $root );
				}
			}
		);
	}

	function scheduleQuote( $root ) {
		const state = stateOf( $root );
		clearTimeout( state.timer );
		state.timer = setTimeout( function () {
			requestQuote( $root );
		}, DEBOUNCE );
	}

	/* Gallery viewer ----------------------------------------------------------- */

	function galleryImages( $root ) {
		const raw = $root.find( '[data-rvs-gallery]' ).attr( 'data-rvs-gallery' );
		try {
			const list = JSON.parse( raw || '[]' );
			return Array.isArray( list ) ? list : [];
		} catch ( e ) {
			return [];
		}
	}

	// Only http(s) addresses reach the viewer's src; relative ones resolve against the page.
	function safeImageUrl( value ) {
		const raw = String( value || '' );
		let href = '';
		try {
			href = new URL( raw, window.location.href ).href;
		} catch ( e ) {
			return '';
		}
		return /^https?:\/\//i.test( href ) ? href : '';
	}

	function showImage( $root, index ) {
		const state = stateOf( $root );
		const images = galleryImages( $root );
		if ( ! images.length ) {
			return;
		}
		state.gallery = ( index + images.length ) % images.length;
		const image = images[ state.gallery ];
		const $viewer = $root.find( '[data-rvs-gallery-viewer]' );
		$viewer.find( '[data-rvs-gallery-img]' ).attr( { src: safeImageUrl( image.src ), alt: String( image.alt || '' ) } );
		$viewer.find( '[data-rvs-gallery-count]' ).text( ( state.gallery + 1 ) + ' / ' + images.length );
	}

	function openSheet( el, opener, extra ) {
		if ( ! el || ! dialog() ) {
			return;
		}
		el.hidden = false;
		el.classList.add( 'is-open' );
		const title = el.querySelector( '[id]' );
		dialog().open( el, Object.assign( {
			opener: opener,
			labelledBy: title ? title.id : undefined,
			initialFocus: el.querySelector( '[data-rvs-dialog-close]' ) || undefined,
			onClose: function () {
				el.classList.remove( 'is-open' );
				el.hidden = true;
			},
		}, extra || {} ) );
	}

	function openGallery( $root, index, opener ) {
		const viewer = $root.find( '[data-rvs-gallery-viewer]' ).get( 0 );
		showImage( $root, index );
		openSheet( viewer, opener );
	}

	/* Wiring ------------------------------------------------------------------ */

	function init( $root ) {
		if ( $root.data( 'rvsVehicleReady' ) ) {
			return;
		}
		$root.data( 'rvsVehicleReady', true );
		stateOf( $root );
		occupiedDays( $root );

		$root.on( 'click', '[data-rvs-month-nav]', function () {
			shiftMonth( $root, parseInt( $( this ).attr( 'data-rvs-month-nav' ), 10 ) || 0 );
		} );
		$root.on( 'submit', '[data-rvs-vd-window]', function ( e ) {
			e.preventDefault();
		} );
		$root.on( 'change', '[data-rvs-vd-window] input, [data-rvs-vd-window] select', function () {
			if ( this.hasAttribute( 'data-rvs-pickup-time' ) ) {
				$root.find( '[data-rvs-return-time-display]' ).text( this.value );
			}
			if ( this.hasAttribute( 'data-rvs-pickup-date' ) ) {
				constrainReturn( $root );
			}
			holdContinue( $root );
			scheduleQuote( $root );
		} );
		// The return datepicker learns its minimum as soon as it opens.
		$root.on( 'focus', '[data-rvs-vd-window] [data-rvs-return-date]', function () {
			constrainReturn( $root );
		} );
		$root.on( 'click', '[data-rvs-gallery-open]', function () {
			openGallery( $root, parseInt( $( this ).attr( 'data-rvs-gallery-open' ), 10 ) || 0, this );
		} );
		// Phone: the sideways strip's "n / N" follows the photo in view
		// (scroll does not bubble, so it is bound on the strip itself).
		$root.find( '[data-rvs-gallery-strip]' ).on( 'scroll', function () {
			const total = galleryImages( $root ).length;
			const width = this.clientWidth || 1;
			const index = Math.min( total, Math.round( this.scrollLeft / width ) + 1 );
			$root.find( '[data-rvs-gallery-counter]' ).text( index + ' / ' + total );
		} );
		$root.on( 'click', '[data-rvs-gallery-step]', function () {
			showImage( $root, stateOf( $root ).gallery + ( parseInt( $( this ).attr( 'data-rvs-gallery-step' ), 10 ) || 0 ) );
		} );
		$root.on( 'click', '[data-rvs-vd-breakdown-open]', function () {
			const sheet = $root.find( '[data-rvs-vd-breakdown-dialog]' ).get( 0 );
			$( sheet ).find( 'details' ).prop( 'open', true );
			openSheet( sheet, this );
		} );
		$root.on( 'click', '[data-rvs-dialog-close]', function () {
			const el = $( this ).closest( '.rvs-dialog' ).get( 0 );
			if ( dialog() && el ) {
				dialog().close( el );
			}
		} );
	}

	// Arrow keys step through the open gallery viewer.
	$( document ).on( 'keydown', function ( e ) {
		if ( ( e.key !== 'ArrowLeft' && e.key !== 'ArrowRight' ) || ! dialog() ) {
			return;
		}
		const open = dialog().current();
		if ( ! open || ! open.hasAttribute( 'data-rvs-gallery-viewer' ) ) {
			return;
		}
		const $root = $( open ).closest( '[data-rvs-vehicle]' );
		e.preventDefault();
		showImage( $root, stateOf( $root ).gallery + ( e.key === 'ArrowRight' ? 1 : -1 ) );
	} );

	$( function () {
		$( '[data-rvs-vehicle]' ).each( function () {
			init( $( this ) );
		} );
	} );
}( jQuery ) );
