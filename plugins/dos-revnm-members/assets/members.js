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

	/* kind is the figure's color on a city: count, pace, days or ppsf. */
	function tile( label, value, note, kind ) {
		return h( 'div', { class: 'rm-tile' + ( kind ? ' rm-tile--' + kind : '' ) }, h( 'span', { class: 'rm-tile__label' }, label ), h( 'span', { class: 'rm-tile__value' }, value ), note );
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

	/* Heating up or cooling, and how fast: five steps from cooling fast to heating up fast, with the city's lit. */
	function heat( t ) {
		var way = t.level > 0 ? 'hot' : t.level < 0 ? 'cold' : 'even';
		return h( 'span', { class: 'rm-heat rm-heat--' + way },
			h( 'span', { class: 'rm-heat__name' }, ( { hot: '▲ ', cold: '▼ ', even: '' } )[ way ] + t.name ),
			h( 'span', { class: 'rm-heat__steps', 'aria-hidden': 'true' }, [ -2, -1, 0, 1, 2 ].map( function ( n ) { return h( 'i', { class: n === t.level ? 'rm-heat__on' : '' } ); } ) )
		);
	}

	/* Sales a month over three 30-day windows, 90 days ago on the left. A city has heat; the sales near one home have a word. */
	function speed( s ) {
		if ( ! s ) { return null; }
		if ( ! s.counts.length ) { return h( 'div', { class: 'rm-speed' }, h( 'h4', {}, 'Market speed' ), h( 'p', { class: 'rm-fine' }, s.text ) ); }
		var top = Math.max.apply( null, s.counts ) || 1;
		var when = [ '90 to 61 days ago', '60 to 31 days ago', 'Latest 30 days' ];
		var arrow = { rising: '▲ ', cooling: '▼ ' }[ s.word ] || '';
		var days = s.days && s.days.every( function ( d ) { return d; } ) ? s.days.join( ' → ' ) + ' days from listing to closing' : '';
		return h( 'div', { class: 'rm-speed' },
			h( 'h4', {}, 'Market speed: ' + s.label ),
			h( 'p', { class: 'rm-speed__line' }, s.word ? h( 'span', { class: 'rm-pill rm-pill--' + s.word }, arrow + s.text ) : s.heat ? heat( s.heat ) : null, h( 'strong', {}, s.counts.join( ' → ' ) + ' sales a month' ) ),
			s.word ? null : h( 'p', { class: 'rm-fine' }, s.text ),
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

	function money( n, ctx ) { return n === null ? '–' : ctx.money( n ); }
	function tenth( n ) { return String( Math.round( n * 10 ) / 10 ); }
	function some( n, one, many ) { return n + ' ' + ( n === 1 ? one : many ); }

	/* "3.2 a day" or "1 every 8 days". */
	function rate( n ) {
		if ( ! n ) { return 'None'; }
		if ( n >= 1 ) { return tenth( n ) + ' a day'; }
		return n * 7 >= 1 ? tenth( n * 7 ) + ' a week' : '1 every ' + Math.round( 1 / n ) + ' days';
	}

	/* The range in a band, with how sure it is and what it rests on beside it. */
	function band( v, ctx ) {
		var e = v.estimate;
		if ( ! e ) {
			return h( 'div', { class: 'rm-band rm-band--none' }, h( 'h4', {}, 'Estimated value range' ), h( 'p', {},
				v.private ? v.private + ' doesn’t make sale prices public, so we can’t work out a value range here.'
					: v.kind === 'multi' || v.kind === 'manufactured' ? 'We don’t estimate ' + ( v.kind === 'multi' ? 'multi-family' : 'manufactured' ) + ' homes yet.'
						: 'There weren’t enough recent sales of similar homes nearby to work out a range for this one.' ) );
		}
		return h( 'div', { class: 'rm-band' },
			h( 'div', { class: 'rm-band__range' }, h( 'h4', {}, 'Estimated value range' ), h( 'p', { class: 'rm-range__value' }, ctx.money( e.low ) + ' – ' + ctx.money( e.high ) ), h( 'p', {}, 'Middle of the range: about ' + ctx.money( e.mid ) ) ),
			h( 'div', { class: 'rm-band__why' },
				e.confidence ? h( 'p', {}, h( 'strong', {}, e.confidence + ' confidence' ), e.reasons.length ? ': ' + e.reasons.join( ', ' ) + '.' : '.' ) : null,
				h( 'p', {}, 'Based on ' + e.count + ' recent sales nearby, adjusted for size, bathrooms, age, lot size and the market’s direction since each sale.' )
			)
		);
	}

	/* Where a city's median comes from. */
	function basis( c, ctx ) {
		var active = c.mode === 'active';
		var many = ctx.num( c.all.count );
		return h( 'p', { class: 'rm-basis' }, 'Half ' + ( active ? 'are listed' : 'sold' ) + ' for more than the median, half for less. ' + ( active ? 'Based on ' + ( c.partial ? 'the ' + many + ' newest listings' : many + ' homes for sale' ) + ' as of ' + c.date + '. This state doesn’t make sale prices public, so these are asking prices.'
			: 'Based on ' + ( c.partial ? 'the ' + many + ' most recent sales' : many + ' homes sold in the 30 days' ) + ' to ' + c.date + ( c.all.perDay && ! c.partial ? ', or ' + rate( c.all.perDay ) : '' ) + '.' ) );
	}

	function cityChips( c, ctx ) {
		var a = c.all;
		return a.sqft || a.built ? h( 'div', { class: 'rm-chips' }, h( 'strong', {}, c.mode === 'active' ? 'Typical home for sale' : 'Typical home sold' ),
			a.sqft ? h( 'span', { class: 'rm-chip' }, h( 'b', {}, ctx.num( a.sqft ) ), ' sq ft' ) : null,
			a.built ? h( 'span', { class: 'rm-chip' }, 'built ', h( 'b', {}, a.built ) ) : null
		) : null;
	}

	/* Median prices of the city's parts as bars, one way of splitting it at a time. */
	function breakdown( parts, c, ctx ) {
		parts = parts.filter( function ( p ) { return p.list.length; } );
		if ( ! parts.length ) { return null; }
		var body = h( 'div', { 'aria-live': 'polite' } );
		var buttons = parts.map( function ( p, i ) { return h( 'button', { type: 'button', class: 'rm-range', onclick: function () { show( i ); } }, p.name ); } );
		function show( i ) {
			var p = parts[ i ];
			var top = Math.max.apply( null, p.list.map( function ( g ) { return g.median; } ) );
			buttons.forEach( function ( b, n ) { b.setAttribute( 'aria-pressed', n === i ? 'true' : 'false' ); } );
			fill( body, h( 'ol', { class: 'rm-parts' }, p.list.map( function ( g ) {
				var bar = h( 'i', {} );
				bar.style.width = g.median / top * 100 + '%';
				return h( 'li', {},
					h( 'strong', {}, g.name ), h( 'span', { class: 'rm-parts__bar' }, bar ), h( 'strong', { class: 'rm-parts__price' }, ctx.money( g.median ) ),
					h( 'span', { class: 'rm-fine' }, [ ctx.num( g.count ) + ( c.mode === 'active' ? ' listed' : ' sold' ), g.sqft ? ctx.num( g.sqft ) + ' sq ft' : '', g.ppsf ? ctx.money( g.ppsf ) + ' per sq ft' : '' ].filter( Boolean ).join( ' · ' ) )
				);
			} ) ), h( 'p', { class: 'rm-fine' }, p.note ) );
		}
		show( 0 );
		return h( 'section', { class: 'rm-part' }, h( 'h4', {}, 'Median prices within the city' ), parts.length > 1 ? h( 'div', { class: 'rm-ranges rm-ranges--few', role: 'group', 'aria-label': 'Split by' }, buttons ) : null, body );
	}

	/* Market speed for the price range picked, all prices to start with. */
	function byPrice( c, ctx ) {
		var active = c.mode === 'active';
		var list = c.prices.groups, all = list[ 0 ], when = 'in the last ' + c.prices.days + ' days';
		var body = h( 'div', { 'aria-live': 'polite' } );
		var buttons = list.map( function ( g, i ) { return h( 'button', { type: 'button', class: 'rm-range', onclick: function () { show( i ); } }, g.name ); } );
		function show( i ) {
			var g = list[ i ];
			buttons.forEach( function ( b, n ) { b.setAttribute( 'aria-pressed', n === i ? 'true' : 'false' ); } );
			if ( g.few ) {
				fill( body, h( 'p', { class: 'rm-few' }, active ? ( g.count ? 'Only ' + some( g.count, 'home is', 'homes are' ) : 'No homes are' ) + ' for sale in this range right now.'
					: ( g.count ? 'Only ' + some( g.count, 'home', 'homes' ) : 'No homes' ) + ' sold in this range ' + when + ( g.count ? ', too few to say how fast it moves.' : '.' ) ) );
				return;
			}
			var trend = g.speed && g.speed.counts.length;
			fill( body, h( 'div', { class: trend ? 'rm-pace' : 'rm-flat' }, trend ? speed( g.speed ) : null, h( 'div', { class: 'rm-tiles' },
				tile( active ? 'Homes for sale' : 'Sold in ' + c.prices.days + ' days', ctx.num( g.count ), i ? h( 'span', { class: 'rm-change' }, Math.max( 1, Math.round( g.count / all.count * 100 ) ) + '% of all homes' ) : null, 'count' ),
				g.perDay ? tile( c.prices.days === 30 ? 'Selling' : 'Selling, 90-day average', rate( g.perDay ), null, 'pace' ) : null,
				g.days ? tile( 'Median days listed', ctx.num( g.days ), i && all.days ? h( 'span', { class: 'rm-change' }, 'All prices: ' + ctx.num( all.days ) ) : null, 'days' ) : null,
				g.ppsf ? tile( 'Per square foot', ctx.money( g.ppsf ), i && all.ppsf ? h( 'span', { class: 'rm-change' }, 'All prices: ' + ctx.money( all.ppsf ) ) : null, 'ppsf' ) : null
			) ), g.speed && ! trend ? h( 'p', { class: 'rm-fine' }, g.speed.text ) : null );
		}
		show( 0 );
		return h( 'section', { class: 'rm-part' }, h( 'h4', {}, active ? 'What’s for sale by price range' : 'Market speed by price range' ),
			h( 'div', { class: 'rm-ranges', role: 'group', 'aria-label': 'Price range' }, buttons ), body,
			h( 'details', { class: 'rm-more' }, h( 'summary', {}, 'Compare all price ranges' ), table( active ? [ 'Price range', 'For sale', 'Days listed' ] : [ 'Price range', 'Sold', 'Selling', 'Market speed' ], list.map( function ( g ) {
				return active ? [ g.name, ctx.num( g.count ), g.days ? ctx.num( g.days ) : '–' ] : [ g.name, ctx.num( g.count ), g.perDay ? rate( g.perDay ) : '–', g.speed && g.speed.heat ? g.speed.heat.name : '–' ];
			} ) ), h( 'p', { class: 'rm-fine' }, ( active ? 'Homes for sale as of ' + c.date + '.' : 'Homes sold ' + when + ' to ' + c.date + '.' ) + ' A dash means too few homes to say.' ) )
		);
	}

	function city( c, ctx ) {
		var active = c.mode === 'active';
		var when = active ? ( c.partial ? 'the newest listings' : 'homes for sale' ) : c.capped ? 'the most recent sales' : 'sales in the last 90 days';
		var types = c.partial ? [] : [ [ 'Houses', c.house ], [ 'Condos and townhomes', c.condo ] ].filter( function ( t ) { return t[ 1 ] && t[ 1 ].count >= 5 && t[ 1 ].median; } ).map( function ( t ) { return Object.assign( { name: t[ 0 ] }, t[ 1 ] ); } );
		var beds = c.beds.map( function ( b ) { return Object.assign( {}, b, { name: b.name.replace( '-', ' to ' ).replace( '5+', '5 or more' ) + ' bedrooms' } ); } );
		return h( 'div', { class: 'rm-value' },
			c.all.median ? basis( c, ctx ) : null,
			cityChips( c, ctx ),
			c.prices ? byPrice( c, ctx ) : c.speed ? h( 'section', { class: 'rm-part' }, h( 'h4', {}, 'How fast homes are selling' ), h( 'div', { class: 'rm-pace' }, speed( c.speed ) ) ) : null,
			trend( c.history, active ? 'Median asking price' : 'Median sale price', ctx ),
			breakdown( [
				{ name: 'ZIP code', list: c.zips, note: 'From ' + when + ', busiest ZIP codes first.' },
				{ name: 'Bedrooms', list: beds, note: 'From ' + when + '.' },
				{ name: 'Home type', list: types, note: 'From ' + ( active ? when : 'sales in the last 30 days' ) + '.' }
			], c, ctx ),
			h( 'div', { class: 'rm-notes' }, h( 'p', {}, 'These are city-wide figures. A home’s own value depends on its size, condition, yard and setting.' ), h( 'p', { class: 'rm-notes__advice' }, c.advice ) ),
			c.all.median ? null : h( 'p', { class: 'rm-fine rm-after' }, 'Data as of ' + c.date + '.' )
		);
	}

	/* What records can't see, when the range is wide, and the advice that goes with every value. */
	function notes( v ) {
		return h( 'div', { class: 'rm-notes' },
			v.wide ? [
				h( 'h4', {}, 'Why is this range so wide?' ),
				h( 'p', {}, 'Records and past sales don’t show everything that moves a price. Any of these can put a home nearer the top or the bottom of its range:' ),
				h( 'ul', {}, [
					[ 'Outside', 'the condition of the home’s exterior' ],
					[ 'Inside', 'the condition of the interior, and any updates' ],
					[ 'Yard', 'the landscaping and the condition of the yard' ],
					[ 'Setting', 'a busy road or a cul-de-sac, or being next to a highway or freeway' ]
				].map( function ( n ) { return h( 'li', {}, h( 'strong', {}, n[ 0 ] + ': ' ), n[ 1 ] ); } ) )
			] : null,
			h( 'p', { class: 'rm-notes__advice' }, v.advice )
		);
	}

	function chips( f, ctx ) {
		var list = [ [ f.beds, '', f.beds === 1 ? 'bed' : 'beds' ], [ f.baths, '', f.baths === 1 ? 'bath' : 'baths' ], [ f.sqft && ctx.num( f.sqft ), '', 'sq ft' ], [ f.built, 'built', '' ], [ f.lot && ctx.num( f.lot ), 'lot', 'sq ft' ] ];
		return h( 'div', { class: 'rm-chips' }, h( 'strong', {}, 'Home facts used' ), list.filter( function ( c ) { return c[ 0 ]; } ).map( function ( c ) {
			return h( 'span', { class: 'rm-chip' }, c[ 1 ] ? c[ 1 ] + ' ' : '', h( 'b', {}, c[ 0 ] ), c[ 2 ] ? ' ' + c[ 2 ] : '' );
		} ) );
	}

	/* Months of supply on a scale of 0 to 9, in thirds: fast, balanced, slow. */
	function meter( months ) {
		var left = Math.max( 0, Math.min( 9, months ) ) / 9 * 100;
		var word = months < 3 ? 'fast' : months <= 6 ? 'balanced' : 'slow';
		var mark = h( 'span', { class: 'rm-meter__mark' + ( left < 15 ? ' rm-meter__mark--start' : left > 85 ? ' rm-meter__mark--end' : '' ) }, h( 'span', {}, tenth( months ) + ' months' ) );
		mark.style.left = left + '%';
		return h( 'div', { class: 'rm-meter', role: 'img', 'aria-label': 'About ' + tenth( months ) + ' months of supply: a ' + word + ' market' },
			h( 'div', { class: 'rm-meter__track' }, mark, h( 'div', { class: 'rm-meter__bar' }, h( 'span', {} ), h( 'span', {} ), h( 'span', {} ) ) ),
			h( 'div', { class: 'rm-meter__scale' }, [ [ 'Fast', 'under 3 months' ], [ 'Balanced', '3 to 6 months' ], [ 'Slow', 'over 6 months' ] ].map( function ( z ) { return h( 'span', {}, h( 'strong', {}, z[ 0 ] ), z[ 1 ] ); } ) ),
			h( 'p', {}, 'About ' + tenth( months ) + ' months of supply' )
		);
	}

	function pace( s, zip, ctx ) {
		if ( ! s ) { return null; }
		var said = { growing: 'More homes are being listed than are selling, so buyers have more choices.', shrinking: 'Homes are selling faster than new ones are listed, so there’s less to choose from.', steady: 'New listings and sales are about even.' }[ s.supply ];
		var note = function ( text ) { return h( 'span', { class: 'rm-change' }, text ); };
		var z = s.zip;
		return h( 'section', { class: 'rm-part' },
			h( 'h4', {}, 'How fast homes like this are selling' ),
			h( 'p', { class: 'rm-speed__line' }, pill( s.label ), said ? h( 'span', {}, said ) : null ),
			h( 'div', { class: 'rm-pace' },
				s.monthsOfSupply !== null ? meter( s.monthsOfSupply ) : null,
				h( 'div', { class: 'rm-tiles' },
					s.soldPerDay !== null ? tile( 'Selling', rate( s.soldPerDay ), s.soldInWindow !== null ? note( s.soldInWindow + ' sold in the last 4 months' ) : null ) : null,
					s.newListingsPerDay !== null ? tile( 'New listings', rate( s.newListingsPerDay ), s.newListingsInWindow !== null ? note( s.newListingsInWindow + ' listed in the last 4 months' ) : null ) : null,
					s.competingNow !== null ? tile( 'For sale now', ctx.num( s.competingNow ), s.competingMedianDaysListed !== null ? note( 'Listed a median ' + s.competingMedianDaysListed + ' days' ) : null ) : null,
					s.medianListToClose !== null ? tile( 'Listing to closing', s.medianListToClose + ' days', note( 'Median' ) ) : null
				)
			),
			h( 'p', { class: 'rm-fine' }, s.basis ? 'Based on ' + s.basis + ', over the last ' + ( s.windowDays || 120 ) + ' days. ' + ( s.broad ? 'There weren’t enough sales of homes like this nearby, so this uses broader data. ' : '' ) : '',
				z && zip && z.soldPerDay !== null && z.newListingsPerDay !== null ? 'Whole ZIP ' + zip + ': ' + rate( z.soldPerDay ).toLowerCase() + ' sold, ' + rate( z.newListingsPerDay ).toLowerCase() + ' listed' + ( z.monthsOfSupply !== null ? ', about ' + tenth( z.monthsOfSupply ) + ' months of supply' : '' ) + '.' : '' )
		);
	}

	/* Sold homes by distance and facts, never by address: the site doesn't store their addresses. */
	function sales( list, ctx ) {
		if ( ! list.length ) { return null; }
		function item( c ) {
			return h( 'li', { class: 'rm-sale' },
				h( 'div', { class: 'rm-sale__top' }, h( 'strong', {}, c.dist !== null ? c.dist.toFixed( 1 ) + ' mi away' : 'Nearby' ), h( 'span', {}, h( 'strong', {}, ctx.money( c.price ) ), h( 'small', {}, 'Sold ' + c.sold ) ) ),
				h( 'p', {}, [ c.beds !== null ? c.beds + ' bd' : '', c.baths !== null ? c.baths + ' ba' : '', c.sqft ? ctx.num( c.sqft ) + ' sq ft' : '', c.yearBuilt ? 'Built ' + c.yearBuilt : '' ].filter( Boolean ).join( ' · ' ) ),
				h( 'p', { class: 'rm-sale__adjusted' }, 'Adjusted to this home: ', h( 'strong', {}, ctx.money( c.adjusted ) ) )
			);
		}
		return h( 'section', { class: 'rm-part rm-sales' },
			h( 'h4', {}, 'Recent sales nearby' ),
			h( 'p', { class: 'rm-fine' }, some( list.length, 'sale of a similar home', 'sales of similar homes' ) + ', closest and most similar first. Each price is adjusted for differences from this home.' ),
			h( 'ol', {}, list.map( item ) )
		);
	}

	/* "If you listed today": time to sell, direction and the homes it would compete with. */
	function listing( home, ctx ) {
		var s = home.value.speed;
		if ( ! s ) { return null; }
		var t = s.trend, r = s.rivals, told = false;
		var place = { below: 'The middle of the range is below most of their asking prices.', middle: 'The middle of the range is in line with their asking prices.', above: 'The middle of the range is above most of their asking prices.' }[ home.place ];
		return h( 'details', { class: 'rm-more rm-report', ontoggle: function ( ev ) {
			if ( ev.target !== ev.currentTarget || ! ev.target.open || told ) { return; }
			told = true;
			ctx.api( api + 'homes/' + home.id + '/opened', { method: 'POST', body: {} } ).catch( function () {} );
		} }, h( 'summary', {}, 'If you listed today' ),
			s.medianListToClose !== null && s.listToCloseLow !== null && s.listToCloseHigh !== null ? [ h( 'h4', {}, 'Likely time to sell' ), h( 'p', {}, 'Similar homes took a median ' + s.medianListToClose + ' days from listing to closing. Most took ' + s.listToCloseLow + ' to ' + s.listToCloseHigh + ' days.' ), h( 'p', { class: 'rm-fine' }, 'Closing usually comes about a month after an offer is accepted.' ) ] : null,
			t ? speed( { label: t.label, counts: t.counts, days: t.days, word: t.word, text: { rising: 'Demand rising', cooling: 'Demand cooling', mixed: 'Mixed', steady: 'Steady' }[ t.word ], filling: t.filling } ) : null,
			r ? h( 'h4', {}, 'Your competition' ) : null,
			r && ! r.enough ? h( 'p', {}, 'Few similar homes are for sale nearby right now.' + ( r.zipCount ? ' ' + some( r.zipCount, 'home', 'homes' ) + ' of any kind for sale in the ZIP.' : '' ) ) : null,
			r && r.enough ? [
				h( 'p', {}, some( r.count, 'home', 'homes' ) + ' for sale among ' + r.basis + ( r.newThisWeek ? ', ' + r.newThisWeek + ' new this week' : '' ) + '. Asking ' + money( r.priceLow, ctx ) + ' to ' + money( r.priceHigh, ctx ) + ', median ' + money( r.priceMedian, ctx ) + '.' ),
				place ? h( 'p', {}, h( 'strong', {}, place ) ) : null,
				r.medianDaysListed !== null ? h( 'p', {}, 'They have been listed a median ' + r.medianDaysListed + ' days; ' + ( r.listed60Plus || 0 ) + ' for 60 days or more.' ) : null,
				r.list.length ? table( [ 'Beds', 'Baths', 'Sq ft', 'Asking', 'Per sq ft', 'Days listed' ], r.list.map( function ( c ) { return [ c.beds === null ? '–' : c.beds, c.baths === null ? '–' : c.baths, c.sqft ? ctx.num( c.sqft ) : '–', money( c.price, ctx ), money( c.ppsf, ctx ), c.daysListed === null ? '–' : c.daysListed ]; } ) ) : null
			] : null,
			h( 'p', { class: 'rm-fine' }, 'An estimate from recent sales and listings of similar homes, not an appraisal or a pricing recommendation.' )
		);
	}

	/* A home's value and market. Asks for a new one first when there is none, or behind an old one.
	   tell( home, failed ) hears about each change, for the home's line in the list. */
	function value( home, ctx, tell ) {
		var box = h( 'div', { class: 'rm-value' } );
		function draw( home ) {
			var v = home.value;
			if ( tell ) { tell( home ); }
			fill( box, v ? [
				band( v, ctx ), v.estimate ? chips( v.facts, ctx ) : null, notes( v ), pace( v.speed, v.zip, ctx ), sales( v.comps, ctx ), home.owned ? listing( home, ctx ) : null,
				h( 'p', { class: 'rm-fine rm-after' }, 'This is an automated estimate from public records and recent sales. We haven’t seen the inside of the home, so its condition and updates aren’t reflected. It is not an appraisal or a price opinion from a licensed agent. As of ' + v.date + '.' )
			] : h( 'p', { class: 'rm-fine' }, 'This home was added without an address lookup, so we can’t find the sales near it. Remove it and add it by its address to see its value range.' ) );
		}
		function ask() {
			if ( ! home.value && tell ) { tell( home ); }
			if ( ! home.value ) { fill( box, h( 'p', { role: 'status' }, 'Finding recent sales near this home. This can take up to a minute.' ) ); }
			ctx.api( api + 'homes/' + home.id + '/value', { method: 'POST', body: {} } ).then( draw ).catch( function ( e ) {
				if ( tell ) { tell( home, true ); }
				if ( ! home.value ) { fill( box, h( 'p', { class: 'dos-acct__error' }, e.message ), h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: ask }, 'Try again' ) ); }
			} );
		}
		if ( home.value || ! home.due ) { draw( home ); }
		if ( home.due ) { ask(); }
		return box;
	}

	/* One home in the list: its range and market speed on the line, everything else under it when opened. open remembers which are, by id. */
	function row( home, tag, body, open, ctx ) {
		var figures = h( 'span', { class: 'rm-home__figures' } );
		var line = h( 'details', { class: 'rm-home' },
			h( 'summary', {}, h( 'span', { class: 'rm-home__name' }, h( 'h3', {}, home.title ), h( 'span', { class: 'rm-fine' }, [ home.title === tag ? '' : tag, home.city ].filter( Boolean ).join( ' · ' ) ) ), figures )
		);
		line.open = !! open[ home.id ];
		line.addEventListener( 'toggle', function () { open[ home.id ] = line.open; } );
		line.append( body( function ( now, failed ) {
			var v = now.value, e = v && v.estimate, label = v && v.speed && v.speed.label;
			fill( figures,
				pill( label ),
				e ? h( 'strong', { class: 'rm-home__range' }, ctx.money( e.low ) + ' – ' + ctx.money( e.high ) )
					: h( 'span', { class: 'rm-home__range rm-home__range--none' }, ! v && now.due && ! failed ? 'Finding recent sales…' : 'No range yet' )
			);
		} ) );
		return line;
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

	function homeFacts( f, ctx ) {
		return [ f.type === 'condo' ? 'Condo or townhome' : 'House', ctx.num( f.sqft ) + ' sq ft', f.beds ? f.beds + ' bed' : '', f.baths ? f.baths + ' bath' : '', f.built ? 'built ' + f.built : '' ].filter( Boolean ).join( ', ' );
	}

	function field( label, input, hint ) {
		input.id = 'rm-f-' + ( ++uid );
		return h( 'div', { class: 'rm-field' }, h( 'label', { for: input.id }, label ), input, hint ? h( 'span', { class: 'rm-fine' }, hint ) : null );
	}

	function labelInput( value ) {
		return h( 'input', { name: 'label', type: 'text', maxlength: '60', value: value || '', placeholder: 'Oak Street house' } );
	}

	/* Saves what the form's named inputs hold, plus extra, then draws the new list. */
	function saveHome( ctx, form, extra, problem, done ) {
		var button = form.querySelector( '.rm-save' );
		var body = Object.assign( {}, extra );
		form.querySelectorAll( '[name]' ).forEach( function ( i ) { body[ i.name ] = i.value; } );
		problem.textContent = '';
		button.disabled = true;
		ctx.api( api + 'homes', { method: 'POST', body: body } ).then( function ( d ) { ctx.say( 'Saved.' ); done( d ); } ).catch( function ( e ) { problem.textContent = e.message; button.disabled = false; } );
	}

	/*
	 * One box takes an address (Google's suggestions help) or a link to the home's listing. The lookup
	 * finds the home, and the member says it's the right one before it is saved.
	 */
	function addForm( data, ctx, done, cancel ) {
		var place = null, found = null, asked = 0, busy = false;
		var note = h( 'p', { class: 'rm-fine', role: 'status' } );
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
		function cancelButton( text ) { return cancel ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: cancel }, text ) : null; }
		if ( ! data.lookup ) {
			return h( 'div', { class: 'dos-acct-card' }, h( 'h3', {}, 'Add a home' ), h( 'p', {}, 'Adding a home isn’t available right now. Please try again later.' ), cancelButton( 'Back' ) );
		}
		function reset() { found = null; busy = false; asked++; note.textContent = problem.textContent = ''; }
		function link() { var m = address.value.match( /https?:\/\/\S+/i ) || address.value.trim().match( /^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)+\/\S*$/i ); return m ? m[ 0 ] : ''; }
		var address = h( 'input', { type: 'text', maxlength: '2000', placeholder: 'Type an address or paste a link', oninput: function ( ev ) {
			reset();
			place = null;
			unitRow.hidden = true;
			// A link is not something to ask Google for suggestions about.
			if ( link() ) { ev.stopImmediatePropagation(); }
		} } );
		var unit = h( 'input', { type: 'text', maxlength: '12', autocomplete: 'off', oninput: reset } );
		var unitRow = h( 'div', { class: 'rm-unit' }, field( 'Unit or apartment number', unit ) );
		unitRow.hidden = true;
		var which = h( 'div', {}, field( 'Address or listing link', address, 'A link from Zillow, Redfin, Homes.com or a local real estate site works too.' ), unitRow );
		var what = h( 'div', { class: 'rm-found' } );
		var tag = select( data.tags, data.homes.some( function ( x ) { return x.facts.tag === 'home'; } ) ? 'watching' : 'home', { name: 'tag' } );
		var confirm = h( 'div', {}, what, h( 'div', { class: 'rm-fields' }, field( 'What is it to you?', tag ), field( 'Name (optional)', labelInput() ) ) );
		var go = h( 'button', { type: 'submit', class: 'dos-acct-btn rm-save' }, 'Find the home' );
		var no = h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { reset(); step(); address.focus(); address.select(); } }, 'No, try again' );
		function step() {
			which.hidden = !! found;
			confirm.hidden = no.hidden = ! found;
			go.textContent = found ? 'Yes, save this home' : 'Find the home';
		}
		function look() {
			if ( busy ) { return; }
			var body = place ? Object.assign( {}, place, unitRow.hidden ? {} : { unit: unit.value } ) : ( link() ? { link: link() } : { text: address.value } );
			if ( ! address.value.trim() ) { problem.textContent = 'Type an address or paste a link.'; address.focus(); return; }
			reset();
			busy = true;
			var mine = asked;
			note.textContent = 'Looking up this home…';
			ctx.api( api + 'homes/lookup', { method: 'POST', body: body } ).then( function ( r ) {
				if ( mine !== asked ) { return; }
				busy = false;
				note.textContent = '';
				if ( r.found ) {
					found = r;
					fill( what, h( 'h4', { tabindex: '-1' }, 'Is this the right home?' ), h( 'p', { class: 'rm-found__address' }, r.address + ', ' + r.city + ' ' + r.facts.zip ), h( 'p', {}, homeFacts( r.facts, ctx ) ), r.note ? h( 'p', { class: 'rm-fine' }, r.note ) : null );
					step();
					what.firstChild.focus();
					return;
				}
				if ( r.place ) { place = r.place; }
				problem.textContent = r.reason === 'unit' && unitRow.hidden ? 'This address has more than one home. Which unit is it?' : 'We couldn’t find records for that home. Check the address' + ( place ? ', and the unit number if it has one.' : '.' );
				if ( place ) { unitRow.hidden = false; unit.focus(); }
			} ).catch( function ( e ) { if ( mine === asked ) { busy = false; note.textContent = ''; problem.textContent = e.message; } } );
		}
		var form = h( 'form', { class: 'dos-acct-card rm-form', onsubmit: function ( ev ) {
			ev.preventDefault();
			if ( found ) { saveHome( ctx, form, { lookup: found.token }, problem, done ); } else { look(); }
		} }, h( 'h3', {}, 'Add a home' ), which, confirm, note, problem, h( 'div', { class: 'dos-acct__row' }, go, no, cancelButton( 'Cancel' ) ) );
		step();
		if ( window.dosCitySearch ) {
			window.dosCitySearch.attach( address, function ( d ) { reset(); place = d.place_id ? d : null; unit.value = ''; unitRow.hidden = true; look(); } );
		}
		return form;
	}

	function editForm( home, data, ctx, done, cancel ) {
		var problem = h( 'p', { class: 'dos-acct__error', role: 'alert' } );
		return h( 'form', { class: 'dos-acct-card rm-form', onsubmit: function ( ev ) { ev.preventDefault(); saveHome( ctx, ev.target, { id: home.id }, problem, done ); } },
			h( 'h3', {}, 'Change ' + home.title ),
			h( 'div', { class: 'rm-fields' }, field( 'What is it to you?', select( data.tags, home.facts.tag, { name: 'tag' } ) ), field( 'Name (optional)', labelInput( home.facts.label ) ) ),
			problem,
			h( 'div', { class: 'dos-acct__row' }, h( 'button', { type: 'submit', class: 'dos-acct-btn rm-save' }, 'Save home' ), h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: cancel }, 'Cancel' ) )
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

	/* ---------- Overview ---------- */

	// The home or city picked on the Overview, for its own tab to open or scroll to.
	var picked = {};

	function pick( kind, id ) { return function () { picked[ kind ] = id; }; }

	function pill( label ) {
		return label ? h( 'span', { class: 'rm-pill rm-pill--' + label }, { fast: 'Fast', balanced: 'Balanced', slow: 'Slow' }[ label ] + ' market' ) : null;
	}

	/* The first home, with its range and how fast homes like it sell. */
	function homeHero( home, ctx ) {
		var e = home.estimate;
		return h( 'a', { class: 'rm-hero', href: '#homes', onclick: pick( 'home', home.id ) },
			h( 'span', { class: 'rm-hero__main' },
				h( 'strong', { class: 'rm-hero__name' }, home.title ),
				h( 'span', { class: 'rm-hero__where' }, [ home.title === home.tag ? '' : home.tag, home.city ].filter( Boolean ).join( ' · ' ) ),
				h( 'span', { class: 'rm-hero__label' }, 'Estimated value range' ),
				h( 'span', { class: 'rm-hero__range' }, e ? ctx.money( e.low ) + ' – ' + ctx.money( e.high ) : 'No range yet' ),
				e ? h( 'span', { class: 'rm-hero__note' }, 'Middle: about ' + ctx.money( e.mid ) + ( e.confidence ? ' · ' + e.confidence + ' confidence' : '' ) ) : null
			),
			home.months !== null ? h( 'span', { class: 'rm-hero__market' }, h( 'strong', {}, 'How fast homes like this sell' ), meter( home.months ) ) : null
		);
	}

	function homeTile( home, ctx ) {
		var e = home.estimate;
		return h( 'a', { class: 'rm-over__tile rm-over__tile--home', href: '#homes', onclick: pick( 'home', home.id ) },
			h( 'strong', {}, home.title ),
			h( 'span', { class: 'rm-fine' }, [ home.title === home.tag ? '' : home.tag, home.city ].filter( Boolean ).join( ' · ' ) ),
			h( 'span', { class: 'rm-over__foot' }, h( 'span', { class: 'rm-home__range' + ( e ? '' : ' rm-home__range--none' ) }, e ? ctx.money( e.low ) + ' – ' + ctx.money( e.high ) : 'No range yet' ), pill( home.label ) )
		);
	}

	/* The pieces a followed city shows on the Overview and on its own line in My cities. */
	function freshTag( c ) { return c.fresh ? h( 'span', { class: 'rm-new' }, 'New numbers' ) : null; }

	function cityMedian( c, ctx ) {
		return h( 'span', {}, h( 'span', { class: 'rm-over__label' }, c.mode === 'active' ? 'Median asking price' : 'Median sale price' ), h( 'span', { class: 'rm-over__median' }, c.all.median ? ctx.money( c.all.median ) : '–' ), change( c.change.median, c.prev ) || h( 'span', { class: 'rm-change' }, 'As of ' + c.date ) );
	}

	/* Three months of sales, oldest first. An outlined bar is still filling in. */
	function spark( c, ctx ) {
		var s = c.speed;
		if ( ! s || ! s.counts.length ) { return null; }
		var top = Math.max.apply( null, s.counts ) || 1;
		return h( 'span', { class: 'rm-spark', role: 'img', 'aria-label': 'Sales a month, oldest first: ' + s.counts.join( ', ' ) }, s.counts.map( function ( n, i ) {
			var bar = h( 'i', { class: i === 2 && s.filling ? 'rm-spark__open' : '' } );
			bar.style.height = Math.max( 2, n / top * 44 ) + 'px';
			return h( 'span', {}, h( 'b', {}, ctx.num( n ) ), bar );
		} ), h( 'small', {}, 'Sales a month' ) );
	}

	/* A partial city's count and pace come from a list that was cut off, so they are left out. Homes for sale have no pace, so they keep days listed. */
	function figures( c, ctx ) {
		var a = c.all, active = c.mode === 'active';
		function moved( n ) { return n ? h( 'span', { class: 'rm-moved' }, ( n > 0 ? '▲ ' : '▼ ' ) + Math.abs( n ) + '%' ) : null; }
		function figure( kind, label, value, n ) { return h( 'span', { class: 'rm-figure rm-figure--' + kind }, h( 'span', {}, label ), h( 'strong', {}, value ), moved( n ) ); }
		return h( 'span', { class: 'rm-figures' + ( active ? '' : ' rm-figures--speed' ) },
			! active && ! c.partial && a.perDay ? h( 'span', { class: 'rm-figure rm-figure--pace' }, h( 'span', {}, 'Market speed' ), h( 'strong', {}, rate( a.perDay ) ), c.speed && c.speed.heat ? heat( c.speed.heat ) : null ) : null,
			c.partial ? null : figure( 'count', active ? 'For sale' : 'Sold, 30 days', ctx.num( a.count ), active ? c.change.count : 0 ),
			active && a.days && ! c.partial ? figure( 'days', 'Days listed', ctx.num( a.days ), c.change.days ) : null,
			a.ppsf ? figure( 'ppsf', 'Per sq ft', ctx.money( a.ppsf ), c.change.ppsf ) : null
		);
	}

	function noData( c ) { return c.gone ? 'This page was removed.' : 'No market data right now. It will show here when it’s back.'; }

	function cityTile( c, ctx ) {
		return h( 'a', { class: 'rm-over__tile rm-over__tile--city', href: '#cities', onclick: pick( 'city', c.id ) },
			h( 'span', { class: 'rm-over__head' }, h( 'strong', {}, c.name ), freshTag( c ) ),
			c.hasData ? [ h( 'span', { class: 'rm-over__price' }, cityMedian( c, ctx ), spark( c, ctx ) ), figures( c, ctx ) ] : h( 'span', { class: 'rm-fine' }, noData( c ) )
		);
	}

	/* ---------- Tabs ---------- */

	window.DosAccounts.tab( 'overview', { render: function ( el, ctx ) {
		return ctx.api( api + 'overview' ).then( function ( o ) {
			function part( title, body ) { return h( 'section', { class: 'rm-over' }, h( 'h3', {}, title ), body ); }
			function start( tab, title, text, action ) {
				return h( 'div', { class: 'rm-start' }, h( 'h4', {}, title ), h( 'p', {}, text ), h( 'a', { class: 'dos-acct-btn', href: '#' + tab }, action ) );
			}
			var first = o.homes[ 0 ];
			fill( el,
				h( 'h2', {}, ctx.user.first ? 'Hi, ' + ctx.user.first : 'Your home values' ),
				part( o.homes.length > 1 ? 'Your homes' : 'Your home', first ? [
					homeHero( first, ctx ),
					o.homes.length > 1 ? h( 'div', { class: 'rm-over__grid' }, o.homes.slice( 1 ).map( function ( home ) { return homeTile( home, ctx ); } ) ) : null,
					h( 'p', { class: 'rm-fine' }, 'Estimates, not appraisals. ' + o.advice )
				] : start( 'homes', 'What’s your home worth?', 'Add your address to see a value range from recent sales of similar homes nearby.', 'Add your home' ) ),
				part( o.cities.length > 1 ? 'Your cities' : 'Your city', o.cities.length ? h( 'div', { class: 'rm-over__grid' }, o.cities.map( function ( c ) { return cityTile( c, ctx ); } ) )
					: start( 'cities', 'What are homes selling for in your city?', 'Follow a city to see its prices, sales and market speed here.', 'Follow a city' ) ),
				o.question ? question( o.question, ctx ) : null,
				o.news.length ? part( 'News for your cities', h( 'div', { class: 'rm-over__grid' }, o.news.map( function ( n ) {
					return h( 'a', { class: 'rm-over__tile rm-news', href: n.url },
						h( 'span', { class: 'rm-fine' }, [ n.source, n.date ].filter( Boolean ).join( ' · ' ) ),
						h( 'strong', {}, n.title ),
						n.summary ? h( 'span', { class: 'rm-news__summary' }, n.summary ) : null
					);
				} ) ) ) : null
			);
		} );
	} } );

	window.DosAccounts.tab( 'cities', { render: function ( el, ctx ) {
		var known = null, open = {}, go = picked.city;
		if ( go ) { open[ go ] = true; delete picked.city; }
		return ctx.api( api + 'cities' ).then( function draw( d ) {
			var one = d.cities.length === 1, before = known;
			known = d.cities.map( function ( c ) { return c.id; } );
			// A city that was just followed opens itself, and so does an only city.
			known.forEach( function ( id ) { if ( one || before && before.indexOf( id ) < 0 ) { open[ id ] = true; } } );

			function followForm( cancel ) {
				var chosen = null;
				var add = h( 'button', { type: 'submit', class: 'dos-acct-btn' }, 'Follow' );
				return h( 'form', { class: 'dos-acct-card rm-follow', onsubmit: function ( ev ) {
					ev.preventDefault();
					if ( ! chosen ) { ctx.say( 'Pick a city from the list.' ); return; }
					add.disabled = true;
					ctx.api( api + 'cities', { method: 'POST', body: { id: chosen.id } } ).then( function ( n ) { ctx.say( 'You now follow ' + chosen.name + '.' ); draw( n ); } ).catch( function ( e ) { ctx.say( e.message ); add.disabled = false; } );
				} }, cityPicker( ctx, function ( c ) { chosen = c; }, 'Which city?' ), add, cancel ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: cancel }, 'Cancel' ) : null );
			}

			function card( c ) {
				var line = h( 'details', { class: 'rm-home rm-city' },
					h( 'summary', {},
						h( 'span', { class: 'rm-city__name' }, h( 'h3', {}, c.name ), freshTag( c ) ),
						c.hasData ? [ cityMedian( c, ctx ), h( 'span', { class: 'rm-city__spark' }, spark( c, ctx ) ), figures( c, ctx ) ] : h( 'span', { class: 'rm-fine rm-city__none' }, noData( c ) )
					),
					h( 'div', { class: 'rm-home__body' },
						c.hasData ? city( c, ctx ) : null,
						h( 'div', { class: 'dos-acct__row rm-city__foot' },
							c.gone ? null : select( d.tags, c.tag, { 'aria-label': 'Why you follow ' + c.name, onchange: function ( ev ) {
								c.tag = ev.target.value;
								ctx.api( api + 'cities', { method: 'POST', body: { id: c.id, tag: c.tag } } ).then( function () { ctx.say( 'Saved.' ); } ).catch( fail( ctx ) );
							} } ),
							c.url ? h( 'a', { class: 'dos-acct-btn dos-acct-btn--quiet', href: c.url }, 'Open the ' + c.name + ' page' ) : null,
							h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () {
								ctx.api( api + 'cities/' + c.id, { method: 'DELETE' } ).then( function ( n ) { ctx.say( 'Removed ' + c.name + '.' ); draw( n ); } ).catch( fail( ctx ) );
							} }, 'Stop following' )
						)
					)
				);
				line.open = !! open[ c.id ];
				line.addEventListener( 'toggle', function () { open[ c.id ] = line.open; } );
				return line;
			}

			if ( ! d.cities.length ) {
				fill( el, h( 'h2', {}, 'My cities' ), h( 'p', {}, 'Follow a city to see its prices, sales and market speed.' ), followForm( null ) );
				return;
			}
			var form = h( 'div', {} );
			var follow = h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () {
				follow.hidden = true;
				fill( form, followForm( function () { follow.hidden = false; fill( form ); follow.focus(); } ) );
				form.querySelector( 'input' ).focus();
			} }, 'Follow a city' );
			fill( el,
				h( 'div', { class: 'rm-head' }, h( 'h2', {}, 'My cities' ), d.cities.length < d.max ? follow : null ),
				form,
				h( 'div', { class: 'rm-homes' }, d.cities.map( card ) )
			);
			var at = go ? known.indexOf( go ) : -1;
			if ( at > 0 ) { el.querySelectorAll( '.rm-city' )[ at ].scrollIntoView( { block: 'start' } ); }
			go = 0;
		} );
	} } );

	window.DosAccounts.tab( 'homes', { render: function ( el, ctx ) {
		var known = null, open = {}, go = picked.home;
		if ( go ) { open[ go ] = true; delete picked.home; }
		return ctx.api( api + 'homes' ).then( function draw( d ) {
			var many = d.homes.length > 1, before = known;
			known = d.homes.map( function ( home ) { return home.id; } );
			// A home that was just added opens itself. The rest stay as the member left them.
			known.forEach( function ( id ) { if ( many && before && before.indexOf( id ) < 0 ) { open[ id ] = true; } } );
			var intro = d.homes.length ? null : h( 'p', {}, 'Add your home by its address, or paste a link to its listing, and we’ll work out a value range from recent sales of similar homes near it.' );
			var back = d.homes.length ? function () { draw( d ); } : null;
			function show( form, focus ) {
				fill( el, h( 'h2', {}, 'My homes' ), intro, form );
				if ( focus ) { form.querySelector( 'select, input' ).focus(); }
			}
			function card( home, tell ) {
				var f = home.facts;
				var facts = homeFacts( f, ctx ) + ( f.zip ? ', ' + f.zip : '' );
				var remove = h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () {
					if ( remove.textContent === 'Remove' ) { remove.textContent = 'Remove for good?'; return; }
					ctx.api( api + 'homes/' + home.id, { method: 'DELETE' } ).then( function ( n ) { ctx.say( 'Home removed.' ); draw( n ); } ).catch( fail( ctx ) );
				}, onblur: function () { remove.textContent = 'Remove'; } }, 'Remove' );
				return h( 'article', { class: many ? 'rm-home__body' : 'dos-acct-card' },
					many ? null : h( 'h3', {}, home.title ),
					h( 'p', { class: 'rm-fine' }, ( many || home.title === d.tags[ f.tag ] ? '' : d.tags[ f.tag ] + '. ' ) + ( f.address && f.address !== home.title ? f.address + ', ' + home.city + '. ' : many ? '' : home.city + '. ' ) + facts + '.' ),
					value( home, ctx, tell ),
					h( 'div', { class: 'dos-acct__row rm-actions' }, h( 'button', { type: 'button', class: 'dos-acct-link', onclick: function () { show( editForm( home, d, ctx, draw, back ), true ); } }, 'Change' ), remove )
				);
			}
			if ( ! d.homes.length ) {
				show( addForm( d, ctx, draw, null ), false );
				return;
			}
			fill( el,
				h( 'div', { class: 'rm-head' }, h( 'h2', {}, 'My homes' ), d.homes.length < d.max ? h( 'button', { type: 'button', class: 'dos-acct-btn dos-acct-btn--quiet', onclick: function () { show( addForm( d, ctx, draw, back ), true ); } }, 'Add a home' ) : null ),
				many ? h( 'div', { class: 'rm-homes' }, d.homes.map( function ( home ) {
					return row( home, d.tags[ home.facts.tag ], function ( tell ) { return card( home, tell ); }, open, ctx );
				} ) ) : card( d.homes[ 0 ] )
			);
			var at = go && many ? d.homes.findIndex( function ( home ) { return home.id === go; } ) : -1;
			if ( at > 0 ) { el.querySelectorAll( '.rm-home' )[ at ].scrollIntoView( { block: 'start' } ); }
			go = 0;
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
