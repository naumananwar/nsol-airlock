<?php
/**
 * Changeset workflow: propose, submit, review, apply, roll back.
 *
 * @package Airlock
 */

namespace Airlock\Changesets;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;
use Airlock\Agents\AgentRepository;
use Airlock\Audit\AuditLog;
use Airlock\Extensions\Registry;
use Airlock\Preview\Preview;
use Airlock\Settings;
use Airlock\Targets\PostTarget;
use WP_Error;

/**
 * All state changes of changesets go through this class.
 */
final class ChangesetService {

	/**
	 * Stages field changes to an existing post.
	 *
	 * @param Agent                $agent        Agent.
	 * @param int                  $post_id      Post id.
	 * @param array<string, mixed> $changes      Field => new value.
	 * @param string               $reason       Why the agent makes the change.
	 * @param int                  $changeset_id Optional open changeset of this agent.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function propose_update( Agent $agent, int $post_id, array $changes, string $reason, int $changeset_id = 0 ) {
		$post = get_post( $post_id );
		if ( $post && in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return new WP_Error( 'airlock_use_woo', sprintf( '%d is a WooCommerce product. Products are changed with the airlock/woo-* abilities when they are available (see airlock/get-capabilities).', $post_id ) );
		}
		if ( ! $post || ! in_array( $post->post_type, $agent->post_types(), true ) || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return new WP_Error( 'airlock_post_not_allowed', sprintf( 'Post %d does not exist or this agent may not edit it. Allowed post types: %s.', $post_id, implode( ', ', $agent->post_types() ) ) );
		}
		if ( ! $changes ) {
			return new WP_Error( 'airlock_no_changes', 'Provide at least one field in "changes".' );
		}

		$allowed = PostTarget::fields();
		$clean   = array();

		// Validate everything first so a bad field stages nothing.
		foreach ( $changes as $field => $value ) {
			$field = (string) $field;
			if ( ! in_array( $field, $allowed, true ) ) {
				$hint = PostTarget::is_meta( $field ) ? ' SEO fields need Yoast SEO, Rank Math or SEOPress to be active.' : '';
				return new WP_Error( 'airlock_field_not_allowed', sprintf( 'Field "%s" cannot be changed. Allowed fields: %s.%s', $field, implode( ', ', $allowed ), $hint ) );
			}
			if ( 'content' === $field && PostTarget::is_elementor( $post_id ) ) {
				return new WP_Error( 'airlock_elementor_content', 'This page is built with Elementor, so its layout is not stored in post content and editing content here would break it. Use the airlock/elementor-* abilities if they are available (see airlock/get-capabilities). Title, excerpt, slug and SEO fields can still be changed here.' );
			}
			$value = PostTarget::sanitize( $field, $value );
			if ( is_wp_error( $value ) ) {
				return $value;
			}
			if ( 'status' === $field && ! $agent->can_publish() ) {
				$is_public  = in_array( $post->post_status, array( 'publish', 'private', 'future' ), true );
				$goes_public = in_array( $value, array( 'publish', 'private' ), true );
				if ( ( $is_public || $goes_public ) && $value !== $post->post_status ) {
					return new WP_Error( 'airlock_publish_denied', 'This agent\'s policy does not allow publishing or unpublishing. It may only move non-public posts between draft and pending.' );
				}
			}
			$clean[ $field ] = $value;
		}

		$changeset = self::open_changeset( $agent, $changeset_id );
		if ( is_wp_error( $changeset ) ) {
			return $changeset;
		}
		$cs_id = (int) $changeset['id'];

		$existing = array();
		foreach ( ChangesetRepository::items( $cs_id ) as $item ) {
			if ( 'post' === $item['target_type'] && 'update' === $item['operation'] ) {
				$existing[ $item['target_id'] . '|' . $item['field'] ] = (int) $item['id'];
			}
		}

		$new_needed = 0;
		foreach ( $clean as $field => $value ) {
			if ( ! isset( $existing[ $post_id . '|' . $field ] ) && PostTarget::normalize( PostTarget::current( $post, $field ) ) !== PostTarget::normalize( $value ) ) {
				++$new_needed;
			}
		}
		if ( (int) $changeset['item_count'] + $new_needed > $agent->max_items() ) {
			return new WP_Error( 'airlock_too_many_items', sprintf( 'A changeset may hold at most %d changes for this agent. Submit this changeset and start a new one.', $agent->max_items() ) );
		}

		$staged    = array();
		$unchanged = array();
		foreach ( $clean as $field => $value ) {
			$before = PostTarget::current( $post, $field );
			$key    = $post_id . '|' . $field;
			if ( PostTarget::normalize( $before ) === PostTarget::normalize( $value ) ) {
				$unchanged[] = $field;
				continue;
			}
			if ( isset( $existing[ $key ] ) ) {
				ChangesetRepository::update_item(
					$existing[ $key ],
					array(
						'after_value' => $value,
						'reason'      => $reason,
					)
				);
			} else {
				ChangesetRepository::add_item(
					array(
						'changeset_id' => $cs_id,
						'target_type'  => 'post',
						'target_id'    => $post_id,
						'operation'    => 'update',
						'field'        => $field,
						'before_value' => $before,
						'after_value'  => $value,
						'reason'       => $reason,
						'status'       => ChangesetRepository::ITEM_PENDING,
					)
				);
			}
			$staged[] = $field;
		}
		$count = ChangesetRepository::recount( $cs_id );

		if ( $staged ) {
			AuditLog::record( 'change.proposed', sprintf( 'Proposed changes to "%s" (#%d): %s', $post->post_title, $post_id, implode( ', ', $staged ) ), $cs_id, array( 'post_id' => $post_id, 'fields' => $staged, 'reason' => $reason ) );
		}

		return array(
			'changeset_id' => $cs_id,
			'staged'       => $staged,
			'unchanged'    => $unchanged,
			'item_count'   => $count,
			'preview_url'  => Preview::url( $cs_id, $post_id ),
			'next_step'    => 'Nothing is live yet. Stage more changes with the same changeset_id, then call airlock/submit-changeset so a human can review them.',
		);
	}

	/**
	 * Stages a new post.
	 *
	 * @param Agent                $agent        Agent.
	 * @param array<string, mixed> $data         post_type, title, content, excerpt, status.
	 * @param string               $reason       Why.
	 * @param int                  $changeset_id Optional open changeset.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function propose_create( Agent $agent, array $data, string $reason, int $changeset_id = 0 ) {
		if ( ! $agent->can_create() ) {
			return new WP_Error( 'airlock_create_denied', 'This agent\'s policy does not allow creating posts.' );
		}
		$type = sanitize_key( (string) ( $data['post_type'] ?? 'post' ) );
		if ( ! in_array( $type, $agent->post_types(), true ) ) {
			return new WP_Error( 'airlock_post_type_denied', sprintf( 'Post type "%s" is not allowed. Allowed: %s.', $type, implode( ', ', $agent->post_types() ) ) );
		}
		$fields = array( 'post_type' => $type );
		foreach ( array( 'title', 'content', 'excerpt', 'status' ) as $field ) {
			$raw = $data[ $field ] ?? ( 'status' === $field ? 'draft' : '' );
			$val = PostTarget::sanitize( $field, $raw );
			if ( is_wp_error( $val ) ) {
				return $val;
			}
			$fields[ $field ] = $val;
		}
		if ( '' === $fields['title'] ) {
			return new WP_Error( 'airlock_title_required', 'A title is required.' );
		}
		if ( in_array( $fields['status'], array( 'publish', 'private' ), true ) && ! $agent->can_publish() ) {
			return new WP_Error( 'airlock_publish_denied', 'This agent\'s policy does not allow publishing. Use status "draft" or "pending".' );
		}

		$changeset = self::open_changeset( $agent, $changeset_id );
		if ( is_wp_error( $changeset ) ) {
			return $changeset;
		}
		$cs_id = (int) $changeset['id'];
		if ( (int) $changeset['item_count'] + 1 > $agent->max_items() ) {
			return new WP_Error( 'airlock_too_many_items', sprintf( 'A changeset may hold at most %d changes for this agent.', $agent->max_items() ) );
		}

		$item_id = ChangesetRepository::add_item(
			array(
				'changeset_id' => $cs_id,
				'target_type'  => 'post',
				'target_id'    => 0,
				'operation'    => 'create',
				'field'        => '_post',
				'before_value' => '',
				'after_value'  => (string) wp_json_encode( $fields ),
				'reason'       => $reason,
				'status'       => ChangesetRepository::ITEM_PENDING,
			)
		);
		$count = ChangesetRepository::recount( $cs_id );
		AuditLog::record( 'change.proposed', sprintf( 'Proposed new %s "%s"', $type, $fields['title'] ), $cs_id, array( 'item_id' => $item_id, 'reason' => $reason ) );

		return array(
			'changeset_id' => $cs_id,
			'item_id'      => $item_id,
			'item_count'   => $count,
			'next_step'    => 'The post does not exist yet. Call airlock/submit-changeset when you have staged everything.',
		);
	}

	/**
	 * Sends an open changeset for review (or applies it when the policy allows).
	 *
	 * @param Agent  $agent        Agent.
	 * @param int    $changeset_id Changeset.
	 * @param string $title        Short title for the reviewer.
	 * @param string $summary      What and why.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function submit( Agent $agent, int $changeset_id, string $title, string $summary ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || (int) $cs['agent_id'] !== $agent->id ) {
			return new WP_Error( 'airlock_changeset_not_found', 'Changeset not found.' );
		}
		if ( ChangesetRepository::OPEN !== $cs['status'] ) {
			return new WP_Error( 'airlock_changeset_not_open', sprintf( 'Changeset %d is %s and cannot be submitted again.', $changeset_id, $cs['status'] ) );
		}
		$items = ChangesetRepository::items( $changeset_id );
		if ( ! $items ) {
			return new WP_Error( 'airlock_changeset_empty', 'This changeset has no changes. Stage changes before submitting.' );
		}

		$title = '' !== trim( $title ) ? sanitize_text_field( $title ) : ( $cs['title'] ? $cs['title'] : sprintf( 'Changes by %s', $agent->name ) );
		ChangesetRepository::update(
			$changeset_id,
			array(
				'title'        => mb_substr( $title, 0, 200 ),
				'summary'      => sanitize_textarea_field( $summary ),
				'status'       => ChangesetRepository::SUBMITTED,
				'risk'         => self::risk( $items ),
				'submitted_at' => current_time( 'mysql', true ),
			)
		);
		AuditLog::record( 'changeset.submitted', sprintf( 'Changeset "%s" submitted with %d changes', $title, count( $items ) ), $changeset_id );

		// Policy-based auto approval: new drafts are not public, so they can skip review.
		$auto = 0;
		if ( $agent->auto_approves_drafts() ) {
			foreach ( $items as $item ) {
				$data = json_decode( (string) $item['after_value'], true );
				if ( 'post' === $item['target_type'] && 'create' === $item['operation'] && is_array( $data ) && 'draft' === ( $data['status'] ?? '' ) ) {
					ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_APPROVED ) );
					++$auto;
				}
			}
		}

		if ( $auto > 0 && count( $items ) === $auto ) {
			AuditLog::record( 'changeset.auto_approved', 'All changes are new drafts; approved by policy "Auto-approve new drafts"', $changeset_id );
			self::apply( $changeset_id, 0 );
		} else {
			self::notify_reviewer( $changeset_id );
		}

		$cs = ChangesetRepository::find( $changeset_id );
		return array(
			'changeset_id' => $changeset_id,
			'status'       => $cs['status'],
			'auto_applied' => in_array( $cs['status'], array( ChangesetRepository::APPLIED, ChangesetRepository::PARTIALLY_APPLIED ), true ),
			'message'      => ChangesetRepository::SUBMITTED === $cs['status']
				? 'Submitted. A human will review it; check progress with airlock/get-changeset-status.'
				: 'Applied automatically by policy.',
		);
	}

	/**
	 * Agent abandons its open changeset.
	 *
	 * @param Agent $agent        Agent.
	 * @param int   $changeset_id Changeset.
	 * @return true|WP_Error
	 */
	public static function discard( Agent $agent, int $changeset_id ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || (int) $cs['agent_id'] !== $agent->id || ChangesetRepository::OPEN !== $cs['status'] ) {
			return new WP_Error( 'airlock_changeset_not_open', 'Only your own open changesets can be discarded.' );
		}
		ChangesetRepository::update( $changeset_id, array( 'status' => ChangesetRepository::DISCARDED ) );
		AuditLog::record( 'changeset.discarded', 'Changeset discarded by agent', $changeset_id );
		return true;
	}

	/**
	 * Records reviewer decisions per item.
	 *
	 * @param int                  $changeset_id Changeset.
	 * @param array<int, string>   $decisions    item_id => approved|rejected|pending.
	 * @return int Number of items changed.
	 */
	public static function decide_items( int $changeset_id, array $decisions ): int {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || ! in_array( $cs['status'], array( ChangesetRepository::SUBMITTED, ChangesetRepository::PARTIALLY_APPLIED ), true ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( ChangesetRepository::items( $changeset_id ) as $item ) {
			$id = (int) $item['id'];
			if ( ! isset( $decisions[ $id ] ) ) {
				continue;
			}
			$to = $decisions[ $id ];
			if ( ! in_array( $to, array( ChangesetRepository::ITEM_APPROVED, ChangesetRepository::ITEM_REJECTED, ChangesetRepository::ITEM_PENDING ), true ) ) {
				continue;
			}
			if ( ! in_array( $item['status'], array( ChangesetRepository::ITEM_PENDING, ChangesetRepository::ITEM_APPROVED, ChangesetRepository::ITEM_REJECTED, ChangesetRepository::ITEM_CONFLICT, ChangesetRepository::ITEM_FAILED ), true ) || $item['status'] === $to ) {
				continue;
			}
			ChangesetRepository::update_item( $id, array( 'status' => $to ) );
			++$changed;
		}
		if ( $changed ) {
			AuditLog::record( 'changeset.reviewed', sprintf( 'Reviewer updated %d decisions', $changed ), $changeset_id, array( 'decisions' => $decisions ) );
		}
		return $changed;
	}

	/**
	 * Applies approved items to the live site.
	 *
	 * @param int  $changeset_id    Changeset.
	 * @param int  $user_id         Reviewer (0 = policy).
	 * @param bool $approve_pending Approve all pending items first.
	 * @param bool $force           Apply even when the live value changed since the proposal.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function apply( int $changeset_id, int $user_id, bool $approve_pending = false, bool $force = false ) {
		return self::locked( $changeset_id, static fn() => self::run_apply( $changeset_id, $user_id, $approve_pending, $force ) );
	}

	/**
	 * Runs one apply or rollback at a time per changeset, so a double click or two reviewers
	 * cannot create the same post, product or email twice.
	 *
	 * @param int      $changeset_id Changeset.
	 * @param callable $work         Work; reads the changeset itself, after the lock is held.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function locked( int $changeset_id, callable $work ) {
		global $wpdb;
		$name = substr( md5( DB_NAME . $wpdb->prefix ), 0, 12 ) . '_airlock_' . $changeset_id;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Named lock; released by the database if the request dies.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 30 )', $name ) );
		if ( '0' === (string) $got ) {
			return new WP_Error( 'airlock_busy', 'This changeset is being applied or rolled back right now. Reload the page in a moment.' );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
		// phpcs:enable
	}

	/**
	 * Applies approved items. See apply().
	 *
	 * @param int  $changeset_id    Changeset.
	 * @param int  $user_id         Reviewer (0 = policy).
	 * @param bool $approve_pending Approve all pending items first.
	 * @param bool $force           Apply even when the live value changed since the proposal.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function run_apply( int $changeset_id, int $user_id, bool $approve_pending, bool $force ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || ! in_array( $cs['status'], array( ChangesetRepository::SUBMITTED, ChangesetRepository::PARTIALLY_APPLIED ), true ) ) {
			return new WP_Error( 'airlock_not_applicable', 'Only submitted changesets can be applied.' );
		}
		$agent = AgentRepository::find( (int) $cs['agent_id'] );
		$items = ChangesetRepository::items( $changeset_id );

		$ready = array();
		foreach ( $items as $item ) {
			$status = $item['status'];
			if ( $approve_pending && ChangesetRepository::ITEM_PENDING === $status ) {
				$status = ChangesetRepository::ITEM_APPROVED;
			}
			if ( $force && ChangesetRepository::ITEM_CONFLICT === $status ) {
				$status = ChangesetRepository::ITEM_APPROVED;
			}
			if ( ChangesetRepository::ITEM_APPROVED === $status ) {
				$ready[] = $item;
			}
		}
		if ( ! $ready ) {
			return new WP_Error( 'airlock_nothing_approved', 'No approved changes to apply.' );
		}

		$result = array( 'applied' => 0, 'conflicts' => 0, 'failed' => 0 );
		$now    = current_time( 'mysql', true );
		$author = $user_id > 0 ? $user_id : ( $agent ? self::agent_owner( $agent ) : 0 );

		// New posts.
		foreach ( $ready as $item ) {
			if ( 'post' !== $item['target_type'] || 'create' !== $item['operation'] ) {
				continue;
			}
			$data    = (array) json_decode( (string) $item['after_value'], true );
			$post_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => (string) ( $data['post_type'] ?? 'post' ),
						'post_title'   => (string) ( $data['title'] ?? '' ),
						'post_content' => (string) ( $data['content'] ?? '' ),
						'post_excerpt' => (string) ( $data['excerpt'] ?? '' ),
						'post_status'  => (string) ( $data['status'] ?? 'draft' ),
						'post_author'  => $author,
					)
				),
				true
			);
			if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
				ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_FAILED, 'error' => is_wp_error( $post_id ) ? $post_id->get_error_message() : 'Insert failed' ) );
				++$result['failed'];
				continue;
			}
			update_post_meta( (int) $post_id, '_airlock_changeset', $changeset_id );
			ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_APPLIED, 'target_id' => (int) $post_id, 'applied_at' => $now, 'error' => null ) );
			++$result['applied'];
		}

		// Change types from extensions.
		$by_type = array();
		foreach ( $ready as $item ) {
			if ( 'post' !== $item['target_type'] ) {
				$by_type[ $item['target_type'] ][] = $item;
			}
		}
		foreach ( $by_type as $type => $group ) {
			$handler = Registry::get( (string) $type );
			$outcome = array();
			if ( ! $handler || ! $handler->available() ) {
				foreach ( $group as $item ) {
					$outcome[ (int) $item['id'] ] = array( 'status' => ChangesetRepository::ITEM_FAILED, 'error' => 'The extension that handles this kind of change is not active.' );
				}
			} else {
				$outcome = $handler->apply( $group, $force );
			}
			$ids = array_map( static fn( $i ) => (int) $i['id'], $group );
			foreach ( $outcome as $item_id => $columns ) {
				if ( ! in_array( (int) $item_id, $ids, true ) ) {
					continue;
				}
				$columns = array_intersect_key( (array) $columns, array_flip( array( 'status', 'error', 'before_value', 'after_value', 'target_id', 'applied_at' ) ) );
				$status  = (string) ( $columns['status'] ?? '' );
				if ( ! in_array( $status, array( ChangesetRepository::ITEM_APPLIED, ChangesetRepository::ITEM_CONFLICT, ChangesetRepository::ITEM_FAILED ), true ) ) {
					$columns['status'] = ChangesetRepository::ITEM_FAILED;
					$columns['error']  = 'Unexpected result from the extension.';
				}
				if ( ChangesetRepository::ITEM_APPLIED === $columns['status'] && empty( $columns['applied_at'] ) ) {
					$columns['applied_at'] = $now;
				}
				ChangesetRepository::update_item( (int) $item_id, $columns );
				if ( ChangesetRepository::ITEM_APPLIED === $columns['status'] ) {
					++$result['applied'];
				} elseif ( ChangesetRepository::ITEM_CONFLICT === $columns['status'] ) {
					++$result['conflicts'];
				} else {
					++$result['failed'];
				}
			}
		}

		// Updates, grouped per post so each post gets one revision.
		$groups = array();
		foreach ( $ready as $item ) {
			if ( 'post' === $item['target_type'] && 'update' === $item['operation'] ) {
				$groups[ (int) $item['target_id'] ][] = $item;
			}
		}
		foreach ( $groups as $post_id => $group ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				foreach ( $group as $item ) {
					ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_FAILED, 'error' => 'The post no longer exists.' ) );
					++$result['failed'];
				}
				continue;
			}
			$values = array();
			$apply  = array();
			foreach ( $group as $item ) {
				$current = PostTarget::current( $post, $item['field'] );
				if ( ! $force && PostTarget::normalize( $current ) !== PostTarget::normalize( (string) $item['before_value'] ) ) {
					ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_CONFLICT, 'error' => 'The live value changed after the agent proposed this change.' ) );
					++$result['conflicts'];
					continue;
				}
				if ( $force && PostTarget::normalize( $current ) !== PostTarget::normalize( (string) $item['before_value'] ) ) {
					// Keep rollback honest: restore what was live at apply time.
					ChangesetRepository::update_item( (int) $item['id'], array( 'before_value' => $current ) );
				}
				$values[ $item['field'] ] = (string) $item['after_value'];
				$apply[]                  = $item;
			}
			if ( ! $values ) {
				continue;
			}
			$written = PostTarget::write( $post_id, $values );
			if ( is_wp_error( $written ) ) {
				foreach ( $apply as $item ) {
					ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_FAILED, 'error' => $written->get_error_message() ) );
					++$result['failed'];
				}
				continue;
			}
			$fresh = get_post( $post_id );
			foreach ( $apply as $item ) {
				// Store what WordPress actually saved, so rollback compares against reality.
				ChangesetRepository::update_item(
					(int) $item['id'],
					array(
						'status'      => ChangesetRepository::ITEM_APPLIED,
						'after_value' => $fresh ? PostTarget::current( $fresh, $item['field'] ) : $item['after_value'],
						'applied_at'  => $now,
						'error'       => null,
					)
				);
				++$result['applied'];
			}
		}

		$result['status'] = self::refresh_status( $changeset_id, $user_id );
		AuditLog::record(
			'changeset.applied',
			sprintf( 'Applied %d changes (%d conflicts, %d failed)', $result['applied'], $result['conflicts'], $result['failed'] ),
			$changeset_id,
			$result + array( 'force' => $force ),
			$user_id > 0 ? 'user' : 'system',
			$user_id
		);
		return $result;
	}

	/**
	 * Rejects all undecided items of a changeset.
	 *
	 * @param int    $changeset_id Changeset.
	 * @param int    $user_id      Reviewer.
	 * @param string $note         Note for the agent.
	 * @return true|WP_Error
	 */
	public static function reject( int $changeset_id, int $user_id, string $note = '' ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || ! in_array( $cs['status'], array( ChangesetRepository::SUBMITTED, ChangesetRepository::PARTIALLY_APPLIED ), true ) ) {
			return new WP_Error( 'airlock_not_rejectable', 'Only submitted changesets can be rejected.' );
		}
		foreach ( ChangesetRepository::items( $changeset_id ) as $item ) {
			if ( in_array( $item['status'], array( ChangesetRepository::ITEM_PENDING, ChangesetRepository::ITEM_APPROVED, ChangesetRepository::ITEM_CONFLICT, ChangesetRepository::ITEM_FAILED ), true ) ) {
				ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_REJECTED ) );
			}
		}
		if ( '' !== trim( $note ) ) {
			ChangesetRepository::update( $changeset_id, array( 'review_note' => sanitize_textarea_field( $note ) ) );
		}
		$status = self::refresh_status( $changeset_id, $user_id );
		AuditLog::record( 'changeset.rejected', 'Changeset rejected' . ( $note ? ': ' . $note : '' ), $changeset_id, array( 'status' => $status ) );
		return true;
	}

	/**
	 * Saves a note the agent can read with airlock/get-changeset-status.
	 *
	 * @param int    $changeset_id Changeset.
	 * @param string $note         Note.
	 */
	public static function set_note( int $changeset_id, string $note ): void {
		ChangesetRepository::update( $changeset_id, array( 'review_note' => sanitize_textarea_field( $note ) ) );
		AuditLog::record( 'changeset.note', 'Reviewer note: ' . $note, $changeset_id );
	}

	/**
	 * Restores the values from before an applied changeset.
	 *
	 * @param int   $changeset_id Changeset.
	 * @param int   $user_id      Reviewer.
	 * @param int[] $item_ids     Only these items (empty = all applied items).
	 * @param bool  $force        Roll back even when the value changed after apply.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function rollback( int $changeset_id, int $user_id, array $item_ids = array(), bool $force = false ) {
		return self::locked( $changeset_id, static fn() => self::run_rollback( $changeset_id, $item_ids, $force ) );
	}

	/**
	 * Rolls back applied items. See rollback().
	 *
	 * @param int   $changeset_id Changeset.
	 * @param int[] $item_ids     Only these items (empty = all applied items).
	 * @param bool  $force        Roll back even when the value changed after apply.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function run_rollback( int $changeset_id, array $item_ids, bool $force ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs ) {
			return new WP_Error( 'airlock_changeset_not_found', 'Changeset not found.' );
		}
		$items = array_filter(
			ChangesetRepository::items( $changeset_id ),
			static fn( $item ) => ChangesetRepository::ITEM_APPLIED === $item['status'] && ( ! $item_ids || in_array( (int) $item['id'], $item_ids, true ) )
		);
		if ( ! $items ) {
			return new WP_Error( 'airlock_nothing_to_rollback', 'There are no applied changes to roll back.' );
		}

		$result = array( 'reverted' => 0, 'conflicts' => 0, 'failed' => 0, 'messages' => array() );
		$now    = current_time( 'mysql', true );
		$groups  = array();
		$by_type = array();
		foreach ( array_reverse( $items ) as $item ) {
			if ( 'post' !== $item['target_type'] ) {
				$by_type[ $item['target_type'] ][] = $item;
				continue;
			}
			if ( 'create' === $item['operation'] ) {
				$post = get_post( (int) $item['target_id'] );
				if ( $post && 'trash' !== $post->post_status ) {
					if ( ! wp_trash_post( $post->ID ) ) {
						++$result['failed'];
						continue;
					}
				}
				ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_REVERTED, 'applied_at' => $now ) );
				++$result['reverted'];
				continue;
			}
			$groups[ (int) $item['target_id'] ][] = $item;
		}

		foreach ( $groups as $post_id => $group ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				$result['failed']    += count( $group );
				$result['messages'][] = sprintf( 'Post %d no longer exists.', $post_id );
				continue;
			}
			$values = array();
			$revert = array();
			foreach ( $group as $item ) {
				$current = PostTarget::current( $post, $item['field'] );
				if ( ! $force && PostTarget::normalize( $current ) !== PostTarget::normalize( (string) $item['after_value'] ) ) {
					++$result['conflicts'];
					$result['messages'][] = sprintf( '%s of post %d was edited after Airlock applied it; not rolled back.', PostTarget::labels()[ $item['field'] ] ?? $item['field'], $post_id );
					continue;
				}
				$values[ $item['field'] ] = (string) $item['before_value'];
				$revert[]                 = $item;
			}
			if ( ! $values ) {
				continue;
			}
			$written = PostTarget::write( $post_id, $values );
			if ( is_wp_error( $written ) ) {
				$result['failed']    += count( $revert );
				$result['messages'][] = $written->get_error_message();
				continue;
			}
			foreach ( $revert as $item ) {
				ChangesetRepository::update_item( (int) $item['id'], array( 'status' => ChangesetRepository::ITEM_REVERTED ) );
				++$result['reverted'];
			}
		}

		foreach ( $by_type as $type => $group ) {
			$handler = Registry::get( (string) $type );
			if ( ! $handler || ! $handler->available() ) {
				$result['failed']    += count( $group );
				$result['messages'][] = sprintf( '%d change(s) of type "%s" could not be rolled back because the extension that handles them is not active.', count( $group ), $type );
				continue;
			}
			$r   = $handler->rollback( $group, $force );
			$ids = array_map( static fn( $i ) => (int) $i['id'], $group );
			foreach ( (array) ( $r['results'] ?? array() ) as $item_id => $outcome ) {
				if ( ! in_array( (int) $item_id, $ids, true ) ) {
					continue;
				}
				if ( 'reverted' === $outcome ) {
					ChangesetRepository::update_item( (int) $item_id, array( 'status' => ChangesetRepository::ITEM_REVERTED ) );
					++$result['reverted'];
				} elseif ( 'conflict' === $outcome ) {
					++$result['conflicts'];
				} else {
					++$result['failed'];
				}
			}
			$result['messages'] = array_merge( $result['messages'], array_map( 'strval', (array) ( $r['messages'] ?? array() ) ) );
		}

		$remaining = array_filter( ChangesetRepository::items( $changeset_id ), static fn( $i ) => ChangesetRepository::ITEM_APPLIED === $i['status'] );
		if ( ! $remaining && $result['reverted'] > 0 ) {
			ChangesetRepository::update( $changeset_id, array( 'status' => ChangesetRepository::ROLLED_BACK, 'rolled_back_at' => $now ) );
		} elseif ( $result['reverted'] > 0 ) {
			ChangesetRepository::update( $changeset_id, array( 'status' => ChangesetRepository::PARTIALLY_APPLIED ) );
		}
		AuditLog::record( 'changeset.rolled_back', sprintf( 'Rolled back %d changes (%d conflicts, %d failed)', $result['reverted'], $result['conflicts'], $result['failed'] ), $changeset_id, $result + array( 'force' => $force ) );
		return $result;
	}

	/**
	 * Expires open changesets the agent never submitted.
	 *
	 * @param int $days Age in days.
	 */
	public static function expire_stale( int $days ): int {
		$ids = ChangesetRepository::stale_open_ids( $days );
		foreach ( $ids as $id ) {
			ChangesetRepository::update( $id, array( 'status' => ChangesetRepository::EXPIRED ) );
			AuditLog::record( 'changeset.expired', sprintf( 'Open for more than %d days without being submitted', $days ), $id, array(), 'system', 0 );
		}
		return count( $ids );
	}

	/**
	 * Risk score 0–100 from the kind and number of changes.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 */
	public static function risk( array $items ): int {
		$score = 0;
		foreach ( $items as $item ) {
			if ( 'post' !== $item['target_type'] ) {
				$handler = Registry::get( (string) $item['target_type'] );
				$score  += $handler ? max( 0, min( 100, $handler->risk( $item ) ) ) : 20;
				continue;
			}
			if ( 'create' === $item['operation'] ) {
				$data   = json_decode( (string) $item['after_value'], true );
				$score += ( is_array( $data ) && in_array( $data['status'] ?? '', array( 'publish', 'private' ), true ) ) ? 30 : 8;
				continue;
			}
			switch ( $item['field'] ) {
				case 'status':
					$score += in_array( $item['after_value'], array( 'publish', 'private' ), true ) || in_array( $item['before_value'], array( 'publish', 'private' ), true ) ? 35 : 10;
					break;
				case 'slug':
					$score += 20;
					break;
				case 'content':
					$score += 15;
					break;
				case 'title':
					$score += 8;
					break;
				default:
					$score += 4;
			}
		}
		if ( count( $items ) > 10 ) {
			$score += 15;
		}
		return min( 100, $score );
	}

	/**
	 * Label for a risk score.
	 *
	 * @param int $risk Score.
	 */
	public static function risk_label( int $risk ): string {
		if ( $risk >= 60 ) {
			return 'high';
		}
		return $risk >= 30 ? 'medium' : 'low';
	}

	/**
	 * Returns the agent's open changeset (given, latest or new).
	 *
	 * @param Agent $agent        Agent.
	 * @param int   $changeset_id Requested id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function open_changeset( Agent $agent, int $changeset_id ) {
		if ( $changeset_id > 0 ) {
			$cs = ChangesetRepository::find( $changeset_id );
			if ( ! $cs || (int) $cs['agent_id'] !== $agent->id ) {
				return new WP_Error( 'airlock_changeset_not_found', sprintf( 'Changeset %d not found.', $changeset_id ) );
			}
			if ( ChangesetRepository::OPEN !== $cs['status'] ) {
				return new WP_Error( 'airlock_changeset_not_open', sprintf( 'Changeset %d is already %s. Omit changeset_id to start a new one.', $changeset_id, $cs['status'] ) );
			}
			return $cs;
		}
		$cs = ChangesetRepository::latest_open( $agent->id );
		if ( $cs ) {
			return $cs;
		}
		$id = ChangesetRepository::create( $agent->id );
		AuditLog::record( 'changeset.opened', 'New changeset opened', $id );
		return (array) ChangesetRepository::find( $id );
	}

	/**
	 * Sets the changeset status from its item states.
	 *
	 * @param int $changeset_id Changeset.
	 * @param int $user_id      Reviewer.
	 */
	private static function refresh_status( int $changeset_id, int $user_id ): string {
		$counts = array();
		foreach ( ChangesetRepository::items( $changeset_id ) as $item ) {
			$counts[ $item['status'] ] = ( $counts[ $item['status'] ] ?? 0 ) + 1;
		}
		$total   = array_sum( $counts );
		$applied = $counts[ ChangesetRepository::ITEM_APPLIED ] ?? 0;
		$open    = ( $counts[ ChangesetRepository::ITEM_PENDING ] ?? 0 ) + ( $counts[ ChangesetRepository::ITEM_APPROVED ] ?? 0 ) + ( $counts[ ChangesetRepository::ITEM_CONFLICT ] ?? 0 ) + ( $counts[ ChangesetRepository::ITEM_FAILED ] ?? 0 );

		$cs     = ChangesetRepository::find( $changeset_id );
		$status = $cs['status'];
		if ( $applied > 0 && $applied === $total ) {
			$status = ChangesetRepository::APPLIED;
		} elseif ( $applied > 0 ) {
			$status = ChangesetRepository::PARTIALLY_APPLIED;
		} elseif ( 0 === $open && $total > 0 ) {
			$status = ChangesetRepository::REJECTED;
		}

		$fields = array(
			'status'     => $status,
			'decided_by' => $user_id,
			'decided_at' => current_time( 'mysql', true ),
		);
		if ( $applied > 0 ) {
			$fields['applied_at'] = current_time( 'mysql', true );
		}
		ChangesetRepository::update( $changeset_id, $fields );
		return $status;
	}

	/**
	 * The admin who created the agent (author for auto-applied posts).
	 *
	 * @param Agent $agent Agent.
	 */
	private static function agent_owner( Agent $agent ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT created_by FROM ' . $wpdb->prefix . 'airlock_agents WHERE id = %d', $agent->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Emails the reviewer about a submitted changeset.
	 *
	 * @param int $changeset_id Changeset.
	 */
	private static function notify_reviewer( int $changeset_id ): void {
		$email = (string) Settings::get( 'notify_email' );
		$cs    = ChangesetRepository::find( $changeset_id );
		if ( ! is_email( $email ) || ! $cs ) {
			return;
		}
		$agent = AgentRepository::find( (int) $cs['agent_id'] );
		$url   = admin_url( 'admin.php?page=airlock&changeset=' . $changeset_id );
		$body  = sprintf(
			"%s submitted %d change(s) for review on %s.\n\nTitle: %s\nRisk: %s\n\n%s\n\nReview: %s\n\nNothing is live until you approve it.",
			$agent ? $agent->name : 'An agent',
			(int) $cs['item_count'],
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$cs['title'],
			self::risk_label( (int) $cs['risk'] ),
			$cs['summary'],
			$url
		);
		wp_mail( $email, sprintf( '[%s] Airlock: changes waiting for review', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $body );
	}
}
