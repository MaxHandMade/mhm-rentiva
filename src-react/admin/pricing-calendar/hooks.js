import { useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { useDebouncedValue } from '../../../vendor/mhm/ui-core/src-react/hooks/useDebouncedValue';
import { pricingApi } from './api';
import { errorFields, errorMessage } from './state';

const NO_ANSWER = { status: 'waiting', answer: null, request: null, message: null, fields: [] };

const hasEmptyField = ( { base_multiplier: base, weekdays } ) =>
	base === null || Object.values( weekdays ).includes( null );

/**
 * The server's preview of a draft, 300 ms after the last change. A refused
 * draft is normal while someone types: the last good answer stays.
 *
 * @param {Object|null} draft  The calendar to preview; null when there is none yet.
 * @param {Object|null} lookup `{ date, daily_price }`, or null.
 * @return {{status: string, answer: Object, request: Object, message: string, fields: Array}}
 *         `status`: waiting | ok | invalid | failed. `answer` belongs to `request`.
 */
export function usePreview( draft, lookup ) {
	const request = useMemo( () => ( draft ? { draft, lookup } : null ), [ draft, lookup ] );
	const settled = useDebouncedValue( request, 300 );
	const [ result, setResult ] = useState( NO_ANSWER );

	useEffect( () => {
		const update = ( changes ) => setResult( ( last ) => ( { ...last, message: null, fields: [], ...changes } ) );
		if ( ! settled || hasEmptyField( settled.draft ) ) {
			update( { status: 'invalid' } );
			return;
		}
		let current = true;
		pricingApi.preview( settled ).then(
			( answer ) => current && update( { status: 'ok', answer, request: settled } ),
			( error ) => {
				if ( ! current ) {
					return;
				}
				const fields = errorFields( error );
				update( fields ? { status: 'invalid', fields } : { status: 'failed', message: errorMessage( error ) } );
			}
		);
		return () => {
			current = false;
		};
	}, [ settled ] );

	return result;
}

/**
 * Focus an element that exists only after the next render, by id.
 *
 * @return {(...ids: string[]) => void} Focuses the first id found.
 */
export function useFocusAfterRender() {
	const wanted = useRef( null );
	useEffect( () => {
		const target = wanted.current?.map( ( id ) => document.getElementById( id ) ).find( Boolean );
		if ( target ) {
			wanted.current = null;
			target.focus();
		}
	} );
	return useCallback( ( ...ids ) => {
		wanted.current = ids;
	}, [] );
}

/**
 * Keep a block out of reach while its content is being sent.
 *
 * @param {boolean} on
 * @return {Object} A ref for the block.
 */
export function useInert( on ) {
	const ref = useRef( null );
	useEffect( () => {
		ref.current.inert = on;
	}, [ on ] );
	return ref;
}

/**
 * Let the browser ask before unsaved changes are lost.
 *
 * @param {boolean} dirty
 */
export function useLeaveGuard( dirty ) {
	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const ask = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', ask );
		return () => window.removeEventListener( 'beforeunload', ask );
	}, [ dirty ] );
}
