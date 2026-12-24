<?php
/**
 * "Where I've Been": on the page of a restaurant the reviewer hasn't eaten at, cards linking to their reviews of
 * similar places.
 *
 * Those pages are otherwise built from Google data alone. This gives each one something only this site has, and
 * sends its readers to the reviews. Everything comes from data already on the pages, so there is no sync to keep.
 *
 * Similar means a shared cuisine category. Ties go to the closer place (in 10-mile bands), then to the one where the
 * reviewer ate more of the dishes this restaurant serves. With no shared cuisine, a shared dish is enough. With
 * neither, the section is left out rather than filled with places that have nothing in common.
 *
 * Loaded by SAAB_Restaurants::init().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'SAAB_Been_There', false ) ) {
	return;
}

class SAAB_Been_There {

	const CACHE_KEY = 'saab_been_there';
	const LIMIT     = 4;
	const BAND      = 10; // Miles.

	/** Categories that say nothing about what a place serves ("Eating in Walla Walla" is a place). */
	const NOT_CUISINE = '/^(uncategorized|best-|eating-|chain-|alcohol-|food-trucks|reviews?$|blog$)/';

	public static function init() {
		add_action( 'save_post_post', array( __CLASS__, 'flush' ) );
		add_action( 'save_post_' . SAAB_Restaurants::POST_TYPE, array( __CLASS__, 'flush' ) );
		add_action( 'trashed_post', array( __CLASS__, 'flush' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'maybe_flush_on_meta' ), 10, 3 );
		}
	}

	public static function flush() {
		delete_transient( self::CACHE_KEY );
	}

	public static function maybe_flush_on_meta( $meta_id, $object_id, $meta_key ) {
		if ( in_array( $meta_key, array( 'saab_linked_posts', 'saab_ryan_dishes', 'saab_locations' ), true ) ) {
			self::flush();
		}
	}

	/* ---------------------------------------------------------------------
	 * Matching
	 * ------------------------------------------------------------------- */

	/** Category ID => short name ("Mexican Cuisine"), cuisines only. */
	private static function cuisines( $post_id ) {
		$out = array();
		foreach ( get_the_category( $post_id ) as $term ) {
			if ( ! preg_match( self::NOT_CUISINE, $term->slug ) ) {
				$out[ (int) $term->term_id ] = SAAB_Restaurant_Browse::short_cuisine( $term->name );
			}
		}
		return $out;
	}

	private static function coordinates( $post_id ) {
		$locations = SAAB_Restaurants::get_json_meta( $post_id, 'saab_locations' );
		$first     = isset( $locations[0] ) && is_array( $locations[0] ) ? $locations[0] : array();
		return isset( $first['lat'], $first['lng'] ) && is_numeric( $first['lat'] ) && is_numeric( $first['lng'] )
			? array( (float) $first['lat'], (float) $first['lng'] )
			: null;
	}

	/** Miles between two points, or null when either is unknown. */
	public static function miles( $a, $b ) {
		if ( ! $a || ! $b ) {
			return null;
		}
		$lat = deg2rad( $b[0] - $a[0] );
		$lng = deg2rad( $b[1] - $a[1] );
		$h   = sin( $lat / 2 ) ** 2 + cos( deg2rad( $a[0] ) ) * cos( deg2rad( $b[0] ) ) * sin( $lng / 2 ) ** 2;
		return 3958.8 * 2 * asin( min( 1, sqrt( $h ) ) );
	}

	/** Every reviewed restaurant, reduced to what matching and a card need. */
	private static function reviewed() {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$out   = array();
		$posts = get_posts( array(
			'post_type'      => SAAB_Restaurants::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array( 'key' => 'saab_linked_posts', 'value' => array( '', '[]' ), 'compare' => 'NOT IN' ),
			),
		) );
		foreach ( $posts as $post ) {
			$reviews = array();
			foreach ( SAAB_Restaurants::get_linked_posts_newest_first( $post->ID ) as $review ) {
				if ( 'publish' === $review->post_status ) {
					$reviews[] = (int) $review->ID;
				}
			}
			if ( ! $reviews ) {
				continue;
			}

			$dishes = array();
			foreach ( SAAB_Restaurants::get_ryan_dishes( $post->ID ) as $dish ) {
				// "Lunch at Ice Harbor" is a visit, and "Salads" on its own says nothing.
				if ( preg_match( '/\s(at|from)\s/i', $dish['name'] ) || SAAB_Dishes::is_generic( $dish['name'] ) ) {
					continue;
				}
				$dishes[] = array( 'name' => $dish['name'], 'post_id' => (int) $dish['post_id'], 'photo_id' => (int) $dish['photo_id'] );
			}

			$out[] = array(
				'id'       => (int) $post->ID,
				'name'     => $post->post_title,
				'city'     => SAAB_Restaurants::get_city_name( $post->ID ),
				'cuisines' => self::cuisines( $post->ID ),
				'at'       => self::coordinates( $post->ID ),
				'dishes'   => $dishes,
				'reviews'  => $reviews,
			);
		}

		set_transient( self::CACHE_KEY, $out, 12 * HOUR_IN_SECONDS );
		return $out;
	}

	/** Names of what a restaurant serves: its menu, plus the dishes Google reviewers mention. */
	private static function served( $post_id ) {
		$names = array();
		foreach ( array( 'saab_popular_dishes', 'saab_menu' ) as $key ) {
			foreach ( SAAB_Restaurants::get_json_meta( $post_id, $key ) as $row ) {
				$name = is_array( $row ) ? ( ! empty( $row['name'] ) ? $row['name'] : ( ! empty( $row['item'] ) ? $row['item'] : '' ) ) : '';
				if ( is_string( $name ) && '' !== $name && ! SAAB_Dishes::is_generic( $name ) ) {
					$names[] = $name;
				}
			}
		}
		return array_unique( $names );
	}

	/** @return array[] Up to LIMIT reviewed places, best match first, each with `shared` and `matched` added. */
	public static function find( $post_id ) {
		$cuisines = self::cuisines( $post_id );
		$at       = self::coordinates( $post_id );
		$served   = self::served( $post_id );

		$found = array();
		foreach ( self::reviewed() as $place ) {
			if ( $place['id'] === (int) $post_id ) {
				continue;
			}
			$place['shared']  = array_intersect_key( $cuisines, $place['cuisines'] );
			$place['matched'] = array();
			foreach ( $place['dishes'] as $i => $dish ) {
				foreach ( $served as $name ) {
					if ( SAAB_Dishes::same( $dish['name'], $name ) ) {
						$place['matched'][] = $i;
						break;
					}
				}
			}
			if ( ! $place['shared'] && ! $place['matched'] ) {
				continue;
			}
			$miles          = self::miles( $at, $place['at'] );
			$place['miles'] = null === $miles ? 9999 : $miles;
			$found[]        = $place;
		}

		usort( $found, function ( $a, $b ) {
			return array( count( $b['shared'] ), (int) floor( $a['miles'] / self::BAND ), count( $b['matched'] ), $a['miles'], $a['name'] )
				<=> array( count( $a['shared'] ), (int) floor( $b['miles'] / self::BAND ), count( $a['matched'] ), $b['miles'], $b['name'] );
		} );

		return array_slice( $found, 0, self::LIMIT );
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------- */

	/** The opening words of a review, as written. */
	private static function line( $review ) {
		$text = '' !== trim( $review->post_excerpt ) ? $review->post_excerpt : strip_shortcodes( $review->post_content );
		// A space where a tag was, or "…</h2><p>…" runs two words together.
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $text ) ), ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		return wp_trim_words( $text, 22, '…' );
	}

	/** One place as card data, or null when its review is gone since the list was cached. */
	private static function card( $place ) {
		// Lead with the dishes this restaurant serves too, and link to the review of the first of them.
		$order = array_merge( $place['matched'], array_diff( array_keys( $place['dishes'] ), $place['matched'] ) );
		$lead  = $place['matched'] ? $place['dishes'][ $place['matched'][0] ] : null;

		$review = null;
		foreach ( array_merge( $lead ? array( $lead['post_id'] ) : array(), $place['reviews'] ) as $id ) {
			$post = get_post( $id );
			if ( $post && 'publish' === $post->post_status ) {
				$review = $post;
				break;
			}
		}
		if ( ! $review ) {
			return null;
		}

		$dishes = array();
		foreach ( array_slice( $order, 0, 3 ) as $i ) {
			$dishes[] = $place['dishes'][ $i ]['name'];
		}

		$is_lead = $lead && (int) $review->ID === $lead['post_id'];
		return array(
			'url'      => get_permalink( $review ),
			'name'     => $place['name'],
			'city'     => $place['city'],
			'dishes'   => $dishes,
			'photo_id' => $is_lead && $lead['photo_id'] ? $lead['photo_id'] : (int) get_post_thumbnail_id( $review ),
			'line'     => self::line( $review ),
		);
	}

	/**
	 * One sentence above the cards. It doesn't say "I haven't eaten here": the hit list or the empty take above
	 * already does, and saying it twice was a bug once (0.8.2).
	 */
	private static function intro( $places ) {
		$shared = array();
		foreach ( $places as $place ) {
			$shared += $place['shared'];
		}
		if ( ! $shared ) {
			return 'Here\'s where I\'ve had some of the same dishes.';
		}
		return sprintf( 'If you like %s, here\'s where I\'ve eaten.', implode( ' or ', array_slice( $shared, 0, 2 ) ) );
	}

	/** The section, or '' on a page the reviewer has eaten at or when nothing is similar. */
	public static function render( $post_id ) {
		if ( SAAB_Restaurants::is_reviewed( $post_id ) ) {
			return '';
		}

		$places = array();
		$cards  = array();
		foreach ( self::find( $post_id ) as $place ) {
			$card = self::card( $place );
			if ( $card ) {
				$places[] = $place;
				$cards[]  = $card;
			}
		}
		if ( ! $cards ) {
			return '';
		}

		ob_start();
		?>
		<section class="saab-restaurant__been">
			<h2>Where I've Been That's Similar</h2>
			<p class="saab-restaurant__been-intro"><?php echo esc_html( self::intro( $places ) ); ?></p>
			<ul>
				<?php foreach ( $cards as $card ) : ?>
					<li>
						<a href="<?php echo esc_url( $card['url'] ); ?>">
							<span class="saab-restaurant__been-photo">
								<?php
								if ( $card['photo_id'] ) {
									echo wp_get_attachment_image( $card['photo_id'], 'medium_large', false, array(
										'loading' => 'lazy',
										'sizes'   => '(max-width: 600px) 100vw, (max-width: 1000px) 50vw, 280px',
										'alt'     => $card['dishes'] ? $card['dishes'][0] . ' at ' . $card['name'] : $card['name'],
									) );
								}
								?>
							</span>
							<span class="saab-restaurant__been-body">
								<strong><?php echo esc_html( $card['name'] ); ?></strong>
								<?php if ( '' !== $card['city'] ) : ?>
									<span class="saab-restaurant__been-city"><?php echo esc_html( $card['city'] ); ?></span>
								<?php endif; ?>
								<?php if ( $card['dishes'] ) : ?>
									<span class="saab-restaurant__been-dishes">I had: <?php echo esc_html( implode( ', ', $card['dishes'] ) ); ?></span>
								<?php endif; ?>
								<?php if ( '' !== $card['line'] ) : ?>
									<span class="saab-restaurant__been-line"><?php echo esc_html( $card['line'] ); ?></span>
								<?php endif; ?>
							</span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
		return ob_get_clean();
	}
}
