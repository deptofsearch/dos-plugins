/* Free home value tool: address, facts, analysis, then "List it free" with an emailed code. Vanilla JS against fsbo/v1/value/*. */
( function () {
	'use strict';

	var cfg = window.fsboHomeValue;
	var root = document.querySelector( '[data-fsbo-hv]' );
	if ( ! cfg || ! root ) {
		return;
	}

	var addressForm = root.querySelector( '[data-hv="address"]' );
	var factsForm = root.querySelector( '[data-hv="facts"]' );
	var result = root.querySelector( '[data-hv="result"]' );
	var listForm = root.querySelector( '[data-hv="list"]' );
	var status = root.querySelector( '[data-hv="status"]' );
	var busy = false;

	function say( kind, text ) {
		status.textContent = text || '';
		status.className = 'fsbo-form-status fsbo-hv-status' + ( kind && text ? ' fsbo-notice-' + kind : '' );
	}

	function post( route, data ) {
		var headers = { 'Content-Type': 'application/json' };
		if ( cfg.nonce ) {
			headers[ 'X-WP-Nonce' ] = cfg.nonce;
		}
		return fetch( cfg.root + route, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify( data || {} ) } ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( body ) {
				return { ok: response.ok, status: response.status, body: body };
			} );
		} );
	}

	/** Run a request with the form's button disabled; show a failure in the status line. */
	function run( form, route, data, onOk ) {
		if ( busy ) {
			return;
		}
		busy = true;
		var buttons = form ? form.querySelectorAll( 'button' ) : [];
		Array.prototype.forEach.call( buttons, function ( b ) {
			b.disabled = true;
		} );
		say( '', 'Working…' );
		post( route, data ).then( function ( r ) {
			if ( r.ok ) {
				say( '', '' );
				// Free for a follow-up request (the not-found path asks for the ZIP's speed next).
				busy = false;
				onOk( r.body );
			} else {
				busy = false;
				say( 'error', r.body.message || 'Something went wrong. Please try again.' );
				showFieldErrors( form, r.body.data && r.body.data.fields );
				resetTurnstile( form );
			}
		} ).catch( function () {
			busy = false;
			say( 'error', 'Something went wrong. Please try again.' );
			resetTurnstile( form );
		} ).then( function () {
			// A follow-up request started from onOk (the speed call) still owns the buttons.
			if ( ! busy ) {
				Array.prototype.forEach.call( buttons, function ( b ) {
					b.disabled = false;
				} );
			}
		} );
	}

	function showFieldErrors( form, fields ) {
		clearFieldErrors( form );
		if ( ! form || ! fields ) {
			return;
		}
		Object.keys( fields ).forEach( function ( name ) {
			var input = form.querySelector( '[name="' + name + '"]' );
			if ( input && fields[ name ] ) {
				mark( input, fields[ name ] );
			}
		} );
	}

	function mark( input, message ) {
		var note = document.createElement( 'span' );
		note.className = 'fsbo-hv-error';
		note.textContent = message;
		input.setAttribute( 'aria-invalid', 'true' );
		input.parentNode.appendChild( note );
	}

	function clearFieldErrors( form ) {
		if ( ! form ) {
			return;
		}
		Array.prototype.forEach.call( form.querySelectorAll( '.fsbo-hv-error' ), function ( n ) {
			n.parentNode.removeChild( n );
		} );
		Array.prototype.forEach.call( form.querySelectorAll( '[aria-invalid]' ), function ( n ) {
			n.removeAttribute( 'aria-invalid' );
		} );
	}

	function formData( form ) {
		var data = {};
		new FormData( form ).forEach( function ( value, key ) {
			data[ key ] = value;
		} );
		return data;
	}

	/** Cloudflare's token is single use: take a fresh one for the next step. Each form has its own widget, reset by its container. */
	function resetTurnstile( form ) {
		var box = form && form.querySelector ? form.querySelector( '.cf-turnstile' ) : null;
		if ( box && window.turnstile && cfg.turnstile ) {
			try {
				window.turnstile.reset( box );
			} catch ( e ) {}
		}
	}

	function show( el, on ) {
		el.hidden = ! on;
	}

	function showResult( html ) {
		result.innerHTML = html;
		show( result, true );
		var cta = result.querySelector( '[data-fsbo-hv-list]' );
		var ctaBlock = result.querySelector( '.fsbo-hv-cta' );
		if ( cta ) {
			cta.addEventListener( 'click', function () {
				// The list form has its own heading: hide the call to action (it comes back with "Back").
				if ( ctaBlock ) {
					ctaBlock.hidden = true;
				}
				show( listForm, true );
				listForm.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				var first = listForm.querySelector( 'input[name="name"]' ) || listForm.querySelector( 'button' );
				if ( first ) {
					first.focus();
				}
			} );
		}
		result.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}

	/** Back from the list form to the results and their call to action. */
	function backToResults() {
		show( listForm, false );
		var block = result.querySelector( '.fsbo-hv-cta' );
		if ( block ) {
			block.hidden = false;
			block.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}
	}

	function resetFlow() {
		show( factsForm, false );
		show( result, false );
		show( listForm, false );
		result.textContent = '';
	}

	/* ---------- Step 1: address ---------- */

	function lookup() {
		resetFlow();
		clearFieldErrors( addressForm );
		var data = formData( addressForm );
		run( addressForm, 'lookup', data, function ( body ) {
			resetTurnstile( addressForm );
			if ( body.listed ) {
				var p = document.createElement( 'p' );
				p.className = 'fsbo-notice fsbo-notice-ok';
				p.textContent = 'This home is listed for sale here by its owner. ';
				if ( body.url ) {
					var a = document.createElement( 'a' );
					a.href = body.url;
					a.textContent = 'See the listing';
					p.appendChild( a );
				}
				result.textContent = '';
				result.appendChild( p );
				show( result, true );
				return;
			}
			if ( body.found && body.hasLocation ) {
				fillFacts( body.facts || {} );
				show( factsForm, true );
				factsForm.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				return;
			}
			// Not found, or found without a map location: the ZIP's market speed only.
			run( addressForm, 'speed', {}, function ( answer ) {
				showResult( answer.html );
			} );
		} );
	}

	addressForm.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		lookup();
	} );

	/* ---------- Step 2: facts ---------- */

	function fillFacts( facts ) {
		[ 'ptype', 'beds', 'baths', 'sqft', 'lotSqft', 'yearBuilt' ].forEach( function ( name ) {
			var input = factsForm.querySelector( '[name="' + name + '"]' );
			input.value = undefined === facts[ name ] || null === facts[ name ] ? '' : facts[ name ];
		} );
	}

	/** The same ranges the server applies, shown next to the field. Returns true when everything fits. */
	function checkFacts() {
		clearFieldErrors( factsForm );
		var ok = true;
		var type = factsForm.querySelector( '[name="ptype"]' );
		if ( ! type.value ) {
			mark( type, 'Choose the type of home.' );
			ok = false;
		}
		Object.keys( cfg.ranges ).forEach( function ( name ) {
			var range = cfg.ranges[ name ];
			var input = factsForm.querySelector( '[name="' + name + '"]' );
			var raw = input.value.trim();
			if ( '' === raw ) {
				if ( ! range.optional ) {
					mark( input, 'Enter a number.' );
					ok = false;
				}
				return;
			}
			var n = Number( raw );
			if ( isNaN( n ) || n < range.min || n > range.max ) {
				mark( input, 'Use a number from ' + range.min.toLocaleString( 'en-US' ) + ' to ' + range.max.toLocaleString( 'en-US' ) + '.' );
				ok = false;
			}
		} );
		return ok;
	}

	factsForm.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( ! checkFacts() ) {
			say( 'error', 'Check the highlighted fields.' );
			return;
		}
		run( factsForm, 'estimate', formData( factsForm ), function ( body ) {
			showResult( body.html );
		} );
	} );

	/* ---------- Step 3: list it free ---------- */

	var codeBox = listForm.querySelector( '[data-hv="code"]' );
	var whoBox = listForm.querySelector( '[data-hv="who"]' );

	function go( body ) {
		if ( body && body.redirect ) {
			window.location.href = body.redirect;
		}
	}

	listForm.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		clearFieldErrors( listForm );
		var data = {};
		if ( ! cfg.seller ) {
			data = formData( listForm );
			data.terms = listForm.querySelector( '[name="terms"]' ).checked ? '1' : '';
			delete data.code;
			if ( ! data.name || ! data.email ) {
				say( 'error', 'Enter your name and email.' );
				return;
			}
			if ( ! data.terms ) {
				say( 'error', 'Please accept the terms to continue.' );
				return;
			}
		}
		run( listForm, 'start', data, function ( body ) {
			if ( body.redirect ) {
				go( body );
				return;
			}
			resetTurnstile( listForm );
			show( whoBox, false );
			listForm.querySelector( '[data-hv="code-note"]' ).textContent = 'We sent a 6-digit code to ' + data.email + '. It expires in 10 minutes.';
			show( codeBox, true );
			listForm.querySelector( '[name="code"]' ).focus();
		} );
	} );

	listForm.querySelector( '[data-hv="back"]' ).addEventListener( 'click', backToResults );

	if ( codeBox ) {
		// "Send a new code" and "Use a different email" show the start form again; the server's code limits still apply.
		var showStart = function ( clearEmail ) {
			show( codeBox, false );
			show( whoBox, true );
			say( '', '' );
			var email = listForm.querySelector( '[name="email"]' );
			if ( clearEmail ) {
				email.value = '';
			}
			resetTurnstile( listForm );
			email.focus();
		};
		listForm.querySelector( '[data-hv="resend"]' ).addEventListener( 'click', function () {
			showStart( false );
		} );
		listForm.querySelector( '[data-hv="other-email"]' ).addEventListener( 'click', function () {
			showStart( true );
		} );
		var confirmButton = listForm.querySelector( '[data-hv="confirm"]' );
		var confirm = function () {
			var code = listForm.querySelector( '[name="code"]' ).value.trim();
			if ( ! /^[0-9]{6}$/.test( code ) ) {
				say( 'error', 'Enter the 6-digit code from your email.' );
				return;
			}
			run( listForm, 'confirm', { code: code }, go );
		};
		confirmButton.addEventListener( 'click', confirm );
		listForm.querySelector( '[name="code"]' ).addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				confirm();
			}
		} );
	}

	/* ---------- Prefill from the home page's box ---------- */

	( function prefill() {
		var query = new URLSearchParams( window.location.search );
		var names = [ 'street', 'unit', 'city', 'zip' ];
		var any = false;
		names.forEach( function ( name ) {
			var value = query.get( name );
			if ( value ) {
				addressForm.querySelector( '[name="' + name + '"]' ).value = value.slice( 0, 120 );
				any = true;
			}
		} );
		if ( ! any ) {
			return;
		}
		// The address does not stay in the URL, the history or a shared link.
		try {
			window.history.replaceState( null, '', window.location.pathname );
		} catch ( e ) {}
		// Only a visit from this site starts by itself; anyone else presses the button.
		var fromHere = false;
		try {
			fromHere = !! document.referrer && new URL( document.referrer ).origin === window.location.origin;
		} catch ( e ) {}
		var complete = names.filter( function ( name ) {
			return 'unit' !== name;
		} ).every( function ( name ) {
			return addressForm.querySelector( '[name="' + name + '"]' ).value;
		} );
		// With Turnstile on, the widget has no token yet: the visitor presses the button instead.
		if ( fromHere && complete && ! cfg.turnstile ) {
			lookup();
		} else if ( complete ) {
			addressForm.querySelector( 'button[type="submit"]' ).focus();
		}
	}() );
}() );
