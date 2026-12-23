import { createFormatter } from '../../../vendor/mhm/ui-core/src-react/format';

/** The page's localized data. Read on use: a test sets it after the import. */
export const getConfig = () => window.mhmRentivaPricingCalendar ?? {};

/**
 * @param {string} locale
 * @return {string|undefined} The locale, or undefined (the browser's) when Intl does not take it.
 */
function safeLocale( locale ) {
	try {
		return Intl.getCanonicalLocales( locale )[ 0 ];
	} catch ( e ) {
		return undefined;
	}
}

// A calendar day as a UTC instant, so that no time zone can shift it.
const toDate = ( ymd ) => new Date( `${ ymd }T00:00:00Z` );

function ordinal( day ) {
	if ( day % 100 > 10 && day % 100 < 14 ) {
		return 'th';
	}
	return [ 'th', 'st', 'nd', 'rd' ][ day % 10 ] ?? 'th';
}

function createFormats( config ) {
	const locale = safeLocale( config.locale );
	const currency = config.currency ?? {};
	const symbol = currency.symbol ?? '';
	const { fmtMoney } = createFormatter( {
		decimalSep: currency.decimalSeparator,
		thousandSep: currency.thousandSeparator,
		numDecimals: currency.decimals,
		currencyPosition: currency.position,
	} );
	const numbers = new Intl.NumberFormat( locale, { minimumFractionDigits: 2, maximumFractionDigits: 6 } );
	const limits = new Intl.NumberFormat( locale );
	const percents = new Intl.NumberFormat( locale, { style: 'percent', maximumFractionDigits: 2, signDisplay: 'exceptZero' } );
	const lists = new Intl.ListFormat( locale, { type: 'conjunction' } );
	// Some locales have another calendar of their own; stored dates are Gregorian.
	const dates = ( options ) => {
		const format = new Intl.DateTimeFormat( locale, { ...options, calendar: 'gregory', timeZone: 'UTC' } );
		return ( ymd ) => format.format( toDate( ymd ) );
	};
	const month = dates( { month: 'long' } );
	const dayMonth = dates( { day: 'numeric', month: 'long' } );

	// With the day beside it: some languages inflect the month name then.
	const datePart = ( ymd, options, type ) =>
		new Intl.DateTimeFormat( locale, { day: 'numeric', year: 'numeric', ...options, calendar: 'gregory', timeZone: 'UTC' } )
			.formatToParts( toDate( ymd ) )
			.find( ( part ) => part.type === type )?.value ?? '';

	const phpDate = ( ymd ) => {
		const [ year, monthNumber, day ] = ymd.split( '-' );
		const tokens = {
			d: () => day,
			j: () => String( Number( day ) ),
			S: () => ordinal( Number( day ) ),
			D: () => datePart( ymd, { weekday: 'short' }, 'weekday' ),
			l: () => datePart( ymd, { weekday: 'long' }, 'weekday' ),
			m: () => monthNumber,
			n: () => String( Number( monthNumber ) ),
			M: () => datePart( ymd, { month: 'short' }, 'month' ),
			F: () => datePart( ymd, { month: 'long' }, 'month' ),
			Y: () => year,
			y: () => year.slice( -2 ),
		};
		return ( config.dateFormat || 'Y-m-d' ).replace( /\\(.)|[a-z]/gi, ( char, escaped ) => escaped ?? tokens[ char ]?.() ?? char );
	};

	return {
		symbol,
		number: ( value ) => numbers.format( value ),
		/* A limit in a sentence, without the decimals a multiplier has. */
		limit: ( value ) => limits.format( value ),
		money: ( value ) => fmtMoney( value, symbol ),
		// What a multiplier does to the price: "+10%", or '' when nothing.
		effect: ( value ) => ( value === null || value === 1 ? '' : percents.format( value - 1 ) ),
		list: ( items ) => lists.format( items ),
		// The site's date format.
		date: phpDate,
		// `MM-DD`, in a leap year so that 29 February exists.
		dayMonth: ( monthDay ) => dayMonth( `2028-${ monthDay }` ),
		monthName: ( number ) => month( `2028-${ String( number ).padStart( 2, '0' ) }-01` ),
		monthShort: dates( { month: 'short' } ),
		monthYear: dates( { month: 'long', year: 'numeric' } ),
		longDate: dates( { day: 'numeric', month: 'long', year: 'numeric' } ),
		fullDate: dates( { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } ),
	};
}

let cache = null;

/** @return {Object} The formatters for the page's current settings. */
export function formats() {
	const config = getConfig();
	if ( cache?.config !== config ) {
		cache = { config, formatters: createFormats( config ) };
	}
	return cache.formatters;
}
