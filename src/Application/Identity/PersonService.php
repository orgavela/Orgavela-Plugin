<?php
/**
 * Audited organization-scoped person commands.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Person records have no implicit account from an email address. */
final class PersonService {
	/**
	 * Bind scoped infrastructure and policy.
	 *
	 * @param PersonRepository    $people      Person persistence.
	 * @param PolicyService       $policy      Authorization boundary.
	 * @param TransactionManager  $tx          Transaction boundary.
	 * @param AuditWriter         $audit       Durable audit log.
	 * @param OutboxRepository    $outbox      Durable outbox.
	 * @param PostCommitPublisher $publisher   Best-effort public hooks.
	 */
	public function __construct(
		private PersonRepository $people,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PostCommitPublisher $publisher
	) {}

	/**
	 * Create an organization-owned person after authoritative policy checks.
	 *
	 * @param Actor         $actor       Request actor.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param string        $name        Validated display name.
	 * @param string|null   $email       Optional contact email, never an identity key.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Command trace.
	 * @return PublicId
	 * @throws RuntimeException If the actor lacks permission.
	 */
	public function create( Actor $actor, OrgScope $scope, string $name, ?string $email, string $utc_now, CorrelationId $correlation ): PublicId {
		$permission = new PolicyObject( $scope->id, 'organization', $scope->id );
		if ( ! $this->policy->can( $actor, 'person.create', $permission )->allowed ) {
			throw new RuntimeException( 'Person creation not permitted.' );
		}
		$person_uuid = PublicId::generate();
		$event_uuid  = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $name, $email, $utc_now, $correlation, $person_uuid, $event_uuid ): void {
				$this->people->create( $scope, $person_uuid, $name, $email, $utc_now );
				$row = $this->people->find( $scope, $person_uuid );
				if ( ! $row ) {
					throw new RuntimeException( 'Created person could not be reloaded.' );
				}
				$object = new PolicyObject( $scope->id, 'person', (int) $row['id'] );
				$this->audit->append( $scope, $actor, 'person.created', $object, 'success', $correlation, $event_uuid );
				$this->outbox->append( $scope, $event_uuid, 'person', (int) $row['id'], 'person.created', $correlation, array( 'public_id' => $person_uuid->to_string() ) );
				$this->publisher->after_commit( 'person.created', $event_uuid, $person_uuid );
			}
		);
		return $person_uuid;
	}

	/**
	 * Change name and contact address of a person.
	 *
	 * Somebody with a responsibility for the person does that. The person and a delegate do not, and their own
	 * responsibility does not open it for them either (ADR 315 no. 15); only the site administrator is exempt.
	 * Who may not change the person gets one and the same refusal, whether the person exists or not.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $person_id   Person.
	 * @param int           $expected    Version the change started from.
	 * @param string        $name        Display name.
	 * @param string|null   $email       Contact address, or nothing. Never a key to an account.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return bool Whether anything changed. Saving what is stored already changes nothing and writes no entry.
	 * @throws AccessDeniedException    When the account may not change the person.
	 * @throws ConflictException        When the person changed since the version given.
	 * @throws InvalidArgumentException When the name or the address is not valid.
	 * @throws RuntimeException         When the organization has no such person.
	 */
	public function update( Actor $actor, OrgScope $scope, PublicId $person_id, int $expected, string $name, ?string $email, string $utc_now, CorrelationId $correlation ): bool {
		return $this->tx->run(
			function () use ( $actor, $scope, $person_id, $expected, $name, $email, $utc_now, $correlation ): bool {
				$row = $this->people->lock( $scope, $person_id );
				if ( ! $row ) {
					// Only who could change a person of this organization learns that this one does not exist.
					if ( ! $this->policy->can( $actor, 'person.edit', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
						throw new AccessDeniedException( 'Person access denied.' );
					}
					throw new RuntimeException( 'Person unavailable.' );
				}
				$object    = new PolicyObject( $scope->id, 'person', (int) $row['id'] );
				$decisions = $this->policy->fields( $actor, 'person.edit', $object, CoreFields::definitions() );
				if ( null === $decisions ) {
					throw new AccessDeniedException( 'Person access denied.' );
				}
				foreach ( $decisions as $decision ) {
					if ( ! $decision->allowed ) {
						throw new AccessDeniedException( 'Person access denied.' );
					}
				}
				if ( (int) $row['version'] !== $expected ) {
					// Before anything is said about the content: who worked from an old state reads the new one first.
					throw new ConflictException( 'Stale person version.' );
				}
				$email = trim( (string) $email );
				if ( $name === $row['display_name'] && $email === (string) $row['primary_email'] ) {
					// Nothing changes: no new version, and no entry that says something was saved.
					return false;
				}
				if ( ! $this->people->update( $scope, $person_id, $expected, $name, $email, $utc_now ) ) {
					throw new ConflictException( 'Stale person version.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'person.updated', $object, 'success', $correlation, $event, array( 'version' => $expected + 1 ) );
				$this->outbox->append( $scope, $event, 'person', (int) $row['id'], 'person.updated', $correlation, array( 'public_id' => $person_id->to_string() ) );
				$this->publisher->after_commit( 'person.updated', $event, $person_id );
				return true;
			}
		);
	}
}
