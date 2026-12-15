<?php
namespace UOP\Tests\Unit;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use UOP\Application\Identity\AccountDeletionListener;
use UOP\Core\{DataRemoval, SystemClock, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AccountRoles, Connection, EventDirectory, InitialMigration, MigrationRunner, MigrationState, SchemaInspector};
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
        DataRemoval::class => 'full removal of everything the plugin stored on the site',
        EventDirectory::class => 'WordPress asks about a post by its number; the organization of the event is looked up first',
        AccountRoles::class => 'the roles of WordPress belong to the account, not to one organization: the assignments of every organization count',
    ];

    /**
     * O04: every place that plans a background run, with what happens when the run never comes.
     * The host of the first site has no cron jobs; nothing may be right only because a run came in time.
     */
    private const BACKGROUND_RUNS = [
        'Core/IdentityModule.php: ->enqueue' => 'Delivery of an event right after saving. Without it the event stays stored and the recurring check queues it.',
        'Infrastructure/Queue/OutboxDispatcher.php: ->enqueue' => 'Delivery of one stored event. Without it the event waits; it is not lost, and Site Health reports the wait.',
        'Infrastructure/Queue/OutboxDispatcher.php: ->schedule_recurring' => 'Recurring check for undelivered events. Without it events wait; it is planned again with the next start in the administration.',
        'Infrastructure/Queue/DailyMaintenance.php: ->schedule_recurring' => 'Daily repairs. Without them every request still decides correctly: a deleted account is refused by the permission check itself.',
        'Infrastructure/Queue/ActionSchedulerQueue.php: as_enqueue_async_action' => 'The adapter behind the two entries for single jobs above.',
        'Infrastructure/Queue/ActionSchedulerQueue.php: as_schedule_recurring_action' => 'The adapter behind the two recurring entries above.',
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
        foreach (['People','Registration','Capacity','Consent','Privacy','Payments','Documents','Tasks','Signatures'] as $domain) self::assertDirectoryDoesNotExist($root . '/Domain/' . $domain);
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
    /**
     * O04, checked from two sides. What decides and what stores does not know the queue at all, so no answer can
     * depend on a run. And whoever plans a run has to say here what happens without it; the integration test
     * test_everything_is_right_when_no_background_run_ever_happens shows it on a site where no run ever starts.
     */
    public function test_nothing_is_right_only_because_a_background_run_came_in_time(): void {
        $root = dirname(__DIR__, 2) . '/src/';
        $planned = [];
        foreach (self::classes() as $path) {
            $file = substr($path, strlen($root));
            $code = (string) file_get_contents($path);
            if (str_starts_with($file, 'Application/') || str_starts_with($file, 'Domain/')) {
                self::assertDoesNotMatchRegularExpression('/JobQueue|ActionScheduler|OutboxDispatcher|DailyMaintenance|\bas_[a-z_]+\s*\(|wp_(?:next_scheduled|schedule_|unschedule_|cron)/', $code, $file . ' decides or stores and must not know the background queue.');
            }
            if (preg_match_all('/->schedule_recurring|->enqueue|\bas_(?:enqueue_async_action|schedule_[a-z_]+)|\bwp_schedule_(?:single_)?event/', $code, $matches)) {
                foreach (array_unique($matches[0]) as $call) $planned[] = $file . ': ' . $call;
            }
        }
        $known = array_keys(self::BACKGROUND_RUNS);
        sort($planned);
        sort($known);
        self::assertSame($known, $planned, 'A place plans a background run that is not listed with what happens when the run never comes.');
        foreach (self::BACKGROUND_RUNS as $place => $without) self::assertGreaterThan(40, strlen($without), $place);
    }
    /**
     * F1-19: the full removal deletes the settings by name. A setting the plugin stores without being in that
     * list would stay behind on a site that asked for everything to be removed.
     */
    public function test_every_stored_setting_is_known_to_the_full_removal(): void {
        $found = [];
        foreach (self::classes() as $path) {
            $code = (string) file_get_contents($path);
            preg_match_all('/(?:\b(?:get|update|add|delete)_option|->(?:read|write))\(\s*\'(uop_[a-z_]+)\'/', $code, $single);
            preg_match_all('/->read_many\(\s*array\(([^)]*)\)/', $code, $lists);
            foreach ($lists[1] as $list) { preg_match_all('/\'(uop_[a-z_]+)\'/', $list, $names); $single[1] = array_merge($single[1], $names[1]); }
            preg_match_all('/const\s+OPTION\s*=\s*\'(uop_[a-z_]+)\'/', $code, $constants);
            $found = array_merge($found, $single[1], $constants[1]);
        }
        $found = array_values(array_unique($found));
        self::assertGreaterThanOrEqual(8, count($found), 'The search for stored settings no longer finds them.');
        $unknown = [];
        foreach ($found as $name) {
            $numbered = array_filter(DataRemoval::OPTION_PREFIXES, static fn(string $beginning): bool => $name === $beginning);
            if (!$numbered && !in_array($name, DataRemoval::OPTIONS, true)) $unknown[] = $name;
        }
        self::assertSame([], $unknown, 'Settings the full removal would leave behind.');
        $stale = array_diff(array_merge(DataRemoval::OPTIONS, DataRemoval::OPTION_PREFIXES), $found);
        self::assertSame([], array_values($stale), 'The full removal lists settings the plugin no longer stores.');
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
