/**
 * In-app notifications frontend — singleton store.
 *
 * One count poller drives every bell badge on the page. Dropdown lists load
 * lazily on first open. The user's notifications table is standalone: ./user-notifications-manager.js.
 * A dropdown shows only the newest notifications; "View All" leads to the rest.
 * Item/header actions show lp-button `loading` until the server answers.
 *
 * Uses window.lpAJAXG.fetchAJAX (provided by the 'lp-load-ajax' dependency) so the
 * X-LP-Nonce-Invalid refresh/retry flow applies to cached pages automatically.
 */
import * as lpUtils from 'lpAssetsJsPath/utils.js';

const CLASS_ITEM = 'lp-notification-item';
const CLASS_ITEM_UNREAD = 'lp-notification-item--unread';
const CLASS_ITEM_MARK_READ = 'lp-notification-item__mark-read';

const BADGE_CAP = 99;
const POLL_INTERVAL = 60000;
const POLL_MAX_BACKOFF = POLL_INTERVAL * 5;
const REFRESH_MIN_GAP = 2000; // focus + visibilitychange fire together on tab return
const LINK_READ_TIMEOUT = 1500; // max wait for mark-read before following an item link
const OS_NOTIFICATION_TAG = 'lp-notifications'; // one OS notification at a time, across tabs
const RUNG_COUNT_KEY = 'lp-notifications-rung'; // unread count the bell last rang for, shared by all tabs

