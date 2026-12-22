/* Pure helpers for the dashboard's showings and offers log and the agent card (0.11.0).
   No DOM here, so they can be checked under node (tests/activity_test.js). The dashboard reads
   them from window.FSBOActivity. */
( function ( root ) {
	'use strict';

	var DAY = 86400;
	var MONTHS = [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ];

	function plural( n, one, many ) {
		return n + ' ' + ( 1 === n ? one : many );
	}

	function money( value ) {
		return '$' + Number( value ).toLocaleString( 'en-US' );
	}

	/** "6 showings (9 groups) · 2 offers · highest $1,050,000" */
	function totalsLine( summary ) {
		var s = summary || {};
		var showings = s.showings || 0;
		var offers = s.offers || 0;
		if ( ! showings && ! offers ) {
			return 'No showings or offers logged yet.';
		}
		var parts = [ plural( showings, 'showing', 'showings' ) + ( showings ? ' (' + plural( s.groups || 0, 'group', 'groups' ) + ')' : '' ), plural( offers, 'offer', 'offers' ) ];
		if ( offers && null !== s.highest_offer && undefined !== s.highest_offer ) {
			parts.push( 'highest ' + money( s.highest_offer ) );
		}
		return parts.join( ' · ' );
	}

	/** Whole days from a Unix time (seconds) to now (seconds). */
	function daysSince( ts, nowSec ) {
		return Math.max( 0, Math.floor( ( nowSec - ts ) / DAY ) );
	}

	/** "2026-11-17" as "Nov 17", without a time zone shift. */
	function fmtDate( ymd ) {
		var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec( String( ymd || '' ) );
		return m ? MONTHS[ parseInt( m[ 2 ], 10 ) - 1 ] + ' ' + parseInt( m[ 3 ], 10 ) : String( ymd || '' );
	}

	var KINDS = { 'private': 'Private showing', open_house: 'Open house', virtual: 'Virtual showing' };
	var FINANCING = { cash: 'Cash', conventional: 'Conventional', fha_va: 'FHA or VA', other: 'Other' };
	var STATUSES = { received: 'Received', countered: 'Countered', accepted: 'Accepted', declined: 'Declined', expired: 'Expired' };

	/** One line for a log entry. */
	function entryLabel( entry ) {
		if ( 'offer' === entry.type ) {
			return 'Offer ' + money( entry.price ) + ' · ' + ( FINANCING[ entry.financing ] || entry.financing ) + ' · ' + ( STATUSES[ entry.status ] || entry.status );
		}
		var label = KINDS[ entry.kind ] || entry.kind;
		return 'open_house' === entry.kind ? label + ' · ' + plural( entry.groups || 1, 'group', 'groups' ) : label;
	}

	/**
	 * The weekly check-in: a live listing, live 7 days or more, whose last log entry is more than 7 days old
	 * (or that has none). Times are Unix seconds.
	 */
	function checkinDue( listing, nowSec ) {
		if ( ! listing || 'publish' !== listing.status || ! listing.live_since_ts || nowSec - listing.live_since_ts < 7 * DAY ) {
			return false;
		}
		var last = listing.activity && listing.activity.last_entry_ts ? listing.activity.last_entry_ts : 0;
		return nowSec - last > 7 * DAY;
	}

	/** "{n} days live · {views} views · {showings} showings logged" */
	function agentFacts( listing, nowSec ) {
		var activity = listing.activity || {};
		return plural( daysSince( listing.live_since_ts || nowSec, nowSec ), 'day', 'days' ) + ' live · ' + plural( listing.views || 0, 'view', 'views' ) + ' · ' + plural( activity.showings || 0, 'showing', 'showings' ) + ' logged';
	}

	/* The 30-day card's market summary (agent.summary). Competition in PHP words the email the same way. */

	function summaryHeading( s ) {
		// With recent sales only, there is nothing "for sale this week" to name.
		if ( ! has( s.total ) ) {
			return 'The market in ' + s.zip;
		}
		return ( 'zip' === s.basis ? 'Homes for sale in ' : 'Homes like yours in ' ) + s.zip + ' this week';
	}

	function has( value ) {
		return null !== value && undefined !== value;
	}

	/** Up to four { value, label } tiles, only for numbers there are. */
	function summaryTiles( s ) {
		var tiles = [];
		if ( has( s.total ) ) {
			var label = 'for sale';
			if ( has( s.monthAgo ) ) {
				label += s.total === s.monthAgo ? ', same as a month ago' : ', ' + ( s.total > s.monthAgo ? 'up' : 'down' ) + ' from ' + s.monthAgo + ' a month ago';
			}
			tiles.push( { value: String( s.total ), label: label } );
		}
		if ( has( s.medianPrice ) ) {
			tiles.push( { value: money( s.medianPrice ), label: 'median asking' + ( s.price ? ' · yours ' + money( s.price ) : '' ) } );
		}
		if ( has( s.medianDays ) ) {
			tiles.push( { value: plural( s.medianDays, 'day', 'days' ), label: 'median listed' + ( has( s.daysLive ) ? ' · yours ' + s.daysLive : '' ) } );
		}
		if ( s.cutsThisWeek > 0 ) {
			tiles.push( { value: String( s.cutsThisWeek ), label: 1 === s.cutsThisWeek ? 'price cut this week' : 'price cuts this week' } );
		}
		return tiles;
	}

	/** The sentence about recent sales, or '' with none. */
	function soldLine( s ) {
		var sold = s.sold;
		if ( ! sold || ! sold.count ) {
			return '';
		}
		var line = plural( sold.count, 'home', 'homes' ) + ( 'zip' === sold.basis ? '' : ' like yours' ) + ' sold in ' + s.zip + ' in the last 30 days';
		if ( has( sold.medianPrice ) ) {
			line += ', at a median ' + money( sold.medianPrice );
		}
		if ( has( sold.medianDays ) ) {
			line += ', ' + plural( sold.medianDays, 'day', 'days' ) + ' on market';
		}
		return line + '.';
	}

	function summaryNote( s ) {
		var parts = [];
		var similar = 'similar' === s.basis || !! ( s.sold && 'similar' === s.sold.basis );
		if ( s.similarText ) {
			parts.push( ( similar ? 'Similar means ' : 'Showing ' ) + s.similarText + '.' );
		}
		if ( s.checkedAt ) {
			parts.push( 'Checked ' + s.checkedAt + '.' );
		}
		if ( soldLine( s ) ) {
			parts.push( 'Recent sales are recorded late, so the last couple of weeks can run low.' );
		}
		return parts.join( ' ' );
	}

	/** The market card's sentence, from owner_view's agent.market. "Came off the market", as the check can't tell why. */
	function marketText( market ) {
		if ( 'gone' === market.type ) {
			return 'A home like yours in ' + market.zip + ' just came off the market. Want an agent’s take on where that leaves you?';
		}
		var facts = [];
		if ( market.beds ) {
			facts.push( market.beds + ' bd' );
		}
		if ( market.baths ) {
			facts.push( market.baths + ' ba' );
		}
		if ( market.sqft ) {
			facts.push( Number( market.sqft ).toLocaleString( 'en-US' ) + ' sq ft' );
		}
		var text = 'A home like yours just came on the market in ' + market.zip + ': ' + ( facts.length ? facts.join( ' · ' ) + ' at ' : 'asking ' ) + money( market.price ) + '.';
		if ( 'both' === market.type ) {
			return text + ' Another came off the market. Want an agent’s take on your price and where that leaves you?';
		}
		return text + ' Want an agent’s take on your price?';
	}

	/**
	 * What stands in the "Talk to an agent" spot for a set of listings: the button when any can be asked
	 * about, else a note for the latest request, else null. Sold listings count for neither. The server's
	 * can_request holds the 30-day rule, so there is no clock check here.
	 */
	function agentSpot( listings ) {
		var eligible = [];
		var last = 0;
		( listings || [] ).forEach( function ( listing ) {
			var agent = listing.agent;
			if ( ! agent || false === listing.own || 'fsbo_sold' === listing.status ) {
				return;
			}
			if ( agent.can_request ) {
				eligible.push( listing );
			} else {
				last = Math.max( last, agent.last_request_ts || 0 );
			}
		} );
		if ( eligible.length ) {
			return { type: 'button', eligible: eligible };
		}
		return last ? { type: 'note', ts: last } : null;
	}

	/**
	 * The same spot for a seller with no listing to ask about (none, or only sold ones): the button, or the
	 * note for 30 days after a request. Null once there is a listing, which agentSpot then speaks for.
	 * `seller` is the list response's agent; the server's `limited` holds the 30-day rule.
	 */
	function sellerSpot( seller, listings ) {
		var open = ( listings || [] ).some( function ( listing ) {
			return false !== listing.own && 'fsbo_sold' !== listing.status;
		} );
		if ( ! seller || open ) {
			return null;
		}
		return seller.limited ? { type: 'note', ts: seller.last_request_ts } : { type: 'button' };
	}

	/** A Unix time (seconds) as "Nov 17" in the seller's own time zone. */
	function sentNote( ts ) {
		return 'Agent request sent ' + new Date( ts * 1000 ).toLocaleDateString( 'en-US', { month: 'short', day: 'numeric' } ) + '. An agent will reach out.';
	}

	/** Showings, groups and offers summed over listings, for the overview tiles. */
	function sumActivity( listings ) {
		var out = { showings: 0, groups: 0, offers: 0, highest_offer: null };
		( listings || [] ).forEach( function ( listing ) {
			var a = listing.activity;
			if ( ! a ) {
				return;
			}
			out.showings += a.showings || 0;
			out.groups += a.groups || 0;
			out.offers += a.offers || 0;
			if ( null !== a.highest_offer && undefined !== a.highest_offer && ( null === out.highest_offer || a.highest_offer > out.highest_offer ) ) {
				out.highest_offer = a.highest_offer;
			}
		} );
		return out;
	}

	var api = { plural: plural, money: money, totalsLine: totalsLine, daysSince: daysSince, fmtDate: fmtDate, entryLabel: entryLabel, checkinDue: checkinDue, agentFacts: agentFacts, summaryHeading: summaryHeading, summaryTiles: summaryTiles, soldLine: soldLine, summaryNote: summaryNote, marketText: marketText, agentSpot: agentSpot, sellerSpot: sellerSpot, sentNote: sentNote, sumActivity: sumActivity };

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
	if ( root ) {
		root.FSBOActivity = api;
	}
}( typeof window !== 'undefined' ? window : this ) );
