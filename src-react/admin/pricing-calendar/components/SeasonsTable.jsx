import { __, _n, sprintf } from '@wordpress/i18n';
import DataTable from '../../../../vendor/mhm/ui-core/src-react/components/DataTable';
import StatusBadge from '../../../../vendor/mhm/ui-core/src-react/components/StatusBadge';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import { AddButton, CellValue, EmptyState, ExtensionCells, ExtensionHeads, extensionNotes, RowActions, shownName } from './PeriodRows';
import { formats } from '../format';
import { toneOf } from '../preview';
import { isUnsaved } from '../state';

const DAYS_IN_MONTH = [ 31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];

/**
 * The months no season touches, and whether other days are left out too.
 *
 * @param {Array} seasons
 * @return {{months: number[], otherDays: boolean}} Months count from 1.
 */
function daysWithoutSeason( seasons ) {
	const months = [];
	let otherDays = false;
	DAYS_IN_MONTH.forEach( ( length, i ) => {
		let free = 0;
		for ( let day = 1; day <= length; day++ ) {
			const date = `${ String( i + 1 ).padStart( 2, '0' ) }-${ String( day ).padStart( 2, '0' ) }`;
			const covered = seasons.some( ( { start, end } ) =>
				start <= end ? start <= date && date <= end : date >= start || date <= end
			);
			free += covered ? 0 : 1;
		}
		if ( free === length ) {
			months.push( i + 1 );
		} else if ( free > 0 ) {
			otherDays = true;
		}
	} );
	return { months, otherDays };
}

function TableNote( { seasons, columns } ) {
	const { dayMonth, list, monthName } = formats();
	const { months, otherDays } = daysWithoutSeason( seasons );
	const names = list( months.map( monthName ) );
	const notes = [];
	if ( months.length && otherDays ) {
		notes.push( sprintf(
			/* translators: %s: list of months. */
			__( '%s and some other days are in no season: vehicles are rented at their daily price then.', 'mhm-rentiva' ),
			names
		) );
	} else if ( months.length ) {
		notes.push( sprintf(
			/* translators: %s: one month or a list of months. */
			_n( '%s is in no season: vehicles are rented at their daily price then.', '%s are in no season: vehicles are rented at their daily price then.', months.length, 'mhm-rentiva' ),
			names
		) );
	} else if ( otherDays ) {
		notes.push( __( 'Some days are in no season: vehicles are rented at their daily price then.', 'mhm-rentiva' ) );
	}
	for ( const season of seasons.filter( ( { start, end } ) => start > end ) ) {
		notes.push( sprintf(
			/* translators: 1: season name, 2: its first day, 3: its last day. */
			__( '%1$s passes New Year (%2$s → %3$s).', 'mhm-rentiva' ),
			shownName( season ),
			dayMonth( season.start ),
			dayMonth( season.end )
		) );
	}
	if ( seasons.some( ( { end } ) => end === '02-29' ) ) {
		notes.push( sprintf(
			/* translators: 1: 29 February, 2: 28 February. */
			__( 'A season that ends on %1$s ends on %2$s in other years than leap years.', 'mhm-rentiva' ),
			dayMonth( '02-29' ),
			dayMonth( '02-28' )
		) );
	}
	notes.push( ...extensionNotes( columns ) );
	return notes.length > 0 && <p className="mhm-pricing-calendar__table-note">{ notes.join( ' ' ) }</p>;
}

const never = () => false;

export default function SeasonsTable( { periods, savedPeriods, errors, columns, asks = never, onAdd, onEdit, onDelete } ) {
	const { dayMonth, effect, number } = formats();
	const datesLabel = __( 'Dates (every year)', 'mhm-rentiva' );
	const multiplierLabel = __( 'Multiplier', 'mhm-rentiva' );
	const effectLabel = __( 'Effect', 'mhm-rentiva' );

	return (
		<Widget
			title={ __( 'Seasons', 'mhm-rentiva' ) }
			subtitle={ __( 'Repeat every year. Seasons cannot overlap.', 'mhm-rentiva' ) }
			level={ 2 }
		>
			{ periods.length === 0 ? (
				<EmptyState title={ __( 'No seasons yet.', 'mhm-rentiva' ) } kind="range" asks={ asks } onAdd={ onAdd }>
					{ __( 'Give parts of the year their own multiplier, for example high summer. On other days vehicles are rented at their daily price.', 'mhm-rentiva' ) }
				</EmptyState>
			) : (
				<>
					<div className="mhmui-toolbar mhm-pricing-calendar__toolbar">
						<AddButton kind="range" asks={ asks } onAdd={ onAdd } />
					</div>
					<DataTable caption={ __( 'Seasons', 'mhm-rentiva' ) } captionHidden layout="stack" footer={ <TableNote seasons={ periods } columns={ columns } /> }>
						<thead>
							<tr>
								<th scope="col">{ __( 'Season', 'mhm-rentiva' ) }</th>
								<th scope="col">{ datesLabel }</th>
								<th scope="col" className="mhmui-table__num">{ multiplierLabel }</th>
								<th scope="col" className="mhmui-table__num">{ effectLabel }</th>
								<ExtensionHeads columns={ columns } />
								<th scope="col"><span className="screen-reader-text">{ __( 'Actions', 'mhm-rentiva' ) }</span></th>
							</tr>
						</thead>
						<tbody>
							{ periods.map( ( period, index ) => (
								<tr key={ period.id }>
									<th scope="row" className="mhmui-table__primary">
										<CellValue id={ period.id } cell="name" errors={ errors }>
											<span className={ `mhm-pricing-calendar__swatch is-${ toneOf( period.multiplier ) }` } aria-hidden="true" />{ ' ' }
											{ shownName( period ) }{ ' ' }
											{ isUnsaved( period, savedPeriods ) && <StatusBadge tone="warning">{ __( 'Not saved', 'mhm-rentiva' ) }</StatusBadge> }
										</CellValue>
									</th>
									<td data-label={ datesLabel }>
										<CellValue id={ period.id } cell="dates" errors={ errors }>
											{ `${ dayMonth( period.start ) } → ${ dayMonth( period.end ) }` }
										</CellValue>
									</td>
									<td className="mhmui-table__num" data-label={ multiplierLabel }>
										<CellValue id={ period.id } cell="multiplier" errors={ errors }>{ `×${ number( period.multiplier ) }` }</CellValue>
									</td>
									<td className="mhmui-table__num" data-label={ effectLabel }>{ effect( period.multiplier ) || '—' }</td>
									<ExtensionCells columns={ columns } period={ period } />
									<RowActions
										rows={ periods }
										index={ index }
										errors={ errors }
										confirmText={ __( 'Delete this season? These dates go back to the price without a rule.', 'mhm-rentiva' ) }
										asks={ asks }
										onEdit={ onEdit }
										onDelete={ onDelete }
									/>
								</tr>
							) ) }
						</tbody>
					</DataTable>
				</>
			) }
		</Widget>
	);
}
