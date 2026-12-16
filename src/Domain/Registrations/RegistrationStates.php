<?php
/**
 * The states of a registration and the steps between them.
 *
 * @package UOP
 */

namespace UOP\Domain\Registrations;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The table below is the transition matrix of the specification, step for step and nothing else
 * (phase 2, "Transition Matrix"; evaluation finding 7 on M4-03). A test compares it with the matrix.
 *
 * Whether the address of a registration is confirmed and whether a registration is archived are no
 * states: both are recorded next to the state.
 */
final class RegistrationStates {
	public const SUBMITTED  = 'submitted';
	public const REVIEW     = 'review';
	public const ACCEPTED   = 'accepted';
	public const WAITLISTED = 'waitlisted';
	public const OFFERED    = 'offered';
	public const REJECTED   = 'rejected';
	public const CANCELLED  = 'cancelled';

	/**
	 * From each state, the states a registration can move to.
	 */
	private const STEPS = array(
		self::SUBMITTED  => array( self::REVIEW, self::ACCEPTED, self::WAITLISTED, self::CANCELLED ),
		self::REVIEW     => array( self::ACCEPTED, self::WAITLISTED, self::REJECTED, self::CANCELLED ),
		self::WAITLISTED => array( self::OFFERED, self::CANCELLED ),
		self::OFFERED    => array( self::ACCEPTED, self::WAITLISTED, self::CANCELLED ),
		self::ACCEPTED   => array( self::CANCELLED ),
		self::REJECTED   => array(),
		self::CANCELLED  => array(),
	);

	/**
	 * Why a registration is rejected. A rejection names exactly one of these.
	 */
	public const REJECTION_REASONS = array( 'not_eligible', 'incomplete', 'duplicate', 'no_place', 'other' );

	/**
	 * Why the system moved a registration into review.
	 */
	public const REASON_VERIFIED = 'verification_satisfied';

	/**
	 * Who cancelled a registration, as the reason of the step.
	 */
	public const CANCELLED_BY = array(
		'self'     => 'cancelled_by_person',
		'delegate' => 'cancelled_by_delegate',
		'staff'    => 'cancelled_by_staff',
	);

	/**
	 * Return every state.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array_keys( self::STEPS );
	}

	/**
	 * Return every step, as "from>to".
	 *
	 * @return list<string>
	 */
	public static function steps(): array {
		$steps = array();
		foreach ( self::STEPS as $from => $targets ) {
			foreach ( $targets as $to ) {
				$steps[] = $from . '>' . $to;
			}
		}
		return $steps;
	}

	/**
	 * Tell whether a registration can move from one state to another.
	 *
	 * @param string $from State the registration is in.
	 * @param string $to   State it is to move to.
	 * @return bool False also for a state that does not exist.
	 */
	public static function allows( string $from, string $to ): bool {
		return in_array( $to, self::STEPS[ $from ] ?? array(), true );
	}

	/**
	 * Refuse a step the matrix does not have.
	 *
	 * @param string $from State the registration is in.
	 * @param string $to   State it is to move to.
	 * @throws InvalidArgumentException For a step the matrix does not have.
	 */
	public static function assert_step( string $from, string $to ): void {
		if ( ! self::allows( $from, $to ) ) {
			throw new InvalidArgumentException( 'The registration cannot take this step.' );
		}
	}

	/**
	 * Tell whether nothing follows a state.
	 *
	 * @param string $state State.
	 * @return bool
	 */
	public static function is_final( string $state ): bool {
		return array() === ( self::STEPS[ $state ] ?? null );
	}

	/**
	 * Return the states in which a registration still stands: a person has at most one such registration
	 * for an event and a date.
	 *
	 * @return list<string>
	 */
	public static function standing(): array {
		return array_values( array_filter( self::all(), static fn ( string $state ): bool => ! self::is_final( $state ) ) );
	}
}
