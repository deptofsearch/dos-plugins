<?php
/**
 * Which gallery a Media Library photo belongs in, from words only.
 *
 * The reviewer's rule: nothing is decided by looking at a photo. The only evidence used here is what they and the site already
 * say about it:
 *
 * 1. Where the photo is used. A review that shows it (as its featured image or in its body) is tagged with a
 *    saab_restaurant term. That is the strongest evidence, because the reviewer put it there.
 * 2. The photo's title, as they or their content pipeline wrote it: "Fried Pickles at 3 Eyed Fish", "inca",
 *    "Cold Diggers – Moses Lake". Text after " at " is read first.
 * 3. The file name, when the title says nothing ("bruchis-cheesesteak-overhead.jpg"). Camera names (IMG_2889) and
 *    phone UUIDs say nothing and are skipped.
 *
 * One clear answer: the photo goes in that gallery. Two or more: it waits on the "Needs a decision" screen. None:
 * it is left alone.
 *
 * Pure functions, no WordPress, so tests/test-saab-gallery-matcher.php can run them.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Matcher {

	/** More candidates than this means the words are generic ("burger", "pizza"): not worth asking about. */
	const MAX_CANDIDATES = 4;

	/**
	 * Index of everything a photo can be placed in.
	 *
	 * @param array $targets key => names[]. Key 'r:<restaurant page ID>' or 'g:<gallery ID>'; names are the gallery
	 *                       name and the restaurant page title, any of which may appear in a photo title.
	 */
	public static function index( array $targets ) {
		$idx = array(
			'exact'   => array(),
			'compact' => array(),
			'tokens'  => array(),
			'label'   => array(),
		);
		foreach ( $targets as $key => $names ) {
			foreach ( (array) $names as $name ) {
				list( $bare ) = Importer::split_place( $name );
				foreach ( array_unique( array( $name, $bare ) ) as $n ) {
					$norm = Importer::normalize( $n );
					if ( '' === $norm ) {
						continue;
					}
					$idx['exact'][ $norm ][ $key ]                         = true;
					$idx['compact'][ str_replace( ' ', '', $norm ) ][ $key ] = true;
					$idx['tokens'][ $key ][]                                = Importer::tokens( $norm );
				}
				if ( ! isset( $idx['label'][ $key ] ) ) {
					$idx['label'][ $key ] = $name;
				}
			}
		}
		return $idx;
	}

	/** Targets a name points at: exact (spaces ignored, so "el fatcat" is El Fat Cat), else by words. */
	public static function candidates( $name, array $idx ) {
		$norm = Importer::normalize( $name );
		if ( '' === $norm ) {
			return array();
		}
		if ( isset( $idx['exact'][ $norm ] ) ) {
			return array_keys( $idx['exact'][ $norm ] );
		}
		$compact = str_replace( ' ', '', $norm );
		if ( isset( $idx['compact'][ $compact ] ) ) {
			return array_keys( $idx['compact'][ $compact ] );
		}
		$words = Importer::tokens( $norm );
		if ( ! $words ) {
			return array();
		}
		$found = array();
		foreach ( $idx['tokens'] as $key => $lists ) {
			foreach ( $lists as $t ) {
				if ( ! $t ) {
					continue;
				}
				// Every word of the name is in the target's: "Bin 20" → "Bin No. 20 Wine Bar & Restaurant".
				$name_in_target = ! array_diff( $words, $t );
				// Every word of the target is in the name: "Fable Bacon Smash" → Fable. A one-word target only counts
				// when it is long enough to mean something and is the name's first word, so "Graze" does not claim
				// "grazed short rib" and "Pub" does not claim "pub burger at Ice Harbor".
				$target_in_name = count( $t ) >= 2
					? ! array_diff( $t, $words )
					: ( strlen( $t[0] ) >= 5 && $words[0] === $t[0] );
				if ( $name_in_target || $target_in_name ) {
					$found[ $key ] = true;
					break;
				}
			}
		}
		return count( $found ) > self::MAX_CANDIDATES ? array() : array_keys( $found );
	}

	/** A title or file name that says nothing about the place: camera names, UUIDs, bare numbers. */
	public static function is_noise( $text ) {
		$t = strtolower( trim( (string) $text ) );
		return '' === $t
			|| (bool) preg_match( '/^(img|dsc|dscn|pxl|photo|image|screenshot|fullsizerender)?[\s_-]*[0-9_ -]+(\s*\(\d+\))?$/', $t )
			|| (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $t );
	}

	/** "Fried Pickles at 3 Eyed Fish" → "3 Eyed Fish"; "Chicken bowl at Fable, Richland" → "Fable". */
	public static function venue_phrase( $title ) {
		$t = html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' );
		if ( ! preg_match( '/\s(?:at|@)\s+(.+)$/iu', $t, $m ) ) {
			return '';
		}
		$v = preg_replace( '/,\s*[^,]+$/', '', trim( $m[1] ) );
		list( $v ) = Importer::split_place( $v );
		return trim( (string) $v );
	}

	/** "bruchis-cheesesteak-overhead-scaled-1.jpg" → "bruchis cheesesteak overhead". */
	public static function from_filename( $file ) {
		$f = strtolower( (string) pathinfo( (string) $file, PATHINFO_FILENAME ) );
		$f = (string) preg_replace( '/-(scaled|rotated|e\d{6,})/', '', $f );
		$f = (string) preg_replace( '/(-\d{1,4})+$/', '', $f );
		return trim( str_replace( array( '-', '_' ), ' ', $f ) );
	}

	/**
	 * The decision for one photo.
	 *
	 * @param string   $title     Attachment title.
	 * @param string   $file      File name.
	 * @param string[] $used_as   saab_restaurant names of the reviews that show the photo.
	 * @param array    $idx       From index().
	 * @return array action (place|ask|none), targets (keys), why (plain words for the dashboard).
	 */
	public static function decide( $title, $file, array $used_as, array $idx ) {
		$title = html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' );

		$from_use = array();
		foreach ( $used_as as $name ) {
			$from_use = array_merge( $from_use, self::candidates( $name, $idx ) );
		}
		$from_use = array_values( array_unique( $from_use ) );

		$from_title = array();
		$why_title  = '';
		if ( ! self::is_noise( $title ) ) {
			$venue = self::venue_phrase( $title );
			if ( '' !== $venue ) {
				$from_title = self::candidates( $venue, $idx );
			}
			if ( ! $from_title ) {
				list( $bare ) = Importer::split_place( $title );
				$from_title   = self::candidates( $bare, $idx );
			}
			$why_title = 'title "' . $title . '"';
		}
		if ( ! $from_title ) {
			$name = self::from_filename( $file );
			if ( ! self::is_noise( $name ) ) {
				$from_title = self::candidates( $name, $idx );
				$why_title  = 'file name "' . $file . '"';
			}
		}

		$why_use = $used_as ? 'used in a review of ' . implode( ' / ', array_unique( $used_as ) ) : '';

		if ( $from_use ) {
			if ( 1 === count( $from_use ) && ( ! $from_title || in_array( $from_use[0], $from_title, true ) ) ) {
				return self::result( 'place', $from_use, $why_use );
			}
			$both = array_values( array_intersect( $from_use, $from_title ) );
			if ( 1 === count( $both ) ) {
				return self::result( 'place', $both, $why_use . ', ' . $why_title );
			}
			return self::result( 'ask', array_values( array_unique( array_merge( $from_use, $from_title ) ) ), trim( $why_use . ( $from_title ? ', ' . $why_title : '' ), ', ' ) );
		}
		if ( 1 === count( $from_title ) ) {
			return self::result( 'place', $from_title, $why_title );
		}
		if ( $from_title ) {
			return self::result( 'ask', $from_title, $why_title . ' fits more than one restaurant' );
		}
		return self::result( 'none', array(), '' );
	}

	private static function result( $action, array $targets, $why ) {
		return array(
			'action'  => $action,
			'targets' => array_values( $targets ),
			'why'     => $why,
		);
	}
}
