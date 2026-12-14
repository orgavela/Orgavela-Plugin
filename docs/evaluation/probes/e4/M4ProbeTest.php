<?php
/**
 * E4/M4 evaluation probes. Synthetic data only. Not part of the product; never commit.
 */
namespace UOP\Tests\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UOP\Application\Policy\Actor;
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Registrations\RegistrationStateMachine;
use UOP\Infrastructure\Database\{DatabaseException, Installer, SchemaManifest, WpdbConnection, CapacityRepository};

require_once dirname( __DIR__ ) . '/Fixtures/e4m4-common.php';

final class E4M4ProbeTest extends TestCase {
	private WpdbConnection $db;
	private OrgScope $scope;
	private string $prefix;

	protected function setUp(): void {
		global $wpdb;
		$this->db     = new WpdbConnection( $wpdb );
		$this->prefix = $wpdb->prefix . 'uop_';
		$manifest     = new SchemaManifest( dirname( __DIR__, 2 ) . '/schema/manifest.json' );
		foreach ( array_keys( $manifest->tables() ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . $table ) );
		}
		$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . 'domain_events_e4hidden' ) );
		foreach ( array( 'uop_db_version', 'uop_data_version', 'uop_migration_progress_1', 'uop_migration_status', 'uop_default_organization_id' ) as $key ) {
			delete_option( $key );
		}
		Installer::runner()->run();
		$this->scope = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
	}

	private static function note( string $line ): void {
		fwrite( STDERR, "\n[E4M4-OBS] " . $line );
	}

	/** @return array<string,mixed> */
	private function world( array $draft = null, int $capacity = 0 ): array {
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		$user_id = wp_create_user( 'e4m4_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4m4_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $user_id );
		( new \WP_User( $user_id ) )->set_role( 'administrator' );
		wp_set_current_user( $user_id );
		$s          = e4m4_services( $this->db, $this->prefix, static fn ( int $id, string $cap ): bool => $id === $user_id );
		$s['actor'] = new Actor( $user_id );
		$now        = '2030-01-02 10:00:00';
		$draft    ??= array( 'schema_version' => 1, 'fields' => array( array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ) ) );
		$post_id    = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'E4 Event', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post_id );
		$event = $s['event']->configure( $s['actor'], $this->scope, $post_id, 'Europe/Berlin', $now, CorrelationId::generate() );
		$form  = $s['form']->create( $s['actor'], $this->scope, 'entry_' . bin2hex( random_bytes( 3 ) ), 'Entry', 'event', $draft, $now, CorrelationId::generate() );
		$s['form']->publish( $s['actor'], $this->scope, $form, 1, $now, CorrelationId::generate() );
		$s['config']->bind( $s['actor'], $this->scope, $event, $form, $now, CorrelationId::generate() );
		$s['post_id'] = $post_id;
		$s['event_id'] = $event;
		$s['form_id']  = $form;
		$s['now']      = $now;
		$s['bucket']   = $capacity > 0 ? $s['capacity']->create_general_bucket( $s['actor'], $this->scope, $event, $capacity, $now, CorrelationId::generate() ) : null;
		return $s;
	}

	private function person( array $s, string $name = 'P' ): PublicId {
		$p = PublicId::generate();
		$s['people']->create( $this->scope, $p, $name, null, $s['now'] );
		return $p;
	}

	private function reg( array $s, array $fields = array( 'name' => 'X' ), ?string $at = null ): PublicId {
		return $s['submit']->submit( $s['actor'], $this->scope, $this->person( $s ), $s['event_id'], null, PublicId::generate(), $fields, $at ?? $s['now'], CorrelationId::generate() );
	}

	private function st( PublicId $r ): string {
		return (string) $this->db->rows( 'SELECT status FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $r->to_binary() ) )[0]['status'];
	}

	private function rid( PublicId $r ): int {
		return (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $r->to_binary() ) )[0]['id'];
	}

	private function n( string $table, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->prefix . $table . ' WHERE ' . $where ); // phpcs:ignore
	}

	private function thrown( callable $fn ): ?\Throwable {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			return $e;
		}
		return null;
	}

	// ---------------------------------------------------------------- 1
	public function test_p01_state_machine_matrix_vs_frozen_spec(): void {
		$m      = new RegistrationStateMachine();
		$states = $m->states();
		self::assertSame( array( 'submitted', 'review', 'accepted', 'waitlisted', 'offered', 'rejected', 'cancelled' ), $states );
		$spec = array(
			'submitted>review', 'submitted>accepted', 'submitted>waitlisted', 'submitted>cancelled',
			'review>accepted', 'review>waitlisted', 'review>rejected', 'review>cancelled',
			'waitlisted>offered', 'waitlisted>cancelled',
			'offered>accepted', 'offered>waitlisted', 'offered>cancelled',
			'accepted>cancelled',
		);
		$impl = array();
		foreach ( $states as $from ) {
			foreach ( array_merge( $states, array( 'draft', 'completed', 'archived', '' ) ) as $to ) {
				if ( null === $this->thrown( static fn () => $m->assert_transition( $from, $to ) ) ) {
					$impl[] = $from . '>' . $to;
				}
			}
		}
		$extra   = array_values( array_diff( $impl, $spec ) );
		$missing = array_values( array_diff( $spec, $impl ) );
		self::note( 'state machine: implemented=' . count( $impl ) . ' spec=' . count( $spec ) . ' extra=' . wp_json_encode( $extra ) . ' missing=' . wp_json_encode( $missing ) );
		self::assertSame( array(), $missing );
		self::assertSame( array( 'submitted>rejected', 'waitlisted>rejected' ), $extra, 'Observed deviation from the frozen transition matrix' );
		self::assertNotNull( $this->thrown( static fn () => $m->assert_transition( 'unknown', 'accepted' ) ) );
	}

	// ---------------------------------------------------------------- 2
	public function test_p02_forbidden_transitions_and_command_idempotency(): void {
		$s  = $this->world( null, 1 );
		$r1 = $this->reg( $s );
		$r2 = $this->reg( $s );
		$c  = static fn () => CorrelationId::generate();
		$a  = PublicId::generate();
		$s['transition']->transition( $s['actor'], $this->scope, $r1, 'review', $a, $s['now'], $c() );
		$s['transition']->transition( $s['actor'], $this->scope, $r1, 'review', $a, $s['now'], $c() );
		self::assertSame( 2, $this->n( 'registration_history', 'registration_id = ' . $this->rid( $r1 ) ) );
		self::assertSame( 1, $this->n( 'domain_events', "event_name = 'registration.transitioned'" ) );
		// same command, other target / other registration.
		$e = $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, 'rejected', $a, $s['now'], $c() ) );
		self::assertInstanceOf( RuntimeException::class, $e );
		$e = $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r2, 'review', $a, $s['now'], $c() ) );
		self::assertInstanceOf( RuntimeException::class, $e );
		self::assertSame( 'submitted', $this->st( $r2 ) );
		// unknown / capacity targets through the generic command.
		foreach ( array( 'accepted', 'waitlisted', 'offered', 'submitted', 'archived', 'completed' ) as $target ) {
			self::assertInstanceOf( InvalidArgumentException::class, $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, $target, PublicId::generate(), $s['now'], $c() ) ), $target );
		}
		// review -> review again with new command (self-loop) must be refused.
		self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, 'review', PublicId::generate(), $s['now'], $c() ) ) );
		// decide: idempotent replay and foreign command reuse.
		$d = PublicId::generate();
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $r1, $s['bucket'], $d, $s['now'], $c() ) );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $r1, $s['bucket'], $d, $s['now'], $c() ) );
		self::assertSame( 1, $this->n( 'capacity_claims' ) );
		self::assertSame( 1, $this->n( 'domain_events', "event_name = 'registration.capacity_decided'" ) );
		self::assertSame( 1, $this->n( 'audit_log', "action = 'registration.capacity_decided'" ) );
		self::assertNotNull( $this->thrown( fn () => $s['capacity']->decide( $s['actor'], $this->scope, $r2, $s['bucket'], $d, $s['now'], $c() ) ) );
		self::assertSame( 'submitted', $this->st( $r2 ) );
		// accepted -> second decide with a new command.
		self::assertNotNull( $this->thrown( fn () => $s['capacity']->decide( $s['actor'], $this->scope, $r1, $s['bucket'], PublicId::generate(), $s['now'], $c() ) ) );
		// accepted cannot be cancelled / rejected through the non-capacity command.
		self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, 'cancelled', PublicId::generate(), $s['now'], $c() ) ) );
		self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, 'rejected', PublicId::generate(), $s['now'], $c() ) ) );
		self::assertSame( 'accepted', $this->st( $r1 ) );
		self::assertSame( 1, $this->n( 'capacity_claims', "status = 'confirmed'" ) );
		// lifecycle cancel on a registration without allocation.
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->cancel( $s['actor'], $this->scope, $r2, PublicId::generate(), $s['now'], $c() ) ) );
		// lifecycle cancel re-using the decide command id: what happens?
		$e = $this->thrown( fn () => $s['lifecycle']->cancel( $s['actor'], $this->scope, $r1, $d, $s['now'], $c() ) );
		self::note( 'cancel with a command id already used by decide => ' . ( $e ? get_class( $e ) . ' code=' . $e->getCode() . ' msg=' . $e->getMessage() : 'NO ERROR' ) . '; status=' . $this->st( $r1 ) . '; confirmed claims=' . $this->n( 'capacity_claims', "status = 'confirmed'" ) );
		self::assertNotNull( $e );
		self::assertSame( 'accepted', $this->st( $r1 ) );
		// proper cancel, then replay with same and with a different command id.
		$x = PublicId::generate();
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $r1, $x, $s['now'], $c() );
		$h = $this->n( 'registration_history' );
		$o = $this->n( 'domain_events' );
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $r1, $x, $s['now'], $c() );
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $r1, PublicId::generate(), $s['now'], $c() );
		self::assertSame( $h, $this->n( 'registration_history' ) );
		self::assertSame( $o, $this->n( 'domain_events' ) );
		self::assertSame( 0, $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
		// terminal states.
		foreach ( array( 'review', 'rejected', 'cancelled' ) as $target ) {
			self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $s['actor'], $this->scope, $r1, $target, PublicId::generate(), $s['now'], $c() ) ), 'cancelled>' . $target );
		}
		self::assertNotNull( $this->thrown( fn () => $s['capacity']->decide( $s['actor'], $this->scope, $r1, $s['bucket'], PublicId::generate(), $s['now'], $c() ) ) );
		self::assertSame( 'cancelled', $this->st( $r1 ) );
		// every history row has exactly one matching outbox event except the initial one sharing the submit.
		$hist = $this->db->rows( 'SELECT from_status, to_status FROM %i WHERE registration_id = %d ORDER BY id', array( $this->prefix . 'registration_history', $this->rid( $r1 ) ) );
		self::assertSame( array( 'submitted', 'review', 'accepted', 'cancelled' ), array_column( $hist, 'to_status' ) );
		$events = $this->db->rows( "SELECT event_name FROM %i WHERE aggregate_type = 'registration' AND aggregate_id = %d ORDER BY id", array( $this->prefix . 'domain_events', $this->rid( $r1 ) ) );
		self::assertSame( array( 'registration.submitted', 'registration.transitioned', 'registration.capacity_decided', 'registration.cancelled' ), array_column( $events, 'event_name' ) );
		$audits = $this->db->rows( "SELECT action FROM %i WHERE object_type = 'registration' AND object_id = %d ORDER BY id", array( $this->prefix . 'audit_log', $this->rid( $r1 ) ) );
		self::assertSame( array( 'registration.submitted', 'registration.transitioned', 'registration.capacity_decided', 'registration.cancelled' ), array_column( $audits, 'action' ) );
	}

	// ---------------------------------------------------------------- 3
	public function test_p03_verification_token_hash_only_expiry_single_use(): void {
		$draft = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Mail', 'required' => true ),
		) );
		$s = $this->world( $draft, 1 );
		$this->db->execute( "UPDATE %i SET visibility = 'public', require_email_verification = 1 WHERE public_id = %s", array( $this->prefix . 'event_settings', $s['event_id']->to_binary() ) );
		$c  = static fn () => CorrelationId::generate();
		$g1 = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'G1', 'contact' => 'g1@example.invalid' ), $s['now'], $c() );
		$g2 = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'G2', 'contact' => 'g2@example.invalid' ), $s['now'], $c() );
		$g3 = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'G3', 'contact' => 'g3@example.invalid' ), $s['now'], $c() );
		$t1 = $s['verification']->issue( $s['actor'], $this->scope, $g1, $s['now'], $c() );
		$t2 = $s['verification']->issue( $s['actor'], $this->scope, $g2, $s['now'], $c() );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $t1['token'] );
		self::assertNotSame( $t1['token'], $t2['token'] );
		$row = $this->db->rows( 'SELECT * FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $g1->to_binary() ) )[0];
		self::assertSame( hash( 'sha256', $t1['token'], true ), $row['email_verification_token_hash'] );
		self::assertSame( '2030-01-03 10:00:00', $row['verification_expires_at'] );
		foreach ( $row as $col => $val ) {
			self::assertStringNotContainsString( $t1['token'], (string) $val, 'plaintext token in registrations.' . $col );
		}
		foreach ( array( 'domain_events' => 'payload_json', 'audit_log' => 'data_json' ) as $table => $col ) {
			foreach ( $this->db->rows( 'SELECT %i AS v FROM %i', array( $col, $this->prefix . $table ) ) as $r ) {
				self::assertStringNotContainsString( $t1['token'], (string) $r['v'] );
			}
		}
		// malformed tokens.
		foreach ( array( '', 'abc', strtoupper( $t1['token'] ), $t1['token'] . "\n", $t1['token'] . 'a' ) as $bad ) {
			self::assertInstanceOf( InvalidArgumentException::class, $this->thrown( fn () => $s['verification']->verify( $this->scope, $g1, $bad, $s['now'], $c() ) ) );
		}
		// wrong registration / unknown registration / foreign org: uniform false.
		self::assertFalse( $s['verification']->verify( $this->scope, $g2, $t1['token'], $s['now'], $c() ) );
		self::assertFalse( $s['verification']->verify( $this->scope, PublicId::generate(), $t1['token'], $s['now'], $c() ) );
		self::assertFalse( $s['verification']->verify( new OrgScope( $this->scope->id + 1 ), $g1, $t1['token'], $s['now'], $c() ) );
		// g3 has never been issued a challenge.
		self::assertFalse( $s['verification']->verify( $this->scope, $g3, $t1['token'], $s['now'], $c() ) );
		// expiry boundary.
		self::assertFalse( $s['verification']->verify( $this->scope, $g1, $t1['token'], '2030-01-03 10:00:00', $c() ), 'exactly at expiry must fail' );
		self::assertFalse( $s['verification']->verify( $this->scope, $g1, $t1['token'], '2030-02-01 00:00:00', $c() ) );
		self::assertTrue( $s['verification']->verify( $this->scope, $g1, $t1['token'], '2030-01-03 09:59:59', $c() ) );
		self::assertFalse( $s['verification']->verify( $this->scope, $g1, $t1['token'], '2030-01-03 09:59:59', $c() ), 'single use' );
		self::assertSame( 1, $this->n( 'domain_events', "event_name = 'registration.email_verified'" ) );
		$row = $this->db->rows( 'SELECT email_verification_token_hash, verification_expires_at, email_verified_at, status FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $g1->to_binary() ) )[0];
		self::assertNull( $row['email_verification_token_hash'] );
		self::assertSame( 'submitted', $row['status'], 'verification is orthogonal' );
		// re-issue for an already verified registration is refused; unrelated user cannot issue.
		self::assertNotNull( $this->thrown( fn () => $s['verification']->issue( $s['actor'], $this->scope, $g1, $s['now'], $c() ) ) );
		$stranger = wp_create_user( 'e4str_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4str_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertNotNull( $this->thrown( fn () => $s['verification']->issue( new Actor( (int) $stranger ), $this->scope, $g2, $s['now'], $c() ) ) );
		self::assertNotNull( $this->thrown( fn () => $s['verification']->issue( new Actor( 0 ), $this->scope, $g2, $s['now'], $c() ) ) );
		// a newer challenge invalidates the older one.
		$t2b = $s['verification']->issue( $s['actor'], $this->scope, $g2, $s['now'], $c() );
		self::assertFalse( $s['verification']->verify( $this->scope, $g2, $t2['token'], $s['now'], $c() ) );
		self::assertTrue( $s['verification']->verify( $this->scope, $g2, $t2b['token'], $s['now'], $c() ) );
	}

	// ---------------------------------------------------------------- 4
	public function test_p04_unverified_guest_cannot_hold_seat_or_queue_position(): void {
		$draft = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Mail', 'required' => true ),
		) );
		$s = $this->world( $draft, 1 );
		$this->db->execute( "UPDATE %i SET visibility = 'public', require_email_verification = 1 WHERE public_id = %s", array( $this->prefix . 'event_settings', $s['event_id']->to_binary() ) );
		$c     = static fn () => CorrelationId::generate();
		$guest = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'G', 'contact' => 'g@example.invalid' ), $s['now'], $c() );
		self::assertSame( 0, $this->n( 'capacity_claims' ) );
		self::assertSame( 0, $this->n( 'waitlist_entries' ) );
		// reviewer may move it to review, but that still allocates nothing.
		$s['transition']->transition( $s['actor'], $this->scope, $guest, 'review', PublicId::generate(), $s['now'], $c() );
		for ( $i = 0; $i < 3; ++$i ) {
			self::assertNotNull( $this->thrown( fn () => $s['capacity']->decide( $s['actor'], $this->scope, $guest, $s['bucket'], PublicId::generate(), $s['now'], $c() ) ) );
		}
		self::assertSame( 0, $this->n( 'capacity_claims' ) );
		self::assertSame( 0, $this->n( 'waitlist_entries' ) );
		// a verified member takes the only seat in the meantime.
		$member = $this->reg( $s, array( 'name' => 'M', 'contact' => 'm@example.invalid' ) );
		$t      = $s['verification']->issue( $s['actor'], $this->scope, $member, $s['now'], $c() );
		self::assertTrue( $s['verification']->verify( $this->scope, $member, $t['token'], $s['now'], $c() ) );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $member, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		$t = $s['verification']->issue( $s['actor'], $this->scope, $guest, $s['now'], $c() );
		self::assertTrue( $s['verification']->verify( $this->scope, $guest, $t['token'], $s['now'], $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $guest, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		self::assertSame( 1, $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
		// guest idempotency: same key + changed payload is refused, same payload returns same id, only one person per guest.
		$key = PublicId::generate();
		$p0  = $this->n( 'persons' );
		$a   = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, $key, array( 'name' => 'H', 'contact' => 'h@example.invalid' ), $s['now'], $c() );
		$b   = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, $key, array( 'contact' => 'h@example.invalid', 'name' => 'H' ), $s['now'], $c() );
		self::assertSame( $a->to_string(), $b->to_string() );
		self::assertSame( $p0 + 1, $this->n( 'persons' ) );
		self::assertNotNull( $this->thrown( fn () => $s['submit']->submit_guest( $this->scope, $s['event_id'], null, $key, array( 'name' => 'H2', 'contact' => 'h@example.invalid' ), $s['now'], $c() ) ) );
		// the same guest mail may register again with a new key: duplicates are not detected for guests.
		$dup = $this->thrown( fn () => $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'H', 'contact' => 'h@example.invalid' ), $s['now'], $c() ) );
		self::note( 'second guest registration with identical mail and new command => ' . ( $dup ? 'rejected: ' . $dup->getMessage() : 'ACCEPTED (new person + new registration, no duplicate rule for guests)' ) );
	}

	// ---------------------------------------------------------------- 5
	public function test_p05_waitlist_order_priority_fifo_and_expiry(): void {
		$s = $this->world( null, 1 );
		$c = static fn () => CorrelationId::generate();
		$a = $this->reg( $s );
		$b = $this->reg( $s );
		$d = $this->reg( $s );
		$e = $this->reg( $s );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $a, $s['bucket'], PublicId::generate(), '2030-01-02 10:00:00', $c() ) );
		// e joins first in time, then b and d with identical timestamps (id tie-break).
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $e, $s['bucket'], PublicId::generate(), '2030-01-02 10:00:01', $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $d, $s['bucket'], PublicId::generate(), '2030-01-02 10:00:05', $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $b, $s['bucket'], PublicId::generate(), '2030-01-02 10:00:05', $c() ) );
		$prio = $this->db->rows( 'SELECT DISTINCT priority FROM %i', array( $this->prefix . 'waitlist_entries' ) );
		self::note( 'waitlist priorities written by the service: ' . wp_json_encode( array_column( $prio, 'priority' ) ) );
		// with a full bucket no offer is possible.
		self::assertNull( $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), '2030-01-02 11:00:00', $c() ) );
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $a, PublicId::generate(), '2030-01-02 11:00:00', $c() );
		// a direct decision may not bypass the queue while a seat is free.
		$late = $this->reg( $s );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $late, $s['bucket'], PublicId::generate(), '2030-01-02 11:00:01', $c() ) );
		$o1 = $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), '2030-01-02 11:00:02', $c() );
		self::assertSame( 'offered', $this->st( $e ), 'earliest joined_at first' );
		// only one offer per free seat.
		self::assertNull( $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), '2030-01-02 11:00:03', $c() ) );
		$exp = $this->db->rows( 'SELECT expires_at FROM %i WHERE public_id = %s', array( $this->prefix . 'waitlist_offers', PublicId::from_string( $o1['public_id'] )->to_binary() ) )[0]['expires_at'];
		self::assertSame( '2030-01-04 11:00:02', $exp );
		// boundary: not expirable one second early; not acceptable exactly at expiry.
		self::assertFalse( $s['lifecycle']->expire_offer( $s['actor'], $this->scope, PublicId::from_string( $o1['public_id'] ), PublicId::generate(), '2030-01-04 11:00:01', $c() ) );
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->accept_offer( $s['actor'], $this->scope, PublicId::from_string( $o1['public_id'] ), $o1['token'], PublicId::generate(), '2030-01-04 11:00:02', $c() ) ) );
		self::assertTrue( $s['lifecycle']->expire_offer( $s['actor'], $this->scope, PublicId::from_string( $o1['public_id'] ), PublicId::generate(), '2030-01-04 11:00:02', $c() ) );
		self::assertSame( 'waitlisted', $this->st( $e ) );
		$claim = $this->db->rows( 'SELECT status FROM %i WHERE registration_id = %d', array( $this->prefix . 'capacity_claims', $this->rid( $e ) ) )[0]['status'];
		self::note( 'claim status after offer expiry = ' . $claim . ' (spec text: held -> expired)' );
		// late click with the expired token.
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->accept_offer( $s['actor'], $this->scope, PublicId::from_string( $o1['public_id'] ), $o1['token'], PublicId::generate(), '2030-01-04 11:00:03', $c() ) ) );
		self::assertSame( 0, $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
		// next: d (lower id than b at the same joined_at), then b, then late, then e (moved to tail).
		$order = array();
		$t     = strtotime( '2030-01-04 12:00:00 UTC' );
		for ( $i = 0; $i < 4; ++$i ) {
			$now = gmdate( 'Y-m-d H:i:s', $t + $i * 10 );
			$o   = $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), $now, $c() );
			self::assertNotNull( $o );
			$rid     = (int) $this->db->rows( 'SELECT registration_id FROM %i WHERE public_id = %s', array( $this->prefix . 'waitlist_offers', PublicId::from_string( $o['public_id'] )->to_binary() ) )[0]['registration_id'];
			$order[] = $rid;
			// each recipient cancels so the seat moves on.
			$pub = PublicId::from_binary( $this->db->rows( 'SELECT public_id FROM %i WHERE id = %d', array( $this->prefix . 'registrations', $rid ) )[0]['public_id'] );
			$s['lifecycle']->cancel( $s['actor'], $this->scope, $pub, PublicId::generate(), $now, $c() );
		}
		self::assertSame( array( $this->rid( $d ), $this->rid( $b ), $this->rid( $late ), $this->rid( $e ) ), $order );
		self::assertSame( 0, $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
		self::assertSame( 0, $this->n( 'waitlist_offers', "status = 'offered'" ) );
		// priority DESC is honoured by the query when a priority is present.
		$x = $this->reg( $s );
		$y = $this->reg( $s );
		$z = $this->reg( $s );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $x, $s['bucket'], PublicId::generate(), '2030-01-05 10:00:00', $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $y, $s['bucket'], PublicId::generate(), '2030-01-05 10:00:01', $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $z, $s['bucket'], PublicId::generate(), '2030-01-05 10:00:02', $c() ) );
		$this->db->execute( 'UPDATE %i SET priority = 5 WHERE registration_id = %d', array( $this->prefix . 'waitlist_entries', $this->rid( $z ) ) );
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $x, PublicId::generate(), '2030-01-05 11:00:00', $c() );
		$s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), '2030-01-05 11:00:01', $c() );
		self::assertSame( 'offered', $this->st( $z ) );
		self::assertSame( 'waitlisted', $this->st( $y ) );
	}

	// ---------------------------------------------------------------- 6
	public function test_p06_expired_offer_keeps_seat_blocked_until_explicit_expiry_command(): void {
		$s = $this->world( null, 1 );
		$c = static fn () => CorrelationId::generate();
		$a = $this->reg( $s );
		$b = $this->reg( $s );
		$d = $this->reg( $s );
		$s['capacity']->decide( $s['actor'], $this->scope, $a, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		$s['capacity']->decide( $s['actor'], $this->scope, $b, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		$s['capacity']->decide( $s['actor'], $this->scope, $d, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		$offer = $s['lifecycle']->cancel_and_offer_next( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() );
		self::assertNotNull( $offer );
		$much_later = '2030-03-01 00:00:00'; // far beyond the 48h hold.
		$bucket_pk  = (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id = %s', array( $this->prefix . 'capacity_buckets', $s['bucket']->to_binary() ) )[0]['id'];
		$occupied   = ( new CapacityRepository( $this->db, $this->prefix ) )->occupied( $this->scope, $bucket_pk );
		$next       = $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), $much_later, $c() );
		$fresh      = $this->reg( $s );
		$decision   = $s['capacity']->decide( $s['actor'], $this->scope, $fresh, $s['bucket'], PublicId::generate(), $much_later, $c() );
		self::note( 'two months after an unanswered offer, without expire_offer(): occupied=' . $occupied . ', offer_next=' . wp_json_encode( $next ) . ', new decide=' . $decision . ', status(b)=' . $this->st( $b ) . ', status(d)=' . $this->st( $d ) );
		self::assertSame( 1, $occupied, 'expired held claim still counts as occupied' );
		self::assertNull( $next, 'queue cannot advance' );
		self::assertSame( 'waitlisted', $decision );
		self::assertSame( 'offered', $this->st( $b ) );
		self::assertSame( 'waitlisted', $this->st( $d ) );
		// no overbooking in this situation, and the explicit command repairs it.
		self::assertTrue( $s['lifecycle']->expire_offer( $s['actor'], $this->scope, PublicId::from_string( $offer['public_id'] ), PublicId::generate(), $much_later, $c() ) );
		self::assertSame( 1, $this->n( 'domain_events', "event_name = 'capacity.promotion_requested'" ) );
		$o2 = $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), $much_later, $c() );
		self::assertNotNull( $o2 );
		self::assertSame( 'offered', $this->st( $d ) );
		self::assertSame( 1, $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
	}

	// ---------------------------------------------------------------- 7
	public function test_p07_snapshot_bound_to_form_version_and_tamper_detection(): void {
		$s   = $this->world();
		$c   = static fn () => CorrelationId::generate();
		$key = PublicId::generate();
		$p   = $this->person( $s );
		$r   = $s['submit']->submit( $s['actor'], $this->scope, $p, $s['event_id'], null, $key, array( 'name' => 'Original' ), $s['now'], $c() );
		$rid = $this->rid( $r );
		$one = $this->db->rows( 'SELECT r.form_version_id, s.form_version_id AS snap_version, s.revision, s.payload_json, s.payload_hash, v.public_id AS vpub FROM %i r INNER JOIN %i s ON s.id = r.current_snapshot_id INNER JOIN %i v ON v.id = r.form_version_id WHERE r.id = %d', array( $this->prefix . 'registrations', $this->prefix . 'registration_snapshots', $this->prefix . 'form_versions', $rid ) )[0];
		self::assertSame( $one['form_version_id'], $one['snap_version'] );
		self::assertSame( 1, (int) $one['revision'] );
		$payload = json_decode( $one['payload_json'], true );
		self::assertSame( PublicId::from_binary( $one['vpub'] )->to_string(), $payload['form_version_public_id'] );
		// publish version 2 with a new required field.
		$v2 = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'club', 'type' => 'text', 'label' => 'Club', 'required' => true ),
		) );
		$form_row = $this->db->rows( 'SELECT * FROM %i WHERE public_id = %s', array( $this->prefix . 'forms', $s['form_id']->to_binary() ) )[0];
		$s['form']->save_draft( $s['actor'], $this->scope, $s['form_id'], (int) $form_row['draft_revision'], $v2, '2030-01-03 10:00:00', $c() );
		$form_row = $this->db->rows( 'SELECT * FROM %i WHERE public_id = %s', array( $this->prefix . 'forms', $s['form_id']->to_binary() ) )[0];
		$s['form']->publish( $s['actor'], $this->scope, $s['form_id'], (int) $form_row['draft_revision'], '2030-01-03 10:00:00', $c() );
		// rename the person afterwards (profile change).
		$this->db->execute( "UPDATE %i SET display_name = 'Renamed' WHERE public_id = %s", array( $this->prefix . 'persons', $p->to_binary() ) );
		$two = $this->db->rows( 'SELECT r.form_version_id, s.payload_json, s.payload_hash FROM %i r INNER JOIN %i s ON s.id = r.current_snapshot_id WHERE r.id = %d', array( $this->prefix . 'registrations', $this->prefix . 'registration_snapshots', $rid ) )[0];
		self::assertSame( $one['form_version_id'], $two['form_version_id'] );
		self::assertSame( $one['payload_json'], $two['payload_json'] );
		self::assertSame( $one['payload_hash'], $two['payload_hash'] );
		self::assertSame( 1, $this->n( 'registration_snapshots', 'registration_id = ' . $rid ) );
		// replay of the old submission key after the form moved on.
		$replay = $this->thrown( fn () => $s['submit']->submit( $s['actor'], $this->scope, $p, $s['event_id'], null, $key, array( 'name' => 'Original' ), '2030-01-03 11:00:00', $c() ) );
		self::note( 'replay of an already stored submission key after a new form version was published => ' . ( $replay ? get_class( $replay ) . ': ' . $replay->getMessage() : 'same id returned' ) );
		// new submissions bind to version 2 and need the new field.
		self::assertNotNull( $this->thrown( fn () => $this->reg( $s, array( 'name' => 'New' ), '2030-01-03 11:00:00' ) ) );
		$n   = $this->reg( $s, array( 'name' => 'New', 'club' => 'C' ), '2030-01-03 11:00:00' );
		$new = $this->db->rows( 'SELECT form_version_id FROM %i WHERE id = %d', array( $this->prefix . 'registrations', $this->rid( $n ) ) )[0];
		self::assertNotSame( $one['form_version_id'], $new['form_version_id'] );
		// typed rows reproduce the snapshot.
		$vals = $this->db->rows( 'SELECT field_key, value_string, snapshot_id FROM %i WHERE registration_id = %d', array( $this->prefix . 'registration_values', $rid ) );
		self::assertSame( array( 'name' ), array_column( $vals, 'field_key' ) );
		self::assertSame( 'Original', $vals[0]['value_string'] );
		// immutability is enforced by the application only: a direct UPDATE succeeds but is detected by the hash.
		$bucket = $s['capacity']->create_general_bucket( $s['actor'], $this->scope, $s['event_id'], 1, $s['now'], $c() );
		$this->db->execute( 'UPDATE %i SET eligibility_json = %s WHERE public_id = %s', array( $this->prefix . 'capacity_buckets', wp_json_encode( array( 'schema_version' => 1, 'all' => array( array( 'source' => 'registration', 'field' => 'name', 'operator' => 'eq', 'value' => 'Original' ) ) ) ), $bucket->to_binary() ) );
		$changed = $this->db->execute( 'UPDATE %i SET payload_json = REPLACE(payload_json, %s, %s) WHERE registration_id = %d', array( $this->prefix . 'registration_snapshots', 'Original', 'Tampered', $rid ) );
		self::assertSame( 1, $changed, 'no database-level write protection on snapshots' );
		$e = $this->thrown( fn () => $s['capacity']->decide( $s['actor'], $this->scope, $r, $bucket, PublicId::generate(), $s['now'], $c() ) );
		self::assertInstanceOf( RuntimeException::class, $e );
		self::note( 'decide on a tampered snapshot => ' . $e->getMessage() );
		self::assertSame( 'submitted', $this->st( $r ) );
		self::assertSame( 0, $this->n( 'capacity_claims' ) );
		$this->db->execute( 'UPDATE %i SET payload_json = REPLACE(payload_json, %s, %s) WHERE registration_id = %d', array( $this->prefix . 'registration_snapshots', 'Tampered', 'Original', $rid ) );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $r, $bucket, PublicId::generate(), $s['now'], $c() ) );
	}

	// ---------------------------------------------------------------- 8
	public function test_p08_outbox_failure_rolls_back_every_m4_command(): void {
		$draft = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Mail', 'required' => false ),
		) );
		$s = $this->world( $draft, 1 );
		$this->db->execute( "UPDATE %i SET visibility = 'public', require_email_verification = 1 WHERE public_id = %s", array( $this->prefix . 'event_settings', $s['event_id']->to_binary() ) );
		$c       = static fn () => CorrelationId::generate();
		$mail    = array( 'name' => 'A', 'contact' => 'a@example.invalid' );
		$a       = $this->reg( $s, $mail );
		$b       = $this->reg( $s, $mail );
		$w       = $this->reg( $s, $mail );
		$tokens  = array();
		foreach ( array( $a, $b ) as $r ) {
			$t = $s['verification']->issue( $s['actor'], $this->scope, $r, $s['now'], $c() );
			self::assertTrue( $s['verification']->verify( $this->scope, $r, $t['token'], $s['now'], $c() ) );
		}
		$wt = $s['verification']->issue( $s['actor'], $this->scope, $w, $s['now'], $c() );
		$hide = fn () => $this->db->execute( 'RENAME TABLE %i TO %i', array( $this->prefix . 'domain_events', $this->prefix . 'domain_events_e4hidden' ) );
		$show = fn () => $this->db->execute( 'RENAME TABLE %i TO %i', array( $this->prefix . 'domain_events_e4hidden', $this->prefix . 'domain_events' ) );
		$snap = fn () => array(
			'reg'    => $this->db->rows( 'SELECT id, status, version, email_verified_at, email_verification_token_hash FROM %i ORDER BY id', array( $this->prefix . 'registrations' ) ),
			'claims' => $this->db->rows( 'SELECT id, status FROM %i ORDER BY id', array( $this->prefix . 'capacity_claims' ) ),
			'queue'  => $this->db->rows( 'SELECT id, status FROM %i ORDER BY id', array( $this->prefix . 'waitlist_entries' ) ),
			'offers' => $this->db->rows( 'SELECT id, status FROM %i ORDER BY id', array( $this->prefix . 'waitlist_offers' ) ),
			'hist'   => $this->n( 'registration_history' ),
			'audit'  => $this->n( 'audit_log' ),
			'snaps'  => $this->n( 'registration_snapshots' ),
			'values' => $this->n( 'registration_values' ),
			'people' => $this->n( 'persons' ),
			'events' => $this->db->rows( 'SELECT status FROM %i', array( $this->prefix . 'event_settings' ) ),
		);
		$probe = function ( string $label, callable $fn ) use ( $hide, $show, $snap ): void {
			$before = $snap();
			$hide();
			try {
				$e = $this->thrown( $fn );
			} finally {
				$show();
			}
			self::assertNotNull( $e, $label . ' must fail without an outbox' );
			self::assertSame( $before, $snap(), $label . ' left partial state behind' );
		};
		$person = $this->person( $s );
		$probe( 'submit', fn () => $s['submit']->submit( $s['actor'], $this->scope, $person, $s['event_id'], null, PublicId::generate(), $mail, $s['now'], $c() ) );
		$probe( 'submit_guest', fn () => $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), $mail, $s['now'], $c() ) );
		$probe( 'transition', fn () => $s['transition']->transition( $s['actor'], $this->scope, $a, 'review', PublicId::generate(), $s['now'], $c() ) );
		$probe( 'issue', fn () => $s['verification']->issue( $s['actor'], $this->scope, $w, $s['now'], $c() ) );
		$probe( 'verify', fn () => $s['verification']->verify( $this->scope, $w, $wt['token'], $s['now'], $c() ) );
		$probe( 'decide', fn () => $s['capacity']->decide( $s['actor'], $this->scope, $a, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $a, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $b, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		$probe( 'cancel', fn () => $s['lifecycle']->cancel( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() ) );
		$probe( 'cancel_and_offer_next', fn () => $s['lifecycle']->cancel_and_offer_next( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() ) );
		$offer = $s['lifecycle']->cancel_and_offer_next( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() );
		self::assertNotNull( $offer );
		$oid = PublicId::from_string( $offer['public_id'] );
		$probe( 'accept_offer', fn () => $s['lifecycle']->accept_offer( $s['actor'], $this->scope, $oid, $offer['token'], PublicId::generate(), $s['now'], $c() ) );
		$probe( 'expire_offer', fn () => $s['lifecycle']->expire_offer( $s['actor'], $this->scope, $oid, PublicId::generate(), '2030-02-01 00:00:00', $c() ) );
		$probe( 'event cancel', fn () => $s['cancel_event']->cancel( $s['actor'], $this->scope, $s['event_id'], PublicId::generate(), $s['now'], $c() ) );
		// and the commands still work afterwards (no stuck transaction flag).
		$s['lifecycle']->accept_offer( $s['actor'], $this->scope, $oid, $offer['token'], PublicId::generate(), $s['now'], $c() );
		self::assertSame( 'accepted', $this->st( $b ) );
		// event uuid of audit row equals event uuid of the outbox row for the same transition.
		$pairs = $this->db->rows( 'SELECT a.action, d.event_name FROM %i a INNER JOIN %i d ON d.event_uuid = a.event_uuid', array( $this->prefix . 'audit_log', $this->prefix . 'domain_events' ) );
		foreach ( $pairs as $pair ) {
			self::assertSame( $pair['action'], $pair['event_name'] );
		}
		self::assertGreaterThan( 5, count( $pairs ) );
	}

	// ---------------------------------------------------------------- 9
	public function test_p09_cross_org_isolation_with_second_real_organization(): void {
		$s = $this->world( null, 1 );
		$c = static fn () => CorrelationId::generate();
		$this->db->execute( "INSERT INTO %i (public_id, name, slug, status, created_at, updated_at) VALUES (%s, 'Org B', 'org-b', 'active', %s, %s)", array( $this->prefix . 'organizations', PublicId::generate()->to_binary(), $s['now'], $s['now'] ) );
		$org_b = new OrgScope( (int) $this->db->rows( "SELECT id FROM %i WHERE slug = 'org-b'", array( $this->prefix . 'organizations' ) )[0]['id'] );
		self::assertNotSame( $this->scope->id, $org_b->id );
		// org B world created through the same services (the stub admin holds caps in both orgs).
		$post_b  = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'B Event', 'post_status' => 'publish' ), true );
		$event_b = $s['event']->configure( $s['actor'], $org_b, $post_b, 'Europe/Berlin', $s['now'], $c() );
		$form_b  = $s['form']->create( $s['actor'], $org_b, 'entry_b', 'Entry B', 'event', array( 'schema_version' => 1, 'fields' => array( array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ) ) ), $s['now'], $c() );
		$s['form']->publish( $s['actor'], $org_b, $form_b, 1, $s['now'], $c() );
		$s['config']->bind( $s['actor'], $org_b, $event_b, $form_b, $s['now'], $c() );
		$bucket_b = $s['capacity']->create_general_bucket( $s['actor'], $org_b, $event_b, 1, $s['now'], $c() );
		$person_b = PublicId::generate();
		$s['people']->create( $org_b, $person_b, 'B person', null, $s['now'] );
		$reg_b = $s['submit']->submit( $s['actor'], $org_b, $person_b, $event_b, null, PublicId::generate(), array( 'name' => 'B' ), $s['now'], $c() );
		// org A objects.
		$person_a = $this->person( $s );
		$reg_a    = $s['submit']->submit( $s['actor'], $this->scope, $person_a, $s['event_id'], null, PublicId::generate(), array( 'name' => 'A' ), $s['now'], $c() );
		$reg_a2   = $this->reg( $s );
		$before   = fn () => array( $this->db->rows( 'SELECT id, status, organization_id FROM %i ORDER BY id', array( $this->prefix . 'registrations' ) ), $this->n( 'capacity_claims' ), $this->n( 'waitlist_entries' ), $this->n( 'registration_history' ), $this->n( 'domain_events' ) );
		$state    = $before();
		$deny     = function ( string $label, callable $fn ) use ( &$state, $before ): void {
			$e = $this->thrown( $fn );
			self::assertNotNull( $e, $label . ' crossed the organization boundary' );
			self::assertSame( $state, $before(), $label . ' mutated state' );
		};
		// mixing identifiers of both organizations in every direction.
		$deny( 'bind form B to event A', fn () => $s['config']->bind( $s['actor'], $this->scope, $s['event_id'], $form_b, $s['now'], $c() ) );
		$deny( 'bind form A to event B', fn () => $s['config']->bind( $s['actor'], $org_b, $event_b, $s['form_id'], $s['now'], $c() ) );
		$deny( 'submit person B to event A in scope A', fn () => $s['submit']->submit( $s['actor'], $this->scope, $person_b, $s['event_id'], null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) );
		$deny( 'submit person A to event B in scope B', fn () => $s['submit']->submit( $s['actor'], $org_b, $person_a, $event_b, null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) );
		$deny( 'submit person A to event B in scope A', fn () => $s['submit']->submit( $s['actor'], $this->scope, $person_a, $event_b, null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) );
		$deny( 'guest to event A in scope B', fn () => $s['submit']->submit_guest( $org_b, $s['event_id'], null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) );
		$deny( 'bucket for event A in scope B', fn () => $s['capacity']->create_general_bucket( $s['actor'], $org_b, $s['event_id'], 5, $s['now'], $c() ) );
		$deny( 'decide reg A with bucket B (scope A)', fn () => $s['capacity']->decide( $s['actor'], $this->scope, $reg_a, $bucket_b, PublicId::generate(), $s['now'], $c() ) );
		$deny( 'decide reg A with bucket B (scope B)', fn () => $s['capacity']->decide( $s['actor'], $org_b, $reg_a, $bucket_b, PublicId::generate(), $s['now'], $c() ) );
		$deny( 'decide reg B with bucket A (scope A)', fn () => $s['capacity']->decide( $s['actor'], $this->scope, $reg_b, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		$deny( 'decide reg A with bucket A (scope B)', fn () => $s['capacity']->decide( $s['actor'], $org_b, $reg_a, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		$deny( 'transition reg A in scope B', fn () => $s['transition']->transition( $s['actor'], $org_b, $reg_a, 'review', PublicId::generate(), $s['now'], $c() ) );
		$deny( 'issue reg A in scope B', fn () => $s['verification']->issue( $s['actor'], $org_b, $reg_a, $s['now'], $c() ) );
		$deny( 'event cancel A in scope B', fn () => $s['cancel_event']->cancel( $s['actor'], $org_b, $s['event_id'], PublicId::generate(), $s['now'], $c() ) );
		$deny( 'offer_next bucket A in scope B', fn () => $s['lifecycle']->offer_next( $s['actor'], $org_b, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		// build allocations in A, then attack them from scope B.
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $this->scope, $reg_a, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		self::assertSame( 'waitlisted', $s['capacity']->decide( $s['actor'], $this->scope, $reg_a2, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		$offer = $s['lifecycle']->cancel_and_offer_next( $s['actor'], $this->scope, $reg_a, PublicId::generate(), $s['now'], $c() );
		$oid   = PublicId::from_string( $offer['public_id'] );
		$state = $before();
		$deny( 'cancel reg A2 in scope B', fn () => $s['lifecycle']->cancel( $s['actor'], $org_b, $reg_a2, PublicId::generate(), $s['now'], $c() ) );
		$deny( 'cancel_and_offer_next reg A2 in scope B', fn () => $s['lifecycle']->cancel_and_offer_next( $s['actor'], $org_b, $reg_a2, PublicId::generate(), $s['now'], $c() ) );
		$deny( 'accept offer A in scope B', fn () => $s['lifecycle']->accept_offer( $s['actor'], $org_b, $oid, $offer['token'], PublicId::generate(), $s['now'], $c() ) );
		self::assertFalse( $s['lifecycle']->expire_offer( $s['actor'], $org_b, $oid, PublicId::generate(), '2031-01-01 00:00:00', $c() ) );
		self::assertSame( $state, $before() );
		// org B has not been touched at all and can still allocate its own seat.
		self::assertSame( 'accepted', $s['capacity']->decide( $s['actor'], $org_b, $reg_b, $bucket_b, PublicId::generate(), $s['now'], $c() ) );
		$claims = $this->db->rows( "SELECT organization_id, COUNT(*) AS n FROM %i WHERE status IN ('held','confirmed') GROUP BY organization_id ORDER BY organization_id", array( $this->prefix . 'capacity_claims' ) );
		self::assertSame( array( array( 'organization_id' => (string) $this->scope->id, 'n' => '1' ), array( 'organization_id' => (string) $org_b->id, 'n' => '1' ) ), $claims );
		// a command UUID used in org A and reused in org B.
		$shared = PublicId::generate();
		$s['transition']->transition( $s['actor'], $this->scope, $this->reg( $s ), 'review', $shared, $s['now'], $c() );
		$pb2 = PublicId::generate();
		$s['people']->create( $org_b, $pb2, 'B2', null, $s['now'] );
		$rb2 = $s['submit']->submit( $s['actor'], $org_b, $pb2, $event_b, null, PublicId::generate(), array( 'name' => 'B2' ), $s['now'], $c() );
		$e   = $this->thrown( fn () => $s['transition']->transition( $s['actor'], $org_b, $rb2, 'review', $shared, $s['now'], $c() ) );
		self::note( 'command UUID from org A reused in org B => ' . ( $e ? get_class( $e ) . ' code=' . $e->getCode() : 'accepted' ) . ' (registration_history.uq_command_id is global, not per organization)' );
	}

	// ---------------------------------------------------------------- 10
	public function test_p10_authorization_unprivileged_self_and_other(): void {
		$s = $this->world( null, 1 );
		$c = static fn () => CorrelationId::generate();
		// a linked self user and an unrelated logged-in user, both without any UOP capability.
		$self_user  = (int) wp_create_user( 'e4self_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4self_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		$other_user = (int) wp_create_user( 'e4oth_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4oth_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		$me         = $this->person( $s, 'Me' );
		self::assertTrue( $s['people']->link( $this->scope, $me, $self_user, $s['now'] ) );
		$self  = new Actor( $self_user );
		$other = new Actor( $other_user );
		$anon  = new Actor( 0 );
		$mine  = $s['submit']->submit( $self, $this->scope, $me, $s['event_id'], null, PublicId::generate(), array( 'name' => 'Me' ), $s['now'], $c() );
		$their = $this->reg( $s );
		foreach ( array( 'other' => $other, 'anon' => $anon ) as $label => $actor ) {
			self::assertNotNull( $this->thrown( fn () => $s['submit']->submit( $actor, $this->scope, $this->person( $s ), $s['event_id'], null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) ), $label . ' submit for foreign person' );
		}
		self::assertNotNull( $this->thrown( fn () => $s['submit']->submit( $self, $this->scope, $this->person( $s ), $s['event_id'], null, PublicId::generate(), array( 'name' => 'x' ), $s['now'], $c() ) ), 'self submit for foreign person' );
		foreach ( array( 'self' => $self, 'other' => $other, 'anon' => $anon ) as $label => $actor ) {
			foreach ( array( $mine, $their ) as $target ) {
				self::assertNotNull( $this->thrown( fn () => $s['capacity']->decide( $actor, $this->scope, $target, $s['bucket'], PublicId::generate(), $s['now'], $c() ) ), $label . ' decide' );
				self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $actor, $this->scope, $target, 'review', PublicId::generate(), $s['now'], $c() ) ), $label . ' review' );
				self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $actor, $this->scope, $target, 'rejected', PublicId::generate(), $s['now'], $c() ) ), $label . ' reject' );
			}
			self::assertNotNull( $this->thrown( fn () => $s['capacity']->create_general_bucket( $actor, $this->scope, $s['event_id'], 3, $s['now'], $c() ) ), $label . ' bucket' );
			self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->offer_next( $actor, $this->scope, $s['bucket'], PublicId::generate(), $s['now'], $c() ) ), $label . ' offer_next' );
			self::assertNotNull( $this->thrown( fn () => $s['cancel_event']->cancel( $actor, $this->scope, $s['event_id'], PublicId::generate(), $s['now'], $c() ) ), $label . ' event cancel' );
			self::assertNotNull( $this->thrown( fn () => $s['transition']->transition( $actor, $this->scope, $their, 'cancelled', PublicId::generate(), $s['now'], $c() ) ), $label . ' cancel foreign' );
		}
		self::assertSame( 'submitted', $this->st( $mine ) );
		self::assertSame( 'submitted', $this->st( $their ) );
		self::assertSame( 0, $this->n( 'capacity_claims' ) );
		// manager allocates; self may cancel only the own accepted registration.
		$s['capacity']->decide( $s['actor'], $this->scope, $mine, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		$s['capacity']->decide( $s['actor'], $this->scope, $their, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		foreach ( array( 'self' => $self, 'other' => $other, 'anon' => $anon ) as $label => $actor ) {
			self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->cancel( $actor, $this->scope, $their, PublicId::generate(), $s['now'], $c() ) ), $label . ' lifecycle cancel foreign' );
			self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->cancel_and_offer_next( $actor, $this->scope, $mine, PublicId::generate(), $s['now'], $c() ) ), $label . ' cancel_and_offer_next' );
		}
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->cancel( $other, $this->scope, $mine, PublicId::generate(), $s['now'], $c() ) ) );
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->cancel( $anon, $this->scope, $mine, PublicId::generate(), $s['now'], $c() ) ) );
		$s['lifecycle']->cancel( $self, $this->scope, $mine, PublicId::generate(), $s['now'], $c() );
		self::assertSame( 'cancelled', $this->st( $mine ) );
		self::assertSame( 0, $this->n( 'waitlist_offers' ), 'self cancellation never creates the next offer' );
		self::assertSame( 1, $this->n( 'domain_events', "event_name = 'capacity.promotion_requested'" ) );
		// an offer for someone else cannot be accepted with the right token by a stranger.
		$offer = $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		$oid   = PublicId::from_string( $offer['public_id'] );
		foreach ( array( $self, $other, $anon ) as $actor ) {
			self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->accept_offer( $actor, $this->scope, $oid, $offer['token'], PublicId::generate(), $s['now'], $c() ) ) );
			self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->expire_offer( $actor, $this->scope, $oid, PublicId::generate(), '2031-01-01 00:00:00', $c() ) ) );
		}
		// guest acceptance path is closed unless the delivery switch is on, and never for portal registrations.
		self::assertNotNull( $this->thrown( fn () => $s['lifecycle']->accept_guest_offer( $this->scope, $oid, $offer['token'], PublicId::generate(), $s['now'], $c() ) ) );
		self::assertSame( 'offered', $this->st( $their ) );
		self::assertSame( 1, $this->n( 'capacity_claims', "status = 'held'" ) );
	}

	// ---------------------------------------------------------------- 11
	public function test_p11_head_of_line_blocking_when_queue_head_becomes_ineligible(): void {
		$s = $this->world( null, 1 );
		$c = static fn () => CorrelationId::generate();
		$a = $this->reg( $s, array( 'name' => 'A' ) );
		$b = $this->reg( $s, array( 'name' => 'B' ) );
		$d = $this->reg( $s, array( 'name' => 'D' ) );
		foreach ( array( $a, $b, $d ) as $r ) {
			$s['capacity']->decide( $s['actor'], $this->scope, $r, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		}
		// the organizer now restricts the event so that the queue head (B) no longer qualifies, D still does.
		$rule = array( 'schema_version' => 1, 'all' => array( array( 'source' => 'registration', 'field' => 'name', 'operator' => 'neq', 'value' => 'B' ) ) );
		$this->db->execute( 'UPDATE %i SET eligibility_json = %s WHERE public_id = %s', array( $this->prefix . 'event_settings', wp_json_encode( $rule ), $s['event_id']->to_binary() ) );
		$e1 = $this->thrown( fn () => $s['lifecycle']->cancel_and_offer_next( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() ) );
		self::note( 'manager cancel_and_offer_next with ineligible queue head => ' . ( $e1 ? $e1->getMessage() : 'ok' ) . '; status(a)=' . $this->st( $a ) );
		$s['lifecycle']->cancel( $s['actor'], $this->scope, $a, PublicId::generate(), $s['now'], $c() );
		$e2 = $this->thrown( fn () => $s['lifecycle']->offer_next( $s['actor'], $this->scope, $s['bucket'], PublicId::generate(), $s['now'], $c() ) );
		self::note( 'offer_next with free seat, ineligible head B and eligible D behind => ' . ( $e2 ? 'exception: ' . $e2->getMessage() : 'offer created' ) . '; status(b)=' . $this->st( $b ) . ' status(d)=' . $this->st( $d ) . ' occupied=' . $this->n( 'capacity_claims', "status IN ('held','confirmed')" ) );
		self::assertNotNull( $e1 );
		self::assertNotNull( $e2 );
		self::assertSame( 'waitlisted', $this->st( $d ) );
	}
}
