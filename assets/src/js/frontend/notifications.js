/**
 * In-app notifications frontend — singleton store.
 *
 * One count poller drives every bell badge on the page. Dropdown lists load
 * lazily on first open. The user's notifications table is standalone: ./user-notifications-manager.js.
 * Pagination uses the recipient `before_id` cursor via
 * IntersectionObserver. Item/header actions show lp-button `loading` until the server answers.
 *
 * Uses window.lpAJAXG.fetchAJAX (provided by the 'lp-load-ajax' dependency) so the
 * X-LP-Nonce-Invalid refresh/retry flow applies to cached pages automatically.
 */
import * as lpUtils from 'lpAssetsJsPath/utils.js';

const CLASS_ITEM = 'lp-notification-item';
const CLASS_ITEM_UNREAD = 'lp-notification-item--unread';
const CLASS_ITEM_MARK_READ = 'lp-notification-item__mark-read';
const CLASS_SENTINEL = 'lp-notifications__sentinel';

const BADGE_CAP = 99;
const LIST_LIMIT = 20;
const POLL_INTERVAL = 60000;
const POLL_MAX_BACKOFF = POLL_INTERVAL * 5;
const REFRESH_MIN_GAP = 2000; // focus + visibilitychange fire together on tab return
const LINK_READ_TIMEOUT = 1500; // max wait for mark-read before following an item link
const OS_NOTIFICATION_TAG = 'lp-notifications'; // one OS notification at a time, across tabs

const ACTION_COUNT = 'notification_count';
const ACTION_MARK_READ = 'notification_mark_read';
const ACTION_MARK_UNREAD = 'notification_mark_unread';
const ACTION_MARK_ALL = 'notification_mark_all_read';
const ACTION_DELETE = 'notification_delete';

const toInt = ( value ) => Math.max( 0, parseInt( value, 10 ) || 0 );

const isUnread = ( item ) => item.classList.contains( CLASS_ITEM_UNREAD );

// Both read/unread buttons stay in the DOM; CSS shows the one matching --unread.
const applyRead = ( item, read = true ) => item.classList.toggle( CLASS_ITEM_UNREAD, ! read );

/**
 * Every rendered copy of a notification (dropdown + profile + second bell).
 *
 * @param {number} recipientId
 * @return {Element[]} items
 */
const itemsFor = ( recipientId ) => [
	...document.querySelectorAll( `.${ CLASS_ITEM }[data-recipient-id="${ recipientId }"]` ),
];

/**
 * Element that holds the list HTML: TemplateAJAX's .lp-target, or the list itself.
 *
 * @param {Element} listEl
 * @return {Element} target
 */
const listTarget = ( listEl ) => listEl.querySelector( '.lp-target' ) || listEl;

/**
 * Last recipient id in a list — the `before_id` cursor for the next page.
 *
 * @param {Element} listEl
 * @return {number} recipient id
 */
const lastRecipientId = ( listEl ) => {
	const items = listEl.querySelectorAll( `.${ CLASS_ITEM }[data-recipient-id]` );
	return items.length ? toInt( items[ items.length - 1 ].dataset.recipientId ) : 0;
};

export class Notifications {
	static selectors = {
		elDocument: 'html',
		elInstance: '[data-notification-instance]',
		elWrap: '.lp-notifications',
		elBell: '.lp-notifications__bell',
		elBadge: '[data-notification-instance] .lp-notifications__badge',
		elDropdown: '.lp-notifications__dropdown',
		elList: '.lp-notifications__list',
		elLoading: '.lp-notifications__loading',
		elError: '.lp-notifications__error',
		elMarkAll: '.lp-notifications__mark-all',
		elRefresh: '.lp-notifications__refresh',
		elTab: '.lp-notifications__tab',
		elTabCount: '.lp-notifications__tab-count',
		elItem: `.${ CLASS_ITEM }`,
		elItemUnread: `.${ CLASS_ITEM_UNREAD }`,
		elItemLink: `a.${ CLASS_ITEM }__main`,
		elItemMarkRead: `.${ CLASS_ITEM_MARK_READ }`,
		elItemReadToggle: `.${ CLASS_ITEM_MARK_READ }, .${ CLASS_ITEM }__mark-unread`,
		elItemDelete: `.${ CLASS_ITEM }__delete`,
		elControlNoLink: '[data-notification-instance] a[href="#"]',
		elControlRole: '[data-notification-instance] a[role="button"], [data-notification-instance] a[role="tab"]',
	};

