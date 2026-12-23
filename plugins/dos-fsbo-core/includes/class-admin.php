<?php
/**
 * wp-admin: list columns, the pending-review view, approve and reject,
 * a details box for every field, and Settings -> FSBO.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const OPTION_GROUP = 'fsbo_settings';

	public static function hooks() {
		// The service-area settings are also writable over /wp/v2/settings so a tool can load the ZIP list.
		add_action( 'rest_api_init', array( __CLASS__, 'register_area_settings' ) );
		if ( ! is_admin() ) {
			return;
		}
		$type = Data_Model::POST_TYPE;
		// Listings are moderated on Listings -> Review and edited on the classic screen. The block
		// editor (plus the theme's page builder) is heavy enough on this stack to freeze a browser.
		add_filter(
			'use_block_editor_for_post_type',
			static function ( $use, $post_type ) use ( $type ) {
				return $type === $post_type ? false : $use;
			},
			10,
			2
		);
		// Editing a listing happens in the seller-facing builder (photos included), not in WordPress.
		// The classic screen stays reachable with &fsbo_classic=1 for raw field fixes.
		add_action( 'load-post.php', array( __CLASS__, 'redirect_edit_to_builder' ) );
		add_action( 'load-post-new.php', array( __CLASS__, 'redirect_new_to_builder' ) );
		add_filter( 'get_edit_post_link', array( __CLASS__, 'builder_edit_link' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'keep_custom_status' ), 10, 2 );
		add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'column_value' ), 10, 2 );
		add_filter( "views_edit-{$type}", array( __CLASS__, 'views' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_action( 'admin_menu', array( __CLASS__, 'menu_bubble' ), 99 );
		add_action( "add_meta_boxes_{$type}", array( __CLASS__, 'add_meta_boxes' ) );
		add_action( "save_post_{$type}", array( __CLASS__, 'save_details' ), 10, 2 );
		add_action( 'admin_post_fsbo_review', array( __CLASS__, 'handle_review' ) );

		add_action( 'admin_menu', array( __CLASS__, 'settings_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	/* ---------- Editing goes to the builder ---------- */

	private static function wants_classic() {
		return ! empty( $_GET['fsbo_classic'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function redirect_edit_to_builder() {
		$id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$do = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'edit' === $do && $id && Repository::listing( $id ) && ! self::wants_classic() && 'trash' !== get_post_status( $id ) ) {
			wp_safe_redirect( Lifecycle::builder_url( $id ) );
			exit;
		}
	}

	public static function redirect_new_to_builder() {
		$type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( Data_Model::POST_TYPE === $type && ! self::wants_classic() ) {
			wp_safe_redirect( Lifecycle::page_url( 'dashboard' ) );
			exit;
		}
	}

	/** List-table and toolbar "Edit" links for a listing open the builder. */
	public static function builder_edit_link( $link, $post_id ) {
		if ( self::wants_classic() || ! Repository::listing( $post_id ) || 'trash' === get_post_status( $post_id ) ) {
			return $link;
		}
		return Lifecycle::builder_url( $post_id );
	}

	/**
	 * The classic publish box only knows WordPress's own statuses: saving a paused, under-contract,
	 * sold, expired, rejected or awaiting-payment listing there would post "pending" or "publish".
	 * Keep the stored status for those; status changes go through the Review page and the seller.
	 */
	public static function keep_custom_status( $data, $postarr ) {
		if ( Data_Model::POST_TYPE !== $data['post_type'] || empty( $postarr['ID'] ) || ! isset( $_POST['hidden_post_status'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return $data;
		}
		$stored = get_post_status( (int) $postarr['ID'] );
		if ( $stored && ! in_array( $stored, array( 'draft', 'pending', 'publish', 'future', 'private', 'auto-draft' ), true ) ) {
			$data['post_status'] = $stored;
		}
		return $data;
	}

	/* ---------- List table ---------- */

	public static function columns( $columns ) {
		return array(
			'cb'            => isset( $columns['cb'] ) ? $columns['cb'] : '',
			'fsbo_cover'    => __( 'Cover', 'dos-fsbo-core' ),
			'title'         => __( 'Address', 'dos-fsbo-core' ),
			'fsbo_price'    => __( 'Price', 'dos-fsbo-core' ),
			'fsbo_status'   => __( 'Status', 'dos-fsbo-core' ),
			'fsbo_seller'   => __( 'Seller', 'dos-fsbo-core' ),
			'fsbo_sub'      => __( 'Submitted', 'dos-fsbo-core' ),
			'fsbo_expires'  => __( 'Expires', 'dos-fsbo-core' ),
		);
	}

	public static function column_value( $column, $post_id ) {
		switch ( $column ) {
			case 'fsbo_cover':
				$ids = Repository::photo_ids( $post_id );
				echo $ids ? wp_get_attachment_image( $ids[0], array( 60, 45 ) ) : '—'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;
			case 'fsbo_price':
				echo esc_html( Public_Pages::format_price( Repository::get_field( $post_id, 'price' ) ) ?: '—' );
				break;
			case 'fsbo_status':
				$statuses = Data_Model::statuses();
				$status   = get_post_status( $post_id );
				echo esc_html( isset( $statuses[ $status ] ) ? $statuses[ $status ]['label'] : $status );
				break;
			case 'fsbo_seller':
				$user = get_userdata( (int) get_post_field( 'post_author', $post_id ) );
				echo esc_html( $user ? $user->display_name . ' (' . $user->user_email . ')' : '—' );
				break;
			case 'fsbo_sub':
			case 'fsbo_expires':
				$ts = (int) Repository::get_field( $post_id, 'fsbo_sub' === $column ? 'submitted_ts' : 'expires_ts' );
				echo $ts ? esc_html( wp_date( 'M j, Y g:i a', $ts ) ) : '—';
				break;
		}
	}

	private static function pending_count() {
		$counts = wp_count_posts( Data_Model::POST_TYPE );
		return isset( $counts->pending ) ? (int) $counts->pending : 0;
	}

	/** Relabel the core Pending view so moderators find it. */
	public static function views( $views ) {
		$count = self::pending_count();
		if ( isset( $views['pending'] ) || $count ) {
			$class = isset( $_GET['post_status'] ) && 'pending' === $_GET['post_status'] ? ' class="current" aria-current="page"' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$url   = add_query_arg(
				array(
					'post_type'   => Data_Model::POST_TYPE,
					'post_status' => 'pending',
				),
				admin_url( 'edit.php' )
			);
			$views['pending'] = '<a href="' . esc_url( $url ) . '"' . $class . '>' . esc_html__( 'Pending review', 'dos-fsbo-core' ) . ' <span class="count">(' . (int) $count . ')</span></a>';
		}
		return $views;
	}

	public static function menu_bubble() {
		global $menu;
		$count = self::pending_count();
		if ( ! $count || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $key => $item ) {
			if ( isset( $item[2] ) && 'edit.php?post_type=' . Data_Model::POST_TYPE === $item[2] ) {
				$menu[ $key ][0] .= ' <span class="awaiting-mod">' . (int) $count . '</span>'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	public static function row_actions( $actions, $post ) {
		if ( Data_Model::POST_TYPE !== $post->post_type || 'pending' !== $post->post_status || ! current_user_can( 'publish_fsbo_listings' ) ) {
			return $actions;
		}
		$approve = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'fsbo_review',
					'post'     => $post->ID,
					'decision' => 'approve',
				),
				admin_url( 'admin-post.php' )
			),
			'fsbo_review_' . $post->ID
		);
		$actions['fsbo_approve'] = '<a href="' . esc_url( $approve ) . '">' . esc_html__( 'Approve', 'dos-fsbo-core' ) . '</a>';
		$actions['fsbo_review']  = '<a href="' . esc_url( Review_Page::url( $post->ID ) ) . '">' . esc_html__( 'Review…', 'dos-fsbo-core' ) . '</a>';
		return $actions;
	}

	/* ---------- Review ---------- */

	/** Handles Approve (GET link) and Reject (POST with a reason). */
	public static function handle_review() {
		$post_id = isset( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
		check_admin_referer( 'fsbo_review_' . $post_id );
		if ( ! current_user_can( 'publish_fsbo_listings' ) ) {
			wp_die( esc_html__( 'You cannot review listings.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		$post = Repository::listing( $post_id );
		if ( ! $post ) {
			wp_die( esc_html__( 'Listing not found.', 'dos-fsbo-core' ), '', array( 'response' => 404 ) );
		}

		$decision = isset( $_REQUEST['decision'] ) ? sanitize_key( wp_unslash( $_REQUEST['decision'] ) ) : '';
		$reason   = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result   = Repository::review( $post, $decision, $reason );

		// Back to Review: the next listing in the queue after a decision, the same one after an error.
		$back = is_wp_error( $result )
			? Review_Page::url( $post_id, array( 'fsbo_review' => 'error', 'fsbo_error' => rawurlencode( $result->get_error_message() ) ) )
			: Review_Page::url( 0, array( 'fsbo_review' => $decision, 'decided' => $post_id ) );
		wp_safe_redirect( $back );
		exit;
	}

	/* ---------- Meta boxes ---------- */

	public static function add_meta_boxes( $post ) {
		add_meta_box( 'fsbo-details', __( 'Listing details', 'dos-fsbo-core' ), array( __CLASS__, 'render_details' ), null, 'normal', 'high' );
		add_meta_box( 'fsbo-review', __( 'Review', 'dos-fsbo-core' ), array( __CLASS__, 'render_review' ), null, 'side', 'high' );
		// The theme's page-builder settings box means nothing on a listing.
		remove_meta_box( 'themify-meta-boxes', Data_Model::POST_TYPE, 'normal' );
		remove_meta_box( 'themify-meta-boxes', Data_Model::POST_TYPE, 'advanced' );
	}

	/** Status, and a link to Listings -> Review (decisions are made there, outside this form). */
	public static function render_review( $post ) {
		$statuses = Data_Model::statuses();
		echo '<p>' . esc_html( sprintf( /* translators: %s: status. */ __( 'Status: %s', 'dos-fsbo-core' ), isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ]['label'] : $post->post_status ) ) . '</p>';
		$reason = (string) Repository::get_field( $post->ID, 'reject_reason' );
		if ( '' !== $reason ) {
			echo '<p><strong>' . esc_html__( 'Last rejection reason:', 'dos-fsbo-core' ) . '</strong><br>' . esc_html( $reason ) . '</p>';
		}
		echo '<p><a class="button' . ( 'pending' === $post->post_status ? ' button-primary' : '' ) . '" href="' . esc_url( Review_Page::url( $post->ID ) ) . '">' . esc_html( 'pending' === $post->post_status ? __( 'Approve or reject', 'dos-fsbo-core' ) : __( 'Open in Review', 'dos-fsbo-core' ) ) . '</a></p>';
	}

	/** Every field from the one list. System fields are included so an admin can correct them. */
	public static function render_details( $post ) {
		wp_nonce_field( 'fsbo_details_' . $post->ID, 'fsbo_details_nonce' );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( Fields::definitions() as $name => $def ) {
			$value = Repository::get_field( $post->ID, $name );
			$id    = 'fsbo_f_' . $name;
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $def['label'] ) . '</label></th><td>';
			switch ( $def['type'] ) {
				case 'enum':
					echo '<select id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']"><option value=""></option>';
					foreach ( $def['options'] as $key => $label ) {
						echo '<option value="' . esc_attr( $key ) . '"' . selected( $value, $key, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select>';
					break;
				case 'textarea':
					echo '<textarea id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" rows="3" class="large-text">' . esc_textarea( (string) $value ) . '</textarea>';
					break;
				case 'features':
					echo '<textarea id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" rows="4" class="large-text">' . esc_textarea( is_array( $value ) ? implode( "\n", $value ) : '' ) . '</textarea><p class="description">' . esc_html__( 'One feature per line.', 'dos-fsbo-core' ) . '</p>';
					break;
				case 'feature_details':
					$lines = array();
					foreach ( is_array( $value ) ? $value : array() as $row ) {
						$lines[] = $row['feature'] . ' | ' . $row['label'] . ' | ' . $row['value'];
					}
					echo '<textarea id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" rows="4" class="large-text">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea><p class="description">' . esc_html__( 'One per line: feature | question | answer (Garage | Spaces | 2). Answers must match the choices in Settings > FSBO.', 'dos-fsbo-core' ) . '</p>';
					break;
				case 'open_houses':
					$lines = array();
					foreach ( is_array( $value ) ? $value : array() as $row ) {
						$lines[] = wp_date( 'Y-m-d H:i', (int) $row['start_ts'] ) . ' | ' . wp_date( 'Y-m-d H:i', (int) $row['end_ts'] );
					}
					echo '<textarea id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" rows="3" class="large-text">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea><p class="description">' . esc_html__( 'One per line: start | end, in the site time zone (2026-11-14 13:00 | 2026-11-14 15:00).', 'dos-fsbo-core' ) . '</p>';
					break;
				case 'ids':
					echo '<input type="text" id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" value="' . esc_attr( is_array( $value ) ? implode( ',', $value ) : '' ) . '" class="regular-text"><p class="description">' . esc_html__( 'Attachment IDs of this listing\'s photos, cover first, comma separated.', 'dos-fsbo-core' ) . '</p>';
					break;
				case 'ts':
					echo '<input type="text" id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" value="' . esc_attr( $value ? wp_date( 'Y-m-d H:i', (int) $value ) : '' ) . '" class="regular-text" placeholder="2026-11-14 13:00">';
					break;
				default:
					echo '<input type="text" id="' . esc_attr( $id ) . '" name="fsbo_f[' . esc_attr( $name ) . ']" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" class="regular-text">';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function save_details( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		$nonce = isset( $_POST['fsbo_details_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['fsbo_details_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'fsbo_details_' . $post_id ) || ! current_user_can( 'edit_others_fsbo_listings' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$raw = isset( $_POST['fsbo_f'] ) && is_array( $_POST['fsbo_f'] ) ? wp_unslash( $_POST['fsbo_f'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$defs = Fields::definitions();

		// Textareas hold lists; turn them back into arrays before the shared sanitizer.
		foreach ( $raw as $name => $value ) {
			if ( ! isset( $defs[ $name ] ) ) {
				unset( $raw[ $name ] );
				continue;
			}
			$type = $defs[ $name ]['type'];
			if ( 'features' === $type ) {
				$raw[ $name ] = preg_split( '/\R/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
			} elseif ( 'feature_details' === $type ) {
				$rows = array();
				foreach ( preg_split( '/\R/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
					$parts = array_map( 'trim', explode( '|', $line ) );
					if ( 3 === count( $parts ) ) {
						$rows[] = array( 'feature' => $parts[0], 'label' => $parts[1], 'value' => $parts[2] );
					}
				}
				$raw[ $name ] = $rows;
			} elseif ( 'ids' === $type ) {
				$raw[ $name ] = preg_split( '/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY );
			} elseif ( 'open_houses' === $type ) {
				$rows = array();
				foreach ( preg_split( '/\R/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
					$parts = array_map( 'trim', explode( '|', $line ) );
					if ( 2 === count( $parts ) ) {
						$rows[] = array(
							'start' => $parts[0],
							'end'   => $parts[1],
						);
					}
				}
				$raw[ $name ] = $rows;
			}
		}

		$result = Fields::sanitize_set( $raw, array_keys( $defs ) );
		$values = $result['values'];

		// Photos must belong to this listing's seller.
		if ( isset( $values['photo_ids'] ) ) {
			$values['photo_ids'] = array_values(
				array_filter(
					$values['photo_ids'],
					static function ( $attachment_id ) use ( $post ) {
						$attachment = get_post( $attachment_id );
						return $attachment && 'attachment' === $attachment->post_type && (int) $attachment->post_author === (int) $post->post_author;
					}
				)
			);
		}

		$photo_ids = null;
		if ( array_key_exists( 'photo_ids', $values ) ) {
			$photo_ids = $values['photo_ids'];
			unset( $values['photo_ids'] );
		}
		Repository::save_fields( $post_id, $values );
		if ( null !== $photo_ids ) {
			Repository::set_photo_ids( $post_id, $photo_ids );
		}
	}

	/* ---------- Settings ---------- */

	public static function settings_menu() {
		add_options_page( __( 'FSBO', 'dos-fsbo-core' ), __( 'FSBO', 'dos-fsbo-core' ), 'manage_options', 'fsbo-settings', array( __CLASS__, 'render_settings' ) );
	}

	public static function register_settings() {
		$text = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);
		register_setting( self::OPTION_GROUP, 'fsbo_from_email', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( self::OPTION_GROUP, 'fsbo_turnstile_site_key', $text );
		register_setting(
			self::OPTION_GROUP,
			'fsbo_turnstile_secret',
			array(
				'type'              => 'string',
				// A blank box keeps the stored secret, so it never has to be printed back.
				'sanitize_callback' => static function ( $value ) {
					$value = sanitize_text_field( (string) $value );
					return '' === $value ? (string) get_option( 'fsbo_turnstile_secret', '' ) : $value;
				},
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_listing_days',
			array(
				'type'              => 'integer',
				'default'           => 90,
				'sanitize_callback' => static function ( $value ) {
					return max( 1, min( 365, absint( $value ) ) );
				},
			)
		);
		self::register_area_settings();
		register_setting(
			self::OPTION_GROUP,
			'fsbo_zillow_enabled',
			array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_zillow_city_limit',
			array(
				'type'              => 'integer',
				'default'           => Zillow::DEFAULT_LIMIT,
				'sanitize_callback' => static function ( $value ) {
					return min( 1000, absint( $value ) );
				},
			)
		);
		register_setting( self::OPTION_GROUP, Held_Messages::OPTION, array( 'type' => 'boolean', 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ) );
		register_setting( self::OPTION_GROUP, 'fsbo_placeholder_image', array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => array( Photos::class, 'sanitize_placeholder_setting' ) ) );
		register_setting( self::OPTION_GROUP, 'fsbo_zillow_lookup_url', array( 'type' => 'string', 'sanitize_callback' => array( Zillow_Import::class, 'sanitize_url' ) ) );
		register_setting( self::OPTION_GROUP, 'fsbo_zillow_lookup_secret', array( 'type' => 'string', 'sanitize_callback' => array( Zillow_Import::class, 'sanitize_secret' ) ) );
		register_setting( self::OPTION_GROUP, 'fsbo_banner_enabled', array( 'type' => 'integer', 'sanitize_callback' => static function ( $value ) { return rest_sanitize_boolean( $value ) ? 1 : 0; } ) );
		register_setting( self::OPTION_GROUP, 'fsbo_alerts_enabled', array( 'type' => 'integer', 'sanitize_callback' => static function ( $value ) { return rest_sanitize_boolean( $value ) ? 1 : 0; } ) );
		register_setting( self::OPTION_GROUP, 'fsbo_alerts_on_city_pages', array( 'type' => 'integer', 'sanitize_callback' => static function ( $value ) { return rest_sanitize_boolean( $value ) ? 1 : 0; } ) );
		register_setting( self::OPTION_GROUP, 'fsbo_mailing_address', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ) );
		register_setting( self::OPTION_GROUP, Value::OPTION_URL, array( 'type' => 'string', 'sanitize_callback' => array( Value::class, 'sanitize_url' ) ) );
		register_setting( self::OPTION_GROUP, Value::OPTION_SECRET, array( 'type' => 'string', 'sanitize_callback' => array( Value::class, 'sanitize_secret' ) ) );
		register_setting( self::OPTION_GROUP, 'fsbo_contact_email', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email' ) );
		register_setting( self::OPTION_GROUP, 'fsbo_card_fallback_image', array( 'type' => 'integer', 'default' => 0, 'sanitize_callback' => 'absint' ) );
		register_setting( self::OPTION_GROUP, 'fsbo_agent_email', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_email' ) );
		register_setting(
			self::OPTION_GROUP,
			'fsbo_agent_webhook',
			array(
				'type'              => 'string',
				// https only, and it must pass WordPress's own URL check; anything else is dropped.
				'sanitize_callback' => array( Agent_Requests::class, 'sanitize_webhook' ),
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_agent_nudge_days',
			array(
				'type'              => 'integer',
				'default'           => Agent_Requests::DEFAULT_NUDGE_DAYS,
				'sanitize_callback' => static function ( $value ) {
					return max( 7, min( 365, absint( $value ) ) );
				},
			)
		);
		foreach ( array_merge( array( 'dashboard', 'account', 'thread', 'home_value' ), array_keys( Market_Speed::pages() + Quiz::pages() ) ) as $key ) {
			register_setting( self::OPTION_GROUP, 'fsbo_page_' . $key, array( 'type' => 'integer', 'sanitize_callback' => 'absint' ) );
		}
		register_setting(
			self::OPTION_GROUP,
			'fsbo_delete_data_on_uninstall',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
			)
		);
	}

	public static function register_area_settings() {
		register_setting(
			self::OPTION_GROUP,
			Proceeds::OPTION,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( Proceeds::class, 'sanitize_option' ),
				// Here (REST + admin) rather than register_settings(), admin-only over /wp/v2/settings, so tools/set_site_settings.py can load the lines (0.24.0).
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object', 'additionalProperties' => true ),
					),
				),
			)
		);
		register_setting(
			self::OPTION_GROUP,
			Quiz::LINKS_OPTION,
			array(
				'type'              => 'object',
				'default'           => array(),
				'sanitize_callback' => array( Quiz::class, 'sanitize_links' ),
				'show_in_rest'      => array( 'schema' => array( 'additionalProperties' => array( 'type' => 'string' ) ) ),
			)
		);
		register_setting(
			self::OPTION_GROUP,
			Quiz::SHOWN_OPTION,
			array(
				'type'              => 'array',
				'default'           => Quiz::default_shown(),
				'sanitize_callback' => array( Quiz::class, 'sanitize_shown' ),
				'show_in_rest'      => array( 'schema' => array( 'items' => array( 'type' => 'string' ) ) ),
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_service_area_name',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_service_state',
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$value = strtoupper( trim( (string) $value ) );
					return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
				},
				'show_in_rest'      => true,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_service_zips',
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( Fields::class, 'parse_zip_list' ),
				'show_in_rest'      => array( 'schema' => array( 'items' => array( 'type' => 'string' ) ) ),
			)
		);
		// The page the signup checkbox links to as "site terms". Linked only once it is published.
		register_setting(
			self::OPTION_GROUP,
			'fsbo_page_terms',
			array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fsbo_features',
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( Fields::class, 'parse_feature_list' ),
				'show_in_rest'      => array( 'schema' => array( 'items' => array( 'type' => 'string' ) ) ),
			)
		);
		Paperwork::register_setting( self::OPTION_GROUP );
		Heroes::register_settings( self::OPTION_GROUP );
	}

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'For Sale By Owner', 'dos-fsbo-core' ) . '</h1>';
		echo '<form method="post" action="options.php">';
		settings_fields( self::OPTION_GROUP );
		echo '<table class="form-table" role="presentation"><tbody>';

		self::row(
			'fsbo_from_email',
			__( 'From email', 'dos-fsbo-core' ),
			'<input type="email" id="fsbo_from_email" name="fsbo_from_email" value="' . esc_attr( (string) get_option( 'fsbo_from_email', '' ) ) . '" class="regular-text">',
			__( 'Site email is sent from this address. Leave blank to use the WordPress default.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_turnstile_site_key',
			__( 'Turnstile site key', 'dos-fsbo-core' ),
			'<input type="text" id="fsbo_turnstile_site_key" name="fsbo_turnstile_site_key" value="' . esc_attr( (string) get_option( 'fsbo_turnstile_site_key', '' ) ) . '" class="regular-text">',
			__( 'Set both Turnstile keys to turn the check on for registration, login and inquiries.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_turnstile_secret',
			__( 'Turnstile secret key', 'dos-fsbo-core' ),
			'<input type="password" id="fsbo_turnstile_secret" name="fsbo_turnstile_secret" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( get_option( 'fsbo_turnstile_secret' ) ? __( '(saved; leave blank to keep)', 'dos-fsbo-core' ) : '' ) . '">',
			''
		);
		self::row(
			'fsbo_listing_days',
			__( 'Listing duration (days)', 'dos-fsbo-core' ),
			'<input type="number" min="1" max="365" id="fsbo_listing_days" name="fsbo_listing_days" value="' . (int) get_option( 'fsbo_listing_days', 90 ) . '" class="small-text">',
			__( 'How long an approved listing stays live before it expires.', 'dos-fsbo-core' )
		);
		$area = Fields::service_area();
		self::row(
			'fsbo_service_area_name',
			__( 'Service area name', 'dos-fsbo-core' ),
			'<input type="text" id="fsbo_service_area_name" name="fsbo_service_area_name" value="' . esc_attr( $area['name'] ) . '" class="regular-text">',
			__( 'Shown to sellers whose ZIP is outside the list, e.g. "Los Angeles County".', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_service_state',
			__( 'Service area state', 'dos-fsbo-core' ),
			'<input type="text" id="fsbo_service_state" name="fsbo_service_state" value="' . esc_attr( $area['state'] ) . '" class="small-text" maxlength="2">',
			__( 'Two-letter code. Listings in any other state are refused. Leave blank to allow any.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_service_zips',
			__( 'Service area ZIP codes', 'dos-fsbo-core' ),
			'<textarea id="fsbo_service_zips" name="fsbo_service_zips" rows="6" class="large-text code">' . esc_textarea( implode( ' ', $area['zips'] ) ) . '</textarea>',
			/* translators: %d: number of ZIP codes saved. */
			sprintf( __( 'Sellers can only save or submit a listing with one of these ZIP codes, and the ZIP becomes required. Separate them with spaces, commas or new lines. %d saved; leave blank to allow any ZIP.', 'dos-fsbo-core' ), count( $area['zips'] ) )
		);
		self::row(
			'fsbo_zillow_enabled',
			__( 'Zillow homes', 'dos-fsbo-core' ),
			'<label><input type="checkbox" id="fsbo_zillow_enabled" name="fsbo_zillow_enabled" value="1"' . checked( Zillow::enabled(), true, false ) . '> ' . esc_html__( 'Show owner listings from Zillow', 'dos-fsbo-core' ) . '</label>',
			__( 'Short-term filler. When off, Zillow homes are left out of every grid and the sitemap, and their pages go to the city page. Imports keep running either way.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_zillow_city_limit',
			__( 'Hide Zillow homes in a city once it has this many live owner listings', 'dos-fsbo-core' ),
			'<input type="number" min="0" max="1000" id="fsbo_zillow_city_limit" name="fsbo_zillow_city_limit" value="' . Zillow::city_limit() . '" class="small-text">',
			__( 'Zillow homes in a city disappear once it has this many live owner listings of its own. 0 means never hide them.', 'dos-fsbo-core' )
		);
		self::row(
			Held_Messages::OPTION,
			__( 'Messages for Zillow homes', 'dos-fsbo-core' ),
			'<input type="hidden" name="fsbo_zillow_messages" value="0"><label><input type="checkbox" id="fsbo_zillow_messages" name="fsbo_zillow_messages" value="1"' . checked( Held_Messages::enabled(), true, false ) . '> ' . esc_html__( 'Let buyers leave a message on a Zillow home', 'dos-fsbo-core' ) . '</label>',
			__( 'The buyer is told the owner has not received it. It is delivered if the owner lists the home here and you approve it. When off, the page only points buyers to the listing on Zillow.', 'dos-fsbo-core' )
		);
		$ph_id  = (int) get_option( 'fsbo_placeholder_image', 0 );
		$ph_url = Photos::placeholder_url();
		self::row(
			'fsbo_placeholder_image',
			__( 'Placeholder photo', 'dos-fsbo-core' ),
			'<input type="number" min="0" id="fsbo_placeholder_image" name="fsbo_placeholder_image" value="' . ( $ph_id ? $ph_id : '' ) . '" class="small-text"> <img src="' . esc_url( $ph_url ) . '" alt="" style="max-width:160px;height:auto;vertical-align:middle;margin-left:8px">',
			__( 'Media library attachment ID of the image sellers can use when they have no photos yet. Leave blank to use the built-in "Photos coming soon" sign. The preview shows the image in use.', 'dos-fsbo-core' )
		);
		$fb_id = (int) get_option( 'fsbo_card_fallback_image', 0 );
		self::row(
			'fsbo_card_fallback_image',
			__( 'Fallback card image (attachment ID)', 'dos-fsbo-core' ),
			'<input type="number" min="0" id="fsbo_card_fallback_image" name="fsbo_card_fallback_image" value="' . ( $fb_id ? $fb_id : '' ) . '" class="small-text">',
			__( 'Media library attachment ID of the image shown on Zillow home cards (and as the share image) in places whose city page has no featured image. Leave blank for a plain panel.', 'dos-fsbo-core' )
		);
		self::row(
			Heroes::BLOG_TITLE_OPTION,
			__( 'Blog page heading', 'dos-fsbo-core' ),
			'<input type="text" id="' . Heroes::BLOG_TITLE_OPTION . '" name="' . Heroes::BLOG_TITLE_OPTION . '" value="' . esc_attr( (string) get_option( Heroes::BLOG_TITLE_OPTION, '' ) ) . '" class="large-text">',
			__( 'The big heading on the blog page. Leave blank for "Selling Your Home by Owner in" and the service area name.', 'dos-fsbo-core' )
		);
		self::row(
			Heroes::BLOG_TEXT_OPTION,
			__( 'Blog page intro', 'dos-fsbo-core' ),
			'<input type="text" id="' . Heroes::BLOG_TEXT_OPTION . '" name="' . Heroes::BLOG_TEXT_OPTION . '" value="' . esc_attr( (string) get_option( Heroes::BLOG_TEXT_OPTION, '' ) ) . '" class="large-text">',
			__( 'The line under the blog heading. Leave blank for the built-in line with the service area name.', 'dos-fsbo-core' )
		);
		foreach ( array(
			'account' => __( 'Account page photo (attachment ID)', 'dos-fsbo-core' ),
			'blog'    => __( 'Blog page photo (attachment ID)', 'dos-fsbo-core' ),
		) as $band => $label ) {
			$option = Heroes::IMAGE_OPTIONS[ $band ];
			$img_id = (int) get_option( $option, 0 );
			self::row(
				$option,
				$label,
				'<input type="number" min="0" id="' . $option . '" name="' . $option . '" value="' . ( $img_id ? $img_id : '' ) . '" class="small-text">',
				__( 'Media library attachment ID of the wide photo behind this page\'s heading band (2400x1024 works best). Leave blank for the built-in photo.', 'dos-fsbo-core' )
			);
		}
		self::row(
			'fsbo_contact_email',
			__( 'Contact form sends to', 'dos-fsbo-core' ),
			'<input type="email" id="fsbo_contact_email" name="fsbo_contact_email" value="' . esc_attr( (string) get_option( 'fsbo_contact_email', '' ) ) . '" class="regular-text">',
			__( 'Where the [fsbo_contact] form emails messages. Leave blank to use the site admin email. Every message is also kept under Listings, Contact messages.', 'dos-fsbo-core' )
		);
		$features = get_option( 'fsbo_features', array() );
		self::row(
			'fsbo_features',
			__( 'Feature checkboxes', 'dos-fsbo-core' ),
			'<textarea id="fsbo_features" name="fsbo_features" rows="8" class="large-text">' . esc_textarea( implode( "\n", is_array( $features ) ? $features : array() ) ) . '</textarea>',
			__( 'One per line. Sellers tick these on the Features step. Add follow-up questions after "|": "Garage | Spaces: 1, 2, 3 | Type: Attached, Detached". Use "#" for a number box ("Year updated: #") and "*" after a question to let sellers tick several answers. Leave blank for the built-in list.', 'dos-fsbo-core' )
		);
		self::row(
			Paperwork::OPTION,
			__( 'Paperwork guide', 'dos-fsbo-core' ),
			'<textarea id="' . esc_attr( Paperwork::OPTION ) . '" name="' . esc_attr( Paperwork::OPTION ) . '" rows="10" class="large-text code">' . esc_textarea( (string) get_option( Paperwork::OPTION, '' ) ) . '</textarea>',
			__( 'JSON for the seller dashboard\'s Paperwork tab: where sellers find each form or disclosure (links only; the site hosts no documents). See includes/class-paperwork.php for the shape. Leave blank to hide the tab.', 'dos-fsbo-core' )
		);
		$services = Paperwork::GUIDES['services']['option'];
		self::row(
			$services,
			__( 'Pros guide', 'dos-fsbo-core' ),
			'<textarea id="' . esc_attr( $services ) . '" name="' . esc_attr( $services ) . '" rows="10" class="large-text code">' . esc_textarea( (string) get_option( $services, '' ) ) . '</textarea>',
			__( 'JSON for the dashboard\'s "Pros to line up" page: the services a seller may need, when to book them and how to check a license. Same shape as the Paperwork guide; sellers mark each item booked or done. Leave blank to hide the page.', 'dos-fsbo-core' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Zillow import', 'dos-fsbo-core' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Lets a seller import the description from their own Zillow listing after confirming its phone number. With either box empty, only the facts import is offered.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row(
			'fsbo_zillow_lookup_url',
			__( 'Lookup address', 'dos-fsbo-core' ),
			'<input type="url" id="fsbo_zillow_lookup_url" name="fsbo_zillow_lookup_url" value="' . esc_attr( (string) get_option( 'fsbo_zillow_lookup_url', '' ) ) . '" class="regular-text" placeholder="https://">',
			__( 'An https address. The site sends it the Zillow home ID and the phone number the seller typed.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_zillow_lookup_secret',
			__( 'Lookup secret', 'dos-fsbo-core' ),
			'<input type="password" id="fsbo_zillow_lookup_secret" name="fsbo_zillow_lookup_secret" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( get_option( 'fsbo_zillow_lookup_secret' ) ? __( '(saved; leave blank to keep)', 'dos-fsbo-core' ) : '' ) . '">',
			__( 'Sent as the x-fsbo-secret header.', 'dos-fsbo-core' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Home value', 'dos-fsbo-core' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The free "What\'s my home worth?" tool. It turns on only when the address, the secret, the ZIP list and the state (all above) are set.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row(
			Value::OPTION_URL,
			__( 'Home value address', 'dos-fsbo-core' ),
			'<input type="url" id="' . esc_attr( Value::OPTION_URL ) . '" name="' . esc_attr( Value::OPTION_URL ) . '" value="' . esc_attr( (string) get_option( Value::OPTION_URL, '' ) ) . '" class="regular-text" placeholder="https://">',
			__( 'An https address. The site sends it the home\'s address and facts.', 'dos-fsbo-core' )
		);
		self::row(
			Value::OPTION_SECRET,
			__( 'Home value secret', 'dos-fsbo-core' ),
			'<input type="password" id="' . esc_attr( Value::OPTION_SECRET ) . '" name="' . esc_attr( Value::OPTION_SECRET ) . '" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr( get_option( Value::OPTION_SECRET ) ? __( '(saved; leave blank to keep)', 'dos-fsbo-core' ) : '' ) . '">',
			__( 'Sent as the x-fsbo-secret header.', 'dos-fsbo-core' )
		);
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'dos-fsbo-core' ) . '</th><td><strong>' . esc_html( Value::enabled() ? __( 'On', 'dos-fsbo-core' ) : __( 'Off', 'dos-fsbo-core' ) ) . '</strong>' . Value::ip_check_html() . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Banner', 'dos-fsbo-core' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row(
			'fsbo_banner_enabled',
			__( 'Free-to-list bar', 'dos-fsbo-core' ),
			'<label><input type="checkbox" id="fsbo_banner_enabled" name="fsbo_banner_enabled" value="1"' . checked( Banner::enabled(), true, false ) . '> ' . esc_html__( 'Show a bar at the bottom of public pages that says listing is free, with a button to create a seller account.', 'dos-fsbo-core' ) . '</label>',
			__( 'Visitors can close it; it stays closed for 30 days. It is never shown to sellers or on the account and dashboard pages.', 'dos-fsbo-core' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Listing alerts', 'dos-fsbo-core' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Visitors can sign up, with no account, for a daily email about new homes in the cities they pick.', 'dos-fsbo-core' ) . '</p>';
		if ( '' === Alerts::mailing_address() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'No alert emails are sent until you enter a mailing address below. The law (CAN-SPAM) requires a physical postal address in every marketing email. Sign-ups still work.', 'dos-fsbo-core' ) . '</p></div>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row(
			'fsbo_alerts_enabled',
			__( 'Listing alerts', 'dos-fsbo-core' ),
			'<label><input type="checkbox" id="fsbo_alerts_enabled" name="fsbo_alerts_enabled" value="1"' . checked( Alerts::enabled(), true, false ) . '> ' . esc_html__( 'Offer alerts and send the daily digest.', 'dos-fsbo-core' ) . '</label>',
			__( 'Off hides the sign-up forms and stops the digest.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_mailing_address',
			__( 'Mailing address', 'dos-fsbo-core' ),
			'<textarea id="fsbo_mailing_address" name="fsbo_mailing_address" rows="3" class="large-text">' . esc_textarea( Alerts::mailing_address() ) . '</textarea>',
			__( 'Printed at the bottom of every alert email. Required by law; no digest is sent while this is empty.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_alerts_on_city_pages',
			__( 'City pages', 'dos-fsbo-core' ),
			'<label><input type="checkbox" id="fsbo_alerts_on_city_pages" name="fsbo_alerts_on_city_pages" value="1"' . checked( Alerts::on_city_pages(), true, false ) . '> ' . esc_html__( 'Show a sign-up form under each city page\'s homes.', 'dos-fsbo-core' ) . '</label>',
			''
		);
		self::row(
			'fsbo_alerts_limits',
			__( 'Sending limits', 'dos-fsbo-core' ),
			esc_html( sprintf( /* translators: 1: emails per run. 2: emails per day. */ __( '%1$d emails per run, %2$d per day.', 'dos-fsbo-core' ), Alerts::batch_size(), Alerts::daily_cap() ) ),
			__( 'Read only. Change them with the fsbo_alerts_batch and fsbo_alerts_daily_cap filters.', 'dos-fsbo-core' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Listing agent requests', 'dos-fsbo-core' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Requests are emailed to this address. The webhook, if set, receives the same request as JSON.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row(
			'fsbo_agent_email',
			__( 'Agent requests go to', 'dos-fsbo-core' ),
			'<input type="email" id="fsbo_agent_email" name="fsbo_agent_email" value="' . esc_attr( (string) get_option( 'fsbo_agent_email', '' ) ) . '" class="regular-text">',
			__( 'Leave blank to hide the "talk to a listing agent" card, links and form.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_agent_webhook',
			__( 'Agent request webhook', 'dos-fsbo-core' ),
			'<input type="url" id="fsbo_agent_webhook" name="fsbo_agent_webhook" value="' . esc_attr( (string) get_option( 'fsbo_agent_webhook', '' ) ) . '" class="regular-text" placeholder="https://">',
			__( 'Optional. https only.', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_agent_signing_key',
			__( 'Signing key for X-FSBO-Signature', 'dos-fsbo-core' ),
			'<input type="text" id="fsbo_agent_signing_key" value="' . esc_attr( Agent_Requests::signing_key() ) . '" class="large-text code" readonly onfocus="this.select()">',
			__( 'Read-only. A workflow that receives the webhook computes HMAC-SHA256 of the raw request body with this key and compares it to the header (sha256=...).', 'dos-fsbo-core' )
		);
		self::row(
			'fsbo_agent_nudge_days',
			__( 'Show the agent card after (days live)', 'dos-fsbo-core' ),
			'<input type="number" min="7" max="365" id="fsbo_agent_nudge_days" name="fsbo_agent_nudge_days" value="' . Agent_Requests::nudge_days() . '" class="small-text">',
			__( 'A live listing with no open offer gets the card once it has been live this long. 7 to 365.', 'dos-fsbo-core' )
		);
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Seller quizzes', 'dos-fsbo-core' ) . '</h2>';
		// The empty field makes "none ticked" a saved choice.
		$boxes = '<input type="hidden" name="' . esc_attr( Quiz::SHOWN_OPTION ) . '[]" value="">';
		$shown = Quiz::shown();
		foreach ( Quiz::available() as $key => $quiz ) {
			$boxes .= '<label><input type="checkbox" name="' . esc_attr( Quiz::SHOWN_OPTION ) . '[]" value="' . esc_attr( $key ) . '"' . checked( isset( $shown[ $key ] ), true, false ) . '> ' . esc_html( $quiz['title'] ) . ( empty( $quiz['review'] ) ? '' : ' <em>' . esc_html__( '(have an attorney review this one first)', 'dos-fsbo-core' ) . '</em>' ) . '</label><br>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Quizzes to offer', 'dos-fsbo-core' ) . '</th><td>' . $boxes . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Pages the quiz results link to. Leave one blank to use the page at its usual address under Seller resources; with no such page, the words show without a link.', 'dos-fsbo-core' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$quiz_links = get_option( Quiz::LINKS_OPTION, array() );
		foreach ( Quiz::setting_labels() as $key => $label ) {
			$name = Quiz::LINKS_OPTION . '[' . $key . ']';
			self::row(
				Quiz::LINKS_OPTION . '_' . $key,
				$label,
				'<input type="url" id="' . esc_attr( Quiz::LINKS_OPTION . '_' . $key ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_array( $quiz_links ) && isset( $quiz_links[ $key ] ) ? $quiz_links[ $key ] : '' ) . '" class="regular-text" placeholder="https://">',
				''
			);
		}
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Transfer taxes for the net-proceeds calculator', 'dos-fsbo-core' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		self::row( Proceeds::OPTION, __( 'Tax lines (JSON)', 'dos-fsbo-core' ), Proceeds::settings_field_html(), Proceeds::settings_help() );
		echo '</tbody></table>';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( array(
			'dashboard' => __( 'Seller dashboard page', 'dos-fsbo-core' ),
			'account'   => __( 'Seller account page', 'dos-fsbo-core' ),
			'thread'    => __( 'Buyer message page', 'dos-fsbo-core' ),
			'home_value' => __( 'Home value page', 'dos-fsbo-core' ),
			'terms'     => __( 'Terms of use page', 'dos-fsbo-core' ),
		) + array_map( static function ( $page ) {
			/* translators: %s: page title. */
			return sprintf( __( '%s page', 'dos-fsbo-core' ), $page[0] );
		}, Market_Speed::pages() + Quiz::pages() ) as $key => $label ) {
			self::row(
				'fsbo_page_' . $key,
				$label,
				wp_dropdown_pages(
					array(
						'name'              => 'fsbo_page_' . $key,
						'id'                => 'fsbo_page_' . $key,
						'selected'          => (int) get_option( 'fsbo_page_' . $key ),
						'show_option_none'  => __( '— none —', 'dos-fsbo-core' ),
						'option_none_value' => 0,
						'post_status'       => array( 'publish', 'draft', 'private' ),
						'echo'              => 0,
					)
				),
				''
			);
		}
		self::row(
			'fsbo_delete_data_on_uninstall',
			__( 'Delete data on uninstall', 'dos-fsbo-core' ),
			'<label><input type="checkbox" id="fsbo_delete_data_on_uninstall" name="fsbo_delete_data_on_uninstall" value="1"' . checked( (bool) get_option( 'fsbo_delete_data_on_uninstall' ), true, false ) . '> ' . esc_html__( 'Remove the seller role, settings and message tables when the plugin is deleted.', 'dos-fsbo-core' ) . '</label>',
			''
		);

		echo '</tbody></table>';
		submit_button();
		echo '</form></div>';
	}

	/** One settings row. $field is trusted markup built above from escaped parts. */
	private static function row( $id, $label, $field, $help ) {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>' . $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}
}
