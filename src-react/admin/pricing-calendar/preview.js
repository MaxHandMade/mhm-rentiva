/**
 * Reads the server's preview answer for the screen. Rules, dates and prices
 * come from the answer; nothing here calculates a price.
 */
import { __, sprintf } from '@wordpress/i18n';
import { formats } from './format';

/** Above this a season is drawn in the strong colour. */
const RAISED_UP_TO = 1.2;

/**
 * @param {number} value A multiplier.
 * @return {string} The colour step of a season.
 */
export function toneOf( value ) {
	if ( value === 1 ) {
		return 'plain';
	}
	if ( value < 1 ) {
		return 'lower';
	}
	return value <= RAISED_UP_TO ? 'raised' : 'high';
}

function dayTone( { source, kind, value } ) {
	if ( source === 'special' ) {
		return 'special';
	}
	return kind === 'multiplier' && ( source === 'range' || source === 'none' ) ? toneOf( value ) : 'other';
}

const RULE_FIELDS = [ 'source', 'period_id', 'kind', 'value', 'label', 'saved' ];
const sameRule = ( a, b ) => RULE_FIELDS.every( ( field ) => a[ field ] === b[ field ] );

function ruleName( { source, label } ) {
	if ( label !== null ) {
		return label;
	}
	return source === 'none' ? __( 'No rule', 'mhm-rentiva' ) : __( 'Price rule of another plugin', 'mhm-rentiva' );
}

function nameAndValue( rule ) {
	if ( rule.kind === 'fixed' ) {
		return sprintf(
			/* translators: 1: name of a price rule, 2: amount of money. */
			__( '%1$s: %2$s per day', 'mhm-rentiva' ),
			ruleName( rule ),
			formats().money( rule.value )
		);
	}
	return `${ ruleName( rule ) } ×${ formats().number( rule.value ) }`;
}

/**
 * A rule in words, with everything its colour and pattern say.
 *
 * @param {Object} rule A segment or a day of the answer.
 * @return {string} E.g. "Trade fair ×1.40, special period (not saved)".
 */
export function describeRule( rule ) {
	let text = nameAndValue( rule );
	if ( rule.source === 'special' ) {
		/* translators: %s: name and multiplier of a period. */
		text = sprintf( __( '%s, special period', 'mhm-rentiva' ), text );
	}
	if ( ! rule.saved ) {
		/* translators: %s: name and multiplier of a season or special period. */
		text = sprintf( __( '%s (not saved)', 'mhm-rentiva' ), text );
	}
	return text;
}

export const dayRange = ( { first, last } ) => ( first === last ? String( first ) : `${ first }–${ last }` );

/**
 * Short notes on what changes inside a month. A season that covers the whole
 * month, or goes on after a special period, is not a change.
 *
 * @param {Array} segments
 * @return {string[]} One note per change.
 */
function monthNotes( segments ) {
	const notes = [];
	const length = segments[ segments.length - 1 ].last;
	let season = null;
	for ( const segment of segments ) {
		const label = ruleName( segment );
		if ( segment.source === 'special' ) {
			notes.push( segment.last === length && segment.first > 1 ? `${ segment.first } → ${ label }` : `${ dayRange( segment ) } ${ label }` );
			continue;
		}
		if ( season && season.period_id !== segment.period_id ) {
			notes.push(
				segment.source === 'none'
					? sprintf(
						/* translators: 1: day of the month, 2: name of a season. */
						__( '%1$d %2$s ends', 'mhm-rentiva' ),
						season.last,
						ruleName( season )
					)
					: `${ segment.first } → ${ label }`
			);
		}
		season = segment;
	}
	return notes;
}

/**
 * The strip: months of segments, a segment per run of days with one rule.
 *
 * @param {Array} days The answer's `days`.
 * @return {Array<{key: string, date: string, segments: Array, notes: string[]}>} The months in order.
 */
export function buildMonths( days ) {
	const months = [];
	for ( const day of days ) {
		const key = day.date.slice( 0, 7 );
		let month = months[ months.length - 1 ];
		if ( month?.key !== key ) {
			month = { key, date: day.date, segments: [] };
			months.push( month );
		}
		const number = Number( day.date.slice( 8 ) );
		const run = month.segments[ month.segments.length - 1 ];
		if ( run && sameRule( run, day ) ) {
			run.last = number;
		} else {
			month.segments.push( { ...day, tone: dayTone( day ), first: number, last: number } );
		}
	}
	return months.map( ( month ) => ( { ...month, notes: monthNotes( month.segments ) } ) );
}

