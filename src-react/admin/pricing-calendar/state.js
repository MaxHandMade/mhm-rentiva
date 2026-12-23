import { __ } from '@wordpress/i18n';

/** The draft and everything around it; `saved` is what the server last answered. */
export const initialState = {
	status: 'loading',
	loadError: null,
	revision: 'none',
	saved: null,
	draft: null,
	notices: { welcome: null, missing: false, corrupt: false },
	nextTmp: 1,
	errors: [],
	// The errors as the last save was refused with; `errors` shrinks on edits.
	refusal: null,
	notice: null,
	saving: false,
};

const isObject = ( value ) => typeof value === 'object' && value !== null;
const isEmptyMap = ( value ) => isObject( value ) && ! Array.isArray( value ) && Object.keys( value ).length === 0;

/**
 * Deep equality of plain data. An empty map is equal to a missing key, and to
 * an empty list: that is how PHP sends it. An empty list is not equal to a
 * missing key; an owner may store one on purpose.
 *
 * @param {*} a
 * @param {*} b
 * @return {boolean} Whether both hold the same data.
 */
export function isEqual( a, b ) {
	if ( Object.is( a, b ) ) {
		return true;
	}
	if ( ( isEmptyMap( a ) && b === undefined ) || ( isEmptyMap( b ) && a === undefined ) ) {
		return true;
	}
	if ( ! isObject( a ) || ! isObject( b ) ) {
		return false;
	}
	const keys = new Set( [ ...Object.keys( a ), ...Object.keys( b ) ] );
	return [ ...keys ].every( ( key ) => isEqual( a[ key ], b[ key ] ) );
}

/**
 * Rename or drop the keys of nested plain data. Owners key their data by
 * period id, so this keeps it in step with ids that change or go away.
 *
 * @param {*}                              data
 * @param {(key: string) => (string|null)} rename The new key; null drops the entry.
 * @return {*} A copy with the new keys.
 */
export function mapKeys( data, rename ) {
	if ( Array.isArray( data ) ) {
		return data.map( ( item ) => mapKeys( item, rename ) );
	}
	if ( ! isObject( data ) ) {
		return data;
	}
	return Object.fromEntries(
		Object.entries( data )
			.map( ( [ key, value ] ) => [ rename( key ), mapKeys( value, rename ) ] )
			.filter( ( [ key ] ) => key !== null )
	);
}

/**
 * The calendar as the server takes it: values as they came, no `label`.
 *
 * @param {Object} calendar
 * @return {Object} The request fields.
 */
export function payload( calendar ) {
	return {
		enabled: calendar.enabled,
		base_multiplier: calendar.base_multiplier,
		weekdays: calendar.weekdays,
		periods: calendar.periods.map( ( { label, ...period } ) => period ),
		extensions: calendar.extensions,
	};
}

export const isDirty = ( { saved, draft } ) =>
	saved !== draft && ! isEqual( payload( saved ), payload( draft ) );

/**
 * Without a usable row, saving is what creates or repairs it.
 *
 * @param {Object} state
 * @return {boolean} Whether the Save button works.
 */
export const canSave = ( state ) =>
	! state.saving &&
	( isDirty( state ) || state.notices.missing || state.notices.corrupt || state.revision === 'none' );

/**
 * Whether a period is new or differs from the stored one.
 *
 * @param {Object} period
 * @param {Array}  savedPeriods
 * @return {boolean} True until the calendar is saved.
 */
export function isUnsaved( period, savedPeriods ) {
	const stored = savedPeriods.find( ( { id } ) => id === period.id );
	return ! stored || ! isEqual( { ...stored, label: '' }, { ...period, label: '' } );
}

/**
 * Give a period the name typed for it. A built-in season is shown translated
 * but stored in English; only the untouched original keeps the translation.
 *
 * @param {Object} period
 * @param {string} name   As typed.
 * @param {Object} stored The stored period with the same id, if any.
 * @return {Object} The renamed period.
 */
