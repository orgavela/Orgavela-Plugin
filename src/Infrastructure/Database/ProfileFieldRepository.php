<?php
/**
 * Profile field definitions of one organization.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Profiles\FieldRules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A definition is checked here again, whoever hands it over. */
final class ProfileFieldRepository extends ScopedRepository {
	/**
	 * Columns read for managing a field.
	 */
	private const READ = 'id, public_id, field_key, data_type, label, sensitivity, subject_view, subject_edit, delegate_view, delegate_edit, privacy_purpose, lawful_basis_note, retention_class, settings_json, status';

	/**
	 * Bind the table of field definitions.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {
		parent::__construct(
			$db,
			$prefix . 'profile_fields',
			array( 'id', 'public_id', 'organization_id', 'field_key', 'data_type', 'label', 'sensitivity', 'subject_view', 'subject_edit', 'delegate_view', 'delegate_edit', 'privacy_purpose', 'retention_class', 'settings_json', 'status' ),
			array( 'status' )
		);
	}

	/**
	 * Store a new definition with the known properties only.
	 *
	 * @param OrgScope             $scope      Organization.
	 * @param PublicId             $id         Public id of the new field.
	 * @param array<string, mixed> $definition Definition as FieldRules accepts it.
	 * @param string               $utc_now    UTC timestamp.
	 * @return bool False when the organization has a field with this key by now.
	 * @throws DatabaseException When the row cannot be stored for another reason.
	 */
	public function create( OrgScope $scope, PublicId $id, array $definition, string $utc_now ): bool {
		FieldRules::validate( $definition );
		$definition = FieldRules::with_defaults( $definition );
		$settings   = (string) wp_json_encode( array( 'options' => $definition['options'] ), JSON_THROW_ON_ERROR );
		try {
			$this->db->execute(
				'INSERT INTO %i (public_id, organization_id, field_key, data_type, label, sensitivity, subject_view, subject_edit, delegate_view, delegate_edit, privacy_purpose, lawful_basis_note, retention_class, settings_json, status, created_at, updated_at) VALUES (%b,%d,%s,%s,%s,%s,%d,%d,%d,%d,%s,%s,%s,%s,%s,%s,%s)',
				array(
					$this->prefix . 'profile_fields',
					$id->to_binary(),
					$scope->id,
					(string) $definition['key'],
					(string) $definition['type'],
					(string) $definition['label'],
					(string) $definition['sensitivity'],
					(int) $definition['subject_view'],
					(int) $definition['subject_edit'],
					(int) $definition['delegate_view'],
					(int) $definition['delegate_edit'],
					(string) $definition['privacy_purpose'],
					(string) $definition['lawful_basis_note'],
					(string) $definition['retention_class'],
					$settings,
					'active',
					$utc_now,
					$utc_now,
				)
			);
		} catch ( DatabaseException $error ) {
			// 1062: the unique key of the organization refused the row.
			if ( 1062 === $error->getCode() ) {
				return false;
			}
			throw $error;
		}
		return true;
	}

