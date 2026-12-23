<?php
/**
 * Shared policy for selecting and freezing public post content.
 *
 * @package CampaignBridge
 */

declare(strict_types=1);

namespace CampaignBridge\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Determines which public content can enter future email snapshots. */
final class Post_Source_Policy {
	/**
	 * List selectable public post types.
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	public static function available_types(): array {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return array_filter( $types, 'is_post_type_viewable' );
	}

	/**
	 * Resolve the saved selection, defaulting to all supported types.
	 *
	 * @return list<string>
	 */
	public static function allowed_types(): array {
		$available = array_keys( self::available_types() );
		$stored    = Storage::get_option( 'campaignbridge_included_post_types', null );
		if ( null === $stored ) {
			return $available;
		}
		// Older installations also stored the selection inside a named array.
		if ( is_array( $stored ) && isset( $stored['included_post_types'] ) ) {
			$stored = $stored['included_post_types'];
		}
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values( array_intersect( $available, array_filter( $stored, 'is_string' ) ) );
	}

	/**
	 * Check whether a post may be offered or newly captured.
	 *
	 * @param \WP_Post $post Source post.
	 */
	public static function permits( \WP_Post $post ): bool {
		return 'publish' === $post->post_status
			&& '' === $post->post_password
			&& is_post_publicly_viewable( $post )
			&& in_array( $post->post_type, self::allowed_types(), true );
	}
}
