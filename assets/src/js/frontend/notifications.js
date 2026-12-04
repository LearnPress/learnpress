/**
 * In-app notifications frontend — singleton store.
 *
 * One count poller drives every bell badge on the page. Dropdown lists load
 * lazily on first open; the private Profile list is loaded by loadAJAX itself
 * (.lp-load-ajax-element). Pagination uses the recipient `before_id` cursor via
 * IntersectionObserver; mutations land in Step 10.
 *
 * Uses window.lpAJAXG.fetchAJAX (provided by the 'lp-load-ajax' dependency) so the
 * X-LP-Nonce-Invalid refresh/retry flow applies to cached pages automatically.
 */

const CLASS_INSTANCE = 'lp-notifications';
const SELECTOR_INSTANCE = '[data-notification-instance]';
const CLASS_BELL = 'lp-notifications__bell';
const CLASS_BADGE = 'lp-notifications__badge';
const CLASS_DROPDOWN = 'lp-notifications__dropdown';
const CLASS_LIST = 'lp-notifications__list';
const CLASS_ITEMS = 'lp-notifications__items';
const CLASS_ITEM = 'lp-notification-item';
const CLASS_LOADING = 'lp-notifications__loading';
const CLASS_EMPTY = 'lp-notifications__empty';
const CLASS_ERROR = 'lp-notifications__error';
const CLASS_SENTINEL = 'lp-notifications__sentinel';
const CLASS_MARK_ALL = 'lp-notifications__mark-all';

const BADGE_CAP = 99;
const LIST_LIMIT = 20;
const POLL_INTERVAL = 60000;
const POLL_MAX_BACKOFF = POLL_INTERVAL * 5;
const ACTION_COUNT = 'notification_count';
const ACTION_LIST = 'load_content_via_ajax';
const ACTION_MARK_READ = 'notification_mark_read';
const ACTION_MARK_ALL = 'notification_mark_all_read';
const ACTION_ARCHIVE = 'notification_archive';
const LIST_CALLBACK = 'LearnPress\\TemplateHooks\\Notification\\NotificationTemplate:html_list_notifications';

/**
 * Per-instance state, keyed by the [data-notification-instance] element.
 * Dropdown (bell) instances lazy-load; profile instances are pre-loaded by
 * loadAJAX — the store only adds the pagination sentinel once items exist.
 *
 * @type {Map<Element, object>}
 */
const instances = new Map();
let unreadCount = null;
let pollTimer = null;
let pollDelay = POLL_INTERVAL;
let pollSeq = 0;
// Bumped by every mutation: a poll sent before it carries a pre-mutation count.
let mutationSeq = 0;
let sentinelObserver = null;
let domObserver = null;

const fetchAJAX = ( params, callBack ) => {
	window.lpAJAXG.fetchAJAX( params, callBack );
};

const badgeLabel = ( count ) =>
	count > BADGE_CAP ? BADGE_CAP + '+' : String( Math.max( 0, count ) );

/** Sync every badge on the page with the latest unread count. */
const syncBadges = () => {
	if ( null === unreadCount ) {
		return;
	}

	document
		.querySelectorAll( `${ SELECTOR_INSTANCE } .${ CLASS_BADGE }` )
		.forEach( ( badge ) => {
			badge.hidden = unreadCount <= 0;
			badge.textContent = badgeLabel( unreadCount );
		} );

	const buttons = document.querySelectorAll( `.${ CLASS_MARK_ALL }` );
	buttons.forEach( ( btn ) => {
		btn.disabled = unreadCount <= 0;
	} );
};

/**
 * Last recipient id in a list — the `before_id` cursor for the next page.
 * @param listEl
 */
const lastRecipientId = ( listEl ) => {
	const items = listEl.querySelectorAll( `.${ CLASS_ITEM }[data-recipient-id]` );
	if ( ! items.length ) {
		return 0;
	}

	return parseInt( items[ items.length - 1 ].dataset.recipientId, 10 ) || 0;
};

