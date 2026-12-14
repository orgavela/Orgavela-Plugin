<?php
/**
 * E4/M4 evaluation probes, part 2. Synthetic data only. Never commit.
 */
namespace UOP\Tests\Integration;

use PHPUnit\Framework\TestCase;
use UOP\Application\Communication\{EmailTemplateCatalog, EmailTemplateRules};
use UOP\Application\Policy\Actor;
use UOP\Application\Registration\GuestVerificationDeliveryService;
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{EmailMessageRepository, Installer, RegistrationRepository, SchemaManifest, WpdbConnection};

require_once dirname( __DIR__ ) . '/Fixtures/e4m4-common.php';

final class E4M4Probe2Test extends TestCase {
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
	private function world(): array {
		if ( ! post_type_exists( 'uop_event' ) ) {
			register_post_type( 'uop_event', array( 'public' => true ) );
		}
		$user_id = wp_create_user( 'e4m4b_' . bin2hex( random_bytes( 4 ) ), wp_generate_password( 24 ), 'e4m4b_' . bin2hex( random_bytes( 4 ) ) . '@example.invalid' );
		( new \WP_User( $user_id ) )->set_role( 'administrator' );
		wp_set_current_user( $user_id );
		$s          = e4m4_services( $this->db, $this->prefix, static fn ( int $id, string $cap ): bool => $id === $user_id );
		$s['actor'] = new Actor( $user_id );
		$s['now']   = '2030-01-02 10:00:00';
		$draft      = array( 'schema_version' => 1, 'fields' => array(
			array( 'key' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true ),
			array( 'key' => 'contact', 'type' => 'email', 'label' => 'Mail', 'required' => true ),
		) );
		$post          = wp_insert_post( array( 'post_type' => 'uop_event', 'post_title' => 'E4 Event 2', 'post_status' => 'publish' ), true );
		$s['event_id'] = $s['event']->configure( $s['actor'], $this->scope, $post, 'Europe/Berlin', $s['now'], CorrelationId::generate() );
		$form          = $s['form']->create( $s['actor'], $this->scope, 'entry2_' . bin2hex( random_bytes( 3 ) ), 'Entry', 'event', $draft, $s['now'], CorrelationId::generate() );
		$s['form']->publish( $s['actor'], $this->scope, $form, 1, $s['now'], CorrelationId::generate() );
		$s['config']->bind( $s['actor'], $this->scope, $s['event_id'], $form, $s['now'], CorrelationId::generate() );
		$this->db->execute( "UPDATE %i SET visibility = 'public', require_email_verification = 1 WHERE public_id = %s", array( $this->prefix . 'event_settings', $s['event_id']->to_binary() ) );
		$s['bucket'] = $s['capacity']->create_general_bucket( $s['actor'], $this->scope, $s['event_id'], 1, $s['now'], CorrelationId::generate() );
		return $s;
	}

