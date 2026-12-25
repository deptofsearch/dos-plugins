<?php
/**
 * The functions other plugins call. Guard each call with function_exists(), so a site keeps
 * working when DoS Accounts is off.
 *
 * Actions and filters:
 *   dos_accounts_register            action  Register tabs and mail lists here.
 *   dos_accounts_created             action  ( $user_id ) A member account was made.
 *   dos_accounts_signed_in           action  ( $user_id, $context ) $context is what the sign-in form passed.
 *   dos_accounts_delete_user         action  ( $user_id ) Remove everything you hold about this member.
 *   dos_accounts_export              filter  ( $groups, $user_id ) Add array( 'Label' => array( 'Name' => 'Value' ) ).
 *   dos_accounts_report              filter  ( $report, $new_ids, $all_ids ) The owner's weekly report. Rename 'sources', add
 *                                            'sections' (title => array( label => number )), set 'url'. Counts only: it is emailed.
 *   dos_accounts_build_<list>        filter  ( null, $user, $issue ) Return subject, html, text; null skips the member.
 *
 * @package DOS_Accounts
 */

defined( 'ABSPATH' ) || exit;

/**
 * Add a dashboard tab. Its script calls DosAccounts.tab( id, { render: function ( el, ctx ) {} } ).
 *
 * @param string $id   Letters, digits and hyphens; also the URL hash.
 * @param array  $args label, order (default 50), scripts and styles (registered handles).
 */
function dos_accounts_register_tab( $id, array $args ) {
	\DOS_Accounts\Front::register_tab( $id, $args );
}

/**
 * Add a mail list members can turn on and off.
 *
 * @param string $id   Letters, digits and underscores.
 * @param array  $args label, description, default (bool).
 */
function dos_accounts_register_list( $id, array $args ) {
	\DOS_Accounts\Lists::register( $id, $args );
}

/** Queue one issue of a list to every member who has it on. Safe to call twice. False until a mailing address is set. */
function dos_accounts_queue_issue( $list, $issue ) {
	return \DOS_Accounts\Digests::queue( $list, $issue );
}

/** Whether a user (default: the current one) is a member account. Staff never are. */
function dos_accounts_is_member( $user = null ) {
	return \DOS_Accounts\Members::is_member( $user );
}

/** A member's email address. Use this rather than $user->user_email, which is empty when the account belongs to staff. */
function dos_accounts_email( $user ) {
	return \DOS_Accounts\Members::email( $user );
}

/** Save an item for a member. $data replaces what was stored; $limit caps the type (0 = no cap). */
function dos_accounts_save_item( $user_id, $type, $object_id, array $data = array(), $limit = 0 ) {
	return \DOS_Accounts\Store::save( $user_id, $type, $object_id, $data, $limit );
}

function dos_accounts_remove_item( $user_id, $type, $object_id ) {
	return \DOS_Accounts\Store::remove( $user_id, $type, $object_id );
}

/** A member's saved items of one type, oldest first: array( object_id => array( 'data' =>, 'created' => ) ). */
function dos_accounts_items( $user_id, $type ) {
	return \DOS_Accounts\Store::items( $user_id, $type );
}

/** Address of the account page, or the homepage when none is set. */
function dos_accounts_url( $tab = '' ) {
	return \DOS_Accounts\Front::url( $tab );
}

/** The emailed-code sign-in form, safe on cached pages. $context reaches dos_accounts_signed_in. */
function dos_accounts_sign_in_form( array $args = array() ) {
	return \DOS_Accounts\Front::sign_in_form( $args );
}
