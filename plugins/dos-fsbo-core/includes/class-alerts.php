<?php
/**
 * New-listing email alerts, no account needed.
 *
 * A visitor gives a name, an email and the cities they care about. A confirmation link (double opt-in)
 * makes the subscription active; from then on one digest email a morning lists the homes that went live
 * in those cities since the last one. Every email carries a manage link and an unsubscribe link, and the
 * digest carries the RFC 8058 one-click headers.
 *
 * Subscribers live only in the fsbo_alert_subs table. They are never sent to a CRM or any workflow.
 *
 * Tokens: each subscriber has a random seed. The link token is derived from the seed and the site's salt,
 * and only its sha256 is stored. That lets every email carry the same working links without keeping the
 * token itself. A new confirmation email gets a new seed, which kills the old links.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Alerts {

	const HOOK          = 'fsbo_alerts_digest';
	const HOOK_MORE     = 'fsbo_alerts_digest_more';
	const FIRST_LIVE    = '_fsbo_first_live';
	const PENDING_DAYS  = 7;
	const MAX_CITIES    = 25;
	const MAX_HOMES     = 20;
	const PAGE_SLUG     = 'fsbo-alerts';
	const BASELINE_OPT  = 'fsbo_alerts_baselined';
	const DAY_OPT       = 'fsbo_alerts_day';

	public static function hooks() {
		add_shortcode( 'fsbo_alerts', array( __CLASS__, 'render' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ), 30 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ), 0 );
		add_action( self::HOOK, array( __CLASS__, 'cron_daily' ) );
		add_action( self::HOOK_MORE, array( __CLASS__, 'cron_more' ) );
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'purge_pending' ), 30 );
		add_action( 'transition_post_status', array( __CLASS__, 'stamp_first_live' ), 5, 3 );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_post_fsbo_alerts_delete', array( __CLASS__, 'handle_delete' ) );
			add_action( 'admin_post_fsbo_alerts_send_now', array( __CLASS__, 'handle_send_now' ) );
		}
	}

	public static function register_assets() {
		wp_register_script( 'fsbo-alerts', plugins_url( 'assets/alerts.js', PLUGIN_FILE ), array(), VERSION, array( 'in_footer' => true ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_alert_subs';
	}

	/** The CREATE TABLE statement; Messages::install_tables runs it with the other tables. */
	public static function schema( $charset ) {
		return 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(190) NOT NULL,
			name varchar(100) NOT NULL DEFAULT '',
			cities text NOT NULL,
			status varchar(14) NOT NULL DEFAULT 'pending',
			token_seed char(16) NOT NULL DEFAULT '',
			token_hash char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			confirmed_at datetime DEFAULT NULL,
			last_sent_at datetime DEFAULT NULL,
			last_attempt_at datetime DEFAULT NULL,
			checked_at datetime DEFAULT NULL,
			unsubscribed_at datetime DEFAULT NULL,
			sent_count int(10) unsigned NOT NULL DEFAULT 0,
			ip_hash char(64) NOT NULL DEFAULT '',
			source varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY status (status)
		) {$charset};";
	}

	/* ---------- Settings ---------- */

	public static function enabled() {
		return (bool) (int) get_option( 'fsbo_alerts_enabled', 1 );
	}

	public static function on_city_pages() {
		return (bool) (int) get_option( 'fsbo_alerts_on_city_pages', 1 );
	}

	public static function mailing_address() {
		return trim( (string) get_option( 'fsbo_mailing_address', '' ) );
	}

	public static function batch_size() {
		return max( 1, (int) apply_filters( 'fsbo_alerts_batch', 40 ) );
	}

	public static function daily_cap() {
		return max( 1, (int) apply_filters( 'fsbo_alerts_daily_cap', 400 ) );
	}

	/** Digests go out only with the switch on, a postal address, and a From email. */
	public static function can_send() {
		return self::enabled() && '' !== self::mailing_address() && is_email( sanitize_email( (string) get_option( 'fsbo_from_email', '' ) ) );
	}

	/* ---------- First live ---------- */

	/** The first time a listing reaches a live status it gets _fsbo_first_live. It never changes after that. */
	public static function stamp_first_live( $new, $old, $post ) {
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type || $new === $old || ! in_array( $new, Data_Model::live_statuses(), true ) ) {
			return;
		}
		if ( ! metadata_exists( 'post', $post->ID, self::FIRST_LIVE ) ) {
			update_post_meta( $post->ID, self::FIRST_LIVE, time() );
		}
	}

	/**
	 * On upgrade, every home that has ever been live gets a first-live time of now, so nothing from the back catalog
	 * is announced later: every Zillow home, every owner listing that is live, under contract, paused, sold or
	 * expired (or was in the trash), and anything the activity feature already stamped. Drafts, pending and
	 * rejected listings that never went live stay unstamped. Runs once.
	 */
	public static function baseline() {
		if ( get_option( self::BASELINE_OPT ) ) {
			return;
		}
		// The custom statuses must exist before they can be queried.
		Data_Model::register();
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_merge( array_keys( Data_Model::statuses() ), array( 'trash' ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$ever = array_merge( Data_Model::live_statuses(), array( Data_Model::ST_PAUSED, Data_Model::ST_SOLD, Data_Model::ST_EXPIRED, 'trash' ) );
		$now  = time();
		foreach ( $ids as $id ) {
			if ( metadata_exists( 'post', $id, self::FIRST_LIVE ) ) {
				continue;
			}
			if ( Zillow::is_zillow( $id ) || in_array( get_post_status( $id ), $ever, true ) || metadata_exists( 'post', $id, Activity::FIRST_LIVE ) ) {
				update_post_meta( $id, self::FIRST_LIVE, $now );
			}
		}
		update_option( self::BASELINE_OPT, $now );
	}

	/* ---------- Cities ---------- */

	/** URL of the published city page for a term, or ''. */
	public static function city_url( $term_id ) {
		static $memo = array();
		$term_id = (int) $term_id;
		if ( ! isset( $memo[ $term_id ] ) ) {
			$pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'no_found_rows'  => true,
					'fields'         => 'ids',
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => Data_Model::TAXONOMY,
							'field'    => 'term_id',
							'terms'    => $term_id,
						),
					),
				)
			);
			$memo[ $term_id ] = $pages ? (string) get_permalink( $pages[0] ) : '';
		}
		return $memo[ $term_id ];
	}

	/** Cities a visitor can pick: terms with a published city page. term_id => name. */
	public static function city_options() {
		$terms = get_terms( array( 'taxonomy' => Data_Model::TAXONOMY, 'hide_empty' => false ) );
		$out   = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			if ( '' !== self::city_url( $term->term_id ) ) {
				$out[ (int) $term->term_id ] = html_entity_decode( $term->name, ENT_QUOTES );
			}
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	/** Keep only IDs that are real city terms. */
	private static function real_cities( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => Data_Model::TAXONOMY, 'include' => $ids, 'hide_empty' => false, 'fields' => 'ids' ) );
		return is_wp_error( $terms ) ? array() : array_values( array_intersect( $ids, array_map( 'intval', $terms ) ) );
	}

	private static function row_cities( $row ) {
		return array_values( array_filter( array_map( 'absint', explode( ',', (string) $row->cities ) ) ) );
	}

	/* ---------- Rows and tokens ---------- */

	private static function get_row( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	private static function get_by_email( $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s', strtolower( $email ) ) );
	}

	private static function update( $id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	private static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function ts( $mysql ) {
		return $mysql ? (int) strtotime( $mysql . ' UTC' ) : 0;
	}

	/** The plugin's own signing secret: not WordPress's salts, so rotating those can't kill every link in sent emails. */
	private static function secret() {
		$secret = get_option( 'fsbo_alerts_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 64 ) {
			$secret = wp_generate_password( 64, true, true );
			update_option( 'fsbo_alerts_secret', $secret, false );
		}
		return $secret;
	}

	/** The link token for a row: derived from its seed, so every email can carry it without storing it. */
	private static function token( $row ) {
		return '' === (string) $row->token_seed ? '' : substr( hash_hmac( 'sha256', (int) $row->id . '|' . $row->token_seed, self::secret() ), 0, 32 );
	}

	/** New seed: old links stop working. Returns the row with the new seed. */
	private static function rotate( $row ) {
		$seed = wp_generate_password( 16, false );
		$tmp  = (object) array( 'id' => $row->id, 'token_seed' => $seed );
		self::update( $row->id, array( 'token_seed' => $seed, 'token_hash' => hash( 'sha256', self::token( $tmp ) ) ) );
		return self::get_row( $row->id );
	}

	private static function link( $action, $row ) {
		return add_query_arg(
			array(
				'fsbo_alert' => $action,
				'id'         => (int) $row->id,
				't'          => self::token( $row ),
			),
			home_url( '/' )
		);
	}

	/* ---------- Signup ---------- */

	public static function register_routes() {
		if ( ! self::enabled() ) {
			return;
		}
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/alerts/subscribe',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_subscribe' ),
				// Public by design: no account. The callback checks origin, honeypot, Turnstile and rate limits.
				'permission_callback' => '__return_true',
			)
		);
	}

	private static function error( $code, $message, $status ) {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** The same answer for every outcome: nothing says whether an address was already subscribed. */
	private static function same_answer() {
		return rest_ensure_response( array( 'ok' => true, 'message' => __( 'Check your email to confirm.', 'dos-fsbo-core' ) ) );
	}

	public static function route_subscribe( \WP_REST_Request $request ) {
		if ( ! Value::origin_ok( $request ) ) {
			return self::error( 'fsbo_origin', __( 'This request did not come from this site.', 'dos-fsbo-core' ), 403 );
		}
		$p    = $request->get_json_params();
		$p    = is_array( $p ) ? $p : array();
		if ( isset( $p[ Security::HONEYPOT ] ) && Security::honeypot_tripped( $p[ Security::HONEYPOT ] ) ) {
			return self::same_answer();
		}
		$token = isset( $p['cf-turnstile-response'] ) && is_string( $p['cf-turnstile-response'] ) ? $p['cf-turnstile-response'] : '';
		if ( ! Security::turnstile_ok( $token ) ) {
			return self::error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), 403 );
		}
		$name   = isset( $p['name'] ) && is_scalar( $p['name'] ) ? mb_substr( trim( sanitize_text_field( (string) $p['name'] ) ), 0, 80 ) : '';
		$email  = isset( $p['email'] ) && is_scalar( $p['email'] ) ? strtolower( sanitize_email( (string) $p['email'] ) ) : '';
		$raw    = isset( $p['cities'] ) && is_array( $p['cities'] ) ? array_filter( $p['cities'], 'is_scalar' ) : array();
		$source = isset( $p['source'] ) && is_scalar( $p['source'] ) ? mb_substr( (string) wp_parse_url( (string) $p['source'], PHP_URL_PATH ), 0, 190 ) : '';
		if ( '' === $name ) {
			return self::error( 'fsbo_bad_name', __( 'Enter your name.', 'dos-fsbo-core' ), 400 );
		}
		if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
			return self::error( 'fsbo_bad_email', __( 'Enter a valid email address.', 'dos-fsbo-core' ), 400 );
		}
		if ( ! $raw ) {
			return self::error( 'fsbo_bad_cities', __( 'Choose at least one city.', 'dos-fsbo-core' ), 400 );
		}
		if ( count( $raw ) > self::MAX_CITIES ) {
			/* translators: %d: the most cities allowed. */
			return self::error( 'fsbo_bad_cities', sprintf( __( 'Choose up to %d cities.', 'dos-fsbo-core' ), self::MAX_CITIES ), 400 );
		}
		$cities = self::real_cities( array_map( 'absint', $raw ) );
		if ( count( $cities ) !== count( array_unique( array_map( 'absint', $raw ) ) ) || ! $cities ) {
			return self::error( 'fsbo_bad_cities', __( 'One of those cities was not recognized.', 'dos-fsbo-core' ), 400 );
		}
		$ip = Security::ip_hash();
		if ( ! Security::hit( 'alert_ip:' . $ip, 5, HOUR_IN_SECONDS ) ) {
			return self::error( 'fsbo_rate', __( 'Too many sign-ups from here. Please try again in an hour.', 'dos-fsbo-core' ), 429 );
		}
		self::subscribe( $email, $name, $cities, $ip, $source );
		return self::same_answer();
	}

	/** Apply the sign-up rules for the address's current state. Always quiet about which one applied. */
	private static function subscribe( $email, $name, array $cities, $ip, $source ) {
		global $wpdb;
		$row = self::get_by_email( $email );
		// At most 3 emails to one address a day, whatever they are.
		$may_mail = Security::hit( 'alert_email:' . md5( $email ), 3, DAY_IN_SECONDS );
		if ( $row && 'active' === $row->status ) {
			// Never change an active subscription without a click from the inbox.
			if ( $may_mail ) {
				self::send_manage_email( $row );
			}
			return;
		}
		$fields = array(
			'name'       => $name,
			'cities'     => implode( ',', $cities ),
			'status'     => 'pending',
			'created_at' => self::now(),
			'ip_hash'    => $ip,
			'source'     => $source,
		);
		if ( ! $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( self::table(), $fields + array( 'email' => $email, 'token_seed' => '', 'token_hash' => '' ) );
			$row = self::get_by_email( $email );
			if ( ! $row ) {
				return;
			}
		} elseif ( $may_mail ) {
			// Pending (resend with new details) or unsubscribed (a fresh confirmation is required).
			self::update( $row->id, $fields );
		} else {
			return;
		}
		if ( $may_mail ) {
			// Only a row that was never active gets new links; someone who unsubscribed keeps the links already in their inbox.
			$fresh = self::get_row( $row->id );
			self::send_confirmation( empty( $row->confirmed_at ) || '' === (string) $fresh->token_seed ? self::rotate( $fresh ) : $fresh );
		}
	}

	/* ---------- Emails ---------- */

	private static function site_name() {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	private static function send_confirmation( $row ) {
		Mailer::send(
			$row->email,
			sprintf( /* translators: %s: site name. */ 'Confirm your new-home alerts from %s', self::site_name() ),
			array(
				'Please confirm that you want an email when new homes for sale by owner show up in the cities you chose:',
				'',
				self::link( 'confirm', $row ),
				'',
				'The link works for ' . self::PENDING_DAYS . ' days. If you did not ask for this, ignore this email and nothing will be sent.',
			)
		);
	}

	private static function send_manage_email( $row ) {
		Mailer::send(
			$row->email,
			sprintf( 'Manage your new-home alerts from %s', self::site_name() ),
			array(
				'Someone (you, we hope) asked to get new-home alerts at this address, and you already have them.',
				'',
				'Change your cities or unsubscribe here:',
				self::link( 'manage', $row ),
				'',
				'Nothing was changed. If you did not ask for this, ignore this email.',
			)
		);
	}

	/* ---------- Form ---------- */

	public static function render( $atts = array() ) {
		$atts = shortcode_atts( array( 'city' => '', 'form' => '' ), (array) $atts, 'fsbo_alerts' );
		if ( ! self::enabled() ) {
			return '';
		}
		$slug = sanitize_title( (string) $atts['city'] );
		$term = '' !== $slug ? get_term_by( 'slug', $slug, Data_Model::TAXONOMY ) : false;
		if ( $term ) {
			return self::compact_html( $term );
		}
		if ( 'compact' === $atts['form'] && is_singular() ) {
			$terms = wp_get_object_terms( get_the_ID(), Data_Model::TAXONOMY );
			if ( ! is_wp_error( $terms ) && $terms ) {
				return self::compact_html( $terms[0] );
			}
		}
		return self::full_html();
	}

	private static function enqueue() {
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-alerts' );
		wp_add_inline_script( 'fsbo-alerts', 'window.fsboAlerts = ' . wp_json_encode( array( 'url' => esc_url_raw( rest_url( Rest::NAMESPACE_V1 . '/alerts/subscribe' ) ), 'turnstile' => Security::turnstile_enabled() ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}

	/** Name, email and a button for one city: "Email me new homes in {City}". */
	public static function compact_html( $term ) {
		if ( ! self::enabled() ) {
			return '';
		}
		self::enqueue();
		$city = html_entity_decode( $term->name, ENT_QUOTES );
		$id   = 'fsbo-al-' . (int) $term->term_id;
		$html = '<form class="fsbo-form fsbo-alerts fsbo-alerts--compact" data-fsbo-alerts novalidate>';
		$html .= '<h2 class="fsbo-alerts-title">' . esc_html( sprintf( /* translators: %s: city name. */ __( 'New homes in %s, by email', 'dos-fsbo-core' ), $city ) ) . '</h2>';
		$html .= '<input type="hidden" name="cities[]" value="' . (int) $term->term_id . '">' . Security::honeypot_field();
		$html .= '<p><label for="' . esc_attr( $id ) . '-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $id ) . '-name" type="text" name="name" autocomplete="name" maxlength="80" required></p>';
		$html .= '<p><label for="' . esc_attr( $id ) . '-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="' . esc_attr( $id ) . '-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html( sprintf( /* translators: %s: city name. */ __( 'Email me new homes in %s', 'dos-fsbo-core' ), $city ) ) . '</button></p>';
		$html .= '<p class="fsbo-hint">' . esc_html__( 'You can unsubscribe in one click.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite" data-fsbo-alerts-status></p></form>';
		return $html;
	}

	/** Name, email, a filter box and a checkbox per city (the current city page's is ticked). */
	public static function full_html() {
		$options = self::city_options();
		if ( ! $options ) {
			return '';
		}
		self::enqueue();
		$ticked = array();
		if ( is_singular() ) {
			$terms = wp_get_object_terms( get_the_ID(), Data_Model::TAXONOMY, array( 'fields' => 'ids' ) );
			$ticked = is_wp_error( $terms ) ? array() : array_map( 'intval', $terms );
		}
		$html  = '<form class="fsbo-form fsbo-alerts" data-fsbo-alerts novalidate>';
		$html .= '<noscript><p class="fsbo-notice fsbo-notice-error">' . esc_html__( 'Turn on JavaScript to sign up for alerts.', 'dos-fsbo-core' ) . '</p></noscript>' . Security::honeypot_field();
		$html .= '<p><label for="fsbo-al-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="fsbo-al-name" type="text" name="name" autocomplete="name" maxlength="80" required></p>';
		$html .= '<p><label for="fsbo-al-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-al-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= '<fieldset class="fsbo-alerts-cities"><legend>' . esc_html__( 'Cities', 'dos-fsbo-core' ) . '</legend>';
		$html .= '<p class="fsbo-alerts-filter" hidden><label for="fsbo-al-filter">' . esc_html__( 'Find a city', 'dos-fsbo-core' ) . '</label><input id="fsbo-al-filter" type="search" data-fsbo-alerts-filter autocomplete="off"></p>';
		$html .= '<ul class="fsbo-alerts-list">';
		foreach ( $options as $term_id => $name ) {
			$html .= '<li data-name="' . esc_attr( strtolower( $name ) ) . '"><label><input type="checkbox" name="cities[]" value="' . (int) $term_id . '"' . ( in_array( $term_id, $ticked, true ) ? ' checked' : '' ) . '> ' . esc_html( $name ) . '</label></li>';
		}
		$html .= '</ul></fieldset>';
		$html .= '<p class="fsbo-hint">' . esc_html__( 'Email me new homes for sale by owner in these cities. You can unsubscribe in one click.', 'dos-fsbo-core' ) . '</p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Email me new homes', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '<p class="fsbo-form-status" role="status" aria-live="polite" data-fsbo-alerts-status></p></form>';
		return $html;
	}

	/** What a city page appends under its grid: the compact form, when the setting is on. */
	public static function city_page_form( $term ) {
		return self::on_city_pages() ? self::compact_html( $term ) : '';
	}

	/* ---------- Links: confirm, manage, unsubscribe ---------- */

	public static function maybe_handle_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['fsbo_alert'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['fsbo_alert'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $action, array( 'confirm', 'manage', 'unsubscribe' ), true ) ) {
			return;
		}
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'fsbo' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Referrer-Policy: same-origin' );

		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$post  = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' );
		$row   = $id && preg_match( '/^[a-f0-9]{32}$/', $token ) ? self::get_row( $id ) : null;
		// The link is valid when its token is what we would sign for this row now. A good link is never limited;
		// only failures are counted, so scanning for tokens runs into the limit.
		if ( ! $row || '' === (string) $row->token_seed || ! hash_equals( self::token( $row ), $token ) ) {
			$ip = Security::ip_hash();
			if ( Security::over( 'alert_bad:' . $ip, 20 ) ) {
				self::page( 429, __( 'Too many tries', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please wait a little and try again.', 'dos-fsbo-core' ) . '</p>' );
			}
			Security::hit( 'alert_bad:' . $ip, 20, HOUR_IN_SECONDS );
			self::bad_link();
		}

		if ( 'confirm' === $action ) {
			self::page_confirm( $row, $post );
		} elseif ( 'unsubscribe' === $action ) {
			self::page_unsubscribe( $row, $post );
		} else {
			self::page_manage( $row, $post );
		}
	}

	private static function bad_link() {
		self::page( 400, __( 'Link not valid', 'dos-fsbo-core' ), '<p>' . esc_html__( 'This link is not valid or has expired.', 'dos-fsbo-core' ) . '</p>' );
	}

	/** "Pasadena, Glendale and Burbank" for a row's cities. */
	private static function city_names( $row ) {
		$names = array();
		foreach ( self::row_cities( $row ) as $term_id ) {
			$term = get_term( $term_id, Data_Model::TAXONOMY );
			if ( $term && ! is_wp_error( $term ) ) {
				$names[] = html_entity_decode( $term->name, ENT_QUOTES );
			}
		}
		return Analysis::join_words( $names );
	}

	private static function set_unsubscribed( $row ) {
		self::update( $row->id, array( 'status' => 'unsubscribed', 'unsubscribed_at' => self::now() ) );
	}

	private static function page_unsubscribed() {
		self::page( 200, __( "You're unsubscribed", 'dos-fsbo-core' ), '<p>' . esc_html__( "We won't email you new-home alerts any more.", 'dos-fsbo-core' ) . '</p>' );
	}

	private static function page_confirm( $row, $post ) {
		if ( 'pending' === $row->status ) {
			if ( self::ts( $row->created_at ) < time() - self::PENDING_DAYS * DAY_IN_SECONDS ) {
				self::bad_link();
			}
			if ( ! $post ) {
				// A GET only shows a button, so a link scanner can't confirm anyone.
				self::page(
					200,
					__( 'Confirm your alerts', 'dos-fsbo-core' ),
					'<p>' . esc_html( sprintf( /* translators: %s: city names. */ __( 'Press the button to get an email when new homes for sale by owner show up in %s.', 'dos-fsbo-core' ), self::city_names( $row ) ) ) . '</p>'
					. '<form method="post" action="' . esc_url( self::link( 'confirm', $row ) ) . '"><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Confirm my alerts', 'dos-fsbo-core' ) . '</button></form>'
				);
			}
			// Back from unsubscribed or never active: the clock starts now.
			self::update( $row->id, array( 'status' => 'active', 'confirmed_at' => self::now(), 'last_sent_at' => null, 'checked_at' => null, 'unsubscribed_at' => null ) );
			$row = self::get_row( $row->id );
		} elseif ( 'active' !== $row->status ) {
			self::bad_link();
		}
		self::page(
			200,
			__( "You're all set", 'dos-fsbo-core' ),
			'<p>' . esc_html( sprintf( /* translators: %s: city names. */ __( "We'll email you when new homes for sale by owner show up in %s.", 'dos-fsbo-core' ), self::city_names( $row ) ) ) . '</p>'
			. '<p><a href="' . esc_url( self::link( 'manage', $row ) ) . '">' . esc_html__( 'Manage your alerts', 'dos-fsbo-core' ) . '</a></p>'
		);
	}

	private static function page_unsubscribe( $row, $post ) {
		if ( $post ) {
			// A POST to this URL is the one-click unsubscribe (RFC 8058) and also the page's own button.
			self::set_unsubscribed( $row );
			self::page_unsubscribed();
		}
		// A GET only shows a button, so link scanners can't unsubscribe anyone.
		self::page(
			200,
			__( 'Unsubscribe', 'dos-fsbo-core' ),
			'<p>' . esc_html__( 'Stop new-home alert emails?', 'dos-fsbo-core' ) . '</p><form method="post" action="' . esc_url( self::link( 'unsubscribe', $row ) ) . '"><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Unsubscribe', 'dos-fsbo-core' ) . '</button></form>'
		);
	}

	private static function page_manage( $row, $post ) {
		if ( 'active' !== $row->status ) {
			self::bad_link();
		}
		$nonce_action = 'fsbo_alert_manage_' . (int) $row->id;
		$note         = '';
		if ( $post ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
				self::page( 403, __( 'Page expired', 'dos-fsbo-core' ), '<p>' . esc_html__( 'This page expired. Open the link in your email again.', 'dos-fsbo-core' ) . '</p>' );
			}
			$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
			if ( 'unsubscribe' === $do ) {
				self::set_unsubscribed( $row );
				self::page_unsubscribed();
			}
			$raw    = isset( $_POST['cities'] ) && is_array( $_POST['cities'] ) ? array_map( 'absint', wp_unslash( $_POST['cities'] ) ) : array();
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$cities = self::real_cities( array_slice( $raw, 0, self::MAX_CITIES ) );
			if ( $cities ) {
				self::update( $row->id, array( 'cities' => implode( ',', $cities ) ) );
				$row  = self::get_row( $row->id );
				$note = '<p class="fsbo-notice fsbo-notice-ok" role="status">' . esc_html__( 'Saved.', 'dos-fsbo-core' ) . '</p>';
			} else {
				$note = '<p class="fsbo-notice fsbo-notice-error" role="alert">' . esc_html__( 'Choose at least one city, or unsubscribe.', 'dos-fsbo-core' ) . '</p>';
			}
		}
		$mine    = self::row_cities( $row );
		$options = self::city_options();
		$html    = $note . '<form class="fsbo-form" method="post" action="' . esc_url( self::link( 'manage', $row ) ) . '">' . wp_nonce_field( $nonce_action, '_wpnonce', true, false );
		$html   .= '<fieldset class="fsbo-alerts-cities"><legend>' . esc_html__( 'Your cities', 'dos-fsbo-core' ) . '</legend><ul class="fsbo-alerts-list">';
		foreach ( $options + array_fill_keys( array_diff( $mine, array_keys( $options ) ), '' ) as $term_id => $name ) {
			if ( '' === $name ) {
				$term = get_term( $term_id, Data_Model::TAXONOMY );
				$name = $term && ! is_wp_error( $term ) ? html_entity_decode( $term->name, ENT_QUOTES ) : '';
			}
			if ( '' !== $name ) {
				$html .= '<li><label><input type="checkbox" name="cities[]" value="' . (int) $term_id . '"' . ( in_array( $term_id, $mine, true ) ? ' checked' : '' ) . '> ' . esc_html( $name ) . '</label></li>';
			}
		}
		$html .= '</ul></fieldset>';
		$html .= '<p><button type="submit" name="do" value="save" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Save', 'dos-fsbo-core' ) . '</button> ';
		$html .= '<button type="submit" name="do" value="unsubscribe" class="fsbo-button fsbo-button-secondary">' . esc_html__( 'Unsubscribe from all', 'dos-fsbo-core' ) . '</button></p></form>';
		self::page( 200, __( 'Manage your alerts', 'dos-fsbo-core' ), $html );
	}

	/**
	 * A small standalone page: a centered card with the site name on top. It prints its own document and
	 * does not call wp_head() or wp_footer(), so analytics and pixels never see the link's ?id=&t=. Exits.
	 */
	public static function page( $status, $title, $body_html ) {
		status_header( $status );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		$css  = plugins_url( 'assets/listings.css', PLUGIN_FILE ) . '?ver=' . rawurlencode( VERSION );
		$site = self::site_name();
		?>
<!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_option( 'blog_charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
<title><?php echo esc_html( $title . ' – ' . $site ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( $css ); ?>">
<style>
body{margin:0;background:#f3f4f6;color:#1b2433;font:16px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}
.fsbo-ap{max-width:32rem;margin:0 auto;padding:1.25rem 1rem 2rem}
.fsbo-ap-site{display:block;margin:0.75rem 0 1.25rem;text-align:center;font-weight:700;font-size:1.1rem;color:#1b2433;text-decoration:none}
.fsbo-ap-card{background:#fff;border-radius:12px;padding:1.5rem;box-shadow:0 1px 3px rgba(0,0,0,.12)}
.fsbo-ap-card h1{margin:0 0 .75rem;font-size:1.4rem;line-height:1.25}
.fsbo-ap-card .fsbo-button{display:inline-block;padding:.7rem 1.2rem;border-radius:8px;border:0;background:#2563eb;color:#fff;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}
.fsbo-ap-card .fsbo-button-secondary{background:#fff;color:#1b2433;border:1px solid #c7ccd4}
.fsbo-ap-card ul{margin:0 0 1rem;padding:0;list-style:none}
.fsbo-ap-card li{padding:.25rem 0}
.fsbo-ap-card a{color:#2563eb}
.fsbo-ap-card fieldset{border:0;margin:0 0 1rem;padding:0}
.fsbo-ap-card legend{font-weight:700;padding:0 0 .5rem}
.fsbo-ap-card .fsbo-notice{margin:0 0 1rem}
</style>
</head>
<body class="fsbo-alert-page">
<div class="fsbo-ap">
<a class="fsbo-ap-site" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( $site ); ?></a>
<main class="fsbo-ap-card">
<h1><?php echo esc_html( $title ); ?></h1>
		<?php echo $body_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above. ?>
</main>
</div>
</body>
</html>
		<?php
		exit;
	}

	/* ---------- Digest ---------- */

	/** The next 7:00 AM in the site's time zone, as a Unix time. */
	public static function next_run() {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		$at  = $now->setTime( 7, 0, 0 );
		if ( $at <= $now ) {
			$at = $at->modify( '+1 day' );
		}
		return $at->getTimestamp();
	}

	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( self::next_run(), self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::HOOK_MORE );
	}

	public static function cron_daily() {
		// Schedule tomorrow's run first, so a failure below can't stop the series.
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( self::next_run(), self::HOOK );
		}
		self::run_digest();
	}

	public static function cron_more() {
		self::run_digest();
	}

	private static function day_start() {
		return ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
	}

	private static function sent_today() {
		$day = get_option( self::DAY_OPT );
		return is_array( $day ) && isset( $day['day'], $day['count'] ) && wp_date( 'Y-m-d' ) === $day['day'] ? (int) $day['count'] : 0;
	}

	private static function add_sent_today() {
		update_option( self::DAY_OPT, array( 'day' => wp_date( 'Y-m-d' ), 'count' => self::sent_today() + 1 ), false );
	}

	/** Subscribers not yet tried today, those never tried first, then the longest-waiting. */
	private static function due( $limit ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', self::day_start() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'active' AND ( last_attempt_at IS NULL OR last_attempt_at < %s ) ORDER BY last_attempt_at IS NULL DESC, last_attempt_at ASC, id ASC LIMIT %d", $cutoff, $limit ) );
	}

	/** Take a subscriber for today: one UPDATE, so two overlapping runs can't both send. */
	private static function claim( $sub ) {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', self::day_start() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET last_attempt_at = %s WHERE id = %d AND ( last_attempt_at IS NULL OR last_attempt_at < %s )', self::now(), (int) $sub->id, $cutoff ) );
		return 1 === (int) $n;
	}

	/** Where a subscriber's next digest starts: the last check, else the last email, else the confirmation. */
	private static function since( $sub ) {
		foreach ( array( 'checked_at', 'last_sent_at', 'confirmed_at' ) as $col ) {
			if ( ! empty( $sub->$col ) ) {
				return self::ts( $sub->$col );
			}
		}
		return 0;
	}

	/** The earliest "since" among active subscribers, so one query covers every digest in a run. */
	private static function oldest_since() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$min = $wpdb->get_var( 'SELECT MIN( COALESCE( checked_at, last_sent_at, confirmed_at ) ) FROM ' . self::table() . " WHERE status = 'active'" );
		return $min ? max( 0, self::ts( $min ) - 1 ) : 0;
	}

	/**
	 * Homes that went live after $since and up to $until, still live and visible. Owner listings first, then
	 * Zillow homes, each newest first. Each: { post, ts, zillow, terms }.
	 */
	private static function new_homes( $since, $until ) {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => Data_Model::live_statuses(),
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::FIRST_LIVE,
						'value'   => array( $since + 1, $until ),
						'compare' => 'BETWEEN',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		$homes = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ! Zillow::is_visible( $post ) ) {
				continue;
			}
			$terms   = wp_get_object_terms( $id, Data_Model::TAXONOMY, array( 'fields' => 'ids' ) );
			$homes[] = array(
				'post'   => $post,
				'ts'     => (int) get_post_meta( $id, self::FIRST_LIVE, true ),
				'zillow' => Zillow::is_zillow( $post ),
				'terms'  => is_wp_error( $terms ) ? array() : array_map( 'intval', $terms ),
			);
		}
		usort(
			$homes,
			static function ( $a, $b ) {
				return array( $a['zillow'], $b['ts'] ) <=> array( $b['zillow'], $a['ts'] );
			}
		);
		return $homes;
	}

	/**
	 * Send one run of the digest. Respects the kill switch, the batch size and the daily cap.
	 *
	 * @return array{sent:int, tried:int, more:bool, reason:string}
	 */
	public static function run_digest() {
		$out = array( 'sent' => 0, 'tried' => 0, 'more' => false, 'reason' => '' );
		if ( ! self::can_send() ) {
			$out['reason'] = 'disabled';
			return $out;
		}
		// One second back, so a home that goes live right now falls on the next run's side of the line.
		$start    = time() - 1;
		$batch    = self::batch_size();
		$cap      = self::daily_cap();
		$attempts = 0;
		$failures = 0;
		$cache    = null;
		$early    = false;
		// More are due than one run may send: book the follow-up before sending anything.
		if ( self::sent_today() < $cap && count( self::due( $batch + 1 ) ) > $batch && ! wp_next_scheduled( self::HOOK_MORE ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::HOOK_MORE );
			$early = true;
		}
		$more = $early;
		while ( $attempts < $batch ) {
			if ( self::sent_today() >= $cap ) {
				$out['reason'] = 'cap';
				break;
			}
			$subs = self::due( 100 );
			if ( ! $subs ) {
				break;
			}
			foreach ( $subs as $sub ) {
				if ( self::sent_today() >= $cap ) {
					$out['reason'] = 'cap';
					break 2;
				}
				if ( $attempts >= $batch ) {
					$more = true;
					break 2;
				}
				if ( ! self::claim( $sub ) ) {
					continue;
				}
				++$out['tried'];
				if ( null === $cache ) {
					$cache = self::new_homes( self::oldest_since(), $start );
				}
				$since = self::since( $sub );
				$mine  = array_values(
					array_filter(
						$cache,
						static function ( $home ) use ( $sub, $since ) {
							return $home['ts'] > $since && array_intersect( $home['terms'], self::row_cities( $sub ) );
						}
					)
				);
				// Checked up to here, whether or not there was anything to say: cities added later start from now.
				self::update( $sub->id, array( 'checked_at' => gmdate( 'Y-m-d H:i:s', $start ) ) );
				if ( ! $mine ) {
					continue;
				}
				++$attempts;
				if ( self::send_digest( $sub, $mine, $start, $since ) ) {
					++$out['sent'];
					$failures = 0;
					self::add_sent_today();
				} elseif ( ++$failures >= 3 ) {
					// The mail system is down: stop, and don't book a follow-up.
					$out['reason'] = 'mail_failing';
					break 2;
				}
			}
		}
		if ( ! $more && ! $out['reason'] && $attempts >= $batch && self::due( 1 ) ) {
			$more = true;
		}
		if ( $out['reason'] && $early ) {
			wp_clear_scheduled_hook( self::HOOK_MORE );
			$more = false;
		} elseif ( $more && ! $out['reason'] && ! wp_next_scheduled( self::HOOK_MORE ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::HOOK_MORE );
		}
		$out['more'] = $more && ! $out['reason'];
		return $out;
	}

	private static function price_text( $post ) {
		$price = Repository::get_field( $post->ID, 'price' );
		return '' !== $price ? '$' . number_format_i18n( (int) $price ) : '';
	}

	/** Card photo: an owner's first photo, else the plugin's placeholder; a Zillow home's city image, else none. */
	private static function home_image( $home ) {
		$post = $home['post'];
		if ( $home['zillow'] ) {
			$id  = Zillow::city_image_id( $post );
			$src = $id ? wp_get_attachment_image_src( $id, 'fsbo_card' ) : false;
			return $src ? Public_Pages::absolute_url( $src[0] ) : '';
		}
		$ids = Repository::photo_ids( $post->ID );
		$src = $ids ? wp_get_attachment_image_src( (int) $ids[0], 'fsbo_card' ) : false;
		return $src ? Public_Pages::absolute_url( $src[0] ) : Public_Pages::absolute_url( Photos::placeholder_url() );
	}

	/** "3 bd · 2 ba · 1,450 sq ft", skipping parts that are missing. */
	private static function facts_line( $post ) {
		$facts = array();
		$beds  = Repository::get_field( $post->ID, 'beds' );
		$baths = Repository::get_field( $post->ID, 'baths' );
		$sqft  = Repository::get_field( $post->ID, 'sqft' );
		if ( '' !== $beds ) {
			/* translators: %s: bedrooms. */
			$facts[] = sprintf( __( '%s bd', 'dos-fsbo-core' ), Public_Pages::number( $beds ) );
		}
		if ( '' !== $baths ) {
			/* translators: %s: bathrooms. */
			$facts[] = sprintf( __( '%s ba', 'dos-fsbo-core' ), Public_Pages::number( $baths ) );
		}
		if ( '' !== $sqft ) {
			/* translators: %s: square feet. */
			$facts[] = sprintf( __( '%s sq ft', 'dos-fsbo-core' ), number_format_i18n( (int) $sqft ) );
		}
		return implode( ' · ', $facts );
	}

	/**
	 * Build and send one digest. The HTML is table-based with inline styles so it holds up in Gmail, Outlook and
	 * Apple Mail; the plain-text alternative carries the same greeting and links.
	 */
	private static function send_digest( $sub, array $homes, $start, $since ) {
		$mine   = self::row_cities( $sub );
		$cities = array();
		foreach ( $homes as $home ) {
			foreach ( array_intersect( $home['terms'], $mine ) as $term_id ) {
				$term = get_term( $term_id, Data_Model::TAXONOMY );
				if ( $term && ! is_wp_error( $term ) ) {
					$cities[ $term_id ] = html_entity_decode( $term->name, ENT_QUOTES );
				}
			}
		}
		$count = count( $homes );
		$names = array_values( $cities );
		if ( count( $names ) > 2 ) {
			/* translators: 1: first city, 2: number of other cities. */
			$where = sprintf( __( '%1$s and %2$d more cities', 'dos-fsbo-core' ), $names[0], count( $names ) - 1 );
		} elseif ( 2 === count( $names ) ) {
			/* translators: 1: first city, 2: second city. */
			$where = sprintf( __( '%1$s and %2$s', 'dos-fsbo-core' ), $names[0], $names[1] );
		} else {
			$where = (string) reset( $names );
		}
		$subject = sprintf(
			/* translators: 1: number of homes. 2: city names. */
			_n( '%1$d new home for sale by owner in %2$s', '%1$d new homes for sale by owner in %2$s', $count, 'dos-fsbo-core' ),
			$count,
			$where
		);

		$manage = self::link( 'manage', $sub );
		$unsub  = self::link( 'unsubscribe', $sub );
		$site   = self::site_name();
		$name   = trim( (string) $sub->name );
		$hello  = '' !== $name ? sprintf( /* translators: %s: the subscriber's name. */ __( 'Hi %s,', 'dos-fsbo-core' ), $name ) : __( 'Hi,', 'dos-fsbo-core' );
		$intro  = ! empty( $sub->last_sent_at )
			? __( 'Here are the new homes for sale by owner in your cities since your last email.', 'dos-fsbo-core' )
			: __( 'Here are the new homes for sale by owner in your cities since you signed up.', 'dos-fsbo-core' );
		$font   = "font-family:Arial,Helvetica,sans-serif;";
		$ink    = '#1b2433';
		$accent = '#2563eb';

		$html  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>';
		$html .= '<body style="margin:0;padding:0;background:#f3f4f6;">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f3f4f6;"><tr><td align="center" style="padding:24px 12px;">';
		$html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;">';
		$html .= '<tr><td style="padding:20px 24px;border-bottom:1px solid #e5e7eb;' . $font . 'font-size:20px;font-weight:bold;color:' . $ink . ';"><a href="' . esc_url( home_url( '/' ) ) . '" style="color:' . $ink . ';text-decoration:none;">' . esc_html( $site ) . '</a></td></tr>';
		$html .= '<tr><td style="padding:24px 24px 8px;' . $font . 'font-size:16px;line-height:24px;color:' . $ink . ';"><p style="margin:0 0 8px;font-size:18px;font-weight:bold;">' . esc_html( $hello ) . '</p><p style="margin:0;">' . esc_html( $intro ) . '</p></td></tr>';
		$text   = array( $hello, '', $intro, '' );

		foreach ( array_slice( $homes, 0, self::MAX_HOMES ) as $home ) {
			$post  = $home['post'];
			$url   = get_permalink( $post );
			$addr  = Repository::address_text( $post->ID );
			$facts = self::facts_line( $post );
			$price = self::price_text( $post );
			$label = $home['zillow'] ? __( 'Listed by owner on Zillow', 'dos-fsbo-core' ) : '';
			$img   = self::home_image( $home );
			$html .= '<tr><td style="padding:16px 24px 8px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e5e7eb;border-radius:8px;">';
			if ( '' !== $img ) {
				$html .= '<tr><td style="font-size:0;line-height:0;"><a href="' . esc_url( $url ) . '"><img src="' . esc_url( $img ) . '" width="558" alt="" style="display:block;width:100%;max-width:558px;height:auto;border:0;border-radius:8px 8px 0 0;"></a></td></tr>';
			}
			$html .= '<tr><td style="padding:16px 18px;' . $font . 'color:' . $ink . ';">';
			if ( '' !== $label ) {
				$html .= '<div style="margin:0 0 6px;font-size:12px;line-height:16px;color:#6b7280;">' . esc_html( $label ) . '</div>';
			}
			if ( '' !== $price ) {
				$html .= '<div style="margin:0 0 4px;font-size:26px;line-height:32px;font-weight:bold;">' . esc_html( $price ) . '</div>';
			}
			if ( '' !== $facts ) {
				$html .= '<div style="margin:0 0 4px;font-size:15px;line-height:22px;">' . esc_html( $facts ) . '</div>';
			}
			$html .= '<div style="margin:0 0 14px;font-size:15px;line-height:22px;color:#4b5563;">' . esc_html( $addr ) . '</div>';
			$html .= '<a href="' . esc_url( $url ) . '" style="display:inline-block;background:' . $accent . ';color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none;padding:12px 22px;border-radius:6px;">' . esc_html__( 'View this home', 'dos-fsbo-core' ) . '</a>';
			$html .= '</td></tr></table></td></tr>';
			$text[] = trim( $price . ( '' !== $price && '' !== $facts ? ' · ' : '' ) . $facts );
			$text[] = $addr . ( '' !== $label ? ' (' . $label . ')' : '' );
			$text[] = __( 'View this home', 'dos-fsbo-core' ) . ': ' . $url;
			$text[] = '';
		}
		if ( $count > self::MAX_HOMES ) {
			$term_id = key( $cities );
			$all     = self::city_url( $term_id );
			$all     = '' !== $all ? $all : home_url( '/' );
			$html   .= '<tr><td style="padding:8px 24px;' . $font . 'font-size:15px;"><a href="' . esc_url( $all ) . '" style="color:' . $accent . ';font-weight:bold;">' . esc_html__( 'See all new homes', 'dos-fsbo-core' ) . '</a></td></tr>';
			$text[]  = __( 'See all new homes', 'dos-fsbo-core' ) . ': ' . $all;
			$text[]  = '';
		}
		$why   = sprintf( /* translators: %s: site name. */ __( "You're getting this because you signed up on %s.", 'dos-fsbo-core' ), $site );
		$addr  = self::mailing_address();
		$html .= '<tr><td style="padding:16px 24px 24px;border-top:1px solid #e5e7eb;' . $font . 'font-size:12px;line-height:18px;color:#6b7280;">' . esc_html( $why ) . '<br><a href="' . esc_url( $manage ) . '" style="color:#6b7280;">' . esc_html__( 'Manage your alerts', 'dos-fsbo-core' ) . '</a> &middot; <a href="' . esc_url( $unsub ) . '" style="color:#6b7280;">' . esc_html__( 'Unsubscribe', 'dos-fsbo-core' ) . '</a><br>' . nl2br( esc_html( $addr ) ) . '</td></tr>';
		$html .= '</table></td></tr></table></body></html>';
		$text  = array_merge( $text, array( $why, __( 'Manage your alerts', 'dos-fsbo-core' ) . ': ' . $manage, __( 'Unsubscribe', 'dos-fsbo-core' ) . ': ' . $unsub, '', $addr ) );

		$sent = Mailer::send_html(
			$sub->email,
			$subject,
			$html,
			implode( "\n", $text ),
			array(
				'List-Unsubscribe: <' . $unsub . '>',
				'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			)
		);
		if ( $sent ) {
			// The start of the run, not the send time: a home that goes live during the run is not skipped.
			self::update( $sub->id, array( 'last_sent_at' => gmdate( 'Y-m-d H:i:s', $start ), 'sent_count' => (int) $sub->sent_count + 1 ) );
		}
		return (bool) $sent;
	}

	/** Pending sign-ups never confirmed go after 7 days; unsubscribed rows after 30. */
	public static function purge_pending() {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'pending' AND created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::PENDING_DAYS * DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'unsubscribed' AND COALESCE( unsubscribed_at, created_at ) < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------- Privacy ---------- */

	public static function register_exporter( $exporters ) {
		$exporters['fsbo-alerts'] = array(
			'exporter_friendly_name' => __( 'New-home alert subscription', 'dos-fsbo-core' ),
			'callback'               => array( __CLASS__, 'export_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['fsbo-alerts'] = array(
			'eraser_friendly_name' => __( 'New-home alert subscription', 'dos-fsbo-core' ),
			'callback'             => array( __CLASS__, 'erase_data' ),
		);
		return $erasers;
	}

	public static function export_data( $email ) {
		$row  = is_email( $email ) ? self::get_by_email( $email ) : null;
		$data = array();
		if ( $row ) {
			$names = array();
			foreach ( self::row_cities( $row ) as $term_id ) {
				$term = get_term( $term_id, Data_Model::TAXONOMY );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			$items = array(
				__( 'Email', 'dos-fsbo-core' )         => $row->email,
				__( 'Name', 'dos-fsbo-core' )          => $row->name,
				__( 'Cities', 'dos-fsbo-core' )        => implode( ', ', $names ),
				__( 'Status', 'dos-fsbo-core' )        => $row->status,
				__( 'Signed up', 'dos-fsbo-core' )     => (string) $row->created_at,
				__( 'Confirmed', 'dos-fsbo-core' )     => (string) $row->confirmed_at,
				__( 'Last email sent', 'dos-fsbo-core' ) => (string) $row->last_sent_at,
				__( 'Emails sent', 'dos-fsbo-core' )   => (string) $row->sent_count,
				__( 'Signed up from', 'dos-fsbo-core' ) => $row->source,
			);
			$fields = array();
			foreach ( $items as $label => $value ) {
				$fields[] = array( 'name' => $label, 'value' => $value );
			}
			$data[] = array( 'group_id' => 'fsbo-alerts', 'group_label' => __( 'New-home alert subscription', 'dos-fsbo-core' ), 'item_id' => 'fsbo-alert-' . (int) $row->id, 'data' => $fields );
		}
		return array( 'data' => $data, 'done' => true );
	}

	public static function erase_data( $email ) {
		global $wpdb;
		$row     = is_email( $email ) ? self::get_by_email( $email ) : null;
		$removed = false;
		if ( $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$removed = (bool) $wpdb->delete( self::table(), array( 'id' => (int) $row->id ) );
		}
		return array( 'items_removed' => $removed, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}

	/* ---------- Admin ---------- */

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Data_Model::POST_TYPE,
			__( 'Listing alerts', 'dos-fsbo-core' ),
			__( 'Listing alerts', 'dos-fsbo-core' ),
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
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", OBJECT_K );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email LIKE %s OR name LIKE %s ORDER BY id DESC LIMIT 200", $like, $like ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 200" );
		}
		$notice = isset( $_GET['fsbo_sent'] ) ? absint( $_GET['fsbo_sent'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap"><h1>' . esc_html__( 'Listing alerts', 'dos-fsbo-core' ) . '</h1>';
		if ( $notice >= 0 ) {
			/* translators: %d: number of emails sent. */
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( _n( 'Sent %d email.', 'Sent %d emails.', $notice, 'dos-fsbo-core' ), $notice ) ) . '</p></div>';
		}
		if ( ! self::can_send() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Digests are not being sent: they need alerts switched on, a mailing address and a From email in Settings, FSBO.', 'dos-fsbo-core' ) . '</p></div>';
		}
		$parts = array();
		foreach ( array( 'active', 'pending', 'unsubscribed' ) as $status ) {
			$parts[] = esc_html( ucfirst( $status ) ) . ': ' . (int) ( isset( $counts[ $status ] ) ? $counts[ $status ]->n : 0 );
		}
		echo '<p>' . implode( ' &middot; ', $parts ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_alerts_send_now">' . wp_nonce_field( 'fsbo_alerts_send_now', '_wpnonce', true, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( "Send today's digest now", 'dos-fsbo-core' ) . '</button></p></form>';
		echo '<form method="get"><input type="hidden" name="post_type" value="' . esc_attr( Data_Model::POST_TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '"><p><input type="search" name="s" value="' . esc_attr( $search ) . '"> <button type="submit" class="button">' . esc_html__( 'Search', 'dos-fsbo-core' ) . '</button></p></form>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( 'Email', 'Name', 'Cities', 'Status', 'Signed up', 'Last sent', 'Sent', '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$names = array();
			foreach ( self::row_cities( $row ) as $term_id ) {
				$term = get_term( $term_id, Data_Model::TAXONOMY );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			echo '<tr><td>' . esc_html( $row->email ) . '</td><td>' . esc_html( $row->name ) . '</td><td>' . esc_html( implode( ', ', $names ) ) . '</td><td>' . esc_html( $row->status ) . '</td><td>' . esc_html( (string) $row->created_at ) . '</td><td>' . esc_html( (string) $row->last_sent_at ) . '</td><td>' . (int) $row->sent_count . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_alerts_delete"><input type="hidden" name="id" value="' . (int) $row->id . '">' . wp_nonce_field( 'fsbo_alerts_delete_' . (int) $row->id, '_wpnonce', true, false ) . '<button type="submit" class="button-link-delete">' . esc_html__( 'Delete', 'dos-fsbo-core' ) . '</button></form></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No subscribers yet.', 'dos-fsbo-core' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function admin_back( $args = array() ) {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'edit.php?post_type=' . Data_Model::POST_TYPE . '&page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	public static function handle_delete() {
		global $wpdb;
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'fsbo_alerts_delete_' . $id ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		self::admin_back();
	}

	public static function handle_send_now() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'fsbo_alerts_send_now' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$result = self::run_digest();
		self::admin_back( array( 'fsbo_sent' => (int) $result['sent'] ) );
	}
}
