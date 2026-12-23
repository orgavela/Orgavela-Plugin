<?php
namespace UOP\Tests\Integration;

use RuntimeException;
use Throwable;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Application\Event\EventService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, DelegationService, PersonService, RelationshipService, RepresentationService};
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{PersonReadService, ProfileReadService};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId, ValidityWindow};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{EventDirectory, Installer, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{AdminMenu, EventPostType, PersonScreen, StepNotice};

/**
 * Roadmap package 0.3-D on the booted plugin: people are entered, changed, linked to accounts, given
 * responsibilities and represented through the page "People", with WordPress roles, a second organization
 * and a real database (evaluation finding F6-02, decision D1-1 variant A, ADR 319). Synthetic data only.
 */
final class PeopleTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private PersonScreen $screen;
    private PersonReadService $reading;
    private PolicyService $policy;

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
        $this->screen = $this->kernel->get(PersonScreen::class);
        $this->reading = $this->kernel->get(PersonReadService::class);
        $this->policy = $this->kernel->get(PolicyService::class);
    }

    protected function tearDown(): void {
        wp_set_current_user(0);
        remove_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        remove_all_filters('wp_die_handler');
        remove_all_filters('wp_redirect');
        remove_all_filters('pre_determine_locale');
        remove_all_filters('query');
        unload_textdomain('uop-core', true);
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        update_option('timezone_string', '');
        Bootstrap::deactivate();
    }

    /** @return array{cost: int} The test accounts never log in; a cheap password hash keeps creating them fast. */
    public static function cheap_hash(): array {
        return ['cost' => 4];
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_p_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'p_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, string $ceiling = 'personal', ?OrgScope $scope = null, int $event = 0): int {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $scope ?? $this->scope, $id, $role, $event ? 'event' : 'organization', $event, $ceiling, self::NOW, CorrelationId::generate());
        return $id;
    }

    /** A person entered by the administrator. */
    private function person(string $name, ?OrgScope $scope = null, ?string $email = null): string {
        return $this->kernel->get(PersonService::class)->create($this->admin, $scope ?? $this->scope, $name, $email, self::NOW, CorrelationId::generate())->to_string();
    }

    /** A person with an account, both set up by the administrator. */
    private function linked(string $name, string $role = 'uop_participant'): array {
        $person = $this->person($name);
        $account = $this->account($role);
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($person), $account, self::NOW, CorrelationId::generate());
        return [$person, $account];
    }

    /** An event of an organization, set up by the administrator. */
    private function event(?OrgScope $scope = null): int {
        $post = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic camp ' . bin2hex(random_bytes(3)), 'post_status' => 'draft'], true);
        self::assertIsInt($post);
        $this->kernel->get(EventService::class)->configure($this->admin, $scope ?? $this->scope, $post, 'UTC', self::NOW, CorrelationId::generate());
        return $post;
    }

    /** One step of the page as an account. @return array{notice: string, person: string} */
    private function step(int $account, string $person, string $step, array $more = []): array {
        return $this->screen->process($account, ['person' => $person, 'step' => $step] + array_map('strval', $more));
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
    private function send(int $account, string $person, array $fields, ?string $nonce = null, array $query = [], string $method = 'POST'): string {
        $get = fn(string $class): object => $this->kernel->get($class);
        $screen = new PersonScreen($get(PersonReadService::class), $get(PersonService::class), $get(AccountLinkService::class), $get(AssignmentService::class), $get(RepresentationService::class), $get(RelationshipService::class), $get(DelegationService::class), $get(EventDirectory::class), $get(Clock::class));
        wp_set_current_user($account);
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = array_map('strval', $query);
        $_POST = wp_slash(['person' => $person, '_wpnonce' => $nonce ?? wp_create_nonce(PersonScreen::ACTION . '_' . $person)] + $fields);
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

    /** The page as an account sees it. */
    private function page(int $account, array $query = []): string {
        wp_set_current_user($account);
        $_GET = array_map('strval', $query);
        // A notice counts only with its seal; the helper gives it the one the page itself would have written.
        if (isset($_GET['uop_notice']) && !isset($_GET['uop_told'])) $_GET['uop_told'] = StepNotice::seal(PersonScreen::PAGE, sanitize_key($_GET['uop_notice']), $_GET);
        ob_start();
        try { $this->screen->render(); } finally { $html = (string) ob_get_clean(); $_GET = []; wp_set_current_user(0); }
        return $html;
    }

    /** @return list<array{actor: int, object: int, data: array<string, mixed>}> */
    private function audit(string $action, ?int $actor = null): array {
        $rows = $this->db->rows('SELECT actor_user_id, object_type, object_id, data_json FROM %i WHERE organization_id = %d AND action = %s ORDER BY id ASC', [$this->prefix . 'audit_log', $this->scope->id, $action]);
        $rows = array_map(static fn(array $row): array => ['actor' => (int) $row['actor_user_id'], 'object' => (int) $row['object_id'], 'data' => (array) json_decode((string) $row['data_json'], true)], $rows);
        return array_values(array_filter($rows, static fn(array $row): bool => null === $actor || $actor === $row['actor']));
    }

    /** @return array<string, mixed> The stored row of a person. */
    private function row(string $person, ?OrgScope $scope = null): array {
        return (array) $this->kernel->get(PersonRepository::class)->find($scope ?? $this->scope, PublicId::from_string($person));
    }

    /** Everything a refused step may not change. */
    private function state(): string {
        global $wpdb;
        $state = [];
        foreach (['persons', 'relationships', 'delegations', 'actor_assignments', 'audit_log', 'domain_events'] as $table) {
            $state[$table] = $this->db->rows('SELECT * FROM %i ORDER BY id ASC', [$this->prefix . $table]);
        }
        $state['roles'] = $this->db->rows('SELECT user_id, meta_value FROM %i WHERE meta_key = %s ORDER BY user_id ASC', [$wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities']);
        return md5(serialize($state));
    }

    private function allowed(int $account, string $action, PolicyObject $object): string {
        return $this->policy->can(new Actor($account), $action, $object)->reason;
    }

    private function person_object(string $person): PolicyObject {
        return new PolicyObject($this->scope->id, 'person', (int) $this->row($person)['id']);
    }

    /**
     * The check of the roadmap for 0.3.0, as far as it concerns people: an org manager who is no administrator of
     * the website enters two adults and a child, links accounts, sets up who represents the child and gives a
     * responsibility for one event. A viewer sees all of it and changes nothing.
     */
    public function test_an_org_manager_sets_up_a_family_and_a_colleague(): void {
        $manager = $this->responsible('org_manager', 'medical');
        self::assertFalse(user_can($manager, 'manage_options'), 'The org manager is no administrator of the website.');
        $viewer = $this->responsible('viewer');
        $mother_account = $this->account('uop_participant');
        $colleague_account = $this->account('uop_staff');
        $camp = $this->event();
        $elsewhere = $this->event();

        $ids = [];
        foreach (['mother' => ['Synthetic Mother', 'mother@example.invalid'], 'colleague' => ['Synthetic Colleague', ''], 'child' => ['Synthetic Child', '']] as $key => [$name, $email]) {
            $answer = $this->step($manager, '', 'create', ['name' => $name, 'email' => $email]);
            self::assertSame('created', $answer['notice']);
            $ids[$key] = $answer['person'];
            $row = $this->row($answer['person']);
            self::assertSame([$name, '' === $email ? null : $email, null, 'active', 1], [$row['display_name'], $row['primary_email'], $row['wp_user_id'], $row['status'], (int) $row['version']]);
        }
        // An address alone links nothing: the mother has the address of no account, and no account became hers.
        self::assertNull($this->row($ids['mother'])['wp_user_id']);

        // Accounts are named exactly, by login name or by address.
        self::assertSame('linked', $this->step($manager, $ids['mother'], 'link', ['account' => get_userdata($mother_account)->user_login])['notice']);
        self::assertSame('linked', $this->step($manager, $ids['colleague'], 'link', ['account' => get_userdata($colleague_account)->user_email])['notice']);
        self::assertSame($mother_account, (int) $this->row($ids['mother'])['wp_user_id']);
        self::assertSame($colleague_account, (int) $this->row($ids['colleague'])['wp_user_id']);

        // Before the representation the mother reaches only herself.
        self::assertSame('ALLOW_SELF', $this->allowed($mother_account, 'person.view', $this->person_object($ids['mother'])));
        self::assertSame('DENY_DELEGATION', $this->allowed($mother_account, 'registration.create', $this->person_object($ids['child'])));
        self::assertSame(['notice' => 'represented', 'person' => $ids['child']], $this->step($manager, $ids['child'], 'represent', ['representative' => $ids['mother'], 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_edit']));
        self::assertSame('ALLOW_DELEGATION', $this->allowed($mother_account, 'registration.create', $this->person_object($ids['child'])));
        self::assertSame('ALLOW_DELEGATION', $this->allowed($mother_account, 'person.edit', $this->person_object($ids['child'])));
        self::assertSame('DENY_DELEGATION', $this->allowed($mother_account, 'registration.create', $this->person_object($ids['colleague'])), 'The delegation is for the child alone.');
        self::assertSame('DENY_OBJECT_SCOPE', $this->allowed($colleague_account, 'registration.create', $this->person_object($ids['child'])), 'The role of WordPress alone reaches nobody.');

        // A responsibility for one event reaches that event and no other.
        $event_object = static fn(int $scope, int $post): PolicyObject => new PolicyObject($scope, 'event', $post, null, $post);
        self::assertSame('DENY_OBJECT_SCOPE', $this->allowed($colleague_account, 'registration.view', $event_object($this->scope->id, $camp)));
        self::assertSame(['notice' => 'assigned', 'person' => $ids['colleague']], $this->step($manager, $ids['colleague'], 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'personal', 'until' => '']));
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $this->allowed($colleague_account, 'registration.view', $event_object($this->scope->id, $camp)));
        self::assertSame('DENY_OBJECT_SCOPE', $this->allowed($colleague_account, 'registration.view', $event_object($this->scope->id, $elsewhere)));
        self::assertFalse($this->reading->may_list(new Actor($colleague_account), $this->scope), 'The list of people is not for a responsibility for one event (comes with 0.6-A).');

        // Every step is in the log under the account of the manager, and every one left an event to deliver.
        foreach (['person.created' => 3, 'person.account_linked' => 2, 'relationship.created' => 1, 'delegation.granted' => 2, 'assignment.granted' => 1] as $action => $count) {
            self::assertCount($count, $this->audit($action, $manager), $action);
        }
        $events = array_count_values(array_column($this->db->rows('SELECT event_name FROM %i WHERE organization_id = %d', [$this->prefix . 'domain_events', $this->scope->id]), 'event_name'));
        self::assertSame([3, 2, 1, 2], [$events['person.created'], $events['person.account_linked'], $events['relationship.created'], $events['delegation.granted']]);
        self::assertSame(['guardian_of'], array_column(array_column($this->audit('relationship.created', $manager), 'data'), 'relationship_type'));
        self::assertSame(['profile_edit', 'registration_manage'], (static function (array $sets): array { sort($sets); return $sets; })(array_column(array_column($this->audit('delegation.granted', $manager), 'data'), 'permission_set')));
        // No name, no address and no login name in the log.
        $log = json_encode($this->db->rows('SELECT data_json FROM %i', [$this->prefix . 'audit_log']));
        foreach (['Synthetic', 'example.invalid', get_userdata($mother_account)->user_login] as $content) self::assertStringNotContainsString($content, (string) $log);

        // The plugin gave no role of WordPress and took none.
        self::assertSame(['uop_participant'], get_userdata($mother_account)->roles);
        self::assertSame(['uop_staff'], get_userdata($colleague_account)->roles);

        // The page of the child for the manager: who represents it, and the forms to change that.
        $html = $this->page($manager, ['person' => $ids['child']]);
        foreach (['<h1>People</h1>', '<h2>Synthetic Child</h2>', 'This person has no account.', 'The person named is parent or guardian of this person.', '>Synthetic Mother</a>', 'Register the person for events and manage these registrations', 'Change the profile of the person',
            'Parent or guardian', 'name="step" value="update"', 'name="step" value="link"', 'uop_ask=end&#038;relationship=', 'uop_ask=revoke&#038;delegation=', 'name="step" value="represent"', 'name="version" value="1"',
            '<label for="uop-person-name">Full name</label>', '<label for="uop-person-account">Login name or e-mail address of the account</label>', '<label for="uop-represent-person">Person who represents</label>',
            'A responsibility is given to an account. Link an account first.', 'aria-label="End the relationship with Synthetic Mother: The person named is parent or guardian of this person."'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        // What takes something away is a question first (ADR 322 no. 4): the page itself has no form for it.
        foreach (['end', 'revoke', 'unlink', 'unassign'] as $step) self::assertStringNotContainsString('name="step" value="' . $step . '"', $html, $step);
        self::assertStringNotContainsString('id="uop-ask"', $html);
        // The colleague and the mother have accounts and can represent; the child itself is not offered.
        self::assertSame(1, preg_match('/<select id="uop-represent-person"[^>]*>(.*?)<\/select>/s', $html, $choice));
        self::assertStringContainsString('>Synthetic Colleague (account “' . get_userdata($colleague_account)->user_login . '”)</option>', $choice[1]);
        self::assertStringContainsString('>Synthetic Mother (account “' . get_userdata($mother_account)->user_login . '”)</option>', $choice[1]);
        self::assertStringNotContainsString('Synthetic Child', $choice[1]);
        self::assertStringNotContainsString('name="step" value="assign"', $html, 'No responsibility without an account.');
        $this->assert_well_formed($html, $manager, $ids['child']);
        // The page of the colleague: the account by name, the responsibility for the camp, and that the role of WordPress is there.
        $html = $this->page($manager, ['person' => $ids['colleague']]);
        foreach (['This person is linked to the WordPress account “' . get_userdata($colleague_account)->user_login . '”.', '<th scope="row">Staff</th>', get_the_title($camp), 'uop_ask=unassign&#038;role=staff&#038;scope=' . $camp . '#uop-ask"', 'name="step" value="assign"', 'uop_ask=unlink#uop-ask" aria-describedby="uop-unlink-help"',
            '<option value="' . $camp . '">', '<option value="' . $elsewhere . '">', '<option value="0">Whole organization</option>', '<label for="uop-assign-until">Last day</label>'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        $this->assert_well_formed($html, $manager, $ids['colleague']);
        // The page of the mother: whom she acts for.
        $html = $this->page($manager, ['person' => $ids['mother']]);
        foreach (['This person is parent or guardian of the person named.', '<h4>This person acts for</h4>', '>Synthetic Child</a>', 'value="mother@example.invalid"'] as $expected) self::assertStringContainsString($expected, $html);
        $this->assert_well_formed($html, $manager, $ids['mother']);

        // The viewer sees the list and every person, and gets no form that changes anything.
        $list = $this->page($viewer);
        foreach (['Synthetic Child', 'Synthetic Colleague', 'Synthetic Mother', 'mother@example.invalid', '<label for="uop-people-search">Search by name</label>'] as $expected) self::assertStringContainsString($expected, $list);
        self::assertStringNotContainsString('method="post"', $list);
        self::assertStringNotContainsString('Add a person', $list);
        self::assertLessThan(strpos($list, 'Synthetic Colleague'), strpos($list, 'Synthetic Child'), 'The list is in the order of the names.');
        self::assertLessThan(strpos($list, 'Synthetic Mother'), strpos($list, 'Synthetic Colleague'));
        $before = $this->state();
        foreach ($ids as $key => $id) {
            $html = $this->page($viewer, ['person' => $id]);
            self::assertStringContainsString('<h2>' . $this->row($id)['display_name'] . '</h2>', $html);
            self::assertStringNotContainsString('method="post"', $html, 'A form for the viewer at ' . $key);
            self::assertStringNotContainsString('_wpnonce', $html);
            self::assertStringNotContainsString(get_userdata($mother_account)->user_login, $html, 'The login name of an account is for who links or assigns.');
            self::assertStringNotContainsString(get_userdata($colleague_account)->user_login, $html);
            self::assertStringNotContainsString('<h3>Responsibilities</h3>', $html);
            foreach ([['update', ['version' => 1, 'name' => 'Changed', 'email' => '']], ['link', ['account' => get_userdata($mother_account)->user_login]], ['unlink', []], ['assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'public']],
                ['unassign', ['role' => 'staff', 'scope' => $camp]], ['represent', ['representative' => $ids['mother'], 'type' => 'guardian_of', 'permissions' => 'profile_view']]] as [$step, $fields]) {
                self::assertSame(['notice' => 'denied', 'person' => $id], $this->step($viewer, $id, $step, $fields), $step . ' as the viewer at ' . $key);
            }
        }
        $relationship = $this->reading->person(new Actor($viewer), $this->scope, PublicId::from_string($ids['child']))['relationships'][0]['public_id'];
        $delegation = $this->reading->person(new Actor($viewer), $this->scope, PublicId::from_string($ids['child']))['delegations'][0]['public_id'];
        // The services do not tell a refusal from something that is over already.
        self::assertSame('gone', $this->step($viewer, $ids['child'], 'end', ['relationship' => $relationship])['notice']);
        self::assertSame('gone', $this->step($viewer, $ids['child'], 'revoke', ['delegation' => $delegation])['notice']);
        self::assertSame(['notice' => 'denied', 'person' => ''], $this->step($viewer, '', 'create', ['name' => 'Synthetic Fourth', 'email' => '']));
        self::assertSame($before, $this->state(), 'The viewer changed something.');

        // The mother has no right of WordPress for the page; the service still shows her the child and herself, and nothing else.
        $as_mother = new Actor($mother_account);
        self::assertFalse(user_can($mother_account, 'uop_view_people'));
        self::assertSame('Synthetic Child', $this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['child']))['name']);
        self::assertNull($this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['child']))['relationships']);
        self::assertSame(['edit' => false, 'link' => false, 'unlink' => false, 'delegate' => false, 'represent' => false, 'revoke' => false, 'assign' => false], $this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['child']))['may']);
        self::assertNull($this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['colleague'])));
        self::assertSame('denied', $this->step($mother_account, $ids['child'], 'update', ['version' => 1, 'name' => 'Renamed', 'email' => ''])['notice'], 'Name and address are entered by the organization.');
        self::assertSame('unavailable', $this->step($mother_account, $ids['colleague'], 'update', ['version' => 1, 'name' => 'Renamed', 'email' => ''])['notice']);
        self::assertSame($before, $this->state());
    }

    /** The page of a person with the question before a step that takes something away, as its button opens it. */
    private function asked(int $account, string $person, string $step, array $named = []): string {
        return $this->page($account, ['person' => $person, 'uop_ask' => $step] + $named);
    }

    /** Every form of a page is signed for this person, no id occurs twice, and every field has a label. */
    private function assert_well_formed(string $html, int $account, string $person): void {
        wp_set_current_user($account);
        $signature = 'name="_wpnonce" value="' . wp_create_nonce(PersonScreen::ACTION . '_' . $person) . '"';
        wp_set_current_user(0);
        self::assertGreaterThan(0, substr_count($html, 'method="post"'));
        self::assertSame(substr_count($html, 'method="post"'), substr_count($html, $signature), 'A form without the signature for this person.');
        self::assertSame(substr_count($html, 'method="post"'), substr_count($html, 'name="person" value="' . $person . '"') - substr_count($html, 'method="get"'));
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        self::assertSame(array_unique($ids[1]), $ids[1], 'No id twice on the page.');
        preg_match_all('/<(?:input|select)[^>]*\bid="([^"]+)"/', $html, $fields);
        foreach ($fields[1] as $id) self::assertStringContainsString('<label for="' . $id . '"', $html, $id);
        preg_match_all('/aria-describedby="([^"]+)"/', $html, $described);
        foreach ($described[1] as $id) self::assertStringContainsString('id="' . $id . '"', $html, $id);
        self::assertStringNotContainsString('<script', $html);
        self::assertSame(substr_count($html, '<form '), substr_count($html, '</form>'));
        self::assertSame(substr_count($html, '<table'), substr_count($html, '</table>'));
    }

    /** Name and address: who worked from an old state is told first, saving the same again changes nothing, and what is refused stays out. */
    public function test_name_and_address_of_a_person(): void {
        $manager = $this->responsible('org_manager');
        $staff = $this->responsible('staff');
        $person = $this->person('Synthetic Person', null, 'person@example.invalid');
        $people = $this->kernel->get(PersonService::class);
        $before = $this->state();
        self::assertSame('unchanged', $this->step($staff, $person, 'update', ['version' => 1, 'name' => 'Synthetic Person', 'email' => 'person@example.invalid'])['notice']);
        self::assertSame('stale', $this->step($staff, $person, 'update', ['version' => 2, 'name' => '', 'email' => 'no address'])['notice'], 'The old state is named before anything about the content.');
        self::assertSame('name', $this->step($staff, $person, 'update', ['version' => 1, 'name' => '', 'email' => ''])['notice']);
        self::assertSame('name', $this->step($staff, $person, 'update', ['version' => 1, 'name' => str_repeat('n', 192), 'email' => ''])['notice']);
        self::assertSame('email', $this->step($staff, $person, 'update', ['version' => 1, 'name' => 'Synthetic Person', 'email' => 'no address'])['notice']);
        self::assertSame('email', $this->step($staff, $person, 'update', ['version' => 1, 'name' => 'Synthetic Person', 'email' => str_repeat('a', 250) . '@example.invalid'])['notice']);
        self::assertSame('name', $this->step($staff, '', 'create', ['name' => '   ', 'email' => ''])['notice']);
        self::assertSame('email', $this->step($staff, '', 'create', ['name' => 'Synthetic New', 'email' => 'no address'])['notice']);
        self::assertSame($before, $this->state());

        self::assertSame('saved', $this->step($staff, $person, 'update', ['version' => 1, 'name' => 'Synthetic Renamed', 'email' => ''])['notice']);
        self::assertSame(['Synthetic Renamed', null, 2], [$this->row($person)['display_name'], $this->row($person)['primary_email'], (int) $this->row($person)['version']], 'An address taken out is no address, not an empty text.');
        self::assertSame([['actor' => $staff, 'object' => (int) $this->row($person)['id'], 'data' => ['version' => 2]]], $this->audit('person.updated'));
        self::assertSame('stale', $this->step($manager, $person, 'update', ['version' => 1, 'name' => 'Synthetic Second', 'email' => ''])['notice'], 'The second of two who started from the same state.');
        self::assertSame('saved', $this->step($manager, $person, 'update', ['version' => 2, 'name' => str_repeat('ü', 191), 'email' => 'new@example.invalid'])['notice']);
        self::assertSame([str_repeat('ü', 191), 'new@example.invalid', 3], [$this->row($person)['display_name'], $this->row($person)['primary_email'], (int) $this->row($person)['version']]);
        self::assertCount(2, $this->audit('person.updated'));
        self::assertSame(2, (int) $this->db->rows('SELECT COUNT(1) AS n FROM %i WHERE event_name = %s', [$this->prefix . 'domain_events', 'person.updated'])[0]['n']);

        // The service says the same without the page, and says what it is.
        $answer = static function (callable $call): string {
            try { $result = $call(); } catch (Throwable $error) { return $error::class . ': ' . $error->getMessage(); }
            return var_export($result, true);
        };
        $uuid = PublicId::from_string($person);
        self::assertSame('false', $answer(fn() => $people->update(new Actor($manager), $this->scope, $uuid, 3, str_repeat('ü', 191), 'new@example.invalid', self::NOW, CorrelationId::generate())));
        self::assertSame(ConflictException::class . ': Stale person version.', $answer(fn() => $people->update(new Actor($manager), $this->scope, $uuid, 2, 'Synthetic Third', null, self::NOW, CorrelationId::generate())));
        self::assertSame(RuntimeException::class . ': Person unavailable.', $answer(fn() => $people->update(new Actor($manager), $this->scope, PublicId::generate(), 1, 'Synthetic Third', null, self::NOW, CorrelationId::generate())));
        self::assertSame(AccessDeniedException::class . ': Person access denied.', $answer(fn() => $people->update(new Actor($this->account('subscriber')), $this->scope, PublicId::generate(), 1, 'Synthetic Third', null, self::NOW, CorrelationId::generate())));

        // ADR 315 no. 15: a manager who is a person of the organization does not change the own name; a second manager does.
        [$own] = [$this->person('Synthetic Manager')];
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $manager, self::NOW, CorrelationId::generate());
        self::assertSame('denied', $this->step($manager, $own, 'update', ['version' => 2, 'name' => 'Synthetic Self', 'email' => ''])['notice']);
        self::assertStringNotContainsString('name="step" value="update"', $this->page($manager, ['person' => $own]));
        self::assertStringContainsString('Synthetic Manager', $this->page($manager, ['person' => $own]));
        self::assertSame('saved', $this->step($staff, $own, 'update', ['version' => 2, 'name' => 'Synthetic Manager Renamed', 'email' => ''])['notice']);

        // A right withdrawn between the page and the change counts: the service asks again when it holds the row.
        $second = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $filter = function (string $sql) use (&$filter, $second, $staff): string {
            if (str_contains($sql, 'FOR UPDATE')) {
                remove_filter('query', $filter);
                self::assertSame(1, $second->query($second->prepare("UPDATE {$this->prefix}actor_assignments SET status = 'revoked' WHERE user_id = %d", $staff)));
            }
            return $sql;
        };
        add_filter('query', $filter);
        $before = $this->row($person);
        self::assertSame(['notice' => 'denied', 'person' => $person], $this->step($staff, $person, 'update', ['version' => 3, 'name' => 'Synthetic Late', 'email' => '']));
        self::assertFalse(has_filter('query', $filter), 'The right was withdrawn on the way.');
        self::assertSame($before, $this->row($person));
        self::assertSame(['notice' => 'unavailable', 'person' => ''], $this->step($staff, $person, 'update', ['version' => 3, 'name' => 'Synthetic Late', 'email' => '']));
    }

    /** Linking and unlinking an account. */
    public function test_the_account_of_a_person(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $staff = $this->responsible('staff');
        $person = $this->person('Synthetic Person');
        $account = $this->account('uop_participant');
        $login = get_userdata($account)->user_login;
        [$taken, $taken_account] = $this->linked('Synthetic Taken');
        $before = $this->state();
        self::assertSame('account', $this->step($manager, $person, 'link', ['account' => 'uop-nobody'])['notice']);
        self::assertSame('account', $this->step($manager, $person, 'link', ['account' => ''])['notice']);
        self::assertSame('account', $this->step($manager, $person, 'link', ['account' => 'nobody@example.invalid'])['notice']);
        self::assertSame('account', $this->step($manager, $person, 'link', ['account' => (string) $account])['notice'], 'The number of an account is no name of it.');
        self::assertSame('own_account', $this->step($manager, $person, 'link', ['account' => get_userdata($manager)->user_login])['notice']);
        self::assertSame('account_taken', $this->step($manager, $person, 'link', ['account' => get_userdata($taken_account)->user_login])['notice']);
        self::assertSame('linked_already', $this->step($manager, $taken, 'link', ['account' => $login])['notice']);
        // Who may not link learns nothing about accounts: the answer is the same for one that exists and one that does not.
        self::assertSame('denied', $this->step($staff, $person, 'link', ['account' => $login])['notice']);
        self::assertSame('denied', $this->step($staff, $person, 'link', ['account' => 'uop-nobody'])['notice']);
        self::assertSame('denied', $this->step($staff, $taken, 'unlink')['notice']);
        self::assertSame('no_account', $this->step($manager, $person, 'unlink')['notice']);
        self::assertSame($before, $this->state());

        self::assertSame('linked', $this->step($manager, $person, 'link', ['account' => $login])['notice']);
        self::assertSame([$account, 2], [(int) $this->row($person)['wp_user_id'], (int) $this->row($person)['version']]);
        self::assertSame('ALLOW_SELF', $this->allowed($account, 'person.view', $this->person_object($person)));
        // The administrator of the website links the own account; nobody else does.
        $own = $this->person('Synthetic Administrator');
        self::assertSame('linked', $this->step($this->admin->user_id, $own, 'link', ['account' => get_userdata($this->admin->user_id)->user_login])['notice']);

        // The person represents a child; the account also holds a delegation that names no relationship, and a responsibility.
        $child = $this->person('Synthetic Child');
        $ward = $this->person('Synthetic Ward');
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $person, 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_edit'])['notice']);
        $plain = $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $account, PublicId::from_string($ward), 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $account, 'viewer', 'organization', 0, 'personal', self::NOW, CorrelationId::generate());
        self::assertSame('ALLOW_DELEGATION', $this->allowed($account, 'registration.create', $this->person_object($child)));

        // A responsibility is shown and withdrawn on the page of the person: while the account has one, the link stays (ADR 319, number 4).
        $held = $this->state();
        self::assertSame(['notice' => 'has_assignments', 'person' => $person], $this->step($manager, $person, 'unlink'));
        self::assertSame($held, $this->state());
        self::assertSame('The account still has responsibilities.', (function () use ($manager, $person): string {
            try { $this->kernel->get(AccountLinkService::class)->unlink(new Actor($manager), $this->scope, PublicId::from_string($person), self::NOW, CorrelationId::generate()); } catch (\Throwable $e) { return $e->getMessage(); }
            return 'done';
        })());
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => 0])['notice']);
        self::assertSame(['notice' => 'unlinked', 'person' => $person], $this->step($manager, $person, 'unlink'));
        self::assertSame([null, 3], [$this->row($person)['wp_user_id'], (int) $this->row($person)['version']]);
        // What the account held because this person is the guardian went with the link; the rest was given to the account and stays.
        self::assertSame('DENY_DELEGATION', $this->allowed($account, 'registration.create', $this->person_object($child)));
        self::assertSame('DENY_DELEGATION', $this->allowed($account, 'person.edit', $this->person_object($child)));
        self::assertSame('ALLOW_DELEGATION', $this->allowed($account, 'person.view', $this->person_object($ward)));
        self::assertSame(['active'], array_column($this->db->rows('SELECT status FROM %i WHERE public_id = %b', [$this->prefix . 'delegations', $plain->to_binary()]), 'status'));
        self::assertSame(['revoked'], array_column($this->db->rows('SELECT status FROM %i WHERE user_id = %d', [$this->prefix . 'actor_assignments', $account]), 'status'));
        self::assertSame([['reason_code' => 'account_unlinked', 'target_user_id' => $account], ['reason_code' => 'account_unlinked', 'target_user_id' => $account]], array_column($this->audit('delegation.revoked', $manager), 'data'));
        self::assertSame([['target_user_id' => $account]], array_column($this->audit('person.account_unlinked', $manager), 'data'));
        self::assertNotFalse(get_userdata($account), 'The account stays.');
        // The relationship is a fact about two people and stays; with a new account the representation is set up again.
        $card = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child));
        self::assertCount(1, $card['relationships']);
        self::assertSame([], $card['delegations']);
        self::assertSame('representative', $this->step($manager, $child, 'represent', ['representative' => $person, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        $next = $this->account('uop_participant');
        self::assertSame('linked', $this->step($manager, $person, 'link', ['account' => get_userdata($next)->user_login])['notice']);
        self::assertSame('DENY_DELEGATION', $this->allowed($next, 'registration.create', $this->person_object($child)), 'The new account inherits nothing.');
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $person, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame('ALLOW_DELEGATION', $this->allowed($next, 'registration.create', $this->person_object($child)));
        self::assertCount(1, $this->audit('relationship.created'), 'The relationship was there already; it is not entered a second time.');
    }

    /** Responsibilities: role, scope, ceiling and last day, and what the page says about the role of WordPress. */
    public function test_the_responsibilities_of_an_account(): void {
        update_option('timezone_string', 'Europe/Berlin');
        $manager = $this->responsible('org_manager', 'medical');
        $limited = $this->responsible('org_manager', 'personal');
        [$person, $account] = $this->linked('Synthetic Colleague', 'subscriber');
        $without = $this->person('Synthetic Without');
        $camp = $this->event();
        $foreign = $this->event($this->other);
        $stored = fn(): array => $this->db->rows('SELECT role_key, scope_type, scope_id, sensitivity_ceiling, status, valid_from, valid_to FROM %i WHERE organization_id = %d AND user_id = %d ORDER BY id ASC', [$this->prefix . 'actor_assignments', $this->scope->id, $account]);
        $before = $this->state();
        foreach ([
            'no_account' => [$manager, $without, ['role' => 'staff', 'scope' => 0, 'ceiling' => 'personal']],
            'ceiling_role' => [$manager, $person, ['role' => 'staff', 'scope' => 0, 'ceiling' => 'sensitive']],
            'ceiling' => [$limited, $person, ['role' => 'event_manager', 'scope' => 0, 'ceiling' => 'sensitive']],
            'event' => [$manager, $person, ['role' => 'staff', 'scope' => $foreign, 'ceiling' => 'personal']],
            'denied' => [$manager, $person, ['role' => 'owner', 'scope' => 0, 'ceiling' => 'personal']],
            'gone' => [$manager, $person, ['role' => 'staff', 'scope' => 0], 'unassign'],
        ] as $notice => $case) {
            self::assertSame(['notice' => $notice, 'person' => $case[1]], $this->step($case[0], $case[1], $case[3] ?? 'assign', $case[2]), $notice);
            self::assertSame($before, $this->state(), 'Something was changed at: ' . $notice);
        }
        foreach (['2020-01-01', '2031-02-30', 'tomorrow', '2031-1-1', gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS)] as $day) {
            self::assertSame('until', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'personal', 'until' => $day])['notice'], $day);
            self::assertSame($before, $this->state(), 'Something was changed at the day: ' . $day);
        }
        // A level that does not exist is above every level anybody holds.
        self::assertSame('ceiling', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'secret'])['notice']);
        self::assertSame('ceiling', $this->step($manager, $person, 'assign', ['role' => 'org_manager', 'scope' => 0, 'ceiling' => ''])['notice']);
        self::assertSame($before, $this->state(), 'A level that does not exist changed something.');
        // Nobody gives the own account a responsibility.
        $own = $this->person('Synthetic Manager');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $manager, self::NOW, CorrelationId::generate());
        $before = $this->state();
        self::assertSame('own_account', $this->step($manager, $own, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'public'])['notice']);
        self::assertSame($before, $this->state());

        // The last day is a day of the website: the responsibility ends when that day ends there.
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'personal', 'until' => '2031-01-15'])['notice']);
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'internal', 'until' => '2031-07-15'])['notice']);
        self::assertSame([
            ['role_key' => 'staff', 'scope_type' => 'event', 'scope_id' => (string) $camp, 'sensitivity_ceiling' => 'personal', 'status' => 'active', 'valid_from' => null, 'valid_to' => '2031-01-15 23:00:00'],
            ['role_key' => 'viewer', 'scope_type' => 'organization', 'scope_id' => '0', 'sensitivity_ceiling' => 'internal', 'status' => 'active', 'valid_from' => null, 'valid_to' => '2031-07-15 22:00:00'],
        ], $stored());
        // The account got the roles of WordPress with its responsibilities (ADR 322 no. 3): they work at once, and the role it had stays.
        self::assertSame(['subscriber', 'uop_staff', 'uop_viewer'], array_values(get_userdata($account)->roles));
        $html = $this->page($manager, ['person' => $person]);
        self::assertStringNotContainsString('The account lacks the role', $html);
        self::assertStringNotContainsString('Role in WordPress', $html);
        self::assertStringContainsString(wp_date((string) get_option('date_format'), strtotime('2031-01-15 12:00:00 UTC')), $html);
        // Something else on the website takes the roles away: the responsibilities have no effect, and the page says so and how to mend it.
        foreach (['uop_staff', 'uop_viewer'] as $taken) (new \WP_User($account))->remove_role($taken);
        self::assertSame('DENY_CAPABILITY', $this->policy->can(new Actor($account), 'person.view', new PolicyObject($this->scope->id, 'organization', $this->scope->id))->reason);
        $html = $this->page($manager, ['person' => $person]);
        self::assertSame(2, substr_count($html, 'so this responsibility has no effect at the moment. Give the responsibility once more; that sets the role again.'));
        self::assertStringContainsString('The account lacks the role “UOP Staff” in WordPress', $html);
        self::assertStringContainsString('The account lacks the role “UOP Viewer” in WordPress', $html);
        // Giving one of them once more sets every role the account has a responsibility for.
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'internal', 'until' => '2031-07-15'])['notice']);
        self::assertSame(['subscriber', 'uop_staff', 'uop_viewer'], array_values(get_userdata($account)->roles));
        self::assertStringNotContainsString('The account lacks the role', $this->page($manager, ['person' => $person]));
        self::assertTrue($this->reading->may_list(new Actor($account), $this->scope));
        self::assertFalse($this->reading->people(new Actor($account), $this->scope)['names'], 'Up to "internal": the list comes without names.');
        // The manager with the lower ceiling is offered no level above the own one.
        self::assertSame(['public', 'internal', 'personal', 'sensitive', 'medical'], $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($person))['ceilings']);
        self::assertSame(['public', 'internal', 'personal'], $this->reading->person(new Actor($limited), $this->scope, PublicId::from_string($person))['ceilings']);
        self::assertStringNotContainsString('<option value="sensitive"', $this->page($limited, ['person' => $person]));
        self::assertStringContainsString('<option value="medical"', $this->page($manager, ['person' => $person]));

        // Giving the same role for the same scope again replaces what was given: one row, new ceiling, no last day.
        self::assertSame('assigned', $this->step($limited, $person, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'personal', 'until' => ''])['notice']);
        self::assertSame(['personal', null], [$stored()[1]['sensitivity_ceiling'], $stored()[1]['valid_to']]);
        self::assertCount(2, $stored());
        self::assertSame('internal', $this->audit('assignment.granted', $limited)[0]['data']['previous_ceiling']);
        self::assertTrue($this->reading->people(new Actor($account), $this->scope)['names']);

        // Withdrawing: by what the responsibility says. The second time it is gone.
        // The page asks first, about what it reads itself: the address only names role and scope.
        $html = $this->asked($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp]);
        foreach (['<div id="uop-ask" class="notice notice-warning inline" role="group" aria-labelledby="uop-ask-title" tabindex="-1">', '<h3 id="uop-ask-title" style="font-size:1em;margin:0.7em 0;">Withdraw the responsibility Staff for ' . esc_html(get_the_title($camp)) . '?</h3>',
            'With its last responsibility as Staff the account also loses the role of that name in WordPress. Nothing has been changed yet.', 'name="step" value="unassign"', '<input type="hidden" name="role" value="staff"><input type="hidden" name="scope" value="' . $camp . '">',
            '>Yes, withdraw</button>', '<a class="button" href="' . esc_url(PersonScreen::url($person)) . '">Cancel</a>'] as $expected) self::assertStringContainsString($expected, $html);
        $this->assert_well_formed($html, $manager, $person);
        foreach ([['role' => 'viewer', 'scope' => $camp], ['role' => 'staff', 'scope' => 0], ['role' => 'staff'], ['role' => 'owner', 'scope' => $camp], []] as $named) {
            $html = $this->asked($manager, $person, 'unassign', $named);
            self::assertStringContainsString('<div class="notice notice-error inline" role="alert"><p>This does not exist any more. Nothing was changed.</p></div>', $html, json_encode($named));
            self::assertStringNotContainsString('name="step" value="unassign"', $html);
        }
        foreach (['assign', 'update', 'link', 'create', 'anything'] as $step) self::assertStringNotContainsString('id="uop-ask"', $this->asked($manager, $person, $step, ['role' => 'staff', 'scope' => $camp]), $step);
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp])['notice']);
        self::assertSame(['revoked', 'active'], array_column($stored(), 'status'));
        self::assertSame(['subscriber', 'uop_viewer'], array_values(get_userdata($account)->roles), 'The role goes with the last responsibility of its kind.');
        self::assertStringContainsString('This does not exist any more.', $this->asked($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp]), 'The question about what was withdrawn in the meantime.');
        self::assertSame('gone', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp])['notice']);
        self::assertSame('gone', $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => $camp])['notice'], 'The viewer role is for the organization, not for the camp.');
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => 0])['notice']);
        self::assertSame(['revoked', 'revoked'], array_column($stored(), 'status'));
        self::assertSame(['subscriber'], array_values(get_userdata($account)->roles));
        self::assertCount(2, $this->audit('assignment.revoked', $manager));
        self::assertFalse($this->reading->may_list(new Actor($account), $this->scope));
        self::assertStringContainsString('The account of this person has no responsibility.', $this->page($manager, ['person' => $person]));
    }

    /**
     * Second review of 0.3-D, R-13: a responsibility that has not begun says from when it holds. The role of
     * WordPress comes with its first day (ADR 322 no. 3), so nothing is reported as missing before it.
     */
    public function test_a_responsibility_that_has_not_begun_says_when_it_begins(): void {
        $manager = $this->responsible('org_manager', 'medical');
        [$person, $account] = $this->linked('Synthetic Colleague', 'subscriber');
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $account, 'staff', 'organization', 0, 'personal', self::NOW, CorrelationId::generate(), ValidityWindow::between('2031-03-01 00:00:00', '2031-04-01 00:00:00', self::NOW));
        self::assertSame(['subscriber'], array_values(get_userdata($account)->roles));
        $html = $this->page($manager, ['person' => $person]);
        self::assertStringContainsString('<td>Begins on ' . wp_date((string) get_option('date_format'), strtotime('2031-03-01 12:00:00 UTC')) . '. ', $html);
        self::assertStringNotContainsString('The account lacks the role', $html);
        // It can be withdrawn before it begins, after the same question.
        self::assertStringContainsString('>Withdraw the responsibility Staff for Whole organization?</h3>', $this->asked($manager, $person, 'unassign', ['role' => 'staff', 'scope' => 0]));
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $german = $this->page($manager, ['person' => $person]);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        self::assertStringContainsString('<td>Beginnt am ', $german);
        self::assertStringNotContainsString('Begins on', $german);
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => 0])['notice']);
        self::assertStringNotContainsString('Begins on', $this->page($manager, ['person' => $person]));
        // A responsibility whose first day has passed holds: the page says until when, and nothing about a beginning.
        [$earlier, $earlier_account] = $this->linked('Synthetic Earlier', 'subscriber');
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $earlier_account, 'viewer', 'organization', 0, 'personal', self::NOW, CorrelationId::generate(), ValidityWindow::between(null, '2031-04-01 00:00:00', self::NOW));
        $this->db->execute('UPDATE %i SET valid_from = %s WHERE user_id = %d', [$this->prefix . 'actor_assignments', '2020-01-01 00:00:00', $earlier_account]);
        self::assertSame(['subscriber', 'uop_viewer'], array_values(get_userdata($earlier_account)->roles));
        $html = $this->page($manager, ['person' => $earlier]);
        self::assertStringContainsString('name="role" value="viewer"', $this->asked($manager, $earlier, 'unassign', ['role' => 'viewer', 'scope' => 0]));
        self::assertStringNotContainsString('Begins on', $html);
        self::assertStringNotContainsString('The account lacks the role', $html);
    }

    /**
     * Second review of 0.3-G, T-09: a question is asked only of who may take the step. Somebody who sees a person,
     * its relationships and who acts for it, and may change none of that, is not asked: the page answers as for
     * something that does not exist any more, and prints no form for the step.
     */
    public function test_a_question_is_asked_only_of_who_may_take_the_step(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $staff = $this->responsible('staff');
        [$parent] = $this->linked('Synthetic Parent', 'subscriber');
        $child = $this->person('Synthetic Child');
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame('assigned', $this->step($manager, $parent, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'personal'])['notice']);
        $seen = $this->reading->person(new Actor($staff), $this->scope, PublicId::from_string($child));
        self::assertCount(1, $seen['relationships']);
        self::assertCount(1, $seen['delegations']);
        self::assertSame([false, false, false], [$seen['may']['revoke'], $seen['may']['unlink'], $seen['may']['assign']]);
        self::assertTrue($this->reading->person(new Actor($staff), $this->scope, PublicId::from_string($parent))['linked']);
        $asks = [[$child, 'end', ['relationship' => $seen['relationships'][0]['public_id']]], [$child, 'revoke', ['delegation' => $seen['delegations'][0]['public_id']]], [$parent, 'unlink', []], [$parent, 'unassign', ['role' => 'viewer', 'scope' => 0]]];
        foreach ($asks as [$person, $step, $named]) {
            $html = $this->asked($staff, $person, $step, $named);
            self::assertStringContainsString('<div class="notice notice-error inline" role="alert"><p>This does not exist any more. Nothing was changed.</p></div>', $html, $step);
            foreach (['id="uop-ask"', 'name="step" value="' . $step . '"', '>Yes, '] as $absent) self::assertStringNotContainsString($absent, $html, $step);
            // Who may take the step is asked.
            $html = $this->asked($manager, $person, $step, $named);
            foreach (['id="uop-ask"', 'name="step" value="' . $step . '"', '>Yes, '] as $present) self::assertStringContainsString($present, $html, $step);
        }
    }

    /** Representation: relationship and delegations are set up together or not at all, and end together. */
    public function test_who_represents_whom(): void {
        $manager = $this->responsible('org_manager', 'medical');
        [$parent, $parent_account] = $this->linked('Synthetic Parent');
        [$aunt, $aunt_account] = $this->linked('Synthetic Aunt');
        $child = $this->person('Synthetic Child');
        $sibling = $this->person('Synthetic Sibling');
        $unlinked = $this->person('Synthetic Unlinked');
        $foreign = $this->person('Synthetic Foreign', $this->other);
        $rows = fn(string $table): int => (int) $this->db->rows('SELECT COUNT(1) AS n FROM %i', [$this->prefix . $table])[0]['n'];
        $before = $this->state();
        foreach ([
            'representation' => [['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage,everything'], ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => ''],
                ['representative' => $parent, 'type' => 'owner_of', 'permissions' => 'registration_manage'], ['representative' => $child, 'type' => 'guardian_of', 'permissions' => 'registration_manage']],
            'representative' => [['representative' => $unlinked, 'type' => 'guardian_of', 'permissions' => 'registration_manage']],
            // A person of another organization is not there; the answer is the one for a missing right.
            'denied' => [['representative' => $foreign, 'type' => 'guardian_of', 'permissions' => 'registration_manage'], ['representative' => PublicId::generate()->to_string(), 'type' => 'guardian_of', 'permissions' => 'registration_manage']],
            'invalid' => [['representative' => 'no id', 'type' => 'guardian_of', 'permissions' => 'registration_manage']],
        ] as $notice => $cases) {
            foreach ($cases as $fields) self::assertSame(['notice' => $notice, 'person' => $child], $this->step($manager, $child, 'represent', $fields), $notice . ' ' . json_encode($fields));
        }
        // Nobody sets up the own account as the representative.
        $own = $this->person('Synthetic Manager');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $manager, self::NOW, CorrelationId::generate());
        $before = $this->state();
        self::assertSame('own_account', $this->step($manager, $child, 'represent', ['representative' => $own, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame($before, $this->state(), 'A refused representation left something behind.');
        self::assertSame([0, 0], [$rows('relationships'), $rows('delegations')]);

        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_edit'])['notice']);
        self::assertSame('represented', $this->step($manager, $sibling, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $aunt, 'type' => 'representative_of', 'permissions' => 'profile_view'])['notice']);
        self::assertSame([3, 4], [$rows('relationships'), $rows('delegations')]);
        // Set up again with one more right: the relationship stays the one it was, the delegations are as chosen now.
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_edit,profile_view'])['notice']);
        self::assertSame([3, 5], [$rows('relationships'), $rows('delegations')]);
        self::assertCount(3, $this->audit('relationship.created'));
        $card = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child));
        self::assertCount(2, $card['relationships']);
        self::assertCount(4, $card['delegations']);
        self::assertSame(['Synthetic Parent', 'Synthetic Aunt'], array_values(array_unique(array_column(array_column($card['delegations'], 'holder'), 'name'))));
        $parent_edge = array_values(array_filter($card['relationships'], static fn(array $edge): bool => 'guardian_of' === $edge['type']))[0];
        self::assertSame([false, $parent, 'Synthetic Parent'], [$parent_edge['acts'], $parent_edge['other']['public_id'], $parent_edge['other']['name']]);
        foreach ($card['delegations'] as $grant) self::assertSame('Synthetic Aunt' === $grant['holder']['name'] ? array_values(array_diff(array_column($card['relationships'], 'public_id'), [$parent_edge['public_id']]))[0] : $parent_edge['public_id'], $grant['relationship']);
        self::assertSame(['Synthetic Child', 'Synthetic Sibling'], array_values(array_unique(array_column(array_column($this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($parent))['represents'], 'subject'), 'name'))));

        // What the page of one person shows can be ended from it; what belongs to another person cannot.
        $sibling_card = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($sibling));
        $before = $this->state();
        self::assertSame('gone', $this->step($manager, $unlinked, 'end', ['relationship' => $parent_edge['public_id']])['notice']);
        self::assertSame('gone', $this->step($manager, $unlinked, 'revoke', ['delegation' => $card['delegations'][0]['public_id']])['notice']);
        self::assertSame('gone', $this->step($manager, $child, 'revoke', ['delegation' => 'no id'])['notice']);
        self::assertSame('gone', $this->step($manager, $child, 'end', ['relationship' => $sibling_card['relationships'][0]['public_id']])['notice']);
        self::assertSame($before, $this->state());

        // One delegation is taken away: the rest stays.
        $view = array_values(array_filter($card['delegations'], static fn(array $grant): bool => 'profile_view' === $grant['permission'] && 'Synthetic Parent' === $grant['holder']['name']))[0]['public_id'];
        self::assertSame('ALLOW_DELEGATION', $this->allowed($aunt_account, 'person.view', $this->person_object($child)));
        self::assertSame('revoked', $this->step($manager, $child, 'revoke', ['delegation' => $view])['notice']);
        self::assertSame('gone', $this->step($manager, $child, 'revoke', ['delegation' => $view])['notice']);
        self::assertSame('ALLOW_DELEGATION', $this->allowed($parent_account, 'registration.create', $this->person_object($child)));
        // From the page of the parent, too: it lists whom the parent acts for.
        $held = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($parent))['represents'];
        self::assertCount(3, $held);

        // The relationship ends: every delegation that names it goes, for this child and for no other.
        self::assertSame(['notice' => 'ended', 'person' => $child], $this->step($manager, $child, 'end', ['relationship' => $parent_edge['public_id']]));
        self::assertSame('DENY_DELEGATION', $this->allowed($parent_account, 'registration.create', $this->person_object($child)));
        self::assertSame('DENY_DELEGATION', $this->allowed($parent_account, 'person.edit', $this->person_object($child)));
        self::assertSame('ALLOW_DELEGATION', $this->allowed($parent_account, 'registration.create', $this->person_object($sibling)));
        self::assertSame('ALLOW_DELEGATION', $this->allowed($aunt_account, 'person.view', $this->person_object($child)));
        self::assertSame('gone', $this->step($manager, $child, 'end', ['relationship' => $parent_edge['public_id']])['notice']);
        self::assertSame(['relationship_ended', 'relationship_ended'], array_column(array_filter(array_column($this->audit('delegation.revoked', $manager), 'data'), static fn(array $data): bool => isset($data['reason_code'])), 'reason_code'));
        $html = $this->page($manager, ['person' => $child]);
        self::assertStringContainsString('The person named represents this person.', $html);
        self::assertStringNotContainsString('Synthetic Parent</a>', $html);
        self::assertStringContainsString('Synthetic Aunt</a>', $html);
        $this->assert_well_formed($html, $manager, $child);
        // An archived person: access others have can still be taken away, nothing else changes.
        self::assertSame(1, $this->db->execute('UPDATE %i SET status = %s WHERE public_id = %b', [$this->prefix . 'persons', 'archived', PublicId::from_string($child)->to_binary()]));
        $html = $this->page($manager, ['person' => $child]);
        self::assertStringContainsString('This person is archived.', $html);
        foreach (['update', 'link', 'represent'] as $step) self::assertStringNotContainsString('name="step" value="' . $step . '"', $html);
        self::assertStringContainsString('uop_ask=end&#038;relationship=', $html);
        self::assertStringContainsString('name="step" value="end"', $this->asked($manager, $child, 'end', ['relationship' => $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child))['relationships'][0]['public_id']]));
        self::assertSame('denied', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame('denied', $this->step($manager, $child, 'update', ['version' => 1, 'name' => 'Synthetic Late', 'email' => ''])['notice']);
        $aunt_edge = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child))['relationships'][0]['public_id'];
        self::assertSame('ended', $this->step($manager, $child, 'end', ['relationship' => $aunt_edge])['notice']);
        self::assertSame('DENY_DELEGATION', $this->allowed($aunt_account, 'person.view', $this->person_object($child)));
    }

    /** The list: pages by name, a search that takes its signs literally, and readers without names. */
    public function test_the_list_of_people(): void {
        $manager = $this->responsible('org_manager');
        $as_manager = new Actor($manager);
        $people = $this->kernel->get(PersonService::class);
        // Entered in an order that is not the order of the names.
        $numbers = range(1, 118);
        shuffle($numbers);
        foreach ($numbers as $number) $people->create($this->admin, $this->scope, sprintf('Synthetic %03d', $number), null, self::NOW, CorrelationId::generate());
        $percent = $this->person('Synthetic 100% sure');
        $under = $this->person('Synthetic under_score');
        $this->person('Synthetic 050', $this->other);
        $elsewhere = $this->person('Synthetic Elsewhere', $this->other);

        $names = [];
        $after = null;
        $pages = 0;
        do {
            $page = $this->reading->people($as_manager, $this->scope, '', $after);
            self::assertLessThanOrEqual(PersonReadService::PAGE_SIZE, count($page['items']));
            $names = [...$names, ...array_column($page['items'], 'name')];
            $after = null === $page['next_cursor'] ? null : PublicId::from_string($page['next_cursor']);
            ++$pages;
        } while (null !== $after && $pages < 10);
        self::assertSame(3, $pages);
        self::assertCount(120, $names);
        self::assertCount(120, array_unique($names));
        self::assertSame('Synthetic 001', $names[0]);
        self::assertSame(array_map(static fn(int $number): string => sprintf('Synthetic %03d', $number), range(1, 118)), array_slice($names, 0, 99) + array_values(array_filter($names, static fn(string $name): bool => 1 === preg_match('/^Synthetic \d{3}$/', $name))));
        self::assertNotContains('Synthetic Elsewhere', $names);

        $found = fn(string $search): array => array_column($this->reading->people($as_manager, $this->scope, $search)['items'], 'name');
        self::assertSame(['Synthetic 010', 'Synthetic 011', 'Synthetic 012', 'Synthetic 013', 'Synthetic 014', 'Synthetic 015', 'Synthetic 016', 'Synthetic 017', 'Synthetic 018', 'Synthetic 019'], $found('Synthetic 01'));
        self::assertSame(['Synthetic 100% sure'], $found('%'));
        self::assertSame(['Synthetic 100% sure'], $found('0% s'));
        self::assertSame(['Synthetic under_score'], $found('_'));
        self::assertSame([], $found('\\'));
        self::assertSame(['Synthetic 050'], $found('  Synthetic 050  '), 'The person of the same name in the other organization is not found.');
        self::assertSame([], $found('Elsewhere'));
        self::assertSame([], $found("' OR 1=1 -- "));
        try { $this->reading->people($as_manager, $this->scope, str_repeat('x', 192)); self::fail('A search longer than a name.'); } catch (\InvalidArgumentException) {}
        try { $this->reading->people($as_manager, $this->scope, '', PublicId::from_string($elsewhere)); self::fail('Continued after a person of another organization.'); } catch (\InvalidArgumentException) {}
        try { $this->reading->people($as_manager, $this->scope, '', PublicId::generate()); self::fail('Continued after nobody.'); } catch (\InvalidArgumentException) {}
        try { $this->reading->people($as_manager, $this->other); self::fail('The list of another organization.'); } catch (AccessDeniedException) {}
        self::assertSame(['Synthetic 050', 'Synthetic Elsewhere'], array_column($this->reading->people($this->admin, $this->other)['items'], 'name'));

        // The page: fifty people, a link to the next fifty that keeps the search, and the beginning for an address changed by hand.
        $html = $this->page($manager);
        self::assertSame(50, substr_count($html, '<th scope="row"><a href='));
        self::assertSame(1, preg_match('/href="([^"]*after=[^"]+)">More people</', $html, $more));
        parse_str((string) wp_parse_url(html_entity_decode($more[1]), PHP_URL_QUERY), $query);
        self::assertSame(['page', 'after'], array_keys($query));
        $second = $this->page($manager, ['after' => $query['after']]);
        self::assertStringContainsString('Synthetic 051', $second);
        self::assertStringNotContainsString('Synthetic 050', $second);
        $last = $this->page($manager, ['after' => $this->reading->people($as_manager, $this->scope, '', PublicId::from_string($query['after']))['next_cursor']]);
        self::assertStringContainsString('Back to the beginning of the list', $last);
        self::assertStringNotContainsString('More people', $last);
        self::assertStringContainsString('Synthetic 001', $this->page($manager, ['after' => $elsewhere]));
        self::assertStringContainsString('Synthetic 001', $this->page($manager, ['after' => 'no id']));
        $searched = $this->page($manager, ['s' => 'Synthetic 0']);
        self::assertSame(1, preg_match('/href="([^"]*after=[^"]+)">More people</', $searched, $more));
        parse_str((string) wp_parse_url(html_entity_decode($more[1]), PHP_URL_QUERY), $query);
        self::assertSame('Synthetic 0', $query['s']);
        self::assertStringContainsString('value="Synthetic 0"', $searched);
        self::assertStringContainsString('No person with such a name was found.', $this->page($manager, ['s' => 'Nobody <b>']));
        self::assertStringNotContainsString('<b>', $this->page($manager, ['s' => 'Nobody <b>']));
        self::assertStringContainsString('name="step" value="create"', $html);
        wp_set_current_user($manager);
        self::assertStringContainsString('name="_wpnonce" value="' . wp_create_nonce(PersonScreen::ACTION . '_') . '"', $html);
        wp_set_current_user(0);

        // Hostile texts, as they could only arrive past the rules of the plugin.
        $this->db->execute('UPDATE %i SET display_name = %s, primary_email = %s WHERE public_id = %b', [$this->prefix . 'persons', '<script>alert(1)</script> "A" & B', '"><img src=x onerror=alert(2)>', PublicId::from_string($percent)->to_binary()]);
        foreach ([$this->page($manager), $this->page($manager, ['person' => $percent])] as $shown) {
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &quot;A&quot; &amp; B', $shown);
            self::assertStringNotContainsString('<script>', $shown);
            self::assertStringNotContainsString('<img src=x', $shown);
        }

        // A reader whose responsibility ends below "personal": the people are listed in the order of entry, without names and without search.
        $low = $this->responsible('viewer', 'internal');
        $page = $this->reading->people(new Actor($low), $this->scope, 'Synthetic 050');
        self::assertFalse($page['names']);
        self::assertCount(50, $page['items'], 'The search is not applied: it would tell which names exist.');
        self::assertSame([null], array_values(array_unique(array_column($page['items'], 'name'))));
        self::assertSame([null], array_values(array_unique(array_column($page['items'], 'email'))));
        $stored = array_map(static fn(array $row): string => PublicId::from_binary((string) $row['public_id'])->to_string(), $this->db->rows('SELECT public_id FROM %i WHERE organization_id = %d ORDER BY id ASC LIMIT 50', [$this->prefix . 'persons', $this->scope->id]));
        self::assertSame($stored, array_column($page['items'], 'public_id'));
        $next = $this->reading->people(new Actor($low), $this->scope, '', PublicId::from_string((string) $page['next_cursor']));
        self::assertSame([], array_intersect(array_column($page['items'], 'public_id'), array_column($next['items'], 'public_id')));
        $html = $this->page($low);
        self::assertStringContainsString('Names and addresses are not shown', $html);
        self::assertStringContainsString('(name not shown)', $html);
        self::assertStringNotContainsString('Synthetic', $html);
        self::assertStringNotContainsString('type="search"', $html);
        $html = $this->page($low, ['person' => $under]);
        self::assertStringContainsString('<h2>(name not shown)</h2>', $html);
        self::assertSame(2, substr_count($html, 'Not shown to this account'));
        self::assertStringNotContainsString('Synthetic', $html);
        self::assertStringNotContainsString('<h3>Representation</h3>', $html);
        self::assertNull($this->reading->person(new Actor($low), $this->scope, PublicId::from_string($under))['relationships']);

        // Who has a right of WordPress and no responsibility for the whole organization gets no list.
        $role_only = $this->account('uop_org_manager');
        $html = $this->page($role_only);
        self::assertStringContainsString('This account has none.', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString('This person is not available.', $this->page($role_only, ['person' => $under]));
        self::assertStringContainsString('This person is not available.', $this->page($manager, ['person' => $elsewhere]), 'A person of another organization.');
        self::assertStringContainsString('This person is not available.', $this->page($manager, ['person' => 'no id']));
    }

    /** The second organization: nothing of it is reached through the page of the website or with the scope of the first. */
    public function test_the_people_of_another_organization(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $as_manager = new Actor($manager);
        $foreign = $this->person('Synthetic Foreign', $this->other);
        $foreign_account = $this->account('uop_participant');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->other, PublicId::from_string($foreign), $foreign_account, self::NOW, CorrelationId::generate());
        $there = $this->responsible('org_manager', 'medical', $this->other);
        $own = $this->person('Synthetic Own');
        $before = $this->state();
        foreach (['update' => ['version' => 1, 'name' => 'Changed', 'email' => ''], 'link' => ['account' => 'x'], 'unlink' => [], 'assign' => ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'public'], 'unassign' => ['role' => 'viewer', 'scope' => 0],
            'represent' => ['representative' => $foreign, 'type' => 'guardian_of', 'permissions' => 'profile_view'], 'end' => ['relationship' => $foreign], 'revoke' => ['delegation' => $foreign]] as $step => $fields) {
            self::assertSame(['notice' => 'unavailable', 'person' => ''], $this->step($manager, $foreign, $step, $fields), $step);
        }
        self::assertSame($before, $this->state(), 'A step at a person of the other organization changed something.');
        // The manager of the other organization finds nothing of it on the page of the website, and nothing of the first.
        self::assertSame(['notice' => 'unavailable', 'person' => ''], $this->step($there, $foreign, 'unlink'));
        self::assertSame(['notice' => 'unavailable', 'person' => ''], $this->step($there, $own, 'update', ['version' => 1, 'name' => 'Changed', 'email' => '']));
        self::assertSame(['notice' => 'denied', 'person' => ''], $this->step($there, '', 'create', ['name' => 'Synthetic Intruder', 'email' => '']));
        self::assertStringContainsString('This account has none.', $this->page($there));
        self::assertSame($before, $this->state(), 'The manager of the other organization changed something through the page.');
        // With the services and the scope of the other organization the manager of the first is refused like anybody.
        $refused = static function (callable $call): string {
            try { $call(); } catch (RuntimeException $error) { return $error->getMessage(); }
            return 'let in';
        };
        $uuid = PublicId::from_string($foreign);
        self::assertSame('Person access denied.', $refused(fn() => $this->kernel->get(PersonService::class)->update($as_manager, $this->other, $uuid, 1, 'Changed', null, self::NOW, CorrelationId::generate())));
        self::assertSame('Account link not permitted.', $refused(fn() => $this->kernel->get(AccountLinkService::class)->unlink($as_manager, $this->other, $uuid, self::NOW, CorrelationId::generate())));
        self::assertSame('Representation not permitted.', $refused(fn() => $this->kernel->get(RepresentationService::class)->set_up($as_manager, $this->other, $uuid, $uuid, 'guardian_of', ['profile_view'], self::NOW, CorrelationId::generate())));
        self::assertSame('Assignment revocation not permitted.', $refused(fn() => $this->kernel->get(AssignmentService::class)->revoke_grant($as_manager, $this->other, $there, 'org_manager', 'organization', 0, self::NOW, CorrelationId::generate())));
        self::assertNull($this->reading->person($as_manager, $this->other, $uuid));
        self::assertNull($this->reading->person($as_manager, $this->scope, $uuid));
        self::assertFalse($this->reading->may_list($as_manager, $this->other));
        self::assertFalse($this->reading->may_create($as_manager, $this->other));
        // A representation does not cross organizations: the same account may be a person in both.
        self::assertSame('linked', $this->step($manager, $own, 'link', ['account' => get_userdata($foreign_account)->user_login])['notice'], 'An account is one person in each organization.');
        self::assertSame($foreign_account, (int) $this->row($foreign, $this->other)['wp_user_id']);
        self::assertSame('unlinked', $this->step($manager, $own, 'unlink')['notice']);
        self::assertSame($foreign_account, (int) $this->row($foreign, $this->other)['wp_user_id'], 'Unlinking in one organization leaves the other alone.');
        self::assertSame('ALLOW_SELF', $this->policy->can(new Actor($foreign_account), 'person.view', new PolicyObject($this->other->id, 'person', (int) $this->row($foreign, $this->other)['id']))->reason);
        // The responsibilities shown for an account are those of this organization alone.
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->other, $foreign_account, 'viewer', 'organization', 0, 'personal', self::NOW, CorrelationId::generate());
        self::assertSame('linked', $this->step($manager, $own, 'link', ['account' => get_userdata($foreign_account)->user_login])['notice']);
        self::assertSame([], $this->reading->person($as_manager, $this->scope, PublicId::from_string($own))['assignments']);
        self::assertSame('gone', $this->step($manager, $own, 'unassign', ['role' => 'viewer', 'scope' => 0])['notice']);
        self::assertSame('unlinked', $this->step($manager, $own, 'unlink')['notice'], 'A responsibility in another organization does not hold the link here.');
        self::assertSame(['active'], array_column($this->db->rows('SELECT status FROM %i WHERE organization_id = %d AND user_id = %d', [$this->prefix . 'actor_assignments', $this->other->id, $foreign_account]), 'status'));
    }

    /**
     * Walk through the pages of 0.3.0, G-1: a refused entry stays in its form, with the message above it and
     * without a change to what is stored (ADR 322 no. 5). What nobody can correct leads to a fresh page instead.
     */
    public function test_a_refused_entry_stays_in_its_form(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $camp = $this->event();
        [$person] = $this->linked('Synthetic Person');
        $plain = $this->person('Synthetic Plain', null, 'plain@example.invalid');
        [$first] = $this->linked('Synthetic Parent One');
        [$second] = $this->linked('Synthetic Parent Two');
        $chosen = static function (string $id, string $html): string {
            self::assertSame(1, preg_match('~<select id="' . $id . '".*?</select>~s', $html, $list), $id);
            preg_match_all('~<option value="([^"]*)"[^>]*\bselected\b~', $list[0], $options);
            self::assertCount(1, $options[1], 'One entry of the list ' . $id . ' is chosen.');
            return $options[1][0];
        };
        $error = static fn(string $text): string => '~notice-error[^>]*role="alert"[^>]*><p>' . preg_quote($text, '~') . '~';
        $this->trap();
        $before = $this->state();
        // A new person, on the list.
        $html = $this->send($manager, '', ['step' => 'create', 'name' => 'Synthetic "New" O\'Neill', 'email' => 'not an address']);
        self::assertMatchesRegularExpression($error('This e-mail address is not valid. Nothing was changed.'), $html);
        foreach (['name="name" class="regular-text" value="Synthetic &quot;New&quot; O&#039;Neill"', 'name="email" class="regular-text" value="not an address"', 'name="step" value="create"'] as $expected) self::assertStringContainsString($expected, $html);
        // Name and address: the version comes back as it was sent, so a change nobody has seen is still noticed.
        $html = $this->send($manager, $plain, ['step' => 'update', 'version' => '1', 'name' => '', 'email' => 'new@example.invalid'], null, ['person' => $person]);
        self::assertMatchesRegularExpression($error('Enter a name of at most 191 characters. Nothing was changed.'), $html);
        foreach (['name="name" class="regular-text" value=""', 'name="email" class="regular-text" value="new@example.invalid"', 'name="version" value="1"', 'name="person" value="' . $plain . '"'] as $expected) self::assertStringContainsString($expected, $html);
        self::assertStringNotContainsString('name="person" value="' . $person . '"', $html, 'The page is the one the form was sent from, whatever the address names.');
        // The account to link.
        $html = $this->send($manager, $plain, ['step' => 'link', 'account' => 'nobody_"here"']);
        self::assertMatchesRegularExpression($error('No account with this login name or e-mail address was found.'), $html);
        self::assertStringContainsString('name="account" class="regular-text" value="nobody_&quot;here&quot;"', $html);
        self::assertStringContainsString('name="email" class="regular-text" value="plain@example.invalid"', $html, 'The other forms of the page show what is stored.');
        // A responsibility: the last day has passed.
        $html = $this->send($manager, $person, ['step' => 'assign', 'role' => 'viewer', 'scope' => (string) $camp, 'ceiling' => 'internal', 'until' => '2001-01-15']);
        self::assertMatchesRegularExpression($error('The last day has to be today or later. Nothing was changed.'), $html);
        self::assertSame(['viewer', (string) $camp, 'internal'], [$chosen('uop-assign-role', $html), $chosen('uop-assign-scope', $html), $chosen('uop-assign-ceiling', $html)]);
        self::assertStringContainsString('name="until" value="2001-01-15"', $html);
        // A representative, chosen from a narrowed list: nothing ticked. The list stays narrowed, and nothing is ticked again.
        $shown = $this->page($manager, ['person' => $plain, 's' => 'Parent']);
        self::assertStringContainsString('<form method="post" action="' . esc_url(add_query_arg('s', 'Parent', PersonScreen::url($plain))) . '">', $shown);
        $html = $this->send($manager, $plain, ['step' => 'represent', 'representative' => $second, 'type' => 'representative_of'], null, ['person' => $plain, 's' => 'Parent']);
        self::assertMatchesRegularExpression($error('Choose another person as the representative'), $html);
        self::assertSame([$second, 'representative_of'], [$chosen('uop-represent-person', $html), $chosen('uop-represent-type', $html)]);
        self::assertStringContainsString('<option value="' . $first . '"', $html);
        self::assertDoesNotMatchRegularExpression('~name="permissions\[\]"[^>]*checked~', $html);
        self::assertStringContainsString('value="Parent" maxlength="100"', $html);
        self::assertSame($before, $this->state());
        // What cannot be corrected on the spot leads to a fresh page: somebody else's change is shown before anything is saved over it.
        self::assertStringContainsString('uop_notice=stale', $this->send($manager, $plain, ['step' => 'update', 'version' => '0', 'name' => 'Synthetic Late', 'email' => '']));
        self::assertStringContainsString('uop_notice=unchanged', $this->send($manager, $plain, ['step' => 'update', 'version' => '1', 'name' => 'Synthetic Plain', 'email' => 'plain@example.invalid']));
        self::assertStringContainsString('uop_notice=unavailable', $this->send($manager, PublicId::generate()->to_string(), ['step' => 'update', 'version' => '1', 'name' => 'Synthetic Nobody', 'email' => '']));
        self::assertStringContainsString('uop_notice=invalid', $this->send($manager, $person, ['step' => 'assign', 'role' => 'viewer', 'scope' => '0', 'ceiling' => 'public', 'until' => "\xff"]));
        // What was chosen is not offered any more: nothing else is chosen instead, least of all more than was meant (second review, F2).
        $html = $this->send($manager, $person, ['step' => 'assign', 'role' => 'viewer', 'scope' => (string) $this->event($this->other), 'ceiling' => 'internal', 'until' => '']);
        self::assertMatchesRegularExpression($error('This event does not belong to the organization.'), $html);
        self::assertSame('', $chosen('uop-assign-scope', $html));
        self::assertMatchesRegularExpression('~<select id="uop-assign-scope" name="scope" required><option value="" selected>Choose again</option><option value="0">~', $html);
        $before = $this->state();
        self::assertStringContainsString('The entry could not be read. Nothing was changed.', $this->send($manager, $person, ['step' => 'assign', 'role' => 'viewer', 'scope' => '', 'ceiling' => 'internal', 'until' => '']));
        $html = $this->send($manager, $plain, ['step' => 'represent', 'representative' => $plain, 'type' => 'guardian_of', 'permissions' => ['profile_view']]);
        self::assertSame('', $chosen('uop-represent-person', $html));
        self::assertStringContainsString('<option value="" selected>Choose again</option>', $html);
        // The entry comes back character for character.
        self::assertStringContainsString('value="Fish &#038;amp; Chips"', $this->send($manager, '', ['step' => 'create', 'name' => 'Fish &amp; Chips', 'email' => 'no']));
        // A button has no entry to keep.
        self::assertStringContainsString('uop_notice=gone', $this->send($manager, $person, ['step' => 'unassign', 'role' => 'viewer', 'scope' => '0']));
        self::assertSame($before, $this->state());
        // The corrected entry is saved, and what worked is told once, in turn.
        self::assertStringContainsString('uop_notice=represented', $this->send($manager, $plain, ['step' => 'represent', 'representative' => $second, 'type' => 'representative_of', 'permissions' => ['profile_view']]));
        self::assertMatchesRegularExpression('~notice-success[^>]*role="status"~', $this->page($manager, ['person' => $plain, 'uop_notice' => 'represented']));
    }

    /** A form of the page counts only with its signature for this account and this person; then the services decide. */
    public function test_a_form_of_the_page_needs_its_signature(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $viewer = $this->responsible('viewer');
        $person = $this->person('Synthetic Person');
        $second = $this->person('Synthetic Second');
        $this->trap();
        $send = fn(int $account, string $person, string $signature, array $fields): string => $this->send($account, $person, $fields, $signature);
        $sign = static function (int $account, string $person): string {
            wp_set_current_user($account);
            return wp_create_nonce(PersonScreen::ACTION . '_' . $person);
        };
        $change = ['step' => 'update', 'version' => '1', 'name' => '  Synthetic <b>Renamed</b>  ', 'email' => ' renamed@example.invalid '];
        $before = $this->state();
        self::assertSame('died', $send($manager, $person, '', $change));
        self::assertSame('died', $send($manager, $person, 'forged', $change));
        self::assertSame('died', $send($manager, $person, $sign($manager, $second), $change), 'The signature for another person.');
        self::assertSame('died', $send($manager, $person, $sign($manager, ''), $change), 'The signature of the form for a new person.');
        self::assertSame('died', $send($manager, $person, $sign($viewer, $person), $change), 'The signature of another account.');
        self::assertSame('died', $send($manager, '', $sign($manager, $person), ['step' => 'create', 'name' => 'Synthetic Forged', 'email' => '']));
        self::assertSame($before, $this->state());
        // A valid signature is no right.
        $answer = $send($viewer, $person, $sign($viewer, $person), $change);
        self::assertMatchesRegularExpression('~notice-error[^>]*role="alert"[^>]*><p>You are not allowed to change this\. Nothing was changed\.</p>~', $answer);
        self::assertStringNotContainsString('name="step"', $answer);
        self::assertSame($before, $this->state());
        // Only a form that was sent is a step: opening the page with the fields of one changes nothing.
        self::assertStringContainsString('name="step" value="update"', $this->send($manager, $person, $change, null, ['person' => $person], 'GET'));
        self::assertSame($before, $this->state());
        // With signature and right the step happens; the fields arrive as plain text, and the answer leads back to the person.
        $answer = $send($manager, $person, $sign($manager, $person), $change);
        self::assertStringStartsWith('to ', $answer);
        self::assertStringContainsString('uop_notice=saved', $answer);
        self::assertStringContainsString('page=' . PersonScreen::PAGE, $answer);
        self::assertStringContainsString('person=' . $person, $answer);
        self::assertSame(['Synthetic Renamed', 'renamed@example.invalid'], [$this->row($person)['display_name'], $this->row($person)['primary_email']]);
        // A new person: the answer leads to the page of that person.
        $answer = $send($manager, '', $sign($manager, ''), ['step' => 'create', 'name' => 'Synthetic New', 'email' => '']);
        self::assertSame(1, preg_match('/person=([0-9a-f-]{36})&uop_told=[0-9a-f]+&uop_notice=created$/', $answer, $created));
        self::assertSame('Synthetic New', $this->row($created[1])['display_name']);
        // Several rights for a representative arrive as a list; anything else in it is dropped by the service as a whole.
        [$parent] = $this->linked('Synthetic Parent');
        $answer = $send($manager, $second, $sign($manager, $second), ['step' => 'represent', 'representative' => $parent, 'type' => 'guardian_of', 'permissions' => ['registration_manage', 'profile_edit']]);
        self::assertStringContainsString('uop_notice=represented', $answer);
        self::assertCount(2, $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($second))['delegations']);
        $answer = $send($manager, $person, $sign($manager, $person), ['step' => 'represent', 'representative' => $parent, 'type' => 'guardian_of', 'permissions' => ['registration_manage', ['nested'], 'Everything!']]);
        self::assertStringContainsString('Choose another person as the representative, a relationship and at least one thing the account may do. Nothing was changed.', $answer);
        self::assertSame([], $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($person))['delegations']);
        // An address without a notice it knows shows none; a field sent as a list counts as empty.
        self::assertStringNotContainsString('notice-', $this->page($manager, ['uop_notice' => 'anything']));
        self::assertStringContainsString('notice-success', $this->page($manager, ['person' => $person, 'uop_notice' => 'saved']));
        self::assertStringContainsString('notice-info', $this->page($manager, ['person' => $person, 'uop_notice' => 'unchanged']));
        self::assertStringContainsString('notice-error', $this->page($manager, ['person' => $person, 'uop_notice' => 'stale']));

        // The page is in the menu for who holds the right of WordPress; what is shown is decided when it is opened.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $submenu;
        $this->screen->register_hooks();
        self::assertContains('uop_notice', apply_filters('removable_query_args', ['kept']));
        self::assertSame(1, count(array_keys(apply_filters('removable_query_args', ['kept', 'uop_notice']), 'uop_notice', true)));
        self::assertFalse(has_action('admin_post_' . PersonScreen::ACTION));
        self::assertFalse(has_action('admin_post_nopriv_' . PersonScreen::ACTION));
        wp_set_current_user($manager);
        $this->screen->add_page();
        $entry = array_values(array_filter($submenu[AdminMenu::PAGE] ?? [], static fn(array $item): bool => PersonScreen::PAGE === $item[2]));
        self::assertSame(['People', 'uop_view_people'], [$entry[0][0] ?? null, $entry[0][1] ?? null]);
        self::assertNotFalse(has_action('load-' . get_plugin_page_hookname(PersonScreen::PAGE, AdminMenu::PAGE), [$this->screen, 'receive']), 'The page receives its own forms when it is opened.');
        // A notice counts only with the seal the page wrote for it for this account.
        self::assertStringNotContainsString('notice-', $this->page($manager, ['person' => $person, 'uop_notice' => 'saved', 'uop_told' => '']));
        self::assertStringNotContainsString('notice-', $this->page($manager, ['person' => $person, 'uop_notice' => 'stale', 'uop_told' => StepNotice::seal(PersonScreen::PAGE, 'saved')]));
        // And for this address (second review of 0.3-G, T-12): what was sealed for one person says nothing on the page of
        // another, and nothing on the list.
        $second = $this->person('Synthetic Second');
        wp_set_current_user($manager);
        $to = StepNotice::to(PersonScreen::url($person), PersonScreen::PAGE, 'unlinked');
        wp_set_current_user(0);
        parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
        self::assertStringContainsString('The link to the account was removed.', $this->page($manager, $query));
        self::assertStringNotContainsString('notice-', $this->page($manager, ['person' => $second] + $query));
        self::assertStringNotContainsString('notice-', $this->page($manager, array_diff_key($query, ['person' => ''])));
    }

    /** The page in German: every text of it, none left in English. */
    public function test_the_page_in_german(): void {
        $manager = $this->responsible('org_manager', 'medical');
        [$parent] = $this->linked('Synthetic Parent', 'subscriber');
        $child = $this->person('Synthetic Child');
        $camp = $this->event();
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_edit'])['notice']);
        self::assertSame('assigned', $this->step($manager, $parent, 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'personal', 'until' => '2031-01-15'])['notice']);
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $list = $this->page($manager, ['uop_notice' => 'created']);
        $of_child = $this->page($manager, ['person' => $child, 'uop_notice' => 'represented']);
        $of_parent = $this->page($manager, ['person' => $parent, 'uop_notice' => 'own_account']);
        $limited = $this->responsible('org_manager', 'personal');
        $for_limited = $this->page($limited, ['person' => $child, 'uop_notice' => 'has_assignments']) . $this->page($limited, ['person' => $child, 'uop_notice' => 'outlast']);
        $edge = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child))['relationships'][0]['public_id'];
        $grant = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($child))['delegations'][0]['public_id'];
        $questions = $this->asked($manager, $child, 'end', ['relationship' => $edge]) . $this->asked($manager, $child, 'revoke', ['delegation' => $grant]) . $this->asked($manager, $parent, 'unassign', ['role' => 'staff', 'scope' => $camp])
            . $this->asked($manager, $parent, 'unlink') . $this->asked($manager, $parent, 'unassign', ['role' => 'viewer', 'scope' => 0]);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['<h1>Personen</h1>', '>Nach Namen suchen</label>', '>Person anlegen</h2>', '>E-Mail-Adresse</th>', '>Verknüpft</td>', '>Kein Konto</td>', 'Die Person wurde angelegt.'] as $expected) self::assertStringContainsString($expected, $list);
        foreach (['<h3>Vertretung</h3>', 'Die Vertretung wurde eingerichtet.', 'Die genannte Person ist Elternteil oder sorgeberechtigt für diese Person.', '>Vertretung einrichten</h4>', '>Name und Adresse speichern</button>', 'Die Person zu Veranstaltungen anmelden und diese Anmeldungen verwalten', 'aria-label="Beziehung zu Synthetic Parent beenden: Die genannte Person ist Elternteil oder sorgeberechtigt für diese Person."'] as $expected) self::assertStringContainsString($expected, $of_child);
        foreach (['<h3>Zuständigkeiten</h3>', 'Für das eigene Konto richtet das niemand selbst ein und nimmt es niemand selbst weg.', '<th scope="row">Mitarbeit</th>', 'Das Konto bekommt damit auch die gleichnamige Rolle in WordPress', '>Verknüpfung lösen</a>', '>Zuständigkeit vergeben</h4>', '>Persönlich</option>', '<h4>Diese Person handelt für</h4>'] as $expected) self::assertStringContainsString($expected, $of_parent);
        foreach (['Eine Vertretung kann Daten der Person bis zur Schutzstufe „medizinisch“ sehen.', 'Mit einer Verknüpfung sieht das Konto, was die Person sehen darf, bis zur Schutzstufe „medizinisch“.', 'Dieses Konto hat noch Zuständigkeiten.', 'Deine eigene Zuständigkeit hat einen letzten Tag.'] as $expected) self::assertStringContainsString($expected, $for_limited);
        foreach (['>Beziehung zu Synthetic Parent beenden?</h3>', 'Bisher wurde nichts geändert.', '>Ja, Beziehung beenden</button>', '>Abbrechen</a>', '>Ja, entziehen</button>', '>Zuständigkeit Mitarbeit für ',
            'Mit seiner letzten Zuständigkeit als Mitarbeit verliert das Konto auch die gleichnamige Rolle in WordPress.', '>Ja, Verknüpfung lösen</button>', 'Das gibt es nicht mehr. Es wurde nichts geändert.'] as $expected) self::assertStringContainsString($expected, $questions);
        foreach (['People', 'Add a person', 'Responsibilities', 'Representation', 'Withdraw', 'Whole organization', 'Until', 'Staff', 'Take away', 'not shown', 'protection level', 'Nothing was changed', 'Cancel', 'Yes, ', 'Nothing has been changed', 'Remove the link', 'Begins on', 'lacks the role'] as $english) {
            foreach ([$list, $of_child, $of_parent, $for_limited, $questions] as $html) self::assertStringNotContainsString($english, $html, $english);
        }
    }

    /** What a service answered, as text. */
    private function answer(callable $call): string {
        try { $call(); } catch (Throwable $error) { return (new \ReflectionClass($error))->getShortName() . ': ' . $error->getMessage(); }
        return 'done';
    }

    /**
     * Second review of 0.3-D, R-01: a representative reaches data up to the highest protection level. Who sets one
     * up therefore reaches that level; otherwise a second account would read and change what the own
     * responsibility closes (ADR 315, numbers 4 and 9; ADR 319, number 6).
     */
    public function test_a_representative_is_set_up_by_who_reaches_what_the_representative_reaches(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $read = $this->kernel->get(ProfileReadService::class);
        $allergy = $profiles->define($this->admin, $this->scope, ['key' => 'allergy', 'type' => 'text', 'label' => 'Synthetic allergy', 'sensitivity' => 'medical', 'subject_view' => true, 'subject_edit' => true, 'delegate_view' => true, 'delegate_edit' => true], self::NOW, CorrelationId::generate());
        $hint = 'Only an account whose own responsibility reaches that level sets one up.';
        foreach (['internal', 'personal', 'sensitive'] as $ceiling) {
            $manager = $this->responsible('org_manager', $ceiling);
            $victim = $this->person('Synthetic Secret Name', null, 'secret@example.invalid');
            $profiles->replace_value($this->admin, $this->scope, PublicId::from_string($victim), $allergy, 'Synthetic peanuts', self::NOW, CorrelationId::generate());
            // The manager enters a person of straw. Linking a second account would make that account the person, with
            // everything a person may see of themselves: that takes the same reach, for the person of straw and for the victim.
            $second = $this->account('subscriber');
            $login = get_userdata($second)->user_login;
            $straw = $this->step($manager, '', 'create', ['name' => 'Synthetic Straw Person', 'email' => ''])['person'];
            $card = $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($victim));
            self::assertSame(['link' => false, 'unlink' => true, 'delegate' => true, 'represent' => false, 'revoke' => true], array_intersect_key($card['may'], ['link' => 1, 'unlink' => 1, 'delegate' => 1, 'represent' => 1, 'revoke' => 1]), $ceiling);
            $before = $this->state();
            foreach ([$straw, $victim] as $target) {
                self::assertSame(['notice' => 'denied', 'person' => $target], $this->step($manager, $target, 'link', ['account' => $login]), $ceiling);
                self::assertSame(['notice' => 'denied', 'person' => $target], $this->step($manager, $target, 'link', ['account' => 'uop-nobody']), $ceiling . ': the refusal tells nothing about accounts');
                self::assertSame('RuntimeException: Account link not permitted.', $this->answer(fn() => $this->kernel->get(AccountLinkService::class)->link(new Actor($manager), $this->scope, PublicId::from_string($target), $second, self::NOW, CorrelationId::generate())), $ceiling);
            }
            self::assertSame($before, $this->state(), $ceiling);
            self::assertNull($this->reading->person(new Actor($second), $this->scope, PublicId::from_string($victim)), $ceiling);
            $html = $this->page($manager, ['person' => $victim]);
            self::assertStringContainsString('Only an account whose own responsibility reaches that level links one.', $html, $ceiling);
            self::assertStringNotContainsString('name="step" value="link"', $html, $ceiling);
            // Suppose the second account is a person already, linked by somebody who may: the representation is the next way.
            $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($straw), $second, self::NOW, CorrelationId::generate());
            self::assertStringContainsString('uop_ask=unlink#uop-ask"', $this->page($manager, ['person' => $straw]), $ceiling . ': removing a link only closes');
            self::assertStringContainsString('name="step" value="unlink"', $this->asked($manager, $straw, 'unlink'), $ceiling);
            // Who belongs to a person is shown from "personal" on; there the page says why the form is missing.
            self::assertSame('internal' !== $ceiling, str_contains($html, $hint), $ceiling);
            self::assertSame('internal' !== $ceiling, str_contains($html, '<h3>Representation</h3>'), $ceiling);
            self::assertStringNotContainsString('name="step" value="represent"', $html, $ceiling);
            self::assertStringNotContainsString('name="representative"', $html, $ceiling);
            $before = $this->state();
            foreach (['profile_view', 'profile_edit', 'registration_manage', 'profile_view,profile_edit,registration_manage'] as $permissions) {
                self::assertSame(['notice' => 'denied', 'person' => $victim], $this->step($manager, $victim, 'represent', ['representative' => $straw, 'type' => 'representative_of', 'permissions' => $permissions]), $ceiling . ' ' . $permissions);
            }
            // The services say the same, whoever calls them; a refusal tells nothing about the representative.
            $set_up = $this->kernel->get(RepresentationService::class);
            self::assertSame('AccessDeniedException: Representation not permitted.', $this->answer(fn() => $set_up->set_up(new Actor($manager), $this->scope, PublicId::from_string($straw), PublicId::from_string($victim), 'representative_of', ['profile_view'], self::NOW, CorrelationId::generate())), $ceiling);
            self::assertSame('AccessDeniedException: Representation not permitted.', $this->answer(fn() => $set_up->set_up(new Actor($manager), $this->scope, PublicId::generate(), PublicId::from_string($victim), 'representative_of', ['profile_view'], self::NOW, CorrelationId::generate())), $ceiling);
            foreach (['profile_view', 'profile_edit', 'registration_manage'] as $permission) {
                self::assertSame('RuntimeException: Delegation not permitted.', $this->answer(fn() => $this->kernel->get(DelegationService::class)->grant(new Actor($manager), $this->scope, $second, PublicId::from_string($victim), $permission, 'organization', 0, null, self::NOW, CorrelationId::generate())), $ceiling . ' ' . $permission);
            }
            self::assertSame($before, $this->state(), $ceiling);
            // The second account learns nothing about the person.
            self::assertNull($this->reading->person(new Actor($second), $this->scope, PublicId::from_string($victim)), $ceiling);
            self::assertNull($read->profile(new Actor($second), $this->scope, PublicId::from_string($victim)), $ceiling);
            self::assertNotSame('done', $this->answer(fn() => $profiles->replace_value(new Actor($second), $this->scope, PublicId::from_string($victim), $allergy, 'Synthetic changed', self::NOW, CorrelationId::generate())), $ceiling);
            self::assertSame($before, $this->state(), $ceiling);
        }
        // Taking a representation away needs no more than before: it only closes.
        $limited = $this->responsible('org_manager', 'personal');
        $full = $this->responsible('org_manager', 'medical');
        [$parent, $parent_account] = $this->linked('Synthetic Parent');
        $child = $this->person('Synthetic Child');
        self::assertTrue($this->reading->person(new Actor($full), $this->scope, PublicId::from_string($child))['may']['represent']);
        self::assertStringNotContainsString($hint, $this->page($full, ['person' => $child]));
        self::assertSame('represented', $this->step($full, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'profile_view,registration_manage'])['notice']);
        self::assertNotNull($this->reading->person(new Actor($parent_account), $this->scope, PublicId::from_string($child)));
        $card = $this->reading->person(new Actor($limited), $this->scope, PublicId::from_string($child));
        self::assertCount(2, $card['delegations']);
        self::assertSame('revoked', $this->step($limited, $child, 'revoke', ['delegation' => $card['delegations'][0]['public_id']])['notice']);
        self::assertSame('ended', $this->step($limited, $child, 'end', ['relationship' => $card['relationships'][0]['public_id']])['notice']);
        self::assertNull($this->reading->person(new Actor($parent_account), $this->scope, PublicId::from_string($child)));
    }

    /**
     * Second review of 0.3-D, R-02: what a field closes for the person and for who represents them, the own
     * responsibility does not open (ADR 315, number 15). That holds whatever the representative may do, and nobody
     * leaves the rule by removing the own link or the own representation.
     */
    public function test_staff_who_represent_a_person_do_not_change_name_and_address(): void {
        $profiles = $this->kernel->get(ProfileService::class);
        $birth = $profiles->define($this->admin, $this->scope, ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Synthetic birth', 'subject_edit' => false, 'delegate_edit' => false], self::NOW, CorrelationId::generate());
        $manager = $this->responsible('org_manager', 'medical');
        foreach (['registration_manage', 'profile_view', 'registration_manage,profile_view', 'profile_edit', 'registration_manage,profile_edit'] as $permissions) {
            $staff = $this->responsible('staff');
            $own = $this->person('Synthetic Staff Parent');
            $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $staff, self::NOW, CorrelationId::generate());
            $child = $this->person('Synthetic Child');
            $other = $this->person('Synthetic Other Child');
            // Before the representation the child is one of the people the staff member looks after.
            self::assertTrue($this->reading->person(new Actor($staff), $this->scope, PublicId::from_string($child))['may']['edit'], $permissions);
            self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $own, 'type' => 'guardian_of', 'permissions' => $permissions])['notice'], $permissions);
            $before = $this->state();
            self::assertFalse($this->reading->person(new Actor($staff), $this->scope, PublicId::from_string($child))['may']['edit'], $permissions);
            self::assertStringNotContainsString('name="step" value="update"', $this->page($staff, ['person' => $child]), $permissions);
            self::assertSame('denied', $this->step($staff, $child, 'update', ['version' => 1, 'name' => 'Synthetic Child Renamed', 'email' => 'changed@example.invalid'])['notice'], $permissions);
            self::assertSame('denied', $this->step($staff, $child, 'update', ['version' => 'abc', 'name' => 'Synthetic Child Renamed', 'email' => ''])['notice'], $permissions);
            self::assertSame('AccessDeniedException: Person access denied.', $this->answer(fn() => $this->kernel->get(PersonService::class)->update(new Actor($staff), $this->scope, PublicId::from_string($child), 1, 'Synthetic Child Renamed', null, self::NOW, CorrelationId::generate())), $permissions);
            self::assertNotSame('done', $this->answer(fn() => $profiles->replace_value(new Actor($staff), $this->scope, PublicId::from_string($child), $birth, '2012-05-06', self::NOW, CorrelationId::generate())), $permissions);
            // The own person: the same.
            self::assertSame('denied', $this->step($staff, $own, 'update', ['version' => 2, 'name' => 'Synthetic Self Renamed', 'email' => ''])['notice'], $permissions);
            self::assertSame($before, $this->state(), $permissions);
            // Everybody else stays theirs to change.
            self::assertSame('saved', $this->step($staff, $other, 'update', ['version' => 1, 'name' => 'Synthetic Other Renamed', 'email' => ''])['notice'], $permissions);
        }

        // An org manager who is a parent: the own link, the own representation and the own relationship stay until somebody else takes them away.
        $second = $this->responsible('org_manager', 'medical');
        $own = $this->person('Synthetic Manager Parent');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $second, self::NOW, CorrelationId::generate());
        $child = $this->person('Synthetic Manager Child');
        self::assertSame('own_account', $this->step($second, $child, 'represent', ['representative' => $own, 'type' => 'guardian_of', 'permissions' => 'registration_manage'])['notice']);
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $own, 'type' => 'guardian_of', 'permissions' => 'registration_manage,profile_view'])['notice']);
        $card = $this->reading->person(new Actor($second), $this->scope, PublicId::from_string($child));
        $before = $this->state();
        self::assertSame(['notice' => 'own_account', 'person' => $own], $this->step($second, $own, 'unlink'));
        foreach ($card['delegations'] as $delegation) {
            self::assertSame(['notice' => 'own_account', 'person' => $child], $this->step($second, $child, 'revoke', ['delegation' => $delegation['public_id']]));
            self::assertSame('RuntimeException: Revoking a delegation of the own account needs a second manager.', $this->answer(fn() => $this->kernel->get(DelegationService::class)->revoke(new Actor($second), $this->scope, PublicId::from_string($delegation['public_id']), self::NOW, CorrelationId::generate())));
        }
        self::assertSame(['notice' => 'own_account', 'person' => $child], $this->step($second, $child, 'end', ['relationship' => $card['relationships'][0]['public_id']]));
        self::assertSame('RuntimeException: Revoking a delegation of the own account needs a second manager.', $this->answer(fn() => $this->kernel->get(RelationshipService::class)->end(new Actor($second), $this->scope, PublicId::from_string($card['relationships'][0]['public_id']), self::NOW, CorrelationId::generate())));
        self::assertSame('RuntimeException: Unlinking the own account needs a second manager.', $this->answer(fn() => $this->kernel->get(AccountLinkService::class)->unlink(new Actor($second), $this->scope, PublicId::from_string($own), self::NOW, CorrelationId::generate())));
        self::assertSame('denied', $this->step($second, $child, 'update', ['version' => 1, 'name' => 'Synthetic Renamed', 'email' => ''])['notice']);
        self::assertSame('denied', $this->step($second, $own, 'update', ['version' => 2, 'name' => 'Synthetic Renamed', 'email' => ''])['notice']);
        self::assertSame($before, $this->state());
        // Somebody else does it; from then on the child is a person like every other for the manager.
        self::assertSame('ended', $this->step($manager, $child, 'end', ['relationship' => $card['relationships'][0]['public_id']])['notice']);
        self::assertSame('saved', $this->step($second, $child, 'update', ['version' => 1, 'name' => 'Synthetic Renamed', 'email' => ''])['notice']);
        // The administrator of the website is not bound by this (ADR 315, number 9).
        $admin_person = $this->person('Synthetic Administrator');
        self::assertSame('linked', $this->step($this->admin->user_id, $admin_person, 'link', ['account' => get_userdata($this->admin->user_id)->user_login])['notice']);
        self::assertSame('saved', $this->step($this->admin->user_id, $admin_person, 'update', ['version' => 2, 'name' => 'Synthetic Administrator Renamed', 'email' => ''])['notice']);
        self::assertSame('unlinked', $this->step($this->admin->user_id, $admin_person, 'unlink')['notice']);
    }

    /**
     * Second review of 0.3-D, R-03 and R-05: the responsibilities of an account are found on the page of its person,
     * so the link stays while there is one; and who manages the organization for a time gives nothing that lasts longer.
     */
    public function test_responsibilities_keep_the_link_and_do_not_outlast_who_gave_them(): void {
        $manager = $this->responsible('org_manager', 'medical');
        [$person, $account] = $this->linked('Synthetic Colleague', 'uop_staff');
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'personal', 'until' => ''])['notice']);
        $before = $this->state();
        self::assertSame(['notice' => 'has_assignments', 'person' => $person], $this->step($manager, $person, 'unlink'));
        self::assertSame(['notice' => 'has_assignments', 'person' => $person], $this->step($this->admin->user_id, $person, 'unlink'));
        self::assertSame($before, $this->state());
        self::assertStringContainsString('uop_ask=unassign&#038;role=staff&#038;scope=0#uop-ask"', $this->page($manager, ['person' => $person]));
        self::assertStringContainsString('This account still has responsibilities.', $this->page($manager, ['person' => $person, 'uop_notice' => 'has_assignments']));
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => 0])['notice']);
        self::assertFalse($this->reading->may_list(new Actor($account), $this->scope));
        self::assertSame('unlinked', $this->step($manager, $person, 'unlink')['notice']);

        // A manager whose responsibility ends on 29 June 2031 (the website runs on UTC).
        $limited = $this->account('uop_org_manager');
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $limited, 'org_manager', 'organization', 0, 'personal', self::NOW, CorrelationId::generate(), ValidityWindow::between(null, '2031-06-30 00:00:00', self::NOW));
        $own = $this->person('Synthetic Limited Manager');
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, PublicId::from_string($own), $limited, self::NOW, CorrelationId::generate());
        [$second_person, $second] = $this->linked('Synthetic Second Manager', 'uop_org_manager');
        $camp = $this->event();
        $stored = fn(int $user): array => $this->db->rows('SELECT role_key, scope_type, valid_to FROM %i WHERE user_id = %d AND status = %s ORDER BY id ASC', [$this->prefix . 'actor_assignments', $user, 'active']);
        $before = $this->state();
        foreach ([['org_manager', 0, ''], ['org_manager', 0, '2031-06-30'], ['viewer', 0, ''], ['staff', $camp, ''], ['staff', $camp, '2031-07-01']] as [$role, $scope, $until]) {
            self::assertSame(['notice' => 'outlast', 'person' => $second_person], $this->step($limited, $second_person, 'assign', ['role' => $role, 'scope' => $scope, 'ceiling' => 'personal', 'until' => $until]), $role . ' ' . $until);
        }
        self::assertSame('RuntimeException: An assignment cannot outlast the own responsibility.', $this->answer(fn() => $this->kernel->get(AssignmentService::class)->grant(new Actor($limited), $this->scope, $second, 'org_manager', 'organization', 0, 'personal', self::NOW, CorrelationId::generate())));
        self::assertSame($before, $this->state());
        self::assertSame([], $stored($second));
        self::assertStringContainsString('Your own responsibility has a last day.', $this->page($limited, ['person' => $second_person, 'uop_notice' => 'outlast']));
        // Up to the own last day it works, and the way back through the second account gives no more than that day.
        self::assertSame('assigned', $this->step($limited, $second_person, 'assign', ['role' => 'org_manager', 'scope' => 0, 'ceiling' => 'personal', 'until' => '2031-06-29'])['notice']);
        self::assertSame([['role_key' => 'org_manager', 'scope_type' => 'organization', 'valid_to' => '2031-06-30 00:00:00']], $stored($second));
        self::assertSame('outlast', $this->step($second, $own, 'assign', ['role' => 'org_manager', 'scope' => 0, 'ceiling' => 'personal', 'until' => ''])['notice']);
        self::assertSame('outlast', $this->step($second, $own, 'assign', ['role' => 'org_manager', 'scope' => 0, 'ceiling' => 'personal', 'until' => '2031-12-31'])['notice']);
        self::assertSame([['role_key' => 'org_manager', 'scope_type' => 'organization', 'valid_to' => '2031-06-30 00:00:00']], $stored($limited));
        // Who manages the organization without a last day, and the administrator of the website, give without one.
        self::assertSame('assigned', $this->step($manager, $own, 'assign', ['role' => 'org_manager', 'scope' => 0, 'ceiling' => 'personal', 'until' => ''])['notice']);
        self::assertSame([['role_key' => 'org_manager', 'scope_type' => 'organization', 'valid_to' => null]], $stored($limited));
        self::assertSame('assigned', $this->step($limited, $second_person, 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'personal', 'until' => ''])['notice']);
    }

    /**
     * Second review of 0.3-D, R-07 and R-08: the last day ends where the next day begins, also where clocks skip
     * midnight; and a mangled field of a form is no value, least of all the widest one.
     */
    public function test_a_last_day_and_mangled_fields(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $camp = $this->event();
        $stored = fn(int $user): array => $this->db->rows('SELECT role_key, scope_type, scope_id, valid_to FROM %i WHERE user_id = %d ORDER BY id ASC', [$this->prefix . 'actor_assignments', $user]);
        // In Cairo the clocks go from 00:00 to 01:00 on 25 April 2031.
        update_option('timezone_string', 'Africa/Cairo');
        [$person, $account] = $this->linked('Synthetic Cairo');
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'public', 'until' => '2031-04-24'])['notice']);
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'public', 'until' => '2031-04-25'])['notice']);
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'public', 'until' => '2031-04-26'])['notice']);
        self::assertSame(['2031-04-24 22:00:00', '2031-04-25 21:00:00', '2031-04-26 21:00:00'], array_column($stored($account), 'valid_to'));
        update_option('timezone_string', 'America/Havana');
        [$person, $account] = $this->linked('Synthetic Havana');
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'viewer', 'scope' => 0, 'ceiling' => 'public', 'until' => '2031-03-08'])['notice']);
        self::assertSame('assigned', $this->step($manager, $person, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'public', 'until' => '2031-03-09'])['notice']);
        self::assertSame(['2031-03-09 05:00:00', '2031-03-10 04:00:00'], array_column($stored($account), 'valid_to'));
        update_option('timezone_string', '');

        // Numbers of a form are digits and nothing else.
        foreach (['-' . $camp, 'abc', $camp . 'abc', ' ' . $camp, '1e3', '0x10', '-0', '', '99999999999999999999', $camp . '.9'] as $scope) {
            [$person, $account] = $this->linked('Synthetic Colleague');
            $before = $this->state();
            self::assertSame(['notice' => 'invalid', 'person' => $person], $this->step($manager, $person, 'assign', ['role' => 'viewer', 'scope' => $scope, 'ceiling' => 'public', 'until' => '']), json_encode($scope));
            self::assertSame(['notice' => 'invalid', 'person' => $person], $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => $scope]), json_encode($scope));
            self::assertSame($before, $this->state(), json_encode($scope));
            self::assertSame([], $stored($account), json_encode($scope));
        }
        $person = $this->person('Synthetic Versioned');
        $before = $this->state();
        foreach (['-1', '1abc', ' 1', '1.9', '+1', '', '1e0'] as $version) {
            self::assertSame(['notice' => 'invalid', 'person' => $person], $this->step($manager, $person, 'update', ['version' => $version, 'name' => 'Synthetic Versioned Changed', 'email' => '']), json_encode($version));
        }
        self::assertSame('stale', $this->step($manager, $person, 'update', ['version' => '0', 'name' => 'Synthetic Versioned Changed', 'email' => ''])['notice']);
        self::assertSame($before, $this->state());
        self::assertSame('saved', $this->step($manager, $person, 'update', ['version' => '01', 'name' => 'Synthetic Versioned Changed', 'email' => ''])['notice']);

        // A field sent as a group is not read as empty: an empty last day would mean "until withdrawn".
        $this->trap();
        $send = fn(int $account, string $person, array $fields): string => $this->send($account, $person, $fields);
        [$person, $account] = $this->linked('Synthetic Colleague');
        $before = $this->state();
        foreach ([['until' => ['2031-01-15']], ['scope' => [(string) $camp]], ['ceiling' => ['public']], ['role' => ['viewer', 'org_manager']], ['step' => ['assign']]] as $group) {
            $answer = $send($manager, $person, $group + ['step' => 'assign', 'role' => 'viewer', 'scope' => '0', 'ceiling' => 'public', 'until' => '2031-01-15']);
            self::assertStringEndsWith('uop_notice=invalid', $answer, json_encode($group));
            self::assertStringNotContainsString('person=', $answer, json_encode($group));
        }
        self::assertSame($before, $this->state());
        self::assertSame([], $stored($account));
        self::assertStringEndsWith('uop_notice=assigned', $send($manager, $person, ['step' => 'assign', 'role' => 'viewer', 'scope' => '0', 'ceiling' => 'public', 'until' => '2031-01-15']));
        self::assertSame([['role_key' => 'viewer', 'scope_type' => 'organization', 'scope_id' => '0', 'valid_to' => '2031-01-16 00:00:00']], $stored($account));
    }

    /** Second review of 0.3-D, R-15: a name is text a person can read. The service refuses the rest, whoever calls it. */
    public function test_a_name_is_plain_text(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $person = $this->person('Synthetic Person');
        $people = $this->kernel->get(PersonService::class);
        $before = $this->state();
        foreach ([" Synthetic Padded", "Synthetic Padded ", "Synthetic\nLine", "Synthetic\tTab", "Synthetic\x00Null", "Synthetic\x7FDelete", "Synthetic \xC3\x28", "\xFF", str_repeat('n', 192), '', ' '] as $name) {
            self::assertSame('InvalidArgumentException: Invalid person display name.', $this->answer(fn() => $people->create(new Actor($manager), $this->scope, $name, null, self::NOW, CorrelationId::generate())), json_encode(bin2hex($name)));
            self::assertSame('InvalidArgumentException: Invalid person display name.', $this->answer(fn() => $people->update(new Actor($manager), $this->scope, PublicId::from_string($person), 1, $name, null, self::NOW, CorrelationId::generate())), json_encode(bin2hex($name)));
        }
        self::assertSame($before, $this->state());
        self::assertSame('done', $this->answer(fn() => $people->update(new Actor($manager), $this->scope, PublicId::from_string($person), 1, str_repeat('ñ', 191), null, self::NOW, CorrelationId::generate())));
    }

    /**
     * Second review of 0.3-D, R-04 and R-10: what the first tests left unguarded. Two organizations with one
     * account, equal names across pages, the log of a representation, archived people as a choice, names that
     * carry markup, and choices that would read alike.
     */
    public function test_what_the_second_review_found_unguarded(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $as_manager = new Actor($manager);
        $set_up = $this->kernel->get(RepresentationService::class);
        $link = fn(string $person, int $account, ?OrgScope $scope = null) => $this->kernel->get(AccountLinkService::class)->link($this->admin, $scope ?? $this->scope, PublicId::from_string($person), $account, self::NOW, CorrelationId::generate());

        // One account is a person in two organizations and represents a child in each.
        $account = $this->account('uop_participant');
        $here = $this->person('Synthetic Here Name');
        $there = $this->person('Synthetic There Name', $this->other);
        $link($here, $account);
        $link($there, $account, $this->other);
        $lonely = $this->person('Synthetic Lonely Here');
        $lonely_account = $this->account('uop_participant');
        $link($lonely, $lonely_account);
        $lonely_there = $this->person('Synthetic Lonely There', $this->other);
        $link($lonely_there, $lonely_account, $this->other);
        $child_here = $this->person('Synthetic Child Here');
        $child_there = $this->person('Synthetic Child There', $this->other);
        $ward_there = $this->person('Synthetic Ward There', $this->other);
        $set_up->set_up($this->admin, $this->other, PublicId::from_string($there), PublicId::from_string($child_there), 'guardian_of', ['registration_manage', 'profile_view'], self::NOW, CorrelationId::generate());
        $set_up->set_up($this->admin, $this->other, PublicId::from_string($lonely_there), PublicId::from_string($ward_there), 'guardian_of', ['profile_view'], self::NOW, CorrelationId::generate());
        self::assertSame([], $this->reading->person($as_manager, $this->scope, PublicId::from_string($here))['represents'], 'Whom the account represents in the other organization is not shown here.');
        self::assertSame([], $this->reading->person($as_manager, $this->scope, PublicId::from_string($lonely))['represents']);
        $set_up->set_up($this->admin, $this->scope, PublicId::from_string($here), PublicId::from_string($child_here), 'guardian_of', ['registration_manage'], self::NOW, CorrelationId::generate());
        self::assertSame(['Synthetic Child Here'], array_column(array_column($this->reading->person($as_manager, $this->scope, PublicId::from_string($here))['represents'], 'subject'), 'name'));
        self::assertSame(['Synthetic Here Name'], array_column(array_column($this->reading->person($as_manager, $this->scope, PublicId::from_string($child_here))['delegations'], 'holder'), 'name'), 'The holder is named as the person of this organization.');
        $html = $this->page($manager, ['person' => $child_here]) . $this->page($manager, ['person' => $here]) . $this->page($manager, ['person' => $lonely]);
        foreach (['Synthetic There Name', 'Synthetic Child There', 'Synthetic Ward There', 'Synthetic Lonely There'] as $foreign) self::assertStringNotContainsString($foreign, $html);

        // The log of a representation names the account that may act from now on.
        [$parent, $parent_account] = $this->linked('Synthetic Parent');
        $child = $this->person('Synthetic Child');
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'profile_view'])['notice']);
        $granted = $this->audit('delegation.granted', $manager);
        self::assertSame([['permission_set' => 'profile_view', 'target' => $parent_account]], array_map(static fn(array $row): array => ['permission_set' => $row['data']['permission_set'] ?? null, 'target' => $row['data']['target_user_id'] ?? null], $granted));
        // The end of the relationship takes the representation with it, and the log names the account again.
        $card = $this->reading->person($as_manager, $this->scope, PublicId::from_string($child));
        self::assertSame('ended', $this->step($manager, $child, 'end', ['relationship' => $card['relationships'][0]['public_id']])['notice']);
        self::assertSame([['reason_code' => 'relationship_ended', 'target_user_id' => $parent_account]], array_column($this->audit('delegation.revoked', $manager), 'data'));

        // An archived person with an account is no choice as a representative, and is not set up as one.
        [$old] = $this->linked('Synthetic Archived Parent');
        $this->db->execute('UPDATE %i SET status = %s, archived_at = %s WHERE public_id = %b', [$this->prefix . 'persons', 'archived', self::NOW, PublicId::from_string($old)->to_binary()]);
        $choice = array_column($this->reading->people($as_manager, $this->scope, '', null, true)['items'], 'name');
        self::assertNotContains('Synthetic Archived Parent', $choice);
        self::assertContains('Synthetic Parent', $choice);
        preg_match('/<select[^>]*name="representative".*?<\/select>/s', $this->page($manager, ['person' => $child]), $select);
        self::assertStringNotContainsString('Synthetic Archived Parent', $select[0] ?? 'no choice');
        self::assertStringContainsString('Synthetic Parent', $select[0] ?? '');
        $before = $this->state();
        self::assertSame('denied', $this->step($manager, $child, 'represent', ['representative' => $old, 'type' => 'guardian_of', 'permissions' => 'profile_view'])['notice']);
        self::assertSame($before, $this->state());

        // Names that carry markup are shown as text, wherever the page names a person.
        $evil = '<img src=x onerror=alert(1)>';
        self::assertSame('represented', $this->step($manager, $child, 'represent', ['representative' => $parent, 'type' => 'guardian_of', 'permissions' => 'profile_view'])['notice']);
        foreach ([$parent, $child] as $index => $named) $this->db->execute('UPDATE %i SET display_name = %s WHERE public_id = %b', [$this->prefix . 'persons', $evil . $index, PublicId::from_string($named)->to_binary()]);
        foreach ([['person' => $child], ['person' => $parent], []] as $query) {
            $html = $this->page($manager, $query);
            self::assertStringNotContainsString('<img', $html, json_encode($query));
            self::assertStringContainsString(esc_html($evil), $html, json_encode($query));
        }

        // Sixty people of one name: every one of them is listed once, page after page.
        $people = $this->kernel->get(PersonService::class);
        for ($i = 0; $i < 60; ++$i) $people->create($this->admin, $this->scope, 'Synthetic Same', null, self::NOW, CorrelationId::generate());
        $ids = [];
        $after = null;
        $pages = 0;
        do {
            $page = $this->reading->people($as_manager, $this->scope, 'Synthetic Same', $after);
            $ids = [...$ids, ...array_column($page['items'], 'public_id')];
            $after = null === $page['next_cursor'] ? null : PublicId::from_string($page['next_cursor']);
            ++$pages;
        } while (null !== $after && $pages < 20);
        self::assertCount(60, $ids);
        self::assertCount(60, array_unique($ids));
        self::assertGreaterThan(1, $pages);

        // Two people of one name with an account each, and two events of one title: the choices tell them apart.
        $twin_a = $this->person('Synthetic Twin', null, 'twin-a@example.invalid');
        $twin_b = $this->person('Synthetic Twin');
        $twin_accounts = [$this->account('uop_participant'), $this->account('uop_participant')];
        $link($twin_a, $twin_accounts[0]);
        $link($twin_b, $twin_accounts[1]);
        $camps = [];
        foreach ([1, 2] as $n) {
            $post = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic twin camp', 'post_status' => 'draft'], true);
            $this->kernel->get(EventService::class)->configure($this->admin, $this->scope, $post, 'UTC', self::NOW, CorrelationId::generate());
            $camps[] = $post;
        }
        $third = $this->person('Synthetic Third Child');
        preg_match('/<select[^>]*name="representative".*?<\/select>/s', $this->page($manager, ['person' => $third]), $select);
        foreach ($twin_accounts as $account) self::assertStringContainsString('>Synthetic Twin (account “' . get_userdata($account)->user_login . '”)</option>', $select[0] ?? '');
        preg_match_all('/<option[^>]*>([^<]*)<\/option>/', $select[0] ?? '', $options);
        self::assertSame($options[1], array_unique($options[1]), 'No two people read alike.');
        foreach ($options[1] as $option) self::assertMatchesRegularExpression('/ \(account “[^”]+”\)$/', $option, 'Every choice names its account.');
        preg_match('/<select[^>]*name="scope".*?<\/select>/s', $this->page($manager, ['person' => $twin_a]), $select);
        foreach ($camps as $post) self::assertStringContainsString('>Synthetic twin camp (event no. ' . $post . ')</option>', $select[0] ?? '');
        preg_match_all('/<option[^>]*>([^<]*)<\/option>/', $select[0] ?? '', $options);
        self::assertSame($options[1], array_unique($options[1]), 'No two choices read alike.');
    }

    /**
     * Recheck of 0.3-D, N-02, N-03 and N-05: the account that gets access is named wherever somebody chooses or
     * reads who represents; who is a person or acts for one opens no further way to that person; and the parts of
     * the rules 18 and 19 that no test held (one event only, a period that is over, the administrator of the website).
     */
    public function test_what_the_recheck_found(): void {
        $delegations = $this->kernel->get(DelegationService::class);
        $links = $this->kernel->get(AccountLinkService::class);
        $manager = $this->responsible('org_manager', 'medical');
        $represent = fn(int $as, string $for, string $who, string $permissions = 'registration_manage'): string => $this->step($as, $for, 'represent', ['representative' => $who, 'type' => 'guardian_of', 'permissions' => $permissions])['notice'];

        // N-03: a staff member gives the person of a second account the name and address of a mother without an account.
        $staff = $this->responsible('staff');
        [$second_person, $second] = $this->linked('Synthetic Second Account');
        $this->person('Synthetic Anna Example', null, 'anna@example.invalid');
        $child = $this->person('Synthetic Child Example');
        self::assertSame('saved', $this->step($staff, $second_person, 'update', ['version' => 2, 'name' => 'Synthetic Anna Example', 'email' => 'anna@example.invalid'])['notice']);
        $login = get_userdata($second)->user_login;
        $page = $this->page($manager, ['person' => $child]);
        preg_match('/<select[^>]*name="representative".*?<\/select>/s', $page, $select);
        self::assertSame(1, substr_count($select[0] ?? '', 'Synthetic Anna Example'), 'Only the person with an account is a choice.');
        self::assertStringContainsString('>Synthetic Anna Example (account “' . $login . '”)</option>', $select[0] ?? '');
        self::assertStringContainsString('each with the login name of that account', $page);
        $logins = fn(int $as): array => array_column($this->reading->people(new Actor($as), $this->scope, 'Synthetic Anna', null, true)['items'], 'login');
        self::assertSame([$login], $logins($manager));
        self::assertSame([null], $logins($staff), 'Who gives no responsibilities does not read login names.');
        self::assertSame([null, null], array_column($this->reading->people(new Actor($manager), $this->scope, 'Synthetic Anna')['items'], 'login'), 'The list of people names no accounts.');
        self::assertSame('represented', $represent($manager, $child, $second_person));
        self::assertStringContainsString('Synthetic Anna Example</a> (account “' . $login . '”)', $this->page($manager, ['person' => $child]));
        self::assertStringNotContainsString($login, $this->page($staff, ['person' => $child]));

        // N-02: a manager who is a parent. For the own person and for the child the account acts for, somebody else opens further ways.
        $parent = $this->responsible('org_manager', 'medical');
        $own = $this->person('Synthetic Manager Mother');
        $links->link($this->admin, $this->scope, PublicId::from_string($own), $parent, self::NOW, CorrelationId::generate());
        $kid = $this->person('Synthetic Manager Kid');
        [$partner_person, $partner] = $this->linked('Synthetic Partner');
        $loose = $this->account('uop_participant');
        self::assertSame('represented', $represent($parent, $kid, $partner_person, 'profile_view'), 'Before the own representation the kid is a person like every other.');
        self::assertSame('represented', $represent($manager, $kid, $own));
        $before = $this->state();
        self::assertSame('own_account', $represent($parent, $kid, $partner_person, 'profile_edit'));
        self::assertSame('own_account', $represent($parent, $own, $partner_person, 'profile_edit'));
        self::assertSame('own_account', $this->step($parent, $kid, 'link', ['account' => get_userdata($loose)->user_login])['notice']);
        $refusal = 'A person of the own account needs a second manager for this.';
        foreach ([$kid, $own] as $subject) {
            self::assertSame('RuntimeException: ' . $refusal, $this->answer(fn() => $delegations->grant(new Actor($parent), $this->scope, $loose, PublicId::from_string($subject), 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate())));
            self::assertSame('AccessDeniedException: ' . $refusal, $this->answer(fn() => $this->kernel->get(RepresentationService::class)->set_up(new Actor($parent), $this->scope, PublicId::from_string($partner_person), PublicId::from_string($subject), 'guardian_of', ['profile_edit'], self::NOW, CorrelationId::generate())));
        }
        self::assertSame('RuntimeException: ' . $refusal, $this->answer(fn() => $links->link(new Actor($parent), $this->scope, PublicId::from_string($kid), $loose, self::NOW, CorrelationId::generate())));
        self::assertSame($before, $this->state());
        self::assertSame('represented', $represent($manager, $kid, $partner_person, 'profile_edit'), 'Somebody else does it.');
        self::assertSame('linked', $this->step($manager, $kid, 'link', ['account' => get_userdata($loose)->user_login])['notice']);

        // N-05: a delegation for one event only, and one whose period is over, bind like every other (number 18).
        $worker = $this->responsible('staff');
        $camp = $this->event();
        $at_event = $this->person('Synthetic Event Child');
        $over = $this->person('Synthetic Past Child');
        $free = $this->person('Synthetic Free Child');
        $delegations->grant($this->admin, $this->scope, $worker, PublicId::from_string($at_event), 'registration_manage', 'event', $camp, null, self::NOW, CorrelationId::generate());
        $delegations->grant($this->admin, $this->scope, $worker, PublicId::from_string($over), 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate(), ValidityWindow::between(null, '2031-01-01 00:00:00', self::NOW));
        self::assertSame(1, $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND actor_user_id = %d AND subject_person_id = %d', [$this->prefix . 'delegations', '2000-01-01 00:00:00', $this->scope->id, $worker, (int) $this->row($over)['id']]));
        $before = $this->state();
        foreach ([$at_event, $over] as $bound) {
            self::assertFalse($this->reading->person(new Actor($worker), $this->scope, PublicId::from_string($bound))['may']['edit']);
            self::assertSame('denied', $this->step($worker, $bound, 'update', ['version' => 1, 'name' => 'Synthetic Renamed', 'email' => ''])['notice']);
        }
        self::assertSame($before, $this->state());
        self::assertSame('saved', $this->step($worker, $free, 'update', ['version' => 1, 'name' => 'Synthetic Free Renamed', 'email' => ''])['notice']);

        // N-05: the administrator of the website is exempt, also where the own account is the one that acts (numbers 9, 17 and 18).
        $admin = $this->admin->user_id;
        $admin_person = $this->person('Synthetic Administrator Parent');
        self::assertSame('linked', $this->step($admin, $admin_person, 'link', ['account' => get_userdata($admin)->user_login])['notice']);
        $admin_child = $this->person('Synthetic Administrator Child');
        self::assertSame('represented', $represent($admin, $admin_child, $admin_person, 'registration_manage,profile_view'));
        self::assertSame('represented', $represent($admin, $admin_child, $partner_person, 'profile_view'));
        self::assertSame('done', $this->answer(fn() => $delegations->grant($this->admin, $this->scope, $partner, PublicId::from_string($admin_child), 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate())));
        self::assertSame('linked', $this->step($admin, $admin_child, 'link', ['account' => get_userdata($this->account('uop_participant'))->user_login])['notice']);
        $card = $this->reading->person($this->admin, $this->scope, PublicId::from_string($admin_child));
        $own_grants = array_values(array_filter($card['delegations'], static fn(array $grant): bool => $admin_person === ($grant['holder']['public_id'] ?? null)));
        $own_edges = array_values(array_filter($card['relationships'], static fn(array $edge): bool => $admin_person === $edge['other']['public_id']));
        self::assertCount(2, $own_grants);
        self::assertCount(1, $own_edges);
        self::assertSame('revoked', $this->step($admin, $admin_child, 'revoke', ['delegation' => $own_grants[0]['public_id']])['notice']);
        self::assertSame('ended', $this->step($admin, $admin_child, 'end', ['relationship' => $own_edges[0]['public_id']])['notice'], 'One delegation of the own account still rested on it.');
        self::assertFalse($this->kernel->get(\UOP\Infrastructure\Database\DelegationRepository::class)->represents($this->scope, $admin, (int) $this->row($admin_child)['id']));

        // N-05: only a responsibility for the whole organization counts as the own period (number 19).
        $limited = $this->account('uop_org_manager');
        $assignments = $this->kernel->get(AssignmentService::class);
        $assignments->grant($this->admin, $this->scope, $limited, 'org_manager', 'organization', 0, 'personal', self::NOW, CorrelationId::generate(), ValidityWindow::between(null, '2031-06-30 00:00:00', self::NOW));
        $assignments->grant($this->admin, $this->scope, $limited, 'org_manager', 'event', $camp, 'personal', self::NOW, CorrelationId::generate());
        [$colleague] = $this->linked('Synthetic Colleague Of Limited', 'uop_staff');
        $before = $this->state();
        self::assertSame('outlast', $this->step($limited, $colleague, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'personal', 'until' => ''])['notice']);
        self::assertSame('outlast', $this->step($limited, $colleague, 'assign', ['role' => 'staff', 'scope' => $camp, 'ceiling' => 'personal', 'until' => ''])['notice']);
        self::assertSame($before, $this->state());
        self::assertSame('assigned', $this->step($limited, $colleague, 'assign', ['role' => 'staff', 'scope' => 0, 'ceiling' => 'personal', 'until' => '2031-06-29'])['notice']);
    }
}
