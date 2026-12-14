<?php
/**
 * Re-import a post from its hub package: read the current files, then update the post.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Import;

use ForWP\Drive\Database\Document_Repository;
use ForWP\Drive\Documents\Document_Status;
use ForWP\Drive\Package\Package_Manifest;
use ForWP\Drive\Sync\Incoming_Scanner;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One post ← one meta.json package.
 */
final class Reimporter {

	/**
	 * @var Document_Repository
	 */
	private $repository;

	public function __construct( ?Document_Repository $repository = null ) {
		$this->repository = $repository ?? new Document_Repository();
	}

	/**
	 * Post whose package a post comes from: itself, or the parent document (an LMS lesson → its course).
	 *
	 * @param int $post_id Post id.
	 * @return int 0 when the post was not imported from a package.
	 */
	public static function source_post_id( int $post_id ): int {
		if ( self::package_link( $post_id ) ) {
			return $post_id;
		}

		/**
		 * Filter the post that carries the package of a post imported by another plugin.
		 *
		 * @param int $source_id Post id with the package, 0 for none.
		 * @param int $post_id   Post being edited.
		 */
		$source_id = (int) apply_filters( 'forwp_drive_reimport_source', 0, $post_id );

		return $source_id > 0 && self::package_link( $source_id ) ? $source_id : 0;
	}

	/**
	 * Hub folder of the package a post was imported from.
	 *
	 * @param int $post_id Post with the package.
	 */
	public static function package_path( int $post_id ): string {
		$link = self::package_link( $post_id );

		return $link ? (string) $link['path'] : '';
	}

	/**
	 * Read the package again and update the post.
	 *
	 * @param int $post_id Post being edited.
	 * @return array{post_id: int, source_id: int, warning: string}|WP_Error
	 */
	public function run( int $post_id ) {
		$source_id = self::source_post_id( $post_id );
		if ( $source_id <= 0 ) {
			return new WP_Error( 'forwp_drive_no_package', __( 'This post was not imported from a hub package.', '4wp-drive' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return new WP_Error( 'forwp_drive_cannot_edit_target', __( 'You do not have permission to edit the selected post.', '4wp-drive' ), array( 'status' => 403 ) );
		}

		$link = self::package_link( $source_id );
		$row  = $this->repository->find_by_file_id( (string) ( $link['file_id'] ?? '' ) );
		// A row left in "importing" by a crashed run must not block the button forever.
		$is_recent = $row && time() - (int) strtotime( (string) $row->updated_at . ' UTC' ) < 10 * MINUTE_IN_SECONDS;
		if ( $row && $is_recent && Document_Status::IMPORTING === (string) $row->status ) {
			return new WP_Error( 'forwp_drive_busy', __( 'This package is being imported right now. Try again in a minute.', '4wp-drive' ), array( 'status' => 409 ) );
		}

		$document_id = $this->read_package( (string) $link['source'], (string) $link['path'] );
		if ( is_wp_error( $document_id ) ) {
			return $document_id;
		}

		// The post is live: the row stays "imported", so a failed import neither loses the link nor moves the hub folder.
		$this->repository->update(
			$document_id,
			array(
				'status'     => Document_Status::IMPORTED,
				'wp_post_id' => $source_id,
			)
		);

		// The current version stays in revisions.
		wp_save_post_revision( $source_id );

		$result = ( new Import_Runner( $this->repository ) )->import(
			$document_id,
			array(
				'mode'           => 'update',
				'target_post_id' => $source_id,
				'post_type'      => (string) get_post_type( $source_id ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'post_id'   => $post_id,
			'source_id' => $source_id,
			'warning'   => (string) ( $result['warning'] ?? '' ),
		);
	}

	/**
	 * Read the current package files from the hub into the document row.
	 *
	 * @param string $source Source slug.
	 * @param string $path   Package folder.
	 * @return int|WP_Error Document id; an error when the hub gave no text (nothing may be imported then).
	 */
	public function read_package( string $source, string $path ) {
		$error  = new WP_Error( 'forwp_drive_refresh', __( 'Could not read the current files from the hub, nothing imported.', '4wp-drive' ), array( 'status' => 502 ) );
		$result = ( new Incoming_Scanner( $this->repository ) )->requeue_package_path( $source, $path );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			return $error;
		}

		$document_id = (int) $result['document_id'];
		$row         = $this->repository->find( $document_id );
		$meta        = $row ? $this->repository->decode_metadata( $row ) : array();
		$text        = trim( (string) ( $meta['body'] ?? '' ) . wp_strip_all_tags( (string) ( $meta['body_html'] ?? '' ) ) );
		$same        = trim( (string) ( $meta['package_folder_id'] ?? '' ), '/' ) === trim( $path, '/' );

		return ! $same || ! Package_Manifest::is_package( $meta ) || '' !== (string) ( $meta['scan_error'] ?? '' ) || '' === $text
			? $error
			: $document_id;
	}

	/**
	 * Package link stored on the post by the import.
	 *
	 * @param int $post_id Post id.
	 * @return array<string, mixed> Empty when there is none.
	 */
	private static function package_link( int $post_id ): array {
		$link = get_post_meta( $post_id, Import_Runner::PACKAGE_POST_META, true );

		return is_array( $link ) && ! empty( $link['source'] ) && ! empty( $link['path'] ) ? $link : array();
	}
}