export function renamePeriod( period, name, stored ) {
	if ( name === period.label ) {
		return period;
	}
	const { preset, part, ...rest } = period;
	if ( ! stored || name !== stored.label ) {
		return { ...rest, name, label: name };
	}
	const original = { ...rest, name: stored.name, label: stored.label };
	for ( const key of [ 'preset', 'part' ] ) {
		if ( key in stored ) {
			original[ key ] = stored[ key ];
		}
	}
	return original;
}

const isMap = ( value ) => isObject( value ) && ( ! Array.isArray( value ) || value.length === 0 );

/**
 * Put into `current` only what changed between `base` and `value`.
 *
 * @param {*} base    What the change started from.
 * @param {*} value   The changed copy.
 * @param {*} current What is there now.
 * @return {*} The merged data.
 */
function merge( base, value, current ) {
	if ( isEqual( base, value ) ) {
		return current;
	}
	if ( ! isMap( value ) || ( current !== undefined && ! isMap( current ) ) ) {
		return value;
	}
	const keys = new Set( [ ...Object.keys( value ), ...Object.keys( current ?? {} ) ] );
	return Object.fromEntries(
		[ ...keys ]
			.map( ( key ) => [ key, merge( base?.[ key ], value[ key ], current?.[ key ] ) ] )
			.filter( ( [ , merged ] ) => merged !== undefined )
	);
}

/**
 * Extension data with the changes made in the period form. An owner keeps the
 * data of all periods in one value, and while the form is open a save or a
 * deletion can change the other periods' part of it.
 *
 * @param {Object} extensions The draft's data by owner.
 * @param {Object} changes    `{ base, value }` by owner.
 * @return {Object} The data by owner.
 */
export function mergeExtensions( extensions, changes ) {
	const merged = { ...extensions };
	for ( const [ owner, { base, value } ] of Object.entries( changes ) ) {
		merged[ owner ] = merge( base, value, extensions[ owner ] );
	}
	return merged;
}

/**
 * The calendar with a period added or replaced.
 *
 * @param {Object} calendar
 * @param {Object} period
 * @param {Object} changes  Extension data that changed with it, see mergeExtensions().
 * @return {Object} A new calendar.
 */
export function withPeriod( calendar, period, changes = {} ) {
	const known = calendar.periods.some( ( { id } ) => id === period.id );
	return {
		...calendar,
		periods: known
			? calendar.periods.map( ( row ) => ( row.id === period.id ? period : row ) )
			: [ ...calendar.periods, period ],
		extensions: mergeExtensions( calendar.extensions, changes ),
	};
}

export const withoutPeriod = ( calendar, id ) => ( {
	...calendar,
	periods: calendar.periods.filter( ( period ) => period.id !== id ),
} );

/**
 * Tie the server's field errors to a place on the screen. `place` is null for
 * an error without one; the screen lists those in the notice.
 *
 * @param {Array<{path: string, message: string}>} fields
 * @param {string[]}                               ids    Period ids in the order they were sent.
 * @return {Array<{path: string, message: string, place: (string|null)}>} The errors with their places.
 */
export function placeErrors( fields, ids ) {
	return fields.map( ( { path, message } ) => {
		let place = null;
		const row = /^periods\.(\d+)(?:\.(.+))?$/.exec( path );
		if ( row && ids[ row[ 1 ] ] !== undefined ) {
			const field = [ 'start', 'end', 'multiplier' ].includes( row[ 2 ] ) ? row[ 2 ] : 'name';
			place = `period:${ ids[ row[ 1 ] ] }:${ field }`;
		} else if ( /^(enabled|base_multiplier|weekdays\.[1-7])$/.test( path ) ) {
			place = path;
		}
		return { path, message, place };
	} );
}

/**
 * The messages of one place.
 *
 * @param {Array}  errors
 * @param {string} place
 * @return {string[]} Messages in the server's order.
 */
export const messagesAt = ( errors, place ) =>
	errors.filter( ( error ) => error.place === place ).map( ( error ) => error.message );

/**
 * What to tell about a failed request. Only the REST API's own messages are
 * written for people.
 *
 * @param {*} error What the request rejected with.
 * @return {string} A message to show.
 */
