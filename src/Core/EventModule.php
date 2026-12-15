<?php
/**
 * Events: their post type, their settings and their dates.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Application\Event\EventService;
use UOP\Application\Identity\AccountLinkService;
use UOP\Application\Identity\AssignmentService;
use UOP\Application\Identity\DelegationService;
use UOP\Application\Identity\PersonService;
use UOP\Application\Identity\RelationshipService;
use UOP\Application\Identity\RepresentationService;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Query\EventReadService;
use UOP\Application\Query\FormReadService;
use UOP\Application\Query\PersonReadService;
use UOP\Extension\ModuleInterface;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\EventDirectory;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OccurrenceRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\WordPress\AdminMenu;
use UOP\Infrastructure\WordPress\EventPostType;
use UOP\Infrastructure\WordPress\EventScreen;
use UOP\Infrastructure\WordPress\PersonScreen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds on the identity module and on the forms: the same permission check, audit log, stored events
 * and transactions. The post of an event holds its text; the plugin stores how the event is run.
 */
final class EventModule implements ModuleInterface {
	/**
	 * Return the registered module key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'events';
	}

	/**
	 * Register the services and attach the post type to WordPress.
	 *
	 * @param ServiceContainer $container Explicit service dependencies.
	 */
	public function register( ServiceContainer $container ): void {
		global $wpdb;
		// Bound now: services are built later, when WordPress may have switched to another site of a network.
		$prefix = $wpdb->prefix . 'uop_';
		$container->set( EventRepository::class, static fn ( ServiceContainer $c ) => new EventRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( EventDirectory::class, static fn ( ServiceContainer $c ) => new EventDirectory( $c->get( Connection::class ), $prefix ) );
		$container->set( OccurrenceRepository::class, static fn ( ServiceContainer $c ) => new OccurrenceRepository( $c->get( Connection::class ), $prefix ) );
		$container->set(
			EventPostType::class,
			static fn ( ServiceContainer $c ) => new EventPostType(
				$c->get( EventDirectory::class ),
				$c->get( PolicyService::class ),
				static fn (): EventService => $c->get( EventService::class ),
				$c->get( Clock::class )
			)
		);
		$container->set(
			EventService::class,
			static fn ( ServiceContainer $c ) => new EventService(
				$c->get( EventRepository::class ),
				$c->get( OccurrenceRepository::class ),
				$c->get( FormRepository::class ),
				$c->get( EventPostType::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class )
			)
		);
		$container->set(
			EventReadService::class,
			static fn ( ServiceContainer $c ) => new EventReadService(
				$c->get( EventRepository::class ),
				$c->get( OccurrenceRepository::class ),
				$c->get( FormRepository::class ),
				$c->get( PolicyService::class )
			)
		);
		$container->set(
			EventScreen::class,
			static fn ( ServiceContainer $c ) => new EventScreen(
				$c->get( EventDirectory::class ),
				$c->get( EventService::class ),
				$c->get( EventReadService::class ),
				$c->get( FormReadService::class ),
				$c->get( EventPostType::class ),
				$c->get( Clock::class )
			)
		);
		// The page for people is built here, not with the people: it offers the events of the organization for a
		// responsibility that holds for one event only.
		$container->set(
			PersonScreen::class,
			static fn ( ServiceContainer $c ) => new PersonScreen(
				$c->get( PersonReadService::class ),
				$c->get( PersonService::class ),
				$c->get( AccountLinkService::class ),
				$c->get( AssignmentService::class ),
				$c->get( RepresentationService::class ),
				$c->get( RelationshipService::class ),
				$c->get( DelegationService::class ),
				$c->get( EventDirectory::class ),
				$c->get( Clock::class )
			)
		);
		$container->get( EventPostType::class )->register_hooks();
		if ( is_admin() ) {
			( new AdminMenu() )->register_hooks();
			$container->get( EventScreen::class )->register_hooks();
			$container->get( PersonScreen::class )->register_hooks();
		}
	}
}
