<?php
/**
 * [fsbo_dashboard]: the seller's listings, edit form, photo manager and inbox.
 * The page itself is a mount point; assets/dashboard.js builds the interface
 * against the fsbo/v1 routes.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	/** The Real estate news page's sections, widest first. A post's fsbo_news_scope picks one; untagged posts count as county. */
	const NEWS_SCOPES = array( 'national', 'state', 'county', 'city' );

	const NEWS_PER_SCOPE = 5;

	/** The cities a seller picked for the news page (a list of city names). No row: they never picked, so their listings' cities apply. */
	const NEWS_CITIES_META = '_fsbo_news_cities';

	const MAX_NEWS_CITIES = 10;

	const STATE_NAMES = array(
		'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado',
		'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia',
		'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
		'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts',
		'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana',
		'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico',
		'NY' => 'New York', 'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
		'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
		'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
		'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
	);

	public static function hooks() {
		add_shortcode( 'fsbo_dashboard', array( __CLASS__, 'render' ) );
		// Registered on init, not wp_enqueue_scripts: block themes render the content before that hook fires.
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
	}

	public static function render() {
		wp_enqueue_style( 'fsbo-fonts' );
		wp_enqueue_style( 'fsbo-listings' );

		if ( ! is_user_logged_in() ) {
			return '<div class="fsbo-box">' . Accounts::notice_html() . '<p>' . sprintf(
				/* translators: %s: link to the account page. */
				esc_html__( 'Please %s to manage your listings.', 'dos-fsbo-core' ),
				'<a href="' . esc_url( add_query_arg( array( 'fsbo_tab' => 'login' ) + Accounts::agent_args( wp_unslash( $_GET ) ), Lifecycle::page_url( 'account' ) ) ) . '">' . esc_html__( 'log in', 'dos-fsbo-core' ) . '</a>'
			) . ' ' . sprintf(
				/* translators: %s: link to the account page. */
				esc_html__( 'New here? %s.', 'dos-fsbo-core' ),
				'<a href="' . esc_url( Lifecycle::page_url( 'account' ) ) . '">' . esc_html__( 'Create a free seller account', 'dos-fsbo-core' ) . '</a>'
			) . '</p></div>' . Quiz::teaser_html();
		}
		if ( ! current_user_can( 'edit_fsbo_listings' ) ) {
			return '<div class="fsbo-box"><p>' . esc_html__( 'This account cannot manage listings.', 'dos-fsbo-core' ) . '</p></div>';
		}

		wp_enqueue_script( 'fsbo-proceeds' );
		// Google address suggestions on the listing's street box, when City Search has a browser key.
		if ( function_exists( 'dos_city_search_enqueue_address' ) ) {
			dos_city_search_enqueue_address();
		}
		wp_enqueue_script( 'fsbo-dashboard' );
		wp_add_inline_script( 'fsbo-dashboard', 'window.fsboDashboard = ' . wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );

		return Accounts::notice_html()
			. '<div id="fsbo-dashboard" class="fsbo-dashboard"><noscript><p>' . esc_html__( 'The dashboard needs JavaScript. Please turn it on and reload.', 'dos-fsbo-core' ) . '</p></noscript></div>'
			. self::disclaimer_html();
	}

	/** The calm note under every dashboard view. Server-rendered so it shows in the builder and without JS. */
	private static function disclaimer_html() {
		$html = '<aside class="fsbo-dash-disclaimer" role="note">'
			. '<p><strong>' . esc_html__( 'Get professional advice before you sign.', 'dos-fsbo-core' ) . '</strong> '
			. esc_html__( 'Selling a home involves contracts, disclosures, taxes and deadlines with real legal and financial consequences. The guides, calculators, market data and news on this site are general information, not legal, tax or real estate advice, and they may not fit your situation or reflect the latest rules. Before you accept an offer or sign a counteroffer, disclosure or any other document, we strongly recommend having it reviewed by a licensed real estate agent or a real estate attorney.', 'dos-fsbo-core' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %s: the site name. */
				esc_html__( '%s is not a real estate brokerage, does not represent buyers or sellers, and is not a party to your sale.', 'dos-fsbo-core' ),
				esc_html( get_bloginfo( 'name' ) )
			) . '</p>'
			. '</aside>';
		return (string) apply_filters( 'dos_fsbo_dashboard_disclaimer', $html );
	}

	/** Everything the script needs: endpoints, nonce, the field list and the labels. */
	private static function config() {
		$user = wp_get_current_user();
		$labels = array();
		foreach ( Data_Model::statuses() as $slug => $info ) {
			$labels[ $slug ] = $info['label'];
		}
		return array(
			'root'        => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/' ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'verified'    => Accounts::is_verified( $user->ID ),
			'email'       => $user->user_email,
			'firstName'   => self::first_name( $user ),
			'sellerName'  => html_entity_decode( (string) $user->display_name, ENT_QUOTES ),
			// The site's date, so the log's default date and its "not in the future" limit match the server.
			'today'       => wp_date( 'Y-m-d' ),
			'resources'   => self::resources(),
			'resourcesUrl' => self::resources_url(),
			'quizzes'     => Quiz::for_dashboard(),
			'proceeds'    => Proceeds::config( true ),
			'agentConfig' => Agent_Requests::config(),
			'placeholderUrl' => Photos::placeholder_url(),
			'news'        => self::news(),
			'newsScopes'  => self::news_scopes(),
			'newsUrl'     => self::news_url(),
			'newsCities'  => self::news_cities( $user->ID ),
			'maxNewsCities' => self::MAX_NEWS_CITIES,
			'scamGuideUrl' => self::scam_guide_url(),
			'accountUrl'  => Lifecycle::page_url( 'account' ),
			// The empty My listings card offers the value tool as a first step, when it is on.
			'homeValueUrl' => Value::enabled() ? Lifecycle::page_url( 'home_value' ) : '',
			// A seller who once wrote to listings as a buyer keeps a link to those conversations.
			'buyerMessagesUrl' => Messages::has_buyer_threads( $user ) ? Lifecycle::page_url( 'thread' ) : '',
			'logoutUrl'   => wp_logout_url( Lifecycle::page_url( 'account' ) ),
			'schema'      => Fields::form_schema(),
			'features'    => array_values( Fields::default_features() ),
			'catalog'     => Fields::feature_catalog(),
			'moderator'   => current_user_can( 'edit_others_fsbo_listings' ),
			'reviewUrl'   => current_user_can( 'publish_fsbo_listings' ) ? Review_Page::url() : '',
			'cities'      => self::city_names(),
			'area'        => Fields::service_area(),
			'paperwork'   => Paperwork::for_dashboard( 'paperwork' ),
			'services'    => Paperwork::for_dashboard( 'services' ),
			'maxPhotos'   => Fields::MAX_PHOTOS,
			'maxBytes'    => Photos::MAX_BYTES,
			'maxEdge'     => Photos::MAX_EDGE,
			'statusLabel' => $labels,
			'actionLabel' => array(
				'submit'         => __( 'Submit for review', 'dos-fsbo-core' ),
				'withdraw'       => __( 'Withdraw', 'dos-fsbo-core' ),
				'pause'          => __( 'Pause', 'dos-fsbo-core' ),
				'resume'         => __( 'Resume', 'dos-fsbo-core' ),
				'under_contract' => __( 'Mark under contract', 'dos-fsbo-core' ),
				'back_on_market' => __( 'Back on market', 'dos-fsbo-core' ),
				'sold'           => __( 'Mark sold', 'dos-fsbo-core' ),
				'renew'          => __( 'Renew', 'dos-fsbo-core' ),
			),
			'groups'      => array(
				'address'     => __( 'Address', 'dos-fsbo-core' ),
				'facts'       => __( 'The home', 'dos-fsbo-core' ),
				'features'    => __( 'Features', 'dos-fsbo-core' ),
				'open_houses' => __( 'Open houses', 'dos-fsbo-core' ),
				'tour'        => __( 'Virtual tour', 'dos-fsbo-core' ),
			),
		);
	}

	private static function first_name( $user ) {
		$name = trim( (string) $user->first_name );
		if ( '' === $name ) {
			$name = trim( (string) $user->display_name );
		}
		return html_entity_decode( $name, ENT_QUOTES );
	}

	private static function resources_parent() {
		$page = get_page_by_path( 'seller-resources', OBJECT, 'page' );
		return $page && 'publish' === $page->post_status ? $page : null;
	}

	private static function resources_url() {
		$page = self::resources_parent();
		return $page ? get_permalink( $page ) : '';
	}

	/** Published child pages of "seller-resources": the guides the dashboard offers by topic and by listing stage. */
	private static function resources() {
		$parent = self::resources_parent();
		if ( ! $parent ) {
			return array();
		}
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_parent'    => $parent->ID,
				'has_password'   => false,
				'posts_per_page' => 24,
				'orderby'        => 'menu_order title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$out = array();
		foreach ( $pages as $page ) {
			$plain = wp_strip_all_tags( strip_shortcodes( $page->post_content ) );
			$text  = '' !== trim( $page->post_excerpt ) ? $page->post_excerpt : $plain;
			$out[] = array(
				'title'   => html_entity_decode( get_the_title( $page ), ENT_QUOTES ),
				'url'     => get_permalink( $page ),
				'excerpt' => html_entity_decode( wp_trim_words( wp_strip_all_tags( $text ), 22 ), ENT_QUOTES ),
				'topic'   => (string) get_post_meta( $page->ID, 'fsbo_topic', true ),
				'stages'  => (string) get_post_meta( $page->ID, 'fsbo_stages', true ),
				'minutes' => max( 1, (int) ceil( str_word_count( $plain ) / 220 ) ),
			);
		}
		return $out;
	}

	/** The published "spot-scam-buyers" guide under seller-resources, or '' when there isn't one. */
	private static function scam_guide_url() {
		$parent = self::resources_parent();
		if ( ! $parent ) {
			return '';
		}
		$pages = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_parent'    => $parent->ID,
				'name'           => 'spot-scam-buyers',
				'has_password'   => false,
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		return $pages ? get_permalink( $pages[0] ) : '';
	}

	private static function news_url() {
		$term = get_category_by_slug( 'news' );
		if ( ! $term ) {
			return '';
		}
		$link = get_category_link( $term );
		return is_wp_error( $link ) ? '' : $link;
	}

	/** Section names for the news page: the state and county come from the service area; the city is the seller's own. */
	private static function news_scopes() {
		$area  = Fields::service_area();
		$state = $area['state'] && isset( self::STATE_NAMES[ $area['state'] ] ) ? self::STATE_NAMES[ $area['state'] ] : '';
		return array(
			'national' => __( 'National', 'dos-fsbo-core' ),
			'state'    => '' !== $state ? $state : __( 'State', 'dos-fsbo-core' ),
			'county'   => '' !== $area['name'] ? $area['name'] : __( 'County', 'dos-fsbo-core' ),
			'city'     => '',
		);
	}

	/**
	 * Newest posts in the "news" category, up to NEWS_PER_SCOPE per section, each with its section
	 * (fsbo_news_scope; untagged counts as county), the city names it is tagged with, and an optional
	 * "if you're selling" note. The Overview card shows the first three regardless of section.
	 */
	private static function news() {
		$term = get_category_by_slug( 'news' );
		if ( ! $term ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'cat'            => $term->term_id,
				'has_password'   => false,
				'posts_per_page' => 60,
				'no_found_rows'  => true,
			)
		);
		$out   = array();
		$count = array();
		foreach ( $posts as $post ) {
			$scope = (string) get_post_meta( $post->ID, 'fsbo_news_scope', true );
			$scope = in_array( $scope, self::NEWS_SCOPES, true ) ? $scope : 'county';
			$cities = 'city' === $scope ? wp_get_post_terms( $post->ID, Data_Model::TAXONOMY, array( 'fields' => 'names' ) ) : array();
			$cities = is_array( $cities ) ? array_map( 'html_entity_decode', $cities ) : array();
			// City stories are capped per city on the page, so keep them all here; the rest are capped per section.
			if ( 'city' !== $scope ) {
				$count[ $scope ] = ( $count[ $scope ] ?? 0 ) + 1;
				if ( $count[ $scope ] > self::NEWS_PER_SCOPE ) {
					continue;
				}
			}
			$text  = '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : strip_shortcodes( $post->post_content );
			$out[] = array(
				'title'      => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
				'url'        => get_permalink( $post ),
				'date'       => get_the_date( 'M j', $post ),
				'excerpt'    => html_entity_decode( wp_trim_words( wp_strip_all_tags( $text ), 22 ), ENT_QUOTES ),
				'sellerNote' => (string) get_post_meta( $post->ID, 'fsbo_seller_note', true ),
				'scope'      => $scope,
				'cities'     => array_values( $cities ),
			);
		}
		return $out;
	}

	/** The seller's picked news cities, or null when they never picked (an empty list means they removed them all). */
	public static function news_cities( $user_id ) {
		$saved = get_user_meta( (int) $user_id, self::NEWS_CITIES_META, true );
		return is_array( $saved ) ? self::clean_news_cities( $saved ) : null;
	}

	/** Keep only the site's own cities, spelled its way, once each, up to the limit. */
	private static function clean_news_cities( array $names ) {
		$known = array();
		foreach ( self::city_names() as $name ) {
			$known[ strtolower( $name ) ] = $name;
		}
		$out = array();
		foreach ( $names as $name ) {
			$key = is_string( $name ) ? strtolower( trim( $name ) ) : '';
			if ( isset( $known[ $key ] ) ) {
				$out[ $key ] = $known[ $key ];
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_NEWS_CITIES );
	}

	/** POST my/news-cities { cities: [names] }: replaces the caller's own list. */
	public static function rest_news_cities( \WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || ! isset( $params['cities'] ) || ! is_array( $params['cities'] ) ) {
			return new \WP_Error( 'fsbo_bad_cities', __( 'Send a list of cities.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$cities = self::clean_news_cities( $params['cities'] );
		update_user_meta( get_current_user_id(), self::NEWS_CITIES_META, $cities );
		return rest_ensure_response( array( 'cities' => $cities ) );
	}

	/** Names of the site's city terms, A to Z, for the City dropdown. Empty means a free-text box. */
	private static function city_names() {
		$terms = get_terms(
			array(
				'taxonomy'   => Data_Model::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
				'fields'     => 'names',
			)
		);
		return is_array( $terms ) ? array_values( array_map( 'html_entity_decode', $terms ) ) : array();
	}

	/** Script and style handles. Registered once; shortcodes enqueue them where needed. */
	public static function register_assets() {
		$base = plugins_url( 'assets/', PLUGIN_FILE );
		wp_register_style( 'fsbo-listings', $base . 'listings.css', array(), VERSION );
		wp_register_script( 'fsbo-listings', $base . 'listings.js', array(), VERSION, array( 'in_footer' => true ) );
		wp_register_script( 'fsbo-activity', $base . 'activity-helpers.js', array(), VERSION, array( 'in_footer' => true ) );
		wp_register_script( 'fsbo-dashboard', $base . 'dashboard.js', array( 'fsbo-proceeds', 'fsbo-activity' ), VERSION, array( 'in_footer' => true ) );
	}
}
