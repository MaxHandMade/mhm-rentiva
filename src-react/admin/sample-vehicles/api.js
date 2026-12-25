import apiFetch from '@wordpress/api-fetch';
import { createApiClient } from '../../../vendor/mhm/ui-core/src-react/api/createApiClient';

// Page-local, like pricing-calendar/api.js: shared/api/rentiva.js is bundled
// by other screens too, and a key there would change their committed bundles.
const api = createApiClient( '/mhm-rentiva/v1', apiFetch );

export const samplesApi = {
	get: () => api.get( '/sample-vehicles' ),
	// `also`: the changed samples the owner ticked. At most five vehicles go
	// with one call; the answer says how many are left.
	remove: ( also ) => api.del( '/sample-vehicles', { also } ),
};
