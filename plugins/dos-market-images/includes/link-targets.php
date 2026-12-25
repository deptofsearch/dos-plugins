<?php
/**
 * DoS - Market Images: headings and links that point at the city pages people search for.
 *
 * A link audit (2026-12-25) found that city pages had no main heading, that state pages gave most of
 * their city links to pages kept out of Google, and that old posts repeated the same two phrases as
 * links to the homepage about 2,000 times. Search Console shows people search "<city> home values", so
 * Department of Search LLC approved three fixes, all made at display time so saved content is untouched:
 *
 * - City pages (template v2) open with an <h1> built from the page title.
 * - State pages list the cities Google may index first. The rest move to a folded list below. The
 *   `_revnm_noindex` flag is read on each render, so a city moves up by itself once its flag is cleared.
 * - Posts Google may index link once to their city page. Their other homepage links become plain text.
 *
 * It starts on a few trial pages (dos_mi_link_targets_trial()). POST revnm/v1/link-targets
 * {"mode":"all"} turns it on everywhere, "trial" goes back and "off" stops it, with no release.
 *
 * The filter `dos_mi_link_targets` (false) turns all of it off. It is passed 'heading', 'states' or
 * 'posts', so one part can be turned off alone.
 */

defined( 'ABSPATH' ) || exit;

define( 'DOS_MI_LINK_TARGETS_MODE', 'dos_mi_link_targets_mode' );

/** The pages that get the changes in trial mode. */
function dos_mi_link_targets_trial() {
	return array(
		'kennewick-wa',
		'houston-tx',
		'washington',
		'texas',
		'how-high-walk-scores-affect-home-prices-in-seattle',
		'sound-transit-light-rail-plans-in-everett-and-their-potential-impact-on-home-values',
	);
}

/** 'trial' (the default), 'all' or 'off'. */
function dos_mi_link_targets_mode() {
	$mode = get_option( DOS_MI_LINK_TARGETS_MODE, 'trial' );
	return in_array( $mode, array( 'trial', 'all', 'off' ), true ) ? $mode : 'trial';
}

/** True when this page or post, by slug, gets the changes in the current mode. */
function dos_mi_link_targets_on( $slug ) {
	$mode = dos_mi_link_targets_mode();
	return 'all' === $mode || ( 'trial' === $mode && in_array( (string) $slug, dos_mi_link_targets_trial(), true ) );
}

/** True unless turned off with the `dos_mi_link_targets` filter. */
function dos_mi_link_targets_enabled( $part ) {
	return (bool) apply_filters( 'dos_mi_link_targets', true, $part );
}

/* ---------- City pages: the main heading ---------- */

/** "Kennewick WA Home Values: What's My Home Worth (Dec 2026)" => "Kennewick, WA home values: what's my home worth?", or ''. */
function dos_mi_city_heading_text( $title ) {
	$title = trim( html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES, 'UTF-8' ) );
	if ( ! preg_match( '/^(.+) ([A-Z]{2}) (Home Values|Homes For Sale):/', $title, $m ) ) {
		return '';
	}
	return $m[1] . ', ' . $m[2] . ' ' . strtolower( $m[3] ) . ': what’s my home worth?';
}

/** The v2 city content with its <h1> under the breadcrumb. Unchanged when the content already has one. */
function dos_mi_city_heading( $content, $title ) {
	$at = strpos( $content, '<div class="revnm-city revnm-city--v2"' );
	if ( false === $at || false !== stripos( $content, '<h1' ) || ! dos_mi_link_targets_enabled( 'heading' ) ) {
		return $content;
	}
	$text = dos_mi_city_heading_text( $title );
	$nav  = strpos( $content, '<nav class="revnm-crumbs"', $at );
	$end  = false === $nav ? false : strpos( $content, '</nav>', $nav );
	if ( '' === $text || false === $end ) {
		return $content;
	}
	$end += strlen( '</nav>' );
	$h1   = '<h1 class="revnm-h1" style="margin:0 0 10px;font-size:clamp(24px,3.6vw,32px);line-height:1.2;font-weight:700;">' . esc_html( $text ) . '</h1>';
	return substr( $content, 0, $end ) . $h1 . substr( $content, $end );
}

/* ---------- State pages: indexable cities first ---------- */

