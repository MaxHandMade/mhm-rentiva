export const config = {
	currency: { currency: 'TRY', symbol: '₺', position: 'right_space', decimals: 2, decimalSeparator: ',', thousandSeparator: '.' },
	dateFormat: 'd.m.Y',
	locale: 'en-GB',
	today: '2026-12-23',
	week: {
		startsOn: 1,
		days: [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ].map(
			( name, i ) => ( { iso: i + 1, name, short: name.slice( 0, 3 ) } )
		),
	},
	vehicleSettingsUrl: 'http://example.test/settings',
};

export const winter = { id: 'p_00000001', kind: 'range', name: 'Winter', preset: 'winter', part: 1, start: '12-01', end: '02-29', multiplier: 0.8, label: 'Kış' };
export const summer = { id: 'p_00000002', kind: 'range', name: 'High summer', start: '06-01', end: '08-31', multiplier: 1.3, label: 'High summer' };
export const fair = { id: 'p_00000003', kind: 'special', name: 'Trade fair', start: '2027-04-23', end: '2027-04-25', multiplier: 1.25, label: 'Trade fair' };

/**
 * A GET answer.
 *
 * @param {Object} over Fields to replace.
 */
export const answer = ( over = {} ) => ( {
	revision: 'a'.repeat( 32 ),
	enabled: true,
	base_multiplier: 1,
	weekdays: { 1: 1, 2: 1, 3: 1, 4: 1, 5: 1, 6: 1.2, 7: 1.2 },
	periods: [ winter, summer, fair ],
	extensions: {},
	notices: { welcome: null, missing: false, corrupt: false },
	...over,
} );

const inRange = ( period, date ) => {
	if ( period.kind === 'special' ) {
		return date >= period.start && date <= period.end;
	}
	const day = date.slice( 5 );
	return period.start <= period.end
		? day >= period.start && day <= period.end
		: day >= period.start || day <= period.end;
};

/**
 * A preview answer for a draft: 12 months from 2026-12-01, as the server's.
 *
 * @param {Object} request        The preview request.
 * @param {Object} request.draft  The calendar.
 * @param {Object} request.lookup The day looked up, or null.
 * @param {Array}  savedPeriods   Periods that count as saved.
 */
export const previewFor = ( { draft, lookup }, savedPeriods = [ winter, summer, fair ] ) => {
	const days = [];
	for ( let i = 0; i < 365; i++ ) {
		const date = new Date( Date.UTC( 2026, 11, 1 + i ) ).toISOString().slice( 0, 10 );
		const rule = draft.periods.find( ( p ) => p.kind === 'special' && inRange( p, date ) )
			|| draft.periods.find( ( p ) => p.kind === 'range' && inRange( p, date ) );
		const stored = rule && savedPeriods.find( ( p ) => p.id === rule.id );
		days.push( rule
			? { date, kind: 'multiplier', value: rule.multiplier, period_id: rule.id, source: rule.kind, label: stored?.label ?? rule.name, saved: !! stored && stored.multiplier === rule.multiplier }
			: { date, kind: 'multiplier', value: 1, period_id: null, source: 'none', label: null, saved: true } );
	}
	return {
		days,
		lookup: lookup && {
			date: lookup.date,
			weekday_label: 'Saturday',
			draft: { steps: [ { label: 'High summer', value: 1.3, type: 'period' }, { label: 'Saturday', value: 1.2, type: 'weekday' } ], total: 1560 },
			saved: { steps: [ { label: 'High summer', value: 1.3, type: 'period' }, { label: 'Saturday', value: 1.2, type: 'weekday' } ], total: 1560 },
			if_enabled: null,
		},
	};
};

/**
 * A REST error as apiFetch rejects with.
 *
 * @param {number} status  HTTP status.
 * @param {string} code    Error code.
 * @param {string} message Error message.
 * @param {Array}  fields  Field errors.
 */
export const restError = ( status, code, message, fields ) => ( { code, message, data: { status, ...( fields ? { fields } : {} ) } } );
