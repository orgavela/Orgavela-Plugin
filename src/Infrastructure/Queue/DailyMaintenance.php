<?php
/**
 * Daily background maintenance.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Queue;

use Closure;
use Throwable;
use UOP\Core\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs safety nets once a day. Nothing here is needed for correctness at the moment
 * of a request: a task only repairs what a missed event left behind.
 */
final class DailyMaintenance {
	public const HOOK = 'uop_daily_maintenance';
	/**
	 * Seconds between two runs.
	 */
	public const INTERVAL = 86400;

	/**
	 * Registered tasks by name.
	 *
	 * @var array<string, Closure(): void>
	 */
	private array $tasks = array();

	/**
	 * Bind the queue.
	 *
	 * @param JobQueue $queue Background queue.
	 * @param Clock    $clock Domain time.
	 */
	public function __construct( private JobQueue $queue, private Clock $clock ) {}

	/**
	 * Add a task. A failing task does not keep the others from running.
	 *
	 * @param string  $name Short name for diagnostics.
	 * @param Closure $task Work to do.
	 * @phpstan-param Closure(): void $task
	 */
	public function add( string $name, Closure $task ): void {
		$this->tasks[ $name ] = $task;
	}

	/** Register the job; an ordinary page view costs no query for this. */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->run();
			}
		);
		add_action( 'action_scheduler_before_process_queue', array( $this, 'ensure_scheduled' ) );
	}

	/** Plan the daily run if it is missing. */
	public function ensure_scheduled(): void {
		try {
			if ( $this->queue->available() && null === $this->queue->next_run( self::HOOK ) ) {
				$this->queue->schedule_recurring( $this->clock->now()->getTimestamp() + 300, self::INTERVAL, self::HOOK );
			}
		} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Planned again on the next run of the queue or the next activation.
			// The request that triggered this must not fail because of the queue.
		}
	}

	/**
	 * Run every task.
	 *
	 * @return list<string> Names of the tasks that failed.
	 */
	public function run(): array {
		$failed = array();
		foreach ( $this->tasks as $name => $task ) {
			try {
				$task();
			} catch ( Throwable ) {
				$failed[] = $name;
			}
		}
		return $failed;
	}
}
