<?php
/**
 * Uncommitted security probes of the independent E4 security review.
 * Synthetic data only; runs solely in the disposable integration harness.
 *
 * @package UOP
 */

namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Communication\EmailTemplateCatalog;
use UOP\Application\Communication\EmailTemplateRules;
use UOP\Application\Consent\ConsentDefinitionService;
use UOP\Application\Consent\ConsentRecordService;
use UOP\Application\Event\EventService;
use UOP\Application\Event\PostCommitPublisher;
use UOP\Application\Form\FormService;
use UOP\Application\Identity\PersonService;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\CapabilityRegistry;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Query\M6AdminReadService;
use UOP\Application\Query\M6OperationsReadService;
use UOP\Application\Query\M6PortalReadService;
use UOP\Application\Query\M6ReadService;
use UOP\Application\Registration\CapacityAllocationService;
use UOP\Application\Registration\CapacityLifecycleService;
use UOP\Application\Registration\EmailVerificationService;
use UOP\Application\Registration\GuestVerificationDeliveryService;
use UOP\Application\Registration\RegistrationConfigurationService;
use UOP\Application\Registration\RegistrationEligibilityService;
use UOP\Application\Registration\RegistrationFactsService;
use UOP\Application\Registration\RegistrationService;
use UOP\Application\Registration\RegistrationTransitionService;
use UOP\Application\Registration\WaitlistOfferDeliveryService;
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
use UOP\Infrastructure\Database\EmailMessageRepository;
use UOP\Infrastructure\Database\EventRepository;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\Installer;
use UOP\Infrastructure\Database\M6AdminListRepository;
use UOP\Infrastructure\Database\M6OperationsRepository;
use UOP\Infrastructure\Database\OccurrenceRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PersonRepository;
use UOP\Infrastructure\Database\RegistrationFactsRepository;
use UOP\Infrastructure\Database\RegistrationReadRepository;
use UOP\Infrastructure\Database\RegistrationRepository;
use UOP\Infrastructure\Database\RetentionRepository;
use UOP\Infrastructure\Database\SchemaManifest;
use UOP\Infrastructure\Database\WaitlistRepository;
use UOP\Infrastructure\Database\WpdbConnection;
use UOP\Infrastructure\Queue\EmailDeliveryWorker;
use UOP\Infrastructure\Queue\OutboxDispatcher;
use UOP\REST\M6AdminController;
use UOP\REST\M6OperationsController;
use UOP\REST\M6PortalController;
use UOP\REST\PeopleController;
use UOP\REST\RegistrationController;

/** Probes use the production policy closure (user_can) and real REST dispatch. */
final class ZzSecProbeTest extends TestCase {
	private WpdbConnection $db;
	private OrgScope $scope;
	private string $prefix;

