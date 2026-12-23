import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import { getConfig } from '../format';

export default function HowItWorks() {
	return (
		<Widget title={ __( 'How the price is calculated', 'mhm-rentiva' ) } level={ 2 }>
			<ol className="mhm-pricing-calendar__steps">
				<li>{ __( 'The vehicle\'s daily price × the base price multiplier.', 'mhm-rentiva' ) }</li>
				<li>{ __( 'The multiplier of the special period that day is in; otherwise the season\'s; without either 1.00.', 'mhm-rentiva' ) }</li>
				<li>{ __( 'The multiplier of the weekday.', 'mhm-rentiva' ) }</li>
				<li>{ __( 'A rental that crosses into another season adds up each day by its own rule; the deposit and the remaining amount come from that total.', 'mhm-rentiva' ) }</li>
			</ol>
			<p className="mhm-pricing-calendar__help">
				{ createInterpolateElement(
					__( 'The minimum and maximum rental days are booking rules. They stay in <a>Settings › Vehicle Management</a>.', 'mhm-rentiva' ),
					// eslint-disable-next-line jsx-a11y/anchor-has-content -- The translated text inside the tags becomes its content.
					{ a: <a href={ getConfig().vehicleSettingsUrl } /> }
				) }
			</p>
		</Widget>
	);
}
