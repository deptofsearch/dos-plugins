<?php
/**
 * The "Median sale price by month" chart on city pages, redrawn when a page is shown.
 *
 * Why here and not in the n8n renderer: about 3,000 pages carry a saved SVG chart, and every one of
 * them also carries the numbers behind it, in the table under "Show the numbers". Drawing from that
 * table fixes every page at once, with no re-render, and leaves the saved content alone.
 *
 * What the saved SVG got wrong, and what this does instead:
 * - The text scaled with the picture (huge on a computer, about 6px on a phone). Labels are HTML
 *   here, so they keep one size; only the line is an SVG.
 * - The axis ran from just under the lowest month to just over the highest, on odd values ($891K,
 *   $845K), so small moves looked like cliffs. The axis is on round steps and always spans at least
 *   30% of the price.
 * - The last value was printed on top of the line. Labels sit above a peak and below a dip.
 * - A month with no figures was bridged by a solid line. It is dashed, and the note names the month.
 * - A month of token-price transfers (a median of $8,000 in a $150,000 town) flattened the rest.
 *   A month under a third of the typical one is left off, and the note says so.
 *
 * Filter: dos_revnm_city_chart (false) shows the saved SVG again.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** the_content, priority 20: after wpautop (10), which would put paragraphs inside the chart. */
function dos_revnm_city_chart_content( $content ) {
	if ( ! is_string( $content ) || false === strpos( $content, '<figure class="revnm-chart">' ) ) {
		return $content;
	}
	if ( ! dos_revnm_styles_enabled() || ! apply_filters( 'dos_revnm_city_chart', true ) ) {
		return $content;
	}
	$out = preg_replace_callback(
		'#(<figure class="revnm-chart">)\s*<svg\b[^>]*>.*?</svg>(?:\s*</p>)?(.*?</figure>)#s',
		function ( $m ) {
			$chart = dos_revnm_city_chart_html( dos_revnm_city_chart_rows( $m[2] ), false !== strpos( $m[2], '<th>Listings</th>' ) );
			return '' === $chart ? $m[0] : $m[1] . $chart . $m[2];
		},
		$content
	);
	return null === $out ? $content : $out;
}

/** The months in the chart's own table: a list of array( month index, sales, median ), oldest first. */
function dos_revnm_city_chart_rows( $html ) {
	$months = array_flip( dos_revnm_city_chart_months() );
	$rows   = array();
	preg_match_all( '#<tr>\s*<td>([A-Z][a-z]+) (\d{4})</td>\s*<td>([\d,]+)</td>\s*<td>\$([\d,]+)</td>#', $html, $found, PREG_SET_ORDER );
	foreach ( $found as $f ) {
		$price = (int) str_replace( ',', '', $f[4] );
		if ( isset( $months[ $f[1] ] ) && $price > 0 ) {
			$at          = (int) $f[2] * 12 + $months[ $f[1] ];
			$rows[ $at ] = array( $at, (int) str_replace( ',', '', $f[3] ), $price );
		}
	}
	ksort( $rows );
	return array_values( $rows );
}

function dos_revnm_city_chart_months() {
	return array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' );
}

/** "September 2026" for a month index. */
function dos_revnm_city_chart_month( $at ) {
	$months = dos_revnm_city_chart_months();
	return $months[ $at % 12 ] . ' ' . intdiv( $at, 12 );
}

/** $850K, $1.25M. */
function dos_revnm_city_chart_money( $v ) {
	if ( $v < 500 ) {
		return '$0';
	}
	if ( round( $v / 1000 ) >= 1000 ) {
		return '$' . rtrim( rtrim( number_format( $v / 1000000, 2, '.', '' ), '0' ), '.' ) . 'M';
	}
	return '$' . number_format( $v / 1000 ) . 'K';
}

/** Round axis values that hold every price with room for its label: array( low, high, step ). */
function dos_revnm_city_chart_axis( $prices ) {
	$min  = min( $prices );
	$max  = max( $prices );
	$span = max( $max - $min, 0.3 * ( $min + $max ) / 2 );
	$mid  = ( $min + $max ) / 2;
	$lo   = max( 0, $mid - $span * 0.68 );
	$hi   = $mid + $span * 0.68;
	$raw  = ( $hi - $lo ) / 4;
	$pow  = pow( 10, floor( log10( $raw ) ) );
	$step = 10 * $pow;
	foreach ( array( 1, 2, 2.5, 5 ) as $n ) {
		// 2.5 only where it still prints as whole thousands.
		if ( $n * $pow >= $raw && ( 2.5 !== $n || $pow >= 10000 ) ) {
			$step = $n * $pow;
			break;
		}
	}
	$step = max( 1000, $step );
	return array( floor( $lo / $step ) * $step, ceil( $hi / $step ) * $step, $step );
}

