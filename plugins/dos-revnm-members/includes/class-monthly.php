<?php
/**
 * The monthly email. Queued on the 6th, after the monthly roundups run on the 5th, and sent in
 * batches by DoS Accounts. Off until it is switched on under Tools → REVNM Members.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Monthly {

	const HOOK = 'revnm_members_daily';
	const LAST = 'revnm_members_issue';
	const SEEN = 'revnm_mail_dates';
	const DAY  = 6;

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'ensure' ), 40 );
		add_action( self::HOOK, array( __CLASS__, 'maybe_queue' ) );
		add_filter( 'dos_accounts_build_' . Dashboard::LIST_ID, array( __CLASS__, 'build' ), 10, 3 );
	}

	public static function ensure() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function maybe_queue() {
		$issue = wp_date( 'Y-m' );
		if ( ! Admin::setting( 'monthly' ) || ! function_exists( 'dos_accounts_queue_issue' ) || (int) wp_date( 'j' ) < self::DAY || get_option( self::LAST ) === $issue ) {
			return;
		}
		if ( false === dos_accounts_queue_issue( Dashboard::LIST_ID, $issue ) ) {
			return; // No mailing address set yet. Tomorrow's run tries again.
		}
		update_option( self::LAST, $issue, false );
	}

	/**
	 * Data dates the member was last shown, as they were before this issue. A retry of the same
	 * issue sees the same dates, so it doesn't turn into "no new data".
	 */
	private static function seen( $user_id, $issue ) {
		$seen = get_user_meta( $user_id, self::SEEN, true );
		$seen = is_array( $seen ) ? $seen : array( 'issue' => '', 'now' => array(), 'before' => array() );
		return $seen['issue'] === $issue ? $seen['before'] : $seen['now'];
	}

	/** @return array|null subject, html, text. Null when the member follows nothing. */
	public static function build( $mail, $user, $issue ) {
		$cities = Homes::cities( $user->ID );
		if ( ! $cities ) {
			return null;
		}
		$homes  = Homes::homes( $user->ID );
		$before = self::seen( $user->ID, $issue );
		$now    = array();
		$lead   = self::lead_first( $cities, Dashboard::lead_city( $cities, $homes ) );
		$html   = '';
		$text   = '';
		$fresh  = 0;
		foreach ( $lead as $id ) {
			$city = City_Data::city( $id );
			if ( ! $city ) {
				continue;
			}
			$s          = City_Data::snapshot( $id );
			$now[ $id ] = $s ? $s['date'] : '';
			$html      .= '<h2 style="margin:28px 0 6px;font:700 19px/1.3 Arial,sans-serif;color:#1f2937">' . esc_html( $city['name'] ) . '</h2>';
			$text      .= "\n" . strtoupper( $city['name'] ) . "\n";
			if ( ! $s || ( isset( $before[ $id ] ) && $before[ $id ] === $s['date'] ) ) {
				$line  = $s ? 'No new data this month.' : Market::sentence( null, $city['city'] );
				$html .= self::p( $line );
				$text .= $line . "\n";
				continue;
			}
			++$fresh;
			$line  = Market::sentence( $s, $city['city'] );
			$rows  = self::figures( $s, Dashboard::city_card( $id, '' )['speed'] );
			$html .= self::p( $line ) . self::table( $rows );
			$text .= $line . "\n";
			foreach ( $rows as $label => $value ) {
				$text .= $label . ': ' . $value . "\n";
			}
			foreach ( $homes as $home ) {
				if ( $home['page_id'] !== $id ) {
					continue;
				}
				$card = Dashboard::home_card( $home );
				if ( $card['range'] ) {
					$line  = sprintf( '%s: %s to %s', $card['title'], Market::money( $card['range']['low'] ), Market::money( $card['range']['high'] ) );
					$html .= '<p style="margin:10px 0 2px;font:700 16px/1.5 Arial,sans-serif;color:#1f2937">' . esc_html( $line ) . '</p>' . self::p( $card['range']['note'], true );
					$text .= $line . "\n" . $card['range']['note'] . "\n";
				}
			}
		}
		if ( ! $now ) {
			return null;
		}
		$news = Dashboard::news( array_keys( $cities ), 1 );
		if ( $news ) {
			$html .= '<h2 style="margin:28px 0 6px;font:700 19px/1.3 Arial,sans-serif;color:#1f2937">In the news</h2><p style="margin:0;font:16px/1.5 Arial,sans-serif"><a href="' . esc_url( $news[0]['url'] ) . '" style="color:#2563eb">' . esc_html( $news[0]['title'] ) . '</a></p>';
			$text .= "\nIN THE NEWS\n" . $news[0]['title'] . "\n" . $news[0]['url'] . "\n";
		}
		update_user_meta(
			$user->ID,
			self::SEEN,
			array(
				'issue'  => $issue,
				'now'    => $now,
				'before' => $before,
			)
		);
		$first = City_Data::city( $lead[0] );
		$month = Market::date( $issue . '-01', 'F' );
		$url   = dos_accounts_url( 'overview' );
		$name  = trim( (string) $user->first_name );
		$hi    = '' !== $name ? 'Hi ' . $name . ',' : 'Hi,';
		$intro = $fresh ? 'Here are the latest numbers for the places you follow.' : 'There are no new numbers for the places you follow this month. We check again next month.';
		return array(
			'subject' => $first && 1 === count( $now ) ? sprintf( '%s home values, %s update', $first['city'], $month ) : sprintf( 'Your home values, %s update', $month ),
			'html'    => '<div style="max-width:600px;margin:0 auto;padding:24px 20px 0">' . self::p( $hi ) . self::p( $intro ) . $html
				. '<p style="margin:28px 0 8px"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:13px 24px;border-radius:6px;background:#2563eb;color:#ffffff;font:700 16px/1.2 Arial,sans-serif;text-decoration:none">Open my home values</a></p></div>',
			'text'    => $hi . "\n\n" . $intro . "\n" . $text . "\nOpen my home values: " . $url . "\n",
		);
	}

	private static function lead_first( array $cities, $lead ) {
		$ids = array_keys( $cities );
		return array_values( array_unique( array_merge( in_array( $lead, $ids, true ) ? array( $lead ) : array(), $ids ) ) );
	}

	/** The four headline numbers, each with its change. */
	private static function figures( array $s, $speed ) {
		$all    = $s['summary']['All'];
		$active = 'active' === $s['mode'];
		$with   = static function ( $value, $field ) use ( $s ) {
			$c = Market::change( $s, $field );
			return $value . ( $c ? sprintf( ' (%s %d%%)', $c > 0 ? 'up' : 'down', abs( $c ) ) : '' );
		};
		$out = array();
		if ( $all['median'] ) {
			$out[ $active ? 'Median asking price' : 'Median sale price' ] = $with( Market::money( $all['median'] ), 'median' );
		}
		if ( $all['ppsf'] ) {
			$out['Price per sq ft'] = $with( Market::money( $all['ppsf'] ), 'ppsf' );
		}
		$whole = empty( $s['partial'] );
		if ( $whole ) {
			$out[ $active ? 'Homes for sale' : 'Homes sold in 30 days' ] = $with( number_format( $all['count'] ), 'count' );
		}
		if ( ! $active && $whole && $all['perDay'] ) {
			$out['Market speed'] = Market::rate( $all['perDay'] ) . ( $speed && $speed['heat'] ? ', ' . strtolower( $speed['heat']['name'] ) : '' );
		}
		if ( $active && $whole && $all['days'] ) {
			$out['Median days listed'] = $with( number_format( $all['days'] ), 'days' );
		}
		$out['Data as of'] = Market::date( $s['date'], 'F j, Y' );
		return $out;
	}

	private static function p( $text, $small = false ) {
		return '<p style="margin:0 0 10px;font:' . ( $small ? '13px' : '16px' ) . '/1.5 Arial,sans-serif;color:' . ( $small ? '#6b7280' : '#1f2937' ) . '">' . esc_html( $text ) . '</p>';
	}

	private static function table( array $rows ) {
		$h = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse">';
		foreach ( $rows as $label => $value ) {
			$h .= '<tr><td style="padding:7px 0;border-bottom:1px solid #e5e7eb;font:15px/1.4 Arial,sans-serif;color:#6b7280">' . esc_html( $label ) . '</td><td align="right" style="padding:7px 0;border-bottom:1px solid #e5e7eb;font:700 15px/1.4 Arial,sans-serif;color:#1f2937">' . esc_html( $value ) . '</td></tr>';
		}
		return $h . '</table>';
	}
}
