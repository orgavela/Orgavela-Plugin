<?php
/**
 * Facts the permission check looks up itself instead of trusting its caller.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use UOP\Domain\Organization\OrgScope;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only and scoped to one organization; returns identifiers and states, never content. */
final class PolicyFactsRepository {
	/**
	 * Bind the trusted database adapter.
	 *
	 * @param Connection $db     Database adapter.
	 * @param string     $prefix Trusted UOP table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Read the state of the organization.
	 *
	 * @param OrgScope $scope Organization.
	 * @return string|null Status, or null when the organization does not exist.
	 */
	public function organization_status( OrgScope $scope ): ?string {
		$rows = $this->db->rows(
			'SELECT status FROM %i WHERE id = %d LIMIT 1',
			array( $this->prefix . 'organizations', $scope->id )
		);
		return isset( $rows[0] ) ? (string) $rows[0]['status'] : null;
	}

	/**
	 * Tell whether an event belongs to the organization.
	 *
	 * @param OrgScope $scope         Organization.
	 * @param int      $event_post_id Event.
	 * @return bool
	 */
	public function event_belongs( OrgScope $scope, int $event_post_id ): bool {
		if ( $event_post_id < 1 ) {
			return false;
		}
		return array() !== $this->db->rows(
			'SELECT event_post_id FROM %i WHERE organization_id = %d AND event_post_id = %d LIMIT 1',
			array( $this->prefix . 'event_settings', $scope->id, $event_post_id )
		);
	}

	/**
	 * Tell whether a person takes part in an event, whatever the state of the registration.
	 *
	 * @param OrgScope $scope         Organization.
	 * @param int      $person_id     Internal person key.
	 * @param int      $event_post_id Event.
	 * @return bool
	 */
	public function person_in_event( OrgScope $scope, int $person_id, int $event_post_id ): bool {
		if ( $person_id < 1 || $event_post_id < 1 ) {
			return false;
		}
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND person_id = %d AND event_post_id = %d LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $person_id, $event_post_id )
		);
	}

	/**
	 * Read whose registration this is and which event it belongs to.
	 *
	 * @param OrgScope $scope           Organization.
	 * @param int      $registration_id Internal registration key.
	 * @return array{person_id: int, event_post_id: int, archived: bool}|null Null when it does not exist here.
	 */
	public function registration( OrgScope $scope, int $registration_id ): ?array {
		if ( $registration_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT person_id, event_post_id, archived_at FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $registration_id )
		);
		if ( ! isset( $rows[0] ) ) {
			return null;
		}
		return array(
			'person_id'     => (int) $rows[0]['person_id'],
			'event_post_id' => (int) $rows[0]['event_post_id'],
			'archived'      => null !== $rows[0]['archived_at'],
		);
	}

	/**
	 * Read whose delegation this is.
	 *
	 * @param OrgScope $scope         Organization.
	 * @param int      $delegation_id Internal delegation key.
	 * @return int|null Internal key of the represented person, null when the delegation does not exist here.
	 */
	public function delegation_subject( OrgScope $scope, int $delegation_id ): ?int {
		if ( $delegation_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT subject_person_id FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->prefix . 'delegations', $scope->id, $delegation_id )
		);
		return isset( $rows[0] ) ? (int) $rows[0]['subject_person_id'] : null;
	}

	/**
	 * Read whether a form of the organization is archived.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param int      $form_id Internal form key.
	 * @return bool|null Null when the form does not exist here.
	 */
	public function form_archived( OrgScope $scope, int $form_id ): ?bool {
		if ( $form_id < 1 ) {
			return null;
		}
		$rows = $this->db->rows(
			'SELECT archived_at FROM %i WHERE organization_id = %d AND id = %d LIMIT 1',
			array( $this->prefix . 'forms', $scope->id, $form_id )
		);
		return isset( $rows[0] ) ? null !== $rows[0]['archived_at'] : null;
	}
}
