<?php
namespace UOP\Tests\Integration;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use UOP\Application\Event\DomainEventDto;
use UOP\Application\Identity\PersonService;
use UOP\Application\Policy\Actor;
use UOP\Core\{Bootstrap, Clock, CorrelationId, PublicId, SystemClock, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Installer, OutboxRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\{ActionSchedulerQueue, DailyMaintenance, OutboxDispatcher, QueueHealth};
use UOP\Tests\Fixtures\RecordingQueue;

/**
 * Delivery of stored events through the real queue library, without a stand-in
 * (evaluation findings F1-03, F2-01, F2-02, F2-13, F2-16; operations topic O04).
 * Synthetic data only.
 */
final class QueueDeliveryTest extends IntegrationTestCase {
    private WpdbConnection $db;
    private OrgScope $scope;
    private string $prefix;
    /** @var list<DomainEventDto> */
    private array $delivered = [];
    /** @var callable */
    private $listener;

    protected function setUp(): void {
        global $wpdb;
        Bootstrap::deactivate();
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error'] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->delivered = [];
        $this->listener = function (DomainEventDto $event): void { $this->delivered[] = $event; };
        add_action('uop_domain_event', $this->listener);
    }

    protected function tearDown(): void {
        remove_all_actions('uop_domain_event');
        remove_all_actions('uop_person_created');
        Bootstrap::deactivate();
        wp_set_current_user(0);
    }

    private function outbox(): OutboxRepository { return new OutboxRepository($this->db, $this->prefix, new SystemClock()); }

    private function dispatcher(?OutboxRepository $outbox = null): OutboxDispatcher {
        return new OutboxDispatcher($this->db, $outbox ?? $this->outbox(), $this->prefix, new SystemClock(), new ActionSchedulerQueue());
    }

    private function append(OutboxRepository $outbox): PublicId {
        $uuid = PublicId::generate();
        $outbox->append($this->scope, $uuid, 'person', 1, 'person.created', CorrelationId::generate(), ['public_id' => PublicId::generate()->to_string()]);
        return $uuid;
    }

    private function waiting_jobs(): int {
        return count(as_get_scheduled_actions(['hook' => OutboxDispatcher::CONSUME_HOOK, 'group' => ActionSchedulerQueue::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1], 'ids'));
    }

    /**
     * Let the real queue runner work until nothing is left, as repeated background runs would.
     * Returns the number of delivery jobs of this plugin that were started. The runner also works on whatever
     * else has become due in the meantime (the recurring sweep, jobs of the library itself); counting those
     * made the result depend on how long the test suite had been running.
     *
     * The library measures its time limit of 30 seconds from the start of the PHP process. A background run is
     * a new process; this one is as old as the test suite. Past the limit every run would stop after one job.
     */
    private function run_queue(): int {
        $consumed = 0;
        $count = static function ($action_id) use (&$consumed): void {
            if (OutboxDispatcher::CONSUME_HOOK === \ActionScheduler::store()->fetch_action((string) $action_id)->get_hook()) ++$consumed;
        };
        add_action('action_scheduler_begin_execute', $count);
        add_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        try {
            for ($round = 0; $round < 500; ++$round) {
                if (0 === \ActionScheduler::runner()->run('UOP test')) break;
            }
        } finally {
            remove_action('action_scheduler_begin_execute', $count);
            remove_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        }
        return $consumed;
    }

    /** @return array<string, mixed> */
    private function event(PublicId $uuid): array {
        return $this->db->rows('SELECT published_at, attempts, last_error FROM %i WHERE event_uuid = %b', [$this->prefix . 'domain_events', $uuid->to_binary()])[0];
    }

    private function fixed_clock(string $time): Clock {
        return new class($time) implements Clock {
            public function __construct(private string $time) {}
            public function now(): DateTimeImmutable { return new DateTimeImmutable($this->time . ' UTC'); }
        };
    }

    /** F1-03, F2-01: the bundled library is really running, in a release that compares job arguments. */
    public function test_queue_library_is_loaded_initialised_and_new_enough(): void {
        self::assertTrue(function_exists('as_enqueue_async_action'), 'Queue library is not loaded.');
        $queue = new ActionSchedulerQueue();
        $state = $queue->describe();
        self::assertTrue($state['loaded']);
        self::assertTrue($state['initialized']);
        self::assertTrue($state['bundled'], 'The running copy is not the one shipped with the plugin.');
        self::assertTrue(version_compare($state['version'], ActionSchedulerQueue::MINIMUM_VERSION, '>='), 'Running version: ' . $state['version']);
        self::assertTrue($queue->available());
    }

    /** F2-01 and the outbox contract: commit, public hook, then the job; the booted plugin does it without help. */
    public function test_booted_plugin_queues_an_event_after_commit_and_delivers_it(): void {
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $admin = wp_create_user('uop_queue_' . bin2hex(random_bytes(4)), wp_generate_password(20), 'queue_' . bin2hex(random_bytes(4)) . '@example.invalid');
        self::assertIsInt($admin);
        (new \WP_User($admin))->set_role('administrator');

        $queued_when_hook_ran = null;
        add_action('uop_person_created', function (DomainEventDto $event) use (&$queued_when_hook_ran): void {
            $queued_when_hook_ran = as_has_scheduled_action(OutboxDispatcher::CONSUME_HOOK, [$this->scope->id, $event->event_uuid], ActionSchedulerQueue::GROUP);
        });
        $person = $kernel->get(PersonService::class)->create(new Actor($admin), $this->scope, 'Synthetic Person', 'synthetic@example.invalid', '2030-01-02 03:04:05', CorrelationId::generate());

        $rows = $this->db->rows('SELECT event_uuid, published_at FROM %i WHERE organization_id = %d AND event_name = %s', [$this->prefix . 'domain_events', $this->scope->id, 'person.created']);
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['published_at']);
        $uuid = PublicId::from_binary($rows[0]['event_uuid']);
        self::assertFalse($queued_when_hook_ran, 'The job was queued before the public post-commit hook ran.');
        self::assertTrue(as_has_scheduled_action(OutboxDispatcher::CONSUME_HOOK, [$this->scope->id, $uuid->to_string()], ActionSchedulerQueue::GROUP), 'No job was queued after the commit.');
        self::assertSame([], $this->delivered, 'Nothing is delivered inside the request that saved the data.');

        self::assertGreaterThanOrEqual(1, $this->run_queue());
        self::assertCount(1, $this->delivered);
        self::assertSame(['person.created', $uuid->to_string(), $person->to_string()], [$this->delivered[0]->event_name, $this->delivered[0]->event_uuid, $this->delivered[0]->public_id]);
        self::assertNotNull($this->event($uuid)['published_at']);
        self::assertSame(1, (int) $this->event($uuid)['attempts']);

        $kernel->get(OutboxDispatcher::class)->ensure_scheduled();
        self::assertIsInt(as_next_scheduled_action(OutboxDispatcher::SWEEP_HOOK, null, ActionSchedulerQueue::GROUP), 'Recurring sweep is not planned.');
        $health = Bootstrap::queue_health();
        self::assertSame('good', $health['status'], $health['description']);
        self::assertStringContainsString('the copy shipped with UOP Core', $health['description']);
        self::assertStringContainsString('Events waiting for delivery: 0.', $health['description']);
    }

    /** F2-02: one sweep queues every waiting event, not one; a second sweep does not queue them again. */
    public function test_sweep_queues_every_waiting_event_once(): void {
        $outbox = $this->outbox();
        $uuids = [];
        for ($i = 0; $i < 5; ++$i) $uuids[] = $this->append($outbox);
        $dispatcher = $this->dispatcher($outbox);
        self::assertSame(['pending' => 5, 'parked' => 0], array_intersect_key($dispatcher->backlog(), ['pending' => 0, 'parked' => 0]));

        self::assertSame(5, $dispatcher->sweep());
        self::assertSame(5, $this->waiting_jobs(), 'The sweep must queue all five events in one run.');
        $dispatcher->sweep();
        self::assertSame(5, $this->waiting_jobs(), 'A second sweep queued events that were already waiting.');

        $dispatcher->register_hooks();
        try {
            self::assertSame(5, $this->run_queue());
        } finally {
            remove_all_actions(OutboxDispatcher::CONSUME_HOOK);
            remove_all_actions(OutboxDispatcher::SWEEP_HOOK);
            remove_action('action_scheduler_before_process_queue', [$dispatcher, 'ensure_scheduled']);
        }
        self::assertCount(5, $this->delivered);
        self::assertEqualsCanonicalizing(array_map(static fn(PublicId $uuid): string => $uuid->to_string(), $uuids), array_map(static fn(DomainEventDto $event): string => $event->event_uuid, $this->delivered));
        self::assertSame(0, $dispatcher->backlog()['pending']);
    }

    /** Contract: a failing queue never undoes the saved data; the sweep picks the event up later. Order: hooks, then queue. */
    public function test_queue_failure_after_commit_leaves_the_event_for_the_sweep(): void {
        $diagnosed = [];
        $order = [];
        $queue = new RecordingQueue(true, true);
        $tx = new TransactionManager($this->db, static function (int $delay): void {}, static function (Throwable $error) use (&$diagnosed): void { $diagnosed[] = $error; });
        $dispatcher = null;
        $outbox = new OutboxRepository($this->db, $this->prefix, new SystemClock(), static function (OrgScope $scope, PublicId $uuid) use ($tx, &$dispatcher, &$order): void {
            $tx->after_hooks(static function () use (&$dispatcher, &$order, $scope, $uuid): void { $order[] = 'queue'; $order[] = $dispatcher->enqueue($scope, $uuid); });
        });
        $dispatcher = new OutboxDispatcher($this->db, $outbox, $this->prefix, new SystemClock(), $queue);

        $uuid = $tx->run(function () use ($outbox, $tx, &$order): PublicId {
            $uuid = $this->append($outbox);
            $tx->after_commit(static function () use (&$order): void { $order[] = 'hook'; });
            return $uuid;
        });
        self::assertSame(['hook', 'queue', false], $order, 'Queueing must follow the post-commit hooks and report failure without throwing.');
        self::assertSame([], $diagnosed);
        self::assertNull($this->event($uuid)['published_at']);

        $queue->broken = false;
        self::assertSame(1, $dispatcher->sweep());
        self::assertSame([[OutboxDispatcher::CONSUME_HOOK, [$this->scope->id, $uuid->to_string()]]], $queue->jobs);

        // A rolled-back transaction queues nothing.
        $queue->jobs = [];
        try {
            $tx->run(function () use ($outbox): void { $this->append($outbox); throw new RuntimeException('Synthetic failure.'); });
            self::fail('Expected the transaction to fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic failure.', $error->getMessage());
        }
        self::assertSame([], $queue->jobs);
        self::assertSame(1, $dispatcher->backlog()['pending'], 'The rolled-back event must not exist.');
    }

    /** F2-13: an attempt counts before the receivers run; after five the event is set aside and Site Health shows it. */
    public function test_attempts_count_before_delivery_and_failing_events_are_set_aside(): void {
        $outbox = $this->outbox();
        $uuid = $this->append($outbox);
        $dispatcher = new OutboxDispatcher($this->db, $outbox, $this->prefix, new SystemClock(), new RecordingQueue());
        $seen = [];
        remove_all_actions('uop_domain_event');
        add_action('uop_domain_event', function () use (&$seen, $uuid): void {
            $seen[] = (int) $this->event($uuid)['attempts'];
            throw new RuntimeException('Synthetic receiver failure.');
        });

        $dispatcher->consume($this->scope->id, $uuid->to_string());
        self::assertSame([1], $seen, 'The attempt was not counted before the receiver ran.');
        self::assertSame(['1', 'RuntimeException', null], [(string) $this->event($uuid)['attempts'], $this->event($uuid)['last_error'], $this->event($uuid)['published_at']]);
        self::assertFalse(doing_action('uop_domain_event'), 'WordPress still believes the failed hook is running.');
        self::assertSame(['pending' => 1, 'parked' => 0], array_intersect_key($dispatcher->backlog(), ['pending' => 0, 'parked' => 0]));

        for ($i = 0; $i < 6; ++$i) $dispatcher->consume($this->scope->id, $uuid->to_string());
        self::assertSame([1, 2, 3, 4, 5], $seen, 'A set-aside event must not reach the receivers again.');
        self::assertSame(OutboxRepository::MAX_ATTEMPTS, (int) $this->event($uuid)['attempts']);
        self::assertNull($outbox->find_pending($this->scope, $uuid));
        self::assertSame(['pending' => 0, 'parked' => 1], array_intersect_key($dispatcher->backlog(), ['pending' => 0, 'parked' => 0]));
        self::assertSame(0, $dispatcher->sweep(), 'A set-aside event must not be queued again.');

        $queue = new RecordingQueue();
        $queue->recurring[OutboxDispatcher::SWEEP_HOOK] = time() + 60;
        $health = (new QueueHealth($queue, $dispatcher->backlog(...), new SystemClock()))->test();
        self::assertSame('recommended', $health['status']);
        self::assertStringContainsString('Events set aside after 5 failed delivery attempts: 1. They are tried again once a day.', $health['description']);

        // ZD-01: delivery goes on for as long as the event is undelivered. The daily run gives it one more attempt.
        $counts = static fn(): array => array_intersect_key($dispatcher->backlog(), ['pending' => 0, 'parked' => 0]);
        self::assertSame(1, $dispatcher->release_set_aside());
        self::assertSame(['pending' => 1, 'parked' => 0], $counts());
        self::assertSame(1, $dispatcher->sweep(), 'The released event is queued by the next sweep.');
        $dispatcher->consume($this->scope->id, $uuid->to_string());
        $dispatcher->consume($this->scope->id, $uuid->to_string());
        self::assertSame([1, 2, 3, 4, 5, 5], $seen, 'A released event gets exactly one more attempt.');
        self::assertSame(['pending' => 0, 'parked' => 1], $counts());
        // Once the receiver works again, the next daily attempt delivers the event, and nothing is left to release.
        remove_all_actions('uop_domain_event');
        add_action('uop_domain_event', $this->listener);
        self::assertSame(1, $dispatcher->release_set_aside());
        $dispatcher->consume($this->scope->id, $uuid->to_string());
        self::assertNotNull($this->event($uuid)['published_at']);
        self::assertSame([$uuid->to_string()], array_map(static fn(DomainEventDto $event): string => $event->event_uuid, $this->delivered));
        self::assertSame(0, $dispatcher->release_set_aside());
        self::assertSame(['pending' => 0, 'parked' => 0], $counts());
    }

    /** ZD-01: the daily maintenance run of the booted plugin is what releases events that were set aside. */
    public function test_the_daily_run_releases_events_that_were_set_aside(): void {
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $uuid = $this->append($this->outbox());
        $this->db->execute('UPDATE %i SET attempts = %d WHERE event_uuid = %b', [$this->prefix . 'domain_events', OutboxRepository::MAX_ATTEMPTS, $uuid->to_binary()]);
        self::assertSame(1, $kernel->get(OutboxDispatcher::class)->backlog()['parked']);
        self::assertSame([], $kernel->get(DailyMaintenance::class)->run(), 'A task of the daily run failed.');
        self::assertSame(OutboxRepository::MAX_ATTEMPTS - 1, (int) $this->event($uuid)['attempts']);
        self::assertSame(['pending' => 1, 'parked' => 0], array_intersect_key($kernel->get(OutboxDispatcher::class)->backlog(), ['pending' => 0, 'parked' => 0]));
    }

    /**
     * ZD-02: events of an organization that is not active are not delivered. Site Health counts them apart, so
     * that they do not look like a delivery that hangs for ever. ZD-05: one unreadable row does not stop the sweep.
     */
    public function test_events_of_inactive_organizations_are_counted_apart_and_a_broken_row_is_skipped(): void {
        $outbox = $this->outbox();
        $queue = new RecordingQueue();
        $queue->recurring[OutboxDispatcher::SWEEP_HOOK] = time() + 60;
        $dispatcher = new OutboxDispatcher($this->db, $outbox, $this->prefix, new SystemClock(), $queue);
        $organizations = $this->prefix . 'organizations';
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$organizations, PublicId::generate()->to_binary(), 'Synthetic Later', 'synthetic-later', 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00']);
        $later = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$organizations, 'synthetic-later'])[0]['id']);
        self::assertGreaterThan($this->scope->id, $later->id);
        $first = $this->append($outbox);
        $second = PublicId::generate();
        $outbox->append($later, $second, 'person', 1, 'person.created', CorrelationId::generate(), ['public_id' => PublicId::generate()->to_string()]);
        // An event whose organization no longer exists at all.
        $outbox->append(new OrgScope(999999), PublicId::generate(), 'person', 1, 'person.created', CorrelationId::generate(), ['public_id' => PublicId::generate()->to_string()]);
        $old = '2020-01-01 00:00:00';
        $this->db->execute('UPDATE %i SET occurred_at = %s', [$this->prefix . 'domain_events', $old]);
        $health = fn(): array => (new QueueHealth($queue, $dispatcher->backlog(...), new SystemClock()))->test();

        self::assertSame(['pending' => 2, 'parked' => 0, 'oldest' => $old, 'held' => 1], $dispatcher->backlog());
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$organizations, 'archived', $this->scope->id]);
        self::assertSame(['pending' => 1, 'parked' => 0, 'oldest' => $old, 'held' => 2], $dispatcher->backlog());
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$organizations, 'archived', $later->id]);
        self::assertSame(['pending' => 0, 'parked' => 0, 'oldest' => '', 'held' => 3], $dispatcher->backlog());
        self::assertSame(0, $dispatcher->sweep());
        $report = $health();
        self::assertSame('good', $report['status'], 'Events that are held on purpose are no fault of the queue.');
        self::assertStringContainsString('Events waiting for delivery: 0.', $report['description']);
        self::assertStringContainsString('Events of organizations that are not active: 3.', $report['description']);

        // Active again, the events are delivered. A row with an unreadable identifier in the first organization
        // must not keep the organization after it from being served.
        $this->db->execute('UPDATE %i SET status = %s', [$organizations, 'active']);
        $this->db->execute('UPDATE %i SET event_uuid = %b WHERE event_uuid = %b', [$this->prefix . 'domain_events', str_repeat("\x11", 16), $first->to_binary()]);
        self::assertSame(1, $dispatcher->sweep(), 'The sweep stopped at the unreadable row.');
        self::assertSame([[OutboxDispatcher::CONSUME_HOOK, [$later->id, $second->to_string()]]], $queue->jobs);
        self::assertSame(1, $dispatcher->backlog()['held'], 'Only the event without an organization is still held.');
    }

    /** O04, F2-16: Site Health names a missing, outdated, unplanned or late queue and the last post-commit error. */
    public function test_site_health_reports_the_state_of_the_queue(): void {
        $clock = $this->fixed_clock('2030-01-02 12:00:00');
        $now = $clock->now()->getTimestamp();
        $empty = static fn(): array => ['pending' => 0, 'parked' => 0, 'oldest' => ''];
        $report = static fn(RecordingQueue $queue, ?\Closure $backlog, mixed $error = null): array => (new QueueHealth($queue, $backlog, $clock, $error))->test();

        $missing = $report(new RecordingQueue(false, false, ''), $empty);
        self::assertSame('critical', $missing['status']);
        self::assertStringContainsString('is not loaded', $missing['description']);

        $old = $report(new RecordingQueue(false, false, '3.9.3'), $empty);
        self::assertSame('critical', $old['status']);
        self::assertStringContainsString('version 3.9.3, required: 4.0.0', $old['description']);

        $unplanned = $report(new RecordingQueue(), $empty);
        self::assertSame('recommended', $unplanned['status']);
        self::assertStringContainsString('is not planned', $unplanned['description']);

        $late_queue = new RecordingQueue();
        $late_queue->recurring[OutboxDispatcher::SWEEP_HOOK] = $now - 3600;
        $late = $report($late_queue, $empty);
        self::assertSame('recommended', $late['status']);
        self::assertStringContainsString('Background runs are late: the check for undelivered events was due at 2030-01-02 11:00:00 (UTC).', $late['description']);

        $planned = new RecordingQueue();
        $planned->recurring[OutboxDispatcher::SWEEP_HOOK] = $now + 120;
        $stuck = $report($planned, static fn(): array => ['pending' => 3, 'parked' => 0, 'oldest' => '2030-01-02 11:30:00']);
        self::assertSame('recommended', $stuck['status']);
        self::assertStringContainsString('Events waiting for delivery: 3. Oldest since (UTC): 2030-01-02 11:30:00.', $stuck['description']);
        self::assertStringContainsString('waiting for more than 15 minutes', $stuck['description']);

        $fresh = $report($planned, static fn(): array => ['pending' => 3, 'parked' => 0, 'oldest' => '2030-01-02 11:55:00'], ['type' => 'RuntimeException', 'code' => 7]);
        self::assertSame('good', $fresh['status'], 'A short wait is normal and must not raise an alarm.');
        self::assertStringContainsString('Next check for undelivered events: 2030-01-02 12:02:00 (UTC).', $fresh['description']);
        self::assertStringContainsString('Last error in a callback after saving (the saved data is not affected): type RuntimeException, code 7.', $fresh['description']);

        $inert = $report($planned, null);
        self::assertSame('recommended', $inert['status']);
        self::assertStringContainsString('UOP Core is not running in this request', $inert['description']);

        $broken = $report($planned, static function (): array { throw new RuntimeException('Synthetic.'); });
        self::assertSame('recommended', $broken['status']);
        self::assertStringContainsString('Error type: RuntimeException.', $broken['description']);
        self::assertStringNotContainsString('Synthetic.', $broken['description'], 'Exception messages must not be shown.');
    }

    /**
     * F5-09: deactivation leaves nothing planned. Every waiting job of the plugin goes, whatever its name, and
     * so does the timer of the library, which WordPress would otherwise repeat forever. The stored events stay,
     * and so does a job of anything else.
     */
    public function test_deactivation_removes_planned_runs_and_keeps_events(): void {
        $outbox = $this->outbox();
        $uuid = $this->append($outbox);
        $dispatcher = $this->dispatcher($outbox);
        $dispatcher->ensure_scheduled();
        self::assertTrue($dispatcher->enqueue($this->scope, $uuid));
        self::assertIsInt(as_next_scheduled_action(OutboxDispatcher::SWEEP_HOOK, null, ActionSchedulerQueue::GROUP));
        self::assertSame(1, $this->waiting_jobs());
        // A job a later version plans under a new name, a job of another plugin, and the timer of the library.
        self::assertGreaterThan(0, as_schedule_single_action(time() + 3600, 'uop_synthetic_later_job', ['a', 7], ActionSchedulerQueue::GROUP));
        self::assertGreaterThan(0, as_schedule_single_action(time() + 3600, 'synthetic_foreign_job', ['a'], 'synthetic-foreign'));
        wp_schedule_event(time() + 60, 'hourly', ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']);
        $waiting = static fn(): int => count(as_get_scheduled_actions(['group' => ActionSchedulerQueue::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1], 'ids'));
        self::assertSame(3, $waiting());

        Bootstrap::deactivate();
        self::assertFalse(as_next_scheduled_action(OutboxDispatcher::SWEEP_HOOK, null, ActionSchedulerQueue::GROUP));
        self::assertSame(0, $this->waiting_jobs());
        self::assertSame(0, $waiting(), 'A job of the plugin is still waiting.');
        self::assertFalse(wp_next_scheduled(ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']), 'The timer of the library would run on without the plugin.');
        self::assertIsInt(as_next_scheduled_action('synthetic_foreign_job', ['a'], 'synthetic-foreign'), 'A job of something else was cancelled.');
        as_unschedule_all_actions('synthetic_foreign_job', ['a'], 'synthetic-foreign');
        self::assertNull($this->event($uuid)['published_at']);
        self::assertSame(1, $dispatcher->backlog()['pending'], 'Deactivation must not delete stored events.');

        // Activated again, the plugin plans its runs again and delivers what waited.
        Bootstrap::activate();
        self::assertIsInt(as_next_scheduled_action(OutboxDispatcher::SWEEP_HOOK, null, ActionSchedulerQueue::GROUP));
        self::assertIsInt(as_next_scheduled_action(\UOP\Infrastructure\Queue\DailyMaintenance::HOOK, null, ActionSchedulerQueue::GROUP));
        self::assertSame(1, Bootstrap::kernel()->get(OutboxDispatcher::class)->sweep());
        self::assertSame(1, $this->run_queue());
        self::assertNotNull($this->event($uuid)['published_at']);
    }

    /**
     * Load test. Direct path: every event is queued at its commit. Catch-up path: a backlog that was
     * never queued drains through consecutive sweeps, at most SWEEP_LIMIT events per organization and sweep.
     * UOP_LOAD_EVENTS raises the volume for a manual run.
     */
    public function test_load_every_event_is_delivered_exactly_once(): void {
        $count = max(50, (int) (getenv('UOP_LOAD_EVENTS') ?: 300));
        $backlog = OutboxDispatcher::SWEEP_LIMIT * 2 + 50;
        $tx = new TransactionManager($this->db, static function (int $delay): void {}, static function (Throwable $error): void { throw $error; });
        $dispatcher = null;
        $outbox = new OutboxRepository($this->db, $this->prefix, new SystemClock(), static function (OrgScope $scope, PublicId $uuid) use ($tx, &$dispatcher): void {
            $tx->after_hooks(static function () use (&$dispatcher, $scope, $uuid): void { $dispatcher->enqueue($scope, $uuid); });
        });
        $dispatcher = $this->dispatcher($outbox);
        $dispatcher->register_hooks();
        // This test calls the sweep itself and counts what each call queues. A recurring sweep planned by a
        // queue run would become due after 60 seconds on a slow machine and take part of the backlog first.
        remove_action('action_scheduler_before_process_queue', [$dispatcher, 'ensure_scheduled']);
        try {
            $started = microtime(true);
            for ($i = 0; $i < $count; ++$i) $tx->run(function () use ($outbox): void { $this->append($outbox); });
            $queued_in = microtime(true) - $started;
            self::assertSame($count, $this->waiting_jobs(), 'Every committed event must be queued at once.');

            $started = microtime(true);
            self::assertSame($count, $this->run_queue());
            $delivered_in = microtime(true) - $started;
            self::assertCount($count, $this->delivered);
            self::assertSame($count, count(array_unique(array_map(static fn(DomainEventDto $event): string => $event->event_uuid, $this->delivered))), 'An event was delivered twice.');
            self::assertSame(0, $dispatcher->backlog()['pending']);

            // Catch-up path: events stored while the queue was unavailable.
            $this->delivered = [];
            $silent = $this->outbox();
            for ($i = 0; $i < $backlog; ++$i) $this->append($silent);
            $sweeps = [];
            $started = microtime(true);
            for ($round = 0; $round < 10 && $dispatcher->backlog()['pending'] > 0; ++$round) {
                $sweeps[] = $dispatcher->sweep();
                $this->run_queue();
            }
            $caught_up_in = microtime(true) - $started;
            self::assertSame([OutboxDispatcher::SWEEP_LIMIT, OutboxDispatcher::SWEEP_LIMIT, 50], $sweeps, 'Each sweep takes at most the limit per organization and the backlog drains completely.');
            self::assertCount($backlog, $this->delivered);
            self::assertSame($backlog, count(array_unique(array_map(static fn(DomainEventDto $event): string => $event->event_uuid, $this->delivered))));
            self::assertSame(['pending' => 0, 'parked' => 0], array_intersect_key($dispatcher->backlog(), ['pending' => 0, 'parked' => 0]));
            fwrite(STDERR, sprintf("\nQueue load test: %d events queued at commit in %.1f s and delivered in %.1f s; backlog of %d caught up by %d sweeps in %.1f s.\n", $count, $queued_in, $delivered_in, $backlog, count($sweeps), $caught_up_in));
        } finally {
            remove_all_actions(OutboxDispatcher::CONSUME_HOOK);
            remove_all_actions(OutboxDispatcher::SWEEP_HOOK);
            remove_action('action_scheduler_before_process_queue', [$dispatcher, 'ensure_scheduled']);
        }
    }
}
