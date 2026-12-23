import { __, sprintf } from '@wordpress/i18n';
import FieldErrors, { errorProps } from './FieldErrors';
import { formats } from '../format';

const DAYS_IN_MONTH = [ 31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
const twoDigits = ( number ) => String( number ).padStart( 2, '0' );
const upTo = ( last ) => Array.from( { length: last }, ( _, i ) => i + 1 );

/**
 * A day of every year. `value` is `MM-DD`; while one half is not chosen yet
 * that half is empty, which the server refuses like any other wrong date.
 *
 * @param {Object}                  props
 * @param {string}                  props.id       Prefix; the day select gets `<id>`.
 * @param {string}                  props.label
 * @param {string}                  props.value
 * @param {string[]}                props.messages
 * @param {(value: string) => void} props.onChange
 */
export default function MonthDayField( { id, label, value, messages, onChange } ) {
	const [ month, day ] = value.split( '-' );
	const lastDay = month ? DAYS_IN_MONTH[ month - 1 ] : 31;
	const errorsId = `${ id }-errors`;
	const aria = errorProps( errorsId, messages );

	return (
		<fieldset className="mhm-pricing-calendar__field">
			<legend>{ label }</legend>
			<div className="mhm-pricing-calendar__month-day">
				<label className="screen-reader-text" htmlFor={ id }>
					{ sprintf(
						/* translators: %s: "Start" or "End (included)". */
						__( '%s: day', 'mhm-rentiva' ),
						label
					) }
				</label>
				<select id={ id } className="mhm-pricing-calendar__input" value={ day } onChange={ ( event ) => onChange( `${ month }-${ event.target.value }` ) } { ...aria }>
					<option value="">{ __( 'Day', 'mhm-rentiva' ) }</option>
					{ upTo( lastDay ).map( ( number ) => <option key={ number } value={ twoDigits( number ) }>{ number }</option> ) }
				</select>
				<label className="screen-reader-text" htmlFor={ `${ id }-month` }>
					{ sprintf(
						/* translators: %s: "Start" or "End (included)". */
						__( '%s: month', 'mhm-rentiva' ),
						label
					) }
				</label>
				<select
					id={ `${ id }-month` }
					className="mhm-pricing-calendar__input"
					value={ month }
					onChange={ ( event ) => {
						const next = event.target.value;
						const last = next ? DAYS_IN_MONTH[ next - 1 ] : 31;
						onChange( `${ next }-${ Number( day ) > last ? last : day }` );
					} }
					{ ...aria }
				>
					<option value="">{ __( 'Month', 'mhm-rentiva' ) }</option>
					{ upTo( 12 ).map( ( number ) => <option key={ number } value={ twoDigits( number ) }>{ formats().monthName( number ) }</option> ) }
				</select>
			</div>
			<FieldErrors id={ errorsId } messages={ messages } />
		</fieldset>
	);
}
