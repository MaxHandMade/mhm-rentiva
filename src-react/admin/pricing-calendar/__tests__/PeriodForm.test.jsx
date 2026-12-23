import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import PeriodForm from '../components/PeriodForm';
import { pricingApi } from '../api';
import { answer, config, fair, previewFor, restError, summer, winter } from '../test-fixtures';

jest.mock( '../api', () => ( { pricingApi: { preview: jest.fn() } } ) );

const calendar = ( () => {
	const { revision, notices, ...rest } = answer();
	return rest;
} )();

const setup = async ( over = {} ) => {
	const props = {
		kind: 'special', id: 'tmp_1', isNew: true, draft: calendar, savedPeriods: calendar.periods, errors: [], refusal: null,
		lookup: { date: '2027-08-14', price: 1000 }, onSubmit: jest.fn(), onCancel: jest.fn(), onChecking: jest.fn(), onDirty: jest.fn(), ...over,
	};
	const view = render( <PeriodForm { ...props } /> );
	// The answer to the first request, the calendar without the period.
	await act( async () => {} );
	return { ...view, props };
};
const focused = () => document.body.ownerDocument.activeElement;
const type = ( label, value ) => fireEvent.change( screen.getByLabelText( label ), { target: { value } } );
const fill = ( { name = 'Expo', start = '2027-08-12', end = '2027-08-15', multiplier = '1.4' } = {} ) => {
	type( 'Name', name );
	type( 'Start', start );
	type( 'End (included)', end );
	type( 'Multiplier', multiplier );
};
const submit = () => fireEvent.submit( screen.getByRole( 'form' ) );
const messageOf = ( label ) => {
	const input = screen.getByLabelText( label );
	expect( input.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
	return input.getAttribute( 'aria-describedby' ).split( ' ' ).map( ( id ) => document.getElementById( id ).textContent ).join( ' ' );
};

beforeEach( () => {
	// The preview waits 300 ms; a real timer could fire between two tests.
	jest.useFakeTimers();
	jest.clearAllMocks();
	window.mhmRentivaPricingCalendar = config;
	pricingApi.preview.mockImplementation( async ( request ) => previewFor( request ) );
} );
afterEach( () => jest.useRealTimers() );

describe( 'period form', () => {
	test( 'opens with focus on the name and nothing filled in', async () => {
		await setup();
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
		expect( screen.getByLabelText( 'Multiplier' ).value ).toBe( '' );
	} );

	test( 'end before start is refused at once, without asking the server', async () => {
		const { props } = await setup( { draft: { ...calendar, periods: [] } } );
		pricingApi.preview.mockClear();
		fill( { start: '2027-08-15', end: '2027-08-12' } );
		submit();
		expect( pricingApi.preview ).not.toHaveBeenCalled();
		expect( messageOf( 'End (included)' ) ).toContain( 'The end date cannot be before the start date.' );
		expect( focused() ).toBe( screen.getByLabelText( 'End (included)' ) );
		expect( props.onSubmit ).not.toHaveBeenCalled();
	} );

	test( 'the server\'s errors for this period appear at their fields and it does not enter the draft', async () => {
		const { props } = await setup();
		pricingApi.preview.mockRejectedValue( restError( 400, 'mhmrentiva_invalid_calendar', 'Some fields need your attention.', [
			{ path: 'periods.3.start', message: 'Overlaps A.' },
			{ path: 'periods.3.start', message: 'Overlaps B.' },
			{ path: 'periods.3.multiplier', message: 'Enter a multiplier.' },
		] ) );
		fill();
		submit();
		await waitFor( () => expect( messageOf( 'Start' ) ).toContain( 'Overlaps A.' ) );
		expect( messageOf( 'Start' ) ).toContain( 'Overlaps B.' );
		expect( messageOf( 'Multiplier' ) ).toContain( 'Enter a multiplier.' );
		expect( focused() ).toBe( screen.getByLabelText( 'Start' ) );
		expect( props.onSubmit ).not.toHaveBeenCalled();

		type( 'Start', '2027-09-01' );
		expect( screen.getByLabelText( 'Start' ).getAttribute( 'aria-invalid' ) ).toBeNull();
	} );

	test( 'an accepted period is handed over with the values typed', async () => {
		const { props } = await setup();
		fill();
		submit();
		await waitFor( () => expect( props.onSubmit ).toHaveBeenCalled() );
		expect( props.onSubmit.mock.calls[ 0 ] ).toEqual( [
			{ id: 'tmp_1', kind: 'special', name: 'Expo', label: 'Expo', start: '2027-08-12', end: '2027-08-15', multiplier: 1.4 }, {},
		] );
	} );

	test( 'errors elsewhere in the draft do not keep the period out', async () => {
		const { props } = await setup();
		pricingApi.preview.mockRejectedValue( restError( 400, 'x', 'x', [ { path: 'base_multiplier', message: 'Bad base.' } ] ) );
		fill();
		submit();
		await waitFor( () => expect( props.onSubmit ).toHaveBeenCalled() );
	} );

	test( 'an error of the whole list, and a failed request, are told and keep it out', async () => {
		const { props } = await setup();
		pricingApi.preview.mockRejectedValue( restError( 400, 'x', 'x', [ { path: 'periods', message: 'At most 200 periods.' } ] ) );
		fill();
		submit();
		await screen.findByText( 'At most 200 periods.' );
		pricingApi.preview.mockRejectedValue( restError( 500, 'x', 'The calendar cannot be read.' ) );
		submit();
		await screen.findByText( 'The calendar cannot be read.' );
		expect( screen.queryByText( 'At most 200 periods.' ) ).toBeNull();
		expect( props.onSubmit ).not.toHaveBeenCalled();
	} );

	test( 'a refused save replaces the form\'s messages only when it has some for this period', async () => {
		const { props, rerender } = await setup();
		fill( { start: '2027-08-15', end: '2027-08-12' } );
		submit();
		const refuse = ( refusal ) => rerender( <PeriodForm { ...props } errors={ refusal } refusal={ refusal } /> );
		// A conflict or a lost connection, another field, another period.
		refuse( [] );
		expect( messageOf( 'End (included)' ) ).toContain( 'The end date cannot be before the start date.' );
		refuse( [
			{ path: 'base_multiplier', place: 'base_multiplier', message: 'Bad base.' },
			{ path: 'periods.0.end', place: 'period:p_00000001:end', message: 'Bad winter.' },
		] );
		expect( messageOf( 'End (included)' ) ).toContain( 'The end date cannot be before the start date.' );

		refuse( [ { path: 'periods.3.start', place: 'period:tmp_1:start', message: 'Overlaps A.' } ] );
		expect( messageOf( 'Start' ) ).toContain( 'Overlaps A.' );
		expect( screen.getByLabelText( 'End (included)' ).getAttribute( 'aria-invalid' ) ).toBeNull();
	} );

	test( 'a built-in season shows its label and sends its name back when it is not renamed', async () => {
		const { props } = await setup( { kind: 'range', id: winter.id, isNew: false } );
		expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Kış' );
		expect( screen.getByLabelText( 'End (included): month' ).value ).toBe( '02' );
		type( 'Multiplier', '0.75' );
		submit();
		await waitFor( () => expect( props.onSubmit ).toHaveBeenCalled() );
		expect( props.onSubmit.mock.calls[ 0 ][ 0 ] ).toEqual( { ...winter, multiplier: 0.75 } );
	} );

	test( 'season dates are day and month selects that know 29 February', async () => {
		await setup( { kind: 'range', id: 'tmp_1' } );
		type( 'Start: day', '31' );
		type( 'Start: month', '02' );
		const days = within( screen.getByLabelText( 'Start: day' ) ).getAllByRole( 'option' ).map( ( o ) => o.value );
		expect( days ).toContain( '29' );
		expect( days ).not.toContain( '30' );
		expect( screen.getByLabelText( 'Start: day' ).value ).toBe( '29' );
	} );

	test( 'the notice is built from the preview answers and is absent without a valid one', async () => {
		pricingApi.preview.mockImplementation( async ( request ) => {
			const reply = previewFor( request );
			if ( reply.lookup ) {
				reply.lookup.draft.total = 1680;
			}
			return reply;
		} );
		const { container } = await setup();
		const info = () => container.querySelector( '.mhmui-notice--info' )?.textContent;
		expect( info() ).toBeUndefined();
		fill();
		await waitFor( () => expect( info() ).toContain( 'These 4 days are in the season High summer.' ) );
		expect( info() ).toContain( '×1.40 applies instead of ×1.30' );
		expect( info() ).toContain( 'Saturday, 14 August 2027' );
		expect( info() ).toContain( '1.680,00\u00a0₺ instead of 1.560,00\u00a0₺' );

		pricingApi.preview.mockRejectedValue( restError( 400, 'x', 'x', [ { path: 'periods.3.start', message: 'Overlap.' } ] ) );
		type( 'Start', '2027-04-24' );
		await waitFor( () => expect( info() ).toBeUndefined() );
		// Typing alone never shows an error.
		expect( screen.queryByText( 'Overlap.' ) ).toBeNull();
	} );

	test( 'the notice never mixes an old answer with new input', async () => {
		const { container, props, rerender } = await setup();
		const info = () => container.querySelector( '.mhmui-notice--info' )?.textContent;
		fill();
		await waitFor( () => expect( info() ).toContain( '1.000,00\u00a0₺ per day' ) );
		type( 'Multiplier', '3' );
		expect( info() ).toBeUndefined();
		await waitFor( () => expect( info() ).toContain( '×3.00' ) );
		rerender( <PeriodForm { ...props } lookup={ { date: '2027-08-14', price: 2000 } } /> );
		expect( info() ).toBeUndefined();
		await waitFor( () => expect( info() ).toContain( '2.000,00\u00a0₺ per day' ) );
	} );

	test( 'the button says that the period is being checked', async () => {
		let reply;
		const { props } = await setup();
		fill();
		pricingApi.preview.mockImplementation( () => new Promise( ( resolve ) => ( reply = resolve ) ) );
		submit();
		expect( screen.getByRole( 'button', { name: 'Checking…' } ).getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		await act( async () => reply( {} ) );
		expect( props.onSubmit ).toHaveBeenCalled();
	} );

	test( 'with the switch off the notice says that nothing changes yet', async () => {
		const { container } = await setup( { draft: { ...calendar, enabled: false } } );
		fill();
		await waitFor( () => expect( container.querySelector( '.mhmui-notice--info' )?.textContent ).toContain( 'switched off' ) );
	} );

	test( 'an answer that comes after the form is gone is ignored', async () => {
		let reply;
		const { props, unmount } = await setup();
		fill();
		pricingApi.preview.mockImplementation( () => new Promise( ( resolve ) => ( reply = resolve ) ) );
		submit();
		unmount();
		await act( async () => reply( {} ) );
		expect( props.onSubmit ).not.toHaveBeenCalled();
	} );

	test( 'an edited period keeps out of its own way', async () => {
		await setup( { id: fair.id, isNew: false } );
		await waitFor( () => expect( pricingApi.preview ).toHaveBeenCalledTimes( 2 ) );
		const ids = pricingApi.preview.mock.calls.map( ( [ request ] ) => request.draft.periods.map( ( p ) => p.id ) );
		expect( ids ).toContainEqual( [ winter.id, summer.id ] );
		expect( ids ).toContainEqual( [ winter.id, summer.id, fair.id ] );
	} );
} );
