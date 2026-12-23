import { __ } from '@wordpress/i18n';
import FieldErrors, { errorProps } from './FieldErrors';
import { SWITCH_ID } from '../ids';

export default function SwitchRow( { enabled, wasOff, messages, onChange } ) {
	const helpId = `${ SWITCH_ID }-help`;
	const errorsId = `${ SWITCH_ID }-errors`;
	let note = __( 'Vehicle cards without dates show the base price; a search with dates and the booking form show the real price.', 'mhm-rentiva' );
	if ( ! enabled ) {
		note = wasOff
			? __( 'Season prices were off in your previous settings and stayed off. The preview shows what happens if you switch them on.', 'mhm-rentiva' )
			: __( 'The preview shows what happens if you switch them on.', 'mhm-rentiva' );
	}

	return (
		<div className="mhm-pricing-calendar__switch mhmui-section">
			<div className="mhm-pricing-calendar__switch-field">
				<input
					id={ SWITCH_ID }
					type="checkbox"
					checked={ enabled }
					onChange={ ( event ) => onChange( event.target.checked ) }
					{ ...errorProps( errorsId, messages, helpId ) }
				/>
				<div>
					<label htmlFor={ SWITCH_ID }>{ __( 'Apply season and special period prices', 'mhm-rentiva' ) }</label>
					<p id={ helpId } className="mhm-pricing-calendar__help">
						{ __( 'While this is off, seasons and special periods are ignored (not deleted). Weekday multipliers always apply.', 'mhm-rentiva' ) }
					</p>
					<FieldErrors id={ errorsId } messages={ messages } />
				</div>
			</div>
			<p className="mhm-pricing-calendar__switch-note">{ note }</p>
		</div>
	);
}
