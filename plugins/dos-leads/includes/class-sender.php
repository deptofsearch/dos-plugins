<?php
/**
 * Signs a queued lead, posts it to the intake and acts on the reply.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

final class Sender {

	const TIMEOUT = 20;
	/** One cron run stops taking new rows after this long. */
	const RUN_SECONDS = 60;

	/** @var array Event IDs queued in this request, to send once the page is answered. */
	private static $later = array();

	/** The X-DoS-Signature header value. */
	public static function sign( $body, $time, $key ) {
		return 't=' . (int) $time . ',v1=' . hash_hmac( 'sha256', (int) $time . '.' . $body, $key );
	}

	public static function later( $event_id ) {
		if ( ! self::$later ) {
			add_action( 'shutdown', array( __CLASS__, 'send_later' ), 100 );
		}
		self::$later[ $event_id ] = $event_id;
	}

	/**
	 * Send what this request queued, but only if the response can be handed back first. Otherwise the
	 * 5-minute job sends it, so the visitor never waits.
	 */
	public static function send_later() {
		$ids         = self::$later;
		self::$later = array();
		if ( ! $ids || ! Config::ready() ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			return;
		}
		foreach ( $ids as $event_id ) {
			self::send( Outbox::id_for( $event_id ) );
		}
	}

	public static function send_due( $limit = 20 ) {
		if ( ! Config::ready() ) {
			return;
		}
		$start = time();
		foreach ( Outbox::due( $limit ) as $id ) {
			if ( time() - $start >= self::RUN_SECONDS ) {
				break;
			}
			self::send( $id );
		}
	}

	/** Claim one row and, only if the claim is ours, post it. */
	public static function send( $id ) {
		if ( ! $id || ! Config::ready() ) {
			return;
		}
		$row = Outbox::claim( $id );
		if ( ! $row ) {
			return;
		}
		$body = self::body( $row );
		if ( null === $body ) {
			return;
		}
		$response = wp_safe_remote_post(
			Config::url(),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'    => 'application/json',
					'X-DoS-Signature' => self::sign( $body, time(), Config::key() ),
				),
				'body'        => $body,
			)
		);
		self::handle( $row, $response );
	}

	/**
	 * The bytes to send. They are fixed at queue time; the one exception is a lead queued before
	 * DOS_LEADS_SITE was set, which gets its site key here and keeps it.
	 *
	 * @return string|null
	 */
	private static function body( $row ) {
		$envelope = json_decode( (string) $row->body );
		if ( ! isset( $envelope->site->key ) || '' !== $envelope->site->key ) {
			return (string) $row->body;
		}
		$envelope->site->key = Config::site();
		$body                = Envelope::encode( $envelope );
		return false !== $body && Outbox::set_body( $row, $body ) ? $body : null;
	}

	private static function handle( $row, $response ) {
		if ( is_wp_error( $response ) ) {
			Outbox::mark_retry( $row, 0, $response->get_error_message() );
			return;
		}
		$code  = (int) wp_remote_retrieve_response_code( $response );
		$reply = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$why   = is_array( $reply ) && isset( $reply['reason'] ) && is_string( $reply['reason'] ) ? $reply['reason'] : '';

		// Only the intake's own "ok" counts as stored; any other 200 is tried again.
		if ( 200 === $code && is_array( $reply ) && isset( $reply['ok'] ) && true === $reply['ok'] ) {
			Outbox::mark_sent( $row, $code );
		} elseif ( 400 === $code || 413 === $code ) {
			Outbox::mark_failed( $row, $code, $why );
		} else {
			Outbox::mark_retry( $row, $code, $why );
		}
	}
}
