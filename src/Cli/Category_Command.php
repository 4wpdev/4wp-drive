<?php
/**
 * WP-CLI: import a category landing from the hub.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Cli;

use ForWP\Drive\Api\GitHub_Client;
use ForWP\Drive\Import\Category_Importer;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Category command.
 */
final class Category_Command {

	/**
	 * Import <Section>/category.md: description, SEO fields, buttons and FAQ of the category page.
	 *
	 * ## OPTIONS
	 *
	 * <path>...
	 * : Hub path (read from GitHub), e.g. Abilities-API/category.md. With --local: a file on this machine.
	 *
	 * [--local]
	 * : Read the file from the disk.
	 *
	 * ## EXAMPLES
	 *
	 *     wp forwp-drive category Abilities-API/category.md
	 *
	 * @param array<int, string>   $args       Paths.
	 * @param array<string, mixed> $assoc_args Associative args.
	 */
	public static function import( array $args, array $assoc_args ): void {
		$failed = 0;
		foreach ( $args as $path ) {
			if ( ! empty( $assoc_args['local'] ) ) {
				$markdown = is_readable( $path )
					? (string) file_get_contents( $path ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
					: new \WP_Error( 'forwp_drive_category_file', 'File not readable.' );
			} else {
				$markdown = ( new GitHub_Client() )->get_file_contents( $path );
			}
			$term_id = is_wp_error( $markdown ) ? $markdown : Category_Importer::import( $markdown );
			if ( is_wp_error( $term_id ) ) {
				WP_CLI::warning( sprintf( '%s: %s', $path, $term_id->get_error_message() ) );
				++$failed;
				continue;
			}
			WP_CLI::log( sprintf( '%s → category #%d %s', $path, $term_id, (string) get_term_link( $term_id, 'category' ) ) );
		}
		if ( $failed > 0 ) {
			WP_CLI::error( sprintf( '%d failed.', $failed ) );
		}
		WP_CLI::success( sprintf( '%d imported.', count( $args ) ) );
	}
}
