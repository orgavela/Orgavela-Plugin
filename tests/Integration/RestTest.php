<?php
namespace UOP\Tests\Integration;

use LogicException;
use ReflectionFunction;
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AssignmentService, PersonService};
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Application\Profile\ProfileService;
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId};
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{DatabaseException, Installer, MigrationState, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\Rest\{Endpoint, ErrorContract, RestApi, RestError};
use UOP\Infrastructure\WordPress\EventPostType;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Roadmap package 0.3-C on the booted plugin: the REST interface with WordPress roles, a second organization
 * and a real database (ADR 318; evaluation findings M6-01, F6-05, F6-06, F6-12, F3-08). Synthetic data only.
 *
 * A request is served the way WordPress serves it: dispatched by the server, then handed to the filters for
 * the finished answer.
 */
final class RestTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private const DRAFT = ['schema_version' => 1, 'fields' => [['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false]]];
    private const SENTENCES = [
        'uop_invalid_request' => 'The request does not have the form this address accepts.',
        'uop_unauthenticated' => 'This address requires signing in.',
        'uop_forbidden' => 'This account is not allowed to do this.',
        'uop_not_found' => 'There is nothing at this address.',
        'uop_conflict' => 'The request does not fit the current state. Nothing was changed.',
        'uop_unprocessable' => 'The content of the request is not possible. Nothing was changed.',
        'uop_rate_limited' => 'Too many requests. Try again later.',
        'uop_internal' => 'The request failed.',
        'uop_unavailable' => 'This is not available at the moment. Try again later.',
    ];
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private EventService $events;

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
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_type = %s OR (post_type = 'revision' AND post_title LIKE %s)", EventPostType::TYPE, 'Synthetic%'));
        wp_cache_flush();
        // WordPress does these two steps when it loads the plugin; the tests start it without WordPress. The German texts need them.
        wp_register_plugin_realpath(WP_PLUGIN_DIR . '/uop-core/uop-core.php');
        include_once WP_PLUGIN_DIR . '/uop-core/uop-core.php';
        // A REST request of a visitor: nothing but what such a request starts is there.
        Bootstrap::boot('visitor');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        // WordPress collects the routes once per request; every test is a request of its own.
        $GLOBALS['wp_rest_server'] = null;
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', self::NOW, self::NOW]);
        $this->other = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->admin = new Actor($this->account('administrator'));
        $this->events = $this->kernel->get(EventService::class);
    }

    protected function tearDown(): void {
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        remove_all_filters('pre_determine_locale');
        remove_all_filters('rest_dispatch_request');
        unload_textdomain('uop-core', true);
        Bootstrap::deactivate();
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_r_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'r_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, int $event = 0, ?OrgScope $scope = null): int {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, $event ? 'event' : 'organization', $event, 'personal', self::NOW, CorrelationId::generate());
        return $id;
    }

    private function post(string $status = 'draft', string $type = EventPostType::TYPE): int {
        $id = wp_insert_post(['post_type' => $type, 'post_title' => 'Synthetic ' . bin2hex(random_bytes(3)), 'post_status' => $status, 'post_content' => 'Synthetic text.'], true);
        self::assertIsInt($id);
        return $id;
    }

    /** An event of the organization, set up by the administrator. */
    private function event(?OrgScope $scope = null): int {
        $post = $this->post();
        $this->events->configure($this->admin, $scope ?? $this->scope, $post, 'Europe/Berlin', self::NOW, CorrelationId::generate());
        return $post;
    }

    /** The public id of an event, by which the interface addresses it. */
    private function id(int $post): string {
        return PublicId::from_binary((string) $this->db->rows('SELECT public_id FROM %i WHERE event_post_id = %d', [$this->prefix . 'event_settings', $post])[0]['public_id'])->to_string();
    }

    private function date(int $post, string $day = '2030-07-20', ?OrgScope $scope = null): string {
        return $this->events->add_occurrence($this->admin, $scope ?? $this->scope, $post, new OccurrenceWindow($day . 'T19:00:00+02:00', $day . 'T21:00:00+02:00', 'Europe/Berlin'), self::NOW, CorrelationId::generate())->to_string();
    }

    private function form(string $key, ?OrgScope $scope = null, string $context = 'event'): string {
        return $this->kernel->get(FormService::class)->create($this->admin, $scope ?? $this->scope, $key, 'Synthetic ' . $key, $context, self::DRAFT, self::NOW, CorrelationId::generate())->to_string();
    }

    /** A registration as a later package will store it. */
    private function registration(int $post, string $date): void {
        $person = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, 'Synthetic Participant', null, self::NOW, CorrelationId::generate());
        $person_id = (int) $this->kernel->get(PersonRepository::class)->find($this->scope, $person)['id'];
        $occurrence = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'event_occurrences', PublicId::from_string($date)->to_binary()])[0]['id'];
        $this->db->execute('INSERT INTO %i (public_id, submission_key, organization_id, person_id, event_post_id, occurrence_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b, %b, %d, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'registrations', PublicId::generate()->to_binary(), PublicId::generate()->to_binary(), $this->scope->id, $person_id, $post, $occurrence, 1, 'submitted', 'frontend', self::NOW, self::NOW, self::NOW]);
    }

    /** Everything an address could change. */
    private function state(): string {
        global $wpdb;
        $state = [];
        foreach (['event_settings' => 'event_post_id', 'event_occurrences' => 'id', 'forms' => 'id', 'form_versions' => 'id', 'actor_assignments' => 'id', 'audit_log' => 'id', 'domain_events' => 'id'] as $table => $order) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY %i ASC', [$this->prefix . $table, $order]);
        }
        $state['posts'] = $this->db->rows('SELECT ID, post_status, post_title FROM %i WHERE post_type = %s ORDER BY ID ASC', [$wpdb->posts, EventPostType::TYPE]);
        return md5(serialize($state));
    }

    /**
     * Send a request as an account, the way WordPress serves it.
     *
     * @param array<string, mixed>|null $body  Sent as JSON.
     * @param array<string, mixed>      $query
     */
    private function call(string $method, string $route, int $account, ?array $body = null, array $query = [], ?string $raw = null, string $type = 'application/json'): WP_REST_Response {
        wp_set_current_user($account);
        $request = new WP_REST_Request($method, '/uop/v1' . $route);
        $request->set_query_params($query);
        if (null !== $body || null !== $raw) {
            $request->set_header('Content-Type', $type);
            $request->set_body($raw ?? (string) wp_json_encode($body));
        }
        $server = rest_get_server();
        $response = apply_filters('rest_post_dispatch', rest_ensure_response($server->dispatch($request)), $server, $request);
        wp_set_current_user(0);
        self::assertInstanceOf(WP_REST_Response::class, $response);
        return $response;
    }

    /** @param list<string>|null $params */
    private static function assertError(WP_REST_Response $response, int $status, ?string $reason = null, ?array $params = null, string $where = ''): void {
        $data = $response->get_data();
        self::assertIsArray($data, $where);
        self::assertSame($status, $response->get_status(), $where . ' ' . wp_json_encode($data));
        $code = '';
        foreach (ErrorContract::KINDS as $entry) if ($entry[0] === $status) $code = $entry[1];
        // Nothing but the code, the fixed sentence and the status with a reason from a fixed list leaves the website.
        self::assertSame(['code', 'message', 'data'], array_keys($data), $where);
        self::assertSame($code, $data['code'], $where);
        self::assertSame(self::SENTENCES[$code], $data['message'], $where);
        self::assertSame($status, $data['data']['status'], $where);
        self::assertSame([], array_diff(array_keys($data['data']), ['status', 'reason', 'params']), $where);
        self::assertSame($reason, $data['data']['reason'] ?? null, $where);
        if (null !== $params) self::assertSame($params, $data['data']['params'] ?? [], $where);
    }

    /**
     * F6-06 and ADR 315: every address decides like the matrix of rights, for reading and for writing, before a
     * service changes anything. Who is not signed in gets 401; who may not manage one event or one form gets
     * the answer for an address without content; who may not manage forms at all gets 403.
     */
    public function test_every_address_decides_like_the_matrix_before_anything_happens(): void {
        $event = $this->event();
        $date = $this->date($event);
        $this->registration($event, $date);
        $foreign = $this->event($this->other);
        [$e, $f] = [$this->id($event), $this->id($foreign)];
        $form = $this->form('taken');
        $policy = $this->kernel->get(PolicyService::class);
        $accounts = [
            'nobody' => 0,
            'a subscriber' => $this->account('subscriber'),
            'an editor of the website' => $this->account('editor'),
            'the role of an event manager without a responsibility' => $this->account('uop_event_manager'),
            'the role of an org manager without a responsibility' => $this->account('uop_org_manager'),
            'staff of the organization' => $this->responsible('staff'),
            'a viewer of the organization' => $this->responsible('viewer'),
            'the manager of the organization' => $this->responsible('org_manager'),
            'an event manager of the organization' => $this->responsible('event_manager'),
            'the manager of the other organization' => $this->responsible('org_manager', 0, $this->other),
            'the manager of the one event' => $this->responsible('event_manager', $event),
            'the administrator' => $this->admin->user_id,
        ];
        $form_row = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'forms', PublicId::from_string($form)->to_binary()])[0]['id'];
        // What each address is about, the right it takes, and whether a refused account learns nothing (404) or the refusal (403).
        $objects = [
            'event' => ['event.manage', new PolicyObject($this->scope->id, 'event', $event, null, $event), 404],
            'foreign' => ['event.manage', new PolicyObject($this->other->id, 'event', $foreign, null, $foreign), 404],
            'forms' => ['form.manage', new PolicyObject($this->scope->id, 'organization', $this->scope->id), 403],
            'form' => ['form.manage', new PolicyObject($this->scope->id, 'form', $form_row), 404],
        ];
        $backwards = ['start' => '2030-07-20T21:00:00+02:00', 'end' => '2030-07-20T19:00:00+02:00'];
        // Every request is one that changes nothing even for who may: it is stale, impossible or a conflict.
        // So the answer shows how far the request got, and the data shows that nothing happened.
        $addresses = [
            ['GET', "/posts/$event/event", null, 'event', 200],
            ['GET', "/posts/$foreign/event", null, 'foreign', 200],
            ['GET', "/events/$e/settings", null, 'event', 200],
            ['PATCH', "/events/$e/settings", ['version' => 99, 'timezone' => 'Europe/Vienna'], 'event', 409],
            ['GET', "/events/$e/occurrences", null, 'event', 200],
            ['POST', "/events/$e/occurrences", $backwards, 'event', 422],
            ['PATCH', "/events/$e/occurrences/$date", $backwards, 'event', 422],
            ['DELETE', "/events/$e/occurrences/$date", null, 'event', 409],
            ['GET', "/events/$f/settings", null, 'foreign', 200],
            ['PATCH', "/events/$f/settings", ['version' => 99], 'foreign', 409],
            ['GET', "/events/$f/occurrences", null, 'foreign', 200],
            ['POST', "/events/$f/occurrences", $backwards, 'foreign', 422],
            ['GET', '/forms', null, 'forms', 200],
            ['POST', '/forms', ['key' => 'taken', 'title' => 'Synthetic', 'context' => 'event', 'draft' => self::DRAFT], 'forms', 409],
            ['GET', "/forms/$form", null, 'form', 200],
            ['PATCH', "/forms/$form/draft", ['revision' => 99, 'draft' => self::DRAFT], 'form', 409],
            ['POST', "/forms/$form/publish", ['revision' => 99], 'form', 409],
        ];
        $before = $this->state();
        $let_in = [];
        // WordPress asks this filter after the check of the address has said yes and before the handler runs. So it
        // tells whether the check at the address refused, or only the service behind it.
        $past_the_check = false;
        add_filter('rest_dispatch_request', static function ($result) use (&$past_the_check) { $past_the_check = true; return $result; });
        foreach ($addresses as [$method, $route, $body, $about, $reached]) {
            [$right, $object, $refusal] = $objects[$about];
            foreach ($accounts as $name => $account) {
                $where = $method . ' ' . $route . ' as ' . $name;
                $past_the_check = false;
                $response = $this->call($method, $route, $account, $body);
                $allowed = 0 !== $account && $policy->can(new Actor($account), $right, $object)->allowed;
                self::assertSame($allowed, $past_the_check, $where . ': the check at the address has to decide like the matrix, before the handler is asked.');
                if (0 === $account) {
                    self::assertError($response, 401, null, null, $where);
                } elseif ($allowed) {
                    self::assertSame($reached, $response->get_status(), $where . ' ' . wp_json_encode($response->get_data()));
                    $let_in[$about][] = $name;
                } else {
                    self::assertError($response, $refusal, null, null, $where);
                }
                self::assertSame($before, $this->state(), $where . ' changed something.');
            }
        }
        remove_all_filters('rest_dispatch_request');
        // The matrix itself, at its corners: so that the comparison above is not one of two equal mistakes.
        $corners = [
            'event' => ['the manager of the organization', 'an event manager of the organization', 'the manager of the one event', 'the administrator'],
            'foreign' => ['the manager of the other organization', 'the administrator'],
            'forms' => ['the manager of the organization', 'an event manager of the organization', 'the administrator'],
            'form' => ['the manager of the organization', 'an event manager of the organization', 'the administrator'],
        ];
        foreach ($corners as $about => $names) self::assertSame($names, array_values(array_unique($let_in[$about])), $about);

        // Every address WordPress knows of the plugin was asked above, with every method it has.
        $asked = 0;
        foreach (rest_get_server()->get_routes('uop/v1') as $pattern => $handlers) {
            if ('/uop/v1' === $pattern) continue; // The list of addresses WordPress adds itself.
            foreach ($handlers as $handler) {
                foreach (array_keys($handler['methods']) as $method) {
                    $matched = array_filter($addresses, static fn(array $address): bool => $address[0] === $method && 1 === preg_match('@^' . $pattern . '$@', '/uop/v1' . $address[1]));
                    self::assertNotEmpty($matched, $method . ' ' . $pattern . ' is an address nobody asked as every kind of account.');
                    ++$asked;
                }
            }
        }
        self::assertSame(12, $asked);
    }

    /**
     * F6-06: WordPress knows of every address who may use it and what it accepts, and shows the latter to who asks.
     */
    public function test_every_address_has_its_check_and_shows_what_it_accepts(): void {
        $e = $this->id($this->event());
        $checked = 0;
        foreach (rest_get_server()->get_routes('uop/v1') as $pattern => $handlers) {
            if ('/uop/v1' === $pattern) continue;
            foreach ($handlers as $handler) {
                foreach (['permission_callback', 'callback'] as $step) {
                    self::assertInstanceOf(\Closure::class, $handler[$step], $pattern);
                    self::assertInstanceOf(RestApi::class, (new ReflectionFunction($handler[$step]))->getClosureThis(), $pattern . ': ' . $step . ' does not go through the one place for all addresses.');
                }
                if (array_intersect(array_keys($handler['methods']), ['POST', 'PUT', 'PATCH'])) self::assertNotEmpty(array_filter($handler['args'], static fn(array $arg): bool => true === $arg['required']), $pattern);
                ++$checked;
            }
        }
        self::assertSame(12, $checked);

        // Asked without signing in, as a program does that wants to know how to use the address.
        $shown = $this->call('OPTIONS', "/events/$e/settings", 0);
        self::assertSame(200, $shown->get_status());
        $data = $shown->get_data();
        self::assertSame('uop/v1', $data['namespace']);
        self::assertSame(['GET', 'PATCH'], $data['methods']);
        $patch = array_values(array_filter($data['endpoints'], static fn(array $endpoint): bool => $endpoint['methods'] === ['PATCH']))[0]['args'];
        self::assertSame(['event', 'version', 'timezone', 'registration_open_at', 'registration_close_at', 'form'], array_keys($patch));
        self::assertSame(['integer', true, 0], [$patch['version']['type'], $patch['version']['required'], $patch['version']['minimum']]);
        self::assertSame([['string', 'null'], false], [$patch['registration_open_at']['type'], $patch['registration_open_at']['required']]);
        self::assertStringContainsString('offset', $patch['registration_open_at']['description']);
        $forms = $this->call('OPTIONS', '/forms', 0)->get_data();
        $post = array_values(array_filter($forms['endpoints'], static fn(array $endpoint): bool => $endpoint['methods'] === ['POST']))[0]['args'];
        self::assertSame(['event', 'organization'], $post['context']['enum']);
        self::assertSame(['key', 'title', 'context', 'draft'], array_keys(array_filter($post, static fn(array $arg): bool => $arg['required'])));
        // The list of addresses is the one of WordPress and stays as it is.
        self::assertSame(200, $this->call('GET', '', 0)->get_status());
    }

    /**
     * F6-12 and F6-06: one family of codes whoever notices the error, and a body that is read strictly. Nothing
     * of a refused request is carried out.
     */
    public function test_a_request_that_does_not_have_the_form_is_refused_with_one_family_of_codes(): void {
        $event = $this->event();
        $second = $this->event();
        [$e, $s] = [$this->id($event), $this->id($second)];
        $form = $this->form('synthetic_case');
        $admin = $this->admin->user_id;
        $version = $this->call('GET', "/events/$e/settings", $admin)->get_data()['version'];
        $route = "/events/$e/settings";
        $before = $this->state();
        // Noticed by WordPress, before anybody is asked who is there.
        self::assertError($this->call('PATCH', $route, $admin, null, [], '{"version": '), 400, 'body');
        self::assertError($this->call('PATCH', $route, 0, null, [], '{"version": '), 400, 'body');
        self::assertError($this->call('PATCH', $route, $admin, null, [], '{}'), 400, 'attributes', ['version']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => true]), 400, 'values', ['version']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => -1]), 400, 'values', ['version']);
        self::assertError($this->call('GET', "/events/$e/occurrences", $admin, null, ['after' => 'no id']), 400, 'values', ['after']);
        // Noticed by the plugin: WordPress would read these as what was expected, or let them pass.
        self::assertError($this->call('PATCH', $route, $admin, ['version' => (string) $version]), 400, 'values', ['version']);
        self::assertError($this->call('PATCH', $route, $admin, null, [], '{"version": ' . $version . '.0}'), 400, 'values', ['version']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'timezone' => 5]), 400, 'values', ['timezone']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'timezone' => null]), 400, 'values', ['timezone']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'form' => false]), 400, 'values', ['form']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'timezone' => str_repeat('x', 65)]), 400, 'values', ['timezone']);
        // A public id is one from its first character to its last: WordPress would let a line break after it pass.
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'form' => 'no id']), 400, 'values', ['form']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'form' => $form . "\n"]), 400, 'values', ['form']);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'form' => strtoupper($form)]), 400, 'values', ['form']);
        self::assertError($this->call('GET', "/events/$e/occurrences", $admin, null, ['after' => $s . "\n"]), 400, 'query', ['after']);
        self::assertError($this->call('GET', '/forms', $admin, null, ['after' => $form . "\n"]), 400, 'query', ['after']);
        self::assertError($this->call('POST', '/forms', $admin, ['key' => "synthetic_new\n", 'title' => 'Synthetic', 'context' => 'event', 'draft' => self::DRAFT]), 400, 'values', ['key']);
        // An attribute the address does not name: refused as a whole, and the name is not repeated.
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'status' => 'archived']), 400, 'attributes', []);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'organization_id' => $this->other->id]), 400, 'attributes', []);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'event' => $s]), 400, 'attributes', []);
        self::assertError($this->call('PATCH', $route, $admin, ['version' => $version, 'post' => $second]), 400, 'attributes', []);
        // No JSON object, or not sent as JSON.
        self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], '[1]'), 400, 'body');
        // A text, a number or nothing where the object should be: refused before WordPress takes it for the list of attributes.
        foreach (['"text"', '5', 'true', 'null', ' "text"'] as $scalar) {
            self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], $scalar), 400, 'body', null, $scalar);
            self::assertError($this->call('PATCH', $route, 0, null, [], $scalar), 400, 'body', null, $scalar);
        }
        self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], ''), 400, 'body');
        self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], '{"version": ' . $version . '}', 'text/plain'), 400, 'content_type');
        self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], str_repeat('{"a":', 70) . '1' . str_repeat('}', 70)), 400, 'body');
        self::assertError($this->call('PATCH', $route, $admin, null, ['version' => $version], '{"version": ' . $version . str_repeat(' ', RestApi::BODY_LIMIT) . '}'), 400, 'body');
        self::assertError($this->call('GET', "/events/$e/occurrences", $admin, null, ['after' => ['x']]), 400, 'values', ['after']);
        // An address the plugin does not have, in every spelling.
        foreach (['/nothing', '/events', "/events/$e", "/events/$event/settings", '/events/0/settings', '/events/no-id/settings', "/events/$e/settings/more", "/events/$e/occurrences/no-id", '/forms/no-id', '/posts', "/posts/$event", '/posts/0/event', '/posts/abc/event', '/posts/' . str_repeat('9', 17) . '/event', "/posts/$e/event"] as $nowhere) {
            self::assertError($this->call('GET', $nowhere, $admin), 404, null, null, $nowhere);
            self::assertError($this->call('GET', $nowhere, 0), 404, null, null, $nowhere);
        }
        // WordPress finds an address whatever the case of its letters; the plugin has each address in one spelling.
        self::assertSame(200, $this->call('GET', "/forms/$form", $admin)->get_status());
        foreach (['/forms/' . strtoupper($form), '/FORMS', '/Forms/' . $form, "/Events/$e/settings", "/events/$e/Settings"] as $spelled) {
            self::assertError($this->call('GET', $spelled, $admin), 404, null, null, $spelled);
            self::assertError($this->call('GET', $spelled, 0), 401, null, null, $spelled);
        }
        wp_set_current_user($admin);
        $shouted = new WP_REST_Request('GET', '/UOP/V1/forms');
        self::assertError(apply_filters('rest_post_dispatch', rest_ensure_response(rest_get_server()->dispatch($shouted)), rest_get_server(), $shouted), 404);
        $shouted = new WP_REST_Request('GET', '/UOP/V1/nothing');
        self::assertError(apply_filters('rest_post_dispatch', rest_ensure_response(rest_get_server()->dispatch($shouted)), rest_get_server(), $shouted), 404);
        wp_set_current_user(0);
        self::assertError($this->call('PUT', $route, $admin, ['version' => $version]), 404);
        self::assertError($this->call('DELETE', $route, $admin), 404);
        self::assertSame($before, $this->state(), 'A request that was refused for its form changed something.');

        // A part of the address is read from the address: the body and the query cannot name another event.
        $own = $this->call('GET', $route, $admin)->get_data()['public_id'];
        self::assertSame([$e, $event], [$own, $this->call('GET', $route, $admin)->get_data()['post']]);
        self::assertSame($s, $this->call('GET', "/events/$s/settings", $admin)->get_data()['public_id']);
        self::assertSame($own, $this->call('GET', $route, $admin, null, ['event' => $s])->get_data()['public_id']);
        self::assertSame($own, $this->call('GET', $route, $admin, ['event' => $s])->get_data()['public_id']);
        self::assertSame($e, $this->call('GET', "/posts/$event/event", $admin, null, ['post' => $second])->get_data()['public_id']);
        self::assertSame($e, $this->call('GET', "/posts/$event/event", $admin, ['post' => $second])->get_data()['public_id']);

        // What WordPress refuses before the plugin is asked carries the code of the plugin too; other addresses keep theirs.
        $server = rest_get_server();
        $nonce = apply_filters('rest_post_dispatch', rest_ensure_response(rest_convert_error_to_response(new \WP_Error('rest_cookie_invalid_nonce', 'Cookie check failed', ['status' => 403]))), $server, new WP_REST_Request('GET', '/uop/v1' . $route));
        self::assertError($nonce, 403, 'nonce');
        $elsewhere = new WP_REST_Request('GET', '/wp/v2/posts/999999999');
        $kept = apply_filters('rest_post_dispatch', rest_ensure_response($server->dispatch($elsewhere)), $server, $elsewhere);
        self::assertSame([404, 'rest_post_invalid_id'], [$kept->get_status(), $kept->get_data()['code']]);
        $near = new WP_REST_Request('GET', '/uop/v10/forms');
        self::assertSame('rest_no_route', apply_filters('rest_post_dispatch', rest_ensure_response($server->dispatch($near)), $server, $near)->get_data()['code']);
        // WordPress does not serve the addresses in a collected request; the refusal says so.
        $batch = apply_filters('rest_post_dispatch', rest_ensure_response(rest_convert_error_to_response(new \WP_Error('rest_batch_not_allowed', 'Not in a batch', ['status' => 400]))), $server, new WP_REST_Request('PATCH', '/uop/v1' . $route));
        self::assertError($batch, 400, 'batch');
        // An error of somebody else with a status the contract has no meaning for stays as it came, with its headers.
        foreach ([405 => 'rest_no_such_method', 413 => 'rest_upload_too_large', 502 => 'somebody_elses_gateway'] as $status => $code) {
            $theirs = rest_convert_error_to_response(new \WP_Error($code, 'Their sentence.', ['status' => $status]));
            $theirs->header('Retry-After', '30');
            $kept = apply_filters('rest_post_dispatch', $theirs, $server, new WP_REST_Request('GET', '/uop/v1' . $route));
            self::assertSame([$status, $code, 'Their sentence.', '30'], [$kept->get_status(), $kept->get_data()['code'], $kept->get_data()['message'], $kept->get_headers()['Retry-After']]);
        }
        self::assertSame($before, $this->state());
    }

    /**
     * F6-05 and F3-08: what a service refuses arrives with the status that says what happened and with a reason
     * a program can act on. A missing right is 403 and never a conflict.
     */
    public function test_refusals_of_the_services_arrive_as_the_contract_says(): void {
        $event = $this->event();
        $date = $this->date($event);
        $booked = $this->date($event, '2030-08-01');
        $this->registration($event, $booked);
        $elsewhere = $this->event();
        $other_date = $this->date($elsewhere);
        $admin = $this->admin->user_id;
        $one = $this->responsible('event_manager', $event);
        $form = $this->form('synthetic_one');
        $for_people = $this->form('synthetic_people', null, 'organization');
        $e = $this->id($event);
        $settings = "/events/$e/settings";
        $version = $this->call('GET', $settings, $admin)->get_data()['version'];
        $before = $this->state();
        $window = ['start' => '2030-09-01T10:00:00+02:00', 'end' => '2030-09-01T12:00:00+02:00'];

        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version + 1]), 409, 'stale_version');
        // Who worked from an old state learns that first, whatever else the request asks for: the answer to the rest could be out of date.
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version + 1, 'timezone' => 'Europe/Vienna']), 409, 'stale_version');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version - 1, 'form' => PublicId::generate()->to_string()]), 409, 'stale_version');
        self::assertError($this->call('PATCH', $settings, $one, ['version' => $version + 1, 'form' => $form]), 409, 'stale_version');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'timezone' => 'Europe/Vienna']), 409, 'timezone_has_dates');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'timezone' => 'Mars/Olympus']), 422, 'timezone_unknown');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'registration_open_at' => '2030-05-02T08:00:00+02:00', 'registration_close_at' => '2030-05-01T08:00:00+02:00']), 422, 'registration_order');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'registration_open_at' => '2030-05-02 08:00']), 422, 'time_format');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'registration_open_at' => '2030-05-02T08:00:00+01:00']), 422, 'time_not_in_timezone');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'registration_open_at' => '2230-05-02T08:00:00+02:00']), 422, 'time_out_of_range');
        // A form named in the body that cannot be chosen: the address exists, the content is not possible.
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'form' => PublicId::generate()->to_string()]), 422, 'form_unavailable');
        self::assertError($this->call('PATCH', $settings, $admin, ['version' => $version, 'form' => $for_people]), 422, 'form_unavailable');
        // F6-05: who manages this one event may not choose its form. That is a missing right: 403.
        self::assertError($this->call('PATCH', $settings, $one, ['version' => $version, 'form' => $form]), 403);

        self::assertError($this->call('POST', "/events/$e/occurrences", $admin, ['start' => $window['end'], 'end' => $window['start']]), 422, 'date_order');
        self::assertError($this->call('POST', "/events/$e/occurrences", $admin, ['start' => '2030-03-31T02:30:00+01:00', 'end' => '2030-03-31T04:00:00+02:00']), 422, 'time_not_in_timezone');
        self::assertError($this->call('POST', "/events/$e/occurrences", $admin, ['start' => 'tomorrow', 'end' => $window['end']]), 422, 'time_format');
        self::assertError($this->call('PATCH', "/events/$e/occurrences/$date", $admin, ['start' => $window['end'], 'end' => $window['start']]), 422, 'date_order');
        self::assertError($this->call('DELETE', "/events/$e/occurrences/$booked", $admin), 409, 'date_in_use');
        // A date that does not exist, and one of another event: nothing at this address.
        self::assertError($this->call('PATCH', "/events/$e/occurrences/" . PublicId::generate()->to_string(), $admin, $window), 404);
        self::assertError($this->call('PATCH', "/events/$e/occurrences/$other_date", $admin, $window), 404);
        self::assertError($this->call('DELETE', "/events/$e/occurrences/$other_date", $admin), 404);
        self::assertError($this->call('DELETE', "/events/$e/occurrences/$other_date", $one), 404);

        $taken = ['key' => 'synthetic_one', 'title' => 'Synthetic', 'context' => 'event', 'draft' => self::DRAFT];
        self::assertError($this->call('POST', '/forms', $admin, $taken), 409, 'key_taken');
        self::assertError($this->call('POST', '/forms', $admin, ['key' => 'synthetic_two', 'title' => '   '] + $taken), 422, 'form_properties');
        self::assertError($this->call('POST', '/forms', $admin, ['key' => 'synthetic_two', 'draft' => ['schema_version' => 7, 'fields' => []]] + $taken), 422, 'draft_envelope');
        self::assertError($this->call('POST', '/forms', $admin, ['key' => 'synthetic_two', 'draft' => ['schema_version' => 1, 'fields' => [self::DRAFT['fields'][0], self::DRAFT['fields'][0]]]] + $taken), 422, 'field_key_duplicate');
        self::assertError($this->call('POST', '/forms', $admin, ['key' => 'Synthetic Two'] + $taken), 400, 'values', ['key']);
        self::assertError($this->call('POST', '/forms', $admin, ['context' => 'payment', 'key' => 'synthetic_two'] + $taken), 400, 'values', ['context']);
        // F3-08: a draft that is refused says why, whichever rule refuses it: the form, a field or a condition.
        $field = self::DRAFT['fields'][0];
        $when = static fn(array $node): array => ['schema_version' => 1, 'fields' => [$field, ['key' => 'more', 'visible_when' => ['schema_version' => 1] + $node] + $field]];
        $drafts = [
            'a field key with a capital' => ['field_identity', ['schema_version' => 1, 'fields' => [['key' => 'Note'] + $field]]],
            'an unknown field type' => ['field_identity', ['schema_version' => 1, 'fields' => [['type' => 'colour'] + $field]]],
            'an empty label' => ['field_identity', ['schema_version' => 1, 'fields' => [['label' => ' '] + $field]]],
            'a choice without options' => ['field_options', ['schema_version' => 1, 'fields' => [['type' => 'select'] + $field]]],
            'a text with options' => ['field_options', ['schema_version' => 1, 'fields' => [$field + ['options' => ['a']]]]],
            'the same option twice' => ['field_options', ['schema_version' => 1, 'fields' => [['type' => 'select', 'options' => ['a', 'a']] + $field]]],
            'a property nobody knows' => ['field_properties', ['schema_version' => 1, 'fields' => [$field + ['placeholder' => 'x']]]],
            'a condition without its version' => ['condition_version', ['schema_version' => 1, 'fields' => [$field, ['key' => 'more', 'visible_when' => ['source' => 'registration', 'field' => 'note', 'operator' => 'exists']] + $field]]],
            'a condition with an unknown operator' => ['condition', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'like', 'value' => 'x'])],
            'a condition that asks for existence and gives a value' => ['condition_value', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'exists', 'value' => 1])],
            'a condition that compares with nothing' => ['condition_value', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'eq'])],
            'a condition that orders by a text' => ['condition_value', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'lt', 'value' => 'x'])],
            'a condition with an empty group' => ['condition', $when(['all' => []])],
            'a condition that negates a text' => ['condition', $when(['not' => 'x'])],
            'an age read from another field' => ['condition_age', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'age_lt_at', 'value' => 18, 'context' => 'event.start'])],
            'a condition with a moment and no age' => ['condition', $when(['source' => 'registration', 'field' => 'note', 'operator' => 'eq', 'value' => 'x', 'context' => 'event.start'])],
            'a condition about a field that is not there' => ['condition_field', $when(['source' => 'registration', 'field' => 'nothing', 'operator' => 'exists'])],
            'a condition nested too deep' => ['condition_too_complex', $when(array_reduce(range(1, 40), static fn(array $node): array => ['not' => $node], ['source' => 'registration', 'field' => 'note', 'operator' => 'exists']))],
        ];
        foreach ($drafts as $what => [$reason, $draft]) {
            self::assertError($this->call('POST', '/forms', $admin, ['key' => 'synthetic_' . substr(md5($what), 0, 8), 'title' => 'Synthetic', 'context' => 'event', 'draft' => $draft]), 422, $reason, null, $what);
        }
        self::assertError($this->call('PATCH', "/forms/$form/draft", $admin, ['revision' => 5, 'draft' => self::DRAFT]), 409, 'stale_revision');
        self::assertError($this->call('PATCH', "/forms/$form/draft", $admin, ['revision' => 1, 'draft' => ['fields' => []]]), 422, 'draft_envelope');
        self::assertError($this->call('POST', "/forms/$form/publish", $admin, ['revision' => 5]), 409, 'stale_revision');
        self::assertError($this->call('GET', '/forms', $admin, null, ['after' => PublicId::generate()->to_string()]), 422, 'cursor');
        foreach (['GET' => '', 'PATCH' => '/draft', 'POST' => '/publish'] as $method => $step) {
            self::assertError($this->call($method, '/forms/' . PublicId::generate()->to_string() . $step, $admin, 'GET' === $method ? null : ['revision' => 1] + ('PATCH' === $method ? ['draft' => self::DRAFT] : [])), 404, null, null, $method . $step);
        }
        self::assertSame($before, $this->state(), 'A refused request changed something.');

        // An event that cannot be managed at all is nowhere, also for the administrator: without settings, in the trash, no event, no post.
        $plain = $this->post();
        $news = $this->post('publish', 'post');
        $gone = $this->event();
        $gone_id = $this->id($gone);
        self::assertSame(200, $this->call('GET', "/posts/$gone/event", $admin)->get_status());
        wp_trash_post($gone);
        self::assertSame('trash', get_post_status($gone));
        foreach ([$plain, $news, $gone, 999999999] as $nothing) self::assertError($this->call('GET', "/posts/$nothing/event", $admin), 404, null, null, (string) $nothing);
        foreach ([$gone_id, PublicId::generate()->to_string()] as $nothing) {
            self::assertError($this->call('GET', "/events/$nothing/settings", $admin), 404, null, null, $nothing);
            self::assertError($this->call('PATCH', "/events/$nothing/settings", $admin, ['version' => 1]), 404, null, null, $nothing);
            self::assertError($this->call('GET', "/events/$nothing/occurrences", $admin), 404, null, null, $nothing);
            self::assertError($this->call('POST', "/events/$nothing/occurrences", $admin, $window), 404, null, null, $nothing);
        }
        // Back from the trash, the event is where it was.
        wp_untrash_post($gone);
        self::assertSame($gone_id, $this->call('GET', "/events/$gone_id/settings", $admin)->get_data()['public_id']);
    }

    /**
     * Between the check at the address and the handler things can change. The service decides anew: a right that
     * was withdrawn on another database connection in between is gone, and an event that went to the trash is nowhere.
     */
    public function test_what_changes_after_the_check_at_the_address_counts(): void {
        $event = $this->event();
        $date = $this->date($event);
        $e = $this->id($event);
        $one = $this->responsible('event_manager', $event);
        $manager = $this->responsible('org_manager');
        $window = ['start' => '2030-09-01T10:00:00+02:00', 'end' => '2030-09-01T12:00:00+02:00'];
        $new_form = ['key' => 'synthetic_late', 'title' => 'Synthetic', 'context' => 'event', 'draft' => self::DRAFT];
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $withdraw = function (int $account) use ($other): void {
            self::assertSame(1, $other->query($other->prepare('UPDATE `' . $this->prefix . "actor_assignments` SET status = 'revoked' WHERE user_id = %d AND status = 'active'", $account)));
        };
        // WordPress asks this filter after the check of the address has said yes and before the handler runs.
        $between = null;
        $state = null;
        add_filter('rest_dispatch_request', function ($result) use (&$between, &$state) {
            if (null !== $between) {
                [$step, $between] = [$between, null];
                $step();
                $state = $this->state();
            }
            return $result;
        });
        try {
            // A responsibility for the one event ends while the request is on its way: nothing is read, and no date is
            // moved, removed or added. The service refuses, and that is a missing right (403). From the next request on
            // the address is hidden again.
            $requests = [
                ['PATCH', "/events/$e/occurrences/$date", $window],
                ['DELETE', "/events/$e/occurrences/$date", null],
                ['POST', "/events/$e/occurrences", $window],
                ['PATCH', "/events/$e/settings", ['version' => 1, 'registration_open_at' => '2030-05-01T08:00:00+02:00']],
                ['GET', "/events/$e/settings", null],
                ['GET', "/events/$e/occurrences", null],
                ['GET', "/posts/$event/event", null],
            ];
            foreach ($requests as [$method, $route, $body]) {
                $where = $method . ' ' . $route;
                $account = $this->responsible('event_manager', $event);
                $between = static fn() => $withdraw($account);
                $late = $this->call($method, $route, $account, $body);
                self::assertNull($between, $where . ': the check at the address did not let the request in.');
                self::assertError($late, 403, null, null, $where);
                self::assertSame($state, $this->state(), $where . ' changed something after the right was gone.');
                self::assertError($this->call($method, $route, $account, $body), 404, null, null, $where);
            }
            // The same for the right to manage forms.
            $account = $this->responsible('org_manager');
            $between = static fn() => $withdraw($account);
            self::assertError($this->call('POST', '/forms', $account, $new_form), 403);
            self::assertNull($between);
            self::assertSame($state, $this->state());
            self::assertError($this->call('GET', '/forms', $account), 403);
            // An event that goes to the trash while the request is on its way is nowhere, also for who may manage it.
            $between = static function () use ($event): void { wp_trash_post($event); };
            self::assertError($this->call('PATCH', "/events/$e/occurrences/$date", $manager, $window), 404);
            self::assertNull($between);
            self::assertSame('trash', get_post_status($event));
            self::assertSame($state, $this->state());
            wp_untrash_post($event);
            // Nothing of all this stays: with the right and the event in place the request is carried out.
            $moved = $this->call('PATCH', "/events/$e/occurrences/$date", $manager, $window);
            self::assertSame([200, ['public_id' => $date, 'changed' => true]], [$moved->get_status(), $moved->get_data()]);
            self::assertSame($window['start'], $this->call('GET', "/events/$e/occurrences", $one)->get_data()['items'][0]['start_local']);
        } finally {
            $other->close();
        }
    }

    /** What nobody foresaw is 500 without a word of it, and a failing database is 503. The trace stays on the server. */
    public function test_a_failure_nobody_foresaw_tells_the_caller_nothing(): void {
        $failing = new RestApi([static fn(): array => [
            new Endpoint('GET', '/synthetic/broken', static fn(): bool => true, static function (): array { throw new LogicException('Synthetic secret of the server.'); }, false),
            new Endpoint('GET', '/synthetic/database', static fn(): bool => true, static function (): array { throw new DatabaseException('Synthetic secret of the database.'); }, false),
            new Endpoint('GET', '/synthetic/check', static function (): bool { throw new LogicException('Synthetic secret of the check.'); }, static fn(): array => ['reached' => true], false),
            new Endpoint('GET', '/synthetic/checked', static fn(): string => 'yes', static fn(): array => ['reached' => true], false),
            new Endpoint('GET', '/synthetic/empty', static fn(): bool => true, static fn(): ?array => null, false),
        ]]);
        add_action('rest_api_init', [$failing, 'register']);
        $GLOBALS['wp_rest_server'] = null;
        $log = (string) tempnam(sys_get_temp_dir(), 'uop-rest-');
        $kept = ini_set('error_log', $log);
        try {
            $account = $this->account('subscriber');
            self::assertError($this->call('GET', '/synthetic/broken', $account), 500);
            self::assertError($this->call('GET', '/synthetic/database', $account), 503);
            self::assertError($this->call('GET', '/synthetic/check', $account), 500);
            // Only a plain yes of the check lets a request in.
            self::assertError($this->call('GET', '/synthetic/checked', $account), 403);
            self::assertError($this->call('GET', '/synthetic/empty', $account), 404);
            self::assertError($this->call('GET', '/synthetic/broken', 0), 401);
            $written = (string) file_get_contents($log);
        } finally {
            ini_set('error_log', (string) $kept);
            unlink($log);
            remove_action('rest_api_init', [$failing, 'register']);
        }
        // WordPress asks the check of an address once more for every method of the address, for the list of methods it
        // sends along. This address has one method: two lines for the check, one for the handler.
        self::assertSame(3, substr_count($written, 'UOP Core: a REST request failed with LogicException at RestTest.php:'), $written);
        self::assertSame(3, substr_count($written, "\n"), $written);
        self::assertStringNotContainsString('secret', $written);
        self::assertStringNotContainsString('DatabaseException', $written);
    }

    /**
     * Phase 2: while the plugin rests because its tables are not as its code expects them, its addresses answer
     * 503 to everybody, and not that there is no such address.
     */
    public function test_a_resting_plugin_says_so_at_its_addresses(): void {
        global $wpdb;
        $admin = $this->admin->user_id;
        $e = $this->id($this->event());
        self::assertSame(200, $this->call('GET', '/forms', $admin)->get_status());
        // A new request on a website whose tables wait for a migration: nothing of the started plugin is there.
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        remove_filter('rest_pre_dispatch', [RestApi::class, 'refuse_early']);
        remove_filter('rest_post_dispatch', [RestError::class, 'unify']);
        $GLOBALS['wp_rest_server'] = null;
        (new MigrationState($this->db, $wpdb->options))->write('uop_db_version', 0);
        Bootstrap::boot('visitor');
        self::assertNull(Bootstrap::kernel());
        $before = $this->state();
        self::assertArrayNotHasKey('/uop/v1/forms', rest_get_server()->get_routes());
        foreach ([$admin, 0] as $account) {
            foreach ([['GET', '/forms'], ['GET', "/events/$e/settings"], ['PATCH', "/events/$e/settings"], ['GET', '/nothing'], ['GET', ''], ['OPTIONS', '/forms'], ['GET', '/FORMS']] as [$method, $route]) {
                self::assertError($this->call($method, $route, $account, 'PATCH' === $method ? ['version' => 1] : null), 503, null, null, $method . ' ' . $route . ' as ' . $account);
            }
            // Also where WordPress would stumble over the body, and in the other spelling of the namespace.
            self::assertError($this->call('PATCH', "/events/$e/settings", $account, null, [], '"text"'), 503);
            wp_set_current_user($account);
            $shouted = new WP_REST_Request('GET', '/UOP/V1/forms');
            self::assertError(apply_filters('rest_post_dispatch', rest_ensure_response(rest_get_server()->dispatch($shouted)), rest_get_server(), $shouted), 503);
            wp_set_current_user(0);
        }
        // Addresses of others are theirs, and somebody who answered before keeps the answer.
        $server = rest_get_server();
        foreach (['/uop/v10/forms' => 'rest_no_route', '/uop/v1x' => 'rest_no_route', '/uop' => 'rest_no_route', '/wp/v2/posts/999999999' => 'rest_post_invalid_id'] as $route => $code) {
            self::assertSame($code, rest_ensure_response($server->dispatch(new WP_REST_Request('GET', $route)))->get_data()['code'], $route);
        }
        self::assertSame(200, $server->dispatch(new WP_REST_Request('GET', '/wp/v2/types'))->get_status());
        self::assertSame('theirs', Bootstrap::rest_while_inert('theirs', $server, new WP_REST_Request('GET', '/uop/v1/forms')));
        self::assertSame($before, $this->state());
        // Once the tables are as the code expects them, the next request is served.
        Bootstrap::boot('cli');
        self::assertNotNull(Bootstrap::kernel());
        self::assertNull(Bootstrap::rest_while_inert(null, $server, new WP_REST_Request('GET', '/uop/v1/forms')));
        $GLOBALS['wp_rest_server'] = null;
        self::assertSame(200, $this->call('GET', '/forms', $admin)->get_status());
        self::assertSame($e, $this->call('GET', "/events/$e/settings", $admin)->get_data()['public_id']);
    }

    /** The addresses do what the services do, as the account WordPress has signed in and at the time of the clock. */
    public function test_the_addresses_read_and_change_events(): void {
        $event = $this->event();
        $manager = $this->responsible('org_manager');
        $one = $this->responsible('event_manager', $event);
        $form = $this->form('synthetic_event');
        $e = $this->id($event);
        self::assertSame(['public_id' => $e, 'post' => $event], $this->call('GET', "/posts/$event/event", $one)->get_data());
        $route = "/events/$e/settings";
        $read = $this->call('GET', $route, $one);
        self::assertSame(200, $read->get_status());
        $settings = $read->get_data();
        self::assertSame(['public_id', 'status', 'timezone', 'version', 'registration_open_at', 'registration_open_local', 'registration_close_at', 'registration_close_local', 'form', 'post'], array_keys($settings));
        self::assertSame([$e, $event], [$settings['public_id'], $settings['post']]);
        self::assertSame(['active', 'Europe/Berlin', null, null], [$settings['status'], $settings['timezone'], $settings['registration_open_at'], $settings['form']]);
        $version = $settings['version'];

        // Only what the body names changes.
        $changed = $this->call('PATCH', $route, $one, ['version' => $version, 'registration_open_at' => '2030-05-01T08:00:00+02:00']);
        self::assertSame(200, $changed->get_status(), (string) wp_json_encode($changed->get_data()));
        self::assertSame([$version + 1, 'Europe/Berlin', '2030-05-01 06:00:00', '2030-05-01T08:00:00+02:00', null, null], [$changed->get_data()['version'], $changed->get_data()['timezone'], $changed->get_data()['registration_open_at'], $changed->get_data()['registration_open_local'], $changed->get_data()['registration_close_at'], $changed->get_data()['form']]);
        $changed = $this->call('PATCH', $route, $manager, ['version' => $version + 1, 'registration_close_at' => '2030-06-01T08:00:00+02:00', 'form' => $form])->get_data();
        self::assertSame(['2030-05-01 06:00:00', '2030-06-01 06:00:00', $form], [$changed['registration_open_at'], $changed['registration_close_at'], $changed['form']['public_id']]);
        // Another time zone, and the period stays the same two moments.
        $moved = $this->call('PATCH', $route, $manager, ['version' => $version + 2, 'timezone' => 'America/New_York'])->get_data();
        self::assertSame(['America/New_York', '2030-05-01 06:00:00', '2030-05-01T02:00:00-04:00', '2030-06-01 06:00:00', $form], [$moved['timezone'], $moved['registration_open_at'], $moved['registration_open_local'], $moved['registration_close_at'], $moved['form']['public_id']]);
        // The one who manages this event keeps the form as it is and changes the rest; null removes.
        $back = $this->call('PATCH', $route, $one, ['version' => $version + 3, 'timezone' => 'Europe/Berlin', 'registration_open_at' => null]);
        self::assertSame(200, $back->get_status(), (string) wp_json_encode($back->get_data()));
        self::assertSame(['Europe/Berlin', null, '2030-06-01T08:00:00+02:00', $form, $version + 4], [$back->get_data()['timezone'], $back->get_data()['registration_open_at'], $back->get_data()['registration_close_local'], $back->get_data()['form']['public_id'], $back->get_data()['version']]);
        self::assertSame($back->get_data(), $this->call('GET', $route, $manager)->get_data());
        // A request that changes nothing saves nothing: the version stays, and nothing is written down as saved.
        $unchanged = $this->state();
        foreach ([[], ['timezone' => 'Europe/Berlin'], ['registration_open_at' => null, 'registration_close_at' => '2030-06-01T08:00:00+02:00'], ['form' => $form]] as $same) {
            $again = $this->call('PATCH', $route, $one, ['version' => $version + 4] + $same);
            self::assertSame([200, $back->get_data()], [$again->get_status(), $again->get_data()], (string) wp_json_encode($same));
        }
        self::assertSame($unchanged, $this->state());
        self::assertError($this->call('PATCH', $route, $one, ['version' => $version + 3]), 409, 'stale_version');

        $dates = "/events/$e/occurrences";
        self::assertSame(['items' => [], 'next_cursor' => null], $this->call('GET', $dates, $one)->get_data());
        $added = $this->call('POST', $dates, $one, ['start' => '2030-07-20T19:00:00+02:00', 'end' => '2030-07-20T21:00:00+02:00']);
        self::assertSame(201, $added->get_status(), (string) wp_json_encode($added->get_data()));
        $date = $added->get_data()['public_id'];
        self::assertSame(['public_id'], array_keys($added->get_data()));
        $listed = $this->call('GET', $dates, $manager)->get_data();
        self::assertSame([['public_id' => $date, 'start_at' => '2030-07-20 17:00:00', 'end_at' => '2030-07-20 19:00:00', 'start_local' => '2030-07-20T19:00:00+02:00', 'end_local' => '2030-07-20T21:00:00+02:00', 'timezone' => 'Europe/Berlin', 'status' => 'scheduled']], $listed['items']);
        $moved = $this->call('PATCH', "$dates/$date", $one, ['start' => '2030-07-21T19:00:00+02:00', 'end' => '2030-07-21T21:00:00+02:00']);
        self::assertSame([200, ['public_id' => $date, 'changed' => true]], [$moved->get_status(), $moved->get_data()]);
        self::assertSame('2030-07-21 17:00:00', $this->call('GET', $dates, $manager)->get_data()['items'][0]['start_at']);
        // The time of a change is the one of the clock of the server.
        $stored = $this->db->rows('SELECT updated_at FROM %i WHERE public_id = %b', [$this->prefix . 'event_occurrences', PublicId::from_string($date)->to_binary()])[0]['updated_at'];
        self::assertLessThan(120, abs(strtotime($stored . ' UTC') - time()));
        // The log names the account WordPress had signed in.
        $actors = array_map('intval', array_column($this->db->rows('SELECT actor_user_id FROM %i WHERE organization_id = %d AND action IN (%s, %s, %s) ORDER BY id ASC', [$this->prefix . 'audit_log', $this->scope->id, 'event.settings_saved', 'event.occurrence_created', 'event.occurrence_rescheduled']), 'actor_user_id'));
        self::assertSame([$one, $manager, $manager, $one, $one, $one], $actors);
        $removed = $this->call('DELETE', "$dates/$date", $one);
        self::assertSame([200, ['public_id' => $date, 'removed' => true]], [$removed->get_status(), $removed->get_data()]);
        self::assertSame([], $this->call('GET', $dates, $one)->get_data()['items']);
        self::assertError($this->call('DELETE', "$dates/$date", $one), 404);

        // The list comes in pages, and the address for the next page is what the page before named.
        for ($day = 0; $day < 101; ++$day) $this->date($event, (new \DateTimeImmutable('2031-05-01'))->modify('+' . $day . ' days')->format('Y-m-d'));
        $first = $this->call('GET', $dates, $one)->get_data();
        self::assertCount(100, $first['items']);
        self::assertSame($first['items'][99]['public_id'], $first['next_cursor']);
        $rest = $this->call('GET', $dates, $one, null, ['after' => $first['next_cursor']])->get_data();
        self::assertCount(1, $rest['items']);
        self::assertNull($rest['next_cursor']);
        self::assertNotContains($rest['items'][0]['public_id'], array_column($first['items'], 'public_id'));
    }

    public function test_the_addresses_read_and_change_forms(): void {
        $manager = $this->responsible('org_manager');
        $existing = $this->form('synthetic_first');
        self::assertSame([$existing], array_column($this->call('GET', '/forms', $manager)->get_data()['items'], 'public_id'));
        $created = $this->call('POST', '/forms', $manager, ['key' => 'synthetic_second', 'title' => 'Synthetic second', 'context' => 'event', 'draft' => self::DRAFT]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $form = $created->get_data();
        self::assertSame(['public_id', 'key', 'title', 'context', 'status', 'revision', 'draft', 'draft_problem', 'published'], array_keys($form));
        self::assertSame(['synthetic_second', 'Synthetic second', 'event', 1, self::DRAFT, null, null], [$form['key'], $form['title'], $form['context'], $form['revision'], $form['draft'], $form['draft_problem'], $form['published']]);
        $id = $form['public_id'];
        self::assertSame($form, $this->call('GET', "/forms/$id", $manager)->get_data());
        self::assertSame([$existing, $id], array_column($this->call('GET', '/forms', $manager)->get_data()['items'], 'public_id'));
        self::assertSame([], $this->call('GET', '/forms', $manager, null, ['after' => $id])->get_data()['items']);
        // Where the list goes on is read from the query alone. A body of a reading request is not asked.
        self::assertSame([$existing, $id], array_column($this->call('GET', '/forms', $manager, ['after' => $id])->get_data()['items'], 'public_id'));
        self::assertSame([$id], array_column($this->call('GET', '/forms', $manager, ['after' => $id], ['after' => $existing])->get_data()['items'], 'public_id'));

        $draft = ['schema_version' => 1, 'fields' => [['key' => 'note', 'type' => 'text', 'label' => 'A note', 'required' => true]]];
        $saved = $this->call('PATCH', "/forms/$id/draft", $manager, ['revision' => 1, 'draft' => $draft]);
        self::assertSame([200, 2, $draft], [$saved->get_status(), $saved->get_data()['revision'], $saved->get_data()['draft']]);
        $published = $this->call('POST', "/forms/$id/publish", $manager, ['revision' => 2]);
        self::assertSame(200, $published->get_status(), (string) wp_json_encode($published->get_data()));
        self::assertSame(1, $published->get_data()['published']['version']);
        self::assertSame($published->get_data(), $this->call('GET', "/forms/$id", $this->admin->user_id)->get_data());
        $actors = array_map('intval', array_column($this->db->rows('SELECT actor_user_id FROM %i WHERE organization_id = %d AND object_type = %s AND object_id > %d ORDER BY id ASC', [$this->prefix . 'audit_log', $this->scope->id, 'form', (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'forms', PublicId::from_string($existing)->to_binary()])[0]['id']]), 'actor_user_id'));
        self::assertSame([$manager, $manager, $manager], $actors);
        // Nothing of the database leaves: no internal number, no bytes.
        self::assertDoesNotMatchRegularExpression('/"(?:id|organization_id|created_by_user_id|form_id)"/', (string) wp_json_encode($published->get_data()));

        // ADR 321 no. 2: a draft may be empty, a version may not. Each refusal has a reason of its own.
        $empty = $this->call('POST', '/forms', $manager, ['key' => 'synthetic_empty', 'title' => 'Synthetic empty', 'context' => 'event', 'draft' => ['schema_version' => 1, 'fields' => []]]);
        self::assertSame([201, [], 1], [$empty->get_status(), $empty->get_data()['draft']['fields'], $empty->get_data()['revision']]);
        $blank = $empty->get_data()['public_id'];
        self::assertError($this->call('POST', "/forms/$blank/publish", $manager, ['revision' => 1]), 422, 'draft_empty');
        // ADR 321 no. 6: a comparison fits the type of the field it reads, at any depth of a condition.
        $text = ['key' => 'note', 'type' => 'text', 'label' => 'A note', 'required' => false];
        $unfit = ['source' => 'registration', 'field' => 'note', 'operator' => 'lt', 'value' => 3];
        foreach (['at the top' => ['schema_version' => 1] + $unfit, 'inside a group' => ['schema_version' => 1, 'any' => [['source' => 'registration', 'field' => 'note', 'operator' => 'exists'], ['not' => $unfit]]]] as $where => $condition) {
            $with = ['schema_version' => 1, 'fields' => [$text, ['key' => 'more', 'type' => 'text', 'label' => 'More', 'required' => false, 'visible_when' => $condition]]];
            self::assertError($this->call('PATCH', "/forms/$blank/draft", $manager, ['revision' => 1, 'draft' => $with]), 422, 'condition_type', null, $where);
            self::assertError($this->call('POST', '/forms', $manager, ['key' => 'synthetic_unfit', 'title' => 'Synthetic unfit', 'context' => 'event', 'draft' => $with]), 422, 'condition_type', null, $where);
        }
        // For a profile field the type is known when the form is published.
        $this->kernel->get(ProfileService::class)->define($this->admin, $this->scope, ['key' => 'shirt', 'type' => 'text', 'label' => 'Shirt'], self::NOW, CorrelationId::generate());
        $profile = ['schema_version' => 1, 'fields' => [$text + ['visible_when' => ['schema_version' => 1, 'source' => 'profile', 'field' => 'shirt', 'operator' => 'gt', 'value' => 3]]]];
        self::assertSame(200, $this->call('PATCH', "/forms/$blank/draft", $manager, ['revision' => 1, 'draft' => $profile])->get_status());
        self::assertError($this->call('POST', "/forms/$blank/publish", $manager, ['revision' => 2]), 422, 'condition_type');
        self::assertSame([2, null], [$this->call('GET', "/forms/$blank", $manager)->get_data()['revision'], $this->call('GET', "/forms/$blank", $manager)->get_data()['published']]);
        // ADR 321 no. 7: a title and a label are lines somebody can read.
        self::assertError($this->call('POST', '/forms', $manager, ['key' => 'synthetic_line', 'title' => "Synthetic\u{2028}line", 'context' => 'event', 'draft' => self::DRAFT]), 422, 'form_properties');
        self::assertError($this->call('PATCH', "/forms/$blank/draft", $manager, ['revision' => 2, 'draft' => ['schema_version' => 1, 'fields' => [array_replace($text, ['label' => "A\u{0085}note"])]]]), 422, 'field_identity');
    }

    public function test_the_sentences_of_errors_are_german_on_a_german_website(): void {
        $e = $this->id($this->event());
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $anonymous = $this->call('GET', "/events/$e/settings", 0)->get_data();
        $refused = $this->call('GET', '/forms', $this->account('subscriber'))->get_data();
        $hidden = $this->call('GET', "/events/$e/settings", $this->account('subscriber'))->get_data();
        $stale = $this->call('PATCH', "/events/$e/settings", $this->admin->user_id, ['version' => 99])->get_data();
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        self::assertSame(['uop_unauthenticated', 'Diese Adresse erfordert eine Anmeldung.'], [$anonymous['code'], $anonymous['message']]);
        self::assertSame(['uop_forbidden', 'Dieses Konto ist dazu nicht berechtigt.'], [$refused['code'], $refused['message']]);
        self::assertSame(['uop_not_found', 'Unter dieser Adresse gibt es nichts.'], [$hidden['code'], $hidden['message']]);
        self::assertSame(['uop_conflict', 'Die Anfrage passt nicht zum aktuellen Stand. Es wurde nichts geändert.', 'stale_version'], [$stale['code'], $stale['message'], $stale['data']['reason']]);
    }
}
