import { createInterpolateElement, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import Button from '../../../vendor/mhm/ui-core/src-react/components/Button';
import ConfirmButton from '../../../vendor/mhm/ui-core/src-react/components/ConfirmButton';
import Notice from '../../../vendor/mhm/ui-core/src-react/components/Notice';
import { samplesApi } from './api';

/**
 * A vehicle's name inside a translated sentence. It goes in as a tag, not
 * through sprintf: a name may itself contain "<" or "%".
 *
 * @param {string} text Translated text with a `<name/>` placeholder.
 * @param {string} name The vehicle's title.
 * @return {*} A React element.
 */
const withName = ( text, name ) => createInterpolateElement( text, { name: <b>{ name }</b> } );

/**
 * What the owner changed on a sample, as the list reports it.
 *
 * @param {string[]} what Any of title, price, pictures, other.
 * @return {string} One sentence a change.
 */
function changes( what ) {
	const said = {
		price: __( 'You changed its price.', 'mhm-rentiva' ),
		title: __( 'You changed its name.', 'mhm-rentiva' ),
		pictures: __( 'You changed its photos.', 'mhm-rentiva' ),
		other: __( 'You changed its details.', 'mhm-rentiva' ),
	};
	return Object.keys( said )
		.filter( ( part ) => what.includes( part ) )
		.map( ( part ) => said[ part ] )
		.join( ' ' );
}

/**
 * Why a sample cannot be deleted, with the vehicle's name in the sentence.
 *
 * @param {Object} vehicle A row of the "booked" group.
 * @return {*} A React element.
 */
function reason( vehicle ) {
	if ( vehicle.bookings > 0 ) {
		return withName(
			sprintf(
				/* translators: <name/>: name of a vehicle, %d: number of bookings. */
				_n( '<name/> has %d booking.', '<name/> has %d bookings.', vehicle.bookings, 'mhm-rentiva' ),
				vehicle.bookings
			),
			vehicle.title
		);
	}
	if ( vehicle.orders <= 0 ) {
		// The server could not read them, so it held the vehicle back.
		return withName(
			/* translators: <name/>: name of a vehicle. */
			__( 'The bookings of <name/> could not be checked, so it cannot be deleted now. Try again later.', 'mhm-rentiva' ),
			vehicle.title
		);
	}
	return withName(
		sprintf(
			/* translators: <name/>: name of a vehicle, %d: number of orders. */
			_n( '<name/> is in %d order.', '<name/> is in %d orders.', vehicle.orders, 'mhm-rentiva' ),
			vehicle.orders
		),
		vehicle.title
	);
}

/**
 * The link to what holds a sample back.
 *
 * @param {Object} vehicle A row of the "booked" group.
 * @return {string} The link's text.
 */
function linkText( vehicle ) {
	if ( vehicle.bookings <= 0 ) {
		return __( 'View the order', 'mhm-rentiva' );
	}
	if ( vehicle.trashed ) {
		return __( 'Open the Trash', 'mhm-rentiva' );
	}
	return 1 === vehicle.bookings ? __( 'View the booking', 'mhm-rentiva' ) : __( 'View a booking', 'mhm-rentiva' );
}

/**
 * "Delete the sample vehicles": what will go, what the owner changed, and
 * what a booking holds back. Drawn by the setup wizard in place of a step.
 *
 * @return {JSX.Element} The screen.
 */
export default function SampleVehiclesPage() {
	const backUrl = window.mhmRentivaSampleVehicles?.backUrl ?? '';
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ ticked, setTicked ] = useState( [] );
	const [ open, setOpen ] = useState( false );
	const [ outcome, setOutcome ] = useState( null );
	const heading = useRef( null );

	const load = useCallback( async () => {
		setLoadError( '' );
		try {
			setList( await samplesApi.get() );
		} catch ( error ) {
			setLoadError( error?.message || __( 'The sample vehicles could not be loaded.', 'mhm-rentiva' ) );
		}
	}, [] );
	useEffect( () => {
		load();
	}, [ load ] );

	// The delete button may be gone with the last sample; the result is then
	// read from the top.
	useEffect( () => {
		if ( outcome ) {
			heading.current?.focus();
		}
	}, [ outcome ] );

	const remove = async () => {
		const done = { deleted: 0, keptMedia: 0, failed: 0, error: '' };
		let last = null;
		try {
			// Five vehicles a call. Stops when nothing is left, and when a call
			// deletes nothing: what is left then cannot be deleted.
			for (;;) {
				const answer = await samplesApi.remove( ticked );
				last = answer;
				done.deleted += answer.deleted;
				done.keptMedia += answer.kept_media;
				done.failed = answer.failed.length;
				if ( answer.remaining <= 0 || answer.deleted <= 0 ) {
					break;
				}
			}
		} catch ( error ) {
			done.error = error?.message || __( 'The sample vehicles could not be deleted. Try again.', 'mhm-rentiva' );
			// Some may be gone already: show what is there now.
			last = await samplesApi.get().catch( () => last );
		}
		if ( last ) {
			setList( last );
		}
		setOutcome( done );
	};

	const title = (
		<h2 className="mhm-sample-vehicles__title" tabIndex={ -1 } ref={ heading }>
			{ __( 'Delete the sample vehicles', 'mhm-rentiva' ) }
		</h2>
	);
	const back = backUrl ? (
		<Button variant="secondary" href={ backUrl }>
			{ __( 'Back', 'mhm-rentiva' ) }
		</Button>
	) : null;

	if ( ! list ) {
		return (
			<div className="mhm-sample-vehicles">
				{ title }
				{ loadError ? (
					<>
						<Notice tone="danger">{ loadError }</Notice>
						<div className="mhm-sample-vehicles__buttons">
							{ back }
							<Button variant="secondary" onClick={ load }>
								{ __( 'Try again', 'mhm-rentiva' ) }
							</Button>
						</div>
					</>
				) : (
					<p className="mhm-sample-vehicles__intro">{ __( 'Loading the sample vehicles…', 'mhm-rentiva' ) }</p>
				) }
			</div>
		);
	}

	const { deletable, changed, booked } = list.groups;
	const chosen = changed.filter( ( vehicle ) => ticked.includes( vehicle.id ) );
	const going = deletable.length + chosen.length;
	const none = 0 === deletable.length + changed.length + booked.length;
	const toggle = ( id ) => setTicked( ( ids ) => ( ids.includes( id ) ? ids.filter( ( other ) => other !== id ) : [ ...ids, id ] ) );

	return (
		<div className="mhm-sample-vehicles">
			{ title }

			{ outcome && outcome.deleted > 0 && (
				<Notice tone="success">
					{ sprintf(
						/* translators: %d: number of sample vehicles. */
						_n( '%d sample vehicle was deleted.', '%d sample vehicles were deleted.', outcome.deleted, 'mhm-rentiva' ),
						outcome.deleted
					) }
					{ outcome.keptMedia > 0 &&
						' ' +
							sprintf(
								/* translators: %d: number of pictures and vehicle categories. */
								_n(
									'We left %d picture or category because you changed it.',
									'We left %d pictures and categories because you changed them.',
									outcome.keptMedia,
									'mhm-rentiva'
								),
								outcome.keptMedia
							) }
				</Notice>
			) }
			{ outcome && outcome.failed > 0 && (
				<Notice tone="warning">
					{ sprintf(
						/* translators: %d: number of sample vehicles. */
						_n(
							'%d sample vehicle could not be deleted. Try again.',
							'%d sample vehicles could not be deleted. Try again.',
							outcome.failed,
							'mhm-rentiva'
						),
						outcome.failed
					) }
				</Notice>
			) }
			{ outcome && outcome.error && <Notice tone="danger">{ outcome.error }</Notice> }

			{ none ? (
				<p className="mhm-sample-vehicles__intro">{ __( 'There are no sample vehicles on the site.', 'mhm-rentiva' ) }</p>
			) : (
				<p className="mhm-sample-vehicles__intro">
					{ list.own > 0
						? sprintf(
								/* translators: %d: number of vehicles the site owner added. */
								_n(
									'The %d vehicle you added, your pages and your menu are not touched.',
									'The %d vehicles you added, your pages and your menu are not touched.',
									list.own,
									'mhm-rentiva'
								),
								list.own
						  )
						: __( 'Your pages and your menu are not touched.', 'mhm-rentiva' ) }
				</p>
			) }

			{ deletable.length > 0 && (
				<section className="mhm-sample-vehicles__group">
					<div className="mhm-sample-vehicles__head">
						<h3>
							{ sprintf(
								/* translators: %d: number of sample vehicles. */
								_n(
									'%d sample vehicle will be deleted',
									'%d sample vehicles will be deleted',
									deletable.length,
									'mhm-rentiva'
								),
								deletable.length
							) }
						</h3>
						<button
							type="button"
							className="mhm-sample-vehicles__plain"
							aria-expanded={ open }
							aria-controls="mhm-sample-vehicles-names"
							onClick={ () => setOpen( ! open ) }
						>
							{ open ? __( 'Hide the list', 'mhm-rentiva' ) : __( 'Show the list', 'mhm-rentiva' ) }
						</button>
					</div>
					<p className="mhm-sample-vehicles__small">
						{ __( 'They are deleted for good together with their photos; this cannot be undone.', 'mhm-rentiva' ) }
					</p>
					<ul id="mhm-sample-vehicles-names" className="mhm-sample-vehicles__names" hidden={ ! open }>
						{ deletable.map( ( vehicle ) => (
							<li key={ vehicle.id }>{ vehicle.title }</li>
						) ) }
					</ul>
				</section>
			) }

			{ changed.length > 0 && (
				<section className="mhm-sample-vehicles__group">
					<div className="mhm-sample-vehicles__head">
						<h3>
							{ sprintf(
								/* translators: %d: number of sample vehicles the site owner changed. */
								_n( 'You changed %d vehicle', 'You changed %d vehicles', changed.length, 'mhm-rentiva' ),
								changed.length
							) }
						</h3>
					</div>
					{ changed.map( ( vehicle ) => (
						<label
							key={ vehicle.id }
							className="mhm-sample-vehicles__choice"
							htmlFor={ `mhm-sample-vehicles-also-${ vehicle.id }` }
						>
							<input
								id={ `mhm-sample-vehicles-also-${ vehicle.id }` }
								type="checkbox"
								checked={ ticked.includes( vehicle.id ) }
								onChange={ () => toggle( vehicle.id ) }
							/>
							<span>
								{ withName(
									/* translators: <name/>: name of a vehicle. */
									__( 'Delete this one too: <name/>', 'mhm-rentiva' ),
									vehicle.title
								) }
								<br />
								<span className="mhm-sample-vehicles__small">
									{ changes( vehicle.what ?? [] ) } { __( 'Unticked, it stays on the site.', 'mhm-rentiva' ) }
								</span>
							</span>
						</label>
					) ) }
				</section>
			) }

			{ booked.length > 0 && (
				<section className="mhm-sample-vehicles__group">
					<div className="mhm-sample-vehicles__head">
						<h3>
							{ sprintf(
								/* translators: %d: number of sample vehicles. */
								_n(
									'%d vehicle cannot be deleted',
									'%d vehicles cannot be deleted',
									booked.length,
									'mhm-rentiva'
								),
								booked.length
							) }
						</h3>
					</div>
					{ booked.map( ( vehicle ) => (
						<p key={ vehicle.id } className="mhm-sample-vehicles__held">
							{ reason( vehicle ) } { vehicle.url && <a href={ vehicle.url }>{ linkText( vehicle ) }</a> }
						</p>
					) ) }
					<p className="mhm-sample-vehicles__small">
						{ booked.some( ( vehicle ) => vehicle.trashed )
							? __(
									'If it is your own test booking, delete it first, also from the Trash, then come back to this screen.',
									'mhm-rentiva'
							  )
							: __(
									'If it is your own test booking, delete it first, then come back to this screen.',
									'mhm-rentiva'
							  ) }
					</p>
				</section>
			) }

			<div className="mhm-sample-vehicles__buttons">
				{ back }
				{ deletable.length + changed.length > 0 && (
					<ConfirmButton
						variant="danger"
						size="compact"
						label={
							going > 0
								? sprintf(
										/* translators: %d: number of sample vehicles. */
										_n( 'Delete %d sample vehicle', 'Delete %d sample vehicles', going, 'mhm-rentiva' ),
										going
								  )
								: __( 'Delete the samples', 'mhm-rentiva' )
						}
						confirmText={ sprintf(
							/* translators: %d: number of sample vehicles. */
							_n(
								'Delete %d sample vehicle and its photos for good?',
								'Delete %d sample vehicles and their photos for good?',
								going,
								'mhm-rentiva'
							),
							going
						) }
						confirmLabel={ __( 'Yes, delete', 'mhm-rentiva' ) }
						cancelLabel={ _x( 'Cancel', 'sample vehicles: do not delete', 'mhm-rentiva' ) }
						busyText={ __( 'Deleting…', 'mhm-rentiva' ) }
						disabled={ 0 === going }
						onConfirm={ remove }
					/>
				) }
			</div>
		</div>
	);
}
