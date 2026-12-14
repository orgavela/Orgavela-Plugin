<?php
namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use UOP\Core\{Bootstrap, PublicId};
use UOP\Infrastructure\Database\{Installer, SchemaInspector, SchemaManifest, WpdbConnection};

/** Review probes: each test states the documented contract and is expected to be RED on 8631d5e. */
final class ReviewProbeTest extends TestCase {
    private WpdbConnection $db;
    private string $prefix;
    protected function setUp(): void {
        global $wpdb;
        Bootstrap::deactivate();
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        Installer::runner()->run();
    }
    public function test_column_level_charset_drift_is_detected(): void {
        global $wpdb;
        $table = $this->prefix . 'persons';
        $this->db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL', [$table]);
        try {
            $inspector = new SchemaInspector($this->db, new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json'), $this->prefix, $wpdb->collate);
            $detected = false;
            try { $inspector->verify_all(); } catch (RuntimeException) { $detected = true; }
            self::assertTrue($detected, 'latin1 column inside a utf8mb4 table passed schema verification');
            self::assertSame('critical', Installer::health()['status']);
        } finally {
            $this->db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE ' . $wpdb->collate . ' NOT NULL', [$table]);
        }
    }
    public function test_public_id_parameter_works_when_first_table_has_no_binary_column(): void {
        // actor_assignments, profile_values, registration_values and retention_rules have no BINARY column.
        $rows = $this->db->rows(
            'SELECT a.id FROM %i a JOIN %i p ON p.organization_id = a.organization_id WHERE p.public_id = %s',
            [$this->prefix . 'actor_assignments', $this->prefix . 'persons', PublicId::from_string('8f0e9a7c-b1d2-4e3f-9a8b-c7d6e5f4a3b2')->to_binary()]
        );
        self::assertSame([], $rows);
    }
    public function test_failed_migration_is_not_fully_retried_on_every_request(): void {
        global $wpdb;
        $wpdb->query("CREATE TABLE {$this->prefix}zz_foreign (id INT NOT NULL) ENGINE=InnoDB");
        $this->db->execute("UPDATE %i SET option_value = '0' WHERE option_name IN ('uop_db_version','uop_data_version')", [$wpdb->options]);
        try {
            Bootstrap::boot();
            $before = $wpdb->num_queries;
            Bootstrap::boot();
            self::assertLessThan(50, $wpdb->num_queries - $before, 'A known-failed migration re-runs the whole verification on the next request');
        } finally {
            $wpdb->query("DROP TABLE {$this->prefix}zz_foreign");
            $this->db->execute("UPDATE %i SET option_value = '1' WHERE option_name IN ('uop_db_version','uop_data_version')", [$wpdb->options]);
            Installer::runner()->run();
        }
    }
}
