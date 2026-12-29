/**
 * Mini Apps screen of administrators, in wp-admin and the Course Builder.
 *
 * The hash of the URL is the open tab, and the open app: #create, #my, #my/12, #published/12, #settings.
 * The code of an app is only run by ../frontend/mini-app-run.js, never here.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
import * as lpUtils from 'lpAssetsJsPath/utils.js';
import * as lpToastify from 'lpAssetsJsPath/lpToastify.js';
import SweetAlert from 'sweetalert2';

const MAX_IMAGES = 4;
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
const IMAGE_TYPES = [ 'image/jpeg', 'image/png', 'image/webp' ];
const MIN_DETAIL_HEIGHT = 360;

const createEl = ( tag, className = '', text = '' ) => {
	const el = document.createElement( tag );
	el.className = className;
	el.textContent = text;
	return el;
};

export class MiniApps {
	static selectors = {
		elWrap: '.lp-mini-apps[data-nonce]', // Viewers have the same class without it.
		elTab: '.lp-mini-apps__tab',
		elPanel: '.lp-mini-apps__panel',
		elTarget: '.lp-target',
		elFilter: '.lp-mini-apps__filter',
		elFilterReset: '.lp-mini-apps__filter .lp-btn-reset',
		elSettings: '.lp-mini-apps__settings',
		elChat: '.lp-mini-app-chat',
		elChatImages: '.lp-mini-app-chat__images',
		elChatUpload: '.lp-mini-app-chat__upload',
		elChatFile: '.lp-mini-app-chat input[type="file"]',
		elChatVoice: '.lp-mini-app-chat__voice',
		elChatStatus: '.lp-mini-app-chat__status',
		elChatError: '.lp-mini-app-chat__error',
		elSuggestion: '.lp-mini-app-suggestion',
		elApp: '[data-app-id]',
		elDetail: '.lp-mini-app-detail',
		elDetailForm: '.lp-mini-app-detail__form',
		elMessages: '.lp-mini-app-detail__messages',
		elCreateMessages: '.lp-mini-app-create__messages',
		elPreview: '.lp-mini-app-detail__preview',
		elState: '.lp-mini-app-detail__state',
		elMenu: '.lp-mini-app-detail__menu[open]',
		elAccess: '.lp-mini-app-detail__access',
		elAccessLabel: '.lp-mini-app-detail__access-label',
		elPublish: '.lp-mini-app-publish',
		elUnpublish: '.lp-mini-app-unpublish',
		elRevert: '.lp-mini-app-revert',
		elDelete: '.lp-mini-app-delete',
	};

	constructor() {
		// Chat form => [ { file, id } ], uploaded when the prompt is sent.
		this.images = new WeakMap();
		this.recognition = null;
	}

	init() {
		this.elWrap = document.querySelector( MiniApps.selectors.elWrap );
		if ( ! this.elWrap ) {
			return;
		}

		this.i18n = JSON.parse( this.elWrap.dataset.i18n );
		this.SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
		this.elWrap.classList.toggle( 'has-voice', !! this.SpeechRecognition );
		this.events();
		this.openTab();
	}

	events() {
		const { selectors } = MiniApps;
		const on = ( selector, callBack ) => ( { selector, callBack: ( args ) => callBack.call( this, args.target.closest( selector ), args.e ) } );

		lpUtils.toggleEnable();
		lpUtils.fullScreenView();
		window.addEventListener( 'hashchange', ( { oldURL, newURL } ) => this.changeTab( oldURL, newURL ) );
		window.addEventListener( 'beforeunload', ( e ) => {
			if ( this.elWrap.querySelector( '.is-generating' ) ) {
				e.preventDefault();
				e.returnValue = true; // Older browsers.
			}
		} );
		window.addEventListener( 'resize', () => this.fitDetail() );
		// A menu does not close by itself.
		document.addEventListener( 'click', ( e ) => {
			const { target } = e;
			const elMenu = this.elWrap.querySelector( selectors.elMenu );
			if ( elMenu && ! target.closest( `${ selectors.elMenu } summary` ) ) {
				elMenu.open = false;
			}
			// Not closest(): Tom Select already removed the item that was clicked.
			const elAccess = this.elWrap.querySelector( `${ selectors.elAccess }[open]` );
			if ( elAccess && ! e.composedPath().includes( elAccess ) && ! target.closest( selectors.elAccessLabel ) ) {
				elAccess.open = false;
			}
		} );
		lpUtils.eventHandlers( 'click', [
			on( selectors.elFilterReset, this.resetFilter ),
			on( selectors.elSuggestion, this.useSuggestion ),
			on( selectors.elChatUpload, ( btn ) => btn.closest( selectors.elChat ).querySelector( 'input[type="file"]' ).click() ),
			on( selectors.elChatVoice, this.toggleVoice ),
			on( selectors.elAccessLabel, this.toggleAccess ),
			on( selectors.elPublish, this.publish ),
			on( selectors.elUnpublish, this.unpublish ),
			on( selectors.elRevert, this.revert ),
			on( selectors.elDelete, this.delete ),
		] );
		lpUtils.eventHandlers( 'change', [
			on( selectors.elChatFile, this.addImages ),
			on( selectors.elDetailForm, this.showSave ),
		] );
		lpUtils.eventHandlers( 'input', [ on( selectors.elDetailForm, this.showSave ) ] );
		lpUtils.eventHandlers( 'keydown', [ on( `${ selectors.elChat } textarea`, this.sendOnEnter ) ] );
		lpUtils.eventHandlers( 'submit', [
			on( selectors.elFilter, this.filter ),
			on( selectors.elChat, this.sendChat ),
			on( selectors.elDetailForm, this.clickSave ),
			on( selectors.elSettings, this.saveSettings ),
		] );
	}

	// ---------------------------------------------------------------------
	// Requests
	// ---------------------------------------------------------------------

	/**
	 * @param {string} action
	 * @param {Object} params
	 * @return {Promise<Object>} the response, rejected with a message to show
	 */
	request( action, params = {} ) {
		return this.toPromise( ( callBack ) =>
			window.lpAJAXG.fetchAJAX( { ...params, action, lp_action_nonce: this.elWrap.dataset.nonce }, callBack )
		);
	}

	// fetchAJAX only sends JSON.
	uploadImage( file ) {
		const body = new FormData();
		body.append( 'nonce', lpData.nonce );
		body.append( 'lp-load-ajax', 'mini_app_upload_image' );
		body.append( 'data', JSON.stringify( { lp_action_nonce: this.elWrap.dataset.nonce } ) );
		body.append( 'image', file );

		return this.toPromise( ( callBack ) =>
			lpUtils.lpFetchAPI( lpData.lpAjaxUrl, { method: 'POST', headers: { 'X-WP-Nonce': lpData.nonce }, body }, callBack )
		);
	}

	toPromise( send ) {
		return new Promise( ( resolve, reject ) => {
			send( {
				success: ( response ) =>
					'success' === response.status ? resolve( response ) : reject( new Error( response.message || this.i18n.error ) ),
				error: () => reject( new Error( this.i18n.error ) ),
			} );
		} );
	}

	/**
	 * Run one action of a button at a time, and show its error.
	 *
	 * @param {Element}  btn
	 * @param {Function} action async
	 */
	async run( btn, action ) {
		// The menu closes: show it on the button that opens the menu.
		btn = btn.closest( 'details' )?.querySelector( 'summary' ) || btn;
		if ( btn.classList.contains( lpUtils.lpClassName.loading ) ) {
			return;
		}

		lpUtils.lpSetLoadingEl( btn, 1 );
		try {
			await action();
		} catch ( error ) {
			lpToastify.show( error.message, 'error' );
		} finally {
			lpUtils.lpSetLoadingEl( btn, 0 );
		}
	}

	// ---------------------------------------------------------------------
	// Tabs and lists
	// ---------------------------------------------------------------------

	async changeTab( oldURL, newURL ) {
		// The Back button also works in full screen.
		this.elWrap.querySelector( `.${ lpUtils.lpClassName.elBtnFullScreenClose }` )?.click();
		// The Create tab keeps its chat when it is closed, the detail does not.
		if ( this.elWrap.querySelector( `${ MiniApps.selectors.elDetail } .is-generating` ) ) {
			window.history.replaceState( null, '', oldURL );
			const { isConfirmed } = await SweetAlert.fire( {
				title: this.i18n.leaveTitle,
				text: this.i18n.leaveText,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: this.i18n.leave,
				cancelButtonText: this.i18n.stay,
			} );
			if ( ! isConfirmed ) {
				return;
			}
			window.history.replaceState( null, '', newURL );
		}
		this.openTab();
	}

	openTab() {
		const { selectors } = MiniApps;
		const tabs = [ ...this.elWrap.querySelectorAll( selectors.elTab ) ];
		const [ name, appId ] = window.location.hash.slice( 1 ).split( '/' );
		const tab = ( tabs.find( ( el ) => el.dataset.tab === name ) || tabs[ 0 ] ).dataset.tab;

		this.recognition?.stop();
		tabs.forEach( ( el ) => {
			const active = el.dataset.tab === tab;
			el.classList.toggle( 'active', active );
			el.toggleAttribute( 'aria-current', active );
		} );
		this.elWrap.querySelectorAll( selectors.elPanel ).forEach( ( el ) => {
			const active = el.dataset.tab === tab;
			lpUtils.lpShowHideEl( el, active ? 1 : 0 );
			const elTarget = el.querySelector( selectors.elTarget );
			if ( elTarget && active ) {
				this.load( elTarget, { app_id: parseInt( appId, 10 ) || 0 } );
			} else if ( elTarget ) {
				// Stop the app of a closed tab.
				elTarget.replaceChildren();
			}
		} );
	}

	/**
	 * @param {Element} elTarget
	 * @param {Object}  args     to change, also kept for the pagination of loadAJAX.js
	 * @return {Promise<void>} always resolved
	 */
	async load( elTarget, args = {} ) {
		const dataSend = window.lpAJAXG.getDataSetCurrent( elTarget );
		Object.assign( dataSend.args, args );
		window.lpAJAXG.setDataSetCurrent( elTarget, dataSend );

		const key = elTarget.dataset.send;
		window.lpAJAXG.showHideLoading( elTarget, 1 );
		let error = '';
		let content = '';
		try {
			const response = await this.toPromise( ( callBack ) =>
				window.lpAJAXG.fetchAJAX( { ...dataSend, action: 'load_content_via_ajax' }, callBack )
			);
			content = response.data.content;
		} catch ( e ) {
			error = e.message;
		}

		// Another tab, app or page was opened meanwhile.
		if ( key !== elTarget.dataset.send || elTarget.closest( '.lp-hidden' ) ) {
			return;
		}
		window.lpAJAXG.showHideLoading( elTarget, 0 );
		if ( error ) {
			elTarget.replaceChildren( createEl( 'div', 'learn-press-message error', error ) );
			return;
		}

		elTarget.innerHTML = content;
		const elForm = elTarget.querySelector( MiniApps.selectors.elDetailForm );
		if ( elForm ) {
			this.savedSettings = this.getSettings( elForm );
		}
		window.lpFindTomSelect?.();
		this.fitDetail();
		this.scrollMessages();
	}

	filter( form, e ) {
		e.preventDefault();
		const { title, status } = form.elements;
		this.run( form.querySelector( '[type="submit"]' ), () =>
			this.load( form.closest( MiniApps.selectors.elTarget ), { title: title.value.trim(), status: status?.value || '', paged: 1 } )
		);
	}

	resetFilter( btn ) {
		this.run( btn, () => this.load( btn.closest( MiniApps.selectors.elTarget ), { title: '', status: '', paged: 1 } ) );
	}

	// ---------------------------------------------------------------------
	// Chat
	// ---------------------------------------------------------------------

	useSuggestion( btn ) {
		const { prompt } = btn.closest( MiniApps.selectors.elPanel ).querySelector( MiniApps.selectors.elChat ).elements;
		prompt.value = btn.dataset.prompt;
		prompt.focus();
	}

	addImages( input ) {
		const form = input.closest( MiniApps.selectors.elChat );
		const images = this.images.get( form ) || [];
		const files = [ ...input.files ];
		const valid = files.filter( ( file ) => IMAGE_TYPES.includes( file.type ) && file.size <= MAX_IMAGE_BYTES );
		const added = valid.slice( 0, MAX_IMAGES - images.length );

		input.value = '';
		this.images.set( form, [ ...images, ...added.map( ( file ) => ( { file, id: 0 } ) ) ] );
		this.showImages( form );
		this.showChatError( form, added.length < files.length ? this.i18n.imageError : '' );
	}

	showImages( form ) {
		const images = this.images.get( form ) || [];
		const els = images.map( ( image ) => {
			const el = createEl( 'span', 'lp-mini-app-chat__image' );
			const img = document.createElement( 'img' );
			img.alt = image.file.name;
			img.src = URL.createObjectURL( image.file );
			img.onload = () => URL.revokeObjectURL( img.src );
			const btn = createEl( 'button', 'lp-button', '×' );
			btn.type = 'button';
			btn.setAttribute( 'aria-label', `${ this.i18n.removeImage }: ${ image.file.name }` );
			btn.onclick = () => {
				this.images.set( form, this.images.get( form ).filter( ( item ) => item !== image ) );
				this.showImages( form );
			};
			el.append( img, btn );
			return el;
		} );
		form.querySelector( MiniApps.selectors.elChatImages ).replaceChildren( ...els );
	}

	toggleVoice( btn ) {
		if ( this.recognition ) {
			this.recognition.stop();
			return;
		}

		const form = btn.closest( MiniApps.selectors.elChat );
		const { prompt } = form.elements;
		const recognition = new this.SpeechRecognition();
		recognition.lang = document.documentElement.lang;
		recognition.continuous = true;
		recognition.onresult = ( { results, resultIndex } ) => {
			for ( let i = resultIndex; i < results.length; i++ ) {
				prompt.value = `${ prompt.value.trimEnd() } ${ results[ i ][ 0 ].transcript.trim() }`.trimStart();
			}
		};
		recognition.onerror = ( { error } ) => {
			if ( ! [ 'no-speech', 'aborted' ].includes( error ) ) {
				this.showChatError( form, this.i18n.voiceError );
			}
		};
		recognition.onend = () => {
			this.recognition = null;
			btn.setAttribute( 'aria-pressed', 'false' );
		};

		this.recognition = recognition;
		btn.setAttribute( 'aria-pressed', 'true' );
		recognition.start();
	}

	showChatError( form, message ) {
		const el = form.querySelector( MiniApps.selectors.elChatError );
		el.textContent = message;
		lpUtils.lpShowHideEl( el, message ? 1 : 0 );
	}

	sendOnEnter( { form }, e ) {
		// Enter also ends a word of an input method (Vietnamese, Japanese...).
		if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
			e.preventDefault();
			form.requestSubmit();
		}
	}

	async sendChat( form, e ) {
		e.preventDefault();
		const text = form.elements.prompt.value.trim();
		if ( ! text || form.inert ) {
			return;
		}

		const elStatus = form.querySelector( MiniApps.selectors.elChatStatus );
		const btnSubmit = form.querySelector( '[type="submit"]' );
		const images = this.images.get( form ) || [];
		const elDetail = form.closest( MiniApps.selectors.elDetail );
		// Not stop(): it can still add words to the empty prompt.
		this.recognition?.abort();
		this.showChatError( form, '' );
		elStatus.textContent = this.i18n.generating;
		form.inert = true;
		form.classList.add( 'is-generating' );
		lpUtils.lpSetLoadingEl( btnSubmit, 1 );
		const elsSent = this.showSent( form, text, images );
		this.setChat( form, '', [] );

		try {
			for ( const image of images ) {
				// An image keeps its ID when the prompt is sent again after an error.
				image.id = image.id || ( await this.uploadImage( image.file ) ).data.image_id;
			}

			let { data } = await this.request( 'mini_app_chat', {
				app_id: parseInt( form.dataset.appId, 10 ),
				prompt: text,
				image_ids: images.map( ( { id } ) => id ),
			} );
			if ( data.fix ) {
				elStatus.textContent = this.i18n.fixing;
				( { data } = await this.request( 'mini_app_chat_fix', { fix: data.fix } ) );
			}

			// The Create tab opens the new app, which has the message in its own chat.
			elsSent.slice( elDetail ? 1 : 0 ).forEach( ( el ) => el.remove() );
			this.onAnswer( form, data );
		} catch ( error ) {
			// The server did not keep the message: give it back to send it again.
			elsSent.forEach( ( el ) => el.remove() );
			this.setChat( form, text, images );
			this.showChatError( form, error.message );
		} finally {
			elStatus.textContent = '';
			form.inert = false;
			form.classList.remove( 'is-generating' );
			lpUtils.lpSetLoadingEl( btnSubmit, 0 );
		}
	}

	setChat( form, text, images ) {
		form.elements.prompt.value = text;
		this.images.set( form, images );
		this.showImages( form );
	}

	/**
	 * Show the message right away, and dots while AI works.
	 *
	 * @param {HTMLFormElement} form
	 * @param {string}          text
	 * @param {Object[]}        images
	 * @return {HTMLElement[]} The message and the dots.
	 */
	showSent( form, text, images ) {
		const { selectors } = MiniApps;
		const elUser = createEl( 'div', 'lp-mini-app-message lp-mini-app-message--user', text );
		images.forEach( ( { file } ) => {
			const img = document.createElement( 'img' );
			img.alt = file.name;
			img.src = URL.createObjectURL( file );
			elUser.append( img );
		} );
		const elThinking = createEl( 'div', 'lp-mini-app-message lp-mini-app-message--assistant lp-mini-app-message--thinking' );
		form.closest( selectors.elPanel )
			.querySelector( `${ selectors.elMessages }, ${ selectors.elCreateMessages }` )
			.append( elUser, elThinking );
		elThinking.scrollIntoView( { block: 'nearest' } );
		return [ elUser, elThinking ];
	}

	onAnswer( form, data ) {
		const { selectors } = MiniApps;
		const elDetail = form.closest( selectors.elDetail );
		if ( ! elDetail ) {
			// Do not leave another tab that was opened meanwhile.
			if ( form.closest( '.lp-hidden' ) ) {
				lpToastify.show( data.reply );
			} else {
				window.location.hash = `my/${ data.app_id }`;
			}
			return;
		}

		this.showAnswer( elDetail, data );
	}

	showAnswer( elDetail, data ) {
		const { selectors } = MiniApps;
		const elAnswer = createEl( 'div', 'lp-mini-app-message lp-mini-app-message--assistant', data.reply );
		elDetail.querySelector( selectors.elMessages ).append( elAnswer );
		if ( data.rules.length ) {
			const elRules = createEl( 'div', 'lp-mini-app-message lp-mini-app-message--warning', this.i18n.rules );
			elRules.append( this.createList( data.rules ) );
			elAnswer.after( elRules );
		}
		this.scrollMessages();

		const elApp = createEl( 'div', 'lp-mini-app' );
		elApp.dataset.app = JSON.stringify( { app_id: data.app_id, draft: 1, title: data.title, ui: data.ui } );
		elDetail.querySelector( selectors.elPreview ).replaceChildren( elApp );
		this.showState( elDetail, data );
	}

	createList( items ) {
		const el = document.createElement( 'ul' );
		el.append( ...items.map( ( item ) => createEl( 'li', '', item ) ) );
		return el;
	}

	// ---------------------------------------------------------------------
	// Detail
	// ---------------------------------------------------------------------

	scrollMessages() {
		const el = this.elWrap.querySelector( MiniApps.selectors.elMessages );
		el?.scrollTo( 0, el.scrollHeight );
	}

	/**
	 * Fill the height of the browser without scrolling the page: chat and preview have their own scroll.
	 */
	fitDetail() {
		const el = this.elWrap.querySelector( MiniApps.selectors.elDetail );
		if ( ! el ) {
			return;
		}

		let below = 0;
		for ( let parent = el.parentElement; parent; parent = parent.parentElement ) {
			const { paddingBottom, borderBottomWidth, marginBottom } = window.getComputedStyle( parent );
			below += parseFloat( paddingBottom ) + parseFloat( borderBottomWidth ) + ( parseFloat( marginBottom ) || 0 );
		}
		const above = el.getBoundingClientRect().top + window.scrollY;
		el.style.height = `${ Math.max( window.innerHeight - above - below, MIN_DETAIL_HEIGHT ) }px`;
	}

	showState( elDetail, data ) {
		elDetail.classList.toggle( 'is-published', 'publish' === data.status );
		elDetail.classList.toggle( 'has-changes', data.has_unpublished_changes );
		elDetail.querySelector( MiniApps.selectors.elState ).innerHTML = data.state_html;
		elDetail.querySelector( MiniApps.selectors.elAccessLabel ).textContent = data.access_label;
		elDetail.classList.toggle( 'can-revert', !! data.revert_label );
		elDetail.querySelector( MiniApps.selectors.elPublish ).textContent = data.publish_label;
		elDetail.querySelector( MiniApps.selectors.elRevert ).textContent = data.revert_label;
	}

	toggleAccess( btn ) {
		const elAccess = btn.closest( MiniApps.selectors.elDetail ).querySelector( MiniApps.selectors.elAccess );
		elAccess.open = ! elAccess.open;
	}

	/**
	 * @param {HTMLFormElement} form
	 * @return {Object} title, roles and user_ids in the form
	 */
	getSettings( form ) {
		const { title, roles, user_ids: users } = form.elements;
		const values = ( el ) => [ ...el.selectedOptions ].map( ( option ) => option.value );
		// Users that Tom Select could not load must not be removed.
		const notLoaded = JSON.parse( users.dataset.saved ).filter( ( id ) => ! users.tomSelectInstance?.options[ id ] );

		return {
			title: title.value,
			roles: values( roles ).sort(),
			user_ids: [ ...values( users ), ...notLoaded ].map( Number ).sort( ( a, b ) => a - b ),
		};
	}

	// Save is only shown when there is something to save.
	showSave( form ) {
		form.classList.toggle( 'is-changed', JSON.stringify( this.getSettings( form ) ) !== JSON.stringify( this.savedSettings ) );
	}

	clickSave( form, e ) {
		e.preventDefault();
		// Enter in the title also comes here.
		if ( ! form.classList.contains( 'is-changed' ) ) {
			return;
		}
		this.run( form.querySelector( '[type="submit"]' ), async () => {
			const { message, data } = await this.save( form );
			this.showState( form.closest( MiniApps.selectors.elDetail ), data );
			lpToastify.show( message );
		} );
	}

	async save( form ) {
		const settings = this.getSettings( form );
		const response = await this.request( 'mini_app_save', {
			app_id: parseInt( form.closest( MiniApps.selectors.elDetail ).dataset.appId, 10 ),
			...settings,
		} );
		// Another app was opened meanwhile.
		if ( form.isConnected ) {
			this.savedSettings = settings;
			this.showSave( form );
		}

		return response;
	}

	/**
	 * Ask first, with the problems found in the code, then publish.
	 *
	 * @param {Element} btn
	 */
	publish( btn ) {
		const { selectors } = MiniApps;
		const form = btn.closest( selectors.elDetailForm );
		if ( form && ! form.reportValidity() ) {
			return;
		}

		const appId = parseInt( btn.closest( selectors.elApp ).dataset.appId, 10 );
		this.run( btn, async () => {
			const { rules, publish_label: publishLabel } = ( await this.request( 'mini_app_review', { app_id: appId } ) ).data;
			const { isConfirmed } = await SweetAlert.fire( this.getPublishPopup( rules, publishLabel ) );
			if ( isConfirmed ) {
				// Not before: Cancel must not change who can open the app.
				if ( form ) {
					await this.save( form );
				}
				this.onChanged( btn, await this.request( 'mini_app_publish', { app_id: appId, confirmed: rules.length > 0 } ) );
			}
		} );
	}

	getPublishPopup( rules, publishLabel ) {
		const popup = {
			showCancelButton: true,
			confirmButtonText: publishLabel,
			cancelButtonText: this.i18n.cancel,
		};
		if ( ! rules.length ) {
			return { ...popup, title: this.i18n.publishTitle, text: this.i18n.publishText, icon: 'question' };
		}

		const html = createEl( 'div', 'lp-mini-app-review' );
		html.append( this.createList( rules ) );
		return {
			...popup,
			title: this.i18n.reviewProblem,
			icon: 'warning',
			html,
			input: 'checkbox',
			inputPlaceholder: this.i18n.confirmReview,
			inputValidator: ( checked ) => ( checked ? undefined : this.i18n.confirmReview ),
		};
	}

	unpublish( btn ) {
		const appId = parseInt( btn.closest( MiniApps.selectors.elApp ).dataset.appId, 10 );
		this.run( btn, async () => {
			const { isConfirmed } = await SweetAlert.fire( {
				title: this.i18n.unpublishTitle,
				text: this.i18n.unpublishText,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: this.i18n.unpublish,
				cancelButtonText: this.i18n.cancel,
			} );
			if ( isConfirmed ) {
				this.onChanged( btn, await this.request( 'mini_app_unpublish', { app_id: appId } ) );
			}
		} );
	}

	revert( btn ) {
		const elDetail = btn.closest( MiniApps.selectors.elDetail );
		this.run( btn, async () => {
			const { isConfirmed } = await SweetAlert.fire( {
				title: `${ btn.textContent }?`,
				text: this.i18n.revertText,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: btn.textContent,
				cancelButtonText: this.i18n.cancel,
			} );
			if ( isConfirmed ) {
				const { data } = await this.request( 'mini_app_revert', { app_id: parseInt( elDetail.dataset.appId, 10 ) } );
				this.showAnswer( elDetail, data );
			}
		} );
	}

	delete( btn ) {
		const appId = parseInt( btn.closest( MiniApps.selectors.elApp ).dataset.appId, 10 );
		this.run( btn, async () => {
			const { isConfirmed } = await SweetAlert.fire( {
				title: this.i18n.deleteTitle,
				text: this.i18n.deleteText,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: this.i18n.delete,
				cancelButtonText: this.i18n.cancel,
			} );
			if ( isConfirmed ) {
				this.onChanged( btn, await this.request( 'mini_app_delete', { app_id: appId } ) );
			}
		} );
	}

	onChanged( btn, { message, data } ) {
		const { selectors } = MiniApps;
		lpToastify.show( message );
		const elDetail = btn.closest( selectors.elDetail );
		if ( elDetail && btn.matches( selectors.elDelete ) ) {
			window.location.hash = 'my';
			return;
		}
		if ( elDetail ) {
			this.showState( elDetail, data );
			return;
		}

		// The last app of a page is gone: show the page before.
		const elTarget = btn.closest( selectors.elTarget );
		const { paged } = window.lpAJAXG.getDataSetCurrent( elTarget ).args;
		const isLast = 1 === elTarget.querySelectorAll( `tr${ selectors.elApp }` ).length;
		this.load( elTarget, { paged: isLast ? Math.max( 1, paged - 1 ) : paged } );
	}

	saveSettings( form, e ) {
		e.preventDefault();
		const { enable, provider } = form.elements;
		this.run( form.querySelector( '[type="submit"]' ), async () => {
			const { message } = await this.request( 'mini_app_save_settings', {
				enable: enable.checked ? 'yes' : 'no',
				provider: provider?.value || '',
			} );
			lpToastify.show( message );
			// The other tabs only exist when the feature is on.
			if ( enable.checked !== !! this.elWrap.querySelector( `${ MiniApps.selectors.elTab }[data-tab="create"]` ) ) {
				window.location.reload();
			}
		} );
	}
}

new MiniApps().init();
