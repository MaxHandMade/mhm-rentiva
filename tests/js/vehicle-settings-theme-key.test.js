/**
 * @jest-environment jsdom
 */
/**
 * The lasting key of a custom vehicle field on the Vehicle Settings page:
 * typed when adding, shown under the name, changed in Edit Names.
 */
describe( 'custom field key', () => {
	let answer;
	const flush = async () => { for ( let i = 0; i < 6; i++ ) { await Promise.resolve(); } };
	const $ = ( s ) => document.querySelector( s );
	const button = ( text, root = document ) => [ ...root.querySelectorAll( 'button' ) ].find( ( b ) => b.textContent === text );
	const type = ( input, value ) => {
		input.value = value;
		input.dispatchEvent( new Event( 'input' ) );
	};
	const sent = () => new URLSearchParams( window.fetch.mock.calls.at( -1 )[ 1 ].body );

	beforeEach( () => {
		jest.resetModules();
		document.body.innerHTML = '<div id="rv-vs-app"></div>';
		const field = { type: 'detail', enabled: true, core: false, meta: null };
		window.ajaxurl = '/ajax';
		window.mhmVehicleSettings = { nonce: 'n', state: { fields: [
			{ ...field, id: 'detail:seats', key: 'seats', label: 'Seats', custom: false, themeKey: '' },
			{ ...field, id: 'detail:custom_1', key: 'custom_1', label: 'Length $&', custom: true, themeKey: 'length' },
			{ ...field, id: 'detail:custom_2', key: 'custom_2', label: 'Old', custom: true, themeKey: '' },
		] } };
		window.fetch = jest.fn( () => Promise.resolve( { json: () => Promise.resolve( answer ) } ) );
		require( '../../assets/js/admin/vehicle-settings-v2.js' );
		document.dispatchEvent( new Event( 'DOMContentLoaded' ) );
	} );

	it( 'shows the key under the name, and nothing for a field without one', () => {
		expect( [ ...document.querySelectorAll( '.rv-vs__theme-key' ) ].map( ( e ) => e.textContent ) ).toEqual( [ 'length' ] );
	} );

	it( 'sends the typed key with a new field and shows the one the server kept', async () => {
		answer = { success: true, data: { key: 'custom_3', themeKey: 'height' } };
		type( $( '.rv-vs__addcustom .rv-vs__input' ), 'Height' );
		type( $( '#rv-vs-theme-key' ), ' Height ' );
		button( 'Add' ).click();
		await flush();

		expect( sent().get( 'theme_key' ) ).toBe( 'Height' );
		expect( document.querySelectorAll( '.rv-vs__theme-key' )[ 1 ].textContent ).toBe( 'height' );
		expect( $( '#rv-vs-theme-key' ).value ).toBe( '' );
	} );

	it( 'says why a key was refused and keeps what was typed', async () => {
		answer = { success: false, data: 'The key is taken.' };
		type( $( '.rv-vs__addcustom .rv-vs__input' ), 'Height' );
		type( $( '#rv-vs-theme-key' ), 'length' );
		button( 'Add' ).click();
		await flush();

		expect( $( '.rv-vs__notice' ).textContent ).toBe( 'The key is taken.' );
		expect( $( '#rv-vs-theme-key' ).value ).toBe( 'length' );
	} );

	it( 'changes only the keys of custom fields, and stays open on a refusal', async () => {
		button( 'Edit Names' ).click();
		const keys = document.querySelectorAll( '.rv-vs__rename-theme-key' );
		expect( keys ).toHaveLength( 2 );
		expect( keys[ 0 ].getAttribute( 'aria-label' ) ).toBe( 'Lasting key of Length $&' );

		type( keys[ 1 ], 'length' );
		answer = { success: false, data: 'The key is taken.' };
		button( 'Save', $( '.rv-vs__modal' ) ).click();
		await flush();
		expect( $( '.rv-vs__rename-problem' ).textContent ).toBe( 'The key is taken.' );
		expect( keys[ 1 ].value ).toBe( 'length' );
		expect( document.activeElement ).toBe( keys[ 1 ] );

		type( keys[ 1 ], 'Old Key' );
		answer = { success: true, data: { themeKeys: { custom_1: 'length', custom_2: 'old_key' } } };
		button( 'Save', $( '.rv-vs__modal' ) ).click();
		await flush();
		expect( sent().get( 'theme_keys[custom_2]' ) ).toBe( 'Old Key' );
		expect( sent().has( 'theme_keys[custom_1]' ) ).toBe( false );
		expect( $( '.rv-vs__modal' ) ).toBeNull();
		expect( document.querySelectorAll( '.rv-vs__theme-key' )[ 1 ].textContent ).toBe( 'old_key' );
	} );
} );
