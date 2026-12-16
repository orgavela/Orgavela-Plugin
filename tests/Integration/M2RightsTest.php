<?php
namespace UOP\Tests\Integration;

use InvalidArgumentException;
use LogicException;
use RuntimeException;
use UOP\Application\Event\DomainEventDto;
use UOP\Application\Identity\{AccountDeletionListener, AccountLinkService, AssignmentService, DelegationService, PersonService, RelationshipService};
use UOP\Application\Policy\{Actor, CapabilityRegistry, PolicyObject, PolicyService, ProjectionService};
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId, SqlTime, SystemClock, TransactionManager, ValidityWindow};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Connection, DatabaseException, Installer, PersonRepository, PolicyFactsRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\{ActionSchedulerQueue, DailyMaintenance};

/**
 * The permission rules of roadmap package 0.2-G on the booted plugin, with WordPress roles
 * and a real database (evaluation findings F2-03 to F2-18, Z-01 to Z-06, ADR 315).
 * Synthetic data only.
 */
final class M2RightsTest extends IntegrationTestCase {
    private const NOW = '2030-01-02 03:04:05';
    private WpdbConnection $db;
    private OrgScope $scope;
    private string $prefix;
    private Kernel $kernel;
    private Actor $admin;

    protected function setUp(): void {
        global $wpdb;
        Bootstrap::deactivate();
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error'] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        $this->boot();
        $this->scope = new OrgScope((int) get_option('uop_default_organization_id'));
        $this->admin = new Actor($this->account('administrator'));
    }

    protected function tearDown(): void {
        foreach (['uop_relationship_created', 'uop_relationship_ended', 'uop_delegation_revoked'] as $hook) remove_all_actions($hook);
        Bootstrap::deactivate();
    }

    private function boot(): void {
        Bootstrap::boot('cli');
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot.');
        $this->kernel = $kernel;
    }

    private function account(string $role = ''): int {
        $id = wp_create_user('uop_r_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'r_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    /** @return array{0: PublicId, 1: int} Public and internal id of a new synthetic person. */
    private function person(string $name): array {
        $public = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope, $name, null, self::NOW, CorrelationId::generate());
        return [$public, (int) $this->kernel->get(PersonRepository::class)->find($this->scope, $public)['id']];
    }

    /** An account with the WordPress role and the matching responsibility in the organization. */
    private function responsible(string $role, string $ceiling, int $event = 0): Actor {
        $id = $this->account('uop_' . $role);
        $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $id, $role, $event ? 'event' : 'organization', $event, $ceiling, self::NOW, CorrelationId::generate());
        return new Actor($id);
    }

    /** @return list<array{actor: int, object: int, subject: int, data: array<string, mixed>}> */
    private function audit(string $action, ?OrgScope $scope = null): array {
        $rows = $this->db->rows('SELECT actor_user_id, object_id, subject_person_id, data_json FROM %i WHERE organization_id = %d AND action = %s ORDER BY id ASC', [$this->prefix . 'audit_log', ($scope ?? $this->scope)->id, $action]);
        return array_map(static fn(array $row): array => ['actor' => (int) $row['actor_user_id'], 'object' => (int) $row['object_id'], 'subject' => (int) $row['subject_person_id'], 'data' => json_decode((string) $row['data_json'], true)], $rows);
    }

    private function rows_in(string $table): int {
        return (int) $this->db->rows('SELECT COUNT(1) AS total FROM %i WHERE organization_id = %d', [$this->prefix . $table, $this->scope->id])[0]['total'];
    }

    private function refused(string $message, callable $attempt): void {
        try { $attempt(); self::fail('Accepted: ' . $message); }
        catch (RuntimeException $error) { self::assertSame($message, $error->getMessage()); }
    }

    private function event(int $post_id, ?OrgScope $scope = null): void {
        $this->db->execute('INSERT INTO %i (event_post_id, public_id, organization_id, status, visibility, timezone, review_mode, created_at, updated_at) VALUES (%d, %b, %d, %s, %s, %s, %s, %s, %s)',
            [$this->prefix . 'event_settings', $post_id, PublicId::generate()->to_binary(), ($scope ?? $this->scope)->id, 'published', 'public', 'UTC', 'manual', self::NOW, self::NOW]);
    }

    private function registration(int $person_id, int $event): int {
        $public = PublicId::generate();
        $this->db->execute('INSERT INTO %i (public_id, submission_key, organization_id, person_id, event_post_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b, %b, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'registrations', $public->to_binary(), PublicId::generate()->to_binary(), $this->scope->id, $person_id, $event, 1, 'submitted', 'frontend', self::NOW, self::NOW, self::NOW]);
        return (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'registrations', $public->to_binary()])[0]['id'];
    }

    public function test_the_booted_plugin_provides_every_identity_service(): void {
        foreach ([PersonService::class, AccountLinkService::class, DelegationService::class, AssignmentService::class, RelationshipService::class, AccountDeletionListener::class, PolicyService::class, ProjectionService::class, PolicyFactsRepository::class, DailyMaintenance::class] as $service) {
            self::assertInstanceOf($service, $this->kernel->get($service));
        }
        foreach (['deleted_user', 'remove_user_from_blog', DailyMaintenance::HOOK] as $hook) self::assertTrue(has_action($hook), $hook);
    }

