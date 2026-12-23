<?php
namespace UOP\Tests\Integration;

use RuntimeException;
use Throwable;
use UOP\Application\Consent\ConsentService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, DelegationService, PersonService};
use UOP\Application\Policy\{Actor, FieldDefinition, PolicyObject, PolicyService};
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{ConsentReadService, ProfileFieldReadService};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId};
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Profiles\FieldRules;
use UOP\Infrastructure\Database\{FormRepository, Installer, ProfileFieldRow, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{AdminMenu, Catalog, ConsentScreen, EventPostType, FieldScreen, FormText, StepNotice};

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
        $_GET = array_map(static fn($value) => is_array($value) ? $value : (string) $value, $query);
        // A notice counts only with its seal; the helper gives it the one the page itself would have written.
        if (isset($_GET['uop_notice']) && !isset($_GET['uop_told'])) $_GET['uop_told'] = StepNotice::seal($screen::PAGE, sanitize_key($_GET['uop_notice']), $_GET);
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

    /** A person of the organization, linked to an account when one is given. */
    private function person(string $name, ?int $account = null): PublicId {
        $uuid = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, $name, null, self::NOW, CorrelationId::generate());
        if (null !== $account) $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, $uuid, $account, self::NOW, CorrelationId::generate());
        return $uuid;
    }

    /** Protection level, what person and representative may do, and state of a field as stored. */
    private function flags(string $field): string {
        $row = $this->row($field);
        return $row['sensitivity'] . ':' . $row['subject_view'] . $row['subject_edit'] . $row['delegate_view'] . $row['delegate_edit'] . ':' . $row['status'];
    }

    /** The answer to a refused entry is the page itself, with the refusal announced at once, and no way on. */
    private static function assertRefused(string $said, string $answer, string $what = ''): void {
        self::assertStringStartsNotWith('to ', $answer, $what);
        self::assertStringContainsString('<div class="notice notice-error" role="alert">', $answer, $what);
        self::assertStringContainsString($said, $answer, $what);
        self::assertSame(1, substr_count($answer, 'class="notice'), $what);
    }

    /** From here on a redirect and a refused signature end a request with a message instead of ending the test run. */
    private function trap(): void {
        add_filter('wp_die_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        add_filter('wp_redirect', static function ($location): void { throw new RuntimeException('to ' . $location); }, PHP_INT_MAX);
    }

    /**
     * Send a signed form the way a browser does, with the slashes WordPress adds, to a page of its own as a
     * request has it.
     *
     * @return string Where the answer leads, or the page the same request prints when the entry was refused.
     */
    private function send(FieldScreen|ConsentScreen $screen, int $account, array $fields, string $method = 'POST'): string {
        $screen = $screen instanceof FieldScreen
            ? new FieldScreen($this->kernel->get(ProfileFieldReadService::class), $this->kernel->get(ProfileService::class), $this->kernel->get(Clock::class))
            : new ConsentScreen($this->kernel->get(ConsentReadService::class), $this->kernel->get(ConsentService::class), $this->kernel->get(Clock::class));
        wp_set_current_user($account);
        $name = $screen instanceof FieldScreen ? 'field' : 'consent';
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = wp_slash($fields + ['_wpnonce' => wp_create_nonce($screen::ACTION . '_' . (string) ($fields[$name] ?? ''))]);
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
            unset($_SERVER['REQUEST_METHOD']);
            wp_set_current_user(0);
        }
    }

    /** What a browser shows for a piece of a page: the text with its character references resolved. */
    private static function shown(string $pattern, string $html): string {
        self::assertSame(1, preg_match($pattern, $html, $match), $pattern);
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
        foreach (['notice-success', '>Phone <span class="screen-reader-text">(phone)</span></a>', '<code>phone</code>', '<td>Phone number</td>', '<td>Sensitive</td>', '<td>Sees and changes</td>', '<td>Sees only</td>', '<td>Sees nothing and changes nothing</td>', '<caption class="screen-reader-text">Profile fields of the organization</caption>'] as $expected) self::assertStringContainsString($expected, $list);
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
        self::assertSame([['actor' => $manager, 'field_key' => 'diet', 'previous_sensitivity' => 'sensitive', 'sensitivity' => 'sensitive', 'previous_access' => 'subject:both delegate:none', 'access' => 'subject:both delegate:both']], $this->audit('profile.field_changed'));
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
        $typed = FormText::entered("  First paragraph of the text.\r\n\r\nSecond paragraph: “quoted”, ümläut & ampersand.\r\n");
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
        self::assertStringContainsString('>Photos and videos <span class="screen-reader-text">(photos)</span></a>', $this->page($this->consents, $manager));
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
        self::assertStringContainsString('These published forms still show an older version of this text.', $page);
        // Each leads to the page of the form, where it is published again.
        foreach (['Synthetic &lt;camp&gt; form', 'Synthetic trip form'] as $expected) self::assertMatchesRegularExpression('~<li><a href="[^"]*page=uop-forms&\#038;form=[0-9a-f-]{36}">' . preg_quote($expected, '~') . ' \(shows version 1\)</a></li>~', $page);
        self::assertStringNotContainsString('Synthetic later form', $page, 'A form that is not published shows nothing yet.');
        self::assertStringNotContainsString('older version of this text', $this->page($this->consents, $manager, ['consent' => $other]));
        self::assertSame(1, preg_match('/Photos <span class="screen-reader-text">\(photos\)<\/span><\/a><\/th><td><code>photos<\/code><\/td><td>Active<\/td><td>Version 2 of [^<]+<\/td><td>2<\/td>/', $this->page($this->consents, $manager)));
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
            self::assertSame(1, preg_match('/stored in the participant\'s profile until|im Profil der teilnehmenden Person gespeichert, bis/', $consents['health_data']['text']), $locale);
            self::assertSame(1, preg_match('/seen and copied worldwide|weltweit abrufbar/', $consents['photos']['text']), $locale);
            // The form filled in from a prepared field.
            foreach (['name="key" value="diet"', '<option value="select" selected', '<option value="sensitive" selected', 'value="' . esc_attr($fields['diet']['label']) . '"', esc_textarea(implode("\n", $fields['diet']['options'])) . '</textarea>'] as $expected) self::assertStringContainsString($expected, $form, $locale);
            foreach ($consents as $key => $entry) {
                self::assertStringContainsString('template=' . $key . '#uop-consent-new', $consent_list, $key);
                ConsentRules::validate_title($entry['title']);
                ConsentRules::validate_text($entry['text']);
                self::assertStringContainsString("\n\n", $entry['text']);
                // Second review R-02: no prepared text promises what the plugin does not do. Answers stay in the profile of the person.
                self::assertSame(0, preg_match('/this event only|nur für diese Veranstaltung/', $entry['text']), $key);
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
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [$name => $target] + $fields;
            if (null !== $signature) $_POST['_wpnonce'] = $signature;
            $_REQUEST = $_POST;
            try { $screen->receive(); } catch (RuntimeException $stopped) { return $stopped->getMessage(); } finally { $_POST = []; $_REQUEST = []; unset($_SERVER['REQUEST_METHOD']); }
            // No redirect: the entry was refused and the page is printed in the same request.
            ob_start();
            try { $screen->render(); } finally { $html = (string) ob_get_clean(); }
            return $html;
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
        // With signature and right the step happens, the fields arrive as they were written, and the answer leads back to the entry.
        $answer = $send($this->fields, $manager, '', $sign($this->fields, $manager, ''), ['step' => 'define'] + self::entry('signed', ['type' => 'radio', 'label' => '  Signed <i>field</i>  ', 'options' => "One\r\nTwo", 'note' => "First line\r\nSecond line"]));
        self::assertSame(1, preg_match('/page=uop-profile-fields&field=([0-9a-f-]{36})&uop_told=[0-9a-f]+&uop_notice=defined$/', $answer, $created));
        self::assertSame(['Signed <i>field</i>', "First line\nSecond line", ['One', 'Two']], [$this->row($created[1])['label'], str_replace("\r", '', (string) $this->row($created[1])['lawful_basis_note']), ProfileFieldRow::definition($this->row($created[1]))['options']]);
        $text = "Signed text: it’s “quoted” \\ and 100% plain.\r\n\r\nSecond paragraph.";
        $answer = $send($this->consents, $manager, $consent, $sign($this->consents, $manager, $consent), ['step' => 'publish', 'version' => '0', 'content' => wp_slash($text)]);
        self::assertSame(1, preg_match('/consent=' . $consent . '&uop_told=[0-9a-f]+&uop_notice=published$/', $answer));
        self::assertSame("Signed text: it’s “quoted” \\ and 100% plain.\n\nSecond paragraph.", $this->versions($consent)[0]['content'], 'The text is stored as written, with line feeds only.');
        // Markup in a text is refused as a whole, not taken out.
        $answer = $send($this->consents, $manager, $consent, $sign($this->consents, $manager, $consent), ['step' => 'publish', 'version' => '1', 'content' => 'A text with <b>markup</b> in it.']);
        // Second review of 0.3-E, R-12: the page is printed in the same request, with the message and with the text as it was written.
        self::assertStringNotContainsString('to http', substr($answer, 0, 10));
        self::assertStringContainsString('notice-error', $answer);
        self::assertStringContainsString('role="alert"', $answer);
        self::assertStringContainsString('A text with &lt;b&gt;markup&lt;/b&gt; in it.</textarea>', $answer);
        self::assertCount(1, $this->versions($consent));
        // A consent text created from a prepared one opens with the prepared text.
        $answer = $send($this->consents, $manager, '', $sign($this->consents, $manager, ''), ['step' => 'create', 'key' => 'photos', 'title' => 'Photos', 'template' => 'photos']);
        self::assertSame(1, preg_match('/consent=[0-9a-f-]{36}&uop_told=[0-9a-f]+&uop_notice=created&template=photos$/', $answer));
        // The address it leads to shows the message: the seal was made for all of it (re-check of 0.3-G, U-02).
        $led = [];
        parse_str((string) wp_parse_url(substr($answer, 3), PHP_URL_QUERY), $led);
        self::assertSame(['page', 'consent', 'uop_told', 'uop_notice', 'template'], array_keys($led));
        $next = fn(): ConsentScreen => new ConsentScreen($this->kernel->get(ConsentReadService::class), $this->kernel->get(ConsentService::class), $this->kernel->get(Clock::class));
        $after = $this->page($next(), $manager, $led);
        self::assertStringContainsString('The consent text was added. Write its text below and publish the first version.', $after);
        self::assertStringContainsString(esc_textarea(Catalog::consents()['photos']['text']), $after);
        self::assertStringNotContainsString('The consent text was added.', $this->page($next(), $manager, ['template' => 'swimming'] + $led), 'Another prepared text is another address.');
        $answer = $send($this->consents, $manager, '', $sign($this->consents, $manager, ''), ['step' => 'create', 'key' => 'other', 'title' => 'Other', 'template' => 'https://example.invalid/']);
        self::assertSame(1, preg_match('/consent=[0-9a-f-]{36}&uop_told=[0-9a-f]+&uop_notice=created$/', $answer));

        // The pages stand below the menu of the plugin for who holds the right of WordPress, and each receives its
        // own forms when it is opened. No form goes to a place that answers without the page (ADR 322 no. 1 and 5).
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $submenu;
        foreach ([[$this->fields, 'Profile fields', 'uop_manage_organization'], [$this->consents, 'Consent texts', 'uop_manage_privacy']] as [$screen, $title, $capability]) {
            $screen->register_hooks();
            self::assertFalse(has_action('admin_post_' . $screen::ACTION));
            self::assertFalse(has_action('admin_post_nopriv_' . $screen::ACTION));
            wp_set_current_user($manager);
            $screen->add_page();
            $entry = array_values(array_filter($submenu[AdminMenu::PAGE] ?? [], static fn(array $item): bool => $screen::PAGE === $item[2]));
            self::assertSame([$title, $capability], [$entry[0][0] ?? null, $entry[0][1] ?? null]);
            self::assertNotFalse(has_action('load-' . get_plugin_page_hookname($screen::PAGE, AdminMenu::PAGE), [$screen, 'receive']));
            self::assertTrue(user_can($manager, $capability));
            self::assertFalse(user_can($viewer, $capability));
        }
    }

    /**
     * ADR 320 no. 9 and ADR 315 no. 15 (second review R-01): what a field closes for the person, the person does
     * not change through a responsibility of their own, and does not open by changing the field either. Who is a
     * person of the organization opens no field for the person; who acts for somebody opens none for a
     * representative. A second manager or the administrator of the website does that, and the log says what was opened.
     */
    public function test_nobody_opens_a_field_for_the_own_account(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $manager = $this->responsible('org_manager', 'medical');
        $own = $this->person('Synthetic Manager', $manager);
        $second = $this->responsible('org_manager', 'medical');
        $note = $this->field($this->admin->user_id, 'internal_note', ['type' => 'textarea', 'sensitivity' => 'internal']);
        $badge = $this->field($this->admin->user_id, 'swim_badge_checked', ['type' => 'checkbox', 'subject' => 'view']);
        self::assertSame(['internal:0000:active', 'personal:1000:active'], [$this->flags($note), $this->flags($badge)]);
        $profiles->replace_value($this->admin, $this->scope, $own, PublicId::from_string($note), 'Synthetic note of the board.', self::NOW, CorrelationId::generate());
        $write = fn(int $account, string $field, mixed $value): string => $this->answer(fn() => $profiles->replace_value(new Actor($account), $this->scope, $own, PublicId::from_string($field), $value, self::NOW, CorrelationId::generate()));
        $form = fn(string $field, array $more): array => $more + ['state' => $this->state_of($field), 'label' => (string) $this->row($field)['label'], 'sensitivity' => (string) $this->row($field)['sensitivity'], 'subject' => 'none', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
        self::assertSame('AccessDeniedException: Profile field edit denied.', $write($manager, $note, 'Rewritten by the person the note is about.'));

        // Opening for the person, to see or to change: refused, on the page and in the service.
        $before = $this->state();
        foreach ([[$note, 'view'], [$note, 'both'], [$badge, 'both']] as [$field, $subject]) {
            self::assertSame(['notice' => 'second_manager', 'field' => $field], $this->field_step($manager, $field, 'change', $form($field, ['subject' => $subject])), $subject);
        }
        foreach (['subject_view', 'subject_edit'] as $flag) {
            self::assertSame('AccessDeniedException: Opening a field for the own account needs a second manager.', $this->answer(fn() => $profiles->change(new Actor($manager), $this->scope, PublicId::from_string($note), $this->state_of($note), ['subject_view' => true, $flag => true], self::NOW, CorrelationId::generate())), $flag);
        }
        self::assertSame($before, $this->state(), 'A refused opening changed something.');
        self::assertSame(['internal:0000:active', 'personal:1000:active'], [$this->flags($note), $this->flags($badge)]);
        self::assertSame('AccessDeniedException: Profile field edit denied.', $write($manager, $note, 'Rewritten by the person the note is about.'));
        self::assertSame('AccessDeniedException: Profile field edit denied.', $write($manager, $badge, true));

        // The account acts for nobody: opening for representatives is its to do, and closing always is.
        self::assertSame('saved', $this->field_step($manager, $badge, 'change', $form($badge, ['subject' => 'view', 'delegate' => 'view']))['notice']);
        self::assertSame('personal:1010:active', $this->flags($badge));
        self::assertSame('saved', $this->field_step($manager, $badge, 'change', $form($badge, []))['notice']);
        self::assertSame('personal:0000:active', $this->flags($badge));
        // Label and protection level open a field for nobody: they stay the manager's to change.
        self::assertSame('saved', $this->field_step($manager, $note, 'change', $form($note, ['label' => 'Internal note', 'sensitivity' => 'personal']))['notice']);
        self::assertSame('personal:0000:active', $this->flags($note));
        // Once the account acts for somebody, it opens nothing for representatives either.
        $child = $this->person('Synthetic Child');
        $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $manager, $child, 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $before = $this->state();
        foreach (['view', 'both'] as $delegate) self::assertSame('second_manager', $this->field_step($manager, $badge, 'change', $form($badge, ['delegate' => $delegate]))['notice'], $delegate);
        self::assertSame($before, $this->state());

        // A second manager, who is neither, opens the field. The log says what was opened, by whom.
        $logged = count($this->audit('profile.field_changed'));
        self::assertSame('saved', $this->field_step($second, $note, 'change', $form($note, ['subject' => 'both']))['notice']);
        self::assertSame('personal:1100:active', $this->flags($note));
        self::assertSame(['actor' => $second, 'field_key' => 'internal_note', 'previous_sensitivity' => 'personal', 'sensitivity' => 'personal', 'previous_access' => 'subject:none delegate:none', 'access' => 'subject:both delegate:none'], $this->audit('profile.field_changed')[$logged]);
        // Now the field lets the person change the own answer. Closing it again is refused to nobody.
        self::assertSame('done', $write($manager, $note, 'Synthetic remark of my own.'));
        self::assertSame('saved', $this->field_step($manager, $note, 'change', $form($note, []))['notice']);
        self::assertSame('personal:0000:active', $this->flags($note));
        self::assertSame('subject:both delegate:none', $this->audit('profile.field_changed')[$logged + 1]['previous_access']);
        self::assertSame('subject:none delegate:none', $this->audit('profile.field_changed')[$logged + 1]['access']);
        // The administrator of the website is the way out for an organization with one manager, also as a person of it.
        $this->person('Synthetic Administrator', $this->admin->user_id);
        self::assertSame('saved', $this->field_step($this->admin->user_id, $note, 'change', $form($note, ['subject' => 'view', 'delegate' => 'view']))['notice']);
        self::assertSame('personal:1010:active', $this->flags($note));

        $page = $this->page($this->fields, $manager, ['field' => $note, 'uop_notice' => 'second_manager']);
        self::assertStringContainsString('class="notice notice-error" role="alert"', $page);
        self::assertStringContainsString('This change would open the field for you yourself', $page);
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('Diese Änderung würde das Feld für dich selbst öffnen', $this->page($this->fields, $manager, ['field' => $note, 'uop_notice' => 'second_manager']));
    }

    /**
     * Second review R-05, R-08, R-09 and R-11: the pages take nothing out of an entry and put nothing into it.
     * What is not a line somebody can read is refused; what is stored is shown character for character, also
     * where it looks like a character reference; and a form saved as it was shown changes nothing.
     */
    public function test_an_entry_is_stored_as_written_or_refused(): void {
        $manager = $this->responsible('org_manager');
        $this->trap();
        $before = $this->state();
        $refused = [
            'a null byte' => "Null\0byte", 'only characters without width' => "\u{200B}\u{2060}", 'only a blank that does not break' => "\u{00A0}",
            'a mark that turns the text around' => "Synthetic \u{202E}dleif", 'an isolate' => "Synthetic \u{2066}field", 'two lines' => "Two\nlines", 'a tab' => "A\ttab",
            'no UTF-8' => "Broken \xC3\x28 letter", 'too long' => str_repeat('ä', 192), 'nothing' => '',
        ];
        foreach ($refused as $what => $line) {
            self::assertRefused('Enter a key of lower-case letters, digits and underscores that begins with a letter, and a label', $this->send($this->fields, $manager, ['field' => '', 'step' => 'define'] + self::entry('strict', ['label' => $line])), 'A label with ' . $what);
            self::assertRefused('Enter a title of at most 191 characters in one line that shows something.', $this->send($this->consents, $manager, ['consent' => '', 'step' => 'create', 'key' => 'strict', 'title' => $line]), 'A title with ' . $what);
        }
        $options = ['nothing to see' => "One\n\u{200B}", 'a mark that turns the text around' => "One\nTw\u{202E}o", '101 characters' => "One\n" . str_repeat('ö', 101), 'the same twice' => "One\nOne"];
        foreach ($options as $what => $lines) self::assertRefused('The types with a choice need options, one per line', $this->send($this->fields, $manager, ['field' => '', 'step' => 'define'] + self::entry('strict', ['type' => 'select', 'options' => $lines])), 'An option with ' . $what);
        foreach (['purpose' => "Two\nlines", 'note' => "A\ttab"] as $name => $text) self::assertRefused('The purpose is one line of at most 255 characters', $this->send($this->fields, $manager, ['field' => '', 'step' => 'define'] + self::entry('strict', [$name => $text])), $name);
        self::assertSame($before, $this->state(), 'A refused entry was stored.');

        // What is accepted is stored character for character. Only the line ends of the browser and blank space at both ends are no part of an entry.
        $label = 'Tom &amp; Jerry &lt;3 &#8211; <b>bold</b> & “quoted” \\ 100%';
        $answer = $this->send($this->fields, $manager, ['field' => '', 'step' => 'define'] + self::entry('written', ['type' => 'select', 'label' => "  $label \r\n", 'purpose' => 'Fish &amp; chips &#x41;', 'options' => "R&amp;B\r\n" . str_repeat('ü', 100)]));
        self::assertSame(1, preg_match('/page=uop-profile-fields&field=([0-9a-f-]{36})&uop_told=[0-9a-f]+&uop_notice=defined$/', $answer, $created), $answer);
        $field = $created[1];
        $row = $this->row($field);
        self::assertSame([$label, 'Fish &amp; chips &#x41;', ['R&amp;B', str_repeat('ü', 100)]], [$row['label'], $row['privacy_purpose'], ProfileFieldRow::definition($row)['options']]);
        // Shown is what is stored: "&amp;" stays five characters, a tag stays text.
        $list = $this->page($this->fields, $manager);
        self::assertSame($label, self::shown('/admin\.php\?page=uop-profile-fields&#038;field=' . $field . '">(.*?) <span class="screen-reader-text">\(written\)/s', $list));
        self::assertStringNotContainsString('<b>bold</b>', $list);
        $page = $this->page($this->fields, $manager, ['field' => $field]);
        self::assertSame($label, self::shown('/<h2>(.*?)<\/h2>/s', $page));
        self::assertSame($label, self::shown('/name="label" value="(.*?)"/s', $page));
        self::assertSame('Fish &amp; chips &#x41;', self::shown('/name="purpose" value="(.*?)"/s', $page));
        self::assertSame("R&amp;B\n" . str_repeat('ü', 100), self::shown('/<textarea id="uop-field-options"[^>]*>(.*?)<\/textarea>/s', $page));
        // The form sent back as the browser shows it changes nothing: no label drifts by being saved.
        $shown = ['state' => $this->state_of($field), 'label' => $label, 'sensitivity' => 'personal', 'subject' => 'both', 'delegate' => 'none', 'purpose' => 'Fish &amp; chips &#x41;', 'note' => '', 'retention' => '', 'options' => "R&amp;B\r\n" . str_repeat('ü', 100)];
        self::assertMatchesRegularExpression('/field=' . $field . '&uop_told=[0-9a-f]+&uop_notice=unchanged$/', $this->send($this->fields, $manager, ['field' => $field, 'step' => 'change'] + $shown));
        self::assertSame($label, $this->row($field)['label']);
        // The view without a form shows the same.
        $viewer = $this->responsible('org_manager', 'internal');
        $page = $this->page($this->fields, $viewer, ['field' => $field]);
        self::assertStringNotContainsString('<form', $page);
        self::assertSame($label, self::shown('/<h2>(.*?)<\/h2>/s', $page));
        self::assertSame('Fish &amp; chips &#x41;', self::shown('/<th scope="row">Purpose<\/th><td>(.*?)<\/td>/s', $page));
        self::assertSame('R&amp;B, ' . str_repeat('ü', 100), self::shown('/<th scope="row">Options<\/th><td>(.*?)<\/td>/s', $page));

        // The same for the title and the text of a consent.
        $title = 'Photos &amp; videos &#8211; <all> & more';
        $answer = $this->send($this->consents, $manager, ['consent' => '', 'step' => 'create', 'key' => 'written', 'title' => " $title "]);
        self::assertSame(1, preg_match('/page=uop-consents&consent=([0-9a-f-]{36})&uop_told=[0-9a-f]+&uop_notice=created$/', $answer, $created), $answer);
        $consent = $created[1];
        $stored = fn(): string => (string) $this->db->rows('SELECT title FROM %i WHERE public_id = %b', [$this->prefix . 'consent_definitions', PublicId::from_string($consent)->to_binary()])[0]['title'];
        self::assertSame($title, $stored());
        // Twenty characters are twenty characters, whatever their bytes; what shows nothing is no text.
        foreach (['19 characters' => str_repeat('ä', 19), 'only characters without width' => str_repeat("\u{200B}", 30), 'only blanks that do not break' => str_repeat("\u{00A0}", 30)] as $what => $text) {
            self::assertRefused('The text has to be plain text of at least 20 characters', $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $text]), $what);
        }
        self::assertSame([], $this->versions($consent));
        $text = "ä&amp;ö &#60;b&#62; &lt;3 & co. \\ 100%\r\n\r\n" . str_repeat('ü', 20);
        self::assertStringEndsWith('uop_notice=published', $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $text]));
        $kept = str_replace("\r\n", "\n", $text);
        self::assertSame($kept, $this->versions($consent)[0]['content']);
        self::assertStringEndsWith('uop_notice=published', $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '1', 'content' => str_repeat('ß', 20)]), 'Twenty letters of two bytes each.');
        $page = $this->page($this->consents, $manager, ['consent' => $consent]);
        self::assertSame($title, self::shown('/<h2>(.*?)<\/h2>/s', $page));
        self::assertSame($title, self::shown('/name="title" value="(.*?)"/s', $page));
        self::assertSame($kept, self::shown('/<details><summary>Version 1 of .*?<div style="white-space:pre-wrap[^>]*>(.*?)<\/div>/s', $page));
        self::assertSame($title, self::shown('/consent=' . $consent . '">(.*?) <span class="screen-reader-text">\(written\)/s', $this->page($this->consents, $manager)));
        self::assertStringEndsWith('uop_notice=unchanged', $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'rename', 'title' => $title]));
        self::assertSame($title, $stored());
        // A step that sends no entry loses none: its refusal does not say so.
        $none = $this->responsible('viewer');
        self::assertMatchesRegularExpression('/page=uop-consents&uop_told=[0-9a-f]+&uop_notice=unavailable$/', $this->send($this->consents, $none, ['consent' => $consent, 'step' => 'archive']));
        self::assertMatchesRegularExpression('/page=uop-profile-fields&uop_told=[0-9a-f]+&uop_notice=unavailable$/', $this->send($this->fields, $none, ['field' => $field, 'step' => 'archive']));
    }

    /**
     * Second review R-07 and R-15: rules that hold whoever asks, also when only the service is asked. A property
     * that is named says something, nobody changes what they do not see, and the date of birth is at least personal.
     */
    public function test_the_rules_of_a_field_hold_for_the_service_too(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $define = fn(Actor $actor, array $definition): string => $this->answer(fn() => $profiles->define($actor, $this->scope, $definition + ['key' => 'ruled', 'type' => 'text', 'label' => 'Synthetic'], self::NOW, CorrelationId::generate()));
        $low = $this->responsible('org_manager', 'internal');
        $before = $this->state();
        foreach ([null, '', 'secret', 'Medical', 7, ['medical']] as $level) {
            self::assertSame('InvalidArgumentException: Unknown sensitivity classification.', $define($this->admin, ['sensitivity' => $level]), json_encode($level));
        }
        foreach (['subject_view', 'subject_edit', 'delegate_view', 'delegate_edit'] as $flag) {
            foreach ([null, 1, 'yes'] as $value) self::assertSame('InvalidArgumentException: Field policy flags must be boolean.', $define($this->admin, [$flag => $value]), $flag . ' ' . json_encode($value));
        }
        foreach ([['subject_view' => false, 'subject_edit' => true], ['delegate_edit' => true], ['delegate_view' => false, 'delegate_edit' => true], ['sensitivity' => 'internal', 'subject_edit' => true]] as $flags) {
            self::assertSame('InvalidArgumentException: A field that can be changed can be seen.', $define($this->admin, $flags), json_encode($flags));
        }
        $birth = ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Date of birth', 'subject_view' => true, 'subject_edit' => false, 'delegate_view' => true, 'delegate_edit' => false];
        foreach (['public', 'internal'] as $level) self::assertSame('InvalidArgumentException: The date of birth is at least personal.', $define($this->admin, ['sensitivity' => $level] + $birth), $level);
        // A manager whose responsibility ends below "personal" does not define the date of birth at all.
        $entry = ['type' => 'date', 'subject' => 'view', 'delegate' => 'view'];
        self::assertSame('birth_level', $this->field_step($low, '', 'define', self::entry('date_of_birth', ['sensitivity' => 'internal'] + $entry))['notice']);
        self::assertSame('reach', $this->field_step($low, '', 'define', self::entry('date_of_birth', ['sensitivity' => 'personal'] + $entry))['notice']);
        self::assertSame($before, $this->state());
        // Defined as personal, it is not lowered afterwards either. Raising it is possible.
        $field = $this->field($this->admin->user_id, 'date_of_birth', $entry);
        $change = fn(string $level): array => ['state' => $this->state_of($field), 'label' => 'Date of birth', 'sensitivity' => $level, 'subject' => 'view', 'delegate' => 'view', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
        foreach (['public', 'internal'] as $level) self::assertSame('birth_level', $this->field_step($this->admin->user_id, $field, 'change', $change($level))['notice'], $level);
        self::assertSame('personal:1010:active', $this->flags($field));
        self::assertSame('saved', $this->field_step($this->admin->user_id, $field, 'change', $change('sensitive'))['notice']);
        // A field that was stored as "changes without seeing" before this rule is shown as closed and saved as closed.
        $odd = $this->field($this->admin->user_id, 'odd');
        $this->db->execute('UPDATE %i SET subject_view = 0, subject_edit = 1 WHERE public_id = %b', [$this->prefix . 'profile_fields', PublicId::from_string($odd)->to_binary()]);
        self::assertStringContainsString('<option value="none" selected=\'selected\'>', $this->page($this->fields, $this->admin->user_id, ['field' => $odd]));
        self::assertSame('saved', $this->field_step($this->admin->user_id, $odd, 'change', ['state' => $this->state_of($odd), 'label' => 'Synthetic odd', 'sensitivity' => 'personal', 'subject' => 'none', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''])['notice']);
        self::assertSame('personal:0000:active', $this->flags($odd));

        self::assertStringContainsString('Its protection level is at least “Personal”.', $this->page($this->fields, $low, ['uop_notice' => 'birth_level']));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('Seine Schutzstufe ist mindestens „Persönlich“.', $this->page($this->fields, $low, ['uop_notice' => 'birth_level']));
    }

    /**
     * ADR 320 no. 2 (second review R-14): a field above the own level answers nothing but that. Whether it is
     * archived, whether the form is old and whether the entry is valid is not told to who does not reach it.
     */
    public function test_a_field_above_the_own_level_answers_nothing_but_that(): void {
        $leader = $this->responsible('org_manager', 'personal');
        $above = $this->field($this->admin->user_id, 'above', ['sensitivity' => 'medical', 'subject' => 'both']);
        $entry = ['state' => $this->state_of($above), 'label' => 'Synthetic above', 'sensitivity' => 'medical', 'subject' => 'both', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
        $tries = ['as it is' => [], 'an old form' => ['state' => 'old'], 'no label' => ['label' => ''], 'a level that is none' => ['sensitivity' => 'secret'], 'lowered into reach' => ['sensitivity' => 'public'], 'closed' => ['subject' => 'none']];
        foreach (['active', 'archived'] as $status) {
            if ('archived' === $status) self::assertSame('archived', $this->field_step($this->admin->user_id, $above, 'archive')['notice']);
            $before = $this->state();
            foreach ($tries as $what => $more) self::assertSame(['notice' => 'reach', 'field' => $above], $this->field_step($leader, $above, 'change', $more + $entry), "$status, $what");
            foreach (['archive', 'restore'] as $step) self::assertSame(['notice' => 'reach', 'field' => $above], $this->field_step($leader, $above, $step), "$status, $step");
            self::assertSame($before, $this->state(), $status);
        }
        // A new field on a level above: the same answer whatever else the entry says.
        foreach (['as it should be' => [], 'no label' => ['label' => ''], 'a key that is taken' => ['key' => 'above'], 'a key that is none' => ['key' => 'No Key'], 'a type that is none' => ['type' => 'file'], 'a choice without options' => ['type' => 'select']] as $what => $more) {
            self::assertSame(['notice' => 'reach', 'field' => ''], $this->field_step($leader, '', 'define', $more + self::entry('higher', ['sensitivity' => 'medical'])), $what);
        }
        self::assertSame($before, $this->state());
        // Within reach the same entries are told what is wrong with them.
        self::assertSame('identity', $this->field_step($leader, '', 'define', self::entry('higher', ['label' => '']))['notice']);
        self::assertSame('key_taken', $this->field_step($leader, '', 'define', self::entry('above'))['notice']);
    }

    /**
     * ADR 320 no. 5 (second review R-13): an archived organization is still managed and gets nothing new, and a
     * new version of a consent text is something new. What exists is still renamed, archived and corrected.
     */
    public function test_an_archived_organization_gets_nothing_new(): void {
        $manager = $this->responsible('org_manager');
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'early', 'title' => 'Early'])['consent'];
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        $field = $this->field($manager, 'early');
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $this->scope->id]);
        $before = $this->state();
        self::assertSame(['notice' => 'organization', 'consent' => ''], $this->consent_step($manager, '', 'create', ['key' => 'late', 'title' => 'Late']));
        self::assertSame(['notice' => 'organization', 'consent' => $consent], $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => 'Synthetic consent text, second wording.']));
        self::assertSame(['notice' => 'organization', 'field' => ''], $this->field_step($manager, '', 'define', self::entry('late')));
        self::assertSame($before, $this->state());
        self::assertCount(1, $this->versions($consent));
        // An old form and the unchanged text are told first: they say nothing about the organization.
        self::assertSame('stale', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => 'Synthetic consent text, second wording.'])['notice']);
        self::assertSame('renamed', $this->consent_step($manager, $consent, 'rename', ['title' => 'Earlier'])['notice']);
        self::assertSame('archived', $this->consent_step($manager, $consent, 'archive')['notice']);
        self::assertSame('restored', $this->consent_step($manager, $consent, 'restore')['notice']);
        self::assertSame('saved', $this->field_step($manager, $field, 'change', ['state' => $this->state_of($field), 'label' => 'Earlier', 'sensitivity' => 'personal', 'subject' => 'view', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''])['notice']);
        self::assertSame('archived', $this->field_step($manager, $field, 'archive')['notice']);
        self::assertStringContainsString('It gets no new consent texts and no new versions.', $this->page($this->consents, $manager, ['consent' => $consent, 'uop_notice' => 'organization']));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('Sie bekommt keine neuen Einwilligungstexte und keine neuen Versionen.', $this->page($this->consents, $manager, ['consent' => $consent, 'uop_notice' => 'organization']));
    }

    /**
     * Second review R-06: the hint on forms with an older version looks at the forms published last, says so when
     * there are more, and counts a form once however often it names a version.
     */
    public function test_the_hint_on_older_versions_says_how_far_it_looked(): void {
        $manager = $this->responsible('org_manager');
        $actor = new Actor($manager);
        $forms = $this->kernel->get(FormService::class);
        $reading = $this->kernel->get(ConsentReadService::class);
        $ids = [];
        foreach (['first', 'second'] as $key) {
            $ids[$key] = $this->consent_step($manager, '', 'create', ['key' => $key, 'title' => ucfirst($key)])['consent'];
            self::assertSame('published', $this->consent_step($manager, $ids[$key], 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        }
        $form = function (string $key, string $consent) use ($forms, $actor): PublicId {
            $id = $forms->create($actor, $this->scope, $key, 'Synthetic form ' . $key, 'event', ['schema_version' => 1, 'fields' => [['key' => 'consent', 'type' => 'consent', 'label' => 'Consent', 'required' => true, 'consent_definition_public_id' => $consent]]], self::NOW, CorrelationId::generate());
            $forms->publish($actor, $this->scope, $id, 1, self::NOW, CorrelationId::generate());
            return $id;
        };
        // The oldest form names the first text, the forms after it the second.
        $oldest = $form('oldest', $ids['first']);
        $newer = [];
        for ($number = 0; $number < ConsentReadService::FORMS_CHECKED; ++$number) $newer[] = $form(sprintf('newer_%03d', $number), $ids['second']);
        foreach ($ids as $id) self::assertSame('published', $this->consent_step($manager, $id, 'publish', ['version' => '1', 'content' => 'Synthetic consent text, second wording.'])['notice']);
        $listed = fn(): array => array_map(static fn(array $item): array => [$item['forms_behind'], $item['forms_more']], array_column((array) $reading->definitions($actor, $this->scope), null, 'key'));
        // One form more than the hint looks at: the oldest one is not seen, and the page says that it did not look.
        self::assertSame(['first' => [0, true], 'second' => [ConsentReadService::FORMS_CHECKED, true]], $listed());
        $list = $this->page($this->consents, $manager);
        self::assertSame(1, preg_match('/\(first\)<\/span><\/a><\/th>.*?<td>at least 0<\/td><\/tr>/s', $list));
        self::assertSame(1, preg_match('/\(second\)<\/span><\/a><\/th>.*?<td>at least 200<\/td><\/tr>/s', $list));
        foreach ($ids as $id) self::assertStringContainsString('Only the 200 forms published last were looked at.', $this->page($this->consents, $manager, ['consent' => $id]));
        self::assertTrue($reading->definition($actor, $this->scope, PublicId::from_string($ids['first']))['forms_more']);
        // Without the one form too many the hint is complete again and says nothing about itself.
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE public_id = %b', [$this->prefix . 'forms', self::NOW, $newer[0]->to_binary()]);
        self::assertSame(['first' => [1, false], 'second' => [ConsentReadService::FORMS_CHECKED - 1, false]], $listed());
        $list = $this->page($this->consents, $manager);
        self::assertSame(1, preg_match('/\(first\)<\/span><\/a><\/th>.*?<td>1<\/td><\/tr>/s', $list));
        self::assertStringNotContainsString('at least', $list);
        self::assertStringNotContainsString('forms published last were looked at', $this->page($this->consents, $manager, ['consent' => $ids['first']]));
        // A form that names the older version twice is one form.
        $version = PublicId::from_binary((string) $this->db->rows('SELECT v.public_id FROM %i v INNER JOIN %i d ON d.id = v.definition_id WHERE d.public_id = %b AND v.version = 1', [$this->prefix . 'consent_versions', $this->prefix . 'consent_definitions', PublicId::from_string($ids['first'])->to_binary()])[0]['public_id'])->to_string();
        $twice = ['schema_version' => 1, 'fields' => [['key' => 'one', 'type' => 'consent', 'consent_version_public_id' => $version], ['key' => 'two', 'type' => 'consent', 'consent_version_public_id' => $version]]];
        $this->db->execute('UPDATE %i v INNER JOIN %i f ON f.current_version_id = v.id SET v.schema_json = %s WHERE f.public_id = %b', [$this->prefix . 'form_versions', $this->prefix . 'forms', wp_json_encode($twice), $oldest->to_binary()]);
        self::assertSame([1, false], $listed()['first']);
        self::assertSame(['Synthetic form oldest'], array_column($reading->definition($actor, $this->scope, PublicId::from_string($ids['first']))['forms'], 'title'));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $this->db->execute('UPDATE %i SET archived_at = NULL WHERE public_id = %b', [$this->prefix . 'forms', $newer[0]->to_binary()]);
        self::assertStringContainsString('<td>mindestens 200</td>', $this->page($this->consents, $manager));
        self::assertStringContainsString('Angesehen wurden nur die 200 zuletzt veröffentlichten Formulare.', $this->page($this->consents, $manager, ['consent' => $ids['second']]));
    }

    /**
     * Second review R-07, R-10 and R-12: a notice is announced, a refusal at once; the tables have a name; and
     * the form for a new field starts at "personal" or, below it, at the narrowest level the account reaches,
     * never at "public" by default. A notice in the address counts only with the seal the page wrote for it
     * (ADR 322 no. 5): nobody is shown a message by a link somebody else built.
     */
    public function test_notices_are_announced_and_the_form_starts_at_a_safe_level(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $items = ['field' => [$this->field($manager, 'phone'), $this->field($manager, 'mobile')]];
        $items['consent'] = [$this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Photos'])['consent'], $this->consent_step($manager, '', 'create', ['key' => 'films', 'title' => 'Films'])['consent']];
        foreach ([[$this->fields, 'defined', 'identity', 'Profile fields of the organization'], [$this->consents, 'created', 'title', 'Consent texts of the organization']] as [$screen, $done, $refused, $caption]) {
            $page = $this->page($screen, $manager, ['uop_notice' => $done]);
            self::assertStringContainsString('<div class="notice notice-success" role="status">', $page);
            self::assertStringContainsString('<caption class="screen-reader-text">' . $caption . '</caption>', $page);
            self::assertStringContainsString('<div class="notice notice-error" role="alert">', $this->page($screen, $manager, ['uop_notice' => $refused]));
            self::assertStringContainsString('<div class="notice notice-info" role="status">', $this->page($screen, $manager, ['uop_notice' => 'unchanged']));
            self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, ['uop_notice' => 'no_such_notice']));
            // Without a seal, with the seal of another notice, of the other page or of another account, the address says nothing.
            $other = $screen instanceof FieldScreen ? ConsentScreen::PAGE : FieldScreen::PAGE;
            wp_set_current_user($this->admin->user_id);
            $foreign = StepNotice::seal($screen::PAGE, $refused);
            wp_set_current_user($manager);
            $seals = ['none' => '', 'of another notice' => StepNotice::seal($screen::PAGE, $done), 'of the other page' => StepNotice::seal($other, $refused), 'of another account' => $foreign, 'made up' => 'abcdef0123'];
            wp_set_current_user(0);
            foreach ($seals as $what => $seal) self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, ['uop_notice' => $refused, 'uop_told' => $seal]), 'A seal ' . $what);
            // Second review of 0.3-G, T-12: the seal belongs to the whole address. What the page wrote after a step on one
            // field or text shows its notice there, and nothing on the list or on the page of another one.
            $name = $screen instanceof FieldScreen ? 'field' : 'consent';
            [$one, $next] = $items[$name];
            wp_set_current_user($manager);
            $to = StepNotice::to($screen::url($one), $screen::PAGE, $done);
            wp_set_current_user(0);
            parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
            self::assertSame(['page', $name, 'uop_told', 'uop_notice'], array_keys($query));
            self::assertStringContainsString('<div class="notice notice-success" role="status">', $this->page($screen, $manager, $query));
            self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, [$name => $next] + $query), 'On the page of another one.');
            self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, array_diff_key($query, [$name => ''])), 'On the list.');
            self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, $query + ['template' => 'photos']), 'With something added.');
            self::assertStringNotContainsString('class="notice', $this->page($screen, $manager, [$name => [$one]] + $query), 'With a group in the address.');
        }
        // What else an address is to say is written so that it stays one value, whatever it holds.
        wp_set_current_user($manager);
        $to = StepNotice::to(FieldScreen::url(), FieldScreen::PAGE, 'saved', ['uop_at' => 'a b&c=d#e']);
        wp_set_current_user(0);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
        self::assertSame(['page' => FieldScreen::PAGE, 'uop_notice' => 'saved', 'uop_at' => 'a b&c=d#e'], array_diff_key($query, ['uop_told' => '']));
        self::assertStringContainsString('<div class="notice notice-success" role="status">', $this->page($this->fields, $manager, $query));
        // WordPress takes both names out of the address once the page is shown, so a reload does not repeat the message.
        (new AdminMenu())->register_hooks();
        self::assertSame(['uop_notice', 'uop_told'], array_values(array_intersect(['uop_notice', 'uop_told'], wp_removable_query_args())));
        foreach (['medical' => 'personal', 'sensitive' => 'personal', 'personal' => 'personal', 'internal' => 'internal', 'public' => 'public'] as $ceiling => $start) {
            $page = $this->page($this->fields, $this->responsible('org_manager', $ceiling));
            self::assertSame(1, preg_match('/<select id="uop-field-level".*?<\/select>/s', $page, $select), $ceiling);
            self::assertSame(1, preg_match_all('/<option value="([a-z]+)" selected=/', $select[0], $chosen), $ceiling);
            self::assertSame($start, $chosen[1][0], $ceiling);
        }
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $page = $this->page($this->fields, $manager, ['uop_notice' => 'identity']);
        foreach (['Profilfelder der Organisation</caption>', '>Sieht nichts und ändert nichts</option>'] as $expected) self::assertStringContainsString($expected, $page);
        self::assertStringNotContainsString('Sieht und ändert nicht', $page);
        self::assertStringNotContainsString('behält deine Eingabe nicht', $page);
        $page = $this->page($this->consents, $manager, ['uop_notice' => 'text']);
        foreach (['Einwilligungstexte der Organisation</caption>', 'ohne Tabulatoren oder andere Steuerzeichen'] as $expected) self::assertStringContainsString($expected, $page);
    }

    /**
     * Second review R-12, ADR 322 no. 5: a refused entry stays. The page answers in the same request with the
     * refusal and with everything that was entered, in the form it was sent from; nothing of it is in an address.
     * A step that worked, a form that is old and a page that is not available lead on as before.
     */
    public function test_a_refused_entry_stays_in_its_form(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $this->trap();
        $before = $this->state();
        // A new field: every entry comes back, the choices included, and what looks like markup stays text.
        $entry = ['key' => 'Not &amp; Key', 'type' => 'select', 'label' => 'Size & <b>fit</b> &#8211; &amp;', 'sensitivity' => 'sensitive', 'subject' => 'view', 'delegate' => 'both', 'purpose' => 'Clothing "sizes"', 'note' => "First line\r\nSecond line", 'retention' => 'short_term', 'options' => "S\r\nM\r\nL"];
        $page = $this->send($this->fields, $manager, ['field' => '', 'step' => 'define'] + $entry);
        self::assertRefused('Enter a key of lower-case letters, digits and underscores', $page);
        self::assertSame($before, $this->state());
        // Character for character: "&amp;" was typed as five characters and is shown as five, not as "&".
        self::assertSame('Not &amp; Key', self::shown('/name="key" value="(.*?)"/s', $page));
        self::assertSame('Size & <b>fit</b> &#8211; &amp;', self::shown('/name="label" value="(.*?)"/s', $page));
        self::assertStringNotContainsString('<b>fit</b>', $page);
        self::assertSame('Clothing "sizes"', self::shown('/name="purpose" value="(.*?)"/s', $page));
        self::assertSame('short_term', self::shown('/name="retention" value="(.*?)"/s', $page));
        self::assertSame("S\nM\nL", self::shown('/<textarea id="uop-field-options"[^>]*>(.*?)<\/textarea>/s', $page));
        self::assertSame("First line\nSecond line", self::shown('/<textarea[^>]*name="note"[^>]*>(.*?)<\/textarea>/s', $page));
        foreach (['uop-field-type' => 'select', 'uop-field-level' => 'sensitive'] as $id => $value) {
            self::assertSame(1, preg_match('/<select id="' . $id . '".*?<\/select>/s', $page, $select), $id);
            self::assertSame(1, preg_match_all('/<option value="([a-z_]+)" selected=/', $select[0], $chosen), $id);
            self::assertSame($value, $chosen[1][0], $id);
        }
        foreach (['subject' => 'view', 'delegate' => 'both'] as $name => $value) {
            self::assertSame(1, preg_match('/<select[^>]*name="' . $name . '".*?<\/select>/s', $page, $select), $name);
            self::assertSame(1, preg_match_all('/<option value="([a-z_]+)" selected=/', $select[0], $chosen), $name);
            self::assertSame($value, $chosen[1][0], $name);
        }
        // The form posts to the page itself and carries no "action" for admin-post.php.
        self::assertStringContainsString('<form method="post" action="' . esc_url(FieldScreen::url()) . '"', $page);
        self::assertStringNotContainsString('admin-post.php', $page);
        self::assertStringNotContainsString('name="action"', $page);

        // A field that exists: the refused change is shown on the page of the field, the stored row is as it was.
        $field = $this->field($manager, 'phone', ['label' => 'Phone']);
        $shown = ['state' => $this->state_of($field), 'label' => "Two\nlines", 'sensitivity' => 'personal', 'subject' => 'both', 'delegate' => 'none', 'purpose' => 'To call back', 'note' => '', 'retention' => '', 'options' => ''];
        $page = $this->send($this->fields, $manager, ['field' => $field, 'step' => 'change'] + $shown);
        self::assertRefused('Enter a key of lower-case letters, digits and underscores', $page);
        self::assertSame('Phone', self::shown('/<h2>(.*?)<\/h2>/s', $page), 'The heading says what is stored.');
        self::assertSame('To call back', self::shown('/name="purpose" value="(.*?)"/s', $page));
        self::assertSame('Phone', $this->row($field)['label']);
        // A form that is old is not an entry to keep: the page shows what is stored now.
        $answer = $this->send($this->fields, $manager, ['field' => $field, 'step' => 'change', 'state' => str_repeat('0', 64), 'label' => 'Telephone'] + $shown);
        self::assertMatchesRegularExpression('/field=' . $field . '&uop_told=[0-9a-f]+&uop_notice=stale$/', $answer);
        // A step that worked leads on.
        self::assertMatchesRegularExpression('/field=' . $field . '&uop_told=[0-9a-f]+&uop_notice=saved$/', $this->send($this->fields, $manager, ['field' => $field, 'step' => 'change', 'label' => 'Telephone'] + $shown));

        // Consent texts: key and title of a new one, the title of one that exists, and the text of a version.
        $before = $this->state();
        $page = $this->send($this->consents, $manager, ['consent' => '', 'step' => 'create', 'key' => 'Photos &lt;!', 'title' => 'Photos &amp; <i>films</i> &#8211;']);
        self::assertRefused('Enter a key of lower-case letters, digits and underscores that begins with a letter.', $page);
        self::assertSame('Photos &lt;!', self::shown('/name="key" value="(.*?)"/s', $page));
        self::assertSame('Photos &amp; <i>films</i> &#8211;', self::shown('/name="title" value="(.*?)"/s', $page));
        self::assertStringNotContainsString('<i>films</i>', $page);
        self::assertStringContainsString('<form method="post" action="' . esc_url(ConsentScreen::url()) . '"', $page);
        self::assertStringNotContainsString('admin-post.php', $page);
        self::assertSame($before, $this->state());
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Photos'])['consent'];
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'rename', 'title' => "A\ttab"]);
        self::assertRefused('Enter a title of at most 191 characters', $page);
        self::assertSame('Photos', self::shown('/<h2>(.*?)<\/h2>/s', $page));
        $draft = "Too short <b>\r\nand with a tag";
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $draft]);
        self::assertRefused('The text has to be plain text of at least 20 characters', $page);
        self::assertSame("Too short <b>\nand with a tag", self::shown('/<textarea id="uop-consent-content"[^>]*>(.*?)<\/textarea>/s', $page));
        self::assertSame('Photos', self::shown('/name="title" value="(.*?)"/s', $page), 'The other form of the page shows what is stored.');
        self::assertSame([], $this->versions($consent));
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'rename', 'title' => "A\ttab &amp; more"]);
        self::assertSame('A' . "\t" . 'tab &amp; more', self::shown('/name="title" value="(.*?)"/s', $page));

        // Second review of 0.3-G, T-11: a NUL character, which nobody types, is refused like every control character. The
        // entry comes back without it: no page carries that character.
        $before = $this->state();
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => "A text of enough length \0with a character no page may carry."]);
        self::assertRefused('The text has to be plain text of at least 20 characters', $page);
        self::assertStringNotContainsString("\0", $page);
        self::assertSame('A text of enough length with a character no page may carry.', self::shown('/<textarea id="uop-consent-content"[^>]*>(.*?)<\/textarea>/s', $page));
        self::assertSame([], $this->versions($consent));
        foreach ([[$this->consents, ['consent' => '', 'step' => 'create', 'key' => "pho\0tos", 'title' => "Pho\0tos", 'template' => "x\0y"]], [$this->fields, ['field' => '', 'step' => 'define', 'key' => "si\0ze", 'label' => "Si\0ze", 'purpose' => "\0", 'note' => "a\0b", 'options' => "S\0\nM"] + $entry]] as [$screen, $sent]) {
            $page = $this->send($screen, $manager, $sent);
            self::assertStringStartsNotWith('to ', $page);
            self::assertStringContainsString('<div class="notice notice-error" role="alert">', $page);
            self::assertStringNotContainsString("\0", $page);
        }
        self::assertSame($before, $this->state());

        // Second review of 0.3-G, T-07: somebody else published a version in the meantime. Unlike a profile field, the text
        // stays in the form: a text of many lines is not lost. The page says what happened, shows the other version below
        // and counts from it; publishing again is a second decision.
        $theirs = 'The version somebody else published in the meantime.';
        self::assertSame('published', $this->consent_step($this->responsible('org_manager', 'medical'), $consent, 'publish', ['version' => '0', 'content' => $theirs])['notice']);
        $mine = "My own text of a consent,\nwritten over a long afternoon.";
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $mine]);
        self::assertRefused('Somebody else published a version in the meantime. Read it below and publish again if your text is still needed. Nothing was changed.', $page);
        self::assertSame($mine, self::shown('/<textarea id="uop-consent-content"[^>]*>(.*?)<\/textarea>/s', $page));
        self::assertSame('1', self::shown('/name="version" value="([0-9]+)"/', $page), 'The form counts from the version that is shown now.');
        self::assertStringContainsString($theirs, $page);
        self::assertSame([$theirs], array_column($this->versions($consent), 'content'));
        self::assertMatchesRegularExpression('/consent=' . $consent . '&uop_told=[0-9a-f]+&uop_notice=published$/', $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '1', 'content' => $mine]));
        self::assertSame([$theirs, $mine], array_column($this->versions($consent), 'content'));

        // Only a form that was sent is received: a request that merely asks for the page changes nothing, whatever it carries.
        $before = $this->state();
        foreach ([[$this->fields, ['field' => '', 'step' => 'define'] + self::entry('never_defined')], [$this->consents, ['consent' => '', 'step' => 'create', 'key' => 'never_created', 'title' => 'Never created']]] as [$screen, $sent]) {
            foreach (['GET', 'HEAD'] as $method) {
                $page = $this->send($screen, $manager, $sent, $method);
                self::assertStringStartsNotWith('to ', $page, $method);
                self::assertStringNotContainsString('class="notice', $page, $method);
            }
        }
        self::assertSame($before, $this->state());
        $draft = "Too short <b>\r\nand with a tag";
        // Somebody who may not change anything gets no entry back: the answer is the one for a page that is not there.
        $none = $this->responsible('viewer');
        self::assertMatchesRegularExpression('/page=uop-consents&uop_told=[0-9a-f]+&uop_notice=unavailable$/', $this->send($this->consents, $none, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $draft]));
        self::assertMatchesRegularExpression('/page=uop-profile-fields&uop_told=[0-9a-f]+&uop_notice=unavailable$/', $this->send($this->fields, $none, ['field' => $field, 'step' => 'change'] + $shown));

        // The German page says the same.
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $page = $this->send($this->consents, $manager, ['consent' => $consent, 'step' => 'publish', 'version' => '0', 'content' => $draft]);
        self::assertStringContainsString('ohne Tabulatoren oder andere Steuerzeichen', $page);
        self::assertSame("Too short <b>\nand with a tag", self::shown('/<textarea id="uop-consent-content"[^>]*>(.*?)<\/textarea>/s', $page));
    }

    /**
     * Second review R-07: a field can carry the key of a prepared field and a lower protection level than
     * that one has, for example "allergies" as "personal". The page of the field says so to everybody who
     * opens it; whether it is the same question is for somebody who reaches the higher level to judge.
     */
    public function test_a_field_below_the_level_of_its_prepared_namesake_is_pointed_out(): void {
        $limited = $this->responsible('org_manager', 'personal');
        $manager = $this->responsible('org_manager', 'medical');
        $low = $this->field($limited, 'allergies', ['type' => 'textarea']);
        $said = 'The prepared field with this key has the protection level “Medical”. This field has the level “Personal”, so more people of the organization read its answers.';
        foreach ([$limited, $manager] as $account) {
            $page = $this->page($this->fields, $account, ['field' => $low]);
            self::assertStringContainsString('<div class="notice notice-warning inline"><p>' . $said, $page);
        }
        // At the level of the prepared field or above it, and for a key no prepared field has, there is nothing to say.
        $same = $this->field($manager, 'medication', ['type' => 'textarea', 'sensitivity' => 'medical']);
        $higher = $this->field($manager, 'phone', ['sensitivity' => 'sensitive']);
        $own = $this->field($limited, 'favourite_colour', ['sensitivity' => 'public']);
        foreach ([$same, $higher, $own] as $field) self::assertStringNotContainsString('The prepared field with this key', $this->page($this->fields, $manager, ['field' => $field]));
        // Raised by somebody who reaches the level, the hint goes.
        $shown = ['state' => $this->state_of($low), 'label' => 'Synthetic allergies', 'sensitivity' => 'medical', 'subject' => 'both', 'delegate' => 'none', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
        self::assertSame('saved', $this->field_step($manager, $low, 'change', $shown)['notice']);
        self::assertStringNotContainsString('The prepared field with this key', $this->page($this->fields, $manager, ['field' => $low]));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $health = $this->field($limited, 'health_insurance');
        self::assertStringContainsString('Das vorbereitete Feld mit diesem Schlüssel hat die Schutzstufe „Sensibel“. Dieses Feld hat die Stufe „Persönlich“', $this->page($this->fields, $limited, ['field' => $health]));
    }

    /**
     * Second review R-04: two accounts publish at the same moment. The second session stores its version after
     * this request has passed its checks and before it takes the lock; this request is told that its form is old,
     * and both wordings are never numbered the same.
     */
    public function test_two_accounts_publishing_at_once_get_two_answers(): void {
        $manager = $this->responsible('org_manager');
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'photos', 'title' => 'Photos'])['consent'];
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        $definition = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'consent_definitions', PublicId::from_string($consent)->to_binary()])[0]['id'];
        // How often the step asks WordPress for a right before it takes the lock: a form that is old is refused right after it.
        $calls = 0;
        $counter = static function ($caps) use (&$calls) { ++$calls; return $caps; };
        add_filter('user_has_cap', $counter);
        self::assertSame('stale', $this->consent_step($manager, $consent, 'publish', ['version' => '99', 'content' => 'Synthetic consent text, counted wording.'])['notice']);
        remove_filter('user_has_cap', $counter);
        self::assertGreaterThan(0, $calls);
        // The other session has a connection of its own and commits at once.
        $other = new \mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
        $other->set_charset('utf8mb4');
        $rival = 'Synthetic consent text, wording of the other session.';
        $seen = 0;
        $table = $this->prefix;
        $hook = static function ($caps) use (&$seen, $calls, $other, $table, $definition, $rival) {
            if (++$seen === $calls) {
                $statement = $other->prepare("INSERT INTO {$table}consent_versions (public_id, definition_id, version, content, document_hash, published_by_user_id, published_at) VALUES (?, ?, 2, ?, ?, 1, '2030-01-02 03:04:06')");
                $id = PublicId::generate()->to_binary();
                $hash = hash('sha256', $rival, true);
                $statement->bind_param('siss', $id, $definition, $rival, $hash);
                $statement->execute();
                $other->query("UPDATE {$table}consent_definitions SET current_version_id = " . (int) $other->insert_id . ' WHERE id = ' . $definition);
            }
            return $caps;
        };
        add_filter('user_has_cap', $hook);
        try {
            $answer = $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => 'Synthetic consent text, my own second wording.']);
        } finally {
            remove_filter('user_has_cap', $hook);
            $other->close();
        }
        // MariaDB from 11.8 on ends the transaction when it meets the row of the other session; the step is then done again
        // from the start, asks for its rights again and answers from what is stored now.
        self::assertGreaterThanOrEqual($calls, $seen, 'The other session did not get its turn.');
        self::assertSame(['notice' => 'stale', 'consent' => $consent], $answer);
        self::assertSame([[1, self::TEXT], [2, $rival]], array_map(static fn(array $version): array => [$version['version'], $version['content']], $this->versions($consent)));
    }

    /** Second review R-03 (F04, F05): the state a form sends back covers the protection level and what person and representative may do. */
    public function test_an_old_form_does_not_overwrite_a_new_level_or_new_rights(): void {
        $admin = $this->admin->user_id;
        $field = $this->field($admin, 'stale_probe', ['subject' => 'both', 'delegate' => 'both']);
        $entry = static fn(array $more): array => $more + ['label' => 'Synthetic stale_probe', 'sensitivity' => 'personal', 'subject' => 'both', 'delegate' => 'both', 'purpose' => '', 'note' => '', 'retention' => '', 'options' => ''];
        $old = $this->state_of($field);
        self::assertSame('saved', $this->field_step($admin, $field, 'change', $entry(['state' => $old, 'sensitivity' => 'medical']))['notice']);
        self::assertSame('stale', $this->field_step($admin, $field, 'change', $entry(['state' => $old, 'label' => 'From the old form']))['notice'], 'An old form after the protection level changed.');
        self::assertSame('medical:1111:active', $this->flags($field));
        $old = $this->state_of($field);
        self::assertSame('saved', $this->field_step($admin, $field, 'change', $entry(['state' => $old, 'sensitivity' => 'medical', 'subject' => 'none', 'delegate' => 'none']))['notice']);
        self::assertSame('stale', $this->field_step($admin, $field, 'change', $entry(['state' => $old, 'sensitivity' => 'medical', 'label' => 'From the old form']))['notice'], 'An old form after the field was closed.');
        self::assertSame('medical:0000:active', $this->flags($field));
    }

    /** Second review R-03 (R04, C04, E13): the longest text fits and one byte more does not; an archived consent text gets no version. */
    public function test_the_longest_text_and_an_archived_text(): void {
        $manager = $this->responsible('org_manager');
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'long', 'title' => 'Long'])['consent'];
        self::assertSame('text', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => str_repeat('a', ConsentRules::MAX_BYTES + 1)])['notice']);
        self::assertSame('text', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => str_repeat('ä', ConsentRules::MAX_BYTES / 2) . 'a'])['notice'], 'The limit counts bytes.');
        self::assertSame([], $this->versions($consent));
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => str_repeat('a', ConsentRules::MAX_BYTES)])['notice']);
        self::assertSame('archived', $this->consent_step($manager, $consent, 'archive')['notice']);
        self::assertSame('unavailable', $this->consent_step($manager, $consent, 'publish', ['version' => '1', 'content' => self::TEXT])['notice']);
        self::assertCount(1, $this->versions($consent), 'An archived consent text got a new version.');
    }

    /** Second review R-03 (M03): who manages the privacy settings but no forms reads no title of a form, in the list either. */
    public function test_the_list_names_forms_only_to_who_manages_forms(): void {
        $service = $this->kernel->get(ConsentService::class);
        $forms = $this->kernel->get(FormService::class);
        $reading = $this->kernel->get(ConsentReadService::class);
        $privacy = $this->account('');
        (new \WP_User($privacy))->add_cap('read');
        (new \WP_User($privacy))->add_cap('uop_manage_privacy');
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $privacy, 'org_manager', 'organization', 0, 'personal', self::NOW, CorrelationId::generate());
        // With the responsibility the plugin gave the role of the same name (ADR 322 no. 3). This website took it
        // away again: the account keeps the one right for consent texts and has none for forms.
        (new \WP_User($privacy))->remove_role('uop_org_manager');
        self::assertFalse(user_can($privacy, 'uop_manage_forms'));
        $consent = $service->create($this->admin, $this->scope, 'alpha', 'Alpha', self::NOW, CorrelationId::generate());
        $service->publish($this->admin, $this->scope, $consent, 0, self::TEXT, self::NOW, CorrelationId::generate());
        $form = $forms->create($this->admin, $this->scope, 'secret', 'Synthetic secret form title', 'event', ['schema_version' => 1, 'fields' => [['key' => 'c', 'type' => 'consent', 'label' => 'C', 'required' => true, 'consent_definition_public_id' => $consent->to_string()]]], self::NOW, CorrelationId::generate());
        $forms->publish($this->admin, $this->scope, $form, 1, self::NOW, CorrelationId::generate());
        $service->publish($this->admin, $this->scope, $consent, 1, self::TEXT . ' Second.', self::NOW, CorrelationId::generate());
        self::assertTrue($reading->may_manage(new Actor($privacy), $this->scope));
        $list = $reading->definitions(new Actor($privacy), $this->scope);
        self::assertIsArray($list);
        self::assertSame(1, $list[0]['forms_behind']);
        self::assertSame([], $list[0]['forms'], 'Titles of forms in the list for an account that manages no forms.');
        self::assertSame([], $reading->definition(new Actor($privacy), $this->scope, $consent)['forms']);
        self::assertStringNotContainsString('Synthetic secret form title', (string) wp_json_encode($list));
        self::assertSame('Synthetic secret form title', $reading->definitions($this->admin, $this->scope)[0]['forms'][0]['title']);
    }

    /** Second review R-03 (E05, E06): a form of another organization does not count here, and a version of there does not count here. */
    public function test_forms_and_versions_of_another_organization_do_not_count(): void {
        $service = $this->kernel->get(ConsentService::class);
        $forms = $this->kernel->get(FormService::class);
        $reading = $this->kernel->get(ConsentReadService::class);
        $make = function (OrgScope $scope, string $key) use ($service): PublicId {
            $id = $service->create($this->admin, $scope, $key, ucfirst($key), self::NOW, CorrelationId::generate());
            $service->publish($this->admin, $scope, $id, 0, self::TEXT, self::NOW, CorrelationId::generate());
            return $id;
        };
        $form = function (OrgScope $scope, string $key, PublicId $consent) use ($forms): PublicId {
            $id = $forms->create($this->admin, $scope, $key, 'Synthetic form ' . $key, 'event', ['schema_version' => 1, 'fields' => [['key' => 'c', 'type' => 'consent', 'label' => 'C', 'required' => true, 'consent_definition_public_id' => $consent->to_string()]]], self::NOW, CorrelationId::generate());
            $forms->publish($this->admin, $scope, $id, 1, self::NOW, CorrelationId::generate());
            return $id;
        };
        $first = fn(PublicId $consent): string => PublicId::from_binary((string) $this->db->rows('SELECT v.public_id FROM %i v INNER JOIN %i d ON d.id = v.definition_id WHERE d.public_id = %b AND v.version = 1', [$this->prefix . 'consent_versions', $this->prefix . 'consent_definitions', $consent->to_binary()])[0]['public_id'])->to_string();
        $point = fn(PublicId $form, string $version) => $this->db->execute('UPDATE %i v INNER JOIN %i f ON f.current_version_id = v.id SET v.schema_json = %s WHERE f.public_id = %b', [$this->prefix . 'form_versions', $this->prefix . 'forms', wp_json_encode(['schema_version' => 1, 'fields' => [['key' => 'c', 'type' => 'consent', 'consent_version_public_id' => $version]]]), $form->to_binary()]);
        $here = $make($this->scope, 'alpha');
        $there = $make($this->other, 'alpha');
        $home = $form($this->scope, 'home', $here);
        $abroad = $form($this->other, 'abroad', $there);
        foreach ([[$this->scope, $here], [$this->other, $there]] as [$scope, $id]) $service->publish($this->admin, $scope, $id, 1, self::TEXT . ' Second.', self::NOW, CorrelationId::generate());
        self::assertSame([1, 1], [$reading->definitions($this->admin, $this->scope)[0]['forms_behind'], $reading->definitions($this->admin, $this->other)[0]['forms_behind']]);
        // By hand: the form of the other organization names the first version of here, the form of here the first version of there.
        $point($abroad, $first($here));
        $point($home, $first($there));
        $list = $reading->definitions($this->admin, $this->scope);
        self::assertSame(0, $list[0]['forms_behind'], 'A form of another organization counts here.');
        self::assertSame([], $list[0]['forms']);
        $list = $reading->definitions($this->admin, $this->other);
        self::assertSame(0, $list[0]['forms_behind'], 'A version of here counts there.');
        self::assertSame([], $list[0]['forms']);
        self::assertSame(0, $reading->definition($this->admin, $this->other, $there)['forms_behind']);
    }

    /** Second review R-03 (K04, P09, P15): the levels of the prepared fields, the levels a form offers, and a refusal shown as one. */
    public function test_levels_offered_and_refusals_shown(): void {
        $levels = array_map(static fn(array $field): string => $field['sensitivity'], Catalog::fields());
        self::assertCount(13, $levels);
        foreach (['identity_document', 'health_insurance', 'diet'] as $key) self::assertSame('sensitive', $levels[$key], $key);
        foreach (['allergies', 'medication', 'health_notes'] as $key) self::assertSame('medical', $levels[$key], $key);
        self::assertSame('internal', $levels['internal_note']);
        $leader = $this->responsible('org_manager', 'personal');
        $field = $this->field($leader, 'offered');
        foreach ([[], ['field' => $field]] as $query) {
            $html = $this->page($this->fields, $leader, $query);
            self::assertSame(1, preg_match('/<select[^>]*name="sensitivity"[^>]*>(.*?)<\/select>/s', $html, $match));
            preg_match_all('/<option value="([a-z]+)"/', $match[1], $options);
            self::assertSame(['public', 'internal', 'personal'], $options[1], 'The levels a form offers end at the own one.');
        }
        foreach (['reach', 'stale', 'denied', 'unavailable', 'failed', 'second_manager', 'birth_level'] as $notice) {
            $html = $this->page($this->fields, $leader, ['uop_notice' => $notice]);
            self::assertStringContainsString('notice-error', $html, $notice);
            self::assertStringNotContainsString('notice-success', $html, $notice);
        }
        self::assertStringContainsString('notice-success', $this->page($this->fields, $leader, ['uop_notice' => 'defined']));
    }

    /** Second review R-03 (P21, P22): every control of both pages has a label, and the choice of the level its help. */
    public function test_every_control_has_a_label(): void {
        $leader = $this->responsible('org_manager', 'personal');
        $field = $this->field($leader, 'labelled');
        $consent = $this->consent_step($leader, '', 'create', ['key' => 'labelled', 'title' => 'Labelled'])['consent'];
        $pages = ['new field' => [$this->fields, []], 'field' => [$this->fields, ['field' => $field]], 'new consent text' => [$this->consents, []], 'consent text' => [$this->consents, ['consent' => $consent]]];
        foreach ($pages as $name => [$screen, $query]) {
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $this->page($screen, $leader, $query) . '</body>');
            $xpath = new \DOMXPath($document);
            $controls = $xpath->query('//input[not(@type="hidden") and not(@type="submit")] | //select | //textarea');
            self::assertGreaterThan(0, $controls->length, $name);
            foreach ($controls as $control) {
                $id = $control->getAttribute('id');
                $labelled = ('' !== $id && $xpath->query('//label[@for="' . $id . '"]')->length > 0) || $xpath->query('ancestor::label', $control)->length > 0 || '' !== $control->getAttribute('aria-label') || '' !== $control->getAttribute('aria-labelledby');
                self::assertTrue($labelled, $name . ': no label for ' . $control->nodeName . ' name=' . $control->getAttribute('name'));
            }
            foreach ($xpath->query('//select[@name="sensitivity"]') as $select) {
                $help = $select->getAttribute('aria-describedby');
                self::assertNotSame('', $help, $name . ': the choice of the level has no help.');
                self::assertSame(1, $xpath->query('//*[@id="' . $help . '"]')->length, $name);
            }
        }
    }

    /** Second review R-03 (P17, P18, Q05): hostile values in the tables are escaped in the view without a form and in the wording of a version too. */
    public function test_hostile_rows_are_escaped_in_the_view_without_a_form(): void {
        $x = static fn(string $tag): string => '"\'><img src=x onerror=probe_' . $tag . '>';
        $above = $this->field($this->admin->user_id, 'above', ['sensitivity' => 'medical', 'type' => 'select', 'options' => "One\nTwo"]);
        $this->db->execute('UPDATE %i SET privacy_purpose = %s, settings_json = %s WHERE organization_id = %d', [$this->prefix . 'profile_fields', $x('purpose'), wp_json_encode(['options' => [$x('opt1'), $x('opt2')]]), $this->scope->id]);
        $html = $this->page($this->fields, $this->responsible('org_manager', 'personal'), ['field' => $above]);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('probe_purpose', $html);
        self::assertStringContainsString('probe_opt1', $html);
        self::assertSame(0, preg_match('/<img[^>]*probe_/', $html), 'The view without a form prints purpose or options raw.');
        $manager = $this->responsible('org_manager');
        $consent = $this->consent_step($manager, '', 'create', ['key' => 'hostile', 'title' => 'T'])['consent'];
        self::assertSame('published', $this->consent_step($manager, $consent, 'publish', ['version' => '0', 'content' => self::TEXT])['notice']);
        $this->db->execute('UPDATE %i SET content = %s', [$this->prefix . 'consent_versions', $x('content')]);
        $html = $this->page($this->consents, $manager, ['consent' => $consent]);
        self::assertStringContainsString('probe_content', $html);
        self::assertSame(0, preg_match('/<img[^>]*probe_/', $html), 'The wording of a version is printed raw.');
    }
}
