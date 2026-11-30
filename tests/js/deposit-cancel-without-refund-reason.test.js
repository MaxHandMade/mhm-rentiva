/**
 * @jest-environment jsdom
 */

/**
 * "Cancel without refund": the reason is typed in the box beside the button
 * (no browser prompt), it is required, and it is sent with the request. The
 * confirmation stays, as for the other actions.
 * Markup mirrors BookingDepositMetaBox::render_deposit_actions().
 */
describe( 'deposit box: cancel without refund reason', () => {
	let jQuery;

	const boot = async () => {
		jest.resetModules();
		document.body.innerHTML = `
			<div class="postbox"><div class="inside"><div class="deposit-management-metabox">
				<p class="mhm-cancel-without-refund-reason"><label for="cancel-without-refund-reason">Reason</label>
				<textarea id="cancel-without-refund-reason"></textarea></p>
				<button type="button" class="deposit-action-btn danger" id="cancel-without-refund" data-booking-id="42"><span class="dashicons"></span>Cancel without refund</button>
			</div></div></div>`;
		jQuery = require( 'jquery' );
		global.jQuery = jQuery;
		window.jQuery = jQuery;
		window.mhmDepositManagement = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			nonce: 'n1',
			strings: {
				confirmCancelWithoutRefund: 'Cancel this booking without refund?',
				cancelReasonRequired: 'Enter the reason for the booking history first.',
				error: 'Error',
			},
		};
		jQuery.ajax = jest.fn();
		window.confirm = jest.fn( () => true );
		window.prompt = jest.fn( () => 'from a prompt' );
		require( '../../assets/js/admin/deposit-management.js' );
		await new Promise( ( resolve ) => jQuery( resolve ) );
		// The ready callback that builds the handler runs after the one above.
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	};

	afterEach( () => {
		delete global.jQuery;
		delete window.mhmDepositManagement;
		document.body.innerHTML = '';
	} );

	test( 'an empty reason is refused before anything is asked or sent', async () => {
		await boot();
		jQuery( '#cancel-without-refund' ).trigger( 'click' );

		expect( window.prompt ).not.toHaveBeenCalled();
		expect( window.confirm ).not.toHaveBeenCalled();
		expect( jQuery.ajax ).not.toHaveBeenCalled();
		expect( document.querySelector( '.notice-error' ).textContent ).toContain( 'Enter the reason for the booking history first.' );
	} );

	test( 'the typed reason is confirmed and sent with the request', async () => {
		await boot();
		jQuery( '#cancel-without-refund-reason' ).val( '  No payment by the deadline.  ' );
		jQuery( '#cancel-without-refund' ).trigger( 'click' );

		expect( window.prompt ).not.toHaveBeenCalled();
		expect( window.confirm ).toHaveBeenCalledWith( 'Cancel this booking without refund?' );
		expect( jQuery.ajax ).toHaveBeenCalledTimes( 1 );
		const data = jQuery.ajax.mock.calls[ 0 ][ 0 ].data;
		expect( data.action ).toBe( 'mhmrentiva_cancel_without_refund' );
		expect( data.booking_id ).toBe( 42 );
		expect( data.reason ).toBe( 'No payment by the deadline.' );
	} );

	test( 'declining the confirmation sends nothing', async () => {
		await boot();
		window.confirm = jest.fn( () => false );
		jQuery( '#cancel-without-refund-reason' ).val( 'Reason' );
		jQuery( '#cancel-without-refund' ).trigger( 'click' );

		expect( jQuery.ajax ).not.toHaveBeenCalled();
	} );
} );
