<?php
/**
 * Audited manager-authorized actor assignments.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Application\Policy\FieldDefinition;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Core\ValidityWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A WordPress capability is necessary but never an assignment by itself. */
final class AssignmentService {
	/**
	 * Bind scoped administration commands.
	 *
	 * @param AssignmentRepository  $assignments Scoped role assignments.
	 * @param PolicyFactsRepository $facts       Stored state of events.
	 * @param PolicyService         $policy      Authorization service.
	 * @param TransactionManager    $tx          Atomic transaction boundary.
	 * @param AuditWriter           $audit       Append-only audit writer.
	 * @param OutboxRepository      $outbox      Durable event records.
	 * @param RoleMirror|null       $mirror      Gives and takes the role in WordPress; without it the roles stay as they are.
	 */
	public function __construct(
		private AssignmentRepository $assignments,
		private PolicyFactsRepository $facts,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private ?RoleMirror $mirror = null
	) {}

	/**
	 * Grant an explicitly scoped assignment after a current manager decision.
	 *
	 * The actor can hand out at most the ceiling they hold themselves. Roles other than
	 * the two manager roles never reach the classes "sensitive" and "medical". Granting an
	 * existing assignment again sets it to exactly the state given here; the audit entry
	 * names the previous ceiling.
	 *
	 * Nobody grants an assignment to their own account: it would let a manager lift the time
	 * limit of the own assignment. A second manager does it. The site administrator is exempt,
	 * because that account manages every organization anyway.
	 *
	 * Once the assignment is stored, the account is given the role of the same name in WordPress while
	 * the assignment holds (ADR 322 no. 3).
	 *
	 * @param Actor               $actor       Manager performing the change.
	 * @param OrgScope            $scope       Trusted organization.
	 * @param int                 $user_id     Existing WordPress user.
	 * @param string              $role_key    Whitelisted role bundle.
	 * @param string              $scope_type  Organization or event.
	 * @param int                 $scope_id    Event ID or zero.
	 * @param string              $ceiling     Field sensitivity ceiling.
	 * @param string              $utc_now     UTC timestamp.
	 * @param CorrelationId       $correlation Request correlation.
	 * @param ValidityWindow|null $validity    Period of validity; null means at once and until revoked.
	 * @throws RuntimeException For denied or invalid assignments.
	 */
	public function grant( Actor $actor, OrgScope $scope, int $user_id, string $role_key, string $scope_type, int $scope_id, string $ceiling, string $utc_now, CorrelationId $correlation, ?ValidityWindow $validity = null ): void {
		$domain_object = new PolicyObject( $scope->id, 'organization', $scope->id );
		if ( ! $this->policy->can( $actor, 'organization.manage', $domain_object )->allowed || $user_id < 1 || ! get_user_by( 'id', $user_id ) ) {
			throw new RuntimeException( 'Assignment not permitted.' );
		}
		if ( $user_id === $actor->user_id && ! $this->policy->is_site_administrator( $actor ) ) {
			throw new RuntimeException( 'An assignment to the own account needs a second manager.' );
		}
		if ( ! in_array( $role_key, PolicyService::SENSITIVE_ROLES, true ) && PolicyService::level( $ceiling ) > PolicyService::level( 'personal' ) ) {
			throw new RuntimeException( 'This role cannot reach sensitive data.' );
		}
		if ( 'event' === $scope_type && ! $this->facts->event_belongs( $scope, $scope_id ) ) {
			throw new RuntimeException( 'Assignment event does not belong to this organization.' );
		}
		$validity ??= ValidityWindow::open();
		$this->tx->run(
			function () use ( $actor, $scope, $user_id, $role_key, $scope_type, $scope_id, $ceiling, $utc_now, $correlation, $domain_object, $validity ): void {
				// Nobody hands out a higher ceiling than their own.
				if ( ! $this->policy->can( $actor, 'organization.manage', $domain_object, new FieldDefinition( 'assignment_ceiling', $ceiling, false, false, false, false ) )->allowed ) {
					throw new RuntimeException( 'Assignment no longer permitted.' );
				}
				// Nor one that holds longer than their own: a limited manager cannot have the limit lifted through a second account.
				$bound = $this->own_end( $actor, $scope, $utc_now );
				if ( null !== $bound && ( null === $validity->to || $validity->to > $bound ) ) {
					throw new RuntimeException( 'An assignment cannot outlast the own responsibility.' );
				}
				$before = $this->assignments->by_grant_key( $scope, $user_id, $role_key, $scope_type, $scope_id );
				try {
					$id = $this->assignments->grant( $scope, $user_id, $role_key, $scope_type, $scope_id, $ceiling, $utc_now, $validity->from, $validity->to );
				} catch ( InvalidArgumentException ) {
					throw new RuntimeException( 'Assignment not permitted.' );
				}
				$uuid = PublicId::generate();
				$this->audit->append(
					$scope,
					$actor,
					'assignment.granted',
					$domain_object,
					'success',
					$correlation,
					$uuid,
					array(
						'assignment_id'    => $id,
						'target_user_id'   => $user_id,
						'role_key'         => $role_key,
						'scope_type'       => $scope_type,
						'scope_id'         => $scope_id,
						'ceiling'          => $ceiling,
						'previous_ceiling' => $before && 'active' === $before['status'] ? (string) $before['sensitivity_ceiling'] : null,
						'valid_from'       => $validity->from,
						'valid_to'         => $validity->to,
					)
				);
				$this->outbox->append( $scope, $uuid, 'assignment', $id, 'assignment.granted', $correlation, array( 'status' => 'active' ) );
			}
		);
		$this->mirror?->sync( $user_id, $utc_now );
	}

