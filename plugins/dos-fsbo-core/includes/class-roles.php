<?php
/**
 * The seller role, its capabilities, wp-admin lockout, media ownership and
 * the closing of username enumeration routes.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Roles {

	const SELLER = 'fsbo_seller';

	public static function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'keep_sellers_out_of_admin' ) );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 10, 3 );

		// Media: sellers only ever see and remove what they uploaded.
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'own_attachments_only' ) );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'own_attachments_only' ) );
		add_filter( 'map_meta_cap', array( __CLASS__, 'attachment_ownership' ), 10, 4 );
		add_filter( 'upload_mimes', array( __CLASS__, 'seller_mimes' ), 99 );

		// Username enumeration.
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'drop_users_sitemap' ), 10, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'block_author_archives' ), 0 );
		add_filter( 'rest_endpoints', array( __CLASS__, 'hide_user_routes' ) );
		add_filter( 'login_errors', array( __CLASS__, 'generic_login_error' ) );
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'oembed_response_data', array( __CLASS__, 'oembed_author' ), 10, 2 );
	}

	public static function listing_cap_names() {
		return array(
			'edit_fsbo_listing',
			'read_fsbo_listing',
			'delete_fsbo_listing',
			'edit_fsbo_listings',
			'edit_others_fsbo_listings',
			'publish_fsbo_listings',
			'read_private_fsbo_listings',
			'delete_fsbo_listings',
			'delete_private_fsbo_listings',
			'delete_published_fsbo_listings',
			'delete_others_fsbo_listings',
			'edit_private_fsbo_listings',
			'edit_published_fsbo_listings',
		);
	}

	public static function seller_caps() {
		return array(
			'read'                         => true,
			'upload_files'                 => true,
			'edit_fsbo_listings'           => true,
			'edit_published_fsbo_listings' => true,
			'delete_fsbo_listings'         => true,
		);
	}

	/** Add the roles and give administrators every listing capability. */
	public static function install() {
		Buyers::install();
		$role = get_role( self::SELLER );
		if ( ! $role ) {
			add_role( self::SELLER, __( 'Seller', 'dos-fsbo-core' ), self::seller_caps() );
		} else {
			foreach ( self::seller_caps() as $cap => $grant ) {
				$role->add_cap( $cap, $grant );
			}
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::listing_cap_names() as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}

	public static function uninstall() {
		remove_role( self::SELLER );
		Buyers::uninstall();
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( self::listing_cap_names() as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}

	/** True for sellers who are not also site staff. */
	public static function is_seller( $user = null ) {
		$user = $user ? $user : wp_get_current_user();
		return $user && $user->exists() && in_array( self::SELLER, (array) $user->roles, true ) && ! user_can( $user, 'edit_others_fsbo_listings' );
	}

	public static function keep_sellers_out_of_admin() {
		if ( ! is_user_logged_in() || ! self::is_seller() ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			return;
		}
		// Plugin form handlers post to admin-post.php.
		global $pagenow;
		if ( 'admin-post.php' === $pagenow ) {
			return;
		}
		wp_safe_redirect( Lifecycle::page_url( 'dashboard' ) );
		exit;
	}

	public static function hide_admin_bar( $show ) {
		return self::is_seller() ? false : $show;
	}

	public static function login_redirect( $redirect_to, $requested, $user ) {
		if ( $user instanceof \WP_User && self::is_seller( $user ) ) {
			return Lifecycle::page_url( 'dashboard' );
		}
		return $redirect_to;
	}

	public static function own_attachments_only( $args ) {
		if ( self::is_seller() ) {
			$args['author'] = get_current_user_id();
		}
		return $args;
	}

	/** A seller can edit or delete an attachment only if they uploaded it. */
	public static function attachment_ownership( $caps, $cap, $user_id, $args ) {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( (int) $args[0] );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return $caps;
		}
		$user = get_userdata( $user_id );
		if ( $user && self::is_seller( $user ) && (int) $post->post_author !== (int) $user_id ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/** Sellers can upload photos only: no PDFs, no documents. */
	public static function seller_mimes( $mimes ) {
		if ( ! self::is_seller() ) {
			return $mimes;
		}
		return array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
		);
	}

	public static function drop_users_sitemap( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	/** ?author=N and /author/name/ both reveal login names to visitors. */
	public static function block_author_archives() {
		$asked = isset( $_GET['author'] ) || isset( $_GET['author_name'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ( $asked || is_author() ) && ! current_user_can( 'list_users' ) ) {
			wp_safe_redirect( home_url( '/' ), 301 );
			exit;
		}
	}

	public static function hide_user_routes( $endpoints ) {
		if ( ! current_user_can( 'list_users' ) ) {
			unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
		}
		return $endpoints;
	}

	/** oEmbed would otherwise name the seller and link to their author page. */
	public static function oembed_author( $data, $post ) {
		if ( $post && Data_Model::POST_TYPE === $post->post_type ) {
			$data['author_name'] = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			$data['author_url']  = home_url( '/' );
		}
		return $data;
	}

	/** wp-login.php says the same thing for a wrong user name and a wrong password. */
	public static function generic_login_error( $error ) {
		global $errors;
		if ( is_wp_error( $errors ) && ( $errors->get_error_code() === 'invalid_username' || $errors->get_error_code() === 'incorrect_password' || $errors->get_error_code() === 'invalid_email' || $errors->get_error_code() === 'invalidcombo' || $errors->get_error_code() === 'fsbo_locked' ) ) {
			return __( '<strong>Error:</strong> The username or password is incorrect.', 'dos-fsbo-core' );
		}
		return $error;
	}
}
