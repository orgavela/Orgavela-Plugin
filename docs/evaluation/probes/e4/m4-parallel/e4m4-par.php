<?php
/**
 * E4/M4 evaluation probe driver: real parallel PHP processes, independent InnoDB sessions.
 * Synthetic data only; disposable database only; never commit.
 * Usage: php tests/Fixtures/e4m4-par.php [scenario ...]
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
use UOP\Infrastructure\Database\{Installer, WpdbConnection};

global $wpdb;
Installer::runner()->run();
$prefix = $wpdb->prefix . 'uop_';
$db     = new WpdbConnection( $wpdb );
$scope  = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
$admin  = get_user_by( 'login', 'uop_test_admin' );
wp_set_current_user( $admin->ID );
if ( ! post_type_exists( 'uop_event' ) ) {
	register_post_type( 'uop_event', array( 'public' => true ) );
}
$admin_id = (int) $admin->ID;
$s        = e4m4_services( $db, $prefix, static fn ( int $u, string $cap ): bool => $u === $admin_id );
$actor    = new Actor( $admin_id );
$NOW      = '2030-02-01 09:00:00';
$corr     = static fn () => CorrelationId::generate();

/** Build one event with a bound one-field form (plus optional contact field) and a bucket. */
$world = function ( int $capacity, bool $guest = false ) use ( $s, $actor, $scope, $NOW, $corr, $db, $prefix ): array {
	$fields = array( array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ) );
	if ( $guest ) {
		$fields[] = array( 'key' => 'contact', 'type' => 'email', 'label' => 'Mail', 'required' => true );
	}
	$post  = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'E4 par ' . bin2hex( random_bytes( 3 ) ), 'post_status' => 'publish' ), true );
	$event = $s['event']->configure( $actor, $scope, $post, 'Europe/Berlin', $NOW, $corr() );
	$form  = $s['form']->create( $actor, $scope, 'par_' . bin2hex( random_bytes( 4 ) ), 'Par', 'event', array( 'schema_version' => 1, 'fields' => $fields ), $NOW, $corr() );
	$s['form']->publish( $actor, $scope, $form, 1, $NOW, $corr() );
	$s['config']->bind( $actor, $scope, $event, $form, $NOW, $corr() );
	if ( $guest ) {
		$db->execute( "UPDATE %i SET visibility = 'public', require_email_verification = 1 WHERE public_id = %s", array( $prefix . 'event_settings', $event->to_binary() ) );
	}
	$bucket = $capacity > 0 ? $s['capacity']->create_general_bucket( $actor, $scope, $event, $capacity, $NOW, $corr() ) : null;
	return array( 'post' => $post, 'event' => $event, 'bucket' => $bucket );
};
$person = function () use ( $s, $scope, $NOW ): PublicId {
	$p = PublicId::generate();
	$s['people']->create( $scope, $p, 'Par person', null, $NOW );
	return $p;
};
$reg = function ( array $w ) use ( $s, $actor, $scope, $NOW, $corr, $person ): PublicId {
	return $s['submit']->submit( $actor, $scope, $person(), $w['event'], null, PublicId::generate(), array( 'name' => 'N' ), $NOW, $corr() );
};
$q   = static fn ( string $sql, array $args = array() ) => $db->rows( $sql, $args );
$one = static fn ( string $sql, array $args = array() ): int => (int) array_values( $db->rows( $sql, $args )[0] )[0];

