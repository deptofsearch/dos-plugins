<?php
/**
 * Optional questions, one per visit, never required. Each is about the home and the member's plans,
 * and nothing else: never ask about or infer family, age, race, religion, national origin, sex or
 * disability. Answers stay in WordPress and are never shared.
 *
 * A skipped question waits 60 days; skipped twice, it is gone. At most 8 answers in the first 90 days.
 *
 * Your info shows every question that fits, in groups, so a member can answer them all at once. What
 * brings them here decides which groups they see. Their price range is not a question: it is part of
 * the home they describe under My next home.
 *
 * @package DOS_REVNM_Members
 */

namespace REVNM_Members;

defined( 'ABSPATH' ) || exit;

final class Questions {

	const META  = 'revnm_answers';
	const ASKED = 'revnm_question_day';
	const OPENS = 'revnm_report_days';

	const GROUPS = array(
		'you'  => 'Your plans',
		'buy'  => 'Buying',
		'sell' => 'Selling',
	);

	/** key => group, text, why (what the answer changes), options. */
	public static function all() {
		return array(
			'intent'     => array(
				'group'   => 'you',
				'text'    => 'What brings you here?',
				'why'     => 'So we only ask what fits your plans.',
				'options' => array( 'buy' => 'Buying', 'sell' => 'Selling', 'both' => 'Both', 'watch' => 'Just keeping an eye on it' ),
			),
			'own'        => array(
				'group'   => 'you',
				'text'    => 'Do you own or rent your home?',
				'why'     => 'So we show you the right side of the market first.',
				'options' => array( 'own' => 'I own it', 'rent' => 'I rent' ),
			),
			'plans'      => array(
				'group'   => 'sell',
				'text'    => 'Any plans to sell?',
				'why'     => 'We put the numbers that matter for your timing on top.',
				'options' => array( 'stay' => 'Staying put', 'later' => 'Maybe in 1 to 2 years', 'soon' => 'Within a year', 'unsure' => 'Not sure' ),
			),
			'timeline'   => array(
				'group'   => 'sell',
				'text'    => 'When would you like to sell?',
				'why'     => 'We compare that window with how fast homes like yours sell.',
				'options' => array( '0-3' => 'In the next 3 months', '3-6' => 'In 3 to 6 months', '6-12' => 'In 6 to 12 months', 'later' => 'Later', 'unsure' => 'Not sure' ),
			),
			'priority'   => array(
				'group'   => 'sell',
				'text'    => 'What matters most when you sell?',
				'why'     => 'It tells us which numbers will help you most.',
				'options' => array( 'price' => 'The best price', 'speed' => 'A quick sale', 'easy' => 'An easy sale', 'unsure' => 'Not sure' ),
			),
			'rebuy'      => array(
				'group'   => 'sell',
				'text'    => 'Would you buy again in the same area?',
				'why'     => 'If so, prices on both sides matter to you.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No', 'unsure' => 'Not sure' ),
			),
			'updates'    => array(
				'group'   => 'sell',
				'text'    => 'Planning any updates before you sell?',
				'why'     => 'Your value range can’t see condition. It assumes a home in typical shape.',
				'options' => array( 'none' => 'None', 'kitchen' => 'Kitchen', 'bath' => 'Bathroom', 'roof' => 'Roof', 'several' => 'More than one' ),
			),
			'rented'     => array(
				'group'   => 'you',
				'text'    => 'Is your investment home rented out now?',
				'why'     => 'It tells us which numbers will help you most.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No' ),
			),
			'move_when'  => array(
				'group'   => 'buy',
				'text'    => 'When might you move?',
				'why'     => 'We watch the trend over that window.',
				'options' => array( '0-6' => 'Within 6 months', '6-12' => 'In 6 to 12 months', 'later' => 'Later', 'unsure' => 'Not sure' ),
			),
			'reason'     => array(
				'group'   => 'buy',
				'text'    => 'What’s the main reason?',
				'why'     => 'It tells us which numbers will help you most.',
				'options' => array( 'more' => 'More space', 'less' => 'Less space', 'area' => 'A new area', 'costs' => 'Lower costs', 'invest' => 'An investment', 'other' => 'Something else' ),
			),
			'first'      => array(
				'group'   => 'buy',
				'text'    => 'Would this be the first home you buy?',
				'why'     => 'Buying for the first time brings up different questions.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No' ),
			),
			'pay'        => array(
				'group'   => 'buy',
				'text'    => 'How would you pay for it?',
				'why'     => 'It changes what you’ll want to know before you buy.',
				'options' => array( 'approved' => 'A loan, already pre-approved', 'loan' => 'A loan, not started yet', 'cash' => 'Cash', 'unsure' => 'Not sure' ),
			),
			'sell_first' => array(
				'group'   => 'buy',
				'text'    => 'Do you need to sell a home first?',
				'why'     => 'If so, the market speed on both sides matters to you.',
				'options' => array( 'yes' => 'Yes', 'no' => 'No', 'unsure' => 'Not sure' ),
			),
			'agent'      => array(
				'group'   => 'buy',
				'text'    => 'Are you working with an agent?',
				'why'     => 'So we know if you have someone to ask.',
				'options' => array( 'yes' => 'Yes', 'notyet' => 'Not yet', 'no' => 'No plans to' ),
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

	/**
	 * Which questions fit this member right now, in the order they are asked.
	 *
	 * @param bool $wants Whether they described a home under My next home.
	 */
	public static function fitting( array $state, array $home_tags, array $city_tags, $wants = false ) {
		$intent = self::answer_of( $state, 'intent' );
		$own    = self::answer_of( $state, 'own' );
		$plans  = self::answer_of( $state, 'plans' );
		$says   = in_array( $intent, array( 'sell', 'both' ), true );
		$fit    = array( 'intent', 'own' );
		if ( in_array( 'investment', $home_tags, true ) ) {
			$fit[] = 'rented';
		}
		if ( 'rent' !== $own || $says ) {
			// Someone who came to sell has already said so.
			if ( ! $says && ( 'own' === $own || in_array( 'home', $home_tags, true ) ) ) {
				$fit[] = 'plans';
			}
			$soon = $says || 'soon' === $plans;
			if ( $soon ) {
				$fit[] = 'timeline';
			}
			if ( $soon || 'later' === $plans ) {
				array_push( $fit, 'priority', 'rebuy', 'updates' );
			}
		}
		if ( $wants || in_array( $intent, array( 'buy', 'both' ), true ) || in_array( 'move', $city_tags, true ) ) {
			array_push( $fit, 'move_when', 'reason' );
			if ( 'own' !== $own ) {
				$fit[] = 'first';
			}
			$fit[] = 'pay';
			if ( 'rent' !== $own ) {
				$fit[] = 'sell_first';
			}
			$fit[] = 'agent';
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
		return self::fitting( $state, array_column( Homes::homes( $user_id ), 'tag' ), array_values( Homes::cities( $user_id ) ), (bool) Next_Home::saved( $user_id ) );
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

	/** Every question that fits or was answered, for the Your info tab, in the groups' order. */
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
		return array(
			'groups'    => self::GROUPS,
			'questions' => $out,
		);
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
		return self::stage( self::state( $user_id ), array_column( Homes::homes( $user_id ), 'tag' ), array_values( Homes::cities( $user_id ) ), $opens, (bool) Next_Home::saved( $user_id ) );
	}

	/**
	 * Watching, Buyer, Owner, Possible seller or Likely seller.
	 *
	 * @param bool $wants Whether they described a home under My next home.
	 */
	public static function stage( array $state, array $home_tags, array $city_tags, $report_days, $wants = false ) {
		$plans  = self::answer_of( $state, 'plans' );
		$intent = self::answer_of( $state, 'intent' );
		$own    = self::answer_of( $state, 'own' );
		$others = array_intersect( $home_tags, array( 'investment', 'second' ) );
		$owner  = $others || ( 'rent' !== $own && ( 'own' === $own || in_array( 'home', $home_tags, true ) ) );
		$sells  = in_array( $intent, array( 'sell', 'both' ), true );
		$within = in_array( self::answer_of( $state, 'timeline' ), array( '0-3', '3-6', '6-12' ), true );
		// "Selling" comes after "Any plans to sell?" and says more, so it wins over an older "Staying put".
		if ( ( $owner && 'soon' === $plans ) || ( $sells && $within ) ) {
			return 'Likely seller';
		}
		if ( $sells || ( $owner && ( 'later' === $plans || ( 'stay' !== $plans && $report_days >= 2 ) ) ) ) {
			return 'Possible seller';
		}
		if ( $wants || 'buy' === $intent || in_array( 'move', $city_tags, true ) ) {
			return 'Buyer';
		}
		return $owner ? 'Owner' : 'Watching';
	}
}
