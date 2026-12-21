<?php
/**
 * Galleries that may be for the same place, and merging them.
 *
 * Duplicates mostly come from the 2017 album using short names ("Island View") while the 2026 autofill made a
 * gallery from the restaurant page's fuller name ("Island View Market & Deli"). The reviewer confirms each pair on the
 * Needs a decision screen: nothing is merged without the reviewer.
 *
 * A pair is suggested when:
 * - both galleries link the same restaurant page, or
 * - their names match (ignoring "The", punctuation, spaces and a " - City" suffix), or one name's words are all in
 *   the other's (two words or more, or one word of 5+ letters that starts the other name: "Fable" / "Fable Craft
 *   Bar", but never "Pub" / "Ice Harbor Pub").
 * It is never suggested when the two link different restaurant pages (Burger Ranch on Vineyard Dr and on Oregon
 * Ave are two places), when their cities differ, or when the reviewer said "Not the same place".
 *
 * Merging moves the photos into the gallery they keep, keeps its title and address, takes the other's restaurant
 * link if it had none, moves the other to the trash (restorable), and sends the other's address and any old
 * [foogallery] embed of it to the kept gallery.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Duplicates {

	/** Option: list of "a-b" pairs the reviewer said are different places. */
	const NOT_SAME = 'saab_gallery_not_same';

	/** Meta on the kept gallery: slugs of galleries merged into it (several rows). */
	const META_OLD_SLUG = 'saab_gallery_merged_slug';

	/** Meta on the kept gallery: FooGallery IDs of galleries merged into it (several rows). */
	const META_OLD_FOO = 'saab_gallery_merged_foo';

	public static function hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'redirect_merged' ), 1 );
	}

	public static function pair_key( $a, $b ) {
		return min( (int) $a, (int) $b ) . '-' . max( (int) $a, (int) $b );
	}

	/** The name compared: display name without " - City", normalized. */
	private static function name_of( $title ) {
		list( $bare ) = Importer::split_place( $title );
		return Importer::normalize( $bare );
	}

	/** Do two names say the same place? */
	public static function same_name( $a, $b ) {
		$na = self::name_of( $a );
		$nb = self::name_of( $b );
		if ( '' === $na || '' === $nb ) {
			return false;
		}
		if ( $na === $nb || str_replace( ' ', '', $na ) === str_replace( ' ', '', $nb ) ) {
			return true;
		}
		$ta = Importer::tokens( $na );
		$tb = Importer::tokens( $nb );
		foreach ( array( array( $ta, $tb ), array( $tb, $ta ) ) as $pair ) {
			list( $small, $big ) = $pair;
			if ( ! $small || array_diff( $small, $big ) ) {
				continue;
			}
			if ( count( $small ) >= 2 || ( strlen( $small[0] ) >= 5 && $big[0] === $small[0] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Suggested pairs.
	 *
	 * @param array $galleries Each: id, title, place (city or ''), rid (restaurant page ID or 0), rcity (the restaurant
	 *                         page's city or '').
	 * @param array $not_same  Pair keys to leave out.
	 * @return array Each: a, b (gallery IDs, a < b), why.
	 */
	public static function pairs( array $galleries, array $not_same = array() ) {
		$out = array();
		$n   = count( $galleries );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$a = $galleries[ $i ];
				$b = $galleries[ $j ];
				if ( in_array( self::pair_key( $a['id'], $b['id'] ), $not_same, true ) ) {
					continue;
				}
				$why = '';
				if ( $a['rid'] && $a['rid'] === $b['rid'] ) {
					$why = 'both link the same restaurant page';
				} elseif ( $a['rid'] && $b['rid'] ) {
					continue;
				} else {
					$ca = strtolower( trim( $a['place'] ?: ( $a['rcity'] ?? '' ) ) );
					$cb = strtolower( trim( $b['place'] ?: ( $b['rcity'] ?? '' ) ) );
					if ( '' !== $ca && '' !== $cb && $ca !== $cb ) {
						continue;
					}
					if ( self::same_name( $a['title'], $b['title'] ) ) {
						$why = 'the names match';
					}
				}
				if ( $why ) {
					$out[] = array(
						'a'   => min( $a['id'], $b['id'] ),
						'b'   => max( $a['id'], $b['id'] ),
						'why' => $why,
					);
				}
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------- WordPress */

	public static function not_same() {
		$v = get_option( self::NOT_SAME, array() );
		return is_array( $v ) ? $v : array();
	}

	public static function mark_not_same( $a, $b ) {
		$v   = self::not_same();
		$v[] = self::pair_key( $a, $b );
		update_option( self::NOT_SAME, array_values( array_unique( $v ) ), false );
	}

	/** Pairs on the site now. */
	public static function find() {
		$rows = array();
		$all  = get_posts(
			array(
				'post_type'      => Gallery::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $all as $g ) {
			$rid   = (int) get_post_meta( $g->ID, Gallery::META_RESTAURANT, true );
			$rcity = '';
			if ( $rid && taxonomy_exists( 'saab_city' ) ) {
				$terms = get_the_terms( $rid, 'saab_city' );
				$rcity = ( is_array( $terms ) && $terms ) ? $terms[0]->name : '';
			}
			list( , $place ) = Importer::split_place( $g->post_title );
			$rows[]          = array(
				'id'    => (int) $g->ID,
				'title' => html_entity_decode( $g->post_title, ENT_QUOTES, 'UTF-8' ),
				'place' => $place ?: (string) get_post_meta( $g->ID, Gallery::META_PLACE, true ),
				'rid'   => $rid,
				'rcity' => $rcity,
			);
		}
		return self::pairs( $rows, self::not_same() );
	}

	/** Moves $from into $keep. Returns false when either is missing. */
	public static function merge( $keep, $from ) {
		$keep = (int) $keep;
		$from = (int) $from;
		$k    = get_post( $keep );
		$f    = get_post( $from );
		if ( $keep === $from || ! $k || ! $f || Gallery::POST_TYPE !== $k->post_type || Gallery::POST_TYPE !== $f->post_type ) {
			return false;
		}

		Gallery::save_ids( $keep, array_merge( Gallery::ids( $keep ), Gallery::ids( $from ) ) );
		if ( ! get_post_meta( $keep, Gallery::META_RESTAURANT, true ) && get_post_meta( $from, Gallery::META_RESTAURANT, true ) ) {
			update_post_meta( $keep, Gallery::META_RESTAURANT, (int) get_post_meta( $from, Gallery::META_RESTAURANT, true ) );
		}
		if ( ! get_post_meta( $keep, Gallery::META_PLACE, true ) && get_post_meta( $from, Gallery::META_PLACE, true ) ) {
			update_post_meta( $keep, Gallery::META_PLACE, get_post_meta( $from, Gallery::META_PLACE, true ) );
		}
		if ( ! get_post_thumbnail_id( $keep ) && get_post_thumbnail_id( $from ) ) {
			set_post_thumbnail( $keep, get_post_thumbnail_id( $from ) );
		}

		// Addresses and embeds of the merged gallery, and of anything merged into it before.
		add_post_meta( $keep, self::META_OLD_SLUG, $f->post_name );
		foreach ( (array) get_post_meta( $from, self::META_OLD_SLUG ) as $s ) {
			add_post_meta( $keep, self::META_OLD_SLUG, $s );
		}
		$foo = array_merge( array( get_post_meta( $from, Gallery::META_FOO_ID, true ) ), (array) get_post_meta( $from, self::META_OLD_FOO ) );
		foreach ( array_filter( array_map( 'intval', $foo ) ) as $id ) {
			add_post_meta( $keep, self::META_OLD_FOO, $id );
		}

		// A draft that took a published gallery's photos is now the place's gallery: publish it.
		$auto_ready = get_post_meta( $keep, Placer::META_AUTO, true ) && count( Gallery::ids( $keep ) ) >= Placer::MIN_PHOTOS;
		if ( 'publish' !== $k->post_status && ( 'publish' === $f->post_status || $auto_ready ) ) {
			wp_update_post( array( 'ID' => $keep, 'post_status' => 'publish' ) );
		}
		Importer::copy_terms( $keep, (string) get_post_meta( $keep, Gallery::META_PLACE, true ) );
		wp_trash_post( $from );
		Placer::forget();
		return true;
	}

	/** The gallery a merged one went into, by its old slug or FooGallery ID. */
	public static function merged_into( $meta_key, $value ) {
		$found = get_posts(
			array(
				'post_type'      => Gallery::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 1,
				'meta_key'       => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery
				'no_found_rows'  => true,
			)
		);
		return $found ? $found[0] : null;
	}

	/** An old gallery address after a merge: 301 to the gallery it went into. */
	public static function redirect_merged() {
		if ( ! is_404() ) {
			return;
		}
		$slug = sanitize_title( (string) get_query_var( Gallery::POST_TYPE ) );
		if ( '' === $slug ) {
			return;
		}
		$to = self::merged_into( self::META_OLD_SLUG, $slug );
		if ( $to && 'publish' === $to->post_status ) {
			wp_safe_redirect( get_permalink( $to ), 301 );
			exit;
		}
	}
}
