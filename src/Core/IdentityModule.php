<?php
/**
 * M2 composition of identity, policy, audit and outbox services.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Identity\AccountDeletionListener;
use UOP\Application\Identity\AccountLinkService;
use UOP\Application\Identity\AssignmentService;
use UOP\Application\Identity\DelegationService;
use UOP\Application\Identity\PersonService;
use UOP\Application\Identity\RelationshipService;
use UOP\Application\Identity\RepresentationService;
use UOP\Application\Identity\RoleMirror;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Policy\ProjectionService;
use UOP\Application\Query\PersonReadService;
use UOP\Domain\Organization\OrgScope;
use UOP\Extension\ModuleInterface;
use UOP\Infrastructure\Database\AccountRoles;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;
use UOP\Infrastructure\Database\RelationshipRepository;
use UOP\Infrastructure\Database\WpdbConnection;
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\Queue\DailyMaintenance;
use UOP\Infrastructure\Queue\JobQueue;
use UOP\Infrastructure\Queue\OutboxDispatcher;
use UOP\Infrastructure\WordPress\OwnUploads;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A narrow composition root, not a public CRUD facade. */
final class IdentityModule implements ModuleInterface {
	/**
	 * Return the registered module key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'identity';
	}

	/**
	 * Register services once after the environment and schema gates succeed.
	 *
	 * @param ServiceContainer $container Explicit service dependencies.
	 */
	public function register( ServiceContainer $container ): void {
		global $wpdb;
		$prefix = $wpdb->prefix . 'uop_';
		$users  = $wpdb->users;
		// Bound together with the prefix: services are built later, when WordPress may have switched to another site of a network.
		$site = get_current_blog_id();
		// Serves the whole process, queue runs included; a migration uses its own adapter.
		$container->set( Connection::class, static fn () => new WpdbConnection( $wpdb, true ) );
		$container->set( PersonRepository::class, static fn ( ServiceContainer $c ) => new PersonRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( PolicyFactsRepository::class, static fn ( ServiceContainer $c ) => new PolicyFactsRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( RelationshipRepository::class, static fn ( ServiceContainer $c ) => new RelationshipRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( DelegationRepository::class, static fn ( ServiceContainer $c ) => new DelegationRepository( $c->get( Connection::class ), $prefix, $c->get( Clock::class ) ) );
		$container->set( AssignmentRepository::class, static fn ( ServiceContainer $c ) => new AssignmentRepository( $c->get( Connection::class ), $prefix, $c->get( Clock::class ) ) );
		$container->set( AuditWriter::class, static fn ( ServiceContainer $c ) => new AuditWriter( $c->get( Connection::class ), $prefix, $c->get( Clock::class ) ) );
		$container->set( JobQueue::class, static fn () => new ActionSchedulerQueue() );
		$container->set(
			OutboxRepository::class,
			static fn ( ServiceContainer $c ) => new OutboxRepository(
				$c->get( Connection::class ),
				$prefix,
				$c->get( Clock::class ),
				// Contract: commit, public post-commit hooks, then the attempt to queue. The sweep covers a failed attempt.
				static function ( OrgScope $scope, PublicId $uuid ) use ( $c ): void {
					$c->get( TransactionManager::class )->after_hooks(
						static function () use ( $c, $scope, $uuid ): void {
							$c->get( OutboxDispatcher::class )->enqueue( $scope, $uuid );
						}
					);
				}
			)
		);
		$container->set(
			TransactionManager::class,
			static fn ( ServiceContainer $c ) => new TransactionManager(
				$c->get( Connection::class ),
				static fn ( int $microseconds ) => usleep( $microseconds ),
				static function ( \Throwable $error ): void {
					update_option(
						'uop_post_commit_error',
						array(
							'type' => get_class( $error ),
							'code' => $error->getCode(),
						),
						false
					);
				}
			)
		);
		$container->set(
			PolicyService::class,
			static fn ( ServiceContainer $c ) => new PolicyService(
				$c->get( PersonRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( AssignmentRepository::class ),
				$c->get( PolicyFactsRepository::class ),
				static fn ( int $user_id, string $capability ): bool => user_can( $user_id, $capability ),
				static fn ( int $user_id ): bool => false !== get_userdata( $user_id )
			)
		);
		$container->set( ProjectionService::class, static fn ( ServiceContainer $c ) => new ProjectionService( $c->get( PolicyService::class ) ) );
		$container->set( PostCommitPublisher::class, static fn ( ServiceContainer $c ) => new PostCommitPublisher( $c->get( TransactionManager::class ) ) );
		$container->set(
			PersonService::class,
			static fn ( ServiceContainer $c ) => new PersonService(
				$c->get( PersonRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class )
			)
		);
		$container->set(
			AccountLinkService::class,
			static fn ( ServiceContainer $c ) => new AccountLinkService(
				$c->get( PersonRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( AssignmentRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class )
			)
		);
		$container->set(
			AccountDeletionListener::class,
			static fn ( ServiceContainer $c ) => new AccountDeletionListener(
				$c->get( Connection::class ),
				$prefix,
				$users,
				$c->get( PersonRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( AssignmentRepository::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class ),
				$c->get( Clock::class ),
				$site
			)
		);
		$container->set(
			OutboxDispatcher::class,
			static fn ( ServiceContainer $c ) => new OutboxDispatcher(
				$c->get( Connection::class ),
				$c->get( OutboxRepository::class ),
				$prefix,
				$c->get( Clock::class ),
				$c->get( JobQueue::class )
			)
		);

		$container->set( AccountRoles::class, static fn ( ServiceContainer $c ) => new AccountRoles( $c->get( Connection::class ), $prefix ) );
		$container->set( RoleMirror::class, static fn ( ServiceContainer $c ) => new RoleMirror( $c->get( AccountRoles::class ), $c->get( Clock::class ) ) );
		$container->set(
			AssignmentService::class,
			static fn ( ServiceContainer $c ) => new AssignmentService(
				$c->get( AssignmentRepository::class ),
				$c->get( PolicyFactsRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( RoleMirror::class )
			)
		);
		$container->set(
			DelegationService::class,
			static fn ( ServiceContainer $c ) => new DelegationService(
				$c->get( PersonRepository::class ),
				$c->get( RelationshipRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( PolicyFactsRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class )
			)
		);
		$container->set(
			RelationshipService::class,
			static fn ( ServiceContainer $c ) => new RelationshipService(
				$c->get( PersonRepository::class ),
				$c->get( RelationshipRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class )
			)
		);
		$container->set(
			RepresentationService::class,
			static fn ( ServiceContainer $c ) => new RepresentationService(
				$c->get( PersonRepository::class ),
				$c->get( RelationshipRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PostCommitPublisher::class )
			)
		);
		$container->set(
			PersonReadService::class,
			static fn ( ServiceContainer $c ) => new PersonReadService(
				$c->get( PersonRepository::class ),
				$c->get( RelationshipRepository::class ),
				$c->get( DelegationRepository::class ),
				$c->get( AssignmentRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( ProjectionService::class )
			)
		);
		$container->set(
			DailyMaintenance::class,
			static function ( ServiceContainer $c ): DailyMaintenance {
				$maintenance = new DailyMaintenance( $c->get( JobQueue::class ), $c->get( Clock::class ) );
				// Accounts deleted while the plugin was not running leave links and grants behind.
				$maintenance->add(
					'account_reconcile',
					static function () use ( $c ): void {
						$c->get( AccountDeletionListener::class )->reconcile();
					}
				);
				// An event whose delivery kept failing gets one more attempt a day, for as long as it is undelivered.
				$maintenance->add(
					'outbox_release',
					static function () use ( $c ): void {
						$c->get( OutboxDispatcher::class )->release_set_aside();
					}
				);
				return $maintenance;
			}
		);
		$stepped = CapabilityRegistry::install();
		$container->get( RoleMirror::class )->register_hooks();
		if ( $stepped ) {
			// The roles of accounts with a responsibility from before this set of rights are brought up to date once.
			$container->get( RoleMirror::class )->catch_up();
		}
		( new OwnUploads() )->register_hooks();
		$dispatcher = $container->get( OutboxDispatcher::class );
		$dispatcher->register_hooks();
		$container->get( DailyMaintenance::class )->register_hooks();
		// Resolved only when an account is actually deleted or removed.
		add_action(
			'deleted_user',
			static function ( $user_id ) use ( $container ): void {
				$container->get( AccountDeletionListener::class )->handle_deletion( (int) $user_id );
			}
		);
		add_action(
			'remove_user_from_blog',
			static function ( $user_id, $blog_id ) use ( $container ): void {
				$container->get( AccountDeletionListener::class )->handle_removal( (int) $user_id, (int) $blog_id );
			},
			10,
			2
		);
	}
}
