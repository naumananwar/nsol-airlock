<?php
/**
 * Signed preview links that show a changeset as if it were live.
 *
 * @package Airlock
 */

namespace Airlock\Preview;

defined( 'ABSPATH' ) || exit;

use Airlock\Changesets\ChangesetRepository;
use Airlock\Extensions\Registry;
use Airlock\Install\Installer;
use Airlock\Targets\PostTarget;

/**
 * Overlays proposed values on the front end for one request, without saving anything.
 */
final class Preview {

	private const TTL = 2 * DAY_IN_SECONDS;

	/**
	 * Proposed values: post_id => field => value.
	 *
	 * @var array<int, array<string, string>>
	 */
	private array $overlay = array();

	/**
	 * Open extension items by type.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private array $extension_items = array();

	/**
	 * Changeset being previewed.
	 *
	 * @var int
	 */
	private int $changeset_id = 0;

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		if ( is_admin() || ! isset( $_GET['airlock_preview'], $_GET['airlock_exp'], $_GET['airlock_sig'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed link, verified below.
			return;
		}
		add_action( 'init', array( $this, 'start' ), 1 );
	}

	/**
	 * Builds a signed preview URL for a post in a changeset.
	 *
	 * @param int $changeset_id Changeset.
	 * @param int $post_id      Post.
	 */
	public static function url( int $changeset_id, int $post_id ): string {
		$link = $post_id > 0 ? get_permalink( $post_id ) : home_url( '/' );
		if ( ! $link ) {
			return '';
		}
		$exp = time() + self::TTL;
		return add_query_arg(
			array(
				'airlock_preview' => $changeset_id,
				'airlock_exp'     => $exp,
				'airlock_sig'     => self::sign( $changeset_id, $exp ),
			),
			$link
		);
	}

	/**
	 * Verifies the link and installs the overlay filters.
	 */
	public function start(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Signed link.
		$cs_id = absint( wp_unslash( $_GET['airlock_preview'] ?? 0 ) );
		$exp   = absint( wp_unslash( $_GET['airlock_exp'] ?? 0 ) );
		$sig   = sanitize_text_field( wp_unslash( $_GET['airlock_sig'] ?? '' ) );
		// phpcs:enable

		if ( ! $cs_id || $exp < time() || ! hash_equals( self::sign( $cs_id, $exp ), $sig ) ) {
			return;
		}
		$cs = ChangesetRepository::find( $cs_id );
		if ( ! $cs || ! in_array( $cs['status'], array( ChangesetRepository::OPEN, ChangesetRepository::SUBMITTED, ChangesetRepository::PARTIALLY_APPLIED ), true ) ) {
			return;
		}
		foreach ( ChangesetRepository::items( $cs_id ) as $item ) {
			if ( ! in_array( $item['status'], array( 'pending', 'approved', 'conflict' ), true ) ) {
				continue;
			}
			if ( 'post' !== $item['target_type'] ) {
				$this->extension_items[ $item['target_type'] ][] = $item;
			} elseif ( 'update' === $item['operation'] && 'status' !== $item['field'] ) {
				$this->overlay[ (int) $item['target_id'] ][ $item['field'] ] = (string) $item['after_value'];
			}
		}
		if ( ! $this->overlay && ! $this->extension_items ) {
			return;
		}
		$this->changeset_id = $cs_id;

		nocache_headers();
		add_filter( 'the_posts', array( $this, 'overlay_posts' ), 99 );
		add_filter( 'get_post_metadata', array( $this, 'overlay_meta' ), 99, 4 );
		foreach ( $this->extension_items as $type => $type_items ) {
			$handler = Registry::get( (string) $type );
			if ( $handler && $handler->available() ) {
				$handler->preview( $type_items, $this );
			}
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_action( 'wp_footer', array( $this, 'banner' ) );
	}

	/**
	 * Lets extensions show a proposed post field (title, content, excerpt, slug) in this preview.
	 *
	 * @param int    $post_id Post.
	 * @param string $field   title|content|excerpt|slug.
	 * @param string $value   Value.
	 */
	public function overlay_post_field( int $post_id, string $field, string $value ): void {
		if ( in_array( $field, array( 'title', 'content', 'excerpt', 'slug' ), true ) ) {
			$this->overlay[ $post_id ][ $field ] = $value;
		}
	}

	/**
	 * Changeset being previewed.
	 */
	public function changeset_id(): int {
		return $this->changeset_id;
	}

	/**
	 * Replaces post fields with proposed values.
	 *
	 * @param \WP_Post[] $posts Posts.
	 * @return \WP_Post[]
	 */
	public function overlay_posts( $posts ) {
		$map = array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
			'slug'    => 'post_name',
		);
		foreach ( (array) $posts as $i => $post ) {
			if ( ! $post instanceof \WP_Post || empty( $this->overlay[ $post->ID ] ) ) {
				continue;
			}
			$copy = clone $post;
			foreach ( $this->overlay[ $post->ID ] as $field => $value ) {
				if ( isset( $map[ $field ] ) ) {
					$copy->{$map[ $field ]} = $value;
				}
			}
			$posts[ $i ] = $copy;
		}
		return $posts;
	}

	/**
	 * Replaces SEO meta with proposed values.
	 *
	 * @param mixed  $value    Short-circuit value.
	 * @param int    $post_id  Post.
	 * @param string $meta_key Key.
	 * @param bool   $single   Single.
	 * @return mixed
	 */
	public function overlay_meta( $value, $post_id, $meta_key, $single ) {
		$keys = PostTarget::seo_keys();
		if ( ! $keys || empty( $this->overlay[ (int) $post_id ] ) ) {
			return $value;
		}
		foreach ( array( 'seo_title', 'seo_description' ) as $field ) {
			if ( $meta_key === $keys[ $field ] && isset( $this->overlay[ (int) $post_id ][ $field ] ) ) {
				// get_metadata() unwraps index 0 when $single is true.
				return array( $this->overlay[ (int) $post_id ][ $field ] );
			}
		}
		return $value;
	}

	/**
	 * Shows that this is a preview.
	 */
	public function banner(): void {
		printf(
			'<div style="position:fixed;bottom:16px;left:50%%;transform:translateX(-50%%);z-index:999999;background:#1d2327;color:#fff;padding:10px 18px;border-radius:6px;font:14px/1.4 -apple-system,sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.3)">%s</div>',
			esc_html( sprintf( /* translators: %d: changeset id. */ __( 'Airlock preview of changeset #%d. These changes are not live.', 'nsol-airlock' ), $this->changeset_id ) )
		);
	}

	/**
	 * HMAC signature.
	 *
	 * @param int $changeset_id Changeset.
	 * @param int $exp          Expiry timestamp.
	 */
	private static function sign( int $changeset_id, int $exp ): string {
		return hash_hmac( 'sha256', 'preview|' . $changeset_id . '|' . $exp, (string) get_option( Installer::SECRET_OPTION, '' ) );
	}
}
