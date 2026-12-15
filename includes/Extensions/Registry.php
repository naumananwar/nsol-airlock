<?php
/**
 * Registered change-type handlers.
 *
 * @package Airlock
 */

namespace Airlock\Extensions;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;

/**
 * Extensions register handlers on the "airlock_register" action:
 *
 *     add_action( 'airlock_register', function ( \Airlock\Extensions\Registry $registry ) {
 *         $registry->add( new My_Handler() );
 *     } );
 */
final class Registry {

	/**
	 * API version extensions can check with Registry::API.
	 * 2: separate review and manage capabilities (airlock_manage_capability).
	 */
	public const API = 2;

	/**
	 * Handlers by type.
	 *
	 * @var array<string, Handler>
	 */
	private static array $handlers = array();

	/**
	 * Whether the registration action ran.
	 *
	 * @var bool
	 */
	private static bool $loaded = false;

	/**
	 * Fires the registration action once.
	 */
	public static function load(): void {
		if ( self::$loaded ) {
			return;
		}
		self::$loaded = true;
		/**
		 * Lets extensions add change types.
		 *
		 * @param Registry $registry Registry.
		 */
		do_action( 'airlock_register', new self() );
	}

	/**
	 * Adds a handler.
	 *
	 * @param Handler $handler Handler.
	 */
	public function add( Handler $handler ): void {
		$type = sanitize_key( $handler->type() );
		if ( '' === $type || 'post' === $type ) {
			_doing_it_wrong( __METHOD__, esc_html( 'Airlock handlers need a unique type other than "post".' ), '0.5.0' );
			return;
		}
		self::$handlers[ $type ] = $handler;
	}

	/**
	 * Handler for a type.
	 *
	 * @param string $type Type.
	 */
	public static function get( string $type ): ?Handler {
		self::load();
		return self::$handlers[ $type ] ?? null;
	}

	/**
	 * All handlers.
	 *
	 * @param bool $only_available Skip handlers whose dependency is missing.
	 * @return array<string, Handler>
	 */
	public static function all( bool $only_available = false ): array {
		self::load();
		return $only_available ? array_filter( self::$handlers, static fn( Handler $h ) => $h->available() ) : self::$handlers;
	}

	/**
	 * Policy options from all handlers.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function policy_fields(): array {
		$fields = array();
		foreach ( self::all( true ) as $handler ) {
			foreach ( $handler->policy_fields() as $key => $def ) {
				$key = sanitize_key( (string) $key );
				if ( '' !== $key && ! in_array( $key, array( 'post_types', 'allow_create', 'allow_publish', 'max_items' ), true ) ) {
					$fields[ $key ] = $def;
				}
			}
		}
		return $fields;
	}

	/**
	 * Cleans one extension policy value.
	 *
	 * @param array<string, mixed> $def   Field definition.
	 * @param mixed                $value Raw value.
	 * @return mixed
	 */
	public static function sanitize_policy_value( array $def, $value ) {
		switch ( $def['type'] ?? 'checkbox' ) {
			case 'select':
				$options = array_map( 'strval', array_keys( (array) ( $def['options'] ?? array() ) ) );
				return in_array( (string) $value, $options, true ) ? (string) $value : (string) ( $def['default'] ?? ( $options[0] ?? '' ) );
			case 'number':
				$num = is_numeric( $value ) ? (int) $value : (int) ( $def['default'] ?? 0 );
				return max( (int) ( $def['min'] ?? PHP_INT_MIN ), min( (int) ( $def['max'] ?? PHP_INT_MAX ), $num ) );
			default:
				return ! empty( $value );
		}
	}

	/**
	 * Access summaries for the agents table.
	 *
	 * @param Agent $agent Agent.
	 * @return string[]
	 */
	public static function access_summaries( Agent $agent ): array {
		$out = array();
		foreach ( self::all( true ) as $handler ) {
			$text = $handler->access_summary( $agent );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return $out;
	}
}
