// Run: node --test tests/Frontend/mini-app-run.test.cjs
const assert = require( 'node:assert/strict' );
const { createHash } = require( 'node:crypto' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs.readFileSync( path.resolve( __dirname, '../../assets/src/js/frontend/mini-app-run.js' ), 'utf8' )
	.replace( /^export /gm, '' )
	.replace( /^import .*$/gm, '' )
	.split( 'const miniAppRunner =' )[ 0 ] + '\nglobalThis.MiniAppRunner = MiniAppRunner;\nglobalThis.sha256 = sha256;';

// Real listenElementCreated from utils.js.
const utils = fs.readFileSync( path.resolve( __dirname, '../../assets/src/js/utils.js' ), 'utf8' );
const listenElementCreated = utils
	.slice( utils.indexOf( 'export const listenElementCreated =' ), utils.indexOf( '/**\n * Listen element ready' ) )
	.replace( 'export const', 'const' );

const setup = ( data = { app_id: 5, draft: 0, title: 'Orders', ui: { html: '<p>Hi</p>' } } ) => {
	const { window } = new JSDOM( '<div class="lp-mini-app"></div>' );
	const { document } = window;
	const requests = [];
	window.lpAJAXG = { fetchAJAX: ( params, callBack ) => requests.push( { params, callBack } ) };
	const context = vm.createContext( { window, document, console, TextEncoder, btoa } );
	vm.runInContext( source, context );

	const elApp = document.querySelector( '.lp-mini-app' );
	elApp.dataset.app = JSON.stringify( data );
	const runner = new context.MiniAppRunner();
	runner.mount( elApp );

	const elFrame = elApp.querySelector( 'iframe' );
	const replies = [];
	const inner = { postMessage: ( message ) => replies.push( message ) };
	// jsdom does not run a sandboxed srcdoc: fake the window of the inner iframe.
	Object.defineProperty( elFrame, 'contentWindow', { value: { frames: [ inner ] } } );

	return { document, elApp, elFrame, inner, replies, requests, runner };
};

const query = ( more = {} ) => ( { type: 'lp-mini-app-query', sequence: 1, id: 'orders', filters: { year: 2026 }, ...more } );

test( 'both iframes are sandboxed without allow-same-origin and app content stays in the inner one', () => {
	const attack = '"></iframe><img id="escaped"></script><script>1</script>';
	const { elFrame } = setup( { app_id: 5, ui: { html: attack, css: attack, js: attack } } );
	assert.equal( elFrame.getAttribute( 'sandbox' ), 'allow-scripts' );

	const outer = new JSDOM( elFrame.srcdoc ).window.document;
	assert.equal( outer.querySelectorAll( 'script, #escaped' ).length, 0 );
	assert.equal( outer.querySelectorAll( 'iframe' ).length, 1 );
	assert.equal( outer.querySelector( 'iframe' ).getAttribute( 'sandbox' ), 'allow-scripts' );
	assert.match( outer.querySelector( 'meta[http-equiv]' ).content, /^default-src 'none'/ );

	const inner = new JSDOM( outer.querySelector( 'iframe' ).getAttribute( 'srcdoc' ) ).window.document;
	assert.equal( inner.head.children[ 1 ].httpEquiv, 'Content-Security-Policy' );
	const hash = createHash( 'sha256' ).update( [ ...inner.scripts ].at( -1 ).text ).digest( 'base64' );
	assert.ok( inner.head.children[ 1 ].content.includes( `script-src 'sha256-${ hash }';` ) );
} );

test( 'code of the app can use await at its top level, as the instruction for AI shows', () => {
	const { elFrame } = setup( { app_id: 5, ui: { js: 'const rows = await lpApp.query( "orders" ); // end' } } );
	const outer = new JSDOM( elFrame.srcdoc ).window.document;
	const inner = new JSDOM( outer.querySelector( 'iframe' ).getAttribute( 'srcdoc' ) ).window.document;
	assert.doesNotThrow( () => new vm.Script( [ ...inner.scripts ].at( -1 ).text ) );
} );

test( 'a query of the inner iframe is sent with the app id of the page and its rows are returned', () => {
	const { inner, replies, requests, runner } = setup();
	runner.onMessage( { source: inner, data: query( { app_id: 99, draft: 1 } ) } );

	assert.deepEqual( JSON.parse( JSON.stringify( requests[ 0 ].params ) ), {
		action: 'mini_app_query', app_id: 5, draft: 0, query_id: 'orders', filters: { year: 2026 },
	} );
	requests[ 0 ].callBack.success( { status: 'success', data: { rows: [ { count: 3 } ] } } );
	assert.deepEqual( replies[ 0 ].rows, [ { count: 3 } ] );
	assert.equal( replies[ 0 ].sequence, 1 );
} );

test( 'an error of the server is returned to the app', () => {
	const { inner, replies, requests, runner } = setup();
	runner.onMessage( { source: inner, data: query() } );
	requests[ 0 ].callBack.success( { status: 'error', message: 'No permission' } );
	assert.equal( replies[ 0 ].error, 'No permission' );
} );

test( 'messages from other windows, the outer iframe and unknown types are ignored', () => {
	const { elFrame, inner, replies, requests, runner } = setup();
	runner.onMessage( { source: {}, data: query() } );
	runner.onMessage( { source: null, data: query() } );
	runner.onMessage( { source: elFrame.contentWindow, data: query() } );
	runner.onMessage( { source: inner, data: { type: 'mini_app_delete' } } );
	runner.onMessage( { source: inner, data: null } );
	assert.equal( requests.length, 0 );
	assert.equal( replies.length, 0 );
} );

test( 'an app cannot flood the server and can query again when requests are completed', () => {
	const { inner, replies, requests, runner } = setup();
	for ( let i = 0; i < 25; i++ ) {
		runner.onMessage( { source: inner, data: query( { sequence: i } ) } );
	}
	assert.equal( requests.length, 20 );
	assert.equal( replies.length, 5 );

	requests[ 0 ].callBack.completed();
	runner.onMessage( { source: inner, data: query() } );
	assert.equal( requests.length, 21 );
} );

test( 'resize sets a limited height, and a removed app is forgotten', () => {
	const { elApp, elFrame, inner, requests, runner } = setup();
	runner.onMessage( { source: inner, data: { type: 'lp-mini-app-resize', height: 321 } } );
	assert.equal( elFrame.style.height, '321px' );
	runner.onMessage( { source: inner, data: { type: 'lp-mini-app-resize', height: 1e9 } } );
	assert.equal( elFrame.style.height, '20000px' );
	runner.onMessage( { source: inner, data: { type: 'lp-mini-app-resize', height: '1px;color:red' } } );
	assert.equal( elFrame.style.height, '20000px' );

	elApp.remove();
	runner.onMessage( { source: inner, data: query() } );
	assert.equal( requests.length, 0 );
	assert.equal( runner.apps.size, 0 );
} );

test( 'apps in the page and apps loaded later via AJAX are mounted once', async () => {
	const app = `<div class="lp-mini-app" data-app='{"app_id":1,"ui":{}}'></div>`;
	const { window } = new JSDOM( `${ app }<div class="lp-target"></div>` );
	const { document, MutationObserver } = window;
	const context = vm.createContext( { window, document, MutationObserver, TextEncoder, btoa } );
	vm.runInContext( `${ listenElementCreated }\nconst lpUtils = { listenElementCreated };\n${ source }`, context );
	const runner = new context.MiniAppRunner();
	runner.init();
	assert.equal( runner.apps.size, 1 );

	document.querySelector( '.lp-target' ).innerHTML = `<section>${ app }</section>${ app }`;
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	assert.equal( runner.apps.size, 3 );
	assert.equal( document.querySelectorAll( 'iframe' ).length, 3 );
} );

test( 'sha256 is the same as the one of node', () => {
	const context = vm.createContext( { window: {}, TextEncoder, btoa } );
	vm.runInContext( source, context );
	for ( const text of [ '', 'abc', 'Báo cáo 🎓', 'a'.repeat( 55 ), 'a'.repeat( 56 ), 'a'.repeat( 64 ), 'é'.repeat( 5000 ) ] ) {
		assert.equal( context.sha256( text ), createHash( 'sha256' ).update( text ).digest( 'base64' ) );
	}
} );
