// Run: node --test tests/Frontend/course-builder-form-state.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync( path.resolve( __dirname, '../../assets/src/js/frontend/course-builder/builder-form-state.js' ), 'utf8' )
	.replace( /^import .*$/gm, '' )
	.replace( /^export /gm, '' );

function setup() {
	const { window } = new JSDOM(
		`<button class="cb-btn-main-action"></button>
		<div class="lp-cb-tab-content">
			<input id="title" value="Course">
			<input type="checkbox" id="check" checked>
			<input type="radio" name="level" id="a" checked><input type="radio" name="level" id="b">
			<select multiple id="multi"><option value="1" selected>1</option><option value="2">2</option></select>
			<input type="hidden" id="thumb" value="5">
			<div id="lp-course-edit-curriculum"><input id="section" value="Section"></div>
		</div>`
	);
	const { document } = window;
	const listeners = {};
	// Debounced callback waits until the test runs it.
	let runDebounced = () => {};
	const debounce = ( fn ) => () => ( runDebounced = fn );
	const editor = { content: '<p>a</p>', initialized: true, getContent() { return this.content; }, on( names, fn ) { listeners[ names ] = fn; } };
	window.tinymce = { get: () => [ editor ], on() {} };
	Object.defineProperty( document, 'readyState', { value: 'complete' } );
	vm.createContext( Object.assign( listeners, { window, document, debounce } ) );
	const formState = vm.runInContext( `${ source }; getFormState();`, listeners );

	const $ = ( id ) => document.getElementById( id );
	const fire = ( el, type ) => el.dispatchEvent( new window.Event( type, { bubbles: true } ) );
	return {
		document,
		window,
		formState,
		$,
		fire,
		type: ( id, value ) => {
			$( id ).value = value;
			fire( $( id ), 'input' );
		},
		edit: ( content ) => {
			editor.content = content;
			listeners[ 'change keyup' ]();
		},
		wait: () => runDebounced(),
		// True when the browser would ask before leaving, the save button must agree.
		warns: () => {
			const event = new window.Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( event );
			assert.equal( document.querySelector( 'button' ).classList.contains( 'has-changes' ), event.defaultPrevented );
			return event.defaultPrevented;
		},
	};
}

test( 'undoing an edit clears the warning', () => {
	const { type, warns, $ } = setup();
	assert.equal( warns(), false );
	type( 'title', 'Course 2' );
	assert.equal( warns(), true );
	type( 'title', 'Course' );
	assert.equal( warns(), false );

	$( 'check' ).click();
	assert.equal( warns(), true );
	$( 'check' ).click();
	assert.equal( warns(), false );

	$( 'b' ).click();
	assert.equal( warns(), true );
	$( 'a' ).click();
	assert.equal( warns(), false );
} );

test( 'one reverted field does not hide another changed one', () => {
	const { type, edit, warns } = setup();
	type( 'title', 'Course 2' );
	edit( '<p>b</p>' );
	type( 'title', 'Course' );
	assert.equal( warns(), true );
	edit( '<p>a</p>' );
	assert.equal( warns(), false );
} );

test( 'multi select and values set from JS are compared too', () => {
	const { $, fire, formState, warns } = setup();
	$( 'multi' ).options[ 1 ].selected = true;
	fire( $( 'multi' ), 'change' );
	assert.equal( warns(), true );
	$( 'multi' ).options[ 1 ].selected = false;
	fire( $( 'multi' ), 'change' );
	assert.equal( warns(), false );

	$( 'thumb' ).value = '9';
	formState.check( $( 'thumb' ) );
	assert.equal( warns(), true );
	$( 'thumb' ).value = '5';
	formState.check( $( 'thumb' ) );
	assert.equal( warns(), false );
} );

test( 'saving makes the current values the saved ones', () => {
	const { document, window, type, warns } = setup();
	type( 'title', 'Course 2' );
	document.dispatchEvent( new window.CustomEvent( 'lp-course-builder-saved' ) );
	assert.equal( warns(), false );
	type( 'title', 'Course' );
	assert.equal( warns(), true );
} );

test( 'curriculum is ignored, fields added later are tracked', () => {
	const { document, $, fire, type, warns } = setup();
	type( 'section', 'x' );
	assert.equal( warns(), false );

	document.querySelector( '.lp-cb-tab-content' ).insertAdjacentHTML( 'beforeend', '<input id="late" value="old">' );
	fire( $( 'late' ), 'focusin' );
	type( 'late', 'new' );
	assert.equal( warns(), true );
	type( 'late', 'old' );
	assert.equal( warns(), false );
} );

test( 'the form cannot be edited while a save request runs', () => {
	const { document, formState } = setup();
	formState.lock( true );
	assert.equal( document.querySelector( '.lp-cb-tab-content' ).inert, true );
	formState.lock( false );
	assert.equal( document.querySelector( '.lp-cb-tab-content' ).inert, false );
} );

test( 'typing in TinyMCE is compared after a delay, or at once when leaving', () => {
	const { document, window, edit, wait, warns } = setup();
	const hasChanges = () => document.querySelector( 'button' ).classList.contains( 'has-changes' );
	edit( '<p>b</p>' );
	assert.equal( hasChanges(), false );
	wait();
	assert.equal( hasChanges(), true );

	edit( '<p>a</p>' );
	assert.equal( warns(), false );

	// Saved before the delay ends.
	edit( '<p>c</p>' );
	document.dispatchEvent( new window.CustomEvent( 'lp-course-builder-saved' ) );
	wait();
	assert.equal( hasChanges(), false );
} );
