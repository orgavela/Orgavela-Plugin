<?php
// Review probe: real InnoDB deadlock through WpdbConnection + TransactionManager (disposable only).
if (!defined('WP_CLI') || getenv('UOP_TEST_ALLOW_DATABASE') !== '1') { throw new RuntimeException('disposable only'); }
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
use UOP\Core\{PublicId, TransactionManager};
use UOP\Infrastructure\Database\{Installer, WpdbConnection};
global $wpdb;
$db = new WpdbConnection($wpdb);
$table = $wpdb->prefix . 'uop_organizations';
echo 'OPTIONS ' . json_encode($wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'uop\\_%'")) . "\n";
echo 'STATE ' . json_encode(array('health' => Installer::health()['status'], 'orgs' => $wpdb->get_var("SELECT COUNT(*) FROM `$table`"), 'status' => get_option('uop_migration_status'))) . "\n";
foreach (array('dl-a', 'dl-b', 'dl-c', 'dl-d', 'dl-e') as $slug) {
    $db->execute('INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)', array($table, PublicId::generate()->to_binary(), 'dl', $slug, 'active', '2030-01-01 00:00:00', '2030-01-01 00:00:00'));
}
foreach (array(1, 2) as $round) {
    $other = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    $other->query('SET SESSION innodb_lock_wait_timeout = 5');
    $wpdb->query('SET SESSION innodb_lock_wait_timeout = 5');
    $attempts = 0; $pauses = 0; $after = array(); $other_result = 'n/a'; $pause_values = array();
    $tx = new TransactionManager($db, function (int $us) use (&$pauses, &$pause_values, $other, &$other_result): void {
        ++$pauses; $pause_values[] = $us;
        $r = $other->reap_async_query();
        $other_result = false === $r ? 'error ' . $other->errno : 'ok';
        $other->query('COMMIT');
    }, static function (): void {});
    $error = 'none';
    try {
        $tx->run(function () use ($tx, $db, $other, $table, $round, &$attempts, &$after) {
            ++$attempts; $n = $attempts;
            $tx->after_commit(function () use (&$after, $n) { $after[] = $n; });
            $db->execute('UPDATE %i SET name = %s WHERE slug = %s', array($table, 't1-' . $round, 'dl-a'));
            if (1 === $attempts) {
                $other->query('START TRANSACTION');
                foreach (array('dl-b', 'dl-c', 'dl-d', 'dl-e') as $slug) { $other->query("UPDATE `$table` SET name = 't2-$round' WHERE slug = '$slug'"); }
                $other->query("UPDATE `$table` SET name = 't2-$round' WHERE slug = 'dl-a'", MYSQLI_ASYNC);
                usleep(500000);
            }
            $db->execute('UPDATE %i SET name = %s WHERE slug = %s', array($table, 't1-' . $round, 'dl-b'));
        });
    } catch (Throwable $e) { $error = get_class($e) . ':' . $e->getCode() . ':' . $e->getMessage(); }
    if (0 === $pauses) { $r = $other->reap_async_query(); $other_result = false === $r ? 'error ' . $other->errno : 'ok'; $other->query('COMMIT'); }
    echo "DEADLOCK round $round " . json_encode(array('error' => $error, 'attempts' => $attempts, 'pauses' => $pauses, 'pause_us' => $pause_values, 'after_commit_ran_for_attempts' => $after, 'other_session' => $other_result, 'final' => $db->rows('SELECT slug,name FROM %i WHERE slug LIKE %s ORDER BY slug', array($table, 'dl-%')))) . "\n";
    $other->close();
}
$db->execute('DELETE FROM %i WHERE slug LIKE %s', array($table, 'dl-%'));