	constructor() {
		/**
		 * Per-instance state, keyed by the [data-notification-instance] element.
		 *
		 * @type {Map<Element, Object>}
		 */
		this.instances = new Map();
		this.unreadCount = null;
		this.totalCount = null; // all notifications, for the "All" tab
		this.pollTimer = null;
		this.pollDelay = POLL_INTERVAL;
		this.pollSeq = 0;
		this.lastRefreshAt = 0;
		// Bumped by every mutation: a poll sent before it carries a pre-mutation count.
		this.mutationSeq = 0;
		this.sentinelObserver = null;
		this.permissionAsked = false;
	}

	init() {
		const { elInstance } = Notifications.selectors;
		if ( this.instances.size || ! document.querySelector( elInstance ) ) {
			return; // Singleton, or nothing to drive.
		}

		this.initSentinelObserver(); // before registering instances
		document.querySelectorAll( elInstance ).forEach( ( el ) => this.registerInstance( el ) );
		this.initDomObserver();
		this.events();
		this.refreshCount();
	}

	events() {
		const { selectors } = Notifications;
		lpUtils.eventHandlers( 'click', [
			{ selector: selectors.elItemLink, callBack: this.onItemLinkClick.bind( this ) },
			{ selector: selectors.elControlNoLink, callBack: this.preventControlLink.bind( this ) },
			{ selector: selectors.elBell, callBack: this.toggleDropdown.bind( this ) },
			{ selector: selectors.elItemReadToggle, callBack: this.clickReadToggle.bind( this ) },
			{ selector: selectors.elItemDelete, callBack: this.clickDelete.bind( this ) },
			{ selector: selectors.elMarkAll, callBack: this.clickMarkAll.bind( this ) },
			{ selector: selectors.elTab, callBack: this.clickTab.bind( this ) },
			{ selector: selectors.elRefresh, callBack: this.clickRefresh.bind( this ) },
			{ selector: selectors.elDocument, callBack: this.closeOnOutsideClick.bind( this ) },
		] );
		// Middle click opens a new tab without a click event.
		lpUtils.eventHandlers( 'auxclick', [ { selector: selectors.elItemLink, callBack: this.onItemAuxClick.bind( this ) } ] );
		// Not delegated: Escape may target document itself (no closest()).
		document.addEventListener( 'keydown', ( e ) => this.onKeydown( e ) );

		document.addEventListener( 'visibilitychange', () => {
			if ( 'visible' === document.visibilityState ) {
				this.refreshOnReturn();
			}
		} );
		window.addEventListener( 'focus', () => this.refreshOnReturn() );
	}

	// ---------------------------------------------------------------------
	// Events
	// ---------------------------------------------------------------------

	// Controls are <a href="#"> (so themes do not restyle them as buttons): never follow them.
	preventControlLink( args ) {
		args.e.preventDefault();
	}

	toggleDropdown( args ) {
		this.askOSPermission();
		const el = args.target.closest( Notifications.selectors.elWrap );
		if ( el ) {
			this.setOpen( el, ! this.isOpen( el ) );
		}
	}

	clickReadToggle( args ) {
		const btn = args.target.closest( Notifications.selectors.elItemReadToggle );
		const item = btn.closest( Notifications.selectors.elItem );
		if ( item ) {
			this.setReadState( item, btn.classList.contains( CLASS_ITEM_MARK_READ ), btn );
		}
	}

	clickDelete( args ) {
		const btn = args.target.closest( Notifications.selectors.elItemDelete );
		const item = btn.closest( Notifications.selectors.elItem );
		if ( item ) {
			this.deleteItem( item, btn );
		}
	}

	clickMarkAll( args ) {
		this.markAllRead( args.target.closest( Notifications.selectors.elMarkAll ) );
	}

	clickTab( args ) {
		const tab = args.target.closest( Notifications.selectors.elTab );
		const el = tab.closest( Notifications.selectors.elInstance );
		if ( el ) {
			this.setFilter( el, tab.dataset.filter );
		}
	}