    /** F2-03, ADR 315: a site that ran the previous version receives the two new rights once. */
    public function test_existing_sites_receive_the_new_rights_once(): void {
        $new = ['uop_edit_registrations', 'uop_record_consents'];
        foreach (['administrator', 'uop_org_manager', 'uop_event_manager', 'uop_staff'] as $role) {
            foreach ($new as $capability) get_role($role)->remove_cap($capability);
        }
        update_option('uop_caps_version', 1, false);
        $staff = $this->account('uop_staff');
        self::assertFalse(user_can($staff, 'uop_edit_registrations'));
        Bootstrap::deactivate();
        $this->boot();
        self::assertSame(CapabilityRegistry::VERSION, (int) get_option('uop_caps_version'));
        foreach (CapabilityRegistry::roles() as $role => $capabilities) {
            // The two roles that write the text of an event also add pictures to it (ADR 322 no. 2): a right of WordPress, none of the plugin.
            $of_wordpress = in_array($role, ['org_manager', 'event_manager'], true) ? ['read', 'upload_files'] : ['read'];
            self::assertEqualsCanonicalizing(array_merge($of_wordpress, $capabilities), array_keys(array_filter(get_role('uop_' . $role)->capabilities)), $role);
        }
        foreach (CapabilityRegistry::all() as $capability) self::assertTrue(get_role('administrator')->has_cap($capability), $capability);
        self::assertTrue(user_can($staff, 'uop_edit_registrations'));
        self::assertFalse(user_can($staff, 'uop_record_consents'));
        // What a site owner takes away by hand stays away as long as the version does not change.
        get_role('uop_event_manager')->remove_cap('uop_export_data');
        try {
            Bootstrap::deactivate();
            $this->boot();
            self::assertFalse(get_role('uop_event_manager')->has_cap('uop_export_data'));
        } finally { get_role('uop_event_manager')->add_cap('uop_export_data'); }
    }

    /**
     * ADR 322 no. 2: who writes the text of an event also adds a picture to it. A site that ran the previous
     * version gives the two manager roles the right of WordPress for that once; no other role of the plugin gets it.
     */
    public function test_existing_sites_receive_the_right_to_upload_once(): void {
        foreach (['uop_org_manager', 'uop_event_manager'] as $role) get_role($role)->remove_cap('upload_files');
        update_option('uop_caps_version', 2, false);
        $manager = $this->account('uop_event_manager');
        self::assertFalse(user_can($manager, 'upload_files'));
        Bootstrap::deactivate();
        $this->boot();
        self::assertSame(3, CapabilityRegistry::VERSION);
        self::assertSame(CapabilityRegistry::VERSION, (int) get_option('uop_caps_version'));
        self::assertTrue(user_can($manager, 'upload_files'));
        foreach (array_keys(CapabilityRegistry::roles()) as $role) {
            self::assertSame(in_array($role, ['org_manager', 'event_manager'], true), get_role('uop_' . $role)->has_cap('upload_files'), $role);
            foreach (['edit_posts', 'edit_files', 'unfiltered_html', 'unfiltered_upload', 'manage_options', 'list_users'] as $never) self::assertFalse(get_role('uop_' . $role)->has_cap($never), $role . ' ' . $never);
        }
        // Taken away by hand, it stays away as long as the version does not change.
        get_role('uop_event_manager')->remove_cap('upload_files');
        try {
            Bootstrap::deactivate();
            $this->boot();
            self::assertFalse(user_can($manager, 'upload_files'));
        } finally { get_role('uop_event_manager')->add_cap('upload_files'); }
    }

