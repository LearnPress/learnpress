// Run: node --test tests/Frontend/edit-question-answers.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync( path.resolve( __dirname, '../../assets/src/js/admin/edit-question.js' ), 'utf8' )
	.replace( /^import .*$/gm, '' )
	.replace( /^export /gm, '' );

const item = ( id, title, input, clone = '' ) =>
	`<div class="lp-question-answer-item ${ clone }" data-answer-id="${ id }">
		<input class="lp-question-answer-title-input lp-auto-save-question-answer" value="${ title }">
		<span class="lp-btn-delete-question-answer"></span>
		${ input ? `<input type="${ input }" name="true" class="lp-input-answer-set-true" ${ id === 1 ? 'checked' : '' }>` : '' }
	</div>`;

const settle = () => new Promise( setImmediate );

// Input to choose the correct answer: radio (single choice, true/false), checkbox (multi choice), none (sorting choice).
function setup( input = 'radio' ) {
	const answers = [ 1, 2, 3 ].map( ( id ) => ( {
		question_answer_id: id,
		title: `Default ${ id }`,
		value: `v${ id }`,
		is_true: id === 1 || ! input ? 'yes' : '',
		order: id,
	} ) );
	const { window } = new JSDOM( `<div class="lp-question-edit-main" data-question-id="9"><div class="lp-answers-config">
		${ answers.map( ( { question_answer_id: id, title } ) => item( id, title, input ) ).join( '' ) }${ item( 0, '', input, 'clone' ) }
		<div class="lp-question-answer-item-add-new"><input class="lp-question-answer-title-new-input"><button class="lp-btn-add-question-answer"></button></div>
	</div></div>` );
	const { document } = window;
	document.querySelector( '.lp-answers-config' ).dataset.answers = JSON.stringify( answers );
	const timers = new Map();
	const sent = [];
	const toasts = [];
	const server = {};
	let timerId = 0;
	let answerId = 3;
	// Same as PHP: insert answers without id, delete the ones missing in the list. Replies wait while server.hold.
	server.answers = answers;
	server.waiting = [];
	window.lpAJAXG = {
		fetchAJAX: ( data, callBack ) => {
			const list = JSON.parse( JSON.stringify( data.answers ) );
			const fail = server.fail;
			sent.push( list );
			const reply = () => {
				if ( fail ) {
					callBack.error( 'failed' );
				} else {
					const added = Array.isArray( list ) && list.find( ( answer ) => ! answer.question_answer_id );
					if ( added ) {
						added.question_answer_id = ++answerId;
						added.value = `v${ answerId }`;
					}
					server.answers = list;
					callBack.success( { status: 'success', data: added ? { new_question_answer: added } : {} } );
				}
				callBack.completed();
			};
			if ( server.hold ) {
				server.waiting.push( reply );
			} else {
				reply();
			}
		},
	};
	const context = vm.createContext( {
		window,
		document,
		setTimeout: ( fn ) => ( timers.set( ++timerId, fn ), timerId ),
		clearTimeout: ( id ) => timers.delete( id ),
		lpUtils: { lpOnElementReady() {}, lpShowHideEl() {}, lpSetLoadingEl() {} },
		lpToastify: { show: ( message ) => toasts.push( message ) },
		lpData: { i18n: {} },
		SweetAlert: { fire: async () => ( { isConfirmed: true } ) },
	} );
	vm.runInContext( source, context );
	const call = ( method, target ) =>
		vm.runInContext( `( args ) => new EditQuestion().${ method }( args )`, context )( { e: { preventDefault() {} }, target } );
	const titleInput = ( id ) => document.querySelector( `[data-answer-id="${ id }"] .lp-question-answer-title-input` );
	return {
		window,
		call,
		sent,
		toasts,
		server,
		titles: () => server.answers.map( ( { title } ) => title ),
		choose: ( id ) => {
			const el = document.querySelector( `[data-answer-id="${ id }"] .lp-input-answer-set-true` );
			el.checked = true;
			call( 'autoUpdateAnswer', titleInput( id ) );
		},
		chosen: () => document.querySelector( '.lp-input-answer-set-true:checked' ).closest( '.lp-question-answer-item' ).dataset.answerId,
		edit: ( id, title ) => {
			titleInput( id ).value = title;
			call( 'autoUpdateAnswer', titleInput( id ) );
		},
		add: async ( title ) => {
			document.querySelector( '.lp-question-answer-title-new-input' ).value = title;
			call( 'addQuestionAnswer', document.querySelector( '.lp-btn-add-question-answer' ) );
			await settle();
		},
		remove: async ( id ) => {
			call( 'deleteQuestionAnswer', document.querySelector( `[data-answer-id="${ id }"] .lp-btn-delete-question-answer` ) );
			await settle();
		},
		// Run the waiting auto saves.
		flush: async () => {
			timers.forEach( ( fn, id ) => ( timers.delete( id ), fn() ) );
			await settle();
		},
		// Send the replies the server holds, until no request is left.
		release: async () => {
			while ( server.waiting.length ) {
				server.waiting.shift()();
				await settle();
			}
		},
	};
}

