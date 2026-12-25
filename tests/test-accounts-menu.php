<?php
/**
 * The header menu: both versions are in every page, typed words win over a plugin's, and it stays
 * off until it is set up.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['opt'] = $GLOBALS['filters'] = array();
	function __( $s ) { return $s; }
	function esc_html__( $s ) { return $s; }
	function esc_html( $s ) { return htmlspecialchars( $s ); }
	function esc_url( $s ) { return $s; }
	function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
	function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
	function get_post_status( $id ) { return 7 === $id ? 'publish' : false; }
	function get_permalink() { return 'https://example.com/my-account/'; }
	function home_url( $p ) { return 'https://example.com' . $p; }
	function sanitize_title( $s ) { return $s; }
	function apply_filters( $tag, $v ) { return isset( $GLOBALS['filters'][ $tag ] ) ? $GLOBALS['filters'][ $tag ]( $v ) : $v; }
}

namespace DOS_Accounts {
	$inc = dirname( __DIR__ ) . '/plugins/';
	require $inc . 'dos-accounts/includes/class-settings.php';
	require $inc . 'dos-accounts/includes/class-front.php';
	require $inc . 'dos-revnm-members/includes/class-track-box.php';

	$pass = 0;
	$fail = 0;
	$is   = static function ( $name, $got, $want ) use ( &$pass, &$fail ) {
		if ( $got === $want ) {
			++$pass;
			return;
		}
		++$fail;
		fwrite( STDERR, "  FAIL  $name: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n" );
	};
	$main = (object) array( 'theme_location' => 'main' );
	$set  = static function ( $o ) { $GLOBALS['opt'][ Settings::OPTION ] = $o; };

	$is( 'off until it is set up', Front::menu_item( '<li>', $main ), '<li>' );
	$set( array( 'menu_location' => 'main', 'page_id' => 8 ) );
	$is( 'off without a published account page', Front::menu_item( '<li>', $main ), '<li>' );
	$set( array( 'menu_location' => 'main', 'page_id' => 7 ) );
	$is( 'other menus are left alone', Front::menu_item( '<li>', (object) array( 'theme_location' => 'footer' ) ), '<li>' );
	$html = Front::menu_item( '', $main );
	$is( 'on its own: sign in, my account, no sign-up button', array( substr_count( $html, 'dos-acct-menu--out' ), substr_count( $html, 'My account' ), strpos( $html, 'dos-acct-menu--cta' ) ), array( 1, 1, false ) );

	Front::register_tab( 'homes', array( 'label' => 'My homes' ) );
	$GLOBALS['filters']['dos_accounts_menu'] = array( 'REVNM_Members\Track_Box', 'menu' );
	$html = Front::menu_item( '', $main );
	$is( 'the button opens the homes tab and names itself', false !== strpos( $html, 'data-dos-from="header" href="https://example.com/my-account/#homes"><span class="dos-acct-menu__btn">Track my home<' ), true );
	$is( 'members get every tab and sign out', array( substr_count( $html, 'my-account/#account"' ), substr_count( $html, 'data-dos-signout' ) ), array( 1, 1 ) );
	$set( array( 'menu_location' => 'main', 'page_id' => 7, 'menu_label' => 'Dash & co', 'menu_button' => 'Join' ) );
	$html = Front::menu_item( '', $main );
	$is( 'typed words win, escaped', array( strpos( $html, 'Track my home' ), substr_count( $html, 'Dash &amp; co' ), substr_count( $html, '>Join<' ) ), array( false, 1, 1 ) );

	// Themify files its finished menu under the arguments: they must change when our part does.
	$args = array( 'theme_location' => 'main' );
	$join = Front::menu_args( $args );
	$is( 'same menu, same mark', Front::menu_args( $join ), $join );
	$set( array( 'menu_location' => 'main', 'page_id' => 7, 'menu_button' => 'Start' ) );
	$is( 'new words, new mark', Front::menu_args( $args ) === $join, false );
	$is( 'other menus keep their arguments', Front::menu_args( array( 'theme_location' => 'footer' ) ), array( 'theme_location' => 'footer' ) );
	$set( array() );
	$is( 'and so does this one when it is off', Front::menu_args( $args ), $args );

	echo "$pass passed, $fail failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
