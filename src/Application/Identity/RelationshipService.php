<?php
/**
 * Audited relationships between people.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RelationshipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A relationship states a fact, for example "is guardian of". It grants nothing.
 * Only a delegation does, and a delegation may name a relationship as its reason.
 */
final class RelationshipService {
	/**
	 * Bind the command boundary.
	 *
	 * @param PersonRepository       $people        Scoped people.
	 * @param RelationshipRepository $relationships Scoped relationships.
	 * @param DelegationRepository   $delegations   Scoped grants.
	 * @param PolicyService          $policy        Authoritative policy.
	 * @param TransactionManager     $tx            Transaction service.
	 * @param AuditWriter            $audit         Audit writer.
	 * @param OutboxRepository       $outbox        Durable domain events.
	 * @param PostCommitPublisher    $publisher     Public post-commit hooks.
	 */
	public function __construct(
		private PersonRepository $people,
		private RelationshipRepository $relationships,
		private DelegationRepository $delegations,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PostCommitPublisher $publisher
	) {}

	/**
	 * Record that one person has a role towards another, for example guardian of a child.
	 *
	 * @param Actor         $manager     Authorized administrative actor.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param PublicId      $from_id     Person who has the role.
	 * @param PublicId      $to_id       Person the role refers to.
	 * @param string        $type        Relationship type.
	 * @param string        $utc_now     Current UTC timestamp.
	 * @param CorrelationId $correlation Command trace.
	 * @return PublicId Public identity of the relationship.
	 * @throws RuntimeException If the people, the type or the permission do not allow it.
	 */
	public function create( Actor $manager, OrgScope $scope, PublicId $from_id, PublicId $to_id, string $type, string $utc_now, CorrelationId $correlation ): PublicId {
		return $this->tx->run(
			function () use ( $manager, $scope, $from_id, $to_id, $type, $utc_now, $correlation ): PublicId {
				$from = $this->people->find( $scope, $from_id );
				$to   = $this->people->find( $scope, $to_id );
				// Both ends are personal data of two people; the actor needs the right for each of them.
				if ( ! $from || ! $to
					|| ! $this->policy->can( $manager, 'delegation.manage', new PolicyObject( $scope->id, 'person', (int) $from['id'] ) )->allowed
					|| ! $this->policy->can( $manager, 'delegation.manage', new PolicyObject( $scope->id, 'person', (int) $to['id'] ) )->allowed ) {
					throw new RuntimeException( 'Relationship not permitted.' );
				}
				try {
					$this->relationships->create( $scope, PublicId::generate(), (int) $from['id'], (int) $to['id'], $type, $utc_now );
				} catch ( InvalidArgumentException ) {
					throw new RuntimeException( 'Relationship not permitted.' );
				}
				$row = $this->relationships->by_edge( $scope, (int) $from['id'], (int) $to['id'], $type );
				if ( ! $row ) {
					throw new RuntimeException( 'Relationship could not be verified.' );
				}
				$public_id = PublicId::from_binary( $row['public_id'] );
				$event     = PublicId::generate();
				$object    = new PolicyObject( $scope->id, 'person', (int) $to['id'] );
				$this->audit->append( $scope, $manager, 'relationship.created', $object, 'success', $correlation, $event, array( 'relationship_type' => $type ) );
				$this->outbox->append( $scope, $event, 'relationship', (int) $row['id'], 'relationship.created', $correlation, array( 'public_id' => $public_id->to_string() ) );
				$this->publisher->after_commit( 'relationship.created', $event, $public_id );
				return $public_id;
			}
		);
	}

	/**
	 * End a relationship. Delegations that name it as their reason are revoked with it.
	 *
	 * @param Actor         $manager     Authorized administrative actor.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param PublicId      $public_id   Relationship.
	 * @param string        $utc_now     Current UTC timestamp.
	 * @param CorrelationId $correlation Command trace.
	 * @throws RuntimeException If the relationship is unknown, already ended or not permitted.
	 */
	public function end( Actor $manager, OrgScope $scope, PublicId $public_id, string $utc_now, CorrelationId $correlation ): void {
		$this->tx->run(
			function () use ( $manager, $scope, $public_id, $utc_now, $correlation ): void {
				$row = $this->relationships->find( $scope, $public_id );
				// Ending takes access away, so it stays possible for archived people.
				if ( ! $row || ! $this->policy->can( $manager, 'delegation.revoke', new PolicyObject( $scope->id, 'person', (int) $row['to_person_id'] ) )->allowed ) {
					throw new RuntimeException( 'Ending the relationship was denied or already processed.' );
				}
				$grants = $this->delegations->unrevoked_for_relationship( $scope, (int) $row['id'] );
				// The end takes the delegations with it; nobody takes away their own (ADR 315 no. 15).
				if ( in_array( $manager->user_id, array_map( 'intval', array_column( $grants, 'actor_user_id' ) ), true ) && ! $this->policy->is_site_administrator( $manager ) ) {
					throw new RuntimeException( 'Revoking a delegation of the own account needs a second manager.' );
				}
				if ( ! $this->relationships->end( $scope, $public_id, $utc_now ) ) {
					throw new RuntimeException( 'Ending the relationship was denied or already processed.' );
				}
				$object = new PolicyObject( $scope->id, 'person', (int) $row['to_person_id'] );
				$event  = PublicId::generate();
				$this->audit->append( $scope, $manager, 'relationship.ended', $object, 'success', $correlation, $event, array( 'relationship_type' => (string) $row['type_key'] ) );
				$this->outbox->append( $scope, $event, 'relationship', (int) $row['id'], 'relationship.ended', $correlation, array( 'public_id' => $public_id->to_string() ) );
				$this->publisher->after_commit( 'relationship.ended', $event, $public_id );
				foreach ( $grants as $grant ) {
					$grant_id = PublicId::from_binary( $grant['public_id'] );
					if ( ! $this->delegations->revoke( $scope, $grant_id, $utc_now ) ) {
						continue;
					}
					$revoked = PublicId::generate();
					$this->audit->append(
						$scope,
						$manager,
						'delegation.revoked',
						new PolicyObject( $scope->id, 'delegation', (int) $grant['id'], (int) $grant['subject_person_id'] ),
						'success',
						$correlation,
						$revoked,
						array(
							'reason_code'    => 'relationship_ended',
							'target_user_id' => (int) $grant['actor_user_id'],
						)
					);
					$this->outbox->append( $scope, $revoked, 'delegation', (int) $grant['id'], 'delegation.revoked', $correlation, array( 'public_id' => $grant_id->to_string() ) );
					$this->publisher->after_commit( 'delegation.revoked', $revoked, $grant_id );
				}
			}
		);
	}
}
