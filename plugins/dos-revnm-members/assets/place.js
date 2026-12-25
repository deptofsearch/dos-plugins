/* State pages: folds the table of cities, filters both lists and sorts the table. Without it, every city shows. */
( function () {
	'use strict';

	document.querySelectorAll( '[data-revnm-cities]' ).forEach( function ( root ) {
		var ROWS = Number( root.getAttribute( 'data-revnm-cities' ) );
		var tools = root.querySelector( '.rm-place__tools' ), more = root.querySelector( '.rm-place__more' );
		var none = root.querySelector( '.rm-place__none' ), small = root.querySelector( '.rm-place__small' );
		var body = root.querySelector( 'tbody' ), input = root.querySelector( '.rm-place__tools input' );
		var rows = body ? Array.prototype.slice.call( body.rows ) : [];
		var names = Array.prototype.slice.call( root.querySelectorAll( '.rm-home__states li' ) );
		var all = ! more;

		function plain( s ) { return s.toLowerCase().normalize( 'NFD' ).replace( /[^a-z0-9 ]/g, '' ).trim(); }
		function draw() {
			var q = input ? plain( input.value ) : '', shown = 0;
			rows.forEach( function ( r ) {
				var fits = ! q || plain( r.cells[ 0 ].textContent ).indexOf( q ) > -1;
				r.hidden = ! fits || ( ! q && ! all && shown >= ROWS );
				if ( fits ) { shown++; }
			} );
			names.forEach( function ( li ) {
				li.hidden = !! q && plain( li.textContent ).indexOf( q ) < 0;
				if ( ! li.hidden ) { shown++; }
			} );
			if ( more ) { more.hidden = all || !! q; }
			if ( small && input ) { small.open = q ? !! small.querySelector( 'li:not([hidden])' ) : small.open && ! small.dataset.byFilter; small.dataset.byFilter = q ? '1' : ''; }
			none.hidden = ! q || shown > 0;
		}

		if ( tools ) { tools.hidden = false; }
		if ( input ) { input.addEventListener( 'input', draw ); }
		if ( more ) {
			more.querySelector( 'button' ).addEventListener( 'click', function () {
				var next = rows[ ROWS ];
				all = true;
				draw();
				if ( next ) { next.querySelector( 'a' ).focus(); }
			} );
		}
		root.querySelectorAll( '[data-sort]' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				var by = b.getAttribute( 'data-sort' );
				root.querySelectorAll( '[data-sort]' ).forEach( function ( x ) { x.setAttribute( 'aria-pressed', x === b ? 'true' : 'false' ); } );
				rows.sort( function ( x, y ) {
					return by === 'a' ? x.cells[ 0 ].textContent.localeCompare( y.cells[ 0 ].textContent ) : by === 'p' ? y.dataset.p - x.dataset.p : x.dataset.n - y.dataset.n;
				} ).forEach( function ( r ) { body.appendChild( r ); } );
				draw();
			} );
		} );
		draw();
	} );
}() );
