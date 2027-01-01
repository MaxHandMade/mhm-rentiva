/**
 * @jest-environment jsdom
 */

/**
 * A refused booking ("Book" answered with an error, e.g. the cart's refusal)
 * shows its message under the form, often far above the viewport. The form
 * brings that message into view, without motion when the visitor asked for
 * reduced motion. Focus is left alone: the box is role="alert".
 */
describe( 'booking form refusal is brought into view', () => {
	let $;
	let BookingForm;

	beforeEach( () => {
		jest.resetModules();
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		$.fn.datepicker = function () {
			return this;
		};
		$.datepicker = { parseDate: () => null, setDefaults: () => {} };
		window.mhmRentivaBookingForm = { config: { enable_deposit: true }, strings: {}, ajax_url: '/ajax', nonce: 'n' };
		require( '../../assets/js/frontend/booking-form.js' );
		BookingForm = window.MHMRentivaBookingForm;
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	afterEach( () => {
		delete window.HTMLElement.prototype.scrollIntoView;
		delete window.matchMedia;
	} );

	const setup = () => {
		document.body.innerHTML = `
			<div class="rvs-booking" data-rvs-booking-form data-vehicle-id="5">
				<form class="rvs-booking__form">
					<input type="hidden" name="payment_type" value="full">
					<input type="text" name="pickup_date" data-rvs-pickup-date value="2027-07-12">
					<input type="text" name="dropoff_date" data-rvs-dropoff-date value="2027-07-14">
					<div class="rvs-booking__messages" data-rvs-messages role="alert" hidden></div>
				</form>
			</div>`;
		const form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.form = form.container.find( 'form' );
		form.validateForm = () => true;
		form.setSubmitting = () => {};
		form.submitBtn = $( '<button>' );
		return form;
	};

	const refuse = ( form, link ) => {
		$.ajax = jest.fn();
		form.submitForm();
		const options = $.ajax.mock.calls[ 0 ][ 0 ];
		options.success( { success: false, data: { message: 'This booking is paid on its own.', link } } );
		options.complete();
	};

	test( 'the refusal is shown and scrolled to the middle of the screen', () => {
		window.matchMedia = jest.fn().mockReturnValue( { matches: false } );
		const form = setup();
		refuse( form );

		const box = document.querySelector( '[data-rvs-messages]' );
		expect( box.hidden ).toBe( false );
		expect( box.textContent ).toBe( 'This booking is paid on its own.' );
		expect( box.scrollIntoView ).toHaveBeenCalledWith( { block: 'center', behavior: 'smooth' } );
		expect( document.activeElement ).not.toBe( box );
	} );

	test( 'a refusal the cart causes leads to the cart', () => {
		const form = setup();
		refuse( form, { url: 'https://example.test/cart/', label: 'View <b>cart' } );

		const box = document.querySelector( '[data-rvs-messages]' );
		expect( box.textContent ).toBe( 'This booking is paid on its own. View <b>cart' );
		expect( box.querySelector( 'a' ).getAttribute( 'href' ) ).toBe( 'https://example.test/cart/' );

		refuse( form );
		expect( box.querySelector( 'a' ) ).toBeNull();
	} );

	test( 'reduced motion jumps instead of gliding', () => {
		window.matchMedia = jest.fn().mockReturnValue( { matches: true } );
		const form = setup();
		refuse( form );

		expect( document.querySelector( '[data-rvs-messages]' ).scrollIntoView ).toHaveBeenCalledWith( { block: 'center', behavior: 'instant' } );
	} );

	// The phone's band, opened, covers most of the screen and the message with it.
	test( 'an opened summary folds back so that it does not cover the refusal', () => {
		window.matchMedia = jest.fn().mockReturnValue( { matches: false } );
		const form = setup();
		form.container.append( '<button data-rvs-summary-toggle aria-expanded="true"><span data-rvs-summary-toggle-label>Hide</span></button>' );
		refuse( form );

		expect( document.querySelector( '[data-rvs-summary-toggle]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( document.querySelector( '[data-rvs-messages]' ).scrollIntoView ).toHaveBeenCalled();
	} );

	test( 'a summary that is folded stays folded', () => {
		window.matchMedia = jest.fn().mockReturnValue( { matches: false } );
		const form = setup();
		form.container.append( '<button data-rvs-summary-toggle aria-expanded="false"></button>' );
		refuse( form );

		expect( document.querySelector( '[data-rvs-summary-toggle]' ).getAttribute( 'aria-expanded' ) ).toBe( 'false' );
	} );

	test( 'a successful answer that leaves the page does not scroll', () => {
		const form = setup();
		$.ajax = jest.fn();
		delete window.location;
		window.location = { href: '' };
		form.submitForm();
		$.ajax.mock.calls[ 0 ][ 0 ].success( { success: true, data: { redirect_url: '/checkout' } } );

		expect( window.HTMLElement.prototype.scrollIntoView ).not.toHaveBeenCalled();
	} );
} );
