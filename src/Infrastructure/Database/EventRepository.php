<?php
/**
 * What the plugin stores for an event next to its WordPress post.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use UOP\Core\PublicId;
use UOP\Domain\Events\EventZone;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The post holds what visitors read; this table holds how the event is run: organization, time zone,
 * registration window and form. Nothing of it is kept as post meta.
 *
 * Whether an event is public is not stored here. It is the status of the post, which WordPress itself
 * enforces everywhere a post is shown. The column "visibility" of the table is written once with its
 * initial value and never read (roadmap 0.3-B, finding F3-11: one truth for "public").
 */
final class EventRepository {
	/**
	 * Columns read for an event.
	 */
	private const COLUMNS = 'event_post_id, public_id, organization_id, status, timezone, registration_open_at, registration_close_at, default_form_id, version';

	/**
	 * Bind the table of event settings.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Read the settings of an event of the organization.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return array<string, mixed>|null Null when the organization has no such event.
	 */
	public function find( OrgScope $scope, int $post_id ): ?array {
		if ( $post_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT ' . self::COLUMNS . ' FROM %i WHERE organization_id = %d AND event_post_id = %d LIMIT 1',
			array( $this->prefix . 'event_settings', $scope->id, $post_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read the settings of an event by its public id.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the event.
	 * @return array<string, mixed>|null Null when the organization has no such event.
	 */
	public function by_public( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT ' . self::COLUMNS . ' FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'event_settings', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read the settings of an event and keep the row locked until the transaction ends.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return array<string, mixed>|null Null when the organization has no such event.
	 */
	public function lock( OrgScope $scope, int $post_id ): ?array {
		if ( $post_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT ' . self::COLUMNS . ' FROM %i WHERE organization_id = %d AND event_post_id = %d LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'event_settings', $scope->id, $post_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Store the settings of a post that has none yet.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $uuid    Public id of the event.
	 * @param int      $post_id Post of the event.
	 * @param string   $zone    Current name of the time zone.
	 * @param string   $utc_now UTC timestamp.
	 * @return bool False when the post has settings by now, in this or another organization.
	 * @throws InvalidArgumentException For an invalid post or time zone.
	 * @throws DatabaseException        When the row cannot be stored for another reason.
	 */
	public function create( OrgScope $scope, PublicId $uuid, int $post_id, string $zone, string $utc_now ): bool {
		if ( $post_id < 1 || ! EventZone::is_current( $zone ) ) {
			throw new InvalidArgumentException( 'Invalid event settings.' );
		}
		try {
			$this->db->execute(
				'INSERT INTO %i (event_post_id, public_id, organization_id, status, visibility, timezone, review_mode, require_email_verification, created_at, updated_at) VALUES (%d,%b,%d,%s,%s,%s,%s,%d,%s,%s)',
				array( $this->prefix . 'event_settings', $post_id, $uuid->to_binary(), $scope->id, 'active', 'private', $zone, 'manual', 0, $utc_now, $utc_now )
			);
		} catch ( DatabaseException $error ) {
			// 1062: the post is the key of the table, whatever the organization.
			if ( 1062 === $error->getCode() ) {
				return false;
			}
			throw $error;
		}
		return true;
	}

	/**
	 * Replace time zone, registration window and form of an event, if nobody changed them in between.
	 *
	 * @param OrgScope    $scope    Organization.
	 * @param int         $post_id  Post of the event.
	 * @param int         $expected Version the author last saw.
	 * @param string      $zone     Name of the time zone.
	 * @param string|null $open_at  Start of the registration in UTC, or null for "no start".
	 * @param string|null $close_at End of the registration in UTC, or null for "no end".
	 * @param int|null    $form_id  Internal key of the form, or null for none.
	 * @param string      $utc_now  UTC timestamp.
	 * @return bool False when the version is no longer the current one.
	 * @throws InvalidArgumentException For values the table cannot hold.
	 */
	public function save( OrgScope $scope, int $post_id, int $expected, string $zone, ?string $open_at, ?string $close_at, ?int $form_id, string $utc_now ): bool {
		$time = '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D';
		if ( $post_id < 1 || $expected < 1 || ! EventZone::is_known( $zone ) || ( null !== $form_id && $form_id < 1 )
			|| ( null !== $open_at && ! preg_match( $time, $open_at ) ) || ( null !== $close_at && ! preg_match( $time, $close_at ) ) ) {
			throw new InvalidArgumentException( 'Invalid event settings.' );
		}
		return 1 === $this->db->execute(
			'UPDATE %i SET timezone = %s, registration_open_at = NULLIF(%s, %s), registration_close_at = NULLIF(%s, %s), default_form_id = NULLIF(%d, 0), version = version + 1, updated_at = %s WHERE organization_id = %d AND event_post_id = %d AND version = %d',
			array( $this->prefix . 'event_settings', $zone, (string) $open_at, '', (string) $close_at, '', (int) $form_id, $utc_now, $scope->id, $post_id, $expected )
		);
	}

	/**
	 * Tell whether anybody ever registered for the event, whatever became of the registration.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @return bool
	 */
	public function has_registrations( OrgScope $scope, int $post_id ): bool {
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND event_post_id = %d LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $post_id )
		);
	}

	/**
	 * Remove the settings and the dates of an event whose post is being deleted, and end what was granted for it.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $post_id Post of the event.
	 * @param string   $utc_now UTC timestamp.
	 * @return bool False when the organization has no such event.
	 */
	public function remove( OrgScope $scope, int $post_id, string $utc_now ): bool {
		$this->db->execute(
			'DELETE FROM %i WHERE organization_id = %d AND event_post_id = %d',
			array( $this->prefix . 'event_occurrences', $scope->id, $post_id )
		);
		// What was granted for this event ends with it. The number of a post can come back, with an import for example,
		// and a new event must not inherit who was responsible for the old one.
		$this->db->execute(
			"UPDATE %i SET status = 'revoked', updated_at = %s WHERE organization_id = %d AND scope_type = 'event' AND scope_id = %d AND status = 'active'",
			array( $this->prefix . 'actor_assignments', $utc_now, $scope->id, $post_id )
		);
		$this->db->execute(
			"UPDATE %i SET status = 'revoked', revoked_at = %s WHERE organization_id = %d AND scope_type = 'event' AND scope_id = %d AND status = 'active'",
			array( $this->prefix . 'delegations', $utc_now, $scope->id, $post_id )
		);
		return 1 === $this->db->execute(
			'DELETE FROM %i WHERE organization_id = %d AND event_post_id = %d',
			array( $this->prefix . 'event_settings', $scope->id, $post_id )
		);
	}
}
