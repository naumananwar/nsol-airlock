<?php
/**
 * Base class for change types added by extensions.
 *
 * @package Airlock
 */

namespace Airlock\Extensions;

defined( 'ABSPATH' ) || exit;

use Airlock\Abilities\Registrar;
use Airlock\Agents\Agent;
use Airlock\Preview\Preview;

/**
 * An extension handles one target_type of changeset items end to end: it stages
 * items (from its own abilities), applies and rolls them back, previews them and
 * describes them in the review screen. Airlock core stays in charge of the
 * workflow, permissions, audit log and status bookkeeping.
 *
 * Item rows have: id, changeset_id, target_type, target_id, operation, field,
 * before_value, after_value, reason, status, error, applied_at.
 */
abstract class Handler {

	/**
	 * The target_type this handler owns (unique, lowercase).
	 */
	abstract public function type(): string;

	/**
	 * Applies approved items.
	 *
	 * Must not throw. Conflicts are reported, not forced, unless $force is true.
	 *
	 * @param array<int, array<string, mixed>> $items Approved items, oldest first.
	 * @param bool                             $force Apply even if the live value changed.
	 * @return array<int, array<string, mixed>> item_id => columns to store. "status" is required
	 *                                          (applied, conflict or failed); "error" explains failures.
	 */
	abstract public function apply( array $items, bool $force ): array;

	/**
	 * Restores the previous state of applied items.
	 *
	 * @param array<int, array<string, mixed>> $items Applied items, newest first.
	 * @param bool                             $force Revert even if edited after apply.
	 * @return array{results: array<int, string>, messages: string[]} results: item_id => reverted|conflict|failed.
	 */
	abstract public function rollback( array $items, bool $force ): array;

	/**
	 * Is this handler usable on this site (its plugin active, etc.)?
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * Risk points for one item (core adds them up, caps at 100).
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function risk( array $item ): int {
		return 10;
	}

	/**
	 * Installs front-end overlays for a preview request. Must never write to the database.
	 *
	 * @param array<int, array<string, mixed>> $items   Open items of this type.
	 * @param Preview                          $preview The preview, for post field overlays.
	 */
	public function preview( array $items, Preview $preview ): void {
	}

	/**
	 * Page whose preview shows this change: a post id, 0 for the home page, null for none.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function preview_post( array $item ): ?int {
		return null;
	}

	/**
	 * One-line heading in the review screen (plain text).
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function heading( array $item ): string {
		return $this->type() . ': ' . $item['field'];
	}

	/**
	 * Details under the heading. Must return escaped HTML.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function details( array $item ): string {
		return '';
	}

	/**
	 * Link next to the heading.
	 *
	 * @param array<string, mixed> $item Item.
	 * @return array{0: string, 1: string}|null URL and label.
	 */
	public function edit_link( array $item ): ?array {
		return null;
	}

	/**
	 * Agent policy options this handler adds.
	 *
	 * @return array<string, array<string, mixed>> key => {label, type: select|checkbox|number, default,
	 *                                             options (select), min/max/suffix (number)}.
	 */
	public function policy_fields(): array {
		return array();
	}

	/**
	 * Short text for the agents table, or '' when the agent has no access.
	 *
	 * @param Agent $agent Agent.
	 */
	public function access_summary( Agent $agent ): string {
		return '';
	}

	/**
	 * Entries merged into airlock/get-capabilities.
	 *
	 * @param Agent $agent Agent.
	 * @return array<string, mixed>
	 */
	public function capabilities( Agent $agent ): array {
		return array();
	}

	/**
	 * Registers this handler's abilities.
	 *
	 * @param Registrar                         $registrar Use $registrar->add().
	 * @param array<string, array<string,mixed>> $schemas   Shared schemas: reason, changeset_id.
	 */
	public function register_abilities( Registrar $registrar, array $schemas ): void {
	}

	/**
	 * Post ids an item belongs to, so post screens can warn about pending agent changes.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	public function post_id( array $item ): int {
		return 0;
	}
}
