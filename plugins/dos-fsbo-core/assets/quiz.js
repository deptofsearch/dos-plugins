/* The seller quizzes. The questions, results and tips are already in the page (class-quiz.php); this steps
   through them, scores the answers and posts the email form. FSBOQuiz.score() mirrors Quiz::score() in PHP
   and is pure, so tests can run both. */
( function ( root ) {
	'use strict';

	/* rules: the quiz's data-rules. answers: the choice made for each question, from 0. flag: a ticked box is a
	   warning. cap: a ticked box keeps the result from being a. */
	function score( rules, answers, flag, cap ) {
		var total = 0;
		var groups = { list: [] };
		var result = 'a';
		function matches( all ) {
			return all.every( function ( one ) { return one[ 1 ].indexOf( answers[ one[ 0 ] - 1 ] ) >= 0; } );
		}
		if ( 'score' === rules.mode ) {
			var low = [ [], [], [] ];
			answers.forEach( function ( answer, i ) {
				total += 2 - answer;
				low[ 2 - answer ].push( i + 1 );
			} );
			result = total >= rules.a && ! cap ? 'a' : ( total >= rules.b ? 'b' : 'c' );
			groups.list = ! low[ 0 ].length && 'b' === result && ! flag ? low[ 1 ] : low[ 0 ];
		} else if ( 'list' === rules.mode ) {
			rules.when.forEach( function ( item ) {
				if ( matches( item[ 1 ] ) ) {
					groups.list.push( item[ 0 ] );
				}
			} );
			flag = flag || rules.flags.some( function ( one ) { return matches( [ one ] ); } );
		} else {
			groups = { over: [], now: [], later: [] };
			rules.due.forEach( function ( item ) {
				if ( 1 === answers[ item[ 0 ] - 1 ] ) {
					groups[ item[ 1 ] < answers[ 0 ] ? 'over' : ( item[ 1 ] === answers[ 0 ] ? 'now' : 'later' ) ].push( item[ 0 ] );
				}
			} );
			result = groups.over.length > 2 ? 'c' : ( groups.over.length ? 'b' : 'a' );
		}
		return { score: total, result: flag ? 'd' : result, groups: groups };
	}

	function each( list, fn ) {
		Array.prototype.forEach.call( list, fn );
	}

	/* Tell the site a step was reached, once per page visit: only the quiz and the step, nothing about the visitor. */
	var counted = {};
	function count( quiz, step ) {
		var url = root.fsboQuiz && root.fsboQuiz.count;
		if ( ! url || counted[ quiz + ' ' + step ] ) {
			return;
		}
		counted[ quiz + ' ' + step ] = true;
		try {
			fetch( url, { method: 'POST', keepalive: true, credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( { quiz: quiz, step: step } ) } ).catch( function () {} );
		} catch ( e ) {}
	}

	function init( box ) {
		function part( name ) {
			return box.querySelector( '[data-quiz="' + name + '"]' );
		}
		var name = box.getAttribute( 'data-fsbo-quiz' );
		var form = part( 'form' );
		var steps = box.querySelectorAll( '[data-quiz="step"]' );
		var next = part( 'next' );
		var nextText = next.textContent;
		var error = part( 'error' );
		var email = part( 'email' );
		var status = part( 'status' );
		var rules = JSON.parse( box.getAttribute( 'data-rules' ) );
		var boxes = steps[ steps.length - 1 ].querySelectorAll( 'input[type="checkbox"]' );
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
			var chosen = Array.prototype.map.call( box.querySelectorAll( '[data-quiz="step"] input[type="radio"]:checked' ), function ( input ) {
				return Number( input.value );
			} );
			var extra = Array.prototype.filter.call( boxes, function ( input ) {
				return input.checked && input.hasAttribute( 'data-box' );
			} ).map( function ( input ) { return Number( input.getAttribute( 'data-box' ) ); } );
			answers = { quiz: name, answers: chosen, boxes: extra, flag: ticked( 'flag' ), buyer: ticked( 'buyer' ) };
			var out = score( rules, chosen, answers.flag, ticked( 'cap' ) );
			var title;
			count( name, out.result );
			each( box.querySelectorAll( '[data-result]' ), function ( section ) {
				section.hidden = section.getAttribute( 'data-result' ) !== out.result;
				if ( ! section.hidden ) {
					title = section.querySelector( 'h2' );
				}
			} );
			each( box.querySelectorAll( '[data-group]' ), function ( group ) {
				var key = group.getAttribute( 'data-group' );
				var ids = ( out.groups[ key ] || [] ).concat( 'list' === key ? extra.map( function ( i ) { return 'box' + i; } ) : [] ).map( String );
				each( group.querySelectorAll( '[data-item]' ), function ( item ) {
					item.hidden = ids.indexOf( item.getAttribute( 'data-item' ) ) < 0;
				} );
				group.hidden = ! ids.length;
			} );
			if ( part( 'buyer' ) ) {
				part( 'buyer' ).hidden = ! answers.buyer;
			}
			if ( part( 'join' ) ) {
				var signedIn = ( '; ' + document.cookie + ';' ).indexOf( '; ' + root.fsboQuiz[ 'in' ] + '=1;' ) >= 0;
				part( 'join' ).hidden = signedIn;
				part( 'dashboard' ).hidden = ! signedIn;
			}
			form.hidden = true;
			part( 'result' ).hidden = false;
			title.focus( { preventScroll: true } );
			box.scrollIntoView( { block: 'start' } );
		}

		function advance() {
			if ( ! steps[ at ].querySelector( 'input:checked' ) ) {
				error.textContent = boxes.length && at === steps.length - 1 ? 'Check at least one box. If nothing fits, check "None of these."' : 'Choose an answer to go on.';
				return;
			}
			count( name, 'q' + ( at + 1 ) );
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

		if ( part( 'join-link' ) ) {
			part( 'join-link' ).addEventListener( 'click', function () { count( name, 'join' ); } );
		}

		each( box.querySelectorAll( '[data-quiz="to-email"]' ), function ( button ) {
			button.addEventListener( 'click', function () {
				email.scrollIntoView( { block: 'center' } );
				email.elements.email.focus( { preventScroll: true } );
			} );
		} );

		function say( kind, text ) {
			status.textContent = text;
			status.className = 'fsbo-form-status' + ( kind ? ' fsbo-notice-' + kind : '' );
		}

		email.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			var button = email.querySelector( 'button[type="submit"]' );
			var data = {};
			new FormData( email ).forEach( function ( value, key ) { data[ key ] = value; } );
			Object.keys( answers ).forEach( function ( key ) { data[ key ] = answers[ key ]; } );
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
		count( name, 'open' );
	}

	/* The quizzes page: its cards link to #quiz-<name>, so the back button and shared links work. */
	function picker( box ) {
		var menu = box.querySelector( '[data-quizzes="menu"]' );
		var open = box.querySelector( '[data-quizzes="open"]' );

		function go( first ) {
			var name = root.location.hash;
			var found = Array.prototype.filter.call( box.querySelectorAll( 'template' ), function ( template ) {
				return '#quiz-' + template.getAttribute( 'data-quiz-name' ) === name;
			} )[ 0 ];
			if ( ! found && ( first || ( '' !== name && '#all-quizzes' !== name ) ) ) {
				return; // Someone else's link, such as the theme's skip link.
			}
			var widget = open.querySelector( '.cf-turnstile' );
			if ( widget && root.turnstile ) {
				try {
					root.turnstile.remove( widget );
				} catch ( e ) {}
			}
			open.textContent = '';
			menu.hidden = !! found;
			open.hidden = ! found;
			if ( ! found ) {
				menu.focus( { preventScroll: true } );
				box.scrollIntoView( { block: 'start' } );
				return;
			}
			open.appendChild( document.importNode( found.content, true ) );
			init( open.querySelector( '[data-fsbo-quiz]' ) );
			// Cloudflare's script finds widgets by itself only once, when it loads.
			widget = open.querySelector( '.cf-turnstile' );
			if ( widget && root.turnstile ) {
				root.turnstile.render( widget );
			}
			open.querySelector( 'h2' ).focus( { preventScroll: true } );
			box.scrollIntoView( { block: 'start' } );
		}

		root.addEventListener( 'hashchange', function () { go( false ); } );
		go( true );
		count( 'page', 'view' );
	}

	root.FSBOQuiz = { score: score };

	if ( 'undefined' === typeof document ) {
		return;
	}
	function start() {
		each( document.querySelectorAll( '[data-fsbo-quiz]' ), init );
		each( document.querySelectorAll( '[data-fsbo-quizzes]' ), picker );
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}( 'undefined' === typeof window ? globalThis : window ) );
