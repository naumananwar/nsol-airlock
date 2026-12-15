<?php
/**
 * Agent storage.
 *
 * @package Airlock
 */

namespace Airlock\Agents;

defined( 'ABSPATH' ) || exit;

use Airlock\Audit\AuditLog;
use Airlock\Install\Installer;
use WP_Error;

/**
 * Creates and loads agents. Each agent owns a dedicated, low-privilege WordPress user.
 */
final class AgentRepository {

	public const USER_META   = '_airlock_agent';
	public const LOGIN_PREFIX = 'airlock-agent-';

	/**
	 * Per-request cache of agents by user id.
	 *
	 * @var array<int, Agent|null>
	 */
	private static array $by_user = array();

	/**
	 * Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'airlock_agents';
	}

	/**
	 * Creates an agent, its user and an application password.
	 *
	 * @param string               $name       Display name.
	 * @param string               $policy     Preset key.
	 * @param array<string, mixed> $settings   Policy settings.
	 * @param int                  $created_by Admin user id.
	 * @return array{agent: Agent, password: string}|WP_Error
	 */
	public static function create( string $name, string $policy, array $settings, int $created_by ) {
		global $wpdb;

		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return new WP_Error( 'airlock_agent_name', __( 'Please give the agent a name.', 'nsol-airlock' ) );
		}
		if ( ! isset( Agent::presets()[ $policy ] ) ) {
			$policy = 'review_all';
		}
		if ( ! class_exists( 'WP_Application_Passwords' ) || ! wp_is_application_passwords_available() ) {
			return new WP_Error( 'airlock_no_app_passwords', __( 'Application passwords are not available on this site, so agents cannot sign in. They need HTTPS (or a local environment) and must not be disabled by another plugin.', 'nsol-airlock' ) );
		}

