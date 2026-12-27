<?php
/**
 * GitHub Contents API client (personal access token).
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Api;

use ForWP\Drive\Admin\GitHub_Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and moves files in a GitHub repo via the Contents API.
 */
final class GitHub_Client {

	private const API = 'https://api.github.com';

	/** GET responses kept with their ETag: a 304 answer does not count against the rate limit. */
	private const ETAG_PREFIX = 'forwp_drive_gh_';
	private const ETAG_TTL    = WEEK_IN_SECONDS;
	private const ETAG_MAX    = 262144;

	/**
	 * Failed requests in this PHP run (a scan result is cached only when nothing failed).
	 *
	 * @var int
	 */
	private static $failures = 0;

	/**
	 * Files of one commit (path => blob sha); null = every call goes to the API.
	 *
	 * @var array<string, string>|null
	 */
	private $snapshot = null;

	/**
	 * Folder listings of the snapshot.
	 *
	 * @var array<string, array<int, array<string, string>>>
	 */
	private $snapshot_dirs = array();

	/**
	 * File texts read in advance (blob sha => text).
	 *
	 * @var array<string, string>
	 */
	private $snapshot_texts = array();

	/**
	 * Answer listings from a commit file list instead of one request per folder.
	 *
	 * @param array<string, string> $files See tree_files().
	 */
	public function use_snapshot( array $files ): void {
		$dirs = array( '' => array() );
		foreach ( array_keys( $files ) as $path ) {
			$path = (string) $path;
			$type = 'file';
			while ( '' !== $path ) {
				$parent = false === strpos( $path, '/' ) ? '' : dirname( $path );
				if ( isset( $dirs[ $parent ][ $path ] ) ) {
					break;
				}
				$dirs[ $parent ][ $path ] = array(
					'type' => $type,
					'path' => $path,
					'name' => basename( $path ),
				);
				$path                     = $parent;
				$type                     = 'dir';
			}
		}

		$this->snapshot      = $files;
		$this->snapshot_dirs = array_map(
			static function ( array $rows ): array {
				ksort( $rows, SORT_STRING );

				return array_values( $rows );
			},
			$dirs
		);
	}

	/**
	 * Read several files of the snapshot in batches. A file that could not be read here is read on demand.
	 *
	 * @param array<int, string> $paths Repo paths.
	 */
	public function preload( array $paths ): void {
		$shas = array();
		foreach ( $paths as $path ) {
			$sha = $this->snapshot[ $path ] ?? '';
			if ( '' !== $sha && ! isset( $this->snapshot_texts[ $sha ] ) ) {
				$shas[ $sha ] = $sha;
			}
		}

		foreach ( array_chunk( array_values( $shas ), 50 ) as $batch ) {
			$texts = $this->blob_texts( $batch );
			if ( is_wp_error( $texts ) ) {
				return;
			}
			$this->snapshot_texts += $texts;
		}
	}

	/**
	 * Count of failed requests so far in this run.
	 */
	public static function failures(): int {
		return self::$failures;
	}

