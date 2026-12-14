<?php
namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Identity\{AccountDeletionListener, AccountLinkService, AssignmentService, DelegationService, PersonService};
use UOP\Application\Policy\{Actor, CapabilityRegistry, FieldDefinition, PolicyObject, PolicyService, ProjectionService};
use UOP\Core\{Bootstrap, CorrelationId, PublicId, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, DelegationRepository, Installer, OutboxRepository, PersonRepository, RelationshipRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\OutboxDispatcher;

/** Disposable adversarial proofs (reviewer e3c). Each test asserts the SUSPECTED WEAKNESS, so green = reproduced. */
final class E3cProofTest extends TestCase {
    private WpdbConnection $db;
    private OrgScope $scope;
    private string $prefix;
    private string $now = '2030-01-02 03:04:05';

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $wpdb->query('DROP TABLE IF EXISTS `' . $this->prefix . 'zz_backup`');
        $manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($manifest->tables()) as $table) {
            $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        }
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_caps_version'] as $key) delete_option($key);
        Installer::runner()->run();
        CapabilityRegistry::install();
        $this->scope = new OrgScope((int)get_option('uop_default_organization_id'));
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }

    private function user(string $role): int {
        $id = wp_create_user('e3c_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'e3c_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        (new \WP_User($id))->set_role($role);
        return $id;
    }

    private function fixture(): array {
        $people = new PersonRepository($this->db, $this->prefix);
        $relations = new RelationshipRepository($this->db, $this->prefix);
        $delegations = new DelegationRepository($this->db, $this->prefix);
        $assignments = new AssignmentRepository($this->db, $this->prefix);
        // Production wiring: real WordPress capability resolution.
        $policy = new PolicyService($people, $delegations, $assignments, static fn(int $user_id, string $cap): bool => user_can($user_id, $cap));
        $tx = new TransactionManager($this->db, static function (int $delay): void {}, static function (\Throwable $e): void {});
        $audit = new AuditWriter($this->db,$this->prefix);
        $outbox = new OutboxRepository($this->db,$this->prefix);
        $pub = new PostCommitPublisher($tx);
        $persons = new PersonService($people,$policy,$tx,$audit,$outbox,$pub);
        $deleg = new DelegationService($people,$relations,$delegations,$this->db,$policy,$tx,$audit,$outbox,$pub);
        $link = new AccountLinkService($people,$policy,$tx,$audit,$outbox,$pub);
        $assign = new AssignmentService($assignments,$this->db,$policy,$tx,$audit,$outbox);
        return compact('people','relations','delegations','assignments','policy','tx','audit','outbox','pub','persons','deleg','link','assign');
    }

    private function org(string $slug, string $status): OrgScope {
        $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s)',
            [$this->prefix . 'organizations', PublicId::generate()->to_binary(), $slug, $slug, $status, $this->now, $this->now]);
        return new OrgScope((int)$this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', $slug])[0]['id']);
    }

    /** P1: org manager below the medical ceiling escalates through a self-granted delegation / self-link. */
    public function test_p1_manager_bypasses_sensitivity_ceiling_by_self_delegation_and_self_link(): void {
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $mgr_id = $this->user('uop_org_manager');
        // Also strip the defense-in-depth capability from this one manager.
        (new \WP_User($mgr_id))->add_cap('uop_view_sensitive_data', false);
        (new \WP_User($mgr_id))->add_cap('uop_edit_sensitive_data', false);
        $mgr = new Actor($mgr_id);
        $f['assign']->grant($admin,$this->scope,$mgr_id,'org_manager','organization',0,'internal',$this->now,CorrelationId::generate());
        $child = $f['persons']->create($admin,$this->scope,'Child A',null,$this->now,CorrelationId::generate());
        $child2 = $f['persons']->create($admin,$this->scope,'Child B',null,$this->now,CorrelationId::generate());
        $row = $f['people']->find($this->scope,$child); $row2 = $f['people']->find($this->scope,$child2);
        $obj = new PolicyObject($this->scope->id,'person',(int)$row['id']);
        $obj2 = new PolicyObject($this->scope->id,'person',(int)$row2['id']);
        $allergy = new FieldDefinition('allergy','medical',true,true,true,true); // the spec's own example field
        self::assertFalse(user_can($mgr_id,'uop_view_sensitive_data'));
        self::assertSame('DENY_FIELD',$f['policy']->can($mgr,'person.view',$obj,$allergy)->reason,'baseline: ceiling=internal hides medical');
        self::assertSame('DENY_FIELD',$f['policy']->can($mgr,'person.edit',$obj,$allergy)->reason);
        // Escalation 1: delegation to oneself, no relationship evidence, no second person involved.
        $f['deleg']->grant($mgr,$this->scope,$mgr_id,$child,'profile_view','organization',0,null,$this->now,CorrelationId::generate());
        $f['deleg']->grant($mgr,$this->scope,$mgr_id,$child,'profile_edit','organization',0,null,$this->now,CorrelationId::generate());
        self::assertSame('ALLOW_DELEGATION',$f['policy']->can($mgr,'person.view',$obj,$allergy)->reason);
        self::assertSame('ALLOW_DELEGATION',$f['policy']->can($mgr,'person.edit',$obj,$allergy)->reason);
        $view = (new ProjectionService($f['policy']))->project($mgr,'person.view',$obj,$child,['allergy'=>$allergy],['allergy'=>'SYNTHETIC-PEANUT']);
        self::assertSame('SYNTHETIC-PEANUT',$view['fields']['allergy']);
        // Escalation 2: link own WP account to another (unlinked) person -> "self".
        self::assertSame('DENY_FIELD',$f['policy']->can($mgr,'person.view',$obj2,$allergy)->reason);
        $f['link']->link($mgr,$this->scope,$child2,$mgr_id,$this->now,CorrelationId::generate());
        self::assertSame('ALLOW_SELF',$f['policy']->can($mgr,'person.view',$obj2,$allergy)->reason);
        self::assertSame('ALLOW_SELF',$f['policy']->can($mgr,'person.edit',$obj2,$allergy)->reason);
    }

    /** P2: organization status / existence is never part of the decision. */
    public function test_p2_archived_and_nonexistent_organizations_stay_writable(): void {
        $f = $this->fixture();
        $closed = $this->org('closed-org','archived');
        $staff_id = $this->user('uop_staff');
        $f['assignments']->grant($closed,$staff_id,'staff','organization',0,'personal',$this->now);
        $staff = new Actor($staff_id);
        $pid = $f['persons']->create($staff,$closed,'Created In Archived Org',null,$this->now,CorrelationId::generate());
        $row = $f['people']->find($closed,$pid);
        self::assertNotNull($row,'person was created in an ARCHIVED organization');
        self::assertTrue($f['policy']->can($staff,'person.view',new PolicyObject($closed->id,'person',(int)$row['id']))->allowed);
        // Its outbox event is never delivered (sweep skips non-active organizations) -> silently lost.
        $queued = [];
        (new OutboxDispatcher($this->db,$f['outbox'],$this->prefix, static function (int $o, string $u) use (&$queued): void { $queued[] = $o; }))->sweep();
        self::assertNotContains($closed->id,$queued);
        self::assertCount(1,$this->db->rows('SELECT id FROM %i WHERE organization_id = %d AND published_at IS NULL',[$this->prefix.'domain_events',$closed->id]));
        // Site admin: any positive integer is accepted as a tenant, even one that does not exist.
        $admin = new Actor($this->user('administrator'));
        $ghost = new OrgScope(987654);
        $gid = $f['persons']->create($admin,$ghost,'Ghost Tenant Person',null,$this->now,CorrelationId::generate());
        self::assertNotNull($f['people']->find($ghost,$gid));
        self::assertSame([],$this->db->rows('SELECT id FROM %i WHERE id = %d',[$this->prefix.'organizations',987654]));
    }

    /** P3: sensitive-data capability is taken from the site-wide WP role, not from the assignment's role bundle. */
    public function test_p3_viewer_assignment_reads_medical_with_foreign_capability(): void {
        $f = $this->fixture();
        $org_b = $this->org('org-b','active');
        $user_id = $this->user('uop_org_manager'); // WP role bundle, intended for some other organization
        $f['assignments']->grant($org_b,$user_id,'viewer','organization',0,'medical',$this->now);
        $allergy = new FieldDefinition('allergy','medical',false,false,false,false);
        self::assertNotContains('uop_view_sensitive_data', CapabilityRegistry::roles()['viewer']);
        self::assertTrue($f['policy']->can(new Actor($user_id),'person.view',new PolicyObject($org_b->id,'person',1),$allergy)->allowed);
    }

    /** P4: audit metadata allowlist only inspects strings; nested values are written verbatim. */
    public function test_p4_audit_metadata_accepts_nested_private_payload(): void {
        $f = $this->fixture();
        $object = new PolicyObject($this->scope->id,'organization',$this->scope->id);
        $f['audit']->append($this->scope,new Actor(0),'test.metadata',$object,'success',CorrelationId::generate(),null,
            ['status'=>['diagnosis'=>'SYNTHETIC asthma; <script>','email'=>'kid@example.invalid']]);
        $rows = $this->db->rows('SELECT data_json FROM %i WHERE action = %s',[$this->prefix.'audit_log','test.metadata']);
        self::assertStringContainsString('SYNTHETIC asthma',(string)$rows[0]['data_json']);
        self::assertStringContainsString('kid@example.invalid',(string)$rows[0]['data_json']);
    }

    /** P5: account deletion revokes grants without audit/outbox evidence; missed deletions leave live grants. */
    public function test_p5_account_deletion_gaps(): void {
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $child = $f['persons']->create($admin,$this->scope,'Child',null,$this->now,CorrelationId::generate());
        $row = $f['people']->find($this->scope,$child);
        $obj = new PolicyObject($this->scope->id,'person',(int)$row['id']);
        $listener = new AccountDeletionListener($this->db,$this->prefix,$f['people'],$f['delegations'],$f['assignments'],$f['tx'],$f['audit'],$f['outbox'],$f['pub']);
        // (a) guardian account without an own person record.
        $guardian = $this->user('subscriber');
        $f['deleg']->grant($admin,$this->scope,$guardian,$child,'profile_edit','organization',0,null,$this->now,CorrelationId::generate());
        $f['assign']->grant($admin,$this->scope,$guardian,'viewer','organization',0,'personal',$this->now,CorrelationId::generate());
        $audit_before = (int)$this->db->rows('SELECT COUNT(*) AS c FROM %i',[$this->prefix.'audit_log'])[0]['c'];
        $events_before = (int)$this->db->rows('SELECT COUNT(*) AS c FROM %i',[$this->prefix.'domain_events'])[0]['c'];
        $listener->handle($guardian);
        self::assertSame('revoked',$this->db->rows('SELECT status FROM %i WHERE actor_user_id = %d',[$this->prefix.'delegations',$guardian])[0]['status']);
        self::assertSame('revoked',$this->db->rows('SELECT status FROM %i WHERE user_id = %d',[$this->prefix.'actor_assignments',$guardian])[0]['status']);
        self::assertSame($audit_before,(int)$this->db->rows('SELECT COUNT(*) AS c FROM %i',[$this->prefix.'audit_log'])[0]['c'],'no audit record for the revocations');
        self::assertSame($events_before,(int)$this->db->rows('SELECT COUNT(*) AS c FROM %i',[$this->prefix.'domain_events'])[0]['c'],'no outbox event for the revocations');
        // (b) user deleted while the listener is not registered (plugin inactive, env gate failed, migration incomplete/locked).
        $other = $this->user('subscriber');
        $f['deleg']->grant($admin,$this->scope,$other,$child,'profile_edit','organization',0,null,$this->now,CorrelationId::generate());
        remove_all_actions('deleted_user'); // precondition: UOP kernel did not boot in the deleting request
        self::assertTrue(wp_delete_user($other));
        self::assertFalse(get_user_by('id',$other));
        self::assertTrue($f['policy']->can(new Actor($other),'person.edit',$obj)->allowed,'grant of a deleted account is still live');
        // A later account that receives the same numeric ID (import/restore) inherits the child.
        global $wpdb;
        $wpdb->insert($wpdb->users,['ID'=>$other,'user_login'=>'e3c_reused_' . $other,'user_pass'=>'!','user_email'=>'reuse' . $other . '@example.invalid','user_registered'=>'2030-01-01 00:00:00']);
        clean_user_cache($other);
        self::assertSame('e3c_reused_' . $other, get_user_by('id',$other)->user_login);
        self::assertSame('ALLOW_DELEGATION',$f['policy']->can(new Actor($other),'person.edit',$obj,new FieldDefinition('allergy','medical',true,true,true,true))->reason);
    }

    /** P6: re-grant silently makes a time-limited delegation permanent and keeps stale relationship evidence. */
    public function test_p6_regrant_resets_validity_and_keeps_old_evidence(): void {
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $parent = $f['persons']->create($admin,$this->scope,'Parent',null,$this->now,CorrelationId::generate());
        $child = $f['persons']->create($admin,$this->scope,'Child',null,$this->now,CorrelationId::generate());
        $guardian = $this->user('subscriber');
        $f['link']->link($admin,$this->scope,$parent,$guardian,$this->now,CorrelationId::generate());
        $rel = PublicId::generate();
        $f['relations']->create($this->scope,$rel,(int)$f['people']->find($this->scope,$parent)['id'],(int)$f['people']->find($this->scope,$child)['id'],'guardian_of',$this->now);
        $grant = $f['deleg']->grant($admin,$this->scope,$guardian,$child,'registration_manage','organization',0,$rel,$this->now,CorrelationId::generate());
        $this->db->execute('UPDATE %i SET valid_to = %s WHERE public_id = %s',[$this->prefix.'delegations','2000-01-01 00:00:00',$grant->to_binary()]);
        $this->db->execute("UPDATE %i SET status = 'ended' WHERE public_id = %s",[$this->prefix.'relationships',$rel->to_binary()]);
        $again = $f['deleg']->grant($admin,$this->scope,$guardian,$child,'registration_manage','organization',0,null,$this->now,CorrelationId::generate());
        self::assertSame($grant->to_string(),$again->to_string());
        $d = $this->db->rows('SELECT valid_to, relationship_id, status FROM %i WHERE public_id = %s',[$this->prefix.'delegations',$grant->to_binary()])[0];
        self::assertNull($d['valid_to'],'expiry was wiped');
        self::assertNotNull($d['relationship_id'],'evidence of an ENDED relationship is still attached although none was supplied');
    }

    /** P7: persistent migration failure is retried by every request, without any capability or rate limit. */
    public function test_p7_every_boot_reruns_failed_migration(): void {
        global $wpdb;
        $wpdb->query('CREATE TABLE `' . $this->prefix . 'zz_backup` (id INT) ENGINE=InnoDB');
        foreach (['uop_db_version','uop_data_version'] as $key) $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s",$key));
        Bootstrap::deactivate();
        $costs = [];
        for ($i = 0; $i < 3; ++$i) {
            $before = $wpdb->num_queries;
            Bootstrap::boot();
            $costs[] = $wpdb->num_queries - $before;
        }
        $wpdb->query('DROP TABLE `' . $this->prefix . 'zz_backup`');
        fwrite(STDERR, "\n[P7] queries per failed boot: " . implode(',', $costs) . ' status=' . wp_json_encode(get_option('uop_migration_status')) . "\n");
        self::assertSame('failed',get_option('uop_migration_status')['status']);
        self::assertGreaterThan(100,min($costs));
    }

    /** P8: one throwing consumer -> duplicates for the others, then the event is abandoned without any signal. */
    public function test_p8_poison_event_is_silently_abandoned(): void {
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $f['persons']->create($admin,$this->scope,'Person',null,$this->now,CorrelationId::generate());
        $event = $this->db->rows('SELECT event_uuid FROM %i ORDER BY id DESC LIMIT 1',[$this->prefix.'domain_events'])[0];
        $uuid = PublicId::from_binary($event['event_uuid'])->to_string();
        $good = 0;
        $ok = static function () use (&$good): void { ++$good; };
        $bad = static function (): void { throw new \RuntimeException('consumer bug'); };
        add_action('uop_domain_event',$ok,5); add_action('uop_domain_event',$bad,10);
        $dispatcher = new OutboxDispatcher($this->db,$f['outbox'],$this->prefix);
        try { for ($i = 0; $i < 8; ++$i) $dispatcher->consume($this->scope->id,$uuid); }
        finally { remove_action('uop_domain_event',$ok,5); remove_action('uop_domain_event',$bad,10); }
        self::assertSame(5,$good,'healthy consumer received the same event five times');
        $row = $this->db->rows('SELECT attempts, published_at, last_error FROM %i WHERE event_uuid = %s',[$this->prefix.'domain_events',$event['event_uuid']])[0];
        self::assertSame('5',(string)$row['attempts']); self::assertNull($row['published_at']);
        self::assertSame([],$f['outbox']->pending($this->scope),'abandoned: no sweep will ever pick it up again');
        self::assertFalse(get_option('uop_post_commit_error'),'and nothing is surfaced to operators');
        fwrite(STDERR, "\n[P8] doing_action after swallowed exception: " . var_export(doing_action('uop_domain_event'), true) . "\n");
    }

    /** P9: policy trusts caller-supplied object attributes; an archived subject stays reachable for delegates. */
    public function test_p9_delegate_keeps_access_to_archived_subject(): void {
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $child = $f['persons']->create($admin,$this->scope,'Child',null,$this->now,CorrelationId::generate());
        $row = $f['people']->find($this->scope,$child);
        $guardian = $this->user('subscriber');
        $f['deleg']->grant($admin,$this->scope,$guardian,$child,'profile_edit','organization',0,null,$this->now,CorrelationId::generate());
        $this->db->execute("UPDATE %i SET status = 'archived', archived_at = %s WHERE id = %d",[$this->prefix.'persons',$this->now,(int)$row['id']]);
        // Same construction as every service in src/ uses (no service ever passes archived: true).
        self::assertTrue($f['policy']->can(new Actor($guardian),'person.edit',new PolicyObject($this->scope->id,'person',(int)$row['id']))->allowed);
    }

    /** P7b: cost of the gate on a completely healthy site, paid by every request including anonymous front-end hits. */
    public function test_p7b_healthy_boot_query_cost(): void {
        global $wpdb;
        Bootstrap::deactivate();
        $before = $wpdb->num_queries;
        Bootstrap::boot();
        fwrite(STDERR, "\n[P7b] uncached queries for one healthy boot: " . ($wpdb->num_queries - $before) . "\n");
        Bootstrap::deactivate();
        self::assertGreaterThan(5, $wpdb->num_queries - $before);
    }

    /** P10: TransactionManager silently commits a transaction that another component had open on the shared wpdb session. */
    public function test_p10_foreign_open_transaction_is_implicitly_committed(): void {
        global $wpdb;
        $f = $this->fixture();
        $admin = new Actor($this->user('administrator'));
        $wpdb->query('START TRANSACTION');
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", 'e3c_foreign_tx_marker', 'must-roll-back'));
        $f['persons']->create($admin,$this->scope,'Inside Foreign Tx',null,$this->now,CorrelationId::generate());
        $wpdb->query('ROLLBACK'); // the other component decides to abort
        $left = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'e3c_foreign_tx_marker'));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", 'e3c_foreign_tx_marker'));
        self::assertSame('must-roll-back', $left, 'outer writes survived their own ROLLBACK');
    }

    /** P11: after one transparent WordPress reconnect the long-lived adapter (container singleton) is dead for the rest of the process. */
    public function test_p11_shared_connection_never_recovers_after_wordpress_reconnect(): void {
        $session = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $conn = new WpdbConnection($session); // IdentityModule keeps exactly one such instance per process
        $outbox = new OutboxRepository($conn, $this->prefix);
        self::assertSame([], $outbox->pending($this->scope));
        $id = (int) $conn->rows('SELECT CONNECTION_ID() AS id')[0]['id'];
        $this->db->execute('KILL CONNECTION %d', [$id]); // stands in for wait_timeout / proxy idle cut in a long queue-runner
        $session->suppress_errors(true);
        $level = error_reporting(E_ALL & ~E_WARNING);
        try { $session->get_var('SELECT 1'); } finally { error_reporting($level); }
        self::assertSame('1', (string) $session->get_var('SELECT 1'), 'WordPress itself reconnected and is healthy');
        $failures = 0;
        for ($i = 0; $i < 3; ++$i) {
            try { $outbox->pending($this->scope); } catch (\UOP\Infrastructure\Database\DatabaseException $e) { self::assertSame(2006, $e->getCode()); ++$failures; }
        }
        $session->close();
        self::assertSame(3, $failures, 'no transaction or lock was open, yet the adapter refuses forever');
    }
}
