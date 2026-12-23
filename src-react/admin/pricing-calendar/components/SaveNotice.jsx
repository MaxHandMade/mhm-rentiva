import { __ } from '@wordpress/i18n';
import ConfirmButton from '../../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';

/**
 * How the last save went, with the messages that have no place of their own
 * on the screen.
 *
 * @param {Object}   props
 * @param {Object}   props.notice    `{ tone, message, conflict }` or null.
 * @param {string[]} props.details
 * @param {Function} props.onDismiss
 * @param {Function} props.onReload  Returns a promise.
 */
export default function SaveNotice( { notice, details, onDismiss, onReload } ) {
	if ( ! notice ) {
		return null;
	}
	if ( notice.conflict ) {
		// The kit's Notice wraps its content in a paragraph, which cannot hold
		// the confirmation; the markup is the same.
		return (
			<div className="notice notice-error mhmui-notice mhmui-notice--danger" role="status">
				<p>{ notice.message }</p>
				<ConfirmButton
					label={ __( 'Reload', 'mhm-rentiva' ) }
					confirmText={ __( 'Reload the calendar? Your unsaved changes will be lost.', 'mhm-rentiva' ) }
					confirmLabel={ __( 'Discard and reload', 'mhm-rentiva' ) }
					cancelLabel={ __( 'Cancel', 'mhm-rentiva' ) }
					busyText={ __( 'Loading…', 'mhm-rentiva' ) }
					size="compact"
					onConfirm={ onReload }
				/>
			</div>
		);
	}
	const isSuccess = notice.tone === 'success';
	return (
		<Notice
			tone={ notice.tone }
			onDismiss={ isSuccess ? onDismiss : undefined }
			dismissLabel={ __( 'Dismiss this notice', 'mhm-rentiva' ) }
		>
			{ notice.message }
			{ details.map( ( detail, index ) => <span key={ index } className="mhm-pricing-calendar__detail">{ detail }</span> ) }
		</Notice>
	);
}
