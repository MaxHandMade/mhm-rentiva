/** Parts that the seasons table and the special periods table share. */
import { __, sprintf } from '@wordpress/i18n';
import Button from '../../../../vendor/mhm/ui-core/src-react/components/Button';
import ConfirmButton from '../../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import ColumnPart from './ColumnPart';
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

/**
 * Opens a period in the form. When that would drop what is typed in there for
 * another period, it asks first.
 *
 * @param {Object}   props
 * @param {string}   props.id
 * @param {boolean}  props.asks   Whether there is something to lose.
 * @param {string}   props.label
 * @param {Function} props.onOpen
 * @param {Object}   props.rest   aria-* attributes.
 */
function OpenButton( { id, asks, label, onOpen, ...rest } ) {
	if ( ! asks ) {
		return <Button id={ id } size="sm" onClick={ onOpen } { ...rest }>{ label }</Button>;
	}
	const { 'aria-describedby': describedBy, ...aria } = rest;
	return (
		<ConfirmButton
			id={ id }
			label={ label }
			confirmText={ __( 'Your changes in the open form will be lost.', 'mhm-rentiva' ) }
			confirmLabel={ __( 'Discard and open', 'mhm-rentiva' ) }
			cancelLabel={ __( 'Cancel', 'mhm-rentiva' ) }
			busyText={ __( 'Loading…', 'mhm-rentiva' ) }
			size="compact"
			describedBy={ describedBy }
			onConfirm={ onOpen }
			{ ...aria }
		/>
	);
}

export function AddButton( { kind, asks, onAdd } ) {
	return (
		<OpenButton
			id={ addId( kind ) }
			asks={ asks( kind ) }
			label={ kind === 'range' ? __( 'Add season', 'mhm-rentiva' ) : __( 'Add special period', 'mhm-rentiva' ) }
			onOpen={ () => onAdd( kind ) }
		/>
	);
}

export function ExtensionHeads( { columns } ) {
	return columns.map( ( { key, header, numeric } ) => (
		<th key={ key } scope="col" className={ numeric ? 'mhmui-table__num' : undefined }><ColumnPart columnKey={ key } render={ () => header } /></th>
	) );
}

/** What the columns have to say under the table. */
export const extensionNotes = ( columns ) => columns.map( ( { note } ) => note ).filter( ( note ) => note && typeof note === 'string' );

export function ExtensionCells( { columns, period } ) {
	return columns.map( ( column ) => (
		<td key={ column.key } className={ column.numeric ? 'mhmui-table__num' : undefined } data-label={ headerText( column.header ) }>
			<div className="mhm-pricing-calendar__cell">
				<ColumnPart columnKey={ column.key } fallback="—" render={ () => column.render( period ) } />
			</div>
		</td>
	) );
}

/**
 * @param {Object}   props
 * @param {Array}    props.rows        The periods in the order shown.
 * @param {number}   props.index       This row.
 * @param {Array}    props.errors
 * @param {string}   props.confirmText
 * @param {Function} props.asks        Whether opening this kind and id would drop typed input.
 * @param {Function} props.onEdit      Gets the period.
 * @param {Function} props.onDelete    Gets the period and the ids focus may go to, best first.
 */
export function RowActions( { rows, index, errors, confirmText, asks, onEdit, onDelete } ) {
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
				<OpenButton
					id={ editId( period.id ) }
					asks={ asks( period.kind, period.id ) }
					label={ __( 'Edit', 'mhm-rentiva' ) }
					aria-label={ sprintf(
						/* translators: %s: name of a season or special period. */
						__( 'Edit %s', 'mhm-rentiva' ),
						name
					) }
					aria-describedby={ described || undefined }
					onOpen={ () => onEdit( period ) }
				/>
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

export function EmptyState( { title, children, kind, asks, onAdd } ) {
	return (
		<div className="mhm-pricing-calendar__empty">
			<p><strong>{ title }</strong></p>
			<p className="mhm-pricing-calendar__muted">{ children }</p>
			<AddButton kind={ kind } asks={ asks } onAdd={ onAdd } />
		</div>
	);
}
