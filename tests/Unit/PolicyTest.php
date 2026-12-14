<?php
namespace UOP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use UOP\Application\Policy\{Actor, CapabilityRegistry, FieldDefinition, PolicyService, ProjectionService, PolicyObject};
use UOP\Core\{PublicId, SystemClock};
use UOP\Infrastructure\Database\{AssignmentRepository, Connection, DelegationRepository, PersonRepository, PolicyFactsRepository};

/** In-memory stand-in for the tables the permission check reads; answers by table name. */
final class PolicyFixtureConnection implements Connection {
    /** @var array<int, string> organization id => status */
    public array $organizations = [1 => 'active'];
    public array $people = [];
    public array $assignments = [];
    public array $delegations = [];
    /** @var array<int, int> event post id => organization id */
    public array $events = [];
    /** @var array<int, array{organization_id: int, person_id: int, event_post_id: int, archived_at: ?string}> */
    public array $registrations = [];
    public int $queries = 0;
    public function identity(): object { return $this; }
    public function apply_schema(string $ddl, string $lock_name): void { throw new \LogicException('No DDL'); }
    public function execute(string $sql, array $args = []): int { return 1; }
    public function rows(string $sql, array $args = []): array {
        ++$this->queries;
        $table = (string) $args[0];
        if ('wp_uop_organizations' === $table) {
            return isset($this->organizations[$args[1]]) ? [['status' => $this->organizations[$args[1]]]] : [];
        }
        if ('wp_uop_event_settings' === $table) {
            return ($this->events[$args[2]] ?? 0) === $args[1] ? [['event_post_id' => $args[2]]] : [];
        }
        if ('wp_uop_registrations' === $table && str_contains($sql, 'person_id = %d AND event_post_id = %d')) {
            return array_values(array_filter($this->registrations, static fn($r) => $r['organization_id'] === $args[1] && $r['person_id'] === $args[2] && $r['event_post_id'] === $args[3]));
        }
        if ('wp_uop_registrations' === $table) {
            $row = $this->registrations[$args[2]] ?? null;
            return $row && $row['organization_id'] === $args[1] ? [$row] : [];
        }
        if ('wp_uop_persons' === $table) {
            $column = str_contains($sql, 'wp_user_id = %d LIMIT 1') ? 'wp_user_id' : 'id';
            return array_values(array_filter($this->people, static fn($p) => $p['organization_id'] === $args[1] && ($p[$column] ?? null) === $args[2]));
        }
        if ('wp_uop_actor_assignments' === $table) {
            return array_values(array_filter($this->assignments, static fn($a) => $a['organization_id'] === $args[1] && $a['user_id'] === $args[2] && $a['status'] === 'active'));
        }
        if ('wp_uop_delegations' === $table && str_contains($sql, 'SELECT subject_person_id')) {
            $row = $this->delegations[$args[2]] ?? null;
            return $row && $row['organization_id'] === $args[1] ? [['subject_person_id' => $row['subject_person_id']]] : [];
        }
        if ('wp_uop_delegations' === $table) {
            $permissions = array_slice($args, 4, -4);
            $event = $args[count($args) - 1];
            return array_values(array_filter($this->delegations, static fn($d) => $d['organization_id'] === $args[1] && $d['actor_user_id'] === $args[2] && $d['subject_person_id'] === $args[3] && in_array($d['permission_set'], $permissions, true) && ($d['scope_type'] === 'organization' || ($event > 0 && $d['scope_id'] === $event)) && $d['status'] === 'active'));
        }
        throw new \LogicException('Unexpected query in policy fixture: ' . $sql);
    }
    public function person(int $id, ?int $user = null, string $status = 'active', int $organization = 1): void {
        $this->people[] = ['organization_id' => $organization, 'id' => $id, 'wp_user_id' => $user, 'status' => $status];
    }
    public function assign(int $user, string $role, string $ceiling, int $event = 0, int $organization = 1): void {
        $this->assignments[] = ['organization_id' => $organization, 'user_id' => $user, 'role_key' => $role, 'scope_type' => $event ? 'event' : 'organization', 'scope_id' => $event, 'sensitivity_ceiling' => $ceiling, 'status' => 'active'];
    }
    public function delegate(int $user, int $subject, string $permission, int $event = 0): void {
        $this->delegations[count($this->delegations) + 1] = ['organization_id' => 1, 'actor_user_id' => $user, 'subject_person_id' => $subject, 'permission_set' => $permission, 'scope_type' => $event ? 'event' : 'organization', 'scope_id' => $event, 'status' => 'active'];
    }
    public function register(int $id, int $person, int $event, ?string $archived_at = null): void {
        $this->events[$event] = 1;
        $this->registrations[$id] = ['organization_id' => 1, 'person_id' => $person, 'event_post_id' => $event, 'archived_at' => $archived_at];
    }
}

