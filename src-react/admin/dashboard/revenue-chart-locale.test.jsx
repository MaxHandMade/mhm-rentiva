import { render } from '@testing-library/react';
import Chart from 'chart.js/auto';
import RevenueChart from './components/RevenueChart';

jest.mock( 'chart.js/auto', () => jest.fn( () => ( { destroy: jest.fn() } ) ) );

/**
 * The bookings-value chart numbered its axis in the BROWSER's language
 * (Chart.js's default): an English admin screen on a Turkish browser read
 * "1.200". The admin page's own language (<html lang>) decides, as the
 * Upcoming Operations dates already do.
 */
describe( 'Revenue chart axis numbers follow the admin page language', () => {
	const revenueData = { weekly_total: 1200, daily_data: [ { date: '2026-11-30', revenue: '1200' } ] };

	afterEach( () => {
		document.documentElement.removeAttribute( 'lang' );
		Chart.mockClear();
	} );

	it( 'passes the page language to Chart.js', () => {
		document.documentElement.setAttribute( 'lang', 'en-US' );
		render( <RevenueChart revenueData={ revenueData } currency="$" /> );
		expect( Chart ).toHaveBeenCalledTimes( 1 );
		expect( Chart.mock.calls[ 0 ][ 1 ].options.locale ).toBe( 'en-US' );
	} );

	it( 'falls back to the language-region part of a tag Intl rejects', () => {
		document.documentElement.setAttribute( 'lang', 'pt-PT-ao90' );
		render( <RevenueChart revenueData={ revenueData } currency="$" /> );
		expect( Chart.mock.calls[ 0 ][ 1 ].options.locale ).toBe( 'pt-PT' );
	} );
} );
