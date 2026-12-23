<?php
/**
 * Buyer-to-seller messaging through the site. Neither side's email address
 * or phone number is ever shown to the other.
 *
 * Buyers sign in with an emailed code (see Buyers); each thread also keeps a private link,
 * whose token is stored only as a hash, so links in older emails keep working.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Messages {

	const DB_VERSION = '11';

	public static function hooks() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_shortcode( 'fsbo_thread', array( __CLASS__, 'render_thread' ) );
		add_action( 'admin_post_nopriv_fsbo_thread_reply', array( __CLASS__, 'handle_buyer_reply' ) );
		add_action( 'admin_post_fsbo_thread_reply', array( __CLASS__, 'handle_buyer_reply' ) );
		add_action( 'admin_post_nopriv_fsbo_thread_lost', array( __CLASS__, 'handle_lost_link' ) );
		add_action( 'admin_post_fsbo_thread_lost', array( __CLASS__, 'handle_lost_link' ) );
	}

	public static function threads_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_threads';
	}

	public static function messages_table() {
		global $wpdb;
		return $wpdb->prefix . 'fsbo_messages';
	}

	public static function maybe_upgrade() {
		if ( get_option( 'fsbo_db_version' ) !== self::DB_VERSION ) {
			self::install_tables();
		}
	}

	public static function install_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$threads = self::threads_table();
		$msgs    = self::messages_table();

		dbDelta(
			"CREATE TABLE {$threads} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				listing_id bigint(20) unsigned NOT NULL,
				seller_id bigint(20) unsigned NOT NULL,
				buyer_id bigint(20) unsigned NOT NULL DEFAULT 0,
				buyer_name varchar(100) NOT NULL,
				buyer_email varchar(190) NOT NULL,
				buyer_phone varchar(30) NOT NULL DEFAULT '',
				buyer_token_hash char(64) NOT NULL,
				created datetime NOT NULL,
				last_activity datetime NOT NULL,
				seller_unread int(10) unsigned NOT NULL DEFAULT 0,
				buyer_unread int(10) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY seller_id (seller_id),
				KEY buyer_id (buyer_id),
				KEY listing_id (listing_id),
				KEY token_hash (buyer_token_hash)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$msgs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				thread_id bigint(20) unsigned NOT NULL,
				sender varchar(10) NOT NULL,
				body text NOT NULL,
				created datetime NOT NULL,
				ip_hash char(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY thread_id (thread_id)
			) {$charset};"
		);
		dbDelta(
			'CREATE TABLE ' . Activity::table() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				listing_id bigint(20) unsigned NOT NULL,
				type varchar(10) NOT NULL,
				happened_on date NOT NULL,
				data longtext NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY listing_id (listing_id)
			) {$charset};"
		);
		dbDelta( Alerts::schema( $charset ) );
		dbDelta( Watch::schema( $charset ) );
		foreach ( Competition::schema( $charset ) as $sql ) {
			dbDelta( $sql );
		}
		Quiz::drop_old_key();
		dbDelta( Quiz::schema( $charset ) );
		dbDelta( Quiz_Stats::schema( $charset ) );
		update_option( 'fsbo_db_version', self::DB_VERSION );
	}

	public static function drop_tables() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::messages_table() . ', ' . self::threads_table() . ', ' . Activity::table() );
		delete_option( 'fsbo_db_version' );
	}

	/* ---------- Writes ---------- */

	public static function hash_token( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * The buyer's private token. Derived from the site secret so every email can carry the
	 * same link, while the database holds only its hash.
	 */
	public static function token_for( $thread_id, $created ) {
		return substr( hash_hmac( 'sha256', 'fsbo-thread:' . (int) $thread_id . ':' . $created, wp_salt( 'auth' ) ), 0, 40 );
	}

	/**
	 * Start a thread from a buyer inquiry. For a Zillow home it is held: no seller, and the emails say so.
	 *
	 * @param \WP_Post $listing Listing.
	 * @param array    $buyer   name, email, phone, message.
	 * @return array{thread_id:int, token:string}|\WP_Error
	 */
	public static function create_thread( $listing, array $buyer ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$held = Zillow::is_zillow( $listing );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::threads_table(),
			array(
				'listing_id'       => $listing->ID,
				'seller_id'        => $held ? 0 : (int) $listing->post_author,
				'buyer_id'         => isset( $buyer['user_id'] ) ? (int) $buyer['user_id'] : 0,
				'buyer_name'       => $buyer['name'],
				'buyer_email'      => $buyer['email'],
				'buyer_phone'      => $buyer['phone'],
				'buyer_token_hash' => str_repeat( '0', 64 ),
				'created'          => $now,
				'last_activity'    => $now,
				'seller_unread'    => 1,
				'buyer_unread'     => 0,
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'fsbo_db', __( 'We could not save your message. Please try again.', 'dos-fsbo-core' ), array( 'status' => 500 ) );
		}
		$thread_id = (int) $wpdb->insert_id;
		$token     = self::token_for( $thread_id, $now );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( self::threads_table(), array( 'buyer_token_hash' => self::hash_token( $token ) ), array( 'id' => $thread_id ) );
		self::add_message( $thread_id, 'buyer', $buyer['message'] );

		if ( $held ) {
			self::held_emails( $listing, $buyer, $token );
			return array(
				'thread_id' => $thread_id,
				'token'     => $token,
			);
		}

		// The seller learns the buyer's name and message, never the email or phone.
		Mailer::send(
			Mailer::seller_email( $listing ),
			sprintf( 'New message about %s', Mailer::address_line( $listing->ID ) ),
			array(
				$buyer['name'] . ' sent you a message about your listing:',
				'',
				$buyer['message'],
				'',
				'Read it and reply from your dashboard inbox: ' . Lifecycle::page_url( 'dashboard' ),
			)
		);
		Mailer::send(
			$buyer['email'],
			sprintf( 'Your message about %s', Mailer::address_line( $listing->ID ) ),
			array(
				'We passed your message to the owner. Their reply will arrive by email, and you can keep the conversation going here:',
				self::thread_url( $token ),
				'',
				'All your conversations are on your messages page: ' . Lifecycle::page_url( 'thread' ),
				'',
				'Keep the conversation link private. Anyone who has it can read the conversation.',
			)
		);

		return array(
			'thread_id' => $thread_id,
			'token'     => $token,
		);
	}

	/** A message for a Zillow home: the buyer gets a copy that says it is waiting, the site owner a notice. Never the home's owner. */
	private static function held_emails( $listing, array $buyer, $token ) {
		$address = Mailer::address_line( $listing->ID );
		$url     = Zillow::valid_zillow_url( Repository::get_field( $listing->ID, 'zillow_url' ) );
		$lines   = array(
			'We saved your message. The owner has NOT received it: they listed on Zillow and have not joined our site.',
			'',
		);
		if ( '' !== $url ) {
			$lines = array_merge(
				$lines,
				array(
					'To reach them now, open the listing on Zillow and call the number beside "Listed by: Property Owner":',
					$url,
					'',
				)
			);
		}
		Mailer::send(
			$buyer['email'],
			sprintf( 'We saved your message about %s', $address ),
			array_merge(
				$lines,
				array(
					'If the owner lists the home on our site, we will pass your message to them and email you.',
					'',
					'Your message:',
					$buyer['message'],
					'',
					'See it here: ' . self::thread_url( $token ),
					'Keep this link private. Anyone who has it can read the conversation.',
				)
			)
		);
		Mailer::send(
			Mailer::admin_email(),
			sprintf( 'A buyer left a message for a Zillow home: %s', $address ),
			array(
				'The owner has not received it, because they have no account here. It will be delivered if they list the home and you approve it.',
				'',
				'Read it: ' . Held_Messages::admin_url(),
			)
		);
	}

	public static function add_message( $thread_id, $sender, $body ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			self::messages_table(),
			array(
				'thread_id' => (int) $thread_id,
				'sender'    => 'seller' === $sender ? 'seller' : 'buyer',
				'body'      => $body,
				'created'   => current_time( 'mysql', true ),
				'ip_hash'   => Security::ip_hash(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/** Seller replies from the dashboard. The buyer gets the text and their private link. */
	public static function seller_reply( $thread, $body ) {
		global $wpdb;
		self::add_message( $thread->id, 'seller', $body );
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET buyer_unread = buyer_unread + 1, last_activity = %s WHERE id = %d", current_time( 'mysql', true ), $thread->id ) );

		Mailer::send(
			$thread->buyer_email,
			sprintf( 'The owner replied about %s', Mailer::address_line( (int) $thread->listing_id ) ),
			array(
				'The owner of the home replied:',
				'',
				$body,
				'',
				'Read the conversation and answer here: ' . self::thread_url( self::token_for( $thread->id, $thread->created ) ),
				'',
				'Keep this link private. Anyone who has it can read the conversation.',
			)
		);
	}

	public static function buyer_reply( $thread, $body ) {
		global $wpdb;
		self::add_message( $thread->id, 'buyer', $body );
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET seller_unread = seller_unread + 1, last_activity = %s WHERE id = %d", current_time( 'mysql', true ), $thread->id ) );
		$listing = get_post( (int) $thread->listing_id );
		if ( $listing ) {
			Mailer::send(
				Mailer::seller_email( $listing ),
				sprintf( 'New reply about %s', Mailer::address_line( $listing->ID ) ),
				array(
					$thread->buyer_name . ' replied:',
					'',
					$body,
					'',
					'Answer from your dashboard inbox: ' . Lifecycle::page_url( 'dashboard' ),
				)
			);
		}
	}

	/* ---------- Reads ---------- */

	public static function thread_url( $token ) {
		return add_query_arg( 't', rawurlencode( $token ), Lifecycle::page_url( 'thread' ) );
	}

	public static function get_thread( $thread_id ) {
		global $wpdb;
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $thread_id ) );
	}

	public static function get_thread_by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{20,64}$/', $token ) ) {
			return null;
		}
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE buyer_token_hash = %s", self::hash_token( $token ) ) );
	}

	/** A signed-in buyer's conversations: their account's threads plus any sent from their email before. */
	public static function buyer_threads( \WP_User $user ) {
		global $wpdb;
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE buyer_id = %d OR LOWER(buyer_email) = %s ORDER BY last_activity DESC LIMIT 100", $user->ID, strtolower( $user->user_email ) ) );
	}

	/** True when this user has written to listings as a buyer (the seller dashboard then links to My messages). */
	public static function has_buyer_threads( \WP_User $user ) {
		// Only a seller whose email is verified: threads attach by email, so an unverified account must not see them.
		return Roles::is_seller( $user ) && Accounts::is_verified( $user->ID ) && (bool) self::buyer_threads( $user );
	}

	public static function get_messages( $thread_id ) {
		global $wpdb;
		$table = self::messages_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, sender, body, created FROM {$table} WHERE thread_id = %d ORDER BY id ASC", $thread_id ) );
	}

	public static function count_for_listing( $listing_id ) {
		global $wpdb;
		$table = self::threads_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE listing_id = %d", $listing_id ) );
	}

	/**
	 * The seller's inbox. Contains no buyer email or phone.
	 *
	 * @return array{threads: array, unread_total: int}
	 */
	public static function inbox( $seller_id ) {
		global $wpdb;
		$threads_t = self::threads_table();
		$msgs_t    = self::messages_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$threads_t} WHERE seller_id = %d ORDER BY last_activity DESC LIMIT 200", $seller_id ) );
		$out  = array();
		$unread = 0;
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$last = $wpdb->get_var( $wpdb->prepare( "SELECT body FROM {$msgs_t} WHERE thread_id = %d ORDER BY id DESC LIMIT 1", $row->id ) );
			$unread += (int) $row->seller_unread;
			$out[]   = self::seller_thread_view( $row, (string) $last );
		}
		return array(
			'threads'      => $out,
			'unread_total' => $unread,
		);
	}

	public static function seller_thread_view( $row, $preview = '' ) {
		return array(
			'id'               => (int) $row->id,
			'listing_id'       => (int) $row->listing_id,
			'listing_address'  => Mailer::address_line( (int) $row->listing_id ),
			'buyer_name'       => $row->buyer_name,
			'last_activity_ts' => (int) strtotime( $row->last_activity . ' UTC' ),
			'preview'          => mb_substr( $preview, 0, 140 ),
			'unread'           => (int) $row->seller_unread,
		);
	}

	public static function mark_seller_read( $thread_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( self::threads_table(), array( 'seller_unread' => 0 ), array( 'id' => (int) $thread_id ) );
	}

	/* ---------- Deletes ---------- */

	public static function delete_for_listing( $listing_id ) {
		global $wpdb;
		$threads_t = self::threads_table();
		$msgs_t    = self::messages_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$msgs_t} m INNER JOIN {$threads_t} t ON t.id = m.thread_id WHERE t.listing_id = %d", $listing_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$threads_t} WHERE listing_id = %d", $listing_id ) );
	}

	public static function delete_for_seller( $seller_id ) {
		global $wpdb;
		$threads_t = self::threads_table();
		$msgs_t    = self::messages_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$msgs_t} m INNER JOIN {$threads_t} t ON t.id = m.thread_id WHERE t.seller_id = %d", $seller_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$threads_t} WHERE seller_id = %d", $seller_id ) );
	}

	/* ---------- Buyer thread page ---------- */

	public static function render_thread() {
		// The token is the credential; it is looked up by hash and never echoed back unescaped.
		$token  = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$thread = self::get_thread_by_token( $token );
		wp_enqueue_style( 'fsbo-listings' );

		if ( ! $thread ) {
			if ( '' !== $token ) {
				return '<div class="fsbo-box fsbo-thread"><p>' . esc_html__( 'This conversation link is not valid. Sign in below to see your conversations.', 'dos-fsbo-core' ) . '</p>' . self::sign_in_html() . '</div>';
			}
			return self::my_messages_html();
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( self::threads_table(), array( 'buyer_unread' => 0 ), array( 'id' => (int) $thread->id ) );

		$listing = get_post( (int) $thread->listing_id );
		$html    = '<div class="fsbo-box fsbo-thread">';
		$html   .= '<h2 class="fsbo-thread-title">' . esc_html( sprintf( /* translators: %s: address. */ __( 'Your conversation about %s', 'dos-fsbo-core' ), Mailer::address_line( (int) $thread->listing_id ) ) ) . '</h2>';
		if ( $listing && in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
			$html .= '<p><a href="' . esc_url( get_permalink( $listing ) ) . '">' . esc_html__( 'View the listing', 'dos-fsbo-core' ) . '</a></p>';
		}

		$notice = isset( $_GET['fsbo_notice'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'sent' === $notice ) {
			$html .= '<p class="fsbo-notice fsbo-notice-ok" role="status">' . esc_html__( 'Your reply was sent.', 'dos-fsbo-core' ) . '</p>';
		} elseif ( 'bad' === $notice ) {
			$html .= '<p class="fsbo-notice fsbo-notice-error" role="alert">' . esc_html__( 'Write a message of up to 2,000 characters.', 'dos-fsbo-core' ) . '</p>';
		}

		$html .= '<ol class="fsbo-messages">';
		foreach ( self::get_messages( (int) $thread->id ) as $message ) {
			$mine  = 'buyer' === $message->sender;
			$html .= '<li class="fsbo-message fsbo-message-' . esc_attr( $message->sender ) . '">';
			$html .= '<span class="fsbo-message-who">' . esc_html( $mine ? __( 'You', 'dos-fsbo-core' ) : __( 'Owner', 'dos-fsbo-core' ) ) . '</span> ';
			$html .= '<time datetime="' . esc_attr( gmdate( 'c', (int) strtotime( $message->created . ' UTC' ) ) ) . '">' . esc_html( wp_date( 'M j, g:i a', (int) strtotime( $message->created . ' UTC' ) ) ) . '</time>';
			$html .= '<div class="fsbo-message-body">' . wp_kses_post( wpautop( esc_html( $message->body ) ) ) . '</div></li>';
		}
		$html .= '</ol>';

		if ( Held_Messages::is_held( $thread ) ) {
			$html .= '<p class="fsbo-held-note"><strong>' . esc_html__( 'The owner has not received this message.', 'dos-fsbo-core' ) . '</strong> ' . esc_html__( "They haven't joined this site. If they list the home here, we'll pass it to them and email you.", 'dos-fsbo-core' ) . '</p>';
			$zillow = $listing ? Zillow::valid_zillow_url( Repository::get_field( $listing->ID, 'zillow_url' ) ) : '';
			if ( '' !== $zillow ) {
				$html .= '<p><a href="' . esc_url( $zillow ) . '" target="_blank" rel="noopener nofollow">' . esc_html__( 'Contact the owner on Zillow ↗', 'dos-fsbo-core' ) . '</a></p>';
			}
		} else {
			$html .= '<form class="fsbo-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$html .= '<input type="hidden" name="action" value="fsbo_thread_reply">';
			$html .= '<input type="hidden" name="t" value="' . esc_attr( $token ) . '">';
			$html .= '<p><label for="fsbo-thread-body">' . esc_html__( 'Your reply', 'dos-fsbo-core' ) . '</label>';
			$html .= '<textarea id="fsbo-thread-body" name="body" rows="4" maxlength="2000" required></textarea></p>';
			$html .= '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Send reply', 'dos-fsbo-core' ) . '</button></p>';
			$html .= '</form>';
		}
		if ( Buyers::is_buyer() || self::has_buyer_threads( wp_get_current_user() ) ) {
			$html .= '<p><a href="' . esc_url( Lifecycle::page_url( 'thread' ) ) . '">' . esc_html__( '← All my messages', 'dos-fsbo-core' ) . '</a></p>';
		}
		return $html . '</div>';
	}

	/** Signed-in buyer: their conversations. Otherwise: sign in with an emailed code. */
	private static function my_messages_html() {
		$html = '<div class="fsbo-box fsbo-thread fsbo-my-messages">';
		$user = wp_get_current_user();
		$notice = self::notice_code();
		$notes  = array(
			'signed_in'     => array( 'ok', __( 'You are signed in.', 'dos-fsbo-core' ) ),
			'lost'          => array( 'ok', __( 'If that address has conversations here, we just emailed you the links.', 'dos-fsbo-core' ) ),
			'staff_account' => array( 'error', __( 'That email belongs to a seller account. Log in on the account page instead, with your password or with "Email me a sign-in code instead".', 'dos-fsbo-core' ) ),
			'rate'          => array( 'error', __( 'Too many codes were requested. Please wait a few minutes and try again.', 'dos-fsbo-core' ) ),
			'bad_email'     => array( 'error', __( 'Enter a valid email address.', 'dos-fsbo-core' ) ),
			'bot'           => array( 'error', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ) ),
		);
		if ( isset( $notes[ $notice ] ) ) {
			$html .= '<p class="fsbo-notice fsbo-notice-' . esc_attr( $notes[ $notice ][0] ) . '" role="status">' . esc_html( $notes[ $notice ][1] ) . '</p>';
		}
		$error = isset( $_GET['fsbo_error'] ) ? Buyers::error_text( sanitize_key( wp_unslash( $_GET['fsbo_error'] ) ), isset( $_GET['left'] ) ? absint( $_GET['left'] ) : 0 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $error ) {
			$html .= '<p class="fsbo-notice fsbo-notice-error" role="alert">' . esc_html( $error ) . '</p>';
		}

		// A buyer who became a seller (they listed a home) still reads their old conversations here.
		$as_buyer = $user->exists() && ( Buyers::is_buyer( $user ) || self::has_buyer_threads( $user ) );
		if ( ! $as_buyer ) {
			if ( $user->exists() ) {
				$html .= '<p>' . esc_html__( 'Buyer conversations live here. Sellers read theirs in the dashboard inbox.', 'dos-fsbo-core' ) . ' <a href="' . esc_url( Lifecycle::page_url( 'dashboard' ) ) . '">' . esc_html__( 'Go to my dashboard', 'dos-fsbo-core' ) . '</a></p>';
				return $html . '</div>';
			}
			return $html . self::sign_in_html() . '</div>';
		}

		$html .= '<h2 class="fsbo-thread-title">' . esc_html__( 'My messages', 'dos-fsbo-core' ) . '</h2>';
		$html .= '<p class="fsbo-hint">' . esc_html( sprintf( /* translators: %s: email. */ __( 'Signed in as %s.', 'dos-fsbo-core' ), $user->user_email ) ) . ' <a href="' . esc_url( wp_logout_url( Lifecycle::page_url( 'thread' ) ) ) . '">' . esc_html__( 'Sign out', 'dos-fsbo-core' ) . '</a></p>';
		$rows = self::buyer_threads( $user );
		if ( ! $rows ) {
			return $html . '<p class="fsbo-empty">' . esc_html__( 'No conversations yet. Use "Contact the owner" on any listing to start one.', 'dos-fsbo-core' ) . '</p></div>';
		}
		$html .= '<ul class="fsbo-thread-list">';
		foreach ( $rows as $row ) {
			$url   = self::thread_url( self::token_for( $row->id, $row->created ) );
			$html .= '<li><a class="fsbo-thread-item' . ( (int) $row->buyer_unread ? ' is-unread' : '' ) . '" href="' . esc_url( $url ) . '"><strong>' . esc_html( Mailer::address_line( (int) $row->listing_id ) ) . '</strong>';
			$html .= ' <span class="fsbo-preview">' . esc_html( wp_date( 'M j, g:i a', (int) strtotime( $row->last_activity . ' UTC' ) ) ) . '</span>';
			if ( (int) $row->buyer_unread ) {
				$html .= ' <span class="fsbo-unread">' . (int) $row->buyer_unread . '</span>';
			}
			$html .= '</a></li>';
		}
		return $html . '</ul></div>';
	}

	/** Email, then a 6-digit code. Plain forms, so it works without JavaScript. */
	private static function sign_in_html() {
		$action = esc_url( admin_url( 'admin-post.php' ) );
		$step   = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$html   = '<h2 class="fsbo-thread-title">' . esc_html__( 'Sign in to see your messages', 'dos-fsbo-core' ) . '</h2>';
		if ( 'code' === $step ) {
			$pending = isset( $_GET['p'] ) ? sanitize_text_field( wp_unslash( $_GET['p'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$email   = Buyers::pending_email( $pending );
			$html   .= '<p>' . esc_html( '' !== $email ? sprintf( /* translators: %s: email. */ __( 'We sent a 6-digit code to %s. It expires in 10 minutes.', 'dos-fsbo-core' ), $email ) : __( 'Enter the 6-digit code from your email. It expires in 10 minutes.', 'dos-fsbo-core' ) ) . '</p>';
			$html   .= '<form class="fsbo-form" method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_buyer_verify"><input type="hidden" name="p" value="' . esc_attr( $pending ) . '">';
			$html   .= '<p><label for="fsbo-code">' . esc_html__( 'Code', 'dos-fsbo-core' ) . '</label><input id="fsbo-code" class="fsbo-code-input" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>';
			$html   .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Sign in', 'dos-fsbo-core' ) . '</button> <a href="' . esc_url( Lifecycle::page_url( 'thread' ) ) . '">' . esc_html__( 'Use a different email', 'dos-fsbo-core' ) . '</a></p></form>';
			return $html;
		}
		$html .= '<p>' . esc_html__( 'Enter the email you wrote from and we will send you a 6-digit code. No password needed.', 'dos-fsbo-core' ) . '</p>';
		$html .= '<form class="fsbo-form" method="post" action="' . $action . '"><input type="hidden" name="action" value="fsbo_buyer_code">' . Security::honeypot_field();
		$html .= '<p><label for="fsbo-signin-email">' . esc_html__( 'Email', 'dos-fsbo-core' ) . '</label><input id="fsbo-signin-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= Security::turnstile_widget();
		$html .= '<p><button type="submit" class="fsbo-button fsbo-button-primary">' . esc_html__( 'Email me a code', 'dos-fsbo-core' ) . '</button></p></form>';
		return $html;
	}

	private static function notice_code() {
		return isset( $_GET['fsbo_notice'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/** "Lost your link?" form: the buyer's email gets fresh links to their own conversations. */
	private static function lost_link_form() {
		$html  = '<details class="fsbo-forgot"><summary>' . esc_html__( 'Lost your link?', 'dos-fsbo-core' ) . '</summary>';
		$html .= '<form class="fsbo-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="fsbo_thread_lost">' . Security::honeypot_field();
		$html .= '<p><label for="fsbo-lost-email">' . esc_html__( 'The email you wrote from', 'dos-fsbo-core' ) . '</label><input id="fsbo-lost-email" type="email" name="email" autocomplete="email" required></p>';
		$html .= '<p><button type="submit" class="fsbo-button">' . esc_html__( 'Email me my links', 'dos-fsbo-core' ) . '</button></p></form></details>';
		return $html;
	}

	/** Same answer whether or not the address has any conversations. Rate limited per address and per visitor. */
	public static function handle_lost_link() {
		global $wpdb;
		$page = Lifecycle::page_url( 'thread' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$trap  = isset( $_POST[ Security::HONEYPOT ] ) && Security::honeypot_tripped( wp_unslash( $_POST[ Security::HONEYPOT ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! Security::hit( 'lost_ip:' . Security::ip_hash(), 5, HOUR_IN_SECONDS ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'rate', $page ) );
			exit;
		}
		if ( ! $trap && is_email( $email ) && Security::hit( 'lost_email:' . strtolower( $email ), 3, DAY_IN_SECONDS ) ) {
			$table = self::threads_table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE LOWER(buyer_email) = %s ORDER BY last_activity DESC LIMIT 10", strtolower( $email ) ) );
			if ( $rows ) {
				$lines = array( 'Here are the links to your conversations:', '' );
				foreach ( $rows as $row ) {
					$lines[] = Mailer::address_line( (int) $row->listing_id ) . ': ' . self::thread_url( self::token_for( $row->id, $row->created ) );
				}
				$lines[] = '';
				$lines[] = 'Keep these links private. Anyone who has one can read that conversation.';
				Mailer::send( $email, 'Your conversation links', $lines );
			}
		}
		wp_safe_redirect( add_query_arg( 'fsbo_notice', 'lost', $page ) );
		exit;
	}

	/** Buyer reply. The private token is the credential, so there is no session or nonce to expire on a cached page. */
	public static function handle_buyer_reply() {
		$token  = isset( $_POST['t'] ) ? sanitize_text_field( wp_unslash( $_POST['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$thread = self::get_thread_by_token( $token );
		// A held thread has no owner to reply to.
		if ( ! $thread || Held_Messages::is_held( $thread ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		$url  = self::thread_url( $token );
		$body = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === trim( $body ) || mb_strlen( $body ) > 2000 || ! Security::hit( 'thread_reply:' . $thread->id . ':' . Security::ip_hash(), 20, HOUR_IN_SECONDS ) ) {
			wp_safe_redirect( add_query_arg( 'fsbo_notice', 'bad', $url ) );
			exit;
		}
		self::buyer_reply( $thread, $body );
		wp_safe_redirect( add_query_arg( 'fsbo_notice', 'sent', $url ) );
		exit;
	}
}
