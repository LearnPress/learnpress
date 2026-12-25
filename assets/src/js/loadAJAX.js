/**
 * Load all you need via AJAX
 *
 * @since 4.2.5.7
 * @version 1.1.4
 */

import * as lpUtils from 'lpAssetsJsPath/utils.js';

// Handle general parameter in the Frontend and Backend
let lpSettings = {};
if ( 'undefined' !== typeof lpDataAdmin ) {
	lpSettings = lpDataAdmin;
} else if ( 'undefined' !== typeof lpData ) {
	lpSettings = lpData;
}
// End Handle general parameter in the Frontend and Backend

// Refresh nonce for case HTML is cached (nonce on page is expired or belongs to another session).
let promiseRefreshNonce = null;
const lpRefreshNonce = () => {
	if ( promiseRefreshNonce ) {
		return promiseRefreshNonce;
	}

	if ( ! lpSettings.ajaxUrl ) {
		return Promise.resolve( false );
	}

	const urlNonce = lpUtils.lpAddQueryArgs( lpSettings.ajaxUrl, {
		action: 'rest-nonce',
	} );

	promiseRefreshNonce = fetch( urlNonce, { credentials: 'same-origin' } )
		.then( ( res ) => ( res.ok ? res.text() : '' ) )
		.then( ( nonce ) => {
			nonce = nonce.trim();
			// Guest receives "0", so only accept a real nonce.
			if ( ! /^[a-f0-9]{10}$/.test( nonce ) ) {
				return false;
			}

			lpSettings.nonce = nonce;
			return true;
		} )
		.catch( () => false )
		.finally( () => {
			promiseRefreshNonce = null;
		} );

	return promiseRefreshNonce;
};

