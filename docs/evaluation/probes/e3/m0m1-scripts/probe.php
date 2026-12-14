<?php
// Review probe (disposable worktree only). Run via: wp eval-file tests/probe/probe.php
if (!defined('WP_CLI') || getenv('UOP_TEST_ALLOW_DATABASE') !== '1') { throw new RuntimeException('disposable only'); }
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
use UOP\Core\{Bootstrap, PublicId, TransactionManager};
use UOP\Infrastructure\Database\{DatabaseException, Installer, MigrationState, SchemaInspector, SchemaManifest, WpdbConnection};

global $wpdb;
function out(string $k, $v): void { echo 'PROBE ' . $k . ' = ' . (is_scalar($v) ? var_export($v, true) : json_encode($v)) . "\n"; }
function kernel_booted(): bool { $p = new ReflectionProperty(Bootstrap::class, 'kernel'); return null !== $p->getValue(); }
function attempt(callable $f): string { try { $f(); return 'no-exception'; } catch (Throwable $e) { return get_class($e) . ':' . $e->getCode() . ':' . $e->getMessage(); } }

$db = new WpdbConnection($wpdb);
$state = new MigrationState($db, $wpdb->options);
$prefix = $wpdb->prefix . 'uop_';
$manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
$inspector = new SchemaInspector($db, $manifest, $prefix, $wpdb->collate);

// P1 fresh install cost.
$q = $wpdb->num_queries; $t = microtime(true);
Installer::runner()->run();
out('P1.fresh_install_queries', $wpdb->num_queries - $q);
out('P1.fresh_install_ms', (int) round((microtime(true) - $t) * 1000));
out('P1.health', Installer::health()['status']);
out('P1.collate', $wpdb->collate);

// P2 per-request cost of the M0/M1 gates in healthy state.
$q = $wpdb->num_queries; Bootstrap::errors(); out('P2.env_gate_queries_per_request', $wpdb->num_queries - $q);
$q = $wpdb->num_queries; Installer::ensure_current(); out('P2.ensure_current_queries_per_request', $wpdb->num_queries - $q);
$q = $wpdb->num_queries; get_option('uop_default_organization_id'); get_option('uop_default_organization_id'); out('P2.two_get_option_calls_queries', $wpdb->num_queries - $q);

// P3 column-level charset/collation drift.
$db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL', array($prefix . 'persons'));
out('P3.column_charset_drift.verify_all', attempt(fn () => $inspector->verify_all()));
out('P3.column_charset_drift.health', Installer::health()['status']);
out('P3.column_charset_drift.runner', attempt(fn () => Installer::runner()->run()));
$db->execute('ALTER TABLE %i MODIFY display_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE ' . $wpdb->collate . ' NOT NULL', array($prefix . 'persons'));
// P3b ON UPDATE drift on a DATETIME column.
$db->execute('ALTER TABLE %i MODIFY updated_at DATETIME NOT NULL ON UPDATE CURRENT_TIMESTAMP', array($prefix . 'organizations'));
out('P3b.on_update_drift.verify_all', attempt(fn () => $inspector->verify_all()));
$db->execute('ALTER TABLE %i MODIFY updated_at DATETIME NOT NULL', array($prefix . 'organizations'));
// P3c descending index drift.
out('P3c.desc_index.alter', attempt(fn () => $db->execute('ALTER TABLE %i DROP INDEX ix_primary_email, ADD INDEX ix_primary_email (primary_email DESC)', array($prefix . 'persons'))));
out('P3c.desc_index.verify_all', attempt(fn () => $inspector->verify_all()));
$db->execute('ALTER TABLE %i DROP INDEX ix_primary_email, ADD INDEX ix_primary_email (primary_email)', array($prefix . 'persons'));
out('P3.restored.verify_all', attempt(fn () => $inspector->verify_all()));

