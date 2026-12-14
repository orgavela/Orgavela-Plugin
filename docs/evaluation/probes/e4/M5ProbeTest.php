<?php
// E4 evaluation probe (not part of the product, never committed). Synthetic data only.
namespace UOP\Tests\Integration;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UOP\Application\Communication\{EmailMessageService, EmailTemplateCatalog, EmailTemplateRules, EmailTemplateService};
use UOP\Application\Consent\{ConsentDefinitionService, ConsentRecordService};
use UOP\Application\Event\EventService;
use UOP\Application\Export\{CsvStreamEncoder, ExportJobService, PersonExportGenerator};
use UOP\Application\Form\FormService;
use UOP\Application\Policy\{Actor, PolicyObject, PolicyService};
use UOP\Application\Privacy\{RetentionService, WordPressPrivacyAdapter};
use UOP\Application\Registration\{RegistrationConfigurationService, RegistrationFactsService, RegistrationService};
use UOP\Core\{CorrelationId, PublicId, TransactionManager};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, ConsentRecordRepository, ConsentRepository, DelegationRepository, EmailMessageRepository, EmailTemplateRepository, EventRepository, ExportJobRepository, FormRepository, Installer, OccurrenceRepository, OutboxRepository, PersonRepository, PrivacyAccountGateway, RegistrationFactsRepository, RegistrationRepository, RelationshipRepository, RetentionRepository, SchemaManifest, WpdbConnection};
use UOP\Infrastructure\Export\{ExportStorageInterface, LocalExportStorage};
use UOP\Infrastructure\Queue\EmailDeliveryWorker;

final class E4M5ProbeTest extends TestCase {
	private WpdbConnection $db;
	private OrgScope $scope;
	private string $p;
	private const NOW = '2030-04-01 00:00:00';
	private const OLD = '2020-01-01 00:00:00';

