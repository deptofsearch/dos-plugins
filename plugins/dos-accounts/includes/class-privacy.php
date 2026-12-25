<?php
/**
 * Export and deletion, for the member's own buttons and for WordPress's privacy tools.
 *
 * @package DOS_Accounts
 */

namespace DOS_Accounts;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	public static function hooks() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/** Everything held about a member: array( 'Group' => array( 'Name' => 'Value' ) ). */
	public static function export( $user ) {
		$visit  = (int) get_user_meta( $user->ID, Members::LAST_VISIT, true );
		$groups = array(
			__( 'Account', 'dos-accounts' ) => array(
				__( 'Email', 'dos-accounts' )      => $user->user_email,
				__( 'First name', 'dos-accounts' ) => Members::first_name( $user ),
				__( 'Joined', 'dos-accounts' )     => $user->user_registered,
				__( 'Last visit', 'dos-accounts' ) => $visit ? gmdate( 'Y-m-d H:i:s', $visit ) : '',
				__( 'Opened from', 'dos-accounts' ) => (string) get_user_meta( $user->ID, Members::FROM, true ),
			),
		);
		$mail   = array();
		foreach ( Lists::all() as $id => $list ) {
			$mail[ $list['label'] ] = Lists::is_on( $user->ID, $id ) ? __( 'On', 'dos-accounts' ) : __( 'Off', 'dos-accounts' );
		}
		global $wpdb;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT list,issue,status,updated FROM ' . Store::mail_table() . ' WHERE user_id=%d ORDER BY id', $user->ID ) ) as $row ) { // phpcs:ignore WordPress.DB
			$mail[ $row->list . ' ' . $row->issue ] = $row->status . ' ' . $row->updated;
		}
		if ( $mail ) {
			$groups[ __( 'Email', 'dos-accounts' ) ] = $mail;
		}
		return (array) apply_filters( 'dos_accounts_export', $groups, $user->ID );
	}

	public static function exporters( $list ) {
		$list['dos-accounts'] = array(
			'exporter_friendly_name' => 'DoS Accounts',
			'callback'               => array( __CLASS__, 'wp_export' ),
		);
		return $list;
	}

	public static function erasers( $list ) {
		$list['dos-accounts'] = array(
			'eraser_friendly_name' => 'DoS Accounts',
			'callback'             => array( __CLASS__, 'wp_erase' ),
		);
		return $list;
	}

	public static function wp_export( $email ) {
		$user = get_user_by( 'email', $email );
		$data = array();
		if ( $user && Members::is_member( $user ) ) {
			foreach ( self::export( $user ) as $group => $rows ) {
				$items = array();
				foreach ( $rows as $name => $value ) {
					$items[] = array(
						'name'  => $name,
						'value' => (string) $value,
					);
				}
				$data[] = array(
					'group_id'    => 'dos-accounts-' . sanitize_title( $group ),
					'group_label' => $group,
					'item_id'     => 'member-' . $user->ID,
					'data'        => $items,
				);
			}
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	public static function wp_erase( $email ) {
		$user = get_user_by( 'email', $email );
		$gone = $user && Members::is_member( $user ) && Members::delete( $user->ID );
		return array(
			'items_removed'  => (bool) $gone,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	public static function policy_text() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'DoS Accounts',
				'<p>' . esc_html__( 'If you open a free account, we keep your email address, your first name if you give it, what you save to your account, your email choices, which button on our site you signed up from and a record of the updates we sent you. We use them only to run your account and send the emails you leave on. We sign you in with a code sent to your email and a cookie that lasts 30 days. You can download or delete everything from your account page at any time, and deletion is immediate.', 'dos-accounts' ) . '</p>'
			);
		}
	}
}
