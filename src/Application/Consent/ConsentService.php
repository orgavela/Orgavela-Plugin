<?php
/**
 * Creating consent texts of an organization and publishing their versions.
 *
 * @package UOP
 */

namespace UOP\Application\Consent;

use InvalidArgumentException;
use RuntimeException;
use UOP\Application\AccessDeniedException;
use UOP\Application\ConflictException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Core\TransactionManager;
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\ConsentRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\PolicyFactsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A consent text has a key, a title and versions. A version is published once and never changed; a new text
 * is a new version. What a person agreed to stays readable in the version they saw (ADR 320 no. 4).
 */
final class ConsentService {
	/**
	 * Highest number of consent texts of an organization, archived ones included.
	 */
	public const MAX_CONSENTS = 200;

	/**
	 * Bind persistence, the permission check and the transaction.
	 *
	 * @param ConsentRepository     $consents Consent texts.
	 * @param PolicyService         $policy   Permission check.
	 * @param TransactionManager    $tx       Transaction boundary.
	 * @param AuditWriter           $audit    Audit log.
	 * @param OutboxRepository      $outbox   Events stored with the change.
	 * @param PolicyFactsRepository $facts    State of the organization as stored.
	 */
	public function __construct(
		private ConsentRepository $consents,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox,
		private PolicyFactsRepository $facts
	) {}

