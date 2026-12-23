import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { formats } from '../format';

/** A multiplier with two decimals, unless that would hide a digit. */
const twoDecimals = ( value ) => ( Number( value.toFixed( 2 ) ) === value ? value.toFixed( 2 ) : String( value ) );

/**
 * A number field that keeps what is typed as typed and reports a number.
 * Null is an empty field, never 0 or 1.
 *
 * @param {Object}                         props
 * @param {number|null}                    props.value
 * @param {(value: (number|null)) => void} props.onChange
 * @param {(value: number) => string}      [props.toText] How a value from outside is shown.
 * @param {Object}                         props.rest     Passed to the input.
 */
export default function NumberInput( { value, onChange, toText = twoDecimals, ...rest } ) {
	const [ text, setText ] = useState( () => ( value === null ? '' : toText( value ) ) );
	const reported = useRef( value );

	useEffect( () => {
		if ( value !== reported.current ) {
			reported.current = value;
			setText( value === null ? '' : toText( value ) );
		}
	}, [ value, toText ] );

	return (
		<input
			{ ...rest }
			type="number"
			className="mhm-pricing-calendar__input mhm-pricing-calendar__input--number"
			value={ text }
			onChange={ ( event ) => {
				const typed = event.target.value;
				const number = typed === '' || ! Number.isFinite( Number( typed ) ) ? null : Number( typed );
				setText( typed );
				reported.current = number;
				onChange( number );
			} }
		/>
	);
}

/** Bounds and step of a multiplier; the server has the last word. */
export const MULTIPLIER = { min: '0.1', max: '100', step: '0.05' };

/**
 * Tell about a multiplier out of range once its field is left: on the way to
 * a good value there are often bad ones. A stored value is accepted as it is,
 * like on the server.
 *
 * @param {number|null} value
 * @param {number}      stored
 * @param {string[]}    messages The server's messages; they go first.
 * @return {{messages: string[], onFocus: Function, onBlur: Function}} For the field.
 */
export function useRangeCheck( value, stored, messages ) {
	const [ typing, setTyping ] = useState( false );
	const { min, max } = MULTIPLIER;
	const bad = value !== stored && ( value === null || value < Number( min ) || value > Number( max ) );
	const told = bad && ! typing;
	return {
		messages: told && ! messages.length
			? [ sprintf(
				/* translators: 1: smallest multiplier, 2: largest multiplier. */
				__( 'Enter a multiplier between %1$s and %2$s.', 'mhm-rentiva' ),
				formats().limit( Number( min ) ),
				formats().limit( Number( max ) )
			) ]
			: messages,
		// A message that is already there stays until the value is good.
		onFocus: () => setTyping( ! told ),
		onBlur: () => setTyping( false ),
	};
}
