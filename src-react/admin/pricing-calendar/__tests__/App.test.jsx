import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import App from '../App';
import { pricingApi } from '../api';
import { answer, config, fair, previewFor, restError, summer, winter } from '../test-fixtures';

jest.mock( '@wordpress/components', () => ( { Spinner: () => null } ), { virtual: true } );
jest.mock( '../api', () => ( {
	pricingApi: { get: jest.fn(), save: jest.fn(), preview: jest.fn(), dismissWelcome: jest.fn() },
} ) );

const open = async ( over ) => {
	pricingApi.get.mockResolvedValue( answer( over ) );
	const view = render( <App /> );
	await screen.findByRole( 'list', { name: 'Months' } );
	return view;
};
const saveButton = () => screen.getByRole( 'button', { name: /Save Changes|Saving…/ } );
const isLocked = () => saveButton().getAttribute( 'aria-disabled' ) === 'true';
const focused = () => document.body.ownerDocument.activeElement;
const type = ( label, value ) => fireEvent.change( screen.getByLabelText( label ), { target: { value } } );
const row = ( name ) => screen.getByRole( 'row', { name } );
const settle = ( ms = 350 ) => act( () => jest.advanceTimersByTimeAsync( ms ) );
const leave = () => {
	const event = new Event( 'beforeunload', { cancelable: true } );
	window.dispatchEvent( event );
	return event.defaultPrevented;
};

beforeEach( () => {
	// The preview waits 300 ms; a real timer could fire between two tests.
	jest.useFakeTimers();
	jest.clearAllMocks();
	window.mhmRentivaPricingCalendar = config;
	document.body.innerHTML = '<div class="mhm-admin-header-actions"><a href="#docs">Documentation</a></div>';
	pricingApi.preview.mockImplementation( async ( request ) => previewFor( request ) );
} );
afterEach( () => jest.useRealTimers() );

