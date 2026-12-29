/**
 * @jest-environment jsdom
 */

/**
 * One-page booking on the checkout (assets/js/frontend/checkout-one-page.js):
 * a changed date or extra rides on WooCommerce's own refresh, the order waits
 * for its answer, and the button in the summary stands for WooCommerce's own.
 *
 * Driven with the real booking-form.js and the real jQuery UI datepicker. What
 * WooCommerce's checkout.js does is played here: it replaces a fragment only
 * when it differs from the last one it received.
 */
const realDatepicker = require( './support/real-datepicker' );

const TOTALS = '.woocommerce-checkout-review-order-table';

describe( 'one-page booking on the checkout', () => {
	let $;
	let refreshes;

	const pad = ( n ) => String( n ).padStart( 2, '0' );
	const today = new Date();
	const day = ( n ) => new Date( today.getFullYear(), today.getMonth(), today.getDate() + n );
	const iso = ( d ) => d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
	const shown = ( d ) => pad( d.getDate() ) + '/' + pad( d.getMonth() + 1 ) + '/' + d.getFullYear();

	const FREE = '<div class="rvs-op-status" data-rvs-availability data-state="ok"><p>Free</p></div>';
	const REFUSED = '<div class="rvs-op-status" data-rvs-availability data-state="error"><p>Taken</p></div>';

	const markup = () => `
		<form class="checkout">
			<div class="rvs-op-fields" data-rvs-one-page data-vehicle-id="7">
				<input type="hidden" name="mhmrentiva_pickup_date" value="${ iso( day( 10 ) ) }" data-rvs-iso-pickup>
				<input type="hidden" name="mhmrentiva_dropoff_date" value="${ iso( day( 13 ) ) }" data-rvs-iso-dropoff>
				<input id="op-pickup" type="text" data-rvs-pickup-date value="${ shown( day( 10 ) ) }" readonly>
				<select id="op-time" name="mhmrentiva_pickup_time" data-rvs-pickup-time><option value="10:00" selected>10:00</option><option value="11:00">11:00</option></select>
				<input id="op-return" type="text" data-rvs-dropoff-date value="${ shown( day( 13 ) ) }" readonly>
				<div role="status">${ FREE }</div>
				<input type="checkbox" id="gps" name="addons[]" value="5">
			</div>
			<div id="order_review">
				<table class="woocommerce-checkout-review-order-table"></table>
				<div id="payment" class="woocommerce-checkout-payment">
					<input type="radio" name="payment_method" value="bacs" checked>
					<button type="submit" id="place_order">Complete your booking</button>
				</div>
			</div>
			<aside class="rvs-op-box">
				<div class="rvs-op-summary"><details class="rvs-op-car"></details></div>
				<button type="button" data-rvs-op-submit hidden></button>
			</aside>
		</form>`;

	const status = () => document.querySelector( '.rvs-op-status' );
	const proxy = () => document.querySelector( '[data-rvs-op-submit]' );
	const own = () => document.getElementById( 'place_order' );
	const form = () => document.querySelector( 'form.checkout' );
	const mayPlace = () => $( form() ).triggerHandler( 'checkout_place_order' ) !== false;
	const observed = () => new Promise( ( resolve ) => process.nextTick( resolve ) );

	let last = {};
	const answer = ( fragments ) => {
		const all = { [ TOTALS ]: `<table class="woocommerce-checkout-review-order-table"></table>`, ...fragments };
		Object.keys( all ).forEach( ( key ) => {
			if ( last[ key ] !== all[ key ] ) {
				$( key ).replaceWith( all[ key ] );
			}
		} );
		last = all;
		$( document.body ).trigger( 'updated_checkout', [ { result: 'success', fragments: all } ] );
	};
	const change = ( id, value ) => {
		$( '#' + id ).val( value ).trigger( 'change' );
	};

	beforeEach( async () => {
		jest.resetModules();
		jest.useFakeTimers( { doNotFake: [ 'nextTick', 'queueMicrotask' ] } );
		last = {};
		document.body.innerHTML = markup();
		$ = require( 'jquery' );
		global.jQuery = $;
		global.$ = $;
		window.jQuery = $;
		$.ready = ( fn ) => fn( $ );
		realDatepicker.install( $ );
		$.fx.off = true;
		window.mhmRentivaBookingForm = {
			siteToday: iso( today ),
			restUrl: '/wp-json/mhm-rentiva/v1/',
			config: { min_days: 5, max_days: 30, advance_booking_days: 365 },
			strings: { checking_availability: 'Checking...', availability_check_failed: 'Check failed', please_enter_dates: 'Enter both dates' },
			datepicker_options: { dateFormat: 'dd/mm/yy', minDate: 0, maxDate: 365 },
		};
		window.mhmRentivaOnePage = { goToPayment: 'Go to payment' };
		$.ajax = jest.fn();
		$( document ).off();
		$( document.body ).off();
		refreshes = jest.fn();
		$( document.body ).on( 'update_checkout', refreshes );
		require( '../../assets/js/frontend/booking-form.js' );
		require( '../../assets/js/frontend/checkout-one-page.js' );
		await jest.advanceTimersByTimeAsync( 1 );
		await observed();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	test( 'nothing is asked for on load', () => {
		jest.advanceTimersByTime( 2000 );
		expect( refreshes ).not.toHaveBeenCalled();
		expect( mayPlace() ).toBe( true );
		expect( status().getAttribute( 'data-state' ) ).toBe( 'ok' );
	} );

	test( 'a new date goes into the posted fields and asks for one refresh', () => {
		change( 'op-return', shown( day( 14 ) ) );
		change( 'op-return', shown( day( 15 ) ) );

		expect( document.querySelector( '[data-rvs-iso-dropoff]' ).value ).toBe( iso( day( 15 ) ) );
		expect( document.querySelector( '[data-rvs-iso-pickup]' ).value ).toBe( iso( day( 10 ) ) );
		expect( status().getAttribute( 'data-state' ) ).toBe( 'busy' );
		expect( document.querySelector( '.rvs-op-summary' ).getAttribute( 'aria-busy' ) ).toBe( 'true' );
		jest.advanceTimersByTime( 400 );
		expect( refreshes ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'the return calendar starts the day after the pickup the page came with', () => {
		const min = $( '#op-return' ).datepicker( 'option', 'minDate' );
		expect( iso( min ) ).toBe( iso( day( 11 ) ) );
	} );

	test( 'a window outside the rental limits is sent too: the server says why not', () => {
		change( 'op-return', shown( day( 11 ) ) );
		jest.advanceTimersByTime( 400 );
		expect( refreshes ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a new pickup time and an extra ask for a refresh; an extra leaves the dates line alone', () => {
		change( 'op-time', '11:00' );
		jest.advanceTimersByTime( 400 );
		answer( { '.rvs-op-status': FREE } );
		$( '#gps' ).prop( 'checked', true ).trigger( 'change' );
		expect( status().getAttribute( 'data-state' ) ).toBe( 'ok' );
		expect( mayPlace() ).toBe( false );
		jest.advanceTimersByTime( 400 );
		expect( refreshes ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'a missing return date is not sent, and the line says so', () => {
		change( 'op-return', '' );
		jest.advanceTimersByTime( 400 );
		expect( refreshes ).not.toHaveBeenCalled();
		expect( status().textContent ).toBe( 'Enter both dates' );
		expect( document.querySelector( '[data-rvs-iso-dropoff]' ).value ).toBe( '' );
	} );

	test( 'the order waits for the answer to the change, not for an earlier one', () => {
		change( 'op-return', shown( day( 14 ) ) );
		expect( mayPlace() ).toBe( false );
		// The answer to an address typed before: this change is not in it.
		answer( { '.rvs-op-status': FREE } );
		expect( mayPlace() ).toBe( false );
		jest.advanceTimersByTime( 400 );
		expect( mayPlace() ).toBe( false );
		answer( { '.rvs-op-status': FREE } );
		expect( mayPlace() ).toBe( true );
	} );

	test( 'an order attempt that cancels the refresh asks for it again', () => {
		change( 'op-return', shown( day( 14 ) ) );
		jest.advanceTimersByTime( 400 );
		refreshes.mockClear();
		expect( mayPlace() ).toBe( false );
		expect( refreshes ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'an answer that WooCommerce does not draw again still ends the checking line', () => {
		answer( { '.rvs-op-status': FREE } );
		change( 'op-return', shown( day( 14 ) ) );
		jest.advanceTimersByTime( 400 );
		expect( status().textContent ).toBe( 'Checking...' );
		answer( { '.rvs-op-status': FREE } );
		expect( status().getAttribute( 'data-state' ) ).toBe( 'ok' );
		expect( status().textContent ).toBe( 'Free' );
		expect( document.querySelector( '.rvs-op-summary' ).hasAttribute( 'aria-busy' ) ).toBe( false );
	} );

	test( 'a refusal of the server is shown as it came', () => {
		change( 'op-return', shown( day( 14 ) ) );
		jest.advanceTimersByTime( 400 );
		answer( { '.rvs-op-status': REFUSED } );
		expect( status().textContent ).toBe( 'Taken' );
		expect( mayPlace() ).toBe( true );
	} );

	test( 'a refresh that failed says so and does not hold the order for good', () => {
		change( 'op-return', shown( day( 14 ) ) );
		jest.advanceTimersByTime( 400 );
		$( document ).trigger( 'ajaxError', [ { statusText: 'abort' }, { url: '/?wc-ajax=update_order_review' } ] );
		expect( mayPlace() ).toBe( false );
		$( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url: '/?wc-ajax=update_order_review' } ] );
		expect( status().textContent ).toBe( 'Check failed' );
		expect( mayPlace() ).toBe( true );
	} );

	test( 'the open vehicle card stays open after a refresh', () => {
		document.querySelector( '.rvs-op-car' ).open = true;
		change( 'op-return', shown( day( 14 ) ) );
		jest.advanceTimersByTime( 400 );
		answer( { '.rvs-op-summary': '<div class="rvs-op-summary"><details class="rvs-op-car"></details></div>' } );
		expect( document.querySelector( '.rvs-op-car' ).open ).toBe( true );
	} );

	describe( 'the button in the summary', () => {
		test( 'stands for the order button, which leaves the picture and the tab order', () => {
			expect( proxy().hidden ).toBe( false );
			expect( proxy().textContent ).toBe( 'Complete your booking' );
			expect( form().classList.contains( 'rvs-op-proxied' ) ).toBe( true );
			expect( own().getAttribute( 'tabindex' ) ).toBe( '-1' );
			expect( own().getAttribute( 'aria-hidden' ) ).toBe( 'true' );

			const pressed = jest.fn( ( e ) => e.preventDefault() );
			own().addEventListener( 'click', pressed );
			proxy().click();
			expect( pressed ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'takes over the words a payment method gives it', async () => {
			own().textContent = 'Pay with X';
			await observed();
			expect( proxy().textContent ).toBe( 'Pay with X' );
		} );

		test( 'a payment method with a button of its own: this one leads to it', async () => {
			own().style.display = 'none';
			await observed();
			expect( proxy().textContent ).toBe( 'Go to payment' );
			expect( form().classList.contains( 'rvs-op-proxied' ) ).toBe( false );
			const scrolled = jest.fn();
			document.getElementById( 'payment' ).scrollIntoView = scrolled;
			const pressed = jest.fn();
			own().addEventListener( 'click', pressed );
			proxy().click();
			expect( scrolled ).toHaveBeenCalledTimes( 1 );
			expect( pressed ).not.toHaveBeenCalled();
		} );

		test( 'follows a payment block WooCommerce drew again', async () => {
			own().style.display = 'none';
			await observed();
			$( '#payment' ).replaceWith( '<div id="payment" class="woocommerce-checkout-payment"><button type="submit" id="place_order">Again</button></div>' );
			await observed();
			expect( proxy().textContent ).toBe( 'Again' );
			expect( own().getAttribute( 'tabindex' ) ).toBe( '-1' );
		} );

		test( 'is off while a change is on its way and while the order button is', async () => {
			change( 'op-return', shown( day( 14 ) ) );
			expect( proxy().disabled ).toBe( true );
			jest.advanceTimersByTime( 400 );
			answer( { '.rvs-op-status': FREE } );
			expect( proxy().disabled ).toBe( false );
			own().disabled = true;
			await observed();
			expect( proxy().disabled ).toBe( true );
		} );
	} );
} );
