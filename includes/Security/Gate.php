<?php
/**
 * Server-side enforcement for agent accounts.
 *
 * @package Airlock
 */

namespace Airlock\Security;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;
use Airlock\Agents\AgentRepository;
use Airlock\Settings;
use WP_Ability;
use WP_Error;

/**
 * Decides what an agent may do. Rules are enforced here, inside WordPress,
 * so an agent cannot talk its way around them.
 */
final class Gate {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		// Since WP 7.1: layer Airlock rules on top of every ability's own permission check.
		add_filter( 'wp_ability_permission_result', array( $this, 'filter_permission' ), 20, 4 );
	}

	/**
	 * The agent the current user signs in as (any status), or null for people.
	 */
	public static function current_agent(): ?Agent {
		return AgentRepository::find_by_user( get_current_user_id() );
	}

	/**
	 * Checks that the current user is an active agent allowed to act now.
	 *
	 * @param bool $needs_propose Whether the action stages changes.
	 * @return Agent|WP_Error
	 */
	public static function check_agent( bool $needs_propose = false ) {
		$agent = self::current_agent();
		if ( ! $agent ) {
			return new WP_Error( 'airlock_not_agent', 'Airlock abilities are only available to Airlock agent accounts. Ask the site owner to create one under Airlock → Agents and connect with its credentials.' );
		}
		if ( Settings::get( 'kill_switch' ) ) {
			return new WP_Error( 'airlock_paused', 'The site owner has paused all AI agents (Airlock kill switch). Try again later.' );
		}
		if ( ! $agent->is_active() ) {
			return new WP_Error( 'airlock_agent_inactive', sprintf( 'This agent is %s by the site owner.', $agent->status ) );
		}
		if ( $needs_propose && ! $agent->can_propose() ) {
			return new WP_Error( 'airlock_read_only', 'This agent\'s policy is read-only. It cannot propose changes.' );
		}
		return $agent;
	}

	/**
	 * Permission callback for Airlock abilities.
	 *
	 * @param bool $needs_propose Whether the action stages changes.
	 * @return true|WP_Error
	 */
	public static function permission( bool $needs_propose = false ) {
		$agent = self::check_agent( $needs_propose );
		return is_wp_error( $agent ) ? $agent : true;
	}

	/**
	 * Counts one call against the per-agent, per-minute limit.
	 *
	 * @param Agent $agent Agent.
	 * @return true|WP_Error
	 */
	public static function rate_limit( Agent $agent ) {
		$limit = (int) Settings::get( 'rate_limit' );
		$key   = 'airlock_rl_' . $agent->id . '_' . gmdate( 'YmdHi' );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new WP_Error( 'airlock_rate_limited', sprintf( 'Rate limit reached (%d calls per minute). Wait a minute and try again.', $limit ) );
		}
		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Blocks abilities from other plugins that could change the site without review.
	 *
	 * Agent users only have the "read" capability, so most write abilities already fail;
	 * this makes the rule explicit and gives the agent a useful error.
	 *
	 * @param bool|WP_Error $permission Result so far.
	 * @param string        $name       Ability name.
	 * @param mixed         $input      Input.
	 * @param WP_Ability    $ability    Ability.
	 * @return bool|WP_Error
	 */
	public function filter_permission( $permission, $name, $input, $ability ) {
		$agent = self::current_agent();
		if ( ! $agent || str_starts_with( (string) $name, 'airlock/' ) ) {
			return $permission;
		}
		if ( Settings::get( 'kill_switch' ) || ! $agent->is_active() ) {
			return new WP_Error( 'airlock_paused', 'This agent is paused by the site owner.' );
		}
		if ( str_starts_with( (string) $name, 'mcp-adapter/' ) ) {
			return $permission; // Discovery and dispatch tools; the inner ability is checked separately.
		}
		$meta = $ability instanceof WP_Ability ? $ability->get_meta() : array();
		if ( ! empty( $meta['annotations']['readonly'] ) ) {
			return $permission;
		}
		return new WP_Error(
			'airlock_ability_blocked',
			sprintf( 'Airlock blocks "%s" for agent accounts because it can change the site without review. Use the airlock/* abilities to propose changes instead.', $name )
		);
	}
}
