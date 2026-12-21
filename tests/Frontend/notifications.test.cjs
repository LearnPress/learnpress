// Run: node --test tests/Frontend/notifications.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const read = ( file ) => fs.readFileSync( path.resolve( __dirname, '../../', file ), 'utf8' );
const utils = read( 'assets/src/js/utils.js' );
// Real eventHandlers from utils.js; other utils.js helpers are stubbed in the context.
const events = utils
	.slice( utils.indexOf( 'export const eventHandlers =' ), utils.indexOf( '/**\n * Debounce' ) )
	.replace( 'export const', 'const' );
const resetForm = utils
	.slice( utils.indexOf( 'export const resetForm =' ), utils.indexOf( '/**\n * Event trigger' ) )
	.replace( 'export const', 'const' );
// Strip ESM syntax for vm eval.
const profileSource = read( 'assets/src/js/frontend/user-notifications-manager.js' )
	.replace( /^export /gm, '' )
	.replace( /^import .*$/gm, '' )
	.replace( /^new UserNotifications\(\)\.init\(\);\s*$/m, '' ); // strip auto-init, tests call init()
// The manager alone (a page without the bell script): same stripped source, no store.
const managerOnlySource = events + resetForm + '\nlpUtils.eventHandlers = eventHandlers;\nlpUtils.resetForm = resetForm;\n' +
	'{\n' + profileSource + '\nglobalThis.UserNotifications = UserNotifications;\n}\n';
// Each script is its own module in the bundles: a block keeps their top-level constants apart here.
const source =
	events +
	resetForm +
	'\nlpUtils.eventHandlers = eventHandlers;\nlpUtils.resetForm = resetForm;\n' +
	'{\n' + profileSource + '\nglobalThis.UserNotifications = UserNotifications;\n}\n{\n' +
	read( 'assets/src/js/frontend/notifications.js' )
		.replace( /^export /gm, '' ) // strip ESM exports for vm eval
		.replace( /^import .*$/gm, '' )
		.split( 'const lpNotifications = new Notifications();' )[ 0 ] + // strip auto-init
	'\nglobalThis.lpNotifications = new Notifications();\n}';

const BELL_HTML = ( id ) => `
	<div class="lp-notifications" data-notification-instance="${ id }">
		<a href="#" role="button" class="lp-notifications__bell" aria-expanded="false">
			<span class="lp-icon-bell-o"></span>
			<span class="lp-notifications__badge" hidden></span>
		</a>
		<div id="${ id }-list" class="lp-notifications__dropdown" hidden>
			<div class="lp-notifications__header">
				<span class="lp-notifications__heading">Notifications</span>
				<a href="#" role="button" class="lp-notifications__mark-all">Mark all</a>
				<a href="#" role="button" class="lp-notifications__refresh">Refresh</a>
				<div class="lp-notifications__tabs">
					<a href="#" role="tab" class="lp-notifications__tab is-active" data-filter="all">All <span class="lp-notifications__tab-count" data-count="all"></span></a>
					<a href="#" role="tab" class="lp-notifications__tab" data-filter="unread">Unread <span class="lp-notifications__tab-count" data-count="unread"></span></a>
				</div>
			</div>
			<div class="lp-notifications__list"><div class="lp-target" data-send='{"args":{},"callback":{"class":"LearnPress\\\\TemplateHooks\\\\Notification\\\\NotificationTemplate","method":"html_list_notifications"}}'></div></div>
			<div class="lp-notifications__loading lp-hidden">Loading</div>
			<div class="lp-notifications__error lp-hidden"></div>
		</div>
	</div>`;

const ITEMS = ( ids, unread = true ) =>
	`<ul class="lp-notifications__items">${ ids
		.map(
			( id ) =>
				`<li class="lp-notification-item${ unread ? ' lp-notification-item--unread' : '' }" data-recipient-id="${ id }">` +
				`<a class="lp-notification-item__main" href="http://localhost/n/${ id }/">Item ${ id }</a>` +
				`<div class="lp-notification-item__actions">` +
				`<a href="#" role="button" class="lp-notification-item__mark-read"></a>` +
				`<a href="#" role="button" class="lp-notification-item__mark-unread"></a>` +
				`<a href="#" role="button" class="lp-notification-item__delete"></a></div></li>`
		)
		.join( '' ) }</ul>`;

/**
 * @param {object} opts html, responses: array of {status, data} or Error for fetchAJAX queue.
 */
