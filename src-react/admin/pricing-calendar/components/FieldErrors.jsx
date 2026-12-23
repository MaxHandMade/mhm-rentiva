/**
 * The messages of one field. The field points here with aria-describedby.
 *
 * @param {Object}   props
 * @param {string}   props.id
 * @param {string[]} props.messages
 */
export default function FieldErrors( { id, messages } ) {
	if ( ! messages.length ) {
		return null;
	}
	return (
		<div id={ id } className="mhm-pricing-calendar__errors">
			{ messages.map( ( message, index ) => <p key={ index }>{ message }</p> ) }
		</div>
	);
}

/**
 * The aria attributes of a field with messages below it.
 *
 * @param {string}   errorsId    The id given to FieldErrors.
 * @param {string[]} messages
 * @param {string}   description Id of a help text, if any.
 * @return {Object} Props for the field.
 */
export function errorProps( errorsId, messages, description ) {
	const invalid = messages.length > 0;
	return {
		'aria-invalid': invalid ? 'true' : undefined,
		'aria-describedby': [ description, invalid && errorsId ].filter( Boolean ).join( ' ' ) || undefined,
	};
}
