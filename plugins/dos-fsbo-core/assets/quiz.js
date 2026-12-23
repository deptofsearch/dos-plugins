/* The "Can I do this myself?" seller quiz. The questions, results and tips are already in the page
   (class-quiz.php); this steps through them, scores the answers and posts the email form.
   FSBOQuiz.score() mirrors Quiz::score() in PHP and is pure, so tests can run both. */
( function ( root ) {
	'use strict';

	/* points: ten numbers, 0 to 2, in question order. legal: whether a legal situation applies. */
	function score( points, legal ) {
		var total = points.reduce( function ( sum, n ) { return sum + n; }, 0 );
		var result = legal ? 'd' : ( total >= 15 ? 'a' : ( total >= 8 ? 'b' : 'c' ) );
		function worth( n ) {
			return points.map( function ( p, i ) { return p === n ? i + 1 : 0; } ).filter( Boolean );
		}
		var tips = worth( 0 );
		if ( ! tips.length && 'b' === result ) {
			tips = worth( 1 );
		}
		return { score: total, result: result, tips: tips };
	}

	function each( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	function init( box ) {
		function part( name ) {
			return box.querySelector( '[data-quiz="' + name + '"]' );
		}
		var form = part( 'form' );
		var steps = box.querySelectorAll( '[data-quiz="step"]' );
		var next = part( 'next' );
		var nextText = next.textContent;
		var error = part( 'error' );
		var email = part( 'email' );
		var status = part( 'status' );
		var boxes = steps[ steps.length - 1 ].querySelectorAll( 'input' );
		var at = 0;
		var answers = null;

		function show( index, focus ) {
			at = index;
			each( steps, function ( step, i ) { step.hidden = i !== at; } );
			part( 'count' ).textContent = 'Question ' + ( at + 1 ) + ' of ' + steps.length;
			part( 'bar' ).value = at + 1;
			part( 'back' ).hidden = 0 === at;
			next.textContent = at === steps.length - 1 ? next.getAttribute( 'data-last' ) : nextText;
			error.textContent = '';
			if ( focus ) {
				steps[ at ].querySelector( 'legend' ).focus();
			}
		}

		function ticked( kind ) {
			return Array.prototype.some.call( boxes, function ( input ) { return input.checked && input.value === kind; } );
		}

		function finish() {
			var points = Array.prototype.slice.call( steps, 0, -1 ).map( function ( step ) {
				return Number( step.querySelector( 'input:checked' ).value );
			} );
			answers = { answers: points, legal: ticked( 'legal' ), buyer: ticked( 'buyer' ) };
			var out = score( points, answers.legal );
			var title;
			each( box.querySelectorAll( '[data-result]' ), function ( section ) {
				section.hidden = section.getAttribute( 'data-result' ) !== out.result;
				if ( ! section.hidden ) {
					title = section.querySelector( 'h2' );
				}
			} );
			each( box.querySelectorAll( '[data-tip]' ), function ( tip ) {
				tip.hidden = out.tips.indexOf( Number( tip.getAttribute( 'data-tip' ) ) ) < 0;
			} );
			part( 'tips' ).hidden = ! out.tips.length;
			if ( part( 'buyer' ) ) {
				part( 'buyer' ).hidden = ! answers.buyer;
			}
			form.hidden = true;
			part( 'result' ).hidden = false;
			title.focus( { preventScroll: true } );
			box.scrollIntoView( { block: 'start' } );
		}

		function advance() {
			if ( ! steps[ at ].querySelector( 'input:checked' ) ) {
				error.textContent = at === steps.length - 1 ? 'Check at least one box. If nothing fits, check "None of these."' : 'Choose an answer to go on.';
				return;
			}
			if ( at === steps.length - 1 ) {
				finish();
			} else {
				show( at + 1, true );
			}
		}

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			advance();
		} );
		part( 'back' ).addEventListener( 'click', function () { show( at - 1, true ); } );

		form.addEventListener( 'change', function ( event ) {
			error.textContent = '';
			if ( 'checkbox' !== event.target.type || ! event.target.checked ) {
				return;
			}
			// "None of these" and the other boxes rule each other out.
			var none = 'none' === event.target.value;
			each( boxes, function ( input ) {
				if ( input !== event.target && ( none || 'none' === input.value ) ) {
					input.checked = false;
				}
			} );
		} );

		// A tap on an answer moves on by itself. Arrow keys also "click" a radio, with a detail of 0, and must not.
		form.addEventListener( 'click', function ( event ) {
			var choice = event.detail > 0 && event.target.closest( '.fsbo-quiz-choice' );
			var radio = choice && choice.querySelector( 'input[type="radio"]' );
			var from = at;
			if ( radio ) {
				window.setTimeout( function () {
					if ( from === at && radio.checked && ! form.hidden ) {
						advance();
					}
				}, 220 );
			}
		} );

		part( 'again' ).addEventListener( 'click', function () {
			form.reset();
			answers = null;
			part( 'result' ).hidden = true;
			form.hidden = false;
			part( 'email-fields' ).hidden = false;
			email.elements.tips.checked = false;
			say( '', '' );
			show( 0, true );
			box.scrollIntoView( { block: 'start' } );
		} );

		part( 'to-email' ).addEventListener( 'click', function () {
			email.scrollIntoView( { block: 'center' } );
			email.elements.email.focus( { preventScroll: true } );
		} );

		function say( kind, text ) {
			status.textContent = text;
			status.className = 'fsbo-form-status' + ( kind ? ' fsbo-notice-' + kind : '' );
		}

		email.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var button = email.querySelector( 'button[type="submit"]' );
			var data = { answers: answers.answers, legal: answers.legal, buyer: answers.buyer };
			new FormData( email ).forEach( function ( value, key ) { data[ key ] = value; } );
			data.tips = email.elements.tips.checked;
			if ( ! String( data.email ).trim() || ! email.elements.email.checkValidity() ) {
				say( 'error', 'Enter a valid email address.' );
				email.elements.email.focus();
				return;
			}
			var sentFor = answers;
			say( '', 'Sending…' );
			button.disabled = true;
			fetch( root.fsboQuiz.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( data ) } ).then( function ( response ) {
				return response.json().catch( function () { return {}; } ).then( function ( body ) {
					if ( sentFor !== answers ) {
						return; // The quiz was started over meanwhile.
					}
					if ( response.ok ) {
						part( 'email-fields' ).hidden = true;
						say( 'ok', body.message || 'Sent. Check your inbox.' );
					} else {
						say( 'error', body.message || 'Something went wrong. Please try again.' );
					}
				} );
			} ).catch( function () {
				say( 'error', 'Something went wrong. Please try again.' );
			} ).then( function () {
				button.disabled = false;
				// Cloudflare's token is single use.
				var widget = email.querySelector( '.cf-turnstile' );
				if ( widget && root.turnstile ) {
					try {
						root.turnstile.reset( widget );
					} catch ( e ) {}
				}
			} );
		} );

		// The browser can restore old answers on reload; start clean.
		form.reset();
		form.hidden = false;
		show( 0, false );
	}

	root.FSBOQuiz = { score: score };

	if ( 'undefined' === typeof document ) {
		return;
	}
	function start() {
		each( document.querySelectorAll( '[data-fsbo-quiz]' ), init );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}( 'undefined' === typeof window ? globalThis : window ) );
