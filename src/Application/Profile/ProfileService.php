<?php
/**
 * Defining the profile fields of an organization and changing the profile values of its people.
 *
 * @package UOP
 */

namespace UOP\Application\Profile;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\FieldDefinition;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Profiles\FieldRules;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;
use UOP\Infrastructure\Database\ProfileFieldRepository;
use UOP\Infrastructure\Database\ProfileFieldRow;
use UOP\Infrastructure\Database\ProfileValueRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Nothing about a field, a person or a state is taken from a request without being named here. */
final class ProfileService {
	/**
	 * Highest number of profile fields of an organization, archived ones included.
	 */
	public const MAX_FIELDS = 500;

	/**
	 * Bind persistence, the permission check and the transaction.
	 *
	 * @param ProfileFieldRepository $fields Field definitions.
	 * @param ProfileValueRepository $values Typed values.
	 * @param PersonRepository       $people People of the organization.
	 * @param PolicyService          $policy Permission check for objects and fields.
	 * @param TransactionManager     $tx     Transaction boundary.
	 * @param AuditWriter            $audit  Audit log.
	 * @param OutboxRepository       $outbox Events stored with the change.
	 * @param PolicyFactsRepository  $facts  State of the organization as stored.
	 * @param DelegationRepository   $delegations Who acts for whom.
	 */
	public function __construct(
		private ProfileFieldRepository $fields,
		private ProfileValueRepository $values,
		private PersonRepository $people,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PolicyFactsRepository $facts,
		private DelegationRepository $delegations
	) {}

	/**
	 * Define a profile field of the organization.
	 *
	 * @param Actor                $actor       Acting account.
	 * @param OrgScope             $scope       Organization.
	 * @param array<string, mixed> $definition  Definition as FieldRules::validate() accepts it.
	 * @param string               $utc_now     UTC timestamp.
	 * @param CorrelationId        $correlation Trace of the request.
	 * @return PublicId Public id of the new field.
	 * @throws AccessDeniedException When the account may not manage the organization, or does not reach the
	 *                               protection level of the field itself (ADR 320 no. 2).
	 * @throws ConflictException     When the organization already has a field with this key.
	 * @throws RuntimeException      When the organization is archived: it is still managed, but gets nothing new.
	 */
	public function define( Actor $actor, OrgScope $scope, array $definition, string $utc_now, CorrelationId $correlation ): PublicId {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize_definition( $actor, $object );
		// Before anything about the content: who does not reach the level asked for learns nothing by trying.
		$level = array_key_exists( 'sensitivity', $definition ) ? $definition['sensitivity'] : 'personal';
		if ( is_string( $level ) && in_array( $level, FieldRules::LEVELS, true ) ) {
			$this->require_reach( $actor, $object, $level );
		}
		FieldRules::validate( $definition );
		$definition = FieldRules::with_defaults( $definition );
		$uuid       = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $definition, $utc_now, $correlation, $uuid, $object ): void {
				$this->authorize_definition( $actor, $object );
				$this->require_reach( $actor, $object, (string) $definition['sensitivity'] );
				if ( 'active' !== $this->facts->organization_status( $scope ) ) {
					throw new RuntimeException( 'The organization is not active.' );
				}
				if ( $this->fields->key_taken( $scope, (string) $definition['key'] ) ) {
					throw new ConflictException( 'A profile field with this key exists.' );
				}
				// Lists of fields are read whole; the number an organization can have is what keeps them whole.
				if ( $this->fields->count( $scope ) >= self::MAX_FIELDS ) {
					throw new ConflictException( 'The organization has the highest number of profile fields.' );
				}
				// The check above answers the usual case; the insert itself answers a request that took the key in between.
				if ( ! $this->fields->create( $scope, $uuid, $definition, $utc_now ) ) {
					throw new ConflictException( 'A profile field with this key exists.' );
				}
				$row = $this->fields->find( $scope, $uuid );
				if ( ! $row ) {
					throw new RuntimeException( 'Profile field could not be loaded.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'profile.field_created', $object, 'success', $correlation, $event, array( 'field_key' => (string) $definition['key'] ) );
				$this->outbox->append( $scope, $event, 'profile_field', (int) $row['id'], 'profile.field_created', $correlation, array( 'public_id' => $uuid->to_string() ) );
			}
		);
		return $uuid;
	}

