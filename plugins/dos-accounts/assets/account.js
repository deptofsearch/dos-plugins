/*
 * DoS Accounts: sign-in form and dashboard shell.
 *
 * Other plugins add a tab with DosAccounts.tab( id, { render( el, ctx ) } ). ctx gives them:
 *   h( tag, attrs, ...children )  build an element; strings become text, never HTML
 *   api( path, { method, body } ) call a REST route as the member; rejects with Error( message )
 *   user, go( tab ), say( message ), money( n ), num( n )
 * A tab may also have door( el, signIn ): what a signed-out visitor sees when they open that tab's address.
 *
 * For pages of their own, plugins also get DosAccounts.session(), .api(), .signIn( el, opts ) and
 * .member() (the hint only). Each step of a sign-up fires "dos-accounts" on document, with
 * detail { step: 'code_sent' | 'signed_in', from }. It never carries the email address.
 */
( function () {
	'use strict';

	var cfg = window.DosAccountsConfig || {};
	var tabs = {};
	var session = null;

	function h( tag, attrs ) {
		var el = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) { return; }
			if ( k.slice( 0, 2 ) === 'on' ) { el.addEventListener( k.slice( 2 ), v ); }
			else if ( k === 'class' ) { el.className = v; }
			else if ( k === 'value' ) { el.value = v; }
			else if ( k === 'checked' || k === 'disabled' || k === 'hidden' || k === 'selected' ) { el[ k ] = true; }
			else if ( k === 'href' && ! /^(https?:|\/|#)/i.test( v ) ) { return; }
			else { el.setAttribute( k, v ); }
		} );
		add( el, Array.prototype.slice.call( arguments, 2 ) );
		return el;
	}
	function add( el, kids ) {
		kids.forEach( function ( kid ) {
			if ( Array.isArray( kid ) ) { add( el, kid ); }
			else if ( kid !== null && kid !== undefined && kid !== false ) { el.append( kid.nodeType ? kid : String( kid ) ); }
		} );
	}
	/** Replace what an element holds. Like h(), it takes lists and skips empty values, which replaceChildren() does not. */
	function fill( el ) {
		el.textContent = '';
		add( el, Array.prototype.slice.call( arguments, 1 ) );
	}
	function num( n ) { return Math.round( Number( n ) ).toLocaleString( 'en-US' ); }
	function money( n ) { return ( Number( n ) < 0 ? '-$' : '$' ) + num( Math.abs( Number( n ) ) ); }

	function loadSession() {
		return fetch( cfg.ajax + '?action=dos_accounts_session', { credentials: 'same-origin', cache: 'no-store' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( s ) {
				session = s;
				document.documentElement.classList.toggle( 'dos-member', !! s.signedIn );
				return s;
			} );
	}

	function request( path, opts, retried ) {
		opts = opts || {};
		// Sites without pretty permalinks have a rest root of "/?rest_route=/".
		var url = cfg.rest + ( cfg.rest.indexOf( '?' ) > -1 ? path.replace( '?', '&' ) : path );
		var headers = { Accept: 'application/json', 'X-DoS-Member': '1' };
		if ( session && session.nonce ) { headers[ 'X-WP-Nonce' ] = session.nonce; }
		if ( opts.body ) { headers[ 'Content-Type' ] = 'application/json'; }
		return fetch( url, { method: opts.method || 'GET', credentials: 'same-origin', cache: 'no-store', headers: headers, body: opts.body ? JSON.stringify( opts.body ) : undefined } )
			.catch( function () { throw new Error( 'We could not reach the site. Check your connection and try again.' ); } )
			.then( function ( r ) {
				return r.json().catch( function () { return {}; } ).then( function ( data ) {
					if ( r.ok ) { return data; }
					// The nonce ages out on a page left open; get a new one and try once more.
					if ( data.code === 'rest_cookie_invalid_nonce' && ! retried ) {
						return loadSession().then( function ( s ) {
							if ( ! s.signedIn ) { location.reload(); }
							return request( path, opts, true );
						} );
					}
					if ( data.code === 'dos_signed_out' ) { location.reload(); }
					var err = new Error( data.message || 'Something went wrong. Please try again.' );
					err.code = data.code;
					throw err;
				} );
			} );
	}

	function hinted() { return /(?:^|; )dos_member=1/.test( document.cookie ); }

	/** The button that led here from another page, once. */
	function cameFrom() {
		try {
			var from = sessionStorage.getItem( 'dosAcctFrom' );
			sessionStorage.removeItem( 'dosAcctFrom' );
			return from;
		} catch ( e ) { return null; }
	}

	/* ---------- Sign in ---------- */

	function signIn( root, opts ) {
		var pending = '';
		var email = '';
		var widget = null;
		var note = h( 'p', { class: 'dos-acct__error', role: 'alert' } );

		function busy( form, on ) {
			form.querySelectorAll( 'button' ).forEach( function ( b ) { b.disabled = on; } );
		}
		function fail( e ) { note.textContent = e.message; }

		function tell( step ) {
			document.dispatchEvent( new CustomEvent( 'dos-accounts', { detail: { step: step, from: ( opts.context || {} ).from || 'account' } } ) );
		}

		function askCode() {
			var token = widget !== null && window.turnstile ? window.turnstile.getResponse( widget ) : '';
			var trap = root.querySelector( '[name=website]' );
			return request( 'dos-accounts/v1/code', { method: 'POST', body: { email: email, website: trap ? trap.value : '', turnstile: token || '', context: opts.context || {} } } )
				.then( function ( r ) { pending = r.pending; tell( 'code_sent' ); } );
		}

		/** Someone signed in to WordPress as staff can go straight in. Their dashboard is a separate member account. */
		function offerOwn( el ) {
			if ( ! cfg.wpLogin ) { return; }
			( session ? Promise.resolve( session ) : loadSession() ).then( function ( s ) {
				if ( ! s.open ) { return; }
				var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
				var button = h( 'button', { type: 'button', class: 'dos-acct-btn', onclick: function () {
					problem.textContent = '';
					button.disabled = true;
					fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { action: 'dos_accounts_open', nonce: s.open, from: ( opts.context || {} ).from || 'account' } ) } )
						.then( function ( r ) { return r.json(); } )
						.then( function ( r ) {
							if ( ! r.ok ) { throw new Error( r.message ); }
							tell( 'signed_in' );
							return opts.done();
						} )
						.catch( function ( e ) { problem.textContent = e.message || 'Please reload the page and try again.'; button.disabled = false; } );
				} }, 'Open my dashboard' );
				fill( el,
					h( 'p', {}, 'You are signed in to WordPress as ', h( 'strong', {}, s.staffEmail ), '.' ),
					button, problem,
					h( 'p', { class: 'dos-acct__fine' }, 'Or use another email:' )
				);
			} ).catch( function () {} );
		}

		function emailStep() {
			var id = 'dos-acct-email-' + Math.random().toString( 36 ).slice( 2 );
			var input = h( 'input', { id: id, type: 'email', name: 'email', autocomplete: 'email', required: 'required', placeholder: 'you@example.com', value: email } );
			var human = h( 'div', { class: 'dos-acct__human' } );
			var form = h( 'form', { onsubmit: function ( ev ) {
				ev.preventDefault();
				email = input.value.trim();
				note.textContent = '';
				busy( form, true );
				askCode().then( codeStep ).catch( function ( e ) {
					fail( e );
					busy( form, false );
					if ( widget !== null && window.turnstile ) { window.turnstile.reset( widget ); }
				} );
			} },
				h( 'label', { for: id }, opts.label || 'Email address' ),
				h( 'div', { class: 'dos-acct__row' }, input, h( 'button', { type: 'submit', class: 'dos-acct-btn' }, opts.button || 'Send my code' ) ),
				h( 'p', { class: 'dos-acct__trap', 'aria-hidden': 'true' }, h( 'label', {}, 'Leave this empty', h( 'input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off' } ) ) ),
				human,
				note,
				h( 'p', { class: 'dos-acct__fine' }, cfg.consent, ' ', cfg.privacy ? h( 'a', { href: cfg.privacy }, 'Privacy policy' ) : null )
			);
			var own = h( 'div', { class: 'dos-acct__own' } );
			fill( root, own, form );
			offerOwn( own );
			widget = null;
			if ( cfg.turnstile ) { drawHuman( human, 0 ); }
		}

		function drawHuman( el, tries ) {
			if ( window.turnstile ) { widget = window.turnstile.render( el, { sitekey: cfg.turnstile } ); }
			else if ( tries < 50 ) { setTimeout( function () { drawHuman( el, tries + 1 ); }, 200 ); }
		}

		function codeStep() {
			var id = 'dos-acct-code-' + Math.random().toString( 36 ).slice( 2 );
			var input = h( 'input', { id: id, class: 'dos-acct__code', type: 'text', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: '7', required: 'required' } );
			var form;
			note.textContent = '';
			function submit() {
				note.textContent = '';
				busy( form, true );
				request( 'dos-accounts/v1/verify', { method: 'POST', body: { pending: pending, code: input.value } } )
					.then( function () { tell( 'signed_in' ); return opts.done(); } )
					.catch( function ( e ) { fail( e ); busy( form, false ); input.select(); } );
			}
			form = h( 'form', { onsubmit: function ( ev ) { ev.preventDefault(); submit(); } },
				h( 'p', {}, 'We sent a ', h( 'span', { class: 'dos-acct__whole' }, '6-digit code' ), ' to ', h( 'strong', {}, email ), '. It works for 10 minutes.' ),
				h( 'label', { for: id }, 'Your code' ),
				h( 'div', { class: 'dos-acct__row' }, input, h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Sign in' ) ),
				note,
				h( 'p', { class: 'dos-acct__fine' },
					h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { note.textContent = ''; emailStep(); } }, 'Use another email or get a new code' )
				)
			);
			input.addEventListener( 'input', function () {
				if ( input.value.replace( /\D/g, '' ).length === 6 ) { submit(); }
			} );
			fill( root, form );
			input.focus();
		}

		emailStep();
		if ( opts.focus ) { root.querySelector( 'input[type=email]' ).focus(); }
	}

	/* ---------- Dashboard ---------- */

	var from = null;
	function dashboard( root ) {
		loadSession().then( function ( s ) {
			if ( s.signedIn ) { shell( root ); return; }
			from = from || cameFrom() || 'account';
			var hash = location.hash;
			window.addEventListener( 'hashchange', function again() {
				window.removeEventListener( 'hashchange', again );
				if ( ! session.signedIn && location.hash !== hash ) { from = cameFrom() || from; dashboard( root ); }
			} );
			var wanted = tabs[ hash.slice( 1 ) ];
			if ( wanted && wanted.door ) {
				var door = h( 'div', { class: 'dos-acct__signin' } );
				fill( root, door );
				wanted.door( door, function ( el, opts ) {
					signIn( el, Object.assign( { context: { from: from } }, opts, { done: function () { return dashboard( root ); } } ) );
				}, from );
				return;
			}
			var box = h( 'div', { class: 'dos-acct-form' } );
			fill( root, h( 'div', { class: 'dos-acct__signin' },
				h( 'h2', {}, 'Sign in or open a free account' ),
				h( 'p', {}, 'Enter your email and we’ll send you a ', h( 'span', { class: 'dos-acct__whole' }, '6-digit code' ), '. There is no password.' ),
				box
			) );
			signIn( box, { context: { from: from }, done: function () { return dashboard( root ); } } );
		} ).catch( function () {
			fill( root, h( 'p', { class: 'dos-acct__error', role: 'alert' }, 'Your account could not be loaded. Please reload the page.' ) );
		} );
	}

	function shell( root ) {
		var list = ( cfg.tabs || [] ).filter( function ( t ) { return tabs[ t.id ]; } );
		var panel = h( 'section', { class: 'dos-acct__panel', tabindex: '-1' } );
		var status = h( 'p', { class: 'dos-acct__toast', role: 'status' } );
		var timer;
		var ctx = {
			h: h, api: request, user: session, num: num, money: money,
			go: function ( id ) { if ( location.hash === '#' + id ) { show( false ); } else { location.hash = id; } },
			say: function ( m ) {
				status.textContent = m;
				status.classList.add( 'is-on' );
				clearTimeout( timer );
				timer = setTimeout( function () { status.classList.remove( 'is-on' ); status.textContent = ''; }, 4000 );
			}
		};
		var links = {};
		var nav = h( 'nav', { class: 'dos-acct__nav', 'aria-label': 'Your account' }, list.map( function ( t ) {
			links[ t.id ] = h( 'a', { href: '#' + t.id }, t.label );
			return links[ t.id ];
		} ) );

		function show( move ) {
			var id = location.hash.slice( 1 );
			if ( ! links[ id ] ) { id = list[ 0 ].id; }
			Object.keys( links ).forEach( function ( k ) {
				if ( k === id ) { links[ k ].setAttribute( 'aria-current', 'page' ); } else { links[ k ].removeAttribute( 'aria-current' ); }
			} );
			links[ id ].scrollIntoView( { block: 'nearest', inline: 'nearest' } );
			// A fresh element per visit, so a slow answer for the last tab can't draw over this one.
			var el = h( 'div', { class: 'dos-acct__tab dos-acct__tab--' + id }, h( 'p', { class: 'dos-acct__loading' }, 'Loading…' ) );
			fill( panel, el );
			if ( move ) { panel.focus( { preventScroll: true } ); }
			Promise.resolve().then( function () { return tabs[ id ].render( el, ctx ); } ).catch( function ( e ) {
				fill( el, h( 'p', { class: 'dos-acct__error', role: 'alert' }, e.message ), h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { show( false ); } }, 'Try again' ) );
			} );
		}
		window.addEventListener( 'hashchange', function () { show( true ); } );
		fill( root, nav, panel, status );
		show( false );
	}

	/* ---------- Built-in tab: email and account ---------- */

	tabs.account = { render: function ( el, ctx ) {
		return ctx.api( 'dos-accounts/v1/account' ).then( function draw( a ) {
			function save( body, message ) {
				return ctx.api( 'dos-accounts/v1/account', { method: 'POST', body: body } ).then( function () { ctx.say( message ); } ).catch( function ( e ) { ctx.say( e.message ); throw e; } );
			}
			var first = h( 'input', { id: 'dos-acct-first', type: 'text', autocomplete: 'given-name', maxlength: '40', value: a.first } );
			var confirm = h( 'input', { id: 'dos-acct-confirm', type: 'text', autocomplete: 'off' } );
			var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
			fill( el,
				h( 'h2', {}, 'Email and account' ),
				h( 'div', { class: 'dos-acct-card' },
					h( 'h3', {}, 'Email updates' ),
					a.paused ? h( 'p', { class: 'dos-acct__fine' }, 'Emails to you are paused because one bounced. Turn an update off and on to start again.' ) : null,
					a.lists.length ? a.lists.map( function ( l ) {
						var box = h( 'input', { type: 'checkbox', checked: l.on, onchange: function () {
							var lists = {};
							lists[ l.id ] = box.checked;
							save( { lists: lists }, 'Saved.' ).catch( function () { box.checked = ! box.checked; } );
						} } );
						return h( 'label', { class: 'dos-acct__check' }, box, h( 'span', {}, h( 'strong', {}, l.label ), l.description ? h( 'span', { class: 'dos-acct__fine' }, l.description ) : null ) );
					} ) : h( 'p', {}, 'There are no email updates to choose from yet.' )
				),
				h( 'form', { class: 'dos-acct-card', onsubmit: function ( ev ) {
					ev.preventDefault();
					save( { first: first.value }, 'Saved.' ).then( function () { ctx.user.first = first.value.trim(); } ).catch( function () {} );
				} },
					h( 'h3', {}, 'About you' ),
					h( 'p', {}, 'Signed in as ', h( 'strong', {}, a.email ) ),
					h( 'label', { for: 'dos-acct-first' }, 'First name (optional)' ),
					h( 'div', { class: 'dos-acct__row' }, first, h( 'button', { type: 'submit', class: 'dos-acct-btn dos-acct-btn--quiet' }, 'Save' ) )
				),
				h( 'div', { class: 'dos-acct-card' },
					h( 'h3', {}, 'Your data' ),
					h( 'p', {}, 'Download everything we hold about you, or sign out on this device.' ),
					h( 'div', { class: 'dos-acct__row' },
						h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () {
							ctx.api( 'dos-accounts/v1/export' ).then( function ( data ) {
								var url = URL.createObjectURL( new Blob( [ JSON.stringify( data, null, 2 ) ], { type: 'application/json' } ) );
								var link = h( 'a', { download: 'my-account.json' } );
								link.href = url;
								document.body.append( link );
								link.click();
								link.remove();
								setTimeout( function () { URL.revokeObjectURL( url ); }, 1000 );
							} ).catch( function ( e ) { ctx.say( e.message ); } );
						} }, 'Download my data' ),
						h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () {
							ctx.api( 'dos-accounts/v1/sign-out', { method: 'POST' } ).then( function () { location.href = '/'; } ).catch( function ( e ) { ctx.say( e.message ); } );
						} }, 'Sign out' )
					)
				),
				h( 'details', { class: 'dos-acct-card' },
					h( 'summary', {}, 'Delete my account' ),
					h( 'p', {}, 'This removes your account and everything saved in it right away. It can’t be undone.' ),
					h( 'form', { onsubmit: function ( ev ) {
						ev.preventDefault();
						problem.textContent = '';
						ctx.api( 'dos-accounts/v1/account', { method: 'DELETE', body: { confirm: confirm.value } } ).then( function () {
							fill( document.querySelector( '[data-dos-account]' ), h( 'p', { role: 'status' }, 'Your account has been deleted.' ) );
						} ).catch( function ( e ) { problem.textContent = e.message; } );
					} },
						h( 'label', { for: 'dos-acct-confirm' }, 'Type DELETE to confirm' ),
						h( 'div', { class: 'dos-acct__row' }, confirm, h( 'button', { type: 'submit', class: 'dos-acct-btn dos-acct-btn--danger' }, 'Delete my account' ) ),
						problem
					)
				)
			);
		} );
	} };

	window.DosAccounts = {
		tab: function ( id, def ) { tabs[ id ] = def; },
		h: h, fill: fill, session: loadSession, api: request, signIn: signIn, member: hinted
	};

	function start() {
		document.querySelectorAll( '[data-dos-account]' ).forEach( dashboard );
		document.querySelectorAll( '[data-dos-signin]' ).forEach( function ( root ) {
			var opts = JSON.parse( root.getAttribute( 'data-dos-signin' ) );
			// The hint cookie saves a request per page view; the account page checks for real.
			if ( hinted() ) {
				fill( root, h( 'a', { class: 'dos-acct-btn', href: opts.redirect }, opts.signedIn ) );
				return;
			}
			opts.done = function () { location.href = opts.redirect; };
			signIn( root, opts );
		} );
	}
	// Tab scripts load after this one, so wait until they have registered.
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', start ); } else { setTimeout( start, 0 ); }
}() );