	/**
	 * Create a consent text. It has no version yet and cannot be used in a form until one is published.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param string        $key         Key, fixed from now on.
	 * @param string        $title       Title.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return PublicId Public id of the new consent text.
	 * @throws AccessDeniedException    When the account may not manage the privacy settings of the organization.
	 * @throws ConflictException        When the organization already has a consent text with this key.
	 * @throws InvalidArgumentException When key or title is not valid.
	 * @throws RuntimeException         When the organization is archived.
	 */
	public function create( Actor $actor, OrgScope $scope, string $key, string $title, string $utc_now, CorrelationId $correlation ): PublicId {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize( $actor, $object );
		ConsentRules::validate_identity( $key, $title );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $key, $title, $utc_now, $correlation, $uuid, $object ): void {
				$this->authorize( $actor, $object );
				if ( 'active' !== $this->facts->organization_status( $scope ) ) {
					throw new RuntimeException( 'The organization is not active.' );
				}
				// The check answers the usual case; the insert itself answers a request that took the key in between.
				if ( $this->consents->key_taken( $scope, $key ) ) {
					throw new ConflictException( 'A consent text with this key exists.' );
				}
				// Lists of consent texts are read whole; the number an organization can have is what keeps them whole.
				if ( $this->consents->count( $scope ) >= self::MAX_CONSENTS ) {
					throw new ConflictException( 'The organization has the highest number of consent texts.' );
				}
				if ( ! $this->consents->create( $scope, $uuid, $key, $title, $utc_now ) ) {
					throw new ConflictException( 'A consent text with this key exists.' );
				}
				$row = $this->consents->lock( $scope, $uuid );
				if ( ! $row ) {
					throw new RuntimeException( 'Consent text could not be loaded.' );
				}
				$this->record( $scope, $actor, $object, 'consent.definition_created', (int) $row['id'], $uuid, $correlation, array( 'consent_key' => $key ) );
			}
		);
		return $uuid;
	}

	/**
	 * Give a consent text another title. The key and the versions stay.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $consent     Consent text.
	 * @param string        $title       Title.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return bool False when the consent text has this title already; nothing was written then.
	 * @throws AccessDeniedException    When the account may not manage the privacy settings of the organization.
	 * @throws InvalidArgumentException When the title is not valid.
	 * @throws RuntimeException         When the consent text does not exist in the organization or is archived.
	 */
	public function rename( Actor $actor, OrgScope $scope, PublicId $consent, string $title, string $utc_now, CorrelationId $correlation ): bool {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize( $actor, $object );
		ConsentRules::validate_title( $title );
		return $this->tx->run(
			function () use ( $actor, $scope, $consent, $title, $utc_now, $correlation, $object ): bool {
				$this->authorize( $actor, $object );
				$row = $this->consents->lock( $scope, $consent );
				if ( ! $row || 'archived' === $row['status'] ) {
					throw new RuntimeException( 'Consent text unavailable.' );
				}
				if ( $title === $row['title'] ) {
					return false;
				}
				$this->consents->rename( $scope, (int) $row['id'], $title, $utc_now );
				$this->record( $scope, $actor, $object, 'consent.definition_renamed', (int) $row['id'], $consent, $correlation, array( 'consent_key' => (string) $row['consent_key'] ) );
				return true;
			}
		);
	}

	/**
	 * Publish a text as the next version of a consent text and make it the current one.
	 *
	 * Forms that are published keep the version they were published with; a form shows the new version once
	 * it is published again.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $consent     Consent text.
	 * @param int           $expected    Number of the version the new text was written on; zero for the first.
	 * @param string        $content     Text of the version.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return PublicId Public id of the new version.
	 * @throws AccessDeniedException    When the account may not manage the privacy settings of the organization.
	 * @throws ConflictException        When another version was published in the meantime.
	 * @throws InvalidArgumentException When the text is not valid.
	 * @throws RuntimeException         When the consent text does not exist in the organization or is archived, or
	 *                                  when the text is the text of the current version.
	 */
	public function publish( Actor $actor, OrgScope $scope, PublicId $consent, int $expected, string $content, string $utc_now, CorrelationId $correlation ): PublicId {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize( $actor, $object );
		ConsentRules::validate_text( $content );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $consent, $expected, $content, $utc_now, $correlation, $uuid, $object ): void {
				$this->authorize( $actor, $object );
				$row = $this->consents->lock( $scope, $consent );
				if ( ! $row || 'archived' === $row['status'] ) {
					throw new RuntimeException( 'Consent text unavailable.' );
				}
				if ( (int) $row['version'] !== $expected ) {
					throw new ConflictException( 'Stale consent text.' );
				}
				// ADR 315 no. 8: an archived organization is still managed, but gets nothing new. A version is new.
				if ( 'active' !== $this->facts->organization_status( $scope ) ) {
					throw new RuntimeException( 'The organization is not active.' );
				}
				if ( '' !== $row['hash'] && hash_equals( (string) $row['hash'], hash( 'sha256', $content, true ) ) ) {
					throw new RuntimeException( 'The consent text has not changed.' );
				}
				$version = $this->consents->publish( $scope, $row, $uuid, $content, $actor->user_id, $utc_now );
				if ( $version < 1 ) {
					throw new RuntimeException( 'Consent version was not stored.' );
				}
				$this->record(
					$scope,
					$actor,
					$object,
					'consent.version_published',
					(int) $row['id'],
					$consent,
					$correlation,
					array(
						'consent_key' => (string) $row['consent_key'],
						'version'     => $version,
					)
				);
			}
		);
		return $uuid;
	}

	/**
	 * Archive a consent text, or take an archived one back into use. An archived consent text is not offered for
	 * forms and cannot be published with a form; its versions stay, and so does every recorded decision.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $consent     Consent text.
	 * @param bool          $archived    True to archive, false to take back into use.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return bool False when the consent text is in that state already; nothing was written then.
	 * @throws AccessDeniedException When the account may not manage the privacy settings of the organization.
	 * @throws RuntimeException      When the consent text does not exist in the organization.
	 */
	public function archive( Actor $actor, OrgScope $scope, PublicId $consent, bool $archived, string $utc_now, CorrelationId $correlation ): bool {
		$object = new PolicyObject( $scope->id, 'organization', $scope->id );
		$this->authorize( $actor, $object );
		return $this->tx->run(
			function () use ( $actor, $scope, $consent, $archived, $utc_now, $correlation, $object ): bool {
				$this->authorize( $actor, $object );
				$row = $this->consents->lock( $scope, $consent );
				if ( ! $row ) {
					throw new RuntimeException( 'Consent text unavailable.' );
				}
				if ( ( 'archived' === $row['status'] ) === $archived ) {
					return false;
				}
				// A consent text that comes back is what it was: usable when it has a version, a draft when it has none.
				$status = $archived ? 'archived' : ( null === $row['current_version_id'] ? 'draft' : 'active' );
				$this->consents->set_status( $scope, (int) $row['id'], $status, $utc_now );
				$this->record( $scope, $actor, $object, $archived ? 'consent.definition_archived' : 'consent.definition_restored', (int) $row['id'], $consent, $correlation, array( 'consent_key' => (string) $row['consent_key'] ) );
				return true;
			}
		);
	}

	/**
	 * Write the audit entry and the event of one change.
	 *
	 * @param OrgScope             $scope         Organization.
	 * @param Actor                $actor         Acting account.
	 * @param PolicyObject         $domain_object Organization.
	 * @param string               $name          Name of the change.
	 * @param int                  $id            Internal key of the consent text.
	 * @param PublicId             $consent       Consent text.
	 * @param CorrelationId        $correlation   Trace of the request.
	 * @param array<string, mixed> $metadata      What the audit entry says about the change.
	 */
	private function record( OrgScope $scope, Actor $actor, PolicyObject $domain_object, string $name, int $id, PublicId $consent, CorrelationId $correlation, array $metadata ): void {
		$event = PublicId::generate();
		$this->audit->append( $scope, $actor, $name, $domain_object, 'success', $correlation, $event, $metadata );
		// The event names the consent text. Who listens reads the current version from there.
		$this->outbox->append( $scope, $event, 'consent', $id, $name, $correlation, array( 'public_id' => $consent->to_string() ) );
	}

	/**
	 * Refuse who may not manage the privacy settings of the organization.
	 *
	 * @param Actor        $actor         Acting account.
	 * @param PolicyObject $domain_object Organization.
	 * @throws AccessDeniedException When the account may not manage the privacy settings.
	 */
	private function authorize( Actor $actor, PolicyObject $domain_object ): void {
		if ( ! $this->policy->can( $actor, 'privacy.manage', $domain_object )->allowed ) {
			throw new AccessDeniedException( 'Consent text management denied.' );
		}
	}
}
