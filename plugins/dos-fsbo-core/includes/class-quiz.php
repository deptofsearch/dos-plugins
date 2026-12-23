<?php
/**
 * The "Can I do this myself?" quiz for sellers: [fsbo_seller_quiz] and POST fsbo/v1/quiz/email.
 *
 * The result shows in the browser as soon as the last question is answered; nothing is sent or stored for it.
 * Only when the visitor asks for the list by email does anything reach the site: the email address, the ten
 * scored answers, whether they already have a buyer and whether the result is "talk to an attorney". Which
 * of the legal situations they ticked is never sent, because the list doesn't need it.
 *
 * The scoring is written twice, here for the email and in assets/quiz.js for the page; tests/test-fsbo-quiz.php
 * runs both on the same answers. All the wording lives here. Nothing names a market: guide pages are found by
 * their usual address or set under Settings.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Quiz {

	const LINKS_OPTION = 'fsbo_quiz_links';
	const PAGE_SLUG    = 'fsbo-quiz-leads';
	const SCORED       = 10;
	const EMAIL_LIMIT  = 3;
	const IP_LIMIT     = 8;

	/** Where each guide usually lives. A link set under Settings wins; without either, the words show unlinked. */
	const DEFAULT_PATHS = array(
		'price'     => 'seller-resources/price-your-home',
		'paperwork' => '',
		'resources' => 'seller-resources',
		'attorney'  => 'seller-resources/agent-or-attorney',
		'options'   => 'seller-resources/agent-or-attorney',
		'buyer'     => '',
	);

	/** Copies on one page need their own field ids. */
	private static $count = 0;

	public static function hooks() {
		add_shortcode( 'fsbo_seller_quiz', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ), 0 );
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

	/* ---------- Wording ---------- */

	/** The ten scored questions. Answers are worth 2, 1 and 0 points, in this order. */
	public static function questions() {
		return array(
			1  => array( __( 'How much time can you give the sale each week?', 'dos-fsbo-core' ), array( __( 'Several hours, most weeks', 'dos-fsbo-core' ), __( 'A few hours, with some busy weeks', 'dos-fsbo-core' ), __( 'Very little', 'dos-fsbo-core' ) ) ),
			2  => array( __( 'How did you arrive at your price?', 'dos-fsbo-core' ), array( __( 'I compared recent sold homes like mine', 'dos-fsbo-core' ), __( 'I have an online estimate', 'dos-fsbo-core' ), __( 'I have not worked it out', 'dos-fsbo-core' ) ) ),
			3  => array( __( 'Can you show the home on short notice?', 'dos-fsbo-core' ), array( __( 'Yes, most evenings and weekends', 'dos-fsbo-core' ), __( 'Only at set times', 'dos-fsbo-core' ), __( 'Rarely', 'dos-fsbo-core' ) ) ),
			4  => array( __( 'A buyer offers far less than you want. What do you do?', 'dos-fsbo-core' ), array( __( 'Stay calm and counter', 'dos-fsbo-core' ), __( 'Need a day and some advice', 'dos-fsbo-core' ), __( 'Dread it or take it personally', 'dos-fsbo-core' ) ) ),
			5  => array( __( 'How are you with forms and deadlines?', 'dos-fsbo-core' ), array( __( 'I read everything and track dates', 'dos-fsbo-core' ), __( 'Fine with a checklist', 'dos-fsbo-core' ), __( 'I put them off', 'dos-fsbo-core' ) ) ),
			6  => array( __( 'Is the home ready to be seen?', 'dos-fsbo-core' ), array( __( 'Clean, decluttered, small repairs done', 'dos-fsbo-core' ), __( 'Close, a few weekends left', 'dos-fsbo-core' ), __( 'It needs a lot of work', 'dos-fsbo-core' ) ) ),
			7  => array( __( 'Do you have good photos?', 'dos-fsbo-core' ), array( __( 'Yes, bright and recent, every room', 'dos-fsbo-core' ), __( 'I can take them this week', 'dos-fsbo-core' ), __( 'No, and I am not sure how', 'dos-fsbo-core' ) ) ),
			8  => array( __( 'When do you need to be sold?', 'dos-fsbo-core' ), array( __( 'My dates are flexible', 'dos-fsbo-core' ), __( 'Within about three to six months', 'dos-fsbo-core' ), __( 'As soon as possible', 'dos-fsbo-core' ) ) ),
			9  => array( __( 'Do you know what you would keep after closing?', 'dos-fsbo-core' ), array( __( 'Yes, I have run the numbers', 'dos-fsbo-core' ), __( 'Roughly', 'dos-fsbo-core' ), __( 'No', 'dos-fsbo-core' ) ) ),
			10 => array( __( 'Who will review the contract before you sign?', 'dos-fsbo-core' ), array( __( 'I have an attorney or agent lined up', 'dos-fsbo-core' ), __( 'I know I need one', 'dos-fsbo-core' ), __( 'I planned to do it alone', 'dos-fsbo-core' ) ) ),
		);
	}

	/** Question 11: what kind of box each is => its label. */
	private static function situations() {
		return array(
			array( 'legal', __( 'The home was inherited, or is in a trust or probate', 'dos-fsbo-core' ) ),
			array( 'legal', __( 'The sale is part of a divorce or separation', 'dos-fsbo-core' ) ),
			array( 'legal', __( 'A tenant lives there', 'dos-fsbo-core' ) ),
			array( 'legal', __( 'There is a lien, a missed mortgage payment or a notice of default', 'dos-fsbo-core' ) ),
			array( 'legal', __( 'Another owner has not agreed to sell', 'dos-fsbo-core' ) ),
			array( 'buyer', __( 'I already have a buyer', 'dos-fsbo-core' ) ),
			array( 'none', __( 'None of these', 'dos-fsbo-core' ) ),
		);
	}

	/** Result letter => title and text. */
	public static function results() {
		return array(
			'a' => array( __( 'You Are Ready to Start', 'dos-fsbo-core' ), __( 'You have the time, the numbers and the patience for this. Your next job is a listing that answers buyers\' questions before they ask. Have your disclosures started and your contract reviewer chosen before the first offer comes in.', 'dos-fsbo-core' ) ),
			'b' => array( __( 'You Can Do This With Some Help', 'dos-fsbo-core' ), __( 'You can handle most of this sale yourself. The tips below show the parts to plan for or hand off. You can hire help for one task, such as a contract review, and keep the rest.', 'dos-fsbo-core' ) ),
			'c' => array( __( 'Get Set Up Before You List', 'dos-fsbo-core' ), __( 'Listing today would put you under pressure. A few weeks of preparation will help more than an early start. Work through the tips below, then take the quiz again. If your time is short and will stay short, compare what a full service agent would take off your plate.', 'dos-fsbo-core' ) ),
			'd' => array( __( 'Talk to an Attorney First', 'dos-fsbo-core' ), __( 'Your answers point to something that can affect who may sign, when you can sell or what you must tell a buyer. You may still be able to sell on your own. Get legal advice before you list or sign anything.', 'dos-fsbo-core' ) ),
		);
	}

	/** Question number => heading and text. {name} is a link from link_labels(). */
	public static function tips() {
		return array(
			1  => array( __( 'Time', 'dos-fsbo-core' ), __( 'Line up one person who can cover calls and showings when you cannot.', 'dos-fsbo-core' ) ),
			2  => array( __( 'Price', 'dos-fsbo-core' ), __( 'Start with {price} and the {value}. Both are starting points, not appraisals.', 'dos-fsbo-core' ) ),
			3  => array( __( 'Showings', 'dos-fsbo-core' ), __( 'Pick two fixed windows a week and put them in your listing.', 'dos-fsbo-core' ) ),
			4  => array( __( 'Negotiating', 'dos-fsbo-core' ), __( 'Write down your lowest price and your repair limit now, while nobody is waiting for an answer.', 'dos-fsbo-core' ) ),
			5  => array( __( 'Paperwork', 'dos-fsbo-core' ), __( 'Work from the {paperwork} and put each deadline on your calendar the day you learn it.', 'dos-fsbo-core' ) ),
			6  => array( __( 'Condition', 'dos-fsbo-core' ), __( 'Fix what is broken and clean what is dirty before you think about upgrades.', 'dos-fsbo-core' ) ),
			7  => array( __( 'Photos', 'dos-fsbo-core' ), __( 'Shoot in daylight with the lights on and the counters clear, or price a photographer.', 'dos-fsbo-core' ) ),
			8  => array( __( 'Speed', 'dos-fsbo-core' ), __( 'A tight deadline weakens your position. Get your price, photos and disclosures done before you list.', 'dos-fsbo-core' ) ),
			9  => array( __( 'Net proceeds', 'dos-fsbo-core' ), __( 'Run your price through the calculator on {resources}.', 'dos-fsbo-core' ) ),
			10 => array( __( 'Contract review', 'dos-fsbo-core' ), __( 'Choose your reviewer before you list. {attorney} explains how to find one.', 'dos-fsbo-core' ) ),
		);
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

	private static function small_print() {
		return __( 'This quiz is general information. It is not legal, tax or real estate advice, and it does not predict whether or when your home will sell.', 'dos-fsbo-core' );
	}

	private static function buyer_text() {
		return __( 'Already have a buyer? Here is what to do next', 'dos-fsbo-core' );
	}

	/** The words above the quiz on the page this plugin creates. The page can be edited freely afterward. */
	public static function page_content() {
		$state = Fields::service_area()['state'];
		$legal = isset( Dashboard::STATE_NAMES[ $state ] )
			/* translators: %s: state name. */
			? sprintf( __( 'Selling your own home is legal in %s, and plenty of owners do it well.', 'dos-fsbo-core' ), Dashboard::STATE_NAMES[ $state ] )
			: __( 'Selling your own home is legal, and plenty of owners do it well.', 'dos-fsbo-core' );
		return '<p>' . $legal . ' ' . __( 'It also takes time, some paperwork and a few firm conversations. Answer 11 quick questions to see which parts you are ready for and which parts need a plan. It takes about two minutes, and you see your result right away.', 'dos-fsbo-core' ) . "</p>\n\n[fsbo_seller_quiz]";
	}

	/* ---------- Links ---------- */

	/** @return array Link name => URL, '' for a page that doesn't exist or isn't published. */
	public static function links() {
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

	/**
	 * What to press under a result: the button, then the quiet text link. An entry without a page is left out.
	 *
	 * @return array[] array( label, URL ).
	 */
	private static function actions( $result, array $links ) {
		$list    = array( __( 'Create Your Free Listing', 'dos-fsbo-core' ), $links['account'] );
		$compare = array( __( 'Compare your options for help', 'dos-fsbo-core' ), $links['options'] );
		$all     = array(
			'a' => array( 'button' => $list ),
			'b' => array( 'button' => $list, 'link' => $compare ),
			// Its button opens the email form, so it exists on the page only.
			'c' => array( 'link' => $compare ),
			'd' => array( 'button' => array( __( 'How to Find an Attorney', 'dos-fsbo-core' ), $links['attorney'] ) ),
		);
		return array_filter(
			$all[ $result ],
			static function ( $action ) {
				return '' !== $action[1];
			}
		);
	}

	/* ---------- Scoring (the same rules as assets/quiz.js) ---------- */

	/**
	 * @param int[] $points Question number (1 to 10) => 0, 1 or 2.
	 * @param bool  $legal  Whether any of the five legal situations applies.
	 * @return array score, result (a to d), tips (question numbers).
	 */
	public static function score( array $points, $legal ) {
		$score  = array_sum( $points );
		$result = $legal ? 'd' : ( $score >= 15 ? 'a' : ( $score >= 8 ? 'b' : 'c' ) );
		$tips   = array_keys( $points, 0, true );
		if ( ! $tips && 'b' === $result ) {
			// This result points at "the tips below", so with no 0-point answer it shows the 1-point ones.
			$tips = array_keys( $points, 1, true );
		}
		return array(
			'score'  => $score,
			'result' => $result,
			'tips'   => $tips,
		);
	}

	/** The ten answers as sent, or null when one is missing or isn't 0, 1 or 2. */
	private static function clean_points( $raw ) {
		if ( ! is_array( $raw ) || count( $raw ) !== self::SCORED ) {
			return null;
		}
		$out = array();
		foreach ( array_values( $raw ) as $i => $value ) {
			if ( ! in_array( $value, array( 0, 1, 2 ), true ) ) {
				return null;
			}
			$out[ $i + 1 ] = $value;
		}
		return $out;
	}

	/* ---------- The page ---------- */

	public static function render() {
		wp_enqueue_style( 'fsbo-quiz' );
		wp_enqueue_script( 'fsbo-quiz' );
		$id = 'fsbo-quiz-' . ( ++self::$count );
		if ( 1 === self::$count ) {
			$config = array( 'url' => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/quiz/email' ) ) );
			wp_add_inline_script( 'fsbo-quiz', 'window.fsboQuiz = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
		}
		$links = self::links();
		$total = self::SCORED + 1;

		$html  = '<div class="fsbo-quiz" id="' . $id . '" data-fsbo-quiz>';
		$html .= '<noscript><p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Turn on JavaScript to take the quiz.', 'dos-fsbo-core' ) . '</p></noscript>';

		$html .= '<form class="fsbo-quiz-form" data-quiz="form" novalidate hidden>';
		$html .= '<div class="fsbo-quiz-progress"><span data-quiz="count"></span><progress max="' . $total . '" value="1" aria-hidden="true" data-quiz="bar"></progress></div>';
		foreach ( self::questions() as $n => $question ) {
			$html .= '<fieldset data-quiz="step" hidden><legend tabindex="-1">' . esc_html( $question[0] ) . '</legend>';
			foreach ( $question[1] as $i => $answer ) {
				$html .= '<label class="fsbo-quiz-choice"><input type="radio" name="' . $id . '-q' . $n . '" value="' . ( 2 - $i ) . '"><span>' . esc_html( $answer ) . '</span></label>';
			}
			$html .= '</fieldset>';
		}
		$html .= '<fieldset data-quiz="step" hidden><legend tabindex="-1">' . esc_html__( 'Do any of these apply? Check all that fit.', 'dos-fsbo-core' ) . '</legend>';
		foreach ( self::situations() as $box ) {
			$html .= '<label class="fsbo-quiz-choice"><input type="checkbox" value="' . $box[0] . '"><span>' . esc_html( $box[1] ) . '</span></label>';
		}
		$html .= '</fieldset>';
		$html .= '<p class="fsbo-quiz-error" role="alert" data-quiz="error"></p>';
		$html .= '<div class="fsbo-quiz-nav"><button type="button" class="fsbo-button fsbo-button-secondary" data-quiz="back">' . esc_html__( 'Back', 'dos-fsbo-core' ) . '</button>';
		$html .= '<button type="submit" class="fsbo-button fsbo-button-primary" data-quiz="next" data-last="' . esc_attr__( 'See My Result', 'dos-fsbo-core' ) . '">' . esc_html__( 'Next', 'dos-fsbo-core' ) . '</button></div></form>';

		$html .= '<div class="fsbo-quiz-result" data-quiz="result" hidden>';
		foreach ( self::results() as $key => $result ) {
			$html   .= '<section data-result="' . $key . '" hidden><p class="fsbo-quiz-kicker">' . esc_html__( 'Your result', 'dos-fsbo-core' ) . '</p><h2 tabindex="-1">' . esc_html( $result[0] ) . '</h2><p>' . esc_html( $result[1] ) . '</p>';
			$actions = self::actions( $key, $links );
			$html   .= '<p class="fsbo-quiz-actions">';
			if ( 'c' === $key ) {
				$html .= '<button type="button" class="fsbo-button fsbo-button-primary" data-quiz="to-email">' . esc_html__( 'Email Me My Prep List', 'dos-fsbo-core' ) . '</button>';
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
		$html .= '<div class="fsbo-quiz-tips" data-quiz="tips" hidden><h3>' . esc_html__( 'Your prep list', 'dos-fsbo-core' ) . '</h3><ul>';
		foreach ( self::tips() as $n => $tip ) {
			$html .= '<li data-tip="' . (int) $n . '" hidden><strong>' . esc_html( $tip[0] ) . '.</strong> ' . self::tip_html( $tip[1], $links ) . '</li>';
		}
		$html .= '</ul></div>';

		$html .= '<form class="fsbo-quiz-email" data-quiz="email" novalidate>' . Security::honeypot_field();
		$html .= '<h3>' . esc_html__( 'Want your prep list by email?', 'dos-fsbo-core' ) . '</h3><p>' . esc_html__( 'We will send your result and the tips that match your answers.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<div data-quiz="email-fields"><p><label for="' . $id . '-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="' . $id . '-email" type="email" name="email" autocomplete="email" maxlength="190"></p>';
		$html .= '<p class="fsbo-check"><label><input type="checkbox" name="tips" value="1"> ' . esc_html__( 'Also send me occasional selling tips. I can unsubscribe at any time.', 'dos-fsbo-core' ) . '</label></p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Email My List', 'dos-fsbo-core' ) . '</button></p></div>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite" data-quiz="status"></p></form>';

		$html .= '<p class="fsbo-quiz-again"><button type="button" class="fsbo-linkbutton" data-quiz="again">' . esc_html__( 'Take the quiz again', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<p class="fsbo-quiz-small">' . esc_html( self::small_print() ) . '</p>';
		return $html . '</div></div>';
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

	/** POST quiz/email { email, tips, answers: [ten of 0|1|2], legal, buyer } */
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
		$points = self::clean_points( $p['answers'] ?? null );
		if ( null === $points ) {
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
		if ( ! Security::hit( 'quiz_to:' . $email, self::EMAIL_LIMIT, DAY_IN_SECONDS ) ) {
			return self::error( 'fsbo_rate', __( 'We already sent this address its list today. Check the spam folder, or try again tomorrow.', 'dos-fsbo-core' ), 429 );
		}

		$outcome = self::score( $points, true === ( $p['legal'] ?? false ) );
		$buyer   = true === ( $p['buyer'] ?? false );
		$tips    = true === ( $p['tips'] ?? false );
		$row     = self::save( $email, $points, $outcome, $buyer, $tips );
		$off     = $row && $tips ? self::off_url( $row ) : '';
		$mail    = self::mail( $outcome, $buyer, $off );
		if ( ! Mailer::send_html( $email, $mail['subject'], $mail['html'], $mail['text'], '' !== $off ? Competition::off_headers( $off ) : array() ) ) {
			return self::error( 'fsbo_mail', __( 'The email could not be sent. Please try again in a little while.', 'dos-fsbo-core' ), 502 );
		}
		return self::sent_answer();
	}

	/**
	 * The prep list email.
	 *
	 * @param array  $outcome score()'s answer.
	 * @param bool   $buyer   Whether they already have a buyer.
	 * @param string $off     The link that stops selling tips, '' when they didn't ask for them.
	 * @return array subject, html, text.
	 */
	public static function mail( array $outcome, $buyer, $off ) {
		$links   = self::links();
		$result  = self::results()[ $outcome['result'] ];
		$actions = self::actions( $outcome['result'], $links );
		$all     = self::tips();
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$home    = home_url( '/' );
		$mailing = trim( (string) get_option( 'fsbo_mailing_address', '' ) );
		$why     = __( 'You are getting this because this address was entered to receive a quiz result on our site.', 'dos-fsbo-core' );
		/* translators: %s: result title. */
		$subject = sprintf( __( 'Your quiz result: %s', 'dos-fsbo-core' ), $result[0] );
		$list    = __( 'Your prep list', 'dos-fsbo-core' );
		$stop    = __( 'Stop selling tips', 'dos-fsbo-core' );

		$text = array( $result[0], '', $result[1], '' );
		foreach ( $actions as $action ) {
			$text[] = $action[0] . ': ' . $action[1];
		}
		if ( $buyer && '' !== $links['buyer'] ) {
			$text[] = self::buyer_text() . ': ' . $links['buyer'];
		}
		if ( $outcome['tips'] ) {
			array_push( $text, '', $list );
			foreach ( $outcome['tips'] as $n ) {
				$text[] = '- ' . $all[ $n ][0] . '. ' . self::tip_text( $all[ $n ][1], $links );
			}
		}
		array_push( $text, '', self::small_print(), '', $why );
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
		if ( $outcome['tips'] ) {
			$html .= '<tr><td style="padding:26px 28px 0;' . $font . '"><h2 style="margin:0;font-size:18px;line-height:24px;color:#1f3a5f;">' . esc_html( $list ) . '</h2></td></tr>';
			foreach ( $outcome['tips'] as $n ) {
				$html .= '<tr><td style="padding:12px 28px 0;' . $font . 'font-size:15px;line-height:23px;color:#1b2433;"><b>' . esc_html( $all[ $n ][0] ) . '.</b> ' . self::tip_html( $all[ $n ][1], $links, $link ) . '</td></tr>';
			}
		}
		$html .= '<tr><td style="padding:26px 28px 24px;' . $font . 'font-size:12px;line-height:18px;color:#6b7280;">' . esc_html( self::small_print() ) . '<br><br>' . esc_html( $why );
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

	/* ---------- Storage: one row per address, holding its latest result ---------- */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_quiz_leads';
	}

	public static function schema( $charset ) {
		return 'CREATE TABLE ' . self::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(190) NOT NULL,
				result char(1) NOT NULL,
				score tinyint(3) unsigned NOT NULL,
				answers char(10) NOT NULL,
				has_buyer tinyint(1) NOT NULL DEFAULT 0,
				tips tinyint(1) NOT NULL DEFAULT 0,
				tips_at datetime DEFAULT NULL,
				tips_off_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email (email)
			) {$charset};";
	}

	private static function get_by( $column, $value ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ' . ( 'id' === $column ? 'id = %d' : 'email = %s' ), $value ) );
	}

	/** Leaving the tips box empty never takes back an earlier yes; only the link in the email does. */
	private static function save( $email, array $points, array $outcome, $buyer, $tips ) {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$data = array(
			'result'     => $outcome['result'],
			'score'      => $outcome['score'],
			'answers'    => implode( '', $points ),
			'has_buyer'  => $buyer ? 1 : 0,
			'updated_at' => $now,
		);
		if ( $tips ) {
			$data += array( 'tips' => 1, 'tips_at' => $now, 'tips_off_at' => null );
		}
		$row = self::get_by( 'email', $email );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $row ) {
			$ok = false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $row->id ) );
		} else {
			$ok = (bool) $wpdb->insert( self::table(), $data + array( 'email' => $email, 'created_at' => $now ) );
		}
		// phpcs:enable
		if ( ! $ok ) {
			error_log( 'FSBO: a quiz sign-up could not be saved' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return self::get_by( 'email', $email );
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

		$row = $id > 0 ? self::get_by( 'id', $id ) : null;
		if ( ! $row || ! hash_equals( self::off_token( $row ), $token ) ) {
			if ( ! Security::hit( 'quiz_off_bad:' . Security::ip_hash(), 30, HOUR_IN_SECONDS ) ) {
				Alerts::page( 429, __( 'Too many tries', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please wait a little and try again.', 'dos-fsbo-core' ) . '</p>' );
			}
			Alerts::page( 403, __( 'Link not valid', 'dos-fsbo-core' ), '<p>' . esc_html__( "This link isn't valid.", 'dos-fsbo-core' ) . '</p>' );
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$done = $wpdb->update( self::table(), array( 'tips' => 0, 'tips_off_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => (int) $row->id ) );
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
		$row  = self::get_by( 'email', strtolower( (string) $email ) );
		$data = array();
		if ( $row ) {
			$fields = array(
				array( 'name' => __( 'Email', 'dos-fsbo-core' ), 'value' => $row->email ),
				array( 'name' => __( 'Result', 'dos-fsbo-core' ), 'value' => self::results()[ $row->result ][0] ),
				array( 'name' => __( 'Score', 'dos-fsbo-core' ), 'value' => (int) $row->score . '/20' ),
				array( 'name' => __( 'Already has a buyer', 'dos-fsbo-core' ), 'value' => $row->has_buyer ? __( 'Yes', 'dos-fsbo-core' ) : __( 'No', 'dos-fsbo-core' ) ),
				array( 'name' => __( 'Selling tips', 'dos-fsbo-core' ), 'value' => $row->tips ? __( 'Yes', 'dos-fsbo-core' ) : __( 'No', 'dos-fsbo-core' ) ),
				array( 'name' => __( 'Last taken', 'dos-fsbo-core' ), 'value' => $row->updated_at ),
			);
			foreach ( self::questions() as $n => $question ) {
				$fields[] = array( 'name' => $question[0], 'value' => $question[1][ 2 - (int) $row->answers[ $n - 1 ] ] );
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
		$results = self::results();
		$tips    = self::tips();
		echo '<div class="wrap"><h1>' . esc_html__( 'Quiz leads', 'dos-fsbo-core' ) . '</h1>';
		echo '<p>' . esc_html__( 'People who asked for their quiz result by email, newest first (up to 200). Only those with a Yes under Selling tips agreed to hear from you again.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Email', 'dos-fsbo-core' ), __( 'Result', 'dos-fsbo-core' ), __( 'Score', 'dos-fsbo-core' ), __( 'Needs help with', 'dos-fsbo-core' ), __( 'Has a buyer', 'dos-fsbo-core' ), __( 'Selling tips', 'dos-fsbo-core' ), __( 'Last taken', 'dos-fsbo-core' ), '' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$weak = array();
			foreach ( $tips as $n => $tip ) {
				if ( '0' === substr( $row->answers, $n - 1, 1 ) ) {
					$weak[] = $tip[0];
				}
			}
			$yes = __( 'Yes', 'dos-fsbo-core' );
			$no  = __( 'No', 'dos-fsbo-core' );
			echo '<tr><td>' . esc_html( $row->email ) . '</td><td>' . esc_html( $results[ $row->result ][0] ) . '</td><td>' . (int) $row->score . '/20</td><td>' . esc_html( implode( ', ', $weak ) ) . '</td><td>' . esc_html( $row->has_buyer ? $yes : $no ) . '</td><td>' . esc_html( $row->tips ? $yes : $no ) . '</td><td>' . esc_html( get_date_from_gmt( $row->updated_at, 'Y-m-d H:i' ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_quiz_delete"><input type="hidden" name="id" value="' . (int) $row->id . '">' . wp_nonce_field( 'fsbo_quiz_delete_' . (int) $row->id, '_wpnonce', true, false ) . '<button type="submit" class="button-link-delete">' . esc_html__( 'Delete', 'dos-fsbo-core' ) . '</button></form></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nobody yet.', 'dos-fsbo-core' ) . '</td></tr>';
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
