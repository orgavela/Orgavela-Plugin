<?php
/**
 * Authoritative, fail-closed object and field policy.
 *
 * @package UOP
 */

namespace UOP\Application\Policy;

use Closure;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The same service must guard Admin, REST, Portal, CSV and background jobs.
 *
 * Order of evaluation (ADR 315): known action, existing account, existing organization,
 * state of the object as stored (never as claimed by the caller), then every way the
 * actor may reach the object: as the person, as a delegate, through an assignment.
 * A field is visible if at least one of these ways allows it.
 */
final class PolicyService {
	/**
	 * Sensitivity classes in ascending order.
	 */
	private const LEVELS = array( 'public', 'internal', 'personal', 'sensitive', 'medical' );
	/**
	 * Roles whose assignment may reach the two highest classes. Any other role is capped at "personal".
	 */
	public const SENSITIVE_ROLES = array( 'org_manager', 'event_manager' );
	/**
	 * What remains possible in an archived organization and on an archived object:
	 * reading, data protection work, taking access away, and managing the organization itself.
	 */
	private const ARCHIVED_ACTIONS = array( 'person.view', 'registration.view', 'audit.view', 'export.create', 'privacy.manage', 'organization.manage', 'delegation.revoke' );

	/**
	 * Injected WordPress capability resolver.
	 *
	 * @var Closure(int,string): bool
	 */
	private Closure $has_capability;

	/**
	 * Injected check that a WordPress account still exists.
	 *
	 * @var Closure(int): bool
	 */
	private Closure $account_exists;

	/**
	 * Initialize required dependencies and validated values.
	 *
	 * @param PersonRepository      $people         Scoped people.
	 * @param DelegationRepository  $delegations    Scoped delegations.
	 * @param AssignmentRepository  $assignments    Scoped assignments.
	 * @param PolicyFactsRepository $facts          Stored state of organizations, events, registrations and forms.
	 * @param callable              $has_capability WordPress capability resolver.
	 * @param callable              $account_exists Tells whether a WordPress account exists.
	 */
	public function __construct(
		private PersonRepository $people,
		private DelegationRepository $delegations,
		private AssignmentRepository $assignments,
		private PolicyFactsRepository $facts,
		callable $has_capability,
		callable $account_exists
	) {
		$this->has_capability = Closure::fromCallable( $has_capability );
		$this->account_exists = Closure::fromCallable( $account_exists );
	}

	/**
	 * Every action with the capability it needs, whether it changes data, whether the
	 * person concerned may do it for themselves, and which delegations allow it.
	 *
	 * @return array<string, array{capability: string, write: bool, subject: bool, delegation: list<string>}>
	 */
	public static function actions(): array {
		$staff   = static fn ( string $capability, bool $write ): array => array(
			'capability' => $capability,
			'write'      => $write,
			'subject'    => false,
			'delegation' => array(),
		);
		$subject = static fn ( string $capability, bool $write, array $delegation ): array => array(
			'capability' => $capability,
			'write'      => $write,
			'subject'    => true,
			'delegation' => $delegation,
		);
		return array(
			'person.create'       => $staff( 'uop_edit_people', true ),
			'person.view'         => $subject( 'uop_view_people', false, array( 'profile_view', 'profile_edit', 'registration_manage' ) ),
			'person.edit'         => $subject( 'uop_edit_people', true, array( 'profile_edit' ) ),
			'person.link'         => $staff( 'uop_manage_organization', true ),
			'organization.manage' => $staff( 'uop_manage_organization', true ),
			'delegation.manage'   => $staff( 'uop_manage_delegations', true ),
			'delegation.revoke'   => $staff( 'uop_manage_delegations', true ),
			'event.manage'        => $staff( 'uop_manage_events', true ),
			'form.manage'         => $staff( 'uop_manage_forms', true ),
			'registration.create' => $subject( 'uop_edit_registrations', true, array( 'registration_manage' ) ),
			'registration.view'   => $subject( 'uop_view_registrations', false, array( 'registration_manage', 'profile_view', 'profile_edit' ) ),
			'registration.cancel' => $subject( 'uop_edit_registrations', true, array( 'registration_manage' ) ),
			'registration.review' => $staff( 'uop_review_registrations', true ),
			'consent.decide'      => $subject( 'uop_record_consents', true, array( 'registration_manage' ) ),
			'consent.withdraw'    => $subject( 'uop_record_consents', true, array( 'registration_manage' ) ),
			'capacity.manage'     => $staff( 'uop_manage_capacity', true ),
			'communication.send'  => $staff( 'uop_send_communications', true ),
			'export.create'       => $staff( 'uop_export_data', false ),
			'privacy.manage'      => $staff( 'uop_manage_privacy', true ),
			'audit.view'          => $staff( 'uop_view_audit', false ),
		);
	}

