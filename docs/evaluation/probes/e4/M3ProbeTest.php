<?php
// E4 evaluation probe for M3 (not part of the product; never commit).
// Observations are appended to <plugin>/.e4m3-probe.log; hard expectations are asserted at the end of each test.
namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Profile\ProfileService;
use UOP\Application\Policy\{Actor, CapabilityRegistry, PolicyService, ProjectionService};
use UOP\Application\Query\M3ReadService;
use UOP\Core\{Bootstrap, CorrelationId, EventModule, PublicId, TransactionManager};
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, DelegationRepository, EventRepository, FormRepository, Installer, OccurrenceRepository, OutboxRepository, PageRequest, PersonRepository, ProfileFieldRepository, ProfileValueRepository, SchemaManifest, WpdbConnection};

final class E4M3ProbeTest extends TestCase {
    private WpdbConnection $db;
    private OrgScope $scope;
    private string $prefix;
    private array $mismatch = [];
    private const NOW = '2030-01-01 00:00:00';
    private const DRAFT = ['schema_version' => 1, 'fields' => [['key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true]]];

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id'] as $key) delete_option($key);
        Installer::runner()->run();
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        CapabilityRegistry::install();
        if (!post_type_exists('uop_event')) EventModule::register_type(); // production CPT arguments
        // Production composition root: the real M3Controller is hooked to rest_api_init.
        Bootstrap::deactivate();
        Bootstrap::boot();
        $GLOBALS['wp_rest_server'] = null;
        $this->mismatch = [];
        $this->note('=====', $this->name());
    }

    private function note(string $id, mixed $value): void {
        $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        file_put_contents(dirname(__DIR__, 2) . '/.e4m3-probe.log', sprintf("%-8s %s\n", $id, $text), FILE_APPEND);
    }
    private function expect(string $id, mixed $expected, mixed $actual): void {
        $ok = $expected === $actual;
        $this->note($id, ($ok ? 'OK   ' : 'DIFF ') . 'expected=' . json_encode($expected) . ' actual=' . json_encode($actual, JSON_PARTIAL_OUTPUT_ON_ERROR));
        if (!$ok) $this->mismatch[] = $id;
    }
    private function finish(): void { self::assertSame([], $this->mismatch, 'Expectations that did not hold (see .e4m3-probe.log)'); }

    private function mkuser(string $label, array $roles): int {
        $id = wp_create_user('e4m3_' . $label . '_' . bin2hex(random_bytes(3)), wp_generate_password(24), 'e4m3_' . $label . '_' . bin2hex(random_bytes(3)) . '@example.invalid');
        self::assertIsInt($id);
        $u = new \WP_User($id);
        $u->set_role(array_shift($roles));
        foreach ($roles as $r) $u->add_role($r);
        return $id;
    }
    /** Services wired exactly like IdentityModule/M3Module (real user_can). */
    private function services(): array {
        $people = new PersonRepository($this->db, $this->prefix);
        $fields = new ProfileFieldRepository($this->db, $this->prefix);
        $values = new ProfileValueRepository($this->db, $this->prefix);
        $forms = new FormRepository($this->db, $this->prefix);
        $events = new EventRepository($this->db, $this->prefix);
        $occ = new OccurrenceRepository($this->db, $this->prefix);
        $assign = new AssignmentRepository($this->db, $this->prefix);
        $policy = new PolicyService($people, new DelegationRepository($this->db, $this->prefix), $assign, static fn (int $u, string $c): bool => user_can($u, $c));
        $tx = new TransactionManager($this->db, static function (int $n): void {}, static function (\Throwable $e): void {});
        $audit = new AuditWriter($this->db, $this->prefix);
        $outbox = new OutboxRepository($this->db, $this->prefix);
        return [
            'people' => $people, 'fields' => $fields, 'values' => $values, 'forms' => $forms, 'events' => $events, 'occ' => $occ, 'assign' => $assign, 'policy' => $policy,
            'form' => new FormService($forms, $policy, $tx, $audit, $outbox),
            'event' => new EventService($events, $occ, $policy, $tx, $audit, $outbox),
            'profile' => new ProfileService($fields, $values, $people, $policy, $tx, $audit, $outbox),
            'read' => new M3ReadService($people, $fields, $values, $events, $occ, $forms, $policy, new ProjectionService($policy)),
        ];
    }
    private function rest(string $method, string $path, mixed $json = null, array $query = [], ?string $raw = null): array {
        $r = new \WP_REST_Request($method, $path);
        foreach ($query as $k => $v) $r->set_param($k, $v);
        if (null !== $json || null !== $raw) { $r->set_header('content-type', 'application/json'); $r->set_body($raw ?? wp_json_encode($json)); }
        try { $resp = rest_do_request($r); } catch (\Throwable $e) { return ['EXC', get_class($e) . ': ' . $e->getMessage(), null]; }
        $data = $resp->get_data();
        return [$resp->get_status(), is_array($data) && isset($data['code']) ? $data['code'] : 'ok', $data];
    }
    private function cnt(string $table): int { return (int) $this->db->rows('SELECT COUNT(*) AS c FROM %i', [$this->prefix . $table])[0]['c']; }
    private function snap(): array {
        $forms = $this->db->rows('SELECT id, draft_revision, status, current_version_id, draft_schema_json, updated_at FROM %i ORDER BY id ASC', [$this->prefix . 'forms']);
        return ['forms' => count($forms), 'forms_md5' => md5(serialize($forms)), 'versions' => $this->cnt('form_versions'), 'audit' => $this->cnt('audit_log'), 'outbox' => $this->cnt('domain_events')];
    }
    private function rev(string $uuid): int {
        return (int) $this->db->rows('SELECT draft_revision FROM %i WHERE public_id = %s', [$this->prefix . 'forms', PublicId::from_string($uuid)->to_binary()])[0]['draft_revision'];
    }
    private function seed_org(string $slug): OrgScope {
        $this->db->execute('INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), $slug, $slug, 'active', self::NOW, self::NOW]);
        return new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', $slug])[0]['id']);
    }
    private function call(callable $fn): string {
        try { $r = $fn(); return 'RETURN ' . (is_object($r) ? get_class($r) : json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR)); }
        catch (\Throwable $e) { return 'THROWS ' . get_class($e) . ': ' . $e->getMessage(); }
    }

    // ---------------------------------------------------------------- P1
    public function test_p1_rest_permission_matrix_and_side_effects(): void {
        $s = $this->services();
        self::assertNotNull(get_role('uop_org_manager'));
        $admin = $this->mkuser('admin', ['administrator']);
        $users = [
            'anonymous' => 0,
            'admin' => $admin,
            'orgmgr+orgassign' => $this->mkuser('orgmgr', ['uop_org_manager']),
            'evmgr+orgassign' => $this->mkuser('evmgro', ['uop_event_manager']),
            'evmgr+eventassign' => $this->mkuser('evmgre', ['uop_event_manager']),
            'evmgr_noassign' => $this->mkuser('evmgrn', ['uop_event_manager']),
            'viewer+orgassign' => $this->mkuser('viewer', ['uop_viewer']),
            'staff+orgassign' => $this->mkuser('staff', ['uop_staff']),
            'subscriber+orgmgrassign' => $this->mkuser('sub', ['subscriber']),
            'wp_editor' => $this->mkuser('editor', ['editor']),
            'wp_editor+evmgr+orgassign' => $this->mkuser('edev', ['editor', 'uop_event_manager']),
        ];
        wp_set_current_user($admin);
        $created = $this->rest('POST', '/uop/v1/forms', ['key' => 'p1_form', 'title' => 'P1 form', 'context' => 'event', 'draft' => self::DRAFT]);
        $this->expect('P1.00', 200, $created[0]);
        $this->note('P1.00k', array_keys((array) $created[2]));
        $F = $created[2]['public_id'];
        $post = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'E4 synthetic event', 'post_status' => 'publish', 'post_author' => $admin]);
        $event = $s['event']->configure(new Actor($admin), $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate())->to_string();
        $s['event']->add_occurrence(new Actor($admin), $this->scope, $post, new OccurrenceWindow('2030-06-01T10:00:00+02:00', '2030-06-01T12:00:00+02:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate());
        $person = PublicId::generate();
        $s['people']->create($this->scope, $person, 'Synthetic Person', null, self::NOW);
        $field = $s['profile']->define(new Actor($admin), $this->scope, ['key' => 'nick', 'type' => 'text', 'label' => 'Nick'], self::NOW, CorrelationId::generate());
        $s['profile']->replace_value(new Actor($admin), $this->scope, $person, $field, 'syn', self::NOW, CorrelationId::generate());
        $s['assign']->grant($this->scope, $users['orgmgr+orgassign'], 'org_manager', 'organization', 0, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['evmgr+orgassign'], 'event_manager', 'organization', 0, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['evmgr+eventassign'], 'event_manager', 'event', $post, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['viewer+orgassign'], 'viewer', 'organization', 0, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['staff+orgassign'], 'staff', 'organization', 0, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['subscriber+orgmgrassign'], 'org_manager', 'organization', 0, 'personal', self::NOW);
        $s['assign']->grant($this->scope, $users['wp_editor+evmgr+orgassign'], 'event_manager', 'organization', 0, 'personal', self::NOW);
        $handlers = rest_get_server()->get_routes()['/uop/v1/forms/(?P<uuid>[0-9a-f-]{36})/draft'] ?? [];
        $this->note('P1.rt', 'handlers for PUT draft route: ' . count($handlers) . '; permission_callback=' . ($handlers[0]['permission_callback'][1] ?? '?'));
        $formAllowed = ['admin', 'orgmgr+orgassign', 'evmgr+orgassign', 'wp_editor+evmgr+orgassign'];
        $i = 0;
        foreach ($users as $label => $uid) {
            ++$i;
            wp_set_current_user($uid);
            $allowed = in_array($label, $formAllowed, true);
            $deny = 0 === $uid ? 401 : 403;
            $caps = ['uop_manage_forms' => user_can($uid, 'uop_manage_forms'), 'uop_manage_events' => user_can($uid, 'uop_manage_events'), 'uop_manage_settings' => user_can($uid, 'uop_manage_settings'), 'edit_post(event)' => user_can($uid, 'edit_post', $post)];
            $this->note("P1.$i", "--- $label caps=" . json_encode($caps));
            $r = $this->rest('GET', '/uop/v1/forms');
            $this->expect("P1.$i.a GET /forms", $allowed ? 200 : $deny, $r[0]);
            $r = $this->rest('GET', "/uop/v1/forms/$F");
            $this->expect("P1.$i.b GET /forms/{id}", $allowed ? 200 : $deny, $r[0]);
            $before = $this->snap();
            $draft = self::DRAFT; $draft['fields'][0]['label'] = 'Changed by ' . $label;
            $r = $this->rest('PUT', "/uop/v1/forms/$F/draft", ['revision' => $this->rev($F), 'draft' => $draft]);
            $this->expect("P1.$i.c PUT draft [" . $r[1] . ']', $allowed ? 200 : $deny, $r[0]);
            $mid = $this->snap();
            $this->expect("P1.$i.c side effects (state changed?)", $allowed, $before !== $mid);
            $r = $this->rest('POST', "/uop/v1/forms/$F/publish", ['revision' => $this->rev($F)]);
            $this->expect("P1.$i.d POST publish [" . $r[1] . ']', $allowed ? 200 : $deny, $r[0]);
            $after = $this->snap();
            $this->expect("P1.$i.d side effects (state changed?)", $allowed, $mid !== $after);
            $r = $this->rest('POST', '/uop/v1/forms', ['key' => 'p1_new_' . $i, 'title' => 'New ' . $i, 'context' => 'event', 'draft' => self::DRAFT]);
            $this->expect("P1.$i.e POST /forms [" . $r[1] . ']', $allowed ? 200 : $deny, $r[0]);
            $this->expect("P1.$i.e side effects (state changed?)", $allowed, $after !== $this->snap());
            $r = $this->rest('GET', '/uop/v1/events');
            $this->note("P1.$i.f", 'GET /events status=' . $r[0] . ' items=' . (is_array($r[2]['items'] ?? null) ? count($r[2]['items']) : '-'));
            $r = $this->rest('GET', "/uop/v1/events/$event");
            $this->note("P1.$i.g", 'GET /events/{id} status=' . $r[0] . (200 === $r[0] ? ' keys=' . implode(',', array_keys($r[2])) . ' occurrence keys=' . implode(',', array_keys($r[2]['occurrences'][0] ?? [])) : ''));
            $r = $this->rest('GET', '/uop/v1/people/' . $person->to_string() . '/profile');
            $this->note("P1.$i.h", 'GET profile status=' . $r[0] . (200 === $r[0] ? ' data=' . json_encode($r[2]) : ''));
        }
        $this->note('P1.audit', $this->db->rows('SELECT action, result, COUNT(*) AS c FROM %i GROUP BY action, result ORDER BY action', [$this->prefix . 'audit_log']));
        $this->finish();
    }

    // ---------------------------------------------------------------- P2
    public function test_p2_access_revoked_between_permission_callback_and_service(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $mgr = $this->mkuser('evmgr', ['uop_event_manager']);
        $viewer = $this->mkuser('viewer', ['uop_viewer']);
        $s['assign']->grant($this->scope, $viewer, 'viewer', 'organization', 0, 'personal', self::NOW);
        $F = $s['form']->create(new Actor($admin), $this->scope, 'p2_form', 'P2', 'event', self::DRAFT, self::NOW, CorrelationId::generate());
        $path = '/uop/v1/forms/' . $F->to_string();
        $revoker = function ($result) use ($s, $mgr) { $s['assign']->revoke_for_actor($this->scope, $mgr, self::NOW); return $result; };
        $changed = self::DRAFT; $changed['fields'][0]['label'] = 'TOCTOU';
        foreach ([
            'PUT draft' => ['PUT', $path . '/draft', ['revision' => 1, 'draft' => $changed]],
            'POST publish' => ['POST', $path . '/publish', ['revision' => 1]],
            'POST /forms' => ['POST', '/uop/v1/forms', ['key' => 'p2_new', 'title' => 'P2 new', 'context' => 'event', 'draft' => self::DRAFT]],
        ] as $label => [$method, $route, $body]) {
            $s['assign']->grant($this->scope, $mgr, 'event_manager', 'organization', 0, 'personal', self::NOW);
            wp_set_current_user($mgr);
            $this->expect("P2 pre-check GET allowed before $label", 200, $this->rest('GET', $path)[0]);
            $before = $this->snap();
            add_filter('rest_dispatch_request', $revoker, 10, 1);
            $r = $this->rest($method, $route, $body);
            remove_filter('rest_dispatch_request', $revoker, 10);
            $this->note("P2 $label", 'revoked after permission_callback -> status=' . $r[0] . ' code=' . $r[1] . ' message=' . json_encode($r[2]['message'] ?? null));
            $this->expect("P2 $label rejected (not 2xx)", true, is_int($r[0]) && $r[0] >= 400);
            $this->expect("P2 $label no side effects", $before, $this->snap());
        }
        // Direct service calls by an actor who never had form.manage.
        $before = $this->snap();
        $actor = new Actor($viewer);
        $this->note('P2 svc create', $this->call(fn () => $s['form']->create($actor, $this->scope, 'p2_v', 'V', 'event', self::DRAFT, self::NOW, CorrelationId::generate())));
        $this->note('P2 svc save', $this->call(fn () => $s['form']->save_draft($actor, $this->scope, $F, 1, $changed, self::NOW, CorrelationId::generate())));
        $this->note('P2 svc publish', $this->call(fn () => $s['form']->publish($actor, $this->scope, $F, 1, self::NOW, CorrelationId::generate())));
        $this->note('P2 svc save invalid schema (validation before auth?)', $this->call(fn () => $s['form']->save_draft($actor, $this->scope, $F, 1, ['schema_version' => 1, 'fields' => [['key' => 'x', 'type' => 'hidden', 'label' => 'x', 'required' => false]]], self::NOW, CorrelationId::generate())));
        $this->expect('P2 svc no side effects', $before, $this->snap());
        $this->note('P2 audit non-success rows', $this->db->rows("SELECT action, result FROM %i WHERE result <> 'success'", [$this->prefix . 'audit_log']));
        $this->finish();
    }

    // ---------------------------------------------------------------- P3
    public function test_p3_form_version_immutability_and_direct_repository_calls(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $a = new Actor($admin);
        $versions = fn (int $form_id) => $this->db->rows('SELECT id, public_id, version, schema_json, checksum, created_by_user_id, published_at FROM %i WHERE form_id = %d ORDER BY version ASC', [$this->prefix . 'form_versions', $form_id]);
        $F = $s['form']->create($a, $this->scope, 'p3_form', 'P3', 'event', self::DRAFT, self::NOW, CorrelationId::generate());
        $root = $s['forms']->find($this->scope, $F);
        $fid = (int) $root['id'];
        $v1 = $s['form']->publish($a, $this->scope, $F, 1, self::NOW, CorrelationId::generate());
        $row1 = $versions($fid)[0];
        $draft2 = self::DRAFT; $draft2['fields'][0]['label'] = 'Second';
        $s['form']->save_draft($a, $this->scope, $F, 1, $draft2, '2030-01-02 00:00:00', CorrelationId::generate());
        $this->expect('P3.01 v1 unchanged after draft save', $row1, $versions($fid)[0]);
        $v2 = $s['form']->publish($a, $this->scope, $F, 2, '2030-01-03 00:00:00', CorrelationId::generate());
        $all = $versions($fid);
        $this->expect('P3.02 two versions after second publish', 2, count($all));
        $this->expect('P3.03 v1 row byte-identical after v2 publish', $row1, $all[0]);
        $this->expect('P3.04 checksum = sha256(schema_json)', hash('sha256', $all[1]['schema_json'], true), $all[1]['checksum']);
        $this->note('P3.05 republish same revision', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 2, '2030-01-04 00:00:00', CorrelationId::generate())));
        $all = $versions($fid);
        $this->note('P3.05b', 'versions now=' . count($all) . ' v2.checksum==v3.checksum: ' . json_encode(($all[1]['checksum'] ?? 1) === ($all[2]['checksum'] ?? 2)));
        $this->note('P3.06 stale publish (rev 1)', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 1, self::NOW, CorrelationId::generate())));
        $this->note('P3.07 FormRepository public methods', array_map(fn ($m) => $m->getName(), (new \ReflectionClass(FormRepository::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
        $this->note('P3.08 DB triggers on form_versions', $this->db->rows('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = %s', [$this->prefix . 'form_versions']));
        // Direct repository call, no service: unvalidated content, no transaction, no lock.
        $before = count($versions($fid));
        $garbage = ['schema_version' => 99, 'fields' => [['key' => 'x', 'type' => 'hidden', 'html' => '<script>alert(1)</script>']]];
        $this->note('P3.09 direct append_published with schema the service would reject', $this->call(fn () => $s['forms']->append_published($this->scope, $s['forms']->find($this->scope, $F), PublicId::generate(), $garbage, $admin, self::NOW)));
        $this->note('P3.09b', 'versions before=' . $before . ' after=' . count($versions($fid)) . '; earlier rows still identical: ' . json_encode($row1 === $versions($fid)[0]));
        $this->note('P3.09c read model after garbage version', $this->call(fn () => $s['read']->form($a, $this->scope, $F)['published']));
        // Tamper detection on read (M3 read path).
        $this->db->execute('UPDATE %i SET schema_json = %s WHERE id = %d', [$this->prefix . 'form_versions', '{"tampered":true}', (int) $row1['id']]);
        $this->note('P3.10 direct SQL UPDATE of a published row is possible (application-level immutability only); stored checksum still matches: ', json_encode(hash('sha256', $versions($fid)[0]['schema_json'], true) === $versions($fid)[0]['checksum']));
        // Consent pinning.
        $mkconsent = function (OrgScope $scope, string $key, string $status, bool $withVersion): array {
            $def = PublicId::generate(); $ver = PublicId::generate();
            $this->db->execute('INSERT INTO %i (public_id, organization_id, consent_key, title, status, created_at, updated_at) VALUES (%s,%d,%s,%s,%s,%s,%s)', [$this->prefix . 'consent_definitions', $def->to_binary(), $scope->id, $key, 'Synthetic consent', $status, self::NOW, self::NOW]);
            $did = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %s', [$this->prefix . 'consent_definitions', $def->to_binary()])[0]['id'];
            if ($withVersion) {
                $this->db->execute('INSERT INTO %i (public_id, definition_id, version, content, document_hash, published_by_user_id, published_at) VALUES (%s,%d,%d,%s,%s,%d,%s)', [$this->prefix . 'consent_versions', $ver->to_binary(), $did, 1, 'Synthetic text', hash('sha256', 'Synthetic text', true), 1, self::NOW]);
                $vid = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %s', [$this->prefix . 'consent_versions', $ver->to_binary()])[0]['id'];
                $this->db->execute('UPDATE %i SET current_version_id = %d WHERE id = %d', [$this->prefix . 'consent_definitions', $vid, $did]);
            }
            return [$def->to_string(), $ver->to_string()];
        };
        $orgB = $this->seed_org('e4m3-org-b');
        $cases = [
            'active+version (own org)' => $mkconsent($this->scope, 'c_ok', 'active', true),
            'inactive status' => $mkconsent($this->scope, 'c_inactive', 'archived', true),
            'no published version' => $mkconsent($this->scope, 'c_nover', 'active', false),
            'foreign organization' => $mkconsent($orgB, 'c_foreign', 'active', true),
        ];
        $n = 0;
        foreach ($cases as $label => [$def, $ver]) {
            ++$n;
            $draft = ['schema_version' => 1, 'fields' => [['key' => 'photo', 'type' => 'consent', 'label' => 'Photo', 'required' => true, 'consent_definition_public_id' => $def]]];
            $form = $s['form']->create($a, $this->scope, 'p3_consent_' . $n, 'Consent ' . $n, 'event', $draft, self::NOW, CorrelationId::generate());
            $out = $this->call(fn () => $s['form']->publish($a, $this->scope, $form, 1, self::NOW, CorrelationId::generate()));
            $r = $s['forms']->find($this->scope, $form);
            $vs = $versions((int) $r['id']);
            $pinned = $vs ? (json_decode($vs[0]['schema_json'], true)['fields'][0]['consent_version_public_id'] ?? null) : null;
            $this->note("P3.11 consent [$label]", $out . ' pinned=' . json_encode($pinned) . ' expected_version=' . $ver . ' draft_has_pin=' . json_encode(str_contains((string) $r['draft_schema_json'], 'consent_version_public_id')));
            $this->expect("P3.11 consent [$label] pinned only for own active version", 'active+version (own org)' === $label ? $ver : null, $pinned);
        }
        // Archived form.
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE id = %d', [$this->prefix . 'forms', self::NOW, $fid]);
        $this->note('P3.12 publish archived', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 2, self::NOW, CorrelationId::generate())));
        $this->note('P3.13 save_draft archived', $this->call(fn () => $s['form']->save_draft($a, $this->scope, $F, 2, self::DRAFT, self::NOW, CorrelationId::generate())));
        $this->finish();
    }

    // ---------------------------------------------------------------- P4
    public function test_p4_cross_organization_isolation_of_all_new_repositories(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $A = $this->scope; $B = $this->seed_org('e4m3-org-b');
        $fx = [];
        foreach (['A' => $A, 'B' => $B] as $k => $scope) {
            $p = PublicId::generate(); $s['people']->create($scope, $p, 'Person ' . $k, null, self::NOW);
            $f = PublicId::generate(); $s['fields']->create($scope, $f, ['key' => 'note', 'type' => 'text', 'label' => 'Note ' . $k], self::NOW);
            $post = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'Event ' . $k, 'post_status' => 'draft', 'post_author' => $admin]);
            $e = PublicId::generate(); $s['events']->create($scope, $e, $post, 'Europe/Berlin', self::NOW);
            $o = PublicId::generate(); $s['occ']->create($scope, $o, $post, new OccurrenceWindow('2030-06-01T10:00:00+02:00', '2030-06-01T12:00:00+02:00', 'Europe/Berlin'), self::NOW);
            $form = PublicId::generate(); $s['forms']->create($scope, $form, $admin, 'form', 'Form ' . $k, 'event', self::DRAFT, self::NOW);
            $fx[$k] = ['scope' => $scope, 'person' => $p, 'pid' => (int) $s['people']->find($scope, $p)['id'], 'field' => $f, 'fid' => (int) $s['fields']->find($scope, $f)['id'], 'post' => $post, 'event' => $e, 'occ' => $o, 'form' => $form, 'formrow' => $s['forms']->lock($scope, $form)];
            $s['values']->replace($scope, $fx[$k]['pid'], $fx[$k]['fid'], [['slot' => 'value_string', 'value' => 'secret ' . $k, 'ordinal' => 0]], self::NOW);
        }
        $b = $fx['B']; $a = $fx['A'];
        // Reads with scope A against B's identifiers must be empty.
        $this->expect('P4.01 fields.find(A, fieldB)', null, $s['fields']->find($A, $b['field']));
        $this->expect('P4.02 fields.by_internal_id(A, fieldB.id)', null, $s['fields']->by_internal_id($A, $b['fid']));
        $this->expect('P4.03 fields.page(A) keys', ['note'], array_column($s['fields']->page($A, new PageRequest(100)), 'field_key'));
        $this->expect('P4.03b fields.page(A) org ids', [(string) $A->id], array_values(array_unique(array_map('strval', array_column($s['fields']->page($A, new PageRequest(100)), 'organization_id')))));
        $this->expect('P4.04 fields.may_change_type(A, fieldB)', false, $s['fields']->may_change_type($A, $b['field'], 'number'));
        $this->expect('P4.05 values.for_person_page(A, personB)', [], $s['values']->for_person_page($A, $b['pid']));
        $this->expect('P4.06 values.for_person(A, personB)', [], $s['values']->for_person($A, $b['pid']));
        $one = [['slot' => 'value_string', 'value' => 'cross-tenant write', 'ordinal' => 0]];
        $this->note('P4.07 values.replace(A, personB, fieldB)', $this->call(fn () => $s['values']->replace($A, $b['pid'], $b['fid'], $one, self::NOW)));
        $this->note('P4.08 values.replace(A, personA, fieldB)', $this->call(fn () => $s['values']->replace($A, $a['pid'], $b['fid'], $one, self::NOW)));
        $this->note('P4.09 values.replace(B, personB, fieldA)', $this->call(fn () => $s['values']->replace($B, $b['pid'], $a['fid'], $one, self::NOW)));
        $this->expect('P4.10 values of B untouched', ['secret B'], array_column($this->db->rows('SELECT value_string FROM %i WHERE person_id = %d', [$this->prefix . 'profile_values', $b['pid']]), 'value_string'));
        $this->expect('P4.11 events.find(A, postB)', null, $s['events']->find($A, $b['post']));
        $this->expect('P4.12 events.by_public(A, eventB)', null, $s['events']->by_public($A, $b['event']));
        $this->expect('P4.13 events.for_organization(A) posts', [(string) $a['post']], array_map('strval', array_column($s['events']->for_organization($A), 'event_post_id')));
        $this->note('P4.14 events.create(A, postB) (post already owned by B)', $this->call(fn () => $s['events']->create($A, PublicId::generate(), $b['post'], 'Europe/Berlin', self::NOW)));
        $this->expect('P4.15 occ.find(A, occB)', null, $s['occ']->find($A, $b['occ']));
        $this->expect('P4.16 occ.for_event_page(A, postB)', [], $s['occ']->for_event_page($A, $b['post']));
        $this->expect('P4.17 occ.event_cursor(A, postB, occB)', null, $s['occ']->event_cursor($A, $b['post'], $b['occ']));
        $this->expect('P4.17b occ.event_cursor(A, postA, occB)', null, $s['occ']->event_cursor($A, $a['post'], $b['occ']));
        $this->note('P4.18 occ.create(A, postB)', $this->call(fn () => $s['occ']->create($A, PublicId::generate(), $b['post'], new OccurrenceWindow('2030-06-02T10:00:00+02:00', '2030-06-02T12:00:00+02:00', 'Europe/Berlin'), self::NOW)));
        $this->expect('P4.18b occurrences of postB', 1, count($this->db->rows('SELECT id FROM %i WHERE event_post_id = %d', [$this->prefix . 'event_occurrences', $b['post']])));
        $this->expect('P4.19 forms.find(A, formB)', null, $s['forms']->find($A, $b['form']));
        $this->expect('P4.20 forms.lock(A, formB)', null, $s['forms']->lock($A, $b['form']));
        $this->expect('P4.21 forms.save_draft(A, formB)', false, $s['forms']->save_draft($A, $b['form'], 1, self::DRAFT, self::NOW));
        $this->expect('P4.22 forms.current_published(A, formB.id)', null, $s['forms']->current_published($A, (int) $b['formrow']['id']));
        $this->expect('P4.23 forms.page(A) titles', ['Form A'], array_column($s['forms']->page($A, new PageRequest(100)), 'title'));
        // The one statement group without an organization predicate: append_published trusts $root.
        $vb = fn () => count($this->db->rows('SELECT id FROM %i WHERE form_id = %d', [$this->prefix . 'form_versions', (int) $b['formrow']['id']]));
        $before = $vb();
        $this->note('P4.24 forms.append_published(scope A, root of form B)', $this->call(fn () => $s['forms']->append_published($A, $b['formrow'], PublicId::generate(), self::DRAFT, $admin, self::NOW)));
        $ptr = $this->db->rows('SELECT status, current_version_id FROM %i WHERE id = %d', [$this->prefix . 'forms', (int) $b['formrow']['id']])[0];
        $this->note('P4.24b', 'version rows of form B before=' . $before . ' after=' . $vb() . ' ; form B pointer/status=' . json_encode($ptr));
        // Service and read model level.
        $act = new Actor($admin);
        $this->expect('P4.25 read.form(A, formB)', null, $s['read']->form($act, $A, $b['form']));
        $this->expect('P4.26 read.event(A, eventB)', null, $s['read']->event($act, $A, $b['event']));
        $this->expect('P4.27 read.profile(A, personB)', null, $s['read']->profile($act, $A, $b['person']));
        $this->note('P4.28 form.save_draft(A, formB)', $this->call(fn () => $s['form']->save_draft($act, $A, $b['form'], 1, self::DRAFT, self::NOW, CorrelationId::generate())));
        $this->note('P4.29 form.publish(A, formB)', $this->call(fn () => $s['form']->publish($act, $A, $b['form'], 1, self::NOW, CorrelationId::generate())));
        $this->note('P4.30 event.add_occurrence(A, postB)', $this->call(fn () => $s['event']->add_occurrence($act, $A, $b['post'], new OccurrenceWindow('2030-06-03T10:00:00+02:00', '2030-06-03T12:00:00+02:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate())));
        $this->note('P4.31 profile.replace_value(A, personB, fieldB)', $this->call(fn () => $s['profile']->replace_value($act, $A, $b['person'], $b['field'], 'x', self::NOW, CorrelationId::generate())));
        $this->note('P4.32 profile.replace_value(A, personA, fieldB)', $this->call(fn () => $s['profile']->replace_value($act, $A, $a['person'], $b['field'], 'x', self::NOW, CorrelationId::generate())));
        // REST as admin (site scope = org A) against B identifiers.
        wp_set_current_user($admin);
        $this->expect('P4.33 REST GET form B', 403, $this->rest('GET', '/uop/v1/forms/' . $b['form']->to_string())[0]);
        $this->expect('P4.34 REST PUT draft form B', 403, $this->rest('PUT', '/uop/v1/forms/' . $b['form']->to_string() . '/draft', ['revision' => 1, 'draft' => self::DRAFT])[0]);
        $this->expect('P4.35 REST publish form B', 403, $this->rest('POST', '/uop/v1/forms/' . $b['form']->to_string() . '/publish', ['revision' => 1])[0]);
        $this->expect('P4.36 REST GET event B', 403, $this->rest('GET', '/uop/v1/events/' . $b['event']->to_string())[0]);
        $this->expect('P4.37 REST GET profile B', 403, $this->rest('GET', '/uop/v1/people/' . $b['person']->to_string() . '/profile')[0]);
        $this->expect('P4.38 REST forms cursor = form B', 400, $this->rest('GET', '/uop/v1/forms', null, ['after' => $b['form']->to_string()])[0]);
        $this->expect('P4.39 REST events cursor = event B', 400, $this->rest('GET', '/uop/v1/events', null, ['after' => $b['event']->to_string()])[0]);
        $this->expect('P4.40 REST occurrence cursor = occ B', 400, $this->rest('GET', '/uop/v1/events/' . $a['event']->to_string(), null, ['after_occurrence' => $b['occ']->to_string()])[0]);
        $list = $this->rest('GET', '/uop/v1/forms');
        $this->expect('P4.41 REST form list titles', ['Form A'], array_column($list[2]['items'] ?? [], 'title'));
        $this->finish();
    }

    // ---------------------------------------------------------------- P5
    public function test_p5_rest_input_validation_and_robustness(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        wp_set_current_user($admin);
        $F = $s['form']->create(new Actor($admin), $this->scope, 'p5_form', 'P5', 'event', self::DRAFT, self::NOW, CorrelationId::generate())->to_string();
        $path = "/uop/v1/forms/$F";
        $field = fn (array $extra) => ['schema_version' => 1, 'fields' => [array_merge(['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false], $extra)]];
        $deep = ['source' => 'registration', 'field' => 'g', 'operator' => 'exists'];
        for ($i = 0; $i < 9; $i++) $deep = ['not' => $deep];
        $two = fn (array $cond) => ['schema_version' => 1, 'fields' => [['key' => 'f', 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => $cond], ['key' => 'g', 'type' => 'text', 'label' => 'G', 'required' => false]]];
        $before = $this->snap();
        $cases = [
            'broken JSON body' => [null, '{"revision":1,"draft":{"schema_version":1,"fields":['],
            'JSON scalar body' => [null, '"hello"'],
            'empty body' => [null, ''],
            'revision as string' => [['revision' => '1', 'draft' => self::DRAFT], null],
            'revision as float' => [null, '{"revision":1.5,"draft":' . json_encode(self::DRAFT) . '}'],
            'revision 0' => [['revision' => 0, 'draft' => self::DRAFT], null],
            'revision -1' => [['revision' => -1, 'draft' => self::DRAFT], null],
            'revision stale 999' => [['revision' => 999, 'draft' => self::DRAFT], null],
            'mass assignment status' => [['revision' => 1, 'draft' => self::DRAFT, 'status' => 'published'], null],
            'mass assignment organization_id' => [['revision' => 1, 'draft' => self::DRAFT, 'organization_id' => 999], null],
            'draft envelope extra key' => [['revision' => 1, 'draft' => self::DRAFT + ['current_version_id' => 1]], null],
            'type hidden' => [['revision' => 1, 'draft' => $field(['type' => 'hidden'])], null],
            'type html' => [['revision' => 1, 'draft' => $field(['type' => 'html'])], null],
            'type file' => [['revision' => 1, 'draft' => $field(['type' => 'file'])], null],
            'type image' => [['revision' => 1, 'draft' => $field(['type' => 'image'])], null],
            'type signature' => [['revision' => 1, 'draft' => $field(['type' => 'signature'])], null],
            'property html' => [['revision' => 1, 'draft' => $field(['html' => '<b>x</b>'])], null],
            'injected consent_version_public_id' => [['revision' => 1, 'draft' => $field(['type' => 'consent', 'consent_definition_public_id' => PublicId::generate()->to_string(), 'consent_version_public_id' => PublicId::generate()->to_string()])], null],
            'condition unknown operator' => [['revision' => 1, 'draft' => $two(['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'g', 'operator' => 'eval', 'value' => 'phpinfo()']]])], null],
            'condition depth 9' => [['revision' => 1, 'draft' => $two(['schema_version' => 1] + $deep)], null],
            'condition 26 children' => [['revision' => 1, 'draft' => $two(['schema_version' => 1, 'all' => array_fill(0, 26, ['source' => 'registration', 'field' => 'g', 'operator' => 'exists'])])], null],
            'condition as string' => [['revision' => 1, 'draft' => $field(['visible_when' => '{"schema_version":1}'])], null],
            'condition references missing field' => [['revision' => 1, 'draft' => $field(['visible_when' => ['schema_version' => 1, 'all' => [['source' => 'registration', 'field' => 'nope', 'operator' => 'exists']]]])], null],
        ];
        foreach ($cases as $label => [$json, $raw]) {
            $r = $this->rest('PUT', $path . '/draft', $json, [], $raw);
            $this->note("P5.put [$label]", 'status=' . $r[0] . ' code=' . $r[1]);
            $this->expect("P5.put [$label] rejected with 4xx", true, is_int($r[0]) && $r[0] >= 400 && $r[0] < 500);
        }
        $this->expect('P5.put no side effects from any rejected input', $before, $this->snap());
        // Positive control: a valid nested condition at the documented limits is accepted.
        $ok = $two(['schema_version' => 1, 'any' => [['not' => ['source' => 'registration', 'field' => 'g', 'operator' => 'eq', 'value' => 'x']], ['source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_lt_at', 'value' => 18, 'context' => 'event.start']]]);
        $r = $this->rest('PUT', $path . '/draft', ['revision' => 1, 'draft' => $ok]);
        $this->expect('P5.put valid nested condition accepted', 200, $r[0]);
        $this->note('P5.dto form keys', array_keys((array) $r[2]));
        // Creation inputs.
        foreach ([
            'duplicate key' => ['key' => 'p5_form', 'title' => 'Dup', 'context' => 'event', 'draft' => self::DRAFT],
            'bad key' => ['key' => 'Bad Key', 'title' => 'T', 'context' => 'event', 'draft' => self::DRAFT],
            'bad context' => ['key' => 'ctx', 'title' => 'T', 'context' => 'registration', 'draft' => self::DRAFT],
            'empty title' => ['key' => 'empt', 'title' => '   ', 'context' => 'event', 'draft' => self::DRAFT],
            'title 192 chars' => ['key' => 'long', 'title' => str_repeat('x', 192), 'context' => 'event', 'draft' => self::DRAFT],
            'draft as string' => ['key' => 'strd', 'title' => 'T', 'context' => 'event', 'draft' => 'x'],
        ] as $label => $body) {
            $r = $this->rest('POST', '/uop/v1/forms', $body);
            $this->note("P5.post [$label]", 'status=' . $r[0] . ' code=' . $r[1]);
            $this->expect("P5.post [$label] rejected with 4xx", true, is_int($r[0]) && $r[0] >= 400 && $r[0] < 500);
        }
        $r = $this->rest('POST', '/uop/v1/forms', ['key' => 'xss', 'title' => '<script>alert(1)</script>', 'context' => 'event', 'draft' => $field(['label' => '<img src=x onerror=alert(1)>'])]);
        $this->note('P5.post [markup in title/label]', 'status=' . $r[0] . ' stored title=' . json_encode($r[2]['title'] ?? null) . ' label=' . json_encode($r[2]['draft']['fields'][0]['label'] ?? null));
        // Publish inputs.
        $this->note('P5.pub [stale revision]', $this->rest('POST', $path . '/publish', ['revision' => 1]));
        $this->note('P5.pub [extra key]', array_slice($this->rest('POST', $path . '/publish', ['revision' => 2, 'version' => 7]), 0, 2));
        $r = $this->rest('POST', $path . '/publish', ['revision' => 2]);
        $this->expect('P5.pub valid', 200, $r[0]);
        $this->note('P5.pub dto published', $r[2]['published'] ?? null);
        // Unknown / malformed identifiers.
        $this->note('P5.id [random uuid]', array_slice($this->rest('GET', '/uop/v1/forms/' . PublicId::generate()->to_string()), 0, 2));
        $this->note('P5.id [uppercase uuid]', array_slice($this->rest('GET', '/uop/v1/forms/' . strtoupper($F)), 0, 2));
        $this->note('P5.id [36 dashes]', array_slice($this->rest('GET', '/uop/v1/forms/' . str_repeat('-', 36)), 0, 2));
        $this->note('P5.cursor [array]', array_slice($this->rest('GET', '/uop/v1/forms', null, ['after' => ['x']]), 0, 2));
        // Stored draft no longer parses / validates (e.g. after a rule change or manual DB edit).
        $bin = PublicId::from_string($F)->to_binary();
        $this->db->execute('UPDATE %i SET draft_schema_json = %s WHERE public_id = %s', [$this->prefix . 'forms', '{broken', $bin]);
        $this->note('P5.corrupt [GET form, broken stored JSON]', array_slice($this->rest('GET', $path), 0, 2));
        $this->note('P5.corrupt [PUT draft, broken stored JSON]', array_slice($this->rest('PUT', $path . '/draft', ['revision' => 2, 'draft' => self::DRAFT]), 0, 2));
        $this->note('P5.corrupt [GET list, broken stored JSON]', $this->rest('GET', '/uop/v1/forms')[0]);
        $this->db->execute('UPDATE %i SET draft_schema_json = %s WHERE public_id = %s', [$this->prefix . 'forms', '{"schema_version":1,"fields":[{"key":"f","type":"hidden","label":"L","required":false}]}', $bin]);
        $this->note('P5.corrupt [GET form, stored draft violates schema]', array_slice($this->rest('GET', $path), 0, 2));
        $this->finish();
    }

    // ---------------------------------------------------------------- P6
    public function test_p6_row_lock_serialises_publish_and_draft_save(): void {
        global $wpdb;
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $a = new Actor($admin);
        $F = $s['form']->create($a, $this->scope, 'p6_form', 'P6', 'event', self::DRAFT, self::NOW, CorrelationId::generate());
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $other->suppress_errors(true);
        $wpdb->query('SET SESSION innodb_lock_wait_timeout = 2');
        try {
            $other->query('START TRANSACTION');
            $other->get_results($other->prepare('SELECT id FROM %i WHERE public_id = %s FOR UPDATE', $this->prefix . 'forms', $F->to_binary()));
            $before = $this->snap();
            $t = microtime(true);
            $this->note('P6.01 publish while another session holds the row lock', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 1, self::NOW, CorrelationId::generate())) . sprintf(' (%.1fs)', microtime(true) - $t));
            $t = microtime(true);
            $changed = self::DRAFT; $changed['fields'][0]['label'] = 'Concurrent';
            $this->note('P6.02 save_draft while another session holds the row lock', $this->call(fn () => $s['form']->save_draft($a, $this->scope, $F, 1, $changed, self::NOW, CorrelationId::generate())) . sprintf(' (%.1fs)', microtime(true) - $t));
            $this->expect('P6.03 nothing written while locked', $before, $this->snap());
            // The other session now changes the draft and commits: the waiting editor's revision is stale.
            $other->query($other->prepare('UPDATE %i SET draft_revision = draft_revision + 1 WHERE public_id = %s', $this->prefix . 'forms', $F->to_binary()));
            $other->query('COMMIT');
            $this->note('P6.04 publish with now-stale revision 1', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 1, self::NOW, CorrelationId::generate())));
            $this->note('P6.05 save_draft with now-stale revision 1', $this->call(fn () => $s['form']->save_draft($a, $this->scope, $F, 1, $changed, self::NOW, CorrelationId::generate())));
            $this->expect('P6.06 no version from stale attempts', 0, $this->cnt('form_versions'));
            $this->note('P6.07 publish with current revision 2', $this->call(fn () => $s['form']->publish($a, $this->scope, $F, 2, self::NOW, CorrelationId::generate())));
            $this->expect('P6.08 exactly one version', 1, $this->cnt('form_versions'));
        } finally {
            $other->query('ROLLBACK');
            $other->close();
            $wpdb->query('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->finish();
    }

    // ---------------------------------------------------------------- P7
    public function test_p7_event_configuration_roles_cpt_and_occurrences(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $orgmgr = $this->mkuser('orgmgr', ['uop_org_manager']);
        $s['assign']->grant($this->scope, $orgmgr, 'org_manager', 'organization', 0, 'personal', self::NOW);
        $post = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'Synthetic public event', 'post_status' => 'publish', 'post_author' => $admin]);
        $own = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'Manager authored', 'post_status' => 'draft', 'post_author' => $orgmgr]);
        $m = new Actor($orgmgr); $a = new Actor($admin);
        $this->note('P7.01 org manager (UOP role only) caps', ['uop_manage_events' => user_can($orgmgr, 'uop_manage_events'), 'edit_posts' => user_can($orgmgr, 'edit_posts'), 'edit_post(admin event)' => user_can($orgmgr, 'edit_post', $post), 'edit_post(own event)' => user_can($orgmgr, 'edit_post', $own), 'policy event.manage' => $s['policy']->can($m, 'event.manage', new \UOP\Application\Policy\PolicyObject($this->scope->id, 'event', $post, null, $post))->allowed]);
        $this->note('P7.02 org manager configures event (admin-authored post)', $this->call(fn () => $s['event']->configure($m, $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $this->note('P7.03 org manager configures own-authored event post', $this->call(fn () => $s['event']->configure($m, $this->scope, $own, 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $this->note('P7.04 admin: invalid zone', $this->call(fn () => $s['event']->configure($a, $this->scope, $post, 'Mars/Phobos', self::NOW, CorrelationId::generate())));
        $this->note('P7.05 admin: legacy alias zone Europe/Kiev', $this->call(fn () => $s['event']->configure($a, $this->scope, $own, 'Europe/Kiev', self::NOW, CorrelationId::generate())));
        $this->note('P7.06 admin: non-event post', $this->call(fn () => $s['event']->configure($a, $this->scope, wp_insert_post(['post_type' => 'post', 'post_title' => 'Plain', 'post_status' => 'draft']), 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $uuid = $s['event']->configure($a, $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate());
        $this->note('P7.07 admin: configure twice', $this->call(fn () => $s['event']->configure($a, $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $row = $this->db->rows('SELECT status, visibility, timezone, registration_open_at, registration_close_at, default_form_id, review_mode FROM %i WHERE event_post_id = %d', [$this->prefix . 'event_settings', $post])[0];
        $this->note('P7.08 stored event settings after configure', $row);
        $this->note('P7.09 public methods EventService', array_map(fn ($x) => $x->getName(), (new \ReflectionClass(EventService::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
        $this->note('P7.10 public methods EventRepository', array_map(fn ($x) => $x->getName(), (new \ReflectionClass(EventRepository::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
        $this->note('P7.11 event post meta written by plugin', array_keys(get_post_meta($post)));
        $this->note('P7.12 occurrence zone mismatch', $this->call(fn () => $s['event']->add_occurrence($a, $this->scope, $post, new OccurrenceWindow('2030-06-01T10:00:00+01:00', '2030-06-01T12:00:00+01:00', 'Europe/London'), self::NOW, CorrelationId::generate())));
        $this->note('P7.13 occurrence across spring gap start', $this->call(fn () => new OccurrenceWindow('2030-03-31T02:30:00+01:00', '2030-03-31T04:00:00+02:00', 'Europe/Berlin')));
        $occ = $s['event']->add_occurrence($a, $this->scope, $post, new OccurrenceWindow('2030-10-27T02:30:00+02:00', '2030-10-27T02:30:00+01:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate());
        $this->note('P7.14 autumn fold occurrence stored', $this->db->rows('SELECT start_at, end_at, timezone, status FROM %i WHERE public_id = %s', [$this->prefix . 'event_occurrences', $occ->to_binary()])[0]);
        $this->note('P7.15 duplicate identical occurrence allowed?', $this->call(fn () => $s['event']->add_occurrence($a, $this->scope, $post, new OccurrenceWindow('2030-10-27T02:30:00+02:00', '2030-10-27T02:30:00+01:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate())));
        wp_set_current_user($orgmgr);
        $r = $this->rest('GET', '/uop/v1/events');
        $this->note('P7.16 REST GET /events as UOP org manager', 'status=' . $r[0] . ' items=' . count($r[2]['items'] ?? []));
        $this->note('P7.17 REST GET /events/{id} as UOP org manager', $this->rest('GET', '/uop/v1/events/' . $uuid->to_string())[0]);
        wp_set_current_user(0);
        $r = $this->rest('GET', '/wp/v2/uop_event');
        $this->note('P7.18 anonymous core REST /wp/v2/uop_event (settings.visibility=' . $row['visibility'] . ')', 'status=' . $r[0] . ' titles=' . json_encode(array_map(fn ($p) => $p['title']['rendered'] ?? null, is_array($r[2]) && 200 === $r[0] ? $r[2] : [])));
        $this->note('P7.19 anonymous UOP REST /events/{id}', $this->rest('GET', '/uop/v1/events/' . $uuid->to_string())[0]);
        $this->finish();
    }

    // ---------------------------------------------------------------- P8
    public function test_p8_typed_profile_values_one_slot_and_null_semantics(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $a = new Actor($admin);
        $person = PublicId::generate();
        $s['people']->create($this->scope, $person, 'Typed', null, self::NOW);
        $pid = (int) $s['people']->find($this->scope, $person)['id'];
        $good = ['text' => 'hello', 'textarea' => "line1\nline2", 'email' => 'person@example.invalid', 'phone' => '+49 30 123456', 'number' => '12.5', 'date' => '2012-02-29', 'select' => 'a', 'radio' => 'b', 'checkbox' => false, 'multiselect' => ['b', 'a']];
        $bad = ['text' => 5, 'textarea' => ['x'], 'email' => 'nope', 'phone' => 'call me', 'number' => 'abc', 'date' => '2011-02-29', 'select' => 'zzz', 'radio' => '', 'checkbox' => 'yes', 'multiselect' => ['a', 'zzz']];
        $slots = 'value_string, value_text, value_integer, value_decimal, value_date, value_datetime, value_boolean, value_reference';
        foreach ($good as $type => $value) {
            $def = ['key' => 'f_' . $type, 'type' => $type, 'label' => ucfirst($type)];
            if (in_array($type, ['select', 'radio', 'multiselect'], true)) $def['options'] = ['a', 'b'];
            $field = $s['profile']->define($a, $this->scope, $def, self::NOW, CorrelationId::generate());
            $fid = (int) $s['fields']->find($this->scope, $field)['id'];
            $s['profile']->replace_value($a, $this->scope, $person, $field, $value, self::NOW, CorrelationId::generate());
            $rows = $this->db->rows("SELECT ordinal, $slots FROM %i WHERE person_id = %d AND field_id = %d ORDER BY ordinal ASC", [$this->prefix . 'profile_values', $pid, $fid]);
            $filled = array_map(fn ($r) => array_keys(array_filter(array_diff_key($r, ['ordinal' => 1]), fn ($v) => null !== $v)), $rows);
            $this->note("P8.$type stored", ['rows' => count($rows), 'non-null slots per row' => $filled, 'values' => array_map(fn ($r) => array_values(array_filter(array_diff_key($r, ['ordinal' => 1]), fn ($v) => null !== $v)), $rows)]);
            $this->expect("P8.$type exactly one slot per row", true, $rows && !array_filter($filled, fn ($f) => 1 !== count($f)));
            $before = $rows;
            $this->note("P8.$type invalid value", $this->call(fn () => $s['profile']->replace_value($a, $this->scope, $person, $field, $bad[$type], self::NOW, CorrelationId::generate())));
            $this->expect("P8.$type previous value retained after rejected write", $before, $this->db->rows("SELECT ordinal, $slots FROM %i WHERE person_id = %d AND field_id = %d ORDER BY ordinal ASC", [$this->prefix . 'profile_values', $pid, $fid]));
            if ('multiselect' === $type) $this->expect('P8.multiselect ordinals', ['0', '1'], array_map('strval', array_column($rows, 'ordinal')));
            if ('checkbox' === $type) $this->expect('P8.checkbox false stored as 0, not NULL', '0', (string) $rows[0]['value_boolean']);
            $this->expect("P8.$type may_change_type after first value", false, $s['fields']->may_change_type($this->scope, $field, 'text' === $type ? 'number' : 'text'));
            $s['profile']->replace_value($a, $this->scope, $person, $field, null, self::NOW, CorrelationId::generate());
            $this->expect("P8.$type null clears all rows", 0, count($this->db->rows('SELECT id FROM %i WHERE person_id = %d AND field_id = %d', [$this->prefix . 'profile_values', $pid, $fid])));
        }
        $empty = $s['profile']->define($a, $this->scope, ['key' => 'empty_text', 'type' => 'text', 'label' => 'Empty'], self::NOW, CorrelationId::generate());
        $s['profile']->replace_value($a, $this->scope, $person, $empty, '', self::NOW, CorrelationId::generate());
        $this->note('P8.empty string vs null in read model', $s['read']->profile($a, $this->scope, $person)['fields']);
        $this->note('P8.define consent-typed profile field', $this->call(fn () => $s['profile']->define($a, $this->scope, ['key' => 'consent_pf', 'type' => 'consent', 'label' => 'C'], self::NOW, CorrelationId::generate())));
        $this->note('P8.define duplicate key', $this->call(fn () => $s['profile']->define($a, $this->scope, ['key' => 'f_text', 'type' => 'text', 'label' => 'Dup'], self::NOW, CorrelationId::generate())));
        $this->note('P8.define with protected attribute status', $this->call(fn () => $s['profile']->define($a, $this->scope, ['key' => 'prot', 'type' => 'text', 'label' => 'P', 'status' => 'archived'], self::NOW, CorrelationId::generate())));
        $this->note('P8.define with organization_id', $this->call(fn () => $s['profile']->define($a, $this->scope, ['key' => 'prot2', 'type' => 'text', 'label' => 'P', 'organization_id' => 99], self::NOW, CorrelationId::generate())));
        $this->note('P8.public methods ProfileService', array_map(fn ($x) => $x->getName(), (new \ReflectionClass(ProfileService::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
        $this->note('P8.public methods ProfileFieldRepository', array_map(fn ($x) => $x->getName(), (new \ReflectionClass(ProfileFieldRepository::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
        $this->finish();
    }
    // ---------------------------------------------------------------- P9
    public function test_p9_event_scoped_manager_with_wordpress_editor_role(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $scoped = $this->mkuser('edscoped', ['editor', 'uop_event_manager']);
        $post = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'Scoped event', 'post_status' => 'draft', 'post_author' => $admin]);
        $other = wp_insert_post(['post_type' => 'uop_event', 'post_title' => 'Other event', 'post_status' => 'draft', 'post_author' => $admin]);
        $s['assign']->grant($this->scope, $scoped, 'event_manager', 'event', $post, 'personal', self::NOW);
        $m = new Actor($scoped);
        $this->note('P9.01 event-scoped manager configures own-scope event', $this->call(fn () => $s['event']->configure($m, $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $this->note('P9.02 event-scoped manager configures other event', $this->call(fn () => $s['event']->configure($m, $this->scope, $other, 'Europe/Berlin', self::NOW, CorrelationId::generate())));
        $uuid = $s['events']->find($this->scope, $post);
        $uuid = $uuid ? PublicId::from_binary($uuid['public_id'])->to_string() : null;
        $otherUuid = $s['event']->configure(new Actor($admin), $this->scope, $other, 'Europe/Berlin', self::NOW, CorrelationId::generate())->to_string();
        wp_set_current_user($scoped);
        $r = $this->rest('GET', '/uop/v1/events');
        $this->note('P9.03 REST GET /events (collection) as event-scoped manager', 'status=' . $r[0]);
        $this->note('P9.04 REST GET /events/{own scope}', null === $uuid ? 'not configured' : $this->rest('GET', '/uop/v1/events/' . $uuid)[0]);
        $this->note('P9.05 REST GET /events/{other event}', $this->rest('GET', '/uop/v1/events/' . $otherUuid)[0]);
        $this->note('P9.06 REST GET /forms as event-scoped manager', $this->rest('GET', '/uop/v1/forms')[0]);
        $this->finish();
        self::assertTrue(true);
    }

    // ---------------------------------------------------------------- P10
    public function test_p10_admin_screen_assets_and_translations(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        $viewer = $this->mkuser('viewer', ['uop_viewer']);
        $capOnly = $this->mkuser('evmgrn', ['uop_event_manager']);
        $screen = new \UOP\Admin\M3FormBuilderScreen($s['policy']);
        foreach (['admin' => $admin, 'viewer' => $viewer, 'cap without assignment' => $capOnly] as $label => $uid) {
            wp_set_current_user($uid);
            wp_dequeue_script('uop-m3-form-builder'); wp_deregister_script('uop-m3-form-builder');
            $screen->assets('toplevel_page_uop-forms');
            $this->note("P10.01 assets enqueued for [$label]", wp_script_is('uop-m3-form-builder', 'enqueued'));
            $handler = static fn () => static function ($message) { throw new \RuntimeException('wp_die: ' . (is_string($message) ? $message : 'error')); };
            add_filter('wp_die_handler', $handler);
            ob_start();
            $out = $this->call(function () use ($screen) { $screen->render(); return 'rendered'; });
            $html = ob_get_clean();
            remove_filter('wp_die_handler', $handler);
            $this->note("P10.02 render for [$label]", $out . ' html=' . json_encode($html));
        }
        wp_set_current_user($admin);
        wp_dequeue_script('uop-m3-form-builder'); wp_deregister_script('uop-m3-form-builder');
        $screen->assets('index.php');
        $this->note('P10.03 assets on unrelated admin page', wp_script_is('uop-m3-form-builder', 'enqueued'));
        $screen->assets('toplevel_page_uop-forms');
        $reg = wp_scripts()->registered['uop-m3-form-builder'] ?? null;
        $this->note('P10.04 script registration', $reg ? ['src' => preg_replace('#^https?://[^/]+#', '', (string) $reg->src), 'deps' => $reg->deps, 'ver' => $reg->ver, 'textdomain' => $reg->textdomain ?? null, 'translations_path' => $reg->translations_path ?? null, 'inline_before' => preg_replace('/"nonce":"[0-9a-f]+"/', '"nonce":"<redacted>"', implode('', (array) ($reg->extra['before'] ?? [])))] : null);
        $this->note('P10.05 plugin languages directory exists', is_dir(dirname(__DIR__, 2) . '/languages'));
        self::assertTrue(true);
    }

    // ---------------------------------------------------------------- P11
    public function test_p11_no_total_size_bound_for_a_draft(): void {
        $s = $this->services();
        $admin = $this->mkuser('admin', ['administrator']);
        wp_set_current_user($admin);
        $F = $s['form']->create(new Actor($admin), $this->scope, 'p11_form', 'P11', 'event', self::DRAFT, self::NOW, CorrelationId::generate())->to_string();
        $pred = ['source' => 'profile', 'field' => 'a', 'operator' => 'eq', 'value' => str_repeat('x', 990)];
        $ast = ['schema_version' => 1, 'all' => array_fill(0, 4, ['any' => array_fill(0, 23, $pred)])];
        $heavy = ['schema_version' => 1, 'fields' => array_map(fn ($i) => ['key' => 'f' . $i, 'type' => 'text', 'label' => 'L', 'required' => false, 'visible_when' => $ast], range(1, 100))];
        $bytes = strlen(wp_json_encode($heavy));
        $t = microtime(true);
        $r = $this->rest('PUT', "/uop/v1/forms/$F/draft", ['revision' => 1, 'draft' => $heavy]);
        $this->note('P11.01 PUT draft with maximal per-node limits', 'request JSON bytes=' . $bytes . ' status=' . $r[0] . ' code=' . $r[1] . sprintf(' time=%.2fs', microtime(true) - $t));
        $stored = $this->db->rows('SELECT LENGTH(draft_schema_json) AS n, draft_revision FROM %i WHERE public_id = %s', [$this->prefix . 'forms', PublicId::from_string($F)->to_binary()])[0];
        $this->note('P11.02 stored draft bytes / revision', $stored);
        $t = microtime(true);
        $r = $this->rest('POST', "/uop/v1/forms/$F/publish", ['revision' => (int) $stored['draft_revision']]);
        $this->note('P11.03 publish of that draft', 'status=' . $r[0] . ' code=' . $r[1] . sprintf(' time=%.2fs', microtime(true) - $t) . ' version bytes=' . json_encode($this->db->rows('SELECT LENGTH(schema_json) AS n FROM %i', [$this->prefix . 'form_versions'])));
        self::assertTrue(true);
    }
}
