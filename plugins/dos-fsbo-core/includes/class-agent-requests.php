<?php
/**
 * "Talk to a listing agent": when the dashboard offers it, and how a seller's request is recorded and delivered.
 *
 * Delivery is an email to the address in Settings, plus an optional JSON webhook, plus the lead queue when
 * DoS Leads is active. This is the one place a seller's details leave the site, and only after the seller ticks the consent box.
 *
 * A request is about a listing and kept on it. A seller with no listing yet (or only sold ones) can also ask;
 * that one is kept on the user, and counts for any listing they add in the next 30 days (0.42.0).
 *
 * When the 30-day card first applies, the seller also gets it by email with the market summary (0.43.0), and again
 * 15 and 30 days later, once each (0.43.1). Only if their market emails are on; that email goes to the seller and shares nothing with anyone.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Agent_Requests {

	const DEFAULT_NUDGE_DAYS = 30;
	const LIMIT_DAYS         = 30;
	const REQUESTS_META      = '_fsbo_agent_requests';
	/** User meta: requests made with no listing to ask about. */
	const SELLER_META        = '_fsbo_agent_seller_requests';
	const SNOOZE_META        = '_fsbo_agent_snooze_until';
	const DISMISS_META       = '_fsbo_agent_dismissed';
	/** The week (Monday, Y-m-d) whose market prompt the seller put away with "Not now". */
	const MARKET_HIDDEN_META = '_fsbo_market_hidden';
	/** A market prompt goes stale after this many days, if no later check replaces it. */
	const MARKET_DAYS        = 8;
	/** What led to a request; anything else is recorded as the first. */
	/** email_triggers() are accepted too. */
	const TRIGGERS           = array( 'link', 'card_30_day', 'market_new', 'market_gone', 'email_30_day' );
	/** When the first market-check email was sent (or tried) for a listing. Later ones: mail_meta(). */
	const MAIL_30_META       = '_fsbo_agent_30_mail';
	/** An email goes this many days past its step at most, so older listings aren't all mailed at once. */
	const MAIL_30_WINDOW     = 6;
	/** Days between one market-check email and the next. */
	const MAIL_STEP_GAP      = 15;
	const KEEP               = 10;
	const RETRY_HOOK         = 'fsbo_agent_request_retry';
	const SELLER_RETRY_HOOK  = 'fsbo_agent_seller_request_retry';
	const BEST_TIMES         = array( 'morning', 'afternoon', 'evening' );
	/** Held on the listing, or on the seller, while a request is being recorded and sent. */
	const LOCK_META          = '_fsbo_agent_lock';
	const LOCK_SECONDS       = 60;

	public static function hooks() {
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 10, 2 );
		add_action( self::SELLER_RETRY_HOOK, array( __CLASS__, 'retry_seller' ), 10, 2 );
		// After expiry, so a listing that just ran out isn't mailed.
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'send_30_day_mails' ), 60 );
	}

	/* ---------- Settings ---------- */

	public static function recipient() {
		$email = sanitize_email( (string) get_option( 'fsbo_agent_email', '' ) );
		return is_email( $email ) ? $email : '';
	}

	/** Without a recipient the card, links and form are all hidden. */
	public static function enabled() {
		return '' !== self::recipient();
	}

	public static function webhook() {
		$url = (string) get_option( 'fsbo_agent_webhook', '' );
		return '' !== $url && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? $url : '';
	}

	public static function nudge_days() {
		return max( 7, min( 365, (int) get_option( 'fsbo_agent_nudge_days', self::DEFAULT_NUDGE_DAYS ) ) );
	}

	/** https only, and it must pass WordPress's URL check. Anything else saves as empty. */
	public static function sanitize_webhook( $value ) {
		$raw = trim( (string) $value );
		$url = esc_url_raw( $raw, array( 'https' ) );
		$url = '' !== $url && wp_http_validate_url( $url ) ? $url : '';
		if ( '' !== $raw && '' === $url && function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'fsbo_agent_webhook', 'fsbo_agent_webhook', __( 'The agent request webhook was not saved: it must be a valid https:// address.', 'dos-fsbo-core' ) );
		}
		return $url;
	}

	/** The key that signs X-FSBO-Signature: derived from the site salt, so the salt itself is never shown. */
	public static function signing_key() {
		return hash_hmac( 'sha256', 'fsbo-agent-webhook', wp_salt( 'auth' ) );
	}

	public static function consent_text() {
		return __( 'Share my listing details and contact info with a licensed real estate agent who may contact me. The agent is independent of this site.', 'dos-fsbo-core' );
	}

	/** What the dashboard script needs. */
	public static function config() {
		return array(
			'enabled'     => self::enabled(),
			'nudgeDays'   => self::nudge_days(),
			'consentText' => self::consent_text(),
		);
	}

	/* ---------- Stored requests ---------- */

	public static function requests( $listing_id ) {
		$list = get_post_meta( (int) $listing_id, self::REQUESTS_META, true );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	public static function last_request_ts( $listing_id ) {
		$ts = 0;
		foreach ( self::requests( $listing_id ) as $entry ) {
			$ts = max( $ts, (int) ( $entry['ts'] ?? 0 ) );
		}
		return $ts;
	}

	private static function save_requests( $listing_id, array $list ) {
		update_post_meta( (int) $listing_id, self::REQUESTS_META, array_slice( array_values( $list ), -self::KEEP ) );
	}

	public static function seller_requests( $user_id ) {
		$list = get_user_meta( (int) $user_id, self::SELLER_META, true );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/** The newest requests made with no listing, across sellers, each with its user_id. For the Review page. */
	public static function recent_seller_requests( $count = 10 ) {
		$out = array();
		foreach ( get_users( array( 'meta_key' => self::SELLER_META, 'fields' => 'ID' ) ) as $user_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$out = array_merge( $out, self::seller_requests( $user_id ) );
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['ts'] - (int) $a['ts'];
			}
		);
		return array_slice( $out, 0, $count );
	}

	public static function seller_last_ts( $user_id ) {
		$ts = 0;
		foreach ( self::seller_requests( $user_id ) as $entry ) {
			$ts = max( $ts, (int) ( $entry['ts'] ?? 0 ) );
		}
		return $ts;
	}

	private static function save_seller_requests( $user_id, array $list ) {
		update_user_meta( (int) $user_id, self::SELLER_META, array_slice( array_values( $list ), -self::KEEP ) );
	}

	private static function recent( $ts ) {
		return $ts && time() - $ts < self::LIMIT_DAYS * DAY_IN_SECONDS;
	}

	/** The last request that counts for a listing: its own, or a recent one its seller made before it existed. */
	private static function latest_ts( $post ) {
		$seller = self::seller_last_ts( $post->post_author );
		return max( self::last_request_ts( $post->ID ), self::recent( $seller ) ? $seller : 0 );
	}

	/** When the listing went live: the publish time, else the first approval. 0 when neither is a believable date. */
	private static function live_since( $post ) {
		$ts = (int) get_post_time( 'U', true, $post );
		if ( $ts < 946684800 ) {
			// A missing post date reads as 0 or earlier, which would count decades of days.
			$ts = (int) get_post_meta( $post->ID, Activity::FIRST_LIVE, true );
		}
		return $ts >= 946684800 ? $ts : 0;
	}

	public static function days_live( $post ) {
		$since = self::live_since( $post );
		return $since ? max( 0, (int) floor( ( time() - $since ) / DAY_IN_SECONDS ) ) : 0;
	}

	/* ---------- Eligibility ---------- */

	/**
	 * What owner_view reports: whether the card shows, whether the form may be opened, the last request time and
	 * this week's market prompt, if any.
	 *
	 * @param \WP_Post $post    Listing.
	 * @param array    $summary Activity::summary() for the listing.
	 */
	public static function state( $post, array $summary ) {
		$last = self::latest_ts( $post );
		$out  = array(
			'card'            => false,
			'can_request'     => false,
			'last_request_ts' => $last,
			'market'          => null,
		);
		if ( ! self::enabled() || (int) $post->post_author !== get_current_user_id() ) {
			return $out;
		}
		if ( self::recent( $last ) || Data_Model::ST_SOLD === $post->post_status ) {
			return $out;
		}
		$out['can_request'] = true;
		$out['market']      = self::market_for( $post, $summary );

		$out['card'] = self::card_due( $post, $summary );
		return $out;
	}

	/** The 30-day card's own rules, apart from who is looking and whether a request is recent. */
	private static function card_due( $post, array $summary ) {
		$snooze = (int) get_post_meta( $post->ID, self::SNOOZE_META, true );
		return 'publish' === $post->post_status
			&& self::days_live( $post ) >= self::nudge_days()
			&& empty( $summary['open_offer'] )
			&& $snooze < time()
			&& ! get_post_meta( $post->ID, self::DISMISS_META, true );
	}

	/* ---------- The market-check emails ---------- */

	/** The days live the market check is emailed on: the nudge days, then twice more. */
	public static function mail_steps() {
		$first = self::nudge_days();
		return array( $first, $first + self::MAIL_STEP_GAP, $first + 2 * self::MAIL_STEP_GAP );
	}

	/** The step whose window the listing is in today, else 0. An earlier step that was missed is never sent. */
	public static function mail_step( $post ) {
		$days = self::days_live( $post );
		foreach ( self::mail_steps() as $step ) {
			if ( $days >= $step && $days <= $step + self::MAIL_30_WINDOW ) {
				return $step;
			}
		}
		return 0;
	}

	/** The post meta that marks a step as sent. The first keeps the key 0.43.0 used. */
	public static function mail_meta( $step ) {
		return self::nudge_days() === (int) $step ? self::MAIL_30_META : '_fsbo_agent_mail_' . (int) $step;
	}

	/** The emails' button triggers. email_30_day stays whatever the nudge days: emails already sent link with it. */
	public static function email_triggers() {
		$triggers = array( 'email_30_day' );
		foreach ( self::mail_steps() as $step ) {
			$triggers[] = 'email_' . $step . '_day';
		}
		return array_values( array_unique( $triggers ) );
	}

	/** No second email within a day, even if the nudge days setting moved the steps in between. */
	private static function mailed_today( $post ) {
		foreach ( self::mail_steps() as $step ) {
			if ( (int) get_post_meta( $post->ID, self::mail_meta( $step ), true ) > time() - DAY_IN_SECONDS ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the seller should get a market-check email now: the card applies (no open offer, no recent request, not
	 * snoozed or dismissed), the listing is in a step's window, that step hasn't been mailed, it is watched (a 5-digit
	 * ZIP, so its dashboard has the email switch) and its market emails are on.
	 *
	 * @param \WP_Post $post    Listing.
	 * @param array    $summary Activity::summary() for the listing.
	 */
	public static function mail_due( $post, array $summary ) {
		$step = self::mail_step( $post );
		return self::enabled()
			&& $step
			&& self::card_due( $post, $summary )
			&& ! self::recent( self::latest_ts( $post ) )
			&& ! get_post_meta( $post->ID, self::mail_meta( $step ), true )
			&& ! self::mailed_today( $post )
			&& Competition::is_watched( $post )
			&& Competition::email_on( $post )
			&& is_email( Mailer::seller_email( $post ) );
	}

	/** Daily. */
	public static function send_30_day_mails() {
		if ( ! self::enabled() ) {
			return;
		}
		$now   = time();
		$steps = self::mail_steps();
		// Only live listings published from the first step's window to the last's; mail_step below is the exact test.
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => Zillow::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'date_query'     => array(
					array(
						'column'    => 'post_date_gmt',
						'after'     => gmdate( 'Y-m-d H:i:s', $now - ( end( $steps ) + self::MAIL_30_WINDOW + 1 ) * DAY_IN_SECONDS ),
						'before'    => gmdate( 'Y-m-d H:i:s', $now - $steps[0] * DAY_IN_SECONDS ),
						'inclusive' => true,
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			// The day count first: it needs no query.
			$step = $post && 'publish' === $post->post_status ? self::mail_step( $post ) : 0;
			if ( ! $step ) {
				continue;
			}
			$activity = Activity::summary( $post->ID );
			if ( ! self::mail_due( $post, $activity ) ) {
				continue;
			}
			// Marked before sending: one try, whatever happens. Adding it only once stops two runs both sending.
			if ( ! add_post_meta( $post->ID, self::mail_meta( $step ), time(), true ) ) {
				continue;
			}
			$dashboard = Lifecycle::page_url( 'dashboard' );
			$off       = Competition::off_url( $post->ID );
			$mail      = self::mail_30(
				array(
					'zip'       => Competition::clean_zip( Repository::get_field( $post->ID, 'zip' ) ),
					'address'   => Mailer::address_line( $post->ID ),
					'step'      => $step,
					'days'      => self::days_live( $post ),
					'views'     => (int) get_post_meta( $post->ID, Repository::VIEWS_TOTAL, true ),
					'showings'  => (int) $activity['showings'],
					'market'    => Competition::market_summary( $post ),
					// A query, not a hash: it has to survive signing in.
					'link'      => add_query_arg( array( 'fsbo_agent' => 'email_' . $step . '_day', 'fsbo_for' => (int) $post->ID ), $dashboard ),
					'dashboard' => $dashboard,
					'site'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					'home'      => home_url( '/' ),
					'mailing'   => trim( (string) get_option( 'fsbo_mailing_address', '' ) ),
					'off'       => $off,
				)
			);
			if ( ! Mailer::send_html( Mailer::seller_email( $post ), $mail['subject'], $mail['html'], $mail['text'], Competition::off_headers( $off ) ) ) {
				error_log( 'FSBO: ' . $step . '-day email failed (listing ' . (int) $post->ID . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * A market-check email: a plain-text version and an HTML one laid out in tables with inline styles. Pure:
	 * everything comes in $data.
	 *
	 * @param array $data zip, address, step, days, views, showings, market (Competition::market_summary or null),
	 *                    link, dashboard, site, home, mailing (postal address, may be ''), off (the turn-off link).
	 * @return array subject, html, text.
	 */
	public static function mail_30( array $data ) {
		$e       = static function ( $v ) {
			return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
		};
		$count   = static function ( $n, $one, $many ) {
			return number_format( $n ) . ' ' . ( 1 === (int) $n ? $one : $many );
		};
		$subject = $data['market']
			? sprintf( '%d days on the market: how homes like yours are doing in %s', $data['step'], $data['zip'] )
			: sprintf( '%d days on the market: how your listing is doing', $data['step'] );
		$intro   = 'Your home' . ( '' !== $data['address'] ? ' at ' . $data['address'] : '' ) . ' has been live for ' . $count( $data['days'], 'day', 'days' )
			. ', with ' . $count( $data['views'], 'view', 'views' ) . ' and ' . $count( $data['showings'], 'showing', 'showings' ) . ' logged.';
		$offer   = 'Want an agent\'s take on your price? It\'s optional, and you can keep selling on your own.';
		$footer  = 'You\'re getting this because market emails are on for this listing. Turn them off on your dashboard.';
		$market  = $data['market'];
		$heading = $market ? Competition::summary_heading( $market ) : '';
		$tiles   = $market ? Competition::summary_tiles( $market ) : array();
		$sold    = $market ? Competition::sold_line( $market ) : '';
		$note    = $market ? Competition::summary_note( $market ) : '';

		$lines = array( $intro, '' );
		if ( $market ) {
			$lines[] = $heading;
			foreach ( $tiles as $tile ) {
				$lines[] = '- ' . $tile[0] . ' ' . $tile[1];
			}
			if ( '' !== $sold ) {
				$lines[] = $sold;
			}
			$lines[] = $note;
			$lines[] = '';
		}
		array_push( $lines, $offer, 'Talk to an agent: ' . $data['link'], '', $footer, 'Dashboard: ' . $data['dashboard'], 'Turn off market emails: ' . $data['off'], '', '-- ', $data['site'], $data['home'] );
		if ( '' !== $data['mailing'] ) {
			$lines[] = $data['mailing'];
		}

		// What the inbox shows beside the subject: the counts there are, each worded for its own basis.
		$preview = array();
		if ( $market && isset( $market['total'] ) ) {
			$preview[] = $count( $market['total'], 'home', 'homes' ) . ( 'zip' === $market['basis'] ? ' for sale in ' . $market['zip'] : ' like yours for sale' );
		}
		if ( '' !== $sold ) {
			$n         = $market['sold']['count'];
			$preview[] = $preview && $market['sold']['basis'] === $market['basis']
				? number_format( $n ) . ' sold in the last 30 days'
				: $count( $n, 'home', 'homes' ) . ( 'zip' === $market['sold']['basis'] ? ' sold in ' . $market['zip'] : ' like yours sold' ) . ' in the last 30 days';
		}
		$preheader = $preview ? implode( ', ', $preview ) . '.' : 'Your listing has been live for ' . $count( $data['days'], 'day', 'days' ) . '.';

		$font   = 'font-family:Arial,Helvetica,sans-serif;';
		$navy   = '#1f3a5f';
		$orange = '#c2541f';
		$ink    = '#1b2433';
		$muted  = '#6b7280';
		$line   = '#e5e9ef';
		$label  = $font . 'font-size:12px;line-height:16px;font-weight:bold;letter-spacing:0.6px;color:' . $muted . ';';
		$table  = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"';
		// Tiles are cells of a spaced table, so those in a row are the same height. The spacing is part of the 28px inset.
		$grid   = '<table role="presentation" width="100%" cellpadding="0" cellspacing="8" border="0" style="border-collapse:separate;table-layout:fixed;">';

		$html  = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e( $subject ) . '</title></head>';
		$html .= '<body style="margin:0;padding:0;background:#eef4fa;">';
		// The padding keeps the body text out of the inbox preview.
		$html .= '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">' . $e( $preheader ) . str_repeat( '&zwnj;&nbsp;', 40 ) . '</div>';
		$html .= $table . ' bgcolor="#eef4fa" style="background:#eef4fa;"><tr><td align="center" style="padding:24px 12px;">';
		$html .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;">';

		$html .= '<tr><td bgcolor="' . $navy . '" style="padding:22px 28px 24px;background:' . $navy . ';border-radius:12px 12px 0 0;' . $font . '">';
		$html .= '<div style="font-size:13px;line-height:18px;"><a href="' . $e( $data['home'] ) . '" style="color:#c9d6e6;text-decoration:none;">' . $e( $data['site'] ) . '</a></div>';
		$html .= '<h1 style="margin:8px 0 0;font-size:24px;line-height:30px;font-weight:bold;color:#ffffff;">Your ' . $e( $data['step'] ) . '-day market check</h1>';
		if ( '' !== $data['address'] ) {
			$html .= '<div style="margin-top:4px;font-size:14px;line-height:20px;color:#dbe5f1;">' . $e( $data['address'] ) . '</div>';
		}
		$html .= '</td></tr>';

		$html .= '<tr><td style="padding:22px 28px 0;' . $label . '">YOUR LISTING SO FAR</td></tr>';
		$html .= '<tr><td style="padding:2px 20px 0;">' . $grid . '<tr>';
		$stats = array(
			array( $data['days'], 'day live', 'days live' ),
			array( $data['views'], 'view', 'views' ),
			array( $data['showings'], 'showing', 'showings' ),
		);
		foreach ( $stats as $stat ) {
			$html .= '<td width="33%" align="center" valign="top" style="padding:12px 4px;border:1px solid ' . $line . ';border-radius:8px;' . $font . '"><div style="font-size:22px;line-height:28px;font-weight:bold;color:' . $ink . ';">' . $e( number_format( $stat[0] ) ) . '</div><div style="font-size:12px;line-height:16px;color:' . $muted . ';">' . $e( 1 === (int) $stat[0] ? $stat[1] : $stat[2] ) . '</div></td>';
		}
		$html .= '</tr></table></td></tr>';

		if ( $market ) {
			$html .= '<tr><td style="padding:18px 28px 0;' . $label . '">' . $e( strtoupper( $heading ) ) . '</td></tr>';
			$parts = Competition::summary_tile_parts( $market );
			if ( $parts ) {
				$html .= '<tr><td style="padding:2px 20px 0;">' . $grid;
				// Two across, so they fit a phone.
				foreach ( array_chunk( $parts, 2 ) as $pair ) {
					$html .= '<tr>';
					foreach ( $pair as $tile ) {
						$detail = $e( $tile['detail'] ) . ( '' !== $tile['strong'] ? '<b>' . $e( $tile['strong'] ) . '</b>' : '' );
						$html  .= '<td width="50%" align="left" valign="top" bgcolor="#f5f7fa" style="padding:14px 16px;background:#f5f7fa;border-radius:8px;' . $font . '"><div style="font-size:12px;line-height:16px;color:' . $muted . ';">' . $e( $tile['label'] ) . '</div><div style="font-size:24px;line-height:30px;font-weight:bold;color:' . $navy . ';">' . $e( $tile['number'] ) . '</div>';
						$html  .= ( '' !== $detail ? '<div style="font-size:12px;line-height:16px;color:' . $ink . ';">' . $detail . '</div>' : '' ) . '</td>';
					}
					$html .= ( 1 === count( $pair ) ? '<td width="50%"></td>' : '' ) . '</tr>';
				}
				$html .= '</table></td></tr>';
			}
			if ( '' !== $sold ) {
				$sentence = '';
				foreach ( Competition::sold_parts( $market ) as $part ) {
					$sentence .= $part[1] ? '<b>' . $e( $part[0] ) . '</b>' : $e( $part[0] );
				}
				$html .= '<tr><td style="padding:12px 28px 0;">' . $table . ' style="border-collapse:separate;"><tr><td bgcolor="#f3f8fd" style="padding:14px 16px;background:#f3f8fd;border:1px solid #d6e4f2;border-radius:8px;' . $font . '">';
				$html .= '<div style="font-size:12px;line-height:16px;font-weight:bold;color:' . $navy . ';">SOLD IN THE LAST 30 DAYS</div>';
				$html .= '<div style="margin-top:6px;font-size:15px;line-height:22px;color:' . $ink . ';">' . $sentence . '</div></td></tr></table></td></tr>';
			}
			$html .= '<tr><td style="padding:10px 28px 0;' . $font . 'font-size:12px;line-height:18px;color:' . $muted . ';">' . $e( $note ) . '</td></tr>';
		}

		$html .= '<tr><td style="padding:24px 28px;">' . $table . ' style="border-collapse:separate;"><tr><td align="center" bgcolor="#fbf1ec" style="padding:20px;background:#fbf1ec;border-radius:10px;' . $font . '">';
		$html .= '<div style="font-size:18px;line-height:24px;font-weight:bold;color:' . $ink . ';">Want an agent\'s take on your price?</div>';
		$html .= '<div style="margin:6px 0 14px;font-size:14px;line-height:20px;color:#4b5563;">It\'s optional, and you can keep selling on your own.</div>';
		// Outlook ignores padding on a link, so the cell carries it there.
		$html .= '<table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto;border-collapse:separate;"><tr><td align="center" bgcolor="' . $orange . '" style="background:' . $orange . ';border-radius:8px;mso-padding-alt:13px 28px;">';
		$html .= '<a href="' . $e( $data['link'] ) . '" style="display:inline-block;padding:13px 28px;' . $font . 'font-size:16px;line-height:20px;font-weight:bold;color:#ffffff;text-decoration:none;">Talk to an agent</a></td></tr></table>';
		$html .= '</td></tr></table></td></tr>';

		$html .= '<tr><td align="center" style="padding:18px 28px 22px;border-top:1px solid ' . $line . ';' . $font . 'font-size:12px;line-height:18px;color:' . $muted . ';">' . $e( 'You\'re getting this because market emails are on for this listing.' ) . '<br>';
		$html .= '<a href="' . $e( $data['dashboard'] ) . '" style="color:' . $muted . ';">Open your dashboard</a> &middot; <a href="' . $e( $data['off'] ) . '" style="color:' . $muted . ';">Turn off market emails</a><br>';
		$html .= '<span style="color:#9aa3af;">' . $e( $data['site'] ) . ( '' !== $data['mailing'] ? ' &middot; ' . nl2br( $e( $data['mailing'] ) ) : '' ) . '</span></td></tr>';
		$html .= '</table></td></tr></table></body></html>';

		return array(
			'subject' => $subject,
			'html'    => $html,
			'text'    => implode( "\n", $lines ) . "\n",
		);
	}

	/** A listing that isn't sold: requests are made about it, not by the seller alone. */
	private static function has_open_listing( array $posts ) {
		foreach ( $posts as $post ) {
			if ( Data_Model::ST_SOLD !== $post->post_status ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the dashboard knows about the seller apart from any listing: whether a request with no listing would
	 * be taken, the last such request, and whether it is inside the 30 days.
	 *
	 * @param int        $user_id Seller.
	 * @param array|null $posts   The seller's listings, when the caller already has them.
	 */
	public static function seller_state( $user_id, $posts = null ) {
		$last    = self::seller_last_ts( $user_id );
		$limited = self::enabled() && self::recent( $last );
		return array(
			'can_request'     => self::enabled() && ! $limited && ! current_user_can( 'edit_others_fsbo_listings' ) && ! self::has_open_listing( null === $posts ? Repository::owner_posts( $user_id ) : $posts ),
			'last_request_ts' => $last,
			'limited'         => $limited,
		);
	}

	/**
	 * The market prompt to show for a listing (dashboard card and weekly email), or null. The event comes from the
	 * weekly competition check; it is held back after "Not now" or "Don't show again", within 30 days of a request,
	 * while an offer is open, when the listing says too little to compare, and once it is no longer live or waiting
	 * to be (under contract included).
	 *
	 * @param \WP_Post $post    Listing.
	 * @param array    $summary Activity::summary() for the listing.
	 * @return array|null type (new, gone or both), trigger, zip and the facts of one example home.
	 */
	public static function market_for( $post, array $summary ) {
		$event = get_post_meta( $post->ID, Competition::MARKET_META, true );
		if ( ! is_array( $event ) || ! self::enabled() || time() - (int) $event['ts'] > self::MARKET_DAYS * DAY_IN_SECONDS ) {
			return null;
		}
		if (
			self::recent( self::latest_ts( $post ) )
			|| ! empty( $summary['open_offer'] )
			|| get_post_meta( $post->ID, self::DISMISS_META, true )
			|| get_post_meta( $post->ID, self::MARKET_HIDDEN_META, true ) === $event['week']
			|| ! in_array( $post->post_status, array( 'draft', 'pending', Data_Model::ST_AWAITING, 'publish' ), true )
			|| ! Competition::comparable( $post->ID )
			|| Competition::clean_zip( Repository::get_field( $post->ID, 'zip' ) ) !== $event['zip']
		) {
			return null;
		}
		return array(
			'type'    => $event['type'],
			'trigger' => 'gone' === $event['type'] ? 'market_gone' : 'market_new',
			'zip'     => $event['zip'],
		) + $event['home'];
	}

	/* ---------- REST ---------- */

	private static function body( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : (array) $request->get_body_params();
	}

	/** POST my/listings/{id}/agent-card { action: snooze|dismiss|market_later } */
	public static function rest_card( \WP_REST_Request $request ) {
		$post   = get_post( (int) $request['id'] );
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can change this card.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		$action = sanitize_key( (string) ( self::body( $request )['action'] ?? '' ) );
		if ( 'snooze' === $action ) {
			update_post_meta( $post->ID, self::SNOOZE_META, time() + self::LIMIT_DAYS * DAY_IN_SECONDS );
		} elseif ( 'dismiss' === $action ) {
			update_post_meta( $post->ID, self::DISMISS_META, 1 );
		} elseif ( 'market_later' === $action ) {
			$event = get_post_meta( $post->ID, Competition::MARKET_META, true );
			if ( is_array( $event ) ) {
				update_post_meta( $post->ID, self::MARKET_HIDDEN_META, $event['week'] );
			}
		} else {
			return new \WP_Error( 'fsbo_bad_action', __( 'Action must be snooze, dismiss or market_later.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( Repository::owner_view( get_post( $post->ID ) ) );
	}

	/** POST my/listings/{id}/agent-request */
	public static function rest_request( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! self::enabled() ) {
			return new \WP_Error( 'fsbo_agent_off', __( 'Listing agent requests are not available right now.', 'dos-fsbo-core' ), array( 'status' => 503 ) );
		}
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can ask for help with a listing.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( Data_Model::ST_SOLD === $post->post_status ) {
			return new \WP_Error( 'fsbo_agent_status', __( 'This listing is marked sold, so there is nothing to ask an agent about.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$limit = self::listing_limit_error( $post );
		if ( $limit ) {
			return $limit;
		}

		$input  = self::body( $request );
		$fields = self::fields( $input );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		if ( ! self::lock( 'post', $post->ID ) ) {
			return self::busy_error();
		}
		try {
			// Read again under the lock: another request may have been recorded since the check above.
			$limit = self::listing_limit_error( $post );
			return $limit ? $limit : self::record( $post, $fields );
		} finally {
			delete_post_meta( $post->ID, self::LOCK_META );
		}
	}

	/** Store one listing request and deliver it. */
	private static function record( $post, array $fields ) {
		$entry = self::entry( $fields );
		// Record first, then deliver: a request is never lost if delivery dies midway.
		$list   = self::requests( $post->ID );
		$list[] = $entry;
		self::save_requests( $post->ID, $list );

		$payload = self::payload( $post, $entry );
		self::queue_lead( $post, $entry, $payload );
		$entry['email_ok'] = self::send_email( $post, $entry, $payload );
		if ( $entry['webhook'] ) {
			$entry['webhook_ok'] = self::send_webhook( $entry, $payload );
		}
		self::update_flags( $post->ID, $entry );

		if ( ! $entry['email_ok'] || ( $entry['webhook'] && ! $entry['webhook_ok'] ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::RETRY_HOOK, array( $post->ID, $entry['id'] ) );
		}
		return rest_ensure_response( Repository::owner_view( get_post( $post->ID ) ) );
	}

	/**
	 * The 429 for a listing asked about in the last 30 days, or null. When only the seller's request from before
	 * the listing is recent, the message doesn't say the listing was asked about.
	 */
	private static function listing_limit_error( $post ) {
		$own = self::last_request_ts( $post->ID );
		if ( self::recent( $own ) ) {
			return new \WP_Error(
				'fsbo_agent_limit',
				/* translators: %s: date of the earlier request. */
				sprintf( __( 'You already asked about this listing on %s.', 'dos-fsbo-core' ), wp_date( get_option( 'date_format', 'F j, Y' ), $own ) ),
				array( 'status' => 429 )
			);
		}
		$seller = self::seller_last_ts( $post->post_author );
		return self::recent( $seller ) ? self::seller_limit_error( $seller ) : null;
	}

	/**
	 * Stop a double submit while a request is being recorded and sent. A lock older than a minute was left by a
	 * request that died. WordPress's "unique" meta is a check and then an insert, so this narrows the window to
	 * that instant rather than closing it.
	 *
	 * @param string $type 'post' or 'user'.
	 * @param int    $id   Listing or seller ID.
	 */
	private static function lock( $type, $id ) {
		$add = 'user' === $type ? 'add_user_meta' : 'add_post_meta';
		if ( ! $add( $id, self::LOCK_META, time(), true ) ) {
			$since = (int) ( 'user' === $type ? get_user_meta( $id, self::LOCK_META, true ) : get_post_meta( $id, self::LOCK_META, true ) );
			if ( time() - $since < self::LOCK_SECONDS ) {
				return false;
			}
			if ( 'user' === $type ) {
				delete_user_meta( $id, self::LOCK_META );
			} else {
				delete_post_meta( $id, self::LOCK_META );
			}
			if ( ! $add( $id, self::LOCK_META, time(), true ) ) {
				return false;
			}
		}
		// Drop this page load's copy of the meta, so the check under the lock reads the database.
		wp_cache_delete( $id, $type . '_meta' );
		return true;
	}

	private static function busy_error() {
		return new \WP_Error( 'fsbo_agent_busy', __( 'Your request is already being sent. Wait a minute, then reload the page.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
	}

	/** The contact fields both request routes take, checked, or the error to send back. Counts toward the daily cap. */
	private static function fields( array $input ) {
		if ( ! isset( $input['consent'] ) || ! in_array( $input['consent'], array( true, 'true', '1', 1 ), true ) ) {
			return new \WP_Error( 'fsbo_consent', __( 'Tick the box to share your details with an agent.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$phone = isset( $input['phone'] ) && is_scalar( $input['phone'] ) ? trim( (string) $input['phone'] ) : '';
		if ( ! preg_match( '/^[0-9 +().\-]{7,20}$/', $phone ) ) {
			return new \WP_Error( 'fsbo_bad_phone', __( 'Enter a phone number of 7 to 20 characters: digits, spaces and + ( ) - .', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$best = isset( $input['best_time'] ) && is_scalar( $input['best_time'] ) ? (string) $input['best_time'] : '';
		if ( ! in_array( $best, self::BEST_TIMES, true ) ) {
			return new \WP_Error( 'fsbo_bad_time', __( 'Choose morning, afternoon or evening.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$note = isset( $input['note'] ) && is_scalar( $input['note'] ) ? sanitize_textarea_field( (string) $input['note'] ) : '';
		if ( mb_strlen( $note ) > 1000 ) {
			return new \WP_Error( 'fsbo_bad_note', __( 'Keep the note to 1,000 characters.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$trigger = isset( $input['trigger'] ) && in_array( $input['trigger'], array_merge( self::TRIGGERS, self::email_triggers() ), true ) ? $input['trigger'] : self::TRIGGERS[0];
		if ( ! Security::hit( 'agent_request:' . get_current_user_id(), 10, DAY_IN_SECONDS ) ) {
			return self::rate_error();
		}
		return array(
			'phone'     => $phone,
			'best_time' => $best,
			'note'      => $note,
			'trigger'   => $trigger,
		);
	}

	private static function rate_error() {
		return new \WP_Error( 'fsbo_rate', __( 'Too many requests. Try again tomorrow.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
	}

	/** A new stored request, not yet delivered. */
	private static function entry( array $fields ) {
		return array(
			'id'           => wp_generate_uuid4(),
			'ts'           => time(),
			'user_id'      => get_current_user_id(),
		) + $fields + array(
			'consent'      => true,
			'consent_text' => self::consent_text(),
			'to'           => self::recipient(),
			'webhook'      => '' !== self::webhook(),
			'email_ok'     => false,
			'webhook_ok'   => false,
			'attempts'     => 1,
		);
	}

	/* ---------- Requests with no listing ---------- */

	/** Optional street, unit, city, state and ZIP, as typed on step 1 of the listing editor. */
	private static function location( array $input ) {
		$out = array();
		foreach ( array( 'street', 'unit', 'city', 'state', 'zip' ) as $key ) {
			$out[ $key ] = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( sanitize_text_field( (string) $input[ $key ] ) ) : '';
		}
		foreach ( array( 'street' => 120, 'unit' => 40 ) as $key => $max ) {
			// These reach the email's subject, so no control characters.
			$out[ $key ] = trim( mb_substr( (string) preg_replace( '/\p{Cc}+/u', '', $out[ $key ] ), 0, $max ) );
		}
		$out['city']  = mb_substr( $out['city'], 0, 80 );
		$out['state'] = preg_match( '/^[A-Za-z]{2}$/D', $out['state'] ) ? strtoupper( $out['state'] ) : '';
		if ( '' !== $out['zip'] && ! preg_match( '/^\d{5}$/D', $out['zip'] ) ) {
			return new \WP_Error( 'fsbo_bad_zip', __( 'Enter a 5-digit ZIP code.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		return $out;
	}

	private static function seller_limit_error( $ts ) {
		return new \WP_Error(
			'fsbo_agent_limit',
			/* translators: %s: date of the earlier request. */
			sprintf( __( 'You already asked for an agent on %s.', 'dos-fsbo-core' ), wp_date( get_option( 'date_format', 'F j, Y' ), $ts ) ),
			array( 'status' => 429 )
		);
	}

	/** POST my/agent-request: a seller with no listing to ask about. */
	public static function rest_seller_request( \WP_REST_Request $request ) {
		$user_id = get_current_user_id();
		if ( ! self::enabled() ) {
			return new \WP_Error( 'fsbo_agent_off', __( 'Listing agent requests are not available right now.', 'dos-fsbo-core' ), array( 'status' => 503 ) );
		}
		if ( current_user_can( 'edit_others_fsbo_listings' ) ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'This is for sellers, not site admins.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( self::has_open_listing( Repository::owner_posts( $user_id ) ) ) {
			return new \WP_Error( 'fsbo_agent_listing', __( 'You have a listing, so ask about it from My listings.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$last = self::seller_last_ts( $user_id );
		if ( self::recent( $last ) ) {
			return self::seller_limit_error( $last );
		}

		$input    = self::body( $request );
		$location = self::location( $input );
		if ( is_wp_error( $location ) ) {
			return $location;
		}
		$fields = self::fields( $input );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		// The dashboard is the only way here, whatever the request says.
		$fields['trigger'] = self::TRIGGERS[0];
		// New accounts are free to make, so each connection has a tighter cap than each seller.
		if ( ! Security::hit( 'agent_request_ip:' . Security::ip_hash(), 3, DAY_IN_SECONDS ) ) {
			return self::rate_error();
		}
		if ( ! self::lock( 'user', $user_id ) ) {
			return self::busy_error();
		}
		try {
			// Read again under the lock: another request may have been recorded since the check above.
			$again = self::seller_last_ts( $user_id );
			return self::recent( $again ) ? self::seller_limit_error( $again ) : self::record_seller( $user_id, $fields + $location );
		} finally {
			delete_user_meta( $user_id, self::LOCK_META );
		}
	}

	/** Store one request with no listing and deliver it. */
	private static function record_seller( $user_id, array $fields ) {
		$entry = self::entry( $fields );
		// Record first, then deliver.
		$list   = self::seller_requests( $user_id );
		$list[] = $entry;
		self::save_seller_requests( $user_id, $list );

		$payload = self::seller_payload( $entry );
		self::queue_seller_lead( $entry, $payload );
		$entry['email_ok'] = self::send_seller_email( $entry, $payload );
		if ( $entry['webhook'] ) {
			$entry['webhook_ok'] = self::send_webhook( $entry, $payload );
		}
		$list = self::seller_requests( $user_id );
		foreach ( $list as $i => $row ) {
			if ( $row['id'] === $entry['id'] ) {
				$list[ $i ] = $entry;
			}
		}
		self::save_seller_requests( $user_id, $list );

		if ( ! $entry['email_ok'] || ( $entry['webhook'] && ! $entry['webhook_ok'] ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::SELLER_RETRY_HOOK, array( $user_id, $entry['id'] ) );
		}
		// The same shape as GET my/listings: a sold listing's state changes with this request too.
		return Rest::list_mine();
	}

	/**
	 * Hand the request to DoS Leads, if it is active. The request's own UUID is the event ID, so it can
	 * only ever be one lead. A failure here never stops the email.
	 */
	private static function queue_lead( $post, array $entry, array $payload ) {
		self::hand_lead(
			$entry,
			$payload,
			// The offers are counted only: no activity notes or message bodies.
			array(
				// The listing ID, not its URL: listing slugs are built from the street address.
				'listing_id'     => (int) $post->ID,
				'listing_status' => $payload['listing_status'],
				'trigger'        => $payload['trigger'],
				'city'           => (string) Repository::get_field( $post->ID, 'city' ),
				'state'          => (string) Repository::get_field( $post->ID, 'state' ),
				'price'          => $payload['price'],
				'status'         => $payload['status'],
				'days_live'      => $payload['days_live'],
				'views_7d'       => $payload['views_7d'],
				'showings'       => $payload['showings'],
				'offers'         => count( $payload['offers'] ),
				'best_time'      => $entry['best_time'],
				'note'           => $entry['note'],
				'request_id'     => $entry['id'],
			)
		);
	}

	/** City, state and ZIP only: the lead ledger never gets a street, unit or address. */
	private static function queue_seller_lead( array $entry, array $payload ) {
		self::hand_lead(
			$entry,
			$payload,
			array(
				'listing_status' => $payload['listing_status'],
				'trigger'        => $payload['trigger'],
			) + array_filter( array_intersect_key( $payload, array( 'city' => 1, 'state' => 1, 'zip' => 1 ) ), 'strlen' ) + array(
				'best_time'  => $entry['best_time'],
				'note'       => $entry['note'],
				'request_id' => $entry['id'],
			)
		);
	}

	private static function hand_lead( array $entry, array $payload, array $context ) {
		if ( ! function_exists( 'dos_lead' ) ) {
			return;
		}
		try {
			$result = \dos_lead(
				'seller.agent_request',
				array(
					'event_id' => $entry['id'],
					'person'   => array(
						'email' => $payload['seller_email'],
						'name'  => $payload['seller_name'],
						'phone' => $entry['phone'],
					),
					'consent'  => array(
						'share_with_agent' => true,
						'contact_by_phone' => true,
						'contact_by_text'  => false,
						'marketing_email'  => false,
						'text'             => self::consent_text(),
						'text_version'     => 'fsbo-agent-1',
					),
					'intent'   => 'sell',
					'context'  => $context,
				)
			);
			if ( is_wp_error( $result ) ) {
				error_log( 'FSBO: agent request lead not queued (' . $result->get_error_code() . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		} catch ( \Throwable $e ) {
			// The message is left out: it could quote the lead.
			error_log( 'FSBO: agent request lead not queued (exception)' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/** Write the delivery flags of one stored request. */
	private static function update_flags( $listing_id, array $entry ) {
		$list = self::requests( $listing_id );
		foreach ( $list as $i => $row ) {
			if ( $row['id'] === $entry['id'] ) {
				$list[ $i ]['email_ok']   = $entry['email_ok'];
				$list[ $i ]['webhook_ok'] = $entry['webhook_ok'];
				$list[ $i ]['attempts']   = $entry['attempts'];
			}
		}
		self::save_requests( $listing_id, $list );
	}

	/* ---------- Payload and delivery ---------- */

	/**
	 * What the agent receives, built once and used for both the email and the webhook.
	 *
	 * @param \WP_Post $post  Listing.
	 * @param array    $entry The stored request.
	 */
	public static function payload( $post, array $entry ) {
		$user      = get_userdata( (int) $post->post_author );
		$summary   = Activity::summary( $post->ID );
		$statuses  = Data_Model::statuses();
		$offers    = array();
		$live      = in_array( $post->post_status, Data_Model::live_statuses(), true );
		foreach ( Activity::entries( $post->ID ) as $row ) {
			if ( 'offer' === $row['type'] ) {
				// No notes: they are the seller's private remarks.
				$offers[] = array(
					'date'      => $row['happened_on'],
					'price'     => $row['price'],
					'financing' => $row['financing'],
					'status'    => $row['status'],
				);
			}
		}
		$out = array(
			'seller_name'  => $user ? html_entity_decode( $user->display_name, ENT_QUOTES ) : '',
			'seller_email' => $user ? $user->user_email : '',
			'phone'        => $entry['phone'],
			'best_time'    => $entry['best_time'],
			'note'         => $entry['note'],
			'address'      => Repository::address_text( $post->ID ),
			'price'        => (int) Repository::get_field( $post->ID, 'price' ),
			// Only a live or under-contract listing has a public page.
			'listing_url'  => $live ? get_permalink( $post ) : '',
			'status'       => isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ]['label'] : $post->post_status,
			'listing_status' => $post->post_status,
			'trigger'      => isset( $entry['trigger'] ) ? $entry['trigger'] : self::TRIGGERS[0],
			'days_live'    => $live ? self::days_live( $post ) : 0,
			'views'        => (int) get_post_meta( $post->ID, Repository::VIEWS_TOTAL, true ),
			'views_7d'     => Repository::views_last_days( $post->ID, 7 ),
			'threads'      => Messages::count_for_listing( $post->ID ),
			'showings'     => $summary['showings'],
			'groups'       => $summary['groups'],
			'offers'       => $offers,
			'request_id'   => $entry['id'],
			'site_url'     => home_url( '/' ),
		);
		// What the seller was looking at when they asked from the 30-day card or a market-check email. Never in the lead.
		if ( 'card_30_day' === $out['trigger'] || preg_match( '/^email_\d+_day$/D', $out['trigger'] ) ) {
			$market = Competition::market_summary( $post );
			if ( $market ) {
				$out['market'] = $market;
			}
		}
		return $out;
	}

	/** The agent email's market block: the summary's numbers as plain lines. */
	private static function market_lines( array $market ) {
		$money = static function ( $n ) {
			return '$' . number_format_i18n( $n );
		};
		$lines = array(
			'',
			/* translators: %s: ZIP code. */
			sprintf( 'zip' === $market['basis'] ? __( 'Market (all homes in %s)', 'dos-fsbo-core' ) : __( 'Market (homes like theirs in %s)', 'dos-fsbo-core' ), $market['zip'] ),
		);
		if ( isset( $market['total'] ) ) {
			$lines[] = __( 'For sale:', 'dos-fsbo-core' ) . ' ' . $market['total'] . ( isset( $market['monthAgo'] ) ? ' (' . $market['monthAgo'] . ' a month ago)' : '' );
		}
		if ( isset( $market['medianPrice'] ) ) {
			$lines[] = __( 'Median asking:', 'dos-fsbo-core' ) . ' ' . $money( $market['medianPrice'] ) . ( ! empty( $market['price'] ) ? ' (theirs ' . $money( $market['price'] ) . ')' : '' );
		}
		if ( isset( $market['medianDays'] ) ) {
			$lines[] = __( 'Median days listed:', 'dos-fsbo-core' ) . ' ' . $market['medianDays'] . ' (theirs ' . $market['daysLive'] . ')';
		}
		if ( isset( $market['cutsThisWeek'] ) ) {
			$lines[] = __( 'Price cuts this week:', 'dos-fsbo-core' ) . ' ' . $market['cutsThisWeek'];
		}
		if ( isset( $market['sold'] ) ) {
			$sold    = $market['sold'];
			$lines[] = __( 'Sold in last 30 days:', 'dos-fsbo-core' ) . ' ' . $sold['count']
				. ( 'zip' === $sold['basis'] && 'zip' !== $market['basis'] ? ' (all homes in the ZIP)' : '' )
				. ( isset( $sold['medianPrice'] ) ? ', median ' . $money( $sold['medianPrice'] ) : '' )
				. ( isset( $sold['medianDays'] ) ? ', ' . $sold['medianDays'] . ' days on market' : '' );
		}
		return $lines;
	}

	/** The same, for a request with no listing: who asked, how to reach them and where the home is, if they said. */
	public static function seller_payload( array $entry ) {
		$user = get_userdata( (int) $entry['user_id'] );
		// Requests stored before 0.42.1 have no street or unit.
		$street = (string) ( $entry['street'] ?? '' );
		return array(
			'seller_name'    => $user ? html_entity_decode( $user->display_name, ENT_QUOTES ) : '',
			'seller_email'   => $user ? $user->user_email : '',
			'phone'          => $entry['phone'],
			'best_time'      => $entry['best_time'],
			'note'           => $entry['note'],
			'address'        => '' !== $street ? Repository::format_address( $street, $entry['unit'] ?? '', $entry['city'], $entry['state'], $entry['zip'] ) : '',
			'listing_status' => 'none',
			'trigger'        => $entry['trigger'],
			'city'           => $entry['city'],
			'state'          => $entry['state'],
			'zip'            => $entry['zip'],
			'request_id'     => $entry['id'],
			'site_url'       => home_url( '/' ),
		);
	}

	private static function header_name( $name ) {
		return trim( preg_replace( '/[\r\n"<>,]+/', ' ', (string) $name ) );
	}

	/** The email's "How they asked" wording for a trigger. */
	private static function trigger_label( $trigger ) {
		$labels = array(
			'link'        => __( 'Asked from the dashboard', 'dos-fsbo-core' ),
			'card_30_day' => __( '30-day prompt', 'dos-fsbo-core' ),
			'market_new'  => __( 'New home like theirs on the market', 'dos-fsbo-core' ),
			'market_gone' => __( 'Home like theirs came off the market', 'dos-fsbo-core' ),
		);
		if ( preg_match( '/^email_(\d+)_day$/D', $trigger, $m ) ) {
			/* translators: %d: the day the email went out on. */
			return sprintf( __( '%d-day email', 'dos-fsbo-core' ), $m[1] );
		}
		return isset( $labels[ $trigger ] ) ? $labels[ $trigger ] : $labels['link'];
	}

	/** "Status: Live, 40 days live", or what a listing that isn't live is instead. */
	private static function status_line( $post, array $payload ) {
		if ( in_array( $payload['listing_status'], Data_Model::live_statuses(), true ) ) {
			return self::live_since( $post )
				/* translators: 1: status, 2: number of days. */
				? sprintf( __( 'Status: %1$s, %2$d days live', 'dos-fsbo-core' ), $payload['status'], $payload['days_live'] )
				/* translators: %s: status. */
				: sprintf( __( 'Status: %s', 'dos-fsbo-core' ), $payload['status'] );
		}
		return in_array( $payload['listing_status'], array( 'draft', 'pending', Data_Model::ST_AWAITING ), true )
			/* translators: %s: status. */
			? sprintf( __( 'Status: %s (not live yet)', 'dos-fsbo-core' ), $payload['status'] )
			/* translators: %s: status. */
			: sprintf( __( 'Status: %s (not live)', 'dos-fsbo-core' ), $payload['status'] );
	}

	/** Who asked, how to reach them and how they asked: the top of both emails. */
	private static function contact_lines( array $payload ) {
		$lines = array(
			__( 'A seller asked to talk to a listing agent.', 'dos-fsbo-core' ),
			'',
			__( 'Seller:', 'dos-fsbo-core' ) . ' ' . $payload['seller_name'],
			__( 'Email:', 'dos-fsbo-core' ) . ' ' . $payload['seller_email'],
			__( 'Phone:', 'dos-fsbo-core' ) . ' ' . $payload['phone'],
			__( 'Best time:', 'dos-fsbo-core' ) . ' ' . $payload['best_time'],
		);
		if ( '' !== $payload['note'] ) {
			$lines[] = __( 'Note:', 'dos-fsbo-core' ) . ' ' . $payload['note'];
		}
		$lines[] = __( 'How they asked:', 'dos-fsbo-core' ) . ' ' . self::trigger_label( $payload['trigger'] );
		return $lines;
	}

	/** Adds the consent line, sets Reply-To to the seller and sends. */
	private static function deliver( array $entry, array $payload, $subject, array $lines ) {
		$lines[] = '';
		/* translators: %s: request ID. */
		$lines[] = sprintf( __( 'The seller ticked the box to share these details with a licensed agent. Request ID: %s', 'dos-fsbo-core' ), $payload['request_id'] );

		$headers = array();
		if ( is_email( $payload['seller_email'] ) ) {
			$name      = self::header_name( $payload['seller_name'] );
			$headers[] = 'Reply-To: ' . ( '' !== $name ? $name . ' <' . $payload['seller_email'] . '>' : $payload['seller_email'] );
		}
		return Mailer::send( $entry['to'], /* translators: %s: address or area. */ sprintf( __( 'Listing agent request: %s', 'dos-fsbo-core' ), $subject ), $lines, $headers );
	}

	private static function send_seller_email( array $entry, array $payload ) {
		$lines   = self::contact_lines( $payload );
		$lines[] = '';
		$lines[] = __( 'Status: No active listing', 'dos-fsbo-core' );
		if ( '' !== $payload['address'] ) {
			$lines[] = __( 'Address:', 'dos-fsbo-core' ) . ' ' . $payload['address'];
		} else {
			foreach ( array( 'city' => __( 'City:', 'dos-fsbo-core' ), 'state' => __( 'State:', 'dos-fsbo-core' ), 'zip' => __( 'ZIP code:', 'dos-fsbo-core' ) ) as $key => $label ) {
				if ( '' !== $payload[ $key ] ) {
					$lines[] = $label . ' ' . $payload[ $key ];
				}
			}
		}
		// The address, else the typed city, else the site's market.
		if ( '' !== $payload['address'] ) {
			$subject = $payload['address'];
		} elseif ( '' !== $payload['city'] ) {
			$subject = implode( ', ', array_filter( array( $payload['city'], $payload['state'] ), 'strlen' ) );
		} else {
			$area    = Fields::service_area();
			$subject = '' !== $area['name'] ? $area['name'] : ( '' !== $payload['state'] ? $payload['state'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}
		return self::deliver( $entry, $payload, $subject, $lines );
	}

	private static function send_email( $post, array $entry, array $payload ) {
		$lines = self::contact_lines( $payload );
		$lines[] = '';
		if ( '' !== $payload['address'] ) {
			$lines[] = __( 'Address:', 'dos-fsbo-core' ) . ' ' . $payload['address'];
		}
		if ( $payload['price'] > 0 ) {
			$lines[] = __( 'Asking price:', 'dos-fsbo-core' ) . ' $' . number_format_i18n( $payload['price'] );
		}
		if ( $payload['listing_url'] ) {
			$lines[] = __( 'Listing:', 'dos-fsbo-core' ) . ' ' . $payload['listing_url'];
		}
		$lines = array_merge(
			$lines,
			array(
				self::status_line( $post, $payload ),
				/* translators: 1: total views, 2: views in the last 7 days. */
				sprintf( __( 'Views: %1$d (%2$d in the last 7 days)', 'dos-fsbo-core' ), $payload['views'], $payload['views_7d'] ),
				__( 'Buyer message threads:', 'dos-fsbo-core' ) . ' ' . $payload['threads'],
				__( 'Showings logged:', 'dos-fsbo-core' ) . ' ' . $payload['showings'] . ' (' . Activity::groups_text( $payload['groups'] ) . ')',
				__( 'Offers logged:', 'dos-fsbo-core' ) . ' ' . count( $payload['offers'] ),
			)
		);
		foreach ( $payload['offers'] as $offer ) {
			$lines[] = '  ' . $offer['date'] . '  $' . number_format_i18n( $offer['price'] ) . '  ' . $offer['financing'] . '  ' . $offer['status'];
		}
		if ( ! empty( $payload['market'] ) ) {
			$lines = array_merge( $lines, self::market_lines( $payload['market'] ) );
		}
		$subject = $payload['address'];
		if ( '' === $subject ) {
			$title   = isset( $post->post_title ) ? htmlspecialchars_decode( $post->post_title, ENT_QUOTES ) : '';
			/* translators: %d: listing ID. */
			$subject = '' !== $title ? $title : sprintf( __( 'listing #%d', 'dos-fsbo-core' ), $post->ID );
		}
		return self::deliver( $entry, $payload, $subject, $lines );
	}

	private static function send_webhook( array $entry, array $payload ) {
		$url = self::webhook();
		if ( '' === $url ) {
			return false;
		}
		$body     = wp_json_encode(
			array(
				'event'   => 'fsbo.agent_request',
				'version' => 1,
				'sent_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'request' => $payload,
			)
		);
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'headers' => array(
					'Content-Type'      => 'application/json',
					'X-FSBO-Signature'  => 'sha256=' . hash_hmac( 'sha256', $body, self::signing_key() ),
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300;
	}

	/** One more try at whichever part failed, 15 minutes after the request. */
	public static function retry( $listing_id, $request_id ) {
		$post = get_post( (int) $listing_id );
		if ( ! $post || Data_Model::POST_TYPE !== $post->post_type ) {
			return;
		}
		$list = self::requests( $post->ID );
		foreach ( $list as $i => $entry ) {
			if ( $entry['id'] !== $request_id ) {
				continue;
			}
			$payload = self::payload( $post, $entry );
			if ( empty( $entry['email_ok'] ) ) {
				$list[ $i ]['email_ok'] = self::send_email( $post, $entry, $payload );
			}
			if ( ! empty( $entry['webhook'] ) && empty( $entry['webhook_ok'] ) ) {
				$list[ $i ]['webhook_ok'] = self::send_webhook( $entry, $payload );
			}
			$list[ $i ]['attempts'] = (int) $entry['attempts'] + 1;
			self::save_requests( $post->ID, $list );
			return;
		}
	}

	/** retry() for a request with no listing. */
	public static function retry_seller( $user_id, $request_id ) {
		$list = self::seller_requests( $user_id );
		foreach ( $list as $i => $entry ) {
			if ( $entry['id'] !== $request_id ) {
				continue;
			}
			$payload = self::seller_payload( $entry );
			if ( empty( $entry['email_ok'] ) ) {
				$list[ $i ]['email_ok'] = self::send_seller_email( $entry, $payload );
			}
			if ( ! empty( $entry['webhook'] ) && empty( $entry['webhook_ok'] ) ) {
				$list[ $i ]['webhook_ok'] = self::send_webhook( $entry, $payload );
			}
			$list[ $i ]['attempts'] = (int) $entry['attempts'] + 1;
			self::save_seller_requests( $user_id, $list );
			if ( empty( $list[ $i ]['email_ok'] ) ) {
				// The request ID only: it is on the Review page.
				error_log( 'FSBO: agent request email failed after retry (' . $request_id . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return;
		}
	}
}