export function errorMessage( error ) {
	return typeof error?.code === 'string' && error.message
		? error.message
		: __( 'Something went wrong. Please try again.', 'mhm-rentiva' );
}

/**
 * The field errors of a refused calendar.
 *
 * @param {*} error What the request rejected with.
 * @return {Array|null} Null when the request failed for another reason.
 */
export function errorFields( error ) {
	const fields = error?.data?.fields;
	return error?.data?.status === 400 && Array.isArray( fields ) && fields.length ? fields : null;
}

const fromAnswer = ( { revision, notices, ...calendar } ) => ( {
	revision,
	notices,
	saved: calendar,
	draft: calendar,
} );

const dropErrors = ( errors, prefix ) =>
	errors.filter( ( { place } ) => ! ( place ?? '' ).startsWith( prefix ) );

/** Changes to the draft; refused while a save is running, its answer replaces the draft. */
const edits = {
	setEnabled: ( state, { value } ) => ( {
		draft: { ...state.draft, enabled: value },
		errors: dropErrors( state.errors, 'enabled' ),
	} ),
	setBase: ( state, { value } ) => ( {
		draft: { ...state.draft, base_multiplier: value },
		errors: dropErrors( state.errors, 'base_multiplier' ),
	} ),
	setWeekday: ( state, { day, value } ) => ( {
		draft: { ...state.draft, weekdays: { ...state.draft.weekdays, [ day ]: value } },
		errors: dropErrors( state.errors, `weekdays.${ day }` ),
	} ),
	putPeriod: ( state, { period, extensions } ) => ( {
		draft: withPeriod( state.draft, period, extensions ),
		errors: dropErrors( state.errors, `period:${ period.id }:` ),
	} ),
	deletePeriod: ( state, { id } ) => {
		const draft = withoutPeriod( state.draft, id );
		return {
			// The server drops the data of a stored period itself.
			draft: id.startsWith( 'tmp_' )
				? { ...draft, extensions: mapKeys( draft.extensions, ( key ) => ( key === id ? null : key ) ) }
				: draft,
			errors: dropErrors( state.errors, `period:${ id }:` ),
		};
	},
	setExtensions: ( state, { owner, value } ) => ( {
		draft: { ...state.draft, extensions: { ...state.draft.extensions, [ owner ]: value } },
	} ),
};

export function reducer( state, action ) {
	if ( edits[ action.type ] ) {
		return state.saving ? state : { ...state, ...edits[ action.type ]( state, action ) };
	}
	switch ( action.type ) {
		case 'loading':
			return { ...state, status: 'loading', loadError: null };
		case 'loaded':
			return { ...state, status: 'ready', errors: [], notice: null, saving: false, ...fromAnswer( action.answer ) };
		case 'loadFailed':
			return { ...state, status: 'error', loadError: action.message };
		case 'takeId':
			return { ...state, nextTmp: state.nextTmp + 1 };
		case 'saving':
			return { ...state, saving: true, notice: null };
		case 'saved':
			return {
				...state,
				saving: false,
				errors: [],
				...fromAnswer( action.answer ),
				notice: { tone: 'success', message: __( 'Pricing calendar saved.', 'mhm-rentiva' ), conflict: false },
			};
		case 'saveFailed': {
			const errors = placeErrors( errorFields( action.error ) ?? [], action.ids );
			return {
				...state,
				saving: false,
				errors,
				refusal: errors,
				notice: {
					tone: 'danger',
					invalid: errorFields( action.error ) !== null,
					message: errorMessage( action.error ),
					conflict: action.error?.data?.status === 409,
				},
			};
		}
		case 'draftAccepted':
			// Any other failure of the save still stands.
			return state.notice?.invalid ? { ...state, errors: [], notice: null } : state;
		case 'noticeDismissed':
			return { ...state, notice: null };
		case 'failed':
			// A conflict still stands when reloading failed.
			return { ...state, notice: { tone: 'danger', message: action.message, conflict: state.notice?.conflict ?? false } };
		case 'welcomeDismissed':
			return { ...state, notices: { ...state.notices, welcome: null } };
		default:
			return state;
	}
}
