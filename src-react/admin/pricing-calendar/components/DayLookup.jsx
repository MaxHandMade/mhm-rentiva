import { __, sprintf } from '@wordpress/i18n';
import FieldErrors, { errorProps } from './FieldErrors';
import NumberInput from './NumberInput';
import { formats } from '../format';
import { formula, stepText } from '../preview';
import { rich } from '../rich';

const DATE_ID = 'mhm-pricing-calendar-lookup-date';
const PRICE_ID = 'mhm-pricing-calendar-lookup-price';

/**
 * What switching the period prices on would make of the price.
 *
 * @param {Object} lookup The answer's `lookup`, with `if_enabled`.
 * @param {number} price  The sample daily price.
 * @return {string} In brackets.
 */
function ifEnabledText( lookup, price ) {
	const { draft, if_enabled: ifEnabled } = lookup;
	const { money } = formats();
	const periods = ifEnabled.steps.filter( ( { type } ) => type === 'period' );
	if ( periods.length ) {
		return sprintf(
			/* translators: 1: name and multiplier of a season or special period, 2: price. */
			__( '(if switched on: × %1$s = %2$s)', 'mhm-rentiva' ),
			periods.map( stepText ).join( ' × ' ),
			money( ifEnabled.total )
		);
	}
	if ( money( ifEnabled.total ) === money( draft.total ) ) {
		return __( '(the same if switched on)', 'mhm-rentiva' );
	}
	return sprintf(
		/* translators: 1: how the price is made up, 2: price. */
		__( '(if switched on: %1$s = %2$s)', 'mhm-rentiva' ),
		formula( ifEnabled.steps, price ),
		money( ifEnabled.total )
	);
}

function Sentence( { lookup, price } ) {
	const { longDate, money } = formats();
	const { draft, saved, if_enabled: ifEnabled } = lookup;
	const values = {
		day: (
			<strong>
				{ sprintf(
					/* translators: 1: date, 2: weekday. */
					__( '%1$s, %2$s:', 'mhm-rentiva' ),
					longDate( lookup.date ),
					lookup.weekday_label
				) }
			</strong>
		),
		formula: formula( draft.steps, price ),
		total: <strong>{ money( draft.total ) }</strong>,
	};
	const plain = draft.steps.length === 0;
	let text;
	if ( ifEnabled ) {
		text = plain
			/* translators: <day/> is a date with a colon, <total/> a price. */
			? __( '<day/> season prices are off: <total/>', 'mhm-rentiva' )
			/* translators: <day/> is a date with a colon, <formula/> how the price is made up, <total/> the price. */
			: __( '<day/> season prices are off: <formula/> = <total/>', 'mhm-rentiva' );
	} else {
		text = plain
			/* translators: <day/> is a date with a colon, <total/> a price. */
			? __( '<day/> nothing changes the price: <total/>', 'mhm-rentiva' )
			/* translators: <day/> is a date with a colon, <formula/> how the price is made up, <total/> the price. */
			: __( '<day/> <formula/> = <total/>', 'mhm-rentiva' );
	}

	return (
		<>
			{ rich( text, values ) }
			{ ifEnabled && <span className="mhm-pricing-calendar__muted"> { ifEnabledText( lookup, price ) }</span> }
			{ saved && money( saved.total ) !== money( draft.total ) && (
				<span className="mhm-pricing-calendar__muted">
					{ ' ' }
					{ sprintf(
						/* translators: %s: the price under the stored calendar. */
						__( '(not saved; now %s)', 'mhm-rentiva' ),
						money( saved.total )
					) }
				</span>
			) }
		</>
	);
}

/**
 * The price of one day for a sample daily price, from the preview answer.
 *
 * @param {Object}      props
 * @param {string}      props.date    `YYYY-MM-DD`, or '' while it is empty.
 * @param {number|null} props.price
 * @param {Function}    props.onDate
 * @param {Function}    props.onPrice
 * @param {Object}      props.preview Result of usePreview().
 */
export default function DayLookup( { date, price, onDate, onPrice, preview } ) {
	const { symbol } = formats();
	const errors = ( field ) => preview.fields.filter( ( { path } ) => path === `lookup.${ field }` ).map( ( { message } ) => message );
	const dateErrors = errors( 'date' );
	const priceErrors = errors( 'daily_price' );

	return (
		<div className="mhm-pricing-calendar__lookup">
			<div className="mhm-pricing-calendar__field">
				<label htmlFor={ DATE_ID }>{ __( 'Look up a day', 'mhm-rentiva' ) }</label>
				<input
					id={ DATE_ID }
					type="date"
					className="mhm-pricing-calendar__input"
					value={ date }
					onChange={ ( event ) => onDate( event.target.value ) }
					{ ...errorProps( `${ DATE_ID }-errors`, dateErrors ) }
				/>
				<FieldErrors id={ `${ DATE_ID }-errors` } messages={ dateErrors } />
			</div>
			<div className="mhm-pricing-calendar__field">
				<label htmlFor={ PRICE_ID }>
					{ sprintf(
						/* translators: %s: currency symbol. */
						__( 'Sample daily price (%s)', 'mhm-rentiva' ),
						symbol
					) }
				</label>
				<NumberInput
					id={ PRICE_ID }
					min="0"
					step="any"
					value={ price }
					toText={ String }
					onChange={ onPrice }
					{ ...errorProps( `${ PRICE_ID }-errors`, priceErrors ) }
				/>
				<FieldErrors id={ `${ PRICE_ID }-errors` } messages={ priceErrors } />
			</div>
			<p className="mhm-pricing-calendar__lookup-answer" aria-live="polite">
				{ date && price !== null && preview.answer?.lookup && (
					<Sentence lookup={ preview.answer.lookup } price={ preview.request.lookup.daily_price } />
				) }
			</p>
		</div>
	);
}
