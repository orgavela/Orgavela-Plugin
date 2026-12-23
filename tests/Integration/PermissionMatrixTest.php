<?php
namespace UOP\Tests\Integration;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use UOP\Application\{AccessDeniedException, ConflictException};
use UOP\Application\Consent\ConsentService;
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\{AccountLinkService, AssignmentService, DelegationService, PersonService, RelationshipService, RepresentationService};
use UOP\Application\Policy\{Actor, CapabilityRegistry, FieldDefinition, PolicyObject, PolicyService, ProjectionService};
use UOP\Application\Profile\ProfileService;
use UOP\Application\Query\{ConsentReadService, EventReadService, FormReadService, PersonReadService, ProfileFieldReadService, ProfileReadService};
use UOP\Core\{Bootstrap, CorrelationId, Kernel, PublicId, SqlTime, SystemClock, ValidityWindow};
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{EventRepository, FormRepository, Installer, PersonRepository, ProfileValueRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Queue\ActionSchedulerQueue;
use UOP\Infrastructure\WordPress\{ConsentScreen, EventPostType, EventScreen, FieldScreen, FormScreen, PersonScreen};

/**
 * M2-10, F2-05: the permission matrix. Every kind of account against every object, action and field class,
 * on the booted plugin with WordPress roles, a real database and three organizations.
 *
 * Three things must agree for every cell:
 *   1. what the booted plugin decides,
 *   2. what the rules of ADR 315 say, written down a second time in expect() without using the plugin's code,
 *   3. the table in permission-matrix.txt, which people read and review.
 *
 * After an intended change run the tests once with UOP_MATRIX_WRITE=1 and review the diff of the table.
 * A new action, capability, role or service method that takes an actor fails here until the matrix covers it.
 * Synthetic data only.
 */
final class PermissionMatrixTest extends IntegrationTestCase {
    private const FILE = __DIR__ . '/permission-matrix.txt';
    private const E1 = 9101;
    private const E2 = 9102;
    private const EB = 9201;
    private const UNKNOWN_ORGANIZATION = 999999;
    private const UNKNOWN_ACCOUNT = 999998;
    private const UNKNOWN_EVENT = 999997;
    private const OBJECT_WIDTH = 7;
    private const INACTIVE_PEOPLE = ['p3'];

    /** Reason of a decision as one letter: capitals allow, small letters refuse. */
    private const LETTERS = [
        'ALLOW_ORG_ASSIGNMENT' => 'O', 'ALLOW_EVENT_ASSIGNMENT' => 'E', 'ALLOW_SELF' => 'S', 'ALLOW_DELEGATION' => 'D',
        'DENY_CAPABILITY' => 'c', 'DENY_OBJECT_SCOPE' => 'x', 'DENY_DELEGATION' => 'd', 'DENY_UNAUTHENTICATED' => 'u',
        'DENY_ORGANIZATION' => 'o', 'DENY_ARCHIVED' => 'a', 'DENY_FIELD' => 'f',
    ];
    private const LEGEND = [
        'O' => 'allowed: responsibility for the whole organization (or administrator of the website)',
        'E' => 'allowed: responsibility for this event',
        'S' => 'allowed: the person themselves',
        'D' => 'allowed: delegation',
        'c' => 'refused: the WordPress right for this action is missing',
        'x' => 'refused: the object is out of reach, does not exist there or contradicts what is stored',
        'd' => 'refused: neither the person nor a delegate, and no right',
        'u' => 'refused: not logged in or the account does not exist',
        'o' => 'refused: unknown organization',
        'a' => 'refused: archived, only reading and withdrawing remain',
        'f' => 'refused: this field',
    ];

    /**
     * ADR 315 no. 2: action => [right, changes data, concerns a person, delegations that allow it].
     */
    private const RULES = [
        'person.create'       => ['uop_edit_people', true, false, []],
        'person.view'         => ['uop_view_people', false, true, ['profile_view', 'profile_edit', 'registration_manage']],
        'person.edit'         => ['uop_edit_people', true, true, ['profile_edit']],
        'person.link'         => ['uop_manage_organization', true, false, []],
        'organization.manage' => ['uop_manage_organization', true, false, []],
        'delegation.manage'   => ['uop_manage_delegations', true, false, []],
        'delegation.revoke'   => ['uop_manage_delegations', true, false, []],
        'event.manage'        => ['uop_manage_events', true, false, []],
        'form.manage'         => ['uop_manage_forms', true, false, []],
        'registration.create' => ['uop_edit_registrations', true, true, ['registration_manage']],
        'registration.view'   => ['uop_view_registrations', false, true, ['registration_manage', 'profile_view', 'profile_edit']],
        'registration.cancel' => ['uop_edit_registrations', true, true, ['registration_manage']],
        'registration.review' => ['uop_review_registrations', true, false, []],
        'consent.decide'      => ['uop_record_consents', true, true, ['registration_manage']],
        'consent.withdraw'    => ['uop_record_consents', true, true, ['registration_manage']],
        'capacity.manage'     => ['uop_manage_capacity', true, false, []],
        'communication.send'  => ['uop_send_communications', true, false, []],
        'export.create'       => ['uop_export_data', false, false, []],
        'privacy.manage'      => ['uop_manage_privacy', true, false, []],
        'audit.view'          => ['uop_view_audit', false, false, []],
    ];
    /** ADR 315 no. 8: what remains possible on something archived. */
    private const ARCHIVED = ['person.view', 'registration.view', 'audit.view', 'export.create', 'privacy.manage', 'organization.manage', 'delegation.revoke'];
    private const LEVELS = ['public', 'internal', 'personal', 'sensitive', 'medical'];
    /** Registrations in the test data: person@event. */
    private const REGISTERED = ['p1@' . self::E1];

    private const ALL_RIGHTS = [
        'uop_manage_settings', 'uop_manage_organization', 'uop_view_people', 'uop_edit_people', 'uop_manage_delegations', 'uop_manage_events',
        'uop_manage_forms', 'uop_view_registrations', 'uop_edit_registrations', 'uop_review_registrations', 'uop_manage_capacity',
        'uop_send_communications', 'uop_export_data', 'uop_view_sensitive_data', 'uop_edit_sensitive_data', 'uop_record_consents',
        'uop_manage_privacy', 'uop_view_audit',
    ];
    /** Role matrix of the Phase 2 specification with the two rights of ADR 315 no. 1, by WordPress role. */
    private const ROLE_RIGHTS = [
        'administrator'     => self::ALL_RIGHTS,
        'uop_org_manager'   => ['uop_manage_organization', 'uop_view_people', 'uop_edit_people', 'uop_manage_delegations', 'uop_manage_events', 'uop_manage_forms', 'uop_view_registrations', 'uop_edit_registrations', 'uop_review_registrations', 'uop_manage_capacity', 'uop_send_communications', 'uop_export_data', 'uop_view_sensitive_data', 'uop_edit_sensitive_data', 'uop_record_consents', 'uop_manage_privacy', 'uop_view_audit'],
        'uop_event_manager' => ['uop_view_people', 'uop_edit_people', 'uop_manage_events', 'uop_manage_forms', 'uop_view_registrations', 'uop_edit_registrations', 'uop_review_registrations', 'uop_manage_capacity', 'uop_send_communications', 'uop_export_data'],
        'uop_staff'         => ['uop_view_people', 'uop_edit_people', 'uop_view_registrations', 'uop_edit_registrations'],
        'uop_viewer'        => ['uop_view_people', 'uop_view_registrations'],
        'uop_participant'   => [],
        'editor'            => [],
        'author'            => [],
        'contributor'       => [],
        'subscriber'        => [],
    ];
    private const ROLE_COLUMNS = ['adm' => 'administrator', 'org' => 'uop_org_manager', 'evm' => 'uop_event_manager', 'stf' => 'uop_staff', 'vwr' => 'uop_viewer', 'par' => 'uop_participant', 'edi' => 'editor', 'aut' => 'author', 'con' => 'contributor', 'sub' => 'subscriber'];

    /** Field kinds: class, then what the person and a delegate may see and change. */
    private const FIELDS = [
        'f_public'    => ['class' => 'public',    'subject_view' => true,  'subject_edit' => false, 'delegate_view' => true,  'delegate_edit' => false],
        'f_internal'  => ['class' => 'internal',  'subject_view' => false, 'subject_edit' => false, 'delegate_view' => false, 'delegate_edit' => false],
        'f_personal'  => ['class' => 'personal',  'subject_view' => true,  'subject_edit' => true,  'delegate_view' => true,  'delegate_edit' => true],
        'f_contact'   => ['class' => 'personal',  'subject_view' => true,  'subject_edit' => true,  'delegate_view' => true,  'delegate_edit' => false],
        'f_sensitive' => ['class' => 'sensitive', 'subject_view' => true,  'subject_edit' => true,  'delegate_view' => true,  'delegate_edit' => false],
        'f_medical'   => ['class' => 'medical',   'subject_view' => true,  'subject_edit' => false, 'delegate_view' => false, 'delegate_edit' => false],
        'f_unknown'   => ['class' => 'secret',    'subject_view' => true,  'subject_edit' => true,  'delegate_view' => true,  'delegate_edit' => true],
    ];
    /** Objects and actions of the field table: reading and changing. */
    private const FIELD_ROWS = ['p1' => ['person.view', 'person.edit', 'person.link', 'delegation.manage'], 'p1@e1' => ['person.view', 'person.edit'], 'p2' => ['person.view', 'person.edit'], 'r1' => ['registration.view', 'registration.cancel']];

    /** Service methods that take an actor without being a way in of their own: the decision itself. */
    private const DECISION = [PolicyService::class . '::can', PolicyService::class . '::fields', PolicyService::class . '::is_site_administrator'];
    /** Service methods that take an actor and only read; test_every_way_of_reading_decides_like_the_matrix covers them. */
    private const READING = [FormReadService::class . '::page', FormReadService::class . '::form', FormReadService::class . '::draft_differs', ProfileReadService::class . '::profile', EventReadService::class . '::settings', EventReadService::class . '::occurrences',
        // 0.3-C: what an entrance asks before it asks for anything (ADR 318). The answer is the one of the matrix, next to each way of reading.
        FormReadService::class . '::may_manage', EventReadService::class . '::may_manage',
        // 0.3-D: the list of people and one person, with what the reader may do there (ADR 319).
        PersonReadService::class . '::may_list', PersonReadService::class . '::may_create', PersonReadService::class . '::people', PersonReadService::class . '::person',
        // 0.3-E: the definitions of profile fields and the consent texts, with what the reader may do there (ADR 320).
        ProfileFieldReadService::class . '::may_define', ProfileFieldReadService::class . '::reach', ProfileFieldReadService::class . '::fields', ProfileFieldReadService::class . '::field',
        ConsentReadService::class . '::may_manage', ConsentReadService::class . '::definitions', ConsentReadService::class . '::definition'];
    /** ADR 320 no. 2: a profile field of the level "sensitive" as the decision sees it when somebody defines, changes or archives it. */
    private const GUARDED = ['class' => 'sensitive', 'subject_view' => false, 'subject_edit' => false, 'delegate_view' => false, 'delegate_edit' => false];
    private const CONSENT_TEXT = 'Synthetic consent text. Nobody is asked for anything here.';
    /** ADR 319: name and address of a person as a field. The person and a delegate see them and do not change them. */
    private const CORE = ['class' => 'personal', 'subject_view' => true, 'subject_edit' => false, 'delegate_view' => true, 'delegate_edit' => false];
    /** ADR 315 no. 4: who lets an account act for a person hands out what a delegate reaches, up to the highest class. */
    private const REACH = ['class' => 'medical', 'subject_view' => false, 'subject_edit' => false, 'delegate_view' => false, 'delegate_edit' => false];
    private const DRAFT = ['schema_version' => 1, 'fields' => [['key' => 'note', 'type' => 'text', 'label' => 'Note', 'required' => false]]];

    private WpdbConnection $db;
    private SchemaManifest $manifest;
    private string $prefix;
    private string $now;
    private Kernel $kernel;
    private Actor $admin;
    /** @var array<string, int> Organization id by letter. */
    private array $organizations = [];
    /** @var array<string, array{0: PublicId, 1: int}> Public and internal id by person key. */
    private array $people = [];
    /** @var array<string, int> WordPress account by actor key. */
    private array $accounts = [];
    private int $registration = 0;
    private int $delegation = 0;
    /** @var array<string, array{0: PublicId, 1: int}> Public and internal id by form key. */
    private array $forms = [];
    /** @var array<string, array{0: PublicId, 1: int}> Public and internal id of the stored profile field of every field kind. */
    private array $fields = [];

    /**
     * Who acts. 'wp' is the WordPress role, 'person' the linked person, 'assignments' the responsibilities
     * and 'delegations' the delegations, each with the state it is in when the matrix is evaluated.
     *
     * The plugin gives and takes the role of WordPress with a responsibility (ADR 322 no. 3). The matrix
     * still asks about both halves apart, because a website can take a role away or give one by hand: after
     * the responsibilities are stored, every account is set to exactly the role named here.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function actors(): array {
        $responsible = static fn(string $role, string $ceiling, int $event = 0, string $state = 'active', string $organization = 'A', ?string $granted = null): array
            => ['role' => $role, 'ceiling' => $ceiling, 'event' => $event, 'state' => $state, 'org' => $organization, 'granted' => $granted ?? $ceiling];
        $delegate = static fn(string $permission, int $event = 0, string $state = 'active', string $subject = 'p1'): array
            => ['subject' => $subject, 'permission' => $permission, 'event' => $event, 'state' => $state];
        return [
            'adm' => ['label' => 'administrator of the website', 'wp' => 'administrator'],
            'mgr' => ['label' => 'org manager for the whole organization, up to medical', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'medical')]],
            'mgP' => ['label' => 'org manager for the whole organization, up to personal', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'personal')]],
            'evm' => ['label' => 'event manager for the whole organization, up to sensitive, without the rights for sensitive data', 'wp' => 'uop_event_manager', 'assignments' => [$responsible('event_manager', 'sensitive')]],
            'evS' => ['label' => 'the same, with the rights for sensitive data given to the account', 'wp' => 'uop_event_manager', 'extra' => ['uop_view_sensitive_data', 'uop_edit_sensitive_data'], 'assignments' => [$responsible('event_manager', 'sensitive')]],
            'ev1' => ['label' => 'event manager for event 1 only', 'wp' => 'uop_event_manager', 'assignments' => [$responsible('event_manager', 'sensitive', self::E1)]],
            'stf' => ['label' => 'staff for the whole organization; an older stored limit "medical" counts as personal', 'wp' => 'uop_staff', 'assignments' => [$responsible('staff', 'medical', 0, 'active', 'A', 'personal')]],
            'stS' => ['label' => 'the same, with the rights for sensitive data given to the account', 'wp' => 'uop_staff', 'extra' => ['uop_view_sensitive_data', 'uop_edit_sensitive_data'], 'assignments' => [$responsible('staff', 'medical', 0, 'active', 'A', 'personal')]],
            'st1' => ['label' => 'staff for event 1 only', 'wp' => 'uop_staff', 'assignments' => [$responsible('staff', 'personal', self::E1)]],
            'vwr' => ['label' => 'viewer for the whole organization', 'wp' => 'uop_viewer', 'assignments' => [$responsible('viewer', 'personal')]],
            'mgV' => ['label' => 'WordPress role org manager, responsibility in the organization only as viewer', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('viewer', 'personal')]],
            'stP' => ['label' => 'staff for the whole organization who is person 2', 'wp' => 'uop_staff', 'person' => 'p2', 'assignments' => [$responsible('staff', 'personal')]],
            'stD' => ['label' => 'staff for the whole organization who is also delegate of person 1 (edit profile)', 'wp' => 'uop_staff', 'assignments' => [$responsible('staff', 'personal')], 'delegations' => [$delegate('profile_edit')]],
            'stR' => ['label' => 'staff for the whole organization who may also register person 1 (delegate: manage registrations)', 'wp' => 'uop_staff', 'assignments' => [$responsible('staff', 'personal')], 'delegations' => [$delegate('registration_manage')]],
            'mix' => ['label' => 'viewer who is also delegate of person 1 (edit profile)', 'wp' => 'uop_viewer', 'assignments' => [$responsible('viewer', 'personal')], 'delegations' => [$delegate('profile_edit')]],
            'slf' => ['label' => 'person 1 themselves', 'wp' => 'uop_participant', 'person' => 'p1'],
            'sl3' => ['label' => 'person 3 themselves; the person is archived', 'wp' => 'uop_participant', 'person' => 'p3'],
            'dRg' => ['label' => 'delegate of person 1: manage registrations', 'wp' => 'uop_participant', 'delegations' => [$delegate('registration_manage')]],
            'dVw' => ['label' => 'delegate of person 1: view profile', 'wp' => 'uop_participant', 'delegations' => [$delegate('profile_view')]],
            'dEd' => ['label' => 'delegate of person 1: edit profile', 'wp' => 'uop_participant', 'delegations' => [$delegate('profile_edit')]],
            'dE2' => ['label' => 'delegate of person 1: manage registrations, for event 2 only', 'wp' => 'uop_participant', 'delegations' => [$delegate('registration_manage', self::E2)]],
            'dV3' => ['label' => 'delegate of person 3, who is archived: view profile', 'wp' => 'uop_participant', 'delegations' => [$delegate('profile_view', 0, 'active', 'p3')]],
            'dRv' => ['label' => 'former delegate of person 1, delegation revoked', 'wp' => 'uop_participant', 'delegations' => [$delegate('profile_edit', 0, 'revoked')]],
            'dXp' => ['label' => 'former delegate of person 1, delegation expired', 'wp' => 'uop_participant', 'delegations' => [$delegate('profile_edit', 0, 'expired')]],
            'rol' => ['label' => 'WordPress role org manager, no responsibility in any organization', 'wp' => 'uop_org_manager'],
            'asg' => ['label' => 'responsibility as org manager; the WordPress role that came with it was taken away by hand', 'wp' => 'subscriber', 'assignments' => [$responsible('org_manager', 'medical')]],
            'set' => ['label' => 'account whose only right is to change the settings of the plugin', 'wp' => 'subscriber', 'extra' => ['uop_manage_settings']],
            'mgB' => ['label' => 'org manager of organization B', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'medical', 0, 'active', 'B')]],
            'mXp' => ['label' => 'org manager whose responsibility has expired; the WordPress role is still there', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'medical', 0, 'expired')]],
            'mFu' => ['label' => 'org manager whose responsibility has not started yet; the WordPress role was given by hand', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'medical', 0, 'future')]],
            'mRv' => ['label' => 'org manager whose responsibility was revoked; the WordPress role was given again by hand', 'wp' => 'uop_org_manager', 'assignments' => [$responsible('org_manager', 'medical', 0, 'revoked')]],
            'str' => ['label' => 'account without role, person, delegation or responsibility', 'wp' => 'subscriber'],
            'del' => ['label' => 'org manager and delegate whose account was deleted while the plugin was not running', 'wp' => 'uop_org_manager', 'exists' => false, 'assignments' => [$responsible('org_manager', 'medical')], 'delegations' => [$delegate('profile_edit')]],
            'ano' => ['label' => 'not logged in', 'wp' => '', 'exists' => false],
        ];
    }

    /**
     * What is acted on. 'subject' is the person concerned and 'event' the event as stored; 'bound' says that
     * the object itself ties the person to the event; 'consistent' is false when the reference contradicts
     * what is stored.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function objects(): array {
        return [
            'org'   => ['label' => 'organization A', 'org' => 'A'],
            'p1'    => ['label' => 'person 1: has an account, registered for event 1', 'org' => 'A', 'subject' => 'p1'],
            'p1@e1' => ['label' => 'person 1 in the context of event 1', 'org' => 'A', 'subject' => 'p1', 'event' => self::E1],
            'p1@e2' => ['label' => 'person 1 in the context of event 2, where they are not registered', 'org' => 'A', 'subject' => 'p1', 'event' => self::E2],
            'p2'    => ['label' => 'person 2: the account is staff of the organization (stP), no registration', 'org' => 'A', 'subject' => 'p2'],
            'p2@e1' => ['label' => 'person 2 in the context of event 1, where they are not registered', 'org' => 'A', 'subject' => 'p2', 'event' => self::E1],
            'p3'    => ['label' => 'person 3, archived', 'org' => 'A', 'subject' => 'p3', 'archived' => true],
            'r1'    => ['label' => 'registration of person 1 for event 1', 'org' => 'A', 'subject' => 'p1', 'event' => self::E1, 'bound' => true],
            'r1!p2' => ['label' => 'the same registration, presented as that of person 2', 'org' => 'A', 'consistent' => false],
            'e1'    => ['label' => 'event 1', 'org' => 'A', 'event' => self::E1],
            'd1'    => ['label' => 'the delegation of person 1 that dVw holds', 'org' => 'A', 'subject' => 'p1'],
            'frm'   => ['label' => 'a form of organization A', 'org' => 'A'],
            'frmZ'  => ['label' => 'an archived form of organization A', 'org' => 'A', 'archived' => true],
            'frm@e1' => ['label' => 'the form of organization A, presented as part of event 1', 'org' => 'A', 'consistent' => false],
            'frm!p2' => ['label' => 'the form of organization A, presented as concerning person 2', 'org' => 'A', 'consistent' => false],
            'frmB'  => ['label' => 'a form of organization B', 'org' => 'B'],
            'fB/A'  => ['label' => 'the form of organization B, presented as belonging to organization A', 'org' => 'A', 'consistent' => false],
            'aud'   => ['label' => 'the audit log of organization A', 'org' => 'A'],
            'pB'    => ['label' => 'a person of organization B', 'org' => 'B', 'subject' => 'pB'],
            'p1/B'  => ['label' => 'person 1, presented as belonging to organization B', 'org' => 'B', 'consistent' => false],
            'eB/A'  => ['label' => 'an event of organization B, presented as belonging to organization A', 'org' => 'A', 'consistent' => false],
            'A/B'   => ['label' => 'organization A, presented under organization B', 'org' => 'B', 'consistent' => false],
            'orgC'  => ['label' => 'organization C, archived', 'org' => 'C', 'archived' => true],
            'pC'    => ['label' => 'a person of the archived organization C', 'org' => 'C', 'subject' => 'pC', 'archived' => true],
            'orgX'  => ['label' => 'an organization that does not exist', 'org' => 'X'],
        ];
    }

    private function object(string $key): PolicyObject {
        $a = $this->organizations['A'];
        $b = $this->organizations['B'];
        $c = $this->organizations['C'];
        return match ($key) {
            'org'   => new PolicyObject($a, 'organization', $a),
            'p1'    => new PolicyObject($a, 'person', $this->people['p1'][1]),
            'p1@e1' => new PolicyObject($a, 'person', $this->people['p1'][1], null, self::E1),
            'p1@e2' => new PolicyObject($a, 'person', $this->people['p1'][1], null, self::E2),
            'p2'    => new PolicyObject($a, 'person', $this->people['p2'][1]),
            'p2@e1' => new PolicyObject($a, 'person', $this->people['p2'][1], null, self::E1),
            'p3'    => new PolicyObject($a, 'person', $this->people['p3'][1]),
            'r1'    => new PolicyObject($a, 'registration', $this->registration),
            'r1!p2' => new PolicyObject($a, 'registration', $this->registration, $this->people['p2'][1]),
            'e1'    => new PolicyObject($a, 'event', self::E1),
            'd1'    => new PolicyObject($a, 'delegation', $this->delegation),
            'frm'   => new PolicyObject($a, 'form', $this->forms['frm'][1]),
            'frmZ'  => new PolicyObject($a, 'form', $this->forms['frmZ'][1]),
            'frm@e1' => new PolicyObject($a, 'form', $this->forms['frm'][1], null, self::E1),
            'frm!p2' => new PolicyObject($a, 'form', $this->forms['frm'][1], $this->people['p2'][1]),
            'frmB'  => new PolicyObject($b, 'form', $this->forms['frmB'][1]),
            'fB/A'  => new PolicyObject($a, 'form', $this->forms['frmB'][1]),
            'aud'   => new PolicyObject($a, 'audit', 1),
            'pB'    => new PolicyObject($b, 'person', $this->people['pB'][1]),
            'p1/B'  => new PolicyObject($b, 'person', $this->people['p1'][1]),
            'eB/A'  => new PolicyObject($a, 'event', self::EB),
            'A/B'   => new PolicyObject($b, 'organization', $a),
            'orgC'  => new PolicyObject($c, 'organization', $c),
            'pC'    => new PolicyObject($c, 'person', $this->people['pC'][1]),
            'orgX'  => new PolicyObject(self::UNKNOWN_ORGANIZATION, 'organization', self::UNKNOWN_ORGANIZATION),
        };
    }

    /** @return list<string> Rights of an account: those of its WordPress role and those given to the account itself. */
    private static function rights(array $actor): array {
        return array_merge(self::ROLE_RIGHTS[$actor['wp']] ?? [], $actor['extra'] ?? []);
    }

    private static function level(string $class): int {
        $level = array_search($class, self::LEVELS, true);
        return false === $level ? -1 : $level;
    }

    /**
     * The rules of ADR 315 applied to the descriptions above. Deliberately written without the plugin's code:
     * if the two disagree, one of them is wrong.
     *
     * @return array{letter: string, self: bool, delegate: bool, ceiling: ?string, via: string, represents: bool}
     */
    private static function expect(array $actor, array $object, string $action): array {
        $result = static fn(string $letter, bool $self = false, bool $delegate = false, ?string $ceiling = null, string $via = '', bool $represents = false): array
            => ['letter' => $letter, 'self' => $self, 'delegate' => $delegate, 'ceiling' => $ceiling, 'via' => $via, 'represents' => $represents];
        if (!isset(self::RULES[$action])) return $result('c');                                              // No. 2: an unknown action is refused.
        [$right, , $personal, $permissions] = self::RULES[$action];
        if (!($actor['exists'] ?? true)) return $result('u');                                               // No. 10: an account WordPress does not know.
        if ('X' === $object['org']) return $result('o');                                                    // No. 6: the organization must exist.
        if (!($object['consistent'] ?? true)) return $result('x');                                          // No. 6: a reference that contradicts what is stored.
        if (($object['archived'] ?? false) && !in_array($action, self::ARCHIVED, true)) return $result('a'); // No. 8.

        $subject = $object['subject'] ?? null;
        $event = $object['event'] ?? 0;
        // No. 3: the person themselves and a delegate need no WordPress right.
        // Found with this matrix and not stated in ADR 315: the person themselves is let in only while the person is
        // active, whereas a delegate goes on reading. Recorded in the addendum to ADR 315 as open, not changed here.
        $self = $personal && null !== $subject && ($actor['person'] ?? null) === $subject && !in_array($subject, self::INACTIVE_PEOPLE, true);
        $delegate = false;
        foreach ($actor['delegations'] ?? [] as $delegation) {
            $covers_event = 0 === $delegation['event'] || $delegation['event'] === $event;
            if ($personal && !$self && 'active' === $delegation['state'] && $delegation['subject'] === $subject && in_array($delegation['permission'], $permissions, true) && $covers_event) $delegate = true;
        }
        // No. 15: who represents the person at all. Any delegation that was not revoked counts, whatever it allows,
        // for whichever event, and also when its period is over.
        $represents = false;
        foreach ($actor['delegations'] ?? [] as $delegation) {
            if ($personal && !$self && 'revoked' !== $delegation['state'] && $delegation['subject'] === $subject) $represents = true;
        }
        // No. 3 to 5 and 7: a responsibility needs the right of the action and a role that carries it.
        $rights = self::rights($actor);
        $capable = in_array($right, $rights, true);
        $ceiling = null;
        $via = '';
        if ($capable && in_array('uop_manage_settings', $rights, true)) {
            $ceiling = 'medical';
            $via = 'organization';
        } elseif ($capable) {
            foreach ($actor['assignments'] ?? [] as $assignment) {
                if ('active' !== $assignment['state'] || $assignment['org'] !== $object['org'] || !in_array($right, self::ROLE_RIGHTS['uop_' . $assignment['role']], true)) continue;
                if (0 === $assignment['event']) {
                    $kind = 'organization';
                } elseif ($assignment['event'] === $event && (null === $subject || ($object['bound'] ?? false) || in_array($subject . '@' . $event, self::REGISTERED, true))) {
                    $kind = 'event'; // The event itself, its registrations and the people registered for it.
                } else {
                    continue;
                }
                $limit = in_array($assignment['role'], ['org_manager', 'event_manager'], true) || self::level($assignment['ceiling']) <= self::level('personal') ? $assignment['ceiling'] : 'personal';
                if (null === $ceiling || self::level($limit) > self::level($ceiling)) $ceiling = $limit;
                if ('organization' === $kind || '' === $via) $via = $kind;
            }
        }
        if ($self) return $result('S', true, false, $ceiling, $via);
        if ($delegate) return $result('D', false, true, $ceiling, $via, true);
        if (null !== $ceiling) return $result('event' === $via ? 'E' : 'O', false, false, $ceiling, $via, $represents);
        if (!$capable) return $result($personal && null !== $subject ? 'd' : 'c');
        return $result('x');
    }

    /** ADR 315 no. 2 to 4 for one field: any one way suffices, none widens another. */
    private static function expect_field(array $actor, array $object, string $action, array $field): string {
        $access = self::expect($actor, $object, $action);
        if (!ctype_upper($access['letter'])) return $access['letter'];
        $write = self::RULES[$action][1];
        $level = self::level($field['class']);
        if ($level < 0) return 'f';
        if ($access['self'] && $field[$write ? 'subject_edit' : 'subject_view']) return 'S';
        if ($access['delegate'] && $field[$write ? 'delegate_edit' : 'delegate_view']) return 'D';
        // No. 15: what the field closes for the person and for a delegate, they do not change through a responsibility
        // of their own either. Only the administrator of the website is exempt.
        // A delegate whose delegation does not cover this action counts too, where the field is closed for delegates.
        $closed = $access['self'] || $access['delegate'] || ($access['represents'] && !$field['delegate_edit']);
        if ($write && $closed && !in_array('uop_manage_settings', self::rights($actor), true)) return 'f';
        if (null !== $access['ceiling'] && self::level($access['ceiling']) >= $level) {
            $sensitive = $level >= self::level('sensitive');
            if (!$sensitive || in_array($write ? 'uop_edit_sensitive_data' : 'uop_view_sensitive_data', self::rights($actor), true)) return 'event' === $access['via'] ? 'E' : 'O';
        }
        return 'f';
    }

    protected function setUp(): void {
        global $wpdb;
        $this->db = new WpdbConnection($wpdb);
        $this->prefix = $wpdb->prefix . 'uop_';
        $this->manifest = new SchemaManifest(dirname(__DIR__, 2) . '/schema/manifest.json');
        foreach (array_keys($this->manifest->tables()) as $table) $this->db->execute('DROP TABLE IF EXISTS %i', [$this->prefix . $table]);
        foreach (['uop_db_version','uop_data_version','uop_migration_progress_1','uop_migration_status','uop_default_organization_id','uop_environment_verified','uop_post_commit_error'] as $key) delete_option($key);
        Installer::runner()->run();
        \ActionScheduler_Store::instance()->cancel_actions_by_group(ActionSchedulerQueue::GROUP);
        // The test accounts never log in; a cheap password hash keeps creating them fast.
        add_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        wp_set_current_user(0);
        $this->boot('cli');
        $this->now = SqlTime::now(new SystemClock());
        $this->build();
    }

    protected function tearDown(): void {
        remove_filter('wp_hash_password_options', [self::class, 'cheap_hash']);
        Bootstrap::deactivate();
    }

    /** @return array{cost: int} */
    public static function cheap_hash(): array {
        return ['cost' => 4];
    }

    private function boot(string $context): void {
        Bootstrap::deactivate();
        Bootstrap::boot($context);
        $kernel = Bootstrap::kernel();
        self::assertNotNull($kernel, 'Plugin did not boot in context ' . $context . '.');
        $this->kernel = $kernel;
    }

    private function account(string $role, array $extra = []): int {
        $id = wp_create_user('uop_m_' . bin2hex(random_bytes(5)), wp_generate_password(20), 'm_' . bin2hex(random_bytes(5)) . '@example.invalid');
        self::assertIsInt($id);
        $user = new \WP_User($id);
        $user->set_role($role);
        foreach ($extra as $right) $user->add_cap($right);
        return $id;
    }

    /**
     * Set an account to exactly one role of WordPress, the way an import or a restored backup would: written
     * into the stored entry itself. Since 0.3-G the plugin answers to every step of WordPress that gives or
     * takes a role, so only this way still leaves a role and a responsibility apart, and the decision has to
     * hold then too.
     */
    private function pin(int $account, string $role): void {
        $user = new \WP_User($account);
        if (!$user->exists()) return;
        $single = array_filter($user->caps, static fn($name): bool => !wp_roles()->is_role((string) $name), ARRAY_FILTER_USE_KEY);
        update_user_meta($account, $user->cap_key, ('' === $role ? [] : [$role => true]) + $single);
        clean_user_cache($account);
        self::assertSame('' === $role ? [] : [$role], array_values((new \WP_User($account))->roles));
    }

    /** A row in the user table is all that the target of a grant needs. */
    private function target_account(): int {
        global $wpdb;
        $login = 'uop_t_' . bin2hex(random_bytes(6));
        self::assertSame(1, $wpdb->insert($wpdb->users, ['user_login' => $login, 'user_pass' => '!', 'user_nicename' => $login, 'user_email' => $login . '@example.invalid', 'user_registered' => '2030-01-01 00:00:00', 'display_name' => $login]));
        return (int) $wpdb->insert_id;
    }

    private function scope(string $organization = 'A'): OrgScope {
        return new OrgScope($this->organizations[$organization]);
    }

    /** @return array{0: PublicId, 1: int} Public and internal id of a new synthetic person. */
    private function person(string $organization, string $name, ?string $email = null): array {
        $public = $this->kernel->get(PersonService::class)->create($this->admin, $this->scope($organization), $name, $email, $this->now, CorrelationId::generate());
        return [$public, (int) $this->kernel->get(PersonRepository::class)->find($this->scope($organization), $public)['id']];
    }

    /** An event is a post and what the plugin stores for it. The post gets the number the matrix uses. */
    private function event(int $post_id, string $organization): void {
        global $wpdb;
        $wpdb->delete($wpdb->posts, ['ID' => $post_id]);
        clean_post_cache($post_id);
        // Saved by nobody: the plugin sets nothing up by itself, the row below does.
        self::assertSame($post_id, wp_insert_post(['import_id' => $post_id, 'post_type' => EventPostType::TYPE, 'post_title' => 'Synthetic event ' . $post_id, 'post_status' => 'private'], true));
        $this->db->execute('INSERT INTO %i (event_post_id, public_id, organization_id, status, visibility, timezone, review_mode, created_at, updated_at) VALUES (%d, %b, %d, %s, %s, %s, %s, %s, %s)',
            [$this->prefix . 'event_settings', $post_id, PublicId::generate()->to_binary(), $this->organizations[$organization], 'active', 'private', 'UTC', 'manual', $this->now, $this->now]);
    }

    /** Put the stored state of a responsibility or delegation of one account into the past. */
    private function expire(string $table, string $column, int $account): void {
        self::assertSame(1, $this->db->execute('UPDATE %i SET valid_to = %s WHERE organization_id = %d AND ' . $column . ' = %d', [$this->prefix . $table, '2000-01-01 00:00:00', $this->organizations['A'], $account]));
    }

    private function assignment_id(int $account, string $organization = 'A'): int {
        return (int) $this->db->rows('SELECT id FROM %i WHERE organization_id = %d AND user_id = %d ORDER BY id DESC LIMIT 1', [$this->prefix . 'actor_assignments', $this->organizations[$organization], $account])[0]['id'];
    }

    /** Three organizations, their people, events and one registration, and every account of actors(). */
    private function build(): void {
        global $wpdb;
        $this->organizations = ['A' => (int) get_option('uop_default_organization_id'), 'X' => self::UNKNOWN_ORGANIZATION];
        foreach (['B', 'C'] as $letter) {
            $slug = 'synthetic-' . strtolower($letter);
            $this->db->execute('INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%b, %s, %s, %s, %s, %s)', [$this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Synthetic ' . $letter, $slug, 'active', $this->now, $this->now]);
            $this->organizations[$letter] = (int) $this->db->rows('SELECT id FROM %i WHERE slug = %s', [$this->prefix . 'organizations', $slug])[0]['id'];
        }
        self::assertSame([], $this->db->rows('SELECT id FROM %i WHERE id = %d', [$this->prefix . 'organizations', self::UNKNOWN_ORGANIZATION]));
        $this->accounts = ['adm' => $this->account('administrator'), 'ano' => 0];
        $this->admin = new Actor($this->accounts['adm']);
        $this->event(self::E1, 'A');
        $this->event(self::E2, 'A');
        $this->event(self::EB, 'B');
        foreach (['p1' => 'A', 'p2' => 'A', 'p3' => 'A', 'pB' => 'B', 'pC' => 'C'] as $key => $organization) $this->people[$key] = $this->person($organization, 'Synthetic ' . $key);
        $registration = PublicId::generate();
        $this->db->execute('INSERT INTO %i (public_id, submission_key, organization_id, person_id, event_post_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b, %b, %d, %d, %d, %d, %s, %s, %s, %s, %s)',
            [$this->prefix . 'registrations', $registration->to_binary(), PublicId::generate()->to_binary(), $this->organizations['A'], $this->people['p1'][1], self::E1, 1, 'submitted', 'frontend', $this->now, $this->now, $this->now]);
        $this->registration = (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'registrations', $registration->to_binary()])[0]['id'];

        $assignments = $this->kernel->get(AssignmentService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        foreach (self::actors() as $key => $actor) {
            if (isset($this->accounts[$key])) continue;
            $account = $this->accounts[$key] = $this->account($actor['wp'], $actor['extra'] ?? []);
            if (isset($actor['person'])) $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope(), $this->people[$actor['person']][0], $account, $this->now, CorrelationId::generate());
            foreach ($actor['assignments'] ?? [] as $assignment) {
                $validity = 'future' === $assignment['state'] ? ValidityWindow::between('2099-01-01 00:00:00', null, $this->now) : null;
                $assignments->grant($this->admin, $this->scope($assignment['org']), $account, $assignment['role'], $assignment['event'] ? 'event' : 'organization', $assignment['event'], $assignment['granted'], $this->now, CorrelationId::generate(), $validity);
                if ($assignment['granted'] !== $assignment['ceiling']) {
                    // A value stored by an older version; the service no longer accepts it.
                    self::assertSame(1, $this->db->execute('UPDATE %i SET sensitivity_ceiling = %s WHERE id = %d', [$this->prefix . 'actor_assignments', $assignment['ceiling'], $this->assignment_id($account, $assignment['org'])]));
                }
                if ('expired' === $assignment['state']) $this->expire('actor_assignments', 'user_id', $account);
                if ('revoked' === $assignment['state']) $assignments->revoke($this->admin, $this->scope($assignment['org']), $this->assignment_id($account, $assignment['org']), $this->now, CorrelationId::generate());
            }
            foreach ($actor['delegations'] ?? [] as $delegation) {
                $public = $delegations->grant($this->admin, $this->scope(), $account, $this->people[$delegation['subject']][0], $delegation['permission'], $delegation['event'] ? 'event' : 'organization', $delegation['event'], null, $this->now, CorrelationId::generate());
                if ('expired' === $delegation['state']) $this->expire('delegations', 'actor_user_id', $account);
                if ('revoked' === $delegation['state']) $delegations->revoke($this->admin, $this->scope(), $public, $this->now, CorrelationId::generate());
            }
            $this->pin($account, (string) $actor['wp']);
        }
        $this->delegation = (int) $this->db->rows('SELECT id FROM %i WHERE organization_id = %d AND actor_user_id = %d', [$this->prefix . 'delegations', $this->organizations['A'], $this->accounts['dVw']])[0]['id'];

        // Forms, and one stored profile field of every field kind with a value for person 1.
        foreach (['frm' => 'A', 'frmZ' => 'A', 'frmB' => 'B'] as $key => $organization) {
            $public = $this->kernel->get(FormService::class)->create($this->admin, $this->scope($organization), 'form_' . strtolower($key), 'Synthetic ' . $key, 'event', self::DRAFT, $this->now, CorrelationId::generate());
            $this->forms[$key] = [$public, (int) $this->kernel->get(FormRepository::class)->find($this->scope($organization), $public)['id']];
        }
        self::assertSame(1, $this->db->execute('UPDATE %i SET archived_at = %s, status = %s WHERE id = %d', [$this->prefix . 'forms', $this->now, 'archived', $this->forms['frmZ'][1]]));
        foreach (self::FIELDS as $key => $field) {
            // Stored directly: the service refuses a class it does not know, and such a row must still be shown to nobody.
            $public = PublicId::generate();
            $this->db->execute('INSERT INTO %i (public_id, organization_id, field_key, data_type, label, sensitivity, subject_view, subject_edit, delegate_view, delegate_edit, settings_json, status, created_at, updated_at) VALUES (%b, %d, %s, %s, %s, %s, %d, %d, %d, %d, %s, %s, %s, %s)',
                [$this->prefix . 'profile_fields', $public->to_binary(), $this->organizations['A'], $key, 'text', 'Synthetic ' . $key, $field['class'], (int) $field['subject_view'], (int) $field['subject_edit'], (int) $field['delegate_view'], (int) $field['delegate_edit'], '{"options":[]}', 'active', $this->now, $this->now]);
            $this->fields[$key] = [$public, (int) $this->db->rows('SELECT id FROM %i WHERE public_id = %b', [$this->prefix . 'profile_fields', $public->to_binary()])[0]['id']];
            $this->kernel->get(ProfileValueRepository::class)->replace($this->scope(), $this->people['p1'][1], $this->fields[$key][1], [['slot' => 'value_string', 'value' => 'synthetic', 'ordinal' => 0]], $this->now);
        }

        // States that the services do not produce in this order.
        self::assertSame(1, $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'persons', 'archived', $this->people['p3'][1]]));
        self::assertSame(1, $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $this->organizations['C']]));
        // Deleted behind the plugin's back: no hook runs, responsibility and delegation stay stored.
        $deleted = get_userdata($this->accounts['del']);
        $wpdb->delete($wpdb->usermeta, ['user_id' => $this->accounts['del']]);
        $wpdb->delete($wpdb->users, ['ID' => $this->accounts['del']]);
        clean_user_cache($deleted);
        self::assertFalse(get_userdata($this->accounts['del']));
        self::assertNotSame([], $this->db->rows("SELECT id FROM %i WHERE user_id = %d AND status = 'active'", [$this->prefix . 'actor_assignments', $this->accounts['del']]), 'The stored responsibility of the deleted account is part of the test.');
    }

    private function decide(string $actor, string $action, string $object, ?string $field = null): string {
        $definition = null === $field ? null : $this->field($field);
        $reason = $this->kernel->get(PolicyService::class)->can(new Actor($this->accounts[$actor]), $action, $this->object($object), $definition)->reason;
        self::assertArrayHasKey($reason, self::LETTERS, 'The plugin gave a reason the matrix does not know.');
        return self::LETTERS[$reason];
    }

    private function field(string $key): FieldDefinition {
        $field = self::FIELDS[$key];
        return new FieldDefinition($key, $field['class'], $field['subject_view'], $field['subject_edit'], $field['delegate_view'], $field['delegate_edit']);
    }

    /** @return list<string> Every action, and one that does not exist. */
    private static function actions(): array {
        return [...array_keys(self::RULES), 'unknown.action'];
    }

    /**
     * @param array<string, array<string, string>> $rows Row label => actor => letter.
     */
    private static function table(string $heading, int $width, array $columns, array $rows): string {
        $line = static fn(string $label, array $cells): string => rtrim(str_pad($label, $width) . ' ' . implode(' ', array_map(static fn(string $cell): string => str_pad($cell, 3), $cells))) . "\n";
        $text = $line($heading, $columns);
        foreach ($rows as $label => $cells) $text .= $line($label, array_values($cells));
        return $text;
    }

    /** The part of the file that explains the tables. */
    private static function explanation(): string {
        $text = "UOP Core: who may do what\n"
            . "=========================\n\n"
            . "Expected decision for every kind of account, object, action and field class (M2-10, ADR 315).\n"
            . "tests/Integration/PermissionMatrixTest.php checks every cell against the booted plugin and writes this file.\n"
            . "Do not edit by hand. After an intended change: run the integration tests once with UOP_MATRIX_WRITE=1\n"
            . "and review the diff of this file.\n\n"
            . "Decisions\n";
        foreach (self::LEGEND as $letter => $meaning) $text .= '  ' . $letter . '  ' . $meaning . "\n";
        $text .= "\nAccounts (columns)\n";
        foreach (self::actors() as $key => $actor) $text .= '  ' . $key . '  ' . $actor['label'] . "\n";
        $text .= "\nObjects\n";
        foreach (self::objects() as $key => $object) $text .= '  ' . str_pad($key, self::OBJECT_WIDTH) . $object['label'] . "\n";
        $text .= "\nField kinds: class; what the person may see and change; what a delegate may see and change\n";
        $flag = static fn(bool $allowed): string => $allowed ? 'yes' : 'no';
        foreach (self::FIELDS as $key => $field) {
            $text .= '  ' . str_pad($key, 12) . str_pad($field['class'], 10) . ' person: see ' . str_pad($flag($field['subject_view']), 3) . ' change ' . str_pad($flag($field['subject_edit']), 3)
                . '  delegate: see ' . str_pad($flag($field['delegate_view']), 3) . ' change ' . $flag($field['delegate_edit']) . "\n";
        }
        return $text . "  (\"secret\" is not a class the plugin knows.)\n";
    }

    /** Compare one part of the file, or write it when UOP_MATRIX_WRITE=1. */
    private static function review(string $part, string $actual): void {
        $parts = [];
        $name = 'explanation';
        foreach (is_file(self::FILE) ? file(self::FILE) : [] as $line) {
            if (1 === preg_match('/^\[([a-z]+)\]$/', rtrim($line), $match)) {
                $name = $match[1];
                continue;
            }
            $parts[$name] = ($parts[$name] ?? '') . $line;
        }
        $parts = array_map(static fn(string $text): string => rtrim($text) . "\n", $parts);
        if ('1' === getenv('UOP_MATRIX_WRITE')) {
            $parts[$part] = $actual;
            $text = $parts['explanation'] ?? '';
            foreach (['actions', 'fields', 'rights'] as $name) {
                if (isset($parts[$name])) $text .= "\n[" . $name . "]\n" . $parts[$name];
            }
            self::assertNotFalse(file_put_contents(self::FILE, $text));
            fwrite(STDERR, "\nPermission matrix: part \"" . $part . '" written to ' . basename(self::FILE) . ". Review the diff.\n");
            return;
        }
        self::assertSame($parts[$part] ?? '', $actual, 'The plugin decides differently from the reviewed table (part "' . $part . '" of ' . basename(self::FILE) . '). If the change is intended, run once with UOP_MATRIX_WRITE=1 and review the diff.');
    }

    /** The matrix has to know everything the plugin knows; otherwise a new action or role would go unchecked. */
    public function test_the_matrix_covers_every_action_right_role_and_reason(): void {
        $actions = [];
        foreach (PolicyService::actions() as $action => $rule) $actions[$action] = [$rule['capability'], $rule['write'], $rule['subject'], $rule['delegation']];
        self::assertSame(self::RULES, $actions, 'ADR 315 no. 2 and the plugin list different actions or rules. Change the ADR, the plugin and this matrix together.');
        self::assertSame(self::ALL_RIGHTS, CapabilityRegistry::all());
        foreach (CapabilityRegistry::roles() as $role => $rights) {
            self::assertSame(self::ROLE_RIGHTS['uop_' . $role], $rights, 'Rights of role ' . $role . '.');
        }
        self::assertSame(array_values(self::ROLE_COLUMNS), array_keys(self::ROLE_RIGHTS));
        foreach (self::ARCHIVED as $action) self::assertArrayHasKey($action, self::RULES);
        self::assertSame(array_values(self::LETTERS), array_keys(self::LEGEND));

        // Every role that can be given as a responsibility acts in the matrix, for the organization and for one event.
        $acting = [];
        foreach (self::actors() as $actor) {
            foreach ($actor['assignments'] ?? [] as $assignment) {
                if ('active' === $assignment['state'] && 'A' === $assignment['org']) $acting[$assignment['role']][$assignment['event'] ? 'event' : 'organization'] = true;
            }
        }
        foreach (array_diff(array_keys(CapabilityRegistry::roles()), ['participant']) as $role) self::assertArrayHasKey('organization', $acting[$role] ?? [], 'No account acts as ' . $role . '.');
        self::assertArrayHasKey('event', $acting['event_manager']);
        self::assertArrayHasKey('event', $acting['staff']);
        // Every delegation right is held by an account.
        $held = [];
        foreach (self::actors() as $actor) foreach ($actor['delegations'] ?? [] as $delegation) $held[$delegation['permission']] = true;
        foreach (self::RULES as $rule) foreach ($rule[3] as $permission) self::assertArrayHasKey($permission, $held);

        self::review('explanation', self::explanation());
    }

    /** M2-10: role x object x action, with every negative case, decided by the booted plugin. */
    public function test_every_account_against_every_object_and_action(): void {
        $actors = self::actors();
        $objects = self::objects();
        $actual = [];
        $differences = [];
        foreach ($objects as $object_key => $object) {
            foreach (self::actions() as $action) {
                $label = str_pad($object_key, self::OBJECT_WIDTH) . $action;
                foreach ($actors as $actor_key => $actor) {
                    $actual[$label][$actor_key] = $this->decide($actor_key, $action, $object_key);
                    $expected = self::expect($actor, $object, $action)['letter'];
                    if ($expected !== $actual[$label][$actor_key]) $differences[] = $object_key . ' ' . $action . ' ' . $actor_key . ': rules say ' . $expected . ', plugin says ' . $actual[$label][$actor_key];
                }
            }
        }
        self::assertSame([], array_slice($differences, 0, 40), count($differences) . ' cells differ between the rules of ADR 315 and the plugin.');

        // Promises that hold whatever the table says. Each is checked on what the plugin decided.
        $allowed = static fn(string $letter): bool => ctype_upper($letter);
        $outsiders = ['str', 'rol', 'asg', 'set', 'mXp', 'mFu', 'mRv', 'dRv', 'dXp', 'sl3'];
        $personal = ['slf' => 'p1', 'dRg' => 'p1', 'dVw' => 'p1', 'dEd' => 'p1', 'dE2' => 'p1', 'dV3' => 'p3'];
        foreach ($actual as $label => $cells) {
            $object_key = rtrim(substr($label, 0, self::OBJECT_WIDTH));
            $action = substr($label, self::OBJECT_WIDTH);
            $object = $objects[$object_key];
            foreach ($cells as $actor_key => $letter) {
                $where = $object_key . ' ' . $action . ' ' . $actor_key . ' = ' . $letter;
                if (in_array($actor_key, ['ano', 'del'], true)) self::assertContains($letter, ['u', 'c'], 'Without an existing account nothing is decided but the refusal: ' . $where);
                if (!$allowed($letter)) continue;
                self::assertArrayHasKey($action, self::RULES, 'An unknown action was allowed: ' . $where);
                self::assertNotContains($actor_key, $outsiders, 'An account without any valid right, responsibility or delegation was let in: ' . $where);
                self::assertNotSame('X', $object['org'], 'Something was allowed in an organization that does not exist: ' . $where);
                self::assertTrue($object['consistent'] ?? true, 'A reference that contradicts the stored state was accepted: ' . $where);
                if ('adm' !== $actor_key) self::assertSame('mgB' === $actor_key ? 'B' : 'A', $object['org'], 'An organization boundary was crossed: ' . $where);
                if ($object['archived'] ?? false) self::assertContains($action, self::ARCHIVED, 'Something archived was changed: ' . $where);
                if (in_array($actor_key, ['vwr', 'mgV'], true)) self::assertFalse(self::RULES[$action][1], 'A viewer changed data: ' . $where);
                if (isset($personal[$actor_key])) {
                    self::assertContains($letter, ['S', 'D'], 'A participant or delegate acted like staff: ' . $where);
                    self::assertSame($personal[$actor_key], $object['subject'] ?? null, 'A participant or delegate reached someone else: ' . $where);
                    self::assertTrue(self::RULES[$action][2], 'A participant or delegate did something that does not concern the person: ' . $where);
                }
            }
        }
        // Every reason the plugin can give occurs, so no branch of the decision goes unchecked ("f" is in the field table).
        $seen = array_unique(array_merge(...array_map('array_values', array_values($actual))));
        self::assertSame([], array_values(array_diff(array_values(self::LETTERS), $seen, ['f'])), 'A reason never occurs in the matrix.');

        self::review('actions', self::table(str_pad('object', self::OBJECT_WIDTH) . 'action', self::OBJECT_WIDTH + 19, array_keys($actors), $actual));
    }

    /** M2-10: field classes for every account; the three entry points for fields give the same answer. */
    public function test_every_field_class_for_every_account(): void {
        $actors = self::actors();
        $objects = self::objects();
        $policy = $this->kernel->get(PolicyService::class);
        $projection = $this->kernel->get(ProjectionService::class);
        $definitions = [];
        foreach (array_keys(self::FIELDS) as $key) $definitions[$key] = $this->field($key);
        $values = array_fill_keys(array_keys(self::FIELDS), 'synthetic');
        $actual = [];
        $differences = [];
        foreach (self::FIELD_ROWS as $object_key => $actions) {
            foreach ($actions as $action) {
                foreach ($actors as $actor_key => $actor) {
                    $account = new Actor($this->accounts[$actor_key]);
                    $object_letter = self::expect($actor, $objects[$object_key], $action)['letter'];
                    $visible = [];
                    foreach (self::FIELDS as $field_key => $field) {
                        $label = str_pad($object_key, self::OBJECT_WIDTH) . str_pad($action, 20) . $field_key;
                        $letter = $actual[$label][$actor_key] = $this->decide($actor_key, $action, $object_key, $field_key);
                        $expected = self::expect_field($actor, $objects[$object_key], $action, $field);
                        if ($expected !== $letter) $differences[] = $label . ' ' . $actor_key . ': rules say ' . $expected . ', plugin says ' . $letter;
                        if (ctype_upper($letter)) $visible[$field_key] = 'synthetic';
                    }
                    // Deciding all fields at once gives the same result as deciding one by one.
                    $together = $policy->fields($account, $action, $this->object($object_key), $definitions);
                    if (!ctype_upper($object_letter)) {
                        self::assertNull($together, $object_key . ' ' . $action . ' ' . $actor_key);
                    } else {
                        self::assertSame(array_keys($visible), array_keys(array_filter($together, static fn($decision): bool => $decision->allowed)), $object_key . ' ' . $action . ' ' . $actor_key);
                    }
                    // What leaves the plugin contains exactly the allowed fields.
                    $shown = $projection->project($account, $action, $this->object($object_key), $this->people['p1'][0], $definitions, $values);
                    self::assertSame(ctype_upper($object_letter) ? $visible : null, null === $shown ? null : $shown['fields'], $object_key . ' ' . $action . ' ' . $actor_key);
                }
            }
        }
        self::assertSame([], array_slice($differences, 0, 40), count($differences) . ' cells differ between the rules of ADR 315 and the plugin.');
        $seen = array_unique(array_merge(...array_map('array_values', array_values($actual))));
        foreach (['f', 'S', 'D', 'O', 'E'] as $letter) self::assertContains($letter, $seen);
        // A class the plugin does not know is shown to nobody, not even to the person.
        foreach ($actual as $label => $cells) {
            if (str_ends_with($label, 'f_unknown')) self::assertSame([], array_filter($cells, 'ctype_upper'), $label);
        }

        self::review('fields', self::table(str_pad('object', self::OBJECT_WIDTH) . str_pad('action', 20) . 'field', self::OBJECT_WIDTH + 32, array_keys($actors), $actual));
    }

    /** The WordPress roles as installed on the site carry exactly the rights of the specification. */
    public function test_wordpress_roles_carry_exactly_their_rights(): void {
        $actual = [];
        foreach (self::ALL_RIGHTS as $right) {
            foreach (self::ROLE_COLUMNS as $column => $role_key) {
                $role = get_role($role_key);
                self::assertNotNull($role, 'Role ' . $role_key . ' does not exist.');
                $actual[$right][$column] = $role->has_cap($right) ? 'x' : '.';
                self::assertSame(in_array($right, self::ROLE_RIGHTS[$role_key], true), $role->has_cap($right), $role_key . ' and ' . $right);
            }
        }
        // The same for real accounts: what an account may do follows from its role, plus what was given to it alone.
        foreach (self::actors() as $key => $actor) {
            if (!($actor['exists'] ?? true)) continue;
            foreach (self::ALL_RIGHTS as $right) self::assertSame(in_array($right, self::rights($actor), true), user_can($this->accounts[$key], $right), $key . ' and ' . $right);
        }
        // No other role of the site has a right of the plugin.
        foreach (wp_roles()->roles as $role_key => $role) {
            if (isset(self::ROLE_RIGHTS[$role_key])) continue;
            self::assertSame([], array_values(array_filter(array_keys(array_filter($role['capabilities'])), static fn(string $right): bool => str_starts_with($right, 'uop_'))), 'Role ' . $role_key . ' carries rights of the plugin.');
        }
        self::review('rights', self::table('right', 25, array_keys(self::ROLE_COLUMNS), $actual));
    }

    /** One checksum per table of the plugin, plus the accounts and the waiting jobs. */
    private function state(): array {
        global $wpdb;
        $tables = array_map(fn(string $table): string => $this->prefix . $table, array_keys($this->manifest->tables()));
        $state = [];
        foreach ($wpdb->get_results('CHECKSUM TABLE `' . implode('`, `', $tables) . '`', ARRAY_A) as $row) $state[$row['Table']] = $row['Checksum'];
        self::assertCount(count($tables), $state);
        $state['accounts'] = (int) $wpdb->get_var("SELECT COUNT(1) FROM {$wpdb->users}");
        $state['jobs'] = count(as_get_scheduled_actions(['group' => ActionSchedulerQueue::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1], 'ids'));
        return $state;
    }

    /**
     * Every service method that takes an actor, with the cell of the matrix that decides it and a call that
     * changes something. 'prepare' sets up what the call needs, as the administrator, before the state is recorded.
     *
     * @return array<string, array{object: string, action: string, field?: array<string, mixed>, call: callable}>
     */
    private function ways_in(): array {
        $scope = $this->scope();
        $correlation = static fn(): CorrelationId => CorrelationId::generate();
        $people = $this->kernel->get(PersonService::class);
        $links = $this->kernel->get(AccountLinkService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $assignments = $this->kernel->get(AssignmentService::class);
        $relationships = $this->kernel->get(RelationshipService::class);
        $forms = $this->kernel->get(FormService::class);
        $profiles = $this->kernel->get(ProfileService::class);
        $new_form = fn(): PublicId => $forms->create($this->admin, $scope, 'way_' . bin2hex(random_bytes(6)), 'Synthetic Way In', 'event', self::DRAFT, $this->now, $correlation());
        $events = $this->kernel->get(EventService::class);
        $new_date = fn(): PublicId => $events->add_occurrence($this->admin, $scope, self::E1, self::date(), $this->now, $correlation());
        // A profile field of the level "sensitive" with the state a change has to name.
        $new_field = function () use ($profiles, $scope, $correlation): array {
            $field = $profiles->define($this->admin, $scope, ['key' => 'way_' . bin2hex(random_bytes(6)), 'type' => 'text', 'label' => 'Synthetic Way In', 'sensitivity' => 'sensitive'], $this->now, $correlation());
            return [$field, (string) $this->kernel->get(ProfileFieldReadService::class)->field($this->admin, $scope, $field)['state']];
        };
        $consents = $this->kernel->get(ConsentService::class);
        $new_consent = fn(): PublicId => $consents->create($this->admin, $scope, 'way_' . bin2hex(random_bytes(6)), 'Synthetic Way In', $this->now, $correlation());
        return [
            PersonService::class . '::create' => ['object' => 'org', 'action' => 'person.create', 'call' => fn(Actor $actor): callable
                => fn() => $people->create($actor, $scope, 'Synthetic Way In', null, $this->now, $correlation())],
            // Person 1 has an account and delegates: name and address are closed for both, so only a responsibility changes them.
            PersonService::class . '::update' => ['object' => 'p1', 'action' => 'person.edit', 'field' => self::CORE, 'call' => function (Actor $actor) use ($people, $scope, $correlation): callable {
                $version = (int) $this->kernel->get(PersonRepository::class)->find($scope, $this->people['p1'][0])['version'];
                return fn() => $people->update($actor, $scope, $this->people['p1'][0], $version, 'Synthetic p1 ' . bin2hex(random_bytes(3)), null, $this->now, $correlation());
            }],
            AccountLinkService::class . '::link' => ['object' => 'p2', 'action' => 'person.link', 'field' => self::REACH, 'call' => function (Actor $actor) use ($links, $scope, $correlation): callable {
                [$person] = $this->person('A', 'Synthetic Unlinked');
                $account = $this->target_account();
                return fn() => $links->link($actor, $scope, $person, $account, $this->now, $correlation());
            }],
            AccountLinkService::class . '::unlink' => ['object' => 'p2', 'action' => 'person.link', 'call' => function (Actor $actor) use ($links, $scope, $correlation): callable {
                [$person] = $this->person('A', 'Synthetic Linked');
                $links->link($this->admin, $scope, $person, $this->target_account(), $this->now, $correlation());
                return fn() => $links->unlink($actor, $scope, $person, $this->now, $correlation());
            }],
            DelegationService::class . '::grant' => ['object' => 'p2', 'action' => 'delegation.manage', 'field' => self::REACH, 'call' => function (Actor $actor) use ($delegations, $scope, $correlation): callable {
                $account = $this->target_account();
                return fn() => $delegations->grant($actor, $scope, $account, $this->people['p2'][0], 'profile_view', 'organization', 0, null, $this->now, $correlation());
            }],
            DelegationService::class . '::revoke' => ['object' => 'p2', 'action' => 'delegation.revoke', 'call' => function (Actor $actor) use ($delegations, $scope, $correlation): callable {
                $delegation = $delegations->grant($this->admin, $scope, $this->target_account(), $this->people['p2'][0], 'profile_view', 'organization', 0, null, $this->now, $correlation());
                return fn() => $delegations->revoke($actor, $scope, $delegation, $this->now, $correlation());
            }],
            AssignmentService::class . '::grant' => ['object' => 'org', 'action' => 'organization.manage', 'field' => ['class' => 'internal', 'subject_view' => false, 'subject_edit' => false, 'delegate_view' => false, 'delegate_edit' => false], 'call' => function (Actor $actor) use ($assignments, $scope, $correlation): callable {
                $account = $this->target_account();
                return fn() => $assignments->grant($actor, $scope, $account, 'viewer', 'organization', 0, 'internal', $this->now, $correlation());
            }],
            AssignmentService::class . '::revoke' => ['object' => 'org', 'action' => 'organization.manage', 'call' => function (Actor $actor) use ($assignments, $scope, $correlation): callable {
                $account = $this->target_account();
                $assignments->grant($this->admin, $scope, $account, 'viewer', 'organization', 0, 'internal', $this->now, $correlation());
                $id = $this->assignment_id($account);
                return fn() => $assignments->revoke($actor, $scope, $id, $this->now, $correlation());
            }],
            AssignmentService::class . '::revoke_grant' => ['object' => 'org', 'action' => 'organization.manage', 'call' => function (Actor $actor) use ($assignments, $scope, $correlation): callable {
                $account = $this->target_account();
                $assignments->grant($this->admin, $scope, $account, 'viewer', 'event', self::E1, 'internal', $this->now, $correlation());
                return fn() => $assignments->revoke_grant($actor, $scope, $account, 'viewer', 'event', self::E1, $this->now, $correlation());
            }],
            RelationshipService::class . '::create' => ['object' => 'p2', 'action' => 'delegation.manage', 'call' => function (Actor $actor) use ($relationships, $scope, $correlation): callable {
                [$from] = $this->person('A', 'Synthetic Guardian');
                [$to] = $this->person('A', 'Synthetic Ward');
                return fn() => $relationships->create($actor, $scope, $from, $to, 'guardian_of', $this->now, $correlation());
            }],
            RelationshipService::class . '::end' => ['object' => 'p2', 'action' => 'delegation.revoke', 'call' => function (Actor $actor) use ($relationships, $scope, $correlation): callable {
                [$from] = $this->person('A', 'Synthetic Guardian');
                [$to] = $this->person('A', 'Synthetic Ward');
                $relationship = $relationships->create($this->admin, $scope, $from, $to, 'guardian_of', $this->now, $correlation());
                return fn() => $relationships->end($actor, $scope, $relationship, $this->now, $correlation());
            }],
            RepresentationService::class . '::set_up' => ['object' => 'p2', 'action' => 'delegation.manage', 'field' => self::REACH, 'call' => function (Actor $actor) use ($links, $scope, $correlation): callable {
                [$from] = $this->person('A', 'Synthetic Parent');
                [$to] = $this->person('A', 'Synthetic Child');
                $links->link($this->admin, $scope, $from, $this->target_account(), $this->now, $correlation());
                return fn() => $this->kernel->get(RepresentationService::class)->set_up($actor, $scope, $from, $to, 'guardian_of', ['registration_manage', 'profile_edit'], $this->now, $correlation());
            }],
            FormService::class . '::create' => ['object' => 'org', 'action' => 'form.manage', 'call' => fn(Actor $actor): callable
                => fn() => $forms->create($actor, $scope, 'way_' . bin2hex(random_bytes(6)), 'Synthetic Way In', 'event', self::DRAFT, $this->now, $correlation())],
            FormService::class . '::save_draft' => ['object' => 'frm', 'action' => 'form.manage', 'call' => function (Actor $actor) use ($forms, $scope, $correlation, $new_form): callable {
                $form = $new_form();
                return fn() => $forms->save_draft($actor, $scope, $form, 1, self::DRAFT, $this->now, $correlation());
            }],
            FormService::class . '::publish' => ['object' => 'frm', 'action' => 'form.manage', 'call' => function (Actor $actor) use ($forms, $scope, $correlation, $new_form): callable {
                $form = $new_form();
                return fn() => $forms->publish($actor, $scope, $form, 1, $this->now, $correlation());
            }],
            // ADR 320 no. 2: nobody defines, changes or archives a field beyond the own protection level. The field here is "sensitive".
            ProfileService::class . '::define' => ['object' => 'org', 'action' => 'organization.manage', 'field' => self::GUARDED, 'call' => fn(Actor $actor): callable
                => fn() => $profiles->define($actor, $scope, ['key' => 'way_' . bin2hex(random_bytes(6)), 'type' => 'text', 'label' => 'Synthetic Way In', 'sensitivity' => 'sensitive'], $this->now, $correlation())],
            // Lowering the level takes the reach of the level the field has: who does not reach it does not open it either.
            ProfileService::class . '::change' => ['object' => 'org', 'action' => 'organization.manage', 'field' => self::GUARDED, 'call' => function (Actor $actor) use ($profiles, $scope, $correlation, $new_field): callable {
                [$field, $state] = $new_field();
                return fn() => $profiles->change($actor, $scope, $field, $state, ['sensitivity' => 'personal'], $this->now, $correlation());
            }],
            ProfileService::class . '::archive' => ['object' => 'org', 'action' => 'organization.manage', 'field' => self::GUARDED, 'call' => function (Actor $actor) use ($profiles, $scope, $correlation, $new_field): callable {
                [$field] = $new_field();
                return fn() => $profiles->archive($actor, $scope, $field, true, $this->now, $correlation());
            }],
            ConsentService::class . '::create' => ['object' => 'org', 'action' => 'privacy.manage', 'call' => fn(Actor $actor): callable
                => fn() => $consents->create($actor, $scope, 'way_' . bin2hex(random_bytes(6)), 'Synthetic Way In', $this->now, $correlation())],
            ConsentService::class . '::rename' => ['object' => 'org', 'action' => 'privacy.manage', 'call' => function (Actor $actor) use ($consents, $scope, $correlation, $new_consent): callable {
                $consent = $new_consent();
                return fn() => $consents->rename($actor, $scope, $consent, 'Synthetic Renamed', $this->now, $correlation());
            }],
            ConsentService::class . '::publish' => ['object' => 'org', 'action' => 'privacy.manage', 'call' => function (Actor $actor) use ($consents, $scope, $correlation, $new_consent): callable {
                $consent = $new_consent();
                return fn() => $consents->publish($actor, $scope, $consent, 0, self::CONSENT_TEXT, $this->now, $correlation());
            }],
            ConsentService::class . '::archive' => ['object' => 'org', 'action' => 'privacy.manage', 'call' => function (Actor $actor) use ($consents, $scope, $correlation, $new_consent): callable {
                $consent = $new_consent();
                return fn() => $consents->archive($actor, $scope, $consent, true, $this->now, $correlation());
            }],
            // Person 1 has an account and delegates, so every way to a field is used: the person, a delegate and a responsibility.
            ProfileService::class . '::replace_value' => ['object' => 'p1', 'action' => 'person.edit', 'field' => self::FIELDS['f_personal'], 'call' => fn(Actor $actor): callable
                => fn() => $profiles->replace_value($actor, $scope, $this->people['p1'][0], $this->fields['f_personal'][0], 'changed ' . bin2hex(random_bytes(3)), $this->now, $correlation())],
            // A new event is set up by who manages events for the whole organization; event 1 is also managed by who is responsible for it alone.
            EventService::class . '::configure' => ['object' => 'org', 'action' => 'event.manage', 'call' => function (Actor $actor) use ($events, $scope, $correlation): callable {
                $post = $this->event_post();
                return fn() => $events->configure($actor, $scope, $post, 'UTC', $this->now, $correlation());
            }],
            EventService::class . '::save_settings' => ['object' => 'e1', 'action' => 'event.manage', 'call' => function (Actor $actor) use ($events, $scope, $correlation): callable {
                $version = (int) $this->kernel->get(EventRepository::class)->find($scope, self::E1)['version'];
                $settings = ['timezone' => 'UTC', 'registration_open_at' => sprintf('2031-01-01T00:00:%02d+00:00', $version % 60), 'registration_close_at' => null, 'form' => null];
                return fn() => $events->save_settings($actor, $scope, self::E1, $version, $settings, $this->now, $correlation());
            }],
            EventService::class . '::add_occurrence' => ['object' => 'e1', 'action' => 'event.manage', 'call' => fn(Actor $actor): callable
                => fn() => $events->add_occurrence($actor, $scope, self::E1, self::date(), $this->now, $correlation())],
            EventService::class . '::reschedule_occurrence' => ['object' => 'e1', 'action' => 'event.manage', 'call' => function (Actor $actor) use ($events, $scope, $correlation, $new_date): callable {
                $date = $new_date();
                return fn() => $events->reschedule_occurrence($actor, $scope, self::E1, $date, self::date('2031-06-02'), $this->now, $correlation());
            }],
            EventService::class . '::remove_occurrence' => ['object' => 'e1', 'action' => 'event.manage', 'call' => function (Actor $actor) use ($events, $scope, $correlation, $new_date): callable {
                $date = $new_date();
                return fn() => $events->remove_occurrence($actor, $scope, self::E1, $date, $correlation());
            }],
        ];
    }

    private static function date(string $day = '2031-06-01', string $zone = 'UTC', string $offset = '+00:00'): OccurrenceWindow {
        return new OccurrenceWindow($day . 'T10:00:00' . $offset, $day . 'T12:00:00' . $offset, $zone);
    }

    /** A post of the type of events, saved by nobody: it has no settings. */
    private function event_post(string $type = EventPostType::TYPE): int {
        $id = wp_insert_post(['post_type' => $type, 'post_title' => 'Synthetic post', 'post_status' => 'draft'], true);
        self::assertIsInt($id);
        return $id;
    }

    /** M2-10, channel: every way into the plugin decides like the matrix, and a refused call changes nothing. */
    public function test_every_way_in_decides_like_the_matrix_and_a_refusal_leaves_no_trace(): void {
        $ways = $this->ways_in();
        // Reading goes through the projection; test_every_field_class_for_every_account covers it for every account.
        $covered = [...array_keys($ways), ...self::DECISION, ...self::READING, ProjectionService::class . '::project'];
        $found = [];
        $root = dirname(__DIR__, 2) . '/src/Application';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('php' !== $file->getExtension()) continue;
            $class = 'UOP\\Application\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    if ($type instanceof ReflectionNamedType && Actor::class === $type->getName()) $found[] = $class . '::' . $method->getName();
                }
            }
        }
        sort($found);
        sort($covered);
        self::assertSame($covered, array_values(array_unique($found)), 'A service method takes an actor and is not part of the permission matrix (or the matrix names one that is gone). Add it to ways_in().');

        $actors = self::actors();
        $objects = self::objects();
        $audit = fn(): array => $this->db->rows('SELECT id, actor_user_id FROM %i ORDER BY id DESC LIMIT 1', [$this->prefix . 'audit_log']);
        $let_in = 0;
        foreach ($ways as $name => $way) {
            foreach ($actors as $actor_key => $actor) {
                $expected = isset($way['field']) ? self::expect_field($actor, $objects[$way['object']], $way['action'], $way['field']) : self::expect($actor, $objects[$way['object']], $way['action'])['letter'];
                $call = $way['call'](new Actor($this->accounts[$actor_key]));
                $before = $this->state();
                $last = $audit();
                $refused = null;
                try { $call(); } catch (RuntimeException $error) { $refused = $error->getMessage(); }
                if (ctype_upper($expected)) {
                    self::assertNull($refused, $name . ' refused ' . $actor_key . ' (' . $refused . '); the matrix allows it.');
                    $entry = $audit();
                    self::assertGreaterThan((int) $last[0]['id'], (int) $entry[0]['id'], $name . ' as ' . $actor_key . ' left no audit entry.');
                    self::assertSame($this->accounts[$actor_key], (int) $entry[0]['actor_user_id'], $name . ' as ' . $actor_key . ': the audit entry names another account.');
                    ++$let_in;
                } else {
                    self::assertNotNull($refused, $name . ' let ' . $actor_key . ' in; the matrix refuses it (' . $expected . ').');
                    self::assertSame($before, $this->state(), $name . ' refused ' . $actor_key . ' and still changed something.');
                }
            }
        }
        self::assertGreaterThanOrEqual(2 * count($ways), $let_in, 'Every way in is used successfully at least by the administrator and the org manager.');

        // Ways in from outside. The first REST route, admin page, shortcode, block, AJAX action or command that
        // reaches the data of people needs its own rows here: called as every account, compared with the matrix.
        // Known and covered elsewhere, because it is no way to the data of an organization and follows a right of
        // WordPress instead of this matrix: the switch that prepares the full removal of the plugin (ADR 316),
        // tested with every WordPress role in RemovalTest::test_only_who_may_delete_plugins_can_prepare_the_removal.
        // The post type of events brings the screens and REST routes of WordPress for its posts with it. They ask WordPress
        // for rights, and WordPress asks the plugin: test_wordpress_decides_about_event_posts_like_the_matrix.
        // The page "Registration and dates" hands every step to the services: test_the_page_for_events_decides_like_the_matrix.
        // The page "People" hands every step to the services as well: test_the_page_for_people_decides_like_the_matrix.
        // The REST interface announces every address at one place (ADR 318). Each address is asked as every kind of account and
        // compared with this matrix in RestTest::test_every_address_decides_like_the_matrix_before_anything_happens, which also
        // fails for an address nobody asked.
        // The pages "Profile fields" and "Consent texts" hand every step to the services (ADR 320):
        // test_the_page_for_profile_fields_decides_like_the_matrix and test_the_page_for_consent_texts_decides_like_the_matrix.
        // The page "Forms" receives its own forms when it is loaded and hands every step to the services (ADR 321):
        // test_the_page_for_forms_decides_like_the_matrix. The pages "Profile fields" and "Consent texts" do the same since ADR 322 no. 5.
        // The menu of the plugin and its first page (ADR 322 no. 1) read no data of an organization: the page lists the pages an
        // account can open by its rights of WordPress, and each of those decides for itself when it is opened:
        // MenuAndRolesTest::test_the_menu_and_its_first_page_name_only_what_an_account_can_open. The entry "Add event" leads to
        // the page of WordPress for a new post. WordPress adds the entry only for who may create events and the page asks for
        // that right again; both times WordPress asks the plugin:
        // MenuAndRolesTest::test_wordpress_itself_lets_a_manager_open_the_page_for_a_new_event.
        $covered = ['RemovalSwitch.php: admin_post_', 'RestApi.php: register_rest_route', 'AdminMenu.php: add_submenu_page', 'AdminMenu.php: add_menu_page', 'ConsentScreen.php: add_submenu_page', 'EventPostType.php: register_post_type', 'EventScreen.php: add_meta_box', 'EventScreen.php: add_submenu_page',
            'FieldScreen.php: add_submenu_page', 'FormScreen.php: add_submenu_page', 'PersonScreen.php: add_submenu_page'];
        $entrances = [];
        $sources = [dirname(__DIR__, 2) . '/uop-core.php', dirname(__DIR__, 2) . '/uninstall.php'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) $sources[] = $file->getPathname();
        sort($sources);
        foreach ($sources as $path) {
            if (preg_match_all('/register_rest_route|register_post_type|register_taxonomy|add_meta_box|add_(?:sub)?menu_page|add_shortcode|register_block_type|wp_ajax_|admin_post_|WP_CLI::add_command|add_rewrite_rule/', (string) file_get_contents($path), $matches)) {
                foreach (array_unique($matches[0]) as $match) $entrances[] = basename($path) . ': ' . $match;
            }
        }
        self::assertSame($covered, $entrances, 'The plugin has a new way in. Extend the permission matrix by it, or list it here with the test that covers it.');
    }

    /**
     * M2-10: a refusal tells nothing. Whoever may not use a way in gets one and the same answer, whatever account,
     * person, event or entry the call names. Whether any of them exists cannot be learned from the refusal.
     * Only who may act is told what is wrong with the request.
     */
    public function test_a_refusal_does_not_tell_what_exists(): void {
        $scope = $this->scope();
        $new = static fn(): CorrelationId => CorrelationId::generate();
        $people = $this->kernel->get(PersonService::class);
        $links = $this->kernel->get(AccountLinkService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $assignments = $this->kernel->get(AssignmentService::class);
        $relationships = $this->kernel->get(RelationshipService::class);
        $forms = $this->kernel->get(FormService::class);
        $profiles = $this->kernel->get(ProfileService::class);
        [$form, $archived_form, $foreign_form] = [$this->forms['frm'][0], $this->forms['frmZ'][0], $this->forms['frmB'][0]];
        [$p1, $field] = [$this->people['p1'][0], $this->fields['f_personal'][0]];
        $broken = ['schema_version' => 2, 'fields' => 'none'];
        $events = $this->kernel->get(EventService::class);
        $plain = $this->event_post();
        $page = $this->event_post('page');
        $date = $events->add_occurrence($this->admin, $scope, self::E1, self::date(), $this->now, $new());
        $date_elsewhere = $events->add_occurrence($this->admin, $scope, self::E2, self::date(), $this->now, $new());
        $settings = static fn(?PublicId $chosen = null, ?string $open = null): array => ['timezone' => 'UTC', 'registration_open_at' => $open, 'registration_close_at' => null, 'form' => $chosen?->to_string()];
        self::assertFalse(get_user_by('id', self::UNKNOWN_ACCOUNT));

        $account = $this->target_account();
        [$free] = $this->person('A', 'Synthetic Unlinked');
        [$from] = $this->person('A', 'Synthetic Guardian');
        [$to] = $this->person('A', 'Synthetic Ward');
        [$p2, $p3, $other] = [$this->people['p2'][0], $this->people['p3'][0], $this->people['pB'][0]];
        $delegation = $delegations->grant($this->admin, $scope, $account, $p2, 'profile_view', 'organization', 0, null, $this->now, $new());
        $revoked = $delegations->grant($this->admin, $scope, $account, $p2, 'profile_edit', 'organization', 0, null, $this->now, $new());
        $delegations->revoke($this->admin, $scope, $revoked, $this->now, $new());
        $assignments->grant($this->admin, $scope, $account, 'viewer', 'organization', 0, 'internal', $this->now, $new());
        $assignment = $this->assignment_id($account);
        $relationship = $relationships->create($this->admin, $scope, $from, $to, 'guardian_of', $this->now, $new());
        $ended = $relationships->create($this->admin, $scope, $to, $from, 'representative_of', $this->now, $new());
        $relationships->end($this->admin, $scope, $ended, $this->now, $new());
        $representation = $this->kernel->get(RepresentationService::class);
        // 0.3-E: profile fields and consent texts that are there, archived, or belong to another organization.
        $catalog = $this->kernel->get(ProfileFieldReadService::class);
        $state = (string) $catalog->field($this->admin, $scope, $field)['state'];
        $archived_field = $profiles->define($this->admin, $scope, ['key' => 'refusal_archived', 'type' => 'text', 'label' => 'Synthetic Archived'], $this->now, $new());
        self::assertTrue($profiles->archive($this->admin, $scope, $archived_field, true, $this->now, $new()));
        $foreign_field = $profiles->define($this->admin, $this->scope('B'), ['key' => 'refusal_foreign', 'type' => 'text', 'label' => 'Synthetic Foreign'], $this->now, $new());
        $foreign_state = (string) $catalog->field($this->admin, $this->scope('B'), $foreign_field)['state'];
        $consents = $this->kernel->get(ConsentService::class);
        $consent = $consents->create($this->admin, $scope, 'refusal_consent', 'Synthetic Consent', $this->now, $new());
        $consents->publish($this->admin, $scope, $consent, 0, self::CONSENT_TEXT, $this->now, $new());
        $archived_consent = $consents->create($this->admin, $scope, 'refusal_archived', 'Synthetic Archived', $this->now, $new());
        self::assertTrue($consents->archive($this->admin, $scope, $archived_consent, true, $this->now, $new()));
        $foreign_consent = $consents->create($this->admin, $this->scope('B'), 'refusal_foreign', 'Synthetic Foreign', $this->now, $new());
        [$parent] = $this->person('A', 'Synthetic Parent');
        $links->link($this->admin, $scope, $parent, $this->target_account(), $this->now, $new());
        $version = (int) $this->kernel->get(PersonRepository::class)->find($scope, $p2)['version'];

        // The same call with every kind of target. None of them may change the answer for an account that is refused.
        $ways = [
            PersonService::class . '::create' => ['org', 'person.create', fn(Actor $a): array => [
                'a name' => fn() => $people->create($a, $scope, 'Synthetic Refusal', null, $this->now, $new()),
                'no name' => fn() => $people->create($a, $scope, '', null, $this->now, $new()),
                'an address that is none' => fn() => $people->create($a, $scope, 'Synthetic Refusal', 'no address', $this->now, $new()),
            ]],
            PersonService::class . '::update' => ['p2', 'person.edit', fn(Actor $a): array => [
                'person and version exist' => fn() => $people->update($a, $scope, $p2, $version, 'Synthetic Refusal', null, $this->now, $new()),
                'outdated version' => fn() => $people->update($a, $scope, $p2, $version + 7, 'Synthetic Refusal', null, $this->now, $new()),
                'nothing to change' => fn() => $people->update($a, $scope, $p2, $version, 'Synthetic p2', null, $this->now, $new()),
                'no name' => fn() => $people->update($a, $scope, $p2, $version, '', null, $this->now, $new()),
                'an address that is none' => fn() => $people->update($a, $scope, $p2, $version, 'Synthetic Refusal', 'no address', $this->now, $new()),
                'unknown person' => fn() => $people->update($a, $scope, PublicId::generate(), 1, 'Synthetic Refusal', null, $this->now, $new()),
                'archived person' => fn() => $people->update($a, $scope, $p3, 1, 'Synthetic Refusal', null, $this->now, $new()),
                'person of another organization' => fn() => $people->update($a, $scope, $other, 1, 'Synthetic Refusal', null, $this->now, $new()),
            ]],
            AccountLinkService::class . '::link' => ['p2', 'person.link', fn(Actor $a): array => [
                'account and person exist' => fn() => $links->link($a, $scope, $free, $account, $this->now, $new()),
                'unknown account' => fn() => $links->link($a, $scope, $free, self::UNKNOWN_ACCOUNT, $this->now, $new()),
                'own account' => fn() => $links->link($a, $scope, $free, $a->user_id, $this->now, $new()),
                'unknown person' => fn() => $links->link($a, $scope, PublicId::generate(), $account, $this->now, $new()),
                'archived person' => fn() => $links->link($a, $scope, $p3, $account, $this->now, $new()),
                'person of another organization' => fn() => $links->link($a, $scope, $other, $account, $this->now, $new()),
                'account of another person' => fn() => $links->link($a, $scope, $free, $this->accounts['slf'], $this->now, $new()),
            ]],
            AccountLinkService::class . '::unlink' => ['p2', 'person.link', fn(Actor $a): array => [
                'person with an account' => fn() => $links->unlink($a, $scope, $parent, $this->now, $new()),
                'person without an account' => fn() => $links->unlink($a, $scope, $free, $this->now, $new()),
                'unknown person' => fn() => $links->unlink($a, $scope, PublicId::generate(), $this->now, $new()),
                'archived person' => fn() => $links->unlink($a, $scope, $p3, $this->now, $new()),
                'person of another organization' => fn() => $links->unlink($a, $scope, $other, $this->now, $new()),
            ]],
            DelegationService::class . '::grant' => ['p2', 'delegation.manage', fn(Actor $a): array => [
                'account and person exist' => fn() => $delegations->grant($a, $scope, $account, $p2, 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'unknown account' => fn() => $delegations->grant($a, $scope, self::UNKNOWN_ACCOUNT, $p2, 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'own account' => fn() => $delegations->grant($a, $scope, $a->user_id, $p2, 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'unknown person' => fn() => $delegations->grant($a, $scope, $account, PublicId::generate(), 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'archived person' => fn() => $delegations->grant($a, $scope, $account, $p3, 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'person of another organization' => fn() => $delegations->grant($a, $scope, $account, $other, 'registration_manage', 'organization', 0, null, $this->now, $new()),
                'unknown event' => fn() => $delegations->grant($a, $scope, $account, $p2, 'registration_manage', 'event', self::UNKNOWN_EVENT, null, $this->now, $new()),
                'event of another organization' => fn() => $delegations->grant($a, $scope, $account, $p2, 'registration_manage', 'event', self::EB, null, $this->now, $new()),
                'unknown relationship' => fn() => $delegations->grant($a, $scope, $account, $p2, 'registration_manage', 'organization', 0, PublicId::generate(), $this->now, $new()),
                'unknown right' => fn() => $delegations->grant($a, $scope, $account, $p2, 'everything', 'organization', 0, null, $this->now, $new()),
            ]],
            DelegationService::class . '::revoke' => ['p2', 'delegation.revoke', fn(Actor $a): array => [
                'active delegation' => fn() => $delegations->revoke($a, $scope, $delegation, $this->now, $new()),
                'unknown delegation' => fn() => $delegations->revoke($a, $scope, PublicId::generate(), $this->now, $new()),
                'delegation already revoked' => fn() => $delegations->revoke($a, $scope, $revoked, $this->now, $new()),
            ]],
            AssignmentService::class . '::grant' => ['org', 'organization.manage', fn(Actor $a): array => [
                'account exists' => fn() => $assignments->grant($a, $scope, $account, 'staff', 'organization', 0, 'internal', $this->now, $new()),
                'unknown account' => fn() => $assignments->grant($a, $scope, self::UNKNOWN_ACCOUNT, 'staff', 'organization', 0, 'internal', $this->now, $new()),
                'own account' => fn() => $assignments->grant($a, $scope, $a->user_id, 'staff', 'organization', 0, 'internal', $this->now, $new()),
                'unknown role' => fn() => $assignments->grant($a, $scope, $account, 'owner', 'organization', 0, 'internal', $this->now, $new()),
                'limit the role cannot have' => fn() => $assignments->grant($a, $scope, $account, 'staff', 'organization', 0, 'medical', $this->now, $new()),
                'unknown event' => fn() => $assignments->grant($a, $scope, $account, 'staff', 'event', self::UNKNOWN_EVENT, 'internal', $this->now, $new()),
                'event of another organization' => fn() => $assignments->grant($a, $scope, $account, 'staff', 'event', self::EB, 'internal', $this->now, $new()),
            ]],
            AssignmentService::class . '::revoke' => ['org', 'organization.manage', fn(Actor $a): array => [
                'active responsibility' => fn() => $assignments->revoke($a, $scope, $assignment, $this->now, $new()),
                'unknown responsibility' => fn() => $assignments->revoke($a, $scope, 999996, $this->now, $new()),
                'responsibility of another organization' => fn() => $assignments->revoke($a, $scope, $this->assignment_id($this->accounts['mgB'], 'B'), $this->now, $new()),
            ]],
            AssignmentService::class . '::revoke_grant' => ['org', 'organization.manage', fn(Actor $a): array => [
                'active responsibility' => fn() => $assignments->revoke_grant($a, $scope, $account, 'viewer', 'organization', 0, $this->now, $new()),
                'unknown account' => fn() => $assignments->revoke_grant($a, $scope, self::UNKNOWN_ACCOUNT, 'viewer', 'organization', 0, $this->now, $new()),
                'a role the account does not have' => fn() => $assignments->revoke_grant($a, $scope, $account, 'staff', 'organization', 0, $this->now, $new()),
                'unknown role' => fn() => $assignments->revoke_grant($a, $scope, $account, 'owner', 'organization', 0, $this->now, $new()),
                'unknown event' => fn() => $assignments->revoke_grant($a, $scope, $account, 'viewer', 'event', self::UNKNOWN_EVENT, $this->now, $new()),
                'responsibility of another organization' => fn() => $assignments->revoke_grant($a, $scope, $this->accounts['mgB'], 'org_manager', 'organization', 0, $this->now, $new()),
                'responsibility already revoked' => fn() => $assignments->revoke_grant($a, $scope, $this->accounts['mRv'], 'org_manager', 'organization', 0, $this->now, $new()),
            ]],
            RelationshipService::class . '::create' => ['p2', 'delegation.manage', fn(Actor $a): array => [
                'both people exist' => fn() => $relationships->create($a, $scope, $free, $p2, 'guardian_of', $this->now, $new()),
                'unknown first person' => fn() => $relationships->create($a, $scope, PublicId::generate(), $p2, 'guardian_of', $this->now, $new()),
                'unknown second person' => fn() => $relationships->create($a, $scope, $free, PublicId::generate(), 'guardian_of', $this->now, $new()),
                'archived person' => fn() => $relationships->create($a, $scope, $free, $p3, 'guardian_of', $this->now, $new()),
                'person of another organization' => fn() => $relationships->create($a, $scope, $free, $other, 'guardian_of', $this->now, $new()),
                'unknown kind of relationship' => fn() => $relationships->create($a, $scope, $free, $p2, 'owner_of', $this->now, $new()),
                'relationship that exists already' => fn() => $relationships->create($a, $scope, $from, $to, 'guardian_of', $this->now, $new()),
            ]],
            RelationshipService::class . '::end' => ['p2', 'delegation.revoke', fn(Actor $a): array => [
                'active relationship' => fn() => $relationships->end($a, $scope, $relationship, $this->now, $new()),
                'unknown relationship' => fn() => $relationships->end($a, $scope, PublicId::generate(), $this->now, $new()),
                'relationship already ended' => fn() => $relationships->end($a, $scope, $ended, $this->now, $new()),
            ]],
            RepresentationService::class . '::set_up' => ['p2', 'delegation.manage', fn(Actor $a): array => [
                'both people exist' => fn() => $representation->set_up($a, $scope, $parent, $p2, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'unknown representative' => fn() => $representation->set_up($a, $scope, PublicId::generate(), $p2, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'unknown person' => fn() => $representation->set_up($a, $scope, $parent, PublicId::generate(), 'guardian_of', ['registration_manage'], $this->now, $new()),
                'archived person' => fn() => $representation->set_up($a, $scope, $parent, $p3, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'person of another organization' => fn() => $representation->set_up($a, $scope, $parent, $other, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'representative without an account' => fn() => $representation->set_up($a, $scope, $free, $p2, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'the same person twice' => fn() => $representation->set_up($a, $scope, $parent, $parent, 'guardian_of', ['registration_manage'], $this->now, $new()),
                'unknown kind of relationship' => fn() => $representation->set_up($a, $scope, $parent, $p2, 'owner_of', ['registration_manage'], $this->now, $new()),
                'unknown right' => fn() => $representation->set_up($a, $scope, $parent, $p2, 'guardian_of', ['everything'], $this->now, $new()),
                'no right' => fn() => $representation->set_up($a, $scope, $parent, $p2, 'guardian_of', [], $this->now, $new()),
            ]],
            FormService::class . '::create' => ['org', 'form.manage', fn(Actor $a): array => [
                'a new key' => fn() => $forms->create($a, $scope, 'refusal_' . bin2hex(random_bytes(4)), 'Synthetic Refusal', 'event', self::DRAFT, $this->now, $new()),
                'a key that is taken' => fn() => $forms->create($a, $scope, 'form_frm', 'Synthetic Refusal', 'event', self::DRAFT, $this->now, $new()),
                'the key of an archived form' => fn() => $forms->create($a, $scope, 'form_frmz', 'Synthetic Refusal', 'event', self::DRAFT, $this->now, $new()),
                'no valid key' => fn() => $forms->create($a, $scope, 'Not A Key', '', 'nothing', self::DRAFT, $this->now, $new()),
                'no valid draft' => fn() => $forms->create($a, $scope, 'refusal_' . bin2hex(random_bytes(4)), 'Synthetic Refusal', 'event', $broken, $this->now, $new()),
            ]],
            FormService::class . '::save_draft' => ['frm', 'form.manage', fn(Actor $a): array => [
                'form and revision exist' => fn() => $forms->save_draft($a, $scope, $form, 1, self::DRAFT, $this->now, $new()),
                'outdated revision' => fn() => $forms->save_draft($a, $scope, $form, 7, self::DRAFT, $this->now, $new()),
                'unknown form' => fn() => $forms->save_draft($a, $scope, PublicId::generate(), 1, self::DRAFT, $this->now, $new()),
                'archived form' => fn() => $forms->save_draft($a, $scope, $archived_form, 1, self::DRAFT, $this->now, $new()),
                'form of another organization' => fn() => $forms->save_draft($a, $scope, $foreign_form, 1, self::DRAFT, $this->now, $new()),
                'no valid draft' => fn() => $forms->save_draft($a, $scope, $form, 1, $broken, $this->now, $new()),
            ]],
            FormService::class . '::publish' => ['frm', 'form.manage', fn(Actor $a): array => [
                'form and revision exist' => fn() => $forms->publish($a, $scope, $form, 1, $this->now, $new()),
                'outdated revision' => fn() => $forms->publish($a, $scope, $form, 7, $this->now, $new()),
                'unknown form' => fn() => $forms->publish($a, $scope, PublicId::generate(), 1, $this->now, $new()),
                'archived form' => fn() => $forms->publish($a, $scope, $archived_form, 1, $this->now, $new()),
                'form of another organization' => fn() => $forms->publish($a, $scope, $foreign_form, 1, $this->now, $new()),
            ]],
            ProfileService::class . '::define' => ['org', 'organization.manage', fn(Actor $a): array => [
                'a new key' => fn() => $profiles->define($a, $scope, ['key' => 'refusal_' . bin2hex(random_bytes(4)), 'type' => 'text', 'label' => 'Synthetic Refusal'], $this->now, $new()),
                'a key that is taken' => fn() => $profiles->define($a, $scope, ['key' => 'f_personal', 'type' => 'text', 'label' => 'Synthetic Refusal'], $this->now, $new()),
                'no valid definition' => fn() => $profiles->define($a, $scope, ['key' => 'Not A Key', 'type' => 'nothing'], $this->now, $new()),
                'a date of birth the person may change' => fn() => $profiles->define($a, $scope, ['key' => 'date_of_birth', 'type' => 'date', 'label' => 'Synthetic Refusal'], $this->now, $new()),
            ]],
            ProfileService::class . '::change' => ['org', 'organization.manage', fn(Actor $a): array => [
                'field and state exist' => fn() => $profiles->change($a, $scope, $field, $state, ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'outdated state' => fn() => $profiles->change($a, $scope, $field, 'outdated', ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'unknown field' => fn() => $profiles->change($a, $scope, PublicId::generate(), $state, ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'archived field' => fn() => $profiles->change($a, $scope, $archived_field, $state, ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'field of another organization' => fn() => $profiles->change($a, $scope, $foreign_field, $foreign_state, ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'a field beyond every reach' => fn() => $profiles->change($a, $scope, $this->fields['f_unknown'][0], $state, ['label' => 'Synthetic Refusal'], $this->now, $new()),
                'a medical field' => fn() => $profiles->change($a, $scope, $this->fields['f_medical'][0], $state, ['sensitivity' => 'public'], $this->now, $new()),
                'key and type' => fn() => $profiles->change($a, $scope, $field, $state, ['key' => 'other', 'type' => 'date'], $this->now, $new()),
                'no valid definition' => fn() => $profiles->change($a, $scope, $field, $state, ['label' => '', 'sensitivity' => 'nothing'], $this->now, $new()),
            ]],
            ProfileService::class . '::archive' => ['org', 'organization.manage', fn(Actor $a): array => [
                'field exists' => fn() => $profiles->archive($a, $scope, $field, true, $this->now, $new()),
                'field is archived' => fn() => $profiles->archive($a, $scope, $archived_field, false, $this->now, $new()),
                'nothing to do' => fn() => $profiles->archive($a, $scope, $field, false, $this->now, $new()),
                'unknown field' => fn() => $profiles->archive($a, $scope, PublicId::generate(), true, $this->now, $new()),
                'field of another organization' => fn() => $profiles->archive($a, $scope, $foreign_field, true, $this->now, $new()),
                'a medical field' => fn() => $profiles->archive($a, $scope, $this->fields['f_medical'][0], true, $this->now, $new()),
            ]],
            ConsentService::class . '::create' => ['org', 'privacy.manage', fn(Actor $a): array => [
                'a new key' => fn() => $consents->create($a, $scope, 'refusal_' . bin2hex(random_bytes(4)), 'Synthetic Refusal', $this->now, $new()),
                'a key that is taken' => fn() => $consents->create($a, $scope, 'refusal_consent', 'Synthetic Refusal', $this->now, $new()),
                'the key of an archived consent text' => fn() => $consents->create($a, $scope, 'refusal_archived', 'Synthetic Refusal', $this->now, $new()),
                'no valid key' => fn() => $consents->create($a, $scope, 'Not A Key', 'Synthetic Refusal', $this->now, $new()),
                'no valid title' => fn() => $consents->create($a, $scope, 'refusal_' . bin2hex(random_bytes(4)), '', $this->now, $new()),
            ]],
            ConsentService::class . '::rename' => ['org', 'privacy.manage', fn(Actor $a): array => [
                'consent text exists' => fn() => $consents->rename($a, $scope, $consent, 'Synthetic Refusal', $this->now, $new()),
                'the same title' => fn() => $consents->rename($a, $scope, $consent, 'Synthetic Consent', $this->now, $new()),
                'unknown consent text' => fn() => $consents->rename($a, $scope, PublicId::generate(), 'Synthetic Refusal', $this->now, $new()),
                'archived consent text' => fn() => $consents->rename($a, $scope, $archived_consent, 'Synthetic Refusal', $this->now, $new()),
                'consent text of another organization' => fn() => $consents->rename($a, $scope, $foreign_consent, 'Synthetic Refusal', $this->now, $new()),
                'no valid title' => fn() => $consents->rename($a, $scope, $consent, "two\nlines", $this->now, $new()),
            ]],
            ConsentService::class . '::publish' => ['org', 'privacy.manage', fn(Actor $a): array => [
                'consent text and version exist' => fn() => $consents->publish($a, $scope, $consent, 1, self::CONSENT_TEXT . ' Changed.', $this->now, $new()),
                'outdated version' => fn() => $consents->publish($a, $scope, $consent, 0, self::CONSENT_TEXT . ' Changed.', $this->now, $new()),
                'the same text' => fn() => $consents->publish($a, $scope, $consent, 1, self::CONSENT_TEXT, $this->now, $new()),
                'unknown consent text' => fn() => $consents->publish($a, $scope, PublicId::generate(), 0, self::CONSENT_TEXT, $this->now, $new()),
                'archived consent text' => fn() => $consents->publish($a, $scope, $archived_consent, 0, self::CONSENT_TEXT, $this->now, $new()),
                'consent text of another organization' => fn() => $consents->publish($a, $scope, $foreign_consent, 0, self::CONSENT_TEXT, $this->now, $new()),
                'no valid text' => fn() => $consents->publish($a, $scope, $consent, 1, '<b>short</b>', $this->now, $new()),
            ]],
            ConsentService::class . '::archive' => ['org', 'privacy.manage', fn(Actor $a): array => [
                'consent text exists' => fn() => $consents->archive($a, $scope, $consent, true, $this->now, $new()),
                'consent text is archived' => fn() => $consents->archive($a, $scope, $archived_consent, false, $this->now, $new()),
                'nothing to do' => fn() => $consents->archive($a, $scope, $consent, false, $this->now, $new()),
                'unknown consent text' => fn() => $consents->archive($a, $scope, PublicId::generate(), true, $this->now, $new()),
                'consent text of another organization' => fn() => $consents->archive($a, $scope, $foreign_consent, true, $this->now, $new()),
            ]],
            ProfileService::class . '::replace_value' => ['p1', 'person.edit', fn(Actor $a): array => [
                'person and field exist' => fn() => $profiles->replace_value($a, $scope, $p1, $field, 'refusal', $this->now, $new()),
                'unknown person' => fn() => $profiles->replace_value($a, $scope, PublicId::generate(), $field, 'refusal', $this->now, $new()),
                'unknown field' => fn() => $profiles->replace_value($a, $scope, $p1, PublicId::generate(), 'refusal', $this->now, $new()),
                'archived person' => fn() => $profiles->replace_value($a, $scope, $p3, $field, 'refusal', $this->now, $new()),
                'person of another organization' => fn() => $profiles->replace_value($a, $scope, $other, $field, 'refusal', $this->now, $new()),
                'a field of a class nobody may change' => fn() => $profiles->replace_value($a, $scope, $p1, $this->fields['f_unknown'][0], 'refusal', $this->now, $new()),
                'a value that does not fit the field' => fn() => $profiles->replace_value($a, $scope, $p1, $field, ['refusal'], $this->now, $new()),
            ]],
            EventService::class . '::configure' => ['org', 'event.manage', fn(Actor $a): array => [
                'a post without settings' => fn() => $events->configure($a, $scope, $plain, 'UTC', $this->now, $new()),
                'an event that is set up' => fn() => $events->configure($a, $scope, self::E1, 'UTC', $this->now, $new()),
                'an event of another organization' => fn() => $events->configure($a, $scope, self::EB, 'UTC', $this->now, $new()),
                'a page' => fn() => $events->configure($a, $scope, $page, 'UTC', $this->now, $new()),
                'no post' => fn() => $events->configure($a, $scope, self::UNKNOWN_EVENT, 'UTC', $this->now, $new()),
                'an unknown time zone' => fn() => $events->configure($a, $scope, $plain, 'Nowhere/Else', $this->now, $new()),
            ]],
            EventService::class . '::save_settings' => ['e1', 'event.manage', fn(Actor $a): array => [
                'event and version exist' => fn() => $events->save_settings($a, $scope, self::E1, 1, $settings(null, '2031-01-01T00:00:00+00:00'), $this->now, $new()),
                'outdated version' => fn() => $events->save_settings($a, $scope, self::E1, 7, $settings(), $this->now, $new()),
                'unknown event' => fn() => $events->save_settings($a, $scope, self::UNKNOWN_EVENT, 1, $settings(), $this->now, $new()),
                'event of another organization' => fn() => $events->save_settings($a, $scope, self::EB, 1, $settings(), $this->now, $new()),
                'a post without settings' => fn() => $events->save_settings($a, $scope, $plain, 1, $settings(), $this->now, $new()),
                'a form' => fn() => $events->save_settings($a, $scope, self::E1, 1, $settings($form), $this->now, $new()),
                'an unknown form' => fn() => $events->save_settings($a, $scope, self::E1, 1, $settings(PublicId::generate()), $this->now, $new()),
                'a form of another organization' => fn() => $events->save_settings($a, $scope, self::E1, 1, $settings($foreign_form), $this->now, $new()),
                'no valid settings' => fn() => $events->save_settings($a, $scope, self::E1, 1, ['timezone' => 'UTC'], $this->now, $new()),
                'no valid time' => fn() => $events->save_settings($a, $scope, self::E1, 1, $settings(null, 'tomorrow'), $this->now, $new()),
            ]],
            EventService::class . '::add_occurrence' => ['e1', 'event.manage', fn(Actor $a): array => [
                'the event exists' => fn() => $events->add_occurrence($a, $scope, self::E1, self::date(), $this->now, $new()),
                'unknown event' => fn() => $events->add_occurrence($a, $scope, self::UNKNOWN_EVENT, self::date(), $this->now, $new()),
                'event of another organization' => fn() => $events->add_occurrence($a, $scope, self::EB, self::date(), $this->now, $new()),
                'a post without settings' => fn() => $events->add_occurrence($a, $scope, $plain, self::date(), $this->now, $new()),
                'a date in another time zone' => fn() => $events->add_occurrence($a, $scope, self::E1, self::date('2031-06-01', 'Europe/Berlin', '+02:00'), $this->now, $new()),
            ]],
            EventService::class . '::reschedule_occurrence' => ['e1', 'event.manage', fn(Actor $a): array => [
                'event and date exist' => fn() => $events->reschedule_occurrence($a, $scope, self::E1, $date, self::date('2031-06-03'), $this->now, $new()),
                'the times the date has' => fn() => $events->reschedule_occurrence($a, $scope, self::E1, $date, self::date(), $this->now, $new()),
                'unknown event' => fn() => $events->reschedule_occurrence($a, $scope, self::UNKNOWN_EVENT, $date, self::date('2031-06-03'), $this->now, $new()),
                'event of another organization' => fn() => $events->reschedule_occurrence($a, $scope, self::EB, $date, self::date('2031-06-03'), $this->now, $new()),
                'unknown date' => fn() => $events->reschedule_occurrence($a, $scope, self::E1, PublicId::generate(), self::date('2031-06-03'), $this->now, $new()),
                'a date of another event' => fn() => $events->reschedule_occurrence($a, $scope, self::E1, $date_elsewhere, self::date('2031-06-03'), $this->now, $new()),
                'a date in another time zone' => fn() => $events->reschedule_occurrence($a, $scope, self::E1, $date, self::date('2031-06-03', 'Europe/Berlin', '+02:00'), $this->now, $new()),
            ]],
            EventService::class . '::remove_occurrence' => ['e1', 'event.manage', fn(Actor $a): array => [
                'event and date exist' => fn() => $events->remove_occurrence($a, $scope, self::E1, $date, $new()),
                'unknown event' => fn() => $events->remove_occurrence($a, $scope, self::UNKNOWN_EVENT, $date, $new()),
                'event of another organization' => fn() => $events->remove_occurrence($a, $scope, self::EB, $date, $new()),
                'unknown date' => fn() => $events->remove_occurrence($a, $scope, self::E1, PublicId::generate(), $new()),
                'a date of another event' => fn() => $events->remove_occurrence($a, $scope, self::E1, $date_elsewhere, $new()),
            ]],
        ];
        self::assertSame(array_keys($this->ways_in()), array_keys($ways), 'Every way in that changes something is asked with every kind of target.');

        $answer = static function (callable $call): string {
            try {
                $call();
            } catch (\Throwable $error) {
                return $error::class . ': ' . $error->getMessage();
            }
            return 'let in';
        };
        $objects = self::objects();
        $refused = 0;
        $described = $this->ways_in();
        foreach ($ways as $name => [$object, $action, $calls]) {
            // Giving an account access takes the reach of a delegate (ADR 315 no. 17): who lacks it is refused like everybody else.
            $reach = self::REACH === ($described[$name]['field'] ?? null);
            foreach (self::actors() as $actor_key => $actor) {
                if (ctype_upper($reach ? self::expect_field($actor, $objects[$object], $action, self::REACH) : self::expect($actor, $objects[$object], $action)['letter'])) continue;
                $before = $this->state();
                $answers = array_map($answer, $calls(new Actor($this->accounts[$actor_key])));
                self::assertNotContains('let in', $answers, $name . ' let ' . $actor_key . ' in.');
                self::assertCount(1, array_unique($answers), $name . ' answers ' . $actor_key . ', who may not use it, differently depending on the target: ' . var_export($answers, true));
                // The services of 0.3.0 name the refusal as what it is; the older ones answer with the general error.
                $new_service = str_starts_with($name, FormService::class) || str_starts_with($name, ProfileService::class) || str_starts_with($name, EventService::class) || str_starts_with($name, ConsentService::class)
                    || in_array($name, [PersonService::class . '::update', RepresentationService::class . '::set_up'], true);
                self::assertStringStartsWith(($new_service ? AccessDeniedException::class : RuntimeException::class) . ': ', (string) reset($answers), $name . ' as ' . $actor_key);
                self::assertSame($before, $this->state(), $name . ' refused ' . $actor_key . ' and still changed something.');
                ++$refused;
            }
        }
        self::assertGreaterThan(20 * count($ways), $refused);

        // Who may act is told what is wrong with the request; the refusals above are not all one text for everybody.
        self::assertSame(RuntimeException::class . ': Unknown WordPress account.', $answer(fn() => $links->link($this->admin, $scope, $free, self::UNKNOWN_ACCOUNT, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Unknown delegate account.', $answer(fn() => $delegations->grant($this->admin, $scope, self::UNKNOWN_ACCOUNT, $p2, 'profile_view', 'organization', 0, null, $this->now, $new())));
        $manager = new Actor($this->accounts['mgr']);
        self::assertSame(RuntimeException::class . ': Linking the own account needs a second manager.', $answer(fn() => $links->link($manager, $scope, $free, $manager->user_id, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': A delegation to the own account needs a second manager.', $answer(fn() => $delegations->grant($manager, $scope, $manager->user_id, $p2, 'profile_view', 'organization', 0, null, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Form unavailable.', $answer(fn() => $forms->publish($manager, $scope, $foreign_form, 1, $this->now, $new())));
        self::assertSame(ConflictException::class . ': Stale form draft revision.', $answer(fn() => $forms->save_draft($manager, $scope, $form, 7, self::DRAFT, $this->now, $new())));
        self::assertSame(ConflictException::class . ': A form with this key exists.', $answer(fn() => $forms->create($manager, $scope, 'form_frmz', 'Synthetic Refusal', 'event', self::DRAFT, $this->now, $new())));
        self::assertSame(ConflictException::class . ': A profile field with this key exists.', $answer(fn() => $profiles->define($manager, $scope, ['key' => 'f_personal', 'type' => 'text', 'label' => 'Synthetic Refusal'], $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Profile field unavailable.', $answer(fn() => $profiles->replace_value($manager, $scope, $other, $field, 'refusal', $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Event unavailable.', $answer(fn() => $events->add_occurrence($manager, $scope, self::EB, self::date(), $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Event post unavailable.', $answer(fn() => $events->configure($manager, $scope, $page, 'UTC', $this->now, $new())));
        self::assertSame(ConflictException::class . ': The event is set up already.', $answer(fn() => $events->configure($manager, $scope, self::EB, 'UTC', $this->now, $new())));
        self::assertSame(ConflictException::class . ': Stale event settings version.', $answer(fn() => $events->save_settings($manager, $scope, self::E1, 7, $settings(), $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Date unavailable.', $answer(fn() => $events->remove_occurrence($manager, $scope, self::E1, $date_elsewhere, $new())));
        // 0.3-E: profile fields and consent texts. Who manages them is told what is wrong; a field or text of another organization is "not there".
        self::assertSame(ConflictException::class . ': Stale profile field.', $answer(fn() => $profiles->change($manager, $scope, $field, 'outdated', ['label' => ''], $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Profile field unavailable.', $answer(fn() => $profiles->change($manager, $scope, $foreign_field, $foreign_state, ['label' => 'Synthetic Refusal'], $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Profile field unavailable.', $answer(fn() => $profiles->change($manager, $scope, $archived_field, $state, ['label' => 'Synthetic Refusal'], $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Profile field unavailable.', $answer(fn() => $profiles->archive($manager, $scope, $foreign_field, true, $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Key and type of a profile field do not change.', $answer(fn() => $profiles->change($manager, $scope, $field, $state, ['type' => 'date'], $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Profile definition beyond the own protection level.', $answer(fn() => $profiles->change($manager, $scope, $this->fields['f_unknown'][0], $state, ['label' => 'Synthetic Refusal'], $this->now, $new())), 'A class nobody knows is reached by nobody.');
        // ADR 320 no. 2: who manages the organization up to "personal" is told that the field is beyond the own level, before anything else.
        $limited = new Actor($this->accounts['mgP']);
        $before = $this->state();
        self::assertSame(AccessDeniedException::class . ': Profile definition beyond the own protection level.', $answer(fn() => $profiles->change($limited, $scope, $this->fields['f_medical'][0], 'outdated', ['sensitivity' => 'public'], $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Profile definition beyond the own protection level.', $answer(fn() => $profiles->change($limited, $scope, $field, $state, ['sensitivity' => 'sensitive'], $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Profile definition beyond the own protection level.', $answer(fn() => $profiles->archive($limited, $scope, $this->fields['f_medical'][0], true, $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Profile definition beyond the own protection level.', $answer(fn() => $profiles->define($limited, $scope, ['key' => 'refusal_' . bin2hex(random_bytes(4)), 'type' => 'text', 'label' => 'Synthetic Refusal', 'sensitivity' => 'medical'], $this->now, $new())));
        self::assertSame($before, $this->state(), 'A field beyond the own protection level was touched.');
        self::assertSame(ConflictException::class . ': A consent text with this key exists.', $answer(fn() => $consents->create($manager, $scope, 'refusal_archived', 'Synthetic Refusal', $this->now, $new())));
        self::assertSame(ConflictException::class . ': Stale consent text.', $answer(fn() => $consents->publish($manager, $scope, $consent, 0, self::CONSENT_TEXT . ' Changed.', $this->now, $new())));
        self::assertSame(RuntimeException::class . ': The consent text has not changed.', $answer(fn() => $consents->publish($manager, $scope, $consent, 1, self::CONSENT_TEXT, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Consent text unavailable.', $answer(fn() => $consents->publish($manager, $scope, $foreign_consent, 0, self::CONSENT_TEXT, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Consent text unavailable.', $answer(fn() => $consents->rename($manager, $scope, $archived_consent, 'Synthetic Refusal', $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Invalid consent text.', $answer(fn() => $consents->publish($manager, $scope, $consent, 1, '<b>short</b>', $this->now, $new())));
        // 0.3-D: people. Who worked from an old state is told that first; a person of another organization is "not there".
        self::assertSame(ConflictException::class . ': Stale person version.', $answer(fn() => $people->update($manager, $scope, $p2, $version + 7, '', 'no address', $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Invalid person display name.', $answer(fn() => $people->update($manager, $scope, $p2, $version, '', null, $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Invalid person e-mail address.', $answer(fn() => $people->update($manager, $scope, $p2, $version, 'Synthetic Refusal', 'no address', $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Person unavailable.', $answer(fn() => $people->update($manager, $scope, $other, 1, 'Synthetic Refusal', null, $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Person access denied.', $answer(fn() => $people->update($manager, $scope, $p3, 1, 'Synthetic Refusal', null, $this->now, $new())), 'An archived person is read only.');
        self::assertSame(ConflictException::class . ': The account is linked to another person.', $answer(fn() => $links->link($manager, $scope, $free, $this->accounts['slf'], $this->now, $new())));
        self::assertSame(ConflictException::class . ': Person has no linked account.', $answer(fn() => $links->unlink($manager, $scope, $free, $this->now, $new())));
        self::assertSame(RuntimeException::class . ': Assignment revocation not permitted.', $answer(fn() => $assignments->revoke_grant($manager, $scope, $account, 'staff', 'organization', 0, $this->now, $new())));
        self::assertSame(ConflictException::class . ': The representative has no linked account.', $answer(fn() => $representation->set_up($manager, $scope, $free, $p2, 'guardian_of', ['registration_manage'], $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Invalid representation.', $answer(fn() => $representation->set_up($manager, $scope, $parent, $p2, 'guardian_of', ['registration_manage', 'everything'], $this->now, $new())));
        self::assertSame(\InvalidArgumentException::class . ': Invalid representation.', $answer(fn() => $representation->set_up($manager, $scope, $parent, $parent, 'guardian_of', ['registration_manage'], $this->now, $new())));
        // Nobody sets up their own account as the representative (ADR 315 no. 9); the administrator of the website is exempt.
        [$manager_person] = $this->person('A', 'Synthetic Manager');
        $links->link($this->admin, $scope, $manager_person, $manager->user_id, $this->now, $new());
        $before = $this->state();
        self::assertSame(AccessDeniedException::class . ': A delegation to the own account needs a second manager.', $answer(fn() => $representation->set_up($manager, $scope, $manager_person, $p2, 'guardian_of', ['registration_manage'], $this->now, $new())));
        self::assertSame($before, $this->state(), 'The refused representation left a relationship behind.');
        [$admin_person] = $this->person('A', 'Synthetic Administrator');
        $links->link($this->admin, $scope, $admin_person, $this->admin->user_id, $this->now, $new());
        self::assertSame('let in', $answer(fn() => $representation->set_up($this->admin, $scope, $admin_person, $p2, 'guardian_of', ['registration_manage'], $this->now, $new())));
        // Who is responsible for event 1 alone runs it and is refused like anybody when the request chooses a form.
        $single = new Actor($this->accounts['ev1']);
        self::assertSame(AccessDeniedException::class . ': Event access denied.', $answer(fn() => $events->save_settings($single, $scope, self::E1, 1, $settings($form), $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Event access denied.', $answer(fn() => $events->save_settings($single, $scope, self::E1, 1, $settings(PublicId::generate()), $this->now, $new())));
        self::assertSame(AccessDeniedException::class . ': Event access denied.', $answer(fn() => $events->save_settings($single, $scope, self::E2, 1, $settings(), $this->now, $new())));
    }

    /**
     * 0.3-A: every way of reading that takes an actor shows exactly what the matrix allows, in the organization
     * the request names, and leaves no trace.
     */
    public function test_every_way_of_reading_decides_like_the_matrix(): void {
        $objects = self::objects();
        $forms = $this->kernel->get(FormReadService::class);
        $profiles = $this->kernel->get(ProfileReadService::class);
        $allows = static fn(array $actor, array $object, string $action): bool => ctype_upper(self::expect($actor, $object, $action)['letter']);
        // Organization => [its description for the rules, its open forms].
        $lists = ['A' => [['org' => 'A'], ['frm']], 'B' => [['org' => 'B'], ['frmB']], 'C' => [['org' => 'C', 'archived' => true], []], 'X' => [['org' => 'X'], []]];
        // Organization the request names, form, and the object of the matrix; null when the form is not there for anybody.
        $single = [['A', 'frm', 'frm'], ['B', 'frmB', 'frmB'], ['A', 'frmZ', null], ['A', 'frmB', null], ['B', 'frm', null], ['C', 'frm', null], ['X', 'frm', null]];
        // Organization the request names, person, and the object of the matrix.
        $people = [['A', 'p1', 'p1'], ['A', 'p2', 'p2'], ['B', 'pB', 'pB'], ['C', 'pC', 'pC'], ['A', 'pB', null], ['B', 'p1', null], ['X', 'p1', null],
            // Stricter than the rules: the profile of an archived person is not offered for reading yet, not even to those who could still see the person.
            ['A', 'p3', null]];
        $events = $this->kernel->get(EventReadService::class);
        $this->kernel->get(EventService::class)->add_occurrence($this->admin, $this->scope(), self::E1, self::date(), $this->now, CorrelationId::generate());
        // Organization the request names, event, and whether the organization has it.
        $settings = [['A', self::E1, true], ['A', self::E2, true], ['B', self::EB, true], ['A', self::EB, false], ['B', self::E1, false], ['A', self::UNKNOWN_EVENT, false], ['C', self::E1, false], ['X', self::E1, false]];
        $directory = $this->kernel->get(PersonReadService::class);
        // Organization => the people it has, by name; the list is in the order of the names.
        $members = ['A' => ['p1', 'p2', 'p3'], 'B' => ['pB'], 'C' => ['pC'], 'X' => []];
        // Organization the request names, person, and the object of the matrix. An archived person is still shown: nothing about them can be changed.
        $cards = [['A', 'p1', 'p1'], ['A', 'p2', 'p2'], ['A', 'p3', 'p3'], ['B', 'pB', 'pB'], ['C', 'pC', 'pC'], ['A', 'pB', null], ['B', 'p1', null], ['X', 'p1', null]];
        // Person => the actor whose account is linked to it.
        $linked = ['p1' => 'slf', 'p2' => 'stP', 'p3' => 'sl3'];
        $core = static fn(array $actor, array $object, string $action): bool => ctype_upper(self::expect_field($actor, $object, $action, self::CORE));
        // 0.3-E: the definitions of profile fields and the consent texts. Organization A has a field of every kind;
        // A and B get a consent text each, the one of A with two versions.
        $catalog = $this->kernel->get(ProfileFieldReadService::class);
        $texts = $this->kernel->get(ConsentReadService::class);
        $consents = $this->kernel->get(ConsentService::class);
        $written = [];
        foreach (['A' => 2, 'B' => 1] as $organization => $versions) {
            $written[$organization] = $consents->create($this->admin, $this->scope($organization), 'reading_' . strtolower($organization), 'Synthetic ' . $organization, $this->now, CorrelationId::generate());
            for ($version = 0; $version < $versions; ++$version) $consents->publish($this->admin, $this->scope($organization), $written[$organization], $version, self::CONSENT_TEXT . ' Version ' . $version . '.', $this->now, CorrelationId::generate());
        }
        // Both open forms have a published version and a draft that says something else since.
        foreach (['frm' => 'A', 'frmB' => 'B'] as $key => $organization) {
            $this->kernel->get(FormService::class)->publish($this->admin, $this->scope($organization), $this->forms[$key][0], 1, $this->now, CorrelationId::generate());
            $this->kernel->get(FormService::class)->save_draft($this->admin, $this->scope($organization), $this->forms[$key][0], 1, ['schema_version' => 1, 'fields' => []], $this->now, CorrelationId::generate());
        }
        $field_keys = array_keys(self::FIELDS);
        sort($field_keys);
        $levels = ['public', 'internal', 'personal', 'sensitive', 'medical'];
        $before = $this->state();
        $shown = ['lists' => 0, 'forms' => 0, 'profiles' => 0, 'fields' => 0, 'events' => 0, 'dates' => 0, 'directories' => 0, 'cards' => 0, 'names' => 0, 'accounts' => 0, 'definitions' => 0, 'changeable' => 0, 'consents' => 0, 'texts' => 0];
        foreach (self::actors() as $actor_key => $actor) {
            $account = new Actor($this->accounts[$actor_key]);
            foreach ($lists as $organization => [$description, $open]) {
                $listed = null;
                try { $listed = array_column($forms->page($account, $this->scope($organization))['items'], 'public_id'); } catch (AccessDeniedException) {}
                $expected = $allows($actor, $description, 'form.manage') ? array_map(fn(string $form): string => $this->forms[$form][0]->to_string(), $open) : null;
                self::assertSame($expected, $listed, 'List of forms of ' . $organization . ' as ' . $actor_key);
                self::assertSame(null !== $expected, $forms->may_manage($account, $this->scope($organization)), 'Forms of ' . $organization . ' as ' . $actor_key);
                $shown['lists'] += null === $listed ? 0 : 1;
            }
            foreach ($single as [$organization, $form, $object]) {
                $read = $forms->form($account, $this->scope($organization), $this->forms[$form][0]);
                $expected = null !== $object && $allows($actor, $objects[$object], 'form.manage') ? $this->forms[$form][0]->to_string() : null;
                self::assertSame($expected, $read['public_id'] ?? null, 'Form ' . $form . ' in ' . $organization . ' as ' . $actor_key);
                self::assertSame(null !== $expected, $forms->draft_differs($account, $this->scope($organization), $this->forms[$form][0]), 'Draft of ' . $form . ' in ' . $organization . ' as ' . $actor_key);
                // Asked beforehand, a form that is not there counts like the forms of the organization as a whole: who manages those learns that there is none.
                $may = null !== $object ? $allows($actor, $objects[$object], 'form.manage') : $allows($actor, $lists[$organization][0], 'form.manage');
                self::assertSame($may, $forms->may_manage($account, $this->scope($organization), $this->forms[$form][0]), 'Form ' . $form . ' in ' . $organization . ' as ' . $actor_key);
                $shown['forms'] += null === $read ? 0 : 1;
            }
            foreach ($people as [$organization, $person, $object]) {
                $profile = $profiles->profile($account, $this->scope($organization), $this->people[$person][0]);
                $expected = null;
                if (null !== $object && $allows($actor, $objects[$object], 'person.view')) {
                    $expected = [];
                    // Organization A has a stored field of every kind; only person 1 has values.
                    foreach ('A' === $organization ? self::FIELDS : [] as $field_key => $field) {
                        if (ctype_upper(self::expect_field($actor, $objects[$object], 'person.view', $field))) $expected[$field_key] = 'p1' === $person ? 'synthetic' : null;
                    }
                }
                self::assertSame($expected, null === $profile ? null : $profile['fields'], 'Profile of ' . $person . ' in ' . $organization . ' as ' . $actor_key);
                $shown['profiles'] += null === $profile ? 0 : 1;
                $shown['fields'] += count($profile['fields'] ?? []);
            }
            foreach ($lists as $organization => [$description]) {
                $place = $organization . ' as ' . $actor_key;
                $scope = $this->scope($organization);
                // Profile fields are defined by who manages the organization and read also by who manages its forms: a form asks for them.
                $defines = $allows($actor, $description, 'organization.manage');
                $builds = $allows($actor, $description, 'form.manage');
                self::assertSame($defines, $catalog->may_define($account, $scope), 'Defining fields in ' . $place);
                // ADR 320 no. 2: the levels an account may give a field are the ones its own responsibility reaches.
                $reach = array_values(array_filter($levels, static fn(string $level): bool => ctype_upper(self::expect_field($actor, $description, 'organization.manage', ['class' => $level] + self::GUARDED))));
                self::assertSame($reach, $catalog->reach($account, $scope), 'Levels for fields in ' . $place);
                $defined = $catalog->fields($account, $scope);
                self::assertSame($defines || $builds, null !== $defined, 'Profile fields of ' . $place);
                $one = $catalog->field($account, $scope, $this->fields['f_medical'][0]);
                self::assertSame(($defines || $builds) && 'A' === $organization, null !== $one, 'One profile field in ' . $place);
                if (null !== $defined) {
                    self::assertSame('A' === $organization ? $field_keys : [], array_column($defined, 'key'), 'Profile fields of ' . $place);
                    foreach ($defined as $item) {
                        self::assertSame(self::FIELDS[$item['key']]['class'], $item['sensitivity']);
                        self::assertSame(in_array($item['sensitivity'], $reach, true), $item['may_change'], 'Field ' . $item['key'] . ' in ' . $place);
                        self::assertArrayNotHasKey('value', $item);
                        $shown['changeable'] += $item['may_change'] ? 1 : 0;
                    }
                    $shown['definitions'] += count($defined);
                }
                if (null !== $one) self::assertSame(in_array('medical', $reach, true), $one['may_change'], 'The medical field in ' . $place);
                // Consent texts are managed with the privacy settings; who manages forms sees which there are, without their texts.
                $manages = $allows($actor, $description, 'privacy.manage');
                self::assertSame($manages, $texts->may_manage($account, $scope), 'Consent texts of ' . $place);
                $named = $texts->definitions($account, $scope);
                self::assertSame($manages || $builds, null !== $named, 'List of consent texts of ' . $place);
                if (null !== $named) {
                    self::assertSame(isset($written[$organization]) ? ['reading_' . strtolower($organization)] : [], array_column($named, 'key'), 'Consent texts of ' . $place);
                    foreach ($named as $item) self::assertArrayNotHasKey('content', $item);
                    $shown['consents'] += count($named);
                }
                foreach ($written as $home => $consent) {
                    $text = $texts->definition($account, $scope, $consent);
                    self::assertSame($manages && $home === $organization, null !== $text, 'Consent text of ' . $home . ' in ' . $place);
                    if (null === $text) continue;
                    self::assertSame('A' === $home ? [2, 1] : [1], array_column($text['versions'], 'version'));
                    self::assertSame(array_fill(0, count($text['versions']), true), array_column($text['versions'], 'intact'));
                    $shown['texts'] += count($text['versions']);
                }
                self::assertNull($texts->definition($account, $scope, PublicId::generate()));
                self::assertNull($catalog->field($account, $scope, PublicId::generate()));
            }
            foreach ($members as $organization => $member_keys) {
                // The list is for a responsibility for the whole organization; a person or a delegate reaches single people only.
                $whole = $lists[$organization][0];
                $may = $allows($actor, $whole, 'person.view');
                self::assertSame($may, $directory->may_list($account, $this->scope($organization)), 'List of people of ' . $organization . ' as ' . $actor_key);
                self::assertSame($allows($actor, $whole, 'person.create'), $directory->may_create($account, $this->scope($organization)), 'Entering people in ' . $organization . ' as ' . $actor_key);
                $page = null;
                try { $page = $directory->people($account, $this->scope($organization)); } catch (AccessDeniedException) {}
                self::assertSame($may, null !== $page, 'List of people of ' . $organization . ' as ' . $actor_key);
                if (null !== $page) {
                    $named = $core($actor, $whole, 'person.view');
                    self::assertSame($named, $page['names']);
                    self::assertSame(array_map(fn(string $key): string => $this->people[$key][0]->to_string(), $member_keys), array_column($page['items'], 'public_id'), 'People of ' . $organization . ' as ' . $actor_key);
                    self::assertSame(array_map(static fn(string $key): ?string => $named ? 'Synthetic ' . $key : null, $member_keys), array_column($page['items'], 'name'));
                    self::assertSame(array_map(static fn(string $key): bool => isset($linked[$key]), $member_keys), array_column($page['items'], 'linked'));
                    self::assertNull($page['next_cursor']);
                    ++$shown['directories'];
                }
            }
            foreach ($cards as [$organization, $person, $object]) {
                $card = $directory->person($account, $this->scope($organization), $this->people[$person][0]);
                $visible = null !== $object && $allows($actor, $objects[$object], 'person.view');
                self::assertSame($visible, null !== $card, 'Person ' . $person . ' in ' . $organization . ' as ' . $actor_key);
                if (null === $card) continue;
                $whole = $lists[$organization][0];
                $place = $person . ' in ' . $organization . ' as ' . $actor_key;
                self::assertSame($core($actor, $objects[$object], 'person.view') ? 'Synthetic ' . $person : null, $card['name'], 'Name of ' . $place);
                self::assertSame($core($actor, $objects[$object], 'person.view'), $card['email_visible'], 'Address of ' . $place);
                self::assertSame([
                    'edit' => $core($actor, $objects[$object], 'person.edit'),
                    // Linking gives the account what the person may see, so it takes the same reach; removing a link does not.
                    'link' => ctype_upper(self::expect_field($actor, $objects[$object], 'person.link', self::REACH)),
                    'unlink' => $allows($actor, $objects[$object], 'person.link'),
                    'delegate' => $allows($actor, $objects[$object], 'delegation.manage'),
                    // A representative is set up by who reaches everything a representative may reach (ADR 319, number 6).
                    'represent' => ctype_upper(self::expect_field($actor, $objects[$object], 'delegation.manage', self::REACH)),
                    'revoke' => $allows($actor, $objects[$object], 'delegation.revoke'),
                    'assign' => $allows($actor, $whole, 'organization.manage'),
                ], $card['may'], 'What ' . $actor_key . ' may do with ' . $person . ' in ' . $organization);
                // Who else belongs to the person is for a reader whose responsibility for the whole organization reaches personal data.
                $staff = $allows($actor, $whole, 'person.view') && $core($actor, $whole, 'person.view');
                self::assertSame([$staff, $staff, $staff], [null !== $card['relationships'], null !== $card['delegations'], null !== $card['represents']], 'Relationships of ' . $place);
                self::assertSame($card['may']['assign'], null !== $card['assignments'], 'Responsibilities of ' . $place);
                self::assertSame($card['may']['assign'], [] !== $card['ceilings'], 'Ceilings for ' . $place);
                self::assertSame(isset($linked[$person]), $card['linked']);
                $account_named = isset($linked[$person]) && ($card['may']['unlink'] || $card['may']['assign']);
                self::assertSame($account_named ? $this->accounts[$linked[$person]] : null, $card['account']['user_id'] ?? null, 'Account of ' . $place);
                if ($staff && 'p1' === $person) {
                    // Person 1 has delegates. Their accounts are named only for who manages delegations.
                    self::assertNotSame([], $card['delegations']);
                    $named = array_filter(array_column($card['delegations'], 'account'), 'is_string');
                    self::assertSame($card['may']['delegate'] || $card['may']['revoke'], [] !== $named, 'Accounts of the delegates of ' . $place);
                }
                ++$shown['cards'];
                $shown['names'] += null === $card['name'] ? 0 : 1;
                $shown['accounts'] += null === $card['account'] ? 0 : 1;
            }
            foreach ($settings as [$organization, $event, $exists]) {
                // An event that is there is shown to who manages it. One that is not there is "none" for who manages the
                // events of the organization as a whole and a refusal for everybody else, like an event they may not manage.
                $description = ['org' => $organization, 'archived' => 'C' === $organization] + ($exists ? ['event' => $event] : []);
                $expected = !$allows($actor, $description, 'event.manage') ? 'refused' : ($exists ? 'shown' : 'none');
                $answers = [];
                foreach (['settings', 'occurrences'] as $way) {
                    try {
                        $read = $events->$way($account, $this->scope($organization), $event);
                        $answers[$way] = null === $read ? 'none' : 'shown';
                        if ('settings' === $way && null !== $read) { self::assertSame('UTC', $read['timezone']); ++$shown['events']; }
                        if ('occurrences' === $way && null !== $read) { self::assertCount(self::E1 === $event ? 1 : 0, $read['items']); $shown['dates'] += count($read['items']); }
                    } catch (AccessDeniedException) { $answers[$way] = 'refused'; }
                }
                self::assertSame(['settings' => $expected, 'occurrences' => $expected], $answers, 'Event ' . $event . ' in ' . $organization . ' as ' . $actor_key);
                self::assertSame('refused' !== $expected, $events->may_manage($account, $this->scope($organization), $event), 'Event ' . $event . ' in ' . $organization . ' as ' . $actor_key);
            }
        }
        self::assertSame($before, $this->state(), 'Reading changed something.');
        // The expectations are not all "nothing": lists, forms, profiles, fields, events and dates were shown to several accounts.
        foreach ($shown as $what => $count) self::assertGreaterThan(4, $count, $what);
    }

    /**
     * 0.3-B, F3-01 and Z4-01: the screens and REST routes of WordPress for event posts ask WordPress for rights,
     * and WordPress asks the plugin. Every account gets the answer of the matrix for the event, whatever its role
     * for posts and pages; an event somebody registered for is deleted by nobody.
     */
    public function test_wordpress_decides_about_event_posts_like_the_matrix(): void {
        $objects = self::objects();
        $allows = static fn(array $actor, array $object): bool => ctype_upper(self::expect($actor, $object, 'event.manage')['letter']);
        $plain = $this->event_post();
        // Post, its description for the rules, and whether somebody registered for it.
        $posts = [[self::E1, $objects['e1'], true], [self::E2, ['org' => 'A', 'event' => self::E2], false], [self::EB, ['org' => 'B', 'event' => self::EB], false],
            // A post without settings belongs to nobody in particular: who may set up events may finish or discard it.
            [$plain, $objects['org'], false]];
        $before = $this->state();
        $yes = 0;
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            foreach ($posts as [$post, $description, $registered]) {
                $expected = $allows($actor, $description);
                foreach (['edit_post', 'read_post', 'publish_post'] as $question) {
                    self::assertSame($expected, user_can($account, $question, $post), $question . ' ' . $post . ' as ' . $actor_key);
                }
                self::assertSame($expected && !$registered, user_can($account, 'delete_post', $post), 'delete_post ' . $post . ' as ' . $actor_key);
                $yes += $expected ? 1 : 0;
            }
            self::assertSame($allows($actor, $objects['org']), user_can($account, 'create_uop_events'), 'create_uop_events as ' . $actor_key);
            // A question about no post in particular follows the WordPress right; it opens no event.
            self::assertSame(($actor['exists'] ?? true) && in_array('uop_manage_events', self::rights($actor), true), user_can($account, 'edit_uop_events'), 'edit_uop_events as ' . $actor_key);
        }
        self::assertGreaterThan(10, $yes);
        self::assertSame($before, $this->state(), 'Asking changed something.');

        // Second review P-01, P-04 and P-15: the answer does not depend on who wrote the post or on its status, except
        // that a published event is read by everybody. And a list of WordPress shows an account exactly the events it reads.
        global $wpdb;
        $shown = 0;
        foreach (['draft', 'pending', 'future', 'private', 'publish'] as $status) {
            foreach (self::actors() as $actor_key => $actor) {
                $account = $this->accounts[$actor_key];
                // Every post in this status, written by the account that asks.
                foreach ($posts as [$post]) {
                    $wpdb->update($wpdb->posts, ['post_status' => $status, 'post_author' => $account], ['ID' => $post]);
                    clean_post_cache($post);
                }
                wp_set_current_user(($actor['exists'] ?? true) ? $account : 0);
                $listed = array_map('intval', (new \WP_Query(['post_type' => EventPostType::TYPE, 'post_status' => ['publish', 'future', 'draft', 'pending', 'private'], 'posts_per_page' => -1, 'fields' => 'ids']))->posts);
                $unfiltered = array_map('intval', get_posts(['post_type' => 'any', 'post_status' => ['publish', 'future', 'draft', 'pending', 'private'], 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true]));
                $managed = array_map('intval', (new \WP_Query(['post_type' => EventPostType::TYPE, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'uop_manageable' => true]))->posts);
                wp_set_current_user(0);
                foreach ($posts as [$post, $description, $registered]) {
                    $expected = $allows($actor, $description);
                    $about = $status . ' ' . $post . ' as its author ' . $actor_key;
                    foreach (['edit_post', 'publish_post'] as $question) self::assertSame($expected, user_can($account, $question, $post), $question . ' ' . $about);
                    self::assertSame($expected || ('publish' === $status && user_can($account, 'read')), user_can($account, 'read_post', $post), 'read_post ' . $about);
                    self::assertSame($expected && !$registered, user_can($account, 'delete_post', $post), 'delete_post ' . $about);
                    self::assertSame($expected || 'publish' === $status, in_array($post, $listed, true), 'list ' . $about);
                    self::assertSame($expected || 'publish' === $status, in_array($post, $unfiltered, true), 'list without filters ' . $about);
                    self::assertSame($expected, in_array($post, $managed, true), 'list of what the account manages ' . $about);
                    $shown += $expected ? 1 : 0;
                }
            }
        }
        self::assertGreaterThan(50, $shown);
        foreach ($posts as [$post]) {
            $wpdb->update($wpdb->posts, ['post_status' => $plain === $post ? 'draft' : 'private', 'post_author' => 0], ['ID' => $post]);
            clean_post_cache($post);
        }
        self::assertSame($before, $this->state(), 'Asking changed something.');
        // The roles WordPress brings for posts and pages reach no event, whichever post is named.
        foreach (['editor', 'author', 'contributor', 'subscriber'] as $role) {
            $account = $this->account($role);
            foreach ([self::E1, self::E2, self::EB, $plain] as $post) {
                foreach (['edit_post', 'read_post', 'publish_post', 'delete_post'] as $question) self::assertFalse(user_can($account, $question, $post), $role . ' ' . $question . ' ' . $post);
            }
            foreach (['create_uop_events', 'edit_uop_events', 'edit_others_uop_events', 'publish_uop_events', 'read_private_uop_events', 'delete_uop_events'] as $general) self::assertFalse(user_can($account, $general), $role . ' ' . $general);
        }
    }

    /**
     * 0.3-B, rule 6.1 no. 4: the page "Registration and dates" of the administration. Every step of its forms, sent as
     * every account for every event, is let in exactly where the matrix allows to manage the event, and a refused step
     * changes nothing. The signature of a form is no right: the steps are sent here without the page having offered them.
     */
    public function test_the_page_for_events_decides_like_the_matrix(): void {
        $objects = self::objects();
        $screen = $this->kernel->get(EventScreen::class);
        $allows = static fn(array $actor, array $object): bool => ctype_upper(self::expect($actor, $object, 'event.manage')['letter']);
        $events = [[self::E1, $objects['e1']], [self::E2, ['org' => 'A', 'event' => self::E2]], [self::EB, ['org' => 'B', 'event' => self::EB]]];
        $gone = PublicId::generate()->to_string();
        $let_in = 0;
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            foreach ($events as [$post, $description]) {
                $allowed = $allows($actor, $description);
                $before = $this->state();
                // A settings form with an outdated version and a date nobody has: who is let in learns that, who is not learns nothing.
                $stale = $screen->process($account, ['event' => (string) $post, 'step' => 'settings', 'version' => '0', 'timezone' => 'UTC', 'open' => '', 'close' => '', 'form' => '']);
                $removed = $screen->process($account, ['event' => (string) $post, 'step' => 'remove', 'date' => $gone]);
                $changed = $screen->process($account, ['event' => (string) $post, 'step' => 'change', 'date' => $gone, 'start' => '2031-07-01T10:00', 'end' => '2031-07-01T12:00']);
                self::assertSame($before, $this->state(), 'Steps that change nothing changed something for ' . $actor_key . ' at ' . $post);
                $added = $screen->process($account, ['event' => (string) $post, 'step' => 'add', 'start' => '2031-07-01T10:00', 'end' => '2031-07-01T12:00']);
                if ($allowed) {
                    self::assertSame(['stale', 'date_gone', 'date_gone', 'date_added'], [$stale, $removed, $changed, $added], $actor_key . ' at ' . $post);
                    self::assertNotSame($before, $this->state(), 'The date of ' . $actor_key . ' at ' . $post . ' was not stored.');
                    ++$let_in;
                } else {
                    // One answer, whatever the reason (second review P-11): it tells nobody whether the event is there.
                    foreach ([$stale, $removed, $changed, $added] as $answer) self::assertSame('unavailable', $answer, $actor_key . ' at ' . $post);
                    self::assertSame($before, $this->state(), 'A refused step changed something for ' . $actor_key . ' at ' . $post);
                }
            }
            // A post without settings is set up by who may set up events of the organization, and by nobody else.
            $plain = $this->event_post();
            $before = $this->state();
            self::assertSame('unavailable', $screen->process($account, ['event' => (string) $plain, 'step' => 'add', 'start' => '2031-07-01T10:00', 'end' => '2031-07-01T12:00']), $actor_key);
            $set_up = $screen->process($account, ['event' => (string) $plain, 'step' => 'set_up']);
            if ($allows($actor, $objects['org'])) {
                self::assertSame('set_up', $set_up, $actor_key);
                self::assertNotSame($before, $this->state(), $actor_key);
                ++$let_in;
            } else {
                self::assertSame('unavailable', $set_up, $actor_key);
                self::assertSame($before, $this->state(), 'A refused set-up changed something for ' . $actor_key);
            }
            // No event at all: one answer for everybody.
            foreach (['set_up', 'settings', 'add', 'change', 'remove', '', 'anything'] as $step) {
                self::assertSame('unavailable', $screen->process($account, ['event' => (string) self::UNKNOWN_EVENT, 'step' => $step, 'date' => $gone]), $actor_key . ' ' . $step);
            }
        }
        self::assertGreaterThan(10, $let_in);
    }

    /**
     * 0.3-D: the page "People" hands every step to the services. Every account gets the answer of the matrix for
     * the person, whatever the step; who may not see a person learns nothing about that person, and a step that
     * is refused changes nothing. The page works in the organization of the website, which is organization A.
     */
    public function test_the_page_for_people_decides_like_the_matrix(): void {
        $objects = self::objects();
        $screen = $this->kernel->get(PersonScreen::class);
        $allows = static fn(array $actor, array $object, string $action): bool => ctype_upper(self::expect($actor, $object, $action)['letter']);
        $field = static fn(array $actor, array $object, string $action): bool => ctype_upper(self::expect_field($actor, $object, $action, self::CORE));
        [$free] = $this->person('A', 'Synthetic Unlinked');
        $gone = PublicId::generate()->to_string();
        $nobody = ['notice' => 'unavailable', 'person' => ''];
        $let_in = 0;
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            // Person, and the object of the matrix; null for a person the organization of the website does not have.
            foreach ([['p1', 'p1'], ['p2', 'p2'], ['p3', 'p3'], ['pB', null]] as [$person, $object]) {
                $id = $this->people[$person][0]->to_string();
                $steps = [
                    // An outdated version, an account nobody has, an event nobody has, a representative without an account, and two entries that are gone.
                    'update' => ['version' => '0', 'name' => 'Synthetic Page', 'email' => ''],
                    'link' => ['account' => 'uop-nobody-' . bin2hex(random_bytes(4))],
                    'assign' => ['role' => 'staff', 'scope' => (string) self::UNKNOWN_EVENT, 'ceiling' => 'internal', 'until' => ''],
                    'represent' => ['representative' => $free->to_string(), 'type' => 'guardian_of', 'permissions' => 'registration_manage'],
                    'end' => ['relationship' => $gone],
                    'revoke' => ['delegation' => $gone],
                    'anything' => [],
                ];
                $before = $this->state();
                $answers = [];
                foreach ($steps as $step => $fields) $answers[$step] = $screen->process($account, ['person' => $id, 'step' => $step] + $fields);
                self::assertSame($before, $this->state(), 'Steps that change nothing changed something for ' . $actor_key . ' at ' . $person);
                if (null === $object || !$allows($actor, $objects[$object], 'person.view')) {
                    // One answer, whatever the step: it tells nobody whether the person is there.
                    foreach ($answers as $step => $answer) self::assertSame($nobody, $answer, $actor_key . ' at ' . $person . ': ' . $step);
                    continue;
                }
                $expected = [
                    'update' => $field($actor, $objects[$object], 'person.edit') ? 'stale' : 'denied',
                    // Person 1 to 3 have an account each; who may link is told that the account named does not exist.
                    'link' => ctype_upper(self::expect_field($actor, $objects[$object], 'person.link', self::REACH)) ? 'account' : 'denied',
                    'assign' => !$allows($actor, $objects['org'], 'organization.manage') ? 'denied' : 'event',
                    'represent' => ctype_upper(self::expect_field($actor, $objects[$object], 'delegation.manage', self::REACH)) ? 'representative' : 'denied',
                    'end' => 'gone',
                    'revoke' => 'gone',
                    'anything' => 'invalid',
                ];
                foreach ($answers as $step => $answer) self::assertSame(['notice' => $expected[$step], 'person' => $id], $answer, $actor_key . ' at ' . $person . ': ' . $step);
                ++$let_in;
            }
            // No person at all: one answer for everybody.
            foreach (['update', 'link', 'unlink', 'assign', 'unassign', 'represent', 'end', 'revoke', '', 'anything'] as $step) {
                self::assertSame($nobody, $screen->process($account, ['person' => $gone, 'step' => $step]), $actor_key . ' ' . $step);
                self::assertSame($nobody, $screen->process($account, ['person' => 'no id', 'step' => $step]), $actor_key . ' ' . $step);
            }
            // A new person is entered by who may enter people of the organization, and is then theirs to change.
            $before = $this->state();
            $created = $screen->process($account, ['step' => 'create', 'name' => 'Synthetic Page ' . $actor_key, 'email' => '']);
            if (!$allows($actor, $objects['org'], 'person.create')) {
                self::assertSame(['notice' => 'denied', 'person' => ''], $created, $actor_key);
                self::assertSame($before, $this->state(), 'A refused entry changed something for ' . $actor_key);
                continue;
            }
            self::assertSame('created', $created['notice'], $actor_key);
            $new = $created['person'];
            self::assertSame('Synthetic Page ' . $actor_key, $this->kernel->get(PersonRepository::class)->find($this->scope(), PublicId::from_string($new))['display_name']);
            $same = ['person' => $new, 'step' => 'update', 'version' => '1', 'name' => 'Synthetic Page ' . $actor_key, 'email' => ''];
            self::assertSame(['notice' => 'unchanged', 'person' => $new], $screen->process($account, $same), $actor_key);
            self::assertSame(['notice' => 'saved', 'person' => $new], $screen->process($account, ['email' => 'page@example.invalid'] + $same), $actor_key);
            self::assertSame(['notice' => 'stale', 'person' => $new], $screen->process($account, ['email' => 'again@example.invalid'] + $same), $actor_key);
            ++$let_in;
        }
        self::assertGreaterThan(20, $let_in);
    }

    /**
     * 0.3-E: the page "Profile fields" hands every step to the services. Every account gets the answer of the matrix;
     * who may not read the fields learns nothing about a field, who does not reach the protection level of a field
     * changes nothing about it, and a step that is refused changes nothing. The page works in organization A.
     */
    public function test_the_page_for_profile_fields_decides_like_the_matrix(): void {
        $objects = self::objects();
        $screen = $this->kernel->get(FieldScreen::class);
        $catalog = $this->kernel->get(ProfileFieldReadService::class);
        $allows = static fn(array $actor, string $action): bool => ctype_upper(self::expect($actor, self::objects()['org'], $action)['letter']);
        $reaches = static fn(array $actor, string $level): bool => ctype_upper(self::expect_field($actor, self::objects()['org'], 'organization.manage', ['class' => $level] + self::GUARDED));
        $foreign = $this->kernel->get(ProfileService::class)->define($this->admin, $this->scope('B'), ['key' => 'page_foreign', 'type' => 'text', 'label' => 'Synthetic Foreign'], $this->now, CorrelationId::generate());
        $gone = PublicId::generate()->to_string();
        $nobody = ['notice' => 'unavailable', 'field' => ''];
        $form = ['label' => 'Synthetic Page', 'sensitivity' => 'personal', 'subject' => 'view', 'delegate' => 'none', 'options' => '', 'purpose' => '', 'note' => '', 'retention' => ''];
        $let_in = $limited = 0;
        self::assertArrayHasKey('org', $objects);
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            $defines = $allows($actor, 'organization.manage');
            $reads = $defines || $allows($actor, 'form.manage');
            // Field, and its protection level; null for a field organization A does not have.
            foreach ([[$this->fields['f_personal'][0]->to_string(), 'personal'], [$this->fields['f_medical'][0]->to_string(), 'medical'], [$this->fields['f_unknown'][0]->to_string(), 'secret'], [$foreign->to_string(), null], [$gone, null], ['no id', null]] as [$id, $level]) {
                $steps = [
                    // An outdated state, a choice that is only for a new field, a field that is not archived, and a step nobody knows.
                    'change' => ['state' => 'outdated'] + $form,
                    'restore' => [],
                    'anything' => [],
                ];
                $before = $this->state();
                $answers = [];
                foreach ($steps as $step => $fields) $answers[$step] = $screen->process($account, ['field' => $id, 'step' => $step] + $fields);
                $answers['default'] = $screen->process($account, ['field' => $id, 'step' => 'change', 'state' => 'outdated', 'subject' => 'default'] + $form);
                self::assertSame($before, $this->state(), 'Steps that change nothing changed something for ' . $actor_key . ' at ' . $id);
                if (null === $level || !$reads) {
                    // One answer, whatever the step: it tells nobody whether the field is there.
                    foreach ($answers as $step => $answer) self::assertSame($nobody, $answer, $actor_key . ' at ' . $id . ': ' . $step);
                    continue;
                }
                $reach = 'secret' !== $level && $reaches($actor, $level);
                $expected = [
                    'change' => !$defines ? 'denied' : ($reach ? 'stale' : 'reach'),
                    'restore' => !$defines ? 'denied' : ($reach ? 'unchanged' : 'reach'),
                    'anything' => 'invalid',
                    'default' => 'invalid',
                ];
                foreach ($answers as $step => $answer) self::assertSame(['notice' => $expected[$step], 'field' => $id], $answer, $actor_key . ' at ' . $level . ': ' . $step);
                $limited += $defines && !$reach ? 1 : 0;
                ++$let_in;
            }
            // A new field is defined by who manages the organization, up to the own protection level, and is then theirs to change.
            $key = 'page_' . bin2hex($actor_key);
            $before = $this->state();
            $beyond = $screen->process($account, ['step' => 'define', 'key' => $key, 'type' => 'text', 'sensitivity' => 'medical'] + $form);
            if ($defines && $reaches($actor, 'medical')) {
                self::assertSame('defined', $beyond['notice'], $actor_key);
                $key .= '_2';
            } else {
                self::assertSame(['notice' => $defines ? 'reach' : 'denied', 'field' => ''], $beyond, $actor_key);
                self::assertSame($before, $this->state(), 'A refused definition changed something for ' . $actor_key);
            }
            $before = $this->state();
            $created = $screen->process($account, ['step' => 'define', 'key' => $key, 'type' => 'text', 'subject' => 'default'] + $form);
            if (!$defines) {
                self::assertSame(['notice' => 'denied', 'field' => ''], $created, $actor_key);
                self::assertSame($before, $this->state(), 'A refused definition changed something for ' . $actor_key);
                continue;
            }
            self::assertSame('defined', $created['notice'], $actor_key);
            $new = $created['field'];
            $read = $catalog->field(new Actor($account), $this->scope(), PublicId::from_string($new));
            self::assertSame([$key, 'personal', true, true, true], [$read['key'], $read['sensitivity'], $read['subject_view'], $read['subject_edit'], $read['may_change']]);
            $same = ['field' => $new, 'step' => 'change', 'state' => $read['state'], 'subject' => 'both'] + $form;
            self::assertSame(['notice' => 'unchanged', 'field' => $new], $screen->process($account, $same), $actor_key);
            self::assertSame(['notice' => 'saved', 'field' => $new], $screen->process($account, ['label' => 'Synthetic Page Changed'] + $same), $actor_key);
            self::assertSame(['notice' => 'stale', 'field' => $new], $screen->process($account, ['label' => 'Synthetic Page Again'] + $same), $actor_key);
            self::assertSame(['notice' => 'archived', 'field' => $new], $screen->process($account, ['field' => $new, 'step' => 'archive']), $actor_key);
            self::assertSame(['notice' => 'unchanged', 'field' => $new], $screen->process($account, ['field' => $new, 'step' => 'archive']), $actor_key);
            self::assertSame(['notice' => 'unavailable', 'field' => $new], $screen->process($account, $same), 'An archived field is not changed: ' . $actor_key);
            self::assertSame(['notice' => 'restored', 'field' => $new], $screen->process($account, ['field' => $new, 'step' => 'restore']), $actor_key);
            ++$let_in;
        }
        self::assertGreaterThan(12, $let_in);
        self::assertGreaterThan(0, $limited, 'No account met a field beyond its own protection level.');
    }

    /**
     * 0.3-E: the page "Consent texts" hands every step to the services. Every account gets the answer of the matrix;
     * who does not manage the privacy settings learns nothing about a consent text, and a step that is refused
     * changes nothing. The page works in organization A.
     */
    public function test_the_page_for_consent_texts_decides_like_the_matrix(): void {
        $screen = $this->kernel->get(ConsentScreen::class);
        $consents = $this->kernel->get(ConsentService::class);
        $allows = static fn(array $actor): bool => ctype_upper(self::expect($actor, self::objects()['org'], 'privacy.manage')['letter']);
        $home = $consents->create($this->admin, $this->scope(), 'page_home', 'Synthetic Home', $this->now, CorrelationId::generate());
        $consents->publish($this->admin, $this->scope(), $home, 0, self::CONSENT_TEXT, $this->now, CorrelationId::generate());
        $foreign = $consents->create($this->admin, $this->scope('B'), 'page_foreign', 'Synthetic Foreign', $this->now, CorrelationId::generate());
        $gone = PublicId::generate()->to_string();
        $nobody = ['notice' => 'unavailable', 'consent' => ''];
        $let_in = 0;
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            $manages = $allows($actor);
            foreach ([[$home->to_string(), true], [$foreign->to_string(), false], [$gone, false], ['no id', false]] as [$id, $there]) {
                $steps = [
                    // The title it has, an outdated version, a version that is no number, the text it has, a text that is none, and a step nobody knows.
                    'rename' => ['title' => 'Synthetic Home'],
                    'publish' => ['version' => '0', 'content' => self::CONSENT_TEXT . ' Changed.'],
                    'restore' => [],
                    'anything' => [],
                ];
                $before = $this->state();
                $answers = [];
                foreach ($steps as $step => $fields) $answers[$step] = $screen->process($account, ['consent' => $id, 'step' => $step] + $fields);
                $answers['number'] = $screen->process($account, ['consent' => $id, 'step' => 'publish', 'version' => '1abc', 'content' => self::CONSENT_TEXT . ' Changed.']);
                $answers['same'] = $screen->process($account, ['consent' => $id, 'step' => 'publish', 'version' => '1', 'content' => self::CONSENT_TEXT]);
                $answers['markup'] = $screen->process($account, ['consent' => $id, 'step' => 'publish', 'version' => '1', 'content' => '<script>alert(1)</script> and enough text around it.']);
                self::assertSame($before, $this->state(), 'Steps that change nothing changed something for ' . $actor_key . ' at ' . $id);
                if (!$there || !$manages) {
                    // One answer, whatever the step: it tells nobody whether the consent text is there.
                    foreach ($answers as $step => $answer) self::assertSame($nobody, $answer, $actor_key . ' at ' . $id . ': ' . $step);
                    continue;
                }
                $expected = ['rename' => 'unchanged', 'publish' => 'stale', 'restore' => 'unchanged', 'anything' => 'invalid', 'number' => 'invalid', 'same' => 'same_text', 'markup' => 'text'];
                foreach ($answers as $step => $answer) self::assertSame(['notice' => $expected[$step], 'consent' => $id], $answer, $actor_key . ': ' . $step);
                ++$let_in;
            }
            // A new consent text is created by who manages the privacy settings, and is then theirs to publish.
            $key = 'page_' . bin2hex($actor_key);
            $before = $this->state();
            $created = $screen->process($account, ['step' => 'create', 'key' => $key, 'title' => 'Synthetic Page']);
            if (!$manages) {
                self::assertSame(['notice' => 'denied', 'consent' => ''], $created, $actor_key);
                self::assertSame($before, $this->state(), 'A refused consent text changed something for ' . $actor_key);
                continue;
            }
            self::assertSame('created', $created['notice'], $actor_key);
            $new = $created['consent'];
            $first = ['consent' => $new, 'step' => 'publish', 'version' => '0', 'content' => self::CONSENT_TEXT];
            self::assertSame(['notice' => 'key_taken', 'consent' => ''], $screen->process($account, ['step' => 'create', 'key' => $key, 'title' => 'Synthetic Page']), $actor_key);
            self::assertSame(['notice' => 'published', 'consent' => $new], $screen->process($account, $first), $actor_key);
            self::assertSame(['notice' => 'stale', 'consent' => $new], $screen->process($account, ['content' => self::CONSENT_TEXT . ' Changed.'] + $first), $actor_key);
            self::assertSame(['notice' => 'renamed', 'consent' => $new], $screen->process($account, ['consent' => $new, 'step' => 'rename', 'title' => 'Synthetic Page Renamed']), $actor_key);
            self::assertSame(['notice' => 'archived', 'consent' => $new], $screen->process($account, ['consent' => $new, 'step' => 'archive']), $actor_key);
            self::assertSame(['notice' => 'unavailable', 'consent' => $new], $screen->process($account, ['version' => '1', 'content' => self::CONSENT_TEXT . ' Changed.'] + $first), 'An archived consent text gets no version: ' . $actor_key);
            self::assertSame(['notice' => 'restored', 'consent' => $new], $screen->process($account, ['consent' => $new, 'step' => 'restore']), $actor_key);
            $read = $this->kernel->get(ConsentReadService::class)->definition(new Actor($account), $this->scope(), PublicId::from_string($new));
            self::assertSame(['active', 1, [self::CONSENT_TEXT]], [$read['status'], $read['version'], array_column($read['versions'], 'content')], 'The first version is what it was: ' . $actor_key);
            ++$let_in;
        }
        self::assertGreaterThan(5, $let_in);
    }

    /**
     * 0.3-F: the page "Forms" hands every step to the services. Every account gets the answer of the matrix: who does
     * not manage the forms of organization A learns nothing about a form and changes nothing, whatever the step and
     * whatever it names; an archived form and a form of another organization are not there for anybody.
     */
    public function test_the_page_for_forms_decides_like_the_matrix(): void {
        $objects = self::objects();
        $screen = $this->kernel->get(FormScreen::class);
        $allows = static fn(array $actor, string $object): bool => ctype_upper(self::expect($actor, self::objects()[$object], 'form.manage')['letter']);
        $nobody = ['notice' => 'unavailable', 'form' => '', 'field' => '', 'errors' => [], 'focus' => '', 'at' => ''];
        $gone = PublicId::generate()->to_string();
        $key = self::DRAFT['fields'][0]['key'];
        $revision = fn(string $form): string => (string) ($this->db->rows('SELECT draft_revision FROM %i WHERE public_id = %b', [$this->prefix . 'forms', PublicId::from_string($form)->to_binary()])[0]['draft_revision'] ?? 0);
        $render = function (int $account, array $query) use ($screen): string {
            wp_set_current_user($account);
            $_GET = $query;
            ob_start();
            try { $screen->render(); } finally { $html = (string) ob_get_clean(); $_GET = []; wp_set_current_user(0); }
            return $html;
        };
        $let_in = 0;
        $built = 0;
        self::assertArrayHasKey('frm', $objects);
        foreach (self::actors() as $actor_key => $actor) {
            $account = $this->accounts[$actor_key];
            // Form, and the object of the matrix it is; null for a form organization A does not show.
            foreach ([[$this->forms['frm'][0]->to_string(), 'frm'], [$this->forms['frmZ'][0]->to_string(), null], [$this->forms['frmB'][0]->to_string(), null], [$gone, null], ['no id', null]] as [$id, $object]) {
                $current = 'no id' === $id ? '1' : $revision($id);
                $steps = [
                    // An outdated page, an entry no rule accepts, a field the form does not have, a position it does not have, and a step nobody knows.
                    'outdated' => ['step' => 'add', 'revision' => '999', 'label' => 'Synthetic Page', 'type' => 'text'],
                    'no number' => ['step' => 'publish', 'revision' => 'abc'],
                    'no label' => ['step' => 'add', 'revision' => $current, 'label' => '', 'type' => 'text'],
                    'no type' => ['step' => 'add', 'revision' => $current, 'label' => 'Synthetic Page', 'type' => 'html'],
                    'no field' => ['step' => 'change', 'revision' => $current, 'field' => 'missing', 'label' => 'Synthetic Page', 'mode' => 'none'],
                    'no place' => ['step' => 'move', 'revision' => $current, 'field' => $key, 'to' => '99'],
                    'no way up' => ['step' => 'move', 'revision' => $current, 'field' => $key, 'to' => 'up'],
                    'reset' => ['step' => 'reset', 'revision' => $current],
                    'anything' => ['step' => 'anything', 'revision' => $current],
                ];
                $before = $this->state();
                $answers = [];
                foreach ($steps as $name => $fields) $answers[$name] = $screen->process($account, ['form' => $id] + $fields);
                self::assertSame($before, $this->state(), 'Steps that change nothing changed something for ' . $actor_key . ' at ' . $id);
                $page = $render($account, ['form' => $id]);
                if (null === $object || !$allows($actor, $object)) {
                    // One answer, whatever the step: it tells nobody whether the form is there.
                    foreach ($answers as $name => $answer) self::assertSame($nobody, $answer, $actor_key . ' at ' . $id . ': ' . $name);
                    self::assertStringContainsString('This form is not available.', $page, $actor_key . ' at ' . $id);
                    self::assertStringNotContainsString('Synthetic', $page, $actor_key . ' at ' . $id);
                    self::assertStringNotContainsString('<form', $page, $actor_key . ' at ' . $id);
                    continue;
                }
                $expected = ['outdated' => 'stale', 'no number' => 'invalid', 'no label' => 'check', 'no type' => 'invalid', 'no field' => 'field_gone', 'no place' => 'check', 'no way up' => 'unchanged', 'reset' => 'invalid', 'anything' => 'invalid'];
                foreach ($answers as $name => $answer) self::assertSame([$expected[$name], $id], [$answer['notice'], $answer['form']], $actor_key . ': ' . $name);
                self::assertStringContainsString('Synthetic frm', $page, $actor_key);
                ++$let_in;
            }
            // The list and a new form are for who manages the forms of the organization.
            $manages = $allows($actor, 'org');
            $list = $render($account, []);
            self::assertSame($manages, str_contains($list, 'Synthetic frm'), 'List of forms as ' . $actor_key);
            self::assertSame($manages, str_contains($list, '<form'), 'Form for a new form as ' . $actor_key);
            self::assertStringNotContainsString('Synthetic frmZ', $list, 'An archived form is not listed: ' . $actor_key);
            self::assertStringNotContainsString('Synthetic frmB', $list, 'A form of another organization is not listed: ' . $actor_key);
            $before = $this->state();
            $created = $screen->process($account, ['step' => 'create', 'title' => 'Synthetic Page ' . bin2hex($actor_key), 'context' => 'event', 'key' => '']);
            if (!$manages) {
                self::assertSame(['notice' => 'denied'] + $nobody, $created, $actor_key);
                self::assertSame(['notice' => 'denied'] + $nobody, $screen->process($account, ['step' => 'create', 'title' => '', 'context' => 'nowhere', 'key' => 'Bad Key']), 'An invalid entry says no more: ' . $actor_key);
                self::assertSame($before, $this->state(), 'A refused form changed something for ' . $actor_key);
                continue;
            }
            // Who creates a form fills, reorders and publishes it.
            self::assertSame('created', $created['notice'], $actor_key);
            $new = $created['form'];
            $step = fn(string $name, array $fields): string => $screen->process($account, ['form' => $new, 'step' => $name, 'revision' => $revision($new)] + $fields)['notice'];
            self::assertSame('empty', $step('publish', []), $actor_key);
            self::assertSame('added', $step('add', ['label' => 'Synthetic One', 'type' => 'text']), $actor_key);
            self::assertSame('added', $step('add', ['label' => 'Synthetic Two', 'type' => 'checkbox']), $actor_key);
            self::assertSame('saved', $step('change', ['field' => 'synthetic_one', 'label' => 'Synthetic One', 'mode' => 'answer', 'on' => 'synthetic_two', 'operator' => 'ticked']), $actor_key);
            self::assertSame('moved', $step('move', ['field' => 'synthetic_two', 'to' => 'up']), $actor_key);
            self::assertSame('referenced', $step('remove', ['field' => 'synthetic_two']), $actor_key);
            self::assertSame('published', $step('publish', []), $actor_key);
            self::assertSame('same_version', $step('publish', []), $actor_key);
            self::assertSame('removed', $step('remove', ['field' => 'synthetic_one']), $actor_key);
            $read = $this->kernel->get(FormReadService::class)->form(new Actor($account), $this->scope(), PublicId::from_string($new));
            self::assertSame([['synthetic_two'], 1], [array_column($read['draft']['fields'], 'key'), $read['published']['version']], $actor_key);
            ++$built;
        }
        // Neither half of the test is empty: the matrix lets several actors in, and it keeps several out.
        $allowed = count(array_filter(self::actors(), static fn(array $actor): bool => $allows($actor, 'frm')));
        self::assertSame([$allowed, $allowed], [$let_in, $built]);
        self::assertGreaterThan(1, $let_in);
        self::assertGreaterThan($let_in, count(self::actors()) - $let_in);
    }

    /** M2-10, channel: the decision is the same however the request reached WordPress. */
    public function test_the_decision_does_not_depend_on_the_kind_of_request(): void {
        $actors = self::actors();
        $objects = self::objects();
        foreach (['cron', 'admin', 'visitor'] as $context) {
            $this->boot($context);
            foreach (['p1', 'r1', 'org', 'pB', 'frm', 'frmZ', 'fB/A'] as $object_key) {
                foreach (array_keys(self::RULES) as $action) {
                    foreach ($actors as $actor_key => $actor) {
                        self::assertSame(self::expect($actor, $objects[$object_key], $action)['letter'], $this->decide($actor_key, $action, $object_key), $context . ': ' . $object_key . ' ' . $action . ' ' . $actor_key);
                    }
                }
            }
        }
    }

    /** M2-10, expired roles and races: nothing is remembered between two checks; what was withdrawn is gone at once. */
    public function test_a_withdrawn_right_is_gone_at_the_next_check(): void {
        $policy = $this->kernel->get(PolicyService::class);
        $assignments = $this->kernel->get(AssignmentService::class);
        $delegations = $this->kernel->get(DelegationService::class);
        $scope = $this->scope();
        $person = $this->object('p2');
        $organization = $this->object('org');
        $letter = static fn(Actor $actor, string $action, PolicyObject $object): string => self::LETTERS[$policy->can($actor, $action, $object)->reason];

        // A delegation is revoked.
        $guardian = new Actor($this->account('uop_participant'));
        $delegation = $delegations->grant($this->admin, $scope, $guardian->user_id, $this->people['p2'][0], 'profile_edit', 'organization', 0, null, $this->now, CorrelationId::generate());
        self::assertSame('D', $letter($guardian, 'person.edit', $person));
        $delegations->revoke($this->admin, $scope, $delegation, $this->now, CorrelationId::generate());
        self::assertSame('d', $letter($guardian, 'person.edit', $person));

        // A responsibility is revoked, runs out, or the WordPress role is taken away.
        $staff = new Actor($this->account('uop_staff'));
        $grant = fn() => $assignments->grant($this->admin, $scope, $staff->user_id, 'staff', 'organization', 0, 'personal', $this->now, CorrelationId::generate());
        $grant();
        self::assertSame('O', $letter($staff, 'person.edit', $person));
        $assignments->revoke($this->admin, $scope, $this->assignment_id($staff->user_id), $this->now, CorrelationId::generate());
        // With its last responsibility of the kind the account lost the role too (ADR 322 no. 3): the right of WordPress is missing first.
        self::assertSame(['d', 'c'], [$letter($staff, 'person.edit', $person), $letter($staff, 'person.create', $organization)]);
        self::assertSame([], array_values((new \WP_User($staff->user_id))->roles));
        // Given by hand again, the role goes at once: the account held a responsibility for it and holds none (ADR 322 no. 3).
        (new \WP_User($staff->user_id))->add_role('uop_staff');
        self::assertSame([], array_values((new \WP_User($staff->user_id))->roles));
        self::assertSame('d', $letter($staff, 'person.edit', $person));
        // Written into the stored entry, as an import would, the role alone reaches nothing.
        $this->pin($staff->user_id, 'uop_staff');
        self::assertSame('x', $letter($staff, 'person.edit', $person));
        $this->pin($staff->user_id, '');
        $grant();
        self::assertSame(['uop_staff'], array_values((new \WP_User($staff->user_id))->roles));
        self::assertSame('O', $letter($staff, 'person.edit', $person));
        $this->expire('actor_assignments', 'user_id', $staff->user_id);
        self::assertSame('x', $letter($staff, 'person.edit', $person));
        $grant();
        self::assertSame('O', $letter($staff, 'person.create', $organization));
        // "Change role" on the page of the account replaces every role. The roles that belong to a responsibility come back at once: a responsibility ends by being withdrawn.
        (new \WP_User($staff->user_id))->set_role('subscriber');
        self::assertSame(['subscriber', 'uop_staff'], array_values((new \WP_User($staff->user_id))->roles));
        self::assertSame('O', $letter($staff, 'person.create', $organization));
        // Something else on the website takes the role away: the right of WordPress is missing, whatever the responsibility says.
        (new \WP_User($staff->user_id))->remove_role('uop_staff');
        self::assertSame('c', $letter($staff, 'person.create', $organization));
        $grant();
        self::assertSame('O', $letter($staff, 'person.create', $organization));

        // The person or the organization is archived: reading stays, changing ends.
        $manager = new Actor($this->accounts['mgr']);
        self::assertSame('O', $letter($manager, 'person.edit', $person));
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'persons', 'archived', $this->people['p2'][1]]);
        self::assertSame(['a', 'O'], [$letter($manager, 'person.edit', $person), $letter($manager, 'person.view', $person)]);
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'persons', 'active', $this->people['p2'][1]]);
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'archived', $scope->id]);
        self::assertSame(['a', 'a', 'O'], [$letter($manager, 'person.create', $organization), $letter($staff, 'person.edit', $person), $letter($manager, 'person.view', $person)]);
        $this->db->execute('UPDATE %i SET status = %s WHERE id = %d', [$this->prefix . 'organizations', 'active', $scope->id]);
        self::assertSame('O', $letter($staff, 'person.edit', $person));

        // The account is deleted in WordPress: refused at once, and what it held is taken back.
        require_once ABSPATH . 'wp-admin/includes/user.php';
        self::assertTrue(wp_delete_user($staff->user_id));
        self::assertSame('u', $letter($staff, 'person.edit', $person));
        self::assertSame([], $this->db->rows("SELECT id FROM %i WHERE user_id = %d AND status = 'active'", [$this->prefix . 'actor_assignments', $staff->user_id]));
    }

    /** M2-10, family address: several people share one e-mail address; the address alone connects nothing. */
    public function test_a_shared_family_address_gives_no_access(): void {
        $policy = $this->kernel->get(PolicyService::class);
        $address = 'familie-' . bin2hex(random_bytes(4)) . '@example.invalid';
        [$parent, $parent_id] = $this->person('A', 'Synthetic Parent', $address);
        [$child, $child_id] = $this->person('A', 'Synthetic Child', $address);
        $account = wp_create_user('uop_f_' . bin2hex(random_bytes(5)), wp_generate_password(20), $address);
        self::assertIsInt($account);
        (new \WP_User($account))->set_role('uop_participant');
        $actor = new Actor($account);
        $see = fn(int $person_id): string => self::LETTERS[$policy->can($actor, 'person.view', new PolicyObject($this->organizations['A'], 'person', $person_id))->reason];

        self::assertSame(['d', 'd'], [$see($parent_id), $see($child_id)], 'An account with the same address reaches nobody before it is linked.');
        self::assertNull($this->kernel->get(PersonRepository::class)->by_user($this->scope(), $account));
        $this->kernel->get(AccountLinkService::class)->link($this->admin, $this->scope(), $parent, $account, $this->now, CorrelationId::generate());
        self::assertSame(['S', 'd'], [$see($parent_id), $see($child_id)], 'The link reaches the linked person only, not the one who shares the address.');
        self::assertSame($parent_id, (int) $this->kernel->get(PersonRepository::class)->by_user($this->scope(), $account)['id']);
        // Access to the child needs an explicit delegation.
        $this->kernel->get(DelegationService::class)->grant($this->admin, $this->scope(), $account, $child, 'profile_view', 'organization', 0, null, $this->now, CorrelationId::generate());
        self::assertSame(['S', 'D'], [$see($parent_id), $see($child_id)]);
    }
}
