<?php
/**
 * DoS Accounts' weekly report: which addresses are the owner's own, when it goes out, and that the
 * email holds counts and nothing about a member. Run: php tests/test-accounts-report.php
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'WEEK_IN_SECONDS', 604800 );
	$GLOBALS['opt']  = array();
	$GLOBALS['sent'] = array();
	$GLOBALS['ok']   = true;
	function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
	function update_option( $k, $v ) { $GLOBALS['opt'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); }
	function wp_timezone() { return new DateTimeZone( 'America/Los_Angeles' ); }
	function get_users( $q ) { return isset( $q['role'] ) ? $GLOBALS['users'] : array(); }
	function get_user_meta( $id, $k ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
	function apply_filters( $n, $v ) { return $v; }
	function admin_url( $p ) { return "https://example.com/wp-admin/$p"; }
	function number_format_i18n( $n ) { return number_format( $n ); }
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
	function esc_url( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
}

namespace DOS_Accounts {
	final class Settings {
		public static $all = array( 'report_to' => '', 'report_skip' => '' );
		public static function get( $k ) { return self::$all[ $k ]; }
		public static function site_name() { return 'Example'; }
	}
	final class Digests { const HOOK = 'x'; }
	final class Members {
		const ROLE = 'dos_member'; const OWNER = 'owner'; const FROM = 'from'; const LAST_VISIT = 'last'; const PREV_VISIT = 'prev';
		public static function is_member( $u ) { return ! empty( $u->member ); }
	}
	final class Mailer {
		public static function send_html( $to, $subject, $html, $text ) { $GLOBALS['sent'][] = array( $to, $subject, $html . $text ); return $GLOBALS['ok']; }
	}
	require dirname( __DIR__ ) . '/plugins/dos-accounts/includes/class-report.php';

	$pass = 0;
	$fail = 0;
	$is   = static function ( $name, $got, $want ) use ( &$pass, &$fail ) {
		if ( $got === $want ) { ++$pass; return; }
		++$fail;
		fwrite( STDERR, "  FAIL  $name: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n" );
	};

	$is( 'plus and Gmail dots are one mailbox', array( Report::mailbox( 'A.b+x@Gmail.com' ), Report::mailbox( 'a.b+x@example.com' ), Report::mailbox( 'none' ) ), array( 'ab@gmail.com', 'a.b@example.com', '' ) );
	$is( 'week starts Monday, site time', Report::monday( strtotime( '2026-11-02T07:30:00Z' ) )->format( 'c' ), '2026-10-26T00:00:00-07:00' );

	// Wednesday Dec 23. The report covers Dec 14 to 20.
	$now  = strtotime( '2026-12-23T20:00:00Z' );
	$user = static function ( $id, $email, $joined, $meta = array(), $member = true ) {
		$GLOBALS['meta'][ $id ] = $meta;
		return (object) array( 'ID' => $id, 'user_email' => $email, 'user_registered' => $joined, 'member' => $member );
	};
	$GLOBALS['users'] = array(
		$user( 1, 'first@example.com', '2026-12-14 08:00:00', array( 'from' => 'header' ) ), // Midnight Monday in California.
		$user( 2, 'early@example.com', '2026-12-14 07:59:59' ),
		$user( 3, 'late@example.com', '2026-12-21 08:00:00' ),
		$user( 4, 'back@example.com', '2026-01-01 00:00:00', array( 'last' => $now, 'prev' => strtotime( '2026-12-16' ) ) ),
		$user( 5, '', '2026-12-15 00:00:00', array( 'owner' => 9 ) ),
		$user( 6, 'test+2@example.com', '2026-12-15 00:00:00' ),
		$user( 7, 'staff@example.com', '2026-12-15 00:00:00', array(), false ),
	);
	Settings::$all['report_skip'] = 'test@example.com';
	$d = Report::data( $now );
	$is( 'counts', array( $d['new'], $d['before'], $d['total'], $d['back'], $d['left_out'], $d['sources'], $d['week'] ), array( 1, 1, 3, 1, 3, array( 'header' => 1 ), 'Dec 14 to 20' ) );
	$mail = Report::build( $d );
	$is( 'subject', $mail['subject'], 'Example: 1 new member, 3 in all (Dec 14 to 20)' );
	$is( 'no address in the email', strpos( $mail['html'] . $mail['text'] . $mail['subject'], '@' ), false );
	$GLOBALS['users'] = array();
	$is( 'an empty week still reads well', Report::build( Report::data( $now ) )['subject'], 'Example: no new members, 0 in all (Dec 14 to 20)' );

	// Sending.
	Report::maybe_send();
	$is( 'off by default', array( $GLOBALS['sent'], $GLOBALS['opt'] ), array( array(), array() ) );
	Settings::$all['report_to'] = 'boss@example.com';
	Report::maybe_send();
	$is( 'switching on sends nothing yet', array( count( $GLOBALS['sent'] ), isset( $GLOBALS['opt'][ Report::LAST ] ) ), array( 0, true ) );
	if ( time() >= Report::monday()->setTime( Report::HOUR, 0 )->getTimestamp() ) { // Nothing is due early on a Monday.
		$GLOBALS['opt'][ Report::LAST ] = '2020-01-06';
		$GLOBALS['ok'] = false;
		Report::maybe_send();
		$is( 'refused: still due', $GLOBALS['opt'][ Report::LAST ], '2020-01-06' );
		$GLOBALS['ok'] = true;
		Report::maybe_send();
		Report::maybe_send();
		$is( 'then sent once', count( $GLOBALS['sent'] ), 2 );
	}
	Settings::$all['report_to'] = '';
	Report::maybe_send();
	$is( 'switched off: forgotten', isset( $GLOBALS['opt'][ Report::LAST ] ), false );

	echo "$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
