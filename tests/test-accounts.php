<?php
/**
 * DoS Accounts: emailed codes, who may sign in with one, unsubscribe links and list email.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'YEAR_IN_SECONDS', 31536000 );
	define( 'COOKIEPATH', '/' );
	define( 'COOKIE_DOMAIN', '' );
	define( 'COOKIEHASH', 'h' );
	define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_h' );

	$GLOBALS['t']    = array();
	$GLOBALS['meta'] = array();
	$GLOBALS['mail'] = array();
	$GLOBALS['mail_ok'] = true;
	$GLOBALS['users'] = array();

	class WP_Error {
		public $code;
		public function __construct( $code, $message = '', $data = null ) { $this->code = $code; }
	}
	class WP_User {
		public $ID;
		public $roles;
		public $allcaps;
		public $user_email;
		public function __construct( $id, array $roles, array $caps ) { $this->ID = $id; $this->roles = $roles; $this->allcaps = array_fill_keys( $caps, true ) + array_fill_keys( $roles, true ); $this->user_email = "u$id@example.com"; }
		public function exists() { return $this->ID > 0; }
	}
	class Fake_DB {
		public $prefix = 'wp_';
		public $queries = array();
		public function prepare( $q ) { return $q; }
		public function get_var( $q ) { return 1; }
		public function query( $q ) { $this->queries[] = $q; return 1; }
	}
	$GLOBALS['wpdb'] = new Fake_DB();

	function __( $s ) { return $s; }
	function _n( $one, $many, $n ) { return 1 === $n ? $one : $many; }
	function is_wp_error( $x ) { return $x instanceof WP_Error; }
	function apply_filters( $tag, $v ) { return $v; }
	function get_transient( $k ) { return $GLOBALS['t'][ $k ] ?? false; }
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['t'][ $k ] = $v; return true; }
	function delete_transient( $k ) { unset( $GLOBALS['t'][ $k ] ); }
	function get_user_meta( $id, $k, $one = false ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
	function update_user_meta( $id, $k, $v ) { $GLOBALS['meta'][ $id ][ $k ] = $v; return true; }
	function delete_user_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); }
	function update_option( $k, $v ) { $GLOBALS['opt'][ $k ] = $v; return true; }
	function sanitize_email( $s ) { return $s; }
	function is_email( $s ) { return false !== strpos( $s, '@' ); }
	function absint( $n ) { return abs( (int) $n ); }
	function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
	function wp_salt( $s ) { return "salt-$s"; }
	function wp_generate_password( $n ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
	function sanitize_text_field( $s ) { return trim( (string) $s ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $s ) ); }
	function wp_unslash( $s ) { return $s; }
	function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
	function wp_specialchars_decode( $s ) { return $s; }
	function get_bloginfo() { return 'Example'; }
	function is_ssl() { return true; }
	function is_admin() { return ! empty( $GLOBALS['is_admin'] ); }
	function wp_doing_ajax() { return false; }
	function wp_validate_auth_cookie( $c ) { return 0 === strpos( $c, 'good:' ) ? (int) substr( $c, 5 ) : false; }
	function get_userdata( $id ) { return $GLOBALS['users'][ $id ] ?? false; }
	function wp_get_current_user() { return new WP_User( 0, array(), array() ); }
	function is_super_admin( $id ) { return 1 === $id; }
	function get_users( $q = array() ) {
		if ( isset( $q['meta_key'] ) ) {
			return array_values( array_filter( $GLOBALS['users'], static function ( $u ) use ( $q ) { return in_array( $q['role'], $u->roles, true ) && (string) get_user_meta( $u->ID, $q['meta_key'], true ) === (string) $q['meta_value']; } ) );
		}
		return array_keys( $GLOBALS['users'] );
	}
	function get_user_by( $field, $v ) {
		foreach ( $GLOBALS['users'] as $u ) { if ( '' !== $v && $u->user_email === $v ) { return $u; } }
		return false;
	}
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function site_url() { return 'https://example.com'; }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
	function esc_url_raw( $u ) { return $u; }
	function add_query_arg( $k, $v, $u ) { return "$u?$k=$v"; }
	ob_start(); // Output so far would stop setcookie() from being reached.
}

namespace DOS_Accounts {
	final class Mailer {
		public static function send( $to, $subject, $lines ) {
			$GLOBALS['mail'][] = array( $to, $subject );
			return $GLOBALS['mail_ok'];
		}
	}
	/** Catches the browser cookie the code is bound to. */
	function setcookie( $name, $value, $opts ) {
		$GLOBALS['cookie'] = array( $name, $value, $opts );
		return true;
	}
	function headers_sent() { return false; }

	$inc = dirname( __DIR__ ) . '/plugins/dos-accounts/includes/';
	foreach ( array( 'settings', 'security', 'store', 'members', 'codes', 'lists', 'digests' ) as $f ) {
		require $inc . "class-$f.php";
	}

	$pass = 0;
	$fail = 0;
	$is   = static function ( $name, $got, $want ) use ( &$pass, &$fail ) {
		if ( $got === $want ) {
			++$pass;
			return;
		}
		++$fail;
		fwrite( STDERR, "  FAIL  $name: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n" );
	};
	$err   = static function ( $x ) { return is_wp_error( $x ) ? $x->code : 'ok'; };
	$fresh = static function () { $GLOBALS['t'] = array(); $GLOBALS['mail'] = array(); $_COOKIE = array(); };
	$begin = static function ( $email = 'a@example.com' ) {
		$p = Codes::start( $email, array( 'city' => 4 ) );
		if ( is_wp_error( $p ) ) {
			return array( $p, '', '' );
		}
		$_COOKIE[ Codes::COOKIE ] = $GLOBALS['cookie'][1];
		preg_match( '/\d{6}/', end( $GLOBALS['mail'] )[1], $m );
		return array( $p, $m[0], '000000' === $m[0] ? '000001' : '000000' );
	};
	$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

	// Codes.
	list( $p, $code ) = $begin( 'A@Example.com' );
	$is( 'code never stored in the clear', strpos( serialize( $GLOBALS['t'] ), "\"$code\"" ), false );
	$is( 'cookie hidden from scripts', array( $GLOBALS['cookie'][2]['httponly'], $GLOBALS['cookie'][2]['secure'] ), array( true, true ) );
	$is( 'right code', Codes::verify( $p, substr( $code, 0, 3 ) . ' ' . substr( $code, 3 ) ), array( 'email' => 'a@example.com', 'context' => array( 'city' => 4 ) ) );
	$is( 'works once', $err( Codes::verify( $p, $code ) ), 'dos_code_expired' );

	list( $p, $code ) = $begin();
	$mine = $_COOKIE;
	$_COOKIE = array();
	$is( 'other browser refused', $err( Codes::verify( $p, $code ) ), 'dos_code_browser' );
	$_COOKIE = $mine;
	$k = 'dos_acct_code_' . $p;
	$GLOBALS['t'][ $k ]['expires'] = time() - 1;
	$is( 'expired', $err( Codes::verify( $p, $code ) ), 'dos_code_expired' );

	$fresh();
	list( $p, $code, $bad ) = $begin();
	$got = array();
	for ( $i = 0; $i < 5; $i++ ) { $got[] = $err( Codes::verify( $p, $bad ) ); }
	$is( 'five tries', $got, array( 'dos_code_wrong', 'dos_code_wrong', 'dos_code_wrong', 'dos_code_wrong', 'dos_code_locked' ) );
	$is( 'then even the right code fails', $err( Codes::verify( $p, $code ) ), 'dos_code_locked' );
	list( $p, $code, $bad ) = $begin();
	for ( $i = 0; $i < 5; $i++ ) { Codes::verify( $p, $bad ); }
	$is( 'ten wrong codes stop the address for a day', $err( Codes::start( 'a@example.com' ) ), 'dos_rate' );
	$is( 'other addresses still work', $err( Codes::start( 'b@example.com' ) ), 'ok' );

	$fresh();
	$got = array();
	for ( $i = 0; $i < 6; $i++ ) { $got[] = $err( Codes::start( 'a@example.com' ) ); }
	$is( 'five codes an hour per address', $got, array( 'ok', 'ok', 'ok', 'ok', 'ok', 'dos_rate' ) );
	$fresh();
	$n = 0;
	for ( $i = 0; $i < 30; $i++ ) { $n += 'ok' === $err( Codes::start( "p$i@example.com" ) ) ? 1 : 0; }
	$is( 'twenty an hour per visitor', $n, 20 );
	$fresh();
	$GLOBALS['mail_ok'] = false;
	$is( 'mail failure is reported', $err( Codes::start( 'a@example.com' ) ), 'dos_mail' );
	$GLOBALS['mail_ok'] = true;

	// Other sites can't post here.
	foreach ( array( 'https://example.com' => true, 'https://www.example.com' => true, 'https://evil.example' => false, 'null' => false ) as $o => $want ) {
		$_SERVER['HTTP_ORIGIN'] = $o;
		$is( "origin $o", Security::same_origin(), $want );
	}
	unset( $_SERVER['HTTP_ORIGIN'] );

	// Only plain member accounts.
	$role = Members::ROLE;
	$is( 'member', Members::is_member( new \WP_User( 5, array( $role ), array( 'read' ) ) ), true );
	$is( 'member who is also an author', Members::is_member( new \WP_User( 6, array( $role, 'author' ), array( 'read', 'edit_posts' ) ) ), false );
	$is( 'member with one extra capability', Members::is_member( new \WP_User( 7, array( $role ), array( 'read', 'upload_files' ) ) ), false );
	$is( 'super admin', Members::is_member( new \WP_User( 1, array( $role ), array( 'read' ) ) ), false );
	$is( 'subscriber', Members::is_member( new \WP_User( 8, array( 'subscriber' ), array( 'read' ) ) ), false );

	// Who is told their WordPress email can't have a dashboard.
	$is( 'an editor is staff', Members::is_staff( new \WP_User( 6, array( 'editor' ), array( 'read', 'edit_posts' ) ) ), true );
	$is( 'a member is not', Members::is_staff( new \WP_User( 5, array( $role ), array( 'read' ) ) ), false );
	$is( 'a subscriber can still join', Members::is_staff( new \WP_User( 8, array( 'subscriber' ), array( 'read' ) ) ), false );
	$is( 'nobody is not', Members::is_staff( new \WP_User( 0, array(), array() ) ), false );

	// A staff account's dashboard is a separate member account that reads the staff email.
	$GLOBALS['users'] = array( 6 => new \WP_User( 6, array( 'editor' ), array( 'read', 'edit_posts' ) ), 9 => new \WP_User( 9, array( $role ), array( 'read' ) ) );
	$is( 'staff without a dashboard', Members::by_email( 'u6@example.com' ), null );
	$GLOBALS['users'][9]->user_email = '';
	$GLOBALS['meta'][9]              = array( Members::OWNER => 6 );
	$is( 'the staff email finds the member account', Members::by_email( 'u6@example.com' )->ID, 9 );
	$is( 'mail goes to the staff email', Members::email( $GLOBALS['users'][9] ), 'u6@example.com' );
	$is( 'the member account has no staff rights', Members::is_member( $GLOBALS['users'][9] ), true );
	$is( 'an ordinary member keeps their own email', Members::email( new \WP_User( 5, array( $role ), array( 'read' ) ) ), 'u5@example.com' );
	$GLOBALS['users'][9] = new \WP_User( 9, array( $role, 'editor' ), array( 'read', 'edit_posts' ) );
	$is( 'a member account given staff rights no longer counts', Members::by_email( 'u6@example.com' ), null );
	$is( 'only staff can open one without a code', Members::open_own( new \WP_User( 8, array( 'subscriber' ), array( 'read' ) ) )->code, 'dos_not_staff' );
	$GLOBALS['users'] = array();
	unset( $GLOBALS['meta'][9] );

	// The member sign-in is apart from the WordPress login.
	$name                        = Members::cookie_name();
	$GLOBALS['users'][5]         = new \WP_User( 5, array( $role ), array( 'read' ) );
	$GLOBALS['users'][6]         = new \WP_User( 6, array( 'editor' ), array( 'read', 'edit_posts' ) );
	$_COOKIE                     = array( LOGGED_IN_COOKIE => 'good:6', $name => 'good:5' );
	unset( $_SERVER[ Members::HEADER ] );
	$is( 'a member cookie means nothing on other requests', Members::current_member( 6 ), 6 );
	$_SERVER[ Members::HEADER ] = '1';
	$is( 'our script runs as the member', Members::current_member( 6 ), 5 );
	$is( 'nonces follow the member', $_COOKIE[ LOGGED_IN_COOKIE ], 'good:5' );
	$_COOKIE = array( LOGGED_IN_COOKIE => 'good:6', $name => 'bad' );
	$is( 'a bad member cookie never falls back to the WordPress login', Members::current_member( 6 ), 0 );
	$_COOKIE[ $name ] = 'good:6';
	$is( 'staff can not come in through the member cookie', Members::current_member( 0 ), 0 );
	$_COOKIE[ $name ]       = 'good:5';
	$GLOBALS['is_admin'] = true;
	$is( 'never in wp-admin', Members::current_member( 6 ), 6 );
	$GLOBALS['is_admin'] = false;
	unset( $_COOKIE[ $name ] );
	$is( 'no member cookie changes nothing', Members::current_member( 6 ), 6 );
	unset( $_SERVER[ Members::HEADER ], $GLOBALS['users'][5], $GLOBALS['users'][6] );
	$_COOKIE = array();

	// Unsubscribe links.
	$token = Lists::token( 5, 'news' );
	$is( 'token reads back', Lists::read_token( $token ), array( 'user_id' => 5, 'list' => 'news' ) );
	Lists::token( 6, 'news' );
	$is( "can't be moved to another member", Lists::read_token( preg_replace( '/^5/', '6', $token ) ), null );
	$is( "can't be moved to another list", Lists::read_token( str_replace( 'news', 'other', $token ) ), null );
	$is( 'garbage', array( Lists::read_token( '' ), Lists::read_token( array() ), Lists::read_token( '5.news' ) ), array( null, null, null ) );
	unset( $GLOBALS['meta'][5] );
	$is( 'dead once the account is gone', Lists::read_token( $token ), null );

	// List email needs a mailing address.
	Lists::register( 'news', array( 'label' => 'News', 'default' => true ) );
	$GLOBALS['users'] = array( 5 => new \WP_User( 5, array( $role ), array( 'read' ) ) );
	$is( 'no address, nothing queued', Digests::queue( 'news', '2026-12' ), false );
	$GLOBALS['opt'][ Settings::OPTION ] = array( 'postal' => 'PO Box 1' );
	$GLOBALS['wpdb']->queries = array();
	Digests::queue( 'nothing', '2026-12' );
	$is( 'unknown list', $GLOBALS['wpdb']->queries, array() );
	$is( 'with an address', Digests::queue( 'news', '2026-12' ), 1 );

	// Turnstile values: only Cloudflare-shaped ones are kept, used or printed.
	$real = '0x4AAAAAAAabcdefghijklmn';
	$is( 'real and test keys pass', array( Settings::cloudflare( $real ), Settings::cloudflare( '1x00000000000000000000AA' ) ), array( $real, '1x00000000000000000000AA' ) );
	$is( 'logins do not', array( Settings::cloudflare( 'somebody1234' ), Settings::cloudflare( 'me@example.com' ), Settings::cloudflare( $real . "\n" ), Settings::cloudflare( array() ) ), array( '', '', '', '' ) );
	$GLOBALS['opt'][ Settings::OPTION ] = array( 'turnstile_key' => 'somebody1234', 'turnstile_secret' => 'a saved password', 'postal' => 'PO Box 1' );
	$is( 'a filled-in login leaves Turnstile off', array( Security::turnstile_enabled(), Security::turnstile_ok( '' ), Settings::get( 'turnstile_key' ) ), array( false, true, '' ) );
	Settings::drop_bad_turnstile();
	$is( 'and is deleted, the rest kept', $GLOBALS['opt'][ Settings::OPTION ], array( 'turnstile_key' => '', 'turnstile_secret' => '', 'postal' => 'PO Box 1' ) );
	$s = Settings::sanitize( array( 'turnstile_key' => 'somebody1234', 'turnstile_secret' => 'a saved password' ) );
	$is( 'never saved from the form', array( $s['turnstile_key'], $s['turnstile_secret'] ), array( '', '' ) );
	$GLOBALS['opt'][ Settings::OPTION ] = array( 'turnstile_key' => $real, 'turnstile_secret' => $real );
	$is( 'an empty secret keeps the stored one', Settings::sanitize( array( 'turnstile_key' => $real ) )['turnstile_secret'], $real );
	$is( 'no password field on the settings page', strpos( file_get_contents( $inc . 'class-admin.php' ), "'password'" ), false );

	ob_end_clean();
	echo "$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
