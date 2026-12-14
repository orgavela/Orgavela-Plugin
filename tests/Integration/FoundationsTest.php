<?php
namespace UOP\Tests\Integration;

use DateTimeImmutable;
use UOP\Application\Event\DomainEventDto;
use UOP\Application\Identity\{DelegationService, PersonService};
use UOP\Application\Policy\{Actor, CapabilityRegistry, PolicyObject, PolicyService};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId, SqlTime, SystemClock, ValidityWindow};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Installer, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\{ActionSchedulerQueue, OutboxDispatcher, QueueHealth};

/**
 * Roadmap package 0.2-I: what every later version builds on. The interface follows the language of the site
 * (D1-6, F6-17), and nothing is right only because a background run came in time (O04).
 * Synthetic data only.
 */
final class FoundationsTest extends IntegrationTestCase {
    private const PLUGIN = 'uop-core/uop-core.php';
    private WpdbConnection $db;
    private OrgScope $scope;
    private string $prefix;
    private Kernel $kernel;

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error'] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        // WordPress does these two steps when it loads the plugin; the tests start it without WordPress.
        wp_register_plugin_realpath(WP_PLUGIN_DIR . '/' . self::PLUGIN);
        include_once WP_PLUGIN_DIR . '/' . self::PLUGIN;
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
    }

    protected function tearDown(): void {
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        remove_all_actions('uop_domain_event');
        remove_all_actions('doing_it_wrong_run');
        remove_all_filters('gettext_uop-core');
        wp_set_current_user(0);
        Bootstrap::deactivate();
    }

    private function account(string $role): int {
        $id = wp_create_user('uop_f_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'f_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** Run something as a site in the given language would. */
    private function in(string $locale, callable $do): mixed {
        $language = static fn(): string => $locale;
        add_filter('pre_determine_locale', $language);
        unload_textdomain('uop-core', true);
        try {
            return $do();
        } finally {
            remove_filter('pre_determine_locale', $language);
            unload_textdomain('uop-core', true);
        }
    }

    /** D1-6, F6-17: German on a German site, in every German variant; English everywhere else. */
    public function test_texts_follow_the_language_of_the_site(): void {
        $faults = [];
        add_action('doing_it_wrong_run', static function ($function, $message) use (&$faults): void { $faults[] = $function . ': ' . wp_strip_all_tags((string) $message); }, 10, 2);
        $label = static fn(): string => __('UOP Core schema is current', 'uop-core');
        self::assertSame('UOP Core schema is current', $label(), 'English is the language of the code.');
        foreach (['de_DE', 'de_DE_formal', 'de_AT', 'de_CH', 'de_CH_informal'] as $german) {
            self::assertSame('Die Datenbanktabellen von UOP Core sind aktuell', $this->in($german, $label), $german . ' gets the German text.');
        }
        foreach (['en_GB', 'fr_FR', 'nl_NL'] as $other) self::assertSame('UOP Core schema is current', $this->in($other, $label), $other . ' gets the English text.');
        self::assertSame('UOP Core schema is current', $label());

        $this->in('de_DE', function (): void {
            // Site Health, both tests, as WordPress calls them.
            $schema = Installer::health();
            self::assertSame(['good', 'Die Datenbanktabellen von UOP Core sind aktuell'], [$schema['status'], $schema['label']]);
            self::assertStringContainsString('UOP Core benötigt Schema- und Datenversion 1 mit allen 28 Tabellen.', $schema['description']);
            self::assertStringContainsString('Migrationsstand: complete.', $schema['description']);
            $this->kernel->get(OutboxDispatcher::class)->ensure_scheduled();
            $queue = Bootstrap::queue_health();
            self::assertSame(['good', 'Die Hintergrund-Warteschlange von UOP Core arbeitet'], [$queue['status'], $queue['label']]);
            self::assertStringContainsString('Ereignisse, die auf Zustellung warten: 0. Ältestes seit (UTC): keines.', $queue['description']);
            self::assertStringNotContainsString('Events waiting', $queue['description']);
            // The roles keep their stored English names and are shown in German.
            foreach (['org_manager' => 'UOP Organisationsleitung', 'event_manager' => 'UOP Veranstaltungsleitung', 'staff' => 'UOP Mitarbeit', 'viewer' => 'UOP Lesezugriff', 'participant' => 'UOP Teilnehmende'] as $key => $shown) {
                $stored = wp_roles()->get_names()['uop_' . $key] ?? null;
                self::assertSame('UOP ' . ucwords(str_replace('_', ' ', $key)), $stored);
                self::assertSame($shown, translate_user_role($stored));
            }
            self::assertSame('Administrator', translate_user_role('Administrator'), 'Other roles are left alone.');
            self::assertSame('UOP Staff', CapabilityRegistry::translate_role_name('UOP Staff', 'UOP Staff', 'Some other context'));
            // The plugin list.
            $listed = get_plugin_data(WP_PLUGIN_DIR . '/' . self::PLUGIN, false, true);
            self::assertSame(['UOP Core', 'Grundlage für die Verwaltung von Teilnehmenden, Anmeldungen und Veranstaltungen einer Organisation.'], [$listed['Name'], $listed['Description']]);
        });
        self::assertCount(count(CapabilityRegistry::roles()), array_filter(array_keys(wp_roles()->get_names()), static fn(string $role): bool => str_starts_with($role, 'uop_')));
        self::assertSame('UOP Org Manager', translate_user_role('UOP Org Manager'), 'English outside a German site.');
        self::assertSame([], $faults, 'WordPress reported a fault while the texts were loaded.');
    }

    /**
     * F6-17: at the start of a request WordPress does not know the reader yet. A message of the plugin is put
     * into words only when it is shown; a translation asked for earlier is reported by WordPress as a fault.
     */
    public function test_a_message_is_put_into_words_only_when_it_is_shown(): void {
        Bootstrap::deactivate();
        update_option('uop_db_version', Installer::latest_version() + 1);
        $asked = 0;
        add_filter('gettext_uop-core', static function ($translation) use (&$asked) { ++$asked; return $translation; });
        Bootstrap::boot('admin');
        self::assertNull(Bootstrap::kernel(), 'A database of a newer version keeps the plugin inert.');
        self::assertSame(0, $asked, 'Starting the plugin asked for a translation.');

        $shown = function (): string {
            ob_start();
            do_action('admin_notices');
            return (string) ob_get_clean();
        };
        wp_set_current_user($this->account('subscriber'));
        self::assertStringNotContainsString('UOP Core', $shown(), 'Only who may activate plugins sees the diagnosis.');
        self::assertSame(0, $asked);
        wp_set_current_user($this->account('administrator'));
        self::assertStringContainsString('UOP Core is not running: the database was written by a newer version', $shown());
        self::assertGreaterThan(0, $asked);
        self::assertStringContainsString('UOP Core läuft nicht: Die Datenbank wurde von einer neueren Version von UOP Core geschrieben', $this->in('de_DE', $shown));
    }

    /**
     * O04: the host of the first site has no cron jobs, so a background run may come late or never. On a site
     * where no run ever starts, every answer is still right and nothing is lost; Site Health says what waits.
     */
    public function test_everything_is_right_when_no_background_run_ever_happens(): void {
        // The activation plans the recurring check; from then on this site starts no background run.
        $this->kernel->get(OutboxDispatcher::class)->ensure_scheduled();
        $runs = did_action('action_scheduler_before_process_queue');
        $delivered = [];
        add_action('uop_domain_event', static function (DomainEventDto $event) use (&$delivered): void { $delivered[] = $event->event_uuid; });
        $now = SqlTime::now(new SystemClock());
        $new = static fn(): CorrelationId => CorrelationId::generate();
        $policy = $this->kernel->get(PolicyService::class);
        $admin = new Actor($this->account('administrator'));
        $child = $this->kernel->get(PersonService::class)->create($admin, $this->scope, 'Synthetic Child', null, $now, $new());
        $child_id = (int) $this->kernel->get(PersonRepository::class)->find($this->scope, $child)['id'];
        $view = new PolicyObject($this->scope->id, 'person', $child_id, $child_id);

        // 1. A right that has run out is refused at the next check. No clean-up has to come first.
        $parent = new Actor($this->account('uop_participant'));
        $later = (new DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s');
        $this->kernel->get(DelegationService::class)->grant($admin, $this->scope, $parent->user_id, $child, 'profile_view', 'organization', 0, null, $now, $new(), ValidityWindow::between(null, $later, $now));
        self::assertTrue($policy->can($parent, 'person.view', $view)->allowed);
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND actor_user_id = %d', [$this->prefix . 'delegations', '2000-01-01 00:00:00', $this->scope->id, $parent->user_id]);
        self::assertFalse($policy->can($parent, 'person.view', $view)->allowed, 'The stored end counts at the moment of the check.');
        self::assertSame('active', $this->db->rows('SELECT status FROM %i WHERE actor_user_id = %d', [$this->prefix . 'delegations', $parent->user_id])[0]['status'], 'No run has tidied the entry; the answer is right all the same.');

        // 2. An account that disappeared without the plugin noticing is refused at the next check.
        $other = new Actor($this->account('uop_participant'));
        $this->kernel->get(DelegationService::class)->grant($admin, $this->scope, $other->user_id, $child, 'profile_view', 'organization', 0, null, $now, $new());
        self::assertTrue($policy->can($other, 'person.view', $view)->allowed);
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => $other->user_id]);
        clean_user_cache($other->user_id);
        self::assertFalse($policy->can($other, 'person.view', $view)->allowed, 'The daily repair has not run; the check itself refuses.');
        $wpdb->delete($wpdb->usermeta, ['user_id' => $other->user_id]);

        // 3. Every change is stored together with its event. The events wait; none is lost.
        $dispatcher = $this->kernel->get(OutboxDispatcher::class);
        $backlog = $dispatcher->backlog();
        self::assertGreaterThanOrEqual(3, $backlog['pending']);
        self::assertSame([], $delivered);
        self::assertSame($runs, did_action('action_scheduler_before_process_queue'), 'This test must not have started a run so far.');

        // 4. Two hours later, still without a run: Site Health tells that runs are late and that events wait.
        $two_hours_later = new class implements Clock {
            public function now(): DateTimeImmutable { return new DateTimeImmutable('+2 hours'); }
        };
        $health = (new QueueHealth(new ActionSchedulerQueue(), $dispatcher->backlog(...), $two_hours_later))->test();
        self::assertSame('recommended', $health['status']);
        self::assertStringContainsString('Background runs are late', $health['description']);
        self::assertStringContainsString('Events waiting for delivery: ' . $backlog['pending'] . '.', $health['description']);
        self::assertStringContainsString('Events have been waiting for more than 15 minutes.', $health['description']);
        self::assertTrue($policy->can($admin, 'person.view', $view)->allowed, 'Waiting events keep nobody from working.');

        // 5. When a run does come, however late, every waiting event is delivered exactly once.
        add_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        try {
            for ($round = 0; $round < 50 && 0 !== \ActionScheduler::runner()->run('UOP test'); ++$round);
        } finally {
            remove_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        }
        self::assertSame(0, $dispatcher->backlog()['pending']);
        self::assertCount($backlog['pending'], $delivered);
        self::assertCount($backlog['pending'], array_unique($delivered));
    }
}
