<?php
/** DoS Leads: cron health, the daily email, admin notices, the page and its nonce-checked buttons. */

require __DIR__ . '/wp-stubs-dos-leads.php';
load_dos_leads();

use DOS_Leads\Admin;
use DOS_Leads\Outbox;
use DOS_Leads\Schedule;

$db = $GLOBALS['wpdb'];
function out( $fn ) { ob_start(); $fn(); return ob_get_clean(); }
function run( $fn ) {
	try { $fn(); } catch ( RuntimeException $e ) { return $e->getMessage(); }
	return '';
}

echo "--- cron ---\n";
Schedule::hooks();
check( 'five minute interval', 300 === Schedule::intervals( array() )[ Schedule::INTERVAL ]['interval'] );
Schedule::ensure_scheduled();
check( 'both jobs scheduled', Schedule::INTERVAL === $GLOBALS['cron'][ Schedule::SEND_HOOK ] && 'daily' === $GLOBALS['cron'][ Schedule::DAILY_HOOK ] );
check( 'a new install is not stale', ! Schedule::stale() );
$GLOBALS['options'][ Schedule::SINCE_OPTION ] = time() - 1000;
check( 'stale when it never ran', Schedule::stale() );
Schedule::run_send();
check( 'a run is recorded', Schedule::last_run() >= time() - 2 && ! Schedule::stale() );
$GLOBALS['options'][ Schedule::LAST_RUN_OPTION ] = time() - 901;
check( 'stale after 15 minutes', Schedule::stale() );

echo "--- daily email ---\n";
dos_lead( 'contact.message', array( 'person' => array( 'email' => 'pat@example.com', 'name' => 'Pat Seller' ) ) );
Schedule::run_daily();
check( 'waiting leads are reported while unconfigured and cron is stale', 1 === count( $GLOBALS['mail'] ) );
$m = $GLOBALS['mail'][0];
check( 'the subject and body count them and say why', false !== strpos( $m['subject'], '1 lead is waiting' ) && false !== strpos( $m['message'], "because DoS Leads isn't configured" ) && false !== strpos( $m['message'], "because the 5-minute job isn't running" ) && false !== strpos( $m['message'], Admin::url() ) && false === strpos( $m['subject'] . $m['message'], 'pat' ) && false === strpos( $m['message'], 'Pat' ) );
Schedule::run_daily();
check( 'once a day', 1 === count( $GLOBALS['mail'] ) );

echo "--- admin visit ---\n";
check( 'hooked on admin_init', in_array( array( Schedule::class, 'admin_check' ), $GLOBALS['actions']['admin_init'], true ) );
unset( $GLOBALS['options'][ Schedule::MAILED_OPTION ] );
$GLOBALS['mail'] = array();
$GLOBALS['can']  = false;
Schedule::admin_check();
check( 'not for non-administrators', array() === $GLOBALS['mail'] );
$GLOBALS['can'] = true;
Schedule::admin_check();
check( 'an administrator visit sends it', 1 === count( $GLOBALS['mail'] ) );
unset( $GLOBALS['options'][ Schedule::MAILED_OPTION ] );
Schedule::admin_check();
check( 'checked once a day', 1 === count( $GLOBALS['mail'] ) );

$GLOBALS['options'][ Schedule::LAST_RUN_OPTION ] = time();
$GLOBALS['mail'] = array();
Schedule::run_daily();
check( 'unconfigured alone names only that', 1 === count( $GLOBALS['mail'] ) && false !== strpos( $GLOBALS['mail'][0]['message'], "isn't configured" ) && false === strpos( $GLOBALS['mail'][0]['message'], '5-minute' ) );

$GLOBALS['mail'] = array();
unset( $GLOBALS['options'][ Schedule::MAILED_OPTION ] );
$db->rows[0]['status'] = 'sent';
Schedule::run_daily();
check( 'none while nothing has failed or is waiting', array() === $GLOBALS['mail'] );
$db->rows[0]['status'] = 'failed';
$GLOBALS['options'][ Schedule::LAST_RUN_OPTION ] = time() - 901;
Schedule::run_daily();
Schedule::run_daily();
$first = $GLOBALS['mail'][0];
check( 'one a day, to the admin address', 1 === count( $GLOBALS['mail'] ) && 'admin@example.com' === $first['to'] );
check( 'count and link only', false !== strpos( $first['message'], '1 lead ' ) && false !== strpos( $first['message'], Admin::url() ) && false === strpos( $first['subject'] . $first['message'], 'pat' ) && false === strpos( $first['message'], 'Pat' ) );
$GLOBALS['options'][ Schedule::MAILED_OPTION ] = '2000-01-01';
Schedule::run_daily();
check( 'again the next day', 2 === count( $GLOBALS['mail'] ) );

echo "--- notices ---\n";
$html = out( array( Admin::class, 'notices' ) );
check( 'names each missing constant', false !== strpos( $html, 'DOS_LEADS_SITE is missing' ) && false !== strpos( $html, 'DOS_LEADS_KEY is missing' ) && false !== strpos( $html, 'DOS_LEADS_URL is missing' ) );
check( 'says cron is not running', false !== strpos( $html, 'cron has not run' ) );
check( 'says leads failed', false !== strpos( $html, '1 lead could not be sent' ) );
$GLOBALS['can'] = false;
check( 'nothing for non-administrators', '' === out( array( Admin::class, 'notices' ) ) && '' === out( array( Admin::class, 'render' ) ) );
$GLOBALS['can'] = true;

echo "--- page ---\n";
define( 'DOS_LEADS_KEY', 'zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz' );
Admin::menu();
check( 'a Settings page for administrators', 'manage_options' === $GLOBALS['menu'][2] && Admin::PAGE === $GLOBALS['menu'][3] );
$html = out( array( Admin::class, 'render' ) );
check( 'email masked', 'p***@example.com' === Admin::mask_email( 'pat@example.com' ) && false !== strpos( $html, 'p***@example.com' ) && false === strpos( $html, 'pat@example.com' ) && false === strpos( $html, 'Pat Seller' ) );
check( 'the key is never shown', false === strpos( $html, DOS_LEADS_KEY ) );

echo "--- resend and delete ---\n";
$_POST = array( 'lead' => (string) $db->rows[0]['id'] );
check( 'no nonce, no resend', 'bad nonce' === run( array( Admin::class, 'handle_resend' ) ) && 'failed' === $db->rows[0]['status'] );
check( 'no nonce, no delete', 'bad nonce' === run( array( Admin::class, 'handle_delete' ) ) && 1 === count( $db->rows ) );
$_POST['_wpnonce'] = 'nonce-dos_leads_row_' . $db->rows[0]['id'];
$GLOBALS['can']    = false;
check( 'not for non-administrators', 'wp_die' === run( array( Admin::class, 'handle_delete' ) ) && 1 === count( $db->rows ) );
$GLOBALS['can'] = true;
check( 'resend', 'redirect' === run( array( Admin::class, 'handle_resend' ) ) && 'pending' === $db->rows[0]['status'] );
check( 'delete', 'redirect' === run( array( Admin::class, 'handle_delete' ) ) && array() === $db->rows );

echo "--- deactivate ---\n";
Schedule::deactivate();
check( 'jobs cleared', array() === $GLOBALS['cron'] );

finish();
