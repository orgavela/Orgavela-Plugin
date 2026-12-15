<?php
/**
 * Queue delivery of transactional outbox events.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Queue;

use Throwable;
use UOP\Application\Event\DomainEventDto;
use UOP\Core\Clock;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\OutboxRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queues committed events and delivers them; consumers are explicitly at-least-once.
 *
 * An event is queued right after its transaction commits. The recurring sweep only
 * picks up what that step missed and what failed earlier. An event whose delivery keeps
 * failing is set aside after a few attempts and then tried again once a day, for as long
 * as it is undelivered.
 */
final class OutboxDispatcher {
	public const SWEEP_HOOK   = 'uop_outbox_sweep';
	public const CONSUME_HOOK = 'uop_outbox_consume';
	/**
	 * Seconds between two sweeps.
	 */
	public const SWEEP_INTERVAL = 300;
	/**
	 * Events one sweep queues per organization. A larger backlog drains over the
	 * following sweeps; no organization can use up a sweep alone.
	 */
	public const SWEEP_LIMIT = 200;

	/**
	 * Bind queue storage and the site's database.
	 *
	 * @param Connection       $db     Site database adapter.
	 * @param OutboxRepository $outbox Persistent domain events.
	 * @param string           $prefix Trusted WordPress table prefix.
	 * @param Clock            $clock  Domain time.
	 * @param JobQueue         $queue  Background queue.
	 */
	public function __construct(
		private Connection $db,
		private OutboxRepository $outbox,
		private string $prefix,
		private Clock $clock,
		private JobQueue $queue
	) {}

	/** Register the queue jobs; nothing is delivered inside a page view. */
	public function register_hooks(): void {
		add_action(
			self::SWEEP_HOOK,
			function (): void {
				$this->sweep();
			}
		);
		add_action( self::CONSUME_HOOK, array( $this, 'consume' ), 10, 2 );
		// Checked whenever the queue runs and on administration page views; an ordinary page view costs no query for this.
		add_action( 'action_scheduler_before_process_queue', array( $this, 'ensure_scheduled' ) );
		if ( is_admin() && ! wp_doing_ajax() ) {
			if ( did_action( 'init' ) ) {
				$this->ensure_scheduled();
			} else {
				add_action( 'init', array( $this, 'ensure_scheduled' ), 25 );
			}
		}
	}

	/** Plan the recurring sweep if it is missing. Failing here is reported by Site Health, not thrown. */
	public function ensure_scheduled(): void {
		try {
			if ( $this->queue->available() && null === $this->queue->next_run( self::SWEEP_HOOK ) ) {
				$this->queue->schedule_recurring( $this->clock->now()->getTimestamp() + 60, self::SWEEP_INTERVAL, self::SWEEP_HOOK );
			}
		} catch ( Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A missing sweep is visible in Site Health and planned again on the next administrator request.
			// The request that triggered this must not fail because of the queue.
		}
	}

	/**
	 * Queue one committed event. Called right after the commit and by the sweep.
	 *
	 * @param OrgScope $scope Organization of the event.
	 * @param PublicId $uuid  Event identity.
	 * @return bool False when the queue did not take the job; the sweep tries again.
	 */
	public function enqueue( OrgScope $scope, PublicId $uuid ): bool {
		try {
			return $this->queue->enqueue( self::CONSUME_HOOK, array( $scope->id, $uuid->to_string() ) );
		} catch ( Throwable ) {
			// The event is committed and stays unpublished; nothing is lost.
			return false;
		}
	}

	/**
	 * Queue undelivered events, for example after a crash between commit and queueing.
	 *
	 * @return int Number of events handed to the queue.
	 * @throws \RuntimeException If the organization cursor fails to advance.
	 */
	public function sweep(): int {
		if ( ! $this->queue->available() ) {
			return 0;
		}
		$queued  = 0;
		$last_id = 0;
		do {
			// Avoid silently starving every organization after the first 100.
			// Closed organizations remain excluded from new deliveries.
			$organizations = $this->db->rows(
				'SELECT id FROM %i WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d',
				array( $this->prefix . 'organizations', 'active', $last_id, 100 )
			);
			$batch_size    = count( $organizations );
			foreach ( $organizations as $organization ) {
				$organization_id = (int) $organization['id'];
				if ( $organization_id <= $last_id ) {
					throw new \RuntimeException( 'Outbox organization pagination cursor did not advance.' );
				}
				$last_id = $organization_id;
				$scope   = new OrgScope( $organization_id );
				foreach ( $this->outbox->pending( $scope, self::SWEEP_LIMIT ) as $event ) {
					try {
						$uuid = PublicId::from_binary( (string) $event['event_uuid'] );
					} catch ( Throwable ) {
						// One row with an unreadable identifier must not keep every organization after it from being served.
						continue;
					}
					if ( $this->enqueue( $scope, $uuid ) ) {
						++$queued;
					}
				}
			}
		} while ( 100 === $batch_size );
		return $queued;
	}