	public function test_q01_guest_verification_mail_persists_plaintext_bearer(): void {
		$s       = $this->world();
		$c       = static fn () => CorrelationId::generate();
		$enabled = static fn (): bool => true;
		$https   = static fn ( string $url ): string => str_replace( 'http://', 'https://', $url );
		add_filter( 'uop_guest_verification_enabled', $enabled );
		add_filter( 'home_url', $https );
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			// The product code only checks that the queue API exists; the post-commit enqueue itself is not under test here.
			require_once dirname( __DIR__, 2 ) . '/vendor/woocommerce/action-scheduler/functions.php';
		}
		try {
			$messages = new EmailMessageRepository( $this->db, $this->prefix );
			$delivery = new GuestVerificationDeliveryService( new RegistrationRepository( $this->db, $this->prefix ), $messages, new EmailTemplateCatalog(), new EmailTemplateRules( new EmailTemplateCatalog() ), $s['tx'], $s['audit'], $s['outbox'] );
			self::assertTrue( $delivery->ready() );
			$guest = $s['submit']->submit_guest( $this->scope, $s['event_id'], null, PublicId::generate(), array( 'name' => 'G', 'contact' => 'g@example.invalid' ), $s['now'], $c() );
			$mid   = $delivery->queue( $this->scope, $guest, $s['now'] );
			self::assertNotNull( $mid );
			$mail = $this->db->rows( 'SELECT public_id, body_text, body_html, status FROM %i WHERE public_id = %s', array( $this->prefix . 'email_messages', $mid->to_binary() ) )[0];
			self::assertSame( 1, preg_match( '/token=([a-f0-9]{64})/', (string) $mail['body_text'], $m ) );
			$hash = $this->db->rows( 'SELECT email_verification_token_hash AS h FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $guest->to_binary() ) )[0]['h'];
			self::assertSame( $hash, hash( 'sha256', $m[1], true ), 'mail table holds the live plaintext bearer' );
			// simulate a completed delivery through the repository API used by the mail worker.
			$sent = $s['tx']->run( function () use ( $messages, $mid ): string {
				$messages->claim( $this->scope, $mid );
				$messages->complete( $this->scope, $mid, true );
				return 'done';
			} );
			$after = $this->db->rows( 'SELECT body_text, status FROM %i WHERE public_id = %s', array( $this->prefix . 'email_messages', $mid->to_binary() ) )[0];
			self::note( 'guest verification mail row after delivery: status=' . $after['status'] . ', body still contains live token=' . ( str_contains( (string) $after['body_text'], $m[1] ) ? 'YES' : 'no' ) );
			self::assertStringContainsString( $m[1], (string) $after['body_text'] );
			// no second link can be requested once the first has expired.
			$again = $delivery->queue( $this->scope, $guest, '2030-01-09 10:00:00' );
			$hash2 = $this->db->rows( 'SELECT email_verification_token_hash AS h, verification_expires_at AS e FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $guest->to_binary() ) )[0];
			self::note( 'queue() one week later => ' . ( $again && $again->to_string() === $mid->to_string() ? 'same message id, no new challenge' : 'new message' ) . '; stored expiry=' . $hash2['e'] . '; mails=' . count( $this->db->rows( 'SELECT id FROM %i', array( $this->prefix . 'email_messages' ) ) ) );
			self::assertSame( $mid->to_string(), $again ? $again->to_string() : null );
			self::assertSame( $hash, $hash2['h'] );
			self::assertFalse( $s['verification']->verify( $this->scope, $guest, $m[1], '2030-01-09 10:00:00', $c() ) );
			// the stored bearer is the real one while it is fresh.
			self::assertTrue( $s['verification']->verify( $this->scope, $guest, $m[1], '2030-01-02 12:00:00', $c() ) );
		} finally {
			remove_filter( 'uop_guest_verification_enabled', $enabled );
			remove_filter( 'home_url', $https );
		}
	}

	public function test_q02_portal_registration_on_verified_event_gets_no_verification_signal(): void {
		$s = $this->world();
		$c = static fn () => CorrelationId::generate();
		$p = PublicId::generate();
		$s['people']->create( $this->scope, $p, 'Member', null, $s['now'] );
		$r = $s['submit']->submit( $s['actor'], $this->scope, $p, $s['event_id'], null, PublicId::generate(), array( 'name' => 'M', 'contact' => 'm@example.invalid' ), $s['now'], $c() );
		$signals = $this->db->rows( "SELECT event_name FROM %i WHERE event_name IN ('registration.email_verification_required','registration.verification_issued')", array( $this->prefix . 'domain_events' ) );
		$e       = null;
		try {
			$s['capacity']->decide( $s['actor'], $this->scope, $r, $s['bucket'], PublicId::generate(), $s['now'], $c() );
		} catch ( \Throwable $t ) {
			$e = $t;
		}
		self::note( 'portal registration on event with require_email_verification=1: verification signals in outbox=' . count( $signals ) . '; decide => ' . ( $e ? $e->getMessage() : 'allowed' ) );
		self::assertCount( 0, $signals );
		self::assertNotNull( $e );
	}

	public function test_q03_submitted_can_be_rejected_directly_without_reason_code(): void {
		$s = $this->world();
		$c = static fn () => CorrelationId::generate();
		$p = PublicId::generate();
		$s['people']->create( $this->scope, $p, 'Member', null, $s['now'] );
		$r = $s['submit']->submit( $s['actor'], $this->scope, $p, $s['event_id'], null, PublicId::generate(), array( 'name' => 'M', 'contact' => 'm@example.invalid' ), $s['now'], $c() );
		$s['transition']->transition( $s['actor'], $this->scope, $r, 'rejected', PublicId::generate(), $s['now'], $c() );
		$row  = $this->db->rows( 'SELECT id, status, status_reason_code FROM %i WHERE public_id = %s', array( $this->prefix . 'registrations', $r->to_binary() ) )[0];
		$hist = $this->db->rows( 'SELECT from_status, to_status, reason_code FROM %i WHERE registration_id = %d ORDER BY id', array( $this->prefix . 'registration_history', (int) $row['id'] ) );
		self::note( 'submitted -> rejected: status=' . $row['status'] . ', status_reason_code=' . var_export( $row['status_reason_code'], true ) . ', history=' . wp_json_encode( $hist ) );
		self::assertSame( 'rejected', $row['status'] );
		self::assertNull( $hist[1]['reason_code'] );
		// a rejected person may register again (duplicate rule ignores terminal states).
		$again = $s['submit']->submit( $s['actor'], $this->scope, $p, $s['event_id'], null, PublicId::generate(), array( 'name' => 'M', 'contact' => 'm@example.invalid' ), $s['now'], $c() );
		self::assertNotSame( $r->to_string(), $again->to_string() );
		// second bucket for the same event and capacity change are not available.
		$e = null;
		try {
			$s['capacity']->create_general_bucket( $s['actor'], $this->scope, $s['event_id'], 9, $s['now'], $c() );
		} catch ( \Throwable $t ) {
			$e = $t;
		}
		self::note( 'second create_general_bucket for the same event => ' . ( $e ? get_class( $e ) . ' code=' . $e->getCode() : 'created' ) );
		self::assertNotNull( $e );
	}
}
