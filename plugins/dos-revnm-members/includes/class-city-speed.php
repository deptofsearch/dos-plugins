<?php
/**
 * The market speed label on public city pages, by the dashboard's rule.
 *
 * The page's own label came from n8n and compared the last 30 days with two months earlier. Sales
 * drop everywhere in winter, so in December 2026 it said "Cooling" for about three labeled cities in
 * four, and could contradict the dashboard about the same city. Here the label is replaced when the
 * page is shown, by the same function the dashboard calls (Market::heat), so there is one rule and
 * no page has to be re-rendered.
 *
 * The label appears four times on a page, and all four change together: the market speed card, the
 * line under "What stands out", the FAQ answer, and that answer's copy in the FAQ schema.
 *
 * The counts are read from the page's own three bars, so the words always match the numbers next to
 * them. Anything that can't be read is left as saved. Filter: revnm_city_speed (false) turns this off.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class City_Speed {

	public static function hooks() {
		// After wpautop (10), whose line breaks the patterns below expect or allow.
		add_filter( 'the_content', array( __CLASS__, 'content' ), 25 );
	}

	public static function content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'revnm-speed__word' ) || ! apply_filters( 'revnm_city_speed', true ) ) {
			return $content;
		}
		$id   = (int) get_the_ID();
		$city = City_Data::city( $id );
		if ( ! $city ) {
			return $content;
		}
		$s = City_Data::snapshot( $id );
		return self::rewrite( $content, $city['city'], $s ? City_Data::state_pace( $id, $city['state'], $s['date'] ) : null );
	}

	/** @param array|null $state City_Data::state_pace(). Null: the page says no label can be given yet. */
	public static function rewrite( $content, $city, $state ) {
		if ( ! preg_match( '#<div class="revnm-speed revnm-speed--[a-z]+">.*?<p class="revnm-note">#s', $content, $card ) || 3 !== preg_match_all( '#<div class="revnm-bars__value">([\d,]+)</div>#', $card[0], $bars ) ) {
			return $content;
		}
		$n    = array_map(
			static function ( $v ) {
				return (int) str_replace( ',', '', $v );
			},
			$bars[1]
		);
		$pace = Market::heat( $n[1], $n[2], $state );
		$heat = $pace['heat'];
		$tone = ! $heat || ! $heat['level'] ? 'steady' : ( $heat['level'] > 0 ? 'hot' : 'cold' );
		$text = esc_html( $pace['text'] );

		// The card: the two months the label compares, the label, and why.
		$word = $heat ? ' <span class="revnm-speed__word">' . array( 'hot' => '↑ ', 'cold' => '↓ ', 'steady' => '' )[ $tone ] . $heat['name'] . '</span>' : '';
		$new  = preg_replace_callback(
			'#<div class="revnm-speed revnm-speed--[a-z]+">\s*<div class="revnm-speed__summary">.*?</div>#s',
			static function () use ( $tone, $bars, $word, $text ) {
				return '<div class="revnm-speed revnm-speed--' . $tone . '"><div class="revnm-speed__summary"><span class="revnm-speed__from">' . $bars[1][1] . '</span> <span aria-hidden="true">→</span> <span class="revnm-speed__to">' . $bars[1][2] . '</span>' . $word . '</div><p class="revnm-speed__why">' . $text . '</p>';
			},
			$card[0]
		);
		$content = str_replace( $card[0], $new, $content );

		// "What stands out": say the same thing, or nothing when there is no label.
		$content = preg_replace_callback(
			'#<li class="revnm-finding revnm-finding--(?:speed|steady)">.*?</li>\s*#s',
			static function () use ( $heat, $tone, $city, $text ) {
				return $heat ? '<li class="revnm-finding revnm-finding--' . ( 'hot' === $tone ? 'speed' : 'steady' ) . '">The ' . esc_html( $city ) . ' market is ' . strtolower( $heat['name'] ) . '. ' . $text . '</li>' . "\n" : '';
			},
			$content
		);

		// The FAQ answer, on the page and in its schema. State names need no escaping in either.
		$say = $heat ? $heat['name'] . ', compared with the rest of ' . $state['name'] . '. ' : '';
		return preg_replace( '#(<p>|"text":")(?:Steady|Rising|Cooling)\. (?=There were [\d,]+ sales in the last 30 days)#', '${1}' . $say, $content );
	}
}
