<?php
namespace UOP\Tests\Integration;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, DelegationService, PersonService};
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{FormReadService, ProfileReadService};
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{FormRepository, Installer, PersonRepository, ProfileFieldRepository, ProfileValueRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;

/**
 * Roadmap package 0.3-A on the booted plugin: profile fields, profile values, forms and their versions,
 * with WordPress roles, a second organization and a real database (evaluation findings M3-01 to M3-07,
 * F3-03, F3-04, F3-06, F3-07, F3-09, F3-13, P4-F04, P4-F11; ADR 311, 312 and 315).
 * Synthetic data only.
 */
final class M3ProfileFormTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private const AGE = ['source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_gte_at', 'value' => 18, 'context' => 'event.start'];
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;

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
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', self::NOW, self::NOW]);
        $this->other = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->admin = new Actor($this->account('administrator'));
    }

    protected function tearDown(): void {
        Bootstrap::deactivate();
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_f_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'f_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, string $ceiling = 'personal', int $event = 0, ?OrgScope $scope = null): Actor {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, $event ? 'event' : 'organization', $event, $ceiling, self::NOW, CorrelationId::generate());
        return new Actor($id);
    }

    /** @return array{0: PublicId, 1: int} Public and internal id of a new synthetic person. */
    private function person(string $name, ?OrgScope $scope = null): array {
        $scope ??= $this->scope;
        $public = $this->kernel->get(PersonService::class)->create($this->admin, $scope, $name, null, self::NOW, CorrelationId::generate());
        return [$public, (int) $this->kernel->get(PersonRepository::class)->find($scope, $public)['id']];
    }

    /** @param array<string, mixed> $more */
    private function field(string $key, string $type = 'text', array $more = [], ?OrgScope $scope = null): PublicId {
        return $this->kernel->get(ProfileService::class)->define($this->admin, $scope ?? $this->scope, ['key' => $key, 'type' => $type, 'label' => 'Synthetic ' . $key] + $more, self::NOW, CorrelationId::generate());
    }

    /**
     * @param array<string, mixed> ...$fields
     * @return array<string, mixed>
     */
    private static function draft(array ...$fields): array {
        return ['schema_version' => 1, 'fields' => $fields ? array_values($fields) : [['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false]]];
    }

    /** @param array<string, mixed>|null $draft */
    private function form(string $key, ?array $draft = null, ?OrgScope $scope = null): PublicId {
        return $this->kernel->get(FormService::class)->create($this->admin, $scope ?? $this->scope, $key, 'Synthetic ' . $key, 'event', $draft ?? self::draft(), self::NOW, CorrelationId::generate());
    }

    /** A consent text as a later package will store it. @return array{0: PublicId, 1: ?PublicId} Definition and its current version. */
    private function consent(OrgScope $scope, string $status = 'active', bool $with_version = true): array {
        $definition = PublicId::generate();
        $this->db->execute('INSERT INTO %i (public_id, organization_id, consent_key, title, status, created_at, updated_at) VALUES (%b, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'consent_definitions', $definition->to_binary(), $scope->id, 'c_' . bin2hex(random_bytes(4)), 'Synthetic consent', $status, self::NOW, self::NOW]);
        if (!$with_version) return [$definition, null];
        $id = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'consent_definitions', $definition->to_binary()])[0]['id'];
        $version = PublicId::generate();
        $this->db->execute('INSERT INTO %i (public_id, definition_id, version, content, document_hash, published_by_user_id, published_at) VALUES (%b, %d, %d, %s, %b, %d, %s)',
            [$this->prefix . 'consent_versions', $version->to_binary(), $id, 1, 'Synthetic text', hash('sha256', 'Synthetic text', true), $this->admin->user_id, self::NOW]);
        $this->db->execute('UPDATE %i SET current_version_id = (SELECT id FROM %i WHERE public_id = %b) WHERE id = %d', [$this->prefix . 'consent_definitions', $this->prefix . 'consent_versions', $version->to_binary(), $id]);
        return [$definition, $version];
    }

    /** @return list<array{actor: int, object: int, subject: int, data: array<string, mixed>}> */
    private function audit(string $action, ?OrgScope $scope = null): array {
        $rows = $this->db->rows('SELECT actor_user_id, object_id, subject_person_id, data_json FROM %i WHERE organization_id = %d AND action = %s ORDER BY id ASC', [$this->prefix . 'audit_log', ($scope ?? $this->scope)->id, $action]);
        return array_map(static fn(array $row): array => ['actor' => (int) $row['actor_user_id'], 'object' => (int) $row['object_id'], 'subject' => (int) $row['subject_person_id'], 'data' => (array) json_decode((string) $row['data_json'], true)], $rows);
    }

    /** Everything a refused call may not change: rows of the package, the audit log and the stored events. */
    private function state(): string {
        $state = [];
        foreach (['profile_fields', 'profile_values', 'forms', 'form_versions', 'audit_log', 'domain_events'] as $table) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY id ASC', [$this->prefix . $table]);
        }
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

    /** @return array<string, mixed>|null */
    private function profile(Actor $actor, PublicId $person, ?OrgScope $scope = null): ?array {
        $profile = $this->kernel->get(ProfileReadService::class)->profile($actor, $scope ?? $this->scope, $person);
        return null === $profile ? null : $profile['fields'];
    }

    private function set(Actor $actor, PublicId $person, PublicId $field, mixed $value, ?OrgScope $scope = null): void {
        $this->kernel->get(ProfileService::class)->replace_value($actor, $scope ?? $this->scope, $person, $field, $value, self::NOW, CorrelationId::generate());
    }

    /** @return list<array<string, mixed>> */
    private function events(string $aggregate): array {
        return $this->db->rows('SELECT aggregate_id, event_name, payload_json FROM %i WHERE organization_id = %d AND aggregate_type = %s ORDER BY id ASC', [$this->prefix . 'domain_events', $this->scope->id, $aggregate]);
    }

    /** People who hold no right to manage the organization or its forms, whatever role they have. */
    private function outsiders(): array {
        $this->db->execute('INSERT INTO %i (event_post_id, public_id, organization_id, status, visibility, timezone, review_mode, created_at, updated_at) VALUES (%d, %b, %d, %s, %s, %s, %s, %s, %s)',
            [$this->prefix . 'event_settings', 9101, PublicId::generate()->to_binary(), $this->scope->id, 'published', 'public', 'UTC', 'manual', self::NOW, self::NOW]);
        return [
            'viewer' => $this->responsible('viewer'),
            'staff' => $this->responsible('staff'),
            'WordPress editor' => new Actor($this->account('editor')),
            'role without a responsibility' => new Actor($this->account('uop_org_manager')),
            'manager of another organization' => $this->responsible('org_manager', 'medical', 0, $this->other),
            'no account' => new Actor(0),
        ];
    }

    public function test_the_booted_plugin_provides_the_profile_and_form_services(): void {
        foreach ([ProfileService::class, FormService::class, FormReadService::class, ProfileReadService::class, ProfileFieldRepository::class, ProfileValueRepository::class, FormRepository::class] as $service) {
            self::assertInstanceOf($service, $this->kernel->get($service));
        }
    }

    /** M3-01, F3-09, P4-F11: only who manages the organization defines a profile field, and the definition is checked. */
    public function test_only_who_manages_the_organization_defines_profile_fields(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $manager = $this->responsible('org_manager', 'medical');
        $definition = ['key' => 'shirt_size', 'type' => 'select', 'label' => 'Shirt size', 'options' => ['S', 'M', 'L'], 'sensitivity' => 'internal', 'retention_class' => 'event_data'];
        $field = $profiles->define($manager, $this->scope, $definition, self::NOW, CorrelationId::generate());
        $stored = $this->kernel->get(ProfileFieldRepository::class)->find($this->scope, $field);
        self::assertSame(['shirt_size', 'select', 'internal', 'active'], [$stored['field_key'], $stored['data_type'], $stored['sensitivity'], $stored['status']]);
        self::assertSame(['options' => ['S', 'M', 'L']], json_decode((string) $stored['settings_json'], true));
        $written = $this->audit('profile.field_created');
        self::assertSame([[$manager->user_id, $this->scope->id, ['field_key' => 'shirt_size']]], array_map(static fn(array $entry): array => [$entry['actor'], $entry['object'], array_intersect_key($entry['data'], ['field_key' => 1])], $written));
        self::assertSame([[(int) $stored['id'], 'profile.field_created']], array_map(static fn(array $row): array => [(int) $row['aggregate_id'], $row['event_name']], $this->events('profile_field')));

        $outsiders = $this->outsiders() + ['event manager' => $this->responsible('event_manager'), 'event manager of one event' => $this->responsible('event_manager', 'personal', 9101)];
        foreach ($outsiders as $who => $actor) {
            // The refusal comes first: a refused account learns neither that a key is taken nor that a definition is wrong.
            foreach (['new' => ['key' => 'nickname', 'type' => 'text', 'label' => 'Nickname'], 'taken' => $definition, 'invalid' => ['key' => 'Not A Key', 'type' => 'nothing']] as $what => $attempt) {
                $this->refused(AccessDeniedException::class, 'Profile definition denied.', fn() => $profiles->define($actor, $this->scope, $attempt, self::NOW, CorrelationId::generate()));
            }
        }
        // The manager of this organization manages no other one.
        $this->refused(AccessDeniedException::class, 'Profile definition denied.', fn() => $profiles->define($manager, $this->other, ['key' => 'nickname', 'type' => 'text', 'label' => 'Nickname'], self::NOW, CorrelationId::generate()));

        $this->refused(ConflictException::class, 'A profile field with this key exists.', fn() => $profiles->define($manager, $this->scope, $definition, self::NOW, CorrelationId::generate()));
        // The same key in another organization is another field.
        $this->field('shirt_size', 'text', [], $this->other);
        self::assertCount(1, $this->audit('profile.field_created', $this->other));

        $invalid = [
            'Unknown field definition attribute.' => ['status' => 'archived'],
            'Unknown sensitivity classification.' => ['sensitivity' => 'secret'],
            'Field policy flags must be boolean.' => ['subject_edit' => 1],
            'Invalid retention class.' => ['retention_class' => 'Ten years!'],
            'Invalid privacy metadata.' => ['privacy_purpose' => str_repeat('x', 256)],
            'Invalid options for the field type.' => ['options' => ['a']],
        ];
        foreach ($invalid as $message => $more) {
            $this->refused(InvalidArgumentException::class, $message, fn() => $profiles->define($manager, $this->scope, ['key' => 'nickname', 'type' => 'text', 'label' => 'Nickname'] + $more, self::NOW, CorrelationId::generate()));
        }
        $this->refused(InvalidArgumentException::class, 'A consent is not a profile field.', fn() => $profiles->define($manager, $this->scope, ['key' => 'photo_consent', 'type' => 'consent', 'label' => 'Photos'], self::NOW, CorrelationId::generate()));

        // The date of birth that age rules read: a date, and both settings say that person and delegate may not change it.
        $birth = ['key' => 'date_of_birth', 'label' => 'Date of birth'];
        $rule = 'The date of birth for age rules is a date that neither the person nor a delegate may change.';
        foreach ([['type' => 'date'], ['type' => 'date', 'subject_edit' => false], ['type' => 'date', 'delegate_edit' => false], ['type' => 'date', 'subject_edit' => true, 'delegate_edit' => false], ['type' => 'text', 'subject_edit' => false, 'delegate_edit' => false]] as $more) {
            $this->refused(InvalidArgumentException::class, $rule, fn() => $profiles->define($manager, $this->scope, $birth + $more, self::NOW, CorrelationId::generate()));
        }
        $protected = $profiles->define($manager, $this->scope, $birth + ['type' => 'date', 'subject_edit' => false, 'delegate_edit' => false], self::NOW, CorrelationId::generate());
        $stored = $this->kernel->get(ProfileFieldRepository::class)->find($this->scope, $protected);
        self::assertSame([0, 0], [(int) $stored['subject_edit'], (int) $stored['delegate_edit']]);
    }

    /** M3-02: every type comes back as it was stored; nothing, an empty text and "no" stay three different things. */
    public function test_values_keep_their_type_and_the_difference_between_empty_and_missing(): void {
        [$person, $person_id] = $this->person('Synthetic Participant');
        $fields = [
            'nickname' => $this->field('nickname'),
            'about' => $this->field('about', 'textarea'),
            'contact_mail' => $this->field('contact_mail', 'email'),
            'contact_phone' => $this->field('contact_phone', 'phone'),
            'height' => $this->field('height', 'number'),
            'joined_on' => $this->field('joined_on', 'date'),
            'shirt_size' => $this->field('shirt_size', 'select', ['options' => ['S', 'M', 'L']]),
            'meal' => $this->field('meal', 'radio', ['options' => ['vegan', 'vegetarian', 'any']]),
            'swimmer' => $this->field('swimmer', 'checkbox'),
            'workshops' => $this->field('workshops', 'multiselect', ['options' => ['a', 'b', 'c']]),
        ];
        $nothing = array_fill_keys(array_keys($fields), null);
        $nothing['workshops'] = [];
        self::assertSame($nothing, $this->profile($this->admin, $person), 'Nothing is stored yet.');
        $values = [
            'nickname' => 'Sam',
            'about' => str_repeat("Line with ünïcode\n", 300),
            'contact_mail' => 'sam@example.invalid',
            'contact_phone' => '+49 (0) 30 123-45',
            'height' => '172.5',
            'joined_on' => '2028-02-29',
            'shirt_size' => 'M',
            'meal' => 'vegan',
            'swimmer' => true,
            'workshops' => ['c', 'a'],
        ];
        foreach ($values as $key => $value) $this->set($this->admin, $person, $fields[$key], $value);
        $read = $this->profile($this->admin, $person);
        self::assertSame(['height' => '172.500000'] + $values, ['height' => $read['height']] + $read, 'A number comes back with the six decimal places it is stored with.');
        self::assertSame(['c', 'a'], $read['workshops'], 'The order of a multiple choice is kept.');

        // An empty text and "no" are values; null clears the field.
        $this->set($this->admin, $person, $fields['nickname'], '');
        $this->set($this->admin, $person, $fields['swimmer'], false);
        $this->set($this->admin, $person, $fields['height'], 0);
        $this->set($this->admin, $person, $fields['workshops'], []);
        $this->set($this->admin, $person, $fields['joined_on'], null);
        $read = $this->profile($this->admin, $person);
        self::assertSame(['', false, '0.000000', [], null], [$read['nickname'], $read['swimmer'], $read['height'], $read['workshops'], $read['joined_on']]);
        $stored = fn(string $key): int => (int) $this->db->rows('SELECT COUNT(1) AS total FROM %i v INNER JOIN %i f ON f.id = v.field_id WHERE v.person_id = %d AND f.field_key = %s', [$this->prefix . 'profile_values', $this->prefix . 'profile_fields', $person_id, $key])[0]['total'];
        self::assertSame([1, 1, 0, 0], [$stored('nickname'), $stored('swimmer'), $stored('workshops'), $stored('joined_on')]);

        // A value that does not fit its type is refused and the stored value stays.
        $this->set($this->admin, $person, $fields['workshops'], ['b']);
        $unfit = [
            'nickname' => [12, ['Sam'], str_repeat('x', 192)],
            'about' => [str_repeat('x', 10001)],
            'contact_mail' => ['not an address'],
            'contact_phone' => ['call me'],
            'height' => ['1e5', '12,5', true, '1.1234567'],
            'joined_on' => ['2030-02-30', '30.01.2030', 20300101],
            'shirt_size' => ['XL', ''],
            'meal' => ['meat'],
            'swimmer' => ['yes', 1, 0],
            'workshops' => [['a', 'a'], ['a', 'z'], 'a'],
        ];
        $before = $this->profile($this->admin, $person);
        foreach ($unfit as $key => $attempts) {
            foreach ($attempts as $attempt) {
                $before_state = $this->state();
                try { $this->set($this->admin, $person, $fields[$key], $attempt); self::fail('Accepted for ' . $key . ': ' . wp_json_encode($attempt)); }
                catch (InvalidArgumentException) { self::assertSame($before_state, $this->state(), $key); }
            }
        }
        self::assertSame($before, $this->profile($this->admin, $person));

        $changes = $this->audit('profile.value_changed');
        self::assertCount(16, $changes, 'One entry for every accepted change, none for a refused one.');
        self::assertSame([$this->admin->user_id, $person_id, 'nickname'], [$changes[0]['actor'], $changes[0]['subject'], $changes[0]['data']['field_key']]);
        self::assertStringNotContainsString('Sam', serialize($this->db->rows('SELECT data_json FROM %i', [$this->prefix . 'audit_log'])), 'The audit log names the field, not the value.');
        self::assertStringNotContainsString('Sam', serialize($this->db->rows('SELECT payload_json FROM %i', [$this->prefix . 'domain_events'])), 'A stored event names the person, not the value.');
        self::assertCount(16, array_filter($this->events('person'), static fn(array $row): bool => 'profile.value_changed' === $row['event_name']));
    }

    /** M3-03, P4-F11, ADR 315: who may change and see which field, for the person, a delegate and every role. */
    public function test_who_may_change_and_see_which_value(): void {
        $nickname = $this->field('nickname');
        $allergy = $this->field('allergy', 'text', ['sensitivity' => 'medical', 'delegate_view' => true, 'delegate_edit' => true]);
        $note = $this->field('internal_note', 'text', ['sensitivity' => 'internal', 'subject_view' => false, 'subject_edit' => false]);
        $birth = $this->field('date_of_birth', 'date', ['subject_edit' => false, 'delegate_edit' => false, 'delegate_view' => true]);
        $fields = ['nickname' => [$nickname, 'N'], 'allergy' => [$allergy, 'A'], 'internal_note' => [$note, 'I'], 'date_of_birth' => [$birth, '2012-05-06']];
        [$person, $person_id] = $this->person('Synthetic Participant');
        $self = new Actor($this->account('uop_participant'));
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, $person, $self->user_id, self::NOW, CorrelationId::generate());
        $delegate = new Actor($this->account('uop_participant'));
        $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $delegate->user_id, $person, 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $reader = new Actor($this->account('uop_participant'));
        $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $reader->user_id, $person, 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $actors = [
            'person' => [$self, ['nickname', 'allergy'], ['nickname', 'allergy', 'date_of_birth']],
            'delegate who may edit' => [$delegate, ['allergy'], ['allergy', 'date_of_birth']],
            'delegate who may read' => [$reader, [], ['allergy', 'date_of_birth']],
            'org manager' => [$this->responsible('org_manager', 'medical'), ['nickname', 'allergy', 'internal_note', 'date_of_birth'], ['nickname', 'allergy', 'internal_note', 'date_of_birth']],
            'org manager up to personal data' => [$this->responsible('org_manager', 'personal'), ['nickname', 'internal_note', 'date_of_birth'], ['nickname', 'internal_note', 'date_of_birth']],
            'event manager' => [$this->responsible('event_manager', 'medical'), ['nickname', 'internal_note', 'date_of_birth'], ['nickname', 'internal_note', 'date_of_birth']],
            'staff' => [$this->responsible('staff'), ['nickname', 'internal_note', 'date_of_birth'], ['nickname', 'internal_note', 'date_of_birth']],
            'viewer' => [$this->responsible('viewer'), [], ['nickname', 'internal_note', 'date_of_birth']],
            'another participant' => [new Actor($this->account('uop_participant')), [], null],
            'WordPress editor' => [new Actor($this->account('editor')), [], null],
            'staff role without a responsibility' => [new Actor($this->account('uop_staff')), [], null],
            'manager of another organization' => [$this->responsible('org_manager', 'medical', 0, $this->other), [], null],
            'no account' => [new Actor(0), [], null],
        ];
        foreach ($fields as [$field, $value]) $this->set($this->admin, $person, $field, $value);
        $expected_changes = 4;
        foreach ($actors as $who => [$actor, $may_edit, $may_see]) {
            foreach ($fields as $key => [$field, $value]) {
                if (in_array($key, $may_edit, true)) {
                    $this->set($actor, $person, $field, $value);
                    ++$expected_changes;
                    $last = $this->audit('profile.value_changed');
                    self::assertSame([$actor->user_id, $person_id, $key], [end($last)['actor'], end($last)['subject'], end($last)['data']['field_key']], $who . ' ' . $key);
                } else {
                    $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $person, $field, 'changed by ' . $who));
                }
            }
            $seen = $this->profile($actor, $person);
            self::assertSame($may_see, null === $seen ? null : array_keys($seen), $who . ' sees');
            if (null !== $seen) {
                foreach ($seen as $key => $value) self::assertSame($fields[$key][1], $value, $who . ' ' . $key);
            }
        }
        self::assertCount($expected_changes, $this->audit('profile.value_changed'));
    }

    /** M3-03, M2-08: another organization, an archived person and a retired field are refused without telling what exists. */
    public function test_another_organization_is_refused_without_telling_what_exists(): void {
        $field = $this->field('nickname');
        $foreign_field = $this->field('nickname', 'text', [], $this->other);
        [$person, $person_id] = $this->person('Synthetic Participant');
        [$foreign_person] = $this->person('Synthetic Foreigner', $this->other);
        [$archived] = $this->person('Synthetic Archived');
        $this->set($this->admin, $person, $field, 'here');
        $this->set($this->admin, $foreign_person, $foreign_field, 'there', $this->other);
        $this->set($this->admin, $archived, $field, 'gone');
        $this->db->execute('UPDATE %i SET status = %s, archived_at = %s WHERE public_id = %b', [$this->prefix . 'persons', 'archived', self::NOW, $archived->to_binary()]);
        $retired = $this->field('old_field');
        $this->set($this->admin, $person, $retired, 'old');
        $this->db->execute('UPDATE %i SET status = %s WHERE public_id = %b', [$this->prefix . 'profile_fields', 'retired', $retired->to_binary()]);

        $manager = $this->responsible('org_manager', 'medical');
        $staff = $this->responsible('staff');
        $viewer = $this->responsible('viewer');
        $stranger = new Actor($this->account('uop_participant'));
        $unknown = PublicId::generate();
        $missing = [
            'person of the other organization' => [$foreign_person, $field],
            'field of the other organization' => [$person, $foreign_field],
            'both of the other organization' => [$foreign_person, $foreign_field],
            'unknown person' => [$unknown, $field],
            'unknown field' => [$person, $unknown],
            'archived person' => [$archived, $field],
            'retired field' => [$person, $retired],
        ];
        foreach ($missing as $what => [$who, $which]) {
            // Who may change profiles here is told that something is missing, in the same words for all of these.
            foreach ([$manager, $staff, $this->admin] as $actor) {
                $this->refused(RuntimeException::class, 'Profile field unavailable.', fn() => $this->set($actor, $who, $which, 'x'));
            }
            // Everybody else gets the answer they get for a person and a field that exist.
            foreach ([$viewer, $stranger, new Actor(0)] as $actor) {
                $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $who, $which, 'x'));
            }
        }
        foreach ([$viewer, $stranger] as $actor) {
            $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $person, $field, 'x'));
        }
        // Acting in the name of the other organization does not help either, whether the things exist there or not.
        foreach ([[$foreign_person, $foreign_field], [$unknown, $unknown], [$person, $field]] as [$who, $which]) {
            foreach ([$manager, $staff, $viewer, $stranger] as $actor) {
                $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $who, $which, 'x', $this->other));
            }
        }
        foreach ([$manager, $staff, $viewer, $stranger] as $actor) {
            self::assertNull($this->profile($actor, $foreign_person), 'A person of the other organization, read in this one.');
            self::assertNull($this->profile($actor, $foreign_person, $this->other), 'A person of the other organization, read there.');
            self::assertNull($this->profile($actor, $person, $this->other), 'A person of this organization, read in the other one.');
            self::assertNull($this->profile($actor, $archived), 'An archived person.');
            self::assertNull($this->profile($actor, $unknown), 'Nobody.');
        }
        self::assertSame(['nickname' => 'here'], $this->profile($manager, $person), 'A retired field is no longer shown.');
        self::assertSame(['nickname' => 'there'], $this->profile($this->admin, $foreign_person, $this->other));

        // The storage refuses the combination as well, whoever calls it.
        $values = $this->kernel->get(ProfileValueRepository::class);
        $foreign_field_id = (int) $this->kernel->get(ProfileFieldRepository::class)->find($this->other, $foreign_field)['id'];
        $this->refused(InvalidArgumentException::class, 'Profile person and field must belong to the same active organization.', fn() => $values->replace($this->scope, $person_id, $foreign_field_id, [['slot' => 'value_string', 'value' => 'x', 'ordinal' => 0]], self::NOW));
        $this->refused(InvalidArgumentException::class, 'Profile person and field must belong to the same active organization.', fn() => $values->replace($this->other, $person_id, $foreign_field_id, [['slot' => 'value_string', 'value' => 'x', 'ordinal' => 0]], self::NOW));
        self::assertSame([], $values->for_person_page($this->other, $person_id));
    }

    /** M3-06, F3-03: forms are created, saved and published by who manages the forms of the whole organization. */
    public function test_forms_are_created_saved_and_published_by_who_manages_forms(): void {
        $forms = $this->kernel->get(FormService::class);
        $reads = $this->kernel->get(FormReadService::class);
        $manager = $this->responsible('org_manager');
        $event_manager = $this->responsible('event_manager');
        $draft = self::draft(['key' => 'participant_type', 'type' => 'select', 'label' => 'I take part as', 'required' => true, 'options' => ['guest', 'staff']],
            ['key' => 'team', 'type' => 'text', 'label' => 'Team', 'required' => false, 'visible_when' => ['schema_version' => 1, 'source' => 'registration', 'field' => 'participant_type', 'operator' => 'eq', 'value' => 'staff']]);
        $form = $forms->create($manager, $this->scope, 'summer_camp', 'Summer camp', 'event', $draft, self::NOW, CorrelationId::generate());
        $form_id = (int) $this->kernel->get(FormRepository::class)->find($this->scope, $form)['id'];
        self::assertSame([[$manager->user_id, $form_id]], array_map(static fn(array $entry): array => [$entry['actor'], $entry['object']], $this->audit('form.created')));
        $read = $reads->form($manager, $this->scope, $form);
        self::assertSame(['summer_camp', 'Summer camp', 'event', 'draft', 1, $draft, null, null], [$read['key'], $read['title'], $read['context'], $read['status'], $read['revision'], $read['draft'], $read['draft_problem'], $read['published']]);

        $changed = self::draft(...$draft['fields'], ...[['key' => 'remark', 'type' => 'textarea', 'label' => 'Remark', 'required' => false]]);
        $forms->save_draft($event_manager, $this->scope, $form, 1, $changed, self::NOW, CorrelationId::generate());
        self::assertSame([[$event_manager->user_id, $form_id, 2]], array_map(static fn(array $entry): array => [$entry['actor'], $entry['object'], $entry['data']['revision']], $this->audit('form.draft_saved')));
        $version = $forms->publish($event_manager, $this->scope, $form, 2, self::NOW, CorrelationId::generate());
        self::assertSame([[$event_manager->user_id, $form_id, 1]], array_map(static fn(array $entry): array => [$entry['actor'], $entry['object'], $entry['data']['version']], $this->audit('form.published')));
        $stored = $this->db->rows('SELECT public_id, version, schema_json, checksum, created_by_user_id FROM %i WHERE form_id = %d', [$this->prefix . 'form_versions', $form_id]);
        self::assertCount(1, $stored);
        self::assertSame([$version->to_binary(), 1, $changed, hash('sha256', (string) $stored[0]['schema_json'], true), $event_manager->user_id], [$stored[0]['public_id'], (int) $stored[0]['version'], json_decode((string) $stored[0]['schema_json'], true), $stored[0]['checksum'], (int) $stored[0]['created_by_user_id']]);
        $read = $reads->form($event_manager, $this->scope, $form);
        self::assertSame(['published', 2, ['public_id' => $version->to_string(), 'version' => 1, 'sha256' => hash('sha256', (string) $stored[0]['schema_json'])]], [$read['status'], $read['revision'], $read['published']]);
        self::assertSame(['form.created', 'form.draft_saved', 'form.published'], array_column($this->events('form'), 'event_name'));
        self::assertSame([$form_id], array_values(array_unique(array_map('intval', array_column($this->events('form'), 'aggregate_id')))));
        self::assertSame([['public_id' => $form->to_string(), 'key' => 'summer_camp', 'title' => 'Summer camp', 'context' => 'event', 'status' => 'published', 'revision' => 2]], $reads->page($manager, $this->scope)['items']);

        // Whoever does not manage the forms of the whole organization gets one answer, whatever the request names.
        $outsiders = $this->outsiders() + ['event manager of one event' => $this->responsible('event_manager', 'personal', 9101)];
        $broken = ['schema_version' => 2, 'fields' => 'none'];
        foreach ($outsiders as $who => $actor) {
            foreach ([$form, PublicId::generate()] as $target) {
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->save_draft($actor, $this->scope, $target, 2, $draft, self::NOW, CorrelationId::generate()));
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->save_draft($actor, $this->scope, $target, 7, $broken, self::NOW, CorrelationId::generate()));
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->publish($actor, $this->scope, $target, 2, self::NOW, CorrelationId::generate()));
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->publish($actor, $this->scope, $target, 7, self::NOW, CorrelationId::generate()));
                self::assertNull($reads->form($actor, $this->scope, $target), $who);
            }
            foreach (['other_form' => $draft, 'summer_camp' => $draft, 'Not A Key' => $broken] as $key => $attempt) {
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->create($actor, $this->scope, (string) $key, 'Title', 'event', $attempt, self::NOW, CorrelationId::generate()));
            }
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $reads->page($actor, $this->scope));
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $reads->page($actor, $this->scope, $form));
        }
        // The managers of this organization manage no form of another one, and no form of this one in its name.
        $foreign = $this->form('summer_camp', null, $this->other);
        foreach ([$manager, $event_manager] as $actor) {
            foreach ([[$this->other, $foreign], [$this->other, $form]] as [$scope, $target]) {
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->save_draft($actor, $scope, $target, 1, $draft, self::NOW, CorrelationId::generate()));
                $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->publish($actor, $scope, $target, 1, self::NOW, CorrelationId::generate()));
                self::assertNull($reads->form($actor, $scope, $target));
            }
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->create($actor, $this->other, 'new_form', 'Title', 'event', $draft, self::NOW, CorrelationId::generate()));
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $reads->page($actor, $this->other));
            // In the own organization the form of the other one does not exist.
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $forms->save_draft($actor, $this->scope, $foreign, 1, $draft, self::NOW, CorrelationId::generate()));
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $forms->publish($actor, $this->scope, $foreign, 1, self::NOW, CorrelationId::generate()));
            self::assertNull($reads->form($actor, $this->scope, $foreign));
        }
        self::assertSame([$foreign->to_string()], array_column($reads->page($this->admin, $this->other)['items'], 'public_id'));

        // What a form is made of is checked for who may manage it.
        $this->refused(ConflictException::class, 'A form with this key exists.', fn() => $forms->create($manager, $this->scope, 'summer_camp', 'Again', 'event', $draft, self::NOW, CorrelationId::generate()));
        foreach ([['Not A Key', 'Title', 'event'], ['good_key', '  ', 'event'], ['good_key', str_repeat('x', 192), 'event'], ['good_key', 'Title', 'newsletter'], ['good_key', "Camp\xff 2031", 'event']] as [$key, $title, $context]) {
            $this->refused(InvalidArgumentException::class, 'Invalid form root properties.', fn() => $forms->create($manager, $this->scope, $key, $title, $context, $draft, self::NOW, CorrelationId::generate()));
        }
        $rejected = [
            'Invalid V1 form draft envelope.' => ['schema_version' => 1, 'fields' => $draft['fields'], 'status' => 'published'],
            'Form field properties are not allowed.' => self::draft(['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false, 'consent_version_public_id' => PublicId::generate()->to_string()]),
            'Duplicate field key.' => self::draft($draft['fields'][0], $draft['fields'][0]),
            'Condition references an unknown or consent form field.' => self::draft(['key' => 'team', 'type' => 'text', 'label' => 'Team', 'required' => false, 'visible_when' => ['schema_version' => 1, 'source' => 'registration', 'field' => 'nothing', 'operator' => 'exists']]),
            'Only consent fields may reference consent definitions.' => self::draft(['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false, 'consent_definition_public_id' => PublicId::generate()->to_string()]),
        ];
        foreach ($rejected as $message => $attempt) {
            $this->refused(InvalidArgumentException::class, $message, fn() => $forms->create($manager, $this->scope, 'another_form', 'Title', 'event', $attempt, self::NOW, CorrelationId::generate()));
            $this->refused(InvalidArgumentException::class, $message, fn() => $forms->save_draft($manager, $this->scope, $form, 2, $attempt, self::NOW, CorrelationId::generate()));
        }
    }

    /** M3-07: a draft somebody else changed is not overwritten, and publishing the same content twice adds nothing. */
    public function test_a_stale_revision_is_refused_and_publishing_twice_adds_nothing(): void {
        $forms = $this->kernel->get(FormService::class);
        $manager = $this->responsible('org_manager');
        $second = $this->responsible('event_manager');
        $form = $this->form('summer_camp');
        $form_id = (int) $this->kernel->get(FormRepository::class)->find($this->scope, $form)['id'];
        $next = self::draft(['key' => 'note', 'type' => 'textarea', 'label' => 'Note', 'required' => true]);
        $forms->save_draft($manager, $this->scope, $form, 1, $next, self::NOW, CorrelationId::generate());
        foreach ([1, 0, -1, 3] as $stale) {
            $this->refused(ConflictException::class, 'Stale form draft revision.', fn() => $forms->save_draft($second, $this->scope, $form, $stale, self::draft(), self::NOW, CorrelationId::generate()));
            $this->refused(ConflictException::class, 'Stale form draft revision.', fn() => $forms->publish($second, $this->scope, $form, $stale, self::NOW, CorrelationId::generate()));
        }
        $versions = fn(): array => $this->db->rows('SELECT id, public_id, form_id, version, schema_json, checksum, created_by_user_id, published_at FROM %i WHERE form_id = %d ORDER BY id ASC', [$this->prefix . 'form_versions', $form_id]);
        $first = $forms->publish($manager, $this->scope, $form, 2, self::NOW, CorrelationId::generate());
        $one = $versions();
        $state = $this->state();
        $again = $forms->publish($second, $this->scope, $form, 2, '2030-02-03 04:05:06', CorrelationId::generate());
        self::assertSame($first->to_string(), $again->to_string());
        self::assertSame($state, $this->state(), 'Publishing unchanged content writes nothing.');

        // A changed draft becomes the next version; the first one stays as it was published.
        $forms->save_draft($second, $this->scope, $form, 2, self::draft(), self::NOW, CorrelationId::generate());
        $later = $forms->publish($second, $this->scope, $form, 3, '2030-02-03 04:05:06', CorrelationId::generate());
        self::assertNotSame($first->to_string(), $later->to_string());
        $two = $versions();
        self::assertSame([$one[0], [2, $later->to_binary(), $second->user_id, '2030-02-03 04:05:06']], [$two[0], [(int) $two[1]['version'], $two[1]['public_id'], (int) $two[1]['created_by_user_id'], $two[1]['published_at']]]);
        self::assertSame($next, json_decode((string) $two[0]['schema_json'], true));
        self::assertSame((int) $two[1]['id'], (int) $this->kernel->get(FormRepository::class)->find($this->scope, $form)['current_version_id']);
        self::assertSame([1, 2], array_map(static fn(array $entry): int => $entry['data']['version'], $this->audit('form.published')));
        // Going back to earlier content is a new version, not a silent return to the old one.
        $forms->save_draft($manager, $this->scope, $form, 3, $next, self::NOW, CorrelationId::generate());
        $third = $forms->publish($manager, $this->scope, $form, 4, self::NOW, CorrelationId::generate());
        self::assertNotSame($first->to_string(), $third->to_string());
        self::assertCount(3, $versions());
    }

    /** M3-06: a published form names the exact version of every consent text it asks for. */
    public function test_consent_fields_are_pinned_to_the_active_version(): void {
        $forms = $this->kernel->get(FormService::class);
        $manager = $this->responsible('org_manager');
        [$definition, $version] = $this->consent($this->scope);
        $consent = static fn(PublicId $id): array => ['key' => 'photos', 'type' => 'consent', 'label' => 'Photos', 'required' => true, 'consent_definition_public_id' => $id->to_string()];
        $draft = self::draft(['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false], $consent($definition));
        $form = $forms->create($manager, $this->scope, 'summer_camp', 'Summer camp', 'event', $draft, self::NOW, CorrelationId::generate());
        $published = $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate());
        $stored = json_decode((string) $this->db->rows('SELECT schema_json FROM %i WHERE public_id = %b', [$this->prefix . 'form_versions', $published->to_binary()])[0]['schema_json'], true);
        self::assertSame([['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false], $consent($definition) + ['consent_version_public_id' => $version->to_string()]], $stored['fields']);
        self::assertSame($draft, $this->kernel->get(FormReadService::class)->form($manager, $this->scope, $form)['draft'], 'The draft names the consent text, not a version.');

        [$foreign] = $this->consent($this->other);
        [$inactive] = $this->consent($this->scope, 'archived');
        [$empty] = $this->consent($this->scope, 'active', false);
        foreach (['of another organization' => $foreign, 'archived' => $inactive, 'without a version' => $empty, 'unknown' => PublicId::generate()] as $what => $id) {
            $other = $forms->create($manager, $this->scope, 'form_' . bin2hex(random_bytes(3)), 'Title', 'event', self::draft($consent($id)), self::NOW, CorrelationId::generate());
            $this->refused(RuntimeException::class, 'Consent definition has no active immutable version.', fn() => $forms->publish($manager, $this->scope, $other, 1, self::NOW, CorrelationId::generate()));
        }
        $this->refused(InvalidArgumentException::class, 'Consent definition may appear only once per form version.', fn() => $forms->save_draft($manager, $this->scope, $form, 1, self::draft($consent($definition), ['key' => 'again'] + $consent($definition)), self::NOW, CorrelationId::generate()));
        $this->refused(InvalidArgumentException::class, 'Consent field requires a stable definition reference.', fn() => $forms->save_draft($manager, $this->scope, $form, 1, self::draft(['key' => 'photos', 'type' => 'consent', 'label' => 'Photos', 'required' => true]), self::NOW, CorrelationId::generate()));

        // A new version of the text reaches the form only when the form is published again.
        $newer = PublicId::generate();
        $definition_id = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'consent_definitions', $definition->to_binary()])[0]['id'];
        $this->db->execute('INSERT INTO %i (public_id, definition_id, version, content, document_hash, published_by_user_id, published_at) VALUES (%b, %d, %d, %s, %b, %d, %s)',
            [$this->prefix . 'consent_versions', $newer->to_binary(), $definition_id, 2, 'Synthetic text 2', hash('sha256', 'Synthetic text 2', true), $this->admin->user_id, self::NOW]);
        $this->db->execute('UPDATE %i SET current_version_id = (SELECT id FROM %i WHERE public_id = %b) WHERE id = %d', [$this->prefix . 'consent_definitions', $this->prefix . 'consent_versions', $newer->to_binary(), $definition_id]);
        $unchanged = json_decode((string) $this->db->rows('SELECT schema_json FROM %i WHERE public_id = %b', [$this->prefix . 'form_versions', $published->to_binary()])[0]['schema_json'], true);
        self::assertSame($version->to_string(), $unchanged['fields'][1]['consent_version_public_id']);
        $republished = $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate());
        self::assertNotSame($published->to_string(), $republished->to_string());
        $second = json_decode((string) $this->db->rows('SELECT schema_json FROM %i WHERE public_id = %b', [$this->prefix . 'form_versions', $republished->to_binary()])[0]['schema_json'], true);
        self::assertSame($newer->to_string(), $second['fields'][1]['consent_version_public_id']);
    }

    /** F3-04: the storage adds a version only to an open form of the named organization and only with valid content. */
    public function test_a_version_is_only_added_to_a_form_of_the_organization(): void {
        $repository = $this->kernel->get(FormRepository::class);
        $form = $this->form('summer_camp');
        $foreign = $this->form('summer_camp', null, $this->other);
        $archived = $this->form('old_form');
        $this->db->execute('UPDATE %i SET archived_at = %s, status = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, 'archived', $archived->to_binary()]);
        $valid = self::draft();
        foreach ([[$this->scope, $foreign], [$this->other, $form], [$this->scope, $archived], [$this->scope, PublicId::generate()]] as [$scope, $target]) {
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $repository->append_published($scope, $target, PublicId::generate(), $valid, $this->admin->user_id, self::NOW));
        }
        $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $repository->append_published($this->scope, $form, PublicId::generate(), $valid, 0, self::NOW));
        [$definition, $version] = $this->consent($this->scope);
        $consent = ['key' => 'photos', 'type' => 'consent', 'label' => 'Photos', 'required' => true, 'consent_definition_public_id' => $definition->to_string()];
        $invalid = [
            'Exactly the consent fields name a version of the consent text.' => [
                self::draft($consent),
                self::draft(['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false, 'consent_version_public_id' => $version->to_string()]),
                self::draft($consent + ['consent_version_public_id' => 7]),
            ],
            'Invalid V1 form draft envelope.' => [['schema_version' => 1], ['schema_version' => 2, 'fields' => $valid['fields']]],
            // ADR 321 no. 2: a draft may be empty, a version that is published is not.
            'A form without fields cannot be published.' => [['schema_version' => 1, 'fields' => []]],
            'Duplicate field key.' => [self::draft($valid['fields'][0], $valid['fields'][0])],
        ];
        foreach ($invalid as $message => $attempts) {
            foreach ($attempts as $attempt) {
                $this->refused(InvalidArgumentException::class, $message, fn() => $repository->append_published($this->scope, $form, PublicId::generate(), $attempt, $this->admin->user_id, self::NOW));
            }
        }
        $saved = $repository->append_published($this->scope, $form, PublicId::generate(), self::draft($consent + ['consent_version_public_id' => $version->to_string()]), $this->admin->user_id, self::NOW);
        self::assertSame(1, $saved['version']);
        self::assertSame([$saved['id'], 'published'], [(int) $repository->find($this->scope, $form)['current_version_id'], $repository->find($this->scope, $form)['status']]);
        self::assertNull($repository->find($this->other, $foreign)['current_version_id']);
    }

    /** F3-06: a form has an upper size, at creating and at saving. */
    public function test_a_form_that_is_too_large_is_refused(): void {
        $forms = $this->kernel->get(FormService::class);
        $field = static fn(int $number, int $options): array => ['key' => 'field_' . $number, 'type' => 'multiselect', 'label' => 'Field ' . $number, 'required' => false, 'options' => array_map(static fn(int $option): string => str_pad((string) $option, 100, 'x'), range(1, $options))];
        $large = self::draft(...array_map(static fn(int $number): array => $field($number, 100), range(1, 100)));
        self::assertGreaterThan(1000000, strlen((string) json_encode($large)));
        $form = $this->form('summer_camp');
        $this->refused(InvalidArgumentException::class, 'The form is too large.', fn() => $forms->create($this->admin, $this->scope, 'large_form', 'Large', 'event', $large, self::NOW, CorrelationId::generate()));
        $this->refused(InvalidArgumentException::class, 'The form is too large.', fn() => $forms->save_draft($this->admin, $this->scope, $form, 1, $large, self::NOW, CorrelationId::generate()));
        $this->refused(InvalidArgumentException::class, 'Invalid V1 form draft envelope.', fn() => $forms->save_draft($this->admin, $this->scope, $form, 1, self::draft(...array_map(static fn(int $number): array => ['key' => 'field_' . $number, 'type' => 'text', 'label' => 'Field', 'required' => false], range(1, 101))), self::NOW, CorrelationId::generate()));
        // A form with a hundred ordinary fields fits.
        $ordinary = self::draft(...array_map(static fn(int $number): array => $field($number, 20), range(1, 100)));
        $forms->save_draft($this->admin, $this->scope, $form, 1, $ordinary, self::NOW, CorrelationId::generate());
        $forms->publish($this->admin, $this->scope, $form, 2, self::NOW, CorrelationId::generate());
        self::assertSame($ordinary, $this->kernel->get(FormReadService::class)->form($this->admin, $this->scope, $form)['draft']);
        // A stored draft that became too large by other means is not published.
        $this->db->execute('UPDATE %i SET draft_schema_json = %s WHERE public_id = %b', [$this->prefix . 'forms', (string) json_encode($large), $form->to_binary()]);
        $this->refused(InvalidArgumentException::class, 'The form is too large.', fn() => $forms->publish($this->admin, $this->scope, $form, 2, self::NOW, CorrelationId::generate()));
        self::assertSame('invalid', $this->kernel->get(FormReadService::class)->form($this->admin, $this->scope, $form)['draft_problem']);
    }

    /** F3-07: a damaged stored draft does not lock the form: it can be opened, is named as damaged and can be repaired. */
    public function test_a_damaged_draft_can_be_read_and_repaired(): void {
        $forms = $this->kernel->get(FormService::class);
        $reads = $this->kernel->get(FormReadService::class);
        $manager = $this->responsible('org_manager');
        $form = $this->form('summer_camp');
        $damage = fn(string $json) => $this->db->execute('UPDATE %i SET draft_schema_json = %s WHERE public_id = %b', [$this->prefix . 'forms', $json, $form->to_binary()]);

        $damage('{"schema_version":1,"fields":[{"key":"note"');
        $read = $reads->form($manager, $this->scope, $form);
        self::assertSame([null, 'unreadable', 1], [$read['draft'], $read['draft_problem'], $read['revision']]);
        self::assertSame([$form->to_string()], array_column($reads->page($manager, $this->scope)['items'], 'public_id'));
        $this->refused(InvalidArgumentException::class, 'The stored draft cannot be read.', fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
        foreach (['"text"', '12', 'null', ''] as $json) {
            $damage($json);
            self::assertSame('unreadable', $reads->form($manager, $this->scope, $form)['draft_problem'], $json);
            $this->refused(InvalidArgumentException::class, 'The stored draft cannot be read.', fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
        }

        $outdated = ['schema_version' => 1, 'fields' => [['key' => 'Old Key', 'type' => 'text', 'label' => 'Old', 'required' => false]]];
        $damage((string) json_encode($outdated));
        $read = $reads->form($manager, $this->scope, $form);
        self::assertSame([$outdated, 'invalid'], [$read['draft'], $read['draft_problem']], 'The author sees what is stored and that it does not meet the rules.');
        $this->refused(InvalidArgumentException::class, 'Invalid profile field identity.', fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));

        $forms->save_draft($manager, $this->scope, $form, 1, self::draft(), self::NOW, CorrelationId::generate());
        $read = $reads->form($manager, $this->scope, $form);
        self::assertSame([self::draft(), null, 2], [$read['draft'], $read['draft_problem'], $read['revision']]);
        $forms->publish($manager, $this->scope, $form, 2, self::NOW, CorrelationId::generate());
        self::assertSame(1, $reads->form($manager, $this->scope, $form)['published']['version']);
    }

    /** ADR 311 no. 2, ADR 312 no. 5, P4-F04: a form with an age rule is published only when the protected date of birth exists. */
    public function test_an_age_rule_needs_the_protected_date_of_birth(): void {
        $forms = $this->kernel->get(FormService::class);
        $manager = $this->responsible('org_manager');
        $rule = 'An age rule needs a date of birth that neither the person nor a delegate may change.';
        $missing = 'A condition reads a profile field that does not exist.';
        $adults = self::draft(
            ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Date of birth', 'required' => true],
            ['key' => 'licence', 'type' => 'text', 'label' => 'Driving licence', 'required' => false, 'visible_when' => ['schema_version' => 1, 'not' => ['any' => [['source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_lt_at', 'value' => 18, 'context' => 'event.start']]]]],
        );
        $form = $forms->create($manager, $this->scope, 'summer_camp', 'Summer camp', 'event', $adults, self::NOW, CorrelationId::generate());
        // The field of the form with the same key is not the date of birth of the profile.
        $this->refused(RuntimeException::class, $missing, fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
        // The date of birth of another organization does not count.
        $this->field('date_of_birth', 'date', ['subject_edit' => false, 'delegate_edit' => false], $this->other);
        $this->refused(RuntimeException::class, $missing, fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));

        // A field stored before the rule existed, or changed past the service, does not carry an age rule.
        $birth = PublicId::generate();
        $this->db->execute('INSERT INTO %i (public_id, organization_id, field_key, data_type, label, sensitivity, subject_view, subject_edit, delegate_view, delegate_edit, settings_json, status, created_at, updated_at) VALUES (%b, %d, %s, %s, %s, %s, %d, %d, %d, %d, %s, %s, %s, %s)',
            [$this->prefix . 'profile_fields', $birth->to_binary(), $this->scope->id, 'date_of_birth', 'date', 'Date of birth', 'personal', 1, 1, 0, 0, '{"options":[]}', 'active', self::NOW, self::NOW]);
        $change = fn(string $type, int $subject, int $delegate, string $status = 'active') => $this->db->execute('UPDATE %i SET data_type = %s, subject_edit = %d, delegate_edit = %d, status = %s WHERE public_id = %b', [$this->prefix . 'profile_fields', $type, $subject, $delegate, $status, $birth->to_binary()]);
        foreach ([['date', 1, 0], ['date', 0, 1], ['date', 1, 1], ['text', 0, 0]] as [$type, $subject, $delegate]) {
            $change($type, $subject, $delegate);
            $this->refused(RuntimeException::class, $rule, fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
        }
        $change('date', 0, 0, 'retired');
        $this->refused(RuntimeException::class, $missing, fn() => $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
        $change('date', 0, 0);
        $forms->publish($manager, $this->scope, $form, 1, self::NOW, CorrelationId::generate());
        self::assertSame(1, $this->kernel->get(FormReadService::class)->form($manager, $this->scope, $form)['published']['version']);

        // Every other condition on the profile needs its field as well; a form without one needs nothing.
        $sized = $forms->create($manager, $this->scope, 'shirts', 'Shirts', 'event', self::draft(['key' => 'colour', 'type' => 'text', 'label' => 'Colour', 'required' => false, 'visible_when' => ['schema_version' => 1, 'all' => [['source' => 'profile', 'field' => 'shirt_size', 'operator' => 'in', 'value' => ['S', 'M']], self::AGE]]]), self::NOW, CorrelationId::generate());
        $this->refused(RuntimeException::class, $missing, fn() => $forms->publish($manager, $this->scope, $sized, 1, self::NOW, CorrelationId::generate()));
        $this->field('shirt_size', 'select', ['options' => ['S', 'M', 'L']]);
        $forms->publish($manager, $this->scope, $sized, 1, self::NOW, CorrelationId::generate());
        $plain = $forms->create($manager, $this->scope, 'plain', 'Plain', 'organization', self::draft(['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Date of birth', 'required' => true]), self::NOW, CorrelationId::generate());
        $forms->publish($manager, $this->scope, $plain, 1, self::NOW, CorrelationId::generate());

        // An age rule reads the date of birth of the profile at the start of the event and nothing else.
        $wrong = [
            ['source' => 'registration'] + self::AGE,
            ['field' => 'birthday'] + self::AGE,
            ['context' => 'registration.submitted'] + self::AGE,
            array_diff_key(self::AGE, ['context' => 1]),
            ['value' => '18'] + self::AGE,
            ['value' => 151] + self::AGE,
            ['operator' => 'age_verified_gte_at'] + self::AGE,
        ];
        foreach ($wrong as $condition) {
            $before = $this->state();
            try {
                $forms->save_draft($manager, $this->scope, $plain, 1, self::draft(['key' => 'licence', 'type' => 'text', 'label' => 'Licence', 'required' => false, 'visible_when' => ['schema_version' => 1, 'all' => [$condition]]]), self::NOW, CorrelationId::generate());
                self::fail('Accepted: ' . wp_json_encode($condition));
            } catch (InvalidArgumentException) { self::assertSame($before, $this->state()); }
        }
    }

    /** F3-03, ADR 315: a decision about a form rests on the stored form, not on what the caller says about it. */
    public function test_a_decision_about_a_form_rests_on_the_stored_form(): void {
        $policy = $this->kernel->get(PolicyService::class);
        $forms = $this->kernel->get(FormService::class);
        $reads = $this->kernel->get(FormReadService::class);
        $repository = $this->kernel->get(FormRepository::class);
        $manager = $this->responsible('org_manager');
        $viewer = $this->responsible('viewer');
        [, $person_id] = $this->person('Synthetic Participant');
        $this->outsiders();
        $form = $this->form('summer_camp');
        $foreign = $this->form('summer_camp', null, $this->other);
        $archived = $this->form('old_form');
        $form_id = (int) $repository->find($this->scope, $form)['id'];
        $foreign_id = (int) $repository->find($this->other, $foreign)['id'];
        $archived_id = (int) $repository->find($this->scope, $archived)['id'];
        $this->db->execute('UPDATE %i SET archived_at = %s, status = %s WHERE id = %d', [$this->prefix . 'forms', self::NOW, 'archived', $archived_id]);
        $decide = fn(Actor $actor, PolicyObject $object): array => [$policy->can($actor, 'form.manage', $object)->allowed, $policy->can($actor, 'form.manage', $object)->reason];
        foreach ([$manager, $this->admin] as $actor) {
            self::assertTrue($decide($actor, new PolicyObject($this->scope->id, 'form', $form_id))[0]);
            self::assertSame([false, 'DENY_OBJECT_SCOPE'], $decide($actor, new PolicyObject($this->scope->id, 'form', $foreign_id)), 'A form of the other organization presented as one of this.');
            self::assertSame([false, 'DENY_OBJECT_SCOPE'], $decide($actor, new PolicyObject($this->scope->id, 'form', 987654)), 'No form.');
            self::assertSame([false, 'DENY_OBJECT_SCOPE'], $decide($actor, new PolicyObject($this->scope->id, 'form', $form_id, $person_id)), 'A form has no person.');
            self::assertSame([false, 'DENY_OBJECT_SCOPE'], $decide($actor, new PolicyObject($this->scope->id, 'form', $form_id, null, 9101)), 'A form has no event.');
            self::assertSame([false, 'DENY_ARCHIVED'], $decide($actor, new PolicyObject($this->scope->id, 'form', $archived_id)), 'Archived, although the caller did not say so.');
            self::assertSame([false, 'DENY_ARCHIVED'], $decide($actor, new PolicyObject($this->scope->id, 'form', $form_id, null, null, true)), 'A caller may add a restriction.');
        }
        self::assertSame([false, 'DENY_OBJECT_SCOPE'], $decide($manager, new PolicyObject($this->other->id, 'form', $foreign_id)));
        self::assertTrue($decide($this->admin, new PolicyObject($this->other->id, 'form', $foreign_id))[0]);

        // An archived form is closed for everybody; only who manages forms is told so.
        foreach ([$manager, $this->admin] as $actor) {
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $forms->save_draft($actor, $this->scope, $archived, 1, self::draft(), self::NOW, CorrelationId::generate()));
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $forms->publish($actor, $this->scope, $archived, 1, self::NOW, CorrelationId::generate()));
            $this->refused(RuntimeException::class, 'Form unavailable.', fn() => $forms->publish($actor, $this->scope, PublicId::generate(), 1, self::NOW, CorrelationId::generate()));
            self::assertNull($reads->form($actor, $this->scope, $archived));
            self::assertSame([$form->to_string()], array_column($reads->page($actor, $this->scope)['items'], 'public_id'));
            $this->refused(InvalidArgumentException::class, 'Invalid form page cursor.', fn() => $reads->page($actor, $this->scope, $archived));
        }
        $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->save_draft($viewer, $this->scope, $archived, 1, self::draft(), self::NOW, CorrelationId::generate()));
        $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->publish($viewer, $this->scope, $archived, 1, self::NOW, CorrelationId::generate()));
        // The key of an archived form stays taken: its published versions may still be in use.
        $this->refused(ConflictException::class, 'A form with this key exists.', fn() => $forms->create($manager, $this->scope, 'old_form', 'Again', 'event', self::draft(), self::NOW, CorrelationId::generate()));
    }

    /** F3-13: the list of forms is read in pages of a fixed size, in the organization only. */
    public function test_the_list_of_forms_is_read_in_pages(): void {
        $reads = $this->kernel->get(FormReadService::class);
        $repository = $this->kernel->get(FormRepository::class);
        $manager = $this->responsible('event_manager');
        $expected = [];
        for ($number = 1; $number <= 205; ++$number) {
            $id = PublicId::generate();
            $repository->create($this->scope, $id, $this->admin->user_id, 'form_' . $number, 'Form ' . $number, 'event', self::draft(), self::NOW);
            $expected[] = $id->to_string();
        }
        $foreign = $this->form('form_1', null, $this->other);
        $archived = PublicId::from_string($expected[49]);
        $this->db->execute('UPDATE %i SET archived_at = %s, status = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, 'archived', $archived->to_binary()]);
        unset($expected[49]);
        $expected = array_values($expected);

        $first = $reads->page($manager, $this->scope);
        self::assertCount(100, $first['items']);
        self::assertSame($expected[99], $first['next_cursor']);
        $second = $reads->page($manager, $this->scope, PublicId::from_string($first['next_cursor']));
        self::assertCount(100, $second['items']);
        self::assertSame($expected[199], $second['next_cursor']);
        $third = $reads->page($manager, $this->scope, PublicId::from_string($second['next_cursor']));
        self::assertCount(4, $third['items']);
        self::assertNull($third['next_cursor']);
        self::assertSame($expected, array_column(array_merge($first['items'], $second['items'], $third['items']), 'public_id'), 'Every open form once, in a stable order.');
        // Exactly one page: no cursor that leads to an empty page.
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE organization_id = %d AND form_key IN (%s, %s, %s, %s)', [$this->prefix . 'forms', self::NOW, $this->scope->id, 'form_202', 'form_203', 'form_204', 'form_205']);
        self::assertNull($reads->page($manager, $this->scope, PublicId::from_string($first['next_cursor']))['next_cursor']);

        foreach (['form of another organization' => $foreign, 'archived form' => $archived, 'no form' => PublicId::generate()] as $what => $cursor) {
            $this->refused(InvalidArgumentException::class, 'Invalid form page cursor.', fn() => $reads->page($manager, $this->scope, $cursor));
        }
        self::assertSame([$foreign->to_string()], array_column($reads->page($this->admin, $this->other)['items'], 'public_id'));
        // The storage reads at most 101 rows, at least one, and only rows of the named organization.
        self::assertCount(101, $repository->open_page($this->scope, 0, 5000));
        self::assertSame([$foreign->to_binary()], array_column($repository->open_page($this->other, 0, 500), 'public_id'));
        self::assertSame([$foreign->to_binary()], array_column($repository->open_page($this->other, 0, 0), 'public_id'));
        self::assertSame([], $repository->open_page(new OrgScope(987654), 0, 500));
    }

    /** A second connection to the database, as another request would have it. */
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
     * Second review N-01, ADR 315 no. 15: what a field closes for the person and for a delegate, they do not
     * change through a responsibility of their own. A staff member does not enter the own date of birth.
     */
    public function test_nobody_changes_through_an_own_responsibility_what_the_field_closes_for_them(): void {
        $birth = $this->field('date_of_birth', 'date', ['subject_edit' => false, 'delegate_edit' => false]);
        $note = $this->field('internal_note', 'text', ['sensitivity' => 'internal', 'subject_view' => false, 'subject_edit' => false]);
        $nickname = $this->field('nickname');
        $shirt = $this->field('shirt_size', 'text', ['delegate_view' => true, 'delegate_edit' => true]);
        $links = $this->kernel->get(AccountLinkService::class);
        $own = [];
        foreach (['staff' => $this->responsible('staff'), 'event manager' => $this->responsible('event_manager'), 'org manager' => $this->responsible('org_manager', 'medical')] as $role => $actor) {
            [$person, $person_id] = $this->person('Synthetic ' . $role);
            $links->link($this->admin, $this->scope, $person, $actor->user_id, self::NOW, CorrelationId::generate());
            $this->set($this->admin, $person, $birth, '2014-05-06');
            $this->set($this->admin, $person, $note, 'entered by somebody else');
            $own[$role] = [$actor, $person];
        }
        foreach ($own as $role => [$actor, $person]) {
            $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $person, $birth, '2000-01-01'));
            $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $person, $note, 'my own note'));
            // What the person may change, the person changes; and a responsibility still shows what it showed.
            $this->set($actor, $person, $nickname, 'Me');
            self::assertSame(['date_of_birth' => '2014-05-06', 'internal_note' => 'entered by somebody else', 'nickname' => 'Me', 'shirt_size' => null], $this->profile($actor, $person), $role);
        }
        // A colleague enters it, in both directions.
        $this->set($own['staff'][0], $own['event manager'][1], $birth, '1999-12-31');
        $this->set($own['event manager'][0], $own['staff'][1], $birth, '2001-02-03');
        self::assertSame('2001-02-03', $this->profile($this->admin, $own['staff'][1])['date_of_birth']);

        // The same for a delegate: a staff member who is the parent does not enter the date of birth of the own child.
        [$child] = $this->person('Synthetic Child');
        $this->set($this->admin, $child, $birth, '2014-05-06');
        $parent = $own['staff'][0];
        $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $parent->user_id, $child, 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($parent, $child, $birth, '2000-01-01'));
        // For the own child the settings of the field for delegates count, not the own role.
        $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($parent, $child, $nickname, 'Kid'));
        $this->set($parent, $child, $shirt, 'S');
        $this->set($own['event manager'][0], $child, $nickname, 'Kid');
        $this->set($own['event manager'][0], $child, $birth, '2014-05-07');
        self::assertSame('2014-05-07', $this->profile($parent, $child)['date_of_birth']);

        // A website with one responsible person stays workable: the administrator of the website is exempt.
        [$admin_person] = $this->person('Synthetic Administrator');
        $links->link($this->admin, $this->scope, $admin_person, $this->admin->user_id, self::NOW, CorrelationId::generate());
        $this->set($this->admin, $admin_person, $birth, '1990-01-01');
        self::assertSame('1990-01-01', $this->profile($this->admin, $admin_person)['date_of_birth']);
    }

    /** Second review N-02: a date of birth is a day somebody alive can have been born on. */
    public function test_a_date_of_birth_has_to_be_plausible(): void {
        $birth = $this->field('date_of_birth', 'date', ['subject_edit' => false, 'delegate_edit' => false]);
        $founded = $this->field('club_founded_on', 'date');
        [$person] = $this->person('Synthetic Participant');
        $this->set($this->admin, $person, $birth, '2014-05-06');
        // NOW is 2 January 2030.
        foreach (['0014-05-06', '0000-01-01', '0999-12-31'] as $date) {
            $this->refused(InvalidArgumentException::class, 'Invalid calendar date.', fn() => $this->set($this->admin, $person, $birth, $date));
        }
        foreach (['1014-05-06', '1879-12-31', '1880-01-01', '2030-01-04', '2031-01-01', '9999-12-31'] as $date) {
            $this->refused(InvalidArgumentException::class, 'The date of birth is not plausible.', fn() => $this->set($this->admin, $person, $birth, $date));
        }
        self::assertSame('2014-05-06', $this->profile($this->admin, $person)['date_of_birth']);
        foreach (['1880-01-02', '2030-01-02', '2030-01-03'] as $date) {
            $this->set($this->admin, $person, $birth, $date);
            self::assertSame($date, $this->profile($this->admin, $person)['date_of_birth']);
        }
        $this->set($this->admin, $person, $birth, null);
        self::assertNull($this->profile($this->admin, $person)['date_of_birth']);
        // Any other date may lie far back or ahead; only years the database does not promise to keep are refused.
        foreach (['1000-01-01', '1700-06-15', '2999-12-31'] as $date) {
            $this->set($this->admin, $person, $founded, $date);
            self::assertSame($date, $this->profile($this->admin, $person)['club_founded_on']);
        }
        $this->refused(InvalidArgumentException::class, 'Invalid calendar date.', fn() => $this->set($this->admin, $person, $founded, '0999-12-31'));
    }

    /** Second review N-04, ADR 315 no. 8: an archived organization is still managed, but gets nothing new. */
    public function test_an_archived_organization_gets_no_new_fields_or_forms(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $forms = $this->kernel->get(FormService::class);
        $manager = $this->responsible('org_manager', 'medical', 0, $this->other);
        $outsider = $this->responsible('org_manager', 'medical');
        $field = $this->field('nickname', 'text', [], $this->other);
        $form = $this->form('summer_camp', null, $this->other);
        [$person] = $this->person('Synthetic Participant', $this->other);
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $this->other->id]);
        $definition = ['key' => 'new_field', 'type' => 'text', 'label' => 'New'];
        foreach ([$manager, $this->admin] as $actor) {
            $this->refused(RuntimeException::class, 'The organization is not active.', fn() => $profiles->define($actor, $this->other, $definition, self::NOW, CorrelationId::generate()));
            $this->refused(RuntimeException::class, 'The organization is not active.', fn() => $profiles->define($actor, $this->other, ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Born', 'subject_edit' => false, 'delegate_edit' => false], self::NOW, CorrelationId::generate()));
            $this->refused(AccessDeniedException::class, 'Profile field edit denied.', fn() => $this->set($actor, $person, $field, 'x', $this->other));
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->create($actor, $this->other, 'new_form', 'New', 'event', self::draft(), self::NOW, CorrelationId::generate()));
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->save_draft($actor, $this->other, $form, 1, self::draft(), self::NOW, CorrelationId::generate()));
            $this->refused(AccessDeniedException::class, 'Form access denied.', fn() => $forms->publish($actor, $this->other, $form, 1, self::NOW, CorrelationId::generate()));
        }
        // Who does not manage the organization learns nothing about its state.
        $this->refused(AccessDeniedException::class, 'Profile definition denied.', fn() => $profiles->define($outsider, $this->other, $definition, self::NOW, CorrelationId::generate()));
        // Back in use, it takes new fields again.
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'active', $this->other->id]);
        $profiles->define($manager, $this->other, $definition, self::NOW, CorrelationId::generate());
    }

    /** Second review N-06: two requests take the same key at the same moment; the later one is told so. */
    public function test_a_key_taken_at_the_same_moment_is_a_conflict(): void {
        $second = $this->second_connection();
        $filter = $this->before_statement('INSERT INTO `' . $this->prefix . 'profile_fields`', function () use ($second): void {
            self::assertSame(1, $second->query($second->prepare('INSERT INTO %i (public_id, organization_id, field_key, data_type, label, sensitivity, settings_json, status, created_at, updated_at) VALUES (UNHEX(%s), %d, %s, %s, %s, %s, %s, %s, %s, %s)',
                $this->prefix . 'profile_fields', bin2hex(random_bytes(16)), $this->scope->id, 'nickname', 'text', 'Taken', 'personal', '{"options":[]}', 'active', self::NOW, self::NOW)), $second->last_error);
        });
        try {
            $this->kernel->get(ProfileService::class)->define($this->admin, $this->scope, ['key' => 'nickname', 'type' => 'text', 'label' => 'Nickname'], self::NOW, CorrelationId::generate());
            self::fail('The second field with the same key was accepted.');
        } catch (ConflictException $error) {
            self::assertSame('A profile field with this key exists.', $error->getMessage());
        } finally { remove_filter('query', $filter); }
        self::assertSame([['label' => 'Taken']], $this->db->rows('SELECT label FROM %i WHERE organization_id = %d AND field_key = %s', [$this->prefix . 'profile_fields', $this->scope->id, 'nickname']));
        self::assertSame([], $this->audit('profile.field_created'));

        $filter = $this->before_statement('INSERT INTO `' . $this->prefix . 'forms`', function () use ($second): void {
            self::assertSame(1, $second->query($second->prepare('INSERT INTO %i (public_id, organization_id, form_key, title, context, status, draft_schema_json, draft_revision, created_by_user_id, created_at, updated_at) VALUES (UNHEX(%s), %d, %s, %s, %s, %s, %s, %d, %d, %s, %s)',
                $this->prefix . 'forms', bin2hex(random_bytes(16)), $this->scope->id, 'summer_camp', 'Taken', 'event', 'draft', '{}', 1, $this->admin->user_id, self::NOW, self::NOW)), $second->last_error);
        });
        try {
            $this->form('summer_camp');
            self::fail('The second form with the same key was accepted.');
        } catch (ConflictException $error) {
            self::assertSame('A form with this key exists.', $error->getMessage());
        } finally { remove_filter('query', $filter); }
        self::assertSame([['title' => 'Taken']], $this->db->rows('SELECT title FROM %i WHERE organization_id = %d AND form_key = %s', [$this->prefix . 'forms', $this->scope->id, 'summer_camp']));
        self::assertSame([], $this->audit('form.created'));
        $second->close();
    }

    /**
     * Second review N-12: while a draft is saved, a version is published or a value is replaced, no other
     * request changes the same form, person or field in between.
     */
    public function test_a_change_holds_its_rows_until_it_is_done(): void {
        $forms = $this->kernel->get(FormService::class);
        $second = $this->second_connection();
        $form = $this->form('summer_camp');
        $blocked = [];
        $try = function (string $what, string $sql) use ($second, &$blocked): void {
            // The plugin asks the driver to throw while its own statement runs; that holds for this connection too.
            try {
                $result = $second->query($sql);
                $blocked[$what] = false === $result && str_contains($second->last_error, 'Lock wait timeout');
            } catch (\mysqli_sql_exception $error) {
                $blocked[$what] = 1205 === $error->getCode();
            }
        };
        $touch_form = $second->prepare('UPDATE %i SET title = %s WHERE organization_id = %d AND form_key = %s', $this->prefix . 'forms', 'Changed in between', $this->scope->id, 'summer_camp');

        $filter = $this->before_statement('UPDATE `' . $this->prefix . 'forms` SET draft_schema_json', fn() => $try('saving a draft', $touch_form));
        $forms->save_draft($this->admin, $this->scope, $form, 1, self::draft(), self::NOW, CorrelationId::generate());
        remove_filter('query', $filter);
        $filter = $this->before_statement('INSERT INTO `' . $this->prefix . 'form_versions`', fn() => $try('publishing', $touch_form));
        $forms->publish($this->admin, $this->scope, $form, 2, self::NOW, CorrelationId::generate());
        remove_filter('query', $filter);

        $field = $this->field('nickname');
        [$person, $person_id] = $this->person('Synthetic Participant');
        $filter = $this->before_statement('DELETE FROM `' . $this->prefix . 'profile_values`', fn() => $try('replacing a value', $second->prepare('UPDATE %i SET display_name = %s WHERE id = %d', $this->prefix . 'persons', 'Changed in between', $person_id)));
        $this->set($this->admin, $person, $field, 'Sam');
        remove_filter('query', $filter);

        self::assertSame(['saving a draft' => true, 'publishing' => true, 'replacing a value' => true], $blocked, 'Another request got in between.');
        $stored = $this->kernel->get(FormRepository::class)->find($this->scope, $form);
        self::assertSame(['Synthetic summer_camp', 2, 'published'], [$stored['title'], (int) $stored['draft_revision'], $stored['status']]);
        self::assertSame('Synthetic Participant', $this->kernel->get(PersonRepository::class)->find($this->scope, $person)['display_name']);
        // Afterwards the rows are free again.
        self::assertSame(1, $second->query($touch_form), $second->last_error);
        $second->close();
    }
}