const ACTION_COUNT = 'notification_count';
const ACTION_MARK_READ = 'notification_mark_read';
const ACTION_MARK_UNREAD = 'notification_mark_unread';
const ACTION_MARK_ALL = 'notification_mark_all_read';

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
		this.permissionAsked = false;
		this.soundOn = false; // setting `noti_sound`, sent with the count
		this.audio = null;
	}

	init() {
		const { elInstance } = Notifications.selectors;
		if ( this.instances.size || ! document.querySelector( elInstance ) ) {
			return; // Singleton, or nothing to drive.
		}

		document.querySelectorAll( elInstance )
			.forEach( ( el ) => this.registerInstance( el ) );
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
			{ selector: selectors.elMarkAll, callBack: this.clickMarkAll.bind( this ) },
			{ selector: selectors.elTab, callBack: this.clickTab.bind( this ) },
			{ selector: selectors.elRefresh, callBack: this.clickRefresh.bind( this ) },
			{ selector: selectors.elDocument, callBack: this.closeOnOutsideClick.bind( this ) },
		] );
		// Middle click opens a new tab without a click event.
		lpUtils.eventHandlers( 'auxclick', [ { selector: selectors.elItemLink, callBack: this.onItemAuxClick.bind( this ) } ] );
		// Not delegated: Escape may target document itself (no closest()).
		document.addEventListener( 'keydown', ( e ) => this.onKeydown( e ) );
		// Capture: a stopPropagation() elsewhere must not keep the sound locked.
		[ 'click', 'keydown' ].forEach( ( type ) =>
			document.addEventListener( type, () => this.unlockSound(), true )
		);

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
		if ( ! item || ! isUnread( item ) || item.hasAttribute( 'data-pending' ) ) {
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

	// Widgets/blocks rendered after init register themselves.
	initDomObserver() {
		const { elInstance } = Notifications.selectors;
		lpUtils.listenElementCreated( ( node ) => {
			if ( node.matches( elInstance ) ) {
				this.registerInstance( node );
			}
			node.querySelectorAll( elInstance ).forEach( ( el ) => this.registerInstance( el ) );
		} );
	}

	// ---------------------------------------------------------------------
	// List
	// ---------------------------------------------------------------------

	/**
	 * Load a list that is not loaded yet or is stale.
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
		Object.assign( state, { loaded: false, stale: false } );
		this.fetchList( el );
	}

	fetchList( el ) {
		const state = this.instances.get( el );
		// TemplateAJAX .lp-target holds the request data (args + callback).
		const elTarget = state.listEl?.querySelector( '.lp-target[data-send]' );
		if ( ! elTarget ) {
			return;
		}

		state.loading = true;
		lpUtils.lpShowHideEl( state.loadingEl, 1 );

		const dataSend = window.lpAJAXG.getDataSetCurrent( elTarget );
		const args = { ...dataSend.args };
		if ( 'unread' === state.filter ) {
			args.filter = 'unread';
		}

		window.lpAJAXG.fetchAJAX(
			{ ...dataSend, args },
			{
				success: ( response ) => {
					const { status, data } = response;
					if ( 'success' !== status ) {
						this.showError( el, response.message );
						return;
					}

					// The items <ul> or the server's empty message.
					listTarget( state.listEl ).innerHTML = data.content ?? '';
					state.loaded = true;
					lpUtils.lpShowHideEl( state.errorEl, 0 );
				},
				error: () => this.showError( el ),
				completed: () => {
					el.querySelectorAll( Notifications.selectors.elRefresh )
						.forEach( ( btn ) => lpUtils.lpSetLoadingEl( btn, 0 ) );
					state.loading = false;
					lpUtils.lpShowHideEl( state.loadingEl, 0 );
					// Tab switched while this list loaded: ensureList skipped it, reload now.
					if ( state.stale && this.isOpen( el ) ) {
						this.ensureList( el );
					}
				},
			}
		);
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
	 * Tab click: switch the list filter and reload it.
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
	 * Refresh button: refetch the list and resync the badge.
	 *
	 * @param {Element} el
	 */
	refreshList( el ) {
		const state = this.instances.get( el );
		if ( ! state || state.loading ) {
			return;
		}

		state.stale = true;
		el.querySelectorAll( Notifications.selectors.elRefresh )
			.forEach( ( btn ) => lpUtils.lpSetLoadingEl( btn, 1 ) );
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
			state.stale = true;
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
	 * Mark one notification read / unread; every rendered copy is locked until the request finishes.
	 *
	 * @param {Element}       item
	 * @param {boolean}       read   true: mark read, false: mark unread
	 * @param {Element|null}  btn    clicked button, shows loading
	 * @param {Function|null} onDone called when the request finishes (success or failure)
	 */
	setReadState( item, read, btn = null, onDone = null ) {
		const recipientId = toInt( item.dataset.recipientId );
		if ( ! recipientId || item.hasAttribute( 'data-pending' ) || isUnread( item ) !== read ) {
			return;
		}

		const setPending = ( pending ) =>
			itemsFor( recipientId ).forEach( ( el ) => el.toggleAttribute( 'data-pending', pending ) );

		setPending( true );
		this.mutate(
			{ action: read ? ACTION_MARK_READ : ACTION_MARK_UNREAD, id: recipientId },
			btn,
			() => itemsFor( recipientId ).forEach( ( el ) => applyRead( el, read ) ),
			() => {
				setPending( false );
				onDone?.();
			},
			item
		);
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
	 * @param {Object}  data   response data
	 * @param {boolean} isPoll false: the user's own action changed the count, no tab may ring for it
	 */
	setCounts( data, isPoll = false ) {
		if ( undefined !== data?.total ) {
			this.totalCount = toInt( data.total );
		}
		this.unreadCount = toInt( data?.count );
		this.syncBadges();
		// A poll only lowers it (notifications were read): the next arrival must ring again.
		if ( ! isPoll || this.getRungCount() > this.unreadCount ) {
			this.setRungCount( this.unreadCount );
		}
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
					this.soundOn = !! data.sound;

					// Skip if a mutation ran meanwhile: its response holds the fresher count, and
					// this older one would look like a new arrival and reload the lists.
					if ( mutationAtStart === this.mutationSeq ) {
						const previous = this.unreadCount;
						this.setCounts( data, true );
						if ( null !== previous && this.unreadCount > previous ) {
							this.ring();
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
	// Sound (Web Audio API, no audio file)
	// ---------------------------------------------------------------------

	/** Browsers keep audio suspended until a click or key press: start it inside that gesture. */
	unlockSound() {
		if ( ! this.soundOn || ! window.AudioContext || this.canRing() ) {
			return;
		}

		this.audio = this.audio || new window.AudioContext();
		this.audio.resume().catch( () => {} );
	}

	canRing() {
		return this.soundOn && 'running' === this.audio?.state;
	}

	/** Ring once per new unread count, whatever the number of open tabs. */
	ring() {
		if ( ! this.canRing() || this.getRungCount() >= this.unreadCount ) {
			return;
		}

		this.setRungCount( this.unreadCount );
		// Two bell strikes: [ frequency in Hz, delay in seconds ].
		[ [ 1319, 0 ], [ 1047, 0.18 ] ].forEach( ( [ frequency, delay ] ) => {
			const start = this.audio.currentTime + delay;
			const gain = this.audio.createGain();
			gain.gain.setValueAtTime( 0.0001, start );
			gain.gain.exponentialRampToValueAtTime( 0.25, start + 0.01 );
			gain.gain.exponentialRampToValueAtTime( 0.0001, start + 0.9 );
			gain.connect( this.audio.destination );

			const oscillator = this.audio.createOscillator();
			oscillator.frequency.value = frequency;
			oscillator.connect( gain );
			oscillator.start( start );
			oscillator.stop( start + 0.9 );
		} );
	}

	// localStorage throws when the browser blocks site data: each tab then rings on its own.
	getRungCount() {
		try {
			return toInt( window.localStorage.getItem( RUNG_COUNT_KEY ) );
		} catch ( e ) {
			return 0;
		}
	}

	setRungCount( count ) {
		try {
			window.localStorage.setItem( RUNG_COUNT_KEY, count );
		} catch ( e ) {}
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
			// Sound off, or a bell already rang (here or in another tab).
			const silent = ! this.soundOn || this.canRing() || this.getRungCount() >= this.unreadCount;
			const notice = new Notification( message, { tag: OS_NOTIFICATION_TAG, silent } );
			if ( ! silent ) {
				this.setRungCount( this.unreadCount ); // The OS sound replaces the bell in every tab.
			}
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
			if ( 'visible' === document.visibilityState || this.canShowOSNotification() ) {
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
