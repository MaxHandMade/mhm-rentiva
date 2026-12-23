import { formats } from '../format';
import { buildMonths, buildLegend, describePeriod, formula, monthText, sampleDay } from '../preview';
import { config, fair, previewFor, summer, winter } from '../test-fixtures';

const draft = ( periods ) => ( { draft: { periods }, lookup: null } );
const allDays = ( periods = [ winter, summer, fair ], saved ) => previewFor( draft( periods ), saved ).days;

beforeEach( () => {
	window.mhmRentivaPricingCalendar = config;
} );

describe( 'formats', () => {
	test( 'numbers and money follow the localized settings', () => {
		expect( formats().number( 1.2 ) ).toBe( '1.20' );
		expect( formats().number( 0.125 ) ).toBe( '0.125' );
		expect( formats().money( 1560 ) ).toBe( '1.560,00\u00a0₺' );
		window.mhmRentivaPricingCalendar = { ...config, locale: 'tr-TR' };
		expect( formats().number( 1.2 ) ).toBe( '1,20' );
	} );

	test( 'the effect of a multiplier', () => {
		expect( formats().effect( 1.1 ) ).toBe( '+10%' );
		expect( formats().effect( 0.85 ) ).toBe( '-15%' );
		expect( formats().effect( 1 ) ).toBe( '' );
		expect( formats().effect( null ) ).toBe( '' );
	} );

	test( 'dates use the site format and never shift a day', () => {
		expect( formats().date( '2027-01-03' ) ).toBe( '03.01.2027' );
		const withFormat = ( dateFormat ) => {
			window.mhmRentivaPricingCalendar = { ...config, dateFormat };
			return formats().date( '2027-08-01' );
		};
		expect( withFormat( 'F j, Y' ) ).toBe( 'August 1, 2027' );
		expect( withFormat( 'D, jS M y' ) ).toBe( 'Sun, 1st Aug 27' );
		expect( withFormat( 'j \\d\\e F' ) ).toBe( '1 de August' );
		expect( formats().dayMonth( '02-29' ) ).toBe( '29 February' );
	} );

	test( 'dates are Gregorian in every locale, as the stored ones are', () => {
		window.mhmRentivaPricingCalendar = { ...config, locale: 'fa-IR', dateFormat: 'j F Y' };
		expect( formats().monthName( 6 ) ).toBe( 'ژوئن' );
		expect( formats().dayMonth( '06-01' ) ).toBe( '۱ ژوئن' );
		expect( formats().date( '2027-06-01' ) ).toBe( '1 ژوئن 2027' );
		window.mhmRentivaPricingCalendar = { ...config, locale: 'th' };
		expect( formats().monthYear( '2027-06-01' ) ).toContain( '2027' );
	} );

	test( 'a locale Intl refuses does not break the screen', () => {
		window.mhmRentivaPricingCalendar = { ...config, locale: 'not_a_locale!' };
		expect( () => formats().number( 1.2 ) ).not.toThrow();
	} );
} );

