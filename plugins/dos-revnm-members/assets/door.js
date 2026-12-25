/*
 * The home value box on city pages, and the address step of a sign-up wherever it starts.
 *
 * An address goes from page to page in this browser tab only (sessionStorage), never in a web
 * address, and only until the dashboard picks it up. The home is looked up there, after the email
 * code: lookups are limited, so anonymous visitors can't use them up.
 */
( function () {
	'use strict';

	var D = window.DosAccounts;
	if ( ! D || ! D.signIn ) { return; }
	var h = D.h, fill = D.fill;
	var KEY = 'revnmAddress';
	var MINUTES = 30;

	function peek() {
		try {
			var v = JSON.parse( sessionStorage.getItem( KEY ) );
			return v && v.label && Date.now() - v.at < MINUTES * 60000 ? v : null;
		} catch ( e ) { return null; }
	}
	function drop() { try { sessionStorage.removeItem( KEY ); } catch ( e ) { /* private mode */ } }
	function keep( v ) {
		v.at = Date.now();
		try { sessionStorage.setItem( KEY, JSON.stringify( v ) ); } catch ( e ) { /* the dashboard asks for it again */ }
	}

	/** One step of a sign-up, for the site's own analytics. Never an address or an email. */
	function count( step, from ) {
		if ( typeof window.gtag === 'function' ) { window.gtag( 'event', 'signup_' + step, { signup_from: from } ); }
	}
	document.addEventListener( 'dos-accounts', function ( ev ) { count( ev.detail.step, ev.detail.from ); } );

	/** The address box. next( address ) gets { place or text, label, from }. */
	function ask( el, opts, next ) {
		var id = 'rm-door-' + Math.random().toString( 36 ).slice( 2 );
		var input = h( 'input', { id: id, type: 'text', maxlength: '300', autocomplete: 'street-address', placeholder: 'Start typing your address', oninput: function () { problem.textContent = ''; } } );
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
		function take( v ) { v.from = opts.from; keep( v ); count( 'address', v.from ); next( v ); }
		var form = h( 'form', { onsubmit: function ( ev ) {
			ev.preventDefault();
			var text = input.value.trim();
			if ( ! /^\d+\S*\s+\S.*\b\d{5}(-\d{4})?\b/.test( text ) ) {
				problem.textContent = text ? 'Pick your address from the list, or type all of it, with the city, state and ZIP code.' : 'Type your address first.';
				input.focus();
				return;
			}
			take( { text: text, label: text.split( ',' )[ 0 ] } );
		} },
			h( 'label', { for: id, class: 'rm-door__label' }, 'Your home’s address' ),
			h( 'div', { class: 'dos-acct__row' }, input, h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'See my home’s value' ) ),
			problem
		);
		fill( el, h( 'div', { class: 'dos-acct-form' }, form ), opts.below );
		if ( window.dosCitySearch ) {
			window.dosCitySearch.attach( input, function ( d ) { if ( d.street ) { take( { place: d, label: d.street } ); } } );
		}
		if ( opts.focus ) { input.focus(); }
	}

	/** The email step for an address. signIn( el, opts ) is DoS Accounts' form. */
	function email( el, v, signIn, change ) {
		var box = h( 'div', { class: 'dos-acct-form' } );
		fill( el,
			h( 'p', {}, 'Your value range for ', h( 'strong', {}, v.label ), ' is one step away. Where should we send your sign-in code?' ),
			box,
			h( 'p', { class: 'rm-door__alt' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { drop(); change(); } }, 'Use another address' ) )
		);
		signIn( box );
	}

	/* ---------- City pages ---------- */

	function visitor( root, cfg ) {
		var title = root.querySelector( '.rm-door__out .rm-door__title' );
		var el = root.querySelector( '.rm-door__out .rm-door__body' );
		var worth = title.textContent;

		function follow() {
			title.textContent = 'Follow ' + cfg.city + ' home prices';
			var box = h( 'div', { class: 'dos-acct-form' } );
			fill( el, h( 'p', {}, 'See what changed in ' + cfg.city + ' each time you visit. Free.' ), box, cfg.lookup ? h( 'p', { class: 'rm-door__alt' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { start( true ); } }, 'Get my home’s value instead' ) ) : null );
			D.signIn( box, { focus: cfg.lookup, button: 'Follow ' + cfg.city, context: { from: 'city_follow', revnm_city: cfg.id }, done: function () { return member( root, cfg ); } } );
		}
		function step( v, focus ) {
			title.textContent = 'See the value range for ' + v.label;
			email( el, v, function ( box ) {
				D.signIn( box, { focus: focus, context: { from: v.from }, done: function () { location.href = cfg.url + '#homes'; } } );
			}, function () { start( true ); } );
		}
		function start( focus ) {
			title.textContent = worth;
			ask( el, {
				from: 'city_address', focus: focus,
				below: h( 'p', { class: 'rm-door__alt' }, 'No home here? ', h( 'button', { type: 'button', class: 'dos-acct-link', onclick: follow }, 'Follow ' + cfg.city + ' prices' ) )
			}, function ( v ) { step( v, true ); } );
			el.prepend( h( 'p', {}, 'Get a value range from similar homes that sold nearby, and see how fast they’re selling. Free.' ) );
		}
		if ( ! cfg.lookup ) { follow(); return; }
		var v = peek();
		if ( v ) { step( v, false ); } else { start( false ); }
	}

	function member( root, cfg ) {
		var el = root.querySelector( '.rm-door__in' );
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );

		function add( focus ) {
			ask( el, { from: 'member', focus: focus, below: h( 'p', { class: 'rm-door__alt' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: load }, 'Cancel' ) ) }, function () { location.href = cfg.url + '#homes'; } );
			el.prepend( h( 'p', { class: 'rm-door__title' }, 'Add a home in ' + cfg.city ) );
		}
		function adding( label ) { return cfg.lookup ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { add( true ); } }, label ) : null; }

		function draw( d ) {
			var v = peek();
			var waiting = v && cfg.lookup ? h( 'p', { class: 'rm-door__alt' }, h( 'a', { href: cfg.url + '#homes' }, 'See the value range for ' + v.label ) ) : null;
			var news = d.change ? h( 'p', { class: 'rm-door__alt' }, d.change ) : null;
			if ( d.home ) {
				fill( el, h( 'div', { class: 'rm-door__home' },
					h( 'div', {},
						h( 'p', { class: 'rm-door__kicker' }, 'Your home in ' + cfg.city ),
						h( 'p', { class: 'rm-door__range' }, d.home.range || d.home.title ),
						h( 'p', { class: 'rm-door__small' }, d.home.range ? d.home.title + ( d.home.confidence ? ' · ' + d.home.confidence + ' confidence' : '' ) : 'Open it to see its value range' ) ),
					d.home.speed ? h( 'div', { class: 'rm-door__small' }, h( 'strong', {}, 'Homes like yours: ' + d.home.speed + ' market' ), d.home.months ? h( 'span', {}, 'About ' + d.home.months + ' months of supply' ) : null ) : null,
					h( 'a', { class: 'dos-acct-btn', href: cfg.url + '#homes', onclick: function () { try { sessionStorage.setItem( 'revnmOpen', d.home.id ); } catch ( e ) { /* the list opens as usual */ } } }, d.more ? 'Open my homes' : 'Open my home' )
				), news, waiting );
				return;
			}
			if ( d.follows ) {
				fill( el,
					h( 'p', { class: 'rm-door__title' }, 'You follow ' + cfg.city ),
					h( 'p', {}, d.change || 'Changes will show here when the next numbers come in.' ),
					h( 'div', { class: 'dos-acct__row' }, h( 'a', { class: 'dos-acct-btn', href: cfg.url + '#cities' }, 'Open my cities' ), adding( 'Add a home here' ) ), waiting );
				return;
			}
			var go = h( 'button', { type: 'button', class: 'dos-acct-btn', onclick: function () {
				go.disabled = true;
				problem.textContent = '';
				D.api( 'revnm/v1/me/cities', { method: 'POST', body: { id: cfg.id } } ).then( load ).catch( function ( e ) { go.disabled = false; problem.textContent = e.message; } );
			} }, 'Follow ' + cfg.city );
			fill( el,
				h( 'p', { class: 'rm-door__title' }, 'Keep an eye on ' + cfg.city ),
				h( 'p', {}, 'Follow it to see what changed each time you visit, or add a home here for its value range.' ),
				h( 'div', { class: 'dos-acct__row' }, go, adding( 'Add a home here' ) ), problem, waiting );
		}
		function load() {
			return D.session().then( function ( s ) {
				// The hint was out of date. session() has already switched the page to the visitor's version.
				if ( ! s.signedIn ) { visitor( root, cfg ); return; }
				return D.api( 'revnm/v1/me/door/' + cfg.id ).then( draw );
			} ).catch( function () {
				fill( el, h( 'p', {}, 'Your numbers could not be loaded.' ), h( 'a', { class: 'dos-acct-btn', href: cfg.url }, 'Open my dashboard' ) );
			} );
		}
		return load();
	}

	function city( root ) {
		var cfg = JSON.parse( root.getAttribute( 'data-revnm-door' ) );
		if ( D.member() ) { member( root, cfg ); return; }
		visitor( root, cfg );
		if ( window.IntersectionObserver ) {
			var seen = new IntersectionObserver( function ( list ) {
				if ( list.some( function ( x ) { return x.isIntersecting; } ) ) { seen.disconnect(); count( 'seen', 'city' ); }
			}, { threshold: 0.5 } );
			seen.observe( root );
		}
	}

	/* ---------- Account page ---------- */

	window.RevnmDoor = {
		/** A signed-out visitor who opened My homes: address first, then email. */
		homes: function ( el, signIn, from ) {
			var title = h( 'h2', {} ), body = h( 'div', {} );
			fill( el, title, body, h( 'p', { class: 'dos-acct__fine' }, 'Already have an account? ', h( 'a', { href: '#overview' }, 'Sign in' ) ) );
			function step( v, focus ) {
				title.textContent = 'See your home’s value range';
				email( body, v, function ( box ) { signIn( box, { focus: focus, context: { from: v.from } } ); }, function () { start( true ); } );
			}
			function start( focus ) {
				title.textContent = 'What’s your home worth?';
				ask( body, { from: from, focus: focus }, function ( v ) { step( v, true ); } );
				body.prepend( h( 'p', {}, 'Get a value range from similar homes that sold nearby, and see how fast they’re selling. Free.' ) );
			}
			var v = peek();
			if ( v ) { step( v, false ); } else { start( false ); }
		},
		/** The address that was carried here, once. */
		take: function () { var v = peek(); drop(); return v; },
		/** The two steps, for the homepage's own box. */
		ask: ask, email: email,
		count: count
	};

	function boot() { document.querySelectorAll( '[data-revnm-door]' ).forEach( city ); }
	// City Search's script may load after this one.
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', boot ); } else { setTimeout( boot, 0 ); }
}() );