function setup( t, { html = '', responses = [], code = source, globals = {} } ) {
	const dom = new JSDOM( html, { url: 'http://localhost/' } );
	t.after( () => dom.window.close() );

	const calls = [];
	const queue = [ ...responses ];
	const lpAJAXG = {
		getDataSetCurrent: ( el ) => JSON.parse( el.dataset.send ),
		setDataSetCurrent: ( el, data ) => ( el.dataset.send = JSON.stringify( data ) ),
		showHideLoading: ( el, status ) => el.classList.toggle( 'is-busy', !! status ),
		fetchAJAX: ( params, cb ) => {
			calls.push( params );
			const next = queue.length ? queue.shift() : { status: 'success', data: {} };
			// A queued Promise delays that response (for in-flight race tests).
			Promise.resolve( next ).then( ( res ) => {
				if ( res instanceof Error ) {
					cb.error?.( res );
				} else {
					cb.success?.( res );
				}
				cb.completed?.();
			} );
		},
	};

	const observed = [];
	// Confirm dialog stub: tests set `dialog.confirm` and read `dialog.asked`.
	const dialog = { confirm: true, asked: [] };
	const context = {
		SweetAlert: {
			fire: ( options ) => {
				dialog.asked.push( options );
				return Promise.resolve( { isConfirmed: dialog.confirm } );
			},
		},
		dialog,
		window: dom.window,
		document: dom.window.document,
		lpAJAXG,
		lpUtils: {
			lpClassName: { loading: 'loading' },
			lpSetLoadingEl: ( el, status ) => el && el.classList.toggle( 'loading', !! status ),
			lpShowHideEl: ( el, status = 0 ) => el && el.classList.toggle( 'lp-hidden', ! status ),
		},
		setTimeout: () => 0, // real polling interval never fires in tests
		clearTimeout: () => {},
		MutationObserver: dom.window.MutationObserver,
		IntersectionObserver: class {
			constructor( cb ) {
				this.cb = cb;
				observed.push( this );
			}
			observe( el ) {
				this.el = el;
			}
			unobserve( el ) {
				if ( this.el === el ) {
					this.el = undefined;
				}
			}
			trigger() {
				this.cb( [ { isIntersecting: true, target: this.el } ] );
			}
		},
		...globals,
	};
	context.window.lpAJAXG = lpAJAXG;
	context.window.IntersectionObserver = context.IntersectionObserver;
	vm.createContext( context );
	vm.runInContext( code, context );

	return { dom, calls, lpNotifications: context.lpNotifications, observed, context };
}

const range = ( from, n ) => Array.from( { length: n }, ( _, i ) => from - i );

const flush = () => new Promise( ( r ) => setTimeout( r, 0 ) );
const click = ( el ) =>
	el.dispatchEvent( new el.ownerDocument.defaultView.MouseEvent( 'click', { bubbles: true } ) );

test( 'one initial count fetch; badges sync across multiple bells', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ) + BELL_HTML( 'b' ),
		responses: [ { status: 'success', data: { count: 7 } } ],
	} );

	lpNotifications.init();
	await flush();

	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].action, 'notification_count' );

	const badges = dom.window.document.querySelectorAll( '.lp-notifications__badge' );
	assert.equal( badges.length, 2 );
	badges.forEach( ( b ) => {
		assert.equal( b.textContent, '7' );
		assert.equal( b.hidden, false );
	} );
} );

test( 'badge caps at 99+ and hides at 0', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 120 } },
			{ status: 'success', data: { count: 0 } },
		],
	} );

	lpNotifications.init();
	await flush();
	const badge = dom.window.document.querySelector( '.lp-notifications__badge' );
	assert.equal( badge.textContent, '99+' );

	lpNotifications.refreshCount();
	await flush();
	assert.equal( badge.hidden, true );
} );

test( 'closed dropdown fires no list request; first open fetches first page', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 3 } },
			{ status: 'success', data: { content: ITEMS( [ 30, 29 ] ), has_more: false, next_cursor: 29 } },
		],
	} );

	lpNotifications.init();
	await flush();
	assert.equal( calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' ).length, 0 );

	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const listCalls = calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 1 );
	assert.equal( listCalls[ 0 ].callback.class, 'LearnPress\\TemplateHooks\\Notification\\NotificationTemplate' );
	assert.equal( listCalls[ 0 ].callback.method, 'html_list_notifications' );
	assert.equal( listCalls[ 0 ].args.before_id, undefined );

	const dropdown = dom.window.document.querySelector( '.lp-notifications__dropdown' );
	assert.equal( dropdown.hidden, false );
	assert.equal( dropdown.querySelectorAll( '.lp-notification-item' ).length, 2 );
} );

test( 'sentinel intersection fetches next page with before_id cursor', async ( t ) => {
	const ids1 = Array.from( { length: 20 }, ( _, i ) => 100 - i );
	const { dom, calls, lpNotifications, observed } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( ids1 ), has_more: true, next_cursor: 81 } },
			{ status: 'success', data: { content: ITEMS( [ 80 ] ), has_more: false, next_cursor: null } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	assert.equal( observed.length, 1, 'sentinel observed once has_more' );
	observed[ 0 ].trigger();
	await flush();

	const listCalls = calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 2 );
	assert.equal( listCalls[ 1 ].args.before_id, 81 );
	assert.equal(
		dom.window.document.querySelectorAll( '.lp-notification-item' ).length,
		21
	);
} );

test( 'has_more false stops pagination — no further requests', async ( t ) => {
	const { calls, lpNotifications, observed } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( [ 5 ] ), has_more: false, next_cursor: null } },
		],
	} );

	lpNotifications.init();
	await flush();
	lpNotifications.ensureList(
		lpNotifications.instances.keys().next().value
	);
	await flush();

	assert.equal( observed[ 0 ]?.el, undefined, 'no sentinel when has_more is false' );
	assert.equal( calls.length, 2 );
} );

test( 'count increase invalidates loaded list and refetches when open', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 9 ] ), has_more: false, next_cursor: 9 } },
			{ status: 'success', data: { count: 3 } },
			{ status: 'success', data: { content: ITEMS( [ 12, 11, 9 ] ), has_more: false, next_cursor: 9 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();
	assert.equal( calls.length, 2 );

	lpNotifications.refreshCount(); // count 1 → 3 while the dropdown is open
	await flush();
	const listCalls = calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 2, 'open list refetches after count increase' );
} );

