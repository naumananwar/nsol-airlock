<?php
/**
 * Database schema, role and lifecycle.
 *
 * @package Airlock
 */

namespace Airlock\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Creates tables, the agent role and scheduled events.
 */
final class Installer {

	public const DB_VERSION        = 1;
	public const DB_VERSION_OPTION = 'airlock_db_version';
	public const SECRET_OPTION     = 'airlock_secret';
	public const ROLE              = 'airlock_agent';
	public const CRON_HOOK         = 'airlock_daily';

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		self::install();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Deactivation hook.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Runs the installer when the stored schema version is behind.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates tables, the role and the signing secret.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix . 'airlock_';

		dbDelta(
			"CREATE TABLE {$p}agents (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id BIGINT UNSIGNED NOT NULL,
				name VARCHAR(100) NOT NULL,
				policy VARCHAR(32) NOT NULL DEFAULT 'review_all',
				settings LONGTEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				last_seen_at DATETIME NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_id (user_id)
			) $charset;
			CREATE TABLE {$p}changesets (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				agent_id BIGINT UNSIGNED NOT NULL,
				title VARCHAR(200) NOT NULL DEFAULT '',
				summary TEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'open',
				risk TINYINT UNSIGNED NOT NULL DEFAULT 0,
				item_count INT UNSIGNED NOT NULL DEFAULT 0,
				review_note TEXT NULL,
				created_at DATETIME NOT NULL,
				submitted_at DATETIME NULL,
				decided_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				decided_at DATETIME NULL,
				applied_at DATETIME NULL,
				rolled_back_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY status_created (status, created_at),
				KEY agent_id (agent_id)
			) $charset;
			CREATE TABLE {$p}items (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				changeset_id BIGINT UNSIGNED NOT NULL,
				target_type VARCHAR(32) NOT NULL DEFAULT 'post',
				target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				operation VARCHAR(16) NOT NULL DEFAULT 'update',
				field VARCHAR(64) NOT NULL DEFAULT '',
				before_value LONGTEXT NULL,
				after_value LONGTEXT NULL,
				reason TEXT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				error TEXT NULL,
				applied_at DATETIME NULL,
				PRIMARY KEY  (id),
				KEY changeset_id (changeset_id),
				KEY target (target_type, target_id)
			) $charset;
			CREATE TABLE {$p}audit (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NOT NULL,
				actor_type VARCHAR(16) NOT NULL DEFAULT 'system',
				actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				event VARCHAR(64) NOT NULL,
				changeset_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				message TEXT NULL,
				context LONGTEXT NULL,
				prev_hash CHAR(64) NOT NULL DEFAULT '',
				hash CHAR(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY changeset_id (changeset_id)
			) $charset;"
		);

		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, __( 'Airlock Agent', 'nsol-airlock' ), array( 'read' => true ) );
		}

		if ( ! get_option( self::SECRET_OPTION ) ) {
			add_option( self::SECRET_OPTION, wp_generate_password( 64, true, true ), '', false );
		}

		if ( false === get_option( \Airlock\Settings::OPTION ) ) {
			add_option( \Airlock\Settings::OPTION, \Airlock\Settings::defaults(), '', true );
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}
}
