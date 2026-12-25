import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import SampleVehiclesPage from './SampleVehiclesPage';
import { samplesApi } from './api';

jest.mock( './api', () => ( { samplesApi: { get: jest.fn(), remove: jest.fn() } } ) );

const vehicle = ( id, title, over = {} ) => ( { id, title, ...over } );
const list = ( over = {} ) => ( {
	count: 3,
	own: 4,
	groups: {
		deletable: [ vehicle( 11, 'Fiat Egea 1.4 Fire' ), vehicle( 12, 'Renault Clio <b>Touch</b>' ) ],
		changed: [ vehicle( 21, 'Hyundai Tucson 1.6 CRDi', { what: [ 'price' ] } ) ],
		booked: [],
		...over.groups,
	},
	...( ( { groups, ...rest } ) => rest )( over ),
} );
const empty = { count: 0, own: 4, groups: { deletable: [], changed: [], booked: [] } };
const after = ( result, state = empty ) => ( { deleted: 0, kept: 0, failed: [], remaining: 0, kept_media: 0, ...state, ...result } );

const open = async ( answer = list() ) => {
	samplesApi.get.mockResolvedValue( answer );
	const view = render( <SampleVehiclesPage /> );
	await waitFor( () => expect( screen.queryByText( 'Loading the sample vehicles…' ) ).toBeNull() );
	return view;
};
const confirm = async () => {
	fireEvent.click( screen.getByRole( 'button', { name: 'Yes, delete' } ) );
	await waitFor( () => expect( screen.queryByRole( 'button', { name: /Yes, delete|Deleting…/ } ) ).toBeNull() );
};

beforeEach( () => {
	jest.clearAllMocks();
	window.mhmRentivaSampleVehicles = { backUrl: 'https://site.test/wp-admin/admin.php?page=mhm-rentiva-setup&step=summary' };
} );

