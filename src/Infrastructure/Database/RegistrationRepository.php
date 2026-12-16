<?php
/**
 * Registrations with the answers they were submitted with and the steps they took.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

use InvalidArgumentException;
use RuntimeException;
use UOP\Core\CorrelationId;
use UOP\Core\PublicId;
use UOP\Domain\Organization\OrgScope;
use UOP\Domain\Registrations\RegistrationStates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A registration is stored with three things that are never changed afterwards: the answers as one text with
 * its hash (the record), the same answers as typed rows (for searching; they can be rebuilt from the record),
 * and one row for every step of its state. Only the state of the registration itself moves, and only through
 * move(), which writes the step with it.
 *
 * Every method runs inside the transaction of a service. Nothing here decides who may do what.
 */
final class RegistrationRepository {
	/**
	 * Columns an answer may be stored in.
	 */
	private const SLOTS = array( 'value_string', 'value_text', 'value_decimal', 'value_date', 'value_boolean' );

	/**
	 * The step a state is reached by sets one of these columns.
	 */
	private const MOMENTS = array(
		RegistrationStates::WAITLISTED => 'waitlisted_at',
		RegistrationStates::ACCEPTED   => 'accepted_at',
		RegistrationStates::CANCELLED  => 'cancelled_at',
	);

	/**
	 * Bind the tables of registrations.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Find the registration a submission key was used for, with the answers stored for it.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $key   Key the sender chose for the submission.
	 * @return array<string, mixed>|null Null when the organization has no registration with this key.
	 * @throws RuntimeException When the stored answers do not match their hash.
	 */
	public function by_submission_key( OrgScope $scope, PublicId $key ): ?array {
		$rows = $this->db->rows(
			'SELECT r.id, r.public_id, r.person_id, r.event_post_id, r.occurrence_id, r.form_version_id, s.payload_json, s.payload_hash FROM %i r INNER JOIN %i s ON s.registration_id = r.id AND s.revision = 1 WHERE r.organization_id = %d AND r.submission_key = %b LIMIT 1',
			array( $this->prefix . 'registrations', $this->prefix . 'registration_snapshots', $scope->id, $key->to_binary() )
		);
		if ( ! $rows ) {
			return null;
		}
		$row             = $rows[0];
		$row['answers']  = null === $row['payload_json'] ? null : self::answers( (string) $row['payload_json'], (string) $row['payload_hash'] );
		$row['redacted'] = null === $row['payload_json'];
		unset( $row['payload_json'], $row['payload_hash'] );
		return $row;
	}

