<?php
namespace UOP\Tests\Integration;

use RuntimeException;
use Throwable;
use UOP\Application\Consent\ConsentService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, PersonService};
use UOP\Application\Policy\{Actor, FieldDefinition, PolicyObject, PolicyService};
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{ConsentReadService, ProfileFieldReadService};
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId};
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Profiles\FieldRules;
use UOP\Infrastructure\Database\{FormRepository, Installer, ProfileFieldRow, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{Catalog, ConsentScreen, EventPostType, FieldScreen};

/**
 * Roadmap package 0.3-E on the booted plugin: profile fields and consent texts are managed through their pages,
 * with WordPress roles, a second organization and a real database (evaluation findings M3-01, M5-01 and F5-12,
 * ADR 320). Synthetic data only.
 */
final class FieldsConsentsTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private const TEXT = 'Synthetic consent text, first wording.';
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private FieldScreen $fields;
    private ConsentScreen $consents;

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
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_type = %s", EventPostType::TYPE));
        wp_cache_flush();
        // WordPress does these two steps when it loads the plugin; the tests start it without WordPress. The German texts need them.
        wp_register_plugin_realpath(WP_PLUGIN_DIR . '/uop-core/uop-core.php');
        include_once WP_PLUGIN_DIR . '/uop-core/uop-core.php';
        add_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', self::NOW, self::NOW]);
        $this->other = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->admin = new Actor($this->account('administrator'));
        $this->fields = $this->kernel->get(FieldScreen::class);
        $this->consents = $this->kernel->get(ConsentScreen::class);
    }

    protected function tearDown(): void {
        wp_set_current_user(0);
        remove_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        remove_all_filters('wp_die_handler');
        remove_all_filters('wp_redirect');
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        Bootstrap::deactivate();
    }

    /** @return array{cost: int} The test accounts never log in; a cheap password hash keeps creating them fast. */
    public static function cheap_hash(): array {
        return ['cost' => 4];
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_f_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'f_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, string $ceiling = 'personal', ?OrgScope $scope = null): int {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, 'organization', 0, $ceiling, self::NOW, CorrelationId::generate());
        return $id;
    }

    /** One step of the page "Profile fields" as an account. @return array{notice: string, field: string} */
    private function field_step(int $account, string $field, string $step, array $more = []): array {
        return $this->fields->process($account, ['field' => $field, 'step' => $step] + array_map('strval', $more));
    }

    /** What the form for a new field sends when nothing but key and label is filled in. */
    private static function entry(string $key, array $more = []): array {
        return $more + ['key' => $key, 'type' => 'text', 'label' => 'Synthetic ' . $key, 'sensitivity' => 'personal', 'subject' => 'default', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
    }

    /** A field defined through the page. */
    private function field(int $account, string $key, array $more = []): string {
        $answer = $this->field_step($account, '', 'define', self::entry($key, $more));
        self::assertSame('defined', $answer['notice'], $key);
        return $answer['field'];
    }

    /** One step of the page "Consent texts" as an account. @return array{notice: string, consent: string} */
    private function consent_step(int $account, string $consent, string $step, array $more = []): array {
        return $this->consents->process($account, ['consent' => $consent, 'step' => $step] + array_map('strval', $more));
    }

    /** A page as an account sees it. */
    private function page(FieldScreen|ConsentScreen $screen, int $account, array $query = []): string {
        wp_set_current_user($account);
        $_GET = array_map('strval', $query);
        ob_start();
        try { $screen->render(); } finally { $html = (string) ob_get_clean(); $_GET = []; wp_set_current_user(0); }
        return $html;
    }

    /** @return array<string, mixed> The stored row of a field. */
    private function row(string $field, ?OrgScope $scope = null): array {
        return $this->db->rows('SELECT * FROM %i WHERE organization_id = %d AND public_id = %b', [$this->prefix . 'profile_fields', ($scope ?? $this->scope)->id, PublicId::from_string($field)->to_binary()])[0] ?? [];
    }

    /** The state a form of a field sends back. */
    private function state_of(string $field): string {
        return (string) $this->kernel->get(ProfileFieldReadService::class)->field($this->admin, $this->scope, PublicId::from_string($field))['state'];
    }

    /** @return list<array{version: int, content: string, hash: string}> The stored versions of a consent text, oldest first. */
    private function versions(string $consent): array {
        $rows = $this->db->rows('SELECT v.version, v.content, v.document_hash FROM %i v INNER JOIN %i d ON d.id = v.definition_id WHERE d.public_id = %b ORDER BY v.version ASC', [$this->prefix . 'consent_versions', $this->prefix . 'consent_definitions', PublicId::from_string($consent)->to_binary()]);
        return array_map(static fn(array $row): array => ['version' => (int) $row['version'], 'content' => (string) $row['content'], 'hash' => bin2hex((string) $row['document_hash'])], $rows);
    }

    private function status_of(string $consent): string {
        return (string) $this->db->rows('SELECT status FROM %i WHERE public_id = %b', [$this->prefix . 'consent_definitions', PublicId::from_string($consent)->to_binary()])[0]['status'];
    }

    /** @return list<array<string, mixed>> */
    private function audit(string $action): array {
        $rows = $this->db->rows('SELECT actor_user_id, data_json FROM %i WHERE organization_id = %d AND action = %s ORDER BY id ASC', [$this->prefix . 'audit_log', $this->scope->id, $action]);
        return array_map(static fn(array $row): array => ['actor' => (int) $row['actor_user_id']] + (array) json_decode((string) $row['data_json'], true), $rows);
    }

    /** Everything a refused step may not change. */
    private function state(): string {
        $state = [];
        foreach (['profile_fields', 'profile_values', 'consent_definitions', 'consent_versions', 'forms', 'form_versions', 'audit_log', 'domain_events'] as $table) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY id ASC', [$this->prefix . $table]);
        }
        return md5(serialize($state));
    }

    /** What a service answered, as text. */
    private function answer(callable $call): string {
        try { $call(); } catch (Throwable $error) { return (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage(); }
        return 'done';
    }

    /**
     * ADR 320 no. 4 and 5: lists of fields and consent texts are read whole, so an organization has a highest
     * number of each, archived ones included. What another organization has does not count, the last one that
     * fits is still listed and opened, and the one after it is refused with a message of its own.
     */
    public function test_an_organization_has_a_highest_number_of_fields_and_consent_texts(): void {
        $manager = $this->responsible('org_manager');
        // Stored directly up to one below the highest number, every third one archived; the other organization is full.
        foreach ([[$this->scope->id, ProfileService::MAX_FIELDS - 1], [$this->other->id, ProfileService::MAX_FIELDS]] as [$organization, $count]) {
            for ($number = 0; $number < $count; ++$number) {
                $this->db->execute('INSERT INTO %i (public_id, organization_id, field_key, data_type, label, sensitivity, settings_json, status, created_at, updated_at) VALUES (%b, %d, %s, %s, %s, %s, %s, %s, %s, %s)',
                    [$this->prefix . 'profile_fields', PublicId::generate()->to_binary(), $organization, sprintf('filler_%03d', $number), 'text', 'Synthetic filler', 'personal', '{"options":[]}', 0 === $number % 3 ? 'archived' : 'active', self::NOW, self::NOW]);
            }
        }
        foreach ([[$this->scope->id, ConsentService::MAX_CONSENTS - 1], [$this->other->id, ConsentService::MAX_CONSENTS]] as [$organization, $count]) {
            for ($number = 0; $number < $count; ++$number) {
                $this->db->execute('INSERT INTO %i (public_id, organization_id, consent_key, title, status, created_at, updated_at) VALUES (%b, %d, %s, %s, %s, %s, %s)',
                    [$this->prefix . 'consent_definitions', PublicId::generate()->to_binary(), $organization, sprintf('filler_%03d', $number), 'Synthetic filler', 0 === $number % 3 ? 'archived' : 'draft', self::NOW, self::NOW]);
            }
        }
        $actor = new Actor($manager);

        // The key sorts behind every other one: the last field is the last row of the list.
        $last = $this->field($manager, 'zz_last');
        $listed = $this->kernel->get(ProfileFieldReadService::class)->fields($actor, $this->scope);
        self::assertCount(ProfileService::MAX_FIELDS, $listed);
        self::assertSame($last, end($listed)['public_id']);
        self::assertStringContainsString('zz_last', $this->page($this->fields, $manager));
        self::assertStringContainsString('zz_last', $this->page($this->fields, $manager, ['field' => $last]));
        $before = $this->state();
        self::assertSame(['notice' => 'limit', 'field' => ''], $this->field_step($manager, '', 'define', self::entry('one_too_many')));
        self::assertSame('ConflictException: The organization has the highest number of profile fields.', $this->answer(fn() => $this->kernel->get(ProfileService::class)->define($this->admin, $this->scope, ['key' => 'one_too_many', 'type' => 'text', 'label' => 'Synthetic'], self::NOW, CorrelationId::generate())));
        // A key that is taken is told first: the number says nothing new to who repeats a request.
        self::assertSame(['notice' => 'key_taken', 'field' => ''], $this->field_step($manager, '', 'define', self::entry('zz_last')));
        self::assertSame($before, $this->state(), 'A refused field was stored.');
        // What is there is still changed, archived and restored.
        self::assertSame('saved', $this->field_step($manager, $last, 'change', ['state' => $this->state_of($last)] + self::entry('zz_last', ['label' => 'Synthetic last', 'subject' => 'both']))['notice']);
        self::assertSame('archived', $this->field_step($manager, $last, 'archive')['notice']);
        self::assertSame(['notice' => 'limit', 'field' => ''], $this->field_step($manager, '', 'define', self::entry('one_too_many')), 'An archived field counts.');

        $created = $this->consent_step($manager, '', 'create', ['key' => 'zz_last', 'title' => 'Synthetic last']);
        self::assertSame('created', $created['notice']);
        $named = $this->kernel->get(ConsentReadService::class)->definitions($actor, $this->scope);
        self::assertCount(ConsentService::MAX_CONSENTS, $named);
        self::assertSame($created['consent'], end($named)['public_id']);
        self::assertStringContainsString('zz_last', $this->page($this->consents, $manager));
        $before = $this->state();
        self::assertSame(['notice' => 'limit', 'consent' => ''], $this->consent_step($manager, '', 'create', ['key' => 'one_too_many', 'title' => 'Synthetic']));
        self::assertSame(['notice' => 'key_taken', 'consent' => ''], $this->consent_step($manager, '', 'create', ['key' => 'zz_last', 'title' => 'Synthetic']));
        self::assertSame($before, $this->state(), 'A refused consent text was stored.');
        self::assertSame('published', $this->consent_step($manager, $created['consent'], 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        self::assertSame('archived', $this->consent_step($manager, $created['consent'], 'archive')['notice']);
        self::assertSame(['notice' => 'limit', 'consent' => ''], $this->consent_step($manager, '', 'create', ['key' => 'one_too_many', 'title' => 'Synthetic']), 'An archived consent text counts.');
        // German notices exist for both.
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('Die Organisation hat 500 Profilfelder', $this->page($this->fields, $manager, ['uop_notice' => 'limit']));
        self::assertStringContainsString('Die Organisation hat 200 Einwilligungstexte', $this->page($this->consents, $manager, ['uop_notice' => 'limit']));
    }

    /**
     * The check of the roadmap for 0.3.0, as far as it concerns profile fields: an org manager who is no
     * administrator of the website defines fields, changes and archives them.
     */
    public function test_an_org_manager_defines_changes_and_archives_profile_fields(): void {
        $manager = $this->responsible('org_manager', 'medical');
        self::assertFalse(user_can($manager, 'manage_options'));
        $empty = $this->page($this->fields, $manager);
        foreach (['<h1>Profile fields</h1>', 'No profile field has been defined yet.', '>Add a profile field</h2>', '>Prepared fields</h2>', 'template=allergies'] as $expected) self::assertStringContainsString($expected, $empty);

        $phone = $this->field($manager, 'phone', ['type' => 'phone', 'label' => 'Phone', 'subject' => 'both', 'delegate' => 'view', 'purpose' => 'Reaching the person']);
        $row = $this->row($phone);
        self::assertSame(['phone', 'phone', 'Phone', 'personal', '1', '1', '1', '0', 'Reaching the person', 'active'], array_map('strval', [$row['field_key'], $row['data_type'], $row['label'], $row['sensitivity'], $row['subject_view'], $row['subject_edit'], $row['delegate_view'], $row['delegate_edit'], $row['privacy_purpose'], $row['status']]));
        $diet = $this->field($manager, 'diet', ['type' => 'select', 'sensitivity' => 'sensitive', 'options' => "None\r\n  Vegetarian  \n\nVegan"]);
        self::assertSame(['None', 'Vegetarian', 'Vegan'], ProfileFieldRow::definition($this->row($diet))['options'], 'One option per line, without blank space and empty lines.');
        self::assertSame([['actor' => $manager, 'field_key' => 'phone'], ['actor' => $manager, 'field_key' => 'diet']], $this->audit('profile.field_created'));

        $list = $this->page($this->fields, $manager, ['uop_notice' => 'defined']);
        foreach (['notice-success', '>Phone</a>', '<code>phone</code>', '<td>Phone number</td>', '<td>Sensitive</td>', '<td>Sees and changes</td>', '<td>Sees only</td>', '<td>Neither sees nor changes</td>'] as $expected) self::assertStringContainsString($expected, $list);
        self::assertStringNotContainsString('template=phone', $list, 'A prepared field whose key is taken is not offered.');
        self::assertStringNotContainsString('template=diet', $list);

        // Change: what is not named in the form of the page stays; key and type are not part of the form.
        $page = $this->page($this->fields, $manager, ['field' => $diet]);
        foreach (['<h2>Synthetic diet</h2>', '<code>diet</code>', 'name="state" value="' . $this->state_of($diet) . '"', ">None\nVegetarian\nVegan</textarea>", '>Save the profile field</button>', '>Archive the profile field</button>'] as $expected) self::assertStringContainsString($expected, $page);
        self::assertStringNotContainsString('name="key"', $page);
        self::assertStringNotContainsString('As the protection level says', $page, 'A field that exists has its settings.');
        $change = ['state' => $this->state_of($diet), 'label' => 'Diet', 'sensitivity' => 'sensitive', 'subject' => 'both', 'delegate' => 'both', 'purpose' => 'Catering', 'note' => "Consent of the person.\nSee the form.", 'retention' => 'event_end', 'options' => "Vegan\nNone\nVegetarian\nHalal"];
        $stale = $change['state'];
        self::assertSame(['notice' => 'saved', 'field' => $diet], $this->field_step($manager, $diet, 'change', $change));
        $row = $this->row($diet);
        self::assertSame(['Diet', 'sensitive', '1', '1', '1', '1', 'Catering', "Consent of the person.\nSee the form.", 'event_end', 'select', 'diet'], array_map('strval', [$row['label'], $row['sensitivity'], $row['subject_view'], $row['subject_edit'], $row['delegate_view'], $row['delegate_edit'], $row['privacy_purpose'], $row['lawful_basis_note'], $row['retention_class'], $row['data_type'], $row['field_key']]));
        self::assertSame(['Vegan', 'None', 'Vegetarian', 'Halal'], ProfileFieldRow::definition($row)['options']);
        self::assertSame([['actor' => $manager, 'field_key' => 'diet', 'previous_sensitivity' => 'sensitive', 'sensitivity' => 'sensitive']], $this->audit('profile.field_changed'));
        // The same form again: somebody changed the field since, and it was this account.
        $before = $this->state();
        self::assertSame('stale', $this->field_step($manager, $diet, 'change', $change)['notice']);
        self::assertSame('unchanged', $this->field_step($manager, $diet, 'change', ['state' => $this->state_of($diet)] + $change)['notice']);
        self::assertNotSame($stale, $this->state_of($diet));
        // An option that exists stays; key and type do not change through the service either.
        self::assertSame('option_removed', $this->field_step($manager, $diet, 'change', ['state' => $this->state_of($diet), 'options' => "Vegan\nNone\nVegetarian"] + $change)['notice']);
        $profiles = $this->kernel->get(ProfileService::class);
        foreach (['key' => 'other', 'type' => 'text', 'status' => 'archived', 'id' => 1] as $name => $value) {
            self::assertSame('InvalidArgumentException: Key and type of a profile field do not change.', $this->answer(fn() => $profiles->change(new Actor($manager), $this->scope, PublicId::from_string($diet), $this->state_of($diet), [$name => $value], self::NOW, CorrelationId::generate())), $name);
        }
        self::assertSame($before, $this->state());

        // Archive: no new answers, the stored ones stay; back into use.
        $person = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, 'Synthetic Person', null, self::NOW, CorrelationId::generate());
        $profiles->replace_value($this->admin, $this->scope, $person, PublicId::from_string($diet), 'Vegan', self::NOW, CorrelationId::generate());
        self::assertSame(['notice' => 'archived', 'field' => $diet], $this->field_step($manager, $diet, 'archive'));
        self::assertSame('unchanged', $this->field_step($manager, $diet, 'archive')['notice']);
        self::assertSame('archived', $this->row($diet)['status']);
        self::assertSame('RuntimeException: Profile field unavailable.', $this->answer(fn() => $profiles->replace_value($this->admin, $this->scope, $person, PublicId::from_string($diet), 'None', self::NOW, CorrelationId::generate())));
        self::assertSame('unavailable', $this->field_step($manager, $diet, 'change', ['state' => $this->state_of($diet)] + $change)['notice'], 'An archived field is not changed.');
        self::assertCount(1, $this->db->rows('SELECT id FROM %i WHERE value_string = %s', [$this->prefix . 'profile_values', 'Vegan']), 'The answer stored before stays.');
        $archived = $this->page($this->fields, $manager, ['field' => $diet]);
        self::assertStringContainsString('This field is archived.', $archived);
        self::assertStringContainsString('>Take the profile field back into use</button>', $archived);
        self::assertStringNotContainsString('>Save the profile field</button>', $archived);
        self::assertStringContainsString('<td>Archived</td>', $this->page($this->fields, $manager));
        self::assertStringNotContainsString('template=diet', $this->page($this->fields, $manager), 'The key of an archived field stays taken.');
        self::assertSame('key_taken', $this->field_step($manager, '', 'define', self::entry('diet'))['notice']);
        self::assertSame(['notice' => 'restored', 'field' => $diet], $this->field_step($manager, $diet, 'restore'));
        self::assertSame('unchanged', $this->field_step($manager, $diet, 'restore')['notice']);
        self::assertSame('done', $this->answer(fn() => $profiles->replace_value($this->admin, $this->scope, $person, PublicId::from_string($diet), 'None', self::NOW, CorrelationId::generate())));
        self::assertSame([['actor' => $manager, 'field_key' => 'diet']], $this->audit('profile.field_archived'));
        self::assertSame([['actor' => $manager, 'field_key' => 'diet']], $this->audit('profile.field_restored'));
        // Every change left an event for the queue.
        $events = array_column($this->db->rows('SELECT event_name FROM %i WHERE aggregate_type = %s ORDER BY id ASC', [$this->prefix . 'domain_events', 'profile_field']), 'event_name');
        self::assertSame(['profile.field_created', 'profile.field_created', 'profile.field_changed', 'profile.field_archived', 'profile.field_restored'], $events);
    }

    /** Who does not manage the whole organization defines and changes nothing, and learns nothing about a field of another organization. */
    public function test_who_does_not_manage_the_organization_changes_no_field(): void {
        $field = $this->field($this->admin->user_id, 'phone');
        $foreign = $this->kernel->get(ProfileService::class)->define($this->admin, $this->other, ['key' => 'phone', 'type' => 'text', 'label' => 'Foreign'], self::NOW, CorrelationId::generate())->to_string();
        $change = ['state' => $this->state_of($field), 'label' => 'Changed', 'sensitivity' => 'public', 'subject' => 'none', 'delegate' => 'none'];
        $event_manager = $this->responsible('event_manager');
        $own_manager = $this->responsible('org_manager', 'medical');
        $accounts = [
            'viewer' => $this->responsible('viewer'),
            'staff' => $this->responsible('staff'),
            'participant' => $this->account('uop_participant'),
            'no role' => $this->account(),
            'role without responsibility' => $this->account('uop_org_manager'),
            'manager of the other organization' => $this->responsible('org_manager', 'medical', $this->other),
            'nobody' => 0,
        ];
        $before = $this->state();
        foreach ($accounts as $who => $account) {
            self::assertSame('denied', $this->field_step($account, '', 'define', self::entry('new_' . $account))['notice'], $who);
            foreach (['change', 'archive', 'restore', 'anything'] as $step) {
                foreach ([$field, $foreign, PublicId::generate()->to_string(), 'no-id', ''] as $target) {
                    self::assertSame(['notice' => 'unavailable', 'field' => ''], $this->field_step($account, $target, $step, $change), "$who, $step");
                }
            }
            $page = $this->page($this->fields, $account) . $this->page($this->fields, $account, ['field' => $field]);
            self::assertStringNotContainsString('<form', $page, $who);
            self::assertStringNotContainsString('Synthetic phone', $page, $who);
            self::assertNull($this->kernel->get(ProfileFieldReadService::class)->fields(new Actor($account), $this->scope), $who);
        }
        // Who manages forms reads the definitions, a form asks for them, and changes none.
        self::assertCount(1, (array) $this->kernel->get(ProfileFieldReadService::class)->fields(new Actor($event_manager), $this->scope));
        self::assertSame('denied', $this->field_step($event_manager, '', 'define', self::entry('more'))['notice']);
        foreach (['change', 'archive', 'restore'] as $step) self::assertSame(['notice' => 'denied', 'field' => $field], $this->field_step($event_manager, $field, $step, $change), $step);
        self::assertSame('unavailable', $this->field_step($event_manager, $foreign, 'archive')['notice']);
        $page = $this->page($this->fields, $event_manager) . $this->page($this->fields, $event_manager, ['field' => $field]);
        self::assertStringNotContainsString('<form', $page);
        self::assertStringContainsString('You cannot change it.', $page);
        // The manager of this organization and the administrator get the same answer for a field of the other organization as for none.
        foreach ([$own_manager, $this->admin->user_id] as $account) {
            foreach (['change', 'archive', 'restore'] as $step) self::assertSame(['notice' => 'unavailable', 'field' => ''], $this->field_step($account, $foreign, $step, $change));
            self::assertStringContainsString('This profile field is not available.', $this->page($this->fields, $account, ['field' => $foreign]));
            self::assertStringNotContainsString('Foreign', $this->page($this->fields, $account));
        }
        self::assertSame($before, $this->state());
        self::assertSame('Foreign', $this->row($foreign, $this->other)['label']);
    }

    /**
     * ADR 320 no. 2: who defines a field decides who reads its answers. Nobody gives a field a protection level
     * the own responsibility does not reach, and nobody changes, lowers or archives a field above the own level.
     */
    public function test_a_field_is_changed_only_by_who_reaches_its_protection_level(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $reading = $this->kernel->get(ProfileFieldReadService::class);
        $allergies = $this->field($this->admin->user_id, 'allergies', ['type' => 'textarea', 'sensitivity' => 'medical']);
        $address = $this->field($this->admin->user_id, 'address', ['type' => 'textarea']);
        $note = $this->field($this->admin->user_id, 'note', ['sensitivity' => 'internal']);
        $kept = fn(): array => [$this->row($allergies), $this->row($address), $this->row($note), count($this->audit('profile.field_changed')), count($this->audit('profile.field_archived'))];
        $before = $kept();
        foreach (['internal' => ['public', 'internal'], 'personal' => ['public', 'internal', 'personal'], 'sensitive' => ['public', 'internal', 'personal', 'sensitive'], 'medical' => ['public', 'internal', 'personal', 'sensitive', 'medical']] as $ceiling => $reach) {
            $manager = $this->responsible('org_manager', $ceiling);
            self::assertSame($reach, $reading->reach(new Actor($manager), $this->scope), $ceiling);
            $list = $this->page($this->fields, $manager);
            foreach (['public', 'internal', 'personal', 'sensitive', 'medical'] as $level) {
                $offered = str_contains($list, '<option value="' . $level . '"');
                self::assertSame(in_array($level, $reach, true), $offered, "$ceiling is offered $level");
                $expected = in_array($level, $reach, true) ? 'defined' : 'reach';
                $answer = $this->field_step($manager, '', 'define', self::entry('f_' . $ceiling . '_' . $level, ['sensitivity' => $level]));
                self::assertSame($expected, $answer['notice'], "$ceiling defines $level");
                if ('defined' === $expected) $this->db->execute('DELETE FROM %i WHERE public_id = %b', [$this->prefix . 'profile_fields', PublicId::from_string($answer['field'])->to_binary()]);
            }
            if ('medical' === $ceiling) continue;
            // The medical field: not changed, not lowered, not archived, whatever the form says.
            $state = $this->state_of($allergies);
            foreach ([['sensitivity' => 'medical', 'label' => 'Renamed'], ['sensitivity' => 'public'], ['sensitivity' => $ceiling], ['sensitivity' => 'medical', 'subject' => 'both', 'delegate' => 'both']] as $form) {
                self::assertSame(['notice' => 'reach', 'field' => $allergies], $this->field_step($manager, $allergies, 'change', $form + ['state' => $state, 'label' => 'Synthetic allergies', 'subject' => 'both', 'delegate' => 'none', 'options' => '']), $ceiling);
            }
            self::assertSame('reach', $this->field_step($manager, $allergies, 'change', ['state' => 'stale', 'label' => 'Renamed', 'sensitivity' => 'public', 'subject' => 'both', 'delegate' => 'none'])['notice'], 'The own level is asked before the state of the field: nothing is learned by trying.');
            self::assertSame('reach', $this->field_step($manager, $allergies, 'archive')['notice']);
            self::assertSame('AccessDeniedException: Profile definition beyond the own protection level.', $this->answer(fn() => $profiles->change(new Actor($manager), $this->scope, PublicId::from_string($allergies), $state, ['sensitivity' => 'public'], self::NOW, CorrelationId::generate())));
            self::assertSame('AccessDeniedException: Profile definition beyond the own protection level.', $this->answer(fn() => $profiles->archive(new Actor($manager), $this->scope, PublicId::from_string($allergies), true, self::NOW, CorrelationId::generate())));
            $page = $this->page($this->fields, $manager, ['field' => $allergies]);
            self::assertStringContainsString('Your responsibility does not reach the protection level of this field. You cannot change it.', $page);
            self::assertStringNotContainsString('<form', $page);
            self::assertFalse($reading->field(new Actor($manager), $this->scope, PublicId::from_string($allergies))['may_change']);
            // A field within reach is not raised above the own level either: the account could not take that back.
            $within = 'internal' === $ceiling ? $note : $address;
            self::assertSame('reach', $this->field_step($manager, $within, 'change', ['state' => $this->state_of($within), 'label' => 'Synthetic', 'sensitivity' => 'medical', 'subject' => 'none', 'delegate' => 'none'])['notice'], $ceiling);
            self::assertTrue($reading->field(new Actor($manager), $this->scope, PublicId::from_string($within))['may_change']);
            // The prepared medical field is not offered as a form.
            self::assertStringContainsString('Your responsibility does not reach the protection level this prepared field needs.', $this->page($this->fields, $manager, ['template' => 'medication']));
            self::assertStringNotContainsString('value="medication"', $this->page($this->fields, $manager, ['template' => 'medication']));
        }
        self::assertSame($before, $kept(), 'Nothing of this changed a field.');
        // Within reach it works: lower and raise again.
        $manager = $this->responsible('org_manager', 'sensitive');
        self::assertSame('saved', $this->field_step($manager, $address, 'change', ['state' => $this->state_of($address), 'label' => 'Synthetic address', 'sensitivity' => 'sensitive', 'subject' => 'both', 'delegate' => 'none'])['notice']);
        self::assertSame('saved', $this->field_step($manager, $address, 'change', ['state' => $this->state_of($address), 'label' => 'Synthetic address', 'sensitivity' => 'internal', 'subject' => 'both', 'delegate' => 'none'])['notice']);
        self::assertSame(['personal>sensitive', 'sensitive>internal'], array_map(static fn(array $entry): string => $entry['previous_sensitivity'] . '>' . $entry['sensitivity'], $this->audit('profile.field_changed')));
        // The right of WordPress to edit sensitive data is part of the reach, as everywhere.
        (new \WP_User($manager))->add_cap('uop_edit_sensitive_data', false);
        self::assertSame(['public', 'internal', 'personal'], $reading->reach(new Actor($manager), $this->scope));
        self::assertSame('reach', $this->field_step($manager, '', 'define', self::entry('late', ['sensitivity' => 'sensitive']))['notice']);
    }

    /** Decision of 15.12.2026: an internal field is closed for the person unless the definition opens it. */
    public function test_an_internal_field_is_closed_for_the_person_by_default(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $flags = fn(string $field): string => implode('', array_map('strval', [$this->row($field)['subject_view'], $this->row($field)['subject_edit'], $this->row($field)['delegate_view'], $this->row($field)['delegate_edit']]));
        $internal = $this->field($manager, 'internal_note', ['sensitivity' => 'internal']);
        $personal = $this->field($manager, 'nickname');
        $opened = $this->field($manager, 'internal_open', ['sensitivity' => 'internal', 'subject' => 'view']);
        self::assertSame(['0000', '1100', '1000'], [$flags($internal), $flags($personal), $flags($opened)]);
        foreach (['public' => '1100', 'sensitive' => '1100', 'medical' => '1100'] as $level => $expected) self::assertSame($expected, $flags($this->field($manager, 'f_' . $level, ['sensitivity' => $level])), $level);
        // The service fills in the same defaults for every other way in.
        $profiles = $this->kernel->get(ProfileService::class);
        $direct = $profiles->define($this->admin, $this->scope, ['key' => 'direct_note', 'type' => 'text', 'label' => 'Direct', 'sensitivity' => 'internal'], self::NOW, CorrelationId::generate())->to_string();
        self::assertSame('0000', $flags($direct));
        self::assertSame(['subject_view' => false, 'subject_edit' => false], array_intersect_key(FieldRules::with_defaults(['sensitivity' => 'internal']), ['subject_view' => 1, 'subject_edit' => 1]));
        self::assertSame(['subject_view' => true, 'subject_edit' => false], array_intersect_key(FieldRules::with_defaults(['sensitivity' => 'internal', 'subject_view' => true]), ['subject_view' => 1, 'subject_edit' => 1]), 'What the definition says wins.');
        // What that means for the person: the own account neither reads nor writes the internal field.
        $person = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, 'Synthetic Person', null, self::NOW, CorrelationId::generate());
        $account = $this->account('uop_participant');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, $person, $account, self::NOW, CorrelationId::generate());
        $id = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'persons', $person->to_binary()])[0]['id'];
        $policy = $this->kernel->get(PolicyService::class);
        $can = function (string $action, string $field) use ($policy, $account, $id): bool {
            $row = $this->row($field);
            return $policy->can(new Actor($account), $action, new PolicyObject($this->scope->id, 'person', $id, $id), new FieldDefinition((string) $row['field_key'], (string) $row['sensitivity'], (bool) $row['subject_view'], (bool) $row['subject_edit'], (bool) $row['delegate_view'], (bool) $row['delegate_edit']))->allowed;
        };
        self::assertSame([false, false, true, false, true, true], [$can('person.view', $internal), $can('person.edit', $internal), $can('person.view', $opened), $can('person.edit', $opened), $can('person.view', $personal), $can('person.edit', $personal)]);
        self::assertSame('AccessDeniedException: Profile field edit denied.', $this->answer(fn() => $profiles->replace_value(new Actor($account), $this->scope, $person, PublicId::from_string($internal), 'mine', self::NOW, CorrelationId::generate())));
        self::assertSame('done', $this->answer(fn() => $profiles->replace_value(new Actor($account), $this->scope, $person, PublicId::from_string($personal), 'Syn', self::NOW, CorrelationId::generate())));
        // On the page of a new field "as the protection level says" is the first choice for the person; a representative has none.
        $form = $this->page($this->fields, $manager);
        self::assertSame(1, preg_match('/<select id="uop-field-subject"[^>]*><option value="default" selected/', $form));
        self::assertSame(1, preg_match('/<select id="uop-field-delegate"[^>]*><option value="both">/', $form));
    }

    /** The date of birth of the age rules keeps its rules on this page, and a mangled entry changes nothing. */
    public function test_the_date_of_birth_and_mangled_entries(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $before = $this->state();
        $birth = ['type' => 'date', 'label' => 'Date of birth'];
        foreach ([['subject' => 'default', 'delegate' => 'none'], ['subject' => 'both', 'delegate' => 'none'], ['subject' => 'view', 'delegate' => 'both'], ['subject' => 'view', 'delegate' => 'default'], ['subject' => 'view', 'delegate' => 'view', 'type' => 'text']] as $wrong) {
            self::assertSame('birth_date', $this->field_step($manager, '', 'define', self::entry('date_of_birth', $wrong + $birth))['notice'], json_encode($wrong));
        }
        $refused = [
            'identity' => [['key' => 'Phone'], ['key' => '1st'], ['key' => 'with space'], ['key' => ''], ['key' => str_repeat('k', 101)], ['label' => ''], ['label' => str_repeat('l', 192)], ['type' => 'file'], ['type' => '']],
            'consent' => [['type' => 'consent']],
            'options' => [['options' => 'One'], ['type' => 'select'], ['type' => 'radio', 'options' => "One\nOne"], ['type' => 'multiselect', 'options' => str_repeat('o', 101)], ['type' => 'checkbox', 'options' => 'Yes']],
            'invalid' => [['sensitivity' => 'secret'], ['sensitivity' => ''], ['subject' => 'all'], ['subject' => ''], ['delegate' => 'edit'], ['delegate' => '']],
            'notes' => [['purpose' => str_repeat('p', 256)], ['note' => str_repeat('n', 2001)]],
            'retention' => [['retention' => 'Ten Years'], ['retention' => '10y']],
        ];
        foreach ($refused as $notice => $entries) {
            foreach ($entries as $entry) self::assertSame(['notice' => $notice, 'field' => ''], $this->field_step($manager, '', 'define', self::entry('mangled', $entry)), json_encode($entry));
        }
        self::assertSame($before, $this->state());
        $field = $this->field($manager, 'date_of_birth', ['subject' => 'view', 'delegate' => 'view'] + $birth);
        self::assertSame('1010', implode('', array_map('strval', [$this->row($field)['subject_view'], $this->row($field)['subject_edit'], $this->row($field)['delegate_view'], $this->row($field)['delegate_edit']])));
        $before = $this->state();
        $current = ['state' => $this->state_of($field), 'label' => 'Date of birth', 'sensitivity' => 'personal', 'subject' => 'view', 'delegate' => 'view'];
        self::assertSame('birth_date', $this->field_step($manager, $field, 'change', ['subject' => 'both'] + $current)['notice']);
        self::assertSame('birth_date', $this->field_step($manager, $field, 'change', ['delegate' => 'both'] + $current)['notice']);
        // "As the protection level says" is no choice for a field that exists, a step the page does not know is none, and options of a date are none.
        self::assertSame('invalid', $this->field_step($manager, $field, 'change', ['subject' => 'default'] + $current)['notice']);
        self::assertSame('invalid', $this->field_step($manager, $field, 'change', ['delegate' => 'default'] + $current)['notice']);
        self::assertSame('invalid', $this->field_step($manager, $field, 'delete', $current)['notice']);
        self::assertSame('options', $this->field_step($manager, $field, 'change', ['options' => 'One'] + $current)['notice']);
        self::assertSame($before, $this->state());
        self::assertSame('saved', $this->field_step($manager, $field, 'change', ['subject' => 'none', 'delegate' => 'none'] + $current)['notice']);
    }

    /**
     * The check of the roadmap for 0.3.0, as far as it concerns consent texts (M5-01): an org manager who is no
     * administrator creates a consent text and publishes versions. A version never changes.
     */
    public function test_a_consent_text_gets_versions_that_never_change(): void {
        $manager = $this->responsible('org_manager', 'internal');
        self::assertFalse(user_can($manager, 'manage_options'));
        $empty = $this->page($this->consents, $manager);
        foreach (['<h1>Consent texts</h1>', 'No consent text has been created yet.', '>Add a consent text</h2>', '>Prepared consent texts</h2>', 'template=photos'] as $expected) self::assertStringContainsString($expected, $empty);

        $created = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Photos']);
        self::assertSame('created', $created['notice']);
        $consent = $created['consent'];
        self::assertSame('draft', $this->status_of($consent));
        self::assertNull($this->kernel->get(FormRepository::class)->current_consent($this->scope, PublicId::from_string($consent)), 'Without a version a form cannot use it.');
        $page = $this->page($this->consents, $manager, ['consent' => $consent, 'uop_notice' => 'created']);
        foreach (['<h2>Photos</h2>', '<code>photos</code>', 'No version yet', '>Publish the first version</h2>', 'name="version" value="0"', '>Publish this version</button>'] as $expected) self::assertStringContainsString($expected, $page);
        self::assertStringNotContainsString('>Versions</h2>', $page);

        // The first version; the text arrives as the browser sends it and is stored with line feeds only.
        $typed = ConsentScreen::plain("  First paragraph of the text.\r\n\r\nSecond paragraph: “quoted”, ümläut & ampersand.\r\n");
        self::assertSame("First paragraph of the text.\n\nSecond paragraph: “quoted”, ümläut & ampersand.", $typed);
        self::assertSame(['notice' => 'published', 'consent' => $consent], $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => $typed]));
        self::assertSame('active', $this->status_of($consent));
        self::assertSame([['version' => 1, 'content' => $typed, 'hash' => hash('sha256', $typed)]], $this->versions($consent));
        $first = $this->kernel->get(FormRepository::class)->current_consent($this->scope, PublicId::from_string($consent));
        self::assertNotNull($first);
        // The same text again, a form written on an older state, and a number that is none.
        $before = $this->state();
        self::assertSame('same_text', $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => $typed])['notice']);
        self::assertSame('stale', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        self::assertSame('stale', $this->consent_step($manager, $consent, 'publish', ['version' => '2', 'content' => self::TEXT])['notice']);
        foreach (['1abc', '', '-1', '01', '1.0', ' 1', '1e0'] as $number) self::assertSame('invalid', $this->consent_step($manager, $consent, 'publish', ['version' => $number, 'content' => self::TEXT])['notice'], $number);
        // What is no plain text is refused, never cleaned: a cleaned text would not be the text somebody wrote.
        $refused = ['too short' => 'Short text.', 'markup' => 'A text with <b>markup</b> in it.', 'a single bracket' => 'Five is > four, they say.', 'a tab' => "A text with\ta tab in it.", 'a carriage return' => "A text with\r\na Windows line end.", 'a null byte' => "A text with\0a null byte.", 'blank space at the end' => self::TEXT . "\n", 'no UTF-8' => "A text with a broken \xC3\x28 letter.", 'too long' => str_repeat('a', ConsentRules::MAX_BYTES + 1)];
        foreach ($refused as $what => $text) self::assertSame('text', $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => $text])['notice'], $what);
        self::assertSame($before, $this->state());
        // The second version: the first stays as it is, byte for byte, and is still the one a form of before names.
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => self::TEXT])['notice']);
        self::assertSame([['version' => 1, 'content' => $typed, 'hash' => hash('sha256', $typed)], ['version' => 2, 'content' => self::TEXT, 'hash' => hash('sha256', self::TEXT)]], $this->versions($consent));
        $second = $this->kernel->get(FormRepository::class)->current_consent($this->scope, PublicId::from_string($consent));
        self::assertNotSame($first->to_string(), $second->to_string());
        // The text of a version that was published before may come back as a new version: it is not the current one.
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '2', 'content' => $typed])['notice']);
        self::assertSame([1, 2, 3], array_column($this->versions($consent), 'version'));
        self::assertSame([['actor' => $manager, 'consent_key' => 'photos', 'version' => 1], ['actor' => $manager, 'consent_key' => 'photos', 'version' => 2], ['actor' => $manager, 'consent_key' => 'photos', 'version' => 3]], $this->audit('consent.version_published'));

        $page = $this->page($this->consents, $manager, ['consent' => $consent]);
        foreach (['>Publish a new version</h2>', 'name="version" value="3"', '>Versions</h2>', '<details open><summary>Version 3 of ', 'current version</summary>', '<details><summary>Version 2 of ', '<details><summary>Version 1 of ', 'Fingerprint of the text (SHA-256): ' . hash('sha256', self::TEXT), 'Published by the account “' . get_userdata($manager)->user_login . '”.', 'Second paragraph: “quoted”, ümläut &amp; ampersand.</textarea>'] as $expected) self::assertStringContainsString($expected, $page);
        self::assertStringNotContainsString('does not match its fingerprint', $page);
        // A text changed in the database behind the plugin is shown as what it is.
        $this->db->execute('UPDATE %i SET content = %s WHERE version = 2', [$this->prefix . 'consent_versions', 'Synthetic text, changed by hand afterwards.']);
        self::assertStringContainsString('The stored text does not match its fingerprint.', $this->page($this->consents, $manager, ['consent' => $consent]));
        $this->db->execute('UPDATE %i SET content = %s WHERE version = 2', [$this->prefix . 'consent_versions', self::TEXT]);

        // Title, archive, back into use.
        self::assertSame('renamed', $this->consent_step($manager, $consent, 'rename', ['title' => 'Photos and videos'])['notice']);
        self::assertSame('unchanged', $this->consent_step($manager, $consent, 'rename', ['title' => 'Photos and videos'])['notice']);
        foreach (['', ' Padded', "Two\nlines", str_repeat('t', 192), "Null\0byte"] as $title) self::assertSame('title', $this->consent_step($manager, $consent, 'rename', ['title' => $title])['notice'], $title);
        self::assertStringContainsString('>Photos and videos</a>', $this->page($this->consents, $manager));
        self::assertSame('archived', $this->consent_step($manager, $consent, 'archive')['notice']);
        self::assertSame('unchanged', $this->consent_step($manager, $consent, 'archive')['notice']);
        self::assertSame('archived', $this->status_of($consent));
        self::assertNull($this->kernel->get(FormRepository::class)->current_consent($this->scope, PublicId::from_string($consent)), 'An archived consent text is not given to a form.');
        self::assertSame('unavailable', $this->consent_step($manager, $consent, 'publish', ['version' => '3', 'content' => self::TEXT])['notice']);
        self::assertSame('unavailable', $this->consent_step($manager, $consent, 'rename', ['title' => 'Other'])['notice']);
        $page = $this->page($this->consents, $manager, ['consent' => $consent]);
        self::assertStringContainsString('This consent text is archived.', $page);
        self::assertStringContainsString('<summary>Version 1 of ', $page, 'The versions stay readable.');
        self::assertStringNotContainsString('>Publish this version</button>', $page);
        self::assertSame('key_taken', $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Again'])['notice']);
        self::assertSame('restored', $this->consent_step($manager, $consent, 'restore')['notice']);
        self::assertSame('unchanged', $this->consent_step($manager, $consent, 'restore')['notice']);
        self::assertSame('active', $this->status_of($consent));
        self::assertCount(3, $this->versions($consent));
        // A consent text without a version comes back as what it was.
        $draft = $this->consent_step($manager, '', 'create', ['key' => 'swimming', 'title' => 'Swimming'])['consent'];
        self::assertSame('archived', $this->consent_step($manager, $draft, 'archive')['notice']);
        self::assertSame('restored', $this->consent_step($manager, $draft, 'restore')['notice']);
        self::assertSame('draft', $this->status_of($draft));
        foreach (['key' => [['key' => 'Photos'], ['key' => '9lives'], ['key' => ''], ['key' => 'with-dash']], 'title' => [['title' => ''], ['title' => str_repeat('t', 192)]]] as $notice => $entries) {
            foreach ($entries as $entry) self::assertSame($notice, $this->consent_step($manager, '', 'create', $entry + ['key' => 'valid_key', 'title' => 'Valid'])['notice'], json_encode($entry));
        }
        $events = array_column($this->db->rows('SELECT event_name FROM %i WHERE aggregate_type = %s ORDER BY id ASC', [$this->prefix . 'domain_events', 'consent']), 'event_name');
        self::assertSame(['consent.definition_created', 'consent.version_published', 'consent.version_published', 'consent.version_published', 'consent.definition_renamed', 'consent.definition_archived', 'consent.definition_restored', 'consent.definition_created', 'consent.definition_archived', 'consent.definition_restored'], $events);
        // No way of the service or the repository changes or removes a version: the class has no such method.
        foreach ([ConsentService::class, \UOP\Infrastructure\Database\ConsentRepository::class] as $class) {
            foreach (get_class_methods($class) as $method) self::assertDoesNotMatchRegularExpression('/delete|remove|update|edit|replace/i', $method, $class);
        }
    }

    /** Who does not manage the privacy settings of the whole organization creates and publishes nothing and reads no text. */
    public function test_who_does_not_manage_privacy_changes_no_consent_text(): void {
        $manager = $this->responsible('org_manager');
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Synthetic photos'])['consent'];
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        $foreign = $this->kernel->get(ConsentService::class)->create($this->admin, $this->other, 'photos', 'Foreign', self::NOW, CorrelationId::generate());
        $this->kernel->get(ConsentService::class)->publish($this->admin, $this->other, $foreign, 0, 'Synthetic foreign consent text.', self::NOW, CorrelationId::generate());
        $reading = $this->kernel->get(ConsentReadService::class);
        $accounts = [
            'viewer' => $this->responsible('viewer'),
            'staff' => $this->responsible('staff'),
            'event manager' => $this->responsible('event_manager'),
            'participant' => $this->account('uop_participant'),
            'no role' => $this->account(),
            'role without responsibility' => $this->account('uop_org_manager'),
            'manager of the other organization' => $this->responsible('org_manager', 'medical', $this->other),
            'nobody' => 0,
        ];
        $before = $this->state();
        foreach ($accounts as $who => $account) {
            self::assertSame('denied', $this->consent_step($account, '', 'create', ['key' => 'k' . $account, 'title' => 'Title'])['notice'], $who);
            foreach (['rename', 'publish', 'archive', 'restore', 'anything'] as $step) {
                foreach ([$consent, $foreign->to_string(), PublicId::generate()->to_string(), 'no-id', ''] as $target) {
                    self::assertSame(['notice' => 'unavailable', 'consent' => ''], $this->consent_step($account, $target, $step, ['title' => 'Changed', 'version' => '1', 'content' => 'Synthetic changed consent text.']), "$who, $step");
                }
            }
            $page = $this->page($this->consents, $account) . $this->page($this->consents, $account, ['consent' => $consent]);
            self::assertStringNotContainsString('<form', $page, $who);
            self::assertStringNotContainsString('Synthetic', $page, $who);
            self::assertNull($reading->definition(new Actor($account), $this->scope, PublicId::from_string($consent)), $who);
            if ('event manager' !== $who) self::assertNull($reading->definitions(new Actor($account), $this->scope), $who);
        }
        // Who manages forms reads which consent texts there are, a form names one, without the texts.
        $listed = (array) $reading->definitions(new Actor($accounts['event manager']), $this->scope);
        self::assertSame(['photos'], array_column($listed, 'key'));
        self::assertStringNotContainsString(self::TEXT, (string) json_encode($listed));
        // The manager of this organization and the administrator get the same answer for a consent text of the other organization as for none.
        foreach ([$manager, $this->admin->user_id] as $account) {
            foreach (['rename', 'publish', 'archive', 'restore'] as $step) self::assertSame(['notice' => 'unavailable', 'consent' => ''], $this->consent_step($account, $foreign->to_string(), $step, ['title' => 'Changed', 'version' => '1', 'content' => 'Synthetic changed consent text.']));
            self::assertStringContainsString('This consent text is not available.', $this->page($this->consents, $account, ['consent' => $foreign->to_string()]));
            self::assertStringNotContainsString('Foreign', $this->page($this->consents, $account));
        }
        self::assertSame($before, $this->state());
        // The right of WordPress counts too: an org manager whose account lost it manages no consent text.
        (new \WP_User($manager))->add_cap('uop_manage_privacy', false);
        self::assertSame('denied', $this->consent_step($manager, '', 'create', ['key' => 'more', 'title' => 'More'])['notice']);
        self::assertSame('unavailable', $this->consent_step($manager, $consent, 'archive')['notice']);
        self::assertSame($before, $this->state());
    }

    /** Evaluation finding F5-12: a new version does not reach a published form, and now the page says so. */
    public function test_published_forms_with_an_older_version_are_named(): void {
        $manager = $this->responsible('org_manager');
        $forms = $this->kernel->get(FormService::class);
        $reading = $this->kernel->get(ConsentReadService::class);
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Photos'])['consent'];
        $other = $this->consent_step($manager, '', 'create', ['key' => 'swimming', 'title' => 'Swimming'])['consent'];
        foreach ([$consent, $other] as $id) self::assertSame('published', $this->consent_step($manager, $id, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        $draft = static fn(string ...$ids): array => ['schema_version' => 1, 'fields' => array_map(static fn(string $id, int $index): array => ['key' => 'consent_' . $index, 'type' => 'consent', 'label' => 'Consent', 'required' => true, 'consent_definition_public_id' => $id], $ids, array_keys($ids))];
        $camp = $forms->create(new Actor($manager), $this->scope, 'camp', 'Synthetic <camp> form', 'event', $draft($consent, $other), self::NOW, CorrelationId::generate());
        $trip = $forms->create(new Actor($manager), $this->scope, 'trip', 'Synthetic trip form', 'event', $draft($consent), self::NOW, CorrelationId::generate());
        $unpublished = $forms->create(new Actor($manager), $this->scope, 'later', 'Synthetic later form', 'event', $draft($consent), self::NOW, CorrelationId::generate());
        foreach ([$camp, $trip] as $form) $forms->publish(new Actor($manager), $this->scope, $form, 1, self::NOW, CorrelationId::generate());
        $behind = fn(int $account): array => array_column((array) $reading->definitions(new Actor($account), $this->scope), 'forms_behind', 'key');
        self::assertSame(['photos' => 0, 'swimming' => 0], $behind($manager));
        self::assertStringNotContainsString('older version of this text', $this->page($this->consents, $manager, ['consent' => $consent]));

        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => 'Synthetic consent text, second wording.'])['notice']);
        self::assertSame(['photos' => 2, 'swimming' => 0], $behind($manager));
        $page = $this->page($this->consents, $manager, ['consent' => $consent]);
        foreach (['These published forms still show an older version of this text.', '<li>Synthetic &lt;camp&gt; form (shows version 1)</li>', '<li>Synthetic trip form (shows version 1)</li>'] as $expected) self::assertStringContainsString($expected, $page);
        self::assertStringNotContainsString('Synthetic later form', $page, 'A form that is not published shows nothing yet.');
        self::assertStringNotContainsString('older version of this text', $this->page($this->consents, $manager, ['consent' => $other]));
        self::assertSame(1, preg_match('/Photos<\/a><\/th><td><code>photos<\/code><\/td><td>Active<\/td><td>Version 2 of [^<]+<\/td><td>2<\/td>/', $this->page($this->consents, $manager)));
        // Who manages privacy but no forms gets the number, not the titles.
        $privacy_only = $this->responsible('org_manager');
        (new \WP_User($privacy_only))->add_cap('uop_manage_forms', false);
        self::assertSame(['photos' => 2, 'swimming' => 0], $behind($privacy_only));
        $page = $this->page($this->consents, $privacy_only, ['consent' => $consent]);
        self::assertStringContainsString('Number of forms: 2', $page);
        self::assertStringNotContainsString('Synthetic trip form', $page);
        self::assertSame([], $reading->definition(new Actor($privacy_only), $this->scope, PublicId::from_string($consent))['forms']);
        // Published again, a form shows the current version and is no longer named. An archived form is none either.
        $forms->publish(new Actor($manager), $this->scope, $trip, 1, self::NOW, CorrelationId::generate());
        self::assertSame(['photos' => 1, 'swimming' => 0], $behind($manager));
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, $camp->to_binary()]);
        self::assertSame(['photos' => 0, 'swimming' => 0], $behind($manager));
        self::assertNotNull($unpublished);
        // A form of another organization that names a version of this one by mistake of the data is not counted here.
        self::assertSame([], array_column((array) $reading->definitions($this->admin, $this->other), 'forms_behind'));
    }

    /** The prepared fields and consent texts: each fills in a form, each is valid as it is, in English and in German. */
    public function test_the_prepared_fields_and_consent_texts(): void {
        $manager = $this->responsible('org_manager', 'medical');
        foreach (['en_US', 'de_DE'] as $locale) {
            add_filter('pre_determine_locale', static fn(): string => $locale);
            unload_textdomain('uop-core', true);
            $fields = Catalog::fields();
            $consents = Catalog::consents();
            $list = $this->page($this->fields, $manager);
            $form = $this->page($this->fields, $manager, ['template' => 'diet']);
            $consent_list = $this->page($this->consents, $manager, ['template' => 'photos']);
            remove_all_filters('pre_determine_locale');
            unload_textdomain('uop-core', true);
            self::assertSame(['date_of_birth', 'phone', 'postal_address', 'emergency_contact', 'allergies', 'medication', 'health_notes', 'health_insurance', 'diet', 'swimming', 'identity_document', 'shirt_size', 'internal_note'], array_keys($fields));
            foreach ($fields as $key => $entry) {
                self::assertStringContainsString('template=' . $key . '#uop-field-new', $list, $key);
                $definition = ['key' => $key, 'type' => $entry['type'], 'label' => $entry['label'], 'sensitivity' => $entry['sensitivity'], 'privacy_purpose' => $entry['purpose'], 'options' => $entry['options']];
                foreach (['subject', 'delegate'] as $party) {
                    if ('default' !== $entry[$party]) $definition += [$party . '_view' => 'none' !== $entry[$party], $party . '_edit' => 'both' === $entry[$party]];
                }
                FieldRules::validate($definition);
            }
            self::assertSame(['medical', 'medical', 'medical'], [$fields['allergies']['sensitivity'], $fields['medication']['sensitivity'], $fields['health_notes']['sensitivity']], 'Health details are medical.');
            self::assertSame(['internal', 'default'], [$fields['internal_note']['sensitivity'], $fields['internal_note']['subject']]);
            // The form filled in from a prepared field.
            foreach (['name="key" value="diet"', '<option value="select" selected', '<option value="sensitive" selected', 'value="' . esc_attr($fields['diet']['label']) . '"', esc_textarea(implode("\n", $fields['diet']['options'])) . '</textarea>'] as $expected) self::assertStringContainsString($expected, $form, $locale);
            foreach ($consents as $key => $entry) {
                self::assertStringContainsString('template=' . $key . '#uop-consent-new', $consent_list, $key);
                ConsentRules::validate_title($entry['title']);
                ConsentRules::validate_text($entry['text']);
                self::assertStringContainsString("\n\n", $entry['text']);
            }
            self::assertStringContainsString('name="template" value="photos"', $consent_list);
            self::assertStringContainsString('name="key" value="photos"', $consent_list);
        }
        self::assertStringContainsString('Vegetarisch', implode(',', $fields['diet']['options']));
        self::assertStringContainsString('Ich bin damit einverstanden', $consents['photos']['text']);
        self::assertStringContainsString('<h1>Profilfelder</h1>', $list);
        self::assertStringContainsString('<h1>Einwilligungstexte</h1>', $consent_list);
        foreach (['Profile fields', 'Prepared', 'Add a', 'Protection level', 'Consent texts', 'The key cannot'] as $english) self::assertStringNotContainsString($english, $list . $consent_list, $english);
        // Every prepared field can be added as it stands; nothing was stored before somebody did.
        self::assertSame([], $this->db->rows('SELECT id FROM %i', [$this->prefix . 'profile_fields']));
        self::assertSame([], $this->db->rows('SELECT id FROM %i', [$this->prefix . 'consent_definitions']));
        foreach (Catalog::fields() as $key => $entry) {
            $this->field($manager, $key, ['type' => $entry['type'], 'label' => $entry['label'], 'sensitivity' => $entry['sensitivity'], 'subject' => $entry['subject'], 'delegate' => $entry['delegate'], 'purpose' => $entry['purpose'], 'options' => implode("\n", $entry['options'])]);
        }
        self::assertStringNotContainsString('Prepared fields', $this->page($this->fields, $manager), 'With every key taken nothing is left to offer.');
        // A consent text from a prepared one: created without a version, the prepared text filled in for the first.
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => Catalog::consents()['photos']['title'], 'template' => 'photos'])['consent'];
        self::assertSame([], $this->versions($consent), 'A prepared text is published by nobody but the organization.');
        $page = $this->page($this->consents, $manager, ['consent' => $consent, 'template' => 'photos']);
        self::assertStringContainsString(esc_textarea(Catalog::consents()['photos']['text']) . '</textarea>', $page);
        self::assertStringNotContainsString(esc_textarea(Catalog::consents()['photos']['text']), $this->page($this->consents, $manager, ['consent' => $consent, 'template' => 'unknown']));
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => Catalog::consents()['photos']['text']])['notice']);
        self::assertStringNotContainsString(esc_textarea(Catalog::consents()['swimming']['text']), $this->page($this->consents, $manager, ['consent' => $consent, 'template' => 'swimming']), 'Once there is a version, the form shows that one.');
    }

    /** A form of either page needs its signature, and what the pages print is escaped. */
    public function test_a_form_needs_its_signature_and_output_is_escaped(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $viewer = $this->responsible('viewer');
        $hostile = '"><script>alert(1)</script>';
        $field = $this->field($manager, 'hostile', ['type' => 'select', 'label' => $hostile, 'purpose' => $hostile, 'note' => $hostile, 'options' => $hostile . "\n<b>bold</b>"]);
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'hostile', 'title' => $hostile])['consent'];
        foreach ([$this->page($this->fields, $manager), $this->page($this->fields, $manager, ['field' => $field]), $this->page($this->consents, $manager), $this->page($this->consents, $manager, ['consent' => $consent])] as $html) {
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringNotContainsString('<b>bold</b>', $html);
            self::assertStringContainsString('&lt;script&gt;', $html);
        }
        add_filter('wp_die_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        add_filter('wp_redirect', static function ($location): void { throw new RuntimeException('to ' . $location); }, PHP_INT_MAX);
        $send = function (FieldScreen|ConsentScreen $screen, int $account, string $target, ?string $signature, array $fields) {
            wp_set_current_user($account);
            $name = $screen instanceof FieldScreen ? 'field' : 'consent';
            $_POST = ['action' => $screen::ACTION, $name => $target] + $fields;
            if (null !== $signature) $_POST['_wpnonce'] = $signature;
            $_REQUEST = $_POST;
            try { $screen->handle(); } catch (RuntimeException $stopped) { return $stopped->getMessage(); } finally { $_POST = []; $_REQUEST = []; }
            return 'went on';
        };
        $sign = static function (FieldScreen|ConsentScreen $screen, int $account, string $target): string {
            wp_set_current_user($account);
            return wp_create_nonce($screen::ACTION . '_' . $target);
        };
        $before = $this->state();
        $archive = ['step' => 'archive'];
        foreach ([[$this->fields, $field], [$this->consents, $consent]] as [$screen, $target]) {
            self::assertSame('died', $send($screen, $manager, $target, null, $archive));
            self::assertSame('died', $send($screen, $manager, $target, 'forged', $archive));
            self::assertSame('died', $send($screen, $manager, $target, $sign($screen, $manager, ''), $archive), 'The signature of the form for a new entry.');
            self::assertSame('died', $send($screen, $manager, $target, $sign($screen, $viewer, $target), $archive), 'The signature of another account.');
            self::assertSame('died', $send($screen, $manager, $target, $sign($screen === $this->fields ? $this->consents : $this->fields, $manager, $target), $archive), 'The signature of the other page.');
            self::assertSame($before, $this->state());
            // A valid signature is no right.
            self::assertStringContainsString('uop_notice=unavailable', $send($screen, $viewer, $target, $sign($screen, $viewer, $target), $archive));
            self::assertSame($before, $this->state());
            // A field sent as a group is not read as empty.
            self::assertStringContainsString('uop_notice=invalid', $send($screen, $manager, $target, $sign($screen, $manager, $target), ['step' => ['archive']]));
            self::assertSame($before, $this->state());
        }
        self::assertStringContainsString('uop_notice=invalid', $send($this->fields, $manager, '', $sign($this->fields, $manager, ''), ['step' => 'define', 'options' => ['One', 'Two']] + self::entry('grouped', ['type' => 'select'])));
        self::assertStringContainsString('uop_notice=invalid', $send($this->consents, $manager, $consent, $sign($this->consents, $manager, $consent), ['step' => 'publish', 'version' => '0', 'content' => [self::TEXT]]));
        self::assertSame($before, $this->state());
        // With signature and right the step happens, the fields arrive as text, and the answer leads back to the entry.
        $answer = $send($this->fields, $manager, '', $sign($this->fields, $manager, ''), ['step' => 'define'] + self::entry('signed', ['type' => 'radio', 'label' => '  Signed <i>field</i>  ', 'options' => "One\r\nTwo", 'note' => "First line\r\nSecond line"]));
        self::assertSame(1, preg_match('/page=uop-profile-fields&field=([0-9a-f-]{36})&uop_notice=defined$/', $answer, $created));
        self::assertSame(['Signed field', "First line\nSecond line", ['One', 'Two']], [$this->row($created[1])['label'], str_replace("\r", '', (string) $this->row($created[1])['lawful_basis_note']), ProfileFieldRow::definition($this->row($created[1]))['options']]);
        $text = "Signed text: it’s “quoted” \\ and 100% plain.\r\n\r\nSecond paragraph.";
        $answer = $send($this->consents, $manager, $consent, $sign($this->consents, $manager, $consent), ['step' => 'publish', 'version' => '0', 'content' => wp_slash($text)]);
        self::assertStringContainsString('consent=' . $consent . '&uop_notice=published', $answer);
        self::assertSame("Signed text: it’s “quoted” \\ and 100% plain.\n\nSecond paragraph.", $this->versions($consent)[0]['content'], 'The text is stored as written, with line feeds only.');
        // Markup in a text is refused as a whole, not taken out.
        $answer = $send($this->consents, $manager, $consent, $sign($this->consents, $manager, $consent), ['step' => 'publish', 'version' => '1', 'content' => 'A text with <b>markup</b> in it.']);
        self::assertStringContainsString('uop_notice=text', $answer);
        self::assertCount(1, $this->versions($consent));
        // A consent text created from a prepared one opens with the prepared text.
        $answer = $send($this->consents, $manager, '', $sign($this->consents, $manager, ''), ['step' => 'create', 'key' => 'photos', 'title' => 'Photos', 'template' => 'photos']);
        self::assertSame(1, preg_match('/consent=[0-9a-f-]{36}&uop_notice=created&template=photos$/', $answer));
        $answer = $send($this->consents, $manager, '', $sign($this->consents, $manager, ''), ['step' => 'create', 'key' => 'other', 'title' => 'Other', 'template' => 'https://example.invalid/']);
        self::assertSame(1, preg_match('/consent=[0-9a-f-]{36}&uop_notice=created$/', $answer));

        // The pages are in the menu for who holds the right of WordPress; nobody reaches a form without being logged in.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $menu;
        foreach ([[$this->fields, 'Profile fields', 'uop_manage_organization'], [$this->consents, 'Consent texts', 'uop_manage_privacy']] as [$screen, $title, $capability]) {
            $screen->register_hooks();
            self::assertNotFalse(has_action('admin_post_' . $screen::ACTION, [$screen, 'handle']));
            self::assertFalse(has_action('admin_post_nopriv_' . $screen::ACTION));
            wp_set_current_user($manager);
            $screen->add_page();
            $entry = array_values(array_filter($menu ?? [], static fn(array $item): bool => $screen::PAGE === $item[2]));
            self::assertSame([$title, $capability], [$entry[0][0] ?? null, $entry[0][1] ?? null]);
            self::assertTrue(user_can($manager, $capability));
            self::assertFalse(user_can($viewer, $capability));
        }
    }
}
