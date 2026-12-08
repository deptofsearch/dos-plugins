<?php
/**
 * Settings → SAAB Gallery: the switch, the index page, the post lightbox, and the FooGallery import.
 * Also the "Photos" box on a gallery's edit screen and the list-table columns.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE = 'dos-saab-gallery';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_saab_gallery_dry_run', array( __CLASS__, 'import_dry_run' ) );
		add_action( 'admin_post_saab_gallery_live', array( __CLASS__, 'import_live' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_' . Gallery::POST_TYPE, array( __CLASS__, 'save_meta_box' ) );
		add_filter( 'manage_' . Gallery::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Gallery::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( DOS_SAAB_GALLERY_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'dos-saab-gallery' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_options_page( __( 'SAAB Gallery', 'dos-saab-gallery' ), __( 'SAAB Gallery', 'dos-saab-gallery' ), 'manage_options', self::PAGE, array( __CLASS__, 'page' ) );
	}

	public static function register() {
		register_setting(
			self::PAGE,
			Gallery::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => Gallery::defaults(),
			)
		);
	}

	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$old = Gallery::settings();
		$out = array(
			'on'       => ! empty( $in['on'] ),
			'page_id'  => absint( $in['page_id'] ?? 0 ),
			'lightbox' => ! empty( $in['lightbox'] ),
			'per_page' => max( 12, min( 200, (int) ( $in['per_page'] ?? 48 ) ) ),
			'autofill' => ! empty( $in['autofill'] ),
		);
		if ( $out['on'] !== (bool) $old['on'] ) {
			Gallery::request_flush();
		}
		return $out;
	}

	/* ---------------------------------------------------------------- settings page */

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s       = Gallery::settings();
		$name    = Gallery::OPTION;
		$count   = wp_count_posts( Gallery::POST_TYPE );
		$live    = (int) ( $count->publish ?? 0 );
		$receipt = Importer::receipt();
		?>