	/**
	 * Change what may change about a profile field: label, protection level, who sees and changes it, the notes
	 * on purpose and retention, and further options. Key and type stay; an option that exists stays too.
	 *
	 * @param Actor                $actor       Acting account.
	 * @param OrgScope             $scope       Organization.
	 * @param PublicId             $field_id    Profile field.
	 * @param string               $expected    State of the field the change was made on, see ProfileFieldRow::state().
	 * @param array<string, mixed> $changes     Properties to set; what is not named stays.
	 * @param string               $utc_now     UTC timestamp.
	 * @param CorrelationId        $correlation Trace of the request.
	 * @return bool False when the field is stored like this already; nothing was written then.
	 * @throws AccessDeniedException    When the account may not manage the organization, or does not reach the
	 *                                  protection level the field has or is to get.
	 * @throws ConflictException        When the field was changed in the meantime.
	 * @throws InvalidArgumentException When the changes name the key or the type, drop an option or break a rule
	 *                                  of FieldRules.
	 * @throws RuntimeException         When the field does not exist in the organization or is archived.
	 */
	public function change( Actor $actor, OrgScope $scope, PublicId $field_id, string $expected, array $changes, string $utc_now, CorrelationId $correlation ): bool {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize_definition( $actor, $object );
		return $this->tx->run(
			function () use ( $actor, $scope, $field_id, $expected, $changes, $utc_now, $correlation, $object ): bool {
				$this->authorize_definition( $actor, $object );
				if ( array_diff( array_keys( $changes ), array( 'label', 'sensitivity', 'subject_view', 'subject_edit', 'delegate_view', 'delegate_edit', 'privacy_purpose', 'lawful_basis_note', 'retention_class', 'options' ) ) ) {
					throw new InvalidArgumentException( 'Key and type of a profile field do not change.' );
				}
				$row = $this->fields->lock( $scope, $field_id );
				if ( ! $row ) {
					throw new RuntimeException( 'Profile field unavailable.' );
				}
				$before = ProfileFieldRow::definition( $row );
				// Before anything about state or content: who does not reach the field as it is learns nothing by trying.
				$this->require_reach( $actor, $object, (string) $before['sensitivity'] );
				if ( 'active' !== $row['status'] ) {
					throw new RuntimeException( 'Profile field unavailable.' );
				}
				if ( ! hash_equals( ProfileFieldRow::state( $row ), $expected ) ) {
					throw new ConflictException( 'Stale profile field.' );
				}
				$after = array_merge( $before, $changes );
				FieldRules::validate( $after );
				if ( array_diff( $before['options'], $after['options'] ) ) {
					// A value that names the option is stored for somebody, or will be read by a form that offers it.
					throw new InvalidArgumentException( 'An option of a profile field is not removed.' );
				}
				$this->require_reach( $actor, $object, (string) $after['sensitivity'] );
				if ( $after === $before ) {
					return false;
				}
				$this->require_distance( $actor, $scope, $before, $after );
				$this->fields->update( $scope, (int) $row['id'], $after, $utc_now );
				$event = PublicId::generate();
				$this->audit->append(
					$scope,
					$actor,
					'profile.field_changed',
					$object,
					'success',
					$correlation,
					$event,
					array(
						'field_key'            => $before['key'],
						'previous_sensitivity' => $before['sensitivity'],
						'sensitivity'          => $after['sensitivity'],
						// What the person and a delegate could do before and can do now: no content, but the log shows
						// when a closed field was opened, for how long, and by whom.
						'previous_access'      => self::access( $before ),
						'access'               => self::access( $after ),
					)
				);
				$this->outbox->append( $scope, $event, 'profile_field', (int) $row['id'], 'profile.field_changed', $correlation, array( 'public_id' => $field_id->to_string() ) );
				return true;
			}
		);
	}