describe( 'loading', () => {
	test( 'a failed load shows the server\'s message and can be tried again', async () => {
		pricingApi.get.mockRejectedValueOnce( restError( 500, 'mhmrentiva_calendar_unavailable', 'The calendar cannot be read.' ) );
		render( <App /> );
		expect( screen.getByText( 'Loading the pricing calendar…' ) ).toBeTruthy();
		await screen.findByText( 'The calendar cannot be read.' );
		pricingApi.get.mockResolvedValue( answer() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		await screen.findByRole( 'table', { name: 'Seasons' } );
	} );

	test( 'the save button joins the page header; there is no second H1', async () => {
		await open();
		expect( saveButton().closest( '.mhm-admin-header-actions' ) ).not.toBeNull();
		expect( document.querySelector( 'h1' ) ).toBeNull();
	} );
} );

describe( 'saving', () => {
	test( 'locked until something changes; leaving is guarded only while dirty', async () => {
		await open();
		expect( isLocked() ).toBe( true );
		expect( leave() ).toBe( false );
		type( 'Base price multiplier', '1.15' );
		expect( isLocked() ).toBe( false );
		expect( leave() ).toBe( true );
		type( 'Base price multiplier', '1.00' );
		expect( isLocked() ).toBe( true );
		expect( leave() ).toBe( false );
	} );

	test( 'sends once, untouched values as they came, and takes over the answer', async () => {
		await open();
		type( 'Friday', '1.1' );
		let reply;
		pricingApi.save.mockImplementation( () => new Promise( ( resolve ) => ( reply = resolve ) ) );
		fireEvent.click( saveButton() );
		fireEvent.click( saveButton() );
		expect( pricingApi.save ).toHaveBeenCalledTimes( 1 );
		expect( saveButton().textContent ).toBe( 'Saving…' );
		const { label, ...storedWinter } = winter;
		expect( label ).toBe( 'Kış' );
		expect( pricingApi.save.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
			revision: 'a'.repeat( 32 ), weekdays: { 5: 1.1, 6: 1.2 },
		} );
		expect( pricingApi.save.mock.calls[ 0 ][ 0 ].periods[ 0 ] ).toEqual( storedWinter );

		const live = document.querySelector( '[aria-live="polite"]' );
		await act( async () => reply( answer( { weekdays: { 1: 1, 2: 1, 3: 1, 4: 1, 5: 1.1, 6: 1.2, 7: 1.2 } } ) ) );
		expect( within( live ).getByText( 'Pricing calendar saved.' ) ).toBeTruthy();
		expect( isLocked() ).toBe( true );
	} );

	test( 'an emptied field is sent as empty and its error is shown at the field', async () => {
		await open();
		type( 'Saturday', '' );
		pricingApi.save.mockRejectedValue( restError( 400, 'mhmrentiva_invalid_calendar', 'Some fields need your attention.', [
			{ path: 'weekdays.6', message: 'Enter a multiplier between 0.1 and 100.' },
			{ path: 'base_multiplier', message: 'Bad base.' },
			{ path: 'periods.1.start', message: 'Overlap 1.' },
			{ path: 'periods.1.start', message: 'Overlap 2.' },
			{ path: 'extensions.owner.nights', message: 'Bad nights.' },
		] ) );
		fireEvent.click( saveButton() );
		const notice = ( await screen.findByText( 'Some fields need your attention.' ) ).closest( '.mhmui-notice' );
		expect( pricingApi.save.mock.calls[ 0 ][ 0 ].weekdays[ 6 ] ).toBeNull();

		const saturday = screen.getByLabelText( 'Saturday' );
		expect( saturday.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( document.getElementById( saturday.getAttribute( 'aria-describedby' ).split( ' ' ).pop() ).textContent ).toBe( 'Enter a multiplier between 0.1 and 100.' );
		expect( screen.getByText( 'Bad base.' ) ).toBeTruthy();
		expect( within( row( /High summer/ ) ).getByText( 'Overlap 1.' ) ).toBeTruthy();
		expect( within( row( /High summer/ ) ).getByText( 'Overlap 2.' ) ).toBeTruthy();
		// It has no field of its own on this screen.
		expect( within( notice ).getByText( 'Bad nights.' ) ).toBeTruthy();
		expect( within( notice ).queryByText( 'Bad base.' ) ).toBeNull();
	} );

	test( 'while a form takes the place of the side cards, their errors are in the notice', async () => {
		await open();
		type( 'Saturday', '' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit High summer' } ) );
		pricingApi.save.mockRejectedValue( restError( 400, 'x', 'Some fields need your attention.', [
			{ path: 'weekdays.6', message: 'Bad Saturday.' }, { path: 'periods.1.multiplier', message: 'Bad summer.' },
		] ) );
		fireEvent.click( saveButton() );
		const notice = ( await screen.findByText( 'Some fields need your attention.' ) ).closest( '.mhmui-notice' );
		expect( notice.textContent ).toContain( 'Saturday: Bad Saturday.' );
		// The open form and the row both carry the period's error.
		expect( screen.getAllByText( 'Bad summer.' ) ).toHaveLength( 2 );
	} );

	test( 'a conflict offers to reload, asks first, and then shows the other calendar', async () => {
		await open();
		type( 'Friday', '1.1' );
		pricingApi.save.mockRejectedValue( restError( 409, 'mhmrentiva_calendar_conflict', 'Someone else saved the calendar.' ) );
		fireEvent.click( saveButton() );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Reload' } ) );
		expect( pricingApi.get ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByLabelText( 'Friday' ).value ).toBe( '1.1' );

		pricingApi.get.mockResolvedValue( answer( { weekdays: { 1: 1, 2: 1, 3: 1, 4: 1, 5: 1.3, 6: 1, 7: 1 } } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Discard and reload' } ) );
		await waitFor( () => expect( screen.getByLabelText( 'Friday' ).value ).toBe( '1.30' ) );
		expect( screen.queryByText( 'Someone else saved the calendar.' ) ).toBeNull();
		expect( focused() ).not.toBe( document.body );
	} );

	test( 'a reload that fails keeps the draft and can be tried again', async () => {
		await open();
		type( 'Friday', '1.1' );
		pricingApi.save.mockRejectedValue( restError( 409, 'mhmrentiva_calendar_conflict', 'Someone else saved the calendar.' ) );
		fireEvent.click( saveButton() );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Reload' } ) );
		pricingApi.get.mockRejectedValue( restError( 500, 'x', 'The calendar cannot be read.' ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Discard and reload' } ) );
		await screen.findByText( 'The calendar cannot be read.' );
		expect( screen.getByLabelText( 'Friday' ).value ).toBe( '1.1' );
		expect( focused() ).toBe( screen.getByRole( 'button', { name: 'Reload' } ) );
	} );

	test( 'the success notice can be dismissed; the focus stays on the page', async () => {
		await open();
		type( 'Friday', '1.1' );
		pricingApi.save.mockResolvedValue( answer() );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Pricing calendar saved.' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss this notice' } ) );
		expect( screen.queryByText( 'Pricing calendar saved.' ) ).toBeNull();
		expect( focused() ).toBe( screen.getByRole( 'checkbox' ) );
	} );

	test( 'errors stay until an answer accepts this draft, not an earlier one', async () => {
		await open();
		const replies = [];
		pricingApi.preview.mockImplementation( ( request ) => new Promise( ( resolve ) => replies.push( () => resolve( previewFor( request ) ) ) ) );
		type( 'Friday', '1.1' );
		await settle();
		type( 'Friday', '900' );
		pricingApi.save.mockRejectedValue( restError( 400, 'x', 'Some fields need your attention.', [ { path: 'weekdays.5', message: 'Too high.' } ] ) );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Too high.' );
		await act( async () => replies[ 0 ]() );
		expect( screen.getByText( 'Too high.' ) ).toBeTruthy();

		type( 'Friday', '1.2' );
		await settle();
		await act( async () => replies[ replies.length - 1 ]() );
		expect( screen.queryByText( 'Some fields need your attention.' ) ).toBeNull();
	} );

	test.each( [ 500, 503 ] )( 'a %d keeps the draft and shows the server\'s message', async ( status ) => {
		await open();
		type( 'Friday', '1.1' );
		pricingApi.save.mockRejectedValue( restError( status, 'x', 'Finish the plugin update first.' ) );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Finish the plugin update first.' );
		expect( screen.getByLabelText( 'Friday' ).value ).toBe( '1.1' );
		expect( isLocked() ).toBe( false );
	} );
} );

describe( 'periods', () => {
	const addExpo = async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Add special period' } ) );
		const form = screen.getByRole( 'form', { name: 'New special period' } );
		const set = ( label, value ) => fireEvent.change( within( form ).getByLabelText( label ), { target: { value } } );
		set( 'Name', 'Expo' );
		set( 'Start', '2027-08-12' );
		set( 'End (included)', '2027-08-15' );
		set( 'Multiplier', '1.4' );
		fireEvent.submit( form );
		return screen.findByRole( 'row', { name: /Expo/ } );
	};

	test( 'a new period waits in the table as not saved; the strip marks it; focus is back at the opener', async () => {
		const { container } = await open();
		expect( within( await addExpo() ).getByText( 'Not saved' ) ).toBeTruthy();
		expect( pricingApi.save ).not.toHaveBeenCalled();
		expect( focused() ).toBe( screen.getByRole( 'button', { name: 'Add special period' } ) );
		await waitFor( () => expect( container.querySelectorAll( '.mhm-pricing-calendar__segment.is-unsaved' ) ).toHaveLength( 1 ) );
		expect( screen.getByText( 'Change that is not saved' ) ).toBeTruthy();
	} );

	test( 'cancel returns to the opener and leaves nothing', async () => {
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		expect( screen.queryByLabelText( 'Base price multiplier' ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( focused() ).toBe( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		expect( screen.getByLabelText( 'Base price multiplier' ) ).toBeTruthy();
		expect( isLocked() ).toBe( true );
	} );

	test( 'a form left open over a save goes on with the permanent id', async () => {
		await open();
		await addExpo();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Expo' } ) );
		const expo = { ...fair, id: 'p_00000009', name: 'Expo', label: 'Expo', start: '2027-08-12', end: '2027-08-15', multiplier: 1.4 };
		pricingApi.save.mockResolvedValue( answer( { periods: [ winter, summer, fair, expo ] } ) );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Pricing calendar saved.' );
		type( 'Multiplier', '1.6' );
		fireEvent.submit( screen.getByRole( 'form' ) );
		await waitFor( () => expect( within( row( /Expo/ ) ).getByText( '×1.60' ) ).toBeTruthy() );
		expect( screen.getAllByRole( 'row', { name: /Expo/ } ) ).toHaveLength( 1 );
	} );

	const FORM_OVER = 'Your changes in the open form will be lost.';

	test( 'edit on the row whose form is open only moves the focus there; a running check goes on', async () => {
		await open();
		const editFair = () => fireEvent.click( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		editFair();
		type( 'Multiplier', '1.6' );
		let reply;
		pricingApi.preview.mockImplementation( () => new Promise( ( resolve ) => ( reply = resolve ) ) );
		fireEvent.submit( screen.getByRole( 'form' ) );
		editFair();
		expect( isLocked() ).toBe( true );
		expect( screen.getByLabelText( 'Multiplier' ).value ).toBe( '1.6' );
		await act( async () => reply( {} ) );
		expect( within( row( /Trade fair/ ) ).getByText( '×1.60' ) ).toBeTruthy();

		editFair();
		screen.getByRole( 'button', { name: 'Edit Trade fair' } ).focus();
		editFair();
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
	} );

	test( 'the add button keeps what is typed in the open new form', async () => {
		await open();
		const add = () => fireEvent.click( within( screen.getByRole( 'table', { name: 'Seasons' } ).closest( '.mhmui-widget' ) ).getByRole( 'button', { name: 'Add season' } ) );
		add();
		type( 'Name', 'Autumn' );
		add();
		expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Autumn' );
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
		await settle( 0 );
	} );

	test( 'another row asks before typed changes are dropped, and only then', async () => {
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit High summer' } ) );
		expect( screen.getByLabelText( 'Name' ).value ).toBe( 'High summer' );

		type( 'Name', 'Hot summer' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		expect( screen.getByText( FORM_OVER ) ).toBeTruthy();
		fireEvent.click( within( row( /Trade fair/ ) ).getByRole( 'button', { name: 'Cancel' } ) );
		expect( screen.getByLabelText( 'Name' ).value ).toBe( 'Hot summer' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Add special period' } ) );
		await act( async () => fireEvent.click( screen.getByRole( 'button', { name: 'Discard and open' } ) ) );
		expect( screen.getByRole( 'form', { name: 'New special period' } ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Name' ).value ).toBe( '' );
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
		expect( isLocked() ).toBe( true );
	} );

	test( 'a save error cleared in the form does not come back when another field changes', async () => {
		await open();
		type( 'Friday', '1.1' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit High summer' } ) );
		pricingApi.save.mockRejectedValue( restError( 400, 'x', 'Some fields need your attention.', [ { path: 'periods.1.multiplier', message: 'Bad summer.' }, { path: 'enabled', message: 'Bad switch.' } ] ) );
		fireEvent.click( saveButton() );
		await waitFor( () => expect( screen.getByLabelText( 'Multiplier' ).getAttribute( 'aria-invalid' ) ).toBe( 'true' ) );
		type( 'Multiplier', '1.2' );
		expect( screen.getByLabelText( 'Multiplier' ).getAttribute( 'aria-invalid' ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'checkbox' ) );
		expect( screen.getByLabelText( 'Multiplier' ).getAttribute( 'aria-invalid' ) ).toBeNull();
	} );

	test( 'delete asks first; focus goes to a neighbour, then to the add button', async () => {
		await open();
		const remove = ( name ) => {
			fireEvent.click( screen.getByRole( 'button', { name: `Delete ${ name }` } ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Delete' } ) );
		};
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete Kış' } ) );
		expect( screen.getByText( 'Delete this season? These dates go back to the price without a rule.' ) ).toBeTruthy();
		fireEvent.click( within( row( /Kış/ ) ).getByRole( 'button', { name: 'Cancel' } ) );
		expect( row( /Kış/ ) ).toBeTruthy();

		remove( 'Kış' );
		await waitFor( () => expect( focused() ).toBe( screen.getByRole( 'button', { name: 'Edit High summer' } ) ) );
		expect( isLocked() ).toBe( false );
		remove( 'High summer' );
		await waitFor( () => expect( focused() ).toBe( screen.getByRole( 'button', { name: 'Add season' } ) ) );
	} );

	test( 'deleting the period in the form closes the form', async () => {
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit Trade fair' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete Trade fair' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete' } ) );
		await waitFor( () => expect( screen.queryByRole( 'form' ) ).toBeNull() );
		expect( screen.getByText( 'No special periods yet.' ) ).toBeTruthy();
	} );
} );

describe( 'input in the open form that is not in the calendar yet', () => {
	const BLOCKED = 'Apply or cancel the changes in this form first, then save.';
	const editSummer = async () => {
		await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit High summer' } ) );
		type( 'Multiplier', '1.5' );
		await settle( 700 );
	};

	test( 'leaving is guarded until it is gone', async () => {
		await editSummer();
		expect( leave() ).toBe( true );
		type( 'Multiplier', '1.3' );
		expect( leave() ).toBe( false );
		type( 'Multiplier', '1.5' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( leave() ).toBe( false );
	} );

	test( 'saving sends nothing, says why in the form and goes there', async () => {
		await editSummer();
		const form = screen.getByRole( 'form' );
		const widget = form.closest( '.mhmui-widget' );
		form.getBoundingClientRect = () => ( { top: 5000 } );
		widget.scrollIntoView = jest.fn();

		// The calendar itself has no change yet.
		expect( isLocked() ).toBe( false );
		saveButton().focus();
		fireEvent.click( saveButton() );
		expect( within( form ).getByText( BLOCKED ).closest( '[aria-live="polite"]' ) ).not.toBeNull();
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
		expect( focused().getAttribute( 'aria-describedby' ).split( ' ' ).map( ( id ) => document.getElementById( id ).textContent ) ).toContain( BLOCKED );
		expect( widget.scrollIntoView ).toHaveBeenCalledTimes( 1 );

		// Nor with a change beside the form; pressing again goes there again.
		fireEvent.click( screen.getByRole( 'checkbox' ) );
		saveButton().focus();
		fireEvent.click( saveButton() );
		expect( focused() ).toBe( screen.getByLabelText( 'Name' ) );
		expect( screen.getAllByText( BLOCKED ) ).toHaveLength( 1 );
		expect( pricingApi.save ).not.toHaveBeenCalled();
		await settle();
	} );

	test( 'applied, it is saved', async () => {
		await editSummer();
		fireEvent.click( saveButton() );
		fireEvent.submit( screen.getByRole( 'form' ) );
		await waitFor( () => expect( screen.queryByRole( 'form' ) ).toBeNull() );
		expect( screen.queryByText( BLOCKED ) ).toBeNull();
		pricingApi.save.mockResolvedValue( answer() );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Pricing calendar saved.' );
		expect( pricingApi.save.mock.calls[ 0 ][ 0 ].periods[ 1 ].multiplier ).toBe( 1.5 );
	} );

	test( 'cancelled, the rest is saved without it', async () => {
		await editSummer();
		fireEvent.click( screen.getByRole( 'checkbox' ) );
		fireEvent.click( saveButton() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( screen.queryByText( BLOCKED ) ).toBeNull();
		pricingApi.save.mockResolvedValue( answer( { enabled: false } ) );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Pricing calendar saved.' );
		const [ sent ] = pricingApi.save.mock.calls[ 0 ];
		expect( [ sent.enabled, sent.periods[ 1 ].multiplier ] ).toEqual( [ false, 1.3 ] );
	} );

	test( 'the message goes with the input and does not come back by itself', async () => {
		await editSummer();
		fireEvent.click( saveButton() );
		type( 'Multiplier', '1.3' );
		expect( screen.queryByText( BLOCKED ) ).toBeNull();
		expect( isLocked() ).toBe( true );
		type( 'Multiplier', '1.4' );
		expect( screen.queryByText( BLOCKED ) ).toBeNull();
		await settle();
	} );

	test( 'the success message of an earlier save does not answer a stopped one', async () => {
		await open();
		type( 'Friday', '1.1' );
		pricingApi.save.mockResolvedValue( answer() );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Pricing calendar saved.' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit High summer' } ) );
		type( 'Multiplier', '1.5' );
		fireEvent.click( saveButton() );
		expect( screen.queryByText( 'Pricing calendar saved.' ) ).toBeNull();
		await settle();
	} );
} );

describe( 'multipliers out of range', () => {
	const RANGE = 'Enter a multiplier between 0.1 and 100.';
	const leaveField = ( label, value ) => {
		fireEvent.focus( screen.getByLabelText( label ) );
		type( label, value );
		fireEvent.blur( screen.getByLabelText( label ) );
	};

	test.each( [ 'Base price multiplier', 'Friday' ] )( '%s is marked once it is left, and cleared when corrected', async ( label ) => {
		await open();
		const field = screen.getByLabelText( label );
		fireEvent.focus( field );
		type( label, '' );
		expect( field.getAttribute( 'aria-invalid' ) ).toBeNull();
		type( label, '500' );
		fireEvent.blur( field );
		expect( field.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( field.getAttribute( 'aria-describedby' ).split( ' ' ).map( ( id ) => document.getElementById( id ).textContent ) ).toContain( RANGE );
		type( label, '100' );
		expect( field.getAttribute( 'aria-invalid' ) ).toBeNull();
		leaveField( label, '' );
		expect( screen.getByText( RANGE ) ).toBeTruthy();
	} );

	test( 'a stored value out of range is accepted as the server accepts it', async () => {
		await open( { base_multiplier: 0.05 } );
		leaveField( 'Base price multiplier', '0.05' );
		expect( screen.queryByText( RANGE ) ).toBeNull();
	} );

	test( 'the server\'s message is not repeated', async () => {
		await open();
		leaveField( 'Friday', '500' );
		pricingApi.save.mockRejectedValue( restError( 400, 'x', 'Some fields need your attention.', [ { path: 'weekdays.5', message: RANGE } ] ) );
		fireEvent.click( saveButton() );
		await screen.findByText( 'Some fields need your attention.' );
		expect( screen.getAllByText( RANGE ) ).toHaveLength( 1 );
	} );
} );

describe( 'preview', () => {
	test( 'says that it is loading until the first answer', async () => {
		pricingApi.get.mockResolvedValue( answer() );
		let reply;
		pricingApi.preview.mockImplementation( ( request ) => new Promise( ( resolve ) => ( reply = () => resolve( previewFor( request ) ) ) ) );
		render( <App /> );
		await screen.findByRole( 'table', { name: 'Seasons' } );
		expect( screen.getByText( 'Loading…' ) ).toBeTruthy();
		await act( async () => reply() );
		expect( screen.queryByText( 'Loading…' ) ).toBeNull();
	} );

	test( 'the title carries the real months and each month a text alternative', async () => {
		await open();
		expect( screen.getByRole( 'heading', { name: /Preview: December 2026 – November 2027/ } ) ).toBeTruthy();
		expect( screen.getByRole( 'img', { name: 'April 2027: 1–22: No rule ×1.00; 23–25: Trade fair ×1.25, special period; 26–30: No rule ×1.00' } ) ).toBeTruthy();
	} );

	test( 'typing is one request; an emptied field sends none and keeps the strip', async () => {
		const { container } = await open();
		await settle();
		pricingApi.preview.mockClear();
		fireEvent.focus( screen.getByLabelText( 'Friday' ) );
		type( 'Friday', '1.' );
		type( 'Friday', '1.1' );
		await settle();
		expect( pricingApi.preview ).toHaveBeenCalledTimes( 1 );
		expect( pricingApi.preview.mock.calls[ 0 ][ 0 ].draft.weekdays[ 5 ] ).toBe( 1.1 );
		type( 'Friday', '' );
		await settle();
		expect( pricingApi.preview ).toHaveBeenCalledTimes( 1 );
		expect( container.querySelectorAll( '.mhm-pricing-calendar__month' ) ).toHaveLength( 12 );
		expect( screen.getByLabelText( 'Friday' ).getAttribute( 'aria-invalid' ) ).toBeNull();
	} );

	test( 'a refused draft keeps the strip and shows no error; a server failure is told', async () => {
		const { container } = await open();
		pricingApi.preview.mockRejectedValue( restError( 400, 'x', 'Some fields need your attention.', [ { path: 'weekdays.5', message: 'Bad.' } ] ) );
		type( 'Friday', '0.01' );
		await settle();
		expect( container.querySelectorAll( '.mhm-pricing-calendar__month' ) ).toHaveLength( 12 );
		expect( screen.queryByText( 'Bad.' ) ).toBeNull();
		pricingApi.preview.mockRejectedValue( restError( 500, 'x', 'The calendar cannot be read.' ) );
		type( 'Friday', '1.3' );
		expect( await screen.findByText( 'The calendar cannot be read.' ) ).toBeTruthy();
	} );

	test( 'only the latest answer counts', async () => {
		await open();
		const replies = [];
		pricingApi.preview.mockImplementation( ( request ) => new Promise( ( resolve ) => replies.push( () => resolve( previewFor( request ) ) ) ) );
		const lookUp = async ( date ) => {
			type( 'Look up a day', date );
			await settle();
		};
		await lookUp( '2027-08-14' );
		await lookUp( '2027-09-01' );
		await act( async () => replies[ 1 ]() );
		await act( async () => replies[ 0 ]() );
		expect( screen.getByText( '1 September 2027, Saturday:' ) ).toBeTruthy();
	} );

	test( 'look up a day: the sentence, and what is stored when it differs', async () => {
		await open();
		type( 'Look up a day', '2027-08-14' );
		const sentence = () => document.querySelector( '.mhm-pricing-calendar__lookup-answer' ).textContent;
		await waitFor( () => expect( sentence() ).toContain( '14 August 2027' ) );
		expect( sentence() ).toBe( '14 August 2027, Saturday: 1.000,00\u00a0₺ × High summer 1.30 × Saturday 1.20 = 1.560,00\u00a0₺' );
		expect( pricingApi.preview.mock.calls.at( -1 )[ 0 ].lookup ).toEqual( { date: '2027-08-14', daily_price: 1000 } );

		pricingApi.preview.mockImplementation( async ( request ) => {
			const reply = previewFor( request );
			reply.lookup.draft.total = 1680;
			return reply;
		} );
		type( 'Friday', '1.2' );
		await waitFor( () => expect( sentence() ).toContain( '(not saved; now 1.560,00\u00a0₺)' ) );
	} );

	test( 'switched off: the price without periods, and in brackets what switching on would do', async () => {
		pricingApi.preview.mockImplementation( async ( request ) => {
			const reply = previewFor( request );
			const [ season, weekday ] = reply.lookup.draft.steps;
			reply.lookup.if_enabled = reply.lookup.draft;
			reply.lookup.draft = { steps: [ weekday ], total: 1200 };
			reply.lookup.saved = reply.lookup.draft;
			expect( season.type ).toBe( 'period' );
			return reply;
		} );
		await open( { enabled: false, notices: { welcome: 'disabled', missing: false, corrupt: false } } );
		await waitFor( () => expect( document.querySelector( '.mhm-pricing-calendar__lookup-answer' ).textContent ).toContain(
			'season prices are off: 1.000,00\u00a0₺ × Saturday 1.20 = 1.200,00\u00a0₺ (if switched on: × High summer 1.30 = 1.560,00\u00a0₺)'
		) );
		expect( screen.getByText( /Season prices were off in your previous settings/ ) ).toBeTruthy();
	} );

	test( 'switched off on a new installation: nothing about earlier settings', async () => {
		await open( { enabled: false } );
		expect( document.querySelector( '.mhm-pricing-calendar__switch-note' ).textContent ).toBe( 'The preview shows what happens if you switch them on.' );
		expect( document.body.textContent ).not.toMatch( /previous settings|were moved here/ );
	} );

	test( 'an emptied lookup field asks for no price and leaves the strip alone', async () => {
		await open();
		type( /Sample daily price/, '' );
		await settle();
		expect( pricingApi.preview.mock.calls.at( -1 )[ 0 ].lookup ).toBeNull();
	} );
} );

describe( 'notices and layout', () => {
	test( 'a damaged calendar is explained and can be repaired by saving', async () => {
		await open( { notices: { welcome: null, missing: false, corrupt: true } } );
		expect( document.querySelector( '.mhmui-notice--danger' ).textContent ).toContain( 'damaged' );
		expect( isLocked() ).toBe( false );
	} );

	test( 'a missing calendar is a warning', async () => {
		await open( { notices: { welcome: null, missing: true, corrupt: false }, revision: 'none' } );
		expect( document.querySelector( '.mhmui-notice--warning' ).textContent ).toContain( 'missing' );
	} );

	test( 'dismissing the welcome calls the API and keeps the focus on the page', async () => {
		pricingApi.dismissWelcome.mockResolvedValue( { welcome: null } );
		await open( { notices: { welcome: 'enabled', missing: false, corrupt: false } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss this notice' } ) );
		await waitFor( () => expect( screen.queryByText( 'The pricing calendar is here.' ) ).toBeNull() );
		expect( pricingApi.dismissWelcome ).toHaveBeenCalledTimes( 1 );
		expect( focused() ).toBe( screen.getByRole( 'checkbox' ) );
	} );

	test( 'weekdays start where the site\'s week starts', async () => {
		window.mhmRentivaPricingCalendar = { ...config, week: { ...config.week, startsOn: 0 } };
		const { container } = await open();
		const names = [ ...container.querySelectorAll( '.mhm-pricing-calendar__weekday label' ) ].map( ( l ) => l.textContent );
		expect( names ).toEqual( [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ] );
	} );

	test( 'every field on the screen has a label', async () => {
		const { container } = await open();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add season' } ) );
		for ( const field of container.querySelectorAll( 'input, select' ) ) {
			expect( field.labels.length ).toBeGreaterThan( 0 );
		}
		await settle( 0 );
	} );
} );
