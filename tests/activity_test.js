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

console.log( 'ok' );
