<?php
/**
 * Agent listing watch: an owner listing here that also shows up for sale with an agent.
 *
 * A daily workflow (outside WordPress) finds agent listings at the same address, or a close match, and posts them to
 * fsbo/v1/watch/matches. For each new match the seller is asked, on the dashboard and by email, whether the home is
 * also listed with an agent. "Yes" pauses the listing (only the site owner can bring it back); "No" closes the
 * match, and for a strong match the site owner is told to double-check. No answer: a reminder on day 3 and an alert
 * to the site owner on day 7. Matches are facts only. Nothing about sellers leaves WordPress except the emails.
 *
 * Email links are signed with the plugin's own secret (fsbo_watch_secret). The link page shows a button and only a
 * POST acts, so link scanners can't answer for anyone.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Watch {

	const REASON_META = '_fsbo_paused_reason';
	const MATCH_META  = '_fsbo_paused_match';
	const REASON      = 'agent_listing';
	/** On a Zillow home the watch removed: { zpid, url, at }. The import skips it while this is set. */
	const LISTED_META = '_fsbo_agent_listed';
	const LOG_OPTION  = 'fsbo_watch_log';
	const LOG_KEEP    = 500;
	/** zillow_zpid => { agent_zpid, url, at, post_id, run }: homes the watch removed. Survives the trash being emptied. */
	const BLOCKED_OPTION = 'fsbo_watch_blocked';
	/** zillow_zpid => [ agent zpids ] the site owner said are not a reason to remove the home. */
	const EXEMPT_OPTION  = 'fsbo_watch_exempt';
	/** Complete reports a match may miss in a row before it is closed as gone. */
	const MISS_LIMIT    = 3;
	const LOG_SHOWN   = 100;
	const REMIND_DAYS = 3;
	const FLAG_DAYS   = 7;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ), 0 );
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'daily' ), 40 );
		if ( is_admin() ) {
			foreach ( array( 'pause', 'dismiss', 'resume', 'restore', 'restore_run' ) as $action ) {
				add_action( 'admin_post_fsbo_watch_' . $action, array( __CLASS__, 'handle_review_' . $action ) );
			}
		}
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_agent_matches';
	}

	/** The CREATE TABLE statement; Messages::install_tables runs it with the other tables. */
	public static function schema( $charset ) {
		return 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			listing_id bigint(20) unsigned NOT NULL,
			zpid varchar(20) NOT NULL,
			street varchar(120) NOT NULL DEFAULT '',
			unit varchar(40) NOT NULL DEFAULT '',
			city varchar(80) NOT NULL DEFAULT '',
			zip varchar(10) NOT NULL DEFAULT '',
			price bigint(20) unsigned DEFAULT NULL,
			listed_at datetime DEFAULT NULL,
			url varchar(250) NOT NULL DEFAULT '',
			strength varchar(10) NOT NULL DEFAULT 'possible',
			status varchar(12) NOT NULL DEFAULT 'open',
			created_at datetime NOT NULL,
			seller_emailed_at datetime DEFAULT NULL,
			reminded_at datetime DEFAULT NULL,
			answered_at datetime DEFAULT NULL,
			admin_flagged_at datetime DEFAULT NULL,
			misses tinyint(3) unsigned NOT NULL DEFAULT 0,
			admin_note text NOT NULL,
			token_seed char(16) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY listing_zpid (listing_id,zpid),
			KEY status (status)
		) {$charset};";
	}

	/* ---------- Rows ---------- */

	private static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function ts( $mysql ) {
		return $mysql ? (int) strtotime( $mysql . ' UTC' ) : 0;
	}

	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	private static function update( $id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/** Matches still waiting on the seller (open, or no answer after 7 days) for one listing. */
	public static function waiting_for( $listing_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE listing_id = %d AND status IN ( 'open', 'no_answer' ) ORDER BY id ASC", $listing_id ) );
	}

	/** True when the seller (or the site owner) confirmed this listing is also listed with an agent. */
	public static function confirmed_for( $listing_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE listing_id = %d AND status = 'confirmed'", $listing_id ) );
	}

	/** Count for the Review menu badge: matches the site owner may need to act on. */
	public static function badge_count() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE status IN ( 'open', 'no_answer' )" );
	}

	/** The agent listing as one line: "123 Main St Apt 4, City". */
	public static function address_line( $match ) {
		$street = trim( $match->street . ( '' !== $match->unit ? ' ' . $match->unit : '' ) );
		return trim( $street . ( '' !== $match->city ? ', ' . $match->city : '' ) );
	}

	/** What the dashboard needs for one match. The strength stays private to the site owner. */
	public static function view( $match ) {
		return array(
			'id'       => (int) $match->id,
			'address'  => self::address_line( $match ),
			'price'    => null === $match->price ? null : (int) $match->price,
			'listed'   => $match->listed_at ? wp_date( 'F j, Y', self::ts( $match->listed_at ) ) : '',
			'url'      => Zillow::valid_zillow_url( $match->url ),
		);
	}

	/** The dashboard's agent alerts for a listing's own author; the paused-for-agent flag for everyone who can see it. */
	public static function owner_payload( $post ) {
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return array( 'matches' => array(), 'paused' => false );
		}
		return array(
			'matches' => array_map( array( __CLASS__, 'view' ), self::waiting_for( $post->ID ) ),
			'paused'  => self::is_agent_paused( $post->ID ),
		);
	}

	/** The agent-listing reason is on the listing (whatever its status is right now). */
	public static function has_reason( $listing_id ) {
		return self::REASON === get_post_meta( $listing_id, self::REASON_META, true );
	}

	/** Paused because of an agent listing right now: the reason is set and the listing really is paused. */
	public static function is_agent_paused( $listing_id ) {
		return self::has_reason( $listing_id ) && Data_Model::ST_PAUSED === get_post_status( $listing_id );
	}

	/** Remove the agent-listing pause marks (the listing went live again by any route). */
	public static function clear_reason( $listing_id ) {
		delete_post_meta( $listing_id, self::REASON_META );
		delete_post_meta( $listing_id, self::MATCH_META );
	}

	/** Called when a listing's rows should go with it. */
	public static function delete_for_listing( $listing_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( self::table(), array( 'listing_id' => (int) $listing_id ) );
	}

	/* ---------- Block and exempt lists ---------- */

	private static function option_array( $name ) {
		$value = get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}

	public static function blocked() {
		return self::option_array( self::BLOCKED_OPTION );
	}

	/** True when the watch removed this Zillow home and the site owner has not brought it back. */
	public static function is_blocked( $zpid ) {
		$blocked = self::blocked();
		return isset( $blocked[ (string) $zpid ] );
	}

	private static function is_exempt( $zillow_zpid, $agent_zpid ) {
		$exempt = self::option_array( self::EXEMPT_OPTION );
		return isset( $exempt[ (string) $zillow_zpid ] ) && in_array( (string) $agent_zpid, array_map( 'strval', (array) $exempt[ (string) $zillow_zpid ] ), true );
	}

	/* ---------- Signed links ---------- */

	private static function secret() {
		$secret = get_option( 'fsbo_watch_secret' );
		if ( ! is_string( $secret ) || strlen( $secret ) < 64 ) {
			$secret = wp_generate_password( 64, true, true );
			update_option( 'fsbo_watch_secret', $secret, false );
		}
		return $secret;
	}

	private static function token( $match, $answer ) {
		return '' === (string) $match->token_seed ? '' : substr( hash_hmac( 'sha256', (int) $match->id . '|' . $match->token_seed . '|' . $answer, self::secret() ), 0, 32 );
	}

	private static function link( $match, $answer ) {
		return add_query_arg(
			array(
				'fsbo_watch' => $answer,
				'id'         => (int) $match->id,
				't'          => self::token( $match, $answer ),
			),
			home_url( '/' )
		);
	}

	/* ---------- Log ---------- */

	/** One line in the history of everything the watch did (newest first, capped). */
	public static function log( $type, $listing_id, $address, $url = '', $strength = '', $run = '' ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'at'         => time(),
				'type'       => $type,
				'listing_id' => (int) $listing_id,
				'address'    => (string) $address,
				'url'        => (string) $url,
				'strength'   => (string) $strength,
				'run'        => (string) $run,
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_KEEP ), false );
	}

	/** The log row for a match event. */
	private static function log_match( $type, $match ) {
		self::log( $type, $match->listing_id, Repository::address_text( $match->listing_id ), $match->url, $match->strength );
	}

	/* ---------- Routes ---------- */

	public static function register_routes() {
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/watch/listings',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'route_listings' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/watch/matches',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_matches' ),
				'permission_callback' => array( Zillow::class, 'can_import' ),
				'args'                => array(
					'complete' => array( 'type' => 'boolean', 'description' => 'True when every ZIP was searched: open matches that are no longer reported are closed.' ),
					'results'  => array( 'type' => 'array', 'required' => true, 'description' => 'Per owner listing: listingId and matches (zpid, street, unit, city, zip, price, listedAt, url, strength).' ),
				),
			)
		);
		register_rest_route(
			Rest::NAMESPACE_V1,
			'/my/listings/(?P<id>\d+)/agent-match/(?P<mid>\d+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'route_answer' ),
				'permission_callback' => array( Rest::class, 'is_owner' ),
				'args'                => array(
					'answer' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'confirm', 'deny' ) ),
				),
			)
		);
	}

	/**
	 * Live listings with their address and first-live time, owner listings first, then Zillow homes. No seller data.
	 * Each: { id, street, unit, city, zip, liveAt, source: owner|zillow, zpid } (zpid is empty for owner listings).
	 */
	public static function route_listings() {
		$base = array(
			'post_type'      => Data_Model::POST_TYPE,
			'post_status'    => Data_Model::live_statuses(),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		$owner  = get_posts( $base + array( 'meta_query' => Zillow::not_zillow_meta_query() ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$zillow = get_posts( $base + array( 'meta_query' => array( array( 'key' => Fields::meta_key( 'source' ), 'value' => 'zillow' ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$out    = array();
		foreach ( array_merge( $owner, $zillow ) as $id ) {
			$live  = (int) get_post_meta( $id, Alerts::FIRST_LIVE, true );
			$is_z  = Zillow::is_zillow( $id );
			$out[] = array(
				'id'     => (int) $id,
				'street' => (string) Repository::get_field( $id, 'street' ),
				'unit'   => (string) Repository::get_field( $id, 'unit' ),
				'city'   => (string) Repository::get_field( $id, 'city' ),
				'zip'    => (string) Repository::get_field( $id, 'zip' ),
				'liveAt' => gmdate( 'c', $live ? $live : (int) get_post_time( 'U', true, $id ) ),
				'source' => $is_z ? 'zillow' : 'owner',
				'zpid'   => $is_z ? (string) Repository::get_field( $id, 'zpid' ) : '',
			);
		}
		return rest_ensure_response( $out );
	}

	public static function route_matches( \WP_REST_Request $request ) {
		global $wpdb;
		$body     = $request->get_json_params();
		$results  = is_array( $body ) && isset( $body['results'] ) && is_array( $body['results'] ) ? $body['results'] : array();
		$complete = is_array( $body ) && ! empty( $body['complete'] );
		$force    = is_array( $body ) && ! empty( $body['force'] ) && rest_sanitize_boolean( $body['force'] );
		$count    = array( 'created' => 0, 'updated' => 0, 'reopened' => 0, 'skipped' => 0, 'closed' => 0, 'removed' => 0, 'removed_ignored' => 0 );

		// Zillow homes first: count the ones that qualify, and only remove them when that number is believable.
		$hits = array();
		foreach ( $results as $result ) {
			$listing = is_array( $result ) && isset( $result['listingId'] ) ? Repository::listing( absint( $result['listingId'] ) ) : null;
			if ( $listing && Zillow::is_zillow( $listing ) && in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
				$hit = self::zillow_hit( $listing, isset( $result['matches'] ) && is_array( $result['matches'] ) ? $result['matches'] : array() );
				if ( $hit ) {
					$hits[] = array( $listing, $hit );
				}
			}
		}
		$live_zillow = Zillow::live_count();
		if ( $hits && ! $force && count( $hits ) > max( 5, (int) ceil( $live_zillow * 0.2 ) ) ) {
			// Something is wrong upstream (a bad feed, a matching bug): remove nothing and tell the site owner, once a day.
			$count['removed_ignored'] = count( $hits );
			$hits                     = array();
			$day_key                  = 'fsbo_watch_breaker_' . gmdate( 'Ymd' );
			if ( ! get_transient( $day_key ) ) {
				set_transient( $day_key, 1, DAY_IN_SECONDS );
				Mailer::send(
					Mailer::admin_email(),
					__( 'Agent listing watch: too many Zillow homes to remove', 'dos-fsbo-core' ),
					array(
						sprintf( /* translators: 1: number of homes. 2: number of live Zillow homes. */ __( 'The watch wanted to remove %1$d of %2$d live Zillow homes at once. That is more than a normal day, so nothing was removed.', 'dos-fsbo-core' ), $count['removed_ignored'], $live_zillow ),
						'',
						'Check the workflow run. If the matches are right, run it again with "force": true.',
						'',
						Review_Page::url(),
					)
				);
			}
		}
		$run = count( $hits ) > 1 ? wp_generate_password( 10, false ) : '';
		foreach ( $hits as $pair ) {
			self::remove_zillow( $pair[0], $pair[1], $run );
			++$count['removed'];
		}

		foreach ( $results as $result ) {
			$listing = is_array( $result ) && isset( $result['listingId'] ) ? Repository::listing( absint( $result['listingId'] ) ) : null;
			if ( ! $listing || ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
				// A Zillow home removed above is already counted; anything else unusable is skipped.
				if ( ! $listing || ! Zillow::is_zillow( $listing ) ) {
					++$count['skipped'];
				}
				continue;
			}
			if ( Zillow::is_zillow( $listing ) ) {
				continue;
			}
			$seen = array();
			foreach ( isset( $result['matches'] ) && is_array( $result['matches'] ) ? $result['matches'] : array() as $m ) {
				$clean = self::clean_match( $m );
				if ( ! $clean ) {
					++$count['skipped'];
					continue;
				}
				$seen[] = $clean['zpid'];
				$row    = self::find( $listing->ID, $clean['zpid'] );
				if ( $row ) {
					// A match the seller or the site owner closed is never raised again.
					if ( in_array( $row->status, array( 'denied', 'dismissed' ), true ) ) {
						++$count['skipped'];
						continue;
					}
					if ( 'gone' === $row->status ) {
						// It came back: open again, with no new email and the original dates.
						self::update( $row->id, $clean + array( 'status' => 'open', 'misses' => 0 ) );
						++$count['reopened'];
						continue;
					}
					self::update( $row->id, $clean + array( 'misses' => 0 ) );
					++$count['updated'];
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$inserted = $wpdb->insert( self::table(), $clean + array( 'listing_id' => $listing->ID, 'status' => 'open', 'created_at' => self::now(), 'admin_note' => '', 'token_seed' => wp_generate_password( 16, false ) ) );
				$row      = 1 === (int) $inserted ? self::find( $listing->ID, $clean['zpid'] ) : null;
				if ( $row ) {
					++$count['created'];
					self::notify_new( $row, $listing );
				}
			}
			if ( $complete ) {
				// Not in a complete report: count the miss. Only after several in a row is it closed, and as "gone",
				// not "dismissed", so it can come back. A match nobody answered is never closed this way.
				foreach ( self::waiting_for( $listing->ID ) as $row ) {
					if ( 'open' !== $row->status || in_array( (string) $row->zpid, $seen, true ) ) {
						continue;
					}
					$misses = (int) $row->misses + 1;
					if ( $misses >= self::MISS_LIMIT ) {
						self::update( $row->id, array( 'status' => 'gone', 'misses' => $misses ) );
						self::log_match( 'auto_closed', $row );
						++$count['closed'];
					} else {
						self::update( $row->id, array( 'misses' => $misses ) );
					}
				}
			}
		}
		return rest_ensure_response( $count );
	}

	/**
	 * The first reported match that takes a Zillow home down: its own zpid, or a strong address match.
	 * Only well-formed matches count (strength strong or possible), and not a pair the site owner exempted.
	 */
	private static function zillow_hit( $listing, array $matches ) {
		$own = (string) Repository::get_field( $listing->ID, 'zpid' );
		foreach ( $matches as $m ) {
			$clean = self::clean_match( $m );
			if ( ! $clean || self::is_exempt( $own, $clean['zpid'] ) ) {
				continue;
			}
			if ( ( '' !== $own && $clean['zpid'] === $own ) || 'strong' === $clean['strength'] ) {
				return $clean;
			}
		}
		return null;
	}

	/** Trash the home, remember why (so the import leaves it off), clear the caches, log it. No emails, no match row. */
	private static function remove_zillow( $listing, array $hit, $run = '' ) {
		$address = Repository::address_text( $listing->ID );
		$zpid    = (string) Repository::get_field( $listing->ID, 'zpid' );
		$entry   = array(
			'agent_zpid' => $hit['zpid'],
			'url'        => $hit['url'],
			'at'         => time(),
			'post_id'    => (int) $listing->ID,
			'run'        => (string) $run,
		);
		// Kept in an option as well as on the post: post meta goes when WordPress empties the trash.
		$blocked          = self::blocked();
		$blocked[ $zpid ] = $entry;
		update_option( self::BLOCKED_OPTION, $blocked, false );
		update_post_meta( $listing->ID, self::LISTED_META, array( 'zpid' => $zpid, 'url' => $hit['url'], 'at' => $entry['at'] ) );
		wp_trash_post( $listing->ID );
		Zillow::purge_all();
		self::log( 'zillow_removed', $listing->ID, $address, $hit['url'], $hit['strength'], $run );
	}

	private static function find( $listing_id, $zpid ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE listing_id = %d AND zpid = %s', $listing_id, $zpid ) );
	}

	/** One reported match, reduced to the columns we keep; null when it is unusable. */
	private static function clean_match( $m ) {
		if ( ! is_array( $m ) ) {
			return null;
		}
		$zpid     = isset( $m['zpid'] ) && is_scalar( $m['zpid'] ) ? preg_replace( '/\D/', '', (string) $m['zpid'] ) : '';
		$strength = isset( $m['strength'] ) ? $m['strength'] : '';
		if ( '' === $zpid || strlen( $zpid ) > 20 || ! in_array( $strength, array( 'strong', 'possible' ), true ) ) {
			return null;
		}
		$text   = static function ( $key, $max ) use ( $m ) {
			return isset( $m[ $key ] ) && is_scalar( $m[ $key ] ) ? mb_substr( sanitize_text_field( (string) $m[ $key ] ), 0, $max ) : '';
		};
		$listed = isset( $m['listedAt'] ) && is_string( $m['listedAt'] ) ? strtotime( $m['listedAt'] ) : false;
		$url    = isset( $m['url'] ) && is_string( $m['url'] ) ? Zillow::valid_zillow_url( $m['url'] ) : '';
		return array(
			'zpid'      => $zpid,
			'street'    => $text( 'street', 120 ),
			'unit'      => $text( 'unit', 40 ),
			'city'      => $text( 'city', 80 ),
			'zip'       => $text( 'zip', 10 ),
			'price'     => isset( $m['price'] ) && is_numeric( $m['price'] ) && (float) $m['price'] > 0 ? (int) $m['price'] : null,
			'listed_at' => $listed ? gmdate( 'Y-m-d H:i:s', $listed ) : null,
			'url'       => '' !== $url ? $url : Zillow::zillow_url( $zpid ),
			'strength'  => $strength,
		);
	}

	/* ---------- Answers ---------- */

	/**
	 * Apply the seller's answer.
	 *
	 * @param object $match  Match row.
	 * @param string $answer confirm | deny.
	 * @return true|\WP_Error
	 */
	public static function answer( $match, $answer ) {
		if ( ! in_array( $match->status, array( 'open', 'no_answer' ), true ) ) {
			return new \WP_Error( 'fsbo_watch_closed', __( 'That question was already answered.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$listing = Repository::listing( $match->listing_id );
		if ( ! $listing ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Listing not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		// One answer wins: the row changes only if it is still waiting.
		if ( ! self::close_waiting( $match->id, 'confirm' === $answer ? 'confirmed' : 'denied' ) ) {
			return new \WP_Error( 'fsbo_watch_closed', __( 'That question was already answered.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		if ( 'confirm' === $answer ) {
			$paused = self::pause( $listing, $match );
			self::log_match( 'owner_confirmed', $match );
			self::dismiss_others( $match );
			Mailer::send(
				Mailer::admin_email(),
				/* translators: %s: street address. */
				sprintf( __( '%s confirmed listed with an agent', 'dos-fsbo-core' ), (string) Repository::get_field( $listing->ID, 'street' ) ),
				array(
					sprintf( /* translators: %s: street address. */ $paused ? __( '%s confirmed listed with an agent. The listing was paused.', 'dos-fsbo-core' ) : __( '%s confirmed listed with an agent. The listing was not live, so nothing was paused.', 'dos-fsbo-core' ), Repository::address_text( $listing->ID ) ),
					'',
					'Agent listing: ' . self::address_line( $match ) . ' (' . $match->strength . ' match)',
					'Zillow: ' . $match->url,
					'',
					'Only you can bring it back: ' . Review_Page::url( $listing->ID ),
				)
			);
			return true;
		}
		self::log_match( 'owner_denied', $match );
		if ( 'strong' === $match->strength ) {
			$seller = get_userdata( (int) $listing->post_author );
			Mailer::send(
				Mailer::admin_email(),
				sprintf( /* translators: %s: street address. */ __( 'Please double-check: %s', 'dos-fsbo-core' ), (string) Repository::get_field( $listing->ID, 'street' ) ),
				array(
					sprintf(
						/* translators: 1: seller name. 2: agent listing address. 3: owner listing address. */
						__( '%1$s says %2$s is not their home (%3$s). Strong address match; please double-check.', 'dos-fsbo-core' ),
						$seller ? $seller->display_name : __( 'The seller', 'dos-fsbo-core' ),
						self::address_line( $match ),
						Repository::address_text( $listing->ID )
					),
					'',
					'Zillow: ' . $match->url,
					'',
					'Review it: ' . Review_Page::url( $listing->ID ),
				)
			);
		}
		return true;
	}

	/** Set a waiting row to its final status in one conditional UPDATE; false when someone else got there first. */
	private static function close_waiting( $id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = %s, answered_at = %s WHERE id = %d AND status IN ( 'open', 'no_answer' )", $status, self::now(), (int) $id ) );
		return 1 === (int) $n;
	}

	/** After a confirm: the listing's other waiting matches have nothing left to ask. */
	private static function dismiss_others( $match ) {
		foreach ( self::waiting_for( $match->listing_id ) as $other ) {
			if ( (int) $other->id !== (int) $match->id && self::close_waiting( $other->id, 'dismissed' ) ) {
				self::log_match( 'auto_dismissed', $other );
			}
		}
	}

	/**
	 * Pause a live listing because it is listed with an agent. Only the site owner can bring it back. A listing that
	 * is not live right now (pending, draft, sold...) is left as it is and gets no pause marks.
	 *
	 * @return bool True when the listing was paused.
	 */
	private static function pause( $listing, $match ) {
		if ( ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
			return false;
		}
		wp_update_post( array( 'ID' => $listing->ID, 'post_status' => Data_Model::ST_PAUSED ) );
		update_post_meta( $listing->ID, self::REASON_META, self::REASON );
		update_post_meta( $listing->ID, self::MATCH_META, (int) $match->id );
		return true;
	}

	public static function route_answer( \WP_REST_Request $request ) {
		$listing = get_post( (int) $request['id'] );
		$match   = self::get( (int) $request['mid'] );
		// Only the listing's own seller answers for it; a moderator uses the Review screen.
		if ( ! $match || (int) $match->listing_id !== (int) $listing->ID || (int) $listing->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		$done = self::answer( $match, (string) $request['answer'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return rest_ensure_response( Repository::owner_view( get_post( $listing->ID ) ) );
	}

	/* ---------- Emails ---------- */

	private static function facts_lines( $match ) {
		$lines = array( 'Agent listing: ' . self::address_line( $match ) );
		if ( $match->listed_at ) {
			$lines[] = 'Listed: ' . wp_date( 'F j, Y', self::ts( $match->listed_at ) );
		}
		if ( null !== $match->price ) {
			$lines[] = 'Price: $' . number_format_i18n( (int) $match->price );
		}
		$lines[] = 'See it on Zillow: ' . $match->url;
		return $lines;
	}

	private static function seller_email( $match, $listing, $reminder = false ) {
		$to = Mailer::seller_email( $listing );
		if ( '' === $to ) {
			return false;
		}
		$street = (string) Repository::get_field( $listing->ID, 'street' );
		return Mailer::send(
			$to,
			( $reminder ? 'Reminder: ' : '' ) . sprintf( 'Is your home at %s also listed with an agent?', $street ),
			array_merge(
				array( 'We found a home for sale with a real estate agent that looks like your listing at ' . Repository::address_text( $listing->ID ) . '.', '' ),
				self::facts_lines( $match ),
				array(
					'',
					"Yes, that's my home (we'll pause your listing here): " . self::link( $match, 'yes' ),
					"No, that's not my home: " . self::link( $match, 'no' ),
					'',
					'Questions? Reply to this email or use the contact form.',
				)
			)
		);
	}

	private static function notify_new( $match, $listing ) {
		if ( self::seller_email( $match, $listing ) ) {
			self::update( $match->id, array( 'seller_emailed_at' => self::now() ) );
		}
		self::log_match( 'owner_flagged', $match );
		Mailer::send(
			Mailer::admin_email(),
			sprintf( /* translators: %s: street address. */ __( 'Agent listing found for %s', 'dos-fsbo-core' ), (string) Repository::get_field( $listing->ID, 'street' ) ),
			array_merge(
				array( 'An owner listing here also appears to be listed with an agent (' . $match->strength . ' match).', '', 'Owner listing: ' . Repository::address_text( $listing->ID ) ),
				self::facts_lines( $match ),
				array( '', 'The seller was asked to confirm or deny. Review it: ' . Review_Page::url( $listing->ID ) )
			)
		);
	}

	/* ---------- Daily reminders ---------- */

	/** Day 3: remind the seller. Day 7: mark no answer and tell the site owner. The listing stays live. */
	public static function daily() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE status = 'open'" );
		foreach ( $rows as $row ) {
			$age     = time() - self::ts( $row->created_at );
			$listing = Repository::listing( $row->listing_id );
			// Nothing to say about a listing that is not live (paused, sold, expired): no reminder, no day-7 alert.
			if ( ! $listing || ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
				continue;
			}
			if ( $age >= self::FLAG_DAYS * DAY_IN_SECONDS ) {
				self::update( $row->id, array( 'status' => 'no_answer', 'admin_flagged_at' => self::now() ) );
				self::log_match( 'no_answer', $row );
				Mailer::send(
					Mailer::admin_email(),
					sprintf( /* translators: %s: street address. */ __( 'No answer in 7 days: %s', 'dos-fsbo-core' ), (string) Repository::get_field( $listing->ID, 'street' ) ),
					array_merge(
						array( 'The seller of ' . Repository::address_text( $listing->ID ) . ' has not answered whether the home is listed with an agent (' . $row->strength . ' match). The listing is still live.', '' ),
						self::facts_lines( $row ),
						array( '', 'Decide: ' . Review_Page::url( $listing->ID ) )
					)
				);
			} elseif ( $age >= self::REMIND_DAYS * DAY_IN_SECONDS && empty( $row->reminded_at ) ) {
				self::update( $row->id, array( 'reminded_at' => self::now() ) );
				self::seller_email( $row, $listing, true );
			}
		}
	}

	/* ---------- The email link page ---------- */

	public static function maybe_handle_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['fsbo_watch'] ) ) {
			return;
		}
		$answer = sanitize_key( wp_unslash( $_GET['fsbo_watch'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $answer, array( 'yes', 'no' ), true ) ) {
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
		$match = $id && preg_match( '/^[a-f0-9]{32}$/', $token ) ? self::get( $id ) : null;
		if ( ! $match || '' === self::token( $match, $answer ) || ! hash_equals( self::token( $match, $answer ), $token ) ) {
			$bucket = 'alert_bad:' . Security::ip_hash();
			if ( Security::over( $bucket, 20 ) ) {
				Alerts::page( 429, __( 'Too many tries', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Please wait a little and try again.', 'dos-fsbo-core' ) . '</p>' );
			}
			Security::hit( $bucket, 20, HOUR_IN_SECONDS );
			Alerts::page( 400, __( 'Link not valid', 'dos-fsbo-core' ), '<p>' . esc_html__( 'This link is not valid or has expired.', 'dos-fsbo-core' ) . '</p>' );
		}
		if ( ! in_array( $match->status, array( 'open', 'no_answer' ), true ) ) {
			Alerts::page( 200, __( 'Already answered', 'dos-fsbo-core' ), '<p>' . esc_html__( 'Thanks, this question was already answered.', 'dos-fsbo-core' ) . '</p>' );
		}
		$listing = Repository::listing( $match->listing_id );
		$where   = $listing ? Repository::address_text( $listing->ID ) : '';
		if ( ! $post ) {
			// A GET only shows a button, so a link scanner can't answer for anyone.
			$yes = 'yes' === $answer;
			Alerts::page(
				200,
				$yes ? __( 'Confirm: also listed with an agent', 'dos-fsbo-core' ) : __( 'Confirm: not my home', 'dos-fsbo-core' ),
				'<p>' . esc_html( sprintf( /* translators: 1: agent listing address. 2: owner listing address. */ __( 'Agent listing: %1$s. Your listing here: %2$s.', 'dos-fsbo-core' ), self::address_line( $match ), $where ) ) . '</p>'
				. '<p>' . esc_html( $yes ? __( "Pressing the button says that's your home and pauses your listing here.", 'dos-fsbo-core' ) : __( "Pressing the button says that's not your home.", 'dos-fsbo-core' ) ) . '</p>'
				. '<form method="post" action="' . esc_url( self::link( $match, $answer ) ) . '"><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html( $yes ? __( "Yes, that's my home", 'dos-fsbo-core' ) : __( "No, that's not my home", 'dos-fsbo-core' ) ) . '</button></form>'
			);
		}
		$done = self::answer( $match, 'yes' === $answer ? 'confirm' : 'deny' );
		if ( is_wp_error( $done ) ) {
			Alerts::page( 409, __( 'Already answered', 'dos-fsbo-core' ), '<p>' . esc_html( $done->get_error_message() ) . '</p>' );
		}
		Alerts::page(
			200,
			__( 'Thank you', 'dos-fsbo-core' ),
			'<p>' . esc_html( 'yes' === $answer
				? __( 'Your listing is paused because the home is listed with an agent. Contact us if that changes.', 'dos-fsbo-core' )
				: __( "Thanks. We've noted that's not your home.", 'dos-fsbo-core' ) ) . '</p>'
		);
	}

	/* ---------- The site owner's side (Listings > Review) ---------- */

	/** Matches the Review screen lists: waiting ones, and recent confirmed or strong-denied ones. */
	public static function review_rows() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status IN ( 'open', 'no_answer' ) OR ( status = 'confirmed' AND answered_at > %s ) OR ( status = 'denied' AND strength = 'strong' AND answered_at > %s ) ORDER BY FIELD( status, 'no_answer', 'open', 'confirmed', 'denied' ), id DESC LIMIT 200", $cutoff, $cutoff ) );
	}

	/** The Review screen's watch sections: the matches that need a decision, then the history. */
	public static function render_review() {
		self::render_matches();
		self::render_paused();
		self::render_log();
	}

	/** Every listing that is paused for an agent listing right now, however old the match: each can be resumed here. */
	private static function render_paused() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => Data_Model::ST_PAUSED,
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( array( 'key' => self::REASON_META, 'value' => self::REASON ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		if ( ! $ids ) {
			return;
		}
		echo '<div class="fsbo-rv-watch"><h2>' . esc_html__( 'Paused for an agent listing', 'dos-fsbo-core' ) . '</h2><table class="widefat striped"><tbody>';
		foreach ( $ids as $id ) {
			$edit = get_edit_post_link( $id );
			echo '<tr><td>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( Repository::address_text( $id ) ) . '</a>' : esc_html( Repository::address_text( $id ) ) ) . '</td><td>';
			self::review_button( 'resume', $id, __( 'Resume listing', 'dos-fsbo-core' ), 'listing' );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function render_log() {
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) || ! $log ) {
			return;
		}
		$types = array(
			'zillow_removed'  => __( 'Zillow home removed', 'dos-fsbo-core' ),
			'owner_flagged'   => __( 'Owner listing flagged', 'dos-fsbo-core' ),
			'owner_confirmed' => __( 'Seller confirmed', 'dos-fsbo-core' ),
			'owner_denied'    => __( 'Seller denied', 'dos-fsbo-core' ),
			'no_answer'       => __( 'No answer in 7 days', 'dos-fsbo-core' ),
			'admin_paused'    => __( 'You paused it', 'dos-fsbo-core' ),
			'admin_dismissed' => __( 'You marked it not a match', 'dos-fsbo-core' ),
			'admin_resumed'   => __( 'You resumed it', 'dos-fsbo-core' ),
			'auto_closed'     => __( 'Closed: no longer reported', 'dos-fsbo-core' ),
			'auto_dismissed'  => __( 'Closed when the listing was paused', 'dos-fsbo-core' ),
			'zillow_restored' => __( 'Zillow home brought back', 'dos-fsbo-core' ),
		);
		echo '<div class="fsbo-rv-watch"><h2>' . esc_html__( 'Agent listing log', 'dos-fsbo-core' ) . '</h2>';
		// One run that took down several homes can be undone in one click.
		$runs = array();
		foreach ( self::blocked() as $entry ) {
			if ( ! empty( $entry['run'] ) ) {
				$runs[ $entry['run'] ] = ( isset( $runs[ $entry['run'] ] ) ? $runs[ $entry['run'] ] : 0 ) + 1;
			}
		}
		foreach ( $runs as $run => $n ) {
			if ( $n >= 2 && current_user_can( 'edit_others_fsbo_listings' ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px"><input type="hidden" name="action" value="fsbo_watch_restore_run"><input type="hidden" name="run" value="' . esc_attr( $run ) . '">' . wp_nonce_field( 'fsbo_watch_restore_run_' . $run, '_wpnonce', true, false ) . '<button type="submit" class="button">' . esc_html( sprintf( /* translators: %d: number of homes. */ __( 'Bring back all from this run (%d homes)', 'dos-fsbo-core' ), $n ) ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( 'When', 'Event', 'Listing', 'Agent listing', 'Match', '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $log, 0, self::LOG_SHOWN ) as $entry ) {
			$lid  = (int) $entry['listing_id'];
			$type = isset( $entry['type'] ) ? (string) $entry['type'] : '';
			echo '<tr><td>' . esc_html( wp_date( 'M j, Y g:i a', (int) $entry['at'] ) ) . '</td><td>' . esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ) . '</td>';
			echo '<td>' . esc_html( (string) $entry['address'] ) . '</td>';
			$url = isset( $entry['url'] ) ? Zillow::valid_zillow_url( $entry['url'] ) : '';
			echo '<td>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'View it on Zillow ↗', 'dos-fsbo-core' ) . '</a>' : '' ) . '</td>';
			echo '<td>' . esc_html( 'strong' === $entry['strength'] ? __( 'Strong', 'dos-fsbo-core' ) : ( 'possible' === $entry['strength'] ? __( 'Possible', 'dos-fsbo-core' ) : '' ) ) . '</td><td>';
			// Bring back: only while the home is still marked.
			if ( 'zillow_removed' === $type && $lid && ( self::is_blocked( (string) get_post_meta( $lid, Fields::meta_key( 'zpid' ), true ) ) || get_post_meta( $lid, self::LISTED_META, true ) ) && current_user_can( 'edit_others_fsbo_listings' ) ) {
				self::review_button( 'restore', $lid, __( 'Bring back', 'dos-fsbo-core' ), 'listing' );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function render_matches() {
		$rows = self::review_rows();
		if ( ! $rows ) {
			return;
		}
		$labels = array(
			'open'      => __( 'Waiting for the seller', 'dos-fsbo-core' ),
			'no_answer' => __( 'No answer', 'dos-fsbo-core' ),
			'confirmed' => __( 'Confirmed: paused', 'dos-fsbo-core' ),
			'denied'    => __( 'Denied (strong match)', 'dos-fsbo-core' ),
		);
		echo '<div class="fsbo-rv-watch"><h2>' . esc_html__( 'Agent listing matches', 'dos-fsbo-core' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( 'Listing', 'Agent listing', 'Match', 'Status', 'Dates', '' ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$lid   = (int) $row->listing_id;
			$title = Repository::address_text( $lid ) ?: get_the_title( $lid );
			$edit  = get_edit_post_link( $lid );
			echo '<tr><td>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</td>';
			echo '<td>' . esc_html( self::address_line( $row ) ) . ( null !== $row->price ? ' &middot; $' . esc_html( number_format_i18n( (int) $row->price ) ) : '' ) . '<br><a href="' . esc_url( Zillow::valid_zillow_url( $row->url ) ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'View it on Zillow ↗', 'dos-fsbo-core' ) . '</a></td>';
			echo '<td>' . esc_html( 'strong' === $row->strength ? __( 'Strong', 'dos-fsbo-core' ) : __( 'Possible', 'dos-fsbo-core' ) ) . '</td>';
			$label = isset( $labels[ $row->status ] ) ? $labels[ $row->status ] : $row->status;
			if ( 'confirmed' === $row->status && ! self::is_agent_paused( $lid ) ) {
				// Resumed by the site owner (or no longer paused for another reason).
				$label = __( 'Confirmed: not paused now', 'dos-fsbo-core' );
			}
			echo '<td>' . esc_html( $label ) . '</td>';
			$dates = array( sprintf( /* translators: %s: date. */ __( 'Found %s', 'dos-fsbo-core' ), wp_date( 'M j', self::ts( $row->created_at ) ) ) );
			if ( $row->listed_at ) {
				$dates[] = sprintf( /* translators: %s: date. */ __( 'Listed %s', 'dos-fsbo-core' ), wp_date( 'M j, Y', self::ts( $row->listed_at ) ) );
			}
			if ( $row->answered_at ) {
				$dates[] = sprintf( /* translators: %s: date. */ __( 'Answered %s', 'dos-fsbo-core' ), wp_date( 'M j', self::ts( $row->answered_at ) ) );
			}
			echo '<td>' . esc_html( implode( ' · ', $dates ) ) . '</td><td>';
			$paused = self::is_agent_paused( $lid );
			if ( in_array( $row->status, array( 'open', 'no_answer' ), true ) ) {
				self::review_button( 'pause', $row->id, __( 'Pause listing', 'dos-fsbo-core' ) );
				self::review_button( 'dismiss', $row->id, __( 'Not a match', 'dos-fsbo-core' ) );
			}
			if ( $paused ) {
				self::review_button( 'resume', $lid, __( 'Resume listing', 'dos-fsbo-core' ), 'listing' );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function review_button( $action, $id, $label, $field = 'match' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 4px 4px 0"><input type="hidden" name="action" value="fsbo_watch_' . esc_attr( $action ) . '"><input type="hidden" name="' . esc_attr( $field ) . '" value="' . (int) $id . '">' . wp_nonce_field( 'fsbo_watch_' . $action . '_' . (int) $id, '_wpnonce', true, false ) . '<button type="submit" class="button">' . esc_html( $label ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private static function review_guard( $action, $field ) {
		$id = isset( $_POST[ $field ] ) ? absint( $_POST[ $field ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'fsbo_watch_' . $action . '_' . $id );
		if ( ! current_user_can( 'publish_fsbo_listings' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		return $id;
	}

	private static function review_back( $state, $listing_id ) {
		wp_safe_redirect( Review_Page::url( 0, array( 'fsbo_review' => $state, 'decided' => (int) $listing_id ) ) );
		exit;
	}

	/** "Pause listing": the same as the seller confirming. */
	public static function handle_review_pause() {
		$match = self::get( self::review_guard( 'pause', 'match' ) );
		if ( ! $match || ! self::close_waiting( $match->id, 'confirmed' ) ) {
			wp_safe_redirect( Review_Page::url( 0, array( 'fsbo_review' => 'error', 'fsbo_error' => __( 'That match is not waiting any more.', 'dos-fsbo-core' ) ) ) );
			exit;
		}
		$listing = Repository::listing( $match->listing_id );
		$paused  = $listing ? self::pause( $listing, $match ) : false;
		self::log_match( 'admin_paused', $match );
		self::dismiss_others( $match );
		self::review_back( $paused ? 'watch_pause' : 'watch_pause_none', $match->listing_id );
	}

	/** "Not a match": closes the match and clears the seller's alert. */
	public static function handle_review_dismiss() {
		$match = self::get( self::review_guard( 'dismiss', 'match' ) );
		if ( $match && self::close_waiting( $match->id, 'dismissed' ) ) {
			self::log_match( 'admin_dismissed', $match );
		}
		self::review_back( 'watch_dismiss', $match ? $match->listing_id : 0 );
	}

	/**
	 * Take a Zillow home off the block list so the import can restore it, and exempt the agent listing that caused
	 * the removal so the watch does not remove the home again tomorrow.
	 *
	 * @return bool True when the home was blocked.
	 */
	private static function restore_zillow( $post_id ) {
		$listing = Repository::listing( $post_id );
		if ( ! $listing || ! Zillow::is_zillow( $listing ) ) {
			return false;
		}
		$zpid    = (string) Repository::get_field( $post_id, 'zpid' );
		$blocked = self::blocked();
		$entry   = isset( $blocked[ $zpid ] ) ? $blocked[ $zpid ] : null;
		$mark    = get_post_meta( $post_id, self::LISTED_META, true );
		if ( ! $entry && ! $mark ) {
			return false;
		}
		unset( $blocked[ $zpid ] );
		update_option( self::BLOCKED_OPTION, $blocked, false );
		delete_post_meta( $post_id, self::LISTED_META );
		$agent = $entry && ! empty( $entry['agent_zpid'] ) ? (string) $entry['agent_zpid'] : '';
		if ( '' !== $agent ) {
			$exempt            = self::option_array( self::EXEMPT_OPTION );
			$exempt[ $zpid ]   = array_values( array_unique( array_merge( isset( $exempt[ $zpid ] ) ? (array) $exempt[ $zpid ] : array(), array( $agent ) ) ) );
			update_option( self::EXEMPT_OPTION, $exempt, false );
		}
		$url = $entry && ! empty( $entry['url'] ) ? $entry['url'] : ( is_array( $mark ) && isset( $mark['url'] ) ? $mark['url'] : '' );
		self::log( 'zillow_restored', $post_id, Repository::address_text( $post_id ), $url );
		return true;
	}

	/** "Bring back": one Zillow home. */
	public static function handle_review_restore() {
		$id = isset( $_POST['listing'] ) ? absint( $_POST['listing'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'fsbo_watch_restore_' . $id );
		if ( ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		self::restore_zillow( $id );
		self::review_back( 'watch_restore', $id );
	}

	/** "Bring back all from this run": every home one watch run removed. */
	public static function handle_review_restore_run() {
		$run = isset( $_POST['run'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', wp_unslash( $_POST['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'fsbo_watch_restore_run_' . $run );
		if ( ! current_user_can( 'edit_others_fsbo_listings' ) || '' === $run ) {
			wp_die( esc_html__( 'You cannot do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$n = 0;
		foreach ( self::blocked() as $entry ) {
			if ( isset( $entry['run'] ) && $entry['run'] === $run && self::restore_zillow( (int) $entry['post_id'] ) ) {
				++$n;
			}
		}
		wp_safe_redirect( Review_Page::url( 0, array( 'fsbo_review' => 'watch_restore_run', 'decided' => 0, 'n' => $n ) ) );
		exit;
	}

	/** "Resume listing": clears the agent-listing reason, and sets the listing live again only when it is paused. */
	public static function handle_review_resume() {
		$id      = self::review_guard( 'resume', 'listing' );
		$listing = Repository::listing( $id );
		if ( ! $listing || ! self::has_reason( $id ) ) {
			self::review_back( 'watch_resume_none', $id );
		}
		$was_paused = Data_Model::ST_PAUSED === $listing->post_status;
		self::clear_reason( $id );
		if ( $was_paused ) {
			wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		}
		self::log( 'admin_resumed', $id, Repository::address_text( $id ) );
		self::review_back( $was_paused ? 'watch_resume' : 'watch_resume_cleared', $id );
	}
}
