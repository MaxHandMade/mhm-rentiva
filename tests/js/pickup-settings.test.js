/**
 * @jest-environment jsdom
 */

/**
 * The Payment tab shows what belongs to the chosen payment type. Everything is
 * still sent, and nothing is hidden when the script does not run.
 */
describe( 'payment tab: pay at pickup', () => {
	const name = ( key ) => 'mhmrentiva_settings[mhmrentiva_' + key + ']';

	function load( type, transfers = '' ) {
		jest.resetModules();
		document.body.innerHTML = `
			<form><table><tbody>
				<tr id="type"><td>
					<select name="${ name( 'rental_deposit_type' ) }">
						<option value="full_payment">Full</option><option value="percentage">Deposit</option><option value="pay_at_pickup">Pickup</option>
					</select>
					<p data-mhm-pickup="off">usual</p>
					<div data-mhm-pickup="on"><p>request</p>
						<div class="mhm-pickup-alert mhm-pickup-page"><p class="mhm-pickup-page-text">missing</p><button type="button" id="mhm-create-checkout-page">Create</button></div>
					</div>
				</td></tr>
				<tr id="rate"><td><input type="number" min="1" max="100" name="${ name( 'rental_deposit_rate' ) }" value="10"></td></tr>
				<tr id="hours"><td><input type="number" min="1" max="720" name="${ name( 'booking_approval_hours' ) }" value="24"><p id="note" data-mhm-pickup="${ transfers ? 'always' : 'on' }">hours</p></td></tr>
				<tr id="scope"><td><p class="mhm-pickup-scope" data-mhm-pickup="on">scope</p></td></tr>
				<tr id="cart"><td><input type="checkbox"></td></tr>
			</tbody></table></form>`;
		document.querySelector( 'select' ).value = type;
		window.mhmPickupSettings = { ajaxUrl: '/ajax', nonce: 'n', transfers, i18n: { creating: 'Creating…', failed: 'Not created.', hidden: 'Not published.', edit: 'Edit the page' } };
		require( '../../assets/js/admin/pickup-settings.js' );
	}

	const shown = () => [ 'type', 'rate', 'hours', 'scope', 'cart' ].filter( ( id ) => ! document.getElementById( id ).hidden ).join( ' ' );
	const choose = ( value ) => {
		const select = document.querySelector( 'select' );
		select.value = value;
		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	};

	test( 'each type shows its own rows', () => {
		load( 'pay_at_pickup' );
		expect( shown() ).toBe( 'type hours scope cart' );
		expect( document.querySelector( '[data-mhm-pickup="off"]' ).hidden ).toBe( true );
		expect( document.querySelector( '[data-mhm-pickup="on"]' ).hidden ).toBe( false );

		choose( 'percentage' );
		expect( shown() ).toBe( 'type rate cart' );
		expect( document.querySelector( '[data-mhm-pickup="off"]' ).hidden ).toBe( false );

		choose( 'full_payment' );
		expect( shown() ).toBe( 'type cart' );
	} );

	test( 'the time to answer stays while transfers are requests', () => {
		load( 'percentage', '1' );
		const note = document.getElementById( 'note' );
		expect( shown() ).toBe( 'type rate hours cart' );
		expect( note.hidden ).toBe( false );
		choose( 'pay_at_pickup' );
		expect( shown() ).toBe( 'type hours scope cart' );
		expect( note.hidden ).toBe( false );
	} );

	test( 'the transfer tab goes by its own type', () => {
		jest.resetModules();
		document.body.innerHTML = `
			<table><tbody>
				<tr><td><select name="${ name( 'transfer_deposit_type' ) }"><option value="full_payment">Full</option><option value="percentage">Deposit</option><option value="pay_at_pickup">Vehicle</option></select>
					<p data-mhm-pickup="off">usual</p><div data-mhm-pickup="on">request</div></td></tr>
				<tr id="rate"><td><input type="number" min="1" max="100" name="${ name( 'transfer_deposit_rate' ) }" value="20"></td></tr>
			</tbody></table>`;
		window.mhmPickupSettings = {};
		require( '../../assets/js/admin/pickup-settings.js' );
		const state = () => [ '#rate', '[data-mhm-pickup="off"]', '[data-mhm-pickup="on"]' ].map( ( one ) => ! document.querySelector( one ).hidden );

		expect( state() ).toEqual( [ false, true, false ] );
		choose( 'percentage' );
		expect( state() ).toEqual( [ true, true, false ] );
		choose( 'pay_at_pickup' );
		expect( state() ).toEqual( [ false, false, true ] );
	} );

	test( 'hidden values are still sent, and a wrong one cannot stop the save', () => {
		load( 'percentage' );
		const rate = document.querySelector( '#rate input' );
		rate.value = '900';
		choose( 'full_payment' );

		expect( rate.disabled ).toBe( false );
		expect( rate.value ).toBe( '10' );
	} );

	test( 'the page is made and the alert goes', async () => {
		load( 'pay_at_pickup' );
		window.fetch = jest.fn( () => Promise.resolve( { json: () => Promise.resolve( { success: true, data: { state: 'ready' } } ) } ) );
		const button = document.getElementById( 'mhm-create-checkout-page' );
		button.click();
		expect( button.disabled ).toBe( true );
		button.click();
		await new Promise( process.nextTick );
		await new Promise( process.nextTick );

		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		expect( window.fetch.mock.calls[ 0 ][ 1 ].body.get( 'action' ) ).toBe( 'mhmrentiva_create_checkout_page' );
		expect( document.querySelector( '.mhm-pickup-page' ) ).toBeNull();
	} );

	test( 'a draft that was found is offered for editing', async () => {
		load( 'pay_at_pickup' );
		window.fetch = jest.fn( () => Promise.resolve( { json: () => Promise.resolve( { success: true, data: { state: 'hidden', edit: 'http://x.test/edit' } } ) } ) );
		document.getElementById( 'mhm-create-checkout-page' ).click();
		await new Promise( process.nextTick );
		await new Promise( process.nextTick );

		expect( document.querySelector( '.mhm-pickup-page-text' ).textContent ).toBe( 'Not published.' );
		expect( document.querySelector( '.mhm-pickup-page a' ).href ).toBe( 'http://x.test/edit' );
		expect( document.getElementById( 'mhm-create-checkout-page' ) ).toBeNull();
	} );

	test( 'a failure gives the button back and says so', async () => {
		load( 'pay_at_pickup' );
		window.fetch = jest.fn( () => Promise.reject( new Error( 'x' ) ) );
		document.getElementById( 'mhm-create-checkout-page' ).click();
		await new Promise( process.nextTick );
		await new Promise( process.nextTick );

		expect( document.getElementById( 'mhm-create-checkout-page' ).disabled ).toBe( false );
		expect( document.querySelector( '.mhm-pickup-page' ).textContent ).toContain( 'Not created.' );
	} );
} );
