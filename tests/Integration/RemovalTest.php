<?php
namespace UOP\Tests\Integration;

use DateTimeImmutable;
use RuntimeException;
use UOP\Application\Identity\{PersonService, RoleMirror};
use UOP\Application\Policy\{Actor, CapabilityRegistry};
use UOP\Core\{Bootstrap, Clock, CorrelationId, DataRemoval, Kernel, PublicId, RemovalSwitch, SqlTime, SystemClock};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Connection, EventDirectory, Installer, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\{ActionSchedulerQueue, DailyMaintenance, OutboxDispatcher};
use UOP\Infrastructure\WordPress\EventPostType;

/**
 * What deleting the plugin does (ADR 316; evaluation findings F1-19, F2-18, S-10). Deleting keeps everything;
 * only a removal that a person prepared shortly before takes the data along. Synthetic data only.
 */
final class RemovalTest extends IntegrationTestCase {
    private const PLUGIN = 'uop-core/uop-core.php';
    private const FOREIGN_JOB = 'synthetic_foreign_job';
    private const FOREIGN_GROUP = 'synthetic-foreign';
    private WpdbConnection $db;
    private string $prefix;
    private SchemaManifest $manifest;
    private Kernel $kernel;

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $this->manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        $this->install();
    }

    protected function tearDown(): void {
        remove_all_filters('wp_die_handler');
        unset($_GET[RemovalSwitch::ACTION], $_REQUEST['_wpnonce']);
        $GLOBALS['current_screen'] = null;
        wp_set_current_user(0);
        // A test that failed half way may have left the site without the storage of the queue library. The tests
        // after it need it, and they should fail for their own reasons only.
        if (count($this->tables('actionscheduler_')) < 4) {
            (new \ActionScheduler_StoreSchema())->register_tables(true);
            (new \ActionScheduler_LoggerSchema())->register_tables(true);
            foreach ([ActionSchedulerQueue::GROUP, self::FOREIGN_GROUP, 'group:default', ...DataRemoval::LIBRARY_GROUPS] as $remembered) wp_cache_delete($remembered, 'action_scheduler_groups');
        }
        if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::FOREIGN_JOB, [], self::FOREIGN_GROUP);
        delete_option(DataRemoval::OPTION);
        Bootstrap::deactivate();
    }

    /** A fresh installation, started. */
    private function install(): void {
        Bootstrap::deactivate();
        foreach (array_keys($this->manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error', DataRemoval::OPTION] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
    }

    private function account(string $role): \WP_User {
        $id = wp_create_user('uop_x_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'x_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        $account = new \WP_User($id);
        $account->set_role($role);
        return $account;
    }

    /** Plan the timer of the queue library, as a running copy of the library does on every page view. */
    private function timer(): void {
        wp_unschedule_hook(ActionSchedulerQueue::LIBRARY_TIMER);
        self::assertTrue(wp_schedule_event(time() + 60, 'hourly', ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']));
    }

    private function table(string $name): bool {
        return [] !== $this->db->rows('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', [$name]);
    }

    /** @return list<string> Tables of this site whose name begins as given. */
    private function tables(string $beginning): array {
        global $wpdb;
        return array_column($this->db->rows('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME', [$wpdb->esc_like($wpdb->prefix . $beginning) . '%']), 'name');
    }

    /** @return array<string, string> Stored settings of the plugin and of the queue library, by name. */
    private function settings(): array {
        global $wpdb;
        $rows = $this->db->rows("SELECT option_name, option_value FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ORDER BY option_name", [$wpdb->options, 'uop\\_%', '%action\\_scheduler%', 'schema-ActionScheduler%', '%\\_as\\_%', 'as\\_has\\_%']);
        $settings = [];
        foreach ($rows as $row) {
            // The role list of WordPress is compared separately; with the test prefix its name looks like a setting of the plugin.
            if ($row['option_name'] !== $wpdb->prefix . 'user_roles') $settings[$row['option_name']] = (string) $row['option_value'];
        }
        return $settings;
    }

    /** Everything the plugin stored or planned, and everything it must not touch, in one comparable value. */
    private function state(): array {
        global $wpdb;
        wp_cache_flush();
        $rows = [];
        foreach ([...$this->tables('uop_'), ...$this->tables('actionscheduler_')] as $table) $rows[$table] = (int) $this->db->rows('SELECT COUNT(*) AS total FROM %i', [$table])[0]['total'];
        return [
            'rows' => $rows,
            'settings' => $this->settings(),
            'roles' => get_option($wpdb->prefix . 'user_roles'),
            'accounts' => $this->db->rows('SELECT u.ID, m.meta_value FROM %i u LEFT JOIN %i m ON m.user_id = u.ID AND m.meta_key = %s ORDER BY u.ID', [$wpdb->users, $wpdb->usermeta, $wpdb->prefix . 'capabilities']),
            'jobs' => $this->table($wpdb->prefix . 'actionscheduler_actions') ? $this->db->rows('SELECT a.hook, a.status, g.slug FROM %i a LEFT JOIN %i g ON g.group_id = a.group_id ORDER BY a.action_id', [$wpdb->prefix . 'actionscheduler_actions', $wpdb->prefix . 'actionscheduler_groups']) : null,
            'timer' => wp_next_scheduled(ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']),
            'posts' => $this->db->rows('SELECT ID, post_type, post_status, post_parent, post_content FROM %i ORDER BY ID', [$wpdb->posts]),
            'fields of posts' => (int) $this->db->rows('SELECT COUNT(*) AS total FROM %i', [$wpdb->postmeta])[0]['total'],
        ];
    }

    /**
     * Use the plugin as a site would: a person with its event and audit entry, accounts with roles and single
     * rights, planned and finished background jobs, and a job and a right that belong to something else.
     *
     * @return array<string, \WP_User>
     */
    private function fill(): array {
        $admin = $this->account('administrator');
        $scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $now = SqlTime::now(new SystemClock());
        $first = $this->kernel->get(PersonService::class)->create(new Actor($admin->ID), $scope, 'Synthetic First', null, $now, CorrelationId::generate());
        add_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        try {
            for ($round = 0; $round < 20 && 0 !== \ActionScheduler::runner()->run('UOP test'); ++$round);
        } finally {
            remove_filter('action_scheduler_maximum_execution_time_likely_to_be_exceeded', '__return_false', PHP_INT_MAX);
        }
        $this->kernel->get(PersonService::class)->create(new Actor($admin->ID), $scope, 'Synthetic Second', null, $now, CorrelationId::generate());
        $this->kernel->get(OutboxDispatcher::class)->ensure_scheduled();
        $this->kernel->get(DailyMaintenance::class)->ensure_scheduled();
        self::assertIsArray($this->kernel->get(PersonRepository::class)->find($scope, $first));
        self::assertGreaterThan(0, as_schedule_single_action(time() + 3600, self::FOREIGN_JOB, [], self::FOREIGN_GROUP));
        wp_schedule_event(time() + 60, 'hourly', ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']);

        // Events: one published with an earlier version of its text and a field of its own, one in the trash. And what is not the plugin's.
        wp_set_current_user($admin->ID);
        $event = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic event', 'post_status' => 'publish', 'post_content' => 'First text.'], true);
        self::assertIsInt($event);
        wp_update_post(['ID' => $event, 'post_content' => 'Second text.']);
        update_post_meta($event, '_synthetic_event_note', 'x');
        self::assertNotEmpty(wp_get_post_revisions($event));
        self::assertNotNull($this->kernel->get(EventDirectory::class)->organization_of($event), 'The saved post became an event.');
        wp_trash_post((int) wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic event in the trash', 'post_status' => 'draft']));
        // Second review P-06 and P-15: an event somebody registered for, which the plugin keeps from deletion while it runs,
        // and a post the editor created and nobody saved. The test brings its own; it leans on no other test.
        $registered = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic event with a registration', 'post_status' => 'private'], true);
        self::assertIsInt($registered);
        $person_id = (int) $this->kernel->get(PersonRepository::class)->find($scope, $first)['id'];
        $this->db->execute('INSERT INTO %i (public_id, submission_key, organization_id, person_id, event_post_id, occurrence_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b, %b, %d, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'registrations', PublicId::generate()->to_binary(), PublicId::generate()->to_binary(), $scope->id, $person_id, $registered, 0, 1, 'submitted', 'frontend', $now, $now, $now]);
        self::assertFalse(wp_delete_post($registered, true), 'The running plugin keeps an event somebody registered for.');
        self::assertIsInt(wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic event nobody saved', 'post_status' => 'auto-draft'], true));
        // What an account remembers about the screens of events.
        update_user_meta($admin->ID, 'closedpostboxes_' . EventPostType::TYPE, ['uop-event-setup']);
        update_user_meta($admin->ID, 'metaboxhidden_' . EventPostType::TYPE, ['slugdiv']);
        update_user_meta($admin->ID, 'meta-box-order_' . EventPostType::TYPE, ['side' => 'uop-event-setup']);
        update_user_meta($admin->ID, 'closedpostboxes_page', ['synthetic']);
        wp_insert_post(['post_type' => 'post', 'post_title' => 'Synthetic news', 'post_status' => 'publish', 'post_content' => 'Stays.']);
        wp_insert_post(['post_type' => 'page', 'post_title' => 'Synthetic page', 'post_status' => 'publish', 'post_content' => 'Stays.']);
        wp_set_current_user(0);

        $both = $this->account('subscriber');
        $both->add_role('uop_staff');
        $single = $this->account('editor');
        $single->add_cap('uop_manage_settings');
        $foreign = $this->account('subscriber');
        $foreign->add_cap('uop_right_of_another_plugin');
        return ['admin' => $admin, 'both' => $both, 'only' => $this->account('uop_participant'), 'single' => $single, 'foreign' => $foreign];
    }

    private function clock(string $time): Clock {
        return new class($time) implements Clock {
            public function __construct(private string $time) {}
            public function now(): DateTimeImmutable { return new DateTimeImmutable($this->time . ' UTC'); }
        };
    }

    /** What is left of the plugin after a full removal; everything listed must be empty. */
    private function left(): array {
        global $wpdb;
        $own = array_filter(array_keys($this->settings()), static fn(string $name): bool => str_starts_with($name, 'uop_'));
        $roles = array_filter(array_keys(wp_roles()->get_names()), static fn(string $role): bool => in_array($role, array_map(static fn(string $key): string => 'uop_' . $key, array_keys(CapabilityRegistry::roles())), true));
        $rights = [];
        foreach (wp_roles()->role_objects as $name => $role) {
            foreach (CapabilityRegistry::all() as $right) if (isset($role->capabilities[$right])) $rights[] = $name . ': ' . $right;
        }
        $held = [];
        foreach ($this->db->rows('SELECT user_id, meta_value FROM %i WHERE meta_key = %s', [$wpdb->usermeta, $wpdb->prefix . 'capabilities']) as $row) {
            foreach (array_keys((array) maybe_unserialize($row['meta_value'])) as $name) {
                if (in_array($name, CapabilityRegistry::all(), true) || in_array($name, array_map(static fn(string $key): string => 'uop_' . $key, array_keys(CapabilityRegistry::roles())), true)) $held[] = $row['user_id'] . ': ' . $name;
            }
        }
        $jobs = $this->table($wpdb->prefix . 'actionscheduler_actions')
            ? $this->db->rows('SELECT a.hook FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE g.slug = %s', [$wpdb->prefix . 'actionscheduler_actions', $wpdb->prefix . 'actionscheduler_groups', ActionSchedulerQueue::GROUP])
            : [];
        $groups = $this->table($wpdb->prefix . 'actionscheduler_groups') ? $this->db->rows('SELECT slug FROM %i WHERE slug = %s', [$wpdb->prefix . 'actionscheduler_groups', ActionSchedulerQueue::GROUP]) : [];
        // Events, their earlier versions (which carry their title) and their own fields.
        $events = $this->db->rows('SELECT ID FROM %i WHERE post_type = %s OR post_title LIKE %s', [$wpdb->posts, EventPostType::TYPE, 'Synthetic event%']);
        $notes = $this->db->rows('SELECT meta_id FROM %i WHERE meta_key = %s', [$wpdb->postmeta, '_synthetic_event_note']);
        $remembered = $this->db->rows('SELECT meta_key FROM %i WHERE meta_key LIKE %s', [$wpdb->usermeta, '%' . $wpdb->esc_like('_' . EventPostType::TYPE)]);
        $addresses = array_values(array_filter((array) get_option('rewrite_rules'), static fn($target): bool => is_string($target) && str_contains($target, EventPostType::TYPE . '=')));
        // The moment at which a responsibility of an account begins or ends next, noted with the account (ADR 322 no. 3).
        $moments = $this->db->rows('SELECT user_id FROM %i WHERE meta_key = %s', [$wpdb->usermeta, $wpdb->prefix . RoleMirror::DUE]);
        return ['moments noted with accounts' => $moments, 'tables' => $this->tables('uop_'), 'settings' => array_values($own), 'roles' => array_values($roles), 'rights of roles' => $rights, 'rights of accounts' => $held, 'jobs' => $jobs, 'job group' => $groups, 'events' => $events, 'fields of events' => $notes,
            'screens of events as accounts remember them' => $remembered, 'address rules of events' => $addresses];
    }

    private const NOTHING = ['moments noted with accounts' => [], 'tables' => [], 'settings' => [], 'roles' => [], 'rights of roles' => [], 'rights of accounts' => [], 'jobs' => [], 'job group' => [], 'events' => [], 'fields of events' => [],
        'screens of events as accounts remember them' => [], 'address rules of events' => []];

    /** P3:479, S-10: deleting the plugin never deletes data by itself. The plugin can come back and go on. */
    public function test_deleting_the_plugin_keeps_everything_unless_a_removal_is_prepared(): void {
        $this->fill();
        $organization = get_option('uop_default_organization_id');
        Bootstrap::deactivate();
        $before = $this->state();
        self::assertCount(28, $this->tables('uop_'));

        DataRemoval::on_plugin_deletion(false);
        self::assertSame($before, $this->state(), 'Deleting the plugin changed something although no removal was prepared.');
        self::assertFalse(DataRemoval::for_site()->uninstall(true));
        self::assertSame($before, $this->state());

        // A preparation that has run out counts as none; only the preparation itself is tidied away.
        DataRemoval::for_site($this->clock('2030-01-02 12:00:00'))->prepare();
        self::assertNotFalse(get_option(DataRemoval::OPTION));
        self::assertFalse(DataRemoval::for_site($this->clock('2030-01-02 12:30:00'))->uninstall(false));
        self::assertSame($before, $this->state());
        self::assertFalse(get_option(DataRemoval::OPTION));

        // Installed again, the plugin goes on with what it had.
        Bootstrap::activate();
        self::assertNotNull(Bootstrap::kernel());
        self::assertSame($organization, get_option('uop_default_organization_id'));
        self::assertSame(2, (int) $this->db->rows('SELECT COUNT(id) AS total FROM %i', [$this->prefix . 'persons'])[0]['total']);
    }

    /**
     * F1-19, F2-18: a prepared removal takes everything the plugin stored, through the way WordPress itself goes
     * when a plugin is deleted. Accounts stay, and so does whatever belongs to something else.
     */
    public function test_a_prepared_removal_deletes_what_the_plugin_stored_and_no_account(): void {
        global $wpdb;
        $accounts = $this->fill();
        add_role('synthetic_club_role', 'Synthetic Club Role', ['read' => true, 'uop_view_people' => true, 'synthetic_right' => true]);
        // A responsibility with a last day leaves a note with the account; a second account carries one as a leftover.
        foreach ($accounts as $account) update_user_option($account->ID, RoleMirror::DUE, '2031-01-01 00:00:00');
        Bootstrap::deactivate();
        // Deactivation took the timer of the library away. The copy of another plugin plans it again.
        $this->timer();
        // Address rules that still name events, as an earlier deactivation may have left them.
        update_option('rewrite_rules', ['event/([^/]+)/?$' => 'index.php?' . EventPostType::TYPE . '=$matches[1]', 'synthetic/?$' => 'index.php?pagename=synthetic']);
        $before = $this->state();
        self::assertIsInt($before['timer']);
        self::assertNotSame(self::NOTHING, $this->left());
        self::assertGreaterThan(0, $before['rows'][$wpdb->prefix . 'actionscheduler_logs'], 'The finished job left log entries to remove.');

        DataRemoval::for_site()->prepare();
        self::assertTrue(uninstall_plugin(self::PLUGIN), 'WordPress found no uninstall routine.');
        wp_cache_flush();
        wp_roles()->for_site();

        self::assertSame(self::NOTHING, $this->left());
        // The events went with their earlier versions; every other post of the website is as it was.
        $others = static fn(array $posts): array => array_values(array_filter($posts, static fn(array $post): bool => !in_array($post['post_type'], [EventPostType::TYPE, 'revision'], true)));
        self::assertGreaterThanOrEqual(5, count($before['posts']) - count($others($before['posts'])), 'Four events and an earlier version were there to remove.');
        self::assertSame(['synthetic'], get_user_meta($accounts['admin']->ID, 'closedpostboxes_page', true), 'What an account remembers about other screens stays.');
        self::assertSame($others($before['posts']), $this->state()['posts']);
        self::assertGreaterThanOrEqual(2, count(get_posts(['post_type' => ['post', 'page'], 'post_status' => 'publish', 's' => 'Synthetic', 'numberposts' => 5])));
        // No account is deleted. Each keeps what it had apart from the roles and rights of the plugin.
        self::assertSame(array_column($before['accounts'], 'ID'), array_column($this->state()['accounts'], 'ID'));
        $now = static fn(\WP_User $account): array => array_keys((array) get_userdata($account->ID)->caps);
        self::assertSame(['administrator'], $now($accounts['admin']));
        self::assertSame(['subscriber'], $now($accounts['both']));
        self::assertSame([], $now($accounts['only']), 'An account that had only a UOP role stays, without a role.');
        self::assertSame(['editor'], $now($accounts['single']));
        self::assertSame(['subscriber', 'uop_right_of_another_plugin'], $now($accounts['foreign']), 'A right of the same beginning that is not the plugin\'s stays.');
        // A role of something else loses the right of the plugin and nothing more.
        self::assertSame(['read' => true, 'synthetic_right' => true], get_role('synthetic_club_role')->capabilities);
        self::assertTrue(get_role('administrator')->has_cap('manage_options'));
        // The job of something else is untouched, and with it the storage of the library.
        self::assertIsInt(as_next_scheduled_action(self::FOREIGN_JOB, [], self::FOREIGN_GROUP));
        self::assertCount(4, $this->tables('actionscheduler_'));
        self::assertSame($before['timer'], wp_next_scheduled(ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']), 'The timer belongs to whatever still uses the library.');
        remove_role('synthetic_club_role');

        // A removal can be repeated, and a new installation starts from nothing.
        DataRemoval::for_site()->prepare();
        self::assertTrue(DataRemoval::for_site()->uninstall(true));
        self::assertSame(self::NOTHING, $this->left());
        $this->install();
        self::assertSame(0, (int) $this->db->rows('SELECT COUNT(id) AS total FROM %i', [$this->prefix . 'persons'])[0]['total']);
        self::assertTrue(get_role('uop_staff')->has_cap('uop_edit_people'));

        // The library remembers the number of a group for ten minutes. A plugin removed and set up again within
        // that time must file its jobs where a search by group finds them, not under the number just deleted.
        $filed = fn(): int => (int) $this->db->rows(
            'SELECT COUNT(a.action_id) AS total FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE g.slug = %s AND a.status = %s',
            [$wpdb->prefix . 'actionscheduler_actions', $wpdb->prefix . 'actionscheduler_groups', ActionSchedulerQueue::GROUP, 'pending']
        )[0]['total'];
        Bootstrap::activate();
        self::assertGreaterThanOrEqual(2, $filed(), 'Activation did not plan the recurring runs.');
        Bootstrap::deactivate();
        DataRemoval::for_site()->prepare();
        self::assertTrue(DataRemoval::for_site()->uninstall(true));
        self::assertSame(0, $filed());
        $this->install();
        Bootstrap::activate();
        self::assertGreaterThanOrEqual(2, $filed(), 'Jobs of a plugin set up again are filed under a group that no longer exists.');
    }

    /**
     * Second review P-07: something else on the website may refuse to let a post go. The removal tries every
     * event once, passes over what is kept, and ends.
     */
    public function test_the_removal_ends_when_something_else_keeps_a_post(): void {
        global $wpdb;
        $this->fill();
        $kept = wp_insert_post(['post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic kept by something else', 'post_status' => 'draft'], true);
        self::assertIsInt($kept);
        $asked = 0;
        $keep = static function ($decision, $post) use ($kept, &$asked) {
            if ($post instanceof \WP_Post && $kept === $post->ID) { ++$asked; return true; }
            return $decision;
        };
        add_filter('pre_delete_post', $keep, PHP_INT_MAX, 2);
        try {
            Bootstrap::deactivate();
            DataRemoval::for_site()->prepare();
            self::assertTrue(DataRemoval::for_site()->uninstall(true));
        } finally {
            remove_filter('pre_delete_post', $keep, PHP_INT_MAX);
        }
        self::assertSame(1, $asked, 'The post something else keeps was tried once.');
        self::assertSame([['ID' => (string) $kept]], $this->db->rows('SELECT ID FROM %i WHERE post_type = %s', [$wpdb->posts, EventPostType::TYPE]));
        self::assertSame([], $this->tables('uop_'));
        // Afterwards the rules of the plugin are back in force for a plugin that is set up again in the same process.
        $this->install();
        self::assertNotEmpty(wp_delete_post($kept, true));
    }

    /**
     * The queue library keeps tables and settings of its own. They go with the plugin only when nothing else can
     * be using them: no copy of the library is loaded and no job of anything else is stored.
     */
    public function test_the_storage_of_the_queue_library_goes_only_when_nothing_else_uses_it(): void {
        global $wpdb;
        $library = ['schema-ActionScheduler_LoggerSchema', 'schema-ActionScheduler_StoreSchema'];
        $this->fill();
        Bootstrap::deactivate();
        DataRemoval::for_site()->prepare();
        self::assertTrue(DataRemoval::for_site()->uninstall(false));
        self::assertSame(self::NOTHING, $this->left());
        self::assertCount(4, $this->tables('actionscheduler_'), 'A job of something else keeps the storage of the library.');
        self::assertIsInt(as_next_scheduled_action(self::FOREIGN_JOB, [], self::FOREIGN_GROUP));
        self::assertSame($library, array_values(array_intersect(array_keys($this->settings()), $library)));

        $this->install();
        $this->fill();
        Bootstrap::deactivate();
        // Now nothing else has a job stored: neither the synthetic one nor a leftover of an earlier test.
        $this->db->execute(
            'DELETE a FROM %i a LEFT JOIN %i g ON g.group_id = a.group_id WHERE g.slug IS NULL OR g.slug NOT IN ( %s, %s, %s )',
            [$wpdb->prefix . 'actionscheduler_actions', $wpdb->prefix . 'actionscheduler_groups', ActionSchedulerQueue::GROUP, ...DataRemoval::LIBRARY_GROUPS]
        );
        self::assertGreaterThan(0, (int) $this->db->rows('SELECT COUNT(*) AS total FROM %i', [$wpdb->prefix . 'actionscheduler_actions'])[0]['total'], 'The housekeeping of the library itself is still stored and must not count.');
        // The timer may have been planned again by a copy of the library that is gone by now.
        $this->timer();
        DataRemoval::for_site()->prepare();
        try {
            self::assertTrue(DataRemoval::for_site()->uninstall(true));
            self::assertCount(4, $this->tables('actionscheduler_'), 'A loaded copy of the library keeps its storage.');
            self::assertIsInt(wp_next_scheduled(ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']), 'A loaded copy of the library keeps its timer.');
            DataRemoval::for_site()->prepare();
            self::assertTrue(DataRemoval::for_site()->uninstall(false));
            self::assertSame(self::NOTHING, $this->left());
            self::assertSame([], $this->tables('actionscheduler_'));
            self::assertSame([], array_values(array_filter(array_keys($this->settings()), static fn(string $name): bool => !str_starts_with($name, $wpdb->prefix))), 'Settings of the library or of the plugin are left.');
            self::assertFalse(wp_next_scheduled(ActionSchedulerQueue::LIBRARY_TIMER, ['WP Cron']));
            self::assertFalse(get_transient('as_is_ensure_recurring_actions_scheduled'));
        } finally {
            // A plugin that brings the library back gets its tables again, without any help.
            (new \ActionScheduler_StoreSchema())->register_tables();
            (new \ActionScheduler_LoggerSchema())->register_tables();
        }
        self::assertCount(4, $this->tables('actionscheduler_'));
        $this->install();
        self::assertGreaterThan(0, as_schedule_single_action(time() + 3600, self::FOREIGN_JOB, [], self::FOREIGN_GROUP), 'The library works again.');
    }

    /** A preparation ends by itself. Before and after the half hour nothing is removed. */
    public function test_a_preparation_ends_by_itself(): void {
        $this->fill();
        Bootstrap::deactivate();
        $at = fn(string $time): DataRemoval => DataRemoval::for_site($this->clock('2030-01-02 ' . $time));
        self::assertSame(0, $at('12:00:00')->prepared_until());
        $until = $at('12:00:00')->prepare();
        self::assertSame(1800, DataRemoval::WINDOW);
        self::assertSame((new DateTimeImmutable('2030-01-02 12:30:00 UTC'))->getTimestamp(), $until);
        self::assertSame($until, $at('12:29:59')->prepared_until());
        self::assertSame(0, $at('12:30:00')->prepared_until());
        self::assertSame($until + 60, $at('12:01:00')->prepare(), 'Preparing again starts the half hour again.');
        $at('12:00:00')->take_back();
        self::assertSame(0, $at('12:00:01')->prepared_until());

        // ZS-03: a stored time further ahead than the half hour was not set by the switch. It counts as none,
        // however it got there, and deleting the plugin then keeps everything and tidies the setting away.
        $noon = (new DateTimeImmutable('2030-01-02 12:00:00 UTC'))->getTimestamp();
        foreach ([DataRemoval::WINDOW + 1, 86400, 10 * 365 * 86400] as $ahead) {
            update_option(DataRemoval::OPTION, $noon + $ahead, false);
            self::assertSame(0, $at('12:00:00')->prepared_until(), $ahead . ' seconds ahead');
        }
        update_option(DataRemoval::OPTION, $noon + DataRemoval::WINDOW, false);
        self::assertSame($noon + DataRemoval::WINDOW, $at('12:00:00')->prepared_until(), 'Exactly the half hour is what the switch sets.');
        update_option(DataRemoval::OPTION, $noon + 86400, false);
        $before = $this->state();
        self::assertFalse($at('12:00:00')->uninstall(false), 'A time far ahead does not prepare a removal.');
        unset($before['settings'][DataRemoval::OPTION]);
        self::assertSame($before, $this->state());

        $at('12:00:00')->prepare();
        $before = $this->state();
        self::assertFalse($at('12:30:00')->uninstall(false), 'One second too late.');
        unset($before['settings'][DataRemoval::OPTION]);
        self::assertSame($before, $this->state());
        $at('12:00:00')->prepare();
        self::assertTrue($at('12:29:59')->uninstall(true), 'In the last second.');
        self::assertSame(self::NOTHING, $this->left());
    }

    /**
     * ZS-12, ZD-03: a removal that breaks off half way must not leave a site on which the plugin can never be set
     * up again. What marks the installation as complete goes first, so the next activation builds what is missing.
     */
    public function test_an_interrupted_removal_can_be_repeated_and_the_plugin_set_up_again(): void {
        global $wpdb;
        $this->fill();
        Bootstrap::deactivate();
        $breaking = new class(new WpdbConnection($wpdb), $this->prefix) implements Connection {
            public int $dropped = 0;
            public bool $broken = true;
            public function __construct(private WpdbConnection $inner, private string $own) {}
            public function identity(): object { return $this->inner->identity(); }
            public function apply_schema(string $ddl, string $lock_name): void { $this->inner->apply_schema($ddl, $lock_name); }
            public function rows(string $sql, array $args = []): array { return $this->inner->rows($sql, $args); }
            public function execute(string $sql, array $args = []): int {
                // The connection is lost at the third table of the plugin.
                if ($this->broken && str_starts_with($sql, 'DROP TABLE') && str_starts_with((string) ($args[0] ?? ''), $this->own) && ++$this->dropped > 2) throw new RuntimeException('Synthetic interruption.');
                return $this->inner->execute($sql, $args);
            }
        };
        $at = fn(string $time): DataRemoval => new DataRemoval($breaking, $wpdb->prefix, $wpdb->options, dirname(__DIR__, 2) . '/schema/manifest.json', $this->clock('2030-01-02 ' . $time));
        $at('12:00:00')->prepare();
        try {
            $at('12:00:01')->uninstall(true);
            self::fail('The synthetic interruption did not happen.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic interruption.', $error->getMessage());
        }
        wp_cache_flush();
        self::assertCount(26, $this->tables('uop_'), 'Two tables are gone, the rest is still there.');
        foreach (DataRemoval::COMPLETION_MARKS as $mark) self::assertFalse(get_option($mark), $mark . ' still tells the plugin it is installed completely.');
        self::assertNotFalse(get_option(DataRemoval::OPTION), 'The preparation stays, so the removal can be repeated.');

        // After the half hour deleting keeps what is left, and the plugin can be set up again: it builds what is missing.
        $breaking->broken = false;
        self::assertFalse($at('12:30:00')->uninstall(true));
        self::assertCount(26, $this->tables('uop_'));
        Bootstrap::activate();
        self::assertNotNull(Bootstrap::kernel(), 'The plugin does not start after an interrupted removal.');
        self::assertSame('good', Installer::health()['status']);
        self::assertCount(28, $this->tables('uop_'));
        self::assertTrue(get_role('uop_staff')->has_cap('uop_edit_people'));
        self::assertGreaterThan(0, (int) get_option('uop_default_organization_id'));
        Bootstrap::deactivate();

        // Within the half hour the removal is simply repeated and finishes.
        $breaking->broken = true;
        $breaking->dropped = 0;
        $at('13:00:00')->prepare();
        try {
            $at('13:00:01')->uninstall(true);
            self::fail('The synthetic interruption did not happen.');
        } catch (RuntimeException $error) {
            self::assertSame('Synthetic interruption.', $error->getMessage());
        }
        $breaking->broken = false;
        self::assertTrue($at('13:29:59')->uninstall(true));
        wp_cache_flush();
        wp_roles()->for_site();
        self::assertSame(self::NOTHING, $this->left());
        $this->install();
    }

    /**
     * The switch follows a right of WordPress: who may delete plugins on the site may decide what deleting means.
     * No role of the plugin gives that right. Whoever lacks it gets one answer, whatever the request says.
     */
    public function test_only_who_may_delete_plugins_can_prepare_the_removal(): void {
        require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
        require_once ABSPATH . 'wp-admin/includes/screen.php';
        add_filter('wp_die_handler', static fn(): \Closure => static function ($message, $title = '', $args = []): void {
            throw new RuntimeException((is_string($message) ? wp_strip_all_tags($message) : 'wp_die') . ' [' . (is_array($args) ? (int) ($args['response'] ?? 0) : (int) $args) . ']');
        }, PHP_INT_MAX);
        $refusal = 'You are not allowed to prepare the removal of the data of UOP Core. [403]';
        $settings = $this->account('subscriber');
        $settings->add_cap('uop_manage_settings');
        $accounts = ['anonymous' => 0, 'subscriber' => $this->account('subscriber')->ID, 'editor' => $this->account('editor')->ID, 'settings right only' => $settings->ID];
        foreach (array_keys(CapabilityRegistry::roles()) as $role) $accounts['uop_' . $role] = $this->account('uop_' . $role)->ID;
        $answer = static function (string $step): string {
            try {
                return (string) RemovalSwitch::decide($step);
            } catch (RuntimeException $refused) {
                return $refused->getMessage();
            }
        };
        $shown = static function (): string {
            ob_start();
            RemovalSwitch::notice();
            return (string) ob_get_clean();
        };
        $admin = $this->account('administrator')->ID;
        $before = $this->state();
        set_current_screen('plugins');
        $_GET[RemovalSwitch::ACTION] = 'ask';
        self::assertCount(9, $accounts);
        foreach ($accounts as $kind => $id) {
            wp_set_current_user($id);
            self::assertFalse(current_user_can(RemovalSwitch::RIGHT), $kind);
            foreach ([wp_create_nonce(RemovalSwitch::ACTION), 'forged', null] as $signature) {
                if (null === $signature) unset($_REQUEST['_wpnonce']); else $_REQUEST['_wpnonce'] = $signature;
                foreach (['prepare', 'take_back', '', 'anything'] as $step) self::assertSame($refusal, $answer($step), $kind . ' is refused with one answer, whatever is asked.');
            }
            self::assertSame(['kept' => 'x'], RemovalSwitch::links(['kept' => 'x']), $kind . ' sees no link.');
            self::assertSame('', $shown(), $kind . ' sees no question.');
        }
        self::assertSame($before, $this->state(), 'A refused request changed something.');

        // The administrator: asking shows the question and changes nothing.
        wp_set_current_user($admin);
        self::assertTrue(current_user_can(RemovalSwitch::RIGHT));
        $links = RemovalSwitch::links(['kept' => 'x']);
        self::assertSame(['kept', RemovalSwitch::ACTION], array_keys($links));
        self::assertStringContainsString('plugins.php?' . RemovalSwitch::ACTION . '=ask', $links[RemovalSwitch::ACTION]);
        self::assertSame('not a list', RemovalSwitch::links('not a list'));
        $question = $shown();
        self::assertStringContainsString('Deleting UOP Core keeps all of its data', $question);
        self::assertStringContainsString('within 30 minutes', $question);
        self::assertStringContainsString('name="action" value="' . RemovalSwitch::ACTION . '"', $question);
        self::assertStringContainsString('name="step" value="prepare"', $question);
        self::assertStringContainsString('name="_wpnonce"', $question);
        self::assertSame($before, $this->state(), 'Asking changed something.');
        unset($_GET[RemovalSwitch::ACTION]);
        self::assertSame('', $shown(), 'Nothing is shown unless asked for.');
        // Without the signature of the form nothing changes, also for the administrator.
        foreach (['forged', wp_create_nonce('another-action'), null] as $signature) {
            if (null === $signature) unset($_REQUEST['_wpnonce']); else $_REQUEST['_wpnonce'] = $signature;
            self::assertStringEndsWith('[403]', $answer('prepare'));
        }
        self::assertSame($before, $this->state(), 'An unsigned request changed something.');

        // With it: prepared for half an hour, visible on the Plugins page whatever the address says, and revocable.
        $_REQUEST['_wpnonce'] = wp_create_nonce(RemovalSwitch::ACTION);
        $until = (int) $answer('prepare');
        self::assertEqualsWithDelta(time() + DataRemoval::WINDOW, $until, 5);
        self::assertSame($until, DataRemoval::for_site()->prepared_until());
        $state = $shown();
        self::assertStringContainsString('The full removal of UOP Core is prepared until', $state);
        self::assertStringContainsString('name="step" value="take_back"', $state);
        set_current_screen('dashboard');
        self::assertSame('', $shown(), 'Only the Plugins page shows the switch.');
        set_current_screen('plugins');
        wp_set_current_user($accounts['uop_org_manager']);
        self::assertSame('', $shown(), 'The state of the switch is shown only to who may use it.');
        wp_set_current_user($admin);
        self::assertSame('0', $answer('take_back'));
        self::assertSame(0, DataRemoval::for_site()->prepared_until());
        self::assertGreaterThanOrEqual($until, (int) $answer('prepare'));
        self::assertSame('0', $answer('anything'), 'An unknown step takes the preparation back.');
        self::assertSame($before, $this->state());
    }
}