describe( 'preview strip', () => {
	test( '12 months, one segment per run of the same rule', () => {
		const months = buildMonths( allDays() );
		expect( months ).toHaveLength( 12 );
		expect( months[ 0 ].key ).toBe( '2026-12' );
		expect( months[ 0 ].segments ).toHaveLength( 1 );
		const april = months[ 4 ];
		expect( april.segments.map( ( s ) => [ s.first, s.last, s.source ] ) ).toEqual( [
			[ 1, 22, 'none' ], [ 23, 25, 'special' ], [ 26, 30, 'none' ],
		] );
	} );

	test( 'two seasons with the same multiplier stay two segments', () => {
		const a = { ...summer, id: 'p_a', name: 'A', label: 'A', start: '06-01', end: '06-14' };
		const b = { ...summer, id: 'p_b', name: 'B', label: 'B', start: '06-15', end: '06-30' };
		expect( buildMonths( allDays( [ a, b ] ) )[ 6 ].segments ).toHaveLength( 2 );
	} );

	test( 'colour scale by multiplier; special periods and other plugins apart', () => {
		const tone = ( over ) => buildMonths( [ { date: '2027-01-01', kind: 'multiplier', value: 1, period_id: 'x', source: 'range', label: 'X', saved: true, ...over } ] )[ 0 ].segments[ 0 ].tone;
		expect( tone( { value: 0.85 } ) ).toBe( 'lower' );
		expect( tone( { value: 1 } ) ).toBe( 'plain' );
		expect( tone( { value: 1.1 } ) ).toBe( 'raised' );
		expect( tone( { value: 1.3 } ) ).toBe( 'high' );
		expect( tone( { source: 'special', value: 0.5 } ) ).toBe( 'special' );
		expect( tone( { source: 'custom', value: 1.3 } ) ).toBe( 'other' );
		// An amount is not a factor.
		expect( tone( { kind: 'fixed', value: 500 } ) ).toBe( 'other' );
	} );

	test( 'month notes tell what changes inside the month', () => {
		const half = { ...summer, start: '06-15', end: '09-15' };
		const newYear = { ...fair, id: 'p_ny', name: 'New Year', label: 'New Year', start: '2026-12-28', end: '2027-01-03' };
		const inSeason = { ...fair, id: 'tmp_1', name: 'Expo', label: 'Expo', start: '2027-08-12', end: '2027-08-15' };
		const notes = buildMonths( allDays( [ half, fair, newYear, inSeason ] ) ).map( ( m ) => m.notes );
		expect( notes[ 0 ] ).toEqual( [ '28 → New Year' ] );
		expect( notes[ 1 ] ).toEqual( [ '1–3 New Year' ] );
		expect( notes[ 2 ] ).toEqual( [] );
		expect( notes[ 4 ] ).toEqual( [ '23–25 Trade fair' ] );
		expect( notes[ 6 ] ).toEqual( [ '15 → High summer' ] );
		// The season going on after the special period is not a change.
		expect( notes[ 8 ] ).toEqual( [ '12–15 Expo' ] );
		expect( notes[ 9 ] ).toEqual( [ '15 High summer ends' ] );
	} );

	test( 'each month has a text alternative that carries the unsaved mark', () => {
		const edited = { ...fair, multiplier: 1.4 };
		const april = buildMonths( allDays( [ edited ] ) )[ 4 ];
		expect( monthText( april ) ).toEqual( [
			'1–22: No rule ×1.00', '23–25: Trade fair ×1.40, special period (not saved)', '26–30: No rule ×1.00',
		] );
	} );

	test( 'the legend lists what is on the strip, low to high', () => {
		const legend = buildLegend( allDays( [ winter, summer, { ...fair, id: 'tmp_1' } ] ) );
		expect( legend.map( ( l ) => [ l.tone, l.text ] ) ).toEqual( [
			[ 'lower', 'Kış ×0.80' ], [ 'plain', 'No rule ×1.00' ], [ 'high', 'High summer ×1.30' ],
			[ 'special', 'Special period (replaces the season)' ], [ 'unsaved', 'Change that is not saved' ],
		] );
	} );
} );

describe( 'day lookup formula', () => {
	const summerStep = { label: 'Summer', value: 1.3, type: 'period' };
	const saturday = { label: 'Saturday', value: 1.2, type: 'weekday' };

	test( 'price times steps, in order', () => {
		expect( formula( [ summerStep, saturday ], 1000 ) ).toBe( '1.000,00\u00a0₺ × Summer 1.30 × Saturday 1.20' );
	} );

	test( 'a fixed amount stands in for the price', () => {
		expect( formula( [ { label: 'Fair', value: 500, type: 'fixed' }, saturday ], 1000 ) ).toBe( 'Fair 500,00\u00a0₺ × Saturday 1.20' );
	} );
} );

describe( 'what a period in the form does', () => {
	const expo = { id: 'tmp_1', kind: 'special', name: 'Expo', label: 'Expo', start: '2027-08-12', end: '2027-08-15', multiplier: 1.4 };
	const describeIt = ( period, others = [ winter, summer, fair ] ) =>
		describePeriod( allDays( [ ...others, period ] ), allDays( others ), period );

	test( 'inside one season', () => {
		expect( describeIt( expo ) ).toEqual( { days: 4, value: 1.4, seasons: [ { label: 'High summer', value: 1.3 } ], uncovered: false } );
	} );

	test( 'outside every season, and across a season boundary', () => {
		expect( describeIt( { ...expo, start: '2027-10-01', end: '2027-10-01' } ) ).toMatchObject( { days: 1, seasons: [], uncovered: true } );
		expect( describeIt( { ...expo, start: '2027-08-30', end: '2027-09-02' } ) ).toMatchObject( { days: 4, seasons: [ { label: 'High summer' } ], uncovered: true } );
	} );

	test( 'nothing is claimed when the period reaches past the previewed months', () => {
		expect( describeIt( { ...expo, start: '2027-11-29', end: '2027-12-02' } ) ).toBeNull();
		expect( describeIt( { ...expo, start: '2026-10-01', end: '2026-10-02' } ) ).toBeNull();
	} );

	test( 'the sample day: the day looked up if it fits, else the first day the period decides', () => {
		const days = allDays();
		expect( sampleDay( expo, days, '2027-08-14' ) ).toBe( '2027-08-14' );
		expect( sampleDay( expo, days, '2027-01-01' ) ).toBe( '2027-08-12' );
		// A season on a day that a special period decides would show the wrong price.
		const spring = { id: 'tmp_2', kind: 'range', start: '04-23', end: '04-30' };
		expect( sampleDay( spring, days, '2027-04-24' ) ).toBe( '2027-04-26' );
		expect( sampleDay( { ...spring, start: '12-20', end: '01-05' }, days, '' ) ).toBe( '2026-12-20' );
	} );
} );
