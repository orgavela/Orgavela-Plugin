<?php
/**
 * E4 evaluation probe (not part of the product, never committed).
 * Exercises the REAL booted plugin wiring (Bootstrap -> M6Module -> rest_api_init)
 * with real WordPress roles/capabilities and records observed behaviour.
 *
 * @package UOP
 */

namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Consent\ConsentDefinitionService;
use UOP\Application\Consent\ConsentRecordService;
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Registration\CapacityAllocationService;
use UOP\Application\Registration\RegistrationConfigurationService;
use UOP\Application\Registration\RegistrationEligibilityService;
use UOP\Application\Registration\RegistrationFactsService;
use UOP\Application\Registration\RegistrationService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Registrations\RegistrationStateMachine;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\CapacityRepository;
use UOP\Infrastructure\Database\ConsentRecordRepository;
use UOP\Infrastructure\Database\ConsentRepository;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OccurrenceRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RegistrationFactsRepository;
use UOP\Infrastructure\Database\RegistrationRepository;
use UOP\Infrastructure\Database\WpdbConnection;

final class E4M6ProbeTest extends TestCase {
	private static array $log = array();
	private WpdbConnection $db;
	private string $prefix;
	private OrgScope $scope;

	protected function setUp(): void {
		global $wpdb;
		$this->db     = new WpdbConnection( $wpdb );
		$this->prefix = $wpdb->prefix . 'uop_';
		$org          = (int) get_option( 'uop_default_organization_id', 0 );
		self::assertGreaterThan( 0, $org, 'Plugin must be activated before the probe.' );
		$this->scope = new OrgScope( $org );
		wp_set_current_user( 0 );
	}

	public static function tearDownAfterClass(): void {
		$out = dirname( __DIR__, 2 ) . '/.e4m6-probe.txt';
		file_put_contents( $out, implode( "\n", self::$log ) . "\n" );
		fwrite( STDERR, "\n" . implode( "\n", self::$log ) . "\n" );
	}

	private static function note( string $line ): void {
		self::$log[] = $line;
	}

	private function user( string $role ): int {
		$id = wp_create_user( 'e4m6_' . $role . '_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), $role . '_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $id );
		( new \WP_User( $id ) )->set_role( $role );
		return $id;
	}

