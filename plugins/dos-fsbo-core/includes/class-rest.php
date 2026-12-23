<?php
/**
 * REST routes under fsbo/v1. Cookie auth with the wp_rest nonce for sellers
 * and admins; the inquiry route is public and guarded by rate limits.
 *
 * Every owner route checks that the post is an fsbo_listing and that the
 * caller may edit that exact post.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Rest {

	const NAMESPACE_V1 = 'fsbo/v1';
	const MAX_LISTINGS = 20;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'block_wp_v2_writes' ), 10, 2 );
	}

	public static function register_routes() {
		$id = '(?P<id>\d+)';

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/news-cities',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Dashboard::class, 'rest_news_cities' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/listings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'list_mine' ),
					'permission_callback' => array( __CLASS__, 'can_sell' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => array( __CLASS__, 'can_sell' ),
					'args'                => Fields::rest_args(),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}",
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'read' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( __CLASS__, 'update' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
					'args'                => Fields::rest_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'delete' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/status",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'change_status' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
				'args'                => array(
					'action' => array(
						'description' => 'One of: ' . implode( ', ', array_keys( Repository::TRANSITIONS ) ) . '.',
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/activity",
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( Activity::class, 'rest_list' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( Activity::class, 'rest_create' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/activity/(?P<entry>\d+)",
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( Activity::class, 'rest_update' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( Activity::class, 'rest_delete' ),
					'permission_callback' => array( __CLASS__, 'is_owner' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/show-activity",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Activity::class, 'rest_toggle' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/agent-card",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Agent_Requests::class, 'rest_card' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/agent-request",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Agent_Requests::class, 'rest_request' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/agent-request',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Agent_Requests::class, 'rest_seller_request' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/analysis",
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( Value::class, 'rest_owner_analysis' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/photos",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'upload_photo' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/photos/placeholder",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'add_placeholder' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/photos/order",
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( __CLASS__, 'reorder_photos' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
				'args'                => array(
					'order' => array(
						'description' => 'All current photo IDs in the new order.',
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/my/listings/{$id}/photos/(?P<att>\d+)",
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( __CLASS__, 'delete_photo' ),
				'permission_callback' => array( __CLASS__, 'is_owner' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/messages',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'inbox' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/messages/(?P<thread>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'read_thread' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/messages/(?P<thread>\d+)/reply',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'reply' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
				'args'                => array(
					'body' => array(
						'description' => 'Reply text, up to 2,000 characters.',
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/my/verification/resend',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'resend_verification' ),
				'permission_callback' => array( __CLASS__, 'can_sell' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/listings/{$id}/inquiries",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'inquire' ),
				// Public by design: buyers have no account. Guarded in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'name'    => array( 'type' => 'string', 'description' => 'Buyer name. Not needed when signed in.' ),
					'email'   => array( 'type' => 'string', 'description' => 'Buyer email. Not needed when signed in. Never shown to the seller.' ),
					'phone'   => array( 'type' => 'string', 'description' => 'Optional. Never shown to the seller.' ),
					'message' => array( 'type' => 'string', 'required' => true, 'description' => 'Message, 10 to 2,000 characters.' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/listings/{$id}/inquiries/confirm",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'confirm_inquiry' ),
				// Public: the emailed code (bound to this browser) is the credential.
				'permission_callback' => '__return_true',
				'args'                => array(
					'pending' => array( 'type' => 'string', 'required' => true, 'description' => 'ID returned by the inquiry step.' ),
					'code'    => array( 'type' => 'string', 'required' => true, 'description' => 'The 6-digit code from the email.' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/listings/{$id}/reports",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'report' ),
				// Public by design: anyone can flag a listing. Guarded in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'reason'  => array( 'type' => 'string', 'required' => true, 'description' => 'One of Repository::report_reasons() keys.' ),
					'details' => array( 'type' => 'string', 'description' => 'What is wrong, up to 1,000 characters.' ),
					'email'   => array( 'type' => 'string', 'description' => 'Optional, for follow-up. Never shown publicly.' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/listings/{$id}/view",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'view' ),
				// Public beacon from the listing page; cached pages can't count in PHP. Guarded in the callback.
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			"/admin/listings/{$id}/review",
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'review' ),
				'permission_callback' => array( __CLASS__, 'can_review' ),
				'args'                => array(
					'decision' => array(
						'type'     => 'string',
						'enum'     => array( 'approve', 'reject' ),
						'required' => true,
					),
					'reason'   => array(
						'type'        => 'string',
						'description' => 'Required for reject; emailed to the seller.',
					),
				),
			)
		);
	}

	/** Page-view beacon. Always answers ok so nothing reveals whether the hit counted. */
	public static function view( \WP_REST_Request $request ) {
		Repository::record_view( (int) $request['id'] );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/* ---------- Permissions ---------- */

	public static function can_sell() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'fsbo_not_logged_in', __( 'Log in to continue.', 'dos-fsbo-core' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_fsbo_listings' ) ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'This account cannot manage listings.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** Logged in, the post is a listing, and the caller may edit this exact post. */
	public static function is_owner( \WP_REST_Request $request ) {
		$can = self::can_sell();
		if ( true !== $can ) {
			return $can;
		}
		$post = Repository::listing( $request['id'] );
		if ( ! $post || 'trash' === $post->post_status ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Listing not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || ( (int) $post->post_author !== get_current_user_id() && ! current_user_can( 'edit_others_fsbo_listings' ) ) ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'That listing belongs to another account.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function can_review() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'fsbo_not_logged_in', __( 'Log in to continue.', 'dos-fsbo-core' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'publish_fsbo_listings' ) ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only moderators can review listings.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * wp/v2 would let a seller set a status or system meta directly, or upload without the photo checks.
	 * Sellers write only through fsbo/v1.
	 */
	public static function block_wp_v2_writes( $result, $request ) {
		if ( null !== $result || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return $result;
		}
		$route = $request->get_route();
		$deny  = false;
		if ( preg_match( '#^/wp/v2/listings(/|$)#', $route ) && ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			$deny = true;
		}
		if ( preg_match( '#^/wp/v2/media(/|$)#', $route ) && Roles::is_seller() ) {
			$deny = true;
		}
		// A buyer's email is the identity proven by a code: it cannot be changed through users/me
		// (or anything else under /users), or one buyer could move onto someone else's address.
		if ( preg_match( '#^/wp/v2/users(/|$)#', $route ) && Buyers::is_buyer() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Buyer accounts cannot be changed here.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( $deny ) {
			return new \WP_Error( 'fsbo_use_dashboard', __( 'Manage listings from your seller dashboard.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		return $result;
	}

	/* ---------- Listing routes ---------- */

	public static function list_mine() {
		$posts = Repository::owner_posts( get_current_user_id() );
		$out   = array();
		foreach ( $posts as $post ) {
			$out[] = Repository::owner_view( $post );
		}
		return rest_ensure_response(
			array(
				'listings' => $out,
				'agent'    => Agent_Requests::seller_state( get_current_user_id(), $posts ),
			)
		);
	}

	public static function read( \WP_REST_Request $request ) {
		return rest_ensure_response( Repository::owner_view( get_post( (int) $request['id'] ) ) );
	}

	public static function create( \WP_REST_Request $request ) {
		$post_id = Repository::create_draft( get_current_user_id(), self::body( $request ) );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$response = rest_ensure_response( Repository::owner_view( get_post( $post_id ) ) );
		$response->set_status( 201 );
		return $response;
	}

	public static function update( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! in_array( $post->post_status, Repository::EDITABLE, true ) ) {
			return new \WP_Error( 'fsbo_not_editable', __( 'This listing can no longer be edited.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$body = self::body( $request );
		// The seller's switch for the Zillow link: the seller only, and not part of the field list.
		$hide_given = array_key_exists( 'hide_zillow_link', $body );
		if ( $hide_given && (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can change this.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		$clean = self::clean_input( $body, true );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		// A live listing's address is what replaces a Zillow twin, so a seller can't move it: they ask us instead.
		if ( in_array( $post->post_status, Zillow::BLOCKING, true ) && ! current_user_can( 'edit_others_fsbo_listings' ) ) {
			foreach ( array( 'street', 'unit', 'zip', 'city' ) as $name ) {
				if ( isset( $clean['values'][ $name ] ) && (string) $clean['values'][ $name ] !== (string) Repository::get_field( $post->ID, $name ) ) {
					return new \WP_Error( 'fsbo_address_locked', __( 'To change the address of a live listing, contact us.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
				}
			}
		}

		$old_price = (int) Repository::get_field( $post->ID, 'price' );

		$update = array( 'ID' => $post->ID );
		if ( null !== $clean['title'] ) {
			$update['post_title'] = $clean['title'];
		}
		if ( null !== $clean['description'] ) {
			$update['post_content'] = $clean['description'];
		}
		if ( count( $update ) > 1 ) {
			$done = wp_update_post( $update, true );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		Repository::save_fields( $post->ID, $clean['values'] );
		if ( $hide_given ) {
			$hide = rest_sanitize_boolean( $body['hide_zillow_link'] );
			if ( $hide !== (bool) get_post_meta( $post->ID, Zillow::HIDE_LINK, true ) ) {
				if ( $hide ) {
					update_post_meta( $post->ID, Zillow::HIDE_LINK, 1 );
				} else {
					delete_post_meta( $post->ID, Zillow::HIDE_LINK );
				}
				if ( in_array( $post->post_status, Data_Model::live_statuses(), true ) ) {
					Activity::purge( get_post( $post->ID ) );
				}
			}
		}

		if ( isset( $clean['values']['price'] ) && (int) $clean['values']['price'] !== $old_price ) {
			Repository::notify_live_change( get_post( $post->ID ), 'price' );
		}
		return rest_ensure_response( Repository::owner_view( get_post( $post->ID ) ) );
	}

	public static function delete( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! in_array( $post->post_status, Repository::DELETABLE, true ) ) {
			return new \WP_Error( 'fsbo_not_deletable', __( 'Only a draft or a rejected listing can be deleted. Withdraw, pause or mark a listing sold instead.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		wp_delete_post( $post->ID, true );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	public static function change_status( \WP_REST_Request $request ) {
		$post   = get_post( (int) $request['id'] );
		$action = sanitize_key( (string) $request['action'] );
		$result = Repository::transition( $post, $action );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( Repository::owner_view( $result ) );
	}

	/* ---------- Photos ---------- */

	public static function upload_photo( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! in_array( $post->post_status, Repository::EDITABLE, true ) ) {
			return new \WP_Error( 'fsbo_not_editable', __( 'This listing can no longer be edited.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$files = $request->get_file_params();
		$added = Photos::add( $post, isset( $files['file'] ) ? $files['file'] : null );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		// A real photo replaces the placeholder: the placeholder goes, and the real photo becomes the cover.
		if ( ! Photos::is_placeholder( $added ) ) {
			Photos::drop_placeholders( $post );
		}
		Repository::notify_live_change( $post, 'photos' );
		$response = rest_ensure_response(
			array(
				'photo_id' => $added,
				'photos'   => Repository::photos( $post->ID ),
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/** POST my/listings/{id}/photos/placeholder: an empty listing gets its own copy of the placeholder image. */
	public static function add_placeholder( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( (int) $post->post_author !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_forbidden', __( 'Only the seller can add photos to this listing.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $post->post_status, Repository::EDITABLE, true ) ) {
			return new \WP_Error( 'fsbo_not_editable', __( 'This listing can no longer be edited.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$added = Photos::add_placeholder( $post );
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		Repository::notify_live_change( $post, 'photos' );
		$response = rest_ensure_response(
			array(
				'photo_id' => $added,
				'photos'   => Repository::photos( $post->ID ),
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	public static function delete_photo( \WP_REST_Request $request ) {
		$post = get_post( (int) $request['id'] );
		if ( ! in_array( $post->post_status, Repository::EDITABLE, true ) ) {
			return new \WP_Error( 'fsbo_not_editable', __( 'This listing can no longer be edited.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$removed = Photos::remove( $post, (int) $request['att'] );
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		Repository::notify_live_change( $post, 'photos' );
		return rest_ensure_response( array( 'photos' => Repository::photos( $post->ID ) ) );
	}

	public static function reorder_photos( \WP_REST_Request $request ) {
		$post    = get_post( (int) $request['id'] );
		$order   = array_map( 'absint', (array) $request['order'] );
		$current = Repository::photo_ids( $post->ID );
		$a       = $order;
		$b       = $current;
		sort( $a );
		sort( $b );
		if ( $a !== $b ) {
			return new \WP_Error( 'fsbo_bad_order', __( 'The new order must list exactly the photos on this listing.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		Repository::set_photo_ids( $post->ID, $order );
		return rest_ensure_response( array( 'photos' => Repository::photos( $post->ID ) ) );
	}

	/* ---------- Messages ---------- */

	public static function inbox() {
		return rest_ensure_response( Messages::inbox( get_current_user_id() ) );
	}

	/** A seller's own thread, or a 404 that looks the same as a missing one. */
	private static function seller_thread( $thread_id ) {
		$thread = Messages::get_thread( (int) $thread_id );
		if ( ! $thread || (int) $thread->seller_id !== get_current_user_id() ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Conversation not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		return $thread;
	}

	public static function read_thread( \WP_REST_Request $request ) {
		$thread = self::seller_thread( $request['thread'] );
		if ( is_wp_error( $thread ) ) {
			return $thread;
		}
		Messages::mark_seller_read( $thread->id );
		$messages = array();
		foreach ( Messages::get_messages( (int) $thread->id ) as $row ) {
			$messages[] = array(
				'id'         => (int) $row->id,
				'sender'     => $row->sender,
				'body'       => $row->body,
				'created_ts' => (int) strtotime( $row->created . ' UTC' ),
			);
		}
		$view           = Messages::seller_thread_view( $thread );
		$view['unread'] = 0;
		return rest_ensure_response(
			array(
				'thread'   => $view,
				'messages' => $messages,
			)
		);
	}

	public static function reply( \WP_REST_Request $request ) {
		$thread = self::seller_thread( $request['thread'] );
		if ( is_wp_error( $thread ) ) {
			return $thread;
		}
		$body = sanitize_textarea_field( (string) $request['body'] );
		if ( '' === trim( $body ) || mb_strlen( $body ) > 2000 ) {
			return new \WP_Error( 'fsbo_bad_message', __( 'Write a reply of up to 2,000 characters.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( ! Security::hit( 'seller_reply:' . get_current_user_id(), 60, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Slow down a little and try again soon.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		Messages::seller_reply( $thread, $body );
		return self::read_thread( $request );
	}

	public static function resend_verification() {
		$user_id = get_current_user_id();
		if ( Accounts::is_verified( $user_id ) ) {
			return rest_ensure_response( array( 'verified' => true ) );
		}
		if ( ! Security::hit( 'resend:' . $user_id, 3, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Please wait before asking for another confirmation email.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		Accounts::send_verification( $user_id );
		return rest_ensure_response( array( 'sent' => true ) );
	}

	/**
	 * A buyer's first message. The seller sees the name and message; the buyer's
	 * email and phone stay in the database and are used only for the buyer's own emails.
	 */
	public static function inquire( \WP_REST_Request $request ) {
		$listing = Repository::listing( $request['id'] );
		// A Zillow home has no seller here: its messages are held (see Held_Messages), when that is switched on.
		if ( ! $listing || ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) || ( Zillow::is_zillow( $listing ) && ! Held_Messages::accepts( $listing ) ) ) {
			return new \WP_Error( 'fsbo_not_found', __( 'This listing is not available.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}

		$params = $request->get_params();
		// A filled honeypot gets the same "check your email" answer; nothing is stored or sent.
		if ( isset( $params[ Security::HONEYPOT ] ) && Security::honeypot_tripped( $params[ Security::HONEYPOT ] ) ) {
			$fake = rest_ensure_response(
				array(
					'needCode' => true,
					'pending'  => wp_generate_password( 32, false ),
					'confirm'  => rest_url( self::NAMESPACE_V1 . '/listings/' . (int) $listing->ID . '/inquiries/confirm' ),
					/* translators: %s: email address. */
					'message'  => sprintf( self::code_text( $listing ), isset( $params['email'] ) && is_scalar( $params['email'] ) ? sanitize_email( (string) $params['email'] ) : '' ),
				)
			);
			$fake->set_status( 202 );
			return $fake;
		}
		$token = isset( $params['cf-turnstile-response'] ) && is_string( $params['cf-turnstile-response'] ) ? $params['cf-turnstile-response'] : '';
		if ( ! Security::turnstile_ok( $token ) ) {
			return new \WP_Error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}
		if ( ! Security::hit( 'inquiry_ip:' . Security::ip_hash(), 5, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'You have sent several messages recently. Please try again later.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}

		$sender  = Buyers::verified_sender();
		$name    = isset( $params['name'] ) && is_scalar( $params['name'] ) ? mb_substr( sanitize_text_field( (string) $params['name'] ), 0, 100 ) : '';
		$email   = isset( $params['email'] ) && is_scalar( $params['email'] ) ? sanitize_email( (string) $params['email'] ) : '';
		$phone   = isset( $params['phone'] ) && is_scalar( $params['phone'] ) ? trim( preg_replace( '/[^0-9+()\-. ]/', '', (string) $params['phone'] ) ) : '';
		$message = isset( $params['message'] ) && is_scalar( $params['message'] ) ? sanitize_textarea_field( (string) $params['message'] ) : '';
		if ( $sender ) {
			// Signed in with a verified email: the account's name and address are used.
			$name  = '' !== $name ? $name : $sender->display_name;
			$email = $sender->user_email;
		}
		if ( $sender && ! Zillow::is_zillow( $listing ) && (int) $sender->ID === (int) $listing->post_author ) {
			return new \WP_Error( 'fsbo_own_listing', __( 'This is your own listing.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}

		if ( '' === $name ) {
			return new \WP_Error( 'fsbo_bad_name', __( 'Enter your name.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'fsbo_bad_email', __( 'Enter a valid email address.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( '' !== $phone && ( strlen( $phone ) < 7 || strlen( $phone ) > 30 ) ) {
			return new \WP_Error( 'fsbo_bad_phone', __( 'Enter a valid phone number or leave it blank.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $message ) < 10 || mb_strlen( $message ) > 2000 ) {
			return new \WP_Error( 'fsbo_bad_message', __( 'Write a message of 10 to 2,000 characters.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$buyer = array(
			'name'    => $name,
			'email'   => $email,
			'phone'   => $phone,
			'message' => $message,
		);
		if ( $sender ) {
			$buyer['user_id'] = (int) $sender->ID;
			return self::send_inquiry( $listing, $buyer );
		}

		// Not signed in: prove the email first. The message waits with the code.
		$pending = Buyers::start( $email, 'message', $buyer + array( 'listing_id' => (int) $listing->ID ) );
		if ( is_wp_error( $pending ) ) {
			return $pending;
		}
		$response = rest_ensure_response(
			array(
				'needCode' => true,
				'pending'  => $pending,
				'confirm'  => rest_url( self::NAMESPACE_V1 . '/listings/' . (int) $listing->ID . '/inquiries/confirm' ),
				/* translators: %s: email address. */
				'message'  => sprintf( self::code_text( $listing ), $email ),
			)
		);
		$response->set_status( 202 );
		return $response;
	}

	/** Step two for visitors who are not signed in: the emailed code sends the waiting message. */
	public static function confirm_inquiry( \WP_REST_Request $request ) {
		$listing = Repository::listing( $request['id'] );
		if ( ! $listing || ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) || ( Zillow::is_zillow( $listing ) && ! Held_Messages::accepts( $listing ) ) ) {
			return new \WP_Error( 'fsbo_not_found', __( 'This listing is not available.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		if ( ! Security::hit( 'code_try_ip:' . Security::ip_hash(), 20, HOUR_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Too many tries. Please wait a few minutes.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		$entry = Buyers::verify( (string) $request['pending'], (string) $request['code'] );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		if ( 'message' !== $entry['purpose'] || (int) $entry['payload']['listing_id'] !== (int) $listing->ID ) {
			return new \WP_Error( 'fsbo_code_expired', __( 'That code is for something else. Ask for a new one.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$account = Buyers::account_for( $entry['email'], $entry['payload']['name'] );
		$buyer   = $entry['payload'];
		unset( $buyer['listing_id'] );
		$buyer['email']   = $entry['email'];
		$buyer['user_id'] = $account['user_id'];
		return self::send_inquiry( $listing, $buyer, $account['signed_in'] );
	}

	/** "We sent a code to %s": a message for a Zillow home is saved, not sent. */
	private static function code_text( $listing ) {
		return Zillow::is_zillow( $listing )
			/* translators: %s: email address. */
			? __( 'We sent a 6-digit code to %s. Enter it below to save your message. It expires in 10 minutes.', 'dos-fsbo-core' )
			/* translators: %s: email address. */
			: __( 'We sent a 6-digit code to %s. Enter it below to send your message. It expires in 10 minutes.', 'dos-fsbo-core' );
	}

	private static function send_inquiry( $listing, array $buyer, $signed_in = true ) {
		$held = Zillow::is_zillow( $listing );
		// Counted only for proven addresses, so nobody can use up a real buyer's allowance.
		if ( ! Security::hit( 'inquiry_email:' . $listing->ID . ':' . strtolower( $buyer['email'] ), 3, DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', $held ? __( 'You have already left several messages about this home today.', 'dos-fsbo-core' ) : __( 'You have already written to this owner several times today. They will reply by email.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}
		$created = Messages::create_thread( $listing, $buyer );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( $held ) {
			$message = __( "Saved. The owner hasn't received it: we'll email you if they list this home here. To reach them now, use the phone number on Zillow.", 'dos-fsbo-core' );
		} else {
			$message = $signed_in
				? __( 'Sent. The owner will reply through the site, and you will get their answer by email and on your messages page.', 'dos-fsbo-core' )
				: __( 'Sent. The owner will reply through the site, and you will get their answer by email.', 'dos-fsbo-core' );
		}
		$response = rest_ensure_response(
			array(
				'sent'        => true,
				'signedIn'    => (bool) $signed_in,
				'messagesUrl' => Lifecycle::page_url( 'thread' ),
				'message'     => $message,
			)
		);
		$response->set_status( 201 );
		return $response;
	}

	/** A visitor's report on a live listing: stored on the listing and emailed to the site owner. */
	public static function report( \WP_REST_Request $request ) {
		$listing = Repository::listing( $request['id'] );
		if ( ! $listing || ! in_array( $listing->post_status, Data_Model::live_statuses(), true ) ) {
			return new \WP_Error( 'fsbo_not_found', __( 'This listing is not available.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		$params = $request->get_params();
		$thanks = array( 'sent' => true, 'message' => __( 'Thank you. Your report was sent, and the listing will be checked.', 'dos-fsbo-core' ) );

		if ( isset( $params[ Security::HONEYPOT ] ) && Security::honeypot_tripped( $params[ Security::HONEYPOT ] ) ) {
			return rest_ensure_response( $thanks );
		}
		$token = isset( $params['cf-turnstile-response'] ) && is_string( $params['cf-turnstile-response'] ) ? $params['cf-turnstile-response'] : '';
		if ( ! Security::turnstile_ok( $token ) ) {
			return new \WP_Error( 'fsbo_bot', __( 'We could not verify you are human. Please try again.', 'dos-fsbo-core' ), array( 'status' => 403 ) );
		}

		$reasons = Repository::report_reasons();
		$reason  = isset( $params['reason'] ) && is_string( $params['reason'] ) ? sanitize_key( $params['reason'] ) : '';
		$details = isset( $params['details'] ) && is_scalar( $params['details'] ) ? mb_substr( sanitize_textarea_field( (string) $params['details'] ), 0, 1000 ) : '';
		$email   = isset( $params['email'] ) && is_scalar( $params['email'] ) ? sanitize_email( (string) $params['email'] ) : '';
		if ( ! isset( $reasons[ $reason ] ) ) {
			return new \WP_Error( 'fsbo_bad_reason', __( 'Choose what is wrong with the listing.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( 'other' === $reason && mb_strlen( trim( $details ) ) < 5 ) {
			return new \WP_Error( 'fsbo_bad_details', __( 'Tell us a little about what is wrong.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( '' !== $email && ! is_email( $email ) ) {
			return new \WP_Error( 'fsbo_bad_email', __( 'Enter a valid email address or leave it blank.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		$ip = Security::ip_hash();
		if ( ! Security::hit( 'report_ip:' . $ip, 5, HOUR_IN_SECONDS ) || ! Security::hit( 'report_listing:' . $listing->ID . ':' . $ip, 2, DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'fsbo_rate', __( 'Thanks, we already have your report. Please try again later if something new comes up.', 'dos-fsbo-core' ), array( 'status' => 429 ) );
		}

		$report = array(
			'ts'      => time(),
			'reason'  => $reason,
			'details' => $details,
			'email'   => $email,
		);
		Repository::add_report( $listing->ID, $report );
		Mailer::admin_report( $listing, $report );

		$response = rest_ensure_response( $thanks );
		$response->set_status( 201 );
		return $response;
	}

	public static function review( \WP_REST_Request $request ) {
		$post = Repository::listing( $request['id'] );
		if ( ! $post ) {
			return new \WP_Error( 'fsbo_not_found', __( 'Listing not found.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		$result = Repository::review( $post, (string) $request['decision'], (string) $request['reason'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( Repository::owner_view( $result ) );
	}

	/* ---------- Input ---------- */

	private static function body( \WP_REST_Request $request ) {
		$json = $request->get_json_params();
		return is_array( $json ) ? $json : (array) $request->get_body_params();
	}

	/**
	 * Sanitize a create or update body.
	 *
	 * @param array $input   Decoded body.
	 * @param bool  $partial True for PATCH: absent title/description stay null (unchanged).
	 * @return array{title: ?string, description: ?string, values: array}|\WP_Error
	 */
	public static function clean_input( array $input, $partial = false ) {
		$result = Fields::sanitize_set( $input, Fields::owner_names() );
		$errors = $result['errors'] + Fields::area_errors( $result['values'] );
		// Follow-up answers only count for features that are ticked in the same request.
		if ( isset( $result['values']['feature_details'], $result['values']['features'] ) && is_array( $result['values']['feature_details'] ) ) {
			$ticked = (array) $result['values']['features'];
			$result['values']['feature_details'] = array_values(
				array_filter(
					$result['values']['feature_details'],
					static function ( $row ) use ( $ticked ) {
						return in_array( $row['feature'], $ticked, true );
					}
				)
			);
		}

		$title = null;
		if ( array_key_exists( 'title', $input ) ) {
			$title = is_scalar( $input['title'] ) ? mb_substr( sanitize_text_field( (string) $input['title'] ), 0, 150 ) : '';
		}
		$description = null;
		if ( array_key_exists( 'description', $input ) ) {
			$description = is_scalar( $input['description'] ) ? mb_substr( sanitize_textarea_field( (string) $input['description'] ), 0, 10000 ) : '';
		}

		if ( $errors ) {
			$messages = array();
			foreach ( $errors as $name => $message ) {
				// Follow-up answers name their own question; the others read "price must be…".
				$messages[] = 'feature_details' === $name ? $message : sprintf( '%s %s', $name, $message );
			}
			return new \WP_Error(
				'fsbo_invalid_fields',
				implode( ' ', $messages ),
				array(
					'status' => 400,
					'fields' => $errors,
				)
			);
		}
		return array(
			'title'       => $partial ? $title : (string) $title,
			'description' => $partial ? $description : (string) $description,
			'values'      => $result['values'],
		);
	}
}
