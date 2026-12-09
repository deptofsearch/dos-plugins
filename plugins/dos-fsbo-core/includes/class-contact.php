<?php
/**
 * Public contact form: [fsbo_contact].
 *
 * The form posts back to the same page with a nonce, so errors can show next to the fields with
 * the typed values kept. Every message is emailed to the configured address and also kept in a
 * small capped log (Listings -> Contact messages), so nothing is lost when mail fails.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Contact {

	const LOG_OPTION = 'fsbo_contact_log';
	const LOG_KEEP   = 200;
	const LOG_SHOWN  = 50;
	const MIN_LEN    = 20;
	const MAX_LEN    = 5000;
	const HOUR_LIMIT = 3;
	const DAY_LIMIT  = 10;
	const PAGE_SLUG  = 'fsbo-contact-messages';

	/*
	 * Field names carry the fsbo_ prefix on purpose: a bare "name" in a POST body is a WordPress query
	 * variable and turns the page into a 404.
	 */

	/** Result of this request's POST, shared by every copy of the shortcode on the page. */
	private static $result = null;

	public static function hooks() {
		add_shortcode( 'fsbo_contact', array( __CLASS__, 'render' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
	}

	/** Topic key => label. */
	public static function topics() {
		return array(
			'general'  => __( 'General question', 'dos-fsbo-core' ),
			'listing'  => __( 'A listing on the site', 'dos-fsbo-core' ),
			'selling'  => __( 'Selling my home', 'dos-fsbo-core' ),
			'problem'  => __( 'Report a problem', 'dos-fsbo-core' ),
			'press'    => __( 'Press or partnership', 'dos-fsbo-core' ),
		);
	}

	/** Where messages go: the setting, else the site admin email. */
	public static function recipient() {
		$to = sanitize_email( (string) get_option( 'fsbo_contact_email', '' ) );
		return is_email( $to ) ? $to : (string) get_option( 'admin_email' );
	}

	/* ---------- Form ---------- */

	public static function render() {
		wp_enqueue_style( 'fsbo-listings' );
		wp_enqueue_script( 'fsbo-listings' );

		if ( null === self::$result ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$posting       = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['fsbo_contact_send'] );
			self::$result = $posting ? self::process() : array( 'status' => 'none' );
		}
		$result = self::$result;

		if ( 'sent' === $result['status'] ) {
			return '<div class="fsbo-contact"><p class="fsbo-notice fsbo-notice-ok" role="status">' . esc_html__( "Thanks, your message was sent. I'll reply by email, usually within two business days.", 'dos-fsbo-core' ) . '</p></div>';
		}

		$values = isset( $result['values'] ) ? $result['values'] : array(
			'name'    => '',
			'email'   => '',
			'topic'   => 'general',
			'message' => '',
		);
		$errors = isset( $result['errors'] ) ? $result['errors'] : array();
		$err    = static function ( $key ) use ( $errors ) {
			return isset( $errors[ $key ] ) ? '<p class="fsbo-notice fsbo-notice-error" role="alert">' . esc_html( $errors[ $key ] ) . '</p>' : '';
		};

		$html  = '<div class="fsbo-contact">';
		$html .= $err( 'form' );
		$html .= '<form class="fsbo-form" method="post" action="">';
		$html .= '<input type="hidden" name="fsbo_contact_send" value="1">' . wp_nonce_field( 'fsbo_contact', '_fsbo_contact_nonce', true, false ) . Security::honeypot_field();
		$html .= '<p><label for="fsbo-contact-name">' . esc_html__( 'Your name', 'dos-fsbo-core' ) . '</label><input id="fsbo-contact-name" type="text" name="fsbo_name" autocomplete="name" maxlength="80" value="' . esc_attr( $values['name'] ) . '" required></p>' . $err( 'name' );
		$html .= '<p><label for="fsbo-contact-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-contact-email" type="email" name="fsbo_email" autocomplete="email" maxlength="120" value="' . esc_attr( $values['email'] ) . '" required></p>' . $err( 'email' );
		$html .= '<p><label for="fsbo-contact-topic">' . esc_html__( 'Topic', 'dos-fsbo-core' ) . '</label><select id="fsbo-contact-topic" name="fsbo_topic">';
		foreach ( self::topics() as $key => $label ) {
			$html .= '<option value="' . esc_attr( $key ) . '"' . selected( $values['topic'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select></p>' . $err( 'topic' );
		$html .= '<p><label for="fsbo-contact-message">' . esc_html__( 'Message', 'dos-fsbo-core' ) . '</label><textarea id="fsbo-contact-message" name="fsbo_message" rows="7" minlength="' . (int) self::MIN_LEN . '" maxlength="' . (int) self::MAX_LEN . '" required>' . esc_textarea( $values['message'] ) . '</textarea></p>' . $err( 'message' );
		$html .= '<p class="description">' . esc_html__( "Please don't send passwords, bank details or Social Security numbers.", 'dos-fsbo-core' ) . '</p>';
		$html .= Security::turnstile_widget() . $err( 'bot' );
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Send message', 'dos-fsbo-core' ) . '</button></p>';
		$html .= '</form></div>';
		return $html;
	}

	/** Validate, throttle, store and email one submission. */
	private static function process() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$nonce = isset( $_POST['_fsbo_contact_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_fsbo_contact_nonce'] ) ) : '';
		$raw   = array(
			'name'    => isset( $_POST['fsbo_name'] ) && is_scalar( $_POST['fsbo_name'] ) ? (string) wp_unslash( $_POST['fsbo_name'] ) : '',
			'email'   => isset( $_POST['fsbo_email'] ) && is_scalar( $_POST['fsbo_email'] ) ? (string) wp_unslash( $_POST['fsbo_email'] ) : '',
			'topic'   => isset( $_POST['fsbo_topic'] ) && is_scalar( $_POST['fsbo_topic'] ) ? (string) wp_unslash( $_POST['fsbo_topic'] ) : '',
			'message' => isset( $_POST['fsbo_message'] ) && is_scalar( $_POST['fsbo_message'] ) ? (string) wp_unslash( $_POST['fsbo_message'] ) : '',
		);
		$honeypot = isset( $_POST[ Security::HONEYPOT ] ) ? wp_unslash( $_POST[ Security::HONEYPOT ] ) : '';
		$token    = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$topics = self::topics();
		$values = array(
			// sanitize_text_field folds line breaks into spaces, so a name can never carry a header line.
			'name'    => mb_substr( sanitize_text_field( $raw['name'] ), 0, 80 ),
			'email'   => sanitize_email( $raw['email'] ),
			'topic'   => isset( $topics[ $raw['topic'] ] ) ? $raw['topic'] : 'general',
			'message' => sanitize_textarea_field( $raw['message'] ),
		);

		if ( ! wp_verify_nonce( $nonce, 'fsbo_contact' ) ) {
			return array(
				'status' => 'error',
				'values' => $values,
				'errors' => array( 'form' => __( 'This page expired. Reload it and try again.', 'dos-fsbo-core' ) ),
			);
		}
		// Bots get the same thanks as everyone else and nothing is stored or sent.
		if ( Security::honeypot_tripped( $honeypot ) ) {
			return array( 'status' => 'sent' );
		}

		$errors = array();
		if ( '' === $values['name'] ) {
			$errors['name'] = __( 'Enter your name.', 'dos-fsbo-core' );
		}
		// A line break in the address is an attempt to add mail headers: refuse it outright.
		if ( preg_match( '/[\r\n]/', $raw['email'] ) || ! is_email( $values['email'] ) ) {
			$errors['email'] = __( 'Enter a valid email address.', 'dos-fsbo-core' );
		}
		$length = mb_strlen( $values['message'] );
		if ( $length < self::MIN_LEN ) {
			/* translators: %d: minimum number of characters. */
			$errors['message'] = sprintf( __( 'Please write at least %d characters so we know how to help.', 'dos-fsbo-core' ), self::MIN_LEN );
		} elseif ( $length > self::MAX_LEN ) {
			/* translators: %d: maximum number of characters. */
			$errors['message'] = sprintf( __( 'Please keep your message under %d characters.', 'dos-fsbo-core' ), self::MAX_LEN );
		}
		if ( $errors ) {
			return array(
				'status' => 'error',
				'values' => $values,
				'errors' => $errors,
			);
		}

		if ( ! Security::turnstile_ok( $token ) ) {
			return array(
				'status' => 'error',
				'values' => $values,
				'errors' => array( 'bot' => __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ) ),
			);
		}

		$ip   = Security::ip_hash();
		$hour = 'contact_h:' . $ip;
		$day  = 'contact_d:' . $ip;
		if ( Security::over( $hour, self::HOUR_LIMIT ) || Security::over( $day, self::DAY_LIMIT ) ) {
			return array(
				'status' => 'error',
				'values' => $values,
				'errors' => array( 'form' => __( 'Too many messages from your connection. Please wait a while and try again.', 'dos-fsbo-core' ) ),
			);
		}
		Security::hit( $hour, self::HOUR_LIMIT, HOUR_IN_SECONDS );
		Security::hit( $day, self::DAY_LIMIT, DAY_IN_SECONDS );

		$sent = self::deliver( $values );
		self::log( $values, $sent );
		return array( 'status' => 'sent' );
	}

	/** One plain-text email to the configured address, replies going to the visitor. */
	private static function deliver( array $values ) {
		$topics = self::topics();
		$page   = get_queried_object_id() ? get_permalink( get_queried_object_id() ) : '';
		$lines  = array(
			'Name: ' . $values['name'],
			'Email: ' . $values['email'],
			'Topic: ' . $topics[ $values['topic'] ],
			'Page: ' . ( $page ? $page : home_url( '/' ) ),
			'Date: ' . wp_date( 'Y-m-d H:i T' ),
			'',
			$values['message'],
		);
		return Mailer::send(
			self::recipient(),
			sprintf( 'Contact form: %s from %s', $topics[ $values['topic'] ], $values['name'] ),
			$lines,
			array( 'Reply-To: ' . $values['email'] )
		);
	}

	/* ---------- Log ---------- */

	/** @return array[] Newest first. */
	public static function entries() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	private static function log( array $values, $sent ) {
		$log = self::entries();
		array_unshift(
			$log,
			array(
				'time'      => time(),
				'name'      => $values['name'],
				'email'     => $values['email'],
				'topic'     => $values['topic'],
				'message'   => $values['message'],
				'mail_sent' => (bool) $sent,
			)
		);
		// Not autoloaded: it can hold a few hundred messages.
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_KEEP ), false );
	}

	/* ---------- Admin screen ---------- */

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Data_Model::POST_TYPE,
			__( 'Contact messages', 'dos-fsbo-core' ),
			__( 'Contact messages', 'dos-fsbo-core' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_admin' )
		);
	}

	public static function render_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$topics  = self::topics();
		$entries = array_slice( self::entries(), 0, self::LOG_SHOWN );
		echo '<div class="wrap"><h1>' . esc_html__( 'Contact messages', 'dos-fsbo-core' ) . '</h1>';
		/* translators: 1: number of messages shown. 2: address that receives them. */
		echo '<p>' . esc_html( sprintf( __( 'The last %1$d messages from the contact form. Each one was also emailed to %2$s.', 'dos-fsbo-core' ), self::LOG_SHOWN, self::recipient() ) ) . '</p>';
		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'No messages yet.', 'dos-fsbo-core' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Received', 'dos-fsbo-core' ), __( 'From', 'dos-fsbo-core' ), __( 'Topic', 'dos-fsbo-core' ), __( 'Message', 'dos-fsbo-core' ), __( 'Email sent', 'dos-fsbo-core' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			$topic = isset( $entry['topic'], $topics[ $entry['topic'] ] ) ? $topics[ $entry['topic'] ] : '';
			echo '<tr>';
			echo '<td>' . esc_html( wp_date( 'Y-m-d H:i', (int) $entry['time'] ) ) . '</td>';
			echo '<td>' . esc_html( (string) $entry['name'] ) . '<br>' . esc_html( (string) $entry['email'] ) . '</td>';
			echo '<td>' . esc_html( $topic ) . '</td>';
			echo '<td style="white-space:pre-wrap">' . esc_html( (string) $entry['message'] ) . '</td>';
			echo '<td>' . ( ! empty( $entry['mail_sent'] ) ? esc_html__( 'Yes', 'dos-fsbo-core' ) : esc_html__( 'No', 'dos-fsbo-core' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}
}
