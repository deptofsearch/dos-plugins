<?php
/**
 * How far people get through the seller quizzes: Listings, Quiz stats.
 *
 * quiz.js reports each step the first time a visitor reaches it, and this adds one to that day's total. Only
 * totals are kept: no answers, addresses, cookies or visitor ids, so the same person on another visit counts
 * again. The report is about visits, not people. Staff and bots are not counted.
 *
 * Steps: 'view' (the quizzes page, under the name PAGE), then for a quiz 'open', 'q1', 'q2' and so on as each
 * question is answered, the letter of the result, 'join' when "Create My Free Account" is pressed under a result,
 * and 'mail' when the list is emailed.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Quiz_Stats {

	const PAGE_SLUG  = 'fsbo-quiz-stats';
	const PAGE       = 'page';
	/** Counts an hour from one connection, and from everyone. */
	const IP_LIMIT   = 300;
	const SITE_LIMIT = 6000;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		if ( is_admin() ) {
			// After Quiz leads.
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 11 );
		}
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_quiz_stats';
	}

	public static function schema( $charset ) {
		return 'CREATE TABLE ' . self::table() . " (
				day date NOT NULL,
				quiz varchar(20) NOT NULL,
				step varchar(4) NOT NULL,
				hits int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day, quiz, step)
			) {$charset};";
	}

	/* ---------- Counting ---------- */

	public static function register_routes() {
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/quiz/count',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_count' ),
				// Public by design: a cached page can't count in PHP. The callback checks origin, bots and limits.
				'permission_callback' => '__return_true',
			)
		);
	}

	/** POST quiz/count { quiz, step }. Always answers ok, so nothing shows whether it counted. */
	public static function route_count( \WP_REST_Request $request ) {
		$p    = $request->get_json_params();
		$quiz = isset( $p['quiz'] ) && is_string( $p['quiz'] ) ? $p['quiz'] : '';
		$step = isset( $p['step'] ) && is_string( $p['step'] ) ? $p['step'] : '';
		if ( Value::origin_ok( $request ) && self::known( $quiz, $step ) && ! self::skipped()
			&& Security::hit( 'quiz_count:' . Security::ip_hash(), self::IP_LIMIT, HOUR_IN_SECONDS ) && Security::hit( 'quiz_count_all', self::SITE_LIMIT, HOUR_IN_SECONDS ) ) {
			self::add( $quiz, $step );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/** A list was emailed. The site knows that itself, so the page can't report it. */
	public static function mailed( $quiz ) {
		if ( ! self::skipped() ) {
			self::add( $quiz, 'mail' );
		}
	}

	/** Whether a page can report this step: one that exists in a quiz this site offers. */
	public static function known( $key, $step ) {
		if ( self::PAGE === $key ) {
			return 'view' === $step;
		}
		$quiz = Quiz::available()[ $key ] ?? null;
		return $quiz && ( in_array( $step, array( 'open', 'join' ), true ) || isset( $quiz['results'][ $step ] ) || in_array( $step, self::question_steps( $quiz ), true ) );
	}

	/** @return string[] q1, q2 and so on, with the "check all that fit" question last. */
	private static function question_steps( array $quiz ) {
		return array_map(
			static function ( $n ) {
				return 'q' . $n;
			},
			range( 1, Quiz::question_count( $quiz ) )
		);
	}

	/** Bots, and people who can edit the site, so testing a quiz doesn't change its numbers. */
	private static function skipped() {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === trim( $agent ) || preg_match( '/bot|crawl|spider|slurp|preview|headless/i', $agent ) ) {
			return true;
		}
		// The page sends the login cookie but no REST nonce, so WordPress treats it as logged out: read the cookie itself.
		$user = get_current_user_id();
		$user = $user ? $user : (int) wp_validate_logged_in_cookie( 0 );
		return $user && user_can( $user, 'edit_posts' );
	}

	private static function add( $quiz, $step ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (day, quiz, step, hits) VALUES (%s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', wp_date( 'Y-m-d' ), $quiz, $step ) );
	}

	/* ---------- The report ---------- */

	/**
	 * @param array $quiz  A quiz.
	 * @param int[] $steps Step => total.
	 * @return array opened, started, finished, mailed, joined; answered (question number => total); results (letter =>
	 *               total); stop: the question most people left at, as array( number, how many ), or null.
	 */
	public static function summary( array $quiz, array $steps ) {
		$answered = array();
		foreach ( self::question_steps( $quiz ) as $i => $step ) {
			$answered[ $i + 1 ] = (int) ( $steps[ $step ] ?? 0 );
		}
		$results = array();
		foreach ( array_keys( $quiz['results'] ) as $letter ) {
			$results[ $letter ] = (int) ( $steps[ $letter ] ?? 0 );
		}
		$stop = null;
		foreach ( $answered as $n => $total ) {
			$lost = $n > 1 ? $answered[ $n - 1 ] - $total : 0;
			if ( $lost > ( $stop ? $stop[1] : 0 ) ) {
				$stop = array( $n, $lost );
			}
		}
		return array(
			'opened'   => (int) ( $steps['open'] ?? 0 ),
			'started'  => $answered[1],
			'finished' => array_sum( $results ),
			'mailed'   => (int) ( $steps['mail'] ?? 0 ),
			'joined'   => (int) ( $steps['join'] ?? 0 ),
			'answered' => $answered,
			'results'  => $results,
			'stop'     => $stop,
		);
	}

	/** A share as a whole percent, '' with nothing to divide by. A lost request can't push it past 100%. */
	private static function percent( $part, $whole ) {
		return $whole ? min( 100, (int) round( 100 * $part / $whole ) ) . '%' : '';
	}

	private static function periods() {
		return array(
			7   => __( 'Last 7 days', 'dos-fsbo-core' ),
			30  => __( 'Last 30 days', 'dos-fsbo-core' ),
			90  => __( 'Last 90 days', 'dos-fsbo-core' ),
			0   => __( 'All time', 'dos-fsbo-core' ),
		);
	}

	/** @return array Quiz name => step => total, since a day ('' for all time). */
	private static function totals( $since ) {
		global $wpdb;
		$out = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT quiz, step, SUM(hits) AS total FROM ' . self::table() . ' WHERE day >= %s GROUP BY quiz, step', '' !== $since ? $since : '2000-01-01' ) ) as $row ) {
			$out[ $row->quiz ][ $row->step ] = (int) $row->total;
		}
		return $out;
	}

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Data_Model::POST_TYPE,
			__( 'Quiz stats', 'dos-fsbo-core' ),
			__( 'Quiz stats', 'dos-fsbo-core' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_admin' )
		);
	}

	private static function row( array $cells, $tag = 'td' ) {
		$html = '';
		foreach ( $cells as $i => $cell ) {
			$html .= "<{$tag}" . ( 'th' === $tag ? ' scope="col"' : '' ) . ( $i ? '' : ' class="column-primary"' ) . '>' . esc_html( (string) $cell ) . "</{$tag}>";
		}
		return '<tr>' . $html . '</tr>';
	}

	public static function render_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$days    = isset( $_GET['days'] ) && is_scalar( $_GET['days'] ) ? (int) $_GET['days'] : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$days    = isset( self::periods()[ $days ] ) ? $days : 30;
		$totals  = self::totals( $days ? wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS ) : '' );
		$shown   = Quiz::shown();
		$quizzes = array();
		foreach ( Quiz::available() as $key => $quiz ) {
			if ( isset( $shown[ $key ] ) || isset( $totals[ $key ] ) ) {
				$quizzes[ $key ] = $quiz;
			}
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'Quiz stats', 'dos-fsbo-core' ) . '</h1><ul class="subsubsub" style="float:none">';
		$links = array();
		foreach ( self::periods() as $n => $label ) {
			$links[] = '<li><a href="' . esc_url( admin_url( 'edit.php?post_type=' . Data_Model::POST_TYPE . '&page=' . self::PAGE_SLUG . '&days=' . $n ) ) . '"' . ( $n === $days ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo implode( ' | ', $links ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		/* translators: %s: number of visits. */
		echo '<p>' . esc_html( sprintf( __( 'Visits to the quizzes page: %s', 'dos-fsbo-core' ), number_format_i18n( $totals[ self::PAGE ]['view'] ?? 0 ) ) ) . '</p>';

		echo '<table class="widefat striped"><thead>' . self::row( array( __( 'Quiz', 'dos-fsbo-core' ), __( 'Opened', 'dos-fsbo-core' ), __( 'Started', 'dos-fsbo-core' ), __( 'Finished', 'dos-fsbo-core' ), __( 'Finish rate', 'dos-fsbo-core' ), __( 'Lists emailed', 'dos-fsbo-core' ), __( 'Went to create an account', 'dos-fsbo-core' ), __( 'Where most people stop', 'dos-fsbo-core' ) ), 'th' ) . '</thead><tbody>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$details = '';
		foreach ( $quizzes as $key => $quiz ) {
			$s    = self::summary( $quiz, $totals[ $key ] ?? array() );
			/* translators: 1: question number, 2: how many people stopped there. */
			$stop = $s['stop'] ? sprintf( __( 'Question %1$d (%2$s stopped)', 'dos-fsbo-core' ), $s['stop'][0], number_format_i18n( $s['stop'][1] ) ) : '';
			echo self::row( array( $quiz['title'], number_format_i18n( $s['opened'] ), number_format_i18n( $s['started'] ), number_format_i18n( $s['finished'] ), self::percent( $s['finished'], $s['started'] ), number_format_i18n( $s['mailed'] ), number_format_i18n( $s['joined'] ), $stop ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( $s['started'] ) {
				$details .= self::details( $quiz, $s );
			}
		}
		echo '</tbody></table>';
		if ( '' !== $details ) {
			echo '<h2>' . esc_html__( 'Question by question', 'dos-fsbo-core' ) . '</h2>' . $details; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<p class="description" style="margin-top:1.5em">' . esc_html__( 'Started means the first question was answered. Each quiz counts once per page visit, so someone who comes back later counts again. Visits by people who can edit this site are not counted. Only totals are kept, never who answered or what they chose.', 'dos-fsbo-core' ) . '</p></div>';
	}

	/** One quiz's questions and results, folded away. */
	private static function details( array $quiz, array $s ) {
		$html = '<details class="card" style="max-width:none"><summary style="cursor:pointer"><strong>' . esc_html( $quiz['title'] ) . '</strong></summary><table class="widefat striped" style="margin:1em 0"><thead>' . self::row( array( __( 'Question', 'dos-fsbo-core' ), __( 'Answered it', 'dos-fsbo-core' ), __( 'Of those who started', 'dos-fsbo-core' ) ), 'th' ) . '</thead><tbody>';
		foreach ( $s['answered'] as $n => $total ) {
			$html .= self::row( array( $n . '. ' . ( $quiz['questions'][ $n ][0] ?? $quiz['boxes'][0] ), number_format_i18n( $total ), self::percent( $total, $s['started'] ) ) );
		}
		$html .= '</tbody></table>';
		if ( $s['finished'] ) {
			$html .= '<table class="widefat striped" style="margin:1em 0"><thead>' . self::row( array( __( 'Result', 'dos-fsbo-core' ), __( 'Got it', 'dos-fsbo-core' ), __( 'Of those who finished', 'dos-fsbo-core' ) ), 'th' ) . '</thead><tbody>';
			foreach ( $s['results'] as $letter => $total ) {
				$html .= self::row( array( $quiz['results'][ $letter ][0], number_format_i18n( $total ), self::percent( $total, $s['finished'] ) ) );
			}
			$html .= '</tbody></table>';
		}
		return $html . '</details>';
	}
}
