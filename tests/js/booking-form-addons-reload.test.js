/**
 * @jest-environment jsdom
 */

/**
 * The add-ons chosen on the booking form are there after a reload and on the
 * way back to the page; a fresh visit starts with nothing chosen.
 */
describe( 'booking form add-ons after a reload', () => {
	let $;
	let BookingForm;

	const visit = ( type ) => {
		window.performance.getEntriesByType = () => [ { type } ];
	};

	beforeEach( () => {
		jest.resetModules();
		window.sessionStorage.clear();
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		$.fn.datepicker = function () {
			return this;
		};
		$.datepicker = { parseDate: () => null, setDefaults: () => {} };
		window.mhmRentivaBookingForm = { config: {}, strings: {}, ajax_url: '/ajax', nonce: 'n' };
		delete window.MHMRvsStepper;
		require( '../../assets/js/frontend/rvs-stepper.js' );
		require( '../../assets/js/frontend/booking-form.js' );
		BookingForm = window.MHMRentivaBookingForm;
	} );

	// The page as the server sends it, every time.
	const load = ( type, vehicle = '5', max = 3 ) => {
		visit( type );
		document.body.innerHTML = `
			<div class="rvs-booking" data-rvs-booking-form data-vehicle-id="${ vehicle }">
				<form class="rvs-booking__form">
					<div data-rvs-stepper="11" data-min="0" data-max="${ max }">
						<button type="button" data-rvs-step="-1">-</button><output>0</output><button type="button" data-rvs-step="1">+</button>
						<input type="hidden" name="addons[]" value="11" disabled>
						<input type="hidden" name="addon_qty[11]" value="0" disabled>
					</div>
					<div data-rvs-stepper="12" data-min="1" data-max="3">
						<button type="button" data-rvs-step="-1">-</button><output>1</output><button type="button" data-rvs-step="1">+</button>
						<input type="hidden" name="addons[]" value="12">
						<input type="hidden" name="addon_qty[12]" value="1">
					</div>
					<label><input type="checkbox" name="addons[]" value="13"></label>
					<label><input type="checkbox" value="14" checked disabled><input type="hidden" name="addons[]" value="14"></label>
				</form>
			</div>`;
		const form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.form = form.container.find( 'form' );
		form.submitBtn = $( '<button>' );
		form.autoCalculatePrice = () => {};
		form.restoreAddons();
		window.MHMRvsStepper.init( form.container[ 0 ] );
		form.bindEvents();
		return form;
	};

	const choose = ( form ) => {
		const plus = form.container.find( '[data-rvs-stepper="11"] [data-rvs-step="1"]' )[ 0 ];
		plus.click();
		plus.click();
		form.container.find( 'input[value="13"]' )[ 0 ].click();
	};

	const chosen = ( form ) => {
		const { addons, addon_qty } = form.getFormData();
		return { addons: addons.sort(), addon_qty };
	};

	test.each( [ 'reload', 'back_forward' ] )( 'are kept on %s', ( type ) => {
		choose( load( 'navigate' ) );

		const form = load( type );
		expect( chosen( form ) ).toEqual( { addons: [ 11, 12, 13, 14 ], addon_qty: { 11: 2, 12: 1 } } );
		expect( form.container.find( '[data-rvs-stepper="11"] output' ).text() ).toBe( '2' );
	} );

	test( 'are not kept on a fresh visit, nor on the reload after it', () => {
		choose( load( 'navigate' ) );

		const none = { addons: [ 12, 14 ], addon_qty: { 12: 1 } };
		expect( chosen( load( 'navigate' ) ) ).toEqual( none );
		expect( chosen( load( 'reload' ) ) ).toEqual( none );
	} );

	test( 'stay with their vehicle', () => {
		choose( load( 'navigate' ) );

		expect( chosen( load( 'reload', '6' ) ).addons ).toEqual( [ 12, 14 ] );
	} );

	test( 'do not pass a limit lowered meanwhile', () => {
		choose( load( 'navigate' ) );

		expect( chosen( load( 'reload', '5', 1 ) ).addon_qty[ 11 ] ).toBe( 1 );
	} );

	test( 'a browser without storage starts empty', () => {
		const refuse = jest.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'refused' );
		} );
		choose( load( 'navigate' ) );
		refuse.mockRestore();

		expect( chosen( load( 'reload' ) ).addons ).toEqual( [ 12, 14 ] );
	} );
} );