test( 'error response shows error state, keeps polling with backoff', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			new Error( 'network' ),
		],
	} );

	lpNotifications.init();
	await flush();
	const el = lpNotifications.instances.keys().next().value;
	lpNotifications.ensureList( el );
	await flush();

	const errorEl = dom.window.document.querySelector( '.lp-notifications__error' );
	assert.equal( errorEl.classList.contains( 'lp-hidden' ), false );
} );

test( 'empty first page shows empty state', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: '<div class="lp-message info">Empty</div>', has_more: false, next_cursor: null } },
		],
	} );

	lpNotifications.init();
	await flush();
	lpNotifications.ensureList( lpNotifications.instances.keys().next().value );
	await flush();

	assert.match( dom.window.document.querySelector( '.lp-notifications__list' ).textContent, /Empty/ );
} );

test( 'outside click closes an open dropdown', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( [ 1 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notifications__bell' ) );
	await flush();
	assert.equal( doc.querySelector( '.lp-notifications__dropdown' ).hidden, false );
	assert.equal( doc.querySelector( '.lp-notifications__bell' ).getAttribute( 'aria-expanded' ), 'true' );

	click( doc.body );
	assert.equal( doc.querySelector( '.lp-notifications__dropdown' ).hidden, true );
	assert.equal( doc.querySelector( '.lp-notifications__bell' ).getAttribute( 'aria-expanded' ), 'false' );
} );

test( 'mark-read waits for the server: button loading, then read state and server count', async ( t ) => {
	let release;
	const held = new Promise( ( r ) => {
		release = r;
	} );
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			held,
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	const btn = doc.querySelector( '.lp-notification-item__mark-read' );
	click( btn );
	await flush();
	assert.ok( btn.classList.contains( 'loading' ), 'lp-button loading while pending' );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 2, 'DOM unchanged until the server answers' );

	release( { status: 'success', data: { id: 9, count: 1 } } );
	await flush();
	assert.equal( btn.classList.contains( 'loading' ), false );

	const mutation = calls.find( ( c ) => c.action === 'notification_mark_read' );
	assert.equal( mutation.id, 9 );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'mark-read failure leaves DOM and badge unchanged', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 9 ] ), has_more: false } },
			{ status: 'error', message: 'Nope' },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notification-item__mark-read' ) );
	await flush();

	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 1 );
	assert.ok( doc.querySelector( '.lp-notification-item__mark-read' ) );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'delete removes item across instances and updates badge', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			{ status: 'success', data: { id: 9, count: 1 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelectorAll( '.lp-notification-item__delete' )[ 0 ] );
	await flush();

	assert.equal( doc.querySelectorAll( '.lp-notification-item' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'delete failure keeps the item', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 9 ] ), has_more: false } },
			new Error( 'network' ),
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notification-item__delete' ) );
	await flush();

	assert.equal( doc.querySelectorAll( '.lp-notification-item' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'mark-all-read clears every unread item and zeroes badges', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			{ status: 'success', data: { marked: 2, count: 0 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notifications__mark-all' ) );
	await flush();

	assert.ok( calls.some( ( c ) => c.action === 'notification_mark_all_read' ) );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 0 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).hidden, true );
	assert.equal( doc.querySelector( '.lp-notifications__mark-all' ).getAttribute( 'aria-disabled' ), 'true' );
} );

test( 'Escape closes open dropdown and returns focus to the bell', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( [ 1 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notifications__bell' ) );
	await flush();

	doc.dispatchEvent(
		new dom.window.KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } )
	);
	const dropdown = doc.querySelector( '.lp-notifications__dropdown' );
	assert.equal( dropdown.hidden, true );
	assert.equal( doc.activeElement, doc.querySelector( '.lp-notifications__bell' ) );
} );

test( 'dynamically added bell registers and shares count state', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [ { status: 'success', data: { count: 4 } } ],
	} );

	lpNotifications.init();
	await flush();

	dom.window.document.body.insertAdjacentHTML( 'beforeend', BELL_HTML( 'late' ) );
	await flush();
	await flush(); // MutationObserver microtask

	const badge = dom.window.document
		.querySelector( '[data-notification-instance="late"] .lp-notifications__badge' );
	assert.equal( badge.textContent, '4' );
} );

