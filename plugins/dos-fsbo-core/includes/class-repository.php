<?php
/**
 * Listing reads and writes: field storage, the status transition table,
 * moderation, the owner view of a listing, and clean-up when one is deleted.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Repository {

	/**
	 * Seller actions: action => allowed current statuses and the status that results.
	 * Approve and reject are admin-only and live in review().
	 */
	const TRANSITIONS = array(
		'submit'         => array( 'from' => array( 'draft', 'fsbo_rejected' ), 'to' => 'pending' ),
		'withdraw'       => array( 'from' => array( 'pending' ), 'to' => 'draft' ),
		'pause'          => array( 'from' => array( 'publish' ), 'to' => 'fsbo_paused' ),
		'resume'         => array( 'from' => array( 'fsbo_paused' ), 'to' => 'pending' ),
		'under_contract' => array( 'from' => array( 'publish' ), 'to' => 'fsbo_under_contract' ),
		'back_on_market' => array( 'from' => array( 'fsbo_under_contract' ), 'to' => 'publish' ),
		'sold'           => array( 'from' => array( 'publish', 'fsbo_under_contract', 'fsbo_paused' ), 'to' => 'fsbo_sold' ),
		'renew'          => array( 'from' => array( 'fsbo_expired' ), 'to' => 'pending' ),
	);

	/** Actions that put a listing in front of a moderator. */
	const NEEDS_REVIEW = array( 'submit', 'resume', 'renew' );

	/** Statuses a seller may delete from: work that never went live, or was turned down. */
	const DELETABLE = array( 'draft', Data_Model::ST_REJECTED );

	/** Statuses where the owner may still change fields and photos. */
	const EDITABLE = array( 'draft', 'pending', 'publish', 'fsbo_under_contract', 'fsbo_paused', 'fsbo_rejected', 'fsbo_expired' );

	public static function hooks() {
		add_action( 'before_delete_post', array( __CLASS__, 'clean_up_listing' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
	}

	public static function listing( $id ) {
		$post = get_post( (int) $id );
		return ( $post && Data_Model::POST_TYPE === $post->post_type ) ? $post : null;
	}

	/* ---------- Field storage ---------- */

	public static function get_field( $post_id, $name ) {
		return get_post_meta( $post_id, Fields::meta_key( $name ), true );
	}

	/** Store sanitized values; an empty value removes the meta row. */
	public static function save_fields( $post_id, array $values ) {
		$old_city = isset( $values['city'] ) ? (string) self::get_field( $post_id, 'city' ) : '';
		foreach ( $values as $name => $value ) {
			$key = Fields::meta_key( $name );
			if ( '' === $value || array() === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}
		if ( isset( $values['price'] ) ) {
			Public_Pages::bump_price_stops();
		}
		if ( isset( $values['city'] ) ) {
			// A changed city with no matching term must not keep the old city's tag.
			self::sync_city_term( $post_id, $old_city !== (string) $values['city'] );
		}
		if ( array_intersect( array( 'street', 'unit', 'zip', 'city' ), array_keys( $values ) ) ) {
			self::store_address_key( $post_id, array_keys( $values ) );
			// An owner listing already live that moves to this address takes over its Zillow twin.
			$post = get_post( $post_id );
			if ( $post && Zillow::blocks_twin( $post ) ) {
				Zillow::supersede_twins( $post );
			}
		}
	}

	/**
	 * A new draft for a seller: the listing cap, the same cleaning as the REST create route, insert and field storage.
	 *
	 * @param int   $user_id Author.
	 * @param array $input   title, description and any owner fields.
	 * @return int|\WP_Error New post ID.
	 */
	public static function create_draft( $user_id, array $input ) {
		if ( count( self::owner_posts( $user_id ) ) >= (int) apply_filters( 'fsbo_max_listings_per_user', Rest::MAX_LISTINGS ) ) {
			return new \WP_Error( 'fsbo_limit', __( 'You have reached the limit of listings for one account.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$clean = Rest::clean_input( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$post_id = wp_insert_post(
			array(
				'post_type'    => Data_Model::POST_TYPE,
				'post_status'  => 'draft',
				'post_author'  => (int) $user_id,
				'post_title'   => $clean['title'],
				'post_content' => $clean['description'],
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		self::save_fields( $post_id, $clean['values'] );
		return (int) $post_id;
	}

	/** Write the matching key for a listing's current address (removed when there is no street). */
	public static function store_address_key( $post_id, array $given = array() ) {
		$key = Fields::address_key(
			array(
				'street' => self::get_field( $post_id, 'street' ),
				'unit'   => self::get_field( $post_id, 'unit' ),
				'zip'    => self::get_field( $post_id, 'zip' ),
				'city'   => self::get_field( $post_id, 'city' ),
			)
		);
		$old_key = (string) get_post_meta( $post_id, Fields::ADDR_KEY_META, true );
		// A home value analysis and map location belong to the address they were made for. A first address
		// (no old key) keeps what the caller wrote in the same call; a real change drops them.
		if ( '' !== $old_key && $old_key !== $key ) {
			delete_post_meta( $post_id, Value::OWNER_CMA );
			foreach ( array( 'lat', 'lng' ) as $name ) {
				if ( ! in_array( $name, $given, true ) ) {
					delete_post_meta( $post_id, Fields::meta_key( $name ) );
				}
			}
		}
		// A phone check made for the old address says nothing about the new one.
		if ( (string) get_post_meta( $post_id, Fields::ADDR_KEY_META, true ) !== $key ) {
			Zillow_Import::forget( $post_id );
		}
		// An owner listing that moves to another address no longer stands in for the Zillow homes it replaced there.
		if ( (string) get_post_meta( $post_id, Fields::ADDR_KEY_META, true ) !== $key && ! Zillow::is_zillow( $post_id ) ) {
			delete_post_meta( $post_id, Zillow::REPLACED_SLUG );
			delete_post_meta( $post_id, Zillow::TWIN_URL );
		}
		if ( '' === $key ) {
			delete_post_meta( $post_id, Fields::ADDR_KEY_META );
		} else {
			update_post_meta( $post_id, Fields::ADDR_KEY_META, $key );
		}
		return $key;
	}

	const ADDR_BACKFILL_OPTION = 'fsbo_addr_key_backfilled';

	/** One-time: give every existing listing, owner or Zillow, its address key. */
	public static function maybe_backfill_address_keys() {
		if ( get_option( self::ADDR_BACKFILL_OPTION ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_merge( array_keys( Data_Model::statuses() ), array( 'trash' ) ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			self::store_address_key( $id );
		}
		update_option( self::ADDR_BACKFILL_OPTION, 1 );
	}

	/** Tag the listing with the city term whose slug matches the city name. Sellers cannot create terms. */
	public static function sync_city_term( $post_id, $clear_if_unmatched = false ) {
		Zillow::clear_counts();
		$city = (string) self::get_field( $post_id, 'city' );
		$term = '' === $city ? false : get_term_by( 'slug', sanitize_title( $city ), Data_Model::TAXONOMY );
		if ( $term ) {
			wp_set_object_terms( $post_id, array( (int) $term->term_id ), Data_Model::TAXONOMY );
		} elseif ( $clear_if_unmatched ) {
			wp_set_object_terms( $post_id, array(), Data_Model::TAXONOMY );
		}
	}

	public static function photo_ids( $post_id ) {
		$ids = self::get_field( $post_id, 'photo_ids' );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/** Save the photo order and keep the featured image on the cover. */
	public static function set_photo_ids( $post_id, array $ids ) {
		$ids = array_values( array_map( 'intval', $ids ) );
		if ( $ids ) {
			update_post_meta( $post_id, Fields::meta_key( 'photo_ids' ), $ids );
			set_post_thumbnail( $post_id, $ids[0] );
		} else {
			delete_post_meta( $post_id, Fields::meta_key( 'photo_ids' ) );
			delete_post_thumbnail( $post_id );
		}
	}

	public static function address_text( $post_id ) {
		return self::format_address(
			self::get_field( $post_id, 'street' ),
			self::get_field( $post_id, 'unit' ),
			self::get_field( $post_id, 'city' ),
			self::get_field( $post_id, 'state' ),
			self::get_field( $post_id, 'zip' )
		);
	}

	/** "street unit, city, ST zip" from the parts given, skipping empty ones. */
	public static function format_address( $street, $unit, $city, $state, $zip ) {
		$parts = array( trim( $street . ' ' . $unit ), (string) $city, trim( $state . ' ' . $zip ) );
		return implode( ', ', array_filter( $parts, 'strlen' ) );
	}

	/* ---------- Transitions ---------- */

	/** Actions the seller can take on a listing in this status. */
	public static function allowed_actions( $status ) {
		$out = array();
		foreach ( self::TRANSITIONS as $action => $rule ) {
			if ( in_array( $status, $rule['from'], true ) ) {
				$out[] = $action;
			}
		}
		return $out;
	}

	/** What is missing before a listing can go to review. */
	public static function missing_for_submit( $post ) {
		$missing = array();
		if ( '' === trim( $post->post_title ) ) {
			$missing[] = 'title';
		}
		foreach ( Fields::definitions() as $name => $def ) {
			if ( ! empty( $def['submit'] ) && ( '' === self::get_field( $post->ID, $name ) || false === self::get_field( $post->ID, $name ) ) ) {
				$missing[] = $name;
			}
		}
		if ( Fields::service_area()['zips'] && '' === (string) self::get_field( $post->ID, 'zip' ) ) {
			$missing[] = 'zip';
		}
		if ( ! self::photo_ids( $post->ID ) ) {
			$missing[] = 'photos';
		}
		return $missing;
	}

	/**
	 * Apply a seller action to a listing the caller already owns.
	 *
	 * @param \WP_Post $post   Listing.
	 * @param string   $action Key of TRANSITIONS.
	 * @return \WP_Post|\WP_Error
	 */
	public static function transition( $post, $action ) {
		if ( ! isset( self::TRANSITIONS[ $action ] ) ) {
			return new \WP_Error( 'fsbo_bad_action', __( 'Unknown action.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$rule = self::TRANSITIONS[ $action ];
		// A listing paused because the home is listed with an agent comes back only through the site owner.
		if ( in_array( $action, array( 'resume', 'renew', 'submit' ), true ) && Watch::has_reason( $post->ID ) && ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			return new \WP_Error( 'fsbo_agent_paused', __( 'Your listing is paused because the home is listed with an agent. Contact us if that changes.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $post->post_status, $rule['from'], true ) ) {
			return new \WP_Error( 'fsbo_bad_transition', __( 'That action is not available for this listing right now.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}

		if ( in_array( $action, self::NEEDS_REVIEW, true ) ) {
			if ( ! Accounts::is_verified( (int) $post->post_author ) ) {
				return new \WP_Error( 'fsbo_unverified', __( 'Confirm your email address before submitting a listing. Check your inbox, or ask for a new link.', 'dos-fsbo-core' ), array( 'status' => 403, 'can_resend' => true ) );
			}
			$missing = self::missing_for_submit( $post );
			if ( $missing ) {
				return new \WP_Error(
					'fsbo_incomplete',
					sprintf( /* translators: %s: list of missing items. */ __( 'Finish these before submitting: %s.', 'dos-fsbo-core' ), implode( ', ', $missing ) ),
					array(
						'status'  => 400,
						'missing' => $missing,
					)
				);
			}
			// Re-checked here because the list can change after a draft was saved.
			$outside = Fields::area_errors(
				array(
					'zip'   => (string) self::get_field( $post->ID, 'zip' ),
					'state' => (string) self::get_field( $post->ID, 'state' ),
				)
			);
			if ( $outside ) {
				$messages = array();
				foreach ( $outside as $name => $message ) {
					$messages[] = sprintf( '%s %s', $name, $message );
				}
				return new \WP_Error(
					'fsbo_out_of_area',
					implode( ' ', $messages ),
					array(
						'status' => 400,
						'fields' => $outside,
					)
				);
			}
		}

		$update = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => $rule['to'],
			),
			true
		);
		if ( is_wp_error( $update ) ) {
			return $update;
		}

		if ( in_array( $action, self::NEEDS_REVIEW, true ) ) {
			update_post_meta( $post->ID, Fields::meta_key( 'submitted_ts' ), time() );
			delete_post_meta( $post->ID, Fields::meta_key( 'reject_reason' ) );
			$fresh = get_post( $post->ID );
			Mailer::seller_submitted( $fresh );
			Mailer::admin_pending( $fresh );
		}
		return get_post( $post->ID );
	}

	/**
	 * Approve or reject a pending listing. Callers check the capability first.
	 *
	 * @param \WP_Post $post     Listing.
	 * @param string   $decision approve | reject.
	 * @param string   $reason   Required for reject; emailed to the seller.
	 * @return \WP_Post|\WP_Error
	 */
	public static function review( $post, $decision, $reason = '' ) {
		if ( 'pending' !== $post->post_status ) {
			return new \WP_Error( 'fsbo_bad_transition', __( 'Only a pending listing can be reviewed.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}

		if ( 'approve' === $decision ) {
			// Meta and city first: the status hook sees them and skips its own approval, and the cache purge finds the city page.
			self::stamp_approval( $post->ID );
			$done = wp_update_post(
				array(
					'ID'            => $post->ID,
					'post_status'   => 'publish',
					'post_date'     => current_time( 'mysql' ),
					'post_date_gmt' => current_time( 'mysql', true ),
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$fresh = get_post( $post->ID );
			Mailer::seller_approved( $fresh );
			return $fresh;
		}

		if ( 'reject' === $decision ) {
			$reason = Fields::sanitize( Fields::definitions()['reject_reason'], $reason );
			if ( is_wp_error( $reason ) || '' === $reason ) {
				return new \WP_Error( 'fsbo_reason_required', __( 'Give the seller a reason for the rejection.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
			}
			$done = wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => Data_Model::ST_REJECTED,
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			update_post_meta( $post->ID, Fields::meta_key( 'reject_reason' ), $reason );
			$fresh = get_post( $post->ID );
			Mailer::seller_rejected( $fresh, $reason );
			return $fresh;
		}

		return new \WP_Error( 'fsbo_bad_decision', __( 'Decision must be approve or reject.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
	}

	/** Approval timestamps, expiry, cleared rejection, and the city tag. */
	private static function stamp_approval( $post_id ) {
		$days = max( 1, (int) get_option( 'fsbo_listing_days', 90 ) );
		$now  = time();
		update_post_meta( $post_id, Fields::meta_key( 'approved_ts' ), $now );
		// The first time a listing goes live, once: a later re-approval doesn't move it (Activity's earliest date).
		if ( ! get_post_meta( $post_id, Activity::FIRST_LIVE, true ) ) {
			update_post_meta( $post_id, Activity::FIRST_LIVE, $now );
		}
		update_post_meta( $post_id, Fields::meta_key( 'expires_ts' ), $now + $days * DAY_IN_SECONDS );
		delete_post_meta( $post_id, Fields::meta_key( 'reject_reason' ) );
		self::sync_city_term( $post_id );
	}

	/**
	 * Every status change of a listing lands here: whoever made it (seller action, review(),
	 * the daily expiry, or an admin in the editor), the cache is purged.
	 * An admin who publishes straight from the editor skips review(), so approval is applied here.
	 */
	public static function on_status_change( $new, $old, $post ) {
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type || $new === $old ) {
			return;
		}
		Zillow::clear_counts();
		// Live again by any route: the agent-listing pause is over.
		if ( in_array( $new, Data_Model::live_statuses(), true ) ) {
			Watch::clear_reason( $post->ID );
		}
		// Zillow homes have no seller: no approval email and no expiry. The cache is still purged.
		if ( 'publish' === $new && ! Zillow::is_zillow( $post ) ) {
			$expires = (int) self::get_field( $post->ID, 'expires_ts' );
			// review() stamps a future expiry before it publishes; anything else is an editor publish.
			if ( $expires < time() && Data_Model::ST_CONTRACT !== $old ) {
				self::stamp_approval( $post->ID );
				Mailer::seller_approved( get_post( $post->ID ) );
			}
		}
		// An owner listing that goes live (or is paused or sold) replaces its Zillow twin.
		if ( Zillow::blocks_twin( $post ) ) {
			Zillow::supersede_twins( $post );
		}
		// First time live: the page address comes from the street address, after any Zillow twin is gone (0.22.4).
		if ( 'publish' === $new && ! Zillow::is_zillow( $post ) ) {
			self::apply_address_slug( $post->ID );
			$post = get_post( $post->ID );
		}
		$live = Data_Model::live_statuses();
		if ( in_array( $new, $live, true ) || in_array( $old, $live, true ) ) {
			self::purge_listing_pages( $post );
			do_action( 'fsbo_listing_visibility_changed', $post->ID, $old, $new );
		}
	}

	/** The owner listing's address-based slug, kept so the page address never moves after it first goes live. */
	const ADDRESS_SLUG_META = '_fsbo_address_slug';

	/** The listing's address as a URL slug: "123-main-st-apt-4-alhambra", the same shape as the Zillow homes' pages. */
	public static function address_slug( $post_id ) {
		if ( '' === trim( (string) self::get_field( $post_id, 'street' ) ) ) {
			return '';
		}
		$parts = array();
		foreach ( array( 'street', 'unit', 'city' ) as $key ) {
			$value = trim( (string) self::get_field( $post_id, $key ) );
			if ( '' !== $value ) {
				$parts[] = $value;
			}
		}
		return sanitize_title( implode( ' ', $parts ) );
	}

	/**
	 * Keep an owner listing at its address-based page address (0.22.4). The first time it goes live, the slug comes
	 * from the street address instead of the seller's headline, and is remembered. Every later return to live
	 * restores it: a seller's renewal puts the listing back to pending, and WordPress clears a pending post's slug
	 * for anyone who can't publish, then rebuilds it from the headline on approval. Old slugs stay in
	 * _wp_old_slug, so earlier links still land on the listing.
	 */
	public static function apply_address_slug( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$slug = (string) get_post_meta( $post_id, self::ADDRESS_SLUG_META, true );
		if ( '' === $slug || '1' === $slug ) {
			$slug = self::address_slug( $post_id );
			if ( '' === $slug ) {
				return;
			}
			$slug = wp_unique_post_slug( $slug, $post->ID, $post->post_status, $post->post_type, $post->post_parent );
			update_post_meta( $post_id, self::ADDRESS_SLUG_META, $slug );
		}
		if ( $slug === $post->post_name ) {
			return;
		}
		$unique = wp_unique_post_slug( $slug, $post->ID, $post->post_status, $post->post_type, $post->post_parent );
		if ( $unique !== $slug ) {
			// Someone else took it meanwhile: keep the page where it is rather than move it to "-2".
			return;
		}
		wp_update_post(
			array(
				'ID'        => $post->ID,
				'post_name' => $slug,
			)
		);
	}

	/** Purge the listing's city page, the front page and the market speed page from the page cache. */
	public static function purge_listing_pages( $post ) {
		$page_id = Public_Pages::city_page_id( $post );
		if ( $page_id ) {
			do_action( 'litespeed_purge_post', $page_id );
		}
		$front = (int) get_option( 'page_on_front' );
		if ( $front ) {
			do_action( 'litespeed_purge_post', $front );
		}
		do_action( 'litespeed_purge_url', home_url( '/' ) );
		$speed = (int) get_option( 'fsbo_page_' . Market_Speed::PAGE );
		if ( $speed ) {
			do_action( 'litespeed_purge_post', $speed );
		}
	}

	/**
	 * Tell the admin a live listing's price or photos changed. One email per listing per ten minutes.
	 *
	 * @param \WP_Post $post Listing.
	 * @param string   $what price | photos.
	 */
	public static function notify_live_change( $post, $what ) {
		// Only the seller's own edits need a second look; a moderator's edits don't email the moderator.
		if ( ! in_array( $post->post_status, Data_Model::live_statuses(), true ) || (int) $post->post_author !== get_current_user_id() || Zillow::is_zillow( $post ) ) {
			return;
		}
		$key = 'fsbo_live_change_' . $post->ID . '_' . $what;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
		Mailer::admin_live_change( $post, $what );
	}

	/* ---------- Visitor reports ---------- */

	const REPORTS_META = '_fsbo_reports';
	const MAX_REPORTS  = 50;

	/** Why a visitor can report a listing. Key => label. */
	public static function report_reasons() {
		return array(
			'scam'           => __( 'It looks like a scam or a fake listing', 'dos-fsbo-core' ),
			'not_owner'      => __( 'The person listing it is not the owner', 'dos-fsbo-core' ),
			'sold'           => __( 'The home is already sold or off the market', 'dos-fsbo-core' ),
			'wrong_info'     => __( 'The price, address or details are wrong', 'dos-fsbo-core' ),
			'discrimination' => __( 'It contains discriminatory language', 'dos-fsbo-core' ),
			'other'          => __( 'Something else', 'dos-fsbo-core' ),
		);
	}

	/** Stored reports, newest first: [ { ts, reason, details, email } ]. */
	public static function reports( $post_id ) {
		$rows = get_post_meta( $post_id, self::REPORTS_META, true );
		return is_array( $rows ) ? array_reverse( $rows ) : array();
	}

	public static function add_report( $post_id, array $report ) {
		$rows   = get_post_meta( $post_id, self::REPORTS_META, true );
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = $report;
		update_post_meta( $post_id, self::REPORTS_META, array_slice( $rows, -self::MAX_REPORTS ) );
	}

	public static function clear_reports( $post_id ) {
		delete_post_meta( $post_id, self::REPORTS_META );
	}

	/** Listing IDs (any listing status) that have open reports, most recently reported first. */
	public static function reported_ids() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_keys( Data_Model::statuses() ),
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::REPORTS_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		update_postmeta_cache( $ids );
		usort(
			$ids,
			static function ( $a, $b ) {
				$ra = self::reports( $a );
				$rb = self::reports( $b );
				return ( $rb ? (int) $rb[0]['ts'] : 0 ) <=> ( $ra ? (int) $ra[0]['ts'] : 0 );
			}
		);
		return $ids;
	}

	/* ---------- Reads ---------- */

	/** @return \WP_Post[] */
	public static function owner_posts( $user_id ) {
		return get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array_keys( Data_Model::statuses() ),
				'author'         => (int) $user_id,
				'posts_per_page' => 100,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				// Zillow homes belong to nobody: they never show on a seller dashboard, even the importing admin's.
				'meta_query'     => Zillow::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
	}

	public static function photos( $post_id ) {
		$out = array();
		foreach ( self::photo_ids( $post_id ) as $id ) {
			$thumb = wp_get_attachment_image_src( $id, 'fsbo_card' );
			$full  = wp_get_attachment_image_src( $id, 'fsbo_gallery' );
			if ( ! $thumb && ! $full ) {
				continue;
			}
			$out[] = array(
				'id'    => $id,
				'thumb' => $thumb ? $thumb[0] : $full[0],
				'url'   => $full ? $full[0] : $thumb[0],
				'placeholder' => Photos::is_placeholder( $id ),
			);
		}
		return $out;
	}

	/** Open house rows for the form, as site-timezone local times. */
	public static function open_houses_for_form( $post_id ) {
		$rows = self::get_field( $post_id, 'open_houses' );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( empty( $row['start_ts'] ) || empty( $row['end_ts'] ) ) {
				continue;
			}
			$out[] = array(
				'start' => wp_date( 'Y-m-d\TH:i', (int) $row['start_ts'] ),
				'end'   => wp_date( 'Y-m-d\TH:i', (int) $row['end_ts'] ),
			);
		}
		return $out;
	}

	/** The owner's view of a listing, as the REST routes and the dashboard see it. */
	public static function owner_view( $post ) {
		$statuses = Data_Model::statuses();
		$fields   = array();
		foreach ( Fields::owner_names() as $name ) {
			$value = self::get_field( $post->ID, $name );
			if ( 'open_houses' === $name ) {
				$value = self::open_houses_for_form( $post->ID );
			}
			$fields[ $name ] = $value;
		}
		$activity = Activity::summary( $post->ID );
		$agent    = Agent_Requests::state( $post, $activity );
		// The market summary is queried only for a listing whose 30-day card shows.
		if ( $agent['card'] ) {
			$market = Competition::market_summary( $post );
			if ( $market ) {
				$agent['summary'] = $market;
			}
		}
		return array(
			'id'            => (int) $post->ID,
			'status'        => $post->post_status,
			'status_label'  => isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ]['label'] : $post->post_status,
			'title'         => htmlspecialchars_decode( $post->post_title, ENT_QUOTES ),
			'description'   => htmlspecialchars_decode( $post->post_content, ENT_QUOTES ),
			'fields'        => $fields,
			'photos'        => self::photos( $post->ID ),
			'actions'       => array_values( array_diff( self::allowed_actions( $post->post_status ), Watch::has_reason( $post->ID ) && ! current_user_can( 'edit_others_fsbo_listings' ) ? array( 'resume', 'renew', 'submit' ) : array() ) ),
			'editable'      => in_array( $post->post_status, self::EDITABLE, true ),
			'deletable'     => in_array( $post->post_status, self::DELETABLE, true ),
			// False when a moderator opens someone else's listing in the builder.
			'own'           => (int) $post->post_author === get_current_user_id(),
			'seller_name'   => (int) $post->post_author === get_current_user_id() ? '' : (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
			'reject_reason' => (string) self::get_field( $post->ID, 'reject_reason' ),
			'view_url'      => in_array( $post->post_status, Data_Model::live_statuses(), true ) ? get_permalink( $post ) : '',
			'views'         => (int) get_post_meta( $post->ID, self::VIEWS_TOTAL, true ),
			'views_7d'      => self::views_last_days( $post->ID, 7 ),
			'live_since_ts' => in_array( $post->post_status, Data_Model::live_statuses(), true ) ? (int) get_post_time( 'U', true, $post ) : 0,
			'inquiries'     => Messages::count_for_listing( $post->ID ),
			'posted_on'     => Activity::posted_on( $post ),
			'activity'      => $activity,
			'show_activity' => Activity::public_on( $post->ID ),
			'agent'         => $agent,
			'zillowImport'  => Zillow_Import::state( $post ),
			'zillowLink'    => '' !== (string) get_post_meta( $post->ID, Zillow::TWIN_URL, true ) && ! Zillow::is_zillow( $post )
				? array(
					'url'   => Zillow::valid_zillow_url( get_post_meta( $post->ID, Zillow::TWIN_URL, true ) ),
					'shown' => ! get_post_meta( $post->ID, Zillow::HIDE_LINK, true ),
				)
				: null,
			'analysis'      => (int) $post->post_author === get_current_user_id() ? Value::analysis_summary( $post->ID ) : null,
			'agentMatches'  => Watch::owner_payload( $post )['matches'],
			// The seller's "Your competition" card loads from my/listings/<id>/competition when this is true (0.35.0).
			'competition'   => (int) $post->post_author === get_current_user_id() && Competition::is_watched( $post ),
			'agentPaused'   => Watch::is_agent_paused( $post->ID ),
			'expires_ts'    => (int) self::get_field( $post->ID, 'expires_ts' ),
			// Paperwork items the seller has ticked, so Overview can skip city alerts they've handled (0.23.0).
			// The site's page for the listing's city, for the seller's "For homes in [City]" resources (0.24.0).
			'city_url'      => (int) $post->post_author === get_current_user_id() && Public_Pages::city_page_id( $post ) ? get_permalink( Public_Pages::city_page_id( $post ) ) : '',
			'paperwork_done' => (int) $post->post_author === get_current_user_id() ? array_keys( Paperwork::states( $post->ID, 'paperwork' ) ) : array(),
			'modified_ts'   => (int) get_post_modified_time( 'U', true, $post ),
		);
	}

	/* ---------- Page views ---------- */

	const VIEWS_TOTAL = '_fsbo_views_total';
	const VIEWS_DAILY = '_fsbo_views_daily';

	/** Sum of the last $days daily buckets, today included. */
	public static function views_last_days( $post_id, $days ) {
		$daily = get_post_meta( $post_id, self::VIEWS_DAILY, true );
		if ( ! is_array( $daily ) ) {
			return 0;
		}
		$sum = 0;
		for ( $i = 0; $i < $days; $i++ ) {
			$key = wp_date( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$sum += isset( $daily[ $key ] ) ? (int) $daily[ $key ] : 0;
		}
		return $sum;
	}

	/** IPv4 as is; IPv6 reduced to its /64 prefix, since one household or host owns the whole /64. */
	public static function view_visitor( $ip ) {
		if ( false !== strpos( $ip, ':' ) ) {
			$packed = @inet_pton( $ip );
			if ( false !== $packed && 16 === strlen( $packed ) ) {
				return bin2hex( substr( $packed, 0, 8 ) ) . '/64';
			}
		}
		return $ip;
	}

	/**
	 * Count one public page view of a live listing. Skips the seller, moderators, bots and repeat visits
	 * from the same address within 24 hours. Returns true when it counted.
	 */
	public static function record_view( $post_id ) {
		// A beacon comes from our own pages. Skip requests from other sites' pages.
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! empty( $_SERVER['HTTP_ORIGIN'] ) ) {
			$origin_host = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ), PHP_URL_HOST );
			if ( strtolower( $origin_host ) !== strtolower( $site_host ) ) {
				return false;
			}
		}
		if ( isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) && 'cross-site' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) ) ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, Data_Model::live_statuses(), true ) ) {
			return false;
		}
		// A beacon carries the login cookie but no REST nonce, so WordPress treats it as logged out: read the cookie itself.
		$uid = get_current_user_id();
		if ( ! $uid && function_exists( 'wp_validate_logged_in_cookie' ) ) {
			$uid = (int) wp_validate_logged_in_cookie( 0 );
		}
		if ( $uid && ( (int) $post->post_author === $uid || user_can( $uid, 'edit_others_fsbo_listings' ) ) ) {
			return false;
		}
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( '' === trim( $agent ) || preg_match( '/bot|crawl|spider|slurp|preview|headless/i', $agent ) ) {
			return false;
		}
		$key = 'fsbo_v_' . substr( hash( 'sha256', self::view_visitor( Security::client_ip() ) . '|' . $post->ID . '|' . wp_salt() ), 0, 32 );
		if ( get_transient( $key ) ) {
			return false;
		}
		// Cap counted views per listing per hour, before any write, so a flood of addresses can't churn the database.
		if ( ! Security::hit( 'view_cap_' . $post->ID, 300, HOUR_IN_SECONDS ) ) {
			return false;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );

		update_post_meta( $post->ID, self::VIEWS_TOTAL, (int) get_post_meta( $post->ID, self::VIEWS_TOTAL, true ) + 1 );
		$daily = get_post_meta( $post->ID, self::VIEWS_DAILY, true );
		$daily = is_array( $daily ) ? $daily : array();
		$today = wp_date( 'Y-m-d' );
		$daily[ $today ] = ( isset( $daily[ $today ] ) ? (int) $daily[ $today ] : 0 ) + 1;
		ksort( $daily );
		update_post_meta( $post->ID, self::VIEWS_DAILY, array_slice( $daily, -30, 30, true ) );
		return true;
	}

	/* ---------- Clean-up ---------- */

	/** A deleted listing takes its photos, threads and messages with it. */
	public static function clean_up_listing( $post_id ) {
		if ( Data_Model::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		$ids = self::photo_ids( $post_id );
		$kids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'post_parent'    => (int) $post_id,
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( array_unique( array_merge( $ids, $kids ) ) as $attachment_id ) {
			wp_delete_attachment( (int) $attachment_id, true );
		}
		Messages::delete_for_listing( (int) $post_id );
		Activity::delete_for_listing( (int) $post_id );
		Watch::delete_for_listing( (int) $post_id );
	}
}
