<?php
/**
 * Reading the consent texts of an organization.
 *
 * @package UOP
 */

namespace UOP\Application\Query;

use UOP\Application\Policy\Actor;
use UOP\Application\Policy\PolicyObject;
use UOP\Application\Policy\PolicyService;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\ConsentRepository;
use UOP\Infrastructure\Database\FormRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Nothing is read before the permission check has answered for this account and this organization. */
final class ConsentReadService {
	/**
	 * Largest number of published forms looked at for the hint "shows an older version".
	 */
	public const FORMS_CHECKED = 200;

	/**
	 * Bind persistence and the permission check.
	 *
	 * @param ConsentRepository $consents Consent texts.
	 * @param FormRepository    $forms    Forms, for the versions they show.
	 * @param PolicyService     $policy   Permission check.
	 * @param callable          $login    Login name of an account of WordPress, or null when it is gone.
	 * @phpstan-param callable(int): ?string $login
	 */
	public function __construct( private ConsentRepository $consents, private FormRepository $forms, private PolicyService $policy, private $login ) {}

	/**
	 * Tell whether the account may create consent texts and publish versions for the organization.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return bool
	 */
	public function may_manage( Actor $actor, OrgScope $scope ): bool {
		return $this->policy->can( $actor, 'privacy.manage', new PolicyObject( $scope->id, 'organization', $scope->id ) )->allowed;
	}

	/**
	 * List the consent texts of the organization without their texts.
	 *
	 * Readable for who manages the privacy settings and for who manages the forms of the organization: a form
	 * names a consent text. For every consent text the list says which published forms still show an older
	 * version; their titles are for who manages forms, everybody else gets the number.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @return list<array<string, mixed>>|null Null when the account may read neither.
	 */
	public function definitions( Actor $actor, OrgScope $scope ): ?array {
		$organization = new PolicyObject( $scope->id, 'organization', $scope->id );
		$forms        = $this->policy->can( $actor, 'form.manage', $organization )->allowed;
		if ( ! $forms && ! $this->may_manage( $actor, $scope ) ) {
			return null;
		}
		list( $behind, $more ) = $this->behind( $scope );
		$list                  = array();
		foreach ( $this->consents->summaries( $scope ) as $row ) {
			$late   = $behind[ (int) $row['id'] ] ?? array();
			$list[] = array(
				'public_id'         => PublicId::from_binary( (string) $row['public_id'] )->to_string(),
				'key'               => (string) $row['consent_key'],
				'title'             => (string) $row['title'],
				'status'            => (string) $row['status'],
				'version'           => null === $row['version'] ? null : (int) $row['version'],
				'version_public_id' => null === $row['version_public_id'] ? null : PublicId::from_binary( (string) $row['version_public_id'] )->to_string(),
				'published_at'      => null === $row['published_at'] ? null : (string) $row['published_at'],
				'forms_behind'      => count( $late ),
				// True when the organization has more published forms than were looked at: the number is a lower bound.
				'forms_more'        => $more,
				'forms'             => $forms ? $late : array(),
			);
		}
		return $list;
	}

	/**
	 * Read one consent text with its versions and their texts, newest first.
	 *
	 * @param Actor    $actor Acting account.
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Consent text.
	 * @return array<string, mixed>|null Null when the account may not manage the privacy settings, or the consent
	 *                                   text does not exist in the organization. The answer is the same.
	 */
	public function definition( Actor $actor, OrgScope $scope, PublicId $uuid ): ?array {
		if ( ! $this->may_manage( $actor, $scope ) ) {
			return null;
		}
		$row = $this->consents->find( $scope, $uuid );
		if ( ! $row ) {
			return null;
		}
		$organization          = new PolicyObject( $scope->id, 'organization', $scope->id );
		list( $behind, $more ) = $this->behind( $scope );
		$late                  = $behind[ (int) $row['id'] ] ?? array();
		$versions              = array();
		foreach ( $this->consents->versions( $scope, (int) $row['id'] ) as $version ) {
			$content    = (string) $version['content'];
			$versions[] = array(
				'public_id'    => PublicId::from_binary( (string) $version['public_id'] )->to_string(),
				'version'      => (int) $version['version'],
				'content'      => $content,
				// Compared with the fingerprint stored at publishing: a text changed in the database does not pass as the original.
				'intact'       => hash_equals( (string) $version['document_hash'], hash( 'sha256', $content, true ) ),
				'fingerprint'  => bin2hex( (string) $version['document_hash'] ),
				'published_at' => (string) $version['published_at'],
				'published_by' => ( $this->login )( (int) $version['published_by_user_id'] ),
				'current'      => (int) $version['id'] === (int) $row['current_version_id'],
			);
		}
		return array(
			'public_id'    => $uuid->to_string(),
			'key'          => (string) $row['consent_key'],
			'title'        => (string) $row['title'],
			'status'       => (string) $row['status'],
			'version'      => $versions ? $versions[0]['version'] : 0,
			'versions'     => $versions,
			'forms_behind' => count( $late ),
			'forms_more'   => $more,
			'forms'        => $this->policy->can( $actor, 'form.manage', $organization )->allowed ? $late : array(),
		);
	}

	/**
	 * Find the published forms that show a version of a consent text that is not its current one.
	 *
	 * @param OrgScope $scope Organization.
	 * @return array{0: array<int, list<array{form: string, title: string, version: int}>>, 1: bool} The forms by the
	 *               internal key of the consent text, each form once per consent text; and whether the organization
	 *               has more published forms than were looked at.
	 */
	private function behind( OrgScope $scope ): array {
		// The newest forms, and one more to know whether that was all.
		$published = $this->forms->published_schemas( $scope, self::FORMS_CHECKED + 1 );
		$more      = count( $published ) > self::FORMS_CHECKED;
		// Form by form, the versions of consent texts it names.
		$named = array();
		foreach ( array_slice( $published, 0, self::FORMS_CHECKED ) as $number => $form ) {
			$schema = json_decode( (string) $form['schema_json'], true, 64 );
			foreach ( is_array( $schema ) && is_array( $schema['fields'] ?? null ) ? $schema['fields'] : array() as $field ) {
				if ( ! is_array( $field ) || ! is_string( $field['consent_version_public_id'] ?? null ) ) {
					continue;
				}
				try {
					$named[] = array( $number, PublicId::from_string( $field['consent_version_public_id'] )->to_binary(), $form );
				} catch ( \InvalidArgumentException ) {
					continue;
				}
			}
		}
		$index  = $this->consents->version_index( $scope, array_column( $named, 1 ) );
		$behind = array();
		$seen   = array();
		foreach ( $named as list( $number, $version, $form ) ) {
			$known = $index[ $version ] ?? null;
			// A form that names the same older version twice is one form to change.
			if ( null === $known || $known['current'] || isset( $seen[ $number . ':' . $version ] ) ) {
				continue;
			}
			$seen[ $number . ':' . $version ] = true;
			$behind[ $known['definition'] ][] = array(
				'form'    => PublicId::from_binary( (string) $form['public_id'] )->to_string(),
				'title'   => (string) $form['title'],
				'version' => $known['version'],
			);
		}
		return array( $behind, $more );
	}
}
