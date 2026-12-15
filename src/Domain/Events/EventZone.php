<?php
/**
 * Time zones an event may name.
 *
 * @package UOP
 */

namespace UOP\Domain\Events;

use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One place decides what counts as a time zone, for stored events and for the rules that read them.
 *
 * A zone is always a name such as "Europe/Berlin". An offset ("+02:00") or an abbreviation ("CEST") says
 * nothing about summer time on another day and is never accepted.
 */
final class EventZone {
	/**
	 * Tell whether the server knows the name, older names such as "Europe/Kiev" included.
	 * Used when something stored is read: a name that was right when it was stored stays readable.
	 *
	 * @param string $zone Name of the time zone.
	 * @return bool
	 */
	public static function is_known( string $zone ): bool {
		return in_array( $zone, DateTimeZone::listIdentifiers( DateTimeZone::ALL_WITH_BC ), true );
	}

	/**
	 * Tell whether the name is one of the current names. Only these are stored for a new event.
	 *
	 * @param string $zone Name of the time zone.
	 * @return bool
	 */
	public static function is_current( string $zone ): bool {
		return in_array( $zone, DateTimeZone::listIdentifiers(), true );
	}
}
