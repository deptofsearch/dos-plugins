<?php
/**
 * FSBO Core 0.44.0: the seller quiz. Scoring agrees between PHP (the email) and quiz.js (the page), the result
 * rules hold at their edges, and the email form's checks, storage and message say only what they should.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'OBJECT', 'OBJECT' );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'HOUR_IN_SECONDS', 3600 );

	$GLOBALS['pass'] = 0;
	$GLOBALS['fail'] = 0;
	function check( $label, $ok ) {
		echo ( $ok ? '  PASS  ' : '  FAIL  ' ) . $label . "\n";
		$GLOBALS[ $ok ? 'pass' : 'fail' ]++;
	}

	class WP_Error {
		public $code;
		public $data;
		public function __construct( $code = '', $msg = '', $data = null ) { $this->code = $code; $this->data = $data; }
	}
	class WP_REST_Request {
		private $body;
		public function __construct( array $body ) { $this->body = $body; }
		public function get_json_params() { return $this->body; }
	}
	class Fake_DB {
		public $prefix = 'wp_';
		public $rows   = array();
		public function prepare( $sql, $value ) { return $value; }
		public function get_row( $value ) {
			foreach ( $this->rows as $row ) {
				if ( $row['email'] === $value || $row['id'] === $value ) { return (object) $row; }
			}
			return null;
		}
		public function insert( $t, $d ) {
			$this->rows[] = $d + array( 'id' => count( $this->rows ) + 1, 'tips' => 0 );
			return 1;
		}
		public function update( $t, $d, $w ) {
			$this->rows[ $w['id'] - 1 ] = $d + $this->rows[ $w['id'] - 1 ];
			return 1;
		}
	}
	$GLOBALS['wpdb'] = new Fake_DB();

	function __( $s, $d = '' ) { return $s; }
	function esc_html( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
	function esc_url( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
	function esc_url_raw( $s, $p = null ) { return preg_match( '#^https?://#', $s ) ? $s : ''; }
	function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
	function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
	function get_page_by_path( $path ) { return isset( $GLOBALS['pages'][ $path ] ) ? (object) array( 'post_status' => $GLOBALS['pages'][ $path ], 'path' => $path ) : null; }
	function get_permalink( $page ) { return 'https://example.com/' . $page->path . '/'; }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function get_bloginfo() { return 'Example Site'; }
	function wp_specialchars_decode( $s ) { return $s; }
	function wp_salt() { return 'salt'; }
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
	function rest_ensure_response( $r ) { return $r; }
}

namespace FSBO {
	class Value {
		public static function origin_ok() { return $GLOBALS['origin']; }
		public static function enabled() { return true; }
	}
	class Lifecycle { public static function page_url( $key ) { return 'https://example.com/' . $key . '/'; } }
	class Competition { public static function off_headers( $url ) { return array( 'List-Unsubscribe: <' . $url . '>' ); } }
	class Fields { public static function service_area() { return array( 'state' => $GLOBALS['state'] ); } }
	class Dashboard { const STATE_NAMES = array( 'WA' => 'Washington' ); }
	class Security {
		const HONEYPOT = 'website';
		public static function honeypot_tripped( $v ) { return '' !== $v; }
		public static function turnstile_ok() { return true; }
		public static function ip_hash() { return 'ip'; }
		public static function hit( $key, $limit ) {
			$GLOBALS['hits'][ $key ] = ( $GLOBALS['hits'][ $key ] ?? 0 ) + 1;
			return $GLOBALS['hits'][ $key ] <= $limit;
		}
	}
	class Mailer {
		public static function send_html( ...$mail ) { $GLOBALS['sent'][] = $mail; return $GLOBALS['mail_ok']; }
	}
}

namespace {
	use FSBO\Quiz;

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-quiz.php';

	$GLOBALS['options'] = array();
	$GLOBALS['pages']   = array( 'seller-resources' => 'publish', 'seller-resources/price-your-home' => 'draft', 'seller-resources/agent-or-attorney' => 'publish' );
	$GLOBALS['origin']  = true;
	$GLOBALS['mail_ok'] = true;
	$GLOBALS['sent']    = array();
	$GLOBALS['hits']    = array();
	$GLOBALS['state']   = 'WA';

	/** Ten answers adding up to $total. */
	function points( $total ) {
		$out = array_fill( 1, 10, 0 );
		for ( $i = 0; $i < $total; $i++ ) {
			$out[ $i % 10 + 1 ]++;
		}
		return $out;
	}

	echo "Scoring\n";
	foreach ( array( 0 => 'c', 7 => 'c', 8 => 'b', 14 => 'b', 15 => 'a', 20 => 'a' ) as $total => $want ) {
		check( "$total points is result $want", $want === Quiz::score( points( $total ), false )['result'] );
	}
	check( 'a legal situation wins over a perfect score', 'd' === Quiz::score( points( 20 ), true )['result'] );
	check( 'each 0-point answer adds its tip', array( 9, 10 ) === Quiz::score( points( 8 ), false )['tips'] );
	check( 'result b with no 0-point answer shows the 1-point tips', array( 3, 4, 5, 6, 7, 8, 9, 10 ) === Quiz::score( points( 12 ), false )['tips'] );
	check( 'result a with no 0-point answer shows none', array() === Quiz::score( points( 16 ), false )['tips'] );

	// Every score, plus uneven answers, through both versions.
	mt_srand( 7 );
	$cases = array();
	for ( $i = 0; $i <= 20; $i++ ) {
		$cases[] = array( array_values( points( $i ) ), false );
	}
	for ( $i = 0; $i < 200; $i++ ) {
		$cases[] = array( array_map( static function () { return mt_rand( 0, 2 ); }, range( 1, 10 ) ), 0 === $i % 5 );
	}
	$php = array();
	foreach ( $cases as $case ) {
		$php[] = Quiz::score( array_combine( range( 1, 10 ), $case[0] ), $case[1] );
	}
	exec( 'node --version 2>&1', $out, $status );
	if ( 0 === $status ) {
		$file = tempnam( sys_get_temp_dir(), 'quiz' );
		file_put_contents( $file, json_encode( $cases ) );
		$script = 'require(process.argv[1]);const c=JSON.parse(require("fs").readFileSync(process.argv[2]));console.log(JSON.stringify(c.map(x=>FSBOQuiz.score(x[0],x[1]))))';
		$js     = shell_exec( 'node -e ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/plugins/dos-fsbo-core/assets/quiz.js' ) . ' ' . escapeshellarg( $file ) );
		unlink( $file );
		check( 'quiz.js and PHP agree on ' . count( $cases ) . ' sets of answers', json_encode( $php ) === trim( (string) $js ) );
	} else {
		echo "  SKIP  quiz.js comparison (no node)\n";
	}

	echo "Links\n";
	$links = Quiz::links();
	check( 'a published guide is found at its usual address', 'https://example.com/seller-resources/agent-or-attorney/' === $links['attorney'] );
	check( 'a draft guide is not linked', '' === $links['price'] );
	check( 'only known names and web addresses are saved', array( 'buyer' => 'https://example.com/b/' ) === Quiz::sanitize_links( array( 'buyer' => ' https://example.com/b/ ', 'price' => 'javascript:alert(1)', 'other' => 'https://example.com/' ) ) );
	check( 'the page names the state', false !== strpos( Quiz::page_content(), 'legal in Washington,' ) );
	$GLOBALS['state'] = '';
	check( 'and reads well without one', false !== strpos( Quiz::page_content(), 'home is legal, and' ) );

	echo "Email form\n";
	$good = array( 'email' => 'Pat@Example.com', 'answers' => array( 0, 2, 2, 2, 2, 2, 2, 2, 2, 2 ), 'legal' => false, 'buyer' => true, 'tips' => true );
	$send = static function ( array $over = array() ) use ( $good ) { return Quiz::route_email( new WP_REST_Request( $over + $good ) ); };
	$GLOBALS['origin'] = false;
	check( 'another site is refused', 'fsbo_origin' === $send()->code );
	$GLOBALS['origin'] = true;
	check( 'a bad address is refused', 'fsbo_bad_email' === $send( array( 'email' => "a@example.com\nBcc: b@example.com" ) )->code );
	foreach ( array( 'nine answers' => array_fill( 0, 9, 1 ), 'an answer of 3' => array( 3, 1, 1, 1, 1, 1, 1, 1, 1, 1 ), 'text answers' => array_fill( 0, 10, '1' ), 'no list' => 'x' ) as $label => $answers ) {
		check( "$label: refused", 'fsbo_bad_answers' === $send( array( 'answers' => $answers ) )->code );
	}
	$send( array( 'website' => 'spam' ) );
	check( 'a bot gets nothing stored or sent', ! $wpdb->rows && ! $GLOBALS['sent'] );

	$answer = $send();
	$mail   = $GLOBALS['sent'][0];
	check( 'sent to the lowercased address', is_array( $answer ) && 'pat@example.com' === $mail[0] );
	check( 'stored with the answers and the yes to tips', '0222222222' === $wpdb->rows[0]['answers'] && 1 === $wpdb->rows[0]['tips'] && 1 === $wpdb->rows[0]['has_buyer'] && 18 === $wpdb->rows[0]['score'] );
	check( 'the message has the result and only the matching tip', false !== strpos( $mail[3], 'You Are Ready to Start' ) && false !== strpos( $mail[3], '- Time.' ) && 1 === substr_count( $mail[3], "\n- " ) );
	check( 'with an unsubscribe link and header', false !== strpos( $mail[2], 'fsbo_quiz=off' ) && false !== strpos( $mail[3], 'fsbo_quiz=off' ) && 1 === count( $mail[4] ) );
	check( 'no link to a buyer guide that is not set', false === strpos( $mail[3], 'Already have a buyer' ) );

	$GLOBALS['options']['fsbo_quiz_links'] = array( 'buyer' => 'https://example.com/b/' );
	$send( array( 'tips' => false, 'legal' => true ) );
	$mail = $GLOBALS['sent'][1];
	check( 'one row per address', 1 === count( $wpdb->rows ) && 'd' === $wpdb->rows[0]['result'] );
	check( 'an empty box does not take back the earlier yes', 1 === $wpdb->rows[0]['tips'] );
	check( 'no unsubscribe link when tips were not asked for', false === strpos( $mail[2], 'fsbo_quiz=off' ) && array() === $mail[4] );
	check( 'the buyer guide shows once it is set', false !== strpos( $mail[3], 'https://example.com/b/' ) );
	check( 'no unfilled {link} in either version', ! preg_match( '/\{[a-z]+\}/', Quiz::mail( Quiz::score( points( 0 ), false ), true, '' )['text'] . strip_tags( Quiz::mail( Quiz::score( points( 0 ), false ), true, '' )['html'] ) ) );

	$GLOBALS['mail_ok'] = false;
	check( 'a failed send is reported, and the lead is kept', 'fsbo_mail' === $send( array( 'email' => 'two@example.com' ) )->code && 2 === count( $wpdb->rows ) );
	$GLOBALS['mail_ok'] = true;
	$send();
	check( 'the fourth email to one address in a day is refused', 'fsbo_rate' === $send()->code );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
