<?php
/** Minimal WordPress stubs and a fake $wpdb, enough to run DoS Leads with no database. */

define( 'ABSPATH', __DIR__ . '/fixtures-dos-leads/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['options']   = array( 'admin_email' => 'admin@example.com' );
$GLOBALS['actions']   = array();
$GLOBALS['posts_out'] = array();   // every wp_safe_remote_post call
$GLOBALS['reply']     = null;      // next wp_safe_remote_post result
$GLOBALS['mail']      = array();
$GLOBALS['cron']      = array();
$GLOBALS['can']       = true;
$GLOBALS['uuid']      = 0;
$GLOBALS['transients'] = array();
$GLOBALS['dbdelta_fails'] = false;

class WP_Error {
	private $code;
	private $msg;
	public function __construct( $code = '', $msg = '' ) { $this->code = $code; $this->msg = $msg; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->msg; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }
function __( $s, $d = '' ) { return $s; }
function _n( $one, $many, $n, $d = '' ) { return 1 === $n ? $one : $many; }
function esc_html__( $s, $d = '' ) { return htmlspecialchars( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s ); }
function esc_url( $s ) { return (string) $s; }
function esc_url_raw( $s ) { return (string) $s; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ][0] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = array( $v, $ttl ); return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
/** Core's rules that matter here, without its DNS lookup. */
function wp_http_validate_url( $u ) {
	$p = parse_url( $u );
	if ( ! isset( $p['scheme'], $p['host'] ) || 'https' !== $p['scheme'] ) { return false; }
	if ( filter_var( $p['host'], FILTER_VALIDATE_IP ) && ! filter_var( $p['host'], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) { return false; }
	if ( isset( $p['port'] ) && ! in_array( $p['port'], array( 80, 443, 8080 ), true ) ) { return false; }
	return $u;
}
function add_action( $t, $cb = null, $p = 10, $n = 1 ) { $GLOBALS['actions'][ $t ][] = $cb; return true; }
function add_filter( $t, $cb = null, $p = 10, $n = 1 ) { return add_action( $t, $cb ); }
function do_stub_action( $t ) {
	$cbs = $GLOBALS['actions'][ $t ] ?? array();
	unset( $GLOBALS['actions'][ $t ] );
	foreach ( $cbs as $cb ) { call_user_func( $cb ); }
}
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function sanitize_text_field( $s ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) ); }
function wp_unslash( $v ) { return $v; }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function wp_doing_ajax() { return false; }
function home_url( $p = '' ) { return 'https://example.com' . $p; }
function admin_url( $p = '' ) { return 'https://example.com/wp-admin/' . $p; }
function wp_salt( $s = '' ) { return 'test-salt-' . $s; }
function wp_generate_uuid4() {
	return sprintf( '00000000-0000-4000-8000-%012d', ++$GLOBALS['uuid'] );
}
function wp_safe_remote_post( $url, $args ) {
	$GLOBALS['posts_out'][] = array( 'url' => $url, 'args' => $args );
	return $GLOBALS['reply'];
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function reply( $code, $body = '' ) { return array( 'response' => array( 'code' => $code ), 'body' => is_array( $body ) ? json_encode( $body ) : $body ); }
function wp_mail( $to, $subject, $message ) { $GLOBALS['mail'][] = compact( 'to', 'subject', 'message' ); return true; }
function wp_next_scheduled( $h ) { return isset( $GLOBALS['cron'][ $h ] ); }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['cron'][ $h ] = $r; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['cron'][ $h ] ); }
function current_user_can( $c ) { return $GLOBALS['can']; }
function add_options_page() { $GLOBALS['menu'] = func_get_args(); }
function wp_die( $m = '' ) { throw new RuntimeException( 'wp_die' ); }
function check_admin_referer( $a ) {
	if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $a ) { throw new RuntimeException( 'bad nonce' ); }
	return true;
}
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="nonce-' . $a . '" />'; }
function wp_safe_redirect( $u ) { throw new RuntimeException( 'redirect' ); }

/**
 * A fake $wpdb holding one table in an array. It understands only the statement shapes the outbox uses,
 * and reads their WHERE clauses, so the claim conditions are really evaluated.
 */
