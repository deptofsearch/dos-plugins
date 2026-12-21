<?php
/** DoS Leads: queue without constants, send at shutdown only when the response can be handed back first. */

require __DIR__ . '/wp-stubs-dos-leads.php';
load_dos_leads();

use DOS_Leads\Sender;

$db               = $GLOBALS['wpdb'];
$GLOBALS['reply'] = reply( 200, array( 'ok' => true ) );
function lead() { return dos_lead( 'contact.message', array( 'person' => array( 'email' => 'pat@example.com' ), 'context' => array( 'list' => array(), 'note' => 'a/b é' ) ) ); }

echo "--- constants missing ---\n";
$id = lead();
check( 'still queued', is_string( $id ) && 1 === count( $db->rows ) && 'pending' === $db->rows[0]['status'] );
do_stub_action( 'shutdown' );
Sender::send_due();
Sender::send( $db->rows[0]['id'] );
check( 'never sent, never claimed', array() === $GLOBALS['posts_out'] && 'pending' === $db->rows[0]['status'] );

define( 'DOS_LEADS_SITE', 'test' );
define( 'DOS_LEADS_KEY', '0123456789abcdef0123456789abcdef' );
define( 'DOS_LEADS_URL', 'https://example.com/hook' );

echo "--- queued before the site key was set ---\n";
$before           = $db->rows[0]['body'];
$GLOBALS['reply'] = reply( 503 );
Sender::send_due();
$first = $GLOBALS['posts_out'][0]['args']['body'];
check( 'site key is filled in before the first send', str_replace( '"site":{"key":""}', '"site":{"key":"test"}', $before ) === $first && $first === $db->rows[0]['body'] );
$db->rows[0]['next_attempt_at'] = gmdate( 'Y-m-d H:i:s', time() - 1 );
Sender::send_due();
check( 'and the bytes stay the same after that', $first === $GLOBALS['posts_out'][1]['args']['body'] );

echo "--- configured and running: waiting leads are not emailed ---\n";
$db->rows[0]['status'] = 'pending';
$GLOBALS['options'][ DOS_Leads\Schedule::LAST_RUN_OPTION ] = time();
DOS_Leads\Schedule::run_daily();
check( 'no email', array() === $GLOBALS['mail'] );
$GLOBALS['options'][ DOS_Leads\Schedule::LAST_RUN_OPTION ] = time() - 1000;
DOS_Leads\Schedule::run_daily();
check( 'emailed once cron is stale, naming only that', 1 === count( $GLOBALS['mail'] ) && false !== strpos( $GLOBALS['mail'][0]['message'], "job isn't running" ) && false === strpos( $GLOBALS['mail'][0]['message'], 'configured' ) );

echo "--- shutdown without a finish function ---\n";
$db->rows             = array();
$GLOBALS['posts_out'] = array();
$GLOBALS['reply']     = reply( 200, array( 'ok' => true ) );
lead();
check( 'nothing is sent inline', array() === $GLOBALS['posts_out'] );
do_stub_action( 'shutdown' );
check( 'left for cron', array() === $GLOBALS['posts_out'] && 'pending' === $db->rows[0]['status'] );

echo "--- shutdown with one ---\n";
if ( ! function_exists( 'litespeed_finish_request' ) && ! function_exists( 'fastcgi_finish_request' ) ) {
	eval( 'function litespeed_finish_request() { $GLOBALS["finished"] = count( $GLOBALS["posts_out"] ); }' );
}
$db->rows = array();
lead();
lead();
check( 'one shutdown hook for the request', 1 === count( $GLOBALS['actions']['shutdown'] ) );
do_stub_action( 'shutdown' );
check( 'response handed back before the first post', 0 === ( $GLOBALS['finished'] ?? null ) );
check( 'both sent', 2 === count( $GLOBALS['posts_out'] ) && 'sent' === $db->rows[0]['status'] && 'sent' === $db->rows[1]['status'] );

finish();