const parseCallback = ( value ) => {
	if ( 'string' !== typeof value || ! value.includes( ':' ) ) {
		return null;
	}
	const at = value.lastIndexOf( ':' );
	return { class: value.slice( 0, at ), method: value.slice( at + 1 ) };
};

/**
 * Callback for a dropdown list from data-callback, or the built-in default.
 * @param el
 */
const instanceCallback = ( el ) => {
	const listEl = el.querySelector( `.${ CLASS_LIST }[data-callback]` );
	if ( listEl ) {
		return parseCallback( listEl.dataset.callback );
	}

	// Profile tab: callback lives in the .lp-target[data-send] JSON.
	const target = el.querySelector( '.lp-target[data-send]' );
	if ( target ) {
		try {
			const send = JSON.parse( target.dataset.send );
			if ( send.callback && send.callback.class && send.callback.method ) {
				return send.callback;
			}
		} catch ( e ) {}
	}

	return parseCallback( LIST_CALLBACK );
};

/**
 * Element that receives fetched item HTML inside a list container.
 * @param listEl
 */
const itemsParent = ( listEl ) =>
	listEl.querySelector( `.${ CLASS_ITEMS }` ) || listEl.querySelector( '.lp-target' ) || listEl;

const setState = ( el, patch ) => {
	instances.set( el, { ...instances.get( el ), ...patch } );
};

const show = ( el ) => el && ( el.hidden = false );
const hide = ( el ) => el && ( el.hidden = true );

/**
 * Append one fetched page into an instance list; returns item count added.
 * @param el
 * @param listEl
 * @param content
 */
const applyListPage = ( el, listEl, content ) => {
	const tmp = document.createElement( 'div' );
	tmp.innerHTML = content || '';
	const newItems = tmp.querySelectorAll( `.${ CLASS_ITEM }` );

	const existing = itemsParent( listEl );
	const isItemsUl = existing.classList.contains( CLASS_ITEMS );

	if ( newItems.length && isItemsUl ) {
		existing.append( ...[ ...newItems ] );
	} else if ( ! instances.get( el ).loaded ) {
		// First page: replace loading state entirely (items <ul> or empty message).
		const target = listEl.querySelector( '.lp-target' ) || listEl;
		target.innerHTML = content || '';
	}

	return newItems.length;
};

/**
 * Sentinel lives at the end of the scrollable list (so overflow clipping hides
 * it until scrolled into view) and is re-observed after each page: observe()
 * on an already-observed target never fires again while it stays visible.
 * @param el
 */
const ensureSentinel = ( el ) => {
	const listEl = instances.get( el ).listEl;
	let sentinel = listEl.querySelector( `:scope > .${ CLASS_SENTINEL }` );

	if ( ! sentinel ) {
		sentinel = document.createElement( 'div' );
		sentinel.className = CLASS_SENTINEL;
	}
	listEl.append( sentinel ); // keep it last, after newly appended pages

	if ( sentinelObserver ) {
		sentinelObserver.unobserve( sentinel );
		sentinelObserver.observe( sentinel );
	}
};