	/**
	 * Check actor, object and optional field permissions without caching.
	 *
	 * @param Actor            $actor         Acting account.
	 * @param string           $action        Action from the list above.
	 * @param PolicyObject     $domain_object Object reference; its state is looked up, not trusted.
	 * @param ?FieldDefinition $field         Optional field.
	 * @return Decision
	 */
	public function can( Actor $actor, string $action, PolicyObject $domain_object, ?FieldDefinition $field = null ): Decision {
		$access = $this->access( $actor, $action, $domain_object );
		if ( null === $field || ! $access['decision']->allowed ) {
			return $access['decision'];
		}
		return $this->field( $actor, $access, $field );
	}

	/**
	 * Decide many fields of one object with a single evaluation of the object.
	 *
	 * @param Actor        $actor         Acting account.
	 * @param string       $action        Action from the list above.
	 * @param PolicyObject $domain_object Object reference.
	 * @param array        $definitions   Fields by key.
	 * @phpstan-param array<string, FieldDefinition> $definitions
	 * @return array<string, Decision>|null Null when the object itself is not accessible.
	 */
	public function fields( Actor $actor, string $action, PolicyObject $domain_object, array $definitions ): ?array {
		$access = $this->access( $actor, $action, $domain_object );
		if ( ! $access['decision']->allowed ) {
			return null;
		}
		$decisions = array();
		foreach ( $definitions as $key => $definition ) {
			$decisions[ $key ] = $this->field( $actor, $access, $definition );
		}
		return $decisions;
	}

	/**
	 * Tell whether the actor administers the whole site. Such an account reaches every
	 * organization of the site with the highest ceiling, so nothing it grants to itself widens its access.
	 *
	 * @param Actor $actor Acting account.
	 * @return bool
	 */
	public function is_site_administrator( Actor $actor ): bool {
		return $actor->user_id > 0 && ( $this->account_exists )( $actor->user_id ) && ( $this->has_capability )( $actor->user_id, 'uop_manage_settings' );
	}

	/**
	 * What somebody has to reach to let an account act for a person (ADR 315 no. 4 and 9).
	 *
	 * A delegate sees and changes whatever the fields of the person open for delegates, up to the highest
	 * protection level. Who sets a delegation up hands that out, so they have to reach it themselves:
	 * ask `can()` for `delegation.manage` on the person with this field.
	 *
	 * @return FieldDefinition
	 */
	public static function delegation_reach(): FieldDefinition {
		return new FieldDefinition( 'delegation_reach', self::LEVELS[ count( self::LEVELS ) - 1 ], false, false, false, false );
	}