describe( 'what the screen says before anything is deleted', () => {
	test( 'the three groups, the owner\'s own vehicles and the way back', async () => {
		await open(
			list( { groups: { booked: [ vehicle( 31, 'BMW 320i', { bookings: 1, orders: 0, url: 'https://site.test/b/1', trashed: false } ) ] } } )
		);

		expect( screen.getByRole( 'heading', { level: 2, name: 'Delete the sample vehicles' } ) ).toBeTruthy();
		expect( screen.getByText( 'The 4 vehicles you added, your pages and your menu are not touched.' ) ).toBeTruthy();
		expect( screen.getByRole( 'heading', { level: 3, name: '2 sample vehicles will be deleted' } ) ).toBeTruthy();
		expect( screen.getByRole( 'heading', { level: 3, name: 'You changed 1 vehicle' } ) ).toBeTruthy();
		expect( screen.getByRole( 'heading', { level: 3, name: '1 vehicle cannot be deleted' } ) ).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'Back' } ).getAttribute( 'href' ) ).toContain( 'step=summary' );
	} );

	test( 'names appear when the list is opened', async () => {
		await open();
		const toggle = screen.getByRole( 'button', { name: 'Show the list' } );
		const names = document.getElementById( toggle.getAttribute( 'aria-controls' ) );

		expect( toggle.getAttribute( 'aria-expanded' ) ).toBe( 'false' );
		expect( names.hidden ).toBe( true );

		fireEvent.click( toggle );

		expect( screen.getByRole( 'button', { name: 'Hide the list' } ).getAttribute( 'aria-expanded' ) ).toBe( 'true' );
		expect( names.hidden ).toBe( false );
		expect( within( names ).getByText( 'Fiat Egea 1.4 Fire' ) ).toBeTruthy();
		// A name is text, whatever it holds.
		expect( within( names ).getByText( 'Renault Clio <b>Touch</b>' ) ).toBeTruthy();
		expect( names.querySelector( 'li b' ) ).toBeNull();
	} );

	test( 'a changed sample says what was changed', async () => {
		await open( list( { groups: { changed: [ vehicle( 21, 'Tucson', { what: [ 'title', 'pictures' ] } ) ] } } ) );

		expect( screen.getByText( /You changed its name\. You changed its photos\. Unticked, it stays on the site\./ ) ).toBeTruthy();
		expect( screen.getByRole( 'checkbox', { name: /Delete this one too: Tucson/ } ).checked ).toBe( false );
	} );

	test( 'a booked sample links to its booking; an order is named as an order', async () => {
		await open(
			list( {
				groups: {
					booked: [
						vehicle( 31, 'BMW 320i', { bookings: 2, orders: 0, url: 'https://site.test/b/1', trashed: false } ),
						vehicle( 32, 'Audi A3', { bookings: 0, orders: 1, url: 'https://site.test/o/9', trashed: false } ),
					],
				},
			} )
		);

		expect( screen.getByText( ( text, node ) => 'P' === node.tagName && node.textContent.startsWith( 'BMW 320i has 2 bookings.' ) ) ).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'View a booking' } ).getAttribute( 'href' ) ).toBe( 'https://site.test/b/1' );
		expect( screen.getByText( ( text, node ) => 'P' === node.tagName && node.textContent.startsWith( 'Audi A3 is in 1 order.' ) ) ).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'View the order' } ).getAttribute( 'href' ) ).toBe( 'https://site.test/o/9' );
		expect( screen.getByText( 'If it is your own test booking, delete it first, then come back to this screen.' ) ).toBeTruthy();
	} );

	test( 'a booking in the Trash is looked for in the Trash', async () => {
		await open(
			list( { groups: { booked: [ vehicle( 31, 'BMW 320i', { bookings: 1, orders: 0, url: 'https://site.test/trash', trashed: true } ) ] } } )
		);

		expect( screen.getByRole( 'link', { name: 'Open the Trash' } ).getAttribute( 'href' ) ).toBe( 'https://site.test/trash' );
		expect( screen.getByText( /also from the Trash/ ) ).toBeTruthy();
	} );

	test( 'a sample whose bookings could not be read says so, not "0 orders", and links nowhere', async () => {
		await open( list( { groups: { booked: [ vehicle( 31, 'BMW 320i', { bookings: 0, orders: 0, url: '', trashed: false } ) ] } } ) );

		expect(
			screen.getByText(
				( text, node ) =>
					'P' === node.tagName &&
					node.textContent.startsWith( 'The bookings of BMW 320i could not be checked, so it cannot be deleted now. Try again later.' )
			)
		).toBeTruthy();
		expect( screen.queryByRole( 'link', { name: 'View the order' } ) ).toBeNull();
	} );

	test( 'no samples: says so, offers the way back and no delete', async () => {
		await open( empty );

		expect( screen.getByText( 'There are no sample vehicles on the site.' ) ).toBeTruthy();
		expect( screen.getByRole( 'link', { name: 'Back' } ) ).toBeTruthy();
		expect( screen.queryByRole( 'button', { name: /Delete/ } ) ).toBeNull();
		expect( screen.queryByRole( 'heading', { level: 3 } ) ).toBeNull();
	} );

	test( 'only booked samples: nothing to delete, so no delete button', async () => {
		await open(
			list( { groups: { deletable: [], changed: [], booked: [ vehicle( 31, 'BMW', { bookings: 1, orders: 0, url: '#', trashed: false } ) ] } } )
		);

		expect( screen.queryByRole( 'button', { name: /Delete/ } ) ).toBeNull();
	} );

	test( 'a failed load shows the server\'s message and can be tried again', async () => {
		samplesApi.get.mockRejectedValueOnce( { message: 'Sorry, you are not allowed to do that.' } );
		render( <SampleVehiclesPage /> );
		await screen.findByText( 'Sorry, you are not allowed to do that.' );

		samplesApi.get.mockResolvedValue( list() );
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );

		await screen.findByRole( 'heading', { level: 3, name: '2 sample vehicles will be deleted' } );
	} );
} );

