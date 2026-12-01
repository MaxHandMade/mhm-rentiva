/**
 * The admin page's language (the admin user's locale), not the browser's.
 *
 * WordPress turns its locale into <html lang> by swapping "_" for "-", which
 * is not always a tag Intl accepts (core's pt_PT_ao90 → "pt-PT-ao90" throws a
 * RangeError), so fall back to its language-region part, then to undefined
 * (the platform default).
 *
 * @return {string|undefined} A BCP 47 tag Intl accepts, or undefined.
 */
export function pageLocale() {
	const lang = document.documentElement.lang || '';
	for ( const candidate of [ lang, lang.split( '-' ).slice( 0, 2 ).join( '-' ) ] ) {
		if ( ! candidate ) {
			continue;
		}
		try {
			return Intl.DateTimeFormat.supportedLocalesOf( candidate ).length ? candidate : undefined;
		} catch ( e ) {
			// Not a valid language tag: try the shorter form.
		}
	}
	return undefined;
}