/** The chart itself, or '' when there are too few months to draw. */
function dos_revnm_city_chart_html( $rows, $asking = false ) {
	$sorted = array_column( $rows, 2 );
	sort( $sorted );
	$typical = $sorted ? $sorted[ intdiv( count( $sorted ), 2 ) ] : 0;
	$notes   = array();
	$keep    = array();
	$dropped = array();
	foreach ( $rows as $r ) {
		if ( $r[2] * 3 < $typical ) {
			$dropped[ $r[0] ] = true;
			$notes[]          = dos_revnm_city_chart_month( $r[0] ) . ' is left off: its recorded median, $' . number_format( $r[2] ) . ', is too far below the other months to be a market price.';
		} else {
			$keep[] = $r;
		}
	}
	$n = count( $keep );
	if ( $n < 3 ) {
		return '';
	}

	list( $lo, $hi, $step ) = dos_revnm_city_chart_axis( array_column( $keep, 2 ) );
	$first = $keep[0][0];
	$last  = $keep[ $n - 1 ][0];
	// Points keep 9% clear at each side, so the first and last labels fit.
	$x = function ( $at ) use ( $first, $last ) {
		return round( 9 + 82 * ( $at - $first ) / ( $last - $first ), 2 );
	};
	$y = function ( $v ) use ( $lo, $hi ) {
		return round( 100 * ( $hi - $v ) / ( $hi - $lo ), 2 );
	};

	$what = $asking ? 'Median asking price' : 'Median sale price';
	$unit = $asking ? 'listings' : 'sales';
	$now  = $keep[ $n - 1 ];
	$was  = $keep[ $n - 2 ];
	$pct  = (int) round( abs( $now[2] - $was[2] ) / $was[2] * 100 );
	$prev = strtok( dos_revnm_city_chart_month( $was[0] ), ' ' );
	$move = 0 === $pct ? 'about the same as ' . $prev : $pct . '% ' . ( $now[2] > $was[2] ? 'higher' : 'lower' ) . ' than ' . $prev;

	$h  = '<div class="revnm-trend">';
	$h .= '<p class="revnm-trend__head"><span class="revnm-trend__now">$' . number_format( $now[2] ) . '</span> <span class="revnm-trend__when">in ' . dos_revnm_city_chart_month( $now[0] ) . ', ' . $move . '</span></p>';
	$h .= '<div class="revnm-trend__plot' . ( $last - $first > 6 ? ' revnm-trend__plot--long' : '' ) . '" role="img" aria-label="' . $what . ' by month, ' . dos_revnm_city_chart_month( $first ) . ' to ' . dos_revnm_city_chart_month( $last ) . '. The numbers are in the table below.">';

	for ( $v = $lo; $v <= $hi + $step / 2; $v += $step ) {
		$h .= '<span class="revnm-trend__grid" style="top:' . $y( $v ) . '%"><span class="revnm-trend__tick">' . dos_revnm_city_chart_money( $v ) . '</span></span>';
	}

	// One path for months that follow each other, one dashed path for the jumps over a missing month.
	$solid = '';
	$gap   = '';
	for ( $i = 1; $i < $n; $i++ ) {
		$seg = 'M' . $x( $keep[ $i - 1 ][0] ) . ' ' . $y( $keep[ $i - 1 ][2] ) . 'L' . $x( $keep[ $i ][0] ) . ' ' . $y( $keep[ $i ][2] );
		if ( 1 === $keep[ $i ][0] - $keep[ $i - 1 ][0] ) {
			$solid .= $seg;
		} else {
			$gap .= $seg;
		}
	}
	$h .= '<svg class="revnm-trend__lines" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
	$h .= $solid ? '<path class="revnm-trend__line" d="' . $solid . '"/>' : '';
	$h .= $gap ? '<path class="revnm-trend__line revnm-trend__line--gap" d="' . $gap . '"/>' : '';
	$h .= '</svg>';

	$prices = array_column( $keep, 2 );
	$top    = array_search( max( $prices ), $prices, true );
	$bottom = array_search( min( $prices ), $prices, true );
	foreach ( $keep as $i => $r ) {
		$near = array();
		if ( $i > 0 ) {
			$near[] = $keep[ $i - 1 ][2];
		}
		if ( $i < $n - 1 ) {
			$near[] = $keep[ $i + 1 ][2];
		}
		$dip = $r[2] < array_sum( $near ) / count( $near );
		$h  .= '<span class="revnm-trend__point' . ( $dip ? ' revnm-trend__point--dip' : '' ) . ( $n - 1 === $i ? ' revnm-trend__point--now' : '' ) . '" style="left:' . $x( $r[0] ) . '%;top:' . $y( $r[2] ) . '%">';
		// Up to six months, every point is labeled. After that: the highest, the lowest and the latest.
		if ( $n <= 6 || in_array( $i, array( $top, $bottom, $n - 1 ), true ) ) {
			$h .= '<span class="revnm-trend__value">' . dos_revnm_city_chart_money( $r[2] ) . '</span>';
		}
		$h .= '<span class="revnm-trend__tip">' . dos_revnm_city_chart_month( $r[0] ) . '<br>$' . number_format( $r[2] ) . '<br>' . number_format( $r[1] ) . ' ' . $unit . '</span></span>';
	}

	$have    = array_flip( array_column( $keep, 0 ) );
	$missing = array();
	for ( $at = $first; $at <= $last; $at++ ) {
		$name = dos_revnm_city_chart_month( $at );
		// The year goes under the first month and under each January.
		$year = ( $at === $first || 0 === $at % 12 ) ? '<span class="revnm-trend__year">' . intdiv( $at, 12 ) . '</span>' : '';
		$h   .= '<span class="revnm-trend__month' . ( ( $last - $at ) % 2 ? ' revnm-trend__month--odd' : '' ) . '" style="left:' . $x( $at ) . '%">' . substr( $name, 0, 3 ) . $year . '</span>';
		if ( ! isset( $have[ $at ] ) && ! isset( $dropped[ $at ] ) ) {
			$missing[] = $name;
		}
	}
	$h .= '</div>';

	if ( $missing ) {
		$end = array_pop( $missing );
		array_unshift( $notes, 'Dashed line: no figures for ' . ( $missing ? implode( ', ', $missing ) . ' or ' : '' ) . $end . '.' );
	}
	if ( $notes ) {
		$h .= '<p class="revnm-note">' . implode( ' ', $notes ) . '</p>';
	}
	return $h . '</div>';
}