	clickRefresh( args ) {
		const el = args.target.closest( Notifications.selectors.elInstance );
		if ( el ) {
			this.refreshList( el );
		}
	}

	closeOnOutsideClick( args ) {
		if ( ! args.target.closest( Notifications.selectors.elWrap ) ) {
			this.closeAll();
		}
	}

	onItemAuxClick( args ) {
		if ( 1 === args.e.button ) {
			this.onItemLinkClick( args );
		}
	}

	/**
	 * Clicking an unread item link marks it read. Same-tab: wait for the request
	 * (fetchAJAX has no keepalive, navigation would abort it), at most LINK_READ_TIMEOUT.
	 * New tab (modifier / middle click / target=_blank): fire and let the browser go.
	 *
	 * @param {Object} args
	 */
	onItemLinkClick( args ) {
		const { e } = args;
		const { selectors } = Notifications;
		const link = args.target.closest( selectors.elItemLink );
		const item = link.closest( selectors.elItem );
		if ( ! item || ! isUnread( item ) || item.dataset.pending ) {
			return;
		}

		const btn = item.querySelector( selectors.elItemMarkRead );
		const newTab = e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || 0 !== e.button || '_blank' === link.target;
		if ( newTab ) {
			this.setReadState( item, true, btn );
			return;
		}

		e.preventDefault();
		let followed = false;
		const follow = () => {
			if ( ! followed ) {
				followed = true;
				this.navigate( link.href );
			}
		};
		setTimeout( follow, LINK_READ_TIMEOUT );
		this.setReadState( item, true, btn, follow );
	}

	/**
	 * Escape closes the open dropdown and returns focus to its bell. Space activates
	 * <a role="button|tab"> controls like a button (Enter already clicks a link).
	 *
	 * @param {KeyboardEvent} e
	 */
	onKeydown( e ) {
		if ( ' ' === e.key ) {
			const control = e.target.closest?.( Notifications.selectors.elControlRole );
			if ( control ) {
				e.preventDefault();
				control.click();
			}
		} else if ( 'Escape' === e.key ) {
			this.closeAll( true );
		}
	}

	// Overridable in tests.
	navigate( url ) {
		window.location.assign( url );
	}

	// ---------------------------------------------------------------------
	// Instances
	// ---------------------------------------------------------------------

	registerInstance( el ) {
		if ( this.instances.has( el ) ) {
			return;
		}

		const { selectors } = Notifications;
		this.instances.set( el, {
			filter: 'all', // 'all' | 'unread' (tabs)
			loaded: false,
			stale: false,
			loading: false,
			hasMore: true,
			listEl: el.querySelector( selectors.elList ),
			loadingEl: el.querySelector( selectors.elLoading ),
			errorEl: el.querySelector( selectors.elError ),
		} );

		this.syncBadges(); // A late-registered bell must show the current count.

	}

	isOpen( el ) {
		const dropdown = el.querySelector( Notifications.selectors.elDropdown );
		return !! dropdown && ! dropdown.hidden;
	}

	setOpen( el, open ) {
		const bell = el.querySelector( Notifications.selectors.elBell );
		const dropdown = el.querySelector( Notifications.selectors.elDropdown );
		if ( ! bell || ! dropdown ) {
			return;
		}

		dropdown.hidden = ! open;
		bell.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		if ( open ) {
			this.ensureList( el );
		}
	}

	/**
	 * Close every open dropdown.
	 *
	 * @param {boolean} focusBell return focus to the bell (keyboard close)
	 */
	closeAll( focusBell = false ) {
		this.instances.forEach( ( state, el ) => {
			if ( this.isOpen( el ) ) {
				this.setOpen( el, false );
				if ( focusBell ) {
					el.querySelector( Notifications.selectors.elBell )?.focus();
				}
			}
		} );
	}

	initSentinelObserver() {
		if ( 'undefined' === typeof IntersectionObserver ) {
			return;
		}

		this.sentinelObserver = new IntersectionObserver( ( entries ) => {
			entries.forEach( ( entry ) => {
				const el = entry.isIntersecting && entry.target.closest( Notifications.selectors.elWrap );
				if ( el ) {
					this.fetchListPage( el );
				}
			} );
		} );
	}

