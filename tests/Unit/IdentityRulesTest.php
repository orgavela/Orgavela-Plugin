<?php
namespace UOP\Tests\Unit;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UOP\Application\Policy\{Actor, CapabilityRegistry, PolicyObject, PolicyService};
use UOP\Core\{CorrelationId, SqlTime, SystemClock, ValidityWindow};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, Connection, DelegationRepository, RelationshipRepository};
use UOP\Infrastructure\Queue\{DailyMaintenance, JobQueue};
use UOP\Tests\Fixtures\RecordingQueue;

/** Counts what reaches the database; nothing in these tests may get that far unchecked. */
final class CountingConnection implements Connection {
    public array $statements = [];
    public function identity(): object { return $this; }
    public function apply_schema(string $ddl, string $lock_name): void { throw new LogicException('No DDL'); }
    public function execute(string $sql, array $args = []): int { $this->statements[] = [$sql, $args]; return 1; }
    public function rows(string $sql, array $args = []): array { $this->statements[] = [$sql, $args]; return []; }
}

final class IdentityRulesTest extends TestCase {
    /** F2-12: a validity period is a real UTC time span that is not over yet. */
    public function test_validity_periods_are_checked_before_anything_is_stored(): void {
        $now = '2030-06-01 12:00:00';
        foreach (['2030-06-01 12:00:00', '2030-12-31 23:59:59', '2032-02-29 00:00:00'] as $valid) self::assertTrue(SqlTime::is_valid($valid), $valid);
        foreach (['', '2030-06-01', '2030-06-01T12:00:00', '2030-06-01 12:00:00 ', '2030-13-01 00:00:00', '2031-02-29 00:00:00', '2030-06-01 24:00:00', '2030-6-1 1:00:00', "2030-06-01 12:00:00\n", '0000-00-00 00:00:00', 'tomorrow', '2030-06-01 12:00:00+02:00'] as $invalid) {
            self::assertFalse(SqlTime::is_valid($invalid), $invalid);
        }
        $open = ValidityWindow::open();
        self::assertSame([null, null], [$open->from, $open->to]);
        $window = ValidityWindow::between('2030-07-01 00:00:00', '2030-08-01 00:00:00', $now);
        self::assertSame(['2030-07-01 00:00:00', '2030-08-01 00:00:00'], [$window->from, $window->to]);
        // A period may have begun already; it only must not be over.
        self::assertSame('2029-01-01 00:00:00', ValidityWindow::between('2029-01-01 00:00:00', null, $now)->from);
        self::assertSame('2030-06-01 12:00:01', ValidityWindow::between(null, '2030-06-01 12:00:01', $now)->to);
        foreach ([
            'already over' => [null, '2030-06-01 12:00:00'],
            'ends before it begins' => ['2030-08-01 00:00:00', '2030-07-01 00:00:00'],
            'empty' => ['2030-07-01 00:00:00', '2030-07-01 00:00:00'],
            'malformed begin' => ['next week', '2030-08-01 00:00:00'],
            'malformed end' => [null, '2030-08-01'],
            'local time with offset' => [null, '2030-08-01 00:00:00+02:00'],
        ] as $case => [$from, $to]) {
            try { ValidityWindow::between($from, $to, $now); self::fail('Accepted: ' . $case); }
            catch (InvalidArgumentException $error) { self::assertSame('Invalid validity period.', $error->getMessage()); }
        }
    }

    /** F2-11: an audit entry carries identifiers and states under known keys, never content. */
    public function test_audit_metadata_takes_known_keys_with_identifiers_only(): void {
        $db = new CountingConnection();
        $audit = new AuditWriter($db, 'wp_uop_', new SystemClock());
        $scope = new OrgScope(1);
        $object = new PolicyObject(1, 'person', 40, 40);
        foreach ([
            'unknown key' => ['display_name' => 'x'],
            'e-mail address' => ['reason_code' => 'someone@example.org'],
            'free text' => ['reason_code' => 'Allergie: Nüsse'],
            'markup' => ['status' => '<b>active</b>'],
            'too long' => ['reason_code' => str_repeat('a', 101)],
            'nested' => ['count' => ['a' => 1]],
            'list key' => ['active'],
            'decimal' => ['count' => 1.5],
            'line break' => ['status' => "active\n"],
            'json' => ['reason_code' => '{"name":"x"}'],
        ] as $case => $metadata) {
            try { $audit->append($scope, new Actor(7), 'person.linked', $object, 'success', CorrelationId::generate(), null, $metadata); self::fail('Accepted: ' . $case); }
            catch (InvalidArgumentException $error) { self::assertSame('Unsafe audit metadata.', $error->getMessage(), $case); }
        }
        // Another organization, an action that is no key, a result that is no known state.
        foreach ([[new PolicyObject(2, 'person', 40), 'person.linked', 'success'], [$object, 'Person linked!', 'success'], [$object, 'person.linked', 'done']] as [$target, $action, $result]) {
            try { $audit->append($scope, new Actor(7), $action, $target, $result, CorrelationId::generate()); self::fail('Accepted an invalid audit boundary.'); }
            catch (InvalidArgumentException $error) { self::assertSame('Invalid audit boundary.', $error->getMessage()); }
        }
        self::assertSame([], $db->statements, 'Nothing reaches the database before the checks pass.');
        // Every key the services write is known, and no key invites content.
        foreach (['target_user_id', 'assignment_id', 'role_key', 'scope_type', 'scope_id', 'ceiling', 'previous_ceiling', 'permission_set', 'relationship_type', 'valid_from', 'valid_to', 'reason_code', 'count'] as $key) self::assertContains($key, AuditWriter::METADATA_KEYS);
        foreach (AuditWriter::METADATA_KEYS as $key) self::assertDoesNotMatchRegularExpression('/name|mail|text|note|value|payload|data/', $key);
    }

