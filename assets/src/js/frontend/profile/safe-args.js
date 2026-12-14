/**
 * Helpers of the profile loaders.
 * Their params are read from the page, where any author can forge the elements in post content.
 */

// Args PHP sets for course tab and statistic. lang: WPML, pll-current-lang: Polylang.
const ALLOWED_ARGS = [ 'userID', 'query', 'layout', 'paged', 'status', 'lang', 'pll-current-lang' ];

// Drop other keys, e.g. rest_route and _method would send the viewer's nonce to another REST route.
export const pickProfileArgs = ( args ) => Object.fromEntries(
	Object.entries( args || {} ).filter( ( [ key ] ) => ALLOWED_ARGS.includes( key ) )
);

// Message of response is text, core REST errors repeat request values.
export const messageElement = ( message, className = 'lp-ajax-message' ) => {
	const el = document.createElement( 'div' );
	el.className = className;
	el.style.display = 'block';
	el.textContent = message || '';

	return el;
};
