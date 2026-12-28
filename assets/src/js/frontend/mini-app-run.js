/**
 * Run Mini Apps: the interface of an app is written by AI, so it is never trusted.
 *
 * - Outer iframe: only LearnPress content. Its CSP stops the inner iframe from navigating away with data.
 * - Inner iframe: content of the app. It can only ask this page for the rows of its own queries.
 * - One script, allowed by its hash: it removes WebRTC (no CSP directive for it works in browsers), then runs the code
 *   of the app. Child documents inherit the CSP, so they cannot run another script to get WebRTC back.
 * - The CSP does not stop <link rel="preconnect|dns-prefetch">, a host name can carry data. So the script also removes
 *   every way to create a <link>, or a child document that has its own DOM functions.
 * Do not remove one iframe or change the CSP without running tests/Frontend/mini-app-sandbox.test.cjs.
 *
 * @since 4.5.3
 * @version 1.0.0
 */
import * as lpUtils from '../utils.js';

const MESSAGE = {
	query: 'lp-mini-app-query',
	result: 'lp-mini-app-result',
	resize: 'lp-mini-app-resize',
	escape: 'lp-mini-app-escape',
};

const MAX_PENDING = 20;
const MAX_HEIGHT = 20000;

// A tag of the HTML parser always starts with these characters. Text of the app keeps them as text.
const BLOCKED_TAGS = /<(?=(?:link|iframe|frame|frameset|object|embed|portal|fencedframe)(?![\w-]))/gi;

/**
 * Run inside the inner iframe before the code of the app, which can change every object it can reach.
 * So built-in functions are taken first, and prototypes used by the checks are frozen.
 *
 * @param {RegExp} blockedTags BLOCKED_TAGS
 */
const blockElements = ( blockedTags ) => {
	const { apply } = Reflect;
	const { defineProperty, freeze, getOwnPropertyDescriptor, getOwnPropertyNames } = Object;
	const blockedName = /(?:^|:)(?:link|iframe|frame|frameset|object|embed|portal|fencedframe)$/i;
	const lock = ( target, name, value ) => defineProperty( target, name, { value, writable: false, configurable: false } );
	const clean = ( html ) => `${ html ?? '' }`.replace( blockedTags, '&lt;' );
	freeze( String.prototype );
	freeze( RegExp.prototype );
	freeze( blockedName );

	// Other parsers, documents, and elements made by a class.
	[ 'DOMParser', 'XSLTProcessor', 'customElements', 'CustomElementRegistry' ].forEach( ( name ) => lock( window, name ) );
	lock( DOMImplementation.prototype, 'createDocument' );
	[ 'write', 'writeln', 'open', 'execCommand' ].forEach( ( name ) => lock( Document.prototype, name ) );

	[ [ 'createElement', 0 ], [ 'createElementNS', 1 ] ].forEach( ( [ method, position ] ) => {
		const create = Document.prototype[ method ];
		lock( Document.prototype, method, function( first, second ) {
			const name = `${ position ? second : first }`;
			if ( blockedName.test( name ) ) {
				throw new Error( `<${ name }> is not allowed in a Mini App.` );
			}
			return apply( create, this, position ? [ first, name ] : [ name ] );
		} );
	} );

	// HTML is changed before it is parsed. New functions of browsers that parse HTML are removed by their name.
	const known = [ 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'getHTML' ];
	[ Element, ShadowRoot, Document, DocumentFragment, HTMLElement, HTMLTemplateElement, Node, Range ].forEach( ( type ) => {
		[ type, type.prototype ].forEach( ( target ) => {
			getOwnPropertyNames( target )
				.filter( ( name ) => /html/i.test( name ) && ! known.includes( name ) )
				.forEach( ( name ) => lock( target, name ) );
		} );
		[ 'innerHTML', 'outerHTML' ].forEach( ( name ) => {
			const property = getOwnPropertyDescriptor( type.prototype, name );
			if ( property ) {
				defineProperty( type.prototype, name, {
					get: property.get,
					set( html ) {
						apply( property.set, this, [ clean( html ) ] );
					},
					configurable: false,
				} );
			}
		} );
	} );
	const { insertAdjacentHTML } = Element.prototype;
	lock( Element.prototype, 'insertAdjacentHTML', function( position, html ) {
		apply( insertAdjacentHTML, this, [ position, clean( html ) ] );
	} );
	const { createContextualFragment } = Range.prototype;
	lock( Range.prototype, 'createContextualFragment', function( html ) {
		return apply( createContextualFragment, this, [ clean( html ) ] );
	} );
};

/**
 * Run inside the inner iframe before the code of the app. It is sent as text, so it cannot use anything of this file.
 *
 * @param {Object}   types         MESSAGE
 * @param {Function} blockElements
 */
