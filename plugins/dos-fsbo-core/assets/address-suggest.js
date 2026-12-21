/*
 * Google address suggestions on the home value forms, through DoS - City Search (2.2.0+), which owns
 * the Google key, loading, billing session and fallback. Loaded only when City Search's address mode
 * is on; without it the forms stay plain. Picking an address fills street, unit, city and ZIP.
 * The full form also takes the address the homepage box carried over (sessionStorage, never the URL).
 */
( function () {
	'use strict';

	function fill( form, d ) {
		var values = { street: d.street, unit: d.unit, city: d.postal_city || d.city, zip: ( d.zip || '' ).slice( 0, 5 ) };
		Object.keys( values ).forEach( function ( name ) {
			var input = form.querySelector( '[name="' + name + '"]' );
			if ( input ) {
				input.value = values[ name ] || '';
			}
		} );
	}

	function complete( form ) {
		return [ 'street', 'city', 'zip' ].every( function ( name ) {
			var input = form.querySelector( '[name="' + name + '"]' );
			return input && input.value;
		} );
	}

	function setUp() {
		var api = window.dosCitySearch;
		if ( ! api || ! api.on ) {
			return;
		}
		var forms = document.querySelectorAll( 'form.fsbo-hv-address, form.fsbo-hv-compact' );
		Array.prototype.forEach.call( forms, function ( form ) {
			var street = form.querySelector( '[name="street"]' );
			if ( ! street ) {
				return;
			}
			api.attach( street, function ( d ) {
				fill( form, d );
				// The visitor checks the unit and presses the button; a pick never spends a lookup by itself.
				var unit = form.querySelector( '[name="unit"]' );
				var button = form.querySelector( 'button[type="submit"]' );
				( d.unit || ! unit ? button : unit ).focus();
			} );
		} );

		// The homepage box handed over an address it already looked up in Google: start the estimate,
		// as a prefilled visit from this site does, unless Turnstile needs the visitor first.
		var full = document.querySelector( 'form.fsbo-hv-address' );
		var handed = full && api.takeHandoff ? api.takeHandoff() : null;
		if ( ! handed ) {
			return;
		}
		fill( full, handed );
		if ( ! complete( full ) ) {
			return;
		}
		var cfg = window.fsboHomeValue || {};
		if ( cfg.turnstile ) {
			full.querySelector( 'button[type="submit"]' ).focus();
		} else if ( full.requestSubmit ) {
			full.requestSubmit();
		} else {
			full.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		}
	}

	// Footer scripts have all run by DOMContentLoaded, so home-value.js is listening by then.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', setUp );
	} else {
		setUp();
	}
}() );
