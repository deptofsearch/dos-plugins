<?php
/**
 * "Talk to a listing agent": when the dashboard offers it, and how a seller's request is recorded and delivered.
 *
 * Delivery is an email to the address in Settings, plus an optional JSON webhook, plus the lead queue when
 * DoS Leads is active. This is the one place a seller's details leave the site, and only after the seller ticks the consent box.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Agent_Requests {

	const DEFAULT_NUDGE_DAYS = 30;
	const LIMIT_DAYS         = 30;
	const REQUESTS_META      = '_fsbo_agent_requests';
	const SNOOZE_META        = '_fsbo_agent_snooze_until';
	const DISMISS_META       = '_fsbo_agent_dismissed';
	/** The week (Monday, Y-m-d) whose market prompt the seller put away with "Not now". */
	const MARKET_HIDDEN_META = '_fsbo_market_hidden';
	/** A market prompt goes stale after this many days, if no later check replaces it. */
	const MARKET_DAYS        = 8;
	/** What led to a request; anything else is recorded as the first. */
	const TRIGGERS           = array( 'link', 'card_30_day', 'market_new', 'market_gone' );
	const KEEP               = 10;
	const RETRY_HOOK         = 'fsbo_agent_request_retry';
	const BEST_TIMES         = array( 'morning', 'afternoon', 'evening' );

	public static function hooks() {
		add_action( self::RETRY_HOOK, array( __CLASS__, 'retry' ), 10, 2 );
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
		$last = self::last_request_ts( $post->ID );
		$out  = array(
			'card'            => false,
			'can_request'     => false,
			'last_request_ts' => $last,
			'market'          => null,
		);
		if ( ! self::enabled() || (int) $post->post_author !== get_current_user_id() ) {
			return $out;
		}
		$limited = $last && time() - $last < self::LIMIT_DAYS * DAY_IN_SECONDS;
		if ( $limited || Data_Model::ST_SOLD === $post->post_status ) {
			return $out;
		}
		$out['can_request'] = true;
		$out['market']      = self::market_for( $post, $summary );

		$snooze = (int) get_post_meta( $post->ID, self::SNOOZE_META, true );
		$out['card'] = 'publish' === $post->post_status
			&& self::days_live( $post ) >= self::nudge_days()
			&& empty( $summary['open_offer'] )
			&& $snooze < time()
			&& ! get_post_meta( $post->ID, self::DISMISS_META, true );
		return $out;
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
		$last = self::last_request_ts( $post->ID );
		if (
			( $last && time() - $last < self::LIMIT_DAYS * DAY_IN_SECONDS )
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
		$last = self::last_request_ts( $post->ID );
		if ( $last && time() - $last < self::LIMIT_DAYS * DAY_IN_SECONDS ) {
			return new \WP_Error(
				'fsbo_agent_limit',
				/* translators: %s: date of the earlier request. */
				sprintf( __( 'You already asked about this listing on %s.', 'dos-fsbo-core' ), wp_date( get_option( 'date_format', 'F j, Y' ), $last ) ),
				array( 'status' => 429 )
			);
		}

		$input = self::body( $request );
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
		$trigger = isset( $input['trigger'] ) && in_array( $input['trigger'], self::TRIGGERS, true ) ? $input['trigger'] : self::TRIGGERS[0];
		if ( ! Security::hit( 'agent_request:' . get_current_user_id(), 10, DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many requests. Try again tomorrow.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}

		// Checked again right before recording, so two quick clicks can't both get through.
		$again = self::last_request_ts( $post->ID );
		if ( $again && time() - $again < self::LIMIT_DAYS * DAY_IN_SECONDS ) {
			return new \WP_Error( 'fsbo_agent_limit', sprintf( /* translators: %s: date of the earlier request. */ __( 'You already asked about this listing on %s.', 'dos-fsbo-core' ), wp_date( get_option( 'date_format', 'F j, Y' ), $again ) ), array( 'status' => 429 ) );
		}
		$entry = array(
			'id'           => wp_generate_uuid4(),
			'ts'           => time(),
			'user_id'      => get_current_user_id(),
			'phone'        => $phone,
			'best_time'    => $best,
			'note'         => $note,
			'trigger'      => $trigger,
			'consent'      => true,
			'consent_text' => self::consent_text(),
			'to'           => self::recipient(),
			'webhook'      => '' !== self::webhook(),
			'email_ok'     => false,
			'webhook_ok'   => false,
			'attempts'     => 1,
		);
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
	 * Hand the request to DoS Leads, if it is active. The request's own UUID is the event ID, so it can
	 * only ever be one lead. A failure here never stops the email.
	 */
	private static function queue_lead( $post, array $entry, array $payload ) {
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
					// The offers are counted only: no activity notes or message bodies.
					'context'  => array(
						// The listing ID, not its URL: listing slugs are built from the street address.
						'listing_id'  => (int) $post->ID,
						'listing_status' => $payload['listing_status'],
						'trigger'     => $payload['trigger'],
						'city'        => (string) Repository::get_field( $post->ID, 'city' ),
						'state'       => (string) Repository::get_field( $post->ID, 'state' ),
						'price'       => $payload['price'],
						'status'      => $payload['status'],
						'days_live'   => $payload['days_live'],
						'views_7d'    => $payload['views_7d'],
						'showings'    => $payload['showings'],
						'offers'      => count( $payload['offers'] ),
						'best_time'   => $entry['best_time'],
						'note'        => $entry['note'],
						'request_id'  => $entry['id'],
					),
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
		return array(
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

	private static function send_email( $post, array $entry, array $payload ) {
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
		$lines[] = '';
		/* translators: %s: request ID. */
		$lines[] = sprintf( __( 'The seller ticked the box to share these details with a licensed agent. Request ID: %s', 'dos-fsbo-core' ), $payload['request_id'] );

		$headers = array();
		if ( is_email( $payload['seller_email'] ) ) {
			$name      = self::header_name( $payload['seller_name'] );
			$headers[] = 'Reply-To: ' . ( '' !== $name ? $name . ' <' . $payload['seller_email'] . '>' : $payload['seller_email'] );
		}
		$subject = $payload['address'];
		if ( '' === $subject ) {
			$title   = isset( $post->post_title ) ? htmlspecialchars_decode( $post->post_title, ENT_QUOTES ) : '';
			/* translators: %d: listing ID. */
			$subject = '' !== $title ? $title : sprintf( __( 'listing #%d', 'dos-fsbo-core' ), $post->ID );
		}
		return Mailer::send( $entry['to'], /* translators: %s: address. */ sprintf( __( 'Listing agent request: %s', 'dos-fsbo-core' ), $subject ), $lines, $headers );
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
}