	// Widgets/blocks rendered after init register themselves; removed ones are dropped.
	initDomObserver() {
		if ( 'undefined' === typeof MutationObserver ) {
			return;
		}

		const { elInstance } = Notifications.selectors;
		const forEachInstance = ( nodes, callBack ) =>
			nodes.forEach( ( node ) => {
				if ( 1 !== node.nodeType ) {
					return;
				}
				if ( node.matches( elInstance ) ) {
					callBack( node );
				}
				node.querySelectorAll( elInstance ).forEach( callBack );
			} );

		new MutationObserver( ( mutations ) => {
			mutations.forEach( ( mutation ) => {
				forEachInstance( mutation.addedNodes, ( el ) => this.registerInstance( el ) );
				forEachInstance( mutation.removedNodes, ( el ) => this.instances.delete( el ) );
			} );
		} ).observe( document.body || document.documentElement, { childList: true, subtree: true } );
	}

	// ---------------------------------------------------------------------
	// List
	// ---------------------------------------------------------------------

	/**
	 * Load the first page of a list that is not loaded yet or is stale.
	 *
	 * @param {Element} el
	 */
	ensureList( el ) {
		const state = this.instances.get( el );
		if ( ! state || state.loading || ( state.loaded && ! state.stale ) ) {
			return;
		}

		if ( state.stale ) {
			listTarget( state.listEl ).innerHTML = '';
		}
		// Cleared list = first page again; applyListPage only fills when !loaded.
		Object.assign( state, { hasMore: true, loaded: false, stale: false } );
		this.fetchListPage( el );
	}

	fetchListPage( el ) {
		const state = this.instances.get( el );
		if ( ! state || state.loading || ! state.hasMore ) {
			return;
		}

		// TemplateAJAX .lp-target holds the request data (args + callback).
		const elTarget = state.listEl?.querySelector( '.lp-target[data-send]' );
		if ( ! elTarget ) {
			return;
		}

		const { selectors } = Notifications;
		// Instance removed (or re-registered) while the request ran: drop the response.
		const isCurrent = () => this.instances.get( el ) === state;

		state.loading = true;
		lpUtils.lpShowHideEl( state.loadingEl, 1 );

		const dataSend = window.lpAJAXG.getDataSetCurrent( elTarget );
		const args = { ...dataSend.args };
		delete args.before_id;
		delete args.filter;
		if ( 'unread' === state.filter ) {
			args.filter = 'unread';
		}
		const beforeId = lastRecipientId( state.listEl );
		if ( beforeId ) {
			args.before_id = beforeId;
		}

		window.lpAJAXG.fetchAJAX(
			{ ...dataSend, args },
			{
				success: ( response ) => {
					if ( ! isCurrent() ) {
						return;
					}

					const { status, data } = response;
					if ( 'success' !== status ) {
						this.showError( el, response.message );
						return;
					}

					const added = this.applyListPage( state, data.content );
					state.loaded = true;
					// Trust the server's has_more; guess from page size for callbacks that omit it.
					state.hasMore = 'boolean' === typeof data.has_more ? data.has_more : added >= LIST_LIMIT;

					lpUtils.lpShowHideEl( state.errorEl, 0 );
					if ( state.hasMore && state.listEl.querySelector( selectors.elItem ) ) {
						this.ensureSentinel( state.listEl );
					}
				},
				error: () => {
					if ( isCurrent() ) {
						this.showError( el );
					}
				},
				completed: () => {
					el.querySelectorAll( selectors.elRefresh ).forEach( ( btn ) => lpUtils.lpSetLoadingEl( btn, 0 ) );
					if ( ! isCurrent() ) {
						return;
					}

					state.loading = false;
					lpUtils.lpShowHideEl( state.loadingEl, 0 );
					// New arrivals while this page loaded: ensureList skipped them, reload now.
					if ( state.stale && this.isOpen( el ) ) {
						this.ensureList( el );
					}
				},
			}
		);
	}

