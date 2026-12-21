<?php
/** DoS Leads: idempotent queueing, the atomic claim, each reply code, the retry schedule and cleanup. */

define( 'DOS_LEADS_SITE', 'test' );
define( 'DOS_LEADS_KEY', '0123456789abcdef0123456789abcdef' );
define( 'DOS_LEADS_URL', 'https://example.com/hook' );
require __DIR__ . '/wp-stubs-dos-leads.php';
load_dos_leads();

use DOS_Leads\Outbox;
use DOS_Leads\Sender;

$db = $GLOBALS['wpdb'];
function lead() { return dos_lead( 'contact.message', array( 'person' => array( 'email' => 'pat@example.com' ) ) ); }
function fresh() { $GLOBALS['wpdb']->rows = array(); $GLOBALS['posts_out'] = array(); }
function row( $i = 0 ) { return $GLOBALS['wpdb']->rows[ $i ]; }
/** Make the first row due now. */
function due_now() { $GLOBALS['wpdb']->rows[0]['next_attempt_at'] = gmdate( 'Y-m-d H:i:s', time() - 1 ); }
/** Seconds from now to a stored UTC time. */
function from_now( $t ) { return strtotime( $t . ' UTC' ) - time(); }

echo "--- install ---\n";
$GLOBALS['dbdelta_fails'] = true;
Outbox::maybe_install();
Outbox::maybe_install();
check( 'a failed create backs off for 10 minutes', 1 === count( $GLOBALS['dbdelta'] ) && 600 === $GLOBALS['transients'][ Outbox::INSTALL_WAIT ][1] && false === get_option( Outbox::VERSION_OPTION ) );
check( 'the LIKE pattern is escaped', 'wp\\_dos\\_lead\\_outbox' === $db->like, $db->like );
delete_transient( Outbox::INSTALL_WAIT );
$GLOBALS['dbdelta_fails'] = false;
$GLOBALS['dbdelta']       = array();
$db->upper                = true;
Outbox::maybe_install();
check( 'a table reported in another case counts', Outbox::DB_VERSION === get_option( Outbox::VERSION_OPTION ) );
$db->upper = false;
check( 'table created with a unique event_id', 1 === count( $GLOBALS['dbdelta'] ) && false !== strpos( $GLOBALS['dbdelta'][0], 'UNIQUE KEY event_id (event_id)' ) && false !== strpos( $GLOBALS['dbdelta'][0], 'wp_dos_lead_outbox' ) );
Outbox::maybe_install();
check( 'not re-run at the same schema version', 1 === count( $GLOBALS['dbdelta'] ) );

echo "--- queue ---\n";
$id = lead();
check( 'returns the event_id', is_string( $id ) && $id === row()['event_id'] );
$again = dos_lead( 'contact.message', array( 'event_id' => $id, 'person' => array( 'email' => 'other@example.com' ) ) );
check( 'same event_id adds no row and returns the same id', $again === $id && 1 === count( $db->rows ) && false !== strpos( row()['body'], 'pat@example.com' ) );
check( 'queued pending and due', 'pending' === row()['status'] && from_now( row()['next_attempt_at'] ) <= 0 && array( row()['id'] ) === Outbox::due() );

echo "--- claim ---\n";
$claimed = Outbox::claim( row()['id'] );
check( 'the try is counted at claim time', $claimed && 1 === (int) $claimed->attempts && 1 === row()['attempts'] );
check( 'claimed for 60 seconds', $claimed && 'sending' === row()['status'] && abs( from_now( row()['claimed_until'] ) - 60 ) <= 2 );
check( 'cannot be claimed again while held', null === Outbox::claim( row()['id'] ) && array() === Outbox::due() );
$db->rows[0]['claimed_until'] = gmdate( 'Y-m-d H:i:s', time() - 1 );
$second = Outbox::claim( row()['id'] );
check( 'claimable again once the hold passes', $second && $second->claim_token !== $claimed->claim_token );
Outbox::mark_sent( $claimed, 200 );
check( 'a worker that lost its claim changes nothing', 'sending' === row()['status'] && null !== row()['body'] );

foreach ( array( 0, 2 ) as $affected ) {
	fresh();
	lead();
	$GLOBALS['reply'] = reply( 200, array( 'ok' => true ) );
	$db->affected     = $affected;
	Sender::send( row()['id'] );
	check( "no send when the claim changes $affected rows", array() === $GLOBALS['posts_out'] );
}

