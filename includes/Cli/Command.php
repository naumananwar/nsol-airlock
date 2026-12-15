<?php
/**
 * WP-CLI commands.
 *
 * @package Airlock
 */

namespace Airlock\Cli;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;
use Airlock\Agents\AgentRepository;
use Airlock\Audit\AuditLog;
use Airlock\Changesets\ChangesetRepository;
use Airlock\Changesets\ChangesetService;
use Airlock\Settings;
use WP_CLI;
use WP_CLI\Utils;

/**
 * Review and manage AI agent changes from the command line.
 */
final class Command {

	/**
	 * Lists changesets.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by status (open, submitted, applied, partially_applied, rejected, rolled_back, discarded, expired).
	 *
	 * [--format=<format>]
	 * : table, json, csv. Default table.
	 *
	 * @subcommand list
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function list_( array $args, array $assoc ): void {
		$status = $assoc['status'] ?? '';
		$rows   = array_map(
			static function ( $cs ) {
				$agent = AgentRepository::find( (int) $cs['agent_id'] );
				return array(
					'id'      => $cs['id'],
					'title'   => $cs['title'],
					'agent'   => $agent ? $agent->name : '',
					'status'  => $cs['status'],
					'items'   => $cs['item_count'],
					'risk'    => ChangesetService::risk_label( (int) $cs['risk'] ),
					'created' => $cs['created_at'],
				);
			},
			ChangesetRepository::list( $status ? array( $status ) : array(), 0, 100 )
		);
		Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'title', 'agent', 'status', 'items', 'risk', 'created' ) );
	}

	/**
	 * Shows the changes in a changeset.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Changeset ID.
	 *
	 * [--format=<format>]
	 * : table, json. Default table.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function show( array $args, array $assoc ): void {
		$cs = ChangesetRepository::find( (int) $args[0] );
		if ( ! $cs ) {
			WP_CLI::error( 'Changeset not found.' );
		}
		WP_CLI::log( sprintf( '#%d %s [%s]', $cs['id'], $cs['title'], $cs['status'] ) );
		$rows = array_map(
			static fn( $i ) => array(
				'item'   => $i['id'],
				'op'     => $i['operation'],
				'post'   => $i['target_id'],
				'field'  => $i['field'],
				'status' => $i['status'],
				'after'  => mb_strimwidth( wp_strip_all_tags( (string) $i['after_value'] ), 0, 60, '…' ),
			),
			ChangesetRepository::items( (int) $cs['id'] )
		);
		Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'item', 'op', 'post', 'field', 'status', 'after' ) );
	}

	/**
	 * Approves and applies a submitted changeset.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Changeset ID.
	 *
	 * --actor=<user>
	 * : Login or ID of the reviewer recorded in the audit log.
	 *
	 * [--all]
	 * : Approve every undecided change first.
	 *
	 * [--force]
	 * : Apply even when the live value changed since the proposal.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function apply( array $args, array $assoc ): void {
		$user = $this->actor( $assoc );
		$r    = ChangesetService::apply( (int) $args[0], $user, isset( $assoc['all'] ), isset( $assoc['force'] ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Applied %d, conflicts %d, failed %d. Status: %s', $r['applied'], $r['conflicts'], $r['failed'], $r['status'] ) );
	}

	/**
	 * Rejects the remaining changes of a changeset.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Changeset ID.
	 *
	 * --actor=<user>
	 * : Reviewer login or ID.
	 *
	 * [--note=<note>]
	 * : Note the agent can read.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function reject( array $args, array $assoc ): void {
		$user = $this->actor( $assoc );
		$r    = ChangesetService::reject( (int) $args[0], $user, (string) ( $assoc['note'] ?? '' ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		WP_CLI::success( 'Rejected.' );
	}

	/**
	 * Rolls back an applied changeset.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Changeset ID.
	 *
	 * --actor=<user>
	 * : Reviewer login or ID.
	 *
	 * [--force]
	 * : Roll back even fields edited after Airlock applied them.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function rollback( array $args, array $assoc ): void {
		$user = $this->actor( $assoc );
		$r    = ChangesetService::rollback( (int) $args[0], $user, array(), isset( $assoc['force'] ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		foreach ( $r['messages'] as $m ) {
			WP_CLI::warning( $m );
		}
		WP_CLI::success( sprintf( 'Reverted %d, conflicts %d, failed %d.', $r['reverted'], $r['conflicts'], $r['failed'] ) );
	}

	/**
	 * Manages agents.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, create, pause, resume or revoke.
	 *
	 * [<target>]
	 * : Agent name (create) or agent ID (pause, resume, revoke).
	 *
	 * [--policy=<policy>]
	 * : read_only, review_all or drafts_auto. Default review_all.
	 *
	 * [--actor=<user>]
	 * : Admin recorded as the creator.
	 *
	 * [--format=<format>]
	 * : Output format for list.
	 *
	 * @param array<int, string>    $args  Positional.
	 * @param array<string, string> $assoc Named.
	 */
	public function agent( array $args, array $assoc ): void {
		$action = $args[0];
		if ( 'list' === $action ) {
			$rows = array_map(
				static fn( Agent $a ) => array(
					'id'        => $a->id,
					'name'      => $a->name,
					'login'     => $a->login(),
					'policy'    => $a->policy,
					'status'    => $a->status,
					'last_seen' => (string) $a->last_seen_at,
				),
				AgentRepository::all()
			);
			Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'name', 'login', 'policy', 'status', 'last_seen' ) );
			return;
		}
		if ( 'create' === $action ) {
			$user = isset( $assoc['actor'] ) ? $this->actor( $assoc ) : 0;
			$r    = AgentRepository::create( (string) ( $args[1] ?? '' ), (string) ( $assoc['policy'] ?? 'review_all' ), Agent::default_settings(), $user );
			if ( is_wp_error( $r ) ) {
				WP_CLI::error( $r->get_error_message() );
			}
			WP_CLI::success( sprintf( 'Agent #%d created. Login: %s  Application password: %s  (shown once)', $r['agent']->id, $r['agent']->login(), $r['password'] ) );
			return;
		}
		$map = array(
			'pause'  => Agent::STATUS_PAUSED,
			'resume' => Agent::STATUS_ACTIVE,
			'revoke' => Agent::STATUS_REVOKED,
		);
		if ( ! isset( $map[ $action ] ) ) {
			WP_CLI::error( 'Unknown action. Use list, create, pause, resume or revoke.' );
		}
		$agent = AgentRepository::find( (int) ( $args[1] ?? 0 ) );
		if ( ! $agent ) {
			WP_CLI::error( 'Agent not found.' );
		}
		AgentRepository::set_status( $agent, $map[ $action ] );
		WP_CLI::success( sprintf( 'Agent #%d is now %s.', $agent->id, $map[ $action ] ) );
	}

	/**
	 * Pauses all agents (kill switch).
	 *
	 * @subcommand pause-all
	 */
	public function pause_all(): void {
		Settings::set_kill_switch( true );
		AuditLog::record( 'kill_switch.on', 'All agents paused (WP-CLI)', 0, array(), 'system', 0 );
		WP_CLI::success( 'All agents paused.' );
	}

	/**
	 * Turns the kill switch off.
	 *
	 * @subcommand resume-all
	 */
	public function resume_all(): void {
		Settings::set_kill_switch( false );
		AuditLog::record( 'kill_switch.off', 'Agents resumed (WP-CLI)', 0, array(), 'system', 0 );
		WP_CLI::success( 'Agents resumed.' );
	}

	/**
	 * Verifies the audit log hash chain.
	 *
	 * @subcommand verify-audit
	 */
	public function verify_audit(): void {
		$r = AuditLog::verify();
		if ( ! $r['ok'] ) {
			WP_CLI::error( sprintf( 'Chain broken at entry #%d after %d good entries.', $r['broken_at'], $r['checked'] ) );
		}
		WP_CLI::success( sprintf( '%d entries, chain intact.', $r['checked'] ) );
	}

	/**
	 * Resolves --actor to a user who may review.
	 *
	 * @param array<string, string> $assoc Named.
	 */
	private function actor( array $assoc ): int {
		$ref  = (string) ( $assoc['actor'] ?? '' );
		$user = is_numeric( $ref ) ? get_user_by( 'id', (int) $ref ) : get_user_by( 'login', $ref );
		if ( ! $user || ! user_can( $user, \Airlock\Admin\Admin::capability() ) ) {
			WP_CLI::error( '--actor must be a user who can review Airlock changes.' );
		}
		wp_set_current_user( $user->ID );
		return (int) $user->ID;
	}
}
