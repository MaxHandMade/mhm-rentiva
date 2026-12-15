/**
 * @jest-environment jsdom
 */

/**
 * The booking form's calendar showed only the days an administrator closed by
 * hand; days another booking holds stayed selectable, so a customer learned the
 * vehicle was taken only after picking. The blocked-dates route now also sends
 * the vehicle page's day states (booked / closed / partial), and the pickers
 * grey out what cannot be picked:
 *  - pickup: booked, closed, and a day a booking starts on (partial "until"),
 *    since a rental of at least one day cannot end before that start;
 *  - return: booked and closed; once a pickup is chosen, nothing past the first
 *    held day after it (a day a booking starts on stays pickable as the return).
 *
 * Driven with the REAL jQuery UI datepicker (tests/js/support/real-datepicker.js).
 */
const realDatepicker = require( './support/real-datepicker' );

describe( 'booking form: days another booking holds', () => {
	let $;
	let form;

	const pad = ( n ) => String( n ).padStart( 2, '0' );
	const iso = ( d ) => d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
	// The first of next month: every test day falls in one month view, never in the past.
	const now = new Date();
	const base = new Date( now.getFullYear(), now.getMonth() + 1, 1 );
	const day = ( n ) => new Date( base.getFullYear(), base.getMonth(), n );
	const d = ( n ) => iso( day( n ) );

	beforeEach( () => {
		jest.resetModules();
		document.body.innerHTML = `
			<div class="rvs-shell rvs-booking" data-rvs-booking-form data-vehicle-id="7">
				<input id="bf-pickup" name="pickup_date" data-rvs-pickup-date value="" readonly>
				<input id="bf-return" name="dropoff_date" data-rvs-dropoff-date value="" readonly>
				<select id="bf-time" data-rvs-pickup-time><option value=""></option><option>00:00</option><option>10:00</option><option>16:00</option></select>
				<button type="button" data-rvs-submit>Book</button>
			</div>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		global.$ = $;
		window.jQuery = $;
		realDatepicker.install( $ );
		$.fx.off = true;

		window.mhmRentivaBookingForm = {
			siteToday: iso( now ),
			restUrl: '/wp-json/mhm-rentiva/v1/',
			config: { min_days: 1, max_days: 30, advance_booking_days: 365 },
			strings: {},
			datepicker_options: { dateFormat: 'yy-mm-dd', minDate: 0, maxDate: 365 },
		};

		require( '../../assets/js/core/day-rule.js' ); // a dependency of booking-form.js (6.6.2)
		require( '../../assets/js/frontend/booking-form.js' );
		const BookingForm = window.MHMRentivaBookingForm;
		form = Object.create( BookingForm.prototype );
		form.container = $( '[data-rvs-booking-form]' );
		form.blockedDates = [];
		form.initializeDatePickers();

		$.ajax = jest.fn( ( opts ) => opts.success( {
			success: true,
			data: [ d( 20 ) ],
			states: {
				[ d( 6 ) ]: { state: 'booked' },
				[ d( 7 ) ]: { state: 'booked' },
				[ d( 9 ) ]: { state: 'partial', from: '11:00' },
				[ d( 14 ) ]: { state: 'partial', until: '14:00' },
				[ d( 20 ) ]: { state: 'closed' },
			},
		} ) );
		form.fetchAndApplyBlockedDates( 7 );
	} );

	afterEach( () => {
		$.datepicker._hideDatepicker();
		$( '#ui-datepicker-div' ).remove();
	} );

	const popup = () => $( '#ui-datepicker-div' );
	const pickable = ( id, n ) => {
		$( id ).datepicker( 'show' );
		const target = day( n );
		while ( +popup().find( 'td[data-month]' ).first().attr( 'data-month' ) !== target.getMonth() ) {
			popup().find( '[data-handler="next"]' ).trigger( 'click' );
		}
		const cell = popup().find( 'td' ).filter( function () {
			return +this.getAttribute( 'data-month' ) === target.getMonth()
				&& +this.getAttribute( 'data-year' ) === target.getFullYear()
				&& $( this ).text().trim() === String( n );
		} );
		$.datepicker._hideDatepicker();
		return cell.length === 1;
	};
	const marked = ( id, n ) => {
		$( id ).datepicker( 'show' );
		const target = day( n );
		while ( +popup().find( 'td[data-month]' ).first().attr( 'data-month' ) !== target.getMonth() ) {
			popup().find( '[data-handler="next"]' ).trigger( 'click' );
		}
		const hit = popup().find( 'td.rv-blocked-date' ).filter( function () {
			return $( this ).text().trim() === String( n );
		} ).length === 1;
		$.datepicker._hideDatepicker();
		return hit;
	};
	const choosePickup = ( n ) => {
		$( '#bf-pickup' ).datepicker( 'setDate', day( n ) );
	};

	test( 'pickup: booked, closed and a day a booking starts on cannot be picked', () => {
		expect( pickable( '#bf-pickup', 3 ) ).toBe( true );
		expect( pickable( '#bf-pickup', 6 ) ).toBe( false );
		expect( pickable( '#bf-pickup', 14 ) ).toBe( false );
		expect( pickable( '#bf-pickup', 20 ) ).toBe( false );
		expect( pickable( '#bf-pickup', 9 ) ).toBe( true ); // free from 11:00
	} );

	test( 'return without a pickup: only booked and closed days are out', () => {
		expect( pickable( '#bf-return', 7 ) ).toBe( false );
		expect( pickable( '#bf-return', 14 ) ).toBe( true );
		expect( pickable( '#bf-return', 20 ) ).toBe( false );
	} );

	test( 'return after a pickup stops at the first held day', () => {
		choosePickup( 2 );
		expect( pickable( '#bf-return', 5 ) ).toBe( true );
		expect( pickable( '#bf-return', 7 ) ).toBe( false );
		expect( pickable( '#bf-return', 8 ) ).toBe( false ); // free, but past the booking on 6-7
		expect( marked( '#bf-return', 7 ) ).toBe( true ); // a held day reads as taken
		expect( marked( '#bf-return', 8 ) ).toBe( false ); // a free day past it does not
	} );

	test( 'a booking that starts on a day leaves that day as the last return day', () => {
		choosePickup( 10 );
		expect( pickable( '#bf-return', 13 ) ).toBe( true );
		expect( pickable( '#bf-return', 14 ) ).toBe( true );
		expect( pickable( '#bf-return', 15 ) ).toBe( false );
	} );

	// Codex P2 (PR 325): a hold that starts at 00:00 marks its first day `booked`,
	// not partial. A return at 00:00 that day ends where the hold begins (the
	// server's overlap check is half-open), so that day stays the last return day.
	test( 'the first day of a booking is still the last return day', () => {
		choosePickup( 2 );
		expect( pickable( '#bf-return', 6 ) ).toBe( true ); // no time chosen yet
		expect( pickable( '#bf-return', 7 ) ).toBe( false );
		expect( pickable( '#bf-pickup', 6 ) ).toBe( false );
	} );

	// The return time follows the pickup time. A day whose hold begins at its
	// start can only be the return at 00:00; a day a booking starts on at 14:00
	// only up to 14:00.
	test( 'the return time decides whether the day a booking begins can be the return', () => {
		choosePickup( 2 );
		$( '#bf-time' ).val( '00:00' );
		expect( pickable( '#bf-return', 6 ) ).toBe( true );
		$( '#bf-time' ).val( '10:00' );
		expect( pickable( '#bf-return', 6 ) ).toBe( false );
		expect( marked( '#bf-return', 6 ) ).toBe( true );

		choosePickup( 10 );
		$( '#bf-time' ).val( '10:00' );
		expect( pickable( '#bf-return', 14 ) ).toBe( true );
		$( '#bf-time' ).val( '16:00' );
		expect( pickable( '#bf-return', 14 ) ).toBe( false );
		expect( pickable( '#bf-return', 13 ) ).toBe( true );
	} );

	test( 'a day a booking ends on is a barrier for a rental that starts before it', () => {
		choosePickup( 8 );
		expect( pickable( '#bf-return', 9 ) ).toBe( false );
	} );

	// Codex pre-ZIP 6.6.2: a short hold inside one day (e.g. 14:00-18:00, a
	// manual or transfer booking) paints the day `booked`, and the form closed
	// it entirely, though the server accepts a return before the hold and a
	// pickup after it. The route now sends the free edges of such a day.
	describe( 'a short hold inside one day', () => {
		beforeEach( () => {
			$.ajax = jest.fn( ( opts ) => opts.success( {
				success: true,
				data: [],
				states: {
					[ d( 10 ) ]: { state: 'booked', free_until: '13:00', free_from: '19:00' },
					[ d( 16 ) ]: { state: 'booked' },
				},
			} ) );
			form.fetchAndApplyBlockedDates( 7 );
		} );

		test( 'it is the last return day up to its free_until time, and a barrier beyond', () => {
			choosePickup( 9 );
			$( '#bf-time' ).val( '10:00' );
			expect( pickable( '#bf-return', 10 ) ).toBe( true );
			$( '#bf-time' ).val( '16:00' );
			expect( pickable( '#bf-return', 10 ) ).toBe( false );
			$( '#bf-time' ).val( '10:00' );
			expect( pickable( '#bf-return', 11 ) ).toBe( false );
		} );

		test( 'it can be the pickup day (free from its free_from time)', () => {
			expect( pickable( '#bf-pickup', 10 ) ).toBe( true );
			choosePickup( 10 );
			expect( pickable( '#bf-return', 12 ) ).toBe( true );
		} );

		test( 'a booked day without free edges stays closed', () => {
			expect( pickable( '#bf-pickup', 16 ) ).toBe( false );
			$( '#bf-time' ).val( '10:00' ); // without a time it is the 00:00-return case above
			expect( pickable( '#bf-return', 16 ) ).toBe( false );
		} );
	} );

	test( 'an answer without states keeps the old behaviour', () => {
		$.ajax = jest.fn( ( opts ) => opts.success( { success: true, data: [ d( 20 ) ] } ) );
		form.fetchAndApplyBlockedDates( 7 );
		expect( pickable( '#bf-pickup', 6 ) ).toBe( true );
		expect( pickable( '#bf-pickup', 20 ) ).toBe( false );
	} );
} );