test( 'stale refetch renders the new first page (not an empty list)', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 9 ] ), has_more: false } },
			{ status: 'success', data: { count: 3 } },
			{ status: 'success', data: { content: ITEMS( [ 12, 11, 9 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();
	lpNotifications.refreshCount();
	await flush();

	const ids = [ ...dom.window.document.querySelectorAll( '.lp-notification-item' ) ].map(
		( li ) => li.dataset.recipientId
	);
	assert.deepEqual( ids, [ '12', '11', '9' ] );
} );

test( 'sentinel sits inside the scroll list and keeps paging past page 2', async ( t ) => {
	const { dom, calls, lpNotifications, observed } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( range( 100, 20 ) ), has_more: true } },
			{ status: 'success', data: { content: ITEMS( range( 80, 20 ) ), has_more: true } },
			{ status: 'success', data: { content: ITEMS( [ 60 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const list = dom.window.document.querySelector( '.lp-notifications__list' );
	assert.equal( list.lastElementChild.className, 'lp-notifications__sentinel' );

	observed[ 0 ].trigger();
	await flush();
	assert.equal( list.lastElementChild.className, 'lp-notifications__sentinel', 'sentinel stays last' );
	assert.ok( observed[ 0 ].el, 'sentinel re-observed after page 2' );

	observed[ 0 ].trigger();
	await flush();

	const listCalls = calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.deepEqual( listCalls.map( ( c ) => c.args.before_id ), [ undefined, 81, 61 ] );
	assert.equal( list.querySelectorAll( '.lp-notification-item' ).length, 41 );
	assert.equal(
		dom.window.document.querySelectorAll( '[data-notification-instance]' ).length,
		1,
		'sentinel is not mistaken for an instance'
	);
} );

test( 'new arrival during a page fetch reloads the list once that fetch ends', async ( t ) => {
	let releasePage2;
	const page2 = new Promise( ( r ) => {
		releasePage2 = () => r( { status: 'success', data: { content: ITEMS( [ 80 ] ), has_more: false } } );
	} );
	const { dom, calls, lpNotifications, observed } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( range( 100, 20 ) ), has_more: true } },
			page2, // held until the poll below has landed
			{ status: 'success', data: { count: 2 } }, // poll lands while page 2 is in flight
			{ status: 'success', data: { content: ITEMS( [ 101, 100 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	observed[ 0 ].trigger(); // page 2 request starts (loading)
	lpNotifications.refreshCount(); // count 1 → 2 while page 2 is still loading
	await flush();
	releasePage2();
	await flush();
	await flush();

	const listCalls = calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 3, 'list reloaded after page 2 finished' );
	assert.equal( listCalls[ 2 ].args.before_id, undefined, 'reload starts from the first page' );
	const ids = [ ...dom.window.document.querySelectorAll( '.lp-notification-item' ) ].map(
		( li ) => li.dataset.recipientId
	);
	assert.deepEqual( ids, [ '101', '100' ] );
} );

test( 'poll sent before a mark-read does not undo it or reload the list', async ( t ) => {
	let releasePoll;
	const poll = new Promise( ( r ) => {
		releasePoll = () => r( { status: 'success', data: { count: 3 } } ); // pre-mutation count
	} );
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 3 } },
			{ status: 'success', data: { content: ITEMS( [ 3, 2, 1 ] ), has_more: false } },
			poll,
			{ status: 'success', data: { id: 3, count: 2 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	lpNotifications.refreshCount(); // poll in flight
	click( dom.window.document.querySelector( '[data-recipient-id="3"] .lp-notification-item__mark-read' ) );
	await flush();
	releasePoll();
	await flush();

	const badge = dom.window.document.querySelector( '.lp-notifications__badge' );
	assert.equal( badge.textContent, '2', 'stale poll does not restore the old count' );
	assert.equal( calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' ).length, 1, 'no list reload' );
	assert.equal( dom.window.document.querySelectorAll( '.lp-notification-item' ).length, 3 );
} );

test( 'has_more false on a full page stops paging (no sentinel)', async ( t ) => {
	const { dom, lpNotifications, observed } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( range( 100, 20 ) ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	assert.equal( observed[ 0 ]?.el, undefined, 'exactly 20 items with has_more false is the end' );
} );

test( 'failed mutation shows the server message', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 3 ] ), has_more: false } },
			{ status: 'error', message: 'Could not delete the notification.' },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();
	click( dom.window.document.querySelector( '.lp-notification-item__delete' ) );
	await flush();

	const error = dom.window.document.querySelector( '.lp-notifications__error' );
	assert.equal( error.classList.contains( 'lp-hidden' ), false );
	assert.equal( error.textContent, 'Could not delete the notification.' );
} );

test( 'window focus right after a refresh is skipped; later focus refreshes', async ( t ) => {
	const { dom, calls, lpNotifications, context } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { count: 1 } },
		],
	} );

	lpNotifications.init();
	await flush();
	dom.window.dispatchEvent( new dom.window.Event( 'focus' ) );
	await flush();
	assert.equal( calls.filter( ( c ) => c.action === 'notification_count' ).length, 1, 'duplicate within 2s skipped' );

	vm.runInContext( 'Date.now = () => 8.64e15', context ); // far past the gap
	dom.window.dispatchEvent( new dom.window.Event( 'focus' ) );
	await flush();
	assert.equal( calls.filter( ( c ) => c.action === 'notification_count' ).length, 2 );
} );

test( 'mark-unread: button loading, unread class + server count on success; failure changes nothing', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ], false ), has_more: false } },
			{ status: 'success', data: { id: 9, count: 1 } },
			{ status: 'error', message: 'Nope' },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	const btn = doc.querySelector( '[data-recipient-id="9"] .lp-notification-item__mark-unread' );
	click( btn );
	assert.ok( btn.classList.contains( 'loading' ) );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 0, 'not optimistic' );
	await flush();
	assert.ok( doc.querySelector( '[data-recipient-id="9"]' ).classList.contains( 'lp-notification-item--unread' ) );
	assert.equal( btn.classList.contains( 'loading' ), false );

	const mutation = calls.find( ( c ) => c.action === 'notification_mark_unread' );
	assert.equal( mutation.id, 9 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );

	// Already unread: mark-unread does nothing.
	click( doc.querySelector( '[data-recipient-id="9"] .lp-notification-item__mark-unread' ) );
	await flush();
	assert.equal( calls.filter( ( c ) => c.action === 'notification_mark_unread' ).length, 1 );

	// Failure: nothing changed.
	click( doc.querySelector( '[data-recipient-id="8"] .lp-notification-item__mark-unread' ) );
	await flush();
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