	protected function setUp(): void {
		global $wpdb;
		require_once dirname( __DIR__ ) . '/Fixtures/zzsec-as-stub.php';
		$GLOBALS['wp_rest_server'] = null;
		$this->db     = new WpdbConnection( $wpdb );
		$this->prefix = $wpdb->prefix . 'uop_';
		$manifest     = new SchemaManifest( dirname( __DIR__, 2 ) . '/schema/manifest.json' );
		foreach ( array_keys( $manifest->tables() ) as $name ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->prefix . $name ) );
		}
		foreach ( array( 'uop_db_version', 'uop_data_version', 'uop_migration_progress_1', 'uop_migration_status', 'uop_default_organization_id', 'uop_caps_version' ) as $key ) {
			delete_option( $key );
		}
		Installer::runner()->run();
		CapabilityRegistry::install();
		$this->scope = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		rest_get_server();
		wp_set_current_user( 0 );
	}

	private static function probe_note( string $key, mixed $value ): void {
		fwrite( STDERR, 'PROBE ' . $key . ' = ' . wp_json_encode( $value ) . PHP_EOL );
	}

	private function make_user( string $label, string $role ): int {
		$id = wp_create_user( 'zzsec_' . $label . '_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), $label . '_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $id );
		( new \WP_User( $id ) )->set_role( $role );
		return $id;
	}

	/** @return array<string,mixed> */
	private function make_fixture(): array {
		$admin  = $this->make_user( 'admin', 'administrator' );
		$viewer = $this->make_user( 'viewer', 'uop_viewer' );
		$parent = $this->make_user( 'parent', 'subscriber' );
		$other  = $this->make_user( 'other', 'subscriber' );
		wp_set_current_user( $admin );

		$people      = new PersonRepository( $this->db, $this->prefix );
		$delegations = new DelegationRepository( $this->db, $this->prefix );
		$assignments = new AssignmentRepository( $this->db, $this->prefix );
		// Identical to the production wiring in src/Core/IdentityModule.php:80.
		$policy      = new PolicyService( $people, $delegations, $assignments, static fn ( int $id, string $cap ): bool => user_can( $id, $cap ) );
		$tx          = new TransactionManager( $this->db, static function ( int $delay ): void {}, static function ( \Throwable $error ): void {} );
		$audit       = new AuditWriter( $this->db, $this->prefix );
		$outbox      = new OutboxRepository( $this->db, $this->prefix );
		$reg_repo    = new RegistrationRepository( $this->db, $this->prefix );
		$facts       = new RegistrationFactsService( new RegistrationFactsRepository( $this->db, $this->prefix ), $policy );
		$eligibility = new RegistrationEligibilityService( $reg_repo, $facts );
		$reads       = new M6ReadService( $people, $delegations, new RegistrationReadRepository( $this->db, $this->prefix ), $policy );
		$docs        = new ConsentRepository( $this->db, $this->prefix );
		$records     = new ConsentRecordService( new ConsentRecordRepository( $this->db, $this->prefix ), $docs, $policy, $tx, $audit, $outbox );
		$submit      = new RegistrationService( $reg_repo, $policy, $tx, $audit, $outbox, $facts, $people, $records );
		$transitions = new RegistrationTransitionService( $reg_repo, new RegistrationStateMachine(), $policy, $tx, $audit, $outbox );
		$lifecycle   = new CapacityLifecycleService( new WaitlistRepository( $this->db, $this->prefix ), new CapacityRepository( $this->db, $this->prefix ), new RegistrationStateMachine(), $policy, $tx, $audit, $outbox, $eligibility );
		$seats       = new CapacityAllocationService( new CapacityRepository( $this->db, $this->prefix ), $reg_repo, new RegistrationStateMachine(), $policy, $tx, $audit, $outbox, $eligibility );
		$verification = new EmailVerificationService( $reg_repo, $policy, $tx, $audit, $outbox );
		$form        = new FormService( new FormRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox );
		$event       = new EventService( new EventRepository( $this->db, $this->prefix ), new OccurrenceRepository( $this->db, $this->prefix ), $policy, $tx, $audit, $outbox );
		$config      = new RegistrationConfigurationService( $this->db, $this->prefix, $policy, $tx, $audit, $outbox );
		$definitions = new ConsentDefinitionService( $docs, $policy, $tx, $audit, $outbox );
		$persons     = new PersonService( $people, $policy, $tx, $audit, $outbox, new PostCommitPublisher( $tx ) );

		return compact( 'admin', 'viewer', 'parent', 'other', 'people', 'delegations', 'assignments', 'policy', 'tx', 'audit', 'outbox', 'reg_repo', 'reads', 'docs', 'records', 'submit', 'transitions', 'lifecycle', 'seats', 'verification', 'form', 'event', 'config', 'definitions', 'persons' );
	}

	/** @param array<string,mixed> $s */
	private function make_routes( array $s, ?GuestVerificationDeliveryService $guest = null, ?WaitlistOfferDeliveryService $offers = null ): void {
		$read_repo = new RegistrationReadRepository( $this->db, $this->prefix );
		( new RegistrationController( $s['reads'], $s['submit'], $s['transitions'], $s['lifecycle'], $s['verification'], $guest, $offers ) )->register();
		( new M6PortalController( new M6PortalReadService( $s['reads'], $s['people'], $read_repo, $s['policy'] ) ) )->register();
		( new M6OperationsController(
			new M6OperationsReadService( new M6OperationsRepository( $this->db, $this->prefix ), $read_repo, new EventRepository( $this->db, $this->prefix ), $s['docs'], $s['policy'] ),
			$s['definitions'],
			$s['records'],
			$s['seats']
		) )->register();
		( new PeopleController( $s['reads'], $s['persons'] ) )->register();
		( new M6AdminController( new M6AdminReadService( new M6AdminListRepository( $this->db, $this->prefix ), $s['reads'], $s['policy'], $read_repo ) ) )->register();
	}

	/** @param array<string,mixed> $body */
	private function rest_json( string $method, string $path, array $body ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	private function rest_get( string $path, array $query = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', $path );
		if ( $query ) {
			$request->set_query_params( $query );
		}
		return rest_do_request( $request );
	}

	/** @param array<string,mixed> $s */
	private function make_event( array $s, bool $verify, ?PublicId $consent = null, string $visibility = 'public', string $key = 'zzsec_form' ): PublicId {
		wp_set_current_user( $s['admin'] );
		$now  = gmdate( 'Y-m-d H:i:s' );
		$post = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'ZzSec Probe Event', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post );
		$event  = $s['event']->configure( new Actor( $s['admin'] ), $this->scope, $post, 'Europe/Berlin', $now, CorrelationId::generate() );
		$fields = array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Participant name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Contact email', 'required' => true ),
		);
		if ( $consent ) {
			$fields[] = array( 'key' => 'portrait', 'type' => 'consent', 'label' => 'Portrait', 'required' => true, 'consent_definition_public_id' => $consent->to_string() );
		}
		$form = $s['form']->create( new Actor( $s['admin'] ), $this->scope, $key, 'Registration', 'event', array( 'schema_version' => 1, 'fields' => $fields ), $now, CorrelationId::generate() );
		$s['form']->publish( new Actor( $s['admin'] ), $this->scope, $form, 1, $now, CorrelationId::generate() );
		$s['config']->bind( new Actor( $s['admin'] ), $this->scope, $event, $form, $now, CorrelationId::generate() );
		$this->db->execute(
			'UPDATE %i SET visibility = %s, require_email_verification = %d WHERE organization_id = %d AND public_id = %s',
			array( $this->prefix . 'event_settings', $visibility, $verify ? 1 : 0, $this->scope->id, $event->to_binary() )
		);
		return $event;
	}

	private function reg_status( string $registration ): ?string {
		$rows = $this->db->rows( 'SELECT status FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $registration )->to_binary() ) );
		return $rows[0]['status'] ?? null;
	}

	private function tally( string $table, string $where = '1=1' ): int {
		// Constant test-only predicates; no request data is interpolated.
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $this->prefix . $table . '` WHERE organization_id = ' . (int) $this->scope->id . ' AND ' . $where );
	}

	/**
	 * F1: the read-only "viewer" role (uop_view_people + uop_view_registrations)
	 * with an organization assignment performs registration/consent writes.
	 */
	public function test_probe_f1_viewer_role_write_paths(): void {
		$s     = $this->make_fixture();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$admin = new Actor( $s['admin'] );
		$doc   = $s['definitions']->create( $admin, $this->scope, 'portrait', 'Portrait permission', $now, CorrelationId::generate() );
		$s['definitions']->publish( $admin, $this->scope, $doc, 'I allow the use of my portrait in the official programme.', $now, CorrelationId::generate() );
		$event = $this->make_event( $s, false, $doc );
		$this->make_routes( $s );
		$target = PublicId::generate();
		$victim = PublicId::generate();
		$s['people']->create( $this->scope, $target, 'Target Person', null, $now );
		$s['people']->create( $this->scope, $victim, 'Victim Person', null, $now );
		wp_set_current_user( $s['admin'] );
		$r1 = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $target->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Target', 'contact' => 'target@example.invalid', 'portrait' => true ) ) );
		self::assertSame( 201, $r1->get_status(), (string) wp_json_encode( $r1->get_data() ) );
		$r1_id  = $r1->get_data()['public_id'];
		$bucket = $s['seats']->create_general_bucket( $admin, $this->scope, $event, 1, $now, CorrelationId::generate() );
		$alloc  = $this->rest_json( 'POST', '/uop/v1/registrations/' . $r1_id . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) );
		self::assertSame( 'accepted', $alloc->get_data()['status'] ?? null, (string) wp_json_encode( $alloc->get_data() ) );
		$consents = $this->rest_get( '/uop/v1/registrations/' . $r1_id . '/consents' );
		self::assertSame( 200, $consents->get_status() );
		$record = $consents->get_data()['items'][0]['public_id'];

		// Role facts for the attacker account.
		$s['assignments']->grant( $this->scope, $s['viewer'], 'viewer', 'organization', 0, 'internal', $now );
		$caps = array();
		foreach ( array( 'uop_view_people', 'uop_view_registrations', 'uop_edit_people', 'uop_review_registrations', 'uop_manage_capacity', 'uop_manage_privacy', 'uop_manage_settings', 'edit_posts' ) as $cap ) {
			$caps[ $cap ] = user_can( $s['viewer'], $cap );
		}
		self::probe_note( 'f1.viewer_caps', $caps );
		wp_set_current_user( $s['viewer'] );

		$read = $this->rest_get( '/uop/v1/registrations/' . $r1_id );
		self::probe_note( 'f1.viewer_read_registration', $read->get_status() );

		$create = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $victim->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Forged by viewer', 'contact' => 'forged@example.invalid', 'portrait' => true ) ) );
		self::probe_note( 'f1.viewer_create_registration_for_foreign_person', array( $create->get_status(), $create->get_data() ) );
		$forged = 201 === $create->get_status() ? (string) $create->get_data()['public_id'] : null;
		$forged_consent = array();
		if ( $forged ) {
			$forged_consent = $this->db->rows(
				'SELECT c.decision, c.auth_context, c.actor_user_id FROM %i c INNER JOIN %i r ON r.id = c.registration_id WHERE c.organization_id = %d AND r.public_id = %s',
				array( $this->prefix . 'consent_records', $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $forged )->to_binary() )
			);
			self::probe_note( 'f1.forged_consent_rows', $forged_consent );
			self::probe_note( 'f1.forged_consent_actor_is_viewer', isset( $forged_consent[0] ) && (int) $forged_consent[0]['actor_user_id'] === $s['viewer'] );
		}

		$withdraw = $this->rest_json( 'POST', '/uop/v1/consents/' . $record . '/withdrawals', array( 'command_id' => PublicId::generate()->to_string() ) );
		self::probe_note( 'f1.viewer_withdraw_foreign_consent', array( $withdraw->get_status(), $withdraw->get_data() ) );
		$after_withdraw = $this->db->rows(
			'SELECT c.decision, c.auth_context, c.actor_user_id FROM %i c INNER JOIN %i r ON r.id = c.registration_id WHERE c.organization_id = %d AND r.public_id = %s ORDER BY c.id ASC',
			array( $this->prefix . 'consent_records', $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $r1_id )->to_binary() )
		);
		self::probe_note( 'f1.target_consent_rows_after_withdraw', $after_withdraw );

		$before_cancel = $this->reg_status( $r1_id );
		$cancel        = $this->rest_json( 'POST', '/uop/v1/registrations/' . $r1_id . '/cancel', array( 'command_id' => PublicId::generate()->to_string() ) );
		self::probe_note( 'f1.viewer_cancel_accepted_registration', array( 'http' => $cancel->get_status(), 'before' => $before_cancel, 'after' => $this->reg_status( $r1_id ), 'confirmed_claims' => $this->tally( 'capacity_claims', "status = 'confirmed'" ) ) );

		// Negative controls: actions that must stay closed for the viewer.
		$neg = array();
		if ( $forged ) {
			$neg['transition_reject'] = $this->rest_json( 'POST', '/uop/v1/registrations/' . $forged . '/transitions', array( 'command_id' => PublicId::generate()->to_string(), 'target' => 'rejected' ) )->get_status();
			$neg['status_after_reject_attempt'] = $this->reg_status( $forged );
			$neg['allocation'] = $this->rest_json( 'POST', '/uop/v1/registrations/' . $forged . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) )->get_status();
		}
		$neg['audit']              = $this->rest_get( '/uop/v1/audit' )->get_status();
		$neg['consent_definition'] = $this->rest_json( 'POST', '/uop/v1/consent-definitions', array( 'key' => 'viewer_made', 'title' => 'No access' ) )->get_status();
		$victim_row                = $s['people']->find( $this->scope, $victim );
		$neg['rename_person']      = $this->rest_json( 'PATCH', '/uop/v1/people/' . $victim->to_string(), array( 'display_name' => 'Renamed by viewer', 'version' => (int) $victim_row['version'] ) )->get_status();
		$neg['name_after_rename']  = $s['people']->find( $this->scope, $victim )['display_name'];
		self::probe_note( 'f1.viewer_negative_controls', $neg );

		// Hard facts asserted for the report.
		self::assertFalse( $caps['uop_review_registrations'] );
		self::assertFalse( $caps['uop_edit_people'] );
		self::assertSame( 201, $create->get_status(), 'Hypothesis F1a: viewer creates a registration for a foreign person.' );
		self::assertSame( 'granted', $forged_consent[0]['decision'] ?? null, 'Hypothesis F1b: viewer records a granted consent for a third party.' );
		self::assertSame( 201, $withdraw->get_status(), 'Hypothesis F1c: viewer withdraws a foreign consent.' );
		self::assertSame( 'cancelled', $this->reg_status( $r1_id ), 'Hypothesis F1d: viewer cancels an accepted registration.' );
	}

	/** F2: public guest intake throttle is per peer+event only; residue is permanent. */
	public function test_probe_f2_guest_intake_throttle_and_residue(): void {
		$s       = $this->make_fixture();
		$event   = $this->make_event( $s, true );
		$catalog = new EmailTemplateCatalog();
		$rules   = new EmailTemplateRules( $catalog );
		$mails   = new EmailMessageRepository( $this->db, $this->prefix );
		$guest   = new GuestVerificationDeliveryService( $s['reg_repo'], $mails, $catalog, $rules, $s['tx'], $s['audit'], $s['outbox'] );
		$this->make_routes( $s, $guest, null );
		$enabled = static fn (): bool => true;
		$secure  = static fn ( string $url ): string => str_replace( 'http://', 'https://', $url );
		$https   = $_SERVER['HTTPS'] ?? null;
		$peer    = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['HTTPS'] = 'on';
			add_filter( 'home_url', $secure );
			add_filter( 'uop_guest_verification_enabled', $enabled );
			wp_set_current_user( 0 );
			$send = fn (): int => $this->rest_json( 'POST', '/uop/v1/registrations/guest', array( 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Flood', 'contact' => 'flood-victim@example.invalid' ) ) )->get_status();
			$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
			$first_peer = array();
			for ( $i = 0; $i < 8; ++$i ) {
				$first_peer[] = $send();
			}
			$_SERVER['REMOTE_ADDR'] = '198.51.100.11';
			$second_peer = array();
			for ( $i = 0; $i < 7; ++$i ) {
				$second_peer[] = $send();
			}
			self::probe_note( 'f2.statuses_peer_a', $first_peer );
			self::probe_note( 'f2.statuses_peer_b', $second_peer );
			$guests = $this->tally( 'registrations', "source = 'guest'" );
			$ghosts = $this->tally( 'persons', "display_name = 'Guest'" );
			self::probe_note( 'f2.guest_registrations', $guests );
			self::probe_note( 'f2.guest_person_rows', $ghosts );
			$events   = $this->db->rows( 'SELECT event_uuid FROM %i WHERE organization_id = %d AND event_name = %s', array( $this->prefix . 'domain_events', $this->scope->id, 'registration.email_verification_required' ) );
			$listener = array( $guest, 'on_scoped_event' );
			add_action( 'uop_scoped_domain_event', $listener, 10, 2 );
			try {
				foreach ( $events as $row ) {
					( new OutboxDispatcher( $this->db, $s['outbox'], $this->prefix ) )->consume( $this->scope->id, PublicId::from_binary( (string) $row['event_uuid'] )->to_string() );
				}
			} finally {
				remove_action( 'uop_scoped_domain_event', $listener, 10 );
			}
			$queued = $this->tally( 'email_messages', "recipient = 'flood-victim@example.invalid' AND template_key = 'email_verification'" );
			self::probe_note( 'f2.mails_queued_to_one_unverified_address', $queued );

			// Residue: no retention class selects unverified submitted guest rows.
			$retention = new RetentionRepository( $this->db, $this->prefix );
			$snapshots = $retention->candidates( $this->scope, 'registration_snapshots', '2999-01-01 00:00:00', 0 );
			$persons   = $retention->candidates( $this->scope, 'persons', '2999-01-01 00:00:00', 0 );
			$eligible  = 0;
			foreach ( $persons as $candidate ) {
				if ( null !== $retention->eligible( $this->scope, 'persons', (int) $candidate['id'], '2999-01-01 00:00:00', '2999-01-01 00:00:00', false ) ) {
					++$eligible;
				}
			}
			self::probe_note( 'f2.retention_snapshot_candidates', count( $snapshots ) );
			self::probe_note( 'f2.retention_person_candidates_listed', count( $persons ) );
			self::probe_note( 'f2.retention_persons_actually_eligible', $eligible );

			self::assertSame( array( 202, 202, 202, 202, 202, 202, 429, 429 ), $first_peer );
			self::assertSame( array( 202, 202, 202, 202, 202, 202, 429 ), $second_peer );
			self::assertSame( 12, $guests );
			self::assertSame( 12, $ghosts );
			self::assertSame( 12, $queued );
			self::assertSame( 0, count( $snapshots ) );
			self::assertSame( 0, $eligible );
		} finally {
			remove_filter( 'uop_guest_verification_enabled', $enabled );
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
			wp_set_current_user( 0 );
		}
	}

	/** F3/F4: plaintext bearer in the mail table after delivery; verify lock-out by id. */
	public function test_probe_f3_token_persisted_and_f4_verification_lockout(): void {
		$s       = $this->make_fixture();
		$event   = $this->make_event( $s, true );
		$catalog = new EmailTemplateCatalog();
		$rules   = new EmailTemplateRules( $catalog );
		$mails   = new EmailMessageRepository( $this->db, $this->prefix );
		$guest   = new GuestVerificationDeliveryService( $s['reg_repo'], $mails, $catalog, $rules, $s['tx'], $s['audit'], $s['outbox'] );
		$this->make_routes( $s, $guest, null );
		$enabled = static fn (): bool => true;
		$secure  = static fn ( string $url ): string => str_replace( 'http://', 'https://', $url );
		$no_send = static fn (): bool => true;
		$https   = $_SERVER['HTTPS'] ?? null;
		$peer    = $_SERVER['REMOTE_ADDR'] ?? null;
		try {
			$_SERVER['HTTPS']       = 'on';
			$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
			add_filter( 'home_url', $secure );
			add_filter( 'uop_guest_verification_enabled', $enabled );
			add_filter( 'pre_wp_mail', $no_send );
			wp_set_current_user( 0 );
			self::assertSame( 202, $this->rest_json( 'POST', '/uop/v1/registrations/guest', array( 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Guest', 'contact' => 'guest-f3@example.invalid' ) ) )->get_status() );
			$events   = $this->db->rows( 'SELECT event_uuid FROM %i WHERE organization_id = %d AND event_name = %s', array( $this->prefix . 'domain_events', $this->scope->id, 'registration.email_verification_required' ) );
			$listener = array( $guest, 'on_scoped_event' );
			add_action( 'uop_scoped_domain_event', $listener, 10, 2 );
			try {
				( new OutboxDispatcher( $this->db, $s['outbox'], $this->prefix ) )->consume( $this->scope->id, PublicId::from_binary( (string) $events[0]['event_uuid'] )->to_string() );
			} finally {
				remove_action( 'uop_scoped_domain_event', $listener, 10 );
			}
			$mail = $this->db->rows( 'SELECT public_id, status, body_text FROM %i WHERE organization_id = %d AND template_key = %s', array( $this->prefix . 'email_messages', $this->scope->id, 'email_verification' ) );
			self::assertCount( 1, $mail );
			( new EmailDeliveryWorker( $this->db, $this->prefix, $mails, $s['tx'] ) )->deliver( $this->scope->id, PublicId::from_binary( (string) $mail[0]['public_id'] )->to_string() );
			$after = $this->db->rows( 'SELECT status, body_text, body_html FROM %i WHERE organization_id = %d AND template_key = %s', array( $this->prefix . 'email_messages', $this->scope->id, 'email_verification' ) );
			$found = preg_match( '/#registration_id=([a-f0-9-]{36})&token=([a-f0-9]{64})/', (string) $after[0]['body_text'], $match );
			self::probe_note( 'f3.mail_status_after_delivery', $after[0]['status'] );
			self::probe_note( 'f3.plaintext_token_still_in_body_text', 1 === $found );
			self::probe_note( 'f3.plaintext_token_in_body_html', is_string( $after[0]['body_html'] ) && 1 === preg_match( '/token=[a-f0-9]{64}/', $after[0]['body_html'] ) );
			self::assertSame( 1, $found );
			$row = $this->db->rows( 'SELECT email_verification_token_hash, email_verified_at FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $match[1] )->to_binary() ) );
			$hash_matches = hash_equals( (string) $row[0]['email_verification_token_hash'], hash( 'sha256', $match[2], true ) );
			self::probe_note( 'f3.db_plaintext_matches_stored_hash', $hash_matches );

			// F4: a third party who knows only the registration UUID burns the budget.
			$_SERVER['REMOTE_ADDR'] = '203.0.113.99';
			$burn = array();
			for ( $i = 0; $i < 10; ++$i ) {
				$burn[] = $this->rest_json( 'POST', '/uop/v1/registration-verifications', array( 'registration_id' => $match[1], 'token' => str_repeat( 'a', 64 ) ) )->get_status();
			}
			$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
			$legit = $this->rest_json( 'POST', '/uop/v1/registration-verifications', array( 'registration_id' => $match[1], 'token' => $match[2] ) )->get_status();
			$still = $this->db->rows( 'SELECT email_verified_at FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $match[1] )->to_binary() ) );
			self::probe_note( 'f4.wrong_token_statuses', $burn );
			self::probe_note( 'f4.legit_owner_status_after_burn', $legit );
			self::probe_note( 'f4.verified_after_burn', null !== $still[0]['email_verified_at'] );
			// Unknown registration id answers differently from a known one?
			$unknown = $this->rest_json( 'POST', '/uop/v1/registration-verifications', array( 'registration_id' => PublicId::generate()->to_string(), 'token' => str_repeat( 'a', 64 ) ) )->get_status();
			self::probe_note( 'f4.unknown_registration_status', $unknown );

			// F3 continued: token read from the database still verifies after the window resets.
			delete_transient( 'uop_verify_' . hash( 'sha256', $this->scope->id . ':' . $match[1] ) );
			$replay = $this->rest_json( 'POST', '/uop/v1/registration-verifications', array( 'registration_id' => $match[1], 'token' => $match[2] ) )->get_status();
			$done   = $this->db->rows( 'SELECT email_verified_at FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'registrations', $this->scope->id, PublicId::from_string( $match[1] )->to_binary() ) );
			self::probe_note( 'f3.verify_with_token_read_from_db', array( $replay, null !== $done[0]['email_verified_at'] ) );

			self::assertSame( 'accepted', $after[0]['status'] );
			self::assertTrue( $hash_matches );
			self::assertSame( 429, $legit, 'Hypothesis F4: owner locked out by id-keyed limiter.' );
			self::assertNull( $still[0]['email_verified_at'] );
			self::assertNotNull( $done[0]['email_verified_at'] );
		} finally {
			remove_filter( 'pre_wp_mail', $no_send );
			remove_filter( 'uop_guest_verification_enabled', $enabled );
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
			wp_set_current_user( 0 );
		}
	}

	/** F5: an expired, never-swept offer keeps its seat counted as occupied. */
	public function test_probe_f5_expired_offer_blocks_seat(): void {
		$s     = $this->make_fixture();
		$event = $this->make_event( $s, false );
		$this->make_routes( $s );
		$admin = new Actor( $s['admin'] );
		$now   = gmdate( 'Y-m-d H:i:s' );
		wp_set_current_user( $s['admin'] );
		$ids = array();
		foreach ( array( 'a', 'b', 'c' ) as $label ) {
			$person = PublicId::generate();
			$s['people']->create( $this->scope, $person, 'Person ' . $label, null, $now );
			$response = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $person->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Person ' . $label, 'contact' => $label . '@example.invalid' ) ) );
			self::assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$ids[ $label ] = $response->get_data()['public_id'];
		}
		$bucket = $s['seats']->create_general_bucket( $admin, $this->scope, $event, 1, $now, CorrelationId::generate() );
		$states = array();
		foreach ( $ids as $label => $id ) {
			$states[ $label ] = $this->rest_json( 'POST', '/uop/v1/registrations/' . $id . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) )->get_data()['status'] ?? null;
		}
		self::probe_note( 'f5.initial_decisions', $states );
		self::assertSame( 200, $this->rest_json( 'POST', '/uop/v1/registrations/' . $ids['a'] . '/cancel', array( 'command_id' => PublicId::generate()->to_string() ) )->get_status() );
		self::probe_note( 'f5.after_cancel_without_manual_offer', array( 'b' => $this->reg_status( $ids['b'] ), 'c' => $this->reg_status( $ids['c'] ), 'offers' => $this->tally( 'waitlist_offers' ) ) );
		$offer = $s['lifecycle']->offer_next( $admin, $this->scope, $bucket, PublicId::generate(), gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
		self::assertNotNull( $offer );
		$this->db->execute( 'UPDATE %i SET expires_at = %s WHERE organization_id = %d', array( $this->prefix . 'waitlist_offers', '2000-01-01 00:00:00', $this->scope->id ) );
		$this->db->execute( 'UPDATE %i SET expires_at = %s WHERE organization_id = %d AND status = %s', array( $this->prefix . 'capacity_claims', '2000-01-01 00:00:00', $this->scope->id, 'held' ) );
		$capacity = $this->rest_get( '/uop/v1/events/' . $event->to_string() . '/capacity' );
		$next     = $s['lifecycle']->offer_next( $admin, $this->scope, $bucket, PublicId::generate(), gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
		$accept   = 'accepted';
		try {
			$s['lifecycle']->accept_offer( $admin, $this->scope, PublicId::from_string( $offer['public_id'] ), $offer['token'], PublicId::generate(), gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
		} catch ( \Throwable $error ) {
			$accept = get_class( $error ) . ': ' . $error->getMessage();
		}
		self::probe_note( 'f5.capacity_with_expired_offer', $capacity->get_data()['buckets'][0] ?? $capacity->get_data() );
		self::probe_note( 'f5.next_offer_while_expired_hold_exists', $next );
		self::probe_note( 'f5.accept_expired_offer', $accept );
		self::probe_note( 'f5.states_blocked', array( 'b' => $this->reg_status( $ids['b'] ), 'c' => $this->reg_status( $ids['c'] ) ) );
		self::assertNull( $next );
		self::assertSame( 1, (int) ( $capacity->get_data()['buckets'][0]['occupied'] ?? -1 ) );
		$expired = $s['lifecycle']->expire_offer( $admin, $this->scope, PublicId::from_string( $offer['public_id'] ), PublicId::generate(), gmdate( 'Y-m-d H:i:s' ), CorrelationId::generate() );
		self::probe_note( 'f5.manual_expire_offer_result', $expired );
		self::assertTrue( $expired );
	}

	/** Negative controls and smaller observations for participants and delegates. */
	public function test_probe_f6_participant_and_delegate_controls(): void {
		$s      = $this->make_fixture();
		$now    = gmdate( 'Y-m-d H:i:s' );
		$admin  = new Actor( $s['admin'] );
		$doc    = $s['definitions']->create( $admin, $this->scope, 'portrait', 'Portrait permission', $now, CorrelationId::generate() );
		$s['definitions']->publish( $admin, $this->scope, $doc, 'I allow the use of my portrait in the official programme.', $now, CorrelationId::generate() );
		$event   = $this->make_event( $s, false, $doc );
		$private = $this->make_event( $s, false, null, 'private', 'zzsec_private' );
		$this->make_routes( $s );
		$adult = PublicId::generate();
		$child = PublicId::generate();
		$alien = PublicId::generate();
		$s['people']->create( $this->scope, $adult, 'Parent Person', null, $now );
		$s['people']->create( $this->scope, $child, 'Minor Child', null, $now );
		$s['people']->create( $this->scope, $alien, 'Other Person', null, $now );
		self::assertTrue( $s['people']->link( $this->scope, $adult, $s['parent'], $now ) );
		self::assertTrue( $s['people']->link( $this->scope, $alien, $s['other'], $now ) );
		$command = static fn ( PublicId $person, PublicId $target, array $extra = array() ): array => array_merge( array( 'person_id' => $person->to_string(), 'event_id' => $target->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'N', 'contact' => 'n@example.invalid', 'portrait' => true ) ), $extra );

		$out = array();
		wp_set_current_user( 0 );
		$out['anon_create']      = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $adult, $event ) )->get_status();
		$out['anon_admin_people'] = $this->rest_get( '/uop/v1/admin/people' )->get_status();

		wp_set_current_user( $s['parent'] );
		$self = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $adult, $event ) );
		self::assertSame( 201, $self->get_status(), (string) wp_json_encode( $self->get_data() ) );
		$self_id = $self->get_data()['public_id'];
		$out['self_duplicate_same_event']       = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $adult, $event ) )->get_status();
		$out['self_review_own']                 = $this->rest_json( 'POST', '/uop/v1/registrations/' . $self_id . '/transitions', array( 'command_id' => PublicId::generate()->to_string(), 'target' => 'review' ) )->get_status();
		$out['self_status_after_review_try']    = $this->reg_status( $self_id );
		$out['self_child_without_delegation']   = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $child, $event ) )->get_status();
		$out['self_view_child_person']          = $this->rest_get( '/uop/v1/people/' . $child->to_string() )->get_status();
		$out['self_admin_people']               = $this->rest_get( '/uop/v1/admin/people' )->get_status();
		$out['self_admin_registrations']        = $this->rest_get( '/uop/v1/admin/registrations' )->get_status();
		$out['self_audit']                      = $this->rest_get( '/uop/v1/audit' )->get_status();
		$out['self_capacity']                   = $this->rest_get( '/uop/v1/events/' . $event->to_string() . '/capacity' )->get_status();
		// Private (default) visibility is not enforced on the authenticated write path.
		$private_fields                         = array( 'person_id' => $adult->to_string(), 'event_id' => $private->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'N', 'contact' => 'n@example.invalid' ) );
		$out['self_register_private_event']     = $this->rest_json( 'POST', '/uop/v1/registrations', $private_fields )->get_status();

		// Delegation: registration_manage for the child, organization scope, no relationship evidence.
		$child_row = $s['people']->find( $this->scope, $child );
		$s['delegations']->grant( $this->scope, PublicId::generate(), $s['parent'], (int) $child_row['id'], 'registration_manage', 'organization', 0, null, $now );
		$out['delegate_child_without_declaration'] = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $child, $event ) )->get_status();
		$with_declaration                          = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $child, $event, array( 'representative_confirmation' => true ) ) );
		$out['delegate_child_with_declaration']    = $with_declaration->get_status();
		$out['delegate_rename_child']              = $this->rest_json( 'PATCH', '/uop/v1/people/' . $child->to_string(), array( 'display_name' => 'Renamed by parent', 'version' => (int) $child_row['version'] ) )->get_status();
		$out['child_name_after']                   = $s['people']->find( $this->scope, $child )['display_name'];
		$out['delegate_rename_self']               = $this->rest_json( 'PATCH', '/uop/v1/people/' . $adult->to_string(), array( 'display_name' => 'Renamed self', 'version' => 2 ) )->get_status();

		wp_set_current_user( $s['other'] );
		$out['other_view_foreign_registration']   = $this->rest_get( '/uop/v1/registrations/' . $self_id )->get_status();
		$out['other_cancel_foreign_registration'] = $this->rest_json( 'POST', '/uop/v1/registrations/' . $self_id . '/cancel', array( 'command_id' => PublicId::generate()->to_string() ) )->get_status();
		$out['foreign_status_after_cancel_try']   = $this->reg_status( $self_id );
		$out['other_consents_foreign']            = $this->rest_get( '/uop/v1/registrations/' . $self_id . '/consents' )->get_status();
		$out['other_register_foreign_person']     = $this->rest_json( 'POST', '/uop/v1/registrations', $command( $adult, $event ) )->get_status();
		$out['other_view_foreign_person']         = $this->rest_get( '/uop/v1/people/' . $adult->to_string() )->get_status();
		$out['oracle_existing_foreign_person']    = $this->rest_get( '/uop/v1/registrations', array( 'person_id' => $adult->to_string() ) )->get_status();
		$out['oracle_random_person']              = $this->rest_get( '/uop/v1/registrations', array( 'person_id' => PublicId::generate()->to_string() ) )->get_status();
		self::probe_note( 'f6.controls', $out );

		self::assertSame( 401, $out['anon_create'] );
		self::assertSame( 404, $out['other_view_foreign_registration'] );
		self::assertSame( 404, $out['other_cancel_foreign_registration'] );
		self::assertSame( 'submitted', $out['foreign_status_after_cancel_try'] );
		self::assertSame( 409, $out['other_register_foreign_person'] );
		self::assertSame( 409, $out['self_child_without_delegation'] );
		self::assertSame( 'submitted', $out['self_status_after_review_try'] );
		self::assertSame( 'Minor Child', $out['child_name_after'] );
	}

	/** F7: WordPress editorial roles without any UOP capability control event posts. */
	public function test_probe_f7_wp_editor_controls_event_posts(): void {
		unregister_post_type( 'uop_event' );
		\UOP\Core\EventModule::register_type();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
		$s      = $this->make_fixture();
		$event  = $this->make_event( $s, false );
		$this->make_routes( $s );
		$editor = $this->make_user( 'editor', 'editor' );
		$author = $this->make_user( 'author', 'author' );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$rows   = $this->db->rows( 'SELECT event_post_id FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'event_settings', $this->scope->id, $event->to_binary() ) );
		$post   = (int) $rows[0]['event_post_id'];
		$caps   = array(
			'editor_uop_manage_events' => user_can( $editor, 'uop_manage_events' ),
			'editor_edit_post'         => user_can( $editor, 'edit_post', $post ),
			'editor_delete_post'       => user_can( $editor, 'delete_post', $post ),
			'author_edit_post'         => user_can( $author, 'edit_post', $post ),
			'author_publish_posts'     => user_can( $author, 'publish_posts' ),
		);
		self::probe_note( 'f7.caps', $caps );
		wp_set_current_user( $s['admin'] );
		$person = PublicId::generate();
		$s['people']->create( $this->scope, $person, 'Accepted Person', null, $now );
		$reg = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $person->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'A', 'contact' => 'a@example.invalid' ) ) );
		self::assertSame( 201, $reg->get_status(), (string) wp_json_encode( $reg->get_data() ) );
		$reg_id = $reg->get_data()['public_id'];
		$bucket = $s['seats']->create_general_bucket( new Actor( $s['admin'] ), $this->scope, $event, 2, $now, CorrelationId::generate() );
		self::assertSame( 'accepted', $this->rest_json( 'POST', '/uop/v1/registrations/' . $reg_id . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) )->get_data()['status'] ?? null );
		$second = PublicId::generate();
		$s['people']->create( $this->scope, $second, 'Second Person', null, $now );
		$reg2   = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $second->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'B', 'contact' => 'b@example.invalid' ) ) );
		self::assertSame( 201, $reg2->get_status() );

		wp_set_current_user( $editor );
		$draft = new \WP_REST_Request( 'POST', '/wp/v2/uop_event/' . $post );
		$draft->set_param( 'status', 'draft' );
		$draft_status = rest_do_request( $draft )->get_status();
		wp_set_current_user( $s['admin'] );
		$third = PublicId::generate();
		$s['people']->create( $this->scope, $third, 'Third Person', null, $now );
		$after_draft = array(
			'editor_rest_set_draft'       => $draft_status,
			'post_status'                 => get_post_status( $post ),
			'admin_new_registration'      => $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $third->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'C', 'contact' => 'c@example.invalid' ) ) )->get_status(),
			'admin_allocation_of_pending' => $this->rest_json( 'POST', '/uop/v1/registrations/' . $reg2->get_data()['public_id'] . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) )->get_status(),
		);
		wp_set_current_user( $editor );
		$delete = new \WP_REST_Request( 'DELETE', '/wp/v2/uop_event/' . $post );
		$delete->set_param( 'force', true );
		$delete_status = rest_do_request( $delete )->get_status();
		wp_set_current_user( $s['admin'] );
		$after_delete = array(
			'editor_rest_force_delete'       => $delete_status,
			'post_exists'                    => null !== get_post( $post ),
			'event_settings_rows'            => $this->tally( 'event_settings' ),
			'orphan_registrations'           => $this->tally( 'registrations', 'event_post_id = ' . $post ),
			'accepted_registration_status'   => $this->reg_status( $reg_id ),
			'confirmed_claims'               => $this->tally( 'capacity_claims', "status = 'confirmed'" ),
			'admin_view_orphan_registration' => $this->rest_get( '/uop/v1/registrations/' . $reg_id )->get_status(),
			'admin_cancel_orphan'            => $this->rest_json( 'POST', '/uop/v1/registrations/' . $reg2->get_data()['public_id'] . '/cancel', array( 'command_id' => PublicId::generate()->to_string() ) )->get_status(),
		);
		self::probe_note( 'f7.after_editor_draft', $after_draft );
		self::probe_note( 'f7.after_editor_delete', $after_delete );
		self::assertFalse( $caps['editor_uop_manage_events'] );
		self::assertTrue( $caps['editor_delete_post'] );
	}

	/** F8: sensitivity ceiling on base fields and event-scoped delegation controls. */
	public function test_probe_f8_ceiling_and_delegate_scope(): void {
		$s       = $this->make_fixture();
		$event_x = $this->make_event( $s, false, null, 'public', 'zzsec_x' );
		$event_y = $this->make_event( $s, false, null, 'public', 'zzsec_y' );
		$this->make_routes( $s );
		$now    = gmdate( 'Y-m-d H:i:s' );
		$adult  = PublicId::generate();
		$child  = PublicId::generate();
		$s['people']->create( $this->scope, $adult, 'Parent Person', 'parent-f8@example.invalid', $now );
		$s['people']->create( $this->scope, $child, 'Minor Child', 'child-f8@example.invalid', $now );
		self::assertTrue( $s['people']->link( $this->scope, $adult, $s['parent'], $now ) );
		$s['assignments']->grant( $this->scope, $s['viewer'], 'viewer', 'organization', 0, 'public', $now );
		wp_set_current_user( $s['viewer'] );
		$dto = $this->rest_get( '/uop/v1/people/' . $child->to_string() );
		self::probe_note( 'f8.viewer_ceiling_public_person_dto', array( $dto->get_status(), $dto->get_data() ) );
		$list = $this->rest_get( '/uop/v1/admin/people' );
		self::probe_note( 'f8.viewer_ceiling_public_admin_people', array( $list->get_status(), $list->get_data() ) );

		$post_x    = (int) $this->db->rows( 'SELECT event_post_id FROM %i WHERE organization_id = %d AND public_id = %s', array( $this->prefix . 'event_settings', $this->scope->id, $event_x->to_binary() ) )[0]['event_post_id'];
		$child_row = $s['people']->find( $this->scope, $child );
		$s['delegations']->grant( $this->scope, PublicId::generate(), $s['parent'], (int) $child_row['id'], 'registration_manage', 'event', $post_x, null, $now );
		wp_set_current_user( $s['parent'] );
		$body = static fn ( PublicId $target ): array => array( 'person_id' => $child->to_string(), 'event_id' => $target->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Child', 'contact' => 'child-f8@example.invalid' ) );
		$out  = array();
		$out['delegate_other_event_y'] = $this->rest_json( 'POST', '/uop/v1/registrations', $body( $event_y ) )->get_status();
		$own                           = $this->rest_json( 'POST', '/uop/v1/registrations', $body( $event_x ) );
		$out['delegate_scoped_event_x'] = $own->get_status();
		$child_dto                     = $this->rest_get( '/uop/v1/people/' . $child->to_string() );
		$out['delegate_child_dto']     = array( $child_dto->get_status(), $child_dto->get_data() );
		$portal                        = $this->rest_get( '/uop/v1/me/portal' );
		$out['portal_subjects']        = array_column( $portal->get_data()['items'] ?? array(), 'display_name' );
		if ( 201 === $own->get_status() ) {
			$out['delegate_view_child_registration'] = $this->rest_get( '/uop/v1/registrations/' . $own->get_data()['public_id'] )->get_status();
			$listing                                 = $this->rest_get( '/uop/v1/registrations', array( 'person_id' => $child->to_string() ) );
			$out['delegate_list_child_registrations'] = array( $listing->get_status(), count( $listing->get_data()['items'] ?? array() ) );
		}
		self::probe_note( 'f8.delegate_scope', $out );
		self::assertSame( 409, $out['delegate_other_event_y'] );
	}

	/**
	 * F1 again, but through the production composition (ServiceContainer, all
	 * modules, Kernel) and the REST controllers the plugin itself registers.
	 * Must stay the last test: the kernel hooks remain registered afterwards.
	 */
	public function test_probe_f9_real_kernel_viewer_write_paths(): void {
		$container = new \UOP\Core\ServiceContainer();
		$modules   = new \UOP\Extension\ModuleRegistry();
		foreach ( array( \UOP\Core\FoundationModule::class, \UOP\Core\IdentityModule::class, \UOP\Core\EventModule::class, \UOP\Core\M3Module::class, \UOP\Core\M4Module::class, \UOP\Core\M5Module::class, \UOP\Core\M6Module::class ) as $module ) {
			$modules->add( new $module() );
		}
		( new \UOP\Core\Kernel( $container, $modules ) )->boot();
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();

		$admin_id  = $this->make_user( 'kadmin', 'administrator' );
		$viewer_id = $this->make_user( 'kviewer', 'uop_viewer' );
		$admin     = new Actor( $admin_id );
		$now       = gmdate( 'Y-m-d H:i:s' );
		wp_set_current_user( $admin_id );
		$definitions = $container->get( ConsentDefinitionService::class );
		$doc         = $definitions->create( $admin, $this->scope, 'portrait', 'Portrait permission', $now, CorrelationId::generate() );
		$definitions->publish( $admin, $this->scope, $doc, 'I allow the use of my portrait in the official programme.', $now, CorrelationId::generate() );
		$post = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'Kernel Probe Event', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post );
		$event = $container->get( EventService::class )->configure( $admin, $this->scope, $post, 'Europe/Berlin', $now, CorrelationId::generate() );
		$forms = $container->get( FormService::class );
		$form  = $forms->create(
			$admin,
			$this->scope,
			'zzsec_kernel',
			'Registration',
			'event',
			array(
				'schema_version' => 1,
				'fields'         => array(
					array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
					array( 'key' => 'portrait', 'type' => 'consent', 'label' => 'Portrait', 'required' => true, 'consent_definition_public_id' => $doc->to_string() ),
				),
			),
			$now,
			CorrelationId::generate()
		);
		$forms->publish( $admin, $this->scope, $form, 1, $now, CorrelationId::generate() );
		$container->get( RegistrationConfigurationService::class )->bind( $admin, $this->scope, $event, $form, $now, CorrelationId::generate() );
		$persons = $container->get( PersonService::class );
		$target  = $persons->create( $admin, $this->scope, 'Target Person', null, $now, CorrelationId::generate() );
		$victim  = $persons->create( $admin, $this->scope, 'Victim Person', null, $now, CorrelationId::generate() );
		$container->get( \UOP\Application\Identity\AssignmentService::class )->grant( $admin, $this->scope, $viewer_id, 'viewer', 'organization', 0, 'internal', $now, CorrelationId::generate() );
		$r1 = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $target->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Target', 'portrait' => true ) ) );
		self::assertSame( 201, $r1->get_status(), (string) wp_json_encode( $r1->get_data() ) );
		$r1_id  = $r1->get_data()['public_id'];
		$bucket = $container->get( CapacityAllocationService::class )->create_general_bucket( $admin, $this->scope, $event, 1, $now, CorrelationId::generate() );
		$alloc  = $this->rest_json( 'POST', '/uop/v1/registrations/' . $r1_id . '/allocation', array( 'bucket_id' => $bucket->to_string(), 'command_id' => PublicId::generate()->to_string() ) );
		self::assertSame( 'accepted', $alloc->get_data()['status'] ?? null, (string) wp_json_encode( $alloc->get_data() ) );
		$record = $this->rest_get( '/uop/v1/registrations/' . $r1_id . '/consents' )->get_data()['items'][0]['public_id'];

		wp_set_current_user( $viewer_id );
		$listing  = $this->rest_get( '/uop/v1/admin/registrations' );
		$flags    = array();
		foreach ( $listing->get_data()['items'] ?? array() as $item ) {
			$flags[] = array( 'status' => $item['status'] ?? null, 'can_review' => $item['can_review'] ?? null, 'can_cancel' => $item['can_cancel'] ?? null, 'can_allocate' => $item['can_allocate'] ?? null );
		}
		$create   = $this->rest_json( 'POST', '/uop/v1/registrations', array( 'person_id' => $victim->to_string(), 'event_id' => $event->to_string(), 'command_id' => PublicId::generate()->to_string(), 'fields' => array( 'name' => 'Forged', 'portrait' => true ) ) );
		$withdraw = $this->rest_json( 'POST', '/uop/v1/consents/' . $record . '/withdrawals', array( 'command_id' => PublicId::generate()->to_string() ) );
		$cancel   = $this->rest_json( 'POST', '/uop/v1/registrations/' . $r1_id . '/cancel', array( 'command_id' => PublicId::generate()->to_string() ) );
		$reject   = 201 === $create->get_status() ? $this->rest_json( 'POST', '/uop/v1/registrations/' . $create->get_data()['public_id'] . '/transitions', array( 'command_id' => PublicId::generate()->to_string(), 'target' => 'rejected' ) )->get_status() : null;
		$result   = array(
			'admin_list_flags_for_viewer' => $flags,
			'create_for_foreign_person'   => $create->get_status(),
			'withdraw_foreign_consent'    => $withdraw->get_status(),
			'cancel_accepted'             => $cancel->get_status(),
			'status_after_cancel'         => $this->reg_status( $r1_id ),
			'confirmed_claims'            => $this->tally( 'capacity_claims', "status = 'confirmed'" ),
			'reject_control'              => $reject,
			'audit_control'               => $this->rest_get( '/uop/v1/audit' )->get_status(),
			'export_control'              => $this->rest_json( 'POST', '/uop/v1/exports', array( 'columns' => array( 'public_id' ), 'status' => 'active', 'command_id' => PublicId::generate()->to_string() ) )->get_status(),
		);
		self::probe_note( 'f9.real_kernel_viewer', $result );
		self::assertSame( 201, $result['create_for_foreign_person'] );
		self::assertSame( 201, $result['withdraw_foreign_consent'] );
		self::assertSame( 'cancelled', $result['status_after_cancel'] );
		wp_set_current_user( 0 );
	}

	/** G1: CSRF/capability guards of the writing wp-admin entry points (production composition). */
	public function test_probe_g1_admin_csrf_guards(): void {
		$container = new \UOP\Core\ServiceContainer();
		$modules   = new \UOP\Extension\ModuleRegistry();
		foreach ( array( \UOP\Core\FoundationModule::class, \UOP\Core\IdentityModule::class, \UOP\Core\EventModule::class, \UOP\Core\M3Module::class, \UOP\Core\M4Module::class, \UOP\Core\M5Module::class, \UOP\Core\M6Module::class ) as $module ) {
			$modules->add( new $module() );
		}
		( new \UOP\Core\Kernel( $container, $modules ) )->boot();
		$admin      = $this->make_user( 'gadmin', 'administrator' );
		$subscriber = $this->make_user( 'gsub', 'subscriber' );
		$method     = $_SERVER['REQUEST_METHOD'] ?? null;
		$out        = array();
		try {
			wp_set_current_user( $admin );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$screen                    = $container->get( \UOP\Admin\M5OperationsScreen::class );
			$render                    = static function () use ( $screen ): string {
				ob_start();
				try {
					$screen->render();
				} finally {
					$html = (string) ob_get_clean();
				}
				return $html;
			};
			$_POST = array( 'uop_operation' => 'export_cleanup', 'uop_identifier' => '', '_wpnonce' => 'invalid' );
			$html  = $render();
			$out['m5_invalid_nonce_rejected']  = str_contains( $html, 'The request was rejected' );
			$out['m5_invalid_nonce_processed'] = str_contains( $html, 'expired export jobs have been processed' );
			$_POST['_wpnonce']                 = wp_create_nonce( 'uop_m5_operations' );
			$out['m5_valid_nonce_processed']   = str_contains( $render(), 'expired export jobs have been processed' );
			wp_set_current_user( $subscriber );
			$_POST['_wpnonce'] = wp_create_nonce( 'uop_m5_operations' );
			try {
				$render();
				$out['m5_subscriber_with_own_nonce'] = 'rendered';
			} catch ( \WPDieException $error ) {
				$out['m5_subscriber_with_own_nonce'] = 'wp_die: ' . $error->getMessage();
			}

			$guardian = $container->get( \UOP\Admin\M6GuardianReviewScreen::class );
			$claim    = array( 'claim_id' => PublicId::generate()->to_string(), 'decision' => 'approve', 'event_post_id' => '1', 'evidence_checked' => '1' );
			wp_set_current_user( $admin );
			$_POST    = $claim + array( '_wpnonce' => 'invalid' );
			$_REQUEST = $_POST;
			try {
				$guardian->submit();
				$out['guardian_invalid_nonce'] = 'continued';
			} catch ( \WPDieException $error ) {
				$out['guardian_invalid_nonce'] = 'wp_die';
			}
			wp_set_current_user( $subscriber );
			$_POST    = $claim + array( '_wpnonce' => wp_create_nonce( 'uop_guardian_review' ) );
			$_REQUEST = $_POST;
			try {
				$guardian->submit();
				$out['guardian_subscriber_valid_nonce'] = 'continued';
			} catch ( \WPDieException $error ) {
				$out['guardian_subscriber_valid_nonce'] = 'wp_die: ' . $error->getMessage();
			}
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			wp_set_current_user( 0 );
		}
		self::probe_note( 'g1.admin_csrf', $out );
		self::assertTrue( $out['m5_invalid_nonce_rejected'] );
		self::assertFalse( $out['m5_invalid_nonce_processed'] );
		self::assertSame( 'wp_die', $out['guardian_invalid_nonce'] );
	}
}
