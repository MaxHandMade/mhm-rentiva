import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import { formats } from '../format';
import { buildLegend, buildMonths, dayRange, describeRule, monthText } from '../preview';

/** Notes beyond this would make one month much taller than the others. */
const MAX_NOTES = 3;

function MonthNotes( { notes } ) {
	const shown = notes.slice( 0, MAX_NOTES );
	return (
		<span className="mhm-pricing-calendar__month-notes" aria-hidden="true">
			{ shown.map( ( note ) => <span key={ note }>{ note }</span> ) }
			{ notes.length > MAX_NOTES && (
				<span>
					{ sprintf(
						/* translators: %d: number of further changes in a month. */
						__( '+%d more', 'mhm-rentiva' ),
						notes.length - MAX_NOTES
					) }
				</span>
			) }
		</span>
	);
}

/**
 * 12 months of price rules, a coloured segment per run of days. The bars are
 * images with a text alternative; the same text opens below for anyone who
 * cannot tell the colours apart or has no mouse to hover.
 *
 * @param {Object} props
 * @param {Array}  props.days     The preview answer's `days`; null before the first answer.
 * @param {string} props.status   Status of the latest preview request.
 * @param {string} props.message  Why the latest request failed.
 * @param {Object} props.children The day lookup.
 */
export default function PreviewStrip( { days, status, message, children } ) {
	const { monthShort, monthYear } = formats();
	const months = useMemo( () => ( days ? buildMonths( days ) : [] ), [ days ] );
	const legend = useMemo( () => ( days ? buildLegend( days ) : [] ), [ days ] );
	const title = months.length
		? sprintf(
			/* translators: 1: first month, 2: last month of the preview, both with the year. */
			__( 'Preview: %1$s – %2$s', 'mhm-rentiva' ),
			monthYear( months[ 0 ].date ),
			monthYear( months[ months.length - 1 ].date )
		)
		: __( 'Preview', 'mhm-rentiva' );

	return (
		<Widget title={ title } subtitle={ __( 'Which rule prices each day', 'mhm-rentiva' ) } level={ 2 }>
			{ status === 'failed' && <Notice tone="danger">{ message }</Notice> }
			{ status === 'invalid' && days && (
				<p className="mhm-pricing-calendar__help">
					{ __( 'A value is empty or not valid. The preview shows the last valid calendar.', 'mhm-rentiva' ) }
				</p>
			) }
			{ status === 'waiting' && ! days && (
				<p className="mhm-pricing-calendar__muted" role="status">{ __( 'Loading…', 'mhm-rentiva' ) }</p>
			) }
			{ months.length > 0 && (
				<>
					<ul className="mhm-pricing-calendar__months" aria-label={ __( 'Months', 'mhm-rentiva' ) }>
						{ months.map( ( month ) => (
							<li key={ month.key } className="mhm-pricing-calendar__month">
								<span className="mhm-pricing-calendar__month-name" aria-hidden="true">{ monthShort( month.date ) }</span>
								<div
									className="mhm-pricing-calendar__bar"
									role="img"
									aria-label={ sprintf(
										/* translators: 1: month and year, 2: list of days with their price rules. */
										__( '%1$s: %2$s', 'mhm-rentiva' ),
										monthYear( month.date ),
										monthText( month ).join( '; ' )
									) }
								>
									{ month.segments.map( ( segment ) => (
										<span
											key={ segment.first }
											className={ `mhm-pricing-calendar__segment is-${ segment.tone }${ segment.saved ? '' : ' is-unsaved' }` }
											style={ { flexGrow: segment.last - segment.first + 1 } }
											title={ `${ dayRange( segment ) }: ${ describeRule( segment ) }` }
										/>
									) ) }
								</div>
								<MonthNotes notes={ month.notes } />
							</li>
						) ) }
					</ul>
					<ul className="mhm-pricing-calendar__legend" aria-label={ __( 'Colours', 'mhm-rentiva' ) }>
						{ legend.map( ( { tone, text } ) => (
							<li key={ text }>
								<span className={ `mhm-pricing-calendar__swatch is-${ tone }` } aria-hidden="true" /> { text }
							</li>
						) ) }
					</ul>
					<details className="mhm-pricing-calendar__as-text">
						<summary>{ __( 'Show the preview as text', 'mhm-rentiva' ) }</summary>
						<dl>
							{ months.map( ( month ) => (
								<div key={ month.key }>
									<dt>{ monthYear( month.date ) }</dt>
									{ monthText( month ).map( ( line ) => <dd key={ line }>{ line }</dd> ) }
								</div>
							) ) }
						</dl>
					</details>
				</>
			) }
			{ children }
		</Widget>
	);
}
