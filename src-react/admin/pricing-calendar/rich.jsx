import { createInterpolateElement, isValidElement } from '@wordpress/element';

/**
 * Put elements and names into a translated sentence. They go in as tags, not
 * through sprintf: a name typed by a manager may itself contain "<".
 *
 * @param {string} text   Translated text with `<token/>` placeholders.
 * @param {Object} values Text or element per token.
 * @return {*} A React element.
 */
export function rich( text, values ) {
	return createInterpolateElement(
		text,
		Object.fromEntries(
			Object.entries( values ).map( ( [ token, value ] ) => [ token, isValidElement( value ) ? value : <>{ value }</> ] )
		)
	);
}
