<?php
/**
 * Two tables: saved items (any plugin's follows, favorites and homes) and the member mail queue,
 * which doubles as the send log.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Store {

	const DB_VERSION = '1';
	const DB_OPTION  = 'dos_accounts_db';

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'deleted_user', array( __CLASS__, 'forget' ) );
	}

	public static function saved_table() {
		global $wpdb;
		return $wpdb->prefix . 'dos_accounts_saved';
	}

	public static function mail_table() {
		global $wpdb;
		return $wpdb->prefix . 'dos_accounts_mail';
	}

	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( self::DB_OPTION ) ) {
			self::install();
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$saved   = self::saved_table();
		$mail    = self::mail_table();
		dbDelta(
			"CREATE TABLE $saved (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			item_type varchar(32) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			data longtext NOT NULL,
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY one_each (user_id,item_type,object_id),
			KEY by_object (item_type,object_id)
			) $charset;"
		);
		dbDelta(
			"CREATE TABLE $mail (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			list varchar(32) NOT NULL,
			issue varchar(32) NOT NULL,
			status varchar(12) NOT NULL,
			tries tinyint(3) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY one_issue (user_id,list,issue),
			KEY by_status (status,id)
			) $charset;"
		);
		Members::add_role();
		// Only mark it done when both tables are really there, so a failed install is tried again.
		foreach ( array( $saved, $mail ) as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return;
			}
		}
		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/** Run $fn while holding a per-member lock, so parallel requests can't slip past a limit. */
	public static function locked( $user_id, callable $fn ) {
		global $wpdb;
		$name = substr( 'dos_acct_' . md5( DB_NAME . $wpdb->prefix ) . '_' . (int) $user_id, 0, 64 );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return new \WP_Error( 'dos_busy', __( 'Please try that again.', 'dos-accounts' ), array( 'status' => 409 ) );
		}
		try {
			return $fn();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		// phpcs:enable
	}

	/**
	 * @return true|\WP_Error dos_limit when the member already has $limit items of this type.
	 */
	public static function save( $user_id, $type, $object_id, array $data, $limit = 0 ) {
		return self::locked(
			$user_id,
			static function () use ( $user_id, $type, $object_id, $data, $limit ) {
				global $wpdb;
				$items = self::items( $user_id, $type );
				if ( ! isset( $items[ (int) $object_id ] ) && $limit > 0 && count( $items ) >= $limit ) {
					/* translators: %d: how many items may be saved. */
					return new \WP_Error( 'dos_limit', sprintf( __( 'You can save up to %d.', 'dos-accounts' ), $limit ), array( 'status' => 409 ) );
				}
				$ok = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						'INSERT INTO ' . self::saved_table() . ' (user_id,item_type,object_id,data,created) VALUES (%d,%s,%d,%s,%s) ON DUPLICATE KEY UPDATE data=VALUES(data)', // phpcs:ignore WordPress.DB.PreparedSQL
						$user_id,
						$type,
						$object_id,
						wp_json_encode( $data ),
						gmdate( 'Y-m-d H:i:s' )
					)
				);
				return false === $ok ? new \WP_Error( 'dos_db', __( 'That could not be saved. Please try again.', 'dos-accounts' ), array( 'status' => 500 ) ) : true;
			}
		);
	}

	public static function remove( $user_id, $type, $object_id ) {
		global $wpdb;
		return (bool) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::saved_table(),
			array(
				'user_id'   => (int) $user_id,
				'item_type' => $type,
				'object_id' => (int) $object_id,
			),
			array( '%d', '%s', '%d' )
		);
	}

	public static function items( $user_id, $type ) {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT object_id,data,created FROM ' . self::saved_table() . ' WHERE user_id=%d AND item_type=%s ORDER BY id', $user_id, $type ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$data                          = json_decode( $row->data, true );
			$out[ (int) $row->object_id ] = array(
				'data'    => is_array( $data ) ? $data : array(),
				'created' => $row->created,
			);
		}
		return $out;
	}

	/** Runs for every deleted user, however the account was removed. */
	public static function forget( $user_id ) {
		global $wpdb;
		$wpdb->delete( self::saved_table(), array( 'user_id' => (int) $user_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::mail_table(), array( 'user_id' => (int) $user_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
