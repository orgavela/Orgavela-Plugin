<?php
/**
 * Form drafts with a revision counter and published versions that are only ever added.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use RuntimeException;
use UOP\Core\PublicId;
use UOP\Domain\Forms\FormSchema;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The form itself changes; a version row is written once and carries the checksum of its content. */
final class FormRepository extends ScopedRepository {
	/**
	 * Bind forms and their versions.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {
		parent::__construct( $db, $prefix . 'forms', array( 'id', 'public_id', 'organization_id', 'form_key', 'title', 'context', 'status', 'draft_schema_json', 'draft_revision', 'current_version_id', 'archived_at' ) );
	}

	/**
	 * Create a form as a draft, with the known properties only.
	 *
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $uuid     Public id of the new form.
	 * @param int      $actor_id Account that creates the form.
	 * @param string   $key      Key of the form, unique in the organization.
	 * @param string   $title    Title.
	 * @param string   $context  What the form is for: "event" or "organization".
	 * @param array    $schema   Draft.
	 * @phpstan-param array<string, mixed> $schema
	 * @param string   $utc_now  UTC timestamp.
	 * @return bool False when the organization has a form with this key by now.
	 * @throws InvalidArgumentException For an invalid key, title, context or draft.
	 * @throws DatabaseException        When the row cannot be stored for another reason.
	 */
	public function create( OrgScope $scope, PublicId $uuid, int $actor_id, string $key, string $title, string $context, array $schema, string $utc_now ): bool {
		if ( $actor_id < 1 || ! preg_match( '/^[a-z][a-z0-9_]{0,99}$/D', $key ) || ! mb_check_encoding( $title, 'UTF-8' ) || '' === trim( $title ) || mb_strlen( $title ) > 191 || ! PlainText::is_line( $title ) || ! PlainText::shows( $title ) || ! in_array( $context, array( 'event', 'organization' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid form root properties.' );
		}
		( new FormSchema() )->validate_draft( $schema );
		try {
			$this->db->execute(
				'INSERT INTO %i (public_id, organization_id, form_key, title, context, status, draft_schema_json, draft_revision, created_by_user_id, created_at, updated_at) VALUES (%b,%d,%s,%s,%s,%s,%s,%d,%d,%s,%s)',
				array( $this->prefix . 'forms', $uuid->to_binary(), $scope->id, $key, $title, $context, 'draft', (string) wp_json_encode( $schema, JSON_THROW_ON_ERROR ), 1, $actor_id, $utc_now, $utc_now )
			);
		} catch ( DatabaseException $error ) {
			// 1062: the unique key of the organization refused the row.
			if ( 1062 === $error->getCode() ) {
				return false;
			}
			throw $error;
		}
		return true;
	}

	/**
	 * Read title and state of a form by its internal key, as another table stores it.
	 *
	 * @param OrgScope $scope Organization.
	 * @param int      $id    Internal key of the form.
	 * @return array<string, mixed>|null Null when the organization has no such form.
	 */
	public function by_internal_id( OrgScope $scope, int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT id, public_id, title, context, archived_at FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->prefix . 'forms', $scope->id, $id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Tell whether the organization already has a form with this key.
	 *
	 * @param OrgScope $scope Organization.
	 * @param string   $key   Key of a form.
	 * @return bool
	 */
	public function key_taken( OrgScope $scope, string $key ): bool {
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND form_key = %s LIMIT 1',
			array( $this->prefix . 'forms', $scope->id, $key )
		);
	}

	/**
	 * Replace the draft, and only if nobody else changed it in between.
	 *
	 * @param OrgScope $scope    Organization.
	 * @param PublicId $form_id  Form.
	 * @param int      $expected Revision the author last saw.
	 * @param array    $schema   Draft.
	 * @phpstan-param array<string, mixed> $schema
	 * @param string   $utc_now  UTC timestamp.
	 * @return bool False when the revision is no longer the current one or the form is archived.
	 */
	public function save_draft( OrgScope $scope, PublicId $form_id, int $expected, array $schema, string $utc_now ): bool {
		( new FormSchema() )->validate_draft( $schema );
		if ( $expected < 1 ) {
			return false;
		}
		return 1 === $this->db->execute(
			'UPDATE %i SET draft_schema_json = %s, draft_revision = draft_revision + 1, updated_at = %s WHERE organization_id = %d AND public_id = %b AND draft_revision = %d AND archived_at IS NULL',
			array( $this->prefix . 'forms', (string) wp_json_encode( $schema, JSON_THROW_ON_ERROR ), $utc_now, $scope->id, $form_id->to_binary(), $expected )
		);
	}

	/**
	 * Load one form of the organization and keep its row locked until the transaction ends.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Form.
	 * @return array<string,mixed>|null
	 */
	public function lock( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, organization_id, draft_schema_json, draft_revision, current_version_id, archived_at FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'forms', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Add a version and point the form to it. The form is looked up here, in the organization and
	 * under a lock, and the shape of the version is checked here (F3-04). Whether the pinned consent
	 * versions are those of the organization and whether an age rule finds a protected date of birth
	 * is decided by FormService::publish(), the only caller.
	 *
	 * @param OrgScope $scope     Organization.
	 * @param PublicId $form_id   Form.
	 * @param PublicId $uuid      Public id of the new version.
	 * @param array    $published Version: a valid draft with the consent versions pinned.
	 * @phpstan-param array<string, mixed> $published
	 * @param int      $actor_id  Account that publishes.
	 * @param string   $utc_now   UTC timestamp.
	 * @return array{id:int,public_id:PublicId,version:int}
	 * @throws RuntimeException When the form does not exist in the organization, is archived, or the version cannot be
	 *                          stored. An invalid version is refused by FormSchema with an InvalidArgumentException.
	 */
	public function append_published( OrgScope $scope, PublicId $form_id, PublicId $uuid, array $published, int $actor_id, string $utc_now ): array {
		( new FormSchema() )->validate_published( $published );
		$root = $this->lock( $scope, $form_id );
		if ( ! $root || null !== $root['archived_at'] || $actor_id < 1 ) {
			throw new RuntimeException( 'Form unavailable.' );
		}
		$id      = (int) $root['id'];
		$rows    = $this->db->rows(
			'SELECT COALESCE(MAX(version),0) AS v FROM %i WHERE form_id = %d',
			array( $this->prefix . 'form_versions', $id )
		);
		$version = (int) $rows[0]['v'] + 1;
		$json    = (string) wp_json_encode( $published, JSON_THROW_ON_ERROR );
		$this->db->execute(
			'INSERT INTO %i (public_id, form_id, version, schema_json, checksum, created_by_user_id, published_at) VALUES (%b,%d,%d,%s,%b,%d,%s)',
			array( $this->prefix . 'form_versions', $uuid->to_binary(), $id, $version, $json, hash( 'sha256', $json, true ), $actor_id, $utc_now )
		);
		$row = $this->db->rows(
			'SELECT id FROM %i WHERE public_id = %b AND form_id = %d LIMIT 1',
			array( $this->prefix . 'form_versions', $uuid->to_binary(), $id )
		);
		if ( ! $row || 1 !== $this->db->execute(
			"UPDATE %i SET current_version_id = %d, status = 'published', updated_at = %s WHERE organization_id = %d AND id = %d AND archived_at IS NULL",
			array( $this->prefix . 'forms', (int) $row[0]['id'], $utc_now, $scope->id, $id )
		) ) {
			throw new RuntimeException( 'Form version was not persisted.' );
		}
		return array(
			'id'        => (int) $row[0]['id'],
			'public_id' => $uuid,
			'version'   => $version,
		);
	}

	/**
	 * Find the current version of a consent text of this organization.
	 *
	 * @param OrgScope $scope         Organization.
	 * @param PublicId $definition_id Consent text.
	 * @return PublicId|null Null when the text is not active or has no version.
	 */
	public function current_consent( OrgScope $scope, PublicId $definition_id ): ?PublicId {
		$rows = $this->db->rows(
			"SELECT cv.public_id FROM %i cd INNER JOIN %i cv ON cv.id = cd.current_version_id AND cv.definition_id = cd.id WHERE cd.organization_id = %d AND cd.public_id = %b AND cd.status = 'active' LIMIT 1",
			array( $this->prefix . 'consent_definitions', $this->prefix . 'consent_versions', $scope->id, $definition_id->to_binary() )
		);
		return $rows ? PublicId::from_binary( (string) $rows[0]['public_id'] ) : null;
	}

	/**
	 * Read the version a form of this organization currently points to.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $form_id Internal key of the form.
	 * @return array<string, mixed>|null
	 */
	public function current_published( OrgScope $scope, int $form_id ): ?array {
		$rows = $this->db->rows(
			'SELECT v.public_id, v.version, v.checksum, v.published_at FROM %i f INNER JOIN %i v ON v.id = f.current_version_id AND v.form_id = f.id WHERE f.organization_id = %d AND f.id = %d LIMIT 1',
			array( $this->prefix . 'forms', $this->prefix . 'form_versions', $scope->id, $form_id )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read the content of the published version a form currently points to.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $form_id Internal key of the form.
	 * @return string|null Schema as stored, or null for a form without a published version.
	 */
	public function published_schema( OrgScope $scope, int $form_id ): ?string {
		$rows = $this->db->rows(
			'SELECT v.schema_json FROM %i f INNER JOIN %i v ON v.id = f.current_version_id AND v.form_id = f.id WHERE f.organization_id = %d AND f.id = %d LIMIT 1',
			array( $this->prefix . 'forms', $this->prefix . 'form_versions', $scope->id, $form_id )
		);
		return $rows ? (string) $rows[0]['schema_json'] : null;
	}

	/**
	 * Read one page of the forms that are not archived, in the order of their internal keys.
	 *
	 * @param OrgScope $scope Organization.
	 * @param int      $after Last internal key of the page before; zero starts.
	 * @param int      $limit Page size, 1 to 101.
	 * @return list<array<string, mixed>>
	 */
	public function open_page( OrgScope $scope, int $after, int $limit ): array {
		return $this->db->rows(
			'SELECT id, public_id, form_key, title, context, status, draft_revision FROM %i WHERE organization_id = %d AND archived_at IS NULL AND id > %d ORDER BY id ASC LIMIT %d',
			array( $this->prefix . 'forms', $scope->id, max( 0, $after ), max( 1, min( 101, $limit ) ) )
		);
	}

	/**
	 * Read what the published forms of the organization show right now: the current version of every form
	 * that is not archived.
	 *
	 * @param OrgScope $scope Organization.
	 * @param int      $limit Largest number of forms to read.
	 * @return list<array<string, mixed>> Forms with title, number of the version and its content, newest first.
	 */
	public function published_schemas( OrgScope $scope, int $limit ): array {
		return $this->db->rows(
			'SELECT f.public_id, f.title, v.version, v.schema_json FROM %i f INNER JOIN %i v ON v.id = f.current_version_id AND v.form_id = f.id WHERE f.organization_id = %d AND f.archived_at IS NULL ORDER BY f.id DESC LIMIT %d',
			array( $this->prefix . 'forms', $this->prefix . 'form_versions', $scope->id, max( 1, $limit ) )
		);
	}
}
