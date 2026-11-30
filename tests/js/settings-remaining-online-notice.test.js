/**
 * @jest-environment jsdom
 */

/**
 * Settings: saved notices turn into short-lived toasts, except the warning
 * printed when the remainder is switched to online payment. That one has three
 * separate lines the administrator has to read, so it stays on the page.
 * Markup mirrors WordPress settings_errors().
 */
describe( 'settings notice to toast conversion', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.resetModules();
		const $ = require( 'jquery' );
		global.jQuery = $;
		window.jQuery = $;
		document.body.innerHTML =
			'<div class="wrap">' +
			"<div id='setting-error-settings_updated' class='notice notice-success settings-error is-dismissible'><p><strong>Settings saved.</strong></p></div>" +
			"<div id='setting-error-mhmrentiva_remaining_online_saved' class='notice notice-warning settings-error is-dismissible'><p><strong>Line one.<br />Line two.<br />Line three.</strong></p></div>" +
			'</div>';
		require( '../../assets/js/admin/settings.js' );
		jest.advanceTimersByTime( 100 );
	} );

	afterEach( () => {
		jest.runOnlyPendingTimers();
		jest.useRealTimers();
		document.body.innerHTML = '';
	} );

	test( 'the remainder-online warning stays a page notice with its lines', () => {
		const notice = document.getElementById( 'setting-error-mhmrentiva_remaining_online_saved' );

		expect( notice.style.display ).not.toBe( 'none' );
		expect( notice.querySelectorAll( 'br' ) ).toHaveLength( 2 );
		const texts = Array.from( document.querySelectorAll( '.rv-notification-text' ) ).map( ( el ) => el.textContent );
		expect( texts.some( ( t ) => t.includes( 'Line one.' ) ) ).toBe( false );
	} );

	test( 'other saved notices still become a toast', () => {
		const saved = document.getElementById( 'setting-error-settings_updated' );

		expect( saved.style.display ).toBe( 'none' );
		const texts = Array.from( document.querySelectorAll( '.rv-notification-text' ) ).map( ( el ) => el.textContent );
		expect( texts ).toContain( 'Settings saved.' );
	} );
} );