<div class="wrap">
	<h1><?php esc_html_e( 'Shot and a Beer photo galleries', 'dos-saab-gallery' ); ?></h1>
	<p><?php esc_html_e( 'While switched on, the Photo Galleries page and every /photo-galleries/gallery/… address are drawn by this plugin instead of FooGallery. Nothing of FooGallery\'s is changed: switch this off and FooGallery answers again.', 'dos-saab-gallery' ); ?></p>
	<p>
		<?php if ( Render::preview_url() ) : ?>
			<a class="button" href="<?php echo esc_url( Render::preview_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview the gallery index', 'dos-saab-gallery' ); ?></a>
		<?php endif; ?>
		<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Gallery::POST_TYPE ) ); ?>">
			<?php
			/* translators: %d: number of galleries */
			echo esc_html( sprintf( __( 'Galleries (%d published)', 'dos-saab-gallery' ), $live ) );
			?>
		</a>
	</p>
	<p class="description"><?php esc_html_e( 'While switched off, only editors can open the index preview and the gallery pages (each gallery\'s "View" link).', 'dos-saab-gallery' ); ?></p>

	<form method="post" action="options.php">
		<?php settings_fields( self::PAGE ); ?>
		<table class="form-table" role="presentation">
			<tr><th scope="row"><?php esc_html_e( 'Gallery pages', 'dos-saab-gallery' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[on]" value="1" <?php checked( $s['on'] ); ?>> <?php esc_html_e( 'Serve the photo galleries from this plugin', 'dos-saab-gallery' ); ?></label>
				<?php if ( ! $live ) : ?>
					<p class="description"><strong><?php esc_html_e( 'No galleries are published yet. Run the import below before switching this on.', 'dos-saab-gallery' ); ?></strong></p>
				<?php endif; ?></td></tr>
			<tr><th scope="row"><label for="saab-g-page"><?php esc_html_e( 'Gallery index page', 'dos-saab-gallery' ); ?></label></th>
				<td><?php
				wp_dropdown_pages(
					array(
						'name'              => $name . '[page_id]', // phpcs:ignore WordPress.Security.EscapeOutput
						'id'                => 'saab-g-page',
						'selected'          => (int) $s['page_id'], // phpcs:ignore WordPress.Security.EscapeOutput
						'show_option_none'  => __( '— None —', 'dos-saab-gallery' ), // phpcs:ignore WordPress.Security.EscapeOutput
						'option_none_value' => '0',
					)
				);
				?>
				<p class="description"><?php esc_html_e( 'The page that lists every gallery. Defaults to the page at /photo-galleries/.', 'dos-saab-gallery' ); ?></p></td></tr>
			<tr><th scope="row"><label for="saab-g-per-page"><?php esc_html_e( 'Photos before "Show more"', 'dos-saab-gallery' ); ?></label></th>
				<td><input id="saab-g-per-page" type="number" min="12" max="200" class="small-text" name="<?php echo esc_attr( $name ); ?>[per_page]" value="<?php echo esc_attr( (string) $s['per_page'] ); ?>"></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Lightbox in posts', 'dos-saab-gallery' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[lightbox]" value="1" <?php checked( $s['lightbox'] ); ?>> <?php esc_html_e( 'Open linked photos in posts in this plugin\'s lightbox (replaces FooBox)', 'dos-saab-gallery' ); ?></label>
				<?php if ( $s['lightbox'] && Lightbox::foobox_active() ) : ?>
					<p class="description"><strong><?php esc_html_e( 'Waiting: FooBox is still active, so this lightbox stays off to avoid two viewers opening at once. Deactivate FooBox to hand over.', 'dos-saab-gallery' ); ?></strong></p>
				<?php endif; ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'New photos', 'dos-saab-gallery' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[autofill]" value="1" <?php checked( $s['autofill'] ); ?>> <?php esc_html_e( 'Add new photos to galleries', 'dos-saab-gallery' ); ?></label>
				<p class="description"><?php esc_html_e( 'A couple of minutes after a photo is uploaded, or when its title changes or a review showing it is published, it goes in the gallery its title, file name or review points to. Photos that fit more than one restaurant wait on the Needs a decision screen.', 'dos-saab-gallery' ); ?>
				<a href="<?php echo esc_url( Decisions::url() ); ?>"><?php esc_html_e( 'Needs a decision', 'dos-saab-gallery' ); ?></a></p></td></tr>
		</table>
		<?php submit_button(); ?>
	</form>

	<h2><?php esc_html_e( 'Import from FooGallery', 'dos-saab-gallery' ); ?></h2>
	<p><?php esc_html_e( 'Creates one gallery here for each FooGallery gallery, with the same address, photos and order. FooGallery itself is not changed. Running it again updates the photo lists of galleries already imported and leaves your edits to titles and descriptions alone.', 'dos-saab-gallery' ); ?></p>
		<?php self::notices(); ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
		<input type="hidden" name="action" value="saab_gallery_dry_run">
		<?php wp_nonce_field( 'saab_gallery_dry_run' ); ?>
		<?php submit_button( __( '1. Dry run (changes nothing)', 'dos-saab-gallery' ), 'secondary', 'submit', false ); ?>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
		<input type="hidden" name="action" value="saab_gallery_live">
		<?php wp_nonce_field( 'saab_gallery_live' ); ?>
		<?php
		$fresh = $receipt && ( time() - (int) $receipt['at'] ) <= Importer::RECEIPT_TTL;
		submit_button( __( '2. Import for real', 'dos-saab-gallery' ), 'primary', 'submit', false, $fresh ? array() : array( 'disabled' => 'disabled' ) );
		?>
	</form>
	<p class="description"><?php esc_html_e( 'The real import is only allowed within 24 hours of a dry run, and only if nothing changed since. Otherwise run the dry run again.', 'dos-saab-gallery' ); ?></p>
		<?php
		if ( $receipt ) {
			self::report( $receipt );
		}
		?>
