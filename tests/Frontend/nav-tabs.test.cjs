/* eslint-env node */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const utils = fs.readFileSync( path.resolve( __dirname, '../../assets/src/js/utils.js' ), 'utf8' );
const source = utils.slice( utils.indexOf( 'export const initNavTabsToCenter' ) ).replace( 'export const', 'const' );

// Menu 300px wide at x = 0, tabs 100px wide.
const setup = ( t, html, selector ) => {
	const dom = new JSDOM( html, { runScripts: 'outside-only' } );
	t.after( () => dom.window.close() );
	const doc = dom.window.document;
	const scrolls = [];
	const rect = ( el, left, width ) => ( el.getBoundingClientRect = () => ( { left, width } ) );
	const elNav = doc.querySelector( '.nav' );
	rect( elNav, 0, 300 );
	elNav.scrollBy = ( opts ) => scrolls.push( { ...opts } );
	[ ...elNav.children ].forEach( ( el, i ) => rect( el, i * 100, 100 ) );

	Object.defineProperty( doc, 'readyState', { value: 'complete' } );
	vm.runInContext( `( () => { ${ source }; initNavTabsToCenter( '${ selector }' ); } )()`, dom.getInternalVMContext() );

	return { dom, doc, scrolls };
};

const tabs = ( classes ) => `<ul class="nav ${ classes }">
	<li><a>1</a></li><li><a>2</a></li><li><a>3</a></li><li class="active"><a>4</a><ul><li class="active"><a>4.1</a></li></ul></li><li><a><b>5</b></a></li>
</ul>`;

for ( const classes of [ 'lp-be-nav-tab', 'lp-profile-nav-tabs', 'learn-press-tabs__nav', 'learn-press-filters' ] ) {
	test( `${ classes }: active tab is centered on load, clicked tab slides to the center`, ( t ) => {
		const { dom, doc, scrolls } = setup( t, tabs( classes ), '.lp-be-nav-tab, .lp-profile-nav-tabs, .learn-press-tabs__nav, .learn-press-filters' );
		assert.deepEqual( scrolls, [ { left: 200, behavior: 'instant' } ] );

		// The page may stop the event.
		doc.body.addEventListener( 'click', ( e ) => e.stopPropagation() );
		doc.querySelector( 'b' ).dispatchEvent( new dom.window.MouseEvent( 'click', { bubbles: true } ) );
		assert.deepEqual( scrolls[ 1 ], { left: 300, behavior: 'smooth' } );
	} );
}

test( 'course tabs work, no active tab and a click on the menu itself do nothing', ( t ) => {
	const { dom, doc, scrolls } = setup( t, `<div class="TabsDragScroll">${ tabs( '' ).replaceAll( 'class="active"', '' ) }</div>`, '.TabsDragScroll ul' );
	doc.querySelector( '.nav' ).dispatchEvent( new dom.window.MouseEvent( 'click', { bubbles: true } ) );
	assert.equal( scrolls.length, 0 );

	doc.querySelector( 'b' ).dispatchEvent( new dom.window.MouseEvent( 'click', { bubbles: true } ) );
	assert.deepEqual( scrolls, [ { left: 300, behavior: 'smooth' } ] );
} );