class Fake_WPDB {
	public $prefix   = 'wp_';
	public $rows     = array();
	public $exists   = false;
	public $like     = '';        // the last SHOW TABLES pattern
	public $affected = null;   // when set, the next UPDATE reports this instead
	public $writes   = array();   // every query(), with whether error output was suppressed
	public $broken   = false;     // when set, every query() fails
	public $suppressed = false;
	public $upper    = false;     // SHOW TABLES answers in upper case
	private $next    = 1;

	public function suppress_errors( $on = true ) { $prev = $this->suppressed; $this->suppressed = $on; return $prev; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }

	public function get_charset_collate() { return ''; }
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }

	private function split( $q ) {
		return is_array( $q ) ? $q : array( $q, array() );
	}

	private function value( $token, array &$args ) {
		if ( '%s' === $token || '%d' === $token ) { return array_shift( $args ); }
		if ( 'NULL' === $token ) { return null; }
		return "'" === $token[0] ? substr( $token, 1, -1 ) : (int) $token;
	}

	/** Turns a WHERE clause into a test for one row. */
	private function where( $where, array &$args ) {
		$conds = array();
		$expr  = preg_replace_callback(
			"/(\w+)\s+(IN)\s+\(([^)]*)\)|(\w+)\s+(IS NOT NULL)|(\w+)\s*(<=|>=|=|<|>)\s*(%s|%d|'[^']*')/",
			function ( $m ) use ( &$conds, &$args ) {
				if ( 'IN' === ( $m[2] ?? '' ) ) {
					$list = array();
					foreach ( explode( ',', $m[3] ) as $t ) { $list[] = $this->value( trim( $t ), $args ); }
					$conds[] = array( $m[1], 'IN', $list );
				} elseif ( 'IS NOT NULL' === ( $m[5] ?? '' ) ) {
					$conds[] = array( $m[4], 'SET', null );
				} else {
					$conds[] = array( $m[6], $m[7], $this->value( $m[8], $args ) );
				}
				return '$c[' . ( count( $conds ) - 1 ) . ']';
			},
			$where
		);
		$expr = str_replace( array( 'AND', 'OR' ), array( '&&', '||' ), $expr );
		return function ( array $row ) use ( $conds, $expr ) {
			$c = array();
			foreach ( $conds as $cond ) {
				list( $col, $op, $v ) = $cond;
				$have = $row[ $col ] ?? null;
				if ( null === $have ) { $c[] = false; continue; }   // As in SQL.
				switch ( $op ) {
					case 'IN': $c[] = in_array( $have, $v, false ); break;
					case 'SET': $c[] = true; break;
					case '=': $c[] = $have == $v; break;
					case '<': $c[] = $have < $v; break;
					case '>': $c[] = $have > $v; break;
					case '<=': $c[] = $have <= $v; break;
					case '>=': $c[] = $have >= $v; break;
				}
			}
			return (bool) eval( "return $expr;" );
		};
	}

	private function select( $q ) {
		list( $sql, $args ) = $this->split( $q );
		preg_match( '/^SELECT (.+?) FROM \w+ WHERE (.+?)(?: ORDER BY (.+?))?(?: LIMIT (%d))?$/s', $sql, $m );
		$test = $this->where( $m[2], $args );
		$rows = array_values( array_filter( $this->rows, $test ) );
		if ( ! empty( $m[3] ) ) {
			$order = array();
			foreach ( explode( ',', $m[3] ) as $part ) { $order[] = explode( ' ', trim( $part ) ); }
			usort( $rows, function ( $a, $b ) use ( $order ) {
				foreach ( $order as $o ) {
					$d = $a[ $o[0] ] <=> $b[ $o[0] ];
					if ( $d ) { return 'DESC' === $o[1] ? -$d : $d; }
				}
				return 0;
			} );
		}
		if ( ! empty( $m[4] ) ) { $rows = array_slice( $rows, 0, array_shift( $args ) ); }
		return array( $m[1], $rows );
	}

	public function get_var( $q ) {
		list( $sql, $args ) = $this->split( $q );
		if ( 0 === strpos( $sql, 'SHOW TABLES' ) ) {
			$this->like = $args[0];
			$name       = stripslashes( $args[0] );
			return $this->exists ? ( $this->upper ? strtoupper( $name ) : $name ) : null;
		}
		list( $cols, $rows ) = $this->select( $q );
		if ( 'COUNT(*)' === $cols ) { return (string) count( $rows ); }
		return $rows ? (string) $rows[0][ $cols ] : null;
	}
	public function get_col( $q ) {
		list( $cols, $rows ) = $this->select( $q );
		return array_column( $rows, $cols );
	}
	public function get_row( $q ) {
		list( , $rows ) = $this->select( $q );
		return $rows ? (object) $rows[0] : null;
	}
	public function get_results( $q ) {
		list( , $rows ) = $this->select( $q );
		return array_map( function ( $r ) { return (object) $r; }, $rows );
	}

	public function query( $q ) {
		list( $sql, $args ) = $this->split( $q );
		$this->writes[]     = array( 'sql' => $sql, 'args' => $args, 'suppressed' => $this->suppressed );
		if ( $this->broken ) { return false; }

		if ( preg_match( '/^INSERT IGNORE INTO \w+ \(([^)]+)\) VALUES/', $sql, $m ) ) {
			$row = array_combine( array_map( 'trim', explode( ',', $m[1] ) ), $args );
			foreach ( $this->rows as $have ) {
				if ( $have['event_id'] === $row['event_id'] ) { return 0; }
			}
			$defaults = array_fill_keys( array( 'claim_token', 'claimed_until', 'last_code', 'last_reason', 'sent_at' ), null );
			$this->rows[] = array( 'id' => $this->next++ ) + $row + $defaults;
			return 1;
		}

		if ( preg_match( '/^UPDATE \w+ SET (.+?) WHERE (.+)$/s', $sql, $m ) ) {
			$set = array();
			preg_match_all( "/(\w+) = (\w+ \+ 1|%s|%d|\d+|'[^']*'|NULL)/", $m[1], $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $p ) {
				$set[ $p[1] ] = ' + 1' === substr( $p[2], -4 ) ? '+1' : array( $this->value( $p[2], $args ) );
			}
			if ( null !== $this->affected ) {
				$forced         = $this->affected;
				$this->affected = null;
				return $forced;
			}
			$test = $this->where( $m[2], $args );
			$n    = 0;
			foreach ( $this->rows as $i => $row ) {
				if ( ! $test( $row ) ) { continue; }
				foreach ( $set as $col => $v ) {
					$this->rows[ $i ][ $col ] = '+1' === $v ? $row[ $col ] + 1 : $v[0];
				}
				$n++;
			}
			return $n;
		}

		if ( preg_match( '/^DELETE FROM \w+ WHERE (.+)$/s', $sql, $m ) ) {
			$test   = $this->where( $m[1], $args );
			$before = count( $this->rows );
			$this->rows = array_values( array_filter( $this->rows, function ( $r ) use ( $test ) { return ! $test( $r ); } ) );
			return $before - count( $this->rows );
		}

		throw new RuntimeException( 'Fake_WPDB cannot read: ' . $sql );
	}
}

$GLOBALS['wpdb'] = new Fake_WPDB();

// dbDelta() lives in an admin include; give the require something to load.
function dbDelta( $sql ) {
	$GLOBALS['dbdelta'][]    = $sql;
	$GLOBALS['wpdb']->exists = ! $GLOBALS['dbdelta_fails'];
}

$pass = 0;
$fail = 0;
function check( $label, $cond, $detail = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  PASS  $label\n"; }
	else { $fail++; echo "  FAIL  $label  $detail\n"; }
}
function finish() {
	global $pass, $fail;
	echo "\n$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}

/** The plugin's classes and functions, without the updater boot in the main file. */
function load_dos_leads() {
	$dir = dirname( __DIR__ ) . '/plugins/dos-leads/includes/';
	foreach ( array( 'class-config', 'class-envelope', 'class-outbox', 'class-sender', 'class-schedule', 'class-admin', 'functions' ) as $file ) {
		require $dir . $file . '.php';
	}
}
