<?php
/**
 * Admin screens.
 *
 * @package Airlock
 */

namespace Airlock\Admin;

defined( 'ABSPATH' ) || exit;

use Airlock\Agents\Agent;
use Airlock\Agents\AgentRepository;
use Airlock\Audit\AuditLog;
use Airlock\Changesets\ChangesetRepository as Repo;
use Airlock\Changesets\ChangesetService;
use Airlock\Preview\Preview;
use Airlock\Settings;
use Airlock\Targets\PostTarget;
use Airlock\Extensions\Registry;

/**
 * Menu, pages and form handlers. Server-rendered, no build step.
 */
final class Admin {

	/**
	 * Capability needed to review changes, read the audit log and pause agents.
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to review agent changes.
		 *
		 * Since 0.6.0 this no longer gives access to agents and settings; see airlock_manage_capability.
		 *
		 * @param string $capability Default manage_options.
		 */
		return (string) apply_filters( 'airlock_review_capability', 'manage_options' );
	}

	/**
	 * Capability needed to create agents, change policies and settings, and resume paused agents.
	 */
	public static function manage_capability(): string {
		/**
		 * Filters the capability needed to manage agents and settings.
		 *
		 * @param string $capability Default manage_options.
		 */
		return (string) apply_filters( 'airlock_manage_capability', 'manage_options' );
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'review', 'agent_create', 'agent_action', 'agent_policy', 'settings', 'kill_switch', 'audit_verify' ) as $action ) {
			add_action( 'admin_post_airlock_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( AIRLOCK_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Menu.
	 */
	public function menu(): void {
		$cap     = self::capability();
		$pending = Repo::count( Repo::SUBMITTED );
		$badge   = $pending ? ' <span class="awaiting-mod count-' . $pending . '"><span class="pending-count">' . number_format_i18n( $pending ) . '</span></span>' : '';

		add_menu_page( __( 'Airlock', 'nsol-airlock' ), __( 'Airlock', 'nsol-airlock' ) . $badge, $cap, 'airlock', array( $this, 'page_inbox' ), 'dashicons-shield-alt', 58 );
		add_submenu_page( 'airlock', __( 'Review inbox', 'nsol-airlock' ), __( 'Review inbox', 'nsol-airlock' ) . $badge, $cap, 'airlock', array( $this, 'page_inbox' ) );
		add_submenu_page( 'airlock', __( 'Agents', 'nsol-airlock' ), __( 'Agents', 'nsol-airlock' ), self::manage_capability(), 'airlock-agents', array( $this, 'page_agents' ) );
		add_submenu_page( 'airlock', __( 'Audit log', 'nsol-airlock' ), __( 'Audit log', 'nsol-airlock' ), $cap, 'airlock-audit', array( $this, 'page_audit' ) );
		add_submenu_page( 'airlock', __( 'Settings', 'nsol-airlock' ), __( 'Settings', 'nsol-airlock' ), self::manage_capability(), 'airlock-settings', array( $this, 'page_settings' ) );
	}

	/**
	 * Styles on Airlock screens only.
	 *
	 * @param string $hook Screen hook.
	 */
	public function assets( string $hook ): void {
		if ( ! str_contains( $hook, 'airlock' ) ) {
			return;
		}
		wp_enqueue_style( 'airlock-admin', AIRLOCK_URL . 'assets/admin.css', array(), AIRLOCK_VERSION );
	}

	/**
	 * Plugin list link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=airlock-agents' ) ) . '">' . esc_html__( 'Connect an agent', 'nsol-airlock' ) . '</a>' );
		return $links;
	}

	/* ---------------------------------------------------------------------
	 * Pages
	 * ------------------------------------------------------------------- */

	/**
	 * Inbox and changeset detail.
	 */
	public function page_inbox(): void {
		$this->guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
		$cs_id = isset( $_GET['changeset'] ) ? absint( $_GET['changeset'] ) : 0;
		if ( $cs_id ) {
			$this->render_changeset( $cs_id );
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view parameter.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'review';
		$views = array(
			'review'  => array( __( 'Waiting for review', 'nsol-airlock' ), array( Repo::SUBMITTED ) ),
			'open'    => array( __( 'Agents still working', 'nsol-airlock' ), array( Repo::OPEN ) ),
			'history' => array( __( 'History', 'nsol-airlock' ), array( Repo::APPLIED, Repo::PARTIALLY_APPLIED, Repo::REJECTED, Repo::ROLLED_BACK, Repo::DISCARDED, Repo::EXPIRED ) ),
		);
		if ( ! isset( $views[ $view ] ) ) {
			$view = 'review';
		}

		$this->header( __( 'Review inbox', 'nsol-airlock' ) );
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $views as $key => $def ) {
			$count = 'history' === $key ? '' : ' (' . number_format_i18n( Repo::count( $def[1][0] ) ) . ')';
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( admin_url( 'admin.php?page=airlock&view=' . $key ) ), $key === $view ? 'nav-tab-active' : '', esc_html( $def[0] . $count ) );
		}
		echo '</nav>';

		$rows = Repo::list( $views[ $view ][1], 0, 100 );
		if ( ! $rows ) {
			$this->empty_state( $view );
			echo '</div>';
			return;
		}

		echo '<table class="widefat striped airlock-table"><thead><tr><th>' . esc_html__( 'Changeset', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Agent', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Changes', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Risk', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Status', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'When', 'nsol-airlock' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $cs ) {
			$agent = AgentRepository::find( (int) $cs['agent_id'] );
			$when  = $cs['submitted_at'] ? $cs['submitted_at'] : $cs['created_at'];
			printf(
				'<tr><td><a class="row-title" href="%s">%s</a><div class="airlock-muted">%s</div></td><td>%s</td><td>%d</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_url( admin_url( 'admin.php?page=airlock&changeset=' . (int) $cs['id'] ) ),
				esc_html( $cs['title'] ? $cs['title'] : sprintf( /* translators: %d: id */ __( 'Changeset #%d', 'nsol-airlock' ), (int) $cs['id'] ) ),
				esc_html( wp_trim_words( (string) $cs['summary'], 20 ) ),
				esc_html( $agent ? $agent->name : '—' ),
				(int) $cs['item_count'],
				wp_kses_post( $this->risk_badge( (int) $cs['risk'], Repo::OPEN === $cs['status'] ) ),
				wp_kses_post( $this->status_badge( $cs['status'] ) ),
				esc_html( $this->ago( $when ) )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Changeset detail with diffs.
	 *
	 * @param int $cs_id Changeset.
	 */
	private function render_changeset( int $cs_id ): void {
		$cs = Repo::find( $cs_id );
		if ( ! $cs ) {
			$this->header( __( 'Changeset not found', 'nsol-airlock' ) );
			echo '</div>';
			return;
		}
		$agent  = AgentRepository::find( (int) $cs['agent_id'] );
		$items  = Repo::items( $cs_id );
		$review = in_array( $cs['status'], array( Repo::SUBMITTED, Repo::PARTIALLY_APPLIED ), true );
		$labels = PostTarget::labels();

		$this->header( $cs['title'] ? $cs['title'] : sprintf( /* translators: %d: id */ __( 'Changeset #%d', 'nsol-airlock' ), $cs_id ) );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=airlock' ) ) . '">&larr; ' . esc_html__( 'Back to inbox', 'nsol-airlock' ) . '</a></p>';

		echo '<div class="airlock-summary">';
		printf( '<div><strong>%s</strong> %s</div>', esc_html__( 'Agent:', 'nsol-airlock' ), esc_html( $agent ? $agent->name : '—' ) );
		printf( '<div><strong>%s</strong> %s</div>', esc_html__( 'Status:', 'nsol-airlock' ), $this->status_badge( $cs['status'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		printf( '<div><strong>%s</strong> %s</div>', esc_html__( 'Risk:', 'nsol-airlock' ), $this->risk_badge( (int) $cs['risk'], Repo::OPEN === $cs['status'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		printf( '<div><strong>%s</strong> %d</div>', esc_html__( 'Changes:', 'nsol-airlock' ), count( $items ) );
		if ( $cs['submitted_at'] ) {
			printf( '<div><strong>%s</strong> %s</div>', esc_html__( 'Submitted:', 'nsol-airlock' ), esc_html( $this->ago( $cs['submitted_at'] ) ) );
		}
		echo '</div>';
		if ( $cs['summary'] ) {
			echo '<div class="airlock-agent-summary"><strong>' . esc_html__( 'Agent\'s summary', 'nsol-airlock' ) . '</strong><p>' . nl2br( esc_html( $cs['summary'] ) ) . '</p></div>';
		}
		if ( $cs['review_note'] ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Note to agent:', 'nsol-airlock' ) . '</strong> ' . esc_html( $cs['review_note'] ) . '</p></div>';
		}
		if ( Repo::OPEN === $cs['status'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The agent is still adding to this changeset. You can review it once the agent submits it.', 'nsol-airlock' ) . '</p></div>';
		}

		// Preview links per post.
		$previewable = array();
		foreach ( $items as $item ) {
			if ( ! in_array( $item['status'], array( 'pending', 'approved', 'conflict' ), true ) ) {
				continue;
			}
			if ( 'post' !== $item['target_type'] ) {
				$handler = Registry::get( (string) $item['target_type'] );
				$pid     = $handler ? $handler->preview_post( $item ) : null;
				if ( null !== $pid ) {
					$previewable[ $pid ] = true;
				}
				continue;
			}
			if ( 'update' === $item['operation'] ) {
				$previewable[ (int) $item['target_id'] ] = true;
			}
		}
		if ( $previewable && in_array( $cs['status'], array( Repo::OPEN, Repo::SUBMITTED, Repo::PARTIALLY_APPLIED ), true ) ) {
			echo '<p class="airlock-previews"><strong>' . esc_html__( 'Preview on the site:', 'nsol-airlock' ) . '</strong> ';
			foreach ( array_keys( $previewable ) as $pid ) {
				$url = Preview::url( $cs_id, $pid );
				if ( $url ) {
					printf( '<a class="button button-small" target="_blank" rel="noopener" href="%s">%s ↗</a> ', esc_url( $url ), esc_html( $pid > 0 ? ( get_the_title( $pid ) ? get_the_title( $pid ) : '#' . $pid ) : __( 'Home page', 'nsol-airlock' ) ) );
				}
			}
			echo '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'airlock_review_' . $cs_id );
		echo '<input type="hidden" name="action" value="airlock_review"><input type="hidden" name="changeset" value="' . (int) $cs_id . '">';

		$has_applied   = false;
		$has_conflict  = false;
		$has_decidable = false;
		foreach ( $items as $item ) {
			$status    = $item['status'];
			$decidable = $review && in_array( $status, array( 'pending', 'approved', 'rejected', 'conflict', 'failed' ), true );
			$has_applied   = $has_applied || 'applied' === $status;
			$has_conflict  = $has_conflict || 'conflict' === $status;
			$has_decidable = $has_decidable || $decidable;

			echo '<div class="airlock-item airlock-item--' . esc_attr( $status ) . '">';
			echo '<div class="airlock-item__head">';
			$handler = 'post' === $item['target_type'] ? null : Registry::get( (string) $item['target_type'] );
			if ( 'post' !== $item['target_type'] ) {
				/* translators: %s: change type */
				$heading = $handler ? $handler->heading( $item ) : sprintf( __( 'Change of type "%s" (its extension is not active)', 'nsol-airlock' ), $item['target_type'] );
			} elseif ( 'create' === $item['operation'] ) {
				$data = (array) json_decode( (string) $item['after_value'], true );
				/* translators: 1: post type, 2: title */
				$heading = sprintf( __( 'New %1$s: %2$s', 'nsol-airlock' ), $data['post_type'] ?? 'post', $data['title'] ?? '' );
				if ( (int) $item['target_id'] > 0 ) {
					$heading .= ' (#' . (int) $item['target_id'] . ')';
				}
			} else {
				$heading = sprintf( '%s — %s', $labels[ $item['field'] ] ?? $item['field'], get_the_title( (int) $item['target_id'] ) ? get_the_title( (int) $item['target_id'] ) : '#' . (int) $item['target_id'] );
			}
			echo '<strong>' . esc_html( $heading ) . '</strong> ' . $this->item_badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$link = $handler ? $handler->edit_link( $item ) : null;
			if ( $link ) {
				echo ' <a class="airlock-muted" href="' . esc_url( $link[0] ) . '">' . esc_html( $link[1] ) . '</a>';
			} elseif ( 'post' === $item['target_type'] && 'update' === $item['operation'] && get_edit_post_link( (int) $item['target_id'] ) ) {
				echo ' <a class="airlock-muted" href="' . esc_url( (string) get_edit_post_link( (int) $item['target_id'] ) ) . '">' . esc_html__( 'Edit post', 'nsol-airlock' ) . '</a>';
			}
			echo '<span class="airlock-item__actions">';
			if ( $decidable ) {
				foreach ( array( 'approved' => __( 'Approve', 'nsol-airlock' ), 'rejected' => __( 'Reject', 'nsol-airlock' ), 'pending' => __( 'Undecided', 'nsol-airlock' ) ) as $value => $label ) {
					$checked = ( 'conflict' === $status || 'failed' === $status ) ? 'pending' === $value : $status === $value;
					printf( '<label><input type="radio" name="decision[%d]" value="%s" %s> %s</label> ', (int) $item['id'], esc_attr( $value ), checked( $checked, true, false ), esc_html( $label ) );
				}
			}
			if ( 'applied' === $status ) {
				printf( '<label><input type="checkbox" name="rollback_items[]" value="%d"> %s</label>', (int) $item['id'], esc_html__( 'Select to roll back', 'nsol-airlock' ) );
			}
			echo '</span></div>';

			if ( $item['reason'] ) {
				echo '<p class="airlock-reason"><em>' . esc_html__( 'Reason:', 'nsol-airlock' ) . '</em> ' . esc_html( $item['reason'] ) . '</p>';
			}
			if ( $item['error'] ) {
				echo '<p class="airlock-error">' . esc_html( $item['error'] ) . '</p>';
			}
			echo $this->diff_html( $item ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_text_diff output / escaped.
			echo '</div>';
		}

		echo '<div class="airlock-actions">';
		if ( $review && $has_decidable ) {
			echo '<button class="button" name="op" value="save">' . esc_html__( 'Save decisions', 'nsol-airlock' ) . '</button> ';
			echo '<button class="button button-primary" name="op" value="apply">' . esc_html__( 'Save & apply approved', 'nsol-airlock' ) . '</button> ';
			echo '<button class="button button-primary" name="op" value="apply_all" onclick="return confirm(\'' . esc_js( __( 'Approve every undecided change and apply it to the live site?', 'nsol-airlock' ) ) . '\')">' . esc_html__( 'Approve all & apply', 'nsol-airlock' ) . '</button> ';
			if ( $has_conflict ) {
				echo '<button class="button" name="op" value="force" onclick="return confirm(\'' . esc_js( __( 'The live content changed after the agent proposed these changes. Applying anyway overwrites those newer edits (rollback restores them). Continue?', 'nsol-airlock' ) ) . '\')">' . esc_html__( 'Apply conflicts anyway', 'nsol-airlock' ) . '</button> ';
			}
			echo '<div class="airlock-reject"><label for="airlock-note">' . esc_html__( 'Note to the agent (optional, the agent can read it):', 'nsol-airlock' ) . '</label><textarea id="airlock-note" name="note" rows="2"></textarea>';
			echo '<button class="button" name="op" value="note">' . esc_html__( 'Send note', 'nsol-airlock' ) . '</button> ';
			echo '<button class="button airlock-danger" name="op" value="reject">' . esc_html__( 'Reject remaining changes', 'nsol-airlock' ) . '</button></div>';
		}
		if ( $has_applied ) {
			echo '<div class="airlock-rollback"><button class="button" name="op" value="rollback_selected">' . esc_html__( 'Roll back selected', 'nsol-airlock' ) . '</button> ';
			echo '<button class="button airlock-danger" name="op" value="rollback_all" onclick="return confirm(\'' . esc_js( __( 'Restore every applied change in this changeset to its previous value?', 'nsol-airlock' ) ) . '\')">' . esc_html__( 'Roll back entire changeset', 'nsol-airlock' ) . '</button></div>';
		}
		echo '</div></form>';

		$log = AuditLog::latest( 50, $cs_id );
		if ( $log ) {
			echo '<h2>' . esc_html__( 'Activity', 'nsol-airlock' ) . '</h2><ul class="airlock-activity">';
			foreach ( $log as $row ) {
				printf( '<li><span class="airlock-muted">%s</span> <strong>%s</strong> %s</li>', esc_html( $this->ago( $row['created_at'] ) ), esc_html( $this->actor_label( $row ) ), esc_html( (string) $row['message'] ) );
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Agents page.
	 */
	public function page_agents(): void {
		$this->guard( true );
		$this->header( __( 'Agents', 'nsol-airlock' ) );
		$this->pro_note();

		$cred = get_transient( 'airlock_cred_' . get_current_user_id() );
		if ( is_array( $cred ) ) {
			delete_transient( 'airlock_cred_' . get_current_user_id() );
			$this->render_credentials( $cred );
		}

		if ( ! wp_is_application_passwords_available() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Application passwords are not available on this site, so agents cannot sign in. They need HTTPS (or a local development environment) and must not be turned off by another plugin.', 'nsol-airlock' ) . '</p></div>';
		}
		if ( ! \Airlock\Mcp\ServerRegistrar::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The WordPress MCP Adapter is not loaded, so MCP clients cannot connect yet. Install the official "MCP Adapter" plugin from WordPress/mcp-adapter. Agents can still use the Abilities REST API.', 'nsol-airlock' ) . '</p></div>';
		}

		$agents = AgentRepository::all();
		if ( $agents ) {
			echo '<table class="widefat striped airlock-table"><thead><tr><th>' . esc_html__( 'Agent', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Policy', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Access', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Status', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Last active', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Actions', 'nsol-airlock' ) . '</th></tr></thead><tbody>';
			foreach ( $agents as $agent ) {
				$parts   = array( implode( ', ', $agent->post_types() ) . ( $agent->can_create() ? ' + ' . __( 'create', 'nsol-airlock' ) : '' ) . ( $agent->can_publish() ? ' + ' . __( 'publish', 'nsol-airlock' ) : '' ) );
				$parts   = array_merge( $parts, Registry::access_summaries( $agent ) );
				/* translators: %d: number */
				$parts[] = sprintf( __( 'max %d per changeset', 'nsol-airlock' ), $agent->max_items() );
				$access  = implode( ' · ', $parts );
				echo '<tr><td><strong>' . esc_html( $agent->name ) . '</strong><div class="airlock-muted"><code>' . esc_html( $agent->login() ) . '</code></div></td>';
				echo '<td>' . esc_html( $agent->policy_label() ) . '</td><td>' . esc_html( $access ) . '</td>';
				echo '<td>' . $this->status_badge( $agent->status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( $agent->last_seen_at ? $this->ago( $agent->last_seen_at ) : __( 'Never', 'nsol-airlock' ) ) . '</td><td class="airlock-agent-actions">';
				if ( Agent::STATUS_REVOKED !== $agent->status ) {
					if ( $agent->is_active() ) {
						$this->agent_button( $agent, 'pause', __( 'Pause', 'nsol-airlock' ) );
					} else {
						$this->agent_button( $agent, 'resume', __( 'Resume', 'nsol-airlock' ) );
					}
					$this->agent_button( $agent, 'rotate', __( 'New credentials', 'nsol-airlock' ), __( 'The current credentials stop working immediately. Continue?', 'nsol-airlock' ) );
					$this->agent_button( $agent, 'revoke', __( 'Revoke', 'nsol-airlock' ), __( 'Revoking is permanent: the agent loses access for good. Its history stays in the audit log. Continue?', 'nsol-airlock' ) );
					echo '<details><summary>' . esc_html__( 'Edit policy', 'nsol-airlock' ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					wp_nonce_field( 'airlock_agent_policy_' . $agent->id );
					echo '<input type="hidden" name="action" value="airlock_agent_policy"><input type="hidden" name="agent" value="' . (int) $agent->id . '">';
					$this->policy_fields( $agent->policy, $agent->settings, 'p' . $agent->id );
					submit_button( __( 'Save policy', 'nsol-airlock' ), 'small', '', false );
					echo '</form></details>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<div class="airlock-card"><h2>' . esc_html( $agents ? __( 'Add another agent', 'nsol-airlock' ) : __( 'Connect your first AI agent', 'nsol-airlock' ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Each agent gets its own low-privilege account and credentials. Use one agent per tool (for example "Claude content bot" and "n8n SEO workflow") so you can see who did what and pause them separately.', 'nsol-airlock' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'airlock_agent_create' );
		echo '<input type="hidden" name="action" value="airlock_agent_create">';
		echo '<p><label for="airlock-agent-name"><strong>' . esc_html__( 'Name', 'nsol-airlock' ) . '</strong></label><br><input id="airlock-agent-name" class="regular-text" name="name" required placeholder="' . esc_attr__( 'e.g. Claude content assistant', 'nsol-airlock' ) . '"></p>';
		$this->policy_fields( 'review_all', Agent::default_settings(), 'new' );
		submit_button( __( 'Create agent & show credentials', 'nsol-airlock' ) );
		echo '</form></div></div>';
	}

	/**
	 * Audit log page.
	 */
	public function page_audit(): void {
		$this->guard();
		$this->header( __( 'Audit log', 'nsol-airlock' ) );
		echo '<p>' . esc_html__( 'Every agent proposal and every human decision. Entries are hash-chained, so editing or deleting one in the middle is detectable.', 'nsol-airlock' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'airlock_audit_verify' );
		echo '<input type="hidden" name="action" value="airlock_audit_verify">';
		submit_button( __( 'Verify integrity', 'nsol-airlock' ), 'secondary', '', false );
		echo '</form>';

		$rows = AuditLog::latest( 300 );
		if ( ! $rows ) {
			echo '<p class="airlock-empty">' . esc_html__( 'Nothing has happened yet.', 'nsol-airlock' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped airlock-table"><thead><tr><th>' . esc_html__( 'When (UTC)', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Who', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Event', 'nsol-airlock' ) . '</th><th>' . esc_html__( 'Details', 'nsol-airlock' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$cs = (int) $row['changeset_id'];
			printf(
				'<tr><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s%s</td></tr>',
				esc_html( $row['created_at'] ),
				esc_html( $this->actor_label( $row ) ),
				esc_html( $row['event'] ),
				esc_html( (string) $row['message'] ),
				$cs ? ' <a href="' . esc_url( admin_url( 'admin.php?page=airlock&changeset=' . $cs ) ) . '">#' . (int) $cs . '</a>' : ''
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Settings page.
	 */
	public function page_settings(): void {
		$this->guard( true );
		$s = Settings::all();
		$this->header( __( 'Settings', 'nsol-airlock' ) );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'airlock_settings' );
		echo '<input type="hidden" name="action" value="airlock_settings"><table class="form-table" role="presentation">';
		printf( '<tr><th>%s</th><td><label><input type="checkbox" name="kill_switch" value="1" %s> %s</label><p class="description">%s</p></td></tr>', esc_html__( 'Kill switch', 'nsol-airlock' ), checked( ! empty( $s['kill_switch'] ), true, false ), esc_html__( 'Pause all agents', 'nsol-airlock' ), esc_html__( 'Agents cannot read or propose anything while this is on.', 'nsol-airlock' ) );
		printf( '<tr><th><label for="airlock-email">%s</label></th><td><input id="airlock-email" type="email" class="regular-text" name="notify_email" value="%s"><p class="description">%s</p></td></tr>', esc_html__( 'Review notifications', 'nsol-airlock' ), esc_attr( (string) $s['notify_email'] ), esc_html__( 'Email when an agent submits changes. Leave empty for no email.', 'nsol-airlock' ) );
		printf( '<tr><th><label for="airlock-rate">%s</label></th><td><input id="airlock-rate" type="number" min="5" max="1000" name="rate_limit" value="%d"> %s</td></tr>', esc_html__( 'Rate limit', 'nsol-airlock' ), (int) $s['rate_limit'], esc_html__( 'calls per agent per minute', 'nsol-airlock' ) );
		printf( '<tr><th><label for="airlock-expiry">%s</label></th><td><input id="airlock-expiry" type="number" min="1" max="90" name="open_expiry_days" value="%d"> %s</td></tr>', esc_html__( 'Expire unsubmitted changesets after', 'nsol-airlock' ), (int) $s['open_expiry_days'], esc_html__( 'days', 'nsol-airlock' ) );
		printf( '<tr><th><label for="airlock-retention">%s</label></th><td><input id="airlock-retention" type="number" min="7" max="3650" name="retention_days" value="%d"> %s</td></tr>', esc_html__( 'Keep audit log for', 'nsol-airlock' ), (int) $s['retention_days'], esc_html__( 'days', 'nsol-airlock' ) );
		echo '</table>';
		submit_button();
		echo '</form></div>';
	}

	/* ---------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------- */

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Every handler calls verify() (capability + check_admin_referer) before reading input.

	/**
	 * Review actions on a changeset.
	 */
	public function handle_review(): void {
		$cs_id = isset( $_POST['changeset'] ) ? absint( $_POST['changeset'] ) : 0;
		$this->verify( 'airlock_review_' . $cs_id );
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$user = get_current_user_id();
		$note = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		$decisions = array();
		if ( isset( $_POST['decision'] ) && is_array( $_POST['decision'] ) ) {
			foreach ( wp_unslash( $_POST['decision'] ) as $item_id => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per element.
				$decisions[ absint( $item_id ) ] = sanitize_key( (string) $value );
			}
		}
		if ( in_array( $op, array( 'save', 'apply', 'force', 'note' ), true ) && $decisions ) {
			ChangesetService::decide_items( $cs_id, $decisions );
		}

		$msg = '';
		switch ( $op ) {
			case 'save':
				$msg = __( 'Decisions saved.', 'nsol-airlock' );
				break;
			case 'apply':
			case 'apply_all':
			case 'force':
				$r   = ChangesetService::apply( $cs_id, $user, 'apply_all' === $op, 'force' === $op );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : sprintf(
					/* translators: 1: applied, 2: conflicts, 3: failed */
					__( 'Applied %1$d change(s). Conflicts: %2$d. Failed: %3$d.', 'nsol-airlock' ),
					$r['applied'],
					$r['conflicts'],
					$r['failed']
				);
				break;
			case 'note':
				if ( '' !== $note ) {
					ChangesetService::set_note( $cs_id, $note );
				}
				$msg = __( 'Note saved. The agent can read it with airlock/get-changeset-status.', 'nsol-airlock' );
				break;
			case 'reject':
				$r   = ChangesetService::reject( $cs_id, $user, $note );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : __( 'Remaining changes rejected.', 'nsol-airlock' );
				break;
			case 'rollback_selected':
			case 'rollback_all':
				$ids = 'rollback_selected' === $op && isset( $_POST['rollback_items'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['rollback_items'] ) ) : array();
				if ( 'rollback_selected' === $op && ! $ids ) {
					$msg = __( 'Select at least one change to roll back.', 'nsol-airlock' );
					break;
				}
				$r   = ChangesetService::rollback( $cs_id, $user, $ids );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : trim(
					sprintf(
						/* translators: 1: reverted, 2: conflicts */
						__( 'Rolled back %1$d change(s). Skipped because edited since: %2$d.', 'nsol-airlock' ),
						$r['reverted'],
						$r['conflicts']
					) . ' ' . implode( ' ', $r['messages'] )
				);
				break;
		}
		$this->redirect( admin_url( 'admin.php?page=airlock&changeset=' . $cs_id ), $msg );
	}

	/**
	 * Creates an agent.
	 */
	public function handle_agent_create(): void {
		$this->verify( 'airlock_agent_create', true );
		$name   = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$policy = isset( $_POST['new_policy'] ) ? sanitize_key( wp_unslash( $_POST['new_policy'] ) ) : 'review_all';
		$result = AgentRepository::create( $name, $policy, $this->posted_settings( 'new' ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$this->redirect( admin_url( 'admin.php?page=airlock-agents' ), $result->get_error_message(), 'error' );
		}
		$this->stash_credentials( $result['agent'], $result['password'] );
		$this->redirect( admin_url( 'admin.php?page=airlock-agents' ), __( 'Agent created.', 'nsol-airlock' ) );
	}

	/**
	 * Pause, resume, revoke, rotate.
	 */
	public function handle_agent_action(): void {
		$id = isset( $_POST['agent'] ) ? absint( $_POST['agent'] ) : 0;
		$this->verify( 'airlock_agent_action_' . $id, true );
		$agent = AgentRepository::find( $id );
		$op    = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$url   = admin_url( 'admin.php?page=airlock-agents' );
		if ( ! $agent ) {
			$this->redirect( $url, __( 'Agent not found.', 'nsol-airlock' ), 'error' );
		}
		switch ( $op ) {
			case 'pause':
				AgentRepository::set_status( $agent, Agent::STATUS_PAUSED );
				$this->redirect( $url, __( 'Agent paused.', 'nsol-airlock' ) );
				break;
			case 'resume':
				AgentRepository::set_status( $agent, Agent::STATUS_ACTIVE );
				$this->redirect( $url, __( 'Agent resumed.', 'nsol-airlock' ) );
				break;
			case 'revoke':
				AgentRepository::set_status( $agent, Agent::STATUS_REVOKED );
				$this->redirect( $url, __( 'Agent revoked.', 'nsol-airlock' ) );
				break;
			case 'rotate':
				$password = AgentRepository::rotate_password( $agent );
				if ( is_wp_error( $password ) ) {
					$this->redirect( $url, $password->get_error_message(), 'error' );
				}
				$this->stash_credentials( $agent, $password );
				$this->redirect( $url, __( 'New credentials issued.', 'nsol-airlock' ) );
		}
		$this->redirect( $url, '' );
	}

	/**
	 * Saves an agent's policy.
	 */
	public function handle_agent_policy(): void {
		$id = isset( $_POST['agent'] ) ? absint( $_POST['agent'] ) : 0;
		$this->verify( 'airlock_agent_policy_' . $id, true );
		$agent = AgentRepository::find( $id );
		if ( $agent ) {
			$policy = isset( $_POST[ 'p' . $id . '_policy' ] ) ? sanitize_key( wp_unslash( $_POST[ 'p' . $id . '_policy' ] ) ) : $agent->policy;
			AgentRepository::update_policy( $agent, $policy, $this->posted_settings( 'p' . $id ) );
		}
		$this->redirect( admin_url( 'admin.php?page=airlock-agents' ), __( 'Policy saved.', 'nsol-airlock' ) );
	}

	/**
	 * Saves settings.
	 */
	public function handle_settings(): void {
		$this->verify( 'airlock_settings', true );
		$before = (bool) Settings::get( 'kill_switch' );
		Settings::save(
			array(
				'kill_switch'      => ! empty( $_POST['kill_switch'] ),
				'notify_email'     => isset( $_POST['notify_email'] ) ? sanitize_email( wp_unslash( $_POST['notify_email'] ) ) : '',
				'rate_limit'       => isset( $_POST['rate_limit'] ) ? absint( $_POST['rate_limit'] ) : 60,
				'open_expiry_days' => isset( $_POST['open_expiry_days'] ) ? absint( $_POST['open_expiry_days'] ) : 7,
				'retention_days'   => isset( $_POST['retention_days'] ) ? absint( $_POST['retention_days'] ) : 90,
			)
		);
		$after = (bool) Settings::get( 'kill_switch' );
		if ( $before !== $after ) {
			AuditLog::record( $after ? 'kill_switch.on' : 'kill_switch.off', $after ? 'All agents paused' : 'Agents resumed' );
		}
		AuditLog::record( 'settings.saved', 'Settings saved' );
		$this->redirect( admin_url( 'admin.php?page=airlock-settings' ), __( 'Settings saved.', 'nsol-airlock' ) );
	}

	/**
	 * Quick kill-switch toggle from the banner.
	 */
	public function handle_kill_switch(): void {
		$on = ! empty( $_POST['on'] );
		// Reviewers may pause agents in an emergency; only managers may resume them.
		$this->verify( 'airlock_kill_switch', ! $on );
		Settings::set_kill_switch( $on );
		AuditLog::record( $on ? 'kill_switch.on' : 'kill_switch.off', $on ? 'All agents paused' : 'Agents resumed' );
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=airlock' );
		$this->redirect( $back, $on ? __( 'All agents are paused.', 'nsol-airlock' ) : __( 'Agents resumed.', 'nsol-airlock' ) );
	}

	/**
	 * Verifies the audit chain.
	 */
	public function handle_audit_verify(): void {
		$this->verify( 'airlock_audit_verify' );
		$r = AuditLog::verify();
		$this->redirect(
			admin_url( 'admin.php?page=airlock-audit' ),
			$r['ok']
				/* translators: %d: entries */
				? sprintf( __( 'Integrity verified: %d entries, chain intact.', 'nsol-airlock' ), $r['checked'] )
				/* translators: %d: entry id */
				: sprintf( __( 'Integrity check FAILED at entry #%d. The log was modified outside Airlock.', 'nsol-airlock' ), $r['broken_at'] ),
			$r['ok'] ? 'success' : 'error'
		);
	}

	// phpcs:enable WordPress.Security.NonceVerification.Missing

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * One informational line when Elementor, WooCommerce or classic menus are in use and no extension handles them.
	 * Nothing in the free plugin is locked; this only says what the add-on covers.
	 */
	private function pro_note(): void {
		if ( Registry::all() ) {
			return;
		}
		$found = array();
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			$found[] = 'Elementor';
		}
		if ( class_exists( 'WooCommerce' ) ) {
			$found[] = 'WooCommerce';
		}
		if ( ! $found ) {
			return;
		}
		/**
		 * Filters the "learn more" link for the NSOL Airlock Pro add-on. Empty hides the link.
		 *
		 * @param string $url URL.
		 */
		$url = (string) apply_filters( 'airlock_pro_url', AIRLOCK_PRO_URL );
		/* translators: %s: plugin names, e.g. "Elementor and WooCommerce" */
		$text = sprintf( __( 'This site uses %s. Agents can already propose post, page and SEO changes. The NSOL Airlock Pro add-on lets them also propose Elementor layouts, WooCommerce products, menus and site settings, with the same review, preview and rollback.', 'nsol-airlock' ), implode( ' ' . __( 'and', 'nsol-airlock' ) . ' ', $found ) );
		echo '<p class="airlock-pro-note description">' . esc_html( $text ) . ( $url ? ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'nsol-airlock' ) . '</a>' : '' ) . '</p>';
	}

	/**
	 * Page header with notices and kill-switch banner.
	 *
	 * @param string $title Title.
	 */
	private function header( string $title ): void {
		echo '<div class="wrap airlock"><h1>' . esc_html( $title ) . '</h1>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only notice after redirect.
		if ( isset( $_GET['airlock_msg'] ) ) {
			$type = isset( $_GET['airlock_type'] ) && 'error' === $_GET['airlock_type'] ? 'error' : 'success';
			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['airlock_msg'] ) ) ) . '</p></div>';
		}
		// phpcs:enable
		$on = (bool) Settings::get( 'kill_switch' );
		echo '<form class="airlock-kill ' . ( $on ? 'is-on' : '' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'airlock_kill_switch' );
		echo '<input type="hidden" name="action" value="airlock_kill_switch"><input type="hidden" name="on" value="' . ( $on ? '0' : '1' ) . '">';
		if ( $on ) {
			echo '<span>⏸ ' . esc_html__( 'Kill switch is ON: all agents are paused.', 'nsol-airlock' ) . '</span>';
			if ( current_user_can( self::manage_capability() ) ) {
				echo ' <button class="button button-small">' . esc_html__( 'Resume agents', 'nsol-airlock' ) . '</button>';
			}
		} else {
			echo '<button class="button button-small airlock-danger">' . esc_html__( 'Pause all agents', 'nsol-airlock' ) . '</button>';
		}
		echo '</form>';
	}

	/**
	 * Empty states.
	 *
	 * @param string $view View key.
	 */
	private function empty_state( string $view ): void {
		$has_agents = (bool) AgentRepository::all();
		echo '<div class="airlock-empty">';
		if ( ! $has_agents && current_user_can( self::manage_capability() ) ) {
			echo '<h2>' . esc_html__( 'No agents connected yet', 'nsol-airlock' ) . '</h2><p>' . esc_html__( 'Connect Claude, ChatGPT, Cursor or any MCP client. Everything it changes will land here for you to review first.', 'nsol-airlock' ) . '</p>';
			echo '<a class="button button-primary button-hero" href="' . esc_url( admin_url( 'admin.php?page=airlock-agents' ) ) . '">' . esc_html__( 'Connect your first agent', 'nsol-airlock' ) . '</a>';
		} elseif ( 'review' === $view ) {
			echo '<h2>' . esc_html__( 'All clear', 'nsol-airlock' ) . '</h2><p>' . esc_html__( 'Nothing is waiting for review. Try asking your agent: "Using Airlock, suggest better SEO descriptions for my five newest posts."', 'nsol-airlock' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'nsol-airlock' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Diff markup for one item.
	 *
	 * @param array<string, mixed> $item Item.
	 */
	private function diff_html( array $item ): string {
		if ( 'post' !== $item['target_type'] ) {
			$handler = Registry::get( (string) $item['target_type'] );
			return $handler ? $handler->details( $item ) : '';
		}
		if ( 'create' === $item['operation'] ) {
			$data = (array) json_decode( (string) $item['after_value'], true );
			$out  = '<table class="airlock-create"><tbody>';
			foreach ( array( 'title', 'status', 'excerpt' ) as $f ) {
				if ( ! empty( $data[ $f ] ) ) {
					$out .= '<tr><th>' . esc_html( PostTarget::labels()[ $f ] ) . '</th><td>' . esc_html( (string) $data[ $f ] ) . '</td></tr>';
				}
			}
			$out .= '</tbody></table>';
			if ( ! empty( $data['content'] ) ) {
				$out .= '<details open><summary>' . esc_html__( 'Content', 'nsol-airlock' ) . '</summary><div class="airlock-render">' . wp_kses_post( wpautop( (string) $data['content'] ) ) . '</div></details>';
			}
			return $out;
		}
		$diff = wp_text_diff(
			(string) $item['before_value'],
			(string) $item['after_value'],
			array(
				'title_left'      => __( 'Before', 'nsol-airlock' ),
				'title_right'     => __( 'Proposed', 'nsol-airlock' ),
				'show_split_view' => true,
			)
		);
		if ( ! $diff ) {
			return '<p class="airlock-muted">' . esc_html__( 'No visible difference (whitespace only).', 'nsol-airlock' ) . '</p>';
		}
		return '<div class="airlock-diff">' . $diff . '</div>';
	}

	/**
	 * Policy form fields.
	 *
	 * @param string               $policy   Current preset.
	 * @param array<string, mixed> $settings Current settings.
	 * @param string               $prefix   Field name prefix.
	 */
	private function policy_fields( string $policy, array $settings, string $prefix ): void {
		echo '<fieldset class="airlock-policy"><legend><strong>' . esc_html__( 'Policy', 'nsol-airlock' ) . '</strong></legend>';
		foreach ( Agent::presets() as $key => $preset ) {
			printf( '<label class="airlock-preset"><input type="radio" name="%s_policy" value="%s" %s> <strong>%s</strong> <span class="airlock-muted">%s</span></label>', esc_attr( $prefix ), esc_attr( $key ), checked( $policy, $key, false ), esc_html( $preset['label'] ), esc_html( $preset['description'] ) );
		}
		echo '<p><strong>' . esc_html__( 'Content it may work on:', 'nsol-airlock' ) . '</strong> ';
		foreach ( Agent::eligible_post_types() as $slug => $label ) {
			printf( '<label><input type="checkbox" name="%s_post_types[]" value="%s" %s> %s</label> ', esc_attr( $prefix ), esc_attr( $slug ), checked( in_array( $slug, (array) $settings['post_types'], true ), true, false ), esc_html( $label ) );
		}
		echo '</p><p>';
		printf( '<label><input type="checkbox" name="%s_allow_create" value="1" %s> %s</label><br>', esc_attr( $prefix ), checked( ! empty( $settings['allow_create'] ), true, false ), esc_html__( 'May propose new posts', 'nsol-airlock' ) );
		printf( '<label><input type="checkbox" name="%s_allow_publish" value="1" %s> %s</label><br>', esc_attr( $prefix ), checked( ! empty( $settings['allow_publish'] ), true, false ), esc_html__( 'May propose publishing or unpublishing (still needs your approval)', 'nsol-airlock' ) );
		printf( '<label>%s <input type="number" min="1" max="200" name="%s_max_items" value="%d" class="small-text"></label>', esc_html__( 'Max changes per changeset', 'nsol-airlock' ), esc_attr( $prefix ), (int) $settings['max_items'] );
		foreach ( Registry::policy_fields() as $key => $def ) {
			$value = $settings[ $key ] ?? ( $def['default'] ?? '' );
			$name  = $prefix . '_' . $key;
			echo '<br>';
			switch ( $def['type'] ?? 'checkbox' ) {
				case 'select':
					printf( '<label>%s <select name="%s">', esc_html( (string) $def['label'] ), esc_attr( $name ) );
					foreach ( (array) ( $def['options'] ?? array() ) as $opt => $opt_label ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $opt ), selected( (string) $value, (string) $opt, false ), esc_html( (string) $opt_label ) );
					}
					echo '</select></label>';
					break;
				case 'number':
					printf( '<label>%s <input type="number" name="%s" value="%d" min="%d" max="%d" class="small-text">%s</label>', esc_html( (string) $def['label'] ), esc_attr( $name ), (int) $value, (int) ( $def['min'] ?? 0 ), (int) ( $def['max'] ?? 1000000 ), esc_html( (string) ( $def['suffix'] ?? '' ) ) );
					break;
				default:
					printf( '<label><input type="checkbox" name="%s" value="1" %s> %s</label>', esc_attr( $name ), checked( ! empty( $value ), true, false ), esc_html( (string) $def['label'] ) );
			}
		}
		echo '</p></fieldset>';
	}

	/**
	 * Reads posted policy settings.
	 *
	 * @param string $prefix Field prefix.
	 * @return array<string, mixed>
	 */
	private function posted_settings( string $prefix ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the calling handler.
		$settings = array(
			'post_types'    => isset( $_POST[ $prefix . '_post_types' ] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $prefix . '_post_types' ] ) ) : array(),
			'allow_create'  => ! empty( $_POST[ $prefix . '_allow_create' ] ),
			'allow_publish' => ! empty( $_POST[ $prefix . '_allow_publish' ] ),
			'max_items'     => isset( $_POST[ $prefix . '_max_items' ] ) ? absint( $_POST[ $prefix . '_max_items' ] ) : 25,
		);
		foreach ( Registry::policy_fields() as $key => $def ) {
			$raw              = isset( $_POST[ $prefix . '_' . $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $prefix . '_' . $key ] ) ) : '';
			$settings[ $key ] = Registry::sanitize_policy_value( $def, $raw );
		}
		return $settings;
		// phpcs:enable
	}

	/**
	 * Keeps new credentials for one page view.
	 *
	 * @param Agent  $agent    Agent.
	 * @param string $password Application password.
	 */
	private function stash_credentials( Agent $agent, string $password ): void {
		set_transient(
			'airlock_cred_' . get_current_user_id(),
			array(
				'name'     => $agent->name,
				'login'    => $agent->login(),
				'password' => $password,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Shows credentials once, with ready-made client configs.
	 *
	 * @param array<string, string> $cred Credentials.
	 */
	private function render_credentials( array $cred ): void {
		$endpoint = \Airlock\Mcp\ServerRegistrar::endpoint();
		$config   = array(
			'mcpServers' => array(
				'wordpress-airlock' => array(
					'command' => 'npx',
					'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
					'env'     => array(
						'WP_API_URL'      => $endpoint,
						'WP_API_USERNAME' => $cred['login'],
						'WP_API_PASSWORD' => $cred['password'],
					),
				),
			),
		);
		echo '<div class="airlock-card airlock-cred"><h2>' . esc_html( sprintf( /* translators: %s: agent name */ __( 'Connect "%s"', 'nsol-airlock' ), $cred['name'] ) ) . '</h2>';
		echo '<p class="airlock-warn">' . esc_html__( 'Copy these now. The password is shown only once; issue new credentials if you lose it.', 'nsol-airlock' ) . '</p>';
		echo '<table class="form-table"><tr><th>' . esc_html__( 'MCP endpoint', 'nsol-airlock' ) . '</th><td><code>' . esc_html( $endpoint ) . '</code></td></tr>';
		echo '<tr><th>' . esc_html__( 'Username', 'nsol-airlock' ) . '</th><td><code>' . esc_html( $cred['login'] ) . '</code></td></tr>';
		echo '<tr><th>' . esc_html__( 'Application password', 'nsol-airlock' ) . '</th><td><code>' . esc_html( $cred['password'] ) . '</code></td></tr></table>';
		echo '<h3>' . esc_html__( 'Claude Desktop, Cursor, VS Code (MCP JSON config)', 'nsol-airlock' ) . '</h3>';
		echo '<textarea class="large-text code" rows="14" readonly onclick="this.select()">' . esc_textarea( (string) wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</textarea>';
		echo '<h3>' . esc_html__( 'Claude Code / local WP-CLI (STDIO)', 'nsol-airlock' ) . '</h3>';
		echo '<textarea class="large-text code" rows="2" readonly onclick="this.select()">' . esc_textarea( sprintf( 'claude mcp add wordpress-airlock -- wp --path=%s mcp-adapter serve --server=airlock --user=%s', ABSPATH, $cred['login'] ) ) . '</textarea>';
		echo '<p>' . esc_html__( 'Then ask your agent: "Call airlock/get-capabilities, then suggest improvements to my newest post."', 'nsol-airlock' ) . '</p></div>';
	}

	/**
	 * One small agent action form.
	 *
	 * @param Agent  $agent   Agent.
	 * @param string $op      Operation.
	 * @param string $label   Label.
	 * @param string $confirm Confirmation text.
	 */
	private function agent_button( Agent $agent, string $op, string $label, string $confirm = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="airlock-inline"' . ( $confirm ? ' onsubmit="return confirm(\'' . esc_js( $confirm ) . '\')"' : '' ) . '>';
		wp_nonce_field( 'airlock_agent_action_' . $agent->id );
		echo '<input type="hidden" name="action" value="airlock_agent_action"><input type="hidden" name="agent" value="' . (int) $agent->id . '"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		echo '<button class="button button-small' . ( 'revoke' === $op ? ' airlock-danger' : '' ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * Status badge.
	 *
	 * @param string $status Status.
	 */
	private function status_badge( string $status ): string {
		$labels = Repo::status_labels() + array(
			'active'  => __( 'Active', 'nsol-airlock' ),
			'paused'  => __( 'Paused', 'nsol-airlock' ),
			'revoked' => __( 'Revoked', 'nsol-airlock' ),
		);
		return '<span class="airlock-badge airlock-badge--' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Item status badge.
	 *
	 * @param string $status Status.
	 */
	private function item_badge( string $status ): string {
		$labels = array(
			'pending'  => __( 'Undecided', 'nsol-airlock' ),
			'approved' => __( 'Approved', 'nsol-airlock' ),
			'rejected' => __( 'Rejected', 'nsol-airlock' ),
			'applied'  => __( 'Live', 'nsol-airlock' ),
			'conflict' => __( 'Conflict', 'nsol-airlock' ),
			'failed'   => __( 'Failed', 'nsol-airlock' ),
			'reverted' => __( 'Rolled back', 'nsol-airlock' ),
		);
		return '<span class="airlock-badge airlock-badge--item-' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Risk badge.
	 *
	 * @param int  $risk Score.
	 * @param bool $open Not scored yet.
	 */
	private function risk_badge( int $risk, bool $open ): string {
		if ( $open ) {
			return '<span class="airlock-muted">—</span>';
		}
		$label = ChangesetService::risk_label( $risk );
		$names = array(
			'low'    => __( 'Low', 'nsol-airlock' ),
			'medium' => __( 'Medium', 'nsol-airlock' ),
			'high'   => __( 'High', 'nsol-airlock' ),
		);
		return '<span class="airlock-risk airlock-risk--' . esc_attr( $label ) . '">' . esc_html( $names[ $label ] ) . '</span>';
	}

	/**
	 * Actor label for audit rows.
	 *
	 * @param array<string, mixed> $row Audit row.
	 */
	private function actor_label( array $row ): string {
		if ( 'agent' === $row['actor_type'] ) {
			$agent = AgentRepository::find( (int) $row['actor_id'] );
			return '🤖 ' . ( $agent ? $agent->name : '#' . (int) $row['actor_id'] );
		}
		if ( 'user' === $row['actor_type'] ) {
			$user = get_userdata( (int) $row['actor_id'] );
			return $user ? $user->display_name : '#' . (int) $row['actor_id'];
		}
		return __( 'System', 'nsol-airlock' );
	}

	/**
	 * "5 minutes ago" from a GMT datetime.
	 *
	 * @param string $gmt Datetime.
	 */
	private function ago( string $gmt ): string {
		$ts = strtotime( $gmt . ' UTC' );
		/* translators: %s: human time difference */
		return $ts ? sprintf( __( '%s ago', 'nsol-airlock' ), human_time_diff( $ts ) ) : '';
	}

	/**
	 * Stops users without the capability.
	 *
	 * @param bool $manage Needs the manage capability instead of the review one.
	 */
	private function guard( bool $manage = false ): void {
		if ( ! current_user_can( $manage ? self::manage_capability() : self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to use Airlock.', 'nsol-airlock' ), 403 );
		}
	}

	/**
	 * Nonce + capability check for handlers.
	 *
	 * @param string $action Nonce action.
	 * @param bool   $manage Needs the manage capability.
	 */
	private function verify( string $action, bool $manage = false ): void {
		$this->guard( $manage );
		check_admin_referer( $action );
	}

	/**
	 * Redirects back with a message.
	 *
	 * @param string $url  Target.
	 * @param string $msg  Message.
	 * @param string $type success|error.
	 * @return never
	 */
	private function redirect( string $url, string $msg, string $type = 'success' ) {
		$url = remove_query_arg( array( 'airlock_msg', 'airlock_type' ), $url );
		if ( '' !== $msg ) {
			$url = add_query_arg(
				array(
					'airlock_msg'  => rawurlencode( $msg ),
					'airlock_type' => $type,
				),
				$url
			);
		}
		wp_safe_redirect( $url );
		exit;
	}
}
