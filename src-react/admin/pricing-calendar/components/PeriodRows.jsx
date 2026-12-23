/** Parts that the seasons table and the special periods table share. */
import { __, sprintf } from '@wordpress/i18n';
import Button from '../../../../vendor/mhm/ui-core/src-react/components/Button';
import ConfirmButton from '../../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import FieldErrors from './FieldErrors';
import { headerText } from '../columns';
import { addId, editId } from '../ids';
import { messagesAt } from '../state';

const ERROR_FIELDS = { name: [ 'name' ], dates: [ 'start', 'end' ], multiplier: [ 'multiplier' ] };
const errorsId = ( id, cell ) => `mhm-pricing-calendar-row-${ id }-${ cell }`;

const cellMessages = ( errors, id, cell ) =>
	ERROR_FIELDS[ cell ].flatMap( ( field ) => messagesAt( errors, `period:${ id }:${ field }` ) );

/** The name to show: a row of an old calendar may have none. */
export const shownName = ( { label } ) => label || __( '(no name)', 'mhm-rentiva' );

/**
 * A cell's value with the messages that belong to it. One element, because
 * the stacked layout lays out the children of a cell side by side.
 *
 * @param {Object} props
 * @param {string} props.id       Period id.
 * @param {string} props.cell     name | dates | multiplier.
 * @param {Array}  props.errors
 * @param {Object} props.children
 */
export function CellValue( { id, cell, errors, children } ) {
	return (
		<div className="mhm-pricing-calendar__cell">
			{ children }
			<FieldErrors id={ errorsId( id, cell ) } messages={ cellMessages( errors, id, cell ) } />
		</div>
	);
}

export function AddButton( { kind, onAdd } ) {
	return (
		<Button id={ addId( kind ) } size="sm" onClick={ () => onAdd( kind ) }>
			{ kind === 'range' ? __( 'Add season', 'mhm-rentiva' ) : __( 'Add special period', 'mhm-rentiva' ) }
		</Button>
	);
}

export function ExtensionHeads( { columns } ) {
	return columns.map( ( { key, header } ) => <th key={ key } scope="col">{ header }</th> );
}

export function ExtensionCells( { columns, period } ) {
	return columns.map( ( column ) => (
		<td key={ column.key } data-label={ headerText( column.header ) }>
			<div className="mhm-pricing-calendar__cell">{ column.render( period ) }</div>
		</td>
	) );
}

/**
 * @param {Object}   props
 * @param {Array}    props.rows        The periods in the order shown.
 * @param {number}   props.index       This row.
 * @param {Array}    props.errors
 * @param {string}   props.confirmText
 * @param {Function} props.onEdit      Gets the period.
 * @param {Function} props.onDelete    Gets the period and the ids focus may go to, best first.
 */
export function RowActions( { rows, index, errors, confirmText, onEdit, onDelete } ) {
	const period = rows[ index ];
	const name = shownName( period );
	const described = Object.keys( ERROR_FIELDS )
		.filter( ( cell ) => cellMessages( errors, period.id, cell ).length )
		.map( ( cell ) => errorsId( period.id, cell ) )
		.join( ' ' );
	const neighbours = [ rows[ index + 1 ], rows[ index - 1 ] ].filter( Boolean ).map( ( row ) => editId( row.id ) );

	return (
		<td className="mhmui-table__actions">
			<div className="mhm-pricing-calendar__row-actions">
				<Button
					id={ editId( period.id ) }
					size="sm"
					aria-label={ sprintf(
						/* translators: %s: name of a season or special period. */
						__( 'Edit %s', 'mhm-rentiva' ),
						name
					) }
					aria-describedby={ described || undefined }
					onClick={ () => onEdit( period ) }
				>
					{ __( 'Edit', 'mhm-rentiva' ) }
				</Button>
				<ConfirmButton
					label={ __( 'Delete', 'mhm-rentiva' ) }
					aria-label={ sprintf(
						/* translators: %s: name of a season or special period. */
						__( 'Delete %s', 'mhm-rentiva' ),
						name
					) }
					confirmText={ confirmText }
					confirmLabel={ __( 'Delete', 'mhm-rentiva' ) }
					cancelLabel={ __( 'Cancel', 'mhm-rentiva' ) }
					busyText={ __( 'Deleting…', 'mhm-rentiva' ) }
					variant="danger"
					size="compact"
					onConfirm={ () => onDelete( period, [ ...neighbours, addId( period.kind ) ] ) }
				/>
			</div>
		</td>
	);
}

export function EmptyState( { title, children, kind, onAdd } ) {
	return (
		<div className="mhm-pricing-calendar__empty">
			<p><strong>{ title }</strong></p>
			<p className="mhm-pricing-calendar__muted">{ children }</p>
			<AddButton kind={ kind } onAdd={ onAdd } />
		</div>
	);
}