final class PolicyTest extends TestCase {
    private const SITE_ADMIN = 1;
    /** Accounts that no longer exist. */
    private array $deleted = [];

    /** @param array<int, list<string>|string> $capabilities Account => capabilities, or a role key for that role's bundle. */
    private function policy(PolicyFixtureConnection $db, array $capabilities): PolicyService {
        $roles = CapabilityRegistry::roles();
        $resolved = [];
        foreach ($capabilities as $account => $set) $resolved[$account] = is_string($set) ? $roles[$set] : $set;
        $resolved[self::SITE_ADMIN] = CapabilityRegistry::all();
        return new PolicyService(
            new PersonRepository($db,'wp_uop_'),
            new DelegationRepository($db,'wp_uop_',new SystemClock()),
            new AssignmentRepository($db,'wp_uop_',new SystemClock()),
            new PolicyFactsRepository($db,'wp_uop_'),
            static fn(int $actor, string $cap): bool => in_array($cap, $resolved[$actor] ?? [], true),
            fn(int $actor): bool => !in_array($actor, $this->deleted, true)
        );
    }
    private static function field(string $sensitivity, bool $subject_view = true, bool $subject_edit = true, bool $delegate_view = true, bool $delegate_edit = true): FieldDefinition {
        return new FieldDefinition('f', $sensitivity, $subject_view, $subject_edit, $delegate_view, $delegate_edit);
    }