/**
 * @param {{segments: Array}} month
 * @return {string[]} The month as text, one item per segment.
 */
export const monthText = ( month ) =>
	month.segments.map( ( segment ) => `${ dayRange( segment ) }: ${ describeRule( segment ) }` );

/**
 * @param {Array} days The answer's `days`.
 * @return {Array<{tone: string, text: string}>} What the strip's colours stand for.
 */
export function buildLegend( days ) {
	const seasons = new Map();
	let special = false;
	let unsaved = false;
	for ( const day of days ) {
		const tone = dayTone( day );
		unsaved = unsaved || ! day.saved;
		if ( tone === 'special' ) {
			special = true;
			continue;
		}
		const text = nameAndValue( day );
		if ( ! seasons.has( text ) ) {
			seasons.set( text, { tone, text, order: tone === 'other' ? Infinity : day.value } );
		}
	}
	const legend = [ ...seasons.values() ]
		.sort( ( a, b ) => ( a.order === b.order ? 0 : a.order - b.order ) )
		.map( ( { tone, text } ) => ( { tone, text } ) );
	if ( special ) {
		legend.push( { tone: 'special', text: __( 'Special period (replaces the season)', 'mhm-rentiva' ) } );
	}
	if ( unsaved ) {
		legend.push( { tone: 'unsaved', text: __( 'Change that is not saved', 'mhm-rentiva' ) } );
	}
	return legend;
}

/**
 * @param {{label: string, value: number, type: string}} step
 * @return {string} One factor of a price: "Summer 1.30".
 */
export const stepText = ( { label, value, type } ) =>
	`${ label } ${ type === 'fixed' ? formats().money( value ) : formats().number( value ) }`;

/**
 * How a looked-up price comes about. A fixed amount replaces the daily price.
 *
 * @param {Array<{label: string, value: number, type: string}>} steps
 * @param {number}                                              price The sample daily price.
 * @return {string} E.g. "1,000 × Summer 1.30 × Saturday 1.20".
 */
export function formula( steps, price ) {
	const factors = steps.map( stepText );
	if ( ! steps.some( ( { type } ) => type === 'fixed' ) ) {
		factors.unshift( formats().money( price ) );
	}
	return factors.join( ' × ' );
}

function covers( { kind, start, end }, date ) {
	if ( kind === 'special' ) {
		return start <= date && date <= end;
	}
	const day = date.slice( 5 );
	return start <= end ? start <= day && day <= end : day >= start || day <= end;
}

/**
 * What the period in the form changes, from two answers.
 *
 * @param {Array}  withIt    `days` of the draft with the period.
 * @param {Array}  withoutIt `days` of the draft without it.
 * @param {Object} period
 * @return {{days: number, value: number, seasons: Array<{label: string, value: number}>, uncovered: boolean}|null}
 *         Null when the answers do not show the whole period, or another plugin decides on its days.
 */
export function describePeriod( withIt, withoutIt, period ) {
	const reaches = period.kind === 'range'
		|| ( period.start >= withIt[ 0 ].date && period.end <= withIt[ withIt.length - 1 ].date );
	const own = withIt.filter( ( day ) => day.period_id === period.id );
	if ( ! reaches || ! own.length || own.some( ( day ) => day.kind !== 'multiplier' || day.source !== period.kind ) ) {
		return null;
	}
	const before = new Map( withoutIt.map( ( day ) => [ day.date, day ] ) );
	const seasons = new Map();
	let uncovered = false;
	for ( const { date } of own ) {
		const day = before.get( date );
		if ( day?.source === 'none' ) {
			uncovered = true;
		} else if ( day?.source === 'range' && day.kind === 'multiplier' ) {
			seasons.set( day.period_id, { label: ruleName( day ), value: day.value } );
		} else {
			return null;
		}
	}
	return { days: own.length, value: own[ 0 ].value, seasons: [ ...seasons.values() ], uncovered };
}

/**
 * The day to price as an example for the period in the form.
 *
 * @param {Object} period
 * @param {Array}  days     `days` of the draft without the period.
 * @param {string} lookedUp The day in "Look up a day".
 * @return {string|null} `YYYY-MM-DD`.
 */
export function sampleDay( period, days, lookedUp ) {
	if ( period.kind === 'special' ) {
		return covers( period, lookedUp ) ? lookedUp : period.start;
	}
	const own = days.filter( ( { date, source } ) => source !== 'special' && covers( period, date ) );
	return ( own.find( ( { date } ) => date === lookedUp ) ?? own[ 0 ] )?.date ?? null;
}
