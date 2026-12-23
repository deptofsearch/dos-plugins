/* Price range slider above the listings grid. The grid is paged on the server, so releasing a handle reloads the
   grid from the server with fsbo_min / fsbo_max in the URL and swaps the results in place. No dependencies. */
( function () {
	'use strict';

	function format( template, a, b ) {
		var args = [ a, b ];
		return template.replace( /%(?:(\d)\$)?s/g, function ( match, n ) {
			return String( args[ n ? n - 1 : 0 ] );
		} );
	}

	// $350K, $1M, $1.25M
	function money( n ) {
		if ( n >= 1000000 ) {
			return '$' + parseFloat( ( n / 1000000 ).toFixed( 2 ) ) + 'M';
		}
		if ( n >= 1000 ) {
			// Floor, so the lowest home's price never reads higher than it is ($129,600 is "$129K").
			return '$' + Math.floor( n / 1000 ) + 'K';
		}
		return '$' + n;
	}

	function init( box ) {
		var stops;
		try {
			stops = JSON.parse( box.getAttribute( 'data-stops' ) );
		} catch ( e ) {
			return;
		}
		var grid = box.closest( '[data-fsbo-grid]' );
		var results = grid && grid.querySelector( '.fsbo-results' );
		if ( ! grid || ! results || stops.length < 3 ) {
			return;
		}
		var lo = box.querySelector( '.fsbo-range-min' );
		var hi = box.querySelector( '.fsbo-range-max' );
		var range = box.querySelector( '.fsbo-range' );
		var value = box.querySelector( '.fsbo-filter-value' );
		var count = box.querySelector( '.fsbo-filter-count' );
		var last = stops.length - 1;
		var label = function ( name, fallback ) {
			return box.getAttribute( 'data-label-' + name ) || fallback;
		};

		lo.value = box.getAttribute( 'data-lo' ) || 0;
		hi.value = box.getAttribute( 'data-hi' ) || last;

		// Keep at least one step between the handles; refresh the label, aria text and track fill.
		function show( moved ) {
			var a = parseInt( lo.value, 10 );
			var b = parseInt( hi.value, 10 );
			if ( a >= b ) {
				if ( moved === lo ) {
					a = b - 1;
					lo.value = a;
				} else {
					b = a + 1;
					hi.value = b;
				}
			}
			var any = a === 0 && b === last;
			value.textContent = any
				? label( 'any', 'Any price' )
				: b === last
				? format( label( 'min', '%s and up' ), money( stops[ a ] ) )
				: format( label( 'range', '%1$s – %2$s' ), money( stops[ a ] ), money( stops[ b ] ) );
			lo.setAttribute( 'aria-valuetext', money( stops[ a ] ) );
			hi.setAttribute( 'aria-valuetext', b === last ? label( 'any', 'Any price' ) : money( stops[ b ] ) );
			range.style.setProperty( '--fsbo-lo', ( a / last ) * 100 + '%' );
			range.style.setProperty( '--fsbo-hi', ( b / last ) * 100 + '%' );
			return { a: a, b: b };
		}

		function urlFor( a, b ) {
			var url = new URL( window.location.href );
			url.searchParams.delete( 'fsbo_page' );
			url.searchParams.delete( 'fsbo_min' );
			url.searchParams.delete( 'fsbo_max' );
			if ( a > 0 ) {
				url.searchParams.set( 'fsbo_min', stops[ a ] );
			}
			if ( b < last ) {
				url.searchParams.set( 'fsbo_max', stops[ b ] );
			}
			return url.toString();
		}

		// Released: ask the server for this grid with the new bounds and swap the results in.
		function load( moved ) {
			var now = show( moved );
			var url = urlFor( now.a, now.b );
			// Shared with the speed buttons on the market speed page, so whichever was used last wins.
			var mine = grid.fsboTicket = ( grid.fsboTicket || 0 ) + 1;
			var focused = document.activeElement;
			var shownCount = count ? count.textContent : '';
			results.setAttribute( 'aria-busy', 'true' );
			if ( count ) {
				count.textContent = label( 'loading', 'Loading…' );
			}
			fetch( url, { credentials: 'same-origin' } ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'status ' + response.status );
				}
				return response.text();
			} ).then( function ( text ) {
				if ( mine !== grid.fsboTicket ) {
					return;
				}
				var doc = new DOMParser().parseFromString( text, 'text/html' );
				var fresh = doc.querySelector( '[data-fsbo-grid="' + grid.getAttribute( 'data-fsbo-grid' ) + '"]' );
				var next = fresh && fresh.querySelector( '.fsbo-results' );
				if ( ! next ) {
					throw new Error( 'grid missing' );
				}
				results.innerHTML = next.innerHTML;
				// Swapped-in cards are on screen now: load their photos at once instead of waiting on lazy loading.
				Array.prototype.forEach.call( results.querySelectorAll( 'img[loading="lazy"]' ), function ( img ) {
					img.loading = 'eager';
				} );
				// Other controls that depend on the price range (the market speed page's counts and links).
				Array.prototype.forEach.call( grid.querySelectorAll( '[data-fsbo-live]' ), function ( part ) {
					var twin = fresh.querySelector( '[data-fsbo-live="' + part.getAttribute( 'data-fsbo-live' ) + '"]' );
					if ( twin ) {
						part.replaceWith( document.importNode( twin, true ) );
					}
				} );
				var nextCount = fresh.querySelector( '.fsbo-filter-count' );
				if ( count && nextCount ) {
					count.textContent = nextCount.textContent;
				}
				results.removeAttribute( 'aria-busy' );
				try {
					window.history.replaceState( null, '', url );
				} catch ( e ) {}
				if ( focused && focused.focus ) {
					focused.focus();
				}
			} ).catch( function () {
				if ( mine !== grid.fsboTicket ) {
					return;
				}
				if ( count ) {
					count.textContent = shownCount;
				}
				results.removeAttribute( 'aria-busy' );
				// No script-side swap possible: let the browser load the filtered page.
				window.location.assign( url );
			} );
		}

		lo.addEventListener( 'input', function () {
			show( lo );
		} );
		hi.addEventListener( 'input', function () {
			show( hi );
		} );
		lo.addEventListener( 'change', function () {
			load( lo );
		} );
		hi.addEventListener( 'change', function () {
			load( hi );
		} );
		box.hidden = false;
		show( null );
	}

	function start() {
		Array.prototype.forEach.call( document.querySelectorAll( '.fsbo-filter' ), init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
