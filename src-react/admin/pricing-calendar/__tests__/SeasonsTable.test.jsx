import { render, screen, within } from '@testing-library/react';
import SeasonsTable from '../components/SeasonsTable';
import SpecialPeriodsTable from '../components/SpecialPeriodsTable';
import { config, fair, summer, winter } from '../test-fixtures';

const noop = () => {};
const table = ( Component, periods, over = {} ) => render(
	<Component periods={ periods } savedPeriods={ [ winter, summer, fair ] } errors={ [] } columns={ [] } onAdd={ noop } onEdit={ noop } onDelete={ noop } { ...over } />
);

beforeEach( () => {
	window.mhmRentivaPricingCalendar = config;
} );

describe( 'seasons table', () => {
	test( 'stacks on a narrow screen: every value cell names its column', () => {
		const { container } = table( SeasonsTable, [ winter, summer ] );
		expect( container.querySelector( 'table' ).classList.contains( 'mhmui-table--stack' ) ).toBe( true );
		const cells = [ ...container.querySelectorAll( 'tbody tr:first-child td:not(.mhmui-table__actions)' ) ];
		expect( cells.map( ( td ) => td.dataset.label ) ).toEqual( [ 'Dates (every year)', 'Multiplier', 'Effect' ] );
		expect( cells.map( ( td ) => td.textContent ) ).toEqual( [ '1 December → 29 February', '×0.80', '-20%' ] );
	} );

	test( 'shows the label, not the stored name, and names the row in its buttons', () => {
		table( SeasonsTable, [ winter ] );
		expect( screen.getByRole( 'rowheader' ).textContent ).toContain( 'Kış' );
		expect( screen.getByRole( 'button', { name: 'Edit Kış' } ) ).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Delete Kış' } ) ).toBeTruthy();
	} );

	test( 'the note names months without a season, New Year and 29 February', () => {
		const { container } = table( SeasonsTable, [ winter, summer, { ...summer, id: 'p_x', start: '09-01', end: '11-15' } ] );
		const note = container.querySelector( '.mhm-pricing-calendar__table-note' ).textContent;
		expect( note ).toContain( 'March, April and May' );
		expect( note ).toContain( 'Kış passes New Year (1 December → 29 February).' );
		expect( note ).toContain( 'ends on 28 February in other years' );
	} );

	test( 'an unsaved season says so', () => {
		table( SeasonsTable, [ winter, { ...summer, multiplier: 2 } ] );
		expect( within( screen.getByRole( 'row', { name: /High summer/ } ) ).getByText( 'Not saved' ) ).toBeTruthy();
		expect( within( screen.getByRole( 'row', { name: /Kış/ } ) ).queryByText( 'Not saved' ) ).toBeNull();
	} );

	test( 'every message of a refused save is in its row, tied to the edit button', () => {
		const at = ( field, message ) => ( { path: 'x', message, place: `period:${ summer.id }:${ field }` } );
		table( SeasonsTable, [ winter, summer ], { errors: [ at( 'start', 'Overlap 1.' ), at( 'start', 'Overlap 2.' ), at( 'end', 'Bad end.' ), at( 'name', 'Bad row.' ), at( 'multiplier', 'Bad multiplier.' ) ] } );
		const row = screen.getByRole( 'row', { name: /High summer/ } );
		for ( const message of [ 'Overlap 1.', 'Overlap 2.', 'Bad end.', 'Bad row.', 'Bad multiplier.' ] ) {
			expect( within( row ).getByText( message ) ).toBeTruthy();
		}
		const described = within( row ).getByRole( 'button', { name: /^Edit/ } ).getAttribute( 'aria-describedby' ).split( ' ' );
		expect( described.map( ( id ) => document.getElementById( id ).textContent ).join( ' ' ) ).toContain( 'Overlap 2.' );
	} );

	test( 'without seasons there is an invitation, not an empty table', () => {
		table( SeasonsTable, [] );
		expect( screen.queryByRole( 'table' ) ).toBeNull();
		expect( screen.getByText( 'No seasons yet.' ) ).toBeTruthy();
		expect( screen.getAllByRole( 'button', { name: 'Add season' } ) ).toHaveLength( 1 );
	} );
} );

describe( 'special periods table', () => {
	const at = ( id, start, end ) => ( { ...fair, id, name: id, label: id, start, end } );

	test( 'status from the site\'s today, sorted new, coming, past', () => {
		const rows = [
			at( 'old', '2026-10-01', '2026-10-02' ), at( 'later', '2027-05-01', '2027-05-02' ),
			at( 'ends-today', '2026-12-20', '2026-12-23' ), at( 'starts-today', '2026-12-23', '2026-12-24' ), at( 'tmp_1', '2027-09-01', '2027-09-02' ),
		];
		table( SpecialPeriodsTable, rows, { savedPeriods: rows.slice( 0, 4 ) } );
		const shown = screen.getAllByRole( 'row' ).slice( 1 ).map( ( row ) => [
			within( row ).getByRole( 'rowheader' ).textContent, row.querySelector( '.mhmui-status' ).textContent,
		] );
		expect( shown ).toEqual( [
			[ 'tmp_1', 'Not saved' ], [ 'ends-today', 'Running' ], [ 'starts-today', 'Running' ], [ 'later', 'Upcoming' ], [ 'old', 'Past' ],
		] );
	} );

	test( 'dates in the site format', () => {
		table( SpecialPeriodsTable, [ fair ] );
		expect( screen.getByText( '23.04.2027 → 25.04.2027' ) ).toBeTruthy();
	} );
} );
