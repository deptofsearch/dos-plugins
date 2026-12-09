<?php
/**
 * Every email the plugin sends. All of it goes through wp_mail; the SMTP
 * provider is configured at hosting time, not here.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	/**
	 * Send a plain-text email from the site name and the configured From address.
	 *
	 * @param string   $to      Recipient.
	 * @param string   $subject Subject (control characters are stripped).
	 * @param string[] $lines   Body lines.
	 * @param string[] $headers Extra headers, e.g. Reply-To (optional).
	 * @return bool
	 */
	public static function send( $to, $subject, array $lines, array $headers = array() ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$subject = trim( preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( $subject ) ) );
		$body    = implode( "\n", $lines ) . "\n\n-- \n" . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . "\n" . home_url( '/' ) . "\n";

		add_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ) );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
		$sent = wp_mail( $to, $subject, $body, $headers );
		remove_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ) );
		remove_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
		return $sent;
	}

	/**
	 * Send an HTML email with a plain-text alternative, through the same From settings as send().
	 *
	 * @param string   $to      Recipient.
	 * @param string   $subject Subject.
	 * @param string   $html    HTML body (already escaped).
	 * @param string   $text    Plain-text body.
	 * @param string[] $headers Extra headers (List-Unsubscribe, ...).
	 * @return bool
	 */
	public static function send_html( $to, $subject, $html, $text, array $headers = array() ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$subject = trim( preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( $subject ) ) );
		$alt     = static function ( $phpmailer ) use ( $text ) {
			$phpmailer->AltBody = $text;
		};
		$type    = static function () {
			return 'text/html';
		};
		add_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ) );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
		add_filter( 'wp_mail_content_type', $type );
		add_action( 'phpmailer_init', $alt );
		$sent = wp_mail( $to, $subject, $html, $headers );
		remove_action( 'phpmailer_init', $alt );
		remove_filter( 'wp_mail_content_type', $type );
		remove_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ) );
		remove_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ) );
		return $sent;
	}

	public static function from_email( $email ) {
		$configured = sanitize_email( (string) get_option( 'fsbo_from_email', '' ) );
		return is_email( $configured ) ? $configured : $email;
	}

	public static function from_name( $name ) {
		return wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	public static function admin_email() {
		return get_option( 'admin_email' );
	}

	/** One line describing a listing for email subjects and bodies. */
	public static function address_line( $post_id ) {
		$street = (string) get_post_meta( $post_id, Fields::meta_key( 'street' ), true );
		$city   = (string) get_post_meta( $post_id, Fields::meta_key( 'city' ), true );
		$line   = trim( $street . ( '' !== $city ? ', ' . $city : '' ) );
		return '' !== $line ? $line : get_the_title( $post_id );
	}

	public static function seller_email( $post ) {
		$user = get_userdata( (int) $post->post_author );
		return $user ? $user->user_email : '';
	}

	public static function seller_submitted( $post ) {
		self::send(
			self::seller_email( $post ),
			sprintf( 'We received your listing: %s', self::address_line( $post->ID ) ),
			array(
				'Thanks for submitting your listing. We review each one before it goes live, usually within a day.',
				'',
				'You can keep editing it from your dashboard: ' . Lifecycle::page_url( 'dashboard' ),
			)
		);
	}

	public static function admin_pending( $post ) {
		self::send(
			self::admin_email(),
			sprintf( 'New listing pending: %s', self::address_line( $post->ID ) ),
			array(
				'A seller submitted a listing for review.',
				'',
				'Review it: ' . Review_Page::url( $post->ID ),
			)
		);
	}

	public static function seller_approved( $post ) {
		if ( Zillow::is_zillow( $post ) ) {
			return;
		}
		self::send(
			self::seller_email( $post ),
			sprintf( 'Your listing is live: %s', self::address_line( $post->ID ) ),
			array(
				'Your listing was approved and is now live:',
				get_permalink( $post ),
				'',
				'Buyers contact you through the site. New messages arrive by email and in your dashboard inbox.',
			)
		);
	}

	public static function seller_rejected( $post, $reason ) {
		self::send(
			self::seller_email( $post ),
			sprintf( 'Your listing needs changes: %s', self::address_line( $post->ID ) ),
			array(
				'We could not approve your listing yet. Reason:',
				'',
				$reason,
				'',
				'Fix this in your dashboard and submit again: ' . Lifecycle::page_url( 'dashboard' ),
			)
		);
	}

	public static function admin_report( $post, array $report ) {
		$reasons = Repository::report_reasons();
		$lines   = array(
			'A visitor reported a listing.',
			'',
			'Listing: ' . get_permalink( $post ),
			'Reason: ' . ( isset( $reasons[ $report['reason'] ] ) ? $reasons[ $report['reason'] ] : $report['reason'] ),
		);
		if ( '' !== $report['details'] ) {
			$lines[] = 'Details: ' . $report['details'];
		}
		if ( '' !== $report['email'] ) {
			$lines[] = 'Their email (for follow-up only): ' . $report['email'];
		}
		$lines[] = '';
		$lines[] = 'Look at it on the Review page: ' . Review_Page::url( $post->ID );
		self::send( self::admin_email(), sprintf( 'Listing reported: %s', self::address_line( $post->ID ) ), $lines );
	}

	public static function admin_live_change( $post, $what ) {
		self::send(
			self::admin_email(),
			sprintf( '%s changed on a live listing: %s', ucfirst( $what ), self::address_line( $post->ID ) ),
			array(
				'A seller changed the ' . $what . ' on a live listing. It stays live; please re-check it.',
				'',
				Review_Page::url( $post->ID ),
			)
		);
	}

	public static function seller_expired( $post ) {
		if ( Zillow::is_zillow( $post ) ) {
			return;
		}
		self::send(
			self::seller_email( $post ),
			sprintf( 'Your listing expired: %s', self::address_line( $post->ID ) ),
			array(
				'Your listing reached the end of its run and is no longer shown on the site.',
				'',
				'If the home is still for sale, renew it from your dashboard: ' . Lifecycle::page_url( 'dashboard' ),
			)
		);
	}

	public static function verification( $user, $url ) {
		self::send(
			$user->user_email,
			'Confirm your email address',
			array(
				'Confirm your email to submit listings:',
				$url,
				'',
				'The link works for 48 hours. If you did not create an account, ignore this email.',
			)
		);
	}
}
