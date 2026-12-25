/*
 * DoS Accounts: opening the member's header menu, signing out from it, and the button that stands in
 * the header on small screens.
 */
( function () {
	'use strict';

	var cfg = window.DosAccountsMenu || {};
	var root = document.documentElement;

	document.querySelectorAll( '.dos-acct-menu--in' ).forEach( function ( item ) {
		var button = item.querySelector( '.dos-acct-menu__open' );
		button.setAttribute( 'role', 'button' );
		function open( on ) { button.setAttribute( 'aria-expanded', on ? 'true' : 'false' ); }
		button.addEventListener( 'click', function ( ev ) { ev.preventDefault(); open( button.getAttribute( 'aria-expanded' ) !== 'true' ); } );
		button.addEventListener( 'keydown', function ( ev ) { if ( ev.key === ' ' ) { ev.preventDefault(); button.click(); } } );
		item.addEventListener( 'keydown', function ( ev ) {
			if ( ev.key === 'Escape' && button.getAttribute( 'aria-expanded' ) === 'true' ) { open( false ); button.focus(); }
		} );
		item.addEventListener( 'focusout', function ( ev ) { if ( ev.relatedTarget && ! item.contains( ev.relatedTarget ) ) { open( false ); } } );
		document.addEventListener( 'click', function ( ev ) { if ( ! item.contains( ev.target ) || ev.target.closest( '.dos-acct-menu__list a' ) ) { open( false ); } } );
	} );

	// Which button a sign-up came from. The account page reads it once.
	document.addEventListener( 'click', function ( ev ) {
		var link = ev.target.closest && ev.target.closest( '[data-dos-from]' );
		if ( ! link ) { return; }
		try { sessionStorage.setItem( 'dosAcctFrom', link.getAttribute( 'data-dos-from' ) ); } catch ( e ) { /* private mode: it counts as the account page */ }
	}, true );

	document.querySelectorAll( '[data-dos-signout]' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			button.disabled = true;
			fetch( cfg.ajax + '?action=dos_accounts_session', { credentials: 'same-origin', cache: 'no-store' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( s ) {
					return s.signedIn ? fetch( cfg.rest + 'dos-accounts/v1/sign-out', { method: 'POST', credentials: 'same-origin', headers: { 'X-DoS-Member': '1', 'X-WP-Nonce': s.nonce } } ).then( function ( r ) { if ( ! r.ok ) { throw new Error( r.status ); } } ) : null;
				} )
				.then( function () { location.href = '/'; } )
				.catch( function () { button.disabled = false; button.textContent = 'Could not sign out. Try again'; } );
		} );
	} );

	/* ---------- Small screens ---------- */

	var before = cfg.before ? document.querySelector( cfg.before ) : null;
	if ( ! before ) { return; }
	[ [ '.dos-acct-menu--cta a', 'out' ], [ '.dos-acct-menu__phone', 'in' ] ].forEach( function ( pair ) {
		var source = document.querySelector( pair[ 0 ] );
		if ( ! source ) { return; }
		var link = source.cloneNode( true );
		link.hidden = false;
		link.textContent = source.textContent;
		link.className = 'dos-acct-phone dos-acct-phone--' + pair[ 1 ];
		before.parentNode.insertBefore( link, before );
	} );
	/*
	 * The theme shows its menu icon exactly when the menu is folded away, whatever its breakpoint is.
	 * An icon placed over the header gets the button beside it, and the logo gives way to both.
	 */
	var logo = cfg.beside ? document.querySelector( cfg.beside ) : null;
	function fold() {
		var style = getComputedStyle( before );
		var on = style.display !== 'none';
		root.classList.toggle( 'dos-acct-folded', on );
		if ( logo ) { logo.style.maxWidth = ''; }
		if ( ! on || style.position !== 'absolute' ) { return; }
		document.querySelectorAll( '.dos-acct-phone' ).forEach( function ( link ) {
			link.style.removeProperty( 'display' );
			if ( ! link.offsetWidth ) { return; }
			link.style.position = 'absolute';
			link.style.left = ( before.offsetLeft - link.offsetWidth - 12 ) + 'px';
			link.style.top = ( before.offsetTop + ( before.offsetHeight - link.offsetHeight ) / 2 ) + 'px';
			if ( ! logo ) { return; }
			var room = link.getBoundingClientRect().left - logo.getBoundingClientRect().left - 12;
			// On the narrowest phones the logo keeps its room, and the menu still has the link.
			if ( room < 140 ) { link.style.setProperty( 'display', 'none', 'important' ); } else { logo.style.maxWidth = room + 'px'; }
		} );
	}
	fold();
	// Signing in on the page swaps one button for the other.
	new MutationObserver( fold ).observe( root, { attributes: true, attributeFilter: [ 'class' ] } );
	window.addEventListener( 'resize', fold );
	window.addEventListener( 'load', fold );
	if ( document.fonts && document.fonts.ready ) { document.fonts.ready.then( fold ); }
}() );
