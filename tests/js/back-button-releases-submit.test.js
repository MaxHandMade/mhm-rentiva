/**
 * @jest-environment jsdom
 */

/**
 * A form that leaves for the payment page keeps its button busy. When the
 * customer comes back with the browser's back (or forward) button, the browser
 * may show the page as it was left (back/forward cache): no script runs again,
 * only `pageshow` with `persisted`. The button has to be given back there, and
 * only there: while the request is still on its way it stays locked.
 */
const pageshow = ( persisted ) => {
	const event = new Event( 'pageshow' );
	Object.defineProperty( event, 'persisted', { value: persisted } );
	window.dispatchEvent( event );
};
const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

describe( 'booking form after the back button', () => {
	let $;
	let form;
	let button;

	beforeEach( () => {
		jest.resetModules();
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		$.fn.datepicker = function () {
			return this;
		};
		$.datepicker = { parseDate: () => null, setDefaults: () => {} };
		$.ajax = jest.fn();
		window.mhmRentivaBookingForm = { config: {}, strings: { processing: 'Processing...' }, ajax_url: '/ajax', nonce: 'n' };
		document.body.innerHTML = `
			<div data-rvs-booking-form>
				<form>
					<div data-rvs-messages role="alert" hidden></div>
					<button type="button" data-rvs-submit>Continue</button>
				</form>
			</div>`;
		require( '../../assets/js/frontend/booking-form.js' );
		form = new window.MHMRentivaBookingForm( $( '[data-rvs-booking-form]' ) );
		form.validateForm = () => true;
		$.ajax.mockClear();
		button = document.querySelector( '[data-rvs-submit]' );
	} );

	const answer = ( response ) => {
		const options = $.ajax.mock.calls.at( -1 )[ 0 ];
		options.success( response );
		options.complete();
	};
	const leave = () => answer( { success: true, data: { redirect_url: '#checkout' } } );

	test( 'the button is given back and the form can be sent again', () => {
		button.click();
		leave();
		expect( button.disabled ).toBe( true );
		expect( button.textContent ).toBe( 'Processing...' );

		pageshow( true );
		expect( button.disabled ).toBe( false );
		expect( button.textContent ).toBe( 'Continue' );
		expect( button.hasAttribute( 'aria-busy' ) ).toBe( false );

		button.click();
		button.click();
		expect( $.ajax ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'the first load does not touch a button that is leaving', () => {
		button.click();
		leave();
		pageshow( false );
		expect( button.disabled ).toBe( true );
	} );

	test( 'a request still on its way keeps the button locked', () => {
		button.click();
		pageshow( true );
		expect( button.disabled ).toBe( true );
		button.click();
		expect( $.ajax ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a second request after coming back locks again until it is answered', () => {
		button.click();
		leave();
		pageshow( true );
		button.click();
		pageshow( true );
		expect( button.disabled ).toBe( true );
	} );

	test( 'a vehicle that was found taken stays blocked', () => {
		button.click();
		leave();
		form.availabilityBlocked = true;
		pageshow( true );
		expect( button.disabled ).toBe( true );
		expect( button.textContent ).toBe( 'Continue' );
	} );
} );

describe( 'pay remaining button after the back button', () => {
	let button;

	beforeEach( () => {
		jest.resetModules();
		window.mhmRentivaPayRemaining = { ajaxUrl: '/ajax', i18n: { processing: 'Processing...', payRemaining: 'Pay Remaining Amount' } };
		window.fetch = jest.fn( () => Promise.resolve( { json: () => Promise.resolve( { success: true, data: { payment_url: '#pay' } } ) } ) );
		document.body.innerHTML = '<button type="button" class="rv-pay-remaining-btn" data-booking-id="7" data-nonce="n">Pay Remaining Amount</button>';
		require( '../../assets/js/frontend/account-pay-remaining.js' );
		button = document.querySelector( 'button' );
	} );

	test( 'the button is given back', async () => {
		button.click();
		await flush();
		expect( button.disabled ).toBe( true );

		pageshow( true );
		expect( button.disabled ).toBe( false );
		expect( button.textContent ).toBe( 'Pay Remaining Amount' );
	} );

	test( 'not on the first load, nor while the request is on its way', async () => {
		button.click();
		pageshow( true );
		expect( button.disabled ).toBe( true );
		await flush();
		pageshow( false );
		expect( button.disabled ).toBe( true );
	} );
} );
