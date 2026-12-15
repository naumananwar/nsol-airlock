<?php
/**
 * Agent value object and its policy.
 *
 * @package Airlock
 */

namespace Airlock\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * One AI agent identity: a dedicated WordPress user plus an Airlock policy.
 */
final class Agent {

	public const STATUS_ACTIVE  = 'active';
	public const STATUS_PAUSED  = 'paused';
	public const STATUS_REVOKED = 'revoked';

	/**
	 * Constructor.
	 *
	 * @param int                  $id           Agent id.
	 * @param int                  $user_id      WordPress user the agent signs in as.
	 * @param string               $name         Display name.
	 * @param string               $policy       Preset policy key.
	 * @param array<string, mixed> $settings     Policy settings.
	 * @param string               $status       active|paused|revoked.
	 * @param string|null          $last_seen_at Last ability call (GMT).
	 * @param string               $created_at   Creation time (GMT).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly string $name,
		public readonly string $policy,
		public readonly array $settings,
		public readonly string $status,
		public readonly ?string $last_seen_at,
		public readonly string $created_at
	) {}

	/**
	 * Preset policies.
	 *
	 * @return array<string, array{label: string, description: string, propose: bool, auto_approve_drafts: bool}>
	 */
	public static function presets(): array {
		return array(
			'read_only'   => array(
				'label'               => __( 'Read only', 'nsol-airlock' ),
				'description'         => __( 'The agent can read content but cannot propose any change.', 'nsol-airlock' ),
				'propose'             => false,
				'auto_approve_drafts' => false,
			),
			'review_all'  => array(
				'label'               => __( 'Review everything (recommended)', 'nsol-airlock' ),
				'description'         => __( 'Every proposed change waits for a human to approve it.', 'nsol-airlock' ),
				'propose'             => true,
				'auto_approve_drafts' => false,
			),
			'drafts_auto' => array(
				'label'               => __( 'Auto-approve new drafts', 'nsol-airlock' ),
				'description'         => __( 'New posts created as drafts are applied without review (drafts are not public). Everything else waits for approval.', 'nsol-airlock' ),
				'propose'             => true,
				'auto_approve_drafts' => true,
			),
		);
	}

	/**
	 * Default policy settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return array(
			'post_types'    => array( 'post', 'page' ),
			'allow_create'  => true,
			'allow_publish' => false,
			'max_items'     => 25,
		) + array_map( static fn( $def ) => $def['default'] ?? null, \Airlock\Extensions\Registry::policy_fields() );
	}

	/**
	 * Cleans policy settings from user input.
	 *
	 * @param array<string, mixed> $input Raw settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize_settings( array $input ): array {
		$types   = array_map( 'sanitize_key', (array) ( $input['post_types'] ?? array() ) );
		$allowed = array_keys( self::eligible_post_types() );
		$types   = array_values( array_intersect( $types, $allowed ) );

		$clean = array(
			'post_types'    => $types ? $types : array( 'post' ),
			'allow_create'  => ! empty( $input['allow_create'] ),
			'allow_publish' => ! empty( $input['allow_publish'] ),
			'max_items'     => max( 1, min( 200, (int) ( $input['max_items'] ?? 25 ) ) ),
		);
		foreach ( \Airlock\Extensions\Registry::policy_fields() as $key => $def ) {
			$clean[ $key ] = \Airlock\Extensions\Registry::sanitize_policy_value( $def, array_key_exists( $key, $input ) ? $input[ $key ] : ( $def['default'] ?? null ) );
		}
		return $clean;
	}

	/**
	 * Post types an agent may be given access to (public, editor-backed, not products).
	 *
	 * @return array<string, string> slug => label.
	 */
	public static function eligible_post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'attachment', 'product', 'shop_order', 'shop_coupon', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'elementor_library' ), true ) ) {
				continue;
			}
			if ( ! post_type_supports( $type->name, 'editor' ) ) {
				continue;
			}
			$out[ $type->name ] = (string) $type->labels->singular_name;
		}
		return $out;
	}

	/**
	 * Whether the agent can call abilities right now.
	 */
	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status;
	}

	/**
	 * Whether the policy allows proposing changes.
	 */
	public function can_propose(): bool {
		return (bool) ( self::presets()[ $this->policy ]['propose'] ?? false );
	}

	/**
	 * Whether new drafts are approved automatically.
	 */
	public function auto_approves_drafts(): bool {
		return (bool) ( self::presets()[ $this->policy ]['auto_approve_drafts'] ?? false );
	}

	/**
	 * Post types this agent may read and edit.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		return array_values( (array) ( $this->settings['post_types'] ?? array( 'post', 'page' ) ) );
	}

	/**
	 * Whether the agent may create new posts.
	 */
	public function can_create(): bool {
		return (bool) ( $this->settings['allow_create'] ?? true );
	}

	/**
	 * Whether the agent may propose publishing or unpublishing.
	 */
	public function can_publish(): bool {
		return (bool) ( $this->settings['allow_publish'] ?? false );
	}

	/**
	 * Maximum items in one changeset.
	 */
	public function max_items(): int {
		return (int) ( $this->settings['max_items'] ?? 25 );
	}

	/**
	 * A policy setting added by an extension (see Handler::policy_fields()).
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function setting( string $key, $default = null ) {
		if ( array_key_exists( $key, $this->settings ) ) {
			return $this->settings[ $key ];
		}
		$fields = \Airlock\Extensions\Registry::policy_fields();
		return isset( $fields[ $key ] ) ? ( $fields[ $key ]['default'] ?? $default ) : $default;
	}


	/**
	 * Human label for the policy.
	 */
	public function policy_label(): string {
		return self::presets()[ $this->policy ]['label'] ?? $this->policy;
	}

	/**
	 * The login name of the agent's user.
	 */
	public function login(): string {
		$user = get_userdata( $this->user_id );
		return $user ? $user->user_login : '';
	}
}
