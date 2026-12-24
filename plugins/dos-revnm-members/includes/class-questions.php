<?php
/**
 * Optional questions, one per visit, never required. Each is about the home and the member's plans,
 * and nothing else: never ask about or infer family, age, race, religion, national origin, sex or
 * disability. Answers stay in WordPress and are never shared.
 *
 * A skipped question waits 60 days; skipped twice, it is gone. At most 8 answers in the first 90 days.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Questions {

	const META  = 'revnm_answers';
	const ASKED = 'revnm_question_day';
	const OPENS = 'revnm_report_days';

	/** key => text, why (what the answer changes), options. */
	public static function all() {
		return array(
			'own'       => array(
				'text'    => 'Do you own or rent your home?',
				'why'     => 'So we show you the right side of the market first.',
				'options' => array( 'own' => 'I own it', 'rent' => 'I rent' ),
			),
			'plans'     => array(
				'text'    => 'Any plans to sell?',
				'why'     => 'We put the numbers that matter for your timing on top.',
				'options' => array( 'stay' => 'Staying put', 'later' => 'Maybe in 1 to 2 years', 'soon' => 'Within a year', 'unsure' => 'Not sure' ),
			),
			'timeline'  => array(
				'text'    => 'When would you like to sell?',
				'why'     => 'We compare that window with how fast homes like yours sell.',
				'options' => array( '0-3' => 'In the next 3 months', '3-6' => 'In 3 to 6 months', '6-12' => 'In 6 to 12 months' ),
			),
			'rebuy'     => array(
				'text'    => 'Would you buy again in the same area?',
				'why'     => 'If so, prices on both sides matter to you.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No', 'unsure' => 'Not sure' ),
			),
			'updates'   => array(
				'text'    => 'Planning any updates before you sell?',
				'why'     => 'Your value range can’t see condition. It assumes a home in typical shape.',
				'options' => array( 'none' => 'None', 'kitchen' => 'Kitchen', 'bath' => 'Bathroom', 'roof' => 'Roof', 'several' => 'More than one' ),
			),
			'rented'    => array(
				'text'    => 'Is your investment home rented out now?',
				'why'     => 'It tells us which numbers will help you most.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No' ),
			),
			'budget'    => array(
				'text'    => 'What price range are you looking at for your move?',
				'why'     => 'So you can set it next to the median in each city.',
				'options' => array( 'u300' => 'Under $300,000', '300-500' => '$300,000 to $500,000', '500-750' => '$500,000 to $750,000', '750-1m' => '$750,000 to $1 million', 'o1m' => 'Over $1 million' ),
			),
			'move_when' => array(
				'text'    => 'When might you move?',
				'why'     => 'We watch the trend over that window.',
				'options' => array( '0-6' => 'Within 6 months', '6-12' => 'In 6 to 12 months', 'later' => 'Later', 'unsure' => 'Not sure' ),
			),
		);
	}

	/** key => array( a: answer, t: when, s: times skipped, st: last skip ). */
	public static function state( $user_id ) {
		$state = get_user_meta( $user_id, self::META, true );
		return is_array( $state ) ? $state : array();
	}

	public static function answer_of( array $state, $key ) {
		return isset( $state[ $key ]['a'] ) ? $state[ $key ]['a'] : '';
	}

	/** Which questions fit this member right now, in order. */
	public static function fitting( array $state, array $home_tags, array $city_tags ) {
		$fit = array();
		if ( in_array( 'home', $home_tags, true ) ) {
			$fit[] = 'own';
			if ( 'rent' !== self::answer_of( $state, 'own' ) ) {
				$fit[] = 'plans';
			}
		}
		$plans = in_array( 'plans', $fit, true ) ? self::answer_of( $state, 'plans' ) : '';
		if ( 'soon' === $plans ) {
			$fit[] = 'timeline';
		}
		if ( 'soon' === $plans || 'later' === $plans ) {
			$fit[] = 'rebuy';
			$fit[] = 'updates';
		}
		if ( in_array( 'investment', $home_tags, true ) ) {
			$fit[] = 'rented';
		}
		if ( in_array( 'move', $city_tags, true ) ) {
			$fit[] = 'budget';
			$fit[] = 'move_when';
		}
		return $fit;
	}

	/** The one question to ask now, or null. $joined and $now are Unix times. */
	public static function next( array $state, array $fit, $joined, $now ) {
		$answered = count( array_filter( array_column( $state, 'a' ) ) );
		if ( $now - $joined < 90 * DAY_IN_SECONDS && $answered >= 8 ) {
			return null;
		}
		foreach ( $fit as $key ) {
			$s = isset( $state[ $key ] ) ? $state[ $key ] : array();
			if ( ! empty( $s['a'] ) || ( isset( $s['s'] ) && $s['s'] >= 2 ) || ( isset( $s['st'] ) && $now - $s['st'] < 60 * DAY_IN_SECONDS ) ) {
				continue;
			}
			return $key;
		}
		return null;
	}

	public static function for_member( $user ) {
		// Answered or skipped one already today: leave them alone.
		if ( gmdate( 'Y-m-d' ) === get_user_meta( $user->ID, self::ASKED, true ) ) {
			return null;
		}
		$state = self::state( $user->ID );
		$key   = self::next( $state, self::fitting_member( $user->ID, $state ), strtotime( $user->user_registered . ' UTC' ), time() );
		return $key ? array( 'key' => $key ) + self::all()[ $key ] : null;
	}

	private static function fitting_member( $user_id, array $state ) {
		return self::fitting( $state, array_column( Homes::homes( $user_id ), 'tag' ), array_values( Homes::cities( $user_id ) ) );
	}

	/** Answer, skip or (from Your info) clear a question. */
	public static function set( $user_id, $key, $answer, $skip = false ) {
		$all = self::all();
		if ( ! is_string( $key ) || ! isset( $all[ $key ] ) || ( ! $skip && '' !== $answer && ( ! is_string( $answer ) || ! isset( $all[ $key ]['options'][ $answer ] ) ) ) ) {
			return new \WP_Error( 'revnm_answer', 'Please pick one of the answers.', array( 'status' => 400 ) );
		}
		$state = self::state( $user_id );
		if ( $skip ) {
			$times         = isset( $state[ $key ]['s'] ) ? (int) $state[ $key ]['s'] : 0;
			$state[ $key ] = array(
				's'  => $times + 1,
				'st' => time(),
			);
		} elseif ( '' === $answer ) {
			// Cleared on purpose: don't ask again.
			$state[ $key ] = array(
				's'  => 2,
				'st' => time(),
			);
		} else {
			$state[ $key ] = array(
				'a' => $answer,
				't' => time(),
			);
		}
		update_user_meta( $user_id, self::META, $state );
		update_user_meta( $user_id, self::ASKED, gmdate( 'Y-m-d' ) );
		return true;
	}

	/** Every question that fits or was answered, for the Your info tab. */
	public static function info( $user_id ) {
		$state = self::state( $user_id );
		$fit   = self::fitting_member( $user_id, $state );
		$out   = array();
		foreach ( self::all() as $key => $q ) {
			$a = self::answer_of( $state, $key );
			if ( '' !== $a || in_array( $key, $fit, true ) ) {
				$out[] = array( 'key' => $key, 'answer' => $a ) + $q;
			}
		}
		return $out;
	}

	/** Opening "If you listed today" on two different days is a seller signal (admin view only). */
	public static function opened_report( $user_id ) {
		$days  = array_filter( explode( ',', (string) get_user_meta( $user_id, self::OPENS, true ) ) );
		$today = gmdate( 'Y-m-d' );
		if ( ! in_array( $today, $days, true ) ) {
			$days[] = $today;
			update_user_meta( $user_id, self::OPENS, implode( ',', array_slice( $days, -10 ) ) );
		}
	}

	/** The stage the admin screen shows for a member. */
	public static function stage_of( $user_id ) {
		$opens = count( array_filter( explode( ',', (string) get_user_meta( $user_id, self::OPENS, true ) ) ) );
		return self::stage( self::state( $user_id ), array_column( Homes::homes( $user_id ), 'tag' ), array_values( Homes::cities( $user_id ) ), $opens );
	}

	/** Watching, Buyer, Owner, Possible seller or Likely seller. */
	public static function stage( array $state, array $home_tags, array $city_tags, $report_days ) {
		$plans = self::answer_of( $state, 'plans' );
		$owner = array_intersect( $home_tags, array( 'home', 'investment', 'second' ) ) && ( 'rent' !== self::answer_of( $state, 'own' ) || array_intersect( $home_tags, array( 'investment', 'second' ) ) );
		if ( $owner && 'soon' === $plans ) {
			return 'Likely seller';
		}
		if ( $owner && ( 'later' === $plans || ( 'stay' !== $plans && $report_days >= 2 ) ) ) {
			return 'Possible seller';
		}
		if ( in_array( 'move', $city_tags, true ) ) {
			return 'Buyer';
		}
		return $owner ? 'Owner' : 'Watching';
	}
}
