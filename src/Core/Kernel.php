<?php
/**
 * Minimal lifecycle kernel.
 *
 * @package UOP
 */

namespace UOP\Core;

use UOP\Extension\ModuleRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Initializes composition once, without product features. */
final class Kernel {
	/**
	 * Internal state.
	 *
	 * @var bool Whether composition has completed.
	 */
	private bool $booted = false;

	/**
	 * Accept explicit dependencies.
	 *
	 * @param ServiceContainer $container Service composition.
	 * @param ModuleRegistry   $modules Module composition.
	 */
	public function __construct( private ServiceContainer $container, private ModuleRegistry $modules ) {}

	/** Register services once. */
	public function boot(): void {
		if ( ! $this->booted ) {
			$this->modules->register( $this->container );
			$this->booted = true;
		}
	}

	/**
	 * Hand out a composed service to the plugin's own entry points and tests.
	 *
	 * Not an extension API: services enforce authorization themselves, but their
	 * signatures may change between versions.
	 *
	 * @internal
	 * @param string $id Service identifier.
	 * @return object
	 * @phpstan-template T of object
	 * @phpstan-param class-string<T> $id
	 * @phpstan-return T
	 */
	public function get( string $id ): object {
		return $this->container->get( $id );
	}
}
