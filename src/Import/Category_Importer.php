<?php
/**
 * Category landing from the hub: <Section>/category.md → category term fields.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Import;

use ForWP\Drive\Parse\Template_Separator;
use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Header lines ("Label: value") go to the term, its SEO fields and term meta; the "## FAQ" section
 * of the body goes to the FAQ field. A line that is not in the file leaves the site value as is.
 */
final class Category_Importer {

	public const FILE_NAME = 'category.md';

	/**
	 * Header label (lowercase) => term meta key. The theme shows and edits the same keys.
	 */
	private const META = array(
		'page'         => 'forwp_category_page',
		'course'       => 'forwp_category_course',
		'video series' => 'forwp_category_series',
		'start here'   => 'forwp_category_start',
	);

	private const META_FAQ = 'forwp_category_faq';

	/**
	 * Header label (lowercase) => Yoast term field.
	 */
	private const YOAST = array(
		'seo title (yoast)'       => 'wpseo_title',
		'seo description (yoast)' => 'wpseo_desc',
		'focus keyphrase'         => 'wpseo_focuskw',
	);

	/**
	 * Category files are not articles: the Incoming scan skips them.
	 */
	public static function is_category_file( string $name ): bool {
		return self::FILE_NAME === strtolower( $name );
	}

	/**
	 * @param string $markdown File contents.
	 * @return array{header: array<string, string>, faq: string}
	 */
	public static function parse( string $markdown ): array {
		$markdown = str_replace( array( "\r\n", "\r" ), "\n", (string) preg_replace( '/^\xEF\xBB\xBF/', '', $markdown ) );
		$parts    = preg_split( Template_Separator::multiline_split_pattern(), $markdown, 2 );
		$parts    = is_array( $parts ) ? $parts : array( $markdown );

		$header = array();
		foreach ( explode( "\n", (string) $parts[0] ) as $line ) {
			if ( preg_match( '/^([^:]+):\s*(.*)$/u', trim( $line ), $m ) ) {
				$header[ strtolower( trim( $m[1] ) ) ] = trim( $m[2] );
			}
		}

		$faq = '';
		if ( preg_match( '/^##\s+FAQ\s*$(.*?)(?=^##\s|\z)/msiu', (string) ( $parts[1] ?? '' ), $m ) ) {
			$faq = trim( $m[1] );
		}

		return array(
			'header' => $header,
			'faq'    => $faq,
		);
	}

	/**
	 * Create or update the category.
	 *
	 * @param string $markdown File contents.
	 * @return int|WP_Error Term id.
	 */
	public static function import( string $markdown ) {
		$doc    = self::parse( $markdown );
		$header = $doc['header'];
		$slug   = sanitize_title( $header['slug'] ?? '' );
		if ( '' === $slug || 'category' !== strtolower( $header['type'] ?? '' ) ) {
			return new WP_Error( 'forwp_drive_category_header', __( 'The file needs "Type: category" and "Slug: …" in its header.', '4wp-drive' ) );
		}

		$name = sanitize_text_field( $header['title'] ?? '' );
		$term = get_term_by( 'slug', $slug, 'category' );
		if ( ! $term instanceof WP_Term ) {
			$created = wp_insert_term( '' !== $name ? $name : $slug, 'category', array( 'slug' => $slug ) );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$term = get_term( (int) $created['term_id'], 'category' );
		}
		$term_id = (int) $term->term_id;

		foreach ( self::META as $label => $meta_key ) {
			if ( isset( $header[ $label ] ) ) {
				self::save_meta( $term_id, $meta_key, sanitize_text_field( $header[ $label ] ) );
			}
		}
		if ( '' !== $doc['faq'] ) {
			self::save_meta( $term_id, self::META_FAQ, sanitize_textarea_field( $doc['faq'] ) );
		}

		$seo = array();
		foreach ( self::YOAST as $label => $field ) {
			if ( '' !== ( $header[ $label ] ?? '' ) ) {
				$seo[ $field ] = sanitize_text_field( $header[ $label ] );
			}
		}
		if ( $seo && class_exists( '\WPSEO_Taxonomy_Meta' ) ) {
			\WPSEO_Taxonomy_Meta::set_values( $term_id, 'category', $seo );
		}

		// Last: saving the term makes Yoast rebuild its data with the fields above.
		$fields = array();
		if ( '' !== $name ) {
			$fields['name'] = $name;
		}
		if ( '' !== ( $header['description'] ?? '' ) ) {
			$fields['description'] = sanitize_textarea_field( $header['description'] );
		}
		$saved = wp_update_term( $term_id, 'category', $fields );

		return is_wp_error( $saved ) ? $saved : $term_id;
	}

	private static function save_meta( int $term_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_term_meta( $term_id, $key );
			return;
		}
		update_term_meta( $term_id, $key, wp_slash( $value ) );
	}
}
