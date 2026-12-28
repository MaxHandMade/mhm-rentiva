/**
 * @jest-environment jsdom
 */

/**
 * The new-booking screen while customers pay at pickup: the site's own vehicle
 * has no payment choice, only what is due; a vendor's vehicle keeps both.
 */
describe( 'manual booking: paid at pickup', () => {
	let $;

	beforeEach( async () => {
		jest.resetModules();
		document.body.innerHTML = `
			<div class="mhm-manual-booking-form">
				<select id="mhmrentiva_manual_vehicle_id">
					<option value="">-</option>
					<option value="1" data-price="100" data-at-pickup="1" data-remaining-policy="online">Ours</option>
					<option value="2" data-price="100">A vendor's</option>
				</select>
				<select id="mhmrentiva_manual_customer_id"><option value="7" selected>A</option></select>
				<input id="mhmrentiva_manual_pickup_date"><input id="mhmrentiva_manual_pickup_time" value="10:00">
				<input id="mhmrentiva_manual_dropoff_date"><input id="mhmrentiva_manual_dropoff_time" value="10:00">
				<div class="mhm-field-group"><select id="mhmrentiva_manual_payment_type"><option value="full">Full</option><option value="deposit" data-online-disabled="1" selected>Deposit</option></select></div>
				<div class="mhm-field-group"><select id="mhmrentiva_manual_payment_method"><option value="offline" data-online-disabled="1">Offline</option><option value="online" selected>Online</option></select></div>
				<div class="mhm-field-group mhm-at-pickup mhm-hidden"><strong class="mhm-at-pickup-amount"></strong></div>
				<select id="mhmrentiva_manual_booking_status"><option value="confirmed" selected>C</option></select>
				<div class="mhm-price-calculation mhm-hidden"><div class="mhm-price-details"></div></div>
				<button id="mhm-calculate-price"></button><button id="mhm-create-booking"></button>
			</div>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		window.mhmManualBooking = { ajaxUrl: '/ajax', nonce: 'n', text: {}, currency: '$', currencyFormat: { position: 'left', decimals: 2, decimalSeparator: '.', thousandSeparator: ',' }, siteToday: '2031-05-12' };
		global.mhmManualBooking = window.mhmManualBooking;
		$.ajax = jest.fn();
		require( '../../assets/js/admin/manual-booking-meta.js' );
		await new Promise( ( resolve ) => $( resolve ) );
	} );

	afterEach( () => {
		$( document ).off();
		delete global.jQuery;
	} );

	const pick = ( id ) => $( '#mhmrentiva_manual_vehicle_id' ).val( id ).trigger( 'change' );
	const hidden = ( selector ) => $( selector ).closest( '.mhm-field-group' ).hasClass( 'mhm-hidden' );
	const last = () => $.ajax.mock.calls[ $.ajax.mock.calls.length - 1 ][ 0 ];

	test( 'the payment fields go and the amount comes', () => {
		pick( '1' );

		expect( hidden( '#mhmrentiva_manual_payment_type' ) ).toBe( true );
		expect( hidden( '#mhmrentiva_manual_payment_method' ) ).toBe( true );
		expect( hidden( '.mhm-at-pickup' ) ).toBe( false );
		expect( last().data.payment_type ).toBe( 'full' );

		last().success( { success: true, data: { days: 1, price_per_day: 100, final_total: 240, payment_type: 'full' } } );
		expect( $( '.mhm-at-pickup-amount' ).text() ).toBe( '$240.00' );

		$( '#mhm-create-booking' ).trigger( 'click' );
		expect( last().data ).toMatchObject( { action: 'mhmrentiva_create_manual_booking', payment_type: 'full', payment_method: 'offline' } );
	} );

	test( 'another vehicle brings the fields back as they were', () => {
		pick( '1' );
		last().success( { success: true, data: { days: 1, price_per_day: 100, final_total: 240, payment_type: 'full' } } );
		pick( '2' );

		expect( hidden( '#mhmrentiva_manual_payment_type' ) ).toBe( false );
		expect( hidden( '#mhmrentiva_manual_payment_method' ) ).toBe( false );
		expect( hidden( '.mhm-at-pickup' ) ).toBe( true );
		expect( $( '.mhm-at-pickup-amount' ).text() ).toBe( '' );
		expect( $( '#mhmrentiva_manual_payment_type' ).val() ).toBe( 'deposit' );
		expect( $( '#mhmrentiva_manual_payment_method' ).val() ).toBe( 'online' );
		expect( last().data.payment_type ).toBe( 'deposit' );
	} );
} );
