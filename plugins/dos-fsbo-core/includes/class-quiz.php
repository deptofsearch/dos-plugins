<?php
/**
 * The seller quizzes: [fsbo_quizzes] is the page where a visitor picks one, [fsbo_quiz name="price"] shows one by
 * itself ([fsbo_seller_quiz] is the first of them), and the email form posts to fsbo/v1/quiz/email.
 *
 * The questions, results and tips are in class-quiz-library.php; this file shows them, scores them and emails
 * the list. The page is public: no account, and nothing from it depends on the dashboard.
 *
 * The result shows in the browser as soon as the last question is answered. The site gets anonymous counts of how
 * far people got and which result came up (class-quiz-stats.php), never the answers. Only when the visitor asks for
 * the list by email does anything about them reach the site: the email address, the
 * answers, and which ticked boxes have a tip. A ticked box without a tip is sent only as "a warning applies" or
 * "already has a buyer". What is kept: the result, and for a point-scored quiz its answers.
 *
 * The scoring is written twice, here for the email and in assets/quiz.js for the page; tests/test-fsbo-quiz.php
 * runs both on the same answers. Nothing names a market: guide pages are found by their usual address or set
 * under Settings.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Quiz {

	const LINKS_OPTION = 'fsbo_quiz_links';
	const SHOWN_OPTION = 'fsbo_quizzes_shown';
	const PAGE_SLUG    = 'fsbo-quiz-leads';
	/** Emails a day to one address: for one quiz, and for all of them together. */
	const EMAIL_LIMIT  = 3;
	const EMAIL_TOTAL  = 10;
	const IP_LIMIT     = 12;

	/** Where each guide usually lives. A link set under Settings wins; without either, the words show unlinked. */
	const DEFAULT_PATHS = array(
		'price'     => 'seller-resources/price-your-home',
		'paperwork' => '',
		'resources' => 'seller-resources',
		'attorney'  => 'seller-resources/agent-or-attorney',
		'options'   => 'seller-resources/agent-or-attorney',
		'buyer'     => '',
	);

	/** Card icons by quiz: 24 by 24 line drawings. */
	const ICONS = array(
		'myself'      => 'M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M4.5 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0M17 11l2 2 4-4',
		'timing'      => 'M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM16 2v4M8 2v4M3 10h18',
		'price'       => 'M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8zM7 7h.01',
		'ready'       => 'M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2zM9 22V12h6v10',
		'buyer'       => 'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M5 7a4 4 0 1 0 8 0 4 4 0 1 0-8 0M23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
		'offer'       => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M16 13H8M16 17H8',
		'disclosures' => 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2M9 2h6a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V3a1 1 0 0 1 1-1zM9 14l2 2 4-4',
		'closing'     => 'M2 15.5a5.5 5.5 0 1 0 11 0 5.5 5.5 0 1 0-11 0M11.4 11.6L21 2M15.5 7.5l3 3L22 7l-3-3',
	);

	/** Copies on one page need their own field ids. */
	private static $count = 0;

	public static function hooks() {
		add_shortcode( 'fsbo_quizzes', array( __CLASS__, 'render_picker' ) );
		add_shortcode( 'fsbo_quiz', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'fsbo_seller_quiz', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_old_page' ), 1 );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_post_fsbo_quiz_delete', array( __CLASS__, 'handle_delete' ) );
		}
	}

	public static function register_assets() {
		wp_register_style( 'fsbo-quiz', plugins_url( 'assets/quiz.css', PLUGIN_FILE ), array( 'fsbo-listings' ), VERSION );
		wp_register_script( 'fsbo-quiz', plugins_url( 'assets/quiz.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	/* ---------- The quizzes ---------- */

	/** @return array The quizzes this site can offer, by key. One about a state's law needs that service area. */
	public static function available() {
		$state = Fields::service_area()['state'];
		return array_filter(
			Quiz_Library::all(),
			static function ( $quiz ) use ( $state ) {
				return empty( $quiz['state'] ) || $quiz['state'] === $state;
			}
		);
	}

	/** The quizzes ticked under Settings, or by default every one that doesn't wait for a review. */
	public static function default_shown() {
		return array_keys(
			array_filter(
				Quiz_Library::all(),
				static function ( $quiz ) {
					return empty( $quiz['review'] );
				}
			)
		);
	}

	/** @return array The quizzes on the quizzes page, by key. */
	public static function shown() {
		$on = get_option( self::SHOWN_OPTION, self::default_shown() );
		return array_intersect_key( self::available(), array_flip( is_array( $on ) ? $on : array() ) );
	}

	/** Settings sanitizer: known quiz names, in our order. */
	public static function sanitize_shown( $value ) {
		return array_values( array_intersect( array_keys( Quiz_Library::all() ), is_array( $value ) ? $value : array() ) );
	}

	/** @return array Page option suffix => title, slug and content, for Lifecycle::pages(). */
	public static function pages() {
		return array(
			'quizzes' => array(
				__( 'Seller Quizzes', 'dos-fsbo-core' ),
				'seller-quizzes',
				'[fsbo_quizzes]',
			),
		);
	}

	private static function page_intro() {
		return __( 'Pick the question on your mind. Each quiz takes a few minutes, you see your result right away and you do not need an account.', 'dos-fsbo-core' );
	}

	/** 0.46.0 wrote the opening line into the page. Where nobody has edited it, leave only the shortcode, which now has it. */
	public static function refresh_page() {
		$post = get_post( (int) get_option( 'fsbo_page_quizzes' ) );
		if ( $post && trim( $post->post_content ) === '<p>' . self::page_intro() . "</p>\n\n[fsbo_quizzes]" ) {
			wp_update_post( array( 'ID' => $post->ID, 'post_content' => '[fsbo_quizzes]' ) );
		}
	}

	/** Questions a visitor steps through, the "check all that fit" one included. */
	public static function question_count( array $quiz ) {
		return count( $quiz['questions'] ) + ( isset( $quiz['boxes'] ) ? 1 : 0 );
	}

	private static function icon( $key ) {
		return '<span class="fsbo-quiz-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="' . esc_attr( self::ICONS[ $key ] ?? self::ICONS['myself'] ) . '"/></svg></span>';
	}

	/**
	 * 0.45.0 gave every quiz its own page. Move those to the trash; one somebody has edited stays.
	 *
	 * @return bool Whether any of them was public, so the page that replaces them should be too.
	 */
	public static function retire_pages() {
		$public = false;
		foreach ( Quiz_Library::all() as $key => $quiz ) {
			$option = 'fsbo_page_' . ( 'myself' === $key ? 'quiz' : 'quiz_' . $key );
			$id     = (int) get_option( $option );
			$post   = $id ? get_post( $id ) : null;
			delete_option( $option );
			if ( ! $post || 'trash' === $post->post_status ) {
				continue;
			}
			$public = $public || 'publish' === $post->post_status;
			$code   = 'myself' === $key ? '[fsbo_seller_quiz]' : '[fsbo_quiz name="' . $key . '"]';
			if ( trim( $post->post_content ) === '<p>' . $quiz['intro'] . "</p>\n\n" . $code ) {
				wp_trash_post( $id );
			}
		}
		return $public;
	}

	/** An old quiz page's address leads to that quiz on the quizzes page. */
	public static function redirect_old_page() {
		if ( ! is_404() ) {
			return;
		}
		$slug  = trim( (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH ), '/' );
		$links = self::links();
		foreach ( self::shown() as $key => $quiz ) {
			if ( basename( $slug ) === $quiz['slug'] && '' !== $links[ 'quiz_' . $key ] ) {
				wp_safe_redirect( $links[ 'quiz_' . $key ], 301 );
				exit;
			}
		}
	}

	private static function link_labels() {
		return array(
			'price'     => __( 'How to Price Your Home', 'dos-fsbo-core' ),
			'value'     => __( 'home value tool', 'dos-fsbo-core' ),
			'paperwork' => __( 'paperwork checklist', 'dos-fsbo-core' ),
			'resources' => __( 'Seller Resources', 'dos-fsbo-core' ),
			'attorney'  => __( 'When to Bring In an Agent or Attorney', 'dos-fsbo-core' ),
		);
	}

	private static function buyer_text() {
		return __( 'Already have a buyer? Here is what to do next', 'dos-fsbo-core' );
	}

	/* ---------- Links ---------- */

	/**
	 * @param bool $here Whether the links are for the quizzes page itself, where another quiz is a jump.
	 * @return array Link name => URL, '' for a page that doesn't exist or isn't published.
	 */
	public static function links( $here = false ) {
		$saved = get_option( self::LINKS_OPTION, array() );
		$out   = array();
		foreach ( self::DEFAULT_PATHS as $key => $path ) {
			$out[ $key ] = is_array( $saved ) && ! empty( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
			if ( '' === $out[ $key ] && '' !== $path ) {
				$page = get_page_by_path( $path, OBJECT, 'page' );
				if ( $page && 'publish' === $page->post_status ) {
					$out[ $key ] = (string) get_permalink( $page );
				}
			}
		}
		$out['value']   = Value::enabled() ? Lifecycle::page_url( 'home_value' ) : '';
		$out['account'] = Lifecycle::page_url( 'account' );
		$page = self::page_link();
		$on   = self::shown();
		foreach ( array_keys( self::available() ) as $key ) {
			$out[ 'quiz_' . $key ] = ( $here || '' !== $page ) && isset( $on[ $key ] ) ? ( $here ? '' : $page ) . '#quiz-' . $key : '';
		}
		return $out;
	}

	/** Settings sanitizer: known names and http(s) addresses only. */
	public static function sanitize_links( $value ) {
		$out = array();
		foreach ( array_keys( self::DEFAULT_PATHS ) as $key ) {
			$url = is_array( $value ) && isset( $value[ $key ] ) && is_string( $value[ $key ] ) ? esc_url_raw( trim( $value[ $key ] ), array( 'https', 'http' ) ) : '';
			if ( '' !== $url ) {
				$out[ $key ] = $url;
			}
		}
		return $out;
	}

	/** Setting labels, for the Settings screen. */
	public static function setting_labels() {
		return array(
			'price'     => __( 'Pricing guide', 'dos-fsbo-core' ),
			'paperwork' => __( 'Paperwork checklist', 'dos-fsbo-core' ),
			'resources' => __( 'Seller resources', 'dos-fsbo-core' ),
			'attorney'  => __( 'How to find an attorney', 'dos-fsbo-core' ),
			'options'   => __( 'Compare your options for help', 'dos-fsbo-core' ),
			'buyer'     => __( '"I already have a buyer" guide', 'dos-fsbo-core' ),
		);
	}

	private static function tip_html( $text, array $links, $style = '' ) {
		$html = esc_html( $text );
		foreach ( self::link_labels() as $key => $label ) {
			$to   = '' !== $links[ $key ] ? '<a href="' . esc_url( $links[ $key ] ) . '"' . $style . '>' . esc_html( $label ) . '</a>' : esc_html( $label );
			$html = str_replace( '{' . $key . '}', $to, $html );
		}
		return $html;
	}

	private static function tip_text( $text, array $links ) {
		foreach ( self::link_labels() as $key => $label ) {
			$text = str_replace( '{' . $key . '}', $label . ( '' !== $links[ $key ] ? ' (' . $links[ $key ] . ')' : '' ), $text );
		}
		return $text;
	}

	/** Action name => its words and the link it uses. 'email' is a button on the page only, so it isn't here. */
	private static function action_list() {
		$out = array(
			'list'      => array( __( 'Create Your Free Listing', 'dos-fsbo-core' ), 'account' ),
			'value'     => array( __( 'See What Homes Like Yours Sell For', 'dos-fsbo-core' ), 'value' ),
			'attorney'  => array( __( 'How to Find an Attorney', 'dos-fsbo-core' ), 'attorney' ),
			'resources' => array( __( 'Browse Seller Resources', 'dos-fsbo-core' ), 'resources' ),
			'options'   => array( __( 'Compare your options for help', 'dos-fsbo-core' ), 'options' ),
			'price'     => array( __( 'Read how to price your home', 'dos-fsbo-core' ), 'price' ),
			'paperwork' => array( __( 'See the paperwork checklist', 'dos-fsbo-core' ), 'paperwork' ),
		);
		foreach ( self::available() as $key => $quiz ) {
			/* translators: %s: quiz title. */
			$out[ 'quiz_' . $key ] = array( sprintf( __( 'Next quiz: %s', 'dos-fsbo-core' ), $quiz['title'] ), 'quiz_' . $key );
		}
		return $out;
	}

	/**
	 * What to press under a result: the button (the first choice that has a page), then the quiet text link.
	 *
	 * @param array $result One of a quiz's results.
	 * @return array 'button' and 'link', each array( label, URL ) and left out when it has no page.
	 */
	private static function actions( array $result, array $links ) {
		$all = self::action_list();
		$out = array();
		foreach ( $result[2] as $name ) {
			if ( isset( $all[ $name ] ) && ! empty( $links[ $all[ $name ][1] ] ) ) {
				$out['button'] = array( $all[ $name ][0], $links[ $all[ $name ][1] ] );
				break;
			}
		}
		$name = isset( $result[3] ) ? $result[3] : '';
		if ( isset( $all[ $name ] ) && ! empty( $links[ $all[ $name ][1] ] ) && ( ! isset( $out['button'] ) || $out['button'][1] !== $links[ $all[ $name ][1] ] ) ) {
			$out['link'] = array( $all[ $name ][0], $links[ $all[ $name ][1] ] );
		}
		return $out;
	}

	/* ---------- Scoring (the same rules as assets/quiz.js) ---------- */

	/** The part of a quiz the scoring needs, as the page carries it. */
	public static function rules( array $quiz ) {
		$rules = array( 'mode' => $quiz['mode'] );
		if ( 'score' === $quiz['mode'] ) {
			$rules += array( 'a' => $quiz['a'], 'b' => $quiz['b'] );
		} elseif ( 'list' === $quiz['mode'] ) {
			$rules += array( 'when' => array(), 'flags' => $quiz['flags'] );
			// Pairs, not a map, so the order survives in both languages.
			foreach ( $quiz['when'] as $item => $all ) {
				$rules['when'][] = array( $item, $all );
			}
		} else {
			$rules['due'] = array();
			foreach ( $quiz['items'] as $n => $item ) {
				$rules['due'][] = array( $n, $item[2] );
			}
		}
		return $rules;
	}

	/** Whether every array( question, answers that count ) holds. */
	private static function matches( array $all, array $answers ) {
		foreach ( $all as $one ) {
			if ( ! in_array( $answers[ $one[0] - 1 ], $one[1], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array $rules   rules()'s answer.
	 * @param int[] $answers Which answer was chosen for each question, from 0, in order.
	 * @param bool  $flag    Whether a ticked box is a warning.
	 * @param bool  $cap     Whether a ticked box keeps the result from being a.
	 * @return array score, result (a to d), groups (group name => item ids).
	 */
	public static function score( array $rules, array $answers, $flag, $cap ) {
		$score  = 0;
		$groups = array( 'list' => array() );
		if ( 'score' === $rules['mode'] ) {
			$low = array( array(), array(), array() );
			foreach ( $answers as $i => $answer ) {
				$score             += 2 - $answer;
				$low[ 2 - $answer ][] = $i + 1;
			}
			$result = $score >= $rules['a'] && ! $cap ? 'a' : ( $score >= $rules['b'] ? 'b' : 'c' );
			// Result b points at the list, so with no 0-point answer it shows the 1-point ones.
			$groups['list'] = ! $low[0] && 'b' === $result && ! $flag ? $low[1] : $low[0];
		} elseif ( 'list' === $rules['mode'] ) {
			$result = 'a';
			foreach ( $rules['when'] as $item ) {
				if ( self::matches( $item[1], $answers ) ) {
					$groups['list'][] = $item[0];
				}
			}
			foreach ( $rules['flags'] as $one ) {
				$flag = $flag || self::matches( array( $one ), $answers );
			}
		} else {
			$groups = array( 'over' => array(), 'now' => array(), 'later' => array() );
			foreach ( $rules['due'] as $item ) {
				if ( 1 === $answers[ $item[0] - 1 ] ) {
					$groups[ $item[1] < $answers[0] ? 'over' : ( $item[1] === $answers[0] ? 'now' : 'later' ) ][] = $item[0];
				}
			}
			$late   = count( $groups['over'] );
			$result = $late > 2 ? 'c' : ( $late ? 'b' : 'a' );
		}
		return array(
			'score'  => $score,
			'result' => $flag ? 'd' : $result,
			'groups' => $groups,
		);
	}

	/** The answers as sent, or null when one is missing or isn't one of the choices. */
	private static function clean_answers( array $quiz, $raw ) {
		if ( ! is_array( $raw ) || count( $raw ) !== count( $quiz['questions'] ) ) {
			return null;
		}
		$out = array();
		foreach ( array_values( $raw ) as $i => $value ) {
			if ( ! is_int( $value ) || ! isset( $quiz['questions'][ $i + 1 ][1][ $value ] ) ) {
				return null;
			}
			$out[] = $value;
		}
		return $out;
	}

	/** The ticked boxes that have a tip, as sent: box number => box. Anything else is dropped. */
	private static function clean_boxes( array $quiz, $raw ) {
		$out = array();
		foreach ( isset( $quiz['boxes'] ) ? $quiz['boxes'][1] : array() as $i => $box ) {
			if ( isset( $box[3] ) && is_array( $raw ) && in_array( $i, $raw, true ) ) {
				$out[ $i ] = $box;
			}
		}
		return $out;
	}

	/* ---------- The page ---------- */

	/** [fsbo_quiz name="price"]: a name from Quiz_Library::all(). */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'name' => 'myself' ), $atts, 'fsbo_quiz' );
		return self::show( sanitize_key( $atts['name'] ) );
	}

	public static function render() {
		return self::show( 'myself' );
	}

	/** [fsbo_quizzes]: a card for each quiz; quiz.js opens the one picked, from its <template>. */
	public static function render_picker() {
		$all = self::shown();
		if ( ! $all ) {
			return current_user_can( 'edit_posts' ) ? '<p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Only editors see this: no quiz is ticked under Settings, FSBO, Seller quizzes.', 'dos-fsbo-core' ) . '</p>' : '';
		}
		$forms = '';
		foreach ( $all as $key => $quiz ) {
			$forms .= '<template data-quiz-name="' . esc_attr( $key ) . '"><p class="fsbo-quiz-all"><a href="#all-quizzes">&larr; ' . esc_html__( 'All quizzes', 'dos-fsbo-core' ) . '</a></p><div class="fsbo-quiz-head fsbo-quiz-part-' . esc_attr( $quiz['part'] ) . '">' . self::icon( $key ) . '<div><h2 tabindex="-1">' . esc_html( $quiz['title'] ) . '</h2><p>' . esc_html( $quiz['intro'] ) . '</p></div></div>' . self::show( $key, true ) . '</template>';
		}
		return '<div class="fsbo-quizzes" data-fsbo-quizzes><noscript><p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Turn on JavaScript to take a quiz.', 'dos-fsbo-core' ) . '</p></noscript>'
			. '<div id="all-quizzes" class="fsbo-quiz-menu" tabindex="-1" data-quizzes="menu"><p class="fsbo-quiz-lead">' . esc_html( self::page_intro() ) . '</p>' . self::cards_html( '', 'h2' ) . '</div><div class="fsbo-quiz-open" data-quizzes="open" hidden></div>' . $forms . '</div>';
	}

	/** Headings for the stages of a sale, in order. */
	private static function parts() {
		return array(
			'list'  => __( 'Before you list', 'dos-fsbo-core' ),
			'offer' => __( 'When buyers show up', 'dos-fsbo-core' ),
			'close' => __( 'After you accept an offer', 'dos-fsbo-core' ),
		);
	}

	/**
	 * A card for each quiz offered, under its stage of the sale.
	 *
	 * @param string $page The quizzes page's address, '' on that page itself.
	 * @param string $tag  The stage headings' tag.
	 */
	private static function cards_html( $page, $tag ) {
		$html = '';
		foreach ( self::parts() as $part => $heading ) {
			$cards = '';
			foreach ( self::shown() as $key => $quiz ) {
				if ( $quiz['part'] === $part ) {
					/* translators: %d: number of questions. */
					$cards .= '<li><a class="fsbo-quiz-card" href="' . esc_url( $page . '#quiz-' . $key ) . '">' . self::icon( $key ) . '<strong>' . esc_html( $quiz['title'] ) . '</strong><span>' . esc_html( $quiz['blurb'] ) . '</span><small>' . esc_html( sprintf( __( '%d questions', 'dos-fsbo-core' ), self::question_count( $quiz ) ) ) . '<b aria-hidden="true">' . esc_html__( 'Start', 'dos-fsbo-core' ) . ' &rarr;</b></small></a></li>';
				}
			}
			if ( '' !== $cards ) {
				$html .= '<section class="fsbo-quiz-part-' . $part . '"><' . $tag . '>' . esc_html( $heading ) . '</' . $tag . '><ul class="fsbo-quiz-cards">' . $cards . '</ul></section>';
			}
		}
		return $html;
	}

	/** The quizzes page's address, '' when it isn't published. */
	private static function page_link() {
		$id = (int) get_option( 'fsbo_page_quizzes' );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/** My Listings for someone not signed in: the same cards, leading to the quizzes page. '' when there is nothing to offer. */
	public static function teaser_html() {
		$page = self::page_link();
		if ( '' === $page || ! self::shown() ) {
			return '';
		}
		wp_enqueue_style( 'fsbo-quiz' );
		return '<div id="quizzes" class="fsbo-quizzes fsbo-quiz-menu fsbo-quiz-teaser"><h2>' . esc_html__( 'Are You Ready to Sell?', 'dos-fsbo-core' ) . '</h2><p class="fsbo-quiz-lead">' . esc_html( self::page_intro() ) . '</p>' . self::cards_html( $page, 'h3' ) . '</div>';
	}

	/** @return array The quizzes for the seller dashboard's script, [] when their page isn't published. */
	public static function for_dashboard() {
		$page = self::page_link();
		$out  = array();
		foreach ( '' !== $page ? self::shown() : array() as $key => $quiz ) {
			$out[] = array(
				'title'     => $quiz['title'],
				'blurb'     => $quiz['blurb'],
				'part'      => self::parts()[ $quiz['part'] ],
				'questions' => self::question_count( $quiz ),
				'url'       => $page . '#quiz-' . $key,
			);
		}
		return $out;
	}

	/** One <li>, hidden until quiz.js shows it. */
	private static function item_html( $id, $heading, $text, array $links ) {
		return '<li data-item="' . esc_attr( $id ) . '" hidden><strong>' . esc_html( $heading ) . '.</strong> ' . self::tip_html( $text, $links ) . '</li>';
	}

	/** @param bool $here Whether it is on the quizzes page. */
	private static function show( $key, $here = false ) {
		$all = self::available();
		if ( ! isset( $all[ $key ] ) ) {
			return current_user_can( 'edit_posts' ) ? '<p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Only editors see this: there is no quiz by that name, or it is about the law of a state other than this site\'s service area.', 'dos-fsbo-core' ) . '</p>' : '';
		}
		$quiz = $all[ $key ];
		wp_enqueue_style( 'fsbo-quiz' );
		wp_enqueue_script( 'fsbo-quiz' );
		$id = 'fsbo-quiz-' . ( ++self::$count );
		if ( 1 === self::$count ) {
			$config = array(
				'url'   => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/quiz/email' ) ),
				'count' => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/quiz/count' ) ),
				'in'    => Nav::COOKIE,
			);
			wp_add_inline_script( 'fsbo-quiz', 'window.fsboQuiz = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		}
		$links = self::links( $here );
		$boxes = isset( $quiz['boxes'] ) ? $quiz['boxes'] : null;
		$total = self::question_count( $quiz );

		$html  = '<div class="fsbo-quiz" id="' . $id . '" data-fsbo-quiz="' . esc_attr( $key ) . '" data-rules="' . esc_attr( wp_json_encode( self::rules( $quiz ) ) ) . '">';
		$html .= '<noscript><p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Turn on JavaScript to take the quiz.', 'dos-fsbo-core' ) . '</p></noscript>';

		$html .= '<form class="fsbo-quiz-form" data-quiz="form" novalidate hidden>';
		$html .= '<div class="fsbo-quiz-progress"><span data-quiz="count"></span><progress max="' . $total . '" value="1" aria-hidden="true" data-quiz="bar"></progress></div>';
		foreach ( $quiz['questions'] as $n => $question ) {
			$html .= '<fieldset data-quiz="step" hidden><legend tabindex="-1">' . esc_html( $question[0] ) . '</legend>';
			foreach ( $question[1] as $i => $answer ) {
				$html .= '<label class="fsbo-quiz-choice"><input type="radio" name="' . $id . '-q' . $n . '" value="' . (int) $i . '"><span>' . esc_html( $answer ) . '</span></label>';
			}
			$html .= '</fieldset>';
		}
		if ( $boxes ) {
			$html .= '<fieldset data-quiz="step" hidden><legend tabindex="-1">' . esc_html( $boxes[0] ) . '</legend>';
			foreach ( $boxes[1] as $i => $box ) {
				$html .= '<label class="fsbo-quiz-choice"><input type="checkbox" value="' . $box[0] . '"' . ( isset( $box[3] ) ? ' data-box="' . (int) $i . '"' : '' ) . '><span>' . esc_html( $box[1] ) . '</span></label>';
			}
			$html .= '</fieldset>';
		}
		$html .= '<p class="fsbo-quiz-error" role="alert" data-quiz="error"></p>';
		$html .= '<div class="fsbo-quiz-nav"><button type="button" class="fsbo-button fsbo-button-secondary" data-quiz="back">' . esc_html__( 'Back', 'dos-fsbo-core' ) . '</button>';
		$html .= '<button type="submit" class="fsbo-button fsbo-button-primary" data-quiz="next" data-last="' . esc_attr__( 'See My Result', 'dos-fsbo-core' ) . '">' . esc_html__( 'Next', 'dos-fsbo-core' ) . '</button></div></form>';

		$html .= '<div class="fsbo-quiz-result" data-quiz="result" hidden>';
		foreach ( $quiz['results'] as $letter => $result ) {
			$html   .= '<section data-result="' . $letter . '" hidden><p class="fsbo-quiz-kicker">' . esc_html__( 'Your result', 'dos-fsbo-core' ) . '</p><h2 tabindex="-1">' . esc_html( $result[0] ) . '</h2><p>' . esc_html( $result[1] ) . '</p>';
			$actions = self::actions( $result, $links );
			$html   .= '<p class="fsbo-quiz-actions">';
			if ( in_array( 'email', $result[2], true ) ) {
				$html .= '<button type="button" class="fsbo-button fsbo-button-primary" data-quiz="to-email">' . esc_html__( 'Email Me My List', 'dos-fsbo-core' ) . '</button>';
			}
			if ( isset( $actions['button'] ) ) {
				$html .= '<a class="fsbo-button fsbo-button-primary" href="' . esc_url( $actions['button'][1] ) . '">' . esc_html( $actions['button'][0] ) . '</a>';
			}
			if ( isset( $actions['link'] ) ) {
				$html .= '<a class="fsbo-quiz-more" href="' . esc_url( $actions['link'][1] ) . '">' . esc_html( $actions['link'][0] ) . '</a>';
			}
			$html .= '</p></section>';
		}
		if ( '' !== $links['buyer'] ) {
			$html .= '<p class="fsbo-quiz-buyer" data-quiz="buyer" hidden><a href="' . esc_url( $links['buyer'] ) . '">' . esc_html( self::buyer_text() ) . '</a></p>';
		}
		foreach ( self::group_titles( $quiz ) as $group => $title ) {
			$html .= '<div class="fsbo-quiz-tips" data-group="' . esc_attr( $group ) . '" hidden><h3>' . esc_html( $title ) . '</h3><ul>';
			if ( 'list' === $group && $boxes ) {
				foreach ( $boxes[1] as $i => $box ) {
					if ( isset( $box[3] ) ) {
						$html .= self::item_html( 'box' . $i, $box[2], $box[3], $links );
					}
				}
			}
			if ( 'list' !== $group || 'stage' !== $quiz['mode'] ) {
				foreach ( $quiz['items'] as $item => $tip ) {
					$html .= self::item_html( $item, $tip[0], $tip[1], $links );
				}
			}
			$html .= '</ul></div>';
		}

		if ( Nav::ready() ) {
			// The page is cached for everyone, so quiz.js picks one of these by the signed-in cookie.
			$html .= '<div class="fsbo-quiz-join" data-quiz="join" hidden><h3>' . esc_html__( 'Ready for the next step?', 'dos-fsbo-core' ) . '</h3><p>' . esc_html__( 'Create a free seller account to build your listing a step at a time. Buyers message you through the site, so your email address and phone number stay private.', 'dos-fsbo-core' ) . '</p>'
				. '<p class="fsbo-quiz-actions"><a class="fsbo-button fsbo-button-primary" href="' . esc_url( $links['account'] ) . '" data-quiz="join-link">' . esc_html__( 'Create My Free Account', 'dos-fsbo-core' ) . '</a><a class="fsbo-quiz-more" href="' . esc_url( add_query_arg( 'fsbo_tab', 'login', $links['account'] ) ) . '">' . esc_html__( 'I already have one', 'dos-fsbo-core' ) . '</a></p></div>';
			$html .= '<p data-quiz="dashboard" hidden><a href="' . esc_url( Lifecycle::page_url( 'dashboard' ) ) . '">' . esc_html__( 'Back to My Listings', 'dos-fsbo-core' ) . '</a></p>';
		}

		$html .= '<form class="fsbo-quiz-email" data-quiz="email" novalidate>' . Security::honeypot_field();
		$html .= '<h3>' . esc_html( $quiz['email'] ) . '</h3><p>' . esc_html__( 'We will send your result and the list that matches your answers.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<div data-quiz="email-fields"><p><label for="' . $id . '-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="' . $id . '-email" type="email" name="email" autocomplete="email" maxlength="190"></p>';
		$html .= '<p class="fsbo-check"><label><input type="checkbox" name="tips" value="1"> ' . esc_html__( 'Also send me occasional selling tips. I can unsubscribe at any time.', 'dos-fsbo-core' ) . '</label></p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Email My List', 'dos-fsbo-core' ) . '</button></p></div>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite" data-quiz="status"></p></form>';

		$html .= '<p class="fsbo-quiz-again"><button type="button" class="fsbo-linkbutton" data-quiz="again">' . esc_html__( 'Take the quiz again', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<p class="fsbo-quiz-small">' . esc_html( $quiz['small'] ) . '</p>';
		return $html . '</div></div>';
	}

	/** Group name => heading, in the order shown. Tips from ticked boxes are always in 'list'. */
	private static function group_titles( array $quiz ) {
		return array( 'list' => $quiz['list'] ) + ( isset( $quiz['groups'] ) ? $quiz['groups'] : array() );
	}

	/* ---------- The email ---------- */

	public static function register_routes() {
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/quiz/email',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_email' ),
				// Public by design: no account. The callback checks origin, bots and limits.
				'permission_callback' => '__return_true',
			)
		);
	}

	private static function error( $code, $message, $status ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function sent_answer() {
		return rest_ensure_response( array( 'message' => __( 'Sent. Check your inbox, and your spam folder if it is not there in a few minutes.', 'dos-fsbo-core' ) ) );
	}

	/** POST quiz/email { quiz, email, tips, answers: [choice numbers], boxes: [box numbers with a tip], flag, buyer } */
	public static function route_email( \WP_REST_Request $request ) {
		if ( ! Value::origin_ok( $request ) ) {
			return self::error( 'fsbo_origin', __( 'This request did not come from this site.', 'dos-fsbo-core' ), 403 );
		}
		$p = $request->get_json_params();
		$p = is_array( $p ) ? $p : array();
		if ( isset( $p[ Security::HONEYPOT ] ) && Security::honeypot_tripped( $p[ Security::HONEYPOT ] ) ) {
			return self::sent_answer();
		}
		$email = isset( $p['email'] ) && is_string( $p['email'] ) ? strtolower( trim( $p['email'] ) ) : '';
		if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
			return self::error( 'fsbo_bad_email', __( 'Enter a valid email address.', 'dos-fsbo-core' ), 400 );
		}
		$key     = isset( $p['quiz'] ) && is_string( $p['quiz'] ) ? $p['quiz'] : '';
		$quiz    = self::available()[ $key ] ?? null;
		$answers = $quiz ? self::clean_answers( $quiz, $p['answers'] ?? null ) : null;
		if ( null === $answers ) {
			return self::error( 'fsbo_bad_answers', __( 'Some answers are missing. Take the quiz again and retry.', 'dos-fsbo-core' ), 400 );
		}
		$token = isset( $p['cf-turnstile-response'] ) && is_string( $p['cf-turnstile-response'] ) ? $p['cf-turnstile-response'] : '';
		if ( ! Security::turnstile_ok( $token ) ) {
			return self::error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), 403 );
		}
		if ( ! Security::hit( 'quiz_ip:' . Security::ip_hash(), self::IP_LIMIT, HOUR_IN_SECONDS ) ) {
			return self::error( 'fsbo_rate', __( 'Too many emails from your connection. Please try again in an hour.', 'dos-fsbo-core' ), 429 );
		}
		// Per address too, so nobody can fill someone else's inbox.
		if ( ! Security::hit( 'quiz_to:' . $key . ':' . $email, self::EMAIL_LIMIT, DAY_IN_SECONDS ) || ! Security::hit( 'quiz_to:' . $email, self::EMAIL_TOTAL, DAY_IN_SECONDS ) ) {
			return self::error( 'fsbo_rate', __( 'We already emailed this address today. Check the spam folder, or try again tomorrow.', 'dos-fsbo-core' ), 429 );
		}

		$boxes   = self::clean_boxes( $quiz, $p['boxes'] ?? null );
		$kinds   = array_column( $boxes, 0 );
		$flag    = true === ( $p['flag'] ?? false ) || in_array( 'flag', $kinds, true );
		$outcome = self::score( self::rules( $quiz ), $answers, $flag, in_array( 'cap', $kinds, true ) );
		if ( ! isset( $quiz['results'][ $outcome['result'] ] ) ) {
			return self::error( 'fsbo_bad_answers', __( 'Some answers are missing. Take the quiz again and retry.', 'dos-fsbo-core' ), 400 );
		}
		$buyer   = true === ( $p['buyer'] ?? false );
		$tips    = true === ( $p['tips'] ?? false );
		$row     = self::save( $email, $key, 'score' === $quiz['mode'] ? $answers : array(), $outcome, $buyer, $tips );
		$off     = $row && $tips ? self::off_url( $row ) : '';
		$mail    = self::mail( $quiz, $outcome, $boxes, $buyer, $off );
		if ( ! Mailer::send_html( $email, $mail['subject'], $mail['html'], $mail['text'], '' !== $off ? Competition::off_headers( $off ) : array() ) ) {
			return self::error( 'fsbo_mail', __( 'The email could not be sent. Please try again in a little while.', 'dos-fsbo-core' ), 502 );
		}
		Quiz_Stats::mailed( $key );
		return self::sent_answer();
	}

	/**
	 * The email with their list.
	 *
	 * @param array  $quiz    The quiz.
	 * @param array  $outcome score()'s answer.
	 * @param array  $boxes   clean_boxes()'s answer.
	 * @param bool   $buyer   Whether they already have a buyer.
	 * @param string $off     The link that stops selling tips, '' when they didn't ask for them.
	 * @return array subject, html, text.
	 */
	public static function mail( array $quiz, array $outcome, array $boxes, $buyer, $off ) {
		$links   = self::links();
		$result  = $quiz['results'][ $outcome['result'] ];
		$actions = self::actions( $result, $links );
		$lists   = array();
		foreach ( self::group_titles( $quiz ) as $group => $title ) {
			$items = array();
			if ( 'list' === $group ) {
				foreach ( $boxes as $box ) {
					$items[] = array( $box[2], $box[3] );
				}
			}
			foreach ( $outcome['groups'][ $group ] ?? array() as $item ) {
				$items[] = $quiz['items'][ $item ];
			}
			if ( $items ) {
				$lists[ $title ] = $items;
			}
		}
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$home    = home_url( '/' );
		$mailing = trim( (string) get_option( 'fsbo_mailing_address', '' ) );
		$why     = __( 'You are getting this because this address was entered to receive a quiz result on our site.', 'dos-fsbo-core' );
		/* translators: %s: result title. */
		$subject = sprintf( __( 'Your quiz result: %s', 'dos-fsbo-core' ), $result[0] );
		$stop    = __( 'Stop selling tips', 'dos-fsbo-core' );

		$text = array( $result[0], '', $result[1], '' );
		foreach ( $actions as $action ) {
			$text[] = $action[0] . ': ' . $action[1];
		}
		if ( $buyer && '' !== $links['buyer'] ) {
			$text[] = self::buyer_text() . ': ' . $links['buyer'];
		}
		foreach ( $lists as $title => $items ) {
			array_push( $text, '', $title );
			foreach ( $items as $item ) {
				$text[] = '- ' . $item[0] . '. ' . self::tip_text( $item[1], $links );
			}
		}
		array_push( $text, '', $quiz['small'], '', $why );
		if ( '' !== $off ) {
			$text[] = $stop . ': ' . $off;
		}
		array_push( $text, '', '-- ', $site, $home );
		if ( '' !== $mailing ) {
			$text[] = $mailing;
		}

		$font = 'font-family:Arial,Helvetica,sans-serif;';
		$link = ' style="color:#1f3a5f;"';
		$html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $subject ) . '</title></head><body style="margin:0;padding:0;background:#eef4fa;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eef4fa"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;">'
			. '<tr><td bgcolor="#1f3a5f" style="padding:22px 28px 24px;background:#1f3a5f;' . $font . '"><div style="font-size:13px;line-height:18px;"><a href="' . esc_url( $home ) . '" style="color:#c9d6e6;text-decoration:none;">' . esc_html( $site ) . '</a></div>'
			. '<h1 style="margin:8px 0 0;font-size:24px;line-height:30px;color:#ffffff;">' . esc_html( $result[0] ) . '</h1></td></tr>'
			. '<tr><td style="padding:22px 28px 0;' . $font . 'font-size:16px;line-height:25px;color:#1b2433;">' . esc_html( $result[1] ) . '</td></tr>';
		if ( isset( $actions['button'] ) ) {
			$html .= '<tr><td style="padding:20px 28px 0;"><table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr><td bgcolor="#c2541f" style="background:#c2541f;border-radius:8px;mso-padding-alt:13px 24px;"><a href="' . esc_url( $actions['button'][1] ) . '" style="display:inline-block;padding:13px 24px;' . $font . 'font-size:16px;line-height:20px;font-weight:bold;color:#ffffff;text-decoration:none;">' . esc_html( $actions['button'][0] ) . '</a></td></tr></table></td></tr>';
		}
		if ( isset( $actions['link'] ) ) {
			$html .= '<tr><td style="padding:16px 28px 0;' . $font . 'font-size:15px;line-height:22px;"><a href="' . esc_url( $actions['link'][1] ) . '"' . $link . '>' . esc_html( $actions['link'][0] ) . '</a></td></tr>';
		}
		if ( $buyer && '' !== $links['buyer'] ) {
			$html .= '<tr><td style="padding:16px 28px 0;' . $font . 'font-size:15px;line-height:22px;"><a href="' . esc_url( $links['buyer'] ) . '"' . $link . '>' . esc_html( self::buyer_text() ) . '</a></td></tr>';
		}
		foreach ( $lists as $title => $items ) {
			$html .= '<tr><td style="padding:26px 28px 0;' . $font . '"><h2 style="margin:0;font-size:18px;line-height:24px;color:#1f3a5f;">' . esc_html( $title ) . '</h2></td></tr>';
			foreach ( $items as $item ) {
				$html .= '<tr><td style="padding:12px 28px 0;' . $font . 'font-size:15px;line-height:23px;color:#1b2433;"><b>' . esc_html( $item[0] ) . '.</b> ' . self::tip_html( $item[1], $links, $link ) . '</td></tr>';
			}
		}
		$html .= '<tr><td style="padding:26px 28px 24px;' . $font . 'font-size:12px;line-height:18px;color:#6b7280;">' . esc_html( $quiz['small'] ) . '<br><br>' . esc_html( $why );
		if ( '' !== $off ) {
			$html .= ' <a href="' . esc_url( $off ) . '" style="color:#6b7280;">' . esc_html( $stop ) . '</a>';
		}
		$html .= '<br>' . esc_html( $site ) . ( '' !== $mailing ? ' &middot; ' . nl2br( esc_html( $mailing ) ) : '' ) . '</td></tr></table></td></tr></table></body></html>';

		return array(
			'subject' => $subject,
			'html'    => $html,
			'text'    => implode( "\n", $text ) . "\n",
		);
	}

	/* ---------- Storage: one row per address and quiz, holding its latest result ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_quiz_leads';
	}

	public static function schema( $charset ) {
		return 'CREATE TABLE ' . self::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(190) NOT NULL,
				quiz varchar(20) NOT NULL DEFAULT 'myself',
				result char(1) NOT NULL,
				score tinyint(3) unsigned NOT NULL,
				answers varchar(20) NOT NULL DEFAULT '',
				has_buyer tinyint(1) NOT NULL DEFAULT 0,
				tips tinyint(1) NOT NULL DEFAULT 0,
				tips_at datetime DEFAULT NULL,
				tips_off_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email_quiz (email, quiz)
			) {$charset};";
	}

	/** 0.44.0 kept one row per address. dbDelta adds the new key but never drops the old one. */
	public static function drop_old_key() {
		global $wpdb;
		if ( '9' === (string) get_option( 'fsbo_db_version' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( 'ALTER TABLE ' . self::table() . ' DROP INDEX email' );
		}
	}

	private static function get_row( $email, $key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s AND quiz = %s', $email, $key ) );
	}

	private static function get_by_id( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/** Leaving the tips box empty never takes back an earlier yes; only the link in the email does. */
	private static function save( $email, $key, array $answers, array $outcome, $buyer, $tips ) {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$data = array(
			'result'     => $outcome['result'],
			'score'      => $outcome['score'],
			'answers'    => implode( '', array_map( static function ( $answer ) { return 2 - $answer; }, $answers ) ), // As points.
			'has_buyer'  => $buyer ? 1 : 0,
			'updated_at' => $now,
		);
		if ( $tips ) {
			$data += array( 'tips' => 1, 'tips_at' => $now, 'tips_off_at' => null );
		}
		$row = self::get_row( $email, $key );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $row ) {
			$ok = false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $row->id ) );
		} else {
			$ok = (bool) $wpdb->insert( self::table(), $data + array( 'email' => $email, 'quiz' => $key, 'created_at' => $now ) );
		}
		// phpcs:enable
		if ( ! $ok ) {
			error_log( 'FSBO: a quiz sign-up could not be saved' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return self::get_row( $email, $key );
	}

	/* ---------- The "stop selling tips" link ---------- */

	private static function off_token( $row ) {
		return substr( hash_hmac( 'sha256', 'fsbo-quiz-off|' . (int) $row->id . '|' . $row->email, wp_salt( 'auth' ) ), 0, 32 );
	}

	private static function off_url( $row ) {
		return add_query_arg( array( 'fsbo_quiz' => 'off', 'l' => (int) $row->id, 't' => self::off_token( $row ) ), home_url( '/' ) );
	}

	/** A GET only asks, since mail scanners open links. A POST stops them: the page's button, or a mail app's own. */
	public static function maybe_handle_link() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['fsbo_quiz'] ) || 'off' !== $_GET['fsbo_quiz'] ) {
			return;
		}
		$id    = isset( $_GET['l'] ) && is_scalar( $_GET['l'] ) ? (int) $_GET['l'] : 0;
		$token = isset( $_GET['t'] ) && is_string( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		// phpcs:enable
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'fsbo' );
		header( 'X-Robots-Tag: noindex' );

		$row = $id > 0 ? self::get_by_id( $id ) : null;
		if ( ! $row || ! hash_equals( self::off_token( $row ), $token ) ) {
			if ( ! Security::hit( 'quiz_off_bad:' . Security::ip_hash(), 30, HOUR_IN_SECONDS ) ) {
				Alerts::page( 429, __( 'Too many tries', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please wait a little and try again.', 'dos-fsbo-core' ) . '</p>' );
			}
			Alerts::page( 403, __( 'Link not valid', 'dos-fsbo-core' ), '<p>' . esc_html__( "This link isn't valid.", 'dos-fsbo-core' ) . '</p>' );
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			global $wpdb;
			// The person, not one quiz: every row for this address.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$done = $wpdb->update( self::table(), array( 'tips' => 0, 'tips_off_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'email' => $row->email ) );
			if ( false === $done ) {
				Alerts::page( 500, __( 'Something went wrong', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please try again in a little while.', 'dos-fsbo-core' ) . '</p>' );
			}
			Alerts::page( 200, __( "You're unsubscribed", 'dos-fsbo-core' ), '<p>' . esc_html__( "We won't send you selling tips.", 'dos-fsbo-core' ) . '</p>' );
		}
		Alerts::page(
			200,
			__( 'Stop selling tips?', 'dos-fsbo-core' ),
			'<form method="post" action="' . esc_url( self::off_url( $row ) ) . '"><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Unsubscribe', 'dos-fsbo-core' ) . '</button></form>'
		);
	}

	/* ---------- Privacy ---------- */

	public static function register_exporter( $exporters ) {
		$exporters['fsbo-quiz'] = array(
			'exporter_friendly_name' => __( 'Seller quiz result', 'dos-fsbo-core' ),
			'callback'               => array( __CLASS__, 'export_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['fsbo-quiz'] = array(
			'eraser_friendly_name' => __( 'Seller quiz result', 'dos-fsbo-core' ),
			'callback'             => array( __CLASS__, 'erase_data' ),
		);
		return $erasers;
	}

	public static function export_data( $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s ORDER BY id', strtolower( (string) $email ) ) );
		$all  = Quiz_Library::all();
		$data = array();
		foreach ( $rows as $row ) {
			$quiz   = $all[ $row->quiz ] ?? null;
			$fields = array(
				array( 'name' => __( 'Email', 'dos-fsbo-core' ), 'value' => $row->email ),
				array( 'name' => __( 'Quiz', 'dos-fsbo-core' ), 'value' => $quiz ? $quiz['title'] : $row->quiz ),
				array( 'name' => __( 'Result', 'dos-fsbo-core' ), 'value' => $quiz['results'][ $row->result ][0] ?? $row->result ),
				array( 'name' => __( 'Already has a buyer', 'dos-fsbo-core' ), 'value' => $row->has_buyer ? __( 'Yes', 'dos-fsbo-core' ) : __( 'No', 'dos-fsbo-core' ) ),
				array( 'name' => __( 'Selling tips', 'dos-fsbo-core' ), 'value' => $row->tips ? __( 'Yes', 'dos-fsbo-core' ) : __( 'No', 'dos-fsbo-core' ) ),
				array( 'name' => __( 'Last taken', 'dos-fsbo-core' ), 'value' => $row->updated_at ),
			);
			if ( '' !== $row->answers && $quiz ) {
				$fields[] = array( 'name' => __( 'Score', 'dos-fsbo-core' ), 'value' => (int) $row->score . '/' . 2 * strlen( $row->answers ) );
				foreach ( str_split( $row->answers ) as $i => $points ) {
					if ( isset( $quiz['questions'][ $i + 1 ][1][ 2 - (int) $points ] ) ) {
						$fields[] = array( 'name' => $quiz['questions'][ $i + 1 ][0], 'value' => $quiz['questions'][ $i + 1 ][1][ 2 - (int) $points ] );
					}
				}
			}
			$data[] = array( 'group_id' => 'fsbo-quiz', 'group_label' => __( 'Seller quiz result', 'dos-fsbo-core' ), 'item_id' => 'fsbo-quiz-' . (int) $row->id, 'data' => $fields );
		}
		return array( 'data' => $data, 'done' => true );
	}

	public static function erase_data( $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$removed = (bool) $wpdb->delete( self::table(), array( 'email' => strtolower( (string) $email ) ) );
		return array( 'items_removed' => $removed, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/* ---------- Admin: Listings, Quiz leads ---------- */

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Data_Model::POST_TYPE,
			__( 'Quiz leads', 'dos-fsbo-core' ),
			__( 'Quiz leads', 'dos-fsbo-core' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_admin' )
		);
	}

	public static function render_admin() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY updated_at DESC LIMIT 200' );
		$quizzes = Quiz_Library::all();
		echo '<div class="wrap"><h1>' . esc_html__( 'Quiz leads', 'dos-fsbo-core' ) . '</h1>';
		echo '<p>' . esc_html__( 'People who asked for their quiz result by email, newest first (up to 200). Only those with a Yes under Selling tips agreed to hear from you again.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Email', 'dos-fsbo-core' ), __( 'Quiz', 'dos-fsbo-core' ), __( 'Result', 'dos-fsbo-core' ), __( 'Score', 'dos-fsbo-core' ), __( 'Needs help with', 'dos-fsbo-core' ), __( 'Has a buyer', 'dos-fsbo-core' ), __( 'Selling tips', 'dos-fsbo-core' ), __( 'Last taken', 'dos-fsbo-core' ), '' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$weak = array();
			$quiz = $quizzes[ $row->quiz ] ?? null;
			foreach ( '' !== $row->answers ? str_split( $row->answers ) : array() as $i => $points ) {
				if ( '0' === $points && isset( $quiz['items'][ $i + 1 ] ) ) {
					$weak[] = $quiz['items'][ $i + 1 ][0];
				}
			}
			$score = '' !== $row->answers ? (int) $row->score . '/' . 2 * strlen( $row->answers ) : '';
			$yes = __( 'Yes', 'dos-fsbo-core' );
			$no  = __( 'No', 'dos-fsbo-core' );
			echo '<tr><td>' . esc_html( $row->email ) . '</td><td>' . esc_html( $quiz ? $quiz['title'] : $row->quiz ) . '</td><td>' . esc_html( $quiz['results'][ $row->result ][0] ?? $row->result ) . '</td><td>' . esc_html( $score ) . '</td><td>' . esc_html( implode( ', ', $weak ) ) . '</td><td>' . esc_html( $row->has_buyer ? $yes : $no ) . '</td><td>' . esc_html( $row->tips ? $yes : $no ) . '</td><td>' . esc_html( get_date_from_gmt( $row->updated_at, 'Y-m-d H:i' ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_quiz_delete"><input type="hidden" name="id" value="' . (int) $row->id . '">' . wp_nonce_field( 'fsbo_quiz_delete_' . (int) $row->id, '_wpnonce', true, false ) . '<button type="submit" class="button-link-delete">' . esc_html__( 'Delete', 'dos-fsbo-core' ) . '</button></form></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'Nobody yet.', 'dos-fsbo-core' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function handle_delete() {
		global $wpdb;
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'fsbo_quiz_delete_' . $id ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . Data_Model::POST_TYPE . '&page=' . self::PAGE_SLUG ) );
		exit;
	}
}
