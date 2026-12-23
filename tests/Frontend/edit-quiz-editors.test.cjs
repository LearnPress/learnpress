// Run: node --test tests/Frontend/edit-quiz-editors.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const read = ( file ) =>
	fs
		.readFileSync( path.resolve( __dirname, '../../assets/src/js/admin', file ), 'utf8' )
		.replace( /^import .*$/gm, '' )
		.replace( /^export /gm, '' );

const question = ( id ) =>
	`<div class="lp-question-item lp-collapse" data-question-id="${ id }"><div class="lp-question-edit-main" data-question-id="${ id }">
		<textarea id="lp-question-description-${ id }" class="lp-editor-tinymce lp-auto-save-question"></textarea>
		<textarea id="lp-question-hint-${ id }" class="lp-editor-tinymce lp-auto-save-question"></textarea>
	</div></div>`;

function setup( source, globals = {} ) {
	const { window } = new JSDOM( `<div class="lp-question-toggle-all lp-collapse"></div>${ question( 1 ) }${ question( 2 ) }` );
	const timers = new Map();
	const sent = [];
	let id = 0;
	window.lpAJAXG = { fetchAJAX: ( { args, action, ...data } ) => sent.push( data ) };
	const context = vm.createContext( {
		window,
		document: window.document,
		setTimeout: ( fn ) => ( timers.set( ++id, fn ), id ),
		clearTimeout: ( timer ) => timers.delete( timer ),
		lpUtils: { lpOnElementReady() {} },
		LpPopupSelectItemToAdd: class { init() {} },
		...globals,
	} );
	return {
		run: ( code ) => vm.runInContext( code, context ),
		load: () => vm.runInContext( source, context ),
		$: ( selector ) => window.document.querySelector( selector ),
		sent,
		// Run one waiting timer, false when there is none.
		tick: () => {
			const [ timer, fn ] = timers.entries().next().value || [];
			timers.delete( timer );
			fn?.();
			return !! fn;
		},
	};
}

test( 'auto save keeps the edits of every field and question', () => {
	const { load, run, $, sent, tick } = setup( read( 'edit-question.js' ) );
	load();
	const save = run( '( target ) => new EditQuestion().autoUpdateQuestion( { target } )' );
	const edit = ( id, value ) => {
		$( id ).value = value;
		save( $( id ) );
	};

	edit( '#lp-question-description-1', 'D' );
	edit( '#lp-question-description-1', 'D1' );
	edit( '#lp-question-hint-1', 'H1' );
	edit( '#lp-question-description-2', 'D2' );
	while ( tick() );

	assert.deepEqual( JSON.parse( JSON.stringify( sent ) ), [
		{ question_id: '1', question_description: 'D1', question_hint: 'H1' },
		{ question_id: '2', question_description: 'D2' },
	] );
} );

test( 'editors are created only when a question is opened, once', () => {
	const { load, run, $, tick } = setup( read( 'edit-quiz.js' ) );
	load();
	run( `var created = []; editQuestion = { initTinyMCE: ( el ) => created.push( el.dataset.questionId ) };
		var quiz = new EditQuiz(); quiz.elEditQuizWrap = document;` );
	const created = () => run( 'created.join()' );
	const item = $( '.lp-question-item' );
	const init = run( '( el ) => quiz.initQuestionEditors( el )' );
	const toggleAll = () => run( '( target ) => quiz.toggleQuestionAll( { target } )' )( $( '.lp-question-toggle-all' ) );

	init( item );
	assert.equal( created(), '' );
	item.classList.remove( 'lp-collapse' );
	init( item );
	init( item );
	assert.equal( created(), '1' );

	// Collapsing all while still opening stops the rest.
	toggleAll();
	toggleAll();
	assert.equal( tick(), false );
	assert.equal( created(), '1' );

	toggleAll();
	// Clicking a question while still opening marks the button as collapsed.
	run( 'quiz.checkAllQuestionsCollapsed()' );
	while ( tick() );
	assert.equal( created(), '1,2' );
	assert.equal( $( '.lp-question-item.lp-collapse' ), null );
	assert.equal( $( '.lp-question-toggle-all' ).classList.contains( 'lp-collapse' ), false );
} );

test( 'dragging creates the editors of the dragged question again, if it had any', () => {
	const { load, run, $ } = setup( read( 'edit-quiz.js' ), { Sortable: class { constructor( el, options ) { el.options = options; } } } );
	load();
	run( `var created = []; editQuestion = { initTinyMCE: ( el ) => created.push( el.dataset.questionId ) };
		var quiz = new EditQuiz(); quiz.elEditListQuestions = document.body; quiz.sortAbleQuestion();` );
	const item = $( '.lp-question-item' );
	const drop = () => $( 'body' ).options.onEnd( { item } );

	drop();
	assert.equal( run( 'created.join()' ), '' );
	item.classList.remove( 'lp-collapse' );
	run( '( el ) => quiz.initQuestionEditors( el )' )( item );
	drop();
	assert.equal( run( 'created.join()' ), '1,1' );
} );

test( 'creating an editor again keeps the text typed in the Code tab', () => {
	const { load, run, $ } = setup( read( 'edit-question.js' ) );
	load();
	const textarea = $( '#lp-question-hint-1' );
	const reInit = ( hidden ) => {
		textarea.value = 'code';
		run( '( tinymce ) => ( window.tinymce = tinymce )' )( {
			get: () => ( { isHidden: () => hidden } ),
			// TinyMCE writes the Visual content back when it is removed.
			execCommand: ( command ) => command === 'mceRemoveEditor' && ( textarea.value = 'visual' ),
		} );
		run( '( id ) => new EditQuestion().reInitTinymce( id )' )( textarea.id );
		return textarea.value;
	};
	assert.equal( reInit( true ), 'code' );
	assert.equal( reInit( false ), 'visual' );
} );

test( 'answers of questions added from the bank can be sorted', () => {
	const { load, run, $ } = setup( read( 'edit-quiz.js' ), { lpToastify: { show() {} } } );
	load();
	$( '.lp-question-item' ).dataset.questionId = '7';
	run( '( html ) => ( window.lpAJAXG.fetchAJAX = ( data, { success } ) => success( { status: "success", data: { html_edit_question: { 7: html } } } ) )' )( question( 7 ) );
	run( `var sorted = []; editQuestion = { sortAbleQuestionAnswer: ( el ) => sorted.push( el ) };
		var quiz = new EditQuiz(); quiz.elEditQuizWrap = document; quiz.updateCountItems = () => {};
		quiz.addQuestionsSelectedToQuiz( [] );` );
	assert.equal( run( 'sorted.length' ), 1 );
	assert.equal( run( 'sorted[ 0 ]' ), $( '[data-question-id="7"]' ) );
} );
