/**
 * @jest-environment jsdom
 */

/**
 * The row of a rental request: approve it or reject it. The status cell
 * follows, and the line that said until when goes with the question.
 */
describe( 'bookings list: answer a rental request', () => {
	let $;
	let sent;

	beforeEach( () => {
		jest.resetModules();
		document.body.innerHTML = `
			<table><tbody><tr>
				<td class="title column-title"><div class="row-actions">
					<span class="mhmrentiva_approve"><a href="#" class="rv-bkl-approve" data-booking-id="7">Approve</a> | </span>
					<span class="mhmrentiva_reject"><a href="#" class="rv-bkl-reject" data-booking-id="7">Reject</a> | </span>
				</div></td>
				<td class="column-mhmrentiva_booking_status"><span class="badge status-pending">Pending</span><span class="mhm-answer-by">until noon</span></td>
				<td class="column-mhmrentiva_booking_remaining"><span class="remaining-amount at-pickup">100</span></td>
				<td class="column-mhmrentiva_booking_payment"><span class="badge payment-status-at_pickup">Due at pickup</span><div class="amount">100</div><span class="mhm-gateway-pill">Pay at pickup</span></td>
			</tr></tbody></table>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		global.pagenow = 'edit-mhmrentiva_booking';
		window.mhmBookingApprove = {
			ajaxUrl: '/ajax',
			nonce: 'n-approve',
			rejectNonce: 'n-reject',
			i18n: { approve: 'Approve', approving: 'Approving…', approved: 'Approved.', failed: 'Failed.', reject: 'Reject', rejecting: 'Rejecting…', rejected: 'Rejected.', rejectFailed: 'Not rejected.', confirmReject: 'Reject this request?' },
		};
		sent = null;
		$.post = jest.fn( () => {
			sent = $.Deferred();
			return sent;
		} );
		window.confirm = jest.fn( () => true );
		require( '../../assets/js/admin/booking-approve.js' );

		return new Promise( ( resolve ) => $( resolve ) );
	} );

	afterEach( () => {
		$( document ).off();
		delete global.pagenow;
		delete global.jQuery;
	} );

	const cell = () => document.querySelector( '.column-mhmrentiva_booking_status' );

	test( 'reject asks first and sends nothing when declined', () => {
		window.confirm = jest.fn( () => false );
		$( '.rv-bkl-reject' ).trigger( 'click' );

		expect( window.confirm ).toHaveBeenCalledWith( 'Reject this request?' );
		expect( $.post ).not.toHaveBeenCalled();
	} );

	test( 'a rejected request loses both links and its deadline', () => {
		$( '.rv-bkl-reject' ).trigger( 'click' );
		expect( $.post ).toHaveBeenCalledWith( '/ajax', { action: 'mhmrentiva_reject_request', booking_id: 7, nonce: 'n-reject' } );

		sent.resolve( { success: true, data: { status: 'cancelled', label: 'Cancelled' } } );

		expect( cell().textContent.trim() ).toBe( 'Cancelled' );
		expect( cell().querySelector( '.badge' ).className ).toBe( 'badge status-cancelled' );
		expect( document.querySelector( '.mhmrentiva_approve' ) ).toBeNull();
		expect( document.querySelector( '.mhmrentiva_reject' ) ).toBeNull();
	} );

	test( 'a rejected request owes nothing any more', () => {
		$( '.rv-bkl-reject' ).trigger( 'click' );
		sent.resolve( { success: true, data: { status: 'cancelled', label: 'Cancelled' } } );

		expect( document.querySelector( '.remaining-amount' ).className ).toBe( 'remaining-amount is-void' );
		expect( document.querySelector( '.column-mhmrentiva_booking_payment' ).textContent ).toBe( 'Pay at pickup' );
	} );

	test( 'an approved request still owes it', () => {
		$( '.rv-bkl-approve' ).trigger( 'click' );
		sent.resolve( { success: true, data: { status: 'confirmed', label: 'Confirmed' } } );

		expect( document.querySelector( '.remaining-amount' ).className ).toBe( 'remaining-amount at-pickup' );
		expect( document.querySelector( '.column-mhmrentiva_booking_payment' ).textContent ).toContain( 'Due at pickup' );
	} );

	test( 'an approved request does the same without a question', () => {
		$( '.rv-bkl-approve' ).trigger( 'click' );
		expect( window.confirm ).not.toHaveBeenCalled();
		expect( $.post ).toHaveBeenCalledWith( '/ajax', { action: 'mhmrentiva_approve_booking', booking_id: 7, nonce: 'n-approve' } );

		sent.resolve( { success: true, data: { status: 'confirmed', label: 'Confirmed' } } );

		expect( cell().textContent.trim() ).toBe( 'Confirmed' );
		expect( document.querySelector( '.mhmrentiva_reject' ) ).toBeNull();
	} );

	test( 'the reason of a refusal is shown, not a general one', () => {
		$( '.rv-bkl-approve' ).trigger( 'click' );
		sent.reject( { responseJSON: { success: false, data: { message: 'The dates are taken.' } } } );
		expect( document.querySelector( '[role="alert"]' ).textContent ).toBe( 'The dates are taken.' );
		expect( document.querySelector( '.rv-bkl-approve' ).textContent ).toBe( 'Approve' );

		$( '.rv-bkl-reject' ).trigger( 'click' );
		sent.reject( {} );
		expect( document.querySelectorAll( '[role="alert"]' ) ).toHaveLength( 1 );
		expect( document.querySelector( '[role="alert"]' ).textContent ).toBe( 'Not rejected.' );
		expect( document.querySelector( '.rv-bkl-reject' ).textContent ).toBe( 'Reject' );
	} );

	test( 'one answer at a time', () => {
		$( '.rv-bkl-approve' ).trigger( 'click' );
		$( '.rv-bkl-reject' ).trigger( 'click' );

		expect( $.post ).toHaveBeenCalledTimes( 1 );
	} );
} );