const fetchListPage = ( el ) => {
	const state = instances.get( el );
	if ( ! state || state.loading || ! state.hasMore ) {
		return;
	}

	const callback = state.callback || parseCallback( LIST_CALLBACK );
	if ( ! callback ) {
		return;
	}

	const requestId = ++state.requestSeq;
	setState( el, { loading: true } );
	show( state.loadingEl );

	const args = { limit: LIST_LIMIT };
	const beforeId = lastRecipientId( state.listEl );
	if ( beforeId ) {
		args.before_id = beforeId;
	}

	fetchAJAX(
		{
			action: ACTION_LIST,
			args,
			callback,
		},
		{
			success: ( response ) => {
				if ( instances.get( el )?.requestSeq !== requestId ) {
					return; // Stale response — a newer request owns this list.
				}

				const { status, data } = response;
				if ( 'success' !== status ) {
					showError( el, response.message || '' );
					return;
				}

				const added = applyListPage( el, state.listEl, data.content );
				const firstPage = ! instances.get( el ).loaded;

				setState( el, {
					loaded: true,
					// Trust the server's has_more; guess from page size only when it is missing.
					hasMore: 'boolean' === typeof data.has_more ? data.has_more : added >= LIST_LIMIT,
					nextCursor: data.next_cursor ?? null,
				} );

				const items = state.listEl.querySelectorAll( `.${ CLASS_ITEM }` );
				if ( firstPage && ! items.length ) {
					show( state.emptyEl );
				} else {
					hide( state.emptyEl );
				}

				hide( state.errorEl );
				if ( instances.get( el ).hasMore && items.length ) {
					ensureSentinel( el );
				}
			},
			error: () => {
				if ( instances.get( el )?.requestSeq === requestId ) {
					showError( el );
				}
			},
			completed: () => {
				const current = instances.get( el );
				if ( current ) {
					setState( el, { loading: false } );
					hide( state.loadingEl );
					// New arrivals while this page loaded: ensureList skipped them, reload now.
					if ( current.stale && ( current.isProfile || isOpen( el ) ) ) {
						ensureList( el );
					}
				}
			},
		}
	);
};

const showError = ( el, message = '' ) => {
	const state = instances.get( el );
	if ( ! state ) {
		return;
	}
	if ( message && state.errorEl ) {
		state.errorEl.textContent = message;
	}
	show( state.errorEl );
};

/**
 * Load the first page of a lazy list if needed.
 * @param el
 */
const ensureList = ( el ) => {
	const state = instances.get( el );
	if ( ! state || state.loading ) {
		return;
	}
	if ( ! state.loaded || state.stale ) {
		const target = state.listEl.querySelector( '.lp-target' ) || state.listEl;
		if ( state.stale ) {
			target.innerHTML = '';
		}
		// Cleared list = first page again; applyListPage only fills when !loaded.
		setState( el, { hasMore: true, loaded: false, stale: false } );
		fetchListPage( el );
	}
};

const isOpen = ( el ) => {
	const dropdown = el.querySelector( `.${ CLASS_DROPDOWN }` );
	return dropdown && ! dropdown.hidden;
};

const setOpen = ( el, open ) => {
	const bell = el.querySelector( `.${ CLASS_BELL }` );
	const dropdown = el.querySelector( `.${ CLASS_DROPDOWN }` );
	if ( ! bell || ! dropdown ) {
		return;
	}

	dropdown.hidden = ! open;
	bell.setAttribute( 'aria-expanded', open ? 'true' : 'false' );

	if ( open ) {
		ensureList( el );
	}
};

const registerInstance = ( el ) => {
	if ( instances.has( el ) ) {
		return;
	}

	const isProfile = el.classList.contains( 'lp-profile-notifications' );
	instances.set( el, {
		isProfile,
		loaded: false,
		stale: false,
		loading: false,
		hasMore: true,
		requestSeq: 0,
		listEl: el.querySelector( `.${ CLASS_LIST }` ),
		callback: instanceCallback( el ),
		loadingEl: el.querySelector( `.${ CLASS_LOADING }` ),
		emptyEl: el.querySelector( `.${ CLASS_EMPTY }` ),
		errorEl: el.querySelector( `.${ CLASS_ERROR }` ),
	} );

	syncBadges(); // A late-registered bell must show the current count.

	// Profile items already rendered (loadAJAX finished before this script ran).
	if ( isProfile && el.querySelector( `.${ CLASS_ITEM }` ) ) {
		adoptPreloadedList( el );
	}
};

/**
 * Profile list is loaded by loadAJAX (.lp-load-ajax-element), not by this store:
 * adopt it as loaded so pagination and stale refresh work. loadAJAX returns no
 * has_more, so a full first page assumes more (an empty next page ends it).
 * @param el
 */
const adoptPreloadedList = ( el ) => {
	const state = instances.get( el );
	if ( ! state || ! state.isProfile || state.loaded || state.loading ) {
		return;
	}

	const count = state.listEl ? state.listEl.querySelectorAll( `.${ CLASS_ITEM }` ).length : 0;
	setState( el, { loaded: true, hasMore: count >= LIST_LIMIT } );
	if ( count >= LIST_LIMIT ) {
		ensureSentinel( el );
	}
};