// P5 binary parameter where the first table of the statement has no binary column.
$fail_first_nobinary = 0; $fail_first_binary = 0; $fail_no_table = 0; $n = 200; $sample = '';
for ($i = 0; $i < $n; $i++) {
    $bin = PublicId::generate()->to_binary();
    try { $db->rows('SELECT a.id FROM %i a JOIN %i p ON p.organization_id = a.organization_id WHERE p.public_id = %s', array($prefix . 'actor_assignments', $prefix . 'persons', $bin)); }
    catch (DatabaseException $e) { $fail_first_nobinary++; $sample = $e->getCode() . ':' . $e->getMessage() . ' | wpdb: ' . $wpdb->last_error; }
    try { $db->rows('SELECT a.id FROM %i p JOIN %i a ON p.organization_id = a.organization_id WHERE p.public_id = %s', array($prefix . 'persons', $prefix . 'actor_assignments', $bin)); }
    catch (DatabaseException $e) { $fail_first_binary++; }
    try { $db->rows('SELECT HEX(%s) AS h', array($bin)); } catch (DatabaseException $e) { $fail_no_table++; }
}
out('P5.binary_param.first_table_without_binary.failures_of_' . $n, $fail_first_nobinary);
out('P5.binary_param.first_table_with_binary.failures_of_' . $n, $fail_first_binary);
out('P5.binary_param.no_table.failures_of_' . $n, $fail_no_table);
out('P5.sample_error', $sample);

