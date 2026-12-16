<?php
namespace UOP\Tests\Integration;

use UOP\Application\Event\EventService;
use UOP\Application\Identity\{AssignmentService, RoleMirror};
use UOP\Application\Policy\{Actor, CapabilityRegistry};
use UOP\Core\{Bootstrap, Clock, CorrelationId, Kernel, PublicId, SqlTime, SystemClock, ValidityWindow};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AccountRoles, Installer, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{AdminMenu, ConsentScreen, EventPostType, EventScreen, FieldScreen, FormScreen, PersonScreen};

/**
 * Roadmap package 0.3-G on the booted plugin (ADR 322): the one menu with its first page, the numbers above
 * the list of events, and the roles of WordPress that follow the responsibilities of an account. With
 * WordPress roles, a second organization and a real database. Synthetic data only.
 */
final class MenuAndRolesTest extends IntegrationTestCase {
    private WpdbConnection $db;
    private OrgScope $scope;
    private OrgScope $other;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;
    private AssignmentService $assignments;
    private string $now;
    /** What WordPress took the request for before a test said otherwise. */
    private ?string $pagenow = null;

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
        // The time of the tests is the time of the clock: what holds, begins or ends is asked against it.
        $this->now = SqlTime::now(new SystemClock());
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', $this->now, $this->now]);
        $this->other = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->admin = new Actor($this->account('administrator'));
        $this->assignments = $this->kernel->get(AssignmentService::class);
    }

    protected function tearDown(): void {
        wp_set_current_user(0);
        remove_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        $_GET = [];
        remove_all_filters('wp_die_handler');
        unset($GLOBALS['menu'], $GLOBALS['submenu'], $GLOBALS['_wp_submenu_nopriv'], $GLOBALS['_wp_menu_nopriv'], $GLOBALS['_wp_nopriv_pages'], $GLOBALS['admin_page_hooks'], $GLOBALS['_registered_pages'], $GLOBALS['_parent_pages'], $GLOBALS['_wp_real_parent_file'], $GLOBALS['current_screen'], $GLOBALS['plugin_page'], $GLOBALS['typenow'], $GLOBALS['parent_file']);
        if (null !== $this->pagenow) $GLOBALS['pagenow'] = $this->pagenow;
        Bootstrap::deactivate();
    }

    /** @return array{cost: int} The test accounts never log in; a cheap password hash keeps creating them fast. */
    public static function cheap_hash(): array {
        return ['cost' => 4];
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_g_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'g_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** An event of an organization, set up by the administrator. */
    private function event(string $status = 'draft', ?OrgScope $scope = null): int {
        $post = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic camp ' . bin2hex(random_bytes(3)), 'post_status' => $status], true);
        self::assertIsInt($post);
        $this->kernel->get(EventService::class)->configure($this->admin, $scope ?? $this->scope, $post, 'UTC', $this->now, CorrelationId::generate());
        return $post;
    }

    private function give(int $account, string $role, int $event = 0, ?OrgScope $scope = null, ?ValidityWindow $window = null): void {
        $this->assignments->grant($this->admin, $scope ?? $this->scope, $account, $role, $event ? 'event' : 'organization', $event, 'personal', $this->now, CorrelationId::generate(), $window);
    }

    private function take(int $account, string $role, int $event = 0, ?OrgScope $scope = null): void {
        $this->assignments->revoke_grant($this->admin, $scope ?? $this->scope, $account, $role, $event ? 'event' : 'organization', $event, $this->now, CorrelationId::generate());
    }

    /** @return list<string> The roles of an account as WordPress has them stored. */
    private function roles(int $account): array {
        clean_user_cache($account);
        return array_values((new \WP_User($account))->roles);
    }

    /** @return string|false The moment noted with an account, as stored. */
    private function due(int $account) {
        global $wpdb;
        $rows = $this->db->rows('SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s', [$wpdb->usermeta, $account, $wpdb->prefix . RoleMirror::DUE]);
        return $rows ? (string) $rows[0]['meta_value'] : false;
    }

    private static function later(string $moment, string $by): string {
        return (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->modify($by)->format('Y-m-d H:i:s');
    }

    private function mirror_at(string $moment): RoleMirror {
        // This one stands in the place of the one the plugin runs, which reads the real time and would put right
        // what a clock of the test has just changed.
        $running = $this->kernel->get(RoleMirror::class);
        foreach (['set_user_role', 'add_user_role', 'remove_user_role'] as $hook) remove_action($hook, [$running, 'restore'], 10);
        $clock = new class($moment) implements Clock {
            public function __construct(private string $moment) {}
            public function now(): \DateTimeImmutable { return new \DateTimeImmutable($this->moment, new \DateTimeZone('UTC')); }
        };
        return new RoleMirror($this->kernel->get(AccountRoles::class), $clock);
    }

    /**
     * ADR 322 no. 3: with a responsibility the account gets the role of the same name in WordPress, in addition
     * to what it has; with the last responsibility of the kind, in whatever organization, the role goes. A role
     * given by hand for which the account never had a responsibility is left alone.
     */
    public function test_the_role_of_wordpress_follows_the_responsibilities(): void {
        $camp = $this->event();
        $account = $this->account('subscriber');
        $reads = $this->kernel->get(AccountRoles::class);
        self::assertSame(['in_force' => [], 'known' => [], 'next' => null], $reads->of($account, $this->now));
        self::assertFalse(user_can($account, 'uop_view_people'));

        $this->give($account, 'staff');
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($account));
        self::assertTrue(user_can($account, 'uop_view_people'));
        self::assertFalse($this->due($account), 'A responsibility without a first or last day leaves nothing to wait for.');
        $this->give($account, 'staff', $camp);
        $this->give($account, 'viewer');
        $this->give($account, 'viewer', 0, $this->other);
        self::assertSame(['subscriber', 'uop_staff', 'uop_viewer'], $this->roles($account));
        self::assertSame(['in_force' => ['staff', 'viewer'], 'known' => ['staff', 'viewer'], 'next' => null], $reads->of($account, $this->now));
        // One of two goes: the role stays. A role holds for the website, so the other organization counts as well.
        $this->take($account, 'staff');
        $this->take($account, 'viewer');
        self::assertSame(['subscriber', 'uop_staff', 'uop_viewer'], $this->roles($account));
        $this->take($account, 'staff', $camp);
        self::assertSame(['subscriber', 'uop_viewer'], $this->roles($account));
        $this->take($account, 'viewer', 0, $this->other);
        self::assertSame(['subscriber'], $this->roles($account), 'What the account had before stays.');
        self::assertSame(['in_force' => [], 'known' => ['staff', 'viewer'], 'next' => null], $reads->of($account, $this->now));
        self::assertFalse(user_can($account, 'uop_view_people'));

        // A role an administrator gave by hand: it stays while no responsibility for it was ever given, and it is no responsibility.
        $by_hand = $this->account('uop_event_manager');
        $this->give($by_hand, 'staff');
        self::assertSame(['uop_event_manager', 'uop_staff'], $this->roles($by_hand));
        $this->take($by_hand, 'staff');
        self::assertSame(['uop_event_manager'], $this->roles($by_hand));
        // Once a responsibility for it was given, the role belongs to the responsibilities: it goes with the last of them.
        $this->give($by_hand, 'event_manager', $camp);
        $this->take($by_hand, 'event_manager', $camp);
        self::assertSame([], $this->roles($by_hand));

        // The administrator of the website stays one, with a responsibility and after it.
        $second = $this->account('administrator');
        $this->give($second, 'org_manager');
        self::assertSame(['administrator', 'uop_org_manager'], $this->roles($second));
        $this->take($second, 'org_manager');
        self::assertSame(['administrator'], $this->roles($second));

        // A grant that is refused changes no role: the mirror follows what is stored, not what was asked for.
        $stranger = $this->account('subscriber');
        try {
            $this->assignments->grant(new Actor($stranger), $this->scope, $stranger, 'org_manager', 'organization', 0, 'personal', $this->now, CorrelationId::generate());
            self::fail('Nobody gives themselves a responsibility.');
        } catch (\RuntimeException) {
            self::assertSame(['subscriber'], $this->roles($stranger));
        }
        // No role of the plugin carries a right of WordPress beyond reading and, for the two that write events, adding pictures.
        foreach (array_keys(CapabilityRegistry::roles()) as $key) {
            $beyond = array_values(array_filter(array_keys(array_filter(get_role('uop_' . $key)->capabilities)), static fn(string $right): bool => !str_starts_with($right, 'uop_')));
            sort($beyond);
            self::assertSame(in_array($key, ['org_manager', 'event_manager'], true) ? ['read', 'upload_files'] : ['read'], $beyond, $key);
        }
    }

    /**
     * ADR 322 no. 3: a responsibility with a first or a last day changes the role when the account comes back
     * after that moment. The moment is noted with the account; before it nothing is read and nothing changes,
     * and no background run is needed.
     */
    public function test_a_first_and_a_last_day_take_effect_when_the_account_comes_back(): void {
        global $wpdb;
        $account = $this->account('subscriber');
        $begins = self::later($this->now, '+2 days');
        $ends = self::later($this->now, '+5 days');
        $this->give($account, 'event_manager', 0, null, ValidityWindow::between($begins, $ends, $this->now));
        self::assertSame(['subscriber'], $this->roles($account), 'A responsibility that has not begun gives no role yet.');
        self::assertSame($begins, $this->due($account));
        // A responsibility without a day changes nothing about the moment to wait for; an earlier one moves it forward.
        $this->give($account, 'viewer');
        self::assertSame($begins, $this->due($account));
        $sooner = self::later($this->now, '+1 day');
        $this->give($account, 'staff', 0, null, ValidityWindow::between(null, $sooner, $this->now));
        self::assertSame(['subscriber', 'uop_viewer', 'uop_staff'], $this->roles($account));
        self::assertSame($sooner, $this->due($account));

        // The account comes back before anything is due: nothing is read from the tables of the plugin, nothing changes.
        wp_set_current_user($account);
        $mirror = $this->mirror_at(self::later($sooner, '-1 second'));
        $mirror->watch();
        $queries = $wpdb->num_queries;
        $mirror->watch();
        self::assertSame($queries, $wpdb->num_queries);
        self::assertSame(['subscriber', 'uop_viewer', 'uop_staff'], array_values(wp_get_current_user()->roles));
        // After the last day of the first responsibility: the role is gone in this very request, and the next moment is noted.
        self::assertTrue(current_user_can('uop_edit_people'));
        $this->mirror_at($sooner)->watch();
        self::assertSame(['subscriber', 'uop_viewer'], array_values(wp_get_current_user()->roles));
        self::assertFalse(current_user_can('uop_edit_people'));
        self::assertTrue(current_user_can('uop_view_people'));
        self::assertSame($begins, $this->due($account));
        // The first day of the next one: the role comes, again without anything else running.
        self::assertFalse(current_user_can('uop_manage_events'));
        $this->mirror_at(self::later($begins, '+1 hour'))->watch();
        self::assertSame(['subscriber', 'uop_viewer', 'uop_event_manager'], array_values(wp_get_current_user()->roles));
        self::assertTrue(current_user_can('uop_manage_events'));
        self::assertSame($ends, $this->due($account));
        // After its last day nothing is left to wait for: the note goes.
        $this->mirror_at(self::later($ends, '+1 year'))->watch();
        self::assertSame(['subscriber', 'uop_viewer'], array_values(wp_get_current_user()->roles));
        self::assertFalse($this->due($account));
        wp_set_current_user(0);
        self::assertSame(['subscriber', 'uop_viewer'], $this->roles($account), 'Stored, not only changed for the request.');

        // A responsibility that is withdrawn before its last day leaves no moment behind: nothing begins or ends any more.
        $short = $this->account('subscriber');
        $this->give($short, 'staff', 0, null, ValidityWindow::between(null, $ends, $this->now));
        self::assertSame($ends, $this->due($short));
        $this->take($short, 'staff');
        self::assertSame(['subscriber'], $this->roles($short));
        self::assertFalse($this->due($short));

        // Somebody else comes back: the roles of this account are not theirs to change, and nobody who is not signed in is looked at.
        $late = $this->account('subscriber');
        $this->give($late, 'staff', 0, null, ValidityWindow::between(null, $sooner, $this->now));
        wp_set_current_user($account);
        $this->mirror_at($ends)->watch();
        wp_set_current_user(0);
        $this->mirror_at($ends)->watch();
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($late));
        // The plugin as it runs is attached to the moment WordPress learns who is asking, and reads the same note.
        self::assertNotFalse(has_action('set_current_user', [$this->kernel->get(RoleMirror::class), 'watch']));
        self::assertNotFalse(has_action('init', [$this->kernel->get(RoleMirror::class), 'watch']));
        update_user_option($late, RoleMirror::DUE, self::later($this->now, '-1 minute'));
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE user_id = %d', [$this->prefix . 'actor_assignments', self::later($this->now, '-1 minute'), $late]);
        wp_set_current_user($late);
        self::assertSame(['subscriber'], array_values(wp_get_current_user()->roles));
        self::assertFalse(current_user_can('uop_view_people'));
        wp_set_current_user(0);
        self::assertFalse($this->due($late));
    }

    /**
     * Second review of 0.3-G, T-02: responsibilities from before the plugin kept the roles itself. The roles of
     * their accounts are brought up to date once, when the website moves to the newer set of rights; nothing
     * waits for somebody to give or withdraw a responsibility.
     */
    public function test_an_updated_website_brings_the_roles_of_earlier_responsibilities_up_to_date(): void {
        global $wpdb;
        $row = function (int $account, string $role, ?string $from, ?string $to, string $status = 'active'): void {
            // Written as before 0.3-G: no role given, no moment noted.
            $this->db->execute('INSERT INTO %i (organization_id, user_id, role_key, scope_type, scope_id, sensitivity_ceiling, status, valid_from, valid_to, created_at, updated_at) VALUES (%d, %d, %s, %s, 0, %s, %s, NULLIF(%s, \'\'), NULLIF(%s, \'\'), %s, %s)',
                [$this->prefix . 'actor_assignments', $this->scope->id, $account, $role, 'organization', 'personal', $status, (string) $from, (string) $to, $this->now, $this->now]);
        };
        // Ran out, and the role an administrator gave by hand at the time is still there.
        $ran_out = $this->account('subscriber');
        (new \WP_User($ran_out))->add_role('uop_event_manager');
        $row($ran_out, 'event_manager', null, self::later($this->now, '-1 day'));
        // In force, and nobody ever gave the role.
        $forgotten = $this->account('subscriber');
        $row($forgotten, 'staff', null, null);
        // Begins later.
        $begins = self::later($this->now, '+2 days');
        $coming = $this->account('subscriber');
        $row($coming, 'viewer', $begins, null);
        // Withdrawn long ago, with a last day that never came: nothing to wait for.
        $withdrawn = $this->account('subscriber');
        (new \WP_User($withdrawn))->add_role('uop_staff');
        $row($withdrawn, 'staff', null, self::later($this->now, '+9 days'), 'revoked');
        // A role by hand without any responsibility is none of the plugin's business.
        $by_hand = $this->account('uop_viewer');
        self::assertSame([['subscriber', 'uop_event_manager'], ['subscriber'], ['subscriber'], ['subscriber', 'uop_staff'], ['uop_viewer']], array_map(fn(int $id): array => $this->roles($id), [$ran_out, $forgotten, $coming, $withdrawn, $by_hand]));
        self::assertTrue(user_can($ran_out, 'upload_files'));

        // A start of the plugin on the same set of rights reads none of this.
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        Bootstrap::boot('cli');
        self::assertSame(['subscriber', 'uop_event_manager'], $this->roles($ran_out));
        self::assertSame(['subscriber'], $this->roles($forgotten));

        // The website comes from the set of rights before 0.3-G.
        update_option('uop_caps_version', 2, false);
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        Bootstrap::boot('cli');
        self::assertSame(CapabilityRegistry::VERSION, (int) get_option('uop_caps_version'));
        self::assertSame(['subscriber'], $this->roles($ran_out));
        self::assertFalse(user_can($ran_out, 'upload_files'));
        self::assertFalse(user_can($ran_out, 'uop_manage_events'));
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($forgotten));
        self::assertTrue(user_can($forgotten, 'uop_view_people'));
        self::assertSame(['subscriber'], $this->roles($coming));
        self::assertSame($begins, $this->due($coming), 'The first day is noted; the role comes when the account comes back after it.');
        self::assertSame(['subscriber'], $this->roles($withdrawn));
        self::assertFalse($this->due($withdrawn), 'What was withdrawn neither begins nor ends any more.');
        self::assertSame(['uop_viewer'], $this->roles($by_hand));
        foreach ([$ran_out, $forgotten, $by_hand] as $id) self::assertFalse($this->due($id));

        // A set of rights from a newer version of the plugin, after a step back: brought up to date again (ADR 322 no. 3).
        (new \WP_User($forgotten))->remove_role('uop_staff');
        self::assertSame(['subscriber'], $this->roles($forgotten));
        update_option('uop_caps_version', CapabilityRegistry::VERSION + 1, false);
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        Bootstrap::boot('cli');
        self::assertSame(CapabilityRegistry::VERSION, (int) get_option('uop_caps_version'));
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($forgotten));

        // Responsibilities that cannot be read change nothing and stop nothing: not this step, and not any later look at one account.
        $broken = new RoleMirror(new AccountRoles($this->db, $this->prefix . 'missing_'), new SystemClock());
        $wpdb->suppress_errors(true);
        try {
            $broken->catch_up();
            $broken->sync($forgotten, $this->now);
            wp_set_current_user($coming);
            update_user_option($coming, RoleMirror::DUE, self::later($this->now, '-1 minute'));
            $broken->watch();
            $broken->restore($forgotten);
        } finally {
            $wpdb->suppress_errors(false);
            wp_set_current_user(0);
        }
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($forgotten));
        self::assertSame(['subscriber'], $this->roles($coming));
        self::assertSame(self::later($this->now, '-1 minute'), $this->due($coming), 'Looked at again the next time.');
    }

    /**
     * ADR 322 no. 3: "Change role" on the user screens of WordPress replaces every role of an account. The
     * roles that belong to its responsibilities come back at once. And what was given for an event ends with
     * the event, the role included.
     */
    public function test_changing_the_role_by_hand_and_deleting_an_event(): void {
        $camp = $this->event();
        $other_camp = $this->event();
        $account = $this->account('subscriber');
        $this->give($account, 'staff', $camp);
        (new \WP_User($account))->set_role('editor');
        self::assertSame(['editor', 'uop_staff'], $this->roles($account));
        (new \WP_User($account))->set_role('');
        self::assertSame(['uop_staff'], $this->roles($account));
        // Taken away role by role, as another plugin would: it stays away until a responsibility is given again.
        (new \WP_User($account))->remove_role('uop_staff');
        self::assertSame([], $this->roles($account));
        $this->give($account, 'viewer', $other_camp);
        self::assertSame(['uop_staff', 'uop_viewer'], $this->roles($account));

        // Second review of 0.3-G, T-03: the account that is asking, its roles replaced through another object of the same
        // account. The user screens of WordPress, wp_update_user() and the REST address for users all work like this.
        $self = $this->account('subscriber');
        $this->give($self, 'staff');
        wp_set_current_user($self);
        (new \WP_User($self))->set_role('editor');
        self::assertSame(['editor', 'uop_staff'], array_values(wp_get_current_user()->roles), 'The request goes on with what is stored.');
        self::assertTrue(current_user_can('uop_edit_people'));
        wp_set_current_user(0);
        self::assertSame(['editor', 'uop_staff'], $this->roles($self));
        wp_set_current_user($self);
        wp_update_user(['ID' => $self, 'role' => 'author']);
        wp_set_current_user(0);
        self::assertSame(['author', 'uop_staff'], $this->roles($self));
        // One object, one role set and a second one added: the second step writes what the object knows and so writes over
        // the role given back after the first. It is given back again.
        $user = new \WP_User($self);
        $user->set_role('contributor');
        $user->add_role('author');
        self::assertSame(['contributor', 'author', 'uop_staff'], $this->roles($self));
        // The same with a role taken away as the second step.
        $user = new \WP_User($self);
        $user->set_role('editor');
        $user->add_role('author');
        $user->remove_role('editor');
        self::assertSame(['author', 'uop_staff'], $this->roles($self));

        // Second review of 0.3-G, T-08: "Change role" to a role of the plugin. Without a responsibility for it, ever, the
        // role stays as given by hand. For an account that once had one it goes at once, and the account gets back the
        // roles it held before the step instead of being left without any. It never gets a role it did not have, whatever
        // the website gives to new accounts (re-check of 0.3-G, U-01).
        $never = $this->account('subscriber');
        (new \WP_User($never))->set_role('uop_staff');
        self::assertSame(['uop_staff'], $this->roles($never));
        $once = $this->account('editor');
        $this->give($once, 'staff', $camp);
        $this->take($once, 'staff', $camp);
        self::assertSame(['editor'], $this->roles($once));
        $usual = get_option('default_role');
        try {
            foreach (['subscriber', 'administrator', 'uop_org_manager'] as $default) {
                update_option('default_role', $default);
                (new \WP_User($once))->set_role('uop_staff');
                self::assertSame(['editor'], $this->roles($once), $default);
                wp_update_user(['ID' => $once, 'role' => 'uop_staff']);
                self::assertSame(['editor'], $this->roles($once), $default);
            }
            self::assertTrue(user_can($once, 'read'));
            self::assertFalse(user_can($once, 'uop_view_people'));
            // Two roles before, both come back, and a role of the plugin among them only with its responsibility.
            (new \WP_User($once))->add_role('author');
            $this->give($once, 'viewer');
            self::assertSame(['editor', 'author', 'uop_viewer'], $this->roles($once));
            (new \WP_User($once))->set_role('uop_staff');
            self::assertSame(['uop_viewer'], $this->roles($once), 'A role of a responsibility in force is there, so nothing was left empty and "Change role" took the others, as it does.');
            $this->take($once, 'viewer');
            (new \WP_User($once))->set_role('editor');
            (new \WP_User($once))->add_role('author');
            (new \WP_User($once))->set_role('uop_viewer');
            self::assertSame(['editor', 'author'], $this->roles($once));
            // A role of the plugin never comes back this way, not even one given by hand that no responsibility ever stood for.
            (new \WP_User($once))->set_role('editor');
            (new \WP_User($once))->add_role('uop_org_manager');
            self::assertSame(['editor', 'uop_org_manager'], $this->roles($once));
            (new \WP_User($once))->set_role('uop_staff');
            self::assertSame(['editor'], $this->roles($once));
            // The user addresses of the REST interface of WordPress take every role first and give the chosen ones one by
            // one (re-check of 0.3-G, U-03).
            update_option('default_role', 'administrator');
            wp_set_current_user($this->admin->user_id);
            $request = new \WP_REST_Request('POST', '/wp/v2/users/' . $once);
            $request->set_param('roles', ['uop_staff']);
            self::assertSame(200, rest_get_server()->dispatch($request)->get_status());
            self::assertSame(['editor'], $this->roles($once));
            $request = new \WP_REST_Request('POST', '/wp/v2/users/' . $once);
            $request->set_param('roles', ['author', 'uop_staff']);
            self::assertSame(200, rest_get_server()->dispatch($request)->get_status());
            self::assertSame(['author'], $this->roles($once), 'A role that stays is the choice; nothing comes back beside it.');
            // "No role for this site", chosen on purpose, stays what it is, also over that interface and also when a
            // role of the plugin is tried afterwards.
            $request = new \WP_REST_Request('POST', '/wp/v2/users/' . $once);
            $request->set_param('roles', []);
            self::assertSame(200, rest_get_server()->dispatch($request)->get_status());
            self::assertSame([], $this->roles($once));
            wp_set_current_user(0);
            $this->next_request();
            (new \WP_User($once))->set_role('uop_staff');
            self::assertSame([], $this->roles($once));
            (new \WP_User($once))->add_role('uop_staff');
            self::assertSame([], $this->roles($once));
        } finally {
            wp_set_current_user(0);
            update_option('default_role', $usual);
        }
        (new \WP_User($once))->set_role('');
        self::assertSame([], $this->roles($once));

        // The event is deleted for good: its responsibilities end, and the role with the last of them.
        $both = $this->account('subscriber');
        $this->give($both, 'staff', $camp);
        $this->give($both, 'staff', $other_camp);
        wp_set_current_user($this->admin->user_id);
        self::assertNotFalse(wp_delete_post($camp, true));
        wp_set_current_user(0);
        self::assertSame(['uop_viewer'], $this->roles($account));
        self::assertSame(['subscriber', 'uop_staff'], $this->roles($both), 'The other event still calls for the role.');
        wp_set_current_user($this->admin->user_id);
        self::assertNotFalse(wp_delete_post($other_camp, true));
        wp_set_current_user(0);
        self::assertSame([], $this->roles($account));
        self::assertSame(['subscriber'], $this->roles($both));
        // A post that is no event, deleted: nothing about any account changes.
        $manager = $this->account('subscriber');
        $this->give($manager, 'org_manager');
        $page = wp_insert_post(['post_type' => 'page', 'post_title' => 'Synthetic page', 'post_status' => 'draft'], true);
        self::assertNotFalse(wp_delete_post($page, true));
        self::assertSame(['subscriber', 'uop_org_manager'], $this->roles($manager));
    }

    /** Start the plugin again, as for the next request: what the last one kept in mind is gone. */
    private function next_request(): void {
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->assignments = $this->kernel->get(AssignmentService::class);
    }

    /**
     * The plugin attaches its menu and its pages only in the administration. Start it again as WordPress does
     * for a request there.
     */
    private function in_the_administration(): void {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        set_current_screen('dashboard');
        Bootstrap::deactivate();
        self::remove_hooks_of_earlier_starts();
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
        $this->assignments = $this->kernel->get(AssignmentService::class);
        self::assertNotFalse(has_action('admin_menu', '_add_post_type_submenus'), 'WordPress adds the list of a post type itself.');
    }

    /**
     * The menu of the plugin for one account: the names below "OrgaVela", in their order. Everything is added by
     * the hooks themselves, those of the plugin and the one with which WordPress adds the list of a post type;
     * nothing is entered by the test.
     *
     * @return list<string>|null Null when the account has no menu.
     */
    private function menu_of(int $account): ?array {
        global $menu, $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $_wp_nopriv_pages, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_real_parent_file;
        $menu = $submenu = $_wp_submenu_nopriv = $_wp_menu_nopriv = $_wp_nopriv_pages = $admin_page_hooks = $_registered_pages = $_parent_pages = $_wp_real_parent_file = [];
        wp_set_current_user($account);
        do_action('admin_menu', '');
        wp_set_current_user(0);
        $top = array_values(array_filter($menu, static fn(array $item): bool => AdminMenu::PAGE === $item[2]));
        if (!$top) {
            self::assertSame([], $submenu[AdminMenu::PAGE] ?? []);
            return null;
        }
        self::assertSame(['OrgaVela', 'read', AdminMenu::PAGE], array_slice($top[0], 0, 3));
        return array_map(static fn(array $item): string => (string) $item[0], array_values($submenu[AdminMenu::PAGE] ?? []));
    }

    /**
     * Ask WordPress whether the account whose menu was built last may open a page of the plugin: with the two
     * questions wp-admin asks before it shows any page. For addresses of WordPress itself, the list of events
     * among them, the answer needs the whole menu of WordPress, which only the test further down builds.
     */
    private function opens(int $account, string $file, string $type = '', ?string $page = null): bool {
        global $pagenow, $typenow, $plugin_page;
        $this->pagenow ??= (string) $pagenow;
        wp_set_current_user($account);
        $pagenow = $file;
        $typenow = $type;
        $plugin_page = $page;
        try {
            // WordPress 7.2 and later answer "does not exist" before "not allowed"; earlier versions know one answer.
            return (!function_exists('wp_admin_page_exists') || wp_admin_page_exists()) && user_can_access_admin_page();
        } finally {
            wp_set_current_user(0);
            $pagenow = $this->pagenow;
            $typenow = '';
            $plugin_page = null;
        }
    }

    private function overview(int $account): string {
        wp_set_current_user($account);
        ob_start();
        try { (new AdminMenu())->render(); } finally { $html = (string) ob_get_clean(); wp_set_current_user(0); }
        return $html;
    }

    /**
     * ADR 322 no. 1: everything the plugin offers stands below one menu. An account sees the entries it has
     * the right of WordPress for and no menu without any; the first page names the same pages and nothing
     * about the organization. What a page shows is decided when it is opened.
     */
    public function test_the_menu_and_its_first_page_name_only_what_an_account_can_open(): void {
        $this->in_the_administration();
        $all = ['Overview', 'Events', 'Add event', 'Registration and dates', 'People', 'Forms', 'Profile fields', 'Consent texts'];
        $slugs = ['Registration and dates' => EventScreen::PAGE, 'People' => PersonScreen::PAGE, 'Forms' => FormScreen::PAGE, 'Profile fields' => FieldScreen::PAGE, 'Consent texts' => ConsentScreen::PAGE];
        $expected = [
            'org_manager' => $all,
            'event_manager' => ['Overview', 'Events', 'Add event', 'Registration and dates', 'People', 'Forms'],
            'staff' => ['Overview', 'People'],
            'viewer' => ['Overview', 'People'],
        ];
        $pages = ['Events' => 'edit.php?post_type=' . EventPostType::TYPE, 'Registration and dates' => 'admin.php?page=' . EventScreen::PAGE, 'People' => 'admin.php?page=' . PersonScreen::PAGE, 'Forms' => 'admin.php?page=' . FormScreen::PAGE,
            'Profile fields' => 'admin.php?page=' . FieldScreen::PAGE, 'Consent texts' => 'admin.php?page=' . ConsentScreen::PAGE];
        $accounts = [];
        foreach ($expected as $role => $names) {
            // The responsibility alone is enough: the role of WordPress comes with it.
            $accounts[$role] = $this->account('subscriber');
            $this->give($accounts[$role], $role);
            self::assertSame($names, $this->menu_of($accounts[$role]), $role);
            // What the menu names opens, and nothing else of the plugin does: WordPress is asked as wp-admin asks it.
            self::assertTrue($this->opens($accounts[$role], 'admin.php', '', AdminMenu::PAGE), $role);
            foreach ($slugs as $name => $slug) self::assertSame(in_array($name, $names, true), $this->opens($accounts[$role], 'admin.php', '', $slug), $role . ': ' . $name);
            self::assertSame(in_array('Events', $names, true), user_can($accounts[$role], 'edit_uop_events'), $role);
            // Second review of 0.3-G, T-01: the page on which an event is written has an entry of its own, for who may create
            // events. What WordPress makes of it is asked of WordPress itself in the next test.
            self::assertSame(in_array('Add event', $names, true), user_can($accounts[$role], 'create_uop_events'), $role);
            self::assertFalse(user_can($accounts[$role], 'edit_posts'), $role);
            $html = $this->overview($accounts[$role]);
            self::assertStringContainsString('<h1>OrgaVela</h1>', $html);
            foreach ($pages as $name => $address) {
                $link = '<a href="' . esc_url(admin_url($address)) . '">' . $name . '</a>';
                self::assertSame(in_array($name, $names, true), str_contains($html, $link), $role . ': ' . $name);
            }
            self::assertSame(count(array_diff($names, ['Overview', 'Add event'])), substr_count($html, '<th scope="row">'), $role);
            self::assertSame('org_manager' === $role, str_contains($html, '<h2>Setting up for the first time</h2>'), $role);
            self::assertSame(substr_count($html, '<table'), substr_count($html, '</table>'));
            self::assertStringNotContainsString('<form', $html, 'The first page changes nothing.');
        }
        self::assertSame($all, $this->menu_of($this->admin->user_id));
        self::assertSame(5, substr_count($this->overview($this->admin->user_id), '<li>'));
        // Without a right for any page there is no menu. The address of the first page still answers (second review of
        // 0.3-G, T-05): whoever opens it reads why, and nothing else. No other page of the plugin opens.
        foreach (['subscriber', 'uop_participant', 'editor'] as $role) {
            $none = $this->account($role);
            self::assertNull($this->menu_of($none), $role);
            self::assertTrue($this->opens($none, 'admin.php', '', AdminMenu::PAGE), $role);
            self::assertNotNull(get_plugin_page_hook(AdminMenu::PAGE, ''), $role);
            foreach ($slugs as $name => $slug) self::assertFalse($this->opens($none, 'admin.php', '', $slug), $role . ': ' . $name);
            self::assertFalse(user_can($none, 'create_uop_events'), $role);
            $html = $this->overview($none);
            self::assertStringContainsString('This account has no responsibility in OrgaVela.', $html, $role);
            // A page without a menu has no name of its own for the title of the window; it is given one (re-check of 0.3-G, U-12).
            $GLOBALS['plugin_page'] = AdminMenu::PAGE;
            self::assertSame('OrgaVela &lsaquo; Site', apply_filters('admin_title', ' &lsaquo; Site', ''), $role);
            self::assertSame('Named &lsaquo; Site', apply_filters('admin_title', 'Named &lsaquo; Site', 'Named'), $role);
            $GLOBALS['plugin_page'] = 'another-page';
            self::assertSame(' &lsaquo; Site', apply_filters('admin_title', ' &lsaquo; Site', ''), $role);
            $GLOBALS['plugin_page'] = null;
            foreach (['<table', '<a ', 'Setting up'] as $absent) self::assertStringNotContainsString($absent, $html, $role);
        }
        // With the last responsibility the menu goes as well.
        $this->take($accounts['viewer'], 'viewer');
        self::assertNull($this->menu_of($accounts['viewer']));
        // A right alone opens an entry; whether the page behind it shows anything is the page's decision, not the menu's.
        // Not so the entry for a new event: creating one is asked of the responsibilities at once.
        $role_only = $this->account('uop_event_manager');
        self::assertSame(['Overview', 'Events', 'Registration and dates', 'People', 'Forms'], $this->menu_of($role_only));
        self::assertFalse(user_can($role_only, 'create_uop_events'));
        // Who manages one event and not the organization creates none either.
        $one_event = $this->account('subscriber');
        $this->give($one_event, 'event_manager', $this->event());
        self::assertSame(['Overview', 'Events', 'Registration and dates', 'People', 'Forms'], $this->menu_of($one_event));
        self::assertFalse(user_can($one_event, 'create_uop_events'));

        // The address of "Registration and dates" is one of the menu now, with or without an event.
        self::assertSame(admin_url('admin.php?page=uop-event'), EventScreen::url());
        self::assertSame(admin_url('admin.php?page=uop-event&event=7'), EventScreen::url(7));
        self::assertSame(admin_url('admin.php?page=uop-overview'), AdminMenu::url());

        // The same in German, with nothing left in English.
        add_filter('pre_determine_locale', static fn(): string => 'de_DE');
        unload_textdomain('uop-core', true);
        $names = $this->menu_of($accounts['org_manager']);
        // The list of events is named when WordPress registers the post type, in the language of that moment; here that was before the language changed.
        $names[1] = __('Events', 'uop-core');
        $names[2] = __('Add event', 'uop-core');
        $html = $this->overview($accounts['org_manager']) . $this->overview($this->account('subscriber'));
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        self::assertSame(['Übersicht', 'Veranstaltungen', 'Veranstaltung hinzufügen', 'Anmeldung und Termine', 'Personen', 'Formulare', 'Profilfelder', 'Einwilligungstexte'], $names);
        foreach (['<h2>Zum ersten Mal einrichten</h2>', '>Seite</th>', '>Wofür sie da ist</th>', 'Dieses Konto hat in OrgaVela keine Zuständigkeit.'] as $text) self::assertStringContainsString($text, $html);
        foreach (['Overview', 'Events', 'People', 'Forms', 'Profile fields', 'Consent texts', 'Setting up', 'This account', 'What it is for', 'These are the pages'] as $english) self::assertStringNotContainsString($english, $html, $english);

        // A website whose organization is not set up says so instead of offering pages that would say it one by one.
        update_option('uop_default_organization_id', 0);
        $html = $this->overview($this->admin->user_id);
        self::assertStringContainsString('The organization of this website is not set up.', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    /**
     * ADR 322 no. 2 and second review of 0.3-G, T-04: the right to upload alone lets an account add a picture and
     * then neither describe nor delete it. Who holds one of the two manager roles changes and deletes the files
     * they uploaded themselves; nothing else changes for anybody.
     */
    public function test_a_manager_changes_and_deletes_own_uploads_and_no_others(): void {
        $file = function (int $author): int {
            $id = wp_insert_attachment(['post_title' => 'Synthetic picture', 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_author' => $author], false, 0, true);
            self::assertIsInt($id);
            return $id;
        };
        $asks = static fn(int $account, int $post): array => [user_can($account, 'edit_post', $post), user_can($account, 'delete_post', $post)];
        self::assertSame(['org_manager' => ['upload_files'], 'event_manager' => ['upload_files']], CapabilityRegistry::WORDPRESS_RIGHTS);
        $foreign = $file($this->admin->user_id);
        foreach (['org_manager', 'event_manager'] as $role) {
            $manager = $this->account('subscriber');
            $own = $file($manager);
            self::assertSame([false, false], $asks($manager, $own), $role . ': without the role nothing changes.');
            $this->give($manager, $role);
            self::assertTrue(user_can($manager, 'upload_files'), $role);
            self::assertSame([true, true], $asks($manager, $own), $role);
            self::assertSame([false, false], $asks($manager, $foreign), $role);
            self::assertTrue(user_can($manager, 'read_post', $foreign), $role . ': the media library shows every file of the website, as it does to every account that uploads.');
            // Only files: a page or a post is not the account's to change, whoever is named as its author.
            foreach (['page', 'post'] as $type) {
                $text = wp_insert_post(['post_type' => $type, 'post_title' => 'Synthetic text', 'post_status' => 'draft', 'post_author' => $manager], true);
                self::assertSame([false, false], $asks($manager, $text), $role . ' ' . $type);
            }
            self::assertFalse(user_can($manager, 'edit_posts'), $role);
            self::assertFalse(user_can($manager, 'edit_others_posts'), $role);
            // As the media library asks: the description of a picture, and taking it away for good.
            wp_set_current_user($manager);
            $change = new \WP_REST_Request('POST', '/wp/v2/media/' . $own);
            $change->set_param('alt_text', 'Synthetic description');
            self::assertSame(200, rest_get_server()->dispatch($change)->get_status(), $role);
            self::assertSame('Synthetic description', get_post_meta($own, '_wp_attachment_image_alt', true));
            $change = new \WP_REST_Request('POST', '/wp/v2/media/' . $foreign);
            $change->set_param('alt_text', 'Synthetic description');
            self::assertSame(403, rest_get_server()->dispatch($change)->get_status(), $role);
            $delete = new \WP_REST_Request('DELETE', '/wp/v2/media/' . $foreign);
            $delete->set_param('force', true);
            self::assertSame(403, rest_get_server()->dispatch($delete)->get_status(), $role);
            $delete = new \WP_REST_Request('DELETE', '/wp/v2/media/' . $own);
            $delete->set_param('force', true);
            self::assertSame(200, rest_get_server()->dispatch($delete)->get_status(), $role);
            wp_set_current_user(0);
            self::assertNull(get_post($own));
            self::assertNotNull(get_post($foreign));
            // With the responsibility the role goes, and with the role this.
            $second = $file($manager);
            $this->take($manager, $role);
            self::assertSame([false, false], $asks($manager, $second), $role);
        }
        // The other roles of the plugin upload nothing and change no file, their own included.
        foreach (['staff', 'viewer'] as $role) {
            $account = $this->account('subscriber');
            $this->give($account, $role);
            self::assertFalse(user_can($account, 'upload_files'), $role);
            self::assertSame([false, false], $asks($account, $file($account)), $role);
        }
        // What WordPress decides for its own roles stays: an author changes own files, a subscriber does not.
        $author = $this->account('author');
        self::assertSame([true, true], $asks($author, $file($author)));
        self::assertSame([false, false], $asks($author, $foreign));
        // A manager who is an editor of the website as well keeps what the editor may do.
        $editor = $this->account('editor');
        $this->give($editor, 'event_manager');
        self::assertSame([true, true], $asks($editor, $foreign));
        // A file that does not exist is nobody's.
        self::assertSame([false, false], $asks($editor, 999999999));
        // The answer belongs to the two roles of the plugin, not to everybody who may upload.
        add_role('synthetic_uploader', 'Synthetic uploader', ['read' => true, 'upload_files' => true]);
        try {
            $uploader = $this->account('synthetic_uploader');
            self::assertTrue(user_can($uploader, 'upload_files'));
            self::assertSame([false, false], $asks($uploader, $file($uploader)));
        } finally {
            remove_role('synthetic_uploader');
        }
        // What something else on the website forbids stays forbidden.
        $manager = $this->account('subscriber');
        $this->give($manager, 'org_manager');
        $own = $file($manager);
        $forbid = static fn($caps, $cap, $user_id, $args) => in_array($cap, ['edit_post', 'delete_post'], true) && isset($args[0]) && (int) $args[0] === $own ? ['do_not_allow'] : $caps;
        add_filter('map_meta_cap', $forbid, 5, 4);
        try {
            self::assertSame([false, false], $asks($manager, $own));
        } finally {
            remove_filter('map_meta_cap', $forbid, 5);
        }
        self::assertSame([true, true], $asks($manager, $own));
        // What something else requires in addition stays required (re-check of 0.3-G, U-04).
        $more = static fn($caps, $cap, $user_id, $args) => in_array($cap, ['edit_post', 'delete_post'], true) && isset($args[0]) && (int) $args[0] === $own ? array_merge((array) $caps, ['manage_options']) : $caps;
        add_filter('map_meta_cap', $more, 5, 4);
        try {
            self::assertSame([false, false], $asks($manager, $own));
            self::assertSame(['upload_files', 'manage_options'], map_meta_cap('edit_post', $manager, $own));
        } finally {
            remove_filter('map_meta_cap', $more, 5);
        }
        self::assertSame(['upload_files'], map_meta_cap('edit_post', $manager, $own));
        self::assertSame(['upload_files'], map_meta_cap('delete_post', $manager, $own));
        // The right to upload is what stands in. Taken from the role by hand, the files are no longer the account's to
        // change, and an account that may change its files by the rules of WordPress keeps that.
        $writer = $this->account('contributor');
        $this->give($writer, 'event_manager');
        $written = $file($writer);
        self::assertSame([true, true], $asks($writer, $written));
        $role = get_role('uop_org_manager');
        $other = get_role('uop_event_manager');
        self::assertNotNull($role);
        self::assertNotNull($other);
        $role->remove_cap('upload_files');
        $other->remove_cap('upload_files');
        try {
            self::assertFalse(user_can($manager, 'upload_files'));
            self::assertSame([false, false], $asks($manager, $own));
            self::assertSame([true, true], $asks($writer, $written), 'A contributor changes own files by the rules of WordPress.');
            self::assertSame(['edit_posts'], map_meta_cap('edit_post', $writer, $written));
        } finally {
            $role->add_cap('upload_files');
            $other->add_cap('upload_files');
        }
        self::assertSame([true, true], $asks($manager, $own));
    }

    /**
     * Second review of 0.3-G, T-01: who manages the organization or its events writes a new event. Here WordPress
     * itself builds its whole menu and decides, with the file every request to wp-admin runs. That file can be
     * loaded once per process, so this is the one test that does; the others ask the same questions of the
     * entries the hooks add.
     */
    public function test_wordpress_itself_lets_a_manager_open_the_page_for_a_new_event(): void {
        self::assertFalse(function_exists('add_menu_classes'), 'wp-admin/menu.php was loaded before; it builds the menu only once per process.');
        $this->in_the_administration();
        $manager = $this->account('subscriber');
        $this->give($manager, 'event_manager');
        self::assertSame(['subscriber', 'uop_event_manager'], $this->roles($manager));
        self::assertFalse(user_can($manager, 'edit_posts'));
        self::assertTrue(user_can($manager, 'create_uop_events'));
        add_filter('wp_die_handler', static fn(): \Closure => static function ($message): void {
            throw new \LogicException('WordPress refused: ' . (is_string($message) ? wp_strip_all_tags($message) : 'wp_die'));
        }, PHP_INT_MAX);
        global $menu, $submenu, $compat, $_wp_real_parent_file, $_wp_last_object_menu, $_wp_last_utility_menu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $_wp_nopriv_pages, $admin_page_hooks, $_registered_pages, $_parent_pages, $pagenow, $typenow, $plugin_page, $parent_file;
        $menu = $submenu = $_wp_real_parent_file = $_wp_submenu_nopriv = $_wp_menu_nopriv = $_wp_nopriv_pages = $admin_page_hooks = $_registered_pages = $_parent_pages = [];
        $this->pagenow = (string) $pagenow;
        wp_set_current_user($manager);
        $pagenow = 'post-new.php';
        $typenow = EventPostType::TYPE;
        $plugin_page = null;
        $parent_file = '';
        $_GET = ['post_type' => EventPostType::TYPE];
        // Throws when WordPress answers that the page does not exist or is not allowed.
        require ABSPATH . 'wp-admin/menu.php';
        self::assertSame(['Overview', 'Events', 'Add event', 'Registration and dates', 'People', 'Forms'], array_map(static fn(array $item): string => (string) $item[0], array_values($submenu[AdminMenu::PAGE] ?? [])));
        self::assertSame(AdminMenu::PAGE, get_admin_page_parent());
        // The same menu, other addresses: the list opens, and so does a page of the plugin the account has the right for.
        $asks = function (string $file, string $type = '', ?string $page = null) use ($manager): bool {
            return $this->opens($manager, $file, $type, $page);
        };
        self::assertTrue($asks('post-new.php', EventPostType::TYPE));
        self::assertTrue($asks('edit.php', EventPostType::TYPE));
        self::assertTrue($asks('admin.php', '', EventScreen::PAGE));
        self::assertTrue($asks('admin.php', '', AdminMenu::PAGE));
        self::assertTrue($asks('upload.php'));
        // And the check does refuse: a post or a page is not the account's to write, a page of the organization not to open.
        self::assertFalse($asks('post-new.php'));
        self::assertFalse($asks('post-new.php', 'page'));
        self::assertFalse($asks('edit.php'));
        self::assertFalse($asks('admin.php', '', FieldScreen::PAGE));
        self::assertFalse($asks('options-general.php'));
    }

    /**
     * Second review of 0.3-B, open point of P-01: the numbers above the list of events count what the list shows to the
     * account, not every event of the website.
     */
    public function test_the_numbers_above_the_list_of_events_count_what_the_list_shows(): void {
        $one = $this->event('draft');
        $this->event('draft');
        $this->event('publish');
        $this->event('draft', $this->other);
        $this->event('private', $this->other);
        $count = static function (int $account, string $perm = ''): array {
            wp_set_current_user($account);
            $counts = wp_count_posts(EventPostType::TYPE, $perm);
            wp_set_current_user(0);
            return ['draft' => (int) $counts->draft, 'publish' => (int) $counts->publish, 'private' => (int) $counts->private];
        };
        $single = $this->account('subscriber');
        $this->give($single, 'event_manager', $one);
        $manager = $this->account('subscriber');
        $this->give($manager, 'org_manager');
        $staff = $this->account('subscriber');
        $this->give($staff, 'staff');
        foreach (['', 'readable'] as $perm) {
            // Who manages one event counts that one and what every visitor sees.
            self::assertSame(['draft' => 1, 'publish' => 1, 'private' => 0], $count($single, $perm), $perm);
            // Who manages the organization of the website counts its events, not those of the other organization.
            self::assertSame(['draft' => 2, 'publish' => 1, 'private' => 0], $count($manager, $perm), $perm);
            // Who manages no event counts what is public.
            self::assertSame(['draft' => 0, 'publish' => 1, 'private' => 0], $count($staff, $perm), $perm);
        }
        // The administrator of the website manages every organization: the numbers of WordPress stand.
        self::assertSame(['draft' => 3, 'publish' => 1, 'private' => 1], $count($this->admin->user_id));
        // The numbers follow at once: nothing is remembered from an earlier question of the same request.
        $this->give($single, 'event_manager', 0);
        self::assertSame(['draft' => 2, 'publish' => 1, 'private' => 0], $count($single));
        // Second review of 0.3-G, T-06: "Mine (2)" is counted by WordPress with a query that passes none of this. The list of
        // an account holds what it manages and nothing else, so the view is not offered.
        self::assertSame(['all' => 'a', 'publish' => 'p'], apply_filters('views_edit-' . EventPostType::TYPE, ['all' => 'a', 'mine' => 'm', 'publish' => 'p']));
        self::assertFalse(has_filter('views_edit-page'));
        // Another post type is counted by WordPress alone.
        wp_set_current_user($single);
        $before = wp_count_posts('page');
        wp_set_current_user($this->admin->user_id);
        self::assertEquals($before, wp_count_posts('page'));
        wp_set_current_user(0);
    }
}
