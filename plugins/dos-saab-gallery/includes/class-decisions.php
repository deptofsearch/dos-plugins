<?php
/**
 * Photo galleries → Needs a decision: everything the plugin would not guess at.
 *
 * 1. Galleries with no restaurant page that fit more than one (Bookwalter: the winery, or Fiction @ J. Bookwalter).
 * 2. Photos whose title, file name or reviews fit more than one restaurant, grouped by title so ten "Bookwalter"
 *    photos are one choice.
 * 3. The Media Library scan: dry run, then the real run.
 *
 * @package DOS_SAAB_Gallery
 */

namespace DOS_SAAB_Gallery;

defined( 'ABSPATH' ) || exit;

final class Decisions {

	const PAGE = 'saab-gallery-decisions';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_saab_gallery_pick', array( __CLASS__, 'pick' ) );
		add_action( 'admin_post_saab_gallery_link', array( __CLASS__, 'link' ) );
		add_action( 'admin_post_saab_gallery_scan', array( __CLASS__, 'scan' ) );
		add_action( 'admin_post_saab_gallery_merge', array( __CLASS__, 'merge' ) );
	}

	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => Gallery::POST_TYPE, 'page' => self::PAGE ), $args ), admin_url( 'edit.php' ) );
	}

	/** Photos waiting on a choice. */
	public static function waiting_photos() {
		return get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1000,
				'meta_key'       => Placer::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => 'ask', // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
	}

	/** Galleries without a restaurant page whose name fits more than one: gallery ID => restaurant IDs. */
	public static function waiting_galleries() {
		$map = Importer::restaurant_map();
		$out = array();
		$all = get_posts(
			array(
				'post_type'      => Gallery::POST_TYPE,
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $all as $g ) {
			if ( get_post_meta( $g->ID, Gallery::META_RESTAURANT, true ) || get_post_meta( $g->ID, 'saab_gallery_no_restaurant', true ) ) {
				continue;
			}
			list( $name ) = Importer::split_place( $g->post_title );
			$fits          = Importer::fits( $name, $map );
			if ( count( $fits ) >= 2 ) {
				$out[ $g->ID ] = array_slice( $fits, 0, 6 );
			}
		}
		return $out;
	}

	public static function count() {
		$n = get_transient( 'saab_gallery_decisions_n' );
		if ( false === $n ) {
			$n = count( self::waiting_photos() ) + count( self::waiting_galleries() ) + count( Duplicates::find() );
			set_transient( 'saab_gallery_decisions_n', $n, 10 * MINUTE_IN_SECONDS );
		}
		return (int) $n;
	}

	public static function menu() {
		$n     = current_user_can( 'edit_posts' ) ? self::count() : 0;
		$label = __( 'Needs a decision', 'dos-saab-gallery' ) . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' );
		add_submenu_page( 'edit.php?post_type=' . Gallery::POST_TYPE, __( 'Needs a decision', 'dos-saab-gallery' ), $label, 'edit_posts', self::PAGE, array( __CLASS__, 'page' ) );
	}

	private static function done( $msg ) {
		delete_transient( 'saab_gallery_decisions_n' );
		wp_safe_redirect( self::url( array( 'saab_d' => $msg ) ) );
		exit;
	}

	/* ---------------------------------------------------------------- handlers */

	/** A choice for a group of photos: a target key, or "ignore". */
	public static function pick() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dos-saab-gallery' ), 403 );
		}
		check_admin_referer( 'saab_gallery_pick' );
		$ids = Gallery::parse_ids( sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) );
		$to  = sanitize_text_field( wp_unslash( $_POST['to'] ?? '' ) );
		if ( 'ignore' === $to ) {
			Placer::ignore( $ids );
			self::done( 'ignored' );
		}
		if ( preg_match( '/^[rg]:\d+$/', $to ) ) {
			Placer::choose( $ids, $to );
			self::done( 'placed' );
		}
		self::done( 'nothing' );
	}

	/** A restaurant page for a gallery, or "none of these". */
	public static function link() {
		check_admin_referer( 'saab_gallery_link' );
		$gid = absint( $_POST['gallery'] ?? 0 );
		$rid = sanitize_text_field( wp_unslash( $_POST['restaurant'] ?? '' ) );
		if ( ! $gid || ! current_user_can( 'edit_post', $gid ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dos-saab-gallery' ), 403 );
		}
		if ( 'none' === $rid ) {
			update_post_meta( $gid, 'saab_gallery_no_restaurant', 1 );
		} elseif ( absint( $rid ) && 'saab_restaurant' === get_post_type( absint( $rid ) ) ) {
			update_post_meta( $gid, Gallery::META_RESTAURANT, absint( $rid ) );
			Importer::copy_terms( $gid, (string) get_post_meta( $gid, Gallery::META_PLACE, true ) );
		}
		Placer::forget();
		self::done( 'linked' );
	}

	/** Two galleries for one place: merge one into the other, or "not the same place". */
	public static function merge() {
		check_admin_referer( 'saab_gallery_merge' );
		$a    = absint( $_POST['a'] ?? 0 );
		$b    = absint( $_POST['b'] ?? 0 );
		$keep = absint( $_POST['keep'] ?? 0 );
		if ( ! $a || ! $b || ! current_user_can( 'edit_post', $a ) || ! current_user_can( 'edit_post', $b ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dos-saab-gallery' ), 403 );
		}
		if ( ! $keep ) {
			Duplicates::mark_not_same( $a, $b );
			self::done( 'notsame' );
		}
		if ( $keep !== $a && $keep !== $b ) {
			self::done( 'nothing' );
		}
		Duplicates::merge( $keep, $keep === $a ? $b : $a );
		self::done( 'merged' );
	}

	/** Media Library scan, one batch per request, chained by redirects. */
	public static function scan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'dos-saab-gallery' ), 403 );
		}
		check_admin_referer( 'saab_gallery_scan' );
		$live  = ! empty( $_REQUEST['live'] );
		$after = absint( $_REQUEST['after'] ?? 0 );
		if ( $live && 0 === $after ) {
			if ( ! Placer::live_allowed( Placer::scan_state(), time() ) ) {
				self::done( 'stale' );
			}
		}
		$next = Placer::scan_batch( $after, $live );
		if ( 0 === $next ) {
			self::done( $live ? 'scanned' : 'dry' );
		}
		// Not an HTTP redirect: browsers give up after 20 in a row, which is 6,000 images. A page that refreshes
		// itself has no such limit, and shows how far the scan has got.
		$next_url = add_query_arg(
			array(
				'action'   => 'saab_gallery_scan',
				'live'     => $live ? 1 : 0,
				'after'    => $next,
				'_wpnonce' => wp_create_nonce( 'saab_gallery_scan' ),
			),
			admin_url( 'admin-post.php' )
		);
		$state = Placer::scan_state();
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		printf(
			'<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=%1$s"><title>%2$s</title><p style="font:16px sans-serif;margin:2em">%2$s</p>',
			esc_url( $next_url ),
			esc_html(
				sprintf(
					/* translators: %d: images looked at so far */
					__( 'Scanning the Media Library: %d images looked at so far. Keep this tab open.', 'dos-saab-gallery' ),
					(int) ( $state['seen'] ?? 0 )
				)
			)
		);
		exit;
	}

	/* ---------------------------------------------------------------- the screen */

	private static function notice() {
		$msg = isset( $_GET['saab_d'] ) ? sanitize_key( $_GET['saab_d'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$map = array(
			'placed'  => array( 'success', __( 'Added to the gallery.', 'dos-saab-gallery' ) ),
			'ignored' => array( 'success', __( 'Marked as not for a gallery. The plugin will leave these photos alone.', 'dos-saab-gallery' ) ),
			'linked'  => array( 'success', __( 'Gallery updated.', 'dos-saab-gallery' ) ),
			'merged'  => array( 'success', __( 'Merged. The other gallery is in the trash (restorable), and its address now goes to the one you kept.', 'dos-saab-gallery' ) ),
			'notsame' => array( 'success', __( 'Noted: those two will not be suggested again.', 'dos-saab-gallery' ) ),
			'dry'     => array( 'info', __( 'Dry run finished. Nothing was changed. Check the numbers below, then run the real scan.', 'dos-saab-gallery' ) ),
			'scanned' => array( 'success', __( 'Scan finished. Photos with one clear gallery were added; the rest are listed below.', 'dos-saab-gallery' ) ),
			'stale'   => array( 'error', __( 'Not run: the real scan needs a finished dry run from the last 24 hours. Run the dry run again.', 'dos-saab-gallery' ) ),
			'nothing' => array( 'warning', __( 'Nothing was changed.', 'dos-saab-gallery' ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $map[ $msg ][0] ), esc_html( $map[ $msg ][1] ) );
		}
	}

	public static function page() {
		$ctx       = Placer::context();
		$galleries = self::waiting_galleries();
		$photos    = self::waiting_photos();
		$groups    = array();
		foreach ( $photos as $p ) {
			$cands = json_decode( (string) get_post_meta( $p->ID, Placer::META_CANDIDATES, true ), true );
			$cands = is_array( $cands ) ? $cands : array();
			$key   = Importer::normalize( $p->post_title ) . '|' . implode( ',', $cands );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'title' => $p->post_title,
					'cands' => $cands,
					'why'   => (string) get_post_meta( $p->ID, Placer::META_WHY, true ),
					'ids'   => array(),
				);
			}
			$groups[ $key ]['ids'][] = $p->ID;
		}
		?>
<div class="wrap">
	<h1><?php esc_html_e( 'Photo galleries: needs a decision', 'dos-saab-gallery' ); ?></h1>
	<p><?php esc_html_e( 'The plugin puts a photo in a gallery only when its title, its file name or the review it is in points to one restaurant. It never looks at what is in the picture. Everything it could not settle is here.', 'dos-saab-gallery' ); ?></p>
	<?php self::notice(); ?>

	<?php $dupes = Duplicates::find(); ?>
	<h2><?php
		/* translators: %d: count */
		echo esc_html( sprintf( __( 'Galleries that may be the same place (%d)', 'dos-saab-gallery' ), count( $dupes ) ) );
	?></h2>
	<?php if ( ! $dupes ) : ?>
		<p><em><?php esc_html_e( 'None.', 'dos-saab-gallery' ); ?></em></p>
	<?php else : ?>
	<p class="description"><?php esc_html_e( 'Merging moves every photo into the gallery you keep. The other goes to the trash (restorable), and its address and any old embed of it show the kept gallery.', 'dos-saab-gallery' ); ?></p>
	<table class="widefat striped" style="max-width:1100px">
		<thead><tr><th><?php esc_html_e( 'Gallery', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Gallery', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Same place?', 'dos-saab-gallery' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $dupes as $d ) : ?>
			<tr>
				<?php foreach ( array( $d['a'], $d['b'] ) as $gid ) : ?>
				<td>
					<div style="display:flex;gap:8px;align-items:flex-start">
						<?php echo wp_get_attachment_image( Gallery::cover( $gid ), array( 72, 72 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<div><a href="<?php echo esc_url( get_edit_post_link( $gid ) ); ?>"><strong><?php echo esc_html( get_the_title( $gid ) ); ?></strong></a><br>
						<?php
						$r = Gallery::restaurant( $gid );
						echo esc_html(
							sprintf(
								/* translators: 1: photos, 2: published or draft, 3: restaurant page */
								__( '%1$d photos, %2$s%3$s', 'dos-saab-gallery' ),
								count( Gallery::ids( $gid ) ),
								'publish' === get_post_status( $gid ) ? __( 'published', 'dos-saab-gallery' ) : __( 'draft', 'dos-saab-gallery' ),
								$r ? ', ' . get_the_title( $r ) : ''
							)
						);
						?></div>
					</div>
				</td>
				<?php endforeach; ?>
				<td>
					<span class="description"><?php echo esc_html( $d['why'] ); ?></span><br>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:4px">
						<input type="hidden" name="action" value="saab_gallery_merge">
						<input type="hidden" name="a" value="<?php echo esc_attr( (string) $d['a'] ); ?>">
						<input type="hidden" name="b" value="<?php echo esc_attr( (string) $d['b'] ); ?>">
						<?php wp_nonce_field( 'saab_gallery_merge' ); ?>
						<?php foreach ( array( $d['a'], $d['b'] ) as $gid ) : ?>
							<button class="button" name="keep" value="<?php echo esc_attr( (string) $gid ); ?>">
								<?php
								/* translators: %s: gallery title */
								echo esc_html( sprintf( __( 'Merge, keep "%s"', 'dos-saab-gallery' ), get_the_title( $gid ) ) );
								?>
							</button>
						<?php endforeach; ?>
						<button class="button-link" name="keep" value="0"><?php esc_html_e( 'Not the same place', 'dos-saab-gallery' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<h2><?php
		/* translators: %d: count */
		echo esc_html( sprintf( __( 'Galleries that fit more than one restaurant page (%d)', 'dos-saab-gallery' ), count( $galleries ) ) );
	?></h2>
	<?php if ( ! $galleries ) : ?>
		<p><em><?php esc_html_e( 'None.', 'dos-saab-gallery' ); ?></em></p>
	<?php else : ?>
	<table class="widefat striped" style="max-width:1100px">
		<thead><tr><th style="width:90px"></th><th><?php esc_html_e( 'Gallery', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Which restaurant page is it?', 'dos-saab-gallery' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $galleries as $gid => $rids ) : ?>
			<tr>
				<td><?php echo wp_get_attachment_image( Gallery::cover( $gid ), array( 80, 80 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
				<td><a href="<?php echo esc_url( get_edit_post_link( $gid ) ); ?>"><strong><?php echo esc_html( get_the_title( $gid ) ); ?></strong></a><br>
					<?php
					/* translators: %d: photos */
					echo esc_html( sprintf( _n( '%d photo', '%d photos', count( Gallery::ids( $gid ) ), 'dos-saab-gallery' ), count( Gallery::ids( $gid ) ) ) );
					?></td>
				<td>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="saab_gallery_link">
						<input type="hidden" name="gallery" value="<?php echo esc_attr( (string) $gid ); ?>">
						<?php wp_nonce_field( 'saab_gallery_link' ); ?>
						<?php foreach ( $rids as $rid ) : ?>
							<button class="button" name="restaurant" value="<?php echo esc_attr( (string) $rid ); ?>"><?php echo esc_html( get_the_title( $rid ) ); ?></button>
						<?php endforeach; ?>
						<button class="button-link" name="restaurant" value="none"><?php esc_html_e( 'None of these', 'dos-saab-gallery' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<h2><?php
		/* translators: 1: photos, 2: groups */
		echo esc_html( sprintf( __( 'Photos that fit more than one gallery (%1$d photos in %2$d groups)', 'dos-saab-gallery' ), count( $photos ), count( $groups ) ) );
	?></h2>
	<?php if ( ! $groups ) : ?>
		<p><em><?php esc_html_e( 'None.', 'dos-saab-gallery' ); ?></em></p>
	<?php else : ?>
	<table class="widefat striped" style="max-width:1100px">
		<thead><tr><th><?php esc_html_e( 'Photos', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Which gallery?', 'dos-saab-gallery' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $groups as $g ) : ?>
			<tr>
				<td style="max-width:520px">
					<strong><?php echo esc_html( $g['title'] ); ?></strong>
					<?php
					/* translators: %d: photos */
					echo esc_html( sprintf( _n( '(%d photo)', '(%d photos)', count( $g['ids'] ), 'dos-saab-gallery' ), count( $g['ids'] ) ) );
					?>
					<br><span class="description"><?php echo esc_html( $g['why'] ); ?></span>
					<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:6px">
					<?php
					foreach ( array_slice( $g['ids'], 0, 12 ) as $id ) {
						echo '<a href="' . esc_url( get_edit_post_link( $id ) ) . '" target="_blank" rel="noopener">' . wp_get_attachment_image( $id, array( 72, 72 ) ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput
					}
					?>
					</div>
				</td>
				<td>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="saab_gallery_pick">
						<input type="hidden" name="ids" value="<?php echo esc_attr( implode( ',', $g['ids'] ) ); ?>">
						<?php wp_nonce_field( 'saab_gallery_pick' ); ?>
						<?php foreach ( $g['cands'] as $key ) : ?>
							<button class="button" name="to" value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( Placer::label( $key, $ctx ) ); ?></button>
						<?php endforeach; ?>
						<button class="button-link" name="to" value="ignore"><?php esc_html_e( 'Not for a gallery', 'dos-saab-gallery' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>

	<?php if ( current_user_can( 'manage_options' ) ) : ?>
		<?php self::scan_section(); ?>
	<?php endif; ?>
</div>
		<?php
	}

	private static function scan_section() {
		$state = Placer::scan_state();
		?>
	<h2><?php esc_html_e( 'Media Library scan', 'dos-saab-gallery' ); ?></h2>
	<p><?php esc_html_e( 'Goes through every image in the Media Library that is not in a gallery yet. A photo that points to one restaurant is added to its gallery (a restaurant page with no gallery gets one, kept as a draft until it has 4 photos). A photo that points to more than one is listed above. Photos with nothing to go on are left alone, and so are the pictures fetched for restaurant pages.', 'dos-saab-gallery' ); ?></p>
	<?php if ( ! Placer::enabled() ) : ?>
		<p class="description"><?php esc_html_e( 'New uploads are not being added automatically. Turn on "Add new photos to galleries" in Settings → SAAB Gallery.', 'dos-saab-gallery' ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
		<input type="hidden" name="action" value="saab_gallery_scan">
		<?php wp_nonce_field( 'saab_gallery_scan' ); ?>
		<?php submit_button( __( '1. Dry run (changes nothing)', 'dos-saab-gallery' ), 'secondary', 'submit', false ); ?>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
		<input type="hidden" name="action" value="saab_gallery_scan">
		<input type="hidden" name="live" value="1">
		<?php wp_nonce_field( 'saab_gallery_scan' ); ?>
		<?php submit_button( __( '2. Scan for real', 'dos-saab-gallery' ), 'primary', 'submit', false, Placer::live_allowed( $state, time() ) ? array() : array( 'disabled' => 'disabled' ) ); ?>
	</form>
		<?php
		if ( ! $state ) {
			return;
		}
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $state['finished'] ?: $state['started'] ) );
		?>
	<h3><?php
		echo esc_html(
			sprintf(
				/* translators: 1: dry run or real scan, 2: date */
				__( 'Last %1$s: %2$s', 'dos-saab-gallery' ),
				$state['live'] ? __( 'real scan', 'dos-saab-gallery' ) : __( 'dry run', 'dos-saab-gallery' ),
				$state['finished'] ? $when : __( 'not finished', 'dos-saab-gallery' )
			)
		);
	?></h3>
	<p><?php
		echo esc_html(
			sprintf(
				/* translators: 1: images, 2: skipped, 3: placed, 4: to decide, 5: nothing to go on, 6: new galleries */
				__( '%1$d images looked at. %2$d already in a gallery, set aside, or fetched for restaurant pages. %3$d go in one gallery, %4$d need a decision, %5$d have nothing to go on. %6$d new galleries.', 'dos-saab-gallery' ),
				$state['seen'],
				$state['skipped'],
				$state['place'],
				$state['ask'],
				$state['none'],
				count( $state['new'] )
			)
		);
	?></p>
		<?php if ( $state['by'] ) : ?>
	<details><summary><?php esc_html_e( 'Photos per gallery', 'dos-saab-gallery' ); ?></summary>
		<ul>
		<?php
		arsort( $state['by'] );
		foreach ( $state['by'] as $key => $n ) {
			echo '<li>' . esc_html( ( $state['labels'][ $key ] ?? $key ) . ': ' . $n ) . '</li>';
		}
		?>
		</ul>
	</details>
		<?php endif; ?>
		<?php if ( $state['samples'] ) : ?>
	<details><summary><?php esc_html_e( 'Examples', 'dos-saab-gallery' ); ?></summary>
		<table class="widefat striped" style="max-width:1100px">
			<thead><tr><th><?php esc_html_e( 'Photo', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Goes to', 'dos-saab-gallery' ); ?></th><th><?php esc_html_e( 'Because', 'dos-saab-gallery' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $state['samples'] as $s ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( get_edit_post_link( $s['id'] ) ); ?>"><?php echo esc_html( $s['title'] ?: '#' . $s['id'] ); ?></a></td>
					<td><?php echo esc_html( ( 'ask' === $s['action'] ? __( 'Decide: ', 'dos-saab-gallery' ) : '' ) . $s['to'] ); ?></td>
					<td><?php echo esc_html( $s['why'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</details>
		<?php endif; ?>
		<?php
	}
}