	/**
	 * Publish a committed event and acknowledge only after dispatch completes.
	 *
	 * The attempt is counted before the receivers run, so a run that dies in a
	 * receiver still uses up one of the five attempts.
	 *
	 * @param int    $organization_id Organization trusted from the queue.
	 * @param string $event_uuid      Canonical event UUID.
	 */
	public function consume( int $organization_id, string $event_uuid ): void {
		if ( $organization_id < 1 ) {
			return;
		}
		$scope = new OrgScope( $organization_id );
		$uuid  = PublicId::from_string( $event_uuid );
		$event = $this->outbox->find_pending( $scope, $uuid );
		if ( ! $event || ! $this->outbox->start_attempt( $scope, $uuid ) ) {
			return;
		}
		global $wp_current_filter;
		$depth = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : 0;
		try {
			$payload = json_decode( (string) $event['payload_json'], true, 64, JSON_THROW_ON_ERROR );
			$dto     = new DomainEventDto( $event_uuid, (string) $event['event_name'], (string) ( $payload['public_id'] ?? '' ) );
			do_action( 'uop_domain_event', $dto );
			$this->outbox->mark_published( $scope, $uuid );
		} catch ( Throwable $error ) {
			if ( is_array( $wp_current_filter ) && count( $wp_current_filter ) > $depth ) {
				// WordPress leaves the hook on its stack when a receiver throws; later code would believe it is still running.
				array_splice( $wp_current_filter, $depth ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the stack to its state before the failed hook.
			}
			$this->outbox->record_failure( $scope, $uuid, get_class( $error ) );
		}
	}

	/**
	 * Give every event that was set aside one more attempt. The daily maintenance run calls this,
	 * so delivery goes on for as long as an event is undelivered, without a failing receiver
	 * being called every few minutes.
	 *
	 * @return int Number of events the next sweep queues again.
	 */
	public function release_set_aside(): int {
		return $this->db->execute(
			'UPDATE %i SET attempts = %d WHERE published_at IS NULL AND attempts >= %d',
			array( $this->prefix . 'domain_events', OutboxRepository::MAX_ATTEMPTS - 1, OutboxRepository::MAX_ATTEMPTS )
		);
	}

	/**
	 * Count undelivered events of the whole site for diagnostics. No event content is read.
	 *
	 * Events of an organization that is not active are not delivered until it is active again.
	 * They are counted apart, so that they do not look like a delivery that hangs.
	 *
	 * @return array{pending: int, parked: int, oldest: string, held: int}
	 */
	public function backlog(): array {
		$rows = $this->db->rows(
			'SELECT COALESCE(SUM(o.status = %s AND e.attempts < %d), 0) AS pending, COALESCE(SUM(o.status = %s AND e.attempts >= %d), 0) AS parked, COALESCE(SUM(o.status IS NULL OR o.status <> %s), 0) AS held, MIN(CASE WHEN o.status = %s AND e.attempts < %d THEN e.occurred_at END) AS oldest FROM %i e LEFT JOIN %i o ON o.id = e.organization_id WHERE e.published_at IS NULL',
			array( 'active', OutboxRepository::MAX_ATTEMPTS, 'active', OutboxRepository::MAX_ATTEMPTS, 'active', 'active', OutboxRepository::MAX_ATTEMPTS, $this->prefix . 'domain_events', $this->prefix . 'organizations' )
		);
		return array(
			'pending' => (int) ( $rows[0]['pending'] ?? 0 ),
			'parked'  => (int) ( $rows[0]['parked'] ?? 0 ),
			'oldest'  => (string) ( $rows[0]['oldest'] ?? '' ),
			'held'    => (int) ( $rows[0]['held'] ?? 0 ),
		);
	}
}
