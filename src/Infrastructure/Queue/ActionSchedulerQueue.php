<?php
/**
 * Action Scheduler adapter.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All UOP jobs live in one group.
 *
 * When several plugins bundle Action Scheduler, the newest copy runs. UOP Core bundles
 * a 4.x release, so an older running copy can only mean that the library was started
 * before this plugin was loaded; then nothing is queued and Site Health says so.
 */
final class ActionSchedulerQueue implements JobQueue {
	public const GROUP = 'uop';
	/**
	 * From this release on, "unique" compares the arguments too. Earlier releases
	 * compared name and group only and let one event through per run.
	 */
	public const MINIMUM_VERSION = '4.0.0';
	/**
	 * Name of the WordPress cron entry with which the library starts its runs.
	 */
	public const LIBRARY_TIMER = 'action_scheduler_run_queue';

	/**
	 * Tell whether jobs can be queued in this request.
	 *
	 * @return bool
	 */
	public function available(): bool {
		$state = $this->describe();
		return $state['initialized'] && version_compare( $state['version'], self::MINIMUM_VERSION, '>=' );
	}

	/**
	 * Queue one job for the next run unless the same job is already waiting or running.
	 *
	 * @param string $hook Job name.
	 * @param array  $args Job arguments.
	 * @phpstan-param list<int|string> $args
	 * @return bool
	 */
	public function enqueue( string $hook, array $args ): bool {
		if ( ! $this->available() || ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}
		// The library returns 0 both for "already queued" and for a failed insert.
		return as_enqueue_async_action( $hook, $args, self::GROUP, true ) > 0 || as_has_scheduled_action( $hook, $args, self::GROUP );
	}

	/**
	 * Find the next planned run of a recurring job.
	 *
	 * @param string $hook Job name.
	 * @return int|null
	 */
	public function next_run( string $hook ): ?int {
		if ( ! $this->available() || ! function_exists( 'as_next_scheduled_action' ) ) {
			return null;
		}
		$next = as_next_scheduled_action( $hook, null, self::GROUP );
		if ( false === $next ) {
			return null;
		}
		return true === $next ? 0 : (int) $next;
	}

	/**
	 * Plan a recurring job.
	 *
	 * @param int    $first    Unix time of the first run.
	 * @param int    $interval Seconds between runs.
	 * @param string $hook     Job name.
	 * @return bool
	 */
	public function schedule_recurring( int $first, int $interval, string $hook ): bool {
		if ( ! $this->available() || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return false;
		}
		return as_schedule_recurring_action( $first, $interval, $hook, array(), self::GROUP, true ) > 0;
	}

	/**
	 * Cancel every waiting job of this plugin, and the timer of the library itself.
	 *
	 * The library keeps a recurring WordPress cron entry that starts its runs. WordPress would repeat that
	 * entry forever, also when no plugin with the library is left. Another plugin that uses the library
	 * plans the entry again at the start of its next request.
	 */
	public function clear(): void {
		if ( $this->describe()['initialized'] && function_exists( 'as_unschedule_all_actions' ) ) {
			// Without a job name the library cancels by group, whatever name and arguments a job has.
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
		wp_unschedule_hook( self::LIBRARY_TIMER );
	}

	/**
	 * Version of the running copy, by the directory it runs from.
	 *
	 * @var array<string, string>
	 */
	private static array $versions = array();

	/**
	 * Describe the queue library for diagnostics.
	 *
	 * The version is read from the running copy itself. The library's own version list is
	 * empty when it starts late, as it does in the request that activates the plugin.
	 *
	 * @return array{loaded: bool, initialized: bool, version: string, bundled: bool}
	 */
	public function describe(): array {
		$loaded = class_exists( 'ActionScheduler', false );
		$source = $loaded ? (string) \ActionScheduler::plugin_path( '' ) : '';
		$own    = dirname( __DIR__, 3 ) . '/vendor/woocommerce/action-scheduler';
		if ( '' !== $source && ! isset( self::$versions[ $source ] ) ) {
			$header                    = get_file_data( $source . '/action-scheduler.php', array( 'version' => 'Version' ) );
			self::$versions[ $source ] = (string) ( $header['version'] ?? '' );
		}
		return array(
			'loaded'      => $loaded,
			'initialized' => $loaded && \ActionScheduler::is_initialized(),
			'version'     => self::$versions[ $source ] ?? '',
			'bundled'     => '' !== $source && wp_normalize_path( $source ) === wp_normalize_path( $own ),
		);
	}
}
