<?php
/**
 * The dates of an event.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use UOP\Core\PublicId;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Each date is entered by hand and stored in UTC with the time zone of the event. There are no repeating rules. */
final class OccurrenceRepository {
	/**
	 * Most dates one event may have.
	 */
	public const MAX_PER_EVENT = 500;

	/**
	 * Bind the table of dates.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Store a date for an event. The caller holds the lock on the event of this organization.
	 *
	 * @param OrgScope         $scope   Organization.
	 * @param PublicId         $uuid    Public id of the new date.
	 * @param int              $post_id Post of the event.
	 * @param OccurrenceWindow $window  Start, end and time zone.
	 * @param string           $utc_now UTC timestamp.
	 * @throws InvalidArgumentException When the organization has no such active event in this time zone.
	 */
	public function create( OrgScope $scope, PublicId $uuid, int $post_id, OccurrenceWindow $window, string $utc_now ): void {
		$event = $this->db->rows(
			"SELECT event_post_id FROM %i WHERE organization_id = %d AND event_post_id = %d AND status = 'active' AND timezone = %s LIMIT 1",
			array( $this->prefix . 'event_settings', $scope->id, $post_id, $window->zone )
		);
		if ( ! $event ) {
			throw new InvalidArgumentException( 'A date needs an active event of the organization in the same time zone.' );
		}
		$this->db->execute(
			'INSERT INTO %i (public_id, organization_id, event_post_id, start_at, end_at, timezone, status, created_at, updated_at) VALUES (%b,%d,%d,%s,%s,%s,%s,%s,%s)',
			array( $this->prefix . 'event_occurrences', $uuid->to_binary(), $scope->id, $post_id, $window->start_utc(), $window->end_utc(), $window->zone, 'scheduled', $utc_now, $utc_now )
		);
	}

	/**
	 * Read one date.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the date.
	 * @return array<string, mixed>|null Null when the organization has no such date.
	 */
	public function find( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, event_post_id, start_at, end_at, timezone, status FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'event_occurrences', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read one date and keep its row locked until the transaction ends.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the date.
	 * @return array<string, mixed>|null Null when the organization has no such date.
	 */
	public function lock( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, event_post_id, start_at, end_at, timezone, status FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'event_occurrences', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Move a planned date.
	 *
	 * @param OrgScope         $scope   Organization.
	 * @param PublicId         $uuid    Public id of the date.
	 * @param OccurrenceWindow $window  New start and end, in the time zone the date has.
	 * @param string           $utc_now UTC timestamp.
	 * @return bool False when the date is not planned any more or has another time zone.
	 */
	public function reschedule( OrgScope $scope, PublicId $uuid, OccurrenceWindow $window, string $utc_now ): bool {
		return 1 === $this->db->execute(
			"UPDATE %i SET start_at = %s, end_at = %s, updated_at = %s WHERE organization_id = %d AND public_id = %b AND status = 'scheduled' AND timezone = %s",
			array( $this->prefix . 'event_occurrences', $window->start_utc(), $window->end_utc(), $utc_now, $scope->id, $uuid->to_binary(), $window->zone )
		);
	}

	/**
	 * Tell whether a registration names the date.
	 *
	 * @param OrgScope $scope Organization.
	 * @param int      $id    Internal key of the date.
	 * @return bool
	 */
	public function in_use( OrgScope $scope, int $id ): bool {
		return $id > 0 && array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND occurrence_id = %d LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $id )
		);
	}

	/**
	 * Delete one date.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the date.
	 * @return bool False when the organization has no such date.
	 */
	public function remove( OrgScope $scope, PublicId $uuid ): bool {
		return 1 === $this->db->execute(
			'DELETE FROM %i WHERE organization_id = %d AND public_id = %b',
			array( $this->prefix . 'event_occurrences', $scope->id, $uuid->to_binary() )
		);
	}

	/**
	 * Count the dates of an event.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return int
	 */
	public function count( OrgScope $scope, int $post_id ): int {
		$rows = $this->db->rows(
			'SELECT COUNT(id) AS dates FROM %i WHERE organization_id = %d AND event_post_id = %d',
			array( $this->prefix . 'event_occurrences', $scope->id, $post_id )
		);
		return (int) ( $rows[0]['dates'] ?? 0 );
	}

	/**
	 * Read one page of the dates of an event, earliest first.
	 *
	 * @param OrgScope    $scope       Organization.
	 * @param int         $post_id     Post of the event.
	 * @param string|null $after_start UTC start of the last date of the page before, or null for the first page.
	 * @param int         $after_id    Internal key of that date, or zero for the first page.
	 * @param int         $limit       Rows to read, at most 101.
	 * @return list<array<string, mixed>>
	 * @throws InvalidArgumentException For an invalid position.
	 */
	public function page( OrgScope $scope, int $post_id, ?string $after_start = null, int $after_id = 0, int $limit = 101 ): array {
		if ( $post_id < 1 || $after_id < 0 || ( null === $after_start && 0 !== $after_id )
			|| ( null !== $after_start && ( $after_id < 1 || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $after_start ) ) ) ) {
			throw new InvalidArgumentException( 'Invalid position in the list of dates.' );
		}
		$sql  = 'SELECT id, public_id, start_at, end_at, timezone, status FROM %i WHERE organization_id = %d AND event_post_id = %d';
		$args = array( $this->prefix . 'event_occurrences', $scope->id, $post_id );
		if ( null !== $after_start ) {
			$sql   .= ' AND (start_at > %s OR (start_at = %s AND id > %d))';
			$args[] = $after_start;
			$args[] = $after_start;
			$args[] = $after_id;
		}
		$sql   .= ' ORDER BY start_at ASC, id ASC LIMIT %d';
		$args[] = max( 1, min( 101, $limit ) );
		return $this->db->rows( $sql, $args );
	}
}
