/**
 * LearnPress > Settings > Notifications: switches and the manual cleanup buttons.
 */
import SweetAlert from 'sweetalert2';
import * as lpUtils from '../utils.js';
import { show as showToast } from '../lpToastify.js';

const ACTION_CLEANUP = 'notification_cleanup';

export class SettingsNotifications {
	static selectors = {
		elWrap: '.lp-settings-notifications',
		elCleanup: '.lp-settings-noti-cleanup',
		elButtons: '.lp-settings-noti-row__buttons',
	};

	init() {
		const { selectors } = SettingsNotifications;
		if ( ! document.querySelector( selectors.elWrap ) ) {
			return;
		}

		lpUtils.toggleEnable();
		lpUtils.eventHandlers( 'click', [
			{ selector: selectors.elCleanup, class: this, callBack: this.confirmCleanup.name },
		] );
	}

	confirmCleanup( { target } ) {
		const { selectors } = SettingsNotifications;
		const btn = target.closest( selectors.elCleanup );
		const elButtons = btn.closest( selectors.elButtons );

		SweetAlert.fire( {
			title: btn.dataset.confirm,
			text: elButtons.dataset.warning,
			icon: 'warning',
			showCancelButton: true,
			focusCancel: true,
			confirmButtonText: elButtons.dataset.yes,
			cancelButtonText: elButtons.dataset.cancel,
		} ).then( ( result ) => {
			if ( result.isConfirmed ) {
				this.cleanup( btn, elButtons );
			}
		} );
	}

	/**
	 * The server deletes a limited number of rows per request: repeat until none are left.
	 *
	 * @param {HTMLElement} btn       clicked button
	 * @param {HTMLElement} elButtons wrapper of both buttons
	 */
	async cleanup( btn, elButtons ) {
		const buttons = elButtons.querySelectorAll( 'button' );
		buttons.forEach( ( el ) => ( el.disabled = true ) );
		lpUtils.lpSetLoadingEl( btn, 1 );

		try {
			let response;
			do {
				response = await this.request( btn.dataset.mode );
				if ( response?.status !== 'success' ) {
					throw new Error( response?.message || elButtons.dataset.error );
				}
			} while ( response.data.has_more );

			showToast( response.message, 'success' );
		} catch ( error ) {
			showToast( error?.message || elButtons.dataset.error, 'error' );
		} finally {
			lpUtils.lpSetLoadingEl( btn, 0 );
			buttons.forEach( ( el ) => ( el.disabled = false ) );
		}
	}

	request( mode ) {
		return new Promise( ( resolve, reject ) => {
			window.lpAJAXG.fetchAJAX(
				{ action: ACTION_CLEANUP, mode },
				{ success: resolve, error: reject }
			);
		} );
	}
}

new SettingsNotifications().init();
