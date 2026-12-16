<?php
/**
 * 404 template while the SAAB 404 page is on (Not_Found::template()). The theme's header and footer, with this
 * plugin's page between them in the same #layout / #content wrappers Themify Magazine uses. WordPress has already
 * sent the 404 status; nothing here changes it.
 *
 * @package DOS_SAAB
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<div id="layout" class="pagewidth tf_box clearfix saab-404-layout">
	<main id="content" class="tf_box clearfix">
		<?php echo DOS_SAAB\Not_Found::render(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside. ?>
	</main>
</div>
<?php
get_footer();
