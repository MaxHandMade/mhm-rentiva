import { useEffect, useReducer } from '@wordpress/element';
import { addAction, applyFilters, removeAction } from '@wordpress/hooks';

/**
 * Public extension point: columns for both period tables, and their fields in
 * the period form.
 *
 * Callback: `( columns, { kind, extensions, setExtensions } ) => columns`.
 * `kind` is `range` (seasons) or `special`; `extensions` is the draft's
 * extension data by owner; `setExtensions( owner, value )` replaces one
 * owner's data in the draft. In the form both work on the form's own copy,
 * which enters the draft together with the period.
 *
 * A column is `{ key, header, render( period ), edit( period ) }`, with
 * `numeric: true` when its cells hold figures and a string `note` for the text
 * under the table. One that lacks a part is left out, and one that throws
 * leaves its place empty.
 *
 * `edit()` also gets a period that is not finished: a new one has a temporary
 * id (`tmp_<n>`), and until they are filled in, an empty name, `null` as its
 * multiplier and `'-'` (season) or `''` (special period) as its dates.
 *
 * An owner's data about periods must be maps keyed by period id, at any depth,
 * never lists of ids: only keys follow when a new period gets its permanent id
 * or is deleted before it is saved. PHP sends an empty map inside that data
 * as `[]`.
 */
const FILTER = 'mhmRentiva.pricingCalendar.periodColumns';
const LISTENER = 'mhm-rentiva/pricing-calendar';

const isColumn = ( column ) =>
	Boolean( column?.key ) && typeof column.render === 'function' && typeof column.edit === 'function';

export function periodColumns( context ) {
	try {
		const columns = applyFilters( FILTER, [], context );
		if ( ! Array.isArray( columns ) || ! columns.every( isColumn ) ) {
			report( new TypeError( `${ FILTER } must return a list of { key, header, render, edit }.` ) );
		}
		return Array.isArray( columns ) ? columns.filter( isColumn ) : [];
	} catch ( error ) {
		report( error );
		return [];
	}
}

const reported = new Set();

/**
 * Columns are built and drawn on every render; the same failure is logged once.
 *
 * @param {Error} error
 */
export function report( error ) {
	if ( ! reported.has( String( error ) ) ) {
		reported.add( String( error ) );
		// eslint-disable-next-line no-console -- The column's author has to find it.
		console.error( error );
	}
}

/** Rerender when a script adds or removes its columns after the first render. */
export function useColumnUpdates() {
	const [ , update ] = useReducer( ( count ) => count + 1, 0 );
	useEffect( () => {
		const onChange = ( hookName ) => hookName === FILTER && update();
		addAction( 'hookAdded', LISTENER, onChange );
		addAction( 'hookRemoved', LISTENER, onChange );
		return () => {
			removeAction( 'hookAdded', LISTENER );
			removeAction( 'hookRemoved', LISTENER );
		};
	}, [] );
}

/**
 * The words in a column header, for the stacked layout's `data-label`.
 *
 * @param {*} node A React node.
 * @return {string} Its text.
 */
export function headerText( node ) {
	if ( Array.isArray( node ) ) {
		return node.map( headerText ).join( '' );
	}
	if ( typeof node === 'string' || typeof node === 'number' ) {
		return String( node );
	}
	return node?.props?.children === undefined ? '' : headerText( node.props.children );
}
