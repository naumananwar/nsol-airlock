<?php
/**
 * Plugin Name:       NSOL Airlock – Safe AI Agents
 * Description:       Lets AI agents (Claude, ChatGPT, Cursor, Angie and other MCP clients) work on your site safely: every agent edit is staged in a changeset you can preview, approve, reject and roll back.
 * Version:           0.6.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            NSOL
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nsol-airlock
 *
 * @package Airlock
 */

defined( 'ABSPATH' ) || exit;

define( 'AIRLOCK_VERSION', '0.6.0' );
// Product page of the Pro add-on, shown in one informational line on the Agents screen ('' hides the link).
define( 'AIRLOCK_PRO_URL', 'https://nsolplugins.zentaidigital.com/airlock/pricing/' );
define( 'AIRLOCK_FILE', __FILE__ );
define( 'AIRLOCK_DIR', plugin_dir_path( __FILE__ ) );
define( 'AIRLOCK_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'Airlock\\' ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class_name, strlen( 'Airlock\\' ) ) );
		$file     = AIRLOCK_DIR . 'includes/' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( \Airlock\Install\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Airlock\Install\Installer::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \Airlock\Plugin::class, 'boot' ) );
