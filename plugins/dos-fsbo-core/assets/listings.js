/* Public pages: gallery swap, login/register tabs, and the inquiry form. No dependencies. */
( function () {
	'use strict';

	/* Gallery: the cover is large; a thumbnail click swaps it. With more than one photo, arrow
	   buttons on the photo, the keyboard's left/right keys and a swipe step through them (wrapping
	   around), with a "2 / 5" counter. Without script the thumbnails are plain links to the large image. */
	var CHEVRON = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5l-7 7 7 7"/></svg>';

	function initGallery( gallery ) {
		var main = gallery.querySelector( '.fsbo-gallery-image' );
		var frame = gallery.querySelector( '.fsbo-gallery-main' );
		var links = gallery.querySelectorAll( '.fsbo-gallery-thumbs a' );
		if ( ! main || ! frame || ! links.length ) {
			return;
		}
		var current = 0;
		var counter = null;
		var preloaded = {};

		function preload( index ) {
			var link = links[ index ];
			var src = link && ( link.getAttribute( 'data-fsbo-large' ) || link.href );
			if ( src && ! preloaded[ src ] ) {
				preloaded[ src ] = true;
				( new Image() ).src = src;
			}
		}

		function show( index ) {
			var count = links.length;
			index = ( ( index % count ) + count ) % count;
			var link = links[ index ];
			main.removeAttribute( 'srcset' );
			main.removeAttribute( 'sizes' );
			main.src = link.getAttribute( 'data-fsbo-large' ) || link.href;
			main.alt = link.getAttribute( 'data-fsbo-alt' ) || '';
			Array.prototype.forEach.call( links, function ( other ) {
				other.removeAttribute( 'aria-current' );
			} );
			link.setAttribute( 'aria-current', 'true' );
			current = index;
			if ( counter ) {
				counter.textContent = ( index + 1 ) + ' / ' + count;
			}
			preload( index + 1 < count ? index + 1 : 0 );
			preload( index - 1 >= 0 ? index - 1 : count - 1 );
		}

		Array.prototype.forEach.call( links, function ( link, index ) {
			link.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				show( index );
			} );
		} );

		if ( links.length < 2 ) {
			return;
		}

		function arrow( direction ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'fsbo-gallery-arrow fsbo-gallery-arrow--' + direction;
			button.setAttribute( 'aria-label', 'prev' === direction ? 'Previous photo' : 'Next photo' );
			button.innerHTML = CHEVRON;
			button.addEventListener( 'click', function () {
				show( current + ( 'prev' === direction ? -1 : 1 ) );
			} );
			frame.appendChild( button );
		}
		arrow( 'prev' );
		arrow( 'next' );

		counter = document.createElement( 'span' );
		counter.className = 'fsbo-gallery-count';
		counter.setAttribute( 'aria-live', 'polite' );
		counter.textContent = '1 / ' + links.length;
		frame.appendChild( counter );

		// Left/right keys while the photo (or its arrows) has focus.
		frame.tabIndex = 0;
		frame.setAttribute( 'role', 'group' );
		frame.setAttribute( 'aria-roledescription', 'carousel' );
		frame.setAttribute( 'aria-label', 'Photos. Use the arrow keys to see the next photo.' );
		frame.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowLeft' === event.key || 'ArrowRight' === event.key ) {
				event.preventDefault();
				show( current + ( 'ArrowLeft' === event.key ? -1 : 1 ) );
			}
		} );

		// Swipe on touch screens: a mostly sideways move of 40px or more.
		var startX = null;
		var startY = null;
		frame.addEventListener( 'touchstart', function ( event ) {
			if ( 1 === event.touches.length ) {
				startX = event.touches[ 0 ].clientX;
				startY = event.touches[ 0 ].clientY;
			}
		}, { passive: true } );
		frame.addEventListener( 'touchend', function ( event ) {
			if ( null === startX || ! event.changedTouches.length ) {
				return;
			}
			var dx = event.changedTouches[ 0 ].clientX - startX;
			var dy = event.changedTouches[ 0 ].clientY - startY;
			startX = null;
			if ( Math.abs( dx ) >= 40 && Math.abs( dx ) > Math.abs( dy ) * 1.5 ) {
				show( current + ( dx < 0 ? 1 : -1 ) );
			}
		}, { passive: true } );

		preload( 1 );
		preload( links.length - 1 );
	}

	/* Tabs for the account page: log in and create account. */
	function initTabs( root ) {
		var tabs = root.querySelectorAll( '[role="tab"]' );
		function select( tab ) {
			Array.prototype.forEach.call( tabs, function ( other ) {
				var active = other === tab;
				other.setAttribute( 'aria-selected', active ? 'true' : 'false' );
				other.tabIndex = active ? 0 : -1;
				var panel = document.getElementById( other.getAttribute( 'aria-controls' ) );
				if ( panel ) {
					panel.hidden = ! active;
				}
			} );
		}
		Array.prototype.forEach.call( tabs, function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				select( tab );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				var next = null;
				if ( 'ArrowRight' === event.key ) {
					next = tabs[ ( index + 1 ) % tabs.length ];
				} else if ( 'ArrowLeft' === event.key ) {
					next = tabs[ ( index - 1 + tabs.length ) % tabs.length ];
				}
				if ( next ) {
					event.preventDefault();
					select( next );
					next.focus();
				}
			} );
		} );
		// Both forms show without script; with it, only the tab the server marked selected.
		select( root.querySelector( '[role="tab"][aria-selected="true"]' ) || tabs[ 0 ] );
	}

	/* Public forms (contact the owner, report): post JSON to a REST route and show the answer in place.
	   The contact form adds two things: a signed-in fast path (asked for after load, so cached pages
	   work) and the 6-digit code step for visitors who are not signed in. */
	function initInquiry( form ) {
		var status = form.querySelector( '.fsbo-form-status' );
		var session = form.getAttribute( 'data-fsbo-contact' );
		var nonce = '';
		var pending = null;

		function show( kind, text ) {
			status.textContent = text;
			status.className = 'fsbo-form-status' + ( kind ? ' fsbo-notice-' + kind : '' );
		}

		function post( url, data ) {
			var headers = { 'Content-Type': 'application/json' };
			if ( nonce ) {
				headers[ 'X-WP-Nonce' ] = nonce;
			}
			return fetch( url, { method: 'POST', credentials: 'same-origin', headers: headers, body: JSON.stringify( data ) } ).then( function ( response ) {
				return response.json().catch( function () {
					return {};
				} ).then( function ( body ) {
					return { ok: response.ok, status: response.status, body: body };
				} );
			} );
		}

		function codeStep( on ) {
			var step = form.querySelector( '.fsbo-code-step' );
			if ( ! step ) {
				return;
			}
			step.hidden = ! on;
			Array.prototype.forEach.call( form.querySelectorAll( '.fsbo-guest-fields, .fsbo-message-fields' ), function ( part ) {
				// A signed-in visitor's name and email stay hidden either way.
				part.hidden = on || '1' === part.getAttribute( 'data-signed-in' );
			} );
			if ( on ) {
				form.querySelector( '.fsbo-code-input' ).focus();
			}
		}

		function done( body ) {
			codeStep( false );
			form.reset();
			show( 'ok', body.message || 'Sent.' );
			if ( body.signedIn && body.messagesUrl ) {
				status.appendChild( document.createTextNode( ' ' ) );
				var link = document.createElement( 'a' );
				link.href = body.messagesUrl;
				link.textContent = 'See my messages';
				status.appendChild( link );
				// The code step just signed them in: pick up the session (and a fresh nonce) for next time.
				fetch( session, { credentials: 'same-origin' } ).then( function ( r ) {
					return r.json();
				} ).then( function ( who ) {
					if ( who && who.signedIn ) {
						signedIn( who );
					}
				} ).catch( function () {} );
			}
		}

		// Signed in: no name or email to type.
		function signedIn( who ) {
			{
				nonce = who.nonce;
				var line = form.querySelector( '.fsbo-signed-in' );
				line.textContent = 'Sending as ' + who.name + ' (' + who.email + '). ';
				var out = document.createElement( 'a' );
				out.href = who.signOutUrl;
				out.textContent = 'Not you? Sign out';
				line.appendChild( out );
				line.hidden = false;
			}
			Array.prototype.forEach.call( form.querySelectorAll( '.fsbo-guest-fields input' ), function ( input ) {
				input.required = false;
			} );
			var guest = form.querySelector( '.fsbo-guest-fields' );
			var hint = form.parentNode.querySelector( '.fsbo-guest-hint' );
			if ( guest ) {
				guest.hidden = true;
				guest.setAttribute( 'data-signed-in', '1' );
			}
			if ( hint ) {
				hint.hidden = true;
			}
		}

		if ( session ) {
			fetch( session, { credentials: 'same-origin' } ).then( function ( r ) {
				return r.json();
			} ).then( function ( who ) {
				if ( who && who.signedIn ) {
					signedIn( who );
				}
			} ).catch( function () {} );

			form.querySelector( '.fsbo-code-send' ).addEventListener( 'click', function () {
				var input = form.querySelector( '.fsbo-code-input' );
				var button = this;
				if ( ! /^[0-9]{6}$/.test( input.value.trim() ) ) {
					show( 'error', 'Enter the 6-digit code from your email.' );
					input.focus();
					return;
				}
				button.disabled = true;
				post( pending.confirm, { pending: pending.pending, code: input.value.trim() } ).then( function ( result ) {
					if ( result.ok ) {
						pending = null;
						input.value = '';
						done( result.body );
					} else {
						show( 'error', result.body.message || 'That did not work. Please try again.' );
						if ( 'fsbo_code_expired' === result.body.code || 'fsbo_code_locked' === result.body.code ) {
							codeStep( false );
						}
					}
				} ).catch( function () {
					show( 'error', 'Something went wrong. Please try again.' );
				} ).then( function () {
					button.disabled = false;
				} );
			} );
			form.querySelector( '.fsbo-code-input' ).addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					form.querySelector( '.fsbo-code-send' ).click();
				}
			} );
			form.querySelector( '.fsbo-code-back' ).addEventListener( 'click', function () {
				pending = null;
				codeStep( false );
				show( '', '' );
				form.querySelector( '#fsbo-inq-email' ).focus();
			} );
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var button = form.querySelector( 'button[type="submit"]' );
			var data = {};
			// FormData.forEach, not Array.prototype.forEach over entries(): that is an iterator with no
			// length, so it silently collected nothing and every form posted "{}".
			new FormData( form ).forEach( function ( value, key ) {
				data[ key ] = value;
			} );
			show( '', '' );
			button.disabled = true;

			post( form.getAttribute( 'data-fsbo-inquiry' ), data ).then( function ( result ) {
				if ( 202 === result.status && result.body.needCode ) {
					pending = result.body;
					show( 'ok', result.body.message );
					codeStep( true );
				} else if ( result.ok ) {
					if ( session ) {
						done( result.body );
					} else {
						show( 'ok', result.body.message || 'Sent.' );
						form.reset();
					}
				} else {
					show( 'error', result.body.message || 'Something went wrong. Please try again.' );
				}
			} ).catch( function () {
				show( 'error', 'Something went wrong. Please try again.' );
			} ).then( function () {
				button.disabled = false;
			} );
		} );
	}

	/** Count this page view once. The server skips owners, moderators, bots and repeat visits. */
	function countView() {
		var cfg = window.fsboView;
		if ( ! cfg || ! cfg.url ) {
			return;
		}
		try {
			if ( navigator.sendBeacon && navigator.sendBeacon( cfg.url ) ) {
				return;
			}
		} catch ( e ) {}
		if ( window.fetch ) {
			fetch( cfg.url, { method: 'POST', keepalive: true, credentials: 'same-origin' } ).catch( function () {} );
		}
	}

	function init() {
		countView();
		Array.prototype.forEach.call( document.querySelectorAll( '[data-fsbo-gallery]' ), initGallery );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-fsbo-tabs]' ), initTabs );
		Array.prototype.forEach.call( document.querySelectorAll( '[data-fsbo-inquiry]' ), initInquiry );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
