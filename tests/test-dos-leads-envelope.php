<?php
/**
 * DoS Leads: the dos.lead/1 envelope, the constants check and the signature. The vector must also be
 * accepted by the intake's own check.
 */

require __DIR__ . '/wp-stubs-dos-leads.php';
load_dos_leads();

use DOS_Leads\Config;
use DOS_Leads\Envelope;
use DOS_Leads\Sender;

$_SERVER['REMOTE_ADDR']  = '192.0.2.10';
$_SERVER['REQUEST_URI']  = '/sell/?secret=abc';
$_SERVER['HTTP_REFERER'] = 'https://example.com/dashboard/?t=private#x';

echo "--- signature ---\n";
$body = '{"schema":"dos.lead/1","site":{"key":"test"}}';
check(
	'fixed vector',
	't=1700000000,v1=d59d2bd55754cdbe173a98cec90bbf2ea43334050754c1c0c324d59cb1c5145d' === Sender::sign( $body, 1700000000, '0123456789abcdef0123456789abcdef' )
);

echo "--- constants ---\n";
check( 'all missing', array( 'missing', 'missing', 'missing' ) === array_values( Config::status() ) && ! Config::ready() && ! dos_leads_ready() );
check( 'site pattern', Config::valid( Config::SITE, 'fsbo-test1' ) && ! Config::valid( Config::SITE, '-x' ) && ! Config::valid( Config::SITE, 'Fsbo' ) && ! Config::valid( Config::SITE, str_repeat( 'a', 64 ) ) && ! Config::valid( Config::SITE, "a\n" ) );
check( 'key needs 32 characters', Config::valid( Config::KEY, str_repeat( 'k', 32 ) ) && ! Config::valid( Config::KEY, str_repeat( 'k', 31 ) ) );
check( 'url must be https', Config::valid( Config::URL, 'https://example.com/hook' ) && ! Config::valid( Config::URL, 'http://example.com/hook' ) && ! Config::valid( Config::URL, 'https://' ) );
define( 'DOS_LEADS_SITE', 'test' );
define( 'DOS_LEADS_URL', 'https://example.com:5678/hook' );
check( 'status names what is wrong', array( Config::SITE => '', Config::KEY => 'missing', Config::URL => 'malformed' ) === Config::status() && ! Config::ready() );

check( 'url must be one WordPress will post to', ! Config::valid( Config::URL, 'https://example.com:5678/hook' ) && ! Config::valid( Config::URL, 'https://10.0.0.5/hook' ) && Config::valid( Config::URL, 'https://example.com:8080/hook' ) );

echo "--- envelope ---\n";
$data = array(
	'person'  => array( 'email' => '  Pat@Example.COM ', 'name' => 'Pat <b>Seller</b>', 'phone' => '555 010 0000' ),
	'consent' => array( 'share_with_agent' => true, 'contact_by_phone' => true, 'text' => 'I agree.', 'text_version' => 'v1' ),
	'intent'  => 'sell',
	'context' => array( 'price' => 100 ),
);
$lead = Envelope::build( 'seller.agent_request', $data );
$e    = json_decode( $lead['body'], true );
check( 'required fields', 'dos.lead/1' === $e['schema'] && 'seller.agent_request' === $e['type'] && 'test' === $e['site']['key'] && $lead['event_id'] === $e['event_id'] );
check( 'occurred_at is UTC ISO 8601', (bool) preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $e['occurred_at'] ) );
check( 'email lowercased and trimmed', 'pat@example.com' === $e['person']['email'] );
check( 'name is plain text', 'Pat Seller' === $e['person']['name'] );
check( 'consent flags are booleans, unset is false', true === $e['consent']['share_with_agent'] && false === $e['consent']['contact_by_text'] && false === $e['consent']['marketing_email'] );
check( 'plugin adds agreed_at, form_url, ip_hash', $e['consent']['agreed_at'] === $e['occurred_at'] && 'https://example.com/sell/' === $e['consent']['form_url'] && 64 === strlen( $e['consent']['ip_hash'] ) );
check( 'attribution drops query strings', array( 'page_url' => 'https://example.com/sell/', 'referrer' => 'https://example.com/dashboard/' ) === $e['attribution'] );
check( 'the IP is nowhere in the body', false === strpos( $lead['body'], '192.0.2.10' ) );
check( 'empty context is an object', false !== strpos( Envelope::build( 'contact.message', array( 'person' => $data['person'] ) )['body'], '"context":{}' ) );
check( 'caller event_id is used', '11111111-2222-4333-8444-555555555555' === Envelope::build( 'contact.message', array( 'event_id' => '11111111-2222-4333-8444-555555555555', 'person' => $data['person'] ) )['event_id'] );

$v5 = '2ED6657D-E927-568B-95E1-2665A8AEA6A2';
check( 'a v5 event_id is accepted and lowercased', strtolower( $v5 ) === Envelope::build( 'contact.message', array( 'event_id' => $v5, 'person' => $data['person'] ) )['event_id'] );
$note = "Great \u{1F600} caf\u{E9}";
$body = Envelope::build( 'contact.message', array( 'person' => $data['person'], 'context' => array( 'note' => $note ) ) )['body'];
check( 'the body is pure ASCII and decodes to the same note', ! preg_match( '/[^\x00-\x7F]/', $body ) && $note === json_decode( $body, true )['context']['note'] );

define( 'REST_REQUEST', true );
$e = json_decode( Envelope::build( 'contact.message', array( 'person' => $data['person'] ) )['body'], true );
check( 'in a REST call the page is the referrer', 'https://example.com/dashboard/' === $e['consent']['form_url'] && 'https://example.com/dashboard/' === $e['attribution']['page_url'] );

echo "--- refusals ---\n";
function code_of( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : ''; }
check( 'unknown type', 'dos_leads_type' === code_of( Envelope::build( 'seller.other', $data ) ) );
check( 'no email', 'dos_leads_email' === code_of( Envelope::build( 'contact.message', array() ) ) );
check( 'bad email', 'dos_leads_email' === code_of( Envelope::build( 'contact.message', array( 'person' => array( 'email' => 'nope' ) ) ) ) );
check( 'bad event_id', 'dos_leads_event_id' === code_of( Envelope::build( 'contact.message', array( 'event_id' => 'abc', 'person' => $data['person'] ) ) ) );
check( 'a UUID with a line break or a missing group is refused', 'dos_leads_event_id' === code_of( Envelope::build( 'contact.message', array( 'event_id' => "11111111-2222-4333-8444-555555555555\n", 'person' => $data['person'] ) ) ) && 'dos_leads_event_id' === code_of( Envelope::build( 'contact.message', array( 'event_id' => '11111111-2222-4333-555555555555', 'person' => $data['person'] ) ) ) );
check( 'over 64 KB', 'dos_leads_too_big' === code_of( Envelope::build( 'contact.message', array( 'person' => $data['person'], 'context' => array( 'note' => str_repeat( 'x', 65536 ) ) ) ) ) );
check( 'just under 64 KB is fine', ! is_wp_error( Envelope::build( 'contact.message', array( 'person' => $data['person'], 'context' => array( 'note' => str_repeat( 'x', 64000 ) ) ) ) ) );
check( 'all listed types build', 13 === count( Envelope::TYPES ) && ! array_filter( Envelope::TYPES, function ( $t ) use ( $data ) { return is_wp_error( Envelope::build( $t, $data ) ); } ) );

finish();
