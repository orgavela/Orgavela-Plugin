<?php
namespace UOP\Tests\Integration;

use RuntimeException;
use Throwable;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Application\Event\EventService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, DelegationService, PersonService, RelationshipService, RepresentationService};
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Application\Query\PersonReadService;
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Installer, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{EventPostType, PersonScreen};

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

    /** The page as an account sees it. */
    private function page(int $account, array $query = []): string {
        wp_set_current_user($account);
        $_GET = array_map('strval', $query);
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
            'Parent or guardian', 'name="step" value="update"', 'name="step" value="link"', 'name="step" value="end"', 'name="step" value="revoke"', 'name="step" value="represent"', 'name="version" value="1"',
            '<label for="uop-person-name">Full name</label>', '<label for="uop-person-account">Login name or e-mail address of the account</label>', '<label for="uop-represent-person">Person who represents</label>',
            'A responsibility is given to an account. Link an account first.', 'aria-label="End the relationship with Synthetic Mother: The person named is parent or guardian of this person."'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        // The colleague and the mother have accounts and can represent; the child itself is not offered.
        self::assertSame(1, preg_match('/<select id="uop-represent-person"[^>]*>(.*?)<\/select>/s', $html, $choice));
        self::assertStringContainsString('>Synthetic Colleague</option>', $choice[1]);
        self::assertStringContainsString('>Synthetic Mother</option>', $choice[1]);
        self::assertStringNotContainsString('Synthetic Child', $choice[1]);
        self::assertStringNotContainsString('name="step" value="assign"', $html, 'No responsibility without an account.');
        $this->assert_well_formed($html, $manager, $ids['child']);
        // The page of the colleague: the account by name, the responsibility for the camp, and that the role of WordPress is there.
        $html = $this->page($manager, ['person' => $ids['colleague']]);
        foreach (['This person is linked to the WordPress account “' . get_userdata($colleague_account)->user_login . '”.', '<th scope="row">Staff</th>', get_the_title($camp), '>Present<', 'name="step" value="unassign"', 'name="step" value="assign"', 'name="step" value="unlink"',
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
        self::assertSame(['edit' => false, 'link' => false, 'delegate' => false, 'revoke' => false, 'assign' => false], $this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['child']))['may']);
        self::assertNull($this->reading->person($as_mother, $this->scope, PublicId::from_string($ids['colleague'])));
        self::assertSame('denied', $this->step($mother_account, $ids['child'], 'update', ['version' => 1, 'name' => 'Renamed', 'email' => ''])['notice'], 'Name and address are entered by the organization.');
        self::assertSame('unavailable', $this->step($mother_account, $ids['colleague'], 'update', ['version' => 1, 'name' => 'Renamed', 'email' => ''])['notice']);
        self::assertSame($before, $this->state());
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
        // Nobody removes the link of their own account: with it the account would stop counting as the person (ADR 315, numbers 9 and 15).
        self::assertSame(['notice' => 'denied', 'person' => $person], $this->step($account, $person, 'unlink'));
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
        // The account has no role of WordPress with rights: the page says that the responsibility has no effect yet.
        $html = $this->page($manager, ['person' => $person]);
        self::assertSame(2, substr_count($html, 'Missing. Until an administrator of the website gives the account the role'));
        self::assertStringContainsString('the role “UOP Staff” in WordPress', $html);
        self::assertStringContainsString('the role “UOP Viewer” in WordPress', $html);
        self::assertStringContainsString(wp_date((string) get_option('date_format'), strtotime('2031-01-15 12:00:00 UTC')), $html);
        self::assertSame('DENY_CAPABILITY', $this->policy->can(new Actor($account), 'person.view', new PolicyObject($this->scope->id, 'organization', $this->scope->id))->reason);
        self::assertSame(['subscriber'], get_userdata($account)->roles, 'The plugin gives no role of WordPress.');
        // The administrator of the website gives the role; from then on the responsibility works and the page says so.
        (new \WP_User($account))->set_role('uop_staff');
        $html = $this->page($manager, ['person' => $person]);
        self::assertSame(0, substr_count($html, 'Missing. Until'));
        self::assertSame(2, substr_count($html, '<td>Present</td>'));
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
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp])['notice']);
        self::assertSame(['revoked', 'active'], array_column($stored(), 'status'));
        self::assertSame('gone', $this->step($manager, $person, 'unassign', ['role' => 'staff', 'scope' => $camp])['notice']);
        self::assertSame('gone', $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => $camp])['notice'], 'The viewer role is for the organization, not for the camp.');
        self::assertSame('unassigned', $this->step($manager, $person, 'unassign', ['role' => 'viewer', 'scope' => 0])['notice']);
        self::assertSame(['revoked', 'revoked'], array_column($stored(), 'status'));
        self::assertCount(2, $this->audit('assignment.revoked', $manager));
        self::assertFalse($this->reading->may_list(new Actor($account), $this->scope));
        self::assertStringContainsString('The account of this person has no responsibility.', $this->page($manager, ['person' => $person]));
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
        self::assertStringContainsString('name="step" value="end"', $html);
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

    /** A form of the page counts only with its signature for this account and this person; then the services decide. */
    public function test_a_form_of_the_page_needs_its_signature(): void {
        $manager = $this->responsible('org_manager', 'medical');
        $viewer = $this->responsible('viewer');
        $person = $this->person('Synthetic Person');
        $second = $this->person('Synthetic Second');
        add_filter('wp_die_handler', static fn(): \Closure => static function (): void { throw new RuntimeException('died'); }, PHP_INT_MAX);
        add_filter('wp_redirect', static function ($location): void { throw new RuntimeException('to ' . $location); }, PHP_INT_MAX);
        $send = function (int $account, string $person, ?string $signature, array $fields) {
            wp_set_current_user($account);
            $_POST = ['action' => PersonScreen::ACTION, 'person' => $person] + $fields;
            if (null !== $signature) $_POST['_wpnonce'] = $signature;
            $_REQUEST = $_POST;
            try { $this->screen->handle(); } catch (RuntimeException $stopped) { return $stopped->getMessage(); } finally { $_POST = []; $_REQUEST = []; }
            return 'went on';
        };
        $sign = static function (int $account, string $person): string {
            wp_set_current_user($account);
            return wp_create_nonce(PersonScreen::ACTION . '_' . $person);
        };
        $change = ['step' => 'update', 'version' => '1', 'name' => '  Synthetic <b>Renamed</b>  ', 'email' => ' renamed@example.invalid '];
        $before = $this->state();
        self::assertSame('died', $send($manager, $person, null, $change));
        self::assertSame('died', $send($manager, $person, 'forged', $change));
        self::assertSame('died', $send($manager, $person, $sign($manager, $second), $change), 'The signature for another person.');
        self::assertSame('died', $send($manager, $person, $sign($manager, ''), $change), 'The signature of the form for a new person.');
        self::assertSame('died', $send($manager, $person, $sign($viewer, $person), $change), 'The signature of another account.');
        self::assertSame('died', $send($manager, '', $sign($manager, $person), ['step' => 'create', 'name' => 'Synthetic Forged', 'email' => '']));
        self::assertSame($before, $this->state());
        // A valid signature is no right.
        $answer = $send($viewer, $person, $sign($viewer, $person), $change);
        self::assertStringContainsString('uop_notice=denied', $answer);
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
        self::assertSame(1, preg_match('/person=([0-9a-f-]{36})&uop_notice=created$/', $answer, $created));
        self::assertSame('Synthetic New', $this->row($created[1])['display_name']);
        // Several rights for a representative arrive as a list; anything else in it is dropped by the service as a whole.
        [$parent] = $this->linked('Synthetic Parent');
        $answer = $send($manager, $second, $sign($manager, $second), ['step' => 'represent', 'representative' => $parent, 'type' => 'guardian_of', 'permissions' => ['registration_manage', 'profile_edit']]);
        self::assertStringContainsString('uop_notice=represented', $answer);
        self::assertCount(2, $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($second))['delegations']);
        $answer = $send($manager, $person, $sign($manager, $person), ['step' => 'represent', 'representative' => $parent, 'type' => 'guardian_of', 'permissions' => ['registration_manage', ['nested'], 'Everything!']]);
        self::assertStringContainsString('uop_notice=representation', $answer);
        self::assertSame([], $this->reading->person(new Actor($manager), $this->scope, PublicId::from_string($person))['delegations']);
        // An address without a notice it knows shows none; a field sent as a list counts as empty.
        self::assertStringNotContainsString('notice-', $this->page($manager, ['uop_notice' => 'anything']));
        self::assertStringContainsString('notice-success', $this->page($manager, ['person' => $person, 'uop_notice' => 'saved']));
        self::assertStringContainsString('notice-info', $this->page($manager, ['person' => $person, 'uop_notice' => 'unchanged']));
        self::assertStringContainsString('notice-error', $this->page($manager, ['person' => $person, 'uop_notice' => 'stale']));

        // The page is in the menu for who holds the right of WordPress; what is shown is decided when it is opened.
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        global $menu;
        $this->screen->register_hooks();
        self::assertContains('uop_notice', apply_filters('removable_query_args', ['kept']));
        self::assertSame(1, count(array_keys(apply_filters('removable_query_args', ['kept', 'uop_notice']), 'uop_notice', true)));
        self::assertNotFalse(has_action('admin_post_' . PersonScreen::ACTION, [$this->screen, 'handle']));
        self::assertFalse(has_action('admin_post_nopriv_' . PersonScreen::ACTION));
        wp_set_current_user($manager);
        $this->screen->add_page();
        $entry = array_values(array_filter($menu ?? [], static fn(array $item): bool => PersonScreen::PAGE === $item[2]));
        self::assertSame(['People', 'uop_view_people'], [$entry[0][0] ?? null, $entry[0][1] ?? null]);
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
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        foreach (['<h1>Personen</h1>', '>Nach Namen suchen</label>', '>Person anlegen</h2>', '>E-Mail-Adresse</th>', '>Verknüpft</td>', '>Kein Konto</td>', 'Die Person wurde angelegt.'] as $expected) self::assertStringContainsString($expected, $list);
        foreach (['<h3>Vertretung</h3>', 'Die Vertretung wurde eingerichtet.', 'Die genannte Person ist Elternteil oder sorgeberechtigt für diese Person.', '>Vertretung einrichten</h4>', '>Name und Adresse speichern</button>', 'Die Person zu Veranstaltungen anmelden und diese Anmeldungen verwalten', 'aria-label="Beziehung zu Synthetic Parent beenden: Die genannte Person ist Elternteil oder sorgeberechtigt für diese Person."'] as $expected) self::assertStringContainsString($expected, $of_child);
        foreach (['<h3>Zuständigkeiten</h3>', 'Für das eigene Konto richtet das niemand selbst ein.', '<th scope="row">Mitarbeit</th>', 'die Rolle „UOP Mitarbeit“ gibt', '>Verknüpfung lösen</button>', '>Zuständigkeit vergeben</h4>', '>Persönlich</option>', '<h4>Diese Person handelt für</h4>'] as $expected) self::assertStringContainsString($expected, $of_parent);
        foreach (['People', 'Add a person', 'Responsibilities', 'Representation', 'Withdraw', 'Whole organization', 'Until', 'Staff', 'Take away', 'not shown'] as $english) {
            foreach ([$list, $of_child, $of_parent] as $html) self::assertStringNotContainsString($english, $html, $english);
        }
    }
}
