/**
 * User notifications list (Profile tab, wp-admin page, Course Builder tab): AJAX filter, row actions (view,
 * mark read / unread, delete), bulk actions and bulk delete confirm.
 *
 * Standalone: it does not need ./notifications.js (the bell). When the bell is on the page too
 * (`window.lpNotifications`), it only tells it the new counts. Needs `window.lpAJAXG` (lp-load-ajax).
 */
import * as lpUtils from 'lpAssetsJsPath/utils.js';
import SweetAlert from 'sweetalert2';

const CLASS_ITEM = 'lp-notification-item';
const CLASS_ITEM_UNREAD = 'lp-notification-item--unread';
const CLASS_ITEM_MARK_READ = 'lp-notification-item__mark-read';
const LINK_READ_TIMEOUT = 1500; // max wait for mark-read before following an item link

const ACTION_MARK_READ = 'notification_mark_read';
const ACTION_MARK_UNREAD = 'notification_mark_unread';
const ACTION_DELETE = 'notification_delete';

const toInt = ( value ) => Math.max( 0, parseInt( value, 10 ) || 0 );
const isUnread = ( item ) => item.classList.contains( CLASS_ITEM_UNREAD );

// Every rendered copy of a notification (this table + a bell dropdown on the same page).
const itemsFor = ( notificationId ) => [
	...document.querySelectorAll( `.${ CLASS_ITEM }[data-notification-id="${ notificationId }"]` ),
];

export class ProfileNotifications {
	static selectors = {
		elWrap: '.lp-profile-notifications',
		elFilter: '.lp-profile-notifications__filter',
		elSubmit: '.lp-profile-notifications__submit',
		elCourse: '#noti_course_text', // course field: its typed text is the filter (digits = ID, text = name)
		elReset: '.lp-profile-notifications .lp-btn-reset', // class of the shared filter form, scoped to this tab
		elCheckbox: '.lp-profile-notifications input[type="checkbox"]',
		elCheckAll: 'lp-profile-notifications__check-all',
		elCheck: '.lp-profile-notifications__check',
		elBulk: '.lp-profile-notifications__bulk',
		elBulkRead: '.lp-profile-notifications__bulk-read',
		elBulkDelete: '.lp-profile-notifications__bulk-delete',
		elTableBody: '.lp-profile-notifications__table tbody',
		elTarget: '.lp-target[data-send]',
		elItem: `.${ CLASS_ITEM }`,
		elItemLink: `.lp-profile-notifications a.${ CLASS_ITEM }__main`,
		elItemMarkRead: `.${ CLASS_ITEM_MARK_READ }`,
		elItemReadToggle: `.lp-profile-notifications .${ CLASS_ITEM_MARK_READ }, .lp-profile-notifications .${ CLASS_ITEM }__mark-unread`,
		elItemDelete: `.lp-profile-notifications .${ CLASS_ITEM }__delete`,
		// Controls are <a href="#"> (so themes do not restyle them as buttons): never follow them.
		elControlNoLink: '.lp-profile-notifications a[href="#"]',
		elControlRole: '.lp-profile-notifications a[role="button"]',
		elError: '.lp-notifications__error',
	};

	init() {
		const { selectors } = ProfileNotifications;
		if ( ! document.querySelector( selectors.elWrap ) ) {
			return;
		}

		this.events();
	}

	events() {
		const { selectors } = ProfileNotifications;
		// Capture phase + stopPropagation: with the bell script on the page too, its own handlers (same
		// buttons) must not run a second time for a row of this table.
		lpUtils.eventHandlers(
			'click',
			[
				{ selector: selectors.elItemLink, callBack: this.onItemLinkClick.bind( this ) },
				{ selector: selectors.elItemReadToggle, callBack: this.clickReadToggle.bind( this ) },
				{ selector: selectors.elItemDelete, callBack: this.clickDelete.bind( this ) },
				{ selector: selectors.elControlNoLink, callBack: this.preventControlLink.bind( this ) },
			],
			true
		);
		lpUtils.eventHandlers( 'auxclick', [ { selector: selectors.elItemLink, callBack: this.onItemAuxClick.bind( this ) } ], true );
		document.addEventListener( 'keydown', ( e ) => this.onKeydown( e ), true );
		lpUtils.eventHandlers( 'change', [ { selector: selectors.elCheckbox, callBack: this.onRowCheck.bind( this ) } ] );
		lpUtils.eventHandlers( 'submit', [ { selector: selectors.elFilter, callBack: this.onFilterSubmit.bind( this ) } ] );
		lpUtils.eventHandlers( 'click', [
			{ selector: selectors.elReset, callBack: this.onFilterReset.bind( this ) },
			{ selector: `${ selectors.elBulkRead }, ${ selectors.elBulkDelete }`, callBack: this.clickBulk.bind( this ) },
		] );
	}

