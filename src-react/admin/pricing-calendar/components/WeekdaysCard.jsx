import { __ } from '@wordpress/i18n';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import FieldErrors, { errorProps } from './FieldErrors';
import NumberInput, { MULTIPLIER } from './NumberInput';
import { formats, getConfig } from '../format';
import { messagesAt } from '../state';

/** The weekdays in the order of the site's week; `startsOn` counts from Sunday = 0. */
export function weekdaysInOrder() {
	const { days = [], startsOn = 1 } = getConfig().week ?? {};
	const first = startsOn === 0 ? 7 : startsOn;
	return [ ...days.filter( ( { iso } ) => iso >= first ), ...days.filter( ( { iso } ) => iso < first ) ];
}

export default function WeekdaysCard( { weekdays, errors, onChange } ) {
	const { effect } = formats();
	return (
		<Widget title={ __( 'Weekdays', 'mhm-rentiva' ) } subtitle={ __( 'On top of the season', 'mhm-rentiva' ) } level={ 2 }>
			{ weekdaysInOrder().map( ( { iso, name } ) => {
				const id = `mhm-pricing-calendar-weekday-${ iso }`;
				const messages = messagesAt( errors, `weekdays.${ iso }` );
				return (
					<div key={ iso } className="mhm-pricing-calendar__weekday">
						<div className="mhm-pricing-calendar__inline-field">
							<label htmlFor={ id }>{ name }</label>
							<NumberInput
								id={ id }
								value={ weekdays[ iso ] }
								onChange={ ( value ) => onChange( iso, value ) }
								{ ...MULTIPLIER }
								{ ...errorProps( `${ id }-errors`, messages ) }
							/>
							<span className="mhm-pricing-calendar__muted">{ effect( weekdays[ iso ] ) }</span>
						</div>
						<FieldErrors id={ `${ id }-errors` } messages={ messages } />
					</div>
				);
			} ) }
			<p className="mhm-pricing-calendar__help">
				{ __( '1.00 = no change. The old "weekend multiplier" is now on Saturday and Sunday.', 'mhm-rentiva' ) }
			</p>
		</Widget>
	);
}
