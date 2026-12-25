<?php
/**
 * The weekly report on registered members, emailed to the site's owner on Monday morning. Off until
 * an address is set under Settings → DoS Accounts.
 *
 * It carries counts only. Names, emails and what members told the site stay in wp-admin, behind the
 * link in the email. The owner's own and test accounts are never counted.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Report {

	/** The Monday of the last report, so each week goes out once. */
	const LAST   = 'dos_accounts_report_last';
	/** When counted accounts were closed. Times only: the account is gone, and so is who it was. */
	const CLOSED = 'dos_accounts_closed';
	const HOUR   = 7;
	const WEEKS  = 8;

	public static function hooks() {
		// The member mail's half-hourly run, after the member mail itself.
		add_action( Digests::HOOK, array( __CLASS__, 'maybe_send' ), 20 );
		// Early, while the account can still be read.
		add_action( 'dos_accounts_delete_user', array( __CLASS__, 'closed' ), 1 );
	}

	/* ---------- Who counts ---------- */

	/** One key per mailbox: "+anything" goes to the same person, and so do dots at Gmail. */
	public static function mailbox( $email ) {
		$parts = explode( '@', strtolower( trim( (string) $email ) ) );
		if ( 2 !== count( $parts ) ) {
			return '';
		}
		$name  = explode( '+', $parts[0] )[0];
		$gmail = in_array( $parts[1], array( 'gmail.com', 'googlemail.com' ), true );
		return ( $gmail ? str_replace( '.', '', $name ) : $name ) . '@' . ( $gmail ? 'gmail.com' : $parts[1] );
	}

	/** Mailboxes that are never a real member: administrators', the report's own and the ones listed in the settings. */
	private static function ours() {
		$emails   = preg_split( '/\s+/', (string) Settings::get( 'report_skip' ), -1, PREG_SPLIT_NO_EMPTY );
		$emails[] = (string) Settings::get( 'report_to' );
		foreach ( get_users( array( 'capability' => 'manage_options' ) ) as $admin ) {
			$emails[] = $admin->user_email;
		}
		return array_filter( array_unique( array_map( array( __CLASS__, 'mailbox' ), $emails ) ) );
	}

	private static function counts( $user, array $ours ) {
		return Members::is_member( $user ) && ! get_user_meta( $user->ID, Members::OWNER, true ) && ! in_array( self::mailbox( $user->user_email ), $ours, true );
	}

	public static function closed( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! self::counts( $user, self::ours() ) ) {
			return;
		}
		$log   = self::closed_log();
		$log[] = time();
		update_option( self::CLOSED, $log, false );
	}

	private static function closed_log() {
		$oldest = time() - ( self::WEEKS + 2 ) * WEEK_IN_SECONDS;
		return array_values(
			array_filter(
				(array) get_option( self::CLOSED, array() ),
				static function ( $t ) use ( $oldest ) {
					return $t > $oldest;
				}
			)
		);
	}

	/* ---------- When ---------- */

	/** The Monday this week began, at midnight site time. */
	public static function monday( $now = null ) {
		$day = ( new \DateTimeImmutable( '@' . ( null === $now ? time() : (int) $now ) ) )->setTimezone( wp_timezone() );
		return $day->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' )->setTime( 0, 0 );
	}

	/** Goes out every week, also when nobody joined: then a missing report always means something broke. */
	public static function maybe_send() {
		$to   = (string) Settings::get( 'report_to' );
		$last = get_option( self::LAST );
		if ( '' === $to ) {
			if ( false !== $last ) {
				delete_option( self::LAST );
			}
			return;
		}
		$monday = self::monday();
		$key    = $monday->format( 'Y-m-d' );
		if ( false === $last ) {
			// Just switched on: the first one is next Monday's, unless today's is still to come.
			if ( time() < $monday->setTime( self::HOUR, 0 )->getTimestamp() ) {
				$key = $monday->modify( '-7 days' )->format( 'Y-m-d' );
			}
			update_option( self::LAST, $key, false );
			return;
		}
		if ( $last === $key || time() < $monday->setTime( self::HOUR, 0 )->getTimestamp() ) {
			return;
		}
		// A refused email is tried again in half an hour.
		if ( self::send( $to ) ) {
			update_option( self::LAST, $key, false );
		}
	}

	public static function send( $to ) {
		$mail = self::build( self::data() );
		return Mailer::send_html( $to, $mail['subject'], $mail['html'], $mail['text'] );
	}

	/* ---------- What ---------- */

	/** The counts for the last full week, Monday to Sunday in site time. */
	public static function data( $now = null ) {
		$end    = self::monday( $now );
		$starts = array();
		for ( $i = self::WEEKS; $i >= 0; $i-- ) {
			$starts[] = $end->modify( '-' . ( 7 * $i ) . ' days' );
		}
		$from  = $starts[ self::WEEKS - 1 ]->getTimestamp();
		$until = $end->getTimestamp();
		$in    = static function ( $t ) use ( $from, $until ) {
			return $t >= $from && $t < $until;
		};

		$ours  = self::ours();
		$weeks = array_fill( 0, self::WEEKS, 0 );
		$all   = array();
		$new   = array();
		$from_ = array();
		$back  = 0;
		$left  = 0;
		foreach ( get_users( array( 'role' => Members::ROLE ) ) as $user ) {
			if ( ! self::counts( $user, $ours ) ) {
				++$left;
				continue;
			}
			$joined = strtotime( $user->user_registered . ' UTC' );
			if ( $joined >= $until ) {
				continue; // Joined after the week this report is about.
			}
			$all[] = $user->ID;
			foreach ( $weeks as $i => $n ) {
				if ( $joined >= $starts[ $i ]->getTimestamp() && $joined < $starts[ $i + 1 ]->getTimestamp() ) {
					++$weeks[ $i ];
				}
			}
			if ( $in( $joined ) ) {
				$new[]          = $user->ID;
				$key            = (string) get_user_meta( $user->ID, Members::FROM, true );
				$key            = '' === $key ? 'account' : $key;
				$from_[ $key ]  = isset( $from_[ $key ] ) ? $from_[ $key ] + 1 : 1;
			} elseif ( $in( (int) get_user_meta( $user->ID, Members::LAST_VISIT, true ) ) || $in( (int) get_user_meta( $user->ID, Members::PREV_VISIT, true ) ) ) {
				// The visit before the last one too: someone may have been back again since the week ended.
				++$back;
			}
		}
		arsort( $from_ );
		$labels = array();
		foreach ( array_keys( $weeks ) as $i ) {
			$labels[] = self::dates( $starts[ $i ], $starts[ $i + 1 ] );
		}
		return (array) apply_filters(
			'dos_accounts_report',
			array(
				'week'     => end( $labels ),
				'new'      => count( $new ),
				'before'   => $weeks[ self::WEEKS - 2 ],
				'total'    => count( $all ),
				'back'     => $back,
				'closed'   => count( array_filter( self::closed_log(), $in ) ),
				'left_out' => $left,
				'weeks'    => array_combine( $labels, $weeks ),
				'sources'  => $from_,
				'sections' => array(),
				'url'      => admin_url( 'users.php?role=' . Members::ROLE ),
			),
			$new,
			$all
		);
	}

	private static function dates( $start, $end ) {
		$last = $end->modify( '-1 day' );
		return $start->format( 'M j' ) . ' to ' . $last->format( $start->format( 'n' ) === $last->format( 'n' ) ? 'j' : 'M j' );
	}

	/** Several members, one member. */
	private static function people( $n ) {
		return number_format_i18n( $n ) . ( 1 === (int) $n ? ' new member' : ' new members' );
	}

	/** The email. $r is data()'s answer. */
	public static function build( array $r ) {
		$diff = $r['new'] - $r['before'];
		$lead = ( $r['new'] ? self::people( $r['new'] ) : 'Nobody new' ) . ' joined from ' . $r['week'] . ', '
			. ( 0 === $diff ? 'the same as the week before.' : number_format_i18n( abs( $diff ) ) . ( $diff > 0 ? ' more' : ' fewer' ) . ' than the week before.' );
		$tiles = array(
			'New members'     => $r['new'],
			'Members in all'  => $r['total'],
			'Came back'       => $r['back'],
			'Accounts closed' => $r['closed'],
		);
		$sections = array( 'Sign-ups by week' => $r['weeks'] );
		if ( $r['sources'] ) {
			$sections['Where they signed up'] = $r['sources'];
		}
		$sections = array_merge( $sections, array_filter( $r['sections'] ) );

		$html = '<div style="max-width:600px;margin:0 auto;padding:24px 20px 32px;font-family:Arial,sans-serif;color:#1f2937">'
			. '<h1 style="margin:0 0 6px;font:700 24px/1.3 Arial,sans-serif;color:#1f2937">Your registered members</h1>'
			. '<p style="margin:0 0 18px;font:16px/1.5 Arial,sans-serif;color:#1f2937">' . esc_html( $lead ) . '</p>'
			. '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse">';
		$text = "YOUR REGISTERED MEMBERS\n" . $lead . "\n\n";
		foreach ( array_chunk( $tiles, 2, true ) as $pair ) {
			$html .= '<tr>';
			foreach ( $pair as $label => $n ) {
				$html .= '<td width="50%" valign="top" style="padding:14px 16px;border:1px solid #e5e7eb"><div style="font:700 28px/1.2 Arial,sans-serif;color:' . ( 'New members' === $label ? '#2563eb' : '#1f2937' ) . '">' . esc_html( number_format_i18n( $n ) ) . '</div><div style="font:14px/1.4 Arial,sans-serif;color:#6b7280">' . esc_html( $label ) . '</div></td>';
				$text .= $label . ': ' . number_format_i18n( $n ) . "\n";
			}
			$html .= '</tr>';
		}
		$html .= '</table>';
		foreach ( $sections as $title => $rows ) {
			$html .= '<h2 style="margin:28px 0 8px;font:700 18px/1.3 Arial,sans-serif;color:#1f2937">' . esc_html( $title ) . '</h2>' . self::bars( $rows );
			$text .= "\n" . strtoupper( $title ) . "\n";
			foreach ( $rows as $label => $n ) {
				$text .= $label . ': ' . $n . "\n";
			}
		}
		$notes = array( 'Counts only. Names, emails and answers stay on the site.' );
		if ( $r['left_out'] ) {
			$notes[] = sprintf( 1 === $r['left_out'] ? '%s account of your own or for testing is left out.' : '%s accounts of your own or for testing are left out.', number_format_i18n( $r['left_out'] ) );
		}
		$notes[] = 'This comes every Monday, also when nobody joined. If one is missing, something is wrong.';
		$html   .= '<p style="margin:28px 0 20px"><a href="' . esc_url( $r['url'] ) . '" style="display:inline-block;padding:13px 24px;border-radius:6px;background:#2563eb;color:#ffffff;font:700 16px/1.2 Arial,sans-serif;text-decoration:none">See who joined</a></p>'
			. '<p style="margin:0;font:13px/1.6 Arial,sans-serif;color:#6b7280">' . esc_html( implode( ' ', $notes ) ) . '</p></div>';
		$text   .= "\nSee who joined: " . $r['url'] . "\n\n" . implode( "\n", $notes ) . "\n";
		return array(
			'subject' => sprintf( '%s: %s, %s in all (%s)', Settings::site_name(), $r['new'] ? self::people( $r['new'] ) : 'no new members', number_format_i18n( $r['total'] ), $r['week'] ),
			'html'    => $html,
			'text'    => $text,
		);
	}

	/** Bars made of table cells, which every mail app draws. A row's value is a number, or text that starts with one. */
	private static function bars( array $rows ) {
		$max = max( 1, max( array_map( 'intval', $rows ) ) );
		$h   = '<table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse">';
		foreach ( $rows as $label => $value ) {
			$wide = (int) round( 100 * (int) $value / $max );
			$h   .= '<tr><td width="42%" style="padding:6px 12px 6px 0;font:15px/1.4 Arial,sans-serif;color:#1f2937">' . esc_html( $label ) . '</td><td style="padding:6px 0">'
				. ( $wide > 0 ? '<table role="presentation" cellpadding="0" cellspacing="0" width="' . $wide . '%" style="border-collapse:collapse"><tr><td height="14" style="height:14px;background:#2563eb;font-size:1px;line-height:1px">&nbsp;</td></tr></table>' : '' )
				. '</td><td width="22%" align="right" style="padding:6px 0 6px 10px;font:700 15px/1.4 Arial,sans-serif;color:#1f2937;white-space:nowrap">' . esc_html( (string) $value ) . '</td></tr>';
		}
		return $h . '</table>';
	}
}
