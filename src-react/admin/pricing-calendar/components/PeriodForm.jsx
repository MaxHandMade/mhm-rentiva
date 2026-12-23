import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import Button from '../../../../vendor/mhm/ui-core/src-react/components/Button';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';
import Widget from '../../../../vendor/mhm/ui-core/src-react/components/Widget';
import FieldErrors, { errorProps } from './FieldErrors';
import MonthDayField from './MonthDayField';
import NumberInput, { MULTIPLIER } from './NumberInput';
import PeriodInfo from './PeriodInfo';
import { pricingApi } from '../api';
import { periodColumns } from '../columns';
import { formats } from '../format';
import { useInert, usePreview } from '../hooks';
import { describePeriod, sampleDay } from '../preview';
import { rich } from '../rich';
import { errorFields, errorMessage, mapKeys, messagesAt, payload, placeErrors, renamePeriod, withoutPeriod, withPeriod } from '../state';

const FIELDS = [ 'name', 'start', 'end', 'multiplier' ];
const fieldId = ( field ) => `mhm-pricing-calendar-form-${ field }`;
const isComplete = ( { name, start, end, multiplier } ) =>
	name.trim() !== '' && /\d$/.test( start ) && /\d$/.test( end ) && ! start.startsWith( '-' ) && ! end.startsWith( '-' ) && multiplier !== null;

const NO_ERRORS = { fields: {}, general: [] };

/**
 * Sort a refused draft's errors: what concerns this form, by field. Errors in
 * the rest of the draft are not this form's business; saving tells them.
 *
 * @param {Array}   errors        Result of placeErrors().
 * @param {string}  id            The period in the form.
 * @param {boolean} hasExtensions Whether extension fields of the form were changed.
 * @return {{fields: Object, general: string[]}|null} Null when the period itself is fine.
 */
function ownErrors( errors, id, hasExtensions ) {
	const fields = {};
	for ( const field of FIELDS ) {
		const messages = messagesAt( errors, `period:${ id }:${ field }` );
		if ( messages.length ) {
			fields[ field ] = messages;
		}
	}
	const general = errors
		.filter( ( { path } ) => path === 'periods' || ( hasExtensions && path.startsWith( 'extensions' ) ) )
		.map( ( { message } ) => message );
	return general.length || Object.keys( fields ).length ? { fields, general } : null;
}

export function formTitle( kind, isNew ) {
	if ( kind === 'range' ) {
		return isNew ? __( 'New season', 'mhm-rentiva' ) : __( 'Edit season', 'mhm-rentiva' );
	}
	return isNew ? __( 'New special period', 'mhm-rentiva' ) : __( 'Edit special period', 'mhm-rentiva' );
}

function submitLabel( kind, isNew ) {
	if ( ! isNew ) {
		return __( 'Apply changes', 'mhm-rentiva' );
	}
	return kind === 'range' ? __( 'Add season', 'mhm-rentiva' ) : __( 'Add special period', 'mhm-rentiva' );
}

/**
 * Add or edit one period. The server checks it together with the rest of the
 * draft; only then does it enter the draft. Nothing is stored here.
 *
 * @param {Object}   props
 * @param {string}   props.kind         range | special.
 * @param {string}   props.id           Period id; a temporary one for a new period.
 * @param {boolean}  props.isNew
 * @param {Object}   props.draft
 * @param {Array}    props.savedPeriods
 * @param {Array}    props.errors       Errors of the last refused save.
 * @param {Object}   props.lookup       `{ date, price }` of "Look up a day".
 * @param {Function} props.onSubmit     Gets the period and the changed extension data by owner.
 * @param {Function} props.onCancel
 * @param {Function} props.onChecking   Told when the server check starts and ends.
 */
