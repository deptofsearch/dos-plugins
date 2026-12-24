<?php
/**
 * Every email the plugin sends. One place, so the sending service can be swapped later: return a
 * bool from the dos_accounts_send filter to take over delivery.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	/** Plain text. The site name and address are the signature. */
	public static function send( $to, $subject, array $lines ) {
		$text = implode( "\n", $lines ) . "\n\n-- \n" . Settings::site_name() . "\n" . home_url( '/' ) . "\n";
		return self::deliver( $to, $subject, '', $text, array() );
	}

	/** HTML (already escaped) with a plain-text alternative. */
	public static function send_html( $to, $subject, $html, $text, array $headers = array() ) {
		return self::deliver( $to, $subject, $html, $text, $headers );
	}

	private static function deliver( $to, $subject, $html, $text, array $headers ) {
		if ( ! is_email( $to ) ) {
			return false;
		}
		$subject = trim( preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( $subject ) ) );
		$taken   = apply_filters( 'dos_accounts_send', null, compact( 'to', 'subject', 'html', 'text', 'headers' ) );
		if ( null !== $taken ) {
			return (bool) $taken;
		}
		$reply = (string) Settings::get( 'reply_to' );
		if ( '' !== $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		$setup = static function ( $mailer ) use ( $html, $text ) {
			if ( '' !== $html ) {
				$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			}
			$smtp = Settings::smtp();
			if ( $smtp ) {
				$mailer->isSMTP();
				// phpcs:disable WordPress.NamingConventions.ValidVariableName
				$mailer->Host       = $smtp['host'];
				$mailer->Port       = $smtp['port'];
				$mailer->SMTPSecure = $smtp['secure'];
				$mailer->SMTPAuth   = '' !== $smtp['user'];
				$mailer->Username   = $smtp['user'];
				$mailer->Password   = $smtp['pass'];
				$mailer->Timeout    = 15;
				// phpcs:enable
			}
		};
		$type  = static function () use ( $html ) {
			return '' !== $html ? 'text/html' : 'text/plain';
		};
		add_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ), 99 );
		add_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ), 99 );
		add_filter( 'wp_mail_content_type', $type, 99 );
		add_action( 'phpmailer_init', $setup, 99 );
		$sent = wp_mail( $to, $subject, '' !== $html ? $html : $text, $headers );
		remove_action( 'phpmailer_init', $setup, 99 );
		remove_filter( 'wp_mail_content_type', $type, 99 );
		remove_filter( 'wp_mail_from', array( __CLASS__, 'from_email' ), 99 );
		remove_filter( 'wp_mail_from_name', array( __CLASS__, 'from_name' ), 99 );
		// wp_mail reuses one PHPMailer and clears neither of these.
		global $phpmailer;
		if ( is_object( $phpmailer ) ) {
			$phpmailer->AltBody = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			if ( Settings::smtp() && method_exists( $phpmailer, 'isMail' ) ) {
				$phpmailer->isMail();
			}
		}
		return (bool) $sent;
	}

	public static function from_email( $email ) {
		$own = (string) Settings::get( 'from_email' );
		return '' !== $own ? $own : $email;
	}

	public static function from_name() {
		return Settings::site_name();
	}
}
