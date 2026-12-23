<?php
/**
 * FSBO Core's seller quizzes. Every quiz's definition is whole, scoring agrees between PHP (the email) and
 * quiz.js (the page), the result rules hold at their edges, and the email form's checks, storage and message
 * say only what they should.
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
		public $counts = array();
		public function prepare( $sql, ...$values ) { return $values; }
		public function query( $values ) { $this->counts[] = $values[1] . ' ' . $values[2]; }
		public function get_row( $values ) {
			foreach ( $this->rows as $row ) {
				if ( array( $row['email'], $row['quiz'] ) === $values ) { return (object) $row; }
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
	function get_permalink( $page ) { return 'https://example.com/' . ( is_object( $page ) ? $page->path : 'page-' . $page ) . '/'; }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function wp_trash_post( $id ) { $GLOBALS['posts'][ $id ]->post_status = 'trash'; }
	function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); }
	function get_post_status( $id ) { return $GLOBALS['status'][ $id ] ?? false; }
	function home_url( $p = '' ) { return 'https://example.com' . $p; }
	function get_bloginfo() { return 'Example Site'; }
	function wp_specialchars_decode( $s ) { return $s; }
	function wp_salt() { return 'salt'; }
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
	function rest_ensure_response( $r ) { return $r; }
	function sanitize_text_field( $s ) { return $s; }
	function wp_unslash( $s ) { return $s; }
	function wp_date( $f ) { return gmdate( $f ); }
	function get_current_user_id() { return 0; }
	function wp_validate_logged_in_cookie() { return $GLOBALS['cookie_user']; }
	function user_can( $user, $cap ) { return 1 === $user && 'edit_posts' === $cap; }
	function wp_update_post( $post ) { $GLOBALS['posts'][ $post['ID'] ]->post_content = $post['post_content']; }
}

namespace FSBO {
	class Value {
		public static function origin_ok() { return $GLOBALS['origin']; }
		public static function enabled() { return true; }
	}
	class Lifecycle { public static function page_url( $key ) { return 'https://example.com/' . $key . '/'; } }
	class Competition { public static function off_headers( $url ) { return array( 'List-Unsubscribe: <' . $url . '>' ); } }
	class Fields { public static function service_area() { return array( 'state' => $GLOBALS['state'] ); } }
	class Dashboard { const STATE_NAMES = array( 'WA' => 'Washington', 'CA' => 'California' ); }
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
	use FSBO\Quiz_Library;
	use FSBO\Quiz_Stats;

	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-quiz-library.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-quiz.php';
	require dirname( __DIR__ ) . '/plugins/dos-fsbo-core/includes/class-quiz-stats.php';

	$GLOBALS['options'] = array();
	$GLOBALS['status']  = array();
	$GLOBALS['pages']   = array( 'seller-resources' => 'publish', 'seller-resources/price-your-home' => 'draft', 'seller-resources/agent-or-attorney' => 'publish' );
	$GLOBALS['origin']  = true;
	$GLOBALS['mail_ok'] = true;
	$GLOBALS['sent']    = array();
	$GLOBALS['hits']    = array();
	$GLOBALS['state']   = 'CA';
	$GLOBALS['cookie_user']     = 0;
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
	$library            = Quiz_Library::all();

	echo "Definitions\n";
	foreach ( $library as $key => $quiz ) {
		$bad   = array();
		$count = count( $quiz['questions'] );
		if ( ! in_array( $quiz['part'], array( 'list', 'offer', 'close' ), true ) || empty( $quiz['blurb'] ) ) { $bad[] = 'card'; }
		if ( range( 1, $count ) !== array_keys( $quiz['questions'] ) ) { $bad[] = 'question numbers'; }
		if ( strlen( $key ) > 20 || $count > 20 ) { $bad[] = 'too long to store'; }
		foreach ( $quiz['questions'] as $n => $question ) {
			if ( 'score' === $quiz['mode'] && ( 3 !== count( $question[1] ) || ! isset( $quiz['items'][ $n ] ) ) ) { $bad[] = "question $n"; }
			if ( 'stage' === $quiz['mode'] && $n > 1 && ! isset( $quiz['items'][ $n ][2] ) ) { $bad[] = "task $n"; }
		}
		if ( 'list' === $quiz['mode'] ) {
			if ( array_keys( $quiz['items'] ) !== array_keys( $quiz['when'] ) ) { $bad[] = 'items and when differ'; }
			foreach ( array_merge( $quiz['flags'], ...array_values( $quiz['when'] ) ) as $one ) {
				foreach ( $one[1] as $answer ) {
					if ( ! isset( $quiz['questions'][ $one[0] ][1][ $answer ] ) ) { $bad[] = 'a rule names a missing answer'; }
				}
			}
		}
		$flags = isset( $quiz['flags'] );
		foreach ( $quiz['boxes'][1] ?? array() as $box ) {
			$flags = $flags || 'flag' === $box[0];
			if ( ! in_array( $box[0], array( 'flag', 'cap', 'note', 'buyer', 'none' ), true ) || ( 'cap' === $box[0] || 'note' === $box[0] ) !== ( isset( $box[3] ) && 'flag' !== $box[0] ) ) { $bad[] = 'box: ' . $box[1]; }
		}
		if ( $flags !== isset( $quiz['results']['d'] ) ) { $bad[] = 'result d'; }
		// The number of questions the introduction promises.
		if ( preg_match( '/(\d+|nine) (?:quick )?questions/', $quiz['intro'], $m ) && ( 'nine' === $m[1] ? 9 : (int) $m[1] ) !== $count + ( isset( $quiz['boxes'] ) ? 1 : 0 ) ) { $bad[] = 'question count in the introduction'; }
		preg_match_all( '/\{([a-z]+)\}/', json_encode( $quiz ), $m );
		if ( array_diff( $m[1], array( 'price', 'value', 'paperwork', 'resources', 'attorney' ) ) ) { $bad[] = 'unknown {link}'; }
		check( "$key is whole" . ( $bad ? ': ' . implode( ', ', $bad ) : '' ), ! $bad );
	}
	check( 'every quiz has its own address', count( $library ) === count( array_unique( array_column( $library, 'slug' ) ) ) );
	$uninstall = file_get_contents( dirname( __DIR__ ) . '/plugins/dos-fsbo-core/uninstall.php' );
	check( 'uninstall removes the quiz settings', ! array_filter( array( 'fsbo_page_quizzes', Quiz::SHOWN_OPTION, Quiz::LINKS_OPTION ), static function ( $name ) use ( $uninstall ) { return false === strpos( $uninstall, "'$name'" ); } ) );

	/** Ten answers worth $total points in all. */
	function answers( $total ) {
		$out = array_fill( 0, 10, 2 );
		for ( $i = 0; $i < $total; $i++ ) {
			$out[ $i % 10 ]--;
		}
		return $out;
	}
	$rules = array_map( array( Quiz::class, 'rules' ), $library );
	$score = static function ( $key, $answers, $flag = false, $cap = false ) use ( $rules ) { return Quiz::score( $rules[ $key ], $answers, $flag, $cap ); };

	echo "Scoring\n";
	foreach ( array( 0 => 'c', 7 => 'c', 8 => 'b', 14 => 'b', 15 => 'a', 20 => 'a' ) as $total => $want ) {
		check( "$total points is result $want", $want === $score( 'myself', answers( $total ) )['result'] );
	}
	check( 'a warning wins over a perfect score', 'd' === $score( 'myself', answers( 20 ), true )['result'] );
	check( 'each 0-point answer adds its tip', array( 9, 10 ) === $score( 'myself', answers( 8 ) )['groups']['list'] );
	check( 'result b with no 0-point answer shows the 1-point tips', array( 3, 4, 5, 6, 7, 8, 9, 10 ) === $score( 'myself', answers( 12 ) )['groups']['list'] );
	check( 'result a with no 0-point answer shows none', array() === $score( 'myself', answers( 16 ) )['groups']['list'] );
	check( 'a price built on the wrong thing is never result a', 'a' === $score( 'price', array_fill( 0, 9, 0 ) )['result'] && 'b' === $score( 'price', array_fill( 0, 9, 0 ), false, true )['result'] );

	// Built when, HOA, who sells, under 18 months, no permit, problems, tenant, fire zone, taxes, leases, death.
	$always = array( 'tds', 'nhd', 'safety', 'local', 'forms' );
	check( 'a plain newer home gets the basics', $always === $score( 'disclosures', array( 3, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 ) )['groups']['list'] );
	$list = $score( 'disclosures', array( 1, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0 ) )['groups']['list'];
	check( 'a 1970 home in a fire zone: lead and hardening, not the earthquake guide', in_array( 'lead', $list, true ) && in_array( 'harden', $list, true ) && in_array( 'space', $list, true ) && ! in_array( 'quake', $list, true ) );
	$list = $score( 'disclosures', array( 3, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0 ) )['groups']['list'];
	check( 'a 2015 home in a fire zone: no hardening notice', in_array( 'space', $list, true ) && ! in_array( 'harden', $list, true ) );
	$all = $score( 'disclosures', array( 4, 2, 1, 1, 2, 2, 1, 2, 2, 2, 2 ) );
	check( 'unsure of everything: every item, and an attorney first', array_keys( $library['disclosures']['items'] ) === $all['groups']['list'] && 'd' === $all['result'] );
	check( 'a sale to family is not sent to an attorney first', 'a' === $score( 'disclosures', array( 3, 0, 3, 0, 0, 0, 0, 0, 0, 0, 0 ) )['result'] );

	$not_yet = static function ( $stage ) { return array_merge( array( $stage ), array_fill( 0, 11, 1 ) ); };
	$first   = $score( 'closing', $not_yet( 0 ) );
	check( 'nothing done in the first week is on track', 'a' === $first['result'] && array( 2, 3, 4, 5 ) === $first['groups']['now'] && 7 === count( $first['groups']['later'] ) );
	check( 'nothing done in the last week is behind', 'c' === $score( 'closing', $not_yet( 3 ) )['result'] && 10 === count( $score( 'closing', $not_yet( 3 ) )['groups']['over'] ) );
	check( 'one late task needs attention', 'b' === $score( 'closing', array( 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 ) )['result'] );
	check( 'done and not needed are left out', array( 'over' => array(), 'now' => array(), 'later' => array() ) === $score( 'closing', array( 3, 0, 2, 0, 2, 0, 2, 0, 2, 0, 2, 0 ) )['groups'] );

	// Random answers to every quiz, through both versions.
	mt_srand( 7 );
	$cases = array();
	$php   = array();
	$seen  = array();
	foreach ( $library as $key => $quiz ) {
		for ( $i = 0; $i < 300; $i++ ) {
			$answers = array();
			foreach ( $quiz['questions'] as $question ) {
				// Lean one way or the other, so that high and low totals come up too.
				$top       = count( $question[1] ) - 1;
				$answers[] = 0 === mt_rand( 0, 2 ) ? mt_rand( 0, $top ) : ( 0 === $i % 3 ? 0 : ( 1 === $i % 3 ? $top : mt_rand( 0, $top ) ) );
			}
			$case    = array( $rules[ $key ], $answers, isset( $quiz['results']['d'] ) && 0 === $i % 7, 0 === $i % 5 );
			$cases[] = $case;
			$php[]   = $outcome = Quiz::score( ...$case );
			$seen[ $key ][ $outcome['result'] ] = true;
		}
	}
	foreach ( $library as $key => $quiz ) {
		check( "$key: every result can come up, and no other", ! array_diff_key( $quiz['results'], $seen[ $key ] ) && ! array_diff_key( $seen[ $key ], $quiz['results'] ) );
	}
	exec( 'node --version 2>&1', $out, $status );
	if ( 0 === $status ) {
		$file = tempnam( sys_get_temp_dir(), 'quiz' );
		file_put_contents( $file, json_encode( $cases ) );
		$script = 'require(process.argv[1]);const c=JSON.parse(require("fs").readFileSync(process.argv[2]));console.log(JSON.stringify(c.map(x=>FSBOQuiz.score(...x))))';
		$js     = shell_exec( 'node -e ' . escapeshellarg( $script ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/plugins/dos-fsbo-core/assets/quiz.js' ) . ' ' . escapeshellarg( $file ) );
		unlink( $file );
		check( 'quiz.js and PHP agree on ' . count( $cases ) . ' sets of answers', json_encode( $php ) === trim( (string) $js ) );
	} else {
		echo "  SKIP  quiz.js comparison (no node)\n";
	}

	echo "Pages and links\n";
	$links = Quiz::links();
	check( 'a published guide is found at its usual address', 'https://example.com/seller-resources/agent-or-attorney/' === $links['attorney'] );
	check( 'a draft guide is not linked', '' === $links['price'] );
	check( 'only known names and web addresses are saved', array( 'buyer' => 'https://example.com/b/' ) === Quiz::sanitize_links( array( 'buyer' => ' https://example.com/b/ ', 'price' => 'javascript:alert(1)', 'other' => 'https://example.com/' ) ) );
	$old_pages = static function ( array $status, $edited = null ) use ( $library ) {
		$GLOBALS['posts'] = $GLOBALS['options'] = array();
		$id = 0;
		foreach ( $library as $key => $quiz ) {
			$code = 'myself' === $key ? '[fsbo_seller_quiz]' : '[fsbo_quiz name="' . $key . '"]';
			$GLOBALS['options'][ 'myself' === $key ? 'fsbo_page_quiz' : 'fsbo_page_quiz_' . $key ] = ++$id;
			$GLOBALS['posts'][ $id ] = (object) array( 'post_status' => $status[ $key ] ?? 'draft', 'post_content' => '<p>' . $quiz['intro'] . "</p>\n\n" . $code . ( $key === $edited ? ' More.' : '' ) );
		}
		$public = Quiz::retire_pages();
		return array( $public, array_column( $GLOBALS['posts'], 'post_status' ), $GLOBALS['options'] );
	};
	check( 'the old draft pages go to the trash, and the new page stays a draft', array( false, array_fill( 0, 8, 'trash' ), array() ) === $old_pages( array() ) );
	check( 'one public page among them makes the new page public', true === $old_pages( array( 'price' => 'publish' ) )[0] );
	check( 'a page someone edited stays as it is', array( 'trash', 'trash', 'publish' ) === array_slice( $old_pages( array( 'price' => 'publish' ), 'price' )[1], 0, 3 ) );
	check( 'with none of the old pages, nothing happens', false === Quiz::retire_pages() );

	check( 'quizzes that need a review start off the page', array( 'myself', 'timing', 'price', 'ready', 'buyer' ) === array_keys( Quiz::shown() ) );
	$GLOBALS['options'] = array( 'fsbo_page_quizzes' => 5 );
	$GLOBALS['status']  = array( 5 => 'draft' );
	check( 'no link to the quizzes page while it is a draft', '' === Quiz::links()['quiz_ready'] );
	check( 'but the page itself can jump to another quiz', '#quiz-ready' === Quiz::links( true )['quiz_ready'] );
	$GLOBALS['status']  = array( 5 => 'publish' );
	check( 'a public page is linked at the quiz, and an unticked quiz is not', 'https://example.com/page-5/#quiz-ready' === Quiz::links()['quiz_ready'] && '' === Quiz::links()['quiz_closing'] && '' === Quiz::links( true )['quiz_closing'] );
	$GLOBALS['options'][ Quiz::SHOWN_OPTION ] = Quiz::sanitize_shown( array( '', 'closing', 'nope', 'price' ) );
	check( 'the settings keep known names in our order', array( 'price', 'closing' ) === $GLOBALS['options'][ Quiz::SHOWN_OPTION ] && array( 'price', 'closing' ) === array_keys( Quiz::shown() ) );
	$GLOBALS['options'][ Quiz::SHOWN_OPTION ] = Quiz::sanitize_shown( array( '' ) );
	check( 'none ticked means none', array() === Quiz::shown() );
	$GLOBALS['options'] = array();
	$GLOBALS['state']   = 'WA';
	check( 'the first quiz names the state', false !== strpos( Quiz_Library::all()['myself']['intro'], 'legal in Washington,' ) );
	check( 'the California quizzes are not offered elsewhere', array_values( array_diff( array_keys( $library ), array( 'disclosures', 'closing' ) ) ) === array_keys( Quiz::available() ) );
	$GLOBALS['state'] = '';
	check( 'and it reads well without a state', false !== strpos( Quiz_Library::all()['myself']['intro'], 'home is legal, and' ) );

	echo "Email form\n";
	$good = array( 'quiz' => 'myself', 'email' => 'Pat@Example.com', 'answers' => array( 2, 0, 0, 0, 0, 0, 0, 0, 0, 0 ), 'boxes' => array(), 'flag' => false, 'buyer' => true, 'tips' => true );
	$send = static function ( array $over = array() ) use ( $good ) { return Quiz::route_email( new WP_REST_Request( $over + $good ) ); };
	$GLOBALS['origin'] = false;
	check( 'another site is refused', 'fsbo_origin' === $send()->code );
	$GLOBALS['origin'] = true;
	check( 'a bad address is refused', 'fsbo_bad_email' === $send( array( 'email' => "a@example.com\nBcc: b@example.com" ) )->code );
	foreach ( array( 'nine answers' => array_fill( 0, 9, 1 ), 'an answer of 3' => array( 3, 1, 1, 1, 1, 1, 1, 1, 1, 1 ), 'an answer of -1' => array( -1, 1, 1, 1, 1, 1, 1, 1, 1, 1 ), 'text answers' => array_fill( 0, 10, '1' ), 'no list' => 'x' ) as $label => $answers ) {
		check( "$label: refused", 'fsbo_bad_answers' === $send( array( 'answers' => $answers ) )->code );
	}
	check( 'an unknown quiz, or one this state does not have, is refused', 'fsbo_bad_answers' === $send( array( 'quiz' => 'nope' ) )->code && 'fsbo_bad_answers' === $send( array( 'quiz' => array() ) )->code && 'fsbo_bad_answers' === $send( array( 'quiz' => 'disclosures', 'answers' => array_fill( 0, 11, 0 ) ) )->code );
	check( 'a warning is refused where the quiz has none', 'fsbo_bad_answers' === $send( array( 'quiz' => 'ready', 'flag' => true ) )->code );
	$send( array( 'website' => 'spam' ) );
	check( 'a bot gets nothing stored or sent', ! $wpdb->rows && ! $GLOBALS['sent'] );

	$GLOBALS['hits'] = array();
	$answer = $send();
	$mail   = $GLOBALS['sent'][0];
	check( 'sent to the lowercased address', is_array( $answer ) && 'pat@example.com' === $mail[0] );
	check( 'stored with the answers and the yes to tips', '0222222222' === $wpdb->rows[0]['answers'] && 'myself' === $wpdb->rows[0]['quiz'] && 1 === $wpdb->rows[0]['tips'] && 1 === $wpdb->rows[0]['has_buyer'] && 18 === $wpdb->rows[0]['score'] );
	check( 'the message has the result and only the matching tip', false !== strpos( $mail[3], 'You Are Ready to Start' ) && false !== strpos( $mail[3], '- Time.' ) && 1 === substr_count( $mail[3], "\n- " ) );
	check( 'with an unsubscribe link and header', false !== strpos( $mail[2], 'fsbo_quiz=off' ) && false !== strpos( $mail[3], 'fsbo_quiz=off' ) && 1 === count( $mail[4] ) );
	check( 'no link to a buyer guide that is not set', false === strpos( $mail[3], 'Already have a buyer' ) );

	$GLOBALS['options']['fsbo_quiz_links'] = array( 'buyer' => 'https://example.com/b/' );
	$send( array( 'tips' => false, 'flag' => true ) );
	$mail = $GLOBALS['sent'][1];
	check( 'one row per address and quiz', 1 === count( $wpdb->rows ) && 'd' === $wpdb->rows[0]['result'] );
	check( 'an empty box does not take back the earlier yes', 1 === $wpdb->rows[0]['tips'] );
	check( 'no unsubscribe link when tips were not asked for', false === strpos( $mail[2], 'fsbo_quiz=off' ) && array() === $mail[4] );
	check( 'the buyer guide shows once it is set', false !== strpos( $mail[3], 'https://example.com/b/' ) );

	$GLOBALS['mail_ok'] = false;
	check( 'a failed send is reported, and the lead is kept', 'fsbo_mail' === $send( array( 'email' => 'two@example.com' ) )->code && 2 === count( $wpdb->rows ) );
	$GLOBALS['mail_ok'] = true;
	$send();
	check( 'the fourth email of one quiz to one address in a day is refused', 'fsbo_rate' === $send()->code );

	$GLOBALS['hits'] = array();
	$send( array( 'quiz' => 'buyer', 'answers' => array_fill( 0, 8, 0 ), 'boxes' => array( 0, 5, 6, 99, '1' ) ) );
	$mail = end( $GLOBALS['sent'] );
	$row  = end( $wpdb->rows );
	check( 'a second quiz gets its own row', 3 === count( $wpdb->rows ) && 'buyer' === $row['quiz'] );
	check( 'a ticked warning decides the result, even if the page did not say so', 'd' === $row['result'] );
	check( 'only real boxes with a tip are in the message', false !== strpos( $mail[3], '- Overpayment.' ) && false !== strpos( $mail[3], '- Early move-in.' ) && 2 === substr_count( $mail[3], "\n- " ) );
	$GLOBALS['state'] = 'CA';
	$send( array( 'quiz' => 'closing', 'answers' => $not_yet( 1 ) ) );
	$mail = end( $GLOBALS['sent'] );
	check( 'the closing list comes in three parts, in order', 1 === preg_match( '/Usually done by now.*- Open escrow.*Do these now.*- Title report.*Coming up.*- Closing statement/s', $mail[3] ) );
	check( 'and its answers are not kept', '' === end( $wpdb->rows )['answers'] );

	$left = array();
	foreach ( $library as $key => $quiz ) {
		$item = $score( $key, array_map( static function ( $question ) { return count( $question[1] ) - 1; }, array_values( $quiz['questions'] ) ) );
		$mail = Quiz::mail( $quiz, $item, isset( $quiz['boxes'] ) ? array_filter( $quiz['boxes'][1], static function ( $box ) { return isset( $box[3] ); } ) : array(), true, '' );
		if ( preg_match( '/\{[a-z]+\}/', $mail['text'] . strip_tags( $mail['html'] ) ) ) { $left[] = $key; }
	}
	check( 'no unfilled {link} in any message', ! $left );

	echo "Dashboard\n";
	$GLOBALS['options']['fsbo_page_quizzes'] = 901;
	$GLOBALS['status'][901]                  = 'draft';
	check( 'no quizzes while their page is a draft', array() === Quiz::for_dashboard() );
	$GLOBALS['status'][901] = 'publish';
	$mine                   = Quiz::for_dashboard();
	check( 'the offered ones once it is public, each with its link', array_keys( Quiz::shown() ) === array_map( static function ( $quiz ) { return explode( '#quiz-', $quiz['url'] )[1]; }, $mine ) && 'https://example.com/page-901/#quiz-myself' === $mine[0]['url'] && 11 === $mine[0]['questions'] );

	echo "Counting\n";
	check( 'every card has its own icon', array_keys( Quiz::ICONS ) === array_keys( $library ) );
	check( 'an emailed list was counted, a failed send was not', 1 === count( array_keys( $wpdb->counts, 'buyer mail', true ) ) && 3 === count( array_keys( $wpdb->counts, 'myself mail', true ) ) );
	$count = static function ( $quiz, $step ) use ( $wpdb ) {
		$wpdb->counts    = array();
		$GLOBALS['hits'] = array();
		Quiz_Stats::route_count( new WP_REST_Request( array( 'quiz' => $quiz, 'step' => $step ) ) );
		return $wpdb->counts;
	};
	check( 'the page, an opening, a question and a result count', array( 'page view' ) === $count( 'page', 'view' ) && array( 'buyer open' ) === $count( 'buyer', 'open' ) && array( 'buyer q9' ) === $count( 'buyer', 'q9' ) && array( 'buyer d' ) === $count( 'buyer', 'd' ) && array( 'buyer join' ) === $count( 'buyer', 'join' ) );
	check( 'an unknown quiz, question, result or step does not', ! array_merge( $count( 'nope', 'open' ), $count( 'buyer', 'q10' ), $count( 'buyer', 'q0' ), $count( 'ready', 'd' ), $count( 'page', 'open' ), $count( 'buyer', 'view' ), $count( array(), 'open' ), $count( 'buyer', 1 ) ) );
	check( 'the page cannot claim an email was sent', ! $count( 'buyer', 'mail' ) );
	$GLOBALS['origin'] = false;
	check( 'another site cannot count', ! $count( 'buyer', 'open' ) );
	$GLOBALS['origin']      = true;
	$GLOBALS['cookie_user'] = 1;
	check( 'someone who edits the site is not counted', ! $count( 'buyer', 'open' ) );
	$GLOBALS['cookie_user'] = 2;
	check( 'a signed-in seller is', array( 'buyer open' ) === $count( 'buyer', 'open' ) );
	$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';
	check( 'a bot is not', ! $count( 'buyer', 'open' ) );
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
	$s = Quiz_Stats::summary( $library['buyer'], array( 'open' => 20, 'q1' => 15, 'q2' => 14, 'q3' => 9, 'q4' => 9, 'q5' => 8, 'q6' => 8, 'q7' => 8, 'q8' => 8, 'q9' => 7, 'a' => 4, 'd' => 3, 'mail' => 2 ) );
	check( 'the summary adds up', array( 20, 15, 7, 2 ) === array( $s['opened'], $s['started'], $s['finished'], $s['mailed'] ) && 9 === count( $s['answered'] ) );
	check( 'most people stop where the numbers drop most', array( 3, 5 ) === $s['stop'] );
	check( 'with no visits there is no such question', null === Quiz_Stats::summary( $library['buyer'], array() )['stop'] );

	$old = "<p>Pick the question on your mind. Each quiz takes a few minutes, you see your result right away and you do not need an account.</p>\n\n[fsbo_quizzes]";
	$GLOBALS['options']['fsbo_page_quizzes'] = 900;
	$GLOBALS['posts'][900] = (object) array( 'ID' => 900, 'post_content' => $old );
	Quiz::refresh_page();
	check( 'an untouched quizzes page keeps only the shortcode', '[fsbo_quizzes]' === $GLOBALS['posts'][900]->post_content );
	$GLOBALS['posts'][900]->post_content = $old . ' More.';
	Quiz::refresh_page();
	check( 'an edited one is left alone', $old . ' More.' === $GLOBALS['posts'][900]->post_content );

	echo "\n{$GLOBALS['pass']} passed, {$GLOBALS['fail']} failed\n";
	exit( $GLOBALS['fail'] ? 1 : 0 );
}
