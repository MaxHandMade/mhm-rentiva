import { canSave, initialState, isDirty, payload, placeErrors, reducer, renamePeriod } from '../state';
import { answer, fair, restError, summer, winter } from '../test-fixtures';

const loaded = ( over ) => reducer( initialState, { type: 'loaded', answer: answer( over ) } );
const run = ( state, ...actions ) => actions.reduce( reducer, state );
const added = { id: 'tmp_1', kind: 'special', name: 'Holiday', label: 'Holiday', start: '2027-05-01', end: '2027-05-02', multiplier: 1.4 };

describe( 'pricing calendar state', () => {
	test( 'a loaded calendar is not dirty and cannot be saved', () => {
		const state = loaded();
		expect( isDirty( state ) ).toBe( false );
		expect( canSave( state ) ).toBe( false );
	} );

	test.each( [
		[ 'no stored row', { revision: 'none' } ],
		[ 'a missing calendar', { notices: { welcome: null, missing: true, corrupt: false } } ],
		[ 'a corrupt calendar', { notices: { welcome: null, missing: false, corrupt: true } } ],
	] )( '%s can be saved without a change', ( _name, over ) => {
		expect( canSave( loaded( over ) ) ).toBe( true );
		expect( isDirty( loaded( over ) ) ).toBe( false );
	} );

	test( 'untouched values go back exactly as they came, without the display label', () => {
		const sent = payload( loaded().draft );
		const { label, ...asStored } = winter;
		expect( label ).toBe( 'Kış' );
		expect( sent.periods[ 0 ] ).toEqual( asStored );
		expect( sent.weekdays ).toEqual( { 1: 1, 2: 1, 3: 1, 4: 1, 5: 1, 6: 1.2, 7: 1.2 } );
		expect( Object.keys( sent ) ).toEqual( [ 'enabled', 'base_multiplier', 'weekdays', 'periods', 'extensions' ] );
	} );

	test( 'a changed value makes the draft dirty, typing the old value back does not', () => {
		const changed = run( loaded(), { type: 'setWeekday', day: 5, value: 1.1 } );
		expect( isDirty( changed ) ).toBe( true );
		expect( canSave( changed ) ).toBe( true );
		expect( isDirty( run( changed, { type: 'setWeekday', day: 5, value: 1 } ) ) ).toBe( false );
		expect( isDirty( run( loaded(), { type: 'setBase', value: null } ) ) ).toBe( true );
		expect( isDirty( run( loaded(), { type: 'setEnabled', value: false } ) ) ).toBe( true );
	} );

	test( 'add, edit and delete a period', () => {
		const withNew = run( loaded(), { type: 'takeId' }, { type: 'putPeriod', period: added } );
		expect( withNew.nextTmp ).toBe( 2 );
		expect( withNew.draft.periods.map( ( p ) => p.id ) ).toEqual( [ winter.id, summer.id, fair.id, 'tmp_1' ] );

		const edited = run( withNew, { type: 'putPeriod', period: { ...summer, multiplier: 1.5 } } );
		expect( edited.draft.periods[ 1 ].multiplier ).toBe( 1.5 );
		expect( edited.draft.periods ).toHaveLength( 4 );

		const back = run( edited, { type: 'putPeriod', period: summer }, { type: 'deletePeriod', id: 'tmp_1' } );
		expect( isDirty( back ) ).toBe( false );
		expect( isDirty( run( back, { type: 'deletePeriod', id: fair.id } ) ) ).toBe( true );
	} );

	test( 'temporary ids are never handed out twice, not even after a save', () => {
		const state = run( loaded(), { type: 'takeId' }, { type: 'takeId' }, { type: 'saved', answer: answer() } );
		expect( state.nextTmp ).toBe( 3 );
	} );

	test( 'only what the form changed goes into extension data that moved on meanwhile', () => {
		const state = loaded( { extensions: { owner: { nights: { p_a: 5 }, note: 'new' } } } );
		const base = { nights: { tmp_1: 5, p_gone: 7 }, note: 'old' };
		const value = { nights: { tmp_1: 5, p_gone: 7, tmp_2: 3 }, note: 'old' };
		const next = run( state, { type: 'putPeriod', period: added, extensions: { owner: { base, value } } } );
		expect( next.draft.extensions ).toEqual( { owner: { nights: { p_a: 5, tmp_2: 3 }, note: 'new' } } );

		const emptied = run( next, { type: 'putPeriod', period: added, extensions: { owner: { base: next.draft.extensions.owner, value: { note: 'new' } } } } );
		expect( emptied.draft.extensions ).toEqual( { owner: { note: 'new' } } );
	} );

	test( 'an empty list given to a period is a change; an empty map is not', () => {
		const state = loaded( { extensions: { owner: { days: { p_a: 1 } } } } );
		const set = ( days ) => run( state, { type: 'setExtensions', owner: 'owner', value: { days } } );
		expect( isDirty( set( { p_a: 1, p_b: [] } ) ) ).toBe( true );
		expect( isDirty( set( { p_a: 1, p_b: {} } ) ) ).toBe( false );
		// PHP sends an empty map as an empty list.
		const empty = loaded( { extensions: { owner: { days: [] } } } );
		expect( isDirty( run( empty, { type: 'setExtensions', owner: 'owner', value: { days: {} } } ) ) ).toBe( false );
	} );

	test( 'extensions count for the dirty flag and are sent; a deleted new period leaves nothing behind', () => {
		const state = run(
			loaded( { extensions: { other: { a: 1 }, owner: { days: [] } } } ),
			{ type: 'putPeriod', period: added, extensions: { owner: { base: { days: [] }, value: { days: { tmp_1: 3 } } } } }
		);
		expect( isDirty( state ) ).toBe( true );
		expect( payload( state.draft ).extensions ).toEqual( { other: { a: 1 }, owner: { days: { tmp_1: 3 } } } );

		const gone = run( state, { type: 'deletePeriod', id: 'tmp_1' } );
		expect( gone.draft.extensions.owner ).toEqual( { days: {} } );
		// PHP answers an empty map as [], the draft holds {}: the same thing.
		expect( isDirty( gone ) ).toBe( false );

		const changed = run( loaded( { extensions: { owner: { x: 1 } } } ), { type: 'setExtensions', owner: 'owner', value: { x: 2 } } );
		expect( isDirty( changed ) ).toBe( true );
	} );

	test( 'a rename drops the built-in season marks, the shown name brings the original back', () => {
		expect( renamePeriod( winter, 'Kış', winter ) ).toEqual( winter );
		const renamed = renamePeriod( winter, 'Cold months', winter );
		expect( renamed ).toMatchObject( { name: 'Cold months', label: 'Cold months' } );
		expect( renamed ).not.toHaveProperty( 'preset' );
		expect( renamed ).not.toHaveProperty( 'part' );
		expect( renamePeriod( renamed, 'Kış', winter ) ).toEqual( winter );
	} );

	test( 'a save replaces draft and saved with the answer', () => {
		const next = answer( { revision: 'b'.repeat( 32 ), periods: [ winter ] } );
		const state = run( loaded(), { type: 'setBase', value: 2 }, { type: 'saving' }, { type: 'saved', answer: next } );
		expect( state.saving ).toBe( false );
		expect( state.revision ).toBe( next.revision );
		expect( state.draft.periods ).toEqual( [ winter ] );
		expect( isDirty( state ) ).toBe( false );
		expect( state.notice.tone ).toBe( 'success' );
	} );

	test( 'nothing can be edited or saved while a save is running', () => {
		const state = run( loaded(), { type: 'setBase', value: 2 }, { type: 'saving' } );
		expect( canSave( state ) ).toBe( false );
		expect( run( state, { type: 'setBase', value: 3 } ).draft.base_multiplier ).toBe( 2 );
	} );

	test( 'a refused save keeps the draft and ties each message to its place', () => {
		const error = restError( 400, 'mhmrentiva_invalid_calendar', 'Some fields need your attention.', [
			{ path: 'weekdays.5', message: 'Bad day.' },
			{ path: 'periods.1.start', message: 'Overlap 1.' },
			{ path: 'periods.1.start', message: 'Overlap 2.' },
			{ path: 'extensions.owner.days', message: 'Bad extension.' },
		] );
		const dirty = run( loaded(), { type: 'setWeekday', day: 5, value: 0 }, { type: 'saving' } );
		const state = run( dirty, { type: 'saveFailed', error, ids: [ winter.id, summer.id, fair.id ] } );

		expect( state.saving ).toBe( false );
		expect( state.draft ).toBe( dirty.draft );
		expect( state.notice ).toEqual( { tone: 'danger', invalid: true, message: 'Some fields need your attention.', conflict: false } );
		expect( state.errors.map( ( e ) => e.place ) ).toEqual( [
			'weekdays.5', `period:${ summer.id }:start`, `period:${ summer.id }:start`, null,
		] );

		// Editing a field takes its own messages away, no others.
		expect( run( state, { type: 'setWeekday', day: 5, value: 1 } ).errors ).toHaveLength( 3 );
		expect( run( state, { type: 'putPeriod', period: { ...summer, start: '06-05' } } ).errors ).toHaveLength( 2 );
		expect( run( state, { type: 'deletePeriod', id: summer.id } ).errors ).toHaveLength( 2 );
		// The server accepted the whole draft: no message can still be true.
		const valid = run( state, { type: 'draftAccepted' } );
		expect( valid.errors ).toEqual( [] );
		expect( valid.notice ).toBeNull();
	} );

	test( 'every path the server can send has a place or is left for the notice', () => {
		const ids = [ 'p_a' ];
		const place = ( path ) => placeErrors( [ { path, message: 'x' } ], ids )[ 0 ].place;
		expect( place( 'enabled' ) ).toBe( 'enabled' );
		expect( place( 'base_multiplier' ) ).toBe( 'base_multiplier' );
		expect( place( 'periods.0' ) ).toBe( 'period:p_a:name' );
		expect( place( 'periods.0.id' ) ).toBe( 'period:p_a:name' );
		expect( place( 'periods.0.kind' ) ).toBe( 'period:p_a:name' );
		expect( place( 'periods.0.end' ) ).toBe( 'period:p_a:end' );
		expect( place( 'periods.0.unknown' ) ).toBe( 'period:p_a:name' );
		expect( place( 'periods.7.name' ) ).toBeNull();
		expect( place( 'periods' ) ).toBeNull();
		expect( place( 'weekdays.9' ) ).toBeNull();
		expect( place( 'extensions.owner.x' ) ).toBeNull();
	} );

	test( 'a conflict and a server failure keep the draft and show the server message', () => {
		const dirty = run( loaded(), { type: 'setBase', value: 2 }, { type: 'saving' } );
		const conflict = run( dirty, { type: 'saveFailed', error: restError( 409, 'mhmrentiva_calendar_conflict', 'Someone else saved.' ), ids: [] } );
		expect( conflict.notice ).toEqual( { tone: 'danger', invalid: false, message: 'Someone else saved.', conflict: true } );
		expect( conflict.draft.base_multiplier ).toBe( 2 );

		const failed = run( dirty, { type: 'saveFailed', error: new TypeError( 'x is undefined' ), ids: [] } );
		expect( failed.notice.message ).toBe( 'Something went wrong. Please try again.' );
	} );
} );