    /** F2-18: the lists of roles, permission sets and relationship types exist once and agree with each other. */
    public function test_role_permission_and_relationship_lists_are_defined_once(): void {
        // A participant has an account without any assigned responsibility, so that role cannot be assigned.
        self::assertSame(array_values(array_diff(array_keys(CapabilityRegistry::roles()), ['participant'])), AssignmentRepository::ROLES);
        self::assertSame([], CapabilityRegistry::roles()['participant']);
        foreach (PolicyService::SENSITIVE_ROLES as $role) self::assertContains($role, AssignmentRepository::ROLES);
        $used = [];
        foreach (PolicyService::actions() as $action => $rule) {
            self::assertSame(['capability', 'write', 'subject', 'delegation'], array_keys($rule), $action);
            self::assertMatchesRegularExpression('/^[a-z]+\.[a-z]+$/', $action);
            if (!$rule['subject']) self::assertSame([], $rule['delegation'], $action . ' is not about a person, so no delegation can allow it.');
            foreach ($rule['delegation'] as $permission) { self::assertContains($permission, DelegationRepository::PERMISSIONS, $action); $used[$permission] = true; }
        }
        self::assertEqualsCanonicalizing(DelegationRepository::PERMISSIONS, array_keys($used), 'Every permission set allows at least one action.');
        self::assertSame(['guardian_of', 'representative_of'], RelationshipRepository::TYPES);
        // The role bundles follow the matrix of the specification plus the two rights of ADR 315.
        $roles = CapabilityRegistry::roles();
        self::assertCount(18, CapabilityRegistry::all());
        self::assertSame(array_values(array_diff(CapabilityRegistry::all(), ['uop_manage_settings'])), $roles['org_manager']);
        foreach (['event_manager', 'staff', 'viewer'] as $role) {
            foreach (['uop_manage_settings', 'uop_manage_organization', 'uop_manage_delegations', 'uop_record_consents', 'uop_manage_privacy'] as $reserved) self::assertNotContains($reserved, $roles[$role], $role);
        }
        self::assertSame(['uop_view_people', 'uop_view_registrations'], $roles['viewer']);
        self::assertContains('uop_edit_registrations', $roles['staff']);
        self::assertGreaterThanOrEqual(2, CapabilityRegistry::VERSION);
        self::assertSame([0, 1, 2, 3, 4, -1], array_map(PolicyService::level(...), ['public', 'internal', 'personal', 'sensitive', 'medical', 'unknown']));
    }

    /** F2-15, Z-01: the daily safety net plans itself once, and one failing task does not stop the others. */
    public function test_daily_maintenance_runs_every_task_and_plans_itself_once(): void {
        $queue = new RecordingQueue();
        $clock = new SystemClock();
        $maintenance = new DailyMaintenance($queue, $clock);
        $ran = [];
        $maintenance->add('first', function () use (&$ran): void { $ran[] = 'first'; });
        $maintenance->add('broken', function (): void { throw new RuntimeException('Task failed.'); });
        $maintenance->add('last', function () use (&$ran): void { $ran[] = 'last'; });
        self::assertSame(['broken'], $maintenance->run());
        self::assertSame(['first', 'last'], $ran);
        $before = $clock->now()->getTimestamp();
        $maintenance->ensure_scheduled();
        $first = $queue->recurring[DailyMaintenance::HOOK];
        self::assertGreaterThanOrEqual($before + 300, $first);
        $queue->recurring[DailyMaintenance::HOOK] = 42;
        $maintenance->ensure_scheduled();
        self::assertSame(42, $queue->recurring[DailyMaintenance::HOOK], 'An existing plan is left alone.');
        // Without a working queue nothing is planned and nothing fails.
        $missing = new RecordingQueue(false);
        (new DailyMaintenance($missing, $clock))->ensure_scheduled();
        self::assertSame([], $missing->recurring);
        $failing = new class implements JobQueue {
            public int $asked = 0;
            public function available(): bool { return true; }
            public function enqueue(string $hook, array $args): bool { throw new RuntimeException('Queue storage failed.'); }
            public function next_run(string $hook): ?int { ++$this->asked; throw new RuntimeException('Queue storage failed.'); }
            public function schedule_recurring(int $first, int $interval, string $hook): bool { throw new RuntimeException('Queue storage failed.'); }
            public function unschedule(string $hook): void {}
            public function describe(): array { return ['loaded' => true, 'initialized' => true, 'version' => '4.2.0', 'bundled' => true]; }
        };
        (new DailyMaintenance($failing, $clock))->ensure_scheduled();
        self::assertSame(1, $failing->asked, 'The failure of the queue stays inside.');
        self::assertSame(86400, DailyMaintenance::INTERVAL);
    }
}
