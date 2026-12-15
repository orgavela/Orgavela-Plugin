<?php
/**
 * Live delegation grants; independent from relationships.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use UOP\Core\Clock;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validated organization-owned service. */
final class DelegationRepository {
	/**
	 * The permission sets a delegation can carry.
	 */
	public const PERMISSIONS = array( 'registration_manage', 'profile_view', 'profile_edit' );

	/**
	 * Initialize required dependencies and validated values.
	 *
	 * @param Connection $db db input.
	 * @param string     $prefix prefix input.
	 * @param Clock      $clock Domain time.
	 */
	public function __construct( private Connection $db, private string $prefix, private Clock $clock ) {}

	/**
	 * Evaluate the live delegation scope and expiry.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $actor_id actor id input.
	 * @param int      $subject_id subject id input.
	 * @param string   $permission permission input.
	 * @param int      $event_id event id input.
	 * @return bool
	 */
	public function allows( OrgScope $scope, int $actor_id, int $subject_id, string $permission, int $event_id = 0 ): bool {
		return $this->allows_any( $scope, $actor_id, $subject_id, array( $permission ), $event_id );
	}

	/**
	 * Evaluate whether a live delegation carries at least one of several permission sets.
	 *
	 * @param OrgScope $scope       Organization.
	 * @param int      $actor_id    Account that acts for the person.
	 * @param int      $subject_id  Internal key of the represented person.
	 * @param array    $permissions Permission sets, any of which suffices.
	 * @param int      $event_id    Event of the request, zero when none.
	 * @phpstan-param list<string> $permissions
	 * @return bool
	 */
	public function allows_any( OrgScope $scope, int $actor_id, int $subject_id, array $permissions, int $event_id = 0 ): bool {
		$permissions = array_values( array_intersect( self::PERMISSIONS, $permissions ) );
		if ( $actor_id < 1 || $subject_id < 1 || array() === $permissions ) {
			return false;
		}
		$now  = SqlTime::now( $this->clock );
		$rows = $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND actor_user_id = %d AND subject_person_id = %d AND permission_set IN (' . implode( ', ', array_fill( 0, count( $permissions ), '%s' ) ) . ") AND status = 'active' AND (valid_from IS NULL OR valid_from <= %s) AND (valid_to IS NULL OR valid_to > %s) AND ((scope_type = 'organization' AND scope_id = 0) OR (scope_type = 'event' AND scope_id = %d AND %d > 0)) LIMIT 1",
			array_merge( array( $this->prefix . 'delegations', $scope->id, $actor_id, $subject_id ), $permissions, array( $now, $now, $event_id, $event_id ) )
		);
		return array() !== $rows;
	}

	/**
	 * Whether an account represents a person at all: any delegation that was not revoked, whatever it
	 * allows, for whichever event and whatever its period (ADR 315 no. 15).
	 *
	 * @param OrgScope $scope      Organization.
	 * @param int      $actor_id   Account.
	 * @param int      $subject_id Internal id of the person.
	 * @return bool
	 */
	public function represents( OrgScope $scope, int $actor_id, int $subject_id ): bool {
		if ( $actor_id < 1 || $subject_id < 1 ) {
			return false;
		}
		return array() !== $this->db->rows(
			"SELECT id FROM %i WHERE organization_id = %d AND actor_user_id = %d AND subject_person_id = %d AND status = 'active' LIMIT 1",
			array( $this->prefix . 'delegations', $scope->id, $actor_id, $subject_id )
		);
	}

	/**
	 * List current delegations for a trusted actor.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $actor_id actor id input.
	 * @return list<array<string, mixed>>
	 */
	public function for_actor( OrgScope $scope, int $actor_id ): array {
		$now = SqlTime::now( $this->clock );
		return $this->db->rows(
			"SELECT id, public_id, subject_person_id, permission_set, scope_type, scope_id FROM %i WHERE organization_id = %d AND actor_user_id = %d AND status = 'active' AND (valid_from IS NULL OR valid_from <= %s) AND (valid_to IS NULL OR valid_to > %s) ORDER BY id ASC LIMIT 100",
			array( $this->prefix . 'delegations', $scope->id, $actor_id, $now, $now )
		);
	}