[ 'radio', 'checkbox', '' ].forEach( ( input ) => test( `adding answers keeps the titles saved before (${ input || 'no input' })`, async () => {
	const { edit, add, flush, titles, server } = setup( input );
	[ 'A', 'B', 'C' ].forEach( ( title, index ) => edit( index + 1, title ) );
	await flush();
	await add( 'D' );
	assert.deepEqual( titles(), [ 'A', 'B', 'C', 'D' ] );
	await add( 'E' );
	edit( 5, 'E2' );
	await flush();
	assert.deepEqual( titles(), [ 'A', 'B', 'C', 'D', 'E2' ] );
	assert.deepEqual( server.answers.map( ( answer ) => answer.question_answer_id ), [ 1, 2, 3, 4, 5 ] );
	assert.deepEqual( server.answers.map( ( answer ) => answer.is_true ), input ? [ 'yes', '', '', '', '' ] : [ 'yes', 'yes', 'yes', '', '' ] );
} ) );

test( 'adding and editing before the server replies keeps every answer', async () => {
	const { edit, add, flush, release, titles, sent, server } = setup();
	server.hold = true;
	await add( 'D' );
	await add( 'E' );
	edit( 1, 'A' );
	await flush();
	assert.equal( sent.length, 1 );
	await release();
	assert.deepEqual( titles(), [ 'A', 'Default 2', 'Default 3', 'D', 'E' ] );
	assert.deepEqual( server.answers.map( ( answer ) => answer.question_answer_id ), [ 1, 2, 3, 4, 5 ] );
} );

test( 'an edit still waiting is saved when adding or deleting fails', async () => {
	for ( const action of [ 'add', 'remove' ] ) {
		const editor = setup();
		editor.edit( 1, 'A' );
		editor.server.fail = true;
		await editor[ action ]( 3 );
		editor.server.fail = false;
		await editor.flush();
		assert.deepEqual( editor.titles(), [ 'A', 'Default 2', 'Default 3' ] );
	}
} );

test( 'deleting an answer keeps the titles saved before', async () => {
	const { edit, remove, flush, titles } = setup();
	edit( 1, 'A' );
	await flush();
	await remove( 2 );
	assert.deepEqual( titles(), [ 'A', 'Default 3' ] );
} );

test( 'a failed save goes back to the last saved correct answer', async () => {
	const { choose, chosen, flush, release, server } = setup();
	choose( 2 );
	await flush();
	server.fail = true;
	choose( 3 );
	await flush();
	assert.equal( chosen(), '2' );

	// Not when another answer is chosen before the reply.
	server.hold = true;
	choose( 3 );
	await flush();
	server.fail = false;
	choose( 1 );
	await release();
	assert.equal( chosen(), '1' );
} );

test( 'a failed save shows the error for a question without correct answer inputs', async () => {
	const { edit, flush, toasts, server } = setup( '' );
	server.fail = true;
	edit( 1, 'A' );
	await flush();
	assert.deepEqual( toasts, [ 'failed' ] );
} );

test( 'fill in blanks keeps the text typed in the Code tab', async () => {
	const { window, call, sent } = setup();
	const { document } = window;
	const elAnswersConfig = document.querySelector( '.lp-answers-config' );
	elAnswersConfig.dataset.answers = JSON.stringify( { question_answer_id: 1, title: 'old' } );
	elAnswersConfig.innerHTML = '<button class="lp-btn-fib-save-content"></button><button class="lp-btn-fib-delete-all-blanks"></button><div></div>';
	const elOptions = elAnswersConfig.lastElementChild;
	const code = '<span class="lp-question-fib-input" data-id="b1">new</span> text';
	const textarea = document.createElement( 'textarea' );
	textarea.value = code;
	// Same as TinyMCE: load() reads the textarea, save() writes it.
	const body = document.createElement( 'div' );
	body.innerHTML = 'old';
	window.tinymce = {
		get: () => ( {
			isHidden: () => true,
			load: () => ( body.innerHTML = textarea.value ),
			save: () => ( textarea.value = body.innerHTML ),
			getContent: () => body.innerHTML,
			dom: {
				select: ( selector ) => [ ...body.querySelectorAll( selector ) ],
				remove: ( el ) => el.replaceWith( ...el.childNodes ),
			},
		} ),
	};

	call( 'fibSaveContent', document.querySelector( '.lp-btn-fib-save-content' ) );
	assert.equal( sent.at( -1 ).title, code );

	elOptions.className = source.match( /elFibBlankOptions: '\.([^']+)'/ )[ 1 ];
	call( 'fibDeleteAllBlanks', document.querySelector( '.lp-btn-fib-delete-all-blanks' ) );
	await new Promise( setImmediate );
	assert.equal( sent.at( -1 ).title, 'new text' );
	assert.equal( textarea.value, 'new text' );
} );
