<?php
/**
 * Post fields an agent can change.
 *
 * @package Airlock
 */

namespace Airlock\Targets;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;

/**
 * Reads, cleans and writes the post fields Airlock governs.
 */
final class PostTarget {

	/**
	 * Core post columns by Airlock field name.
	 */
	private const CORE = array(
		'title'   => 'post_title',
		'content' => 'post_content',
		'excerpt' => 'post_excerpt',
		'slug'    => 'post_name',
		'status'  => 'post_status',
	);

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'title'           => __( 'Title', 'nsol-airlock' ),
			'content'         => __( 'Content', 'nsol-airlock' ),
			'excerpt'         => __( 'Excerpt', 'nsol-airlock' ),
			'slug'            => __( 'Slug (URL)', 'nsol-airlock' ),
			'status'          => __( 'Status', 'nsol-airlock' ),
			'seo_title'       => __( 'SEO title', 'nsol-airlock' ),
			'seo_description' => __( 'SEO meta description', 'nsol-airlock' ),
			'_post'           => __( 'New post', 'nsol-airlock' ),
		);
	}

	/**
	 * Fields an agent may propose for existing posts.
	 *
	 * @return string[]
	 */
	public static function fields(): array {
		$fields = array_keys( self::CORE );
		if ( self::seo_keys() ) {
			$fields[] = 'seo_title';
			$fields[] = 'seo_description';
		}
		return $fields;
	}

	/**
	 * Meta keys of the active SEO plugin.
	 *
	 * @return array{plugin: string, seo_title: string, seo_description: string}|null
	 */
	public static function seo_keys(): ?array {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return array(
				'plugin'          => 'yoast',
				'seo_title'       => '_yoast_wpseo_title',
				'seo_description' => '_yoast_wpseo_metadesc',
			);
		}
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return array(
				'plugin'          => 'rank-math',
				'seo_title'       => 'rank_math_title',
				'seo_description' => 'rank_math_description',
			);
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return array(
				'plugin'          => 'seopress',
				'seo_title'       => '_seopress_titles_title',
				'seo_description' => '_seopress_titles_desc',
			);
		}
		return null;
	}

	/**
	 * Whether a field is a meta field.
	 *
	 * @param string $field Field.
	 */
	public static function is_meta( string $field ): bool {
		return in_array( $field, array( 'seo_title', 'seo_description' ), true );
	}

	/**
	 * Current stored value of a field.
	 *
	 * @param WP_Post $post  Post.
	 * @param string  $field Field.
	 */
	public static function current( WP_Post $post, string $field ): string {
		if ( isset( self::CORE[ $field ] ) ) {
			return (string) $post->{self::CORE[ $field ]};
		}
		$keys = self::seo_keys();
		if ( $keys && isset( $keys[ $field ] ) ) {
			return (string) get_post_meta( $post->ID, $keys[ $field ], true );
		}
		return '';
	}

	/**
	 * Cleans a proposed value.
	 *
	 * @param string $field Field.
	 * @param mixed  $value Raw value.
	 * @return string|WP_Error
	 */
	public static function sanitize( string $field, $value ) {
		if ( ! is_scalar( $value ) ) {
			return new WP_Error( 'airlock_invalid_value', sprintf( 'The value for "%s" must be a string.', $field ) );
		}
		$value = str_replace( "\r\n", "\n", (string) $value );
		switch ( $field ) {
			case 'content':
			case 'excerpt':
				return wp_kses_post( $value );
			case 'slug':
				$slug = sanitize_title( $value );
				return '' === $slug ? new WP_Error( 'airlock_invalid_value', 'The slug is empty after cleaning.' ) : $slug;
			case 'status':
				$status = sanitize_key( $value );
				if ( ! in_array( $status, array( 'draft', 'pending', 'publish', 'private' ), true ) ) {
					return new WP_Error( 'airlock_invalid_value', 'Status must be one of: draft, pending, publish, private.' );
				}
				return $status;
			case 'title':
			case 'seo_title':
			case 'seo_description':
				return sanitize_text_field( $value );
		}
		return new WP_Error( 'airlock_unknown_field', sprintf( 'Unknown field "%s".', $field ) );
	}

	/**
	 * Whether the post is built with Elementor (its post_content is not the real layout).
	 *
	 * @param int $post_id Post id.
	 */
	public static function is_elementor( int $post_id ): bool {
		return 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );
	}

	/**
	 * Writes several fields of one post. Core fields are saved in one update (one revision).
	 *
	 * @param int                   $post_id Post id.
	 * @param array<string, string> $values  Field => value.
	 * @return true|WP_Error
	 */
	public static function write( int $post_id, array $values ) {
		$core = array();
		foreach ( $values as $field => $value ) {
			if ( isset( self::CORE[ $field ] ) ) {
				$core[ self::CORE[ $field ] ] = $value;
			}
		}
		if ( $core ) {
			$core['ID'] = $post_id;
			$result     = wp_update_post( wp_slash( $core ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		$keys = self::seo_keys();
		foreach ( $values as $field => $value ) {
			if ( self::is_meta( $field ) ) {
				if ( ! $keys ) {
					return new WP_Error( 'airlock_no_seo', 'No supported SEO plugin is active.' );
				}
				if ( '' === $value ) {
					delete_post_meta( $post_id, $keys[ $field ] );
				} else {
					update_post_meta( $post_id, $keys[ $field ], wp_slash( $value ) );
				}
			}
		}
		self::purge_caches( $post_id );
		return true;
	}

	/**
	 * Asks common page caches to forget a post.
	 *
	 * @param int $post_id Post id.
	 */
	public static function purge_caches( int $post_id ): void {
		clean_post_cache( $post_id );
		do_action( 'litespeed_purge_post', $post_id );
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
		}
		/**
		 * Fires after Airlock changed a post, so other caches can be cleared.
		 *
		 * @param int $post_id Post id.
		 */
		do_action( 'airlock_post_changed', $post_id );
	}

	/**
	 * Normalizes text for comparison.
	 *
	 * @param string $value Value.
	 */
	public static function normalize( string $value ): string {
		return trim( str_replace( "\r\n", "\n", $value ) );
	}
}
