// Run: node --test tests/Frontend/order-search-courses-xss.test.cjs
// Security: course title in the "add courses to order" popup must not add attributes or elements (stored XSS).
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync( path.resolve( __dirname, '../../assets/src/js/admin/order/add-courses-to-order.js' ), 'utf8' )
	.replace( /^import .*$/gm, '' )
	.replace( /^export default .*$/m, 'addCoursesToOrder();' );

function openPopup( t, courses ) {
	const dom = new JSDOM(
		`<div id="learn-press-order"><div class="lp-order-detail-items"></div><button id="learn-press-add-order-item"></button></div>
		<script type="text/html" id="learn-press-modal-search-items"><div id="modal-search-items"><input name="search">
		<ul class="search-results"></ul><div class="search-nav"></div><footer><button class="add"></button></footer></div></script>
		<div id="container-modal-search-items"></div>`
	);
	t.after( () => dom.window.close() );
	const { document } = dom.window;

	vm.runInNewContext( source, {
		document,
		DOMParser: dom.window.DOMParser,
		console,
		AdminUtilsFunctions: {
			fetchCourses: ( search, data, callBack ) =>
				callBack.success( { status: 'success', data: { courses, total_pages: 1 } } ),
		},
		lpUtils: { lpOnElementReady: ( selector, callBack ) => callBack( document.querySelector( selector ) ) },
	} );

	const open = () => document.querySelector( '#learn-press-add-order-item' ).click();
	open();
	return { document, open };
}

test( 'title can not inject attributes or elements', ( t ) => {
	const { document } = openPopup( t, [
		{ ID: '5', post_title: 'x" onmouseover="alert(1)' },
		{ ID: '6', post_title: '<img src=x onerror=alert(1)>B' },
		{ ID: '7', post_title: '&lt;img src=x onerror=alert(1)&gt;' },
	] );
	const items = [ ...document.querySelectorAll( '.search-results > li' ) ];

	assert.equal( items.length, 3 );
	assert.equal( document.querySelector( '.search-results img' ), null );
	for ( const item of items ) {
		assert.deepEqual( item.getAttributeNames().sort(), [ 'class', 'data-id', 'data-text', 'data-type' ] );
	}
	assert.equal( items[ 0 ].dataset.text, 'x" onmouseover="alert(1)' );
} );

test( 'entities are decoded and selected course stays checked', ( t ) => {
	const { document, open } = openPopup( t, [ { ID: '5', post_title: 'A &amp; "B"' } ] );
	const input = () => document.querySelector( 'input[name="selectedItems[]"]' );

	assert.equal( document.querySelector( '.lp-item-text' ).textContent, 'A & "B" (#5)' );
	assert.equal( input().value, '5' );
	assert.equal( input().checked, false );

	input().click();
	open();
	assert.equal( input().checked, true );
} );
