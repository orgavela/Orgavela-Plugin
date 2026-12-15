<?php
/**
 * WordPress user deletion leaves organization-owned people intact.
 *
 * @package UOP
 */

namespace UOP\Application\Identity;

use Throwable;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Core\Clock;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SqlTime;
use UOP\Core\TransactionManager;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes every access away from an account that no longer exists.
 *
 * Runs when WordPress deletes an account and, as a safety net, for accounts that
 * disappeared while the plugin was not running. The people themselves stay.
 */
final class AccountDeletionListener {
	/**
	 * Site of a network whose tables this listener cleans.
	 *
	 * @var int
	 */
	private int $site_id;

	/**
	 * Compose database-backed identity cleanup.
	 *
	 * @param Connection           $db          Database connection.
	 * @param string               $prefix      Site table prefix.
	 * @param string               $users_table WordPress accounts table.
	 * @param PersonRepository     $people      People persistence.
	 * @param DelegationRepository $delegations Delegations to revoke.
	 * @param AssignmentRepository $assignments Assignments to revoke.
	 * @param TransactionManager   $tx          Atomic transaction manager.
	 * @param AuditWriter          $audit       Audit persistence.
	 * @param OutboxRepository     $outbox      Transactional event storage.
	 * @param PostCommitPublisher  $publisher   Post-commit hooks.
	 * @param Clock                $clock       Domain time.
	 * @param int|null             $site_id     Site the table prefix belongs to; the current site when left out.
	 */
	public function __construct(
		private Connection $db,
		private string $prefix,
		private string $users_table,
		private PersonRepository $people,
		private DelegationRepository $delegations,
		private AssignmentRepository $assignments,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PostCommitPublisher $publisher,
		private Clock $clock,
		?int $site_id = null
	) {
		$this->site_id = $site_id ?? get_current_blog_id();
	}

	/**
	 * Detach an account and revoke its grants in every organization, keeping the person records.
	 *
	 * A failure in one organization does not keep the others from being cleaned up.
	 *
	 * @param int $user_id Account that no longer exists on this site.
	 * @return bool False when at least one organization could not be cleaned up; the daily check tries again.
	 */
	public function handle( int $user_id ): bool {
		if ( $user_id < 1 ) {
			return true;
		}
		$complete = true;
		$last_id  = 0;
		do {
			// Include inactive organizations: their historic grants must not survive
			// account deletion or silently reactivate when an organization reopens.
			$organizations = $this->db->rows(
				'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
				array( $this->prefix . 'organizations', $last_id, 100 )
			);
			$batch_size    = count( $organizations );
			foreach ( $organizations as $organization ) {
				$organization_id = (int) $organization['id'];
				if ( $organization_id <= $last_id ) {
					return false;
				}
				$last_id = $organization_id;
				try {
					$this->clean( new OrgScope( $organization_id ), $user_id );
				} catch ( Throwable ) {
					$complete = false;
				}
			}
		} while ( 100 === $batch_size );
		return $complete;
	}

	/**
	 * WordPress reports a deleted account. In a network it reports the same when an account was only
	 * removed from one site and still exists; that case belongs to handle_removal().
	 *
	 * @param int $user_id Account WordPress reported as deleted.
	 */
	public function handle_deletion( int $user_id ): void {
		if ( is_multisite() && false !== get_userdata( $user_id ) ) {
			return;
		}
		$this->handle( $user_id );
	}

	/**
	 * Multisite: an account removed from one site keeps existing in the network.
	 *
	 * WordPress switches to the site concerned before it reports the removal, so the current site says
	 * nothing here. What counts is the site whose tables this listener was built for.
	 *
	 * @param int $user_id Account.
	 * @param int $blog_id Site it was removed from.
	 */
	public function handle_removal( int $user_id, int $blog_id ): void {
		if ( $this->site_id === $blog_id ) {
			$this->handle( $user_id );
		}
	}