	// ---------------------------------------------------------------------
	// Row actions
	// ---------------------------------------------------------------------

	preventControlLink( args ) {
		args.e.preventDefault();
		args.e.stopPropagation();
	}

	/**
	 * Space activates <a role="button"> controls like a button (Enter already clicks a link).
	 *
	 * @param {KeyboardEvent} e
	 */
	onKeydown( e ) {
		if ( ' ' !== e.key ) {
			return;
		}
		const control = e.target.closest?.( ProfileNotifications.selectors.elControlRole );
		if ( control ) {
			e.preventDefault();
			e.stopPropagation();
			control.click();
		}
	}

	clickReadToggle( args ) {
		args.e.stopPropagation();
		const { selectors } = ProfileNotifications;
		const btn = args.target.closest( selectors.elItemReadToggle );
		const item = btn.closest( selectors.elItem );
		if ( item ) {
			this.setReadState( item, btn.classList.contains( CLASS_ITEM_MARK_READ ), btn );
		}
	}

	clickDelete( args ) {
		args.e.stopPropagation();
		const { selectors } = ProfileNotifications;
		const btn = args.target.closest( selectors.elItemDelete );
		const item = btn.closest( selectors.elItem );
		if ( item ) {
			this.deleteItem( item, btn );
		}
	}

	onItemAuxClick( args ) {
		// Middle click opens a new tab without a click event.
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
		const { selectors } = ProfileNotifications;
		e.stopPropagation();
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

	// Overridable in tests.
	navigate( url ) {
		window.location.assign( url );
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
			( copies ) => copies.forEach( ( el ) => el.classList.toggle( CLASS_ITEM_UNREAD, ! read ) ),
			onDone
		);
	}

