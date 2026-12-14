<?php
namespace UOP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use UOP\Application\Policy\{Actor, CapabilityRegistry, FieldDefinition, PolicyService, PolicyObject};
use UOP\Infrastructure\Database\{AssignmentRepository, DelegationRepository, PersonRepository};

require_once __DIR__ . '/PolicyTest.php';

/** Reviewer probes (E3b). Each test asserts the behaviour the SPEC demands; a failure = reproduced defect. */
final class E3bPolicyProbeTest extends TestCase {
    private function policy(PolicyFixtureConnection $db, array $caps): PolicyService {
        return new PolicyService(new PersonRepository($db,'wp_uop_'), new DelegationRepository($db,'wp_uop_'), new AssignmentRepository($db,'wp_uop_'),
            static fn(int $a, string $c): bool => in_array($c, $caps[$a] ?? [], true));
    }
    private function assign(PolicyFixtureConnection $db, int $user, string $role, string $type='organization', int $id=0, string $ceiling='personal', int $org=1): void {
        $db->assignments[] = ['organization_id'=>$org,'user_id'=>$user,'role_key'=>$role,'scope_type'=>$type,'scope_id'=>$id,'sensitivity_ceiling'=>$ceiling,'status'=>'active'];
    }

    public function test_P1_viewer_must_not_cancel_or_create_registrations(): void {
        $db = new PolicyFixtureConnection();
        $this->assign($db, 20, 'viewer');
        $policy = $this->policy($db, [20 => CapabilityRegistry::roles()['viewer']]);
        $reg = new PolicyObject(1, 'registration', 500, 40, 10);
        self::assertTrue($policy->can(new Actor(20), 'registration.view', $reg)->allowed);
        self::assertFalse($policy->can(new Actor(20), 'registration.cancel', $reg)->allowed, 'read-only Viewer can cancel foreign registration');
        self::assertFalse($policy->can(new Actor(20), 'registration.create', $reg)->allowed, 'read-only Viewer can create registration for foreign person');
    }

    public function test_P2_event_assignment_reports_event_reason_code(): void {
        $db = new PolicyFixtureConnection();
        $this->assign($db, 21, 'event_manager', 'event', 10);
        $policy = $this->policy($db, [21 => CapabilityRegistry::roles()['event_manager']]);
        self::assertSame('ALLOW_EVENT_ASSIGNMENT', $policy->can(new Actor(21), 'registration.view', new PolicyObject(1,'registration',500,40,10))->reason);
    }

    public function test_P3_manager_cannot_lift_own_sensitivity_ceiling_by_self_delegation(): void {
        $db = new PolicyFixtureConnection();
        $this->assign($db, 22, 'org_manager', 'organization', 0, 'personal');
        $policy = $this->policy($db, [22 => array_values(array_diff(CapabilityRegistry::roles()['org_manager'], ['uop_view_sensitive_data','uop_edit_sensitive_data']))]);
        $child = new PolicyObject(1, 'person', 40);
        $allergy = new FieldDefinition('allergy','medical',true,true,true,true);
        self::assertSame('DENY_FIELD', $policy->can(new Actor(22), 'person.view', $child, $allergy)->reason, 'baseline: ceiling works');
        // The manager holds uop_manage_delegations and grants a delegation to his own account (DelegationService::grant has no guard).
        self::assertTrue($policy->can(new Actor(22), 'delegation.manage', $child)->allowed);
        $db->delegations[] = ['organization_id'=>1,'actor_user_id'=>22,'subject_person_id'=>40,'permission_set'=>'profile_view','scope_type'=>'organization','scope_id'=>0,'status'=>'active'];
        self::assertFalse($policy->can(new Actor(22), 'person.view', $child, $allergy)->allowed, 'self-delegation bypasses ceiling and uop_view_sensitive_data');
    }

    public function test_P4_delegate_mode_must_not_shadow_valid_staff_access(): void {
        $db = new PolicyFixtureConnection();
        $this->assign($db, 23, 'staff', 'organization', 0, 'personal');
        $policy = $this->policy($db, [23 => CapabilityRegistry::roles()['staff']]);
        $child = new PolicyObject(1, 'person', 40);
        $note = new FieldDefinition('internal_note','internal',false,false,false,false);
        self::assertTrue($policy->can(new Actor(23), 'person.view', $child, $note)->allowed, 'baseline: staff sees internal field');
        $db->delegations[] = ['organization_id'=>1,'actor_user_id'=>23,'subject_person_id'=>40,'permission_set'=>'profile_view','scope_type'=>'organization','scope_id'=>0,'status'=>'active'];
        self::assertTrue($policy->can(new Actor(23), 'person.view', $child, $note)->allowed, 'staff loses staff access once also a delegate');
    }