	/** @return array{0:int,1:string,2:mixed} */
	private function call( int $user, string $method, string $path, ?array $body = null, array $query = array() ): array {
		wp_set_current_user( $user );
		$request = new \WP_REST_Request( $method, '/uop/v1' . $path );
		if ( $query ) {
			$request->set_query_params( $query );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		$code     = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '-';
		wp_set_current_user( 0 );
		return array( $response->get_status(), $code, $data );
	}

	private function probe( string $group, string $who, int $user, string $method, string $path, ?array $body = null, array $query = array() ): array {
		$r   = $this->call( $user, $method, $path, $body, $query );
		$msg = is_array( $r[2] ) && isset( $r[2]['message'] ) ? (string) $r[2]['message'] : '';
		$q   = $query ? '?' . http_build_query( $query ) : '';
		self::note( sprintf( '[%s] %-10s %-6s %-70s => %d %s %s', $group, $who, $method, preg_replace( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '{id}', $path . $q ), $r[0], $r[1], $msg ) );
		return $r;
	}

	/** Build setup-only services with an all-allowing capability resolver. */
	private function setup_services( int $setup_admin ): array {
		$people      = new PersonRepository( $this->db, $this->prefix );
		$delegations = new DelegationRepository( $this->db, $this->prefix );
		$assign      = new AssignmentRepository( $this->db, $this->prefix );
		$policy      = new PolicyService( $people, $delegations, $assign, static fn ( int $id, string $cap ): bool => $id === $setup_admin );
		$tx          = new TransactionManager( $this->db, static function ( int $d ): void {}, static function ( \Throwable $e ): void {} );
		$audit       = new AuditWriter( $this->db, $this->prefix );
		$outbox      = new OutboxRepository( $this->db, $this->prefix );
		$reg_repo    = new RegistrationRepository( $this->db, $this->prefix );
		$facts       = new RegistrationFactsService( new RegistrationFactsRepository( $this->db, $this->prefix ), $policy );
		$elig        = new RegistrationEligibilityService( $reg_repo, $facts );
		$docs        = new ConsentRepository( $this->db, $this->prefix );
		$records     = new ConsentRecordService( new ConsentRecordRepository( $this->db, $this->prefix ), $docs, $policy, $tx, $audit, $outbox );
		return array(
			'people'      => $people,
			'delegations' => $delegations,
			'assign'      => $assign,
			'docs'        => $docs,
			'definitions' => new ConsentDefinitionService( $docs, $policy, $tx, $audit, $outbox ),
			'submit'      => new RegistrationService( $reg_repo, $policy, $tx, $audit, $outbox, $facts, $people, $records ),
			'seats'       => new CapacityAllocationService( new CapacityRepository( $this->db, $this->prefix ), $reg_repo, new RegistrationStateMachine(), $policy, $tx, $audit, $outbox, $elig ),
			'form'        => new FormService( new FormRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox ),
			'event'       => new EventService( new EventRepository( $this->db, $this->prefix ), new OccurrenceRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox ),
			'config'      => new RegistrationConfigurationService( $this->db, $this->prefix, $policy, $tx, $audit, $outbox ),
		);
	}

	/** Create a public event with a published form (name, contact, optional consent). */
	private function make_event( array $s, int $admin, OrgScope $scope, string $title, bool $verify, bool $consent, string $key ): array {
		wp_set_current_user( $admin );
		$now  = gmdate( 'Y-m-d H:i:s' );
		$post = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => $title, 'post_status' => 'publish' ), true );
		self::assertIsInt( $post );
		$actor  = new Actor( $admin );
		$event  = $s['event']->configure( $actor, $scope, $post, 'Europe/Berlin', $now, CorrelationId::generate() );
		$fields = array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Contact email', 'required' => $verify ),
		);
		if ( $consent ) {
			$doc = $s['definitions']->create( $actor, $scope, 'photo_' . $key, 'Photo permission', $now, CorrelationId::generate() );
			$s['definitions']->publish( $actor, $scope, $doc, 'I allow the documented use of event photographs.', $now, CorrelationId::generate() );
			$fields[] = array( 'key' => 'photo', 'type' => 'consent', 'label' => 'Photos', 'required' => true, 'consent_definition_public_id' => $doc->to_string() );
		}
		$form = $s['form']->create( $actor, $scope, 'e4m6_' . $key, 'Registration', 'event', array( 'schema_version' => 1, 'fields' => $fields ), $now, CorrelationId::generate() );
		$s['form']->publish( $actor, $scope, $form, 1, $now, CorrelationId::generate() );
		$s['config']->bind( $actor, $scope, $event, $form, $now, CorrelationId::generate() );
		$this->db->execute(
			'UPDATE %i SET visibility = %s, require_email_verification = %d WHERE organization_id = %d AND public_id = %s',
			array( $this->prefix . 'event_settings', 'public', $verify ? 1 : 0, $scope->id, $event->to_binary() )
		);
		wp_set_current_user( 0 );
		return array( 'event' => $event, 'post' => $post, 'form' => $form );
	}

	/** Complete inventory of the routes the real plugin registers. */
	public function test_a_route_inventory_from_real_boot(): void {
		$routes = rest_get_server()->get_routes();
		$n      = 0;
		foreach ( $routes as $route => $handlers ) {
			if ( ! str_starts_with( $route, '/uop/' ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				$perm = $handler['permission_callback'] ?? null;
				$cb   = $handler['callback'] ?? null;
				$name = static function ( $c ): string {
					if ( is_string( $c ) ) {
						return $c;
					}
					if ( is_array( $c ) && is_object( $c[0] ) ) {
						return ( new \ReflectionClass( $c[0] ) )->getShortName() . '::' . $c[1];
					}
					return is_callable( $c ) ? 'closure' : 'NONE';
				};
				$args = implode( ',', array_keys( $handler['args'] ?? array() ) );
				self::note( sprintf( '[routes] %-7s %-62s cb=%-45s perm=%-45s args=[%s]', implode( '|', array_keys( $handler['methods'] ) ), $route, $name( $cb ), $name( $perm ), $args ) );
				++$n;
			}
		}
		self::note( '[routes] total handlers: ' . $n );
		self::assertGreaterThan( 30, $n );
		$blocks = array_filter( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ), static fn ( string $b ): bool => str_starts_with( $b, 'uop/' ) );
		self::note( '[blocks] registered: ' . implode( ', ', $blocks ) );
	}

	/** Negative matrix: anonymous, no rights, foreign person, missing right, wrong organization. */
	public function test_b_negative_matrix_on_real_wiring(): void {
		$admin  = $this->user( 'administrator' );
		$s      = $this->setup_services( $admin );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$ua     = $this->user( 'subscriber' );
		$ub     = $this->user( 'subscriber' );
		$nobody = $this->user( 'subscriber' );
		$viewer = $this->user( 'uop_viewer' );
		$staff  = $this->user( 'uop_staff' );
		$evmgr  = $this->user( 'uop_event_manager' );
		$pa     = PublicId::generate();
		$pb     = PublicId::generate();
		$pv     = PublicId::generate();
		$s['people']->create( $this->scope, $pa, 'Probe A', 'probe-a@example.invalid', $now );
		$s['people']->create( $this->scope, $pb, 'Probe B', 'probe-b@example.invalid', $now );
		$s['people']->create( $this->scope, $pv, 'Probe V', 'probe-v@example.invalid', $now );
		self::assertTrue( $s['people']->link( $this->scope, $pa, $ua, $now ) );
		self::assertTrue( $s['people']->link( $this->scope, $pb, $ub, $now ) );
		$e1 = $this->make_event( $s, $admin, $this->scope, 'Probe Event One', false, true, bin2hex( random_bytes( 3 ) ) );
		$s['assign']->grant( $this->scope, $viewer, 'viewer', 'organization', 0, 'internal', $now );
		$s['assign']->grant( $this->scope, $staff, 'staff', 'organization', 0, 'personal', $now );
		$s['assign']->grant( $this->scope, $evmgr, 'event_manager', 'event', (int) $e1['post'], 'personal', $now );
		$ev = $e1['event']->to_string();

		// Second organization with its own person, event and registration.
		$this->db->execute(
			'INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%s,%s,%s,%s,%s,%s)',
			array( $this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Other Org', 'other-' . bin2hex( random_bytes( 3 ) ), 'active', $now, $now )
		);
		$org2 = (int) $this->db->rows( 'SELECT MAX(id) AS id FROM %i', array( $this->prefix . 'organizations' ) )[0]['id'];
		self::assertNotSame( $this->scope->id, $org2 );
		$scope2 = new OrgScope( $org2 );
		$px     = PublicId::generate();
		$s['people']->create( $scope2, $px, 'Foreign Org Person', 'foreign@example.invalid', $now );
		$e2   = $this->make_event( $s, $admin, $scope2, 'Other Org Event', false, false, bin2hex( random_bytes( 3 ) ) );
		$reg2 = $s['submit']->submit( new Actor( $admin ), $scope2, $px, $e2['event'], null, PublicId::generate(), array( 'name' => 'Foreign' ), $now, CorrelationId::generate() );
		$b2   = $s['seats']->create_general_bucket( new Actor( $admin ), $scope2, $e2['event'], 3, $now, CorrelationId::generate() );
		$rnd  = PublicId::generate()->to_string();

		// Positive baseline through real REST as participants.
		$cmd  = static fn (): string => PublicId::generate()->to_string();
		$body = static fn ( string $person ) => array( 'person_id' => $person, 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'name' => 'N', 'photo' => true ) );
		$ra   = $this->probe( 'positive', 'A', $ua, 'POST', '/registrations', $body( $pa->to_string() ) );
		$rb   = $this->probe( 'positive', 'B', $ub, 'POST', '/registrations', $body( $pb->to_string() ) );
		$rv   = $this->probe( 'positive', 'admin', $admin, 'POST', '/registrations', $body( $pv->to_string() ) );
		self::assertSame( 201, $ra[0], wp_json_encode( $ra[2] ) );
		self::assertSame( 201, $rb[0] );
		self::assertSame( 201, $rv[0] );
		$reg_a = $ra[2]['public_id'];
		$reg_b = $rb[2]['public_id'];
		$reg_v = $rv[2]['public_id'];
		$ca    = $this->probe( 'positive', 'A', $ua, 'GET', '/registrations/' . $reg_a . '/consents' );
		$cb    = $this->probe( 'positive', 'B', $ub, 'GET', '/registrations/' . $reg_b . '/consents' );
		$cv    = $this->probe( 'positive', 'admin', $admin, 'GET', '/registrations/' . $reg_v . '/consents' );
		$con_b = $cb[2]['items'][0]['public_id'];
		$con_v = $cv[2]['items'][0]['public_id'];
		$own   = $this->probe( 'positive', 'A', $ua, 'GET', '/people/' . $pa->to_string() );
		self::note( '[fields] A sees own keys: ' . implode( ',', array_keys( (array) $own[2] ) ) );
		$this->probe( 'positive', 'A', $ua, 'GET', '/me/portal' );
		$this->probe( 'positive', 'A', $ua, 'GET', '/me/portal/registrations', null, array( 'person_id' => $pa->to_string() ) );
		$det = $this->probe( 'positive', 'A', $ua, 'GET', '/registrations/' . $reg_a );
		self::note( '[fields] registration detail keys: ' . implode( ',', array_keys( (array) $det[2] ) ) );

		// 1) Anonymous on every protected route.
		$anon = array(
			array( 'GET', '/me/persons', null ), array( 'GET', '/me/portal', null ), array( 'GET', '/registrations', null ),
			array( 'POST', '/registrations', $body( $pa->to_string() ) ), array( 'GET', '/registrations/' . $reg_a, null ),
			array( 'POST', '/registrations/' . $reg_a . '/cancel', array( 'command_id' => $cmd() ) ),
			array( 'POST', '/registrations/' . $reg_a . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) ),
			array( 'GET', '/people/' . $pa->to_string(), null ), array( 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => 'x', 'version' => 1 ) ),
			array( 'GET', '/people/' . $pa->to_string() . '/profile', null ),
			array( 'GET', '/admin/people', null ), array( 'GET', '/admin/registrations', null ), array( 'GET', '/audit', null ),
			array( 'GET', '/forms', null ), array( 'GET', '/events', null ), array( 'GET', '/events/' . $ev, null ), array( 'GET', '/events/' . $ev . '/capacity', null ),
			array( 'POST', '/exports', array( 'command_id' => $cmd(), 'columns' => array( 'display_name' ), 'status' => 'active' ) ),
			array( 'POST', '/consent-definitions', array( 'key' => 'k', 'title' => 't' ) ),
			array( 'POST', '/me/guardian-claims', array( 'subject_id' => $pb->to_string() ) ), array( 'GET', '/admin/guardian-claims', null ),
			array( 'POST', '/consents/' . $con_b . '/withdrawals', array( 'command_id' => $cmd() ) ),
			array( 'POST', '/registrations/guest', array( 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'name' => 'G' ) ) ),
			array( 'POST', '/registration-verifications', array( 'registration_id' => $reg_a, 'token' => str_repeat( 'a', 64 ) ) ),
			array( 'POST', '/waitlist-offers/guest-accept', array( 'offer_id' => $rnd, 'token' => str_repeat( 'a', 64 ), 'command_id' => $cmd() ) ),
		);
		foreach ( $anon as $p ) {
			$this->probe( 'anon', 'anon', 0, $p[0], $p[1], $p[2] );
		}

		// 2) Logged in without any right or linked person.
		foreach ( $anon as $p ) {
			if ( str_contains( $p[1], 'guest' ) || str_contains( $p[1], 'verifications' ) ) {
				continue;
			}
			$this->probe( 'norights', 'nobody', $nobody, $p[0], $p[1], $p[2] );
		}

		// 3) Foreign person (A against B) compared with a non-existent UUID.
		$pbs = $pb->to_string();
		$foreign = array(
			array( 'GET', '/people/%s', null, 'p' ), array( 'PATCH', '/people/%s', array( 'display_name' => 'Hacked', 'version' => 1 ), 'p' ),
			array( 'GET', '/people/%s/profile', null, 'p' ),
			array( 'GET', '/registrations/%s', null, 'r' ), array( 'POST', '/registrations/%s/cancel', array( 'command_id' => $cmd() ), 'r' ),
			array( 'POST', '/registrations/%s/transitions', array( 'command_id' => $cmd(), 'target' => 'rejected' ), 'r' ),
			array( 'GET', '/registrations/%s/consents', null, 'r' ),
			array( 'POST', '/registrations/%s/allocation', array( 'bucket_id' => $rnd, 'command_id' => $cmd() ), 'r' ),
			array( 'GET', '/consents/%s', null, 'c' ), array( 'POST', '/consents/%s/withdrawals', array( 'command_id' => $cmd() ), 'c' ),
		);
		$same = true;
		foreach ( $foreign as $p ) {
			$target = array( 'p' => $pbs, 'r' => $reg_b, 'c' => $con_b )[ $p[3] ];
			$x      = $this->probe( 'foreign', 'A->B', $ua, $p[0], sprintf( $p[1], $target ), $p[2] );
			$y      = $this->probe( 'foreign', 'A->none', $ua, $p[0], sprintf( $p[1], $rnd ), $p[2] );
			$equal  = $x[0] === $y[0] && wp_json_encode( $x[2] ) === wp_json_encode( $y[2] );
			$same   = $same && $equal;
			self::note( '[foreign]   existing-vs-missing identical response: ' . ( $equal ? 'yes' : 'NO' ) );
		}
		$x = $this->probe( 'foreign', 'A->B', $ua, 'GET', '/registrations', null, array( 'person_id' => $pbs ) );
		$y = $this->probe( 'foreign', 'A->none', $ua, 'GET', '/registrations', null, array( 'person_id' => $rnd ) );
		$x = $this->probe( 'foreign', 'A->B', $ua, 'GET', '/me/portal/registrations', null, array( 'person_id' => $pbs ) );
		$y = $this->probe( 'foreign', 'A->none', $ua, 'GET', '/me/portal/registrations', null, array( 'person_id' => $rnd ) );
		$x = $this->probe( 'foreign', 'A->B', $ua, 'POST', '/registrations', $body( $pbs ) );
		$y = $this->probe( 'foreign', 'A->none', $ua, 'POST', '/registrations', $body( $rnd ) );
		self::note( '[foreign] POST /registrations foreign-vs-missing identical: ' . ( $x[0] === $y[0] && wp_json_encode( $x[2] ) === wp_json_encode( $y[2] ) ? 'yes' : 'NO' ) );
		$this->probe( 'foreign', 'A->B', $ua, 'POST', '/me/guardian-claims', array( 'subject_id' => $pbs ) );
		$this->probe( 'foreign', 'A->none', $ua, 'POST', '/me/guardian-claims', array( 'subject_id' => $rnd ) );
		$b_after = $s['people']->find( $this->scope, $pb );
		self::assertSame( 'Probe B', $b_after['display_name'] );
		$st = $this->db->rows( 'SELECT status FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $reg_b )->to_binary() ) );
		self::note( '[foreign] B registration status after A attacks: ' . $st[0]['status'] );
		self::assertSame( 'submitted', $st[0]['status'] );

		// 4) Participant using staff commands on the own record.
		$this->probe( 'selfstaff', 'A', $ua, 'POST', '/registrations/' . $reg_a . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$this->probe( 'selfstaff', 'A', $ua, 'POST', '/registrations/' . $reg_a . '/allocation', array( 'bucket_id' => $rnd, 'command_id' => $cmd() ) );
		$this->probe( 'selfstaff', 'A', $ua, 'GET', '/events/' . $ev . '/capacity' );

		// 5) Missing right: read-only viewer (role uop_viewer + org assignment, ceiling internal).
		$lv = $this->probe( 'viewer', 'viewer', $viewer, 'GET', '/admin/people' );
		$keys = array();
		foreach ( (array) ( $lv[2]['items'] ?? array() ) as $item ) {
			$keys = array_unique( array_merge( $keys, array_keys( $item ) ) );
		}
		self::note( '[fields] viewer(ceiling internal) admin/people item keys: ' . implode( ',', $keys ) );
		$ls = $this->probe( 'staff', 'staff', $staff, 'GET', '/admin/people' );
		$keys = array();
		foreach ( (array) ( $ls[2]['items'] ?? array() ) as $item ) {
			$keys = array_unique( array_merge( $keys, array_keys( $item ) ) );
		}
		self::note( '[fields] staff(ceiling personal) admin/people item keys: ' . implode( ',', $keys ) );
		$this->probe( 'viewer', 'viewer', $viewer, 'GET', '/admin/registrations' );
		$this->probe( 'viewer', 'viewer', $viewer, 'GET', '/audit' );
		$this->probe( 'viewer', 'viewer', $viewer, 'GET', '/forms' );
		$this->probe( 'viewer', 'viewer', $viewer, 'POST', '/exports', array( 'command_id' => $cmd(), 'columns' => array( 'display_name' ), 'status' => 'active' ) );
		$this->probe( 'viewer', 'viewer', $viewer, 'POST', '/consent-definitions', array( 'key' => 'vk', 'title' => 'vt' ) );
		$this->probe( 'viewer', 'viewer', $viewer, 'GET', '/admin/guardian-claims' );
		$this->probe( 'viewer', 'viewer', $viewer, 'GET', '/events/' . $ev . '/capacity' );
		$this->probe( 'viewer', 'viewer', $viewer, 'PATCH', '/people/' . $pv->to_string(), array( 'display_name' => 'Viewer edit', 'version' => 1 ) );
		$this->probe( 'viewer', 'viewer', $viewer, 'POST', '/registrations/' . $reg_v . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$this->probe( 'viewer', 'viewer', $viewer, 'POST', '/registrations/' . $reg_v . '/allocation', array( 'bucket_id' => $rnd, 'command_id' => $cmd() ) );
		$w = $this->probe( 'viewer', 'viewer', $viewer, 'POST', '/consents/' . $con_v . '/withdrawals', array( 'command_id' => $cmd() ) );
		$c = $this->probe( 'viewer', 'viewer', $viewer, 'POST', '/registrations/' . $reg_v . '/cancel', array( 'command_id' => $cmd() ) );
		$st = $this->db->rows( 'SELECT status FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $reg_v )->to_binary() ) );
		self::note( '[viewer] registration V status after viewer cancel: ' . $st[0]['status'] . ' (withdraw=' . $w[0] . ', cancel=' . $c[0] . ')' );
		$pn = PublicId::generate();
		$s['people']->create( $this->scope, $pn, 'Probe N', null, $now );
		$n = $this->probe( 'viewer', 'viewer', $viewer, 'POST', '/registrations', $body( $pn->to_string() ) );
		self::note( '[viewer] viewer created a registration for an arbitrary person: ' . ( 201 === $n[0] ? 'YES' : 'no' ) );

		// 6) Event-scoped manager: admin lists and event-bound commands.
		$this->probe( 'evmgr', 'evmgr', $evmgr, 'GET', '/admin/registrations' );
		$this->probe( 'evmgr', 'evmgr', $evmgr, 'GET', '/admin/people' );
		$this->probe( 'evmgr', 'evmgr', $evmgr, 'GET', '/registrations/' . $reg_b );
		$this->probe( 'evmgr', 'evmgr', $evmgr, 'GET', '/events/' . $ev . '/capacity' );
		$this->probe( 'evmgr', 'evmgr', $evmgr, 'GET', '/events' );

		// 7) Wrong organization: org-1 administrator against org-2 objects.
		$x2 = $px->to_string();
		$r2 = $reg2->to_string();
		$v2 = $e2['event']->to_string();
		$wrong = array(
			array( 'GET', '/people/' . $x2, null ), array( 'PATCH', '/people/' . $x2, array( 'display_name' => 'Cross org', 'version' => 1 ) ),
			array( 'GET', '/people/' . $x2 . '/profile', null ),
			array( 'GET', '/registrations/' . $r2, null ), array( 'POST', '/registrations/' . $r2 . '/cancel', array( 'command_id' => $cmd() ) ),
			array( 'POST', '/registrations/' . $r2 . '/transitions', array( 'command_id' => $cmd(), 'target' => 'rejected' ) ),
			array( 'POST', '/registrations/' . $r2 . '/allocation', array( 'bucket_id' => $b2->to_string(), 'command_id' => $cmd() ) ),
			array( 'GET', '/registrations/' . $r2 . '/consents', null ),
			array( 'GET', '/events/' . $v2, null ), array( 'GET', '/events/' . $v2 . '/capacity', null ),
			array( 'GET', '/forms/' . $e2['form']->to_string(), null ),
			array( 'POST', '/registrations', array( 'person_id' => $x2, 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'name' => 'x', 'photo' => true ) ) ),
			array( 'POST', '/registrations', array( 'person_id' => $pa->to_string(), 'event_id' => $v2, 'command_id' => $cmd(), 'fields' => array( 'name' => 'x' ) ) ),
			array( 'POST', '/me/guardian-claims', array( 'subject_id' => $x2 ) ),
		);
		foreach ( $wrong as $p ) {
			$this->probe( 'wrongorg', 'admin1', $admin, $p[0], $p[1], $p[2] );
		}
		$this->probe( 'wrongorg', 'admin1', $admin, 'GET', '/registrations', null, array( 'person_id' => $x2 ) );
		$all_people = $this->call( $admin, 'GET', '/admin/people' );
		$all_regs   = $this->call( $admin, 'GET', '/admin/registrations' );
		$forms      = $this->call( $admin, 'GET', '/forms' );
		$events     = $this->call( $admin, 'GET', '/events' );
		self::note( '[wrongorg] admin/people contains org2 person: ' . ( in_array( $x2, array_column( $all_people[2]['items'], 'public_id' ), true ) ? 'YES' : 'no' ) . ' (items=' . count( $all_people[2]['items'] ) . ')' );
		self::note( '[wrongorg] admin/registrations contains org2 registration: ' . ( in_array( $r2, array_column( $all_regs[2]['items'], 'public_id' ), true ) ? 'YES' : 'no' ) );
		self::note( '[wrongorg] forms contains org2 form: ' . ( in_array( $e2['form']->to_string(), array_column( $forms[2]['items'], 'public_id' ), true ) ? 'YES' : 'no' ) );
		self::note( '[wrongorg] events contains org2 event: ' . ( in_array( $v2, array_column( $events[2]['items'], 'public_id' ), true ) ? 'YES' : 'no' ) );
		$x_after = $s['people']->find( $scope2, $px );
		self::assertSame( 'Foreign Org Person', $x_after['display_name'] );
		$st2 = $this->db->rows( 'SELECT status FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $org2, $reg2->to_binary() ) );
		self::note( '[wrongorg] org2 registration status after org1 admin commands: ' . $st2[0]['status'] );
		self::assertSame( 'submitted', $st2[0]['status'] );

		// 8) Error contract details.
		$this->probe( 'contract', 'A', $ua, 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => 'Probe A2', 'version' => 99 ) );
		$this->probe( 'contract', 'A', $ua, 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => 'Probe A2', 'version' => 1, 'status' => 'archived' ) );
		$this->probe( 'contract', 'A', $ua, 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => str_repeat( 'x', 192 ), 'version' => 1 ) );
		$this->probe( 'contract', 'A', $ua, 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => 'Probe A2', 'version' => 1 ) );
		$this->probe( 'contract', 'A', $ua, 'GET', '/registrations', null, array( 'person_id' => 'not-a-uuid' ) );
		$this->probe( 'contract', 'admin', $admin, 'GET', '/admin/registrations', null, array( 'status' => 'bogus' ) );
		$this->probe( 'contract', 'admin', $admin, 'GET', '/admin/people', null, array( 'after' => $rnd ) );
		$this->probe( 'contract', 'A', $ua, 'POST', '/registrations', array( 'person_id' => $pa->to_string(), 'event_id' => $rnd, 'command_id' => $cmd(), 'fields' => array( 'name' => 'x' ) ) );
		$this->probe( 'contract', 'A', $ua, 'POST', '/registrations', array( 'person_id' => $pa->to_string(), 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'name' => 'x', 'photo' => true ) ) );
		$this->probe( 'contract', 'A', $ua, 'POST', '/registrations', array( 'person_id' => $pa->to_string(), 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'unknown' => 'x' ) ) );
		$this->probe( 'contract', 'A', $ua, 'GET', '/registrations/AAAAAAAA-0000-0000-0000-000000000000' );
		$this->probe( 'contract', 'A', $ua, 'GET', '/registrations/------------------------------------' );
		$raw = new \WP_REST_Request( 'POST', '/uop/v1/registrations' );
		$raw->set_header( 'Content-Type', 'application/json' );
		$raw->set_body( '{"person_id":' );
		wp_set_current_user( $ua );
		$bad = rest_do_request( $raw );
		wp_set_current_user( 0 );
		self::note( '[contract] malformed JSON => ' . $bad->get_status() . ' ' . ( $bad->get_data()['code'] ?? '-' ) );
		$form = new \WP_REST_Request( 'POST', '/uop/v1/registrations' );
		$form->set_body_params( array( 'person_id' => $pa->to_string() ) );
		wp_set_current_user( $ua );
		$fr = rest_do_request( $form );
		wp_set_current_user( 0 );
		self::note( '[contract] form-encoded body => ' . $fr->get_status() . ' ' . ( $fr->get_data()['code'] ?? '-' ) );
		// A's own cancel + own consent withdrawal (positive participant commands).
		$this->probe( 'positive', 'A', $ua, 'POST', '/consents/' . $ca[2]['items'][0]['public_id'] . '/withdrawals', array( 'command_id' => $cmd() ) );
		$this->probe( 'positive', 'A', $ua, 'POST', '/registrations/' . $reg_a . '/cancel', array( 'command_id' => $cmd() ) );
		$this->probe( 'positive', 'A', $ua, 'POST', '/registrations/' . $reg_a . '/cancel', array( 'command_id' => $cmd() ) );
		self::assertTrue( true );
	}

	/** Public guest flow on the real wiring. */
	public function test_c_guest_flow_on_real_wiring(): void {
		$admin = $this->user( 'administrator' );
		$s     = $this->setup_services( $admin );
		$e     = $this->make_event( $s, $admin, $this->scope, 'Guest Probe Event', true, false, bin2hex( random_bytes( 3 ) ) );
		$priv  = $this->make_event( $s, $admin, $this->scope, 'Private Probe Event', true, false, bin2hex( random_bytes( 3 ) ) );
		$this->db->execute( 'UPDATE %i SET visibility = %s WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'event_settings', 'private', $this->scope->id, $priv['event']->to_binary() ) );
		$ev    = $e['event']->to_string();
		$cmd   = static fn (): string => PublicId::generate()->to_string();
		$g     = static fn ( string $event, string $mail ) => array( 'event_id' => $event, 'command_id' => $cmd(), 'fields' => array( 'name' => 'Guest', 'contact' => $mail ) );
		$enabled = static fn (): bool => true;
		$secure  = static fn ( string $url ): string => str_replace( 'http://', 'https://', $url );
		$https   = $_SERVER['HTTPS'] ?? null;
		$peer    = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$this->probe( 'guest', 'default', 0, 'POST', '/registrations/guest', $g( $ev, 'g1@example.invalid' ) );
			$_SERVER['HTTPS'] = 'on';
			$this->probe( 'guest', 'https-only', 0, 'POST', '/registrations/guest', $g( $ev, 'g1@example.invalid' ) );
			add_filter( 'home_url', $secure );
			add_filter( 'uop_guest_verification_enabled', $enabled );
			add_filter( 'uop_waitlist_offer_enabled', $enabled );
			$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
			$count = fn (): int => (int) $this->db->rows( 'SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND source = %s AND event_post_id = %d', array( $this->prefix . 'registrations', $this->scope->id, 'guest', (int) $e['post'] ) )[0]['n'];
			$persons = fn (): int => (int) $this->db->rows( 'SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND display_name = %s', array( $this->prefix . 'persons', $this->scope->id, 'Guest' ) )[0]['n'];
			$p0 = $persons();
			$this->probe( 'guest', 'enabled', 0, 'POST', '/registrations/guest', $g( $ev, 'same@example.invalid' ) );
			$this->probe( 'guest', 'enabled', 0, 'POST', '/registrations/guest', $g( $ev, 'same@example.invalid' ) );
			self::note( '[guest] guest registrations for identical email+event after 2 posts: ' . $count() . ' ; new Guest persons: ' . ( $persons() - $p0 ) );
			$this->probe( 'guest', 'unknownEv', 0, 'POST', '/registrations/guest', $g( PublicId::generate()->to_string(), 'x@example.invalid' ) );
			$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
			$this->probe( 'guest', 'privateEv', 0, 'POST', '/registrations/guest', $g( $priv['event']->to_string(), 'x@example.invalid' ) );
			$this->probe( 'guest', 'bad-mail', 0, 'POST', '/registrations/guest', $g( $ev, 'not-an-email' ) );
			// Rate limit: fresh peer, valid distinct submissions.
			$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
			$statuses = array();
			for ( $i = 1; $i <= 8; ++$i ) {
				$statuses[] = $this->call( 0, 'POST', '/registrations/guest', $g( $ev, 'burst' . $i . '@example.invalid' ) )[0];
			}
			self::note( '[guest] 8 valid submissions from one peer => ' . implode( ',', $statuses ) );
			$_SERVER['REMOTE_ADDR'] = '203.0.113.21';
			self::note( '[guest] other peer afterwards => ' . $this->call( 0, 'POST', '/registrations/guest', $g( $ev, 'other@example.invalid' ) )[0] );
			unset( $_SERVER['REMOTE_ADDR'] );
			self::note( '[guest] no REMOTE_ADDR (shared "unknown" bucket) => ' . $this->call( 0, 'POST', '/registrations/guest', $g( $ev, 'nopeer@example.invalid' ) )[0] );
			self::note( '[guest] total guest registrations for event now: ' . $count() . ' ; Guest persons created: ' . ( $persons() - $p0 ) );
			$mails = $this->db->rows( 'SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d', array( $this->prefix . 'email_messages', $this->scope->id ) );
			$outbx = $this->db->rows( 'SELECT COUNT(*) AS n FROM %i WHERE organization_id = %d AND event_name = %s AND published_at IS NULL', array( $this->prefix . 'domain_events', $this->scope->id, 'registration.email_verification_required' ) );
			self::note( '[guest] email_messages rows (before queue runs): ' . $mails[0]['n'] . ' ; unpublished verification events: ' . $outbx[0]['n'] );
			// Verification endpoint: unknown registration, wrong token, lockout.
			$reg = $this->db->rows( 'SELECT public_id FROM %i WHERE organization_id = %d AND source = %s ORDER BY id DESC LIMIT 1', array( $this->prefix . 'registrations', $this->scope->id, 'guest' ) );
			$rid = PublicId::from_binary( (string) $reg[0]['public_id'] )->to_string();
			$a   = $this->probe( 'verify', 'unknownReg', 0, 'POST', '/registration-verifications', array( 'registration_id' => PublicId::generate()->to_string(), 'token' => str_repeat( 'a', 64 ) ) );
			$b   = $this->probe( 'verify', 'wrongToken', 0, 'POST', '/registration-verifications', array( 'registration_id' => $rid, 'token' => str_repeat( 'a', 64 ) ) );
			self::note( '[verify] unknown-vs-existing registration identical: ' . ( $a[0] === $b[0] && wp_json_encode( $a[2] ) === wp_json_encode( $b[2] ) ? 'yes' : 'NO' ) );
			$this->probe( 'verify', 'badToken', 0, 'POST', '/registration-verifications', array( 'registration_id' => $rid, 'token' => 'short' ) );
			$statuses = array();
			for ( $i = 1; $i <= 11; ++$i ) {
				$statuses[] = $this->call( 0, 'POST', '/registration-verifications', array( 'registration_id' => $rid, 'token' => str_repeat( 'b', 64 ) ) )[0];
			}
			self::note( '[verify] 11 further wrong tokens for one registration => ' . implode( ',', $statuses ) );
			$a = $this->probe( 'offer', 'unknown', 0, 'POST', '/waitlist-offers/guest-accept', array( 'offer_id' => PublicId::generate()->to_string(), 'token' => str_repeat( 'a', 64 ), 'command_id' => $cmd() ) );
			$_SERVER['HTTPS'] = 'off';
			$this->probe( 'offer', 'http', 0, 'POST', '/waitlist-offers/guest-accept', array( 'offer_id' => PublicId::generate()->to_string(), 'token' => str_repeat( 'a', 64 ), 'command_id' => $cmd() ) );
			$this->probe( 'verify', 'http', 0, 'POST', '/registration-verifications', array( 'registration_id' => $rid, 'token' => str_repeat( 'a', 64 ) ) );
		} finally {
			remove_filter( 'uop_guest_verification_enabled', $enabled );
			remove_filter( 'uop_waitlist_offer_enabled', $enabled );
			remove_filter( 'home_url', $secure );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
			if ( null === $peer ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $peer;
			}
		}
		self::assertTrue( true );
	}

	/** Server-rendered blocks: escaping, anonymous output, private data separation. */
	public function test_d_blocks_render_and_escape(): void {
		$admin = $this->user( 'administrator' );
		$s     = $this->setup_services( $admin );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$xss   = '<script>alert(1)</script><img src=x onerror=alert(2)>';
		$e     = $this->make_event( $s, $admin, $this->scope, 'Block ' . $xss, false, false, bin2hex( random_bytes( 3 ) ) );
		$ua    = $this->user( 'subscriber' );
		$ub    = $this->user( 'subscriber' );
		$pa    = PublicId::generate();
		$pb    = PublicId::generate();
		$s['people']->create( $this->scope, $pa, 'Evil ' . $xss, null, $now );
		$s['people']->create( $this->scope, $pb, 'Other Person Secret', null, $now );
		$s['people']->link( $this->scope, $pa, $ua, $now );
		$s['people']->link( $this->scope, $pb, $ub, $now );
		$s['submit']->submit( new Actor( $admin ), $this->scope, $pa, $e['event'], null, PublicId::generate(), array( 'name' => $xss ), $now, CorrelationId::generate() );
		$s['submit']->submit( new Actor( $admin ), $this->scope, $pb, $e['event'], null, PublicId::generate(), array( 'name' => 'B' ), $now, CorrelationId::generate() );
		$ev = $e['event']->to_string();
		$render = static function ( int $user, string $markup ): string {
			wp_set_current_user( $user );
			$html = do_blocks( $markup );
			wp_set_current_user( 0 );
			return $html;
		};
		$bad = static fn ( string $html ): string => ( str_contains( $html, '<script>alert' ) || str_contains( $html, '<img src=x' ) ) ? 'UNESCAPED' : 'escaped';
		foreach ( array(
			'event-list'        => '<!-- wp:uop/event-list /-->',
			'event-details'     => '<!-- wp:uop/event-details {"eventId":"' . $ev . '"} /-->',
			'registration-form' => '<!-- wp:uop/registration-form {"eventId":"' . $ev . '"} /-->',
			'portal'            => '<!-- wp:uop/portal /-->',
			'my-registrations'  => '<!-- wp:uop/my-registrations /-->',
		) as $name => $markup ) {
			$anon = $render( 0, $markup );
			$mine = $render( $ua, $markup );
			self::note( sprintf( '[blocks] %-18s anon: len=%d %s leaksB=%s form=%s | userA: len=%d %s leaksB=%s', $name, strlen( $anon ), $bad( $anon ), str_contains( $anon, 'Other Person Secret' ) ? 'YES' : 'no', str_contains( $anon, '<form' ) ? 'yes' : 'no', strlen( $mine ), $bad( $mine ), str_contains( $mine, 'Other Person Secret' ) ? 'YES' : 'no' ) );
			if ( 'registration-form' === $name || 'my-registrations' === $name || 'portal' === $name ) {
				self::note( '[blocks]   ' . $name . ' anon excerpt: ' . substr( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $anon ) ), 0, 220 ) );
				self::note( '[blocks]   ' . $name . ' userA excerpt: ' . substr( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $mine ) ), 0, 260 ) );
			}
		}
		$_SERVER['HTTPS'] = 'on';
		$secure = $render( $ua, '<!-- wp:uop/registration-form {"eventId":"' . $ev . '"} /-->' );
		$anon_s = $render( 0, '<!-- wp:uop/registration-form {"eventId":"' . $ev . '"} /-->' );
		unset( $_SERVER['HTTPS'] );
		self::note( '[blocks] registration-form over HTTPS: member has submit form=' . ( str_contains( $secure, 'data-uop-registration-form' ) ? 'yes' : 'no' ) . ' ; guest (filters off) has submit form=' . ( str_contains( $anon_s, 'data-uop-registration-form' ) ? 'yes' : 'no' ) );
		preg_match_all( '/<(input|select|textarea)\b[^>]*>/', $secure, $controls );
		$unlabelled = 0;
		foreach ( $controls[0] as $control ) {
			if ( preg_match( '/id="([^"]+)"/', $control, $m ) ) {
				if ( ! str_contains( $secure, 'for="' . $m[1] . '"' ) ) {
					++$unlabelled;
				}
			} elseif ( ! str_contains( $control, 'aria-label' ) ) {
				++$unlabelled;
			}
		}
		self::note( '[a11y] member form controls=' . count( $controls[0] ) . ' without label[for]/aria-label=' . $unlabelled . ' ; autocomplete attrs=' . substr_count( $secure, 'autocomplete=' ) . ' ; error-summary markup=' . ( str_contains( $secure, 'error-summary' ) || str_contains( $secure, 'aria-invalid' ) ? 'yes' : 'no' ) );
		self::assertTrue( true );
	}

	/** Version-aware edit checks: separates stale-version conflicts from authorization denials. */
	public function test_e_version_aware_edit_and_transition(): void {
		$admin  = $this->user( 'administrator' );
		$s      = $this->setup_services( $admin );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$ua     = $this->user( 'subscriber' );
		$viewer = $this->user( 'uop_viewer' );
		$staff  = $this->user( 'uop_staff' );
		$pa     = PublicId::generate();
		$pv     = PublicId::generate();
		$s['people']->create( $this->scope, $pa, 'Edit A', 'edit-a@example.invalid', $now );
		$s['people']->create( $this->scope, $pv, 'Edit V', 'edit-v@example.invalid', $now );
		self::assertTrue( $s['people']->link( $this->scope, $pa, $ua, $now ) );
		$s['assign']->grant( $this->scope, $viewer, 'viewer', 'organization', 0, 'internal', $now );
		$s['assign']->grant( $this->scope, $staff, 'staff', 'organization', 0, 'personal', $now );

		$own = $this->call( $ua, 'GET', '/people/' . $pa->to_string() );
		self::note( '[edit] A reads own version: ' . ( $own[2]['version'] ?? '?' ) . ' can_edit=' . wp_json_encode( $own[2]['can_edit'] ?? null ) );
		$r = $this->probe( 'edit', 'A', $ua, 'PATCH', '/people/' . $pa->to_string(), array( 'display_name' => 'Edit A2', 'version' => (int) ( $own[2]['version'] ?? 0 ) ) );
		self::note( '[edit] A self-rename with current version => ' . $r[0] . ' name=' . ( $r[2]['display_name'] ?? '-' ) );

		$vv = $this->call( $viewer, 'GET', '/people/' . $pv->to_string() );
		self::note( '[edit] viewer reads V: status ' . $vv[0] . ' version=' . ( $vv[2]['version'] ?? '?' ) . ' can_edit=' . wp_json_encode( $vv[2]['can_edit'] ?? null ) );
		$r = $this->probe( 'edit', 'viewer', $viewer, 'PATCH', '/people/' . $pv->to_string(), array( 'display_name' => 'Viewer edit', 'version' => (int) ( $vv[2]['version'] ?? 0 ) ) );
		$name = $this->db->rows( 'SELECT display_name FROM %i WHERE public_id = %s', array( $this->prefix . 'persons', $pv->to_binary() ) );
		self::note( '[edit] viewer rename with CURRENT version => ' . $r[0] . ' ' . $r[1] . ' ; stored name now: ' . ( $name[0]['display_name'] ?? '?' ) );

		$sv = $this->call( $staff, 'GET', '/people/' . $pv->to_string() );
		$r  = $this->probe( 'edit', 'staff', $staff, 'PATCH', '/people/' . $pv->to_string(), array( 'display_name' => 'Staff edit', 'version' => (int) ( $sv[2]['version'] ?? 0 ) ) );
		self::note( '[edit] staff rename with current version => ' . $r[0] . ' name=' . ( $r[2]['display_name'] ?? '-' ) );

		// Transition: identical command by admin (allowed), viewer and participant (not allowed).
		$e   = $this->make_event( $s, $admin, $this->scope, 'Edit Probe Event', false, false, bin2hex( random_bytes( 3 ) ) );
		$ev  = $e['event']->to_string();
		$cmd = static fn (): string => PublicId::generate()->to_string();
		$mk  = function ( int $user, string $person ) use ( $ev, $cmd ): string {
			$r = $this->call( $user, 'POST', '/registrations', array( 'person_id' => $person, 'event_id' => $ev, 'command_id' => $cmd(), 'fields' => array( 'name' => 'N' ) ) );
			self::assertSame( 201, $r[0], wp_json_encode( $r[2] ) );
			return (string) $r[2]['public_id'];
		};
		$reg_a = $mk( $ua, $pa->to_string() );
		$reg_v = $mk( $admin, $pv->to_string() );
		$this->probe( 'transition', 'A-own', $ua, 'POST', '/registrations/' . $reg_a . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$this->probe( 'transition', 'viewer', $viewer, 'POST', '/registrations/' . $reg_v . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$this->probe( 'transition', 'staff', $staff, 'POST', '/registrations/' . $reg_v . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$st = $this->db->rows( 'SELECT status FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', PublicId::from_string( $reg_v )->to_binary() ) );
		self::note( '[transition] status after viewer/staff attempts: ' . ( $st[0]['status'] ?? '?' ) );
		$this->probe( 'transition', 'admin', $admin, 'POST', '/registrations/' . $reg_v . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$this->probe( 'transition', 'admin', $admin, 'POST', '/registrations/' . $reg_v . '/transitions', array( 'command_id' => $cmd(), 'target' => 'review' ) );
		$st = $this->db->rows( 'SELECT status FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', PublicId::from_string( $reg_v )->to_binary() ) );
		self::note( '[transition] status after admin: ' . ( $st[0]['status'] ?? '?' ) );

		self::assertTrue( true );
	}
}
