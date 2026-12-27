<?php
/**
 * Admin menu and asset loading.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive\Admin;

use ForWP\Drive\Blocks\Wrap_Capability_Registry;
use ForWP\Drive\Database\Import_History_Repository;
use ForWP\Drive\Multilingual\Language_Provider_Registry;
use ForWP\Drive\Package\Package_Index;
use ForWP\Drive\Package\Package_Overview;
use ForWP\Drive\Parse\Template_Config;
use ForWP\Drive\Patterns\Pattern_Library;
use ForWP\Drive\Source_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Registers 4WP Drive admin screens.
 */
final class Admin_Menu {

	private const MENU_SLUG = 'forwp-drive-inbox';

	/**
	 * @var self|null
	 */
	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {}

	/**
	 * @return void
	 */
	public function boot(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * @return void
	 */
	public function register_menu(): void {
		$count      = $this->incoming_count();
		$menu_title = __( '4WP Drive', '4wp-drive' );
		if ( $count > 0 ) {
			$menu_title .= ' ' . $this->incoming_badge_html( $count );
		}

		add_menu_page(
			__( '4WP Drive', '4wp-drive' ),
			$menu_title,
			'edit_posts',
			self::MENU_SLUG,
			array( $this, 'render_inbox' ),
			'dashicons-cloud-upload',
			58
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Incoming', '4wp-drive' ),
			__( 'Incoming', '4wp-drive' ),
			'edit_posts',
			self::MENU_SLUG,
			array( $this, 'render_inbox' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Analytics', '4wp-drive' ),
			__( 'Analytics', '4wp-drive' ),
			'edit_posts',
			'forwp-drive-analytics',
			array( $this, 'render_analytics' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Patterns', '4wp-drive' ),
			__( 'Patterns', '4wp-drive' ),
			'manage_options',
			'forwp-drive-patterns',
			array( $this, 'render_patterns' )
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', '4wp-drive' ),
			__( 'Settings', '4wp-drive' ),
			'manage_options',
			'forwp-drive-settings',
			array( $this, 'render_settings' )
		);

		add_submenu_page(
			null,
			__( 'Google OAuth', '4wp-drive' ),
			__( 'Google OAuth', '4wp-drive' ),
			'manage_options',
			'forwp-drive-oauth',
			'__return_null'
		);
	}

	/**
	 * @param string $hook_suffix Current screen hook.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'forwp-drive' ) ) {
			return;
		}

		$is_settings  = false !== strpos( $hook_suffix, 'forwp-drive-settings' );
		$is_patterns  = false !== strpos( $hook_suffix, 'forwp-drive-patterns' );
		$is_analytics = false !== strpos( $hook_suffix, 'forwp-drive-analytics' );

		$style_deps = array();
		if ( $is_settings || $is_patterns || $is_analytics ) {
			wp_enqueue_style( 'wp-components' );
			$style_deps[] = 'wp-components';
		}

		$admin_css_ver     = FORWP_DRIVE_VERSION;
		$settings_css_ver  = FORWP_DRIVE_VERSION;
		$admin_js_ver      = FORWP_DRIVE_VERSION;
		$admin_css_path    = FORWP_DRIVE_PATH . 'assets/admin.css';
		$settings_css_path = FORWP_DRIVE_PATH . 'assets/admin-settings.css';
		$admin_js_path     = FORWP_DRIVE_PATH . 'assets/admin.js';
		if ( is_readable( $admin_css_path ) ) {
			$admin_css_ver = (string) filemtime( $admin_css_path );
		}
		if ( is_readable( $settings_css_path ) ) {
			$settings_css_ver = (string) filemtime( $settings_css_path );
		}
		if ( is_readable( $admin_js_path ) ) {
			$admin_js_ver = (string) filemtime( $admin_js_path );
		}

		wp_enqueue_style(
			'forwp-drive-admin',
			FORWP_DRIVE_URL . 'assets/admin.css',
			array(),
			$admin_css_ver
		);

		if ( $is_settings || $is_patterns || $is_analytics ) {
			wp_enqueue_style(
				'forwp-drive-admin-settings',
				FORWP_DRIVE_URL . 'assets/admin-settings.css',
				array_merge( array( 'forwp-drive-admin' ), $style_deps ),
				$settings_css_ver
			);
		}

		Preview_Styles::enqueue_for_screen( $hook_suffix );

		wp_enqueue_script(
			'forwp-drive-admin',
			FORWP_DRIVE_URL . 'assets/admin.js',
			array(),
			$admin_js_ver,
			true
		);

		if ( $is_analytics ) {
			wp_enqueue_script( 'forwp-drive-materials', FORWP_DRIVE_URL . 'assets/materials.js', array( 'forwp-drive-admin' ), FORWP_DRIVE_VERSION, true );
		}

		$rest_path = wp_parse_url( rest_url( 'forwp-drive/v1/' ), PHP_URL_PATH );
		if ( ! is_string( $rest_path ) || '' === $rest_path ) {
			$rest_path = '/wp-json/forwp-drive/v1/';
		}

		wp_localize_script(
			'forwp-drive-admin',
			'forwpDriveAdmin',
			array(
				'restUrl'  => rest_url( 'forwp-drive/v1/' ),
				'restPath' => trailingslashit( $rest_path ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'iconUrl'      => FORWP_DRIVE_URL . 'assets/images/icon.png',
				'multilingual' => Language_Provider_Registry::get_rest_payload(),
				'sources'      => Source_Registry::get_admin_status_rows(),
				'activeSource' => 'google_drive',
				'importPostType' => ( new Template_Config() )->get_import_post_type(),
				'postTypes'      => Template_Config::get_importable_post_types(),
				'wraps'          => array_values(
					array_filter(
						Wrap_Capability_Registry::all(),
						static function ( array $cap ): bool {
							return in_array(
								(string) ( $cap['wrap'] ?? '' ),
								array( Wrap_Capability_Registry::WRAP_SECTION, Wrap_Capability_Registry::WRAP_FAQ_QA ),
								true
							);
						}
					)
				),
				'patternHighlights' => Pattern_Library::preview_highlights(),
				'strings'      => array(
					'importConfirm'           => __( 'Import this document as a draft?', '4wp-drive' ),
					'updateConfirm'           => __( 'Update the selected post with this document content?', '4wp-drive' ),
					'updateTargetRequired'    => __( 'Select an existing post to update.', '4wp-drive' ),
					'searchTargetPlaceholder' => __( 'Search by title, slug, or ID…', '4wp-drive' ),
					'languageRequired'        => __( 'Select a content language for this import.', '4wp-drive' ),
					'selectLanguageFirst'     => __( 'Select a language to list matching posts.', '4wp-drive' ),
					'selectLanguagePlaceholder' => __( 'Select language…', '4wp-drive' ),
					'rejectConfirm'           => __( 'Reject this document?', '4wp-drive' ),
					'dialogConfirm'           => __( 'Confirm', '4wp-drive' ),
					'dialogCancel'            => __( 'Cancel', '4wp-drive' ),
					'dialogImportTitle'       => __( 'Import document', '4wp-drive' ),
					'dialogUpdateTitle'       => __( 'Update post', '4wp-drive' ),
					'dialogRejectTitle'       => __( 'Reject document', '4wp-drive' ),
					'dialogDisconnectTitle'   => __( 'Disconnect Drive', '4wp-drive' ),
					'dialogClearCredsTitle'   => __( 'Clear credentials', '4wp-drive' ),
					'destCoreImage'           => __( 'core/image', '4wp-drive' ),
					'destFeaturedImage'       => __( 'Featured image', '4wp-drive' ),
					'destArticle'             => __( 'Article', '4wp-drive' ),
					'featuredImageSuggested'  => __( 'Suggested', '4wp-drive' ),
					'removeImageMarker'       => __( 'Remove', '4wp-drive' ),
					'imageAlignLeft'          => __( 'Left', '4wp-drive' ),
					'imageAlignCenter'        => __( 'Center', '4wp-drive' ),
					'imageAlignRight'         => __( 'Right', '4wp-drive' ),
					'wrapPinLabel'            => __( 'Wrap section', '4wp-drive' ),
					'wrapPinHint'             => __( 'Select a wrap, then click the heading or any paragraph in that section. × removes the wrap.', '4wp-drive' ),
					'unwrapSection'           => __( 'Remove wrap', '4wp-drive' ),
					'previewAndImport'        => __( 'Preview & import', '4wp-drive' ),
					'importAsDraft'           => __( 'Import as draft', '4wp-drive' ),
					'queueImport'             => __( 'Import', '4wp-drive' ),
					'updateExistingPost'      => __( 'Update existing post', '4wp-drive' ),
					'viewSelectedPost'        => __( 'View selected post', '4wp-drive' ),
					'editSelectedPost'        => __( 'Edit in admin', '4wp-drive' ),
					'targetPostId'            => __( 'ID %d', '4wp-drive' ),
					'nestedPackageSyncHint'   => __( 'Loading this package into the import queue…', '4wp-drive' ),
					'nestedPackageEmpty'      => __( 'No importable files left in that package folder.', '4wp-drive' ),
					'nestedPackageFailed'     => __( 'Could not load that package. Try Sync, then open the file again.', '4wp-drive' ),
					'syncRunning'             => __( 'Syncing…', '4wp-drive' ),
					'importRunning'           => __( 'Importing…', '4wp-drive' ),
					'disconnectConfirm'       => __( 'Disconnect Google Drive from this site?', '4wp-drive' ),
					'disconnectGitHubConfirm' => __( 'Disconnect GitHub from this site? The saved personal access token will be removed.', '4wp-drive' ),
					'dialogDisconnectGitHubTitle' => __( 'Disconnect GitHub', '4wp-drive' ),
					'disconnectRunning'       => __( 'Disconnecting…', '4wp-drive' ),
					'clearCredentialsConfirm' => __( 'Clear saved Client ID and Client Secret? This also disconnects your Drive account.', '4wp-drive' ),
					'clearCredentialsRunning' => __( 'Clearing…', '4wp-drive' ),
					'reconnectDrive'          => __( 'Reconnect Google Drive', '4wp-drive' ),
					'openInDrive'             => __( 'Open in Drive', '4wp-drive' ),
					'openFileOutside'         => __( 'Open outside', '4wp-drive' ),
					'editInGoogleDocs'        => __( 'Edit in Google Docs', '4wp-drive' ),
					'reject'                  => __( 'Reject', '4wp-drive' ),
					'openFolder'              => __( 'Open folder', '4wp-drive' ),
					'openOnGitHub'            => __( 'Open on GitHub', '4wp-drive' ),
					'packageFolder'           => __( 'Folder', '4wp-drive' ),
					'packageDocOne'           => __( '1 doc', '4wp-drive' ),
					'packageDocsMany'         => __( '%d docs', '4wp-drive' ),
					'packageImageOne'         => __( '1 image', '4wp-drive' ),
					'packageImagesMany'       => __( '%d images', '4wp-drive' ),
					'packageMore'             => __( '+%d more', '4wp-drive' ),
					'openSettings'            => __( 'Open Settings', '4wp-drive' ),
					'sourceNotConfiguredTitle' => __( 'This source is not configured.', '4wp-drive' ),
					'sourceNotConfiguredBody'  => __( 'Connect it in Settings before files appear in Incoming.', '4wp-drive' ),
					'connectionProblemTitle'  => __( 'Google Drive connection problem', '4wp-drive' ),
					'inboxStaleNote'          => __( 'The inbox below may be outdated until Drive access is restored and you sync again.', '4wp-drive' ),
					'sourceSoon'              => __( 'This connector is on the roadmap. Use Google Drive or GitHub Markdown, or check Settings → Storage sources.', '4wp-drive' ),
					'syncLabel'               => __( 'Sync', '4wp-drive' ),
					'syncFromDrive'           => __( 'Sync from source', '4wp-drive' ),
					'menuPlugin'              => __( '4WP Drive', '4wp-drive' ),
					'menuIncoming'            => __( 'Incoming', '4wp-drive' ),
				),
			)
		);
	}

	/**
	 * @return void
	 */
	public function render_inbox(): void {
		require FORWP_DRIVE_PATH . 'views/inbox-page.php';
	}

	/**
	 * @return void
	 */
	public function render_analytics(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$view    = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$state   = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		$page    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'log' !== $view ) {
			$state           = in_array( $state, Package_Overview::GROUPS, true ) ? $state : Package_Overview::GROUP_ALL;
			$overview        = ( new Package_Index() )->rows();
			$groups          = Package_Overview::by_group( $overview['rows'] );
			$materials_error = $overview['error'];
			$last_sync       = (string) ( Settings::instance()->get_last_sync()['timestamp'] ?? '' );
			$can_sync        = current_user_can( 'manage_options' );

			require FORWP_DRIVE_PATH . 'views/materials-page.php';
			return;
		}

		$repo = new Import_History_Repository();
		$repo->backfill_from_documents();
		$per     = 40;
		$total   = $repo->count();
		$pages   = max( 1, (int) ceil( $total / $per ) );
		$page    = min( $page, $pages );
		$offset  = ( $page - 1 ) * $per;
		$history = $repo->list( $per, $offset );

		require FORWP_DRIVE_PATH . 'views/analytics-page.php';
	}

	/**
	 * @return void
	 */
	public function render_patterns(): void {
		require FORWP_DRIVE_PATH . 'views/patterns-page.php';
	}

	/**
	 * @return void
	 */
	public function render_settings(): void {
		require FORWP_DRIVE_PATH . 'views/settings-page.php';
	}

	/**
	 * Ready-to-import documents from sources that are connected now.
	 */
	private function incoming_count(): int {
		return Source_Registry::connected_incoming_count();
	}

	/**
	 * Plugins-style count pill (dark circle on current/hover in the Modern scheme).
	 */
	private function incoming_badge_html( int $count ): string {
		return sprintf(
			'<span class="update-plugins count-%1$d"><span class="plugin-count">%2$s</span></span>',
			$count,
			esc_html( number_format_i18n( $count ) )
		);
	}
}
