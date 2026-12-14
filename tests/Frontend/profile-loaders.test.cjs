// Run: node --test tests/Frontend/profile-loaders.test.cjs
// Regression: stored XSS by forged profile params in post content (rest_route, error message as HTML).
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const dir = path.resolve( __dirname, '../../assets/src/js' );
const load = ( file ) => fs
	.readFileSync( path.join( dir, file ), 'utf8' )
	.replace( /^import .*$/gm, '' )
	.replace( /^export default .*$/gm, '' )
	.replace( /export const/g, 'const' );
const source = [ 'utils.js', 'frontend/profile/safe-args.js', 'frontend/profile/course-tab.js', 'frontend/profile/statistic.js' ]
	.map( load )
	.join( '\n' );

const forged = JSON.stringify( { userID: 1, rest_route: '/wp/v2/users', _method: 'POST', method: 'POST', 'roles[0]': '<img>' } )
	.replace( /"/g, '&quot;' );
const message = 'The role <img src="x" onerror="alert(1)"> does not exist.';

async function run( t, html, loader ) {
	const dom = new JSDOM( html, { url: 'http://localhost' } );
	t.after( () => dom.window.close() );
	const requests = [];
	const context = {
		window: dom.window,
		document: dom.window.document,
		MutationObserver: dom.window.MutationObserver,
		URL,
		console,
		lpData: { lp_rest_url: 'http://localhost/wp-json/', user_id: 1, nonce: 'n' },
		fetch: ( url, options ) => {
			requests.push( { url: new URL( url ), options } );
			return Promise.resolve( { json: () => ( { status: 'error', message } ) } );
		},
	};
	context.window.IntersectionObserver = context.IntersectionObserver = class {
		observe() {}
	};
	vm.createContext( context );
	vm.runInContext( `${ source }\n${ loader }();`, context );
	await new Promise( ( resolve ) => setImmediate( resolve ) );

	assert.equal( requests.length, 1 );
	assert.deepEqual( [ ...requests[ 0 ].url.searchParams.keys() ].filter( ( key ) => key !== 'status' ), [ 'userID' ] );
	assert.equal( requests[ 0 ].options.method, 'GET' );
	assert.equal( dom.window.document.querySelector( 'img' ), null );
	assert.equal( dom.window.document.querySelector( '.lp-ajax-message' ).textContent, message );
}

test( 'course tab: drops unknown args and prints the message as text', ( t ) => run(
	t,
	`<div><input class="lp_profile_tab_input_param" value="${ forged }">
	<div class="learn-press-course-tab__filter__content" data-tab="all"></div></div>`,
	'courseTab'
) );

test( 'statistic: drops unknown args and prints the message as text', ( t ) => run(
	t,
	`<ul class="lp-profile-nav-tabs"><li class="active courses"></li></ul>
	<div class="learn-press-profile-course__statistic">
	<input name="args_query_user_courses_statistic" value="${ forged }"></div>`,
	'courseStatistics'
) );
