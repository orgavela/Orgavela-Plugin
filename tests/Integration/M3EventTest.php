<?php
namespace UOP\Tests\Integration;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AssignmentService, PersonService};
use UOP\Application\Policy\Actor;
use UOP\Application\Query\{EventReadService, FormReadService};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId};
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{EventDirectory, EventRepository, Installer, OccurrenceRepository, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{AdminMenu, EventPostType, EventScreen, StepNotice};

/**
 * Roadmap package 0.3-B on the booted plugin: events, their settings and their dates, with WordPress roles,
 * a second organization and a real database (evaluation findings F3-01, F3-02, F3-11, Z4-01, M3-04, M3-05).
 * Synthetic data only.
 */
final class M3EventTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private const DENIED = 'Event access denied.';
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private EventService $events;
    private EventReadService $reading;

    protected function setUp(): void {
        global $wpdb;
        Bootstrap::deactivate();
        wp_set_current_user(0);
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error','uop_rewrite_version'] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        // Every test starts without events: none depends on what another one left.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_type = %s OR (post_type = 'revision' AND post_title LIKE %s)", EventPostType::TYPE, 'Synthetic%'));
        wp_cache_flush();
        // WordPress does these two steps when it loads the plugin; the tests start it without WordPress. The German texts need them.
        wp_register_plugin_realpath(WP_PLUGIN_DIR . '/uop-core/uop-core.php');
        include_once WP_PLUGIN_DIR . '/uop-core/uop-core.php';
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', self::NOW, self::NOW]);
        $this->other = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->admin = new Actor($this->account('administrator'));
        $this->events = $this->kernel->get(EventService::class);
        $this->reading = $this->kernel->get(EventReadService::class);
    }

    protected function tearDown(): void {
        wp_set_current_user(0);
        remove_all_filters('wp_die_handler');
        remove_all_filters('wp_die_ajax_handler');
        remove_filter('wp_doing_ajax', '__return_true');
        remove_all_filters('rewrite_rules_array');
        remove_all_filters('wp_redirect');
        $GLOBALS['current_screen'] = null;
        unset($GLOBALS['post']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        update_option('timezone_string', '');
        Bootstrap::deactivate();
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_e_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'e_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, int $event = 0, ?OrgScope $scope = null): Actor {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, $event ? 'event' : 'organization', $event, 'personal', self::NOW, CorrelationId::generate());
        return new Actor($id);
    }

    /** A post of the given type, saved by nobody in particular: the plugin sets nothing up by itself. */
    private function post(string $status = 'draft', string $type = EventPostType::TYPE): int {
        $id = wp_insert_post(['post_type' => $type, 'post_title' => 'Synthetic ' . bin2hex(random_bytes(3)), 'post_status' => $status, 'post_content' => 'Synthetic text.'], true);
        self::assertIsInt($id);
        return $id;
    }

    /** An event of the organization, set up by the administrator. */
    private function event(?OrgScope $scope = null, string $zone = 'Europe/Berlin', string $status = 'draft'): int {
        $post = $this->post($status);
        $this->events->configure($this->admin, $scope ?? $this->scope, $post, $zone, self::NOW, CorrelationId::generate());
        return $post;
    }

    private function form(string $key, ?OrgScope $scope = null, string $context = 'event'): PublicId {
        return $this->kernel->get(FormService::class)->create($this->admin, $scope ?? $this->scope, $key, 'Synthetic ' . $key, $context,
            ['schema_version' => 1, 'fields' => [['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false]]], self::NOW, CorrelationId::generate());
    }

    /** A registration as a later package will store it. */
    private function registration(int $post, ?OrgScope $scope = null, int $occurrence = 0, string $status = 'submitted'): void {
        $scope ??= $this->scope;
        $person = $this->kernel->get(PersonService::class)->create($this->admin, $scope, 'Synthetic Participant', null, self::NOW, CorrelationId::generate());
        $person_id = (int) $this->kernel->get(PersonRepository::class)->find($scope, $person)['id'];
        $this->db->execute('INSERT INTO %i (public_id, submission_key, organization_id, person_id, event_post_id, occurrence_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b, %b, %d, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'registrations', PublicId::generate()->to_binary(), PublicId::generate()->to_binary(), $scope->id, $person_id, $post, $occurrence, 1, $status, 'frontend', self::NOW, self::NOW, self::NOW]);
    }

    /** @return array{timezone: string, registration_open_at: ?string, registration_close_at: ?string, form: ?string} */
    private static function settings(string $zone = 'Europe/Berlin', ?string $open = null, ?string $close = null, ?PublicId $form = null): array {
        return ['timezone' => $zone, 'registration_open_at' => $open, 'registration_close_at' => $close, 'form' => $form?->to_string()];
    }

    private static function window(string $day = '2030-07-20', string $zone = 'Europe/Berlin', string $offset = '+02:00'): OccurrenceWindow {
        return new OccurrenceWindow($day . 'T19:00:00' . $offset, $day . 'T21:00:00' . $offset, $zone);
    }

    /** @return list<array{actor: int, object: int, data: array<string, mixed>}> */
    private function audit(string $action, ?OrgScope $scope = null): array {
        $rows = $this->db->rows('SELECT actor_user_id, object_type, object_id, data_json FROM %i WHERE organization_id = %d AND action = %s ORDER BY id ASC', [$this->prefix . 'audit_log', ($scope ?? $this->scope)->id, $action]);
        return array_map(static fn(array $row): array => ['actor' => (int) $row['actor_user_id'], 'object' => (int) $row['object_id'], 'data' => (array) json_decode((string) $row['data_json'], true)], $rows);
    }

    /** @return list<string> Names of the stored events of the organization, oldest first. */
    private function stored(?OrgScope $scope = null): array {
        return array_column($this->db->rows('SELECT event_name FROM %i WHERE organization_id = %d AND aggregate_type = %s ORDER BY id ASC', [$this->prefix . 'domain_events', ($scope ?? $this->scope)->id, 'event']), 'event_name');
    }

    /** Everything a refused call may not change: rows of the package, the audit log, the stored events and the posts. */
    private function state(): string {
        global $wpdb;
        $state = [];
        foreach (['event_settings' => 'event_post_id', 'event_occurrences' => 'id', 'audit_log' => 'id', 'domain_events' => 'id'] as $table => $order) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY %i ASC', [$this->prefix . $table, $order]);
        }
        $state['posts'] = $this->db->rows('SELECT ID, post_status, post_title FROM %i WHERE post_type = %s ORDER BY ID ASC', [$wpdb->posts, EventPostType::TYPE]);
        return md5(serialize($state));
    }

    /** @param class-string<Throwable> $class */
    private function refused(string $class, string $message, callable $attempt): void {
        $before = $this->state();
        try { $attempt(); self::fail('Accepted: ' . $message); }
        catch (Throwable $error) {
            self::assertSame([$class, $message], [get_class($error), $error->getMessage()]);
        }
        self::assertSame($before, $this->state(), 'A refused call changed something: ' . $message);
    }

    /** @return array<string, Actor> Accounts that may not set up or manage an event of the organization as a whole. */
    private function without_the_right(): array {
        $role_only = new Actor($this->account('uop_org_manager'));
        return [
            'staff' => $this->responsible('staff'),
            'viewer' => $this->responsible('viewer'),
            'WordPress role org manager without a responsibility' => $role_only,
            'org manager of another organization' => $this->responsible('org_manager', 0, $this->other),
            'editor of the website' => new Actor($this->account('editor')),
            'account without a role' => new Actor($this->account()),
            'nobody' => new Actor(0),
        ];
    }

    public function test_the_services_and_the_post_type_are_there(): void {
        self::assertInstanceOf(EventService::class, $this->events);
        self::assertInstanceOf(EventReadService::class, $this->reading);
        $type = get_post_type_object(EventPostType::TYPE);
        self::assertNotNull($type);
        // No name a role holds for posts or pages reaches an event.
        foreach ((array) $type->cap as $name => $required) {
            if (in_array($name, ['read', 'edit_post', 'read_post', 'delete_post'], true)) continue;
            self::assertStringEndsWith('_uop_events', $required, $name);
        }
        self::assertSame('create_uop_events', $type->cap->create_posts);
        foreach (wp_roles()->role_objects as $role) {
            foreach (array_keys($role->capabilities) as $held) self::assertStringEndsNotWith('_uop_events', (string) $held, $role->name);
        }
        self::assertSame('2', get_option('uop_rewrite_version'));
    }

    /** F3-01: who manages events for the whole organization sets up an event, administrator of the website or not. */
    public function test_who_sets_up_an_event(): void {
        $may = ['administrator' => $this->admin, 'org manager' => $this->responsible('org_manager'), 'event manager' => $this->responsible('event_manager')];
        foreach ($may as $who => $actor) {
            $post = $this->post();
            $public = $this->events->configure($actor, $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate());
            $row = $this->kernel->get(EventRepository::class)->find($this->scope, $post);
            self::assertNotNull($row, $who);
            self::assertSame([$public->to_string(), 'active', 'Europe/Berlin', 1, null, null, null],
                [PublicId::from_binary((string) $row['public_id'])->to_string(), $row['status'], $row['timezone'], (int) $row['version'], $row['registration_open_at'], $row['registration_close_at'], $row['default_form_id']], $who);
            self::assertSame($row, $this->kernel->get(EventRepository::class)->by_public($this->scope, $public));
            $last = $this->audit('event.configured');
            self::assertSame(['actor' => $actor->user_id, 'object' => $post, 'data' => []], end($last), $who);
        }
        self::assertSame(['event.configured', 'event.configured', 'event.configured'], $this->stored());

        $existing = $this->event();
        $single = $this->responsible('event_manager', $existing);
        $page = $this->post('draft', 'page');
        foreach ($this->without_the_right() + ['event manager of one other event' => $single] as $who => $actor) {
            // The same answer whatever the request names: a new post, a post that is set up, a page, no post, an unknown time zone.
            foreach ([[$this->post(), 'Europe/Berlin'], [$existing, 'Europe/Berlin'], [$page, 'Europe/Berlin'], [999999, 'Europe/Berlin'], [0, 'Europe/Berlin'], [$this->post(), 'Nowhere/Else']] as [$post, $zone]) {
                $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->events->configure($actor, $this->scope, $post, $zone, self::NOW, CorrelationId::generate()));
            }
        }

        // Who may is told what is wrong.
        $manager = $may['org manager'];
        $this->refused(ConflictException::class, 'The event is set up already.', fn() => $this->events->configure($manager, $this->scope, $existing, 'Europe/Berlin', self::NOW, CorrelationId::generate()));
        foreach ([$page, 999999, 0, -1] as $no_event) {
            $this->refused(RuntimeException::class, 'Event post unavailable.', fn() => $this->events->configure($manager, $this->scope, $no_event, 'Europe/Berlin', self::NOW, CorrelationId::generate()));
        }
        $trashed = $this->post();
        wp_trash_post($trashed);
        $this->refused(RuntimeException::class, 'Event post unavailable.', fn() => $this->events->configure($manager, $this->scope, $trashed, 'Europe/Berlin', self::NOW, CorrelationId::generate()));
        $fresh = $this->post();
        foreach (['', 'Nowhere/Else', '+02:00', 'CEST', 'europe/berlin', 'Europe/Kiev'] as $zone) {
            if (in_array($zone, \DateTimeZone::listIdentifiers(), true)) continue;
            $this->refused(InvalidArgumentException::class, 'Unknown time zone.', fn() => $this->events->configure($manager, $this->scope, $fresh, $zone, self::NOW, CorrelationId::generate()));
        }
    }

    /** One post is the event of one organization. The second organization neither takes it over nor reaches it. */
    public function test_an_event_belongs_to_one_organization(): void {
        $post = $this->event();
        $there = $this->responsible('org_manager', 0, $this->other);
        $this->refused(ConflictException::class, 'The event is set up already.', fn() => $this->events->configure($there, $this->other, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate()));
        self::assertNull($this->kernel->get(EventRepository::class)->find($this->other, $post));
        self::assertNull($this->reading->settings($there, $this->other, $post));
        self::assertNull($this->reading->occurrences($there, $this->other, $post));
        $date = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate());
        foreach ([
            fn() => $this->events->save_settings($there, $this->other, $post, 1, self::settings(), self::NOW, CorrelationId::generate()),
            fn() => $this->events->add_occurrence($there, $this->other, $post, self::window(), self::NOW, CorrelationId::generate()),
            fn() => $this->events->reschedule_occurrence($there, $this->other, $post, $date, self::window('2030-07-21'), self::NOW, CorrelationId::generate()),
            fn() => $this->events->remove_occurrence($there, $this->other, $post, $date, CorrelationId::generate()),
        ] as $attempt) {
            $this->refused(RuntimeException::class, 'Event unavailable.', $attempt);
        }
        // Named with the right organization, the manager of the other one is refused like anybody.
        $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->events->add_occurrence($there, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate()));
        $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->reading->settings($there, $this->scope, $post));
        // A date of an event of the other organization is no date of this event.
        $theirs = $this->event($this->other);
        $their_date = $this->events->add_occurrence($there, $this->other, $theirs, self::window(), self::NOW, CorrelationId::generate());
        $this->refused(RuntimeException::class, 'Date unavailable.', fn() => $this->events->reschedule_occurrence($this->admin, $this->scope, $post, $their_date, self::window('2030-07-21'), self::NOW, CorrelationId::generate()));
        $this->refused(RuntimeException::class, 'Date unavailable.', fn() => $this->events->remove_occurrence($this->admin, $this->scope, $post, $their_date, CorrelationId::generate()));
        self::assertSame(1, $this->kernel->get(OccurrenceRepository::class)->count($this->other, $theirs));
    }

    /** F3-02: registration window, form and time zone of an event can be set, and by whom. */
    public function test_the_settings_of_an_event(): void {
        $post = $this->event();
        $form = $this->form('summer_camp');
        $manager = $this->responsible('org_manager');
        $this->events->save_settings($manager, $this->scope, $post, 1, self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-07-01T23:59:59+02:00', $form), self::NOW, CorrelationId::generate());
        $read = $this->reading->settings($manager, $this->scope, $post);
        self::assertNotNull($read);
        self::assertSame([
            'status' => 'active', 'timezone' => 'Europe/Berlin', 'version' => 2,
            'registration_open_at' => '2030-05-01 06:00:00', 'registration_open_local' => '2030-05-01T08:00:00+02:00',
            'registration_close_at' => '2030-07-01 21:59:59', 'registration_close_local' => '2030-07-01T23:59:59+02:00',
            'form' => ['public_id' => $form->to_string(), 'title' => 'Synthetic summer_camp', 'archived' => false],
        ], array_diff_key($read, ['public_id' => 0]));
        self::assertSame([['actor' => $manager->user_id, 'object' => $post, 'data' => ['version' => 2]]], $this->audit('event.settings_saved'));
        self::assertSame(['event.configured', 'event.settings_saved'], $this->stored());

        // Second review P-10: a time is given as the clocks at the place of the event show it, like the time of a date.
        $this->refused(InvalidArgumentException::class, 'This local time does not exist in the time zone.',
            fn() => $this->events->save_settings($manager, $this->scope, $post, 2, self::settings('Europe/Berlin', '2030-05-01T06:00:00+00:00', null, $form), self::NOW, CorrelationId::generate()));
        $this->events->save_settings($manager, $this->scope, $post, 2, self::settings('Europe/Berlin', '2030-05-01T09:00:00+02:00', null, $form), self::NOW, CorrelationId::generate());
        $read = $this->reading->settings($manager, $this->scope, $post);
        self::assertSame(['2030-05-01 07:00:00', '2030-05-01T09:00:00+02:00', null, null, 3], [$read['registration_open_at'], $read['registration_open_local'], $read['registration_close_at'], $read['registration_close_local'], $read['version']]);

        // The version the author last saw has to be the current one.
        foreach ([2, 1, 0, -1, 4] as $stale) {
            $this->refused(ConflictException::class, 'Stale event settings version.', fn() => $this->events->save_settings($manager, $this->scope, $post, $stale, self::settings(), self::NOW, CorrelationId::generate()));
        }
        // Who worked from an old state learns that before anything is said about the content (second review of 0.3-C, Q-05).
        $this->refused(ConflictException::class, 'Stale event settings version.', fn() => $this->events->save_settings($manager, $this->scope, $post, 2, self::settings('Europe/Berlin', null, null, PublicId::generate()), self::NOW, CorrelationId::generate()));
        // Giving the settings as they are saves nothing: no new version and no entry that says so (Q-06).
        $as_it_is = $this->state();
        self::assertFalse($this->events->save_settings($manager, $this->scope, $post, 3, self::settings('Europe/Berlin', '2030-05-01T09:00:00+02:00', null, $form), self::NOW, CorrelationId::generate()));
        self::assertSame($as_it_is, $this->state());
        self::assertSame(3, $this->reading->settings($manager, $this->scope, $post)['version']);
        $invalid = [
            'close before open' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-05-01T07:59:59+02:00'), 'The registration has to close after it opens.'],
            'close at the moment it opens' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-05-01T08:00:00+02:00'), 'The registration has to close after it opens.'],
            'a time without offset' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00'), 'A local time with its offset is required.'],
            'a time in words' => [self::settings('Europe/Berlin', 'tomorrow'), 'A local time with its offset is required.'],
            'a 31 February' => [self::settings('Europe/Berlin', '2030-02-31T08:00:00+01:00'), 'This local time does not exist in the time zone.'],
            // Second review P-10: the registration period is checked against the time zone like a date.
            'the same moment written with the offset of another place' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-06-01T06:00:00+00:00'), 'This local time does not exist in the time zone.'],
            'the offset of Nepal' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+05:45'), 'This local time does not exist in the time zone.'],
            'the offset of winter in summer' => [self::settings('Europe/Berlin', '2030-07-01T08:00:00+01:00'), 'This local time does not exist in the time zone.'],
            'the hour the clocks skip' => [self::settings('Europe/Berlin', '2030-03-31T02:30:00+01:00'), 'This local time does not exist in the time zone.'],
            'a year without its century' => [self::settings('UTC', '0030-05-01T08:00:00+00:00'), 'The date is outside the years 2000 to 2199.'],
            'a number for a time' => [['registration_open_at' => 1893456000] + self::settings(), 'A local time with its offset is required.'],
            'a setting too many' => [self::settings() + ['visibility' => 'public'], 'Invalid event settings.'],
            'the status as a setting' => [self::settings() + ['status' => 'cancelled'], 'Invalid event settings.'],
            'a setting missing' => [array_diff_key(self::settings(), ['form' => 0]), 'Invalid event settings.'],
            'no time zone' => [['timezone' => null] + self::settings(), 'Invalid event settings.'],
            'a number for the form' => [['form' => 17] + self::settings(), 'Invalid event settings.'],
            'no public id for the form' => [['form' => 'summer_camp'] + self::settings(), 'Invalid UUID.'],
        ];
        foreach ($invalid as $what => [$settings, $message]) {
            $before = $this->state();
            try { $this->events->save_settings($manager, $this->scope, $post, 3, $settings, self::NOW, CorrelationId::generate()); self::fail('Accepted: ' . $what); }
            catch (InvalidArgumentException $error) { if ('Invalid UUID.' !== $message) self::assertSame($message, $error->getMessage(), $what); }
            self::assertSame($before, $this->state(), $what);
        }

        // The form has to be a form for events of this organization that is not archived.
        $elsewhere = $this->form('summer_camp', $this->other);
        $for_members = $this->form('membership', null, 'organization');
        $archived = $this->form('old_camp');
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, $archived->to_binary()]);
        foreach ([$elsewhere, $for_members, $archived, PublicId::generate()] as $unusable) {
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $this->events->save_settings($manager, $this->scope, $post, 3, self::settings('Europe/Berlin', null, null, $unusable), self::NOW, CorrelationId::generate()));
        }
        // Taking the form away again.
        $this->events->save_settings($manager, $this->scope, $post, 3, self::settings(), self::NOW, CorrelationId::generate());
        self::assertNull($this->reading->settings($manager, $this->scope, $post)['form']);

        // Who is not allowed gets the same answer for an event, a post without settings and no post at all.
        $plain = $this->post();
        foreach ($this->without_the_right() as $who => $actor) {
            foreach ([$post, $plain, 999999, 0] as $target) {
                $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->events->save_settings($actor, $this->scope, $target, 4, self::settings(), self::NOW, CorrelationId::generate()));
                $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->reading->settings($actor, $this->scope, $target));
                $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->reading->occurrences($actor, $this->scope, $target));
            }
        }
        foreach ([$plain, 999999, 0] as $target) {
            $this->refused(RuntimeException::class, 'Event unavailable.', fn() => $this->events->save_settings($manager, $this->scope, $target, 1, self::settings(), self::NOW, CorrelationId::generate()));
            self::assertNull($this->reading->settings($manager, $this->scope, $target));
            self::assertNull($this->reading->occurrences($manager, $this->scope, $target));
        }
    }

    /** ADR 315 no. 7 and no. 14: who is responsible for one event runs it, and does not choose among the forms of the organization. */
    public function test_the_manager_of_one_event(): void {
        $mine = $this->event();
        $not_mine = $this->event();
        $form = $this->form('summer_camp');
        $another = $this->form('winter_camp');
        $this->events->save_settings($this->admin, $this->scope, $mine, 1, self::settings('Europe/Berlin', null, null, $form), self::NOW, CorrelationId::generate());
        $single = $this->responsible('event_manager', $mine);

        // The own event: window and dates.
        $this->events->save_settings($single, $this->scope, $mine, 2, self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', null, $form), self::NOW, CorrelationId::generate());
        $date = $this->events->add_occurrence($single, $this->scope, $mine, self::window(), self::NOW, CorrelationId::generate());
        self::assertTrue($this->events->reschedule_occurrence($single, $this->scope, $mine, $date, self::window('2030-07-21'), self::NOW, CorrelationId::generate()));
        self::assertSame($form->to_string(), $this->reading->settings($single, $this->scope, $mine)['form']['public_id']);
        self::assertCount(1, $this->reading->occurrences($single, $this->scope, $mine)['items']);
        // Not another form, no form, or a form that does not exist: always the same refusal.
        foreach ([$another, null, PublicId::generate()] as $choice) {
            $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->events->save_settings($single, $this->scope, $mine, 3, self::settings('Europe/Berlin', null, null, $choice), self::NOW, CorrelationId::generate()));
        }
        // Another event, a post without settings, no post, a new event.
        $their_date = $this->events->add_occurrence($this->admin, $this->scope, $not_mine, self::window(), self::NOW, CorrelationId::generate());
        foreach ([$not_mine, $this->post(), 999999] as $target) {
            foreach ([
                fn() => $this->events->save_settings($single, $this->scope, $target, 1, self::settings(), self::NOW, CorrelationId::generate()),
                fn() => $this->events->add_occurrence($single, $this->scope, $target, self::window(), self::NOW, CorrelationId::generate()),
                fn() => $this->events->reschedule_occurrence($single, $this->scope, $target, $their_date, self::window('2030-07-22'), self::NOW, CorrelationId::generate()),
                fn() => $this->events->remove_occurrence($single, $this->scope, $target, $their_date, CorrelationId::generate()),
                fn() => $this->reading->settings($single, $this->scope, $target),
                fn() => $this->reading->occurrences($single, $this->scope, $target),
            ] as $attempt) {
                $this->refused(AccessDeniedException::class, self::DENIED, $attempt);
            }
        }
        // A date of another event is not reached through the own event.
        $this->refused(RuntimeException::class, 'Date unavailable.', fn() => $this->events->remove_occurrence($single, $this->scope, $mine, $their_date, CorrelationId::generate()));
        $this->events->remove_occurrence($single, $this->scope, $mine, $date, CorrelationId::generate());
        self::assertSame([], $this->reading->occurrences($single, $this->scope, $mine)['items']);
    }

    /** M3-05: dates are entered one by one, in the time zone of the event. */
    public function test_the_dates_of_an_event(): void {
        $post = $this->event();
        $manager = $this->responsible('event_manager');
        $later = $this->events->add_occurrence($manager, $this->scope, $post, self::window('2030-10-27', 'Europe/Berlin', '+01:00'), self::NOW, CorrelationId::generate());
        $first = $this->events->add_occurrence($manager, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate());
        $list = $this->reading->occurrences($manager, $this->scope, $post);
        self::assertNull($list['next_cursor']);
        self::assertSame([
            ['public_id' => $first->to_string(), 'start_at' => '2030-07-20 17:00:00', 'end_at' => '2030-07-20 19:00:00', 'start_local' => '2030-07-20T19:00:00+02:00', 'end_local' => '2030-07-20T21:00:00+02:00', 'timezone' => 'Europe/Berlin', 'status' => 'scheduled'],
            ['public_id' => $later->to_string(), 'start_at' => '2030-10-27 18:00:00', 'end_at' => '2030-10-27 20:00:00', 'start_local' => '2030-10-27T19:00:00+01:00', 'end_local' => '2030-10-27T21:00:00+01:00', 'timezone' => 'Europe/Berlin', 'status' => 'scheduled'],
        ], $list['items']);

        // Moving: the same times change nothing and tell nobody.
        $before = $this->state();
        self::assertFalse($this->events->reschedule_occurrence($manager, $this->scope, $post, $first, self::window(), self::NOW, CorrelationId::generate()));
        self::assertSame($before, $this->state());
        self::assertTrue($this->events->reschedule_occurrence($manager, $this->scope, $post, $first, self::window('2030-11-30', 'Europe/Berlin', '+01:00'), self::NOW, CorrelationId::generate()));
        self::assertSame([$later->to_string(), $first->to_string()], array_column($this->reading->occurrences($manager, $this->scope, $post)['items'], 'public_id'));
        self::assertSame(['event.configured', 'event.occurrence_created', 'event.occurrence_created', 'event.occurrence_rescheduled'], $this->stored());

        // Another time zone than the one of the event.
        $this->refused(InvalidArgumentException::class, 'The date is not in the time zone of the event.', fn() => $this->events->add_occurrence($manager, $this->scope, $post, self::window('2030-07-20', 'UTC', '+00:00'), self::NOW, CorrelationId::generate()));
        $this->refused(InvalidArgumentException::class, 'The date is not in the time zone of the event.', fn() => $this->events->reschedule_occurrence($manager, $this->scope, $post, $first, self::window('2030-07-20', 'UTC', '+00:00'), self::NOW, CorrelationId::generate()));
        // The time zone of an event with dates stays.
        $this->refused(ConflictException::class, 'The time zone cannot change while the event has dates.', fn() => $this->events->save_settings($manager, $this->scope, $post, 1, self::settings('Europe/Vienna'), self::NOW, CorrelationId::generate()));
        // A date of another event, an unknown date.
        $elsewhere = $this->event();
        foreach ([[$elsewhere, $first], [$post, PublicId::generate()]] as [$event, $date]) {
            $this->refused(RuntimeException::class, 'Date unavailable.', fn() => $this->events->reschedule_occurrence($manager, $this->scope, $event, $date, self::window('2030-12-01', 'Europe/Berlin', '+01:00'), self::NOW, CorrelationId::generate()));
            $this->refused(RuntimeException::class, 'Date unavailable.', fn() => $this->events->remove_occurrence($manager, $this->scope, $event, $date, CorrelationId::generate()));
        }

        // A date somebody registered for stays; the other one goes.
        $first_id = (int) $this->kernel->get(OccurrenceRepository::class)->find($this->scope, $first)['id'];
        $this->registration($post, null, $first_id, 'cancelled');
        $this->refused(ConflictException::class, 'A registration names this date.', fn() => $this->events->remove_occurrence($manager, $this->scope, $post, $first, CorrelationId::generate()));
        $this->events->remove_occurrence($manager, $this->scope, $post, $later, CorrelationId::generate());
        self::assertSame([$first->to_string()], array_column($this->reading->occurrences($manager, $this->scope, $post)['items'], 'public_id'));
        $stored = $this->stored();
        self::assertSame('event.occurrence_removed', end($stored));

        // Without dates the time zone may change, to a current name only.
        $empty = $this->event();
        $this->events->save_settings($manager, $this->scope, $empty, 1, self::settings('Europe/Vienna'), self::NOW, CorrelationId::generate());
        self::assertSame('Europe/Vienna', $this->reading->settings($manager, $this->scope, $empty)['timezone']);
        foreach (['Nowhere/Else', '+02:00', ''] as $zone) {
            $this->refused(InvalidArgumentException::class, 'Unknown time zone.', fn() => $this->events->save_settings($manager, $this->scope, $empty, 2, self::settings($zone), self::NOW, CorrelationId::generate()));
        }
    }

    public function test_the_dates_of_an_event_come_in_pages_and_end_at_a_limit(): void {
        $post = $this->event(null, 'UTC');
        $other = $this->event(null, 'UTC');
        $public = [];
        for ($i = 0; $i < 250; $i++) {
            $id = PublicId::generate();
            // Every third date starts at the same moment as the one before: the order still has to be complete and stable.
            $start = sprintf('2031-01-%02d %02d:00:00', 1 + intdiv($i, 24) , (0 === $i % 3 ? $i : $i - 1) % 24);
            $this->db->execute('INSERT INTO %i (public_id, organization_id, event_post_id, start_at, end_at, timezone, status, created_at, updated_at) VALUES (%b, %d, %d, %s, %s, %s, %s, %s, %s)',
                [$this->prefix . 'event_occurrences', $id->to_binary(), $this->scope->id, $post, $start, '2031-03-01 00:00:00', 'UTC', 'scheduled', self::NOW, self::NOW]);
            $public[$id->to_string()] = $start;
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->reading->occurrences($this->admin, $this->scope, $post, $cursor);
            ++$pages;
            foreach ($page['items'] as $item) $seen[$item['public_id']] = $item['start_at'];
            $cursor = null === $page['next_cursor'] ? null : PublicId::from_string($page['next_cursor']);
        } while (null !== $cursor && $pages < 10);
        self::assertSame(3, $pages);
        self::assertCount(250, $seen);
        $sorted = $seen;
        asort($sorted, SORT_STRING);
        self::assertSame(array_values($sorted), array_values($seen), 'Dates are not in the order of their start.');
        ksort($public);
        ksort($seen);
        self::assertSame($public, $seen);
        // Continuing after a date of another event or an unknown date.
        $foreign = $this->events->add_occurrence($this->admin, $this->scope, $other, new OccurrenceWindow('2031-01-01T10:00:00+00:00', '2031-01-01T11:00:00+00:00', 'UTC'), self::NOW, CorrelationId::generate());
        foreach ([$foreign, PublicId::generate()] as $position) {
            $this->refused(InvalidArgumentException::class, 'Invalid position in the list of dates.', fn() => $this->reading->occurrences($this->admin, $this->scope, $post, $position));
        }
        // The limit.
        for ($i = 250; $i < OccurrenceRepository::MAX_PER_EVENT; $i++) {
            $this->db->execute('INSERT INTO %i (public_id, organization_id, event_post_id, start_at, end_at, timezone, status, created_at, updated_at) VALUES (%b, %d, %d, %s, %s, %s, %s, %s, %s)',
                [$this->prefix . 'event_occurrences', PublicId::generate()->to_binary(), $this->scope->id, $post, '2031-02-01 00:00:00', '2031-03-01 00:00:00', 'UTC', 'scheduled', self::NOW, self::NOW]);
        }
        $this->refused(ConflictException::class, 'The event has as many dates as it may have.', fn() => $this->events->add_occurrence($this->admin, $this->scope, $post, new OccurrenceWindow('2031-01-01T10:00:00+00:00', '2031-01-01T11:00:00+00:00', 'UTC'), self::NOW, CorrelationId::generate()));
    }

    /**
     * F3-01 and Z4-01: WordPress itself asks the plugin who may edit, publish, read and delete the post of an
     * event. A role for posts and pages gives nothing; a manager who is no administrator of the website works.
     */
    public function test_wordpress_asks_the_plugin_about_event_posts(): void {
        $mine = $this->event(null, 'Europe/Berlin', 'private');
        $second = $this->event(null, 'Europe/Berlin', 'private');
        $theirs = $this->event($this->other, 'Europe/Berlin', 'private');
        $plain = $this->post('private');
        $page = $this->post('private', 'page');
        $about_one = ['edit_post', 'delete_post', 'read_post', 'publish_post'];
        $accounts = [
            'administrator' => [$this->admin, [$mine, $second, $theirs, $plain], true],
            'org manager' => [$this->responsible('org_manager'), [$mine, $second, $plain], true],
            'event manager' => [$this->responsible('event_manager'), [$mine, $second, $plain], true],
            'event manager of one event' => [$this->responsible('event_manager', $mine), [$mine], false],
            'org manager of the other organization' => [$this->responsible('org_manager', 0, $this->other), [$theirs], false],
        ] + array_map(static fn(Actor $actor): array => [$actor, [], false], $this->without_the_right());
        // The manager of the other organization from that list is the one in the list above.
        unset($accounts['nobody'], $accounts['org manager of another organization']);
        foreach ($accounts as $who => [$actor, $reachable, $creates]) {
            foreach ([$mine, $second, $theirs, $plain] as $post) {
                foreach ($about_one as $question) {
                    self::assertSame(in_array($post, $reachable, true), user_can($actor->user_id, $question, $post), $who . ' ' . $question . ' ' . $post);
                }
            }
            self::assertSame($creates, user_can($actor->user_id, 'create_uop_events'), $who . ' creates');
            // The general questions follow the WordPress right alone; each event is decided when it is asked about.
            $holds = user_can($actor->user_id, 'uop_manage_events');
            foreach (['edit_uop_events', 'edit_others_uop_events', 'publish_uop_events', 'read_private_uop_events', 'delete_uop_events'] as $general) {
                self::assertSame($holds, user_can($actor->user_id, $general), $who . ' ' . $general);
            }
        }
        // The editor of the website keeps the rights for pages and gets none for events.
        $editor = $accounts['editor of the website'][0];
        self::assertTrue(user_can($editor->user_id, 'edit_post', $page));
        self::assertTrue(user_can($editor->user_id, 'delete_post', $page));
        self::assertFalse(user_can($editor->user_id, 'edit_uop_events'));
        // A manager of events gets no right for pages from it.
        $manager = $accounts['org manager'][0];
        self::assertFalse(user_can($manager->user_id, 'edit_post', $page));
        self::assertFalse(user_can($manager->user_id, 'edit_posts'));
        // A revision of an event is decided like the event.
        wp_update_post(['ID' => $mine, 'post_content' => 'Synthetic text, changed.']);
        $revisions = wp_get_post_revisions($mine);
        self::assertNotEmpty($revisions);
        $revision = (int) array_key_first($revisions);
        self::assertTrue(user_can($accounts['event manager of one event'][0]->user_id, 'edit_post', $revision));
        self::assertFalse(user_can($editor->user_id, 'edit_post', $revision));
        self::assertFalse(user_can($accounts['org manager of the other organization'][0]->user_id, 'edit_post', $revision));
        // Nobody: not logged in.
        foreach ($about_one as $question) self::assertFalse(user_can(0, $question, $mine));
        // Taken away, the responsibility gives nothing from the next question on.
        $single = $accounts['event manager of one event'][0];
        $this->db->execute('UPDATE %i SET status = %s WHERE organization_id = %d AND user_id = %d', [$this->prefix . 'actor_assignments', 'revoked', $this->scope->id, $single->user_id]);
        self::assertFalse(user_can($single->user_id, 'edit_post', $mine));
    }

    /** Z4-01: an event somebody registered for is neither moved to the trash nor deleted, by whomever. */
    public function test_an_event_with_a_registration_stays(): void {
        $kept = $this->event();
        $free = $this->event();
        $this->events->add_occurrence($this->admin, $this->scope, $free, self::window(), self::NOW, CorrelationId::generate());
        $this->registration($kept, null, 0, 'cancelled');
        $manager = $this->responsible('org_manager');
        self::assertTrue(user_can($manager->user_id, 'edit_post', $kept));
        self::assertFalse(user_can($manager->user_id, 'delete_post', $kept));
        self::assertFalse(user_can($this->admin->user_id, 'delete_post', $kept));
        self::assertTrue(user_can($manager->user_id, 'delete_post', $free));
        // Also where nobody asks for a right first.
        $before = $this->state();
        self::assertFalse(wp_trash_post($kept));
        self::assertFalse(wp_delete_post($kept, true));
        self::assertSame($before, $this->state());
        self::assertSame('draft', get_post_status($kept));

        // An event nobody registered for goes, and what was stored for it with it.
        wp_set_current_user($manager->user_id);
        self::assertNotFalse(wp_trash_post($free));
        self::assertNotNull($this->kernel->get(EventRepository::class)->find($this->scope, $free), 'The trash is no deletion.');
        self::assertNotEmpty(wp_delete_post($free, true));
        self::assertNull(get_post($free));
        self::assertNull($this->kernel->get(EventRepository::class)->find($this->scope, $free));
        self::assertSame(0, $this->kernel->get(OccurrenceRepository::class)->count($this->scope, $free));
        self::assertSame([['actor' => $manager->user_id, 'object' => $free, 'data' => []]], $this->audit('event.removed'));
        // The other event and a page are untouched by all this.
        self::assertNotNull($this->kernel->get(EventRepository::class)->find($this->scope, $kept));
        $page = $this->post('draft', 'page');
        self::assertNotEmpty(wp_delete_post($page, true));
        // A post that was never set up is deleted like any post.
        wp_set_current_user(0);
        $plain = $this->post();
        self::assertNotEmpty(wp_delete_post($plain, true));
    }

    /** A post saved in the editor becomes an event of the organization of the website, when the account may set up events. */
    public function test_a_saved_post_becomes_an_event(): void {
        $repository = $this->kernel->get(EventRepository::class);
        update_option('timezone_string', 'Europe/Vienna');
        $manager = $this->responsible('org_manager');
        wp_set_current_user($manager->user_id);
        $post = $this->post();
        $row = $repository->find($this->scope, $post);
        self::assertNotNull($row);
        self::assertSame(['active', 'Europe/Vienna', 1], [$row['status'], $row['timezone'], (int) $row['version']]);
        self::assertSame([['actor' => $manager->user_id, 'object' => $post, 'data' => []]], $this->audit('event.configured'));
        // Saving again sets nothing up twice.
        wp_update_post(['ID' => $post, 'post_title' => 'Synthetic, renamed']);
        self::assertCount(1, $this->audit('event.configured'));
        // A website whose time is an offset has no name for its time zone.
        update_option('timezone_string', '');
        update_option('gmt_offset', 2);
        self::assertSame('UTC', $repository->find($this->scope, $this->post())['timezone']);
        update_option('gmt_offset', 0);
        // What WordPress creates before anything is entered is no event yet.
        self::assertNull($repository->find($this->scope, $this->post('auto-draft')));
        // A page is no event.
        wp_set_current_user($this->admin->user_id);
        self::assertNull($repository->find($this->scope, $this->post('draft', 'page')));
        // Who may not set up events sets none up by saving a post, whatever let the post through.
        foreach ($this->without_the_right() as $who => $actor) {
            wp_set_current_user($actor->user_id);
            $before = [$this->audit('event.configured'), $this->stored()];
            self::assertNull($repository->find($this->scope, $this->post()), $who);
            self::assertSame($before, [$this->audit('event.configured'), $this->stored()], $who);
        }
    }

    /** F3-11: an event is public when its post is published. Nothing else says so, and WordPress enforces it. */
    public function test_public_is_the_status_of_the_post(): void {
        $public = $this->event(null, 'Europe/Berlin', 'publish');
        $private = $this->event(null, 'Europe/Berlin', 'private');
        $draft = $this->event();
        $titles = static fn(): array => array_map('intval', wp_list_pluck((new \WP_Query(['post_type' => EventPostType::TYPE, 'posts_per_page' => 50, 'orderby' => 'ID', 'order' => 'ASC']))->posts, 'ID'));
        // Not logged in.
        self::assertSame([$public], $titles());
        $server = rest_get_server();
        $list = $server->dispatch(new \WP_REST_Request('GET', '/wp/v2/' . EventPostType::TYPE));
        self::assertSame(200, $list->get_status());
        self::assertSame([$public], array_column($list->get_data(), 'id'));
        self::assertSame(200, $server->dispatch(new \WP_REST_Request('GET', '/wp/v2/' . EventPostType::TYPE . '/' . $public))->get_status());
        foreach ([$private, $draft] as $hidden) {
            self::assertContains($server->dispatch(new \WP_REST_Request('GET', '/wp/v2/' . EventPostType::TYPE . '/' . $hidden))->get_status(), [401, 403]);
        }
        $create = new \WP_REST_Request('POST', '/wp/v2/' . EventPostType::TYPE);
        $create->set_body_params(['title' => 'Synthetic', 'status' => 'publish']);
        self::assertContains($server->dispatch($create)->get_status(), [401, 403]);
        // The editor of the website: reads what everybody reads, changes nothing.
        wp_set_current_user($this->account('editor'));
        self::assertSame([$public], $titles());
        $change = new \WP_REST_Request('POST', '/wp/v2/' . EventPostType::TYPE . '/' . $public);
        $change->set_body_params(['status' => 'private']);
        self::assertSame(403, $server->dispatch($change)->get_status());
        self::assertSame(403, $server->dispatch(new \WP_REST_Request('DELETE', '/wp/v2/' . EventPostType::TYPE . '/' . $public))->get_status());
        self::assertSame(403, $server->dispatch($create)->get_status());
        self::assertSame('publish', get_post_status($public));
        // The manager of this one event makes it private; the status of the post is all there is to change.
        $single = $this->responsible('event_manager', $public);
        wp_set_current_user($single->user_id);
        self::assertSame(200, $server->dispatch($change)->get_status());
        self::assertSame('private', get_post_status($public));
        self::assertSame(403, $server->dispatch($create)->get_status());
        wp_set_current_user(0);
        self::assertSame([], $titles());
        // The plugin keeps no second answer: the column of its table is written once and never read.
        $reads = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) preg_replace('~^\s*(?://|\*|/\*).*$~m', '', (string) file_get_contents($file->getPathname()));
            if ('php' === $file->getExtension() && str_contains($code, 'event_settings') && preg_match('/\bvisibility\b/', $code)) $reads[] = $file->getFilename();
        }
        self::assertSame(['EventRepository.php'], $reads);
        self::assertSame(1, substr_count((string) file_get_contents(dirname(__DIR__, 2) . '/src/Infrastructure/Database/EventRepository.php'), 'visibility,'));
    }

    /** ADR 315 no. 8: an archived organization gets no new events and changes none. */
    public function test_an_archived_organization_keeps_its_events_as_they_are(): void {
        $manager = $this->responsible('org_manager', 0, $this->other);
        $post = $this->event($this->other);
        $date = $this->events->add_occurrence($manager, $this->other, $post, self::window(), self::NOW, CorrelationId::generate());
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $this->other->id]);
        $new = $this->post();
        foreach ([$manager, $this->admin] as $actor) {
            foreach ([
                fn() => $this->events->configure($actor, $this->other, $new, 'Europe/Berlin', self::NOW, CorrelationId::generate()),
                fn() => $this->events->save_settings($actor, $this->other, $post, 1, self::settings(), self::NOW, CorrelationId::generate()),
                fn() => $this->events->add_occurrence($actor, $this->other, $post, self::window(), self::NOW, CorrelationId::generate()),
                fn() => $this->events->reschedule_occurrence($actor, $this->other, $post, $date, self::window('2030-07-21'), self::NOW, CorrelationId::generate()),
                fn() => $this->events->remove_occurrence($actor, $this->other, $post, $date, CorrelationId::generate()),
            ] as $attempt) {
                $this->refused(AccessDeniedException::class, self::DENIED, $attempt);
            }
            self::assertFalse(user_can($actor->user_id, 'edit_post', $post));
            self::assertFalse(user_can($actor->user_id, 'delete_post', $post));
        }
    }

    /** The page as an account sees it. */
    private function page(int $account, array $query): string {
        wp_set_current_user($account);
        $_GET = array_map('strval', $query);
        // A notice counts only with its seal; the helper gives it the one the page itself would have written.
        if (isset($_GET['uop_notice']) && !isset($_GET['uop_told'])) $_GET['uop_told'] = StepNotice::seal(EventScreen::PAGE, sanitize_key($_GET['uop_notice']), $_GET);
        ob_start();
        try { $this->kernel->get(EventScreen::class)->render(); } finally { $html = (string) ob_get_clean(); $_GET = []; wp_set_current_user(0); }
        return $html;
    }

    /** From here on a redirect and a refused signature end a request with a message instead of ending the test run. */
    private function trap(): void {
        add_filter('wp_die_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        add_filter('wp_redirect', static function ($location): void { throw new RuntimeException('to ' . $location); }, PHP_INT_MAX);
    }

    /**
     * Send a form the way a browser does, with the slashes WordPress adds, to a page of its own request.
     * @return string Where the answer leads ("to …"), "died", or the page printed in the same request.
     */
    private function send(int $account, array $fields, ?string $nonce = null, array $query = [], string $method = 'POST'): string {
        $screen = new EventScreen($this->kernel->get(EventDirectory::class), $this->events, $this->reading, $this->kernel->get(FormReadService::class), $this->kernel->get(EventPostType::class), $this->kernel->get(Clock::class));
        wp_set_current_user($account);
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = array_map('strval', $query);
        $_POST = wp_slash($fields + ['_wpnonce' => $nonce ?? wp_create_nonce(EventScreen::ACTION . '_' . (string) ($fields['event'] ?? '0'))]);
        $_REQUEST = $_POST;
        $level = ob_get_level();
        try {
            $screen->receive();
            ob_start();
            $screen->render();
            return (string) ob_get_clean();
        } catch (RuntimeException $stopped) {
            while (ob_get_level() > $level) ob_end_clean();
            return $stopped->getMessage();
        } finally {
            $_POST = [];
            $_REQUEST = [];
            $_GET = [];
            unset($_SERVER['REQUEST_METHOD']);
            wp_set_current_user(0);
        }
    }

    /** @return array<string, string> Fields of a form of the page. */
    private static function fields(int $post, string $step, array $more = []): array {
        return ['event' => (string) $post, 'step' => $step] + array_map('strval', $more);
    }

    /**
     * Rule 6.1 no. 4, the way through the administration: on the page "Registration and dates" an event is set up,
     * gets its registration period, its form and its dates. Times are entered as the clock of the event shows them.
     */
    public function test_the_page_sets_the_registration_period_the_form_and_the_dates(): void {
        $screen = $this->kernel->get(EventScreen::class);
        $admin = $this->admin->user_id;
        $manager = $this->responsible('org_manager')->user_id;
        $form = $this->form('signup');
        // A post without settings: nothing but setting it up is possible. The time zone is the one of the website.
        update_option('timezone_string', 'Europe/Vienna');
        $post = $this->post();
        self::assertSame('unavailable', $screen->process($manager, self::fields($post, 'add', ['start' => '2030-07-20T19:00', 'end' => '2030-07-20T21:00'])));
        self::assertSame('set_up', $screen->process($manager, self::fields($post, 'set_up')));
        self::assertSame(['Europe/Vienna', 1], [$this->reading->settings($this->admin, $this->scope, $post)['timezone'], $this->reading->settings($this->admin, $this->scope, $post)['version']]);
        self::assertSame($manager, $this->audit('event.configured')[0]['actor']);
        // Setting up twice is no error and changes nothing.
        $before = $this->state();
        self::assertSame('set_up', $screen->process($manager, self::fields($post, 'set_up')));
        self::assertSame($before, $this->state());

        // Settings: local times of the chosen zone, stored in UTC.
        $settings = ['version' => 1, 'timezone' => 'Europe/Berlin', 'open' => '2030-05-01T08:00', 'close' => '2030-07-01T18:30', 'form' => $form->to_string()];
        self::assertSame('saved', $screen->process($manager, self::fields($post, 'settings', $settings)));
        $stored = $this->reading->settings($this->admin, $this->scope, $post);
        self::assertSame(['Europe/Berlin', '2030-05-01 06:00:00', '2030-07-01 16:30:00', $form->to_string(), 2],
            [$stored['timezone'], $stored['registration_open_at'], $stored['registration_close_at'], $stored['form']['public_id'], $stored['version']]);
        // In winter the same clock time is another moment.
        self::assertSame('saved', $screen->process($admin, self::fields($post, 'settings', ['version' => 2, 'open' => '2030-01-15T08:00', 'close' => '2030-12-01T08:00:30'] + $settings)));
        $stored = $this->reading->settings($this->admin, $this->scope, $post);
        self::assertSame(['2030-01-15 07:00:00', '2030-12-01 07:00:30', 3], [$stored['registration_open_at'], $stored['registration_close_at'], $stored['version']]);
        self::assertSame([$manager, $admin], array_column($this->audit('event.settings_saved'), 'actor'));

        // What the page refuses, with the notice it names, and nothing changes.
        $current = ['version' => 3] + $settings;
        $refused = [
            'stale' => ['version' => 2] + $settings,
            'window' => ['open' => '2030-07-01T18:30', 'close' => '2030-05-01T08:00'] + $current,
            'time' => ['open' => '2030-03-31T02:30'] + $current,
            'time ' => ['close' => '2030-02-30T10:00'] + $current,
            'time  ' => ['open' => 'tomorrow'] + $current,
            'range' => ['open' => '1999-12-31T23:00'] + $current,
            'zone' => ['timezone' => 'Mars/Olympus'] + $current,
            'zone ' => ['timezone' => 'Mars/Olympus', 'open' => '', 'close' => ''] + $current,
            'zone  ' => ['timezone' => '', 'open' => '', 'close' => ''] + $current,
            'form' => ['form' => $this->form('for_the_organization', null, 'organization')->to_string()] + $current,
            'form ' => ['form' => $this->form('elsewhere', $this->other)->to_string()] + $current,
            'form  ' => ['form' => PublicId::generate()->to_string()] + $current,
            'invalid' => ['form' => 'not-a-form'] + $current,
            'stale ' => ['version' => ''] + $settings,
        ];
        $before = $this->state();
        foreach ($refused as $notice => $fields) {
            self::assertSame(trim($notice), $screen->process($admin, self::fields($post, 'settings', $fields)), json_encode($fields));
            self::assertSame($before, $this->state(), 'A refused form changed something: ' . json_encode($fields));
        }
        // Empty fields take the limits and the form away.
        self::assertSame('saved', $screen->process($admin, self::fields($post, 'settings', ['open' => '', 'close' => '', 'form' => ''] + $current)));
        $stored = $this->reading->settings($this->admin, $this->scope, $post);
        self::assertSame([null, null, null, 4], [$stored['registration_open_at'], $stored['registration_close_at'], $stored['form'], $stored['version']]);

        // Dates.
        self::assertSame('date_added', $screen->process($manager, self::fields($post, 'add', ['start' => '2030-07-20T19:00', 'end' => '2030-07-20T21:00'])));
        self::assertSame('date_added', $screen->process($admin, self::fields($post, 'add', ['start' => '2030-12-20T19:00', 'end' => '2030-12-21T01:00'])));
        $dates = $this->reading->occurrences($this->admin, $this->scope, $post)['items'];
        self::assertSame([['2030-07-20 17:00:00', '2030-07-20 19:00:00'], ['2030-12-20 18:00:00', '2030-12-21 00:00:00']], array_map(static fn(array $date): array => [$date['start_at'], $date['end_at']], $dates));
        [$first, $second] = array_column($dates, 'public_id');
        $before = $this->state();
        $refused = [
            'order' => ['add', ['start' => '2030-07-20T21:00', 'end' => '2030-07-20T19:00']],
            'order ' => ['add', ['start' => '2030-07-20T21:00', 'end' => '2030-07-20T21:00']],
            'time' => ['add', ['start' => '', 'end' => '2030-07-20T19:00']],
            'time ' => ['add', ['start' => '2030-03-31T02:15', 'end' => '2030-03-31T05:00']],
            'time  ' => ['add', ['start' => '2030-07-20T19:00+02:00', 'end' => '2030-07-20T21:00+02:00']],
            'time   ' => ['add', []],
            'range' => ['add', ['start' => '1999-07-20T19:00', 'end' => '2030-07-20T19:00']],
            'range ' => ['add', ['start' => '2030-07-20T19:00', 'end' => '2200-01-01T10:00']],
            'zone_fixed' => ['settings', ['version' => 4, 'timezone' => 'UTC', 'open' => '', 'close' => '', 'form' => '']],
            'date_gone' => ['change', ['date' => PublicId::generate()->to_string(), 'start' => '2030-07-21T10:00', 'end' => '2030-07-21T12:00']],
            'date_gone ' => ['remove', ['date' => PublicId::generate()->to_string()]],
            'invalid' => ['change', ['date' => 'x', 'start' => '2030-07-21T10:00', 'end' => '2030-07-21T12:00']],
            'invalid ' => ['remove', ['date' => '']],
            'invalid  ' => ['', []],
            'invalid   ' => ['delete_everything', []],
            'order  ' => ['change', ['date' => $first, 'start' => '2030-07-21T12:00', 'end' => '2030-07-21T10:00']],
        ];
        foreach ($refused as $notice => [$step, $fields]) {
            self::assertSame(trim($notice), $screen->process($admin, self::fields($post, $step, $fields)), $step . ' ' . json_encode($fields));
            self::assertSame($before, $this->state(), 'A refused form changed something: ' . $step . ' ' . json_encode($fields));
        }
        self::assertSame('date_changed', $screen->process($manager, self::fields($post, 'change', ['date' => $first, 'start' => '2030-07-21T10:00', 'end' => '2030-07-21T12:00'])));
        self::assertSame('2030-07-21 08:00:00', $this->reading->occurrences($this->admin, $this->scope, $post)['items'][0]['start_at']);
        // A date of another event is not reached through this one.
        $elsewhere = $this->event();
        $before = $this->state();
        self::assertSame('date_gone', $screen->process($admin, self::fields($elsewhere, 'change', ['date' => $first, 'start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])));
        self::assertSame('date_gone', $screen->process($admin, self::fields($elsewhere, 'remove', ['date' => $first])));
        self::assertSame($before, $this->state());
        // A date a registration names stays.
        $internal = (int) $this->kernel->get(OccurrenceRepository::class)->find($this->scope, PublicId::from_string($second))['id'];
        $this->registration($post, null, $internal);
        $before = $this->state();
        self::assertSame('in_use', $screen->process($admin, self::fields($post, 'remove', ['date' => $second])));
        self::assertSame($before, $this->state());
        self::assertSame('date_removed', $screen->process($manager, self::fields($post, 'remove', ['date' => $first])));
        self::assertSame([$second], array_column($this->reading->occurrences($this->admin, $this->scope, $post)['items'], 'public_id'));
        self::assertSame('date_gone', $screen->process($manager, self::fields($post, 'remove', ['date' => $first])));
    }

    /** F3-01 on the page: whoever may not manage the event changes nothing through it, whatever the form says. */
    public function test_the_page_changes_nothing_for_who_may_not_manage_the_event(): void {
        $screen = $this->kernel->get(EventScreen::class);
        $form = $this->form('signup');
        $other_form = $this->form('second');
        $post = $this->event();
        $this->events->save_settings($this->admin, $this->scope, $post, 1, self::settings('Europe/Berlin', null, null, $form), self::NOW, CorrelationId::generate());
        $date = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate())->to_string();
        $plain = $this->post();
        $foreign = $this->event($this->other);
        $accounts = $this->without_the_right() + ['manager of another event' => $this->responsible('event_manager', $this->event())];
        $steps = [
            [$post, 'settings', ['version' => 2, 'timezone' => 'Europe/Berlin', 'open' => '2030-05-01T08:00', 'close' => '', 'form' => $form->to_string()]],
            [$post, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00']],
            [$post, 'change', ['date' => $date, 'start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00']],
            [$post, 'remove', ['date' => $date]],
            [$post, 'set_up', []],
            [$post, 'anything', []],
            [$post, '', []],
            [$plain, 'set_up', []],
            [$plain, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00']],
        ];
        $here = $this->responsible('org_manager');
        $there = $this->responsible('org_manager', 0, $this->other);
        $one = $this->responsible('event_manager', $post);
        $before = $this->state();
        foreach ($accounts as $kind => $actor) {
            foreach ($steps as [$event, $step, $fields]) {
                self::assertSame('unavailable', $screen->process($actor->user_id, self::fields($event, $step, $fields)), $kind . ' ' . $step);
            }
        }
        // The managers of this organization reach no event of the other one, and the other way round.
        foreach ([[$here, $foreign], [$there, $post]] as [$actor, $event]) {
            foreach (['settings', 'add', 'change', 'remove'] as $step) {
                self::assertSame('unavailable', $screen->process($actor->user_id, self::fields($event, $step, ['version' => 1, 'timezone' => 'UTC', 'date' => $date, 'start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])), $step);
            }
        }
        self::assertSame($before, $this->state(), 'A refused form changed something.');

        // Who manages this one event works with it and keeps its form; another form takes the right to manage forms.
        self::assertSame('denied', $screen->process($one->user_id, self::fields($post, 'settings', ['version' => 2, 'timezone' => 'Europe/Berlin', 'form' => $other_form->to_string()])));
        self::assertSame('denied', $screen->process($one->user_id, self::fields($post, 'settings', ['version' => 2, 'timezone' => 'Europe/Berlin', 'form' => ''])));
        self::assertSame($before, $this->state());
        self::assertSame('saved', $screen->process($one->user_id, self::fields($post, 'settings', ['version' => 2, 'timezone' => 'Europe/Berlin', 'open' => '2030-05-01T08:00', 'form' => $form->to_string()])));
        self::assertSame('date_added', $screen->process($one->user_id, self::fields($post, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])));
        $another = $this->event();
        $page = $this->post('publish', 'page');
        $before = $this->state();
        self::assertSame('unavailable', $screen->process($one->user_id, self::fields($plain, 'set_up')));
        // Second review P-11: one answer for an event of somebody else, a post without settings, a page and nothing at all.
        foreach ([$another, $foreign, $plain, $page, 999999, 0] as $event) {
            foreach (['settings', 'add', 'change', 'remove', 'set_up', '', 'anything'] as $step) {
                self::assertSame('unavailable', $screen->process($one->user_id, self::fields((int) $event, $step, ['version' => 1, 'timezone' => 'UTC', 'date' => $date, 'start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])), $event . ' ' . $step);
            }
        }
        self::assertSame($before, $this->state());
    }

    /** Rule 6.1 no. 4: what the page shows, to whom, in which language, and that nothing stored is printed as markup. */
    public function test_the_page_shows_an_event_to_who_manages_it(): void {
        global $wpdb;
        $form = $this->form('signup');
        $post = $this->event();
        $this->events->save_settings($this->admin, $this->scope, $post, 1, self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-07-01T18:30:15+02:00', $form), self::NOW, CorrelationId::generate());
        $date = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate())->to_string();
        // Hostile texts, as they could only arrive past the rules of the plugin and of WordPress.
        $wpdb->update($wpdb->posts, ['post_title' => 'Summer <script>alert(1)</script> "camp" & more'], ['ID' => $post]);
        clean_post_cache($post);
        $this->db->execute('UPDATE %i SET title = %s WHERE public_id = %b', [$this->prefix . 'forms', '<img src=x onerror=alert(2)> form &amp; &#x41;', $form->to_binary()]);
        $manager = $this->responsible('org_manager')->user_id;
        $one = $this->responsible('event_manager', $post)->user_id;

        $html = $this->page($manager, ['event' => $post]);
        foreach (['<h1>Registration and dates</h1>', '<h2>Summer  &quot;camp&quot; &amp; more</h2>', 'name="_wpnonce"', '<form method="post" action="' . esc_url(EventScreen::url($post)) . '">', 'name="event" value="' . $post . '"', 'name="version" value="2"',
            'name="open" value="2030-05-01T08:00"', 'name="close" value="2030-07-01T18:30:15"', '&lt;img src=x onerror=alert(2)&gt; form &#038;amp; &#038;#x41;</option>',
            '<label for="uop-timezone">Time zone</label>', '<label for="uop-open">Registration opens</label>', '<label for="uop-form">Registration form</label>', '<label for="uop-start">Begins</label>',
            'name="step" value="settings"', 'name="step" value="add"', '&#038;remove=' . $date . '#uop-ask" aria-label="Remove the date beginning ', 'Times are in the time zone Europe/Berlin.', '>Add a date</button>'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        foreach (['<script>', 'alert(1)', '<img src=x', 'admin-post.php', 'name="action"', 'name="step" value="change"', 'name="step" value="set_up"', 'name="step" value="remove"', 'id="uop-ask"'] as $absent) self::assertStringNotContainsString($absent, $html);
        // Every form of the page is signed for this event, and every field has a label.
        wp_set_current_user($manager);
        $signature = 'name="_wpnonce" value="' . wp_create_nonce(EventScreen::ACTION . '_' . $post) . '"';
        wp_set_current_user(0);
        self::assertSame(2, substr_count($html, '<form '));
        self::assertSame(2, substr_count($html, $signature));
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1], 'No id twice on the page.');
        preg_match_all('/<(?:input|select)[^>]*\bid="([^"]+)"/', $html, $fields);
        foreach ($fields[1] as $id) self::assertStringContainsString('<label for="' . $id . '"', $html, $id);
        self::assertGreaterThanOrEqual(6, count($fields[1]));
        // Changing a date: the form carries the date and its times as the clock of the event shows them.
        $changing = $this->page($manager, ['event' => $post, 'date' => $date]);
        foreach (['name="step" value="change"', 'name="start" value="2030-07-20T19:00"', 'name="end" value="2030-07-20T21:00"', 'Change the date</h3>', '>Save date</button>'] as $expected) self::assertStringContainsString($expected, $changing);
        self::assertStringNotContainsString('name="step" value="add"', $changing);
        self::assertStringContainsString('name="step" value="add"', $this->page($manager, ['event' => $post, 'date' => PublicId::generate()->to_string()]));
        // Second review P-17: a list that was to continue after a date that is gone, or after something typed by hand, starts from the beginning.
        foreach ([PublicId::generate()->to_string(), 'not a date', $date] as $after) {
            $from_start = $this->page($manager, ['event' => $post, 'after' => $after]);
            self::assertStringContainsString('&#038;remove=' . $date . '#uop-ask"', $from_start, $after);
            self::assertStringNotContainsString('This event is not available.', $from_start, $after);
        }
        // Removing a date is a question first (ADR 322 no. 4): the button leads to the page with the question, and only its answer sends the signed form.
        $question = $this->page($manager, ['event' => $post, 'remove' => $date]);
        foreach (['<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">Remove the date from ', 'A date somebody registered for cannot be removed. Nothing has been changed yet.',
            'name="step" value="remove"', '<input type="hidden" name="date" value="' . $date . '">', '>Yes, remove the date</button>', '<a class="button" href="' . esc_url(EventScreen::url($post)) . '">Cancel</a>'] as $expected) self::assertStringContainsString($expected, $question);
        self::assertSame(3, substr_count($question, '<form '));
        self::assertSame(3, substr_count($question, $signature));
        self::assertSame(substr_count($question, '<form '), substr_count($question, '</form>'));
        preg_match_all('/\bid="([^"]+)"/', $question, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1], 'No id twice on the page with the question.');
        // The address only names the date. One that is gone, one of another event or something typed by hand is answered the same way, without a form.
        foreach (['alert(4)', 'id="uop-ask"', 'does not exist any more'] as $absent) self::assertStringNotContainsString($absent, $this->page($manager, ['event' => $post, 'remove' => '<script>alert(4)</script>']));
        foreach ([PublicId::generate()->to_string(), 'not a date'] as $named) {
            $gone = $this->page($manager, ['event' => $post, 'remove' => $named]);
            self::assertStringContainsString('<div class="notice notice-error inline" role="alert"><p>This date does not exist any more. Nothing was changed.</p></div>', $gone, $named);
            foreach (['name="step" value="remove"', 'id="uop-ask"'] as $absent) self::assertStringNotContainsString($absent, $gone, $named);
        }
        // Who manages only this event is asked the same; who does not manage it gets neither the question nor the page.
        self::assertStringContainsString('>Yes, remove the date</button>', $this->page($one, ['event' => $post, 'remove' => $date]));
        $stranger = $this->responsible('event_manager', $this->event())->user_id;
        self::assertStringNotContainsString('uop-ask', $this->page($stranger, ['event' => $post, 'remove' => $date]));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['event' => $post, 'remove' => $date]) . $this->page($manager, ['event' => $post, 'remove' => 'gone']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['>Termin von ', 'Ein Termin, für den sich jemand angemeldet hat, lässt sich nicht entfernen. Bisher wurde nichts geändert.', '>Ja, Termin entfernen</button>', '>Abbrechen</a>', 'Diesen Termin gibt es nicht mehr. Es wurde nichts geändert.'] as $expected) self::assertStringContainsString($expected, $german);
        // With dates the time zone is shown and no longer offered for change.
        self::assertStringContainsString('<input type="hidden" name="timezone" value="Europe/Berlin">', $html);
        self::assertStringNotContainsString('<select id="uop-timezone"', $html);
        $fresh = $this->page($manager, ['event' => $this->event()]);
        self::assertStringContainsString('<select id="uop-timezone"', $fresh);
        self::assertStringContainsString("<option value=\"Europe/Berlin\" selected='selected'>Europe/Berlin</option>", $fresh);
        self::assertSame(1, substr_count($fresh, ' selected='), 'One time zone is chosen, and no form.');
        // The notice named in the address is one of a fixed list; anything else prints nothing.
        self::assertStringContainsString('The date was added.', $this->page($manager, ['event' => $post, 'uop_notice' => 'date_added']));
        self::assertStringContainsString('notice-error', $this->page($manager, ['event' => $post, 'uop_notice' => 'in_use']));
        $forged = $this->page($manager, ['event' => $post, 'uop_notice' => '<script>alert(3)</script>']);
        self::assertStringNotContainsString('alert(3)', $forged);
        self::assertStringNotContainsString('notice-', $forged);

        // Who manages only this event keeps its form: the title is shown, no list of the forms of the organization.
        $single = $this->page($one, ['event' => $post]);
        self::assertStringContainsString('name="form" value="' . $form->to_string() . '"', $single);
        self::assertStringContainsString('Only who manages the forms of the organization can choose another form.', $single);
        self::assertStringNotContainsString('<select id="uop-form"', $single);
        // The title is shown character for character there too (second review of 0.3-F, S-04), and for a form that is no longer in the list.
        $stored = '<img src=x onerror=alert(2)> form &amp; &#x41;';
        self::assertSame(1, preg_match('~<input type="text" id="uop-form" class="regular-text" value="([^"]*)" readonly~', $single, $shown));
        self::assertSame($stored, html_entity_decode($shown[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, $form->to_binary()]);
        $kept = $this->page($manager, ['event' => $post]);
        self::assertSame(1, preg_match('~<option value="' . $form->to_string() . '" selected=\'selected\'>([^<]*)</option></select>~', $kept, $shown));
        self::assertSame($stored, html_entity_decode($shown[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->db->execute('UPDATE %i SET archived_at = NULL WHERE public_id = %b', [$this->prefix . 'forms', $form->to_binary()]);

        // German.
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['event' => $post, 'uop_notice' => 'saved']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['<h1>Anmeldung und Termine</h1>', 'Die Einstellungen wurden gespeichert.', '>Zeitzone</label>', '>Anmeldung öffnet</label>', '>Einstellungen speichern</button>', '>Termin hinzufügen</button>', 'Die Zeiten gelten in der Zeitzone Europe/Berlin.'] as $expected) {
            self::assertStringContainsString($expected, $german);
        }
        foreach (['Registration and dates', 'Save settings', 'Add a date'] as $english) self::assertStringNotContainsString($english, $german);

        // Everybody else gets one answer, for this event, for an event of another organization, for a post that is no event and for none.
        $foreign = $this->event($this->other);
        $page_post = $this->post('publish', 'page');
        $nothing = null;
        foreach ($this->without_the_right() + ['manager of another event' => $this->responsible('event_manager', $this->event())] as $kind => $actor) {
            foreach ([$post, $foreign, $page_post, 999999] as $event) {
                // The manager of the other organization manages its event; here it stands for the events of this one.
                if ($event === $foreign && 'org manager of another organization' === $kind) continue;
                $shown = $this->page($actor->user_id, ['event' => $event, 'date' => $date]);
                $nothing ??= $shown;
                self::assertSame($nothing, $shown, $kind . ' ' . $event);
            }
        }
        self::assertStringContainsString('This event is not available.', (string) $nothing);
        foreach (['Summer', 'Europe/Berlin', '<form', '_wpnonce', 'form</option>', '2030-'] as $absent) self::assertStringNotContainsString($absent, (string) $nothing);
        self::assertSame($nothing, $this->page($manager, ['event' => $foreign]));
        self::assertSame($nothing, $this->page($manager, ['event' => $page_post]));

        // The list offers the events the account manages, and the row of an event and its editor link to the page.
        $second = $this->event();
        $list = $this->page($manager, []);
        self::assertStringContainsString('event=' . $post . '"', $list);
        self::assertStringContainsString('event=' . $second . '"', $list);
        self::assertStringNotContainsString('event=' . $foreign . '"', $list);
        $own = $this->page($one, []);
        self::assertStringContainsString('event=' . $post . '"', $own);
        self::assertStringNotContainsString('event=' . $second . '"', $own);
        $editor = $this->account('editor');
        self::assertStringContainsString('There is no event here for this account to manage.', $this->page($editor, []));
        self::assertStringNotContainsString('event=', $this->page($editor, []));
        $screen = $this->kernel->get(EventScreen::class);
        wp_set_current_user($manager);
        self::assertStringContainsString('event=' . $post, $screen->row_action([], get_post($post))['uop_event']);
        self::assertSame(['kept' => 'x'], $screen->row_action(['kept' => 'x'], get_post($foreign)));
        self::assertSame([], $screen->row_action([], get_post($page_post)));
        wp_set_current_user($editor);
        self::assertSame([], $screen->row_action([], get_post($post)));
        ob_start();
        $screen->render_box(get_post($post));
        $box = (string) ob_get_clean();
        self::assertStringContainsString('event=' . $post, $box);
        self::assertStringNotContainsString('Save the event before you open that page.', $box);
        // The editor builds the box once. For a post nobody saved yet it says so and offers the way all the same.
        $unsaved = $this->post('auto-draft');
        ob_start();
        $screen->render_box(get_post($unsaved));
        $box = (string) ob_get_clean();
        self::assertStringContainsString('Save the event before you open that page.', $box);
        self::assertStringContainsString('event=' . $unsaved, $box);
    }

    /** A form of the page counts only with its signature for this account and this event; then the services decide. */
    public function test_a_form_of_the_page_needs_its_signature(): void {
        $screen = $this->kernel->get(EventScreen::class);
        $post = $this->event();
        $second = $this->event();
        $manager = $this->responsible('org_manager')->user_id;
        $editor = $this->account('editor');
        $this->trap();
        $send = fn(int $account, int $event, string $signature): string => $this->send($account, self::fields($event, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00']), $signature);
        $sign = static function (int $account, int $event): string {
            wp_set_current_user($account);
            return wp_create_nonce(EventScreen::ACTION . '_' . $event);
        };
        $before = $this->state();
        self::assertSame('died', $send($manager, $post, ''));
        self::assertSame('died', $send($manager, $post, 'forged'));
        self::assertSame('died', $send($manager, $post, $sign($manager, $second)), 'The signature of another event.');
        self::assertSame('died', $send($manager, $post, $sign($editor, $post)), 'The signature of another account.');
        wp_set_current_user($manager);
        self::assertSame('died', $send($manager, $post, wp_create_nonce(EventScreen::ACTION)));
        // Only a form that was sent is a step: opening the page with the fields of one changes nothing.
        self::assertStringContainsString('name="step" value="add"', $this->send($manager, self::fields($post, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00']), null, ['event' => $post], 'GET'));
        self::assertSame($before, $this->state());
        // A valid signature is no right.
        $answer = $send($editor, $post, $sign($editor, $post));
        self::assertStringStartsWith('to ', $answer);
        self::assertStringContainsString('uop_notice=unavailable', $answer);
        self::assertSame($before, $this->state());
        // With signature and right the step happens, and the answer leads back to the page of this event.
        $answer = $send($manager, $post, $sign($manager, $post));
        self::assertStringContainsString('uop_notice=date_added', $answer);
        self::assertStringContainsString('page=' . EventScreen::PAGE, $answer);
        self::assertStringContainsString('event=' . $post, $answer);
        self::assertCount(1, $this->reading->occurrences($this->admin, $this->scope, $post)['items']);
        self::assertCount(0, $this->reading->occurrences($this->admin, $this->scope, $second)['items']);

        // The page stands below the menu of the plugin for who holds the right of WordPress; each event is decided when opened.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/template.php';
        global $submenu, $wp_meta_boxes;
        $screen->register_hooks();
        // The notice is taken out of the address once it was shown: reloading the page does not report a change again.
        self::assertContains('uop_notice', apply_filters('removable_query_args', ['kept']));
        self::assertContains('kept', apply_filters('removable_query_args', ['kept']));
        self::assertFalse(has_action('admin_post_' . EventScreen::ACTION));
        self::assertFalse(has_action('admin_post_nopriv_' . EventScreen::ACTION));
        wp_set_current_user($manager);
        $screen->add_page();
        $entry = array_values(array_filter($submenu[AdminMenu::PAGE] ?? [], static fn(array $item): bool => EventScreen::PAGE === $item[2]));
        self::assertSame('uop_manage_events', $entry[0][1] ?? null);
        self::assertNotFalse(has_action('load-' . get_plugin_page_hookname(EventScreen::PAGE, AdminMenu::PAGE), [$screen, 'receive']), 'The page receives its own forms when it is opened.');
        $screen->add_box();
        self::assertArrayHasKey('uop-event-setup', $wp_meta_boxes[EventPostType::TYPE]['side']['default'] ?? []);
    }

    /** The value a control of the page has: the text of an input, or the chosen entry of a list. */
    private static function value(string $id, string $html): string {
        if (1 === preg_match('~<input[^>]*\bid="' . $id . '"[^>]*>~', $html, $input)) return 1 === preg_match('~ value="([^"]*)"~', $input[0], $value) ? $value[1] : '';
        self::assertSame(1, preg_match('~<select id="' . $id . '".*?</select>~s', $html, $list), $id);
        preg_match_all('~<option value="([^"]*)"[^>]*\bselected\b~', $list[0], $chosen);
        self::assertCount(1, $chosen[1], 'One entry of the list ' . $id . ' is chosen.');
        return $chosen[1][0];
    }

    /**
     * Walk through the pages of 0.3.0, G-1: a refused entry stays in its form, with the message above it and
     * without a change to what is stored (ADR 322 no. 5). What nobody can correct leads to a fresh page instead.
     */
    public function test_a_refused_entry_stays_in_its_form(): void {
        $form = $this->form('signup')->to_string();
        $post = $this->event();
        $this->events->save_settings($this->admin, $this->scope, $post, 1, self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-07-01T18:30:15+02:00'), self::NOW, CorrelationId::generate());
        $manager = $this->responsible('org_manager')->user_id;
        $this->trap();
        $before = $this->state();
        // Settings: the registration would close before it opens.
        $entry = ['version' => '2', 'timezone' => 'Europe/Vienna', 'open' => '2030-06-01T09:00', 'open_shown' => '2030-05-01T08:00:00+02:00', 'close' => '2030-05-02T10:20:30', 'close_shown' => '2030-07-01T18:30:15+02:00', 'form' => $form];
        $html = $this->send($manager, self::fields($post, 'settings', $entry), null, ['event' => $post]);
        self::assertMatchesRegularExpression('~notice-error[^>]*role="alert"[^>]*><p>The registration has to close after it opens\. Nothing was changed\.</p>~', $html);
        foreach (['uop-timezone' => 'Europe/Vienna', 'uop-open' => '2030-06-01T09:00', 'uop-close' => '2030-05-02T10:20:30', 'uop-form' => $form, 'uop-start' => '', 'uop-end' => ''] as $id => $value) self::assertSame($value, self::value($id, $html), $id);
        self::assertMatchesRegularExpression('~<input[^>]*id="uop-close"[^>]*step="1"~', $html, 'A time with seconds needs the step, or the browser refuses it.');
        // What the form compares with is what is stored, not what was entered: the corrected entry is read as a change.
        foreach (['name="version" value="2"', 'name="open_shown" value="2030-05-01T08:00:00+02:00"', 'name="close_shown" value="2030-07-01T18:30:15+02:00"'] as $hidden) self::assertStringContainsString($hidden, $html);
        self::assertSame($before, $this->state());
        // Whatever the address names, the page is the one the form was sent from.
        self::assertStringContainsString('name="event" value="' . $post . '"', $this->send($manager, self::fields($post, 'settings', $entry)));
        // A date: it would end before it begins. The settings above it are untouched by that.
        $html = $this->send($manager, self::fields($post, 'add', ['start' => '2030-08-01T12:00', 'end' => '2030-08-01T10:00']), null, ['event' => $post]);
        self::assertStringContainsString('A date has to end after it begins. Nothing was changed.', $html);
        self::assertSame(['2030-08-01T12:00', '2030-08-01T10:00', 'Europe/Berlin', '2030-05-01T08:00'], [self::value('uop-start', $html), self::value('uop-end', $html), self::value('uop-timezone', $html), self::value('uop-open', $html)]);
        // An hour the clocks skip, and a value no browser would send: shown as it came, as text.
        $html = $this->send($manager, self::fields($post, 'add', ['start' => '2030-03-31T02:30', 'end' => '"><b>later</b>']), null, ['event' => $post]);
        self::assertStringContainsString('A time the clocks skip in this time zone is not possible.', $html);
        self::assertSame(['2030-03-31T02:30', '&quot;&gt;later'], [self::value('uop-start', $html), self::value('uop-end', $html)]);
        self::assertStringNotContainsString('<b>later', $html);
        self::assertSame($before, $this->state());
        // Changing a date: the form stays with that date, on the page of the list it stands on.
        $first = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate())->to_string();
        $second = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window('2030-07-27'), self::NOW, CorrelationId::generate())->to_string();
        $before = $this->state();
        $shown = $this->page($manager, ['event' => $post, 'date' => $second, 'after' => $first]);
        self::assertStringContainsString('<form method="post" action="' . esc_url(add_query_arg('after', $first, EventScreen::url($post))) . '">', $shown);
        $change = ['date' => $second, 'start' => '2030-07-28T19:00', 'start_shown' => '2030-07-27T19:00:00+02:00', 'end' => '2030-07-28T18:00', 'end_shown' => '2030-07-27T21:00:00+02:00'];
        $html = $this->send($manager, self::fields($post, 'change', $change), null, ['event' => $post, 'after' => $first]);
        self::assertStringContainsString('A date has to end after it begins. Nothing was changed.', $html);
        foreach (['name="step" value="change"', 'name="date" value="' . $second . '"', 'name="start_shown" value="2030-07-27T19:00:00+02:00"'] as $expected) self::assertStringContainsString($expected, $html);
        self::assertSame(['2030-07-28T19:00', '2030-07-28T18:00'], [self::value('uop-start', $html), self::value('uop-end', $html)]);
        // What cannot be corrected on the spot leads to a fresh page: somebody else's change is shown before anything is saved over it.
        self::assertStringContainsString('uop_notice=stale', $this->send($manager, self::fields($post, 'settings', ['version' => '1', 'timezone' => 'Europe/Berlin', 'close' => '2030-07-02T10:00'] + $entry)));
        self::assertStringContainsString('uop_notice=date_gone', $this->send($manager, self::fields($post, 'change', ['date' => PublicId::generate()->to_string(), 'end' => '2030-07-28T21:00'] + $change)));
        // Two people at the same time: the first entry is refused, somebody else saves, and the corrected entry finds that out (second review, F1).
        $third = $this->event();
        $entry = ['timezone' => 'Europe/Berlin', 'open' => '2030-06-01T09:00', 'close' => '2030-05-02T10:00', 'form' => ''];
        $html = $this->send($manager, self::fields($third, 'settings', ['version' => '1'] + $entry));
        self::assertSame(1, preg_match('~name="version" value="(\d+)"~', $html, $version));
        $this->events->save_settings($this->admin, $this->scope, $third, 1, self::settings('Europe/Berlin', '2030-04-01T08:00:00+02:00'), self::NOW, CorrelationId::generate());
        self::assertStringContainsString('uop_notice=stale', $this->send($manager, self::fields($third, 'settings', ['version' => $version[1], 'close' => '2030-07-02T10:00'] + $entry)));
        // Who works from an old state learns that first, whatever else is wrong with the entry (F3).
        self::assertStringContainsString('uop_notice=stale', $this->send($manager, self::fields($third, 'settings', ['version' => '1'] + $entry)));
        // The hidden moments are those that are stored, not those that were sent.
        $html = $this->send($manager, self::fields($third, 'settings', ['version' => '2', 'open_shown' => '2029-01-01T00:00:00+01:00'] + $entry));
        self::assertStringContainsString('name="open_shown" value="2030-04-01T08:00:00+02:00"', $html);
        // A form that is not offered any more: the stored one stays chosen, not "No form" (F2).
        $this->events->save_settings($this->admin, $this->scope, $third, 2, self::settings('Europe/Berlin', null, null, PublicId::from_string($form)), self::NOW, CorrelationId::generate());
        $gone = $this->form('gone');
        $this->db->execute('UPDATE %i SET archived_at = %s, status = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, 'archived', $gone->to_binary()]);
        $html = $this->send($manager, self::fields($third, 'settings', ['version' => '3', 'form' => $gone->to_string(), 'close' => ''] + $entry));
        self::assertStringContainsString('This form is not available for events. Nothing was changed.', $html);
        self::assertSame($form, self::value('uop-form', $html));
        $before = $this->state();
        // Another encoding is not read as empty either (F5), and the step is about the event of the signature (F6).
        self::assertStringContainsString('uop_notice=invalid', $this->send($manager, self::fields($third, 'settings', ['version' => '3', 'close' => "\xff"] + $entry)));
        // A field sent as a group is not read as empty: an empty end of the registration means "no limit".
        self::assertStringContainsString('uop_notice=invalid', $this->send($manager, ['close' => ['2030-07-01T18:30:15']] + self::fields($third, 'settings', ['version' => '3'] + $entry)));
        self::assertSame($before, $this->state());
        // The corrected entry is saved, and what worked is told once, in turn.
        self::assertStringContainsString('uop_notice=date_changed', $this->send($manager, self::fields($post, 'change', ['end' => '2030-07-28T21:00'] + $change)));
        self::assertMatchesRegularExpression('~notice-success[^>]*role="status"~', $this->page($manager, ['event' => $post, 'uop_notice' => 'date_changed']));
    }

    /** An event post with a status, a text and optionally an author and a place in time, set up for the organization. */
    private function written(string $status, string $title, ?OrgScope $scope = null, int $author = 0, string $date = ''): int {
        global $wpdb;
        $post = $this->event($scope, 'Europe/Berlin', $status);
        $wpdb->update($wpdb->posts, ['post_title' => 'Synthetic ' . $title, 'post_content' => 'Synthetic text secretword ' . $title, 'post_author' => $author] + ('' === $date ? [] : ['post_date' => $date, 'post_date_gmt' => $date]), ['ID' => $post]);
        clean_post_cache($post);
        return $post;
    }

    private function rest(string $route, array $query = []): \WP_REST_Response {
        $request = new \WP_REST_Request('GET', $route);
        $request->set_query_params($query);
        return rest_get_server()->dispatch($request);
    }

    /**
     * Second review P-01, P-04 and P-05: an event that is not published is found only by who manages it, through
     * every way that asks WordPress for posts. Having written the post, or holding the right of WordPress for
     * events, opens no event.
     */
    public function test_an_event_that_is_not_published_is_found_only_by_who_manages_it(): void {
        $author = $this->account('author');
        $draft = $this->written('draft', 'draft', null, $author, '2030-03-01 10:00:00');
        $private = $this->written('private', 'private', null, $author, '2030-03-03 10:00:00');
        $public = $this->written('publish', 'public', null, $author, '2030-03-02 10:00:00');
        $later = $this->written('publish', 'later', null, 0, '2030-03-04 10:00:00');
        $foreign = $this->written('private', 'foreign', $this->other, $author);
        $foreign_public = $this->written('publish', 'foreign public', $this->other);
        $plain = $this->post('draft');
        $news = $this->post('publish', 'post');
        $all = [$draft, $private, $public, $later, $foreign, $foreign_public, $plain];
        $open = [$public, $later, $foreign_public];
        $here = $this->responsible('org_manager')->user_id;
        $there = $this->responsible('org_manager', 0, $this->other)->user_id;
        $one = $this->responsible('event_manager', $private)->user_id;
        // Who reads what, and what of it the account manages.
        $accounts = [
            'nobody' => [0, $open, []],
            'the author of the posts' => [$author, $open, []],
            'an editor of the website' => [$this->account('editor'), $open, []],
            'the role of an event manager without a responsibility' => [$this->account('uop_event_manager'), $open, []],
            'the role of an org manager without a responsibility' => [$this->account('uop_org_manager'), $open, []],
            'staff of the organization' => [$this->responsible('staff')->user_id, $open, []],
            'the manager of the organization' => [$here, [$draft, $private, $public, $later, $foreign_public, $plain], [$draft, $private, $public, $later, $plain]],
            'the manager of the other organization' => [$there, [$public, $later, $foreign, $foreign_public], [$foreign, $foreign_public]],
            'the manager of the private event' => [$one, [$private, $public, $later, $foreign_public], [$private]],
            'the administrator' => [$this->admin->user_id, $all, $all],
        ];
        $statuses = ['publish', 'future', 'draft', 'pending', 'private'];
        $ids = static function (array $posts) use ($all): array {
            $found = array_values(array_intersect(array_map('intval', $posts), $all));
            sort($found);
            return $found;
        };
        $sorted = static function (array $posts): array { sort($posts); return $posts; };
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
        // The routes of REST are collected once; they have to know the post type.
        $GLOBALS['wp_rest_server'] = null;
        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        add_filter('wp_die_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        $before = $this->state();
        foreach ($accounts as $who => [$account, $reads, $manages]) {
            foreach ($all as $post) {
                // A visitor has no account to ask a right for; what a visitor finds is checked below.
                if ($account > 0) self::assertSame(in_array($post, $reads, true), user_can($account, 'read_post', $post), $who . ' reads ' . $post);
                self::assertSame(in_array($post, $manages, true), user_can($account, 'edit_post', $post), $who . ' edits ' . $post);
                // Asked with the post itself instead of its number: the same answer (P-17).
                self::assertSame(in_array($post, $manages, true), user_can($account, 'edit_post', get_post($post)), $who . ' edits the post ' . $post);
            }
            wp_set_current_user($account);
            $ways = [
                'a list of events' => (new \WP_Query(['post_type' => EventPostType::TYPE, 'post_status' => $statuses, 'posts_per_page' => -1, 'fields' => 'ids']))->posts,
                'a list of everything' => (new \WP_Query(['post_type' => 'any', 'post_status' => $statuses, 'posts_per_page' => -1, 'fields' => 'ids']))->posts,
                'a list of several types' => (new \WP_Query(['post_type' => ['post', EventPostType::TYPE], 'post_status' => $statuses, 'posts_per_page' => -1, 'fields' => 'ids']))->posts,
                'a search' => (new \WP_Query(['s' => 'secretword', 'post_type' => 'any', 'post_status' => $statuses, 'posts_per_page' => -1, 'fields' => 'ids']))->posts,
                // get_posts() switches the filters of WordPress off; so does the dialog that attaches a picture to a post.
                'a list without filters' => get_posts(['post_type' => EventPostType::TYPE, 'post_status' => $statuses, 'numberposts' => -1, 'fields' => 'ids']),
                'everything without filters' => get_posts(['post_type' => 'any', 'post_status' => $statuses, 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true]),
            ];
            // The search finds by the text, which the post without settings does not have.
            foreach ($ways as $way => $found) self::assertSame('a search' === $way ? array_values(array_diff($sorted($reads), [$plain])) : $sorted($reads), $ids($found), $who . ': ' . $way);
            // The list of the page asks for what the account manages; a published event of somebody else is not among it.
            $managed = (new \WP_Query(['post_type' => EventPostType::TYPE, 'post_status' => $statuses, 'posts_per_page' => -1, 'fields' => 'ids', 'uop_manageable' => true]))->posts;
            self::assertSame($sorted($manages), $ids($managed), $who . ': what the account manages');
            // Posts of other types are found as before.
            self::assertContains($news, array_map('intval', (new \WP_Query(['post_type' => 'post', 'posts_per_page' => -1, 'fields' => 'ids']))->posts), $who);
            self::assertContains($news, array_map('intval', get_posts(['numberposts' => -1, 'fields' => 'ids'])), $who);

            // REST: neither the entries nor the count tell about an event the account may not read.
            if ($account > 0 && user_can($account, 'uop_manage_events')) {
                $hidden = [$draft, $private, $foreign];
                $expected = array_values(array_intersect($sorted($reads), $hidden));
                $hit = $this->rest('/wp/v2/' . EventPostType::TYPE, ['status' => 'draft,private', 'search' => 'secretword', 'per_page' => 100]);
                self::assertSame(200, $hit->get_status(), $who);
                self::assertSame($expected, $ids(array_column((array) $hit->get_data(), 'id')), $who . ': REST entries');
                self::assertSame(count($expected), (int) $hit->get_headers()['X-WP-Total'], $who . ': REST count');
            }
            foreach ([$draft, $private, $foreign] as $post) {
                $single = $this->rest('/wp/v2/' . EventPostType::TYPE . '/' . $post, ['context' => 'edit']);
                self::assertSame(in_array($post, $manages, true), 200 === $single->get_status(), $who . ': REST ' . $post);
                if (!in_array($post, $reads, true)) self::assertStringNotContainsString('secretword', (string) wp_json_encode($single->get_data()), $who);
            }

            // The post before a published event: never one the account may not read.
            $GLOBALS['post'] = get_post($later);
            $previous = get_adjacent_post(false, '', true);
            unset($GLOBALS['post']);
            self::assertInstanceOf(\WP_Post::class, $previous, $who);
            self::assertSame(in_array($private, $reads, true) ? $private : $public, $previous->ID, $who . ': the post before');

            // The dialog of the media library that looks for a post to attach a picture to.
            if ($account > 0) {
                $_POST = ['ps' => 'secretword', '_ajax_nonce' => wp_create_nonce('find-posts')];
                $_REQUEST = $_POST;
                ob_start();
                try { wp_ajax_find_posts(); } catch (Throwable) { /* The answer is printed, then the request ends. */ }
                $printed = (string) ob_get_clean();
                foreach (['draft' => $draft, 'private' => $private, 'foreign' => $foreign, 'public' => $public] as $title => $post) {
                    self::assertSame(in_array($post, $reads, true), str_contains($printed, 'Synthetic ' . $title . '<'), $who . ': dialog, ' . $title);
                }
                $_POST = [];
                $_REQUEST = [];
            }
            wp_set_current_user(0);
        }
        self::assertSame($before, $this->state(), 'Looking changed something.');
    }

    /**
     * Second review P-02 and P-12: an event somebody registered for reaches the trash on no way, an event stays
     * an event, and what the plugin stored decides, not what the post says it is.
     */
    public function test_no_way_leads_an_event_with_a_registration_to_the_trash(): void {
        global $wpdb;
        $kept = $this->event();
        $free = $this->event();
        $this->registration($kept);
        $repository = $this->kernel->get(EventRepository::class);
        wp_set_current_user($this->admin->user_id);

        // Saving the post with the status "trash", as the form of the classic editor, bulk edit and XML-RPC do.
        $before = $this->state();
        self::assertSame($kept, wp_update_post(['ID' => $kept, 'post_status' => 'trash']));
        self::assertSame('draft', get_post_status($kept));
        self::assertSame($before, $this->state());
        // The rest of such a change is saved.
        self::assertSame($kept, wp_update_post(['ID' => $kept, 'post_status' => 'trash', 'post_title' => 'Synthetic renamed']));
        self::assertSame(['draft', 'Synthetic renamed'], [get_post($kept)->post_status, get_post($kept)->post_title]);
        self::assertSame($kept, wp_insert_post(['ID' => $kept, 'post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic renamed', 'post_status' => 'trash']));
        self::assertSame('draft', get_post_status($kept));
        self::assertSame(['', false], [get_post($kept)->post_name, metadata_exists('post', $kept, '_wp_desired_post_slug')], 'The post kept a trace of the trash.');
        self::assertSame($kept, wp_update_post(['ID' => $kept, 'post_status' => 'publish']));
        $address = get_post($kept)->post_name;
        self::assertSame('synthetic-renamed', $address);
        self::assertSame($kept, wp_update_post(['ID' => $kept, 'post_status' => 'trash']));
        self::assertSame('publish', get_post_status($kept), 'The status the event had is kept.');
        self::assertSame([$address, false], [get_post($kept)->post_name, metadata_exists('post', $kept, '_wp_desired_post_slug')], 'The address of the event changed.');
        self::assertFalse(wp_trash_post($kept));
        self::assertFalse(wp_delete_post($kept, true));
        // The service says the same when it is asked directly.
        $this->refused(ConflictException::class, 'Somebody registered for this event.', fn() => $this->events->forget($this->scope, $kept, $this->admin->user_id, self::NOW, CorrelationId::generate()));

        // An event stays an event, whatever a change of the post asks for.
        self::assertSame($kept, wp_update_post(['ID' => $kept, 'post_type' => 'post']));
        self::assertSame($free, wp_update_post(['ID' => $free, 'post_type' => 'page', 'post_title' => 'Synthetic other title']));
        self::assertSame([EventPostType::TYPE, EventPostType::TYPE, 'Synthetic other title'], [get_post_type($kept), get_post_type($free), get_post($free)->post_title]);
        $one = $this->responsible('event_manager', $free)->user_id;
        // Changed behind the back of WordPress and of the plugin, the post is still the event people registered for.
        foreach ([$kept, $free] as $post) {
            $wpdb->update($wpdb->posts, ['post_type' => 'post'], ['ID' => $post]);
            clean_post_cache($post);
        }
        self::assertFalse(wp_trash_post($kept));
        self::assertFalse(wp_delete_post($kept, true));
        self::assertNotNull($repository->find($this->scope, $kept));
        // And the one nobody registered for takes its settings with it.
        self::assertNotEmpty(wp_delete_post($free, true));
        self::assertNull($repository->find($this->scope, $free));
        self::assertSame($free, $this->audit('event.removed')[0]['object']);
        self::assertSame('revoked', $this->db->rows('SELECT status FROM %i WHERE user_id = %d', [$this->prefix . 'actor_assignments', $one])[0]['status']);
        $wpdb->update($wpdb->posts, ['post_type' => EventPostType::TYPE], ['ID' => $kept]);
        clean_post_cache($kept);

        // Without a registration the same change of status is the trash, and the settings wait there.
        $third = $this->post();
        self::assertNotNull($repository->find($this->scope, $third), 'Saved by the administrator, the post is an event.');
        self::assertSame($third, wp_update_post(['ID' => $third, 'post_status' => 'trash']));
        self::assertSame('trash', get_post_status($third));
        self::assertNotNull($repository->find($this->scope, $third));
        // In the trash the page works with it no longer, also with a form signed before.
        $before = $this->state();
        foreach (['settings', 'add', 'set_up'] as $step) {
            self::assertSame('unavailable', $this->kernel->get(EventScreen::class)->process($this->admin->user_id, self::fields($third, $step, ['version' => 1, 'timezone' => 'UTC', 'start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])), $step);
        }
        self::assertSame($before, $this->state());
        // A page and a post of the website are moved and deleted as ever.
        $page = $this->post('publish', 'page');
        self::assertSame($page, wp_update_post(['ID' => $page, 'post_status' => 'trash', 'post_type' => 'post']));
        self::assertSame(['trash', 'post'], [get_post_status($page), get_post_type($page)]);
        self::assertNotEmpty(wp_delete_post($page, true));
    }

    /**
     * Second review P-12: who was responsible for an event is no longer when the event is deleted. A new event
     * under the same number of a post, as an import can bring it, inherits nothing.
     */
    public function test_responsibilities_end_with_the_event(): void {
        $post = $this->event();
        $other = $this->event();
        $one = $this->responsible('event_manager', $post);
        $helper = $this->responsible('staff', $post);
        $elsewhere = $this->responsible('event_manager', $other);
        $person = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, 'Synthetic Participant', null, self::NOW, CorrelationId::generate());
        $delegate = $this->account('uop_participant');
        $delegations = $this->kernel->get(\UOP\Application\Identity\DelegationService::class);
        $delegations->grant($this->admin, $this->scope, $delegate, $person, 'registration_manage', 'event', $post, null, self::NOW, CorrelationId::generate());
        $delegations->grant($this->admin, $this->scope, $delegate, $person, 'registration_manage', 'event', $other, null, self::NOW, CorrelationId::generate());
        $states = fn(string $table, string $account, int $user): array => array_column($this->db->rows('SELECT scope_id, status FROM %i WHERE %i = %d ORDER BY scope_id ASC', [$this->prefix . $table, $account, $user]), 'status', 'scope_id');
        self::assertTrue(user_can($one->user_id, 'edit_post', $post));
        self::assertSame([$post => 'active', $other => 'active'], $states('delegations', 'actor_user_id', $delegate));

        wp_set_current_user($this->admin->user_id);
        self::assertNotEmpty(wp_delete_post($post, true));
        self::assertSame([$post => 'revoked'], $states('actor_assignments', 'user_id', $one->user_id));
        self::assertSame([$post => 'revoked'], $states('actor_assignments', 'user_id', $helper->user_id));
        self::assertSame([$other => 'active'], $states('actor_assignments', 'user_id', $elsewhere->user_id), 'Another event is untouched.');
        self::assertSame([$post => 'revoked', $other => 'active'], $states('delegations', 'actor_user_id', $delegate));

        // The number comes back: a new event, set up anew.
        self::assertSame($post, wp_insert_post(['import_id' => $post, 'post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic successor', 'post_status' => 'private'], true));
        self::assertNotNull($this->kernel->get(EventRepository::class)->find($this->scope, $post), 'The administrator saved it, so it is set up.');
        foreach (['edit_post', 'read_post', 'delete_post'] as $question) self::assertFalse(user_can($one->user_id, $question, $post), $question);
        $screen = $this->kernel->get(EventScreen::class);
        self::assertSame('unavailable', $screen->process($one->user_id, self::fields($post, 'add', ['start' => '2030-08-01T10:00', 'end' => '2030-08-01T12:00'])));
        $this->refused(AccessDeniedException::class, self::DENIED, fn() => $this->reading->settings($one, $this->scope, $post));
        wp_set_current_user($one->user_id);
        self::assertSame([], (new \WP_Query(['post_type' => EventPostType::TYPE, 'post_status' => 'any', 'fields' => 'ids', 'uop_manageable' => true]))->posts);
        self::assertTrue(user_can($elsewhere->user_id, 'edit_post', $other));
    }

    /**
     * Second review P-03: the addresses of events work after the plugin was switched off and on again, and the
     * administration repairs them when something else renewed the rules of the website without the post type.
     */
    public function test_the_addresses_of_events_survive_switching_off_and_on(): void {
        global $wp_rewrite;
        $type = $this->kernel->get(EventPostType::class);
        $known = static function (): bool {
            foreach ((array) get_option('rewrite_rules') as $target) if (is_string($target) && str_contains($target, EventPostType::TYPE . '=')) return true;
            return false;
        };
        // Without the event rules, as a renewal at a moment without the plugin leaves them.
        $without = static function (): void {
            update_option('rewrite_rules', array_filter((array) get_option('rewrite_rules'), static fn($target): bool => !is_string($target) || !str_contains($target, EventPostType::TYPE . '=')));
        };
        try {
            $wp_rewrite->set_permalink_structure('/%postname%/');
            delete_option('uop_rewrite_version');
            delete_option('rewrite_rules');
            $type->register_type();
            self::assertTrue($known(), 'Setting up the post type makes its addresses known.');
            self::assertSame('2', get_option('uop_rewrite_version'));

            // Switched off: the note and the rules go, so that WordPress builds them without events.
            Bootstrap::deactivate();
            self::assertFalse(get_option('uop_rewrite_version'));
            self::assertFalse(get_option('rewrite_rules'));
            flush_rewrite_rules(false);
            $without();
            self::assertFalse($known());
            // Switched on again.
            Bootstrap::boot('cli');
            self::assertTrue($known(), 'Switching on again did not renew the address rules.');
            self::assertSame('2', get_option('uop_rewrite_version'));

            // Something else renews the rules at a moment without the post type. A visit of the website repairs nothing ...
            $type = Bootstrap::kernel()->get(EventPostType::class);
            $without();
            $type->register_type();
            self::assertFalse($known());
            // ... the administration does.
            require_once ABSPATH . 'wp-admin/includes/admin.php';
            set_current_screen('dashboard');
            self::assertTrue(is_admin());
            $type->register_type();
            self::assertTrue($known(), 'The administration did not repair the address rules.');
            self::assertSame('2', get_option('uop_rewrite_version'));

            // If the rules lack the events even after a renewal, that is noted and not tried again with every request.
            $renewals = 0;
            $strip = static function ($rules) use (&$renewals) {
                ++$renewals;
                return array_filter((array) $rules, static fn($target): bool => !is_string($target) || !str_contains($target, EventPostType::TYPE . '='));
            };
            add_filter('rewrite_rules_array', $strip, PHP_INT_MAX);
            $without();
            $type->register_type();
            self::assertSame(1, $renewals);
            self::assertFalse($known());
            self::assertSame('2:unknown', get_option('uop_rewrite_version'));
            $type->register_type();
            $type->register_type();
            self::assertSame(1, $renewals, 'The rules were renewed again and again.');
            remove_filter('rewrite_rules_array', $strip, PHP_INT_MAX);

            // On a website the post type is set up at "init", before the start of WordPress has ended, and
            // WordPress puts the renewal off until then (TS-01, found on the test site). The note waits for it.
            global $wp_actions;
            $loaded = $wp_actions['wp_loaded'] ?? 0;
            $late = $GLOBALS['wp_filter']['wp_loaded'] ?? null;
            try {
                unset($wp_actions['wp_loaded']);
                $GLOBALS['wp_filter']['wp_loaded'] = new \WP_Hook();
                $without();
                delete_option('uop_rewrite_version');
                $type->register_type();
                self::assertFalse($known(), 'WordPress renews the rules only at the end of its start.');
                self::assertFalse(get_option('uop_rewrite_version'), 'The note was written before the rules were renewed.');
                $type->register_type();
                do_action('wp_loaded');
                self::assertTrue($known());
                self::assertSame('2', get_option('uop_rewrite_version'));
                // A note of the release before, written too early, is looked at again once.
                unset($wp_actions['wp_loaded']);
                $GLOBALS['wp_filter']['wp_loaded'] = new \WP_Hook();
                update_option('uop_rewrite_version', '1:unknown', true);
                $type->register_type();
                do_action('wp_loaded');
                self::assertSame('2', get_option('uop_rewrite_version'));
            } finally {
                $wp_actions['wp_loaded'] = $loaded;
                if (null === $late) unset($GLOBALS['wp_filter']['wp_loaded']); else $GLOBALS['wp_filter']['wp_loaded'] = $late;
            }

            // A website without address rules needs none: nothing to repair, nothing renewed.
            $wp_rewrite->set_permalink_structure('');
            delete_option('uop_rewrite_version');
            delete_option('rewrite_rules');
            $type->register_type();
            self::assertSame('2', get_option('uop_rewrite_version'));
        } finally {
            remove_all_filters('rewrite_rules_array');
            $GLOBALS['current_screen'] = null;
            $wp_rewrite->set_permalink_structure('');
            delete_option('rewrite_rules');
        }
    }

    /**
     * Second review P-08: saving a form again as the page showed it moves no time, not even one in the hour that
     * occurs twice when the clocks are set back. What the page showed is checked like every time: a forged value
     * changes nothing.
     */
    public function test_saving_again_keeps_a_time_in_the_hour_that_occurs_twice(): void {
        $screen = $this->kernel->get(EventScreen::class);
        $admin = $this->admin->user_id;
        $post = $this->event();
        // 27 October 2030, 02:30 in Berlin, the second time: one hour after the first.
        $date = $this->events->add_occurrence($this->admin, $this->scope, $post, new OccurrenceWindow('2030-10-27T02:30:00+01:00', '2030-10-27T04:00:10+01:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate())->to_string();
        $start = fn(): array => [$this->reading->occurrences($this->admin, $this->scope, $post)['items'][0]['start_at'], $this->reading->occurrences($this->admin, $this->scope, $post)['items'][0]['end_at']];
        self::assertSame(['2030-10-27 01:30:00', '2030-10-27 03:00:10'], $start());
        $html = $this->page($admin, ['event' => $post, 'date' => $date]);
        foreach (['name="start_shown" value="2030-10-27T02:30:00+01:00"', 'name="start" value="2030-10-27T02:30"', 'name="end_shown" value="2030-10-27T04:00:10+01:00"', 'name="end" value="2030-10-27T04:00:10" step="1"'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        $as_shown = ['date' => $date, 'start' => '2030-10-27T02:30', 'start_shown' => '2030-10-27T02:30:00+01:00', 'end' => '2030-10-27T04:00:10', 'end_shown' => '2030-10-27T04:00:10+01:00'];
        self::assertSame('date_changed', $screen->process($admin, self::fields($post, 'change', $as_shown)));
        self::assertSame(['2030-10-27 01:30:00', '2030-10-27 03:00:10'], $start(), 'Saving again moved the date.');
        // A field that was changed is read anew: the earlier of two readings.
        self::assertSame('date_changed', $screen->process($admin, self::fields($post, 'change', ['start' => '2030-10-27T02:45'] + $as_shown)));
        self::assertSame(['2030-10-27 00:45:00', '2030-10-27 03:00:10'], $start());
        // Without what the page showed, the same.
        self::assertSame('date_changed', $screen->process($admin, self::fields($post, 'change', ['date' => $date, 'start' => '2030-10-27T02:30', 'end' => '2030-10-27T04:00:10'])));
        self::assertSame(['2030-10-27 00:30:00', '2030-10-27 03:00:10'], $start());
        // What the page is said to have shown is checked against the zone like a time anybody enters.
        $before = $this->state();
        $forged = [
            'the offset of another place' => ['start' => '2030-07-20T19:00', 'start_shown' => '2030-07-20T19:00:00+05:45', 'end' => '2030-07-20T21:00'],
            'the offset of winter in summer' => ['start' => '2030-07-20T19:00', 'start_shown' => '2030-07-20T19:00:00+01:00', 'end' => '2030-07-20T21:00'],
            'markup' => ['start' => '2030-07-20T19:00', 'start_shown' => '2030-07-20T19:00:00<script>', 'end' => '2030-07-20T21:00'],
            'more than a time' => ['start' => '2030-07-20T19:00', 'start_shown' => '2030-07-20T19:00:00+02:00 OR 1=1', 'end' => '2030-07-20T21:00'],
            'for the end' => ['start' => '2030-07-20T19:00', 'end' => '2030-07-20T21:00', 'end_shown' => '2030-07-20T21:00:00-11:00'],
        ];
        foreach ($forged as $what => $fields) {
            foreach (['add', 'change'] as $step) {
                self::assertSame('time', $screen->process($admin, self::fields($post, $step, ['date' => $date] + $fields)), $what . ' ' . $step);
                self::assertSame($before, $this->state(), $what . ' ' . $step);
            }
        }

        // The registration period, on an event without dates.
        $second = $this->event();
        $this->events->save_settings($this->admin, $this->scope, $second, 1, self::settings('Europe/Berlin', '2030-10-27T02:30:00+01:00', '2030-10-27T02:59:59+01:00'), self::NOW, CorrelationId::generate());
        $period = function () use ($second): array {
            $stored = $this->reading->settings($this->admin, $this->scope, $second);
            return [$stored['registration_open_at'], $stored['registration_close_at'], $stored['timezone']];
        };
        $html = $this->page($admin, ['event' => $second]);
        foreach (['name="open_shown" value="2030-10-27T02:30:00+01:00"', 'name="open" value="2030-10-27T02:30"', 'name="close_shown" value="2030-10-27T02:59:59+01:00"', 'name="close" value="2030-10-27T02:59:59" step="1"'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        $as_shown = ['timezone' => 'Europe/Berlin', 'open' => '2030-10-27T02:30', 'open_shown' => '2030-10-27T02:30:00+01:00', 'close' => '2030-10-27T02:59:59', 'close_shown' => '2030-10-27T02:59:59+01:00', 'form' => ''];
        self::assertSame('saved', $screen->process($admin, self::fields($second, 'settings', ['version' => 2] + $as_shown)));
        self::assertSame(['2030-10-27 01:30:00', '2030-10-27 01:59:59', 'Europe/Berlin'], $period(), 'Saving again moved the registration period.');
        // Saving what is stored already saves nothing: the version stays as it was (second review of 0.3-C, Q-06).
        self::assertSame(2, (int) $this->reading->settings($this->admin, $this->scope, $second)['version']);
        self::assertSame('stale', $screen->process($admin, self::fields($second, 'settings', ['version' => 3] + $as_shown)));
        $before = $this->state();
        self::assertSame('time', $screen->process($admin, self::fields($second, 'settings', ['version' => 2, 'open_shown' => '2030-10-27T02:30:00+05:45'] + $as_shown)));
        self::assertSame($before, $this->state());
        // With another time zone in the same form the times are read anew, as the clocks there show them.
        self::assertSame('saved', $screen->process($admin, self::fields($second, 'settings', ['version' => 2, 'timezone' => 'America/New_York'] + $as_shown)));
        self::assertSame(['2030-10-27 06:30:00', '2030-10-27 06:59:59', 'America/New_York'], $period());
    }

    /** Second review P-13: the list of the page shows every event the account manages, fifty at a time, and says so when there is none. */
    public function test_the_list_of_the_page_comes_in_pages(): void {
        global $wpdb;
        $manager = $this->responsible('org_manager')->user_id;
        $role_only = $this->account('uop_event_manager');
        self::assertStringContainsString('There is no event yet. Add one under “Events”.', $this->page($manager, []));
        self::assertStringContainsString('There is no event here for this account to manage.', $this->page($role_only, []));
        $posts = [];
        for ($number = 1; $number <= 103; ++$number) {
            $posts[] = $post = $this->event();
            // Changed one minute after the other: the first one is the oldest.
            $wpdb->update($wpdb->posts, ['post_modified' => gmdate('Y-m-d H:i:s', 1893456000 + 60 * $number), 'post_title' => 'Synthetic no ' . $number], ['ID' => $post]);
            clean_post_cache($post);
        }
        $foreign = $this->event($this->other);
        $one = $this->responsible('event_manager', $posts[0])->user_id;
        $links = static function (string $html): array {
            preg_match_all('/event=(\d+)"/', $html, $found);
            return array_map('intval', $found[1]);
        };
        $first = $this->page($manager, []);
        self::assertSame(array_slice(array_reverse($posts), 0, 50), $links($first));
        self::assertStringContainsString('paged=2">More events</a>', $first);
        self::assertStringNotContainsString('Previous events', $first);
        $second = $this->page($manager, ['paged' => 2]);
        self::assertSame(array_slice(array_reverse($posts), 50, 50), $links($second));
        self::assertStringContainsString('paged=1">Previous events</a>', $second);
        self::assertStringContainsString('paged=3">More events</a>', $second);
        $third = $this->page($manager, ['paged' => 3]);
        self::assertSame(array_slice(array_reverse($posts), 100), $links($third));
        self::assertStringContainsString('paged=2">Previous events</a>', $third);
        self::assertStringNotContainsString('More events', $third);
        $beyond = $this->page($manager, ['paged' => 4]);
        self::assertSame([], $links($beyond));
        self::assertStringContainsString('There is no event here for this account to manage.', $beyond);
        // Who manages one event finds it, wherever it stands among the events of the organization.
        self::assertSame([$posts[0]], $links($this->page($one, [])));
        self::assertStringNotContainsString('More events', $this->page($one, []));
        self::assertSame([], $links($this->page($role_only, [])));
        self::assertSame([$foreign], $links($this->page($this->responsible('org_manager', 0, $this->other)->user_id, [])));
        // In German.
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['paged' => 2]);
        $none = $this->page($role_only, []);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('Vorherige Veranstaltungen', $german);
        self::assertStringContainsString('Weitere Veranstaltungen', $german);
        self::assertStringContainsString('Hier gibt es keine Veranstaltung, die dieses Konto verwaltet.', $none);
    }

    private function second_connection(): \wpdb {
        $second = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $second->suppress_errors(true);
        $second->query('SET SESSION innodb_lock_wait_timeout = 1');
        return $second;
    }

    /** Run something once on the way to the database, right before the first statement that contains the text. */
    private function before_statement(string $contains, callable $action): callable {
        $filter = function (string $sql) use ($contains, $action, &$filter): string {
            if (str_contains($sql, $contains)) {
                remove_filter('query', $filter);
                $action();
            }
            return $sql;
        };
        add_filter('query', $filter);
        return $filter;
    }

    /**
     * Second review P-15: a change holds the row of the event, and of the date it changes, until it is done.
     * A request that arrives in between waits; it does not slip a second version, a date beyond the limit or a
     * registration in between.
     */
    public function test_a_change_holds_its_rows_until_it_is_done(): void {
        $second = $this->second_connection();
        $post = $this->event();
        $date = $this->events->add_occurrence($this->admin, $this->scope, $post, self::window(), self::NOW, CorrelationId::generate());
        $free = $this->event();
        $blocked = [];
        $try = function (string $what, string $sql) use ($second, &$blocked): void {
            try {
                $result = $second->query($sql);
                $blocked[$what] = false === $result && str_contains($second->last_error, 'Lock wait timeout');
            } catch (\mysqli_sql_exception $error) {
                $blocked[$what] = 1205 === $error->getCode();
            }
        };
        $settings = $this->prefix . 'event_settings';
        $dates = $this->prefix . 'event_occurrences';
        $touch_event = $second->prepare('UPDATE %i SET version = version + 100 WHERE event_post_id = %d', $settings, $post);
        $touch_date = $second->prepare('UPDATE %i SET status = %s WHERE id = %d', $dates, 'cancelled', (int) $this->kernel->get(OccurrenceRepository::class)->find($this->scope, $date)['id']);
        $touch_free = $second->prepare('UPDATE %i SET version = version + 100 WHERE event_post_id = %d', $settings, $free);
        $steps = [
            'saving the settings' => ['UPDATE `' . $settings . '`', $touch_event, fn() => $this->events->save_settings($this->admin, $this->scope, $post, 1, self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00'), self::NOW, CorrelationId::generate())],
            'adding a date' => ['INSERT INTO `' . $dates . '`', $touch_event, fn() => $this->events->add_occurrence($this->admin, $this->scope, $post, self::window('2030-07-21'), self::NOW, CorrelationId::generate())],
            'moving a date' => ['UPDATE `' . $dates . '`', $touch_date, fn() => $this->events->reschedule_occurrence($this->admin, $this->scope, $post, $date, self::window('2030-07-22'), self::NOW, CorrelationId::generate())],
            'moving a date, the event' => ['UPDATE `' . $dates . '`', $touch_event, fn() => $this->events->reschedule_occurrence($this->admin, $this->scope, $post, $date, self::window('2030-07-23'), self::NOW, CorrelationId::generate())],
            'removing a date' => ['DELETE FROM `' . $dates . '`', $touch_date, fn() => $this->events->remove_occurrence($this->admin, $this->scope, $post, $date, CorrelationId::generate())],
            'deleting the event' => ['DELETE FROM `' . $settings . '`', $touch_free, fn() => $this->events->forget($this->scope, $free, $this->admin->user_id, self::NOW, CorrelationId::generate())],
        ];
        foreach ($steps as $what => [$statement, $touch, $change]) {
            $filter = $this->before_statement($statement, fn() => $try($what, $touch));
            $change();
            remove_filter('query', $filter);
        }
        self::assertSame(array_fill_keys(array_keys($steps), true), $blocked, 'Another request got in between.');
        self::assertSame(2, $this->reading->settings($this->admin, $this->scope, $post)['version']);
        // Afterwards the rows are free again.
        self::assertSame(1, $second->query($touch_event), $second->last_error);
        $second->close();
    }
}