	/**
	 * Tell whether the organization already has a field with this key, active or not.
	 *
	 * @param OrgScope $scope Organization.
	 * @param string   $key   Field key.
	 * @return bool
	 */
	public function key_taken( OrgScope $scope, string $key ): bool {
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND field_key = %s LIMIT 1',
			array( $this->prefix . 'profile_fields', $scope->id, $key )
		);
	}

	/**
	 * Read the active definitions for a set of field keys.
	 *
	 * @param OrgScope $scope Organization.
	 * @param array    $keys  Field keys, at most 100.
	 * @phpstan-param list<string> $keys
	 * @return array<string, array<string, mixed>> Definitions by field key; a key without an active field is missing.
	 */
	public function active_by_keys( OrgScope $scope, array $keys ): array {
		$keys = array_slice( array_values( array_unique( $keys ) ), 0, 100 );
		if ( ! $keys ) {
			return array();
		}
		$rows  = $this->db->rows(
			"SELECT id, field_key, data_type, subject_edit, delegate_edit FROM %i WHERE organization_id = %d AND status = 'active' AND field_key IN (" . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')',
			array_merge( array( $this->prefix . 'profile_fields', $scope->id ), $keys )
		);
		$found = array();
		foreach ( $rows as $row ) {
			$found[ (string) $row['field_key'] ] = $row;
		}
		return $found;
	}

	/**
	 * Read one field of the organization with everything that can be changed, and hold it until the transaction ends.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Profile field.
	 * @return array<string, mixed>|null
	 */
	public function lock( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT ' . self::READ . ' FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'profile_fields', $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read one field of the organization with everything that can be changed.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Profile field.
	 * @return array<string, mixed>|null
	 */
	public function read( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT ' . self::READ . ' FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'profile_fields', $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Count the fields of the organization, archived ones included.
	 *
	 * @param OrgScope $scope Organization.
	 * @return int
	 */
	public function count( OrgScope $scope ): int {
		$rows = $this->db->rows( 'SELECT COUNT(1) AS fields FROM %i WHERE organization_id = %d', array( $this->prefix . 'profile_fields', $scope->id ) );
		return (int) ( $rows[0]['fields'] ?? 0 );
	}

	/**
	 * Read the fields of the organization in the order of their keys, archived ones included.
	 *
	 * @param OrgScope $scope Organization.
	 * @return list<array<string, mixed>> Every field: the service lets an organization have 500, the limit here is a guard above that.
	 */
	public function all( OrgScope $scope ): array {
		return $this->db->rows(
			'SELECT ' . self::READ . ' FROM %i WHERE organization_id = %d ORDER BY field_key ASC LIMIT 1000',
			array( $this->prefix . 'profile_fields', $scope->id )
		);
	}

	/**
	 * Store what may change about a field. Key and type stay as they are.
	 *
	 * @param OrgScope             $scope      Organization.
	 * @param int                  $id         Internal key of the field.
	 * @param array<string, mixed> $definition Whole definition as FieldRules accepts it, with every property set.
	 * @param string               $utc_now    UTC timestamp.
	 */
	public function update( OrgScope $scope, int $id, array $definition, string $utc_now ): void {
		FieldRules::validate( $definition );
		$definition = FieldRules::with_defaults( $definition );
		$this->db->execute(
			'UPDATE %i SET label = %s, sensitivity = %s, subject_view = %d, subject_edit = %d, delegate_view = %d, delegate_edit = %d, privacy_purpose = %s, lawful_basis_note = %s, retention_class = %s, settings_json = %s, updated_at = %s WHERE organization_id = %d AND id = %d',
			array(
				$this->prefix . 'profile_fields',
				(string) $definition['label'],
				(string) $definition['sensitivity'],
				(int) $definition['subject_view'],
				(int) $definition['subject_edit'],
				(int) $definition['delegate_view'],
				(int) $definition['delegate_edit'],
				(string) $definition['privacy_purpose'],
				(string) $definition['lawful_basis_note'],
				(string) $definition['retention_class'],
				(string) wp_json_encode( array( 'options' => $definition['options'] ), JSON_THROW_ON_ERROR ),
				$utc_now,
				$scope->id,
				$id,
			)
		);
	}

	/**
	 * Archive a field or take it back into use.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $id      Internal key of the field.
	 * @param string   $status  "active" or "archived".
	 * @param string   $utc_now UTC timestamp.
	 */
	public function set_status( OrgScope $scope, int $id, string $status, string $utc_now ): void {
		$this->db->execute(
			'UPDATE %i SET status = %s, updated_at = %s WHERE organization_id = %d AND id = %d',
			array( $this->prefix . 'profile_fields', 'archived' === $status ? 'archived' : 'active', $utc_now, $scope->id, $id )
		);
	}
}
