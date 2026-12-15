<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * @package Airlock
 */

namespace Airlock;

defined( 'ABSPATH' ) || exit;

use Airlock\Abilities\Registrar;
use Airlock\Admin\Admin;
use Airlock\Install\Installer;
use Airlock\Preview\Preview;
use Airlock\Security\Gate;

/**
 * Wires every module to WordPress hooks.
 */
final class Plugin {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Boots the plugin on plugins_loaded.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! function_exists( 'wp_register_ability' ) ) {
			add_action( 'admin_notices', array( self::class, 'missing_abilities_notice' ) );
			return;
		}

		Installer::maybe_upgrade();

		( new Registrar() )->register_hooks();
		( new Gate() )->register_hooks();
		( new Preview() )->register_hooks();
		( new Mcp\ServerRegistrar() )->register_hooks();

		if ( is_admin() ) {
			( new Admin() )->register_hooks();
		}

		add_action( Installer::CRON_HOOK, array( Maintenance::class, 'run_daily' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'airlock', Cli\Command::class );
		}
	}

	/**
	 * Shown when WordPress is too old to provide the Abilities API.
	 */
	public static function missing_abilities_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Airlock needs the WordPress Abilities API (WordPress 6.9 or newer). Please update WordPress.', 'nsol-airlock' ) . '</p></div>';
	}
}
