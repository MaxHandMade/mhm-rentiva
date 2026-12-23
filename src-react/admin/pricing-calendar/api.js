import apiFetch from '@wordpress/api-fetch';
import { createApiClient } from '../../../vendor/mhm/ui-core/src-react/api/createApiClient';

// Page-local, like contact-messages/api.js: shared/api/rentiva.js is bundled
// by other screens too, and a key there would change their committed bundles.
const NAMESPACE = '/mhm-rentiva/v1';
const api = createApiClient( NAMESPACE, apiFetch );

export const pricingApi = {
	get: () => api.get( '/pricing-calendar' ),
	// The shared client has no PUT.
	save: ( calendar ) => apiFetch( { path: `${ NAMESPACE }/pricing-calendar`, method: 'PUT', data: calendar } ),
	preview: ( request ) => api.post( '/pricing-calendar/preview', request ),
	dismissWelcome: () => api.post( '/pricing-calendar/welcome-dismiss' ),
};