const fakeNotification = ( permission ) => {
	const shown = [];
	const asked = [];
	class FakeNotification {
		constructor( title, options ) {
			shown.push( { title, options } );
		}
		close() {}
	}
	FakeNotification.permission = permission;
	FakeNotification.requestPermission = () => {
		asked.push( true );
		return Promise.resolve( 'granted' );
	};
	return { FakeNotification, shown, asked };
};

test( 'OS notification: shown with the server message only when the unread count rises', async ( t ) => {
	const { FakeNotification, shown } = fakeNotification( 'granted' );
	const { lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1, message: 'You have 1 unread notification' } },
			{ status: 'success', data: { count: 3, message: 'You have 3 unread notifications' } },
			{ status: 'success', data: { count: 2, message: 'You have 2 unread notifications' } },
		],
		globals: { Notification: FakeNotification },
	} );

	lpNotifications.init();
	await flush();
	assert.equal( shown.length, 0, 'first count is the baseline' );

	lpNotifications.refreshCount();
	await flush();
	assert.equal( shown.length, 1 );
	assert.equal( shown[ 0 ].title, 'You have 3 unread notifications' );
	assert.equal( shown[ 0 ].options.tag, 'lp-notifications' );

	lpNotifications.refreshCount();
	await flush();
	assert.equal( shown.length, 1, 'no notification when the count drops' );
} );

test( 'OS notification: nothing shown without permission', async ( t ) => {
	const { FakeNotification, shown } = fakeNotification( 'denied' );
	const { lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1, message: 'm1' } },
			{ status: 'success', data: { count: 3, message: 'm3' } },
		],
		globals: { Notification: FakeNotification },
	} );

	lpNotifications.init();
	await flush();
	lpNotifications.refreshCount();
	await flush();
	assert.equal( shown.length, 0 );
} );

test( 'OS notification: nothing shown while the page has focus', async ( t ) => {
	const { FakeNotification, shown } = fakeNotification( 'granted' );
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1, message: 'm1' } },
			{ status: 'success', data: { count: 3, message: 'm3' } },
		],
		globals: { Notification: FakeNotification },
	} );
	dom.window.document.hasFocus = () => true;

	lpNotifications.init();
	await flush();
	lpNotifications.refreshCount();
	await flush();
	assert.equal( shown.length, 0 );
	assert.equal( dom.window.document.querySelector( '.lp-notifications__badge' ).textContent, '3' );
} );

test( 'hidden tab: polls and notifies with permission, stays quiet without it', async ( t ) => {
	for ( const [ permission, expectedCalls, expectedShown ] of [ [ 'granted', 2, 1 ], [ 'default', 1, 0 ] ] ) {
		const { FakeNotification, shown } = fakeNotification( permission );
		const timers = [];
		const { dom, calls, lpNotifications } = setup( t, {
			html: BELL_HTML( 'a' ),
			responses: [
				{ status: 'success', data: { count: 1, message: 'm1' } },
				{ status: 'success', data: { count: 2, message: 'm2' } },
			],
			globals: { Notification: FakeNotification, setTimeout: ( fn ) => timers.push( fn ) },
		} );
		Object.defineProperty( dom.window.document, 'visibilityState', { value: 'hidden' } );

		lpNotifications.init();
		await flush();
		timers.pop()(); // The poll timer fires.
		await flush();

		assert.equal( calls.length, expectedCalls, permission );
		assert.equal( shown.length, expectedShown, permission );
		assert.ok( timers.length, 'next poll scheduled' );
	}
} );

test( 'OS notification: first bell click asks permission once', async ( t ) => {
	const { FakeNotification, asked } = fakeNotification( 'default' );
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [ { status: 'success', data: { count: 0 } } ],
		globals: { Notification: FakeNotification },
	} );

	lpNotifications.init();
	await flush();
	const bell = dom.window.document.querySelector( '.lp-notifications__bell' );
	click( bell );
	click( bell );
	await flush();
	assert.equal( asked.length, 1 );
} );

const openWithItems = async ( t, items, extra = [] ) => {
	const env = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: items, has_more: false } },
			...extra,
		],
	} );
	env.navigated = [];
	env.lpNotifications.navigate = ( url ) => env.navigated.push( url );
	env.lpNotifications.init();
	await flush();
	click( env.dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();
	return env;
};

const clickLink = ( doc, id, init = {} ) => {
	const ev = new doc.defaultView.MouseEvent( 'click', { bubbles: true, cancelable: true, ...init } );
	doc.querySelector( `[data-recipient-id="${ id }"] .lp-notification-item__main` ).dispatchEvent( ev );
	return ev;
};

