/**
 * SDK v2: adds the vendors of this website to the consent banner, then applies the
 * visitor's choices to the page, to WP Consent API and to the cookies PHP reads.
 *
 * Runs before the SDK, which calls the functions queued in `window.axeptio` before it
 * reads its vendors.
 */
( function() {
	const { cookie, vendors, step: stepTexts } = JSON.parse( document.currentScript.dataset.axeptio );
	const CACHE_COOKIE = 'axeptio_cache_identifier';
	let appliedChoice;

	window.axeptio = window.axeptio || [];
	window.axeptio.push( function( sdk ) {
		const cookies = sdk.getModule( 'axeptio/cookies' );
		const consent = sdk.getModule( 'consent' );

		// A TCF project has no list of vendors to complete.
		if ( ! cookies || ! consent || ! cookies.settings.steps.length ) {
			return;
		}

		addVendors( cookies.settings.steps );

		const update = ( event ) => applyChoice( cookies, consent, event );
		cookies.on( 'init', update );
		cookies.on( 'consent-changed', () => update( { isNew: true } ) );
		cookies.on( 'consent-restored', update );
		consent.on( 'subject-changed', update, { replay: false } );

		document.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '[data-axeptio-consent]' );
			if ( button ) {
				openAtVendor( cookies, 'wp_' + button.dataset.axeptioConsent );
			}
		} );
	} );

	/**
	 * Put each vendor in the step of its purpose. The others go in a step of their own,
	 * or in the consent wall when it lists the vendors itself.
	 *
	 * @param {Object[]} steps Steps of the banner, changed in place.
	 */
	function addVendors( steps ) {
		const wall = steps.find( ( { type, vendors: list } ) => type === 'consent_wall' && list?.length );
		let wordpressStep = wall;

		vendors.forEach( ( { purpose, wpConsentCategory, ...vendor } ) => {
			let step = purpose && steps.find( ( { type, name, purposeCategory } ) => type === 'category' && ( purposeCategory || name ) === purpose );

			if ( ! step ) {
				if ( ! wordpressStep ) {
					wordpressStep = createStep();
					const partners = steps.findIndex( ( { type } ) => type === 'partners' );
					steps.splice( partners < 0 ? steps.length : partners, 0, wordpressStep );
				}
				step = wordpressStep;
			}

			// Refused until the visitor accepts it, also where the other vendors are accepted by default.
			step.vendors = [ ...( step.vendors || [] ), { ...vendor, consentRequirement: 'opt_in' } ];
		} );
	}

	function createStep() {
		const { image, ...texts } = stepTexts;

		return {
			...texts,
			id: 'wordpress',
			name: 'wordpress',
			purposeCategory: 'other', // Its illustration.
			type: 'category',
			allowOptOut: true,
			image: image === 'disabled' ? undefined : image || 'cookies-presentation',
		};
	}

	/**
	 * Open the banner at the step that lists a vendor.
	 *
	 * @param {Object} cookies  Cookie module of the SDK.
	 * @param {string} vendorId Vendor.
	 */
	function openAtVendor( cookies, vendorId ) {
		const { settings } = cookies;
		const step = settings.steps.find( ( { vendors: list } ) => list?.some( ( { id } ) => id === vendorId ) );
		const { startStep } = settings;

		cookies.close();
		if ( step ) {
			settings.startStep = step.id;
			cookies.on( 'step-changed', () => {
				settings.startStep = startStep;
			}, { once: true, replay: false } );
		}
		cookies.open();
	}

	/**
	 * Apply the choice in force. It is read again at each event, so an old event never
	 * brings an old choice back.
	 *
	 * @param {Object}  cookies     Cookie module of the SDK.
	 * @param {Object}  consent     Consent module of the SDK.
	 * @param {Object}  event       Event.
	 * @param {boolean} event.isNew Whether the visitor has just chosen.
	 */
	function applyChoice( cookies, consent, { isNew } ) {
		const proof = consent.getConsent( cookies.getScope() );
		const isDecided = Boolean( proof ) && ! [ 'pending', 'implicit' ].includes( proof.status );
		const choice = isDecided ? proof.timestamp : 0;

		// The SDK reports a stored choice more than once.
		if ( choice === appliedChoice ) {
			return;
		}
		appliedChoice = choice;

		const accepted = vendors.filter( ( { id } ) => isDecided && proof.preferences[ id ] === true ).map( ( { id } ) => id );

		writeCookies( accepted, proof );

		// The whole page, and the scripts of the other plugins, must be there.
		whenPageIsReady( () => {
			updateWpConsentApi( accepted, isDecided );
			unblock( accepted, isNew && ( ( reload ) => {
				// Once the choice is sent, or kept to be sent later.
				cookies.on( 'consent-submitted', reload, { once: true, replay: false } );
				cookies.on( 'error', reload, { match: { source: 'save' }, once: true, replay: false } );
			} ) );
		} );
	}

	function whenPageIsReady( callback ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', callback, { once: true } );
		} else {
			callback();
		}
	}

	/**
	 * Tell PHP what the visitor accepted, for the next pages, and give page caches one
	 * version of the page per set of accepted vendors.
	 *
	 * @param {string[]} accepted Accepted vendors.
	 * @param {Object}   proof    Choice in force.
	 */
	function writeCookies( accepted, proof ) {
		const persistence = proof?.preferences.$persistence;
		let expires = '';

		if ( ! accepted.length || persistence === 'page' ) {
			expires = new Date( 0 ).toUTCString();
		} else if ( persistence !== 'session' && proof.validUntil ) {
			expires = new Date( proof.validUntil ).toUTCString();
		}

		const secure = window.location.protocol === 'https:' ? '; secure' : '';
		const write = ( name, value ) => {
			document.cookie = `${ name }=${ value }; path=/; samesite=lax${ secure }${ expires && `; expires=${ expires }` }`;
		};
		const list = [ ...accepted ].sort().join( ',' );
		write( cookie, encodeURIComponent( list ) );

		// Browsers have no hash on a plain HTTP page. Without this cookie, page caches do
		// not store the pages of this visitor.
		window.crypto.subtle?.digest( 'SHA-256', new window.TextEncoder().encode( list ) ).then( ( hash ) => {
			write( CACHE_COOKIE, Array.from( new Uint8Array( hash ), ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' ) );
		} );
	}

	function updateWpConsentApi( accepted, isDecided ) {
		if ( typeof window.wp_set_consent !== 'function' ) {
			return;
		}
		vendors.forEach( ( { id, wpConsentCategory } ) => {
			// Without a choice, only take back what an earlier one allowed.
			if ( wpConsentCategory && ( isDecided || window.wp_has_consent( wpConsentCategory ) ) ) {
				window.wp_set_consent( wpConsentCategory, accepted.includes( id ) ? 'allow' : 'deny' );
			}
		} );
	}

	/**
	 * Put the blocked contents of the accepted extensions in the page, one after the other.
	 *
	 * @param {string[]}       accepted Accepted vendors.
	 * @param {Function|false} onReload Called with a function that reloads the page, when a content asks for it.
	 */
	function unblock( accepted, onReload ) {
		const blocked = [ ...getBlockedShortcodes(), ...getBlockedOutputs() ].filter( ( { plugin } ) => accepted.includes( 'wp_' + plugin ) );

		if ( onReload && blocked.some( ( { attributes } ) => attributes?.includes( 'forceReload' ) ) ) {
			onReload( () => window.location.reload() );
			return;
		}

		blocked.forEach( ( { marker, placeholder } ) => {
			placeholder?.remove();
			marker.axeptioUnblocked = true;
		} );
		blocked.reduce( ( previous, { marker, html } ) => previous.then( () => insert( marker, html ) ), Promise.resolve() );
	}

	function getBlockedShortcodes() {
		const comments = document.createTreeWalker( document.body, window.NodeFilter.SHOW_COMMENT );
		const blocked = [];

		while ( comments.nextNode() ) {
			const marker = comments.currentNode;
			const [ , plugin, attributes, html ] = marker.data.match( /^ axeptio_blocked ([^\s"]+?)(?: data-axeptio-attributes="([^"]*)")?\n([^]*)$/ ) || [];
			if ( plugin && ! marker.axeptioUnblocked ) {
				const previous = marker.previousElementSibling;
				blocked.push( {
					marker,
					plugin,
					attributes: attributes?.split( ',' ),
					html,
					placeholder: previous?.matches( '.axeptio-shortcode-placeholder' ) ? previous : null,
				} );
			}
		}
		return blocked;
	}

	function getBlockedOutputs() {
		return Array.from( document.querySelectorAll( 'script[data-axeptio-blocked]' ) )
			.filter( ( marker ) => ! marker.axeptioUnblocked )
			.map( ( marker ) => ( { marker, plugin: marker.dataset.axeptioBlocked, html: JSON.parse( marker.textContent ) } ) );
	}

	/**
	 * Replace a marker with HTML. Its scripts run in order, as when a browser reads a page.
	 *
	 * @param {Node}   marker Node to replace.
	 * @param {string} html   HTML.
	 * @return {Promise<void>} Settled after the last script.
	 */
	function insert( marker, html ) {
		const template = document.createElement( 'template' );
		template.innerHTML = html;
		// Scripts that come from innerHTML never run: each one is replaced with a copy.
		const scripts = Array.from( template.content.querySelectorAll( 'script' ) );
		marker.replaceWith( template.content );

		return scripts.reduce( ( previous, script ) => previous.then( () => run( script ) ), Promise.resolve() );
	}

	function run( script ) {
		return new Promise( ( resolve ) => {
			const copy = document.createElement( 'script' );
			Array.from( script.attributes ).forEach( ( { name, value } ) => copy.setAttribute( name, value ) );
			copy.nonce = script.nonce;
			copy.textContent = script.textContent;

			// Firefox says that `script.async` is true here, whatever the HTML says.
			const isWaiting = script.src && ! script.hasAttribute( 'async' ) && ( ! script.type || /javascript|module/.test( script.type ) );
			if ( isWaiting ) {
				copy.async = false;
				copy.onload = resolve;
				copy.onerror = resolve;
			}
			script.replaceWith( copy );
			if ( ! isWaiting ) {
				// A task of its own for each script, so the page stays responsive.
				setTimeout( resolve );
			}
		} );
	}
}() );
