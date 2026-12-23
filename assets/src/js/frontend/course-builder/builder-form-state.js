/**
 * Course Builder - warn before leaving the page with unsaved changes.
 *
 * Only the edited field is compared with its saved value, so undoing an edit clears the warning.
 *
 * @since 4.3.0
 * @version 1.1.0
 */

import { debounce } from 'lpAssetsJsPath/utils.js';

const TRACKED =
	'.cb-section__course-edit, .cb-section__quiz-edit, .lp-cb-tab-content, .lp-form-setting-course, .lp-form-setting-quiz';
// These areas save on their own via AJAX.
const IGNORED =
	'#lp-course-edit-curriculum, .lp-form-setting-question, .lp-form-setting-lesson, .lp-quiz-questions-list, .lp-edit-quiz-wrap';
const SAVE_BUTTONS = '.cb-btn-update, .lp-cb-save-btn, .cb-btn-main-action';

/**
 * @param {HTMLElement|Object} field Form field or TinyMCE editor.
 * @return {string|boolean} Current value.
 */
const getValue = ( field ) => {
	if ( field.getContent ) {
		return field.getContent();
	}
	if ( [ 'checkbox', 'radio' ].includes( field.type ) ) {
		return field.checked;
	}
	if ( field.type === 'select-multiple' ) {
		return Array.from( field.selectedOptions, ( option ) => option.value ).sort().join();
	}
	return field.value;
};

// Checking a radio also unchecks the others of its group, without an event on them.
const getGroup = ( field ) =>
	field.type === 'radio' && field.name
		? [ ...document.getElementsByName( field.name ) ]
		: [ field ];

const getEditors = () => window.tinymce?.get().filter( ( editor ) => editor.initialized ) || [];

class BuilderFormState {
	constructor() {
		this.changed = new Set();
		// Editors typed in but not compared yet, reading their content is slow on long texts.
		this.pendingEditors = new Set();
		this.saveValues();

		const onEdit = ( { target } ) => {
			if ( target.closest?.( TRACKED ) && ! target.closest( IGNORED ) ) {
				this.check( target );
			}
		};
		document.addEventListener( 'input', onEdit );
		document.addEventListener( 'change', onEdit );
		// Fields added after page load get their saved value when first focused.
		document.addEventListener( 'focusin', ( { target } ) =>
			getGroup( target ).forEach( ( field ) => this.remember( field ) )
		);
		document.addEventListener( 'lp-course-builder-saved', () => this.saveValues() );

		window.addEventListener( 'beforeunload', ( e ) => {
			this.checkPendingEditors();
			if ( this.changed.size ) {
				e.preventDefault();
				e.returnValue = '';
			}
		} );

		// TinyMCE can be loaded after this script.
		if ( document.readyState === 'complete' ) {
			this.watchEditors();
		} else {
			window.addEventListener( 'load', () => this.watchEditors() );
		}
	}

	watchEditors() {
		const checkLater = debounce( () => this.checkPendingEditors(), 300 );
		const watch = ( editor ) => {
			if ( editor.initialized ) {
				this.remember( editor );
			} else {
				editor.on( 'init', () => this.remember( editor ) );
			}
			editor.on( 'change keyup', () => {
				this.pendingEditors.add( editor );
				checkLater();
			} );
		};

		window.tinymce?.get().forEach( watch );
		window.tinymce?.on( 'AddEditor', ( { editor } ) => watch( editor ) );
	}

	checkPendingEditors() {
		this.pendingEditors.forEach( ( editor ) => this.check( editor ) );
		this.pendingEditors.clear();
	}

	remember( field ) {
		if ( ! this.saved.has( field ) ) {
			this.saved.set( field, getValue( field ) );
		}
	}

	/**
	 * Take all current values as the saved ones.
	 */
	saveValues() {
		this.saved = new WeakMap();
		this.changed.clear();
		this.pendingEditors.clear();
		document.querySelectorAll( TRACKED ).forEach( ( area ) =>
			area
				.querySelectorAll( 'input, textarea, select' )
				.forEach( ( field ) => this.remember( field ) )
		);
		getEditors().forEach( ( editor ) => this.remember( editor ) );
		this.updateSaveButtons();
	}

	/**
	 * Compare a field with its saved value. Call it after setting a value from JS, which fires no event.
	 *
	 * @param {HTMLElement|Object} field Form field or TinyMCE editor.
	 */
	check( field ) {
		getGroup( field ).forEach( ( item ) => {
			if ( this.saved.has( item ) && this.saved.get( item ) === getValue( item ) ) {
				this.changed.delete( item );
			} else {
				this.changed.add( item );
			}
		} );
		this.updateSaveButtons();
	}

	/**
	 * Block editing while a save request runs, else those edits would be taken as saved.
	 *
	 * @param {boolean} isSaving
	 */
	lock( isSaving ) {
		document.querySelectorAll( '.lp-cb-tab-content' ).forEach( ( el ) => ( el.inert = isSaving ) );
	}

	updateSaveButtons() {
		document
			.querySelectorAll( SAVE_BUTTONS )
			.forEach( ( btn ) => btn.classList.toggle( 'has-changes', this.changed.size > 0 ) );
	}
}

let instance = null;

export const getFormState = () => ( instance ??= new BuilderFormState() );