	protected function setUp(): void {
		global $wpdb;
		$this->db = new WpdbConnection( $wpdb );
		$this->p  = $wpdb->prefix . 'uop_';
		$manifest = new SchemaManifest( dirname( __DIR__, 2 ) . '/schema/manifest.json' );
		foreach ( array_keys( $manifest->tables() ) as $table ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $this->p . $table ) );
		}
		foreach ( array( 'uop_db_version', 'uop_data_version', 'uop_migration_progress_1', 'uop_migration_status', 'uop_default_organization_id' ) as $key ) {
			delete_option( $key );
		}
		Installer::runner()->run();
		$this->scope = new OrgScope( (int) get_option( 'uop_default_organization_id' ) );
	}

	private static function note( string $line ): void {
		fwrite( STDERR, "\nPROBE: " . $line . "\n" );
	}

	private function admin(): int {
		$id = wp_create_user( 'e4m5_' . bin2hex( random_bytes( 5 ) ), wp_generate_password( 24 ), 'e4m5_' . bin2hex( random_bytes( 5 ) ) . '@example.invalid' );
		self::assertIsInt( $id );
		( new \WP_User( $id ) )->set_role( 'administrator' );
		wp_set_current_user( $id );
		return $id;
	}

	/** @param callable(int,string):bool $caps */
	private function kit( callable $caps ): array {
		$people = new PersonRepository( $this->db, $this->p );
		$policy = new PolicyService( $people, new DelegationRepository( $this->db, $this->p ), new AssignmentRepository( $this->db, $this->p ), $caps );
		$tx     = new TransactionManager( $this->db, static function ( int $n ): void {}, static function ( \Throwable $e ): void {} );
		$audit  = new AuditWriter( $this->db, $this->p );
		$outbox = new OutboxRepository( $this->db, $this->p );
		$catalog = new EmailTemplateCatalog();
		$rules   = new EmailTemplateRules( $catalog );
		$templates = new EmailTemplateService( $catalog, $rules, new EmailTemplateRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox );
		$messages  = new EmailMessageRepository( $this->db, $this->p );
		$records   = new ConsentRecordRepository( $this->db, $this->p );
		$consent   = new ConsentRecordService( $records, new ConsentRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox );
		return array(
			'people' => $people, 'policy' => $policy, 'tx' => $tx, 'audit' => $audit, 'outbox' => $outbox,
			'rules' => $rules, 'templates' => $templates, 'messages' => $messages,
			'queue' => new EmailMessageService( $templates, $rules, $messages, $policy, $tx, $audit, $outbox ),
			'worker' => new EmailDeliveryWorker( $this->db, $this->p, $messages, $tx ),
			'records' => $records, 'consent' => $consent,
			'definitions' => new ConsentDefinitionService( new ConsentRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox ),
			'retention' => new RetentionService( new RetentionRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox ),
			'event' => new EventService( new EventRepository( $this->db, $this->p ), new OccurrenceRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox ),
			'form' => new FormService( new FormRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox ),
			'config' => new RegistrationConfigurationService( $this->db, $this->p, $policy, $tx, $audit, $outbox ),
			'submit' => new RegistrationService( new RegistrationRepository( $this->db, $this->p ), $policy, $tx, $audit, $outbox, new RegistrationFactsService( new RegistrationFactsRepository( $this->db, $this->p ), $policy ), $people, $consent ),
			'relations' => new RelationshipRepository( $this->db, $this->p ),
			'delegations' => new DelegationRepository( $this->db, $this->p ),
			'jobs' => new ExportJobRepository( $this->db, $this->p ),
		);
	}

	private function second_org(): OrgScope {
		$uuid = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id,name,slug,status,created_at,updated_at) VALUES (%s,%s,%s,%s,%s,%s)',
			array( $this->p . 'organizations', $uuid->to_binary(), 'Second synthetic org', 'second-' . bin2hex( random_bytes( 4 ) ), 'active', self::OLD, self::OLD )
		);
		$id = (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $this->p . 'organizations', $uuid->to_binary() ) )[0]['id'];
		self::assertNotSame( $this->scope->id, $id );
		return new OrgScope( $id );
	}

	private function person( array $kit, OrgScope $scope, string $name, ?string $email = null, string $at = self::OLD ): array {
		$uuid = PublicId::generate();
		$kit['people']->create( $scope, $uuid, $name, $email, $at );
		$row = $kit['people']->find( $scope, $uuid );
		return array( $uuid, (int) $row['id'] );
	}

	private function profile_value( OrgScope $scope, int $person, string $value, string $sensitivity = 'personal', int $subject_view = 1 ): void {
		$uuid = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id,organization_id,field_key,data_type,label,sensitivity,subject_view,status,created_at,updated_at) VALUES (%s,%d,%s,%s,%s,%s,%d,%s,%s,%s)',
			array( $this->p . 'profile_fields', $uuid->to_binary(), $scope->id, 'f_' . bin2hex( random_bytes( 4 ) ), 'text', 'Probe field ' . $sensitivity, $sensitivity, $subject_view, 'active', self::OLD, self::OLD )
		);
		$field = (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $this->p . 'profile_fields', $uuid->to_binary() ) )[0]['id'];
		$this->db->execute(
			'INSERT INTO %i (person_id,field_id,ordinal,value_string,updated_at) VALUES (%d,%d,%d,%s,%s)',
			array( $this->p . 'profile_values', $person, $field, 0, $value, self::OLD )
		);
	}

	/** @return array{0:int,1:int,2:PublicId} registration id, snapshot id, registration uuid */
	private function registration( OrgScope $scope, int $person, string $status, ?string $email, string $payload_text, string $at = self::OLD ): array {
		$uuid = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id,submission_key,organization_id,person_id,event_post_id,form_version_id,status,source,contact_email,submitted_at,created_at,updated_at) VALUES (%s,%s,%d,%d,%d,%d,%s,%s,NULLIF(%s,%s),%s,%s,%s)',
			array( $this->p . 'registrations', $uuid->to_binary(), PublicId::generate()->to_binary(), $scope->id, $person, 99, 1, $status, 'portal', $email ?? '', '', $at, $at, $at )
		);
		$reg  = (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $this->p . 'registrations', $uuid->to_binary() ) )[0]['id'];
		$snap = PublicId::generate();
		$body = wp_json_encode( array( 'fields' => array( 'notes' => $payload_text ) ), JSON_THROW_ON_ERROR );
		$this->db->execute(
			'INSERT INTO %i (public_id,registration_id,revision,form_version_id,payload_json,payload_hash,created_at) VALUES (%s,%d,%d,%d,%s,%s,%s)',
			array( $this->p . 'registration_snapshots', $snap->to_binary(), $reg, 1, 1, $body, hash( 'sha256', $body, true ), $at )
		);
		$snapshot = (int) $this->db->rows( 'SELECT id FROM %i WHERE public_id=%s', array( $this->p . 'registration_snapshots', $snap->to_binary() ) )[0]['id'];
		$this->db->execute(
			'INSERT INTO %i (registration_id,snapshot_id,field_key,data_type,sensitivity,value_string) VALUES (%d,%d,%s,%s,%s,%s)',
			array( $this->p . 'registration_values', $reg, $snapshot, 'notes', 'text', 'personal', $payload_text )
		);
		return array( $reg, $snapshot, $uuid );
	}

	private function mail_row( OrgScope $scope, ?int $registration, string $recipient, string $status = 'accepted' ): PublicId {
		$uuid = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id,organization_id,idempotency_key,registration_id,recipient,template_key,subject,body_html,body_text,status,attempts,queued_at,created_at,updated_at,template_revision,template_hash,locale) VALUES (%s,%d,%s,NULLIF(%d,0),%s,%s,%s,NULL,%s,%s,%d,%s,%s,%s,%d,%s,%s)',
			array( $this->p . 'email_messages', $uuid->to_binary(), $scope->id, random_bytes( 32 ), $registration ?? 0, $recipient, 'registration_received', 'Subject for Guardian Probe', 'Hallo Guardian Probe, Text', $status, 1, self::OLD, self::OLD, self::OLD, 0, random_bytes( 32 ), 'de_DE' )
		);
		return $uuid;
	}

	private function consent_setup( array $s, Actor $actor ): array {
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		$now       = '2030-01-02 10:00:00';
		$portrait  = $s['definitions']->create( $actor, $this->scope, 'portrait', 'Portrait release', $now, CorrelationId::generate() );
		$news      = $s['definitions']->create( $actor, $this->scope, 'newsletter', 'Newsletter permission', $now, CorrelationId::generate() );
		$v1        = $s['definitions']->publish( $actor, $this->scope, $portrait, 'I allow this portrait to be used in the programme and event media.', $now, CorrelationId::generate() );
		$s['definitions']->publish( $actor, $this->scope, $news, 'I optionally agree to receive updates about future events.', $now, CorrelationId::generate() );
		$draft = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'portrait', 'type' => 'consent', 'label' => 'Portrait consent', 'required' => true, 'consent_definition_public_id' => $portrait->to_string() ),
			array( 'key' => 'newsletter', 'type' => 'consent', 'label' => 'News consent', 'required' => false, 'consent_definition_public_id' => $news->to_string() ),
		) );
		$post = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'Probe event', 'post_status' => 'publish' ), true );
		self::assertIsInt( $post );
		$event = $s['event']->configure( $actor, $this->scope, $post, 'Europe/Berlin', $now, CorrelationId::generate() );
		$form  = $s['form']->create( $actor, $this->scope, 'probe_event', 'Probe form', 'event', $draft, $now, CorrelationId::generate() );
		$s['form']->publish( $actor, $this->scope, $form, 1, $now, CorrelationId::generate() );
		$s['config']->bind( $actor, $this->scope, $event, $form, $now, CorrelationId::generate() );
		return array( $event, $portrait, $v1, $now );
	}

	// ---------------------------------------------------------------- consent

	public function test_probe_new_consent_version_leaves_published_form_pinned_to_old_text(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		[ $event, $portrait, $v1, $now ] = $this->consent_setup( $s, $actor );
		[ $p1 ] = $this->person( $s, $this->scope, 'First attendee', null, $now );
		$r1 = $s['submit']->submit( $actor, $this->scope, $p1, $event, null, PublicId::generate(), array( 'name' => 'A', 'portrait' => true ), $now, CorrelationId::generate() );
		$v2 = $s['definitions']->publish( $actor, $this->scope, $portrait, 'Completely new and broader portrait wording, including social media usage.', $now, CorrelationId::generate() );
		[ $p2 ] = $this->person( $s, $this->scope, 'Second attendee', null, $now );
		$r2 = $s['submit']->submit( $actor, $this->scope, $p2, $event, null, PublicId::generate(), array( 'name' => 'B', 'portrait' => true ), $now, CorrelationId::generate() );
		$rows = $this->db->rows( 'SELECT c.decision, v.version, v.public_id FROM %i c INNER JOIN %i v ON v.id=c.definition_version_id ORDER BY c.id', array( $this->p . 'consent_records', $this->p . 'consent_versions' ) );
		self::assertCount( 2, $rows );
		self::assertSame( array( 1, 1 ), array_map( static fn ( array $r ): int => (int) $r['version'], $rows ), 'Second submission after publishing v2 still records v1 because the form pin did not move.' );
		$current = $this->db->rows( 'SELECT v.version FROM %i d INNER JOIN %i v ON v.id=d.current_version_id WHERE d.public_id=%s', array( $this->p . 'consent_definitions', $this->p . 'consent_versions', $portrait->to_binary() ) );
		self::assertSame( 2, (int) $current[0]['version'] );
		// Old text stays referenceable with its hash.
		self::assertSame( 1, (int) ( new ConsentRepository( $this->db, $this->p ) )->version( $this->scope, $v1 )['version'] );
		self::assertNotSame( $v1->to_string(), $v2->to_string() );
		self::note( 'consent: after publishing v2 a registration through the unchanged form still stored version=' . $rows[1]['version'] . ' (definition current=2)' );
	}

	public function test_probe_withdrawal_only_documents_and_negative_paths(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		[ $event, $portrait, $v1, $now ] = $this->consent_setup( $s, $actor );
		[ $p1 ] = $this->person( $s, $this->scope, 'Withdrawing attendee', null, $now );
		$reg  = $s['submit']->submit( $actor, $this->scope, $p1, $event, null, PublicId::generate(), array( 'name' => 'A', 'portrait' => true, 'newsletter' => false ), $now, CorrelationId::generate() );
		$recs = $this->db->rows( 'SELECT public_id, decision FROM %i ORDER BY id', array( $this->p . 'consent_records' ) );
		self::assertSame( array( 'granted', 'denied' ), array_column( $recs, 'decision' ) );
		$granted = PublicId::from_binary( $recs[0]['public_id'] );
		$denied  = PublicId::from_binary( $recs[1]['public_id'] );
		$before  = $this->db->rows( 'SELECT status, version FROM %i WHERE public_id=%s', array( $this->p . 'registrations', $reg->to_binary() ) )[0];
		// negative: unrelated authenticated user, anonymous actor, other real organization, denied record.
		$other_org = $this->second_org();
		foreach ( array(
			array( new Actor( 999999 ), $this->scope, $granted ),
			array( new Actor( 0 ), $this->scope, $granted ),
			array( $actor, $other_org, $granted ),
			array( $actor, $this->scope, $denied ),
		) as $i => [ $a, $sc, $rec ] ) {
			try {
				$s['consent']->withdraw( $a, $sc, $rec, PublicId::generate(), $now, CorrelationId::generate() );
				self::fail( 'Negative withdrawal case ' . $i . ' succeeded.' );
			} catch ( RuntimeException ) {
				self::assertTrue( true );
			}
		}
		self::assertCount( 2, $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'consent_records' ) ) );
		$w = PublicId::generate();
		$s['consent']->withdraw( $actor, $this->scope, $granted, $w, $now, CorrelationId::generate() );
		// withdrawing the withdrawal record itself is rejected.
		try {
			$s['consent']->withdraw( $actor, $this->scope, $w, PublicId::generate(), $now, CorrelationId::generate() );
			self::fail( 'A withdrawal record was withdrawn.' );
		} catch ( RuntimeException ) {
			self::assertTrue( true );
		}
		$after = $this->db->rows( 'SELECT status, version FROM %i WHERE public_id=%s', array( $this->p . 'registrations', $reg->to_binary() ) )[0];
		self::assertSame( $before, $after, 'Withdrawing a REQUIRED consent does not touch the registration.' );
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'email_messages' ) ), 'No consent_withdrawn mail is queued.' );
		$orig = $this->db->rows( 'SELECT decision FROM %i WHERE public_id=%s', array( $this->p . 'consent_records', $granted->to_binary() ) )[0];
		self::assertSame( 'granted', $orig['decision'] );
		self::note( 'withdrawal: required consent withdrawn, registration stays status=' . $after['status'] . ', email_messages=0, original record still granted' );
	}

	public function test_probe_consent_evidence_has_no_database_level_immutability(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		[ $event, $portrait, $v1, $now ] = $this->consent_setup( $s, $actor );
		[ $p1 ] = $this->person( $s, $this->scope, 'Tamper attendee', null, $now );
		$s['submit']->submit( $actor, $this->scope, $p1, $event, null, PublicId::generate(), array( 'name' => 'A', 'portrait' => true ), $now, CorrelationId::generate() );
		global $wpdb;
		$triggers = $wpdb->get_results( 'SHOW TRIGGERS', ARRAY_A );
		self::assertSame( array(), $triggers, 'No database triggers protect append-only tables.' );
		$rec = $this->db->rows( 'SELECT id, public_id FROM %i LIMIT 1', array( $this->p . 'consent_records' ) )[0];
		self::assertSame( 1, $this->db->execute( "UPDATE %i SET decision='denied' WHERE id=%d", array( $this->p . 'consent_records', (int) $rec['id'] ) ) );
		$read = $s['records']->find( $this->scope, PublicId::from_binary( $rec['public_id'] ) );
		self::assertSame( 'denied', $read['decision'], 'A direct SQL change of a consent record is not detected (no hash on records).' );
		// Version text, in contrast, is hash-protected on read.
		$this->db->execute( "UPDATE %i SET content=CONCAT(content,' tampered') WHERE public_id=%s", array( $this->p . 'consent_versions', $v1->to_binary() ) );
		try {
			( new ConsentRepository( $this->db, $this->p ) )->version( $this->scope, $v1 );
			self::fail( 'Tampered consent text was served.' );
		} catch ( RuntimeException $e ) {
			self::assertStringContainsString( 'integrity', $e->getMessage() );
		}
		self::assertSame( 1, $this->db->execute( "UPDATE %i SET action='x.rewritten' WHERE id=(SELECT MIN(id) FROM (SELECT id FROM %i) t)", array( $this->p . 'audit_log', $this->p . 'audit_log' ) ) );
		self::note( 'immutability: SHOW TRIGGERS=0; direct UPDATE of consent_records and audit_log succeeds undetected; consent_versions.content tamper is detected by hash' );
	}

	// ------------------------------------------------------------------- mail

	public function test_probe_mail_header_and_html_injection(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		$now   = '2030-01-03 11:00:00';
		$ok    = array( 'participant_name' => 'Pat', 'event_title' => 'Event' );
		$cases = array(
			'recipient crlf'      => array( "pat@example.invalid\r\nBcc: other@example.invalid", 'registration_received', $ok ),
			'recipient list'      => array( 'pat@example.invalid, other@example.invalid', 'registration_received', $ok ),
			'recipient named'     => array( 'Pat <pat@example.invalid>', 'registration_received', $ok ),
			'subject crlf'        => array( 'pat@example.invalid', 'registration_received', array( 'participant_name' => 'Pat', 'event_title' => "X\r\nBcc: other@example.invalid" ) ),
			'subject lf'          => array( 'pat@example.invalid', 'registration_received', array( 'participant_name' => 'Pat', 'event_title' => "X\nBcc: other@example.invalid" ) ),
			'js url'              => array( 'pat@example.invalid', 'email_verification', array( 'participant_name' => 'P', 'event_title' => 'E', 'action_url' => 'javascript:alert(1)', 'expires_at' => 'x' ) ),
			'http url'            => array( 'pat@example.invalid', 'email_verification', array( 'participant_name' => 'P', 'event_title' => 'E', 'action_url' => 'http://example.invalid/a', 'expires_at' => 'x' ) ),
			'unknown variable'    => array( 'pat@example.invalid', 'registration_received', $ok + array( 'action_url' => 'https://example.invalid/' ) ),
			'missing variable'    => array( 'pat@example.invalid', 'registration_received', array( 'participant_name' => 'Pat' ) ),
			'unknown template'    => array( 'pat@example.invalid', 'free_text_newsletter', $ok ),
		);
		foreach ( $cases as $label => [ $recipient, $template, $vars ] ) {
			try {
				$s['queue']->queue( $actor, $this->scope, PublicId::generate(), $recipient, $template, 'de_DE', $vars, null, $now, CorrelationId::generate() );
				self::fail( 'Mail injection case accepted: ' . $label );
			} catch ( InvalidArgumentException ) {
				self::assertTrue( true );
			}
		}
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'email_messages' ) ) );
		// positive: hostile values are neutralised in HTML, the attribute cannot be broken out of.
		$mail = $s['queue']->queue( $actor, $this->scope, PublicId::generate(), 'pat@example.invalid', 'email_verification', 'de_DE', array( 'participant_name' => '<script>alert(1)</script>', 'event_title' => '<img src=x onerror=alert(1)>', 'action_url' => 'https://example.invalid/v?a=1&b="onmouseover="x', 'expires_at' => 'soon' ), null, $now, CorrelationId::generate() );
		$row  = $this->db->rows( 'SELECT subject, body_html, body_text FROM %i WHERE public_id=%s', array( $this->p . 'email_messages', $mail->to_binary() ) )[0];
		self::assertStringNotContainsString( '<script', $row['body_html'] );
		self::assertStringNotContainsString( '<img', $row['body_html'] );
		self::assertSame( 1, preg_match( '/<a href="([^"]*)">/', $row['body_html'], $m ) );
		self::assertStringNotContainsString( 'onmouseover="', $row['body_html'] );
		self::note( 'mail html: href rendered as ' . $m[1] );
		self::note( 'mail subject with markup value stored verbatim: ' . $row['subject'] );
		// template overrides
		$bad = array(
			'script'            => array( 'S {{event_title}}', 'T {{participant_name}}', '<p>{{participant_name}}</p><script>alert(1)</script>' ),
			'img onerror'       => array( 'S', 'T', '<p><img src=x onerror=alert(1)></p>' ),
			'foreign link'      => array( 'S', 'T', '<p><a href="https://example.org/phish">x</a></p>' ),
			'handler attribute' => array( 'S', 'T', '<p onclick="x()">x</p>' ),
			'style attribute'   => array( 'S', 'T', '<p style="background:url(https://example.org/t.gif)">x</p>' ),
			'unquoted href'     => array( 'S', 'T', '<p><a href=https://example.org/x>x</a></p>' ),
			'subject newline'   => array( "S\nBcc: other@example.invalid", 'T', null ),
			'unknown variable'  => array( 'S {{secret}}', 'T', null ),
			'action in subject' => array( 'S {{action_url}}', 'T', null ),
			'half placeholder'  => array( 'S {{event_title', 'T', null ),
		);
		foreach ( $bad as $label => [ $subject, $text, $html ] ) {
			try {
				$s['templates']->save( $actor, $this->scope, 'email_verification', 'de_DE', 0, $subject, $text, $html, $now, CorrelationId::generate() );
				self::fail( 'Unsafe template accepted: ' . $label );
			} catch ( InvalidArgumentException ) {
				self::assertTrue( true );
			}
		}
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'email_templates' ) ) );
		$saved = $s['templates']->save( $actor, $this->scope, 'email_verification', 'de_DE', 0, 'Bitte {{event_title}}', 'Text {{action_url}}', '<p><a href="{{action_url}}">ok</a></p>', $now, CorrelationId::generate() );
		self::assertSame( 1, $saved['revision'] );
		// stale revision and a different, real organization
		try {
			$s['templates']->save( $actor, $this->scope, 'email_verification', 'de_DE', 0, 'Other {{event_title}}', 'Text', null, $now, CorrelationId::generate() );
			self::fail( 'Stale revision accepted.' );
		} catch ( RuntimeException ) {
			self::assertTrue( true );
		}
		$other = $this->second_org();
		self::assertSame( 'builtin', $s['templates']->get( $actor, $other, 'email_verification', 'de_DE' )['source'], 'Override of org A is not visible in org B.' );
		self::assertSame( 'override', $s['templates']->get( $actor, $this->scope, 'email_verification', 'de_DE' )['source'] );
	}

	public function test_probe_mail_failures_are_never_retried_automatically(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		$now   = '2030-01-03 11:00:00';
		$mail  = $s['queue']->queue( $actor, $this->scope, PublicId::generate(), 'pat@example.invalid', 'registration_received', 'de_DE', array( 'participant_name' => 'Pat', 'event_title' => 'X' ), null, $now, CorrelationId::generate() );
		$seen  = array();
		$fail  = static function ( $pre, array $atts ) use ( &$seen ) {
			$seen[] = $atts;
			return false;
		};
		add_filter( 'pre_wp_mail', $fail, 10, 2 );
		try {
			$s['worker']->deliver( $this->scope->id, $mail->to_string() );
			$state = $this->db->rows( 'SELECT status, attempts, last_error_code FROM %i WHERE public_id=%s', array( $this->p . 'email_messages', $mail->to_binary() ) )[0];
			self::assertSame( 'failed', $state['status'] );
			self::assertSame( array(), $s['messages']->pending( $this->scope ), 'The recovery sweep only sees queued rows: a failed mail is not retried on its own.' );
			$s['worker']->sweep();
			$s['worker']->deliver( $this->scope->id, $mail->to_string() );
			self::assertCount( 1, $seen, 'No automatic second attempt.' );
			for ( $i = 0; $i < 4; $i++ ) {
				self::assertTrue( $s['queue']->retry_failed( $actor, $this->scope, $mail, CorrelationId::generate() ) );
				$s['worker']->deliver( $this->scope->id, $mail->to_string() );
			}
			self::assertCount( 5, $seen );
			self::assertFalse( $s['queue']->retry_failed( $actor, $this->scope, $mail, CorrelationId::generate() ), 'After five attempts the mail is terminally failed.' );
		} finally {
			remove_filter( 'pre_wp_mail', $fail, 10 );
		}
		self::assertSame( 'pat@example.invalid', $seen[0]['to'] );
		self::assertSame( array( 'Content-Type: text/html; charset=UTF-8' ), $seen[0]['headers'] );
		self::assertStringContainsString( '<p>', $seen[0]['message'] );
		self::note( 'mail: HTML-only body sent, text alternative unused; headers=' . wp_json_encode( $seen[0]['headers'] ) );
		// thrown transport exception is a failure, not a crash.
		$mail2 = $s['queue']->queue( $actor, $this->scope, PublicId::generate(), 'pat@example.invalid', 'registration_received', 'de_DE', array( 'participant_name' => 'Pat', 'event_title' => 'Y' ), null, $now, CorrelationId::generate() );
		$throw = static function (): void {
			throw new \RuntimeException( 'transport exploded' );
		};
		add_filter( 'pre_wp_mail', $throw, 10 );
		try {
			$s['worker']->deliver( $this->scope->id, $mail2->to_string() );
		} finally {
			remove_filter( 'pre_wp_mail', $throw, 10 );
		}
		self::assertSame( 'failed', $this->db->rows( 'SELECT status FROM %i WHERE public_id=%s', array( $this->p . 'email_messages', $mail2->to_binary() ) )[0]['status'] );
		// a crash between claim and completion leaves a row nobody can move.
		$mail3 = $s['queue']->queue( $actor, $this->scope, PublicId::generate(), 'pat@example.invalid', 'registration_received', 'de_DE', array( 'participant_name' => 'Pat', 'event_title' => 'Z' ), null, $now, CorrelationId::generate() );
		self::assertNotNull( $s['tx']->run( fn () => $s['messages']->claim( $this->scope, $mail3 ) ) );
		self::assertSame( array(), $s['messages']->pending( $this->scope ) );
		self::assertFalse( $s['queue']->retry_failed( $actor, $this->scope, $mail3, CorrelationId::generate() ) );
		self::assertSame( 'sending', $this->db->rows( 'SELECT status FROM %i WHERE public_id=%s', array( $this->p . 'email_messages', $mail3->to_binary() ) )[0]['status'] );
		self::note( 'mail: stuck sending row has no service-level resolution path (retry_failed=false, sweep ignores it)' );
	}

	// ---------------------------------------------------------------- privacy

	public function test_probe_privacy_guardian_child_isolation_and_erasure_residue(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$email = 'guardian_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid';
		$user  = wp_create_user( 'guardian_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), $email );
		self::assertIsInt( $user );
		[ $g_uuid, $g ] = $this->person( $s, $this->scope, 'Guardian Probe', $email );
		self::assertTrue( $s['people']->link( $this->scope, $g_uuid, $user, self::OLD ) );
		[ $c_uuid, $c ] = $this->person( $s, $this->scope, 'Child Probe', null );
		$this->profile_value( $this->scope, $g, 'guardian private value' );
		$this->profile_value( $this->scope, $c, 'child allergy value', 'medical' );
		$rel = PublicId::generate();
		$s['relations']->create( $this->scope, $rel, $g, $c, 'guardian_of', self::OLD );
		$grant = PublicId::generate();
		$s['delegations']->grant( $this->scope, $grant, $user, $c, 'registration_manage', 'organization', 0, (int) $s['relations']->find( $this->scope, $rel )['id'], self::OLD );
		[ $g_reg ] = $this->registration( $this->scope, $g, 'accepted', $email, 'guardian answers' );
		$this->registration( $this->scope, $c, 'accepted', null, 'child answers' );
		$this->mail_row( $this->scope, $g_reg, $email );
		$gateway = new PrivacyAccountGateway( $this->db, $this->p );
		$adapter = new WordPressPrivacyAdapter( $gateway, $s['tx'], $s['audit'], $s['outbox'] );
		self::assertSame( 'resolved', $gateway->resolve( $email )['status'] );
		$export = $adapter->export( $email, 1 );
		self::assertIsArray( $export );
		$flat = wp_json_encode( $export );
		self::assertStringContainsString( 'guardian private value', $flat );
		self::assertStringContainsString( 'guardian answers', $flat );
		self::assertStringNotContainsString( 'child allergy value', $flat );
		self::assertStringNotContainsString( 'child answers', $flat );
		self::assertStringNotContainsString( $c_uuid->to_string(), $flat );
		self::assertStringNotContainsString( 'Child Probe', $flat );
		// negative: caller without the WordPress privacy capability.
		$sub = wp_create_user( 'sub_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'sub_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		wp_set_current_user( $sub );
		self::assertInstanceOf( \WP_Error::class, $adapter->export( $email, 1 ) );
		$denied = $adapter->erase( $email, 1 );
		self::assertFalse( $denied['items_removed'] );
		self::assertSame( 'Guardian Probe', $s['people']->find( $this->scope, $g_uuid )['display_name'] );
		wp_set_current_user( $admin );
		$result = $adapter->erase( $email, 1 );
		self::assertTrue( $result['items_removed'] );
		self::assertTrue( $result['items_retained'] );
		$person = $this->db->rows( 'SELECT display_name, primary_email, wp_user_id, status FROM %i WHERE id=%d', array( $this->p . 'persons', $g ) )[0];
		self::assertSame( 'Erased person', $person['display_name'] );
		self::assertNull( $person['primary_email'] );
		// child untouched
		self::assertSame( 'Child Probe', $s['people']->find( $this->scope, $c_uuid )['display_name'] );
		self::assertCount( 1, $this->db->rows( 'SELECT id FROM %i WHERE person_id=%d', array( $this->p . 'profile_values', $c ) ) );
		// residue of the erased subject
		$residue = array(
			'person.wp_user_id still linked'      => (int) $person['wp_user_id'] === $user,
			'person.status'                       => $person['status'],
			'registrations.contact_email'         => $this->db->rows( 'SELECT contact_email FROM %i WHERE id=%d', array( $this->p . 'registrations', $g_reg ) )[0]['contact_email'],
			'snapshot payload kept'               => null !== $this->db->rows( 'SELECT payload_json FROM %i WHERE registration_id=%d', array( $this->p . 'registration_snapshots', $g_reg ) )[0]['payload_json'],
			'registration_values kept'            => count( $this->db->rows( 'SELECT id FROM %i WHERE registration_id=%d', array( $this->p . 'registration_values', $g_reg ) ) ),
			'email_messages recipient'            => $this->db->rows( 'SELECT recipient, subject, body_text FROM %i WHERE registration_id=%d', array( $this->p . 'email_messages', $g_reg ) )[0],
			'delegation status'                   => $this->db->rows( 'SELECT status, actor_user_id FROM %i WHERE public_id=%s', array( $this->p . 'delegations', $grant->to_binary() ) )[0],
			'relationship status'                 => $this->db->rows( 'SELECT status FROM %i WHERE public_id=%s', array( $this->p . 'relationships', $rel->to_binary() ) )[0]['status'],
			'audit'                               => $this->db->rows( "SELECT actor_user_id, object_type, subject_person_id, data_json FROM %i WHERE action='person.privacy_profile_redacted'", array( $this->p . 'audit_log' ) ),
			'outbox'                              => $this->db->rows( "SELECT aggregate_type, payload_json FROM %i WHERE event_name='person.privacy_profile_redacted'", array( $this->p . 'domain_events' ) ),
		);
		self::assertSame( $email, $residue['registrations.contact_email'] );
		self::assertSame( $email, $residue['email_messages recipient']['recipient'] );
		self::assertSame( 'active', $residue['delegation status']['status'] );
		self::assertNull( $residue['audit'][0]['actor_user_id'], 'The administrator who ran the erasure is not recorded.' );
		self::note( 'erasure residue: ' . wp_json_encode( $residue ) );
		self::note( 'erasure result messages: ' . wp_json_encode( $result['messages'] ) );
		self::note( 'resolve after erasure: ' . $gateway->resolve( $email )['status'] );
	}

	public function test_probe_privacy_export_spans_organizations_and_shows_internal_keys_and_hidden_fields(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$email = 'multi_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid';
		$user  = wp_create_user( 'multi_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), $email );
		[ $a_uuid, $a ] = $this->person( $s, $this->scope, 'Org A identity', $email );
		self::assertTrue( $s['people']->link( $this->scope, $a_uuid, $user, self::OLD ) );
		$other          = $this->second_org();
		[ $b_uuid, $b ] = $this->person( $s, $other, 'Org B identity', $email );
		self::assertTrue( $s['people']->link( $other, $b_uuid, $user, self::OLD ) );
		$this->profile_value( $this->scope, $a, 'staff-only assessment text', 'medical', 0 );
		$gateway = new PrivacyAccountGateway( $this->db, $this->p );
		$adapter = new WordPressPrivacyAdapter( $gateway, $s['tx'], $s['audit'], $s['outbox'] );
		$export  = $adapter->export( $email, 1 );
		self::assertIsArray( $export );
		$flat = wp_json_encode( $export );
		self::assertStringContainsString( 'Org A identity', $flat );
		self::assertStringContainsString( 'Org B identity', $flat, 'One request returns the data of every organization on the site.' );
		self::assertStringContainsString( 'staff-only assessment text', $flat, 'A field with subject_view=0 is released to the subject export.' );
		$orgs = array();
		$ids  = array();
		foreach ( $export['data'] as $item ) {
			foreach ( $item['data'] as $datum ) {
				if ( 'Organization' === $datum['name'] ) {
					$orgs[] = $datum['value'];
				}
			}
			if ( 'uop-profile' === $item['group_id'] ) {
				$ids[] = $item['item_id'];
			}
		}
		sort( $orgs );
		self::assertSame( array( (string) $this->scope->id, (string) $other->id ), $orgs );
		self::assertMatchesRegularExpression( '/^[0-9]+$/', $ids[0] );
		self::note( 'privacy export: organization values=' . wp_json_encode( $orgs ) . ' profile item_id=' . $ids[0] );
		// erasure also spans both organizations in one request
		$erase = $adapter->erase( $email, 1 );
		self::assertTrue( $erase['items_removed'] );
		self::assertSame( 'Erased person', $s['people']->find( $other, $b_uuid )['display_name'] );
	}

	// -------------------------------------------------------------- retention

	public function test_probe_retention_has_no_defaults_and_only_three_fixed_classes(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'retention_rules' ) ), 'A fresh installation ships no retention period.' );
		foreach ( array(
			array( 'medical', 'event.end', 'erase' ),
			array( 'email_messages', 'email.accepted', 'erase' ),
			array( 'audit_log', 'audit.created', 'erase' ),
			array( 'consent_records', 'consent.decided', 'erase' ),
			array( 'registration_snapshots', 'event.end', 'anonymize' ),
			array( 'registration_snapshots', 'registration.submitted', 'erase' ),
			array( 'persons', 'person.created', 'erase' ),
		) as [ $class, $trigger, $action ] ) {
			try {
				$s['retention']->create_rule( $actor, $this->scope, 'r_' . bin2hex( random_bytes( 3 ) ), $class, $trigger, 30, $action, true, self::NOW, CorrelationId::generate() );
				self::fail( "Rule $class/$trigger/$action accepted." );
			} catch ( InvalidArgumentException ) {
				self::assertTrue( true );
			}
		}
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'retention_rules' ) ) );
	}

	public function test_probe_retention_never_reaches_people_with_an_accepted_registration(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		[ , $attended ]  = $this->person( $s, $this->scope, 'Attended ten years ago', 'attended@example.invalid' );
		[ , $cancelled ] = $this->person( $s, $this->scope, 'Cancelled ten years ago', 'cancelled@example.invalid' );
		$this->profile_value( $this->scope, $attended, 'attended medical value', 'medical' );
		$this->profile_value( $this->scope, $cancelled, 'cancelled medical value', 'medical' );
		[ $a_reg, $a_snap ] = $this->registration( $this->scope, $attended, 'accepted', 'attended@example.invalid', 'attended answers' );
		[ $c_reg, $c_snap ] = $this->registration( $this->scope, $cancelled, 'cancelled', 'cancelled@example.invalid', 'cancelled answers' );
		$this->mail_row( $this->scope, $c_reg, 'cancelled@example.invalid' );
		$s['retention']->create_rule( $actor, $this->scope, 'snap', 'registration_snapshots', 'registration.submitted', 30, 'anonymize', true, self::NOW, CorrelationId::generate() );
		$s['retention']->create_rule( $actor, $this->scope, 'vals', 'profile_values', 'person.created', 30, 'erase', true, self::NOW, CorrelationId::generate() );
		$s['retention']->create_rule( $actor, $this->scope, 'arch', 'persons', 'person.created', 30, 'archive', true, self::NOW, CorrelationId::generate() );
		$out = array();
		foreach ( array( 'snap', 'vals', 'arch' ) as $rule ) {
			$dry          = $s['retention']->dry_run( $actor, $this->scope, $rule, 0, self::NOW );
			$run          = $s['retention']->run_batch( $actor, $this->scope, $rule, 0, self::NOW, CorrelationId::generate() );
			$out[ $rule ] = array( 'dry_eligible' => $dry['eligible'], 'dry_held' => $dry['held'], 'changed' => $run['changed'] );
			self::assertSame( $dry['eligible'], $run['changed'] );
			foreach ( $dry['sample'] as $sample ) {
				self::assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $sample );
			}
		}
		self::note( 'retention over ten-year-old data: ' . wp_json_encode( $out ) );
		// The person who actually attended keeps everything, forever.
		self::assertNotNull( $this->db->rows( 'SELECT payload_json FROM %i WHERE id=%d', array( $this->p . 'registration_snapshots', $a_snap ) )[0]['payload_json'] );
		self::assertCount( 1, $this->db->rows( 'SELECT id FROM %i WHERE person_id=%d', array( $this->p . 'profile_values', $attended ) ) );
		self::assertSame( 'active', $this->db->rows( 'SELECT status FROM %i WHERE id=%d', array( $this->p . 'persons', $attended ) )[0]['status'] );
		// The cancelled one is processed ...
		self::assertNull( $this->db->rows( 'SELECT payload_json FROM %i WHERE id=%d', array( $this->p . 'registration_snapshots', $c_snap ) )[0]['payload_json'] );
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i WHERE person_id=%d', array( $this->p . 'profile_values', $cancelled ) ) );
		$archived = $this->db->rows( 'SELECT status, display_name, primary_email FROM %i WHERE id=%d', array( $this->p . 'persons', $cancelled ) )[0];
		self::assertSame( 'archived', $archived['status'] );
		// ... but "anonymize" leaves direct identifiers next to the redacted snapshot.
		self::assertSame( 'cancelled@example.invalid', $this->db->rows( 'SELECT contact_email FROM %i WHERE id=%d', array( $this->p . 'registrations', $c_reg ) )[0]['contact_email'] );
		$mail = $this->db->rows( 'SELECT recipient, body_text FROM %i WHERE registration_id=%d', array( $this->p . 'email_messages', $c_reg ) )[0];
		self::assertSame( 'cancelled@example.invalid', $mail['recipient'] );
		self::note( 'after anonymize+archive: person=' . wp_json_encode( $archived ) . ' mail=' . wp_json_encode( $mail ) );
		$audit = $this->db->rows( "SELECT data_json FROM %i WHERE action='privacy.retention_executed'", array( $this->p . 'audit_log' ) );
		self::assertCount( 3, $audit );
		foreach ( $audit as $row ) {
			self::assertSame( '{"reason_code":"retention"}', $row['data_json'] );
		}
		$events = $this->db->rows( "SELECT payload_json FROM %i WHERE event_name='privacy.retention_executed'", array( $this->p . 'domain_events' ) );
		foreach ( $events as $row ) {
			self::assertStringNotContainsString( 'cancelled', $row['payload_json'] );
		}
	}

	public function test_probe_retention_and_policy_respect_a_second_real_organization(): void {
		$admin   = $this->admin();
		$root    = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$other   = $this->second_org();
		[ , $a ] = $this->person( $root, $this->scope, 'Org A old person' );
		[ , $b ] = $this->person( $root, $other, 'Org B old person' );
		$this->profile_value( $this->scope, $a, 'a value' );
		$this->profile_value( $other, $b, 'b value' );
		// An organization manager of A only (no site-wide settings capability).
		$manager = wp_create_user( 'orgmgr_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'orgmgr_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $manager );
		( new AssignmentRepository( $this->db, $this->p ) )->grant( $this->scope, $manager, 'org_manager', 'organization', 0, 'medical', self::OLD );
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $manager && 'uop_manage_settings' !== $c );
		$actor = new Actor( $manager );
		$s['retention']->create_rule( $actor, $this->scope, 'vals', 'profile_values', 'person.created', 30, 'erase', true, self::NOW, CorrelationId::generate() );
		$denied = array(
			'retention.create_rule' => fn () => $s['retention']->create_rule( $actor, $other, 'vals', 'profile_values', 'person.created', 30, 'erase', true, self::NOW, CorrelationId::generate() ),
			'retention.dry_run'     => fn () => $s['retention']->dry_run( $actor, $other, 'vals', 0, self::NOW ),
			'retention.run_batch'   => fn () => $s['retention']->run_batch( $actor, $other, 'vals', 0, self::NOW, CorrelationId::generate() ),
			'consent.create'        => fn () => $s['definitions']->create( $actor, $other, 'k', 'Title', self::NOW, CorrelationId::generate() ),
			'mail.queue'            => fn () => $s['queue']->queue( $actor, $other, PublicId::generate(), 'pat@example.invalid', 'registration_received', 'de_DE', array( 'participant_name' => 'P', 'event_title' => 'E' ), null, self::NOW, CorrelationId::generate() ),
			'template.get'          => fn () => $s['templates']->get( $actor, $other, 'registration_received', 'de_DE' ),
			'template.save'         => fn () => $s['templates']->save( $actor, $other, 'registration_received', 'de_DE', 0, 'S {{event_title}}', 'T', null, self::NOW, CorrelationId::generate() ),
		);
		foreach ( $denied as $label => $call ) {
			try {
				$call();
				self::fail( 'Org-A manager acted in org B: ' . $label );
			} catch ( RuntimeException ) {
				self::assertTrue( true );
			}
		}
		$run = $s['retention']->run_batch( $actor, $this->scope, 'vals', 0, self::NOW, CorrelationId::generate() );
		self::assertSame( 1, $run['changed'] );
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i WHERE person_id=%d', array( $this->p . 'profile_values', $a ) ) );
		self::assertCount( 1, $this->db->rows( 'SELECT id FROM %i WHERE person_id=%d', array( $this->p . 'profile_values', $b ) ), 'Org B data must survive a retention run of org A.' );
		// Observation (M2 policy, relied on by every M5 service): the settings capability is not organization-bound.
		$site_admin = new Actor( $admin );
		$uuid       = $root['definitions']->create( $site_admin, $other, 'site_admin_key', 'Created by site admin in org B', self::NOW, CorrelationId::generate() );
		self::assertCount( 1, $this->db->rows( 'SELECT id FROM %i WHERE organization_id=%d AND public_id=%s', array( $this->p . 'consent_definitions', $other->id, $uuid->to_binary() ) ) );
		self::note( 'policy: holder of uop_manage_settings may act in any organization scope handed to the service (no assignment needed)' );
	}

	// ----------------------------------------------------------------- export

	private function export_service( array $kit, ExportStorageInterface $storage ): ExportJobService {
		return new ExportJobService( $kit['jobs'], new PersonExportGenerator( $kit['people'], $kit['policy'] ), $storage, $kit['policy'], $kit['tx'], $kit['audit'], $kit['outbox'] );
	}

	private function bulk_people( OrgScope $scope, int $count ): void {
		global $wpdb;
		$table = $this->p . 'persons';
		for ( $done = 0; $done < $count; ) {
			$values = array();
			for ( $i = 0; $i < 500 && $done < $count; $i++, $done++ ) {
				$values[] = sprintf( "(x'%s',%d,'Bulk person %05d','active','%s','%s')", bin2hex( PublicId::generate()->to_binary() ), $scope->id, $done, self::OLD, self::OLD );
			}
			$ok = $wpdb->query( "INSERT INTO `$table` (public_id,organization_id,display_name,status,created_at,updated_at) VALUES " . implode( ',', $values ) ); // phpcs:ignore
			self::assertNotFalse( $ok );
		}
	}

	public function test_probe_export_with_more_than_5000_rows_fails_completely(): void {
		$admin   = $this->admin();
		$s       = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor   = new Actor( $admin );
		$storage = new LocalExportStorage();
		$exports = $this->export_service( $s, $storage );
		$now     = '2030-01-02 10:00:00';
		$this->bulk_people( $this->scope, 5000 );
		$job = $exports->request( $actor, $this->scope, PublicId::generate(), array( 'public_id', 'display_name' ), 'active', $now, CorrelationId::generate() );
		$exports->process( $this->scope, $job, $now );
		$ok = $exports->status( $actor, $this->scope, $job, $now );
		self::assertSame( 'ready', $ok['status'] );
		self::assertSame( 5000, $ok['row_count'] );
		$csv = $exports->download( $actor, $this->scope, $job, $now );
		self::assertStringStartsWith( "public_id,display_name\r\n", $csv, 'No UTF-8 BOM is written.' );
		$this->bulk_people( $this->scope, 1 );
		$job2 = $exports->request( $actor, $this->scope, PublicId::generate(), array( 'public_id', 'display_name' ), 'active', $now, CorrelationId::generate() );
		try {
			$exports->process( $this->scope, $job2, $now );
			self::fail( 'An export of 5001 rows completed.' );
		} catch ( RuntimeException ) {
			self::assertTrue( true );
		}
		$bad = $exports->status( $actor, $this->scope, $job2, $now );
		self::assertSame( 'failed', $bad['status'] );
		self::assertSame( 'generation_failed', $bad['error_code'] );
		self::note( 'export: 5000 rows ready (' . strlen( $csv ) . ' bytes); 5001 rows => status=failed error=generation_failed, no partial file' );
		// where the file lives
		$row = $s['jobs']->find( $this->scope, $job );
		$dir = glob( rtrim( realpath( sys_get_temp_dir() ), '/' ) . '/uop-private-*' );
		self::assertCount( 1, $dir );
		$file = $dir[0] . '/' . $row['storage_key'];
		self::assertFileExists( $file );
		self::assertSame( '0700', substr( sprintf( '%o', fileperms( $dir[0] ) ), -4 ) );
		self::assertSame( '0600', substr( sprintf( '%o', fileperms( $file ) ), -4 ) );
		self::assertFalse( str_starts_with( $dir[0], rtrim( realpath( ABSPATH ), '/' ) . '/' ) );
		self::assertFalse( str_starts_with( $dir[0], rtrim( realpath( WP_CONTENT_DIR ), '/' ) . '/' ) );
		self::assertSame( array(), glob( $dir[0] . '/*.tmp' ) );
		self::note( 'export storage: sys_temp=' . sys_get_temp_dir() . ' dir=' . preg_replace( '/[0-9a-f]{24}$/', '<hash>', $dir[0] ) . ' abspath=' . ABSPATH . ' files=' . count( glob( $dir[0] . '/*' ) ) );
		// expiry cleanup removes the file.
		self::assertGreaterThanOrEqual( 1, $exports->cleanup( $this->scope, '2030-01-03 10:00:01' ) );
		self::assertFileDoesNotExist( $file );
	}

	public function test_probe_export_owner_binding_real_second_org_and_unavailable_storage(): void {
		$admin   = $this->admin();
		$second  = wp_create_user( 'second_admin_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'second_admin_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		self::assertIsInt( $second );
		$s       = $this->kit( static fn ( int $u, string $c ): bool => in_array( $u, array( $admin, $second ), true ) );
		$actor   = new Actor( $admin );
		$storage = new class() implements ExportStorageInterface {
			public array $files = array();
			public function write( string $contents ): string {
				$key                 = bin2hex( random_bytes( 16 ) ) . '.csv';
				$this->files[ $key ] = $contents;
				return $key;
			}
			public function read( string $key ): string {
				if ( ! isset( $this->files[ $key ] ) ) {
					throw new RuntimeException( 'missing' );
				}
				return $this->files[ $key ];
			}
			public function delete( string $key ): void {
				unset( $this->files[ $key ] );
			}
		};
		$exports = $this->export_service( $s, $storage );
		$now     = '2030-01-02 10:00:00';
		$other   = $this->second_org();
		$this->person( $s, $this->scope, 'Only in A', 'a@example.invalid' );
		$this->person( $s, $other, 'Only in B', 'b@example.invalid' );
		$command = PublicId::generate();
		$job     = $exports->request( $actor, $this->scope, $command, array( 'display_name', 'primary_email' ), '', $now, CorrelationId::generate() );
		$exports->process( $this->scope, $job, $now );
		$csv = $exports->download( $actor, $this->scope, $job, $now );
		self::assertStringContainsString( 'Only in A', $csv );
		self::assertStringNotContainsString( 'Only in B', $csv );
		// another fully authorized administrator is not the creator.
		foreach ( array( 'status', 'download' ) as $method ) {
			try {
				$exports->$method( new Actor( $second ), $this->scope, $job, $now );
				self::fail( 'Second administrator reached a foreign job via ' . $method );
			} catch ( RuntimeException ) {
				self::assertTrue( true );
			}
		}
		// same job through the other real organization
		foreach ( array( 'status', 'download' ) as $method ) {
			try {
				$exports->$method( $actor, $other, $job, $now );
				self::fail( 'Job visible through other organization via ' . $method );
			} catch ( RuntimeException ) {
				self::assertTrue( true );
			}
		}
		$exports->process( $other, $job, $now );
		self::assertCount( 1, $storage->files );
		// the client command id is unique site-wide, not per organization.
		try {
			$exports->request( $actor, $other, $command, array( 'display_name', 'primary_email' ), '', $now, CorrelationId::generate() );
			self::note( 'export: same command_id accepted in second organization' );
		} catch ( \Throwable $e ) {
			self::note( 'export: same command_id in second organization => ' . get_class( $e ) );
		}
		self::assertCount( 0, $this->db->rows( 'SELECT id FROM %i WHERE organization_id=%d', array( $this->p . 'export_jobs', $other->id ) ) );
		// unavailable storage does not disable the feature up front.
		$broken = new class() implements ExportStorageInterface {
			public function write( string $contents ): string {
				throw new RuntimeException( 'Private export storage is inside a public directory.' );
			}
			public function read( string $key ): string {
				throw new RuntimeException( 'unavailable' );
			}
			public function delete( string $key ): void {}
		};
		$service = $this->export_service( $s, $broken );
		$queued  = $service->request( $actor, $this->scope, PublicId::generate(), array( 'display_name' ), '', $now, CorrelationId::generate() );
		self::assertSame( 'queued', $service->status( $actor, $this->scope, $queued, $now )['status'], 'With unusable storage the request is still accepted.' );
		try {
			$service->process( $this->scope, $queued, $now );
		} catch ( RuntimeException ) {
			self::assertTrue( true );
		}
		self::assertSame( 'failed', $service->status( $actor, $this->scope, $queued, $now )['status'] );
		// formula guard on real data through the whole pipeline, including a restricted actor.
		$this->person( $s, $this->scope, "\u{FF1D}cmd|' /C calc'!A0", '=evil@example.invalid' );
		$this->person( $s, $this->scope, '@SUM(1+1)*cmd', null );
		$job3 = $exports->request( $actor, $this->scope, PublicId::generate(), array( 'display_name', 'primary_email' ), '', $now, CorrelationId::generate() );
		$exports->process( $this->scope, $job3, $now );
		$csv3 = $exports->download( $actor, $this->scope, $job3, $now );
		self::assertStringContainsString( "'@SUM(1+1)*cmd", $csv3 );
		self::assertStringContainsString( "'=evil@example.invalid", $csv3 );
		self::note( 'csv: full-width equals cell escaped=' . ( str_contains( $csv3, "'\u{FF1D}cmd" ) ? 'yes' : 'no' ) );
	}

	// ------------------------------------------------------- admin screen, REST

	public function test_probe_operations_screen_actions_nonce_and_capability(): void {
		$admin = $this->admin();
		$role  = get_role( 'administrator' );
		self::assertNotNull( $role );
		$role->add_cap( 'uop_manage_settings' );
		wp_set_current_user( 0 );
		wp_set_current_user( $admin );
		$s       = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor   = new Actor( $admin );
		$storage = new LocalExportStorage();
		$screen  = new \UOP\Admin\M5OperationsScreen( $s['policy'], new \UOP\Infrastructure\Database\M5OperationsRepository( $this->db, $this->p ), $s['queue'], $s['retention'], $this->export_service( $s, $storage ), new PrivacyAccountGateway( $this->db, $this->p ) );
		$mail    = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id,organization_id,idempotency_key,recipient,template_key,subject,body_text,status,attempts,queued_at,created_at,updated_at,template_revision,template_hash,locale,last_error_code) VALUES (%s,%d,%s,%s,%s,%s,%s,%s,%d,%s,%s,%s,%d,%s,%s,%s)',
			array( $this->p . 'email_messages', $mail->to_binary(), $this->scope->id, random_bytes( 32 ), 'hidden-recipient@example.invalid', 'registration_received', 'Confidential heading', 'Confidential body', 'failed', 1, self::OLD, self::OLD, self::OLD, 1, random_bytes( 32 ), 'de_DE', 'wp_mail_failed' )
		);
		$this->person( $s, $this->scope, 'Family one', 'family@example.invalid' );
		$this->person( $s, $this->scope, 'Family two', 'family@example.invalid' );
		$s['retention']->create_rule( $actor, $this->scope, 'arch', 'persons', 'person.created', 30, 'archive', true, self::NOW, CorrelationId::generate() );
		$render = function ( array $post ) use ( $screen ): string {
			$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
			$_POST                     = $post;
			ob_start();
			try {
				$screen->render();
				return (string) ob_get_clean();
			} catch ( \Throwable $e ) {
				ob_end_clean();
				throw $e;
			} finally {
				$_POST                     = array();
				$_SERVER['REQUEST_METHOD'] = 'GET';
			}
		};
		$status = fn (): string => $this->db->rows( 'SELECT status FROM %i WHERE public_id=%s', array( $this->p . 'email_messages', $mail->to_binary() ) )[0]['status'];
		// negative: forged nonce
		$html = $render( array( 'uop_operation' => 'mail_retry', 'uop_identifier' => $mail->to_string(), '_wpnonce' => 'forged' ) );
		self::assertStringContainsString( 'The request was rejected', $html );
		self::assertSame( 'failed', $status() );
		$nonce = wp_create_nonce( 'uop_m5_operations' );
		// negative: an operation the screen does not offer (there is no "run retention", "set hold" or "create rule")
		foreach ( array( 'retention_run', 'retention_execute', 'retention_hold', 'retention_rule_create', 'template_save', 'mail_resolve_sending' ) as $unknown ) {
			$html = $render( array( 'uop_operation' => $unknown, 'uop_identifier' => 'arch', '_wpnonce' => $nonce ) );
			self::assertStringContainsString( 'The operation was not permitted.', $html, $unknown );
		}
		self::assertSame( 2, (int) $this->db->rows( "SELECT COUNT(*) AS n FROM %i WHERE status='active'", array( $this->p . 'persons' ) )[0]['n'] );
		// positive: retry, preview, identity lookup
		$html = $render( array( 'uop_operation' => 'mail_retry', 'uop_identifier' => $mail->to_string(), '_wpnonce' => $nonce ) );
		self::assertStringContainsString( 'Failed delivery has been requeued.', $html );
		self::assertSame( 'queued', $status() );
		$html = $render( array( 'uop_operation' => 'retention_preview', 'uop_identifier' => 'arch', '_wpnonce' => $nonce ) );
		self::assertStringContainsString( 'Preview: 2 eligible', $html );
		$html = $render( array( 'uop_operation' => 'privacy_lookup', 'uop_identifier' => 'family@example.invalid', '_wpnonce' => $nonce ) );
		self::assertStringContainsString( 'Manual identity resolution is required', $html );
		foreach ( array( 'hidden-recipient@example.invalid', 'Confidential heading', 'Confidential body', 'family@example.invalid', 'Family one' ) as $secret ) {
			self::assertStringNotContainsString( $secret, $html );
		}
		// negative: an account without the settings capability cannot open the page at all.
		$plain = wp_create_user( 'plain_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'plain_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		wp_set_current_user( $plain );
		try {
			$render( array() );
			self::fail( 'Operations screen rendered for a subscriber.' );
		} catch ( \WPDieException ) {
			self::assertTrue( true );
		}
		try {
			$render( array( 'uop_operation' => 'mail_retry', 'uop_identifier' => $mail->to_string(), '_wpnonce' => wp_create_nonce( 'uop_m5_operations' ) ) );
			self::fail( 'Operations action executed for a subscriber.' );
		} catch ( \WPDieException ) {
			self::assertTrue( true );
		}
		self::assertSame( 'queued', $status() );
		wp_set_current_user( $admin );
	}

	public function test_probe_rest_export_negative_contract(): void {
		$admin   = $this->admin();
		$s       = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$storage = new LocalExportStorage();
		$exports = $this->export_service( $s, $storage );
		$this->person( $s, $this->scope, 'REST probe person', null );
		$controller = new \UOP\REST\ExportController( $exports, $s['policy'] );
		add_action( 'rest_api_init', array( $controller, 'register' ) );
		do_action( 'rest_api_init' );
		$post = static function ( string $body ): \WP_REST_Response {
			$request = new \WP_REST_Request( 'POST', '/uop/v1/exports' );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( $body );
			return rest_do_request( $request );
		};
		$valid = array( 'command_id' => PublicId::generate()->to_string(), 'columns' => array( 'public_id', 'display_name' ), 'status' => 'active' );
		$codes = array();
		wp_set_current_user( 0 );
		$codes['anonymous create']   = $post( wp_json_encode( $valid ) )->get_status();
		$codes['anonymous status']   = rest_do_request( new \WP_REST_Request( 'GET', '/uop/v1/exports/' . PublicId::generate()->to_string() ) )->get_status();
		$codes['anonymous download'] = rest_do_request( new \WP_REST_Request( 'GET', '/uop/v1/exports/' . PublicId::generate()->to_string() . '/download' ) )->get_status();
		$plain                       = wp_create_user( 'restplain_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'restplain_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		wp_set_current_user( $plain );
		$codes['subscriber create'] = $post( wp_json_encode( $valid ) )->get_status();
		wp_set_current_user( $admin );
		$codes['list body']          = $post( '[]' )->get_status();
		$codes['broken json']        = $post( '{"command_id":' )->get_status();
		$codes['extra property']     = $post( wp_json_encode( $valid + array( 'organization_id' => 2 ) ) )->get_status();
		$codes['missing property']   = $post( wp_json_encode( array( 'command_id' => $valid['command_id'] ) ) )->get_status();
		$codes['unknown column']     = $post( wp_json_encode( array( 'columns' => array( 'wp_user_id' ) ) + $valid ) )->get_status();
		$codes['sql-ish column']     = $post( wp_json_encode( array( 'columns' => array( 'display_name; DROP TABLE x' ) ) + $valid ) )->get_status();
		$codes['unknown status']     = $post( wp_json_encode( array( 'status' => 'archived' ) + $valid ) )->get_status();
		$codes['bad command id']     = $post( wp_json_encode( array( 'command_id' => '1' ) + $valid ) )->get_status();
		$codes['column not string']  = $post( wp_json_encode( array( 'columns' => array( 1 ) ) + $valid ) )->get_status();
		self::assertSame( array(), $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'export_jobs' ) ), 'No negative request created a job.' );
		$created                     = $post( wp_json_encode( $valid ) );
		$codes['valid create']       = $created->get_status();
		$codes['replay']             = $post( wp_json_encode( $valid ) )->get_status();
		$codes['replay other cols']  = $post( wp_json_encode( array( 'columns' => array( 'status' ) ) + $valid ) )->get_status();
		$job                         = $created->get_data()['public_id'];
		$codes['unknown job']        = rest_do_request( new \WP_REST_Request( 'GET', '/uop/v1/exports/' . PublicId::generate()->to_string() ) )->get_status();
		$codes['download not ready'] = rest_do_request( new \WP_REST_Request( 'GET', '/uop/v1/exports/' . $job . '/download' ) )->get_status();
		$status                      = rest_do_request( new \WP_REST_Request( 'GET', '/uop/v1/exports/' . $job ) );
		$codes['status']             = $status->get_status();
		self::assertSame( array( 'public_id', 'status', 'row_count', 'expires_at', 'error_code' ), array_keys( $status->get_data() ) );
		self::note( 'rest export codes: ' . wp_json_encode( $codes ) );
		self::assertSame( 401, $codes['anonymous create'] );
		self::assertSame( 401, $codes['anonymous status'] );
		self::assertSame( 401, $codes['anonymous download'] );
		self::assertSame( 403, $codes['subscriber create'] );
		foreach ( array( 'list body', 'broken json', 'extra property', 'missing property', 'unknown column', 'sql-ish column', 'unknown status', 'bad command id', 'column not string' ) as $k ) {
			self::assertSame( 400, $codes[ $k ], $k );
		}
		self::assertSame( 202, $codes['valid create'] );
		self::assertSame( 202, $codes['replay'] );
		self::assertSame( 409, $codes['replay other cols'] );
		self::assertSame( 404, $codes['unknown job'] );
		self::assertSame( 404, $codes['download not ready'] );
		self::assertCount( 1, $this->db->rows( 'SELECT id FROM %i', array( $this->p . 'export_jobs' ) ) );
	}

	public function test_probe_audit_metadata_is_allowlisted(): void {
		$admin = $this->admin();
		$s     = $this->kit( static fn ( int $u, string $c ): bool => $u === $admin );
		$actor = new Actor( $admin );
		$obj   = new PolicyObject( $this->scope->id, 'organization', $this->scope->id );
		foreach ( array(
			array( 'email' => 'x' ),
			array( 'reason_code' => 'max@example.invalid' ),
			array( 'reason_code' => 'Max Mustermann' ),
			array( 'reason_code' => str_repeat( 'a', 101 ) ),
			array( 'body' => 'Hallo' ),
		) as $meta ) {
			try {
				$s['audit']->append( $this->scope, $actor, 'probe.test', $obj, 'success', CorrelationId::generate(), null, $meta );
				self::fail( 'Unsafe audit metadata accepted: ' . wp_json_encode( $meta ) );
			} catch ( InvalidArgumentException ) {
				self::assertTrue( true );
			}
		}
		// other organization's object under this scope is rejected.
		try {
			$s['audit']->append( $this->scope, $actor, 'probe.test', new PolicyObject( $this->scope->id + 1, 'organization', 1 ), 'success', CorrelationId::generate() );
			self::fail( 'Cross-scope audit accepted.' );
		} catch ( InvalidArgumentException ) {
			self::assertTrue( true );
		}
		$s['audit']->append( $this->scope, $actor, 'probe.test', $obj, 'success', CorrelationId::generate(), null, array( 'reason_code' => 'retention' ) );
		// A single-token name passes the character allowlist: callers must only pass constants.
		$s['audit']->append( $this->scope, $actor, 'probe.test', $obj, 'success', CorrelationId::generate(), null, array( 'reason_code' => 'Mustermann' ) );
		self::assertCount( 2, $this->db->rows( "SELECT id FROM %i WHERE action='probe.test'", array( $this->p . 'audit_log' ) ) );
	}
}