const lpAJAX = () => {
	const classLPTarget = '.lp-target';
	const urlCurrent = lpUtils.lpGetCurrentURLNoParam();

	return {
		autoLoadAPIs: () => {
			console.log( 'autoLoadAPIs' );
		},
		fetchAPI: ( url, params, callBack ) => {
			const option = { headers: {} };
			if ( 0 !== parseInt( lpSettings.user_id ) ) {
				option.headers[ 'X-WP-Nonce' ] = lpSettings.nonce;
			}

			if ( 'undefined' !== typeof params.args.method_request ) {
				option.method = params.args.method_request;
			} else {
				option.method = 'POST';
			}

			//params.args = { ...params.args, ...lpData.urlParams };

			if ( 'POST' === option.method ) {
				option.body = JSON.stringify( params );
				option.headers[ 'Content-Type' ] = 'application/json';
			} else {
				params.args = JSON.stringify( params.args );
				params.callback = JSON.stringify( params.callback );
				url = lpUtils.lpAddQueryArgs( url, params );
			}

			lpUtils.lpFetchAPI( url, option, callBack );
		},
		fetchAJAX: ( params, callBack ) => {
			let urlAjax = lpSettings.lpAjaxUrl;

			// Set param id_url for identify.
			if (
				params.hasOwnProperty( 'args' ) &&
				params.args.hasOwnProperty( 'id_url' )
			) {
				urlAjax = lpUtils.lpAddQueryArgs( urlAjax, {
					id_url: params.args.id_url,
				} );
			} else if ( params.hasOwnProperty( 'id_url' ) ) {
				urlAjax = lpUtils.lpAddQueryArgs( urlAjax, {
					id_url: params.id_url,
				} );
			}
			// Set param lang here if exits, for detect translate
			if ( lpSettings.urlParams.hasOwnProperty( 'lang' ) ) {
				urlAjax = lpUtils.lpAddQueryArgs( urlAjax, {
					lang: lpSettings.urlParams.lang,
				} );
			}

			const action = params.hasOwnProperty( 'action' )
				? params.action
				: 'load_content_via_ajax';
			const isGet =
				params.hasOwnProperty( 'method_request' ) &&
				'GET' === String( params.method_request ).toUpperCase();

			// Build request each time, because nonce is in URL/FormData and can be refreshed.
			const buildRequest = () => {
				let url = urlAjax;
				let dataSend;

				if ( isGet ) {
					// Don't send method_request back to server; keep URL shorter.
					const paramsForSend = { ...params };
					delete paramsForSend.method_request;

					url = lpUtils.lpAddQueryArgs( url, {
						nonce: lpSettings.nonce,
						'lp-load-ajax': action,
						data: JSON.stringify( paramsForSend ),
					} );

					dataSend = {
						method: 'GET',
						headers: {},
					};
				} else {
					const formData = new FormData();
					formData.append( 'nonce', lpSettings.nonce );
					formData.append( 'lp-load-ajax', action );
					formData.append( 'data', JSON.stringify( params ) );

					dataSend = {
						method: 'POST',
						headers: {},
						body: formData,
					};
				}

				if ( 0 !== parseInt( lpSettings.user_id ) ) {
					dataSend.headers[ 'X-WP-Nonce' ] = lpSettings.nonce;
				}

				return { url, dataSend };
			};

			const request = buildRequest();

			lpUtils.lpFetchAPI( request.url, request.dataSend, {
				...callBack,
				checkResponse: ( response ) => {
					if ( '1' !== response.headers.get( 'X-LP-Nonce-Invalid' ) ) {
						return response;
					}

					// Nonce invalid (HTML cached): get new nonce, retry one time.
					return lpRefreshNonce().then( ( refreshed ) => {
						if ( ! refreshed ) {
							return response;
						}

						const requestRetry = buildRequest();
						return fetch( requestRetry.url, {
							method: 'GET',
							...requestRetry.dataSend,
						} );
					} );
				},
			} );
		},
		getElements: () => {
			// Finds all elements with the class '.lp-load-ajax-element'
			const elements = document.querySelectorAll(
				'.lp-load-ajax-element:not(.loaded)'
			);
			//console.log( 'getElements', elements );
			if ( elements.length ) {
				elements.forEach( ( element ) => {
					//console.log( 'Element handing', element );
					const elTarget = element.querySelector(
						`${ classLPTarget }`
					);
					if ( ! elTarget ) {
						return;
					}

					const dataObj = JSON.parse( elTarget.dataset.send );
					const dataSend = { ...dataObj };
					// Security: markup (ex: post content) must not choose server action, only allow 'load_content_via_ajax'.
					dataSend.action = 'load_content_via_ajax';
					const elLoadingFirst =
						element.querySelector( '.loading-first' );

					const callBack = {
						success: ( response ) => {
							const { status, message, data } = response;

							if ( 'success' === status ) {
								elTarget.innerHTML = data.content;
							} else if ( 'error' === status ) {
								elTarget.innerHTML = message;
							}
						},
						error: ( error ) => {
							console.log( error );
						},
						completed: () => {
							if ( typeof wp !== 'undefined' && wp.hooks ) {
								wp.hooks.doAction(
									'lp-ajax-completed',
									element,
									dataSend
								);
							}

							window.lpAJAXG.getElements();
							//console.log( 'completed' );
							if ( elLoadingFirst ) {
								elLoadingFirst.remove();
							}
						},
					};

					// Call via AJAX
					window.lpAJAXG.fetchAJAX( dataSend, callBack );
					element.classList.add( 'loaded' );
				} );
			}
		},
		clickNumberPage: ( e, target ) => {
			const btnNumber = target.closest( '.page-numbers:not(.disabled)' );
			if ( ! btnNumber ) {
				return;
			}

			// Check btnNumber is tag a
			if ( btnNumber.tagName.toLowerCase() !== 'a' ) {
				return;
			}

			const elLPTarget = btnNumber.closest( `${ classLPTarget }` );
			if ( ! elLPTarget ) {
				return;
			}

			e.preventDefault();

			const dataObj = JSON.parse( elLPTarget.dataset.send );
			const dataSend = { ...dataObj };
			// Security: markup (ex: post content) must not choose server action, only allow 'load_content_via_ajax'.
			dataSend.action = 'load_content_via_ajax';
			if ( ! dataSend.args.hasOwnProperty( 'paged' ) ) {
				dataSend.args.paged = 1;
			}

			if ( btnNumber.classList.contains( 'prev' ) ) {
				dataSend.args.paged--;
			} else if ( btnNumber.classList.contains( 'next' ) ) {
				dataSend.args.paged++;
			} else {
				const pagedNumber = parseInt( btnNumber.textContent );
				if ( isNaN( pagedNumber ) || pagedNumber < 1 ) {
					return;
				}

				dataSend.args.paged = pagedNumber;
			}

			elLPTarget.dataset.send = JSON.stringify( dataSend );

			// Set url params to reload page.
			if (
				! dataSend.args.hasOwnProperty( 'enableUpdateParamsUrl' ) ||
				dataSend.args.enableUpdateParamsUrl
			) {
				lpSettings.urlParams.paged = dataSend.args.paged;
				// Backend: urlParams has only some keys, so keep the current query (ex: page, tab).
				const urlBase = 'undefined' !== typeof lpDataAdmin ? window.location.href : urlCurrent;
				window.history.pushState(
					{},
					'',
					lpUtils.lpAddQueryArgs( urlBase, lpSettings.urlParams )
				);
			}
			// End.

			// Show loading
			window.lpAJAXG.showHideLoading( elLPTarget, 1 );
			// End

			// Scroll to archive element
			if (
				! dataSend.args.hasOwnProperty( 'enableScrollToView' ) ||
				dataSend.args.enableScrollToView
			) {
				const elLPTargetY =
					elLPTarget.getBoundingClientRect().top +
					window.scrollY -
					100;
				window.scrollTo( { top: elLPTargetY } );
			}

			const callBack = {
				success: ( response ) => {
					//console.log( 'response', response );
					const { status, message, data } = response;
					elLPTarget.innerHTML = data.content || '';
				},
				error: ( error ) => {
					console.log( error );
				},
				completed: () => {
					//console.log( 'completed' );
					window.lpAJAXG.showHideLoading( elLPTarget, 0 );
				},
			};

			window.lpAJAXG.fetchAJAX( dataSend, callBack );
		},
		getDataSetCurrent: ( elLPTarget ) => {
			const dataSend = JSON.parse( elLPTarget.dataset.send );
			// Security: markup (ex: post content) must not choose server action.
			delete dataSend.action;

			return dataSend;
		},
		setDataSetCurrent: ( elLPTarget, dataSend ) => {
			return ( elLPTarget.dataset.send = JSON.stringify( dataSend ) );
		},
		showHideLoading: ( elLPTarget, status ) => {
			const elLoading =
				elLPTarget.nextElementSibling?.querySelector(
					'.lp-loading-change'
				);
			if ( elLoading ) {
				lpUtils.lpShowHideEl( elLoading, status );
			}
		},
	};
};

window.lpAJAXG = lpAJAX();
window.lpAJAXG.getElements();

// Events
document.addEventListener( 'click', function( e ) {
	const target = e.target;

	window.lpAJAXG.clickNumberPage( e, target );
} );

// Listen element created
lpUtils.listenElementCreated( ( node ) => {
	if ( node.classList.contains( 'lp-load-ajax-element' ) ) {
		//console.log( 'Element created', node );
		window.lpAJAXG.getElements();
	}
} );

// Listen element ready
lpUtils.lpOnElementReady( '.lp-load-ajax-element', ( element ) => {
	//console.log( 'Element ready', element );
	window.lpAJAXG.getElements();
} );

// Case 2: readystatechange, find all elements with the class '.lp-load-ajax-element' not have class 'loaded'
document.addEventListener( 'readystatechange', ( event ) => {
	//console.log( 'readystatechange' );
	window.lpAJAXG.getElements();
} );

// Case 3: DOMContentLoaded, find all elements with the class '.lp-load-ajax-element' not have class 'loaded'
document.addEventListener( 'DOMContentLoaded', () => {
	//console.log( 'DOMContentLoaded' );
	window.lpAJAXG.getElements();
} );

export default lpAJAX;