	/**
	 * Append one fetched page to the list; the first page replaces the list content.
	 *
	 * @param {Object} state   instance state
	 * @param {string} content page HTML
	 * @return {number} items added
	 */
	applyListPage( state, content = '' ) {
		const tmp = document.createElement( 'div' );
		tmp.innerHTML = content;
		const newItems = tmp.querySelectorAll( Notifications.selectors.elItem );
		const itemsEl = state.listEl.querySelector( '.lp-notifications__items' );

		if ( newItems.length && itemsEl ) {
			itemsEl.append( ...newItems );
		} else if ( ! state.loaded ) {
			// First page: the items <ul> or the server's empty message.
			listTarget( state.listEl ).innerHTML = content;
		}

		return newItems.length;
	}

	/**
	 * Sentinel lives at the end of the scrollable list (so overflow clipping hides
	 * it until scrolled into view) and is re-observed after each page: observe()
	 * on an already-observed target never fires again while it stays visible.
	 *
	 * @param {Element} listEl
	 */
	ensureSentinel( listEl ) {
		let sentinel = listEl.querySelector( `:scope > .${ CLASS_SENTINEL }` );
		if ( ! sentinel ) {
			sentinel = document.createElement( 'div' );
			sentinel.className = CLASS_SENTINEL;
		}
		listEl.append( sentinel ); // keep it last, after newly appended pages

		this.sentinelObserver?.unobserve( sentinel );
		this.sentinelObserver?.observe( sentinel );
	}

	/**
	 * Show the instance error box, with the server message when there is one.
	 *
	 * @param {Element|null} node    instance or any element inside it
	 * @param {string}       message
	 */
	showError( node, message = '' ) {
		const errorEl = this.instances.get( node?.closest( Notifications.selectors.elInstance ) )?.errorEl;
		if ( ! errorEl ) {
			return;
		}
		if ( message ) {
			errorEl.textContent = message;
		}
		lpUtils.lpShowHideEl( errorEl, 1 );
	}

	/**
	 * Tab click: switch the list filter and reload it from page 1.
	 *
	 * @param {Element} el
	 * @param {string}  filter 'all' | 'unread'
	 */
	setFilter( el, filter ) {
		const state = this.instances.get( el );
		if ( ! state || state.filter === filter ) {
			return;
		}

		el.querySelectorAll( Notifications.selectors.elTab ).forEach( ( tab ) => {
			const active = tab.dataset.filter === filter;
			tab.classList.toggle( 'is-active', active );
			tab.setAttribute( 'aria-selected', active ? 'true' : 'false' );
		} );
		Object.assign( state, { filter, stale: true } );
		this.ensureList( el );
	}

	/**
	 * Refresh button: refetch the list from page 1 and resync the badge.
	 *
	 * @param {Element} el
	 */
	refreshList( el ) {
		const state = this.instances.get( el );
		if ( ! state || state.loading ) {
			return;
		}

		state.stale = true;
		el.querySelectorAll( Notifications.selectors.elRefresh ).forEach( ( btn ) => lpUtils.lpSetLoadingEl( btn, 1 ) );
		this.ensureList( el );
		this.refreshCount( false );
	}

	/**
	 * Mark loaded lists stale and reload the visible ones.
	 *
	 * @param {boolean} onlyEmpty only lists that lost their last item (the server sends the empty message)
	 */
	invalidateLists( onlyEmpty = false ) {
		this.instances.forEach( ( state, el ) => {
			if ( ! state.loaded || ( onlyEmpty && state.listEl.querySelector( Notifications.selectors.elItem ) ) ) {
				return;
			}
			Object.assign( state, { stale: true, hasMore: true } );
			// Dropdowns only refetch when open.
			if ( this.isOpen( el ) ) {
				this.ensureList( el );
			}
		} );
	}

	// ---------------------------------------------------------------------
	// Item actions
	// ---------------------------------------------------------------------

	/**
	 * Send one mutation. The button shows `loading` until the server answers; the DOM
	 * changes only on success, so nothing to restore on failure.
	 *
	 * @param {Object}        params    AJAX params
	 * @param {Element|null}  btn       clicked button
	 * @param {Function}      onSuccess called on success, before counts sync
	 * @param {Function|null} onDone    called when the request finishes (success or failure)
	 * @param {Element|null}  errorNode element inside the instance that shows a failure message
	 */
	mutate( params, btn, onSuccess, onDone = null, errorNode = btn ) {
		this.mutationSeq++;
		lpUtils.lpSetLoadingEl( btn, 1 );

		window.lpAJAXG.fetchAJAX( params, {
			success: ( response ) => {
				if ( 'success' === response.status && response.data ) {
					onSuccess();
					this.setCounts( response.data );
				} else {
					this.showError( errorNode, response.message );
				}
			},
			completed: () => {
				lpUtils.lpSetLoadingEl( btn, 0 );
				onDone?.();
			},
		} );
	}

