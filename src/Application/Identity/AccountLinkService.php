<?php
/**
 * Explicit, audited WordPress-account linking.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use RuntimeException;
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
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Matching email addresses never grant ownership or access. */
final class AccountLinkService {
	/**
	 * Bind policy-guarded identity commands.
	 *
	 * @param PersonRepository     $persons      Scoped people.
	 * @param DelegationRepository $delegations  Scoped grants.
	 * @param AssignmentRepository $assignments  Scoped responsibilities.
	 * @param PolicyService        $policy       Authoritative policy.
	 * @param TransactionManager   $transactions Atomic transaction.
	 * @param AuditWriter          $audit        Durable audit trail.
	 * @param OutboxRepository     $outbox       Durable events.
	 * @param PostCommitPublisher  $publisher    Post-commit hooks.
	 */
	public function __construct(
		private PersonRepository $persons,
		private DelegationRepository $delegations,
		private AssignmentRepository $assignments,
		private PolicyService $policy,
		private TransactionManager $transactions,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PostCommitPublisher $publisher
	) {}

	/**
	 * Link one unlinked person to an existing WP account with audited provenance.
	 *
	 * Nobody links a person to their own account: the account would then count as that
	 * person and see what the person sees. A second manager does it. The site
	 * administrator is exempt, because that account reaches every field anyway.
	 *
	 * @param Actor         $actor       Authorized manager.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param PublicId      $person_id   Target person UUID.
	 * @param int           $user_id     Existing WordPress user.
	 * @param string        $utc_now     Timestamp in UTC.
	 * @param CorrelationId $correlation Trace identifier.
	 * @throws ConflictException When the account is linked to another person of the organization.
	 * @throws RuntimeException  For forbidden or conflicting links.
	 */
	public function link( Actor $actor, OrgScope $scope, PublicId $person_id, int $user_id, string $utc_now, CorrelationId $correlation ): void {
		$event_uuid = PublicId::generate();
		$this->transactions->run(
			function () use ( $actor, $scope, $person_id, $user_id, $utc_now, $correlation, $event_uuid ): void {
				$row = $this->persons->find( $scope, $person_id );
				// The linked account sees and does what the person may, up to the highest protection level. Nobody
				// hands out more than they hold (ADR 315 no. 17), so linking takes the reach of a delegate.
				if ( ! $row || ! $this->policy->can( $actor, 'person.link', new PolicyObject( $scope->id, 'person', (int) $row['id'] ), PolicyService::delegation_reach() )->allowed ) {
					throw new RuntimeException( 'Account link not permitted.' );
				}
				// Only who may link learns whether the account named exists.
				if ( $user_id < 1 || ! get_user_by( 'id', $user_id ) ) {
					throw new RuntimeException( 'Unknown WordPress account.' );
				}
				if ( $user_id === $actor->user_id && ! $this->policy->is_site_administrator( $actor ) ) {
					throw new RuntimeException( 'Linking the own account needs a second manager.' );
				}
				// ADR 315 no. 17: who acts for the person already opens no further way to that person.
				if ( ! $this->policy->is_site_administrator( $actor ) && $this->delegations->represents( $scope, $actor->user_id, (int) $row['id'] ) ) {
					throw new RuntimeException( 'A person of the own account needs a second manager for this.' );
				}
				$taken = $this->persons->by_user( $scope, $user_id );
				if ( $taken && (int) $taken['id'] !== (int) $row['id'] ) {
					// An account is one person in an organization. Said in words here, before the database refuses the second link.
					throw new ConflictException( 'The account is linked to another person.' );
				}
				if ( ! $this->persons->link( $scope, $person_id, $user_id, $utc_now ) ) {
					throw new RuntimeException( 'Person is already linked or inactive.' );
				}
				$object = new PolicyObject( $scope->id, 'person', (int) $row['id'] );
				$this->audit->append( $scope, $actor, 'person.account_linked', $object, 'success', $correlation, $event_uuid, array( 'target_user_id' => $user_id ) );
				$this->outbox->append( $scope, $event_uuid, 'person', (int) $row['id'], 'person.account_linked', $correlation, array( 'public_id' => $person_id->to_string() ) );
				$this->publisher->after_commit( 'person.account_linked', $event_uuid, $person_id );
			}
		);
	}

