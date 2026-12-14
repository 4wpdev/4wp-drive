<?php
/**
 * WP-CLI: list and import hub documents without the Incoming screen.
 *
 *   wp forwp-drive list --search=Videos/WC
 *   wp forwp-drive import Videos/WC01-woocommerce-developer --user=admin
 *   wp forwp-drive import "Videos/WC*" LMS4WP/courses/woocommerce-development --user=admin --sync
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Cli;

use ForWP\Drive\Database\Document_Repository;
use ForWP\Drive\Database\Schema;
use ForWP\Drive\Documents\Document_Status;
use ForWP\Drive\Import\Import_Runner;
use ForWP\Drive\Import\Seo_Meta_Applicator;
use ForWP\Drive\Package\Package_Manifest;
use ForWP\Drive\Sync\Incoming_Scanner;
use WP_CLI;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * List / import commands.
 */
final class Import_Command {

	/**
	 * List hub documents Drive knows about.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<path>]
	 * : Part of the hub path, e.g. Videos/WC.
	 *
	 * [--status=<status>]
	 * : ready, imported, failed, ...
	 *
	 * [--format=<format>]
	 * : table, csv, json. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp forwp-drive list --search=Videos/WC
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Associative args.
	 */
	public static function list_documents( array $args, array $assoc_args ): void {
		unset( $args );
		global $wpdb;

		$table  = Schema::table_name();
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $assoc_args['search'] ) ) {
			$where[]  = 'file_id LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $assoc_args['search'] ) . '%';
		}
		if ( ! empty( $assoc_args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = sanitize_key( (string) $assoc_args['status'] );
		}
		$sql = "SELECT id, file_id, status, wp_post_id FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY file_id LIMIT 500';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'id'      => (int) $row['id'],
				'path'    => self::path_of( (string) $row['file_id'] ),
				'status'  => (string) $row['status'],
				'post_id' => (int) $row['wp_post_id'],
			);
		}
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $items, array( 'id', 'path', 'status', 'post_id' ) );
	}

	/**
	 * Import hub documents: the package original of each folder (meta.json), or a file path.
	 * An already imported document updates its post ("Update existing post"); a new one needs --post-type.
	 * A path ending with * takes every package under that prefix.
	 *
	 * ## OPTIONS
	 *
	 * <path>...
	 * : Hub folder or file, e.g. Videos/WC01-woocommerce-developer, "Videos/WC*".
	 *
	 * [--sync]
	 * : Scan the hub first (same as wp forwp-drive sync).
	 *
	 * [--post-type=<type>]
	 * : Post type for documents that were never imported.
	 *
	 * [--target=<post_id>]
	 * : Update this post instead of the one the document was imported to (one path only).
	 *
	 * [--fields-only]
	 * : Fill only the empty header fields (SEO title and description, focus keyphrase, source URL…) of imported posts.
	 * Values set on the site, title, content, media and platforms stay as they are.
	 *
	 * [--dry-run]
	 * : Show what would be imported.
	 *
	 * ## EXAMPLES
	 *
	 *     wp forwp-drive import "Videos/WC*" --sync --user=admin
	 *     wp forwp-drive import "Videos/*" --fields-only --user=admin
	 *
	 * @param array<int, string>   $args       Hub paths.
	 * @param array<string, mixed> $assoc_args Associative args.
	 */
	public static function import( array $args, array $assoc_args ): void {
		if ( get_current_user_id() <= 0 ) {
			WP_CLI::error( 'Run with --user=<admin login>: import checks edit rights.' );
		}

		if ( ! empty( $assoc_args['sync'] ) ) {
			$scan = ( new Incoming_Scanner() )->run();
			if ( is_wp_error( $scan ) ) {
				WP_CLI::error( $scan->get_error_message() );
			}
			WP_CLI::log( sprintf( 'Synced: %d file(s) scanned.', (int) ( $scan['scanned'] ?? 0 ) ) );
		}

		$repo   = new Document_Repository();
		$dry    = ! empty( $assoc_args['dry-run'] );
		$ptype  = sanitize_key( (string) ( $assoc_args['post-type'] ?? '' ) );
		$target = absint( $assoc_args['target'] ?? 0 );
		$fields = ! empty( $assoc_args['fields-only'] );
		$failed = 0;
		$done   = 0;

		if ( $target > 0 && ( 1 !== count( $args ) || ! get_post( $target ) ) ) {
			WP_CLI::error( '--target needs one path and an existing post.' );
		}

		foreach ( $args as $path ) {
			$rows = self::originals_for( (string) $path, $repo );
			if ( ! $rows ) {
				WP_CLI::warning( sprintf( '%s: no importable document (run with --sync?).', $path ) );
				++$failed;
				continue;
			}

			if ( $target > 0 && count( $rows ) > 1 ) {
				WP_CLI::error( '--target: the path matches more than one document.' );
			}

			foreach ( $rows as $row ) {
				$label   = self::path_of( (string) $row->file_id );
				$post_id = $target > 0 ? $target : (int) $row->wp_post_id;
				$exists  = $post_id > 0 && get_post( $post_id );

				if ( ! Document_Status::can_import( (string) $row->status ) ) {
					WP_CLI::warning( sprintf( '%s: status "%s" cannot be imported.', $label, $row->status ) );
					++$failed;
					continue;
				}

				$options = $exists
					? array(
						'mode'           => 'update',
						'target_post_id' => $post_id,
						'post_type'      => (string) get_post_type( $post_id ),
					)
					: array( 'mode' => 'create', 'post_type' => $ptype );

				if ( $exists && 'trash' === get_post_status( $post_id ) ) {
					WP_CLI::warning( sprintf( '%s: post #%d is in the trash. Use --target=<post_id>.', $label, $post_id ) );
					++$failed;
					continue;
				}

				if ( ! $exists && $fields ) {
					WP_CLI::log( sprintf( 'skip   %s (never imported)', $label ) );
					continue;
				}

				if ( ! $exists && '' === $ptype ) {
					WP_CLI::log( sprintf( 'skip   %s (never imported; --post-type creates it)', $label ) );
					continue;
				}

				if ( $dry ) {
					WP_CLI::log( sprintf( '%-6s %s%s', $exists ? 'update' : 'create', $label, $exists ? " (#{$post_id})" : " ({$ptype})" ) );
					continue;
				}

				$fresh = self::refresh( $row, $repo );
				if ( is_wp_error( $fresh ) ) {
					WP_CLI::warning( sprintf( '%s: %s', $label, $fresh->get_error_message() ) );
					++$failed;
					continue;
				}

				if ( $fields ) {
					if ( ! current_user_can( 'edit_post', $post_id ) ) {
						WP_CLI::warning( sprintf( '%s: no permission to edit #%d.', $label, $post_id ) );
						++$failed;
						continue;
					}
					$current = $repo->find( (int) $row->id );
					$header  = $current ? ( $repo->decode_metadata( $current )['meta'] ?? array() ) : array();
					$header  = array_filter(
						is_array( $header ) ? $header : array(),
						static fn( $value, $key ): bool => '' !== (string) $value && '' === trim( (string) get_post_meta( $post_id, (string) $key, true ) ),
						ARRAY_FILTER_USE_BOTH
					);
					( new Seo_Meta_Applicator() )->apply( $post_id, $header );
					++$done;
					WP_CLI::log( sprintf( 'fields %s → #%d: %s', $label, $post_id, $header ? implode( ', ', array_keys( $header ) ) : 'nothing to fill' ) );
					continue;
				}

				$result = ( new Import_Runner( $repo ) )->import( (int) $row->id, $options );
				if ( is_wp_error( $result ) ) {
					WP_CLI::warning( sprintf( '%s: %s', $label, $result->get_error_message() ) );
					++$failed;
					continue;
				}
				++$done;
				WP_CLI::log( sprintf( '%-6s %s → #%d', $exists ? 'update' : 'create', $label, (int) ( $result['post_id'] ?? 0 ) ) );
			}
		}

		if ( $failed > 0 ) {
			WP_CLI::error( sprintf( '%d imported, %d failed.', $done, $failed ) );
		}
		WP_CLI::success( $dry ? 'Dry run.' : sprintf( '%d imported.', $done ) );
	}

	/**
	 * The hub scan skips imported packages, so their stored text is the one of the last import:
	 * read the package again before updating the post.
	 *
	 * @param object              $row  Document row.
	 * @param Document_Repository $repo Repository.
	 * @return true|WP_Error
	 */
	private static function refresh( $row, Document_Repository $repo ) {
		$meta = $repo->decode_metadata( $row );
		if ( Document_Status::IMPORTED !== (string) $row->status || ! Package_Manifest::is_in_progress( $meta ) ) {
			return true;
		}

		$error  = new WP_Error( 'forwp_drive_refresh', 'could not read the current files from the hub, nothing imported.' );
		$result = ( new Incoming_Scanner( $repo ) )->requeue_package_path( (string) $row->source, (string) ( $meta['package_folder_id'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_array( $result ) ) {
			return $error;
		}

		$current = $repo->find( (int) $row->id );
		$meta    = $current ? $repo->decode_metadata( $current ) : array();
		$text    = trim( (string) ( $meta['body'] ?? '' ) . wp_strip_all_tags( (string) ( $meta['body_html'] ?? '' ) ) );

		return '' !== (string) ( $meta['scan_error'] ?? '' ) || '' === $text ? $error : true;
	}

	/**
	 * Hub path from a Drive file id ("gh:owner/repo:path" → "path").
	 */
	private static function path_of( string $file_id ): string {
		$parts = explode( ':', $file_id, 3 );
		return 3 === count( $parts ) ? $parts[2] : $file_id;
	}

	/**
	 * Package originals under a hub path (folder, folder prefix with *, or one file).
	 *
	 * @return object[]
	 */
	private static function originals_for( string $path, Document_Repository $repo ): array {
		global $wpdb;

		$path   = trim( $path, " /" );
		$prefix = '*' === substr( $path, -1 );
		$path   = rtrim( $path, '*' );
		$table  = Schema::table_name();
		$like   = '%:' . $wpdb->esc_like( $path ) . ( $prefix ? '%' : '/%' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE file_id LIKE %s OR file_id LIKE %s ORDER BY file_id", $like, '%:' . $wpdb->esc_like( $path ) ) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( Document_Status::REMOVED === (string) $row->status ) {
				continue;
			}
			$meta = $repo->decode_metadata( $row );
			$file = (string) ( $meta['github_path'] ?? self::path_of( (string) $row->file_id ) );
			// Only the original of a meta.json package; plain files only when named exactly.
			if ( Package_Manifest::is_package( $meta ) ) {
				if ( Package_Manifest::is_blocked_file( $meta, $file ) ) {
					continue;
				}
			} elseif ( self::path_of( (string) $row->file_id ) !== $path ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}
}
