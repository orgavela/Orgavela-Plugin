<?php
/**
 * Organization-scoped person persistence.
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

/** Internal rows are never API response objects. */
final class PersonRepository extends ScopedRepository {
	/**
	 * Organization-owned table name.
	 *
	 * @var string
	 */
	private string $table;
	/**
	 * Database adapter for scoped queries.
	 *
	 * @var Connection
	 */
	private Connection $db;

	/**
	 * Initialize required dependencies and validated values.
	 *
	 * @param Connection $db db input.
	 * @param string     $prefix prefix input.
	 */
	public function __construct( Connection $db, string $prefix ) {
		$this->db    = $db;
		$this->table = $prefix . 'persons';
		parent::__construct(
			$db,
			$this->table,
			array( 'id', 'public_id', 'organization_id', 'wp_user_id', 'display_name', 'primary_email', 'status', 'version', 'archived_at' ),
			array( 'status' )
		);
	}

	/**
	 * Find the organization-owned person linked to a WordPress account.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $user_id user id input.
	 * @return array<string, mixed>|null
	 */
	public function by_user( OrgScope $scope, int $user_id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, wp_user_id, display_name, primary_email, status, version, archived_at FROM %i WHERE organization_id = %d AND wp_user_id = %d LIMIT 1',
			array( $this->table, $scope->id, $user_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Resolve a person by internal key within one organization.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $person_id person id input.
	 * @return array<string, mixed>|null
	 */
	public function by_internal_id( OrgScope $scope, int $person_id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, wp_user_id, display_name, primary_email, status, version, archived_at FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->table, $scope->id, $person_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Create a validated organization-owned record.
	 *
	 * @param OrgScope    $scope scope input.
	 * @param PublicId    $id id input.
	 * @param string      $name name input.
	 * @param string|null $email email input.
	 * @param string      $utc_now utc now input.
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function create( OrgScope $scope, PublicId $id, string $name, ?string $email, string $utc_now ): void {
		list( $name, $email ) = self::checked( $name, $email );
		// A person without an address has none; an empty text would look like one.
		$this->db->execute(
			"INSERT INTO %i (public_id, organization_id, display_name, primary_email, status, created_at, updated_at) VALUES (%b, %d, %s, NULLIF(%s, ''), %s, %s, %s)",
			array( $this->table, $id->to_binary(), $scope->id, $name, $email, 'active', $utc_now, $utc_now )
		);
	}

	/**
	 * Atomically associate an unlinked person with a WordPress account.
	 *
	 * @param OrgScope $scope scope input.
	 * @param PublicId $person_id person id input.
	 * @param int      $user_id user id input.
	 * @param string   $utc_now utc now input.
	 * @return bool
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function link( OrgScope $scope, PublicId $person_id, int $user_id, string $utc_now ): bool {
		if ( $user_id < 1 ) {
			throw new InvalidArgumentException( 'Invalid WordPress user ID.' );
		}
		return 1 === $this->db->execute(
			"UPDATE %i SET wp_user_id = %d, version = version + 1, updated_at = %s WHERE organization_id = %d AND public_id = %b AND wp_user_id IS NULL AND status = 'active'",
			array( $this->table, $user_id, $utc_now, $scope->id, $person_id->to_binary() )
		);
	}

	/**
	 * Detach a deleted WordPress account while retaining the person.
	 *
	 * @param OrgScope $scope scope input.
	 * @param int      $user_id user id input.
	 * @param string   $utc_now utc now input.
	 * @return int
	 */
	public function unlink_user( OrgScope $scope, int $user_id, string $utc_now ): int {
		return $this->db->execute(
			'UPDATE %i SET wp_user_id = NULL, version = version + 1, updated_at = %s WHERE organization_id = %d AND wp_user_id = %d',
			array( $this->table, $utc_now, $scope->id, $user_id )
		);
	}

	/**
	 * Read a person and hold the row until the transaction ends, so that a check and the change it allows see the same state.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Person.
	 * @return array<string, mixed>|null Null when the organization has no such person.
	 */
	public function lock( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, wp_user_id, display_name, primary_email, status, version, archived_at FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->table, $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Store name and contact address of an active person who is still at the version the change started from.
	 *
	 * @param OrgScope    $scope    Organization.
	 * @param PublicId    $id       Person.
	 * @param int         $expected Version the change started from.
	 * @param string      $name     Display name.
	 * @param string|null $email    Contact address, or nothing.
	 * @param string      $utc_now  Current UTC time.
	 * @return bool False when the person is not there, not active or at another version.
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	public function update( OrgScope $scope, PublicId $id, int $expected, string $name, ?string $email, string $utc_now ): bool {
		list( $name, $email ) = self::checked( $name, $email );
		return 1 === $this->db->execute(
			"UPDATE %i SET display_name = %s, primary_email = NULLIF(%s, ''), version = version + 1, updated_at = %s WHERE organization_id = %d AND public_id = %b AND version = %d AND status = 'active'",
			array( $this->table, $name, $email, $utc_now, $scope->id, $id->to_binary(), $expected )
		);
	}

	/**
	 * Take the account from one person. The person stays.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $id      Person.
	 * @param int      $user_id Account the person is linked to; another account is left alone.
	 * @param string   $utc_now Current UTC time.
	 * @return bool False when the person is not linked to this account.
	 */
	public function unlink( OrgScope $scope, PublicId $id, int $user_id, string $utc_now ): bool {
		return 1 === $this->db->execute(
			'UPDATE %i SET wp_user_id = NULL, version = version + 1, updated_at = %s WHERE organization_id = %d AND public_id = %b AND wp_user_id = %d',
			array( $this->table, $utc_now, $scope->id, $id->to_binary(), $user_id )
		);
	}

	/**
	 * Read one page of the people of an organization.
	 *
	 * By name for a reader who may see names; otherwise in the order they were entered, so that the order
	 * says nothing about a name the reader does not get.
	 *
	 * @param OrgScope    $scope       Organization.
	 * @param bool        $by_name     Whether the page is ordered, and may be searched, by name.
	 * @param string      $search      Part of a name to look for, or nothing. Ignored without names.
	 * @param string|null $after_name  Name of the last person of the page before; null for the first page and without names.
	 * @param int         $after_id    Internal key of that person, or zero for the first page.
	 * @param int         $limit       Rows to read, at most 101.
	 * @param bool        $linked_only Whether only active people with an account are wanted.
	 * @return list<array<string, mixed>>
	 * @throws \InvalidArgumentException For an invalid position or search.
	 */
	public function listing( OrgScope $scope, bool $by_name, string $search = '', ?string $after_name = null, int $after_id = 0, int $limit = 101, bool $linked_only = false ): array {
		if ( $after_id < 0 || mb_strlen( $search ) > 191 || ( $by_name && ( null === $after_name ) !== ( 0 === $after_id ) ) || ( ! $by_name && null !== $after_name ) ) {
			throw new InvalidArgumentException( 'Invalid position in the list of people.' );
		}
		$sql  = 'SELECT id, public_id, organization_id, wp_user_id, display_name, primary_email, status, version, archived_at FROM %i WHERE organization_id = %d';
		$args = array( $this->table, $scope->id );
		if ( $by_name && '' !== $search ) {
			// The signs that mean "anything" in a comparison stand for themselves in a name somebody typed.
			$sql   .= ' AND display_name LIKE %s';
			$args[] = '%' . addcslashes( $search, '\\%_' ) . '%';
		}
		if ( $linked_only ) {
			$sql .= " AND wp_user_id IS NOT NULL AND status = 'active'";
		}
		if ( $by_name && null !== $after_name ) {
			$sql   .= ' AND (display_name > %s OR (display_name = %s AND id > %d))';
			$args[] = $after_name;
			$args[] = $after_name;
			$args[] = $after_id;
		} elseif ( ! $by_name && $after_id > 0 ) {
			$sql   .= ' AND id > %d';
			$args[] = $after_id;
		}
		$sql   .= $by_name ? ' ORDER BY display_name ASC, id ASC LIMIT %d' : ' ORDER BY id ASC LIMIT %d';
		$args[] = max( 1, min( 101, $limit ) );
		return $this->db->rows( $sql, $args );
	}

	/**
	 * Check name and contact address the way every stored person has them.
	 *
	 * @param string      $name  Display name.
	 * @param string|null $email Contact address, or nothing.
	 * @return array{0: string, 1: string} Name and address; an empty text for no address.
	 * @throws \InvalidArgumentException When input violates invariants.
	 */
	private static function checked( string $name, ?string $email ): array {
		// One line of valid text without control characters and without blank space at its ends: every way in
		// gets the same rule, not only the page, which cleans up what a form sends.
		if ( '' === trim( $name ) || trim( $name ) !== $name || ! mb_check_encoding( $name, 'UTF-8' ) || mb_strlen( $name ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $name ) ) {
			throw new InvalidArgumentException( 'Invalid person display name.' );
		}
		$email = trim( (string) $email );
		if ( '' !== $email && ( strlen( $email ) > 254 || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ) {
			throw new InvalidArgumentException( 'Invalid person e-mail address.' );
		}
		return array( $name, $email );
	}
}
