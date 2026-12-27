<?php
/**
 * State of every material: published on the site, cross-posting progress.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Package;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules, no requests and no database.
 *
 * Published means published on the site. Networks are counted from meta.json as it is now:
 * every declared network posted = done, otherwise in progress. A network added later
 * reopens the material. Replicas of an already posted network do not change the state.
 */
final class Package_Overview {

	public const SITE_PUBLISHED   = 'published';
	public const SITE_SCHEDULED   = 'scheduled';
	public const SITE_UNPUBLISHED = 'unpublished';

	public const CROSSPOST_NONE        = 'none';
	public const CROSSPOST_IN_PROGRESS = 'in_progress';
	public const CROSSPOST_DONE        = 'done';

	public const GROUP_ALL         = 'all';
	public const GROUP_OFF_SITE    = 'off_site';
	public const GROUP_IN_PROGRESS = 'in_progress';
	public const GROUP_DONE        = 'done';
	public const GROUP_NO_NETWORKS = 'no_networks';
	public const GROUP_NO_META     = 'no_meta';

	public const GROUPS = array( self::GROUP_OFF_SITE, self::GROUP_IN_PROGRESS, self::GROUP_DONE, self::GROUP_NO_NETWORKS, self::GROUP_NO_META );

	/**
	 * Materials with this many networks left (or fewer) are listed first.
	 */
	public const ALMOST_DONE_MAX = 2;

	private const SKIPPED = array( 'skip', 'skipped' );

	/**
	 * Keep only what the overview needs from meta.json.
	 *
	 * @param array<string, mixed> $data Decoded meta.json.
	 * @return array{status: string, url: string, networks: array<string, array{status: string, url: string}>}
	 */
	public static function summarize( array $data ): array {
		$original = isset( $data['original'] ) && is_array( $data['original'] ) ? $data['original'] : array();
		$declared = isset( $data['platforms'] ) && is_array( $data['platforms'] ) ? $data['platforms'] : array();
		$networks = array();

		foreach ( $declared as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$networks[ (string) $key ] = array(
				'status' => self::text( $entry['status'] ?? '' ),
				'url'    => self::text( $entry['url'] ?? '' ),
			);
		}

		return array(
			'status'   => self::text( $original['status'] ?? '' ),
			'url'      => self::text( $original['url'] ?? '' ),
			'networks' => $networks,
		);
	}

