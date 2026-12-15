<?php
/**
 * Creating forms, saving their draft and publishing versions that never change again.
 *
 * @package UOP
 */

namespace UOP\Application\Form;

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
use UOP\Domain\Conditions\ConditionEngine;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\AuditWriter;
use UOP\Infrastructure\Database\FormRepository;
use UOP\Infrastructure\Database\OutboxRepository;
use UOP\Infrastructure\Database\ProfileFieldRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A published version cannot be edited; publishing again adds the next one.
 *
 * Who may not manage the forms of the organization gets one and the same refusal, whatever the
 * request names. Only who may is told that a form does not exist or that a draft is out of date.
 */
final class FormService {
	/**
	 * Bind persistence, the permission check and the transaction.
	 *
	 * @param FormRepository         $forms  Forms and their versions.
	 * @param ProfileFieldRepository $fields Profile fields, for conditions that read the profile.
	 * @param PolicyService          $policy Permission check.
	 * @param TransactionManager     $tx     Transaction boundary.
	 * @param AuditWriter            $audit  Audit log.
	 * @param OutboxRepository       $outbox Events stored with the change.
	 */
	public function __construct(
		private FormRepository $forms,
		private ProfileFieldRepository $fields,
		private PolicyService $policy,
		private TransactionManager $tx,
		private AuditWriter $audit,
		private OutboxRepository $outbox
	) {}