/**
 * `lp-ajax-completed` (loadAJAX) fires after a .lp-load-ajax-element is filled.
 * @param element
 */
const onAjaxCompleted = ( element ) => {
	const el = element?.closest?.( SELECTOR_INSTANCE );
	if ( el && instances.has( el ) ) {
		adoptPreloadedList( el );
	}
};

const unregisterInstance = ( el ) => {
	instances.delete( el );
};

/**
 * Server-authoritative unread count — mutation responses and polls both write
 * here so late responses reconcile instead of stacking optimistic deltas.
 * @param count
 */
const setUnread = ( count ) => {
	unreadCount = Math.max( 0, count );
	syncBadges();
};

/**
 * Every rendered copy of a notification (dropdown + profile + second bell).
 * @param notificationId
 */
const itemsFor = ( notificationId ) => [
	...document.querySelectorAll(
		`.${ CLASS_ITEM }[data-notification-id="${ notificationId }"]`
	),
];

const isUnread = ( item ) =>
	item.classList.contains( `${ CLASS_ITEM }--unread` );

const applyRead = ( item ) => {
	item.classList.remove( `${ CLASS_ITEM }--unread` );
	item.querySelector( `.${ CLASS_ITEM }__mark-read` )?.remove();
};

const updateEmptyState = ( el ) => {
	const state = instances.get( el );
	if ( ! state || ! state.listEl ) {
		return;
	}
	const hasItems = !! state.listEl.querySelector( `.${ CLASS_ITEM }` );
	if ( state.emptyEl ) {
		state.emptyEl.hidden = hasItems;
	}
};

/**
 * Optimistic mark-read of one notification across all rendered copies.
 * Snapshots outerHTML + count so a failure restores the exact DOM.
 * @param item
 */
const markRead = ( item ) => {
	const notificationId = parseInt( item.dataset.notificationId, 10 );
	if ( ! notificationId || item.dataset.pending ) {
		return;
	}
	if ( ! isUnread( item ) ) {
		return;
	}

	const copies = itemsFor( notificationId );
	const snapshot = copies.map( ( el ) => ( { el, html: el.outerHTML } ) );
	const prevCount = unreadCount;
	mutationSeq++;

	copies.forEach( ( el ) => {
		el.dataset.pending = '1';
		applyRead( el );
	} );
	setUnread( ( unreadCount ?? 1 ) - 1 );

	fetchAJAX(
		{ action: ACTION_MARK_READ, notification_id: notificationId },
		{
			success: ( response ) => {
				if ( 'success' === response.status && response.data ) {
					setUnread( parseInt( response.data.count, 10 ) || 0 );
				} else {
					rollback( snapshot, prevCount, response.message );
				}
			},
			error: () => rollback( snapshot, prevCount ),
			completed: () => {
				itemsFor( notificationId ).forEach( ( el ) => {
					delete el.dataset.pending;
				} );
			},
		}
	);
};

/**
 * Optimistic archive: items removed everywhere, restored on failure.
 * @param item
 */
const archive = ( item ) => {
	const notificationId = parseInt( item.dataset.notificationId, 10 );
	if ( ! notificationId || item.dataset.pending ) {
		return;
	}

	const copies = itemsFor( notificationId );
	const snapshot = copies.map( ( el ) => ( { el, html: el.outerHTML } ) );
	const prevCount = unreadCount;
	mutationSeq++;
	const wasUnread = isUnread( item );

	copies.forEach( ( el ) => {
		el.dataset.pending = '1';
		el.style.display = 'none'; // keep in DOM for easy rollback
	} );
	if ( wasUnread ) {
		setUnread( ( unreadCount ?? 1 ) - 1 );
	}

	fetchAJAX(
		{ action: ACTION_ARCHIVE, notification_id: notificationId },
		{
			success: ( response ) => {
				if ( 'success' === response.status && response.data ) {
					itemsFor( notificationId ).forEach( ( el ) => el.remove() );
					instances.forEach( ( state, el ) => updateEmptyState( el ) );
					setUnread( parseInt( response.data.count, 10 ) || 0 );
				} else {
					rollback( snapshot, prevCount, response.message );
				}
			},
			error: () => rollback( snapshot, prevCount ),
		}
	);
};