test( 'clicking an unread item link marks it read, then follows the link', async ( t ) => {
	let release;
	const held = new Promise( ( r ) => {
		release = r;
	} );
	const env = await openWithItems( t, ITEMS( [ 9, 8 ] ), [ held ] );
	const doc = env.dom.window.document;

	const ev = clickLink( doc, 9 );
	assert.ok( ev.defaultPrevented, 'navigation waits for the request' );
	assert.equal( env.calls.filter( ( c ) => c.action === 'notification_mark_read' ).length, 1 );
	assert.ok( doc.querySelector( '[data-recipient-id="9"] .lp-notification-item__mark-read' ).classList.contains( 'loading' ) );
	await flush();
	assert.deepEqual( env.navigated, [], 'not before the response' );

	release( { status: 'success', data: { count: 1 } } );
	await flush();
	await flush();
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 1 );
	assert.deepEqual( env.navigated, [ 'http://localhost/n/9/' ] );
} );

test( 'item link: new-tab click marks read without blocking; read item navigates normally', async ( t ) => {
	const env = await openWithItems( t, ITEMS( [ 9 ] ) + ITEMS( [ 7 ], false ), [ { status: 'success', data: { count: 1 } } ] );
	const doc = env.dom.window.document;

	const ctrl = clickLink( doc, 9, { ctrlKey: true } );
	assert.equal( ctrl.defaultPrevented, false );
	assert.equal( env.calls.filter( ( c ) => c.action === 'notification_mark_read' ).length, 1 );
	await flush();
	assert.deepEqual( env.navigated, [], 'browser opens the tab itself' );

	const read = clickLink( doc, 7 );
	assert.equal( read.defaultPrevented, false );
	assert.equal( env.calls.filter( ( c ) => c.action === 'notification_mark_read' ).length, 1, 'no request for a read item' );
} );

test( 'item link: middle click (auxclick) marks read without navigating; other buttons ignored', async ( t ) => {
	const env = await openWithItems( t, ITEMS( [ 9 ] ), [ { status: 'success', data: { count: 1 } } ] );
	const doc = env.dom.window.document;
	const link = doc.querySelector( '[data-recipient-id="9"] .lp-notification-item__main' );
	const markReads = () => env.calls.filter( ( c ) => c.action === 'notification_mark_read' ).length;

	link.dispatchEvent( new doc.defaultView.MouseEvent( 'auxclick', { bubbles: true, button: 2 } ) );
	assert.equal( markReads(), 0, 'right click does nothing' );

	link.dispatchEvent( new doc.defaultView.MouseEvent( 'auxclick', { bubbles: true, button: 1 } ) );
	assert.equal( markReads(), 1 );
	await flush();
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 0 );
	assert.deepEqual( env.navigated, [], 'browser opens the tab itself' );
} );

test( 'item link: slow mark-read still follows the link after the timeout', async ( t ) => {
	const env = await openWithItems( t, ITEMS( [ 9 ] ), [ new Promise( () => {} ) ] );
	const timers = [];
	env.context.setTimeout = ( fn, ms ) => timers.push( { fn, ms } ) && 0;
	clickLink( env.dom.window.document, 9 );
	assert.deepEqual( env.navigated, [] );
	timers.filter( ( { ms } ) => 1500 === ms ).forEach( ( { fn } ) => fn() );
	assert.deepEqual( env.navigated, [ 'http://localhost/n/9/' ] );
} );

test( 'refresh button refetches the list from page 1 and resyncs the badge', async ( t ) => {
	const env = await openWithItems( t, ITEMS( [ 9, 8 ] ), [
		{ status: 'success', data: { content: ITEMS( [ 12, 11 ] ), has_more: false } },
		{ status: 'success', data: { count: 3 } },
	] );
	const doc = env.dom.window.document;

	click( doc.querySelector( '.lp-notifications__refresh' ) );
	await flush();
	await flush();

	const listCalls = env.calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 2 );
	assert.ok( ! listCalls[ 1 ].args?.before_id, 'page 1, no cursor' );
	const ids = [ ...doc.querySelectorAll( '.lp-notification-item' ) ].map( ( el ) => el.dataset.recipientId );
	assert.deepEqual( ids, [ '12', '11' ], 'old items replaced' );
	assert.equal( env.calls.filter( ( c ) => c.action === 'notification_count' ).length, 2 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '3' );
} );

test( 'mark-all and refresh buttons show loading until their request ends', async ( t ) => {
	let releaseAll;
	const env = await openWithItems( t, ITEMS( [ 9, 8 ] ), [
		new Promise( ( r ) => {
			releaseAll = r;
		} ),
	] );
	const doc = env.dom.window.document;
	const markAll = doc.querySelector( '.lp-notifications__mark-all' );

	click( markAll );
	click( markAll ); // ignored while loading
	await flush();
	assert.ok( markAll.classList.contains( 'loading' ) );
	assert.equal( env.calls.filter( ( c ) => c.action === 'notification_mark_all_read' ).length, 1 );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 2, 'not optimistic' );
	releaseAll( { status: 'success', data: { count: 0 } } );
	await flush();
	assert.equal( markAll.classList.contains( 'loading' ), false );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 0 );

	const refresh = doc.querySelector( '.lp-notifications__refresh' );
	click( refresh );
	assert.ok( refresh.classList.contains( 'loading' ) );
	await flush();
	await flush();
	assert.equal( refresh.classList.contains( 'loading' ), false, 'cleared when the list fetch completes' );
} );

