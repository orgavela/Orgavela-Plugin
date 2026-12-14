<?php
/**
 * UTC timestamps in the storage format.
 *
 * @package UOP
 */

namespace UOP\Core;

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
}
