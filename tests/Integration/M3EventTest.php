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
use UOP\Application\Query\EventReadService;
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId};
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{EventRepository, Installer, OccurrenceRepository, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\EventPostType;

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
        self::assertSame('1', get_option('uop_rewrite_version'));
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

        // A moment is a moment: the offset it is given with need not be the one of the event.
        $this->events->save_settings($manager, $this->scope, $post, 2, self::settings('Europe/Berlin', '2030-05-01T06:00:00+00:00', null, $form), self::NOW, CorrelationId::generate());
        $read = $this->reading->settings($manager, $this->scope, $post);
        self::assertSame(['2030-05-01 06:00:00', '2030-05-01T08:00:00+02:00', null, null, 3], [$read['registration_open_at'], $read['registration_open_local'], $read['registration_close_at'], $read['registration_close_local'], $read['version']]);

        // The version the author last saw has to be the current one.
        foreach ([2, 1, 0, -1, 4] as $stale) {
            $this->refused(ConflictException::class, 'Stale event settings version.', fn() => $this->events->save_settings($manager, $this->scope, $post, $stale, self::settings(), self::NOW, CorrelationId::generate()));
        }
        $invalid = [
            'close before open' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-05-01T07:59:59+02:00'), 'The registration has to close after it opens.'],
            'close at the moment it opens' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+02:00', '2030-05-01T06:00:00+00:00'), 'The registration has to close after it opens.'],
            'a time without offset' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00'), 'A time with its offset is required.'],
            'a time in words' => [self::settings('Europe/Berlin', 'tomorrow'), 'A time with its offset is required.'],
            'a 31 February' => [self::settings('Europe/Berlin', '2030-02-31T08:00:00+01:00'), 'A time with its offset is required.'],
            'an offset of 99 hours' => [self::settings('Europe/Berlin', '2030-05-01T08:00:00+99:00'), 'A time with its offset is required.'],
            'a year without its century' => [self::settings('Europe/Berlin', '0030-05-01T08:00:00+00:00'), 'The time is outside the years 2000 to 2199.'],
            'a number for a time' => [['registration_open_at' => 1893456000] + self::settings(), 'A time with its offset is required.'],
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
}
