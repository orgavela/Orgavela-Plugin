<?php
/**
 * E4 evaluation probes for P4 (not part of the product; never commit).
 *
 * @package UOP
 */

namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Event\EventService;
use UOP\Application\Identity\AgeAttestationService;
use UOP\Application\Identity\GuardianReviewService;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Registration\RegistrationFactsService;
use UOP\Core\Bootstrap;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\SystemClock;
use UOP\Core\TransactionManager;
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Events\OccurrenceWindow;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AgeAttestationMigration;
use UOP\Infrastructure\Database\AgeAttestationRepository;
use UOP\Infrastructure\Database\AgeAttestationSchema;
use UOP\Infrastructure\Database\AssignmentRepository;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\Connection;
use UOP\Infrastructure\Database\DelegationRepository;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\GuardianClaimQuotaRepository;
use UOP\Infrastructure\Database\InitialMigration;
use UOP\Infrastructure\Database\Installer;
use UOP\Infrastructure\Database\MigrationRegistry;
use UOP\Infrastructure\Database\MigrationRunner;
use UOP\Infrastructure\Database\MigrationState;
use UOP\Infrastructure\Database\OccurrenceRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RegistrationFactsRepository;
use UOP\Infrastructure\Database\RelationshipRepository;
use UOP\Infrastructure\Database\SchemaInspector;
use UOP\Infrastructure\Database\SchemaManifest;
use UOP\Infrastructure\Database\WpdbConnection;
use UOP\REST\AgeAttestationController;
use UOP\REST\GuardianReviewController;

final class E4P4ProbeTest extends TestCase {
	private WpdbConnection $db;
	private OrgScope $scope;
	private string $prefix;
	private SchemaManifest $manifest;