echo "--- the request ---\n";
fresh();
lead();
$queued           = row()['body'];
$GLOBALS['reply'] = reply( 200, array( 'ok' => true, 'duplicate' => false ) );
Sender::send_due();
$sent = $GLOBALS['posts_out'][0];
check( 'posts the queued bytes to the intake', 'https://example.com/hook' === $sent['url'] && $sent['args']['body'] === $queued );
check( 'timeout 20, no redirects, JSON', 20 === $sent['args']['timeout'] && 0 === $sent['args']['redirection'] && 'application/json' === $sent['args']['headers']['Content-Type'] );
preg_match( '/^t=(\d+),v1=([0-9a-f]{64})$/', $sent['args']['headers']['X-DoS-Signature'], $m );
check( 'signature covers the bytes and a current time', $m && abs( time() - $m[1] ) <= 2 && hash_hmac( 'sha256', $m[1] . '.' . $queued, DOS_LEADS_KEY ) === $m[2] );
check( '200 marks sent and clears the body', 'sent' === row()['status'] && null === row()['body'] && null !== row()['sent_at'] && null === row()['claim_token'] );
Sender::send( row()['id'] );
check( 'a sent row is never sent again', 1 === count( $GLOBALS['posts_out'] ) );

echo "--- replies ---\n";
$cases = array(
	'200 duplicate'     => array( reply( 200, array( 'ok' => true, 'duplicate' => true ) ), 'sent' ),
	'200 without ok'    => array( reply( 200, '<html></html>' ), 'pending' ),
	'400'               => array( reply( 400, array( 'ok' => false, 'reason' => 'type missing' ) ), 'failed' ),
	'413'               => array( reply( 413 ), 'failed' ),
	'401'               => array( reply( 401, array( 'ok' => false, 'reason' => 'signature not accepted' ) ), 'pending' ),
	'503'               => array( reply( 503 ), 'pending' ),
	'500'               => array( reply( 500 ), 'pending' ),
	'timeout (WP_Error)' => array( new WP_Error( 'http', 'timed out' ), 'pending' ),
);
foreach ( $cases as $label => $case ) {
	fresh();
	lead();
	$GLOBALS['reply'] = $case[0];
	Sender::send_due();
	check( "$label leaves the row {$case[1]}", $case[1] === row()['status'] && 1 === row()['attempts'] && ( 'sent' === $case[1] ) === ( null === row()['body'] ), row()['status'] );
}
fresh();
lead();
$GLOBALS['reply'] = reply( 400, array( 'ok' => false, 'reason' => 'type missing' ) );
Sender::send_due();
check( 'the last reply is kept for the admin list', 400 === row()['last_code'] && 'type missing' === row()['last_reason'] );

echo "--- schedule ---\n";
fresh();
lead();
$GLOBALS['reply'] = reply( 503 );
$first            = row()['body'];
$waits            = array( 300, 900, 3600, 10800, 21600, 43200 );
foreach ( $waits as $n => $wait ) {
	due_now();
	Sender::send_due();
	check( 'try ' . ( $n + 1 ) . " waits $wait s", 'pending' === row()['status'] && abs( from_now( row()['next_attempt_at'] ) - $wait ) <= 2 );
	check( '  and is not due before then', array() === Outbox::due() );
}
due_now();
Sender::send_due();
check( 'then failed, keeping the body', 'failed' === row()['status'] && 7 === row()['attempts'] && $first === row()['body'] );
check( 'every try sent the same bytes', 7 === count( $GLOBALS['posts_out'] ) && array( $first ) === array_values( array_unique( array_column( array_column( $GLOBALS['posts_out'], 'args' ), 'body' ) ) ) );
due_now();
Sender::send_due();
check( 'a failed row is left alone', 7 === count( $GLOBALS['posts_out'] ) );