		$base  = self::LOGIN_PREFIX . ( sanitize_title( $name ) ? sanitize_title( $name ) : 'agent' );
		$login = $base;
		$n     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . '-' . $n++;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 48, true, true ),
				'display_name' => $name,
				'role'         => Installer::ROLE,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return new WP_Error( 'airlock_agent_user', __( 'Could not create the agent user.', 'nsol-airlock' ) );
		}
		update_user_meta( $user_id, self::USER_META, 1 );

		$created = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'Airlock MCP' ) );
		if ( is_wp_error( $created ) ) {
			self::delete_agent_user( $user_id );
			return $created;
		}

		$wpdb->insert(
			self::table(),
			array(
				'user_id'    => $user_id,
				'name'       => $name,
				'policy'     => $policy,
				'settings'   => wp_json_encode( Agent::sanitize_settings( $settings ) ),
				'status'     => Agent::STATUS_ACTIVE,
				'created_by' => $created_by,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$agent = self::find( (int) $wpdb->insert_id );
		if ( ! $agent ) {
			self::delete_agent_user( $user_id );
			return new WP_Error( 'airlock_agent_insert', __( 'Could not save the agent.', 'nsol-airlock' ) );
		}

		AuditLog::record( 'agent.created', sprintf( 'Agent "%s" created with policy %s', $name, $policy ), 0, array( 'agent_id' => $agent->id ) );

		return array(
			'agent'    => $agent,
			'password' => (string) $created[0],
		);
	}

	/**
	 * Issues a fresh application password, revoking the old ones.
	 *
	 * @param Agent $agent Agent.
	 * @return string|WP_Error New password.
	 */
	public static function rotate_password( Agent $agent ) {
		\WP_Application_Passwords::delete_all_application_passwords( $agent->user_id );
		$created = \WP_Application_Passwords::create_new_application_password( $agent->user_id, array( 'name' => 'Airlock MCP' ) );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		AuditLog::record( 'agent.credentials_rotated', sprintf( 'Credentials rotated for agent "%s"', $agent->name ), 0, array( 'agent_id' => $agent->id ) );
		return (string) $created[0];
	}

	/**
	 * Loads an agent by id.
	 *
	 * @param int $id Agent id.
	 */
	public static function find( int $id ): ?Agent {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Loads the agent that signs in as the given user.
	 *
	 * @param int $user_id User id.
	 */
	public static function find_by_user( int $user_id ): ?Agent {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $user_id, self::$by_user ) ) {
			global $wpdb;
			$row                       = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d', $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			self::$by_user[ $user_id ] = $row ? self::hydrate( $row ) : null;
		}
		return self::$by_user[ $user_id ];
	}

	/**
	 * All agents, newest first.
	 *
	 * @return Agent[]
	 */
	public static function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * Changes an agent's status. Revoking also deletes its application passwords and role.
	 *
	 * @param Agent  $agent  Agent.
	 * @param string $status New status.
	 */
	public static function set_status( Agent $agent, string $status ): void {
		global $wpdb;
		if ( ! in_array( $status, array( Agent::STATUS_ACTIVE, Agent::STATUS_PAUSED, Agent::STATUS_REVOKED ), true ) ) {
			return;
		}
		if ( Agent::STATUS_REVOKED === $agent->status ) {
			return; // Revocation is final.
		}
		$wpdb->update( self::table(), array( 'status' => $status ), array( 'id' => $agent->id ) );
		if ( Agent::STATUS_REVOKED === $status ) {
			\WP_Application_Passwords::delete_all_application_passwords( $agent->user_id );
			$user = get_userdata( $agent->user_id );
			if ( $user ) {
				$user->set_role( '' );
			}
		}
		unset( self::$by_user[ $agent->user_id ] );
		AuditLog::record( 'agent.' . $status, sprintf( 'Agent "%s" is now %s', $agent->name, $status ), 0, array( 'agent_id' => $agent->id ) );
	}

	/**
	 * Updates an agent's policy.
	 *
	 * @param Agent                $agent    Agent.
	 * @param string               $policy   Preset key.
	 * @param array<string, mixed> $settings Raw settings.
	 */
	public static function update_policy( Agent $agent, string $policy, array $settings ): void {
		global $wpdb;
		if ( ! isset( Agent::presets()[ $policy ] ) ) {
			return;
		}
		$clean = Agent::sanitize_settings( $settings );
		$wpdb->update(
			self::table(),
			array(
				'policy'   => $policy,
				'settings' => wp_json_encode( $clean ),
			),
			array( 'id' => $agent->id )
		);
		unset( self::$by_user[ $agent->user_id ] );
		AuditLog::record( 'agent.policy_changed', sprintf( 'Policy for agent "%s" changed to %s', $agent->name, $policy ), 0, array( 'agent_id' => $agent->id, 'settings' => $clean ) );
	}

	/**
	 * Records that the agent was active (at most once a minute).
	 *
	 * @param Agent $agent Agent.
	 */
	public static function touch( Agent $agent ): void {
		global $wpdb;
		$now = time();
		if ( $agent->last_seen_at && ( $now - strtotime( $agent->last_seen_at . ' UTC' ) ) < MINUTE_IN_SECONDS ) {
			return;
		}
		$wpdb->update( self::table(), array( 'last_seen_at' => gmdate( 'Y-m-d H:i:s', $now ) ), array( 'id' => $agent->id ) );
	}

	/**
	 * Deletes an agent user only after verifying Airlock created it.
	 *
	 * @param int $user_id User id.
	 */
	public static function delete_agent_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || ! str_starts_with( $user->user_login, self::LOGIN_PREFIX ) || ! get_user_meta( $user_id, self::USER_META, true ) ) {
			return false;
		}
		require_once ABSPATH . 'wp-admin/includes/user.php';
		return wp_delete_user( $user_id );
	}

	/**
	 * Builds an Agent from a row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function hydrate( array $row ): Agent {
		$settings = json_decode( (string) $row['settings'], true );
		return new Agent(
			(int) $row['id'],
			(int) $row['user_id'],
			(string) $row['name'],
			(string) $row['policy'],
			array_merge( Agent::default_settings(), is_array( $settings ) ? $settings : array() ),
			(string) $row['status'],
			$row['last_seen_at'] ? (string) $row['last_seen_at'] : null,
			(string) $row['created_at']
		);
	}
}
