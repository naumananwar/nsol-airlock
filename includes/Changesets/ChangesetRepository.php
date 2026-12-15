<?php
/**
 * Changeset and item storage.
 *
 * @package Airlock
 */

namespace Airlock\Changesets;

defined( 'ABSPATH' ) || exit;

/**
 * Thin data access for changesets and their items. Rows are plain arrays.
 */
final class ChangesetRepository {

	public const OPEN              = 'open';
	public const SUBMITTED         = 'submitted';
	public const APPLIED           = 'applied';
	public const PARTIALLY_APPLIED = 'partially_applied';
	public const REJECTED          = 'rejected';
	public const ROLLED_BACK       = 'rolled_back';
	public const DISCARDED         = 'discarded';
	public const EXPIRED           = 'expired';

	public const ITEM_PENDING  = 'pending';
	public const ITEM_APPROVED = 'approved';
	public const ITEM_REJECTED = 'rejected';
	public const ITEM_APPLIED  = 'applied';
	public const ITEM_CONFLICT = 'conflict';
	public const ITEM_FAILED   = 'failed';
	public const ITEM_REVERTED = 'reverted';

	/**
	 * Changesets table.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'airlock_changesets';
	}

	/**
	 * Items table.
	 */
	public static function items_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'airlock_items';
	}

	/**
	 * Status labels.
	 *
	 * @return array<string, string>
	 */
	public static function status_labels(): array {
		return array(
			self::OPEN              => __( 'Open (agent still working)', 'nsol-airlock' ),
			self::SUBMITTED         => __( 'Waiting for review', 'nsol-airlock' ),
			self::APPLIED           => __( 'Applied', 'nsol-airlock' ),
			self::PARTIALLY_APPLIED => __( 'Partly applied', 'nsol-airlock' ),
			self::REJECTED          => __( 'Rejected', 'nsol-airlock' ),
			self::ROLLED_BACK       => __( 'Rolled back', 'nsol-airlock' ),
			self::DISCARDED         => __( 'Discarded by agent', 'nsol-airlock' ),
			self::EXPIRED           => __( 'Expired', 'nsol-airlock' ),
		);
	}

	/**
	 * Creates an open changeset.
	 *
	 * @param int    $agent_id Agent id.
	 * @param string $title    Title.
	 * @return int Changeset id.
	 */
	public static function create( int $agent_id, string $title = '' ): int {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'agent_id'   => $agent_id,
				'title'      => $title,
				'status'     => self::OPEN,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Loads one changeset.
	 *
	 * @param int $id Changeset id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $row : null;
	}

	/**
	 * The agent's newest open changeset.
	 *
	 * @param int $agent_id Agent id.
	 * @return array<string, mixed>|null
	 */
	public static function latest_open( int $agent_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE agent_id = %d AND status = %s ORDER BY id DESC LIMIT 1', $agent_id, self::OPEN ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $row : null;
	}

	/**
	 * Lists changesets.
	 *
	 * @param string[] $statuses Statuses to include (empty = all).
	 * @param int      $agent_id Only this agent when > 0.
	 * @param int      $limit    Max rows.
	 * @param int      $offset   Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public static function list( array $statuses = array(), int $agent_id = 0, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( $statuses ) {
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( $agent_id > 0 ) {
			$where[]  = 'agent_id = %d';
			$params[] = $agent_id;
		}
		$params[] = $limit;
		$params[] = $offset;
		$sql      = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Counts changesets with a status.
	 *
	 * @param string $status Status.
	 */
	public static function count( string $status ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE status = %s', $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Updates columns of a changeset.
	 *
	 * @param int                  $id     Changeset id.
	 * @param array<string, mixed> $fields Columns.
	 */
	public static function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( self::table(), $fields, array( 'id' => $id ) );
	}

	/**
	 * Items of a changeset.
	 *
	 * @param int $changeset_id Changeset id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( int $changeset_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::items_table() . ' WHERE changeset_id = %d ORDER BY id ASC', $changeset_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Inserts an item.
	 *
	 * @param array<string, mixed> $item Columns.
	 */
	public static function add_item( array $item ): int {
		global $wpdb;
		$wpdb->insert( self::items_table(), $item );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an item.
	 *
	 * @param int                  $id     Item id.
	 * @param array<string, mixed> $fields Columns.
	 */
	public static function update_item( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( self::items_table(), $fields, array( 'id' => $id ) );
	}

	/**
	 * Refreshes the cached item count.
	 *
	 * @param int $changeset_id Changeset id.
	 */
	public static function recount( int $changeset_id ): int {
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::items_table() . ' WHERE changeset_id = %d', $changeset_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		self::update( $changeset_id, array( 'item_count' => $count ) );
		return $count;
	}

	/**
	 * Pending (not yet applied) items that touch a post, across open and submitted changesets.
	 *
	 * @param int $post_id Post id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function pending_for_post( int $post_id ): array {
		global $wpdb;
		/**
		 * Item types whose target_id is a post id (extensions such as page builders add theirs).
		 *
		 * @param string[] $types Types.
		 */
		$types = array_values( array_unique( array_map( 'sanitize_key', (array) apply_filters( 'airlock_post_target_types', array( 'post' ) ) ) ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sql   = 'SELECT i.id, i.changeset_id, i.field, i.status, c.status AS changeset_status FROM ' . self::items_table() . ' i JOIN ' . self::table() . " c ON c.id = i.changeset_id WHERE i.target_type IN ($in) AND i.target_id = %d AND c.status IN ('open','submitted') AND i.status IN ('pending','approved')";
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $types, array( $post_id ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Open changesets not touched for a number of days.
	 *
	 * @param int $days Age in days.
	 * @return int[]
	 */
	public static function stale_open_ids( int $days ): array {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE status = %s AND created_at < %s', self::OPEN, $cutoff ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