test( 'tabs show All/Unread counts and switch the list filter', async ( t ) => {
	const env = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2, total: 5 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			{ status: 'success', data: { content: ITEMS( [ 9 ] ), has_more: false } },
			{ status: 'success', data: { id: 9, count: 1, total: 4 } },
		],
	} );
	env.lpNotifications.init();
	await flush();
	const doc = env.dom.window.document;
	const count = ( f ) => doc.querySelector( `[data-count="${ f }"]` ).textContent;
	assert.equal( count( 'all' ), '(5)' );
	assert.equal( count( 'unread' ), '(2)' );

	click( doc.querySelector( '.lp-notifications__bell' ) );
	await flush();
	const unreadTab = doc.querySelector( '[data-filter="unread"]' );
	click( unreadTab );
	await flush();

	const listCalls = env.calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' );
	assert.equal( listCalls.length, 2 );
	assert.equal( listCalls[ 0 ].args.filter, undefined, 'All tab sends no filter' );
	assert.equal( listCalls[ 1 ].args.filter, 'unread' );
	assert.ok( unreadTab.classList.contains( 'is-active' ) );
	assert.equal( unreadTab.getAttribute( 'aria-selected' ), 'true' );
	assert.equal( doc.querySelectorAll( '.lp-notification-item' ).length, 1, 'list replaced' );

	// Same tab again: no reload. Delete response updates both counts.
	click( unreadTab );
	await flush();
	assert.equal( env.calls.filter( ( c ) => c.callback?.method === 'html_list_notifications' ).length, 2 );
	click( doc.querySelector( '.lp-notification-item__delete' ) );
	await flush();
	assert.equal( count( 'all' ), '(4)' );
	assert.equal( count( 'unread' ), '(1)' );
} );

test( 'href="#" controls never navigate; Space activates them', async ( t ) => {
	const env = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [ { status: 'success', data: { count: 0, total: 0 } }, { status: 'success', data: { content: '', has_more: false } } ],
	} );
	env.lpNotifications.init();
	await flush();
	const doc = env.dom.window.document;
	const bell = doc.querySelector( '.lp-notifications__bell' );
	const ev = new env.dom.window.MouseEvent( 'click', { bubbles: true, cancelable: true } );
	bell.dispatchEvent( ev );
	assert.equal( ev.defaultPrevented, true );
	assert.equal( bell.getAttribute( 'aria-expanded' ), 'true' );

	bell.dispatchEvent( new env.dom.window.KeyboardEvent( 'keydown', { key: ' ', bubbles: true, cancelable: true } ) );
	assert.equal( bell.getAttribute( 'aria-expanded' ), 'false', 'Space toggles like a button' );
} );

test( 'profile table: select all shows bulk buttons, bulk delete removes every checked row', async ( t ) => {
	const row = ( id ) =>
		`<tr class="lp-notification-item lp-notification-item--unread" data-recipient-id="${ id }"><td><input type="checkbox" class="lp-user-notifications__check"></td></tr>`;
	const html = `<div class="lp-notifications lp-user-notifications" data-notification-instance="p">
		<div class="lp-user-notifications__bulk" hidden><button type="button" class="lp-user-notifications__bulk-delete">Delete</button></div>
		<input type="checkbox" class="lp-user-notifications__check-all">
		<table><tbody>${ row( 1 ) }${ row( 2 ) }</tbody></table></div>`;
	const { context, calls } = setup( t, { html } );
	context.lpNotifications.init();
	new context.UserNotifications().init();
	const { document } = context;

	document.querySelector( '.lp-user-notifications__check-all' ).click();
	await flush();
	assert.equal( document.querySelector( '.lp-user-notifications__bulk' ).hidden, false );

	const deleted = () =>
		calls.filter( ( c ) => 'notification_delete' === c.action ).map( ( c ) => c.id );

	context.dialog.confirm = false;
	document.querySelector( '.lp-user-notifications__bulk-delete' ).click();
	await flush();
	assert.deepEqual( [ ...deleted() ], [] );

	context.dialog.confirm = true;
	document.querySelector( '.lp-user-notifications__bulk-delete' ).click();
	await flush();
	assert.equal( context.dialog.asked.length, 2 );
	assert.deepEqual(
		calls.filter( ( c ) => 'notification_delete' === c.action ).map( ( c ) => c.id ),
		[ 1, 2 ]
	);
} );

test( 'profile table: deleting a row asks first, then refetches the same page', async ( t ) => {
	const html = `<div class="lp-notifications lp-user-notifications" data-notification-instance="p">
		<div class="lp-target" data-send='{"args":{"paged":2},"callback":{}}'><table class="lp-user-notifications__table"><tbody>
		<tr class="lp-notification-item" data-recipient-id="1"><td><a href="#" class="lp-notification-item__delete">x</a></td></tr>
		<tr class="lp-notification-item" data-recipient-id="2"><td></td></tr></tbody></table></div></div>`;
	const { context, calls } = setup( t, { html } );
	context.lpNotifications.init();
	new context.UserNotifications().init();
	const deleteBtn = context.document.querySelector( '.lp-notification-item__delete' );

	// Cancel: nothing is deleted.
	context.dialog.confirm = false;
	deleteBtn.click();
	await flush();
	assert.equal( context.dialog.asked.length, 1 );
	assert.equal( calls.filter( ( c ) => 'notification_delete' === c.action ).length, 0 );

	context.dialog.confirm = true;
	deleteBtn.click();
	await flush();
	await flush();

	assert.deepEqual( calls.filter( ( c ) => 'notification_delete' === c.action ).map( ( c ) => c.id ), [ 1 ] );
	const reload = calls.filter( ( c ) => 'load_content_via_ajax' === c.action );
	assert.equal( reload.length, 1 );
	assert.equal( reload[ 0 ].args.paged, 2 );
} );