	/**
	 * Create a delegation, or set an existing one to exactly the given state.
	 *
	 * Granting again is an explicit change: relationship and validity period are
	 * replaced by the values given here, never silently reset.
	 *
	 * @param OrgScope    $scope           Organization.
	 * @param PublicId    $id              Public identity for a new row.
	 * @param int         $actor_id        Account that receives the delegation.
	 * @param int         $subject_id      Internal key of the represented person.
	 * @param string      $permission      Permission set.
	 * @param string      $scope_type      Organization or event.
	 * @param int         $scope_id        Event, or zero for the organization.
	 * @param int|null    $relationship_id Relationship shown as the reason, if any.
	 * @param string      $utc_now         Current UTC time.
	 * @param string|null $valid_from      First moment of validity, null for "at once".
	 * @param string|null $valid_to        First moment after the validity, null for "until revoked".
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function grant( OrgScope $scope, PublicId $id, int $actor_id, int $subject_id, string $permission, string $scope_type, int $scope_id, ?int $relationship_id, string $utc_now, ?string $valid_from = null, ?string $valid_to = null ): void {
		if ( $actor_id < 1 || $subject_id < 1 || ! in_array( $permission, self::PERMISSIONS, true ) || ! in_array( $scope_type, array( 'organization', 'event' ), true ) || ( 'organization' === $scope_type && 0 !== $scope_id ) || ( 'event' === $scope_type && $scope_id < 1 ) ) {
			throw new InvalidArgumentException( 'Invalid delegation grant.' );
		}
		$people = $this->db->rows(
			"SELECT id FROM %i WHERE organization_id = %d AND status = 'active' AND id = %d LIMIT 1",
			array( $this->prefix . 'persons', $scope->id, $subject_id )
		);
		if ( ! $people ) {
			throw new InvalidArgumentException( 'Delegation subject is outside the organization.' );
		}
		$this->db->execute(
			"INSERT INTO %i (public_id, organization_id, actor_user_id, subject_person_id, relationship_id, permission_set, scope_type, scope_id, status, valid_from, valid_to, created_at) VALUES (%b,%d,%d,%d,NULLIF(%d, 0),%s,%s,%d,'active',NULLIF(%s, ''),NULLIF(%s, ''),%s) ON DUPLICATE KEY UPDATE status = 'active', revoked_at = NULL, relationship_id = VALUES(relationship_id), valid_from = VALUES(valid_from), valid_to = VALUES(valid_to)",
			array( $this->prefix . 'delegations', $id->to_binary(), $scope->id, $actor_id, $subject_id, $relationship_id ?? 0, $permission, $scope_type, $scope_id, $valid_from ?? '', $valid_to ?? '', $utc_now )
		);
	}

	/**
	 * List an account's delegations that are not revoked, whether or not their period has begun.
	 *
	 * @param OrgScope $scope    Organization.
	 * @param int      $actor_id Account.
	 * @return list<array<string, mixed>>
	 */
	public function unrevoked_for_actor( OrgScope $scope, int $actor_id ): array {
		return $this->db->rows(
			"SELECT id, public_id, subject_person_id FROM %i WHERE organization_id = %d AND actor_user_id = %d AND status = 'active' ORDER BY id ASC",
			array( $this->prefix . 'delegations', $scope->id, $actor_id )
		);
	}

	/**
	 * List the delegations that name a relationship as their reason and are not revoked.
	 *
	 * @param OrgScope $scope           Organization.
	 * @param int      $relationship_id Internal relationship key.
	 * @return list<array<string, mixed>>
	 */
	public function unrevoked_for_relationship( OrgScope $scope, int $relationship_id ): array {
		return $this->db->rows(
			"SELECT id, public_id, subject_person_id, actor_user_id FROM %i WHERE organization_id = %d AND relationship_id = %d AND status = 'active' ORDER BY id ASC",
			array( $this->prefix . 'delegations', $scope->id, $relationship_id )
		);
	}

	/**
	 * Revoke an actor's live grants within an organization.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $actor_id actor id input.
	 * @param string   $utc_now utc now input.
	 * @return int
	 */
	public function revoke_for_actor( OrgScope $scope, int $actor_id, string $utc_now ): int {
		return $this->db->execute(
			"UPDATE %i SET status = 'revoked', revoked_at = %s WHERE organization_id = %d AND actor_user_id = %d AND status = 'active'",
			array( $this->prefix . 'delegations', $utc_now, $scope->id, $actor_id )
		);
	}

