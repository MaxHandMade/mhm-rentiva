import { __ } from '@wordpress/i18n';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import FieldErrors, { errorProps } from './FieldErrors';
import NumberInput, { MULTIPLIER, useRangeCheck } from './NumberInput';

const ID = 'mhm-pricing-calendar-base';

export default function BaseMultiplierCard( { value, stored, messages: refused, onChange } ) {
	const { messages, ...events } = useRangeCheck( value, stored, refused );
	return (
		<Widget title={ __( 'All vehicles', 'mhm-rentiva' ) } level={ 2 }>
			<div className="mhm-pricing-calendar__inline-field">
				<label htmlFor={ ID }>{ __( 'Base price multiplier', 'mhm-rentiva' ) }</label>
				<NumberInput
					id={ ID }
					value={ value }
					onChange={ onChange }
					{ ...MULTIPLIER }
					{ ...events }
					{ ...errorProps( `${ ID }-errors`, messages, `${ ID }-help` ) }
				/>
			</div>
			<FieldErrors id={ `${ ID }-errors` } messages={ messages } />
			<p id={ `${ ID }-help` } className="mhm-pricing-calendar__help">
				{ __( 'Every vehicle\'s daily price is multiplied by this first (1.00 = as it is). It moved here from Settings.', 'mhm-rentiva' ) }
			</p>
		</Widget>
	);
}