echo "--- a send that keeps dying ---\n";
fresh();
lead();
$claims = 0;
for ( $i = 0; $i < 10; $i++ ) {
	if ( Outbox::claim( row()['id'] ) ) {
		$claims++;
		$db->rows[0]['claimed_until'] = gmdate( 'Y-m-d H:i:s', time() - 1 );
	}
}
check( 'claimed 7 times, then failed with its body', 7 === $claims && 'failed' === row()['status'] && 7 === row()['attempts'] && null !== row()['body'] && null === row()['claim_token'] && array() === Outbox::due() );
fresh();
lead();
$db->rows[0]['status']        = 'sending';
$db->rows[0]['attempts']      = 7;
$db->rows[0]['claimed_until'] = gmdate( 'Y-m-d H:i:s', time() - 1 );
$GLOBALS['reply']             = reply( 200, array( 'ok' => true ) );
Sender::send_due();
check( 'the job gives it up instead of sending it', array() === $GLOBALS['posts_out'] && 'failed' === row()['status'] );
$db->rows[0]['status']        = 'sending';
$db->rows[0]['claimed_until'] = gmdate( 'Y-m-d H:i:s', time() + 60 );
Sender::send( row()['id'] );
check( 'a live last try is left to finish', 'sending' === row()['status'] );

echo "--- lead data and database errors ---\n";
/** Whether every write that carries lead data or a reply reason ran with error output off. */
function all_quiet() {
	$hits = array_filter( $GLOBALS['wpdb']->writes, function ( $w ) {
		return preg_match( '/^INSERT|SET body = %s|last_code = %d, last_reason = %s/', $w['sql'] );
	} );
	return $hits && ! array_filter( $hits, function ( $w ) { return ! $w['suppressed']; } );
}
fresh();
$db->writes       = array();
lead();
$GLOBALS['reply'] = reply( 503 );
Sender::send_due();
due_now();
$GLOBALS['reply'] = reply( 400 );
Sender::send_due();
$claim = Outbox::claim( row()['id'] );
Outbox::set_body( (object) array( 'id' => row()['id'], 'claim_token' => 'none' ), '{"person":"pat@example.com"}' );
check( 'insert, body update, retry and failure are suppressed', 4 === count( preg_grep( '/^INSERT|SET body = %s|last_code = %d, last_reason = %s/', array_column( $db->writes, 'sql' ) ) ) && all_quiet() );
check( 'suppression is restored', false === $db->suppressed );
$db->suppressed = true;
lead();
check( 'to whatever it was before', true === $db->suppressed );
$db->suppressed = false;
fresh();
$log = tempnam( sys_get_temp_dir(), 'log' );
ini_set( 'error_log', $log );
$db->broken = true;
$out        = lead();
$db->broken = false;
$lines      = (string) file_get_contents( $log );
unlink( $log );
check( 'a failed insert is reported', is_wp_error( $out ) && 'dos_leads_db' === $out->get_error_code() && false === $db->suppressed );
check( 'and logged with a fixed line only', 1 === substr_count( $lines, "\n" ) && false !== strpos( $lines, 'DoS Leads: a queue write failed' ) && false === strpos( $lines, 'pat' ) && false === strpos( $lines, 'INSERT' ) );

fresh();
lead();
$db->rows[0]['status']   = 'failed';
$db->rows[0]['attempts'] = 7;

echo "--- resend and delete ---\n";
check( 'resend puts it back, due now', Outbox::resend( row()['id'] ) && 'pending' === row()['status'] && 0 === row()['attempts'] && array( row()['id'] ) === Outbox::due() );
Outbox::claim( row()['id'] );
check( 'a row in flight cannot be resent', ! Outbox::resend( row()['id'] ) );
check( 'delete removes it', Outbox::delete( row()['id'] ) && array() === $db->rows );

echo "--- counts and cleanup ---\n";
fresh();
lead();
lead();
lead();
$old                      = gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS );
$recent                   = gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS );
$db->rows[0]['status']    = 'failed';
$db->rows[0]['created_at'] = $recent;
$db->rows[1]['status']    = 'sent';
$db->rows[1]['sent_at']   = $recent;
$db->rows[1]['body']      = null;
check( 'counts', array( 'pending' => 1, 'failed' => 1, 'sent' => 1 ) === Outbox::counts() );
check( 'a 29 day old failed row is kept with its body', 0 === Outbox::cleanup() && null !== row()['body'] );
$db->rows[0]['created_at'] = $old;
$db->rows[1]['created_at'] = $old;
check( 'rows over 30 days are deleted', 2 === Outbox::cleanup() && 1 === count( $db->rows ) && 'pending' === row()['status'] );

finish();
