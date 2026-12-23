<?php
/**
 * Reading forms for the people who manage them.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use InvalidArgumentException;
use UOP\Application\AccessDeniedException;
use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\PublicId;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\FormRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Answers carry public ids only, never a key of the database. */
final class FormReadService {
	/**
	 * Forms per page.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Bind persistence and the permission check.
	 *
	 * @param FormRepository $forms  Forms and the pointer to their current version.
	 * @param PolicyService  $policy Permission check.
	 */
	public function __construct( private FormRepository $forms, private PolicyService $policy ) {}

	/**
	 * Tell whether the account may manage the forms of the organization, or one form.
	 *
	 * For an entrance that has to decide before it asks for anything (ADR 318). The services decide again.
	 * For a form that does not exist here or is archived the answer is the one for the forms as a whole.
	 *
	 * @param Actor         $actor Acting account.
	 * @param OrgScope      $scope Organization.
	 * @param PublicId|null $uuid  Form, or null for the forms as a whole.
	 * @return bool
	 */
	public function may_manage( Actor $actor, OrgScope $scope, ?PublicId $uuid = null ): bool {
		$row = null === $uuid ? null : $this->forms->find( $scope, $uuid );
		return $this->policy->can( $actor, 'form.manage', $row && null === $row['archived_at'] ? new PolicyObject( $scope->id, 'form', (int) $row['id'] ) : new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
	}

	/**
	 * List one page of the forms of the organization that are not archived.
	 *
	 * @param Actor         $actor Acting account.
	 * @param OrgScope      $scope Organization.
	 * @param PublicId|null $after Last form of the page before; null starts.
	 * @return array{items:list<array{public_id:string,key:string,title:string,context:string,status:string,revision:int}>,next_cursor:?string}
	 * @throws AccessDeniedException    When the account may not manage the forms of the organization.
	 * @throws InvalidArgumentException When the form to continue after does not exist here or is archived.
	 */
	public function page( Actor $actor, OrgScope $scope, ?PublicId $after = null ): array {
		if ( ! $this->policy->can( $actor, 'form.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed ) {
			throw new AccessDeniedException( 'Form access denied.' );
		}
		$after_id = 0;
		if ( null !== $after ) {
			$cursor = $this->forms->find( $scope, $after );
			if ( ! $cursor || null !== $cursor['archived_at'] ) {
				throw new InvalidArgumentException( 'Invalid form page cursor.' );
			}
			$after_id = (int) $cursor['id'];
		}
		// One row more than the page shows whether another page follows.
		$rows  = $this->forms->open_page( $scope, $after_id, self::PAGE_SIZE + 1 );
		$items = array();
		foreach ( array_slice( $rows, 0, self::PAGE_SIZE ) as $row ) {
			$items[] = array(
				'public_id' => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
				'key'       => (string) $row['form_key'],
				'title'     => (string) $row['title'],
				'context'   => (string) $row['context'],
				'status'    => (string) $row['status'],
				'revision'  => (int) $row['draft_revision'],
			);
		}
		return array(
			'items'       => $items,
			'next_cursor' => count( $rows ) > self::PAGE_SIZE ? $items[ self::PAGE_SIZE - 1 ]['public_id'] : null,
		);
	}

	/**
	 * Read one form with its draft and the version it currently points to.
	 *
	 * A draft that cannot be read or no longer meets the rules does not make the form unreachable (F3-07):
	 * the answer says so in "draft_problem", and saving a valid draft with the given revision repairs it.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Form.
	 * @return array<string, mixed>|null Null for a form that does not exist here, is archived, or that the account may not manage.
	 */
	public function form( Actor $actor, OrgScope $scope, PublicId $uuid ): ?array {
		$row = $this->forms->find( $scope, $uuid );
		if ( ! $row || null !== $row['archived_at'] || ! $this->policy->can( $actor, 'form.manage', new PolicyObject( $scope->id, 'form', (int) $row['id'] ) )->allowed ) {
			return null;
		}
		$draft   = json_decode( (string) $row['draft_schema_json'], true, 64 );
		$problem = null;
		if ( ! is_array( $draft ) ) {
			$draft   = null;
			$problem = 'unreadable';
		} else {
			try {
				( new FormSchema() )->validate_draft( $draft );
			} catch ( InvalidArgumentException ) {
				$problem = 'invalid';
			}
		}
		$published = $this->forms->current_published( $scope, (int) $row['id'] );
		return array(
			'public_id'     => $uuid->to_string(),
			'key'           => (string) $row['form_key'],
			'title'         => (string) $row['title'],
			'context'       => (string) $row['context'],
			'status'        => (string) $row['status'],
			'revision'      => (int) $row['draft_revision'],
			'draft'         => $draft,
			'draft_problem' => $problem,
			'published'     => $published ? array(
				'public_id' => PublicId::from_binary( (string) $published['public_id'] )->to_string(),
				'version'   => (int) $published['version'],
				'sha256'    => bin2hex( (string) $published['checksum'] ),
			) : null,
		);
	}

	/**
	 * Tell whether the draft of a form says something else than its published version.
	 *
	 * The wording a consent field was pinned to when the version was published is no part of the draft and does
	 * not count: a newer wording of a consent text is told on the page of that text.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Form.
	 * @return bool False also for a form without a published version, and for one the account may not manage.
	 */
	public function draft_differs( Actor $actor, OrgScope $scope, PublicId $uuid ): bool {
		$row = $this->forms->find( $scope, $uuid );
		if ( ! $row || null !== $row['archived_at'] || ! $this->policy->can( $actor, 'form.manage', new PolicyObject( $scope->id, 'form', (int) $row['id'] ) )->allowed ) {
			return false;
		}
		$stored = $this->forms->published_schema( $scope, (int) $row['id'] );
		if ( null === $stored ) {
			return false;
		}
		$published = json_decode( $stored, true, 64 );
		if ( is_array( $published ) && is_array( $published['fields'] ?? null ) ) {
			foreach ( $published['fields'] as &$field ) {
				if ( is_array( $field ) ) {
					unset( $field['consent_version_public_id'] );
				}
			}
			unset( $field );
		}
		return json_decode( (string) $row['draft_schema_json'], true, 64 ) !== $published;
	}
}
