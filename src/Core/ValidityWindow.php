<?php
/**
 * Period in which a delegation or an assignment is valid.
 *
 * @package UOP
 */

namespace UOP\Core;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Both ends are optional UTC times; an open end means "no limit". */
final readonly class ValidityWindow {
	/**
	 * Keep two checked values.
	 *
	 * @param string|null $from First moment of validity, null for "at once".
	 * @param string|null $to   First moment after the validity, null for "until revoked".
	 */
	private function __construct( public ?string $from, public ?string $to ) {}

	/**
	 * Valid at once and until revoked.
	 *
	 * @return self
	 */
	public static function open(): self {
		return new self( null, null );
	}

	/**
	 * Check a period given by a caller.
	 *
	 * @param string|null $from    First moment of validity as "Y-m-d H:i:s" in UTC.
	 * @param string|null $to      First moment after the validity as "Y-m-d H:i:s" in UTC.
	 * @param string      $utc_now Current time, to refuse a period that is already over.
	 * @return self
	 * @throws InvalidArgumentException When a value is malformed or the period is empty or already over.
	 */
	public static function between( ?string $from, ?string $to, string $utc_now ): self {
		foreach ( array( $from, $to, $utc_now ) as $value ) {
			if ( null !== $value && ! SqlTime::is_valid( $value ) ) {
				throw new InvalidArgumentException( 'Invalid validity period.' );
			}
		}
		// The stored form sorts like time, so plain comparison is enough.
		if ( null !== $to && ( $to <= $utc_now || ( null !== $from && $from >= $to ) ) ) {
			throw new InvalidArgumentException( 'Invalid validity period.' );
		}
		return new self( $from, $to );
	}
}
