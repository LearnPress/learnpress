/**
 * Profile "Notifications" tab: AJAX filter, bulk actions and bulk delete confirm.
 * Row actions (view, mark read, delete) come from the store of ../notifications.js,
 * loaded first as `window.lpNotifications` (script dependency).
 */
import * as lpUtils from 'lpAssetsJsPath/utils.js';
import SweetAlert from 'sweetalert2';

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
		elItem: '.lp-notification-item',
		elError: '.lp-notifications__error',
	};

	/**
	 * @param {Object} store Notifications instance
	 */
	constructor( store ) {
		this.store = store;
	}

	init() {
		const { selectors } = ProfileNotifications;
		if ( ! document.querySelector( selectors.elWrap ) ) {
			return;
		}

		// Refetch so the count, the pages and the rows below stay right.
		this.store.afterDelete = () => {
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
		};
		this.events();
	}

	events() {
		const { selectors } = ProfileNotifications;
		lpUtils.eventHandlers( 'change', [ { selector: selectors.elCheckbox, callBack: this.onRowCheck.bind( this ) } ] );
		lpUtils.eventHandlers( 'submit', [ { selector: selectors.elFilter, callBack: this.onFilterSubmit.bind( this ) } ] );
		lpUtils.eventHandlers( 'click', [
			{ selector: selectors.elReset, callBack: this.onFilterReset.bind( this ) },
			{ selector: `${ selectors.elBulkRead }, ${ selectors.elBulkDelete }`, callBack: this.clickBulk.bind( this ) },
		] );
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
						this.store.showError( el, message );
						return;
					}
					elTarget.innerHTML = data.content || '';
					lpUtils.lpShowHideEl( el.querySelector( selectors.elError ), 0 );
				},
				error: () => this.store.showError( el ),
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
			this.confirmDelete( el, () => items.forEach( ( item ) => this.store.deleteItem( item ) ) );
		} else {
			items.forEach( ( item ) => this.store.setReadState( item, true ) );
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

if ( window.lpNotifications ) {
	new ProfileNotifications( window.lpNotifications ).init();
}