	/**
	 * Evaluate the object once.
	 *
	 * @param Actor        $actor         Acting account.
	 * @param string       $action        Action.
	 * @param PolicyObject $domain_object Object reference.
	 * @return array{decision: Decision, write: bool, self: bool, delegate: bool, represents: bool, ceiling: ?string, via: string}
	 */
	private function access( Actor $actor, string $action, PolicyObject $domain_object ): array {
		$deny    = static fn ( string $reason ): array => array(
			'decision'   => Decision::deny( $reason ),
			'write'      => true,
			'self'       => false,
			'delegate'   => false,
			'represents' => false,
			'ceiling'    => null,
			'via'        => '',
		);
		$actions = self::actions();
		if ( ! isset( $actions[ $action ] ) ) {
			return $deny( 'DENY_CAPABILITY' );
		}
		$rule = $actions[ $action ];
		if ( $actor->user_id < 1 || ! ( $this->account_exists )( $actor->user_id ) ) {
			return $deny( 'DENY_UNAUTHENTICATED' );
		}
		$scope  = new OrgScope( $domain_object->organization_id );
		$status = $this->facts->organization_status( $scope );
		if ( null === $status ) {
			return $deny( 'DENY_ORGANIZATION' );
		}

		// State of the object as stored. A caller may add restrictions, never remove them.
		$archived   = $domain_object->archived || 'active' !== $status;
		$subject_id = $domain_object->subject_person_id ?? ( 'person' === $domain_object->type ? $domain_object->id : null );
		$event_id   = $domain_object->event_post_id ?? ( 'event' === $domain_object->type ? $domain_object->id : 0 );
		$bound      = false;
		if ( 'organization' === $domain_object->type && $domain_object->id !== $scope->id ) {
			return $deny( 'DENY_OBJECT_SCOPE' );
		}
		// A person or an event is its own subject or event; a caller cannot have another one checked in its place.
		if ( ( 'person' === $domain_object->type && $subject_id !== $domain_object->id ) || ( 'event' === $domain_object->type && $event_id !== $domain_object->id ) ) {
			return $deny( 'DENY_OBJECT_SCOPE' );
		}
		if ( 'registration' === $domain_object->type ) {
			$registration = $this->facts->registration( $scope, $domain_object->id );
			if ( null === $registration
				|| ( null !== $domain_object->subject_person_id && $domain_object->subject_person_id !== $registration['person_id'] )
				|| ( null !== $domain_object->event_post_id && $domain_object->event_post_id !== $registration['event_post_id'] ) ) {
				return $deny( 'DENY_OBJECT_SCOPE' );
			}
			$subject_id = $registration['person_id'];
			$event_id   = $registration['event_post_id'];
			$archived   = $archived || $registration['archived'];
			$bound      = true;
		}
		if ( 'delegation' === $domain_object->type ) {
			$represented = $this->facts->delegation_subject( $scope, $domain_object->id );
			if ( null === $represented || ( null !== $domain_object->subject_person_id && $domain_object->subject_person_id !== $represented ) ) {
				return $deny( 'DENY_OBJECT_SCOPE' );
			}
			$subject_id = $represented;
		}
		if ( 'form' === $domain_object->type ) {
			// A form belongs to the organization as a whole. It has no person and no event a caller could add.
			$form_archived = $this->facts->form_archived( $scope, $domain_object->id );
			if ( null === $form_archived || null !== $domain_object->subject_person_id || null !== $domain_object->event_post_id ) {
				return $deny( 'DENY_OBJECT_SCOPE' );
			}
			$archived = $archived || $form_archived;
		}
		if ( null !== $subject_id ) {
			$person = $this->people->by_internal_id( $scope, $subject_id );
			if ( ! $person ) {
				return $deny( 'DENY_OBJECT_SCOPE' );
			}
			$archived = $archived || 'active' !== $person['status'];
		}
		if ( $event_id > 0 && ! $this->facts->event_belongs( $scope, $event_id ) ) {
			return $deny( 'DENY_OBJECT_SCOPE' );
		}
		if ( $archived && ! in_array( $action, self::ARCHIVED_ACTIONS, true ) ) {
			return $deny( 'DENY_ARCHIVED' );
		}

		// Every way the actor may reach the object.
		$self     = false;
		$delegate = false;
		if ( $rule['subject'] && null !== $subject_id ) {
			$own  = $this->people->by_user( $scope, $actor->user_id );
			$self = $own && 'active' === $own['status'] && (int) $own['id'] === $subject_id;
			if ( ! $self ) {
				$delegate = $this->delegations->allows_any( $scope, $actor->user_id, $subject_id, $rule['delegation'], $event_id );
			}
		}
		// ADR 315 no. 15: who represents the person at all, whatever the delegation allows and for whichever event.
		$represents = $delegate;
		if ( $rule['write'] && $rule['subject'] && null !== $subject_id && ! $self && ! $delegate ) {
			$represents = $this->delegations->represents( $scope, $actor->user_id, $subject_id );
		}
		$capable = ( $this->has_capability )( $actor->user_id, $rule['capability'] );
		$ceiling = null;
		$via     = '';
		if ( $capable && ( $this->has_capability )( $actor->user_id, 'uop_manage_settings' ) ) {
			// The site administrator manages every organization of the site, still only with the capability of the action.
			$ceiling = 'medical';
			$via     = 'organization';
		} elseif ( $capable ) {
			$role_capabilities = CapabilityRegistry::roles();
			$in_event          = null;
			foreach ( $this->assignments->active_for( $scope, $actor->user_id ) as $assignment ) {
				$role = (string) $assignment['role_key'];
				if ( ! in_array( $rule['capability'], $role_capabilities[ $role ] ?? array(), true ) ) {
					continue;
				}
				$kind = '';
				if ( 'organization' === $assignment['scope_type'] && 0 === (int) $assignment['scope_id'] ) {
					$kind = 'organization';
				} elseif ( 'event' === $assignment['scope_type'] && $event_id > 0 && (int) $assignment['scope_id'] === $event_id ) {
					// Responsibility for one event reaches only people who take part in it.
					if ( null !== $subject_id && ! $bound ) {
						$in_event ??= $this->facts->person_in_event( $scope, $subject_id, $event_id );
					}
					$kind = ( null === $subject_id || $bound || $in_event ) ? 'event' : '';
				}
				if ( '' === $kind ) {
					continue;
				}
				$candidate = (string) $assignment['sensitivity_ceiling'];
				if ( ! in_array( $role, self::SENSITIVE_ROLES, true ) && self::level( $candidate ) > self::level( 'personal' ) ) {
					$candidate = 'personal';
				}
				if ( self::level( $candidate ) < 0 ) {
					continue;
				}
				if ( null === $ceiling || self::level( $candidate ) > self::level( $ceiling ) ) {
					$ceiling = $candidate;
				}
				if ( 'organization' === $kind || '' === $via ) {
					$via = $kind;
				}
			}
		}

		if ( $self ) {
			$decision = Decision::allow( 'ALLOW_SELF' );
		} elseif ( $delegate ) {
			$decision = Decision::allow( 'ALLOW_DELEGATION' );
		} elseif ( null !== $ceiling ) {
			$decision = Decision::allow( 'event' === $via ? 'ALLOW_EVENT_ASSIGNMENT' : 'ALLOW_ORG_ASSIGNMENT' );
		} elseif ( ! $capable ) {
			// Without the capability, only the person or a delegate could have acted.
			$decision = Decision::deny( $rule['subject'] && null !== $subject_id ? 'DENY_DELEGATION' : 'DENY_CAPABILITY' );
		} else {
			$decision = Decision::deny( 'DENY_OBJECT_SCOPE' );
		}
		return array(
			'decision'   => $decision,
			'write'      => $rule['write'],
			'self'       => $self,
			'delegate'   => $delegate,
			'represents' => $represents,
			'ceiling'    => $ceiling,
			'via'        => $via,
		);
	}

