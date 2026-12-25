// Run: node --test tests/Frontend/admin-author-select-xss.test.cjs
// Security: ?author= on admin list screens must not add attributes to select#author (DOM XSS).
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync( path.resolve( __dirname, '../../assets/src/js/admin/init-tom-select.js' ), 'utf8' )
	.replace( /^import .*$/m, '' )
	.replace( /export \{[^}]+\};/, 'globalThis.searchUserOnListPost = searchUserOnListPost;' );

function getSelect( t, urlParams ) {
	const dom = new JSDOM(
		`<form id="posts-filter"><input type="hidden" name="author" value="1">
		<p class="search-box"><input type="search" name="s"></p></form>`
	);
	t.after( () => dom.window.close() );

	const context = {
		document: dom.window.document,
		lpData: { urlParams, show_search_author_field: '1', i18n: { select_user: "Chercher l'auteur" } },
		Api: { admin: { apiSearchUsers: 'http://localhost/users' } },
	};
	vm.runInNewContext( source, context );
	context.searchUserOnListPost();

	assert.equal( dom.window.document.querySelector( 'input[name="author"]' ), null );
	return dom.window.document.querySelector( 'input[name="s"] + select#author' );
}

const attrs = ( el ) => el.getAttributeNames().sort();
const baseAttrs = [ 'class', 'data-struct', 'id', 'name', 'style' ];

test( 'injected author adds no attribute', ( t ) => {
	const payload = "x' class='create-course-modal lp-animation' onanimationstart='alert(document.domain)' x='";
	for ( const author of [ payload, "1' x='", [ payload ] ] ) {
		const el = getSelect( t, { author } );
		assert.deepEqual( attrs( el ), baseAttrs );
		assert.equal( el.className, 'select lp-tom-select' );
	}
} );

test( 'author ids are saved, also with a quote in the translated placeholder', ( t ) => {
	for ( const author of [ '1', '1,25' ] ) {
		const el = getSelect( t, { author } );
		assert.deepEqual( attrs( el ), [ ...baseAttrs, 'data-saved' ].sort() );
		assert.equal( JSON.parse( el.dataset.saved ), author );
		assert.equal( JSON.parse( el.dataset.struct ).setting.placeholder, "Chercher l'auteur" );
	}
} );

test( 'no author', ( t ) => {
	// PHP empty array is a JS array.
	assert.deepEqual( attrs( getSelect( t, [] ) ), baseAttrs );
} );
