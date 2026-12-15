<?php
/**
 * Reading the profile fields of an organization as definitions, without any value.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use UOP\Application\Policy\Actor;
use UOP\Application\Policy\FieldDefinition;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\ProfileFieldRepository;
use UOP\Infrastructure\Database\ProfileFieldRow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A definition says what is asked about people, not what somebody answered. */
final class ProfileFieldReadService {
	/**
	 * Bind persistence and the permission check.
	 *
	 * @param ProfileFieldRepository $fields Field definitions.
	 * @param PolicyService          $policy Permission check.
	 */
	public function __construct( private ProfileFieldRepository $fields, private PolicyService $policy ) {}

	/**
	 * Tell whether the account may define profile fields for the organization.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return bool
	 */
	public function may_define( Actor $actor, OrgScope $scope ): bool {
		return $this->policy->can( $actor, 'organization.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
	}

	/**
	 * Name the protection levels the account may give a field: the ones its own responsibility reaches.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return list<string> From "public" upwards; empty when the account may not define fields.
	 */
	public function reach( Actor $actor, OrgScope $scope ): array {
		$organization = new PolicyObject( $scope->id, 'organization', $scope->id );
		$levels       = array();
		foreach ( array( 'public', 'internal', 'personal', 'sensitive', 'medical' ) as $level ) {
			if ( $this->policy->can( $actor, 'organization.manage', $organization, new FieldDefinition( 'reach', $level, false, false, false, false ) )->allowed ) {
				$levels[] = $level;
			}
		}
		return $levels;
	}

	/**
	 * List the profile fields of the organization in the order of their keys, archived ones included.
	 *
	 * Readable for who manages the organization and for who manages its forms: a form asks for profile fields.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return list<array<string, mixed>>|null Null when the account may read neither.
	 */
	public function fields( Actor $actor, OrgScope $scope ): ?array {
		$organization = new PolicyObject( $scope->id, 'organization', $scope->id );
		if ( ! $this->may_define( $actor, $scope ) && ! $this->policy->can( $actor, 'form.manage', $organization )->allowed ) {
			return null;
		}
		$reach = $this->reach( $actor, $scope );
		return array_map( static fn ( array $row ): array => self::item( $row, $reach ), $this->fields->all( $scope ) );
	}

	/**
	 * Read one profile field of the organization.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Profile field.
	 * @return array<string, mixed>|null Null when the account may not read the fields, or the field does not exist
	 *                                   in the organization. The answer is the same.
	 */
	public function field( Actor $actor, OrgScope $scope, PublicId $uuid ): ?array {
		$organization = new PolicyObject( $scope->id, 'organization', $scope->id );
		if ( ! $this->may_define( $actor, $scope ) && ! $this->policy->can( $actor, 'form.manage', $organization )->allowed ) {
			return null;
		}
		foreach ( $this->fields->all( $scope ) as $row ) {
			if ( $uuid->to_binary() === (string) $row['public_id'] ) {
				return self::item( $row, $this->reach( $actor, $scope ) );
			}
		}
		return null;
	}

	/**
	 * Shape one field for a reader.
	 *
	 * @param array<string, mixed> $row   Stored row.
	 * @param array                $reach Protection levels the reader may give a field.
	 * @phpstan-param list<string> $reach
	 * @return array<string, mixed>
	 */
	private static function item( array $row, array $reach ): array {
		$definition = ProfileFieldRow::definition( $row );
		return array_merge(
			$definition,
			array(
				'public_id'  => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
				'status'     => (string) $row['status'],
				'state'      => ProfileFieldRow::state( $row ),
				// Who does not reach the protection level of a field does not change it (ADR 320 no. 2).
				'may_change' => in_array( $definition['sensitivity'], $reach, true ),
			)
		);
	}
}
