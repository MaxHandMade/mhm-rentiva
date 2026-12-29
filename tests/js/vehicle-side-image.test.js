/**
 * @jest-environment jsdom
 */
/**
 * The "Side view" box: choosing, changing and removing the picture keeps the
 * form field, the two states and the keyboard focus together.
 */
describe( 'vehicle side view box', () => {
	let handlers;
	let picked;

	const mount = ( value ) => {
		jest.resetModules();
		jest.useFakeTimers();
		handlers = {};
		const frame = {
			on: ( name, run ) => ( handlers[ name ] = run ),
			open: jest.fn( () => handlers.open() ),
			state: () => ( {
				get: () => ( { reset: jest.fn(), first: () => ( { toJSON: () => picked } ) } ),
			} ),
		};
		window.wp = { media: jest.fn( () => frame ) };
		window.wp.media.attachment = () => ( { fetch: jest.fn() } );
		document.body.innerHTML = `
			<div class="mhm-side-image" data-title="Side view" data-button="Set side view">
				<input type="hidden" name="mhmrentiva_side_image" value="${ value }">
				<p class="mhm-thumbnail-hidden">Not shown</p>
				<div class="mhm-side-image-chosen" ${ value ? '' : 'hidden' }>
					<button type="button" class="mhm-side-image-change"><img src="" alt=""></button>
					<button type="button" class="mhm-side-image-remove"></button>
				</div>
				<p class="mhm-side-image-empty" ${ value ? 'hidden' : '' }><button type="button" class="mhm-side-image-set"></button></p>
			</div>`;
		require( '../../assets/js/admin/vehicle-side-image.js' );
	};
	const el = ( name ) => document.querySelector( `.mhm-side-image${ name }` );
	const field = () => document.querySelector( 'input' ).value;

	afterEach( () => jest.useRealTimers() );

	it( 'puts the chosen picture in the form and shows it', () => {
		mount( '' );
		picked = { id: 42, url: 'full.png', sizes: { medium: { url: 'medium.png' } } };
		el( '-set' ).click();
		handlers.select();
		handlers.close();
		jest.runAllTimers();

		expect( field() ).toBe( '42' );
		expect( el( '-change' ).querySelector( 'img' ).src ).toContain( 'medium.png' );
		expect( el( '-chosen' ).hidden ).toBe( false );
		expect( el( '-empty' ).hidden ).toBe( true );
		expect( document.querySelector( '.mhm-thumbnail-hidden' ) ).toBeNull();
		expect( document.activeElement ).toBe( el( '-change' ) );
	} );

	it( 'uses the full picture when it has no medium size', () => {
		mount( '7' );
		picked = { id: 8, url: 'small.png' };
		el( '-change' ).click();
		handlers.select();

		expect( field() ).toBe( '8' );
		expect( el( '-change' ).querySelector( 'img' ).src ).toContain( 'small.png' );
	} );

	it( 'empties the form and returns the focus when removed', () => {
		mount( '7' );
		el( '-remove' ).click();

		expect( field() ).toBe( '' );
		expect( el( '-chosen' ).hidden ).toBe( true );
		expect( el( '-empty' ).hidden ).toBe( false );
		expect( document.activeElement ).toBe( el( '-set' ) );
	} );
} );
