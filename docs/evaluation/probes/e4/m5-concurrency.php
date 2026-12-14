<?php
/**
 * E4 evaluation probe (never committed): concurrent duplicate execution of M5 workers.
 * Synthetic data, disposable database only. Usage: php e4m5-concurrency.php [worker <dir> <scenario> <index>]
 */
if ( '1' !== getenv( 'UOP_TEST_ALLOW_DATABASE' ) || ! getenv( 'WP_ROOT' ) ) {
	throw new RuntimeException( 'Disposable test database required.' );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require getenv( 'WP_ROOT' ) . '/wp-load.php';

use UOP\Application\Communication\{EmailMessageService, EmailTemplateCatalog, EmailTemplateRules, EmailTemplateService};
use UOP\Application\Consent\ConsentRecordService;
use UOP\Application\Export\{ExportJobService, PersonExportGenerator};
use UOP\Application\Policy\{Actor, PolicyService};
use UOP\Core\{CorrelationId, PublicId, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, ConsentRecordRepository, ConsentRepository, DelegationRepository, EmailMessageRepository, EmailTemplateRepository, ExportJobRepository, Installer, OutboxRepository, PersonRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Export\LocalExportStorage;
use UOP\Infrastructure\Queue\EmailDeliveryWorker;

global $wpdb;
$db     = new WpdbConnection( $wpdb );
$prefix = $wpdb->prefix . 'uop_';

function e4_kit( WpdbConnection $db, string $prefix, int $admin ): array {
	$people   = new PersonRepository( $db, $prefix );
	$policy   = new PolicyService( $people, new DelegationRepository( $db, $prefix ), new AssignmentRepository( $db, $prefix ), static fn ( int $u, string $c ): bool => $u === $admin );
	$tx       = new TransactionManager( $db, static function ( int $delay ): void { usleep( $delay ); }, static function ( Throwable $e ): void {} );
	$audit    = new AuditWriter( $db, $prefix );
	$outbox   = new OutboxRepository( $db, $prefix );
	$catalog  = new EmailTemplateCatalog();
	$rules    = new EmailTemplateRules( $catalog );
	$tpl      = new EmailTemplateService( $catalog, $rules, new EmailTemplateRepository( $db, $prefix ), $policy, $tx, $audit, $outbox );
	$messages = new EmailMessageRepository( $db, $prefix );
	$jobs     = new ExportJobRepository( $db, $prefix );
	return array(
		'people'  => $people,
		'queue'   => new EmailMessageService( $tpl, $rules, $messages, $policy, $tx, $audit, $outbox ),
		'worker'  => new EmailDeliveryWorker( $db, $prefix, $messages, $tx ),
		'consent' => new ConsentRecordService( new ConsentRecordRepository( $db, $prefix ), new ConsentRepository( $db, $prefix ), $policy, $tx, $audit, $outbox ),
		'exports' => new ExportJobService( $jobs, new PersonExportGenerator( $people, $policy ), new LocalExportStorage(), $policy, $tx, $audit, $outbox ),
		'jobs'    => $jobs,
	);
}

if ( 'worker' === ( $argv[1] ?? '' ) ) {
	$dir      = (string) $argv[2];
	$scenario = (string) $argv[3];
	$index    = (int) $argv[4];
	$in       = json_decode( (string) file_get_contents( $dir . '/inputs.json' ), true, 16, JSON_THROW_ON_ERROR );
	$kit      = e4_kit( $db, $prefix, (int) $in['admin'] );
	$scope    = new OrgScope( (int) $in['org'] );
	file_put_contents( "$dir/ready-$scenario-$index", '1' );
	$start = microtime( true );
	while ( ! is_file( "$dir/go-$scenario" ) && microtime( true ) - $start < 120 ) {
		usleep( 2000 );
	}
	$result = 'noop';
	try {
		if ( 'mail' === $scenario ) {
			add_filter(
				'pre_wp_mail',
				static function () use ( $dir, $index ) {
					usleep( 150000 );
					file_put_contents( "$dir/sent-$index", '1' );
					return true;
				}
			);
			$kit['worker']->deliver( $scope->id, $in['mail'] );
			$result = 'returned';
		} elseif ( 'consent' === $scenario ) {
			$kit['consent']->withdraw( new Actor( (int) $in['admin'] ), $scope, PublicId::from_string( $in['consent'] ), PublicId::generate(), gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
			$result = 'withdrawn';
		} elseif ( 'export' === $scenario ) {
			$kit['exports']->process( $scope, PublicId::from_string( $in['export'] ), gmdate( 'Y-m-d H:i:s' ) );
			$result = 'returned';
		}
	} catch ( Throwable $e ) {
		$result = 'error:' . get_class( $e ) . ':' . $e->getMessage();
	}
	file_put_contents( "$dir/result-$scenario-$index", $result );
	exit( 0 );
}

// ---- parent
$manifest = new SchemaManifest( dirname( __DIR__, 2 ) . '/schema/manifest.json' );
foreach ( array_keys( $manifest->tables() ) as $table ) {
	$db->execute( 'DROP TABLE IF EXISTS %i', array( $prefix . $table ) );
}
foreach ( array( 'uop_db_version', 'uop_data_version', 'uop_migration_progress_1', 'uop_migration_status', 'uop_default_organization_id' ) as $option ) {
	delete_option( $option );
}
Installer::runner()->run();
$scope = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
$admin = get_user_by( 'login', 'uop_test_admin' );
if ( ! $admin ) {
	throw new RuntimeException( 'Disposable admin missing.' );
}
wp_set_current_user( $admin->ID );
$actor = new Actor( (int) $admin->ID );
$kit   = e4_kit( $db, $prefix, (int) $admin->ID );
$now   = gmdate( 'Y-m-d H:i:s' );

$mail = $kit['queue']->queue( $actor, $scope, PublicId::generate(), 'race@example.invalid', 'registration_received', 'de_DE', array( 'participant_name' => 'Race', 'event_title' => 'Race' ), null, $now, CorrelationId::generate() );

$person = PublicId::generate();
$kit['people']->create( $scope, $person, 'Race subject', null, $now );
$person_id = (int) $kit['people']->find( $scope, $person )['id'];
for ( $i = 0; $i < 40; $i++ ) {
	$kit['people']->create( $scope, PublicId::generate(), 'Race export ' . $i, null, $now );
}
$def = PublicId::generate();
$db->execute( 'INSERT INTO %i (public_id,organization_id,consent_key,title,status,created_at,updated_at) VALUES (%s,%d,%s,%s,%s,%s,%s)', array( $prefix . 'consent_definitions', $def->to_binary(), $scope->id, 'race', 'Race', 'active', $now, $now ) );
$def_id  = (int) $db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $prefix . 'consent_definitions', $def->to_binary() ) )[0]['id'];
$ver     = PublicId::generate();
$content = 'Synthetic consent wording for the concurrency probe.';
$db->execute( 'INSERT INTO %i (public_id,definition_id,version,content,document_hash,published_by_user_id,published_at) VALUES (%s,%d,%d,%s,%s,%d,%s)', array( $prefix . 'consent_versions', $ver->to_binary(), $def_id, 1, $content, hash( 'sha256', $content, true ), $admin->ID, $now ) );
$ver_id = (int) $db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $prefix . 'consent_versions', $ver->to_binary() ) )[0]['id'];
$reg    = PublicId::generate();
$db->execute( 'INSERT INTO %i (public_id,submission_key,organization_id,person_id,event_post_id,form_version_id,status,source,submitted_at,created_at,updated_at) VALUES (%s,%s,%d,%d,%d,%d,%s,%s,%s,%s,%s)', array( $prefix . 'registrations', $reg->to_binary(), PublicId::generate()->to_binary(), $scope->id, $person_id, 99, 1, 'accepted', 'portal', $now, $now, $now ) );
$reg_id = (int) $db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $prefix . 'registrations', $reg->to_binary() ) )[0]['id'];
$rec    = PublicId::generate();
$db->execute( 'INSERT INTO %i (public_id,organization_id,definition_version_id,subject_person_id,actor_user_id,registration_id,decision,auth_context,decided_at) VALUES (%s,%d,%d,%d,%d,%d,%s,%s,%s)', array( $prefix . 'consent_records', $rec->to_binary(), $scope->id, $ver_id, $person_id, $admin->ID, $reg_id, 'granted', 'self', $now ) );
$rec_id = (int) $db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $prefix . 'consent_records', $rec->to_binary() ) )[0]['id'];

