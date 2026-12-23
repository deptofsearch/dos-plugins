/* Going from one home to the next. On a grid: remember which list the visitor clicked a home in. On a home's page:
   ask the server for the previous and next home in that list and update the links. No dependencies. */
( function () {
	'use strict';

	var KEY = 'fsboList';

	function remember( event ) {
		var card = event.target.closest && event.target.closest( '.fsbo-card-link' );
		var grid = card && card.closest( '[data-fsbo-grid]' );
		if ( ! grid ) {
			return;
		}
		// Read at click time: the price slider changes the URL without reloading the page.
		var query = new URL( window.location.href ).searchParams;
		var priced = !! grid.querySelector( '.fsbo-filter' );
		// The market speed page: its filter and sort, as shown.
		var bar = grid.querySelector( '.fsbo-speedbar' );
		try {
			window.sessionStorage.setItem( KEY, JSON.stringify( {
				city: grid.getAttribute( 'data-fsbo-city' ) || '',
				min: ( priced && query.get( 'fsbo_min' ) ) || '',
				max: ( priced && query.get( 'fsbo_max' ) ) || '',
				speed: bar ? bar.getAttribute( 'data-speed' ) : '',
				sort: bar ? bar.getAttribute( 'data-sort' ) : '',
				url: window.location.href.split( '#' )[ 0 ]
			} ) );
		} catch ( e ) {}
	}

	function recall() {
		try {
			return JSON.parse( window.sessionStorage.getItem( KEY ) ) || {};
		} catch ( e ) {
			return {};
		}
	}

	// Swap only when something changed, so an up-to-date page doesn't flicker.
	function put( box, html ) {
		var fresh = document.createElement( 'template' );
		fresh.innerHTML = html;
		if ( fresh.innerHTML !== box.innerHTML ) {
			box.innerHTML = html;
		}
	}

	function refresh( bar ) {
		var next = document.querySelector( '.fsbo-browse-next' );
		var list = recall();
		var narrowed = !! ( list.city || list.min || list.max || list.speed || list.sort );
		// The route may already carry a query (?rest_route=…) on sites without pretty links.
		var url = new URL( bar.getAttribute( 'data-fsbo-browse' ), window.location.href );
		[ 'city', 'min', 'max', 'speed', 'sort' ].forEach( function ( name ) {
			if ( list[ name ] ) {
				url.searchParams.set( name, list[ name ] );
			}
		} );

		// The page holds the whole site's order. Coming from a narrower list, hide those links until the right ones are in.
		function busy( on ) {
			[ bar, next ].forEach( function ( box ) {
				if ( box ) {
					box.classList.toggle( 'fsbo-browse--busy', on );
				}
			} );
		}
		var timer = null;
		if ( narrowed ) {
			busy( true );
			timer = window.setTimeout( function () {
				busy( false );
			}, 4000 );
		}

		window.fetch( url.toString(), { credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'status ' + response.status );
			}
			return response.json();
		} ).then( function ( data ) {
			put( bar, data.bar );
			if ( next ) {
				put( next, data.next );
			}
			if ( data.sameList && list.url ) {
				Array.prototype.forEach.call( document.querySelectorAll( '[data-fsbo-back]' ), function ( link ) {
					link.href = list.url;
				} );
			}
		} ).catch( function () {} ).then( function () {
			window.clearTimeout( timer );
			busy( false );
		} );
	}

	function init() {
		document.addEventListener( 'click', remember, true );
		var bar = document.querySelector( '[data-fsbo-browse]' );
		if ( bar && window.fetch ) {
			refresh( bar );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
