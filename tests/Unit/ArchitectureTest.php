<?php
namespace UOP\Tests\Unit;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use UOP\Application\Identity\AccountDeletionListener;
use UOP\Core\{SystemClock, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Connection, InitialMigration, MigrationRunner, MigrationState, SchemaInspector};
use UOP\Infrastructure\Queue\OutboxDispatcher;

final class ArchitectureTest extends TestCase {
    /**
     * Classes that hold a database connection without being scoped to one organization,
     * each with the reason. Everything else that holds a connection must take an OrgScope
     * as the first argument of every public method (F1-20).
     */
    private const UNSCOPED = [
        MigrationState::class => 'site-wide migration checkpoints',
        MigrationRunner::class => 'site-wide schema migration',
        SchemaInspector::class => 'site-wide schema verification',
        InitialMigration::class => 'site-wide initial schema and seed',
        TransactionManager::class => 'transaction boundary without own queries on domain tables',
        OutboxDispatcher::class => 'background delivery across all active organizations',
        AccountDeletionListener::class => 'a deleted account is cleaned up in every organization',
    ];

    /** @return array<string, string> Class name => file, for every class file under src/. */
    private static function classes(): array {
        $root = dirname(__DIR__, 2) . '/src';
        $classes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') continue;
            $classes['UOP\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4))] = $file->getPathname();
        }
        ksort($classes);
        return $classes;
    }
    private static function holds_connection(string $class): bool {
        $constructor = (new ReflectionClass($class))->getConstructor();
        foreach ($constructor ? $constructor->getParameters() : [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && is_a($type->getName(), Connection::class, true)) return true;
        }
        return false;
    }
    private function unsafe_methods(string $class): array {
        $unsafe = [];
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor()) continue;
            $parameters = $method->getParameters();
            $type = isset($parameters[0]) ? $parameters[0]->getType() : null;
            if (!$type instanceof ReflectionNamedType || $type->getName() !== OrgScope::class || $type->allowsNull() || $parameters[0]->isOptional()) $unsafe[] = $method->getName();
        }
        return $unsafe;
    }
    public function test_every_class_with_database_access_requires_non_optional_org_scope(): void {
        $checked = 0;
        foreach (array_keys(self::classes()) as $class) {
            self::assertTrue(class_exists($class) || interface_exists($class), 'File does not declare ' . $class);
            if (interface_exists($class) || is_a($class, Connection::class, true) || !self::holds_connection($class)) {
                self::assertArrayNotHasKey($class, self::UNSCOPED, 'Stale exception: ' . $class . ' holds no database connection.');
                continue;
            }
            ++$checked;
            if (isset(self::UNSCOPED[$class])) continue;
            self::assertSame([], $this->unsafe_methods($class), $class . ' has database access without a mandatory OrgScope.');
        }
        self::assertGreaterThan(count(self::UNSCOPED), $checked, 'The rule must cover the repositories.');
    }
    public function test_architecture_guard_detects_an_unsafe_signature(): void {
        $unsafe = new class { public function find(int $id): void {} public function all(): void {} };
        self::assertSame(['find', 'all'], $this->unsafe_methods($unsafe::class));
        $holder = new class(null) { public function __construct(?Connection $db) {} };
        self::assertTrue(self::holds_connection($holder::class));
    }
    public function test_no_wildcard_reads_or_out_of_scope_namespaces(): void {
        $root = dirname(__DIR__, 2) . '/src';
        self::assertNotEmpty(self::classes());
        foreach (self::classes() as $path) self::assertDoesNotMatchRegularExpression('/SELECT\s+(?:\w+\.)?\*/i', file_get_contents($path));
        foreach (['People','Events','Forms','Registration','Capacity','Consent','Privacy','Payments','Documents','Tasks','Signatures'] as $domain) self::assertDirectoryDoesNotExist($root . '/Domain/' . $domain);
    }
    /** F1-06: validity and expiry stay testable only if nothing reads the system or database time directly. */
    public function test_time_is_read_through_the_clock_only(): void {
        // PHP and SQL functions that read the current time. Method calls such as \$clock->now() and declarations do not count.
        $pattern = '/(?<![>:\\w\\\\$])(?<!function )(?:time|microtime|hrtime|date|gmdate|current_time|current_datetime|date_create(?:_immutable)?|strtotime|utc_timestamp|utc_date|utc_time|now|sysdate|curdate|curtime|unix_timestamp)\\s*\\(|\\bnew\\s+\\\\?DateTime(?:Immutable)?\\s*\\(\\s*(?:\\)|[\'"]now)|\\bCURRENT_(?:TIMESTAMP|DATE|TIME)\\b/i';
        foreach (self::classes() as $class => $path) {
            if ($class === SystemClock::class) continue;
            // Comments may mention time functions; only code counts.
            $code = '';
            foreach (token_get_all(file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
                $code .= is_array($token) ? $token[1] : $token;
            }
            self::assertDoesNotMatchRegularExpression($pattern, $code, $class . ' reads time without the Clock.');
        }
        foreach (['$now = time();', "gmdate( 'Y' )", 'new DateTimeImmutable()', "new \\DateTime( 'now' )", 'valid_to > UTC_TIMESTAMP()', 'created_at = NOW()', 'occurred_at < now()', 'DEFAULT CURRENT_TIMESTAMP'] as $forbidden) self::assertMatchesRegularExpression($pattern, $forbidden);
        foreach (['$clock->now()->getTimestamp()', "DateTimeImmutable::createFromFormat( '!Y-m-d', \$stamp )", "new DateTimeImmutable( '@' . \$retry )", 'private Clock $clock', '$this->update( $row )', 'SqlTime::now( $this->clock )', 'public function now(): DateTimeImmutable {', '$this->validate( $input )'] as $allowed) self::assertDoesNotMatchRegularExpression($pattern, $allowed);
    }
    /** F1-14: a class file requested directly does nothing and prints nothing. */
    public function test_class_files_are_inert_when_requested_directly(): void {
        foreach (self::classes() as $class => $path) {
            $source = file_get_contents($path);
            $guard = strpos($source, "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}");
            self::assertNotFalse($guard, $class . ' has no direct-access guard.');
            self::assertSame(1, preg_match('/^(?:final |abstract |readonly )*(?:class|interface) /m', $source, $match, PREG_OFFSET_CAPTURE));
            self::assertLessThan($match[0][1], $guard, $class . ' declares its class before the guard.');
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d error_reporting=-1 ' . escapeshellarg($path) . ' 2>&1', $output, $status);
            self::assertSame([0, []], [$status, $output], $class . ' is not inert when requested directly.');
        }
    }
    /**
     * Integration tests start the plugin many times in one process. Only the common base removes the hooks
     * of earlier starts; a test class beside it would hand its receivers to every test after it.
     */
    public function test_every_integration_test_starts_without_hooks_of_earlier_plugin_starts(): void {
        $files = glob(dirname(__DIR__) . '/Integration/*Test.php');
        self::assertNotEmpty($files);
        foreach ($files as $path) {
            self::assertSame(1, preg_match('/^(?:final )?class \w+ extends IntegrationTestCase \{$/m', file_get_contents($path)), basename($path) . ' does not extend IntegrationTestCase.');
        }
    }
}
