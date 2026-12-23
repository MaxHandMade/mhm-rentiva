import { useEffect, useRef, useState } from '@wordpress/element';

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
