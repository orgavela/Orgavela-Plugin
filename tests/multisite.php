<?php
// Runs through WP CLI on the CI-created disposable multisite; no network product features.
if (!defined('WP_CLI') || !WP_CLI || getenv('UOP_TEST_ALLOW_DATABASE')!=='1' || !is_multisite()) throw new RuntimeException('Disposable multisite required');
require_once dirname(__DIR__).'/vendor/autoload.php';
use UOP\Application\Identity\AssignmentService;
use UOP\Application\Policy\Actor;
use UOP\Core\{Bootstrap,CorrelationId,DataRemoval,TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{Installer,MigrationState,WpdbConnection};
function uop_assert(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
$home=get_current_blog_id();
$site=wp_insert_site(['domain'=>get_network()->domain,'path'=>'/uop-regression/','public'=>1]);
if (is_wp_error($site)) throw new RuntimeException($site->get_error_message());
// D1-4: activation for a whole network is refused before anything is changed; a single site of the network still works.
$refused=false;
$die=static fn()=>static function($message): void { throw new RuntimeException(is_string($message)?$message:'wp_die'); };
add_filter('wp_die_handler',$die,PHP_INT_MAX);
try { Bootstrap::deactivate(); Bootstrap::activate(true); }
catch (RuntimeException $error) { $refused=str_contains($error->getMessage(),'cannot be activated for a whole network'); }
finally { remove_filter('wp_die_handler',$die,PHP_INT_MAX); }
uop_assert($refused,'Network-wide activation was not refused');
uop_assert(null===Bootstrap::kernel(),'Refused network-wide activation started the plugin');
$lock=Installer::lock_name();
$homeSeed=get_option('uop_default_organization_id');
switch_to_blog($site);
try {
    global $wpdb;
    uop_assert($wpdb->prefix!==$wpdb->base_prefix,'Subsite prefix was not selected');
    uop_assert(Installer::lock_name()!==$lock,'Migration lock must be site specific');
    Bootstrap::deactivate();
    Bootstrap::activate();
    uop_assert(Installer::health()['status']==='good','Subsite schema verification failed');
    $seed=get_option('uop_default_organization_id');
    Bootstrap::deactivate(); Bootstrap::activate();
    uop_assert($seed===get_option('uop_default_organization_id'),'Reactivation duplicated seed');
    $db=new WpdbConnection($wpdb); $state=new MigrationState($db,$wpdb->options);
    $tx=new TransactionManager($db,static function(){},static function(){});
    wp_cache_set('uop_db_version','stale','options');
    $tx->run(function()use($state,$home){$state->write('uop_db_version',1); switch_to_blog($home);});
    uop_assert(get_current_blog_id()===$home,'Cache cleanup changed caller site');
    restore_current_blog();
    wp_cache_get('uop_db_version','options',false,$found);
    uop_assert(!$found,'Commit did not invalidate owning subsite cache');
    uop_assert(get_option('uop_db_version')==='1','Subsite version mismatch');
} finally { restore_current_blog(); Bootstrap::deactivate(); }
uop_assert(get_current_blog_id()===$home,'Main site was not restored');
uop_assert($homeSeed===get_option('uop_default_organization_id'),'Main site seed changed');
uop_assert(Installer::health()['status']==='good','Main site schema changed');
// ZS-01: WordPress switches to the site concerned before it reports that an account was removed from it. An account
// removed from another site of the network keeps its responsibility on this site; removed from this site, it loses it.
Bootstrap::activate();
$kernel=Bootstrap::kernel();
uop_assert(null!==$kernel,'Main site did not start');
$manager=wp_create_user('uop_ms_a_'.bin2hex(random_bytes(4)),wp_generate_password(20),'ms_a_'.bin2hex(random_bytes(4)).'@example.invalid');
$member=wp_create_user('uop_ms_m_'.bin2hex(random_bytes(4)),wp_generate_password(20),'ms_m_'.bin2hex(random_bytes(4)).'@example.invalid');
uop_assert(is_int($manager)&&is_int($member),'Synthetic accounts were not created');
(new WP_User($manager))->set_role('administrator');
uop_assert(true===add_user_to_blog($site,$member,'subscriber'),'Synthetic account was not added to the subsite');
$kernel->get(AssignmentService::class)->grant(new Actor($manager),new OrgScope((int)get_option('uop_default_organization_id')),$member,'viewer','organization',0,'personal',gmdate('Y-m-d H:i:s'),CorrelationId::generate());
$responsible=static function() use($member): int { global $wpdb; return (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id = %d AND status = %s',$wpdb->prefix.'uop_actor_assignments',$member,'active')); };
uop_assert(1===$responsible(),'Synthetic responsibility was not stored on the main site');
remove_user_from_blog($member,$site);
uop_assert(get_current_blog_id()===$home,'Removing an account from the subsite left another site selected');
uop_assert(1===$responsible(),'An account removed from another site lost its responsibility on this site');
uop_assert(false!==get_userdata($member),'The account must still exist in the network');
remove_user_from_blog($member,$home);
uop_assert(0===$responsible(),'An account removed from this site kept its responsibility');
Bootstrap::deactivate();
// ADR 316: when the plugin is deleted, every site of a network decides for itself. The full removal is prepared
// on the subsite only; the main site keeps everything.
$stored=static function(): array {
    global $wpdb;
    return [
        'tables'=>count($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.'uop_').'%'))),
        // WordPress keeps its roles under the table prefix, which begins with the same letters on the CI site. That setting is not the plugin's.
        'settings'=>$wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s ORDER BY option_name",$wpdb->esc_like('uop_').'%',$wpdb->prefix.'user_roles')),
        'roles'=>count(array_filter(array_keys(wp_roles()->roles),static fn($role): bool=>str_starts_with((string)$role,'uop_'))),
    ];
};
$homeBefore=$stored();
uop_assert($homeBefore['tables']===28&&$homeBefore['roles']===5,'Main site is not installed completely before the removal');
switch_to_blog($site);
try {
    $before=$stored();
    uop_assert($before['tables']===28&&$before['roles']===5&&$before['settings']!==[],'Subsite is not installed completely before the removal');
    uop_assert(DataRemoval::for_site()->prepare()>time(),'Removal was not prepared on the subsite');
} finally { restore_current_blog(); }
uop_assert(DataRemoval::for_site()->prepared_until()===0,'A removal prepared on the subsite counts on the main site');
DataRemoval::on_plugin_deletion(class_exists('ActionScheduler',false));
uop_assert(get_current_blog_id()===$home,'Deleting the plugin left another site selected');
switch_to_blog($site);
try { $after=$stored(); } finally { restore_current_blog(); }
uop_assert($after===['tables'=>0,'settings'=>[],'roles'=>0],'Prepared subsite keeps data: '.wp_json_encode($after));
uop_assert($stored()===$homeBefore,'Main site lost data although no removal was prepared there: '.wp_json_encode($stored()));
uop_assert($homeSeed===get_option('uop_default_organization_id')&&Installer::health()['status']==='good','Main site data changed by the removal on the subsite');
echo "PASS: network-wide activation refused; multisite subsite prefix, independent locks/schema/state, reactivation and site-scoped cache cleanup; full removal per site.\n";
