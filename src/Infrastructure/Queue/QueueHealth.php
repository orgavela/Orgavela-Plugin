<?php
/**
 * Site Health report for the background queue.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Queue;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use UOP\Core\Clock;
use UOP\Infrastructure\Database\OutboxRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads counters and times only; never event contents. Changes nothing. */
final class QueueHealth {
	/**
	 * Seconds after which waiting work counts as late. Background runs are not
	 * punctual on every host, so a short delay is normal.
	 */
	public const LATE_AFTER = 900;

	/**
	 * Bind the sources of the report.
	 *
	 * @param JobQueue     $queue   Background queue.
	 * @param Closure|null $backlog Counter of undelivered events; null while the plugin is not running.
	 * @param Clock        $clock   Time source.
	 * @param mixed        $post_commit_error Stored diagnostic of the last failed post-commit callback, if any.
	 * @param bool         $cron_disabled Whether the site has switched off the start of background runs by page views.
	 * @phpstan-param (Closure(): array{pending: int, parked: int, oldest: string, held?: int})|null $backlog
	 */
	public function __construct( private JobQueue $queue, private ?Closure $backlog, private Clock $clock, private mixed $post_commit_error = null, private bool $cron_disabled = false ) {}

	/**
	 * Build the Site Health result.
	 *
	 * @return array<string, mixed>
	 */
	public function test(): array {
		$status = 'good';
		$lines  = array();
		$now    = $this->clock->now()->getTimestamp();
		$state  = $this->queue->describe();
		if ( ! $state['loaded'] ) {
			$status  = 'critical';
			$lines[] = __( 'The queue library (Action Scheduler) is not loaded. Events are stored but not delivered. Install the complete release package of UOP Core.', 'uop-core' );
		} elseif ( version_compare( $state['version'], ActionSchedulerQueue::MINIMUM_VERSION, '<' ) ) {
			$status  = 'critical';
			$lines[] = sprintf(
				/* translators: 1: running version of the queue library, 2: required version. */
				__( 'An outdated copy of the queue library is running (version %1$s, required: %2$s or newer). Another plugin loads it before UOP Core. Events are stored but not delivered.', 'uop-core' ),
				$state['version'],
				ActionSchedulerQueue::MINIMUM_VERSION
			);
		} else {
			$lines[] = sprintf(
				/* translators: 1: version of the queue library, 2: where the running copy comes from. */
				__( 'Queue library: Action Scheduler %1$s, %2$s.', 'uop-core' ),
				$state['version'],
				$state['bundled'] ? __( 'the copy shipped with UOP Core', 'uop-core' ) : __( 'a newer or equal copy shipped with another plugin', 'uop-core' )
			);
			if ( ! $state['initialized'] ) {
				$status  = 'recommended';
				$lines[] = __( 'The queue library has not finished starting in this request.', 'uop-core' );
			}
		}
		if ( null === $this->backlog ) {
			$status  = 'good' === $status ? 'recommended' : $status;
			$lines[] = __( 'UOP Core is not running in this request, so its events cannot be counted. See the UOP Core schema test.', 'uop-core' );
		} elseif ( 'critical' !== $status ) {
			try {
				$next = $this->queue->next_run( OutboxDispatcher::SWEEP_HOOK );
				if ( null === $next ) {
					$status  = 'recommended';
					$lines[] = __( 'The recurring check for undelivered events is not planned. It is planned again with the next page view in the administration.', 'uop-core' );
				} elseif ( $next > 0 && $next < $now - self::LATE_AFTER ) {
					$status  = 'recommended';
					$lines[] = sprintf(
						/* translators: %s: UTC date and time. */
						__( 'Background runs are late: the check for undelivered events was due at %s (UTC).', 'uop-core' ),
						$this->utc( $next )
					);
					$lines[] = $this->cron_disabled
						? __( 'On this site WordPress does not start background runs on page views (DISABLE_WP_CRON is set). They start only when a timer of the host calls wp-cron.php; it should do so at least every five minutes.', 'uop-core' )
						: __( 'On this site background runs start when a page is visited or when a timer calls wp-cron.php.', 'uop-core' );
				} else {
					$lines[] = $next > 0
						/* translators: %s: UTC date and time. */
						? sprintf( __( 'Next check for undelivered events: %s (UTC).', 'uop-core' ), $this->utc( $next ) )
						: __( 'The check for undelivered events is due or running now.', 'uop-core' );
				}
				$backlog = ( $this->backlog )();
				$oldest  = '' !== $backlog['oldest'] ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $backlog['oldest'], new DateTimeZone( 'UTC' ) ) : false;
				$lines[] = sprintf(
					/* translators: 1: number of events waiting, 2: UTC time of the oldest one or "none". */
					__( 'Events waiting for delivery: %1$d. Oldest since (UTC): %2$s.', 'uop-core' ),
					$backlog['pending'],
					'' !== $backlog['oldest'] ? $backlog['oldest'] : __( 'none', 'uop-core' )
				);
				if ( $backlog['pending'] > 0 && $oldest && $oldest->getTimestamp() < $now - self::LATE_AFTER ) {
					$status  = 'recommended';
					$lines[] = __( 'Events have been waiting for more than 15 minutes. Either background runs do not start, or delivery keeps failing.', 'uop-core' );
				}
				if ( $backlog['parked'] > 0 ) {
					$status  = 'recommended';
					$lines[] = sprintf(
						/* translators: 1: number of events, 2: number of attempts. */
						__( 'Events set aside after %2$d failed delivery attempts: %1$d. They are tried again once a day.', 'uop-core' ),
						$backlog['parked'],
						OutboxRepository::MAX_ATTEMPTS
					);
				}
				if ( ( $backlog['held'] ?? 0 ) > 0 ) {
					$lines[] = sprintf(
						/* translators: %d: number of events. */
						__( 'Events of organizations that are not active: %d. They are delivered when the organization is active again.', 'uop-core' ),
						$backlog['held']
					);
				}
			} catch ( Throwable $error ) {
				$status  = 'recommended';
				$lines[] = sprintf(
					/* translators: %s: safe exception class. */
					__( 'The queue could not be inspected. Error type: %s.', 'uop-core' ),
					get_class( $error )
				);
			}
		}
		if ( is_array( $this->post_commit_error ) && isset( $this->post_commit_error['type'] ) ) {
			$lines[] = sprintf(
				/* translators: 1: safe exception class, 2: numeric error code. */
				__( 'Last error in a callback after saving (the saved data is not affected): type %1$s, code %2$d.', 'uop-core' ),
				(string) $this->post_commit_error['type'],
				(int) ( $this->post_commit_error['code'] ?? 0 )
			);
		}
		$labels = array(
			'good'        => __( 'UOP Core background queue is working', 'uop-core' ),
			'recommended' => __( 'UOP Core background queue needs a look', 'uop-core' ),
			'critical'    => __( 'UOP Core cannot deliver events', 'uop-core' ),
		);
		return array(
			'label'       => $labels[ $status ],
			'status'      => $status,
			'badge'       => array(
				'label' => 'UOP Core',
				'color' => 'blue',
			),
			'description' => '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>',
			'actions'     => '',
			'test'        => 'uop_queue',
		);
	}

	/**
	 * Format a Unix time as UTC date and time.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private function utc( int $timestamp ): string {
		return ( new DateTimeImmutable( '@' . $timestamp ) )->format( 'Y-m-d H:i:s' );
	}
}
