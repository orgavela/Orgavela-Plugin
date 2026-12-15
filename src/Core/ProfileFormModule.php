<?php
/**
 * Composition of the services for profile fields, profile values and forms.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Application\Consent\ConsentService;
use UOP\Application\Form\FormService;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Policy\ProjectionService;
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\ConsentReadService;
use UOP\Application\Query\FormReadService;
use UOP\Application\Query\ProfileFieldReadService;
use UOP\Application\Query\ProfileReadService;
use UOP\Extension\ModuleInterface;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\ConsentRepository;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;
use UOP\Infrastructure\Database\ProfileFieldRepository;
use UOP\Infrastructure\Database\ProfileValueRepository;
use UOP\Infrastructure\WordPress\ConsentScreen;
use UOP\Infrastructure\WordPress\FieldScreen;
use UOP\Infrastructure\WordPress\FormScreen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds on the identity module: the same permission check, audit log, events and transactions.
 * In the administration the module adds the pages for profile fields, consent texts and forms.
 */
final class ProfileFormModule implements ModuleInterface {
	/**
	 * Return the registered module key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'profiles_forms';
	}

	/**
	 * Register the services; each is built when it is first asked for.
	 *
	 * @param ServiceContainer $container Explicit service dependencies.
	 */
	public function register( ServiceContainer $container ): void {
		global $wpdb;
		// Bound now: services are built later, when WordPress may have switched to another site of a network.
		$prefix = $wpdb->prefix . 'uop_';
		$container->set( ProfileFieldRepository::class, static fn ( ServiceContainer $c ) => new ProfileFieldRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( ProfileValueRepository::class, static fn ( ServiceContainer $c ) => new ProfileValueRepository( $c->get( Connection::class ), $prefix ) );
		$container->set( FormRepository::class, static fn ( ServiceContainer $c ) => new FormRepository( $c->get( Connection::class ), $prefix ) );
		$container->set(
			ProfileService::class,
			static fn ( ServiceContainer $c ) => new ProfileService(
				$c->get( ProfileFieldRepository::class ),
				$c->get( ProfileValueRepository::class ),
				$c->get( PersonRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PolicyFactsRepository::class ),
				$c->get( DelegationRepository::class )
			)
		);
		$container->set(
			FormService::class,
			static fn ( ServiceContainer $c ) => new FormService(
				$c->get( FormRepository::class ),
				$c->get( ProfileFieldRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class )
			)
		);
		$container->set(
			FormReadService::class,
			static fn ( ServiceContainer $c ) => new FormReadService( $c->get( FormRepository::class ), $c->get( PolicyService::class ) )
		);
		$container->set(
			ProfileReadService::class,
			static fn ( ServiceContainer $c ) => new ProfileReadService(
				$c->get( PersonRepository::class ),
				$c->get( ProfileFieldRepository::class ),
				$c->get( ProfileValueRepository::class ),
				$c->get( ProjectionService::class )
			)
		);
		$container->set( ProfileFieldReadService::class, static fn ( ServiceContainer $c ) => new ProfileFieldReadService( $c->get( ProfileFieldRepository::class ), $c->get( PolicyService::class ) ) );
		$container->set( ConsentRepository::class, static fn ( ServiceContainer $c ) => new ConsentRepository( $c->get( Connection::class ), $prefix ) );
		$container->set(
			ConsentService::class,
			static fn ( ServiceContainer $c ) => new ConsentService(
				$c->get( ConsentRepository::class ),
				$c->get( PolicyService::class ),
				$c->get( TransactionManager::class ),
				$c->get( AuditWriter::class ),
				$c->get( OutboxRepository::class ),
				$c->get( PolicyFactsRepository::class )
			)
		);
		$container->set(
			ConsentReadService::class,
			static fn ( ServiceContainer $c ) => new ConsentReadService(
				$c->get( ConsentRepository::class ),
				$c->get( FormRepository::class ),
				$c->get( PolicyService::class ),
				static function ( int $account ): ?string {
					$user = get_userdata( $account );
					return $user ? (string) $user->user_login : null;
				}
			)
		);
		$container->set( FieldScreen::class, static fn ( ServiceContainer $c ) => new FieldScreen( $c->get( ProfileFieldReadService::class ), $c->get( ProfileService::class ), $c->get( Clock::class ) ) );
		$container->set( ConsentScreen::class, static fn ( ServiceContainer $c ) => new ConsentScreen( $c->get( ConsentReadService::class ), $c->get( ConsentService::class ), $c->get( Clock::class ) ) );
		$container->set( FormScreen::class, static fn ( ServiceContainer $c ) => new FormScreen( $c->get( FormReadService::class ), $c->get( FormService::class ), $c->get( ConsentReadService::class ), $c->get( Clock::class ) ) );
		if ( is_admin() ) {
			$container->get( FieldScreen::class )->register_hooks();
			$container->get( ConsentScreen::class )->register_hooks();
			$container->get( FormScreen::class )->register_hooks();
		}
	}
}