	protected function setUp(): void {
		global $wpdb;
		$this->db       = new WpdbConnection( $wpdb );
		$this->prefix   = $wpdb->prefix . 'uop_';
		$this->manifest = new SchemaManifest( dirname( __DIR__, 2 ) . '/schema/manifest.json' );
		$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . 'age_attestations' ) );
		foreach ( array_keys( $this->manifest->tables() ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . $table ) );
		}
		foreach ( array( 'uop_db_version', 'uop_data_version', 'uop_migration_progress_1', 'uop_migration_progress_2', 'uop_migration_status', 'uop_default_organization_id' ) as $key ) {
			delete_option( $key );
		}
		$this->db->execute( "DELETE FROM %i WHERE option_name LIKE 'uop_gclaim_q2_%'", array( $wpdb->options ) );
		Installer::runner()->run();
		$this->scope = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
	}

	protected function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_set_current_user( 0 );
	}

	private function note( string $message ): void {
		fwrite( STDERR, 'PROBE ' . $this->name() . ': ' . $message . "\n" );
	}

	/** @return string 'ok' or the exception class and message. */
	private function attempt( callable $work ): string {
		try {
			$result = $work();
			return 'ok' . ( is_scalar( $result ) ? '(' . var_export( $result, true ) . ')' : '' );
		} catch ( \Throwable $error ) {
			return get_class( $error ) . ': ' . $error->getMessage();
		}
	}

	private function state(): MigrationState {
		global $wpdb;
		return new MigrationState( $this->db, $wpdb->options );
	}

	private function runner_with( Connection $db ): MigrationRunner {
		global $wpdb;
		$state     = new MigrationState( $db, $wpdb->options );
		$tx        = new TransactionManager( $db, static function ( $delay ) {}, static function () {} );
		$inspector = new SchemaInspector( $db, $this->manifest, $this->prefix, $wpdb->collate );
		$one       = new InitialMigration( $db, $state, $this->manifest, $inspector, new SystemClock(), $this->prefix, $wpdb->get_charset_collate() );
		$two       = new AgeAttestationMigration( $db, $this->prefix, $wpdb->get_charset_collate(), $wpdb->collate );
		return new MigrationRunner( $db, $state, new MigrationRegistry( array( $one, $two ) ), $tx, Bootstrap::errors( ... ), Installer::lock_name() );
	}

	/** Put the database into a V1-like state (28 tables, versions 1/1, no V2 checkpoint). */
	private function simulate_v1(): void {
		$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . 'age_attestations' ) );
		$this->state()->write( 'uop_db_version', 1 );
		$this->state()->write( 'uop_data_version', 1 );
		delete_option( 'uop_migration_progress_2' );
	}

	/** @return array<string,string> */
	private function checksums(): array {
		$out = array();
		foreach ( array_keys( $this->manifest->tables() ) as $table ) {
			$row           = $this->db->rows( 'CHECKSUM TABLE %i', array( $this->prefix . $table ) );
			$out[ $table ] = (string) ( $row[0]['Checksum'] ?? 'n/a' );
			$out[ $table ] .= '/' . (string) $this->db->rows( 'SELECT COUNT(*) AS n FROM %i', array( $this->prefix . $table ) )[0]['n'];
		}
		return $out;
	}

	/** @return array<string,mixed> */
	private function age_fixture(): array {
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		$admin = wp_create_user( 'uop_e4_admin_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4-admin-' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $admin );
		( new \WP_User( $admin ) )->set_role( 'administrator' );
		$role = get_role( 'administrator' );
		$role->add_cap( 'uop_manage_organization' );
		wp_set_current_user( $admin );
		$actor       = new Actor( $admin );
		$now         = gmdate( 'Y-m-d H:i:s' );
		$people      = new PersonRepository( $this->db, $this->prefix );
		$delegations = new DelegationRepository( $this->db, $this->prefix );
		$policy      = new PolicyService( $people, $delegations, new AssignmentRepository( $this->db, $this->prefix ), static fn ( int $id, string $cap ): bool => $id === $admin );
		$tx          = new TransactionManager( $this->db, static function ( int $n ): void {}, static function ( \Throwable $e ): void {} );
		$audit       = new AuditWriter( $this->db, $this->prefix );
		$outbox      = new OutboxRepository( $this->db, $this->prefix );
		$repo        = new AgeAttestationRepository( $this->db, $this->prefix );
		$review      = new AgeAttestationService( $repo, $people, $this->db, $this->prefix, $policy, $tx, $audit, $outbox );
		$person      = PublicId::generate();
		$people->create( $this->scope, $person, 'Synthetic attendee', null, $now );
		$person_id = (int) $people->find( $this->scope, $person )['id'];
		$post      = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'E4 age event', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post );
		$events = new EventService( new EventRepository( $this->db, $this->prefix ), new OccurrenceRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox );
		$events->configure( $actor, $this->scope, $post, 'UTC', $now, CorrelationId::generate() );
		$start  = gmdate( 'Y-m-d\TH:i:s+00:00', time() + 30 * DAY_IN_SECONDS );
		$finish = gmdate( 'Y-m-d\TH:i:s+00:00', time() + 30 * DAY_IN_SECONDS + 3600 );
		$events->add_occurrence( $actor, $this->scope, $post, new OccurrenceWindow( $start, $finish, 'UTC' ), $now, CorrelationId::generate() );
		$facts       = new RegistrationFactsService( new RegistrationFactsRepository( $this->db, $this->prefix ), $policy, $repo );
		$event_start = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
		return compact( 'admin', 'actor', 'now', 'people', 'delegations', 'policy', 'tx', 'audit', 'outbox', 'repo', 'review', 'person', 'person_id', 'post', 'events', 'facts', 'event_start' );
	}

	private function decide( array $s, PublicId $subject, int $threshold, string $outcome, int $valid_days, bool $revoke = false, ?Actor $reviewer = null ): string {
		$now = gmdate( 'Y-m-d H:i:s' );
		return $this->attempt(
			fn () => $s['review']->decide( $reviewer ?? $s['actor'], $this->scope, $subject, $s['post'], $threshold, $outcome, $revoke ? 'revoked' : 'in_person_review', $revoke ? $now : gmdate( 'Y-m-d H:i:s', time() + $valid_days * DAY_IN_SECONDS ), ! $revoke, $revoke, $now, CorrelationId::generate() )->to_string()
		);
	}

	// ---------------------------------------------------------------- Migration

	public function test_m1_v1_to_v2_keeps_all_v1_rows_and_is_repeatable(): void {
		$s = $this->age_fixture();
		$this->simulate_v1();
		$before  = $this->checksums();
		$options = $this->db->rows( "SELECT option_name, option_value FROM %i WHERE option_name IN ('uop_default_organization_id') ORDER BY option_name", array( $GLOBALS['wpdb']->options ) );
		$this->note( 'health before upgrade (V1 data, V2 code): ' . Installer::health()['status'] );
		$this->note( 'run#1: ' . $this->attempt( static fn () => Installer::runner()->run() ) );
		$after = $this->checksums();
		$this->note( 'V1 tables changed by upgrade: ' . wp_json_encode( array_keys( array_diff_assoc( $before, $after ) ) ) );
		$this->note( 'db/data version: ' . get_option( 'uop_db_version' ) . '/' . get_option( 'uop_data_version' ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) . ' progress2=' . wp_json_encode( get_option( 'uop_migration_progress_2' ) ) );
		$this->note( 'age rows after upgrade: ' . $this->db->rows( 'SELECT COUNT(*) AS n FROM %i', array( $this->prefix . 'age_attestations' ) )[0]['n'] );
		$create = $this->db->rows( 'SHOW CREATE TABLE %i', array( $this->prefix . 'age_attestations' ) );
		$this->note( 'run#2: ' . $this->attempt( static fn () => Installer::runner()->run() ) );
		$this->note( 'run#3 via ensure_current: ' . $this->attempt( static fn () => Installer::ensure_current() ) );
		$this->note( 'DDL identical after reruns: ' . var_export( $create === $this->db->rows( 'SHOW CREATE TABLE %i', array( $this->prefix . 'age_attestations' ) ), true ) );
		$this->note( 'V1 tables changed by reruns: ' . wp_json_encode( array_keys( array_diff_assoc( $after, $this->checksums() ) ) ) );
		$this->note( 'default org option unchanged: ' . var_export( $options === $this->db->rows( "SELECT option_name, option_value FROM %i WHERE option_name IN ('uop_default_organization_id') ORDER BY option_name", array( $GLOBALS['wpdb']->options ) ), true ) );
		$this->note( 'health after: ' . Installer::health()['status'] );
		$this->note( 'SHOW CREATE: ' . preg_replace( '/\s+/', ' ', (string) ( array_values( $create[0] )[1] ?? '' ) ) );
		self::assertTrue( true );
	}

	public function test_m2_drifted_preexisting_v2_table_blocks_upgrade(): void {
		$this->simulate_v1();
		// A leftover table of the same name with a missing scope index.
		$this->db->execute( 'CREATE TABLE %i (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, public_id BINARY(16) NOT NULL, PRIMARY KEY (id)) ENGINE=InnoDB', array( $this->prefix . 'age_attestations' ) );
		$this->note( 'run with drifted leftover: ' . $this->attempt( static fn () => Installer::runner()->run() ) );
		$this->note( 'versions: ' . get_option( 'uop_db_version' ) . '/' . get_option( 'uop_data_version' ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) );
		$this->note( 'ensure_current (as on every request): ' . $this->attempt( static fn () => Installer::ensure_current() ) );
		$this->note( 'leftover still present/unchanged columns: ' . wp_json_encode( array_column( $this->db->rows( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', array( $this->prefix . 'age_attestations' ) ), 'COLUMN_NAME' ) ) );
		$this->db->execute( 'DROP TABLE %i', array( $this->prefix . 'age_attestations' ) );
		$this->note( 'after manual DROP: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' -> ' . get_option( 'uop_db_version' ) . ' health=' . Installer::health()['status'] );
		self::assertTrue( true );
	}

	public function test_m3_table_created_but_checkpoint_missing_resumes(): void {
		global $wpdb;
		$this->simulate_v1();
		$this->db->execute( AgeAttestationSchema::ddl( $this->prefix, $wpdb->get_charset_collate() ) );
		$this->note( 'resume with existing valid table: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' -> ' . get_option( 'uop_db_version' ) . '/' . get_option( 'uop_data_version' ) . ' health=' . Installer::health()['status'] );
		self::assertTrue( true );
	}

	public function test_m4_fault_injection_in_v2_steps(): void {
		foreach ( array( 'before_ddl', 'after_ddl_before_checkpoint', 'during_version_promotion' ) as $mode ) {
			$this->simulate_v1();
			$people = new PersonRepository( $this->db, $this->prefix );
			$id     = PublicId::generate();
			$people->create( $this->scope, $id, 'Fault row ' . $mode, null, gmdate( 'Y-m-d H:i:s' ) );
			$before = $this->checksums();
			$fault  = new class( $this->db, $mode ) implements Connection {
				public bool $fired = false;
				public function __construct( private Connection $db, private string $mode ) {}
				public function identity(): object {
					return $this->db->identity();
				}
				public function apply_schema( string $ddl, string $lock_name ): void {
					if ( 'before_ddl' === $this->mode && ! $this->fired && str_contains( $ddl, 'age_attestations' ) ) {
						$this->fired = true;
						throw new \RuntimeException( 'Simulated DDL failure' );
					}
					$this->db->apply_schema( $ddl, $lock_name );
				}
				public function execute( string $sql, array $args = array() ): int {
					if ( ! $this->fired && 'after_ddl_before_checkpoint' === $this->mode && in_array( 'uop_migration_progress_2', $args, true ) && str_starts_with( $sql, 'INSERT' ) && str_contains( (string) ( $args[2] ?? '' ), 'age_attestation_table' ) ) {
						$this->fired = true;
						throw new \RuntimeException( 'Simulated crash before checkpoint' );
					}
					if ( ! $this->fired && 'during_version_promotion' === $this->mode && in_array( 'uop_data_version', $args, true ) && str_starts_with( $sql, 'INSERT' ) ) {
						$this->fired = true;
						throw new \RuntimeException( 'Simulated crash during promotion' );
					}
					return $this->db->execute( $sql, $args );
				}
				public function rows( string $sql, array $args = array() ): array {
					return $this->db->rows( $sql, $args );
				}
			};
			$result = $this->attempt( fn () => $this->runner_with( $fault )->run() );
			$exists = (int) $this->db->rows( 'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $this->prefix . 'age_attestations' ) )[0]['n'];
			$this->note( $mode . ': fired=' . var_export( $fault->fired, true ) . ' result=' . $result . ' | versions=' . get_option( 'uop_db_version' ) . '/' . get_option( 'uop_data_version' ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) . ' progress2=' . wp_json_encode( get_option( 'uop_migration_progress_2' ) ) . ' table_exists=' . $exists . ' v1_changed=' . wp_json_encode( array_keys( array_diff_assoc( $before, $this->checksums() ) ) ) . ' health=' . Installer::health()['status'] );
			$this->note( $mode . ': retry=' . $this->attempt( static fn () => Installer::runner()->run() ) . ' | versions=' . get_option( 'uop_db_version' ) . '/' . get_option( 'uop_data_version' ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) . ' v1_changed=' . wp_json_encode( array_keys( array_diff_assoc( $before, $this->checksums() ) ) ) . ' health=' . Installer::health()['status'] );
		}
		self::assertTrue( true );
	}

	public function test_m5_downgrade_inconsistent_and_lost_table(): void {
		$this->state()->write( 'uop_db_version', 3 );
		$this->state()->write( 'uop_data_version', 3 );
		$this->note( 'installed 3 > latest 2: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) . ' health=' . Installer::health()['status'] );
		$this->state()->write( 'uop_db_version', 2 );
		$this->state()->write( 'uop_data_version', 1 );
		$this->note( 'db 2 / data 1: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' health=' . Installer::health()['status'] );
		$this->state()->write( 'uop_data_version', 2 );
		$this->note( 'restored 2/2: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' health=' . Installer::health()['status'] );
		$this->db->execute( 'DROP TABLE %i', array( $this->prefix . 'age_attestations' ) );
		$this->note( 'V2 table lost at 2/2 -> ensure_current: ' . $this->attempt( static fn () => Installer::ensure_current() ) . ' | runner: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' health=' . Installer::health()['status'] . ' table_recreated=' . (int) $this->db->rows( 'SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $this->prefix . 'age_attestations' ) )[0]['n'] );
		self::assertTrue( true );
	}

	public function test_m6_concurrent_second_connection_during_v2_upgrade(): void {
		$this->simulate_v1();
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->query( $other->prepare( 'SELECT GET_LOCK(%s,0)', Installer::lock_name() ) );
		try {
			$this->note( 'runner while other session holds lock: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' versions=' . get_option( 'uop_db_version' ) . ' status=' . wp_json_encode( get_option( 'uop_migration_status' ) ) );
		} finally {
			$other->close();
		}
		for ( $i = 0; $i < 25; ++$i ) {
			if ( 1 === (int) ( $this->db->rows( 'SELECT IS_FREE_LOCK(%s) AS f', array( Installer::lock_name() ) )[0]['f'] ?? 0 ) ) {
				break;
			}
			usleep( 100000 );
		}
		$this->note( 'after lock release: ' . $this->attempt( static fn () => Installer::runner()->run() ) . ' versions=' . get_option( 'uop_db_version' ) );
		self::assertTrue( true );
	}

	// ---------------------------------------------------------------- Age attestation

	public function test_a1_self_review_and_related_reviewer(): void {
		$s   = $this->age_fixture();
		$now = $s['now'];
		// (a) reviewer linked to the subject person itself.
		$self = PublicId::generate();
		$s['people']->create( $this->scope, $self, 'Reviewer as subject', null, $now );
		self::assertTrue( $s['people']->link( $this->scope, $self, $s['admin'], $now ) );
		$this->note( '(a) reviewer == subject: ' . $this->decide( $s, $self, 18, 'gte', 45 ) );
		// (b) reviewer holds an active delegation for the subject (represents the child).
		$s['delegations']->grant( $this->scope, PublicId::generate(), $s['admin'], $s['person_id'], 'registration_manage', 'event', $s['post'], null, $now );
		$this->note( '(b) reviewer has active delegation for subject, allows()=' . var_export( $s['delegations']->allows( $this->scope, $s['admin'], $s['person_id'], 'registration_manage', $s['post'] ), true ) . ' decide: ' . $this->decide( $s, $s['person'], 18, 'gte', 45 ) );
		// (c) reviewer is an approved guardian (active guardian_of relationship) of another subject.
		$child = PublicId::generate();
		$s['people']->create( $this->scope, $child, 'Reviewer child', null, $now );
		$child_id = (int) $s['people']->find( $this->scope, $child )['id'];
		$self_id  = (int) $s['people']->find( $this->scope, $self )['id'];
		$this->db->execute(
			"INSERT INTO %i (public_id, organization_id, from_person_id, to_person_id, type_key, status, created_at, updated_at) VALUES (%s,%d,%d,%d,'guardian_of','active',%s,%s)",
			array( $this->prefix . 'relationships', PublicId::generate()->to_binary(), $this->scope->id, $self_id, $child_id, $now, $now )
		);
		$this->note( '(c) reviewer is active guardian_of subject: ' . $this->decide( $s, $child, 18, 'lt', 45 ) );
		$this->note( 'rows written: ' . wp_json_encode( $this->db->rows( 'SELECT person_id, threshold_age, outcome, status, reviewer_user_id FROM %i ORDER BY id', array( $this->prefix . 'age_attestations' ) ) ) );
		self::assertTrue( true );
	}

	public function test_a2_expiry_revocation_and_latest_wins(): void {
		$s   = $this->age_fixture();
		$now = $s['now'];
		$m   = fn ( string $outcome, int $threshold = 18 ): string => var_export( $s['repo']->matches( $this->scope, $s['person_id'], $s['post'], $threshold, $outcome, gmdate( 'Y-m-d H:i:s' ), $s['event_start'] ), true );
		$this->note( 'no record: gte=' . $m( 'gte' ) );
		$this->note( 'verify gte18 +45d: ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'gte', 45 ), 'ok' ) ? 'ok' : 'FAILED' ) . ' -> gte=' . $m( 'gte' ) . ' lt=' . $m( 'lt' ) );
		// Later record that is already expired must not revive the older positive one.
		$s['repo']->append( $this->scope, PublicId::generate(), $s['person_id'], $s['post'], 18, 'gte', 'verified', $s['admin'], 'in_person_review', gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$this->note( 'newer but expired record appended -> gte=' . $m( 'gte' ) . ' (older +45d record must stay ineffective)' );
		$read = new \WP_REST_Request( 'GET', '/uop/v1/admin/age-attestations' );
		( new AgeAttestationController( $s['review'], $s['repo'], $s['people'], $s['policy'] ) )->register();
		$read->set_param( 'person_id', $s['person']->to_string() );
		$read->set_param( 'event_post_id', $s['post'] );
		$read->set_param( 'threshold_age', 18 );
		$this->note( 'REST status for expired latest: ' . wp_json_encode( rest_do_request( $read )->get_data() ) );
		// Attestation valid now but ending before the event start.
		$this->note( 'verify gte18 valid only 10d (event in 30d): ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'gte', 10 ), 'ok' ) ? 'accepted' : 'rejected' ) . ' -> matches gte=' . $m( 'gte' ) . ' REST=' . wp_json_encode( rest_do_request( $read )->get_data() ) );
		$this->note( 'verify gte18 +45d again: ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'gte', 45 ), 'ok' ) ? 'ok' : 'FAILED' ) . ' -> gte=' . $m( 'gte' ) );
		$this->note( 'revoke wrong class (lt): ' . $this->decide( $s, $s['person'], 18, 'lt', 0, true ) );
		$this->note( 'revoke gte: ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'gte', 0, true ), 'ok' ) ? 'ok' : 'FAILED' ) . ' -> gte=' . $m( 'gte' ) . ' REST=' . wp_json_encode( rest_do_request( $read )->get_data() ) );
		$this->note( 'revoke twice: ' . $this->decide( $s, $s['person'], 18, 'gte', 0, true ) );
		$this->note( 're-verify after revoke: ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'gte', 45 ), 'ok' ) ? 'ok' : 'FAILED' ) . ' -> gte=' . $m( 'gte' ) );
		$this->note( 'flip to lt18 on same threshold: ' . ( str_starts_with( $this->decide( $s, $s['person'], 18, 'lt', 45 ), 'ok' ) ? 'ok' : 'FAILED' ) . ' -> gte=' . $m( 'gte' ) . ' lt=' . $m( 'lt' ) );
		$this->note( 'contradiction across thresholds: verify gte21: ' . ( str_starts_with( $this->decide( $s, $s['person'], 21, 'gte', 45 ), 'ok' ) ? 'accepted' : 'rejected' ) . ' -> lt18=' . $m( 'lt', 18 ) . ' AND gte21=' . $m( 'gte', 21 ) );
		$this->note( 'validity 367d: ' . $this->decide( $s, $s['person'], 16, 'gte', 367 ) . ' | 366d: ' . ( str_starts_with( $this->decide( $s, $s['person'], 16, 'gte', 366 ), 'ok' ) ? 'ok' : 'FAILED' ) );
		$this->note( 'row count / distinct ids (append-only): ' . $this->db->rows( 'SELECT COUNT(*) AS n FROM %i', array( $this->prefix . 'age_attestations' ) )[0]['n'] );
		// Event unpublished and other tenant.
		wp_update_post( array( 'ID' => $s['post'], 'post_status' => 'draft' ) );
		$this->note( 'event draft: gte16=' . $m( 'gte', 16 ) . ' decide=' . $this->decide( $s, $s['person'], 16, 'gte', 45 ) );
		wp_update_post( array( 'ID' => $s['post'], 'post_status' => 'publish' ) );
		$this->db->execute( 'INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)', array( $this->prefix . 'organizations', PublicId::generate()->to_binary(), 'Other org', 'other-org', 'active', $now, $now ) );
		$other  = new OrgScope( (int) $this->db->rows( 'SELECT id FROM %i WHERE slug = %s', array( $this->prefix . 'organizations', 'other-org' ) )[0]['id'] );
		$alien  = PublicId::generate();
		$s['people']->create( $other, $alien, 'Other org person', null, $now );
		$this->note( 'cross-org subject with own scope: ' . $this->decide( $s, $alien, 18, 'gte', 45 ) );
		$this->note( 'cross-org read of own attestation: ' . var_export( $s['repo']->matches( $other, $s['person_id'], $s['post'], 16, 'gte', gmdate( 'Y-m-d H:i:s' ), $s['event_start'] ), true ) );
		self::assertTrue( true );
	}

	public function test_a3_condition_semantics_in_application_path(): void {
		$s    = $this->age_fixture();
		$gte  = array( 'source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_verified_gte_at', 'value' => 18, 'context' => 'event.start' );
		$lt   = array( 'source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_verified_lt_at', 'value' => 18, 'context' => 'event.start' );
		$load = fn ( array $ast ): string => $this->attempt(
			function () use ( $s, $ast ) {
				$ctx = $s['facts']->load( $s['actor'], $this->scope, $s['person_id'], $s['post'], 0, array( $ast ) );
				return ( new ConditionEngine() )->evaluate( $ast, array( 'profile' => $ctx['profile'], 'registration' => array() ), $ctx['contexts'] );
			}
		);
		self::assertStringStartsWith( 'ok', $this->decide( $s, $s['person'], 18, 'gte', 45 ) );
		$this->note( 'person verified gte18. all[gte18] -> ' . $load( array( 'schema_version' => 1, 'all' => array( $gte ) ) ) );
		$this->note( 'any[gte18, lt18] ("either verified class") -> ' . $load( array( 'schema_version' => 1, 'any' => array( $gte, $lt ) ) ) );
		$this->note( 'not[lt18] -> ' . $load( array( 'schema_version' => 1, 'not' => $lt ) ) );
		$this->note( 'not[gte18] -> ' . $load( array( 'schema_version' => 1, 'not' => $gte ) ) );
		$engine = new ConditionEngine();
		$this->note( 'engine alone, no context: any[gte18,lt18]=' . var_export( $engine->evaluate( array( 'schema_version' => 1, 'any' => array( $gte, $lt ) ), array( 'profile' => array(), 'registration' => array() ), array( 'event.start' => $s['event_start'] ) ), true ) . ' not[gte18]=' . var_export( $engine->evaluate( array( 'schema_version' => 1, 'not' => $gte ), array( 'profile' => array(), 'registration' => array() ), array( 'event.start' => $s['event_start'] ) ), true ) );
		$this->note( 'engine with forged profile DOB only: all[gte18]=' . var_export( $engine->evaluate( array( 'schema_version' => 1, 'all' => array( $gte ) ), array( 'profile' => array( 'date_of_birth' => '1980-01-01' ), 'registration' => array() ), array( 'event.start' => $s['event_start'] ) ), true ) );
		foreach ( array( 0, 121, 150, 151 ) as $value ) {
			$node = array_replace( $gte, array( 'value' => $value ) );
			$this->note( 'AST threshold ' . $value . ' validate: ' . $this->attempt( static fn () => $engine->validate( array( 'schema_version' => 1, 'all' => array( $node ) ) ) ) . ' | attest: ' . $this->decide( $s, $s['person'], $value, 'gte', 45 ) );
		}
		self::assertTrue( true );
	}

	public function test_a4_date_of_birth_write_permissions(): void {
		$s       = $this->age_fixture();
		$now     = $s['now'];
		$fields  = new \UOP\Infrastructure\Database\ProfileFieldRepository( $this->db, $this->prefix );
		$values  = new \UOP\Infrastructure\Database\ProfileValueRepository( $this->db, $this->prefix );
		$profile = new \UOP\Application\Profile\ProfileService( $fields, $values, $s['people'], $s['policy'], $s['tx'], $s['audit'], $s['outbox'] );
		$this->note( 'define DOB with default flags: ' . $this->attempt( fn () => $profile->define( $s['actor'], $this->scope, array( 'key' => 'date_of_birth', 'type' => 'date', 'label' => 'DOB' ), $now, CorrelationId::generate() )->to_string() ) );
		$field = $profile->define( $s['actor'], $this->scope, array( 'key' => 'date_of_birth', 'type' => 'date', 'label' => 'DOB', 'subject_view' => true, 'subject_edit' => false, 'delegate_view' => true, 'delegate_edit' => false ), $now, CorrelationId::generate() );
		$subject_user  = wp_create_user( 'uop_e4_subj_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4-subj-' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		$delegate_user = wp_create_user( 'uop_e4_dele_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4-dele-' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertTrue( $s['people']->link( $this->scope, $s['person'], $subject_user, $now ) );
		$dp = PublicId::generate();
		$s['people']->create( $this->scope, $dp, 'Delegate person', null, $now );
		$s['people']->link( $this->scope, $dp, $delegate_user, $now );
		foreach ( array( 'registration_manage', 'profile_view', 'profile_edit' ) as $set ) {
			$s['delegations']->grant( $this->scope, PublicId::generate(), $delegate_user, $s['person_id'], $set, 'organization', 0, null, $now );
		}
		$write = fn ( int $user, string $value ): string => $this->attempt( fn () => $profile->replace_value( new Actor( $user ), $this->scope, $s['person'], $field, $value, gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) );
		$this->note( 'subject writes own DOB: ' . $write( $subject_user, '1990-01-01' ) );
		$this->note( 'delegate (profile_edit, org scope) writes DOB: ' . $write( $delegate_user, '1990-01-01' ) );
		$this->note( 'manager writes DOB 2012-05-05: ' . $write( $s['admin'], '2012-05-05' ) );
		$age  = array( 'source' => 'profile', 'field' => 'date_of_birth', 'operator' => 'age_lt_at', 'value' => 18, 'context' => 'event.start' );
		$eval = fn ( array $ast, int $user ): string => $this->attempt(
			function () use ( $s, $ast, $user ) {
				$ctx = $s['facts']->load( new Actor( $user ), $this->scope, $s['person_id'], $s['post'], 0, array( $ast ) );
				return ( new ConditionEngine() )->evaluate( $ast, array( 'profile' => $ctx['profile'], 'registration' => array() ), $ctx['contexts'] );
			}
		);
		$this->note( 'manager-set DOB, all[age_lt 18] as manager: ' . $eval( array( 'schema_version' => 1, 'all' => array( $age ) ), $s['admin'] ) . ' | as subject: ' . $eval( array( 'schema_version' => 1, 'all' => array( $age ) ), $subject_user ) . ' | not[age_lt 18] as subject: ' . $eval( array( 'schema_version' => 1, 'not' => $age ), $subject_user ) );
		// Manager who is the subject sets the own birth date (no independence on the DOB path).
		$mp = PublicId::generate();
		$s['people']->create( $this->scope, $mp, 'Manager person', null, $now );
		$s['people']->link( $this->scope, $mp, $s['admin'], $now );
		$this->note( 'manager writes OWN DOB: ' . $this->attempt( fn () => $profile->replace_value( $s['actor'], $this->scope, $mp, $field, '1970-01-01', gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) ) );
		// Legacy definition flipped to editable directly in SQL.
		$this->db->execute( 'UPDATE %i SET subject_edit = 1 WHERE organization_id = %d AND field_key = %s', array( $this->prefix . 'profile_fields', $this->scope->id, 'date_of_birth' ) );
		$this->note( 'legacy editable definition: subject writes: ' . $write( $subject_user, '1990-01-01' ) . ' | all[age_lt 18]: ' . $eval( array( 'schema_version' => 1, 'all' => array( $age ) ), $s['admin'] ) . ' | not[age_lt 18]: ' . $eval( array( 'schema_version' => 1, 'not' => $age ), $s['admin'] ) );
		self::assertTrue( true );
	}

	// ---------------------------------------------------------------- Guardian claims

	/** @return array<string,mixed> */
	private function guardian_fixture(): array {
		global $wpdb;
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		$mk = static function ( string $role ): int {
			$id = wp_create_user( 'uop_e4g_' . bin2hex( random_bytes( 5 ) ), wp_generate_password( 25 ), 'e4g-' . bin2hex( random_bytes( 5 ) ) . '@example.invalid' );
			( new \WP_User( $id ) )->set_role( $role );
			return (int) $id;
		};
		$admin         = $mk( 'administrator' );
		$parent        = $mk( 'subscriber' );
		$unlinked      = $mk( 'subscriber' );
		$people        = new PersonRepository( $this->db, $this->prefix );
		$relationships = new RelationshipRepository( $this->db, $this->prefix );
		$delegations   = new DelegationRepository( $this->db, $this->prefix );
		$policy        = new PolicyService( $people, $delegations, new AssignmentRepository( $this->db, $this->prefix ), static fn ( int $id, string $cap ): bool => $id === $admin );
		$tx            = new TransactionManager( $this->db, static function ( int $n ): void {}, static function ( \Throwable $e ): void {} );
		$audit         = new AuditWriter( $this->db, $this->prefix );
		$outbox        = new OutboxRepository( $this->db, $this->prefix );
		$reviews       = new GuardianReviewService( $people, $relationships, $delegations, $this->db, $policy, $tx, $audit, $outbox, $this->prefix, new GuardianClaimQuotaRepository( $this->db, $wpdb->options ) );
		( new GuardianReviewController( $reviews ) )->register();
		$now           = gmdate( 'Y-m-d H:i:s' );
		$parent_person = PublicId::generate();
		$child         = PublicId::generate();
		$people->create( $this->scope, $parent_person, 'Caregiver', null, $now );
		$people->create( $this->scope, $child, 'Dependent', null, $now );
		self::assertTrue( $people->link( $this->scope, $parent_person, $parent, $now ) );
		$events = new EventService( new EventRepository( $this->db, $this->prefix ), new OccurrenceRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox );
		$posts  = array();
		foreach ( array( 'A', 'B' ) as $label ) {
			$post = wp_insert_post( array( 'post_type' => 'uop_event', 'post_status' => 'publish', 'post_title' => 'E4 event ' . $label ), true );
			$events->configure( new Actor( $admin ), $this->scope, $post, 'UTC', $now, CorrelationId::generate() );
			$posts[ $label ] = (int) $post;
		}
		$child_id = (int) $people->find( $this->scope, $child )['id'];
		return compact( 'admin', 'parent', 'unlinked', 'people', 'relationships', 'delegations', 'policy', 'reviews', 'child', 'child_id', 'posts', 'now', 'parent_person' );
	}

	private function quota_rows(): int {
		global $wpdb;
		return (int) $this->db->rows( "SELECT COUNT(*) AS n FROM %i WHERE option_name LIKE 'uop_gclaim_q2_%'", array( $wpdb->options ) )[0]['n'];
	}

	private function rel_count(): string {
		return wp_json_encode( $this->db->rows( 'SELECT status, COUNT(*) AS n FROM %i WHERE organization_id = %d GROUP BY status ORDER BY status', array( $this->prefix . 'relationships', $this->scope->id ) ) );
	}

	public function test_g1_stranger_claim_grants_nothing_and_rejection_is_permanent(): void {
		$s      = $this->guardian_fixture();
		$claim  = fn ( int $user ): string => $this->attempt( fn () => $s['reviews']->request( new Actor( $user ), $this->scope, $s['child'], gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) );
		$can    = fn ( int $user, int $post ): string => var_export( $s['policy']->can( new Actor( $user ), 'registration.create', new PolicyObject( $this->scope->id, 'registration', $s['child_id'], $s['child_id'], $post ) )->allowed, true );
		$review = fn ( string $decision, int $post, ?int $reviewer = null ): string => $this->attempt(
			function () use ( $s, $decision, $post, $reviewer ) {
				$pending = $this->db->rows( "SELECT public_id FROM %i WHERE organization_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 1", array( $this->prefix . 'relationships', $this->scope->id ) );
				if ( ! $pending ) {
					return 'no-pending-claim';
				}
				$grant = $s['reviews']->review( new Actor( $reviewer ?? $s['admin'] ), $this->scope, PublicId::from_binary( (string) $pending[0]['public_id'] ), $decision, 'approve' === $decision, $post, gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
				return $grant ? 'granted' : 'no-grant';
			}
		);
		$this->note( 'unlinked account x5: ' . implode( ',', array_map( fn () => $claim( $s['unlinked'] ), range( 1, 5 ) ) ) . ' quota_rows=' . $this->quota_rows() . ' relationships=' . $this->rel_count() );
		$this->note( 'linked stranger claims child: ' . $claim( $s['parent'] ) . ' relationships=' . $this->rel_count() . ' delegations=' . $this->db->rows( 'SELECT COUNT(*) AS n FROM %i', array( $this->prefix . 'delegations' ) )[0]['n'] . ' can(A)=' . $can( $s['parent'], $s['posts']['A'] ) );
		$this->note( 'claimant tries to review own claim: ' . $review( 'approve', $s['posts']['A'], $s['parent'] ) );
		$this->note( 'admin rejects: ' . $review( 'reject', 0 ) . ' relationships=' . $this->rel_count() );
		$this->note( 're-claim after rejection: ' . $claim( $s['parent'] ) . ' relationships=' . $this->rel_count() . ' pending=' . count( $s['reviews']->pending( new Actor( $s['admin'] ), $this->scope ) ) );
		$this->note( 'third attempt: ' . $claim( $s['parent'] ) . ' | fourth (quota): ' . $claim( $s['parent'] ) . ' quota=' . wp_json_encode( array_column( $this->db->rows( "SELECT option_value FROM %i WHERE option_name LIKE 'uop_gclaim_q2_%'", array( $GLOBALS['wpdb']->options ) ), 'option_value' ) ) );
		self::assertTrue( true );
	}

	public function test_g2_second_event_and_renewal_after_expiry(): void {
		$s     = $this->guardian_fixture();
		$claim = fn ( int $user ): string => $this->attempt( fn () => $s['reviews']->request( new Actor( $user ), $this->scope, $s['child'], gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) );
		$can   = fn ( int $user, int $post ): string => var_export( $s['policy']->can( new Actor( $user ), 'registration.create', new PolicyObject( $this->scope->id, 'registration', $s['child_id'], $s['child_id'], $post ) )->allowed, true );
		$this->note( 'claim: ' . $claim( $s['parent'] ) );
		$pending = $this->db->rows( "SELECT public_id FROM %i WHERE organization_id = %d AND status = 'pending'", array( $this->prefix . 'relationships', $this->scope->id ) );
		$claim_id = PublicId::from_binary( (string) $pending[0]['public_id'] );
		$this->note( 'approve for event A: ' . $this->attempt( fn () => $s['reviews']->review( new Actor( $s['admin'] ), $this->scope, $claim_id, 'approve', true, $s['posts']['A'], gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() )?->to_string() ? 'granted' : 'none' ) . ' can(A)=' . $can( $s['parent'], $s['posts']['A'] ) . ' can(B)=' . $can( $s['parent'], $s['posts']['B'] ) );
		$this->note( 'grant row: ' . wp_json_encode( $this->db->rows( 'SELECT permission_set, scope_type, status, valid_from, TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), valid_to) AS days_left, relationship_id IS NOT NULL AS has_rel FROM %i', array( $this->prefix . 'delegations' ) ) ) );
		$this->note( 'new claim for event B (same pair): ' . $claim( $s['parent'] ) . ' relationships=' . $this->rel_count() . ' pending=' . count( $s['reviews']->pending( new Actor( $s['admin'] ), $this->scope ) ) );
		$this->note( 're-review old claim for event B: ' . $this->attempt( fn () => $s['reviews']->review( new Actor( $s['admin'] ), $this->scope, $claim_id, 'approve', true, $s['posts']['B'], gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) ) . ' can(B)=' . $can( $s['parent'], $s['posts']['B'] ) );
		$this->db->execute( 'UPDATE %i SET valid_to = %s WHERE organization_id = %d', array( $this->prefix . 'delegations', gmdate( 'Y-m-d H:i:s', time() - 60 ), $this->scope->id ) );
		$this->note( 'after expiry can(A)=' . $can( $s['parent'], $s['posts']['A'] ) . ' renewal claim: ' . $claim( $s['parent'] ) . ' pending=' . count( $s['reviews']->pending( new Actor( $s['admin'] ), $this->scope ) ) . ' relationships=' . $this->rel_count() );
		// Reviewer == claimant.
		$admin_person = PublicId::generate();
		$s['people']->create( $this->scope, $admin_person, 'Reviewer person', null, $s['now'] );
		$s['people']->link( $this->scope, $admin_person, $s['admin'], $s['now'] );
		$this->note( 'reviewer files own claim: ' . $claim( $s['admin'] ) );
		$own = $this->db->rows( "SELECT public_id FROM %i WHERE organization_id = %d AND status = 'pending'", array( $this->prefix . 'relationships', $this->scope->id ) );
		$this->note( 'reviewer approves own claim: ' . ( $own ? $this->attempt( fn () => $s['reviews']->review( new Actor( $s['admin'] ), $this->scope, PublicId::from_binary( (string) $own[0]['public_id'] ), 'approve', true, $s['posts']['B'], gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() ) ) : 'no pending' ) . ' delegations=' . $this->db->rows( 'SELECT COUNT(*) AS n FROM %i', array( $this->prefix . 'delegations' ) )[0]['n'] );
		self::assertTrue( true );
	}
}
