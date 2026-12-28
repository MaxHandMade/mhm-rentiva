/**
 * @jest-environment jsdom
 */

/**
 * The payment box of a booking paid at pickup: answer the request, and say
 * that the money was received. The question names the amount, not a deposit.
 */
describe( 'payment box of a booking paid at pickup', () => {
	let $;
	let reloads;

	const boot = async ( buttons ) => {
		jest.resetModules();
		document.body.innerHTML = `<div class="postbox"><div class="inside"><div class="deposit-management-metabox">${ buttons }</div></div></div>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		window.mhmDepositManagement = {
			ajaxUrl: '/ajax',
			nonce: 'n1',
			approveNonce: 'n-approve',
			rejectNonce: 'n-reject',
			strings: { confirmRefund: 'Refund?', confirmApprovePayment: 'Deposit received?', error: 'Error', requestApproved: 'Approved.', requestRejected: 'Rejected.' },
		};
		$.ajax = jest.fn();
		window.confirm = jest.fn( () => true );
		require( '../../assets/js/admin/deposit-management.js' );
		await new Promise( ( resolve ) => $( resolve ) );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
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

	const call = () => $.ajax.mock.calls[ 0 ][ 0 ];

	afterEach( () => {
		$( document ).off();
		jest.restoreAllMocks();
		delete global.jQuery;
		delete window.mhmDepositManagement;
		document.body.innerHTML = '';
	} );

	test( 'the question before "payment received" is the one the button carries', async () => {
		await boot( '<button id="approve-payment" data-booking-id="7" data-confirm="Did you receive 200 from the customer?">x</button>' );
		$( '#approve-payment' ).trigger( 'click' );
		expect( window.confirm ).toHaveBeenCalledWith( 'Did you receive 200 from the customer?' );
		expect( call().data.action ).toBe( 'mhmrentiva_approve_payment' );
	} );

	test( 'an ordinary booking keeps its question', async () => {
		await boot( '<button id="approve-payment" data-booking-id="7">x</button>' );
		$( '#approve-payment' ).trigger( 'click' );
		expect( window.confirm ).toHaveBeenCalledWith( 'Deposit received?' );
	} );

	test( 'approve sends its own nonce and reloads', async () => {
		await boot( '<button id="approve-request" data-booking-id="7">x</button>' );
		$( '#approve-request' ).trigger( 'click' );
		expect( window.confirm ).not.toHaveBeenCalled();
		expect( call().data ).toEqual( { action: 'mhmrentiva_approve_booking', nonce: 'n-approve', booking_id: 7 } );

		call().success( { success: true, data: { status: 'confirmed' } } );
		expect( document.querySelector( '.notice-success' ).textContent ).toContain( 'Approved.' );
		expect( reloads ).toBe( 1 );
	} );

	test( 'reject asks, and a refusal stays in the box with its reason', async () => {
		await boot( '<button id="reject-request" data-booking-id="7" data-confirm="Reject this request?">x</button>' );
		window.confirm = jest.fn( () => false );
		$( '#reject-request' ).trigger( 'click' );
		expect( window.confirm ).toHaveBeenCalledWith( 'Reject this request?' );
		expect( $.ajax ).not.toHaveBeenCalled();

		window.confirm = jest.fn( () => true );
		$( '#reject-request' ).trigger( 'click' );
		expect( call().data ).toEqual( { action: 'mhmrentiva_reject_request', nonce: 'n-reject', booking_id: 7 } );
		call().error( { responseJSON: { success: false, data: { message: 'It changed meanwhile.' } } } );
		expect( document.querySelector( '.inside .notice-error' ).textContent ).toContain( 'It changed meanwhile.' );
		expect( document.querySelector( '#reject-request' ).disabled ).toBe( false );
		expect( reloads ).toBe( 0 );
	} );

	test( 'a rejection that leaves something to do is read before anything reloads', async () => {
		await boot( '<button id="reject-request" data-booking-id="7" data-confirm="Reject?">x</button>' );
		$( '#reject-request' ).trigger( 'click' );
		call().success( { success: true, data: { status: 'cancelled', message: 'Give the money back by hand.', level: 'warning' } } );
		expect( document.querySelector( '.notice-warning' ).textContent ).toContain( 'Give the money back by hand.' );
		expect( reloads ).toBe( 0 );
	} );
} );
