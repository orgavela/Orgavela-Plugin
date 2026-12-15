<?php
/**
 * Reading the people of an organization for who manages them.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use InvalidArgumentException;
use UOP\Application\AccessDeniedException;
use UOP\Application\Identity\CoreFields;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Application\Policy\FieldDefinition;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Policy\ProjectionService;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RelationshipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The list is for an account with a responsibility for the whole organization. One person is for everybody
 * who may see that person; what such a reader gets beyond name and address depends on the rights the reader
 * has for exactly this person (ADR 319). The profile fields of a person are read by ProfileReadService.
 */
final class PersonReadService {
	/**
	 * People on one page.
	 */
	public const PAGE_SIZE = 50;

	/**
	 * Bind persistence and the permission check.
	 *
	 * @param PersonRepository       $people        People of the organization.
	 * @param RelationshipRepository $relationships Who represents whom.
	 * @param DelegationRepository   $delegations   Which account may act for whom.
	 * @param AssignmentRepository   $assignments   Responsibilities of accounts.
	 * @param PolicyService          $policy        Permission check.
	 * @param ProjectionService      $projection    Decides object and fields in one place.
	 */
	public function __construct(
		private PersonRepository $people,
		private RelationshipRepository $relationships,
		private DelegationRepository $delegations,
		private AssignmentRepository $assignments,
		private PolicyService $policy,
		private ProjectionService $projection
	) {}

