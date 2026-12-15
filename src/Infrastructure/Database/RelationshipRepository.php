<?php
/**
 * Non-authorizing person relationships.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A relationship is evidence of a link, never a permission grant. */
final class RelationshipRepository {
	/**
	 * Initialize required dependencies and validated values.
	 *
	 * @param Connection $db db input.
	 * @param string     $prefix prefix input.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * The relationship types a person can have to another person.
	 */
	public const TYPES = array( 'guardian_of', 'representative_of' );

	/**
	 * Find a relationship by public ID.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Public identity.
	 * @return array<string, mixed>|null
	 */
	public function find( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, from_person_id, to_person_id, type_key, status, valid_from, valid_to FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'relationships', $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Find the relationship of one type between two people, whatever its state.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $from_id Internal key of the person who has the role, for example the guardian.
	 * @param int      $to_id   Internal key of the other person, for example the child.
	 * @param string   $type    Relationship type.
	 * @return array<string, mixed>|null
	 */
	public function by_edge( OrgScope $scope, int $from_id, int $to_id, string $type ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, status FROM %i WHERE organization_id = %d AND from_person_id = %d AND to_person_id = %d AND type_key = %s LIMIT 1',
			array( $this->prefix . 'relationships', $scope->id, $from_id, $to_id, $type )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Record a relationship, or make an ended one current again.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $id      Public identity for a new row.
	 * @param int      $from_id Internal key of the person who has the role.
	 * @param int      $to_id   Internal key of the other person.
	 * @param string   $type    Relationship type.
	 * @param string   $utc_now Current UTC time.
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function create( OrgScope $scope, PublicId $id, int $from_id, int $to_id, string $type, string $utc_now ): void {
		if ( $from_id < 1 || $to_id < 1 || $from_id === $to_id || ! in_array( $type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Invalid relationship.' );
		}
		$people = $this->db->rows(
			"SELECT id FROM %i WHERE organization_id = %d AND status = 'active' AND id IN (%d, %d)",
			array( $this->prefix . 'persons', $scope->id, $from_id, $to_id )
		);
		if ( 2 !== count( $people ) ) {
			throw new InvalidArgumentException( 'Relationship subjects are outside the organization.' );
		}
		$this->db->execute(
			"INSERT INTO %i (public_id, organization_id, from_person_id, to_person_id, type_key, status, created_at, updated_at) VALUES (%b, %d, %d, %d, %s, 'active', %s, %s) ON DUPLICATE KEY UPDATE status = 'active', valid_from = NULL, valid_to = NULL, updated_at = VALUES(updated_at)",
			array( $this->prefix . 'relationships', $id->to_binary(), $scope->id, $from_id, $to_id, $type, $utc_now, $utc_now )
		);
	}

	/**
	 * End a current relationship. The row stays as history.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $id      Public identity.
	 * @param string   $utc_now Current UTC time.
	 * @return bool False when it does not exist here or has already ended.
	 */
	public function end( OrgScope $scope, PublicId $id, string $utc_now ): bool {
		return 1 === $this->db->execute(
			"UPDATE %i SET status = 'ended', valid_to = %s, updated_at = %s WHERE organization_id = %d AND public_id = %b AND status = 'active'",
			array( $this->prefix . 'relationships', $utc_now, $utc_now, $scope->id, $id->to_binary() )
		);
	}

	/**
	 * List the current relationships of a person, in both directions, with the other person of each.
	 *
	 * @param OrgScope $scope     Organization.
	 * @param int      $person_id Internal key of the person.
	 * @return list<array<string, mixed>>
	 */
	public function for_person( OrgScope $scope, int $person_id ): array {
		return $this->db->rows(
			"SELECT r.id, r.public_id, r.type_key, r.from_person_id, r.to_person_id, f.public_id AS from_public_id, f.display_name AS from_name, f.wp_user_id AS from_user_id, t.public_id AS to_public_id, t.display_name AS to_name FROM %i r INNER JOIN %i f ON f.id = r.from_person_id AND f.organization_id = r.organization_id INNER JOIN %i t ON t.id = r.to_person_id AND t.organization_id = r.organization_id WHERE r.organization_id = %d AND r.status = 'active' AND (r.from_person_id = %d OR r.to_person_id = %d) ORDER BY r.id ASC LIMIT 200",
			array( $this->prefix . 'relationships', $this->prefix . 'persons', $this->prefix . 'persons', $scope->id, $person_id, $person_id )
		);
	}
}