/** Of these page slugs, the ones flagged noindex. One query, no cache, so a cleared flag shows at once. */
function dos_mi_flagged_slugs( $slugs ) {
	global $wpdb;
	$slugs = array_values( array_unique( array_map( 'strval', (array) $slugs ) ) );
	if ( ! $slugs ) {
		return array();
	}
	$in = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
	return (array) $wpdb->get_col(
		$wpdb->prepare(
			"SELECT p.post_name FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = '1' WHERE p.post_type = 'page' AND p.post_status = 'publish' AND p.post_parent = 0 AND p.post_name IN ($in)", // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $in holds only %s placeholders.
			array_merge( array( DOS_MI_NOINDEX_META ), $slugs )
		)
	);
}

/** The state page's own table markup for a list of [name, link html], A to Z, three columns read downwards. */
function dos_mi_state_table( $cities ) {
	usort(
		$cities,
		function ( $a, $b ) {
			return strcasecmp( $a[0], $b[0] );
		}
	);
	$groups = array();
	foreach ( $cities as $c ) {
		$groups[ strtoupper( substr( $c[0], 0, 1 ) ) ][] = $c[1];
	}
	$html = '';
	$alt  = false;
	foreach ( $groups as $letter => $links ) {
		$html .= '<tr class="rev-band' . ( $alt ? ' alt' : '' ) . '"><td colspan="3">' . esc_html( $letter ) . '</td></tr>';
		$alt   = ! $alt;
		$rows  = (int) ceil( count( $links ) / 3 );
		for ( $r = 0; $r < $rows; $r++ ) {
			$html .= '<tr>';
			for ( $col = 0; $col < 3; $col++ ) {
				$html .= '<td>' . ( isset( $links[ $col * $rows + $r ] ) ? $links[ $col * $rows + $r ] : '' ) . '</td>';
			}
			$html .= '</tr>';
		}
	}
	return '<table><tbody>' . $html . '</tbody></table>';
}

/** A state page's content with its city list split in two. Unchanged when there is nothing to split. */
function dos_mi_state_split( $content ) {
	$re = '#<h3>\s*All Cities in ([^<(]+?)\s*\([\d,]+\)\s*</h3>\s*(<table>.*?</table>)#s';
	if ( false === strpos( $content, 'class="rev-st" data-noun="cities"' ) || ! preg_match( $re, $content, $m, PREG_OFFSET_CAPTURE ) ) {
		return $content;
	}
	if ( ! dos_mi_link_targets_enabled( 'states' ) || ! dos_mi_index_control_enabled() ) {
		return $content;
	}
	if ( ! preg_match_all( '#<a href="[^"]*/([a-z0-9-]+)/?"[^>]*>([^<]+)</a>#', $m[2][0], $links, PREG_SET_ORDER ) || count( $links ) !== substr_count( $m[2][0], '<a ' ) ) {
		return $content; // A link this can't read would be lost, so leave the page alone.
	}
	$flagged = array_flip( dos_mi_flagged_slugs( array_column( $links, 1 ) ) );
	$main    = array();
	$rest    = array();
	foreach ( $links as $l ) {
		$city = array( html_entity_decode( $l[2], ENT_QUOTES, 'UTF-8' ), $l[0] );
		if ( isset( $flagged[ $l[1] ] ) ) {
			$rest[] = $city;
		} else {
			$main[] = $city;
		}
	}
	if ( ! $main || ! $rest ) {
		return $content;
	}
	$html = '<h3>' . $m[1][0] . ' home values by city (' . number_format( count( $main ) ) . ')</h3>' . dos_mi_state_table( $main )
		. '<details class="rev-more" style="margin-top:22px;"><summary style="cursor:pointer;font-weight:700;padding:.5em 0;">Smaller towns and quieter markets in ' . $m[1][0] . ' (' . number_format( count( $rest ) ) . ')</summary>' . dos_mi_state_table( $rest ) . '</details>'
		// The page's own filter box searches both lists, so open the folded one while someone types.
		. '<script>(function(){var d=document.querySelector(".rev-st .rev-more"),i=document.querySelector(".rev-st .rev-search input");if(d&&i){i.addEventListener("input",function(){d.open=!!i.value.trim();});}})();</script>';
	return substr( $content, 0, $m[0][1] ) . $html . substr( $content, $m[0][1] + strlen( $m[0][0] ) );
}

/* ---------- Posts: one link to the city page ---------- */

/** Which city page a post is about, as [name, slug], from the post's slug. Null when it names none. */
function dos_mi_post_city( $post_slug ) {
	$cities = (array) apply_filters(
		'dos_mi_post_cities',
		array(
			'everett' => array( 'Everett', 'everett-wa' ),
			'seattle' => array( 'Seattle', 'seattle-wa' ),
		)
	);
	foreach ( $cities as $word => $city ) {
		if ( preg_match( '/(^|-)' . preg_quote( $word, '/' ) . 's?(-|$)/', (string) $post_slug ) ) {
			return $city;
		}
	}
	return null;
}

