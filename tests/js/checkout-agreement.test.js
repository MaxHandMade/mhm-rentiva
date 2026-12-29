/**
 * @jest-environment jsdom
 */

/**
 * The rental agreement on the checkout (assets/js/frontend/checkout-agreement.js).
 * The tick goes onto the cart line with WooCommerce's refresh, where an express
 * payment button finds it; the box survives a payment block drawn again; an
 * order placed in the meantime waits for the refresh instead of racing it.
 */
const BOX = ( id = 'a', version = 'v1' ) => `<div id="payment" data-n="${ id }"><section data-rvs-agreement>
	<input type="checkbox" name="terms_accepted" value="1" data-rvs-agreement-consent>
	<input type="hidden" name="terms_version" value="${ version }" data-rvs-agreement-version>
	<p data-rvs-agreement-error hidden>Accept it.</p>
</section></div>`;

describe( 'rental agreement on the checkout', () => {
	let $;
	let refreshes;
	let submitted;

	const box = () => document.querySelector( '[data-rvs-agreement-consent]' );
	const error = () => document.querySelector( '[data-rvs-agreement-error]' );
	const tick = ( on ) => $( box() ).prop( 'checked', on ).trigger( 'change' );
	const place = () => $( 'form.checkout' ).triggerHandler( 'checkout_place_order' );
	const updated = () => $( document.body ).trigger( 'updated_checkout', [ { fragments: {} } ] );

	beforeEach( async () => {
		jest.resetModules();
		document.body.innerHTML = `<form class="checkout"><div class="order-total">552</div>${ BOX() }</form>`;
		$ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		$( document ).off();
		$( document.body ).off();
		refreshes = jest.fn();
		submitted = jest.fn( () => false );
		$( document.body ).on( 'update_checkout', refreshes );
		require( '../../assets/js/frontend/checkout-agreement.js' );
		await new Promise( ( resolve ) => $( resolve ) );
		$( 'form.checkout' ).on( 'submit', submitted );
	} );

	test( 'a tick is sent with a refresh, and so is taking it off', () => {
		tick( true );
		expect( refreshes ).toHaveBeenCalledTimes( 1 );
		tick( false );
		expect( refreshes ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'the tick is there again on a payment block drawn again', () => {
		tick( true );
		$( '#payment' ).replaceWith( BOX( 'b' ) );
		updated();
		expect( box().checked ).toBe( true );
		expect( refreshes ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'the tick is not carried over to another text, nor is an order', () => {
		tick( true );
		place();
		$( '#payment' ).replaceWith( BOX( 'b', 'v2' ) );
		updated();
		expect( box().checked ).toBe( false );
		expect( submitted ).not.toHaveBeenCalled();
		expect( error().hidden ).toBe( false );
		$( '#payment' ).replaceWith( BOX( 'c', 'v2' ) );
		updated();
		expect( box().checked ).toBe( false );
	} );

	test( 'a box left empty stays empty', () => {
		$( '#payment' ).replaceWith( BOX( 'b' ) );
		updated();
		expect( box().checked ).toBe( false );
	} );

	test( 'an order placed right after the tick goes out once, after the refresh', () => {
		tick( true );
		expect( place() ).toBe( false );
		expect( refreshes ).toHaveBeenCalledTimes( 2 );
		updated();
		expect( submitted ).toHaveBeenCalledTimes( 1 );
		expect( place() ).toBeUndefined();
		updated();
		expect( submitted ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a held order does not go out when the refresh brought another total', () => {
		tick( true );
		place();
		$( '.order-total' ).text( '600' );
		updated();
		expect( submitted ).not.toHaveBeenCalled();
	} );

	test( 'a refresh that failed does not swallow the order', () => {
		tick( true );
		place();
		$( document ).trigger( 'ajaxError', [ { statusText: 'error' }, { url: '/?wc-ajax=update_order_review' } ] );
		expect( submitted ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a refused order marks the empty box; the tick clears it', () => {
		$( document.body ).trigger( 'checkout_error', [ '' ] );
		expect( error().hidden ).toBe( false );
		expect( box().getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		tick( true );
		expect( error().hidden ).toBe( true );
		expect( box().getAttribute( 'aria-invalid' ) ).toBe( 'false' );
	} );
} );
