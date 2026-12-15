<?php
namespace UOP\Tests\Integration;

use UOP\Core\{Bootstrap, PublicId};
use UOP\Infrastructure\Database\{DatabaseException, Installer, MigrationState, SchemaDriftException, SchemaInspector, SchemaManifest, SchemaNewerThanCodeException, WpdbConnection};

/**
 * Regression tests for the findings of evaluation strand E3 on installation and migration
 * (F1-01, F1-02, F1-04, F1-05, F1-07 to F1-10, F1-13, Z-07). Synthetic data only.
 */
final class MigrationGateTest extends IntegrationTestCase {
    private WpdbConnection $db;
    private MigrationState $state;
    private SchemaManifest $manifest;
    private string $prefix;

    protected function setUp(): void {
        global $wpdb;
        Bootstrap::deactivate();
        $this->db = new WpdbConnection($wpdb);
        $this->state = new MigrationState($this->db, $wpdb->options);
        $this->manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        $this->prefix = $wpdb->prefix . 'uop_';
        $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . 'zz_foreign']);
        foreach (array_keys($this->manifest->tables()) as $name) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $name]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified'] as $key) delete_option($key);
    }

    protected function tearDown(): void {
        Bootstrap::deactivate();
        remove_action('admin_init', [Bootstrap::class, 'migrate_from_admin']);
        remove_all_actions('admin_notices');
        wp_set_current_user(0);
        $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . 'zz_foreign']);
    }

    private function tables(): array {
        return $this->db->rows('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, %d) = %s', [strlen($this->prefix), $this->prefix]);
    }

    private function inspector(): SchemaInspector {
        global $wpdb;
        return new SchemaInspector($this->db, $this->manifest, $this->prefix, $wpdb->collate);
    }

    private function notices(): string {
        ob_start();
        do_action('admin_notices');
        return (string) ob_get_clean();
    }

    /** F1-02, F1-09: a failure is recorded with step, cause and count and is not repeated on every request. */
    public function test_failed_migration_waits_with_growing_delay_instead_of_running_on_every_request(): void {
        global $wpdb;
        $wpdb->query("CREATE TABLE {$this->prefix}zz_foreign (id INT NOT NULL) ENGINE=InnoDB");

        Bootstrap::boot('cli');
        $first = $this->state->read('uop_migration_status');
        self::assertSame(['failed', 1, 'verify', 'table_set', 1], [$first['status'], $first['version'], $first['step'], $first['reason'], $first['attempts']]);
        self::assertSame(SchemaDriftException::class, $first['error_type']);
        self::assertSame(0, (int) $this->state->read('uop_db_version', 0));

        // The very next requests, whatever their origin, must not run the migration again.
        foreach (['cli', 'cron', 'visitor'] as $context) {
            $before = $wpdb->num_queries;
            Bootstrap::boot($context);
            self::assertLessThanOrEqual(3, $wpdb->num_queries - $before, 'A known-failed migration ran again in context ' . $context);
        }
        self::assertSame($first, $this->state->read('uop_migration_status'), 'Waiting requests must not change the stored failure.');
        self::assertFalse(Installer::migrate_if_due());
        $health = Installer::health();
        self::assertSame('critical', $health['status']);
        self::assertStringContainsString('Step: verify. Table: none. Reason: table_set.', $health['description']);
        self::assertStringContainsString('Attempts: 1.', $health['description']);
        self::assertStringNotContainsString('Next automatic attempt (UTC): none', $health['description']);

        // Once the waiting period of 30 seconds has passed, exactly one further attempt is made.
        $first['failed_at'] = gmdate('Y-m-d H:i:s', time() - 31);
        $this->state->write('uop_migration_status', $first);
        Bootstrap::boot('cron');
        $second = $this->state->read('uop_migration_status');
        self::assertSame(['failed', 2], [$second['status'], $second['attempts']]);
        // The second waiting period is 60 seconds: 31 seconds are not enough any more.
        $second['failed_at'] = gmdate('Y-m-d H:i:s', time() - 31);
        $this->state->write('uop_migration_status', $second);
        Bootstrap::boot('cli');
        self::assertSame(2, $this->state->read('uop_migration_status')['attempts']);

        // After the cause is removed, an explicit retry does not wait.
        $wpdb->query("DROP TABLE {$this->prefix}zz_foreign");
        self::assertTrue(Installer::migrate_if_due(true));
        self::assertSame(['status' => 'complete', 'version' => 1], $this->state->read('uop_migration_status'));
        self::assertSame('good', Installer::health()['status']);
    }

    public function test_waiting_period_doubles_up_to_one_hour(): void {
        $at = strtotime('2030-01-02 03:04:05 UTC');
        $failed = static fn (int $attempts): array => ['status' => 'failed', 'attempts' => $attempts, 'failed_at' => '2030-01-02 03:04:05'];
        self::assertSame($at + 30, Installer::retry_at($failed(1)));
        self::assertSame($at + 60, Installer::retry_at($failed(2)));
        self::assertSame($at + 960, Installer::retry_at($failed(6)));
        self::assertSame($at + 3600, Installer::retry_at($failed(8)));
        self::assertSame($at + 3600, Installer::retry_at($failed(500)));
        // A run that died without reaching its error handler counts from its start.
        self::assertSame($at + 30, Installer::retry_at(['status' => 'running', 'attempts' => 1, 'started_at' => '2030-01-02 03:04:05']));
        foreach ([[], ['status' => 'complete', 'version' => 1], ['status' => 'failed'], ['status' => 'failed', 'attempts' => 2, 'failed_at' => 'yesterday']] as $status) {
            self::assertSame(0, Installer::retry_at($status));
        }
    }

    /** F1-10: no table is created while a visitor is served. */
    public function test_visitor_request_never_creates_tables(): void {
        Bootstrap::boot('visitor');
        self::assertSame([], $this->tables());
        self::assertNull($this->state->read('uop_migration_status'));
        self::assertFalse(get_option('uop_environment_verified'), 'A visitor request must not write plugin state.');
        Bootstrap::boot('cli');
        self::assertCount(count($this->manifest->tables()), $this->tables());
        self::assertSame('good', Installer::health()['status']);
    }

    /** F1-10, Z-07: in the administration only an administrator triggers a migration and sees diagnostics. */
    public function test_admin_request_migrates_and_shows_notices_for_administrators_only(): void {
        $subscriber = wp_create_user('uop_sub_' . bin2hex(random_bytes(4)), wp_generate_password(20), 'sub_' . bin2hex(random_bytes(4)) . '@example.invalid');
        self::assertIsInt($subscriber);
        $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
        self::assertNotEmpty($admin);

        Bootstrap::boot('admin');
        self::assertSame([], $this->tables(), 'The migration must wait until WordPress knows the user.');
        self::assertNotFalse(has_action('admin_init', [Bootstrap::class, 'migrate_from_admin']));

        wp_set_current_user($subscriber);
        Bootstrap::migrate_from_admin();
        self::assertSame([], $this->tables(), 'A user without plugin rights must not trigger a migration.');
        self::assertSame('', $this->notices());

        wp_set_current_user((int) $admin[0]);
        Bootstrap::migrate_from_admin();
        self::assertCount(count($this->manifest->tables()), $this->tables());
        self::assertStringContainsString('notice-success', $this->notices());
        wp_set_current_user($subscriber);
        self::assertSame('', $this->notices(), 'Diagnostics are for administrators only.');
    }

    /** F1-01: a database written by a newer plugin version stops the plugin and changes nothing. */
    public function test_database_newer_than_plugin_is_reported_and_left_untouched(): void {
        global $wpdb;
        Installer::runner()->run();
        $this->state->write('uop_db_version', 2);
        $this->state->write('uop_data_version', 2);
        $this->state->write('uop_migration_status', ['status' => 'complete', 'version' => 2]);
        $tables = $this->db->rows('SHOW CREATE TABLE %i', [$this->prefix . 'organizations']);

        self::assertSame(Installer::STATE_NEWER, Installer::schema_state()['state']);
        Bootstrap::boot('cli'); // Remembers the passed environment check, so the loop measures the schema gate alone.
        foreach (['cli', 'cron', 'admin', 'visitor'] as $context) {
            $before = $wpdb->num_queries;
            Bootstrap::boot($context);
            self::assertLessThanOrEqual(3, $wpdb->num_queries - $before);
        }
        self::assertFalse(has_action('admin_init', [Bootstrap::class, 'migrate_from_admin']));
        self::assertFalse(Installer::migrate_if_due(true));
        try { Installer::runner()->run(); self::fail('A newer database was accepted.'); }
        catch (SchemaNewerThanCodeException) {}
        self::assertSame(['status' => 'complete', 'version' => 2], $this->state->read('uop_migration_status'));
        self::assertSame(2, (int) $this->state->read('uop_db_version'));
        self::assertSame($tables, $this->db->rows('SHOW CREATE TABLE %i', [$this->prefix . 'organizations']));
        $health = Installer::health();
        self::assertSame('critical', $health['status']);
        self::assertStringContainsString('database_newer_than_plugin', $health['description']);
        $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
        wp_set_current_user((int) $admin[0]);
        self::assertStringContainsString('newer version of UOP Core', $this->notices());
    }

    /** F1-04: a single latin1 column inside a utf8mb4 table is drift. */
    public function test_column_level_charset_drift_is_detected(): void {
        global $wpdb;
        Installer::runner()->run();
        $table = $this->prefix . 'persons';
        $this->db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL', [$table]);
        try {
            $this->inspector()->verify_all();
            self::fail('A latin1 column inside a utf8mb4 table passed schema verification.');
        } catch (SchemaDriftException $error) {
            self::assertSame(['column_charset', 'persons'], [$error->reason(), $error->table()]);
        }
        $health = Installer::health();
        self::assertSame('critical', $health['status']);
        self::assertStringContainsString('Table: persons. Reason: column_charset.', $health['description']);
        // The same character set with another collation is drift as well.
        $other = 'utf8mb4_bin' === $wpdb->collate ? 'utf8mb4_general_ci' : 'utf8mb4_bin';
        $this->db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE ' . $other . ' NOT NULL', [$table]);
        try { $this->inspector()->verify_table('persons'); self::fail('A column with a foreign collation passed.'); }
        catch (SchemaDriftException $error) { self::assertSame('column_charset', $error->reason()); }
        $this->db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE ' . $wpdb->collate . ' NOT NULL', [$table]);
        $this->inspector()->verify_all();
    }

    /** F1-04: a descending index part is drift. */
    public function test_descending_index_is_detected(): void {
        Installer::runner()->run();
        $table = $this->prefix . 'persons';
        $this->db->execute('ALTER TABLE %i DROP INDEX ix_org_status_id, ADD INDEX ix_org_status_id (organization_id, status, id DESC)', [$table]);
        try { $this->inspector()->verify_all(); self::fail('A descending index passed schema verification.'); }
        catch (SchemaDriftException $error) { self::assertSame(['index_order', 'persons'], [$error->reason(), $error->table()]); }
        $this->db->execute('ALTER TABLE %i DROP INDEX ix_org_status_id, ADD INDEX ix_org_status_id (organization_id, status, id)', [$table]);
        $this->inspector()->verify_all();
    }

    /** F1-05: a binary ID binds independently of the tables a statement names first. */
    public function test_binary_id_is_bound_as_hex_literal(): void {
        Installer::runner()->run();
        // actor_assignments has no binary column; this is where raw bytes used to be rejected.
        $sql = 'SELECT a.id FROM %i a JOIN %i p ON p.organization_id = a.organization_id WHERE p.public_id = ';
        $tables = [$this->prefix . 'actor_assignments', $this->prefix . 'persons'];
        $invalid_text = "\xff\xfe\xfd\xfc\xfb\xfa\x4f\x80\x8f\x00\x27\x5c\x25\x0a\x0d\x1a";
        try { $this->db->rows($sql . '%s', [...$tables, $invalid_text]); self::fail('Control: raw bytes were expected to be rejected as text.'); }
        catch (DatabaseException) {}
        self::assertSame([], $this->db->rows($sql . '%b', [...$tables, $invalid_text]));
        for ($i = 0; $i < 200; ++$i) {
            self::assertSame([], $this->db->rows($sql . '%b', [...$tables, PublicId::generate()->to_binary()]));
        }
        // Bytes that look like quotes, escapes, percent signs and NUL survive a round trip unchanged.
        $org = (int) $this->state->read('uop_default_organization_id');
        $this->db->execute('INSERT INTO %i (public_id,organization_id,display_name,status,created_at,updated_at) VALUES (%b,%d,%s,%s,%s,%s)', [$this->prefix . 'persons', $invalid_text, $org, '100 % Fixture', 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00']);
        $this->db->execute('INSERT INTO %i (organization_id,user_id,role_key,scope_type,scope_id,sensitivity_ceiling,status,created_at,updated_at) VALUES (%d,%d,%s,%s,%d,%s,%s,%s,%s)', [$this->prefix . 'actor_assignments', $org, 1, 'viewer', 'organization', 0, 'personal', 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00']);
        self::assertCount(1, $this->db->rows($sql . '%b', [...$tables, $invalid_text]));
        $stored = $this->db->rows('SELECT public_id, display_name FROM %i WHERE public_id = %b AND display_name = %s', [$this->prefix . 'persons', $invalid_text, '100 % Fixture']);
        self::assertSame([['public_id' => $invalid_text, 'display_name' => '100 % Fixture']], $stored);
        try { $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'persons', 5]); self::fail('A non-string binary value was accepted.'); }
        catch (\LogicException) {}
    }

    /** F1-07: the default organization is identified by its stored ID, not by its changeable short name. */
    public function test_default_organization_survives_a_changed_short_name(): void {
        Installer::runner()->run();
        $id = (int) $this->state->read('uop_default_organization_id');
        $this->db->execute('UPDATE %i SET slug = %s WHERE id = %d', [$this->prefix . 'organizations', 'renamed', $id]);
        Installer::runner()->run();
        self::assertSame('good', Installer::health()['status']);
        self::assertSame($id, (int) $this->state->read('uop_default_organization_id'));
        self::assertCount(1, $this->db->rows('SELECT id FROM %i', [$this->prefix . 'organizations']));
        // A pointer to a missing organization is still an error.
        $this->state->write('uop_default_organization_id', $id + 1000);
        try { Installer::runner()->run(); self::fail('A dangling default organization pointer was accepted.'); }
        catch (\RuntimeException $error) { self::assertSame('Default organization seed is inconsistent.', $error->getMessage()); }
        $this->state->write('uop_default_organization_id', $id);
        Installer::runner()->run();
    }

    /** F1-08: an unchanged environment is not checked with live queries on every request. */
    public function test_passed_environment_check_is_remembered_until_something_changes(): void {
        global $wpdb, $wp_version;
        Installer::runner()->run();
        Bootstrap::boot('visitor');
        self::assertFalse(get_option('uop_environment_verified'), 'A visitor request must not store the result.');
        Bootstrap::deactivate();
        Bootstrap::boot('cron');
        $remembered = get_option('uop_environment_verified');
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $remembered);
        $addresses = get_option('uop_rewrite_version');
        self::assertIsString($addresses, 'The first start notes that the address rules know the events.');
        Bootstrap::deactivate();
        // Between two requests of a running plugin nothing switches it off; the test does, to start it a second time.
        // Switching off takes the note about the address rules away so that they are renewed once (ADR 317). Put back,
        // the second start is what it stands for: a request of a plugin that has been running.
        update_option('uop_rewrite_version', $addresses, true);
        $before = $wpdb->num_queries;
        Bootstrap::boot('visitor');
        self::assertLessThanOrEqual(2, $wpdb->num_queries - $before, 'The remembered check still costs live queries.');
        // A changed WordPress version invalidates the remembered result.
        $original = $wp_version;
        try {
            $wp_version = $original . '.99';
            Bootstrap::deactivate();
            update_option('uop_rewrite_version', $addresses, true);
            $before = $wpdb->num_queries;
            Bootstrap::boot('cron');
            self::assertGreaterThanOrEqual(4, $wpdb->num_queries - $before);
            self::assertNotSame($remembered, get_option('uop_environment_verified'));
            // An unsupported environment is never remembered and still blocks the start.
            $wp_version = '6.8';
            Bootstrap::deactivate();
            delete_option('uop_environment_verified');
            Bootstrap::boot('cron');
            self::assertFalse(get_option('uop_environment_verified'));
            self::assertContains('wordpress_minimum', Bootstrap::errors());
        } finally { $wp_version = $original; delete_option('uop_environment_verified'); }
    }

    /** F1-08: one statement is one round trip; no connection probe is sent before it. */
    public function test_statements_are_not_preceded_by_a_connection_probe(): void {
        $questions = fn (): int => (int) $this->db->rows("SHOW SESSION STATUS LIKE 'Questions'")[0]['Value'];
        $start = $questions();
        for ($i = 0; $i < 5; ++$i) $this->db->rows('SELECT 1 AS one');
        self::assertLessThanOrEqual(7, $questions() - $start, 'More statements reached the server than were executed.');
    }

    /** F1-13: creating a missing table does not depend on how WordPress reports a failed DESCRIBE. */
    public function test_missing_tables_are_created_without_probing_them(): void {
        $seen = [];
        $filter = static function (string $query) use (&$seen): string { $seen[] = strtok($query, ' '); return $query; };
        add_filter('query', $filter);
        try { Installer::runner()->run(); } finally { remove_filter('query', $filter); }
        self::assertNotContains('DESCRIBE', $seen);
        self::assertSame(count($this->manifest->tables()), count(array_keys($seen, 'CREATE', true)));
        $this->inspector()->verify_all();
        // An existing table with a missing index is still aligned additively.
        $this->db->execute('ALTER TABLE %i DROP INDEX ix_primary_email', [$this->prefix . 'persons']);
        $this->state->write('uop_db_version', 0);
        $this->state->write('uop_data_version', 0);
        $this->state->write('uop_migration_progress_1', []);
        Installer::runner()->run();
        $this->inspector()->verify_all();
    }

    /** ZD-11: a damaged checkpoint counts as none. The migration runs through instead of failing at every attempt. */
    public function test_a_damaged_checkpoint_does_not_block_the_migration(): void {
        foreach (['damaged', 7, false, null] as $damaged) {
            $this->state->write('uop_db_version', 0);
            $this->state->write('uop_data_version', 0);
            $this->state->write('uop_migration_progress_1', $damaged);
            Installer::runner()->run();
            self::assertSame('complete', $this->state->read('uop_migration_status')['status'], var_export($damaged, true));
            self::assertSame([], $this->state->read('uop_migration_progress_1'));
            $this->inspector()->verify_all();
        }
        self::assertSame(1, (int) $this->db->rows('SELECT COUNT(id) AS total FROM %i', [$this->prefix . 'organizations'])[0]['total'], 'Repeating the steps created the default organization again.');
    }
}
