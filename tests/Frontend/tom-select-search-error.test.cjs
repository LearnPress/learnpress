// Run: node --test tests/Frontend/tom-select-search-error.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );

const read = ( file ) => fs.readFileSync( path.resolve( __dirname, '../../', file ), 'utf8' );

function loadAdminUtils() {
	const source = read( 'assets/src/js/admin/utils-admin.js' )
		.replace( /import[\s\S]*?from '[^']+';/g, '' )
		.replace( /export \{[^}]+\};/, 'globalThis.AdminUtilsFunctions = AdminUtilsFunctions;' );
	const context = { console: { error: () => {} } };
	vm.runInNewContext( source, context );
	return context.AdminUtilsFunctions;
}

const setup = ( handleData ) => {
	const AdminUtilsFunctions = loadAdminUtils();
	const calls = { tom: [], onError: 0 };
	const cb = AdminUtilsFunctions.callBackTomSelectSearchAPI(
		( options ) => calls.tom.push( options ),
		{ success: handleData },
		() => calls.onError++
	);
	return { cb, calls };
};

test( 'valid response passes options to Tom Select', () => {
	const { cb, calls } = setup( () => [ { value: 1, text: 'a' } ] );
	cb.success( { data: { users: [] } } );
	assert.deepEqual( calls.tom, [ [ { value: 1, text: 'a' } ] ] );
	assert.equal( calls.onError, 0 );
} );

test( 'invalid response (handler returns undefined) still ends Tom Select load', () => {
	const { cb, calls } = setup( () => undefined );
	cb.success( { code: 'rest_cookie_invalid_nonce' } );
	assert.equal( calls.tom.length, 1 );
	assert.equal( calls.tom[ 0 ].length, 0 );
	assert.equal( calls.onError, 1 );
} );

test( 'handler throwing still ends Tom Select load', () => {
	const { cb, calls } = setup( () => {
		throw new TypeError( 'boom' );
	} );
	cb.success( {} );
	assert.equal( calls.tom.length, 1 );
	assert.equal( calls.onError, 1 );
} );

test( 'fetch error (non-JSON body) ends Tom Select load', () => {
	const { cb, calls } = setup( () => [] );
	cb.error( new SyntaxError( 'Unexpected token <' ) );
	assert.equal( calls.tom.length, 1 );
	assert.equal( calls.onError, 1 );
} );