/** Launch all jobs behind one barrier and return their results in job order. */
$run = function ( array $jobs ) use ( $admin_id, $scope, $NOW ): array {
	$dir = sys_get_temp_dir() . '/e4m4-' . bin2hex( random_bytes( 8 ) );
	mkdir( $dir, 0700 );
	file_put_contents( $dir . '/inputs.json', json_encode( array( 'admin' => $admin_id, 'org' => $scope->id, 'now' => $NOW, 'jobs' => $jobs ), JSON_THROW_ON_ERROR ) );
	$procs = array();
	foreach ( array_keys( $jobs ) as $i ) {
		$log     = $dir . '/worker-' . $i . '.log';
		$procs[] = proc_open( array( PHP_BINARY, __DIR__ . '/e4m4-worker.php', $dir, (string) $i ), array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', $log, 'w' ), 2 => array( 'file', $log, 'a' ) ), $pipes );
	}
	$t = microtime( true );
	while ( count( glob( $dir . '/ready-*' ) ) !== count( $jobs ) && microtime( true ) - $t < 120 ) {
		usleep( 20000 );
	}
	$ready = count( glob( $dir . '/ready-*' ) );
	file_put_contents( $dir . '/go', '1' );
	$results = array();
	foreach ( $procs as $i => $p ) {
		proc_close( $p );
		$file      = $dir . '/result-' . $i . '.json';
		$results[] = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array( 'ok' => false, 'class' => 'NO_RESULT', 'code' => 0, 'message' => substr( (string) @file_get_contents( $dir . '/worker-' . $i . '.log' ), 0, 300 ) );
	}
	foreach ( glob( $dir . '/*' ) ?: array() as $f ) {
		unlink( $f );
	}
	rmdir( $dir );
	if ( $ready !== count( $jobs ) ) {
		echo '  (warning: only ' . $ready . '/' . count( $jobs ) . " workers reached the barrier)\n";
	}
	return $results;
};
$tally = static function ( array $results ): array {
	$t = array();
	foreach ( $results as $r ) {
		$k       = $r['ok'] ? 'ok:' . ( preg_match( '/^(offer|[0-9a-f]{8}-)/', (string) $r['out'] ) ? ( str_starts_with( (string) $r['out'], 'offer' ) ? 'offer' : 'uuid' ) : $r['out'] ) : 'err:' . ( 'UOP\\Infrastructure\\Database\\DatabaseException' === $r['class'] ? 'DB' . $r['code'] : $r['message'] );
		$t[ $k ] = ( $t[ $k ] ?? 0 ) + 1;
	}
	ksort( $t );
	return $t;
};
$report = static function ( string $name, bool $pass, array $data ): void {
	echo ( $pass ? 'PASS ' : 'FAIL ' ) . $name . ' ' . json_encode( $data, JSON_UNESCAPED_SLASHES ) . PHP_EOL;
};
$bucket_pk = static fn ( PublicId $b ): int => (int) $db->rows( 'SELECT id FROM %i WHERE public_id = %s', array( $prefix . 'capacity_buckets', $b->to_binary() ) )[0]['id'];
$reg_pk    = static fn ( PublicId $r ): int => (int) $db->rows( 'SELECT id FROM %i WHERE public_id = %s', array( $prefix . 'registrations', $r->to_binary() ) )[0]['id'];
$status    = static fn ( PublicId $r ): string => (string) $db->rows( 'SELECT status FROM %i WHERE public_id = %s', array( $prefix . 'registrations', $r->to_binary() ) )[0]['status'];
$occupied  = static fn ( PublicId $b ): int => (int) $db->rows( "SELECT COUNT(*) AS n FROM %i c INNER JOIN %i b ON b.id = c.bucket_id WHERE b.public_id = %s AND c.status IN ('held','confirmed')", array( $prefix . 'capacity_claims', $prefix . 'capacity_buckets', $b->to_binary() ) )[0]['n'];
/** Structural invariants of one bucket that must hold after any interleaving. */
$consistency = static function ( array $w ) use ( $db, $prefix ): array {
	$post = (int) $w['post'];
	$bad  = array();
	$rows = $db->rows(
		"SELECT r.id, r.status, c.status AS claim, e.status AS entry, (SELECT COUNT(*) FROM %i o WHERE o.registration_id = r.id AND o.status = 'offered') AS live_offers FROM %i r LEFT JOIN %i c ON c.registration_id = r.id LEFT JOIN %i e ON e.registration_id = r.id WHERE r.event_post_id = %d",
		array( $prefix . 'waitlist_offers', $prefix . 'registrations', $prefix . 'capacity_claims', $prefix . 'waitlist_entries', $post )
	);
	foreach ( $rows as $r ) {
		$expect = match ( $r['status'] ) {
			'accepted'   => 'confirmed' === $r['claim'] && in_array( $r['entry'], array( null, 'accepted' ), true ) && 0 === (int) $r['live_offers'],
			'offered'    => 'held' === $r['claim'] && 'offered' === $r['entry'] && 1 === (int) $r['live_offers'],
			'waitlisted' => in_array( $r['claim'], array( null, 'released' ), true ) && 'waiting' === $r['entry'] && 0 === (int) $r['live_offers'],
			'cancelled'  => in_array( $r['claim'], array( null, 'released' ), true ) && in_array( $r['entry'], array( null, 'cancelled', 'accepted' ), true ) && 0 === (int) $r['live_offers'],
			default      => null === $r['claim'] && null === $r['entry'] && 0 === (int) $r['live_offers'],
		};
		if ( ! $expect ) {
			$bad[] = $r;
		}
	}
	return $bad;
};

$scenarios = array();

// S1: one registration, one command id, fifty simultaneous deliveries.
$scenarios['s1_same_command_x50'] = function () use ( $world, $reg, $run, $tally, $report, $one, $prefix, $occupied, $reg_pk ): void {
	$w    = $world( 1 );
	$r    = $reg( $w );
	$cmd  = PublicId::generate()->to_string();
	$res  = $run( array_fill( 0, 50, array( 'op' => 'decide', 'registration' => $r->to_string(), 'bucket' => $w['bucket']->to_string(), 'command' => $cmd ) ) );
	$t    = $tally( $res );
	$hist = $one( "SELECT COUNT(*) FROM %i WHERE registration_id = %d AND to_status IN ('accepted','waitlisted')", array( $prefix . 'registration_history', $reg_pk( $r ) ) );
	$evt  = $one( "SELECT COUNT(*) FROM %i WHERE aggregate_type = 'registration' AND aggregate_id = %d AND event_name = 'registration.capacity_decided'", array( $prefix . 'domain_events', $reg_pk( $r ) ) );
	$aud  = $one( "SELECT COUNT(*) FROM %i WHERE object_type = 'registration' AND object_id = %d AND action = 'registration.capacity_decided'", array( $prefix . 'audit_log', $reg_pk( $r ) ) );
	$report( 's1_same_command_x50', array( 'ok:accepted' => 50 ) === $t && 1 === $occupied( $w['bucket'] ) && 1 === $hist && 1 === $evt && 1 === $aud, array( 'results' => $t, 'occupied' => $occupied( $w['bucket'] ), 'history' => $hist, 'outbox' => $evt, 'audit' => $aud ) );
};

// S2: capacity 5, fifty different registrations.
$scenarios['s2_capacity5_x50'] = function () use ( $world, $reg, $run, $tally, $report, $one, $prefix, $occupied, $consistency ): void {
	$w    = $world( 5 );
	$jobs = array();
	for ( $i = 0; $i < 50; ++$i ) {
		$jobs[] = array( 'op' => 'decide', 'registration' => $reg( $w )->to_string(), 'bucket' => $w['bucket']->to_string() );
	}
	$t   = $tally( $run( $jobs ) );
	$evt = $one( "SELECT COUNT(*) FROM %i d INNER JOIN %i r ON r.id = d.aggregate_id WHERE d.aggregate_type = 'registration' AND d.event_name = 'registration.capacity_decided' AND r.event_post_id = %d", array( $prefix . 'domain_events', $prefix . 'registrations', $w['post'] ) );
	$report( 's2_capacity5_x50', array( 'ok:accepted' => 5, 'ok:waitlisted' => 45 ) === $t && 5 === $occupied( $w['bucket'] ) && 50 === $evt && array() === $consistency( $w ), array( 'results' => $t, 'occupied' => $occupied( $w['bucket'] ), 'outbox' => $evt, 'inconsistent' => $consistency( $w ) ) );
};

// S3: thirty simultaneous acceptances of one offer with the correct token.
$scenarios['s3_accept_same_offer_x30'] = function () use ( $world, $reg, $run, $tally, $report, $one, $prefix, $occupied, $consistency, $s, $actor, $scope, $NOW, $corr, $reg_pk, $status ): void {
	$w = $world( 1 );
	$a = $reg( $w );
	$b = $reg( $w );
	$s['capacity']->decide( $actor, $scope, $a, $w['bucket'], PublicId::generate(), $NOW, $corr() );
	$s['capacity']->decide( $actor, $scope, $b, $w['bucket'], PublicId::generate(), $NOW, $corr() );
	$offer = $s['lifecycle']->cancel_and_offer_next( $actor, $scope, $a, PublicId::generate(), $NOW, $corr() );
	$t     = $tally( $run( array_fill( 0, 30, array( 'op' => 'accept', 'offer' => $offer['public_id'], 'token' => $offer['token'] ) ) ) );
	$hist  = $one( "SELECT COUNT(*) FROM %i WHERE registration_id = %d AND to_status = 'accepted'", array( $prefix . 'registration_history', $reg_pk( $b ) ) );
	$evt   = $one( "SELECT COUNT(*) FROM %i WHERE aggregate_id = %d AND event_name = 'registration.offer_accepted'", array( $prefix . 'domain_events', $reg_pk( $b ) ) );
	$report( 's3_accept_same_offer_x30', 1 === ( $t['ok:accepted'] ?? 0 ) && 29 === array_sum( $t ) - 1 && 'accepted' === $status( $b ) && 1 === $occupied( $w['bucket'] ) && 1 === $hist && 1 === $evt && array() === $consistency( $w ), array( 'results' => $t, 'status' => $status( $b ), 'occupied' => $occupied( $w['bucket'] ), 'history_accepted' => $hist, 'outbox' => $evt, 'inconsistent' => $consistency( $w ) ) );
};

// S4: cancel versus accept on the same offered registration, with one more waiter behind.
$scenarios['s4_cancel_vs_accept'] = function () use ( $world, $reg, $run, $tally, $report, $one, $q, $prefix, $occupied, $consistency, $s, $actor, $scope, $NOW, $corr, $reg_pk, $status ): void {
	$w = $world( 1 );
	$a = $reg( $w );
	$b = $reg( $w );
	$c = $reg( $w );
	foreach ( array( $a, $b, $c ) as $r ) {
		$s['capacity']->decide( $actor, $scope, $r, $w['bucket'], PublicId::generate(), $NOW, $corr() );
	}
	$offer = $s['lifecycle']->cancel_and_offer_next( $actor, $scope, $a, PublicId::generate(), $NOW, $corr() );
	$jobs  = array();
	for ( $i = 0; $i < 15; ++$i ) {
		$jobs[] = array( 'op' => 'accept', 'offer' => $offer['public_id'], 'token' => $offer['token'] );
		$jobs[] = array( 'op' => 'cancel', 'registration' => $b->to_string() );
	}
	$t    = $tally( $run( $jobs ) );
	$hist = array_column( $q( 'SELECT to_status FROM %i WHERE registration_id = %d ORDER BY id', array( $prefix . 'registration_history', $reg_pk( $b ) ) ), 'to_status' );
	$canc = $one( "SELECT COUNT(*) FROM %i WHERE aggregate_id = %d AND event_name = 'registration.cancelled'", array( $prefix . 'domain_events', $reg_pk( $b ) ) );
	$prom = $one( "SELECT COUNT(*) FROM %i d INNER JOIN %i b ON b.id = d.aggregate_id WHERE d.aggregate_type = 'capacity' AND d.event_name = 'capacity.promotion_requested' AND b.public_id = %s", array( $prefix . 'domain_events', $prefix . 'capacity_buckets', $w['bucket']->to_binary() ) );
	$ok   = 'cancelled' === $status( $b ) && 0 === $occupied( $w['bucket'] ) && 1 === $canc && 1 === $prom && array() === $consistency( $w )
		&& in_array( $hist, array( array( 'submitted', 'waitlisted', 'offered', 'cancelled' ), array( 'submitted', 'waitlisted', 'offered', 'accepted', 'cancelled' ) ), true );
	$report( 's4_cancel_vs_accept', $ok, array( 'results' => $t, 'status_b' => $status( $b ), 'status_c' => $status( $c ), 'occupied' => $occupied( $w['bucket'] ), 'history_b' => $hist, 'cancel_events' => $canc, 'promotion_events' => $prom, 'inconsistent' => $consistency( $w ) ) );
};

// S5: one person, one event, thirty different submission keys.
$scenarios['s5_duplicate_submit_x30'] = function () use ( $world, $person, $run, $tally, $report, $one, $prefix ): void {
	$w    = $world( 0 );
	$p    = $person();
	$jobs = array();
	for ( $i = 0; $i < 30; ++$i ) {
		$jobs[] = array( 'op' => 'submit', 'person' => $p->to_string(), 'event' => $w['event']->to_string(), 'fields' => array( 'name' => 'Dup' ) );
	}
	$t = $tally( $run( $jobs ) );
	$n = $one( 'SELECT COUNT(*) FROM %i WHERE event_post_id = %d', array( $prefix . 'registrations', $w['post'] ) );
	$sn = $one( 'SELECT COUNT(*) FROM %i s INNER JOIN %i r ON r.id = s.registration_id WHERE r.event_post_id = %d', array( $prefix . 'registration_snapshots', $prefix . 'registrations', $w['post'] ) );
	$report( 's5_duplicate_submit_x30', 1 === $n && 1 === $sn && 1 === ( $t['ok:uuid'] ?? 0 ), array( 'results' => $t, 'registrations' => $n, 'snapshots' => $sn ) );
};

// S6: one person, one submission key, thirty simultaneous deliveries.
$scenarios['s6_same_submission_key_x30'] = function () use ( $world, $person, $run, $tally, $report, $one, $prefix ): void {
	$w   = $world( 0 );
	$p   = $person();
	$key = PublicId::generate()->to_string();
	$res = $run( array_fill( 0, 30, array( 'op' => 'submit', 'person' => $p->to_string(), 'event' => $w['event']->to_string(), 'fields' => array( 'name' => 'Same' ), 'command' => $key ) ) );
	$ids = array_unique( array_map( static fn ( $r ) => $r['ok'] ? $r['out'] : 'ERR', $res ) );
	$n   = $one( 'SELECT COUNT(*) FROM %i WHERE event_post_id = %d', array( $prefix . 'registrations', $w['post'] ) );
	$ev  = $one( "SELECT COUNT(*) FROM %i d INNER JOIN %i r ON r.id = d.aggregate_id WHERE d.aggregate_type = 'registration' AND d.event_name = 'registration.submitted' AND r.event_post_id = %d", array( $prefix . 'domain_events', $prefix . 'registrations', $w['post'] ) );
	$report( 's6_same_submission_key_x30', 1 === $n && 1 === $ev && 1 === count( $ids ) && 'ERR' !== reset( $ids ), array( 'results' => $tally( $res ), 'registrations' => $n, 'distinct_ids' => count( $ids ), 'submitted_events' => $ev ) );
};

// S7: thirty simultaneous anonymous guest deliveries of one command.
$scenarios['s7_guest_same_key_x30'] = function () use ( $world, $run, $tally, $report, $one, $prefix ): void {
	$w      = $world( 0, true );
	$key    = PublicId::generate()->to_string();
	$before = $one( 'SELECT COUNT(*) FROM %i', array( $prefix . 'persons' ) );
	$res    = $run( array_fill( 0, 30, array( 'op' => 'submit_guest', 'event' => $w['event']->to_string(), 'fields' => array( 'name' => 'Guest', 'contact' => 'guest@example.invalid' ), 'command' => $key ) ) );
	$ids    = array_unique( array_map( static fn ( $r ) => $r['ok'] ? $r['out'] : 'ERR', $res ) );
	$n      = $one( 'SELECT COUNT(*) FROM %i WHERE event_post_id = %d', array( $prefix . 'registrations', $w['post'] ) );
	$people = $one( 'SELECT COUNT(*) FROM %i', array( $prefix . 'persons' ) ) - $before;
	$sig    = $one( "SELECT COUNT(*) FROM %i d INNER JOIN %i r ON r.id = d.aggregate_id WHERE d.event_name = 'registration.email_verification_required' AND r.event_post_id = %d", array( $prefix . 'domain_events', $prefix . 'registrations', $w['post'] ) );
	$report( 's7_guest_same_key_x30', 1 === $n && 1 === $people && 1 === $sig && 1 === count( $ids ) && 'ERR' !== reset( $ids ), array( 'results' => $tally( $res ), 'registrations' => $n, 'new_persons' => $people, 'verification_signals' => $sig, 'distinct_ids' => count( $ids ) ) );
};

// S8: twenty simultaneous redemptions of one verification token.
$scenarios['s8_verify_same_token_x20'] = function () use ( $world, $run, $tally, $report, $one, $prefix, $s, $actor, $scope, $NOW, $corr, $reg_pk ): void {
	$w = $world( 0, true );
	$g = $s['submit']->submit_guest( $scope, $w['event'], null, PublicId::generate(), array( 'name' => 'G', 'contact' => 'g@example.invalid' ), $NOW, $corr() );
	$t = $s['verification']->issue( $actor, $scope, $g, $NOW, $corr() );
	$r = $tally( $run( array_fill( 0, 20, array( 'op' => 'verify', 'registration' => $g->to_string(), 'token' => $t['token'] ) ) ) );
	$e = $one( "SELECT COUNT(*) FROM %i WHERE aggregate_id = %d AND event_name = 'registration.email_verified'", array( $prefix . 'domain_events', $reg_pk( $g ) ) );
	$report( 's8_verify_same_token_x20', array( 'ok:not-verified' => 19, 'ok:verified' => 1 ) === $r && 1 === $e, array( 'results' => $r, 'verified_events' => $e ) );
};

// S9: storm on one bucket with capacity 3: cancellations, queue promotion and new decisions at once.
$scenarios['s9_mixed_storm'] = function () use ( $world, $reg, $run, $tally, $report, $one, $q, $prefix, $occupied, $consistency, $s, $actor, $scope, $NOW, $corr, $reg_pk, $status ): void {
	$w    = $world( 3 );
	$regs = array();
	$jobs = array();
	for ( $i = 0; $i < 30; ++$i ) {
		$regs[] = $reg( $w );
		$jobs[] = array( 'op' => 'decide', 'registration' => $regs[ $i ]->to_string(), 'bucket' => $w['bucket']->to_string() );
	}
	$phase_a  = $tally( $run( $jobs ) );
	$accepted = array_values( array_filter( $regs, static fn ( $r ) => 'accepted' === $status( $r ) ) );
	$fifo     = array_map( 'intval', array_column( $q( "SELECT w.registration_id FROM %i w INNER JOIN %i b ON b.id = w.bucket_id WHERE b.public_id = %s AND w.status = 'waiting' ORDER BY w.priority DESC, w.joined_at ASC, w.id ASC", array( $prefix . 'waitlist_entries', $prefix . 'capacity_buckets', $w['bucket']->to_binary() ) ), 'registration_id' ) );
	$jobs     = array();
	$fresh    = array();
	foreach ( $accepted as $r ) {
		for ( $i = 0; $i < 3; ++$i ) {
			$jobs[] = array( 'op' => 0 === $i ? 'cancel_offer' : 'cancel', 'registration' => $r->to_string() );
		}
	}
	for ( $i = 0; $i < 15; ++$i ) {
		$jobs[] = array( 'op' => 'offer_next', 'bucket' => $w['bucket']->to_string() );
	}
	for ( $i = 0; $i < 15; ++$i ) {
		$fresh[ $i ] = $reg( $w );
		$jobs[]      = array( 'op' => 'decide', 'registration' => $fresh[ $i ]->to_string(), 'bucket' => $w['bucket']->to_string() );
	}
	shuffle( $jobs );
	$phase_b = $tally( $run( $jobs ) );
	$offered = array_map( 'intval', array_column( $q( "SELECT o.registration_id FROM %i o INNER JOIN %i b ON b.id = o.bucket_id WHERE b.public_id = %s AND o.status = 'offered' ORDER BY o.id", array( $prefix . 'waitlist_offers', $prefix . 'capacity_buckets', $w['bucket']->to_binary() ) ), 'registration_id' ) );
	$bypass  = count( array_filter( $fresh, static fn ( $r ) => 'accepted' === $status( $r ) ) );
	$sorted  = $offered;
	sort( $sorted );
	$expect = array_slice( $fifo, 0, count( $offered ) );
	sort( $expect );
	$occ = $occupied( $w['bucket'] );
	$ok  = 3 === ( $phase_a['ok:accepted'] ?? 0 ) && $occ <= 3 && $occ === count( $offered ) && 0 === $bypass && $sorted === $expect && array() === $consistency( $w )
		&& 0 === count( array_filter( $accepted, static fn ( $r ) => 'cancelled' !== $status( $r ) ) );
	$report( 's9_mixed_storm', $ok, array( 'phase_a' => $phase_a, 'phase_b' => $phase_b, 'occupied' => $occ, 'live_offers' => count( $offered ), 'offers_match_fifo_head' => $sorted === $expect, 'queue_bypass_accepts' => $bypass, 'inconsistent' => $consistency( $w ) ) );
};

// S10: event cancellation racing against thirty decisions (opposite lock order).
$scenarios['s10_event_cancel_vs_decide'] = function () use ( $world, $reg, $run, $tally, $report, $q, $prefix, $occupied, $consistency ): void {
	$w    = $world( 2 );
	$jobs = array();
	for ( $i = 0; $i < 30; ++$i ) {
		$jobs[] = array( 'op' => 'decide', 'registration' => $reg( $w )->to_string(), 'bucket' => $w['bucket']->to_string() );
	}
	for ( $i = 0; $i < 3; ++$i ) {
		$jobs[] = array( 'op' => 'event_cancel', 'event' => $w['event']->to_string() );
	}
	shuffle( $jobs );
	$t     = $tally( $run( $jobs ) );
	$dist  = array();
	foreach ( $q( 'SELECT status, COUNT(*) AS n FROM %i WHERE event_post_id = %d GROUP BY status', array( $prefix . 'registrations', $w['post'] ) ) as $row ) {
		$dist[ $row['status'] ] = (int) $row['n'];
	}
	$event = $q( 'SELECT status FROM %i WHERE event_post_id = %d', array( $prefix . 'event_settings', $w['post'] ) )[0]['status'];
	$report( 's10_event_cancel_vs_decide', 'cancelled' === $event && array( 'cancelled' => 30 ) === $dist && 0 === $occupied( $w['bucket'] ) && array() === $consistency( $w ), array( 'results' => $t, 'event' => $event, 'registrations' => $dist, 'occupied' => $occupied( $w['bucket'] ), 'inconsistent' => $consistency( $w ) ) );
};

// S11: expiry versus acceptance exactly at the boundary instant.
$scenarios['s11_expire_vs_accept_at_boundary'] = function () use ( $world, $reg, $run, $tally, $report, $q, $prefix, $occupied, $consistency, $s, $actor, $scope, $NOW, $corr, $status ): void {
	$w = $world( 1 );
	$a = $reg( $w );
	$b = $reg( $w );
	$s['capacity']->decide( $actor, $scope, $a, $w['bucket'], PublicId::generate(), $NOW, $corr() );
	$s['capacity']->decide( $actor, $scope, $b, $w['bucket'], PublicId::generate(), $NOW, $corr() );
	$offer   = $s['lifecycle']->cancel_and_offer_next( $actor, $scope, $a, PublicId::generate(), $NOW, $corr() );
	$expires = $q( 'SELECT expires_at FROM %i WHERE public_id = %s', array( $prefix . 'waitlist_offers', PublicId::from_string( $offer['public_id'] )->to_binary() ) )[0]['expires_at'];
	$just    = gmdate( 'Y-m-d H:i:s', strtotime( $expires . ' UTC' ) - 1 );
	$jobs    = array();
	for ( $i = 0; $i < 10; ++$i ) {
		$jobs[] = array( 'op' => 'accept', 'offer' => $offer['public_id'], 'token' => $offer['token'], 'now' => $just );
		$jobs[] = array( 'op' => 'expire', 'offer' => $offer['public_id'], 'now' => $expires );
	}
	$t   = $tally( $run( $jobs ) );
	$st  = $status( $b );
	$occ = $occupied( $w['bucket'] );
	$ok  = array() === $consistency( $w ) && ( ( 'accepted' === $st && 1 === $occ && 1 === ( $t['ok:accepted'] ?? 0 ) && 0 === ( $t['ok:expired'] ?? 0 ) ) || ( 'waitlisted' === $st && 0 === $occ && 0 === ( $t['ok:accepted'] ?? 0 ) && 1 === ( $t['ok:expired'] ?? 0 ) ) );
	$report( 's11_expire_vs_accept_at_boundary', $ok, array( 'results' => $t, 'status' => $st, 'occupied' => $occ, 'inconsistent' => $consistency( $w ) ) );
};


// S12: light load variant of S10: N decisions against one event cancellation, repeated.
$scenarios['s12_event_cancel_light_load'] = function () use ( $world, $reg, $run, $tally, $report, $q, $prefix ): void {
	$summary = array();
	foreach ( array( 1, 2, 3, 5, 10 ) as $deciders ) {
		$cancelled = 0;
		$errors    = array();
		for ( $round = 0; $round < 4; ++$round ) {
			$w    = $world( 2 );
			$jobs = array( array( 'op' => 'event_cancel', 'event' => $w['event']->to_string() ) );
			for ( $i = 0; $i < $deciders; ++$i ) {
				$jobs[] = array( 'op' => 'decide', 'registration' => $reg( $w )->to_string(), 'bucket' => $w['bucket']->to_string() );
			}
			$res = $run( $jobs );
			if ( 'cancelled' === $q( 'SELECT status FROM %i WHERE event_post_id = %d', array( $prefix . 'event_settings', $w['post'] ) )[0]['status'] ) {
				++$cancelled;
			}
			if ( ! $res[0]['ok'] ) {
				$errors[] = $res[0]['class'] . ':' . $res[0]['code'];
			}
		}
		$summary[ 'deciders=' . $deciders ] = array( 'event_cancelled_in_rounds' => $cancelled . '/4', 'cancel_errors' => array_count_values( $errors ) );
	}
	$report( 's12_event_cancel_light_load', true, $summary );
};

// S13: one registration, twenty different decision commands at once.
$scenarios['s13_same_registration_distinct_commands_x20'] = function () use ( $world, $reg, $run, $tally, $report, $one, $prefix, $occupied, $consistency, $reg_pk ): void {
	$w    = $world( 3 );
	$r    = $reg( $w );
	$t    = $tally( $run( array_fill( 0, 20, array( 'op' => 'decide', 'registration' => $r->to_string(), 'bucket' => $w['bucket']->to_string() ) ) ) );
	$hist = $one( "SELECT COUNT(*) FROM %i WHERE registration_id = %d AND to_status = 'accepted'", array( $prefix . 'registration_history', $reg_pk( $r ) ) );
	$report( 's13_same_registration_distinct_commands_x20', 1 === ( $t['ok:accepted'] ?? 0 ) && 1 === $occupied( $w['bucket'] ) && 1 === $hist && array() === $consistency( $w ), array( 'results' => $t, 'occupied' => $occupied( $w['bucket'] ), 'history_accepted' => $hist ) );
};

// S14: plain cancellation of a submitted registration racing against its capacity decision.
$scenarios['s14_plain_cancel_vs_decide'] = function () use ( $world, $reg, $run, $tally, $report, $q, $prefix, $occupied, $consistency, $status, $reg_pk ): void {
	$out = array();
	$ok  = true;
	for ( $round = 0; $round < 5; ++$round ) {
		$w    = $world( 1 );
		$r    = $reg( $w );
		$jobs = array();
		for ( $i = 0; $i < 8; ++$i ) {
			$jobs[] = array( 'op' => 'decide', 'registration' => $r->to_string(), 'bucket' => $w['bucket']->to_string() );
			$jobs[] = array( 'op' => 'transition', 'registration' => $r->to_string(), 'target' => 'cancelled' );
		}
		shuffle( $jobs );
		$t    = $tally( $run( $jobs ) );
		$st   = $status( $r );
		$occ  = $occupied( $w['bucket'] );
		$hist = array_column( $q( 'SELECT to_status FROM %i WHERE registration_id = %d ORDER BY id', array( $prefix . 'registration_history', $reg_pk( $r ) ) ), 'to_status' );
		$good = array() === $consistency( $w ) && ( ( 'accepted' === $st && 1 === $occ && array( 'submitted', 'accepted' ) === $hist ) || ( 'cancelled' === $st && 0 === $occ && array( 'submitted', 'cancelled' ) === $hist ) );
		$ok   = $ok && $good;
		$out[] = array( 'status' => $st, 'occupied' => $occ, 'history' => $hist, 'ok' => ( $t['ok:accepted'] ?? 0 ) . ' accepted/' . ( $t['ok:transitioned'] ?? 0 ) . ' cancelled' );
	}
	$report( 's14_plain_cancel_vs_decide', $ok, $out );
};

// S15: bucket commands (accept + offer_next) racing against event cancellation.
$scenarios['s15_event_cancel_vs_offer_accept'] = function () use ( $world, $reg, $run, $tally, $report, $q, $prefix, $occupied, $consistency, $s, $actor, $scope, $NOW, $corr ): void {
	$out = array();
	for ( $round = 0; $round < 4; ++$round ) {
		$w    = $world( 2 );
		$regs = array();
		for ( $i = 0; $i < 8; ++$i ) {
			$regs[] = $reg( $w );
			$s['capacity']->decide( $actor, $scope, $regs[ $i ], $w['bucket'], PublicId::generate(), $NOW, $corr() );
		}
		$o1   = $s['lifecycle']->cancel_and_offer_next( $actor, $scope, $regs[0], PublicId::generate(), $NOW, $corr() );
		$s['lifecycle']->cancel( $actor, $scope, $regs[1], PublicId::generate(), $NOW, $corr() );
		$jobs = array( array( 'op' => 'event_cancel', 'event' => $w['event']->to_string() ) );
		for ( $i = 0; $i < 6; ++$i ) {
			$jobs[] = array( 'op' => 'accept', 'offer' => $o1['public_id'], 'token' => $o1['token'] );
			$jobs[] = array( 'op' => 'offer_next', 'bucket' => $w['bucket']->to_string() );
		}
		$res   = $run( $jobs );
		$event = $q( 'SELECT status FROM %i WHERE event_post_id = %d', array( $prefix . 'event_settings', $w['post'] ) )[0]['status'];
		$out[] = array( 'event' => $event, 'event_cancel' => $res[0]['ok'] ? $res[0]['out'] : $res[0]['class'] . ':' . $res[0]['code'], 'others' => $tally( array_slice( $res, 1 ) ), 'occupied' => $occupied( $w['bucket'] ), 'inconsistent' => count( $consistency( $w ) ) );
	}
	$report( 's15_event_cancel_vs_offer_accept', true, $out );
};

$wanted = array_slice( $argv, 1 ) ?: array_keys( $scenarios );
foreach ( $wanted as $name ) {
	$t0 = microtime( true );
	try {
		$scenarios[ $name ]();
	} catch ( Throwable $e ) {
		echo 'ERROR ' . $name . ' ' . get_class( $e ) . ': ' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . PHP_EOL;
	}
	echo '  (' . $name . ' took ' . round( microtime( true ) - $t0, 1 ) . "s)\n";
}