	/**
	 * Decide one field for an object that is accessible. Any one way of access suffices;
	 * none of them is widened by another.
	 *
	 * @param Actor           $actor  Acting account.
	 * @param array           $access Evaluated object access.
	 * @param FieldDefinition $field  Field.
	 * @phpstan-param array{decision: Decision, write: bool, self: bool, delegate: bool, represents: bool, ceiling: ?string, via: string} $access
	 * @return Decision
	 */
	private function field( Actor $actor, array $access, FieldDefinition $field ): Decision {
		$level = self::level( $field->sensitivity );
		if ( $level < 0 ) {
			return Decision::deny( 'DENY_FIELD' );
		}
		if ( $access['self'] && ( $access['write'] ? $field->subject_edit : $field->subject_view ) ) {
			return Decision::allow( 'ALLOW_SELF' );
		}
		if ( $access['delegate'] && ( $access['write'] ? $field->delegate_edit : $field->delegate_view ) ) {
			return Decision::allow( 'ALLOW_DELEGATION' );
		}
		// ADR 315 no. 15: what a field closes for the person and for a delegate, they do not change through a
		// responsibility of their own either. Somebody else enters it; only the site administrator is exempt.
		// A delegate without the permission of this action counts too, for a field that is closed for delegates:
		// a parent who may only register the child does not change the child's date of birth as staff either.
		$closed = $access['self'] || $access['delegate'] || ( $access['represents'] && ! $field->delegate_edit );
		if ( $access['write'] && $closed && ! ( $this->has_capability )( $actor->user_id, 'uop_manage_settings' ) ) {
			return Decision::deny( 'DENY_FIELD' );
		}
		if ( null !== $access['ceiling'] && self::level( $access['ceiling'] ) >= $level ) {
			$sensitive = $level >= self::level( 'sensitive' );
			if ( ! $sensitive || ( $this->has_capability )( $actor->user_id, $access['write'] ? 'uop_edit_sensitive_data' : 'uop_view_sensitive_data' ) ) {
				return Decision::allow( 'event' === $access['via'] ? 'ALLOW_EVENT_ASSIGNMENT' : 'ALLOW_ORG_ASSIGNMENT' );
			}
		}
		return Decision::deny( 'DENY_FIELD' );
	}

	/**
	 * Map a known sensitivity label to its authorization rank.
	 *
	 * @param string $sensitivity Sensitivity class.
	 * @return int Rank, or -1 for an unknown class.
	 */
	public static function level( string $sensitivity ): int {
		$level = array_search( $sensitivity, self::LEVELS, true );
		return false === $level ? -1 : (int) $level;
	}
}
