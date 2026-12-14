<?php
/**
 * Import a Google Drive image as the post featured image.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Import;

use ForWP\Drive\Api\Google_Drive_Client;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads Drive image bytes and sideloads into the media library.
 */
final class Featured_Image_Importer {

	/**
	 * Google Drive API client.
	 *
	 * @var Google_Drive_Client
	 */
	private $client;

	/**
	 * Store the Drive client used for downloads.
	 *
	 * @param Google_Drive_Client $client Drive client.
	 */
	public function __construct( Google_Drive_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Attach Drive image as featured image using image-{slug}.{ext} filename.
	 *
	 * @param string $file_id   Drive file id.
	 * @param string $file_name Original Drive filename.
	 * @param int    $post_id   WordPress post id.
	 * @param string $slug      Post slug.
	 * @return int|WP_Error Attachment id.
	 */
	public function attach_from_drive( string $file_id, string $file_name, int $post_id, string $slug ) {
		return $this->sideload_from_drive( $file_id, $file_name, $post_id, $slug, true );
	}

	/**
	 * Download a Drive image into the media library (optionally set featured).
	 *
	 * @param string $file_id      Drive file id.
	 * @param string $file_name    Original Drive filename.
	 * @param int    $post_id      Parent post id.
	 * @param string $slug         Post slug (used when setting featured filename).
	 * @param bool   $set_featured Whether to call set_post_thumbnail().
	 * @return int|WP_Error Attachment id.
	 */
	public function sideload_from_drive( string $file_id, string $file_name, int $post_id, string $slug, bool $set_featured = false ) {
		if ( '' === $file_id ) {
			return new WP_Error( 'forwp_drive_no_image', __( 'Featured image file is missing.', '4wp-drive' ) );
		}

		return self::sideload_from_bytes( $this->client->download_file( $file_id ), $file_name, $post_id, $slug, $set_featured );
	}

	/**
	 * Sideload already-downloaded image bytes into the media library.
	 *
	 * @param string|WP_Error $binary       File bytes or a download error.
	 * @param string          $file_name    Original filename.
	 * @param int             $post_id      Parent post id.
	 * @param string          $slug         Post slug.
	 * @param bool            $set_featured Whether to call set_post_thumbnail().
	 * @return int|WP_Error Attachment id.
	 */
	public static function sideload_from_bytes( $binary, string $file_name, int $post_id, string $slug, bool $set_featured = false ) {
		if ( is_wp_error( $binary ) ) {
			return $binary;
		}

		if ( ! is_string( $binary ) || '' === $binary || $post_id <= 0 ) {
			return new WP_Error( 'forwp_drive_no_image', __( 'Featured image file is missing.', '4wp-drive' ) );
		}

		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			$slug = 'imported';
		}

		$filename = $set_featured
			? self::build_filename( $slug, $file_name )
			: self::build_content_filename( $slug, $file_name );

		$existing = Media_Reuse::find( $binary, $filename, $post_id );
		if ( $existing > 0 ) {
			if ( $set_featured ) {
				set_post_thumbnail( $post_id, $existing );
			}

			return $existing;
		}

		$upload = wp_upload_bits( $filename, null, $binary );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'forwp_drive_upload_failed', (string) $upload['error'] );
		}

		$filetype  = wp_check_filetype( $filename, null );
		$mime_type = ! empty( $filetype['type'] ) ? $filetype['type'] : 'image/jpeg';
		$attachment = array(
			'post_mime_type' => $mime_type,
			'post_title'     => preg_replace( '/\.[^.]+$/', '', $filename ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attachment_id = wp_insert_attachment( $attachment, $upload['file'], $post_id );
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return is_wp_error( $attachment_id )
				? $attachment_id
				: new WP_Error( 'forwp_drive_attachment_failed', __( 'Could not create media attachment.', '4wp-drive' ) );
		}

		Media_Reuse::remember( (int) $attachment_id, $binary );

		require_once ABSPATH . 'wp-admin/includes/image.php';

		$metadata = wp_generate_attachment_metadata( (int) $attachment_id, $upload['file'] );
		if ( is_array( $metadata ) ) {
			wp_update_attachment_metadata( (int) $attachment_id, $metadata );
		}

		if ( $set_featured ) {
			set_post_thumbnail( $post_id, (int) $attachment_id );
		}

		return (int) $attachment_id;
	}

	/**
	 * Write alt text and caption on an imported image.
	 *
	 * Alt falls back to the post title, so a featured image is never left without alt text.
	 * An empty caption leaves the existing caption untouched.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $alt           Alt text from the document ("image_alt").
	 * @param string $caption       Caption from the document ("image_caption").
	 * @param string $fallback_alt  Used when $alt is empty (usually the post title).
	 */
	public static function apply_alt_caption( int $attachment_id, string $alt, string $caption, string $fallback_alt = '' ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}

		$alt = trim( '' !== trim( $alt ) ? $alt : $fallback_alt );
		if ( '' !== $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		}

		$caption = trim( $caption );
		if ( '' !== $caption ) {
			wp_update_post(
				array(
					'ID'           => $attachment_id,
					'post_excerpt' => sanitize_text_field( $caption ),
				)
			);
		}
	}

	/**
	 * Build media filename: image-{slug}.{ext}
	 *
	 * @param string $slug      Post slug.
	 * @param string $file_name Original Drive filename.
	 */
	public static function build_filename( string $slug, string $file_name ): string {
		$slug = sanitize_file_name( $slug );
		if ( '' === $slug ) {
			$slug = 'imported';
		}

		$ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( '' === $ext || ! preg_match( '/^(jpe?g|png|gif|webp|avif)$/i', $ext ) ) {
			$ext = 'jpg';
		}

		return 'image-' . $slug . '.' . $ext;
	}

	/**
	 * Build content image filename preserving the Drive basename.
	 *
	 * @param string $slug      Post slug (fallback prefix).
	 * @param string $file_name Original Drive filename.
	 */
	public static function build_content_filename( string $slug, string $file_name ): string {
		$base = sanitize_file_name( $file_name );
		if ( '' !== $base ) {
			return $base;
		}

		return self::build_filename( $slug, $file_name );
	}
}
