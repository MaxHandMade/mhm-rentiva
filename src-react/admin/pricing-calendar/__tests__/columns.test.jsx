import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { addFilter, removeFilter } from '@wordpress/hooks';
import App from '../App';
import { pricingApi } from '../api';
import { answer, config, previewFor, winter } from '../test-fixtures';

jest.mock( '@wordpress/components', () => ( { Spinner: () => null } ), { virtual: true } );
jest.mock( '../api', () => ( {
	pricingApi: { get: jest.fn(), save: jest.fn(), preview: jest.fn(), dismissWelcome: jest.fn() },
} ) );

const FILTER = 'mhmRentiva.pricingCalendar.periodColumns';

// What an extension does: one column per table, one field in the form, its
// data under its own key.
const nightsColumn = ( columns, { extensions, setExtensions } ) => {
	const nights = extensions.owner?.nights ?? {};
	return [ ...columns, {
		key: 'nights',
		header: <>Nights <em>Extra</em></>,
		render: ( period ) => nights[ period.id ] ?? '—',
		edit: ( period ) => (
			<input
				type="number"
				aria-label="Nights"
				value={ nights[ period.id ] ?? '' }
				onChange={ ( e ) => setExtensions( 'owner', { ...extensions.owner, nights: { ...nights, [ period.id ]: Number( e.target.value ) } } ) }
			/>
		),
	} ];
};

const heads = ( name ) => within( screen.getByRole( 'table', { name } ) ).getAllByRole( 'columnheader' ).map( ( th ) => th.textContent );

const open = async ( over ) => {
	pricingApi.get.mockResolvedValue( answer( over ) );
	pricingApi.preview.mockImplementation( async ( request ) => previewFor( request ) );
	render( <App /> );
	await screen.findByRole( 'table', { name: 'Seasons' } );
	await screen.findByRole( 'list', { name: 'Months' } );
};

beforeEach( () => {
	// The preview waits 300 ms; a real timer could fire between two tests.
	jest.useFakeTimers();
	jest.clearAllMocks();
	window.mhmRentivaPricingCalendar = config;
	document.body.innerHTML = '<div class="mhm-admin-header-actions"></div>';
} );
afterEach( () => {
	jest.useRealTimers();
	act( () => {
		removeFilter( FILTER, 'test' );
	} );
} );

describe( 'extension columns', () => {
	test( 'without a filter there are only the calendar\'s own columns', async () => {
		await open();
		expect( heads( 'Seasons' ) ).toEqual( [ 'Season', 'Dates (every year)', 'Multiplier', 'Effect', 'Actions' ] );
		expect( heads( 'Special periods' ) ).toEqual( [ 'Special period', 'Dates', 'Multiplier', 'Status', 'Actions' ] );
	} );

	test( 'a filter added after mount rerenders, and so does removing it', async () => {
		await open( { extensions: { owner: { nights: { [ winter.id ]: 5 } } } } );
		act( () => addFilter( FILTER, 'test', nightsColumn ) );

		expect( heads( 'Seasons' ) ).toEqual( [ 'Season', 'Dates (every year)', 'Multiplier', 'Effect', 'Nights Extra', 'Actions' ] );
		expect( heads( 'Special periods' ) ).toContain( 'Nights Extra' );
		const cell = within( screen.getByRole( 'row', { name: /Kış/ } ) ).getByText( '5' ).closest( 'td' );
		expect( cell.dataset.label ).toBe( 'Nights Extra' );

		act( () => {
			removeFilter( FILTER, 'test' );
		} );
		expect( heads( 'Seasons' ) ).toHaveLength( 5 );
	} );

	test( 'the filter is told which kind it is called for', async () => {
		const kinds = new Set();
		addFilter( FILTER, 'test', ( columns, context ) => {
			kinds.add( context.kind );
			expect( Object.keys( context ).sort() ).toEqual( [ 'extensions', 'kind', 'setExtensions' ] );
			return columns;
		} );
		await open();
		expect( [ ...kinds ].sort() ).toEqual( [ 'range', 'special' ] );
	} );

	test( 'the form gives a new period its temporary id; its data enters the draft with it and is sent', async () => {
		addFilter( FILTER, 'test', nightsColumn );
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add season' } ) );
		const form = screen.getByRole( 'form', { name: 'New season' } );
		fireEvent.change( within( form ).getByLabelText( 'Name' ), { target: { value: 'Spring break' } } );
		fireEvent.change( within( form ).getByLabelText( 'Start: day' ), { target: { value: '10' } } );
		fireEvent.change( within( form ).getByLabelText( 'Start: month' ), { target: { value: '03' } } );
		fireEvent.change( within( form ).getByLabelText( 'End (included): day' ), { target: { value: '20' } } );
		fireEvent.change( within( form ).getByLabelText( 'End (included): month' ), { target: { value: '03' } } );
		fireEvent.change( within( form ).getByLabelText( 'Multiplier' ), { target: { value: '1.1' } } );
		fireEvent.change( within( form ).getByLabelText( 'Nights' ), { target: { value: '3' } } );
		fireEvent.submit( form );

		await screen.findByRole( 'row', { name: /Spring break/ } );
		pricingApi.save.mockResolvedValue( answer() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Save Changes' } ) );
		await screen.findByText( 'Pricing calendar saved.' );
		const sent = pricingApi.save.mock.calls[ 0 ][ 0 ];
		expect( sent.periods[ 3 ] ).toEqual( { id: 'tmp_1', kind: 'range', name: 'Spring break', start: '03-10', end: '03-20', multiplier: 1.1 } );
		expect( sent.extensions ).toEqual( { owner: { nights: { tmp_1: 3 } } } );
	} );

	test( 'a cancelled new period leaves no extension data', async () => {
		addFilter( FILTER, 'test', nightsColumn );
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add season' } ) );
		fireEvent.change( screen.getByLabelText( 'Nights' ), { target: { value: '3' } } );
		expect( screen.getByLabelText( 'Nights' ).value ).toBe( '3' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( screen.getByRole( 'button', { name: 'Save Changes' } ).getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );
} );
