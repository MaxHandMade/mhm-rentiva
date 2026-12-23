import { createPortal, useCallback, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import Button from '../../../../vendor/mhm/ui-core/src-react/components/Button';
import DetailLayout from '../../../../vendor/mhm/ui-core/src-react/components/DetailLayout';
import Notice from '../../../../vendor/mhm/ui-core/src-react/components/Notice';
import BaseMultiplierCard from './BaseMultiplierCard';
import DayLookup from './DayLookup';
import HowItWorks from './HowItWorks';
import PeriodForm, { formTitle } from './PeriodForm';
import { shownName } from './PeriodRows';
import PreviewStrip from './PreviewStrip';
import SaveNotice from './SaveNotice';
import SeasonsTable from './SeasonsTable';
import SpecialPeriodsTable from './SpecialPeriodsTable';
import SwitchRow from './SwitchRow';
import WeekdaysCard from './WeekdaysCard';
import WelcomeNotice from './WelcomeNotice';
import { pricingApi } from '../api';
import { periodColumns, useColumnUpdates } from '../columns';
import { getConfig } from '../format';
import { useFocusAfterRender, useInert, useLeaveGuard, usePreview } from '../hooks';
import { addId, editId, FORM_NAME_ID, SWITCH_ID } from '../ids';
import { canSave, errorMessage, isDirty, messagesAt, payload } from '../state';

const SAMPLE_PRICE = 1000;

/** The page's header is PHP's; the Save button joins its actions. */
function SaveButton( { enabled, saving, onSave } ) {
	const [ header ] = useState( () => document.querySelector( '.mhm-admin-header-actions' ) );
	const button = (
		<Button variant="primary" size="sm" disabled={ ! enabled } aria-busy={ saving ? 'true' : undefined } onClick={ onSave }>
			{ saving ? __( 'Saving…', 'mhm-rentiva' ) : __( 'Save Changes', 'mhm-rentiva' ) }
		</Button>
	);
	// The kit's colours exist only below its own root class.
	return header ? createPortal( <span className="mhm-pricing-calendar__save mhmui-admin">{ button }</span>, header ) : button;
}

/**
 * Messages of a refused save that no visible field shows.
 *
 * @param {Array}   errors
 * @param {boolean} formOpen The form takes the place of the side cards.
 * @return {string[]} The messages, named by field where the field is hidden.
 */
function unplaced( errors, formOpen ) {
	const names = { base_multiplier: __( 'Base price multiplier', 'mhm-rentiva' ) };
	for ( const { iso, name } of getConfig().week?.days ?? [] ) {
		names[ `weekdays.${ iso }` ] = name;
	}
	return errors
		.filter( ( { place } ) => place === null || ( formOpen && place in names ) )
		.map( ( { place, message } ) => ( place === null
			? message
			: sprintf(
				/* translators: 1: name of a field, 2: what is wrong with it. */
				__( '%1$s: %2$s', 'mhm-rentiva' ),
				names[ place ],
				message
			) ) );
}

export default function CalendarScreen( { state, dispatch } ) {
	const { saved, draft, notices, errors, saving } = state;
	const [ form, setForm ] = useState( null );
	const [ checking, setChecking ] = useState( false );
	const [ formDirty, setFormDirty ] = useState( false );
	const [ blockedSaves, setBlockedSaves ] = useState( 0 );
	const [ announcement, setAnnouncement ] = useState( '' );
	const [ date, setDate ] = useState( () => getConfig().today ?? '' );
	const [ price, setPrice ] = useState( SAMPLE_PRICE );
	const focusLater = useFocusAfterRender();
	const contentRef = useInert( saving );
	const running = useRef( false );

	useLeaveGuard( isDirty( state ) || formDirty );
	useColumnUpdates();

	const body = useMemo( () => payload( draft ), [ draft ] );
	const preview = usePreview(
		body,
		useMemo( () => ( date && price !== null ? { date, daily_price: price } : null ), [ date, price ] )
	);
	// An answer to an earlier draft says nothing about this one.
	useEffect( () => {
		if ( preview.status === 'ok' && preview.request.draft === body ) {
			dispatch( { type: 'draftAccepted' } );
		}
	}, [ preview, body, dispatch ] );

	const onFormDirty = useCallback( ( dirty ) => {
		setFormDirty( dirty );
		if ( ! dirty ) {
			setBlockedSaves( 0 );
		}
	}, [] );

	// With input in the form the button works, to say why nothing is saved.
	const saveEnabled = ! saving && ! checking && ( formDirty || canSave( state ) );
	const save = async () => {
		if ( running.current ) {
			return;
		}
		if ( formDirty ) {
			setBlockedSaves( ( count ) => count + 1 );
			// An earlier "saved" would read as the answer to this press.
			if ( state.notice?.tone === 'success' ) {
				dispatch( { type: 'noticeDismissed' } );
			}
			return;
		}
		running.current = true;
		const ids = draft.periods.map( ( { id } ) => id );
		dispatch( { type: 'saving' } );
		try {
			const answer = await pricingApi.save( { revision: state.revision, ...payload( draft ) } );
			// Same order as sent: the open form's period keeps its place.
			setForm( ( open ) => {
				const index = open ? ids.indexOf( open.id ) : -1;
				return index === -1 ? open : { ...open, id: answer.periods[ index ].id };
			} );
			dispatch( { type: 'saved', answer } );
		} catch ( error ) {
			dispatch( { type: 'saveFailed', error, ids } );
		}
		running.current = false;
	};

	const dropForm = () => {
		setForm( null );
		setChecking( false );
		onFormDirty( false );
	};
	const isOpen = ( kind, id ) => form !== null && ( id ? form.id === id : form.isNew && form.kind === kind );

	const reload = async () => {
		try {
			const answer = await pricingApi.get();
			dropForm();
			dispatch( { type: 'loaded', answer } );
			focusLater( SWITCH_ID );
		} catch ( error ) {
			dispatch( { type: 'failed', message: errorMessage( error ) } );
		}
	};

	const dismissWelcome = async () => {
		try {
			await pricingApi.dismissWelcome();
			dispatch( { type: 'welcomeDismissed' } );
			focusLater( SWITCH_ID );
		} catch ( error ) {
			dispatch( { type: 'failed', message: errorMessage( error ) } );
		}
	};

	const openForm = ( kind, period ) => {
		if ( isOpen( kind, period?.id ) ) {
			document.getElementById( FORM_NAME_ID ).focus();
			return;
		}
		dropForm();
		if ( period ) {
			setForm( { key: `${ period.id }-${ state.nextTmp }`, kind, id: period.id, isNew: false } );
			return;
		}
		const id = `tmp_${ state.nextTmp }`;
		dispatch( { type: 'takeId' } );
		setForm( { key: id, kind, id, isNew: true } );
	};
	const closeForm = () => {
		dropForm();
		focusLater( form.isNew ? addId( form.kind ) : editId( form.id ), addId( form.kind ) );
	};
	const submitForm = ( period, extensions ) => {
		dispatch( { type: 'putPeriod', period, extensions } );
		setAnnouncement( sprintf(
			/* translators: %s: name of a season or special period. */
			__( '%s is in the calendar but not saved yet.', 'mhm-rentiva' ),
			shownName( period )
		) );
		closeForm();
	};
	const deletePeriod = ( period, neighbours ) => {
		dispatch( { type: 'deletePeriod', id: period.id } );
		if ( form?.id === period.id ) {
			dropForm();
		}
		setAnnouncement( sprintf(
			/* translators: %s: name of a season or special period. */
			__( '%s was removed. The change is not saved yet.', 'mhm-rentiva' ),
			shownName( period )
		) );
		focusLater( ...neighbours );
	};

	const setExtensions = useCallback( ( owner, value ) => dispatch( { type: 'setExtensions', owner, value } ), [ dispatch ] );
	const table = ( kind ) => ( {
		periods: draft.periods.filter( ( period ) => period.kind === kind ),
		savedPeriods: saved.periods,
		errors,
		columns: periodColumns( { kind, extensions: draft.extensions, setExtensions } ),
		asks: ( target, id ) => formDirty && ! isOpen( target, id ),
		onAdd: openForm,
		onEdit: ( period ) => openForm( kind, period ),
		onDelete: deletePeriod,
	} );

	return (
		<div className="mhm-pricing-calendar mhmui-admin">
			<SaveButton enabled={ saveEnabled } saving={ saving } onSave={ save } />
			<div aria-live="polite">
				<SaveNotice
					notice={ state.notice }
					details={ unplaced( errors, form !== null ) }
					onDismiss={ () => {
						dispatch( { type: 'noticeDismissed' } );
						focusLater( SWITCH_ID );
					} }
					onReload={ reload }
				/>
			</div>
			<p className="screen-reader-text" aria-live="polite">{ announcement }</p>
			<div ref={ contentRef } className="mhmui-admin-page">
				{ notices.corrupt && (
					<Notice tone="danger">
						{ __( 'The saved calendar is damaged, so prices cannot be calculated and bookings are stopped. Default values are shown below: check them, enter your seasons again and save. Saving repairs the calendar.', 'mhm-rentiva' ) }
					</Notice>
				) }
				{ notices.missing && (
					<Notice tone="warning">
						{ __( 'The saved calendar is missing, so prices are calculated without seasons and multipliers. Check the values below and save to create it again.', 'mhm-rentiva' ) }
					</Notice>
				) }
				{ notices.welcome && <WelcomeNotice onDismiss={ dismissWelcome } /> }
				<SwitchRow
					enabled={ draft.enabled }
					wasOff={ notices.welcome === 'disabled' }
					messages={ messagesAt( errors, 'enabled' ) }
					onChange={ ( value ) => dispatch( { type: 'setEnabled', value } ) }
				/>
				<PreviewStrip days={ preview.answer?.days ?? null } status={ preview.status } message={ preview.message }>
					<DayLookup date={ date } price={ price } onDate={ setDate } onPrice={ setPrice } preview={ preview } />
				</PreviewStrip>
				<DetailLayout
					asideLabel={ form ? formTitle( form.kind, form.isNew ) : __( 'Multipliers and calculation', 'mhm-rentiva' ) }
					aside={ form ? (
						<PeriodForm
							key={ form.key }
							kind={ form.kind }
							id={ form.id }
							isNew={ form.isNew }
							draft={ draft }
							savedPeriods={ saved.periods }
							errors={ errors }
							refusal={ state.refusal }
							lookup={ { date, price } }
							onSubmit={ submitForm }
							onCancel={ closeForm }
							onChecking={ setChecking }
							onDirty={ onFormDirty }
							blockedSaves={ blockedSaves }
						/>
					) : (
						<>
							<BaseMultiplierCard
								value={ draft.base_multiplier }
								stored={ saved.base_multiplier }
								messages={ messagesAt( errors, 'base_multiplier' ) }
								onChange={ ( value ) => dispatch( { type: 'setBase', value } ) }
							/>
							<WeekdaysCard
								weekdays={ draft.weekdays }
								saved={ saved.weekdays }
								errors={ errors }
								onChange={ ( day, value ) => dispatch( { type: 'setWeekday', day, value } ) }
							/>
							<HowItWorks />
						</>
					) }
				>
					<SeasonsTable { ...table( 'range' ) } />
					<SpecialPeriodsTable { ...table( 'special' ) } />
				</DetailLayout>
			</div>
		</div>
	);
}
