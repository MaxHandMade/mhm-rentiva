/**
 * @jest-environment jsdom
 */

/**
 * 6.6.2 (owner, demo): the booking form's date picker shows the days another
 * booking holds (PR 325), but the vehicle page's booking card -- the entry most
 * customers use -- offered every day and only refused after the quote. The card
 * now reads the same day states (REST vehicles/{id}/blocked-dates) and applies
 * the booking form's rule (assets/js/core/day-rule.js):
 *  - pickup: booked, closed and a day a booking starts on are out; a day with
 *    one short hold inside it is open (free_from);
 *  - return: stops at the first held day after the pickup; a day a booking
 *    starts on is the last return day up to its start time.
 * Driven with the REAL jQuery UI datepicker and the shared datepicker init.
 */
const realDatepicker = require( './support/real-datepicker' );

describe( 'vehicle booking card: days another booking holds', () => {
	let jQuery;

	const page = `
		<div class="rvs-shell">
			<div class="rvs-vd" id="vd1" data-rvs-vehicle="7">
				<div data-rvs-vd-months></div>
				<aside class="rvs-vd__booking">
					<div class="rvs-vd__total" data-rvs-vd-priced><span data-rvs-vd-total>T0</span><span data-rvs-vd-days>3 days total</span></div>
					<form data-rvs-vd-window>
						<input id="vd1-pickup" class="js-datepicker" name="pickup_date" value="12/07/2027" data-rvs-pickup-date>
						<input type="hidden" value="2027-07-12" data-rvs-date-value>
						<select id="vd1-time" name="pickup_time" data-rvs-pickup-time><option value="10:00" selected>10:00</option><option value="16:00">16:00</option></select>
						<input id="vd1-return" class="js-datepicker" name="return_date" value="15/07/2027" data-rvs-return-date>
						<input type="hidden" value="2027-07-15" data-rvs-date-value>
						<span data-rvs-return-time-display>10:00</span>
					</form>
					<div data-rvs-vd-breakdown>B0</div>
					<p data-rvs-vd-message role="status" hidden></p>
					<a href="/book?old" data-rvs-vd-continue>Continue</a>
				</aside>
			</div>
		</div>`;

	const states = {
		'2027-07-20': { state: 'booked' },
		'2027-07-21': { state: 'booked' },
		'2027-07-24': { state: 'partial', until: '14:00' },
		'2027-07-27': { state: 'booked', free_until: '13:00', free_from: '19:00' },
	};

	const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

	const boot = async ( { restUrl = '/wp-json/mhm-rentiva/v1/', answer = { success: true, data: [ '2027-07-30' ], states } } = {} ) => {
		jest.resetModules();
		document.body.innerHTML = page;
		jQuery = require( 'jquery' );
		global.jQuery = jQuery;
		global.$ = jQuery;
		window.jQuery = jQuery;
		realDatepicker.install( jQuery );
		// What DatepickerAssets localizes: every name list is present.
		window.mhmDatepickerL10n = {
			dateFormat: 'dd/mm/yy',
			altFormat: 'yy-mm-dd',
			closeText: 'Close',
			currentText: 'Today',
			monthNames: [ 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ],
			monthNamesShort: [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ],
			dayNames: [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ],
			dayNamesShort: [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ],
			dayNamesMin: [ 'Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa' ],
			firstDay: 1,
		};
		window.mhmRentivaVehicle = {
			ajax_url: '/wp-admin/admin-ajax.php',
			nonce: 'n1',
			min_days: 1,
			i18n: { error: 'Something went wrong', days_one: '%s day total', days_many: '%s days total' },
		};
		if ( restUrl ) {
			window.mhmRentivaVehicle.rest_url = restUrl;
		}
		window.fetch = jest.fn( () => Promise.resolve( { ok: true, json: () => Promise.resolve( answer ) } ) );
		jQuery.ajax = jest.fn();
		require( '../../assets/js/frontend/rvs-dialog.js' );
		require( '../../assets/js/core/datepicker-init.js' );
		require( '../../assets/js/core/day-rule.js' );
		require( '../../assets/js/frontend/rvs-vehicle.js' );
		await new Promise( ( resolve ) => jQuery( resolve ) );
		await flush();
		await flush();
	};

	afterEach( () => {
		if ( jQuery && jQuery.datepicker ) {
			jQuery.datepicker._hideDatepicker();
		}
		jQuery( '#ui-datepicker-div' ).remove();
	} );

	const day = ( iso ) => {
		const [ y, m, d ] = iso.split( '-' ).map( Number );
		return new Date( y, m - 1, d );
	};
	const rule = ( id, iso ) => {
		const input = document.getElementById( id );
		const fn = jQuery( input ).datepicker( 'option', 'beforeShowDay' );
		return fn ? fn.call( input, day( iso ) ) : [ true, '', '' ];
	};
	const pickable = ( id, iso ) => rule( id, iso )[ 0 ];
	const marked = ( id, iso ) => rule( id, iso )[ 1 ] === 'rv-blocked-date';
	const setPickup = ( iso ) => {
		window.mhmRentivaDatepicker.setValue( document.getElementById( 'vd1-pickup' ), iso );
	};

	test( 'asks the blocked-dates route for this vehicle', async () => {
		await boot();
		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( window.fetch.mock.calls[ 0 ][ 0 ] ).toBe( '/wp-json/mhm-rentiva/v1/vehicles/7/blocked-dates' );
		expect( jQuery.ajax ).not.toHaveBeenCalled();
	} );

	test( 'pickup: booked, closed and a day a booking starts on are out', async () => {
		await boot();
		expect( pickable( 'vd1-pickup', '2027-07-19' ) ).toBe( true );
		expect( pickable( 'vd1-pickup', '2027-07-20' ) ).toBe( false );
		expect( marked( 'vd1-pickup', '2027-07-20' ) ).toBe( true );
		expect( pickable( 'vd1-pickup', '2027-07-24' ) ).toBe( false );
		expect( pickable( 'vd1-pickup', '2027-07-30' ) ).toBe( false ); // closed by hand
		expect( pickable( 'vd1-pickup', '2027-07-27' ) ).toBe( true ); // free from 19:00
	} );

	test( 'return: stops at the first held day after the pickup', async () => {
		await boot();
		setPickup( '2027-07-12' );
		expect( pickable( 'vd1-return', '2027-07-19' ) ).toBe( true );
		expect( pickable( 'vd1-return', '2027-07-21' ) ).toBe( false );
		expect( pickable( 'vd1-return', '2027-07-22' ) ).toBe( false ); // free, past the booking
		expect( marked( 'vd1-return', '2027-07-22' ) ).toBe( false );
	} );

	test( 'return: the day a booking starts on is the last day, up to its start time', async () => {
		await boot();
		setPickup( '2027-07-22' );
		expect( pickable( 'vd1-return', '2027-07-24' ) ).toBe( true ); // 10:00 <= 14:00
		expect( pickable( 'vd1-return', '2027-07-25' ) ).toBe( false );
		jQuery( '#vd1-time' ).val( '16:00' );
		expect( pickable( 'vd1-return', '2027-07-24' ) ).toBe( false );
	} );

	test( 'a day with one short hold is the last return day up to free_until', async () => {
		await boot();
		setPickup( '2027-07-25' );
		expect( pickable( 'vd1-return', '2027-07-27' ) ).toBe( true );
		expect( pickable( 'vd1-return', '2027-07-28' ) ).toBe( false );
		jQuery( '#vd1-time' ).val( '16:00' );
		expect( pickable( 'vd1-return', '2027-07-27' ) ).toBe( false );
	} );

	test( 'without the route address nothing is asked and every day stays open', async () => {
		await boot( { restUrl: '' } );
		expect( window.fetch ).not.toHaveBeenCalled();
		expect( pickable( 'vd1-pickup', '2027-07-20' ) ).toBe( true );
	} );

	test( 'a failed answer leaves every day open', async () => {
		await boot( { answer: { success: false } } );
		expect( pickable( 'vd1-pickup', '2027-07-20' ) ).toBe( true );
	} );
} );
