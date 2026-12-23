import { __, _n, sprintf } from '@wordpress/i18n';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';
import { formats } from '../format';
import { rich } from '../rich';

const strong = ( text ) => <strong>{ text }</strong>;

/** Which days it takes, and what applied to them before. */
function Coverage( { kind, info } ) {
	const { days, seasons, uncovered } = info;
	const value = formats().number( info.value );

	if ( kind === 'range' ) {
		return sprintf(
			/* translators: 1: number of days, 2: multiplier. */
			_n( 'This season prices %1$d day of the next 12 months with ×%2$s; the weekday multiplier still comes on top.', 'This season prices %1$d days of the next 12 months with ×%2$s; the weekday multiplier still comes on top.', days, 'mhm-rentiva' ),
			days,
			value
		);
	}
	if ( seasons.length === 0 ) {
		return sprintf(
			/* translators: 1: number of days, 2: multiplier. */
			_n( 'This %1$d day is in no season. After saving, ×%2$s applies; the weekday multiplier still comes on top.', 'These %1$d days are in no season. After saving, ×%2$s applies; the weekday multiplier still comes on top.', days, 'mhm-rentiva' ),
			days,
			value
		);
	}
	if ( seasons.length === 1 && ! uncovered ) {
		return rich(
			sprintf(
				/* translators: 1: number of days, 2: multiplier of the special period, 3: multiplier of the season. <season/> is the season's name. */
				_n( 'This %1$d day is in the season <season/>. After saving, this period\'s ×%2$s applies instead of ×%3$s; the weekday multiplier still comes on top.', 'These %1$d days are in the season <season/>. After saving, this period\'s ×%2$s applies instead of ×%3$s; the weekday multiplier still comes on top.', days, 'mhm-rentiva' ),
				days,
				value,
				formats().number( seasons[ 0 ].value )
			),
			{ season: strong( seasons[ 0 ].label ) }
		);
	}
	return rich(
		uncovered
			? sprintf(
				/* translators: 1: number of days, 2: multiplier. <seasons/> is a season's name or a list of them. */
				__( 'Some of these %1$d days are in <seasons/>, the others in no season. After saving, this period\'s ×%2$s applies to all of them; the weekday multiplier still comes on top.', 'mhm-rentiva' ),
				days,
				value
			)
			: sprintf(
				/* translators: 1: number of days, 2: multiplier. <seasons/> is a list of season names. */
				__( 'These %1$d days are in <seasons/>. After saving, this period\'s ×%2$s applies to all of them; the weekday multiplier still comes on top.', 'mhm-rentiva' ),
				days,
				value
			),
		{ seasons: strong( formats().list( seasons.map( ( { label } ) => label ) ) ) }
	);
}

function Example( { lookup, price } ) {
	const { fullDate, money } = formats();
	const now = lookup.saved && money( lookup.saved.total );
	const next = money( lookup.draft.total );
	const values = { day: fullDate( lookup.date ), price: money( price ), total: strong( next ), now };
	if ( now === null ) {
		/* translators: <day/> is a date, <price/> and <total/> are prices. */
		return rich( __( 'Example: on <day/> a vehicle at <price/> per day costs <total/>.', 'mhm-rentiva' ), values );
	}
	return now === next
		/* translators: <day/> is a date, <price/> and <total/> are prices. */
		? rich( __( 'Example: on <day/> a vehicle at <price/> per day costs <total/>, the same as now.', 'mhm-rentiva' ), values )
		/* translators: <day/> is a date, <price/>, <total/> and <now/> are prices. */
		: rich( __( 'Example: on <day/> a vehicle at <price/> per day costs <total/> instead of <now/>.', 'mhm-rentiva' ), values );
}

/**
 * What saving the period in the form would change, from preview answers.
 *
 * @param {Object}      props
 * @param {string}      props.kind
 * @param {boolean}     props.enabled The draft's switch.
 * @param {Object|null} props.info    Result of describePeriod().
 * @param {Object|null} props.lookup  The answer's `lookup` for the example day.
 * @param {number}      props.price   The sample daily price.
 */
export default function PeriodInfo( { kind, enabled, info, lookup, price } ) {
	if ( ! info && ! lookup ) {
		return null;
	}
	return (
		<Notice tone="info">
			{ info && <><Coverage kind={ kind } info={ info } />{ ' ' }</> }
			{ ! enabled && __( 'Season and special period prices are switched off, so no price changes until you switch them on.', 'mhm-rentiva' ) }
			{ enabled && lookup && <Example lookup={ lookup } price={ price } /> }
		</Notice>
	);
}
