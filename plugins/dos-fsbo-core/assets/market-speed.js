/* Homes by market speed: picking a speed or a sort swaps the results in place instead of reloading the page. The speed
   buttons are plain links and the sort is a plain form, so both still work without this file. No dependencies. */
( function () {
	'use strict';

	function load( grid, url, focusId ) {
		var results = grid.querySelector( '.fsbo-results' );
		// Shared with the price slider, so whichever was used last wins.
		var mine = grid.fsboTicket = ( grid.fsboTicket || 0 ) + 1;
		results.setAttribute( 'aria-busy', 'true' );
		window.fetch( url, { credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'status ' + response.status );
			}
			return response.text();
		} ).then( function ( text ) {
			if ( mine !== grid.fsboTicket ) {
				return;
			}
			var fresh = new DOMParser().parseFromString( text, 'text/html' ).querySelector( '[data-fsbo-grid="speed"]' );
			var next = fresh && fresh.querySelector( '.fsbo-results' );
			if ( ! next ) {
				throw new Error( 'grid missing' );
			}
			results.innerHTML = next.innerHTML;
			Array.prototype.forEach.call( results.querySelectorAll( 'img[loading="lazy"]' ), function ( img ) {
				img.loading = 'eager';
			} );
			Array.prototype.forEach.call( grid.querySelectorAll( '[data-fsbo-live]' ), function ( part ) {
				var twin = fresh.querySelector( '[data-fsbo-live="' + part.getAttribute( 'data-fsbo-live' ) + '"]' );
				if ( twin ) {
					part.replaceWith( document.importNode( twin, true ) );
				}
			} );
			var count = grid.querySelector( '.fsbo-filter-count' );
			var nextCount = fresh.querySelector( '.fsbo-filter-count' );
			if ( count && nextCount ) {
				count.textContent = nextCount.textContent;
			}
			results.removeAttribute( 'aria-busy' );
			window.history.replaceState( null, '', url );
			var focus = document.getElementById( focusId );
			if ( focus ) {
				focus.focus( { preventScroll: true } );
			}
		} ).catch( function () {
			if ( mine === grid.fsboTicket ) {
				window.location.assign( url );
			}
		} );
	}

	function init() {
		var grid = document.querySelector( '[data-fsbo-grid="speed"]' );
		if ( ! grid || ! window.fetch || ! window.DOMParser ) {
			return;
		}
		grid.addEventListener( 'click', function ( event ) {
			var tab = event.target.closest( '.fsbo-speedtab' );
			if ( ! tab || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}
			event.preventDefault();
			load( grid, tab.href, tab.id );
		} );
		grid.addEventListener( 'change', function ( event ) {
			if ( 'fsbo_sort' !== event.target.name ) {
				return;
			}
			var url = new URL( window.location.href );
			url.searchParams.delete( 'fsbo_page' );
			url.searchParams.set( 'fsbo_sort', event.target.value );
			load( grid, url.toString(), event.target.id );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
