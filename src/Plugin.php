<?php
/**
 * Plugin bootstrap.
 *
 * @package ForWP\Drive
 */

namespace ForWP\Drive;

use ForWP\Drive\Abilities\Drive_Abilities;
use ForWP\Drive\Admin\Admin_Menu;
use ForWP\Drive\Admin\Reimport_Panel;
use ForWP\Drive\Admin\Setup_Dashboard_Widget;
use ForWP\Drive\Auth\Google_OAuth;
use ForWP\Drive\Database\Schema;
use ForWP\Drive\Patterns\Pattern_Post_Type;
use ForWP\Drive\Rest\Rest_Documents;
use ForWP\Drive\Rest\Rest_Oauth;
use ForWP\Drive\Rest\Rest_Patterns;
use ForWP\Drive\Rest\Rest_Reimport;
use ForWP\Drive\Rest\Rest_Settings;
use ForWP\Drive\Notifications\Admin_Notifier;
use ForWP\Drive\Package\Package_Store;
use ForWP\Drive\Sync\Sync_Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin singleton.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Get singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Boot hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		Schema::maybe_upgrade();
		Admin_Menu::instance()->boot();
		Setup_Dashboard_Widget::boot();
		Reimport_Panel::boot();
		Admin_Notifier::boot();
		Google_OAuth::instance()->boot();
		Sync_Scheduler::boot();
		Pattern_Post_Type::boot();
		Package_Store::boot();
		Rest_Settings::register();
		Rest_Patterns::register();
		Rest_Documents::register();
		Rest_Reimport::register();
		Rest_Oauth::register();
		Drive_Abilities::boot();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'forwp-drive sync', array( 'ForWP\\Drive\\Cli\\Sync_Command', 'sync' ) );
			\WP_CLI::add_command( 'forwp-drive list', array( 'ForWP\\Drive\\Cli\\Import_Command', 'list_documents' ) );
			\WP_CLI::add_command( 'forwp-drive import', array( 'ForWP\\Drive\\Cli\\Import_Command', 'import' ) );
			\WP_CLI::add_command( 'forwp-drive category', array( 'ForWP\\Drive\\Cli\\Category_Command', 'import' ) );
		}
	}
}
