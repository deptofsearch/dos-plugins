<?php
/**
 * Photo uploads. The file's real type is read from its bytes, the image is
 * re-encoded (which drops EXIF and GPS), and the result is checked before it
 * is attached. Sellers can upload nowhere else.
 *
 * @package FSBO
 */

namespace FSBO;

defined( 'ABSPATH' ) || exit;

final class Photos {

	const MAX_BYTES  = 15 * MB_IN_BYTES;
	const MAX_EDGE   = 2400;
	const MAX_PIXELS = 25000000;

	const PLACEHOLDER_META = '_fsbo_placeholder';

	const MIMES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);

	/** True only while this class is handling an upload. */
	private static $active = false;

	public static function hooks() {
		add_filter( 'wp_handle_upload_prefilter', array( __CLASS__, 'block_other_uploads' ) );
		add_filter( 'wp_handle_sideload_prefilter', array( __CLASS__, 'block_other_uploads' ) );
	}

	/** Keeps sellers from using the media endpoints, which would skip the checks below. */
	public static function block_other_uploads( $file ) {
		if ( ! self::$active && Roles::is_seller() ) {
			$file['error'] = __( 'Upload photos from your listing dashboard.', 'dos-fsbo-core' );
		}
		return $file;
	}

	/**
	 * Validate, clean and attach one uploaded photo.
	 *
	 * @param \WP_Post $post Listing.
	 * @param array    $file One $_FILES entry.
	 * @return int|\WP_Error Attachment ID.
	 */
	public static function add( $post, $file, $sideload = false ) {
		if ( ! is_array( $file ) || ! isset( $file['tmp_name'], $file['error'], $file['size'], $file['name'] ) || is_array( $file['tmp_name'] ) ) {
			return new \WP_Error( 'fsbo_no_file', __( 'Send one image in the "file" field.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new \WP_Error( 'fsbo_upload_failed', __( 'The upload did not finish. Try again.', 'dos-fsbo-core' ), array( 'status' => 400 ) );
		}
		if ( (int) $file['size'] > self::MAX_BYTES || (int) $file['size'] <= 0 ) {
			return new \WP_Error( 'fsbo_too_large', __( 'Photos can be up to 15 MB each.', 'dos-fsbo-core' ), array( 'status' => 413 ) );
		}
		if ( count( Repository::photo_ids( $post->ID ) ) >= Fields::MAX_PHOTOS ) {
			return new \WP_Error( 'fsbo_too_many', sprintf( /* translators: %d: photo limit. */ __( 'A listing can have up to %d photos.', 'dos-fsbo-core' ), Fields::MAX_PHOTOS ), array( 'status' => 409 ) );
		}

		// Real type from the bytes, never from the file name or the browser's claim.
		$tmp  = $file['tmp_name'];
		$mime = wp_get_image_mime( $tmp );
		if ( ! $mime || ! isset( self::MIMES[ $mime ] ) ) {
			return new \WP_Error( 'fsbo_bad_type', __( 'Photos must be JPEG, PNG or WebP images.', 'dos-fsbo-core' ), array( 'status' => 415 ) );
		}
		$size = wp_getimagesize( $tmp );
		if ( ! $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS ) {
			return new \WP_Error( 'fsbo_bad_image', __( 'That image could not be read or is too large.', 'dos-fsbo-core' ), array( 'status' => 415 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// The stored name comes from us; the seller's file name is only used for the alt-free title.
		$file['name'] = wp_unique_id( 'photo-' ) . '-' . wp_generate_password( 6, false ) . '.' . self::MIMES[ $mime ];
		$file['type'] = $mime;

		self::$active = true;
		$moved        = ( $sideload ? 'wp_handle_sideload' : 'wp_handle_upload' )(
			$file,
			array(
				'test_form' => false,
				'test_type' => true,
				'mimes'     => array(
					'jpg'  => 'image/jpeg',
					'png'  => 'image/png',
					'webp' => 'image/webp',
				),
			)
		);
		if ( isset( $moved['error'] ) ) {
			self::$active = false;
			return new \WP_Error( 'fsbo_upload_failed', $moved['error'], array( 'status' => 400 ) );
		}

		$clean = self::reencode( $moved['file'], $mime );
		if ( is_wp_error( $clean ) ) {
			self::$active = false;
			wp_delete_file( $moved['file'] );
			return $clean;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => sprintf( /* translators: %s: street address. */ __( 'Photo for %s', 'dos-fsbo-core' ), Repository::address_text( $post->ID ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
				'post_author'    => (int) $post->post_author,
			),
			$moved['file'],
			$post->ID,
			true
		);
		if ( is_wp_error( $attachment_id ) ) {
			self::$active = false;
			wp_delete_file( $moved['file'] );
			return $attachment_id;
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $moved['file'] ) );
		self::$active = false;

		$ids   = Repository::photo_ids( $post->ID );
		$ids[] = (int) $attachment_id;
		Repository::set_photo_ids( $post->ID, $ids );
		return (int) $attachment_id;
	}

	/**
	 * Decode and save the image again so no metadata survives, then confirm it.
	 *
	 * @param string $path Absolute path of the stored upload.
	 * @return true|\WP_Error
	 */
	private static function reencode( $path, $mime ) {
		// GD writes a fresh file with no EXIF. Imagick keeps profiles unless told otherwise.
		$force_gd = static function ( $editors ) {
			return in_array( 'WP_Image_Editor_GD', $editors, true ) ? array( 'WP_Image_Editor_GD' ) : $editors;
		};
		// Keep the file's own format: no theme or plugin may convert the original to another type.
		$keep_format = '__return_empty_array';
		add_filter( 'wp_image_editors', $force_gd, 99 );
		add_filter( 'image_editor_output_format', $keep_format, 99 );
		$editor = wp_get_image_editor( $path );
		remove_filter( 'wp_image_editors', $force_gd, 99 );

		if ( is_wp_error( $editor ) ) {
			remove_filter( 'image_editor_output_format', $keep_format, 99 );
			return new \WP_Error( 'fsbo_bad_image', __( 'That image could not be processed.', 'dos-fsbo-core' ), array( 'status' => 415 ) );
		}
		if ( method_exists( $editor, 'maybe_exif_rotate' ) ) {
			$editor->maybe_exif_rotate();
		}
		$size = $editor->get_size();
		if ( max( $size['width'], $size['height'] ) > self::MAX_EDGE ) {
			$editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
		}
		$editor->set_quality( 88 );
		$saved = $editor->save( $path, $mime );
		remove_filter( 'image_editor_output_format', $keep_format, 99 );
		if ( is_wp_error( $saved ) ) {
			return new \WP_Error( 'fsbo_bad_image', __( 'That image could not be processed.', 'dos-fsbo-core' ), array( 'status' => 500 ) );
		}
		// The editor may write to a differently named file when the format changes; keep ours.
		if ( ! empty( $saved['path'] ) && $saved['path'] !== $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			rename( $saved['path'], $path );
		}
		if ( self::has_metadata( $path ) ) {
			return new \WP_Error( 'fsbo_strip_failed', __( 'We could not clean that photo of location data. Try another copy of it.', 'dos-fsbo-core' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/** True if a JPEG still carries an EXIF or XMP segment, or a PNG an eXIf chunk. Fails closed. */
	public static function has_metadata( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bytes = file_get_contents( $path, false, null, 0, 1 * MB_IN_BYTES );
		if ( false === $bytes ) {
			return true;
		}
		if ( "\xFF\xD8" === substr( $bytes, 0, 2 ) ) {
			$pos = 2;
			$len = strlen( $bytes );
			while ( $pos + 4 <= $len && "\xFF" === $bytes[ $pos ] ) {
				$marker = ord( $bytes[ $pos + 1 ] );
				if ( 0xDA === $marker || 0xD9 === $marker ) {
					break;
				}
				$seg = unpack( 'n', substr( $bytes, $pos + 2, 2 ) )[1];
				$head = substr( $bytes, $pos + 4, 29 );
				if ( 0xE1 === $marker && ( 0 === strpos( $head, "Exif\0" ) || 0 === strpos( $head, 'http://ns.adobe.com/xap' ) ) ) {
					return true;
				}
				$pos += 2 + $seg;
			}
			return false;
		}
		if ( 0 === strpos( $bytes, "\x89PNG" ) ) {
			return false !== strpos( $bytes, 'eXIf' );
		}
		return false;
	}

	/* ---------- Placeholder photo ---------- */

	/**
	 * Why an attachment can't be the placeholder source, or '' when it can: a real JPEG, PNG or WebP within the
	 * upload limits, that is not itself a seller's photo or a placeholder copy.
	 */
	public static function placeholder_problem( $id ) {
		$id = (int) $id;
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			return __( 'That is not an image in the media library.', 'dos-fsbo-core' );
		}
		$path = get_attached_file( $id );
		$mime = $path && is_readable( $path ) ? wp_get_image_mime( $path ) : false;
		if ( ! $mime || ! isset( self::MIMES[ $mime ] ) ) {
			return __( 'The placeholder must be a JPEG, PNG or WebP image.', 'dos-fsbo-core' );
		}
		$size = wp_getimagesize( $path );
		if ( (int) filesize( $path ) > self::MAX_BYTES || ! $size || $size[0] * $size[1] > self::MAX_PIXELS ) {
			return __( 'That image is too large to use as the placeholder (15 MB, 25 megapixels).', 'dos-fsbo-core' );
		}
		if ( self::is_placeholder( $id ) || Data_Model::POST_TYPE === get_post_type( (int) wp_get_post_parent_id( $id ) ) ) {
			return __( 'Choose an image from the media library that is not a listing photo.', 'dos-fsbo-core' );
		}
		return '';
	}

	/** The setting's sanitizer: a bad attachment ID keeps the old value and says why. */
	public static function sanitize_placeholder_setting( $value ) {
		$id = absint( $value );
		if ( 0 === $id ) {
			return 0;
		}
		$problem = self::placeholder_problem( $id );
		if ( '' !== $problem ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'fsbo_placeholder_image', 'fsbo_placeholder_image', __( 'The placeholder photo was not changed.', 'dos-fsbo-core' ) . ' ' . $problem );
			}
			return (int) get_option( 'fsbo_placeholder_image', 0 );
		}
		return $id;
	}

	/** The setting's attachment ID when it is still usable, else 0. */
	private static function placeholder_setting_id() {
		$id = (int) get_option( 'fsbo_placeholder_image', 0 );
		return $id > 0 && '' === self::placeholder_problem( $id ) ? $id : 0;
	}

	/** Path of the placeholder image: the attachment in the setting when valid, else the bundled file. */
	public static function placeholder_source() {
		$id = self::placeholder_setting_id();
		return $id ? get_attached_file( $id ) : plugin_dir_path( PLUGIN_FILE ) . 'assets/placeholder.jpg';
	}

	/** URL of the image sellers get from "Use placeholder", for previews. */
	public static function placeholder_url() {
		$id = self::placeholder_setting_id();
		if ( $id ) {
			$url = wp_get_attachment_image_url( $id, 'medium' );
			if ( $url ) {
				return $url;
			}
		}
		return plugins_url( 'assets/placeholder.jpg', PLUGIN_FILE );
	}

	public static function is_placeholder( $attachment_id ) {
		return (bool) get_post_meta( (int) $attachment_id, self::PLACEHOLDER_META, true );
	}

	/** Attachment IDs on a listing that are placeholders. */
	public static function placeholder_ids( $post_id ) {
		return array_values(
			array_filter(
				Repository::photo_ids( $post_id ),
				array( __CLASS__, 'is_placeholder' )
			)
		);
	}

	/**
	 * Give an empty listing its own copy of the placeholder image, as a normal photo.
	 *
	 * @param \WP_Post $post Listing.
	 * @return int|\WP_Error Attachment ID.
	 */
	public static function add_placeholder( $post ) {
		if ( Repository::photo_ids( $post->ID ) ) {
			return new \WP_Error( 'fsbo_has_photos', __( 'This listing already has photos.', 'dos-fsbo-core' ), array( 'status' => 409 ) );
		}
		$source = self::placeholder_source();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'fsbo-placeholder' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		if ( ! $tmp || ! is_readable( $source ) || ! copy( $source, $tmp ) ) {
			return new \WP_Error( 'fsbo_placeholder_missing', __( 'The placeholder image is not available.', 'dos-fsbo-core' ), array( 'status' => 500 ) );
		}
		$added = self::add(
			$post,
			array(
				'name'     => 'placeholder.jpg',
				'tmp_name' => $tmp,
				'error'    => UPLOAD_ERR_OK,
				'size'     => (int) filesize( $tmp ),
			),
			true
		);
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		if ( is_wp_error( $added ) ) {
			return $added;
		}
		update_post_meta( $added, self::PLACEHOLDER_META, 1 );
		update_post_meta( $added, '_wp_attachment_image_alt', __( 'Photos coming soon', 'dos-fsbo-core' ) );
		return $added;
	}

	/** Delete a listing's placeholder photos once a real one is there. */
	public static function drop_placeholders( $post ) {
		foreach ( self::placeholder_ids( $post->ID ) as $id ) {
			self::remove( $post, $id );
		}
	}

	/** Remove one photo from a listing and delete its file. */
	public static function remove( $post, $attachment_id ) {
		$ids = Repository::photo_ids( $post->ID );
		if ( ! in_array( (int) $attachment_id, $ids, true ) ) {
			return new \WP_Error( 'fsbo_no_photo', __( 'That photo is not on this listing.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		$attachment = get_post( (int) $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || (int) $attachment->post_author !== (int) $post->post_author ) {
			return new \WP_Error( 'fsbo_no_photo', __( 'That photo is not on this listing.', 'dos-fsbo-core' ), array( 'status' => 404 ) );
		}
		wp_delete_attachment( (int) $attachment_id, true );
		Repository::set_photo_ids( $post->ID, array_values( array_diff( $ids, array( (int) $attachment_id ) ) ) );
		return true;
	}
}