	/**
	 * Clean up after accounts that disappeared while the plugin was not running.
	 *
	 * @param int $limit Accounts handled in one run; the next run continues.
	 * @return int Number of accounts cleaned up.
	 */
	public function reconcile( int $limit = 200 ): int {
		$limit   = max( 1, min( 1000, $limit ) );
		$missing = array();
		$sources = array(
			array( 'persons', 'wp_user_id', 't.wp_user_id IS NOT NULL' ),
			array( 'delegations', 'actor_user_id', "t.status = 'active'" ),
			array( 'actor_assignments', 'user_id', "t.status = 'active'" ),
		);
		foreach ( $sources as list( $table, $column, $condition ) ) {
			$rows = $this->db->rows(
				'SELECT DISTINCT t.%i AS user_id FROM %i t LEFT JOIN %i u ON u.ID = t.%i WHERE ' . $condition . ' AND u.ID IS NULL ORDER BY t.%i ASC LIMIT %d',
				array( $column, $this->prefix . $table, $this->users_table, $column, $column, $limit )
			);
			foreach ( $rows as $row ) {
				$missing[ (int) $row['user_id'] ] = true;
			}
		}
		$cleaned = 0;
		foreach ( array_slice( array_keys( $missing ), 0, $limit ) as $user_id ) {
			if ( $this->handle( $user_id ) ) {
				++$cleaned;
			}
		}
		return $cleaned;
	}

	/**
	 * Clean up one organization in one transaction; every revocation gets its own audit entry.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $user_id Account that no longer exists.
	 */
	private function clean( OrgScope $scope, int $user_id ): void {
		$this->tx->run(
			function () use ( $scope, $user_id ): void {
				$time        = SqlTime::now( $this->clock );
				$system      = new Actor( 0 );
				$correlation = CorrelationId::generate();
				$person      = $this->people->by_user( $scope, $user_id );
				$grants      = $this->delegations->unrevoked_for_actor( $scope, $user_id );
				$roles       = $this->assignments->unrevoked_for_actor( $scope, $user_id );
				$this->people->unlink_user( $scope, $user_id, $time );
				$this->delegations->revoke_for_actor( $scope, $user_id, $time );
				$this->assignments->revoke_for_actor( $scope, $user_id, $time );
				foreach ( $grants as $grant ) {
					$event    = PublicId::generate();
					$grant_id = PublicId::from_binary( $grant['public_id'] );
					$this->audit->append(
						$scope,
						$system,
						'delegation.revoked',
						new PolicyObject( $scope->id, 'delegation', (int) $grant['id'], (int) $grant['subject_person_id'] ),
						'success',
						$correlation,
						$event,
						array(
							'reason_code'    => 'account_deleted',
							'target_user_id' => $user_id,
						)
					);
					$this->outbox->append( $scope, $event, 'delegation', (int) $grant['id'], 'delegation.revoked', $correlation, array( 'public_id' => $grant_id->to_string() ) );
					$this->publisher->after_commit( 'delegation.revoked', $event, $grant_id );
				}
				foreach ( $roles as $role ) {
					$event = PublicId::generate();
					$this->audit->append(
						$scope,
						$system,
						'assignment.revoked',
						new PolicyObject( $scope->id, 'organization', $scope->id ),
						'success',
						$correlation,
						$event,
						array(
							'reason_code'    => 'account_deleted',
							'assignment_id'  => (int) $role['id'],
							'target_user_id' => $user_id,
							'role_key'       => (string) $role['role_key'],
							'scope_type'     => (string) $role['scope_type'],
							'scope_id'       => (int) $role['scope_id'],
							'ceiling'        => (string) $role['sensitivity_ceiling'],
						)
					);
					$this->outbox->append( $scope, $event, 'assignment', (int) $role['id'], 'assignment.revoked', $correlation, array( 'status' => 'revoked' ) );
				}
				if ( $person ) {
					$event     = PublicId::generate();
					$person_id = PublicId::from_binary( $person['public_id'] );
					$this->audit->append(
						$scope,
						$system,
						'person.account_unlinked',
						new PolicyObject( $scope->id, 'person', (int) $person['id'] ),
						'success',
						$correlation,
						$event,
						array(
							'reason_code'    => 'account_deleted',
							'target_user_id' => $user_id,
						)
					);
					$this->outbox->append( $scope, $event, 'person', (int) $person['id'], 'person.account_unlinked', $correlation, array( 'public_id' => $person_id->to_string() ) );
					$this->publisher->after_commit( 'person.account_unlinked', $event, $person_id );
				}
			}
		);
	}
}