// P6 binary roundtrip fuzz through INSERT/SELECT on a BINARY(16) column.
$mismatch = 0; $errors = 0; $count = 0;
$specials = array("\x00", "'", '"', '\\', '%', "\x1a", "\n", "\r", '{', '}', '%s', '%d', "\xe0'", "\xf0\\", "\xbf'", "\xc3\x28", '%i', "\x80");
$make = static function (string $bytes): string { $bytes = str_pad(substr($bytes, 0, 16), 16, random_bytes(16)); $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40); $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80); return $bytes; };
$candidates = array();
foreach ($specials as $s) { foreach (array(0, 1, 9, 12, 14) as $pos) { $candidates[] = $make(substr(random_bytes(16), 0, $pos) . $s . random_bytes(16)); } }
for ($i = 0; $i < 1500; $i++) { $candidates[] = PublicId::generate()->to_binary(); }
foreach ($candidates as $i => $bin) {
    try {
        $id = PublicId::from_binary($bin);
        $db->execute('INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)', array($prefix . 'organizations', $id->to_binary(), 'fuzz', 'fuzz-' . $i, 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00'));
        $rows = $db->rows('SELECT public_id FROM %i WHERE slug = %s', array($prefix . 'organizations', 'fuzz-' . $i));
        $back = $db->rows('SELECT slug FROM %i WHERE public_id = %s', array($prefix . 'organizations', $id->to_binary()));
        if (!$rows || $rows[0]['public_id'] !== $bin || !$back || $back[0]['slug'] !== 'fuzz-' . $i) { $mismatch++; }
        $count++;
    } catch (Throwable $e) { $errors++; }
}
$db->execute('DELETE FROM %i WHERE name = %s', array($prefix . 'organizations', 'fuzz'));
out('P6.binary_roundtrip', array('tested' => $count, 'mismatch' => $mismatch, 'errors' => $errors));

// P10 real InnoDB deadlock through WpdbConnection + TransactionManager.
foreach (array('dl-a', 'dl-b', 'dl-c', 'dl-d', 'dl-e') as $slug) {
    $db->execute('INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)', array($prefix . 'organizations', PublicId::generate()->to_binary(), 'dl', $slug, 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00'));
}
$other = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
$table = $prefix . 'organizations';
$attempts = 0; $pauses = 0; $after = 0; $other_result = 'n/a';
$tx = new TransactionManager($db, function (int $us) use (&$pauses, $other, &$other_result): void {
    ++$pauses;
    $r = $other->reap_async_query();
    $other_result = false === $r ? 'error ' . $other->errno : 'ok';
    $other->query('COMMIT');
}, static function (): void {});
$result = attempt(function () use ($tx, $db, $other, $table, &$attempts, &$after) {
    $tx->run(function () use ($tx, $db, $other, $table, &$attempts, &$after) {
        ++$attempts;
        $tx->after_commit(function () use (&$after) { ++$after; });
        $db->execute('UPDATE %i SET name = %s WHERE slug = %s', array($table, 't1', 'dl-a'));
        if (1 === $attempts) {
            $other->query('START TRANSACTION');
            $other->query("UPDATE `$table` SET name = 't2' WHERE slug IN ('dl-b','dl-c','dl-d','dl-e')");
            $other->query("UPDATE `$table` SET name = 't2' WHERE slug = 'dl-a'", MYSQLI_ASYNC);
            usleep(400000);
        }
        $db->execute('UPDATE %i SET name = %s WHERE slug = %s', array($table, 't1', 'dl-b'));
    });
});
if (0 === $pauses) { $r = $other->reap_async_query(); $other_result = false === $r ? 'error ' . $other->errno : 'ok'; $other->query('COMMIT'); }
out('P10.real_deadlock', array('result' => $result, 'attempts' => $attempts, 'pauses' => $pauses, 'after_commit_callbacks' => $after, 'other_session' => $other_result, 'final' => $db->rows('SELECT slug,name FROM %i WHERE name IN (%s,%s,%s) ORDER BY slug', array($table, 'dl', 't1', 't2'))));
$other->close();
$db->execute('DELETE FROM %i WHERE slug LIKE %s', array($table, 'dl-%'));

// P7 installed schema newer than code (live site has 2/2, main ships migration 1).
$state->write('uop_db_version', 2); $state->write('uop_data_version', 2);
$state->write('uop_migration_status', array('status' => 'complete', 'version' => 2));
Bootstrap::deactivate();
for ($i = 1; $i <= 2; $i++) {
    $q = $wpdb->num_queries; Bootstrap::boot();
    out("P7.newer_schema.boot{$i}", array('kernel_booted' => kernel_booted(), 'queries' => $wpdb->num_queries - $q, 'status' => $state->read('uop_migration_status'), 'db_version' => $state->read('uop_db_version')));
}
$state->write('uop_db_version', 1); $state->write('uop_data_version', 1);
Installer::runner()->run();

// P8 persistent failure: every request retries the whole migration.
$wpdb->query("CREATE TABLE {$prefix}zz_foreign (id INT NOT NULL) ENGINE=InnoDB");
$state->write('uop_db_version', 0); $state->write('uop_data_version', 0);
Bootstrap::deactivate();
for ($i = 1; $i <= 3; $i++) {
    $q = $wpdb->num_queries; $t = microtime(true); Bootstrap::boot();
    out("P8.persistent_failure.boot{$i}", array('kernel_booted' => kernel_booted(), 'queries' => $wpdb->num_queries - $q, 'ms' => (int) round((microtime(true) - $t) * 1000), 'status' => $state->read('uop_migration_status')));
}
$wpdb->query("DROP TABLE {$prefix}zz_foreign");
Installer::runner()->run();
out('P8.recovered.health', Installer::health()['status']);

// P9 default organization slug changed by later business action.
$db->execute('UPDATE %i SET slug = %s WHERE slug = %s', array($prefix . 'organizations', 'verein-musterstadt', 'default'));
out('P9.slug_renamed.runner', attempt(fn () => Installer::runner()->run()));
out('P9.slug_renamed.health', Installer::health()['status']);
out('P9.slug_renamed.status', $state->read('uop_migration_status'));
$db->execute('UPDATE %i SET slug = %s WHERE slug = %s', array($prefix . 'organizations', 'default', 'verein-musterstadt'));
Installer::runner()->run();
// P9b archived default organization still counts.
out('P9b.final.health', Installer::health()['status']);
out('DONE', true);
