<?php
/**
 * Puts Media Library photos in the right gallery, using Matcher's word-only rules.
 *
 * - New uploads: a couple of minutes after a photo is uploaded (so a title set right after upload counts), and again
 *   when its title changes or a review that shows it is published.
 * - The whole library: Admin's "Media Library scan", in batches, dry run first.
 *
 * A photo with one clear gallery is added to the end of it. A restaurant page with no gallery yet gets one, kept as
 * a draft until it has MIN_PHOTOS photos so a one-photo page never goes public. A photo that fits more than one
 * restaurant is marked for the "Needs a decision" screen. Nothing else is touched: photos already in a gallery,
 * photos the reviewer marked "not for a gallery", and pictures the toolkit fetched for restaurant pages (not theirs).
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Placer {

	/** Attachment meta: placed | ask | ignored. */
	const META_STATE = '_saab_g_state';

	/** Attachment meta: JSON list of target keys the photo fits, for "ask". */
	const META_CANDIDATES = '_saab_g_candidates';

	/** Attachment meta: why, in words, for the dashboard. */
	const META_WHY = '_saab_g_why';

	/** Gallery meta: created by autofill (published on reaching MIN_PHOTOS). */
	const META_AUTO = 'saab_gallery_auto';

	const MIN_PHOTOS = 4;
	const CRON_ONE   = 'saab_gallery_place_one';
	const CACHE      = 'saab_gallery_targets';
	const SCAN       = 'saab_gallery_scan';
	const BATCH      = 300;

	public static function hooks() {
		add_action( 'add_attachment', array( __CLASS__, 'queue' ) );
		add_action( 'attachment_updated', array( __CLASS__, 'queue' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'on_publish' ), 10, 3 );
		add_action( self::CRON_ONE, array( __CLASS__, 'place_one' ) );
		add_action( 'save_post_' . Gallery::POST_TYPE, array( __CLASS__, 'forget' ) );
		add_action( 'save_post_saab_restaurant', array( __CLASS__, 'forget' ) );
	}

	public static function enabled() {
		return ! empty( Gallery::settings()['autofill'] );
	}

	/* ---------------------------------------------------------------- triggers */

	public static function queue( $id ) {
		$id = (int) $id;
		if ( ! self::enabled() || ! wp_attachment_is_image( $id ) || get_post_meta( $id, self::META_STATE, true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_ONE, array( $id ) ) ) {
			wp_schedule_single_event( time() + 120, self::CRON_ONE, array( $id ) );
		}
	}

	/** A review going live: its featured photo and the photos in its body. */
	public static function on_publish( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old || 'post' !== $post->post_type || ! self::enabled() ) {
			return;
		}
		foreach ( self::images_in( $post ) as $id ) {
			self::queue( $id );
		}
	}

	public static function place_one( $id ) {
		if ( ! self::enabled() ) {
			return;
		}
		$ctx = self::context();
		$row = self::evaluate( (int) $id, $ctx, self::usage_of( (int) $id ) );
		if ( $row ) {
			self::apply( $row, $ctx );
		}
	}

	public static function forget() {
		delete_transient( self::CACHE );
	}

	/* ---------------------------------------------------------------- what can be placed */

	/**
	 * Everything a photo can go in, and which photos are already in a gallery.
	 *
	 * @return array targets (key => names), galleries (key => gallery ID), restaurants (rid => title), placed (id => true).
	 */
	public static function context() {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached + array( 'idx' => Matcher::index( $cached['targets'] ) );
		}

		$targets     = array();
		$galleries   = array();
		$placed      = array();
		$restaurants = array();

		if ( post_type_exists( 'saab_restaurant' ) ) {
			foreach ( get_posts( array( 'post_type' => 'saab_restaurant', 'post_status' => 'publish', 'posts_per_page' => -1, 'no_found_rows' => true ) ) as $r ) {
				$restaurants[ (int) $r->ID ] = html_entity_decode( $r->post_title, ENT_QUOTES, 'UTF-8' );
			}
		}

		$all = get_posts(
			array(
				'post_type'      => Gallery::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $all as $g ) {
			foreach ( Gallery::ids( $g->ID ) as $pid ) {
				$placed[ $pid ] = true;
			}
			$rid = (int) get_post_meta( $g->ID, Gallery::META_RESTAURANT, true );
			$key = ( $rid && isset( $restaurants[ $rid ] ) ) ? 'r:' . $rid : 'g:' . $g->ID;
			if ( isset( $galleries[ $key ] ) ) {
				continue; // Two galleries for one restaurant: the older one gets the photos.
			}
			$galleries[ $key ] = (int) $g->ID;
			$targets[ $key ]   = array_values( array_filter( array( html_entity_decode( $g->post_title, ENT_QUOTES, 'UTF-8' ), $rid ? ( $restaurants[ $rid ] ?? '' ) : '' ) ) );
		}
		foreach ( $restaurants as $rid => $title ) {
			if ( ! isset( $targets[ 'r:' . $rid ] ) ) {
				$targets[ 'r:' . $rid ] = array( $title );
			}
		}

		$ctx = compact( 'targets', 'galleries', 'restaurants', 'placed' );
		set_transient( self::CACHE, $ctx, 10 * MINUTE_IN_SECONDS );
		return $ctx + array( 'idx' => Matcher::index( $targets ) );
	}

	/** Pictures the toolkit fetched for a restaurant page ("<Name> — photo"): not the reviewer's, never in a gallery. */
	public static function is_fetched( $id ) {
		if ( get_post_meta( $id, '_saab_source_image_url', true ) ) {
			return true;
		}
		$parent = (int) wp_get_post_parent_id( $id );
		return $parent && 'saab_restaurant' === get_post_type( $parent );
	}

	/** Images a post shows: featured, and wp-image-N in its body. */
	public static function images_in( $post ) {
		$ids   = array();
		$thumb = (int) get_post_thumbnail_id( $post->ID );
		if ( $thumb ) {
			$ids[] = $thumb;
		}
		if ( preg_match_all( '/wp-image-(\d+)/', (string) $post->post_content, $m ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $m[1] ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/** saab_restaurant tag names of a review. */
	private static function tags_of( $post_id ) {
		if ( ! taxonomy_exists( 'saab_restaurant' ) ) {
			return array();
		}
		$names = wp_get_object_terms( $post_id, 'saab_restaurant', array( 'fields' => 'names' ) );
		return is_array( $names ) ? array_map( 'strval', $names ) : array();
	}

	/** Restaurant tags of the published reviews that show one photo, or that it was uploaded to. */
	public static function usage_of( $id ) {
		global $wpdb;
		$posts = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' AND post_content LIKE %s",
				'%' . $wpdb->esc_like( 'wp-image-' . $id ) . '%'
			)
		);
		$posts = array_merge(
			array_map( 'intval', $posts ),
			array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s", (string) $id ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
		$parent = (int) wp_get_post_parent_id( $id );
		if ( $parent ) {
			$posts[] = $parent;
		}
		$names = array();
		foreach ( array_unique( $posts ) as $pid ) {
			$p = get_post( $pid );
			if ( ! $p || 'post' !== $p->post_type || 'publish' !== $p->post_status ) {
				continue;
			}
			// LIKE 'wp-image-12' also finds wp-image-123: keep only reviews that really show it, or it was uploaded to.
			if ( $pid === $parent || in_array( $id, self::images_in( $p ), true ) ) {
				$names = array_merge( $names, self::tags_of( $pid ) );
			}
		}
		// A review that tags several restaurants (a roundup) says nothing about one photo.
		return count( array_unique( $names ) ) > 2 ? array() : array_values( array_unique( $names ) );
	}

	/** The same for every review at once, for the full scan: attachment ID => tag names. */
	public static function usage_map() {
		$map   = array();
		$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => -1, 'no_found_rows' => true ) );
		foreach ( $posts as $p ) {
			$tags = self::tags_of( $p->ID );
			if ( ! $tags || count( $tags ) > 2 ) {
				continue;
			}
			$ids = self::images_in( $p );
			foreach ( get_children( array( 'post_parent' => $p->ID, 'post_type' => 'attachment', 'fields' => 'ids' ) ) as $cid ) {
				$ids[] = (int) $cid;
			}
			foreach ( array_unique( $ids ) as $id ) {
				$map[ $id ] = array_values( array_unique( array_merge( $map[ $id ] ?? array(), $tags ) ) );
			}
		}
		foreach ( $map as $id => $tags ) {
			if ( count( $tags ) > 2 ) {
				unset( $map[ $id ] );
			}
		}
		return $map;
	}

	/**
	 * The decision for one photo, or null when it is not one to place.
	 *
	 * @return array|null id, title, action (place|ask|none), targets, why.
	 */
	public static function evaluate( $id, array $ctx, array $used_as ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $id ) ) {
			return null;
		}
		if ( isset( $ctx['placed'][ $id ] ) || get_post_meta( $id, self::META_STATE, true ) || self::is_fetched( $id ) ) {
			return null;
		}
		$d = Matcher::decide( $post->post_title, wp_basename( (string) get_attached_file( $id ) ), $used_as, $ctx['idx'] );
		return array( 'id' => $id, 'title' => $post->post_title ) + $d;
	}

	/** Carries out a decision. Returns the gallery ID a photo went in, or 0. */
	public static function apply( array $row, array &$ctx ) {
		if ( 'ask' === $row['action'] ) {
			update_post_meta( $row['id'], self::META_STATE, 'ask' );
			update_post_meta( $row['id'], self::META_CANDIDATES, wp_json_encode( $row['targets'] ) );
			update_post_meta( $row['id'], self::META_WHY, $row['why'] );
			return 0;
		}
		if ( 'place' !== $row['action'] ) {
			return 0;
		}
		$gid = self::add_to( $row['targets'][0], $row['id'], $ctx );
		if ( $gid ) {
			update_post_meta( $row['id'], self::META_STATE, 'placed' );
			update_post_meta( $row['id'], self::META_WHY, $row['why'] );
		}
		return $gid;
	}

	/** Adds a photo to a target's gallery, making the gallery for a restaurant page that has none. */
	public static function add_to( $key, $photo_id, array &$ctx ) {
		$gid = $ctx['galleries'][ $key ] ?? 0;
		if ( ! $gid ) {
			if ( 0 !== strpos( $key, 'r:' ) ) {
				return 0;
			}
			$gid = self::create_for( (int) substr( $key, 2 ), $photo_id );
			if ( ! $gid ) {
				return 0;
			}
			$ctx['galleries'][ $key ] = $gid;
		} else {
			$ids = Gallery::ids( $gid );
			if ( ! in_array( $photo_id, $ids, true ) ) {
				$ids[] = $photo_id;
				Gallery::save_ids( $gid, $ids );
			}
			if ( ! get_post_thumbnail_id( $gid ) ) {
				set_post_thumbnail( $gid, $photo_id );
			}
			if ( get_post_meta( $gid, self::META_AUTO, true ) && 'draft' === get_post_status( $gid ) && count( $ids ) >= self::MIN_PHOTOS ) {
				wp_update_post( array( 'ID' => $gid, 'post_status' => 'publish' ) );
			}
		}
		$ctx['placed'][ $photo_id ] = true;
		self::forget();
		return $gid;
	}

	private static function create_for( $rid, $photo_id ) {
		$r = get_post( $rid );
		if ( ! $r || 'saab_restaurant' !== $r->post_type ) {
			return 0;
		}
		$name = html_entity_decode( $r->post_title, ENT_QUOTES, 'UTF-8' );
		$gid  = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Gallery::POST_TYPE,
					'post_status'  => 'draft',
					'post_title'   => $name,
					'post_name'    => sanitize_title( $name ),
					/* translators: %s: restaurant name */
					'post_excerpt' => sprintf( __( 'Photos from %s, from Shot and a Beer\'s visits.', 'dos-saab-gallery' ), $name ),
				)
			),
			true
		);
		if ( is_wp_error( $gid ) || ! $gid ) {
			return 0;
		}
		update_post_meta( $gid, Gallery::META_RESTAURANT, $rid );
		update_post_meta( $gid, self::META_AUTO, 1 );
		Gallery::save_ids( $gid, array( $photo_id ) );
		set_post_thumbnail( $gid, $photo_id );
		Importer::copy_terms( $gid );
		return (int) $gid;
	}

	/* ---------------------------------------------------------------- choices from the dashboard */

	/** The reviewer picked a target for a photo (or a group of photos). */
	public static function choose( array $photo_ids, $key ) {
		$ctx = self::context();
		$n   = 0;
		foreach ( $photo_ids as $id ) {
			$id = (int) $id;
			if ( 'ask' !== get_post_meta( $id, self::META_STATE, true ) ) {
				continue;
			}
			$why = (string) get_post_meta( $id, self::META_WHY, true );
			delete_post_meta( $id, self::META_CANDIDATES );
			if ( self::add_to( $key, $id, $ctx ) ) {
				update_post_meta( $id, self::META_STATE, 'placed' );
				update_post_meta( $id, self::META_WHY, trim( $why . '; picked on the decisions screen', '; ' ) );
				++$n;
			}
		}
		return $n;
	}

	public static function ignore( array $photo_ids ) {
		foreach ( $photo_ids as $id ) {
			update_post_meta( (int) $id, self::META_STATE, 'ignored' );
			delete_post_meta( (int) $id, self::META_CANDIDATES );
		}
	}

	/** Names a target key for people: "3 Eyed Fish (gallery)" or "Fable (restaurant page, new gallery)". */
	public static function label( $key, array $ctx ) {
		if ( isset( $ctx['galleries'][ $key ] ) ) {
			return get_the_title( $ctx['galleries'][ $key ] );
		}
		$names = $ctx['targets'][ $key ] ?? array( $key );
		/* translators: %s: restaurant name */
		return sprintf( __( '%s (new gallery)', 'dos-saab-gallery' ), $names[0] );
	}

	/* ---------------------------------------------------------------- full scan */

	/**
	 * One batch of the Media Library scan: image IDs above $after, ascending. Dry: counts only. Live: places and marks.
	 * The running tally is kept in the SCAN option. Returns the last ID done, or 0 when finished.
	 */
	public static function scan_batch( $after, $live ) {
		global $wpdb;
		$state = get_option( self::SCAN );
		if ( 0 === (int) $after || ! is_array( $state ) ) {
			$state = array(
				'live'     => (bool) $live,
				'started'  => time(),
				'finished' => 0,
				'seen'     => 0,
				'skipped'  => 0,
				'place'    => 0,
				'ask'      => 0,
				'none'     => 0,
				'new'      => array(),
				'by'       => array(),
				'samples'  => array(),
			);
			set_transient( self::SCAN . '_usage', self::usage_map(), HOUR_IN_SECONDS );
		}
		$usage = get_transient( self::SCAN . '_usage' );
		$usage = is_array( $usage ) ? $usage : array();

		$ids = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%%' AND ID > %d ORDER BY ID ASC LIMIT %d",
					(int) $after,
					self::BATCH
				)
			)
		);
		if ( ! $ids ) {
			$state['finished'] = time();
			update_option( self::SCAN, $state, false );
			delete_transient( self::SCAN . '_usage' );
			return 0;
		}
		_prime_post_caches( $ids, false, true );

		$ctx = self::context();
		foreach ( $ids as $id ) {
			++$state['seen'];
			$row = self::evaluate( $id, $ctx, $usage[ $id ] ?? array() );
			if ( ! $row ) {
				++$state['skipped'];
				continue;
			}
			++$state[ $row['action'] ];
			if ( 'none' === $row['action'] ) {
				continue;
			}
			if ( 'place' === $row['action'] ) {
				$key                  = $row['targets'][0];
				$state['by'][ $key ]  = ( $state['by'][ $key ] ?? 0 ) + 1;
				if ( ! isset( $ctx['galleries'][ $key ] ) ) {
					$state['new'][ $key ] = self::label( $key, $ctx );
				}
			}
			if ( count( $state['samples'] ) < 60 ) {
				$state['samples'][] = array(
					'id'     => $id,
					'title'  => $row['title'],
					'action' => $row['action'],
					'to'     => implode( ' / ', array_map( static fn( $k ) => self::label( $k, $ctx ), $row['targets'] ) ),
					'why'    => $row['why'],
				);
			}
			if ( $live ) {
				self::apply( $row, $ctx );
			} elseif ( 'place' === $row['action'] ) {
				// Dry: later photos for the same new gallery should not count it as new again.
				$ctx['placed'][ $id ] = true;
			}
		}
		$state['labels'] = array();
		foreach ( array_keys( $state['by'] ) as $key ) {
			$state['labels'][ $key ] = self::label( $key, $ctx );
		}
		update_option( self::SCAN, $state, false );
		return (int) end( $ids );
	}

	public static function scan_state() {
		$s = get_option( self::SCAN );
		return is_array( $s ) ? $s : null;
	}

	/** A live scan needs a finished dry run from the last 24 hours. */
	public static function live_allowed( $state, $now ) {
		return is_array( $state ) && empty( $state['live'] ) && ! empty( $state['finished'] ) && ( $now - (int) $state['finished'] ) <= DAY_IN_SECONDS;
	}
}
