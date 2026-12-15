<?php
/**
 * Consent texts of one organization and their versions.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use UOP\Core\PublicId;
use UOP\Domain\Consents\ConsentRules;
use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A version is written once and never changed: no method of this class updates or deletes one. */
final class ConsentRepository {
	/**
	 * Bind the tables of consent texts.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Store a new consent text without a version.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $id      Public id of the new consent text.
	 * @param string   $key     Key.
	 * @param string   $title   Title.
	 * @param string   $utc_now UTC timestamp.
	 * @return bool False when the organization has a consent text with this key by now.
	 * @throws DatabaseException When the row cannot be stored for another reason.
	 */
	public function create( OrgScope $scope, PublicId $id, string $key, string $title, string $utc_now ): bool {
		ConsentRules::validate_identity( $key, $title );
		try {
			$this->db->execute(
				'INSERT INTO %i (public_id, organization_id, consent_key, title, status, created_at, updated_at) VALUES (%b,%d,%s,%s,%s,%s,%s)',
				array( $this->prefix . 'consent_definitions', $id->to_binary(), $scope->id, $key, $title, 'draft', $utc_now, $utc_now )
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
	 * Tell whether the organization already has a consent text with this key, in any state.
	 *
	 * @param OrgScope $scope Organization.
	 * @param string   $key   Key.
	 * @return bool
	 */
	public function key_taken( OrgScope $scope, string $key ): bool {
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND consent_key = %s LIMIT 1',
			array( $this->prefix . 'consent_definitions', $scope->id, $key )
		);
	}

	/**
	 * Read one consent text of the organization and hold it until the transaction ends.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Consent text.
	 * @return array<string, mixed>|null With the number of the current version, zero when there is none.
	 */
	public function lock( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, consent_key, title, status, current_version_id FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'consent_definitions', $scope->id, $id->to_binary() )
		);
		if ( ! $rows ) {
			return null;
		}
		// Read with a lock as well: a plain read would answer from the moment the transaction began and miss a
		// version that another request published since then.
		$last               = $this->db->rows(
			'SELECT version, document_hash FROM %i WHERE definition_id = %d ORDER BY version DESC LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'consent_versions', (int) $rows[0]['id'] )
		);
		$rows[0]['version'] = $last ? (int) $last[0]['version'] : 0;
		$rows[0]['hash']    = $last ? (string) $last[0]['document_hash'] : '';
		return $rows[0];
	}

	/**
	 * Add a version and make it the current one. The versions before it stay as they are.
	 *
	 * @param OrgScope             $scope    Organization.
	 * @param array<string, mixed> $root     Consent text as lock() returned it in this transaction.
	 * @param PublicId             $id       Public id of the new version.
	 * @param string               $content  Text.
	 * @param int                  $actor_id Account that publishes.
	 * @param string               $utc_now  UTC timestamp.
	 * @return int Number of the new version; zero when nothing was stored because the consent text changed state.
	 */
	public function publish( OrgScope $scope, array $root, PublicId $id, string $content, int $actor_id, string $utc_now ): int {
		ConsentRules::validate_text( $content );
		$version = (int) $root['version'] + 1;
		$this->db->execute(
			'INSERT INTO %i (public_id, definition_id, version, content, document_hash, published_by_user_id, published_at) VALUES (%b,%d,%d,%s,%b,%d,%s)',
			array( $this->prefix . 'consent_versions', $id->to_binary(), (int) $root['id'], $version, $content, hash( 'sha256', $content, true ), $actor_id, $utc_now )
		);
		$stored = $this->db->rows(
			'SELECT id FROM %i WHERE public_id = %b AND definition_id = %d LIMIT 1',
			array( $this->prefix . 'consent_versions', $id->to_binary(), (int) $root['id'] )
		);
		if ( ! $stored ) {
			return 0;
		}
		$moved = $this->db->execute(
			"UPDATE %i SET status = 'active', current_version_id = %d, updated_at = %s WHERE organization_id = %d AND id = %d AND status IN ('draft','active')",
			array( $this->prefix . 'consent_definitions', (int) $stored[0]['id'], $utc_now, $scope->id, (int) $root['id'] )
		);
		return 1 === $moved ? $version : 0;
	}

	/**
	 * Give a consent text another title.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $id      Internal key of the consent text.
	 * @param string   $title   Title.
	 * @param string   $utc_now UTC timestamp.
	 */
	public function rename( OrgScope $scope, int $id, string $title, string $utc_now ): void {
		ConsentRules::validate_title( $title );
		$this->db->execute(
			'UPDATE %i SET title = %s, updated_at = %s WHERE organization_id = %d AND id = %d',
			array( $this->prefix . 'consent_definitions', $title, $utc_now, $scope->id, $id )
		);
	}

