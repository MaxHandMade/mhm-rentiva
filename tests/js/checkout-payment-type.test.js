/**
 * @jest-environment jsdom
 */

/**
 * PR K, R11: the payment type cards are `rvs-option`s found through
 * data-rvs-payment-option. WooCommerce re-renders them after update_checkout,
 * so the selected state comes back on `updated_checkout`, and a change still
 * posts the type and asks for that update.
 */
// What WooCommerce hands over with the event when its refresh worked.
const NEW_TOTALS = { result: 'success', fragments: { '.woocommerce-checkout-review-order-table': '<table></table>' } };

describe( 'checkout payment type cards', () => {
	let $;
	let answer;

	const card = ( value, checked ) => `
		<label class="rvs-option" data-rvs-payment-option>
			<input type="radio" name="mhmrentiva_booking_payment_type" value="${ value }" ${ checked ? 'checked' : '' }>
		</label>`;

	const page = ( first = true ) => `
		<div id="cards">${ card( 'deposit', first ) }${ card( 'full', ! first ) }</div>`;

	const selected = () =>
		$( '.rvs-option--selected input' )
			.map( ( _, el ) => el.value )
			.get();

	beforeEach( async () => {
		jest.resetModules();
		document.body.innerHTML = `<form class="checkout">${ page() }</form>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		answer = ( options ) => options.success( { success: true, data: { changed: false } } );
		$.ajax = jest.fn( ( options ) => answer( options ) );
		window.mhmCheckoutPaymentType = { ajaxUrl: '/ajax', nonce: 'n' };
		$( document ).off();
		$( document.body ).off();
		require( '../../assets/js/frontend/checkout-payment-type.js' );
		await new Promise( ( resolve ) => $( resolve ) );
	} );

	test( 'the checked card is selected on load and its type is synced once', () => {
		expect( selected() ).toEqual( [ 'deposit' ] );
		expect( $.ajax ).toHaveBeenCalledTimes( 1 );
		expect( $.ajax.mock.calls[ 0 ][ 0 ].data ).toMatchObject( {
			action: 'mhmrentiva_update_booking_payment_type',
			payment_type: 'deposit',
			nonce: 'n',
		} );
	} );

	test( 'a change moves the selected state, posts the type and updates the checkout', () => {
		const updates = jest.fn();
		$( 'body' ).on( 'update_checkout', updates );

		$( 'input[value="full"]' ).prop( 'checked', true ).trigger( 'change' );

		expect( selected() ).toEqual( [ 'full' ] );
		expect( $.ajax.mock.calls[ 1 ][ 0 ].data ).toMatchObject( { payment_type: 'full', nonce: 'n' } );
		expect( updates ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'cards drawn anew after update_checkout get their state back and keep working', () => {
		document.getElementById( 'cards' ).outerHTML = page( false );
		expect( selected() ).toEqual( [] );

		$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
		expect( selected() ).toEqual( [ 'full' ] );

		$( 'input[value="deposit"]' ).prop( 'checked', true ).trigger( 'change' );
		expect( selected() ).toEqual( [ 'deposit' ] );
	} );

	describe( 'the order waits for the total of the latest choice', () => {
		let requests;
		let updates;

		// What WooCommerce asks before it sends the order.
		const mayPlaceOrder = () => false !== $( 'form.checkout' ).triggerHandler( 'checkout_place_order' );
		const choose = ( value ) => $( `input[value="${ value }"]` ).prop( 'checked', true ).trigger( 'change' );
		const succeed = ( request, changed = true ) => request.success( { success: true, data: { changed } } );

		beforeEach( () => {
			requests = [];
			answer = ( options ) => requests.push( options );
			updates = jest.fn();
			$( document.body ).on( 'update_checkout', updates );
		} );

		test( 'held from the change until the new total is on the page', () => {
			expect( mayPlaceOrder() ).toBe( true );

			choose( 'full' );
			expect( mayPlaceOrder() ).toBe( false );
			expect( updates ).not.toHaveBeenCalled();

			succeed( requests[ 0 ] );
			expect( updates ).toHaveBeenCalledTimes( 1 );
			expect( mayPlaceOrder() ).toBe( false );
			// The attempt cancelled WooCommerce's pending refresh: it is asked again.
			expect( updates ).toHaveBeenCalledTimes( 2 );

			$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
			expect( mayPlaceOrder() ).toBe( true );
		} );

		test( 'choices made meanwhile are saved one after the other, the last one last', () => {
			choose( 'full' );
			choose( 'deposit' );
			choose( 'full' );
			choose( 'deposit' );
			expect( requests ).toHaveLength( 1 );

			succeed( requests[ 0 ] );
			expect( requests ).toHaveLength( 2 );
			expect( requests[ 1 ].data.payment_type ).toBe( 'deposit' );
			expect( updates ).not.toHaveBeenCalled();
			expect( mayPlaceOrder() ).toBe( false );

			succeed( requests[ 1 ] );
			expect( requests ).toHaveLength( 2 );
			expect( updates ).toHaveBeenCalledTimes( 1 );
		} );

		test.each( [
			[ 'refused', ( request ) => request.success( { success: false } ) ],
			[ 'lost', ( request ) => request.error( {}, 'error', 'offline' ) ],
		] )( 'a choice that was %s goes back to the one the cart charges', ( _, fail ) => {
			const logged = jest.spyOn( console, 'error' ).mockImplementation( () => {} );
			choose( 'full' );
			fail( requests[ 0 ] );

			expect( logged ).toHaveBeenCalled();
			logged.mockRestore();
			expect( $( 'input:checked' ).val() ).toBe( 'deposit' );
			expect( selected() ).toEqual( [ 'deposit' ] );
			expect( requests ).toHaveLength( 1 );
			// The refresh also lifts the veil.
			expect( updates ).toHaveBeenCalledTimes( 1 );
			$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
			expect( mayPlaceOrder() ).toBe( true );
		} );

		test( 'a refresh that failed does not hold the order for good; an aborted one is followed by another', () => {
			choose( 'full' );
			succeed( requests[ 0 ] );

			const url = '/?wc-ajax=update_order_review';
			$( document ).trigger( 'ajaxError', [ { statusText: 'abort' }, { url } ] );
			expect( mayPlaceOrder() ).toBe( false );
			$( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url: '/other' } ] );
			expect( mayPlaceOrder() ).toBe( false );
			$( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url } ] );
			updates.mockClear();

			// The page may still show the old total: one more refresh first.
			expect( mayPlaceOrder() ).toBe( false );
			expect( updates ).toHaveBeenCalledTimes( 1 );
			$( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url } ] );
			expect( mayPlaceOrder() ).toBe( true );
		} );

		test.each( [
			[ 'a page', '<!DOCTYPE html>' ],
			[ 'nothing', undefined ],
			[ 'no totals', { result: 'success', fragments: {} } ],
		] )( 'an answer that carries %s is a failed refresh', ( _, data ) => {
			choose( 'full' );
			succeed( requests[ 0 ] );
			$( document.body ).trigger( 'updated_checkout', [ data ] );
			// Another refresh without totals, not asked for here, proves nothing.
			$( document.body ).trigger( 'updated_checkout', [ data ] );
			expect( mayPlaceOrder() ).toBe( false );
			$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
			expect( mayPlaceOrder() ).toBe( true );
		} );

		test( 'every choice has its own one more refresh', () => {
			const lose = () => $( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url: '/?wc-ajax=update_order_review' } ] );
			choose( 'full' );
			succeed( requests[ 0 ] );
			lose();
			expect( mayPlaceOrder() ).toBe( false );
			lose();
			expect( mayPlaceOrder() ).toBe( true );

			choose( 'deposit' );
			succeed( requests[ 1 ] );
			lose();
			expect( mayPlaceOrder() ).toBe( false );
		} );

		test( 'a refresh that failed lifts the veil', () => {
			$.fn.block = jest.fn();
			$.fn.unblock = jest.fn();
			choose( 'full' );
			succeed( requests[ 0 ] );
			$( document ).trigger( 'ajaxError', [ { statusText: 'timeout' }, { url: '/?wc-ajax=update_order_review' } ] );

			expect( $.fn.unblock ).toHaveBeenCalledTimes( 1 );
			delete $.fn.block;
			delete $.fn.unblock;
		} );
	} );

	test( 'a choice changed and taken back before the first answer still lifts the veil', async () => {
		jest.resetModules();
		$( document ).off();
		$( document.body ).off();
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		const requests = [];
		$.ajax = jest.fn( ( options ) => requests.push( options ) );
		$.fn.block = jest.fn();
		const updates = jest.fn();
		$( document.body ).on( 'update_checkout', updates );
		require( '../../assets/js/frontend/checkout-payment-type.js' );
		await new Promise( ( resolve ) => $( resolve ) );

		$( 'input[value="full"]' ).prop( 'checked', true ).trigger( 'change' );
		$( 'input[value="deposit"]' ).prop( 'checked', true ).trigger( 'change' );
		expect( $.fn.block ).toHaveBeenCalled();
		requests[ 0 ].success( { success: true, data: { changed: false } } );

		expect( requests ).toHaveLength( 1 );
		expect( updates ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'the first answer refreshes the page only when the cart had to change', async () => {
		for ( const [ changed, times ] of [ [ false, 0 ], [ true, 1 ] ] ) {
			jest.resetModules();
			$( document ).off();
			$( document.body ).off();
			$ = require( 'jquery' );
			global.jQuery = $;
			window.jQuery = $;
			$.ajax = jest.fn( ( options ) => options.success( { success: true, data: { changed } } ) );
			const updates = jest.fn();
			$( document.body ).on( 'update_checkout', updates );
			require( '../../assets/js/frontend/checkout-payment-type.js' );
			await new Promise( ( resolve ) => $( resolve ) );
			expect( updates ).toHaveBeenCalledTimes( times );
		}
	} );

	describe( 'keyboard focus when WooCommerce replaces the block', () => {
		const block = ( first ) => `<div id="mhm-booking-payment-type">${ page( first ) }</div>`;
		const replaceBlock = ( first ) => {
			$( '#mhm-booking-payment-type' ).replaceWith( block( first ) );
			$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
		};

		beforeEach( () => {
			document.body.innerHTML = block( true ) + '<input id="phone">';
		} );

		test( 'focus inside the block goes to the checked radio of the new one', () => {
			$( 'input[value="full"]' ).trigger( 'focus' );
			replaceBlock( false );
			expect( document.activeElement ).toBe( $( 'input[value="full"]' )[ 0 ] );

			// And again: the radio focused by the script counts as focus inside.
			replaceBlock( true );
			expect( document.activeElement ).toBe( $( 'input[value="deposit"]' )[ 0 ] );
		} );

		test( 'focus elsewhere, or moved elsewhere before the answer, stays there', () => {
			$( 'input[value="full"]' ).trigger( 'focus' );
			$( '#phone' ).trigger( 'focus' );
			replaceBlock( false );
			expect( document.activeElement.id ).toBe( 'phone' );
		} );

		test( 'no focus on the page: none is taken', async () => {
			replaceBlock( false );
			expect( document.activeElement ).toBe( document.body );

			// The customer clicked an empty part of the page before the answer.
			const radio = $( 'input[value="full"]' )[ 0 ];
			radio.focus();
			radio.blur();
			await new Promise( ( resolve ) => setTimeout( resolve, 5 ) );
			replaceBlock( false );
			expect( document.activeElement ).toBe( document.body );
		} );

		test( 'a block left in place keeps its focused radio', () => {
			const radio = $( 'input[value="full"]' )[ 0 ];
			radio.focus();
			$( document.body ).trigger( 'updated_checkout', [ NEW_TOTALS ] );
			expect( document.activeElement ).toBe( radio );
		} );
	} );

	test( 'the script no longer looks for the old class', () => {
		const source = require( 'fs' ).readFileSync(
			require( 'path' ).join( __dirname, '../../assets/js/frontend/checkout-payment-type.js' ),
			'utf8'
		);
		expect( source ).not.toContain( 'mhm-payment-type-option' );
		expect( source ).toContain( '[data-rvs-payment-option]' );
	} );
} );