const innerRuntime = ( types, blockElements ) => {
	[ 'RTCPeerConnection', 'webkitRTCPeerConnection', 'mozRTCPeerConnection' ].forEach( ( name ) => {
		Object.defineProperty( window, name, { value: undefined, writable: false, configurable: false } );
	} );
	blockElements();

	const page = window.parent.parent;
	const waiting = new Map();
	let sequence = 0;

	window.addEventListener( 'message', ( e ) => {
		if ( e.source !== page || e.data?.type !== types.result || ! waiting.has( e.data.sequence ) ) {
			return;
		}

		const { resolve, reject } = waiting.get( e.data.sequence );
		waiting.delete( e.data.sequence );
		if ( e.data.error ) {
			reject( new Error( e.data.error ) );
		} else {
			resolve( e.data.rows );
		}
	} );

	const lpApp = Object.freeze( {
		query: ( id, filters = {} ) => new Promise( ( resolve, reject ) => {
			sequence++;
			waiting.set( sequence, { resolve, reject } );
			page.postMessage( { type: types.query, sequence, id, filters }, '*' );
		} ),
	} );
	Object.defineProperty( window, 'lpApp', { value: lpApp } );

	// Keys pressed in the app do not reach the page.
	window.addEventListener( 'keydown', ( e ) => {
		if ( e.key === 'Escape' ) {
			page.postMessage( { type: types.escape }, '*' );
		}
	}, true );

	document.addEventListener( 'DOMContentLoaded', () => {
		new ResizeObserver( () => {
			page.postMessage( { type: types.resize, height: document.documentElement.offsetHeight }, '*' );
		} ).observe( document.documentElement );
	} );
};

/**
 * SHA-256 in base64. crypto.subtle is not available on http sites.
 *
 * @param {string} text
 * @return {string} hash
 */
/* eslint-disable no-bitwise */
const sha256 = ( text ) => {
	const rotate = ( value, bits ) => ( value >>> bits ) | ( value << ( 32 - bits ) );
	const fraction = ( value ) => ( ( value - Math.floor( value ) ) * 0x100000000 ) | 0;
	const primes = [];
	for ( let n = 2; primes.length < 64; n++ ) {
		if ( primes.every( ( prime ) => n % prime ) ) {
			primes.push( n );
		}
	}
	const k = primes.map( ( prime ) => fraction( Math.cbrt( prime ) ) );
	const hash = primes.slice( 0, 8 ).map( ( prime ) => fraction( Math.sqrt( prime ) ) );

	const bytes = new TextEncoder().encode( text );
	const data = new DataView( new ArrayBuffer( Math.ceil( ( bytes.length + 9 ) / 64 ) * 64 ) );
	new Uint8Array( data.buffer ).set( bytes );
	data.setUint8( bytes.length, 0x80 );
	data.setUint32( data.byteLength - 8, Math.floor( bytes.length / 0x20000000 ) );
	data.setUint32( data.byteLength - 4, bytes.length << 3 );

	for ( let offset = 0; offset < data.byteLength; offset += 64 ) {
		const w = [];
		let [ a, b, c, d, e, f, g, h ] = hash;
		for ( let i = 0; i < 64; i++ ) {
			if ( i < 16 ) {
				w[ i ] = data.getInt32( offset + ( i * 4 ) );
			} else {
				const s0 = rotate( w[ i - 15 ], 7 ) ^ rotate( w[ i - 15 ], 18 ) ^ ( w[ i - 15 ] >>> 3 );
				const s1 = rotate( w[ i - 2 ], 17 ) ^ rotate( w[ i - 2 ], 19 ) ^ ( w[ i - 2 ] >>> 10 );
				w[ i ] = ( w[ i - 16 ] + s0 + w[ i - 7 ] + s1 ) | 0;
			}
			const t1 = ( h + ( rotate( e, 6 ) ^ rotate( e, 11 ) ^ rotate( e, 25 ) ) + ( ( e & f ) ^ ( ~e & g ) ) + k[ i ] + w[ i ] ) | 0;
			const t2 = ( ( rotate( a, 2 ) ^ rotate( a, 13 ) ^ rotate( a, 22 ) ) + ( ( a & b ) ^ ( a & c ) ^ ( b & c ) ) ) | 0;
			[ h, g, f, e, d, c, b, a ] = [ g, f, e, ( d + t1 ) | 0, c, b, a, ( t1 + t2 ) | 0 ];
		}
		[ a, b, c, d, e, f, g, h ].forEach( ( value, i ) => {
			hash[ i ] = ( hash[ i ] + value ) | 0;
		} );
	}

	return btoa( hash.map( ( value ) => String.fromCharCode( value >>> 24, ( value >>> 16 ) & 255, ( value >>> 8 ) & 255, value & 255 ) ).join( '' ) );
};
/* eslint-enable no-bitwise */

