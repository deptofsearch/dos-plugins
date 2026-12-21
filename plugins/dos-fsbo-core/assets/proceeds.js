/* Seller net-proceeds calculator (0.10.1). Market-agnostic: the transfer-tax lines come from the
   fsbo_proceeds_taxes setting. FSBOProceeds.compute() is pure so it can be checked under node;
   FSBOProceeds.mount( element, config ) builds the form. Elements with data-fsbo-proceeds are
   mounted on load from window.fsboProceeds; the seller dashboard calls mount() itself. */
( function ( root ) {
	'use strict';

	var money = typeof Intl !== 'undefined' ? new Intl.NumberFormat( 'en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 } ) : null;

	function fmt( n ) {
		var v = Math.round( n );
		if ( money ) {
			return money.format( v );
		}
		return '$' + String( v ).replace( /\B(?=(\d{3})+(?!\d))/g, ',' );
	}

	function num( v ) {
		var n = parseFloat( String( v === undefined || v === null ? '' : v ).replace( /[$,\s%]/g, '' ) );
		return isFinite( n ) && n > 0 ? n : 0;
	}

	/* The rate that applies at this price: the highest tier whose "over" the price exceeds, else the base rate. */
	function rateFor( line, price ) {
		var rate = Number( line.rate ) || 0;
		var best = -1;
		( line.tiers || [] ).forEach( function ( tier ) {
			if ( price > Number( tier.over ) && Number( tier.over ) > best ) {
				best = Number( tier.over );
				rate = Number( tier.rate );
			}
		} );
		return rate;
	}

	function rateText( line, rate ) {
		var shown = String( Math.round( rate * 10000 ) / 10000 );
		return 'per_1000' === line.basis ? '$' + Number( rate ).toFixed( 2 ) + ' per $1,000' : shown + '%';
	}

	/* inputs: { price, payoff, agentPct, escrowPct, other, toggles: { label: true } } */
	function compute( config, inputs ) {
		var price = num( inputs.price );
		var rows = [];
		var agent = price * num( inputs.agentPct ) / 100;
		var escrow = price * num( inputs.escrowPct ) / 100;
		rows.push( { label: 'Buyer’s agent fee', note: num( inputs.agentPct ) + '%', amount: agent } );
		rows.push( { label: 'Escrow and title', note: num( inputs.escrowPct ) + '%', amount: escrow } );
		( ( config && config.taxes ) || [] ).forEach( function ( line ) {
			if ( line.toggle_label && ! ( inputs.toggles && inputs.toggles[ line.toggle_label ] ) ) {
				return;
			}
			var rate = rateFor( line, price );
			var amount = 'per_1000' === line.basis ? price / 1000 * rate : price * rate / 100;
			rows.push( { label: line.label, note: rateText( line, rate ), amount: amount } );
		} );
		rows.push( { label: 'Other costs', note: '', amount: num( inputs.other ) } );
		rows.push( { label: 'Mortgage payoff', note: '', amount: num( inputs.payoff ) } );
		var total = rows.reduce( function ( sum, row ) { return sum + row.amount; }, 0 );
		return { price: price, rows: rows, total: total, net: price - total };
	}

	function cityKey( name ) {
		return String( name || '' ).trim().replace( /\s+/g, ' ' ).toLowerCase();
	}

	/* Toggle labels to start ticked for a home in this city: a line with that toggle lists the city (0.24.0). */
	function autoToggles( config, city ) {
		var key = cityKey( city );
		var out = [];
		( ( config && config.taxes ) || [] ).forEach( function ( line ) {
			if ( key && line.toggle_label && ( line.cities || [] ).indexOf( key ) > -1 && out.indexOf( line.toggle_label ) < 0 ) {
				out.push( line.toggle_label );
			}
		} );
		return out;
	}

	function el( tag, attrs, kids ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( 'text' === key ) {
				node.textContent = attrs[ key ];
			} else {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( kids || [] ).forEach( function ( kid ) {
			if ( kid ) {
				node.appendChild( kid );
			}
		} );
		return node;
	}

	var seq = 0;

	/* opts.city (dashboard only): tick the boxes whose lines list that city, and say why. */
	function mount( host, config, opts ) {
		if ( ! host || host.getAttribute( 'data-mounted' ) ) {
			return;
		}
		host.setAttribute( 'data-mounted', '1' );
		host.innerHTML = '';
		seq += 1;
		var id = 'fsbo-pr-' + seq;
		var fields = {};

		function field( key, label, value, opts ) {
			opts = opts || {};
			var input = el( 'input', { type: 'text', inputmode: 'decimal', id: id + '-' + key, value: value, autocomplete: 'off' } );
			fields[ key ] = input;
			input.addEventListener( 'input', update );
			return el( 'div', { 'class': 'fsbo-proceeds-field' }, [
				el( 'label', { 'for': id + '-' + key, text: label } ),
				el( 'div', { 'class': 'fsbo-proceeds-input' + ( opts.prefix ? ' has-prefix' : '' ) + ( opts.suffix ? ' has-suffix' : '' ) }, [
					opts.prefix ? el( 'span', { 'aria-hidden': 'true', text: opts.prefix } ) : null,
					input,
					opts.suffix ? el( 'span', { 'aria-hidden': 'true', text: opts.suffix } ) : null
				] ),
				opts.hint ? el( 'small', { text: opts.hint } ) : null
			] );
		}

		var toggles = [];
		( ( config && config.taxes ) || [] ).forEach( function ( line ) {
			if ( line.toggle_label && toggles.indexOf( line.toggle_label ) < 0 ) {
				toggles.push( line.toggle_label );
			}
		} );
		var boxes = {};
		var city = opts && opts.city ? String( opts.city ).trim() : '';
		// 0.34.0, the net proceeds view: the dashboard can start the price at the listing's asking price or
		// the estimate's midpoint, and keep an approximate loan payoff in this browser only (opts.payoffKey).
		// The payoff never goes to the server, so no admin screen or export can show it.
		var startPrice = opts && Number( opts.price ) > 0 ? String( Math.round( Number( opts.price ) ) ) : '';
		var priceHint = startPrice && opts.priceNote ? String( opts.priceNote ) : '';
		var payoffKey = opts && opts.payoffKey ? 'fsboPayoff:' + String( opts.payoffKey ) : '';
		var savedPayoff = '';
		try {
			savedPayoff = payoffKey ? ( window.localStorage.getItem( payoffKey ) || '' ) : '';
		} catch ( e ) {}
		var auto = autoToggles( config, city );

		var form = el( 'div', { 'class': 'fsbo-proceeds-form' }, [
			field( 'price', 'Sale price', startPrice, { prefix: '$', hint: priceHint } ),
			field( 'payoff', 'Mortgage payoff', savedPayoff, { prefix: '$', hint: payoffKey ? 'Saved in this browser only.' : '' } ),
			field( 'agent', 'Buyer’s agent fee', '2.5', { suffix: '%' } ),
			field( 'escrow', 'Escrow and title', '1', { suffix: '%', hint: 'Estimate, get a quote.' } ),
			field( 'other', 'Other costs', '', { prefix: '$' } )
		] );
		var checks = toggles.map( function ( label, i ) {
			var box = el( 'input', { type: 'checkbox', id: id + '-t' + i } );
			box.checked = auto.indexOf( label ) > -1;
			boxes[ label ] = box;
			box.addEventListener( 'change', update );
			return el( 'label', { 'class': 'fsbo-proceeds-check', 'for': id + '-t' + i }, [ box, el( 'span', { text: label } ) ] );
		} );
		var out = el( 'div', { 'class': 'fsbo-proceeds-out', 'aria-live': 'polite' } );

		host.appendChild( el( 'h3', { 'class': 'fsbo-proceeds-title', text: 'What will I keep?' } ) );
		host.appendChild( form );
		if ( checks.length ) {
			host.appendChild( el( 'div', { 'class': 'fsbo-proceeds-checks' }, checks ) );
			if ( auto.length ) {
				host.appendChild( el( 'p', { 'class': 'fsbo-proceeds-auto', text: 'Ticked for you because your listing is in ' + city + '. Untick it if that’s not right.' } ) );
			}
		}
		host.appendChild( out );
		host.appendChild( el( 'p', { 'class': 'fsbo-proceeds-note', text: 'Estimate only. Ask your escrow company for a seller net sheet.' } ) );

		function update() {
			var picked = {};
			Object.keys( boxes ).forEach( function ( label ) {
				picked[ label ] = boxes[ label ].checked;
			} );
			var result = compute( config, {
				price: fields.price.value, payoff: fields.payoff.value, agentPct: fields.agent.value,
				escrowPct: fields.escrow.value, other: fields.other.value, toggles: picked
			} );
			out.innerHTML = '';
			if ( ! result.price ) {
				out.appendChild( el( 'p', { 'class': 'fsbo-proceeds-empty', text: 'Enter a sale price to see an estimate.' } ) );
				return;
			}
			var table = el( 'table', { 'class': 'fsbo-proceeds-table' } );
			var body = el( 'tbody' );
			body.appendChild( el( 'tr', {}, [ el( 'th', { scope: 'row', text: 'Sale price' } ), el( 'td', { text: fmt( result.price ) } ) ] ) );
			result.rows.forEach( function ( row ) {
				if ( row.amount <= 0 ) {
					return;
				}
				body.appendChild( el( 'tr', {}, [
					el( 'th', { scope: 'row' }, [ document.createTextNode( row.label ), row.note ? el( 'small', { text: ' ' + row.note } ) : null ] ),
					el( 'td', { 'class': 'is-minus', text: '−' + fmt( row.amount ) } )
				] ) );
			} );
			table.appendChild( body );
			out.appendChild( table );
			out.appendChild( el( 'p', { 'class': 'fsbo-proceeds-net' + ( result.net < 0 ? ' is-negative' : '' ) }, [
				document.createTextNode( 'You keep about ' ),
				el( 'strong', { text: fmt( result.net ) } )
			] ) );
		}
		if ( payoffKey ) {
			fields.payoff.addEventListener( 'change', function () {
				try {
					if ( fields.payoff.value.trim() ) {
						window.localStorage.setItem( payoffKey, fields.payoff.value.trim().slice( 0, 20 ) );
					} else {
						window.localStorage.removeItem( payoffKey );
					}
				} catch ( e ) {}
			} );
		}
		update();
	}

	function mountAll() {
		var nodes = document.querySelectorAll( '[data-fsbo-proceeds]' );
		for ( var i = 0; i < nodes.length; i++ ) {
			mount( nodes[ i ], root.fsboProceeds || { taxes: [] } );
		}
	}

	var api = { compute: compute, rateFor: rateFor, autoToggles: autoToggles, mount: mount, format: fmt };
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
	if ( root && root.document ) {
		root.FSBOProceeds = api;
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', mountAll );
		} else {
			mountAll();
		}
	}
}( typeof window !== 'undefined' ? window : this ) );
