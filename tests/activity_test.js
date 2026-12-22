/* node tests/activity_test.js: the dashboard's pure agent-button helpers. */
'use strict';

var assert = require( 'assert' );
var A = require( '../plugins/dos-fsbo-core/assets/activity-helpers.js' );

var DAY = 86400;
var now = 1800000000;
function listing( status, can, ts ) {
	return { status: status, agent: { can_request: can, last_request_ts: ts || 0 } };
}

assert.strictEqual( A.agentSpot( [] ), null );
assert.strictEqual( A.agentSpot( [ listing( 'fsbo_sold', false ) ] ), null );
assert.strictEqual( A.agentSpot( [ listing( 'fsbo_sold', false, now - DAY ) ] ), null );

var open = listing( 'draft', true );
var spot = A.agentSpot( [ listing( 'publish', false, now - DAY ), open ] );
assert.strictEqual( spot.type, 'button' );
assert.deepStrictEqual( spot.eligible, [ open ] );

assert.deepStrictEqual( A.agentSpot( [ listing( 'publish', false, now - 9 * DAY ), listing( 'draft', false, now - DAY ) ] ), { type: 'note', ts: now - DAY } );
// No client clock: an older timestamp still notes while the server says no; none at all shows nothing.
assert.deepStrictEqual( A.agentSpot( [ listing( 'publish', false, now - 40 * DAY ) ] ), { type: 'note', ts: now - 40 * DAY } );
assert.strictEqual( A.agentSpot( [ listing( 'publish', false ) ] ), null );
assert.strictEqual( A.agentSpot( [ { status: 'draft', own: false, agent: { can_request: true } } ] ), null );

assert.ok( /^Agent request sent [A-Z][a-z]{2} \d{1,2}\. An agent will reach out\.$/.test( A.sentNote( now ) ) );

var seller = { can_request: true, last_request_ts: 0, limited: false };
assert.deepStrictEqual( A.sellerSpot( seller, [] ), { type: 'button' } );
assert.deepStrictEqual( A.sellerSpot( seller, [ listing( 'fsbo_sold', false ) ] ), { type: 'button' } );
assert.strictEqual( A.sellerSpot( seller, [ listing( 'fsbo_sold', false ), listing( 'draft', true ) ] ), null );
assert.deepStrictEqual( A.sellerSpot( { can_request: false, last_request_ts: now, limited: true }, [] ), { type: 'note', ts: now } );
assert.strictEqual( A.sellerSpot( null, [] ), null );

// The 30-day card's market summary; the same wording as Competition's in PHP.
var s = { zip: '90012', basis: 'zip', total: 12, monthAgo: 10, medianPrice: 800000, price: 750000, medianDays: 1, daysLive: 31, cutsThisWeek: 1, checkedAt: 'March 1', similarText: 'all homes for sale in 90012', sold: { basis: 'similar', count: 1, medianPrice: 700000, medianDays: null } };
function and( over ) {
	return Object.assign( {}, s, over );
}
assert.strictEqual( A.summaryHeading( s ), 'Homes for sale in 90012 this week' );
assert.strictEqual( A.summaryHeading( and( { basis: 'similar' } ) ), 'Homes like yours in 90012 this week' );
assert.deepStrictEqual( A.summaryTiles( s ), [
	{ value: '12', label: 'for sale, up from 10 a month ago' },
	{ value: '$800,000', label: 'median asking · yours $750,000' },
	{ value: '1 day', label: 'median listed · yours 31' },
	{ value: '1', label: 'price cut this week' }
] );
assert.strictEqual( A.summaryTiles( and( { monthAgo: 20 } ) )[ 0 ].label, 'for sale, down from 20 a month ago' );
assert.strictEqual( A.summaryTiles( and( { monthAgo: 12 } ) )[ 0 ].label, 'for sale, same as a month ago' );
assert.strictEqual( A.summaryTiles( and( { monthAgo: null } ) )[ 0 ].label, 'for sale' );
assert.strictEqual( A.summaryTiles( and( { price: null, cutsThisWeek: 0 } ) ).length, 3 );
assert.strictEqual( A.summaryTiles( and( { price: null } ) )[ 1 ].label, 'median asking' );
assert.deepStrictEqual( A.summaryTiles( { zip: '90012', basis: 'similar' } ), [] );
assert.strictEqual( A.soldLine( s ), '1 home like yours sold in 90012 in the last 30 days, at a median $700,000.' );
assert.strictEqual( A.soldLine( and( { sold: { basis: 'zip', count: 4, medianPrice: null, medianDays: 9 } } ) ), '4 homes sold in 90012 in the last 30 days, 9 days on market.' );
assert.strictEqual( A.soldLine( and( { sold: undefined } ) ), '' );
assert.strictEqual( A.summaryNote( s ), 'Similar means all homes for sale in 90012. Checked March 1. Recent sales are recorded late, so the last couple of weeks can run low.' );
assert.strictEqual( A.summaryNote( and( { sold: undefined } ) ), 'Showing all homes for sale in 90012. Checked March 1.' );

assert.strictEqual( A.summaryHeading( { zip: '90012', basis: 'similar', sold: s.sold } ), 'The market in 90012' );

// The deep link: a notice when the form can't be opened. The function is taken from dashboard.js as it is.
var source = require( 'fs' ).readFileSync( require.resolve( '../plugins/dos-fsbo-core/assets/dashboard.js' ), 'utf8' );
var openLink = /\tfunction openAgentFromLink\(\) \{[\s\S]*?\n\t\}\n/.exec( source )[ 0 ];
function follow( search, eligible, editing ) {
	var seen = { said: null, opened: null };
	var fakeWindow = { location: { search: search, pathname: '/dashboard/', hash: '' }, history: { replaceState: function () {} } };
	new Function( 'window', 'URLSearchParams', 'agentEligible', 'state', 'say', 'render', 'openAgentForm', openLink + 'openAgentFromLink();' )(
		fakeWindow, URLSearchParams, function () { return eligible; }, { editing: editing || null },
		function ( kind, message ) { seen.said = message; }, function () {},
		function ( where, listing, trigger ) { seen.opened = where + ' ' + trigger; }
	);
	return seen;
}
var link = '?fsbo_agent=email_30_day&fsbo_for=7';
assert.deepStrictEqual( follow( link, [ { id: 7 } ] ), { said: null, opened: 'market:7 email_30_day' } );
assert.deepStrictEqual( follow( '?fsbo_agent=email_45_day&fsbo_for=7', [ { id: 7 } ] ), { said: null, opened: 'market:7 email_45_day' } );
assert.deepStrictEqual( follow( '?fsbo_agent=email_x_day&fsbo_for=7', [ { id: 7 } ] ), { said: null, opened: null } );
assert.deepStrictEqual( follow( link, [ { id: 8 } ] ), { said: 'This listing can’t take an agent request right now.', opened: null } );
assert.deepStrictEqual( follow( link, [ { id: 7 } ], 7 ), { said: null, opened: null } );
assert.deepStrictEqual( follow( '', [] ), { said: null, opened: null } );

console.log( 'ok' );