	/**
	 * Run one item action; every rendered copy of the item is locked until it finishes.
	 *
	 * @param {Element}       item
	 * @param {Element|null}  btn       clicked button
	 * @param {string}        action    AJAX action
	 * @param {Function}      onSuccess ( copies ) => void
	 * @param {Function|null} onDone    called when the request finishes (success or failure)
	 */
	runItemAction( item, btn, action, onSuccess, onDone = null ) {
		const recipientId = toInt( item.dataset.recipientId );
		if ( ! recipientId || item.dataset.pending ) {
			return;
		}

		const setPending = ( pending ) =>
			itemsFor( recipientId ).forEach( ( el ) => el.toggleAttribute( 'data-pending', pending ) );

		setPending( true );
		this.mutate(
			{ action, id: recipientId },
			btn,
			() => onSuccess( itemsFor( recipientId ) ),
			() => {
				setPending( false );
				onDone?.();
			},
			item
		);
	}

	/**
	 * Mark one notification read / unread across all rendered copies.
	 *
	 * @param {Element}       item
	 * @param {boolean}       read   true: mark read, false: mark unread
	 * @param {Element|null}  btn    clicked button, shows loading
	 * @param {Function|null} onDone called when the request finishes (success or failure)
	 */
	setReadState( item, read, btn = null, onDone = null ) {
		if ( isUnread( item ) !== read ) {
			return;
		}

		this.runItemAction(
			item,
			btn,
			read ? ACTION_MARK_READ : ACTION_MARK_UNREAD,
			( copies ) => copies.forEach( ( el ) => applyRead( el, read ) ),
			onDone
		);
	}

	/**
	 * Delete one notification: removed everywhere once the server confirms.
	 *
	 * @param {Element}      item
	 * @param {Element|null} btn  clicked button, shows loading
	 */
	deleteItem( item, btn = null ) {
		this.runItemAction( item, btn, ACTION_DELETE, ( copies ) => {
			copies.forEach( ( el ) => el.remove() );
			this.invalidateLists( true );
		} );
	}

	/**
	 * Mark every notification read once the server confirms.
	 *
	 * @param {Element|null} btn clicked mark-all button, shows loading
	 */
	markAllRead( btn = null ) {
		if ( ! this.unreadCount || btn?.classList.contains( lpUtils.lpClassName.loading ) ) {
			return;
		}

		this.mutate( { action: ACTION_MARK_ALL, args: {} }, btn, () =>
			document.querySelectorAll( Notifications.selectors.elItemUnread ).forEach( ( el ) => applyRead( el ) )
		);
	}

	// ---------------------------------------------------------------------
	// Count & polling
	// ---------------------------------------------------------------------

	/** Sync badges, mark-all buttons and tab counts with the latest counts. */
	syncBadges() {
		if ( null === this.unreadCount ) {
			return;
		}

		const { selectors } = Notifications;
		const noUnread = this.unreadCount <= 0;

		document.querySelectorAll( selectors.elBadge ).forEach( ( badge ) => {
			badge.hidden = noUnread;
			badge.textContent = this.unreadCount > BADGE_CAP ? `${ BADGE_CAP }+` : String( this.unreadCount );
		} );
		document.querySelectorAll( selectors.elMarkAll ).forEach( ( btn ) => {
			btn.setAttribute( 'aria-disabled', noUnread ? 'true' : 'false' );
		} );
		document.querySelectorAll( selectors.elTabCount ).forEach( ( el ) => {
			const count = 'unread' === el.dataset.count ? this.unreadCount : this.totalCount;
			el.textContent = null === count ? '' : `(${ count })`;
		} );
	}

