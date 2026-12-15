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
        unset($GLOBALS['menu'], $GLOBALS['submenu'], $GLOBALS['_wp_submenu_nopriv'], $GLOBALS['_wp_menu_nopriv'], $GLOBALS['admin_page_hooks'], $GLOBALS['_registered_pages'], $GLOBALS['_parent_pages']);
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

    /** The menu as WordPress builds it for one account: the names below "OrgaVela", in their order. @return list<string>|null */
    private function menu_of(int $account): ?array {
        global $menu, $submenu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $admin_page_hooks, $_registered_pages, $_parent_pages;
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $menu = $submenu = $_wp_submenu_nopriv = $_wp_menu_nopriv = $admin_page_hooks = $_registered_pages = $_parent_pages = [];
        wp_set_current_user($account);
        // In the order of their places: the first page, the list WordPress adds for the post type, then the pages of the plugin.
        (new AdminMenu())->add_menu();
        $type = get_post_type_object(EventPostType::TYPE);
        self::assertSame(AdminMenu::PAGE, $type->show_in_menu);
        add_submenu_page($type->show_in_menu, $type->labels->name, $type->labels->all_items, $type->cap->edit_posts, 'edit.php?post_type=' . EventPostType::TYPE);
        foreach ([EventScreen::class, PersonScreen::class, FormScreen::class, FieldScreen::class, ConsentScreen::class] as $screen) $this->kernel->get($screen)->add_page();
        wp_set_current_user(0);
        $top = array_values(array_filter($menu, static fn(array $item): bool => AdminMenu::PAGE === $item[2]));
        if (!$top) {
            self::assertSame([], $submenu[AdminMenu::PAGE] ?? []);
            return null;
        }
        self::assertSame(['OrgaVela', 'read', AdminMenu::PAGE], array_slice($top[0], 0, 3));
        return array_map(static fn(array $item): string => (string) $item[0], array_values($submenu[AdminMenu::PAGE] ?? []));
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
        $all = ['Overview', 'Events', 'Registration and dates', 'People', 'Forms', 'Profile fields', 'Consent texts'];
        $expected = [
            'org_manager' => $all,
            'event_manager' => ['Overview', 'Events', 'Registration and dates', 'People', 'Forms'],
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
            $html = $this->overview($accounts[$role]);
            self::assertStringContainsString('<h1>OrgaVela</h1>', $html);
            foreach ($pages as $name => $address) {
                $link = '<a href="' . esc_url(admin_url($address)) . '">' . $name . '</a>';
                self::assertSame(in_array($name, $names, true), str_contains($html, $link), $role . ': ' . $name);
            }
            self::assertSame(count($names) - 1, substr_count($html, '<th scope="row">'), $role);
            self::assertSame('org_manager' === $role, str_contains($html, '<h2>Setting up for the first time</h2>'), $role);
            self::assertSame(substr_count($html, '<table'), substr_count($html, '</table>'));
            self::assertStringNotContainsString('<form', $html, 'The first page changes nothing.');
        }
        self::assertSame($all, $this->menu_of($this->admin->user_id));
        self::assertSame(5, substr_count($this->overview($this->admin->user_id), '<li>'));
        // Without a right for any page there is no menu; whoever opens the address anyway reads why, and nothing else.
        foreach (['subscriber', 'uop_participant', 'editor'] as $role) {
            $none = $this->account($role);
            self::assertNull($this->menu_of($none), $role);
            $html = $this->overview($none);
            self::assertStringContainsString('This account has no responsibility in OrgaVela.', $html, $role);
            foreach (['<table', '<a ', 'Setting up'] as $absent) self::assertStringNotContainsString($absent, $html, $role);
        }
        // With the last responsibility the menu goes as well.
        $this->take($accounts['viewer'], 'viewer');
        self::assertNull($this->menu_of($accounts['viewer']));
        // A right alone opens an entry; whether the page behind it shows anything is the page's decision, not the menu's.
        $role_only = $this->account('uop_event_manager');
        self::assertSame($expected['event_manager'], $this->menu_of($role_only));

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
        $html = $this->overview($accounts['org_manager']) . $this->overview($this->account('subscriber'));
        remove_all_filters('pre_determine_locale');
        unload_textdomain('uop-core', true);
        self::assertSame(['Übersicht', 'Veranstaltungen', 'Anmeldung und Termine', 'Personen', 'Formulare', 'Profilfelder', 'Einwilligungstexte'], $names);
        foreach (['<h2>Zum ersten Mal einrichten</h2>', '>Seite</th>', '>Wofür sie da ist</th>', 'Dieses Konto hat in OrgaVela keine Zuständigkeit.'] as $text) self::assertStringContainsString($text, $html);
        foreach (['Overview', 'Events', 'People', 'Forms', 'Profile fields', 'Consent texts', 'Setting up', 'This account', 'What it is for', 'These are the pages'] as $english) self::assertStringNotContainsString($english, $html, $english);

        // A website whose organization is not set up says so instead of offering pages that would say it one by one.
        update_option('uop_default_organization_id', 0);
        $html = $this->overview($this->admin->user_id);
        self::assertStringContainsString('The organization of this website is not set up.', $html);
        self::assertStringNotContainsString('<table', $html);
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
        // Another post type is counted by WordPress alone.
        wp_set_current_user($single);
        $before = wp_count_posts('page');
        wp_set_current_user($this->admin->user_id);
        self::assertEquals($before, wp_count_posts('page'));
        wp_set_current_user(0);
    }
}
