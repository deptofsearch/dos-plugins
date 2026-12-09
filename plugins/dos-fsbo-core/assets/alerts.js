/* New-home alert sign-up forms: post JSON to fsbo/v1/alerts/subscribe and narrow the city list as you type. No dependencies. */
( function () {
	'use strict';

	var cfg = window.fsboAlerts;
	if ( ! cfg ) {
		return;
	}

	function init( form ) {
		var status = form.querySelector( '[data-fsbo-alerts-status]' );
		var filter = form.querySelector( '[data-fsbo-alerts-filter]' );

		function say( kind, text ) {
			status.textContent = text;
			status.className = 'fsbo-form-status' + ( kind ? ' fsbo-notice-' + kind : '' );
		}

		if ( filter ) {
			// Without script the list just shows in full; with it, the box narrows the list as you type.
			filter.parentNode.hidden = false;
			filter.addEventListener( 'input', function () {
				var needle = filter.value.trim().toLowerCase();
				Array.prototype.forEach.call( form.querySelectorAll( '.fsbo-alerts-list li' ), function ( item ) {
					item.hidden = '' !== needle && -1 === item.getAttribute( 'data-name' ).indexOf( needle );
				} );
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var button = form.querySelector( 'button[type="submit"]' );
			var data = { cities: [], source: window.location.pathname.slice( 0, 190 ) };
			new FormData( form ).forEach( function ( value, key ) {
				if ( 'cities[]' === key ) {
					data.cities.push( value );
				} else {
					data[ key ] = value;
				}
			} );
			if ( ! data.name || ! data.email ) {
				say( 'error', 'Enter your name and email.' );
				return;
			}
			if ( ! data.cities.length ) {
				say( 'error', 'Choose at least one city.' );
				return;
			}
			say( '', 'Working…' );
			button.disabled = true;
			fetch( cfg.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( data ) } ).then( function ( response ) {
				return response.json().catch( function () {
					return {};
				} ).then( function ( body ) {
					if ( response.ok ) {
						say( 'ok', body.message || 'Check your email to confirm.' );
						form.reset();
					} else {
						say( 'error', body.message || 'Something went wrong. Please try again.' );
					}
				} );
			} ).catch( function () {
				say( 'error', 'Something went wrong. Please try again.' );
			} ).then( function () {
				button.disabled = false;
				// Cloudflare's token is single use.
				var box = form.querySelector( '.cf-turnstile' );
				if ( box && window.turnstile && cfg.turnstile ) {
					try {
						window.turnstile.reset( box );
					} catch ( e ) {}
				}
			} );
		} );
	}

	function start() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-fsbo-alerts]' ), init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
