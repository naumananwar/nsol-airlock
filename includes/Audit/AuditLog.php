<?php
/**
 * Append-only, hash-chained audit log.
 *
 * @package Airlock
 */

namespace Airlock\Audit;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\AgentRepository;

/**
 * Records every agent proposal and every human decision.
 *
 * Each row stores the hash of the previous row, so editing or deleting a row in the
 * middle of the log breaks the chain and shows up in verify().
 */
final class AuditLog {

	/**
	 * Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'airlock_audit';
	}

	/**
	 * Adds an entry. The actor is the current user (an agent or a person) unless given.
	 *
	 * @param string               $event        Event key, e.g. changeset.applied.
	 * @param string               $message      Human-readable message.
	 * @param int                  $changeset_id Related changeset.
	 * @param array<string, mixed> $context      Extra data.
	 * @param string|null          $actor_type   agent|user|system.
	 * @param int|null             $actor_id     Agent id or user id.
	 */
	public static function record( string $event, string $message, int $changeset_id = 0, array $context = array(), ?string $actor_type = null, ?int $actor_id = null ): void {
		global $wpdb;

		if ( null === $actor_type ) {
			$user_id = get_current_user_id();
			$agent   = AgentRepository::find_by_user( $user_id );
			if ( $agent ) {
				$actor_type = 'agent';
				$actor_id   = $agent->id;
			} elseif ( $user_id ) {
				$actor_type = 'user';
				$actor_id   = $user_id;
			} else {
				$actor_type = 'system';
				$actor_id   = 0;
			}
		}

		$row = array(
			'created_at'   => current_time( 'mysql', true ),
			'actor_type'   => $actor_type,
			'actor_id'     => (int) $actor_id,
			'event'        => substr( $event, 0, 64 ),
			'changeset_id' => $changeset_id,
			'message'      => $message,
			'context'      => $context ? (string) wp_json_encode( $context ) : '',
		);

		$prev             = (string) $wpdb->get_var( 'SELECT hash FROM ' . self::table() . ' ORDER BY id DESC LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$row['prev_hash'] = $prev;
		$row['hash']      = self::hash( $row );

		$wpdb->insert( self::table(), $row );
	}

	/**
	 * Latest entries.
	 *
	 * @param int $limit        Max rows.
	 * @param int $changeset_id Only this changeset when > 0.
	 * @return array<int, array<string, mixed>>
	 */
	public static function latest( int $limit = 200, int $changeset_id = 0 ): array {
		global $wpdb;
		if ( $changeset_id > 0 ) {
			return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE changeset_id = %d ORDER BY id DESC LIMIT %d', $changeset_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Checks the hash chain.
	 *
	 * @return array{ok: bool, checked: int, broken_at: int}
	 */
	public static function verify(): array {
		global $wpdb;
		$checked = 0;
		$prev    = null;
		$last_id = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id > %d ORDER BY id ASC LIMIT 500', $last_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];
				// The first remaining row may follow pruned rows, so only its own hash is checked.
				if ( ( null !== $prev && $row['prev_hash'] !== $prev ) || self::hash( $row ) !== $row['hash'] ) {
					return array( 'ok' => false, 'checked' => $checked, 'broken_at' => $last_id );
				}
				$prev = (string) $row['hash'];
				++$checked;
			}
		} while ( count( $rows ) === 500 );

		return array( 'ok' => true, 'checked' => $checked, 'broken_at' => 0 );
	}

	/**
	 * Deletes entries older than the retention period.
	 *
	 * @param int $days Retention in days.
	 */
	public static function prune( int $days ): void {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s', $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Hash of one row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	private static function hash( array $row ): string {
		$payload = implode(
			"\x1f",
			array(
				(string) $row['prev_hash'],
				(string) $row['created_at'],
				(string) $row['actor_type'],
				(string) (int) $row['actor_id'],
				(string) $row['event'],
				(string) (int) $row['changeset_id'],
				(string) $row['message'],
				(string) $row['context'],
			)
		);
		return hash_hmac( 'sha256', $payload, (string) get_option( \Airlock\Install\Installer::SECRET_OPTION, '' ) );
	}
}
