const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const utils = fs.readFileSync( path.resolve( __dirname, '../../assets/src/js/utils.js' ), 'utf8' );
const slice = ( from, to ) => utils.slice( utils.indexOf( from ), utils.indexOf( to ) ).replace( 'export const', 'const' );
const source =
	slice( 'export const eventHandlers =', '/**\n * Debounce' ) +
	slice( 'export const toggleEnable =', '/**\n * Initialize custom fullscreen' );

function setup( t, attributes = '' ) {
	const dom = new JSDOM( `<label class="lp-toggle-enable">
		<input type="checkbox" class="lp-toggle-enable__input" value="" ${ attributes }>
		<span class="lp-toggle-enable__track"></span>
	</label>` );
	t.after( () => dom.window.close() );
	const document = dom.window.document;
	const context = vm.createContext( { document } );
	vm.runInContext( `${ source }; globalThis.toggleEnable = toggleEnable;`, context );

	return {
		toggleEnable: context.toggleEnable,
		document,
		toggle: document.querySelector( '.lp-toggle-enable' ),
		input: document.querySelector( 'input' ),
		track: document.querySelector( '.lp-toggle-enable__track' ),
	};
}

test( 'each click changes the state once, even when two scripts handle the toggle', ( t ) => {
	const env = setup( t );
	const calls = [];
	env.toggleEnable( ( el, isEnabled ) => calls.push( [ 'first', isEnabled ] ) );
	env.toggleEnable( ( el, isEnabled ) => calls.push( [ 'second', isEnabled ] ) );

	env.track.click();
	assert.equal( env.input.checked, true );
	assert.equal( env.input.value, '1' );
	assert.equal( env.toggle.classList.contains( 'is-enabled' ), true );

	env.input.click();
	assert.equal( env.input.checked, false );
	assert.equal( env.input.value, '0' );
	assert.equal( env.toggle.classList.contains( 'is-enabled' ), false );
	assert.deepEqual( calls, [ [ 'first', true ], [ 'second', true ], [ 'first', false ], [ 'second', false ] ] );
} );

test( 'a disabled toggle does not change', ( t ) => {
	const env = setup( t, 'disabled' );
	env.toggleEnable();
	env.track.click();
	assert.equal( env.input.checked, false );
} );

test( 'a toggle still works when an old add-on flips it and cancels the click', ( t ) => {
	const env = setup( t );
	env.toggleEnable();
	env.document.addEventListener( 'click', ( e ) => {
		e.preventDefault();
		const isEnabled = ! env.toggle.classList.contains( 'is-enabled' );
		env.toggle.classList.toggle( 'is-enabled', isEnabled );
		env.input.checked = isEnabled;
		env.input.value = isEnabled ? '1' : '0';
	} );

	env.track.click();
	assert.equal( env.input.checked, true );
	assert.equal( env.input.value, '1' );
} );
