<?php
// Multisite proof: plugin is active on the main site, kernel booted there by wp-load.
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Identity\DelegationService;
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Core\{CorrelationId, PublicId, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, DelegationRepository, Installer, OutboxRepository, PersonRepository, RelationshipRepository, WpdbConnection};
global $wpdb;
if (!is_multisite()) { echo "NOT MULTISITE\n"; return; }
echo 'main-site kernel booted (deleted_user listener present): ' . var_export((bool) has_action('deleted_user'), true) . "\n";
$now = '2030-01-02 03:04:05';
$main_prefix = $wpdb->prefix . 'uop_';
$main_org = new OrgScope((int) get_option('uop_default_organization_id'));
$site = wp_insert_site(array('domain' => get_network()->domain, 'path' => '/e3c/', 'public' => 1));
if (is_wp_error($site)) { echo 'site error: ' . $site->get_error_message() . "\n"; return; }
$mk = static function (string $prefix) use ($wpdb): array {
    $db = new WpdbConnection($wpdb);
    $people = new PersonRepository($db, $prefix); $delegations = new DelegationRepository($db, $prefix); $assignments = new AssignmentRepository($db, $prefix);
    $policy = new PolicyService($people, $delegations, $assignments, static fn(int $u, string $c): bool => user_can($u, $c));
    return compact('db', 'people', 'delegations', 'assignments', 'policy');
};
$a = wp_create_user('e3c_ms_a_' . bin2hex(random_bytes(3)), wp_generate_password(20), 'a' . bin2hex(random_bytes(3)) . '@example.invalid');
$b = wp_create_user('e3c_ms_b_' . bin2hex(random_bytes(3)), wp_generate_password(20), 'b' . bin2hex(random_bytes(3)) . '@example.invalid');
add_user_to_blog($site, $a, 'subscriber'); add_user_to_blog($site, $b, 'subscriber');
switch_to_blog($site);
Installer::runner()->run();
$sub_prefix = $wpdb->prefix . 'uop_';
$sub_org = new OrgScope((int) get_option('uop_default_organization_id'));
$s = $mk($sub_prefix);
$child = PublicId::generate(); $pa = PublicId::generate(); $pb = PublicId::generate();
$s['people']->create($sub_org, $child, 'Child', null, $now);
$s['people']->create($sub_org, $pa, 'Parent A', null, $now); $s['people']->link($sub_org, $pa, $a, $now);
$s['people']->create($sub_org, $pb, 'Parent B', null, $now); $s['people']->link($sub_org, $pb, $b, $now);
$child_id = (int) $s['people']->find($sub_org, $child)['id'];
$s['delegations']->grant($sub_org, PublicId::generate(), $a, $child_id, 'profile_edit', 'organization', 0, null, $now);
$s['delegations']->grant($sub_org, PublicId::generate(), $b, $child_id, 'profile_edit', 'organization', 0, null, $now);
// event that exists ONLY in the subsite
$s['db']->execute('INSERT INTO %i (event_post_id, public_id, organization_id, status, visibility, timezone, review_mode, created_at, updated_at) VALUES (%d,%s,%d,%s,%s,%s,%s,%s,%s)',
    array($sub_prefix . 'event_settings', 555, PublicId::generate()->to_binary(), $main_org->id, 'published', 'public', 'UTC', 'manual', $now, $now));
restore_current_blog();

// (1) site administrator removes user A from the subsite (the multisite "delete user" of a single site)
remove_user_from_blog($a, $site);
// (2) network administrator deletes user B from the network while on the main site
require_once ABSPATH . 'wp-admin/includes/ms.php'; require_once ABSPATH . 'wp-admin/includes/user.php';
wpmu_delete_user($b);
echo 'user B exists after wpmu_delete_user: ' . var_export((bool) get_user_by('id', $b), true) . "\n";
switch_to_blog($site);
$obj = new PolicyObject($sub_org->id, 'person', $child_id);
foreach (array('A removed from site' => array($a, $pa), 'B deleted network-wide' => array($b, $pb)) as $label => $pair) {
    $row = $s['people']->find($sub_org, $pair[1]);
    echo "$label: person.wp_user_id=" . var_export($row['wp_user_id'], true)
        . ' delegation=' . $s['db']->rows('SELECT status FROM %i WHERE actor_user_id = %d', array($sub_prefix . 'delegations', $pair[0]))[0]['status']
        . ' can(person.edit child)=' . $s['policy']->can(new Actor($pair[0]), 'person.edit', $obj)->reason . "\n";
}
restore_current_blog();

// (3) services composed for the main site (as IdentityModule does), executed while another blog is switched in.
$admin = get_users(array('role' => 'administrator', 'number' => 1))[0]->ID; grant_super_admin($admin);
$m = $mk($main_prefix);
$tx = new TransactionManager($m['db'], static function (int $d): void {}, static function (\Throwable $e): void {});
$audit = new AuditWriter($m['db'], $main_prefix); $outbox = new OutboxRepository($m['db'], $main_prefix);
$svc = new DelegationService($m['people'], new RelationshipRepository($m['db'], $main_prefix), $m['delegations'], $m['db'], $m['policy'], $tx, $audit, $outbox, new PostCommitPublisher($tx));
$main_child = PublicId::generate(); $m['people']->create($main_org, $main_child, 'Main Child', null, $now);
echo 'event 555 rows in MAIN site event_settings: ' . count($m['db']->rows('SELECT event_post_id FROM %i WHERE event_post_id = 555', array($main_prefix . 'event_settings'))) . "\n";
try { $svc->grant(new Actor($admin), $main_org, $a, $main_child, 'registration_manage', 'event', 555, null, $now, CorrelationId::generate()); echo "unswitched: grant accepted\n"; }
catch (\Throwable $e) { echo 'unswitched: ' . $e->getMessage() . "\n"; }
switch_to_blog($site);
try { $svc->grant(new Actor($admin), $main_org, $a, $main_child, 'registration_manage', 'event', 555, null, $now, CorrelationId::generate()); echo "switched to subsite: grant accepted\n"; }
catch (\Throwable $e) { echo 'switched: ' . $e->getMessage() . "\n"; }
restore_current_blog();
echo 'event-scoped delegations for event 555 stored in MAIN site tables: ' . count($m['db']->rows("SELECT id FROM %i WHERE scope_type = 'event' AND scope_id = 555 AND status = 'active'", array($main_prefix . 'delegations'))) . "\n";
