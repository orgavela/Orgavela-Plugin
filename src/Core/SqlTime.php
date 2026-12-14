<?php
/**
 * UTC timestamps in the storage format.
 *
 * @package UOP
 */

namespace UOP\Core;

use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The only place that turns the domain clock into a DATETIME value. */
final class SqlTime {
	/**
	 * Format the clock's current time as UTC for a DATETIME column or comparison.
	 *
	 * @param Clock $clock Domain clock.
	 * @return string
	 */
	public static function now( Clock $clock ): string {
		return $clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Tell whether a value given by a caller is a real UTC date and time in the stored form.
	 *
	 * @param string $value Candidate, expected as "Y-m-d H:i:s".
	 * @return bool
	 */
	public static function is_valid( string $value ): bool {
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );
		return false !== $parsed && $parsed->format( 'Y-m-d H:i:s' ) === $value;
	}
}
