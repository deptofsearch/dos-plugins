<?php
/**
 * Recurring member email. A plugin queues an issue ("2026-12") of a list, and WP-Cron sends it in
 * small batches so the host's mail limits aren't hit and a long list can't time out.
 *
 * A row is claimed before it is sent, and one that dies mid-send stays claimed: a member may miss
 * an email, but never gets the same one twice.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Digests {

	const HOOK     = 'dos_accounts_send_batch';
	const SCHEDULE = 'dos_accounts_30min';
	const STALLED  = 'dos_accounts_mail_stalled';

	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( 'init', array( __CLASS__, 'ensure' ), 40 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	public static function schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => 'Every 30 minutes (DoS Accounts mail)',
		);
		return $schedules;
	}

	public static function ensure() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Queue an issue for every member with the list on.
	 *
	 * @return int|false Rows added. False when nothing may go out yet, because US law wants a
	 *                   postal address in every list email and none is set.
	 */
	public static function queue( $list, $issue ) {
		global $wpdb;
		if ( '' === (string) Settings::get( 'postal' ) ) {
			return false;
		}
		if ( ! isset( Lists::all()[ $list ] ) ) {
			return 0;
		}
		$added = 0;
		$now   = gmdate( 'Y-m-d H:i:s' );
		foreach ( get_users( array( 'role' => Members::ROLE, 'fields' => 'ID' ) ) as $id ) {
			if ( ! Lists::is_on( $id, $list ) || Lists::is_paused( $id ) ) {
				continue;
			}
			$added += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . Store::mail_table() . " (user_id,list,issue,status,tries,created,updated) VALUES (%d,%s,%s,'queued',0,%s,%s)", // phpcs:ignore WordPress.DB.PreparedSQL
					$id,
					$list,
					$issue,
					$now,
					$now
				)
			);
		}
		return $added;
	}

	/** Send one batch. Stops early when three sends in a row fail, since that is the mail server. */
	public static function run() {
		global $wpdb;
		$table = Store::mail_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status='queued' ORDER BY id LIMIT %d", max( 1, (int) Settings::get( 'batch' ) ) ) );
		// phpcs:enable
		$bad   = 0;
		$tally = array( 'sent' => 0, 'skipped' => 0, 'failed' => 0 );
		foreach ( (array) $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE $table SET status='sending', updated=%s WHERE id=%d AND status='queued'", gmdate( 'Y-m-d H:i:s' ), $row->id ) ) ) {
				continue;
			}
			$result = self::send_one( $row );
			$tries  = (int) $row->tries + ( 'failed' === $result ? 1 : 0 );
			$status = 'failed' === $result && $tries < 3 ? 'queued' : $result;
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$table,
				array(
					'status'  => $status,
					'tries'   => $tries,
					'updated' => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $row->id )
			);
			++$tally[ $result ];
			$bad = 'failed' === $result ? $bad + 1 : ( 'sent' === $result ? 0 : $bad );
			if ( $bad >= 3 ) {
				update_option( self::STALLED, time(), false );
				break;
			}
		}
		if ( $tally['sent'] > 0 && $bad < 3 ) {
			delete_option( self::STALLED );
		}
		return $tally;
	}

	/** @return string sent, skipped or failed. */
	private static function send_one( $row ) {
		$user = get_userdata( (int) $row->user_id );
		// Checked again here: the member may have unsubscribed after the issue was queued.
		if ( ! $user || ! Members::is_member( $user ) || ! Lists::is_on( $user->ID, $row->list ) || Lists::is_paused( $user->ID ) ) {
			return 'skipped';
		}
		$mail = apply_filters( 'dos_accounts_build_' . $row->list, null, $user, $row->issue );
		if ( ! is_array( $mail ) || empty( $mail['subject'] ) || empty( $mail['html'] ) ) {
			return 'skipped';
		}
		$text = isset( $mail['text'] ) ? (string) $mail['text'] : wp_strip_all_tags( $mail['html'] );
		$foot = self::footer( $user->ID, $row->list );
		return Mailer::send_html( Members::email( $user ), $mail['subject'], $mail['html'] . $foot['html'], $text . $foot['text'], Lists::headers( $user->ID, $row->list ) ) ? 'sent' : 'failed';
	}

	/** Every list email ends with who sent it, why, and how to stop it. */
	public static function footer( $user_id, $list ) {
		$manage = Front::url( 'account' );
		$unsub  = Lists::unsubscribe_url( $user_id, $list );
		$postal = (string) Settings::get( 'postal' );
		/* translators: %s: site name. */
		$why    = sprintf( __( 'You get this because you have a free account at %s.', 'dos-accounts' ), Settings::site_name() );
		return array(
			'html' => '<div style="max-width:600px;margin:0 auto;padding:16px 20px 32px;font:13px/1.6 Arial,sans-serif;color:#6b7280">'
				. esc_html( $why ) . ' <a href="' . esc_url( $manage ) . '" style="color:#6b7280">' . esc_html__( 'Email settings', 'dos-accounts' ) . '</a> &middot; <a href="' . esc_url( $unsub ) . '" style="color:#6b7280">' . esc_html__( 'Unsubscribe', 'dos-accounts' ) . '</a>'
				. ( '' !== $postal ? '<br>' . esc_html( Settings::site_name() . ', ' . $postal ) : '' ) . '</div>',
			'text' => "\n\n-- \n" . $why . "\n" . __( 'Email settings', 'dos-accounts' ) . ': ' . $manage . "\n" . __( 'Unsubscribe', 'dos-accounts' ) . ': ' . $unsub . "\n" . ( '' !== $postal ? Settings::site_name() . ', ' . $postal . "\n" : '' ),
		);
	}

	/** Counts by list, issue and status, newest issue first, for the admin page. */
	public static function stats( $limit = 24 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT list,issue,status,COUNT(*) n FROM ' . Store::mail_table() . ' GROUP BY list,issue,status ORDER BY issue DESC, list, status LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}
}