    public function test_P5_registration_create_field_write_requires_edit_flag(): void {
        $db = new PolicyFixtureConnection();
        $db->delegations[] = ['organization_id'=>1,'actor_user_id'=>24,'subject_person_id'=>40,'permission_set'=>'registration_manage','scope_type'=>'organization','scope_id'=>0,'status'=>'active'];
        $policy = $this->policy($db, []);
        $readonly = new FieldDefinition('membership_no','personal',true,false,true,false);
        self::assertFalse($policy->can(new Actor(24), 'registration.create', new PolicyObject(1,'registration',1,40,10), $readonly)->allowed, 'write action evaluated with *_view flags');
    }

    public function test_P6_reason_codes_for_cross_org_and_missing_delegation(): void {
        $db = new PolicyFixtureConnection();
        $this->assign($db, 25, 'staff');
        $policy = $this->policy($db, [25 => CapabilityRegistry::roles()['staff']]);
        self::assertSame('DENY_ORGANIZATION', $policy->can(new Actor(25), 'person.view', new PolicyObject(2,'person',40))->reason);
    }

    public function test_P7_positive_controls(): void {
        $db = new PolicyFixtureConnection();
        $caps = [];
        foreach (['org_manager'=>30,'event_manager'=>31,'staff'=>32,'viewer'=>33] as $role=>$uid) { $caps[$uid] = CapabilityRegistry::roles()[$role]; }
        $caps[34] = CapabilityRegistry::roles()['staff']; // WP caps but NO assignment
        $this->assign($db, 30, 'org_manager', 'organization', 0, 'medical');
        $this->assign($db, 31, 'event_manager', 'event', 10, 'medical');
        $this->assign($db, 32, 'staff');
        $this->assign($db, 33, 'viewer');
        $policy = $this->policy($db, $caps);
        $p = new PolicyObject(1,'person',40); $pe = new PolicyObject(1,'person',40,null,10); $pb = new PolicyObject(2,'person',40);
        $med = new FieldDefinition('allergy','medical',true,true,true,true);
        self::assertSame('DENY_OBJECT_SCOPE', $policy->can(new Actor(34),'person.view',$p)->reason, 'capability without assignment');
        self::assertFalse($policy->can(new Actor(33),'person.edit',$p)->allowed, 'viewer edit');
        self::assertFalse($policy->can(new Actor(32),'registration.review',new PolicyObject(1,'registration',5,40,10))->allowed, 'staff review');
        self::assertFalse($policy->can(new Actor(32),'export.create',new PolicyObject(1,'organization',1))->allowed, 'staff export');
        self::assertFalse($policy->can(new Actor(31),'person.view',$p)->allowed, 'event manager without event context');
        self::assertTrue($policy->can(new Actor(31),'person.view',$pe)->allowed);
        self::assertFalse($policy->can(new Actor(31),'person.view',new PolicyObject(1,'person',40,null,11))->allowed, 'event B');
        self::assertFalse($policy->can(new Actor(31),'person.view',$pe,$med)->allowed, 'event manager w/o explicit sensitive cap despite medical ceiling');
        self::assertTrue($policy->can(new Actor(30),'person.view',$p,$med)->allowed);
        self::assertFalse($policy->can(new Actor(30),'person.view',$pb)->allowed, 'org B');
        self::assertFalse($policy->can(new Actor(31),'delegation.manage',$pe)->allowed);
        self::assertFalse($policy->can(new Actor(31),'audit.view',new PolicyObject(1,'audit',1,null,10))->allowed);
        self::assertSame('DENY_ARCHIVED', $policy->can(new Actor(30),'person.view',new PolicyObject(1,'person',40,null,null,true))->reason);
        foreach (['person.view','person.edit','registration.view','export.create','audit.view'] as $action) {
            self::assertFalse($policy->can(new Actor(99),$action,$p)->allowed, "participant without link: $action");
        }
    }

    public function test_P8_guardian_with_registration_manage_can_view_the_registration(): void {
        $db = new PolicyFixtureConnection();
        $db->delegations[] = ['organization_id'=>1,'actor_user_id'=>26,'subject_person_id'=>40,'permission_set'=>'registration_manage','scope_type'=>'organization','scope_id'=>0,'status'=>'active'];
        $policy = $this->policy($db, []);
        $reg = new PolicyObject(1,'registration',700,40,10);
        self::assertTrue($policy->can(new Actor(26),'registration.create',$reg)->allowed, 'CONTROL');
        self::assertTrue($policy->can(new Actor(26),'registration.cancel',$reg)->allowed, 'CONTROL');
        self::assertTrue($policy->can(new Actor(26),'registration.view',$reg)->allowed, 'guardian may create/cancel but not view: ' . $policy->can(new Actor(26),'registration.view',$reg)->reason);
    }

    public function test_P9_site_admin_reason_and_unknown_org(): void {
        $db = new PolicyFixtureConnection();
        $policy = $this->policy($db, [1 => ['uop_manage_settings']]);
        $d = $policy->can(new Actor(1),'audit.view',new PolicyObject(987654,'audit',1));
        self::assertFalse($d->allowed && 'ALLOW_ORG_ASSIGNMENT' === $d->reason, 'site admin w/o assignment, w/o uop_view_audit, non-existent org => ' . $d->reason);
    }
}
