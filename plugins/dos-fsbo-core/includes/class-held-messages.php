<?php
/**
 * Buyer messages for Zillow homes, whose owners have no account here (0.48.0).
 *
 * The page sends the buyer to the owner's own Zillow listing first, because that is the only place the owner can be
 * reached today. The buyer can also leave a message here. It is an ordinary thread with seller_id 0 ("held"): the
 * buyer is told plainly that the owner has not received it, and nobody contacts the owner about it. If the owner
 * lists the home here and the listing is approved, the held threads move to that listing and reach them.
 *
 * Held threads are deleted after KEEP_DAYS, or sooner with the Zillow home's own post.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Held_Messages {

	const OPTION    = 'fsbo_zillow_messages';
	const PAGE_SLUG = 'fsbo-held-messages';
	const KEEP_DAYS = 180;
	const SHOWN     = 200;

	public static function hooks() {
		add_action( Lifecycle::CRON_HOOK, array( __CLASS__, 'purge' ), 30 );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		}
	}

	public static function enabled() {
		return (bool) get_option( self::OPTION, true );
	}

	/** Whether a buyer may leave a message for this Zillow home: the switch is on and the public can see the page. */
	public static function accepts( $listing ) {
		return self::enabled() && Zillow::is_zillow( $listing ) && Zillow::is_visible( $listing );
	}

	/** A thread whose owner has no account here yet. */
	public static function is_held( $thread ) {
		return 0 === (int) $thread->seller_id;
	}

	/* ---------- The page section ---------- */

	/** "Interested in this home?" on a Zillow home's page: the owner's Zillow listing first, then the message form. */
	public static function section_html( $post, $url ) {
		$takes = self::accepts( $post );
		if ( '' === $url && ! $takes ) {
			return '';
		}
		$html = '<section class="fsbo-reach" id="fsbo-interested"><h2>' . esc_html__( 'Interested in this home?', 'dos-fsbo-core' ) . '</h2>';
		if ( '' !== $url ) {
			$html .= '<div class="fsbo-reach-card fsbo-reach-card--now"><h3>' . esc_html__( 'Contact the owner on Zillow', 'dos-fsbo-core' ) . '</h3>';
			$html .= '<p>' . esc_html__( 'This is the way to reach the owner now. The photos and full description are there too.', 'dos-fsbo-core' ) . '</p>';
			$html .= '<ol class="fsbo-reach-steps"><li>' . wp_kses( __( 'On the Zillow page, look below the description for <strong>Listed by: Property Owner</strong>.', 'dos-fsbo-core' ), array( 'strong' => array() ) ) . '</li>';
			$html .= '<li>' . esc_html__( "Call the phone number beside it. That's the owner's contact number.", 'dos-fsbo-core' ) . '</li></ol>';
			$html .= '<p class="fsbo-hint">' . esc_html__( "Zillow's message form may go to a buyer's agent instead of the owner, so read who it goes to before you send it.", 'dos-fsbo-core' ) . '</p>';
			$html .= '<p class="fsbo-reach-go"><a class="fsbo-button fsbo-button-primary" href="' . esc_url( $url ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'View this home on Zillow', 'dos-fsbo-core' ) . ' <span aria-hidden="true">↗</span><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'dos-fsbo-core' ) . '</span></a></p></div>';
		}
		if ( $takes ) {
			$html .= Public_Pages::inquiry_form( $post, true );
		}
		return $html . '</section>';
	}

	/* ---------- Counts and delivery ---------- */

	/** Held threads for these listing IDs. */
	public static function count_for( array $listing_ids ) {
		global $wpdb;
		$ids = implode( ',', array_filter( array_map( 'absint', $listing_ids ) ) );
		if ( '' === $ids ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Messages::threads_table() . " WHERE seller_id = 0 AND listing_id IN ({$ids})" );
	}

	/** Messages waiting for the owner of this (not Zillow) listing's address. */
	public static function waiting_for( $owner ) {
		return self::count_for( wp_list_pluck( Zillow::twins_of( $owner ), 'ID' ) );
	}

	/**
	 * An approved owner listing is live at the address: give it every message held for the Zillow home there,
	 * including one that has already left the site (in the trash). The owner gets one email, each buyer one.
	 *
	 * @return int Threads delivered.
	 */
	public static function deliver( $owner ) {
		global $wpdb;
		if ( ! $owner || (int) $owner->post_author < 1 || Zillow::is_zillow( $owner ) || ! in_array( $owner->post_status, Data_Model::live_statuses(), true ) ) {
			return 0;
		}
		$ids = implode( ',', array_filter( array_map( 'absint', wp_list_pluck( Zillow::twins_of( $owner ), 'ID' ) ) ) );
		if ( '' === $ids ) {
			return 0;
		}
		$table = Messages::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE seller_id = 0 AND listing_id IN ({$ids}) ORDER BY id ASC" );
		$sent = array();
		foreach ( $rows as $row ) {
			// seller_id = 0 in the WHERE: when two requests get here at once, only one delivers each thread.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$moved = $wpdb->update(
				$table,
				array(
					'listing_id'    => (int) $owner->ID,
					'seller_id'     => (int) $owner->post_author,
					'last_activity' => current_time( 'mysql', true ),
				),
				array(
					'id'        => (int) $row->id,
					'seller_id' => 0,
				)
			);
			if ( 1 === (int) $moved ) {
				$sent[] = $row;
			}
		}
		if ( ! $sent ) {
			return 0;
		}
		$address = Mailer::address_line( $owner->ID );
		$count   = count( $sent );
		Mailer::send(
			Mailer::seller_email( $owner ),
			sprintf( 1 === $count ? '%1$d buyer message was waiting for you: %2$s' : '%1$d buyer messages were waiting for you: %2$s', $count, $address ),
			array(
				'Before you listed your home here, buyers who saw it on our site left messages for you. They are now in your inbox.',
				'',
				'Read and answer them from your dashboard: ' . Lifecycle::page_url( 'dashboard' ),
				'',
				'Some may be a while old, so ask whether they are still looking.',
			)
		);
		foreach ( $sent as $row ) {
			Mailer::send(
				$row->buyer_email,
				sprintf( 'The owner now has your message about %s', $address ),
				array(
					'The home you wrote about is now listed on our site by its owner, so we passed your message to them.',
					'',
					'Their reply will arrive by email. You can read or add to the conversation here:',
					Messages::thread_url( Messages::token_for( $row->id, $row->created ) ),
					'',
					'Keep this link private. Anyone who has it can read the conversation.',
				)
			);
		}
		return $count;
	}

	/** Daily: held threads nobody claimed in KEEP_DAYS go, with their messages. */
	public static function purge() {
		global $wpdb;
		$threads = Messages::threads_table();
		$msgs    = Messages::messages_table();
		$before  = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$msgs} m INNER JOIN {$threads} t ON t.id = m.thread_id WHERE t.seller_id = 0 AND t.created < %s", $before ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$threads} WHERE seller_id = 0 AND created < %s", $before ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------- Admin screen ---------- */

	public static function admin_url() {
		return admin_url( 'edit.php?post_type=' . Data_Model::POST_TYPE . '&page=' . self::PAGE_SLUG );
	}

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . Data_Model::POST_TYPE,
			__( 'Waiting messages', 'dos-fsbo-core' ),
			__( 'Waiting messages', 'dos-fsbo-core' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_admin' )
		);
	}

	public static function render_admin() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$threads = Messages::threads_table();
		$msgs    = Messages::messages_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.id, t.listing_id, t.buyer_name, t.created, m.body FROM {$threads} t INNER JOIN {$msgs} m ON m.thread_id = t.id WHERE t.seller_id = 0 ORDER BY t.id DESC LIMIT %d", self::SHOWN ) );
		echo '<div class="wrap"><h1>' . esc_html__( 'Waiting messages', 'dos-fsbo-core' ) . '</h1>';
		/* translators: %d: number of days. */
		echo '<p>' . esc_html( sprintf( __( 'Messages buyers left for homes that are listed on Zillow, not here. The owners have not received them. When an owner lists the home here and you approve it, their messages are delivered. Anything older than %d days is deleted.', 'dos-fsbo-core' ), self::KEEP_DAYS ) ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No messages are waiting.', 'dos-fsbo-core' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Received', 'dos-fsbo-core' ), __( 'Home', 'dos-fsbo-core' ), __( 'Buyer', 'dos-fsbo-core' ), __( 'Message', 'dos-fsbo-core' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$live    = in_array( get_post_status( (int) $row->listing_id ), Data_Model::live_statuses(), true );
			$address = esc_html( Mailer::address_line( (int) $row->listing_id ) );
			echo '<tr><td>' . esc_html( wp_date( 'Y-m-d H:i', (int) strtotime( $row->created . ' UTC' ) ) ) . '</td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<td>' . ( $live ? '<a href="' . esc_url( get_permalink( (int) $row->listing_id ) ) . '">' . $address . '</a>' : $address . '<br>' . esc_html__( 'No longer shown', 'dos-fsbo-core' ) ) . '</td>';
			echo '<td>' . esc_html( $row->buyer_name ) . '</td><td style="white-space:pre-wrap">' . esc_html( $row->body ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
