<?php
/**
 * All materials of the hub with their state, for the Analytics screen.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Package;

use ForWP\Drive\Admin\GitHub_Settings;
use ForWP\Drive\Api\GitHub_Client;
use ForWP\Drive\Database\Document_Repository;
use ForWP\Drive\Documents\Document_Status;
use ForWP\Drive\Import\Import_Runner;
use ForWP\Drive\Sources\GitHub_Source;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Read only. State comes from meta.json; folders without meta.json follow the first rule:
 * a file in published/ is published, otherwise the imported post decides.
 */
final class Package_Index {

	private const CACHE_KEY = 'forwp_drive_pkg_index';

	private const BATCH = 50;

	/**
	 * Every material, one row each.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, error: string}
	 */
	public function rows(): array {
		$index = array(
			'packages'  => array(),
			'published' => array(),
		);
		$error = '';

		if ( ( new GitHub_Source() )->is_ready() ) {
			$loaded = $this->load();
			$index  = $loaded['index'];
			$error  = $loaded['error'];
		}

		$rows     = array();
		$seen     = array();
		$links    = $this->linked_posts();
		$site     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$packages = $index['packages'];

		foreach ( $packages as $path => $package ) {
			$post_id = $links[ $path ] ?? 0;
			$post    = $post_id ? get_post( $post_id ) : null;
			$summary = $package['summary'];
			$rows[]  = array(
				'path'      => (string) $path,
				'title'     => $post ? get_the_title( $post ) : basename( (string) $path ),
				'post_id'   => $post ? $post_id : 0,
				'url'       => $summary['url'],
				'has_meta'  => true,
				'invalid'   => ! empty( $package['invalid'] ),
				'site'      => Package_Overview::site_state( $summary, $post ? (string) $post->post_status : '', $site ),
				'networks'  => $summary['networks'],
				'crosspost' => Package_Overview::crosspost( $summary['networks'] ),
			);
			if ( $post ) {
				$seen[ $post_id ] = true;
			}
		}

		$rows = array_merge( $rows, $this->rows_without_meta( $index, $seen ) );
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return strnatcasecmp( $a['path'], $b['path'] );
			}
		);

		return array(
			'rows'  => $rows,
			'error' => $error,
		);
	}

	/**
	 * Materials without meta.json: Drive documents and files in published/.
	 *
	 * @param array<string, mixed> $index Hub index.
	 * @param array<int, bool>     $seen  Posts already listed through a package.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows_without_meta( array $index, array $seen ): array {
		$cfg       = GitHub_Settings::get_public();
		$folder    = trim( (string) $cfg['published'], '/' ) . '/';
		$incoming  = trim( (string) $cfg['incoming'], '/' );
		$prefix    = 'gh:' . $cfg['owner'] . '/' . $cfg['repo'] . ':';
		$published = array_fill_keys( $index['published'], true );
		$repo      = new Document_Repository();
		$rows      = array();

		foreach ( $repo->list_by_statuses( array( Document_Status::READY, Document_Status::IMPORTED ), 5000 ) as $doc ) {
			$post_id   = (int) $doc->wp_post_id;
			$is_github = GitHub_Source::SLUG === (string) $doc->source;
			$path      = (string) $doc->file_name;
			$in_folder = false;

			if ( Package_Manifest::is_package( $repo->decode_metadata( $doc ) ) ) {
				continue;
			}

			if ( $is_github ) {
				if ( 0 !== strpos( (string) $doc->file_id, $prefix ) ) {
					continue; // Another repository.
				}
				$path = substr( (string) $doc->file_id, strlen( $prefix ) );
				if ( self::inside_package( $path, $index['packages'] ) ) {
					continue;
				}

				$relative = '' !== $incoming && 0 === strpos( $path, $incoming . '/' ) ? substr( $path, strlen( $incoming ) + 1 ) : $path;
				foreach ( array( $path, $folder . $relative ) as $candidate ) {
					if ( isset( $published[ $candidate ] ) ) {
						$path      = $candidate;
						$in_folder = true;
						unset( $published[ $candidate ] );
						break;
					}
				}
			}

			if ( $post_id && isset( $seen[ $post_id ] ) ) {
				continue;
			}

			$post = $post_id ? get_post( $post_id ) : null;
			if ( Document_Status::IMPORTED === (string) $doc->status && ! $post && ! $in_folder ) {
				continue; // The post was deleted and the file is gone.
			}
			if ( $post ) {
				$seen[ $post_id ] = true;
			}

			$rows[] = self::row_without_meta(
				$path,
				$post ? get_the_title( $post ) : '',
				$post ? $post_id : 0,
				$post ? Package_Overview::state_from_post( (string) $post->post_status )
					: ( $in_folder ? Package_Overview::SITE_PUBLISHED : Package_Overview::SITE_UNPUBLISHED )
			);
		}

		foreach ( array_keys( $published ) as $path ) {
			if ( ! self::inside_package( (string) $path, $index['packages'] ) ) {
				$rows[] = self::row_without_meta( (string) $path, '', 0, Package_Overview::SITE_PUBLISHED );
			}
		}

		return $rows;
	}

	/**
	 * Row of a material without meta.json.
	 *
	 * @param string $path    File path or name.
	 * @param string $title   Post title, '' when there is no post.
	 * @param int    $post_id Post id or 0.
	 * @param string $site    Site state.
	 * @return array<string, mixed>
	 */
	private static function row_without_meta( string $path, string $title, int $post_id, string $site ): array {
		return array(
			'path'      => $path,
			'title'     => '' !== $title ? $title : basename( $path ),
			'post_id'   => $post_id,
			'url'       => '',
			'has_meta'  => false,
			'invalid'   => false,
			'site'      => $site,
			'networks'  => array(),
			'crosspost' => Package_Overview::crosspost( array() ),
		);
	}

	/**
	 * Whether a file belongs to a folder that has meta.json.
	 *
	 * @param string               $path     Repo path of the file.
	 * @param array<string, mixed> $packages Packages by folder.
	 */
	private static function inside_package( string $path, array $packages ): bool {
		$dir = dirname( $path );
		while ( '.' !== $dir && '' !== $dir ) {
			if ( isset( $packages[ $dir ] ) ) {
				return true;
			}
			$dir = dirname( $dir );
		}

		return false;
	}

	/**
	 * Posts linked to a GitHub package.
	 *
	 * @return array<string, int> Package folder => post id.
	 */
	private function linked_posts(): array {
		$ids = get_posts(
			array(
				'post_type'        => array_values( get_post_types() ),
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'meta_key'         => Import_Runner::PACKAGE_POST_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin report.
				'posts_per_page'   => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language.
			)
		);

		$links = array();
		foreach ( $ids as $post ) {
			$link = get_post_meta( $post->ID, Import_Runner::PACKAGE_POST_META, true );
			if ( ! is_array( $link ) || GitHub_Source::SLUG !== ( $link['source'] ?? '' ) ) {
				continue;
			}
			$path = trim( str_replace( '\\', '/', (string) ( $link['path'] ?? '' ) ), '/' );
			if ( '' !== $path && ( ! isset( $links[ $path ] ) || 'publish' === $post->post_status ) ) {
				$links[ $path ] = (int) $post->ID;
			}
		}

		return $links;
	}

	/**
	 * Hub index: from the cache while nothing was pushed, otherwise only changed meta.json files are read.
	 * When GitHub does not answer, the last known index is returned with the error.
	 *
	 * @return array{index: array<string, mixed>, error: string}
	 */
	private function load(): array {
		$cfg    = GitHub_Settings::get_public();
		$key    = self::CACHE_KEY . '_' . md5( implode( '|', array( $cfg['owner'], $cfg['repo'], $cfg['branch'], $cfg['incoming'], $cfg['published'], $cfg['failed'] ) ) );
		$cached = get_transient( $key );
		$cached = is_array( $cached ) && isset( $cached['head'], $cached['packages'], $cached['published'] ) ? $cached : array(
			'head'      => '',
			'packages'  => array(),
			'published' => array(),
		);

		$client = new GitHub_Client();
		$head   = $client->head_sha();
		if ( ! is_wp_error( $head ) && $head === $cached['head'] ) {
			return array(
				'index' => $cached,
				'error' => '',
			);
		}

		$index = is_wp_error( $head ) ? $head : $this->build( $client, $head, $cfg, $cached['packages'] );
		if ( is_wp_error( $index ) ) {
			return array(
				'index' => $cached,
				'error' => $index->get_error_message(),
			);
		}

		set_transient( $key, $index, WEEK_IN_SECONDS );

		return array(
			'index' => $index,
			'error' => '',
		);
	}

	/**
	 * Read the repository tree and the meta.json files that changed.
	 *
	 * @param GitHub_Client                       $client Client.
	 * @param string                              $head   Head commit.
	 * @param array<string, mixed>                $cfg    GitHub settings.
	 * @param array<string, array<string, mixed>> $known  Packages from the last index.
	 * @return array<string, mixed>|WP_Error
	 */
	private function build( GitHub_Client $client, string $head, array $cfg, array $known ) {
		$files = $client->tree_files( $head );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$incoming  = trim( (string) $cfg['incoming'], '/' );
		$published = trim( (string) $cfg['published'], '/' ) . '/';
		$failed    = trim( (string) $cfg['failed'], '/' ) . '/';
		$by_sha    = array();
		foreach ( $known as $package ) {
			$by_sha[ $package['sha'] ] = $package;
		}

		$manifests = array();
		$articles  = array();
		foreach ( $files as $path => $sha ) {
			$path         = (string) $path;
			$in_published = 0 === strpos( $path, $published );
			$in_incoming  = '' === $incoming || 0 === strpos( $path, $incoming . '/' );
			if ( 0 === strpos( $path, $failed ) || ( ! $in_published && ! $in_incoming ) ) {
				continue;
			}
			if ( Package_Manifest::is_manifest_name( basename( $path ) ) && '.' !== dirname( $path ) ) {
				$manifests[ dirname( $path ) ] = $sha;
			} elseif ( $in_published && preg_match( '/\.(?:md|markdown)$/i', $path ) ) {
				$articles[] = $path;
			}
		}

		$missing = array_values( array_unique( array_diff( $manifests, array_keys( $by_sha ) ) ) );
		foreach ( array_chunk( $missing, self::BATCH ) as $batch ) {
			$texts = $client->blob_texts( $batch );
			if ( is_wp_error( $texts ) ) {
				return $texts;
			}
			foreach ( $batch as $sha ) {
				$data           = json_decode( $texts[ $sha ] ?? '', true );
				$by_sha[ $sha ] = array(
					'sha'     => $sha,
					'invalid' => ! is_array( $data ),
					'summary' => Package_Overview::summarize( is_array( $data ) ? $data : array() ),
				);
			}
		}

		$packages = array();
		foreach ( $manifests as $folder => $sha ) {
			$packages[ $folder ] = $by_sha[ $sha ];
		}

		return array(
			'head'      => $head,
			'packages'  => $packages,
			'published' => $articles,
		);
	}
}
