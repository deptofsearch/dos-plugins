<?php
/**
 * Brings the FooGallery album over: one saab_gallery post per FooGallery gallery, same slug, same photos, same order.
 *
 * What it reads (FooGallery's own storage, untouched): `foogallery` posts, each with its ordered attachment IDs in
 * the `foogallery_attachments` meta, and the `foogallery-album` posts whose `foogallery_album_galleries` meta gives the
 * album order. Nothing of FooGallery's is changed or deleted, so FooGallery keeps working until it is switched off.
 *
 * What it writes: a saab_gallery per FooGallery gallery (published, same slug, album position as menu_order), its
 * photo list, the featured image (the first photo), the FooGallery ID it came from, the matching restaurant page and
 * that restaurant's city and cuisine terms. A gallery already imported is updated in place, never duplicated, so the
 * importer can be run again after FooGallery changes.
 *
 * Guard. A live run is refused unless a dry run finished in the last 24 hours AND the plan has not changed since (same
 * fingerprint). The live run then works through the plan 20 galleries per request, so a slow host never times out
 * part-way through a gallery. This follows the rule DoS Toolkit's batch runner enforces (tests/test-batch-guard.php):
 * nothing writes to the site without a recent dry run of the same job.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Importer {

	const FOO_GALLERY     = 'foogallery';
	const FOO_ALBUM       = 'foogallery-album';
	const FOO_ATTACHMENTS = 'foogallery_attachments';
	const FOO_ALBUM_ITEMS = 'foogallery_album_galleries';

	const RECEIPT     = 'saab_gallery_import_receipt';
	const RECEIPT_TTL = 86400;
	const CHUNK       = 20;

	/* ---------------------------------------------------------------- pure helpers (tested) */

	/** "Andrae's Kitchen" and "Andraes Kitchen", "Bacon & Eggs" and "Bacon and Eggs" match. */
	public static function normalize( $name ) {
		$s = strtolower( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) );
		$s = str_replace( array( '&', '’', "'" ), array( ' and ', '', '' ), $s );
		$s = (string) preg_replace( '/[^a-z0-9]+/', ' ', $s );
		$s = (string) preg_replace( '/^the\s+/', '', trim( $s ) );
		return trim( (string) preg_replace( '/\s+/', ' ', $s ) );
	}

	/** "Dicks Drive In - Seattle" → array( 'Dicks Drive In', 'Seattle' ). No suffix → array( name, '' ). */
	public static function split_place( $title ) {
		$title = trim( html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ) );
		if ( preg_match( '/^(.+?)\s+[-–—]\s+([^-–—]+)$/u', $title, $m ) ) {
			return array( trim( $m[1] ), trim( $m[2] ) );
		}
		return array( $title, '' );
	}

	/**
	 * The plan: what the live run would do with each FooGallery gallery.
	 *
	 * @param array $foo         Each: id, title, slug, attachments (int[]), order (album position or null).
	 * @param array $restaurants Normalized restaurant name => restaurant page ID.
	 * @param array $existing    FooGallery ID => array( id, ids ) of a saab_gallery already imported from it.
	 * @return array Each: foo_id, title, slug, name, place, ids, order, restaurant_id, action (create|update|same|skip), note.
	 */
	public static function plan( array $foo, array $restaurants, array $existing ) {
		$plan = array();
		foreach ( $foo as $g ) {
			list( $name, $place ) = self::split_place( $g['title'] );
			$ids                  = Gallery::parse_ids( $g['attachments'] );
			$key                  = self::normalize( $name );
			$rid                  = $restaurants[ $key ] ?? ( $restaurants[ self::normalize( $g['title'] ) ] ?? 0 );
			$row                  = array(
				'foo_id'        => (int) $g['id'],
				'title'         => (string) $g['title'],
				'slug'          => (string) $g['slug'],
				'name'          => $name,
				'place'         => $place,
				'ids'           => $ids,
				'order'         => null === $g['order'] ? 1000 : (int) $g['order'],
				'restaurant_id' => (int) $rid,
				'action'        => 'create',
				'note'          => '',
			);

			if ( ! $ids ) {
				$row['action'] = 'skip';
				$row['note']   = 'no photos';
			} elseif ( isset( $existing[ $g['id'] ] ) ) {
				$row['action'] = $existing[ $g['id'] ]['ids'] === $ids ? 'same' : 'update';
			}
			if ( ! $rid && 'skip' !== $row['action'] ) {
				$row['note'] = 'no restaurant page matched';
			}
			$plan[] = $row;
		}

		usort(
			$plan,
			static function ( $a, $b ) {
				return array( $a['order'], strtolower( $a['title'] ) ) <=> array( $b['order'], strtolower( $b['title'] ) );
			}
		);
		return $plan;
	}

	/** Counts for the report. */
	public static function summary( array $plan ) {
		$s = array(
			'galleries' => count( $plan ),
			'photos'    => 0,
			'create'    => 0,
			'update'    => 0,
			'same'      => 0,
			'skip'      => 0,
			'unmatched' => 0,
		);
		foreach ( $plan as $row ) {
			$s[ $row['action'] ]++;
			if ( 'skip' !== $row['action'] ) {
				$s['photos'] += count( $row['ids'] );
				if ( ! $row['restaurant_id'] ) {
					$s['unmatched']++;
				}
			}
		}
		return $s;
	}

	/** Same plan, same fingerprint: a live run only goes ahead on the plan the dry run showed. */
	public static function fingerprint( array $plan ) {
		$rows = array();
		foreach ( $plan as $row ) {
			$rows[] = array( $row['foo_id'], $row['slug'], $row['ids'], $row['restaurant_id'], $row['action'] );
		}
		return md5( (string) wp_json_encode( $rows ) );
	}

	/** True when a live run may start: a dry run of this exact plan finished within the last 24 hours. */
	public static function live_allowed( $receipt, $fingerprint, $now ) {
		return is_array( $receipt )
			&& ! empty( $receipt['at'] )
			&& ( $now - (int) $receipt['at'] ) <= self::RECEIPT_TTL
			&& isset( $receipt['fingerprint'] )
			&& hash_equals( (string) $receipt['fingerprint'], (string) $fingerprint );
	}

	/* ---------------------------------------------------------------- reading the site */

	public static function foo_present() {
		return post_type_exists( self::FOO_GALLERY ) || (bool) self::foo_posts( self::FOO_GALLERY, 1 );
	}

	/** Works with FooGallery switched off too: the posts and their meta stay in the database. */
	private static function foo_posts( $type, $limit = -1 ) {
		return get_posts(
			array(
				'post_type'        => $type,
				'post_status'      => array( 'publish', 'private', 'draft' ),
				'posts_per_page'   => $limit,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	public static function read_foo() {
		$order = array();
		$pos   = 0;
		foreach ( self::foo_posts( self::FOO_ALBUM ) as $album ) {
			foreach ( (array) get_post_meta( $album->ID, self::FOO_ALBUM_ITEMS, true ) as $gid ) {
				if ( ! isset( $order[ (int) $gid ] ) ) {
					$order[ (int) $gid ] = $pos++;
				}
			}
		}

		$out = array();
		foreach ( self::foo_posts( self::FOO_GALLERY ) as $g ) {
			$out[] = array(
				'id'          => (int) $g->ID,
				'title'       => $g->post_title,
				'slug'        => $g->post_name,
				'attachments' => get_post_meta( $g->ID, self::FOO_ATTACHMENTS, true ),
				'order'       => $order[ (int) $g->ID ] ?? null,
			);
		}
		return $out;
	}

	public static function restaurant_map() {
		$map = array();
		if ( ! post_type_exists( 'saab_restaurant' ) ) {
			return $map;
		}
		$posts = get_posts(
			array(
				'post_type'      => 'saab_restaurant',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		foreach ( $posts as $p ) {
			$key = self::normalize( $p->post_title );
			if ( '' !== $key && ! isset( $map[ $key ] ) ) {
				$map[ $key ] = (int) $p->ID;
			}
		}
		return $map;
	}

	public static function existing_map() {
		$map   = array();
		$posts = get_posts(
			array(
				'post_type'      => Gallery::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		foreach ( $posts as $p ) {
			$foo = (int) get_post_meta( $p->ID, Gallery::META_FOO_ID, true );
			if ( $foo ) {
				$map[ $foo ] = array(
					'id'  => (int) $p->ID,
					'ids' => Gallery::ids( $p->ID ),
				);
			}
		}
		return $map;
	}

	public static function current_plan() {
		return self::plan( self::read_foo(), self::restaurant_map(), self::existing_map() );
	}

	/* ---------------------------------------------------------------- dry run and live run */

	public static function dry_run() {
		$plan    = self::current_plan();
		$receipt = array(
			'at'          => time(),
			'fingerprint' => self::fingerprint( $plan ),
			'summary'     => self::summary( $plan ),
			'user'        => get_current_user_id(),
		);
		update_option( self::RECEIPT, $receipt, false );
		return $plan;
	}

	public static function receipt() {
		$r = get_option( self::RECEIPT );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * One chunk of the live run. Returns the next offset, or null when finished. The plan is rebuilt from the site on
	 * every chunk; the fingerprint check happens once, before the first chunk (Admin::import_live()).
	 */
	public static function live_chunk( array $plan, $offset ) {
		$existing = self::existing_map();
		$rows     = array_slice( $plan, $offset, self::CHUNK );
		foreach ( $rows as $row ) {
			if ( in_array( $row['action'], array( 'skip', 'same' ), true ) ) {
				continue;
			}
			self::apply_row( $row, $existing[ $row['foo_id'] ]['id'] ?? 0 );
		}
		$next = $offset + self::CHUNK;
		return $next < count( $plan ) ? $next : null;
	}

	private static function apply_row( array $row, $post_id ) {
		$data = array(
			'post_type'   => Gallery::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $row['title'],
			'post_name'   => $row['slug'],
			'menu_order'  => $row['order'],
		);
		if ( $post_id ) {
			// Re-import keeps whatever was edited since (title, excerpt, slug); only the photos follow FooGallery.
			$data = array( 'ID' => $post_id );
		} else {
			$data['post_excerpt'] = self::excerpt( $row );
			$post_id              = wp_insert_post( wp_slash( $data ), true );
			if ( is_wp_error( $post_id ) ) {
				return;
			}
		}

		Gallery::save_ids( $post_id, $row['ids'] );
		update_post_meta( $post_id, Gallery::META_FOO_ID, $row['foo_id'] );
		if ( $row['place'] ) {
			update_post_meta( $post_id, Gallery::META_PLACE, $row['place'] );
		}
		if ( ! get_post_thumbnail_id( $post_id ) ) {
			set_post_thumbnail( $post_id, $row['ids'][0] );
		}
		if ( $row['restaurant_id'] && ! get_post_meta( $post_id, Gallery::META_RESTAURANT, true ) ) {
			update_post_meta( $post_id, Gallery::META_RESTAURANT, $row['restaurant_id'] );
		}
		self::copy_terms( $post_id, $row['place'] );
	}

	/** A plain description for search results; Ryan can rewrite it on the gallery's edit screen. */
	private static function excerpt( array $row ) {
		$where = $row['place'] ? $row['name'] . ' in ' . $row['place'] : $row['name'];
		/* translators: 1: number of photos, 2: restaurant (and city) */
		return sprintf( __( '%1$d photos from our visits to %2$s.', 'dos-saab-gallery' ), count( $row['ids'] ), $where );
	}

	/**
	 * City and cuisine from the restaurant's reviews, so the gallery is found the way its reviews are. When no review
	 * gives a city, the album's " - Seattle" suffix is used, but only if a saab_city term of that name already exists:
	 * the importer never adds terms to the site's taxonomies.
	 */
	private static function copy_terms( $post_id, $place ) {
		Gallery::share_taxonomies();
		$reviews = Gallery::reviews( $post_id );
		foreach ( Gallery::SHARED_TAXONOMIES as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$ids = array();
			foreach ( $reviews as $r ) {
				foreach ( (array) wp_get_object_terms( $r->ID, $tax, array( 'fields' => 'ids' ) ) as $tid ) {
					$ids[ (int) $tid ] = (int) $tid;
				}
			}
			if ( ! $ids && 'saab_city' === $tax && $place ) {
				$term = get_term_by( 'name', $place, $tax );
				if ( $term ) {
					$ids[] = (int) $term->term_id;
				}
			}
			if ( $ids ) {
				wp_set_object_terms( $post_id, array_values( $ids ), $tax, false );
			}
		}
	}
}