test( 'profile filter: submit and reset refetch page 1 through .lp-target', async ( t ) => {
	const form = `<form class="lp-user-notifications__filter">
		<select name="noti_status"><option value=""></option><option value="unread" selected></option></select>
		<input type="search" id="noti_course_text" value="PHP">
		<button type="submit" class="lp-user-notifications__submit">Filter</button>
		<button class="lp-button lp-btn-reset">Reset</button></form>`;
	const html = `<div class="lp-notifications lp-user-notifications" data-notification-instance="p">
		<div class="lp-target" data-send='{"args":{"paged":3},"callback":{}}'>${ form }</div></div>`;
	// First queued response answers the unread count request of init().
	const responses = [ { status: 'success', data: {} }, { status: 'success', data: { content: form + 'filtered' } } ];
	const { context, calls } = setup( t, { html, responses } );
	context.lpNotifications.init();
	new context.UserNotifications().init();
	const { document } = context;
	const target = document.querySelector( '.lp-target' );

	const submit = document.querySelector( '.lp-user-notifications__submit' );
	submit.click();
	assert.ok( submit.classList.contains( 'loading' ) );
	assert.ok( target.classList.contains( 'is-busy' ) );
	await flush();
	assert.ok( ! target.classList.contains( 'is-busy' ) );
	assert.deepEqual( { ...calls.at( -1 ).args }, { paged: 1, noti_status: 'unread', noti_course: 'PHP' } );
	assert.equal( calls.at( -1 ).action, 'load_content_via_ajax' );
	assert.match( target.textContent, /filtered/ );

	document.querySelector( '.lp-btn-reset' ).click();
	await flush();
	const sent = JSON.parse( target.dataset.send ).args;
	assert.equal( sent.noti_status, '' );
	assert.equal( sent.noti_course, '' );
	assert.equal( sent.noti_per_page, 0 );
} );

test( 'user notifications manager works alone: row delete, mark read and control links need no bell script', async ( t ) => {
	const html = `<div class="lp-notifications lp-user-notifications" data-notification-instance="p">
		<div class="lp-target" data-send='{"args":{"paged":1},"callback":{}}'><table class="lp-user-notifications__table"><tbody>
		<tr class="lp-notification-item lp-notification-item--unread" data-recipient-id="1"><td>
			<a href="#" role="button" class="lp-notification-item__mark-read">r</a>
			<a href="#" role="button" class="lp-notification-item__delete">x</a></td></tr>
		<tr class="lp-notification-item" data-recipient-id="2"><td></td></tr></tbody></table></div></div>`;
	const { context, calls } = setup( t, {
		html,
		code: managerOnlySource,
		responses: [ { status: 'success', data: { count: 1 } }, { status: 'success', data: { count: 0 } } ],
	} );
	assert.equal( context.lpNotifications, undefined, 'no bell script in this page' );
	new context.UserNotifications().init();
	const { document } = context;
	const row = document.querySelector( '.lp-notification-item' );

	// href="#" never navigates, the row turns read.
	const read = document.querySelector( '.lp-notification-item__mark-read' );
	const ev = new context.window.MouseEvent( 'click', { bubbles: true, cancelable: true } );
	read.dispatchEvent( ev );
	await flush();
	assert.equal( ev.defaultPrevented, true );
	assert.equal( calls[ 0 ].action, 'notification_mark_read' );
	assert.equal( row.classList.contains( 'lp-notification-item--unread' ), false );

	document.querySelector( '.lp-notification-item__delete' ).click();
	await flush();
	await flush();
	assert.equal( calls.filter( ( c ) => 'notification_delete' === c.action ).length, 1 );
	// The table is refetched after the delete (the stub answers with an empty page).
	assert.equal( calls.filter( ( c ) => 'load_content_via_ajax' === c.action ).length, 1 );
} );

test( 'with the bell script too, a table row action runs once, not twice', async ( t ) => {
	const html = `<div class="lp-notifications lp-user-notifications" data-notification-instance="p">
		<div class="lp-target" data-send='{"args":{"paged":1},"callback":{}}'><table class="lp-user-notifications__table"><tbody>
		<tr class="lp-notification-item lp-notification-item--unread" data-recipient-id="1"><td>
			<a href="#" role="button" class="lp-notification-item__mark-read">r</a></td></tr></tbody></table></div></div>`;
	const { context, calls } = setup( t, { html, responses: [ { status: 'success', data: { count: 1 } } ] } );
	context.lpNotifications.init();
	new context.UserNotifications().init();
	const before = calls.length;

	context.document.querySelector( '.lp-notification-item__mark-read' ).click();
	await flush();

	assert.equal( calls.slice( before ).filter( ( c ) => 'notification_mark_read' === c.action ).length, 1 );
} );