    /** F2-04: nobody gives the own account access to another person or links it to a person. */
    public function test_a_manager_needs_a_second_manager_for_the_own_account(): void {
        [$child] = $this->person('Synthetic Child');
        [$own] = $this->person('Synthetic Manager');
        $manager = $this->responsible('org_manager', 'medical');
        $second = $this->responsible('org_manager', 'medical');
        $delegations = $this->kernel->get(DelegationService::class);
        $links = $this->kernel->get(AccountLinkService::class);
        $this->refused('A delegation to the own account needs a second manager.', fn() => $delegations->grant($manager, $this->scope, $manager->user_id, $child, 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate()));
        $this->refused('Linking the own account needs a second manager.', fn() => $links->link($manager, $this->scope, $own, $manager->user_id, self::NOW, CorrelationId::generate()));
        self::assertSame(0, $this->rows_in('delegations'));
        self::assertNull($this->kernel->get(PersonRepository::class)->find($this->scope, $own)['wp_user_id']);
        self::assertSame([], $this->audit('delegation.granted'));
        self::assertSame([], $this->audit('person.account_linked'));

        // A second manager can do both, and the record names who acted for whom.
        $links->link($second, $this->scope, $own, $manager->user_id, self::NOW, CorrelationId::generate());
        $delegations->grant($second, $this->scope, $manager->user_id, $child, 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $granted = $this->audit('delegation.granted');
        self::assertCount(1, $granted);
        self::assertSame([$second->user_id, $manager->user_id, 'profile_edit', 'organization'], [$granted[0]['actor'], $granted[0]['data']['target_user_id'], $granted[0]['data']['permission_set'], $granted[0]['data']['scope_type']]);
        self::assertSame([$second->user_id, $manager->user_id], [$this->audit('person.account_linked')[0]['actor'], $this->audit('person.account_linked')[0]['data']['target_user_id']]);

        // A site with a single responsible person stays workable: the site administrator is exempt.
        [$admin_person] = $this->person('Synthetic Administrator');
        [$other_child] = $this->person('Synthetic Other Child');
        $links->link($this->admin, $this->scope, $admin_person, $this->admin->user_id, self::NOW, CorrelationId::generate());
        $delegations->grant($this->admin, $this->scope, $this->admin->user_id, $other_child, 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate());
        self::assertCount(2, $this->audit('delegation.granted'));
    }

    /** F2-12: a period is checked, applies in both directions, and a renewal states its period anew. */
    public function test_validity_periods_apply_and_a_renewal_states_its_period(): void {
        [$child, $child_id] = $this->person('Synthetic Child');
        $guardian = new Actor($this->account());
        $object = new PolicyObject($this->scope->id, 'person', $child_id);
        $policy = $this->kernel->get(PolicyService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $now = SqlTime::now(new SystemClock());
        $later = '2099-01-01 00:00:00';
        $grant = fn(?ValidityWindow $validity = null): PublicId => $delegations->grant($this->admin, $this->scope, $guardian->user_id, $child, 'profile_view', 'organization', 0, null, $now, CorrelationId::generate(), $validity);
        $stored = fn(): array => $this->db->rows('SELECT valid_from, valid_to, status FROM %i WHERE organization_id = %d AND actor_user_id = %d', [$this->prefix . 'delegations', $this->scope->id, $guardian->user_id]);

        $first = $grant(ValidityWindow::between($later, null, $now));
        self::assertFalse($policy->can($guardian, 'person.view', $object)->allowed, 'Not valid yet.');
        $second = $grant(ValidityWindow::between(null, $later, $now));
        self::assertSame($first->to_string(), $second->to_string(), 'The same grant is renewed, not doubled.');
        self::assertTrue($policy->can($guardian, 'person.view', $object)->allowed);
        self::assertSame([['valid_from' => null, 'valid_to' => $later, 'status' => 'active']], $stored());
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND actor_user_id = %d', [$this->prefix . 'delegations', '2000-01-01 00:00:00', $this->scope->id, $guardian->user_id]);
        self::assertFalse($policy->can($guardian, 'person.view', $object)->allowed, 'Expired.');
        // A renewal without a period is unlimited; the old end does not live on unnoticed.
        $grant();
        self::assertSame([['valid_from' => null, 'valid_to' => null, 'status' => 'active']], $stored());
        self::assertTrue($policy->can($guardian, 'person.view', $object)->allowed);
        self::assertSame([[$later, null], [null, $later], [null, null]], array_map(static fn(array $entry): array => [$entry['data']['valid_from'], $entry['data']['valid_to']], $this->audit('delegation.granted')));

        // Responsibilities follow the same rules.
        $staff = new Actor($this->account('uop_staff'));
        $assignments = $this->kernel->get(AssignmentService::class);
        $assign = fn(?ValidityWindow $validity = null) => $assignments->grant($this->admin, $this->scope, $staff->user_id, 'staff', 'organization', 0, 'personal', $now, CorrelationId::generate(), $validity);
        $assign(ValidityWindow::between($later, null, $now));
        self::assertFalse($policy->can($staff, 'person.view', $object)->allowed, 'Not valid yet.');
        $assign(ValidityWindow::between(null, $later, $now));
        self::assertTrue($policy->can($staff, 'person.view', $object)->allowed);
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND user_id = %d', [$this->prefix . 'actor_assignments', '2000-01-01 00:00:00', $this->scope->id, $staff->user_id]);
        self::assertFalse($policy->can($staff, 'person.view', $object)->allowed, 'Expired.');
        $assign();
        self::assertTrue($policy->can($staff, 'person.view', $object)->allowed);
        $entries = array_values(array_filter($this->audit('assignment.granted'), static fn(array $entry): bool => $entry['data']['target_user_id'] === $staff->user_id));
        self::assertSame([[$later, null, null], [null, $later, 'personal'], [null, null, 'personal']], array_map(static fn(array $entry): array => [$entry['data']['valid_from'], $entry['data']['valid_to'], $entry['data']['previous_ceiling']], $entries));

        // A period that is already over is not accepted in the first place.
        $this->expectException(InvalidArgumentException::class);
        ValidityWindow::between(null, '2000-01-01 00:00:00', $now);
    }

    /** Z-04, F2-11, F2-12: roles keep their limits, nobody hands out more than they hold, and the record shows who got what. */
    public function test_responsibilities_keep_role_limits_and_the_own_ceiling(): void {
        $assignments = $this->kernel->get(AssignmentService::class);
        $target = $this->account('uop_event_manager');
        $limited = $this->responsible('org_manager', 'personal');
        $viewer = $this->responsible('viewer', 'personal');
        $other = $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic Other', 'synthetic-other', 'active', self::NOW, self::NOW]);
        self::assertSame(1, $other);
        $other_scope = new OrgScope((int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', 'synthetic-other'])[0]['id']);
        $this->event(9003, $other_scope);
        $grant = fn(Actor $actor, string $role, string $scope_type, int $scope_id, string $ceiling, ?ValidityWindow $validity = null) => fn() => $assignments->grant($actor, $this->scope, $target, $role, $scope_type, $scope_id, $ceiling, self::NOW, CorrelationId::generate(), $validity);
        $this->refused('This role cannot reach sensitive data.', $grant($this->admin, 'staff', 'organization', 0, 'medical'));
        $this->refused('This role cannot reach sensitive data.', $grant($this->admin, 'viewer', 'organization', 0, 'sensitive'));
        $this->refused('Assignment not permitted.', $grant($this->admin, 'participant', 'organization', 0, 'personal'));
        $this->refused('Assignment not permitted.', $grant($this->admin, 'site_owner', 'organization', 0, 'personal'));
        $this->refused('Assignment no longer permitted.', $grant($this->admin, 'event_manager', 'organization', 0, 'top_secret'));
        $this->refused('Assignment event does not belong to this organization.', $grant($this->admin, 'event_manager', 'event', 9003, 'personal'));
        $this->refused('Assignment event does not belong to this organization.', $grant($this->admin, 'event_manager', 'event', 4711, 'personal'));
        $this->refused('Assignment no longer permitted.', $grant($limited, 'event_manager', 'organization', 0, 'sensitive'));
        $this->refused('Assignment not permitted.', $grant($viewer, 'viewer', 'organization', 0, 'personal'));
        // ZS-02, ADR 315 no. 9: nobody renews or widens the own responsibility. A manager with a time limit could lift it otherwise.
        $own = fn(Actor $actor, string $role, ?ValidityWindow $validity = null) => fn() => $assignments->grant($actor, $this->scope, $actor->user_id, $role, 'organization', 0, 'personal', self::NOW, CorrelationId::generate(), $validity);
        $stored_own = fn(): array => $this->db->rows('SELECT role_key, valid_to, status FROM %i WHERE organization_id = %d AND user_id = %d ORDER BY id ASC', [$this->prefix . 'actor_assignments', $this->scope->id, $limited->user_id]);
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND user_id = %d', [$this->prefix . 'actor_assignments', '2999-01-01 00:00:00', $this->scope->id, $limited->user_id]);
        $before_own = $stored_own();
        self::assertSame([['role_key' => 'org_manager', 'valid_to' => '2999-01-01 00:00:00', 'status' => 'active']], $before_own);
        $this->refused('An assignment to the own account needs a second manager.', $own($limited, 'org_manager'));
        $this->refused('An assignment to the own account needs a second manager.', $own($limited, 'event_manager'));
        self::assertSame($before_own, $stored_own(), 'The time limit of the own responsibility stays.');
        // Who may not assign at all gets the answer every refused account gets.
        $this->refused('Assignment not permitted.', $own($viewer, 'viewer'));
        // The site administrator is exempt, so that an organization with one responsible person keeps working.
        $own($this->admin, 'org_manager')();
        self::assertSame([['status' => 'active']], $this->db->rows('SELECT status FROM %i WHERE organization_id = %d AND user_id = %d', [$this->prefix . 'actor_assignments', $this->scope->id, $this->admin->user_id]));
        $this->refused('Assignment not permitted.', fn() => $assignments->grant($this->admin, $this->scope, 999999999, 'viewer', 'organization', 0, 'personal', self::NOW, CorrelationId::generate()));
        $for_target = fn(string $action): array => array_values(array_filter($this->audit($action), static fn(array $entry): bool => $entry['data']['target_user_id'] === $target));
        self::assertSame([], $for_target('assignment.granted'));
        self::assertSame([], $this->db->rows('SELECT id FROM %i WHERE user_id = %d', [$this->prefix . 'actor_assignments', $target]));

        // ADR 315 no. 19: a manager whose own responsibility ends hands out nothing that lasts longer, neither without an end nor with a later one.
        $this->refused('An assignment cannot outlast the own responsibility.', $grant($limited, 'event_manager', 'organization', 0, 'personal'));
        $this->refused('An assignment cannot outlast the own responsibility.', $grant($limited, 'event_manager', 'organization', 0, 'personal', ValidityWindow::between(null, '2999-01-01 00:00:01', self::NOW)));
        self::assertSame([], $for_target('assignment.granted'));
        self::assertSame([], $this->db->rows('SELECT id FROM %i WHERE user_id = %d', [$this->prefix . 'actor_assignments', $target]));
        // Within the own ceiling and the own period a manager can assign; raising it later is recorded with the previous value.
        $grant($limited, 'event_manager', 'organization', 0, 'personal', ValidityWindow::between(null, '2999-01-01 00:00:00', self::NOW))();
        $grant($this->admin, 'event_manager', 'organization', 0, 'medical')();
        $granted = $for_target('assignment.granted');
        self::assertSame([[$limited->user_id, 'personal', null], [$this->admin->user_id, 'medical', 'personal']], array_map(static fn(array $entry): array => [$entry['actor'], $entry['data']['ceiling'], $entry['data']['previous_ceiling']], $granted));
        self::assertSame(['event_manager', 'organization', 0], [$granted[1]['data']['role_key'], $granted[1]['data']['scope_type'], $granted[1]['data']['scope_id']]);
        $id = $granted[1]['data']['assignment_id'];
        $this->refused('Assignment revocation not permitted.', fn() => $assignments->revoke($viewer, $this->scope, $id, self::NOW, CorrelationId::generate()));
        $this->refused('Assignment revocation not permitted.', fn() => $assignments->revoke($this->admin, $other_scope, $id, self::NOW, CorrelationId::generate()));
        $assignments->revoke($limited, $this->scope, $id, self::NOW, CorrelationId::generate());
        self::assertSame([[$limited->user_id, $id, 'event_manager', 'medical']], array_map(static fn(array $entry): array => [$entry['actor'], $entry['data']['assignment_id'], $entry['data']['role_key'], $entry['data']['ceiling']], $for_target('assignment.revoked')));
    }

    /** F2-12: relationships are created and ended through a checked, recorded service; ending one revokes what rested on it. */
    public function test_relationships_are_recorded_and_ending_one_revokes_what_rested_on_it(): void {
        [$parent] = $this->person('Synthetic Parent');
        [$child, $child_id] = $this->person('Synthetic Child');
        $guardian = new Actor($this->account());
        $viewer = $this->responsible('viewer', 'personal');
        $policy = $this->kernel->get(PolicyService::class);
        $relationships = $this->kernel->get(RelationshipService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, $parent, $guardian->user_id, self::NOW, CorrelationId::generate());
        $heard = [];
        foreach (['uop_relationship_created', 'uop_relationship_ended', 'uop_delegation_revoked'] as $hook) {
            add_action($hook, static function (DomainEventDto $event) use (&$heard): void { $heard[] = [$event->event_name, $event->public_id]; });
        }
        $create = fn(Actor $actor, PublicId $from, PublicId $to, string $type) => fn() => $relationships->create($actor, $this->scope, $from, $to, $type, self::NOW, CorrelationId::generate());
        $this->refused('Relationship not permitted.', $create($viewer, $parent, $child, 'guardian_of'));
        $this->refused('Relationship not permitted.', $create($this->admin, $parent, $child, 'friend_of'));
        $this->refused('Relationship not permitted.', $create($this->admin, $parent, $parent, 'guardian_of'));
        $this->refused('Relationship not permitted.', $create($this->admin, $parent, PublicId::generate(), 'guardian_of'));
        self::assertSame(0, $this->rows_in('relationships'));

        $relation = $create($this->admin, $parent, $child, 'guardian_of')();
        $object = new PolicyObject($this->scope->id, 'person', $child_id);
        self::assertSame('DENY_DELEGATION', $policy->can($guardian, 'person.view', $object)->reason, 'A relationship alone opens nothing.');
        $resting = $delegations->grant($this->admin, $this->scope, $guardian->user_id, $child, 'registration_manage', 'organization', 0, $relation, self::NOW, CorrelationId::generate());
        $delegations->grant($this->admin, $this->scope, $guardian->user_id, $child, 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate());
        self::assertTrue($policy->can($guardian, 'registration.create', $object)->allowed);

        $this->refused('Ending the relationship was denied or already processed.', fn() => $relationships->end($viewer, $this->scope, $relation, self::NOW, CorrelationId::generate()));
        $relationships->end($this->admin, $this->scope, $relation, self::NOW, CorrelationId::generate());
        self::assertFalse($policy->can($guardian, 'registration.create', $object)->allowed, 'The grant that named the relationship is revoked.');
        self::assertTrue($policy->can($guardian, 'person.view', $object)->allowed, 'A grant given without the relationship stays.');
        self::assertSame([['guardian_of']], array_map(static fn(array $entry): array => [$entry['data']['relationship_type']], $this->audit('relationship.created')));
        self::assertSame([[$this->admin->user_id, $child_id, 'guardian_of']], array_map(static fn(array $entry): array => [$entry['actor'], $entry['object'], $entry['data']['relationship_type']], $this->audit('relationship.ended')));
        self::assertSame([[$this->admin->user_id, $child_id, 'relationship_ended']], array_map(static fn(array $entry): array => [$entry['actor'], $entry['subject'], $entry['data']['reason_code']], $this->audit('delegation.revoked')));
        $events = $this->db->rows('SELECT aggregate_type, event_name FROM %i WHERE organization_id = %d AND event_name IN (%s, %s, %s) ORDER BY id ASC', [$this->prefix . 'domain_events', $this->scope->id, 'relationship.created', 'relationship.ended', 'delegation.revoked']);
        self::assertSame([['relationship', 'relationship.created'], ['relationship', 'relationship.ended'], ['delegation', 'delegation.revoked']], array_map('array_values', $events));
        self::assertSame([['relationship.created', $relation->to_string()], ['relationship.ended', $relation->to_string()], ['delegation.revoked', $resting->to_string()]], $heard);

        $this->refused('Ending the relationship was denied or already processed.', fn() => $relationships->end($this->admin, $this->scope, $relation, self::NOW, CorrelationId::generate()));
        $this->refused('Delegation relationship evidence mismatch.', fn() => $delegations->grant($this->admin, $this->scope, $guardian->user_id, $child, 'registration_manage', 'organization', 0, $relation, self::NOW, CorrelationId::generate()));
        // Created again, the same relationship is active again; the revoked grant does not come back by itself.
        self::assertSame($relation->to_string(), $create($this->admin, $parent, $child, 'guardian_of')()->to_string());
        self::assertFalse($policy->can($guardian, 'registration.create', $object)->allowed);
    }

    /** Z-01, F2-11, F2-15: a deleted account loses everything, each revocation is recorded, and a missed deletion is repaired. */
    public function test_deleted_accounts_lose_everything_even_when_the_plugin_was_not_running(): void {
        global $wpdb;
        [$parent, $parent_id] = $this->person('Synthetic Parent');
        [$child, $child_id] = $this->person('Synthetic Child');
        [$sibling] = $this->person('Synthetic Sibling');
        $setup = function (int $account) use ($parent, $child, $sibling): void {
            $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope, $parent, $account, self::NOW, CorrelationId::generate());
            foreach ([[$child, 'registration_manage'], [$sibling, 'profile_view']] as [$subject, $permission]) {
                $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope, $account, $subject, $permission, 'organization', 0, null, self::NOW, CorrelationId::generate());
            }
            $this->kernel->get(AssignmentService::class)->grant($this->admin, $this->scope, $account, 'viewer', 'organization', 0, 'personal', self::NOW, CorrelationId::generate());
        };
        $vanish = static function (int $account) use ($wpdb): void {
            $user = get_userdata($account);
            $wpdb->delete($wpdb->usermeta, ['user_id' => $account]);
            $wpdb->delete($wpdb->users, ['ID' => $account]);
            clean_user_cache($user);
            self::assertFalse(get_userdata($account));
        };
        $linked = function () use ($parent): ?int {
            $account = $this->kernel->get(PersonRepository::class)->find($this->scope, $parent)['wp_user_id'];
            return null === $account ? null : (int) $account;
        };
        $left = fn(int $account): array => [
            $linked(),
            count($this->db->rows('SELECT id FROM %i WHERE actor_user_id = %d AND status = %s', [$this->prefix . 'delegations', $account, 'active'])),
            count($this->db->rows('SELECT id FROM %i WHERE user_id = %d AND status = %s', [$this->prefix . 'actor_assignments', $account, 'active'])),
        ];
        $recorded = fn(int $account): array => array_map(
            fn(string $action): int => count(array_filter($this->audit($action), static fn(array $entry): bool => ($entry['data']['target_user_id'] ?? 0) === $account && 'account_deleted' === ($entry['data']['reason_code'] ?? '') && 0 === $entry['actor'])),
            ['delegation.revoked', 'assignment.revoked', 'person.account_unlinked']
        );
        $object = new PolicyObject($this->scope->id, 'person', $child_id);

        // 1. The account disappears while the plugin is not running, so WordPress cannot tell it.
        $first = $this->account('uop_viewer');
        $setup($first);
        self::assertTrue($this->kernel->get(PolicyService::class)->can(new Actor($first), 'person.view', $object)->allowed);
        Bootstrap::deactivate();
        $vanish($first);
        $this->boot();
        self::assertSame('DENY_UNAUTHENTICATED', $this->kernel->get(PolicyService::class)->can(new Actor($first), 'person.view', $object)->reason, 'Refused at once, although link and grants are still stored.');
        self::assertSame([$first, 2, 1], $left($first));
        // The daily run repairs it.
        do_action(DailyMaintenance::HOOK);
        self::assertSame([null, 0, 0], $left($first));
        self::assertSame([2, 1, 1], $recorded($first));
        self::assertSame($parent_id, array_values(array_filter($this->audit('person.account_unlinked'), static fn(array $entry): bool => $entry['data']['target_user_id'] === $first))[0]['object']);
        self::assertSame(0, $this->kernel->get(AccountDeletionListener::class)->reconcile(), 'Nothing is left to repair.');
        self::assertSame([2, 1, 1], $recorded($first));

        // 2. Activation repairs at once and plans the daily run; deactivation removes the plan.
        $second = $this->account('uop_viewer');
        $setup($second);
        Bootstrap::deactivate();
        self::assertFalse(as_next_scheduled_action(DailyMaintenance::HOOK, null, ActionSchedulerQueue::GROUP));
        $vanish($second);
        Bootstrap::activate();
        $this->boot();
        self::assertSame([null, 0, 0], $left($second));
        self::assertSame([2, 1, 1], $recorded($second));
        self::assertIsInt(as_next_scheduled_action(DailyMaintenance::HOOK, null, ActionSchedulerQueue::GROUP));

        // 3. With the plugin running, WordPress reports the deletion and it is handled in the same request.
        $third = $this->account('uop_viewer');
        $setup($third);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        self::assertTrue(wp_delete_user($third));
        self::assertSame([null, 0, 0], $left($third));
        self::assertSame([2, 1, 1], $recorded($third));

        // 4. Removal from this site counts like a deletion; removal from another site of a network does not.
        $fourth = $this->account('uop_viewer');
        $setup($fourth);
        $listener = $this->kernel->get(AccountDeletionListener::class);
        $listener->handle_removal($fourth, get_current_blog_id() + 1);
        self::assertSame([2, 1], array_slice($left($fourth), 1));
        // ZS-01: WordPress has switched to the site concerned when it reports the removal. The current site says nothing.
        $listener->handle_removal($fourth, get_current_blog_id());
        self::assertSame([null, 0, 0], $left($fourth));
        self::assertSame([2, 1, 1], $recorded($fourth));
        // A listener built for another site of a network leaves this site alone, whatever the current site is.
        $fifth = $this->account('uop_viewer');
        $setup($fifth);
        $f = fn(string $class) => $this->kernel->get($class);
        $foreign = new AccountDeletionListener($f(\UOP\Infrastructure\Database\Connection::class), $this->prefix, $GLOBALS['wpdb']->users, $f(PersonRepository::class), $f(\UOP\Infrastructure\Database\DelegationRepository::class), $f(\UOP\Infrastructure\Database\AssignmentRepository::class), $f(\UOP\Core\TransactionManager::class), $f(\UOP\Infrastructure\Database\AuditWriter::class), $f(\UOP\Infrastructure\Database\OutboxRepository::class), $f(\UOP\Application\Event\PostCommitPublisher::class), $f(\UOP\Core\Clock::class), get_current_blog_id() + 1);
        $foreign->handle_removal($fifth, get_current_blog_id());
        self::assertSame([2, 1], array_slice($left($fifth), 1), 'A listener of another site cleaned this site.');
        $foreign->handle_removal($fifth, get_current_blog_id() + 1);
        self::assertSame([null, 0, 0], $left($fifth));
        // On a single site every reported deletion is a deletion.
        $sixth = $this->account('uop_viewer');
        $setup($sixth);
        $listener->handle_deletion($sixth);
        self::assertFalse(is_multisite());
        self::assertSame([null, 0, 0], $left($sixth));
        // No entry contains more than identifiers.
        foreach ($this->db->rows('SELECT data_json FROM %i WHERE organization_id = %d', [$this->prefix . 'audit_log', $this->scope->id]) as $entry) {
            self::assertStringNotContainsString('Synthetic', (string) $entry['data_json']);
            self::assertStringNotContainsString('@', (string) $entry['data_json']);
        }
        Bootstrap::deactivate();
        self::assertFalse(as_next_scheduled_action(DailyMaintenance::HOOK, null, ActionSchedulerQueue::GROUP));
    }

    /** F2-06: an archived organization can be read and wound down, but nothing in it can be changed. */
    public function test_an_archived_organization_is_read_only_except_for_winding_down(): void {
        [$child, $child_id] = $this->person('Synthetic Child');
        [$parent] = $this->person('Synthetic Parent');
        $guardian = new Actor($this->account());
        $manager = $this->responsible('org_manager', 'medical');
        $delegations = $this->kernel->get(DelegationService::class);
        $assignments = $this->kernel->get(AssignmentService::class);
        $policy = $this->kernel->get(PolicyService::class);
        $grant = $delegations->grant($this->admin, $this->scope, $guardian->user_id, $child, 'profile_edit', 'organization', 0, null, self::NOW, CorrelationId::generate());
        $staff = $this->responsible('staff', 'personal');
        $object = new PolicyObject($this->scope->id, 'person', $child_id);
        self::assertTrue($policy->can($guardian, 'person.edit', $object)->allowed);

        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $this->scope->id]);
        $before = [$this->rows_in('persons'), $this->rows_in('delegations'), $this->rows_in('audit_log')];
        $this->refused('Person creation not permitted.', fn() => $this->kernel->get(PersonService::class)->create($manager, $this->scope, 'Synthetic Late', null, self::NOW, CorrelationId::generate()));
        $this->refused('Delegation not permitted.', fn() => $delegations->grant($manager, $this->scope, $guardian->user_id, $child, 'profile_view', 'organization', 0, null, self::NOW, CorrelationId::generate()));
        $this->refused('Account link not permitted.', fn() => $this->kernel->get(AccountLinkService::class)->link($manager, $this->scope, $parent, $guardian->user_id, self::NOW, CorrelationId::generate()));
        $this->refused('Relationship not permitted.', fn() => $this->kernel->get(RelationshipService::class)->create($manager, $this->scope, $parent, $child, 'guardian_of', self::NOW, CorrelationId::generate()));
        self::assertSame($before, [$this->rows_in('persons'), $this->rows_in('delegations'), $this->rows_in('audit_log')]);
        foreach ([[$guardian, 'person.view', 'ALLOW_DELEGATION'], [$guardian, 'person.edit', 'DENY_ARCHIVED'], [$staff, 'person.view', 'ALLOW_ORG_ASSIGNMENT'], [$staff, 'person.edit', 'DENY_ARCHIVED'],
            [$manager, 'export.create', 'ALLOW_ORG_ASSIGNMENT'], [$manager, 'privacy.manage', 'ALLOW_ORG_ASSIGNMENT'], [$manager, 'audit.view', 'ALLOW_ORG_ASSIGNMENT'], [$manager, 'communication.send', 'DENY_ARCHIVED']] as [$actor, $action, $reason]) {
            self::assertSame($reason, $policy->can($actor, $action, $object)->reason, $action);
        }
        // Taking access away stays possible.
        $delegations->revoke($manager, $this->scope, $grant, self::NOW, CorrelationId::generate());
        self::assertFalse($policy->can($guardian, 'person.view', $object)->allowed);
        $staff_assignment = (int) $this->db->rows('SELECT id FROM %i WHERE user_id = %d', [$this->prefix . 'actor_assignments', $staff->user_id])[0]['id'];
        $assignments->revoke($manager, $this->scope, $staff_assignment, self::NOW, CorrelationId::generate());
        self::assertFalse($policy->can($staff, 'person.view', $object)->allowed);
    }