	/**
	 * Head commit sha of the configured branch.
	 *
	 * @return string|WP_Error
	 */
	public function head_sha() {
		$cfg = GitHub_Settings::get_public();
		$res = $this->request( 'GET', '/repos/' . rawurlencode( $cfg['owner'] ) . '/' . rawurlencode( $cfg['repo'] ) . '/commits/' . rawurlencode( $cfg['branch'] ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$sha = (string) ( $res['sha'] ?? '' );

		return '' !== $sha ? $sha : new WP_Error( 'forwp_drive_github_head', __( 'Could not read the branch head.', '4wp-drive' ) );
	}

	/**
	 * Every file of a commit in one request.
	 *
	 * @param string $sha Commit sha.
	 * @return array<string, string>|WP_Error Repo path => blob sha.
	 */
	public function tree_files( string $sha ) {
		$cfg = GitHub_Settings::get_public();
		$res = $this->request( 'GET', '/repos/' . rawurlencode( $cfg['owner'] ) . '/' . rawurlencode( $cfg['repo'] ) . '/git/trees/' . rawurlencode( $sha ) . '?recursive=1' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( ! empty( $res['truncated'] ) || ! is_array( $res['tree'] ?? null ) ) {
			return new WP_Error( 'forwp_drive_github_tree', __( 'GitHub did not return the full file list of the repository.', '4wp-drive' ) );
		}

		$files = array();
		foreach ( $res['tree'] as $entry ) {
			if ( 'blob' === ( $entry['type'] ?? '' ) ) {
				$files[ (string) $entry['path'] ] = (string) $entry['sha'];
			}
		}

		return $files;
	}

	/**
	 * Text of several small files in one GraphQL request.
	 *
	 * @param array<int, string> $shas Blob shas.
	 * @return array<string, string>|WP_Error Blob sha => text, without binary and truncated files.
	 */
	public function blob_texts( array $shas ) {
		$cfg    = GitHub_Settings::get_public();
		$fields = '';
		foreach ( array_values( $shas ) as $i => $sha ) {
			if ( ! preg_match( '/^[0-9a-f]{40,64}$/', $sha ) ) {
				return new WP_Error( 'forwp_drive_github_blob', __( 'Could not read files from GitHub.', '4wp-drive' ) );
			}
			$fields .= sprintf( ' b%1$d: object(oid: "%2$s") { ... on Blob { text isTruncated isBinary } }', $i, $sha );
		}

		$res = $this->request(
			'POST',
			'/graphql',
			array(
				'query'     => 'query($owner: String!, $name: String!) { repository(owner: $owner, name: $name) {' . $fields . ' } }',
				'variables' => array(
					'owner' => $cfg['owner'],
					'name'  => $cfg['repo'],
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$blobs = $res['data']['repository'] ?? null;
		$texts = array();
		foreach ( array_values( $shas ) as $i => $sha ) {
			if ( ! is_array( $blobs ) || ! isset( $blobs[ 'b' . $i ] ) ) {
				$message = (string) ( $res['errors'][0]['message'] ?? '' );

				return new WP_Error( 'forwp_drive_github_blob', '' !== $message ? $message : __( 'Could not read files from GitHub.', '4wp-drive' ) );
			}
			$blob = $blobs[ 'b' . $i ];
			if ( empty( $blob['isTruncated'] ) && empty( $blob['isBinary'] ) && is_string( $blob['text'] ?? null ) ) {
				$texts[ $sha ] = $blob['text'];
			}
		}

		return $texts;
	}

	/**
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_path( string $path ) {
		$path = trim( $path, '/' );
		if ( null !== $this->snapshot && ! isset( $this->snapshot[ $path ] ) ) {
			return $this->snapshot_dirs[ $path ] ?? self::not_in_repository( $path );
		}

		$res = $this->request( 'GET', $this->contents_path( $path ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( isset( $res['type'] ) && 'file' === $res['type'] ) {
			return array( $res );
		}

		return is_array( $res ) ? $res : array();
	}

	/**
	 * @return string|WP_Error File contents (decoded).
	 */
	public function get_file_contents( string $path ) {
		if ( null !== $this->snapshot ) {
			$path = trim( $path, '/' );
			$sha  = $this->snapshot[ $path ] ?? '';
			if ( '' === $sha ) {
				return self::not_in_repository( $path );
			}
			if ( isset( $this->snapshot_texts[ $sha ] ) ) {
				return $this->snapshot_texts[ $sha ];
			}
		}

		$res = $this->request( 'GET', $this->contents_path( $path ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( ! is_array( $res ) || ( $res['type'] ?? '' ) !== 'file' ) {
			return new WP_Error( 'forwp_drive_github_file', __( 'GitHub path is not a file.', '4wp-drive' ) );
		}

		$encoding = (string) ( $res['encoding'] ?? '' );
		$content  = (string) ( $res['content'] ?? '' );
		if ( 'base64' === $encoding ) {
			$decoded = base64_decode( str_replace( "\n", '', $content ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $decoded ) {
				return new WP_Error( 'forwp_drive_github_decode', __( 'Could not decode GitHub file.', '4wp-drive' ) );
			}

			return $decoded;
		}

		// Over 1 MB the API sends no content. Its download_url is not used: it expires, and a cached answer (ETag) keeps the old one.
		return '' !== $content ? $content : $this->download( $path );
	}

	/**
	 * Raw bytes of a file (up to 100 MB), never cached.
	 *
	 * @param string $path Repo path.
	 * @return string|WP_Error
	 */
	private function download( string $path ) {
		$response = wp_remote_get(
			self::API . $this->contents_path( $path ),
			array(
				'timeout' => 120,
				'headers' => array(
					'Authorization' => 'Bearer ' . GitHub_Settings::get_token(),
					'Accept'        => 'application/vnd.github.raw+json',
					'User-Agent'    => '4wp-drive',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'forwp_drive_github_download',
				/* translators: 1: file path, 2: HTTP status code. */
				sprintf( __( 'GitHub did not return the file %1$s (HTTP %2$d).', '4wp-drive' ), $path, $code ),
				array( 'status' => $code )
			);
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Read a file with its blob sha (needed to update it).
	 *
	 * @param string $path Repo path.
	 * @return array{content: string, sha: string}|WP_Error
	 */
	public function get_file( string $path ) {
		$res = $this->request( 'GET', $this->contents_path( $path ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		if ( ! is_array( $res ) || ( $res['type'] ?? '' ) !== 'file' || '' === (string) ( $res['sha'] ?? '' ) ) {
			return new WP_Error( 'forwp_drive_github_file', __( 'GitHub path is not a file.', '4wp-drive' ) );
		}

		$content = base64_decode( str_replace( "\n", '', (string) ( $res['content'] ?? '' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $content ) {
			return new WP_Error( 'forwp_drive_github_decode', __( 'Could not decode GitHub file.', '4wp-drive' ) );
		}

		return array(
			'content' => $content,
			'sha'     => (string) $res['sha'],
		);
	}

	/**
	 * Update an existing file. GitHub rejects the write (409) when $sha is stale.
	 *
	 * @param string $path    Repo path.
	 * @param string $content New file contents.
	 * @param string $sha     Blob sha the change is based on.
	 * @param string $message Commit message.
	 * @return true|WP_Error
	 */
	public function put_file( string $path, string $content, string $sha, string $message ) {
		$put = $this->request(
			'PUT',
			$this->contents_path( $path, false ),
			array(
				'message' => $message,
				'content' => base64_encode( $content ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'sha'     => $sha,
				'branch'  => GitHub_Settings::get_public()['branch'],
			)
		);

		return is_wp_error( $put ) ? $put : true;
	}

	/**
	 * Move a file from one repo path to another (create + delete).
	 *
	 * @return true|WP_Error
	 */
	public function move_file( string $from_path, string $to_path ) {
		$from = $this->request( 'GET', $this->contents_path( $from_path ) );
		if ( is_wp_error( $from ) ) {
			return $from;
		}

		$content = (string) ( $from['content'] ?? '' );
		$sha     = (string) ( $from['sha'] ?? '' );
		if ( '' === $content || '' === $sha ) {
			$raw = $this->get_file_contents( $from_path );
			if ( is_wp_error( $raw ) ) {
				return $raw;
			}
			$content = base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$put = $this->request(
			'PUT',
			$this->contents_path( $to_path, false ),
			array(
				'message' => '4WP Drive: move to ' . $to_path,
				'content' => str_replace( "\n", '', $content ),
				'branch'  => GitHub_Settings::get_public()['branch'],
			)
		);
		if ( is_wp_error( $put ) ) {
			return $put;
		}

		$delete = $this->request(
			'DELETE',
			$this->contents_path( $from_path, false ),
			array(
				'message' => '4WP Drive: remove from incoming',
				'sha'     => $sha,
				'branch'  => GitHub_Settings::get_public()['branch'],
			)
		);

		return is_wp_error( $delete ) ? $delete : true;
	}

	/**
	 * The commit has no such path. Not a failed request: the answer is final for this commit.
	 *
	 * @param string $path Repo path.
	 */
	private static function not_in_repository( string $path ): WP_Error {
		return new WP_Error(
			'forwp_drive_github_missing',
			/* translators: %s: file path in the repository. */
			sprintf( __( 'The repository has no file %s.', '4wp-drive' ), $path ),
			array( 'status' => 404 )
		);
	}

	private function contents_path( string $path, bool $with_ref = true ): string {
		$cfg   = GitHub_Settings::get_public();
		$owner = rawurlencode( $cfg['owner'] );
		$repo  = rawurlencode( $cfg['repo'] );
		$path  = trim( str_replace( '\\', '/', $path ), '/' );
		$base  = '/repos/' . $owner . '/' . $repo . '/contents';
		if ( '' !== $path ) {
			$enc   = str_replace( '%2F', '/', rawurlencode( $path ) );
			$base .= '/' . $enc;
		}

		if ( ! $with_ref ) {
			return $base;
		}

		return $base . '?ref=' . rawurlencode( $cfg['branch'] );
	}

	/**
	 * @param array<string, mixed> $body JSON body.
	 * @return array<string, mixed>|WP_Error
	 */
	private function request( string $method, string $path, array $body = array() ) {
		$token = GitHub_Settings::get_token();
		if ( '' === $token ) {
			return new WP_Error( 'forwp_drive_github_token', __( 'GitHub token is missing.', '4wp-drive' ) );
		}

		$url  = self::API . $path;
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/vnd.github+json',
				'User-Agent'    => '4wp-drive',
			),
		);

		if ( ! empty( $body ) ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$is_get    = 'GET' === $method;
		$cache_key = self::ETAG_PREFIX . md5( $url . '|' . substr( md5( $token ), 0, 8 ) );
		$cached    = $is_get ? get_transient( $cache_key ) : false;
		if ( is_array( $cached ) && ! empty( $cached['etag'] ) ) {
			$args['headers']['If-None-Match'] = (string) $cached['etag'];
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			++self::$failures;
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 304 === $code && is_array( $cached ) && is_array( $cached['data'] ?? null ) ) {
			return $cached['data'];
		}

		$raw  = wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $is_get && $code >= 200 && $code < 300 && is_array( $data ) ) {
			$etag = (string) wp_remote_retrieve_header( $response, 'etag' );
			if ( '' !== $etag && strlen( $raw ) <= self::ETAG_MAX ) {
				set_transient(
					$cache_key,
					array(
						'etag' => $etag,
						'data' => $data,
					),
					self::ETAG_TTL
				);
			}
		}

		if ( $code < 200 || $code >= 300 ) {
			++self::$failures;
			$message = is_array( $data ) && isset( $data['message'] )
				? (string) $data['message']
				: __( 'GitHub API error.', '4wp-drive' );

			if ( 404 === (int) $code ) {
				$cfg = GitHub_Settings::get_public();
				$message = sprintf(
					/* translators: 1: owner/repo, 2: branch */
					__( 'GitHub repository not found or this token cannot access it: %1$s (branch %2$s). Check Owner/Repository in Settings → Storage sources → GitHub.', '4wp-drive' ),
					$cfg['owner'] . '/' . $cfg['repo'],
					$cfg['branch']
				);
			}

			return new WP_Error( 'forwp_drive_github_api', $message, array( 'status' => $code ) );
		}

		return is_array( $data ) ? $data : array();
	}
}
