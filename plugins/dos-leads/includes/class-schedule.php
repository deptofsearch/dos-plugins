<?php
/**
 * The 5-minute send job, the daily cleanup and admin email, and whether cron is running.
 *
 * @package DOS_Leads
 */

namespace DOS_Leads;

defined( 'ABSPATH' ) || exit;

final class Schedule {

	const INTERVAL         = 'dos_leads_five_minutes';
	const SEND_HOOK        = 'dos_leads_send';
	const DAILY_HOOK       = 'dos_leads_daily';
	const LAST_RUN_OPTION  = 'dos_leads_last_run';
	const SINCE_OPTION     = 'dos_leads_scheduled_at';
	const MAILED_OPTION    = 'dos_leads_failed_mail';
	const CHECKED_OPTION   = 'dos_leads_admin_check';
	const STALE_AFTER_SECS = 900;

	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'intervals' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( self::SEND_HOOK, array( __CLASS__, 'run_send' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'run_daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'admin_check' ) );
	}

	public static function intervals( $schedules ) {
		$schedules[ self::INTERVAL ] = array(
			'interval' => 300,
			'display'  => __( 'Every 5 minutes', 'dos-leads' ),
		);
		return $schedules;
	}

	public static function activate() {
		Outbox::install();
		self::ensure_scheduled();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::SEND_HOOK );
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		delete_option( self::SINCE_OPTION );
		delete_option( self::LAST_RUN_OPTION );
	}

	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::SEND_HOOK ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, self::SEND_HOOK );
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		if ( ! get_option( self::SINCE_OPTION ) ) {
			update_option( self::SINCE_OPTION, time() );
		}
	}

	public static function run_send() {
		update_option( self::LAST_RUN_OPTION, time(), false );
		Sender::send_due();
	}

	public static function last_run() {
		return (int) get_option( self::LAST_RUN_OPTION, 0 );
	}

	/** Not run for over 15 minutes. A new install gets the same 15 minutes before it counts. */
	public static function stale() {
		$since = max( self::last_run(), (int) get_option( self::SINCE_OPTION, 0 ) );
		return $since > 0 && time() - $since > self::STALE_AFTER_SECS;
	}

	public static function run_daily() {
		Outbox::cleanup();
		self::email_admin();
	}

	/** If cron is what broke, the daily job can't say so; an administrator's visit can, once a day. */
	public static function admin_check() {
		$today = gmdate( 'Y-m-d' );
		if ( ! current_user_can( Admin::CAP ) || get_option( self::CHECKED_OPTION ) === $today ) {
			return;
		}
		update_option( self::CHECKED_OPTION, $today );
		self::email_admin();
	}

	/** Failed or stuck leads: counts and a link, never lead details; once per day at most. */
	private static function email_admin() {
		$today = gmdate( 'Y-m-d' );
		if ( get_option( self::MAILED_OPTION ) === $today ) {
			return;
		}
		$counts  = Outbox::counts();
		$failed  = $counts['failed'];
		$waiting = $counts['pending'];
		$subject = '';
		$lines   = array();
		if ( $failed ) {
			/* translators: %d: number of leads. */
			$subject = sprintf( _n( 'DoS Leads: %d lead could not be sent', 'DoS Leads: %d leads could not be sent', $failed, 'dos-leads' ), $failed );
			/* translators: %d: number of leads. */
			$lines[] = sprintf( _n( '%d lead could not be sent. Resend or delete it on the page below.', '%d leads could not be sent. Resend or delete them on the page below.', $failed, 'dos-leads' ), $failed );
		}
		if ( $waiting ) {
			$held = array();
			if ( ! Config::ready() ) {
				/* translators: %d: number of leads. */
				$held[] = sprintf( _n( "%d lead is waiting to be sent because DoS Leads isn't configured.", "%d leads are waiting to be sent because DoS Leads isn't configured.", $waiting, 'dos-leads' ), $waiting );
			}
			if ( self::stale() ) {
				/* translators: %d: number of leads. */
				$held[] = sprintf( _n( "%d lead is waiting to be sent because the 5-minute job isn't running.", "%d leads are waiting to be sent because the 5-minute job isn't running.", $waiting, 'dos-leads' ), $waiting );
			}
			if ( $held && '' === $subject ) {
				/* translators: %d: number of leads. */
				$subject = sprintf( _n( 'DoS Leads: %d lead is waiting to be sent', 'DoS Leads: %d leads are waiting to be sent', $waiting, 'dos-leads' ), $waiting );
			}
			$lines = array_merge( $lines, $held );
		}
		if ( ! $lines ) {
			return;
		}
		update_option( self::MAILED_OPTION, $today, false );
		wp_mail( get_option( 'admin_email' ), $subject, implode( "\n", $lines ) . "\n" . Admin::url() );
	}
}
