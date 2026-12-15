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
		$settings = (string) wp_json_encode( array( 'options' => $definition['options'] ?? array() ), JSON_THROW_ON_ERROR );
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
					(string) ( $definition['sensitivity'] ?? 'personal' ),
					(int) ( $definition['subject_view'] ?? true ),
					(int) ( $definition['subject_edit'] ?? true ),
					(int) ( $definition['delegate_view'] ?? false ),
					(int) ( $definition['delegate_edit'] ?? false ),
					(string) ( $definition['privacy_purpose'] ?? '' ),
					(string) ( $definition['lawful_basis_note'] ?? '' ),
					(string) ( $definition['retention_class'] ?? '' ),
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
}