	/**
	 * Archive a profile field, or take an archived one back into use. An archived field takes no new values and
	 * is not offered for new forms; what is stored stays stored.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $field_id    Profile field.
	 * @param bool          $archived    True to archive, false to take back into use.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return bool False when the field is in that state already; nothing was written then.
	 * @throws AccessDeniedException When the account may not manage the organization, or does not reach the
	 *                               protection level of the field.
	 * @throws RuntimeException      When the field does not exist in the organization.
	 */
	public function archive( Actor $actor, OrgScope $scope, PublicId $field_id, bool $archived, string $utc_now, CorrelationId $correlation ): bool {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize_definition( $actor, $object );
		return $this->tx->run(
			function () use ( $actor, $scope, $field_id, $archived, $utc_now, $correlation, $object ): bool {
				$this->authorize_definition( $actor, $object );
				$row = $this->fields->lock( $scope, $field_id );
				if ( ! $row ) {
					throw new RuntimeException( 'Profile field unavailable.' );
				}
				$this->require_reach( $actor, $object, (string) $row['sensitivity'] );
				$status = $archived ? 'archived' : 'active';
				if ( $status === $row['status'] ) {
					return false;
				}
				$this->fields->set_status( $scope, (int) $row['id'], $status, $utc_now );
				$name  = $archived ? 'profile.field_archived' : 'profile.field_restored';
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, $name, $object, 'success', $correlation, $event, array( 'field_key' => (string) $row['field_key'] ) );
				$this->outbox->append( $scope, $event, 'profile_field', (int) $row['id'], $name, $correlation, array( 'public_id' => $field_id->to_string() ) );
				return true;
			}
		);
	}

	/**
	 * Replace the value of one profile field of one person. Null clears the field;
	 * an empty text and "no" are values.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $person_id   Person.
	 * @param PublicId      $field_id    Profile field.
	 * @param mixed         $input       Value in the type of the field.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @throws AccessDeniedException When the account may not change this field of this person. The answer is the
	 *                               same whether person and field exist or not.
	 * @throws RuntimeException      When the account may change profiles and the person or the field is not available.
	 */
	public function replace_value( Actor $actor, OrgScope $scope, PublicId $person_id, PublicId $field_id, mixed $input, string $utc_now, CorrelationId $correlation ): void {
		$this->tx->run(
			function () use ( $actor, $scope, $person_id, $field_id, $input, $utc_now, $correlation ): void {
				$person = $this->people->find( $scope, $person_id );
				$field  = $this->fields->find( $scope, $field_id );
				if ( ! $person || 'active' !== $person['status'] || null !== $person['archived_at'] || ! $field || 'active' !== $field['status'] ) {
					// Only who may change the profiles of the organization learns that something is missing.
					if ( ! $this->policy->can( $actor, 'person.edit', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
						throw new AccessDeniedException( 'Profile field edit denied.' );
					}
					throw new RuntimeException( 'Profile field unavailable.' );
				}
				$policy = new FieldDefinition( (string) $field['field_key'], (string) $field['sensitivity'], (bool) $field['subject_view'], (bool) $field['subject_edit'], (bool) $field['delegate_view'], (bool) $field['delegate_edit'] );
				// Named as its own subject, so that the audit log can be read by person.
				$object = new PolicyObject( $scope->id, 'person', (int) $person['id'], (int) $person['id'] );
				if ( ! $this->policy->can( $actor, 'person.edit', $object, $policy )->allowed ) {
					throw new AccessDeniedException( 'Profile field edit denied.' );
				}
				$settings = json_decode( (string) $field['settings_json'], true, 32 );
				$options  = is_array( $settings ) && is_array( $settings['options'] ?? null ) ? array_values( array_filter( $settings['options'], 'is_string' ) ) : array();
				$values   = FieldRules::normalize( (string) $field['data_type'], $input, $options );
				if ( ConditionEngine::BIRTH_DATE_FIELD === $field['field_key'] && $values ) {
					self::require_plausible_birth_date( (string) $values[0]['value'], $utc_now );
				}
				$this->values->replace( $scope, (int) $person['id'], (int) $field['id'], $values, $utc_now );
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'profile.value_changed', $object, 'success', $correlation, $event, array( 'field_key' => (string) $field['field_key'] ) );
				$this->outbox->append( $scope, $event, 'person', (int) $person['id'], 'profile.value_changed', $correlation, array( 'public_id' => $person_id->to_string() ) );
			}
		);
	}

	/**
	 * Refuse a date of birth that lies in the future or further back than anybody lives. Age rules rest on it,
	 * and a year typed as "14" would otherwise count as two thousand years old.
	 *
	 * @param string $date    Date of birth as YYYY-MM-DD.
	 * @param string $utc_now UTC timestamp.
	 * @throws InvalidArgumentException When the date is not plausible.
	 */
	private static function require_plausible_birth_date( string $date, string $utc_now ): void {
		// One day of tolerance: somewhere on earth it is already tomorrow.
		$today    = new DateTimeImmutable( substr( $utc_now, 0, 10 ), new DateTimeZone( 'UTC' ) );
		$latest   = $today->modify( '+1 day' )->format( 'Y-m-d' );
		$earliest = $today->modify( '-' . ConditionEngine::MAX_AGE . ' years' )->format( 'Y-m-d' );
		if ( $date > $latest || $date < $earliest ) {
			throw new InvalidArgumentException( 'The date of birth is not plausible.' );
		}
	}

	/**
	 * Refuse who does not reach the protection level of a field (ADR 320 no. 2). Who defines a field decides who
	 * reads its values: a protection level set lower opens them. Nobody hands out more than they reach themselves.
	 *
	 * @param Actor        $actor         Acting account.
	 * @param PolicyObject $domain_object Organization.
	 * @param string       $level         Protection level the field has or is to get.
	 * @throws AccessDeniedException When the responsibility of the account ends below the protection level.
	 */
	private function require_reach( Actor $actor, PolicyObject $domain_object, string $level ): void {
		$field = new FieldDefinition( 'reach', $level, false, false, false, false );
		if ( ! $this->policy->can( $actor, 'organization.manage', $domain_object, $field )->allowed ) {
			throw new AccessDeniedException( 'Profile definition beyond the own protection level.' );
		}
	}

	/**
	 * Refuse who would open a field for themselves (ADR 320 no. 3, ADR 315 no. 15).
	 *
	 * What a field closes for the person and for a delegate, they do not change through a responsibility of their
	 * own. The same responsibility must not lift that for a moment by changing the field: who is a person of the
	 * organization opens no field for the person, and who acts for somebody opens none for a delegate. A second
	 * manager or the administrator of the website does that.
	 *
	 * @param Actor                $actor  Acting account.
	 * @param OrgScope             $scope  Organization.
	 * @param array<string, mixed> $before Definition as stored.
	 * @param array<string, mixed> $after  Definition as it would be stored.
	 * @throws AccessDeniedException When the change opens the field for a party the account belongs to.
	 */
	private function require_distance( Actor $actor, OrgScope $scope, array $before, array $after ): void {
		$opens = static fn ( string $party ): bool => ( $after[ $party . '_view' ] && ! $before[ $party . '_view' ] ) || ( $after[ $party . '_edit' ] && ! $before[ $party . '_edit' ] );
		if ( ( ! $opens( 'subject' ) && ! $opens( 'delegate' ) ) || $this->policy->is_site_administrator( $actor ) ) {
			return;
		}
		if ( ( $opens( 'subject' ) && null !== $this->people->by_user( $scope, $actor->user_id ) )
			|| ( $opens( 'delegate' ) && $this->delegations->held_by( $scope, $actor->user_id ) ) ) {
			throw new AccessDeniedException( 'Opening a field for the own account needs a second manager.' );
		}
	}

	/**
	 * Name what the person and a delegate may do with a field, for the audit log.
	 *
	 * @param array<string, mixed> $definition Definition with every property set.
	 * @return string For example "subject:both delegate:none".
	 */
	private static function access( array $definition ): string {
		$name = static fn ( string $party ): string => ! $definition[ $party . '_view' ] ? 'none' : ( $definition[ $party . '_edit' ] ? 'both' : 'view' );
		return 'subject:' . $name( 'subject' ) . ' delegate:' . $name( 'delegate' );
	}

	/**
	 * Refuse who may not manage the organization.
	 *
	 * @param Actor        $actor  Acting account.
	 * @param PolicyObject $domain_object Organization.
	 * @throws AccessDeniedException When the account may not manage the organization.
	 */
	private function authorize_definition( Actor $actor, PolicyObject $domain_object ): void {
		if ( ! $this->policy->can( $actor, 'organization.manage', $domain_object )->allowed ) {
			throw new AccessDeniedException( 'Profile definition denied.' );
		}
	}
}
