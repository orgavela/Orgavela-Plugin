<?php
/**
 * Typed profile values of the people of one organization.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One row holds exactly one value in one of the typed columns; several chosen values are several rows.
 * Which column fits the type of the field is decided by FieldRules::normalize(), not here.
 */
final class ProfileValueRepository {
	/**
	 * Columns a value may be stored in.
	 */
	private const SLOTS = array( 'value_string', 'value_text', 'value_decimal', 'value_date', 'value_boolean' );

	/**
	 * Bind the table of profile values.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Replace the values of one field of one person. Both have to be active and of this organization.
	 *
	 * @param OrgScope $scope     Organization.
	 * @param int      $person_id Internal key of the person.
	 * @param int      $field_id  Internal key of the field.
	 * @param array    $values    Values as FieldRules::normalize() returns them; none clears the field.
	 * @phpstan-param list<array{slot:string,value:string|int,ordinal:int}> $values
	 * @param string   $utc_now   UTC timestamp.
	 * @throws InvalidArgumentException For a person or field of another organization, and for a value outside its column.
	 */
	public function replace( OrgScope $scope, int $person_id, int $field_id, array $values, string $utc_now ): void {
		$owned = $this->db->rows(
			"SELECT p.id FROM %i p INNER JOIN %i f ON f.organization_id = p.organization_id WHERE p.organization_id = %d AND p.id = %d AND f.id = %d AND p.status = 'active' AND p.archived_at IS NULL AND f.status = 'active' LIMIT 1 FOR UPDATE",
			array( $this->prefix . 'persons', $this->prefix . 'profile_fields', $scope->id, $person_id, $field_id )
		);
		if ( ! $owned ) {
			throw new InvalidArgumentException( 'Profile person and field must belong to the same active organization.' );
		}
		$ordinals = array();
		foreach ( $values as $value ) {
			if ( ! in_array( $value['slot'], self::SLOTS, true ) || $value['ordinal'] < 0 || $value['ordinal'] > 100 || isset( $ordinals[ $value['ordinal'] ] ) ) {
				throw new InvalidArgumentException( 'Unsupported profile value slot.' );
			}
			$ordinals[ $value['ordinal'] ] = true;
		}
		$this->db->execute(
			'DELETE FROM %i WHERE person_id = %d AND field_id = %d',
			array( $this->prefix . 'profile_values', $person_id, $field_id )
		);
		foreach ( $values as $value ) {
			$this->db->execute(
				'INSERT INTO %i (person_id, field_id, ordinal, %i, updated_at) VALUES (%d,%d,%d,%s,%s)',
				array( $this->prefix . 'profile_values', $value['slot'], $person_id, $field_id, $value['ordinal'], $value['value'], $utc_now )
			);
		}
	}

	/**
	 * Read up to 100 values of an active person, in the order of their internal keys.
	 *
	 * @param OrgScope $scope     Organization.
	 * @param int      $person_id Internal key of the person.
	 * @param int      $after     Last internal key of the page before; zero starts.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException For an invalid key.
	 */
	public function for_person_page( OrgScope $scope, int $person_id, int $after = 0 ): array {
		if ( $person_id < 1 || $after < 0 ) {
			throw new InvalidArgumentException( 'Invalid scoped profile value cursor.' );
		}
		return $this->db->rows(
			"SELECT v.id, v.field_id, v.ordinal, v.value_string, v.value_text, v.value_decimal, v.value_date, v.value_boolean FROM %i v INNER JOIN %i f ON f.id = v.field_id INNER JOIN %i p ON p.id = v.person_id WHERE p.organization_id = %d AND f.organization_id = %d AND p.id = %d AND p.status = 'active' AND p.archived_at IS NULL AND f.status = 'active' AND v.id > %d ORDER BY v.id ASC LIMIT 100",
			array( $this->prefix . 'profile_values', $this->prefix . 'profile_fields', $this->prefix . 'persons', $scope->id, $scope->id, $person_id, $after )
		);
	}
}
