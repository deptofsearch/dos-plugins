/*
 * DoS REVNM Members: the Overview, My cities, My homes and Your info tabs on DoS Accounts.
 * Everything is built with ctx.h, which only ever writes text, never HTML.
 */
( function () {
	'use strict';
	if ( ! window.DosAccounts ) { return; }

	var h = window.DosAccounts.h;
	var fill = window.DosAccounts.fill;
	var api = 'revnm/v1/me/';
	var MONTHS = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];
	var uid = 0;

	function month( ym ) { return MONTHS[ Number( ym.slice( 5 ) ) - 1 ] + ' ' + ym.slice( 0, 4 ); }
	function fail( ctx ) { return function ( e ) { ctx.say( e.message ); }; }
	function link( item ) { return h( 'a', { href: item.url }, item.title ); }
	function select( options, value, attrs ) {
		return h( 'select', attrs, Object.keys( options ).map( function ( k ) {
			return h( 'option', { value: k, selected: k === String( value ) }, options[ k ] );
		} ) );
	}

	/* ---------- Numbers ---------- */

	function change( n, since ) {
		if ( n === null || n === undefined || ! since ) { return null; }
		return h( 'span', { class: 'rm-change' }, n === 0 ? 'Same as ' + since : ( n > 0 ? '▲ Up ' : '▼ Down ' ) + Math.abs( n ) + '% since ' + since );
	}

	function tile( label, value, note ) {
		return h( 'div', { class: 'rm-tile' }, h( 'span', { class: 'rm-tile__label' }, label ), h( 'span', { class: 'rm-tile__value' }, value ), note );
	}

	function tiles( c, ctx ) {
		var active = c.mode === 'active';
		var a = c.all;
		return h( 'div', { class: 'rm-tiles' },
			a.median ? tile( active ? 'Median asking price' : 'Median sale price', ctx.money( a.median ), change( c.change.median, c.prev ) ) : null,
			a.ppsf ? tile( 'Per square foot', ctx.money( a.ppsf ), change( c.change.ppsf, c.prev ) ) : null,
			tile( active ? 'Homes for sale' : 'Sold in 30 days', ctx.num( a.count ), change( c.change.count, c.prev ) ),
			a.days ? tile( active ? 'Median days listed' : 'Days to close', ctx.num( a.days ), change( c.change.days, c.prev ) ) : null
		);
	}

	function table( head, rows ) {
		return h( 'div', { class: 'rm-scroll' }, h( 'table', { class: 'rm-table' },
			h( 'thead', {}, h( 'tr', {}, head.map( function ( t ) { return h( 'th', { scope: 'col' }, t ); } ) ) ),
			h( 'tbody', {}, rows.map( function ( r ) {
				return h( 'tr', {}, r.map( function ( v, i ) { return h( i ? 'td' : 'th', i ? {} : { scope: 'row' }, v ); } ) );
			} ) )
		) );
	}

	/* ---------- Charts ---------- */

	function svg( tag, attrs ) {
		var el = document.createElementNS( 'http://www.w3.org/2000/svg', tag );
		Object.keys( attrs ).forEach( function ( k ) { el.setAttribute( k, attrs[ k ] ); } );
		return el;
	}

	/* Median by month: one line, oldest on the left. Hover, tap or arrow keys read a month. */
	function trend( rows, label, ctx ) {
		if ( rows.length < 3 ) { return null; }
		var W = 600, H = 150, pad = 10;
		var values = rows.map( function ( r ) { return r.median; } );
		var lo = Math.min.apply( null, values ), hi = Math.max.apply( null, values );
		var room = ( hi - lo || hi * 0.1 ) * 0.15;
		lo -= room; hi += room;
		// Placed by calendar month, so a gap in the data shows as a longer step.
		var at = rows.map( function ( r ) { return Number( r.month.slice( 0, 4 ) ) * 12 + Number( r.month.slice( 5 ) ); } );
		var span = at[ at.length - 1 ] - at[ 0 ];
		var pts = rows.map( function ( r, i ) {
			return { x: pad + ( at[ i ] - at[ 0 ] ) / span * ( W - pad * 2 ), y: pad + ( 1 - ( r.median - lo ) / ( hi - lo ) ) * ( H - pad * 2 ), r: r };
		} );
		var last = rows.length - 1;
		var now = last;
		var chart = svg( 'svg', { viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'none', 'aria-hidden': 'true' } );
		chart.append( svg( 'polyline', { class: 'rm-line', points: pts.map( function ( p ) { return p.x.toFixed( 1 ) + ',' + p.y.toFixed( 1 ); } ).join( ' ' ) } ) );
		var guide = h( 'span', { class: 'rm-trend__guide' } );
		var dot = h( 'span', { class: 'rm-trend__dot' } );
		var read = h( 'p', { class: 'rm-trend__read', 'aria-live': 'polite' } );
		function show( i ) {
			now = i;
			guide.style.left = dot.style.left = ( pts[ i ].x / W * 100 ) + '%';
			dot.style.top = ( pts[ i ].y / H * 100 ) + '%';
			fill( read, month( rows[ i ].month ) + ': ', h( 'strong', {}, ctx.money( rows[ i ].median ) ), rows[ i ].count ? ' from ' + ctx.num( rows[ i ].count ) + ' homes' : '' );
		}
		function pick( ev ) {
			var box = plot.getBoundingClientRect();
			var x = ( ev.clientX - box.left ) / box.width * W;
			var best = 0;
			pts.forEach( function ( p, i ) { if ( Math.abs( p.x - x ) < Math.abs( pts[ best ].x - x ) ) { best = i; } } );
			show( best );
		}
		var plot = h( 'div', { class: 'rm-trend__plot', tabindex: '0', role: 'group', 'aria-label': label + ' by month. Use the left and right arrow keys to read each month.',
			onpointermove: pick, onpointerdown: pick, onpointerleave: function () { show( last ); },
			onkeydown: function ( ev ) {
				if ( ev.key === 'ArrowLeft' || ev.key === 'ArrowRight' ) {
					ev.preventDefault();
					show( Math.max( 0, Math.min( last, now + ( ev.key === 'ArrowLeft' ? -1 : 1 ) ) ) );
				}
			} }, chart, guide, dot );
		show( last );
		return h( 'div', { class: 'rm-trend' },
			h( 'h4', {}, label + ' by month' ), read, plot,
			h( 'div', { class: 'rm-trend__axis' }, h( 'span', {}, month( rows[ 0 ].month ) ), h( 'span', {}, month( rows[ last ].month ) ) ),
			h( 'details', { class: 'rm-more' }, h( 'summary', {}, 'See the numbers' ), table( [ 'Month', 'Median', 'Homes' ], rows.slice().reverse().map( function ( r ) { return [ month( r.month ), ctx.money( r.median ), r.count ? ctx.num( r.count ) : '–' ]; } ) ) )
		);
	}

	/* Sales a month over three 30-day windows, 90 days ago on the left. */
	function speed( s ) {
		if ( ! s ) { return null; }
		if ( ! s.counts.length ) { return h( 'div', { class: 'rm-speed' }, h( 'h4', {}, 'Market speed' ), h( 'p', { class: 'rm-fine' }, s.text ) ); }
		var top = Math.max.apply( null, s.counts ) || 1;
		var when = [ '90 to 61 days ago', '60 to 31 days ago', 'Latest 30 days' ];
		var arrow = { rising: '▲ ', cooling: '▼ ', steady: '', mixed: '' }[ s.word ];
		var days = s.days.every( function ( d ) { return d; } ) ? s.days.join( ' → ' ) + ' days from listing to closing' : '';
		return h( 'div', { class: 'rm-speed' },
			h( 'h4', {}, 'Market speed: ' + s.label ),
			h( 'p', { class: 'rm-speed__line' }, h( 'span', { class: 'rm-pill rm-pill--' + s.word }, arrow + s.text ), h( 'strong', {}, s.counts.join( ' → ' ) + ' sales a month' ) ),
			days ? h( 'p', { class: 'rm-fine' }, days ) : null,
			h( 'div', { class: 'rm-bars' }, s.counts.map( function ( n, i ) {
				var bar = h( 'span', { class: 'rm-bars__bar' + ( i === 2 && s.filling ? ' rm-bars__bar--open' : '' ) } );
				bar.style.height = Math.max( 2, n / top * 90 ) + 'px';
				return h( 'div', { class: 'rm-bars__col' }, h( 'span', { class: 'rm-bars__n' }, n ), bar, h( 'span', { class: 'rm-bars__when' }, when[ i ] ) );
			} ) ),
			s.filling ? h( 'p', { class: 'rm-fine' }, 'The latest 30 days are still filling in, because new sales take a few weeks to be recorded.' ) : null
		);
	}

	/* ---------- Homes ---------- */

	function range( r, ctx ) {
		return r ? h( 'div', { class: 'rm-range' },
			h( 'p', { class: 'rm-range__value' }, ctx.money( r.low ) + ' to ' + ctx.money( r.high ) ),
			h( 'p', { class: 'rm-fine' }, r.note, ' ', ctx.money( r.ppsf ) + ' per square foot from ' + r.basis + ', as of ' + r.date + '.' )
		) : h( 'p', { class: 'rm-fine' }, 'There isn’t enough market data in this city for a value range yet.' );
	}

	function equity( e, facts, ctx ) {
		if ( ! e ) { return null; }
		return h( 'div', { class: 'rm-tiles' },
			e.gain !== undefined ? tile( facts.bought_year ? 'Change since ' + facts.bought_year : 'Change since you bought', ( e.gain > 0 ? '+' : '' ) + ctx.money( e.gain ), h( 'span', { class: 'rm-change' }, ( e.gainPercent > 0 ? '+' : '' ) + e.gainPercent + '% on ' + ctx.money( facts.bought_price ) ) ) : null,
			e.equity !== undefined ? tile( 'Estimated equity', ctx.money( e.equity ), h( 'span', { class: 'rm-change' }, 'After a loan of about ' + ctx.money( facts.loan ) ) ) : null,
			e.yield !== undefined ? tile( 'Gross rent yield', e.yield + '%', h( 'span', { class: 'rm-change' }, 'Before costs' ) ) : null
		);
	}

	function report( home, ctx ) {
		var body = h( 'div', {}, h( 'p', { class: 'rm-fine' }, 'Loading…' ) );
		var loaded = false;
		return h( 'details', { class: 'rm-more rm-report', ontoggle: function ( ev ) {
			if ( ! ev.target.open || ev.target !== ev.currentTarget || loaded ) { return; }
			loaded = true;
			ctx.api( api + 'homes/' + home.id + '/report' ).then( function ( r ) {
				var l = r.listed || {};
				fill( body,
					h( 'div', { class: 'rm-tiles' },
						r.range ? tile( r.active ? 'Likely asking range' : 'Likely price range', ctx.money( r.range.low ) + ' to ' + ctx.money( r.range.high ) ) : null,
						l.days ? tile( 'Likely time to close', l.days.median + ' days', h( 'span', { class: 'rm-change' }, 'Most took ' + l.days.from + ' to ' + l.days.to + ' days' ) ) : null,
						l.ratio ? tile( 'Sale price vs. asking', l.ratio.percent + '%', h( 'span', { class: 'rm-change' }, 'Of the last list price' ) ) : null,
						r.active && r.days ? tile( 'Median days listed', r.days ) : null
					),
					l.days ? h( 'p', { class: 'rm-fine' }, 'Time to close is from listing to closing, from ' + l.days.count + ' recent sales of ' + l.days.label + '.' ) : null,
					r.active ? h( 'p', { class: 'rm-fine' }, r.state + ' doesn’t make sale prices public, so this uses homes listed for sale.' ) : null,
					speed( r.speed ) || '',
					r.sales.length ? h( 'div', {}, h( 'h4', {}, 'Recent sales of similar homes in ' + home.facts.zip ), table( [ 'Closed', 'Beds', 'Sq ft', 'Price', 'Per sq ft' ], r.sales.map( function ( s ) { return [ s.date, s.beds || '–', ctx.num( s.sqft ), ctx.money( s.price ), ctx.money( s.ppsf ) ]; } ) ) ) : ( ! home.facts.zip && ! r.active ? h( 'p', { class: 'rm-fine' }, 'Add your ZIP code to see recent sales near you.' ) : '' ),
					h( 'p', { class: 'rm-fine' }, 'An estimate from recent sales of similar homes' + ( r.date ? ' as of ' + r.date : '' ) + ', not an appraisal or a pricing recommendation.' )
				);
			} ).catch( function ( e ) { loaded = false; fill( body, h( 'p', { class: 'dos-acct__error' }, e.message ) ); } );
		} }, h( 'summary', {}, 'If you listed today' ), body );
	}

	/* City box with suggestions from the site's own city pages. choose( { id, name } ). */
	function cityPicker( ctx, choose, text ) {
		var id = 'rm-city-' + ( ++uid );
		var timer, latest = 0, items = [], on = -1;
		var list = h( 'ul', { id: id + '-list', class: 'rm-suggest', role: 'listbox', hidden: 'hidden' } );
		var none = h( 'p', { class: 'rm-fine', role: 'status' } );
		function close() { list.hidden = true; input.setAttribute( 'aria-expanded', 'false' ); input.removeAttribute( 'aria-activedescendant' ); on = -1; }
		function take( i ) { var c = items[ i ]; close(); input.value = c.name; choose( c, input ); }
		function mark() {
			Array.prototype.forEach.call( list.children, function ( li, i ) { li.setAttribute( 'aria-selected', i === on ? 'true' : 'false' ); } );
			if ( on > -1 ) { input.setAttribute( 'aria-activedescendant', id + '-' + on ); }
		}
		function look() {
			var mine = ++latest;
			ctx.api( api + 'search?q=' + encodeURIComponent( input.value.split( ',' )[ 0 ] ) ).then( function ( found ) {
				if ( mine !== latest ) { return; }
				items = found;
				none.textContent = found.length ? '' : 'No city page starts with that name yet.';
				fill( list, found.map( function ( c, i ) {
					return h( 'li', { id: id + '-' + i, role: 'option', 'aria-selected': 'false', onmousedown: function ( ev ) { ev.preventDefault(); take( i ); } }, c.name );
				} ) );
				on = -1;
				list.hidden = ! found.length;
				input.setAttribute( 'aria-expanded', found.length ? 'true' : 'false' );
			} ).catch( fail( ctx ) );
		}
		var input = h( 'input', { id: id, type: 'text', role: 'combobox', autocomplete: 'off', 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id + '-list', placeholder: 'Start typing a city',
			oninput: function () {
				clearTimeout( timer );
				latest++;
				none.textContent = '';
				choose( null, input );
				if ( input.value.trim().length < 2 ) { close(); return; }
				timer = setTimeout( look, 250 );
			},
			onblur: close,
			onkeydown: function ( ev ) {
				if ( list.hidden ) { return; }
				if ( ev.key === 'ArrowDown' || ev.key === 'ArrowUp' ) { ev.preventDefault(); on = ( on + ( ev.key === 'ArrowDown' ? 1 : -1 ) + items.length ) % items.length; mark(); }
				else if ( ev.key === 'Enter' ) { ev.preventDefault(); take( on < 0 ? 0 : on ); }
				else if ( ev.key === 'Escape' ) { close(); }
			} } );
		return h( 'div', { class: 'rm-picker' }, h( 'label', { for: id }, text ), input, list, none );
	}

	function factLine( f, ctx ) {
		return [ f.type === 'condo' ? 'a condo or townhome' : 'a house', ctx.num( f.sqft ) + ' sq ft', f.beds ? f.beds + ' bed' : '', f.baths ? f.baths + ' bath' : '', f.built ? 'built ' + f.built : '' ].filter( Boolean ).join( ', ' );
	}

	function field( label, input, hint ) {
		input.id = 'rm-f-' + ( ++uid );
		return h( 'div', { class: 'rm-field' }, h( 'label', { for: input.id }, label ), input, hint ? h( 'span', { class: 'rm-fine' }, hint ) : null );
	}

	/* Type an address, pick it from Google's list, and the lookup fills in the rest. next( found ) opens the form. */
	function addressForm( ctx, next, byHand, cancel ) {
		var place = null, busy = false, asked = 0;
		var note = h( 'p', { class: 'rm-fine', role: 'status' } );
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
		var address = h( 'input', { type: 'text', placeholder: 'Start typing your address', oninput: function () { place = null; asked++; note.textContent = problem.textContent = ''; unitRow.hidden = true; } } );
		var unit = h( 'input', { type: 'text', maxlength: '12', autocomplete: 'off' } );
		var unitRow = h( 'div', { class: 'rm-unit' }, field( 'Unit or apartment number', unit ), h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Look it up' ) );
		unitRow.hidden = true;
		function look() {
			if ( busy ) { return; }
			if ( ! place ) { problem.textContent = 'Pick your address from the list.'; address.focus(); return; }
			var mine = ++asked;
			var body = Object.assign( {}, place, { unit: unitRow.hidden ? place.unit : unit.value } );
			busy = true;
			problem.textContent = '';
			note.textContent = 'Looking up this home…';
			ctx.api( api + 'homes/lookup', { method: 'POST', body: body } ).then( function ( r ) {
				busy = false;
				if ( mine !== asked ) { return; }
				note.textContent = '';
				if ( r.found ) { next( r ); return; }
				var again = ! unitRow.hidden;
				unitRow.hidden = false;
				problem.textContent = r.reason === 'unit' && ! again ? 'This address has more than one home. Which unit is it?' : 'We couldn’t find that home’s records. Check the unit number if it has one, or enter the details by hand.';
				byHandWith = { page: r.page, city: r.city, zip: r.zip };
				unit.focus();
			} ).catch( function ( e ) { busy = false; if ( mine === asked ) { note.textContent = ''; problem.textContent = e.message; } } );
		}
		var byHandWith = null;
		var form = h( 'form', { class: 'dos-acct-card rm-form', onsubmit: function ( ev ) { ev.preventDefault(); look(); } },
			h( 'h3', {}, 'Add a home' ),
			field( 'Address', address, 'Pick it from the list and we’ll fill in the size, bedrooms and year.' ),
			unitRow, note, problem,
			h( 'div', { class: 'dos-acct__row' },
				h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { byHand( byHandWith ); } }, 'Enter the details by hand' ),
				cancel ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: cancel }, 'Cancel' ) : null
			)
		);
		// Null without a Google key. If Google fails later, the box is a plain field and "by hand" is the way on.
		return window.dosCitySearch && window.dosCitySearch.attach( address, function ( d ) { place = d; busy = false; unit.value = ''; unitRow.hidden = true; look(); } ) ? form : null;
	}

	/* found: a finished lookup. start: the city and ZIP of an address the lookup didn't know. */
	function homeForm( home, data, ctx, done, cancel, found, start ) {
		var f = home ? home.facts : ( found ? found.facts : ( start ? { zip: start.zip } : {} ) );
		var known = found ? found.address : f.address;
		var page = home ? f.page_id : ( found ? found.page : ( start ? start.page : 0 ) );
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
		function number( key, extra ) { return h( 'input', Object.assign( { name: key, type: 'text', inputmode: 'decimal', value: f[ key ] ? ( extra && extra.plain ? f[ key ] : Number( f[ key ] ).toLocaleString( 'en-US' ) ) : '' }, extra && extra.attrs ) ); }
		var plain = { plain: true, attrs: { inputmode: 'numeric', maxlength: '5' } };
		var tag = select( data.tags, home ? f.tag : ( data.homes.some( function ( x ) { return x.facts.tag === 'home'; } ) ? 'watching' : 'home' ), { name: 'tag' } );
		var picker, city;
		if ( known ) {
			city = null;
		} else if ( data.cities.length || start ) {
			var options = {};
			if ( start ) { options[ start.page ] = start.city; }
			data.cities.forEach( function ( c ) { options[ c.id ] = c.name; } );
			options.other = 'Another city';
			city = select( options, page || data.cities[ 0 ].id, { onchange: function () {
				page = city.value === 'other' ? 0 : Number( city.value );
				picker.hidden = city.value !== 'other';
			} } );
			page = page || data.cities[ 0 ].id;
		}
		picker = cityPicker( ctx, function ( c ) { page = c ? c.id : 0; }, 'City' );
		picker.hidden = !! city || !! known;
		var money = h( 'div', { class: 'rm-fields' },
			field( 'Year you bought it', number( 'bought_year', plain ) ),
			field( 'Price you paid', number( 'bought_price' ) ),
			field( 'Loan balance, roughly', number( 'loan' ) ),
			field( 'Monthly rent, if rented out', number( 'rent' ) )
		);
		var more = h( 'fieldset', { class: 'rm-money' }, h( 'legend', {}, 'Optional: see your gain and equity' ), money, h( 'p', { class: 'rm-fine' }, 'Only you see these numbers. They are deleted with the home.' ) );
		function owned() { more.hidden = tag.value === 'watching'; }
		tag.addEventListener( 'change', owned );
		owned();
		var inputs = h( 'div', { class: 'rm-fields' },
			field( 'Home type', select( { house: 'Single-family house', condo: 'Condo or townhome' }, f.type || 'house', { name: 'type' } ) ),
			field( 'Living area, sq ft', number( 'sqft' ) ),
			field( 'Bedrooms', number( 'beds' ) ),
			field( 'Bathrooms', number( 'baths' ) ),
			field( 'Year built', number( 'built', plain ) ),
			field( 'ZIP code', number( 'zip', plain ), 'Makes the numbers more local' )
		);
		// After a lookup the facts are folded away: most members only pick what the home is to them.
		var facts = found && f.sqft ? h( 'details', { class: 'rm-more rm-facts' }, h( 'summary', {}, 'Something’s not right? Change the details' ), inputs ) : inputs;
		return h( 'form', { class: 'dos-acct-card rm-form', onsubmit: function ( ev ) {
			ev.preventDefault();
			problem.textContent = '';
			if ( ! page ) { problem.textContent = 'Pick a city from the list.'; return; }
			var body = { id: home ? home.id : 0, page_id: page, lookup: found ? found.token : '' };
			ev.target.querySelectorAll( '[name]' ).forEach( function ( i ) { body[ i.name ] = i.value; } );
			var button = ev.target.querySelector( '[type=submit]' );
			button.disabled = true;
			ctx.api( api + 'homes', { method: 'POST', body: body } ).then( function ( d ) { ctx.say( 'Saved.' ); done( d ); } ).catch( function ( e ) { problem.textContent = e.message; button.disabled = false; if ( facts.tagName === 'DETAILS' ) { facts.open = true; } } );
		} },
			h( 'h3', {}, home ? 'Change ' + home.title : ( known || 'Add a home' ) ),
			found ? h( 'p', {}, found.city + '. ' + ( f.sqft ? 'We found ' + factLine( f, ctx ) + '.' : 'We found this home, but not its size. Please add it below.' ) ) : null,
			found && found.note ? h( 'p', { class: 'rm-fine' }, found.note ) : null,
			h( 'div', { class: 'rm-fields' },
				field( 'What is it to you?', tag ),
				field( 'Name (optional)', h( 'input', { name: 'label', type: 'text', maxlength: '60', value: f.label || '', placeholder: 'Oak Street house' } ) ),
				city ? field( 'City', city ) : null
			),
			picker,
			facts,
			more, problem,
			h( 'div', { class: 'dos-acct__row' }, h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Save home' ), cancel ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: cancel }, 'Cancel' ) : null )
		);
	}

	/* ---------- Questions ---------- */

	function question( q, ctx ) {
		var card = h( 'div', { class: 'dos-acct-card' } );
		function send( body, thanks ) {
			ctx.api( api + 'answers', { method: 'POST', body: Object.assign( { key: q.key }, body ) } ).then( function () {
				fill( card, h( 'p', { role: 'status' }, thanks ) );
			} ).catch( fail( ctx ) );
		}
		card.append(
			h( 'h3', {}, q.text ),
			h( 'p', { class: 'rm-fine' }, q.why + ' Optional, and never shared.' ),
			h( 'div', { class: 'dos-acct__row' }, Object.keys( q.options ).map( function ( k ) {
				return h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { send( { answer: k }, 'Thanks. You can change this any time under Your info.' ); } }, q.options[ k ] );
			} ), h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { send( { skip: true }, 'Skipped.' ); } }, 'Skip' ) )
		);
		return card;
	}

	/* ---------- Tabs ---------- */

	window.DosAccounts.tab( 'overview', { render: function ( el, ctx ) {
		return ctx.api( api + 'overview' ).then( function ( o ) {
			fill( el,
				h( 'h2', {}, ctx.user.first ? 'Hi, ' + ctx.user.first : 'Your home values' ),
				o.city ? h( 'p', { class: 'rm-lede' }, o.city.sentence ) : h( 'p', { class: 'rm-lede' }, 'Follow a city to see its latest numbers here.' ),
				o.home ? h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, o.home.title + ' in ' + o.home.city ), range( o.home.range, ctx ), equity( o.home.equity, o.home.facts, ctx ), h( 'p', { class: 'rm-after' }, h( 'a', { href: '#homes' }, 'See what happens if you listed today' ) ) ) : null,
				o.city && o.city.hasData ? h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, o.city.name ), tiles( o.city, ctx ), h( 'p', { class: 'rm-fine' }, 'Data as of ' + o.city.date + ( o.city.all.pace && o.city.mode !== 'active' ? '. Pace: ' + o.city.all.pace + ' sold' : '' ) + '.' ) ) : null,
				o.question ? question( o.question, ctx ) : null,
				o.todo.length ? h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, 'Next for you' ), h( 'ul', { class: 'rm-list' }, o.todo.map( function ( t ) { return h( 'li', {}, h( 'a', { href: '#' + t.tab }, t.text ) ); } ) ) ) : null,
				o.news.length ? h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, 'News for your cities' ), h( 'ul', { class: 'rm-list' }, o.news.map( function ( n ) { return h( 'li', {}, link( n ), h( 'span', { class: 'rm-fine' }, [ n.source, n.date ].filter( Boolean ).join( ', ' ) ) ); } ) ) ) : null,
				o.reading.length ? h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, 'More to read' ), h( 'ul', { class: 'rm-list' }, o.reading.map( function ( r ) { return h( 'li', {}, link( r ) ); } ) ) ) : null
			);
		} );
	} } );

	window.DosAccounts.tab( 'cities', { render: function ( el, ctx ) {
		var compare = false;
		return ctx.api( api + 'cities' ).then( function draw( d ) {
			var chosen = null;
			var add = h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Follow' );
			var withData = d.cities.filter( function ( c ) { return c.hasData; } );

			function card( c ) {
				var active = c.mode === 'active';
				function split( name, s ) { return s && s.count ? [ name, ctx.num( s.count ), s.median ? ctx.money( s.median ) : '–', s.ppsf ? ctx.money( s.ppsf ) : '–', s.days ? ctx.num( s.days ) : '–' ] : null; }
				var rows = c.hasData ? [ split( 'Houses', c.house ), split( 'Condos and townhomes', c.condo ) ].filter( Boolean ) : [];
				return h( 'article', { class: 'dos-acct-card' },
					h( 'div', { class: 'rm-head' },
						h( 'h3', {}, c.url ? h( 'a', { href: c.url }, c.name ) : c.name ),
						c.gone ? null : select( d.tags, c.tag, { 'aria-label': 'Why you follow ' + c.name, onchange: function ( ev ) {
							ctx.api( api + 'cities', { method: 'POST', body: { id: c.id, tag: ev.target.value } } ).then( function () { ctx.say( 'Saved.' ); } ).catch( fail( ctx ) );
						} } )
					),
					c.hasData ? [
						tiles( c, ctx ),
						h( 'p', { class: 'rm-fine' }, 'Data as of ' + c.date + ( c.all.pace && ! active ? '. Pace: ' + c.all.pace + ' sold' : '' ) + '.' ),
						trend( c.history, active ? 'Median asking price' : 'Median sale price', ctx ),
						speed( c.speed ),
						rows.length ? h( 'details', { class: 'rm-more' }, h( 'summary', {}, 'Houses and condos' ), table( [ 'Type', active ? 'Listed' : 'Sold', 'Median', 'Per sq ft', active ? 'Days listed' : 'Days to close' ], rows ) ) : null
					] : h( 'p', {}, c.gone ? 'This page was removed. You can stop following it.' : 'No market data right now. It will show here when it’s back.' ),
					h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () {
						ctx.api( api + 'cities/' + c.id, { method: 'DELETE' } ).then( function ( n ) { ctx.say( 'Removed ' + c.name + '.' ); draw( n ); } ).catch( fail( ctx ) );
					} }, 'Stop following ' + c.name )
				);
			}

			function compared() {
				var set = withData.slice( 0, 4 );
				function row( label, get ) { return [ label ].concat( set.map( get ) ); }
				return h( 'div', { class: 'dos-acct-card' }, table( [ '' ].concat( set.map( function ( c ) { return c.name; } ) ), [
					row( 'Median price', function ( c ) { return ctx.money( c.all.median ) + ( c.mode === 'active' ? ' asking' : '' ); } ),
					row( 'Per square foot', function ( c ) { return c.all.ppsf ? ctx.money( c.all.ppsf ) : '–'; } ),
					row( 'Homes in 30 days', function ( c ) { return ctx.num( c.all.count ) + ( c.mode === 'active' ? ' for sale' : ' sold' ); } ),
					row( 'Median days', function ( c ) { return c.all.days ? ctx.num( c.all.days ) + ( c.mode === 'active' ? ' listed' : ' to close' ) : '–'; } ),
					row( 'Demand', function ( c ) { return c.speed && c.speed.word ? c.speed.text.replace( 'Demand ', '' ) : '–'; } ),
					row( 'Data as of', function ( c ) { return c.date; } )
				] ), withData.length > 4 ? h( 'p', { class: 'rm-fine' }, 'Showing your first four cities.' ) : null );
			}

			fill( el,
				h( 'div', { class: 'rm-head' }, h( 'h2', {}, 'My cities' ), withData.length > 1 ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', 'aria-pressed': compare ? 'true' : 'false', onclick: function () { compare = ! compare; draw( d ); } }, compare ? 'Show cards' : 'Compare side by side' ) : null ),
				d.cities.length < d.max ? h( 'form', { class: 'dos-acct-card rm-follow', onsubmit: function ( ev ) {
					ev.preventDefault();
					if ( ! chosen ) { ctx.say( 'Pick a city from the list.' ); return; }
					add.disabled = true;
					ctx.api( api + 'cities', { method: 'POST', body: { id: chosen.id } } ).then( function ( n ) { ctx.say( 'You now follow ' + chosen.name + '.' ); draw( n ); } ).catch( function ( e ) { ctx.say( e.message ); add.disabled = false; } );
				} }, cityPicker( ctx, function ( c ) { chosen = c; }, 'Follow a city (' + d.cities.length + ' of ' + d.max + ')' ), add ) : h( 'p', {}, 'You follow ' + d.max + ' cities, the most an account can have. Remove one to add another.' ),
				compare && withData.length > 1 ? compared() : d.cities.map( card )
			);
		} );
	} } );

	window.DosAccounts.tab( 'homes', { render: function ( el, ctx ) {
		return ctx.api( api + 'homes' ).then( function draw( d ) {
			var intro = d.homes.length ? null : h( 'p', {}, 'Add your home and we’ll work out a value range from recent sales near it.' );
			var back = d.homes.length ? function () { draw( d ); } : null;
			function show( form, focus ) {
				fill( el, h( 'h2', {}, 'My homes' ), intro, form );
				if ( focus ) { form.querySelector( 'select, input' ).focus(); }
			}
			function edit( home, found, start ) {
				show( homeForm( home, d, ctx, draw, back || ( found || start ? function () { draw( d ); } : null ), found, start ), true );
			}
			function add( focus ) {
				var form = d.lookup ? addressForm( ctx, function ( r ) { edit( null, r ); }, function ( s ) { edit( null, null, s ); }, back ) : null;
				show( form || homeForm( null, d, ctx, draw, back ), focus );
			}
			function card( home ) {
				var f = home.facts;
				var facts = [ f.type === 'condo' ? 'Condo or townhome' : 'House', ctx.num( f.sqft ) + ' sq ft', f.beds ? f.beds + ' bed' : '', f.baths ? f.baths + ' bath' : '', f.built ? 'built ' + f.built : '', f.zip ].filter( Boolean ).join( ', ' );
				var remove = h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () {
					if ( remove.textContent === 'Remove' ) { remove.textContent = 'Remove for good?'; return; }
					ctx.api( api + 'homes/' + home.id, { method: 'DELETE' } ).then( function ( n ) { ctx.say( 'Home removed.' ); draw( n ); } ).catch( fail( ctx ) );
				}, onblur: function () { remove.textContent = 'Remove'; } }, 'Remove' );
				return h( 'article', { class: 'dos-acct-card' },
					h( 'h3', {}, home.title ),
					h( 'p', { class: 'rm-fine' }, ( home.title === d.tags[ f.tag ] ? '' : d.tags[ f.tag ] + '. ' ) + ( f.address && f.address !== home.title ? f.address + ', ' : '' ) + home.city + '. ' + facts + '.' ),
					range( home.range, ctx ), equity( home.equity, f, ctx ),
					home.owned ? report( home, ctx ) : null,
					h( 'div', { class: 'dos-acct__row rm-actions' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { edit( home ); } }, 'Change details' ), remove )
				);
			}
			if ( ! d.homes.length ) {
				add( false );
				return;
			}
			fill( el,
				h( 'div', { class: 'rm-head' }, h( 'h2', {}, 'My homes' ), d.homes.length < d.max ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { add( true ); } }, 'Add a home' ) : null ),
				d.homes.map( card )
			);
		} );
	} } );

	window.DosAccounts.tab( 'info', { render: function ( el, ctx ) {
		return ctx.api( api + 'answers' ).then( function draw( d ) {
			fill( el,
				h( 'h2', {}, 'Your info' ),
				h( 'p', {}, 'What you’ve told us, which you can change or clear here. We use it only for your dashboard and updates, and we don’t share it.' ),
				d.questions.length ? h( 'div', { class: 'dos-acct-card' }, d.questions.map( function ( q ) {
					return field( q.text, select( Object.assign( { '': 'No answer' }, q.options ), q.answer, { onchange: function ( ev ) {
						ctx.api( api + 'answers', { method: 'POST', body: { key: q.key, answer: ev.target.value } } ).then( function ( n ) { ctx.say( 'Saved.' ); draw( n ); } ).catch( fail( ctx ) );
					} } ) );
				} ) ) : h( 'p', {}, 'Nothing here yet. Add your home first, and we may ask a question now and then.' ),
				h( 'p', {}, h( 'a', { href: '#homes' }, 'Change your homes' ), ' or ', h( 'a', { href: '#account' }, 'download or delete all your data' ), '.' )
			);
		} );
	} } );
}() );
