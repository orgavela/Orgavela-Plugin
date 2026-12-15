<?php
/**
 * What the event services need to know about WordPress posts.
 *
 * @package UOP
 */

namespace UOP\Application\Event;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Kept apart from the services so that they decide without asking WordPress themselves. */
interface EventPosts {
	/**
	 * Tell whether the post exists and is an event that is not on its way to deletion.
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	public function is_event( int $post_id ): bool;
}