	/**
	 * Create a form as a draft.
	 *
	 * @param Actor               $actor       Acting account.
	 * @param OrgScope            $scope       Organization.
	 * @param string              $key         Key of the form, unique in the organization.
	 * @param string              $title       Title.
	 * @param string              $context     What the form is for: "event" or "organization".
	 * @param array<string,mixed> $draft       Draft.
	 * @param string              $utc_now     UTC timestamp.
	 * @param CorrelationId       $correlation Trace of the request.
	 * @return PublicId Public id of the new form.
	 * @throws AccessDeniedException    When the account may not manage forms.
	 * @throws ConflictException        When the organization already has a form with this key.
	 * @throws InvalidArgumentException For an invalid key, title, context or draft.
	 */
	public function create( Actor $actor, OrgScope $scope, string $key, string $title, string $context, array $draft, string $utc_now, CorrelationId $correlation ): PublicId {
		$this->authorize_organization( $actor, $scope );
		( new FormSchema() )->validate_draft( $draft );
		$uuid = PublicId::generate();
		$this->tx->run(
			function () use ( $actor, $scope, $key, $title, $context, $draft, $utc_now, $correlation, $uuid ): void {
				$this->authorize_organization( $actor, $scope );
				if ( $this->forms->key_taken( $scope, $key ) ) {
					throw new ConflictException( 'A form with this key exists.' );
				}
				// The check above answers the usual case; the insert itself answers a request that took the key in between.
				if ( ! $this->forms->create( $scope, $uuid, $actor->user_id, $key, $title, $context, $draft, $utc_now ) ) {
					throw new ConflictException( 'A form with this key exists.' );
				}
				$root = $this->forms->find( $scope, $uuid );
				if ( ! $root ) {
					throw new RuntimeException( 'New form not found.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'form.created', new PolicyObject( $scope->id, 'form', (int) $root['id'] ), 'success', $correlation, $event );
				$this->outbox->append( $scope, $event, 'form', (int) $root['id'], 'form.created', $correlation, array( 'public_id' => $uuid->to_string() ) );
			}
		);
		return $uuid;
	}

	/**
	 * Replace the draft of a form. The revision the author last saw has to be the current one.
	 *
	 * @param Actor               $actor       Acting account.
	 * @param OrgScope            $scope       Organization.
	 * @param PublicId            $form_id     Form.
	 * @param int                 $expected    Revision the author last saw.
	 * @param array<string,mixed> $schema      Draft.
	 * @param string              $utc_now     UTC timestamp.
	 * @param CorrelationId       $correlation Trace of the request.
	 * @throws AccessDeniedException    When the account may not manage forms.
	 * @throws ConflictException        When the draft was changed in the meantime.
	 * @throws InvalidArgumentException For an invalid draft.
	 * @throws RuntimeException         When the form does not exist or is archived.
	 */
	public function save_draft( Actor $actor, OrgScope $scope, PublicId $form_id, int $expected, array $schema, string $utc_now, CorrelationId $correlation ): void {
		$this->authorize_form( $actor, $scope, $this->forms->find( $scope, $form_id ) );
		( new FormSchema() )->validate_draft( $schema );
		$this->tx->run(
			function () use ( $actor, $scope, $form_id, $expected, $schema, $utc_now, $correlation ): void {
				$root          = $this->forms->lock( $scope, $form_id );
				$domain_object = $this->authorize_form( $actor, $scope, $root );
				if ( (int) $root['draft_revision'] !== $expected || ! $this->forms->save_draft( $scope, $form_id, $expected, $schema, $utc_now ) ) {
					throw new ConflictException( 'Stale form draft revision.' );
				}
				$event = PublicId::generate();
				$this->audit->append( $scope, $actor, 'form.draft_saved', $domain_object, 'success', $correlation, $event, array( 'revision' => $expected + 1 ) );
				$this->outbox->append( $scope, $event, 'form', (int) $root['id'], 'form.draft_saved', $correlation, array( 'public_id' => $form_id->to_string() ) );
			}
		);
	}

	/**
	 * Publish the draft, exactly in the revision the author last saw, as a new version.
	 *
	 * Publishing an unchanged draft again adds nothing: the answer is the version that already holds this content.
	 *
	 * @param Actor         $actor       Acting account.
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $form_id     Form.
	 * @param int           $expected    Revision the author last saw.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return PublicId Public id of the published version.
	 * @throws AccessDeniedException    When the account may not manage forms.
	 * @throws ConflictException        When the draft was changed in the meantime.
	 * @throws InvalidArgumentException When the stored draft does not meet the rules for forms or has no field.
	 * @throws RuntimeException         When the form does not exist or is archived, a consent text has no active
	 *                                  version, or a condition reads a profile field the organization does not have
	 *                                  or compares it in a way that does not fit its type.
	 */
	public function publish( Actor $actor, OrgScope $scope, PublicId $form_id, int $expected, string $utc_now, CorrelationId $correlation ): PublicId {
		return $this->tx->run(
			function () use ( $actor, $scope, $form_id, $expected, $utc_now, $correlation ): PublicId {
				$root          = $this->forms->lock( $scope, $form_id );
				$domain_object = $this->authorize_form( $actor, $scope, $root );
				if ( (int) $root['draft_revision'] !== $expected ) {
					throw new ConflictException( 'Stale form draft revision.' );
				}
				$schema = json_decode( (string) $root['draft_schema_json'], true, 64 );
				if ( ! is_array( $schema ) ) {
					throw new InvalidArgumentException( 'The stored draft cannot be read.' );
				}
				$rules = new FormSchema();
				$rules->validate_draft( $schema );
				if ( ! $schema['fields'] ) {
					throw new InvalidArgumentException( 'A form without fields cannot be published.' );
				}
				$this->require_profile_fields( $scope, $rules->profile_operators( $schema ) );
				foreach ( $schema['fields'] as &$field ) {
					if ( 'consent' === $field['type'] ) {
						$pinned = $this->forms->current_consent( $scope, PublicId::from_string( $field['consent_definition_public_id'] ) );
						if ( ! $pinned ) {
							throw new RuntimeException( 'Consent definition has no active immutable version.' );
						}
						$field['consent_version_public_id'] = $pinned->to_string();
					}
				}
				unset( $field );
				$current = $this->forms->current_published( $scope, (int) $root['id'] );
				if ( $current && hash_equals( (string) $current['checksum'], hash( 'sha256', (string) wp_json_encode( $schema, JSON_THROW_ON_ERROR ), true ) ) ) {
					return PublicId::from_binary( (string) $current['public_id'] );
				}
				$version = PublicId::generate();
				$saved   = $this->forms->append_published( $scope, $form_id, $version, $schema, $actor->user_id, $utc_now );
				$event   = PublicId::generate();
				$this->audit->append( $scope, $actor, 'form.published', $domain_object, 'success', $correlation, $event, array( 'version' => $saved['version'] ) );
				$this->outbox->append( $scope, $event, 'form', (int) $root['id'], 'form.published', $correlation, array( 'public_id' => $version->to_string() ) );
				return $version;
			}
		);
	}

	/**
	 * Require that every profile field a condition reads exists, that the comparison fits its type, and that
	 * the date of birth an age rule reads cannot be changed by the person or a delegate (ADR 311 no. 2,
	 * ADR 312 no. 5). A comparison of dates with the date of birth is an age limit under another name and
	 * needs the same protection (ADR 321 no. 6).
	 *
	 * @param OrgScope                    $scope      Organization.
	 * @param array<string, list<string>> $references Field key => operators the conditions use on it.
	 * @throws RuntimeException When a field is missing, a comparison does not fit, or the date of birth is not protected.
	 */
	private function require_profile_fields( OrgScope $scope, array $references ): void {
		if ( ! $references ) {
			return;
		}
		$fields = $this->fields->active_by_keys( $scope, array_map( 'strval', array_keys( $references ) ) );
		foreach ( $references as $key => $operators ) {
			$field = $fields[ $key ] ?? null;
			if ( ! $field ) {
				throw new RuntimeException( 'A condition reads a profile field that does not exist.' );
			}
			$birth = ConditionEngine::BIRTH_DATE_FIELD === $key;
			foreach ( $operators as $operator ) {
				$age = in_array( $operator, ConditionEngine::AGE_OPS, true );
				if ( ( $age || ( $birth && in_array( $operator, FormSchema::DATE_OPS, true ) ) )
					&& ( ! $birth || 'date' !== $field['data_type'] || 0 !== (int) $field['subject_edit'] || 0 !== (int) $field['delegate_edit'] ) ) {
					throw new RuntimeException( 'An age rule needs a date of birth that neither the person nor a delegate may change.' );
				}
				if ( ! FormSchema::operator_fits( $operator, (string) $field['data_type'] ) ) {
					throw new RuntimeException( 'A comparison does not fit the type of the profile field it reads.' );
				}
			}
		}
	}

	/**
	 * Refuse who may not manage the forms of the organization.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @throws AccessDeniedException When the account may not manage forms.
	 */
	private function authorize_organization( Actor $actor, OrgScope $scope ): void {
		if ( ! $this->policy->can( $actor, 'form.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
			throw new AccessDeniedException( 'Form access denied.' );
		}
	}

	/**
	 * Refuse who may not manage a form, with the same answer whether the form exists or not.
	 *
	 * @param Actor      $actor Acting account.
	 * @param OrgScope   $scope Organization.
	 * @param array|null $root  The form as stored in the organization, or null when there is none.
	 * @phpstan-param array<string, mixed>|null $root
	 * @return PolicyObject The form.
	 * @throws AccessDeniedException When the account may not manage forms.
	 * @throws RuntimeException      When the account may, and the form does not exist or is archived.
	 */
	private function authorize_form( Actor $actor, OrgScope $scope, ?array $root ): PolicyObject {
		if ( ! $root || null !== $root['archived_at'] ) {
			$this->authorize_organization( $actor, $scope );
			throw new RuntimeException( 'Form unavailable.' );
		}
		$domain_object = new PolicyObject( $scope->id, 'form', (int) $root['id'] );
		if ( ! $this->policy->can( $actor, 'form.manage', $domain_object )->allowed ) {
			throw new AccessDeniedException( 'Form access denied.' );
		}
		return $domain_object;
	}
}
