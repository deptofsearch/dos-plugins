<?php
/**
 * Builds and checks the dos.lead/1 envelope.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

final class Envelope {

	const SCHEMA    = 'dos.lead/1';
	const MAX_BYTES = 65536;

	/** The full table from the architecture plan, so later phases need no release here. */
	const TYPES = array(
		'seller.agent_request',
		'seller.account_created',
		'seller.listing_live',
		'buyer.account_created',
		'buyer.message_sent',
		'alerts.subscribed',
		'visitor.account_created',
		'visitor.saved_open_house',
		'visitor.journey_stage',
		'valuation.requested',
		'contact.message',
		'person.unsubscribed',
		'person.erased',
	);

	/**
	 * @param string $type One of TYPES.
	 * @param array  $data event_id (optional), person, consent, intent, context.
	 * @return array|\WP_Error array( 'event_id' => string, 'body' => string ).
	 */
	public static function build( $type, array $data ) {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new \WP_Error( 'dos_leads_type', __( 'Unknown lead type.', 'dos-leads' ) );
		}

		$person = isset( $data['person'] ) && is_array( $data['person'] ) ? $data['person'] : array();
		$email  = strtolower( trim( self::text( $person, 'email' ) ) );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'dos_leads_email', __( 'A lead needs a valid email address.', 'dos-leads' ) );
		}

		$event_id = strtolower( self::text( $data, 'event_id' ) );
		if ( '' === $event_id ) {
			$event_id = wp_generate_uuid4();
		} elseif ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $event_id ) ) {
			return new \WP_Error( 'dos_leads_event_id', __( 'The event ID must be a UUID.', 'dos-leads' ) );
		}

		$consent  = isset( $data['consent'] ) && is_array( $data['consent'] ) ? $data['consent'] : array();
		$page     = self::page();
		$now      = gmdate( 'Y-m-d\TH:i:s\Z' );
		$envelope = array(
			'schema'      => self::SCHEMA,
			'event_id'    => $event_id,
			'type'        => $type,
			'occurred_at' => $now,
			// Empty when the constant isn't set yet; the sender fills it in before the first send.
			'site'        => array( 'key' => Config::site() ),
			'person'      => array(
				'email' => $email,
				'name'  => sanitize_text_field( self::text( $person, 'name' ) ),
				'phone' => sanitize_text_field( self::text( $person, 'phone' ) ),
			),
			'consent'     => array(
				'share_with_agent' => ! empty( $consent['share_with_agent'] ),
				'contact_by_phone' => ! empty( $consent['contact_by_phone'] ),
				'contact_by_text'  => ! empty( $consent['contact_by_text'] ),
				'marketing_email'  => ! empty( $consent['marketing_email'] ),
				'text'             => self::text( $consent, 'text' ),
				'text_version'     => self::text( $consent, 'text_version' ),
				'agreed_at'        => $now,
				'form_url'         => $page['page_url'],
				'ip_hash'          => self::ip_hash(),
			),
			'intent'      => sanitize_text_field( self::text( $data, 'intent' ) ),
			'context'     => (object) ( isset( $data['context'] ) && is_array( $data['context'] ) ? $data['context'] : array() ),
			'attribution' => $page,
		);

		$body = self::encode( $envelope );
		if ( false === $body ) {
			return new \WP_Error( 'dos_leads_encode', __( 'The lead could not be encoded.', 'dos-leads' ) );
		}
		// Room is kept for a site key still to be filled in.
		if ( strlen( $body ) + ( '' === Config::site() ? 63 : 0 ) > self::MAX_BYTES ) {
			return new \WP_Error( 'dos_leads_too_big', __( 'The lead is larger than 64 KB.', 'dos-leads' ) );
		}
		return array(
			'event_id' => $event_id,
			'body'     => $body,
		);
	}

	/** Pure ASCII (non-ASCII is \u-escaped), so any table charset stores the same bytes. */
	public static function encode( $envelope ) {
		return wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES );
	}

	private static function text( array $from, $key ) {
		return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? (string) $from[ $key ] : '';
	}

	/**
	 * What the request itself carries, with no cookie. A REST or AJAX call is made from the page the person
	 * is on, so that page is its referrer.
	 */
	private static function page() {
		$referrer = self::clean_url( isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) {
			return array(
				'page_url' => $referrer,
				'referrer' => '',
			);
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$home = wp_parse_url( home_url( '/' ) );
		$page = '' !== $uri && isset( $home['scheme'], $home['host'] ) ? $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . '/' . ltrim( $uri, '/' ) : '';
		return array(
			'page_url' => self::clean_url( $page ),
			'referrer' => $referrer,
		);
	}

	/** Scheme, host and path only: query strings can carry private links, tokens or addresses. */
	private static function clean_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
			return '';
		}
		$clean = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '' );
		return esc_url_raw( $clean );
	}

	/** A salted hash, so the address itself is never stored or sent. */
	private static function ip_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' === $ip ? '' : hash_hmac( 'sha256', $ip, 'dos-leads-ip|' . wp_salt( 'auth' ) );
	}
}