	/**
	 * Delete one notification: removed everywhere once the server confirms, then the table is refetched.
	 *
	 * @param {Element}      item
	 * @param {Element|null} btn  clicked button, shows loading
	 */
	deleteItem( item, btn = null ) {
		this.runItemAction( item, btn, ACTION_DELETE, ( copies ) => {
			copies.forEach( ( el ) => el.remove() );
			window.lpNotifications?.invalidateLists( true );
			this.refillTable();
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
		const notificationId = toInt( item.dataset.notificationId );
		if ( ! notificationId || item.dataset.pending ) {
			return;
		}

		const setPending = ( pending ) =>
			itemsFor( notificationId ).forEach( ( el ) => el.toggleAttribute( 'data-pending', pending ) );

		setPending( true );
		lpUtils.lpSetLoadingEl( btn, 1 );
		window.lpAJAXG.fetchAJAX(
			{ action, notification_id: notificationId },
			{
				success: ( response ) => {
					if ( 'success' === response.status && response.data ) {
						onSuccess( itemsFor( notificationId ) );
						// The bell (if any) shows the same counts.
						window.lpNotifications?.setCounts( response.data );
					} else {
						this.showError( item, response.message );
					}
				},
				completed: () => {
					setPending( false );
					lpUtils.lpSetLoadingEl( btn, 0 );
					onDone?.();
				},
			}
		);
	}

	/**
	 * Refetch so the count, the pages and the rows below stay right.
	 */
	refillTable() {
		const { selectors } = ProfileNotifications;
		const body = document.querySelector( selectors.elTableBody );
		// Bulk delete: refetch once, after the last request.
		if ( ! body || body.querySelector( '[data-pending]' ) ) {
			return;
		}

		const el = body.closest( selectors.elWrap );
		const elTarget = el.querySelector( selectors.elTarget );
		// Same page, except when it was emptied.
		const paged = body.children.length ? window.lpAJAXG.getDataSetCurrent( elTarget ).args.paged : 1;
		this.loadTable( el, { paged } );
	}

	/**
	 * Show an error in the instance of $node ( the server message when there is one ).
	 *
	 * @param {Element|null} node
	 * @param {string}       message
	 */
	showError( node, message = '' ) {
		const errorEl = node?.closest( ProfileNotifications.selectors.elWrap )?.querySelector( ProfileNotifications.selectors.elError );
		if ( ! errorEl ) {
			return;
		}
		if ( message ) {
			errorEl.textContent = message;
		}
		lpUtils.lpShowHideEl( errorEl, 1 );
	}

	onFilterSubmit( args ) {
		const { selectors } = ProfileNotifications;
		args.e.preventDefault();
		const form = args.target.closest( selectors.elFilter );
		this.loadTable( form.closest( selectors.elWrap ), this.getFilters( form ), form.querySelector( selectors.elSubmit ) );
	}

	/**
	 * noti_* fields of the filter form, plus the course text field (no name).
	 *
	 * @param {Element} form
	 * @return {Object}
	 */
	getFilters( form ) {
		const filters = {};
		form.querySelectorAll( '[name^="noti_"]' ).forEach( ( field ) => ( filters[ field.name ] = field.value ) );
		const elCourse = form.querySelector( ProfileNotifications.selectors.elCourse );
		if ( elCourse ) {
			filters.noti_course = elCourse.value.trim();
		}
		return filters;
	}

	onFilterReset( args ) {
		const { selectors } = ProfileNotifications;
		args.e.preventDefault();
		const btn = args.target.closest( selectors.elReset );
		const wrap = btn.closest( selectors.elWrap );
		const form = wrap.querySelector( selectors.elFilter );
		lpUtils.resetForm( form );
		// resetForm picks the first option (10 per page), the default of the server is 0 = its own default.
		this.loadTable( wrap, { ...this.getFilters( form ), noti_per_page: 0 }, btn );
	}

	/**
	 * Refetch the table, from page 1 unless `filters.paged` says otherwise. The args are stored on .lp-target, so
	 * the pagination of loadAJAX.js keeps the filter.
	 *
	 * @param {Element}      el      profile instance
	 * @param {Object}       filters noti_* args to change
	 * @param {Element|null} btn     clicked button, shows loading
	 */
	loadTable( el, filters = {}, btn = null ) {
		const { selectors } = ProfileNotifications;
		const elTarget = el?.querySelector( selectors.elTarget );
		if ( ! elTarget || elTarget.dataset.loading ) {
			return;
		}

		const dataSend = window.lpAJAXG.getDataSetCurrent( elTarget );
		dataSend.args = { ...dataSend.args, paged: 1, ...filters };
		window.lpAJAXG.setDataSetCurrent( elTarget, dataSend );

		elTarget.dataset.loading = '1';
		lpUtils.lpSetLoadingEl( btn, 1 );
		window.lpAJAXG.showHideLoading( elTarget, 1 );

		window.lpAJAXG.fetchAJAX(
			{ ...dataSend, action: 'load_content_via_ajax' },
			{
				success: ( { status, message, data } ) => {
					if ( 'success' !== status ) {
						this.showError( el, message );
						return;
					}
					elTarget.innerHTML = data.content || '';
					lpUtils.lpShowHideEl( el.querySelector( selectors.elError ), 0 );
				},
				error: () => this.showError( el ),
				completed: () => {
					delete elTarget.dataset.loading;
					lpUtils.lpSetLoadingEl( btn, 0 );
					window.lpAJAXG.showHideLoading( elTarget, 0 );
				},
			}
		);
	}

	// "Select all", and the bulk buttons show while rows are checked.
	onRowCheck( args ) {
		const { selectors } = ProfileNotifications;
		const el = args.target.closest( selectors.elWrap );
		const boxes = el.querySelectorAll( selectors.elCheck );
		if ( args.target.classList.contains( selectors.elCheckAll ) ) {
			boxes.forEach( ( box ) => ( box.checked = args.target.checked ) );
		}
		el.querySelector( selectors.elBulk ).hidden = ! [ ...boxes ].some( ( box ) => box.checked );
	}

	// shortcut: one request per checked row (max 50), add a batch action if that gets slow.
	clickBulk( args ) {
		const { selectors } = ProfileNotifications;
		const el = args.target.closest( selectors.elWrap );
		const items = [ ...el.querySelectorAll( `${ selectors.elCheck }:checked` ) ].map( ( box ) =>
			box.closest( selectors.elItem )
		);
		if ( args.target.closest( selectors.elBulkDelete ) ) {
			this.confirmDelete( el, () => items.forEach( ( item ) => this.deleteItem( item ) ) );
		} else {
			items.forEach( ( item ) => this.setReadState( item, true ) );
		}
	}

	/**
	 * Ask before a bulk delete. Texts come from the data attributes of the wrapper.
	 *
	 * @param {Element}  el        profile instance
	 * @param {Function} onConfirm runs only when confirmed
	 */
	confirmDelete( el, onConfirm ) {
		SweetAlert.fire( {
			title: el.dataset.confirmTitle,
			icon: 'warning',
			showCancelButton: true,
			confirmButtonText: el.dataset.confirmYes,
			cancelButtonText: el.dataset.confirmCancel,
			confirmButtonColor: 'var(--lp-primary-color, #ffb606)',
		} ).then( ( result ) => {
			if ( result.isConfirmed ) {
				onConfirm();
			}
		} );
	}
}

new ProfileNotifications().init();
