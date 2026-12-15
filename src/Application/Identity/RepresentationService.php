<?php
/**
 * Setting up that one person acts for another, in one step.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use InvalidArgumentException;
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
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RelationshipRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A parent who registers a child needs two things: the relationship, which states a fact and grants nothing,
 * and delegations to the parent's account, which name that relationship as their reason. This service records
 * both or neither. The parts are the ones RelationshipService and DelegationService record one by one, with the
 * same rules, the same entries in the log and the same events.
 */
final class RepresentationService {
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
	 * Record that one person represents another and let the account of the first act for the second.
	 *
	 * The delegations hold for the whole organization, at once and until revoked. Setting up what exists
	 * already sets it to exactly this state. Nobody sets up their own account as the representative
	 * (ADR 315 no. 9); the site administrator is exempt.
	 *
	 * Who may not manage delegations for both people gets one and the same refusal, whether they exist or not.
	 *
	 * @param Actor         $manager           Acting account.
	 * @param OrgScope      $scope             Organization.
	 * @param PublicId      $representative_id Person who represents; has to be linked to an account.
	 * @param PublicId      $subject_id        Person who is represented, for example the child.
	 * @param string        $type              Relationship type.
	 * @param array         $permissions       Permission sets the account gets.
	 * @param string        $utc_now           Current UTC timestamp.
	 * @param CorrelationId $correlation       Trace of the request.
	 * @phpstan-param list<string> $permissions
	 * @return PublicId Public identity of the relationship.
	 * @throws AccessDeniedException    When the account may not do this, for these people or for its own account.
	 * @throws ConflictException        When the representative has no account.
	 * @throws InvalidArgumentException When the type or a permission set is unknown, none is given, or both people are the same.
	 */
	public function set_up( Actor $manager, OrgScope $scope, PublicId $representative_id, PublicId $subject_id, string $type, array $permissions, string $utc_now, CorrelationId $correlation ): PublicId {
		return $this->tx->run(
			function () use ( $manager, $scope, $representative_id, $subject_id, $type, $permissions, $utc_now, $correlation ): PublicId {
				$from = $this->people->lock( $scope, $representative_id );
				$to   = $this->people->find( $scope, $subject_id );
				// Both ends are personal data of two people; the actor needs the right for each of them. For the person
				// represented the actor has to reach what a delegate reaches: nobody hands out more than they hold.
				if ( ! $from || ! $to
					|| ! $this->policy->can( $manager, 'delegation.manage', new PolicyObject( $scope->id, 'person', (int) $from['id'] ) )->allowed
					|| ! $this->policy->can( $manager, 'delegation.manage', new PolicyObject( $scope->id, 'person', (int) $to['id'] ), PolicyService::delegation_reach() )->allowed ) {
					throw new AccessDeniedException( 'Representation not permitted.' );
				}
				$wanted = array_values( array_intersect( DelegationRepository::PERMISSIONS, $permissions ) );
				if ( (int) $from['id'] === (int) $to['id'] || ! in_array( $type, RelationshipRepository::TYPES, true ) || array() === $wanted || count( $wanted ) !== count( $permissions ) ) {
					throw new InvalidArgumentException( 'Invalid representation.' );
				}
				$account = (int) $from['wp_user_id'];
				if ( $account < 1 || ! get_user_by( 'id', $account ) ) {
					throw new ConflictException( 'The representative has no linked account.' );
				}
				if ( $account === $manager->user_id && ! $this->policy->is_site_administrator( $manager ) ) {
					throw new AccessDeniedException( 'A delegation to the own account needs a second manager.' );
				}
				// ADR 315 no. 17: who is the person, or acts for the person already, opens no further way to that person.
				if ( ! $this->policy->is_site_administrator( $manager ) && ( (int) $to['wp_user_id'] === $manager->user_id || $this->delegations->represents( $scope, $manager->user_id, (int) $to['id'] ) ) ) {
					throw new AccessDeniedException( 'A person of the own account needs a second manager for this.' );
				}
				$before = $this->relationships->by_edge( $scope, (int) $from['id'], (int) $to['id'], $type );
				$this->relationships->create( $scope, PublicId::generate(), (int) $from['id'], (int) $to['id'], $type, $utc_now );
				$edge = $this->relationships->by_edge( $scope, (int) $from['id'], (int) $to['id'], $type );
				if ( ! $edge ) {
					throw new ConflictException( 'Relationship could not be verified.' );
				}
				$relationship = PublicId::from_binary( $edge['public_id'] );
				if ( ! $before || 'active' !== $before['status'] ) {
					$event = PublicId::generate();
					$this->audit->append( $scope, $manager, 'relationship.created', new PolicyObject( $scope->id, 'person', (int) $to['id'] ), 'success', $correlation, $event, array( 'relationship_type' => $type ) );
					$this->outbox->append( $scope, $event, 'relationship', (int) $edge['id'], 'relationship.created', $correlation, array( 'public_id' => $relationship->to_string() ) );
					$this->publisher->after_commit( 'relationship.created', $event, $relationship );
				}
				foreach ( $wanted as $permission ) {
					$this->delegations->grant( $scope, PublicId::generate(), $account, (int) $to['id'], $permission, 'organization', 0, (int) $edge['id'], $utc_now );
					$grant = $this->delegations->by_grant_key( $scope, $account, (int) $to['id'], $permission, 'organization', 0 );
					if ( ! $grant ) {
						throw new ConflictException( 'Delegation could not be verified.' );
					}
					$grant_id = PublicId::from_binary( $grant['public_id'] );
					$event    = PublicId::generate();
					$this->audit->append(
						$scope,
						$manager,
						'delegation.granted',
						new PolicyObject( $scope->id, 'delegation', (int) $grant['id'], (int) $to['id'] ),
						'success',
						$correlation,
						$event,
						array(
							'target_user_id' => $account,
							'permission_set' => $permission,
							'scope_type'     => 'organization',
							'scope_id'       => 0,
							'valid_from'     => null,
							'valid_to'       => null,
						)
					);
					$this->outbox->append( $scope, $event, 'delegation', (int) $grant['id'], 'delegation.granted', $correlation, array( 'public_id' => $grant_id->to_string() ) );
					$this->publisher->after_commit( 'delegation.granted', $event, $grant_id );
				}
				return $relationship;
			}
		);
	}
}