	/**
	 * Tell whether the account may read the list of people.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return bool
	 */
	public function may_list( Actor $actor, OrgScope $scope ): bool {
		return $this->policy->can( $actor, 'person.view', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
	}

	/**
	 * Tell whether the account may enter a new person.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return bool
	 */
	public function may_create( Actor $actor, OrgScope $scope ): bool {
		return $this->policy->can( $actor, 'person.create', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
	}

	/**
	 * List one page of the people of the organization.
	 *
	 * Name and address are part of an entry when the ceiling of the reader reaches personal data. Without
	 * names the list is in the order of entry and cannot be searched.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param string        $search      Part of a name to look for, or nothing.
	 * @param PublicId|null $after       Last person of the page before; null starts.
	 * @param bool          $linked_only Whether only active people with an account are wanted.
	 * @return array{items:list<array{public_id:string,name:?string,email:?string,linked:bool,status:string,login:?string}>,next_cursor:?string,names:bool}
	 * @throws AccessDeniedException    When the account has no responsibility for the whole organization that lets it see people.
	 * @throws InvalidArgumentException When the person to continue after is not one of this organization, or the search is too long.
	 */
	public function people( Actor $actor, OrgScope $scope, string $search = '', ?PublicId $after = null, bool $linked_only = false ): array {
		$decisions = $this->policy->fields( $actor, 'person.view', new PolicyObject( $scope->id, 'organization', $scope->id ), CoreFields::definitions() );
		if ( null === $decisions ) {
			throw new AccessDeniedException( 'People access denied.' );
		}
		$names  = $decisions['display_name']->allowed;
		$emails = $decisions['primary_email']->allowed;
		$cursor = null === $after ? null : $this->people->find( $scope, $after );
		if ( null !== $after && ! $cursor ) {
			throw new InvalidArgumentException( 'Unknown position in the list of people.' );
		}
		// Who chooses an account by the name of its person has to see which account that is: a name is changed
		// by anybody who edits people, a login is not. Named for who may give responsibilities, as on the page of a person.
		$logins = $linked_only && $this->policy->can( $actor, 'organization.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
		// One row more than the page shows whether another page follows.
		$rows  = $this->people->listing( $scope, $names, trim( $search ), $names && $cursor ? (string) $cursor['display_name'] : null, $cursor ? (int) $cursor['id'] : 0, self::PAGE_SIZE + 1, $linked_only );
		$items = array();
		foreach ( array_slice( $rows, 0, self::PAGE_SIZE ) as $row ) {
			$items[] = array(
				'public_id' => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
				'name'      => $names ? (string) $row['display_name'] : null,
				'email'     => $emails && null !== $row['primary_email'] ? (string) $row['primary_email'] : null,
				'linked'    => null !== $row['wp_user_id'],
				'status'    => (string) $row['status'],
				'login'     => $logins && null !== $row['wp_user_id'] ? self::login( (int) $row['wp_user_id'] ) : null,
			);
		}
		return array(
			'items'       => $items,
			'next_cursor' => count( $rows ) > self::PAGE_SIZE && $items ? $items[ count( $items ) - 1 ]['public_id'] : null,
			'names'       => $names,
		);
	}

	/**
	 * Login name of an account, or nothing when the account is gone.
	 *
	 * @param int $user_id Account.
	 * @return string|null
	 */
	private static function login( int $user_id ): ?string {
		$user = get_userdata( $user_id );
		return $user ? (string) $user->user_login : null;
	}

	/**
	 * Read one person as the account may see that person.
	 *
	 * Everybody who may see the person gets name and address as far as the fields allow, the state and whether
	 * the person has an account. Who else belongs to the person (relationships, delegations) is for a reader
	 * whose responsibility for the whole organization reaches personal data. The account behind the person is
	 * named for who may link or assign, and the responsibilities of that account for who manages the organization.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Person.
	 * @return array<string, mixed>|null Null for a person who does not exist here or whom the account may not see.
	 */
	public function person( Actor $actor, OrgScope $scope, PublicId $uuid ): ?array {
		$row = $this->people->find( $scope, $uuid );
		if ( ! $row ) {
			return null;
		}
		$id     = (int) $row['id'];
		$object = new PolicyObject( $scope->id, 'person', $id );
		$core   = $this->projection->project(
			$actor,
			'person.view',
			$object,
			$uuid,
			CoreFields::definitions(),
			array(
				'display_name'  => (string) $row['display_name'],
				'primary_email' => null === $row['primary_email'] ? null : (string) $row['primary_email'],
			)
		);
		if ( null === $core ) {
			return null;
		}
		$organization = new PolicyObject( $scope->id, 'organization', $scope->id );
		$editable     = $this->policy->fields( $actor, 'person.edit', $object, CoreFields::definitions() );
		$may          = array(
			'edit'      => null !== $editable && array() === array_filter( $editable, static fn ( $decision ): bool => ! $decision->allowed ),
			// Giving an account access to the person takes the reach that account will have (ADR 315 no. 17);
			// taking access away does not.
			'link'      => $this->policy->can( $actor, 'person.link', $object, PolicyService::delegation_reach() )->allowed,
			'unlink'    => $this->policy->can( $actor, 'person.link', $object )->allowed,
			'delegate'  => $this->policy->can( $actor, 'delegation.manage', $object )->allowed,
			'represent' => $this->policy->can( $actor, 'delegation.manage', $object, PolicyService::delegation_reach() )->allowed,
			'revoke'    => $this->policy->can( $actor, 'delegation.revoke', $object )->allowed,
			'assign'    => $this->policy->can( $actor, 'organization.manage', $organization )->allowed,
		);
		$user_id = (int) $row['wp_user_id'];
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$staff   = $this->policy->fields( $actor, 'person.view', $organization, CoreFields::definitions() );
		$others  = null !== $staff && $staff['display_name']->allowed;
		$person  = array(
			'public_id'     => $uuid->to_string(),
			'name'          => $core['fields']['display_name'] ?? null,
			'email'         => $core['fields']['primary_email'] ?? null,
			'email_visible' => array_key_exists( 'primary_email', $core['fields'] ),
			'status'        => (string) $row['status'],
			'version'       => (int) $row['version'],
			'linked'        => $user_id > 0,
			'may'           => $may,
			'account'       => null,
			'relationships' => null,
			'delegations'   => null,
			'represents'    => null,
			'assignments'   => null,
			'ceilings'      => array(),
		);
		if ( $user_id > 0 && ( $may['unlink'] || $may['assign'] ) ) {
			$person['account'] = array(
				'user_id' => $user_id,
				'login'   => $user ? (string) $user->user_login : '',
			);
		}
		if ( $others ) {
			$person['relationships'] = array();
			foreach ( $this->relationships->for_person( $scope, $id ) as $edge ) {
				$acts                      = (int) $edge['from_person_id'] === $id;
				$person['relationships'][] = array(
					'public_id' => PublicId::from_binary( (string) $edge['public_id'] )->to_string(),
					'type'      => (string) $edge['type_key'],
					// Whether this person is the one who represents, or the one who is represented.
					'acts'      => $acts,
					'other'     => array(
						'public_id' => PublicId::from_binary( (string) $edge[ $acts ? 'to_public_id' : 'from_public_id' ] )->to_string(),
						'name'      => (string) $edge[ $acts ? 'to_name' : 'from_name' ],
					),
				);
			}
			$person['delegations'] = array();
			foreach ( $this->delegations->for_subject( $scope, $id ) as $grant ) {
				$holder                  = $may['delegate'] || $may['revoke'] ? get_userdata( (int) $grant['actor_user_id'] ) : false;
				$person['delegations'][] = self::grant( $grant ) + array(
					'relationship' => null === $grant['relationship_public_id'] ? null : PublicId::from_binary( (string) $grant['relationship_public_id'] )->to_string(),
					'holder'       => null === $grant['holder_public_id'] ? null : array(
						'public_id' => PublicId::from_binary( (string) $grant['holder_public_id'] )->to_string(),
						'name'      => (string) $grant['holder_name'],
					),
					'account'      => $holder ? (string) $holder->user_login : null,
				);
			}
			$person['represents'] = array();
			foreach ( $user_id > 0 ? $this->delegations->held_by( $scope, $user_id ) : array() as $grant ) {
				$person['represents'][] = self::grant( $grant ) + array(
					'subject' => array(
						'public_id' => PublicId::from_binary( (string) $grant['subject_public_id'] )->to_string(),
						'name'      => (string) $grant['subject_name'],
					),
				);
			}
		}
		if ( $may['assign'] ) {
			$roles = CapabilityRegistry::roles();
			foreach ( array( 'public', 'internal', 'personal', 'sensitive', 'medical' ) as $ceiling ) {
				// Nobody hands out a higher ceiling than their own; the service decides the same way.
				if ( $this->policy->can( $actor, 'organization.manage', $organization, new FieldDefinition( 'assignment_ceiling', $ceiling, false, false, false, false ) )->allowed ) {
					$person['ceilings'][] = $ceiling;
				}
			}
			$person['assignments'] = array();
			foreach ( $user_id > 0 ? $this->assignments->for_account( $scope, $user_id ) : array() as $assignment ) {
				$role                    = (string) $assignment['role_key'];
				$missing                 = array_filter( $roles[ $role ] ?? array(), static fn ( string $capability ): bool => ! $user || ! user_can( $user, $capability ) );
				$person['assignments'][] = array(
					'role'           => $role,
					'scope_type'     => (string) $assignment['scope_type'],
					'scope_id'       => (int) $assignment['scope_id'],
					'ceiling'        => (string) $assignment['sensitivity_ceiling'],
					'valid_from'     => null === $assignment['valid_from'] ? null : (string) $assignment['valid_from'],
					'valid_to'       => null === $assignment['valid_to'] ? null : (string) $assignment['valid_to'],
					// An assignment works only together with the rights of WordPress its role needs (ADR 315 no. 3).
					'wordpress_role' => array() === $missing,
				);
			}
		}
		return $person;
	}

	/**
	 * What every delegation says, whoever it is listed for.
	 *
	 * @param array<string, mixed> $grant Stored row.
	 * @return array{public_id:string,permission:string,scope_type:string,scope_id:int,valid_from:?string,valid_to:?string}
	 */
	private static function grant( array $grant ): array {
		return array(
			'public_id'  => PublicId::from_binary( (string) $grant['public_id'] )->to_string(),
			'permission' => (string) $grant['permission_set'],
			'scope_type' => (string) $grant['scope_type'],
			'scope_id'   => (int) $grant['scope_id'],
			'valid_from' => null === $grant['valid_from'] ? null : (string) $grant['valid_from'],
			'valid_to'   => null === $grant['valid_to'] ? null : (string) $grant['valid_to'],
		);
	}
}
