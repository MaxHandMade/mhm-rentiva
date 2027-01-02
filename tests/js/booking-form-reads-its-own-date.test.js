/**
 * @jest-environment jsdom
 */

/**
 * The server prints the booking form's two dates in the site's format and the
 * form reads them back with the calendar's names. What it cannot read, or reads
 * as another day, is what the customer then rents: a Polish month in its
 * inflected form locked the form, and `Y-d-m` was taken for `Y-m-d`.
 *
 * Driven with the REAL jQuery UI datepicker (tests/js/support/real-datepicker.js).
 * The printed values are DatepickerAssets::display_date() output.
 */
const realDatepicker = require( './support/real-datepicker' );

const polish = {
	monthNames: [ 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień' ],
	monthNamesShort: [ 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru' ],
	dayNames: [ 'niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota' ],
	dayNamesShort: [ 'niedz.', 'pon.', 'wt.', 'śr.', 'czw.', 'pt.', 'sob.' ],
};

describe( 'booking form: the dates the server printed', () => {
	let $;

	const read = ( dateFormat, pickup, dropoff ) => {
		jest.resetModules();
		document.body.innerHTML = `
			<div class="rvs-shell rvs-booking" data-rvs-booking-form data-vehicle-id="7">
				<input id="bf-pickup" name="pickup_date" data-rvs-pickup-date value="${ pickup }" readonly>
				<input id="bf-return" name="dropoff_date" data-rvs-dropoff-date value="${ dropoff }" readonly>
			</div>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		global.$ = $;
		window.jQuery = $;
		realDatepicker.install( $ );
		$.fx.off = true;
		window.mhmRentivaBookingForm = {
			siteToday: '2027-01-02',
			config: { min_days: 1, max_days: 90 },
			strings: {},
			datepicker_options: { dateFormat, ...polish },
		};
		require( '../../assets/js/core/day-rule.js' );
		require( '../../assets/js/frontend/booking-form.js' );
		// What the page's ready handler does first.
		$.datepicker.setDefaults( window.MHMRentivaBookingForm.siteDatepickerOptions( window.mhmRentivaBookingForm.datepicker_options ) );
		const form = Object.create( window.MHMRentivaBookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.blockedDates = [];
		form.initializeDatePickers();

		return [ '#bf-pickup', '#bf-return' ].map( ( id ) => $.datepicker.formatDate( 'yy-mm-dd', $( id ).datepicker( 'getDate' ) ) );
	};

	let errors;
	beforeEach( () => {
		errors = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
	} );
	afterEach( () => {
		expect( errors ).not.toHaveBeenCalled();
		errors.mockRestore();
		$( '#ui-datepicker-div' ).remove();
	} );

	test.each( [
		[ 'd MM yy', '3 luty 2027', '4 marzec 2027' ],
		[ 'D, d M yy', 'śr., 3 lut 2027', 'czw., 4 mar 2027' ],
		[ 'dd.mm.yy', '03.02.2027', '04.03.2027' ],
		[ 'yymmdd', '20270203', '20270304' ],
		[ 'yy-mm-dd', '2027-02-03', '2027-03-04' ],
		[ 'yy-dd-mm', '2027-03-02', '2027-04-03' ],
	] )( '%s is read as the day it says', ( dateFormat, pickup, dropoff ) => {
		expect( read( dateFormat, pickup, dropoff ) ).toEqual( [ '2027-02-03', '2027-03-04' ] );
	} );

	test( 'a Y-m-d value in another site format is still read', () => {
		expect( read( 'd MM yy', '2027-02-03', '2027-03-04' ) ).toEqual( [ '2027-02-03', '2027-03-04' ] );
	} );
} );
