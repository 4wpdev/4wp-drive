<?php
/**
 * REST: re-import a post from its hub package.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Rest;

use ForWP\Drive\Import\Reimporter;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * POST forwp-drive/v1/posts/{id}/reimport
 */
final class Rest_Reimport {

	/**
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'forwp-drive/v1',
			'/posts/(?P<id>\d+)/reimport',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'reimport' ),
				'permission_callback' => array( self::class, 'can_reimport' ),
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 */
	public static function can_reimport( WP_REST_Request $request ): bool {
		return current_user_can( 'edit_post', (int) $request['id'] ) && current_user_can( 'upload_files' );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reimport( WP_REST_Request $request ) {
		// Images and videos take a while; a closed tab must not leave a half-finished import.
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- One long import, user-triggered.
		}

		return ( new Reimporter() )->run( (int) $request['id'] );
	}
}
