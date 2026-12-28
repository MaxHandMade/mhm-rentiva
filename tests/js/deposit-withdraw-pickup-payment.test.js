/**
 * @jest-environment jsdom
 */

/**
 * "Take the payment mark back" on a booking paid at pickup. When the order
 * could not follow, the answer is a warning that waits to be read: the page is
 * not reloaded under it.
 */
describe( 'deposit box: take the payment mark back', () => {
	let jQuery;
	let reloads;

	const boot = async () => {
		jest.resetModules();
		document.body.innerHTML = `
			<div class="postbox"><div class="inside"><div class="deposit-management-metabox">
				<button type="button" id="withdraw-pickup-payment" data-booking-id="42" data-confirm="Take the mark back?"><span class="dashicons"></span>Take back</button>
			</div></div></div>`;
		jQuery = require( 'jquery' );
		global.jQuery = jQuery;
		window.jQuery = jQuery;
		window.mhmDepositManagement = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			nonce: 'n1',
			strings: { confirmRefund: 'Refund?', error: 'Error' },
		};
		jQuery.ajax = jest.fn();
		window.confirm = jest.fn( () => true );
		require( '../../assets/js/admin/deposit-management.js' );
		await new Promise( ( resolve ) => jQuery( resolve ) );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		// The reload is the only thing the handler puts off by two seconds.
		reloads = 0;
		const later = window.setTimeout;
		jest.spyOn( window, 'setTimeout' ).mockImplementation( ( run, wait, ...rest ) => {
			if ( 2000 === wait ) {
				reloads++;
				return 0;
			}
			return later( run, wait, ...rest );
		} );
	};

	const answer = ( response ) => jQuery.ajax.mock.calls[ 0 ][ 0 ].success( response );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.jQuery;
		delete window.mhmDepositManagement;
		document.body.innerHTML = '';
	} );

	test( 'it asks the question the button carries, then sends the booking', async () => {
		await boot();
		jQuery( '#withdraw-pickup-payment' ).trigger( 'click' );

		expect( window.confirm ).toHaveBeenCalledWith( 'Take the mark back?' );
		expect( jQuery.ajax.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			action: 'mhmrentiva_withdraw_pickup_payment',
			nonce: 'n1',
			booking_id: 42,
		} );

		answer( { success: true, data: { message: 'Taken back.' } } );
		expect( document.querySelector( '.notice-success' ).textContent ).toContain( 'Taken back.' );
		expect( reloads ).toBe( 1 );
	} );

	test( 'a warning stays on the screen', async () => {
		await boot();
		jQuery( '#withdraw-pickup-payment' ).trigger( 'click' );

		answer( { success: true, data: { message: 'The order still reads as paid.', level: 'warning' } } );
		expect( document.querySelector( '.notice-warning' ).textContent ).toContain( 'The order still reads as paid.' );
		expect( reloads ).toBe( 0 );
	} );

	test( 'declining sends nothing, and a refusal shows its reason', async () => {
		await boot();
		window.confirm = jest.fn( () => false );
		jQuery( '#withdraw-pickup-payment' ).trigger( 'click' );
		expect( jQuery.ajax ).not.toHaveBeenCalled();

		window.confirm = jest.fn( () => true );
		jQuery( '#withdraw-pickup-payment' ).trigger( 'click' );
		answer( { success: false, data: { message: 'Not marked as paid.' } } );
		expect( document.querySelector( '.notice-error' ).textContent ).toContain( 'Not marked as paid.' );
		expect( reloads ).toBe( 0 );
	} );
} );
