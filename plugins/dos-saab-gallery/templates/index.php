<?php
/**
 * The Photo Galleries page (Render::template()) while switched on, or for an admin previewing it.
 *
 * Every card is in the HTML; the search box and the two filters only hide cards, in assets/gallery.js. The page's own
 * title and content are not printed: FooGallery's album shortcode lives there, and it goes away with FooGallery.
 *
 * @package DOS_SAAB_Gallery
 */

defined( 'ABSPATH' ) || exit;

use DOS_SAAB_Gallery\Render;

$saab_g_cards   = Render::cards();
$saab_g_filters = Render::filters( $saab_g_cards );
$saab_g_photos  = array_sum( array_column( $saab_g_cards, 'count' ) );

get_header();
?>
<div id="layout" class="pagewidth tf_box clearfix saab-gallery-layout">
	<main id="content" class="tf_box clearfix">
		<section class="saab-g saab-g-index">
			<header class="saab-g-head">
				<h1><?php echo esc_html( get_the_title() ); ?></h1>
				<p class="saab-g-meta">
					<?php
					/* translators: 1: number of galleries, 2: number of photos */
					echo esc_html( sprintf( __( '%1$s restaurants · %2$s photos', 'dos-saab-gallery' ), number_format_i18n( count( $saab_g_cards ) ), number_format_i18n( $saab_g_photos ) ) );
					?>
				</p>
			</header>

			<form class="saab-g-filters" role="search" onsubmit="return false">
				<label class="saab-g-search">
					<span class="screen-reader-text"><?php esc_html_e( 'Search galleries', 'dos-saab-gallery' ); ?></span>
					<input type="search" placeholder="<?php esc_attr_e( 'Search a restaurant', 'dos-saab-gallery' ); ?>" data-saab-g-q autocomplete="off">
				</label>
				<label>
					<span class="screen-reader-text"><?php esc_html_e( 'City', 'dos-saab-gallery' ); ?></span>
					<select data-saab-g-city>
						<option value=""><?php esc_html_e( 'All cities', 'dos-saab-gallery' ); ?></option>
						<?php foreach ( $saab_g_filters['cities'] as $saab_g_city => $saab_g_n ) : ?>
							<option value="<?php echo esc_attr( strtolower( $saab_g_city ) ); ?>"><?php echo esc_html( $saab_g_city . ' (' . $saab_g_n . ')' ); ?></option>
						<?php endforeach; ?>
						<?php if ( $saab_g_filters['away'] ) : ?>
							<option value="__away"><?php echo esc_html( sprintf( /* translators: %d: count */ __( 'Out of town (%d)', 'dos-saab-gallery' ), $saab_g_filters['away'] ) ); ?></option>
						<?php endif; ?>
					</select>
				</label>
				<?php if ( $saab_g_filters['cuisines'] ) : ?>
					<label>
						<span class="screen-reader-text"><?php esc_html_e( 'Cuisine', 'dos-saab-gallery' ); ?></span>
						<select data-saab-g-cuisine>
							<option value=""><?php esc_html_e( 'All cuisines', 'dos-saab-gallery' ); ?></option>
							<?php foreach ( $saab_g_filters['cuisines'] as $saab_g_cu ) : ?>
								<option value="<?php echo esc_attr( strtolower( $saab_g_cu ) ); ?>"><?php echo esc_html( $saab_g_cu ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				<?php endif; ?>
			</form>

			<ul class="saab-g-cards">
				<?php foreach ( $saab_g_cards as $saab_g_i => $saab_g_card ) : ?>
					<li class="saab-g-card"
						data-name="<?php echo esc_attr( strtolower( $saab_g_card['name'] ) ); ?>"
						data-city="<?php echo esc_attr( $saab_g_card['away'] ? '__away' : strtolower( $saab_g_card['city'] ) ); ?>"
						data-cuisines="<?php echo esc_attr( strtolower( implode( '|', $saab_g_card['cuisines'] ) ) ); ?>">
						<a href="<?php echo esc_url( $saab_g_card['url'] ); ?>">
							<span class="saab-g-card-img">
								<?php
								if ( $saab_g_card['cover'] ) {
									echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput
										$saab_g_card['cover'],
										'medium_large',
										false,
										array(
											'alt'      => '',
											'loading'  => $saab_g_i < 8 ? 'eager' : 'lazy',
											'decoding' => 'async',
											'sizes'    => '(max-width: 600px) 50vw, (max-width: 1100px) 33vw, 280px',
										)
									);
								}
								?>
							</span>
							<span class="saab-g-card-name"><?php echo esc_html( $saab_g_card['name'] ); ?></span>
							<span class="saab-g-card-meta">
								<?php
								echo esc_html(
									implode(
										' · ',
										array_filter(
											array(
												$saab_g_card['city'],
												/* translators: %d: number of photos */
												sprintf( _n( '%d photo', '%d photos', $saab_g_card['count'], 'dos-saab-gallery' ), $saab_g_card['count'] ),
											)
										)
									)
								);
								?>
							</span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="saab-g-empty" hidden><?php esc_html_e( 'No gallery matches that. Try another name or clear the filters.', 'dos-saab-gallery' ); ?></p>
		</section>
	</main>
</div>
<?php
get_footer();
