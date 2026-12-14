<?php
/**
 * Background queue seam.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The queue moves work; the UOP tables stay the source of truth for what is done. */
interface JobQueue {
	/**
	 * Tell whether jobs can be queued in this request.
	 *
	 * @return bool
	 */
	public function available(): bool;

	/**
	 * Queue one job for the next run unless the same job is already waiting or running.
	 *
	 * @param string $hook Job name.
	 * @param array  $args Job arguments.
	 * @phpstan-param list<int|string> $args
	 * @return bool Whether the job is in the queue afterwards as far as the queue can tell.
	 */
	public function enqueue( string $hook, array $args ): bool;

	/**
	 * Find the next planned run of a recurring job.
	 *
	 * @param string $hook Job name.
	 * @return int|null Unix time; 0 when a run is due or in progress; null when nothing is planned.
	 */
	public function next_run( string $hook ): ?int;

	/**
	 * Plan a recurring job.
	 *
	 * @param int    $first    Unix time of the first run.
	 * @param int    $interval Seconds between runs.
	 * @param string $hook     Job name.
	 * @return bool
	 */
	public function schedule_recurring( int $first, int $interval, string $hook ): bool;

	/**
	 * Remove every waiting job of this name.
	 *
	 * @param string $hook Job name.
	 */
	public function unschedule( string $hook ): void;

	/**
	 * Describe the queue library for diagnostics.
	 *
	 * @return array{loaded: bool, initialized: bool, version: string, bundled: bool}
	 */
	public function describe(): array;
}