	/**
	 * Take the account from a person. The person stays, and so does the account.
	 *
	 * A delegation the account holds because of a relationship of this person goes with the link: the reason
	 * it names says "this person is guardian of that one", and the account no longer is this person. What
	 * the account holds without such a reason, and its responsibilities, stay; they were given to the account.
	 *
	 * Who may not link gets one and the same refusal, whether the person exists or not.
	 *
	 * @param Actor         $actor       Authorized manager.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param PublicId      $person_id   Person.
	 * @param string        $utc_now     Timestamp in UTC.
	 * @param CorrelationId $correlation Trace identifier.
	 * @throws ConflictException When the person has no account.
	 * @throws RuntimeException  When the account may not do this or the organization has no such person.
	 */
	public function unlink( Actor $actor, OrgScope $scope, PublicId $person_id, string $utc_now, CorrelationId $correlation ): void {
		$this->transactions->run(
			function () use ( $actor, $scope, $person_id, $utc_now, $correlation ): void {
				$row = $this->persons->lock( $scope, $person_id );
				if ( ! $row || ! $this->policy->can( $actor, 'person.link', new PolicyObject( $scope->id, 'person', (int) $row['id'] ) )->allowed ) {
					throw new RuntimeException( 'Account link not permitted.' );
				}
				$user_id = (int) $row['wp_user_id'];
				if ( $user_id < 1 ) {
					throw new ConflictException( 'Person has no linked account.' );
				}
				// Without the link the account would no longer count as this person or as their representative
				// (ADR 315 no. 9 and 15), so nobody removes their own.
				if ( $user_id === $actor->user_id && ! $this->policy->is_site_administrator( $actor ) ) {
					throw new RuntimeException( 'Unlinking the own account needs a second manager.' );
				}
				// Responsibilities are shown and withdrawn on the page of the person; without the link nobody would find them.
				if ( array() !== $this->assignments->for_account( $scope, $user_id ) ) {
					throw new ConflictException( 'The account still has responsibilities.' );
				}
				if ( ! $this->persons->unlink( $scope, $person_id, $user_id, $utc_now ) ) {
					throw new ConflictException( 'Person has no linked account.' );
				}
				$object = new PolicyObject( $scope->id, 'person', (int) $row['id'] );
				$event  = PublicId::generate();
				$this->audit->append( $scope, $actor, 'person.account_unlinked', $object, 'success', $correlation, $event, array( 'target_user_id' => $user_id ) );
				$this->outbox->append( $scope, $event, 'person', (int) $row['id'], 'person.account_unlinked', $correlation, array( 'public_id' => $person_id->to_string() ) );
				$this->publisher->after_commit( 'person.account_unlinked', $event, $person_id );
				foreach ( $this->delegations->unrevoked_by_evidence( $scope, $user_id, (int) $row['id'] ) as $grant ) {
					$grant_id = PublicId::from_binary( $grant['public_id'] );
					if ( ! $this->delegations->revoke( $scope, $grant_id, $utc_now ) ) {
						continue;
					}
					$revoked = PublicId::generate();
					$this->audit->append(
						$scope,
						$actor,
						'delegation.revoked',
						new PolicyObject( $scope->id, 'delegation', (int) $grant['id'], (int) $grant['subject_person_id'] ),
						'success',
						$correlation,
						$revoked,
						array(
							'reason_code'    => 'account_unlinked',
							'target_user_id' => $user_id,
						)
					);
					$this->outbox->append( $scope, $revoked, 'delegation', (int) $grant['id'], 'delegation.revoked', $correlation, array( 'public_id' => $grant_id->to_string() ) );
					$this->publisher->after_commit( 'delegation.revoked', $revoked, $grant_id );
				}
			}
		);
	}
}