describe( 'deleting', () => {
	test( 'the button names the count and deletes nothing without the confirmation', async () => {
		await open();

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) );

		expect( screen.getByText( 'Delete 2 sample vehicles and their photos for good?' ) ).toBeTruthy();
		expect( samplesApi.remove ).not.toHaveBeenCalled();

		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		expect( samplesApi.remove ).not.toHaveBeenCalled();
		expect( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) ).toBeTruthy();
	} );

	test( 'a changed sample that is not ticked is not in the request', async () => {
		await open();
		samplesApi.remove.mockResolvedValue( after( { deleted: 2 }, list( { count: 1, groups: { deletable: [] } } ) ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) );
		await confirm();

		expect( samplesApi.remove ).toHaveBeenCalledTimes( 1 );
		expect( samplesApi.remove ).toHaveBeenCalledWith( [] );
		expect( screen.getByText( '2 sample vehicles were deleted.' ) ).toBeTruthy();
		// The changed one is still listed, and can still be chosen.
		expect( screen.getByRole( 'checkbox', { name: /Hyundai Tucson/ } ) ).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Delete the samples' } ).getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );

	test( 'a ticked changed sample is counted on the button and sent', async () => {
		await open();
		samplesApi.remove.mockResolvedValue( after( { deleted: 3 } ) );

		fireEvent.click( screen.getByRole( 'checkbox', { name: /Hyundai Tucson/ } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 3 sample vehicles' } ) );
		expect( screen.getByText( 'Delete 3 sample vehicles and their photos for good?' ) ).toBeTruthy();
		await confirm();

		expect( samplesApi.remove ).toHaveBeenCalledWith( [ 21 ] );
		expect( screen.getByText( '3 sample vehicles were deleted.' ) ).toBeTruthy();
		expect( screen.getByText( 'There are no sample vehicles on the site.' ) ).toBeTruthy();
		// Nothing is left to press; the result is read from the top.
		expect( document.body.ownerDocument.activeElement ).toBe( screen.getByRole( 'heading', { level: 2 } ) );
	} );

	test( 'one sample: the button and the question are in the singular', async () => {
		await open( list( { groups: { deletable: [ vehicle( 11, 'Egea' ) ], changed: [] } } ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 1 sample vehicle' } ) );

		expect( screen.getByText( 'Delete 1 sample vehicle and its photos for good?' ) ).toBeTruthy();
	} );

	test( 'asks again while vehicles are left, and adds the answers up', async () => {
		await open();
		samplesApi.remove
			.mockResolvedValueOnce( after( { deleted: 5, remaining: 3, kept_media: 1 }, list() ) )
			.mockResolvedValueOnce( after( { deleted: 3, remaining: 0, kept_media: 1 } ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) );
		await confirm();

		expect( samplesApi.remove ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByText( /8 sample vehicles were deleted\. We left 2 pictures and categories because you changed them\./ ) ).toBeTruthy();
	} );

	test( 'stops when a call deletes nothing, and says what could not be deleted', async () => {
		await open();
		samplesApi.remove
			.mockResolvedValueOnce( after( { deleted: 1, remaining: 1, failed: [ 12 ] }, list( { count: 1, groups: { deletable: [ vehicle( 12, 'Clio' ) ], changed: [] } } ) ) )
			.mockResolvedValue( after( { deleted: 0, remaining: 1, failed: [ 12 ] }, list( { count: 1, groups: { deletable: [ vehicle( 12, 'Clio' ) ], changed: [] } } ) ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) );
		await confirm();

		expect( samplesApi.remove ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByText( '1 sample vehicle was deleted.' ) ).toBeTruthy();
		expect( screen.getByText( '1 sample vehicle could not be deleted. Try again.' ) ).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Delete 1 sample vehicle' } ) ).toBeTruthy();
	} );

	test( 'a refused delete shows the server\'s message and what is on the site now', async () => {
		await open();
		samplesApi.remove.mockRejectedValue( { message: 'The link you followed has expired.' } );
		samplesApi.get.mockResolvedValue( list( { groups: { deletable: [ vehicle( 11, 'Egea' ) ] } } ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Delete 2 sample vehicles' } ) );
		await confirm();

		expect( screen.getByText( 'The link you followed has expired.' ) ).toBeTruthy();
		expect( screen.queryByText( /deleted\./ ) ).toBeNull();
		expect( screen.getByRole( 'heading', { level: 3, name: '1 sample vehicle will be deleted' } ) ).toBeTruthy();
	} );
} );
