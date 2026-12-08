<?php
/**
 * A gallery page (Render::template()): the theme's header and footer, with the gallery between them in the same
 * #layout / #content wrappers Themify Magazine uses for a page.
 *
 * Every photo is in the HTML, so search engines and no-JS readers see them all. Photos past the first page carry
 * `hidden` and loading="lazy", so the browser fetches none of them until "Show more photos" reveals them.
 *
 * @package DOS_SAAB_Gallery
 */

defined( 'ABSPATH' ) || exit;

use DOS_SAAB_Gallery\Gallery;
use DOS_SAAB_Gallery\Render;

$saab_g_post     = get_queried_object();
$saab_g_name     = Gallery::display_name( $saab_g_post->post_title );
$saab_g_city     = Gallery::city( $saab_g_post->ID );
$saab_g_photos   = Render::photos( $saab_g_post->ID );
$saab_g_total    = count( $saab_g_photos );
$saab_g_per_page = max( 12, (int) Gallery::settings()['per_page'] );
$saab_g_rest     = Gallery::restaurant( $saab_g_post->ID );
$saab_g_reviews  = Gallery::reviews( $saab_g_post->ID );
$saab_g_index    = (int) Gallery::settings()['page_id'];

get_header();
?>
<div id="layout" class="pagewidth tf_box clearfix saab-gallery-layout">
	<main id="content" class="tf_box clearfix">
		<article class="saab-g" data-per-page="<?php echo esc_attr( (string) $saab_g_per_page ); ?>">
			<header class="saab-g-head">
				<?php if ( $saab_g_index ) : ?>
					<p class="saab-g-crumb"><a href="<?php echo esc_url( get_permalink( $saab_g_index ) ); ?>"><?php esc_html_e( 'Photo galleries', 'dos-saab-gallery' ); ?></a></p>
				<?php endif; ?>
				<h1><?php echo esc_html( $saab_g_name ); ?></h1>
				<p class="saab-g-meta">
					<?php
					echo esc_html(
						implode(
							' · ',
							array_filter(
								array(
									$saab_g_city,
									/* translators: %d: number of photos */
									sprintf( _n( '%d photo', '%d photos', $saab_g_total, 'dos-saab-gallery' ), $saab_g_total ),
								)
							)
						)
					);
					?>
				</p>
				<?php if ( has_excerpt( $saab_g_post ) ) : ?>
					<p class="saab-g-intro"><?php echo esc_html( get_the_excerpt( $saab_g_post ) ); ?></p>
				<?php endif; ?>
				<?php if ( $saab_g_rest || $saab_g_reviews ) : ?>
					<ul class="saab-g-links">
						<?php if ( $saab_g_reviews ) : ?>
							<li><a class="saab-g-btn" href="<?php echo esc_url( get_permalink( $saab_g_reviews[0] ) ); ?>"><?php esc_html_e( 'Read the review', 'dos-saab-gallery' ); ?></a></li>
						<?php endif; ?>
						<?php if ( $saab_g_rest ) : ?>
							<li><a class="saab-g-btn saab-g-btn-ghost" href="<?php echo esc_url( get_permalink( $saab_g_rest ) ); ?>">
								<?php
								/* translators: %s: restaurant */
								echo esc_html( sprintf( __( 'More on %s', 'dos-saab-gallery' ), $saab_g_name ) );
								?>
							</a></li>
						<?php endif; ?>
					</ul>
				<?php endif; ?>
			</header>

			<?php if ( $saab_g_photos ) : ?>
				<ul class="saab-g-grid" data-saab-lightbox-group="<?php echo esc_attr( $saab_g_post->post_name ); ?>">
					<?php foreach ( $saab_g_photos as $saab_g_i => $saab_g_photo ) : ?>
						<li class="saab-g-item" id="photo-<?php echo esc_attr( (string) $saab_g_photo['n'] ); ?>"<?php echo $saab_g_i >= $saab_g_per_page ? ' hidden' : ''; ?>>
							<a href="<?php echo esc_url( $saab_g_photo['full'] ); ?>" data-saab-lightbox data-w="<?php echo esc_attr( (string) $saab_g_photo['width'] ); ?>" data-h="<?php echo esc_attr( (string) $saab_g_photo['height'] ); ?>">
								<?php echo Render::img( $saab_g_photo, $saab_g_i < 6 ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_get_attachment_image. ?>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( $saab_g_total > $saab_g_per_page ) : ?>
					<p class="saab-g-more-wrap"><button type="button" class="saab-g-btn saab-g-more">
						<?php
						/* translators: %d: photos still hidden */
						echo esc_html( sprintf( __( 'Show more photos (%d left)', 'dos-saab-gallery' ), $saab_g_total - $saab_g_per_page ) );
						?>
					</button></p>
				<?php endif; ?>
			<?php else : ?>
				<p><?php esc_html_e( 'No photos in this gallery yet.', 'dos-saab-gallery' ); ?></p>
			<?php endif; ?>
		</article>
	</main>
</div>
<?php
get_footer();
