<?php
/**
 * Dedicated Airlock MCP server.
 *
 * @package Airlock
 */

namespace Airlock\Mcp;

defined( 'ABSPATH' ) || exit;

use Airlock\Security\Gate;

/**
 * Registers /wp-json/airlock/mcp with the WordPress MCP Adapter, exposing the
 * airlock/* abilities as direct tools (no discover/execute indirection).
 */
final class ServerRegistrar {

	public const SERVER_ID = 'airlock';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'mcp_adapter_init', array( $this, 'register_server' ) );
	}

	/**
	 * Endpoint URL.
	 */
	public static function endpoint(): string {
		return rest_url( 'airlock/mcp' );
	}

	/**
	 * Whether the adapter is available.
	 */
	public static function available(): bool {
		return class_exists( '\WP\MCP\Core\McpAdapter' ) && class_exists( '\WP\MCP\Transport\HttpTransport' );
	}

	/**
	 * Creates the server.
	 *
	 * @param object $adapter McpAdapter instance.
	 */
	public function register_server( $adapter ): void {
		if ( ! self::available() || ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}
		$tools = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), 'airlock/' ) ) {
				$tools[] = $ability->get_name();
			}
		}
		$error_handler = class_exists( '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' ) ? '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler' : null;

		$adapter->create_server(
			self::SERVER_ID,
			'airlock',
			'mcp',
			'Airlock',
			'Read this WordPress site and propose changes. Every change is staged for human review and can be rolled back; nothing goes live until approved. Start with airlock-get-capabilities.',
			AIRLOCK_VERSION,
			array( '\WP\MCP\Transport\HttpTransport' ),
			$error_handler,
			null,
			$tools,
			array(),
			array(),
			// Only Airlock agent accounts may open a session on this server.
			static fn() => null !== Gate::current_agent()
		);
	}
}