    public function test_relationship_is_not_permission_and_cross_org_isolation(): void {
        $db = new PolicyFixtureConnection(); $db->organizations[2] = 'active'; $db->person(40);
        $policy = $this->policy($db, []);
        $child = new PolicyObject(1, 'person', 40);
        self::assertSame('DENY_DELEGATION', $policy->can(new Actor(7), 'person.view', $child)->reason);
        $db->delegate(7, 40, 'registration_manage');
        self::assertSame('ALLOW_DELEGATION', $policy->can(new Actor(7),'person.view',$child)->reason);
        self::assertFalse($policy->can(new Actor(7),'person.edit',$child)->allowed, 'Registration grant must not provide edit authority');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can(new Actor(7),'person.view',new PolicyObject(2,'person',40))->reason, 'The person does not exist in the other organization.');
        self::assertSame('DENY_ORGANIZATION', $policy->can(new Actor(7),'person.view',new PolicyObject(3,'person',40))->reason);
        $db->delegations[1]['status'] = 'revoked';
        self::assertFalse($policy->can(new Actor(7),'person.view',$child)->allowed);
    }

    public function test_staff_event_scope_and_sensitivity_reprojection(): void {
        $db = new PolicyFixtureConnection(); $db->person(40);
        $db->register(100, 40, 10); $db->register(101, 40, 11);
        $db->assign(8, 'event_manager', 'personal', 10);
        $policy = $this->policy($db,[8=>['uop_view_people', 'uop_view_registrations', 'uop_view_sensitive_data']]);
        $same = new PolicyObject(1, 'registration', 100, 40, 10);
        $other = new PolicyObject(1, 'registration', 101, 40, 11);
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $policy->can(new Actor(8), 'registration.view', $same)->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can(new Actor(8), 'registration.view', $other)->reason);
        $fields = [
            'name' => new FieldDefinition('name','personal',true,true,true,true),
            'allergy' => new FieldDefinition('allergy','medical',true,true,true,true),
        ];
        $public_id = PublicId::generate();
        $projector = new ProjectionService($policy);
        $values = ['name'=>'Child', 'allergy'=>'secret','raw_unlisted'=>'must never escape'];
        self::assertSame(['public_id'=>$public_id->to_string(), 'fields'=>['name'=>'Child']], $projector->project(new Actor(8), 'registration.view', $same, $public_id, $fields, $values));
        self::assertNull($projector->project(new Actor(8),'registration.view',$other,$public_id,$fields,$values));
    }

    public function test_self_field_flags_unknown_actions_and_unknown_sensitivity_deny(): void {
        $db = new PolicyFixtureConnection(); $db->person(13, 6);
        $policy = $this->policy($db,[]);
        $actor = new Actor(6);
        $person = new PolicyObject(1,'person',13);
        self::assertSame('ALLOW_SELF', $policy->can($actor,'person.view',$person)->reason);
        self::assertFalse($policy->can($actor,'person.edit',$person,new FieldDefinition('private','medical',true,false,true,false))->allowed);
        self::assertTrue($policy->can($actor,'person.view',$person,new FieldDefinition('private','medical',true,false,true,false))->allowed);
        self::assertFalse($policy->can($actor,'person.view',$person,new FieldDefinition('unknown','not-classified',true,true,true,true))->allowed);
        self::assertSame('DENY_CAPABILITY', $policy->can($actor,'undefined.action',$person)->reason);
        self::assertSame('DENY_UNAUTHENTICATED',$policy->can(new Actor(0),'person.view',$person)->reason);
    }

    /** F2-03, F6-01: looking at registrations is not enough to create or cancel them or to record a consent for someone. */
    public function test_reading_rights_do_not_allow_writing(): void {
        $db = new PolicyFixtureConnection(); $db->person(40); $db->register(100, 40, 10);
        $accounts = ['viewer' => 21, 'staff' => 22, 'event_manager' => 23, 'org_manager' => 24];
        foreach ($accounts as $role => $account) $db->assign($account, $role, 'personal');
        $policy = $this->policy($db, array_flip($accounts));
        $expected = [
            'registration.view'   => ['viewer' => true,  'staff' => true,  'event_manager' => true,  'org_manager' => true],
            'registration.create' => ['viewer' => false, 'staff' => true,  'event_manager' => true,  'org_manager' => true],
            'registration.cancel' => ['viewer' => false, 'staff' => true,  'event_manager' => true,  'org_manager' => true],
            'registration.review' => ['viewer' => false, 'staff' => false, 'event_manager' => true,  'org_manager' => true],
            'consent.decide'      => ['viewer' => false, 'staff' => false, 'event_manager' => false, 'org_manager' => true],
            'consent.withdraw'    => ['viewer' => false, 'staff' => false, 'event_manager' => false, 'org_manager' => true],
            'person.edit'         => ['viewer' => false, 'staff' => true,  'event_manager' => true,  'org_manager' => true],
            'delegation.manage'   => ['viewer' => false, 'staff' => false, 'event_manager' => false, 'org_manager' => true],
        ];
        $registration = new PolicyObject(1, 'registration', 100);
        foreach ($expected as $action => $by_role) {
            foreach ($by_role as $role => $allowed) {
                $decision = $policy->can(new Actor($accounts[$role]), $action, $registration);
                self::assertSame($allowed, $decision->allowed, $role . ' / ' . $action . ' / ' . $decision->reason);
                if (!$allowed) self::assertContains($decision->reason, ['DENY_CAPABILITY', 'DENY_DELEGATION'], $role . ' / ' . $action);
            }
        }
        // Every action of the service has a known capability, and the two new ones exist as capabilities.
        foreach (PolicyService::actions() as $action => $rule) self::assertContains($rule['capability'], CapabilityRegistry::all(), $action);
        self::assertNotContains('uop_edit_registrations', CapabilityRegistry::roles()['viewer']);
        self::assertNotContains('uop_record_consents', CapabilityRegistry::roles()['staff']);
    }

    /** F2-07: whoever may manage a person's registrations may also look at them. */
    public function test_delegations_allow_exactly_what_their_permission_set_says(): void {
        $db = new PolicyFixtureConnection(); $db->person(40); $db->register(100, 40, 10);
        $db->delegate(31, 40, 'registration_manage'); $db->delegate(32, 40, 'profile_view'); $db->delegate(33, 40, 'profile_edit');
        $policy = $this->policy($db, []);
        $expected = [
            'person.view'         => [31 => true,  32 => true,  33 => true],
            'person.edit'         => [31 => false, 32 => false, 33 => true],
            'registration.view'   => [31 => true,  32 => true,  33 => true],
            'registration.create' => [31 => true,  32 => false, 33 => false],
            'registration.cancel' => [31 => true,  32 => false, 33 => false],
            'consent.decide'      => [31 => true,  32 => false, 33 => false],
            'consent.withdraw'    => [31 => true,  32 => false, 33 => false],
            'registration.review' => [31 => false, 32 => false, 33 => false],
            'delegation.manage'   => [31 => false, 32 => false, 33 => false],
        ];
        foreach ($expected as $action => $by_account) {
            foreach ($by_account as $account => $allowed) {
                $decision = $policy->can(new Actor($account), $action, new PolicyObject(1, 'registration', 100));
                self::assertSame($allowed, $decision->allowed, $account . ' / ' . $action . ' / ' . $decision->reason);
                self::assertSame($allowed ? 'ALLOW_DELEGATION' : (PolicyService::actions()[$action]['subject'] ? 'DENY_DELEGATION' : 'DENY_CAPABILITY'), $decision->reason, $account . ' / ' . $action);
            }
        }
        // A delegation limited to one event does not reach another event.
        $db->delegate(34, 40, 'registration_manage', 10); $db->register(101, 40, 11);
        self::assertTrue($policy->can(new Actor(34), 'registration.cancel', new PolicyObject(1, 'registration', 100))->allowed);
        self::assertFalse($policy->can(new Actor(34), 'registration.cancel', new PolicyObject(1, 'registration', 101))->allowed);
    }

    /** F2-08: every action that changes data asks for the right to edit a field, not the right to see it. */
    public function test_changing_actions_need_the_edit_right_of_a_field(): void {
        $db = new PolicyFixtureConnection(); $db->person(40, 6); $db->delegate(31, 40, 'registration_manage');
        $policy = $this->policy($db, []);
        $read_only = self::field('personal', true, false, true, false);
        $person = new PolicyObject(1, 'person', 40);
        foreach (PolicyService::actions() as $action => $rule) {
            if (!$rule['subject']) continue;
            foreach ([6 => 'self', 31 => 'delegate'] as $account => $who) {
                if (!$policy->can(new Actor($account), $action, $person)->allowed) continue;
                self::assertSame(!$rule['write'], $policy->can(new Actor($account), $action, $person, $read_only)->allowed, $who . ' / ' . $action);
            }
        }
        self::assertSame(['person.view', 'registration.view', 'export.create', 'audit.view'], array_keys(array_filter(PolicyService::actions(), static fn(array $rule): bool => !$rule['write'])));
    }

    /** F2-04, F2-09: each way of access keeps its own limits; together they add up, none widens another. */
    public function test_ways_of_access_add_up_without_widening_each_other(): void {
        $db = new PolicyFixtureConnection(); $db->person(40);
        $db->assign(22, 'staff', 'internal'); $db->delegate(22, 40, 'profile_view');
        $policy = $this->policy($db, [22 => 'staff']);
        $actor = new Actor(22); $child = new PolicyObject(1, 'person', 40);
        // As a delegate: what delegates may see, even medical. As staff: internal fields delegates never see.
        self::assertSame('ALLOW_DELEGATION', $policy->can($actor, 'person.view', $child, self::field('medical'))->reason);
        self::assertSame('ALLOW_ORG_ASSIGNMENT', $policy->can($actor, 'person.view', $child, self::field('internal', false, false, false, false))->reason);
        // Neither way allows this field: above the ceiling of the assignment and closed to delegates.
        self::assertSame('DENY_FIELD', $policy->can($actor, 'person.view', $child, self::field('personal', true, true, false, false))->reason);
        // Editing: the delegation only allows viewing, the assignment allows editing up to its ceiling.
        self::assertTrue($policy->can($actor, 'person.edit', $child, self::field('internal', false, false, false, false))->allowed);
        self::assertFalse($policy->can($actor, 'person.edit', $child, self::field('medical'))->allowed);
        // For a person the actor does not represent, only the assignment counts.
        $db->person(41);
        self::assertFalse($policy->can($actor, 'person.view', new PolicyObject(1, 'person', 41), self::field('medical'))->allowed);
    }

    /** F2-10: administering the site is no master key. It still needs the capability of the action and an existing object. */
    public function test_site_administration_is_bound_to_the_action_and_to_existing_objects(): void {
        $db = new PolicyFixtureConnection(); $db->organizations[2] = 'active'; $db->person(40); $db->person(50, null, 'active', 2);
        $policy = $this->policy($db, [9 => ['uop_manage_settings']]);
        $admin = new Actor(self::SITE_ADMIN);
        self::assertSame('ALLOW_ORG_ASSIGNMENT', $policy->can($admin, 'person.view', new PolicyObject(1, 'person', 40), self::field('medical', false, false, false, false))->reason);
        self::assertTrue($policy->can($admin, 'person.edit', new PolicyObject(2, 'person', 50))->allowed, 'Every organization of the site.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($admin, 'person.view', new PolicyObject(1, 'person', 50))->reason);
        self::assertSame('DENY_ORGANIZATION', $policy->can($admin, 'person.view', new PolicyObject(7, 'person', 40))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($admin, 'organization.manage', new PolicyObject(1, 'organization', 2))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($admin, 'event.manage', new PolicyObject(1, 'event', 999))->reason);
        self::assertTrue($policy->is_site_administrator($admin));
        // The settings capability alone opens nothing else.
        self::assertSame('DENY_CAPABILITY', $policy->can(new Actor(9), 'organization.manage', new PolicyObject(1, 'organization', 1))->reason);
        self::assertSame('DENY_DELEGATION', $policy->can(new Actor(9), 'person.view', new PolicyObject(1, 'person', 40))->reason);
    }

    /** F2-06, Z-02: what is archived is read from the database, and archived means read-only. */
    public function test_archived_organizations_and_objects_are_read_only_whatever_the_caller_claims(): void {
        $db = new PolicyFixtureConnection(); $db->organizations[2] = 'archived';
        $db->person(40); $db->person(41, null, 'archived'); $db->person(50, null, 'active', 2);
        $db->register(100, 40, 10, '2030-01-01 00:00:00'); $db->delegate(31, 41, 'profile_edit');
        $db->assign(24, 'org_manager', 'medical'); $db->assign(24, 'org_manager', 'medical', 0, 2);
        $policy = $this->policy($db, [24 => 'org_manager']);
        $manager = new Actor(24);
        $allowed_when_archived = ['person.view', 'registration.view', 'audit.view', 'export.create', 'privacy.manage', 'organization.manage', 'delegation.revoke'];
        foreach (array_keys(PolicyService::actions()) as $action) {
            $in_archived_org = $policy->can($manager, $action, new PolicyObject(2, 'person', 50));
            self::assertSame(in_array($action, $allowed_when_archived, true), $in_archived_org->allowed, 'archived organization / ' . $action . ' / ' . $in_archived_org->reason);
            $on_archived_person = $policy->can($manager, $action, new PolicyObject(1, 'person', 41));
            self::assertSame(in_array($action, $allowed_when_archived, true), $on_archived_person->allowed, 'archived person / ' . $action);
            if (!$on_archived_person->allowed) self::assertSame('DENY_ARCHIVED', $on_archived_person->reason, $action);
        }
        // The caller did not mark these objects as archived; the stored state decides.
        self::assertSame('DENY_ARCHIVED', $policy->can(new Actor(31), 'person.edit', new PolicyObject(1, 'person', 41))->reason);
        self::assertTrue($policy->can(new Actor(31), 'person.view', new PolicyObject(1, 'person', 41))->allowed);
        self::assertSame('DENY_ARCHIVED', $policy->can($manager, 'registration.cancel', new PolicyObject(1, 'registration', 100))->reason);
        // A caller may add the restriction for objects the check cannot look up itself.
        self::assertSame('DENY_ARCHIVED', $policy->can($manager, 'person.edit', new PolicyObject(1, 'person', 40, null, null, true))->reason);
        self::assertTrue($policy->can($manager, 'person.edit', new PolicyObject(1, 'person', 40))->allowed);
    }

    /** Z-02: who is responsible for one event reaches its participants only, and the event is not taken from the caller. */
    public function test_event_responsibility_reaches_only_people_of_that_event(): void {
        $db = new PolicyFixtureConnection(); $db->person(40); $db->person(41);
        $db->register(100, 40, 10); $db->events[11] = 1; $db->events[77] = 2;
        $db->assign(23, 'event_manager', 'personal', 10);
        $policy = $this->policy($db, [23 => 'event_manager']);
        $actor = new Actor(23);
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $policy->can($actor, 'person.view', new PolicyObject(1, 'person', 40, null, 10))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'person.view', new PolicyObject(1, 'person', 41, null, 10))->reason, 'Not a participant of the event.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'person.view', new PolicyObject(1, 'person', 40))->reason, 'Without an event the assignment does not apply.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'registration.view', new PolicyObject(1, 'registration', 100, 40, 11))->reason, 'The registration belongs to another event than claimed.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'registration.view', new PolicyObject(1, 'registration', 100, 41))->reason, 'The registration belongs to another person than claimed.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'registration.view', new PolicyObject(1, 'registration', 999))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'event.manage', new PolicyObject(1, 'event', 77))->reason, 'Event of another organization.');
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $policy->can($actor, 'event.manage', new PolicyObject(1, 'event', 10))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'event.manage', new PolicyObject(1, 'event', 11))->reason);
        // A person or an event named as the object cannot be swapped for another one in the details.
        $db->delegate(31, 40, 'profile_edit');
        self::assertSame('ALLOW_DELEGATION', $policy->can(new Actor(31), 'person.edit', new PolicyObject(1, 'person', 40, 40))->reason);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can(new Actor(31), 'person.edit', new PolicyObject(1, 'person', 41, 40))->reason, 'Checked for one person, acting on another.');
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can($actor, 'event.manage', new PolicyObject(1, 'event', 11, null, 10))->reason, 'Checked for one event, acting on another.');
        // Signing up someone who does not take part yet needs responsibility for the organization, a delegation or the person.
        self::assertFalse($policy->can($actor, 'registration.create', new PolicyObject(1, 'person', 41, null, 10))->allowed);
    }

    /** Z-04: the right to sensitive data counts only together with a manager role in this very organization. */
    public function test_sensitive_fields_need_a_manager_assignment_the_ceiling_and_the_capability(): void {
        $db = new PolicyFixtureConnection(); $db->person(40);
        $db->assign(22, 'staff', 'medical'); $db->assign(21, 'viewer', 'sensitive'); $db->assign(23, 'event_manager', 'medical'); $db->assign(25, 'event_manager', 'medical'); $db->assign(24, 'org_manager', 'sensitive');
        $sensitive = ['uop_view_sensitive_data', 'uop_edit_sensitive_data'];
        $roles = CapabilityRegistry::roles();
        $policy = $this->policy($db, [
            // Both hold the sensitive capabilities globally, for example from a manager role in another organization.
            22 => array_merge($roles['staff'], $sensitive), 21 => array_merge($roles['viewer'], $sensitive),
            23 => array_merge($roles['event_manager'], $sensitive), 25 => 'event_manager', 24 => 'org_manager',
        ]);
        $person = new PolicyObject(1, 'person', 40);
        $closed = static fn(string $level): FieldDefinition => self::field($level, false, false, false, false);
        foreach ([[22, 'personal', true], [22, 'sensitive', false], [22, 'medical', false], [21, 'personal', true], [21, 'sensitive', false],
            [23, 'medical', true], [25, 'personal', true], [25, 'sensitive', false], [24, 'sensitive', true], [24, 'medical', false]] as [$account, $level, $allowed]) {
            self::assertSame($allowed, $policy->can(new Actor($account), 'person.view', $person, $closed($level))->allowed, $account . ' / ' . $level);
        }
        self::assertSame(['org_manager', 'event_manager'], PolicyService::SENSITIVE_ROLES);
    }

    /** Z-01: an account that no longer exists cannot act, even if links or grants are still stored. */
    public function test_a_deleted_account_is_refused_before_anything_else(): void {
        $db = new PolicyFixtureConnection(); $db->person(40, 6); $db->delegate(6, 40, 'profile_edit'); $db->assign(6, 'org_manager', 'medical');
        $policy = $this->policy($db, [6 => 'org_manager']);
        self::assertTrue($policy->can(new Actor(6), 'person.edit', new PolicyObject(1, 'person', 40))->allowed);
        $this->deleted[] = 6; $before = $db->queries;
        foreach (array_keys(PolicyService::actions()) as $action) self::assertSame('DENY_UNAUTHENTICATED', $policy->can(new Actor(6), $action, new PolicyObject(1, 'person', 40))->reason, $action);
        self::assertSame($before, $db->queries, 'No data is read for an account that does not exist.');
        $this->deleted[] = self::SITE_ADMIN;
        self::assertFalse($policy->is_site_administrator(new Actor(self::SITE_ADMIN)));
    }

    /** F2-17: an object with many fields costs as many queries as an object with one field. */
    public function test_projection_evaluates_the_object_once(): void {
        $db = new PolicyFixtureConnection(); $db->person(40); $db->delegate(31, 40, 'profile_view'); $db->assign(31, 'staff', 'personal');
        $policy = $this->policy($db, [31 => 'staff']);
        $projector = new ProjectionService($policy);
        $cost = function (int $count) use ($db, $projector): array {
            $definitions = []; $values = [];
            for ($i = 0; $i < $count; ++$i) { $definitions['f' . $i] = new FieldDefinition('f' . $i, 0 === $i % 2 ? 'personal' : 'medical', true, true, 0 === $i % 3, true); $values['f' . $i] = $i; }
            $before = $db->queries;
            $view = $projector->project(new Actor(31), 'person.view', new PolicyObject(1, 'person', 40), PublicId::generate(), $definitions, $values);
            return [$db->queries - $before, $view['fields']];
        };
        [$one] = $cost(1); [$many, $fields] = $cost(60);
        self::assertSame($one, $many);
        self::assertLessThanOrEqual(6, $one);
        // personal: assignment; medical: only where delegates may see it.
        for ($i = 0; $i < 60; ++$i) self::assertSame(0 === $i % 2 || 0 === $i % 3, array_key_exists('f' . $i, $fields), 'f' . $i);
        // Definitions whose key does not match, and values without a definition, never get out.
        $view = $projector->project(new Actor(31), 'person.view', new PolicyObject(1, 'person', 40), PublicId::generate(), ['a' => new FieldDefinition('b', 'public', true, true, true, true)], ['a' => 1, 'b' => 2, 'c' => 3]);
        self::assertSame([], $view['fields']);
    }
}
