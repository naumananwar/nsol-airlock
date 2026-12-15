<?php
/**
 * Abilities exposed to AI agents (through the MCP Adapter or the Abilities REST API).
 *
 * @package Airlock
 */

namespace Airlock\Abilities;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;
use Airlock\Agents\AgentRepository;
use Airlock\Changesets\ChangesetRepository;
use Airlock\Changesets\ChangesetService;
use Airlock\Security\Gate;
use Airlock\Settings;
use Airlock\Targets\PostTarget;
use WP_Error;
use WP_Query;

/**
 * Registers the airlock/* abilities.
 */
final class Registrar {

	public const CATEGORY = 'airlock';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Category.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Airlock', 'nsol-airlock' ),
				'description' => __( 'Read site content and propose reviewable, reversible changes.', 'nsol-airlock' ),
			)
		);
	}

	/**
	 * All abilities.
	 */
	public function register_abilities(): void {
		$post_id      = array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Post ID.' );
		$changeset_id = array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Changeset ID returned by an earlier call. Omit to use your current open changeset or start a new one.' );
		$reason       = array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 1000, 'description' => 'Why you are making this change. Shown to the human reviewer.' );

		$this->add(
			'get-capabilities',
			'Get Airlock capabilities',
			'Call this first. Explains how Airlock works on this site and what this agent may do: allowed post types, fields, whether it may create or publish, and limits. Changes you propose are NOT live until a human approves them.',
			null,
			true,
			false,
			fn( Agent $agent ) => $this->capabilities( $agent )
		);

		$this->add(
			'list-content',
			'List content',
			'Lists posts and pages this agent may work on, newest first. Returns IDs, titles, status, links and whether the page is built with Elementor.',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'post_type' => array( 'type' => 'string', 'description' => 'Post type slug. Defaults to all allowed types.' ),
					'search'    => array( 'type' => 'string', 'description' => 'Search text.' ),
					'status'    => array( 'type' => 'string', 'enum' => array( 'any', 'publish', 'draft', 'pending', 'private', 'future' ), 'default' => 'any' ),
					'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
					'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
				),
				'additionalProperties' => false,
			),
			true,
			false,
			fn( Agent $agent, array $input ) => $this->list_content( $agent, $input )
		);

		$this->add(
			'read-post',
			'Read a post',
			'Returns the editable fields of one post (title, content, excerpt, slug, status, SEO title and description) plus any changes already waiting for review.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'post_id' => $post_id ),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			true,
			false,
			fn( Agent $agent, array $input ) => $this->read_post( $agent, (int) $input['post_id'] )
		);

		$this->add(
			'propose-post-update',
			'Propose changes to a post',
			'Stages changes to an existing post in a changeset. Nothing changes on the live site until a human approves. Send only the fields you want to change, with their complete new values. Returns a preview URL.',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'      => $post_id,
					'changes'      => array(
						'type'                 => 'object',
						'description'          => 'Fields to change and their complete new values.',
						'properties'           => array(
							'title'           => array( 'type' => 'string' ),
							'content'         => array( 'type' => 'string', 'description' => 'Full post content (block markup or HTML). Not available for Elementor pages.' ),
							'excerpt'         => array( 'type' => 'string' ),
							'slug'            => array( 'type' => 'string' ),
							'status'          => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'publish', 'private' ) ),
							'seo_title'       => array( 'type' => 'string', 'description' => 'Needs Yoast SEO, Rank Math or SEOPress.' ),
							'seo_description' => array( 'type' => 'string', 'description' => 'Needs Yoast SEO, Rank Math or SEOPress.' ),
						),
						'additionalProperties' => false,
						'minProperties'        => 1,
					),
					'reason'       => $reason,
					'changeset_id' => $changeset_id,
				),
				'required'             => array( 'post_id', 'changes', 'reason' ),
				'additionalProperties' => false,
			),
			false,
			true,
			fn( Agent $agent, array $input ) => ChangesetService::propose_update( $agent, (int) $input['post_id'], (array) $input['changes'], (string) $input['reason'], (int) ( $input['changeset_id'] ?? 0 ) )
		);

		$this->add(
			'propose-post-create',
			'Propose a new post',
			'Stages a new post or page in a changeset. It is created only after approval (or automatically for drafts if the policy allows).',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'post_type'    => array( 'type' => 'string', 'default' => 'post' ),
					'title'        => array( 'type' => 'string', 'minLength' => 1 ),
					'content'      => array( 'type' => 'string' ),
					'excerpt'      => array( 'type' => 'string' ),
					'status'       => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'publish', 'private' ), 'default' => 'draft' ),
					'reason'       => $reason,
					'changeset_id' => $changeset_id,
				),
				'required'             => array( 'title', 'reason' ),
				'additionalProperties' => false,
			),
			false,
			true,
			fn( Agent $agent, array $input ) => ChangesetService::propose_create( $agent, $input, (string) $input['reason'], (int) ( $input['changeset_id'] ?? 0 ) )
		);

		$this->add(
			'submit-changeset',
			'Submit changeset for review',
			'Sends your open changeset to a human for review. Give it a short title and a summary of what you changed and why. After submitting you cannot add to it; new proposals start a new changeset.',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'changeset_id' => array_merge( $changeset_id, array( 'description' => 'Changeset to submit.' ) ),
					'title'        => array( 'type' => 'string', 'maxLength' => 200 ),
					'summary'      => array( 'type' => 'string', 'maxLength' => 5000 ),
				),
				'required'             => array( 'changeset_id', 'title' ),
				'additionalProperties' => false,
			),
			false,
			true,
			fn( Agent $agent, array $input ) => ChangesetService::submit( $agent, (int) $input['changeset_id'], (string) $input['title'], (string) ( $input['summary'] ?? '' ) )
		);

		$this->add(
			'get-changeset-status',
			'Get changeset status',
			'Shows whether a changeset was approved, applied, rejected or rolled back, per change, plus any note from the reviewer. Use the note to revise and propose again.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'changeset_id' => array_merge( $changeset_id, array( 'description' => 'Changeset ID.' ) ) ),
				'required'             => array( 'changeset_id' ),
				'additionalProperties' => false,
			),
			true,
			false,
			fn( Agent $agent, array $input ) => $this->changeset_status( $agent, (int) $input['changeset_id'] )
		);

		$this->add(
			'list-changesets',
			'List my changesets',
			'Lists this agent\'s recent changesets and their status.',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'status' => array( 'type' => 'string', 'enum' => array_keys( ChangesetRepository::status_labels() ) ),
				),
				'additionalProperties' => false,
			),
			true,
			false,
			fn( Agent $agent, array $input ) => $this->list_changesets( $agent, (string) ( $input['status'] ?? '' ) )
		);

		$this->add(
			'discard-changeset',
			'Discard my open changeset',
			'Throws away an open (not yet submitted) changeset.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'changeset_id' => array_merge( $changeset_id, array( 'description' => 'Changeset ID.' ) ) ),
				'required'             => array( 'changeset_id' ),
				'additionalProperties' => false,
			),
			false,
			true,
			function ( Agent $agent, array $input ) {
				$done = ChangesetService::discard( $agent, (int) $input['changeset_id'] );
				return is_wp_error( $done ) ? $done : array( 'discarded' => true );
			}
		);

		foreach ( \Airlock\Extensions\Registry::all( true ) as $handler ) {
			$handler->register_abilities(
				$this,
				array(
					'post_id'      => $post_id,
					'changeset_id' => $changeset_id,
					'reason'       => $reason,
				)
			);
		}
	}

	/**
	 * Registers one ability with the shared checks.
	 *
	 * @param string                    $slug        Slug after "airlock/".
	 * @param string                    $label       Label.
	 * @param string                    $description Description for the agent.
	 * @param array<string, mixed>|null $schema      Input schema.
	 * @param bool                      $readonly    Read-only ability.
	 * @param bool                      $proposes    Stages changes (needs a proposing policy).
	 * @param callable                  $callback    fn( Agent, array $input ).
	 */
	public function add( string $slug, string $label, string $description, ?array $schema, bool $readonly, bool $proposes, callable $callback ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'permission_callback' => static fn() => Gate::permission( $proposes ),
			'execute_callback'    => static function ( $input = null ) use ( $proposes, $callback ) {
				$agent = Gate::check_agent( $proposes );
				if ( is_wp_error( $agent ) ) {
					return $agent;
				}
				$limited = Gate::rate_limit( $agent );
				if ( is_wp_error( $limited ) ) {
					return $limited;
				}
				AgentRepository::touch( $agent );
				return $callback( $agent, is_array( $input ) ? $input : array() );
			},
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => false,
					'idempotent'  => $readonly,
				),
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
			),
		);
		if ( null !== $schema ) {
			$args['input_schema'] = $schema;
		}
		wp_register_ability( 'airlock/' . $slug, $args );
	}

	/**
	 * Capabilities summary.
	 *
	 * @param Agent $agent Agent.
	 * @return array<string, mixed>
	 */
	private function capabilities( Agent $agent ): array {
		$seo  = PostTarget::seo_keys();
		$caps = array(
			'site'                => get_bloginfo( 'name' ),
			'agent'               => $agent->name,
			'policy'              => $agent->policy_label(),
			'can_propose'         => $agent->can_propose(),
			'can_create'          => $agent->can_create(),
			'can_publish'         => $agent->can_publish(),
			'auto_approves_drafts' => $agent->auto_approves_drafts(),
			'post_types'          => $agent->post_types(),
			'editable_fields'     => PostTarget::fields(),
			'seo_plugin'          => $seo ? $seo['plugin'] : null,
			'max_changes_per_set' => $agent->max_items(),
			'rate_limit_per_min'  => (int) Settings::get( 'rate_limit' ),
			'workflow'            => array(
				'1. Use airlock/list-content and airlock/read-post to understand the content.',
				'2. Stage changes with airlock/propose-post-update or airlock/propose-post-create. Always include a clear reason.',
				'3. Reuse the returned changeset_id for related changes, then call airlock/submit-changeset with a title and summary.',
				'4. Tell the user the changes are waiting for review. Nothing is live until a human approves.',
				'5. Check airlock/get-changeset-status later; if rejected, read review_note and revise.',
			),
		);
		foreach ( \Airlock\Extensions\Registry::all( true ) as $handler ) {
			$caps = array_merge( $caps, $handler->capabilities( $agent ) );
		}
		return $caps;
	}

	/**
	 * List content.
	 *
	 * @param Agent                $agent Agent.
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_content( Agent $agent, array $input ) {
		$types = $agent->post_types();
		if ( ! empty( $input['post_type'] ) ) {
			$type = sanitize_key( (string) $input['post_type'] );
			if ( ! in_array( $type, $types, true ) ) {
				return new WP_Error( 'airlock_post_type_denied', sprintf( 'Post type "%s" is not allowed. Allowed: %s.', $type, implode( ', ', $types ) ) );
			}
			$types = array( $type );
		}
		$status = (string) ( $input['status'] ?? 'any' );
		$query  = new WP_Query(
			array(
				'post_type'           => $types,
				'post_status'         => 'any' === $status ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : $status,
				's'                   => (string) ( $input['search'] ?? '' ),
				'paged'               => max( 1, (int) ( $input['page'] ?? 1 ) ),
				'posts_per_page'      => min( 50, max( 1, (int) ( $input['per_page'] ?? 20 ) ) ),
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'ignore_sticky_posts' => true,
				'no_found_rows'       => false,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = array(
				'id'        => $post->ID,
				'title'     => $post->post_title,
				'type'      => $post->post_type,
				'status'    => $post->post_status,
				'modified'  => $post->post_modified_gmt,
				'link'      => get_permalink( $post ),
				'elementor' => PostTarget::is_elementor( $post->ID ),
			);
		}
		return array(
			'items'       => $items,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Read one post.
	 *
	 * @param Agent $agent   Agent.
	 * @param int   $post_id Post id.
	 * @return array<string, mixed>|WP_Error
	 */
	private function read_post( Agent $agent, int $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, $agent->post_types(), true ) || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return new WP_Error( 'airlock_post_not_allowed', sprintf( 'Post %d does not exist or this agent may not read it.', $post_id ) );
		}
		$fields = array();
		foreach ( PostTarget::fields() as $field ) {
			$fields[ $field ] = PostTarget::current( $post, $field );
		}
		return array(
			'id'              => $post->ID,
			'type'            => $post->post_type,
			'link'            => get_permalink( $post ),
			'modified'        => $post->post_modified_gmt,
			'elementor'       => PostTarget::is_elementor( $post->ID ),
			'fields'          => $fields,
			'pending_changes' => array_map(
				static fn( $row ) => array(
					'changeset_id' => (int) $row['changeset_id'],
					'field'        => $row['field'],
					'status'       => $row['changeset_status'],
				),
				ChangesetRepository::pending_for_post( $post->ID )
			),
		);
	}

	/**
	 * Changeset status for the owning agent.
	 *
	 * @param Agent $agent        Agent.
	 * @param int   $changeset_id Changeset.
	 * @return array<string, mixed>|WP_Error
	 */
	private function changeset_status( Agent $agent, int $changeset_id ) {
		$cs = ChangesetRepository::find( $changeset_id );
		if ( ! $cs || (int) $cs['agent_id'] !== $agent->id ) {
			return new WP_Error( 'airlock_changeset_not_found', 'Changeset not found.' );
		}
		return array(
			'changeset_id' => (int) $cs['id'],
			'title'        => $cs['title'],
			'status'       => $cs['status'],
			'review_note'  => (string) $cs['review_note'],
			'submitted_at' => $cs['submitted_at'],
			'decided_at'   => $cs['decided_at'],
			'items'        => array_map(
				static fn( $item ) => array(
					'item_id'   => (int) $item['id'],
					'operation' => $item['operation'],
					'post_id'   => (int) $item['target_id'],
					'field'     => $item['field'],
					'status'    => $item['status'],
					'error'     => (string) $item['error'],
				),
				ChangesetRepository::items( $changeset_id )
			),
		);
	}

	/**
	 * Agent's changesets.
	 *
	 * @param Agent  $agent  Agent.
	 * @param string $status Filter.
	 * @return array<string, mixed>
	 */
	private function list_changesets( Agent $agent, string $status ): array {
		$rows = ChangesetRepository::list( $status ? array( $status ) : array(), $agent->id, 20 );
		return array(
			'changesets' => array_map(
				static fn( $cs ) => array(
					'changeset_id' => (int) $cs['id'],
					'title'        => $cs['title'],
					'status'       => $cs['status'],
					'item_count'   => (int) $cs['item_count'],
					'created_at'   => $cs['created_at'],
				),
				$rows
			),
		);
	}
}
