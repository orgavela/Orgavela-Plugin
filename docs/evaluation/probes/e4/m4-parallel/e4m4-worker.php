<?php
/**
 * E4/M4 evaluation probe worker: one real M4 command on an own database session.
 * Synthetic data only; disposable database only; never commit.
 */
if ( '1' !== getenv( 'UOP_TEST_ALLOW_DATABASE' ) || ! getenv( 'WP_ROOT' ) ) {
	throw new RuntimeException( 'Disposable test database required.' );
}
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require getenv( 'WP_ROOT' ) . '/wp-load.php';
require __DIR__ . '/e4m4-common.php';

use UOP\Application\Policy\Actor;
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\WpdbConnection;

$dir   = $argv[1] ?? '';
$index = (int) ( $argv[2] ?? -1 );
$in    = json_decode( (string) file_get_contents( $dir . '/inputs.json' ), true, 32, JSON_THROW_ON_ERROR );
$job   = $in['jobs'][ $index ];
global $wpdb;
if ( ! post_type_exists( 'uop_event' ) ) {
	register_post_type( 'uop_event', array( 'public' => true ) );
}
$admin = (int) $in['admin'];
wp_set_current_user( $admin );
$db    = new WpdbConnection( $wpdb );
$s     = e4m4_services( $db, $wpdb->prefix . 'uop_', static fn ( int $u, string $cap ): bool => $u === $admin );
$scope = new OrgScope( (int) $in['org'] );
$actor = new Actor( $admin );
$id    = static fn ( string $k ) => PublicId::from_string( $job[ $k ] );
$cmd   = isset( $job['command'] ) ? PublicId::from_string( $job['command'] ) : PublicId::generate();
$now   = $job['now'] ?? $in['now'];
file_put_contents( $dir . '/ready-' . $index, '1' );
$start = microtime( true );
while ( ! is_file( $dir . '/go' ) && microtime( true ) - $start < 120 ) {
	usleep( 2000 );
}
$t0 = microtime( true );
try {
	$out = match ( $job['op'] ) {
		'decide'       => $s['capacity']->decide( $actor, $scope, $id( 'registration' ), $id( 'bucket' ), $cmd, $now, CorrelationId::generate() ),
		'accept'       => ( function () use ( $s, $actor, $scope, $id, $job, $cmd, $now ) { $s['lifecycle']->accept_offer( $actor, $scope, $id( 'offer' ), $job['token'], $cmd, $now, CorrelationId::generate() ); return 'accepted'; } )(),
		'cancel'       => ( function () use ( $s, $actor, $scope, $id, $cmd, $now ) { $s['lifecycle']->cancel( $actor, $scope, $id( 'registration' ), $cmd, $now, CorrelationId::generate() ); return 'cancelled'; } )(),
		'cancel_offer' => ( function () use ( $s, $actor, $scope, $id, $cmd, $now ) { $o = $s['lifecycle']->cancel_and_offer_next( $actor, $scope, $id( 'registration' ), $cmd, $now, CorrelationId::generate() ); return $o ? 'offer:' . $o['public_id'] : 'no-offer'; } )(),
		'offer_next'   => ( function () use ( $s, $actor, $scope, $id, $cmd, $now ) { $o = $s['lifecycle']->offer_next( $actor, $scope, $id( 'bucket' ), $cmd, $now, CorrelationId::generate() ); return $o ? 'offer:' . $o['public_id'] : 'no-offer'; } )(),
		'expire'       => $s['lifecycle']->expire_offer( $actor, $scope, $id( 'offer' ), $cmd, $now, CorrelationId::generate() ) ? 'expired' : 'not-expired',
		'submit'       => $s['submit']->submit( $actor, $scope, $id( 'person' ), $id( 'event' ), null, $cmd, $job['fields'], $now, CorrelationId::generate() )->to_string(),
		'submit_guest' => $s['submit']->submit_guest( $scope, $id( 'event' ), null, $cmd, $job['fields'], $now, CorrelationId::generate() )->to_string(),
		'verify'       => $s['verification']->verify( $scope, $id( 'registration' ), $job['token'], $now, CorrelationId::generate() ) ? 'verified' : 'not-verified',
		'event_cancel' => 'event-cancelled:' . $s['cancel_event']->cancel( $actor, $scope, $id( 'event' ), $cmd, $now, CorrelationId::generate() ),
		'transition'   => ( function () use ( $s, $actor, $scope, $id, $job, $cmd, $now ) { $s['transition']->transition( $actor, $scope, $id( 'registration' ), $job['target'], $cmd, $now, CorrelationId::generate() ); return 'transitioned'; } )(),
	};
	$result = array( 'ok' => true, 'out' => $out );
} catch ( Throwable $e ) {
	$result = array( 'ok' => false, 'class' => get_class( $e ), 'code' => $e->getCode(), 'message' => $e->getMessage() );
}
$result['ms'] = (int) round( ( microtime( true ) - $t0 ) * 1000 );
file_put_contents( $dir . '/result-' . $index . '.json', wp_json_encode( $result ) );
exit( 0 );
