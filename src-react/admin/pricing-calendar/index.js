import './pricing-calendar.css';
import domReady from '@wordpress/dom-ready';
import { createRoot } from '@wordpress/element';
import ErrorBoundary from '../../shared/components/ErrorBoundary';
import App from './App';

// After every footer script: an extension's columns are then registered
// before the first render.
domReady( () => {
	const container = document.getElementById( 'mhm-pricing-calendar-root' );
	if ( container ) {
		createRoot( container ).render(
			<ErrorBoundary>
				<App />
			</ErrorBoundary>
		);
	}
} );