	/**
	 * Set the state of a consent text.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $id      Internal key of the consent text.
	 * @param string   $status  "draft", "active" or "archived".
	 * @param string   $utc_now UTC timestamp.
	 */
	public function set_status( OrgScope $scope, int $id, string $status, string $utc_now ): void {
		$this->db->execute(
			'UPDATE %i SET status = %s, updated_at = %s WHERE organization_id = %d AND id = %d',
			array( $this->prefix . 'consent_definitions', in_array( $status, array( 'draft', 'active' ), true ) ? $status : 'archived', $utc_now, $scope->id, $id )
		);
	}

	/**
	 * Count the consent texts of the organization, archived ones included.
	 *
	 * @param OrgScope $scope Organization.
	 * @return int
	 */
	public function count( OrgScope $scope ): int {
		$rows = $this->db->rows( 'SELECT COUNT(1) AS consents FROM %i WHERE organization_id = %d', array( $this->prefix . 'consent_definitions', $scope->id ) );
		return (int) ( $rows[0]['consents'] ?? 0 );
	}

	/**
	 * Read the consent texts of the organization in the order of their keys, without the texts themselves.
	 *
	 * @param OrgScope $scope Organization.
	 * @return list<array<string, mixed>> Every consent text, each with its current version if it has one: the service
	 *                                    lets an organization have 200, the limit here is a guard above that.
	 */
	public function summaries( OrgScope $scope ): array {
		return $this->db->rows(
			'SELECT d.id, d.public_id, d.consent_key, d.title, d.status, v.public_id AS version_public_id, v.version, v.published_at FROM %i d LEFT JOIN %i v ON v.id = d.current_version_id AND v.definition_id = d.id WHERE d.organization_id = %d ORDER BY d.consent_key ASC LIMIT 400',
			array( $this->prefix . 'consent_definitions', $this->prefix . 'consent_versions', $scope->id )
		);
	}

	/**
	 * Read one consent text of the organization.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $id    Consent text.
	 * @return array<string, mixed>|null
	 */
	public function find( OrgScope $scope, PublicId $id ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, consent_key, title, status, current_version_id FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'consent_definitions', $scope->id, $id->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read the versions of one consent text of the organization, newest first, with their texts.
	 *
	 * @param OrgScope $scope         Organization.
	 * @param int      $definition_id Internal key of the consent text.
	 * @return list<array<string, mixed>> At most 100 versions.
	 */
	public function versions( OrgScope $scope, int $definition_id ): array {
		return $this->db->rows(
			'SELECT v.id, v.public_id, v.version, v.content, v.document_hash, v.published_by_user_id, v.published_at FROM %i v INNER JOIN %i d ON d.id = v.definition_id WHERE d.organization_id = %d AND d.id = %d ORDER BY v.version DESC LIMIT 100',
			array( $this->prefix . 'consent_versions', $this->prefix . 'consent_definitions', $scope->id, $definition_id )
		);
	}

	/**
	 * Tell for the versions named which consent text of the organization each belongs to and whether it is the current one.
	 *
	 * @param OrgScope $scope Organization.
	 * @param array    $ids   Public ids of versions, in binary form.
	 * @phpstan-param list<string> $ids
	 * @return array<string, array{definition: int, version: int, current: bool}> By the public id of the version, in
	 *                                    binary form; a version the organization does not have is missing.
	 */
	public function version_index( OrgScope $scope, array $ids ): array {
		$index = array();
		// Asked in parts, so that no request grows with what forms name.
		foreach ( array_chunk( array_values( array_unique( $ids ) ), 200 ) as $part ) {
			$rows = $this->db->rows(
				'SELECT v.id, v.public_id, v.version, d.id AS definition_id, d.current_version_id FROM %i v INNER JOIN %i d ON d.id = v.definition_id WHERE d.organization_id = %d AND v.public_id IN (' . implode( ', ', array_fill( 0, count( $part ), '%b' ) ) . ')',
				array_merge( array( $this->prefix . 'consent_versions', $this->prefix . 'consent_definitions', $scope->id ), $part )
			);
			foreach ( $rows as $row ) {
				$index[ (string) $row['public_id'] ] = array(
					'definition' => (int) $row['definition_id'],
					'version'    => (int) $row['version'],
					'current'    => (int) $row['id'] === (int) $row['current_version_id'],
				);
			}
		}
		return $index;
	}
}
