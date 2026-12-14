<?php
/**
 * Uncommitted E4 security probe: N simultaneous public guest submissions from
 * ONE peer address against the non-atomic transient limiter (limit: 6 / 15 min).
 * Disposable database only; synthetic data; no mail is sent (no worker runs).
 */
if ( '1' !== getenv( 'UOP_TEST_ALLOW_DATABASE' ) || ! getenv( 'WP_ROOT' ) ) {
	throw new RuntimeException( 'Probe requires the disposable test database.' );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require getenv( 'WP_ROOT' ) . '/wp-load.php';
require __DIR__ . '/zzsec-as-stub.php';

use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Application\Registration\RegistrationConfigurationService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\Installer;
use UOP\Infrastructure\Database\WpdbConnection;

function zzsec_boot(): \UOP\Core\ServiceContainer {
	if ( ! post_type_exists( 'uop_event' ) ) {
		\UOP\Core\EventModule::register_type();
	}
	$container = new \UOP\Core\ServiceContainer();
	$modules   = new \UOP\Extension\ModuleRegistry();
	foreach ( array( \UOP\Core\FoundationModule::class, \UOP\Core\IdentityModule::class, \UOP\Core\EventModule::class, \UOP\Core\M3Module::class, \UOP\Core\M4Module::class, \UOP\Core\M5Module::class, \UOP\Core\M6Module::class ) as $module ) {
		$modules->add( new $module() );
	}
	( new \UOP\Core\Kernel( $container, $modules ) )->boot();
	add_filter( 'uop_guest_verification_enabled', '__return_true' );
	add_filter( 'home_url', static fn ( string $url ): string => str_replace( 'http://', 'https://', $url ) );
	$_SERVER['HTTPS']       = 'on';
	$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
	return $container;
}

global $wpdb;
$mode = $argv[1] ?? 'run';
if ( 'worker' === $mode ) {
	$directory = $argv[2];
	$index     = (int) $argv[3];
	$input     = json_decode( (string) file_get_contents( $directory . '/inputs.json' ), true, 16, JSON_THROW_ON_ERROR );
	zzsec_boot();
	rest_get_server();
	file_put_contents( $directory . '/ready-' . $index, '1' );
	$start = microtime( true );
	while ( ! is_file( $directory . '/go' ) && microtime( true ) - $start < 90 ) {
		usleep( 2000 );
	}
	$request = new WP_REST_Request( 'POST', '/uop/v1/registrations/guest' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'event_id' => $input['event'], 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Race ' . $index, 'contact' => 'race-victim@example.invalid' ) ) ) );
	$status = rest_do_request( $request )->get_status();
	file_put_contents( $directory . '/result-' . $index . '.json', wp_json_encode( array( 'status' => $status ) ) );
	exit( 0 );
}

$workers = 30;
Installer::runner()->run();
delete_option( 'uop_caps_version' );
CapabilityRegistry::install();
$container = zzsec_boot();
$db        = new WpdbConnection( $wpdb );
$prefix    = $wpdb->prefix . 'uop_';
$scope     = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
$admin     = get_user_by( 'login', 'uop_test_admin' );
wp_set_current_user( $admin->ID );
$actor = new Actor( (int) $admin->ID );
$now   = gmdate( 'Y-m-d H:i:s' );
$post  = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'Guest race', 'post_status' => 'publish' ), true );
$event = $container->get( EventService::class )->configure( $actor, $scope, $post, 'Europe/Berlin', $now, CorrelationId::generate() );
$forms = $container->get( FormService::class );
$form  = $forms->create( $actor, $scope, 'zzsec_race', 'Registration', 'event', array( 'schema_version' => 1, 'fields' => array( array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ), array( 'key' => 'contact', 'type' => 'email', 'label' => 'Contact', 'required' => true ) ) ), $now, CorrelationId::generate() );
$forms->publish( $actor, $scope, $form, 1, $now, CorrelationId::generate() );
$container->get( RegistrationConfigurationService::class )->bind( $actor, $scope, $event, $form, $now, CorrelationId::generate() );
$db->execute( 'UPDATE %i SET visibility = %s, require_email_verification = 1 WHERE organization_id = %d AND public_id = %s', array( $prefix . 'event_settings', 'public', $scope->id, $event->to_binary() ) );
wp_set_current_user( 0 );

$directory = sys_get_temp_dir() . '/zzsec-race-' . bin2hex( random_bytes( 8 ) );
mkdir( $directory, 0700 );
file_put_contents( $directory . '/inputs.json', wp_json_encode( array( 'event' => $event->to_string() ) ) );
$processes = array();
for ( $i = 0; $i < $workers; ++$i ) {
	$log         = $directory . '/worker-' . $i . '.log';
	$processes[] = proc_open( array( PHP_BINARY, __FILE__, 'worker', $directory, (string) $i ), array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', $log, 'w' ), 2 => array( 'file', $log, 'a' ) ), $pipes );
}
$started = microtime( true );
while ( count( glob( $directory . '/ready-*' ) ) !== $workers && microtime( true ) - $started < 90 ) {
	usleep( 50000 );
}
$ready = count( glob( $directory . '/ready-*' ) );
file_put_contents( $directory . '/go', '1' );
$statuses = array();
foreach ( $processes as $i => $process ) {
	proc_close( $process );
	$data       = is_file( $directory . '/result-' . $i . '.json' ) ? json_decode( (string) file_get_contents( $directory . '/result-' . $i . '.json' ), true ) : null;
	$statuses[] = $data['status'] ?? ( 'no-result: ' . substr( (string) @file_get_contents( $directory . '/worker-' . $i . '.log' ), 0, 300 ) );
}
$rows = $db->rows( "SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND source = 'guest'", array( $prefix . 'registrations', $scope->id ) );
echo 'RACE workers_ready=' . $ready . ' statuses=' . wp_json_encode( array_count_values( array_map( 'strval', $statuses ) ) ) . ' guest_registrations=' . (int) $rows[0]['n'] . ' documented_limit=6' . PHP_EOL;
// Limiter state after the burst, read straight from the options table.
$limit_key = 'uop_guest_' . hash( 'sha256', $scope->id . ':' . $event->to_string() . ':198.51.100.77' );
$stored    = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $limit_key ) );
echo 'RACE limiter_counter_after_burst=' . wp_json_encode( $stored ) . PHP_EOL;
$_SERVER['REMOTE_ADDR'] = '198.51.100.77';
rest_get_server();
$sequential = array();
for ( $i = 0; $i < 8; ++$i ) {
	$request = new WP_REST_Request( 'POST', '/uop/v1/registrations/guest' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( (string) wp_json_encode( array( 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'After', 'contact' => 'race-victim@example.invalid' ) ) ) );
	$sequential[] = rest_do_request( $request )->get_status();
}
$rows = $db->rows( "SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND source = 'guest'", array( $prefix . 'registrations', $scope->id ) );
echo 'RACE sequential_followups=' . wp_json_encode( $sequential ) . ' total_guest_registrations_same_peer_same_window=' . (int) $rows[0]['n'] . PHP_EOL;
foreach ( glob( $directory . '/*' ) ?: array() as $file ) {
	unlink( $file );
}
rmdir( $directory );