	/**
	 * Apply server counts: `count` = unread, `total` (when sent) = all notifications.
	 * Mutation responses and polls both write here so late responses reconcile
	 * instead of stacking optimistic deltas.
	 *
	 * @param {Object} data response data
	 */
	setCounts( data ) {
		if ( undefined !== data?.total ) {
			this.totalCount = toInt( data.total );
		}
		this.unreadCount = toInt( data?.count );
		this.syncBadges();
	}

	/**
	 * Fetch the counts; a higher unread count invalidates loaded lists.
	 *
	 * @param {boolean} invalidate false when the caller just refetched the lists itself
	 */
	refreshCount( invalidate = true ) {
		this.lastRefreshAt = Date.now();
		const requestId = ++this.pollSeq;
		const mutationAtStart = this.mutationSeq;

		window.lpAJAXG.fetchAJAX(
			{ action: ACTION_COUNT, args: { 'id_url': 'notification-count' } },
			{
				success: ( { status, data } ) => {
					if ( requestId !== this.pollSeq ) {
						return; // Stale poll — a newer request already ran.
					}
					if ( 'success' !== status || undefined === data?.count ) {
						this.schedulePoll( true );
						return;
					}

					// Skip if a mutation ran meanwhile: its response holds the fresher count, and
					// this older one would look like a new arrival and reload the lists.
					if ( mutationAtStart === this.mutationSeq ) {
						const previous = this.unreadCount;
						this.setCounts( data );
						if ( null !== previous && this.unreadCount > previous ) {
							this.showOSNotification( data.message );
							if ( invalidate ) {
								this.invalidateLists();
							}
						}
					}
					this.schedulePoll( false );
				},
				error: () => this.schedulePoll( true ),
			}
		);
	}

	// ---------------------------------------------------------------------
	// OS notification (Notification API)
	// ---------------------------------------------------------------------

	/** Ask once per page, inside the bell click gesture (browsers block prompts without one). */
	askOSPermission() {
		if ( this.permissionAsked || 'undefined' === typeof Notification || 'default' !== Notification.permission ) {
			return;
		}

		this.permissionAsked = true;
		// Old Safari: callback form, returns undefined.
		Notification.requestPermission()?.catch( () => {} );
	}

	canShowOSNotification() {
		return 'undefined' !== typeof Notification && 'granted' === Notification.permission;
	}

	/**
	 * Skipped while the user is on the page: the badge already shows the new count.
	 *
	 * @param {string} message server text, pluralized for the new unread count
	 */
	showOSNotification( message ) {
		if ( ! message || document.hasFocus() || ! this.canShowOSNotification() ) {
			return;
		}

		try {
			const notice = new Notification( message, { tag: OS_NOTIFICATION_TAG } );
			notice.onclick = () => {
				window.focus();
				notice.close();
			};
		} catch ( e ) {
			// Android Chrome: the constructor throws (needs a service worker); the badge still shows.
		}
	}

	/** Refresh on tab/window return, skipping a duplicate request fired within REFRESH_MIN_GAP. */
	refreshOnReturn() {
		if ( Date.now() - this.lastRefreshAt >= REFRESH_MIN_GAP ) {
			this.refreshCount();
		}
	}

	/**
	 * Schedule the next poll: back off exponentially after failures. A hidden tab polls only
	 * when it can show an OS notification.
	 *
	 * @param {boolean} failed
	 */
	schedulePoll( failed ) {
		clearTimeout( this.pollTimer );
		this.pollDelay = failed ? Math.min( this.pollDelay * 2, POLL_MAX_BACKOFF ) : POLL_INTERVAL;

		this.pollTimer = setTimeout( () => {
			if ( this.instances.size
				&& ( 'visible' === document.visibilityState || this.canShowOSNotification() ) ) {
				this.refreshCount();
			} else {
				this.schedulePoll( false );
			}
		}, this.pollDelay );
	}
}

const lpNotifications = new Notifications();
// Loaded async: lp-load-ajax (window.lpAJAXG) may not have run yet, nor the page been parsed. `load` fires
// after every async script has run.
if ( window.lpAJAXG && 'loading' !== document.readyState ) {
	lpNotifications.init();
} else {
	window.addEventListener( 'load', () => lpNotifications.init(), { once: true } );
}
window.lpNotifications = lpNotifications; // for user-notifications-manager.js