/**
 * Homepage links in a post: one becomes a link to the city page, the rest become plain text. The one
 * kept is the first "real estate values near me", or the first other link when the post has none.
 *
 * @param string $content  Post content.
 * @param string $name     City name.
 * @param string $city_url City page URL.
 * @param string $home     Site URL, no trailing slash.
 */
function dos_mi_post_links( $content, $name, $city_url, $home ) {
	$path   = (string) wp_parse_url( $city_url, PHP_URL_PATH );
	$slug   = trim( $path, '/' );
	$prefix = '(?:' . preg_quote( $home, '#' ) . ')?';
	// The old address of the same page still works through a redirect. Link to the page itself.
	$content = preg_replace( '#(<a\b[^>]*href=")' . $prefix . '/' . preg_quote( $slug, '#' ) . '-whats-my-home-worth/?"#', '${1}' . $city_url . '"', $content );
	$linked  = (bool) preg_match( '#<a\b[^>]*href="' . $prefix . '/' . preg_quote( $slug, '#' ) . '/?"#', $content );

	$has_near = (bool) preg_match( '#>\s*real estate values near me\s*</a>#i', $content );

	return preg_replace_callback(
		'#<a\b[^>]*href="(?:' . preg_quote( $home, '#' ) . '/?|/)"[^>]*>((?:(?!</a>).)*)</a>(?=(.{0,8}))#s',
		function ( $m ) use ( &$linked, $has_near, $name, $city_url ) {
			$text = $m[1];
			if ( false !== strpos( $text, '<img' ) ) {
				return $m[0];
			}
			$plain = strtolower( trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ) );
			$near  = 'real estate values near me' === $plain;
			if ( $near ) {
				// "... near me in Everett" already names the place.
				$text = preg_match( '/^\s+in\s/', $m[2] ) ? 'home values' : $name . ' home values';
			}
			if ( $linked || ( $has_near && ! $near ) || preg_match( '/^what.s my /u', $plain ) ) {
				return $text;
			}
			$linked = true;
			return '<a href="' . esc_url( $city_url ) . '">' . $text . '</a>';
		},
		$content
	);
}

/** True when a post is kept out of Google by either noindex plugin. Those posts are left alone. */
function dos_mi_post_is_hidden( $post_id ) {
	return dos_mi_is_noindexed( $post_id ) || ( function_exists( 'dos_noindex_is_flagged' ) && dos_noindex_is_flagged( $post_id ) );
}

/* ---------- Hooks ---------- */

// Priority 21: after wpautop and do_shortcode, before the state roundup is added at 22.
add_filter(
	'the_content',
	function ( $content ) {
		if ( ! in_the_loop() || ! is_singular() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		$slug = (string) get_post_field( 'post_name', get_the_ID() );
		if ( ! dos_mi_link_targets_on( $slug ) ) {
			return $content;
		}
		if ( is_page() ) {
			return dos_mi_state_split( dos_mi_city_heading( $content, get_post_field( 'post_title', get_the_ID() ) ) );
		}
		if ( ! is_singular( 'post' ) || ! dos_mi_link_targets_enabled( 'posts' ) || dos_mi_post_is_hidden( get_the_ID() ) ) {
			return $content;
		}
		$city = dos_mi_post_city( $slug );
		$page = $city ? dos_mi_published_page( $city[1] ) : null;
		return $page ? dos_mi_post_links( $content, $city[0], get_permalink( $page ), untrailingslashit( home_url() ) ) : $content;
	},
	21
);

/** GET returns the mode. POST {"mode":"trial"|"all"|"off"} sets it. */
add_action(
	'rest_api_init',
	function () {
		$can = function () {
			return current_user_can( 'edit_others_posts' );
		};
		register_rest_route(
			'revnm/v1',
			'/link-targets',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $can,
					'callback'            => function () {
						return array( 'mode' => dos_mi_link_targets_mode() );
					},
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $can,
					'args'                => array(
						'mode' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'trial', 'all', 'off' ),
						),
					),
					'callback'            => function ( WP_REST_Request $req ) {
						update_option( DOS_MI_LINK_TARGETS_MODE, $req->get_param( 'mode' ) );
						return array( 'mode' => dos_mi_link_targets_mode() );
					},
				),
			)
		);
	}
);
