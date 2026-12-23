import { useCallback, useEffect, useReducer } from '@wordpress/element';
import { Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import CalendarScreen from './components/CalendarScreen';
import { pricingApi } from './api';
import { errorMessage, initialState, reducer } from './state';

export default function App() {
	const [ state, dispatch ] = useReducer( reducer, initialState );

	const load = useCallback( async () => {
		dispatch( { type: 'loading' } );
		try {
			dispatch( { type: 'loaded', answer: await pricingApi.get() } );
		} catch ( error ) {
			dispatch( { type: 'loadFailed', message: errorMessage( error ) } );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( state.status === 'ready' ) {
		return <CalendarScreen state={ state } dispatch={ dispatch } />;
	}
	return (
		<div className="mhm-pricing-calendar mhmui-admin mhmui-admin-page">
			{ state.status === 'error' ? (
				<>
					<Notice tone="danger">{ state.loadError }</Notice>
					<Button onClick={ load }>{ __( 'Try again', 'mhm-rentiva' ) }</Button>
				</>
			) : (
				<p role="status">
					<Spinner />
					<span className="screen-reader-text">{ __( 'Loading the pricing calendar…', 'mhm-rentiva' ) }</span>
				</p>
			) }
		</div>
	);
}
