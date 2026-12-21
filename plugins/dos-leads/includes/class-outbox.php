<?php
/**
 * The queue table: idempotent insert, atomic claim, state changes and cleanup. All times are UTC.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

final class Outbox {

	const DB_VERSION     = '1';
	const VERSION_OPTION = 'dos_leads_db_version';
	const CLAIM_SECONDS  = 60;
	const KEEP_DAYS      = 30;
	const INSTALL_WAIT   = 'dos_leads_install_wait';

	/** Seconds to wait after each failed try; the try after the last wait is the final one. */
	const DELAYS = array( 300, 900, 3600, 10800, 21600, 43200 );

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'dos_lead_outbox';
	}

	private static function time( $ts = null ) {
		return gmdate( 'Y-m-d H:i:s', null === $ts ? time() : $ts );
	}

	/** Updater installs never fire the activation hook, so the stored schema version decides. */
	public static function maybe_install() {
		if ( get_option( self::VERSION_OPTION ) !== self::DB_VERSION && ! get_transient( self::INSTALL_WAIT ) ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id char(36) NOT NULL,
			type varchar(64) NOT NULL,
			body longtext NULL,
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			next_attempt_at datetime NOT NULL,
			claim_token char(36) NULL,
			claimed_until datetime NULL,
			last_code smallint(5) unsigned NULL,
			last_reason varchar(191) NULL,
			created_at datetime NOT NULL,
			sent_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY status_due (status,next_attempt_at),
			KEY created_at (created_at)
			) {$collate};"
		);
		// Only remembered once the table is really there, so a failed create is tried again.
		// The server may report the name in another case (lower_case_table_names).
		$found = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( strtolower( $found ) === strtolower( $table ) ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION );
		} else {
			// Not on every request while the database refuses.
			set_transient( self::INSTALL_WAIT, 1, 10 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Run a write whose SQL holds lead data. WordPress logs a failed query's full text, so its own
	 * error output is off for this one, and ours says nothing about the query.
	 *
	 * @return int|bool As wpdb::query().
	 */
	private static function quiet_query( $sql ) {
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$done = $wpdb->query( $sql );
		$wpdb->suppress_errors( $prev );
		if ( false === $done ) {
			error_log( 'DoS Leads: a queue write failed' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $done;
	}

	/**
	 * Queue a lead. Queuing the same event_id again changes nothing.
	 *
	 * @return bool Whether a row for this event_id is in the table.
	 */
	public static function add( $event_id, $type, $body ) {
		global $wpdb;
		self::maybe_install();
		$table = self::table();
		$now   = self::time();
		$done  = self::quiet_query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (event_id, type, body, status, attempts, next_attempt_at, created_at) VALUES (%s, %s, %s, %s, %d, %s, %s)", $event_id, $type, $body, 'pending', 0, $now, $now ) );
		if ( 1 === $done ) {
			return true;
		}
		return false !== $done && self::id_for( $event_id ) > 0;
	}

	public static function id_for( $event_id ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE event_id = %s", $event_id ) );
	}

	/** @return int[] Rows ready to be claimed. */
	public static function due( $limit = 20 ) {
		global $wpdb;
		$table = self::table();
		$now   = self::time();
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE (status = 'pending' AND next_attempt_at <= %s) OR (status = 'sending' AND claimed_until < %s) ORDER BY next_attempt_at ASC, id ASC LIMIT %d", $now, $now, $limit ) ) );
	}

	/**
	 * Take a row for sending. One UPDATE decides the winner; anything but exactly one changed row means no.
	 * The try is counted here, so a send that kills the worker still uses one up.
	 *
	 * @return object|null The claimed row.
	 */
	public static function claim( $id ) {
		global $wpdb;
		$table = self::table();
		$token = wp_generate_uuid4();
		$now   = self::time();
		$max   = count( self::DELAYS ) + 1;
		$done  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'sending', attempts = attempts + 1, claim_token = %s, claimed_until = %s WHERE id = %d AND ((status = 'pending' AND next_attempt_at <= %s) OR (status = 'sending' AND claimed_until < %s AND attempts < %d))", $token, self::time( time() + self::CLAIM_SECONDS ), $id, $now, $now, $max ) );
		if ( 1 !== $done ) {
			if ( 0 === $done ) {
				// An abandoned claim with no tries left is given up, not sent again.
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', last_reason = %s, claim_token = NULL, claimed_until = NULL WHERE id = %d AND status = 'sending' AND claimed_until < %s AND attempts >= %d", 'the send never finished', $id, $now, $max ) );
			}
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND claim_token = %s", $id, $token ) );
	}

	/** Replace a claimed row's body. Only used to fill in a site key before the first send. */
	public static function set_body( $row, $body ) {
		global $wpdb;
		$table = self::table();
		return 1 === self::quiet_query( $wpdb->prepare( "UPDATE {$table} SET body = %s WHERE id = %d AND claim_token = %s", $body, $row->id, $row->claim_token ) );
	}

	/** Stored by the intake: the lead data is dropped at once. */
	public static function mark_sent( $row, $code ) {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'sent', body = NULL, last_code = %d, last_reason = NULL, sent_at = %s, claim_token = NULL, claimed_until = NULL WHERE id = %d AND claim_token = %s", $code, self::time(), $row->id, $row->claim_token ) );
	}

	/** Back to pending for the next wait, or failed once the schedule is used up. */
	public static function mark_retry( $row, $code, $reason ) {
		global $wpdb;
		$tries = (int) $row->attempts;
		if ( $tries > count( self::DELAYS ) ) {
			self::mark_failed( $row, $code, $reason );
			return;
		}
		$table = self::table();
		self::quiet_query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', next_attempt_at = %s, last_code = %d, last_reason = %s, claim_token = NULL, claimed_until = NULL WHERE id = %d AND claim_token = %s", self::time( time() + self::DELAYS[ $tries - 1 ] ), $code, self::reason( $reason ), $row->id, $row->claim_token ) );
	}

	public static function mark_failed( $row, $code, $reason ) {
		global $wpdb;
		$table = self::table();
		self::quiet_query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', last_code = %d, last_reason = %s, claim_token = NULL, claimed_until = NULL WHERE id = %d AND claim_token = %s", $code, self::reason( $reason ), $row->id, $row->claim_token ) );
	}

	private static function reason( $reason ) {
		return mb_substr( sanitize_text_field( (string) $reason ), 0, 191 );
	}

	/** Put a stuck row back in the queue, due now, with a fresh retry schedule. */
	public static function resend( $id ) {
		global $wpdb;
		$table = self::table();
		$now   = self::time();
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = %s, claim_token = NULL, claimed_until = NULL WHERE id = %d AND body IS NOT NULL AND (status = 'pending' OR status = 'failed' OR (status = 'sending' AND claimed_until < %s))", $now, $id, $now ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		$table = self::table();
		return 1 === $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d", $id ) );
	}

	public static function failed_count() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", 'failed' ) );
	}

	/** @return array pending (including in flight), failed, and sent in the last 30 days. */
	public static function counts() {
		global $wpdb;
		$table = self::table();
		return array(
			'pending' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status IN (%s, %s)", 'pending', 'sending' ) ),
			'failed'  => self::failed_count(),
			'sent'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND sent_at >= %s", 'sent', self::time( time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ),
		);
	}

	/** Pending and failed rows for the admin list, newest first. */
	public static function open_rows( $limit = 100 ) {
		global $wpdb;
		$table = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status IN (%s, %s, %s) ORDER BY created_at DESC, id DESC LIMIT %d", 'pending', 'sending', 'failed', $limit ) );
	}

	/** Every row, whatever its state, goes after 30 days. */
	public static function cleanup() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", self::time( time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}
}