    /** Z-02: who is responsible for an event reaches its participants; event and person of a registration come from the database. */
    public function test_event_responsibility_is_checked_against_stored_registrations(): void {
        [$anna, $anna_id] = $this->person('Synthetic Anna');
        [, $ben_id] = $this->person('Synthetic Ben');
        $this->event(9001);
        $this->event(9002);
        $registration = $this->registration($anna_id, 9001);
        $event_manager = $this->responsible('event_manager', 'personal', 9001);
        $guardian = new Actor($this->account());
        $policy = $this->kernel->get(PolicyService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $can = fn(Actor $actor, string $action, PolicyObject $object): string => $policy->can($actor, $action, $object)->reason;
        $org = $this->scope->id;
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $can($event_manager, 'person.view', new PolicyObject($org, 'person', $anna_id, null, 9001)));
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'person.view', new PolicyObject($org, 'person', $ben_id, null, 9001)), 'Not a participant.');
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'person.view', new PolicyObject($org, 'person', $anna_id, null, 9002)), 'Another event.');
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'person.view', new PolicyObject($org, 'person', $anna_id)), 'No event.');
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $can($event_manager, 'registration.view', new PolicyObject($org, 'registration', $registration)));
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $can($event_manager, 'registration.review', new PolicyObject($org, 'registration', $registration, $anna_id, 9001)));
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'registration.view', new PolicyObject($org, 'registration', $registration, $anna_id, 9002)), 'Claimed event differs from the stored one.');
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'registration.view', new PolicyObject($org, 'registration', $registration, $ben_id)), 'Claimed person differs from the stored one.');
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'registration.view', new PolicyObject($org, 'registration', $registration + 1000)));
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $can($event_manager, 'event.manage', new PolicyObject($org, 'event', 9001)));
        self::assertSame('DENY_OBJECT_SCOPE', $can($event_manager, 'event.manage', new PolicyObject($org, 'event', 9002)));
        self::assertSame('DENY_OBJECT_SCOPE', $can($this->admin, 'event.manage', new PolicyObject($org, 'event', 4711)), 'Not an event of this organization.');

        // A delegation limited to one event.
        $this->refused('Invalid delegation event scope.', fn() => $delegations->grant($this->admin, $this->scope, $guardian->user_id, $anna, 'registration_manage', 'event', 4711, null, self::NOW, CorrelationId::generate()));
        $delegations->grant($this->admin, $this->scope, $guardian->user_id, $anna, 'registration_manage', 'event', 9001, null, self::NOW, CorrelationId::generate());
        self::assertSame('ALLOW_DELEGATION', $can($guardian, 'registration.cancel', new PolicyObject($org, 'registration', $registration)));
        self::assertSame('ALLOW_DELEGATION', $can($guardian, 'registration.create', new PolicyObject($org, 'person', $anna_id, null, 9001)));
        self::assertSame('DENY_DELEGATION', $can($guardian, 'registration.create', new PolicyObject($org, 'person', $anna_id, null, 9002)));
        $scoped = $this->audit('delegation.granted');
        self::assertSame(['event', 9001], [$scoped[0]['data']['scope_type'], $scoped[0]['data']['scope_id']]);

        // An archived registration can still be read, not changed.
        $this->db->execute('UPDATE %i SET archived_at = %s WHERE id = %d', [$this->prefix . 'registrations', self::NOW, $registration]);
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $can($event_manager, 'registration.view', new PolicyObject($org, 'registration', $registration)));
        self::assertSame('DENY_ARCHIVED', $can($event_manager, 'registration.review', new PolicyObject($org, 'registration', $registration)));
        self::assertSame('DENY_ARCHIVED', $can($guardian, 'registration.cancel', new PolicyObject($org, 'registration', $registration)));
    }

    /** F2-14: an e-mail address is checked, and "none" is stored as none. */
    public function test_person_email_is_checked_and_an_empty_one_is_stored_as_none(): void {
        $people = $this->kernel->get(PersonService::class);
        $stored = fn(PublicId $id): ?string => $this->kernel->get(PersonRepository::class)->find($this->scope, $id)['primary_email'];
        self::assertNull($stored($people->create($this->admin, $this->scope, 'Synthetic None', null, self::NOW, CorrelationId::generate())));
        self::assertNull($stored($people->create($this->admin, $this->scope, 'Synthetic Empty', '', self::NOW, CorrelationId::generate())));
        self::assertNull($stored($people->create($this->admin, $this->scope, 'Synthetic Blank', '   ', self::NOW, CorrelationId::generate())));
        self::assertSame('person@example.invalid', $stored($people->create($this->admin, $this->scope, 'Synthetic Trimmed', '  person@example.invalid ', self::NOW, CorrelationId::generate())));
        $before = [$this->rows_in('persons'), $this->rows_in('audit_log'), $this->rows_in('domain_events')];
        foreach (['not-an-address', 'two@@example.invalid', str_repeat('a', 250) . '@example.invalid', "person@example.invalid\nBcc: other@example.invalid", 'person@example.invalid, other@example.invalid'] as $invalid) {
            try { $people->create($this->admin, $this->scope, 'Synthetic Invalid', $invalid, self::NOW, CorrelationId::generate()); self::fail('Accepted: ' . $invalid); }
            catch (InvalidArgumentException $error) { self::assertSame('Invalid person e-mail address.', $error->getMessage()); }
        }
        self::assertSame($before, [$this->rows_in('persons'), $this->rows_in('audit_log'), $this->rows_in('domain_events')], 'A refused person leaves nothing behind.');
    }

    /** Z-05: a transaction that other code has open on the shared connection is neither committed nor rolled back. */
    public function test_a_transaction_of_other_code_is_refused_and_left_alone(): void {
        global $wpdb;
        $people = $this->kernel->get(PersonService::class);
        $probe = fn(\wpdb $session): int => (int) $session->get_var($session->prepare("SELECT COUNT(1) FROM {$wpdb->options} WHERE option_name = %s", 'uop_foreign_transaction_probe'));
        $before = $this->rows_in('persons');
        $wpdb->query('START TRANSACTION');
        try {
            $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", 'uop_foreign_transaction_probe', '1', 'no'));
            try { $people->create($this->admin, $this->scope, 'Synthetic Person', null, self::NOW, CorrelationId::generate()); self::fail('Worked inside a foreign transaction.'); }
            catch (LogicException $error) { self::assertSame('Another transaction is open on this database connection.', $error->getMessage()); }
            // The foreign work is still open: visible on its own session, not committed for anyone else.
            self::assertSame(1, $probe($wpdb));
            $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
            try { self::assertSame(0, $probe($other), 'The foreign transaction was committed.'); } finally { $other->close(); }
        } finally { $wpdb->query('ROLLBACK'); }
        self::assertSame(0, $probe($wpdb), 'The owner could still roll its work back.');
        self::assertSame($before, $this->rows_in('persons'));
        // Afterwards the plugin works as before.
        $people->create($this->admin, $this->scope, 'Synthetic Person', null, self::NOW, CorrelationId::generate());
        self::assertSame($before + 1, $this->rows_in('persons'));
    }

    /** Z-06: a long-running process goes on after WordPress reconnected, but never in the middle of a transaction. */
    public function test_a_new_database_session_is_adopted_between_transactions_and_never_inside_one(): void {
        global $wpdb;
        $people = $this->kernel->get(PersonService::class);
        $connection = $this->kernel->get(Connection::class);
        $session = static fn(): int => (int) $wpdb->get_var('SELECT CONNECTION_ID()');
        $reconnect = static function () use ($wpdb): void { $wpdb->close(); self::assertTrue($wpdb->db_connect(false)); };
        $persons = fn(): int => (int) (new WpdbConnection($wpdb))->rows('SELECT COUNT(1) AS total FROM %i WHERE organization_id = %d', [$this->prefix . 'persons', $this->scope->id])[0]['total'];
        $create = fn() => $people->create($this->admin, $this->scope, 'Synthetic Person', null, self::NOW, CorrelationId::generate());
        $create();
        $first = $session();
        $reconnect();
        self::assertNotSame($first, $session());
        $create();
        self::assertSame(2, $persons(), 'The process continued on the session WordPress uses now.');

        // Inside a transaction a lost session takes the earlier statements with it; going on would save half of the work.
        // The session is replaced right before the transaction as well, so the transaction begins on a session the adapter has just taken over.
        $probes = ['uop_reconnect_probe_before', 'uop_reconnect_probe_after'];
        $reconnect();
        try {
            $this->kernel->get(TransactionManager::class)->run(function () use ($connection, $reconnect, $probes, $wpdb): void {
                $connection->execute('INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', [$wpdb->options, $probes[0], '1', 'no']);
                $reconnect();
                $connection->execute('INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', [$wpdb->options, $probes[1], '1', 'no']);
            });
            self::fail('Continued a transaction on a new session.');
        } catch (DatabaseException $error) { self::assertSame(2006, $error->getCode()); }
        self::assertSame([], (new WpdbConnection($wpdb))->rows('SELECT option_id FROM %i WHERE option_name IN (%s, %s)', [$wpdb->options, $probes[0], $probes[1]]));
        // The next transaction starts cleanly on the current session, twice in a row.
        $create();
        $reconnect();
        $create();
        self::assertSame(4, $persons());

        // An adapter that is not marked as long-lived, as migrations use it, stays with its session.
        $pinned = new WpdbConnection($wpdb);
        self::assertSame([['one' => '1']], $pinned->rows('SELECT 1 AS one'));
        $reconnect();
        try { $pinned->rows('SELECT 1 AS one'); self::fail('A pinned adapter moved to a new session.'); }
        catch (DatabaseException $error) { self::assertSame(2006, $error->getCode()); }
    }
}
