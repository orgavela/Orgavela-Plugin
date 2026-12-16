<?php
/**
 * Which roles the responsibilities of an account call for.
 *
 * @package UOP
 */

namespace UOP\Infrastructure\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A role of WordPress holds for the whole website, a responsibility for one organization. So the
 * responsibilities of an account are read here in every organization at once. This class reads which
 * roles they call for and decides nothing; it names no organization, no event and no person.
 */
final class AccountRoles {
	/**
	 * Bind the table of responsibilities.
	 *
	 * @param Connection $db     Database connection.
	 * @param string     $prefix Trusted table prefix.
	 */
	public function __construct( private Connection $db, private string $prefix ) {}

	/**
	 * Read what the responsibilities of an account say about its roles at one moment.
	 *
	 * @param int    $user_id Account.
	 * @param string $utc_now Moment in UTC.
	 * @return array{in_force: list<string>, known: list<string>, next: ?string} Roles with a responsibility that
	 *               holds at that moment; roles the account was ever given a responsibility for; and the next
	 *               moment at which a responsibility that is not withdrawn begins or ends, if there is one.
	 */
	public function of( int $user_id, string $utc_now ): array {
		$answer = array(
			'in_force' => array(),
			'known'    => array(),
			'next'     => null,
		);
		if ( $user_id < 1 ) {
			return $answer;
		}
		$rows = $this->db->rows(
			"SELECT role_key,
				MAX( CASE WHEN status = 'active' AND ( valid_from IS NULL OR valid_from <= %s ) AND ( valid_to IS NULL OR valid_to > %s ) THEN 1 ELSE 0 END ) AS in_force,
				MIN( CASE WHEN status = 'active' AND valid_from > %s THEN valid_from END ) AS begins,
				MIN( CASE WHEN status = 'active' AND valid_to > %s THEN valid_to END ) AS ends
			FROM %i WHERE user_id = %d GROUP BY role_key ORDER BY role_key ASC LIMIT 50",
			array( $utc_now, $utc_now, $utc_now, $utc_now, $this->prefix . 'actor_assignments', $user_id )
		);
		foreach ( $rows as $row ) {
			$answer['known'][] = (string) $row['role_key'];
			if ( 1 === (int) $row['in_force'] ) {
				$answer['in_force'][] = (string) $row['role_key'];
			}
			foreach ( array( 'begins', 'ends' ) as $moment ) {
				if ( null !== $row[ $moment ] && ( null === $answer['next'] || (string) $row[ $moment ] < $answer['next'] ) ) {
					$answer['next'] = (string) $row[ $moment ];
				}
			}
		}
		return $answer;
	}

	/**
	 * List the accounts that hold a responsibility for one event that is not withdrawn.
	 *
	 * Asked before an event is removed: what was given for the event ends with it.
	 *
	 * @param int $post_id Post of the event.
	 * @return list<int>
	 */
	public function accounts_for_event( int $post_id ): array {
		if ( $post_id < 1 ) {
			return array();
		}
		$rows = $this->db->rows(
			"SELECT DISTINCT user_id FROM %i WHERE scope_type = 'event' AND scope_id = %d AND status = 'active' ORDER BY user_id ASC LIMIT 1000",
			array( $this->prefix . 'actor_assignments', $post_id )
		);
		return array_map( 'intval', array_column( $rows, 'user_id' ) );
	}

	/**
	 * List the accounts that hold or ever held a responsibility.
	 *
	 * Asked once when a website moves to a newer set of rights. People who only take part have no
	 * responsibility; the accounts here are those of a team.
	 *
	 * @return list<int>
	 */
	public function accounts(): array {
		$rows = $this->db->rows(
			'SELECT DISTINCT user_id FROM %i WHERE user_id > 0 ORDER BY user_id ASC LIMIT 1000',
			array( $this->prefix . 'actor_assignments' )
		);
		return array_map( 'intval', array_column( $rows, 'user_id' ) );
	}
}