	/**
	 * Site state of a package.
	 *
	 * The live post decides when meta.json points to this site (or has no URL yet). On a copy of the
	 * site (local, staging) "published" in meta.json is about the original site and is respected.
	 *
	 * @param array<string, mixed> $summary     See summarize().
	 * @param string               $post_status Status of the linked post here, '' when there is none.
	 * @param string               $site_host   Host of this site.
	 */
	public static function site_state( array $summary, string $post_status, string $site_host ): string {
		$url_host  = (string) parse_url( (string) ( $summary['url'] ?? '' ), PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure class, absolute URLs only.
		$same_site = '' === $url_host || strtolower( $url_host ) === strtolower( $site_host );
		$published = 'published' === ( $summary['status'] ?? '' );

		if ( $published && ( '' === $post_status || ! $same_site ) ) {
			return self::SITE_PUBLISHED;
		}

		return self::state_from_post( $post_status );
	}

	/**
	 * Site state from a WordPress post status.
	 *
	 * @param string $post_status Post status, '' when there is no post.
	 */
	public static function state_from_post( string $post_status ): string {
		if ( 'publish' === $post_status ) {
			return self::SITE_PUBLISHED;
		}

		return 'future' === $post_status ? self::SITE_SCHEDULED : self::SITE_UNPUBLISHED;
	}

	/**
	 * Cross-posting progress. Networks marked "skip" are not expected and not counted.
	 *
	 * @param array<string, array<string, string>> $networks See summarize().
	 * @return array{state: string, posted: int, total: int}
	 */
	public static function crosspost( array $networks ): array {
		$posted = 0;
		$total  = 0;
		foreach ( $networks as $network ) {
			$status = (string) ( $network['status'] ?? '' );
			if ( in_array( $status, self::SKIPPED, true ) ) {
				continue;
			}
			++$total;
			$posted += 'posted' === $status ? 1 : 0;
		}

		$state = self::CROSSPOST_NONE;
		if ( $total > 0 ) {
			$state = $posted === $total ? self::CROSSPOST_DONE : self::CROSSPOST_IN_PROGRESS;
		}

		return array(
			'state'  => $state,
			'posted' => $posted,
			'total'  => $total,
		);
	}

	/**
	 * Networks still to be posted.
	 *
	 * @param array<string, array<string, string>> $networks See summarize().
	 * @return array<int, string> Network keys.
	 */
	public static function remaining( array $networks ): array {
		$left = array();
		foreach ( $networks as $key => $network ) {
			$status = (string) ( $network['status'] ?? '' );
			if ( 'posted' !== $status && ! in_array( $status, self::SKIPPED, true ) ) {
				$left[] = (string) $key;
			}
		}

		return $left;
	}

	/**
	 * The single group a material belongs to.
	 *
	 * @param array<string, mixed> $row Row with site, crosspost and has_meta.
	 */
	public static function group( array $row ): string {
		if ( empty( $row['has_meta'] ) ) {
			return self::GROUP_NO_META;
		}
		if ( self::SITE_PUBLISHED !== $row['site'] ) {
			return self::GROUP_OFF_SITE;
		}

		$map = array(
			self::CROSSPOST_IN_PROGRESS => self::GROUP_IN_PROGRESS,
			self::CROSSPOST_DONE        => self::GROUP_DONE,
		);

		return $map[ $row['crosspost']['state'] ] ?? self::GROUP_NO_NETWORKS;
	}

	/**
	 * Rows by group; every group is present, the closest to completion come first.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function by_group( array $rows ): array {
		$groups = array_fill_keys( self::GROUPS, array() );
		foreach ( $rows as $row ) {
			$groups[ self::group( $row ) ][] = $row;
		}

		usort(
			$groups[ self::GROUP_IN_PROGRESS ],
			static function ( array $a, array $b ): int {
				$left_a = $a['crosspost']['total'] - $a['crosspost']['posted'];
				$left_b = $b['crosspost']['total'] - $b['crosspost']['posted'];

				return array( $left_a, -$a['crosspost']['total'], $a['path'] ) <=> array( $left_b, -$b['crosspost']['total'], $b['path'] );
			}
		);

		return $groups;
	}

	/**
	 * Every material with meta.json: what is closest to completion first, finished last.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $groups See by_group().
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( array $groups ): array {
		return array_merge(
			$groups[ self::GROUP_IN_PROGRESS ],
			$groups[ self::GROUP_OFF_SITE ],
			$groups[ self::GROUP_NO_NETWORKS ],
			$groups[ self::GROUP_DONE ]
		);
	}

	/**
	 * Hub section: the top folder, '' for files in the root.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function section( array $row ): string {
		$parts = explode( '/', (string) $row['path'] );

		return count( $parts ) > 1 ? $parts[0] : '';
	}

	/**
	 * Network name for people. Brand names are not translated; unknown keys stay as they are.
	 *
	 * @param string $key Network key from meta.json.
	 */
	public static function network_label( string $key ): string {
		$labels = array(
			'bsky.app'        => 'Bluesky',
			'dailymotion.com' => 'Dailymotion',
			'facebook.com'    => 'Facebook',
			'giphy.com'       => 'GIPHY',
			'hashnode.com'    => 'Hashnode',
			'instagram.com'   => 'Instagram',
			'klipy.com'       => 'KLIPY',
			'linkedin.com'    => 'LinkedIn',
			'mastodon.social' => 'Mastodon',
			'medium.com'      => 'Medium',
			'pinterest.com'   => 'Pinterest',
			'tenor.com'       => 'Tenor',
			'threads.net'     => 'Threads',
			'tiktok.com'      => 'TikTok',
			'tumblr.com'      => 'Tumblr',
			'x.com'           => 'X',
			'youtube.com'     => 'YouTube',
		);

		return $labels[ $key ] ?? $key;
	}

	/**
	 * Scalar as text; hand-written meta.json may hold null or a list.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
