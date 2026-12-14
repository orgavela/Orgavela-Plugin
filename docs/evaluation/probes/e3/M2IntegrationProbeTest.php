<?php
namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Identity\{AccountDeletionListener, AccountLinkService, AssignmentService, DelegationService, PersonService};
use UOP\Application\Policy\{Actor, CapabilityRegistry, FieldDefinition, PolicyObject, PolicyService};
use UOP\Core\{CorrelationId, PublicId, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, DelegationRepository, Installer, OutboxRepository, PersonRepository, RelationshipRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\OutboxDispatcher;

/** Reviewer probes (E3b) against real WordPress + DB. Assertions state what the SPEC demands unless marked CONTROL. */
final class E3bProbeTest extends TestCase {
    private WpdbConnection $db; private OrgScope $scope; private string $prefix; private array $f; public array $diag = [];
    private const NOW = '2030-01-02 03:04:05';

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb); $this->prefix = $wpdb->prefix . 'uop_';
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_caps_version'] as $key) delete_option($key);
        Installer::runner()->run();
        CapabilityRegistry::install();
        $this->scope = new OrgScope((int)get_option('uop_default_organization_id'));
        $people = new PersonRepository($this->db,$this->prefix); $relations = new RelationshipRepository($this->db,$this->prefix);
        $delegations = new DelegationRepository($this->db,$this->prefix); $assignments = new AssignmentRepository($this->db,$this->prefix);
        // Production resolver: real WordPress capabilities, exactly as IdentityModule wires it.
        $policy = new PolicyService($people,$delegations,$assignments, static fn(int $u, string $c): bool => user_can($u,$c));
        $tx = new TransactionManager($this->db, static function (int $d): void {}, function (\Throwable $e): void { $this->diag[] = get_class($e); });
        $audit = new AuditWriter($this->db,$this->prefix); $outbox = new OutboxRepository($this->db,$this->prefix); $pub = new PostCommitPublisher($tx);
        $this->f = compact('people','relations','delegations','assignments','policy','tx','audit','outbox','pub');
        $this->f['persons'] = new PersonService($people,$policy,$tx,$audit,$outbox,$pub);
        $this->f['links'] = new AccountLinkService($people,$policy,$tx,$audit,$outbox,$pub);
        $this->f['deleg'] = new DelegationService($people,$relations,$delegations,$this->db,$policy,$tx,$audit,$outbox,$pub);
        $this->f['assign'] = new AssignmentService($assignments,$this->db,$policy,$tx,$audit,$outbox);
    }
    private function user(string $role): int {
        $id = wp_create_user('e3b_' . bin2hex(random_bytes(5)), wp_generate_password(20), bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id); (new \WP_User($id))->set_role($role); return $id;
    }
    private function n(string $table, string $where, array $args = []): int {
        return (int) $this->db->rows('SELECT COUNT(id) AS c FROM %i WHERE ' . $where, array_merge([$this->prefix . $table], $args))[0]['c'];
    }
    private function person(int $admin, string $name = 'Child'): array {
        $id = $this->f['persons']->create(new Actor($admin), $this->scope, $name, 'family@example.invalid', self::NOW, CorrelationId::generate());
        return [$id, (int) $this->f['people']->find($this->scope, $id)['id']];
    }

    /** CONTROL: real role bundles + assignments + expiry windows evaluated by the real SQL. */
    public function test_I1_control_roles_assignment_and_expiry(): void {
        $admin = $this->user('administrator'); $staff = $this->user('uop_staff'); $guardian = $this->user('uop_participant');
        [$child, $child_id] = $this->person($admin); $obj = new PolicyObject($this->scope->id,'person',$child_id);
        self::assertSame('DENY_OBJECT_SCOPE', $this->f['policy']->can(new Actor($staff),'person.view',$obj)->reason, 'capability without assignment');
        $this->f['assign']->grant(new Actor($admin),$this->scope,$staff,'staff','organization',0,'personal',self::NOW,CorrelationId::generate());
        self::assertTrue($this->f['policy']->can(new Actor($staff),'person.view',$obj)->allowed);
        $this->db->execute('UPDATE %i SET valid_to = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE user_id = %d', [$this->prefix.'actor_assignments',$staff]);
        self::assertFalse($this->f['policy']->can(new Actor($staff),'person.view',$obj)->allowed, 'expired assignment');
        $this->db->execute('UPDATE %i SET valid_to = NULL, valid_from = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE user_id = %d', [$this->prefix.'actor_assignments',$staff]);
        self::assertFalse($this->f['policy']->can(new Actor($staff),'person.view',$obj)->allowed, 'not yet valid assignment');
        $this->f['deleg']->grant(new Actor($admin),$this->scope,$guardian,$child,'profile_view','organization',0,null,self::NOW,CorrelationId::generate());
        self::assertSame('ALLOW_DELEGATION', $this->f['policy']->can(new Actor($guardian),'person.view',$obj)->reason);
        self::assertFalse($this->f['policy']->can(new Actor($guardian),'person.edit',$obj)->allowed);
        $this->db->execute('UPDATE %i SET valid_to = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE actor_user_id = %d', [$this->prefix.'delegations',$guardian]);
        self::assertFalse($this->f['policy']->can(new Actor($guardian),'person.view',$obj)->allowed, 'expired delegation');
        self::assertFalse((new \ReflectionMethod(DelegationService::class,'grant'))->getNumberOfParameters() > 10, 'CONTROL: no validity parameter exists');
    }

    public function test_I2_org_manager_self_delegation_must_not_lift_ceiling(): void {
        $admin = $this->user('administrator'); $mgr = $this->user('uop_org_manager');
        [$child, $child_id] = $this->person($admin); $obj = new PolicyObject($this->scope->id,'person',$child_id);
        $this->f['assign']->grant(new Actor($admin),$this->scope,$mgr,'org_manager','organization',0,'personal',self::NOW,CorrelationId::generate());
        $allergy = new FieldDefinition('allergy','medical',true,true,true,true);
        self::assertSame('DENY_FIELD', $this->f['policy']->can(new Actor($mgr),'person.view',$obj,$allergy)->reason, 'CONTROL: ceiling personal hides medical');
        $this->f['deleg']->grant(new Actor($mgr),$this->scope,$mgr,$child,'profile_view','organization',0,null,self::NOW,CorrelationId::generate());
        self::assertFalse($this->f['policy']->can(new Actor($mgr),'person.view',$obj,$allergy)->allowed, 'manager granted himself a delegation and now reads medical data');
    }

    public function test_I3_archived_organization_rejects_mutations(): void {
        $admin = $this->user('administrator'); $mgr = $this->user('uop_org_manager');
        $this->f['assign']->grant(new Actor($admin),$this->scope,$mgr,'org_manager','organization',0,'personal',self::NOW,CorrelationId::generate());
        $this->db->execute("UPDATE %i SET status = 'archived', archived_at = UTC_TIMESTAMP() WHERE id = %d", [$this->prefix.'organizations',$this->scope->id]);
        try { $this->f['persons']->create(new Actor($mgr),$this->scope,'Late Person',null,self::NOW,CorrelationId::generate()); $created = true; } catch (\RuntimeException) { $created = false; }
        self::assertFalse($created, 'person created inside an archived organization');
    }

    public function test_I4_deleting_user_with_only_grants_leaves_audit_trail(): void {
        $admin = $this->user('administrator'); $guardian = $this->user('uop_participant');
        [$child] = $this->person($admin);
        $this->f['deleg']->grant(new Actor($admin),$this->scope,$guardian,$child,'registration_manage','organization',0,null,self::NOW,CorrelationId::generate());
        $this->f['assign']->grant(new Actor($admin),$this->scope,$guardian,'viewer','organization',0,'personal',self::NOW,CorrelationId::generate());
        $before = $this->n('audit_log','organization_id = %d',[$this->scope->id]);
        (new AccountDeletionListener($this->db,$this->prefix,$this->f['people'],$this->f['delegations'],$this->f['assignments'],$this->f['tx'],$this->f['audit'],$this->f['outbox'],$this->f['pub']))->handle($guardian);
        self::assertSame(0, $this->n('delegations',"actor_user_id = %d AND status = 'active'",[$guardian]), 'CONTROL: revoked');
        self::assertSame(0, $this->n('actor_assignments',"user_id = %d AND status = 'active'",[$guardian]), 'CONTROL: revoked');
        self::assertGreaterThan($before, $this->n('audit_log','organization_id = %d',[$this->scope->id]), 'grants were revoked without any audit record');
    }

    /** CONTROL: uniqueness per organization, same e-mail never links, failed link leaves no audit. */
    public function test_I5_control_link_uniqueness_and_no_email_matching(): void {
        $admin = $this->user('administrator'); $u = $this->user('uop_participant');
        $wp_user = get_user_by('id',$u);
        $a = $this->f['persons']->create(new Actor($admin),$this->scope,'A',$wp_user->user_email,self::NOW,CorrelationId::generate());
        $b = $this->f['persons']->create(new Actor($admin),$this->scope,'B',$wp_user->user_email,self::NOW,CorrelationId::generate());
        self::assertNull($this->f['people']->find($this->scope,$a)['wp_user_id'], 'same e-mail must not auto-link');
        self::assertNull($this->f['people']->by_user($this->scope,$u));
        $this->f['links']->link(new Actor($admin),$this->scope,$a,$u,self::NOW,CorrelationId::generate());
        $error = null;
        try { $this->f['links']->link(new Actor($admin),$this->scope,$b,$u,self::NOW,CorrelationId::generate()); } catch (\Throwable $e) { $error = $e; }
        self::assertNotNull($error, 'second person linked to same WP user');
        self::assertNull($this->f['people']->find($this->scope,$b)['wp_user_id']);
        self::assertSame(1, $this->n('audit_log',"action = 'person.account_linked'"));
        self::assertSame(1, $this->n('domain_events',"event_name = 'person.account_linked'"));
        $none = $this->f['persons']->create(new Actor($admin),$this->scope,'NoMail',null,self::NOW,CorrelationId::generate());
        self::assertNull($this->f['people']->find($this->scope,$none)['primary_email'], 'NULL e-mail is persisted as empty string');
    }

    /** CONTROL for M2-09 + M2-07. */
    public function test_I6_control_hook_exception_is_isolated_and_dto_immutable(): void {
        $admin = $this->user('administrator'); $seen = null;
        $bad = static function ($dto) use (&$seen): void { $seen = $dto; throw new \DomainException('third-party failure'); };
        add_action('uop_person_created',$bad);
        try { [$id] = $this->person($admin,'Hooked'); } finally { remove_action('uop_person_created',$bad); }
        self::assertNotNull($this->f['people']->find($this->scope,$id));
        self::assertSame(['DomainException'], $this->diag);
        self::assertSame(1, $this->n('domain_events',"event_name = 'person.created' AND published_at IS NULL"));
        self::assertSame(['event_uuid','event_name','public_id'], array_keys(get_object_vars($seen)));
        try { $seen->public_id = 'x'; self::fail('DTO mutable'); } catch (\Error) { self::assertTrue(true); }
        $rows = $this->db->rows('SELECT action, object_type, data_json, subject_person_id FROM %i ORDER BY id ASC', [$this->prefix.'audit_log']);
        foreach ($rows as $row) { self::assertStringNotContainsString('family@', (string) $row['data_json']); self::assertStringNotContainsString('Hooked', (string) $row['data_json']); }
        $payloads = $this->db->rows('SELECT payload_json FROM %i', [$this->prefix.'domain_events']);
        foreach ($payloads as $row) { self::assertStringNotContainsString('family@', (string) $row['payload_json']); self::assertStringNotContainsString('Hooked', (string) $row['payload_json']); }
    }

    /** CONTROL for M2-08 retry accounting; documents the dead-letter behaviour. */
    public function test_I7_control_consume_retry_and_dead_letter(): void {
        $admin = $this->user('administrator'); $this->person($admin);
        $event = $this->db->rows('SELECT event_uuid FROM %i ORDER BY id ASC LIMIT 1', [$this->prefix.'domain_events'])[0];
        $uuid = PublicId::from_binary($event['event_uuid'])->to_string(); $calls = 0;
        $bad = static function () use (&$calls): void { ++$calls; throw new \RuntimeException('consumer down'); };
        add_action('uop_domain_event',$bad);
        $dispatcher = new OutboxDispatcher($this->db,$this->f['outbox'],$this->prefix, static function (): void {});
        try { for ($i = 0; $i < 7; ++$i) $dispatcher->consume($this->scope->id,$uuid); } finally { remove_action('uop_domain_event',$bad); }
        $row = $this->db->rows('SELECT attempts, published_at, last_error FROM %i WHERE event_uuid = %s', [$this->prefix.'domain_events',$event['event_uuid']])[0];
        self::assertSame(5, $calls); self::assertSame('5', (string) $row['attempts']); self::assertNull($row['published_at']); self::assertSame('RuntimeException', $row['last_error']);
        $queued = 0; (new OutboxDispatcher($this->db,$this->f['outbox'],$this->prefix, static function () use (&$queued): void { ++$queued; }))->sweep();
        self::assertSame(0, $queued, 'exhausted event is silently parked');
    }

    public function test_I8_assignment_audit_identifies_target(): void {
        $admin = $this->user('administrator'); $staff = $this->user('uop_staff');
        $this->f['assign']->grant(new Actor($admin),$this->scope,$staff,'staff','organization',0,'personal',self::NOW,CorrelationId::generate());
        $row = $this->db->rows("SELECT object_type, object_id, data_json FROM %i WHERE action = 'assignment.granted'", [$this->prefix.'audit_log'])[0];
        self::assertSame('assignment', $row['object_type'], 'audit row points at the organization, not at the assignment/grantee: ' . wp_json_encode($row));
    }
}
