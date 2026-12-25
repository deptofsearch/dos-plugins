/*
 * The homepage's three forms, and a member's own numbers in their place. State pages use the same forms;
 * a member keeps the page there, and the address and buyer tabs lead to their dashboard.
 *
 * What a visitor types is kept in this browser tab only (sessionStorage) until the dashboard picks it
 * up after the email code. Nothing is looked up before that.
 */
( function () {
	'use strict';

	var D = window.DosAccounts, Door = window.RevnmDoor;
	var root = document.querySelector( '[data-revnm-home]' );
	if ( ! D || ! D.signIn || ! Door || ! Door.ask || ! root ) { return; }
	var h = D.h, fill = D.fill;
	var cfg = JSON.parse( root.getAttribute( 'data-revnm-home' ) );
	var FROM = cfg.from || 'home';
	var FREE = 'Free. We email you a code to open it, no password.';

	function fine( text ) { return h( 'p', { class: 'rm-home__note' }, text ); }
	function link( text, go ) { return h( 'p', { class: 'rm-door__alt' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: go }, text ) ); }

	/* ---------- Tabs ---------- */

	var tabs = Array.prototype.slice.call( root.querySelectorAll( '[role=tab]' ) );
	function open( tab, focus ) {
		tabs.forEach( function ( t ) {
			var on = t === tab;
			t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			t.tabIndex = on ? 0 : -1;
			document.getElementById( t.getAttribute( 'aria-controls' ) ).hidden = ! on;
		} );
		if ( focus ) { tab.focus(); }
	}
	tabs.forEach( function ( t, i ) {
		t.addEventListener( 'click', function () { open( t ); Door.count( 'intent', FROM + '_' + t.getAttribute( 'data-tab' ) ); } );
		t.addEventListener( 'keydown', function ( ev ) {
			var to = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[ ev.key ];
			if ( to === undefined ) { return; }
			ev.preventDefault();
			open( tabs[ ( to + tabs.length ) % tabs.length ], true );
		} );
	} );

	/* ---------- A city, by name ---------- */

	/** choose( city ) gets { id, name, url }, or null while the text is being changed. */
	function cityBox( label, choose ) {
		var id = 'rm-hc-' + Math.random().toString( 36 ).slice( 2 );
		var timer, latest = 0, items = [], on = -1, picked = null;
		var list = h( 'ul', { id: id + '-l', class: 'rm-home__list', role: 'listbox', 'aria-label': label, hidden: true } );
		var input = h( 'input', { id: id, type: 'text', maxlength: '60', autocomplete: 'off', role: 'combobox', 'aria-label': label, 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id + '-l', placeholder: label } );
		function close() { list.hidden = true; on = -1; input.setAttribute( 'aria-expanded', 'false' ); input.removeAttribute( 'aria-activedescendant' ); }
		function take( i ) { picked = items[ i ]; input.value = picked.name; latest++; close(); choose( picked ); }
		function mark() {
			Array.prototype.forEach.call( list.children, function ( li, i ) { li.setAttribute( 'aria-selected', i === on ? 'true' : 'false' ); } );
			input.setAttribute( 'aria-activedescendant', id + '-' + on );
		}
		/** The cities that fit what is typed. A two-letter state after the comma narrows them. */
		function find() {
			var parts = input.value.split( ',' ), state = ( parts[ 1 ] || '' ).trim();
			return fetch( cfg.cities + ( cfg.cities.indexOf( '?' ) > -1 ? '&' : '?' ) + 'q=' + encodeURIComponent( parts[ 0 ].trim() + ( /^[a-z]{2}$/i.test( state ) ? ' ' + state : '' ) ) )
				.then( function ( r ) { if ( ! r.ok ) { throw new Error( r.status ); } return r.json(); } );
		}
		function look() {
			var mine = ++latest;
			find().then( function ( found ) {
				if ( mine !== latest ) { return; }
				items = found;
				on = -1;
				fill( list, found.map( function ( c, i ) { return h( 'li', { id: id + '-' + i, role: 'option', 'aria-selected': 'false', onmousedown: function ( ev ) { ev.preventDefault(); take( i ); } }, c.name ); } ) );
				list.hidden = ! found.length;
				input.setAttribute( 'aria-expanded', found.length ? 'true' : 'false' );
			} ).catch( function () { /* the button says so */ } );
		}
		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			latest++;
			picked = null;
			choose( null );
			if ( input.value.trim().length < 2 ) { items = []; close(); return; }
			timer = setTimeout( look, 200 );
		} );
		input.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Escape' ) { close(); return; }
			if ( list.hidden ) { return; }
			if ( ev.key === 'ArrowDown' || ev.key === 'ArrowUp' ) {
				ev.preventDefault();
				on = on < 0 ? ( ev.key === 'ArrowDown' ? 0 : items.length - 1 ) : ( on + ( ev.key === 'ArrowDown' ? 1 : -1 ) + items.length ) % items.length;
				mark();
			} else if ( ev.key === 'Enter' && on > -1 ) { ev.preventDefault(); take( on ); }
		} );
		input.addEventListener( 'blur', function () { setTimeout( close, 150 ); } );
		return {
			el: h( 'div', { class: 'rm-home__pick' }, input, list ),
			input: input,
			/** The picked city, or the first that fits when the button is pressed without picking one. */
			settle: function () {
				if ( picked ) { return Promise.resolve( picked ); }
				if ( input.value.trim().length < 2 ) { return Promise.reject( new Error( 'Type a city first.' ) ); }
				clearTimeout( timer );
				latest++;
				return find().catch( function () { throw new Error( 'We couldn’t look that up. Please try again.' ); } ).then( function ( found ) {
					if ( ! found.length ) { throw new Error( 'We don’t have a page for that city yet. Try one nearby.' ); }
					items = found;
					take( 0 );
					return picked;
				} );
			}
		};
	}

	/* ---------- The forms ---------- */

	var forms = {
		own: function ( el ) {
			function start( focus ) { Door.ask( el, { from: FROM + '_own', focus: focus, below: fine( FREE ) }, function ( v ) { log( v ); step( v ); } ); }
			function step( v ) {
				Door.email( el, v, function ( box ) {
					D.signIn( box, { focus: true, context: { from: FROM + '_own' }, done: function () { location.href = cfg.url + '#homes'; } } );
				}, function () { start( true ); } );
			}
			start( false );
		},

		buy: function ( el ) {
			var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
			function select( label, options ) { return h( 'select', { 'aria-label': label }, options.map( function ( o ) { return h( 'option', { value: o[ 0 ] }, o[ 1 ] ); } ) ); }
			var beds = select( 'Bedrooms', cfg.beds ), baths = select( 'Bathrooms', cfg.baths );
			var max = h( 'input', { type: 'text', autocomplete: 'off', maxlength: '14', 'aria-label': 'Highest price', placeholder: 'Highest price' } );
			var city = cityBox( 'City to compare', function () { problem.textContent = ''; } );
			var go = h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Compare cities' );
			/** 450000, $450,000, 450k or 1.2m. Under 10,000 means thousands, as on the dashboard. */
			function price() {
				var m = max.value.replace( /[$,\s]/g, '' ).match( /^(\d*\.?\d+)([km]?)$/i );
				if ( ! m ) { return max.value.trim() ? NaN : 0; }
				var n = Number( m[ 1 ] ) * ( { k: 1e3, m: 1e6 }[ m[ 2 ].toLowerCase() ] || 1 );
				return Math.round( ! m[ 2 ] && n < 10000 ? n * 1000 : n );
			}
			var form = h( 'form', { onsubmit: function ( ev ) {
				ev.preventDefault();
				problem.textContent = '';
				var top = price();
				if ( isNaN( top ) ) { problem.textContent = 'Type a price like 500,000, or leave it empty.'; max.focus(); return; }
				go.disabled = true;
				city.settle().then( function ( c ) {
					var wish = { beds: beds.value, baths: baths.value, max: top, city: { id: c.id, name: c.name }, at: Date.now() };
					try { sessionStorage.setItem( 'revnmWish', JSON.stringify( wish ) ); } catch ( e ) { /* the dashboard asks for it again */ }
					Door.count( 'home', FROM + '_buy' );
					step( c );
				} ).catch( function ( e ) { problem.textContent = e.message; city.input.focus(); } ).then( function () { go.disabled = false; } );
			} }, h( 'div', { class: 'rm-home__wish' }, beds, baths, max ), h( 'div', { class: 'dos-acct__row' }, city.el, go ), problem );
			function start() { fill( el, h( 'div', { class: 'dos-acct-form' }, form ), fine( FREE + ' You can add more cities there.' ) ); }
			function step( c ) {
				var box = h( 'div', { class: 'dos-acct-form' } );
				fill( el, h( 'p', {}, 'Prices for this home in ', h( 'strong', {}, c.name ), ' are one step away. Where should we send your sign-in code?' ), box, link( 'Change the home or city', start ) );
				D.signIn( box, { focus: true, context: { from: FROM + '_buy' }, done: function () { location.href = cfg.url + '#next'; } } );
			}
			start();
		},

		follow: function ( el ) {
			var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
			function visit( c ) { Door.count( 'city', FROM + '_follow' ); location.href = c.url; }
			var city = cityBox( 'Type a city', function ( c ) { problem.textContent = ''; if ( c && ! settling ) { visit( c ); } } );
			var settling = false;
			fill( el, h( 'div', { class: 'dos-acct-form' }, h( 'form', { onsubmit: function ( ev ) {
				ev.preventDefault();
				settling = true;
				city.settle().then( visit ).catch( function ( e ) { problem.textContent = e.message; city.input.focus(); } ).then( function () { settling = false; } );
			} }, h( 'div', { class: 'dos-acct__row' }, city.el, h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'See the market' ) ), problem ) ), fine( 'City reports are open to everyone. No account needed.' ) );
		}
	};

	/** The site's own list of searched addresses, which the old search box filled. It never holds up the visitor. */
	function log( v ) {
		if ( ! cfg.log ) { return; }
		var body = Object.assign( {}, v.place || { q: v.text }, { page: location.pathname, ref: ( document.referrer || '' ).slice( 0, 255 ) } );
		fetch( cfg.log, { method: 'POST', credentials: 'omit', keepalive: true, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( body ) } ).catch( function () {} );
	}

	function visitor() {
		if ( visitor.done ) { return; }
		visitor.done = true;
		root.querySelectorAll( '[data-form]' ).forEach( function ( el ) { forms[ el.getAttribute( 'data-form' ) ]( el ); } );
	}

	/* ---------- Members ---------- */

	function member() {
		var el = root.querySelector( '.rm-home__in' );
		function hero( line, cards, buttons ) {
			fill( el, h( 'h2', { class: 'rm-home__hi' }, 'Welcome back' ), h( 'p', { class: 'rm-home__lead' }, line ), cards.length ? h( 'div', { class: 'rm-home__mine' }, cards ) : null, h( 'div', { class: 'rm-home__go' }, buttons ) );
		}
		function button( text, hash, quiet ) { return h( 'a', { class: 'dos-acct-btn' + ( quiet ? ' dos-acct-btn--quiet' : '' ), href: cfg.url + hash }, text ); }
		return D.session().then( function ( s ) {
			// The hint was out of date. session() has already switched the page to the visitor's version.
			if ( ! s.signedIn ) { visitor(); return; }
			return D.api( 'revnm/v1/me/front' ).then( function ( d ) {
				var cards = [];
				if ( d.home ) {
					cards.push( h( 'div', { class: 'rm-home__card' }, h( 'h3', {}, d.home.title ), h( 'p', { class: 'rm-home__kicker' }, d.home.range ? 'Estimated value range' : 'Open it to see its value range' ),
						d.home.range ? h( 'p', { class: 'rm-home__big' }, d.home.range ) : null,
						h( 'p', { class: 'rm-home__small' }, [ d.home.confidence ? d.home.confidence + ' confidence' : '', d.home.speed ? 'homes like it: ' + d.home.speed + ' market' : '' ].filter( Boolean ).join( ' · ' ) ) ) );
				}
				if ( d.city ) {
					cards.push( h( 'div', { class: 'rm-home__card' }, h( 'h3', {}, d.city.url ? h( 'a', { href: d.city.url }, d.city.name ) : d.city.name ),
						d.city.median ? h( 'p', { class: 'rm-home__kicker' }, d.city.asking ? 'Median asking price' : 'Median sale price' ) : null,
						h( 'p', { class: d.city.median ? 'rm-home__big' : 'rm-home__small' }, d.city.median || 'No numbers right now' ),
						h( 'p', { class: 'rm-home__small' }, d.city.change || d.city.sold ) ) );
				}
				hero( cards.length ? 'Here are your latest numbers.' : 'Your dashboard is empty so far. Add your home to see its value range, or follow a city.', cards, [
					button( 'Open my dashboard', '' ),
					d.home ? ( d.next ? null : button( 'Plan my next home', '#next', true ) ) : button( 'Add my home', '#homes', true )
				] );
			} );
		} ).catch( function () { hero( 'Your numbers could not be loaded here.', [], [ button( 'Open my dashboard', '' ) ] ); } );
	}

	function boot() {
		if ( ! D.member() ) { visitor(); return; }
		if ( FROM === 'home' ) { member(); return; }
		root.querySelectorAll( '[data-form=follow]' ).forEach( forms.follow );
	}
	// City Search's script may load after this one.
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', boot ); } else { setTimeout( boot, 0 ); }
}() );
