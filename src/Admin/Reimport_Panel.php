<?php
/**
 * "4WP Drive" panel on the post edit screen: one big Reimport button.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Admin;

use ForWP\Drive\Import\Reimporter;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Block editor: a panel in the post settings sidebar. Classic editor: a side meta box.
 * Shown only for posts imported from a hub package.
 */
final class Reimport_Panel {

	private const HANDLE = 'forwp-drive-reimport';

	/**
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_meta_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Classic editor only: the block editor gets its own panel.
	 *
	 * @param string $post_type Post type.
	 * @param mixed  $post      Post (other screens pass other objects).
	 */
	public static function add_meta_box( $post_type, $post = null ): void {
		if ( ! $post instanceof WP_Post || ! self::is_available( $post ) ) {
			return;
		}

		add_meta_box(
			'forwp-drive-reimport-box',
			__( '4WP Drive', '4wp-drive' ),
			static function (): void {
				echo '<div data-forwp-drive-reimport></div>';
			},
			(string) $post_type,
			'side',
			'high',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * @param string $hook_suffix Current screen hook.
	 */
	public static function enqueue( string $hook_suffix ): void {
		$post = get_post();
		if ( 'post.php' !== $hook_suffix || ! $post instanceof WP_Post || ! self::is_available( $post ) ) {
			return;
		}

		$source_id = Reimporter::source_post_id( (int) $post->ID );
		$screen    = get_current_screen();
		$is_block  = $screen && $screen->is_block_editor();
		$path      = FORWP_DRIVE_PATH . 'assets/reimport.js';

		wp_enqueue_script(
			self::HANDLE,
			FORWP_DRIVE_URL . 'assets/reimport.js',
			$is_block ? array( 'wp-api-fetch', 'wp-plugins', 'wp-element', 'wp-data', 'wp-editor', 'wp-edit-post' ) : array( 'wp-api-fetch' ),
			is_readable( $path ) ? (string) filemtime( $path ) : FORWP_DRIVE_VERSION,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.forwpDriveReimport = ' . wp_json_encode(
				array(
					'path'        => '/forwp-drive/v1/posts/' . (int) $post->ID . '/reimport',
					'package'     => Reimporter::package_path( $source_id ),
					'sourceTitle' => $source_id === (int) $post->ID ? '' : html_entity_decode( get_the_title( $source_id ), ENT_QUOTES, 'UTF-8' ),
					'i18n'        => array(
						'panel'      => __( '4WP Drive', '4wp-drive' ),
						'button'     => __( 'Reimport', '4wp-drive' ),
						'working'    => __( 'Reading the hub and importing…', '4wp-drive' ),
						'done'       => __( 'Done. Reloading…', '4wp-drive' ),
						'reload'     => __( 'Reload the page', '4wp-drive' ),
						/* translators: %s: title of the post the package belongs to, e.g. a course */
						'whole'      => __( 'Re-imports the whole package: %s', '4wp-drive' ),
						'background' => __( 'Started. This page is updated in the background, reload it in a few minutes.', '4wp-drive' ),
						'dirty'      => __( 'You have unsaved changes. Reimport will replace them with the text from the hub. Continue?', '4wp-drive' ),
						'timeout'    => __( 'The server did not answer in time. The import may still be running: reload the page in a minute.', '4wp-drive' ),
					),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}

	/**
	 * @param WP_Post $post Post being edited.
	 */
	private static function is_available( WP_Post $post ): bool {
		$source_id = Reimporter::source_post_id( (int) $post->ID );

		return $source_id > 0 && current_user_can( 'edit_post', $source_id ) && current_user_can( 'upload_files' );
	}
}