/** Optimistic mark-all-read; restores every unread item on failure. */
const markAllRead = () => {
	if ( ! unreadCount ) {
		return;
	}

	const unread = [ ...document.querySelectorAll( `.${ CLASS_ITEM }--unread` ) ];
	const snapshot = unread.map( ( el ) => ( { el, html: el.outerHTML } ) );
	const prevCount = unreadCount;
	mutationSeq++;

	unread.forEach( applyRead );
	setUnread( 0 );

	fetchAJAX(
		{ action: ACTION_MARK_ALL, args: {} },
		{
			success: ( response ) => {
				if ( 'success' === response.status ) {
					setUnread( parseInt( response.data?.count, 10 ) || 0 );
				} else {
					rollback( snapshot, prevCount, response.message );
				}
			},
			error: () => rollback( snapshot, prevCount ),
		}
	);
};

/**
 * Restore snapshot DOM and count after a failed mutation.
 * @param snapshot
 * @param prevCount
 * @param message
 */
const rollback = ( snapshot, prevCount, message = '' ) => {
	// Resolve before restoring: outerHTML detaches the snapshot element.
	const errorEl = snapshot[ 0 ]?.el
		?.closest( SELECTOR_INSTANCE )
		?.querySelector( `.${ CLASS_ERROR }` );

	snapshot.forEach( ( { el, html } ) => {
		if ( el.isConnected ) {
			el.outerHTML = html;
		}
	} );
	setUnread( prevCount ?? 0 );
	if ( errorEl && message ) {
		errorEl.textContent = message;
		errorEl.hidden = false;
	}
};

const refreshCount = () => {
	const requestId = ++pollSeq;
	const mutationAtStart = mutationSeq;

	fetchAJAX(
		{ action: ACTION_COUNT, args: {} },
		{
			success: ( response ) => {
				if ( requestId !== pollSeq ) {
					return; // Stale poll — a newer request already ran.
				}

				const { status, data } = response;
				if ( 'success' !== status || ! data || 'undefined' === typeof data.count ) {
					schedulePoll( true );
					return;
				}

				// A mutation ran meanwhile: its response holds the fresher count, and this
				// older one would look like a new arrival and reload the lists.
				if ( mutationAtStart !== mutationSeq ) {
					schedulePoll( false );
					return;
				}

				const previous = unreadCount;
				unreadCount = Math.max( 0, parseInt( data.count, 10 ) || 0 );
				syncBadges();

				// New notifications arrived: invalidate every loaded list.
				if ( null !== previous && unreadCount > previous ) {
					instances.forEach( ( state, el ) => {
						if ( state.loaded ) {
							setState( el, { stale: true, hasMore: true } );
							// Profile list is always visible; dropdowns only refetch when open.
							if ( state.isProfile || isOpen( el ) ) {
								ensureList( el );
							}
						}
					} );
				}

				schedulePoll( false );
			},
			error: () => schedulePoll( true ),
		}
	);
};

const schedulePoll = ( failed ) => {
	clearTimeout( pollTimer );
	pollDelay = failed
		? Math.min( pollDelay * 2, POLL_MAX_BACKOFF )
		: POLL_INTERVAL;

	pollTimer = setTimeout( () => {
		if ( 'visible' === document.visibilityState && instances.size ) {
			refreshCount();
		} else {
			schedulePoll( false );
		}
	}, pollDelay );
};

const initSentinelObserver = () => {
	if ( 'undefined' === typeof IntersectionObserver ) {
		return;
	}

	sentinelObserver = new IntersectionObserver( ( entries ) => {
		entries.forEach( ( entry ) => {
			if ( ! entry.isIntersecting ) {
				return;
			}
			const el = entry.target
				.closest( `.${ CLASS_INSTANCE }` );
			if ( el && instances.has( el ) ) {
				fetchListPage( el );
			}
		} );
	} );
};