	/**
	 * Tell whether a person has a registration for an event and a date that still stands.
	 *
	 * The caller holds the row of the person, so that two submissions for one person cannot both find nothing.
	 *
	 * @param OrgScope $scope      Organization.
	 * @param int      $person_id  Internal key of the person.
	 * @param int      $post_id    Post of the event.
	 * @param int      $occurrence Internal key of the date, or zero for an event without dates.
	 * @return bool
	 */
	public function stands( OrgScope $scope, int $person_id, int $post_id, int $occurrence ): bool {
		$states = RegistrationStates::standing();
		return array() !== $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND person_id = %d AND event_post_id = %d AND occurrence_id = %d AND status IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ') LIMIT 1',
			array_merge( array( $this->prefix . 'registrations', $scope->id, $person_id, $post_id, $occurrence ), $states )
		);
	}

	/**
	 * Store a new registration in the state "submitted", with its answers and its first step.
	 *
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $uuid        Public id of the registration.
	 * @param PublicId      $key         Submission key; it is also the command of the first step.
	 * @param array         $target      Who is registered for what: internal keys of the person, the post of the event, the
	 *                                   date (zero for none) and the version of the form, and that version's public id.
	 * @phpstan-param array{person: int, post: int, occurrence: int, version: int, version_uuid: PublicId} $target
	 * @param array         $sender      Who submitted: the account, the person of that account (zero for none) and the way
	 *                                   the account reached the person ("self", "delegate" or "staff").
	 * @phpstan-param array{account: int, person: int, source: string} $sender
	 * @param array         $answers     Answers as Answers::read() returns them: "fields", "values" and "types".
	 * @phpstan-param array{fields: array<string, mixed>, values: array<string, list<array{slot:string,value:string|int,ordinal:int}>>, types: array<string, string>} $answers
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return int|null Internal key of the registration, or null when the submission key or the public id is taken.
	 * @throws InvalidArgumentException For values the tables cannot hold.
	 * @throws RuntimeException         When a row cannot be read back.
	 */
	public function create( OrgScope $scope, PublicId $uuid, PublicId $key, array $target, array $sender, array $answers, string $utc_now, CorrelationId $correlation ): ?int {
		if ( $target['person'] < 1 || $target['post'] < 1 || $target['occurrence'] < 0 || $target['version'] < 1 || $sender['account'] < 1 || $sender['person'] < 0
			|| ! in_array( $sender['source'], array( 'self', 'delegate', 'staff' ), true ) ) {
			throw new InvalidArgumentException( 'Invalid registration.' );
		}
		foreach ( $answers['values'] as $field => $rows ) {
			$ordinals = array();
			foreach ( $rows as $row ) {
				if ( ! isset( $answers['types'][ $field ] ) || ! in_array( $row['slot'], self::SLOTS, true ) || $row['ordinal'] < 0 || $row['ordinal'] > 100 || isset( $ordinals[ $row['ordinal'] ] ) ) {
					throw new InvalidArgumentException( 'Invalid registration.' );
				}
				$ordinals[ $row['ordinal'] ] = true;
			}
		}
		try {
			return $this->store( $scope, $uuid, $key, $target, $sender, $answers, $utc_now, $correlation );
		} catch ( DatabaseException $error ) {
			// 1062: the submission key is unique on the whole website, as a key and as the command of the first step.
			if ( 1062 === $error->getCode() ) {
				return null;
			}
			throw $error;
		}
	}

	/**
	 * Write the rows of a new registration.
	 *
	 * @param OrgScope      $scope       Organization.
	 * @param PublicId      $uuid        Public id of the registration.
	 * @param PublicId      $key         Submission key.
	 * @param array         $target      Who is registered for what.
	 * @phpstan-param array{person: int, post: int, occurrence: int, version: int, version_uuid: PublicId} $target
	 * @param array         $sender      Who submitted.
	 * @phpstan-param array{account: int, person: int, source: string} $sender
	 * @param array         $answers     Answers.
	 * @phpstan-param array{fields: array<string, mixed>, values: array<string, list<array{slot:string,value:string|int,ordinal:int}>>, types: array<string, string>} $answers
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return int Internal key of the registration.
	 * @throws RuntimeException When a row cannot be read back.
	 */
	private function store( OrgScope $scope, PublicId $uuid, PublicId $key, array $target, array $sender, array $answers, string $utc_now, CorrelationId $correlation ): int {
		$this->db->execute(
			'INSERT INTO %i (public_id, submission_key, organization_id, person_id, actor_user_id, actor_person_id, event_post_id, occurrence_id, form_version_id, status, source, submitted_at, created_at, updated_at) VALUES (%b,%b,%d,%d,%d,NULLIF(%d,0),%d,%d,%d,%s,%s,%s,%s,%s)',
			array( $this->prefix . 'registrations', $uuid->to_binary(), $key->to_binary(), $scope->id, $target['person'], $sender['account'], $sender['person'], $target['post'], $target['occurrence'], $target['version'], RegistrationStates::SUBMITTED, $sender['source'], $utc_now, $utc_now, $utc_now )
		);
		$found = $this->db->rows(
			'SELECT id FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $uuid->to_binary() )
		);
		if ( ! $found ) {
			throw new RuntimeException( 'The registration was not stored.' );
		}
		$id       = (int) $found[0]['id'];
		$json     = (string) wp_json_encode(
			array(
				'schema_version'         => 1,
				'form_version_public_id' => $target['version_uuid']->to_string(),
				// An object also when nothing was answered: the record reads the same way every time.
				'fields'                 => (object) $answers['fields'],
			),
			JSON_THROW_ON_ERROR
		);
		$snapshot = PublicId::generate();
		$this->db->execute(
			'INSERT INTO %i (public_id, registration_id, revision, form_version_id, payload_json, payload_hash, created_by_user_id, reason, created_at) VALUES (%b,%d,1,%d,%s,%b,%d,%s,%s)',
			array( $this->prefix . 'registration_snapshots', $snapshot->to_binary(), $id, $target['version'], $json, hash( 'sha256', $json, true ), $sender['account'], 'submission', $utc_now )
		);
		$found = $this->db->rows(
			'SELECT id FROM %i WHERE registration_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'registration_snapshots', $id, $snapshot->to_binary() )
		);
		if ( ! $found ) {
			throw new RuntimeException( 'The answers of the registration were not stored.' );
		}
		$snapshot_id = (int) $found[0]['id'];
		foreach ( $answers['values'] as $field => $rows ) {
			foreach ( $rows as $row ) {
				// A question of a form has no protection level of its own yet; every answer counts as personal (ADR 323, limits).
				$this->db->execute(
					'INSERT INTO %i (registration_id, snapshot_id, field_key, data_type, sensitivity, ordinal, %i) VALUES (%d,%d,%s,%s,%s,%d,%s)',
					array( $this->prefix . 'registration_values', $row['slot'], $id, $snapshot_id, (string) $field, $answers['types'][ $field ], 'personal', $row['ordinal'], $row['value'] )
				);
			}
		}
		$this->db->execute(
			'UPDATE %i SET current_snapshot_id = %d WHERE organization_id = %d AND id = %d',
			array( $this->prefix . 'registrations', $snapshot_id, $scope->id, $id )
		);
		$this->db->execute(
			'INSERT INTO %i (registration_id, command_id, from_status, to_status, actor_user_id, correlation_id, created_at) VALUES (%d,%b,NULL,%s,%d,%b,%s)',
			array( $this->prefix . 'registration_history', $id, $key->to_binary(), RegistrationStates::SUBMITTED, $sender['account'], $correlation->to_binary(), $utc_now )
		);
		return $id;
	}

	/**
	 * Read a registration and hold its row until the transaction ends.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the registration.
	 * @return array<string, mixed>|null Null when the organization has no such registration.
	 */
	public function lock( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, person_id, event_post_id, occurrence_id, status, status_reason_code, email_verified_at, version, archived_at FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1 FOR UPDATE',
			array( $this->prefix . 'registrations', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Read a registration.
	 *
	 * @param OrgScope $scope Organization.
	 * @param PublicId $uuid  Public id of the registration.
	 * @return array<string, mixed>|null Null when the organization has no such registration.
	 */
	public function find( OrgScope $scope, PublicId $uuid ): ?array {
		$rows = $this->db->rows(
			'SELECT id, public_id, person_id, event_post_id, occurrence_id, status, status_reason_code, email_verified_at, version, archived_at FROM %i WHERE organization_id = %d AND public_id = %b LIMIT 1',
			array( $this->prefix . 'registrations', $scope->id, $uuid->to_binary() )
		);
		return $rows[0] ?? null;
	}

	/**
	 * Find the step a command took in this organization.
	 *
	 * A command is used once on the whole website. A command another organization used is not found here; the
	 * database refuses it when the step is written (error 1062), and the service answers with a conflict.
	 *
	 * @param OrgScope $scope   Organization.
	 * @param PublicId $command Command.
	 * @return array{registration_id: int, from_status: ?string, to_status: string, reason_code: ?string}|null
	 */
	public function step_of( OrgScope $scope, PublicId $command ): ?array {
		$rows = $this->db->rows(
			'SELECT h.registration_id, h.from_status, h.to_status, h.reason_code FROM %i h INNER JOIN %i r ON r.id = h.registration_id WHERE r.organization_id = %d AND h.command_id = %b LIMIT 1',
			array( $this->prefix . 'registration_history', $this->prefix . 'registrations', $scope->id, $command->to_binary() )
		);
		if ( ! $rows ) {
			return null;
		}
		return array(
			'registration_id' => (int) $rows[0]['registration_id'],
			'from_status'     => null === $rows[0]['from_status'] ? null : (string) $rows[0]['from_status'],
			'to_status'       => (string) $rows[0]['to_status'],
			'reason_code'     => null === $rows[0]['reason_code'] ? null : (string) $rows[0]['reason_code'],
		);
	}

	/**
	 * Move a registration to another state and write the step, if the registration is still in the state the
	 * caller read. No other code changes the state of a registration.
	 *
	 * @param OrgScope      $scope       Organization.
	 * @param int           $id          Internal key of the registration; the caller holds its row.
	 * @param string        $from        State the caller read.
	 * @param string        $to          State to move to.
	 * @param string        $reason      Reason of the step, as a stable code.
	 * @param PublicId      $command     Command of the step.
	 * @param int           $account     Acting account, or zero for a step of the system.
	 * @param string        $utc_now     UTC timestamp.
	 * @param CorrelationId $correlation Trace of the request.
	 * @return bool False when the registration is in another state by now.
	 * @throws InvalidArgumentException For a step the states do not have, or an invalid reason.
	 */
	public function move( OrgScope $scope, int $id, string $from, string $to, string $reason, PublicId $command, int $account, string $utc_now, CorrelationId $correlation ): bool {
		RegistrationStates::assert_step( $from, $to );
		if ( $id < 1 || $account < 0 || ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $reason ) ) {
			throw new InvalidArgumentException( 'Invalid step of a registration.' );
		}
		$moment = self::MOMENTS[ $to ] ?? null;
		$moved  = null === $moment
			? $this->db->execute(
				'UPDATE %i SET status = %s, status_reason_code = %s, version = version + 1, updated_at = %s WHERE organization_id = %d AND id = %d AND status = %s',
				array( $this->prefix . 'registrations', $to, $reason, $utc_now, $scope->id, $id, $from )
			)
			: $this->db->execute(
				'UPDATE %i SET status = %s, status_reason_code = %s, %i = %s, version = version + 1, updated_at = %s WHERE organization_id = %d AND id = %d AND status = %s',
				array( $this->prefix . 'registrations', $to, $reason, $moment, $utc_now, $utc_now, $scope->id, $id, $from )
			);
		if ( 1 !== $moved ) {
			return false;
		}
		$this->db->execute(
			'INSERT INTO %i (registration_id, command_id, from_status, to_status, reason_code, actor_user_id, correlation_id, created_at) VALUES (%d,%b,%s,%s,%s,NULLIF(%d,0),%b,%s)',
			array( $this->prefix . 'registration_history', $id, $command->to_binary(), $from, $to, $reason, $account, $correlation->to_binary(), $utc_now )
		);
		return true;
	}

	/**
	 * Read the answers out of a record after checking its hash.
	 *
	 * @param string $json Record as stored.
	 * @param string $hash Hash stored next to it.
	 * @return array<string, mixed> Answers by key of the question.
	 * @throws RuntimeException When the record does not match its hash or cannot be read.
	 */
	private static function answers( string $json, string $hash ): array {
		if ( ! hash_equals( $hash, hash( 'sha256', $json, true ) ) ) {
			throw new RuntimeException( 'The stored answers of a registration do not match their hash.' );
		}
		$record = json_decode( $json, true, 64 );
		if ( ! is_array( $record ) || 1 !== ( $record['schema_version'] ?? null ) || ! is_array( $record['fields'] ?? null ) ) {
			throw new RuntimeException( 'The stored answers of a registration cannot be read.' );
		}
		return $record['fields'];
	}
}
