import { __ } from '@wordpress/i18n';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import FieldErrors, { errorProps } from './FieldErrors';
import NumberInput, { MULTIPLIER, useRangeCheck } from './NumberInput';
import { formats, getConfig } from '../format';
import { messagesAt } from '../state';

/** The weekdays in the order of the site's week; `startsOn` counts from Sunday = 0. */
export function weekdaysInOrder() {
	const { days = [], startsOn = 1 } = getConfig().week ?? {};
	const first = startsOn === 0 ? 7 : startsOn;
	return [ ...days.filter( ( { iso } ) => iso >= first ), ...days.filter( ( { iso } ) => iso < first ) ];
}

function Weekday( { iso, name, value, stored, refused, onChange } ) {
	const id = `mhm-pricing-calendar-weekday-${ iso }`;
	const { messages, ...events } = useRangeCheck( value, stored, refused );
	return (
		<div className="mhm-pricing-calendar__weekday">
			<div className="mhm-pricing-calendar__inline-field">
				<label htmlFor={ id }>{ name }</label>
				<NumberInput
					id={ id }
					value={ value }
					onChange={ ( next ) => onChange( iso, next ) }
					{ ...MULTIPLIER }
					{ ...events }
					{ ...errorProps( `${ id }-errors`, messages ) }
				/>
				<span className="mhm-pricing-calendar__muted">{ formats().effect( value ) }</span>
			</div>
			<FieldErrors id={ `${ id }-errors` } messages={ messages } />
		</div>
	);
}

export default function WeekdaysCard( { weekdays, saved, errors, onChange } ) {
	return (
		<Widget title={ __( 'Weekdays', 'mhm-rentiva' ) } subtitle={ __( 'On top of the season', 'mhm-rentiva' ) } level={ 2 }>
			{ weekdaysInOrder().map( ( { iso, name } ) => (
				<Weekday
					key={ iso }
					iso={ iso }
					name={ name }
					value={ weekdays[ iso ] }
					stored={ saved[ iso ] }
					refused={ messagesAt( errors, `weekdays.${ iso }` ) }
					onChange={ onChange }
				/>
			) ) }
			<p className="mhm-pricing-calendar__help">
				{ __( '1.00 = no change. The old "weekend multiplier" is now on Saturday and Sunday.', 'mhm-rentiva' ) }
			</p>
		</Widget>
	);
}