</div>
		<?php
	}

	private static function notices() {
		$msg = isset( $_GET['saab_g'] ) ? sanitize_key( $_GET['saab_g'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$map = array(
			'dry'     => array( 'info', __( 'Dry run finished. Nothing was changed. Check the table below, then run the real import.', 'dos-saab-gallery' ) ),
			'done'    => array( 'success', __( 'Import finished. Open a few galleries with their "View" link, then switch the gallery pages on.', 'dos-saab-gallery' ) ),
			'stale'   => array( 'error', __( 'Not imported: the dry run is more than 24 hours old, or FooGallery or the restaurant pages changed since. Run the dry run again.', 'dos-saab-gallery' ) ),
			'nothing' => array( 'warning', __( 'No FooGallery galleries were found.', 'dos-saab-gallery' ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $map[ $msg ][0] ), esc_html( $map[ $msg ][1] ) );
		}
	}

	/** The last dry run: totals, then every gallery with what will happen to it. */
	private static function report( array $receipt ) {
		$plan = Importer::current_plan();
		$s    = Importer::summary( $plan );
		?>
	<h3><?php
		/* translators: %s: date and time */
		echo esc_html( sprintf( __( 'Last dry run: %s', 'dos-saab-gallery' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $receipt['at'] ) ) );
	?></h3>
	<p><?php
		echo esc_html(
			sprintf(
				/* translators: 1: galleries, 2: photos, 3: to create, 4: to update, 5: unchanged, 6: skipped, 7: unmatched */
				__( '%1$d FooGallery galleries, %2$d photos. Create %3$d, update %4$d, already the same %5$d, skip %6$d (no photos). %7$d have no matching restaurant page yet: they still import, without the restaurant link.', 'dos-saab-gallery' ),
				$s['galleries'],
				$s['photos'],
				$s['create'],
				$s['update'],
				$s['same'],
				$s['skip'],
				$s['unmatched']
			)
		);
	?></p>
	<table class="widefat striped" style="max-width:1000px">
		<thead><tr>
			<th><?php esc_html_e( 'Gallery', 'dos-saab-gallery' ); ?></th>
			<th><?php esc_html_e( 'Address', 'dos-saab-gallery' ); ?></th>
			<th><?php esc_html_e( 'Photos', 'dos-saab-gallery' ); ?></th>
			<th><?php esc_html_e( 'Restaurant page', 'dos-saab-gallery' ); ?></th>
			<th><?php esc_html_e( 'Action', 'dos-saab-gallery' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( $plan as $row ) : ?>
			<tr>
				<td><?php echo esc_html( $row['title'] ); ?></td>
				<td><code>/<?php echo esc_html( Gallery::BASE . '/' . $row['slug'] ); ?>/</code></td>
				<td><?php echo esc_html( (string) count( $row['ids'] ) ); ?></td>
				<td><?php echo $row['restaurant_id'] ? '<a href="' . esc_url( get_edit_post_link( $row['restaurant_id'] ) ) . '">' . esc_html( get_the_title( $row['restaurant_id'] ) ) . '</a>' : '<em>' . esc_html__( 'none matched', 'dos-saab-gallery' ) . '</em>'; ?></td>
				<td><?php echo esc_html( $row['action'] . ( $row['note'] ? ' (' . $row['note'] . ')' : '' ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
		<?php
	}

	/* ---------------------------------------------------------------- import handlers */

	private static function check( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dos-saab-gallery' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function import_dry_run() {
		self::check( 'saab_gallery_dry_run' );
		$plan = Importer::dry_run();
		wp_safe_redirect( self::url( array( 'saab_g' => $plan ? 'dry' : 'nothing' ) ) );
		exit;
	}

	/**
	 * First request: checks the dry-run receipt against the plan as it stands now, then starts. Each later request
	 * carries the offset and a fresh nonce, and does the next 20 galleries.
	 */
	public static function import_live() {
		self::check( 'saab_gallery_live' );
		$offset = isset( $_REQUEST['offset'] ) ? absint( $_REQUEST['offset'] ) : 0;
		$plan   = Importer::current_plan();

		if ( 0 === $offset ) {
			if ( ! Importer::live_allowed( Importer::receipt(), Importer::fingerprint( $plan ), time() ) ) {
				wp_safe_redirect( self::url( array( 'saab_g' => 'stale' ) ) );
				exit;
			}
			// One live run per dry run: the receipt is spent as soon as the run starts.
			delete_option( Importer::RECEIPT );
		}

		$next = Importer::live_chunk( $plan, $offset );
		if ( null === $next ) {
			Gallery::request_flush();
			wp_safe_redirect( self::url( array( 'saab_g' => 'done' ) ) );
			exit;
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'action'   => 'saab_gallery_live',
					'offset'   => $next,
					'_wpnonce' => wp_create_nonce( 'saab_gallery_live' ),
				),
				admin_url( 'admin-post.php' )
			)
		);
		exit;
	}

	/* ---------------------------------------------------------------- gallery edit screen */

	public static function meta_box() {
		add_meta_box( 'saab-gallery-photos', __( 'Photos', 'dos-saab-gallery' ), array( __CLASS__, 'render_meta_box' ), Gallery::POST_TYPE, 'normal', 'high' );
	}

	public static function render_meta_box( $post ) {
		$ids = Gallery::ids( $post->ID );
		$rid = (int) get_post_meta( $post->ID, Gallery::META_RESTAURANT, true );
		wp_nonce_field( 'saab_gallery_meta', 'saab_gallery_meta_nonce' );
		?>
<p><label for="saab-g-ids"><strong><?php esc_html_e( 'Photo IDs, in order', 'dos-saab-gallery' ); ?></strong></label><br>
<textarea id="saab-g-ids" name="saab_gallery_ids" rows="4" class="large-text code"><?php echo esc_textarea( implode( ', ', $ids ) ); ?></textarea>
<span class="description"><?php esc_html_e( 'Media Library attachment IDs, comma-separated. The first is the cover unless a featured image is set.', 'dos-saab-gallery' ); ?></span></p>
<p><label for="saab-g-rest"><strong><?php esc_html_e( 'Restaurant page ID', 'dos-saab-gallery' ); ?></strong></label><br>
<input id="saab-g-rest" name="saab_gallery_restaurant" type="number" min="0" value="<?php echo $rid ? esc_attr( (string) $rid ) : ''; ?>" style="width:10em">
		<?php if ( $rid && get_post( $rid ) ) : ?>
	<a href="<?php echo esc_url( get_edit_post_link( $rid ) ); ?>"><?php echo esc_html( get_the_title( $rid ) ); ?></a>
		<?php endif; ?></p>
<div style="display:flex;flex-wrap:wrap;gap:4px">
		<?php
		foreach ( array_slice( $ids, 0, 60 ) as $id ) {
			echo wp_get_attachment_image( $id, array( 72, 72 ), false, array( 'title' => (string) $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		if ( count( $ids ) > 60 ) {
			/* translators: %d: photos not shown */
			echo '<span>' . esc_html( sprintf( __( '+ %d more', 'dos-saab-gallery' ), count( $ids ) - 60 ) ) . '</span>';
		}
		?>
</div>
		<?php
	}

	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['saab_gallery_meta_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['saab_gallery_meta_nonce'] ), 'saab_gallery_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['saab_gallery_ids'] ) ) {
			Gallery::save_ids( $post_id, Gallery::parse_ids( sanitize_textarea_field( wp_unslash( $_POST['saab_gallery_ids'] ) ) ) );
		}
		$rid = isset( $_POST['saab_gallery_restaurant'] ) ? absint( $_POST['saab_gallery_restaurant'] ) : 0;
		if ( $rid ) {
			update_post_meta( $post_id, Gallery::META_RESTAURANT, $rid );
		} else {
			delete_post_meta( $post_id, Gallery::META_RESTAURANT );
		}
	}

	public static function columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['saab_g_photos'] = __( 'Photos', 'dos-saab-gallery' );
				$out['saab_g_rest']   = __( 'Restaurant page', 'dos-saab-gallery' );
				$out['saab_g_city']   = __( 'City', 'dos-saab-gallery' );
			}
		}
		return $out;
	}

	public static function column( $col, $post_id ) {
		if ( 'saab_g_photos' === $col ) {
			echo esc_html( (string) count( Gallery::ids( $post_id ) ) );
		} elseif ( 'saab_g_rest' === $col ) {
			$r = Gallery::restaurant( $post_id );
			echo $r ? '<a href="' . esc_url( get_edit_post_link( $r->ID ) ) . '">' . esc_html( get_the_title( $r ) ) . '</a>' : '—';
		} elseif ( 'saab_g_city' === $col ) {
			echo esc_html( Gallery::city( $post_id ) ?: '—' );
		}
	}
}
