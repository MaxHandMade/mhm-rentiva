import { __, _x } from '@wordpress/i18n';
import DataTable from '../../../../vendor/mhm/ui-core/src-react/components/DataTable';
import StatusBadge from '../../../../vendor/mhm/ui-core/src-react/components/StatusBadge';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import { AddButton, CellValue, EmptyState, ExtensionCells, ExtensionHeads, extensionNotes, RowActions, shownName } from './PeriodRows';
import { formats, getConfig } from '../format';
import { isUnsaved } from '../state';

function statusOf( { start, end }, unsaved, today ) {
	if ( unsaved ) {
		return { tone: 'warning', text: __( 'Not saved', 'mhm-rentiva' ) };
	}
	if ( end < today ) {
		return { tone: 'neutral', text: _x( 'Past', 'status of a special price period', 'mhm-rentiva' ) };
	}
	return start > today
		? { tone: 'info', text: _x( 'Upcoming', 'status of a special price period', 'mhm-rentiva' ) }
		: { tone: 'success', text: _x( 'Running', 'status of a special price period', 'mhm-rentiva' ) };
}

/**
 * New rows first, then what runs or comes next, then the past, latest first.
 *
 * @param {Array}  periods
 * @param {string} today
 * @return {Array} A sorted copy.
 */
function inOrder( periods, today ) {
	const group = ( { id, end } ) => {
		if ( id.startsWith( 'tmp_' ) ) {
			return 0;
		}
		return end < today ? 2 : 1;
	};
	return [ ...periods ].sort( ( a, b ) => {
		const later = a.start < b.start ? -1 : Number( a.start > b.start );
		return group( a ) - group( b ) || ( group( a ) === 2 ? -later : later );
	} );
}

const never = () => false;

export default function SpecialPeriodsTable( { periods, savedPeriods, errors, columns, asks = never, onAdd, onEdit, onDelete } ) {
	const { date, number } = formats();
	const { today } = getConfig();
	const rows = inOrder( periods, today );
	const datesLabel = __( 'Dates', 'mhm-rentiva' );
	const multiplierLabel = __( 'Multiplier', 'mhm-rentiva' );
	const statusLabel = __( 'Status', 'mhm-rentiva' );

	return (
		<Widget
			title={ __( 'Special periods', 'mhm-rentiva' ) }
			subtitle={ __( 'One-time dates. They replace the season on the same day.', 'mhm-rentiva' ) }
			level={ 2 }
		>
			{ rows.length === 0 ? (
				<EmptyState title={ __( 'No special periods yet.', 'mhm-rentiva' ) } kind="special" asks={ asks } onAdd={ onAdd }>
					{ __( 'Give one-time dates such as a holiday, a trade fair or New Year their own multiplier. A special period replaces the season on those days.', 'mhm-rentiva' ) }
				</EmptyState>
			) : (
				<>
					<div className="mhmui-toolbar mhm-pricing-calendar__toolbar">
						<AddButton kind="special" asks={ asks } onAdd={ onAdd } />
					</div>
					<DataTable
						caption={ __( 'Special periods', 'mhm-rentiva' ) }
						captionHidden
						layout="stack"
						footer={
							<p className="mhm-pricing-calendar__table-note">
								{ [
									__( 'Past periods do not affect prices. Bookings already made keep their price; this page does not change them.', 'mhm-rentiva' ),
									...extensionNotes( columns ),
								].join( ' ' ) }
							</p>
						}
					>
						<thead>
							<tr>
								<th scope="col">{ __( 'Special period', 'mhm-rentiva' ) }</th>
								<th scope="col">{ datesLabel }</th>
								<th scope="col" className="mhmui-table__num">{ multiplierLabel }</th>
								<ExtensionHeads columns={ columns } />
								<th scope="col">{ statusLabel }</th>
								<th scope="col"><span className="screen-reader-text">{ __( 'Actions', 'mhm-rentiva' ) }</span></th>
							</tr>
						</thead>
						<tbody>
							{ rows.map( ( period, index ) => {
								const status = statusOf( period, isUnsaved( period, savedPeriods ), today );
								return (
									<tr key={ period.id }>
										<th scope="row" className="mhmui-table__primary">
											<CellValue id={ period.id } cell="name" errors={ errors }>{ shownName( period ) }</CellValue>
										</th>
										<td data-label={ datesLabel }>
											<CellValue id={ period.id } cell="dates" errors={ errors }>
												{ `${ date( period.start ) } → ${ date( period.end ) }` }
											</CellValue>
										</td>
										<td className="mhmui-table__num" data-label={ multiplierLabel }>
											<CellValue id={ period.id } cell="multiplier" errors={ errors }>{ `×${ number( period.multiplier ) }` }</CellValue>
										</td>
										<ExtensionCells columns={ columns } period={ period } />
										<td data-label={ statusLabel }><StatusBadge tone={ status.tone }>{ status.text }</StatusBadge></td>
										<RowActions
											rows={ rows }
											index={ index }
											errors={ errors }
											confirmText={ __( 'Delete this special period?', 'mhm-rentiva' ) }
											asks={ asks }
											onEdit={ onEdit }
											onDelete={ onDelete }
										/>
									</tr>
								);
							} ) }
						</tbody>
					</DataTable>
				</>
			) }
		</Widget>
	);
}