	/**
	 * Revoke one scoped assignment and emit matching audit/outbox evidence.
	 *
	 * With the last assignment of an account for a role, the role in WordPress goes as well (ADR 322 no. 3).
	 *
	 * @param Actor         $actor       Manager performing the revoke.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param int           $id          Internal assignment key, never public REST input.
	 * @param string        $utc_now     UTC revocation timestamp.
	 * @param CorrelationId $correlation Request correlation.
	 * @throws RuntimeException When assignment is inaccessible or not active.
	 */
	public function revoke( Actor $actor, OrgScope $scope, int $id, string $utc_now, CorrelationId $correlation ): void {
		$account = 0;
		$this->tx->run(
			function () use ( $actor, $scope, $id, $utc_now, $correlation, &$account ): void {
				$object = new PolicyObject( $scope->id, 'organization', $scope->id );
				$row    = $this->assignments->find( $scope, $id );
				if ( ! $row || ! $this->policy->can( $actor, 'organization.manage', $object )->allowed
					|| ! $this->assignments->revoke( $scope, $id, $utc_now ) ) {
					throw new RuntimeException( 'Assignment revocation not permitted.' );
				}
				$account = (int) $row['user_id'];
				$event   = PublicId::generate();
				$this->audit->append(
					$scope,
					$actor,
					'assignment.revoked',
					$object,
					'success',
					$correlation,
					$event,
					array(
						'assignment_id'  => $id,
						'target_user_id' => (int) $row['user_id'],
						'role_key'       => (string) $row['role_key'],
						'scope_type'     => (string) $row['scope_type'],
						'scope_id'       => (int) $row['scope_id'],
						'ceiling'        => (string) $row['sensitivity_ceiling'],
					)
				);
				$this->outbox->append( $scope, $event, 'assignment', $id, 'assignment.revoked', $correlation, array( 'status' => 'revoked' ) );
			}
		);
		$this->mirror?->sync( $account, $utc_now );
	}

	/**
	 * Revoke the assignment of one account to one role in one scope.
	 *
	 * For a caller that knows what the assignment says and not its internal key, such as a page of the
	 * administration. The answer is the same as for the internal key, also when there is no such assignment.
	 *
	 * @param Actor         $actor       Manager performing the revoke.
	 * @param OrgScope      $scope       Trusted organization.
	 * @param int           $user_id     Account that holds the assignment.
	 * @param string        $role_key    Role.
	 * @param string        $scope_type  Organization or event.
	 * @param int           $scope_id    Event, or zero for the organization.
	 * @param string        $utc_now     UTC revocation timestamp.
	 * @param CorrelationId $correlation Request correlation.
	 * @throws RuntimeException When assignment is inaccessible or not active.
	 */
	public function revoke_grant( Actor $actor, OrgScope $scope, int $user_id, string $role_key, string $scope_type, int $scope_id, string $utc_now, CorrelationId $correlation ): void {
		$row = $this->assignments->by_grant_key( $scope, $user_id, $role_key, $scope_type, $scope_id );
		// Zero is no assignment: the refusal below is the one for a key behind which there is nothing.
		$this->revoke( $actor, $scope, $row ? (int) $row['id'] : 0, $utc_now, $correlation );
	}

	/**
	 * When the responsibility ends that lets the actor manage the organization, or null when it has no end.
	 *
	 * @param Actor    $actor   Acting account.
	 * @param OrgScope $scope   Organization.
	 * @param string   $utc_now Current UTC timestamp.
	 * @return ?string Last of the ends in UTC; the current time when nothing of the kind holds.
	 */
	private function own_end( Actor $actor, OrgScope $scope, string $utc_now ): ?string {
		if ( $this->policy->is_site_administrator( $actor ) ) {
			return null;
		}
		$roles = CapabilityRegistry::roles();
		$end   = $utc_now;
		foreach ( $this->assignments->for_account( $scope, $actor->user_id ) as $own ) {
			$holds = ( null === $own['valid_from'] || (string) $own['valid_from'] <= $utc_now ) && ( null === $own['valid_to'] || (string) $own['valid_to'] > $utc_now );
			if ( ! $holds || 'organization' !== $own['scope_type'] || ! in_array( 'uop_manage_organization', $roles[ (string) $own['role_key'] ] ?? array(), true ) ) {
				continue;
			}
			if ( null === $own['valid_to'] ) {
				return null;
			}
			$end = max( $end, (string) $own['valid_to'] );
		}
		return $end;
	}
}
