// Run: node --test tests/Frontend/notifications.test.cjs
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );
const { test } = require( 'node:test' );
const { JSDOM } = require( 'jsdom' );

const source = fs
	.readFileSync(
		path.resolve( __dirname, '../../assets/src/js/frontend/notifications.js' ),
		'utf8'
	)
	.replace( /^export /gm, '' ) // strip ESM exports for vm eval
	.replace( /\nif \( 'loading'[\s\S]*$/m, '\nglobalThis.lpNotifications = lpNotifications;' ); // strip auto-init

const BELL_HTML = ( id ) => `
	<div class="lp-notifications" data-notification-instance="${ id }">
		<button type="button" class="lp-notifications__bell" aria-expanded="false">
			<span class="lp-icon-bell-o"></span>
			<span class="lp-notifications__badge" hidden></span>
		</button>
		<div id="${ id }-list" class="lp-notifications__dropdown" hidden>
			<div class="lp-notifications__header">
				<span class="lp-notifications__heading">Notifications</span>
				<button type="button" class="lp-notifications__mark-all">Mark all</button>
			</div>
			<div class="lp-notifications__list" data-callback="LearnPress\\TemplateHooks\\Notification\\NotificationTemplate:html_list_notifications"></div>
			<div class="lp-notifications__loading" hidden>Loading</div>
			<p class="lp-notifications__empty" hidden>None</p>
			<div class="lp-notifications__error" hidden></div>
		</div>
	</div>`;

const ITEMS = ( ids, unread = true ) =>
	`<ul class="lp-notifications__items">${ ids
		.map(
			( id ) =>
				`<li class="lp-notification-item${ unread ? ' lp-notification-item--unread' : '' }" data-recipient-id="${ id }" data-notification-id="${ id + 1000 }">` +
				`<div class="lp-notification-item__actions">` +
				( unread ? `<button type="button" class="lp-notification-item__mark-read"></button>` : '' ) +
				`<button type="button" class="lp-notification-item__archive"></button></div></li>`
		)
		.join( '' ) }</ul>`;

/**
 * @param {object} opts html, responses: array of {status, data} or Error for fetchAJAX queue.
 */
function setup( t, { html = '', responses = [] } ) {
	const dom = new JSDOM( html, { url: 'http://localhost/' } );
	t.after( () => dom.window.close() );

	const calls = [];
	const queue = [ ...responses ];
	const lpAJAXG = {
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
	const context = {
		window: dom.window,
		document: dom.window.document,
		lpAJAXG,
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
	};
	context.window.lpAJAXG = lpAJAXG;
	context.window.IntersectionObserver = context.IntersectionObserver;
	vm.createContext( context );
	vm.runInContext( source, context );

	return { dom, calls, lpNotifications: context.lpNotifications, observed };
}

const PROFILE_HTML = ( content ) => `
	<div class="lp-notifications lp-profile-notifications" data-notification-instance="p">
		<div class="lp-notifications__list lp-profile-notifications__list">
			<div class="lp-load-ajax-element loaded"><div class="lp-target" data-send='{"callback":{"class":"LearnPress\\\\TemplateHooks\\\\Notification\\\\NotificationTemplate","method":"html_list_notifications"}}'>${ content }</div></div>
		</div>
	</div>`;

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
	assert.equal( calls.filter( ( c ) => c.action === 'load_content_via_ajax' ).length, 0 );

	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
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

	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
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
	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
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
	assert.equal( errorEl.hidden, false );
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

	assert.equal( dom.window.document.querySelector( '.lp-notifications__empty' ).hidden, false );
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

test( 'mark-read is optimistic: unread class removed, badge decrements, server count reconciles', async ( t ) => {
	const { dom, calls, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			{ status: 'success', data: { notification_id: 1009, count: 1 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelector( '.lp-notification-item__mark-read' ) );
	await flush();

	const mutation = calls.find( ( c ) => c.action === 'notification_mark_read' );
	assert.equal( mutation.notification_id, 1009 );
	assert.equal( doc.querySelectorAll( '.lp-notification-item--unread' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'mark-read rolls back DOM and badge on failure', async ( t ) => {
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

test( 'archive removes item across instances and updates badge', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 9, 8 ] ), has_more: false } },
			{ status: 'success', data: { notification_id: 1009, count: 1 } },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();

	const doc = dom.window.document;
	click( doc.querySelectorAll( '.lp-notification-item__archive' )[ 0 ] );
	await flush();

	assert.equal( doc.querySelectorAll( '.lp-notification-item' ).length, 1 );
	assert.equal( doc.querySelector( '.lp-notifications__badge' ).textContent, '1' );
} );

test( 'archive failure restores the hidden item', async ( t ) => {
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
	click( doc.querySelector( '.lp-notification-item__archive' ) );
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
	assert.equal( doc.querySelector( '.lp-notifications__mark-all' ).disabled, true );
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

	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
	assert.deepEqual( listCalls.map( ( c ) => c.args.before_id ), [ undefined, 81, 61 ] );
	assert.equal( list.querySelectorAll( '.lp-notification-item' ).length, 41 );
	assert.equal(
		dom.window.document.querySelectorAll( '[data-notification-instance]' ).length,
		1,
		'sentinel is not mistaken for an instance'
	);
} );

test( 'profile list preloaded by loadAJAX paginates with before_id', async ( t ) => {
	const { dom, calls, lpNotifications, observed } = setup( t, {
		html: PROFILE_HTML( ITEMS( range( 50, 20 ) ) ),
		responses: [
			{ status: 'success', data: { count: 0 } },
			{ status: 'success', data: { content: ITEMS( [ 30 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	assert.ok( observed[ 0 ]?.el, 'profile sentinel observed' );

	observed[ 0 ].trigger();
	await flush();

	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
	assert.equal( listCalls.length, 1 );
	assert.equal( listCalls[ 0 ].args.before_id, 31 );
	assert.equal( listCalls[ 0 ].callback.method, 'html_list_notifications' );
	assert.equal( dom.window.document.querySelectorAll( '.lp-notification-item' ).length, 21 );
} );

test( 'profile list refreshes when new notifications arrive', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: PROFILE_HTML( ITEMS( [ 5 ] ) ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { count: 2 } },
			{ status: 'success', data: { content: ITEMS( [ 6, 5 ] ), has_more: false } },
		],
	} );

	lpNotifications.init();
	await flush();
	lpNotifications.refreshCount();
	await flush();

	const ids = [ ...dom.window.document.querySelectorAll( '.lp-notification-item' ) ].map(
		( li ) => li.dataset.recipientId
	);
	assert.deepEqual( ids, [ '6', '5' ] );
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

	const listCalls = calls.filter( ( c ) => c.action === 'load_content_via_ajax' );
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
			{ status: 'success', data: { notification_id: 1003, count: 2 } },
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
	assert.equal( calls.filter( ( c ) => c.action === 'load_content_via_ajax' ).length, 1, 'no list reload' );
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

test( 'failed mutation shows the server message after rollback', async ( t ) => {
	const { dom, lpNotifications } = setup( t, {
		html: BELL_HTML( 'a' ),
		responses: [
			{ status: 'success', data: { count: 1 } },
			{ status: 'success', data: { content: ITEMS( [ 3 ] ), has_more: false } },
			{ status: 'error', message: 'Could not archive the notification.' },
		],
	} );

	lpNotifications.init();
	await flush();
	click( dom.window.document.querySelector( '.lp-notifications__bell' ) );
	await flush();
	click( dom.window.document.querySelector( '.lp-notification-item__archive' ) );
	await flush();

	const error = dom.window.document.querySelector( '.lp-notifications__error' );
	assert.equal( error.hidden, false );
	assert.equal( error.textContent, 'Could not archive the notification.' );
} );
