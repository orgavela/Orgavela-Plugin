<?php
/**
 * Lets the managers change and delete the files they uploaded themselves.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\WordPress;

use UOP\Application\Policy\CapabilityRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The roles of the managers carry the right of WordPress to upload files (ADR 322 no. 2). With that right
 * alone WordPress lets an account add a picture and then neither describe it nor take it away again: both
 * need the right to write posts, which those roles do not have (second review of 0.3-G, T-04).
 *
 * For a file an account uploaded itself, WordPress is told here that the right to upload is enough to change
 * and to delete it, as long as the account holds one of those roles. Nothing changes for files of others, for
 * accounts without such a role, or for anything that is not a file of the media library.
 */
final class OwnUploads {
	/** Attach to WordPress. */
	public function register_hooks(): void {
		add_filter( 'map_meta_cap', array( $this, 'decide' ), 10, 4 );
	}

	/**
	 * Answer a question of WordPress about changing or deleting one file of the media library.
	 *
	 * @param mixed $caps    Rights WordPress requires so far.
	 * @param mixed $cap     The question as asked.
	 * @param mixed $user_id Account.
	 * @param mixed $args    What the question is about; for a post its number or the post itself comes first.
	 * @return mixed Rights to require.
	 */
	public function decide( $caps, $cap = '', $user_id = 0, $args = array() ) {
		if ( ! is_array( $caps ) || ! in_array( $cap, array( 'edit_post', 'delete_post' ), true ) || in_array( 'do_not_allow', $caps, true ) ) {
			return $caps;
		}
		if ( ! is_numeric( $user_id ) || (int) $user_id < 1 || ! is_array( $args ) || ! isset( $args[0] ) || ! ( is_numeric( $args[0] ) || $args[0] instanceof \WP_Post ) ) {
			return $caps;
		}
		$post = get_post( $args[0] instanceof \WP_Post ? $args[0] : (int) $args[0] );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || (int) $post->post_author !== (int) $user_id ) {
			return $caps;
		}
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return $caps;
		}
		// The roles listed there carry the right to upload and no other right of WordPress; M2RightsTest holds that.
		foreach ( array_keys( CapabilityRegistry::WORDPRESS_RIGHTS ) as $role ) {
			if ( in_array( 'uop_' . $role, $user->roles, true ) ) {
				return array( 'upload_files' );
			}
		}
		return $caps;
	}
}
