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
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;
use UOP\Infrastructure\Database\ProfileFieldRepository;
use UOP\Infrastructure\Database\ProfileValueRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Nothing about a field, a person or a state is taken from a request without being named here. */
final class ProfileService {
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
	 */
	public function __construct(
		private ProfileFieldRepository $fields,
		private ProfileValueRepository $values,
		private PersonRepository $people,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PolicyFactsRepository $facts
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
	 * @throws AccessDeniedException When the account may not manage the organization.
	 * @throws ConflictException     When the organization already has a field with this key.
	 * @throws RuntimeException      When the organization is archived: it is still managed, but gets nothing new.
	 */
	public function define( Actor $actor, OrgScope $scope, array $definition, string $utc_now, CorrelationId $correlation ): PublicId {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize_definition( $actor, $object );
		FieldRules::validate( $definition );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $definition, $utc_now, $correlation, $uuid, $object ): void {
				$this->authorize_definition( $actor, $object );
				if ( 'active' !== $this->facts->organization_status( $scope ) ) {
					throw new RuntimeException( 'The organization is not active.' );
				}
				if ( $this->fields->key_taken( $scope, (string) $definition['key'] ) ) {
					throw new ConflictException( 'A profile field with this key exists.' );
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