$export = $kit['exports']->request( $actor, $scope, PublicId::generate(), array( 'public_id', 'display_name' ), 'active', $now, CorrelationId::generate() );

$dir = sys_get_temp_dir() . '/e4m5-race-' . bin2hex( random_bytes( 6 ) );
mkdir( $dir, 0700 );
file_put_contents( $dir . '/inputs.json', json_encode( array( 'admin' => (int) $admin->ID, 'org' => $scope->id, 'mail' => $mail->to_string(), 'consent' => $rec->to_string(), 'export' => $export->to_string() ) ) );
$private_before = count( glob( rtrim( realpath( sys_get_temp_dir() ), '/' ) . '/uop-private-*/*.csv' ) ?: array() );
$workers        = 12;
$summary        = array();
foreach ( array( 'mail', 'consent', 'export' ) as $scenario ) {
	$procs = array();
	for ( $i = 0; $i < $workers; $i++ ) {
		$procs[] = proc_open( array( PHP_BINARY, __FILE__, 'worker', $dir, $scenario, (string) $i ), array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', "$dir/stderr-$scenario-$i", 'w' ) ), $pipes );
	}
	$start = microtime( true );
	while ( count( glob( "$dir/ready-$scenario-*" ) ) < $workers && microtime( true ) - $start < 90 ) {
		usleep( 20000 );
	}
	$ready = count( glob( "$dir/ready-$scenario-*" ) );
	file_put_contents( "$dir/go-$scenario", '1' );
	foreach ( $procs as $proc ) {
		proc_close( $proc );
	}
	$results = array();
	foreach ( glob( "$dir/result-$scenario-*" ) as $file ) {
		$value             = (string) file_get_contents( $file );
		$results[ $value ] = ( $results[ $value ] ?? 0 ) + 1;
	}
	$summary[ $scenario ] = array( 'ready' => $ready, 'results' => $results );
}
$summary['mail']['wp_mail_calls']        = count( glob( "$dir/sent-*" ) );
$summary['mail']['row']                  = $db->rows( 'SELECT status, attempts FROM %i WHERE public_id=%s', array( $prefix . 'email_messages', $mail->to_binary() ) )[0];
$summary['consent']['successors']        = count( $db->rows( 'SELECT id FROM %i WHERE supersedes_record_id=%d', array( $prefix . 'consent_records', $rec_id ) ) );
$summary['consent']['audit_withdrawn']   = count( $db->rows( "SELECT id FROM %i WHERE action='consent.withdrawn'", array( $prefix . 'audit_log' ) ) );
$summary['consent']['outbox_withdrawn']  = count( $db->rows( "SELECT id FROM %i WHERE event_name='consent.withdrawn'", array( $prefix . 'domain_events' ) ) );
$summary['export']['row']                = $db->rows( 'SELECT status, row_count, error_code FROM %i WHERE public_id=%s', array( $prefix . 'export_jobs', $export->to_binary() ) )[0];
$summary['export']['new_private_files']  = count( glob( rtrim( realpath( sys_get_temp_dir() ), '/' ) . '/uop-private-*/*.csv' ) ?: array() ) - $private_before;
$summary['export']['leftover_tmp_files'] = count( glob( rtrim( realpath( sys_get_temp_dir() ), '/' ) . '/uop-private-*/*.tmp' ) ?: array() );
echo "\nPROBE-RACE: " . json_encode( $summary ) . "\n";
$ok = 1 === $summary['mail']['wp_mail_calls'] && 1 === $summary['consent']['successors'] && 'ready' === $summary['export']['row']['status'] && 1 === $summary['export']['new_private_files'];
echo 'PROBE-RACE-VERDICT: ' . ( $ok ? 'single-execution held' : 'DUPLICATE OR LOST EXECUTION' ) . "\n";
exit( $ok ? 0 : 1 );
