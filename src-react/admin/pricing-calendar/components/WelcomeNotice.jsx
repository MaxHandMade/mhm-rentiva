import { __ } from '@wordpress/i18n';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';

/** Shown once after the update that moved the old price settings here. */
export default function WelcomeNotice( { onDismiss } ) {
	return (
		<Notice tone="success" onDismiss={ onDismiss } dismissLabel={ __( 'Dismiss this notice', 'mhm-rentiva' ) }>
			<strong>{ __( 'The pricing calendar is here.', 'mhm-rentiva' ) }</strong>{ ' ' }
			{ __( 'Your seasons and your weekend multiplier were moved here; no price changed. You can now set seasons to the day and add special periods for one-time dates such as a holiday or a trade fair.', 'mhm-rentiva' ) }
		</Notice>
	);
}
