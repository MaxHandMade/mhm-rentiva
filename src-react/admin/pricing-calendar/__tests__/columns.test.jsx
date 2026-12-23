import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { addFilter, removeFilter } from '@wordpress/hooks';
import App from '../App';
import { pricingApi } from '../api';
import { answer, config, fair, previewFor, summer, winter } from '../test-fixtures';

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

	const special = ( name, start, end ) => {
		const set = ( label, value ) => fireEvent.change( within( screen.getByRole( 'form' ) ).getByLabelText( label ), { target: { value } } );
		set( 'Name', name );
		set( 'Start', start );
		set( 'End (included)', end );
		set( 'Multiplier', '1.1' );
		return set;
	};
	const addAlphaAndOpenAnother = async () => {
		addFilter( FILTER, 'test', nightsColumn );
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add special period' } ) );
		special( 'Alpha', '2027-05-01', '2027-05-02' )( 'Nights', '5' );
		fireEvent.submit( screen.getByRole( 'form' ) );
		await screen.findByRole( 'row', { name: /Alpha/ } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add special period' } ) );
		await act( () => jest.advanceTimersByTimeAsync( 700 ) );
	};
	const fillBeta = async () => {
		special( 'Beta', '2027-05-10', '2027-05-12' )( 'Nights', '3' );
		await act( () => jest.advanceTimersByTimeAsync( 700 ) );
	};
	const sentLast = async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Save Changes' } ) );
		await screen.findByText( 'Pricing calendar saved.' );
		return pricingApi.save.mock.calls.at( -1 )[ 0 ].extensions;
	};

	test( 'a form open over a save keeps the other periods\' data under their permanent ids', async () => {
		await addAlphaAndOpenAnother();
		const alpha = { ...fair, id: 'p_0000000a', name: 'Alpha', label: 'Alpha', start: '2027-05-01', end: '2027-05-02', multiplier: 1.1 };
		pricingApi.save.mockResolvedValue( answer( { periods: [ winter, summer, fair, alpha ], extensions: { owner: { nights: { p_0000000a: 5 } } } } ) );
		await sentLast();
		await fillBeta();
		fireEvent.submit( screen.getByRole( 'form' ) );
		await screen.findByRole( 'row', { name: /Beta/ } );
		expect( await sentLast() ).toEqual( { owner: { nights: { p_0000000a: 5, tmp_2: 3 } } } );
	} );

	test( 'a period deleted while a form is open does not come back in its data', async () => {
		await addAlphaAndOpenAnother();
		await fillBeta();
		pricingApi.save.mockResolvedValue( answer() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete Alpha' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete' } ) );
		await waitFor( () => expect( screen.queryByRole( 'row', { name: /Alpha/ } ) ).toBeNull() );
		fireEvent.submit( screen.getByRole( 'form' ) );
		await screen.findByRole( 'row', { name: /Beta/ } );
		expect( await sentLast() ).toEqual( { owner: { nights: { tmp_2: 3 } } } );
	} );

	test( 'extension data put back as it was is no change', async () => {
		addFilter( FILTER, 'test', nightsColumn );
		await open( { extensions: { owner: { nights: { [ winter.id ]: 5 } } } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Kış' } ) );
		const isLocked = () => screen.getByRole( 'button', { name: 'Save Changes' } ).getAttribute( 'aria-disabled' ) === 'true';
		const nights = ( value ) => fireEvent.change( screen.getByLabelText( 'Nights' ), { target: { value } } );
		nights( '6' );
		expect( isLocked() ).toBe( false );
		nights( '5' );
		expect( isLocked() ).toBe( true );
		await act( () => jest.advanceTimersByTimeAsync( 700 ) );
	} );

	test( 'malformed columns are left out and logged; the good ones stay', async () => {
		addFilter( FILTER, 'test', ( columns, context ) => [
			null,
			{ key: 'no-edit', header: 'No edit', render: () => 'x' },
			{ header: 'No key', render: () => 'x', edit: () => null },
			...nightsColumn( columns, context ),
		] );
		await open();
		expect( heads( 'Seasons' ) ).toEqual( [ 'Season', 'Dates (every year)', 'Multiplier', 'Effect', 'Nights Extra', 'Actions' ] );
		expect( console ).toHaveErrored();
	} );

	test( 'a filter that throws, or returns no list, costs only its columns', async () => {
		addFilter( FILTER, 'test', () => {
			throw new Error( 'Filter broke.' );
		} );
		await open();
		expect( heads( 'Seasons' ) ).toHaveLength( 5 );
		expect( console ).toHaveErrored();
	} );

	test( 'a cell, a header or a field that throws leaves the screen and the draft alone', async () => {
		addFilter( FILTER, 'test', ( columns, context ) => [
			{
				key: 'bad',
				header: { not: 'a node' },
				render: () => {
					throw new Error( 'Cell broke.' );
				},
				edit: () => ( { not: 'a node' } ),
			},
			...nightsColumn( columns, context ),
		] );
		await open( { extensions: { owner: { nights: { [ winter.id ]: 5 } } } } );
		expect( within( screen.getByRole( 'row', { name: /Kış/ } ) ).getByText( '5' ) ).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Kış' } ) );
		expect( screen.getByLabelText( 'Nights' ).value ).toBe( '5' );
		expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Kış' );
		expect( console ).toHaveErrored();
	} );

	test( 'a field that failed is tried again on the next change', async () => {
		addFilter( FILTER, 'test', ( columns ) => [ ...columns, {
			key: 'picky',
			header: 'Picky',
			render: () => '',
			edit: ( { name } ) => {
				if ( name === 'Bad' ) {
					throw new Error( 'Field broke.' );
				}
				return <input aria-label="Picky" />;
			},
		} ] );
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add season' } ) );
		const name = ( value ) => fireEvent.change( screen.getByLabelText( 'Name' ), { target: { value } } );
		name( 'Bad' );
		expect( screen.queryByLabelText( 'Picky' ) ).toBeNull();
		name( 'Bad' + 'ger' );
		expect( screen.getByLabelText( 'Picky' ) ).toBeTruthy();
		expect( console ).toHaveErrored();
	} );

	test( 'a numeric column is aligned like the other figures, and its note is under the table', async () => {
		addFilter( FILTER, 'test', ( columns, context ) => nightsColumn( columns, context ).map( ( column ) => ( { ...column, numeric: true, note: `Note ${ context.kind }.` } ) ) );
		await open( { extensions: { owner: { nights: { [ winter.id ]: 5 } } } } );
		expect( screen.getByText( /Note range\.$/ ) ).toBeTruthy();
		expect( screen.getByText( /^Past periods .* Note special\.$/ ) ).toBeTruthy();
		const table = within( screen.getByRole( 'table', { name: 'Seasons' } ) );
		expect( table.getByRole( 'columnheader', { name: 'Nights Extra' } ).className ).toBe( 'mhmui-table__num' );
		expect( table.getByText( '5' ).closest( 'td' ).className ).toBe( 'mhmui-table__num' );
		expect( heads( 'Special periods' ) ).toEqual( [ 'Special period', 'Dates', 'Multiplier', 'Nights Extra', 'Status', 'Actions' ] );
	} );

	describe( 'a refused extension value', () => {
		const refuseWith = async ( path, { touch } ) => {
			addFilter( FILTER, 'test', nightsColumn );
			await open();
			fireEvent.click( screen.getByRole( 'button', { name: 'Edit Kış' } ) );
			await act( () => jest.advanceTimersByTimeAsync( 700 ) );
			if ( touch ) {
				fireEvent.change( screen.getByLabelText( 'Nights' ), { target: { value: '9' } } );
			}
			pricingApi.preview.mockRejectedValue( { code: 'x', message: 'Refused.', data: { status: 400, fields: [ { path, message: 'Bad nights.' } ] } } );
			fireEvent.submit( screen.getByRole( 'form' ) );
			await act( () => jest.advanceTimersByTimeAsync( 700 ) );
		};

		test( 'that names this period is shown even when its field was not touched', async () => {
			await refuseWith( `extensions.owner.nights.${ winter.id }`, { touch: false } );
			expect( within( screen.getByRole( 'form' ) ).getByText( 'Bad nights.' ) ).toBeTruthy();
		} );

		test( 'that names another period does not hold this one back', async () => {
			await refuseWith( `extensions.owner.nights.${ summer.id }`, { touch: true } );
			expect( screen.queryByRole( 'form' ) ).toBeNull();
		} );

		test( 'that names no period is shown when extension fields were changed', async () => {
			await refuseWith( 'extensions.owner', { touch: true } );
			expect( within( screen.getByRole( 'form' ) ).getByText( 'Bad nights.' ) ).toBeTruthy();
		} );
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
