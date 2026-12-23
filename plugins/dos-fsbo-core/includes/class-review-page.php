<?php
/**
 * Listings -> Review: one screen to moderate listings. Shows a pending listing the way buyers
 * will see it (photos, facts, features and their follow-up answers, description), runs a few
 * plain checks, and approves or rejects it in place, then moves on to the next one.
 *
 * Replaces the block editor as the moderation surface; listings use the classic edit screen
 * for direct corrections.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Review_Page {

	const SLUG = 'fsbo-review';

	public static function hooks() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_fsbo_clear_reports', array( __CLASS__, 'handle_clear_reports' ) );
		add_action( 'admin_post_fsbo_delete_listing', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * "Delete permanently": removes the listing for good, skipping the trash. Photos, threads and
	 * messages go with it (Repository::clean_up_listing on before_delete_post).
	 */
	public static function handle_delete() {
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'fsbo_delete_listing_' . $post_id );
		if ( ! Repository::listing( $post_id ) || ! current_user_can( 'publish_fsbo_listings' ) || ! current_user_can( 'delete_post', $post_id ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		if ( empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_safe_redirect( self::url( $post_id, array( 'fsbo_review' => 'error', 'fsbo_error' => __( 'Tick the box to confirm the permanent delete.', 'dos-fsbo-core' ) ) ) );
			exit;
		}
		$address = Repository::address_text( $post_id ) ?: get_the_title( $post_id );
		if ( ! wp_delete_post( $post_id, true ) ) {
			wp_safe_redirect( self::url( $post_id, array( 'fsbo_review' => 'error', 'fsbo_error' => __( 'WordPress could not delete the listing.', 'dos-fsbo-core' ) ) ) );
			exit;
		}
		// The post is gone, so the notice reads the address from a short-lived per-user note.
		set_transient( 'fsbo_deleted_' . get_current_user_id(), (string) $address, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( 0, array( 'fsbo_review' => 'deleted' ) ) );
		exit;
	}

	/** "Mark reports handled": clears a listing's visitor reports. */
	public static function handle_clear_reports() {
		$post_id = isset( $_POST['post'] ) ? absint( $_POST['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		check_admin_referer( 'fsbo_clear_reports_' . $post_id );
		if ( ! current_user_can( 'publish_fsbo_listings' ) || ! Repository::listing( $post_id ) ) {
			wp_die( esc_html__( 'You cannot do that.', 'dos-fsbo-core' ), '', array( 'response' => 403 ) );
		}
		Repository::clear_reports( $post_id );
		wp_safe_redirect( self::url( $post_id, array( 'fsbo_review' => 'cleared', 'decided' => $post_id ) ) );
		exit;
	}

	/** Review page URL, optionally opened on one listing. */
	public static function url( $listing_id = 0, $args = array() ) {
		$args = array_merge( array( 'post_type' => Data_Model::POST_TYPE, 'page' => self::SLUG ), $listing_id ? array( 'listing' => (int) $listing_id ) : array(), $args );
		return add_query_arg( $args, admin_url( 'edit.php' ) );
	}

	public static function menu() {
		$counts = wp_count_posts( Data_Model::POST_TYPE );
		$count  = ( isset( $counts->pending ) ? (int) $counts->pending : 0 ) + Watch::badge_count();
		$label  = __( 'Review', 'dos-fsbo-core' ) . ( $count ? ' <span class="awaiting-mod">' . $count . '</span>' : '' );
		$hook  = add_submenu_page( 'edit.php?post_type=' . Data_Model::POST_TYPE, __( 'Review listings', 'dos-fsbo-core' ), $label, 'publish_fsbo_listings', self::SLUG, array( __CLASS__, 'render' ), 0 );
		add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'styles' ) );
	}

	/** Pending listing IDs, oldest submission first. */
	private static function pending_ids() {
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => 'pending',
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'modified',
				'order'          => 'ASC',
			)
		);
		update_postmeta_cache( $ids );
		usort(
			$ids,
			static function ( $a, $b ) {
				return (int) Repository::get_field( $a, 'submitted_ts' ) <=> (int) Repository::get_field( $b, 'submitted_ts' );
			}
		);
		return $ids;
	}

	public static function render() {
		if ( ! current_user_can( 'publish_fsbo_listings' ) ) {
			return;
		}
		$queue   = self::pending_ids();
		$current = isset( $_GET['listing'] ) ? Repository::listing( absint( $_GET['listing'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $current && $queue ) {
			$current = get_post( $queue[0] );
		}
		if ( ! $current ) {
			$reported_first = Repository::reported_ids();
			$current        = $reported_first ? get_post( $reported_first[0] ) : null;
		}

		echo '<div class="wrap fsbo-rv">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Review listings', 'dos-fsbo-core' ) . '</h1>';
		self::notice();
		Watch::render_review();

		// Queue.
		echo '<div class="fsbo-rv-queue">';
		if ( $queue ) {
			/* translators: %d: number of listings. */
			echo '<p class="fsbo-rv-count">' . esc_html( sprintf( _n( '%d listing waiting for review', '%d listings waiting for review', count( $queue ), 'dos-fsbo-core' ), count( $queue ) ) ) . '</p><ol>';
			foreach ( $queue as $id ) {
				$is   = $current && (int) $current->ID === (int) $id;
				$sub  = (int) Repository::get_field( $id, 'submitted_ts' );
				$when = $sub ? sprintf( /* translators: %s: time ago. */ __( '%s ago', 'dos-fsbo-core' ), human_time_diff( $sub ) ) : '';
				echo '<li' . ( $is ? ' class="is-current"' : '' ) . '><a href="' . esc_url( self::url( $id ) ) . '"' . ( $is ? ' aria-current="page"' : '' ) . '>' . esc_html( Repository::address_text( $id ) ?: get_the_title( $id ) ) . '</a> <span>' . esc_html( $when ) . '</span></li>';
			}
			echo '</ol>';
		} else {
			echo '<p class="fsbo-rv-count">' . esc_html__( 'Nothing is waiting for review.', 'dos-fsbo-core' ) . '</p>';
		}
		$reported = Repository::reported_ids();
		if ( $reported ) {
			/* translators: %d: number of listings. */
			echo '<p class="fsbo-rv-count fsbo-rv-reported">' . esc_html( sprintf( _n( '%d listing reported by visitors', '%d listings reported by visitors', count( $reported ), 'dos-fsbo-core' ), count( $reported ) ) ) . '</p><ol>';
			foreach ( $reported as $rid ) {
				$is = $current && (int) $current->ID === (int) $rid;
				$n  = count( Repository::reports( $rid ) );
				/* translators: %d: number of reports. */
				echo '<li' . ( $is ? ' class="is-current"' : '' ) . '><a href="' . esc_url( self::url( $rid ) ) . '">' . esc_html( Repository::address_text( $rid ) ?: get_the_title( $rid ) ) . '</a> <span>' . esc_html( sprintf( _n( '%d report', '%d reports', $n, 'dos-fsbo-core' ), $n ) ) . '</span></li>';
			}
			echo '</ol>';
		}
		echo '</div>';

		if ( $current ) {
			self::render_listing( $current );
		}
		self::render_seller_requests();
		self::render_recent();
		echo '</div>';
	}

	private static function notice() {
		$state = isset( $_GET['fsbo_review'] ) ? sanitize_key( wp_unslash( $_GET['fsbo_review'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $state ) {
			return;
		}
		if ( 'deleted' === $state ) {
			$key     = 'fsbo_deleted_' . get_current_user_id();
			$address = (string) get_transient( $key );
			delete_transient( $key );
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( '' !== $address ? sprintf( __( 'Deleted permanently: %s, with its photos and messages.', 'dos-fsbo-core' ), $address ) : __( 'Listing deleted permanently, with its photos and messages.', 'dos-fsbo-core' ) ) );
			return;
		}
		if ( 'watch_restore_run' === $state ) {
			$n = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			/* translators: %d: number of homes. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( _n( 'Brought back %d home. The next Zillow sync restores it.', 'Brought back %d homes. The next Zillow sync restores them.', $n, 'dos-fsbo-core' ), $n ) ) );
			return;
		}
		$id      = isset( $_GET['decided'] ) ? absint( $_GET['decided'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'error' !== $state && ! Repository::listing( $id ) ) {
			return;
		}
		$address = $id ? Repository::address_text( $id ) : '';
		if ( 'error' === $state ) {
			$message = isset( $_GET['fsbo_error'] ) ? sanitize_text_field( wp_unslash( $_GET['fsbo_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		} elseif ( 'approve' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s <a href="%s">%s</a></p></div>', esc_html( sprintf( __( 'Approved and live: %s. The seller was emailed.', 'dos-fsbo-core' ), $address ) ), esc_url( get_permalink( $id ) ), esc_html__( 'View it', 'dos-fsbo-core' ) );
		} elseif ( 'watch_pause' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Paused: %s. Only you can resume it.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'watch_dismiss' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Marked not a match: %s. The seller\'s alert is gone.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'watch_pause_none' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf( __( 'Recorded, but %s is not live right now, so nothing was paused.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'watch_resume_cleared' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf( __( 'Cleared the agent-listing pause on %s. It was not paused, so its status was left alone.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'watch_resume_none' === $state ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'That listing has no agent-listing pause to clear.', 'dos-fsbo-core' ) );
		} elseif ( 'watch_restore' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Brought back: %s. The next Zillow sync restores it if it is still listed by its owner.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'watch_resume' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Resumed: %s is live again.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'cleared' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Reports marked handled: %s.', 'dos-fsbo-core' ), $address ) ) );
		} elseif ( 'reject' === $state ) {
			/* translators: %s: address. */
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( sprintf( __( 'Rejected: %s. The seller was emailed the reason.', 'dos-fsbo-core' ), $address ) ) );
		}
	}

	/**
	 * Plain checks shown next to the listing. Each is [ ok|warn|info, text ].
	 *
	 * @param \WP_Post $post Listing.
	 * @return array[]
	 */
	public static function checks( $post ) {
		$out    = array();
		$author = (int) $post->post_author;

		$out[] = Accounts::is_verified( $author )
			? array( 'ok', __( 'Seller confirmed their email address.', 'dos-fsbo-core' ) )
			: array( 'warn', __( 'Seller has not confirmed their email address.', 'dos-fsbo-core' ) );

		if ( Watch::has_reason( $post->ID ) || Watch::confirmed_for( $post->ID ) ) {
			$out[] = array( 'warn', __( 'Agent listing confirmed: the seller said this home is also listed with an agent. Check before approving.', 'dos-fsbo-core' ) );
		}

		$area = Fields::area_errors(
			array(
				'zip'   => (string) Repository::get_field( $post->ID, 'zip' ),
				'state' => (string) Repository::get_field( $post->ID, 'state' ),
			)
		);
		if ( $area ) {
			$out[] = array( 'warn', implode( ' ', array_map( static function ( $field, $message ) { return ucfirst( 'zip' === $field ? 'ZIP code' : $field ) . ' ' . $message; }, array_keys( $area ), $area ) ) );
		} elseif ( Fields::service_area()['zips'] && '' !== (string) Repository::get_field( $post->ID, 'zip' ) ) {
			$out[] = array( 'ok', __( 'ZIP code is in the service area.', 'dos-fsbo-core' ) );
		}

		$city  = (string) Repository::get_field( $post->ID, 'city' );
		$terms = wp_get_object_terms( $post->ID, Data_Model::TAXONOMY, array( 'fields' => 'names' ) );
		$out[] = ! is_wp_error( $terms ) && $terms
			? array( 'ok', sprintf( /* translators: %s: city. */ __( 'Shows on the %s city page.', 'dos-fsbo-core' ), $terms[0] ) )
			: array( 'info', sprintf( /* translators: %s: city typed by the seller. */ __( '"%s" has no city page, so the listing shows only on the home page and in search.', 'dos-fsbo-core' ), $city ) );

		$missing = Repository::missing_for_submit( $post );
		if ( $missing ) {
			$defs  = Fields::definitions();
			$names = array_map(
				static function ( $name ) use ( $defs ) {
					return isset( $defs[ $name ] ) ? $defs[ $name ]['label'] : ( 'photos' === $name ? __( 'Photos', 'dos-fsbo-core' ) : ucfirst( $name ) );
				},
				$missing
			);
			$out[] = array( 'warn', __( 'Missing:', 'dos-fsbo-core' ) . ' ' . implode( ', ', $names ) );
		}

		$photos = count( Repository::photo_ids( $post->ID ) );
		/* translators: %d: number of photos. */
		if ( $photos && count( Photos::placeholder_ids( $post->ID ) ) === $photos ) {
			$out[] = array( 'warn', __( 'Placeholder photo only', 'dos-fsbo-core' ) );
		} else {
			$out[] = array( $photos >= 3 ? 'ok' : 'warn', sprintf( _n( '%d photo.', '%d photos.', $photos, 'dos-fsbo-core' ), $photos ) );
		}

		$text = $post->post_title . "\n" . $post->post_content;
		if ( preg_match( '/[\w.+-]+@[\w-]+\.[\w.]+|https?:\/\/|www\.|\(?\b\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b/i', $text ) ) {
			$out[] = array( 'warn', __( 'The headline or description contains a phone number, email address or link.', 'dos-fsbo-core' ) );
		}

		$dupes = self::same_address( $post );
		if ( $dupes ) {
			/* translators: %d: number of listings. */
			$out[] = array( 'warn', sprintf( _n( 'Another listing has the same street address and ZIP (%d).', 'Other listings have the same street address and ZIP (%d).', count( $dupes ), 'dos-fsbo-core' ), count( $dupes ) ) );
		}

		// Informational: the same address is (or was) on this site as a Zillow home. Helps spot someone listing a home they may not own.
		if ( ! Zillow::is_zillow( $post ) ) {
			foreach ( Zillow::twins_of( $post ) as $twin ) {
				if ( 'trash' === $twin->post_status && (int) get_post_meta( $twin->ID, Zillow::SUPERSEDED, true ) !== (int) $post->ID ) {
					continue;
				}
				// A trashed twin has no edit screen: link to the trash list, searched by its street.
				$link  = 'trash' === $twin->post_status
					? add_query_arg( array( 'post_type' => Data_Model::POST_TYPE, 'post_status' => 'trash', 's' => (string) Repository::get_field( $twin->ID, 'street' ) ), admin_url( 'edit.php' ) )
					: add_query_arg( array( 'post' => $twin->ID, 'action' => 'edit', 'fsbo_classic' => 1 ), admin_url( 'post.php' ) );
				$out[] = array( 'info', __( 'Matches a Zillow home on this site', 'dos-fsbo-core' ), $link );
				break;
			}
		}

		// Approving delivers these, so the reviewer should be sure this is the owner.
		$waiting = Zillow::is_zillow( $post ) ? 0 : Held_Messages::waiting_for( $post );
		if ( $waiting ) {
			/* translators: %d: number of messages. */
			$out[] = array( 'warn', sprintf( _n( '%d buyer message is waiting for the owner of this home. Approving delivers it, so check that this seller is the owner.', '%d buyer messages are waiting for the owner of this home. Approving delivers them, so check that this seller is the owner.', $waiting, 'dos-fsbo-core' ), $waiting ), current_user_can( 'manage_options' ) ? Held_Messages::admin_url() : '' );
		}

		$zcheck = Zillow_Import::review_check( $post );
		if ( $zcheck ) {
			$out[] = $zcheck;
		}

		$reports = Repository::reports( $post->ID );
		if ( $reports ) {
			/* translators: %d: number of reports. */
			$out[] = array( 'warn', sprintf( _n( 'Reported by a visitor (%d report). See Reports below.', 'Reported by visitors (%d reports). See Reports below.', count( $reports ), 'dos-fsbo-core' ), count( $reports ) ) );
		}

		$user = get_userdata( $author );
		if ( $user ) {
			$others = count( Repository::owner_posts( $author ) ) - 1;
			/* translators: 1: time since sign-up, 2: number of other listings. */
			$out[] = array( 'info', sprintf( __( 'Account created %1$s ago; %2$d other listing(s).', 'dos-fsbo-core' ), human_time_diff( strtotime( $user->user_registered ) ), max( 0, $others ) ) );
		}
		return $out;
	}

	/** Other listings, in any listing status, with the same street and ZIP. */
	private static function same_address( $post ) {
		$street = strtolower( trim( (string) Repository::get_field( $post->ID, 'street' ) ) );
		$zip    = substr( (string) Repository::get_field( $post->ID, 'zip' ), 0, 5 );
		if ( '' === $street || '' === $zip ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				// Every listing status: 'any' would skip the non-public ones (rejected, sold, expired…).
				'post_status'    => array_keys( Data_Model::statuses() ),
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'post__not_in'   => array( $post->ID ),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Fields::meta_key( 'zip' ),
						'value'   => $zip,
						'compare' => 'LIKE',
					),
					array(
						'key'   => Fields::meta_key( 'street' ),
						'value' => (string) Repository::get_field( $post->ID, 'street' ),
					),
				),
			)
		);
		return array_values(
			array_filter(
				$ids,
				static function ( $id ) use ( $street ) {
					return strtolower( trim( (string) Repository::get_field( $id, 'street' ) ) ) === $street;
				}
			)
		);
	}

	private static function render_listing( $post ) {
		$id       = (int) $post->ID;
		$statuses = Data_Model::statuses();
		$status   = isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ]['label'] : $post->post_status;
		$author   = get_userdata( (int) $post->post_author );
		$sub      = (int) Repository::get_field( $id, 'submitted_ts' );

		echo '<div class="fsbo-rv-main">';
		echo '<div class="fsbo-rv-listing">';
		echo '<p class="fsbo-rv-status"><span class="fsbo-rv-pill">' . esc_html( $status ) . '</span>';
		if ( $sub ) {
			/* translators: %s: date and time. */
			echo ' ' . esc_html( sprintf( __( 'Submitted %s', 'dos-fsbo-core' ), wp_date( 'M j, Y g:i a', $sub ) ) );
		}
		echo '</p>';
		echo '<h2>' . esc_html( Repository::address_text( $id ) ) . '</h2>';
		echo '<p class="fsbo-rv-price">' . esc_html( Public_Pages::format_price( Repository::get_field( $id, 'price' ) ) ?: __( 'No price', 'dos-fsbo-core' ) ) . ' <span>' . esc_html( Public_Pages::facts_line( $id ) ) . '</span></p>';

		$photos = Repository::photos( $id );
		if ( $photos ) {
			echo '<ul class="fsbo-rv-photos">';
			foreach ( $photos as $i => $photo ) {
				echo '<li><a href="' . esc_url( $photo['url'] ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $photo['thumb'] ) . '" alt="' . esc_attr( sprintf( /* translators: %d: photo number. */ __( 'Photo %d', 'dos-fsbo-core' ), $i + 1 ) ) . '" loading="lazy"></a>' . ( 0 === $i ? '<span>' . esc_html__( 'Cover', 'dos-fsbo-core' ) . '</span>' : '' ) . '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p class="fsbo-rv-empty">' . esc_html__( 'No photos.', 'dos-fsbo-core' ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Headline', 'dos-fsbo-core' ) . '</h3><p class="fsbo-rv-headline">' . esc_html( $post->post_title ) . '</p>';
		echo '<h3>' . esc_html__( 'Description', 'dos-fsbo-core' ) . '</h3>';
		echo '' !== trim( $post->post_content ) ? '<div class="fsbo-rv-desc">' . wp_kses_post( wpautop( esc_html( $post->post_content ) ) ) . '</div>' : '<p class="fsbo-rv-empty">' . esc_html__( 'None.', 'dos-fsbo-core' ) . '</p>';

		echo '<h3>' . esc_html__( 'Details', 'dos-fsbo-core' ) . '</h3><table class="fsbo-rv-facts">';
		$defs = Fields::definitions();
		foreach ( array( 'property_type', 'beds', 'baths', 'sqft', 'lot_sqft', 'year_built', 'hoa_monthly', 'unit', 'virtual_tour_url' ) as $name ) {
			$value = Repository::get_field( $id, $name );
			if ( '' === $value || null === $value ) {
				continue;
			}
			if ( 'property_type' === $name && isset( Fields::PROPERTY_TYPES[ $value ] ) ) {
				$value = Fields::PROPERTY_TYPES[ $value ];
			}
			$cell = 'virtual_tour_url' === $name ? '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $value ) . '</a>' : esc_html( is_numeric( $value ) && in_array( $defs[ $name ]['type'], array( 'int', 'float' ), true ) && 'year_built' !== $name ? number_format_i18n( (float) $value, floor( (float) $value ) == (float) $value ? 0 : 1 ) : $value ); // phpcs:ignore Universal.Operators.StrictComparisons
			echo '<tr><th>' . esc_html( $defs[ $name ]['label'] ) . '</th><td>' . $cell . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</table>';

		$features = Repository::get_field( $id, 'features' );
		if ( is_array( $features ) && $features ) {
			$details = Repository::get_field( $id, 'feature_details' );
			echo '<h3>' . esc_html__( 'Features', 'dos-fsbo-core' ) . '</h3><ul class="fsbo-rv-features">';
			foreach ( $features as $feature ) {
				$more = Fields::feature_detail_text( $details, $feature );
				echo '<li><strong>' . esc_html( $feature ) . '</strong>' . ( '' !== $more ? ' <span>' . esc_html( $more ) . '</span>' : '' ) . '</li>';
			}
			echo '</ul>';
		}

		$open = Repository::get_field( $id, 'open_houses' );
		if ( is_array( $open ) && $open ) {
			echo '<h3>' . esc_html__( 'Open houses', 'dos-fsbo-core' ) . '</h3><ul>';
			foreach ( $open as $row ) {
				if ( empty( $row['start_ts'] ) || empty( $row['end_ts'] ) ) {
					continue;
				}
				echo '<li>' . esc_html( wp_date( 'D M j, g:i a', (int) $row['start_ts'] ) . ' – ' . wp_date( 'g:i a', (int) $row['end_ts'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';

		// Side: checks, seller, decision.
		echo '<div class="fsbo-rv-side">';
		echo '<div class="fsbo-rv-box"><h3>' . esc_html__( 'Checks', 'dos-fsbo-core' ) . '</h3><ul class="fsbo-rv-checks">';
		foreach ( self::checks( $post ) as $check ) {
			$mark = array( 'ok' => '✓', 'warn' => '!', 'info' => 'i' )[ $check[0] ];
			echo '<li class="is-' . esc_attr( $check[0] ) . '"><span aria-hidden="true">' . esc_html( $mark ) . '</span> ' . esc_html( $check[1] ) . ( ! empty( $check[2] ) ? ' <a href="' . esc_url( $check[2] ) . '">' . esc_html__( 'Open it', 'dos-fsbo-core' ) . '</a>' : '' ) . '</li>';
		}
		echo '</ul></div>';

		$reports = Repository::reports( $id );
		if ( $reports ) {
			$reasons = Repository::report_reasons();
			echo '<div class="fsbo-rv-box fsbo-rv-reports"><h3>' . esc_html__( 'Reports from visitors', 'dos-fsbo-core' ) . '</h3><ul>';
			foreach ( $reports as $report ) {
				echo '<li><strong>' . esc_html( isset( $reasons[ $report['reason'] ] ) ? $reasons[ $report['reason'] ] : $report['reason'] ) . '</strong><br><span class="fsbo-rv-when">' . esc_html( wp_date( 'M j, Y g:i a', (int) $report['ts'] ) ) . '</span>';
				if ( '' !== (string) $report['details'] ) {
					echo '<br>' . esc_html( $report['details'] );
				}
				if ( '' !== (string) $report['email'] ) {
					echo '<br><a href="mailto:' . esc_attr( $report['email'] ) . '">' . esc_html( $report['email'] ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_clear_reports"><input type="hidden" name="post" value="' . (int) $id . '">';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'fsbo_clear_reports_' . $id ) ) . '">';
			echo '<button class="button">' . esc_html__( 'Mark reports handled', 'dos-fsbo-core' ) . '</button></form></div>';
		}

		if ( $author ) {
			echo '<div class="fsbo-rv-box"><h3>' . esc_html__( 'Seller', 'dos-fsbo-core' ) . '</h3><p>' . esc_html( $author->display_name ) . '<br><a href="mailto:' . esc_attr( $author->user_email ) . '">' . esc_html( $author->user_email ) . '</a></p></div>';
		}

		self::render_activity( $post );

		echo '<div class="fsbo-rv-box fsbo-rv-decide">';
		if ( 'pending' === $post->post_status ) {
			$action = esc_url( admin_url( 'admin-post.php' ) );
			echo '<h3>' . esc_html__( 'Decision', 'dos-fsbo-core' ) . '</h3>';
			echo '<form method="post" action="' . $action . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<input type="hidden" name="action" value="fsbo_review"><input type="hidden" name="post" value="' . (int) $id . '">';
			wp_nonce_field( 'fsbo_review_' . $id, '_wpnonce', true, true );
			echo '<p><button class="button button-primary button-hero" name="decision" value="approve">' . esc_html__( 'Approve and publish', 'dos-fsbo-core' ) . '</button></p>';
			echo '</form>';
			echo '<form method="post" action="' . $action . '" class="fsbo-rv-reject">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<input type="hidden" name="action" value="fsbo_review"><input type="hidden" name="post" value="' . (int) $id . '"><input type="hidden" name="decision" value="reject">';
			// Second form on the page: same nonce, without wp_nonce_field's duplicate id="_wpnonce".
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'fsbo_review_' . $id ) ) . '">';
			echo '<p><label for="fsbo-rv-reason"><strong>' . esc_html__( 'Or reject it. Reason (emailed to the seller):', 'dos-fsbo-core' ) . '</strong></label>';
			echo '<textarea id="fsbo-rv-reason" name="reason" rows="4" class="widefat" required></textarea></p>';
			echo '<p><button class="button">' . esc_html__( 'Reject with this reason', 'dos-fsbo-core' ) . '</button></p>';
			echo '</form>';
		} else {
			/* translators: %s: status. */
			echo '<p>' . esc_html( sprintf( __( 'This listing is %s, so there is nothing to decide.', 'dos-fsbo-core' ), strtolower( $status ) ) ) . '</p>';
			$reason = (string) Repository::get_field( $id, 'reject_reason' );
			if ( '' !== $reason ) {
				echo '<p><strong>' . esc_html__( 'Rejection reason:', 'dos-fsbo-core' ) . '</strong><br>' . esc_html( $reason ) . '</p>';
			}
		}
		echo '<p class="fsbo-rv-links">';
		if ( 'publish' === $post->post_status ) {
			echo '<a href="' . esc_url( get_permalink( $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View the live listing', 'dos-fsbo-core' ) . '</a><br>';
		} else {
			echo '<a href="' . esc_url( get_preview_post_link( $id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Preview as buyers will see it', 'dos-fsbo-core' ) . '</a><br>';
		}
		echo '<a href="' . esc_url( Lifecycle::builder_url( $id ) ) . '">' . esc_html__( 'Edit this listing (photos, details, description)', 'dos-fsbo-core' ) . '</a><br>';
		echo '<a class="fsbo-rv-advanced" href="' . esc_url( add_query_arg( array( 'post' => $id, 'action' => 'edit', 'fsbo_classic' => 1 ), admin_url( 'post.php' ) ) ) . '">' . esc_html__( 'Advanced: raw fields in WordPress', 'dos-fsbo-core' ) . '</a></p>';
		echo '</div>';
		if ( current_user_can( 'delete_post', $id ) ) {
			self::render_delete( $post );
		}
		echo '</div></div>';
	}

	/** Read-only: the seller's showings and offers log, and any listing agent requests. */
	private static function render_activity( $post ) {
		$id       = (int) $post->ID;
		$summary  = Activity::summary( $id );
		$entries  = Activity::entries( $id );
		// The seller's own requests from before there was a listing belong here too.
		$requests = array_merge( Agent_Requests::seller_requests( (int) $post->post_author ), Agent_Requests::requests( $id ) );
		usort(
			$requests,
			static function ( $a, $b ) {
				return (int) $a['ts'] - (int) $b['ts'];
			}
		);
		if ( ! $entries && ! $requests ) {
			return;
		}
		if ( $entries ) {
			echo '<div class="fsbo-rv-box fsbo-rv-activity"><h3>' . esc_html__( 'Showings and offers', 'dos-fsbo-core' ) . '</h3>';
			echo '<p>' . esc_html( Activity::totals_text( $summary ) ) . '</p><ul>';
			foreach ( $entries as $row ) {
				echo '<li><span class="fsbo-rv-when">' . esc_html( $row['happened_on'] ) . '</span> ' . esc_html( Activity::entry_line( $row ) );
				if ( '' !== (string) $row['note'] ) {
					echo '<br>' . esc_html( $row['note'] );
				}
				echo '</li>';
			}
			echo '</ul></div>';
		}
		if ( $requests ) {
			echo '<div class="fsbo-rv-box fsbo-rv-agent"><h3>' . esc_html__( 'Listing agent requests', 'dos-fsbo-core' ) . '</h3><ul>';
			foreach ( array_reverse( $requests ) as $req ) {
				$delivery = self::delivery_text( $req );
				echo '<li><span class="fsbo-rv-when">' . esc_html( wp_date( 'M j, Y g:i a', (int) $req['ts'] ) ) . '</span><br>' . esc_html( sprintf( /* translators: 1: phone, 2: best time. */ __( '%1$s, best time: %2$s', 'dos-fsbo-core' ), $req['phone'], $req['best_time'] ) ) . '<br>' . esc_html( $delivery );
				if ( ! empty( $req['attempts'] ) && (int) $req['attempts'] > 1 ) {
					/* translators: %d: number of delivery attempts. */
					echo ' (' . esc_html( sprintf( _n( '%d attempt', '%d attempts', (int) $req['attempts'], 'dos-fsbo-core' ), (int) $req['attempts'] ) ) . ')';
				}
				echo '</li>';
			}
			echo '</ul></div>';
		}
	}

	/** "email sent" or "email failed", and the same for the webhook when there is one. */
	private static function delivery_text( array $req ) {
		return ( ! empty( $req['email_ok'] ) ? __( 'email sent', 'dos-fsbo-core' ) : __( 'email failed', 'dos-fsbo-core' ) ) . ( ! empty( $req['webhook'] ) ? ', ' . ( ! empty( $req['webhook_ok'] ) ? __( 'webhook sent', 'dos-fsbo-core' ) : __( 'webhook failed', 'dos-fsbo-core' ) ) : '' );
	}

	/** Requests from sellers with no active listing: they have no listing page here to show on. */
	private static function render_seller_requests() {
		$requests = Agent_Requests::recent_seller_requests();
		if ( ! $requests ) {
			return;
		}
		echo '<h2 class="fsbo-rv-recent-title">' . esc_html__( 'Agent requests with no listing', 'dos-fsbo-core' ) . '</h2><table class="widefat striped fsbo-rv-recent"><tbody>';
		foreach ( $requests as $req ) {
			$user = get_userdata( (int) $req['user_id'] );
			echo '<tr><td>' . esc_html( wp_date( 'M j, Y g:i a', (int) $req['ts'] ) ) . '</td><td>' . esc_html( $user ? $user->display_name : '' ) . '</td><td>' . esc_html( self::delivery_text( $req ) ) . '</td><td>' . esc_html( $req['id'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** "Delete permanently" box: a confirm tick and a red button. */
	private static function render_delete( $post ) {
		$id = (int) $post->ID;
		echo '<div class="fsbo-rv-box fsbo-rv-delete"><details><summary>' . esc_html__( 'Delete permanently', 'dos-fsbo-core' ) . '</summary>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="fsbo_delete_listing"><input type="hidden" name="post" value="' . (int) $id . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'fsbo_delete_listing_' . $id ) ) . '">';
		echo '<p>' . esc_html__( 'Removes this listing, its photos and its buyer messages for good. It skips the trash and cannot be undone. The seller is not emailed.', 'dos-fsbo-core' ) . '</p>';
		if ( 'publish' === $post->post_status ) {
			echo '<p>' . esc_html__( 'It is live now: its page will stop working instead of sending visitors to the city page.', 'dos-fsbo-core' ) . '</p>';
		}
		if ( Zillow::is_zillow( $post ) ) {
			echo '<p>' . esc_html__( 'This is a Zillow home. If it is still in the Zillow feed, the next sync will add it back.', 'dos-fsbo-core' ) . '</p>';
		}
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Yes, delete it permanently.', 'dos-fsbo-core' ) . '</label></p>';
		echo '<p><button class="button fsbo-rv-delete-btn">' . esc_html__( 'Delete permanently', 'dos-fsbo-core' ) . '</button></p>';
		echo '</form></details></div>';
	}

	/** The last few decided listings, newest first. */
	private static function render_recent() {
		$recent = get_posts(
			array(
				'post_type'      => Data_Model::POST_TYPE,
				'post_status'    => array( 'publish', Data_Model::ST_REJECTED ),
				'posts_per_page' => 8,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				// Zillow homes are never reviewed.
				'meta_query'     => Zillow::not_zillow_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		if ( ! $recent ) {
			return;
		}
		$statuses = Data_Model::statuses();
		echo '<h2 class="fsbo-rv-recent-title">' . esc_html__( 'Recently decided', 'dos-fsbo-core' ) . '</h2><table class="widefat striped fsbo-rv-recent"><tbody>';
		foreach ( $recent as $post ) {
			$label = isset( $statuses[ $post->post_status ] ) ? $statuses[ $post->post_status ]['label'] : $post->post_status;
			echo '<tr><td><a href="' . esc_url( self::url( $post->ID ) ) . '">' . esc_html( Repository::address_text( $post->ID ) ?: $post->post_title ) . '</a></td><td>' . esc_html( $label ) . '</td><td>' . esc_html( human_time_diff( strtotime( $post->post_modified_gmt . ' UTC' ) ) ) . ' ' . esc_html__( 'ago', 'dos-fsbo-core' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function styles() {
		echo '<style>
.fsbo-rv-queue{margin:12px 0 16px;padding:12px 16px;background:#fff;border:1px solid #dcdcde;border-radius:8px}
.fsbo-rv-count{margin:0 0 6px;font-weight:600}
.fsbo-rv-queue ol{margin:0 0 0 20px}
.fsbo-rv-queue li{margin:2px 0}
.fsbo-rv-queue li span{color:#646970}
.fsbo-rv-queue li.is-current a{font-weight:600}
.fsbo-rv-main{display:grid;grid-template-columns:minmax(0,1fr);gap:16px;align-items:start}
@media (min-width:1100px){.fsbo-rv-main{grid-template-columns:minmax(0,1fr) 340px}}
.fsbo-rv-listing,.fsbo-rv-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px}
.fsbo-rv-side{display:grid;gap:16px}
.fsbo-rv-listing h2{margin:4px 0 4px;font-size:22px}
.fsbo-rv-listing h3,.fsbo-rv-box h3{margin:18px 0 6px;font-size:14px}
.fsbo-rv-box h3{margin-top:0}
.fsbo-rv-pill{display:inline-block;padding:2px 8px;border-radius:999px;background:#f0f6fc;border:1px solid #c5d9ed;font-size:12px}
.fsbo-rv-price{font-size:18px;font-weight:600;margin:0 0 12px}
.fsbo-rv-price span{font-size:14px;font-weight:400;color:#50575e;margin-left:8px}
.fsbo-rv-photos{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
.fsbo-rv-photos li{position:relative;margin:0}
.fsbo-rv-photos img{display:block;width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:6px}
.fsbo-rv-photos li span{position:absolute;left:6px;top:6px;background:#fff;border-radius:999px;padding:1px 8px;font-size:11px;font-weight:600}
.fsbo-rv-headline{font-size:15px;font-weight:600;margin:0}
.fsbo-rv-desc p{margin:0 0 8px;max-width:70ch}
.fsbo-rv-facts th{text-align:left;font-weight:400;color:#50575e;padding:3px 16px 3px 0}
.fsbo-rv-facts td{padding:3px 0}
.fsbo-rv-features{columns:2;margin:0}
.fsbo-rv-features li{break-inside:avoid}
.fsbo-rv-features span{color:#50575e}
.fsbo-rv-empty{color:#646970;font-style:italic}
.fsbo-rv-checks{margin:0}
.fsbo-rv-checks li{display:flex;gap:8px;align-items:flex-start;margin:0 0 6px}
.fsbo-rv-checks li>span{flex:0 0 18px;height:18px;border-radius:50%;text-align:center;font-size:11px;line-height:18px;font-weight:700;color:#fff}
.fsbo-rv-checks .is-ok>span{background:#00a32a}
.fsbo-rv-checks .is-warn>span{background:#d63638}
.fsbo-rv-checks .is-info>span{background:#72aee6}
.fsbo-rv-decide .button-hero{width:100%;text-align:center}
.fsbo-rv-reject{margin-top:12px;padding-top:12px;border-top:1px solid #f0f0f1}
.fsbo-rv-links{margin:12px 0 0}
.fsbo-rv-recent-title{margin-top:28px}
.fsbo-rv-reported{margin-top:10px;color:#b32d2e}
.fsbo-rv-reports ul{margin:0 0 10px}
.fsbo-rv-reports li{margin:0 0 10px;padding-bottom:8px;border-bottom:1px solid #f0f0f1}
.fsbo-rv-when{color:#646970;font-size:12px}
.fsbo-rv-recent{max-width:900px}
.fsbo-rv-delete summary{cursor:pointer;font-weight:600;color:#b32d2e}
.fsbo-rv-delete form{margin-top:8px}
.fsbo-rv-delete .fsbo-rv-delete-btn{color:#fff;background:#b32d2e;border-color:#b32d2e}
.fsbo-rv-delete .fsbo-rv-delete-btn:hover,.fsbo-rv-delete .fsbo-rv-delete-btn:focus{color:#fff;background:#8a2424;border-color:#8a2424}
</style>';
	}
}
