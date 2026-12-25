import './sample-vehicles.css';
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import ErrorBoundary from '../../shared/components/ErrorBoundary';
import SampleVehiclesPage from './SampleVehiclesPage';

domReady( () => {
	const container = document.getElementById( 'mhm-sample-vehicles-root' );
	if ( container ) {
		createRoot( container ).render(
			<ErrorBoundary>
				<SampleVehiclesPage />
			</ErrorBoundary>
		);
	}
} );