export default function PeriodForm( { kind, id, isNew, draft, savedPeriods, errors: saveErrors, lookup, onSubmit, onCancel, onChecking } ) {
	const existing = draft.periods.find( ( period ) => period.id === id );
	const stored = savedPeriods.find( ( period ) => period.id === id );
	const [ values, setValues ] = useState( () => {
		const blank = kind === 'range' ? '-' : '';
		return existing
			? { name: existing.label, start: existing.start, end: existing.end, multiplier: existing.multiplier }
			: { name: '', start: blank, end: blank, multiplier: null };
	} );
	const [ extensions, setExtensions ] = useState( {} );
	const [ errors, setErrors ] = useState( NO_ERRORS );
	const [ checking, setChecking ] = useState( false );
	const formRef = useRef( null );
	const fieldsRef = useInert( checking );
	const mounted = useRef( true );

	const row = useMemo( () => {
		const { name, ...rest } = values;
		return { ...renamePeriod( existing ?? { id, kind, name: '', label: '' }, name, stored ), ...rest };
	}, [ values, existing, stored, id, kind ] );

	useEffect( () => {
		mounted.current = true;
		const form = formRef.current;
		document.getElementById( fieldId( 'name' ) ).focus( { preventScroll: true } );
		const { top } = form.getBoundingClientRect();
		if ( top < 0 || top > window.innerHeight * 0.6 ) {
			( form.closest( '.mhmui-widget' ) ?? form ).scrollIntoView?.( { block: 'start' } );
		}
		return () => {
			mounted.current = false;
		};
	}, [] );

	// A save in the meantime gave the period its permanent id.
	const lastId = useRef( id );
	useEffect( () => {
		if ( lastId.current !== id ) {
			const old = lastId.current;
			lastId.current = id;
			setExtensions( ( data ) => mapKeys( data, ( key ) => ( key === old ? id : key ) ) );
		}
	}, [ id ] );

	useEffect( () => {
		const fields = ownErrors( saveErrors, id, false )?.fields;
		if ( fields && Object.keys( fields ).length ) {
			setErrors( { fields, general: [] } );
		}
	}, [ saveErrors, id ] );

	// What the days are without this period, and with it.
	const without = usePreview( useMemo( () => payload( withoutPeriod( draft, id ) ), [ draft, id ] ), null );
	const ready = isComplete( values ) && without.status === 'ok';
	const day = ready ? sampleDay( row, without.answer.days, lookup.date ) : null;
	const price = lookup.price ?? 1000;
	const withIt = usePreview(
		useMemo( () => ( ready ? payload( withPeriod( draft, row, extensions ) ) : null ), [ ready, draft, row, extensions ] ),
		useMemo( () => ( day ? { date: day, daily_price: price } : null ), [ day, price ] )
	);
	const info = useMemo(
		() => ( ready && withIt.status === 'ok'
			? describePeriod( withIt.answer.days, without.answer.days, { ...row, id } )
			: null ),
		[ ready, withIt, without, row, id ]
	);

	const change = ( field, value ) => {
		setValues( ( last ) => ( { ...last, [ field ]: value } ) );
		setErrors( ( last ) => ( { ...last, fields: { ...last.fields, [ field ]: undefined } } ) );
	};
	const messages = ( field ) => errors.fields[ field ] ?? [];
	const bind = ( field ) => ( {
		id: fieldId( field ),
		...errorProps( `${ fieldId( field ) }-errors`, messages( field ), field === 'name' ? `${ fieldId( field ) }-help` : undefined ),
	} );

	const refuse = ( next ) => {
		setErrors( next );
		const first = FIELDS.find( ( field ) => next.fields[ field ] );
		if ( first ) {
			document.getElementById( fieldId( first ) ).focus();
		}
	};

	const submit = async ( event ) => {
		event.preventDefault();
		if ( checking ) {
			return;
		}
		if ( kind === 'special' && values.start && values.end && values.end < values.start ) {
			refuse( { fields: { end: [ __( 'The end date cannot be before the start date.', 'mhm-rentiva' ) ] }, general: [] } );
			return;
		}

		const next = withPeriod( draft, row, extensions );
		let refused = null;
		setErrors( NO_ERRORS );
		setChecking( true );
		onChecking( true );
		try {
			await pricingApi.preview( { draft: payload( next ), lookup: null } );
		} catch ( error ) {
			const fields = errorFields( error );
			refused = fields
				? ownErrors( placeErrors( fields, next.periods.map( ( period ) => period.id ) ), id, Object.keys( extensions ).length > 0 )
				: { fields: {}, general: [ errorMessage( error ) ] };
		}
		if ( ! mounted.current ) {
			return;
		}
		// The fields must be reachable again before one of them gets the focus.
		fieldsRef.current.inert = false;
		setChecking( false );
		onChecking( false );
		if ( refused ) {
			refuse( refused );
		} else {
			onSubmit( row, extensions );
		}
	};

	const title = formTitle( kind, isNew );
	const columns = periodColumns( {
		kind,
		extensions: { ...draft.extensions, ...extensions },
		setExtensions: ( owner, value ) => setExtensions( ( data ) => ( { ...data, [ owner ]: value } ) ),
	} );
	const effect = values.multiplier === null ? '' : formats().effect( values.multiplier );
	const startLabel = __( 'Start', 'mhm-rentiva' );
	const endLabel = __( 'End (included)', 'mhm-rentiva' );
	const dateField = ( field, label ) => ( kind === 'range' ? (
		<MonthDayField
			id={ fieldId( field ) }
			label={ label }
			value={ values[ field ] }
			messages={ messages( field ) }
			onChange={ ( value ) => change( field, value ) }
		/>
	) : (
		<div className="mhm-pricing-calendar__field">
			<label htmlFor={ fieldId( field ) }>{ label }</label>
			<input
				type="date"
				className="mhm-pricing-calendar__input"
				value={ values[ field ] }
				onChange={ ( event ) => change( field, event.target.value ) }
				{ ...bind( field ) }
			/>
			<FieldErrors id={ `${ fieldId( field ) }-errors` } messages={ messages( field ) } />
		</div>
	) );

	return (
		<Widget
			title={ title }
			subtitle={ kind === 'range'
				? __( 'Repeats every year', 'mhm-rentiva' )
				: __( 'One time only; replaces the season on the same days', 'mhm-rentiva' ) }
			level={ 2 }
		>
			{ /* noValidate: the server's messages, and a step that is not a limit. */ }
			<form ref={ formRef } className="mhm-pricing-calendar__form" aria-label={ title } onSubmit={ submit } noValidate>
				<div aria-live="polite">
					{ errors.general.map( ( message, index ) => <Notice key={ index } tone="danger">{ message }</Notice> ) }
				</div>
				<div ref={ fieldsRef } className="mhm-pricing-calendar__form-fields">
					<div className="mhm-pricing-calendar__field">
						<label htmlFor={ fieldId( 'name' ) }>{ __( 'Name', 'mhm-rentiva' ) }</label>
						<input
							type="text"
							className="mhm-pricing-calendar__input"
							maxLength={ 100 }
							autoComplete="off"
							value={ values.name }
							onChange={ ( event ) => change( 'name', event.target.value ) }
							{ ...bind( 'name' ) }
						/>
						<FieldErrors id={ `${ fieldId( 'name' ) }-errors` } messages={ messages( 'name' ) } />
						<p id={ `${ fieldId( 'name' ) }-help` } className="mhm-pricing-calendar__help">
							{ __( 'Shown only in your list; customers do not see it.', 'mhm-rentiva' ) }
						</p>
					</div>
					<div className="mhm-pricing-calendar__dates">
						{ dateField( 'start', startLabel ) }
						{ dateField( 'end', endLabel ) }
					</div>
					<div className="mhm-pricing-calendar__field">
						<label htmlFor={ fieldId( 'multiplier' ) }>{ __( 'Multiplier', 'mhm-rentiva' ) }</label>
						<div className="mhm-pricing-calendar__with-hint">
							<NumberInput value={ values.multiplier } onChange={ ( value ) => change( 'multiplier', value ) } { ...MULTIPLIER } { ...bind( 'multiplier' ) } />
							<span className="mhm-pricing-calendar__muted">
								{ effect
									? rich(
										/* translators: <effect/> is a percentage such as "+40%". */
										__( '<effect/> · on the vehicle\'s daily price', 'mhm-rentiva' ),
										{ effect }
									)
									: __( '1.00 = no change', 'mhm-rentiva' ) }
							</span>
						</div>
						<FieldErrors id={ `${ fieldId( 'multiplier' ) }-errors` } messages={ messages( 'multiplier' ) } />
					</div>
					{ columns.map( ( column ) => (
						<div key={ column.key } className="mhm-pricing-calendar__field">{ column.edit( row ) }</div>
					) ) }
				</div>
				{ ready && withIt.status === 'ok' && (
					<PeriodInfo kind={ kind } enabled={ draft.enabled } info={ info } lookup={ withIt.answer.lookup } price={ price } />
				) }
				<div className="mhmui-toolbar">
					<Button type="submit" variant="primary" disabled={ checking }>{ submitLabel( kind, isNew ) }</Button>
					<Button onClick={ onCancel }>{ __( 'Cancel', 'mhm-rentiva' ) }</Button>
				</div>
			</form>
		</Widget>
	);
}
