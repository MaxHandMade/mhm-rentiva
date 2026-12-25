/**
 * @jest-environment jsdom
 */

/**
 * PR T: the date limits of the booking form start from the SITE's today
 * (localized as siteToday), not from the browser clock. A browser clock that
 * is still on the previous UTC day must not move the limits.
 */
describe( 'booking form: limits start from the site today', () => {
	let $;
	let BookingForm;

	beforeEach( () => {
		jest.resetModules();
		jest.useFakeTimers( { now: new Date( '2026-11-01T22:30:00Z' ), doNotFake: [ 'setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'setImmediate', 'clearImmediate', 'nextTick', 'queueMicrotask', 'requestAnimationFrame', 'cancelAnimationFrame', 'performance' ] } );
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		$.fn.datepicker = function () {
			return this;
		};
		$.datepicker = { setDefaults: () => {} };
		window.mhmRentivaBookingForm = { siteToday: '2026-11-02', config: {}, strings: {} };
		require( '../../assets/js/frontend/booking-form.js' );
		BookingForm = window.MHMRentivaBookingForm;
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	test( 'addDays is calendar arithmetic on the ISO string', () => {
		expect( BookingForm.addDays( '2026-11-02', 1 ) ).toBe( '2026-11-03' );
		expect( BookingForm.addDays( '2026-12-31', 1 ) ).toBe( '2027-01-01' );
		expect( BookingForm.addDays( '2026-03-01', -1 ) ).toBe( '2026-02-28' );
		expect( BookingForm.addDays( '2026-10-25', 1 ) ).toBe( '2026-10-26' );
	} );

	test( 'pickup min is the site today, return min is the day after', () => {
		document.body.innerHTML = `
			<div class="rvs-booking" data-rvs-booking-form>
				<input name="pickup_date" data-rvs-pickup-date><input name="dropoff_date" data-rvs-dropoff-date>
			</div>`;
		const form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.setupDateValidation();

		expect( form.container.find( '[data-rvs-pickup-date]' ).attr( 'min' ) ).toBe( '2026-11-02' );
		expect( form.container.find( '[data-rvs-dropoff-date]' ).attr( 'min' ) ).toBe( '2026-11-03' );
	} );

	test( 'numeric minDate/maxDate offsets count from the site today', () => {
		const out = BookingForm.siteDatepickerOptions( { minDate: 0, maxDate: 10, dateFormat: 'yy-mm-dd' } );
		expect( BookingForm.localIso( out.minDate ) ).toBe( '2026-11-02' );
		expect( BookingForm.localIso( out.maxDate ) ).toBe( '2026-11-12' );
		expect( out.dateFormat ).toBe( 'yy-mm-dd' );
	} );

	test( 'without siteToday the browser date is the fallback', () => {
		window.mhmRentivaBookingForm = {};
		expect( BookingForm.siteToday() ).toBe( BookingForm.localIso( new Date() ) );
	} );

	test( 'advance booking limit counts from the site today', () => {
		const calls = [];
		$.fn.datepicker = function ( arg ) {
			if ( arg && typeof arg === 'object' ) {
				calls.push( arg );
			}
			return this;
		};
		window.mhmRentivaBookingForm = {
			siteToday: '2026-11-02',
			config: { advance_booking_days: 30 },
			datepicker_options: { dateFormat: 'yy-mm-dd', minDate: 0, maxDate: 365 },
		};
		document.body.innerHTML = '<div class="rvs-booking" data-rvs-booking-form><input name="pickup_date" data-rvs-pickup-date></div>';
		const form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.initializeDatePickers();

		expect( calls.length ).toBe( 1 );
		expect( BookingForm.localIso( calls[ 0 ].maxDate ) ).toBe( '2026-12-02' );
		expect( BookingForm.localIso( calls[ 0 ].minDate ) ).toBe( '2026-11-02' );
	} );

	// jQuery UI moves a date past maxDate to maxDate: with the pickup's limit on
	// the return too, a rental starting on the last bookable days came back
	// shorter than the one the visitor had chosen on the vehicle page.
	test( 'the return may end past the advance limit, by the longest rental', () => {
		const calls = [];
		$.fn.datepicker = function ( arg ) {
			if ( arg && typeof arg === 'object' ) {
				calls.push( { field: this.attr( 'name' ), maxDate: arg.maxDate } );
			}
			return this;
		};
		const open = ( config ) => {
			calls.length = 0;
			window.mhmRentivaBookingForm = {
				siteToday: '2026-11-02',
				config,
				datepicker_options: { dateFormat: 'yy-mm-dd', minDate: 0, maxDate: 30 },
			};
			document.body.innerHTML = '<div class="rvs-booking" data-rvs-booking-form><input name="pickup_date" data-rvs-pickup-date><input name="dropoff_date" data-rvs-dropoff-date></div>';
			const form = Object.create( BookingForm.prototype );
			form.container = $( '[data-rvs-booking-form]' );
			form.initializeDatePickers();
			return Object.fromEntries( calls.map( ( c ) => [ c.field, c.maxDate && BookingForm.localIso( c.maxDate ) ] ) );
		};

		expect( open( { advance_booking_days: 30, max_days: 10 } ) ).toEqual( { pickup_date: '2026-12-02', dropoff_date: '2026-12-12' } );
		// No longest rental: the return has no limit of its own.
		expect( open( { advance_booking_days: 30, max_days: 0 } ) ).toEqual( { pickup_date: '2026-12-02', dropoff_date: null } );
	} );

	test( 'pickup change: return min is pickup + 1 day, default days prefill', () => {
		const parse = ( v ) => BookingForm.localDate( v );
		const state = {};
		$.fn.datepicker = function ( action, a, b ) {
			if ( action === 'getDate' ) {
				return this.val() ? parse( this.val() ) : null;
			}
			if ( action === 'setDate' ) {
				this.val( a ? BookingForm.localIso( a ) : '' );
			}
			if ( action === 'option' ) {
				state[ a ] = b;
			}
			return this;
		};
		document.body.innerHTML = '<div class="rvs-booking" data-rvs-booking-form><input name="pickup_date" data-rvs-pickup-date><input name="dropoff_date" data-rvs-dropoff-date></div>';
		const form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.autoCheckAvailability = jest.fn();
		form.defaultReturnDays = () => 3;
		form.setupDateValidation();

		$( '[data-rvs-pickup-date]' ).val( '2026-11-02' ).trigger( 'change' );

		expect( $( '[data-rvs-dropoff-date]' ).attr( 'min' ) ).toBe( '2026-11-03' );
		expect( BookingForm.localIso( state.minDate ) ).toBe( '2026-11-03' );
		expect( $( '[data-rvs-dropoff-date]' ).val() ).toBe( '2026-11-05' );
	} );
} );
