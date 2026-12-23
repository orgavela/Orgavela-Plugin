<?php
namespace UOP\Tests\Integration;

use RuntimeException;
use UOP\Application\Consent\ConsentService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\AssignmentService;
use UOP\Application\Policy\Actor;
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{ConsentReadService, FormReadService};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Installer, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{AdminMenu, EventPostType, FormScreen, StepNotice};

/**
 * Roadmap package 0.3-F on the booted plugin: the form editor, with WordPress roles, a second organization and a
 * real database (evaluation findings M3-08 and F3-10, ADR 321). Synthetic data only.
 */
final class FormScreenTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private const NOBODY = ['notice' => 'unavailable', 'form' => '', 'field' => '', 'errors' => [], 'focus' => '', 'at' => ''];
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private FormScreen $screen;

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
        $this->screen = $this->kernel->get(FormScreen::class);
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
        unset($_SERVER['REQUEST_METHOD']);
        Bootstrap::deactivate();
    }

    /** @return array{cost: int} The test accounts never log in; a cheap password hash keeps creating them fast. */
    public static function cheap_hash(): array {
        return ['cost' => 4];
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_e_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'e_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, ?OrgScope $scope = null): int {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, 'organization', 0, 'personal', self::NOW, CorrelationId::generate());
        return $id;
    }

    /** @return array<string, mixed> The stored row of a form. */
    private function row(string $form): array {
        try { $id = PublicId::from_string($form)->to_binary(); } catch (\InvalidArgumentException) { return []; }
        return $this->db->rows('SELECT * FROM %i WHERE public_id = %b', [$this->prefix . 'forms', $id])[0] ?? [];
    }

    /** One step of the page as an account, with the revision the page would show unless another one is given. */
    private function step(int $account, string $form, string $step, array $more = []): array {
        return $this->screen->process($account, array_map('strval', $more) + ['form' => $form, 'step' => $step, 'revision' => (string) ($this->row($form)['draft_revision'] ?? 0)]);
    }

    /** A form created through the page. */
    private function form(int $account, string $title = 'Synthetic Camp', string $context = 'event', string $key = ''): string {
        $answer = $this->step($account, '', 'create', ['title' => $title, 'context' => $context, 'key' => $key]);
        self::assertSame('created', $answer['notice'], $title);
        return $answer['form'];
    }

    /** What the form for a new field sends. */
    private static function entry(string $label, string $type = 'text', array $more = []): array {
        return $more + ['label' => $label, 'type' => $type, 'required' => '', 'options' => '', 'consent' => '', 'key' => ''];
    }

    /** A field added through the page. @return string Its key. */
    private function add(int $account, string $form, string $label, string $type = 'text', array $more = []): string {
        $answer = $this->step($account, $form, 'add', self::entry($label, $type, $more));
        self::assertSame('added', $answer['notice'], $label . ': ' . json_encode($answer));
        return $answer['at'];
    }

    /** What the form of a field sends when nothing but the given entries is touched. */
    private function change(int $account, string $form, string $field, array $more = []): array {
        $stored = $this->field($form, $field);
        return $this->step($account, $form, 'change', $more + ['field' => $field, 'label' => $stored['label'] ?? '', 'required' => ($stored['required'] ?? false) ? '1' : '', 'options' => implode("\n", array_filter((array) ($stored['options'] ?? []), 'is_string')), 'consent' => $stored['consent_definition_public_id'] ?? '', 'mode' => isset($stored['visible_when']) ? 'keep' : 'none', 'on' => '', 'operator' => '', 'value' => '', 'age_operator' => '', 'age' => '']);
    }

    /** @return list<array<string, mixed>> The fields of the stored draft. */
    private function fields(string $form): array {
        return json_decode((string) $this->row($form)['draft_schema_json'], true)['fields'];
    }

    /** @return array<string, mixed> One field of the stored draft. */
    private function field(string $form, string $key): array {
        foreach ($this->fields($form) as $field) if ($field['key'] === $key) return $field;
        return [];
    }

    /** @return list<string> */
    private function keys(string $form): array {
        return array_column($this->fields($form), 'key');
    }

    /** The page as an account sees it. */
    private function page(int $account, array $query = []): string {
        wp_set_current_user($account);
        $_GET = array_map('strval', $query);
        // A notice counts only with its seal; the helper gives it the one the page itself would have written.
        if (isset($_GET['uop_notice']) && !isset($_GET['uop_told'])) $_GET['uop_told'] = StepNotice::seal(FormScreen::PAGE, sanitize_key($_GET['uop_notice']), $_GET);
        ob_start();
        try { $this->screen->render(); } finally { $html = (string) ob_get_clean(); $_GET = []; wp_set_current_user(0); }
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
    private function send(int $account, array $fields, ?string $nonce = null, array $query = []): string {
        $screen = new FormScreen($this->kernel->get(FormReadService::class), $this->kernel->get(FormService::class), $this->kernel->get(ConsentReadService::class), $this->kernel->get(Clock::class));
        wp_set_current_user($account);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = array_map('strval', $query);
        $_POST = wp_slash(array_map('strval', $fields) + ['_wpnonce' => $nonce ?? wp_create_nonce(FormScreen::ACTION . '_' . (string) ($fields['form'] ?? ''))]);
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

    /** A consent text of the organization, with a published version unless told otherwise. */
    private function consent(string $key, string $title, bool $published = true, ?OrgScope $scope = null): string {
        $consents = $this->kernel->get(ConsentService::class);
        $id = $consents->create($this->admin, $scope ?? $this->scope, $key, $title, self::NOW, CorrelationId::generate());
        if ($published) $consents->publish($this->admin, $scope ?? $this->scope, $id, 0, 'Synthetic consent text for ' . $key . ', long enough to be one.', self::NOW, CorrelationId::generate());
        return $id->to_string();
    }

    /** Everything a refused step may not change. */
    private function state(): string {
        $state = [];
        foreach (['forms', 'form_versions', 'consent_definitions', 'consent_versions', 'profile_fields', 'audit_log', 'domain_events'] as $table) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY id ASC', [$this->prefix . $table]);
        }
        return md5(serialize($state));
    }

    /** @return int How often an action is in the audit log of the organization. */
    private function audited(string $action): int {
        return (int) $this->db->rows('SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND action = %s', [$this->prefix . 'audit_log', $this->scope->id, $action])[0]['n'];
    }

    /** What a browser shows for a piece of a page: the text with its character references resolved. */
    private static function shown(string $pattern, string $html): string {
        self::assertSame(1, preg_match($pattern, $html, $match), $pattern);
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function refused(string $form, array $errors, string $field = ''): array {
        return ['notice' => 'check', 'form' => $form, 'field' => $field, 'errors' => $errors, 'focus' => '', 'at' => ''];
    }

    /** Write a draft past every rule, as an older version of the plugin or another program might have left it. */
    private function plant(string $form, mixed $draft): void {
        $this->db->execute('UPDATE %i SET draft_schema_json = %s, draft_revision = draft_revision + 1 WHERE public_id = %b', [$this->prefix . 'forms', is_string($draft) ? $draft : json_encode($draft), PublicId::from_string($form)->to_binary()]);
    }

    /**
     * The way of an event manager through the editor: create a form without typing a key, add fields of several
     * types, choose a consent text from a list (M3-08: no UUID is typed), reorder with buttons and by position,
     * publish, change and publish again.
     */
    public function test_a_form_is_created_filled_reordered_and_published(): void {
        $manager = $this->responsible('event_manager');
        $photos = $this->consent('photos', 'Synthetic Photos');
        $form = $this->form($manager);
        self::assertSame(['synthetic_camp', 'Synthetic Camp', 'event', 'draft', '{"schema_version":1,"fields":[]}', 1], [$this->row($form)['form_key'], $this->row($form)['title'], $this->row($form)['context'], $this->row($form)['status'], $this->row($form)['draft_schema_json'], (int) $this->row($form)['draft_revision']]);
        // A key the page made gets a number when it is taken; a title without a letter to begin with gets a beginning.
        self::assertSame('synthetic_camp_2', $this->row($this->form($manager))['form_key']);
        self::assertSame('form_2031_camp', $this->row($this->form($manager, '2031 Camp'))['form_key']);
        self::assertSame('form', $this->row($this->form($manager, '!!!', 'organization'))['form_key']);
        self::assertSame('ubung_im_fruhling', $this->row($this->form($manager, 'Übung im Frühling'))['form_key']);
        self::assertSame('chosen', $this->row($this->form($manager, 'Synthetic Camp', 'event', 'chosen'))['form_key']);
        self::assertSame(self::refused('', ['key' => 'form_key_taken']), $this->step($manager, '', 'create', ['title' => 'Other title', 'context' => 'event', 'key' => 'chosen']));

        $first = $this->add($manager, $form, 'First name', 'text', ['required' => '1']);
        $diet = $this->add($manager, $form, 'Diet', 'select', ['options' => "Vegetarian\nVegan\r\n\r\n  Everything  "]);
        $again = $this->add($manager, $form, 'Diet');
        $swim = $this->add($manager, $form, 'May swim', 'checkbox');
        $consent = $this->add($manager, $form, '', 'consent', ['consent' => $photos, 'required' => '1']);
        self::assertSame(['first_name', 'diet', 'diet_2', 'may_swim', 'synthetic_photos'], [$first, $diet, $again, $swim, $consent]);
        self::assertSame([
            ['key' => 'first_name', 'type' => 'text', 'label' => 'First name', 'required' => true],
            ['key' => 'diet', 'type' => 'select', 'label' => 'Diet', 'required' => false, 'options' => ['Vegetarian', 'Vegan', 'Everything']],
            ['key' => 'diet_2', 'type' => 'text', 'label' => 'Diet', 'required' => false],
            ['key' => 'may_swim', 'type' => 'checkbox', 'label' => 'May swim', 'required' => false],
            ['key' => 'synthetic_photos', 'type' => 'consent', 'label' => 'Synthetic Photos', 'required' => true, 'consent_definition_public_id' => $photos],
        ], $this->fields($form));
        self::assertSame(6, (int) $this->row($form)['draft_revision']);
        self::assertSame(5, $this->audited('form.draft_saved'));

        // One row up or down: the page leads to the same button while the field can go further, and to the other one at the end of the way.
        $moved = fn(string $focus, string $key): array => ['notice' => 'moved', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => $focus, 'at' => $key];
        self::assertSame($moved('uop-up-may_swim', $swim), $this->step($manager, $form, 'move', ['field' => $swim, 'to' => 'up']));
        self::assertSame(['first_name', 'diet', 'may_swim', 'diet_2', 'synthetic_photos'], $this->keys($form));
        self::assertSame($moved('uop-up-may_swim', $swim), $this->step($manager, $form, 'move', ['field' => $swim, 'to' => 'up']));
        self::assertSame($moved('uop-down-may_swim', $swim), $this->step($manager, $form, 'move', ['field' => $swim, 'to' => 'up']));
        self::assertSame(['may_swim', 'first_name', 'diet', 'diet_2', 'synthetic_photos'], $this->keys($form));
        $before = $this->state();
        self::assertSame('unchanged', $this->step($manager, $form, 'move', ['field' => $swim, 'to' => 'up'])['notice'], 'The first field goes no further up.');
        self::assertSame('unchanged', $this->step($manager, $form, 'move', ['field' => $consent, 'to' => 'down'])['notice']);
        self::assertSame('unchanged', $this->step($manager, $form, 'move', ['field' => $consent, 'to' => '5'])['notice']);
        foreach (['0', '6', '1000', '2x', '', '-1', '1.0'] as $nowhere) {
            self::assertSame(self::refused($form, ['to' => 'to'], $consent), $this->step($manager, $form, 'move', ['field' => $consent, 'to' => $nowhere]), $nowhere);
        }
        self::assertSame($before, $this->state());
        self::assertSame($moved('uop-up-diet_2', $again), $this->step($manager, $form, 'move', ['field' => $again, 'to' => 'down']));
        self::assertSame($moved('uop-up-synthetic_photos', $consent), $this->step($manager, $form, 'move', ['field' => $consent, 'to' => 'down']));
        self::assertSame(['may_swim', 'first_name', 'diet', 'diet_2', 'synthetic_photos'], $this->keys($form));
        // By position, from the page of the field: the page leads to the row.
        self::assertSame($moved('uop-field-first_name', $first), $this->step($manager, $form, 'move', ['field' => $first, 'to' => '5']));
        self::assertSame($moved('uop-field-synthetic_photos', $consent), $this->step($manager, $form, 'move', ['field' => $consent, 'to' => '1']));
        self::assertSame(['synthetic_photos', 'may_swim', 'diet', 'diet_2', 'first_name'], $this->keys($form));

        // The pages: list, form with its rows and buttons, and the notice that says where the field is now.
        $list = $this->page($manager);
        self::assertStringContainsString('>Synthetic Camp <span class="screen-reader-text">(synthetic_camp)</span></a>', $list);
        self::assertStringContainsString('Draft, not published yet', $list);
        $shown = $this->page($manager, ['form' => $form, 'uop_notice' => 'moved', 'uop_at' => $swim]);
        self::assertStringContainsString('The field “May swim” is now at position 2 of 5.', $shown);
        self::assertMatchesRegularExpression('~<div[^>]*role="status"[^>]*><p>The field “May swim”~', $shown);
        self::assertSame(5, preg_match_all('~<tr id="uop-field-[a-z0-9_]+" tabindex="-1">~', $shown));
        self::assertStringNotContainsString('id="uop-up-synthetic_photos"', $shown, 'The first row has no way up.');
        self::assertStringContainsString('id="uop-down-synthetic_photos"', $shown);
        self::assertStringContainsString('id="uop-up-first_name"', $shown);
        self::assertStringNotContainsString('id="uop-down-first_name"', $shown, 'The last row has no way down.');
        self::assertStringContainsString('aria-label="Move “Diet” up"', $shown);
        self::assertStringContainsString('The form has 5 of at most 100 fields.', $shown);
        // The consent text is chosen by its title. No field of the page takes a public id as text.
        self::assertMatchesRegularExpression('~<select id="uop-form-consent" name="consent"[^>]*><option value="">None: the field is not a consent</option><option value="' . $photos . '">Synthetic Photos</option></select>~', $shown);

        // Publishing: the first version, the same content again, and the next version after a change.
        self::assertSame(['notice' => 'published', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => '', 'at' => ''], $this->step($manager, $form, 'publish'));
        $versions = fn(): array => $this->db->rows('SELECT v.version, v.schema_json FROM %i v INNER JOIN %i f ON f.id = v.form_id WHERE f.public_id = %b ORDER BY v.version ASC', [$this->prefix . 'form_versions', $this->prefix . 'forms', PublicId::from_string($form)->to_binary()]);
        self::assertCount(1, $versions());
        $pinned = json_decode((string) $versions()[0]['schema_json'], true)['fields'][0];
        self::assertSame($photos, $pinned['consent_definition_public_id']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $pinned['consent_version_public_id']);
        self::assertSame('published', $this->row($form)['status']);
        // The published version pins the wording of the consent; that alone is no change of the draft (walk through the pages of 0.3.0, G-2).
        self::assertStringNotContainsString('id="uop-form-pending"', $this->page($manager, ['form' => $form]));
        self::assertStringNotContainsString('id="uop-form-pending"', $shown, 'Before the first version the state says it already.');
        $before = $this->state();
        self::assertSame('same_version', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame($before, $this->state());
        self::assertSame(['notice' => 'saved', 'form' => $form, 'field' => $first, 'errors' => [], 'focus' => '', 'at' => ''], $this->change($manager, $form, $first, ['label' => 'Given name', 'required' => '']));
        self::assertSame(['key' => 'first_name', 'type' => 'text', 'label' => 'Given name', 'required' => false], $this->field($form, $first));
        self::assertStringContainsString('<p id="uop-form-pending"><strong>The draft below has changes that are not published yet.</strong> Until you publish it, the published version stays in use.</p>', $this->page($manager, ['form' => $form]));
        $before = $this->state();
        self::assertSame('unchanged', $this->change($manager, $form, $first)['notice']);
        self::assertSame($before, $this->state());
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame([1, 2], array_map('intval', array_column($versions(), 'version')));
        self::assertStringContainsString('"label":"First name"', (string) $versions()[0]['schema_json'], 'The first version is what it was.');
        self::assertStringContainsString('Version 2 is published', $this->page($manager, ['form' => $form]));
        self::assertStringNotContainsString('id="uop-form-pending"', $this->page($manager, ['form' => $form]));
        self::assertStringContainsString('<td>Published</td>', $this->page($manager));
    }

    /**
     * F3-10, "no errors at the field": what a rule refuses comes back with the message at its control, and nothing
     * is stored. Labels and options are lines a person can read (issue 123, second review R-08).
     */
    public function test_what_a_rule_refuses_is_named_at_its_control(): void {
        $manager = $this->responsible('event_manager');
        $photos = $this->consent('photos', 'Synthetic Photos');
        $draft = $this->consent('draft_only', 'Synthetic Unpublished', false);
        $archived = $this->consent('archived', 'Synthetic Archived');
        $this->kernel->get(ConsentService::class)->archive($this->admin, $this->scope, PublicId::from_string($archived), true, self::NOW, CorrelationId::generate());
        $foreign = $this->consent('foreign', 'Synthetic Foreign', true, $this->other);
        $form = $this->form($manager);
        $this->add($manager, $form, 'First name');
        $this->add($manager, $form, 'Photos', 'consent', ['consent' => $photos]);
        $cases = [
            'no label' => [['label' => ''], ['label' => 'label']],
            'a label nobody sees' => [['label' => "\u{200B}\u{200B}"], ['label' => 'label']],
            'a control character' => [['label' => "Sy\x07nthetic"], ['label' => 'label']],
            'a line break' => [['label' => "Synthetic\nLabel"], ['label' => 'label']],
            'a direction mark' => [['label' => "Synthetic \u{202E}lebaL"], ['label' => 'label']],
            'a label of 192 characters' => [['label' => str_repeat('a', 192)], ['label' => 'label']],
            'a key with capitals' => [['key' => 'Bad Key'], ['key' => 'key']],
            'a key of 101 characters' => [['key' => str_repeat('a', 101)], ['key' => 'key']],
            'a key that is taken' => [['key' => 'first_name'], ['key' => 'key_taken']],
            'options on a text' => [['options' => "A\nB"], ['options' => 'options_none']],
            'a choice without options' => [['type' => 'select'], ['options' => 'options_needed']],
            'an option twice' => [['type' => 'radio', 'options' => "A\nA"], ['options' => 'options']],
            'an option nobody sees' => [['type' => 'radio', 'options' => "A\n\u{200B}"], ['options' => 'options']],
            'an option with a direction mark' => [['type' => 'radio', 'options' => "A\nB\u{202E}"], ['options' => 'options']],
            '101 options' => [['type' => 'multiselect', 'options' => implode("\n", range(1, 101))], ['options' => 'options']],
            'an option of 101 characters' => [['type' => 'select', 'options' => str_repeat('a', 101)], ['options' => 'options']],
            'a consent without a text' => [['type' => 'consent'], ['consent' => 'consent_needed']],
            'a consent text without a version' => [['type' => 'consent', 'consent' => $draft], ['consent' => 'consent_needed']],
            'an archived consent text' => [['type' => 'consent', 'consent' => $archived], ['consent' => 'consent_needed']],
            'a consent text of another organization' => [['type' => 'consent', 'consent' => $foreign], ['consent' => 'consent_needed']],
            'a consent text nobody has' => [['type' => 'consent', 'consent' => PublicId::generate()->to_string()], ['consent' => 'consent_needed']],
            'no id at all' => [['type' => 'consent', 'consent' => 'photos'], ['consent' => 'consent_needed']],
            'a consent text on a text' => [['consent' => $photos], ['consent' => 'consent_type']],
            'a consent text twice' => [['type' => 'consent', 'consent' => $photos], ['consent' => 'consent_twice']],
        ];
        $before = $this->state();
        foreach ($cases as $name => [$more, $errors]) {
            self::assertSame(self::refused($form, $errors), $this->step($manager, $form, 'add', self::entry('Synthetic New', $more['type'] ?? 'text', $more)), $name);
        }
        foreach (['html', 'file', 'hidden', '', 'Text'] as $type) self::assertSame('invalid', $this->step($manager, $form, 'add', self::entry('Synthetic New', $type))['notice'], $type);
        self::assertSame($before, $this->state());

        // The same on the page of a field.
        $choice = $this->add($manager, $form, 'Diet', 'select', ['options' => "A\nB"]);
        $before = $this->state();
        self::assertSame(self::refused($form, ['label' => 'label'], $choice), $this->change($manager, $form, $choice, ['label' => "\x00"]));
        self::assertSame(self::refused($form, ['options' => 'options_needed'], $choice), $this->change($manager, $form, $choice, ['options' => " \n "]));
        self::assertSame(self::refused($form, ['options' => 'options_none'], 'first_name'), $this->change($manager, $form, 'first_name', ['options' => 'A']));
        self::assertSame(self::refused($form, ['consent' => 'consent_needed'], 'photos'), $this->change($manager, $form, 'photos', ['consent' => $archived]));
        self::assertSame(self::refused($form, ['consent' => 'consent_needed'], 'photos'), $this->change($manager, $form, 'photos', ['consent' => '']));
        // Everything that is wrong is said at once, in the order of the form.
        self::assertSame(self::refused($form, ['label' => 'label', 'value' => 'value_needed'], $choice), $this->change($manager, $form, $choice, ['label' => '', 'mode' => 'answer', 'on' => 'first_name', 'operator' => 'is']));
        self::assertSame($before, $this->state());

        // In a browser: the page comes back in the same request, with the entries, the message at the control,
        // a summary that is announced at once and leads to the control, and the cursor in the first wrong entry.
        $this->trap();
        $html = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry('', 'select', ['options' => "Kept one\nKept two", 'key' => 'kept_key', 'required' => '1']), null, ['page' => FormScreen::PAGE, 'form' => $form]);
        self::assertSame($before, $this->state());
        self::assertMatchesRegularExpression('~<div[^>]*class="[^"]*notice-error[^"]*"[^>]*role="alert"[^>]*><p>Nothing was saved\. What you entered is still in the form: <a href="#uop-form-label">Enter a label: one line of at most 191 characters that shows something\.</a></p>~', $html);
        self::assertMatchesRegularExpression('~<input type="text" id="uop-form-label" name="label" value=""[^>]*aria-describedby="uop-form-label-help uop-form-label-error"[^>]* aria-invalid="true" autofocus>~', $html);
        self::assertStringContainsString('<p class="description" id="uop-form-label-error"><strong>Enter a label: one line of at most 191 characters that shows something.</strong></p>', $html);
        self::assertSame("Kept one\nKept two", self::shown('~<textarea id="uop-form-options"[^>]*>(.*?)</textarea>~s', $html));
        self::assertStringContainsString('name="key" value="kept_key"', $html);
        self::assertStringContainsString("<option value=\"select\" selected='selected'>", $html);
        self::assertMatchesRegularExpression('~<input type="checkbox" name="required" value="1" checked=\'checked\'>~', $html);
        self::assertSame(1, substr_count($html, 'autofocus'));
        self::assertSame(1, substr_count($html, 'aria-invalid="true"'));
        // A NUL character, which nobody types, is refused and not printed with what is kept (second review of 0.3-G, T-11).
        $html = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry("Kept\0 label", 'select', ['options' => "Kept\0 one\nKept two", 'key' => "kept\0_key"]), null, ['page' => FormScreen::PAGE, 'form' => $form]);
        self::assertSame($before, $this->state());
        self::assertStringContainsString('notice-error', $html);
        self::assertStringNotContainsString("\0", $html);
        self::assertStringContainsString('name="label" value="Kept label"', $html);
        self::assertSame("Kept one\nKept two", self::shown('~<textarea id="uop-form-options"[^>]*>(.*?)</textarea>~s', $html));
        // A step that worked leads on: to the form, and there to the row of the new field.
        $to = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry('Kept label', 'select', ['options' => "Kept one\nKept two", 'key' => 'kept_key']));
        self::assertStringStartsWith('to ', $to);
        self::assertStringContainsString('page=uop-forms', $to);
        self::assertStringContainsString('form=' . $form, $to);
        self::assertStringContainsString('uop_notice=added', $to);
        self::assertStringEndsWith('#uop-field-kept_key', $to);
        self::assertSame(['Kept one', 'Kept two'], $this->field($form, 'kept_key')['options']);
        // A refused entry on the page of a field is shown there.
        $html = $this->send($manager, ['form' => $form, 'step' => 'change', 'revision' => $this->row($form)['draft_revision'], 'field' => 'kept_key', 'label' => 'Kept label changed', 'options' => '', 'mode' => 'none']);
        self::assertStringContainsString('value="Kept label changed"', $html);
        self::assertStringContainsString('id="uop-form-options-error"', $html);
        self::assertStringContainsString('Back to the form “Synthetic Camp”', $html);
        self::assertSame('Kept label', $this->field($form, 'kept_key')['label']);
    }

    /**
     * A field is shown always, depending on the answer to another field, or for an age at the start of the event.
     * The page writes the condition in the type of the field it reads and refuses a comparison that can never
     * say anything (issue 119).
     */
    public function test_conditions_are_written_in_the_type_of_the_field_they_read(): void {
        $manager = $this->responsible('event_manager');
        $photos = $this->consent('photos', 'Synthetic Photos');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $this->add($manager, $form, 'Count', 'number');
        $this->add($manager, $form, 'Day', 'date');
        $this->add($manager, $form, 'Diet', 'select', ['options' => "A\nB"]);
        $this->add($manager, $form, 'Tags', 'multiselect', ['options' => "X\nY"]);
        $this->add($manager, $form, 'Swim', 'checkbox');
        $this->add($manager, $form, 'Photos', 'consent', ['consent' => $photos]);
        $target = $this->add($manager, $form, 'Target');
        $answer = static fn(string $field, string $operator, mixed ...$value): array => ['schema_version' => 1, 'source' => 'registration', 'field' => $field, 'operator' => $operator] + ($value ? ['value' => $value[0]] : []);
        $written = [
            ['name', 'filled', 'ignored', $answer('name', 'exists')],
            ['name', 'empty', '', $answer('name', 'empty')],
            ['name', 'is', 'Ada', $answer('name', 'eq', 'Ada')],
            ['name', 'is_not', '12', $answer('name', 'neq', '12')],
            ['count', 'is', '12', $answer('count', 'eq', 12)],
            ['count', 'is_not', '0', $answer('count', 'neq', 0)],
            ['count', 'lt', '3', $answer('count', 'lt', 3)],
            ['count', 'lte', '12,5', $answer('count', 'lte', 12.5)],
            ['count', 'gt', '-3', $answer('count', 'gt', -3)],
            ['count', 'gte', '0.25', $answer('count', 'gte', 0.25)],
            ['day', 'before', '2031-07-15', $answer('day', 'date_before', '2031-07-15')],
            ['day', 'after', '5.7.2031', $answer('day', 'date_after', '2031-07-05')],
            ['day', 'is', '29.02.2032', $answer('day', 'eq', '2032-02-29')],
            ['diet', 'is', 'B', $answer('diet', 'eq', 'B')],
            ['diet', 'is_not', 'A', $answer('diet', 'neq', 'A')],
            ['tags', 'contains', 'X', $answer('tags', 'in', ['X'])],
            ['tags', 'lacks', 'Y', $answer('tags', 'not_in', ['Y'])],
            ['swim', 'ticked', 'ignored', $answer('swim', 'eq', true)],
            ['swim', 'unticked', '', $answer('swim', 'eq', false)],
            ['swim', 'filled', '', $answer('swim', 'exists')],
        ];
        foreach ($written as [$on, $operator, $value, $expected]) {
            $name = $on . ' ' . $operator . ' ' . $value;
            self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'answer', 'on' => $on, 'operator' => $operator, 'value' => $value])['notice'], $name);
            self::assertSame($expected, $this->field($form, $target)['visible_when'], $name);
            // The page reads back what it wrote: the same choices are set, and the condition is said in words.
            $html = $this->page($manager, ['form' => $form, 'field' => $target]);
            self::assertStringContainsString('<input type="radio" name="mode" value="answer" checked=\'checked\'>', $html, $name);
            self::assertStringContainsString('<option value="' . $operator . '" selected=\'selected\'>', $html, $name);
            self::assertStringContainsString('<option value="' . $on . '" selected=\'selected\'>', $html, $name);
            self::assertStringNotContainsString('value="keep"', $html, $name);
            self::assertStringContainsString('The field is shown only when this applies:', $html, $name);
        }
        self::assertStringContainsString('<li>the answer to “Swim” is filled in</li>', $this->page($manager, ['form' => $form, 'field' => $target]));
        $refused = [
            'less than on a text' => [['on' => 'name', 'operator' => 'lt', 'value' => '3'], ['operator' => 'operator_type']],
            'before on a number' => [['on' => 'count', 'operator' => 'before', 'value' => '2031-01-01'], ['operator' => 'operator_type']],
            'at least on a date' => [['on' => 'day', 'operator' => 'gte', 'value' => '3'], ['operator' => 'operator_type']],
            'is on several options' => [['on' => 'tags', 'operator' => 'is', 'value' => 'X'], ['operator' => 'operator_type']],
            'contains on one option' => [['on' => 'diet', 'operator' => 'contains', 'value' => 'A'], ['operator' => 'operator_type']],
            'is on a yes or no' => [['on' => 'swim', 'operator' => 'is', 'value' => 'yes'], ['operator' => 'operator_type']],
            'ticked on a text' => [['on' => 'name', 'operator' => 'ticked'], ['operator' => 'operator_type']],
            'an operator of the engine' => [['on' => 'count', 'operator' => 'eq', 'value' => '1'], ['operator' => 'operator_type']],
            'no operator' => [['on' => 'name', 'operator' => ''], ['operator' => 'operator_type']],
            'a word for a number' => [['on' => 'count', 'operator' => 'is', 'value' => 'twelve'], ['value' => 'value_number']],
            'an exponent' => [['on' => 'count', 'operator' => 'lt', 'value' => '1e3'], ['value' => 'value_number']],
            'a number with a zero in front' => [['on' => 'count', 'operator' => 'lt', 'value' => '012'], ['value' => 'value_number']],
            'a day that does not exist' => [['on' => 'day', 'operator' => 'before', 'value' => '2031-02-30'], ['value' => 'value_date']],
            'the same written the German way' => [['on' => 'day', 'operator' => 'after', 'value' => '31.02.2031'], ['value' => 'value_date']],
            'a date in words' => [['on' => 'day', 'operator' => 'is', 'value' => 'tomorrow'], ['value' => 'value_date']],
            'an option the field does not have' => [['on' => 'diet', 'operator' => 'is', 'value' => 'C'], ['value' => 'value_option']],
            'an option in other letters' => [['on' => 'tags', 'operator' => 'contains', 'value' => 'x'], ['value' => 'value_option']],
            'no value' => [['on' => 'name', 'operator' => 'is', 'value' => ''], ['value' => 'value_needed']],
            'a value too long to store' => [['on' => 'name', 'operator' => 'is', 'value' => str_repeat('a', 1200)], ['value' => 'value']],
            'the field itself' => [['on' => $target, 'operator' => 'filled'], ['on' => 'on']],
            'a consent' => [['on' => 'photos', 'operator' => 'filled'], ['on' => 'on']],
            'a field the form does not have' => [['on' => 'missing', 'operator' => 'filled'], ['on' => 'on']],
            'no field' => [['on' => '', 'operator' => 'filled'], ['on' => 'on']],
        ];
        $before = $this->state();
        foreach ($refused as $name => [$more, $errors]) {
            self::assertSame(self::refused($form, $errors, $target), $this->change($manager, $form, $target, $more + ['mode' => 'answer', 'value' => '']), $name);
        }
        foreach (['age' => ['mode' => 'age', 'age_operator' => 'older', 'age' => '12'], 'nothing' => ['mode' => ''], 'a word' => ['mode' => 'sometimes']] as $name => $more) {
            self::assertSame('invalid', $this->change($manager, $form, $target, $more)['notice'], $name);
        }
        self::assertSame($before, $this->state());
        // Two fields cannot wait for each other.
        self::assertSame('saved', $this->change($manager, $form, 'name', ['mode' => 'answer', 'on' => $target, 'operator' => 'filled'])['notice']);
        self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'none'])['notice']);
        self::assertArrayNotHasKey('visible_when', $this->field($form, $target));
        self::assertStringContainsString('The field is always shown.', $this->page($manager, ['form' => $form, 'field' => $target]));
        self::assertSame(self::refused($form, ['on' => 'cycle'], $target), $this->change($manager, $form, $target, ['mode' => 'answer', 'on' => 'name', 'operator' => 'filled']));
        self::assertSame('saved', $this->change($manager, $form, 'name', ['mode' => 'none'])['notice']);

        // The age at the start of the event: the rule of ADR 311, only for a form for events.
        $age = static fn(string $operator, int $years): array => ['schema_version' => 1, 'source' => 'profile', 'field' => 'date_of_birth', 'operator' => $operator, 'value' => $years, 'context' => 'event.start'];
        foreach ([['younger', '12', $age('age_lt_at', 12)], ['at_least', '0', $age('age_gte_at', 0)], ['at_least', '150', $age('age_gte_at', 150)]] as [$operator, $years, $expected]) {
            self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'age', 'age_operator' => $operator, 'age' => $years])['notice'], $operator . $years);
            self::assertSame($expected, $this->field($form, $target)['visible_when']);
        }
        $html = $this->page($manager, ['form' => $form, 'field' => $target]);
        self::assertStringContainsString('<li>the person is at least 150 years old at the start of the event</li>', $html);
        self::assertStringContainsString('<input type="radio" name="mode" value="age" checked=\'checked\'>', $html);
        self::assertStringContainsString('name="age" value="150"', $html);
        $before = $this->state();
        foreach (['151', '-1', '12.5', '', '012', 'twelve', '1e1'] as $years) {
            self::assertSame(self::refused($form, ['age' => 'age'], $target), $this->change($manager, $form, $target, ['mode' => 'age', 'age_operator' => 'younger', 'age' => $years]), $years);
        }
        self::assertSame($before, $this->state());
        $plain = $this->form($manager, 'Synthetic Members', 'organization');
        $only = $this->add($manager, $plain, 'Only');
        self::assertSame('invalid', $this->change($manager, $plain, $only, ['mode' => 'age', 'age_operator' => 'younger', 'age' => '12'])['notice']);
        $html = $this->page($manager, ['form' => $plain, 'field' => $only]);
        self::assertStringNotContainsString('value="age"', $html, 'A form without an event offers no age at the start of the event.');
        self::assertStringNotContainsString('value="answer"', $html, 'A form with one field has no other answer to read.');
        self::assertStringContainsString('becomes possible when the form has another field', $html);
    }

    /**
     * F3-10, "complex conditions are not shown and get overwritten": a condition the page cannot offer is said in
     * words, part by part, and kept through every change of the field until somebody replaces it on purpose.
     */
    public function test_a_condition_with_several_parts_is_shown_and_kept(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $this->add($manager, $form, 'Count', 'number');
        $target = $this->add($manager, $form, 'Target');
        $complex = ['schema_version' => 1, 'all' => [
            ['source' => 'profile', 'field' => 'shirt_size', 'operator' => 'in', 'value' => ['L', 'XL']],
            ['any' => [
                ['source' => 'registration', 'field' => 'name', 'operator' => 'eq', 'value' => '<b>Ada</b> &amp; co'],
                ['not' => ['source' => 'registration', 'field' => 'count', 'operator' => 'gt', 'value' => 3]],
            ]],
        ]];
        $fields = $this->fields($form);
        $fields[2]['visible_when'] = $complex;
        $this->kernel->get(FormService::class)->save_draft(new Actor($manager), $this->scope, PublicId::from_string($form), (int) $this->row($form)['draft_revision'], ['schema_version' => 1, 'fields' => $fields], self::NOW, CorrelationId::generate());
        $html = $this->page($manager, ['form' => $form, 'field' => $target]);
        $list = self::shown('~The field is shown only when this applies:</p>(<ul class="ul-disc">.*?</ul>)<fieldset~s', $html);
        self::assertSame('<ul class="ul-disc"><li>All of these apply:<ul class="ul-disc"><li>the profile field “shirt_size” is one of: “L”, “XL”</li><li>At least one of these applies:<ul class="ul-disc"><li>the answer to “Name” is “<b>Ada</b> &amp; co”</li><li>This does not apply:<ul class="ul-disc"><li>the answer to “Count” is greater than 3</li></ul></li></ul></li></ul></li></ul>', $list);
        self::assertStringNotContainsString('<b>Ada</b>', $html, 'A value of a condition is text.');
        self::assertStringContainsString('<input type="radio" name="mode" value="keep" checked=\'checked\'>', $html);
        self::assertStringContainsString('The conditions of one form read at most 100 different profile fields.', $html);
        self::assertStringContainsString('<td>Under a condition</td>', $this->page($manager, ['form' => $form]));
        // Changing the label keeps the condition; so does sending the form unchanged.
        self::assertSame('saved', $this->change($manager, $form, $target, ['label' => 'Target renamed'])['notice']);
        self::assertSame($complex, $this->field($form, $target)['visible_when']);
        self::assertSame('unchanged', $this->change($manager, $form, $target)['notice']);
        // Moving it and the fields around it keeps it too.
        self::assertSame('moved', $this->step($manager, $form, 'move', ['field' => $target, 'to' => '1'])['notice']);
        self::assertSame($complex, $this->field($form, $target)['visible_when']);
        // A group of one says what its one member says, but the page would not write it as a group: it is shown in words and kept.
        $fields = $this->fields($form);
        $fields[0]['visible_when'] = ['schema_version' => 1, 'any' => [['source' => 'registration', 'field' => 'count', 'operator' => 'lte', 'value' => 2.5]]];
        $this->kernel->get(FormService::class)->save_draft(new Actor($manager), $this->scope, PublicId::from_string($form), (int) $this->row($form)['draft_revision'], ['schema_version' => 1, 'fields' => $fields], self::NOW, CorrelationId::generate());
        $html = $this->page($manager, ['form' => $form, 'field' => $target]);
        self::assertStringContainsString('<input type="radio" name="mode" value="keep" checked=\'checked\'>', $html);
        self::assertStringContainsString('<li>the answer to “Count” is at most 2.5</li>', $html);
        self::assertStringContainsString('name="value" value=""', $html);
        self::assertSame('unchanged', $this->change($manager, $form, $target)['notice']);
        self::assertSame($fields[0]['visible_when'], $this->field($form, $target)['visible_when']);
        // Replaced only on purpose.
        self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'none'])['notice']);
        self::assertArrayNotHasKey('visible_when', $this->field($form, $target));
    }

    /** A field whose answer another field waits for is not removed; every other field is, and the page leads to what took its place. */
    public function test_a_field_is_removed_unless_another_field_reads_it(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $this->add($manager, $form, 'Reader <one>');
        $this->add($manager, $form, 'Last');
        self::assertSame('saved', $this->change($manager, $form, 'reader_one', ['mode' => 'answer', 'on' => 'name', 'operator' => 'filled'])['notice']);
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
        $before = $this->state();
        self::assertSame(['notice' => 'referenced', 'form' => $form, 'field' => 'name', 'errors' => [], 'focus' => '', 'at' => ''], $this->step($manager, $form, 'remove', ['field' => 'name']));
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form, 'field' => 'name']);
        self::assertStringContainsString('whether these fields are shown depends on its answer: “Reader &lt;one&gt;”. Change their conditions first.', $html);
        self::assertStringNotContainsString('Remove the field from the draft', $html);
        // Removing is a question first (ADR 322 no. 4): the page of a field has a button that leads to the question, and only the answer there sends the signed form.
        $plain = $this->page($manager, ['form' => $form, 'field' => 'last']);
        self::assertStringContainsString('&#038;uop_ask=remove#uop-ask">Remove the field from the draft</a>', $plain);
        foreach (['name="step" value="remove"', 'id="uop-ask"'] as $absent) self::assertStringNotContainsString($absent, $plain);
        $question = $this->page($manager, ['form' => $form, 'field' => 'reader_one', 'uop_ask' => 'remove']);
        foreach (['<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h4 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">Remove the field “Reader &lt;one&gt;” from the draft?</h4><p>Nothing has been changed yet.</p>',
            '<input type="hidden" name="step" value="remove"><input type="hidden" name="revision" value="' . $this->row($form)['draft_revision'] . '"><input type="hidden" name="field" value="reader_one">', '>Yes, remove the field</button>',
            '<a class="button" href="' . esc_url(FormScreen::url($form, 'reader_one')) . '">Cancel</a>'] as $expected) self::assertStringContainsString($expected, $question);
        self::assertStringNotContainsString('>Remove the field from the draft</a>', $question);
        preg_match_all('/\bid="([^"]+)"/', $question, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1], 'No id twice on the page with the question.');
        self::assertSame(substr_count($question, '<form '), substr_count($question, '</form>'));
        // A field that cannot be removed is not asked about, and nothing but the word "remove" asks.
        self::assertStringNotContainsString('uop-ask', $this->page($manager, ['form' => $form, 'field' => 'name', 'uop_ask' => 'remove']));
        self::assertStringNotContainsString('id="uop-ask"', $this->page($manager, ['form' => $form, 'field' => 'last', 'uop_ask' => 'anything']));
        self::assertStringNotContainsString('uop-ask', $this->page($manager, ['form' => $form, 'uop_ask' => 'remove']));
        self::assertStringNotContainsString('uop-ask', $this->page($manager, ['form' => $form, 'field' => 'gone', 'uop_ask' => 'remove']));
        // After a refused step the page shows the refusal and asks nothing, whatever the address says.
        $this->trap();
        $refused = $this->send($manager, ['form' => $form, 'step' => 'remove', 'field' => 'last', 'revision' => (int) $this->row($form)['draft_revision'] - 1], null, ['form' => $form, 'field' => 'last', 'uop_ask' => 'remove']);
        self::assertStringContainsString('role="alert"', $refused);
        self::assertStringNotContainsString('id="uop-ask"', $refused);
        self::assertStringContainsString('uop_ask=remove#uop-ask">Remove the field from the draft</a>', $refused);
        remove_all_filters('wp_die_handler');
        remove_all_filters('wp_redirect');
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['form' => $form, 'field' => 'last', 'uop_ask' => 'remove']) . $this->page($manager, ['form' => $form, 'field' => 'last']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['>Feld „Last“ aus dem Entwurf entfernen?</h4>', 'Bisher wurde nichts geändert.', '>Ja, Feld entfernen</button>', '>Abbrechen</a>', '>Feld aus dem Entwurf entfernen</a>'] as $expected) self::assertStringContainsString($expected, $german);
        self::assertSame(['notice' => 'removed', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => 'uop-field-last', 'at' => ''], $this->step($manager, $form, 'remove', ['field' => 'reader_one']));
        self::assertSame(['notice' => 'removed', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => 'uop-field-last', 'at' => ''], $this->step($manager, $form, 'remove', ['field' => 'name']));
        self::assertSame(['notice' => 'removed', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => 'uop-field-new', 'at' => ''], $this->step($manager, $form, 'remove', ['field' => 'last']));
        self::assertSame([], $this->fields($form));
        $before = $this->state();
        foreach (['change', 'move', 'remove'] as $step) {
            self::assertSame(['notice' => 'field_gone', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => '', 'at' => ''], $this->step($manager, $form, $step, ['field' => 'name', 'to' => 'up']), $step);
        }
        // An empty draft is not published; the version from before keeps its three fields.
        self::assertSame('empty', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form]);
        self::assertStringContainsString('The form has no field yet. Add the first one below.', $html);
        self::assertStringNotContainsString('Publish the draft', $html);
        self::assertStringContainsString('Version 1 is published', $html);
        self::assertStringContainsString('<h3 id="uop-field-new" tabindex="-1">', $html);
        $stored = $this->db->rows('SELECT schema_json FROM %i', [$this->prefix . 'form_versions']);
        self::assertCount(3, json_decode((string) $stored[0]['schema_json'], true)['fields']);
        // The address of a field that is gone shows the form.
        self::assertStringContainsString('<h3>Fields</h3>', $this->page($manager, ['form' => $form, 'field' => 'name']));
    }

    /** Two people at one form: the second one overwrites nothing, sees the form as it is now, and keeps the entry. */
    public function test_an_outdated_page_changes_nothing_and_keeps_the_entry(): void {
        $first = $this->responsible('event_manager');
        $second = $this->responsible('org_manager');
        $form = $this->form($first);
        $this->add($first, $form, 'Name');
        $seen = (int) $this->row($form)['draft_revision'];
        $this->add($second, $form, 'Added meanwhile');
        $before = $this->state();
        $entry = ['field' => 'name', 'label' => 'Name, changed late', 'required' => '1', 'options' => '', 'mode' => 'none', 'revision' => $seen];
        $stale = ['notice' => 'stale', 'form' => $form, 'field' => 'name', 'errors' => [], 'focus' => '', 'at' => ''];
        self::assertSame($stale, $this->step($first, $form, 'change', $entry));
        self::assertSame(array_replace($stale, ['field' => '']), $this->step($first, $form, 'add', self::entry('Late') + ['revision' => $seen]));
        self::assertSame(array_replace($stale, ['field' => '']), $this->step($first, $form, 'move', ['field' => 'name', 'to' => 'down', 'revision' => $seen]));
        self::assertSame($stale, $this->step($first, $form, 'move', ['field' => 'name', 'to' => '2', 'revision' => $seen]));
        self::assertSame($stale, $this->step($first, $form, 'remove', ['field' => 'name', 'revision' => $seen]));
        self::assertSame(array_replace($stale, ['field' => '']), $this->step($first, $form, 'publish', ['revision' => $seen]));
        foreach (['', 'abc', '-1', '1.0', '1 ', '99999999999'] as $revision) {
            self::assertSame('invalid', $this->step($first, $form, 'change', ['revision' => $revision] + $entry)['notice'], $revision);
        }
        self::assertSame($before, $this->state());
        $this->trap();
        $html = $this->send($first, ['form' => $form, 'step' => 'change'] + $entry);
        self::assertSame($before, $this->state());
        self::assertMatchesRegularExpression('~role="alert"[^>]*><p>Somebody else changed the form in the meantime\.~', $html);
        self::assertStringContainsString('name="label" value="Name, changed late"', $html);
        self::assertStringContainsString('<input type="checkbox" name="required" value="1" checked=\'checked\'>', $html);
        self::assertStringContainsString('<input type="hidden" name="revision" value="' . ($seen + 1) . '">', $html);
        self::assertStringNotContainsString('name="revision" value="' . $seen . '"', $html);
        // Sent again from the page that came back, the entry is stored.
        $to = $this->send($first, ['form' => $form, 'step' => 'change', 'revision' => $seen + 1] + $entry);
        self::assertStringContainsString('uop_notice=saved', $to);
        self::assertSame('Name, changed late', $this->field($form, 'name')['label']);
        self::assertSame(['name', 'added_meanwhile'], $this->keys($form));
    }

    /**
     * Who does not manage forms learns nothing and changes nothing, a form of another organization is not there,
     * and a form counts only with the signature of WordPress for this account and this form.
     */
    public function test_only_who_manages_forms_uses_the_page(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $foreign = $this->kernel->get(FormService::class)->create($this->admin, $this->other, 'foreign', 'Synthetic Foreign', 'event', ['schema_version' => 1, 'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => false]]], self::NOW, CorrelationId::generate())->to_string();
        $steps = [
            'add' => self::entry('Synthetic New'),
            'change' => ['field' => 'name', 'label' => 'Changed', 'mode' => 'none'],
            'move' => ['field' => 'name', 'to' => '1'],
            'remove' => ['field' => 'name'],
            'publish' => [],
            'reset' => [],
            'anything' => [],
        ];
        $leader = $this->responsible('org_manager');
        $outside = ['staff' => $this->responsible('staff'), 'viewer' => $this->responsible('viewer'), 'participant' => $this->account('uop_participant'), 'subscriber' => $this->account('subscriber'), 'no role' => $this->account(), 'manager elsewhere' => $this->responsible('org_manager', $this->other), 'nobody' => 0];
        $before = $this->state();
        foreach ($outside as $who => $account) {
            foreach ([$form, $foreign, PublicId::generate()->to_string(), 'no id', ''] as $target) {
                foreach ($steps as $step => $more) self::assertSame(self::NOBODY, $this->step($account, $target, $step, $more), $who . ': ' . $step . ' at ' . $target);
                // An outdated or unreadable revision says no more than a current one.
                self::assertSame(self::NOBODY, $this->step($account, $target, 'publish', ['revision' => 'abc']), $who);
            }
            self::assertSame(['notice' => 'denied'] + self::NOBODY, $this->step($account, '', 'create', ['title' => 'Synthetic Mine', 'context' => 'event', 'key' => '']), $who);
            self::assertSame(['notice' => 'denied'] + self::NOBODY, $this->step($account, '', 'create', ['title' => '', 'context' => 'nowhere', 'key' => 'Bad Key']), $who . ': an invalid entry says no more');
            $list = $this->page($account);
            self::assertStringContainsString('This account does not.', $list, $who);
            self::assertStringNotContainsString('Synthetic Camp', $list, $who);
            self::assertStringNotContainsString('<form', $list, $who);
            foreach ([['form' => $form], ['form' => $form, 'field' => 'name'], ['form' => $foreign]] as $query) {
                $html = $this->page($account, $query);
                self::assertStringContainsString('This form is not available.', $html, $who);
                self::assertStringNotContainsString('<form', $html, $who);
                self::assertStringNotContainsString('Synthetic', $html, $who);
            }
        }
        // Who manages the forms of this organization gets the same answer for a form of another one.
        foreach ([$manager, $leader, $this->admin->user_id] as $inside) {
            foreach ([$foreign, PublicId::generate()->to_string(), 'no id', ''] as $target) {
                foreach ($steps as $step => $more) self::assertSame(self::NOBODY, $this->step($inside, $target, $step, $more), $step . ' at ' . $target);
            }
            self::assertStringContainsString('This form is not available.', $this->page($inside, ['form' => $foreign]));
            self::assertStringNotContainsString('Synthetic Foreign', $this->page($inside));
            self::assertStringContainsString('Create the form', $this->page($inside));
        }
        foreach (['anything', 'reset', 'condition'] as $step) self::assertSame('invalid', $this->step($manager, $form, $step, ['field' => 'name'])['notice'], $step);
        self::assertSame($before, $this->state());

        // The signature: none, one for another form, one of another account, and a request that is no form at all.
        $this->trap();
        $entry = ['form' => $form, 'step' => 'remove', 'field' => 'name', 'revision' => $this->row($form)['draft_revision']];
        self::assertSame('died', $this->send($manager, $entry, ''));
        self::assertSame('died', $this->send($manager, $entry, 'nonsense'));
        wp_set_current_user($manager);
        $for_another_form = wp_create_nonce(FormScreen::ACTION . '_' . $foreign);
        $for_the_list = wp_create_nonce(FormScreen::ACTION . '_');
        wp_set_current_user($this->admin->user_id);
        $of_another_account = wp_create_nonce(FormScreen::ACTION . '_' . $form);
        wp_set_current_user(0);
        foreach ([$for_another_form, $for_the_list, $of_another_account] as $signature) self::assertSame('died', $this->send($manager, $entry, $signature));
        self::assertSame($before, $this->state());
        // A request that only reads sends nothing, whatever it carries.
        wp_set_current_user($manager);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = $entry;
        $this->screen->receive();
        $_POST = [];
        wp_set_current_user(0);
        self::assertSame($before, $this->state());
        // A field sent as a group is not read as empty.
        wp_set_current_user($manager);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['form' => $form, 'step' => 'add', 'revision' => (string) $this->row($form)['draft_revision'], 'label' => ['Synthetic'], 'type' => 'text', '_wpnonce' => wp_create_nonce(FormScreen::ACTION . '_' . $form)];
        $_REQUEST = $_POST;
        $screen = new FormScreen($this->kernel->get(FormReadService::class), $this->kernel->get(FormService::class), $this->kernel->get(ConsentReadService::class), $this->kernel->get(Clock::class));
        $screen->receive();
        ob_start();
        $screen->render();
        $html = (string) ob_get_clean();
        $_POST = [];
        $_REQUEST = [];
        wp_set_current_user(0);
        self::assertStringContainsString('The entry could not be read. Nothing was changed.', $html);
        self::assertSame($before, $this->state());
        // With the signature the step counts.
        self::assertStringEndsWith('#uop-field-new', $this->send($manager, $entry));
        self::assertSame([], $this->fields($form));
    }

    /** Issue 119 and N-14: titles, labels, options and values are text on every page, shown character for character. */
    public function test_every_output_is_text(): void {
        $manager = $this->responsible('event_manager');
        $title = '<b>Camp</b> "2031" &amp; \'more\' &#8211; <script>alert(1)</script>';
        $label = '<i>Diet</i> &lt; "x" &amp;#8211; <img src=x onerror=alert(2)>';
        $option = '<u>A</u> &amp; "B"';
        $consent = $this->consent('markup', '<em>Photos</em> &amp; more');
        $form = $this->form($manager, $title);
        self::assertSame($title, $this->row($form)['title'], 'Stored as written.');
        $key = $this->add($manager, $form, $label, 'select', ['options' => $option . "\nPlain"]);
        $this->add($manager, $form, '', 'consent', ['consent' => $consent]);
        $other = $this->add($manager, $form, 'Other');
        self::assertSame($label, $this->field($form, $key)['label']);
        self::assertSame('<em>Photos</em> &amp; more', $this->field($form, 'em_photos_em_amp_more')['label']);
        self::assertSame('saved', $this->change($manager, $form, $other, ['mode' => 'answer', 'on' => $key, 'operator' => 'is', 'value' => $option])['notice']);
        $pages = [
            'list' => $this->page($manager),
            'form' => $this->page($manager, ['form' => $form, 'uop_notice' => 'moved', 'uop_at' => $key]),
            'field' => $this->page($manager, ['form' => $form, 'field' => $key]),
            'reader' => $this->page($manager, ['form' => $form, 'field' => $other]),
            'consent' => $this->page($manager, ['form' => $form, 'field' => 'em_photos_em_amp_more']),
        ];
        foreach ($pages as $name => $html) {
            foreach (['<b>', '<i>', '<u>', '<em>', '<script', '<img', 'onerror=alert(2)>'] as $markup) self::assertStringNotContainsString($markup, $html, $name . ': ' . $markup);
        }
        self::assertSame($title . ' (b_camp_b_2031_amp_more_8211_script_alert_1_script)', self::shown('~<th scope="row"><a href="[^"]*">(.*?)</a></th>~s', strip_tags($pages['list'], '<th><a>')));
        self::assertSame($title, self::shown('~<h2>(.*?)</h2>~s', $pages['form']));
        self::assertSame('The field “' . $label . '” is now at position 1 of 3.', self::shown('~role="status"[^>]*><p>(.*?)</p>~s', $pages['form']));
        self::assertSame('Move “' . $label . '” down', self::shown('~id="uop-down-' . $key . '"[^>]*aria-label="([^"]*)"~', $pages['form']));
        self::assertSame($label, self::shown('~<h2>(.*?)</h2>~s', $pages['field']));
        self::assertSame($label, self::shown('~id="uop-form-label" name="label" value="([^"]*)"~', $pages['field']));
        self::assertSame($option . "\nPlain", self::shown('~<textarea id="uop-form-options"[^>]*>(.*?)</textarea>~s', $pages['field']));
        self::assertSame('Back to the form “' . $title . '”', self::shown('~<p><a href="[^"]*">(Back to the form .*?)</a></p>~s', $pages['field']));
        self::assertSame('the answer to “' . $label . '” is “' . $option . '”', self::shown('~<ul class="ul-disc"><li>(.*?)</li></ul>~s', $pages['reader']));
        self::assertSame($option, self::shown('~id="uop-form-value" name="value" value="([^"]*)"~', $pages['reader']));
        self::assertSame($label . ', type: Choice from a list', self::shown('~<option value="' . $key . '" selected=\'selected\'>(.*?)</option>~s', $pages['reader']));
        self::assertSame('<em>Photos</em> &amp; more', self::shown('~<option value="' . $consent . '" selected=\'selected\'>(.*?)</option>~s', $pages['consent']));
        // What was entered and refused is text too.
        $this->trap();
        $html = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry('"><script>alert(3)</script>', 'select', ['key' => '"><script>alert(4)</script>', 'options' => '</textarea><script>alert(5)</script>']));
        self::assertStringNotContainsString('<script', $html);
        self::assertSame('"><script>alert(3)</script>', self::shown('~id="uop-form-label" name="label" value="([^"]*)"~', $html));
        self::assertSame('</textarea><script>alert(5)</script>', self::shown('~<textarea id="uop-form-options"[^>]*>(.*?)</textarea>~s', $html));
        // The address names nothing that is printed as it comes.
        $html = $this->page($manager, ['form' => '"><script>alert(6)</script>', 'field' => '"><script>', 'uop_notice' => '"><script>', 'uop_at' => '"><script>', 'after' => '"><script>']);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('This form is not available.', $html);
        self::assertStringNotContainsString('<script', $this->page($manager, ['after' => '"><script>alert(7)</script>']));
    }

    /**
     * A draft written before a rule existed, or by another program: the page shows it, marks the field that breaks
     * the rule, lets it be repaired or removed, and saves nothing else until then. A draft it cannot show field by
     * field can be emptied, and only such a draft.
     */
    public function test_a_draft_that_breaks_a_rule_is_shown_and_repaired(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $this->add($manager, $form, 'Count', 'number');
        $this->add($manager, $form, 'Target');
        self::assertSame('invalid', $this->step($manager, $form, 'reset')['notice'], 'A draft that can be shown is not emptied.');
        $fields = $this->fields($form);
        // Until 0.3-F a label could hold a control character, and a comparison did not have to fit the type.
        $fields[0]['label'] = "Na\x07me <b>bold</b>";
        $fields[2]['visible_when'] = ['schema_version' => 1, 'source' => 'registration', 'field' => 'name', 'operator' => 'lt', 'value' => 3];
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        $html = $this->page($manager, ['form' => $form]);
        self::assertStringContainsString('The draft breaks a rule for forms, possibly a rule that is newer than the draft.', $html);
        self::assertSame(2, substr_count($html, 'This field breaks a rule. Open it to repair it.'), 'The label and the comparison, both.');
        self::assertStringContainsString('>Remove all marked fields from the draft</a>', $html);
        self::assertStringNotContainsString('<b>bold</b>', $html);
        self::assertStringNotContainsString('<b>bold</b>', $this->page($manager, ['form' => $form, 'uop_ask' => 'prune']));
        $before = $this->state();
        self::assertSame('other_field', $this->step($manager, $form, 'add', self::entry('Synthetic New'))['notice']);
        self::assertSame('other_field', $this->change($manager, $form, 'count', ['label' => 'Changed'])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'move', ['field' => 'count', 'to' => 'up'])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'remove', ['field' => 'count'])['notice']);
        self::assertSame('draft_invalid', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form, 'field' => 'name']);
        self::assertStringContainsString('This field breaks a rule for forms: Enter a label: one line of at most 191 characters that shows something.', $html);
        self::assertSame(self::refused($form, ['label' => 'label'], 'name'), $this->change($manager, $form, 'name'));
        self::assertSame('other_field', $this->change($manager, $form, 'name', ['label' => 'Name'])['notice'], 'The comparison that does not fit is the next thing in the way.');
        // Here the label is put right past the page, as another program would do it, to look at the condition alone.
        // The way the page offers for two fields that are each in the way of the other is in the next test.
        $fields[0]['label'] = 'Name';
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        $html = $this->page($manager, ['form' => $form]);
        self::assertSame(1, substr_count($html, 'This field breaks a rule. Open it to repair it.'));
        self::assertMatchesRegularExpression('~<tr id="uop-field-target"[^>]*>.*?This field breaks a rule~s', $html);
        $html = $this->page($manager, ['form' => $form, 'field' => 'target']);
        self::assertStringContainsString('This field breaks a rule for forms: This comparison does not fit the type of the chosen field.', $html);
        self::assertStringContainsString('<li>the answer to “Name” is less than 3</li>', $html);
        self::assertStringContainsString('value="keep" checked=\'checked\'', $html, 'The page does not offer the comparison as its own.');
        self::assertSame(self::refused($form, ['mode' => 'condition_broken'], 'target'), $this->change($manager, $form, 'target'));
        self::assertSame('saved', $this->change($manager, $form, 'target', ['mode' => 'answer', 'on' => 'count', 'operator' => 'lt', 'value' => '3'])['notice']);
        self::assertStringNotContainsString('breaks a rule', $this->page($manager, ['form' => $form]));
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);

        // A condition that is no condition, on a field that is fine otherwise: said, kept out of the way, replaced by "Always".
        $fields = $this->fields($form);
        $fields[0]['visible_when'] = ['schema_version' => 1, 'source' => 'registration', 'field' => 'count', 'operator' => 'matches', 'value' => '<script>alert(1)</script>'];
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        $html = $this->page($manager, ['form' => $form, 'field' => 'name']);
        self::assertStringContainsString('<li>A condition this page cannot read. It breaks a rule for conditions.</li>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertSame(self::refused($form, ['mode' => 'condition_broken'], 'name'), $this->change($manager, $form, 'name'));
        self::assertSame('saved', $this->change($manager, $form, 'name', ['mode' => 'none'])['notice']);

        // A field with something the page has no entry for is removed, and removing works while it is broken.
        $fields = $this->fields($form);
        $fields[1]['default'] = '<script>alert(2)</script>';
        $fields[1]['required'] = 'yes';
        $fields[1]['options'] = ['<script>alert(3)</script>', 7, ['nested']];
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        foreach ([['form' => $form], ['form' => $form, 'field' => 'count'], ['form' => $form, 'field' => 'name']] as $query) self::assertStringNotContainsString('<script', $this->page($manager, $query));
        self::assertStringContainsString('It holds something this page cannot change. Remove the field and add it again.', $this->page($manager, ['form' => $form, 'field' => 'count']));
        self::assertSame('draft_invalid', $this->change($manager, $form, 'count', ['options' => ''])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'remove', ['field' => 'name'])['notice']);
        self::assertSame(self::refused($form, ['on' => 'on'], 'target'), $this->change($manager, $form, 'target', ['mode' => 'answer', 'on' => 'missing', 'operator' => 'filled']), 'An entry of its own is named before the other field.');
        self::assertSame('referenced', $this->step($manager, $form, 'remove', ['field' => 'count'])['notice']);
        $fields[2]['visible_when'] = ['schema_version' => 1, 'source' => 'registration', 'field' => 'name', 'operator' => 'exists'];
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        self::assertSame('removed', $this->step($manager, $form, 'remove', ['field' => 'count'])['notice']);
        self::assertSame(['name', 'target'], $this->keys($form));

        // Drafts the page cannot show field by field: one answer, one way out, and the published version stays.
        $unusable = [
            'no JSON' => '{"schema_version":1,"fields":[',
            'a text' => '"draft"',
            'fields as an object' => ['schema_version' => 1, 'fields' => ['a' => $fields[0]]],
            'a field that is a text' => ['schema_version' => 1, 'fields' => ['name']],
            'a field without a key' => ['schema_version' => 1, 'fields' => [['type' => 'text', 'label' => 'x', 'required' => false]]],
            'a key that is none' => ['schema_version' => 1, 'fields' => [['key' => '"><script>alert(4)</script>', 'type' => 'text', 'label' => 'x', 'required' => false]]],
            'a key twice' => ['schema_version' => 1, 'fields' => [$fields[0], $fields[0]]],
            'a label that is a list' => ['schema_version' => 1, 'fields' => [['key' => 'a', 'type' => 'text', 'label' => ['x'], 'required' => false]]],
        ];
        foreach ($unusable as $name => $draft) {
            $this->plant($form, $draft);
            $html = $this->page($manager, ['form' => $form]);
            self::assertStringContainsString('The stored draft of this form cannot be shown field by field', $html, $name);
            self::assertStringContainsString('Version 1 is published', $html, $name);
            self::assertStringNotContainsString('<script', $html, $name);
            self::assertStringNotContainsString('Add the field', $html, $name);
            self::assertStringContainsString('The stored draft of this form cannot be shown field by field', $this->page($manager, ['form' => $form, 'field' => 'name']), $name);
            $before = $this->state();
            foreach (['add' => self::entry('Synthetic New'), 'change' => ['field' => 'name', 'label' => 'x', 'mode' => 'none'], 'move' => ['field' => 'name', 'to' => 'up'], 'remove' => ['field' => 'name']] as $step => $more) {
                self::assertSame('draft_unusable', $this->step($manager, $form, $step, $more)['notice'], $name . ': ' . $step);
            }
            self::assertSame($before, $this->state(), $name);
        }
        self::assertSame('stale', $this->step($manager, $form, 'reset', ['revision' => 1])['notice']);
        self::assertSame(['notice' => 'reset', 'form' => $form, 'field' => '', 'errors' => [], 'focus' => '', 'at' => ''], $this->step($manager, $form, 'reset'));
        self::assertSame('{"schema_version":1,"fields":[]}', $this->row($form)['draft_schema_json']);
        self::assertSame('published', $this->row($form)['status']);
        self::assertSame(1, (int) $this->db->rows('SELECT COUNT(*) AS n FROM %i', [$this->prefix . 'form_versions'])[0]['n']);
    }

    /** What publishing needs beyond a valid draft, and what the page says when it is missing. */
    public function test_publishing_says_what_is_missing(): void {
        $manager = $this->responsible('event_manager');
        $photos = $this->consent('photos', 'Synthetic Photos');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $consent = $this->add($manager, $form, 'Photos', 'consent', ['consent' => $photos]);
        $target = $this->add($manager, $form, 'Target');
        $publish = fn(): string => $this->step($manager, $form, 'publish')['notice'];
        $profiles = $this->kernel->get(ProfileService::class);
        $forms = $this->kernel->get(FormService::class);
        $condition = function (array $node) use ($forms, $manager, $form): void {
            $fields = $this->fields($form);
            $fields[2]['visible_when'] = ['schema_version' => 1] + $node;
            $forms->save_draft(new Actor($manager), $this->scope, PublicId::from_string($form), (int) $this->row($form)['draft_revision'], ['schema_version' => 1, 'fields' => $fields], self::NOW, CorrelationId::generate());
        };
        // A consent text that was archived after the field was added.
        $this->kernel->get(ConsentService::class)->archive($this->admin, $this->scope, PublicId::from_string($photos), true, self::NOW, CorrelationId::generate());
        $before = $this->state();
        self::assertSame('consent_gone', $publish());
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form, 'field' => $consent]);
        self::assertStringContainsString('<option value="' . $photos . '" selected=\'selected\'>The consent text chosen so far: archived, or without a published version</option>', $html);
        self::assertStringContainsString('The organization has no such consent text yet.', $html);
        self::assertStringNotContainsString('Manage the consent texts', $html, 'The event manager does not manage consent texts.');
        self::assertStringContainsString('Manage the consent texts', $this->page($this->responsible('org_manager'), ['form' => $form, 'field' => $consent]));
        self::assertSame('saved', $this->change($manager, $form, $consent, ['label' => 'Photos, renamed'])['notice'], 'The field keeps the text it names.');
        $this->kernel->get(ConsentService::class)->archive($this->admin, $this->scope, PublicId::from_string($photos), false, self::NOW, CorrelationId::generate());
        // An age rule without the date of birth of the profile.
        self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'age', 'age_operator' => 'at_least', 'age' => '16'])['notice']);
        self::assertSame('profile_missing', $publish());
        $birth = $profiles->define($this->admin, $this->scope, ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Date of birth', 'subject_view' => true, 'subject_edit' => false, 'delegate_view' => true, 'delegate_edit' => false], self::NOW, CorrelationId::generate());
        self::assertSame('published', $publish());
        // Since 0.3-E nobody defines a date of birth the person may change. A row from before is still refused.
        $this->db->execute('UPDATE %i SET subject_edit = 1 WHERE public_id = %b', [$this->prefix . 'profile_fields', $birth->to_binary()]);
        self::assertSame('saved', $this->change($manager, $form, $target, ['mode' => 'age', 'age_operator' => 'at_least', 'age' => '18'])['notice']);
        self::assertSame('birth_date', $publish());
        // ADR 321 no. 6: a comparison of dates with the date of birth is an age limit under another name.
        foreach (['date_before', 'date_after'] as $operator) {
            $condition(['source' => 'profile', 'field' => 'date_of_birth', 'operator' => $operator, 'value' => '2015-01-01']);
            self::assertSame('birth_date', $publish(), $operator);
        }
        $this->db->execute('UPDATE %i SET subject_edit = 0 WHERE public_id = %b', [$this->prefix . 'profile_fields', $birth->to_binary()]);
        self::assertSame('published', $publish());
        // A comparison that does not fit the type of a profile field is found when the types are known: on publishing.
        $profiles->define($this->admin, $this->scope, ['key' => 'shirt', 'type' => 'text', 'label' => 'Shirt'], self::NOW, CorrelationId::generate());
        $profiles->define($this->admin, $this->scope, ['key' => 'height', 'type' => 'number', 'label' => 'Height'], self::NOW, CorrelationId::generate());
        foreach ([['shirt', 'lt', 3], ['shirt', 'date_before', '2031-01-01'], ['height', 'date_after', '2031-01-01'], ['date_of_birth', 'gte', 3]] as [$field, $operator, $value]) {
            $condition(['source' => 'profile', 'field' => $field, 'operator' => $operator, 'value' => $value]);
            $before = $this->state();
            self::assertSame('profile_type', $publish(), $field . ' ' . $operator);
            self::assertSame($before, $this->state());
        }
        foreach ([['height', 'lt', 3], ['shirt', 'eq', 'L'], ['date_of_birth', 'date_before', '2015-01-01']] as [$field, $operator, $value]) {
            $condition(['source' => 'profile', 'field' => $field, 'operator' => $operator, 'value' => $value]);
            self::assertSame('published', $publish(), $field . ' ' . $operator);
        }
        $condition(['source' => 'profile', 'field' => 'nothing_here', 'operator' => 'exists']);
        self::assertSame('profile_missing', $publish());
    }

    /** A form has at most 100 fields, and the page says how many it has. */
    public function test_a_form_has_a_highest_number_of_fields(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $fields = array_map(static fn(int $i): array => ['key' => 'f' . $i, 'type' => 'text', 'label' => 'F' . $i, 'required' => false], range(1, 99));
        $this->kernel->get(FormService::class)->save_draft(new Actor($manager), $this->scope, PublicId::from_string($form), 1, ['schema_version' => 1, 'fields' => $fields], self::NOW, CorrelationId::generate());
        self::assertStringContainsString('The form has 99 of at most 100 fields.', $this->page($manager, ['form' => $form]));
        self::assertSame('f100', $this->add($manager, $form, 'F100'));
        $before = $this->state();
        self::assertSame('limit', $this->step($manager, $form, 'add', self::entry('F101'))['notice']);
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form]);
        self::assertStringContainsString('The form has 100 of at most 100 fields.', $html);
        self::assertStringNotContainsString('Add the field', $html);
        self::assertSame(100, preg_match_all('~<tr id="uop-field-f[0-9]+"~', $html));
        self::assertSame('moved', $this->step($manager, $form, 'move', ['field' => 'f100', 'to' => '1'])['notice']);
        self::assertSame('f100', $this->keys($form)[0]);
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
        // The list of forms goes on after a hundred.
        $service = $this->kernel->get(FormService::class);
        for ($i = 1; $i <= 100; ++$i) $service->create($this->admin, $this->scope, 'more_' . $i, 'Synthetic More ' . $i, 'event', ['schema_version' => 1, 'fields' => []], self::NOW, CorrelationId::generate());
        $list = $this->page($manager);
        self::assertSame(100, preg_match_all('~<tr><th scope="row"><a ~', $list));
        self::assertSame(1, preg_match('~<a href="([^"]*after=[^"]*)">Next forms</a>~', $list, $next));
        parse_str((string) wp_parse_url(html_entity_decode($next[1]), PHP_URL_QUERY), $query);
        $rest = $this->page($manager, ['after' => $query['after']]);
        self::assertSame(1, preg_match_all('~<tr><th scope="row"><a ~', $rest));
        self::assertStringContainsString('Synthetic More 100', $rest);
        self::assertStringContainsString('This part of the list is not available.', $this->page($manager, ['after' => PublicId::generate()->to_string()]));
        self::assertStringContainsString('This part of the list is not available.', $this->page($manager, ['after' => 'no id']));
    }

    /** Every control has a name, the choices of a condition are one group, and the page speaks German. */
    public function test_every_control_has_a_label_and_the_page_speaks_german(): void {
        $manager = $this->responsible('event_manager');
        $photos = $this->consent('photos', 'Synthetic Photos');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Name');
        $choice = $this->add($manager, $form, 'Diet', 'select', ['options' => "A\nB"]);
        $consent = $this->add($manager, $form, '', 'consent', ['consent' => $photos]);
        $pages = ['list' => [], 'form' => ['form' => $form], 'field' => ['form' => $form, 'field' => $choice], 'consent field' => ['form' => $form, 'field' => $consent]];
        foreach ($pages as $name => $query) {
            $document = new \DOMDocument();
            @$document->loadHTML('<?xml encoding="UTF-8"><body>' . $this->page($manager, $query) . '</body>');
            $xpath = new \DOMXPath($document);
            $controls = $xpath->query('//input[not(@type="hidden")] | //select | //textarea');
            self::assertGreaterThan(0, $controls->length, $name);
            foreach ($controls as $control) {
                $id = $control->getAttribute('id');
                $labelled = ('' !== $id && $xpath->query('//label[@for="' . $id . '"]')->length > 0) || $xpath->query('ancestor::label', $control)->length > 0 || '' !== $control->getAttribute('aria-label');
                self::assertTrue($labelled, $name . ': no label for ' . $control->nodeName . ' name=' . $control->getAttribute('name'));
                foreach (array_filter(explode(' ', $control->getAttribute('aria-describedby'))) as $help) self::assertSame(1, $xpath->query('//*[@id="' . $help . '"]')->length, $name . ': ' . $help);
            }
            foreach ($xpath->query('//button') as $button) self::assertNotSame('', trim($button->textContent), $name);
            foreach ($xpath->query('//input[@type="radio"]') as $radio) self::assertSame(1, $xpath->query('ancestor::fieldset[legend]', $radio)->length, $name . ': a choice outside a group');
            foreach ($xpath->query('//table[not(@role="presentation")]') as $table) self::assertSame(1, $xpath->query('caption', $table)->length, $name . ': a table without a name');
            $ids = [];
            foreach ($xpath->query('//*[@id]') as $element) $ids[] = $element->getAttribute('id');
            self::assertSame($ids, array_unique($ids), $name . ': an id twice');
        }
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        switch_to_locale('de_DE');
        load_plugin_textdomain('uop-core', false, 'uop-core/languages');
        try {
            $list = $this->page($manager);
            $shown = $this->page($manager, ['form' => $form, 'uop_notice' => 'moved', 'uop_at' => 'name']);
            $field = $this->page($manager, ['form' => $form, 'field' => $choice]);
            $this->trap();
            $refused = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry(''));
        } finally {
            restore_previous_locale();
        }
        self::assertStringContainsString('<h1>Formulare</h1>', $list);
        self::assertStringContainsString('Formular jetzt anlegen', $list);
        self::assertStringContainsString('Das Feld „Name“ steht jetzt an Position 1 von 3.', $shown);
        self::assertStringContainsString('Das Formular hat 3 von höchstens 100 Feldern.', $shown);
        self::assertStringContainsString('Auswahl aus einer Liste', $shown);
        self::assertStringContainsString('Nur abhängig von der Antwort auf ein anderes Feld dieses Formulars', $field);
        self::assertStringContainsString('Es wurde nichts gespeichert. Deine Eingabe steht noch im Formular:', $refused);
        self::assertStringContainsString('Bitte eine Bezeichnung eingeben', $refused);
    }

    /**
     * Second review S-01: two fields that each break a rule are in each other's way, because the service takes no
     * draft that breaks a rule. The page names them all and removes them together; nothing else leaves the draft.
     */
    public function test_fields_that_are_in_each_others_way_are_removed_together(): void {
        $manager = $this->responsible('event_manager');
        $viewer = $this->responsible('viewer');
        $form = $this->form($manager);
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'] as $label) $this->add($manager, $form, $label);
        self::assertSame('saved', $this->change($manager, $form, 'gamma', ['mode' => 'answer', 'on' => 'alpha', 'operator' => 'filled'])['notice']);
        self::assertSame('saved', $this->change($manager, $form, 'epsilon', ['mode' => 'answer', 'on' => 'delta', 'operator' => 'filled'])['notice']);
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame('invalid', $this->step($manager, $form, 'prune')['notice'], 'Nothing is marked.');
        $fields = $this->fields($form);
        $fields[0]['label'] = "Al\x07pha";
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        self::assertSame('invalid', $this->step($manager, $form, 'prune')['notice'], 'One field is repaired on its own page.');
        self::assertStringNotContainsString('Remove all marked fields', $this->page($manager, ['form' => $form]));
        $fields[1]['label'] = "Be\x07ta";
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        $before = $this->state();
        // No step about one of them is taken, whatever it is.
        self::assertSame('other_field', $this->change($manager, $form, 'alpha', ['label' => 'Alpha'])['notice']);
        self::assertSame('other_field', $this->change($manager, $form, 'beta', ['label' => 'Beta'])['notice']);
        self::assertSame('referenced', $this->step($manager, $form, 'remove', ['field' => 'alpha'])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'remove', ['field' => 'beta'])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'remove', ['field' => 'epsilon'])['notice']);
        self::assertSame('other_field', $this->step($manager, $form, 'add', self::entry('Synthetic New'))['notice']);
        self::assertSame('draft_invalid', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame('invalid', $this->step($manager, $form, 'reset')['notice'], 'The draft can be shown; it is not emptied.');
        self::assertSame(self::NOBODY, $this->step($viewer, $form, 'prune'));
        self::assertSame('stale', $this->step($manager, $form, 'prune', ['revision' => (int) $this->row($form)['draft_revision'] - 1])['notice']);
        self::assertSame($before, $this->state());
        $html = $this->page($manager, ['form' => $form]);
        self::assertSame(2, substr_count($html, 'This field breaks a rule. Open it to repair it.'));
        self::assertStringContainsString('then remove the marked fields together.', $html);
        // Removing them is a question first (ADR 322 no. 4), and the question names every field that goes: the two that
        // are marked and the one whose condition reads one of them (second review of 0.3-G, T-17).
        self::assertStringContainsString('&#038;uop_ask=prune#uop-ask">Remove all marked fields from the draft</a>', $html);
        foreach (['name="step" value="prune"', 'id="uop-ask"'] as $absent) self::assertStringNotContainsString($absent, $html);
        $question = $this->page($manager, ['form' => $form, 'uop_ask' => 'prune']);
        foreach (['<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">Remove these 3 fields from the draft?</h3><ul class="ul-disc"><li>Al' . "\x07" . 'pha</li><li>Be' . "\x07" . 'ta</li><li>Gamma</li></ul>',
            'every field that breaks a rule once they are gone, for example because its condition reads one of them. Published versions keep their fields. Nothing has been changed yet.',
            '<input type="hidden" name="step" value="prune"><input type="hidden" name="revision" value="' . $this->row($form)['draft_revision'] . '">', '>Yes, remove these fields</button>',
            '<a class="button" href="' . esc_url(FormScreen::url($form)) . '">Cancel</a>'] as $expected) self::assertStringContainsString($expected, $question);
        self::assertStringNotContainsString('>Remove all marked fields from the draft</a>', $question);
        preg_match_all('/\bid="([^"]+)"/', $question, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1], 'No id twice on the page with the question.');
        self::assertSame(substr_count($question, '<form '), substr_count($question, '</form>'));
        self::assertStringNotContainsString('id="uop-ask"', $this->page($manager, ['form' => $form, 'uop_ask' => 'reset']), 'A draft that can be shown is not asked about emptying.');
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['form' => $form, 'uop_ask' => 'prune']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['>Diese 3 Felder aus dem Entwurf entfernen?</h3>', 'Die Liste nennt die markierten Felder und jedes Feld, das eine Regel verletzt, sobald sie entfernt sind', '>Ja, diese Felder entfernen</button>', '>Abbrechen</a>'] as $expected) self::assertStringContainsString($expected, $german);
        self::assertSame($before, $this->state());
        self::assertStringContainsString('When several fields are marked, the list offers to remove them together.', $this->page($manager, ['form' => $form, 'uop_notice' => 'other_field']));
        // Sent as the browser sends it: the two fields go, and with them the field that read one of them.
        $this->trap();
        $to = $this->send($manager, ['form' => $form, 'step' => 'prune', 'revision' => $this->row($form)['draft_revision']]);
        self::assertStringContainsString('uop_notice=pruned', $to);
        self::assertStringEndsWith('#uop-field-new', $to);
        self::assertSame(['delta', 'epsilon'], $this->keys($form));
        self::assertSame($fields[3], $this->field($form, 'delta'));
        self::assertSame($fields[4], $this->field($form, 'epsilon'), 'A condition between fields that stay is kept.');
        $html = $this->page($manager, ['form' => $form, 'uop_notice' => 'pruned']);
        self::assertMatchesRegularExpression('~role="status"[^>]*><p>The marked fields were removed from the draft\.~', $html);
        self::assertStringNotContainsString('breaks a rule', $html);
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
        self::assertSame(2, (int) $this->db->rows('SELECT MAX(version) AS v FROM %i', [$this->prefix . 'form_versions'])[0]['v'], 'Version 1 keeps its five fields.');

        // Second review of 0.3-G, T-17: the rules name one kind of problem at a time. Behind two marked fields two others
        // can wait that read each other; the list marks them only once the first two are gone. The question names all
        // four before anything is removed, and the step removes exactly those.
        $circle = $this->form($manager, 'Synthetic Circle');
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'] as $label) $this->add($manager, $circle, $label);
        $fields = $this->fields($circle);
        $fields[0]['label'] = "Al\x07pha";
        $fields[1]['label'] = "Be\x07ta";
        $fields[2]['visible_when'] = ['schema_version' => 1, 'source' => 'registration', 'field' => 'delta', 'operator' => 'exists'];
        $fields[3]['visible_when'] = ['schema_version' => 1, 'source' => 'registration', 'field' => 'gamma', 'operator' => 'exists'];
        $this->plant($circle, ['schema_version' => 1, 'fields' => $fields]);
        $html = $this->page($manager, ['form' => $circle]);
        self::assertSame(2, substr_count($html, 'This field breaks a rule. Open it to repair it.'));
        $question = $this->page($manager, ['form' => $circle, 'uop_ask' => 'prune']);
        self::assertStringContainsString('>Remove these 4 fields from the draft?</h3><ul class="ul-disc"><li>Al' . "\x07" . 'pha</li><li>Be' . "\x07" . 'ta</li><li>Gamma</li><li>Delta</li></ul>', $question);
        self::assertSame('pruned', $this->step($manager, $circle, 'prune')['notice']);
        self::assertSame(['epsilon'], $this->keys($circle));

        // Two keys or two consent texts that are there twice: repairing is not possible on the page, removing both is.
        $twice = [$fields[3], $fields[3], $fields[4]];
        $this->plant($form, ['schema_version' => 1, 'fields' => $twice]);
        self::assertSame('draft_unusable', $this->step($manager, $form, 'prune')['notice'], 'The page shows fields by their key.');
        self::assertSame('reset', $this->step($manager, $form, 'reset')['notice']);
        self::assertSame([], $this->keys($form));
    }

    /**
     * Second review S-02 and S-03: the page calls a stored condition its own only when it would write it exactly
     * like that. Everything else is shown in words and kept, so saving a field as shown never rewrites a condition.
     */
    public function test_a_condition_the_page_would_write_otherwise_is_kept_as_it_is(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        $this->add($manager, $form, 'Count', 'number');
        $this->add($manager, $form, 'Day', 'date');
        $this->add($manager, $form, 'Size', 'select', ['options' => "S\nM"]);
        $this->add($manager, $form, 'Days', 'multiselect', ['options' => "Mon\nTue"]);
        $this->add($manager, $form, 'Word');
        $this->add($manager, $form, 'Target');
        $forms = $this->kernel->get(FormService::class);
        $reads = static fn(string $field, string $operator, mixed $value): array => ['schema_version' => 1, 'source' => 'registration', 'field' => $field, 'operator' => $operator, 'value' => $value];
        $store = function (string $in, array $condition) use ($forms, $manager): void {
            $fields = $this->fields($in);
            $fields[count($fields) - 1]['visible_when'] = $condition;
            $forms->save_draft(new Actor($manager), $this->scope, PublicId::from_string($in), (int) $this->row($in)['draft_revision'], ['schema_version' => 1, 'fields' => $fields], self::NOW, CorrelationId::generate());
        };
        // What the page writes itself comes back as its own choice, and sending the form as shown changes nothing.
        foreach ([
            'a whole number' => [$reads('count', 'eq', 5), 'is', '5'],
            'a number with a fraction' => [$reads('count', 'lt', 12.5), 'lt', '12.5'],
            'a date' => [$reads('day', 'date_before', '2031-07-15'), 'before', '2031-07-15'],
            'an option of one' => [$reads('size', 'neq', 'M'), 'is_not', 'M'],
            'an option of several' => [$reads('days', 'in', ['Mon']), 'contains', 'Mon'],
            'a text of two words' => [$reads('word', 'eq', 'two words'), 'is', 'two words'],
        ] as $what => [$condition, $operator, $value]) {
            $store($form, $condition);
            $html = $this->page($manager, ['form' => $form, 'field' => 'target']);
            self::assertStringContainsString('value="answer" checked=\'checked\'', $html, $what);
            self::assertStringNotContainsString('value="keep"', $html, $what);
            self::assertStringContainsString('name="value" value="' . $value . '"', $html, $what);
            self::assertStringContainsString('<option value="' . $operator . '" selected=\'selected\'>', $html, $what);
            self::assertStringContainsString('<option value="' . $condition['field'] . '" selected=\'selected\'>', $html, $what);
            $before = $this->state();
            self::assertSame('unchanged', $this->change($manager, $form, 'target', ['mode' => 'answer', 'on' => $condition['field'], 'operator' => $operator, 'value' => $value])['notice'], $what);
            self::assertSame($before, $this->state(), $what);
        }
        // What another program wrote in another way is kept, character for character, also when the label changes.
        $label = 0;
        foreach ([
            'a number as text' => $reads('count', 'eq', '5'),
            'a number the page does not take' => $reads('count', 'lt', 1.0E+25),
            'a number with many places' => $reads('count', 'gt', 0.1234567),
            'a date written by day' => $reads('day', 'eq', '15.07.2031'),
            'an option the field does not have' => $reads('size', 'eq', 'XL'),
            'a comparison for another type' => $reads('size', 'in', ['M']),
            'an option with blank space' => $reads('size', 'eq', ' M '),
            'an empty value' => $reads('count', 'eq', ''),
            'a group of one' => ['schema_version' => 1, 'all' => [array_diff_key($reads('count', 'eq', 5), ['schema_version' => 1])]],
            'another order of the same parts' => ['schema_version' => 1, 'value' => 5, 'operator' => 'eq', 'field' => 'count', 'source' => 'registration'],
        ] as $what => $condition) {
            $store($form, $condition);
            $html = $this->page($manager, ['form' => $form, 'field' => 'target']);
            self::assertStringContainsString('value="keep" checked=\'checked\'', $html, $what);
            self::assertStringContainsString('This condition is none of the choices below', $html, $what);
            self::assertStringContainsString('name="value" value=""', $html, $what);
            self::assertSame('unchanged', $this->change($manager, $form, 'target')['notice'], $what);
            self::assertSame('saved', $this->change($manager, $form, 'target', ['label' => 'Target ' . ++$label])['notice'], $what);
            self::assertSame($condition, $this->field($form, 'target')['visible_when'], $what);
            self::assertSame('Target ' . $label, $this->field($form, 'target')['label'], $what);
        }
        // Second review of 0.3-G, T-18: a text a form field cannot send back as it is. Blank space at the ends goes on the way
        // in, and a line holds neither a line break nor a tabulator: shown as a choice of the page, such a value would be
        // rewritten by saving the field as shown.
        foreach (['blank space around it' => ' x ', 'a line break' => "x\ny", 'a tabulator at its end' => "x\t", 'a tabulator inside' => "x\ty"] as $what => $value) {
            $fields = $this->fields($form);
            $fields[count($fields) - 1]['visible_when'] = $reads('word', 'eq', $value);
            $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
            self::assertStringContainsString('value="keep" checked=\'checked\'', $this->page($manager, ['form' => $form, 'field' => 'target']), $what);
            self::assertSame('unchanged', $this->change($manager, $form, 'target')['notice'], $what);
            self::assertSame($value, $this->field($form, 'target')['visible_when']['value'], $what);
        }
        // A whole number stored with a fraction is another value than the page would write. (Stored again, JSON drops the fraction.)
        $fields = $this->fields($form);
        $fields[count($fields) - 1]['visible_when'] = $reads('count', 'eq', 5.0);
        $this->plant($form, json_encode(['schema_version' => 1, 'fields' => $fields], JSON_PRESERVE_ZERO_FRACTION));
        self::assertSame(5.0, $this->field($form, 'target')['visible_when']['value']);
        self::assertStringContainsString('value="keep" checked=\'checked\'', $this->page($manager, ['form' => $form, 'field' => 'target']));
        self::assertSame('unchanged', $this->change($manager, $form, 'target')['notice']);
        self::assertSame('saved', $this->change($manager, $form, 'target', ['mode' => 'none'])['notice'], 'Whoever chooses otherwise replaces it.');
        self::assertArrayNotHasKey('visible_when', $this->field($form, 'target'));

        // An age rule in a form that belongs to no event: the page offers no age there, so it keeps the rule.
        $plain = $this->form($manager, 'Synthetic Members', 'organization');
        $this->add($manager, $plain, 'Target');
        $age = ['schema_version' => 1, 'source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_gte_at', 'value' => 16, 'context' => 'event.start'];
        $store($plain, $age);
        $html = $this->page($manager, ['form' => $plain, 'field' => 'target']);
        self::assertStringContainsString('value="keep" checked=\'checked\'', $html);
        self::assertStringNotContainsString('value="age"', $html);
        self::assertSame(1, substr_count($html, "checked='checked'"), 'Exactly one choice is made, as in every form of a field.');
        $this->trap();
        self::assertStringContainsString('uop_notice=saved', $this->send($manager, ['form' => $plain, 'step' => 'change', 'revision' => $this->row($plain)['draft_revision'], 'field' => 'target', 'label' => 'Target, renamed', 'required' => '', 'options' => '', 'mode' => 'keep']));
        self::assertSame([$age, 'Target, renamed'], [$this->field($plain, 'target')['visible_when'], $this->field($plain, 'target')['label']]);
        // In a form for events the same rule is a choice of the page.
        $store($form, $age);
        self::assertStringContainsString('value="age" checked=\'checked\'', $this->page($manager, ['form' => $form, 'field' => 'target']));
    }

    /**
     * Second review S-06: a draft of another version, or with something next to its fields, is not rewritten as a
     * draft of this page; and a circle of conditions is put down to the fields on it.
     */
    public function test_a_draft_of_another_kind_is_not_rewritten_and_a_circle_is_named(): void {
        $manager = $this->responsible('event_manager');
        $form = $this->form($manager);
        foreach (['Alpha', 'Beta', 'Gamma'] as $label) $this->add($manager, $form, $label);
        $fields = $this->fields($form);
        foreach ([
            'another version' => ['schema_version' => 2, 'fields' => $fields],
            'the version as text' => ['schema_version' => '1', 'fields' => $fields],
            'no version' => ['fields' => $fields],
            'something next to the fields' => ['schema_version' => 1, 'fields' => $fields, 'layout' => ['columns' => 2]],
        ] as $what => $draft) {
            $this->plant($form, $draft);
            $before = $this->state();
            foreach ([['add', self::entry('Synthetic New')], ['change', ['field' => 'alpha', 'label' => 'Changed', 'mode' => 'none']], ['move', ['field' => 'alpha', 'to' => 'down']], ['remove', ['field' => 'alpha']], ['prune', []]] as [$step, $more]) {
                self::assertSame('draft_unusable', $this->step($manager, $form, $step, $more)['notice'], $what . ': ' . $step);
            }
            self::assertSame('draft_invalid', $this->step($manager, $form, 'publish')['notice'], $what);
            self::assertSame($before, $this->state(), $what);
            $html = $this->page($manager, ['form' => $form]);
            self::assertStringContainsString('The stored draft of this form cannot be shown field by field', $html, $what);
            // Emptying is a question first (ADR 322 no. 4; second review of 0.3-G, T-13): the stored draft cannot be brought back.
            self::assertStringContainsString('&#038;uop_ask=reset#uop-ask">Start again with an empty draft</a>', $html, $what);
            foreach (['name="step" value="reset"', 'id="uop-ask"'] as $absent) self::assertStringNotContainsString($absent, $html, $what);
            $question = $this->page($manager, ['form' => $form, 'uop_ask' => 'reset']);
            foreach (['<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1"><h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">Replace the stored draft with an empty one?</h3><p>The stored draft is lost and cannot be brought back. A published version stays as it is. Nothing has been changed yet.</p>',
                '<input type="hidden" name="step" value="reset">', '>Yes, start with an empty draft</button>', '<a class="button" href="' . esc_url(FormScreen::url($form)) . '">Cancel</a>'] as $expected) self::assertStringContainsString($expected, $question, $what);
            self::assertStringNotContainsString('>Start again with an empty draft</a>', $question, $what);
            self::assertStringNotContainsString('id="uop-ask"', $this->page($manager, ['form' => $form, 'uop_ask' => 'prune']), $what);
            self::assertSame($before, $this->state(), $what);
            self::assertStringNotContainsString('name="step" value="add"', $html, $what);
            self::assertStringContainsString('The stored draft of this form cannot be shown field by field', $this->page($manager, ['form' => $form, 'field' => 'alpha']), $what);
        }
        self::assertSame('reset', $this->step($manager, $form, 'reset')['notice']);

        // A circle: every field on it is marked, the others are not, and opening one of them leads out.
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $label) $this->add($manager, $form, $label);
        $fields = $this->fields($form);
        $reads = static fn(string $field): array => ['schema_version' => 1, 'source' => 'registration', 'field' => $field, 'operator' => 'exists'];
        $fields[0]['visible_when'] = $reads('beta');
        $fields[1]['visible_when'] = $reads('alpha');
        $fields[2]['visible_when'] = $reads('alpha');
        $this->plant($form, ['schema_version' => 1, 'fields' => $fields]);
        $html = $this->page($manager, ['form' => $form]);
        self::assertSame(2, substr_count($html, 'This field breaks a rule. Open it to repair it.'));
        foreach (['alpha', 'beta'] as $key) self::assertMatchesRegularExpression('~<tr id="uop-field-' . $key . '"[^>]*>(?:(?!</tr>).)*This field breaks a rule~s', $html);
        foreach (['gamma', 'delta'] as $key) self::assertDoesNotMatchRegularExpression('~<tr id="uop-field-' . $key . '"[^>]*>(?:(?!</tr>).)*This field breaks a rule~s', $html);
        self::assertStringContainsString('Where two fields break a rule together, repairing one of them is enough.', $html);
        $before = $this->state();
        self::assertSame('other_field', $this->change($manager, $form, 'delta', ['label' => 'Changed'])['notice']);
        self::assertSame(self::refused($form, ['mode' => 'condition_broken'], 'alpha'), $this->change($manager, $form, 'alpha'));
        self::assertSame($before, $this->state());
        self::assertStringContainsString('This field breaks a rule for forms: The chosen field is itself shown depending on this field.', $this->page($manager, ['form' => $form, 'field' => 'alpha']));
        self::assertSame('saved', $this->change($manager, $form, 'alpha', ['mode' => 'none'])['notice']);
        self::assertStringNotContainsString('breaks a rule', $this->page($manager, ['form' => $form]));
        self::assertSame($fields[1]['visible_when'], $this->field($form, 'beta')['visible_when']);
        self::assertSame('published', $this->step($manager, $form, 'publish')['notice']);
    }

    /**
     * Second review S-05, S-08, S-11 and S-14: places a counter-check found without a test. What a refused form
     * sent comes back character for character, a step is read the way a browser sends it, an outdated page is
     * told so first, and the page is in the menu for the right of WordPress that goes with managing forms.
     */
    public function test_what_the_second_review_found_without_a_test(): void {
        $manager = $this->responsible('event_manager');
        $viewer = $this->responsible('viewer');
        $this->trap();
        // A refused title and a refused key come back as they were typed, not as a browser reads them.
        $html = $this->send($manager, ['step' => 'create', 'form' => '', 'title' => 'Camp &amp; &#8211; more', 'context' => 'event', 'key' => 'a&amp;b']);
        self::assertSame('Camp &amp; &#8211; more', self::shown('~name="title" value="([^"]*)"~', $html));
        self::assertSame('a&amp;b', self::shown('~name="key" value="([^"]*)"~', $html));
        self::assertMatchesRegularExpression('~id="uop-form-key-error"><strong>A key has lower-case letters~', $html);
        $form = $this->form($manager);
        $html = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry('Diet &lt; &amp;', 'text', ['key' => 'x&#38;y']));
        self::assertSame('x&#38;y', self::shown('~name="key" value="([^"]*)"~', $html));
        self::assertSame('Diet &lt; &amp;', self::shown('~name="label" value="([^"]*)"~', $html));
        self::assertSame([], $this->keys($form));

        // A title is one line that shows something, whatever way it arrives (FormRepository).
        $before = $this->state();
        foreach (['bell' => "Synthetic\x07", 'line separator' => "Synthetic\u{2028}two", 'next line' => "Synthetic\u{0085}two", 'override' => "Synthetic\u{202E}two", 'filler only' => "\u{3164}", 'no-break space at the end' => "Synthetic\u{00A0}", 'too long' => str_repeat('a', 192)] as $what => $title) {
            self::assertSame(['notice' => 'check', 'form' => '', 'field' => '', 'errors' => ['title' => 'title'], 'focus' => '', 'at' => ''], $this->step($manager, '', 'create', ['title' => $title, 'context' => 'event', 'key' => '']), $what);
            try {
                $this->kernel->get(FormService::class)->create(new Actor($manager), $this->scope, 'synthetic_title', $title, 'event', ['schema_version' => 1, 'fields' => []], self::NOW, CorrelationId::generate());
                self::fail('The service took a title: ' . $what);
            } catch (\InvalidArgumentException $refusal) {
                self::assertSame('Invalid form root properties.', $refusal->getMessage(), $what);
            }
        }
        self::assertSame($before, $this->state());

        // The browser sends line ends of its own and blank space around an entry; the page reads the entry without them.
        $to = $this->send($manager, ['form' => $form, 'step' => 'add', 'revision' => $this->row($form)['draft_revision']] + self::entry("  Size \r\n", 'select', ['options' => " S \r\nM\r\n\r\n L\r\n"]));
        self::assertStringContainsString('uop_notice=added', $to);
        self::assertSame(['Size', ['S', 'M', 'L']], [$this->field($form, 'size')['label'], $this->field($form, 'size')['options']]);

        // The fields that read a field are named as they are stored.
        $this->add($manager, $form, 'Why &amp; <b>how</b>');
        self::assertSame('saved', $this->change($manager, $form, 'why_amp_b_how_b', ['mode' => 'answer', 'on' => 'size', 'operator' => 'filled'])['notice']);
        $html = $this->page($manager, ['form' => $form, 'field' => 'size']);
        self::assertSame('This field cannot be removed: whether these fields are shown depends on its answer: “Why &amp; <b>how</b>”. Change their conditions first.', self::shown('~<p>(This field cannot be removed:[^<]*)</p>~', $html));
        self::assertStringNotContainsString('<b>how</b>', $html);

        // A refused step of one form of the page does not empty the other forms of the page.
        $html = $this->send($manager, ['form' => $form, 'step' => 'move', 'revision' => $this->row($form)['draft_revision'], 'field' => 'size', 'to' => '99'], null, ['form' => $form, 'field' => 'size']);
        self::assertMatchesRegularExpression('~id="uop-form-to-error"><strong>Choose a position the form has\.~', $html);
        self::assertStringContainsString('name="label" value="Size"', $html);
        self::assertStringContainsString("S\nM\nL</textarea>", $html);

        // An outdated page is told so first, also when its step would change nothing or names a field that is gone.
        $seen = (int) $this->row($form)['draft_revision'];
        $this->add($manager, $form, 'Added meanwhile');
        $before = $this->state();
        self::assertSame('stale', $this->change($manager, $form, 'size', ['revision' => $seen])['notice']);
        self::assertSame('stale', $this->step($manager, $form, 'move', ['field' => 'size', 'to' => 'up', 'revision' => $seen])['notice']);
        self::assertSame('stale', $this->step($manager, $form, 'remove', ['field' => 'gone', 'revision' => $seen])['notice']);
        self::assertSame('stale', $this->step($manager, $form, 'reset', ['revision' => $seen])['notice']);
        self::assertSame('stale', $this->step($manager, $form, 'anything', ['revision' => $seen])['notice']);
        self::assertSame(self::NOBODY, $this->change($viewer, $form, 'size', ['revision' => $seen]), 'Who may not read the form learns nothing about its revision.');
        self::assertSame($before, $this->state());

        // A number is read without a thousands separator, and the message says so.
        $this->add($manager, $form, 'Count', 'number');
        foreach (['1.000,5', '1,000.5', '1 000', '1e3', '0x10', '１２', '+5', '.5', '5.'] as $entry) {
            self::assertSame(self::refused($form, ['value' => 'value_number'], 'size'), $this->change($manager, $form, 'size', ['mode' => 'answer', 'on' => 'count', 'operator' => 'lt', 'value' => $entry]), $entry);
        }
        $html = $this->send($manager, ['form' => $form, 'step' => 'change', 'revision' => $this->row($form)['draft_revision'], 'field' => 'size', 'label' => 'Size', 'required' => '', 'options' => "S\nM\nL", 'mode' => 'answer', 'on' => 'count', 'operator' => 'lt', 'value' => '1.000,5'], null, ['form' => $form, 'field' => 'size']);
        self::assertMatchesRegularExpression('~id="uop-form-value-error"><strong>Enter a number without a thousands separator, for example 1200 or 12\.5\.~', $html);

        // Options sent for a type without a choice: the message has a row to stand at, and the entry is in it.
        $html = $this->send($manager, ['form' => $form, 'step' => 'change', 'revision' => $this->row($form)['draft_revision'], 'field' => 'count', 'label' => 'Count', 'required' => '', 'options' => "One &amp; two\nThree", 'mode' => 'none'], null, ['form' => $form, 'field' => 'count']);
        self::assertMatchesRegularExpression('~id="uop-form-options-error"><strong>Only the types with a choice have options\.~', $html);
        self::assertSame("One &amp; two\nThree", self::shown('~<textarea[^>]*name="options"[^>]*>([^<]*)</textarea>~', $html));
        self::assertArrayNotHasKey('options', $this->field($form, 'count'));

        // A title many forms share: the page numbers the key it makes up, and says when it runs out of numbers.
        $keys = [];
        for ($i = 1; $i <= 28; ++$i) {
            $keys[] = $this->row($this->form($manager, 'Synthetic Same'))['form_key'];
        }
        self::assertSame(array_merge(['synthetic_same'], array_map(static fn(int $n): string => 'synthetic_same_' . $n, range(2, 28))), $keys);
        $before = $this->state();
        self::assertSame(['notice' => 'check', 'form' => '', 'field' => '', 'errors' => ['key' => 'form_key_needed'], 'focus' => '', 'at' => ''], $this->step($manager, '', 'create', ['title' => 'Synthetic Same', 'context' => 'event', 'key' => '']));
        self::assertSame(['key' => 'form_key_taken'], $this->step($manager, '', 'create', ['title' => 'Synthetic Same', 'context' => 'event', 'key' => 'synthetic_same_5'])['errors']);
        self::assertSame($before, $this->state());
        $html = $this->send($manager, ['step' => 'create', 'form' => '', 'title' => 'Synthetic Same', 'context' => 'event', 'key' => '']);
        self::assertMatchesRegularExpression('~id="uop-form-key-error"><strong>The organization already has many forms with this title, so no free key could be made from it\. Enter a key of your own\.~', $html);
        self::assertSame('created', $this->step($manager, '', 'create', ['title' => 'Synthetic Same', 'context' => 'event', 'key' => 'synthetic_same_own'])['notice']);

        // The page stands below the menu of the plugin for the right of WordPress that goes with managing forms, and receives its forms itself.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $submenu;
        $screen = $this->kernel->get(FormScreen::class);
        wp_set_current_user($manager);
        $screen->add_page();
        $entry = array_values(array_filter($submenu[AdminMenu::PAGE] ?? [], static fn(array $item): bool => FormScreen::PAGE === $item[2]));
        self::assertSame(['Forms', 'uop_manage_forms'], [$entry[0][0] ?? null, $entry[0][1] ?? null]);
        self::assertNotFalse(has_action('load-' . get_plugin_page_hookname(FormScreen::PAGE, AdminMenu::PAGE), [$screen, 'receive']));
        self::assertTrue(user_can($manager, 'uop_manage_forms'));
        self::assertFalse(user_can($viewer, 'uop_manage_forms'));
        self::assertFalse(has_action('admin_post_' . FormScreen::ACTION));
        self::assertFalse(has_action('admin_post_nopriv_' . FormScreen::ACTION));
        wp_set_current_user(0);
    }
}