const escapeAttr = ( value ) => value.replace( /&/g, '&amp;' ).replace( /"/g, '&quot;' );

/**
 * Content of the outer iframe, with the inner iframe in it.
 *
 * @param {Object} ui { html, css, js }
 * @return {string} html
 */
export const buildDocument = ( ui ) => {
	const css = String( ui.css || '' ).replace( /<\/style/gi, '<\\/style' );
	// The browser hashes the text after it changes new lines, so change them first.
	// An async function: the code of the app uses "await lpApp.query()" at its top level.
	const script = `(${ innerRuntime.toString() })(${ JSON.stringify( MESSAGE ) },()=>(${ blockElements.toString() })(${ BLOCKED_TAGS }));\n(async()=>{\n${ ui.js || '' }\n})();`
		.replace( /\r\n?/g, '\n' )
		.replace( /<(\/script|script|!--)/gi, '\\x3C$1' );
	const csp = `default-src 'none'; script-src 'sha256-${ sha256( script ) }'; style-src 'unsafe-inline'; ` +
		"img-src data:; base-uri 'none'; form-action 'none'";
	const head = `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${ csp }">` +
		'<meta http-equiv="x-dns-prefetch-control" content="off">';

	const inner = `${ head }<style>body{margin:0;font-family:system-ui,sans-serif}${ css }</style></head>` +
		`<body>${ String( ui.html || '' ).replace( BLOCKED_TAGS, '&lt;' ) }<script>${ script }</script></body></html>`;

	return `${ head }<style>html,body{height:100%;margin:0;overflow:hidden}iframe{display:block;width:100%;height:100%;border:0}</style></head>` +
		`<body><iframe sandbox="allow-scripts" srcdoc="${ escapeAttr( inner ) }"></iframe></body></html>`;
};

export class MiniAppRunner {
	static selectors = {
		elApp: '.lp-mini-app[data-app]',
	};

	constructor() {
		// Outer iframe => { appId, draft, pending }.
		this.apps = new Map();
	}

	init() {
		const { elApp } = MiniAppRunner.selectors;
		const mountIn = ( el ) => el.querySelectorAll( elApp ).forEach( ( elChild ) => this.mount( elChild ) );

		mountIn( document );
		// Apps are also loaded via AJAX.
		lpUtils.listenElementCreated( ( node ) => node.matches( elApp ) ? this.mount( node ) : mountIn( node ) );
		window.addEventListener( 'message', ( e ) => this.onMessage( e ) );
	}

	/**
	 * @param {Element} elApp data-app: { app_id, draft, title, ui: { html, css, js } }
	 */
	mount( elApp ) {
		const { app_id: appId, draft, title, ui } = JSON.parse( elApp.dataset.app );
		const elFrame = document.createElement( 'iframe' );
		elFrame.className = 'lp-mini-app__frame';
		elFrame.title = title || '';
		elFrame.setAttribute( 'sandbox', 'allow-scripts' );
		elFrame.srcdoc = buildDocument( ui || {} );

		elApp.replaceChildren( elFrame );
		this.apps.set( elFrame, { appId, draft: draft ? 1 : 0, pending: 0 } );
	}

	onMessage( e ) {
		for ( const [ elFrame, app ] of this.apps ) {
			if ( ! elFrame.isConnected ) {
				this.apps.delete( elFrame );
				continue;
			}

			// Only the inner iframe of an app can talk to this page.
			if ( ! e.source || e.source !== elFrame.contentWindow.frames[ 0 ] ) {
				continue;
			}

			if ( e.data?.type === MESSAGE.query ) {
				this.query( app, e.source, e.data );
			} else if ( e.data?.type === MESSAGE.resize && Number.isFinite( e.data.height ) ) {
				elFrame.style.height = `${ Math.min( Math.max( e.data.height, 0 ), MAX_HEIGHT ) }px`;
			} else if ( e.data?.type === MESSAGE.escape ) {
				// Not a key event for the page: an app must not close anything else.
				elFrame.closest( `.${ lpUtils.lpClassName.elFullScreen }` )
					?.querySelector( `.${ lpUtils.lpClassName.elBtnFullScreenClose }` )?.click();
			}
			return;
		}
	}

	query( app, source, { sequence, id, filters } ) {
		const reply = ( data ) => source.postMessage( { type: MESSAGE.result, sequence, ...data }, '*' );

		if ( typeof id !== 'string' || app.pending >= MAX_PENDING ) {
			reply( { error: 'Invalid query' } );
			return;
		}

		app.pending++;
		const dataSend = {
			action: 'mini_app_query',
			app_id: app.appId,
			draft: app.draft,
			query_id: id,
			filters: filters || {},
		};

		window.lpAJAXG.fetchAJAX( dataSend, {
			success: ( { status, message, data } ) => {
				reply( status === 'success' ? { rows: data.rows } : { error: message || 'Error' } );
			},
			error: ( error ) => reply( { error: String( error?.message || error ) } ),
			completed: () => app.pending--,
		} );
	}
}

const miniAppRunner = new MiniAppRunner();
miniAppRunner.init();