	/**
	 * Revoke one grant within the trusted organization.
	 *
	 * @param OrgScope $scope scope input.
	 * @param PublicId $id id input.
	 * @param string   $utc_now utc now input.
	 * @return bool
	 */
	public function revoke( OrgScope $scope, PublicId $id, string $utc_now ): bool {
		return 1 === $this->db->execute(
			"UPDATE %i SET status = 'revoked', revoked_at = %s WHERE organization_id = %d AND public_id = %b AND status = 'active'",
			array( $this->prefix . 'delegations', $utc_now, $scope->id, $id->to_binary() )
		);
	}
	/**
	 * Resolve the actual durable delegation identity, including explicit regrants.
	 *
	 * @param OrgScope $scope      Trusted organization.
	 * @param int      $actor_id   Delegated WordPress user.
	 * @param int      $subject_id Target person.
	 * @param string   $permission Named permission set.
	 * @param string   $scope_type Organization or event.
	 * @param int      $scope_id   Zero or event post ID.
	 * @return array<string, mixed>|null
	 */
	public function by_grant_key( OrgScope $scope, int $actor_id, int $subject_id, string $permission, string $scope_type, int $scope_id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, status FROM %i WHERE organization_id = %d AND actor_user_id = %d AND subject_person_id = %d AND permission_set = %s AND scope_type = %s AND scope_id = %d LIMIT 1',
			array( $this->prefix . 'delegations', $scope->id, $actor_id, $subject_id, $permission, $scope_type, $scope_id )
		);
		return $rows[0] ?? null;
	}
	/**
	 * Load one delegation by public identity inside its organization.
	 *
	 * @param OrgScope $scope Trusted organization.
	 * @param PublicId $id    Validated public UUID.
	 * @return array<string, mixed>|null
	 */
	public function find( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, actor_user_id, subject_person_id, permission_set, scope_type, scope_id, status FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'delegations', $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * List the delegations for one person that are not revoked, with who holds each.
	 *
	 * @param OrgScope $scope      Organization.
	 * @param int      $subject_id Internal key of the represented person.
	 * @return list<array<string, mixed>>
	 */
	public function for_subject( OrgScope $scope, int $subject_id ): array {
		return $this->db->rows(
			"SELECT d.id, d.public_id, d.actor_user_id, d.permission_set, d.scope_type, d.scope_id, d.valid_from, d.valid_to, r.public_id AS relationship_public_id, h.public_id AS holder_public_id, h.display_name AS holder_name FROM %i d LEFT JOIN %i r ON r.id = d.relationship_id AND r.organization_id = d.organization_id LEFT JOIN %i h ON h.organization_id = d.organization_id AND h.wp_user_id = d.actor_user_id WHERE d.organization_id = %d AND d.subject_person_id = %d AND d.status = 'active' ORDER BY d.id ASC LIMIT 200",
			array( $this->prefix . 'delegations', $this->prefix . 'relationships', $this->prefix . 'persons', $scope->id, $subject_id )
		);
	}

	/**
	 * List the delegations an account holds that are not revoked, with the person each is for.
	 *
	 * @param OrgScope $scope    Organization.
	 * @param int      $actor_id Account.
	 * @return list<array<string, mixed>>
	 */
	public function held_by( OrgScope $scope, int $actor_id ): array {
		return $this->db->rows(
			"SELECT d.id, d.public_id, d.permission_set, d.scope_type, d.scope_id, d.valid_from, d.valid_to, s.public_id AS subject_public_id, s.display_name AS subject_name FROM %i d INNER JOIN %i s ON s.id = d.subject_person_id AND s.organization_id = d.organization_id WHERE d.organization_id = %d AND d.actor_user_id = %d AND d.status = 'active' ORDER BY d.id ASC LIMIT 200",
			array( $this->prefix . 'delegations', $this->prefix . 'persons', $scope->id, $actor_id )
		);
	}

	/**
	 * List the delegations of an account that are not revoked and name a relationship of one person as their reason.
	 *
	 * @param OrgScope $scope     Organization.
	 * @param int      $actor_id  Account.
	 * @param int      $person_id Internal key of the person who has the role in the relationship.
	 * @return list<array<string, mixed>>
	 */
	public function unrevoked_by_evidence( OrgScope $scope, int $actor_id, int $person_id ): array {
		return $this->db->rows(
			"SELECT d.id, d.public_id, d.subject_person_id FROM %i d INNER JOIN %i r ON r.id = d.relationship_id AND r.organization_id = d.organization_id WHERE d.organization_id = %d AND d.actor_user_id = %d AND r.from_person_id = %d AND d.status = 'active' ORDER BY d.id ASC",
			array( $this->prefix . 'delegations', $this->prefix . 'relationships', $scope->id, $actor_id, $person_id )
		);
	}
}
