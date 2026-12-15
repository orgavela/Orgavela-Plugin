<?php
/**
 * Active actor assignments used by the policy boundary.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use UOP\Core\Clock;
use UOP\Core\SqlTime;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validated organization-owned service. */
final class AssignmentRepository {
	/**
	 * Roles an assignment can carry. "participant" needs none: people act for themselves.
	 */
	public const ROLES = array( 'org_manager', 'event_manager', 'staff', 'viewer' );

	/**
	 * Initialize required dependencies and validated values.
	 *
	 * @param Connection $db db input.
	 * @param string     $prefix prefix input.
	 * @param Clock      $clock Domain time.
	 */
	public function __construct( private Connection $db, private string $prefix, private Clock $clock ) {}

	/**
	 * Query non-expired actor assignments without caching.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $user_id user id input.
	 * @return list<array<string, mixed>>
	 */
	public function active_for( OrgScope $scope, int $user_id ): array {
		if ( $user_id < 1 ) {
			return array();
		}
		$now = SqlTime::now( $this->clock );
		return $this->db->rows(
			"SELECT id, role_key, scope_type, scope_id, sensitivity_ceiling FROM %i WHERE organization_id = %d AND user_id = %d AND status = 'active' AND (valid_from IS NULL OR valid_from <= %s) AND (valid_to IS NULL OR valid_to > %s) ORDER BY id ASC LIMIT 100",
			array( $this->prefix . 'actor_assignments', $scope->id, $user_id, $now, $now )
		);
	}

	/**
	 * Revoke an actor's live grants within an organization.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $user_id user id input.
	 * @param string   $utc_now utc now input.
	 * @return int
	 */
	public function revoke_for_actor( OrgScope $scope, int $user_id, string $utc_now ): int {
		return $this->db->execute(
			"UPDATE %i SET status = 'revoked', updated_at = %s WHERE organization_id = %d AND user_id = %d AND status = 'active'",
			array( $this->prefix . 'actor_assignments', $utc_now, $scope->id, $user_id )
		);
	}
	/**
	 * Create an assignment, or set an existing one to exactly the given state.
	 *
	 * Granting again is an explicit change: ceiling and validity period are replaced
	 * by the values given here, never silently reset.
	 *
	 * @param OrgScope    $scope      Organization.
	 * @param int         $user_id    Account that receives the role.
	 * @param string      $role_key   Role.
	 * @param string      $scope_type Organization or event.
	 * @param int         $scope_id   Event, or zero for the organization.
	 * @param string      $ceiling    Highest sensitivity class the assignment reaches.
	 * @param string      $utc_now    Current UTC time.
	 * @param string|null $valid_from First moment of validity, null for "at once".
	 * @param string|null $valid_to   First moment after the validity, null for "until revoked".
	 * @return int Internal assignment key.
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function grant( OrgScope $scope, int $user_id, string $role_key, string $scope_type, int $scope_id, string $ceiling, string $utc_now, ?string $valid_from = null, ?string $valid_to = null ): int {
		if ( $user_id < 1 || ! in_array( $role_key, self::ROLES, true )
			|| ! in_array( $ceiling, array( 'public', 'internal', 'personal', 'sensitive', 'medical' ), true )
			|| ! in_array( $scope_type, array( 'organization', 'event' ), true )
			|| ( 'organization' === $scope_type && 0 !== $scope_id )
			|| ( 'event' === $scope_type && $scope_id < 1 ) ) {
			throw new \InvalidArgumentException( 'Invalid actor assignment.' );
		}
		$this->db->execute(
			"INSERT INTO %i (organization_id, user_id, role_key, scope_type, scope_id, sensitivity_ceiling, status, valid_from, valid_to, created_at, updated_at) VALUES (%d,%d,%s,%s,%d,%s,'active',NULLIF(%s, ''),NULLIF(%s, ''),%s,%s) ON DUPLICATE KEY UPDATE sensitivity_ceiling = VALUES(sensitivity_ceiling), status = 'active', valid_from = VALUES(valid_from), valid_to = VALUES(valid_to), updated_at = VALUES(updated_at)",
			array( $this->prefix . 'actor_assignments', $scope->id, $user_id, $role_key, $scope_type, $scope_id, $ceiling, $valid_from ?? '', $valid_to ?? '', $utc_now, $utc_now )
		);
		$row = $this->by_grant_key( $scope, $user_id, $role_key, $scope_type, $scope_id );
		if ( ! $row ) {
			throw new \InvalidArgumentException( 'Actor assignment could not be verified.' );
		}
		return (int) $row['id'];
	}

	/**
	 * Find the assignment of one account to one role in one scope, whatever its state.
	 *
	 * @param OrgScope $scope      Organization.
	 * @param int      $user_id    Account.
	 * @param string   $role_key   Role.
	 * @param string   $scope_type Organization or event.
	 * @param int      $scope_id   Event, or zero for the organization.
	 * @return array<string, mixed>|null
	 */
	public function by_grant_key( OrgScope $scope, int $user_id, string $role_key, string $scope_type, int $scope_id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, sensitivity_ceiling, status FROM %i WHERE organization_id = %d AND user_id = %d AND role_key = %s AND scope_type = %s AND scope_id = %d LIMIT 1',
			array( $this->prefix . 'actor_assignments', $scope->id, $user_id, $role_key, $scope_type, $scope_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * List an account's assignments that are not revoked, whether or not their period has begun.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $user_id Account.
	 * @return list<array<string, mixed>>
	 */
	public function unrevoked_for_actor( OrgScope $scope, int $user_id ): array {
		return $this->db->rows(
			"SELECT id, role_key, scope_type, scope_id, sensitivity_ceiling FROM %i WHERE organization_id = %d AND user_id = %d AND status = 'active' ORDER BY id ASC",
			array( $this->prefix . 'actor_assignments', $scope->id, $user_id )
		);
	}

	/**
	 * Revoke an assignment by its internal ID within the trusted organization.
	 *
	 * @param OrgScope $scope   Trusted organization.
	 * @param int      $id      Internal assignment ID.
	 * @param string   $utc_now UTC timestamp.
	 * @return bool Whether the row was live and changed.
	 */
	public function revoke( OrgScope $scope, int $id, string $utc_now ): bool {
		return 1 === $this->db->execute(
			"UPDATE %i SET status = 'revoked', updated_at = %s WHERE organization_id = %d AND id = %d AND status = 'active'",
			array( $this->prefix . 'actor_assignments', $utc_now, $scope->id, $id )
		);
	}
	/**
	 * Resolve an assignment by internal ID only inside the current organization.
	 *
	 * @param OrgScope $scope Trusted organization scope.
	 * @param int      $id    Internal assignment identity.
	 * @return array<string, mixed>|null
	 */
	public function find( OrgScope $scope, int $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, organization_id, user_id, role_key, scope_type, scope_id, sensitivity_ceiling, status FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->prefix . 'actor_assignments', $scope->id, $id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * List an account's assignments that are not revoked, with their period.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $user_id Account.
	 * @return list<array<string, mixed>>
	 */
	public function for_account( OrgScope $scope, int $user_id ): array {
		return $this->db->rows(
			"SELECT id, role_key, scope_type, scope_id, sensitivity_ceiling, valid_from, valid_to FROM %i WHERE organization_id = %d AND user_id = %d AND status = 'active' ORDER BY id ASC LIMIT 200",
			array( $this->prefix . 'actor_assignments', $scope->id, $user_id )
		);
	}
}
