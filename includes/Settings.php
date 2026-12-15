<?php
/**
 * Site-wide settings.
 *
 * @package Airlock
 */

namespace Airlock;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the single autoloaded settings option.
 */
final class Settings {

	public const OPTION = 'airlock_settings';

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'kill_switch'       => false,
			'notify_email'      => (string) get_option( 'admin_email' ),
			'retention_days'    => 90,
			'rate_limit'        => 60,
			'open_expiry_days'  => 7,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Sanitizes and saves settings.
	 *
	 * @param array<string, mixed> $input Raw values.
	 */
	public static function save( array $input ): void {
		$current = self::all();
		$clean   = array(
			'kill_switch'      => ! empty( $input['kill_switch'] ),
			'notify_email'     => sanitize_email( (string) ( $input['notify_email'] ?? $current['notify_email'] ) ),
			'retention_days'   => max( 7, min( 3650, (int) ( $input['retention_days'] ?? $current['retention_days'] ) ) ),
			'rate_limit'       => max( 5, min( 1000, (int) ( $input['rate_limit'] ?? $current['rate_limit'] ) ) ),
			'open_expiry_days' => max( 1, min( 90, (int) ( $input['open_expiry_days'] ?? $current['open_expiry_days'] ) ) ),
		);
		update_option( self::OPTION, $clean, true );
	}

	/**
	 * Turns the global kill switch on or off.
	 *
	 * @param bool $on New state.
	 */
	public static function set_kill_switch( bool $on ): void {
		$all                = self::all();
		$all['kill_switch'] = $on;
		update_option( self::OPTION, $all, true );
	}
}
