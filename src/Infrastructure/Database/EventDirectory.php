<?php
/**
 * Which organization an event belongs to.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress asks about a post by its number alone: may this account edit post 17? The organization is
 * not part of the question, so it is looked up here first. Everything after that is asked with the
 * organization, through EventRepository. This class reads one column and decides nothing.
 */
final class EventDirectory {
	/**
	 * Bind the table of event settings.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Find the organization of an event.
	 *
	 * @param int $post_id Post of the event.
	 * @return int|null Internal key of the organization, or null when the post has no settings.
	 */
	public function organization_of( int $post_id ): ?int {
		if ( $post_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT organization_id FROM %i WHERE event_post_id = %d LIMIT 1',
			array( $this->prefix . 'event_settings', $post_id )
		);
		return $rows ? (int) $rows[0]['organization_id'] : null;
	}
}
