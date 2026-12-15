<?php
/**
 * Which organization an event belongs to.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use UOP\Core\PublicId;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress asks about a post by its number alone: may this account edit post 17? The REST interface asks
 * about an event by its public id alone. The organization is not part of either question, so it is looked up
 * here first. Everything after that is asked with the organization, through EventRepository. This class
 * reads which event belongs where and decides nothing.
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

	/**
	 * Find an event by its public id, in whatever organization it is.
	 *
	 * @param PublicId $event Public id of the event.
	 * @return array{organization: int, post: int}|null Internal key of the organization and post of the event, or null when there is no such event.
	 */
	public function locate( PublicId $event ): ?array {
		$rows = $this->db->rows(
			'SELECT organization_id, event_post_id FROM %i WHERE public_id = %b LIMIT 1',
			array( $this->prefix . 'event_settings', $event->to_binary() )
		);
		return $rows ? array(
			'organization' => (int) $rows[0]['organization_id'],
			'post'         => (int) $rows[0]['event_post_id'],
		) : null;
	}

	/**
	 * List the organizations that have events.
	 *
	 * @return list<int> Internal keys.
	 */
	public function organizations(): array {
		return array_map( 'intval', array_column( $this->db->rows( 'SELECT DISTINCT organization_id FROM %i ORDER BY organization_id ASC', array( $this->prefix . 'event_settings' ) ), 'organization_id' ) );
	}

	/**
	 * List the events of the given organizations.
	 *
	 * @param array $organizations Internal keys of organizations.
	 * @phpstan-param list<int> $organizations
	 * @return list<int> Posts of the events.
	 */
	public function events_of( array $organizations ): array {
		$posts = array();
		foreach ( array_unique( array_map( 'intval', $organizations ) ) as $organization ) {
			foreach ( $this->db->rows( 'SELECT event_post_id FROM %i WHERE organization_id = %d ORDER BY event_post_id ASC', array( $this->prefix . 'event_settings', $organization ) ) as $row ) {
				$posts[] = (int) $row['event_post_id'];
			}
		}
		return $posts;
	}

	/**
	 * List the events an account holds a responsibility for that is not revoked.
	 *
	 * Only where to look: whether a responsibility counts at this moment is decided by the permission check.
	 *
	 * @param int $user_id Account.
	 * @return list<int> Posts of events.
	 */
	public function assigned_to( int $user_id ): array {
		if ( $user_id < 1 ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT DISTINCT scope_id FROM %i WHERE user_id = %d AND scope_type = 'event' AND status = 'active' AND scope_id > 0 ORDER BY scope_id ASC LIMIT 1000",
			array( $this->prefix . 'actor_assignments', $user_id )
		);
		return array_map( 'intval', array_column( $rows, 'scope_id' ) );
	}
}
