<?php
/**
 * Thin pages module: asks search engines to skip the pages with too little on them, and sends each restaurant-name
 * archive to the restaurant's directory page.
 *
 * Nothing is unpublished. A skipped page still loads, its links still count ("noindex, follow"), and switching the
 * module off removes every noindex at once.
 *
 * Three rules, chosen from a dry run joined with 90 days of Search Console data (2026-12-24):
 *
 * 1. Restaurant pages: only the pages listed in data/thin-pages.json, and only while they are still thin. The list is
 *    the directory pages with no review, weak data, no search clicks and under 100 impressions. A rule on page data
 *    alone would also have hidden pages that bring in readers (Richland Food Truck Hub: 112 clicks, no menu), and
 *    this plugin can't see search data, so the list carries that half of the decision. A listed page comes back by
 *    itself once it is reviewed or its data fills in. A new page is never hidden by surprise.
 * 2. Archives: tags with fewer than three posts, and the other review archives with one. Counted live, so an archive
 *    comes back by itself when it grows.
 * 3. Restaurant-name archives (/restaurant/<name>/) listed in data/thin-pages.json redirect to that restaurant's
 *    page, so one place has one address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'SAAB_Thin_Pages', false ) ) {
	return;
}

class SAAB_Thin_Pages {

	const POST_TYPE = 'saab_restaurant';

	/** Per-page choice: '' (the rules decide), 'index' or 'noindex'. */
	const OVERRIDE_KEY = 'saab_search_visibility';

	/** The review taxonomy whose archives duplicate the restaurant pages. Same name as the post type, not the same thing. */
	const RESTAURANT_TAX = 'saab_restaurant';

	/** A restaurant page with fewer Google reviews than this counts as weak. */
	const MIN_REVIEWS = 20;

	/** Taxonomy => fewest posts an archive needs to stay in search. */
	const MIN_POSTS = array(
		'post_tag'        => 3,
		'saab_restaurant' => 2,
		'saab_city'       => 2,
		'saab_cuisine'    => 2,
		'saab_dish'       => 2,
		'saab_meal'       => 2,
		'saab_venue'      => 2,
		'saab_chain'      => 2,
	);

	private static $data = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ), 11 );

		add_filter( 'saab_seo_noindex', array( __CLASS__, 'filter_seo_noindex' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'filter_robots' ), PHP_INT_MAX );

		// Before core's redirect_canonical (10), so an archive goes to its page in one hop.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'send_header' ), 11 );

		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'filter_sitemap_posts' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'filter_sitemap_terms' ), 10, 2 );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( __CLASS__, 'save_meta_box' ) );
	}

	/** data/thin-pages.json: { restaurants: [slug], redirects: { term slug: page slug } }. */
	private static function data() {
		if ( null === self::$data ) {
			$raw        = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/data/thin-pages.json' ), true );
			self::$data = array(
				'restaurants' => isset( $raw['restaurants'] ) ? array_flip( $raw['restaurants'] ) : array(),
				'redirects'   => isset( $raw['redirects'] ) ? $raw['redirects'] : array(),
			);
		}
		return self::$data;
	}

	/* ---------------------------------------------------------------------
	 * The rules
	 * ------------------------------------------------------------------- */

	public static function is_restaurant_hidden( $post_id ) {
		$choice = get_post_meta( $post_id, self::OVERRIDE_KEY, true );
		if ( 'index' === $choice || 'noindex' === $choice ) {
			return 'noindex' === $choice;
		}

		$post = get_post( $post_id );
		if ( ! $post || ! isset( self::data()['restaurants'][ $post->post_name ] ) ) {
			return false;
		}

		return ! self::is_reviewed( $post ) && self::is_weak( $post_id );
	}

	/** Has the reviewer eaten here: a linked review, a dish of theirs, or a written take. */
	private static function is_reviewed( $post ) {
		return self::rows( $post->ID, 'saab_linked_posts' )
			|| self::rows( $post->ID, 'saab_ryan_dishes' )
			|| '' !== trim( wp_strip_all_tags( $post->post_content ) );
	}

	private static function is_weak( $post_id ) {
		return ! self::rows( $post_id, 'saab_menu' )
			|| ! self::rows( $post_id, 'saab_popular_dishes' )
			|| (int) get_post_meta( $post_id, 'saab_review_count', true ) < self::MIN_REVIEWS;
	}

	/** Read here rather than through SAAB_Restaurants, which is a separate module and may be off. */
	private static function rows( $post_id, $key ) {
		$rows = json_decode( (string) get_post_meta( $post_id, $key, true ), true );
		return is_array( $rows ) ? $rows : array();
	}

	public static function is_term_hidden( $term ) {
		return isset( self::MIN_POSTS[ $term->taxonomy ] ) && (int) $term->count < self::MIN_POSTS[ $term->taxonomy ];
	}

	/** The restaurant page an archive redirects to, or '' when it has none or the page isn't published. */
	public static function redirect_target( $term ) {
		$redirects = self::data()['redirects'];
		if ( self::RESTAURANT_TAX !== $term->taxonomy || ! isset( $redirects[ $term->slug ] ) ) {
			return '';
		}

		$pages = get_posts( array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'publish',
			'name'           => $redirects[ $term->slug ],
			'posts_per_page' => 1,
			'no_found_rows'  => true,
		) );

		return $pages ? (string) get_permalink( $pages[0] ) : '';
	}

	/** Whether the page being served should stay out of search. */
	public static function is_current_hidden() {
		if ( is_singular( self::POST_TYPE ) ) {
			return self::is_restaurant_hidden( get_queried_object_id() );
		}
		if ( is_tag() || is_tax() ) {
			$term = get_queried_object();
			return $term instanceof WP_Term && self::is_term_hidden( $term );
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------- */

	/** The SEO module prints its own robots tag; this turns it to noindex so the page never says both. */
	public static function filter_seo_noindex( $noindex ) {
		return $noindex || self::is_current_hidden();
	}

	/** Core's robots tag, for when the SEO module is off. */
	public static function filter_robots( $robots ) {
		if ( self::is_current_hidden() ) {
			unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	public static function send_header() {
		if ( ! headers_sent() && self::is_current_hidden() ) {
			header( 'X-Robots-Tag: noindex, follow', true );
		}
	}

	public static function maybe_redirect() {
		if ( is_feed() || ! is_tax( self::RESTAURANT_TAX ) ) {
			return;
		}
		$term = get_queried_object();
		$url  = $term instanceof WP_Term ? self::redirect_target( $term ) : '';
		if ( '' !== $url ) {
			wp_safe_redirect( $url, 301, 'DoS SAAB Toolkit' );
			exit;
		}
	}

	/* ---------------------------------------------------------------------
	 * Sitemap: never list a page that asks not to be indexed, or one that redirects
	 * ------------------------------------------------------------------- */

	public static function filter_sitemap_posts( $args, $post_type ) {
		if ( self::POST_TYPE !== $post_type ) {
			return $args;
		}

		$query = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
		);
		$slugs = array_map( 'strval', array_keys( self::data()['restaurants'] ) );
		$check = $slugs ? get_posts( $query + array( 'post_name__in' => $slugs ) ) : array();
		$check = array_merge( $check, get_posts( $query + array(
			'meta_key'   => self::OVERRIDE_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value' => 'noindex', // phpcs:ignore WordPress.DB.SlowDBQuery
		) ) );

		$hidden = array();
		foreach ( $check as $post ) {
			if ( self::is_restaurant_hidden( $post->ID ) ) {
				$hidden[] = (int) $post->ID;
			}
		}
		if ( $hidden ) {
			$already              = isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array();
			$args['post__not_in'] = array_values( array_unique( array_merge( $already, $hidden ) ) );
		}

		return $args;
	}

	public static function filter_sitemap_terms( $args, $taxonomy ) {
		if ( ! isset( self::MIN_POSTS[ $taxonomy ] ) ) {
			return $args;
		}

		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true ) );
		if ( is_wp_error( $terms ) ) {
			return $args;
		}

		$hidden = array();
		foreach ( $terms as $term ) {
			if ( self::is_term_hidden( $term ) || '' !== self::redirect_target( $term ) ) {
				$hidden[] = (int) $term->term_id;
			}
		}
		if ( $hidden ) {
			$already         = isset( $args['exclude'] ) ? (array) $args['exclude'] : array();
			$args['exclude'] = array_values( array_unique( array_merge( $already, $hidden ) ) );
		}

		return $args;
	}

	/* ---------------------------------------------------------------------
	 * Editor: the per-page choice
	 * ------------------------------------------------------------------- */

	public static function register_meta() {
		register_post_meta( self::POST_TYPE, self::OVERRIDE_KEY, array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => true,
			'sanitize_callback' => array( __CLASS__, 'sanitize_choice' ),
			'auth_callback'     => function () {
				return current_user_can( 'edit_posts' );
			},
		) );
	}

	public static function sanitize_choice( $value ) {
		return in_array( $value, array( 'index', 'noindex' ), true ) ? $value : '';
	}

	public static function add_meta_box() {
		add_meta_box( 'saab-search-visibility', 'Search engines', array( __CLASS__, 'render_meta_box' ), self::POST_TYPE, 'side', 'default' );
	}

	public static function render_meta_box( $post ) {
		wp_nonce_field( 'saab_thin_save', 'saab_thin_nonce' );
		$choice = self::sanitize_choice( get_post_meta( $post->ID, self::OVERRIDE_KEY, true ) );
		?>
		<p>
			<label for="saab_search_visibility"><strong>Show in Google</strong></label><br>
			<select id="saab_search_visibility" name="saab_search_visibility" class="widefat">
				<option value="" <?php selected( $choice, '' ); ?>>Automatic</option>
				<option value="index" <?php selected( $choice, 'index' ); ?>>Always show</option>
				<option value="noindex" <?php selected( $choice, 'noindex' ); ?>>Always hide</option>
			</select>
		</p>
		<p class="description">
			Right now: <strong><?php echo self::is_restaurant_hidden( $post->ID ) ? 'hidden' : 'shown'; ?></strong>.
			Automatic hides a page only if it is on the thin-page list, and shows it again once you review the place.
		</p>
		<?php
	}

	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['saab_thin_nonce'] ) || ! wp_verify_nonce( $_POST['saab_thin_nonce'], 'saab_thin_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$choice = self::sanitize_choice( isset( $_POST['saab_search_visibility'] ) ? wp_unslash( $_POST['saab_search_visibility'] ) : '' );
		if ( '' === $choice ) {
			delete_post_meta( $post_id, self::OVERRIDE_KEY );
		} else {
			update_post_meta( $post_id, self::OVERRIDE_KEY, $choice );
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings page: what the rules are doing right now
	 * ------------------------------------------------------------------- */

	public static function render_settings_fields() {
		$sitemap = self::filter_sitemap_posts( array(), self::POST_TYPE );
		$pages   = isset( $sitemap['post__not_in'] ) ? count( $sitemap['post__not_in'] ) : 0;

		$archives  = 0;
		$redirects = 0;
		foreach ( array_keys( self::MIN_POSTS ) as $taxonomy ) {
			$terms = taxonomy_exists( $taxonomy ) ? get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => true ) ) : array();
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				if ( '' !== self::redirect_target( $term ) ) {
					$redirects++;
				} elseif ( self::is_term_hidden( $term ) ) {
					$archives++;
				}
			}
		}
		?>
		<tr>
			<th scope="row">Right now</th>
			<td>
				<p><?php echo (int) $pages; ?> restaurant pages and <?php echo (int) $archives; ?> archives are hidden from search engines.
					<?php echo (int) $redirects; ?> restaurant-name archives redirect to the restaurant's page.</p>
				<p class="description">To change one restaurant, use the "Search engines" box when editing it.</p>
			</td>
		</tr>
		<?php
	}
}
