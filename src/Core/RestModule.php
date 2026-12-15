<?php
/**
 * The REST interface of the plugin.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Query\EventReadService;
use UOP\Application\Query\FormReadService;
use UOP\Extension\ModuleInterface;
use UOP\Infrastructure\Database\EventDirectory;
use UOP\Infrastructure\Rest\EventRoutes;
use UOP\Infrastructure\Rest\FormRoutes;
use UOP\Infrastructure\Rest\RestApi;
use UOP\Infrastructure\WordPress\EventPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds on the events and the forms. An address is added by describing it in a class of routes and naming
 * that class here; nothing else announces an address to WordPress (ADR 318).
 */
final class RestModule implements ModuleInterface {
	/**
	 * Return the registered module key.
	 *
	 * @return string
	 */
	public function key(): string {
		return 'rest';
	}

	/**
	 * Register the routes and attach the interface to WordPress.
	 *
	 * The services behind the addresses are built only when WordPress serves a REST request.
	 *
	 * @param ServiceContainer $container Explicit service dependencies.
	 */
	public function register( ServiceContainer $container ): void {
		$container->set(
			EventRoutes::class,
			static fn ( ServiceContainer $c ) => new EventRoutes(
				$c->get( EventDirectory::class ),
				$c->get( EventService::class ),
				$c->get( EventReadService::class ),
				$c->get( EventPostType::class ),
				$c->get( Clock::class )
			)
		);
		$container->set(
			FormRoutes::class,
			static fn ( ServiceContainer $c ) => new FormRoutes( $c->get( FormService::class ), $c->get( FormReadService::class ), $c->get( Clock::class ) )
		);
		$container->set(
			RestApi::class,
			static fn ( ServiceContainer $c ) => new RestApi(
				array(
					static fn (): array => $c->get( EventRoutes::class )->endpoints(),
					static fn (): array => $c->get( FormRoutes::class )->endpoints(),
				)
			)
		);
		$container->get( RestApi::class )->register_hooks();
	}
}
