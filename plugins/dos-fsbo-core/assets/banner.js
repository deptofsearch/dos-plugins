/* The "free to list" bar: show it unless it was closed in the last 30 days, keep the page's end clear of it. */
( function () {
	'use strict';

	var KEY = 'fsbo_banner_closed';
	var DAYS = 30;
	var bar = document.querySelector( '.fsbo-banner' );
	if ( ! bar ) {
		return;
	}

	function closedRecently() {
		try {
			var at = parseInt( window.localStorage.getItem( KEY ), 10 );
			return at > 0 && Date.now() - at < DAYS * 86400000;
		} catch ( e ) {
			return false;
		}
	}

	// Page bottom padding equal to the bar's height, so footer links and "back to top" stay reachable.
	function pad() {
		document.body.style.paddingBottom = bar.hidden ? '' : bar.offsetHeight + 'px';
	}

	if ( closedRecently() ) {
		return;
	}
	bar.hidden = false;
	document.body.classList.add( 'fsbo-has-banner' );
	pad();
	window.addEventListener( 'resize', pad );

	bar.querySelector( '.fsbo-banner-close' ).addEventListener( 'click', function () {
		bar.hidden = true;
		document.body.classList.remove( 'fsbo-has-banner' );
		pad();
		try {
			window.localStorage.setItem( KEY, String( Date.now() ) );
		} catch ( e ) {}
	} );
}() );
