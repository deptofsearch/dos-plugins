<?php
/**
 * The seller's private log of showings and offers, per listing.
 *
 * Moderators can read it on the review page. Nothing here is public unless the seller turns on the
 * per-listing toggle, and then only two counts from the last 14 days are shown (see Public_Pages).
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Activity {

	const TYPES      = array( 'showing', 'offer' );
	const KINDS      = array( 'private', 'open_house', 'virtual' );
	const FINANCING  = array( 'cash', 'conventional', 'fha_va', 'other' );
	const STATUSES   = array( 'received', 'countered', 'accepted', 'declined', 'expired' );
	const OPEN_OFFER = array( 'received', 'countered', 'accepted' );
	const MAX_NOTE   = 500;
	const SHOW_META  = '_fsbo_show_activity';
	const FIRST_LIVE = '_fsbo_first_live_ts';

	/** Listing statuses where logging is refused: nothing has gone live yet, or the listing was turned down. */
	const BLOCKED = array( 'draft', 'pending', Data_Model::ST_AWAITING, Data_Model::ST_REJECTED );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_activity';
	}

	/* ---------- Queries ---------- */

	/** One entry row, or null. */
	public static function get( $entry_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $entry_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/** A listing's entries as REST shapes, newest happened_on first. */
	public static function entries( $listing_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE listing_id = %d ORDER BY happened_on DESC, id DESC", (int) $listing_id ), ARRAY_A );
		return array_map( array( __CLASS__, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/** { id, type, happened_on, ...data } */
	public static function shape( array $row ) {
		$data = json_decode( (string) $row['data'], true );
		return array_merge(
			array(
				'id'          => (int) $row['id'],
				'type'        => $row['type'],
				'happened_on' => $row['happened_on'],
			),
			is_array( $data ) ? $data : array()
		);
	}

	public static function summary( $listing_id ) {
		global $wpdb;
		$table = self::table();
		$id    = (int) $listing_id;
		$since = wp_date( 'Y-m-d', time() - 13 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, happened_on, data, created_at FROM {$table} WHERE listing_id = %d", $id ), ARRAY_A );
		$out  = array(
			'showings'      => 0,
			'groups'        => 0,
			'offers'        => 0,
			'highest_offer' => null,
			'open_offer'    => false,
			'last_entry_ts' => 0,
			'showings_14d'  => 0,
			'offers_14d'    => 0,
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data = json_decode( (string) $row['data'], true );
			$data = is_array( $data ) ? $data : array();
			$ts   = (int) strtotime( $row['created_at'] . ' UTC' );
			if ( $ts > $out['last_entry_ts'] ) {
				$out['last_entry_ts'] = $ts;
			}
			$recent = $row['happened_on'] >= $since;
			if ( 'showing' === $row['type'] ) {
				++$out['showings'];
				$out['groups'] += isset( $data['groups'] ) ? max( 1, (int) $data['groups'] ) : 1;
				if ( $recent ) {
					++$out['showings_14d'];
				}
			} else {
				++$out['offers'];
				$price = isset( $data['price'] ) ? (int) $data['price'] : 0;
				if ( null === $out['highest_offer'] || $price > $out['highest_offer'] ) {
					$out['highest_offer'] = $price;
				}
				if ( isset( $data['status'] ) && in_array( $data['status'], self::OPEN_OFFER, true ) ) {
					$out['open_offer'] = true;
				}
				if ( $recent ) {
					++$out['offers_14d'];
				}
			}
		}
		return $out;
	}

	/**
	 * The earliest date an entry may carry: the day the listing first went live. Stamped once at the first approval,
	 * so pausing and re-approving never moves it; older listings fall back to the post date.
	 */
	public static function posted_on( $listing ) {
		$ts = (int) get_post_meta( $listing->ID, self::FIRST_LIVE, true );
		if ( $ts <= 0 ) {
			$ts = (int) strtotime( (string) $listing->post_date_gmt . ' UTC' );
		}
		return $ts > 0 ? wp_date( 'Y-m-d', $ts ) : substr( (string) $listing->post_date, 0, 10 );
	}

	/** The daily job: purge live pages that show the public counts, so the 14-day window doesn't go stale in the cache. */
	public static function purge_public_counts() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => Data_Model::live_statuses(),
				'meta_key'       => self::SHOW_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			self::purge( get_post( $id ) );
		}
	}

	/** Seller-only writes: a moderator can read a listing's log but not change it. */
	private static function seller_only( $post ) {
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can change this listing’s activity.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/* ---------- Labels (shared by the review page and the agent email) ---------- */

	public static function groups_text( $n ) {
		/* translators: %d: number of groups. */
		return sprintf( _n( '%d group', '%d groups', (int) $n, 'dos-fsbo-core' ), (int) $n );
	}

	public static function showings_text( $n ) {
		/* translators: %d: number of showings. */
		return sprintf( _n( '%d showing', '%d showings', (int) $n, 'dos-fsbo-core' ), (int) $n );
	}

	public static function offers_text( $n ) {
		/* translators: %d: number of offers. */
		return sprintf( _n( '%d offer', '%d offers', (int) $n, 'dos-fsbo-core' ), (int) $n );
	}

	/** "4 showings (9 groups), 2 offers, highest $1,050,000" */
	public static function totals_text( array $summary ) {
		$text = self::showings_text( $summary['showings'] ) . ' (' . self::groups_text( $summary['groups'] ) . '), ' . self::offers_text( $summary['offers'] );
		if ( null !== $summary['highest_offer'] ) {
			/* translators: %s: formatted dollar amount. */
			$text .= ', ' . sprintf( __( 'highest $%s', 'dos-fsbo-core' ), number_format_i18n( $summary['highest_offer'] ) );
		}
		return $text;
	}

	/** One line for an entry, for people reading it outside the dashboard. */
	public static function entry_line( array $row ) {
		$financing = array(
			'cash'         => __( 'Cash', 'dos-fsbo-core' ),
			'conventional' => __( 'Conventional', 'dos-fsbo-core' ),
			'fha_va'       => __( 'FHA or VA', 'dos-fsbo-core' ),
			'other'        => __( 'Other', 'dos-fsbo-core' ),
		);
		$status    = array(
			'received'  => __( 'received', 'dos-fsbo-core' ),
			'countered' => __( 'countered', 'dos-fsbo-core' ),
			'accepted'  => __( 'accepted', 'dos-fsbo-core' ),
			'declined'  => __( 'declined', 'dos-fsbo-core' ),
			'expired'   => __( 'expired', 'dos-fsbo-core' ),
		);
		if ( 'offer' === $row['type'] ) {
			/* translators: 1: price, 2: financing, 3: status. */
			return sprintf( __( 'Offer $%1$s, %2$s, %3$s', 'dos-fsbo-core' ), number_format_i18n( (int) $row['price'] ), isset( $financing[ $row['financing'] ] ) ? $financing[ $row['financing'] ] : $row['financing'], isset( $status[ $row['status'] ] ) ? $status[ $row['status'] ] : $row['status'] );
		}
		$kinds = array(
			'private'    => __( 'Private showing', 'dos-fsbo-core' ),
			'open_house' => __( 'Open house', 'dos-fsbo-core' ),
			'virtual'    => __( 'Virtual', 'dos-fsbo-core' ),
		);
		$line = isset( $kinds[ $row['kind'] ] ) ? $kinds[ $row['kind'] ] : $row['kind'];
		return 'open_house' === $row['kind'] ? $line . ', ' . self::groups_text( $row['groups'] ) : $line;
	}

	/** Whether the seller opted in to the public counts. */
	public static function public_on( $listing_id ) {
		return (bool) get_post_meta( (int) $listing_id, self::SHOW_META, true );
	}

	/* ---------- Validation ---------- */

	/** A scalar input as a string; arrays and objects count as empty. */
	private static function str( array $input, $key ) {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
	}

	private static function bad( $message ) {
		return new \WP_Error( 'fsbo_bad_activity', $message, array( 'status' => 400 ) );
	}

	/**
	 * Validate and normalize an entry.
	 *
	 * @param \WP_Post $listing Listing.
	 * @param string   $type    showing | offer.
	 * @param array    $input   Request body (for an update: the old values merged with the new).
	 * @return array{happened_on:string, data:array}|\WP_Error
	 */
	public static function clean( $listing, $type, array $input, $check_min = true ) {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return self::bad( __( 'Entry type must be showing or offer.', 'dos-fsbo-core' ) );
		}
		$date = trim( self::str( $input, 'happened_on' ) );
		$dt   = \DateTime::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		$errs = \DateTime::getLastErrors();
		if ( ! $dt || ( $errs && ( $errs['warning_count'] || $errs['error_count'] ) ) || $dt->format( 'Y-m-d' ) !== $date ) {
			return self::bad( __( 'Enter the date as YYYY-MM-DD.', 'dos-fsbo-core' ) );
		}
		if ( $date > wp_date( 'Y-m-d' ) ) {
			return self::bad( __( 'The date can’t be in the future.', 'dos-fsbo-core' ) );
		}
		if ( $check_min && $date < self::posted_on( $listing ) ) {
			return self::bad( __( 'The date can’t be before the listing was posted.', 'dos-fsbo-core' ) );
		}

		$note = isset( $input['note'] ) && is_scalar( $input['note'] ) ? sanitize_textarea_field( (string) $input['note'] ) : '';
		if ( mb_strlen( $note ) > self::MAX_NOTE ) {
			return self::bad( __( 'Keep the note to 500 characters.', 'dos-fsbo-core' ) );
		}

		if ( 'showing' === $type ) {
			$kind = self::str( $input, 'kind' );
			if ( ! in_array( $kind, self::KINDS, true ) ) {
				return self::bad( __( 'Choose private showing, open house or virtual.', 'dos-fsbo-core' ) );
			}
			$groups = isset( $input['groups'] ) && '' !== $input['groups'] ? $input['groups'] : 1;
			if ( ! is_numeric( $groups ) || (int) $groups != $groups || (int) $groups < 1 || (int) $groups > 500 ) {
				return self::bad( __( 'Groups must be a whole number from 1 to 500.', 'dos-fsbo-core' ) );
			}
			return array(
				'happened_on' => $date,
				'data'        => array(
					'kind'   => $kind,
					'groups' => (int) $groups,
					'note'   => $note,
				),
			);
		}

		$price = isset( $input['price'] ) ? $input['price'] : '';
		if ( is_string( $price ) ) {
			$price = str_replace( array( '$', ',', ' ' ), '', $price );
		}
		if ( ! is_numeric( $price ) || (int) $price != $price || (int) $price < 1 || (int) $price > 100000000 ) {
			return self::bad( __( 'Enter the offer price in whole dollars, from $1 to $100,000,000.', 'dos-fsbo-core' ) );
		}
		$financing = self::str( $input, 'financing' );
		if ( ! in_array( $financing, self::FINANCING, true ) ) {
			return self::bad( __( 'Choose cash, conventional, FHA or VA, or other.', 'dos-fsbo-core' ) );
		}
		$status = self::str( $input, 'status' );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return self::bad( __( 'Choose received, countered, accepted, declined or expired.', 'dos-fsbo-core' ) );
		}
		return array(
			'happened_on' => $date,
			'data'        => array(
				'price'     => (int) $price,
				'financing' => $financing,
				'status'    => $status,
				'note'      => $note,
			),
		);
	}

	/* ---------- Writes ---------- */

	public static function create( $listing, $type, array $input ) {
		global $wpdb;
		$clean = self::clean( $listing, $type, $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::table(),
			array(
				'listing_id'  => (int) $listing->ID,
				'type'        => $type,
				'happened_on' => $clean['happened_on'],
				'data'        => wp_json_encode( $clean['data'] ),
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'fsbo_db', __( 'We could not save that. Please try again.', 'dos-fsbo-core' ), array( 'status' => 500 ) );
		}
		self::changed( $listing );
		return self::shape( self::get( (int) $wpdb->insert_id ) );
	}

	public static function update( $listing, array $row, array $input ) {
		global $wpdb;
		$old    = self::shape( $row );
		$merged = array_merge( $old, $input );
		// An old entry can still be edited after the listing was paused and approved again: only a changed date is checked.
		$clean  = self::clean( $listing, $row['type'], $merged, isset( $input['happened_on'] ) && $input['happened_on'] !== $old['happened_on'] );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			self::table(),
			array(
				'happened_on' => $clean['happened_on'],
				'data'        => wp_json_encode( $clean['data'] ),
				'updated_at'  => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);
		self::changed( $listing );
		return self::shape( self::get( (int) $row['id'] ) );
	}

	public static function delete( $listing, array $row ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( self::table(), array( 'id' => (int) $row['id'] ) );
		self::changed( $listing );
	}

	public static function delete_for_listing( $listing_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( self::table(), array( 'listing_id' => (int) $listing_id ) );
	}

	/** The public counts can change with any write: purge the listing page like other live edits do. */
	private static function changed( $listing ) {
		if ( self::public_on( $listing->ID ) && in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
			self::purge( $listing );
		}
	}

	public static function purge( $listing ) {
		do_action( 'litespeed_purge_post', $listing->ID );
		do_action( 'litespeed_purge_url', get_permalink( $listing ) );
	}

	/* ---------- REST ---------- */

	/** The route's listing, or a 403 when this status can't take entries yet. */
	private static function loggable( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( in_array( $post->post_status, self::BLOCKED, true ) ) {
			return new \WP_Error( 'fsbo_activity_blocked', __( 'You can log showings and offers once the listing has been approved.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return $post;
	}

	/** The agent-card state after a write, so an open offer hides the card without a reload. */
	private static function agent_state( $post ) {
		return Agent_Requests::state( get_post( $post->ID ), self::summary( $post->ID ) );
	}

	private static function body( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : (array) $request->get_body_params();
	}

	/** The entry in the URL, only when it belongs to the listing in the URL. */
	private static function entry_row( \WP_REST_Request $request ) {
		$row = self::get( (int) $request['entry'] );
		if ( ! $row || (int) $row['listing_id'] !== (int) $request['id'] ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Entry not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		return $row;
	}

	public static function rest_list( \WP_REST_Request $request ) {
		$post = self::loggable( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return rest_ensure_response(
			array(
				'entries' => self::entries( $post->ID ),
				'summary' => self::summary( $post->ID ),
				'agent'   => self::agent_state( $post ),
			)
		);
	}

	public static function rest_create( \WP_REST_Request $request ) {
		$post = self::loggable( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$own = self::seller_only( $post );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$input = self::body( $request );
		$type  = self::str( $input, 'type' );
		if ( ! Security::hit( 'activity_write:' . get_current_user_id(), 120, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many entries in a short time. Try again later.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		$entry = self::create( $post, $type, $input );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		$response = rest_ensure_response(
			array(
				'entry'   => $entry,
				'summary' => self::summary( $post->ID ),
				'agent'   => self::agent_state( $post ),
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	public static function rest_update( \WP_REST_Request $request ) {
		$post = self::loggable( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$own = self::seller_only( $post );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$row = self::entry_row( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$input = self::body( $request );
		unset( $input['type'], $input['id'] );
		$entry = self::update( $post, $row, $input );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		return rest_ensure_response(
			array(
				'entry'   => $entry,
				'summary' => self::summary( $post->ID ),
				'agent'   => self::agent_state( $post ),
			)
		);
	}

	public static function rest_delete( \WP_REST_Request $request ) {
		$post = self::loggable( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$own = self::seller_only( $post );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$row = self::entry_row( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		self::delete( $post, $row );
		return rest_ensure_response(
			array(
				'deleted' => true,
				'summary' => self::summary( $post->ID ),
				'agent'   => self::agent_state( $post ),
			)
		);
	}

	/** POST my/listings/{id}/show-activity { show: bool }: the seller's public-counts toggle. */
	public static function rest_toggle( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		$own  = self::seller_only( $post );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$show = rest_sanitize_boolean( self::body( $request )['show'] ?? false );
		if ( $show ) {
			update_post_meta( $post->ID, self::SHOW_META, 1 );
		} else {
			delete_post_meta( $post->ID, self::SHOW_META );
		}
		if ( in_array( $post->post_status, Data_Model::live_statuses(), true ) ) {
			self::purge( $post );
		}
		return rest_ensure_response( Repository::owner_view( get_post( $post->ID ) ) );
	}
}
