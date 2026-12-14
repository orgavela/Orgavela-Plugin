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
	 * Remove every waiting job of this name, whatever its arguments.
	 *
	 * @param string $hook Job name; UOP job names are prefixed and belong to this plugin alone.
	 */
	public function unschedule( string $hook ): void {
		if ( '' !== $hook && $this->describe()['initialized'] && function_exists( 'as_unschedule_all_actions' ) ) {
			// With a group or arguments the library would only match jobs with exactly these arguments.
			as_unschedule_all_actions( $hook );
		}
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