const initDomObserver = () => {
	if ( 'undefined' === typeof MutationObserver ) {
		return;
	}

	domObserver = new MutationObserver( ( mutations ) => {
		mutations.forEach( ( mutation ) => {
			mutation.addedNodes.forEach( ( node ) => {
				if ( node.nodeType !== 1 ) {
					return;
				}
				if ( node.matches?.( SELECTOR_INSTANCE ) ) {
					registerInstance( node );
				}
				node.querySelectorAll?.( SELECTOR_INSTANCE ).forEach( registerInstance );
			} );
			mutation.removedNodes.forEach( ( node ) => {
				if ( node.nodeType !== 1 ) {
					return;
				}
				if ( node.matches?.( SELECTOR_INSTANCE ) ) {
					unregisterInstance( node );
				}
				node.querySelectorAll?.( SELECTOR_INSTANCE ).forEach( unregisterInstance );
			} );
		} );
	} );
	domObserver.observe( document.body || document.documentElement, {
		childList: true,
		subtree: true,
	} );
};

const onDocumentClick = ( e ) => {
	const bell = e.target.closest( `.${ CLASS_BELL }` );
	if ( bell ) {
		const el = bell.closest( `.${ CLASS_INSTANCE }` );
		if ( el ) {
			setOpen( el, ! isOpen( el ) );
		}
		return;
	}

	const markReadBtn = e.target.closest( `.${ CLASS_ITEM }__mark-read` );
	if ( markReadBtn ) {
		const item = markReadBtn.closest( `.${ CLASS_ITEM }` );
		if ( item ) {
			markRead( item );
		}
		return;
	}

	const archiveBtn = e.target.closest( `.${ CLASS_ITEM }__archive` );
	if ( archiveBtn ) {
		const item = archiveBtn.closest( `.${ CLASS_ITEM }` );
		if ( item ) {
			archive( item );
		}
		return;
	}

	if ( e.target.closest( `.${ CLASS_MARK_ALL }` ) ) {
		markAllRead();
		return;
	}

	// Close open dropdowns on outside click.
	if ( ! e.target.closest( `.${ CLASS_INSTANCE }` ) ) {
		instances.forEach( ( state, el ) => {
			if ( isOpen( el ) ) {
				setOpen( el, false );
			}
		} );
	}
};

/**
 * Escape closes the open dropdown and returns focus to its bell.
 * @param e
 */
const onDocumentKeydown = ( e ) => {
	if ( 'Escape' !== e.key ) {
		return;
	}

	instances.forEach( ( state, el ) => {
		if ( isOpen( el ) ) {
			setOpen( el, false );
			el.querySelector( `.${ CLASS_BELL }` )?.focus();
		}
	} );
};

export const initNotifications = () => {
	if ( ! document.querySelector( SELECTOR_INSTANCE ) ) {
		return;
	}
	if ( instances.size ) {
		return; // Singleton — already initialized.
	}

	initSentinelObserver(); // before registering: preloaded profile lists observe their sentinel
	document.querySelectorAll( SELECTOR_INSTANCE ).forEach( registerInstance );
	syncBadges();
	initDomObserver();

	document.addEventListener( 'click', onDocumentClick );
	document.addEventListener( 'keydown', onDocumentKeydown );
	document.addEventListener( 'visibilitychange', () => {
		if ( 'visible' === document.visibilityState ) {
			refreshCount();
		}
	} );
	window.addEventListener( 'focus', refreshCount );
	window.wp?.hooks?.addAction(
		'lp-ajax-completed',
		'learnpress/notifications',
		onAjaxCompleted
	);

	refreshCount();
};

// Exposed for tests and late integrations (widgets/blocks rendering post-init).
export const lpNotifications = {
	init: initNotifications,
	instances,
	refreshCount,
	ensureList,
	markRead,
	markAllRead,
	archive,
};

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', initNotifications );
} else {
	initNotifications();
}
