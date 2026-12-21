<?php
/**
 * The admin page (status, pending and failed leads, resend and delete) and the admin notices.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE = 'dos-leads';
	const CAP  = 'manage_options';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_post_dos_leads_resend', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_dos_leads_delete', array( __CLASS__, 'handle_delete' ) );
	}

	public static function menu() {
		add_options_page( __( 'DoS Leads', 'dos-leads' ), __( 'DoS Leads', 'dos-leads' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	/** p***@example.com */
	public static function mask_email( $email ) {
		$at = strrpos( (string) $email, '@' );
		return $at ? mb_substr( $email, 0, 1 ) . '***' . substr( $email, $at ) : '';
	}

	private static function problem_text() {
		$out = array();
		foreach ( Config::status() as $name => $problem ) {
			if ( 'missing' === $problem ) {
				/* translators: %s: constant name. */
				$out[] = sprintf( __( '%s is missing', 'dos-leads' ), $name );
			} elseif ( 'malformed' === $problem ) {
				/* translators: %s: constant name. */
				$out[] = sprintf( __( '%s is malformed', 'dos-leads' ), $name );
			}
		}
		return implode( ', ', $out );
	}

	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$problems = self::problem_text();
		if ( '' !== $problems ) {
			/* translators: %s: list of problems. */
			self::notice( 'error', sprintf( __( 'DoS Leads is queuing leads but not sending them. In wp-config.php: %s.', 'dos-leads' ), $problems ) );
		}
		if ( Schedule::stale() ) {
			self::notice( 'warning', __( 'DoS Leads: cron has not run its 5-minute job for over 15 minutes, so retries are not happening.', 'dos-leads' ) );
		}
		$failed = Outbox::failed_count();
		if ( $failed ) {
			/* translators: %d: number of leads. */
			self::notice( 'error', sprintf( _n( 'DoS Leads: %d lead could not be sent.', 'DoS Leads: %d leads could not be sent.', $failed, 'dos-leads' ), $failed ), self::url() );
		}
	}

	private static function notice( $kind, $text, $link = '' ) {
		echo '<div class="notice notice-' . esc_attr( $kind ) . '"><p>' . esc_html( $text );
		if ( '' !== $link ) {
			echo ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Review', 'dos-leads' ) . '</a>';
		}
		echo '</p></div>';
	}

	public static function handle_resend() {
		$id = self::checked_id();
		Outbox::resend( $id );
		self::back();
	}

	public static function handle_delete() {
		$id = self::checked_id();
		Outbox::delete( $id );
		self::back();
	}

	/** Administrator and a nonce for this row, or the request ends here. */
	private static function checked_id() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'dos-leads' ) );
		}
		$id = isset( $_POST['lead'] ) ? (int) $_POST['lead'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'dos_leads_row_' . $id );
		return $id;
	}

	private static function back() {
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function row_button( $action, $id, $label ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="lead" value="' . (int) $id . '" />';
		wp_nonce_field( 'dos_leads_row_' . (int) $id );
		echo '<button type="submit" class="button">' . esc_html( $label ) . '</button></form> ';
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$labels = array(
			''          => __( 'Set', 'dos-leads' ),
			'missing'   => __( 'Missing', 'dos-leads' ),
			'malformed' => __( 'Malformed', 'dos-leads' ),
		);
		$counts = Outbox::counts();
		$last   = Schedule::last_run();
		$rows   = Outbox::open_rows();

		echo '<div class="wrap"><h1>' . esc_html__( 'DoS Leads', 'dos-leads' ) . '</h1>';
		echo '<table class="widefat striped" style="max-width:40em"><tbody>';
		foreach ( Config::status() as $name => $problem ) {
			echo '<tr><th><code>' . esc_html( $name ) . '</code></th><td>' . esc_html( $labels[ $problem ] ) . '</td></tr>';
		}
		$run = $last ? gmdate( 'Y-m-d H:i', $last ) . ' UTC' : __( 'Never', 'dos-leads' );
		echo '<tr><th>' . esc_html__( 'Last cron run', 'dos-leads' ) . '</th><td>' . esc_html( $run ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Pending', 'dos-leads' ) . '</th><td>' . (int) $counts['pending'] . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Failed', 'dos-leads' ) . '</th><td>' . (int) $counts['failed'] . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Sent in the last 30 days', 'dos-leads' ) . '</th><td>' . (int) $counts['sent'] . '</td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Pending and failed leads', 'dos-leads' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Type', 'dos-leads' ), __( 'Email', 'dos-leads' ), __( 'Status', 'dos-leads' ), __( 'Queued (UTC)', 'dos-leads' ), __( 'Attempts', 'dos-leads' ), __( 'Last reply', 'dos-leads' ), '' ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Nothing waiting.', 'dos-leads' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$body  = json_decode( (string) $row->body, true );
			$email = isset( $body['person']['email'] ) ? self::mask_email( $body['person']['email'] ) : '';
			$reply = trim( ( $row->last_code ? (int) $row->last_code : '' ) . ' ' . $row->last_reason );
			echo '<tr>';
			foreach ( array( $row->type, $email, $row->status, $row->created_at, (int) $row->attempts, $reply ) as $cell ) {
				echo '<td>' . esc_html( (string) $cell ) . '</td>';
			}
			echo '<td>';
			self::row_button( 'dos_leads_resend', $row->id, __( 'Resend', 'dos-leads' ) );
			self::row_button( 'dos_leads_delete', $row->id, __( 'Delete', 'dos-leads' ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
