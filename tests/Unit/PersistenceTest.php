<?php
namespace UOP\Tests\Unit;

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UOP\Core\{PublicId, CorrelationId, SystemClock, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Connection, DatabaseException, PageRequest, ScopedRepository, SchemaManifest};

final class RecordingConnection implements Connection {
    public function identity(): object { return $this; }
    public function apply_schema(string $ddl, string $lock_name): void { throw new LogicException('DDL is not part of this unit fixture.'); }
    public array $statements = [];
    /** Set to simulate other code holding a transaction open on the same connection. */
    public bool $foreign_transaction = false;
    public function execute(string $sql, array $args = []): int {
        $this->statements[] = [$sql, $args];
        if ('SET TRANSACTION READ WRITE' === $sql && $this->foreign_transaction) throw new DatabaseException('Database operation failed.', 1568);
        return 1;
    }
    public function rows(string $sql, array $args = []): array { $this->execute($sql, $args); return []; }
}

final class PersistenceTest extends TestCase {
    public function test_public_id_binary_roundtrip_version_variant_and_uniqueness(): void {
        $seen = [];
        for ($i = 0; $i < 1000; ++$i) {
            $id = PublicId::generate();
            self::assertSame(16, strlen($id->to_binary()));
            self::assertMatchesRegularExpression('/^[a-f0-9-]{14}4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $id->to_string());
            self::assertSame($id->to_string(), PublicId::from_binary($id->to_binary())->to_string());
            self::assertSame($id->to_binary(), PublicId::from_string($id->to_string())->to_binary());
            self::assertArrayNotHasKey($id->to_string(), $seen);
            $seen[$id->to_string()] = true;
        }
        $correlation = CorrelationId::generate();
        self::assertSame($correlation->to_string(), PublicId::from_binary($correlation->to_binary())->to_string());
    }
    public function test_invalid_ids_fail_before_any_repository_query(): void {
        $db = new RecordingConnection();
        $repo = new class($db, 'wp_uop_persons', ['id', 'public_id', 'organization_id']) extends ScopedRepository {};
        foreach (['', '1', '../person', '00000000-0000-0000-0000-000000000000', '550E8400-E29B-41D4-A716-446655440000', "550e8400-e29b-41d4-a716-446655440000\n"] as $raw) {
            try { $repo->find(new OrgScope(1), PublicId::from_string($raw)); self::fail('Invalid UUID accepted'); }
            catch (InvalidArgumentException) { self::assertSame([], $db->statements); }
        }
        foreach (['', random_bytes(15), str_repeat("\0", 16)] as $binary) {
            try { PublicId::from_binary($binary); self::fail('Invalid bytes accepted'); }
            catch (InvalidArgumentException) { self::assertSame([], $db->statements); }
        }
    }
    public function test_clock_is_utc_even_when_process_timezone_is_not(): void {
        $zone = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Auckland');
            self::assertSame('UTC', (new SystemClock())->now()->getTimezone()->getName());
        } finally { date_default_timezone_set($zone); }
    }
    public function test_deadlock_retries_whole_work_and_only_successful_callbacks(): void {
        $db = new RecordingConnection();
        $pauses = []; $diagnostics = []; $callbacks = []; $attempt = 0;
        $tx = new TransactionManager($db, function ($delay) use (&$pauses) { $pauses[] = $delay; }, function ($error) use (&$diagnostics) { $diagnostics[] = $error; });
        $result = $tx->run(function () use ($tx, &$attempt, &$callbacks) {
            ++$attempt;
            $captured = $attempt;
            $tx->after_commit(function () use (&$callbacks, $captured) { $callbacks[] = $captured; });
            if ($attempt <= 3) throw new DatabaseException('Deadlock fixture', 1213);
            return 'committed';
        });
        self::assertSame('committed', $result);
        self::assertSame(4, $attempt);
        self::assertCount(3, $pauses);
        self::assertSame([4], $callbacks);
        self::assertSame(['START TRANSACTION','ROLLBACK','START TRANSACTION','ROLLBACK','START TRANSACTION','ROLLBACK','START TRANSACTION','COMMIT'], self::without_probe($db));
        self::assertSame(4, count(array_keys(array_column($db->statements, 0), 'SET TRANSACTION READ WRITE', true)), 'Every attempt checks for a foreign transaction first.');
    }
    public function test_deadlock_exhaustion_and_non_deadlock_do_not_retry_forever(): void {
        foreach ([1213 => 4, 1020 => 4, 1205 => 1, 1062 => 1] as $code => $expected) {
            $db = new RecordingConnection(); $attempt = 0;
            $tx = new TransactionManager($db, static function () {}, static function () {});
            try {
                $tx->run(function () use ($code, &$attempt) { ++$attempt; throw new DatabaseException('fixture', $code); });
                self::fail('Failure swallowed');
            } catch (DatabaseException $error) { self::assertSame($code, $error->getCode()); }
            self::assertSame($expected, $attempt);
            self::assertSame('ROLLBACK', end($db->statements)[0]);
        }
    }
    public function test_post_commit_failures_cannot_change_success_or_trigger_retry(): void {
        $db = new RecordingConnection();
        $tx = new TransactionManager($db, static function () {}, static function () { throw new RuntimeException('diagnostic failure'); });
        $result = $tx->run(function () use ($tx, $db) {
            $tx->after_commit(function () use ($db) {
                self::assertSame('COMMIT', end($db->statements)[0]);
                throw new RuntimeException('hook failure');
            });
            return 42;
        });
        self::assertSame(42, $result);
        self::assertSame(['SET TRANSACTION READ WRITE', 'START TRANSACTION', 'COMMIT'], array_column($db->statements, 0));
    }
    public function test_nested_transaction_rolls_back_and_callbacks_are_discarded(): void {
        $db = new RecordingConnection(); $called = false;
        $tx = new TransactionManager($db, static function () {}, static function () {});
        try {
            $tx->run(function () use ($tx, &$called) {
                $tx->after_commit(function () use (&$called) { $called = true; });
                $tx->run(static fn () => null);
            });
            self::fail('Nested transaction accepted');
        } catch (LogicException) { self::assertFalse($called); }
        self::assertSame(['START TRANSACTION', 'ROLLBACK'], self::without_probe($db));
        self::assertSame(1, $tx->run(static fn () => 1));
        $this->expectException(LogicException::class);
        $tx->after_commit(static function () {});
    }
    /** Z-05: START TRANSACTION would silently commit what other code has open on the shared connection. */
    public function test_a_transaction_of_other_code_on_the_connection_is_neither_committed_nor_rolled_back(): void {
        $db = new RecordingConnection(); $db->foreign_transaction = true; $ran = false;
        $tx = new TransactionManager($db, static function () {}, static function () {});
        try {
            $tx->run(function () use (&$ran) { $ran = true; });
            self::fail('Started inside a foreign transaction');
        } catch (LogicException $error) { self::assertStringContainsString('Another transaction', $error->getMessage()); }
        self::assertFalse($ran);
        self::assertSame(['SET TRANSACTION READ WRITE'], array_column($db->statements, 0), 'No START TRANSACTION, COMMIT or ROLLBACK may reach the foreign transaction.');
        // The manager is usable again once the other code has finished.
        $db->foreign_transaction = false;
        self::assertSame('ok', $tx->run(static fn () => 'ok'));
    }
    /** Statements without the check that precedes every START TRANSACTION. */
    private static function without_probe(RecordingConnection $db): array {
        return array_values(array_filter(array_column($db->statements, 0), static fn (string $sql): bool => 'SET TRANSACTION READ WRITE' !== $sql));
    }
    public function test_queue_work_runs_after_the_post_commit_callbacks_and_only_for_the_committed_attempt(): void {
        $db = new RecordingConnection(); $order = []; $attempt = 0;
        $tx = new TransactionManager($db, static function () {}, static function () {});
        $tx->run(function () use ($tx, &$order, &$attempt) {
            ++$attempt;
            $captured = $attempt;
            // Registered first on purpose: queue work must still run last.
            $tx->after_hooks(function () use (&$order, $captured) { $order[] = 'queue ' . $captured; });
            $tx->after_commit(function () use (&$order, $captured) { $order[] = 'hook ' . $captured; });
            if (1 === $attempt) throw new DatabaseException('Deadlock fixture', 1213);
        });
        self::assertSame(['hook 2', 'queue 2'], $order);
        try {
            $tx->run(function () use ($tx, &$order) {
                $tx->after_hooks(function () use (&$order) { $order[] = 'rolled back'; });
                throw new RuntimeException('Business failure');
            });
            self::fail('Failure was swallowed');
        } catch (RuntimeException) { self::assertSame(['hook 2', 'queue 2'], $order); }
        $this->expectException(LogicException::class);
        $tx->after_hooks(static function () {});
    }
    public function test_pagination_sort_filter_scope_and_columns_are_not_bypassable(): void {
        $db = new RecordingConnection();
        $repo = new class($db, 'wp_uop_persons', ['id', 'public_id', 'organization_id'], ['status']) extends ScopedRepository {};
        $repo->page(new OrgScope(7), new PageRequest(25, 100, 'id', 'DESC'), ['status' => "' OR 1=1 --"]);
        [$sql, $args] = $db->statements[0];
        self::assertStringContainsString('WHERE organization_id = %d', $sql);
        self::assertStringContainsString('AND id < %d ORDER BY id DESC LIMIT %d', $sql);
        self::assertStringNotContainsString('OR 1=1', $sql);
        self::assertContains("' OR 1=1 --", $args);
        foreach ([[0], [101], [50,-1], [50,0,'display_name; DROP TABLE people'], [50,0,'id','random']] as $request) {
            try { new PageRequest(...$request); self::fail('Invalid query accepted'); }
            catch (InvalidArgumentException) { self::assertCount(1, $db->statements); }
        }
        try { $repo->page(new OrgScope(7), new PageRequest(), ['organization_id' => 8]); self::fail('Scope override accepted'); }
        catch (InvalidArgumentException) { self::assertCount(1, $db->statements); }
        $this->expectException(InvalidArgumentException::class);
        new OrgScope(0);
    }
    public function test_normative_schema_count_and_email_additions(): void {
        $schema = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        // The normative numbers of V1 are asserted here and nowhere repeated in the plugin code (F1-12).
        self::assertCount(28, $schema->tables());
        self::assertSame(1, $schema->version());
        foreach (['tasks','documents','payments','signatures','attendance','automations'] as $name) self::assertArrayNotHasKey($name, $schema->tables());
        foreach (['template_revision','template_hash','locale'] as $column) self::assertArrayHasKey($column, $schema->expected('email_messages')['columns']);
        self::assertSame(['organization_id','wp_user_id'], $schema->expected('persons')['indexes']['uq_org_wp_user']['columns']);
        self::assertFalse($schema->expected('persons')['indexes']['ix_primary_email']['unique']);
    }
    public function test_malformed_schema_artifacts_are_rejected(): void {
        $path = tempnam(sys_get_temp_dir(), 'uop-manifest-');
        try {
            foreach (['[]', '{"schema_version":1,"tables":{}}', '{"schema_version":"1","tables":{"a":["id INT"]}}', '{"schema_version":0,"tables":{"a":["id INT"]}}', '{"schema_version":1,"tables":{"a; DROP":["id INT"]}}', '{"schema_version":1,"tables":{"a":[]}}', '{"schema_version":1}'] as $json) {
                file_put_contents($path, $json);
                try { new SchemaManifest($path); self::fail('Malformed manifest accepted: ' . $json); }
                catch (RuntimeException $error) { self::assertSame('Invalid frozen schema manifest.', $error->getMessage()); }
            }
            file_put_contents($path, '{"schema_version":3,"tables":{"a":["id INT NOT NULL,","PRIMARY KEY (id)"]}}');
            $schema = new SchemaManifest($path);
            self::assertSame(3, $schema->version());
            self::assertCount(1, $schema->tables());
        } finally { unlink($path); }
    }
}
